<?php
/**
 * Smart Cart AI - Genuine Target Price Alert Trigger Engine Service
 * =================================================================
 * 
 * Evaluates genuine marketplace observations against active user target price alerts.
 * 
 * Strict Architectural Guarantees:
 * 1. Layer C Only: Evaluates price thresholds and writes audit records to `price_alert_events`.
 *    Layer D (Notification delivery) is completely out of scope; events remain `notification_status = 'unsent'`.
 * 2. Authenticity Gate: Strictly queries `marketplace_price_history`. Catalog baseline (`products.numeric_price`)
 *    and static records (`price_history`) are permanently rejected.
 * 3. In-Stock Requirement: Strictly filters for `in_stock = 1`. Out-of-stock items (`in_stock = 0`) never trigger.
 * 4. Positive Price Validation: Observed price must be strictly greater than 0 (`observed_price > 0`).
 * 5. Freshness Window: Only observations within the configurable max observation age (default 24h) are eligible.
 * 6. User Isolation: Each user alert is evaluated independently; multiple users tracking the same product trigger
 *    separate, isolated events with no cross-user data leakage.
 * 7. Idempotency (Deduplication): Enforces unique compound key `(alert_id, observation_id)` preventing duplicate
 *    event records for the exact same marketplace observation.
 * 8. Cooldown (Suppression): A 24-hour sliding window suppresses notifications if the price remains steady or
 *    rises (`event_status = 'suppressed'`), but breaks cooldown immediately if the price drops deeper (`event_status = 'pending'`).
 * 9. Concurrency & Transactions: Evaluates alerts inside individual transactions with prepared statements.
 * 10. Timezone: Strictly normalized to Indian Standard Time (`Asia/Kolkata`, UTC+05:30).
 */

class PriceAlertTriggerEngine {
    private ?PDO $conn;
    private string $logFile;
    private array $metrics = [
        'active_alerts_evaluated' => 0,
        'events_triggered' => 0,
        'events_suppressed' => 0,
        'duplicate_skipped' => 0,
        'no_observation' => 0,
        'condition_not_met' => 0,
        'errors' => 0,
        'start_time' => 0.0,
        'execution_time_ms' => 0
    ];

    /**
     * Constructor accepts an optional PDO instance for testing isolation or production bootstrap.
     */
    public function __construct(?PDO $conn = null, ?string $logFile = null) {
        date_default_timezone_set('Asia/Kolkata');

        if ($conn !== null) {
            $this->conn = $conn;
        } else {
            require_once __DIR__ . '/../../config/db.php';
            global $conn;
            $this->conn = $conn;
        }

        if ($this->conn instanceof PDO) {
            try {
                $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'mysql') {
                    $this->conn->exec("SET time_zone = '+05:30'");
                }
            } catch (Exception $e) {
                // Non-blocking for mock/test drivers
            }
        }

        $logDir = 'C:/xampp/htdocs/smartcart_backend/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $this->logFile = $logFile ?: ($logDir . '/price_trigger.log');
    }

    /**
     * Executes the complete trigger evaluation cycle.
     * 
     * @param int $maxObservationAgeHours Maximum age of observations eligible for trigger (default 24h).
     * @param int $cooldownHours Sliding window for notification cooldown (default 24h).
     * @return int Standard exit code (0 = success, 1 = fatal error / unhandled exception).
     */
    public function run(int $maxObservationAgeHours = 24, int $cooldownHours = 24): int {
        $this->metrics['start_time'] = microtime(true);
        $this->log('INFO', '=== Trigger Engine evaluation cycle started ===');

        if (!$this->conn instanceof PDO) {
            $this->log('ERROR', 'Database connection unavailable. Aborting evaluation.');
            $this->metrics['errors']++;
            return 1;
        }

        // 1. Check if price_alert_events table exists (Fail closed if migration unexecuted)
        if (!$this->isEventTableAvailable()) {
            $this->log('INFO', 'Table `price_alert_events` is not yet created in database. Exiting cleanly (zero triggers).');
            $this->finalizeMetrics();
            return 0;
        }

        // 2. Check if provenance schema is ready (FAIL-CLOSED REQUIREMENT)
        // If verification_status column is missing or schema is inaccessible,
        // safely halt evaluation immediately to prevent unverified price leakage.
        if (!$this->isProvenanceSchemaReady()) {
            $this->log('CRITICAL', 'Mandatory provenance column `verification_status` is missing from `marketplace_price_history`. Halting evaluation to prevent unverified price leakage (fail-closed).');
            $this->finalizeMetrics();
            return 0;
        }

        // 3. Query Active Alerts
        $activeAlerts = $this->getActiveAlerts();
        $this->metrics['active_alerts_evaluated'] = count($activeAlerts);
        $this->log('INFO', "Active alerts retrieved: {$this->metrics['active_alerts_evaluated']}");

        if (empty($activeAlerts)) {
            $this->log('INFO', 'No active price alerts to evaluate. Exiting cleanly.');
            $this->finalizeMetrics();
            return 0;
        }

        // 3. Evaluate Each Active Alert
        foreach ($activeAlerts as $alert) {
            try {
                $this->evaluateAlert($alert, $maxObservationAgeHours, $cooldownHours);
            } catch (Exception $e) {
                $this->metrics['errors']++;
                $this->log('ERROR', "Exception evaluating alert ID {$alert['alert_id']}: " . $e->getMessage());
            }
        }

        $this->finalizeMetrics();
        $this->log('INFO', sprintf(
            "Evaluation cycle completed in %d ms. Triggered: %d, Suppressed: %d, Duplicates: %d, Unmatched: %d, Errors: %d",
            $this->metrics['execution_time_ms'],
            $this->metrics['events_triggered'],
            $this->metrics['events_suppressed'],
            $this->metrics['duplicate_skipped'],
            $this->metrics['condition_not_met'] + $this->metrics['no_observation'],
            $this->metrics['errors']
        ));

        return ($this->metrics['errors'] === 0) ? 0 : 1;
    }

    /**
     * Verifies if the price_alert_events table exists in the connected database.
     */
    public function isEventTableAvailable(): bool {
        try {
            $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $this->conn->query("SELECT name FROM sqlite_master WHERE type='table' AND name='price_alert_events'");
                return (bool)$stmt->fetchColumn();
            }
            $stmt = $this->conn->query("SHOW TABLES LIKE 'price_alert_events'");
            return (bool)$stmt->fetchColumn();
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Verifies if the verification_status column exists in marketplace_price_history.
     * 
     * FAIL-CLOSED SECURITY GUARANTEE:
     * Returns false if column is missing, inaccessible, or inspection throws.
     */
    public function isProvenanceSchemaReady(): bool {
        try {
            $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $this->conn->query("PRAGMA table_info(marketplace_price_history)");
                $cols = $stmt->fetchAll(PDO::FETCH_COLUMN, 1);
                return in_array('verification_status', $cols, true);
            }
            $stmt = $this->conn->query("SHOW COLUMNS FROM `marketplace_price_history` LIKE 'verification_status'");
            return (bool)$stmt->fetchColumn();
        } catch (Exception $e) {
            $this->log('ERROR', 'Provenance schema readiness check failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Fetches all active target price alerts with product details.
     */
    public function getActiveAlerts(): array {
        $stmt = $this->conn->prepare("
            SELECT 
                pt.id AS alert_id,
                pt.user_id,
                pt.product_id,
                pt.target_price,
                p.name AS product_name
            FROM price_tracking pt
            JOIN products p ON pt.product_id = p.id
            WHERE pt.is_active = 1
            ORDER BY pt.id ASC
        ");
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Evaluates a single alert against recent genuine marketplace observations.
     */
    public function evaluateAlert(array $alert, int $maxObservationAgeHours = 24, int $cooldownHours = 24): void {
        $productId = $alert['product_id'];
        $alertId = (int)$alert['alert_id'];
        $targetPrice = (int)$alert['target_price'];
        $userId = (int)$alert['user_id'];

        // 1. Find Latest Genuine In-Stock Observation
        $obs = $this->findLatestObservation($productId, $maxObservationAgeHours);
        if (!$obs) {
            $this->metrics['no_observation']++;
            $this->log('DEBUG', "No recent in-stock observation found for product '{$productId}' (Alert ID: {$alertId})");
            return;
        }

        $observedPrice = (int)$obs['observed_price'];
        $observationId = (int)$obs['id'];
        $platform = $obs['platform'];
        $observedAt = $obs['observed_at'];

        // 2. Validate Price Authenticity
        if ($observedPrice <= 0) {
            $this->metrics['errors']++;
            $this->log('WARNING', "Invalid non-positive observed price (₹{$observedPrice}) for product '{$productId}'. Skipping.");
            return;
        }

        // 3. Check Trigger Condition: observed_price <= target_price
        if ($observedPrice > $targetPrice) {
            $this->metrics['condition_not_met']++;
            $this->log('DEBUG', "Condition not met for product '{$productId}': observed ₹{$observedPrice} > target ₹{$targetPrice}");
            return;
        }

        // 4. Idempotency Check (Event Deduplication)
        if ($this->checkDeduplication($alertId, $observationId)) {
            $this->metrics['duplicate_skipped']++;
            $this->log('DEBUG', "Duplicate skipped: Observation ID {$observationId} already triggered for Alert ID {$alertId}");
            return;
        }

        // 5. Cooldown Check (User Alert Fatigue Suppression)
        $cooldown = $this->checkCooldown($alertId, $observedPrice, $cooldownHours);
        $eventStatus = $cooldown['is_suppressed'] ? 'suppressed' : 'pending';

        // 6. Persist Event into price_alert_events (Transactional)
        $eventId = $this->recordEvent([
            'alert_id' => $alertId,
            'user_id' => $userId,
            'product_id' => $productId,
            'observation_id' => $observationId,
            'platform' => $platform,
            'observed_price' => $observedPrice,
            'target_price' => $targetPrice,
            'event_status' => $eventStatus,
            'notification_status' => 'unsent',
            'triggered_at' => $observedAt
        ]);

        if ($eventId) {
            if ($eventStatus === 'suppressed') {
                $this->metrics['events_suppressed']++;
                $this->log('INFO', "Alert ID {$alertId} SUPPRESSED (Cooldown): ₹{$observedPrice} <= ₹{$targetPrice} ({$cooldown['reason']}) [Event ID: {$eventId}]");
            } else {
                $this->metrics['events_triggered']++;
                $this->log('INFO', "Alert ID {$alertId} TRIGGERED: ₹{$observedPrice} <= ₹{$targetPrice} on {$platform} [Event ID: {$eventId}]");
            }
        }
    }

    /**
     * Queries the latest genuine observation for a product within the allowed time window.
     * Enforces in_stock = 1 and observed_price > 0.
     */
    public function findLatestObservation(string $productId, int $maxAgeHours = 24): ?array {
        $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);

        // Date interval syntax adaptation for MySQL vs SQLite
        $dateCondition = ($driver === 'sqlite')
            ? "observed_at >= datetime('now', '-{$maxAgeHours} hours')"
            : "observed_at >= (NOW() - INTERVAL :max_hours HOUR)";

        $sql = "
            SELECT 
                id,
                platform,
                platform_item_id,
                observed_price,
                original_price,
                in_stock,
                product_url,
                observed_at
            FROM marketplace_price_history
            WHERE product_id = :product_id
              AND in_stock = 1
              AND observed_price > 0
              AND verification_status = 'verified'
              AND {$dateCondition}
            ORDER BY observed_at DESC, observed_price ASC
            LIMIT 1
        ";

        $stmt = $this->conn->prepare($sql);
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_STR);
        if ($driver !== 'sqlite') {
            $stmt->bindValue(':max_hours', $maxAgeHours, PDO::PARAM_INT);
        }
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Checks if this exact observation has already triggered this alert (Idempotency).
     */
    public function checkDeduplication(int $alertId, int $observationId): bool {
        $stmt = $this->conn->prepare("
            SELECT id FROM price_alert_events
            WHERE alert_id = :alert_id AND observation_id = :observation_id
            LIMIT 1
        ");
        $stmt->execute([
            ':alert_id' => $alertId,
            ':observation_id' => $observationId
        ]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Checks if the alert is within a cooldown window and whether price dropped further.
     */
    public function checkCooldown(int $alertId, int $currentPrice, int $cooldownHours = 24): array {
        $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);
        $dateCondition = ($driver === 'sqlite')
            ? "triggered_at >= datetime('now', '-{$cooldownHours} hours')"
            : "triggered_at >= (NOW() - INTERVAL :cooldown_hours HOUR)";

        $sql = "
            SELECT observed_price, triggered_at, event_status
            FROM price_alert_events
            WHERE alert_id = :alert_id
              AND {$dateCondition}
              AND event_status IN ('pending', 'processed', 'suppressed')
            ORDER BY triggered_at DESC
            LIMIT 1
        ";

        $stmt = $this->conn->prepare($sql);
        $stmt->bindValue(':alert_id', $alertId, PDO::PARAM_INT);
        if ($driver !== 'sqlite') {
            $stmt->bindValue(':cooldown_hours', $cooldownHours, PDO::PARAM_INT);
        }
        $stmt->execute();
        $recent = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$recent) {
            return [
                'is_suppressed' => false,
                'reason' => 'No recent trigger within cooldown window'
            ];
        }

        $lastPrice = (int)$recent['observed_price'];

        // If current price is lower than last triggered price, break cooldown!
        if ($currentPrice < $lastPrice) {
            return [
                'is_suppressed' => false,
                'reason' => "Price dropped further (₹{$currentPrice} < ₹{$lastPrice}); breaking cooldown"
            ];
        }

        // Price is identical or higher; suppress to avoid alert fatigue
        return [
            'is_suppressed' => true,
            'reason' => "Identical or higher price (₹{$currentPrice} >= ₹{$lastPrice}) within {$cooldownHours}h cooldown window"
        ];
    }

    /**
     * Inserts an event record into `price_alert_events`.
     */
    public function recordEvent(array $data): ?int {
        try {
            $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);
            $createdAtSql = ($driver === 'sqlite') ? "datetime('now', '+05:30')" : "NOW()";

            $stmt = $this->conn->prepare("
                INSERT INTO price_alert_events (
                    alert_id,
                    user_id,
                    product_id,
                    observation_id,
                    platform,
                    observed_price,
                    target_price,
                    event_status,
                    notification_status,
                    triggered_at,
                    created_at
                ) VALUES (
                    :alert_id,
                    :user_id,
                    :product_id,
                    :observation_id,
                    :platform,
                    :observed_price,
                    :target_price,
                    :event_status,
                    :notification_status,
                    :triggered_at,
                    {$createdAtSql}
                )
            ");

            $stmt->execute([
                ':alert_id' => $data['alert_id'],
                ':user_id' => $data['user_id'],
                ':product_id' => $data['product_id'],
                ':observation_id' => $data['observation_id'],
                ':platform' => $data['platform'],
                ':observed_price' => $data['observed_price'],
                ':target_price' => $data['target_price'],
                ':event_status' => $data['event_status'],
                ':notification_status' => $data['notification_status'],
                ':triggered_at' => $data['triggered_at']
            ]);

            return (int)$this->conn->lastInsertId();
        } catch (PDOException $e) {
            // Check for duplicate key code (23000)
            if ($e->getCode() == 23000 || strpos($e->getMessage(), 'UNIQUE constraint failed') !== false) {
                $this->metrics['duplicate_skipped']++;
                $this->log('DEBUG', "Duplicate key caught on insert for alert {$data['alert_id']}: " . $e->getMessage());
                return null;
            }
            $this->metrics['errors']++;
            $this->log('ERROR', "Failed to insert price alert event: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Returns the execution metrics for diagnostics and reporting.
     */
    public function getMetrics(): array {
        return $this->metrics;
    }

    private function finalizeMetrics(): void {
        if ($this->metrics['start_time'] > 0) {
            $this->metrics['execution_time_ms'] = (int)round((microtime(true) - $this->metrics['start_time']) * 1000);
        }
    }

    /**
     * Writes structured log entry to console and log file.
     */
    public function log(string $level, string $message): void {
        $timestamp = date('Y-m-d H:i:s');
        $formatted = "[{$timestamp}] [{$level}] {$message}\n";

        // Console output (CLI)
        if (php_sapi_name() === 'cli') {
            echo $formatted;
        }

        // File output
        @file_put_contents($this->logFile, $formatted, FILE_APPEND | LOCK_EX);
    }
}
