-- ============================================================================
-- TradeFlow v2 — Phase 4 Migration: Custom Domains, Funnel Analytics Rollups,
-- Email Campaigns, Credit Wallets, Abandoned Cart Recovery & AI Insights Cache
-- Compatible with MySQL 8 / MariaDB 10.4+ (cPanel & XAMPP)
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1. Raw Storefront Funnel Events & Daily Rollup Metrics
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `store_events` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `session_id` VARCHAR(120) NOT NULL,
  `customer_email` VARCHAR(191) NULL DEFAULT NULL,
  `event_type` ENUM('page_view', 'add_to_cart', 'checkout_started', 'order_paid', 'search') NOT NULL,
  `path` VARCHAR(255) NULL DEFAULT NULL,
  `referrer` VARCHAR(255) NULL DEFAULT NULL,
  `search_query` VARCHAR(160) NULL DEFAULT NULL,
  `cart_payload` LONGTEXT NULL,
  `metadata_json` LONGTEXT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_store_events_store_type_created` (`store_id`, `event_type`, `created_at`),
  KEY `idx_store_events_session` (`store_id`, `session_id`),
  CONSTRAINT `fk_store_events_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `daily_store_metrics` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `metric_date` DATE NOT NULL,
  `page_views` INT NOT NULL DEFAULT 0,
  `add_to_cart` INT NOT NULL DEFAULT 0,
  `checkout_started` INT NOT NULL DEFAULT 0,
  `orders_paid` INT NOT NULL DEFAULT 0,
  `revenue_minor` BIGINT NOT NULL DEFAULT 0,
  `top_searches_json` LONGTEXT NULL,
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_daily_metrics_store_date` (`store_id`, `metric_date`),
  CONSTRAINT `fk_daily_metrics_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. Email Campaigns, Credit Wallets & Abandoned Cart Recovery
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `store_credit_wallets` (
  `store_id` CHAR(36) NOT NULL,
  `email_credits` INT NOT NULL DEFAULT 50,
  `ai_calls_today` INT NOT NULL DEFAULT 0,
  `ai_last_reset_date` DATE NULL DEFAULT NULL,
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`store_id`),
  CONSTRAINT `fk_credit_wallets_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_campaigns` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `title` VARCHAR(160) NOT NULL,
  `subject` VARCHAR(200) NOT NULL,
  `body_html` LONGTEXT NOT NULL,
  `segment_rules_json` LONGTEXT NULL,
  `recipient_count` INT NOT NULL DEFAULT 0,
  `credits_cost` INT NOT NULL DEFAULT 0,
  `status` ENUM('draft', 'queued', 'sent', 'failed') NOT NULL DEFAULT 'draft',
  `sent_at` DATETIME(3) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `idx_email_campaigns_store_created` (`store_id`, `created_at`),
  CONSTRAINT `fk_email_campaigns_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `abandoned_cart_notifications` (
  `id` CHAR(36) NOT NULL,
  `store_id` CHAR(36) NOT NULL,
  `session_id` VARCHAR(120) NOT NULL,
  `customer_email` VARCHAR(191) NOT NULL,
  `stage` ENUM('1h', '24h') NOT NULL DEFAULT '1h',
  `restore_token` VARCHAR(120) NOT NULL,
  `sent_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_abandoned_store_session_stage` (`store_id`, `session_id`, `stage`),
  CONSTRAINT `fk_abandoned_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Embedded AI Insights Cache (24h TTL)
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `ai_insights_cache` (
  `store_id` CHAR(36) NOT NULL,
  `insights_json` LONGTEXT NOT NULL,
  `generated_at` DATETIME(3) NOT NULL,
  `expires_at` DATETIME(3) NOT NULL,
  PRIMARY KEY (`store_id`),
  CONSTRAINT `fk_ai_insights_store` FOREIGN KEY (`store_id`) REFERENCES `stores` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
