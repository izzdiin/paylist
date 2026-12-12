#!/bin/bash
# Drive audit40 deV2 di host stbjkt, di bawah flock singlewriter.
# Berkas php ada di /tmp/a40/ (di-scp dari VM). Tanpa produksi.
set -u
cd /tmp/a40
LOCK=/var/lock/paylist-staging-singlewriter.lock
exec 8>"$LOCK"; flock -w 300 8 || { echo LOCK-BUSY; exit 3; }
BK=/usr/local/app/deV2/backup-audit40-20261212
mkdir -p "$BK"
for f in backup-tables.php backfill-dev2.php index-dev2.php harness-dev2.php; do
  docker cp "$f" deV2:/tmp/a40-$f || exit 10
  docker exec deV2 php -l /tmp/a40-$f || exit 11
done
echo "sha qris_match live: $(docker exec deV2 sha256sum /var/www/html/bayarQR/qris_match.php)"
run(){ echo "=== $* ==="; docker exec deV2 php "$@"; echo "rc=$?"; }
run /tmp/a40-harness-dev2.php state
run /tmp/a40-backfill-dev2.php map
echo "=== backup skema+data tabel terkait ==="
docker exec deV2 php /tmp/a40-backup-tables.php dev2 pemasukan,proforma,qris_spent_claims; echo "rc=$?"
docker cp deV2:/tmp/a40-backup-dev2.sql "$BK/a40-backup-dev2.sql" && sha256sum "$BK/a40-backup-dev2.sql" && ls -la "$BK"
run /tmp/a40-index-dev2.php explain sebelum
run /tmp/a40-index-dev2.php timing sebelum
run /tmp/a40-backfill-dev2.php backfill
echo "=== backfill jalan kedua (idempoten) ==="
run /tmp/a40-backfill-dev2.php backfill
run /tmp/a40-backfill-dev2.php verify
run /tmp/a40-index-dev2.php step1
run /tmp/a40-index-dev2.php explain sesudah-step1
run /tmp/a40-index-dev2.php step2
run /tmp/a40-index-dev2.php explain sesudah-step2
run /tmp/a40-index-dev2.php step3
run /tmp/a40-index-dev2.php explain sesudah
run /tmp/a40-index-dev2.php timing sesudah
run /tmp/a40-harness-dev2.php setup
echo "=== backfill fixture legacy (run ketiga) ==="
run /tmp/a40-backfill-dev2.php backfill
run /tmp/a40-harness-dev2.php replay
run /tmp/a40-harness-dev2.php cleanup
run /tmp/a40-backfill-dev2.php verify
run /tmp/a40-harness-dev2.php state
docker exec deV2 rm -f /tmp/a40-backup-tables.php /tmp/a40-backfill-dev2.php /tmp/a40-index-dev2.php /tmp/a40-harness-dev2.php /tmp/a40-backup-dev2.sql
flock -u 8; exec 8>&-
echo "DRIVE-DEV2-SELESAI"
