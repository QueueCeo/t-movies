-- CustomPlatform Plugin Schema (Idempotent, MariaDB & MySQL compatible)

CREATE TABLE IF NOT EXISTS `custom_platform_video_meta` (
    `videos_id` INT(11) NOT NULL,
    `translator_name` VARCHAR(80) DEFAULT NULL,
    `is_sample` TINYINT(1) NOT NULL DEFAULT 0,
    `is_featured_hero` TINYINT(1) NOT NULL DEFAULT 0,
    `top10_rank` INT(11) DEFAULT NULL,
    `intro_start_sec` INT(11) NOT NULL DEFAULT 0,
    `intro_end_sec` INT(11) NOT NULL DEFAULT 0,
    `access_tier` VARCHAR(20) NOT NULL DEFAULT 'subscriber',
    `is_hidden_takedown` TINYINT(1) NOT NULL DEFAULT 0,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`videos_id`),
    KEY `idx_cp_meta_sample` (`is_sample`),
    KEY `idx_cp_meta_hero` (`is_featured_hero`),
    KEY `idx_cp_meta_top10` (`top10_rank`),
    KEY `idx_cp_meta_takedown` (`is_hidden_takedown`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `custom_platform_user_subscriptions` (
    `users_id` INT(11) NOT NULL,
    `expires_at` DATETIME DEFAULT NULL,
    `notes` VARCHAR(255) DEFAULT NULL,
    `updated_by` INT(11) DEFAULT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`users_id`),
    KEY `idx_cp_sub_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `custom_platform_webhook_events` (
    `event_id` VARCHAR(128) NOT NULL,
    `event_type` VARCHAR(64) NOT NULL,
    `processed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`event_id`),
    KEY `idx_cp_webhook_processed` (`processed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
