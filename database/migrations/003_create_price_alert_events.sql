-- ==============================================================================
-- SMART CART AI - MIGRATION 003: CREATE PRICE ALERT EVENTS TABLE
-- Status: PENDING REVIEW & SEPARATE EXECUTION APPROVAL (DO NOT EXECUTE YET)
-- Target Engine: MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci
-- Phase: 5.3.4C-1 Design Artifact / Planned for Phase 5.3.4C-2 Execution
-- ==============================================================================

USE smart_cart;

-- 1. Create price_alert_events audit ledger table
CREATE TABLE IF NOT EXISTS `price_alert_events` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Unique event identifier',
    `alert_id` INT(11) NOT NULL COMMENT 'FK to price_tracking.id',
    `user_id` INT(11) NOT NULL COMMENT 'FK to users.id for direct user querying',
    `product_id` VARCHAR(50) NOT NULL COMMENT 'Catalog product identifier (FK to products.id)',
    `observation_id` BIGINT UNSIGNED NOT NULL COMMENT 'FK to marketplace_price_history.id',
    `platform` ENUM('amazon', 'flipkart') NOT NULL COMMENT 'Marketplace where price drop was observed',
    `observed_price` INT(11) NOT NULL COMMENT 'Actual verified selling price in INR',
    `target_price` INT(11) NOT NULL COMMENT 'Target threshold configured by user at trigger time',
    `savings_amount` INT(11) GENERATED ALWAYS AS (`target_price` - `observed_price`) VIRTUAL COMMENT 'Calculated discount below target',
    `event_status` ENUM('pending', 'processed', 'suppressed', 'failed') NOT NULL DEFAULT 'pending' COMMENT 'Trigger evaluation state',
    `notification_status` ENUM('unsent', 'sent', 'failed', 'dismissed') NOT NULL DEFAULT 'unsent' COMMENT 'Delivery dispatch state (Layer D)',
    `notification_channel` VARCHAR(50) NULL DEFAULT NULL COMMENT 'Channel used (e.g. fcm, in_app)',
    `retry_count` INT(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Notification dispatch retry attempts',
    `triggered_at` DATETIME NOT NULL COMMENT 'Timestamp when price was observed on marketplace',
    `sent_at` DATETIME NULL DEFAULT NULL COMMENT 'Timestamp when notification was delivered',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Record creation timestamp',
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT 'Record update timestamp',
    PRIMARY KEY (`id`),
    -- Idempotency: An exact marketplace observation can only trigger a given alert once
    UNIQUE KEY `uniq_alert_observation` (`alert_id`, `observation_id`),
    -- Performance indexes
    KEY `idx_user_notification` (`user_id`, `notification_status`, `event_status`),
    KEY `idx_alert_triggered_at` (`alert_id`, `triggered_at` DESC),
    KEY `idx_product_platform` (`product_id`, `platform`),
    KEY `idx_triggered_at` (`triggered_at`),
    -- Referential integrity constraints
    CONSTRAINT `fk_pae_alert` FOREIGN KEY (`alert_id`) 
        REFERENCES `price_tracking` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_pae_user` FOREIGN KEY (`user_id`) 
        REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_pae_product` FOREIGN KEY (`product_id`) 
        REFERENCES `products` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_pae_observation` FOREIGN KEY (`observation_id`) 
        REFERENCES `marketplace_price_history` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Audit ledger of genuine target price drop events';
