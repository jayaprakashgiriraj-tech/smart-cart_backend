<?php
// C:\xampp\htdocs\smartcart_backend\price_tracking\submit_observation.php
// SMART CART AI - Authenticated User Price Submission Endpoint
// 
// Architectural Guarantees:
// 1. POST only with Bearer token authentication via auth/auth_helper.php.
// 2. User identity derived strictly from authenticated token; client-supplied user_id is ignored.
// 3. Zero outbound HTTP requests: static regex validation only, no cURL/SSRF exposure.
// 4. Strict provenance: always 'user_submission' + 'unverified' (or 'corroborated').
// 5. Community observations are isolated and never trigger PriceAlertTriggerEngine alerts.
// 6. Concurrency-safe transactions, 1-hour replay protection, and 5-submission/hour rate limiting.

header("Content-Type: application/json; charset=UTF-8");

if (!defined('TEST_RUNNER_ACTIVE')) {
    require_once __DIR__ . '/../config/db.php';
    require_once __DIR__ . '/../auth/auth_helper.php';
}

class UserPriceSubmissionService {
    private PDO $conn;
    private $beforeInsertHook = null;

    public function __construct(PDO $conn) {
        $this->conn = $conn;
    }

    /**
     * Optional hook for testing concurrency race conditions deterministically.
     */
    public function setBeforeInsertHook(?callable $hook): void {
        $this->beforeInsertHook = $hook;
    }

    /**
     * Statically parses and validates retailer URLs.
     * Zero outbound HTTP requests are performed.
     */
    public function parseAndValidateUrl(string $url): array {
        $trimmedUrl = trim($url);
        if (empty($trimmedUrl)) {
            return [
                'valid' => false,
                'http_code' => 400,
                'error_code' => 'MISSING_URL',
                'message' => 'Product URL is required.'
            ];
        }

        // 1. Detect and reject URL shorteners
        $parsed = parse_url($trimmedUrl);
        if (!$parsed || empty($parsed['host'])) {
            return [
                'valid' => false,
                'http_code' => 422,
                'error_code' => 'MALFORMED_URL',
                'message' => 'Malformed or invalid URL.'
            ];
        }

        $host = strtolower($parsed['host']);

        // Check for URL shorteners
        $shortenerHosts = [
            'amzn.to', 'amzn.in', 'fkrt.it', 'bit.ly', 'tinyurl.com',
            't.co', 'goo.gl', 'cutt.ly', 'is.gd', 'buff.ly', 'ow.ly'
        ];
        if (in_array($host, $shortenerHosts, true)) {
            return [
                'valid' => false,
                'http_code' => 422,
                'error_code' => 'SHORTENED_URL_FORBIDDEN',
                'message' => 'Shortened URLs (e.g. amzn.to, fkrt.it) are forbidden. Please submit the direct canonical product page link.'
            ];
        }

        // 2. Allowed domain check
        $amazonHosts = ['amazon.in', 'www.amazon.in'];
        $flipkartHosts = ['flipkart.com', 'www.flipkart.com'];

        if (in_array($host, $amazonHosts, true)) {
            // Amazon India URL validation
            // Match ASIN (10 alphanumeric characters starting with B0 or digits)
            $path = $parsed['path'] ?? '';
            if (preg_match('~/(?:dp|d|gp/product|(?:[a-zA-Z0-9\-_%]+/)?dp)/([B0-9][A-Z0-9]{9})(?:[/?#]|$)~i', $path, $matches)) {
                $asin = strtoupper($matches[1]);
                return [
                    'valid' => true,
                    'platform' => 'amazon',
                    'platform_item_id' => $asin,
                    'canonical_url' => "https://www.amazon.in/dp/{$asin}"
                ];
            }

            return [
                'valid' => false,
                'http_code' => 422,
                'error_code' => 'INVALID_AMAZON_PRODUCT_URL',
                'message' => 'URL must be a direct Amazon India product link containing a valid ASIN (e.g. amazon.in/dp/B08QTYYNDN).'
            ];
        }

        if (in_array($host, $flipkartHosts, true)) {
            // Flipkart URL validation
            // Match PID / FSN (e.g. itm... or 16 alphanumeric characters)
            $path = $parsed['path'] ?? '';
            if (preg_match('~/(?:[a-zA-Z0-9\-_%]+/)?p/([a-zA-Z0-9]{16}|itm[a-zA-Z0-9]{13,17})(?:[/?#]|$)~i', $path, $matches)) {
                $pid = $matches[1];
                return [
                    'valid' => true,
                    'platform' => 'flipkart',
                    'platform_item_id' => $pid,
                    'canonical_url' => "https://www.flipkart.com/p/{$pid}"
                ];
            }

            return [
                'valid' => false,
                'http_code' => 422,
                'error_code' => 'INVALID_FLIPKART_PRODUCT_URL',
                'message' => 'URL must be a direct Flipkart product link containing a valid PID (e.g. flipkart.com/p/itm...).'
            ];
        }

        return [
            'valid' => false,
            'http_code' => 422,
            'error_code' => 'UNSUPPORTED_RETAILER_DOMAIN',
            'message' => 'Only direct product URLs from amazon.in and flipkart.com are supported.'
        ];
    }

    /**
     * Validates product exists in products catalog table.
     */
    public function validateProduct(string $productId): ?array {
        $stmt = $this->conn->prepare("SELECT id, name, numeric_price, price_text FROM products WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Checks whether Migration 005 offer-context columns exist on user_price_submissions.
     */
    public function hasOfferContextColumns(): bool {
        try {
            $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $this->conn->query("PRAGMA table_info(user_price_submissions)");
                $cols = array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN, 1));
            } else {
                $stmt = $this->conn->query("SHOW COLUMNS FROM `user_price_submissions`");
                $cols = array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));
            }
            return in_array('is_prime_offer', $cols, true) && in_array('coupon_discount_text', $cols, true);
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Strictly parses boolean inputs without unsafe PHP (bool)"false" coercion.
     * Accepts only JSON bool (true/false), int (1/0), or strings "true"/"false"/"1"/"0".
     */
    public function parseStrictBoolean($raw, string $fieldName): array {
        if (is_bool($raw)) {
            return ['valid' => true, 'value' => $raw ? 1 : 0];
        }
        if (is_int($raw)) {
            if ($raw === 1 || $raw === 0) {
                return ['valid' => true, 'value' => $raw];
            }
        } elseif (is_string($raw)) {
            $normalized = strtolower(trim($raw));
            if ($normalized === 'true' || $normalized === '1') {
                return ['valid' => true, 'value' => 1];
            }
            if ($normalized === 'false' || $normalized === '0') {
                return ['valid' => true, 'value' => 0];
            }
        }

        return [
            'valid' => false,
            'http_code' => 422,
            'error_code' => 'INVALID_BOOLEAN_VALUE',
            'message' => "Field '{$fieldName}' must be a valid boolean (true/false or 1/0)."
        ];
    }

    /**
     * Validates optional coupon/discount plain-text field (max 255 chars, no HTML/control chars).
     */
    public function parseCouponDiscountText($raw): array {
        if ($raw === null) {
            return ['valid' => true, 'value' => null];
        }
        if (!is_string($raw)) {
            return [
                'valid' => false,
                'http_code' => 422,
                'error_code' => 'INVALID_COUPON_TEXT',
                'message' => 'coupon_discount_text must be a plain-text string.'
            ];
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return ['valid' => true, 'value' => null];
        }

        if (preg_match('/[\x00-\x1F\x7F<>]/u', $trimmed)) {
            return [
                'valid' => false,
                'http_code' => 422,
                'error_code' => 'INVALID_COUPON_TEXT',
                'message' => 'coupon_discount_text cannot contain HTML tags or control characters.'
            ];
        }

        if (mb_strlen($trimmed, 'UTF-8') > 255) {
            return [
                'valid' => false,
                'http_code' => 422,
                'error_code' => 'COUPON_TEXT_TOO_LONG',
                'message' => 'coupon_discount_text must not exceed 255 characters.'
            ];
        }

        return ['valid' => true, 'value' => $trimmed];
    }

    /**
     * Checks 1-hour identical submission replay protection.
     */
    public function checkReplay(int $userId, string $productId, string $platform, int $price): ?array {
        $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);
        $oneHourAgoSql = ($driver === 'sqlite')
            ? "datetime('now', '-1 hour')"
            : "(NOW() - INTERVAL 1 HOUR)";

        $stmt = $this->conn->prepare("
            SELECT id, observation_id, submission_status, submitted_at 
            FROM user_price_submissions 
            WHERE user_id = :uid 
              AND product_id = :pid 
              AND platform = :platform 
              AND observed_price = :price 
              AND submitted_at >= {$oneHourAgoSql}
            LIMIT 1
        ");
        $stmt->execute([
            ':uid' => $userId,
            ':pid' => $productId,
            ':platform' => $platform,
            ':price' => $price
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Checks hourly rate limit (max 5 valid submissions per user per rolling hour).
     */
    public function checkRateLimit(int $userId): bool {
        $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);
        $oneHourAgoSql = ($driver === 'sqlite')
            ? "datetime('now', '-1 hour')"
            : "(NOW() - INTERVAL 1 HOUR)";

        $stmt = $this->conn->prepare("
            SELECT COUNT(*) as sub_count 
            FROM user_price_submissions 
            WHERE user_id = :uid 
              AND submitted_at >= {$oneHourAgoSql} 
              AND submission_status IN ('accepted', 'quarantined_anomaly')
        ");
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $count = (int)($row['sub_count'] ?? 0);

        return $count < 5;
    }

    /**
     * Core submission handler.
     * Enforces atomic transaction, corroboration logic, and fail-closed state.
     */
    public function processSubmission(int $userId, array $data): array {
        // 1. Validate product_id
        $productId = trim((string)($data['product_id'] ?? ''));
        if (empty($productId)) {
            return [
                'status' => 'error',
                'success' => false,
                'http_code' => 400,
                'error_code' => 'MISSING_PRODUCT_ID',
                'message' => 'product_id is required.'
            ];
        }

        // 2. Validate URL and extract platform / canonical form
        $rawUrl = (string)($data['url'] ?? ($data['product_url'] ?? ''));
        $urlResult = $this->parseAndValidateUrl($rawUrl);
        if (!$urlResult['valid']) {
            return [
                'status' => 'error',
                'success' => false,
                'http_code' => $urlResult['http_code'],
                'error_code' => $urlResult['error_code'],
                'message' => $urlResult['message']
            ];
        }

        $platform = $urlResult['platform'];
        $platformItemId = $urlResult['platform_item_id'];
        $canonicalUrl = $urlResult['canonical_url'];

        // 3. Validate currency (strictly INR)
        $currency = strtoupper(trim((string)($data['currency'] ?? 'INR')));
        if ($currency !== 'INR') {
            return [
                'status' => 'error',
                'success' => false,
                'http_code' => 422,
                'error_code' => 'UNSUPPORTED_CURRENCY',
                'message' => 'Only INR currency is supported.'
            ];
        }

        // 4. Validate Price bounds (positive, between ₹10 and ₹10,000,000)
        $rawPrice = $data['price'] ?? ($data['observed_price'] ?? null);
        if ($rawPrice === null || $rawPrice === '') {
            return [
                'status' => 'error',
                'success' => false,
                'http_code' => 400,
                'error_code' => 'MISSING_PRICE',
                'message' => 'observed_price is required.'
            ];
        }

        $cleanPriceStr = str_replace(['₹', 'INR', ',', ' '], '', (string)$rawPrice);
        $priceFloat = filter_var($cleanPriceStr, FILTER_VALIDATE_FLOAT);
        if ($priceFloat === false || $priceFloat < 10.0 || $priceFloat > 10000000.0) {
            return [
                'status' => 'error',
                'success' => false,
                'http_code' => 422,
                'error_code' => 'INVALID_PRICE_BOUNDS',
                'message' => 'Observed price must be a valid number between ₹10 and ₹10,000,000.'
            ];
        }
        $observedPrice = (int)round($priceFloat);

        // 4b. Strictly validate boolean inputs (in_stock and optional is_prime_offer)
        $inStock = 1;
        if (array_key_exists('in_stock', $data) && $data['in_stock'] !== null) {
            $boolRes = $this->parseStrictBoolean($data['in_stock'], 'in_stock');
            if (!$boolRes['valid']) {
                return [
                    'status' => 'error',
                    'success' => false,
                    'http_code' => $boolRes['http_code'],
                    'error_code' => $boolRes['error_code'],
                    'message' => $boolRes['message']
                ];
            }
            $inStock = $boolRes['value'];
        }

        $isPrimeOffer = 0;
        if (array_key_exists('is_prime_offer', $data) && $data['is_prime_offer'] !== null) {
            $primeRes = $this->parseStrictBoolean($data['is_prime_offer'], 'is_prime_offer');
            if (!$primeRes['valid']) {
                return [
                    'status' => 'error',
                    'success' => false,
                    'http_code' => $primeRes['http_code'],
                    'error_code' => $primeRes['error_code'],
                    'message' => $primeRes['message']
                ];
            }
            $isPrimeOffer = $primeRes['value'];
        }

        // 4c. Validate optional coupon_discount_text as bounded plain text
        $couponDiscountText = null;
        if (array_key_exists('coupon_discount_text', $data)) {
            $couponRes = $this->parseCouponDiscountText($data['coupon_discount_text']);
            if (!$couponRes['valid']) {
                return [
                    'status' => 'error',
                    'success' => false,
                    'http_code' => $couponRes['http_code'],
                    'error_code' => $couponRes['error_code'],
                    'message' => $couponRes['message']
                ];
            }
            $couponDiscountText = $couponRes['value'];
        }

        // 5. Verify product exists in catalog
        $product = $this->validateProduct($productId);
        if (!$product) {
            return [
                'status' => 'error',
                'success' => false,
                'http_code' => 404,
                'error_code' => 'PRODUCT_NOT_FOUND',
                'message' => "Product '{$productId}' does not exist in catalog."
            ];
        }

        // 5b. Fail-safe schema compatibility check for Migration 005 offer context columns
        $hasOfferContextColumns = $this->hasOfferContextColumns();
        if (!$hasOfferContextColumns && ($isPrimeOffer === 1 || $couponDiscountText !== null)) {
            return [
                'status' => 'error',
                'success' => false,
                'http_code' => 503,
                'error_code' => 'OFFER_CONTEXT_SCHEMA_UNAVAILABLE',
                'message' => 'Prime and coupon offer context cannot be persisted until database Migration 005 is applied.'
            ];
        }

        // 6. Check 1-hour identical submission replay protection
        $replay = $this->checkReplay($userId, $productId, $platform, $observedPrice);
        if ($replay) {
            return [
                'status' => 'success',
                'success' => true,
                'http_code' => 200,
                'replayed' => true,
                'submission_id' => (int)$replay['id'],
                'observation_id' => $replay['observation_id'] !== null ? (int)$replay['observation_id'] : null,
                'product_id' => $productId,
                'platform' => $platform,
                'observed_price' => $observedPrice,
                'submission_status' => $replay['submission_status'] ?? 'accepted',
                'offer_context_persisted' => $hasOfferContextColumns,
                'message' => 'Identical price observation was already submitted recently by you. Replay skipped.'
            ];
        }

        // 7. Check hourly rate limit (max 5 valid submissions/hour)
        if (!$this->checkRateLimit($userId)) {
            return [
                'status' => 'error',
                'success' => false,
                'http_code' => 429,
                'error_code' => 'RATE_LIMIT_EXCEEDED',
                'message' => 'Submission rate limit exceeded. Authenticated users may submit at most 5 observations per hour.',
                'retry_after_seconds' => 1800
            ];
        }

        // 8. Anomaly detection vs catalog baseline
        $catalogPrice = (int)$product['numeric_price'];
        $variance = ($catalogPrice > 0) ? abs($observedPrice - $catalogPrice) / $catalogPrice : 0;
        $isAnomaly = ($variance > 0.35); // Variance exceeds ±35%
        $submissionStatus = $isAnomaly ? 'quarantined_anomaly' : 'accepted';

        $stockStatus = $inStock ? 'In Stock' : 'Out of Stock';
        $sellerName = !empty($data['seller_name']) ? substr(trim((string)$data['seller_name']), 0, 150) : null;

        // 9. Atomic Database Transaction
        $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);
        $oneHourAgoSql = ($driver === 'sqlite')
            ? "datetime('now', '-1 hour')"
            : "(NOW() - INTERVAL 1 HOUR)";
        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "NOW()";

        try {
            $this->conn->beginTransaction();

            // Insert audit record into user_price_submissions (schema-aware for Migration 005)
            if ($hasOfferContextColumns) {
                $subStmt = $this->conn->prepare("
                    INSERT INTO user_price_submissions (
                        user_id, product_id, platform, observed_price, 
                        observation_id, canonical_url, is_prime_offer, coupon_discount_text,
                        submission_status, submitted_at, created_at
                    ) VALUES (
                        :uid, :pid, :platform, :price, 
                        NULL, :url, :is_prime, :coupon_text,
                        :status, {$nowSql}, {$nowSql}
                    )
                ");
                $subStmt->execute([
                    ':uid' => $userId,
                    ':pid' => $productId,
                    ':platform' => $platform,
                    ':price' => $observedPrice,
                    ':url' => $canonicalUrl,
                    ':is_prime' => $isPrimeOffer,
                    ':coupon_text' => $couponDiscountText,
                    ':status' => $submissionStatus
                ]);
            } else {
                $subStmt = $this->conn->prepare("
                    INSERT INTO user_price_submissions (
                        user_id, product_id, platform, observed_price, 
                        observation_id, canonical_url, submission_status, submitted_at, created_at
                    ) VALUES (
                        :uid, :pid, :platform, :price, 
                        NULL, :url, :status, {$nowSql}, {$nowSql}
                    )
                ");
                $subStmt->execute([
                    ':uid' => $userId,
                    ':pid' => $productId,
                    ':platform' => $platform,
                    ':price' => $observedPrice,
                    ':url' => $canonicalUrl,
                    ':status' => $submissionStatus
                ]);
            }
            $submissionId = (int)$this->conn->lastInsertId();

            // Strict Concurrency-Safe Rate Limit Check (counts both accepted and quarantined anomalies)
            $rateCheckStmt = $this->conn->prepare("
                SELECT COUNT(*) as sub_count 
                FROM user_price_submissions 
                WHERE user_id = :uid 
                  AND submitted_at >= {$oneHourAgoSql} 
                  AND submission_status IN ('accepted', 'quarantined_anomaly')
            ");
            $rateCheckStmt->execute([':uid' => $userId]);
            $rateRow = $rateCheckStmt->fetch(PDO::FETCH_ASSOC);
            $recentCount = (int)($rateRow['sub_count'] ?? 0);

            if ($recentCount > 5) {
                // Concurrency burst exceeded the hourly limit. Roll back and return 429.
                $this->conn->rollBack();
                return [
                    'status' => 'error',
                    'success' => false,
                    'http_code' => 429,
                    'error_code' => 'RATE_LIMIT_EXCEEDED',
                    'message' => 'Submission rate limit exceeded. Authenticated users may submit at most 5 observations per hour.',
                    'retry_after_seconds' => 1800
                ];
            }

            // If quarantined as anomaly, commit and do not publish to marketplace_price_history
            if ($submissionStatus === 'quarantined_anomaly') {
                $this->conn->commit();
                return [
                    'status' => 'success',
                    'success' => true,
                    'http_code' => 201,
                    'submission_id' => $submissionId,
                    'observation_id' => null,
                    'product_id' => $productId,
                    'platform' => $platform,
                    'observed_price' => $observedPrice,
                    'currency' => 'INR',
                    'canonical_url' => $canonicalUrl,
                    'submission_status' => 'quarantined_anomaly',
                    'offer_context_persisted' => $hasOfferContextColumns,
                    'is_prime_offer' => $hasOfferContextColumns ? (bool)$isPrimeOffer : false,
                    'coupon_discount_text' => $hasOfferContextColumns ? $couponDiscountText : null,
                    'message' => 'Observation recorded for review due to significant price variance from catalog baseline.'
                ];
            }

            // Normal accepted submission: resolve or insert canonical marketplace_price_history row
            $tz = new DateTimeZone('Asia/Kolkata');
            $todayIST = (new DateTime('now', $tz))->format('Y-m-d');
            $observationHash = hash('sha256', "{$productId}:{$platform}:{$observedPrice}:{$todayIST}");

            $obsStmt = $this->conn->prepare("
                SELECT id, observation_source, verification_status, submitted_by_user_id, corroboration_count 
                FROM marketplace_price_history 
                WHERE observation_hash = :hash 
                LIMIT 1
            ");
            $obsStmt->execute([':hash' => $observationHash]);
            $existingObs = $obsStmt->fetch(PDO::FETCH_ASSOC);

            $observationId = null;
            $finalVerificationStatus = 'unverified';
            $corroborationCount = 1;

            if (!$existingObs) {
                try {
                    // Attempt to insert new canonical unverified observation
                    $insObsStmt = $this->conn->prepare("
                        INSERT INTO marketplace_price_history (
                            product_id, platform, observation_source, verification_status, 
                            submitted_by_user_id, corroboration_count, platform_item_id, 
                            observed_price, in_stock, stock_status, seller_name, product_url, 
                            observed_at, observation_hash, created_at
                        ) VALUES (
                            :pid, :platform, 'user_submission', 'unverified', 
                            :uid, 1, :platform_item_id, 
                            :price, :in_stock, :stock_status, :seller_name, :product_url, 
                            {$nowSql}, :hash, {$nowSql}
                        )
                    ");
                    if ($this->beforeInsertHook !== null) {
                        ($this->beforeInsertHook)($observationHash);
                    }

                    $insObsStmt->execute([
                        ':pid' => $productId,
                        ':platform' => $platform,
                        ':uid' => $userId,
                        ':platform_item_id' => $platformItemId,
                        ':price' => $observedPrice,
                        ':in_stock' => $inStock,
                        ':stock_status' => $stockStatus,
                        ':seller_name' => $sellerName,
                        ':product_url' => $canonicalUrl,
                        ':hash' => $observationHash
                    ]);
                    $observationId = (int)$this->conn->lastInsertId();
                    $finalVerificationStatus = 'unverified';
                    $corroborationCount = 1;
                } catch (PDOException $e) {
                    // Handle duplicate-key race condition on observation_hash (SQLSTATE 23000 / MySQL 1062 / SQLite 19)
                    $errorCode = (int)($e->errorInfo[1] ?? 0);
                    $sqlState = (string)$e->getCode();
                    $msg = $e->getMessage();
                    $isDuplicateHash = ($sqlState === '23000' || $errorCode === 1062 || $errorCode === 19 || strpos($msg, 'UNIQUE constraint failed') !== false);

                    if ($isDuplicateHash) {
                        // Another concurrent transaction inserted the canonical observation first.
                        // Safely retrieve the existing observation and proceed to corroboration linking.
                        $obsStmt->execute([':hash' => $observationHash]);
                        $existingObs = $obsStmt->fetch(PDO::FETCH_ASSOC);
                        if (!$existingObs) {
                            throw $e;
                        }
                    } else {
                        throw $e;
                    }
                }
            }

            if ($existingObs) {
                $observationId = (int)$existingObs['id'];

                // Link this submission to the canonical observation
                $linkStmt = $this->conn->prepare("UPDATE user_price_submissions SET observation_id = :obs_id WHERE id = :sub_id");
                $linkStmt->execute([':obs_id' => $observationId, ':sub_id' => $submissionId]);

                // Count distinct users who submitted accepted prices linked to this observation
                $countStmt = $this->conn->prepare("
                    SELECT COUNT(DISTINCT user_id) as distinct_users 
                    FROM user_price_submissions 
                    WHERE observation_id = :obs_id AND submission_status = 'accepted'
                ");
                $countStmt->execute([':obs_id' => $observationId]);
                $countRow = $countStmt->fetch(PDO::FETCH_ASSOC);
                $distinctUsers = (int)($countRow['distinct_users'] ?? 1);

                $corroborationCount = max((int)$existingObs['corroboration_count'], $distinctUsers);

                // Corroboration promotion: if >= 2 distinct users and currently 'unverified'
                if ($existingObs['verification_status'] === 'unverified') {
                    if ($distinctUsers >= 2) {
                        $finalVerificationStatus = 'corroborated';
                    } else {
                        $finalVerificationStatus = 'unverified';
                    }
                    $updStmt = $this->conn->prepare("
                        UPDATE marketplace_price_history 
                        SET corroboration_count = :count, verification_status = :status 
                        WHERE id = :obs_id
                    ");
                    $updStmt->execute([
                        ':count' => $corroborationCount,
                        ':status' => $finalVerificationStatus,
                        ':obs_id' => $observationId
                    ]);
                } else {
                    // Do not downgrade 'verified' (from trusted provider) or already 'corroborated'
                    $finalVerificationStatus = $existingObs['verification_status'];
                    $updStmt = $this->conn->prepare("
                        UPDATE marketplace_price_history 
                        SET corroboration_count = :count 
                        WHERE id = :obs_id
                    ");
                    $updStmt->execute([
                        ':count' => $corroborationCount,
                        ':obs_id' => $observationId
                    ]);
                }
            } else {
                // Initial insertion succeeded: link this submission to the newly created canonical observation
                $linkStmt = $this->conn->prepare("UPDATE user_price_submissions SET observation_id = :obs_id WHERE id = :sub_id");
                $linkStmt->execute([':obs_id' => $observationId, ':sub_id' => $submissionId]);
            }

            $this->conn->commit();

            return [
                'status' => 'success',
                'success' => true,
                'http_code' => 201,
                'submission_id' => $submissionId,
                'observation_id' => $observationId,
                'product_id' => $productId,
                'platform' => $platform,
                'observed_price' => $observedPrice,
                'currency' => 'INR',
                'canonical_url' => $canonicalUrl,
                'observation_source' => 'user_submission',
                'verification_status' => $finalVerificationStatus,
                'corroboration_count' => $corroborationCount,
                'is_corroborated' => ($finalVerificationStatus === 'corroborated'),
                'submission_status' => 'accepted',
                'offer_context_persisted' => $hasOfferContextColumns,
                'is_prime_offer' => $hasOfferContextColumns ? (bool)$isPrimeOffer : false,
                'coupon_discount_text' => $hasOfferContextColumns ? $couponDiscountText : null,
                'message' => ($finalVerificationStatus === 'corroborated')
                    ? 'Price observation corroborated by multiple independent users.'
                    : 'Price observation successfully recorded.'
            ];

        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            error_log("UserPriceSubmissionService DB error: " . $e->getMessage());

            return [
                'status' => 'error',
                'success' => false,
                'http_code' => 500,
                'error_code' => 'INTERNAL_ERROR',
                'message' => 'An internal database error occurred while recording the observation.'
            ];
        }
    }
}

/**
 * HTTP entrypoint handler.
 */
function handleUserPriceSubmissionEndpoint(PDO $conn): void {
    // 1. Method check: POST only
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'error_code' => 'METHOD_NOT_ALLOWED',
            'message' => 'Only POST requests are permitted.'
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // 2. Payload size check (max 16 KB)
    $rawInput = file_get_contents('php://input', false, null, 0, 16385);
    if (strlen($rawInput) > 16384) {
        http_response_code(413);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'error_code' => 'PAYLOAD_TOO_LARGE',
            'message' => 'Request payload exceeds maximum allowed size of 16 KB.'
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // 3. JSON parsing check
    $data = json_decode($rawInput, true);
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'error_code' => 'INVALID_JSON_BODY',
            'message' => 'Malformed or invalid JSON payload.'
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // 4. Authenticate via Bearer token (derives user_id strictly from database token hash)
    // getAuthenticatedUserId exits with HTTP 401 if token is missing, invalid, expired, or revoked
    $userId = getAuthenticatedUserId($conn);

    // 5. Process submission
    $service = new UserPriceSubmissionService($conn);
    $result = $service->processSubmission($userId, $data);

    $httpCode = $result['http_code'] ?? 200;
    unset($result['http_code']);

    http_response_code($httpCode);
    echo json_encode($result, JSON_UNESCAPED_SLASHES);
    exit;
}

// Execute when invoked directly as an HTTP endpoint
if (!defined('TEST_RUNNER_ACTIVE') && (php_sapi_name() !== 'cli' || (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)))) {
    global $conn;
    if (isset($conn) && $conn instanceof PDO) {
        handleUserPriceSubmissionEndpoint($conn);
    }
}
