CREATE TABLE IF NOT EXISTS ev_account_news (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  category ENUM('app', 'tesla', 'ev') NOT NULL,
  news_date DATE NOT NULL,
  title VARCHAR(180) NOT NULL,
  body TEXT NOT NULL,
  PRIMARY KEY (id),
  KEY news_order (news_date, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
