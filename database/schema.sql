CREATE DATABASE IF NOT EXISTS `katalog_match_api`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `katalog_match_api`;

CREATE TABLE IF NOT EXISTS `api_keys` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `api_key` VARCHAR(100) NOT NULL,
  `plan` ENUM('starter', 'growth', 'enterprise') NOT NULL DEFAULT 'growth',
  `monthly_quota` INT UNSIGNED NOT NULL DEFAULT 10000,
  `used_credits` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_api_key` (`api_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `master_products` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sku` VARCHAR(80) NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `description` TEXT NULL,
  `category` VARCHAR(80) NOT NULL DEFAULT 'genel',
  `brand` VARCHAR(100) NULL,
  `unit` VARCHAR(32) NOT NULL DEFAULT 'ADET',
  `reference_price` DECIMAL(14,2) NULL DEFAULT NULL,
  `currency` VARCHAR(8) NOT NULL DEFAULT 'TRY',
  `attributes_json` JSON NULL,
  `tokens_json` JSON NULL,
  `embedding_json` JSON NULL,
  `embedding_provider` VARCHAR(40) NULL DEFAULT NULL,
  `embedding_model` VARCHAR(80) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_sku` (`sku`),
  KEY `idx_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `supplier_items` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `supplier_name` VARCHAR(120) NOT NULL DEFAULT 'Genel Tedarikci',
  `supplier_sku` VARCHAR(100) NULL,
  `raw_title` VARCHAR(255) NOT NULL,
  `raw_description` TEXT NULL,
  `unit` VARCHAR(32) NULL,
  `price` DECIMAL(14,2) NULL DEFAULT NULL,
  `currency` VARCHAR(8) NOT NULL DEFAULT 'TRY',
  `attributes_json` JSON NULL,
  `matched_master_id` INT UNSIGNED NULL DEFAULT NULL,
  `match_confidence` DECIMAL(5,4) NULL DEFAULT NULL,
  `match_status` ENUM('pending', 'auto_matched', 'needs_review', 'confirmed', 'rejected', 'no_match') NOT NULL DEFAULT 'pending',
  `match_details_json` JSON NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`match_status`),
  KEY `idx_master` (`matched_master_id`),
  CONSTRAINT `fk_supplier_master` FOREIGN KEY (`matched_master_id`) REFERENCES `master_products` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `match_feedback` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `raw_text` VARCHAR(255) NOT NULL,
  `normalized_text` VARCHAR(255) NOT NULL,
  `master_product_id` INT UNSIGNED NOT NULL,
  `decision` ENUM('confirmed', 'rejected') NOT NULL,
  `supplier_name` VARCHAR(120) NULL,
  `notes` VARCHAR(255) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_norm_text` (`normalized_text`),
  KEY `idx_fb_master` (`master_product_id`),
  CONSTRAINT `fk_feedback_master` FOREIGN KEY (`master_product_id`) REFERENCES `master_products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_usage_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `api_key_id` INT UNSIGNED NULL,
  `endpoint` VARCHAR(120) NOT NULL,
  `method` VARCHAR(10) NOT NULL,
  `mode` VARCHAR(20) NOT NULL DEFAULT 'local',
  `items_count` INT UNSIGNED NOT NULL DEFAULT 1,
  `credits_used` INT UNSIGNED NOT NULL DEFAULT 1,
  `latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `status_code` SMALLINT UNSIGNED NOT NULL DEFAULT 200,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_usage_key` (`api_key_id`),
  KEY `idx_usage_created` (`created_at`),
  CONSTRAINT `fk_usage_key` FOREIGN KEY (`api_key_id`) REFERENCES `api_keys` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `settings` (
  `setting_key` VARCHAR(80) NOT NULL,
  `setting_value` TEXT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `embedding_cache` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `text_hash` CHAR(64) NOT NULL,
  `normalized_text` VARCHAR(255) NOT NULL,
  `provider` VARCHAR(40) NOT NULL DEFAULT 'local_hash',
  `model` VARCHAR(80) NOT NULL DEFAULT 'hash-v1-128d',
  `dimensions` SMALLINT UNSIGNED NOT NULL DEFAULT 128,
  `vector_json` JSON NOT NULL,
  `hit_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_hit_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_embed_key` (`text_hash`, `provider`, `model`),
  KEY `idx_embed_provider` (`provider`, `model`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `webhooks` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `url` VARCHAR(500) NOT NULL,
  `secret` VARCHAR(120) NOT NULL,
  `events_json` JSON NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `webhook_deliveries` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `webhook_id` INT UNSIGNED NOT NULL,
  `event_name` VARCHAR(64) NOT NULL,
  `payload_json` JSON NOT NULL,
  `signature` VARCHAR(128) NOT NULL,
  `http_status` SMALLINT UNSIGNED NULL DEFAULT NULL,
  `response_body` TEXT NULL,
  `latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `success` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_wh_deliv` (`webhook_id`, `created_at`),
  CONSTRAINT `fk_delivery_webhook` FOREIGN KEY (`webhook_id`) REFERENCES `webhooks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
