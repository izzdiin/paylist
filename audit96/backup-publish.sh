#!/bin/bash
# Audit96-B — publisher backup: kontrak penyelesaian (completion contract)
# terkoreksi dari audit95. DESAIN + iso staging saja; BELUM diterapkan ke
# standby/produksi. Penerapan butuh izin owner terpisah.
#
# Gap re-audit audit95 (PR #8 7860310671) yang diperbaiki di sini:
#   audit95 me-link .complete LOKAL sebelum lsf/upload/verifikasi remote.
#   MOCK_FAIL_LSF=1        -> rc=1 tapi 1 .complete lokal (nol upload).
#   MOCK_CORRUPT_SUFFIX=.complete
#                          -> rc=1 tapi 1 .complete remote korup.
#   Keberadaan berkas .complete saja bukan bukti selesai, dan konsumen
#   belum memvalidasi marker (validator terpisah: backup-validate.sh).
#
# Kontrak fail-closed publisher ini:
#  1. Serialisasi publisher satu host: flock eksklusif publish.lock
#     dipegang selama SELURUH publish (snapshot -> listing -> upload ->
#     verifikasi -> marker). Lock terpisah dari sync.lock; tidak pernah
#     memegang keduanya.
#  2. Permission privat: umask 077, stage_dir 700, semua berkas lokal
#     hasil publish 600, lock 600, direktori snapshot per-run 700.
#  3. Input per-run immutable snapshot unik: dump+baseline disalin SEKALI
#     ke direktori snapshot unik per-run (.run-<128bit acak>) di dalam
#     stage, lalu dibuat read-only (400). Semua hash/upload/verifikasi
#     memakai snapshot itu, BUKAN berkas .part bersama yang bisa berubah
#     atau dipakai ulang sesudah lock dilepas. Snapshot dibuang hanya
#     sesudah publish terkonfirmasi; pada kegagalan dipertahankan untuk
#     forensik dan path-nya dilaporkan.
#  4. Nama unik tahan tabrakan: mariadb-warganet-YYYYMMDD-HHMMSS-<128bit
#     acak>.sql.gz. Nama acak = penghindar tabrakan, BUKAN no-clobber
#     atomik remote sejati; immutability backend / kontrak penulis
#     eksklusif tetap harus diverifikasi sebelum run standby sungguhan.
#     Lokal diterbitkan via ln (no-clobber atomik).
#  5. Marker lokal NON-complete selama proses: manifest ditulis sebagai
#     <nama>.prepared. .complete LOKAL hanya dibuat (ln dari .prepared)
#     SESUDAH marker remote terupload DAN readback-nya cocok byte-per-
#     byte. Kegagalan di tahap mana pun sebelum itu = nol .complete
#     lokal; .prepared yang tertinggal bukan bukti backup sah.
#  6. rc SETIAP perintah remote dicek eksplisit: mkdir, lsf, tiap copyto
#     upload, tiap copyto readback. Listing gagal != folder kosong.
#     Nama tujuan yang sudah ada di remote = abort sebelum upload.
#  7. Urutan upload: sidecar (.baseline.txt, .sha256) dulu, lalu arsip,
#     verifikasi readback arsip (sha256+gzip) dan sidecar (cmp), marker
#     .complete TERAKHIR, lalu readback marker (cmp).
#  8. Publikasi marker ambigu/korup/readback gagal = FAIL CLOSED:
#     exit nonzero, laporkan orphan/unknown (MARKER-UNKNOWN /
#     MARKER-CORRUPT + nama remote), TANPA hapus otomatis dan TANPA
#     retry otomatis. Orphan dibiarkan; pembersihan keputusan owner.
#     Arsip lama tidak pernah dihapus/ditimpa publisher ini.
#  9. Konsumen (restore/retensi) WAJIB memvalidasi dengan
#     backup-validate.sh; keberadaan .complete saja tidak cukup.
#
# Pemakaian:
#   backup-publish.sh <stage_dir> <dump_part> <baseline_part> <remote_dir>
# Env:
#   RCLONE_BIN            biner rclone (default: rclone; iso: mock)
#   PUBLISH_LOCK          berkas lock (default: <stage_dir>/publish.lock)
#   PUBLISH_LOCK_TIMEOUT  detik flock -w (default: 900)
#   FORCE_SUFFIX          HANYA uji iso: paksa suffix 32 hex (collision)
#   FORCE_TS              HANYA uji iso: paksa timestamp nama
# Keluar: 0 + baris "PUBLISHED <nama>" hanya bila marker remote
# terupload, readback cocok, dan .complete lokal terbuat.
set -u
umask 077

STAGE_DIR="${1:?stage_dir}"; DUMP_PART="${2:?dump_part}"
BASE_PART="${3:?baseline_part}"; REMOTE_DIR="${4:?remote_dir}"
RCLONE_BIN="${RCLONE_BIN:-rclone}"
PUBLISH_LOCK="${PUBLISH_LOCK:-$STAGE_DIR/publish.lock}"
LOCK_TIMEOUT="${PUBLISH_LOCK_TIMEOUT:-900}"

PREPARED=""; SNAP_DIR=""; MARKER_NAME=""
fail() {
  echo "PUBLISH-FAIL $*" >&2
  [ -n "$PREPARED" ] && echo "PUBLISH-STATE prepared=$PREPARED complete_local=ABSENT" >&2
  [ -n "$SNAP_DIR" ] && echo "PUBLISH-STATE snapshot=$SNAP_DIR (dipertahankan untuk forensik)" >&2
  exit 1
}

[ -L "$STAGE_DIR" ] && fail "stage_dir symlink ditolak: $STAGE_DIR"
mkdir -p "$STAGE_DIR" || fail "mkdir stage_dir gagal"
chmod 700 "$STAGE_DIR" || fail "chmod 700 stage_dir gagal"
for f in "$DUMP_PART" "$BASE_PART"; do
  [ -L "$f" ] && fail "input symlink ditolak: $f"
  [ -f "$f" ] || fail "input tidak ada: $f"
done

# --- 1. serialisasi publisher (seluruh publish di dalam flock) ---
exec 8>"$PUBLISH_LOCK" || fail "buka publish.lock gagal"
chmod 600 "$PUBLISH_LOCK" 2>/dev/null || true
flock -w "$LOCK_TIMEOUT" 8 || fail "flock publish timeout ${LOCK_TIMEOUT}s"
echo "publish-lock acquired pid=$$"

# --- 2. nama unik tahan tabrakan ---
TS="${FORCE_TS:-$(TZ=Asia/Jakarta date +%Y%m%d-%H%M%S)}"
echo "$TS" | grep -Eq '^[0-9]{8}-[0-9]{6}$' || fail "timestamp tidak valid: $TS"
if [ -n "${FORCE_SUFFIX:-}" ]; then
  SUFFIX="$FORCE_SUFFIX"
else
  SUFFIX=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
fi
echo "$SUFFIX" | grep -Eq '^[0-9a-f]{32}$' || fail "suffix bukan 32 hex: $SUFFIX"
NAME="mariadb-warganet-$TS-$SUFFIX.sql.gz"
BASE_NAME="mariadb-warganet-$TS-$SUFFIX.baseline.txt"
SHA_NAME="$NAME.sha256"
MARKER_NAME="$NAME.complete"
PREPARED_NAME="$NAME.prepared"
ARC="$STAGE_DIR/$NAME"; BASE="$STAGE_DIR/$BASE_NAME"
SHAF="$STAGE_DIR/$SHA_NAME"; MARKER="$STAGE_DIR/$MARKER_NAME"
PREPARED="$STAGE_DIR/$PREPARED_NAME"

# --- 3. snapshot input immutable unik per-run ---
RUN_ID=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
[ "${#RUN_ID}" -eq 32 ] || fail "gagal ambil run-id acak"
SNAP_DIR="$STAGE_DIR/.run-$RUN_ID"
mkdir "$SNAP_DIR" || fail "mkdir snapshot per-run gagal (tabrakan run-id?)"
chmod 700 "$SNAP_DIR" || fail "chmod 700 snapshot gagal"
SNAP_DUMP="$SNAP_DIR/dump.sql.gz"; SNAP_BASE="$SNAP_DIR/baseline.txt"
cp "$DUMP_PART" "$SNAP_DUMP" || fail "snapshot dump gagal"
cp "$BASE_PART" "$SNAP_BASE" || fail "snapshot baseline gagal"
chmod 400 "$SNAP_DUMP" "$SNAP_BASE" || fail "chmod 400 snapshot gagal"
gzip -t "$SNAP_DUMP" || fail "gzip -t snapshot dump gagal"
SHA=$(sha256sum "$SNAP_DUMP" | cut -d' ' -f1)
BASE_SHA=$(sha256sum "$SNAP_BASE" | cut -d' ' -f1)
[ -n "$SHA" ] && [ -n "$BASE_SHA" ] || fail "sha256 snapshot gagal"
echo "snapshot run=$RUN_ID sha256=$SHA baseline_sha256=$BASE_SHA"

# --- 4. terbit lokal no-clobber; marker lokal .prepared, BUKAN .complete ---
publish_local() { # $1=src $2=dst
  local tmp="$SNAP_DIR/.tmp-$(basename "$2")"
  cp "$1" "$tmp" || fail "salin lokal $2 gagal"
  chmod 600 "$tmp" || fail "chmod 600 $2 gagal"
  ln "$tmp" "$2" 2>/dev/null || { rm -f "$tmp"; fail "no-clobber lokal: $(basename "$2") sudah ada"; }
  rm -f "$tmp"
}
publish_local "$SNAP_BASE" "$BASE"
publish_local "$SNAP_DUMP" "$ARC"
printf '%s  %s\n' "$SHA" "$NAME" > "$SNAP_DIR/.tmp-sha" || fail "tulis sidecar sha gagal"
publish_local "$SNAP_DIR/.tmp-sha" "$SHAF"
printf 'format=1\narchive=%s\nsha256=%s\nbaseline=%s\nbaseline_sha256=%s\npublished_ts=%s\n' \
  "$NAME" "$SHA" "$BASE_NAME" "$BASE_SHA" "$TS" > "$SNAP_DIR/.tmp-marker" \
  || fail "tulis manifest marker gagal"
publish_local "$SNAP_DIR/.tmp-marker" "$PREPARED"
[ ! -e "$MARKER" ] || fail ".complete lokal sudah ada sebelum konfirmasi remote: $MARKER_NAME"
echo "prepared $PREPARED_NAME (belum complete)"

# --- 5. listing remote: rc dicek, gagal != kosong ---
"$RCLONE_BIN" mkdir "$REMOTE_DIR"
rc=$?; [ $rc -eq 0 ] || fail "rclone mkdir rc=$rc"
LISTING=$("$RCLONE_BIN" lsf "$REMOTE_DIR")
rc=$?; [ $rc -eq 0 ] || fail "rclone lsf rc=$rc (listing gagal, abort; bukan folder kosong, nol upload, nol .complete lokal+remote)"
for n in "$NAME" "$BASE_NAME" "$SHA_NAME" "$MARKER_NAME" "$PREPARED_NAME"; do
  if printf '%s\n' "$LISTING" | grep -Fxq "$n"; then
    fail "collision remote: $n sudah ada, tidak ditimpa, nol upload"
  fi
done

# --- 6. upload sidecar dulu, lalu arsip; rc tiap transfer dicek ---
"$RCLONE_BIN" copyto "$BASE" "$REMOTE_DIR/$BASE_NAME"
rc=$?; [ $rc -eq 0 ] || fail "copyto baseline rc=$rc (arsip TIDAK diupload, tanpa marker)"
"$RCLONE_BIN" copyto "$SHAF" "$REMOTE_DIR/$SHA_NAME"
rc=$?; [ $rc -eq 0 ] || fail "copyto sha256 sidecar rc=$rc (arsip TIDAK diupload, tanpa marker)"
"$RCLONE_BIN" copyto "$ARC" "$REMOTE_DIR/$NAME"
rc=$?; [ $rc -eq 0 ] || fail "copyto arsip rc=$rc (tanpa marker, orphan sidecar saja)"

# --- 7. verifikasi integritas remote sebelum marker ---
VERIFY="$SNAP_DIR/verify-archive"
"$RCLONE_BIN" copyto "$REMOTE_DIR/$NAME" "$VERIFY"
rc=$?; [ $rc -eq 0 ] || fail "readback arsip remote rc=$rc (tanpa marker)"
REMOTE_SHA=$(sha256sum "$VERIFY" | cut -d' ' -f1)
[ "$REMOTE_SHA" = "$SHA" ] \
  || fail "checksum mismatch remote=$REMOTE_SHA lokal=$SHA (tanpa marker, arsip remote TIDAK sah, orphan dibiarkan)"
gzip -t "$VERIFY" || fail "gzip -t arsip remote gagal (tanpa marker)"
rm -f "$VERIFY"
for pair in "$SHA_NAME:$SHAF" "$BASE_NAME:$BASE"; do
  rn="${pair%%:*}"; lf="${pair##*:}"
  vf="$SNAP_DIR/verify-$rn"
  "$RCLONE_BIN" copyto "$REMOTE_DIR/$rn" "$vf"
  rc=$?; [ $rc -eq 0 ] || fail "readback $rn rc=$rc (tanpa marker)"
  cmp -s "$vf" "$lf" || fail "isi remote $rn beda dari lokal (tanpa marker, orphan dibiarkan)"
  rm -f "$vf"
done

# --- 8. marker remote TERAKHIR; ambigu/korup = fail closed, tanpa
#        hapus otomatis, tanpa retry otomatis ---
"$RCLONE_BIN" copyto "$PREPARED" "$REMOTE_DIR/$MARKER_NAME"
rc=$?; [ $rc -eq 0 ] || fail "MARKER-UNKNOWN copyto marker rc=$rc remote=$REMOTE_DIR/$MARKER_NAME (keadaan marker remote tidak diketahui, backup TIDAK dinyatakan selesai, tanpa hapus/retry otomatis)"
VF="$SNAP_DIR/verify-marker"
"$RCLONE_BIN" copyto "$REMOTE_DIR/$MARKER_NAME" "$VF"
rc=$?; [ $rc -eq 0 ] || fail "MARKER-UNKNOWN readback marker rc=$rc remote=$REMOTE_DIR/$MARKER_NAME (marker mungkin terupload tapi tidak terkonfirmasi, backup TIDAK dinyatakan selesai, orphan dilaporkan tanpa hapus/retry otomatis)"
cmp -s "$VF" "$PREPARED" \
  || fail "MARKER-CORRUPT isi marker remote beda dari manifest lokal remote=$REMOTE_DIR/$MARKER_NAME (fail closed, orphan marker korup dibiarkan tanpa hapus/retry otomatis, konsumen wajib menolak)"
rm -f "$VF"

# --- 9. konfirmasi remote lengkap: baru .complete lokal dibuat ---
ln "$PREPARED" "$MARKER" 2>/dev/null \
  || fail "MARKER-UNKNOWN marker remote terkonfirmasi tapi .complete lokal gagal dibuat (sudah ada?): $MARKER_NAME"
rm -f "$PREPARED"
rm -rf "$SNAP_DIR"
SNAP_DIR=""; PREPARED=""
echo "PUBLISHED $NAME sha256=$SHA"
exit 0
