-- 画面の「LINE 更新」で頼んだ取り込み。Mac が1分おきに見に来て、頼まれていれば取り込む。LINE が届いたら done_at が入る
CREATE TABLE line_asks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  asked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  seen_at DATETIME NULL,
  done_at DATETIME NULL,
  KEY line_asks_open (done_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Mac が最後に見に来た時と、そのときの取り込みの様子（1行だけ）
CREATE TABLE line_mac (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  polled_at DATETIME NOT NULL,
  last_step VARCHAR(30) NOT NULL DEFAULT '',
  last_note VARCHAR(200) NOT NULL DEFAULT '',
  last_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
