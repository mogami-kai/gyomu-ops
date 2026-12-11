-- 同じ人・店・週の申請が2回以上あるとき、どれを使うか（事務が選ぶ）。選ばなければいちばん新しい物
CREATE TABLE claim_picks (
  person_id INT UNSIGNED NOT NULL,
  store VARCHAR(120) NOT NULL,
  week_key VARCHAR(20) NOT NULL,
  response_id VARCHAR(200) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (person_id, store, week_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
