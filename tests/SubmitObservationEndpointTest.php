<?php
/**
 * Isolated Automated Unit Tests: UserPriceSubmissionEndpoint
 * SMART CART AI - Stage 1.2
 *
 * Environment: Isolated In-Memory SQLite Fixture (Zero Production Database Writes)
 */

define('TEST_RUNNER_ACTIVE', true);

require_once __DIR__ . '/../price_tracking/submit_observation.php';
require_once __DIR__ . '/../integrations/services/PriceAlertTriggerEngine.php';

echo "====================================================================\n";
echo "STARTING ISOLATED UNIT TESTS: SubmitObservationEndpointTest\n";
echo "Environment: In-Memory SQLite Fixture (Zero Production Database Writes)\n";
echo "====================================================================\n\n";

class SubmitObservationEndpointTest {
    private PDO $db;
    private UserPriceSubmissionService $service;
    private int $passCount = 0;
    private int $failCount = 0;

    public function __construct() {
        $this->setUpDatabase();
        $this->service = new UserPriceSubmissionService($this->db);
    }

    private function setUpDatabase(): void {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        // SQLite functions
        $this->db->sqliteCreateFunction('NOW', function() {
            return date('Y-m-d H:i:s');
        });

        // 1. products
        $this->db->exec("
            CREATE TABLE products (
                id VARCHAR(50) PRIMARY KEY,
                name VARCHAR(150) NOT NULL,
                numeric_price INT NOT NULL,
                price_text VARCHAR(50) NOT NULL
            );
            INSERT INTO products (id, name, numeric_price, price_text) VALUES 
            ('jbl_510bt', 'JBL Tune 510BT', 2799, '₹2,799'),
            ('mob_s23', 'Samsung Galaxy S23', 49999, '₹49,999');
        ");

        // 2. users
        $this->db->exec("
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name VARCHAR(100) NOT NULL,
                email VARCHAR(100) NOT NULL UNIQUE
            );
            INSERT INTO users (id, name, email) VALUES 
            (1, 'User One', 'user1@example.com'),
            (2, 'User Two', 'user2@example.com'),
            (3, 'User Three', 'user3@example.com');
        ");

        // 3. marketplace_price_history (Schema post-migration 004)
        $this->db->exec("
            CREATE TABLE marketplace_price_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                product_id VARCHAR(50) NOT NULL,
                platform VARCHAR(20) NOT NULL,
                observation_source VARCHAR(30) NOT NULL DEFAULT 'legacy_import',
                verification_status VARCHAR(30) NOT NULL DEFAULT 'unverified',
                submitted_by_user_id INTEGER NULL,
                corroboration_count INTEGER NOT NULL DEFAULT 1,
                platform_item_id VARCHAR(100) NULL,
                observed_price INTEGER NOT NULL,
                original_price INTEGER NULL,
                discount_percent VARCHAR(20) NULL,
                in_stock INTEGER NOT NULL DEFAULT 1,
                stock_status VARCHAR(50) DEFAULT 'In Stock',
                seller_name VARCHAR(150) NULL,
                product_url TEXT NULL,
                observed_at DATETIME NOT NULL,
                observation_hash VARCHAR(64) UNIQUE,
                created_at DATETIME NOT NULL
            );
        ");

        // 4. user_price_submissions (Schema post-migration 004)
        $this->db->exec("
            CREATE TABLE user_price_submissions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                product_id VARCHAR(50) NOT NULL,
                platform VARCHAR(20) NOT NULL,
                observed_price INTEGER NOT NULL,
                observation_id INTEGER NULL,
                canonical_url TEXT NOT NULL,
                submission_status VARCHAR(30) NOT NULL DEFAULT 'accepted',
                submitted_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL,
                UNIQUE (user_id, product_id, platform, observed_price, submitted_at)
            );
        ");

        // 5. price_tracking & price_alert_events (for alert engine isolation test)
        $this->db->exec("
            CREATE TABLE price_tracking (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                product_id VARCHAR(50) NOT NULL,
                target_price INTEGER NOT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NULL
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
    }

    private function resetTables(): void {
        $this->db->exec("DELETE FROM user_price_submissions;");
        $this->db->exec("DELETE FROM marketplace_price_history;");
        $this->db->exec("DELETE FROM price_tracking;");
        $this->db->exec("DELETE FROM price_alert_events;");
    }

    private function recordResult(string $testName, bool $passed, string $detail = ''): void {
        if ($passed) {
            $this->passCount++;
            echo "[PASS] {$testName}\n";
        } else {
            $this->failCount++;
            echo "[FAIL] {$testName}: {$detail}\n";
        }
    }

    public function runAll(): void {
        $this->testValidAmazonStandardUrl();
        $this->testValidAmazonSlugWithTrackingQueryParams();
        $this->testValidAmazonShortDPath();
        $this->testValidAmazonGpProductPath();
        $this->testValidFlipkartProductUrl();
        $this->testShortenedUrlRejected();
        $this->testForeignDomainRejected();
        $this->testNonProductSearchUrlRejected();
        $this->testMalformedUrlRejected();
        $this->testMissingProductId();
        $this->testProductNotFoundInCatalog();
        $this->testInvalidPriceBounds();
        $this->testUnsupportedCurrency();
        $this->testAnomalyQuarantined();
        $this->testOneHourReplayProtection();
        $this->testRateLimitFivePerHour();
        $this->testMultiUserCorroborationPromotion();
        $this->testAlertEngineIsolation();
        $this->testAnomalySubmissionsCountTowardsHourlyLimit();
        $this->testReplayDoesNotConsumeQuota();
        $this->testConcurrentDuplicateKeyRaceHandling();
        $this->testSameUserDuplicateRaceDoesNotInflateCorroboration();
        $this->testStrictBooleanParsingSupportedValues();
        $this->testStrictBooleanParsingRejectsAmbiguousValues();
        $this->testPreMigration005SchemaCompatibilityCheck();
        $this->testOfferContextPersistenceAndValidationWithMigration005();
        $this->testClientSuppliedProtectedFieldsIgnored();

        echo "\n====================================================================\n";
        $total = $this->passCount + $this->failCount;
        $pct = $total > 0 ? round(($this->passCount / $total) * 100, 1) : 0;
        echo "TEST SUMMARY: {$this->passCount} / {$total} PASSED ({$pct}%)\n";
        echo "====================================================================\n";

        if ($this->failCount > 0) {
            exit(1);
        }
    }

    // 1. Valid Amazon standard URL
    public function testValidAmazonStandardUrl(): void {
        $this->resetTables();
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        $pass = ($res['status'] === 'success')
            && ($res['http_code'] === 201)
            && ($res['platform'] === 'amazon')
            && ($res['canonical_url'] === 'https://www.amazon.in/dp/B08QTYYNDN')
            && ($res['verification_status'] === 'unverified')
            && ($res['corroboration_count'] === 1)
            && ($res['is_corroborated'] === false);

        $this->recordResult('testValidAmazonStandardUrl', $pass);
    }

    // 2. Valid Amazon slug with tracking params
    public function testValidAmazonSlugWithTrackingQueryParams(): void {
        $this->resetTables();
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/JBL-Tune-510BT-Ear-Headphones/dp/B08QTYYNDN?tag=affiliate-21&ref=sr_1_1',
            'observed_price' => 2499
        ]);

        $pass = ($res['status'] === 'success')
            && ($res['canonical_url'] === 'https://www.amazon.in/dp/B08QTYYNDN');

        $this->recordResult('testValidAmazonSlugWithTrackingQueryParams', $pass);
    }

    // 3. Valid Amazon /d/ path
    public function testValidAmazonShortDPath(): void {
        $this->resetTables();
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://amazon.in/d/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        $pass = ($res['status'] === 'success')
            && ($res['canonical_url'] === 'https://www.amazon.in/dp/B08QTYYNDN');

        $this->recordResult('testValidAmazonShortDPath', $pass);
    }

    // 4. Valid Amazon /gp/product/ path
    public function testValidAmazonGpProductPath(): void {
        $this->resetTables();
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/gp/product/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        $pass = ($res['status'] === 'success')
            && ($res['canonical_url'] === 'https://www.amazon.in/dp/B08QTYYNDN');

        $this->recordResult('testValidAmazonGpProductPath', $pass);
    }

    // 5. Valid Flipkart product URL
    public function testValidFlipkartProductUrl(): void {
        $this->resetTables();
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.flipkart.com/jbl-tune-510bt-bluetooth-headset/p/itmd1234567890ab?pid=HEADSET123&lid=LST123',
            'observed_price' => 2299
        ]);

        $pass = ($res['status'] === 'success')
            && ($res['platform'] === 'flipkart')
            && ($res['canonical_url'] === 'https://www.flipkart.com/p/itmd1234567890ab')
            && ($res['verification_status'] === 'unverified');

        $this->recordResult('testValidFlipkartProductUrl', $pass);
    }

    // 6. Shortened URL rejected
    public function testShortenedUrlRejected(): void {
        $this->resetTables();
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://amzn.to/3abcXYZ',
            'observed_price' => 2499
        ]);

        $pass = ($res['status'] === 'error')
            && ($res['http_code'] === 422)
            && ($res['error_code'] === 'SHORTENED_URL_FORBIDDEN');

        $this->recordResult('testShortenedUrlRejected', $pass);
    }

    // 7. Foreign domain rejected
    public function testForeignDomainRejected(): void {
        $this->resetTables();
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.com/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        $pass = ($res['status'] === 'error')
            && ($res['http_code'] === 422)
            && ($res['error_code'] === 'UNSUPPORTED_RETAILER_DOMAIN');

        $this->recordResult('testForeignDomainRejected', $pass);
    }

    // 8. Search URL rejected
    public function testNonProductSearchUrlRejected(): void {
        $this->resetTables();
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/s?k=jbl+510bt',
            'observed_price' => 2499
        ]);

        $pass = ($res['status'] === 'error')
            && ($res['http_code'] === 422)
            && ($res['error_code'] === 'INVALID_AMAZON_PRODUCT_URL');

        $this->recordResult('testNonProductSearchUrlRejected', $pass);
    }

    // 9. Malformed URL rejected
    public function testMalformedUrlRejected(): void {
        $this->resetTables();
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'not-a-valid-url',
            'observed_price' => 2499
        ]);

        $pass = ($res['status'] === 'error')
            && ($res['http_code'] === 422)
            && ($res['error_code'] === 'MALFORMED_URL');

        $this->recordResult('testMalformedUrlRejected', $pass);
    }

    // 10. Missing product ID
    public function testMissingProductId(): void {
        $this->resetTables();
        $res = $this->service->processSubmission(1, [
            'product_id' => '',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        $pass = ($res['status'] === 'error')
            && ($res['http_code'] === 400)
            && ($res['error_code'] === 'MISSING_PRODUCT_ID');

        $this->recordResult('testMissingProductId', $pass);
    }

    // 11. Product not found in catalog
    public function testProductNotFoundInCatalog(): void {
        $this->resetTables();
        $res = $this->service->processSubmission(1, [
            'product_id' => 'ghost_headphone_99',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        $pass = ($res['status'] === 'error')
            && ($res['http_code'] === 404)
            && ($res['error_code'] === 'PRODUCT_NOT_FOUND');

        $this->recordResult('testProductNotFoundInCatalog', $pass);
    }

    // 12. Invalid price bounds
    public function testInvalidPriceBounds(): void {
        $this->resetTables();
        $resZero = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 0
        ]);

        $resHigh = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 99999999
        ]);

        $pass = ($resZero['status'] === 'error' && $resZero['http_code'] === 422 && $resZero['error_code'] === 'INVALID_PRICE_BOUNDS')
            && ($resHigh['status'] === 'error' && $resHigh['http_code'] === 422 && $resHigh['error_code'] === 'INVALID_PRICE_BOUNDS');

        $this->recordResult('testInvalidPriceBounds', $pass);
    }

    // 13. Unsupported currency
    public function testUnsupportedCurrency(): void {
        $this->resetTables();
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499,
            'currency' => 'USD'
        ]);

        $pass = ($res['status'] === 'error')
            && ($res['http_code'] === 422)
            && ($res['error_code'] === 'UNSUPPORTED_CURRENCY');

        $this->recordResult('testUnsupportedCurrency', $pass);
    }

    // 14. Anomaly quarantined (variance > 35%)
    public function testAnomalyQuarantined(): void {
        $this->resetTables();
        // Catalog price for jbl_510bt is 2799. 999 is a 64% drop (> 35%).
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 999
        ]);

        $pass = ($res['status'] === 'success')
            && ($res['http_code'] === 201)
            && ($res['submission_status'] === 'quarantined_anomaly')
            && ($res['observation_id'] === null);

        // Verify zero insertion in marketplace_price_history
        $count = (int)$this->db->query("SELECT count(*) FROM marketplace_price_history")->fetchColumn();
        $pass = $pass && ($count === 0);

        // Verify audit log exists in user_price_submissions
        $subCount = (int)$this->db->query("SELECT count(*) FROM user_price_submissions WHERE submission_status = 'quarantined_anomaly'")->fetchColumn();
        $pass = $pass && ($subCount === 1);

        $this->recordResult('testAnomalyQuarantined', $pass);
    }

    // 15. 1-hour replay protection
    public function testOneHourReplayProtection(): void {
        $this->resetTables();
        // First submission
        $res1 = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        // Immediate replay by same user
        $res2 = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        $pass = ($res1['http_code'] === 201)
            && ($res2['http_code'] === 200)
            && (isset($res2['replayed']) && $res2['replayed'] === true);

        // Verify only 1 row in user_price_submissions
        $subCount = (int)$this->db->query("SELECT count(*) FROM user_price_submissions")->fetchColumn();
        $pass = $pass && ($subCount === 1);

        $this->recordResult('testOneHourReplayProtection', $pass);
    }

    // 16. Rate limit (max 5 per hour)
    public function testRateLimitFivePerHour(): void {
        $this->resetTables();
        // Insert 5 different prices for user 1 to avoid 1-hour replay guard
        $prices = [2400, 2410, 2420, 2430, 2440];
        foreach ($prices as $p) {
            $r = $this->service->processSubmission(1, [
                'product_id' => 'jbl_510bt',
                'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
                'observed_price' => $p
            ]);
            if ($r['http_code'] !== 201) {
                $this->recordResult('testRateLimitFivePerHour', false, "Sub-step failed for price {$p}");
                return;
            }
        }

        // 6th submission should be rate-limited
        $res6 = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2450
        ]);

        $pass = ($res6['status'] === 'error')
            && ($res6['http_code'] === 429)
            && ($res6['error_code'] === 'RATE_LIMIT_EXCEEDED');

        $this->recordResult('testRateLimitFivePerHour', $pass);
    }

    // 17. Multi-user corroboration promotion
    public function testMultiUserCorroborationPromotion(): void {
        $this->resetTables();
        // User 1 submits price 2499
        $res1 = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        $obs1 = $this->db->query("SELECT * FROM marketplace_price_history WHERE id = " . $res1['observation_id'])->fetch();
        $step1Pass = ($obs1['verification_status'] === 'unverified')
            && ((int)$obs1['corroboration_count'] === 1);

        // User 2 independently submits identical price 2499 for same product and platform
        $res2 = $this->service->processSubmission(2, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        $obs2 = $this->db->query("SELECT * FROM marketplace_price_history WHERE id = " . $res1['observation_id'])->fetch();
        $step2Pass = ($res2['verification_status'] === 'corroborated')
            && ($res2['is_corroborated'] === true)
            && ($obs2['verification_status'] === 'corroborated')
            && ((int)$obs2['corroboration_count'] === 2);

        // User 2 submits again 2 hours later (simulated): distinct user count should remain 2
        // Update submitted_at of existing submission to 2 hours ago
        $this->db->exec("UPDATE user_price_submissions SET submitted_at = datetime('now', '-2 hours') WHERE user_id = 2;");
        $res3 = $this->service->processSubmission(2, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        $obs3 = $this->db->query("SELECT * FROM marketplace_price_history WHERE id = " . $res1['observation_id'])->fetch();
        $step3Pass = ((int)$obs3['corroboration_count'] === 2)
            && ($obs3['verification_status'] === 'corroborated');

        $this->recordResult('testMultiUserCorroborationPromotion', $step1Pass && $step2Pass && $step3Pass);
    }

    // 18. Alert engine isolation: community observations never trigger price alerts
    public function testAlertEngineIsolation(): void {
        $this->resetTables();

        // User 3 sets a price alert for jbl_510bt at target price ₹2500
        $this->db->exec("
            INSERT INTO price_tracking (user_id, product_id, target_price, is_active, created_at)
            VALUES (3, 'jbl_510bt', 2500, 1, datetime('now'))
        ");

        $engine = new PriceAlertTriggerEngine($this->db);

        // A. User 1 submits community observation at ₹2400 (unverified)
        $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2400
        ]);

        $engineA = new PriceAlertTriggerEngine($this->db);
        $triggeredA = $engineA->run();
        $metricsA = $engineA->getMetrics();
        $stepAPass = ($triggeredA === 0) && ($metricsA['events_triggered'] === 0) && ($metricsA['no_observation'] === 1);

        // B. User 2 submits same price ₹2400 -> promoted to 'corroborated'
        $this->service->processSubmission(2, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2400
        ]);

        $engineB = new PriceAlertTriggerEngine($this->db);
        $triggeredB = $engineB->run();
        $metricsB = $engineB->getMetrics();
        $stepBPass = ($triggeredB === 0) && ($metricsB['events_triggered'] === 0) && ($metricsB['no_observation'] === 1);

        // C. Verified retailer API observation inserted at ₹2400
        $this->db->exec("
            INSERT INTO marketplace_price_history (
                product_id, platform, observation_source, verification_status,
                submitted_by_user_id, corroboration_count, platform_item_id,
                observed_price, in_stock, stock_status, seller_name, product_url,
                observed_at, observation_hash, created_at
            ) VALUES (
                'jbl_510bt', 'flipkart', 'retailer_api', 'verified',
                NULL, 1, 'FLIPKART_JBL',
                2400, 1, 'In Stock', 'RetailNet', 'https://www.flipkart.com/p/FLIPKART_JBL',
                datetime('now'), 'test_verified_hash_123', datetime('now')
            )
        ");

        $engineC = new PriceAlertTriggerEngine($this->db);
        $triggeredC = $engineC->run();
        $metricsC = $engineC->getMetrics();
        $stepCPass = ($triggeredC === 0) && ($metricsC['events_triggered'] === 1);

        $this->recordResult('testAlertEngineIsolation', $stepAPass && $stepBPass && $stepCPass);
    }

    // 19. Anomaly submissions count towards the 5-per-hour limit (M2)
    public function testAnomalySubmissionsCountTowardsHourlyLimit(): void {
        $this->resetTables();
        // User 1 submits 5 distinct anomaly prices (variance > 35%)
        $anomalyPrices = [990, 991, 992, 993, 994]; // Catalog is 2799, ~64% drop
        foreach ($anomalyPrices as $p) {
            $r = $this->service->processSubmission(1, [
                'product_id' => 'jbl_510bt',
                'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
                'observed_price' => $p
            ]);
            if ($r['http_code'] !== 201 || $r['submission_status'] !== 'quarantined_anomaly') {
                $this->recordResult('testAnomalySubmissionsCountTowardsHourlyLimit', false, "Anomaly insert failed for {$p}");
                return;
            }
        }

        // 6th submission (even for normal valid price) must be rejected with 429 RATE_LIMIT_EXCEEDED
        $res6 = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2450
        ]);

        $pass = ($res6['status'] === 'error')
            && ($res6['http_code'] === 429)
            && ($res6['error_code'] === 'RATE_LIMIT_EXCEEDED');

        $this->recordResult('testAnomalySubmissionsCountTowardsHourlyLimit', $pass);
    }

    // 20. Replay requests do not consume quota (M2)
    public function testReplayDoesNotConsumeQuota(): void {
        $this->resetTables();
        // 1st valid submission
        $res1 = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);
        if ($res1['http_code'] !== 201) {
            $this->recordResult('testReplayDoesNotConsumeQuota', false, "1st submission failed");
            return;
        }

        // Replay identical submission 10 times in a row
        for ($i = 0; $i < 10; $i++) {
            $replayRes = $this->service->processSubmission(1, [
                'product_id' => 'jbl_510bt',
                'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
                'observed_price' => 2499
            ]);
            if ($replayRes['http_code'] !== 200 || empty($replayRes['replayed'])) {
                $this->recordResult('testReplayDoesNotConsumeQuota', false, "Replay iteration {$i} failed");
                return;
            }
        }

        // Submit 4 more distinct valid prices (total valid submissions = 5)
        $morePrices = [2410, 2420, 2430, 2440];
        foreach ($morePrices as $p) {
            $r = $this->service->processSubmission(1, [
                'product_id' => 'jbl_510bt',
                'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
                'observed_price' => $p
            ]);
            if ($r['http_code'] !== 201) {
                $this->recordResult('testReplayDoesNotConsumeQuota', false, "Followup price {$p} failed");
                return;
            }
        }

        // 6th distinct submission should trigger 429
        $res6 = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2450
        ]);

        $pass = ($res6['status'] === 'error')
            && ($res6['http_code'] === 429)
            && ($res6['error_code'] === 'RATE_LIMIT_EXCEEDED');

        $this->recordResult('testReplayDoesNotConsumeQuota', $pass);
    }

    // 21. Deterministic duplicate-key race condition handling (M1)
    public function testConcurrentDuplicateKeyRaceHandling(): void {
        $this->resetTables();

        // Simulate a race condition:
        // User 2's submission runs. When it reaches beforeInsertHook (right before insObsStmt),
        // another concurrent transaction inserts User 1's observation with the exact same hash.
        // User 2's INSERT throws duplicate key (code 19 / 23000).
        // Hardened catch block intercepts the duplicate hash, retrieves User 1's observation,
        // links User 2, and promotes verification_status to 'corroborated'!
        $db = $this->db;
        $this->service->setBeforeInsertHook(function(string $hash) use ($db) {
            $db->exec("
                INSERT INTO marketplace_price_history (
                    product_id, platform, observation_source, verification_status,
                    submitted_by_user_id, corroboration_count, platform_item_id,
                    observed_price, in_stock, stock_status, seller_name, product_url,
                    observed_at, observation_hash, created_at
                ) VALUES (
                    'jbl_510bt', 'amazon', 'user_submission', 'unverified',
                    1, 1, 'USER1_ASIN',
                    2499, 1, 'In Stock', 'Retailer1', 'https://www.amazon.in/dp/B08QTYYNDN',
                    datetime('now'), '{$hash}', datetime('now')
                )
            ");
            $obsId = (int)$db->lastInsertId();
            $db->exec("
                INSERT INTO user_price_submissions (
                    user_id, product_id, platform, observed_price,
                    observation_id, canonical_url, submission_status, submitted_at, created_at
                ) VALUES (
                    1, 'jbl_510bt', 'amazon', 2499,
                    {$obsId}, 'https://www.amazon.in/dp/B08QTYYNDN', 'accepted', datetime('now'), datetime('now')
                )
            ");
        });

        $res = $this->service->processSubmission(2, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        // Clear hook
        $this->service->setBeforeInsertHook(null);

        // Verify: User 2 did NOT get 500 error; got 201 Created with status 'corroborated'!
        $pass = ($res['status'] === 'success')
            && ($res['http_code'] === 201)
            && ($res['observation_id'] !== null)
            && ($res['verification_status'] === 'corroborated')
            && ($res['corroboration_count'] === 2)
            && ($res['is_corroborated'] === true);

        // Verify in DB
        $obs = $this->db->query("SELECT * FROM marketplace_price_history WHERE id = " . $res['observation_id'])->fetch();
        $pass = $pass && ($obs['verification_status'] === 'corroborated')
            && ((int)$obs['corroboration_count'] === 2);

        $this->recordResult('testConcurrentDuplicateKeyRaceHandling', $pass);
    }

    // 22. Same-user duplicate race does not inflate corroboration (M1)
    public function testSameUserDuplicateRaceDoesNotInflateCorroboration(): void {
        $this->resetTables();

        $db = $this->db;
        $this->service->setBeforeInsertHook(function(string $hash) use ($db) {
            $db->exec("
                INSERT INTO marketplace_price_history (
                    product_id, platform, observation_source, verification_status,
                    submitted_by_user_id, corroboration_count, platform_item_id,
                    observed_price, in_stock, stock_status, seller_name, product_url,
                    observed_at, observation_hash, created_at
                ) VALUES (
                    'jbl_510bt', 'amazon', 'user_submission', 'unverified',
                    1, 1, 'USER1_ASIN',
                    2499, 1, 'In Stock', 'Retailer1', 'https://www.amazon.in/dp/B08QTYYNDN',
                    datetime('now'), '{$hash}', datetime('now')
                )
            ");
            $obsId = (int)$db->lastInsertId();
            $db->exec("
                INSERT INTO user_price_submissions (
                    user_id, product_id, platform, observed_price,
                    observation_id, canonical_url, submission_status, submitted_at, created_at
                ) VALUES (
                    1, 'jbl_510bt', 'amazon', 2499,
                    {$obsId}, 'https://www.amazon.in/dp/B08QTYYNDN', 'accepted', datetime('now'), datetime('now')
                )
            ");
        });

        // User 1 submits again (simulate race between two requests from User 1)
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        $this->service->setBeforeInsertHook(null);

        // Distinct users is still 1 (User 1 only), so corroboration_count MUST remain 1 and status 'unverified'
        $pass = ($res['status'] === 'success')
            && ($res['http_code'] === 201)
            && ($res['verification_status'] === 'unverified')
            && ($res['corroboration_count'] === 1)
            && ($res['is_corroborated'] === false);

        $obs = $this->db->query("SELECT * FROM marketplace_price_history WHERE id = " . $res['observation_id'])->fetch();
        $pass = $pass && ($obs['verification_status'] === 'unverified')
            && ((int)$obs['corroboration_count'] === 1);

        $this->recordResult('testSameUserDuplicateRaceDoesNotInflateCorroboration', $pass);
    }

    // 23. Strict boolean parsing accepts supported true/false/1/0 representations
    public function testStrictBooleanParsingSupportedValues(): void {
        $this->resetTables();

        $cases = [
            [true, 1],
            [false, 0],
            [1, 1],
            [0, 0],
            ['true', 1],
            ['FALSE', 0],
            [' 1 ', 1],
            [' 0 ', 0],
        ];

        $allPassed = true;
        foreach ($cases as $idx => [$inputVal, $expectedInt]) {
            $parsed = $this->service->parseStrictBoolean($inputVal, 'in_stock');
            if (!$parsed['valid'] || $parsed['value'] !== $expectedInt) {
                $allPassed = false;
            }
        }

        // Verify string "false" on actual submission writes in_stock = 0 (NOT 1!)
        $res = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499,
            'in_stock' => 'false'
        ]);

        $obs = $this->db->query("SELECT in_stock, stock_status FROM marketplace_price_history WHERE id = " . $res['observation_id'])->fetch();
        $pass = $allPassed
            && ($res['status'] === 'success')
            && ((int)$obs['in_stock'] === 0)
            && ($obs['stock_status'] === 'Out of Stock');

        $this->recordResult('testStrictBooleanParsingSupportedValues', $pass);
    }

    // 24. Strict boolean parsing rejects ambiguous values like "yes", "no", "random", ""
    public function testStrictBooleanParsingRejectsAmbiguousValues(): void {
        $this->resetTables();

        $badValues = ['yes', 'no', 'random', '', 2, -1, 1.5, ['true']];
        $allRejected = true;
        $detail = '';

        foreach ($badValues as $bad) {
            $res = $this->service->processSubmission(1, [
                'product_id' => 'jbl_510bt',
                'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
                'observed_price' => 2499,
                'in_stock' => $bad
            ]);
            if ($res['status'] !== 'error' || $res['http_code'] !== 422 || $res['error_code'] !== 'INVALID_BOOLEAN_VALUE') {
                $allRejected = false;
                $detail = 'Failed on value: ' . json_encode($bad);
                break;
            }
        }

        // Also test invalid is_prime_offer
        $primeBad = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499,
            'is_prime_offer' => 'yes'
        ]);
        $pass = $allRejected
            && ($primeBad['status'] === 'error')
            && ($primeBad['http_code'] === 422)
            && ($primeBad['error_code'] === 'INVALID_BOOLEAN_VALUE');

        $this->recordResult('testStrictBooleanParsingRejectsAmbiguousValues', $pass, $detail);
    }

    // 25. Pre-Migration 005 schema compatibility check
    public function testPreMigration005SchemaCompatibilityCheck(): void {
        $this->resetTables();

        // Standard submission without offer context succeeds and explicitly sets offer_context_persisted = false
        $stdRes = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);
        $passStd = ($stdRes['status'] === 'success')
            && ($stdRes['http_code'] === 201)
            && ($stdRes['offer_context_persisted'] === false);

        // Request explicitly supplying is_prime_offer = true or coupon_discount_text on pre-005 schema must fail safely with 503
        $ctxRes = $this->service->processSubmission(2, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2399,
            'is_prime_offer' => true,
            'coupon_discount_text' => '₹200 instant coupon'
        ]);
        $passCtx = ($ctxRes['status'] === 'error')
            && ($ctxRes['http_code'] === 503)
            && ($ctxRes['error_code'] === 'OFFER_CONTEXT_SCHEMA_UNAVAILABLE');

        $this->recordResult('testPreMigration005SchemaCompatibilityCheck', $passStd && $passCtx);
    }

    // 26. Post-Migration 005 offer context persistence and sanitization
    public function testOfferContextPersistenceAndValidationWithMigration005(): void {
        $this->resetTables();

        // Add Migration 005 columns on the isolated SQLite fixture only
        $this->db->exec("ALTER TABLE user_price_submissions ADD COLUMN is_prime_offer INTEGER NOT NULL DEFAULT 0;");
        $this->db->exec("ALTER TABLE user_price_submissions ADD COLUMN coupon_discount_text VARCHAR(255) NULL;");

        // Test HTML/XSS rejection
        $xssRes = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499,
            'coupon_discount_text' => '<script>alert(1)</script>'
        ]);
        $passXss = ($xssRes['status'] === 'error') && ($xssRes['http_code'] === 422) && ($xssRes['error_code'] === 'INVALID_COUPON_TEXT');

        // Test > 255 chars rejection
        $longRes = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499,
            'coupon_discount_text' => str_repeat('A', 256)
        ]);
        $passLen = ($longRes['status'] === 'error') && ($longRes['http_code'] === 422) && ($longRes['error_code'] === 'COUPON_TEXT_TOO_LONG');

        // Test valid offer context persistence (both Prime + Coupon)
        $validRes = $this->service->processSubmission(1, [
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499,
            'is_prime_offer' => true,
            'coupon_discount_text' => '  ₹300 Bank Instant Discount  '
        ]);
        $subRow = $this->db->query("SELECT is_prime_offer, coupon_discount_text FROM user_price_submissions WHERE id = " . $validRes['submission_id'])->fetch();

        $passValid = ($validRes['status'] === 'success')
            && ($validRes['offer_context_persisted'] === true)
            && ($validRes['is_prime_offer'] === true)
            && ($validRes['coupon_discount_text'] === '₹300 Bank Instant Discount')
            && ((int)$subRow['is_prime_offer'] === 1)
            && ($subRow['coupon_discount_text'] === '₹300 Bank Instant Discount');

        $this->recordResult('testOfferContextPersistenceAndValidationWithMigration005', $passXss && $passLen && $passValid);
    }

    // 27. Client-supplied protected provenance / identity fields are strictly ignored
    public function testClientSuppliedProtectedFieldsIgnored(): void {
        $this->resetTables();

        // User 1 tries to spoof user_id=2, verification_status=verified, corroboration_count=99, alert_eligible=true
        $res = $this->service->processSubmission(1, [
            'user_id' => 2,
            'submitted_by_user_id' => 2,
            'verification_status' => 'verified',
            'corroboration_count' => 99,
            'submission_status' => 'rate_limited',
            'alert_eligible' => true,
            'product_id' => 'jbl_510bt',
            'url' => 'https://www.amazon.in/dp/B08QTYYNDN',
            'observed_price' => 2499
        ]);

        $obs = $this->db->query("SELECT * FROM marketplace_price_history WHERE id = " . $res['observation_id'])->fetch();
        $sub = $this->db->query("SELECT * FROM user_price_submissions WHERE id = " . $res['submission_id'])->fetch();

        $pass = ($res['status'] === 'success')
            && ((int)$sub['user_id'] === 1)
            && ((int)$obs['submitted_by_user_id'] === 1)
            && ($obs['observation_source'] === 'user_submission')
            && ($obs['verification_status'] === 'unverified')
            && ((int)$obs['corroboration_count'] === 1)
            && ($res['verification_status'] === 'unverified')
            && ($res['corroboration_count'] === 1);

        $this->recordResult('testClientSuppliedProtectedFieldsIgnored', $pass);
    }
}

$testRunner = new SubmitObservationEndpointTest();
$testRunner->runAll();
