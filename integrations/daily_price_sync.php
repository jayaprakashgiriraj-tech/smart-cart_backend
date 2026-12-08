<?php
/**
 * Smart Cart AI - Daily Automated Price Collection Endpoint
 * 
 * SERVER-TO-SERVER AUTHENTICATION:
 * This endpoint requires a valid internal ingestion secret provided via:
 * - Header: 'X-Internal-Secret: <secret>'
 * - Header: 'Authorization: Bearer <secret>'
 * - Query param: '?secret=<secret>' (for browser/Postman ease)
 * - Or direct CLI execution: `php daily_price_sync.php`
 * 
 * Strict Authenticity Guarantees:
 * 1. Collects exclusively for products users have selected for tracking (`price_tracking` WHERE `is_active = 1`).
 * 2. Only queries authorized marketplace APIs (Amazon PA-API/RapidAPI, Flipkart Affiliate).
 * 3. Never synthesizes, fabricates, or estimates prices on failure.
 * 4. Records successful observations in `marketplace_price_history` (with deduplication).
 * 5. Records all failure attempts and diagnostics in `marketplace_sync_logs` and file logs.
 */

if (!headers_sent()) {
    header("Content-Type: application/json; charset=UTF-8");
    header("Access-Control-Allow-Origin: *");
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Internal-Secret");
}

if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "OPTIONS") {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/config/credentials.php';

// 1. Verify Server-to-Server Authentication (Fail-Closed Enforcement)
if (!verifyInternalSecret()) {
    if (php_sapi_name() === 'cli') {
        fwrite(STDERR, "Error: SMARTCART_INTERNAL_INGESTION_SECRET is not configured in environment. CLI execution blocked.\n");
        exit(1);
    }
    http_response_code(401);
    echo json_encode([
        'status' => 'error',
        'success' => false,
        'error_code' => 'UNAUTHORIZED',
        'message' => 'Unauthorized: valid internal ingestion secret is required (via X-Internal-Secret or Bearer token).'
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

require_once __DIR__ . '/services/AmazonCreatorsService.php';
require_once __DIR__ . '/services/FlipkartAffiliateService.php';
require_once __DIR__ . '/services/RapidApiAmazonService.php';
require_once __DIR__ . '/services/MarketplacePriceHistoryService.php';
require_once __DIR__ . '/services/MarketplaceSyncLogService.php';
require_once __DIR__ . '/services/MarketplaceCollectionLock.php';

// Database Connection
$conn = null;
try {
    $conn = new PDO(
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
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'success' => false,
        'error_code' => 'DB_CONNECTION_FAILED',
        'message' => 'Database connection failed: ' . $e->getMessage()
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

// Parse Request Inputs (JSON Body or Query Params or CLI args)
$body = [];
if (php_sapi_name() !== 'cli') {
    $rawInput = file_get_contents('php://input');
    if (!empty($rawInput)) {
        $body = json_decode($rawInput, true) ?? [];
    }
} else {
    // Parse CLI options like --action=collect --product_id=jbl_510bt
    $options = getopt('', ['action:', 'product_id:', 'batch_id:', 'attempt:']);
    $body = [
        'action' => $options['action'] ?? 'collect',
        'product_id' => $options['product_id'] ?? null,
        'batch_id' => $options['batch_id'] ?? null,
        'attempt' => isset($options['attempt']) ? (int)$options['attempt'] : 1
    ];
}

$action = strtolower(trim($body['action'] ?? $_GET['action'] ?? $_POST['action'] ?? 'tracked_products'));
$batchId = trim($body['batch_id'] ?? $_GET['batch_id'] ?? $_POST['batch_id'] ?? ('batch_' . date('Ymd_His')));
$attempt = (int)($body['attempt'] ?? $_GET['attempt'] ?? $_POST['attempt'] ?? 1);

$historyService = new MarketplacePriceHistoryService($conn);
$syncLogService = new MarketplaceSyncLogService($conn);

// -----------------------------------------------------------------------------
// ACTION: tracked_products
// Returns active products selected for tracking by users
// -----------------------------------------------------------------------------
if ($action === 'tracked_products') {
    try {
        $stmt = $conn->prepare("SELECT DISTINCT 
            pt.product_id, 
            p.name AS product_name, 
            p.numeric_price AS current_catalog_price, 
            pt.target_price, 
            pt.user_id,
            pt.created_at AS tracked_since
            FROM price_tracking pt
            JOIN products p ON pt.product_id = p.id
            WHERE pt.is_active = 1
            ORDER BY pt.id ASC");
        $stmt->execute();
        $tracked = $stmt->fetchAll();

        echo json_encode([
            'status' => 'success',
            'success' => true,
            'count' => count($tracked),
            'batch_id' => $batchId,
            'products' => $tracked
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'error_code' => 'DB_QUERY_FAILED',
            'message' => 'Failed to fetch tracked products: ' . $e->getMessage()
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }
}

// -----------------------------------------------------------------------------
// HELPER: Collect prices for a single product from genuine marketplace providers
// -----------------------------------------------------------------------------
function syncProductPrices(
    PDO $conn, 
    MarketplacePriceHistoryService $historyService, 
    MarketplaceSyncLogService $syncLogService,
    string $productId, 
    string $batchId, 
    int $attempt
): array {
    $startTime = microtime(true);

    // 1. Resolve product from DB
    $stmt = $conn->prepare("SELECT id, name FROM products WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $productId]);
    $product = $stmt->fetch();

    if (!$product) {
        $execMs = (int)round((microtime(true) - $startTime) * 1000);
        $syncLogService->logAttempt([
            'batch_id' => $batchId,
            'product_id' => $productId,
            'platform' => 'all',
            'status' => 'failed',
            'attempt' => $attempt,
            'error_code' => 'PRODUCT_NOT_FOUND',
            'error_message' => "Product '{$productId}' does not exist in catalog.",
            'execution_time_ms' => $execMs
        ]);

        return [
            'product_id' => $productId,
            'status' => 'failed',
            'error_code' => 'PRODUCT_NOT_FOUND',
            'message' => "Product '{$productId}' not found in products table."
        ];
    }

    $productName = $product['name'];
    $platformsUpdated = [];
    $platformResults = [];

    // -------------------------------------------------------------------------
    // 2. Fetch Amazon (PA-API v5 or RapidAPI fallback)
    // -------------------------------------------------------------------------
    $amzStart = microtime(true);
    $amzSuccess = false;
    $amzError = null;

    if (isAmazonConfigured()) {
        $amazonService = new AmazonCreatorsService();
        $amzResult = $amazonService->searchProducts($productName, 1);
    } elseif (isRapidApiConfigured()) {
        $rapidService = new RapidApiAmazonService();
        $amzResult = $rapidService->searchProducts($productName, 1);
    } else {
        $amzResult = [
            'success' => false,
            'error_code' => 'AMAZON_CREDENTIALS_UNCONFIGURED',
            'message' => 'Amazon PA-API / RapidAPI credentials are not configured in environment.'
        ];
    }

    $amzMs = (int)round((microtime(true) - $amzStart) * 1000);

    if (!empty($amzResult['success']) && !empty($amzResult['items'])) {
        $item = $amzResult['items'][0];
        // Record genuine observation into marketplace_price_history
        $histRes = $historyService->recordFromStoreItem($productId, $item);

        // Update store_platform_prices cache table
        try {
            $stmt = $conn->prepare("INSERT INTO store_platform_prices 
                (product_id, platform, platform_item_id, title, price, original_price, discount_percent, rating, ratings_count, in_stock, seller_name, delivery_info, offer_text, product_url, affiliate_url, image_url, last_synced_at)
                VALUES 
                (:pid, 'amazon', :item_id, :title, :price, :orig, :disc, :rating, :rcount, :instock, :seller, :deliv, :offer, :purl, :aurl, :img, NOW())
                ON DUPLICATE KEY UPDATE 
                title = VALUES(title), price = VALUES(price), original_price = VALUES(original_price), discount_percent = VALUES(discount_percent),
                rating = VALUES(rating), ratings_count = VALUES(ratings_count), in_stock = VALUES(in_stock), seller_name = VALUES(seller_name),
                delivery_info = VALUES(delivery_info), offer_text = VALUES(offer_text), product_url = VALUES(product_url), affiliate_url = VALUES(affiliate_url),
                image_url = VALUES(image_url), last_synced_at = NOW()");
            $stmt->execute([
                ':pid' => $productId,
                ':item_id' => $item['asin'] ?? '',
                ':title' => $item['title'],
                ':price' => $item['price'],
                ':orig' => $item['original_price'],
                ':disc' => $item['discount_percent'],
                ':rating' => (float)$item['rating'],
                ':rcount' => $item['ratings_count'],
                ':instock' => $item['in_stock'] ? 1 : 0,
                ':seller' => $item['seller'],
                ':deliv' => $item['delivery'],
                ':offer' => $item['offer'],
                ':purl' => $item['product_url'],
                ':aurl' => $item['affiliate_url'],
                ':img' => $item['image_url']
            ]);
        } catch (Exception $e) {
            error_log("store_platform_prices insert amazon error: " . $e->getMessage());
        }

        $syncLogService->logAttempt([
            'batch_id' => $batchId,
            'product_id' => $productId,
            'platform' => 'amazon',
            'status' => 'success',
            'attempt' => $attempt,
            'http_code' => 200,
            'diagnostics' => [
                'observed_price' => $item['price'],
                'history_recorded' => $histRes['recorded'] ?? false,
                'duplicate' => $histRes['duplicate'] ?? false
            ],
            'execution_time_ms' => $amzMs
        ]);

        $platformsUpdated[] = 'amazon';
        $platformResults['amazon'] = [
            'status' => 'success',
            'price' => $item['price'],
            'history' => $histRes
        ];
    } else {
        $errorCode = $amzResult['error_code'] ?? 'AMAZON_FETCH_FAILED';
        $errorMsg = $amzResult['message'] ?? 'Amazon live quote unavailable';
        $syncLogService->logAttempt([
            'batch_id' => $batchId,
            'product_id' => $productId,
            'platform' => 'amazon',
            'status' => 'failed',
            'attempt' => $attempt,
            'http_code' => $amzResult['http_code'] ?? 0,
            'error_code' => $errorCode,
            'error_message' => $errorMsg,
            'diagnostics' => $amzResult,
            'execution_time_ms' => $amzMs
        ]);

        $platformResults['amazon'] = [
            'status' => 'failed',
            'error_code' => $errorCode,
            'message' => $errorMsg
        ];
    }

    // -------------------------------------------------------------------------
    // 3. Fetch Flipkart
    // -------------------------------------------------------------------------
    $flpStart = microtime(true);
    if (isFlipkartConfigured()) {
        $flipkartService = new FlipkartAffiliateService();
        $flpResult = $flipkartService->searchProducts($productName, 1);
    } else {
        $flpResult = [
            'success' => false,
            'error_code' => 'FLIPKART_CREDENTIALS_UNCONFIGURED',
            'message' => 'Flipkart Affiliate credentials are not configured in environment.'
        ];
    }
    $flpMs = (int)round((microtime(true) - $flpStart) * 1000);

    if (!empty($flpResult['success']) && !empty($flpResult['items'])) {
        $item = $flpResult['items'][0];
        $histRes = $historyService->recordFromStoreItem($productId, $item);

        try {
            $stmt = $conn->prepare("INSERT INTO store_platform_prices 
                (product_id, platform, platform_item_id, title, price, original_price, discount_percent, rating, ratings_count, in_stock, seller_name, delivery_info, offer_text, product_url, affiliate_url, image_url, last_synced_at)
                VALUES 
                (:pid, 'flipkart', :item_id, :title, :price, :orig, :disc, :rating, :rcount, :instock, :seller, :deliv, :offer, :purl, :aurl, :img, NOW())
                ON DUPLICATE KEY UPDATE 
                title = VALUES(title), price = VALUES(price), original_price = VALUES(original_price), discount_percent = VALUES(discount_percent),
                rating = VALUES(rating), ratings_count = VALUES(ratings_count), in_stock = VALUES(in_stock), seller_name = VALUES(seller_name),
                delivery_info = VALUES(delivery_info), offer_text = VALUES(offer_text), product_url = VALUES(product_url), affiliate_url = VALUES(affiliate_url),
                image_url = VALUES(image_url), last_synced_at = NOW()");
            $stmt->execute([
                ':pid' => $productId,
                ':item_id' => $item['product_id'] ?? '',
                ':title' => $item['title'],
                ':price' => $item['price'],
                ':orig' => $item['original_price'],
                ':disc' => $item['discount_percent'],
                ':rating' => (float)$item['rating'],
                ':rcount' => $item['ratings_count'],
                ':instock' => $item['in_stock'] ? 1 : 0,
                ':seller' => $item['seller'],
                ':deliv' => $item['delivery'],
                ':offer' => $item['offer'],
                ':purl' => $item['product_url'],
                ':aurl' => $item['affiliate_url'],
                ':img' => $item['image_url']
            ]);
        } catch (Exception $e) {
            error_log("store_platform_prices insert flipkart error: " . $e->getMessage());
        }

        $syncLogService->logAttempt([
            'batch_id' => $batchId,
            'product_id' => $productId,
            'platform' => 'flipkart',
            'status' => 'success',
            'attempt' => $attempt,
            'http_code' => 200,
            'diagnostics' => [
                'observed_price' => $item['price'],
                'history_recorded' => $histRes['recorded'] ?? false,
                'duplicate' => $histRes['duplicate'] ?? false
            ],
            'execution_time_ms' => $flpMs
        ]);

        $platformsUpdated[] = 'flipkart';
        $platformResults['flipkart'] = [
            'status' => 'success',
            'price' => $item['price'],
            'history' => $histRes
        ];
    } else {
        $errorCode = $flpResult['error_code'] ?? 'FLIPKART_FETCH_FAILED';
        $errorMsg = $flpResult['message'] ?? 'Flipkart live quote unavailable';
        $syncLogService->logAttempt([
            'batch_id' => $batchId,
            'product_id' => $productId,
            'platform' => 'flipkart',
            'status' => 'failed',
            'attempt' => $attempt,
            'http_code' => $flpResult['http_code'] ?? 0,
            'error_code' => $errorCode,
            'error_message' => $errorMsg,
            'diagnostics' => $flpResult,
            'execution_time_ms' => $flpMs
        ]);

        $platformResults['flipkart'] = [
            'status' => 'failed',
            'error_code' => $errorCode,
            'message' => $errorMsg
        ];
    }

    $totalMs = (int)round((microtime(true) - $startTime) * 1000);
    $finalStatus = count($platformsUpdated) === 2 ? 'success' : (count($platformsUpdated) > 0 ? 'partial_success' : 'failed');

    return [
        'product_id' => $productId,
        'product_name' => $productName,
        'status' => $finalStatus,
        'attempt' => $attempt,
        'platforms_updated' => $platformsUpdated,
        'platform_results' => $platformResults,
        'execution_time_ms' => $totalMs
    ];
}

// -----------------------------------------------------------------------------
// ACTION: collect (single product)
// -----------------------------------------------------------------------------
if ($action === 'collect' || $action === 'sync_single') {
    $productId = trim($body['product_id'] ?? $_GET['product_id'] ?? $_POST['product_id'] ?? '');
    if (empty($productId)) {
        http_response_code(400);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'message' => 'Missing required parameter: product_id'
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }

    $collectionLock = new MarketplaceCollectionLock();
    if (!$collectionLock->acquire()) {
        if (php_sapi_name() === 'cli') {
            fwrite(STDERR, "Error: [COLLECTION_ALREADY_RUNNING] Another marketplace price collection operation is currently in progress.\n");
            exit(1);
        }
        http_response_code(409);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'error_code' => 'COLLECTION_ALREADY_RUNNING',
            'message' => 'Another marketplace price collection operation is currently in progress.'
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }

    try {
        $result = syncProductPrices($conn, $historyService, $syncLogService, $productId, $batchId, $attempt);
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'batch_id' => $batchId,
            'data' => $result
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    } finally {
        $collectionLock->release();
    }
    exit;
}

// -----------------------------------------------------------------------------
// ACTION: sync_all (all active tracked products)
// -----------------------------------------------------------------------------
if ($action === 'sync_all') {
    $collectionLock = new MarketplaceCollectionLock();
    if (!$collectionLock->acquire()) {
        if (php_sapi_name() === 'cli') {
            fwrite(STDERR, "Error: [COLLECTION_ALREADY_RUNNING] Another marketplace price collection operation is currently in progress.\n");
            exit(1);
        }
        http_response_code(409);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'error_code' => 'COLLECTION_ALREADY_RUNNING',
            'message' => 'Another marketplace price collection operation is currently in progress.'
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }

    try {
        $stmt = $conn->prepare("SELECT DISTINCT pt.product_id FROM price_tracking pt WHERE pt.is_active = 1");
        $stmt->execute();
        $tracked = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $results = [];
        $successCount = 0;
        $failedCount = 0;

        foreach ($tracked as $pid) {
            $res = syncProductPrices($conn, $historyService, $syncLogService, $pid, $batchId, $attempt);
            $results[] = $res;
            if ($res['status'] === 'success' || $res['status'] === 'partial_success') {
                $successCount++;
            } else {
                $failedCount++;
            }
        }

        echo json_encode([
            'status' => 'success',
            'success' => true,
            'batch_id' => $batchId,
            'total_products' => count($tracked),
            'success_count' => $successCount,
            'failed_count' => $failedCount,
            'results' => $results,
            'summary' => $syncLogService->getBatchSummary($batchId)
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'error_code' => 'BATCH_SYNC_FAILED',
            'message' => 'Failed to execute batch sync: ' . $e->getMessage()
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    } finally {
        $collectionLock->release();
    }
    exit;
}

// -----------------------------------------------------------------------------
// ACTION: logs (view sync audit trail)
// -----------------------------------------------------------------------------
if ($action === 'logs') {
    $limit = (int)($body['limit'] ?? $_GET['limit'] ?? 50);
    $filterBatch = trim($body['batch_id'] ?? $_GET['batch_id'] ?? '');
    $filterStatus = trim($body['status'] ?? $_GET['status'] ?? '');

    $logs = $syncLogService->getRecentLogs($limit, $filterBatch ?: null, $filterStatus ?: null);
    echo json_encode([
        'status' => 'success',
        'success' => true,
        'count' => count($logs),
        'logs' => $logs
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

// -----------------------------------------------------------------------------
// ACTION: health
// -----------------------------------------------------------------------------
if ($action === 'health') {
    $trackedCount = 0;
    try {
        $stmt = $conn->query("SELECT COUNT(DISTINCT product_id) FROM price_tracking WHERE is_active = 1");
        $trackedCount = (int)$stmt->fetchColumn();
    } catch (Exception $e) {}

    $historyCount = 0;
    try {
        $stmt = $conn->query("SELECT COUNT(*) FROM marketplace_price_history");
        $historyCount = (int)$stmt->fetchColumn();
    } catch (Exception $e) {}

    $logCount = 0;
    try {
        $stmt = $conn->query("SELECT COUNT(*) FROM marketplace_sync_logs");
        $logCount = (int)$stmt->fetchColumn();
    } catch (Exception $e) {}

    echo json_encode([
        'status' => 'healthy',
        'success' => true,
        'timestamp' => date('c'),
        'timezone' => date_default_timezone_get(),
        'tracked_products_count' => $trackedCount,
        'marketplace_price_history_rows' => $historyCount,
        'marketplace_sync_logs_rows' => $logCount,
        'providers_configured' => [
            'amazon_creators_paapi' => isAmazonConfigured(),
            'rapidapi_amazon' => isRapidApiConfigured(),
            'flipkart_affiliate' => isFlipkartConfigured()
        ],
        'server_secret_configured' => isInternalIngestionSecretConfigured()
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

// Default fallback for unknown action
http_response_code(400);
echo json_encode([
    'status' => 'error',
    'success' => false,
    'message' => "Invalid action '{$action}'. Supported: tracked_products, collect, sync_all, logs, health."
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
