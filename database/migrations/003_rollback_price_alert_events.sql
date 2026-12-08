-- ==============================================================================
-- SMART CART AI - ROLLBACK MIGRATION 003: DROP PRICE ALERT EVENTS TABLE
-- Status: PENDING SEPARATE APPROVAL (DO NOT EXECUTE WITHOUT EXPLICIT PERMISSION)
-- Target Engine: MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci
-- ==============================================================================
--
-- SAFETY & DATA LOSS DISCLOSURE:
-- Executing this rollback drops the `price_alert_events` table and PERMANENTLY
-- DELETES all historical price alert event audit logs recorded since migration.
-- It does NOT affect existing alerts in `price_tracking`, `products`, `users`,
-- or genuine observations in `marketplace_price_history`.
--
-- MANDATORY REQUIREMENT:
-- Perform a full database backup (`smart_cart_backup_pre_rollback.sql`) and
-- obtain explicit user authorization before running this rollback script.
-- ==============================================================================

USE smart_cart;

-- Drop price_alert_events table and its associated foreign keys
DROP TABLE IF EXISTS `price_alert_events`;
