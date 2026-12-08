<?php
/**
 * Smart Cart AI - Isolated Automated Unit Tests for PriceAlertTriggerEngine
 * =========================================================================
 * 
 * SAFETY NOTICE:
 * This test suite executes exclusively against an isolated in-memory SQLite database (`sqlite::memory:`).
 * ZERO read or write operations are dispatched against the production MariaDB `smart_cart` database.
 * No real user alerts or marketplace observations are created or altered.
 */

require_once __DIR__ . '/../integrations/services/PriceAlertTriggerEngine.php';
require_once __DIR__ . '/../integrations/services/MarketplaceCollectionLock.php';

class PriceAlertTriggerEngineTest {
    private PDO $db;
    private PriceAlertTriggerEngine $engine;
    private string $testLogFile;
    private array $results = [];

    public function __construct() {
        $this->testLogFile = __DIR__ . '/../logs/test_trigger.log';
        if (file_exists($this->testLogFile)) {
            @unlink($this->testLogFile);
        }
    }

    /**
     * Initializes a fresh in-memory SQLite database fixture for every test.
     */
    private function setupFixture(): void {
        $this->db = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]);

        // 1. Schema Fixtures
        $this->db->exec("
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE
            );

            CREATE TABLE products (
                id TEXT PRIMARY KEY,
                name TEXT NOT NULL,
                numeric_price INTEGER NOT NULL
            );

            CREATE TABLE price_tracking (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                product_id TEXT NOT NULL,
                target_price INTEGER NOT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL,
                updated_at TEXT
            );

            CREATE TABLE marketplace_price_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                product_id TEXT NOT NULL,
                platform TEXT NOT NULL,
                observation_source TEXT NOT NULL DEFAULT 'retailer_api',
                verification_status TEXT NOT NULL DEFAULT 'verified',
                platform_item_id TEXT,
                observed_price INTEGER NOT NULL,
                original_price INTEGER,
                in_stock INTEGER NOT NULL DEFAULT 1,
                product_url TEXT,
                observed_at TEXT NOT NULL,
                observation_hash TEXT UNIQUE
            );

            CREATE TABLE price_alert_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                alert_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                product_id TEXT NOT NULL,
                observation_id INTEGER NOT NULL,
                platform TEXT NOT NULL,
                observed_price INTEGER NOT NULL,
                target_price INTEGER NOT NULL,
                event_status TEXT NOT NULL DEFAULT 'pending',
                notification_status TEXT NOT NULL DEFAULT 'unsent',
                triggered_at TEXT NOT NULL,
                created_at TEXT NOT NULL,
                UNIQUE (alert_id, observation_id)
            );
        ");

        // Seed default test user & product
        $this->db->exec("INSERT INTO users (id, name, email) VALUES (10, 'Aarav Mehta', 'aarav@example.com')");
        $this->db->exec("INSERT INTO users (id, name, email) VALUES (17, 'Jayaprakash G', 'jaya@example.com')");
        $this->db->exec("INSERT INTO products (id, name, numeric_price) VALUES ('jbl_510bt', 'JBL Tune 510BT', 2799)");

        $this->engine = new PriceAlertTriggerEngine($this->db, $this->testLogFile);
    }

    public function runAll(): array {
        echo "====================================================================\n";
        echo "STARTING ISOLATED UNIT TESTS: PriceAlertTriggerEngine\n";
        echo "Environment: In-Memory SQLite Fixture (Zero Production Database Writes)\n";
        echo "====================================================================\n\n";

        $tests = [
            'testPriceAboveTarget',
            'testPriceEqualToTarget',
            'testPriceBelowTarget',
            'testOutOfStockObservation',
            'testInvalidOrZeroPrice',
            'testSyntheticOrCatalogSource',
            'testStaleObservation',
            'testInactiveAlert',
            'testMultipleUsersTrackingSameProduct',
            'testDuplicateObservationProcessing',
            'testCooldownSuppression',
            'testDeeperPriceDropDuringCooldown',
            'testConcurrentRunIdempotency',
            'testDatabaseConnectionFailure',
            'testLockCollisionAndRelease',
            'testMissingProvenanceColumnsFailsClosed',
            'testSchemaInspectionFailureFailsClosed',
            'testVerifiedObservationTriggersAlert',
            'testUnverifiedObservationDoesNotTriggerAlert',
            'testCorroboratedObservationDoesNotTriggerAlert',
            'testFlaggedAnomalyObservationDoesNotTriggerAlert',
            'testRejectedObservationDoesNotTriggerAlert',
            'testLegacyImportObservationDoesNotTriggerAlert',
            'testExistingAlertRecordsPreservedWhenSchemaFails'
        ];

        foreach ($tests as $test) {
            $this->setupFixture();
            try {
                $passed = $this->$test();
                $this->results[$test] = $passed;
                echo sprintf("[%s] %s\n", $passed ? "PASS" : "FAIL", $test);
            } catch (Exception $e) {
                $this->results[$test] = false;
                echo sprintf("[FAIL] %s - Exception: %s\n", $test, $e->getMessage());
            }
        }

        echo "\n====================================================================\n";
        $passCount = count(array_filter($this->results));
        $totalCount = count($this->results);
        echo sprintf("TEST SUMMARY: %d / %d PASSED (%.1f%%)\n", $passCount, $totalCount, ($passCount / $totalCount) * 100);
        echo "====================================================================\n";

        // Clean up test log
        if (file_exists($this->testLogFile)) {
            @unlink($this->testLogFile);
        }

        return $this->results;
    }

    // 1. Price above target (Condition not met)
    private function testPriceAboveTarget(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at) VALUES (101, 'jbl_510bt', 'amazon', 2799, 1, '$now')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();

        $count = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();
        return $code === 0 && $metrics['condition_not_met'] === 1 && $count == 0;
    }

    // 2. Price equal to target (Trigger condition met)
    private function testPriceEqualToTarget(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at) VALUES (101, 'jbl_510bt', 'amazon', 2499, 1, '$now')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();

        $event = $this->db->query("SELECT * FROM price_alert_events WHERE alert_id = 1")->fetch();
        return $code === 0 && $metrics['events_triggered'] === 1 && $event && $event['event_status'] === 'pending' && $event['observed_price'] == 2499;
    }

    // 3. Price below target (Trigger condition met)
    private function testPriceBelowTarget(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at) VALUES (101, 'jbl_510bt', 'flipkart', 2299, 1, '$now')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();

        $event = $this->db->query("SELECT * FROM price_alert_events WHERE alert_id = 1")->fetch();
        return $code === 0 && $metrics['events_triggered'] === 1 && $event && $event['event_status'] === 'pending' && $event['observed_price'] == 2299;
    }

    // 4. Out-of-stock observation (in_stock = 0 must never trigger)
    private function testOutOfStockObservation(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at) VALUES (101, 'jbl_510bt', 'amazon', 1999, 0, '$now')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();

        $count = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();
        return $code === 0 && $metrics['no_observation'] === 1 && $count == 0;
    }

    // 5. Invalid or zero price (<= 0 must be rejected)
    private function testInvalidOrZeroPrice(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at) VALUES (101, 'jbl_510bt', 'amazon', 0, 1, '$now')");

        $code = $this->engine->run();
        $count = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();
        return $code === 0 && $count == 0;
    }

    // 6. Synthetic or catalog source (Only marketplace_price_history is read)
    private function testSyntheticOrCatalogSource(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        // No row in marketplace_price_history

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();
        $count = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();
        return $code === 0 && $metrics['no_observation'] === 1 && $count == 0;
    }

    // 7. Stale observation (> max_age hours rejected)
    private function testStaleObservation(): bool {
        $staleTime = date('Y-m-d H:i:s', strtotime('-48 hours'));
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at) VALUES (101, 'jbl_510bt', 'amazon', 1999, 1, '$staleTime')");

        $code = $this->engine->run(24); // max age 24 hours
        $metrics = $this->engine->getMetrics();
        $count = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();
        return $code === 0 && $metrics['no_observation'] === 1 && $count == 0;
    }

    // 8. Inactive alert (is_active = 0 ignored)
    private function testInactiveAlert(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 0, '$now')");
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at) VALUES (101, 'jbl_510bt', 'amazon', 1999, 1, '$now')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();
        $count = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();
        return $code === 0 && $metrics['active_alerts_evaluated'] === 0 && $count == 0;
    }

    // 9. Multiple users tracking the same product (Isolated independent triggers)
    private function testMultipleUsersTrackingSameProduct(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (2, 17, 'jbl_510bt', 2599, 1, '$now')");
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at) VALUES (101, 'jbl_510bt', 'amazon', 2399, 1, '$now')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();

        $events = $this->db->query("SELECT alert_id, user_id, observed_price, event_status FROM price_alert_events ORDER BY alert_id ASC")->fetchAll();
        return $code === 0 && $metrics['events_triggered'] === 2 && count($events) === 2 &&
               $events[0]['user_id'] == 10 && $events[1]['user_id'] == 17;
    }

    // 10. Duplicate observation processing (Idempotency)
    private function testDuplicateObservationProcessing(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at) VALUES (101, 'jbl_510bt', 'amazon', 2399, 1, '$now')");

        // Run 1: triggers event
        $this->engine->run();
        $count1 = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();

        // Run 2: skips duplicate
        $engine2 = new PriceAlertTriggerEngine($this->db, $this->testLogFile);
        $engine2->run();
        $metrics2 = $engine2->getMetrics();
        $count2 = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();

        return $count1 == 1 && $count2 == 1 && $metrics2['duplicate_skipped'] === 1;
    }

    // 11. Cooldown suppression (Steady low price within 24h suppressed)
    private function testCooldownSuppression(): bool {
        $time1 = date('Y-m-d H:i:s', strtotime('-6 hours'));
        $time2 = date('Y-m-d H:i:s');

        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$time1')");
        // Pre-existing trigger 6h ago at 2399
        $this->db->exec("INSERT INTO price_alert_events (id, alert_id, user_id, product_id, observation_id, platform, observed_price, target_price, event_status, notification_status, triggered_at, created_at)
                         VALUES (1, 1, 10, 'jbl_510bt', 101, 'amazon', 2399, 2499, 'pending', 'sent', '$time1', '$time1')");

        // New observation today at same price 2399
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at) VALUES (102, 'jbl_510bt', 'amazon', 2399, 1, '$time2')");

        $code = $this->engine->run(24, 24);
        $metrics = $this->engine->getMetrics();

        $latestEvent = $this->db->query("SELECT * FROM price_alert_events WHERE observation_id = 102")->fetch();
        return $code === 0 && $metrics['events_suppressed'] === 1 && $latestEvent && $latestEvent['event_status'] === 'suppressed';
    }

    // 12. Deeper price drop during cooldown (Breaks cooldown, fires trigger)
    private function testDeeperPriceDropDuringCooldown(): bool {
        $time1 = date('Y-m-d H:i:s', strtotime('-6 hours'));
        $time2 = date('Y-m-d H:i:s');

        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$time1')");
        // Pre-existing trigger 6h ago at 2399
        $this->db->exec("INSERT INTO price_alert_events (id, alert_id, user_id, product_id, observation_id, platform, observed_price, target_price, event_status, notification_status, triggered_at, created_at)
                         VALUES (1, 1, 10, 'jbl_510bt', 101, 'amazon', 2399, 2499, 'pending', 'sent', '$time1', '$time1')");

        // Deeper drop to 2199!
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at) VALUES (102, 'jbl_510bt', 'amazon', 2199, 1, '$time2')");

        $code = $this->engine->run(24, 24);
        $metrics = $this->engine->getMetrics();

        $latestEvent = $this->db->query("SELECT * FROM price_alert_events WHERE observation_id = 102")->fetch();
        return $code === 0 && $metrics['events_triggered'] === 1 && $latestEvent && $latestEvent['event_status'] === 'pending' && $latestEvent['observed_price'] == 2199;
    }

    // 13. Concurrent run / race condition idempotency (Unique constraint integrity)
    private function testConcurrentRunIdempotency(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");

        // Direct recordEvent test
        $id1 = $this->engine->recordEvent([
            'alert_id' => 1,
            'user_id' => 10,
            'product_id' => 'jbl_510bt',
            'observation_id' => 101,
            'platform' => 'amazon',
            'observed_price' => 2399,
            'target_price' => 2499,
            'event_status' => 'pending',
            'notification_status' => 'unsent',
            'triggered_at' => $now
        ]);

        // Attempt exact duplicate insert (simulates race condition bypass)
        $id2 = $this->engine->recordEvent([
            'alert_id' => 1,
            'user_id' => 10,
            'product_id' => 'jbl_510bt',
            'observation_id' => 101,
            'platform' => 'amazon',
            'observed_price' => 2399,
            'target_price' => 2499,
            'event_status' => 'pending',
            'notification_status' => 'unsent',
            'triggered_at' => $now
        ]);

        return $id1 !== null && $id2 === null;
    }

    // 14. Database connection failure (Fail closed, returns exit code 1)
    private function testDatabaseConnectionFailure(): bool {
        $brokenEngine = new PriceAlertTriggerEngine(null, $this->testLogFile);
        $reflection = new ReflectionClass($brokenEngine);
        $connProp = $reflection->getProperty('conn');
        $connProp->setAccessible(true);
        $connProp->setValue($brokenEngine, null);

        $code = $brokenEngine->run();
        $metrics = $brokenEngine->getMetrics();

        return $code === 1 && $metrics['errors'] === 1;
    }

    // 15. Lock collision and lock release
    private function testLockCollisionAndRelease(): bool {
        $lockFile = 'C:/xampp/smartcart_logs/test_trigger_runner.lock';
        $lock1 = new MarketplaceCollectionLock($lockFile);
        $lock2 = new MarketplaceCollectionLock($lockFile);

        $acq1 = $lock1->acquire();
        $acq2 = $lock2->acquire(); // Must fail (collision)

        $lock1->release();
        $acq3 = $lock2->acquire(); // Must succeed now
        $lock2->release();

        if (file_exists($lockFile)) {
            @unlink($lockFile);
        }

        return $acq1 === true && $acq2 === false && $acq3 === true;
    }

    // 16. Missing provenance columns (FAIL-CLOSED: halts safely, 0 new triggers)
    private function testMissingProvenanceColumnsFailsClosed(): bool {
        // Re-create table strictly WITHOUT verification_status column
        $this->db->exec("DROP TABLE marketplace_price_history");
        $this->db->exec("
            CREATE TABLE marketplace_price_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                product_id TEXT NOT NULL,
                platform TEXT NOT NULL,
                platform_item_id TEXT,
                observed_price INTEGER NOT NULL,
                in_stock INTEGER NOT NULL DEFAULT 1,
                observed_at TEXT NOT NULL
            );
        ");
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        // Observed price <= target price, but schema is unmigrated/missing verification_status
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at) VALUES (101, 'jbl_510bt', 'amazon', 2299, 1, '$now')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();
        $eventCount = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();

        // Must exit cleanly with 0, 0 events triggered, 0 evaluated
        return $code === 0 && $metrics['events_triggered'] === 0 && $eventCount == 0 && !$this->engine->isProvenanceSchemaReady();
    }

    // 17. Schema inspection failure (FAIL-CLOSED: halts safely on exception)
    private function testSchemaInspectionFailureFailsClosed(): bool {
        // Simulate a broken/dropped table causing inspection failure
        $this->db->exec("DROP TABLE marketplace_price_history");
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");

        $ready = $this->engine->isProvenanceSchemaReady();
        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();

        return $ready === false && $code === 0 && $metrics['events_triggered'] === 0;
    }

    // 18. Verified observation (Triggers alert when price <= target)
    private function testVerifiedObservationTriggersAlert(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, verification_status, observation_source) VALUES (101, 'jbl_510bt', 'amazon', 2399, 1, '$now', 'verified', 'retailer_api')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();
        $event = $this->db->query("SELECT * FROM price_alert_events WHERE alert_id = 1")->fetch();

        return $code === 0 && $metrics['events_triggered'] === 1 && $event && $event['event_status'] === 'pending';
    }

    // 19. Unverified observation (Never triggers alert)
    private function testUnverifiedObservationDoesNotTriggerAlert(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        // User-submitted unverified price below target
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, verification_status, observation_source) VALUES (101, 'jbl_510bt', 'amazon', 1999, 1, '$now', 'unverified', 'user_submission')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();
        $eventCount = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();

        return $code === 0 && $metrics['events_triggered'] === 0 && $eventCount == 0 && $metrics['no_observation'] === 1;
    }

    // 20. Corroborated observation (Never triggers alert)
    private function testCorroboratedObservationDoesNotTriggerAlert(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        // Community-corroborated price below target
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, verification_status, observation_source) VALUES (101, 'jbl_510bt', 'flipkart', 1899, 1, '$now', 'corroborated', 'user_submission')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();
        $eventCount = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();

        return $code === 0 && $metrics['events_triggered'] === 0 && $eventCount == 0 && $metrics['no_observation'] === 1;
    }

    // 21. Flagged anomaly observation (Never triggers alert)
    private function testFlaggedAnomalyObservationDoesNotTriggerAlert(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        // Malicious/extreme price drop flagged as anomaly
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, verification_status, observation_source) VALUES (101, 'jbl_510bt', 'amazon', 499, 1, '$now', 'flagged_anomaly', 'user_submission')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();
        $eventCount = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();

        return $code === 0 && $metrics['events_triggered'] === 0 && $eventCount == 0 && $metrics['no_observation'] === 1;
    }

    // 22. Rejected observation (Never triggers alert)
    private function testRejectedObservationDoesNotTriggerAlert(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, verification_status, observation_source) VALUES (101, 'jbl_510bt', 'amazon', 1200, 1, '$now', 'rejected', 'user_submission')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();
        $eventCount = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();

        return $code === 0 && $metrics['events_triggered'] === 0 && $eventCount == 0 && $metrics['no_observation'] === 1;
    }

    // 23. Legacy import observation (Never triggers alert)
    private function testLegacyImportObservationDoesNotTriggerAlert(): bool {
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        $this->db->exec("INSERT INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, verification_status, observation_source) VALUES (101, 'jbl_510bt', 'amazon', 2100, 1, '$now', 'unverified', 'legacy_import')");

        $code = $this->engine->run();
        $metrics = $this->engine->getMetrics();
        $eventCount = $this->db->query("SELECT COUNT(*) FROM price_alert_events")->fetchColumn();

        return $code === 0 && $metrics['events_triggered'] === 0 && $eventCount == 0 && $metrics['no_observation'] === 1;
    }

    // 24. Existing alert records remain unchanged when schema fails
    private function testExistingAlertRecordsPreservedWhenSchemaFails(): bool {
        // Seed active alert and pre-existing alert event
        $now = date('Y-m-d H:i:s');
        $this->db->exec("INSERT INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at) VALUES (1, 10, 'jbl_510bt', 2499, 1, '$now')");
        $this->db->exec("INSERT INTO price_alert_events (id, alert_id, user_id, product_id, observation_id, platform, observed_price, target_price, event_status, notification_status, triggered_at, created_at) 
                         VALUES (50, 1, 10, 'jbl_510bt', 99, 'amazon', 2300, 2499, 'processed', 'sent', '$now', '$now')");

        // Re-create marketplace_price_history WITHOUT verification_status (missing schema state)
        $this->db->exec("DROP TABLE marketplace_price_history");
        $this->db->exec("
            CREATE TABLE marketplace_price_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                product_id TEXT NOT NULL,
                platform TEXT NOT NULL,
                observed_price INTEGER NOT NULL,
                in_stock INTEGER NOT NULL DEFAULT 1,
                observed_at TEXT NOT NULL
            );
        ");

        $code = $this->engine->run();

        // Verify pre-existing alert event record is 100% intact and unchanged
        $event = $this->db->query("SELECT * FROM price_alert_events WHERE id = 50")->fetch();
        $alert = $this->db->query("SELECT * FROM price_tracking WHERE id = 1")->fetch();

        return $code === 0 && 
               $event && 
               $event['observed_price'] == 2300 && 
               $event['event_status'] === 'processed' &&
               $alert &&
               $alert['target_price'] == 2499 &&
               $alert['is_active'] == 1;
    }
}

// CLI Execution Entry Point
if (php_sapi_name() === 'cli') {
    $tester = new PriceAlertTriggerEngineTest();
    $results = $tester->runAll();
    $allPassed = !in_array(false, $results, true);
    exit($allPassed ? 0 : 1);
}
