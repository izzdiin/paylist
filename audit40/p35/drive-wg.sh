#!/bin/bash
# Drive audit40 warganet staging di host laptopgrt2, flock singlewriter.
# Berkas php ada di /tmp/a40/ (di-scp dari VM). Tanpa produksi.
# Catatan: agen lain mengubah kode manual wg — drive ini tidak menyentuh
# berkas kode apa pun, hanya DB staging (backfill + indeks) + fixture.
set -u
cd /tmp/a40
LOCK=/var/lock/paylist-staging-singlewriter.lock
exec 8>"$LOCK"; flock -w 300 8 || { echo LOCK-BUSY; exit 3; }
BK=/usr/local/app/app-warganet-staging/backup-audit40-20261212
mkdir -p "$BK" || BK=/root/backup-audit40-20261212
mkdir -p "$BK"
echo "backup dir: $BK"
for f in backup-tables.php backfill-wg.php index-wg.php harness-wg.php; do
  docker cp "$f" warganet-staging:/tmp/a40-$f || exit 10
  docker exec warganet-staging php -l /tmp/a40-$f || exit 11
done
echo "sha paylist_match live: $(docker exec warganet-staging sha256sum /var/www/html/paylist/paylist_match.php)"
run(){ echo "=== $* ==="; docker exec warganet-staging php "$@"; echo "rc=$?"; }
run /tmp/a40-harness-wg.php state
run /tmp/a40-backfill-wg.php map
echo "=== backup skema+data tabel terkait ==="
docker exec warganet-staging php /tmp/a40-backup-tables.php wg pemasukan,payment,paylist_spent_claims,paylist_spent_amount_locks; echo "rc=$?"
docker cp warganet-staging:/tmp/a40-backup-wg.sql "$BK/a40-backup-wg.sql" && sha256sum "$BK/a40-backup-wg.sql" && ls -la "$BK"
run /tmp/a40-index-wg.php explain sebelum
run /tmp/a40-index-wg.php timing sebelum
run /tmp/a40-backfill-wg.php backfill
echo "=== backfill jalan kedua (idempoten) ==="
run /tmp/a40-backfill-wg.php backfill
run /tmp/a40-backfill-wg.php verify
run /tmp/a40-index-wg.php step1
run /tmp/a40-index-wg.php explain sesudah-step1
run /tmp/a40-index-wg.php step2
run /tmp/a40-index-wg.php explain sesudah-step2
run /tmp/a40-index-wg.php step3
run /tmp/a40-index-wg.php explain sesudah
run /tmp/a40-index-wg.php timing sesudah
run /tmp/a40-harness-wg.php setup
echo "=== backfill fixture legacy (run ketiga) ==="
run /tmp/a40-backfill-wg.php backfill
run /tmp/a40-harness-wg.php replay
run /tmp/a40-harness-wg.php cleanup
run /tmp/a40-backfill-wg.php verify
run /tmp/a40-harness-wg.php state
docker exec warganet-staging rm -f /tmp/a40-backup-tables.php /tmp/a40-backfill-wg.php /tmp/a40-index-wg.php /tmp/a40-harness-wg.php /tmp/a40-backup-wg.sql
flock -u 8; exec 8>&-
echo "DRIVE-WG-SELESAI"
