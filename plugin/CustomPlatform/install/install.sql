-- CustomPlatform Plugin Schema (Idempotent, MariaDB & MySQL compatible)

CREATE TABLE IF NOT EXISTS `custom_platform_video_meta` (
    `videos_id` INT(11) NOT NULL,
    `translator_name` VARCHAR(80) DEFAULT NULL,
    `is_sample` TINYINT(1) NOT NULL DEFAULT 0,
    `is_featured_hero` TINYINT(1) NOT NULL DEFAULT 0,
    `top10_rank` INT(11) DEFAULT NULL,
    `intro_start_sec` INT(11) NOT NULL DEFAULT 0,
    `intro_end_sec` INT(11) NOT NULL DEFAULT 0,
    `access_tier` VARCHAR(20) NOT NULL DEFAULT 'premium',
    `is_hidden_takedown` TINYINT(1) NOT NULL DEFAULT 0,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`videos_id`),
    KEY `idx_cp_meta_sample` (`is_sample`),
    KEY `idx_cp_meta_hero` (`is_featured_hero`),
    KEY `idx_cp_meta_top10` (`top10_rank`),
    KEY `idx_cp_meta_takedown` (`is_hidden_takedown`),
    KEY `idx_cp_meta_takedown_hero_rank` (`is_hidden_takedown`, `is_featured_hero`, `top10_rank`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `custom_platform_user_subscriptions` (
    `users_id` INT(11) NOT NULL,
    `plan_code` VARCHAR(32) DEFAULT NULL,
    `max_devices` INT(11) NOT NULL DEFAULT 1,
    `status` VARCHAR(20) NOT NULL DEFAULT 'active',
    `expires_at` DATETIME DEFAULT NULL,
    `notes` VARCHAR(255) DEFAULT NULL,
    `updated_by` INT(11) DEFAULT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`users_id`),
    KEY `idx_cp_sub_expires` (`expires_at`),
    KEY `idx_cp_sub_status_expires` (`status`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `custom_platform_orders` (
    `tx_ref` VARCHAR(128) NOT NULL,
    `users_id` INT(11) NOT NULL,
    `plan_code` VARCHAR(32) NOT NULL,
    `expected_amount` INT(11) NOT NULL,
    `fee_amount` DECIMAL(12,2) DEFAULT NULL,
    `additional_fee` DECIMAL(12,2) DEFAULT NULL,
    `net_amount` DECIMAL(12,2) DEFAULT NULL,
    `currency` VARCHAR(8) NOT NULL DEFAULT 'RWF',
    `provider` VARCHAR(32) NOT NULL DEFAULT 'mulla',
    `provider_tx_id` VARCHAR(128) DEFAULT NULL,
    `provider_reference` VARCHAR(128) DEFAULT NULL,
    `checkout_id` VARCHAR(128) DEFAULT NULL,
    `idempotency_key` VARCHAR(64) DEFAULT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
    `expires_at` DATETIME DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `paid_at` DATETIME DEFAULT NULL,
    PRIMARY KEY (`tx_ref`),
    KEY `idx_cp_orders_user` (`users_id`, `created_at`),
    KEY `idx_cp_orders_status` (`status`),
    KEY `idx_cp_orders_provider_tx` (`provider_tx_id`),
    KEY `idx_cp_orders_provider_ref` (`provider_reference`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `custom_platform_webhook_events` (
    `event_id` VARCHAR(128) NOT NULL,
    `provider` VARCHAR(64) NOT NULL DEFAULT 'webhook',
    `event_type` VARCHAR(64) NOT NULL,
    `processed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`event_id`),
    KEY `idx_cp_webhook_processed` (`processed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `custom_platform_active_streams` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `users_id` INT(11) NOT NULL,
    `device_id` VARCHAR(64) NOT NULL,
    `device_label` VARCHAR(80) NOT NULL DEFAULT 'Web Browser',
    `videos_id` INT(11) NOT NULL DEFAULT 0,
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_seen` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cp_stream_user_device` (`users_id`, `device_id`),
    KEY `idx_cp_stream_user_seen` (`users_id`, `last_seen`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `custom_platform_offline_keys` (
    `users_id` INT(11) NOT NULL,
    `videos_id` INT(11) NOT NULL,
    `key_b64` VARCHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`users_id`, `videos_id`),
    KEY `idx_cp_offline_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `custom_platform_encode_jobs` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `videos_id` INT(11) NOT NULL,
    `filename` VARCHAR(120) NOT NULL,
    `source_path` VARCHAR(255) NOT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'queued',
    `error_msg` VARCHAR(255) DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `started_at` DATETIME DEFAULT NULL,
    `finished_at` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_cp_jobs_status_created` (`status`, `created_at`),
    KEY `idx_cp_jobs_video` (`videos_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
