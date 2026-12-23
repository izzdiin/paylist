#!/bin/bash
# Audit96-B — validator konsumen backup (restore/retensi).
#
# Keberadaan berkas .complete saja BUKAN bukti backup sah (gap re-audit
# audit95 PR #8 7860310671: marker lokal/remote bisa tertinggal dari
# publish yang gagal, termasuk marker korup). Konsumen wajib menjalankan
# validator ini dan hanya menerima kandidat yang lulus SEMUA cek:
#  1. basename arsip persis format
#     mariadb-warganet-YYYYMMDD-HHMMSS-<32 hex>.sql.gz (tanpa path).
#  2. marker <arsip>.complete ada, berkas reguler bukan symlink, dan
#     ter-parse ketat: tepat kunci format=1, archive, sha256, baseline,
#     baseline_sha256, published_ts; tanpa kunci ganda/tak dikenal/baris
#     rusak.
#  3. archive di marker == basename persis; baseline di marker == nama
#     baseline turunan basename persis; published_ts == timestamp pada
#     basename.
#  4. sha256 arsip == sha256 di marker; sidecar <arsip>.sha256 ada dan
#     isinya persis "<sha256>  <basename>" satu baris, cocok marker.
#  5. baseline ada dan sha256-nya == baseline_sha256 di marker.
#  6. gzip -t arsip lulus.
# Marker hilang/korup, basename mismatch, hash mismatch (arsip, baseline,
# sidecar), gzip rusak, symlink: semua DITOLAK (fail closed).
# .prepared tidak pernah diterima sebagai pengganti .complete.
# Validator read-only: tidak mengubah/menghapus apa pun.
#
# Pemakaian: backup-validate.sh <direktori> <basename_arsip>
# Keluar: 0 + "VALID <basename> sha256=..." atau 1 + "INVALID <alasan>".
set -u

DIR="${1:?direktori}"; NAME="${2:?basename_arsip}"
invalid() { echo "INVALID $NAME: $*" >&2; exit 1; }
q() { printf '%q' "$1"; }  # kutip aman: isi korup tidak bocor mentah ke log

case "$NAME" in
  */*|*\\*) invalid "basename mengandung path" ;;
esac
if ! [[ "$NAME" =~ ^mariadb-warganet-([0-9]{8}-[0-9]{6})-([0-9a-f]{32})\.sql\.gz$ ]]; then
  invalid "basename tidak sesuai format mariadb-warganet-YYYYMMDD-HHMMSS-<32hex>.sql.gz"
fi
TS="${BASH_REMATCH[1]}"; SUFFIX="${BASH_REMATCH[2]}"
BASE_NAME="mariadb-warganet-$TS-$SUFFIX.baseline.txt"
ARC="$DIR/$NAME"; MARKER="$DIR/$NAME.complete"
SHAF="$DIR/$NAME.sha256"; BASE="$DIR/$BASE_NAME"

[ -d "$DIR" ] || invalid "direktori tidak ada: $DIR"
for f in "$ARC" "$MARKER" "$SHAF" "$BASE"; do
  [ -L "$f" ] && invalid "symlink ditolak: $(basename "$f")"
done
[ -f "$MARKER" ] || invalid "marker hilang: $NAME.complete (.prepared tidak diterima)"
[ -f "$ARC" ] || invalid "arsip hilang: $NAME"
[ -f "$SHAF" ] || invalid "sidecar sha256 hilang: $NAME.sha256"
[ -f "$BASE" ] || invalid "baseline hilang: $BASE_NAME"

# --- parse marker ketat ---
SIZE=$(stat -c %s "$MARKER" 2>/dev/null || echo 999999)
[ "$SIZE" -le 4096 ] || invalid "marker terlalu besar: $SIZE byte"
M_FORMAT=""; M_ARCHIVE=""; M_SHA=""; M_BASE=""; M_BASE_SHA=""; M_TS=""
while IFS= read -r line || [ -n "$line" ]; do
  case "$line" in
    *=*) ;;
    *) invalid "marker korup: baris tanpa '=': $(q "$line")" ;;
  esac
  k="${line%%=*}"; v="${line#*=}"
  case "$k" in
    format)
      [ -z "$M_FORMAT" ] || invalid "marker korup: kunci format ganda"; M_FORMAT="$v" ;;
    archive)
      [ -z "$M_ARCHIVE" ] || invalid "marker korup: kunci archive ganda"; M_ARCHIVE="$v" ;;
    sha256)
      [ -z "$M_SHA" ] || invalid "marker korup: kunci sha256 ganda"; M_SHA="$v" ;;
    baseline)
      [ -z "$M_BASE" ] || invalid "marker korup: kunci baseline ganda"; M_BASE="$v" ;;
    baseline_sha256)
      [ -z "$M_BASE_SHA" ] || invalid "marker korup: kunci baseline_sha256 ganda"; M_BASE_SHA="$v" ;;
    published_ts)
      [ -z "$M_TS" ] || invalid "marker korup: kunci published_ts ganda"; M_TS="$v" ;;
    *) invalid "marker korup: kunci tak dikenal: $(q "$k")" ;;
  esac
done < "$MARKER"
[ "$M_FORMAT" = "1" ] || invalid "marker korup: format != 1 (dapat: $(q "$M_FORMAT"))"
[ -n "$M_ARCHIVE" ] && [ -n "$M_SHA" ] && [ -n "$M_BASE" ] \
  && [ -n "$M_BASE_SHA" ] && [ -n "$M_TS" ] \
  || invalid "marker korup: kunci wajib hilang"
[ "$M_ARCHIVE" = "$NAME" ] \
  || invalid "basename mismatch: marker archive=$(q "$M_ARCHIVE") != $NAME"
[ "$M_BASE" = "$BASE_NAME" ] \
  || invalid "basename mismatch: marker baseline=$(q "$M_BASE") != $BASE_NAME"
[ "$M_TS" = "$TS" ] \
  || invalid "published_ts mismatch: marker=$(q "$M_TS") basename=$TS"
echo "$M_SHA" | grep -Eq '^[0-9a-f]{64}$' \
  || invalid "marker korup: sha256 bukan 64 hex"
echo "$M_BASE_SHA" | grep -Eq '^[0-9a-f]{64}$' \
  || invalid "marker korup: baseline_sha256 bukan 64 hex"

# --- hash arsip + sidecar + baseline ---
ARC_SHA=$(sha256sum "$ARC" | cut -d' ' -f1)
[ "$ARC_SHA" = "$M_SHA" ] \
  || invalid "hash mismatch arsip: aktual=$ARC_SHA marker=$M_SHA"
LINES=$(wc -l < "$SHAF")
[ "$LINES" -eq 1 ] || invalid "sidecar sha256 korup: $LINES baris"
SIDECAR=$(cat "$SHAF")
[ "$SIDECAR" = "$M_SHA  $NAME" ] \
  || invalid "sidecar sha256 mismatch: isi=$(q "$SIDECAR")"
BASE_SHA=$(sha256sum "$BASE" | cut -d' ' -f1)
[ "$BASE_SHA" = "$M_BASE_SHA" ] \
  || invalid "hash mismatch baseline: aktual=$BASE_SHA marker=$M_BASE_SHA"

# --- gzip ---
gzip -t "$ARC" 2>/dev/null || invalid "gzip -t gagal: arsip rusak"

echo "VALID $NAME sha256=$ARC_SHA baseline_sha256=$BASE_SHA"
exit 0
