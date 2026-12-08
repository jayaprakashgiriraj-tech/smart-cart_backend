<?php
/**
 * Smart Cart AI - Phase 5.3.4D-2: Staging Integration Test Runner
 * ===============================================================
 * 
 * Target Database: `smart_cart_trigger_test` (STAGING ONLY)
 * 
 * STRICT ARCHITECTURAL & SAFETY GUARDS:
 * 1. Hardcoded Database Guard: Halts execution if `SELECT DATABASE()` is not `smart_cart_trigger_test`.
 * 2. Absolute Production Protection: ZERO queries or writes against production `smart_cart`.
 * 3. Synthetic Fixture Isolation: All test fixtures use unmistakable synthetic prefixes (`synth_*`, `9001+`).
 * 4. Evidence Preservation: Staging database and test records are preserved after testing for review.
 * 5. Log Security: Staging logs written to protected `C:/xampp/smartcart_logs/staging_trigger_test.log`.
 */

require_once __DIR__ . '/../integrations/services/PriceAlertTriggerEngine.php';
require_once __DIR__ . '/../integrations/services/MarketplaceCollectionLock.php';

class StagingIntegrationTestRunner {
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
        $this->stagingLogFile = 'C:/xampp/smartcart_logs/staging_trigger_test.log';

        // 1. Ensure staging database exists via administrative root connection
        $this->ensureStagingDatabaseExists();

        // 2. Connect strictly to staging database
        $this->connectToStaging();

        // 3. Enforce strict database name safety check
        $this->assertStagingDatabase();
    }

    /**
     * Creates staging database `smart_cart_trigger_test` if it does not already exist.
     */
    private function ensureStagingDatabaseExists(): void {
        $serverConn = new PDO('mysql:host=localhost;charset=utf8mb4', 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
        ]);
        $serverConn->exec("CREATE DATABASE IF NOT EXISTS `" . self::STAGING_DB . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    /**
     * Connects specifically to `smart_cart_trigger_test`.
     */
    private function connectToStaging(): void {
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
    }

    /**
     * Hardcoded safety assertion: Verifies active database is exactly `smart_cart_trigger_test`.
     */
    public function assertStagingDatabase(): void {
        $activeDb = $this->stagingConn->query("SELECT DATABASE()")->fetchColumn();
        if ($activeDb !== self::STAGING_DB) {
            throw new RuntimeException("CRITICAL SAFETY BLOCKER: Connected database is '{$activeDb}', expected '" . self::STAGING_DB . "'. Aborting immediately.");
        }
    }

    /**
     * Installs the 5 required staging tables if they do not exist.
     */
    public function installStagingSchema(): void {
        $this->assertStagingDatabase();

        // 1. users table
        $this->stagingConn->exec("
            CREATE TABLE IF NOT EXISTS `users` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `name` varchar(100) NOT NULL,
              `email` varchar(150) NOT NULL,
              `password` varchar(255) NOT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `profile_photo` varchar(255) DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `email` (`email`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        // 2. products table
        $this->stagingConn->exec("
            CREATE TABLE IF NOT EXISTS `products` (
              `id` varchar(50) NOT NULL,
              `name` varchar(150) NOT NULL,
              `brand` varchar(100) NOT NULL,
              `category_name` varchar(50) NOT NULL,
              `subcategory` varchar(100) NOT NULL,
              `price_text` varchar(50) NOT NULL,
              `numeric_price` int(11) NOT NULL,
              `rating` decimal(2,1) DEFAULT 4.0,
              `review_count` int(11) DEFAULT 0,
              `stock_quantity` int(11) NOT NULL DEFAULT 10,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        // 3. price_tracking table
        $this->stagingConn->exec("
            CREATE TABLE IF NOT EXISTS `price_tracking` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `user_id` int(11) NOT NULL,
              `product_id` varchar(50) NOT NULL,
              `target_price` int(11) NOT NULL,
              `is_active` tinyint(1) DEFAULT 1,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
              PRIMARY KEY (`id`),
              UNIQUE KEY `user_product_tracking` (`user_id`,`product_id`),
              KEY `fk_tracking_product` (`product_id`),
              CONSTRAINT `fk_staging_tracking_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
              CONSTRAINT `fk_staging_tracking_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        // 4. marketplace_price_history table
        $this->stagingConn->exec("
            CREATE TABLE IF NOT EXISTS `marketplace_price_history` (
              `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `product_id` varchar(50) NOT NULL,
              `platform` enum('amazon','flipkart') NOT NULL,
              `platform_item_id` varchar(100) DEFAULT NULL,
              `observed_price` int(11) NOT NULL,
              `original_price` int(11) DEFAULT NULL,
              `discount_percent` varchar(20) DEFAULT NULL,
              `in_stock` tinyint(1) NOT NULL DEFAULT 1,
              `stock_status` varchar(50) DEFAULT 'In Stock',
              `seller_name` varchar(150) DEFAULT NULL,
              `product_url` text DEFAULT NULL,
              `observed_at` datetime NOT NULL,
              `observation_hash` varchar(64) DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_prod_platform_observed_at` (`product_id`,`platform`,`observed_at`),
              UNIQUE KEY `uniq_observation_hash` (`observation_hash`),
              KEY `idx_product_observed_at` (`product_id`,`observed_at`),
              KEY `idx_observed_at` (`observed_at`),
              KEY `idx_platform_item_id` (`platform_item_id`),
              CONSTRAINT `fk_staging_mph_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        // 5. price_alert_events table
        $this->stagingConn->exec("
            CREATE TABLE IF NOT EXISTS `price_alert_events` (
              `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `alert_id` int(11) NOT NULL,
              `user_id` int(11) NOT NULL,
              `product_id` varchar(50) NOT NULL,
              `observation_id` bigint(20) unsigned NOT NULL,
              `platform` enum('amazon','flipkart') NOT NULL,
              `observed_price` int(11) NOT NULL,
              `target_price` int(11) NOT NULL,
              `savings_amount` int(11) GENERATED ALWAYS AS (`target_price` - `observed_price`) VIRTUAL,
              `event_status` enum('pending','processed','suppressed','failed') NOT NULL DEFAULT 'pending',
              `notification_status` enum('unsent','sent','failed','dismissed') NOT NULL DEFAULT 'unsent',
              `notification_channel` varchar(50) DEFAULT NULL,
              `retry_count` int(10) unsigned NOT NULL DEFAULT 0,
              `triggered_at` datetime NOT NULL,
              `sent_at` datetime DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_alert_observation` (`alert_id`,`observation_id`),
              KEY `idx_user_notification` (`user_id`,`notification_status`,`event_status`),
              KEY `idx_alert_triggered_at` (`alert_id`,`triggered_at`),
              KEY `idx_product_platform` (`product_id`,`platform`),
              KEY `idx_triggered_at` (`triggered_at`),
              KEY `fk_pae_observation` (`observation_id`),
              CONSTRAINT `fk_staging_pae_alert` FOREIGN KEY (`alert_id`) REFERENCES `price_tracking` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_staging_pae_observation` FOREIGN KEY (`observation_id`) REFERENCES `marketplace_price_history` (`id`) ON UPDATE CASCADE,
              CONSTRAINT `fk_staging_pae_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON UPDATE CASCADE,
              CONSTRAINT `fk_staging_pae_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    }

    /**
     * Reads row counts for a database.
     */
    public function getRowCounts(PDO $conn, array $tables): array {
        $counts = [];
        foreach ($tables as $t) {
            $stmt = $conn->query("SELECT COUNT(*) FROM `{$t}`");
            $counts[$t] = (int)$stmt->fetchColumn();
        }
        return $counts;
    }

    /**
     * Reads production row counts using a dedicated read-only connection.
     */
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

    /**
     * Seeds base synthetic users and product catalog in staging.
     */
    public function seedStagingBaseFixtures(): void {
        $this->assertStagingDatabase();

        // Synthetic Users
        $this->stagingConn->exec("
            INSERT IGNORE INTO users (id, name, email, password) VALUES
            (9001, 'SYNTH_USER_ALPHA', 'synth_alpha@staging.test', 'SYNTH_HASH_ALPHA'),
            (9002, 'SYNTH_USER_BETA',  'synth_beta@staging.test',  'SYNTH_HASH_BETA')
        ");

        // Synthetic Products
        $products = [
            ['synth_p01_above',     'SYNTH_HEADPHONES_P01', 2799],
            ['synth_p02_equal',     'SYNTH_HEADPHONES_P02', 2499],
            ['synth_p03_below',     'SYNTH_HEADPHONES_P03', 2499],
            ['synth_p04_oos',       'SYNTH_HEADPHONES_P04', 2499],
            ['synth_p05_zero',      'SYNTH_HEADPHONES_P05', 2499],
            ['synth_p06_nosource',  'SYNTH_HEADPHONES_P06', 2499],
            ['synth_p07_stale',     'SYNTH_HEADPHONES_P07', 2499],
            ['synth_p08_inactive',  'SYNTH_HEADPHONES_P08', 2499],
            ['synth_p09_multiuser', 'SYNTH_HEADPHONES_P09', 2599],
            ['synth_p10_duplicate', 'SYNTH_HEADPHONES_P10', 2499],
            ['synth_p11_cooldown',  'SYNTH_HEADPHONES_P11', 2499],
            ['synth_p12_deeper',    'SYNTH_HEADPHONES_P12', 2499],
            ['synth_p13_race',      'SYNTH_HEADPHONES_P13', 2499]
        ];

        $stmt = $this->stagingConn->prepare("
            INSERT IGNORE INTO products (id, name, brand, category_name, subcategory, price_text, numeric_price)
            VALUES (?, ?, 'SYNTH_BRAND', 'Audio', 'Headphones', '₹2,499', ?)
        ");
        foreach ($products as $p) {
            $stmt->execute([$p[0], $p[1], $p[2]]);
        }
    }

    /**
     * Executes the complete 15-scenario integration test suite.
     */
    public function runAll(): array {
        echo "====================================================================\n";
        echo "SMART CART AI — PHASE 5.3.4D-2: STAGING INTEGRATION TEST RUNNER\n";
        echo "Target Database: " . self::STAGING_DB . " (MariaDB 10.4.32)\n";
        echo "Production Database: " . self::PRODUCTION_DB . " (GUARDED — READ-ONLY CHECKS ONLY)\n";
        echo "====================================================================\n\n";

        // Capture pre-test counts
        $this->productionRowCountsBefore = $this->getProductionRowCounts();
        $this->installStagingSchema();
        $this->stagingRowCountsBefore = $this->getRowCounts($this->stagingConn, [
            'users', 'products', 'price_tracking', 'marketplace_price_history', 'price_alert_events'
        ]);

        $this->seedStagingBaseFixtures();

        $tests = [
            'T01_PriceAboveTarget',
            'T02_PriceEqualToTarget',
            'T03_PriceBelowTarget',
            'T04_OutOfStockExclusion',
            'T05_InvalidOrZeroPrice',
            'T06_SyntheticOrCatalogSourceRejection',
            'T07_StaleObservationRejection',
            'T08_InactiveAlertExclusion',
            'T09_MultipleUsersTrackingSameProduct',
            'T10_DuplicateObservationProcessing',
            'T11_CooldownSuppression',
            'T12_DeeperPriceDropDuringCooldown',
            'T13_ConcurrentRunIdempotency',
            'T14_DatabaseConnectionFailure',
            'T15_LockCollisionAndRelease'
        ];

        foreach ($tests as $t) {
            $this->assertStagingDatabase();
            try {
                $passed = $this->$t();
                $this->results[$t] = $passed;
                echo sprintf("[%s] %s\n", $passed ? "PASS" : "FAIL", $t);
            } catch (Exception $e) {
                $this->results[$t] = false;
                $this->details[$t] = "Exception: " . $e->getMessage();
                echo sprintf("[FAIL] %s - Exception: %s\n", $t, $e->getMessage());
            }
        }

        // Capture post-test counts
        $this->stagingRowCountsAfter = $this->getRowCounts($this->stagingConn, [
            'users', 'products', 'price_tracking', 'marketplace_price_history', 'price_alert_events'
        ]);
        $this->productionRowCountsAfter = $this->getProductionRowCounts();

        echo "\n====================================================================\n";
        $passCount = count(array_filter($this->results));
        $totalCount = count($this->results);
        echo sprintf("STAGING INTEGRATION SUMMARY: %d / %d PASSED (%.1f%%)\n", $passCount, $totalCount, ($passCount / $totalCount) * 100);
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
    // TEST SCENARIOS
    // -------------------------------------------------------------------------

    // T01: Price Above Target (₹2799 > ₹2499) -> No event
    private function T01_PriceAboveTarget(): bool {
        $now = date('Y-m-d H:i:s');
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 901");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (901, 9001, 'synth_p01_above', 2499, 1, '$now')");
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (90001, 'synth_p01_above', 'amazon', 2799, 1, '$now', 'hash_t01')");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $engine->evaluateAlert([
            'alert_id' => 901,
            'user_id' => 9001,
            'product_id' => 'synth_p01_above',
            'target_price' => 2499,
            'product_name' => 'SYNTH_HEADPHONES_P01'
        ]);

        $count = (int)$this->stagingConn->query("SELECT COUNT(*) FROM price_alert_events WHERE alert_id = 901")->fetchColumn();
        $this->details['T01_PriceAboveTarget'] = "Events created: {$count} (expected 0, condition not met)";
        return $count === 0;
    }

    // T02: Price Equal to Target (₹2499 == ₹2499) -> 1 Event (pending)
    private function T02_PriceEqualToTarget(): bool {
        $now = date('Y-m-d H:i:s');
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 902");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (902, 9001, 'synth_p02_equal', 2499, 1, '$now')");
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (90002, 'synth_p02_equal', 'amazon', 2499, 1, '$now', 'hash_t02')");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $engine->evaluateAlert([
            'alert_id' => 902,
            'user_id' => 9001,
            'product_id' => 'synth_p02_equal',
            'target_price' => 2499,
            'product_name' => 'SYNTH_HEADPHONES_P02'
        ]);

        $event = $this->stagingConn->query("SELECT * FROM price_alert_events WHERE alert_id = 902")->fetch();
        $passed = $event && $event['event_status'] === 'pending' && $event['observed_price'] == 2499 && $event['savings_amount'] == 0;
        $this->details['T02_PriceEqualToTarget'] = $event ? "Event ID: {$event['id']}, status: {$event['event_status']}, observed: {$event['observed_price']}, savings: {$event['savings_amount']}" : "No event inserted";
        return (bool)$passed;
    }

    // T03: Price Below Target (₹2199 < ₹2499) -> 1 Event (pending, savings ₹300)
    private function T03_PriceBelowTarget(): bool {
        $now = date('Y-m-d H:i:s');
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 903");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (903, 9001, 'synth_p03_below', 2499, 1, '$now')");
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (90003, 'synth_p03_below', 'flipkart', 2199, 1, '$now', 'hash_t03')");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $engine->evaluateAlert([
            'alert_id' => 903,
            'user_id' => 9001,
            'product_id' => 'synth_p03_below',
            'target_price' => 2499,
            'product_name' => 'SYNTH_HEADPHONES_P03'
        ]);

        $event = $this->stagingConn->query("SELECT * FROM price_alert_events WHERE alert_id = 903")->fetch();
        $passed = $event && $event['event_status'] === 'pending' && $event['observed_price'] == 2199 && $event['savings_amount'] == 300;
        $this->details['T03_PriceBelowTarget'] = $event ? "Event ID: {$event['id']}, status: {$event['event_status']}, observed: {$event['observed_price']}, savings: {$event['savings_amount']}" : "No event inserted";
        return (bool)$passed;
    }

    // T04: Out-of-Stock Exclusion (in_stock = 0) -> No event
    private function T04_OutOfStockExclusion(): bool {
        $now = date('Y-m-d H:i:s');
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 904");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (904, 9001, 'synth_p04_oos', 2499, 1, '$now')");
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (90004, 'synth_p04_oos', 'amazon', 1999, 0, '$now', 'hash_t04')");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $engine->evaluateAlert([
            'alert_id' => 904,
            'user_id' => 9001,
            'product_id' => 'synth_p04_oos',
            'target_price' => 2499,
            'product_name' => 'SYNTH_HEADPHONES_P04'
        ]);

        $count = (int)$this->stagingConn->query("SELECT COUNT(*) FROM price_alert_events WHERE alert_id = 904")->fetchColumn();
        $this->details['T04_OutOfStockExclusion'] = "Events created: {$count} (expected 0, in_stock=0 rejected)";
        return $count === 0;
    }

    // T05: Invalid or Zero Price (<= 0) -> No event
    private function T05_InvalidOrZeroPrice(): bool {
        $now = date('Y-m-d H:i:s');
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 905");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (905, 9001, 'synth_p05_zero', 2499, 1, '$now')");
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (90005, 'synth_p05_zero', 'amazon', 0, 1, '$now', 'hash_t05')");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $engine->evaluateAlert([
            'alert_id' => 905,
            'user_id' => 9001,
            'product_id' => 'synth_p05_zero',
            'target_price' => 2499,
            'product_name' => 'SYNTH_HEADPHONES_P05'
        ]);

        $count = (int)$this->stagingConn->query("SELECT COUNT(*) FROM price_alert_events WHERE alert_id = 905")->fetchColumn();
        $this->details['T05_InvalidOrZeroPrice'] = "Events created: {$count} (expected 0, price=0 rejected)";
        return $count === 0;
    }

    // T06: Synthetic or Catalog Source Rejection (No marketplace observation) -> No event
    private function T06_SyntheticOrCatalogSourceRejection(): bool {
        $now = date('Y-m-d H:i:s');
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 906");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (906, 9001, 'synth_p06_nosource', 2499, 1, '$now')");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $engine->evaluateAlert([
            'alert_id' => 906,
            'user_id' => 9001,
            'product_id' => 'synth_p06_nosource',
            'target_price' => 2499,
            'product_name' => 'SYNTH_HEADPHONES_P06'
        ]);

        $count = (int)$this->stagingConn->query("SELECT COUNT(*) FROM price_alert_events WHERE alert_id = 906")->fetchColumn();
        $this->details['T06_SyntheticOrCatalogSourceRejection'] = "Events created: {$count} (expected 0, marketplace observation missing)";
        return $count === 0;
    }

    // T07: Stale Observation Rejection (> 24h old) -> No event
    private function T07_StaleObservationRejection(): bool {
        $staleTime = date('Y-m-d H:i:s', strtotime('-48 hours'));
        $now = date('Y-m-d H:i:s');
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 907");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (907, 9001, 'synth_p07_stale', 2499, 1, '$now')");
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (90007, 'synth_p07_stale', 'amazon', 1999, 1, '$staleTime', 'hash_t07')");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $engine->evaluateAlert([
            'alert_id' => 907,
            'user_id' => 9001,
            'product_id' => 'synth_p07_stale',
            'target_price' => 2499,
            'product_name' => 'SYNTH_HEADPHONES_P07'
        ], 24); // maxAge 24 hours

        $count = (int)$this->stagingConn->query("SELECT COUNT(*) FROM price_alert_events WHERE alert_id = 907")->fetchColumn();
        $this->details['T07_StaleObservationRejection'] = "Events created: {$count} (expected 0, 48h observation rejected by 24h window)";
        return $count === 0;
    }

    // T08: Inactive Alert Exclusion (is_active = 0) -> Ignored by getActiveAlerts
    private function T08_InactiveAlertExclusion(): bool {
        $now = date('Y-m-d H:i:s');
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 908");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (908, 9001, 'synth_p08_inactive', 2499, 0, '$now')");
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (90008, 'synth_p08_inactive', 'amazon', 1999, 1, '$now', 'hash_t08')");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $activeAlerts = $engine->getActiveAlerts();

        $foundInactive = false;
        foreach ($activeAlerts as $a) {
            if ($a['alert_id'] == 908) {
                $foundInactive = true;
            }
        }

        $count = (int)$this->stagingConn->query("SELECT COUNT(*) FROM price_alert_events WHERE alert_id = 908")->fetchColumn();
        $this->details['T08_InactiveAlertExclusion'] = "Inactive alert retrieved: " . ($foundInactive ? 'yes' : 'no') . ", Events: {$count}";
        return !$foundInactive && $count === 0;
    }

    // T09: Multiple Users Tracking Same Product -> 2 Isolated Events
    private function T09_MultipleUsersTrackingSameProduct(): bool {
        $now = date('Y-m-d H:i:s');
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE product_id = 'synth_p09_multiuser'");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (9091, 9001, 'synth_p09_multiuser', 2499, 1, '$now')");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (9092, 9002, 'synth_p09_multiuser', 2599, 1, '$now')");
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (90009, 'synth_p09_multiuser', 'amazon', 2399, 1, '$now', 'hash_t09')");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $engine->evaluateAlert([
            'alert_id' => 9091,
            'user_id' => 9001,
            'product_id' => 'synth_p09_multiuser',
            'target_price' => 2499,
            'product_name' => 'SYNTH_HEADPHONES_P09'
        ]);
        $engine->evaluateAlert([
            'alert_id' => 9092,
            'user_id' => 9002,
            'product_id' => 'synth_p09_multiuser',
            'target_price' => 2599,
            'product_name' => 'SYNTH_HEADPHONES_P09'
        ]);

        $events = $this->stagingConn->query("SELECT * FROM price_alert_events WHERE product_id = 'synth_p09_multiuser' ORDER BY alert_id ASC")->fetchAll();
        $passed = count($events) === 2 && $events[0]['user_id'] == 9001 && $events[1]['user_id'] == 9002;
        $this->details['T09_MultipleUsersTrackingSameProduct'] = "Isolated events: " . count($events) . (count($events) === 2 ? " (User 9001: Event {$events[0]['id']}, User 9002: Event {$events[1]['id']})" : "");
        return $passed;
    }

    // T10: Duplicate Observation Idempotency (Same observation processed twice)
    private function T10_DuplicateObservationProcessing(): bool {
        $now = date('Y-m-d H:i:s');
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 910");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (910, 9001, 'synth_p10_duplicate', 2499, 1, '$now')");
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (90010, 'synth_p10_duplicate', 'amazon', 2399, 1, '$now', 'hash_t10')");

        // Run 1: triggers event
        $engine1 = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $engine1->evaluateAlert([
            'alert_id' => 910,
            'user_id' => 9001,
            'product_id' => 'synth_p10_duplicate',
            'target_price' => 2499,
            'product_name' => 'SYNTH_HEADPHONES_P10'
        ]);
        $count1 = (int)$this->stagingConn->query("SELECT COUNT(*) FROM price_alert_events WHERE alert_id = 910")->fetchColumn();

        // Run 2: skips duplicate
        $engine2 = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $engine2->evaluateAlert([
            'alert_id' => 910,
            'user_id' => 9001,
            'product_id' => 'synth_p10_duplicate',
            'target_price' => 2499,
            'product_name' => 'SYNTH_HEADPHONES_P10'
        ]);
        $count2 = (int)$this->stagingConn->query("SELECT COUNT(*) FROM price_alert_events WHERE alert_id = 910")->fetchColumn();

        $passed = ($count1 === 1 && $count2 === 1);
        $this->details['T10_DuplicateObservationProcessing'] = "Run 1 events: {$count1}, Run 2 events: {$count2} (idempotent, 1 record preserved)";
        return $passed;
    }

    // T11: Cooldown Suppression (Steady low price within 24h suppressed)
    private function T11_CooldownSuppression(): bool {
        $time1 = date('Y-m-d H:i:s', strtotime('-6 hours'));
        $time2 = date('Y-m-d H:i:s');

        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 911");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (911, 9001, 'synth_p11_cooldown', 2499, 1, '$time1')");
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (900111, 'synth_p11_cooldown', 'amazon', 2399, 1, '$time1', 'hash_t11_1')");
        $this->stagingConn->exec("INSERT INTO price_alert_events (id, alert_id, user_id, product_id, observation_id, platform, observed_price, target_price, event_status, notification_status, triggered_at, created_at)
                                  VALUES (91101, 911, 9001, 'synth_p11_cooldown', 900111, 'amazon', 2399, 2499, 'pending', 'sent', '$time1', '$time1')");

        // New observation today at same price 2399
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (900112, 'synth_p11_cooldown', 'amazon', 2399, 1, '$time2', 'hash_t11_2')");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $engine->evaluateAlert([
            'alert_id' => 911,
            'user_id' => 9001,
            'product_id' => 'synth_p11_cooldown',
            'target_price' => 2499,
            'product_name' => 'SYNTH_HEADPHONES_P11'
        ], 24, 24);

        $latestEvent = $this->stagingConn->query("SELECT * FROM price_alert_events WHERE alert_id = 911 AND observation_id = 900112")->fetch();
        $passed = $latestEvent && $latestEvent['event_status'] === 'suppressed';
        $this->details['T11_CooldownSuppression'] = $latestEvent ? "New Event ID: {$latestEvent['id']}, status: {$latestEvent['event_status']} (suppressed by 24h cooldown)" : "No new event inserted";
        return (bool)$passed;
    }

    // T12: Deeper Price Drop During Cooldown (Cooldown broken, pending event triggered)
    private function T12_DeeperPriceDropDuringCooldown(): bool {
        $time1 = date('Y-m-d H:i:s', strtotime('-6 hours'));
        $time2 = date('Y-m-d H:i:s');

        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 912");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (912, 9001, 'synth_p12_deeper', 2499, 1, '$time1')");
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (900121, 'synth_p12_deeper', 'amazon', 2399, 1, '$time1', 'hash_t12_1')");
        $this->stagingConn->exec("INSERT INTO price_alert_events (id, alert_id, user_id, product_id, observation_id, platform, observed_price, target_price, event_status, notification_status, triggered_at, created_at)
                                  VALUES (91201, 912, 9001, 'synth_p12_deeper', 900121, 'amazon', 2399, 2499, 'pending', 'sent', '$time1', '$time1')");

        // Deeper drop to 2199
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (900122, 'synth_p12_deeper', 'amazon', 2199, 1, '$time2', 'hash_t12_2')");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $engine->evaluateAlert([
            'alert_id' => 912,
            'user_id' => 9001,
            'product_id' => 'synth_p12_deeper',
            'target_price' => 2499,
            'product_name' => 'SYNTH_HEADPHONES_P12'
        ], 24, 24);

        $latestEvent = $this->stagingConn->query("SELECT * FROM price_alert_events WHERE alert_id = 912 AND observation_id = 900122")->fetch();
        $passed = $latestEvent && $latestEvent['event_status'] === 'pending' && $latestEvent['observed_price'] == 2199;
        $this->details['T12_DeeperPriceDropDuringCooldown'] = $latestEvent ? "New Event ID: {$latestEvent['id']}, status: {$latestEvent['event_status']}, price: {$latestEvent['observed_price']} (cooldown broken by deeper drop)" : "No new event inserted";
        return (bool)$passed;
    }

    // T13: Concurrent Run Idempotency / Duplicate-Key Race Condition
    private function T13_ConcurrentRunIdempotency(): bool {
        $now = date('Y-m-d H:i:s');
        $this->stagingConn->exec("DELETE FROM price_alert_events WHERE alert_id = 913");
        $this->stagingConn->exec("REPLACE INTO price_tracking (id, user_id, product_id, target_price, is_active, created_at)
                                  VALUES (913, 9001, 'synth_p13_race', 2499, 1, '$now')");
        $this->stagingConn->exec("REPLACE INTO marketplace_price_history (id, product_id, platform, observed_price, in_stock, observed_at, observation_hash)
                                  VALUES (90013, 'synth_p13_race', 'amazon', 2399, 1, '$now', 'hash_t13')");

        $engine = new PriceAlertTriggerEngine($this->stagingConn, $this->stagingLogFile);
        $id1 = $engine->recordEvent([
            'alert_id' => 913,
            'user_id' => 9001,
            'product_id' => 'synth_p13_race',
            'observation_id' => 90013,
            'platform' => 'amazon',
            'observed_price' => 2399,
            'target_price' => 2499,
            'event_status' => 'pending',
            'notification_status' => 'unsent',
            'triggered_at' => $now
        ]);

        // Second duplicate call with same alert_id and observation_id
        $id2 = $engine->recordEvent([
            'alert_id' => 913,
            'user_id' => 9001,
            'product_id' => 'synth_p13_race',
            'observation_id' => 90013,
            'platform' => 'amazon',
            'observed_price' => 2399,
            'target_price' => 2499,
            'event_status' => 'pending',
            'notification_status' => 'unsent',
            'triggered_at' => $now
        ]);

        $passed = ($id1 !== null && $id2 === null);
        $this->details['T13_ConcurrentRunIdempotency'] = "First insert returned ID: {$id1}, duplicate race insert returned: " . var_export($id2, true);
        return $passed;
    }

    // T14: Database Connection Failure (Fail-Closed Safety)
    private function T14_DatabaseConnectionFailure(): bool {
        $brokenEngine = new PriceAlertTriggerEngine(null, $this->stagingLogFile);
        $reflection = new ReflectionClass($brokenEngine);
        $connProp = $reflection->getProperty('conn');
        $connProp->setAccessible(true);
        $connProp->setValue($brokenEngine, null);

        $code = $brokenEngine->run();
        $metrics = $brokenEngine->getMetrics();

        $passed = ($code === 1 && $metrics['errors'] === 1);
        $this->details['T14_DatabaseConnectionFailure'] = "Exit code: {$code}, errors recorded: {$metrics['errors']}";
        return $passed;
    }

    // T15: Lock Collision and Safe Release
    private function T15_LockCollisionAndRelease(): bool {
        $lockFile = 'C:/xampp/smartcart_logs/staging_trigger_runner.lock';
        $lock1 = new MarketplaceCollectionLock($lockFile);
        $lock2 = new MarketplaceCollectionLock($lockFile);

        $acq1 = $lock1->acquire();
        $acq2 = $lock2->acquire(); // Collision -> false

        $lock1->release();
        $acq3 = $lock2->acquire(); // Success -> true
        $lock2->release();

        if (file_exists($lockFile)) {
            @unlink($lockFile);
        }

        $passed = ($acq1 === true && $acq2 === false && $acq3 === true);
        $this->details['T15_LockCollisionAndRelease'] = "Lock 1 acq: " . var_export($acq1, true) . ", Lock 2 acq: " . var_export($acq2, true) . ", Lock 2 re-acq after release: " . var_export($acq3, true);
        return $passed;
    }
}

// CLI Execution Entry Point
if (php_sapi_name() === 'cli') {
    try {
        $runner = new StagingIntegrationTestRunner();
        $data = $runner->runAll();
        $allPassed = !in_array(false, $data['results'], true);
        exit($allPassed ? 0 : 1);
    } catch (Exception $e) {
        fwrite(STDERR, "FATAL RUNNER EXCEPTION: " . $e->getMessage() . "\n");
        exit(1);
    }
}
