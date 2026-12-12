-- ネームの取引先（フロンチャー／ネクセル）。前から入っている分はフロンチャー
ALTER TABLE line_names ADD COLUMN client VARCHAR(12) NOT NULL DEFAULT 'frontier' AFTER msg_key;
