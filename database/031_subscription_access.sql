ALTER TABLE finik_payments
  ADD COLUMN access_paused TINYINT(1) NOT NULL DEFAULT 0;
