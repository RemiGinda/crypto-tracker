#!/bin/bash
# Puts a backup back in place of the live records. The records it replaces are kept next to it.
# Usage: sudo crypto-tracker-restore                     lists the backups on this server
#        sudo crypto-tracker-restore /path/to/file.sqlite
set -euo pipefail
DATA=${DATA:-/var/lib/crypto-tracker}
LIVE=$DATA/portfolio.sqlite
if [ $# -ne 1 ]; then ls -1 "$DATA/backups" | sort -r | head -40; echo; echo "Run: sudo crypto-tracker-restore $DATA/backups/<name>"; exit 0; fi
FILE=$1
[ -f "$FILE" ] || { echo "No such file: $FILE"; exit 1; }
[ "$(sqlite3 -readonly "$FILE" 'PRAGMA integrity_check' 2>/dev/null)" = ok ] || { echo 'That file is damaged or not a backup. Nothing was changed.'; exit 1; }
n=$(sqlite3 -readonly "$FILE" 'SELECT COUNT(*) FROM txs' 2>/dev/null) || { echo "That isn't a tracker backup. Nothing was changed."; exit 1; }
echo "That backup holds $n transactions."
if [ -f "$LIVE" ]; then echo "The live tracker holds $(sqlite3 -readonly "$LIVE" 'SELECT COUNT(*) FROM txs' 2>/dev/null || echo 'an unreadable number of') transactions."; fi
read -rp 'Replace the live records with this backup? Type yes: ' ok
[ "$ok" = yes ] || { echo 'Nothing was changed.'; exit 1; }
cp "$FILE" "$DATA/.restoring"; chown www-data:www-data "$DATA/.restoring"; chmod 640 "$DATA/.restoring"
systemctl stop apache2
trap 'systemctl start apache2' EXIT
if [ -f "$LIVE" ]; then
  keep="$DATA/replaced-$(date -u +%Y-%m-%d-%H%M%S).sqlite"
  mv "$LIVE" "$keep"
  # A leftover journal belongs to the old file and must never be applied to the new one.
  for x in journal wal shm; do if [ -f "$LIVE-$x" ]; then mv "$LIVE-$x" "$keep-$x"; fi; done
  echo "The records it replaced are in $keep"
fi
mv "$DATA/.restoring" "$LIVE"
echo 'Restored.'
