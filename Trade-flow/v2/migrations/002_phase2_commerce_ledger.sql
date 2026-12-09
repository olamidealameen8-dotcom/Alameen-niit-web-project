-- ============================================================================
-- TradeFlow v2 — Phase 2 Migration: Catalog Shipping, Checkout, Orders,
-- Double-Entry Financial Ledger, Webhooks & NUBAN Payouts
-- Compatible with MySQL 8 / MariaDB 10.4+ (cPanel & XAMPP)
--
-- Non-Negotiable Invariants:
-- 1. All money columns use BIGINT minor units (kobo)
-- 2. Every tenant table has store_id CHAR(36) NOT NULL + composite (store_id, ...) index
-- 3. Double-entry ledger_entries is append-only; balances are never stored mutably
-- 4. Unique idempotency & (provider, event_id) replay-proof constraints
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1. Store Payment Settings & Customers CRM
-- ----------------------------------------------------------------------------

ALTER TABLE `stores`
  ADD COLUMN `payment_channels` LONGTEXT NULL COMMENT 'JSON {paystack, manual_bank_transfer, cod, bank_details}' AFTER `fee_split_policy`;

CREATE TABLE IF NOT EXISTS `customers` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `phone` VARCHAR(40) NULL DEFAULT NULL,
  `name` VARCHAR(160) NOT NULL,
  `total_spent_minor` BIGINT NOT NULL DEFAULT 0 COMMENT 'Minor units (kobo)',
  `orders_count` INT NOT NULL DEFAULT 0,
  `last_order_at` DATETIME(3) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_customers_store_email` (`store_id`, `email`),
  KEY `idx_customers_store_spent` (`store_id`, `total_spent_minor`),
  CONSTRAINT `fk_customers_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. Shipping Zones, Orders, Items & Manual Payment Proofs
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `shipping_zones` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `region_code` VARCHAR(40) NOT NULL,
  `rate_minor` BIGINT NOT NULL DEFAULT 0 COMMENT 'Flat rate in kobo',
  `is_pickup` TINYINT(1) NOT NULL DEFAULT 0,
  `pickup_instructions` TEXT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_shipping_zones_store_active` (`store_id`, `is_active`),
  CONSTRAINT `fk_shipping_zones_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `orders` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `customer_id` CHAR(36) NOT NULL,
  `order_number` VARCHAR(40) NOT NULL,
  `status` ENUM('awaiting_payment', 'proof_submitted', 'processing', 'shipped', 'delivered', 'cancelled', 'refunded') NOT NULL DEFAULT 'awaiting_payment',
  `payment_status` ENUM('unpaid', 'pending_review', 'paid', 'failed', 'refunded') NOT NULL DEFAULT 'unpaid',
  `payment_channel` ENUM('paystack', 'manual_transfer', 'cod') NOT NULL DEFAULT 'paystack',
  `subtotal_minor` BIGINT NOT NULL DEFAULT 0,
  `shipping_minor` BIGINT NOT NULL DEFAULT 0,
  `discount_minor` BIGINT NOT NULL DEFAULT 0,
  `buyer_fee_minor` BIGINT NOT NULL DEFAULT 0,
  `merchant_fee_minor` BIGINT NOT NULL DEFAULT 0,
  `total_paid_minor` BIGINT NOT NULL DEFAULT 0,
  `merchant_net_minor` BIGINT NOT NULL DEFAULT 0,
  `shipping_zone_id` CHAR(36) NULL DEFAULT NULL,
  `shipping_address` LONGTEXT NULL COMMENT 'JSON shipping address & receiver phone',
  `custom_inputs` LONGTEXT NULL COMMENT 'JSON checkout/order custom inputs',
  `gateway_reference` VARCHAR(120) NULL DEFAULT NULL,
  `reserved_until` DATETIME(3) NULL DEFAULT NULL,
  `paid_at` DATETIME(3) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_orders_store_number` (`store_id`, `order_number`),
  UNIQUE KEY `uq_orders_gateway_ref` (`gateway_reference`),
  KEY `idx_orders_store_status` (`store_id`, `status`, `created_at`),
  KEY `idx_orders_store_customer` (`store_id`, `customer_id`),
  KEY `idx_orders_reserved_expiry` (`status`, `reserved_until`),
  CONSTRAINT `fk_orders_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_orders_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `order_items` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `order_id` CHAR(36) NOT NULL,
  `product_id` CHAR(36) NOT NULL,
  `variant_id` CHAR(36) NOT NULL,
  `product_name` VARCHAR(200) NOT NULL,
  `sku` VARCHAR(80) NOT NULL,
  `product_type` ENUM('physical', 'digital') NOT NULL DEFAULT 'physical',
  `quantity` INT NOT NULL,
  `unit_price_minor` BIGINT NOT NULL,
  `line_total_minor` BIGINT NOT NULL,
  `custom_inputs` LONGTEXT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_order_items_store_order` (`store_id`, `order_id`),
  CONSTRAINT `fk_order_items_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_order_items_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `manual_payment_proofs` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `order_id` CHAR(36) NOT NULL,
  `file_key` VARCHAR(512) NOT NULL,
  `file_url` VARCHAR(512) NOT NULL,
  `sender_name` VARCHAR(160) NULL DEFAULT NULL,
  `bank_name` VARCHAR(120) NULL DEFAULT NULL,
  `note` TEXT NULL,
  `status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  `rejection_reason` VARCHAR(255) NULL DEFAULT NULL,
  `reviewed_by` CHAR(36) NULL DEFAULT NULL,
  `reviewed_at` DATETIME(3) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_manual_proofs_store_order` (`store_id`, `order_id`, `status`),
  CONSTRAINT `fk_manual_proofs_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_manual_proofs_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Immutable Double-Entry Ledger & NUBAN Payouts
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `ledger_accounts` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NULL DEFAULT NULL COMMENT 'NULL for platform accounts',
  `account_code` VARCHAR(128) NOT NULL COMMENT 'Deterministic unique key e.g. store:<id>:merchant_available:NGN',
  `account_type` ENUM('merchant_pending', 'merchant_available', 'merchant_payout_hold', 'platform_gateway_clearing', 'platform_fee_revenue') NOT NULL,
  `currency_code` CHAR(3) NOT NULL DEFAULT 'NGN',
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ledger_account_code` (`account_code`),
  KEY `idx_ledger_accounts_store` (`store_id`, `account_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ledger_entries` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NULL DEFAULT NULL,
  `journal_id` CHAR(36) NOT NULL,
  `account_id` CHAR(36) NOT NULL,
  `direction` ENUM('debit', 'credit') NOT NULL,
  `amount_minor` BIGINT NOT NULL,
  `ref_type` VARCHAR(48) NOT NULL,
  `ref_id` VARCHAR(64) NOT NULL,
  `description` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_ledger_entries_store_created` (`store_id`, `created_at`),
  KEY `idx_ledger_entries_account` (`account_id`, `direction`),
  KEY `idx_ledger_entries_journal` (`journal_id`),
  CONSTRAINT `fk_ledger_entries_account` FOREIGN KEY (`account_id`) REFERENCES `ledger_accounts` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payout_accounts` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `nuban` CHAR(10) NOT NULL,
  `bank_code` VARCHAR(20) NOT NULL,
  `bank_name` VARCHAR(120) NOT NULL,
  `account_name` VARCHAR(160) NOT NULL,
  `recipient_code` VARCHAR(120) NULL DEFAULT NULL,
  `is_primary` TINYINT(1) NOT NULL DEFAULT 1,
  `verified_at` DATETIME(3) NOT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payout_store_nuban` (`store_id`, `nuban`, `bank_code`),
  KEY `idx_payout_accounts_store` (`store_id`, `is_primary`),
  CONSTRAINT `fk_payout_accounts_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payout_requests` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `payout_account_id` CHAR(36) NOT NULL,
  `amount_minor` BIGINT NOT NULL,
  `status` ENUM('requested', 'processing', 'settled', 'failed') NOT NULL DEFAULT 'requested',
  `idempotency_key` VARCHAR(128) NOT NULL,
  `provider_ref` VARCHAR(120) NULL DEFAULT NULL,
  `failure_reason` VARCHAR(255) NULL DEFAULT NULL,
  `settled_at` DATETIME(3) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payout_req_idempotency` (`store_id`, `idempotency_key`),
  KEY `idx_payout_req_store_status` (`store_id`, `status`, `created_at`),
  CONSTRAINT `fk_payout_req_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_payout_req_account` FOREIGN KEY (`payout_account_id`) REFERENCES `payout_accounts` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. Replay-Proof Webhook Deduplication
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `webhook_events` (
  `id` CHAR(36) NOT NULL,
  `provider` VARCHAR(40) NOT NULL,
  `event_id` VARCHAR(128) NOT NULL,
  `event_type` VARCHAR(80) NOT NULL,
  `payload_json` LONGTEXT NOT NULL,
  `status` ENUM('processed', 'ignored', 'failed') NOT NULL DEFAULT 'processed',
  `processed_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_webhook_provider_event` (`provider`, `event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
