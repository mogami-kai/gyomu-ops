CREATE TABLE line_reports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  import_id INT UNSIGNED NULL,
  msg_key CHAR(40) NOT NULL,
  posted_day DATE NOT NULL,
  posted_at CHAR(5) NOT NULL DEFAULT '',
  the_date DATE NOT NULL,
  written_date VARCHAR(10) NOT NULL DEFAULT '',
  store_raw VARCHAR(160) NOT NULL,
  names_raw VARCHAR(400) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY line_reports_msg (msg_key),
  KEY line_reports_day (the_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
