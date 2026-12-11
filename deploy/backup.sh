#!/usr/bin/env bash
# TL 回収のバックアップ（毎日・cron から root で）。DB と、フォームの写真・作ったファイル・ひな形を、日付つきで置く。30日より古い物は消す。
#   gyomu-ops-backup /srv/gyomu-ops /var/backups/gyomu-ops
# 置いた物は Mac が取りに行ける（deploy/mac/pull-backup.sh）。中身の sha256 を .sha256 に並べる。
set -euo pipefail
APP_DIR="${1:?APP_DIR}"
DIR="${2:?BACKUP_DIR}"
DB_NAME="$(sed -n 's/^DB_DSN=.*dbname=\([^;]*\).*/\1/p' "$APP_DIR/.env" | tail -1)"
DB_NAME="${DB_NAME:-gyomu_ops}"
STAMP="$(date +%Y%m%d-%H%M%S)"
umask 077
install -d -m 700 "$DIR"
mysqldump --single-transaction --quick --routines "$DB_NAME" | gzip -9 > "$DIR/gyomu-db-$STAMP.sql.gz.part"
mv "$DIR/gyomu-db-$STAMP.sql.gz.part" "$DIR/gyomu-db-$STAMP.sql.gz"
tar -czf "$DIR/gyomu-files-$STAMP.tar.gz.part" -C "$APP_DIR/storage" files out templates
mv "$DIR/gyomu-files-$STAMP.tar.gz.part" "$DIR/gyomu-files-$STAMP.tar.gz"
find "$DIR" -maxdepth 1 -name 'gyomu-*' -mtime +30 -delete
(cd "$DIR" && sha256sum gyomu-db-*.sql.gz gyomu-files-*.tar.gz > SHA256SUMS.part && mv SHA256SUMS.part SHA256SUMS)
echo "$(date '+%F %T') ok gyomu-db-$STAMP.sql.gz $(du -h "$DIR/gyomu-db-$STAMP.sql.gz" | cut -f1)・gyomu-files-$STAMP.tar.gz $(du -h "$DIR/gyomu-files-$STAMP.tar.gz" | cut -f1)"
