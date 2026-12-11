#!/bin/bash
# サーバーの外へのバックアップ：サーバーが毎日作る TL 回収のバックアップを、この Mac が取りに行く（サーバーには書かない）。
#   deploy/mac/pull-backup.sh root@<サーバー>            取りに行く（SHA256SUMS と合った物だけ置く）
#   deploy/mac/pull-backup.sh --status                  最後に成功した時刻と手元の数
# 置き場: ~/Library/Application Support/gyomu-ops-backup（iCloud・デスクトップ・書類には置かない）。90日より古い物は消す。
# 毎日流すなら deploy/mac/install-backup-pull.sh（launchd。本人の OK のあとに入れる）。
set -uo pipefail
export LC_ALL=C
BASE="${GYOMU_BACKUP_HOME:-$HOME/Library/Application Support/gyomu-ops-backup}"
FILES="$BASE/files"
REMOTE_DIR=/var/backups/gyomu-ops
KEEP_DAYS="${KEEP_DAYS:-90}"
fail() {
  echo "$(date '+%F %T') $*" > "$BASE/last-failure"
  /usr/bin/osascript -e "display notification \"$1\" with title \"TL 回収のバックアップ\" sound name \"Basso\"" >/dev/null 2>&1 || true
  echo "失敗: $*" >&2
  exit 1
}
mkdir -p "$FILES" && chmod 700 "$BASE" "$FILES"
if [ "${1:-}" = "--status" ]; then
  echo "置き場: $BASE"
  echo "最後の成功: $(cat "$BASE/last-success" 2>/dev/null || echo 'まだ無い')"
  echo "最後の失敗: $(cat "$BASE/last-failure" 2>/dev/null || echo '無い')"
  echo "手元: DB $(ls "$FILES" | grep -c '^gyomu-db-')・ファイル $(ls "$FILES" | grep -c '^gyomu-files-')"
  exit 0
fi
TARGET="${1:?使い方: [SSH_KEY=<鍵>] pull-backup.sh root@<サーバー> | --status}"
RSH="ssh"
[ -z "${SSH_KEY:-}" ] || RSH="ssh -i '$SSH_KEY' -o IdentitiesOnly=yes"
rsync -a -e "$RSH" --ignore-existing --exclude SHA256SUMS "$TARGET:$REMOTE_DIR/" "$FILES/" || fail "取りに行けない（$TARGET）"
rsync -a -e "$RSH" "$TARGET:$REMOTE_DIR/SHA256SUMS" "$FILES/SHA256SUMS" || fail "SHA256SUMS を取れない（$TARGET）"
(cd "$FILES" && shasum -a 256 -c SHA256SUMS --quiet) || fail "中身がサーバーと合わない（SHA256SUMS）"
NEWEST="$(ls -t "$FILES" | grep '^gyomu-db-' | head -1)"
[ -n "$NEWEST" ] || fail "DB のバックアップが1つも無い"
find "$FILES" -name 'gyomu-*' -mtime +"$KEEP_DAYS" -delete
echo "$(date '+%F %T') $NEWEST" > "$BASE/last-success"
rm -f "$BASE/last-failure"
echo "取った: 最新 $NEWEST"
