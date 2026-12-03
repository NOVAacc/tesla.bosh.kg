CREATE TABLE IF NOT EXISTS fcm_push_devices (
 token VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 platform ENUM('web','android') NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 session_key CHAR(64) CHARACTER SET ascii NOT NULL,
 expires_at BIGINT UNSIGNED NOT NULL,
 KEY user_devices (user_id,expires_at),
 KEY platform_devices (platform,expires_at),
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS push_campaigns (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 request_key CHAR(32) CHARACTER SET ascii NOT NULL UNIQUE,
 title VARCHAR(120) NOT NULL,
 body VARCHAR(255) NOT NULL,
 platforms VARCHAR(24) CHARACTER SET ascii NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS push_campaign_deliveries (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 campaign_id BIGINT UNSIGNED NOT NULL,
 platform ENUM('ios','web','android') NOT NULL,
 token VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 status ENUM('queued','accepted','failed','skipped') NOT NULL DEFAULT 'queued',
 KEY delivery_queue (status,id),
 KEY campaign_status (campaign_id,status),
 FOREIGN KEY (campaign_id) REFERENCES push_campaigns(id) ON DELETE CASCADE,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
