-- Owner edits are private until approved; the businesses row remains the published version.
CREATE TABLE IF NOT EXISTS business_revisions (
 business_id BIGINT UNSIGNED PRIMARY KEY,
 category_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(150) NOT NULL,
 description TEXT NULL,
 phone VARCHAR(40) NULL,
 whatsapp VARCHAR(40) NULL,
 instagram VARCHAR(100) NULL,
 address VARCHAR(255) NULL,
 latitude DECIMAL(10,7) NULL,
 longitude DECIMAL(10,7) NULL,
 status ENUM('pending','rejected') NOT NULL DEFAULT 'pending',
 review_token CHAR(32) NOT NULL,
 note VARCHAR(500) NULL,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE,
 FOREIGN KEY (category_id) REFERENCES business_categories(id),
 INDEX (status,business_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
