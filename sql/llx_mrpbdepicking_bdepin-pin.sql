CREATE TABLE IF NOT EXISTS llx_mrpbdepicking_bdepin (
	rowid int AUTO_INCREMENT PRIMARY KEY,
	entity int NOT NULL,
	fk_user int NOT NULL,
	pin_code varchar(6) NOT NULL,
	UNIQUE KEY uk_mrpbdepicking_bdepin_user (fk_user),
	UNIQUE KEY uk_mrpbdepicking_bdepin_code (pin_code),
	FOREIGN KEY (fk_user) REFERENCES llx_user (rowid) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
