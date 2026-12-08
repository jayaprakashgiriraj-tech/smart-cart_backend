<?php
/**
 * Smart Cart AI - Phase 5.3.4D-3R: Four-Gap Staging Verification Runner
 * ======================================================================
 * 
 * Target Database: `smart_cart_trigger_test` (STAGING ONLY)
 * 
 * Closes the 4 testing nuance gaps identified during independent review:
 * 1. T06: Genuine Source Rejection (verifying cross-table and catalog rejection)
 * 2. T13: Multi-Process Concurrent Duplicate Insertion (genuine OS process race condition)
 * 3. T14: Actual MariaDB Connection Failure (server-side KILL CONNECTION exception path)
 * 4. T15: Separate-Process Lock Collision (multi-process OS file lock exclusivity)
 */

require_once __DIR__ . '/../integrations/services/PriceAlertTriggerEngine.php';
require_once __DIR__ . '/../integrations/services/MarketplaceCollectionLock.php';

class GapClosureIntegrationTestRunner {
    private PDO $stagingConn;
    private string $stagingLogFile;
    private array $results = [];
    private array $details = [];
    private array $stagingRowCountsBefore = [];
    private array $stagingRowCountsAfter = [];
    private array $productionRowCountsBefore = [];
    private array $productionRowCountsAfter = [];

    const STAGING_DB = 'smart_cart_trigger_test';
    const PRODUCTION_DB = 'smart_cart';

    public function __construct() {
        date_default_timezone_set('Asia/Kolkata');
        $this->stagingLogFile = 'C:/xampp/smartcart_logs/staging_trigger_gap_test.log';

        // 1. Connect strictly to staging
        $this->stagingConn = new PDO(
            "mysql:host=localhost;dbname=" . self::STAGING_DB . ";charset=utf8mb4",
            "root",
            "",
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
        $this->stagingConn->exec("SET time_zone = '+05:30'");

        // 2. Strict Database Guard
        $this->assertStagingDatabase();
    }

    public function assertStagingDatabase(): void {
        $activeDb = $this->stagingConn->query("SELECT DATABASE()")->fetchColumn();
        if ($activeDb !== self::STAGING_DB) {
            throw new RuntimeException("CRITICAL SAFETY BLOCKER: Connected database is '{$activeDb}', expected '" . self::STAGING_DB . "'. Halting immediately.");
        }
    }

    public function getRowCounts(PDO $conn, array $tables): array {
        $counts = [];
        foreach ($tables as $t) {
            try {
                $stmt = $conn->query("SELECT COUNT(*) FROM `{$t}`");
                $counts[$t] = (int)$stmt->fetchColumn();
            } catch (Exception $e) {
                $counts[$t] = 'N/A';
            }
        }
        return $counts;
    }

    public function getProductionRowCounts(): array {
        $prodConn = new PDO('mysql:host=localhost;dbname=' . self::PRODUCTION_DB . ';charset=utf8mb4', 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
        ]);
        $activeDb = $prodConn->query("SELECT DATABASE()")->fetchColumn();
        if ($activeDb !== self::PRODUCTION_DB) {
            throw new RuntimeException("Unexpected production database check failure: '{$activeDb}'");
        }
        return $this->getRowCounts($prodConn, [
            'users', 'products', 'price_tracking', 'marketplace_price_history',
            'user_auth_tokens', 'store_platform_prices', 'price_alert_events'
        ]);
    }

    public function ensureStagingStorePlatformPricesTable(): void {
        $this->assertStagingDatabase();
        $this->stagingConn->exec("
            CREATE TABLE IF NOT EXISTS `store_platform_prices` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `product_id` varchar(50) NOT NULL COMMENT 'References products.id',
              `platform` enum('amazon','flipkart') NOT NULL,
              `platform_item_id` varchar(100) NOT NULL,
              `title` varchar(255) NOT NULL,
              `price` int(11) NOT NULL,
              `original_price` int(11) DEFAULT NULL,
              `discount_percent` varchar(20) DEFAULT NULL,
              `rating` decimal(2,1) DEFAULT NULL,
              `ratings_count` varchar(50) DEFAULT NULL,
              `in_stock` tinyint(1) DEFAULT 1,
              `seller_name` varchar(150) DEFAULT NULL,
              `delivery_info` varchar(150) DEFAULT NULL,
              `offer_text` varchar(255) DEFAULT NULL,
              `product_url` text NOT NULL,
              `affiliate_url` text NOT NULL,
              `image_url` text DEFAULT NULL,
              `raw_api_payload` mediumtext DEFAULT NULL,
              `last_synced_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_product_platform` (`product_id`,`platform`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    public function runAll(): array {
        echo "====================================================================\n";
        echo "SMART CART AI — PHASE 5.3.4D-3R: FOUR-GAP STAGING VERIFICATION\n";
        echo "Target Database: " . self::STAGING_DB . " (MariaDB 10.4.32)\n";
        echo "Production Database: " . self::PRODUCTION_DB . " (GUARDED — READ-ONLY CHECKS ONLY)\n";
        echo "====================================================================\n\n";

        $this->assertStagingDatabase();
        $this->ensureStagingStorePlatformPricesTable();

        $this->productionRowCountsBefore = $this->getProductionRowCounts();
        $this->stagingRowCountsBefore = $this->getRowCounts($this->stagingConn, [
            'users', 'products', 'price_tracking', 'marketplace_price_history', 'store_platform_prices', 'price_alert_events'
        ]);

        $gapTests = [
            'T06_GenuineSourceRejection',
            'T13_MultiProcessConcurrentDuplicate',
            'T14_ActualMariaDBConnectionFailure',
            'T15_SeparateProcessLockCollision'
        ];

        foreach ($gapTests as $t) {
            $this->assertStagingDatabase();
            try {
                $passed = $this->$t();
                $this->results[$t] = $passed;
                echo sprintf("[%s] %s\n", $passed ? "PASS (VERIFIED)" : "FAIL", $t);
            } catch (Exception $e) {
                $this->results[$t] = false;
                $this->details[$t] = "Exception: " . $e->getMessage();
                echo sprintf("[FAIL] %s - Exception: %s\n", $t, $e->getMessage());
            }
        }

        $this->stagingRowCountsAfter = $this->getRowCounts($this->stagingConn, [
            'users', 'products', 'price_tracking', 'marketplace_price_history', 'store_platform_prices', 'price_alert_events'
        ]);
        $this->productionRowCountsAfter = $this->getProductionRowCounts();

        echo "\n====================================================================\n";
        $passCount = count(array_filter($this->results));
        $totalCount = count($this->results);
        echo sprintf("GAP CLOSURE SUMMARY: %d / %d PASSED (%.1f%%)\n", $passCount, $totalCount, ($passCount / $totalCount) * 100);
        echo "====================================================================\n";

        return [
            'results' => $this->results,
            'details' => $this->details,
            'staging_before' => $this->stagingRowCountsBefore,
            'staging_after' => $this->stagingRowCountsAfter,
            'production_before' => $this->productionRowCountsBefore,
            'production_after' => $this->productionRowCountsAfter
        ];
    }

    // -------------------------------------------------------------------------
    // GAP 1: T06 — Genuine Source Rejection Test
    // -------------------------------------------------------------------------
    private function T06_GenuineSourceRejection(): bool {
        $this->assertStagingDatabase();
        $now = date('Y-m-d H:i:s');

        // Candidate A: Unverified source (in products & store_platform_prices, ZERO in marketplace_price_history)
        $this->stagingConn->exec("INSERT INTO products (id, name, brand, category_name, subcategory, price_text, numeric_price)
                                  VALUES ('synth_gap_t06_unverified', 'SYNTH_UNVERIFIED_CANDIDATE', 'SYNTH', 'Audio', 'Headphones', '₹1,499', 1499)
                                  ON DUPLICATE KEY UPDATE numeric_price = 1499");
        $this->stagingConn->exec("INSERT INTO store_platform_prices (product_id, platform, platform_item_id, title, price, in_stock, product_url, affiliate_url)
                                  VALUES ('synth_gap_t06_unverified', 'amazon', 'ASIN_UNVERIFIED', 'Unverified Listing', 1499, 1, 'http://example.com/unverified', 'http://example.com/unverified')
                                  ON DUPLICATE KEY UPDATE price = 1499, in_stock = 1");
        $this->stagingConn->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (961, 9001, 'synth_gap_t06_unverified', 2499, 1, '$now')
                                  ON DUPLICATE KEY UPDATE target_price = 2499, is_active = 1");

        // Candidate B: Genuine eligible source control (in products AND marketplace_price_history)
        $this->stagingConn->exec("INSERT INTO products (id, name, brand, category_name, subcategory, price_text, numeric_price)
                                  VALUES ('synth_gap_t06_control', 'SYNTH_CONTROL_CANDIDATE', 'SYNTH', 'Audio', 'Headphones', '₹2,999', 2999)
                                  ON DUPLICATE KEY UPDATE numeric_price = 2999");
        $this->stagingConn->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (96002, 'synth_gap_t06_control', 'amazon', 2199, 1, '$now', 'hash_t06_control')
                                  ON DUPLICATE KEY UPDATE observed_price = 2199, in_stock = 1");
        $this->stagingConn->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (962, 9001, 'synth_gap_t06_control', 2499, 1, '$now')
                                  ON DUPLICATE KEY UPDATE target_price = 2499, is_active = 1");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);

        // Evaluate Candidate A (Should NOT trigger)
        $engine->evaluateAlert([
            'alert_id' => 961,
            'user_id' => 9001,
            'product_id' => 'synth_gap_t06_unverified',
            'target_price' => 2499,
            'product_name' => 'SYNTH_UNVERIFIED_CANDIDATE'
        ]);
        $countUnverified = (int)$this->stagingConn->query("SELECT COUNT(*) FROM price_alert_events WHERE alert_id = 961")->fetchColumn();

        // Evaluate Candidate B (SHOULD trigger)
        $engine->evaluateAlert([
            'alert_id' => 962,
            'user_id' => 9001,
            'product_id' => 'synth_gap_t06_control',
            'target_price' => 2499,
            'product_name' => 'SYNTH_CONTROL_CANDIDATE'
        ]);
        $eventControl = $this->stagingConn->query("SELECT * FROM price_alert_events WHERE alert_id = 962")->fetch();

        $passed = ($countUnverified === 0 && $eventControl && $eventControl['observed_price'] == 2199 && $eventControl['savings_amount'] == 300);
        $this->details['T06_GenuineSourceRejection'] = [
            'unverified_events_created' => $countUnverified,
            'control_event_id' => $eventControl['id'] ?? null,
            'control_status' => $eventControl['event_status'] ?? null,
            'control_savings' => $eventControl['savings_amount'] ?? null,
            'verdict' => $passed ? 'VERIFIED' : 'FAILED'
        ];
        return $passed;
    }

    // -------------------------------------------------------------------------
    // GAP 2: T13 — Multi-Process Concurrent Duplicate Insertion
    // -------------------------------------------------------------------------
    private function T13_MultiProcessConcurrentDuplicate(): bool {
        $this->assertStagingDatabase();
        $now = date('Y-m-d H:i:s');

        // Setup fixture for T13 (Ensure clean baseline for alert 970)
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 970");
        $this->stagingConn->exec("INSERT INTO products (id, name, brand, category_name, subcategory, price_text, numeric_price)
                                  VALUES ('synth_gap_t13_concurrent', 'SYNTH_CONCURRENT_PRODUCT', 'SYNTH', 'Audio', 'Headphones', '₹2,499', 2499)
                                  ON DUPLICATE KEY UPDATE numeric_price = 2499");
        $this->stagingConn->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (970, 9001, 'synth_gap_t13_concurrent', 2499, 1, '$now')
                                  ON DUPLICATE KEY UPDATE target_price = 2499, is_active = 1");
        $this->stagingConn->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (97001, 'synth_gap_t13_concurrent', 'amazon', 2199, 1, '$now', 'hash_t13_concurrent')
                                  ON DUPLICATE KEY UPDATE observed_price = 2199, in_stock = 1");

        $barrierFile = 'C:/xampp/smartcart_logs/barrier_t13.txt';
        $resFileA = 'C:/xampp/smartcart_logs/proc_a_result.json';
        $resFileB = 'C:/xampp/smartcart_logs/proc_b_result.json';
        $stdoutA = 'C:/xampp/smartcart_logs/proc_a_stdout.log';
        $stderrA = 'C:/xampp/smartcart_logs/proc_a_stderr.log';
        $stdoutB = 'C:/xampp/smartcart_logs/proc_b_stdout.log';
        $stderrB = 'C:/xampp/smartcart_logs/proc_b_stderr.log';

        if (file_exists($barrierFile)) @unlink($barrierFile);
        if (file_exists($resFileA)) @unlink($resFileA);
        if (file_exists($resFileB)) @unlink($resFileB);

        $workerScript = __DIR__ . '/helpers/concurrent_event_inserter.php';

        $cmdA = sprintf(
            'C:\\xampp\\php\\php.exe "%s" --alert_id=970 --obs_id=97001 --prod_id=synth_gap_t13_concurrent --price=2199 --target=2499 --barrier_file="%s" --result_file="%s" --proc_name=WORKER_A',
            $workerScript, $barrierFile, $resFileA
        );
        $cmdB = sprintf(
            'C:\\xampp\\php\\php.exe "%s" --alert_id=970 --obs_id=97001 --prod_id=synth_gap_t13_concurrent --price=2199 --target=2499 --barrier_file="%s" --result_file="%s" --proc_name=WORKER_B',
            $workerScript, $barrierFile, $resFileB
        );

        $descriptorsA = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutA, 'w'],
            2 => ['file', $stderrA, 'w']
        ];
        $descriptorsB = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutB, 'w'],
            2 => ['file', $stderrB, 'w']
        ];

        // Launch Process A
        $pA = proc_open($cmdA, $descriptorsA, $pipesA);
        // Launch Process B concurrently
        $pB = proc_open($cmdB, $descriptorsB, $pipesB);

        $statusA = proc_get_status($pA);
        $statusB = proc_get_status($pB);
        $pidA = $statusA['pid'];
        $pidB = $statusB['pid'];

        // Wait for both to terminate (max 5s)
        $exitCodeA = proc_close($pA);
        $exitCodeB = proc_close($pB);

        $dataA = file_exists($resFileA) ? json_decode(file_get_contents($resFileA), true) : null;
        $dataB = file_exists($resFileB) ? json_decode(file_get_contents($resFileB), true) : null;

        $dbCount = (int)$this->stagingConn->query("SELECT COUNT(*) FROM price_alert_events WHERE alert_id = 970 AND observation_id = 97001")->fetchColumn();

        // Exactly one should succeed (exit 0, has event_id), exactly one should be duplicate rejected (exit 2, event_id null)
        $oneSuccess = ($exitCodeA === 0 && $exitCodeB === 2) || ($exitCodeA === 2 && $exitCodeB === 0);
        $passed = ($oneSuccess && $dbCount === 1);

        $this->details['T13_MultiProcessConcurrentDuplicate'] = [
            'process_A' => ['pid' => $pidA, 'exit_code' => $exitCodeA, 'event_id' => $dataA['event_id'] ?? null, 'timestamp' => $dataA['timestamp'] ?? null],
            'process_B' => ['pid' => $pidB, 'exit_code' => $exitCodeB, 'event_id' => $dataB['event_id'] ?? null, 'timestamp' => $dataB['timestamp'] ?? null],
            'database_event_count' => $dbCount,
            'verdict' => $passed ? 'VERIFIED' : 'FAILED'
        ];

        return $passed;
    }

    // -------------------------------------------------------------------------
    // GAP 3: T14 — Actual MariaDB Connection Failure
    // -------------------------------------------------------------------------
    private function T14_ActualMariaDBConnectionFailure(): bool {
        $this->assertStagingDatabase();
        $now = date('Y-m-d H:i:s');

        // Setup fixture
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 980");
        $this->stagingConn->exec("INSERT INTO products (id, name, brand, category_name, subcategory, price_text, numeric_price)
                                  VALUES ('synth_gap_t14_fail', 'SYNTH_FAIL_PRODUCT', 'SYNTH', 'Audio', 'Headphones', '₹2,499', 2499)
                                  ON DUPLICATE KEY UPDATE numeric_price = 2499");
        $this->stagingConn->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (980, 9001, 'synth_gap_t14_fail', 2499, 1, '$now')
                                  ON DUPLICATE KEY UPDATE target_price = 2499, is_active = 1");
        $this->stagingConn->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (98001, 'synth_gap_t14_fail', 'amazon', 2199, 1, '$now', 'hash_t14_fail')
                                  ON DUPLICATE KEY UPDATE observed_price = 2199, in_stock = 1");

        // 1. Establish dedicated staging victim connection
        $victimConn = new PDO('mysql:host=localhost;dbname=' . self::STAGING_DB . ';charset=utf8mb4', 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]);

        $victimThreadId = (int)$victimConn->query("SELECT CONNECTION_ID()")->fetchColumn();

        // 2. Instantiate engine with victim connection
        $logFile = 'C:/xampp/smartcart_logs/conn_fail_test.log';
        if (file_exists($logFile)) @unlink($logFile);
        $engine = new PriceAlertTriggerEngine($victimConn, $logFile);

        // 3. Sever connection thread server-side without affecting MySQL service
        $adminConn = new PDO('mysql:host=localhost;dbname=' . self::STAGING_DB . ';charset=utf8mb4', 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
        ]);
        $adminConn->exec("KILL CONNECTION {$victimThreadId}");
        usleep(20000); // 20ms

        // 4. Exercise engine evaluation on severed connection
        $exceptionCaught = false;
        $exceptionType = null;
        $exceptionMsg = null;

        try {
            // Direct call to evaluateAlert exercises findLatestObservation / query on severed thread
            $engine->evaluateAlert([
                'alert_id' => 980,
                'user_id' => 9001,
                'product_id' => 'synth_gap_t14_fail',
                'target_price' => 2499,
                'product_name' => 'SYNTH_FAIL_PRODUCT'
            ]);
        } catch (Exception $e) {
            $exceptionCaught = true;
            $exceptionType = get_class($e);
            $exceptionMsg = $e->getMessage();
        }

        // Test recordEvent on severed connection
        $recordEventResult = $engine->recordEvent([
            'alert_id' => 980,
            'user_id' => 9001,
            'product_id' => 'synth_gap_t14_fail',
            'observation_id' => 98001,
            'platform' => 'amazon',
            'observed_price' => 2199,
            'target_price' => 2499,
            'event_status' => 'pending',
            'notification_status' => 'unsent',
            'triggered_at' => $now
        ]);

        $dbCount = (int)$this->stagingConn->query("SELECT COUNT(*) FROM price_alert_events WHERE alert_id = 980")->fetchColumn();

        // Verify fail-closed: PDOException was caught during query, recordEvent safely returned null, zero events inserted
        $passed = ($exceptionCaught && $recordEventResult === null && $dbCount === 0);

        // Verify server health post-test
        $serverHealth = (int)$this->stagingConn->query("SELECT 1")->fetchColumn();

        $this->details['T14_ActualMariaDBConnectionFailure'] = [
            'killed_staging_thread_id' => $victimThreadId,
            'pdo_exception_caught' => $exceptionCaught,
            'exception_type' => $exceptionType,
            'exception_message' => $exceptionMsg,
            'record_event_result' => ($recordEventResult === null ? 'null (safely handled)' : $recordEventResult),
            'events_created_on_failure' => $dbCount,
            'server_health_post_test' => ($serverHealth === 1 ? 'HEALTHY' : 'UNHEALTHY'),
            'verdict' => $passed ? 'VERIFIED' : 'FAILED'
        ];

        return $passed;
    }

    // -------------------------------------------------------------------------
    // GAP 4: T15 — Separate-Process Lock Collision
    // -------------------------------------------------------------------------
    private function T15_SeparateProcessLockCollision(): bool {
        $lockFile = 'C:/xampp/smartcart_logs/staging_trigger_gap_test.lock';
        $resFileA = 'C:/xampp/smartcart_logs/lock_worker_A.json';
        $resFileB = 'C:/xampp/smartcart_logs/lock_worker_B.json';
        $resFileC = 'C:/xampp/smartcart_logs/lock_worker_C.json';

        if (file_exists($lockFile)) @unlink($lockFile);
        if (file_exists($resFileA)) @unlink($resFileA);
        if (file_exists($resFileB)) @unlink($resFileB);
        if (file_exists($resFileC)) @unlink($resFileC);

        $workerScript = __DIR__ . '/helpers/lock_test_worker.php';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ];

        // 1. Start Process A: holds lock for 3 seconds
        $cmdA = sprintf('C:\\xampp\\php\\php.exe "%s" --action=hold --duration=3 --lock_file="%s" --result_file="%s" --proc_name=WORKER_A', $workerScript, $lockFile, $resFileA);
        $pA = proc_open($cmdA, $descriptors, $pipesA);
        $statusA = proc_get_status($pA);
        $pidA = $statusA['pid'];

        // Wait 0.4s for Process A to reliably acquire lock
        usleep(400000);

        // 2. Start Process B: attempts to acquire lock while Process A is holding it
        $cmdB = sprintf('C:\\xampp\\php\\php.exe "%s" --action=try --lock_file="%s" --result_file="%s" --proc_name=WORKER_B', $workerScript, $lockFile, $resFileB);
        $pB = proc_open($cmdB, $descriptors, $pipesB);
        $statusB = proc_get_status($pB);
        $pidB = $statusB['pid'];
        $exitCodeB = proc_close($pB);

        // 3. Wait for Process A to release and exit
        $exitCodeA = proc_close($pA);

        // 4. Start Process C: attempts to acquire lock after Process A has released it
        $cmdC = sprintf('C:\\xampp\\php\\php.exe "%s" --action=try --lock_file="%s" --result_file="%s" --proc_name=WORKER_C', $workerScript, $lockFile, $resFileC);
        $pC = proc_open($cmdC, $descriptors, $pipesC);
        $statusC = proc_get_status($pC);
        $pidC = $statusC['pid'];
        $exitCodeC = proc_close($pC);

        $dataA = file_exists($resFileA) ? json_decode(file_get_contents($resFileA), true) : null;
        $dataB = file_exists($resFileB) ? json_decode(file_get_contents($resFileB), true) : null;
        $dataC = file_exists($resFileC) ? json_decode(file_get_contents($resFileC), true) : null;

        // Process A exit 0 (acquired & held)
        // Process B exit 2 (collision detected!)
        // Process C exit 0 (acquired & released successfully after A)
        $passed = ($exitCodeA === 0 && $exitCodeB === 2 && $exitCodeC === 0 &&
                   ($dataA['acquired'] ?? false) === true &&
                   ($dataB['collision_detected'] ?? false) === true &&
                   ($dataC['acquired'] ?? false) === true);

        $this->details['T15_SeparateProcessLockCollision'] = [
            'process_A_holder' => ['pid' => $pidA, 'exit_code' => $exitCodeA, 'acquired' => $dataA['acquired'] ?? null, 'timestamp' => $dataA['timestamp'] ?? null],
            'process_B_collided' => ['pid' => $pidB, 'exit_code' => $exitCodeB, 'collision_detected' => $dataB['collision_detected'] ?? null, 'timestamp' => $dataB['timestamp'] ?? null],
            'process_C_reacquired' => ['pid' => $pidC, 'exit_code' => $exitCodeC, 'acquired' => $dataC['acquired'] ?? null, 'timestamp' => $dataC['timestamp'] ?? null],
            'verdict' => $passed ? 'VERIFIED' : 'FAILED'
        ];

        return $passed;
    }
}

// CLI Entry Point
if (php_sapi_name() === 'cli') {
    try {
        $runner = new GapClosureIntegrationTestRunner();
        $data = $runner->runAll();
        $allPassed = !in_array(false, $data['results'], true);
        exit($allPassed ? 0 : 1);
    } catch (Exception $e) {
        fwrite(STDERR, "FATAL GAP RUNNER EXCEPTION: " . $e->getMessage() . "\n");
        exit(1);
    }
}
