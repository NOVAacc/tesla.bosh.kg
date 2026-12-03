CREATE TABLE IF NOT EXISTS connector_alerts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 target_key BINARY(32) NOT NULL,
 network ENUM('spark','charge24','weway','evion','tazatok') NOT NULL,
 station_id VARCHAR(1024) COLLATE utf8mb4_bin NOT NULL,
 connector_type VARCHAR(120) COLLATE utf8mb4_bin NOT NULL,
 created_at BIGINT UNSIGNED NOT NULL,
 expires_at BIGINT UNSIGNED NOT NULL,
 UNIQUE KEY connector_alert_target (user_id,target_key),
 KEY connector_alert_expiry (network,expires_at),
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
