#!/bin/bash
# Migrasi cron deV2 Audit37 — dijalankan di host di bawah flock
# singlewriter (pemanggil deploy-a37-dev2.sh). Backup .bak di luar
# webroot sebelum tulis; tulis via temp + rename atomik; idempoten.
set -u
cd "$(dirname "$0")"
BK=/usr/local/app/deV2/backup-audit37-20261212
mkdir -p "$BK"

bak() { # bak <src> <nama>
  if [ -f "$1" ] && [ ! -f "$BK/$2.bak-20261212-audit37" ]; then
    cp -a "$1" "$BK/$2.bak-20261212-audit37"
    echo "backup $1 -> $BK/$2.bak-20261212-audit37"
  fi
}
write_atomic() { # write_atomic <dest> <isi>
  local tmp="$1.a37tmp.$$"
  printf '%s\n' "$2" > "$tmp"
  chmod 644 "$tmp"
  mv "$tmp" "$1"
  echo "tulis $1: $2"
}

bak /etc/cron.d/dev2-effect-worker dev2-effect-worker
bak /etc/cron.d/dev2-a34-watchdog dev2-a34-watchdog
bak /usr/local/bin/paylist-dev2-cron.sh paylist-dev2-cron.sh
crontab -l > "$BK/root-crontab.bak-20261212-audit37" 2>/dev/null || true
echo "backup crontab root -> $BK/root-crontab.bak-20261212-audit37"

# Wrapper cron host
cp paylist-dev2-cron.sh /usr/local/bin/paylist-dev2-cron.sh.a37tmp.$$
chmod 755 /usr/local/bin/paylist-dev2-cron.sh.a37tmp.$$
mv /usr/local/bin/paylist-dev2-cron.sh.a37tmp.$$ /usr/local/bin/paylist-dev2-cron.sh
bash -n /usr/local/bin/paylist-dev2-cron.sh && echo "wrapper cron terpasang + bash -n ok"

write_atomic /etc/cron.d/dev2-effect-worker \
  '*/1 * * * * root /usr/local/bin/paylist-dev2-cron.sh worker >> /var/log/dev2-effect-worker.log 2>&1'
write_atomic /etc/cron.d/dev2-a34-watchdog \
  '*/1 * * * * root sleep 30; /usr/local/bin/paylist-dev2-cron.sh watchdog >> /var/log/dev2-a34-watchdog.log 2>&1'

# Alert: crontab root, stagger :45 agar tidak berebut lock dengan
# worker :01 / watchdog :31 pada menit kelipatan 5.
TMPCT=$(mktemp)
crontab -l 2>/dev/null | grep -v 'alert_worker.php' > "$TMPCT" || true
echo '*/5 * * * * sleep 45; /usr/local/bin/paylist-dev2-cron.sh alert >> /var/log/dev2-alert-worker.log 2>&1' >> "$TMPCT"
crontab "$TMPCT"
rm -f "$TMPCT"
echo "crontab root alert termigrasi:"
crontab -l | grep -E 'paylist-dev2-cron|alert' || true
echo "MIGRASI-CRON-A37-OK"
