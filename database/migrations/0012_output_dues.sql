-- 提出ファイルの期日（事務が設定した物だけ）。無い物は既定：関信越 費用報告書は週の終わりの4日後（木曜）、r6 は月末。首都圏は先方が毎回決めるので既定なし
CREATE TABLE output_dues (
  kind VARCHAR(4) NOT NULL,
  period VARCHAR(20) NOT NULL,
  label VARCHAR(60) NOT NULL DEFAULT '',
  due DATE NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (kind, period, label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
