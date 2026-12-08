<?php
/**
 * Smart Cart AI - Helper: Concurrent Event Inserter CLI Worker
 * ============================================================
 * 
 * Used by Phase 5.3.4D-3R to test genuine multi-process race condition handling
 * against MariaDB's `uniq_alert_observation` unique compound key in staging.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit(1);
}

date_default_timezone_set('Asia/Kolkata');

$options = getopt('', [
    'alert_id:',
    'obs_id:',
    'prod_id:',
    'price:',
    'target:',
    'barrier_file:',
    'result_file:',
    'proc_name:'
]);

$alertId = (int)($options['alert_id'] ?? 0);
$obsId = (int)($options['obs_id'] ?? 0);
$prodId = $options['prod_id'] ?? '';
$price = (int)($options['price'] ?? 0);
$target = (int)($options['target'] ?? 0);
$barrierFile = $options['barrier_file'] ?? '';
$resultFile = $options['result_file'] ?? '';
$procName = $options['proc_name'] ?? ('PID_' . getmypid());

if (!$alertId || !$obsId || empty($barrierFile) || empty($resultFile)) {
    fwrite(STDERR, "Missing required arguments\n");
    exit(1);
}

// 1. Dedicated connection to staging
$conn = new PDO('mysql:host=localhost;dbname=smart_cart_trigger_test;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false
]);

// 2. Strict Database Guard
$db = $conn->query("SELECT DATABASE()")->fetchColumn();
if ($db !== 'smart_cart_trigger_test') {
    fwrite(STDERR, "FATAL: Connected to '{$db}', expected 'smart_cart_trigger_test'\n");
    exit(99);
}

require_once __DIR__ . '/../../integrations/services/PriceAlertTriggerEngine.php';
$logFile = 'C:/xampp/smartcart_logs/concurrent_test.log';
$engine = new PriceAlertTriggerEngine($conn, $logFile);

// 3. Register PID in barrier file
$myPid = getmypid();
file_put_contents($barrierFile, "{$myPid}\n", FILE_APPEND | LOCK_EX);

// 4. Wait for both processes to register in barrier file (max wait 3s)
$startTime = microtime(true);
while (true) {
    if (file_exists($barrierFile)) {
        $lines = file($barrierFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (count($lines) >= 2) {
            break;
        }
    }
    if ((microtime(true) - $startTime) > 3.0) {
        break; // Timeout fallback
    }
    usleep(10000); // 10ms
}

// Micro-delay to align CPU execution cycles
usleep(20000); // 20ms

// 5. Attempt event insertion simultaneously
$execTimestamp = date('Y-m-d H:i:s') . '.' . substr((string)microtime(), 2, 4);
$resultEventId = null;
$error = null;

try {
    $resultEventId = $engine->recordEvent([
        'alert_id' => $alertId,
        'user_id' => 9001,
        'product_id' => $prodId,
        'observation_id' => $obsId,
        'platform' => 'amazon',
        'observed_price' => $price,
        'target_price' => $target,
        'event_status' => 'pending',
        'notification_status' => 'unsent',
        'triggered_at' => date('Y-m-d H:i:s')
    ]);
} catch (Exception $e) {
    $error = $e->getMessage();
}

$payload = [
    'process_name' => $procName,
    'pid' => $myPid,
    'alert_id' => $alertId,
    'observation_id' => $obsId,
    'event_id' => $resultEventId,
    'is_duplicate_rejected' => ($resultEventId === null),
    'error' => $error,
    'timestamp' => $execTimestamp
];

file_put_contents($resultFile, json_encode($payload, JSON_PRETTY_PRINT));
exit($resultEventId !== null ? 0 : 2);
