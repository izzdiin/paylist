#!/bin/bash
# Wrapper requeue manual Audit38-D21 (staging kedua billing).
#   paylist-staging-requeue.sh --container CTR --dir DIR_CONTAINER \
#       -- --outbox=ID --actor=X --reason=Y [--force]
# Urutan: flock bersama (tunggu maks 60 dtk) -> fence host harus
# absen -> ambil fence host -> docker exec mikrotik_requeue.php
# (mengambil fence container sendiri, menolak 126 bila writer lain
# berjalan/fence kotor) -> fence host dibersihkan hanya sesudah
# fence container terbukti absen. Exit 125/126 = fence host
# ditinggalkan kotor sampai clear-verify operator.
set -u
LOCK=/var/lock/paylist-staging-singlewriter.lock
HOST_FENCE=/var/lock/paylist-staging-fence.host
CTR=""; DIR=""; ARGS=()
while [ $# -gt 0 ]; do
  case "$1" in
    --container) CTR="$2"; shift 2;;
    --dir) DIR="$2"; shift 2;;
    --) shift; ARGS=("$@"); break;;
    *) echo "argumen tidak dikenal: $1" >&2; exit 2;;
  esac
done
[ -n "$CTR" ] && [ -n "$DIR" ] && [ "${#ARGS[@]}" -gt 0 ] || {
  echo "pakai: $0 --container CTR --dir DIR -- --outbox=ID ..." >&2; exit 2; }
exec 9>"$LOCK"
if ! flock -w 60 9; then echo "LOCK-BUSY requeue ditolak bersih"; exit 3; fi
if [ -e "$HOST_FENCE" ]; then
  echo "FENCE-REFUSED requeue: fence host aktif/kotor $(cat "$HOST_FENCE" 2>/dev/null) — clear-verify dulu"
  exit 126
fi
if ! docker exec "$CTR" php "$DIR/paylist_fence.php" status >/dev/null 2>&1; then
  echo "FENCE-REFUSED requeue: fence container aktif/tidak terbukti absen — clear-verify dulu"
  exit 126
fi
token="$(date +%s)-$$-requeue"
( set -C; printf 'token=%s label=requeue started=%s host_pid=%s\n' "$token" "$(date -Is)" "$$" > "$HOST_FENCE" ) 2>/dev/null || {
  echo "FENCE-REFUSED requeue: balapan ambil fence host"; exit 126; }
timeout 55 docker exec "$CTR" php "$DIR/mikrotik_requeue.php" "${ARGS[@]}"
rc=$?
if [ "$rc" -eq 125 ] || [ "$rc" -eq 126 ]; then
  echo "FENCING requeue rc=$rc — fence host ditinggalkan kotor sampai clear-verify"
  exit "$rc"
fi
if docker exec "$CTR" php "$DIR/paylist_fence.php" status >/dev/null 2>&1; then
  rm -f "$HOST_FENCE"
  exit "$rc"
fi
echo "FENCING-GAGAL requeue rc=$rc fence container tetap ada — fence host kotor"
exit 125
