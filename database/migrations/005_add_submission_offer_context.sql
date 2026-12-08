-- ==============================================================================
-- SMART CART AI - MIGRATION 005: ADD OFFER CONTEXT TO USER PRICE SUBMISSIONS
-- Status: PREPARED FOR REVIEW — DO NOT EXECUTE WITHOUT EXPLICIT APPROVAL
-- Target Engine: MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci
-- Phase: Stage C Database Preparation
-- ==============================================================================
--
-- ARCHITECTURAL CONTEXT & SAFETY GUARANTEES:
-- 1. Adds optional reporter-provided offer context columns strictly to
--    `user_price_submissions`:
--      - `is_prime_offer` TINYINT(1) NOT NULL DEFAULT 0
--      - `coupon_discount_text` VARCHAR(255) NULL DEFAULT NULL
-- 2. Does NOT alter `marketplace_price_history`, `price_alert_events`, or
--    `price_tracking`.
-- 3. Does NOT alter PriceAlertTriggerEngine alert eligibility.
-- 4. Uses MariaDB `IF NOT EXISTS` guards to avoid duplicate-column errors on
--    reruns, while preserving 100% of existing rows via safe column defaults.
--
-- PRE-EXECUTION BACKUP & VERIFICATION COMMANDS (Run before executing):
--   1. Backup outside webroot:
--      C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction smart_cart > C:\xampp\smartcart_backups\smart_cart_backup_pre_mig005.sql
--   2. Inspect current columns & row count:
--      C:\xampp\mysql\bin\mysql.exe -u root smart_cart -e "SHOW COLUMNS FROM user_price_submissions; SELECT COUNT(*) FROM user_price_submissions;"
--   3. Apply this migration (after explicit approval):
--      C:\xampp\mysql\bin\mysql.exe -u root smart_cart < C:\xampp\htdocs\smartcart_backend\database\migrations\005_add_submission_offer_context.sql
--   4. Post-execution verification:
--      C:\xampp\mysql\bin\mysql.exe -u root smart_cart -e "SHOW COLUMNS FROM user_price_submissions; SELECT COUNT(*) FROM user_price_submissions;"
-- ==============================================================================

USE `smart_cart`;

ALTER TABLE `user_price_submissions`
  ADD COLUMN IF NOT EXISTS `is_prime_offer` TINYINT(1) NOT NULL DEFAULT 0
    COMMENT 'Voluntary reporter indicator: 1 = price required Prime eligibility, 0 = standard or unspecified'
    AFTER `canonical_url`,
  ADD COLUMN IF NOT EXISTS `coupon_discount_text` VARCHAR(255) NULL DEFAULT NULL
    COMMENT 'Optional voluntary reporter plain-text note on coupon or bank discount conditions'
    AFTER `is_prime_offer`;
