CREATE TABLE IF NOT EXISTS paid_service_settings (
  id TINYINT UNSIGNED PRIMARY KEY,
  public_visible TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB;

INSERT IGNORE INTO paid_service_settings (id) VALUES (1);
