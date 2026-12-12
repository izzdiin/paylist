#!/bin/bash
# Migrasi cron A37 P1 warganet staging (host laptopgrt2):
# worker + watchdog + alert -> flock lock bersama (inode sama) +
# timeout host 55 (backstop) + supervisor container --timeout=50
# (terminasi/fencing terverifikasi di dalam container).
# Alert sebelumnya TANPA flock (bypass singlewriter) -> kini ikut lock,
# stagger sleep 45. Backup .bak di luar webroot sebelum tulis, rename atomik.
set -u
LOCK=/var/lock/paylist-staging-singlewriter.lock
BAKDIR=/usr/local/app/app-warganet-staging/backup-audit37-20261212
mkdir -p "$BAKDIR"
exec 8>"$LOCK"
flock -w 120 8 || { echo "LOCK-BUSY migrasi cron"; exit 3; }
echo "inode lock: $(stat -c '%i' "$LOCK") $LOCK"
write_cron() {
  local file="$1" line="$2" name
  name="$(basename "$file")"
  if [ -f "$file" ] && [ "$(cat "$file")" = "$line" ]; then echo "SUDAH $name"; return 0; fi
  if [ -f "$file" ]; then
    local bak="$BAKDIR/$name.bak-20261212-audit37"
    [ -f "$bak" ] && bak="$bak-$$"
    cp -a "$file" "$bak" && echo "backup $bak"
  fi
  printf '%s\n' "$line" > "$file.a37tmp"
  chmod 644 "$file.a37tmp"
  mv "$file.a37tmp" "$file"
  echo "TULIS $name: $line"
}
SUP="php /var/www/html/paylist/worker_supervisor.php --timeout=50"
write_cron /etc/cron.d/wg-staging-effect-worker \
"*/1 * * * * root flock -n $LOCK timeout 55 docker exec warganet-staging $SUP --label=effect -- effect_worker.php >> /var/log/wg-staging-effect-worker.log 2>&1"
write_cron /etc/cron.d/wg-staging-a34-watchdog \
"*/1 * * * * root sleep 30; flock -n $LOCK timeout 55 docker exec warganet-staging $SUP --label=watchdog -- mikrotik_watchdog.php >> /var/log/wg-staging-a34-watchdog.log 2>&1"
write_cron /etc/cron.d/wg-staging-alert-worker \
"*/5 * * * * root sleep 45; flock -n $LOCK timeout 55 docker exec warganet-staging $SUP --label=alert -- alert_worker.php >> /var/log/wg-staging-alert-worker.log 2>&1"
echo "--- cron akhir ---"
cat /etc/cron.d/wg-staging-effect-worker /etc/cron.d/wg-staging-a34-watchdog /etc/cron.d/wg-staging-alert-worker
flock -u 8; exec 8>&-
echo "MIGRASI-CRON-A37-OK"
