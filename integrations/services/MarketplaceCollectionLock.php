<?php
/**
 * Smart Cart AI - Marketplace Collection Concurrency Lock
 * 
 * Provides robust non-blocking concurrency locking across HTTP and CLI
 * collection entry points to prevent overlapping daily synchronization runs.
 * 
 * Strategy: Operating system file lock (flock with LOCK_EX | LOCK_NB) on
 * C:\xampp\smartcart_logs\collection.lock.
 * Automatic safety: Lock is released automatically by the OS kernel upon process exit,
 * plus explicit release via unlock() and register_shutdown_function().
 * 
 * Does NOT alter database schema or tables.
 */

class MarketplaceCollectionLock {
    private string $lockFilePath;
    private $fileHandle = null;
    private bool $isLocked = false;

    public function __construct(?string $lockFilePath = null) {
        $logDir = getenv('SMARTCART_LOG_DIR') ?: 'C:/xampp/smartcart_logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $this->lockFilePath = $lockFilePath ?: (rtrim(str_replace('\\', '/', $logDir), '/') . '/collection.lock');
    }

    /**
     * Attempts to acquire an exclusive non-blocking lock.
     * Returns true if acquired, false if already held by another process.
     */
    public function acquire(): bool {
        if ($this->isLocked) {
            return true;
        }

        $dir = dirname($this->lockFilePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $this->fileHandle = @fopen($this->lockFilePath, 'c+');
        if (!$this->fileHandle) {
            error_log("MarketplaceCollectionLock: Failed to open lock file {$this->lockFilePath}");
            return false;
        }

        // Non-blocking exclusive lock
        if (!@flock($this->fileHandle, LOCK_EX | LOCK_NB)) {
            @fclose($this->fileHandle);
            $this->fileHandle = null;
            return false;
        }

        $this->isLocked = true;

        // Record lock metadata for diagnostics
        @ftruncate($this->fileHandle, 0);
        @rewind($this->fileHandle);
        @fwrite($this->fileHandle, json_encode([
            'pid' => getmypid(),
            'locked_at' => date('c'),
            'sapi' => php_sapi_name()
        ], JSON_UNESCAPED_SLASHES));
        @fflush($this->fileHandle);

        // Ensure release upon script exit
        register_shutdown_function([$this, 'release']);

        return true;
    }

    /**
     * Releases the exclusive lock.
     */
    public function release(): void {
        if ($this->isLocked && is_resource($this->fileHandle)) {
            @ftruncate($this->fileHandle, 0);
            @flock($this->fileHandle, LOCK_UN);
            @fclose($this->fileHandle);
            $this->fileHandle = null;
            $this->isLocked = false;
        }
    }

    public function isLocked(): bool {
        return $this->isLocked;
    }

    public function getLockFilePath(): string {
        return $this->lockFilePath;
    }
}
