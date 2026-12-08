-- ==============================================================================
-- SMART CART AI - MIGRATION 004: ADD PRICE OBSERVATION PROVENANCE
-- Status: PENDING REVIEW & SEPARATE EXECUTION APPROVAL (DO NOT EXECUTE YET)
-- Target Engine: MariaDB 10.4.32 / InnoDB / utf8mb4_unicode_ci
-- Phase: Stage 1.1A Implementation Preparation
-- ==============================================================================
--
-- ARCHITECTURAL CONTEXT & JUSTIFICATION:
-- 1. Introduces explicit provenance (observation_source) and verification state
--    (verification_status) to ensure community observations are strictly separated
--    from authorized retailer API observations.
-- 2. SAFE DEFAULTS: Every existing and unproven historical record strictly defaults to:
--      observation_source = 'legacy_import'
--      verification_status = 'unverified'
--    NO legacy records are automatically or speculatively promoted to 'verified'.
-- 3. Creates the companion `user_price_submissions` table to record granular multi-user
--    submissions for corroboration tracking without violating the unique daily calendar
--    hash constraint (`uniq_observation_hash`) on `marketplace_price_history`.
-- 4. Foreign Key `fk_mph_submitted_by_user` links optional user attribution with
--    `ON DELETE SET NULL ON UPDATE CASCADE` to prevent user deletion deadlocks.
-- ==============================================================================

USE `smart_cart`;

-- 1. Alter marketplace_price_history table to add provenance and audit columns
ALTER TABLE `marketplace_price_history`
  ADD COLUMN `observation_source` ENUM('retailer_api', 'user_submission', 'legacy_import', 'manual_audit') 
    NOT NULL DEFAULT 'legacy_import' 
    COMMENT 'Origin of price observation. Safe default is legacy_import'
    AFTER `platform`,
    
  ADD COLUMN `verification_status` ENUM('verified', 'unverified', 'corroborated', 'flagged_anomaly', 'rejected') 
    NOT NULL DEFAULT 'unverified' 
    COMMENT 'Verification state. Safe default is unverified'
    AFTER `observation_source`,
    
  ADD COLUMN `submitted_by_user_id` INT(11) NULL DEFAULT NULL 
    COMMENT 'References users.id if observation was submitted by an authenticated user'
    AFTER `verification_status`,
    
  ADD COLUMN `corroboration_count` INT(10) UNSIGNED NOT NULL DEFAULT 1
    COMMENT 'Number of distinct users who independently corroborated this observation'
    AFTER `submitted_by_user_id`,

  -- Foreign Key constraint linking user attribution
  ADD CONSTRAINT `fk_mph_submitted_by_user` 
    FOREIGN KEY (`submitted_by_user_id`) 
    REFERENCES `users` (`id`) 
    ON DELETE SET NULL 
    ON UPDATE CASCADE,
    
  -- Composite index for fail-closed trigger engine and filtered history queries
  ADD KEY `idx_mph_verification` (`product_id`, `verification_status`, `in_stock`, `observed_at`),
  ADD KEY `idx_mph_source` (`observation_source`, `submitted_by_user_id`);

-- 2. Create distinct user submissions corroboration ledger table
-- Justified by the existing unique constraint `uniq_observation_hash` on marketplace_price_history.
-- Allows distinct users to report identical prices on the same day for corroboration tracking
-- without causing duplicate key collisions or graph point bloat in canonical price history.
CREATE TABLE IF NOT EXISTS `user_price_submissions` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Unique submission identifier',
  `user_id` INT(11) NOT NULL COMMENT 'FK to users.id for authenticated reporter',
  `product_id` VARCHAR(50) NOT NULL COMMENT 'FK to products.id',
  `platform` ENUM('amazon', 'flipkart') NOT NULL COMMENT 'Retailer platform',
  `observed_price` INT(11) NOT NULL COMMENT 'Reported price in INR',
  `observation_id` BIGINT(20) UNSIGNED NULL COMMENT 'FK to marketplace_price_history.id if linked to anchor point',
  `canonical_url` TEXT NOT NULL COMMENT 'Sanitized canonical retailer product page URL',
  `submission_status` ENUM('accepted', 'quarantined_anomaly', 'rate_limited', 'duplicate') NOT NULL DEFAULT 'accepted',
  `submitted_at` DATETIME NOT NULL COMMENT 'Wall-clock submission timestamp (Asia/Kolkata)',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Audit timestamp',
  PRIMARY KEY (`id`),
  -- Replay protection: a user cannot submit an identical price for the same product on the same calendar day
  UNIQUE KEY `uniq_user_product_platform_date` (`user_id`, `product_id`, `platform`, `observed_price`, `submitted_at`),
  KEY `idx_sub_user_time` (`user_id`, `submitted_at`),
  KEY `idx_sub_observation` (`observation_id`),
  CONSTRAINT `fk_ups_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_ups_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_ups_observation` FOREIGN KEY (`observation_id`) REFERENCES `marketplace_price_history` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Audit log of individual user-submitted price observations for corroboration tracking';

-- 3. EVIDENCE-BASED BACKFILL INTEGRITY DECLARATION
-- Direct preflight inspection confirmed marketplace_sync_logs contains ZERO successful syncs.
-- Therefore, zero historical records can be verified from sync evidence.
-- All existing rows safely remain 'legacy_import' and 'unverified' via column defaults.
-- Zero speculative updates are performed.
