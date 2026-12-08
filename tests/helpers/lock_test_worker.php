<?php
/**
 * Smart Cart AI - Helper: Lock Test Worker CLI Process
 * ====================================================
 * 
 * Used by Phase 5.3.4D-3R to test genuine multi-process file lock concurrency
 * using `MarketplaceCollectionLock`.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit(1);
}

date_default_timezone_set('Asia/Kolkata');

$options = getopt('', [
    'action:',
    'duration:',
    'lock_file:',
    'result_file:',
    'proc_name:'
]);

$action = $options['action'] ?? 'try';
$duration = (int)($options['duration'] ?? 2);
$lockFile = $options['lock_file'] ?? 'C:/xampp/smartcart_logs/staging_trigger_gap_test.lock';
$resultFile = $options['result_file'] ?? '';
$procName = $options['proc_name'] ?? ('PID_' . getmypid());

require_once __DIR__ . '/../../integrations/services/MarketplaceCollectionLock.php';
$lock = new MarketplaceCollectionLock($lockFile);

$myPid = getmypid();
$timestamp = date('Y-m-d H:i:s') . '.' . substr((string)microtime(), 2, 4);

if ($action === 'hold') {
    $acquired = $lock->acquire();
    $payload = [
        'process_name' => $procName,
        'pid' => $myPid,
        'action' => 'hold',
        'acquired' => $acquired,
        'timestamp' => $timestamp
    ];
    if (!empty($resultFile)) {
        file_put_contents($resultFile, json_encode($payload, JSON_PRETTY_PRINT));
    }

    if ($acquired) {
        sleep($duration);
        $lock->release();
        exit(0);
    } else {
        exit(1);
    }
} elseif ($action === 'try') {
    $acquired = $lock->acquire();
    $payload = [
        'process_name' => $procName,
        'pid' => $myPid,
        'action' => 'try',
        'acquired' => $acquired,
        'collision_detected' => !$acquired,
        'timestamp' => $timestamp
    ];
    if (!empty($resultFile)) {
        file_put_contents($resultFile, json_encode($payload, JSON_PRETTY_PRINT));
    }

    if ($acquired) {
        $lock->release();
        exit(0);
    } else {
        exit(2); // Lock collision
    }
} else {
    fwrite(STDERR, "Unknown action: {$action}\n");
    exit(1);
}
