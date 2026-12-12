# 本番に出す手順

本番に出すのは本人の OK のあと。流すのは DX開発のセッション（本番に SSH できるのはそこだけ）。

## 決まったこと（2026-12-11 本人）

| こと | 決まり |
| --- | --- |
| だれが使う | 会社の人全員。今はフロンチャー専用 |
| 開き方 | インターネット＋ログイン。URL をスマホで開いて、ID とパスワードで入る。入れる物は無い |
| ログイン | 一人ずつの ID とパスワード。管理者が「利用者」で人を足すと、LINE に貼る文（招待のリンク・7日・1回だけ）が出る。本人がパスワードを決める |
| 役割 | 管理者＝全部と利用者の管理／事務＝見る・直す・ファイルを作る／見るだけ＝変える操作はできない |
| LINE | Mac の30分おきの取り込みのあと、実施報告とフロンチャーのグループ（ネーム）を本番へ送る（`bin/line-push.php`） |
| 会社の OK | あり（本物の名前・領収書・宿泊を置き、社内全員に配る） |

## 形

- 置き場所：請求書チェッカーと同じサーバー（Xserver VPS・Ubuntu 24.04）。`/srv/gyomu-ops`、DB `gyomu_ops`。
- 請求書チェッカーとは分ける：動かす利用者（`gyomu`）・PHP の口（`/run/php/gyomu-ops.sock`）・DB・cron が別。請求書の `.env` は読めない。
- 外への出口：Tailscale Funnel の `https://<サーバー>.ts.net:8443`。Nginx はサーバーの中（127.0.0.1:8081）だけで待つ。サーバーの外向きの口（ufw）は今のまま（SSH だけ）。請求書チェッカーは今まで通り Tailscale の中だけ（443）。
- 守り：一人ずつのログイン（30日ログインしたまま・止めたらすぐ切れる）。同じ ID で15分に5回、同じ接続元で15分に30回失敗したら15分待ってもらう。パスワードは10文字以上。受け口（`/hook/form`・`/hook/line`）は合言葉（HMAC）と時刻で確かめる。だれが何を押したかは `events` に残す（中身の個人の情報は残さない）。
- バックアップ：毎日 2:45 に DB と写真・作ったファイル・ひな形を `/var/backups/gyomu-ops`（30日分）。入れ替える前にも1回。Mac が取りに行く（`deploy/mac/pull-backup.sh`。毎朝流すのは `install-backup-pull.sh`、本人の OK のあと）。

## 流す順番

### Mac で（Claude）

1. テスト：`vendor/bin/phpunit` が全部通る。コミットする（`push.sh` はコミット済みの物だけ送る）。
2. LINE の合言葉を作る：`php bin/line-push.php --init https://<サーバー>.ts.net:8443`（`~/.config/gyomu-ops/push.json`・権限 600。値は画面に出ない）。

### DX開発のセッションが（本人の OK のあと）

3. `SSH_KEY=~/.ssh/<鍵> [ADMIN_LOGIN=<本人の ID> ADMIN_NAME=<本人の名前>] deploy/push.sh root@<サーバー> --setup`
   - 鍵はこの Mac の ssh の設定に無いので `SSH_KEY` で渡す（請求書チェッカーと同じ鍵を使うのは本人の OK のあと・12/11 OK）。
   - 共有の nginx・PHP・MySQL ほか、入っている物の版が上がるときは入れずに止まる（請求書チェッカーも止まるため）。上げてよい時間に `ALLOW_UPGRADE=1` を付けて流し直す。
   - ADMIN_* を付けなければ管理者は作らない。あとで `sudo -u gyomu php /srv/gyomu-ops/bin/add-user.php <ID> <名前> admin` でリンクを出す。
   - パッケージ・利用者 `gyomu`・Python の道具・DB・`.env`（DB のパスワードとフォームの合言葉は自動・LINE の合言葉は Mac から）・Nginx・PHP の口・cron・Funnel まで流す。
   - 途中で Tailscale の URL（Funnel を有効にする承認）が出たら → **本人**がスマホで開いて承認 → 3 をもう一度。
   - 最後に「最初の管理者の招待のリンク」が出る → **本人だけ**が開いてパスワードを決める（Claude は開かない）。
4. 点検：`ssh root@<サーバー> sudo -u gyomu php /srv/gyomu-ops/bin/check-production.php` が NG なし（「まだ」はひな形・その月の費用報告書・管理者だけ）。
5. 2回目からの入れ替え：`deploy/push.sh root@<サーバー>`（前にバックアップ → コード → テーブル → 点検）。

### 本人が（画面で）

6. 「設定」で先方のひな形3つを置く（フロンチャーのグループに届いた Excel をそのまま）。関信越の費用報告書（その月の表）は、事務が毎月 経費の「出力」→「関信越 費用報告書の表」で置く。
7. 「設定」の APP_URL と FORM_SECRET を、回答の表の Apps Script（sync.gs）のスクリプト プロパティに入れる（`frontier-expense/forms/README.md`）。
8. 上の帯の「取り込む」で人財台帳・スタッフ情報・シフト表を入れる。
9. 「利用者」で会社の人を足し、出た文を LINE で一人ずつ送る。

## 出したあとの確かめ

1. Tailscale を入れていないスマホ（モバイル回線）で URL が開き、ログインの画面が出る。ログインしないと中は見えない。
2. 本人の ID で入れる。「見るだけ」の人で入ると、変えるボタンが出ず、押しても止まる。
3. フォームから1件送る → 経費の画面に出る。写真も届く。
4. Mac の30分おきの取り込みのあと、「設定」の「LINE の受け取り」の時刻が新しくなる。上の帯の「LINE」を押すと「頼んだ」→ 1分ほどで「取り込み中」→ 数分で時刻が新しくなる（Mac の every30 が動いているとき。12/12 からの every30.command で）。
5. 経費の「出力」でファイルを1つ作り、Excel で開く（修復を聞かれない・写真が枠に入る・領収書の見本の字が読める）。
6. 次の日に `/var/backups/gyomu-ops` にその日の物がある。

## 戻すとき

- コード：前のコミットに戻して `deploy/push.sh root@<サーバー>`。
- データ：`/var/backups/gyomu-ops` の `gyomu-db-*.sql.gz` を `gunzip -c … | mysql gyomu_ops`、`gyomu-files-*.tar.gz` を `/srv/gyomu-ops/storage` に開く。
- 外へ出すのをやめる：`tailscale funnel --https=8443 off`（請求書チェッカーには触らない）。
