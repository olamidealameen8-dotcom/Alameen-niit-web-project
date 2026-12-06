-- ============================================================================
-- TradeFlow v2 — Phase 1 Core Multi-Tenant Migration (MySQL 8 / MariaDB 10.4+)
-- Runs inside your existing TradeFlow database (trade_flow_db / niitwebd_tradeflow_db)
-- Zero table-name conflicts with v1 (*_tab tables remain untouched).
--
-- Non-Negotiable Invariants Enforced:
-- 1. Zero Floating-Point Money: All monetary values use BIGINT minor units (kobo)
-- 2. Strict Tenant Isolation: Tenant-owned tables carry store_id CHAR(36) NOT NULL
--    with composite indexes starting with (store_id, ...)
-- 3. Immutable JSON snapshots & audit trail tables
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1. Identity & Tenancy
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `users` (
  `id` CHAR(36) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `full_name` VARCHAR(160) NOT NULL,
  `phone` VARCHAR(40) NULL DEFAULT NULL,
  `email_verified_at` DATETIME(3) NULL DEFAULT NULL,
  `avatar_url` VARCHAR(512) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `stores` (
  `id` CHAR(36) NOT NULL,
  `owner_id` CHAR(36) NOT NULL,
  `slug` VARCHAR(80) NOT NULL,
  `name` VARCHAR(160) NOT NULL,
  `currency_code` CHAR(3) NOT NULL DEFAULT 'NGN',
  `is_website_active` TINYINT(1) NOT NULL DEFAULT 1,
  `onboarding_steps` LONGTEXT NOT NULL COMMENT 'JSON 5-step onboarding status',
  `quick_actions` LONGTEXT NOT NULL COMMENT 'JSON ordered quick actions keys',
  `fee_split_policy` LONGTEXT NOT NULL COMMENT 'JSON {mode, custom_pct}',
  `plan_tier` ENUM('free', 'pro', 'elite') NOT NULL DEFAULT 'free',
  `referred_by_store_id` CHAR(36) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stores_slug` (`slug`),
  KEY `idx_stores_owner` (`owner_id`),
  CONSTRAINT `fk_stores_owner` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_members` (
  `store_id` CHAR(36) NOT NULL,
  `user_id` CHAR(36) NOT NULL,
  `role` ENUM('owner', 'admin', 'staff') NOT NULL DEFAULT 'staff',
  `permissions` LONGTEXT NOT NULL COMMENT 'JSON RBAC permissions map',
  `status` ENUM('active', 'invited', 'suspended') NOT NULL DEFAULT 'active',
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`store_id`, `user_id`),
  KEY `idx_store_members_user` (`user_id`),
  CONSTRAINT `fk_store_members_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_store_members_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_subscriptions` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `plan_tier` ENUM('free', 'pro', 'elite') NOT NULL DEFAULT 'free',
  `status` ENUM('active', 'past_due', 'cancelled', 'expired') NOT NULL DEFAULT 'active',
  `gateway_provider` VARCHAR(40) NULL DEFAULT NULL,
  `gateway_ref` VARCHAR(120) NULL DEFAULT NULL,
  `current_period_start` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `current_period_end` DATETIME(3) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_subscriptions_store_status` (`store_id`, `status`),
  CONSTRAINT `fk_subscriptions_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_boosts` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `boost_key` VARCHAR(64) NOT NULL,
  `status` ENUM('active', 'inactive', 'expired') NOT NULL DEFAULT 'active',
  `activated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `expires_at` DATETIME(3) NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_store_boost` (`store_id`, `boost_key`),
  KEY `idx_store_boosts_store_status` (`store_id`, `status`),
  CONSTRAINT `fk_store_boosts_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_domains` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `domain` VARCHAR(191) NOT NULL,
  `is_primary` TINYINT(1) NOT NULL DEFAULT 0,
  `verify_token` VARCHAR(120) NOT NULL,
  `ssl_status` ENUM('pending', 'verified', 'active', 'failed') NOT NULL DEFAULT 'pending',
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_store_domains_domain` (`domain`),
  KEY `idx_store_domains_store` (`store_id`, `is_primary`),
  CONSTRAINT `fk_store_domains_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. Catalog & Storefront Engine
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `categories` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `slug` VARCHAR(120) NOT NULL,
  `image_url` VARCHAR(512) NULL DEFAULT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_categories_store_slug` (`store_id`, `slug`),
  KEY `idx_categories_store_sort` (`store_id`, `sort_order`),
  CONSTRAINT `fk_categories_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `products` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `category_id` CHAR(36) NULL DEFAULT NULL,
  `product_type` ENUM('physical', 'digital') NOT NULL DEFAULT 'physical',
  `status` ENUM('draft', 'active', 'archived') NOT NULL DEFAULT 'draft',
  `name` VARCHAR(200) NOT NULL,
  `slug` VARCHAR(200) NOT NULL,
  `description_html` LONGTEXT NULL,
  `base_price_minor` BIGINT NOT NULL DEFAULT 0 COMMENT 'Minor units (kobo)',
  `compare_at_minor` BIGINT NULL DEFAULT NULL COMMENT 'Minor units (kobo)',
  `digital_file_key` VARCHAR(512) NULL DEFAULT NULL,
  `custom_fields_schema` LONGTEXT NULL COMMENT 'JSON custom buyer inputs (e.g. tailoring)',
  `dimensions_json` LONGTEXT NULL COMMENT 'JSON {weight_kg, length_cm, width_cm, height_cm}',
  `seo_json` LONGTEXT NULL COMMENT 'JSON {title, description, keywords}',
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_products_store_slug` (`store_id`, `slug`),
  KEY `idx_products_store_status` (`store_id`, `status`, `created_at`),
  KEY `idx_products_store_category` (`store_id`, `category_id`),
  CONSTRAINT `fk_products_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_products_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_variants` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `product_id` CHAR(36) NOT NULL,
  `sku` VARCHAR(80) NOT NULL,
  `options_json` LONGTEXT NOT NULL COMMENT 'JSON e.g. {"Size":"L","Color":"Black"}',
  `price_minor` BIGINT NOT NULL DEFAULT 0 COMMENT 'Minor units (kobo)',
  `stock_qty` INT NOT NULL DEFAULT 0,
  `reserved_qty` INT NOT NULL DEFAULT 0,
  `is_default` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_variants_store_sku` (`store_id`, `sku`),
  KEY `idx_variants_store_product` (`store_id`, `product_id`),
  CONSTRAINT `fk_variants_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_variants_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_media` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `product_id` CHAR(36) NULL DEFAULT NULL,
  `object_key` VARCHAR(512) NOT NULL,
  `url` VARCHAR(512) NOT NULL,
  `mime_type` VARCHAR(100) NOT NULL,
  `size_bytes` BIGINT NOT NULL DEFAULT 0,
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_media_store_product` (`store_id`, `product_id`, `sort_order`),
  CONSTRAINT `fk_media_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_media_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `storefront_configs` (
  `store_id` CHAR(36) NOT NULL,
  `draft_config` LONGTEXT NOT NULL COMMENT 'JSON theme preset, palette, fonts, layout, feature flags',
  `published_config` LONGTEXT NULL COMMENT 'JSON live published theme snapshot',
  `published_version` INT NOT NULL DEFAULT 0,
  `about_page_html` LONGTEXT NULL,
  `social_links` LONGTEXT NULL COMMENT 'JSON social handles',
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`store_id`),
  CONSTRAINT `fk_storefront_configs_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `storefront_releases` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `version` INT NOT NULL,
  `config_snapshot` LONGTEXT NOT NULL,
  `published_by` CHAR(36) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_storefront_release_ver` (`store_id`, `version`),
  KEY `idx_releases_store_created` (`store_id`, `created_at`),
  CONSTRAINT `fk_releases_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Notifications, Audit Trail & Idempotency Foundation
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `store_notifications` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `type` VARCHAR(48) NOT NULL,
  `category` ENUM('orders', 'stock', 'users', 'support', 'system') NOT NULL DEFAULT 'system',
  `title` VARCHAR(200) NOT NULL,
  `message` TEXT NOT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `action_url` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_notifications_store_read` (`store_id`, `is_read`, `created_at`),
  CONSTRAINT `fk_notifications_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `actor_user_id` CHAR(36) NULL DEFAULT NULL,
  `action` VARCHAR(100) NOT NULL,
  `target_type` VARCHAR(60) NULL DEFAULT NULL,
  `target_id` VARCHAR(64) NULL DEFAULT NULL,
  `metadata_json` LONGTEXT NULL,
  `ip_address` VARCHAR(45) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_audit_store_created` (`store_id`, `created_at`),
  CONSTRAINT `fk_audit_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `idempotency_keys` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `idempotency_key` VARCHAR(128) NOT NULL,
  `route` VARCHAR(191) NOT NULL,
  `request_hash` CHAR(64) NOT NULL,
  `response_status` INT NOT NULL,
  `response_body` LONGTEXT NOT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_idempotency_store_key` (`store_id`, `idempotency_key`),
  CONSTRAINT `fk_idempotency_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
