ALTER TABLE connector_alerts
 MODIFY network ENUM('spark','charge24','weway','evion','tazatok','redpay') NOT NULL;
ALTER TABLE connector_live_activities
 MODIFY network ENUM('spark','charge24','weway','evion','tazatok','redpay') NOT NULL;
