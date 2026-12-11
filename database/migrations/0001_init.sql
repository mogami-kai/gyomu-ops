-- 人財台帳：1人1行。全部の機能はここの id に結ぶ
CREATE TABLE people (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  name_key VARCHAR(100) NOT NULL,
  kana VARCHAR(100) NOT NULL DEFAULT '',
  company VARCHAR(100) NOT NULL DEFAULT 'TRENDLINKS',
  work_style VARCHAR(20) NOT NULL DEFAULT '',
  origin_station VARCHAR(100) NOT NULL DEFAULT '',
  phone VARCHAR(40) NOT NULL DEFAULT '',
  active TINYINT(1) NOT NULL DEFAULT 1,
  note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY people_name_key (name_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- 結ぶ①：メール（1人にいくつでも）
CREATE TABLE person_emails (
  email VARCHAR(190) NOT NULL PRIMARY KEY,
  person_id INT UNSIGNED NOT NULL,
  source VARCHAR(40) NOT NULL DEFAULT '',
  verified TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY person_emails_person (person_id),
  CONSTRAINT person_emails_person FOREIGN KEY (person_id) REFERENCES people (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- 結ぶ②：前に手で結んだ表記（空白を除いた形で持つ）
CREATE TABLE person_aliases (
  alias_key VARCHAR(100) NOT NULL PRIMARY KEY,
  person_id INT UNSIGNED NOT NULL,
  raw VARCHAR(100) NOT NULL,
  source VARCHAR(40) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY person_aliases_person (person_id),
  CONSTRAINT person_aliases_person FOREIGN KEY (person_id) REFERENCES people (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- フォームの答え（回答の表から Apps Script が送る）。同じ答えは何度届いても1件
CREATE TABLE form_responses (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  form VARCHAR(20) NOT NULL,
  response_id VARCHAR(200) NOT NULL,
  email VARCHAR(190) NOT NULL DEFAULT '',
  raw_name VARCHAR(100) NOT NULL DEFAULT '',
  name_key VARCHAR(100) NOT NULL DEFAULT '',
  submitted_at DATETIME NOT NULL,
  answers JSON NOT NULL,
  person_id INT UNSIGNED NULL,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY form_responses_key (form, response_id),
  KEY form_responses_person (person_id),
  KEY form_responses_email (email),
  KEY form_responses_name (name_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE form_files (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  response_pk BIGINT UNSIGNED NOT NULL,
  question VARCHAR(200) NOT NULL,
  file_id VARCHAR(200) NOT NULL,
  name VARCHAR(255) NOT NULL DEFAULT '',
  mime VARCHAR(100) NOT NULL DEFAULT '',
  bytes INT UNSIGNED NOT NULL DEFAULT 0,
  sha256 CHAR(64) NOT NULL,
  path VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY form_files_key (response_pk, file_id),
  CONSTRAINT form_files_response FOREIGN KEY (response_pk) REFERENCES form_responses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- 取り込んだファイル（シフト・シフトーク）。同じファイルは2回目を入れない
CREATE TABLE imports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind VARCHAR(30) NOT NULL,
  file_name VARCHAR(255) NOT NULL,
  sha256 CHAR(64) NOT NULL,
  as_of DATETIME NULL,
  period_from DATE NULL,
  period_to DATE NULL,
  rows_in INT NOT NULL DEFAULT 0,
  summary JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY imports_file (kind, sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- シフト：店×日×人。新しい取り込みが同じ期間の前の物を置き換える（current = 1 が今の物）
CREATE TABLE shift_entries (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  import_id INT UNSIGNED NOT NULL,
  current TINYINT(1) NOT NULL DEFAULT 1,
  store VARCHAR(120) NOT NULL,
  the_date DATE NOT NULL,
  role VARCHAR(30) NOT NULL DEFAULT '',
  raw_name VARCHAR(100) NOT NULL,
  name_key VARCHAR(100) NOT NULL,
  person_id INT UNSIGNED NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'ok',
  KEY shift_entries_day (current, the_date),
  KEY shift_entries_person (person_id),
  CONSTRAINT shift_entries_import FOREIGN KEY (import_id) REFERENCES imports (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- シフトークの交通費・経費の行。新しい書き出しが同じ日の前の物を置き換える
CREATE TABLE shiftalk_rows (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  import_id INT UNSIGNED NOT NULL,
  current TINYINT(1) NOT NULL DEFAULT 1,
  kind VARCHAR(10) NOT NULL,
  the_date DATE NOT NULL,
  store VARCHAR(120) NOT NULL,
  raw_name VARCHAR(100) NOT NULL,
  name_key VARCHAR(100) NOT NULL,
  person_id INT UNSIGNED NULL,
  amount INT NOT NULL DEFAULT 0,
  data JSON NOT NULL,
  KEY shiftalk_rows_day (current, kind, the_date),
  KEY shiftalk_rows_person (person_id),
  CONSTRAINT shiftalk_rows_import FOREIGN KEY (import_id) REFERENCES imports (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- 結べなかった名前（どこで見たか）。結んだら person_aliases に入り、ここから消える
CREATE TABLE unlinked_names (
  name_key VARCHAR(100) NOT NULL PRIMARY KEY,
  raw VARCHAR(100) NOT NULL,
  source VARCHAR(40) NOT NULL,
  reason VARCHAR(20) NOT NULL DEFAULT 'none',
  sample VARCHAR(255) NOT NULL DEFAULT '',
  seen INT NOT NULL DEFAULT 1,
  first_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- 経費の確認（人×店×週）。確認済み・差し戻し・上限を超えたまま出す理由
CREATE TABLE expense_marks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  person_id INT UNSIGNED NOT NULL,
  store VARCHAR(120) NOT NULL,
  week_key VARCHAR(10) NOT NULL,
  state VARCHAR(20) NOT NULL DEFAULT '',
  over_reason TEXT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY expense_marks_key (person_id, store, week_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- 直し（今の 直し.csv と同じ項目）。店の欄は person_name を空に
CREATE TABLE fixes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  week_key VARCHAR(10) NOT NULL,
  store VARCHAR(120) NOT NULL,
  person_name VARCHAR(100) NOT NULL DEFAULT '',
  item VARCHAR(40) NOT NULL,
  value VARCHAR(255) NOT NULL,
  note VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY fixes_key (week_key, store, person_name, item)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- 作った提出ファイル。出したら submitted_at を入れる（出した版は消さない）
CREATE TABLE outputs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind VARCHAR(30) NOT NULL,
  period VARCHAR(20) NOT NULL,
  file_name VARCHAR(255) NOT NULL,
  path VARCHAR(255) NOT NULL,
  sha256 CHAR(64) NOT NULL,
  blocked TINYINT(1) NOT NULL DEFAULT 0,
  report JSON NULL,
  made_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  submitted_at DATETIME NULL,
  KEY outputs_period (kind, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- 何をしたかの控え
CREATE TABLE events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  action VARCHAR(60) NOT NULL,
  detail JSON NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE schema_migrations (
  version VARCHAR(20) NOT NULL PRIMARY KEY,
  applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
