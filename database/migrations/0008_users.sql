-- 画面を使う人。1人1つのログインID。最初のパスワードは招待のリンクで本人が決める（DB には鍵のハッシュだけ）
CREATE TABLE users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  login VARCHAR(40) NOT NULL,
  name VARCHAR(80) NOT NULL,
  role VARCHAR(10) NOT NULL DEFAULT 'office',
  pass_hash VARCHAR(255) NULL,
  invite_hash CHAR(64) NULL,
  invite_until DATETIME NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  ver INT UNSIGNED NOT NULL DEFAULT 1,
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY users_login (login),
  UNIQUE KEY users_invite (invite_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ログインしたままにする鍵（端末ごと・30日）。ver が users と違えば使えない（パスワードを決め直した・止めた）
CREATE TABLE user_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL,
  ver INT UNSIGNED NOT NULL,
  expires_at DATETIME NOT NULL,
  last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY user_tokens_hash (token_hash),
  KEY user_tokens_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ログインの失敗（同じ ID・同じ接続元で続けば、しばらく待ってもらう）
CREATE TABLE login_fails (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  login VARCHAR(40) NOT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY login_fails_login (login, at),
  KEY login_fails_ip (ip, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- 何をしたかの控えに「誰が」
ALTER TABLE events ADD COLUMN user_id INT UNSIGNED NULL AFTER ip;
