CREATE TABLE IF NOT EXISTS smart_search_settings (
 id TINYINT UNSIGNED PRIMARY KEY,
 enabled TINYINT NOT NULL DEFAULT 1,
 duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60,
 radius_km TINYINT UNSIGNED NOT NULL DEFAULT 3,
 interval_minutes TINYINT UNSIGNED NOT NULL DEFAULT 1,
 checked_at BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO smart_search_settings (id) VALUES (1);

CREATE TABLE IF NOT EXISTS smart_searches (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NULL,
 active_user_id BIGINT UNSIGNED NULL,
 status ENUM('waiting','instant','found','cancelled','expired','no_match') NOT NULL,
 criteria JSON NOT NULL,
 latitude DOUBLE NULL,
 longitude DOUBLE NULL,
 created_at BIGINT UNSIGNED NOT NULL,
 expires_at BIGINT UNSIGNED NOT NULL,
 finished_at BIGINT UNSIGNED NULL,
 result JSON NULL,
 campaign_id BIGINT UNSIGNED NULL,
 UNIQUE KEY smart_active_user (active_user_id),
 KEY smart_expiry (status,expires_at),
 KEY smart_user_history (user_id,id),
 KEY smart_campaign (campaign_id),
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS smart_search_rates (
 bucket BINARY(32) NOT NULL,
 window_start BIGINT UNSIGNED NOT NULL,
 hits SMALLINT UNSIGNED NOT NULL,
 PRIMARY KEY (bucket,window_start),
 KEY smart_rate_expiry (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
