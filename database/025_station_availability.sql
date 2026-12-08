CREATE TABLE IF NOT EXISTS station_availability_hourly (
  hour_utc INT UNSIGNED NOT NULL,
  station_id VARBINARY(512) NOT NULL,
  connector_type VARBINARY(120) NOT NULL,
  observed_mask SMALLINT UNSIGNED NOT NULL,
  free_mask SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (hour_utc, station_id, connector_type)
) ENGINE=InnoDB;
