<?php
/**
 * Smart Cart AI - Target Price Alert Trigger Engine CLI Runner
 * ============================================================
 * 
 * Purpose:
 *   Native PHP command-line runner that executes the target price alert trigger
 *   evaluation directly in the local XAMPP PHP environment.
 * 
 * Usage:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\smartcart_backend\scripts\price_alert_trigger_engine.php
 *   C:\xampp\php\php.exe C:\xampp\htdocs\smartcart_backend\scripts\price_alert_trigger_engine.php --max_age=48 --cooldown=12
 * 
 * Exit Codes:
 *   0 = Execution completed successfully
 *   1 = Fatal error or evaluation failure
 *   2 = Concurrency lock active (previous run still executing)
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "Error: This trigger engine runner can only be executed from the command line (CLI).\n";
    exit(1);
}

// 1. Enforce strict Indian Standard Time
date_default_timezone_set('Asia/Kolkata');

// 2. Parse CLI Options
$options = getopt('', ['max_age:', 'cooldown:', 'help']);
if (isset($options['help'])) {
    echo "Smart Cart AI - Price Alert Trigger Engine CLI Runner\n";
    echo "Options:\n";
    echo "  --max_age=HOURS    Maximum age of eligible marketplace observations (default: 24)\n";
    echo "  --cooldown=HOURS   Cooldown window for duplicate suppression (default: 24)\n";
    echo "  --help             Show this help message\n";
    exit(0);
}

$maxAge = isset($options['max_age']) ? (int)$options['max_age'] : 24;
$cooldown = isset($options['cooldown']) ? (int)$options['cooldown'] : 24;

// 3. Acquire Operating System Concurrency Lock
require_once __DIR__ . '/../integrations/services/MarketplaceCollectionLock.php';
$lock = new MarketplaceCollectionLock('C:/xampp/smartcart_logs/trigger_engine.lock');

if (!$lock->acquire()) {
    $now = date('Y-m-d H:i:s');
    fwrite(STDERR, "[{$now}] [WARNING] Another instance of PriceAlertTriggerEngine is currently running. Skipping run.\n");
    exit(2);
}

// 4. Database Bootstrap
require_once __DIR__ . '/../config/db.php';
if (!isset($conn) || !($conn instanceof PDO)) {
    $now = date('Y-m-d H:i:s');
    fwrite(STDERR, "[{$now}] [FATAL] Database connection could not be established.\n");
    $lock->release();
    exit(1);
}

// 5. Execute Trigger Engine
require_once __DIR__ . '/../integrations/services/PriceAlertTriggerEngine.php';
$engine = new PriceAlertTriggerEngine($conn);
$exitCode = $engine->run($maxAge, $cooldown);

// 6. Release Lock and Exit
$lock->release();
exit($exitCode);

