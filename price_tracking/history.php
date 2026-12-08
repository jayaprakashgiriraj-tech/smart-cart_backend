<?php
/**
 * Smart Cart AI - Historical Price API
 *
 * Retrieves authentic, verified marketplace price observations from
 * `marketplace_price_history` table for Amazon, Flipkart, or all platforms.
 *
 * STRICT INTEGRITY GUARANTEES:
 * 1. Retrieves only genuine observations from `marketplace_price_history`.
 * 2. Never creates, modifies, or deletes records inside a GET request.
 * 3. Never generates synthetic, estimated, or mathematical historical prices.
 * 4. Never inserts today's catalog price into historical data unless an actual observation exists.
 * 5. Returns empty history array if no observations exist (status: 'no_history').
 * 6. Returns actual count without synthesizing points if only 1 or 2 records exist (status: 'insufficient_history').
 * 7. Supports independent platform filtering ('amazon', 'flipkart', or 'all').
 * 8. Maintains backward compatibility for Android clients (product object and history array formatting).
 */

if (!defined('TEST_RUNNER_ACTIVE')) {
    header("Content-Type: application/json; charset=UTF-8");
    header("Access-Control-Allow-Origin: *");
    header("Access-Control-Allow-Methods: GET, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type");

    if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "OPTIONS") {
        http_response_code(200);
        exit;
    }

    if (($_SERVER["REQUEST_METHOD"] ?? "GET") !== "GET") {
        http_response_code(405);
        echo json_encode([
            "status" => "error",
            "success" => false,
            "error_code" => "METHOD_NOT_ALLOWED",
            "message" => "Method not allowed. Only GET requests are permitted."
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    require_once __DIR__ . '/../config/db.php';
}

class PriceHistoryService {
    private PDO $conn;

    public function __construct(PDO $conn) {
        $this->conn = $conn;
    }

    /**
     * Returns available columns on marketplace_price_history so provenance
     * selection handles partially-migrated or legacy schemas without inventing data.
     */
    private function getHistoryColumns(): array {
        try {
            $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $this->conn->query("PRAGMA table_info(marketplace_price_history)");
                return array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN, 1));
            }
            $stmt = $this->conn->query("SHOW COLUMNS FROM `marketplace_price_history`");
            return array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));
        } catch (Exception $e) {
            return [];
        }
    }

    /**
     * Retrieves historical price observations with provenance metadata and newest-100 chronological ordering.
     */
    public function getProductHistory(string $rawSearch, string $platformParam = 'all'): array {
        $normalizedPlatformParam = strtolower(trim($platformParam));
        $platformFilter = in_array($normalizedPlatformParam, ['amazon', 'flipkart'], true) ? $normalizedPlatformParam : null;

        try {
            // 1. Resolve product identity from `products` catalog
            $pStmt = $this->conn->prepare("SELECT id, name, price_text, numeric_price, brand, category_name FROM products WHERE id = :search1 OR name = :search2 OR name LIKE :likeSearch LIMIT 1");
            $pStmt->execute([
                ':search1' => $rawSearch,
                ':search2' => $rawSearch,
                ':likeSearch' => "%$rawSearch%"
            ]);
            $prod = $pStmt->fetch(PDO::FETCH_ASSOC);

            if (!$prod) {
                return [
                    "http_code" => 404,
                    "status" => "error",
                    "success" => false,
                    "error_code" => "PRODUCT_NOT_FOUND",
                    "message" => "Product not found for identifier: $rawSearch"
                ];
            }

            $pid = $prod['id'];
            $cur = (int)$prod['numeric_price'];

            // 2. Inspect schema for available provenance columns (never select submitted_by_user_id)
            $availableCols = $this->getHistoryColumns();
            $selectCols = [
                'id',
                'product_id',
                'platform',
                'platform_item_id',
                'observed_price',
                'original_price',
                'discount_percent',
                'in_stock',
                'stock_status',
                'seller_name',
                'product_url',
                'observed_at',
                'created_at'
            ];

            foreach (['observation_source', 'verification_status', 'corroboration_count', 'submission_status'] as $optCol) {
                if (in_array($optCol, $availableCols, true)) {
                    $selectCols[] = $optCol;
                }
            }

            // 3. Query newest 100 genuine historical price observations deterministically
            $sql = "SELECT " . implode(', ', $selectCols) . "
                    FROM marketplace_price_history
                    WHERE product_id = :pid";
            $params = [':pid' => $pid];

            if ($platformFilter !== null) {
                $sql .= " AND platform = :platform";
                $params[':platform'] = $platformFilter;
            }

            $sql .= " ORDER BY observed_at DESC, id DESC LIMIT 100";

            $hStmt = $this->conn->prepare($sql);
            $hStmt->execute($params);
            $dbRowsDesc = $hStmt->fetchAll(PDO::FETCH_ASSOC);

            // Reverse into ascending chronological order for charting & consistent stats
            $dbRows = array_reverse($dbRowsDesc);
            $recordCount = count($dbRows);

            // 4. Process historical observations without any synthetic math
            $history = [];
            $lowest = null;
            $highest = null;
            $lowestDate = null;
            $highestDate = null;
            $earliestObservation = null;
            $latestObservation = null;
            $savings = 0;
            $savingsPercent = 0;

            if ($recordCount === 0) {
                $historyStatus = "no_history";
                $lastUpdatedText = "No historical price observations recorded yet";
            } else {
                $earliestObservation = $dbRows[0]['observed_at'];
                $latestObservation = $dbRows[$recordCount - 1]['observed_at'];
                $lastUpdatedText = "Last observed on " . date('j M Y, h:i A', strtotime($latestObservation));

                // Evaluate historical status
                if ($recordCount < 3) {
                    $historyStatus = "insufficient_history";
                } else {
                    $historyStatus = "available";
                }

                $prices = array_map('intval', array_column($dbRows, 'observed_price'));
                $lowest = min($prices);
                $highest = max($prices);

                foreach ($dbRows as $row) {
                    $p = (int)$row['observed_price'];
                    $obsAt = $row['observed_at'];
                    $time = strtotime($obsAt);
                    $dateStr = date('Y-m-d', $time);
                    $labelStr = date('j M', $time);

                    if ($p === $lowest && $lowestDate === null) {
                        $lowestDate = date('j M', $time);
                    }
                    if ($p === $highest && $highestDate === null) {
                        $highestDate = date('j M', $time);
                    }

                    $obsSource = array_key_exists('observation_source', $row) ? $row['observation_source'] : null;
                    $verStatus = array_key_exists('verification_status', $row) ? $row['verification_status'] : null;
                    $corrCount = (array_key_exists('corroboration_count', $row) && $row['corroboration_count'] !== null)
                        ? (int)$row['corroboration_count']
                        : null;
                    $subStatus = array_key_exists('submission_status', $row) ? $row['submission_status'] : null;

                    $history[] = [
                        "id" => (int)$row['id'],
                        "platform" => $row['platform'],
                        "platform_item_id" => $row['platform_item_id'],
                        "recorded_price" => $p,
                        "observed_price" => $p,
                        "original_price" => $row['original_price'] !== null ? (int)$row['original_price'] : null,
                        "discount_percent" => $row['discount_percent'],
                        "formatted_price" => "₹" . number_format($p),
                        "recorded_date" => $dateStr,
                        "observed_at" => $obsAt,
                        "label" => $labelStr,
                        "is_highest" => ($p === $highest),
                        "is_lowest" => ($p === $lowest),
                        "in_stock" => (bool)$row['in_stock'],
                        "stock_status" => $row['stock_status'],
                        "seller_name" => $row['seller_name'],
                        "product_url" => $row['product_url'],
                        "observation_source" => $obsSource,
                        "verification_status" => $verStatus,
                        "corroboration_count" => $corrCount,
                        "submission_status" => $subStatus
                    ];
                }

                $savings = max(0, $highest - $cur);
                $savingsPercent = $highest > 0 ? (int)(($savings / $highest) * 100) : 0;
            }

            // 5. Output response with full backward compatibility and provenance metadata
            return [
                "http_code" => 200,
                "status" => "success",
                "success" => true,
                "product_id" => $pid,
                "platform" => $platformFilter ?: "all",
                "history_status" => $historyStatus,
                "record_count" => $recordCount,
                "earliest_observation" => $earliestObservation,
                "latest_observation" => $latestObservation,
                "live_sync" => false,
                "last_updated_text" => $lastUpdatedText,
                "product" => [
                    "id" => $prod['id'],
                    "name" => $prod['name'],
                    "brand" => $prod['brand'] ?? "",
                    "category" => $prod['category_name'] ?? "",
                    "current_price" => "₹" . number_format($cur),
                    "numeric_price" => $cur,
                    "lowest_recorded_price" => $lowest !== null ? "₹" . number_format($lowest) : null,
                    "lowest_numeric_price" => $lowest,
                    "lowest_recorded_date" => $lowestDate,
                    "highest_recorded_price" => $highest !== null ? "₹" . number_format($highest) : null,
                    "highest_numeric_price" => $highest,
                    "highest_recorded_date" => $highestDate,
                    "savings_from_peak" => "₹" . number_format($savings),
                    "savings_percent" => $savingsPercent
                ],
                "history" => $history
            ];
        } catch (PDOException $e) {
            error_log("PriceHistoryService DB error: " . $e->getMessage());
            return [
                "http_code" => 500,
                "status" => "error",
                "success" => false,
                "error_code" => "DATABASE_ERROR",
                "message" => "Failed to load price history due to an internal database error."
            ];
        }
    }
}

if (!defined('TEST_RUNNER_ACTIVE') && (php_sapi_name() !== 'cli' || (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)))) {
    global $conn;
    if (isset($conn) && $conn instanceof PDO) {
        $rawSearch = trim($_GET["product_id"] ?? $_GET["id"] ?? $_GET["product_name"] ?? $_GET["name"] ?? $_GET["query"] ?? "mob_s23");
        $platformParam = trim($_GET["platform"] ?? "all");

        $service = new PriceHistoryService($conn);
        $result = $service->getProductHistory($rawSearch, $platformParam);

        $httpCode = $result['http_code'] ?? 200;
        unset($result['http_code']);

        http_response_code($httpCode);
        echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }
}
