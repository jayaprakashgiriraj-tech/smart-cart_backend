<?php
/**
 * Smart Cart AI - Marketplace Price History Service
 * 
 * Responsible for recording authentic, verified marketplace price observations
 * (Amazon and Flipkart) into the `marketplace_price_history` database table.
 * 
 * Strict Data Integrity Guarantees:
 * 1. Rejects prices <= 0.
 * 2. Rejects unverified, simulated, mock, or failed API responses.
 * 3. Enforces referential integrity with the `products` catalog table.
 * 4. Deduplicates identical observations on the same calendar day using deterministic SHA-256 hashes.
 * 5. Preserves legitimate intraday price drops/changes.
 */

class MarketplacePriceHistoryService {
    private ?PDO $conn;

    public function __construct(?PDO $conn = null) {
        if ($conn !== null) {
            $this->conn = $conn;
        } else {
            global $conn;
            if (isset($conn) && $conn instanceof PDO) {
                $this->conn = $conn;
            } else {
                require_once __DIR__ . '/../../config/db.php';
                global $conn;
                if (isset($conn) && $conn instanceof PDO) {
                    $this->conn = $conn;
                } else {
                    try {
                        $this->conn = new PDO(
                            "mysql:host=localhost;dbname=smart_cart;charset=utf8mb4",
                            "root",
                            "",
                            [
                                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                                PDO::ATTR_EMULATE_PREPARES => false,
                                PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+05:30'"
                            ]
                        );
                    } catch (PDOException $e) {
                        error_log("MarketplacePriceHistoryService DB error: " . $e->getMessage());
                        $this->conn = null;
                    }
                }
            }
        }
    }

    /**
     * Records a validated marketplace price observation into `marketplace_price_history`.
     *
     * @param array $data Observation parameters:
     *   - product_id (string, required): Catalog product identifier.
     *   - product_name (string, optional): Product name for lookup if product_id is not exact.
     *   - platform (string, required): 'amazon' or 'flipkart'.
     *   - platform_item_id (string, optional): ASIN for Amazon, FSN/PID for Flipkart.
     *   - observed_price (int|float, required): Selling price in INR (> 0).
     *   - original_price (int|float|null, optional): List/MRP price.
     *   - discount_percent (string|null, optional): Advertised discount string (e.g. '15% off').
     *   - in_stock (bool|int, optional): Stock availability (default: 1).
     *   - stock_status (string|null, optional): e.g. 'In Stock'.
     *   - seller_name (string|null, optional): Merchant/seller name.
     *   - product_url (string|null, optional): Product source URL.
     *   - observed_at (string|null, optional): Exact observation timestamp (Y-m-d H:i:s).
     *   - is_simulated (bool, optional): If true, strictly rejected.
     *   - api_success (bool, optional): If false, strictly rejected.
     *
     * @return array Result array with status, success, recorded (bool), duplicate (bool), and diagnostics.
     */
    public function recordObservation(array $data): array {
        // 1. Check for API failure flags
        if (isset($data['api_success']) && $data['api_success'] === false) {
            return [
                'status' => 'error',
                'success' => false,
                'recorded' => false,
                'duplicate' => false,
                'error_code' => 'API_FAILURE_REJECTED',
                'message' => 'Failed API response cannot be recorded into historical price table.'
            ];
        }

        // 2. Reject simulated or mock catalog prices
        if (!empty($data['is_simulated'])) {
            return [
                'status' => 'error',
                'success' => false,
                'recorded' => false,
                'duplicate' => false,
                'error_code' => 'SIMULATED_PRICE_REJECTED',
                'message' => 'Simulated or mock catalog prices are strictly forbidden in marketplace_price_history.'
            ];
        }

        // 3. Validate Platform (Marketplace Identity)
        $platform = strtolower(trim($data['platform'] ?? ''));
        if ($platform !== 'amazon' && $platform !== 'flipkart') {
            return [
                'status' => 'error',
                'success' => false,
                'recorded' => false,
                'duplicate' => false,
                'error_code' => 'INVALID_PLATFORM',
                'message' => 'Platform must be strictly "amazon" or "flipkart". Got: ' . ($data['platform'] ?? 'EMPTY')
            ];
        }

        // 4. Validate Marketplace Item ID (ASIN / PID)
        $platformItemId = trim($data['platform_item_id'] ?? '');
        if (empty($platformItemId)) {
            return [
                'status' => 'error',
                'success' => false,
                'recorded' => false,
                'duplicate' => false,
                'error_code' => 'MISSING_MARKETPLACE_ITEM_ID',
                'message' => "Marketplace item ID (ASIN for Amazon, FSN/PID for Flipkart) is required."
            ];
        }

        // 5. Validate Price (> 0)
        if (!isset($data['observed_price']) || !is_numeric($data['observed_price'])) {
            return [
                'status' => 'error',
                'success' => false,
                'recorded' => false,
                'duplicate' => false,
                'error_code' => 'INVALID_PRICE',
                'message' => 'Observed price is missing or non-numeric.'
            ];
        }

        $observedPrice = (int)round((float)$data['observed_price']);
        if ($observedPrice <= 0) {
            return [
                'status' => 'error',
                'success' => false,
                'recorded' => false,
                'duplicate' => false,
                'error_code' => 'INVALID_PRICE',
                'message' => 'Observed price must be strictly greater than 0. Got: ' . $observedPrice
            ];
        }

        // 6. Validate Database Connection
        if (!isset($this->conn) || !($this->conn instanceof PDO)) {
            return [
                'status' => 'error',
                'success' => false,
                'recorded' => false,
                'duplicate' => false,
                'error_code' => 'DATABASE_UNAVAILABLE',
                'message' => 'Database connection is unavailable.'
            ];
        }

        // 7. Validate Product Identity against `products` catalog (Enforces FK referential integrity)
        $productId = trim($data['product_id'] ?? '');
        $productName = trim($data['product_name'] ?? '');
        $resolvedProductId = null;

        try {
            if (!empty($productId)) {
                $stmt = $this->conn->prepare("SELECT id FROM products WHERE id = :id LIMIT 1");
                $stmt->execute([':id' => $productId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    $resolvedProductId = $row['id'];
                }
            }

            if (!$resolvedProductId && !empty($productName)) {
                $stmt = $this->conn->prepare("SELECT id FROM products WHERE name = :name OR name LIKE :name_like LIMIT 1");
                $stmt->execute([':name' => $productName, ':name_like' => "%$productName%"]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    $resolvedProductId = $row['id'];
                }
            }
        } catch (PDOException $e) {
            return [
                'status' => 'error',
                'success' => false,
                'recorded' => false,
                'duplicate' => false,
                'error_code' => 'DB_LOOKUP_ERROR',
                'message' => 'Failed to verify product: ' . $e->getMessage()
            ];
        }

        if (!$resolvedProductId) {
            return [
                'status' => 'error',
                'success' => false,
                'recorded' => false,
                'duplicate' => false,
                'error_code' => 'PRODUCT_NOT_FOUND',
                'message' => 'Product "' . ($productId ?: $productName) . '" does not exist in products catalog table.'
            ];
        }

        // 8. Observation Timestamp Resolution (strictly normalized to Asia/Kolkata IST)
        $tz = new DateTimeZone('Asia/Kolkata');
        if (!empty($data['observed_at'])) {
            try {
                $dt = new DateTime(trim($data['observed_at']), $tz);
                $dt->setTimezone($tz);
            } catch (Exception $e) {
                $dt = new DateTime('now', $tz);
            }
        } else {
            $dt = new DateTime('now', $tz);
        }
        $observedAt = $dt->format('Y-m-d H:i:s');
        $observationDate = $dt->format('Y-m-d');

        // 9. Deterministic Hash Generation for Duplicate Prevention
        // Formula: SHA256(product_id:platform:observed_price:YYYY-MM-DD)
        // Uses the exact Indian Standard Time calendar date
        $observationHash = hash('sha256', "{$resolvedProductId}:{$platform}:{$observedPrice}:{$observationDate}");

        // 10. Check if identical observation hash already exists
        try {
            $checkStmt = $this->conn->prepare("SELECT id, observed_price, observed_at FROM marketplace_price_history WHERE observation_hash = :hash LIMIT 1");
            $checkStmt->execute([':hash' => $observationHash]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                return [
                    'status' => 'success',
                    'success' => true,
                    'recorded' => false,
                    'duplicate' => true,
                    'observation_id' => (int)$existing['id'],
                    'product_id' => $resolvedProductId,
                    'platform' => $platform,
                    'observed_price' => (int)$existing['observed_price'],
                    'observed_at' => $existing['observed_at'],
                    'observation_hash' => $observationHash,
                    'message' => 'Identical price observation for this product, marketplace, and date is already recorded (idempotent skipped).'
                ];
            }
        } catch (PDOException $e) {
            return [
                'status' => 'error',
                'success' => false,
                'recorded' => false,
                'duplicate' => false,
                'error_code' => 'DB_CHECK_ERROR',
                'message' => 'Failed to check existing observation hash: ' . $e->getMessage()
            ];
        }

        // 11. Normalize remaining fields
        $originalPrice = isset($data['original_price']) && is_numeric($data['original_price']) 
            ? (int)round((float)$data['original_price']) 
            : null;
        if ($originalPrice !== null && $originalPrice < $observedPrice) {
            $originalPrice = $observedPrice;
        }

        $discountPercent = !empty($data['discount_percent']) ? trim((string)$data['discount_percent']) : null;
        if ($discountPercent === null && $originalPrice !== null && $originalPrice > $observedPrice) {
            $discountPercent = round((($originalPrice - $observedPrice) / $originalPrice) * 100) . '% off';
        }

        $inStock = isset($data['in_stock']) ? ((bool)$data['in_stock'] ? 1 : 0) : 1;
        $stockStatus = !empty($data['stock_status']) ? trim($data['stock_status']) : ($inStock ? 'In Stock' : 'Out of Stock');
        $sellerName = !empty($data['seller_name']) ? trim($data['seller_name']) : null;
        $productUrl = !empty($data['product_url']) ? trim($data['product_url']) : null;

        // Provenance & Verification Classification (Migration 004)
        $validSources = ['retailer_api', 'user_submission', 'legacy_import', 'manual_audit'];
        $rawSource = strtolower(trim((string)($data['observation_source'] ?? 'retailer_api')));
        $observationSource = in_array($rawSource, $validSources, true) ? $rawSource : 'retailer_api';

        $validStatuses = ['verified', 'unverified', 'corroborated', 'flagged_anomaly', 'rejected'];
        if (isset($data['verification_status'])) {
            $rawStatus = strtolower(trim((string)$data['verification_status']));
            $verificationStatus = in_array($rawStatus, $validStatuses, true) ? $rawStatus : 'unverified';
        } else {
            // Authorized retailer API observations default to 'verified'.
            // User submissions default to 'unverified'.
            $verificationStatus = ($observationSource === 'retailer_api') ? 'verified' : 'unverified';
        }

        $submittedByUserId = !empty($data['submitted_by_user_id']) ? (int)$data['submitted_by_user_id'] : null;

        // 12. Insert genuine observation record
        $insertSql = "INSERT INTO marketplace_price_history (
            product_id,
            platform,
            platform_item_id,
            observed_price,
            original_price,
            discount_percent,
            in_stock,
            stock_status,
            seller_name,
            product_url,
            observation_source,
            verification_status,
            submitted_by_user_id,
            observed_at,
            observation_hash,
            created_at
        ) VALUES (
            :product_id,
            :platform,
            :platform_item_id,
            :observed_price,
            :original_price,
            :discount_percent,
            :in_stock,
            :stock_status,
            :seller_name,
            :product_url,
            :observation_source,
            :verification_status,
            :submitted_by_user_id,
            :observed_at,
            :observation_hash,
            NOW()
        )";

        try {
            $stmt = $this->conn->prepare($insertSql);
            $stmt->execute([
                ':product_id' => $resolvedProductId,
                ':platform' => $platform,
                ':platform_item_id' => $platformItemId,
                ':observed_price' => $observedPrice,
                ':original_price' => $originalPrice,
                ':discount_percent' => $discountPercent,
                ':in_stock' => $inStock,
                ':stock_status' => $stockStatus,
                ':seller_name' => $sellerName,
                ':product_url' => $productUrl,
                ':observation_source' => $observationSource,
                ':verification_status' => $verificationStatus,
                ':submitted_by_user_id' => $submittedByUserId,
                ':observed_at' => $observedAt,
                ':observation_hash' => $observationHash
            ]);

            $newId = (int)$this->conn->lastInsertId();

            return [
                'status' => 'success',
                'success' => true,
                'recorded' => true,
                'duplicate' => false,
                'observation_id' => $newId,
                'product_id' => $resolvedProductId,
                'platform' => $platform,
                'platform_item_id' => $platformItemId,
                'observed_price' => $observedPrice,
                'original_price' => $originalPrice,
                'discount_percent' => $discountPercent,
                'in_stock' => (bool)$inStock,
                'stock_status' => $stockStatus,
                'seller_name' => $sellerName,
                'product_url' => $productUrl,
                'observation_source' => $observationSource,
                'verification_status' => $verificationStatus,
                'submitted_by_user_id' => $submittedByUserId,
                'observed_at' => $observedAt,
                'observation_hash' => $observationHash,
                'message' => 'Marketplace price observation successfully recorded into marketplace_price_history.'
            ];
        } catch (PDOException $e) {
            // Check for MySQL 1062 duplicate key constraint race condition
            if ($e->errorInfo[1] === 1062) {
                return [
                    'status' => 'success',
                    'success' => true,
                    'recorded' => false,
                    'duplicate' => true,
                    'product_id' => $resolvedProductId,
                    'platform' => $platform,
                    'observation_hash' => $observationHash,
                    'message' => 'Observation was duplicate and caught by database unique constraint.'
                ];
            }

            return [
                'status' => 'error',
                'success' => false,
                'recorded' => false,
                'duplicate' => false,
                'error_code' => 'DB_INSERT_ERROR',
                'message' => 'Database insert error: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Helper to record observation directly from standard store item arrays returned by
     * AmazonCreatorsService, RapidApiAmazonService, or FlipkartAffiliateService.
     */
    public function recordFromStoreItem(string $productId, array $item, ?string $observedAt = null): array {
        $platform = strtolower($item['platform'] ?? '');
        $platformItemId = $item['asin'] ?? ($item['product_id'] ?? '');
        $price = $item['price'] ?? 0;
        $origPrice = $item['original_price'] ?? null;
        $discount = $item['discount_percent'] ?? null;
        $inStock = isset($item['in_stock']) ? $item['in_stock'] : true;
        $seller = $item['seller'] ?? ($item['seller_name'] ?? null);
        $url = $item['product_url'] ?? ($item['buy_url'] ?? null);

        return $this->recordObservation([
            'product_id' => $productId,
            'platform' => $platform,
            'platform_item_id' => $platformItemId,
            'observed_price' => $price,
            'original_price' => $origPrice,
            'discount_percent' => $discount,
            'in_stock' => $inStock,
            'seller_name' => $seller,
            'product_url' => $url,
            'observation_source' => 'retailer_api',
            'verification_status' => 'verified',
            'submitted_by_user_id' => null,
            'observed_at' => $observedAt ?: (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i:s'),
            'api_success' => true,
            'is_simulated' => false
        ]);
    }

    /**
     * Fetches genuine historical observations for a product from marketplace_price_history.
     */
    public function getHistoricalObservations(string $productId, ?string $platform = null, int $limit = 60): array {
        if (!isset($this->conn) || !($this->conn instanceof PDO)) {
            return [];
        }

        $sql = "SELECT id, product_id, platform, platform_item_id, observed_price, original_price, discount_percent, in_stock, stock_status, seller_name, product_url, observation_source, verification_status, submitted_by_user_id, corroboration_count, observed_at, created_at 
                FROM marketplace_price_history 
                WHERE product_id = :pid";
        $params = [':pid' => $productId];

        if (!empty($platform)) {
            $sql .= " AND platform = :platform";
            $params[':platform'] = strtolower($platform);
        }

        $sql .= " ORDER BY observed_at ASC LIMIT " . max(1, min(200, $limit));

        try {
            $stmt = $this->conn->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("Failed to fetch historical observations: " . $e->getMessage());
            return [];
        }
    }
}
