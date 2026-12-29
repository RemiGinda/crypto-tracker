#!/bin/bash
# Checks that the tracker is private and working. Changes nothing. Run: sudo bash server/check.sh
bad=0
ok() { echo "  ok    $1"; }
no() { echo "  WRONG $1"; bad=1; }
CFG=/srv/crypto-tracker/config.local.php
HOST=$(php -r 'echo (require $argv[1])["hosts"][0];' "$CFG"); LOGIN=$(php -r 'echo (require $argv[1])["users"][0];' "$CFG")
code() { curl -s --noproxy 127.0.0.1 -o /dev/null -w '%{http_code}' -H "Host: $HOST" "${@:2}" "http://127.0.0.1:18080$1"; }
me=(-H "Tailscale-User-Login: $LOGIN")
echo; echo 'Checks'
if [ "$(code /index.php?page=settings "${me[@]}")" = 200 ]; then ok 'the tracker answers'; else no "the tracker doesn't answer. See /var/log/apache2/crypto-tracker-error.log"; fi
if [ "$(code /)" = 403 ]; then ok 'it refuses anyone who is not you'; else no 'it opens without your Tailscale sign-in'; fi
for p in /config.local.php /lib/App.php /data/portfolio.sqlite /portfolio.sqlite /server/setup.sh; do
  c=$(code "$p" "${me[@]}"); case $c in 403|404) ;; *) no "$p answered $c instead of being refused";; esac
done
[ $bad = 0 ] && ok 'private files are refused'
l=$(ss -ltnH 'sport = :18080' | awk '{print $4}' | sort -u | tr '\n' ' ')
if [ "$l" = '127.0.0.1:18080 ' ]; then ok 'the web server only listens on this machine'; else no "port 18080 is open on: ${l:-nothing}"; fi
other=$(ss -ltnpH | grep apache2 | awk '{print $4}' | grep -v '^127\.0\.0\.1:18080$' | sort -u | tr '\n' ' ')
if [ -z "$other" ]; then ok 'Apache has no other open ports'; else echo "  note  Apache also listens on $other(for other sites on this server?)"; fi
if tailscale funnel status 2>/dev/null | grep -qi 'funnel on'; then no 'Tailscale Funnel is on, which is public. Turn it off: sudo tailscale funnel reset'; else ok 'Tailscale Funnel is off'; fi
n=$(find /var/lib/crypto-tracker/backups -name 'tracker-*.sqlite' | sort | tail -1)
if [ -n "$n" ]; then ok "newest automatic backup: $(basename "$n")"; else no 'there are no automatic backups yet'; fi
# The address Tailscale really uses, including its port.
url=$(tailscale serve status 2>/dev/null | awk '/^https:/ {u = $1} /proxy http:\/\/127\.0\.0\.1:18080$/ {print u; exit}')
if [ -n "$url" ]; then ok 'Tailscale passes it on to your devices'; else no "Tailscale Serve isn't pointing at the tracker"; fi
echo; [ $bad = 0 ] && echo "Open $url on a device signed in to Tailscale."
exit $bad
