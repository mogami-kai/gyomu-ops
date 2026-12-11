#!/usr/bin/env bash
# TL 回収（gyomu-ops）を、請求書チェッカーと同じ Ubuntu 24.04 のサーバーに入れる。root で実行。何度実行してもよい（作った物はそのまま）。
# 画面はインターネットに出す（Tailscale Funnel・https://<サーバー>.ts.net:8443）。守りは一人ずつのログイン（ID とパスワード）。
# 請求書チェッカーは今まで通り Tailscale の中だけ（443）。こちらは別の利用者（gyomu）・別の PHP の口・別の DB で動き、請求書の .env は読めない。
#
#   1. コードを置いて入れる（Mac で）:  deploy/push.sh root@<サーバー> --setup
#      （中で git archive を送り、このスクリプトを流す。Mac の LINE の合言葉 ~/.config/gyomu-ops/push.json も一緒に渡す）
#   2. 途中で Tailscale の URL（Funnel を有効にする承認）が出たら、本人がスマホで開いて承認し、もう一度 1 を流す
#   3. 最後に出る「最初の管理者の招待のリンク」を本人が開き、パスワードを決める
#   4. 確認:  sudo -u gyomu php /srv/gyomu-ops/bin/check-production.php
set -euo pipefail

APP_DIR="${APP_DIR:-/srv/gyomu-ops}"
APP_USER="${APP_USER:-gyomu}"
DB_NAME="${DB_NAME:-gyomu_ops}"
DB_USER="${DB_USER:-gyomu}"
PORT="${PORT:-8081}"
FUNNEL_PORT="${FUNNEL_PORT:-8443}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/gyomu-ops}"
LOG_DIR="${LOG_DIR:-/var/log/gyomu-ops}"
ADMIN_LOGIN="${ADMIN_LOGIN:-}"
ADMIN_NAME="${ADMIN_NAME:-}"
SKIP_TAILSCALE="${SKIP_TAILSCALE:-0}"

[ "$(id -u)" = 0 ] || { echo "root で実行してください(sudo)"; exit 1; }
[ -f "$APP_DIR/public/index.php" ] || { echo "$APP_DIR にコードがありません(Mac から deploy/push.sh で送ってください)"; exit 1; }

set_env() {
  if grep -q "^$1=" "$APP_DIR/.env"; then
    sed -i "s|^$1=.*|$1=$2|" "$APP_DIR/.env"
  else
    echo "$1=$2" >> "$APP_DIR/.env"
  fi
}
get_env() { sed -n "s/^$1=//p" "$APP_DIR/.env" | tail -1; }

echo "== パッケージ"
export DEBIAN_FRONTEND=noninteractive
PKGS=(nginx php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-intl php8.3-zip php8.3-xml mysql-server composer unzip openssl
  python3-venv fonts-noto-cjk rsync)
apt-get update -qq
# 請求書チェッカーと共有の nginx・PHP・MySQL を上げると、あちらも止まる。入っている物を上げる必要があれば、入れずに止める
UP="$(apt-get install -s --no-upgrade "${PKGS[@]}" | sed -n 's/^Inst \([^ ]*\) \[\([^]]*\)\].*/\1 \2/p')"
if [ -n "$UP" ] && [ "${ALLOW_UPGRADE:-0}" != 1 ]; then
  echo "入っている物の版が上がるので止めた（請求書チェッカーも止まる恐れ）。上がる物（今の版）:"
  echo "$UP" | sed 's/^/  /'
  echo "上げてよい時間に ALLOW_UPGRADE=1 で流し直す"
  exit 1
fi
apt-get install -y -qq --no-upgrade "${PKGS[@]}" >/dev/null

echo "== 動かす利用者（$APP_USER）"
id "$APP_USER" >/dev/null 2>&1 || useradd --system --home-dir "$APP_DIR" --shell /usr/sbin/nologin "$APP_USER"

echo "== 起動"
for svc in mysql php8.3-fpm nginx; do
  systemctl enable --now "$svc" >/dev/null 2>&1 || service "$svc" start
done

echo "== ライブラリ（PHP）"
cd "$APP_DIR"
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --quiet --optimize-autoloader

echo "== Python（提出ファイルを作る道具）"
if [ ! -x "$APP_DIR/.venv/bin/python" ]; then
  python3 -m venv "$APP_DIR/.venv"
fi
"$APP_DIR/.venv/bin/pip" install -q --upgrade pip
"$APP_DIR/.venv/bin/pip" install -q -r "$APP_DIR/deploy/requirements.txt"

echo "== 置き場"
install -d -o "$APP_USER" -g "$APP_USER" -m 700 "$APP_DIR/storage" "$APP_DIR/storage/files" "$APP_DIR/storage/out" \
  "$APP_DIR/storage/templates" "$APP_DIR/storage/sessions" "$APP_DIR/tmp" "$LOG_DIR"
install -d -o root -g root -m 700 "$BACKUP_DIR"

echo "== DB と .env"
if [ ! -f "$APP_DIR/.env" ]; then
  DB_PASSWORD="$(openssl rand -hex 24)"
  mysql -uroot -e "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4;
    CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
    CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASSWORD';
    ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
    ALTER USER '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASSWORD';
    GRANT ALL ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost', '$DB_USER'@'127.0.0.1';"
  cp "$APP_DIR/.env.example" "$APP_DIR/.env"
  set_env APP_ENV production
  set_env DB_DSN "mysql:host=127.0.0.1;port=3306;dbname=$DB_NAME;charset=utf8mb4"
  set_env DB_USER "$DB_USER"
  set_env DB_PASSWORD "$DB_PASSWORD"
  set_env FORM_SECRET "$(openssl rand -hex 32)"
  echo "  .env を作りました(DB のパスワードとフォームの合言葉は自動生成。画面には出しません)"
else
  echo "  .env はすでにあります(変えません)"
fi
set_env ALLOWED_IPS "*"
set_env STORAGE_DIR "$APP_DIR/storage/files"
set_env OUT_DIR "$APP_DIR/storage/out"
set_env TEMPLATE_DIR "$APP_DIR/storage/templates"
set_env SESSION_DIR "$APP_DIR/storage/sessions"
set_env PYTHON "$APP_DIR/.venv/bin/python"
# Mac の LINE の合言葉（push.sh が標準入力の1行目で渡す。画面には出さない）
if [ -n "${LINE_SECRET_FROM_MAC:-}" ]; then
  set_env LINE_SECRET "$LINE_SECRET_FROM_MAC"
  echo "  LINE の合言葉を入れました"
fi
chown root:"$APP_USER" "$APP_DIR/.env"
chmod 640 "$APP_DIR/.env"

echo "== テーブル"
sudo -u "$APP_USER" php "$APP_DIR/bin/migrate.php"

echo "== PHP の口（$APP_USER で動かす）"
sed -e "s|@APP_DIR@|$APP_DIR|g" -e "s|@APP_USER@|$APP_USER|g" -e "s|@LOG_DIR@|$LOG_DIR|g" "$APP_DIR/deploy/php-fpm.conf.template" > /etc/php/8.3/fpm/pool.d/gyomu-ops.conf
php-fpm8.3 -t >/dev/null 2>&1 || { php-fpm8.3 -t; exit 1; }
systemctl reload php8.3-fpm 2>/dev/null || service php8.3-fpm restart

echo "== Nginx(サーバーの中の 127.0.0.1:$PORT だけで待つ)"
sed -e "s|@APP_DIR@|$APP_DIR|g" -e "s|@PORT@|$PORT|g" "$APP_DIR/deploy/nginx.conf.template" > /etc/nginx/sites-available/gyomu-ops
ln -sf /etc/nginx/sites-available/gyomu-ops /etc/nginx/sites-enabled/gyomu-ops
nginx -t
systemctl reload nginx 2>/dev/null || service nginx restart

echo "== バックアップ（毎日 2:45・30日分）とログの整理"
install -m 755 "$APP_DIR/deploy/backup.sh" /usr/local/sbin/gyomu-ops-backup
sed -e "s|@APP_DIR@|$APP_DIR|g" -e "s|@BACKUP_DIR@|$BACKUP_DIR|g" -e "s|@LOG_DIR@|$LOG_DIR|g" -e "s|@APP_USER@|$APP_USER|g" "$APP_DIR/deploy/cron.template" > /etc/cron.d/gyomu-ops
chmod 644 /etc/cron.d/gyomu-ops
cat > /etc/logrotate.d/gyomu-ops <<ROT
$LOG_DIR/*.log {
  weekly
  rotate 8
  compress
  missingok
  notifempty
  copytruncate
  su $APP_USER $APP_USER
}
ROT

if [ -n "${APP_URL:-}" ]; then
  set_env APP_URL "$APP_URL"
fi
if [ "$SKIP_TAILSCALE" != 1 ]; then
  echo "== インターネットに出す（Tailscale Funnel・$FUNNEL_PORT）"
  TS_NAME="$(tailscale status --json | python3 -c 'import json,sys; print(json.load(sys.stdin)["Self"]["DNSName"].rstrip("."))')"
  if ! tailscale funnel --bg --https="$FUNNEL_PORT" "http://127.0.0.1:$PORT"; then
    echo "  出せませんでした。上に URL が出ていれば、本人がスマホで開いて Funnel を有効にしてから、もう一度流してください"
    exit 1
  fi
  set_env APP_URL "https://$TS_NAME:$FUNNEL_PORT"
fi

echo "== 確認"
sudo -u "$APP_USER" php "$APP_DIR/bin/check-production.php" || true

if [ -n "$ADMIN_LOGIN" ] && [ -n "$ADMIN_NAME" ]; then
  echo
  echo "最初の管理者の招待のリンク（本人だけが開く。7日間・1回だけ）:"
  sudo -u "$APP_USER" php "$APP_DIR/bin/add-user.php" "$ADMIN_LOGIN" "$ADMIN_NAME" admin --link-only || true
fi
echo
echo "画面: $(get_env APP_URL)/"
