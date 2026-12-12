#!/bin/bash
# Deploy Audit37 deV2 staging — dijalankan DI HOST stbjkt dari
# /tmp/a37-deploy/. Urutan di bawah intent deploy + flock bersama:
#   DDL tabel klaim -> deploy 5 berkas -> install-new run_bounded.php
#   -> backfill klaim -> pasang wrapper cron + migrasi 3 cron
#   (worker/watchdog/alert) ke wrapper -> smoke.
# Backup .bak semua berkas server di luar webroot
# (/usr/local/app/deV2/backup-audit37-20261212/).
set -u
cd "$(dirname "$0")"
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
BK=/usr/local/app/deV2/backup-audit37-20261212
mkdir -p "$BK"
touch "$INTENT"
trap 'rm -f "$INTENT"' EXIT
echo "intent deploy dipasang; tick cron berikutnya dilewati sampai deploy selesai"

# Pastikan tidak ada worker/supervisor yatim di container (kasus
# docker exec client mati tetapi supervisor masih menegakkan
# deadline): tunggu maks 70 dtk, lalu berhenti bila masih ada.
for i in $(seq 1 14); do
  if docker exec deV2 sh -c 'ps aux | grep -E "run_bounded|effect_worker|mikrotik_watchdog|alert_worker" | grep -v grep' | grep -q .; then
    echo "worker/supervisor masih jalan di container, tunggu 5 dtk ($i/14)"
    sleep 5
  else
    echo "container bersih dari worker/supervisor"
    break
  fi
  if [ "$i" = 14 ]; then echo "BERHENTI: worker masih jalan sesudah 70 dtk"; exit 1; fi
done

echo "=== DDL tabel klaim spent (di bawah flock) ==="
docker cp migrate-spent-claims.php deV2:/tmp/a37-migrate.php
flock -w 120 "$LOCK" docker exec deV2 php /tmp/a37-migrate.php --ddl-only || { echo "DDL GAGAL"; exit 1; }

echo "=== deploy 5 berkas produk ==="
bash audit35-singlewriter.sh --lock "$LOCK" --mode deploy --wait 120 --container deV2 \
  --backup-dir "$BK" --bak-tag audit37 --spec spec-a37-dev2.txt \
  --smoke-url http://127.0.0.1:4600/bayar.php:200 \
  --auth-probe http://127.0.0.1:4600/bayarQR/notify.php:401 || { echo "DEPLOY BERKAS GAGAL"; exit 1; }

echo "=== install-new run_bounded.php ==="
bash audit35-singlewriter.sh --lock "$LOCK" --mode install-new --wait 120 --container deV2 \
  --backup-dir "$BK" --bak-tag audit37 --spec spec-a37-runbounded.txt \
  --smoke-url http://127.0.0.1:4600/bayar.php:200 \
  --auth-probe http://127.0.0.1:4600/bayarQR/notify.php:401 || { echo "INSTALL RUN_BOUNDED GAGAL"; exit 1; }

echo "=== backfill klaim spent (di bawah flock) ==="
flock -w 120 "$LOCK" docker exec deV2 php /tmp/a37-migrate.php || { echo "BACKFILL GAGAL"; exit 1; }

echo "=== pasang wrapper cron + migrasi cron (di bawah flock) ==="
flock -w 120 "$LOCK" bash migrate-cron-a37.sh || { echo "MIGRASI CRON GAGAL"; exit 1; }

echo "=== smoke akhir ==="
echo -n "bayar.php: "; curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 http://127.0.0.1:4600/bayar.php
echo -n "notify POST {}: "; curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 -X POST -H 'Content-Type: application/json' -d '{}' http://127.0.0.1:4600/bayarQR/notify.php
echo -n "run_bounded via web (harus 403): "; curl -s -o /dev/null -w '%{http_code}\n' --max-time 10 http://127.0.0.1:4600/bayarQR/run_bounded.php
docker exec deV2 sha256sum /var/www/html/bayarQR/qris_match.php /var/www/html/bayarQR/qris_apply.php /var/www/html/bayarQR/effect_outbox.php /var/www/html/bayarQR/effect_worker.php /var/www/html/bayarQR/alert_worker.php /var/www/html/bayarQR/run_bounded.php /var/www/html/bayarQR/mikrotik_watchdog.php /var/www/html/bayarQR/mikrotik_requeue.php /var/www/html/bayarQR/notify.php
stat -c '%n inode=%i' "$LOCK"
ls -l "$BK"
echo "DEPLOY-A37-DEV2-OK"
