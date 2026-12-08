<?php
/**
 * Isolated Automated Unit Tests: PriceHistoryEndpoint (price_tracking/history.php)
 * SMART CART AI - Stage C
 *
 * Environment: Isolated In-Memory SQLite Fixture (Zero Production Database Writes)
 */

define('TEST_RUNNER_ACTIVE', true);

require_once __DIR__ . '/../price_tracking/history.php';

echo "====================================================================\n";
echo "STARTING ISOLATED UNIT TESTS: HistoryEndpointTest\n";
echo "Environment: In-Memory SQLite Fixture (Zero Production Database Writes)\n";
echo "====================================================================\n\n";

class HistoryEndpointTest {
    private PDO $db;
    private PriceHistoryService $service;
    private int $passCount = 0;
    private int $failCount = 0;

    public function __construct() {
        $this->setUpDatabase(true);
        $this->service = new PriceHistoryService($this->db);
    }

    private function setUpDatabase(bool $withProvenanceColumns = true): void {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->db->exec("
            CREATE TABLE products (
                id VARCHAR(50) PRIMARY KEY,
                name VARCHAR(150) NOT NULL,
                price_text VARCHAR(50) NOT NULL,
                numeric_price INT NOT NULL,
                brand VARCHAR(100) DEFAULT '',
                category_name VARCHAR(100) DEFAULT ''
            );
            INSERT INTO products (id, name, price_text, numeric_price, brand, category_name) VALUES
            ('mob_s23', 'Samsung Galaxy S23', '₹49,999', 49999, 'Samsung', 'Mobiles'),
            ('jbl_510bt', 'JBL Tune 510BT', '₹2,799', 2799, 'JBL', 'Audio');
        ");

        if ($withProvenanceColumns) {
            $this->db->exec("
                CREATE TABLE marketplace_price_history (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    product_id VARCHAR(50) NOT NULL,
                    platform VARCHAR(20) NOT NULL,
                    observation_source VARCHAR(30) NULL DEFAULT 'legacy_import',
                    verification_status VARCHAR(30) NULL DEFAULT 'unverified',
                    submitted_by_user_id INTEGER NULL,
                    corroboration_count INTEGER NULL DEFAULT 1,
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
        } else {
            $this->db->exec("
                CREATE TABLE marketplace_price_history (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    product_id VARCHAR(50) NOT NULL,
                    platform VARCHAR(20) NOT NULL,
                    platform_item_id VARCHAR(100) NULL,
                    observed_price INTEGER NOT NULL,
                    original_price INTEGER NULL,
                    discount_percent VARCHAR(20) NULL,
                    in_stock INTEGER NOT NULL DEFAULT 1,
                    stock_status VARCHAR(50) DEFAULT 'In Stock',
                    seller_name VARCHAR(150) NULL,
                    product_url TEXT NULL,
                    observed_at DATETIME NOT NULL,
                    created_at DATETIME NOT NULL
                );
            ");
        }
    }

    private function assert(bool $condition, string $message): void {
        if (!$condition) {
            throw new Exception("Assertion failed: $message");
        }
    }

    private function runTest(string $name, callable $fn): void {
        try {
            $this->setUpDatabase(true);
            $this->service = new PriceHistoryService($this->db);
            $fn();
            $this->passCount++;
            echo "[PASS] $name\n";
        } catch (Throwable $e) {
            $this->failCount++;
            echo "[FAIL] $name - " . $e->getMessage() . "\n";
        }
    }

    public function testZeroObservations(): void {
        $res = $this->service->getProductHistory('mob_s23', 'all');
        $this->assert($res['http_code'] === 200, "Expected HTTP 200");
        $this->assert($res['status'] === 'success' && $res['success'] === true, "Expected success");
        $this->assert($res['history_status'] === 'no_history', "Expected no_history");
        $this->assert($res['record_count'] === 0, "Expected record_count 0");
        $this->assert(empty($res['history']), "Expected empty history array");
        $this->assert($res['product']['lowest_numeric_price'] === null, "Expected null lowest_numeric_price");
    }

    public function testFewerThanHundredObservations(): void {
        $stmt = $this->db->prepare("
            INSERT INTO marketplace_price_history (
                product_id, platform, observation_source, verification_status,
                submitted_by_user_id, corroboration_count, platform_item_id,
                observed_price, in_stock, observed_at, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
        ");
        $stmt->execute(['mob_s23', 'amazon', 'user_submission', 'unverified', 42, 1, 'B0BY8MCQ9S', 49500, '2026-11-28 10:00:00', '2026-11-28 10:00:00']);
        $stmt->execute(['mob_s23', 'flipkart', 'user_submission', 'corroborated', 17, 3, 'itm5b94ef418eb64', 48999, '2026-11-29 11:00:00', '2026-11-29 11:00:00']);

        $res = $this->service->getProductHistory('mob_s23', 'all');
        $this->assert($res['history_status'] === 'insufficient_history', "Expected insufficient_history for 2 records");
        $this->assert($res['record_count'] === 2, "Expected 2 records");
        $this->assert($res['history'][0]['observed_price'] === 49500, "Expected oldest first");
        $this->assert($res['history'][1]['observed_price'] === 48999, "Expected newest second");
        $this->assert($res['history'][0]['observation_source'] === 'user_submission', "Expected observation_source");
        $this->assert($res['history'][0]['verification_status'] === 'unverified', "Expected verification_status");
        $this->assert($res['history'][1]['corroboration_count'] === 3, "Expected corroboration_count 3");
        $this->assert(array_key_exists('submission_status', $res['history'][0]), "Expected submission_status key");
    }

    public function testMoreThanHundredObservationsSelectsNewestHundredInChronologicalOrder(): void {
        $stmt = $this->db->prepare("
            INSERT INTO marketplace_price_history (
                product_id, platform, observation_source, verification_status,
                corroboration_count, observed_price, in_stock, observed_at, created_at
            ) VALUES (?, 'amazon', 'user_submission', 'unverified', 1, ?, 1, ?, ?)
        ");

        $baseTs = strtotime('2026-01-01 08:00:00');
        for ($i = 1; $i <= 120; $i++) {
            $ts = date('Y-m-d H:i:s', $baseTs + ($i * 3600));
            $stmt->execute(['mob_s23', 40000 + $i, $ts, $ts]);
        }

        $res = $this->service->getProductHistory('mob_s23', 'amazon');
        $this->assert($res['history_status'] === 'available', "Expected available");
        $this->assert($res['record_count'] === 100, "Expected exactly 100 records, got " . $res['record_count']);
        $this->assert($res['history'][0]['observed_price'] === 40021, "First entry should be #21 (40021), got " . $res['history'][0]['observed_price']);
        $this->assert($res['history'][99]['observed_price'] === 40120, "Last entry should be #120 (40120), got " . $res['history'][99]['observed_price']);

        for ($i = 1; $i < 100; $i++) {
            $prev = $res['history'][$i - 1]['observed_at'];
            $curr = $res['history'][$i]['observed_at'];
            $this->assert($prev <= $curr, "Expected chronological ascending order at index $i");
        }
    }

    public function testEqualTimestampsDeterministicSecondaryOrdering(): void {
        $stmt = $this->db->prepare("
            INSERT INTO marketplace_price_history (
                product_id, platform, observation_source, verification_status,
                corroboration_count, observed_price, in_stock, observed_at, created_at
            ) VALUES (?, 'amazon', 'user_submission', 'unverified', 1, ?, 1, ?, ?)
        ");
        $sameTime = '2026-11-30 12:00:00';
        for ($i = 1; $i <= 105; $i++) {
            $stmt->execute(['mob_s23', 45000 + $i, $sameTime, $sameTime]);
        }

        $res = $this->service->getProductHistory('mob_s23', 'all');
        $this->assert($res['record_count'] === 100, "Expected 100 rows");
        $this->assert($res['history'][0]['id'] === 6, "Expected id 6 first (105 - 99), got " . $res['history'][0]['id']);
        $this->assert($res['history'][99]['id'] === 105, "Expected id 105 last, got " . $res['history'][99]['id']);
    }

    public function testNullProvenanceWithoutManufacturingValues(): void {
        $this->db->exec("
            INSERT INTO marketplace_price_history (
                product_id, platform, observation_source, verification_status,
                corroboration_count, observed_price, in_stock, observed_at, created_at
            ) VALUES ('jbl_510bt', 'flipkart', NULL, NULL, NULL, 2499, 1, '2026-11-30 10:00:00', '2026-11-30 10:00:00')
        ");

        $res = $this->service->getProductHistory('jbl_510bt', 'all');
        $row = $res['history'][0];
        $this->assert($row['observation_source'] === null, "Expected null observation_source");
        $this->assert($row['verification_status'] === null, "Expected null verification_status");
        $this->assert($row['corroboration_count'] === null, "Expected null corroboration_count");
        $this->assert($row['submission_status'] === null, "Expected null submission_status");
    }

    public function testLegacySchemaWithoutProvenanceColumnsDoesNotInventVerification(): void {
        $this->setUpDatabase(false);
        $this->service = new PriceHistoryService($this->db);

        $this->db->exec("
            INSERT INTO marketplace_price_history (
                product_id, platform, observed_price, in_stock, observed_at, created_at
            ) VALUES ('jbl_510bt', 'amazon', 2599, 1, '2026-11-30 10:00:00', '2026-11-30 10:00:00')
        ");

        $res = $this->service->getProductHistory('jbl_510bt', 'all');
        $row = $res['history'][0];
        $this->assert($row['observation_source'] === null, "Missing schema column must yield null");
        $this->assert($row['verification_status'] === null, "Missing verification_status must yield null");
        $this->assert($row['corroboration_count'] === null, "Missing corroboration_count must yield null");
    }

    public function testNoUserIdentityLeakage(): void {
        $this->db->exec("
            INSERT INTO marketplace_price_history (
                product_id, platform, observation_source, verification_status,
                submitted_by_user_id, corroboration_count, observed_price, in_stock, observed_at, created_at
            ) VALUES ('mob_s23', 'amazon', 'user_submission', 'unverified', 999, 1, 49000, 1, '2026-11-30 10:00:00', '2026-11-30 10:00:00')
        ");

        $res = $this->service->getProductHistory('mob_s23', 'all');
        $row = $res['history'][0];
        $this->assert(!array_key_exists('submitted_by_user_id', $row), "submitted_by_user_id must NEVER be exposed");
        $this->assert(!array_key_exists('user_id', $row), "user_id must NEVER be exposed");
        $json = json_encode($res);
        $this->assert(strpos($json, 'submitted_by_user_id') === false, "JSON must not contain submitted_by_user_id");
    }

    public function testExistingApiCompatibilityAndPlatformFilter(): void {
        $this->db->exec("
            INSERT INTO marketplace_price_history (
                product_id, platform, observation_source, verification_status,
                corroboration_count, observed_price, original_price, discount_percent, in_stock, stock_status, seller_name, product_url, observed_at, created_at
            ) VALUES
            ('mob_s23', 'amazon', 'retailer_api', 'verified', 1, 49999, 79999, '38% off', 1, 'In Stock', 'Appario', 'https://www.amazon.in/dp/B0BY8MCQ9S', '2026-11-29 10:00:00', '2026-11-29 10:00:00'),
            ('mob_s23', 'flipkart', 'legacy_import', 'unverified', 1, 51999, 79999, '35% off', 1, 'In Stock', 'RetailNet', 'https://www.flipkart.com/p/itm5b94ef418eb64', '2026-11-30 10:00:00', '2026-11-30 10:00:00')
        ");

        $res = $this->service->getProductHistory('mob_s23', 'flipkart');
        $this->assert($res['platform'] === 'flipkart', "Expected flipkart platform filter");
        $this->assert($res['record_count'] === 1, "Expected 1 flipkart record");
        $row = $res['history'][0];
        $requiredKeys = [
            'id', 'platform', 'recorded_price', 'observed_price', 'formatted_price',
            'recorded_date', 'observed_at', 'label', 'is_highest', 'is_lowest',
            'in_stock', 'stock_status', 'observation_source', 'verification_status',
            'corroboration_count', 'submission_status'
        ];
        foreach ($requiredKeys as $k) {
            $this->assert(array_key_exists($k, $row), "Missing required key: $k");
        }
        $this->assert($row['observation_source'] === 'legacy_import', "Expected legacy_import preserved");
        $this->assert($row['verification_status'] === 'unverified', "Expected unverified preserved");
    }

    public function runAll(): void {
        $this->runTest('testZeroObservations', [$this, 'testZeroObservations']);
        $this->runTest('testFewerThanHundredObservations', [$this, 'testFewerThanHundredObservations']);
        $this->runTest('testMoreThanHundredObservationsSelectsNewestHundredInChronologicalOrder', [$this, 'testMoreThanHundredObservationsSelectsNewestHundredInChronologicalOrder']);
        $this->runTest('testEqualTimestampsDeterministicSecondaryOrdering', [$this, 'testEqualTimestampsDeterministicSecondaryOrdering']);
        $this->runTest('testNullProvenanceWithoutManufacturingValues', [$this, 'testNullProvenanceWithoutManufacturingValues']);
        $this->runTest('testLegacySchemaWithoutProvenanceColumnsDoesNotInventVerification', [$this, 'testLegacySchemaWithoutProvenanceColumnsDoesNotInventVerification']);
        $this->runTest('testNoUserIdentityLeakage', [$this, 'testNoUserIdentityLeakage']);
        $this->runTest('testExistingApiCompatibilityAndPlatformFilter', [$this, 'testExistingApiCompatibilityAndPlatformFilter']);

        echo "\n====================================================================\n";
        echo sprintf(
            "TEST SUMMARY: %d / %d PASSED (%.1f%%)\n",
            $this->passCount,
            $this->passCount + $this->failCount,
            ($this->passCount + $this->failCount) > 0 ? ($this->passCount / ($this->passCount + $this->failCount)) * 100 : 0
        );
        echo "====================================================================\n";

        if ($this->failCount > 0) {
            exit(1);
        }
    }
}

$runner = new HistoryEndpointTest();
$runner->runAll();
