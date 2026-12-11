#!/usr/bin/env bash
# サーバーで（root）：Mac から送られてきたコード（$1）で入れ替える。.env・storage・.venv・vendor はそのまま。
# 入れ替える前にバックアップを1回取る。戻すときは、そのバックアップと前のコミットで deploy/push.sh をもう一度。
set -euo pipefail
STAGE="${1:?送られてきたコードの場所}"
APP_DIR="${APP_DIR:-/srv/gyomu-ops}"
APP_USER="${APP_USER:-gyomu}"
[ -f "$APP_DIR/.env" ] || { echo "まだ入れていません（deploy/push.sh <サーバー> --setup）"; exit 1; }
echo "== 入れ替える前のバックアップ"
/usr/local/sbin/gyomu-ops-backup "$APP_DIR" /var/backups/gyomu-ops
echo "== コード"
rsync -a --delete --exclude .env --exclude /storage/ --exclude /.venv/ --exclude /vendor/ --exclude /tmp/ "$STAGE/" "$APP_DIR/"
cd "$APP_DIR"
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --quiet --optimize-autoloader
"$APP_DIR/.venv/bin/pip" install -q -r "$APP_DIR/deploy/requirements.txt"
install -m 755 "$APP_DIR/deploy/backup.sh" /usr/local/sbin/gyomu-ops-backup
echo "== テーブル"
sudo -u "$APP_USER" php "$APP_DIR/bin/migrate.php"
systemctl reload php8.3-fpm 2>/dev/null || service php8.3-fpm reload
echo "== 確認"
sudo -u "$APP_USER" php "$APP_DIR/bin/check-production.php"
echo "入れ替えた: $(cat "$APP_DIR/REVISION")"
rm -rf "$STAGE"
