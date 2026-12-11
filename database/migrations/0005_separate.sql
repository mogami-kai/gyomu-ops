-- 単発契約（代理店発注）の店：本体に入れず「【label】首都圏交通費等内訳書」にする。事務が提出ファイルの画面で、月の店×期間ごとに選ぶ
CREATE TABLE separate_stores (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  store VARCHAR(120) NOT NULL,
  label VARCHAR(60) NOT NULL,
  date_from DATE NOT NULL,
  date_to DATE NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY separate_dates (date_from, date_to)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
-- 前に出した物（LINE の提出物）：9月【新三郷】・11月【エディオン飯田】
INSERT INTO separate_stores (store, label, date_from, date_to) VALUES ('新三郷', '新三郷', '2026-09-01', '2026-09-30'), ('エディオン飯田', 'エディオン飯田', '2026-11-01', '2026-11-30');
