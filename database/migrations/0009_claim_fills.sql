-- 旧様式（会社の「交通費集計」）に欄が無い項目を、事務が入れた値（人×店×週）。item は days / role / move
CREATE TABLE claim_fills (
  person_id INT UNSIGNED NOT NULL,
  store VARCHAR(120) NOT NULL,
  week_key VARCHAR(20) NOT NULL,
  item VARCHAR(10) NOT NULL,
  value VARCHAR(100) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (person_id, store, week_key, item)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
