-- シフトークのスタッフコード（froNNN）→ 台帳の人。付け替えがあるので、そのときの名前も持つ
CREATE TABLE person_codes (
  code VARCHAR(20) NOT NULL PRIMARY KEY,
  person_id INT UNSIGNED NOT NULL,
  name_key VARCHAR(100) NOT NULL,
  first_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY person_codes_person (person_id),
  CONSTRAINT person_codes_person FOREIGN KEY (person_id) REFERENCES people (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

ALTER TABLE shiftalk_rows ADD COLUMN code VARCHAR(20) NOT NULL DEFAULT '' AFTER raw_name;
ALTER TABLE shift_entries ADD COLUMN cell VARCHAR(120) NOT NULL DEFAULT '' AFTER store, ADD COLUMN tab VARCHAR(60) NOT NULL DEFAULT '' AFTER cell;
ALTER TABLE imports ADD COLUMN path VARCHAR(255) NOT NULL DEFAULT '' AFTER sha256;
-- 月をまたぐ週は月で切るので、週の鍵が 2026-12-1@2026-11 の形になる
ALTER TABLE expense_marks MODIFY week_key VARCHAR(20) NOT NULL;
ALTER TABLE fixes MODIFY week_key VARCHAR(20) NOT NULL;

-- 宿（人×店×週）。フォーム・領収書の写真を見て、ホテル名と額を入れる
CREATE TABLE hotels (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  person_id INT UNSIGNED NOT NULL,
  store VARCHAR(120) NOT NULL,
  week_key VARCHAR(20) NOT NULL,
  hotel VARCHAR(120) NOT NULL,
  nights INT NOT NULL DEFAULT 1,
  amount INT NOT NULL,
  receipt_file BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY hotels_week (week_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
