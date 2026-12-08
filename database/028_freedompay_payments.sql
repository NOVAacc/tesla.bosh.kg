CREATE TABLE IF NOT EXISTS freedompay_payments (
  id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  owner_id BIGINT UNSIGNED NULL,
  amount_minor INT UNSIGNED NOT NULL,
  currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status ENUM('creating','pending','uncertain','failed','paid') NOT NULL DEFAULT 'creating',
  provider_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  checkout_url VARCHAR(2048) NULL,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  paid_at DATETIME NULL,
  UNIQUE KEY freedompay_provider (provider_id),
  KEY freedompay_owner (owner_id, created_at),
  CONSTRAINT freedompay_owner_fk FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
