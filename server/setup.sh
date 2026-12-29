#!/bin/bash
# Sets up Crypto Tracker on an Ubuntu server so that it only opens over Tailscale. Safe to run again, also for updates.
# Run it from the unpacked folder:  sudo bash server/setup.sh
# It never touches firewall rules, your hosting provider's settings or your Tailscale access rules.
set -euo pipefail
say() { printf '\n== %s\n' "$*"; }
die() { printf '\nStopped: %s\n' "$*" >&2; exit 1; }
SRC=$(cd "$(dirname "$0")/.." && pwd)
APP=/srv/crypto-tracker DATA=/var/lib/crypto-tracker TOOLS=/opt/crypto-tracker ETC=/etc/crypto-tracker

[ "$(id -u)" = 0 ] || die 'run this with sudo.'
command -v apt-get >/dev/null || die 'this script is for Ubuntu or Debian.'
[ -f "$SRC/index.php" ] || die "the app isn't in $SRC."
case "$SRC/" in "$APP"/*) die "unpack the app somewhere else first, not in $APP.";; esac
command -v tailscale >/dev/null || die 'install Tailscale and sign in first: https://tailscale.com/docs/install/linux'
tailscale status >/dev/null 2>&1 || die 'Tailscale is installed but not connected. Run: sudo tailscale up'

say 'Installing Apache, PHP and SQLite'
# Remembered across runs, in case an earlier one stopped half way.
mkdir -p "$ETC"
[ -d /etc/apache2 ] || touch "$ETC/apache-is-ours"
if [ -f "$ETC/apache-is-ours" ] && [ ! -f "$ETC/apache-closed" ]; then
  # Keep Apache from starting on the public port 80 before it's been told not to.
  mkdir -p /run/systemd/system; ln -sf /dev/null /run/systemd/system/apache2.service; systemctl daemon-reload
fi
DEBIAN_FRONTEND=noninteractive apt-get update -q
DEBIAN_FRONTEND=noninteractive apt-get install -yq apache2 libapache2-mod-php php-cli php-sqlite3 php-curl sqlite3

if [ -f "$ETC/apache-is-ours" ]; then
  a2dissite -q 000-default >/dev/null 2>&1 || true
  sed -i -E 's/^([[:space:]]*Listen[[:space:]])/# \1/' /etc/apache2/ports.conf
  touch "$ETC/apache-closed"
  rm -f /run/systemd/system/apache2.service; systemctl daemon-reload
else
  echo 'Apache was already here, so its other sites are left as they are.'
fi

say 'Finding your Tailscale name'
json=$(tailscale status --json)
pick() { printf '%s' "$json" | php -r '$j = json_decode(stream_get_contents(STDIN), true); $s = $j["Self"] ?? []; echo $argv[1] === "host" ? strtolower(rtrim($s["DNSName"] ?? "", ".")) : (empty($s["Tags"]) ? ($j["User"][$s["UserID"] ?? ""]["LoginName"] ?? "") : "");' "$1"; }
HOST=$(pick host); LOGIN=${TRACKER_USER:-$(pick user)}
[ -n "$HOST" ] || die 'Tailscale gave no name for this server. Turn on MagicDNS in the Tailscale admin console.'
[ -n "$LOGIN" ] || die 'this server has a Tailscale tag, so it has no owner. Run again with your Tailscale sign-in name: sudo TRACKER_USER=you@example.com bash server/setup.sh'
printf '%s%s' "$HOST" "$LOGIN" | grep -Eq "^[A-Za-z0-9.@_+-]+$" || die "unexpected characters in $HOST or $LOGIN."
echo "Address: https://$HOST"; echo "Only opens for: $LOGIN"

# Years already reported to HMRC: from TRACKER_REPORTED="2020,2021" if given, otherwise what this server already had.
REPORTED=${TRACKER_REPORTED-$(php -r 'echo implode(",", is_file($argv[1]) ? (require $argv[1])["reported_years"] ?? [] : []);' "$APP/config.local.php")}
printf '%s' "$REPORTED" | grep -Eq '^([0-9]{4}(,[0-9]{4})*)?$' || [ -z "$REPORTED" ] || die 'TRACKER_REPORTED should look like 2020,2021.'

say 'Installing the app'
install -d -m 755 "$APP" "$APP/lib" "$APP/assets" "$APP/assets/coins" "$TOOLS"
install -d -m 2770 -o www-data -g www-data "$DATA"
install -d -m 2750 -o www-data -g www-data "$DATA/backups"
install -m 644 "$SRC/index.php" "$SRC/config.php" "$APP/"
install -m 644 "$SRC"/lib/*.php "$APP/lib/"
find "$SRC/assets" -maxdepth 1 -type f -exec install -m 644 -t "$APP/assets" {} +
find "$SRC/assets/coins" -maxdepth 1 -type f -exec install -m 644 -t "$APP/assets/coins" {} +
install -m 644 "$SRC/server/backup-now.php" "$SRC/server/sync-wallet.php" "$TOOLS/"
install -m 755 "$SRC/server/restore.sh" /usr/local/sbin/crypto-tracker-restore
sed -e "s/@HOST@/$HOST/" -e "s/@USER@/$LOGIN/" -e "s/@REPORTED@/$REPORTED/" "$SRC/server/config.local.php" > "$APP/config.local.php"
chmod 640 "$APP/config.local.php"; chgrp www-data "$APP/config.local.php"

if [ -f "$SRC/portfolio.sqlite" ]; then
  if [ -f "$DATA/portfolio.sqlite" ]; then
    echo "The server already has records, so the uploaded portfolio.sqlite was NOT used. To use it: sudo crypto-tracker-restore $SRC/portfolio.sqlite"
  else
    [ "$(sqlite3 -readonly "$SRC/portfolio.sqlite" 'PRAGMA integrity_check' 2>/dev/null)" = ok ] || die 'portfolio.sqlite is damaged or incomplete. Copy it across again with Apache stopped on your PC.'
    install -m 640 -o www-data -g www-data "$SRC/portfolio.sqlite" "$DATA/portfolio.sqlite"
    echo "Copied in $(sqlite3 -readonly "$DATA/portfolio.sqlite" 'SELECT COUNT(*) FROM txs') transactions."
  fi
elif [ ! -f "$DATA/portfolio.sqlite" ]; then
  # Start empty. A downloaded backup can then be restored on the Settings page.
  (umask 0027; cd /; runuser -u www-data -- php -r 'require $argv[1]; new Store($argv[2]);' "$APP/lib/Store.php" "$DATA/portfolio.sqlite")
  echo 'No records were supplied, so the tracker starts empty.'
fi

say 'Starting the web server and the backups'
install -m 644 "$SRC/server/apache.conf" /etc/apache2/sites-available/crypto-tracker.conf
a2ensite -q crypto-tracker >/dev/null
apache2ctl configtest
install -m 644 "$SRC"/server/systemd/crypto-tracker-* /etc/systemd/system/
systemctl daemon-reload
systemctl enable -q apache2; systemctl restart apache2
systemctl start crypto-tracker-daily.service
systemctl enable -q --now crypto-tracker-daily.timer crypto-tracker-sync.timer

say 'Opening it to your Tailscale devices'
serving=$(tailscale serve status 2>/dev/null || true)
if printf '%s' "$serving" | grep -q '127.0.0.1:18080'; then echo 'Already set up.'
elif [ -n "$serving" ] && ! printf '%s' "$serving" | grep -qi 'no serve config' && [ -z "${TRACKER_PORT:-}" ]; then
  die "Tailscale Serve is already used for something else here, so nothing was changed there. Pick another port: sudo TRACKER_PORT=8445 bash server/setup.sh. The address then ends in :8445."
else tailscale serve --bg --https="${TRACKER_PORT:-443}" http://127.0.0.1:18080; fi

exec bash "$SRC/server/check.sh"
