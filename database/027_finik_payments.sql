CREATE TABLE IF NOT EXISTS finik_payments (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  owner_id BIGINT UNSIGNED NOT NULL,
  environment ENUM('beta') NOT NULL,
  item_type ENUM('test','service','tariff') NOT NULL,
  item_ref VARCHAR(100) NOT NULL,
  item_name VARCHAR(160) NOT NULL,
  amount_minor INT UNSIGNED NOT NULL,
  currency CHAR(3) CHARACTER SET ascii NOT NULL DEFAULT 'KGS',
  account_id CHAR(36) CHARACTER SET ascii NOT NULL,
  status ENUM('creating','awaiting','uncertain','paid') NOT NULL DEFAULT 'creating',
  checkout_url VARCHAR(2048) NULL,
  operation_id VARCHAR(180) CHARACTER SET ascii COLLATE ascii_bin NULL,
  expires_at DATETIME NOT NULL,
  paid_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY finik_operation (environment, operation_id),
  KEY finik_owner (owner_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS finik_payment_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payment_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_name VARCHAR(40) CHARACTER SET ascii NOT NULL,
  http_status SMALLINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY finik_events_payment (payment_id, id),
  CONSTRAINT finik_events_fk FOREIGN KEY (payment_id) REFERENCES finik_payments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
