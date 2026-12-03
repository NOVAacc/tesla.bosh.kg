ALTER TABLE user_notifications
  ADD COLUMN dismissed_at TIMESTAMP NULL DEFAULT NULL,
  ADD INDEX user_visible_history (user_id, dismissed_at, id);
