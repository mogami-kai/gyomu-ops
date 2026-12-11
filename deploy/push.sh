#!/usr/bin/env bash
# Mac からサーバーへ、今のコミット（HEAD）を送る。送るのはコミット済みの物だけ（.env・storage・.venv・vendor は送らない）。
#   [SSH_KEY=~/.ssh/<鍵>] [ADMIN_LOGIN=<ID> ADMIN_NAME=<名前>] deploy/push.sh root@<サーバー> --setup
#       初めて：コードを置き、setup-ubuntu.sh を流す。最後に最初の管理者の招待のリンクが出る（本人だけが開く）
#       Mac の LINE の合言葉（~/.config/gyomu-ops/push.json。無ければ先に bin/line-push.php --init）を、画面に出さずに渡す
#   deploy/push.sh root@<サーバー>
#       2回目から：入れ替える前にバックアップを取り、コードを入れ替え、テーブルを足し、確かめる
set -euo pipefail
cd "$(dirname "$0")/.."
TARGET="${1:?使い方: [SSH_KEY=<鍵>] deploy/push.sh root@<サーバー> [--setup]}"
MODE="${2:-}"
SSH=(ssh)
[ -z "${SSH_KEY:-}" ] || SSH=(ssh -i "$SSH_KEY" -o IdentitiesOnly=yes)
[ -z "$(git status --porcelain)" ] || { echo "コミットしていない変更があります。コミットしてから送ってください"; exit 1; }
REV="$(git rev-parse --short HEAD)"
STAGE="/tmp/gyomu-ops-up-$REV"
git archive --format=tar HEAD | "${SSH[@]}" "$TARGET" "rm -rf $STAGE && mkdir -p $STAGE && tar -x -C $STAGE && echo $REV > $STAGE/REVISION"
if [ "$MODE" = "--setup" ]; then
  CONF="${GYOMU_PUSH_CONF:-$HOME/.config/gyomu-ops/push.json}"
  [ -f "$CONF" ] || { echo "LINE の合言葉がまだ（php bin/line-push.php --init https://<サーバー>.ts.net:8443）"; exit 1; }
  python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["secret"])' "$CONF" \
    | "${SSH[@]}" "$TARGET" "read -r S; mkdir -p /srv/gyomu-ops && cp -a $STAGE/. /srv/gyomu-ops/ && LINE_SECRET_FROM_MAC=\"\$S\" ADMIN_LOGIN=$(printf %q "${ADMIN_LOGIN:-}") ADMIN_NAME=$(printf %q "${ADMIN_NAME:-}") bash /srv/gyomu-ops/deploy/setup-ubuntu.sh"
else
  "${SSH[@]}" "$TARGET" "bash $STAGE/deploy/update.sh $STAGE"
fi
