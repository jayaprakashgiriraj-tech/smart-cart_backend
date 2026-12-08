-- ==============================================================================
-- SMART CART AI - ROLLBACK 002: DROP USER AUTH TOKENS TABLE
-- ==============================================================================

USE smart_cart;

-- Drop foreign key and table
DROP TABLE IF EXISTS `user_auth_tokens`;

-- Note: Dropping updated_at from price_tracking is optional and generally omitted
-- to avoid data loss, but can be done if strict rollback is needed:
-- ALTER TABLE price_tracking DROP COLUMN IF EXISTS updated_at;
