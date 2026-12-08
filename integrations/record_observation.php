<?php
/**
 * Smart Cart AI - Historical Price Query Endpoint
 * 
 * ARCHITECTURAL NOTICE:
 * 1. DIRECT HTTP PRICE INGESTION IS STRICTLY DISABLED.
 *    Historical marketplace price observations may only be recorded internally by
 *    server-side synchronization services (sync_product_prices.php and compare_prices.php)
 *    upon receiving and verifying authentic marketplace API responses over TLS.
 * 2. All HTTP POST requests to insert observations are blocked with HTTP 405 (Method Not Allowed).
 * 3. Mobile clients (Android Studio app) NEVER communicate with this endpoint directly.
 * 4. This endpoint only supports authenticated read-only historical queries (GET ?action=history&product_id=...).
 *    It has ZERO capability to execute INSERT, UPDATE, or DELETE statements.
 */

if (!headers_sent()) {
    header("Content-Type: application/json; charset=UTF-8");
    header("Access-Control-Allow-Origin: *");
    header("Access-Control-Allow-Methods: GET, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Internal-Secret");
}

if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "OPTIONS") {
    http_response_code(200);
    exit;
}

$method = $_SERVER["REQUEST_METHOD"] ?? "GET";

// 1. BLOCK ALL HTTP POST INGESTION REQUESTS IMMEDIATELY
if ($method === "POST") {
    http_response_code(405);
    echo json_encode([
        'status' => 'error',
        'success' => false,
        'error_code' => 'HTTP_INGESTION_DISABLED',
        'message' => 'Direct HTTP price observation ingestion is disabled. Historical prices may only be recorded internally by server-side synchronization services from authentic marketplace API responses.'
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

require_once __DIR__ . '/config/credentials.php';
require_once __DIR__ . '/services/MarketplacePriceHistoryService.php';

// 2. FAIL-CLOSED AUTHENTICATION: Require configured internal secret for both HTTP and CLI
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
        'message' => 'Unauthorized: valid internal ingestion secret is required to access this endpoint.'
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

$action = trim($_GET['action'] ?? '');
$service = new MarketplacePriceHistoryService();

// 4. Action: Query recent historical records for a product (strictly read-only)
if ($method === "GET" && $action === 'history') {
    $productId = trim($_GET['product_id'] ?? '');
    $platform = trim($_GET['platform'] ?? '');

    if (empty($productId)) {
        http_response_code(400);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'error_code' => 'MISSING_PRODUCT_ID',
            'message' => 'Parameter "product_id" is required to fetch historical observations.'
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // Read-only SELECT query executed via service layer
    $history = $service->getHistoricalObservations($productId, $platform ?: null);

    http_response_code(200);
    echo json_encode([
        'status' => 'success',
        'success' => true,
        'product_id' => $productId,
        'platform' => $platform ?: 'all',
        'total_observations' => count($history),
        'observations' => $history
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

// Any other HTTP method or missing action is rejected
http_response_code(405);
echo json_encode([
    'status' => 'error',
    'success' => false,
    'error_code' => 'METHOD_NOT_ALLOWED',
    'message' => 'Method not allowed. Use authenticated GET with action=history&product_id=... to query history. HTTP observation ingestion is permanently disabled.'
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
