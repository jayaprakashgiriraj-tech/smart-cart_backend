-- =============================================================================
-- Migration: 002_create_marketplace_sync_logs.sql
-- Project: Smart Cart AI (Backend)
-- Purpose: Create marketplace_sync_logs table to audit and record all automated
--          daily price collection attempts, tracking successes, failures,
--          diagnostics, and retry counts separately from historical prices.
-- Safety: Non-destructive. Uses CREATE TABLE IF NOT EXISTS.
-- =============================================================================

USE `smart_cart`;

CREATE TABLE IF NOT EXISTS `marketplace_sync_logs` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Unique log entry identifier',
  `batch_id` VARCHAR(64) NOT NULL COMMENT 'Unique identifier for the daily collection batch run',
  `product_id` VARCHAR(50) NOT NULL COMMENT 'Target catalog product identifier',
  `platform` ENUM('amazon', 'flipkart', 'all') NOT NULL COMMENT 'Marketplace platform or all platforms',
  `status` ENUM('success', 'partial_success', 'failed', 'retry_exhausted', 'skipped') NOT NULL COMMENT 'Execution status of the attempt',
  `attempt` INT(11) NOT NULL DEFAULT 1 COMMENT 'Attempt number (1 to max_retries)',
  `http_code` INT(11) DEFAULT NULL COMMENT 'HTTP status code from external provider or endpoint',
  `error_code` VARCHAR(100) DEFAULT NULL COMMENT 'Standardized error code (e.g. TIMEOUT, CREDENTIALS_UNCONFIGURED)',
  `error_message` TEXT DEFAULT NULL COMMENT 'Human-readable failure details',
  `diagnostics` LONGTEXT DEFAULT NULL COMMENT 'JSON-encoded detailed diagnostic payloads',
  `execution_time_ms` INT(11) DEFAULT NULL COMMENT 'Execution duration in milliseconds',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Log record timestamp',
  
  PRIMARY KEY (`id`),
  KEY `idx_batch_id` (`batch_id`),
  KEY `idx_product_platform` (`product_id`, `platform`),
  KEY `idx_status_created` (`status`, `created_at`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Audit log of automated marketplace price sync attempts and failures';
