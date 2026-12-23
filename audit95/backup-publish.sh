#!/bin/bash
# Audit95-A — publisher backup atomik no-clobber (DESAIN + iso staging).
# BELUM diterapkan ke standby/produksi. Penerapan BLOCKED izin owner.
#
# Memperbaiki cacat re-audit audit94 (PR #8 7848469312) pada cuplikan lama:
#   lsf lalu copyto tidak atomik; rc lsf tak dicek (gagal = terlihat kosong);
#   rc copyto sidecar tak dicek; arsip terupload sebelum sidecar;
#   tanpa verifikasi integritas remote.
#
# Kontrak fail-closed publisher ini:
#  1. Serialisasi publisher satu host: flock publish.lock dipegang selama
#     SELURUH publish (listing -> upload -> verifikasi -> marker).
#     Lock ini TERPISAH dari sync.lock audit94 (yang hanya baseline+dump);
#     urutan ambil: sync.lock dilepas dulu, baru publish.lock — tidak
#     pernah memegang keduanya, jadi tidak ada deadlock antar-lock.
#  2. Nama unik tahan tabrakan: mariadb-warganet-YYYYMMDD-HHMMSS-<128bit
#     acak /dev/urandom>.sql.gz. Tabrakan lintas host/rerun dalam detik
#     yang sama praktis mustahil; TIDAK bergantung pada rclone
#     --immutable (dukungan versi/backend box BELUM terverifikasi —
#     bila kelak terverifikasi, tambahkan sebagai lapis kedua, bukan
#     satu-satunya penjaga). Lokal diterbitkan via ln (no-clobber atomik).
#  3. rc SETIAP perintah remote dicek eksplisit: mkdir, lsf, tiap copyto,
#     tiap cat/download verifikasi. Satu saja nonzero = abort, exit
#     nonzero, TANPA marker selesai. Listing gagal != folder kosong.
#  4. Urutan upload: sidecar (.baseline.txt, .sha256) DULU, lalu arsip.
#     Arsip tanpa marker TIDAK dianggap backup sah (orphan tak lengkap).
#  5. Verifikasi remote sebelum marker: unduh balik arsip remote ke
#     berkas verify lokal, sha256 harus sama persis dengan lokal,
#     gzip -t lulus; isi sidecar remote (cat) harus sama dengan lokal.
#  6. Marker <nama>.complete diupload TERAKHIR (isi: nama, sha256,
#     sha256 baseline, timestamp) lalu di-cat balik dan dicocokkan.
#     Hanya arsip ber-marker yang sah untuk restore/retensi.
#  7. Arsip lama tidak pernah dihapus/ditimpa publisher ini. Nama tujuan
#     yang sudah ada di remote (arsip/sidecar/marker) = abort sebelum
#     upload apa pun. Orphan gagal verifikasi dibiarkan + dilaporkan;
#     pembersihannya keputusan owner terpisah, bukan otomatis.
#
# Pemakaian:
#   backup-publish.sh <stage_dir> <dump_part> <baseline_part> <remote_dir>
# Env:
#   RCLONE_BIN            biner rclone (default: rclone; iso: mock)
#   PUBLISH_LOCK          berkas lock (default: <stage_dir>/publish.lock)
#   PUBLISH_LOCK_TIMEOUT  detik flock -w (default: 900)
#   FORCE_SUFFIX          HANYA uji iso: paksa suffix (uji collision)
#   FORCE_TS              HANYA uji iso: paksa timestamp nama
# Keluar: 0 + baris "PUBLISHED <nama>" hanya bila marker terverifikasi.
set -u

STAGE_DIR="${1:?stage_dir}"; DUMP_PART="${2:?dump_part}"
BASE_PART="${3:?baseline_part}"; REMOTE_DIR="${4:?remote_dir}"
RCLONE_BIN="${RCLONE_BIN:-rclone}"
PUBLISH_LOCK="${PUBLISH_LOCK:-$STAGE_DIR/publish.lock}"
LOCK_TIMEOUT="${PUBLISH_LOCK_TIMEOUT:-900}"

fail() { echo "PUBLISH-FAIL $*" >&2; exit 1; }

mkdir -p "$STAGE_DIR" || fail "mkdir stage_dir gagal"
chmod 700 "$STAGE_DIR" 2>/dev/null || true
[ -f "$DUMP_PART" ] || fail "dump_part tidak ada: $DUMP_PART"
[ -f "$BASE_PART" ] || fail "baseline_part tidak ada: $BASE_PART"
gzip -t "$DUMP_PART" || fail "gzip -t dump lokal gagal"

# --- 1. serialisasi publisher (seluruh publish di dalam flock) ---
exec 8>"$PUBLISH_LOCK" || fail "buka publish.lock gagal"
flock -w "$LOCK_TIMEOUT" 8 || fail "flock publish timeout ${LOCK_TIMEOUT}s"
echo "publish-lock acquired pid=$$"

# --- 2. nama unik tahan tabrakan ---
TS="${FORCE_TS:-$(TZ=Asia/Jakarta date +%Y%m%d-%H%M%S)}"
if [ -n "${FORCE_SUFFIX:-}" ]; then
  SUFFIX="$FORCE_SUFFIX"
else
  SUFFIX=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
  [ "${#SUFFIX}" -eq 32 ] || fail "gagal ambil 128-bit acak"
fi
NAME="mariadb-warganet-$TS-$SUFFIX.sql.gz"
BASE_NAME="mariadb-warganet-$TS-$SUFFIX.baseline.txt"
SHA_NAME="$NAME.sha256"
MARKER_NAME="$NAME.complete"
ARC="$STAGE_DIR/$NAME"; BASE="$STAGE_DIR/$BASE_NAME"
SHAF="$STAGE_DIR/$SHA_NAME"; MARKER="$STAGE_DIR/$MARKER_NAME"

SHA=$(sha256sum "$DUMP_PART" | cut -d' ' -f1)
[ -n "$SHA" ] || fail "sha256 dump lokal gagal"
BASE_SHA=$(sha256sum "$BASE_PART" | cut -d' ' -f1)
printf '%s  %s\n' "$SHA" "$NAME" > "$SHAF.part" || fail "tulis sidecar sha gagal"
printf 'archive=%s\nsha256=%s\nbaseline=%s\nbaseline_sha256=%s\npublished_ts=%s\n' \
  "$NAME" "$SHA" "$BASE_NAME" "$BASE_SHA" "$TS" > "$MARKER.part" \
  || fail "tulis marker lokal gagal"

# terbit lokal no-clobber atomik (ln gagal bila tujuan sudah ada)
ln "$BASE_PART" "$BASE" 2>/dev/null || fail "no-clobber lokal: $BASE_NAME sudah ada"
ln "$SHAF.part" "$SHAF" 2>/dev/null || fail "no-clobber lokal: $SHA_NAME sudah ada"
ln "$DUMP_PART" "$ARC" 2>/dev/null || fail "no-clobber lokal: $NAME sudah ada"
ln "$MARKER.part" "$MARKER" 2>/dev/null || fail "no-clobber lokal: $MARKER_NAME sudah ada"
rm -f "$SHAF.part" "$MARKER.part"

# --- 3. listing remote: rc dicek, gagal != kosong ---
"$RCLONE_BIN" mkdir "$REMOTE_DIR"
rc=$?; [ $rc -eq 0 ] || fail "rclone mkdir rc=$rc"
LISTING=$("$RCLONE_BIN" lsf "$REMOTE_DIR")
rc=$?; [ $rc -eq 0 ] || fail "rclone lsf rc=$rc (listing gagal, abort; bukan folder kosong)"
for n in "$NAME" "$BASE_NAME" "$SHA_NAME" "$MARKER_NAME"; do
  if printf '%s\n' "$LISTING" | grep -Fxq "$n"; then
    fail "collision remote: $n sudah ada, tidak ditimpa, nol upload"
  fi
done

# --- 4. upload sidecar dulu, lalu arsip; rc tiap transfer dicek ---
"$RCLONE_BIN" copyto "$BASE" "$REMOTE_DIR/$BASE_NAME"
rc=$?; [ $rc -eq 0 ] || fail "copyto baseline rc=$rc (arsip TIDAK diupload, tanpa marker)"
"$RCLONE_BIN" copyto "$SHAF" "$REMOTE_DIR/$SHA_NAME"
rc=$?; [ $rc -eq 0 ] || fail "copyto sha256 sidecar rc=$rc (arsip TIDAK diupload, tanpa marker)"
"$RCLONE_BIN" copyto "$ARC" "$REMOTE_DIR/$NAME"
rc=$?; [ $rc -eq 0 ] || fail "copyto arsip rc=$rc (tanpa marker, orphan sidecar saja)"

# --- 5. verifikasi integritas remote sebelum marker ---
VERIFY="$STAGE_DIR/.verify-$$-$NAME"
"$RCLONE_BIN" copyto "$REMOTE_DIR/$NAME" "$VERIFY"
rc=$?; [ $rc -eq 0 ] || { rm -f "$VERIFY"; fail "unduh balik arsip remote rc=$rc (tanpa marker)"; }
REMOTE_SHA=$(sha256sum "$VERIFY" | cut -d' ' -f1)
if [ "$REMOTE_SHA" != "$SHA" ]; then
  rm -f "$VERIFY"
  fail "checksum mismatch remote=$REMOTE_SHA lokal=$SHA (tanpa marker, arsip remote TIDAK sah)"
fi
gzip -t "$VERIFY" || { rm -f "$VERIFY"; fail "gzip -t arsip remote gagal (tanpa marker)"; }
rm -f "$VERIFY"

# sidecar + baseline remote: unduh balik, banding byte-per-byte (cmp)
for pair in "$SHA_NAME:$SHAF" "$BASE_NAME:$BASE"; do
  rn="${pair%%:*}"; lf="${pair##*:}"
  vf="$STAGE_DIR/.verify-$$-$rn"
  "$RCLONE_BIN" copyto "$REMOTE_DIR/$rn" "$vf"
  rc=$?; [ $rc -eq 0 ] || { rm -f "$vf"; fail "unduh balik $rn rc=$rc (tanpa marker)"; }
  cmp -s "$vf" "$lf" || { rm -f "$vf"; fail "isi remote $rn beda dari lokal (tanpa marker)"; }
  rm -f "$vf"
done

# --- 6. marker selesai TERAKHIR, lalu verifikasi balik ---
"$RCLONE_BIN" copyto "$MARKER" "$REMOTE_DIR/$MARKER_NAME"
rc=$?; [ $rc -eq 0 ] || fail "copyto marker rc=$rc (backup TIDAK dinyatakan selesai)"
VF="$STAGE_DIR/.verify-$$-$MARKER_NAME"
"$RCLONE_BIN" copyto "$REMOTE_DIR/$MARKER_NAME" "$VF"
rc=$?; [ $rc -eq 0 ] || { rm -f "$VF"; fail "unduh balik marker rc=$rc"; }
cmp -s "$VF" "$MARKER" || { rm -f "$VF"; fail "isi marker remote beda dari lokal"; }
rm -f "$VF"

echo "PUBLISHED $NAME sha256=$SHA"
exit 0
