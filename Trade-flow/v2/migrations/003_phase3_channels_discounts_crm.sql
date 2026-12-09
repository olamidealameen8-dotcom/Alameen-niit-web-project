-- ============================================================================
-- TradeFlow v2 — Phase 3 Migration: Payment Links, Partial-Deposit Invoices,
-- Discounts, Product Reviews, Referrals & Referral Code on Stores
-- Compatible with MySQL 8 / MariaDB 10.4+ (cPanel & XAMPP)
-- ============================================================================

ALTER TABLE `stores`
  ADD COLUMN `referral_code` VARCHAR(40) NULL DEFAULT NULL AFTER `referred_by_store_id`,
  ADD UNIQUE KEY `uq_stores_referral_code` (`referral_code`);

-- ----------------------------------------------------------------------------
-- 1. Payment Links (/pay/:slug)
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `payment_links` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `slug` VARCHAR(80) NOT NULL,
  `title` VARCHAR(160) NOT NULL,
  `description` TEXT NULL,
  `mode` ENUM('generic', 'product') NOT NULL DEFAULT 'generic',
  `product_id` CHAR(36) NULL DEFAULT NULL,
  `amount_type` ENUM('fixed', 'customer_decides') NOT NULL DEFAULT 'fixed',
  `amount_minor` BIGINT NOT NULL DEFAULT 0 COMMENT 'Minor units (kobo)',
  `collect_shipping` TINYINT(1) NOT NULL DEFAULT 0,
  `redirect_url` VARCHAR(512) NULL DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payment_links_slug` (`slug`),
  KEY `idx_payment_links_store_active` (`store_id`, `is_active`),
  CONSTRAINT `fk_payment_links_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. Invoices & Partial Deposits
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `invoices` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `customer_id` CHAR(36) NOT NULL,
  `invoice_number` VARCHAR(40) NOT NULL,
  `title` VARCHAR(160) NULL DEFAULT NULL,
  `status` ENUM('draft', 'sent', 'viewed', 'partially_paid', 'paid', 'overdue') NOT NULL DEFAULT 'draft',
  `allow_partial_payment` TINYINT(1) NOT NULL DEFAULT 0,
  `items_json` LONGTEXT NOT NULL,
  `subtotal_minor` BIGINT NOT NULL DEFAULT 0,
  `amount_due_minor` BIGINT NOT NULL DEFAULT 0,
  `amount_paid_minor` BIGINT NOT NULL DEFAULT 0,
  `due_date` DATETIME(3) NULL DEFAULT NULL,
  `sent_at` DATETIME(3) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invoices_store_number` (`store_id`, `invoice_number`),
  KEY `idx_invoices_store_status` (`store_id`, `status`, `due_date`),
  CONSTRAINT `fk_invoices_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_invoices_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `invoice_payments` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `invoice_id` CHAR(36) NOT NULL,
  `amount_minor` BIGINT NOT NULL,
  `buyer_fee_minor` BIGINT NOT NULL DEFAULT 0,
  `merchant_fee_minor` BIGINT NOT NULL DEFAULT 0,
  `total_paid_minor` BIGINT NOT NULL DEFAULT 0,
  `merchant_net_minor` BIGINT NOT NULL DEFAULT 0,
  `gateway_reference` VARCHAR(120) NOT NULL,
  `payment_channel` VARCHAR(40) NOT NULL DEFAULT 'paystack',
  `status` ENUM('pending', 'paid', 'failed') NOT NULL DEFAULT 'pending',
  `paid_at` DATETIME(3) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invoice_payments_ref` (`gateway_reference`),
  KEY `idx_invoice_payments_store_inv` (`store_id`, `invoice_id`),
  CONSTRAINT `fk_invoice_payments_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_invoice_payments_inv` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Discounts & Redemptions
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `discounts` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `mode` ENUM('voucher', 'automatic') NOT NULL DEFAULT 'voucher',
  `code` VARCHAR(64) NULL DEFAULT NULL,
  `title` VARCHAR(160) NOT NULL,
  `type` ENUM('percent', 'fixed', 'free_shipping') NOT NULL DEFAULT 'percent',
  `value` BIGINT NOT NULL DEFAULT 0 COMMENT 'Percent (1-100) or Fixed minor kobo',
  `min_spend_minor` BIGINT NOT NULL DEFAULT 0,
  `max_uses` INT NULL DEFAULT NULL,
  `uses_count` INT NOT NULL DEFAULT 0,
  `scope_json` LONGTEXT NULL,
  `starts_at` DATETIME(3) NULL DEFAULT NULL,
  `ends_at` DATETIME(3) NULL DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_discounts_store_code` (`store_id`, `code`),
  KEY `idx_discounts_store_mode` (`store_id`, `mode`, `is_active`),
  CONSTRAINT `fk_discounts_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `discount_redemptions` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `discount_id` CHAR(36) NOT NULL,
  `order_id` CHAR(36) NOT NULL,
  `customer_id` CHAR(36) NULL DEFAULT NULL,
  `discount_minor` BIGINT NOT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_redemptions_store_discount` (`store_id`, `discount_id`),
  CONSTRAINT `fk_redemptions_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_redemptions_discount` FOREIGN KEY (`discount_id`) REFERENCES `discounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. Product Reviews & Referrals
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `reviews` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `product_id` CHAR(36) NOT NULL,
  `customer_id` CHAR(36) NULL DEFAULT NULL,
  `reviewer_name` VARCHAR(120) NOT NULL,
  `rating` TINYINT NOT NULL,
  `comment` TEXT NULL,
  `moderation_status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_reviews_store_product` (`store_id`, `product_id`, `moderation_status`),
  CONSTRAINT `fk_reviews_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_reviews_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `referrals` (
  `id` CHAR(36) NOT NULL,
  `referrer_store_id` CHAR(36) NOT NULL,
  `referred_store_id` CHAR(36) NOT NULL,
  `referral_code` VARCHAR(40) NOT NULL,
  `commission_bps` INT NOT NULL DEFAULT 2000 COMMENT '2000 bps = 20%',
  `expires_at` DATETIME(3) NOT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_referrals_referred` (`referred_store_id`),
  KEY `idx_referrals_referrer` (`referrer_store_id`, `expires_at`),
  CONSTRAINT `fk_referrals_referrer` FOREIGN KEY (`referrer_store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_referrals_referred` FOREIGN KEY (`referred_store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
