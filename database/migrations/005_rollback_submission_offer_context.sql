-- ==============================================================================
-- SMART CART AI - ROLLBACK MIGRATION 005: DROP OFFER CONTEXT COLUMNS
-- Status: PREPARED FOR EMERGENCY ROLLBACK — DO NOT EXECUTE WITHOUT APPROVAL
-- Target Engine: MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci
-- Phase: Stage C Database Preparation
-- ==============================================================================
--
-- SAFETY & DATA PRESERVATION DISCLOSURE:
-- 1. Safely drops `coupon_discount_text` and `is_prime_offer` from
--    `user_price_submissions` using `DROP COLUMN IF EXISTS`.
-- 2. All existing submission rows (`id`, `user_id`, `product_id`, `platform`,
--    `observed_price`, `observation_id`, `canonical_url`, `submission_status`,
--    `submitted_at`), `marketplace_price_history`, `price_alert_events`,
--    `price_tracking`, `products`, and `users` are 100% PRESERVED.
--
-- MANDATORY PRE-ROLLBACK COMMANDS:
--   C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction smart_cart > C:\xampp\smartcart_backups\smart_cart_backup_pre_rollback005.sql
-- ==============================================================================

USE `smart_cart`;

ALTER TABLE `user_price_submissions`
  DROP COLUMN IF EXISTS `coupon_discount_text`,
  DROP COLUMN IF EXISTS `is_prime_offer`;
