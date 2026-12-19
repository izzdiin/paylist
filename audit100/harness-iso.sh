#!/bin/bash
# Audit100-B harness iso: permission patch + apply + model writer.
# Sandbox lokal saja; stub ssh/mysql/rclone/docker. Nol SSH, nol remote.
set -u
cd "$(dirname "$0")"
SB=$(mktemp -d /tmp/audit100-iso.XXXXXX)
trap 'rm -rf "$SB"' EXIT
PASS=0; FAIL=0
ok()  { PASS=$((PASS+1)); echo "PASS $1"; }
bad() { FAIL=$((FAIL+1)); echo "FAIL $1"; }
mode() { stat -c %a "$1"; }
chk() { if [ "$2" = "$3" ]; then ok "$1 ($3)"; else bad "$1: mau $2 dapat $3"; fi }

mkdir -p "$SB/stub"
cat > "$SB/stub/ssh" <<'EOF'
#!/bin/bash
case "$*" in
  *sync-dump*) for i in $(seq 1 39); do echo "CREATE TABLE t$i (id int);"; done
               echo "-- Dump completed on iso" ;;
  *) echo OK ;;
esac
EOF
cat > "$SB/stub/mysql" <<'EOF'
#!/bin/bash
case "$*" in
  *MAX\(UPDATE_TIME\)*) echo 0 ;;
  *COUNT*) echo 39 ;;
  *) exit 0 ;;
esac
EOF
cat > "$SB/stub/rclone" <<'EOF'
#!/bin/bash
case "$1" in
  rcat) cat >/dev/null ;;
  lsf) exit 0 ;;
  *) exit 0 ;;
esac
EOF
cat > "$SB/stub/docker" <<'EOF'
#!/bin/bash
exit 0
EOF
cat > "$SB/stub/mysqldump" <<'EOF'
#!/bin/bash
echo "-- iso dump"
EOF
cat > "$SB/stub/crontab" <<'EOF'
#!/bin/bash
echo "# iso crontab"
EOF
cat > "$SB/stub/systemctl" <<'EOF'
#!/bin/bash
echo "iso.service loaded"
EOF
cat > "$SB/stub/tar" <<'EOF'
#!/bin/bash
echo "iso-tar"
EOF
chmod +x "$SB/stub"/*

# Salinan iso: hanya path/PATH dialihkan ke sandbox, isi lain persis.
iso_copy() { # src dst logpath stagepath
  sed -e "s|^PATH=.*|PATH=$SB/stub:/usr/local/bin:/usr/bin:/bin|" \
      -e "s|^LOG=.*|LOG=$3|" \
      -e "s|^STAGE=.*|STAGE=$4|" \
      -e "s|^export RCLONE_CONFIG=.*|export RCLONE_CONFIG=$SB/rclone.conf|" \
      "$1" > "$2"
  chmod +x "$2"
}
seed_sync() { # dir
  mkdir -p "$1/stage" "$1/log"
  chmod 755 "$1/stage"
  echo "dump-lama" > "$1/stage/warganet.sql"
  echo "prev-lama" > "$1/stage/warganet.prev.sql"
  echo 1000000000 > "$1/stage/last-sync-epoch"
  : > "$1/stage/sync.lock"
  seq 1 2100 > "$1/log/sync.log"
  chmod 644 "$1/stage"/* "$1/log/sync.log"
}

echo "== S1 reproduksi kode lama: mode bocor bertahan =="
seed_sync "$SB/s1"
iso_copy orig/sync-from-laptopgrt.sh "$SB/s1/sync.sh" "$SB/s1/log/sync.log" "$SB/s1/stage"
umask 022; bash "$SB/s1/sync.sh" >/dev/null 2>&1; rc=$?
chk "S1 sync lama rc" 0 "$rc"
chk "S1 stage lama" 755 "$(mode "$SB/s1/stage")"
chk "S1 dump baru lama" 644 "$(mode "$SB/s1/stage/warganet.sql")"
chk "S1 prev lama" 644 "$(mode "$SB/s1/stage/warganet.prev.sql")"
chk "S1 log lama" 644 "$(mode "$SB/s1/log/sync.log")"

echo "== S2 patch: satu run sync menutup semua mode =="
seed_sync "$SB/s2"
iso_copy patched/sync-from-laptopgrt.sh "$SB/s2/sync.sh" "$SB/s2/log/sync.log" "$SB/s2/stage"
umask 022; bash "$SB/s2/sync.sh" >/dev/null 2>&1; rc=$?
chk "S2 sync patch rc" 0 "$rc"
chk "S2 stage" 700 "$(mode "$SB/s2/stage")"
chk "S2 dump" 600 "$(mode "$SB/s2/stage/warganet.sql")"
chk "S2 prev hasil mv" 600 "$(mode "$SB/s2/stage/warganet.prev.sql")"
chk "S2 state" 600 "$(mode "$SB/s2/stage/last-sync-epoch")"
chk "S2 lock" 600 "$(mode "$SB/s2/stage/sync.lock")"
chk "S2 log sesudah truncasi mv" 600 "$(mode "$SB/s2/log/sync.log")"
chk "S2 prev isi dump lama" "dump-lama" "$(cat "$SB/s2/stage/warganet.prev.sql")"
grep -q "Dump completed" "$SB/s2/stage/warganet.sql" && ok "S2 dump baru utuh" || bad "S2 dump baru"
echo "== S3 run kedua patch: rotasi prev tetap privat =="
bash "$SB/s2/sync.sh" >/dev/null 2>&1; rc=$?
chk "S3 rc" 0 "$rc"
chk "S3 dump" 600 "$(mode "$SB/s2/stage/warganet.sql")"
chk "S3 prev" 600 "$(mode "$SB/s2/stage/warganet.prev.sql")"
chk "S3 stage" 700 "$(mode "$SB/s2/stage")"

echo "== B1/B2 backup log =="
mkdir -p "$SB/b1" "$SB/b2"
seq 1 2100 > "$SB/b1/backup.log"; chmod 644 "$SB/b1/backup.log"
iso_copy orig/backup-to-drive.sh "$SB/b1/backup.sh" "$SB/b1/backup.log" "$SB/b1"
umask 022; bash "$SB/b1/backup.sh" >/dev/null 2>&1; rc=$?
chk "B1 backup lama rc" 0 "$rc"
chk "B1 log lama" 644 "$(mode "$SB/b1/backup.log")"
seq 1 2100 > "$SB/b2/backup.log"; chmod 644 "$SB/b2/backup.log"
iso_copy patched/backup-to-drive.sh "$SB/b2/backup.sh" "$SB/b2/backup.log" "$SB/b2"
umask 022; bash "$SB/b2/backup.sh" >/dev/null 2>&1; rc=$?
chk "B2 backup patch rc" 0 "$rc"
chk "B2 log patch" 600 "$(mode "$SB/b2/backup.log")"

echo "== A apply script iso =="
mkdir -p "$SB/abin" "$SB/astage" "$SB/alog"
cp orig/sync-from-laptopgrt.sh orig/backup-to-drive.sh "$SB/abin/"
chmod 755 "$SB/abin"/*.sh; chmod 755 "$SB/astage"
echo x > "$SB/astage/warganet.sql"; echo x > "$SB/astage/warganet.prev.sql"
echo 1 > "$SB/astage/last-sync-epoch"; : > "$SB/astage/sync.lock"
echo x > "$SB/alog/sync.log"; echo x > "$SB/alog/backup.log"
chmod 644 "$SB/astage"/* "$SB/alog"/*
export A100_BIN_DIR="$SB/abin" A100_STAGE="$SB/astage" \
  A100_LOG_SYNC="$SB/alog/sync.log" A100_LOG_BACKUP="$SB/alog/backup.log" \
  A100_PATCHED_DIR="$PWD/patched" A100_EXPECT_HOST="" A100_SKIP_PROC_CHECK=1
bash apply-permission.sh > "$SB/dry.log" 2>&1; rc=$?
chk "A1 dry-run rc" 0 "$rc"
chk "A1 dry-run nol mutasi stage" 755 "$(mode "$SB/astage")"
bash apply-permission.sh --apply > "$SB/noapp.log" 2>&1; rc=$?
chk "A2 apply tanpa izin owner ditolak rc" 2 "$rc"
chk "A2 nol mutasi" 755 "$(mode "$SB/astage")"
A100_OWNER_APPROVED=permission-only bash apply-permission.sh --apply > "$SB/apply.log" 2>&1; rc=$?
chk "A3 apply rc" 0 "$rc"
chk "A3 stage" 700 "$(mode "$SB/astage")"
chk "A3 dump" 600 "$(mode "$SB/astage/warganet.sql")"
chk "A3 log sync" 600 "$(mode "$SB/alog/sync.log")"
chk "A3 log backup" 600 "$(mode "$SB/alog/backup.log")"
ls "$SB/abin"/*.bak-audit100-* >/dev/null 2>&1 && ok "A3 .bak dibuat" || bad "A3 .bak"
chk "A3 hash sync terpasang" "$(sha256sum patched/sync-from-laptopgrt.sh | cut -d' ' -f1)" \
    "$(sha256sum "$SB/abin/sync-from-laptopgrt.sh" | cut -d' ' -f1)"
sleep 1
A100_OWNER_APPROVED=permission-only bash apply-permission.sh --apply > "$SB/apply2.log" 2>&1; rc=$?
chk "A4 apply ulang idempoten rc" 0 "$rc"
echo "# tamper" >> "$SB/abin/sync-from-laptopgrt.sh"
A100_OWNER_APPROVED=permission-only bash apply-permission.sh --apply > "$SB/apply3.log" 2>&1; rc=$?
chk "A5 hash tak dikenal ditolak rc" 2 "$rc"
unset A100_BIN_DIR A100_STAGE A100_LOG_SYNC A100_LOG_BACKUP A100_PATCHED_DIR A100_EXPECT_HOST A100_SKIP_PROC_CHECK

echo "== D cakupan diff hanya permission =="
if grep -E '^[+-]' permission.patch | grep -vE '^(\+\+\+|---)' \
     | grep -qvE 'umask 077|chmod (700|600)|Audit100-B|Direktori lama|Berkas lama|Log lama|append tidak|for f in|done|\[ -e|mv "\$DUMP"'; then
  bad "D1 ada baris diff di luar permission"
else ok "D1 diff hanya umask/chmod/komentar/loop"; fi
grep -E '^\+' permission.patch | grep -vE '^\+\s*#' | grep -cE 'purge|rcat|cron' | grep -qx 0 \
  && ok "D2 nol retensi/remote/cron baru" || bad "D2 retensi/remote/cron"

echo "== W model writer eksklusif (mock direktori bersama) =="
mkdir -p "$SB/remote"
NAME="mariadb-warganet-20261219-130500-0123456789abcdef0123456789abcdef.sql.gz"
echo "dump-sah" | gzip > "$SB/remote/$NAME"
echo "baseline" > "$SB/remote/${NAME%.sql.gz}.baseline.txt"
SHA=$(sha256sum "$SB/remote/$NAME" | cut -d' ' -f1)
BSHA=$(sha256sum "$SB/remote/${NAME%.sql.gz}.baseline.txt" | cut -d' ' -f1)
echo "$SHA  $NAME" > "$SB/remote/$NAME.sha256"
printf 'format=1\narchive=%s\nsha256=%s\nbaseline=%s\nbaseline_sha256=%s\npublished_ts=20261219-130500\n' \
  "$NAME" "$SHA" "${NAME%.sql.gz}.baseline.txt" "$BSHA" > "$SB/remote/$NAME.complete"
bash ../audit96-work/backup-validate.sh "$SB/remote" "$NAME" >/dev/null 2>&1; rc=$?
chk "W1 validator terima arsip sah" 0 "$rc"
# Writer B: pemegang token sama, tanpa flag/lock writer A. Model backend
# tanpa immutability (features Purge/Copy/Move=true): overwrite berhasil.
echo "dump-ditimpa" | gzip > "$SB/remote/$NAME"
bash ../audit96-work/backup-validate.sh "$SB/remote" "$NAME" >/dev/null 2>&1; rc=$?
[ "$rc" -ne 0 ] && ok "W2 overwrite writer-B terdeteksi validator (deteksi, bukan pencegahan)" \
  || bad "W2 validator lolos sesudah overwrite"
rm "$SB/remote/$NAME.complete"
bash ../audit96-work/backup-validate.sh "$SB/remote" "$NAME" >/dev/null 2>&1; rc=$?
[ "$rc" -ne 0 ] && ok "W3 purge marker writer-B membuat arsip tak sah" || bad "W3 marker hilang lolos"

echo "== L baseline SQL =="
if grep -v '^--' baseline-agregat.sql | grep -qiE 'nama_pelanggan|no_hp|raw_text|raw_title|payload|alamat|email|password'; then
  bad "L1 baseline memuat kolom PII"
else ok "L1 baseline tanpa kolom PII"; fi
if grep -v '^--' baseline-agregat.sql | grep -qiE 'now\(\)|rand\(\)|uuid'; then
  bad "L2 baseline nondeterministik"
else ok "L2 baseline deterministik"; fi

echo "TOTAL PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
