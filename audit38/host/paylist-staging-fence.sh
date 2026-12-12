#!/bin/bash
# Alat fence persisten host Audit38-D21 (staging kedua billing).
#   paylist-staging-fence.sh status --container CTR --fence-php PATH
#   paylist-staging-fence.sh clear-verify --container CTR \
#       --fence-php PATH --confirm-quiescent
# Fence host: /var/lock/paylist-staging-fence.host
# Fence container: /run/lock/paylist-staging-fence.json (paylist_fence.php)
# clear-verify membersihkan fence container HANYA sesudah quiescence
# /proc+cgroup terverifikasi di container (tidak ada writer hidup,
# tidak ada survivor teramati); fence host dihapus hanya sesudah itu.
# Survivor/bukti hilang = exit 125, kedua fence tetap kotor.
# Exit: 0 absen/bersih, 6 fence aktif, 125 quiescence tidak terbukti,
# 2 pemakaian salah.
set -u
HOST_FENCE=/var/lock/paylist-staging-fence.host
LOCK=/var/lock/paylist-staging-singlewriter.lock
mode="${1:-}"; shift || true
CTR=""; FENCE_PHP=""; CONFIRM=0
while [ $# -gt 0 ]; do
  case "$1" in
    --container) CTR="$2"; shift 2;;
    --fence-php) FENCE_PHP="$2"; shift 2;;
    --confirm-quiescent) CONFIRM=1; shift;;
    *) echo "argumen tidak dikenal: $1" >&2; exit 2;;
  esac
done
[ -n "$CTR" ] && [ -n "$FENCE_PHP" ] || { echo "wajib --container dan --fence-php" >&2; exit 2; }

case "$mode" in
  status)
    rc=0
    if [ -e "$HOST_FENCE" ]; then echo "FENCE-ACTIVE host $(cat "$HOST_FENCE" 2>/dev/null)"; rc=6;
    else echo "FENCE-ABSENT host"; fi
    docker exec "$CTR" php "$FENCE_PHP" status; crc=$?
    [ "$crc" -ne 0 ] && rc="$crc"
    exit "$rc"
    ;;
  clear-verify)
    [ "$CONFIRM" -eq 1 ] || { echo "clear-verify wajib --confirm-quiescent" >&2; exit 2; }
    # Di bawah flock bersama agar tidak balapan dengan tick/deploy.
    exec 9>"$LOCK"
    if ! flock -w 30 9; then echo "LOCK-BUSY clear-verify ditolak"; exit 3; fi
    docker exec "$CTR" php "$FENCE_PHP" clear-verify --confirm-quiescent
    crc=$?
    if [ "$crc" -ne 0 ]; then
      echo "FENCING-GAGAL clear-verify container rc=$crc — fence host TIDAK dihapus"
      exit 125
    fi
    rm -f "$HOST_FENCE"
    echo "FENCE-CLEARED host+container quiescence terverifikasi"
    exit 0
    ;;
  *) echo "pakai: $0 status|clear-verify --container CTR --fence-php PATH [--confirm-quiescent]" >&2; exit 2;;
esac
