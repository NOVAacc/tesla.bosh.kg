CREATE TABLE IF NOT EXISTS ios_analytics_sessions (
  day DATE NOT NULL,
  installation_hash BINARY(32) NOT NULL,
  session_hash BINARY(32) NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  model VARCHAR(40) NOT NULL,
  os_version VARCHAR(24) NOT NULL,
  app_version VARCHAR(24) NOT NULL,
  smart_search BOOLEAN NOT NULL DEFAULT FALSE,
  push_allowed BOOLEAN NULL,
  PRIMARY KEY (day, installation_hash, session_hash),
  KEY (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ios_store_downloads (
  day DATE NOT NULL PRIMARY KEY,
  processing_day DATE NOT NULL,
  territories JSON NOT NULL,
  imported_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
