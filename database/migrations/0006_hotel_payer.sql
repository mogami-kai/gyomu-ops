-- 宿を払った人：person（本人が払い、事務が領収書から入れた）か company（会社・協力会社が払った。本人には払わず、先方の内訳書には入れる）
ALTER TABLE hotels ADD COLUMN paid_by VARCHAR(10) NOT NULL DEFAULT 'person' AFTER amount;
