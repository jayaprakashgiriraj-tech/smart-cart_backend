-- =============================================================================
-- Migration: 001_create_marketplace_price_history.sql
-- Project: Smart Cart AI (Backend)
-- Purpose: Create marketplace_price_history table for genuine, platform-specific
--          historical price observations (Amazon & Flipkart).
-- Compatibility: MySQL 5.7+ / MySQL 8.0+ / MariaDB 10.4+
-- Safety: Non-destructive. Uses CREATE TABLE IF NOT EXISTS.
-- =============================================================================

USE `smart_cart`;

-- -----------------------------------------------------------------------------
-- Table: marketplace_price_history
-- Description: Records authentic marketplace price observations over time.
--              Each record represents a verified price observation at a specific
--              point in time for a specific marketplace platform.
--
-- Ingestion Responsibilities (PHP Service Layer):
-- 1. Only successfully fetched and validated marketplace responses (price > 0,
--    valid in_stock, authentic store response) must be inserted.
-- 2. Failed API calls, timeouts, placeholders, and mock prices must NEVER be inserted.
-- 3. To prevent duplicate observations of unchanged prices on the same day while
--    preserving genuine intraday price changes (e.g. flash sales), the PHP ingestion
--    service must compute a deterministic SHA-256 hash:
--      observation_hash = hash('sha256', "$product_id:$platform:$observed_price:" . date('Y-m-d', strtotime($observed_at)))
--    and execute the insert using `INSERT IGNORE` or checking for existence.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `marketplace_price_history` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Unique observation identifier',
  `product_id` VARCHAR(50) NOT NULL COMMENT 'References products.id (exact type match: VARCHAR(50))',
  `platform` ENUM('amazon', 'flipkart') NOT NULL COMMENT 'Marketplace platform: amazon or flipkart',
  `platform_item_id` VARCHAR(100) DEFAULT NULL COMMENT 'Marketplace identifier: ASIN for Amazon, FSN/PID for Flipkart',
  `observed_price` INT(11) NOT NULL COMMENT 'Genuine collected selling price in INR (integer rupees)',
  `original_price` INT(11) DEFAULT NULL COMMENT 'List price / MRP if available from marketplace',
  `discount_percent` VARCHAR(20) DEFAULT NULL COMMENT 'Marketplace discount string (e.g. 15% off)',
  `in_stock` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Stock availability: 1 = In Stock, 0 = Out of Stock',
  `stock_status` VARCHAR(50) DEFAULT 'In Stock' COMMENT 'Human-readable stock status (In Stock, Out of Stock, etc.)',
  `seller_name` VARCHAR(150) DEFAULT NULL COMMENT 'Marketplace seller/merchant name (e.g. Appario Retail, RetailNet)',
  `product_url` TEXT DEFAULT NULL COMMENT 'Direct verified product page URL at time of observation',
  `observed_at` DATETIME NOT NULL COMMENT 'Exact wall-clock timestamp when marketplace price was observed',
  `observation_hash` VARCHAR(64) DEFAULT NULL COMMENT 'SHA-256 hash for idempotent duplicate prevention',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Audit timestamp when record was inserted',
  
  -- Primary Key
  PRIMARY KEY (`id`),
  
  -- Foreign Key Constraint (Referential integrity with catalog)
  -- ON DELETE RESTRICT: Historical price data is an immutable audit ledger.
  -- Deleting a catalog product is blocked if historical price records exist,
  -- preventing silent loss of historical market observations.
  -- Products should be retired via status/soft-delete rather than hard deletion.
  CONSTRAINT `fk_mph_product` 
    FOREIGN KEY (`product_id`) 
    REFERENCES `products` (`id`) 
    ON DELETE RESTRICT 
    ON UPDATE CASCADE,
    
  -- Constraint 1: Exact timestamp duplicate prevention
  -- Prevents race conditions or double-submits at the exact same observation timestamp.
  -- Serves as an efficient index for (product_id, platform, observed_at) queries.
  UNIQUE KEY `uniq_prod_platform_observed_at` (`product_id`, `platform`, `observed_at`),
  
  -- Constraint 2: Deterministic observation hash
  -- Enforces idempotency when populated by PHP ingestion service:
  -- hash('sha256', product_id:platform:observed_price:YYYY-MM-DD).
  -- Discards identical re-observations on the same date while allowing genuine price drops.
  UNIQUE KEY `uniq_observation_hash` (`observation_hash`),
  
  -- Indexing for High-Performance Historical Queries
  -- 1. Optimized for querying chronological price history of a product across all platforms
  KEY `idx_product_observed_at` (`product_id`, `observed_at`),
  
  -- 2. Optimized for administrative date scans and cleanup tasks
  KEY `idx_observed_at` (`observed_at`),
  
  -- 3. Optimized for item ID lookups (e.g. checking history by ASIN or Flipkart PID)
  KEY `idx_platform_item_id` (`platform_item_id`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Genuine platform-specific marketplace historical prices';
