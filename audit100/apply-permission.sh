#!/bin/bash
# Audit100-B apply permission minimal — DISIAPKAN, BELUM DIJALANKAN di standby.
# Default: dry-run read-only. Apply hanya dengan izin owner eksplisit:
#   A100_OWNER_APPROVED=permission-only bash apply-permission.sh --apply
# Cakupan: ganti 2 skrip dengan versi umask/chmod (hash terpin), .bak dulu
# di direktori yang sama (luar webroot), chmod artefak lama. TIDAK mengubah
# logika sync/backup, retensi, cron, remote, atau produksi.
set -u
BIN_DIR=${A100_BIN_DIR:-/usr/local/bin}
STAGE=${A100_STAGE:-/var/tmp/sync}
LOG_SYNC=${A100_LOG_SYNC:-/var/log/laptopgrt-sync.log}
LOG_BACKUP=${A100_LOG_BACKUP:-/var/log/backup-to-drive.log}
PATCHED_DIR=${A100_PATCHED_DIR:-$(dirname "$0")/patched}
EXPECT_HOST=${A100_EXPECT_HOST-laptopgrt2}

SYNC_ORIG=c000b0a8450615daaf168d9a068578268735f009b39c371530df2524c607db2b
SYNC_NEW=d68a61d8fba07dc0be474cd3eca3afb16ff7260cd27f6d01a2a56de2c20afaff
BACK_ORIG=6cbe608038b56601afd03b0c4e1bd57ba3a4e5337c9072a9b3ae2f2f09d85170
BACK_NEW=82707f207767ccf78c4af7d08e2cc517f8b8f1c4c071c96a85f2d6e9480ea0dc

hash() { sha256sum "$1" 2>/dev/null | cut -d' ' -f1; }
show() { stat -c '%a %U:%G %s %n' "$@" 2>&1; }

echo "host=$(hostname) bin=$BIN_DIR stage=$STAGE"
show "$BIN_DIR/sync-from-laptopgrt.sh" "$BIN_DIR/backup-to-drive.sh" \
     "$STAGE" "$STAGE/warganet.sql" "$STAGE/warganet.prev.sql" \
     "$STAGE/last-sync-epoch" "$STAGE/sync.lock" "$LOG_SYNC" "$LOG_BACKUP" || true
echo "sync hash=$(hash "$BIN_DIR/sync-from-laptopgrt.sh")"
echo "backup hash=$(hash "$BIN_DIR/backup-to-drive.sh")"

if [ "${1:-}" != "--apply" ]; then
  echo "DRY-RUN: nol mutasi. Apply butuh --apply + A100_OWNER_APPROVED=permission-only"
  exit 0
fi
[ "${A100_OWNER_APPROVED:-}" = "permission-only" ] || {
  echo "TOLAK: A100_OWNER_APPROVED=permission-only belum diset owner"; exit 2; }
[ -z "$EXPECT_HOST" ] || [ "$(hostname)" = "$EXPECT_HOST" ] || {
  echo "TOLAK: hostname bukan $EXPECT_HOST"; exit 2; }
if [ "${A100_SKIP_PROC_CHECK:-0}" != "1" ]; then
  if pgrep -f 'backup-to-drive|sync-from-laptopgrt|rclone' >/dev/null; then
    echo "TOLAK: proses backup/sync/rclone berjalan; tunggu jendela tenang"; exit 2
  fi
fi
# Pin hash: hanya dari baseline terverifikasi atau sudah terpatch (idempoten).
case "$(hash "$BIN_DIR/sync-from-laptopgrt.sh")" in
  "$SYNC_ORIG"|"$SYNC_NEW") ;;
  *) echo "TOLAK: hash sync tak dikenal, jangan timpa"; exit 2;;
esac
case "$(hash "$BIN_DIR/backup-to-drive.sh")" in
  "$BACK_ORIG"|"$BACK_NEW") ;;
  *) echo "TOLAK: hash backup tak dikenal, jangan timpa"; exit 2;;
esac
[ "$(hash "$PATCHED_DIR/sync-from-laptopgrt.sh")" = "$SYNC_NEW" ] || {
  echo "TOLAK: patched sync hash mismatch"; exit 2; }
[ "$(hash "$PATCHED_DIR/backup-to-drive.sh")" = "$BACK_NEW" ] || {
  echo "TOLAK: patched backup hash mismatch"; exit 2; }
bash -n "$PATCHED_DIR/sync-from-laptopgrt.sh" && bash -n "$PATCHED_DIR/backup-to-drive.sh" || {
  echo "TOLAK: bash -n gagal"; exit 2; }

TS=$(date +%Y%m%d-%H%M%S)
for f in sync-from-laptopgrt.sh backup-to-drive.sh; do
  bak="$BIN_DIR/$f.bak-audit100-$TS"
  [ ! -e "$bak" ] || { echo "TOLAK: $bak sudah ada"; exit 2; }
  cp -p "$BIN_DIR/$f" "$bak" || exit 1
  echo "bak: $bak"
  # Install atomik via rename satu filesystem: proses berjalan (bila ada)
  # tetap memegang inode lama, tidak membaca skrip setengah tertimpa.
  tmp="$BIN_DIR/.$f.audit100.$$"
  cp "$PATCHED_DIR/$f" "$tmp" && chmod 755 "$tmp" && mv "$tmp" "$BIN_DIR/$f" || exit 1
done
[ -d "$STAGE" ] && chmod 700 "$STAGE"
for f in "$STAGE/warganet.sql" "$STAGE/warganet.prev.sql" \
         "$STAGE/last-sync-epoch" "$STAGE/sync.lock" "$LOG_SYNC" "$LOG_BACKUP"; do
  [ -e "$f" ] && chmod 600 "$f"
done
bash -n "$BIN_DIR/sync-from-laptopgrt.sh" && bash -n "$BIN_DIR/backup-to-drive.sh" || exit 1
echo "== sesudah =="
show "$BIN_DIR/sync-from-laptopgrt.sh" "$BIN_DIR/backup-to-drive.sh" \
     "$STAGE" "$STAGE/warganet.sql" "$STAGE/warganet.prev.sql" \
     "$STAGE/last-sync-epoch" "$STAGE/sync.lock" "$LOG_SYNC" "$LOG_BACKUP" || true
echo "sync hash=$(hash "$BIN_DIR/sync-from-laptopgrt.sh")"
echo "backup hash=$(hash "$BIN_DIR/backup-to-drive.sh")"
echo "rollback: cp -p $BIN_DIR/sync-from-laptopgrt.sh.bak-audit100-$TS $BIN_DIR/sync-from-laptopgrt.sh (dan backup-to-drive.sh), lalu chmod mode lama bila perlu"
echo "verifikasi berikut: tunggu satu run sync terjadwal, cek dump/prev/log tetap 600 dan stage 700"
