CREATE TABLE IF NOT EXISTS connector_live_activities (
 token VARCHAR(256) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 alert_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 network ENUM('spark','charge24','weway','evion','tazatok') NOT NULL,
 started_at BIGINT UNSIGNED NOT NULL,
 expires_at BIGINT UNSIGNED NOT NULL,
 end_at BIGINT UNSIGNED NOT NULL,
 outcome ENUM('expired','free','cancelled') NOT NULL DEFAULT 'expired',
 KEY connector_activity_alert (alert_id),
 KEY connector_activity_end (network,end_at),
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
