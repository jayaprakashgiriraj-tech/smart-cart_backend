-- ==============================================================================
-- SMART CART AI - ROLLBACK MIGRATION 004: DROP PRICE OBSERVATION PROVENANCE
-- Status: PENDING SEPARATE APPROVAL (DO NOT EXECUTE WITHOUT EXPLICIT PERMISSION)
-- Target Engine: MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci
-- Phase: Stage 1.1A Implementation Preparation
-- ==============================================================================
--
-- SAFETY & DATA PRESERVATION DISCLOSURE:
-- 1. This rollback cleanly drops the provenance columns added in Migration 004.
-- 2. To prevent unvetted user observations from collapsing into official price history,
--    it deletes records where `observation_source = 'user_submission'`.
-- 3. All official retailer price observations, existing alert configurations in
--    `price_tracking`, historical alert events in `price_alert_events`, products,
--    and user accounts are 100% PRESERVED.
--
-- MANDATORY REQUIREMENT:
-- Perform a full database backup (`smart_cart_backup_pre_rollback004.sql`) and
-- obtain explicit user authorization before running this rollback script.
-- ==============================================================================

USE `smart_cart`;

-- 1. Cleanly delete user-submitted observations before dropping columns
DELETE FROM `marketplace_price_history` 
WHERE `observation_source` = 'user_submission';

-- 2. Drop user submissions corroboration ledger table
DROP TABLE IF EXISTS `user_price_submissions`;

-- 3. Drop foreign keys and composite indexes on marketplace_price_history
ALTER TABLE `marketplace_price_history` 
  DROP FOREIGN KEY `fk_mph_submitted_by_user`;

ALTER TABLE `marketplace_price_history` 
  DROP KEY `idx_mph_verification`,
  DROP KEY `idx_mph_source`;

-- 4. Drop provenance and audit columns cleanly
ALTER TABLE `marketplace_price_history` 
  DROP COLUMN `corroboration_count`,
  DROP COLUMN `submitted_by_user_id`,
  DROP COLUMN `verification_status`,
  DROP COLUMN `observation_source`;
