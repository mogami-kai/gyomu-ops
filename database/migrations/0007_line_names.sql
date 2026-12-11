CREATE TABLE line_names (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  msg_key CHAR(40) NOT NULL,
  posted_day DATE NOT NULL,
  posted_at CHAR(5) NOT NULL DEFAULT '',
  store VARCHAR(160) NOT NULL,
  store_key VARCHAR(160) NOT NULL,
  the_date DATE NOT NULL,
  raw_name VARCHAR(80) NOT NULL,
  kana VARCHAR(80) NOT NULL DEFAULT '',
  role VARCHAR(4) NOT NULL DEFAULT '',
  person_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY line_names_one (msg_key, store_key, the_date, raw_name),
  KEY line_names_day (the_date, store_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
