#!/bin/bash
# TL 回収のバックアップを、毎朝 7:45 にこの Mac が取りに行くようにする（launchd）。本人の OK のあとに1回だけ流す。
#   [SSH_KEY=~/.ssh/<鍵>] deploy/mac/install-backup-pull.sh root@<サーバー>
# やめるとき: launchctl bootout gui/$(id -u)/com.k.gyomu-backup-pull && rm ~/Library/LaunchAgents/com.k.gyomu-backup-pull.plist
set -euo pipefail
TARGET="${1:?使い方: install-backup-pull.sh root@<サーバー>}"
HERE="$(cd "$(dirname "$0")" && pwd)"
BASE="$HOME/Library/Application Support/gyomu-ops-backup"
mkdir -p "$BASE/bin" && chmod 700 "$BASE"
install -m 755 "$HERE/pull-backup.sh" "$BASE/bin/pull-backup.sh"
PLIST="$HOME/Library/LaunchAgents/com.k.gyomu-backup-pull.plist"
cat > "$PLIST" <<PL
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>Label</key><string>com.k.gyomu-backup-pull</string>
  <key>ProcessType</key><string>Background</string>
  <key>ProgramArguments</key><array><string>/bin/bash</string><string>$BASE/bin/pull-backup.sh</string><string>$TARGET</string></array>
  <key>EnvironmentVariables</key><dict><key>SSH_KEY</key><string>${SSH_KEY:-}</string></dict>
  <key>StartCalendarInterval</key><dict><key>Hour</key><integer>7</integer><key>Minute</key><integer>45</integer></dict>
  <key>StandardOutPath</key><string>$BASE/launchd.log</string>
  <key>StandardErrorPath</key><string>$BASE/launchd.log</string>
</dict></plist>
PL
launchctl bootout "gui/$(id -u)/com.k.gyomu-backup-pull" 2>/dev/null || true
launchctl bootstrap "gui/$(id -u)" "$PLIST"
echo "入れた: 毎朝 7:45 に $TARGET から取りに行く（置き場 $BASE）"
