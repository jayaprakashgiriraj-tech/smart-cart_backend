<?php
/**
 * Smart Cart AI - Marketplace Sync Log Service
 * 
 * Manages structured logging of daily automated price collection runs into:
 * 1. MySQL table `marketplace_sync_logs` (queryable, indexed audit trail)
 * 2. File-based log `logs/marketplace_sync.log` (persistent server diagnostic log)
 */

class MarketplaceSyncLogService {
    public const MAX_LOG_SIZE_BYTES = 10485760; // 10 MB (10 * 1024 * 1024)

    private ?PDO $conn;
    private string $logFilePath;

    public function __construct(?PDO $conn = null) {
        if ($conn !== null) {
            $this->conn = $conn;
        } else {
            require_once __DIR__ . '/../../config/db.php';
            global $conn;
            $this->conn = ($conn instanceof PDO) ? $conn : null;
        }

        $logDir = getenv('SMARTCART_LOG_DIR') ?: 'C:/xampp/smartcart_logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $this->logFilePath = rtrim(str_replace('\\', '/', $logDir), '/') . '/marketplace_sync.log';
    }

    /**
     * Rotates active log file if its size exceeds MAX_LOG_SIZE_BYTES.
     * Uses timestamped archive names (marketplace_sync_YYYYMMDD_HHMMSS.log).
     * Never overwrites existing archives.
     */
    private function rotateLogIfNeeded(): void {
        clearstatcache(true, $this->logFilePath);
        if (file_exists($this->logFilePath) && filesize($this->logFilePath) >= self::MAX_LOG_SIZE_BYTES) {
            $dir = dirname($this->logFilePath);
            $baseName = pathinfo($this->logFilePath, PATHINFO_FILENAME);
            $ext = pathinfo($this->logFilePath, PATHINFO_EXTENSION) ?: 'log';
            $ts = date('Ymd_His');
            $archivePath = "{$dir}/{$baseName}_{$ts}.{$ext}";

            $counter = 1;
            while (file_exists($archivePath)) {
                $archivePath = "{$dir}/{$baseName}_{$ts}_{$counter}.{$ext}";
                $counter++;
            }

            @rename($this->logFilePath, $archivePath);
        }
    }

    public function getLogFilePath(): string {
        return $this->logFilePath;
    }

    /**
     * Records an execution attempt (success, failure, retry, or skip) into sync logs.
     */
    public function logAttempt(array $params): bool {
        $batchId = trim($params['batch_id'] ?? 'manual_' . date('Ymd_His'));
        $productId = trim($params['product_id'] ?? 'unknown');
        $platform = strtolower(trim($params['platform'] ?? 'all'));
        $status = strtolower(trim($params['status'] ?? 'failed'));
        $attempt = (int)($params['attempt'] ?? 1);
        $httpCode = isset($params['http_code']) ? (int)$params['http_code'] : null;
        $errorCode = !empty($params['error_code']) ? substr(trim($params['error_code']), 0, 100) : null;
        $errorMessage = !empty($params['error_message']) ? trim($params['error_message']) : null;
        $diagnostics = !empty($params['diagnostics']) 
            ? (is_array($params['diagnostics']) ? json_encode($params['diagnostics'], JSON_UNESCAPED_SLASHES) : (string)$params['diagnostics'])
            : null;
        $executionTimeMs = isset($params['execution_time_ms']) ? (int)$params['execution_time_ms'] : null;

        // 1. Write to MySQL marketplace_sync_logs table
        if ($this->conn instanceof PDO) {
            try {
                $stmt = $this->conn->prepare("INSERT INTO marketplace_sync_logs 
                    (batch_id, product_id, platform, status, attempt, http_code, error_code, error_message, diagnostics, execution_time_ms, created_at)
                    VALUES 
                    (:batch_id, :product_id, :platform, :status, :attempt, :http_code, :error_code, :error_message, :diagnostics, :execution_time_ms, NOW())");
                $stmt->execute([
                    ':batch_id' => $batchId,
                    ':product_id' => $productId,
                    ':platform' => $platform,
                    ':status' => $status,
                    ':attempt' => $attempt,
                    ':http_code' => $httpCode,
                    ':error_code' => $errorCode,
                    ':error_message' => $errorMessage,
                    ':diagnostics' => $diagnostics,
                    ':execution_time_ms' => $executionTimeMs
                ]);
            } catch (PDOException $e) {
                error_log("Failed to insert marketplace_sync_logs: " . $e->getMessage());
            }
        }

        // 2. Append to server log file
        $this->appendToFile($batchId, $productId, $platform, $status, $attempt, $errorCode, $errorMessage, $executionTimeMs);

        return true;
    }

    /**
     * Appends a structured log line to logs/marketplace_sync.log.
     */
    private function appendToFile(
        string $batchId, 
        string $productId, 
        string $platform, 
        string $status, 
        int $attempt, 
        ?string $errorCode, 
        ?string $errorMessage, 
        ?int $executionTimeMs
    ): void {
        $this->rotateLogIfNeeded();

        $timestamp = date('Y-m-d H:i:s T');
        $statusUpper = strtoupper($status);
        $timeStr = $executionTimeMs !== null ? " ({$executionTimeMs}ms)" : "";
        $errStr = $errorCode ? " [Code: {$errorCode}]" : "";
        $msgStr = $errorMessage ? " - " . str_replace(["\r", "\n"], ' ', $errorMessage) : "";

        $line = "[{$timestamp}] [Batch: {$batchId}] [{$statusUpper}] Product: {$productId} | Platform: {$platform} | Attempt: {$attempt}{$timeStr}{$errStr}{$msgStr}\n";

        @file_put_contents($this->logFilePath, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Retrieves recent sync logs with optional filtering.
     */
    public function getRecentLogs(int $limit = 50, ?string $batchId = null, ?string $status = null): array {
        if (!($this->conn instanceof PDO)) {
            return [];
        }

        $limit = max(1, min(200, $limit));
        $where = [];
        $params = [];

        if (!empty($batchId)) {
            $where[] = "batch_id = :batch_id";
            $params[':batch_id'] = $batchId;
        }
        if (!empty($status)) {
            $where[] = "status = :status";
            $params[':status'] = $status;
        }

        $sql = "SELECT id, batch_id, product_id, platform, status, attempt, http_code, error_code, error_message, execution_time_ms, created_at 
                FROM marketplace_sync_logs";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY id DESC LIMIT {$limit}";

        try {
            $stmt = $this->conn->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("Failed to fetch marketplace_sync_logs: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Computes summary metrics for a given batch.
     */
    public function getBatchSummary(string $batchId): array {
        if (!($this->conn instanceof PDO)) {
            return [];
        }

        try {
            $stmt = $this->conn->prepare("SELECT 
                COUNT(*) as total_attempts,
                SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) as success_count,
                SUM(CASE WHEN status = 'partial_success' THEN 1 ELSE 0 END) as partial_count,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failure_count,
                SUM(CASE WHEN status = 'retry_exhausted' THEN 1 ELSE 0 END) as exhausted_count,
                SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) as skipped_count,
                MIN(created_at) as started_at,
                MAX(created_at) as completed_at,
                AVG(execution_time_ms) as avg_execution_ms
                FROM marketplace_sync_logs
                WHERE batch_id = :batch_id");
            $stmt->execute([':batch_id' => $batchId]);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (PDOException $e) {
            return [];
        }
    }
}
