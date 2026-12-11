-- 店の地域を事務が選んだ物（店名に頭の字が無く、設定 store_pref にも無い店。決めつけて首都圏にしない）
CREATE TABLE store_areas (
  store_key VARCHAR(120) NOT NULL PRIMARY KEY,
  store VARCHAR(120) NOT NULL,
  pref VARCHAR(4) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- 催促した記録（催促文をコピーしたとき）。kind は travel（交通費）/ hotel（宿泊費）
CREATE TABLE reminders (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  who VARCHAR(140) NOT NULL,
  person_id INT UNSIGNED NULL,
  period VARCHAR(20) NOT NULL,
  kind VARCHAR(10) NOT NULL,
  user_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY reminders_who (who, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- 変更の記録：誰が・いつ・どの申請の何を（前 → 後）。採用の理由もここに残る
CREATE TABLE change_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  user_name VARCHAR(100) NOT NULL DEFAULT '',
  person_id INT UNSIGNED NULL,
  store VARCHAR(120) NOT NULL DEFAULT '',
  week_key VARCHAR(20) NOT NULL DEFAULT '',
  what VARCHAR(60) NOT NULL,
  before_value VARCHAR(500) NOT NULL DEFAULT '',
  after_value VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY change_log_line (person_id, week_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
