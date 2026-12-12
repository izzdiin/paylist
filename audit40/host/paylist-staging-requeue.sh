#!/bin/bash
# Wrapper requeue manual Audit39-P1 D21 (staging kedua billing).
#   paylist-staging-requeue.sh --container CTR --dir DIR_CONTAINER \
#       --html-src DIR_HOST [--extra-mount SRC:DST] \
#       -- --outbox=ID --actor=X --reason=Y [--force]
# Requeue berjalan di job container efemeral terkelola host
# (token+generasi+ack sama seperti cron). Fence kotor/aktif =
# ditolak 126 sebelum menyentuh DB. Requeue langsung di container
# utama juga ditolak 126 oleh paylist_fence.php.
set -u
LOCK=/var/lock/paylist-staging-singlewriter.lock
# shellcheck source=/usr/local/bin/paylist-run-lib.sh
. /usr/local/bin/paylist-run-lib.sh || { echo "FENCING-GAGAL paylist-run-lib.sh tidak terbaca"; exit 125; }
CTR=""; DIR=""; HTML=""; EXTRA=""; ARGS=()
while [ $# -gt 0 ]; do
  case "$1" in
    --container) CTR="$2"; shift 2;;
    --dir) DIR="$2"; shift 2;;
    --html-src) HTML="$2"; shift 2;;
    --extra-mount) EXTRA="$2"; shift 2;;
    --) shift; ARGS=("$@"); break;;
    *) echo "argumen tidak dikenal: $1" >&2; exit 2;;
  esac
done
[ -n "$CTR" ] && [ -n "$DIR" ] && [ "${#ARGS[@]}" -gt 0 ] || {
  echo "pakai: $0 --container CTR --dir DIR --html-src DIR_HOST -- --outbox=ID ..." >&2; exit 2; }
# Default html-src per container staging yang dikenal.
if [ -z "$HTML" ]; then
  case "$CTR" in
    deV2) HTML=/usr/local/app/deV2/html; EXTRA="${EXTRA:-/usr/local/app/deV2/.env:/var/www/.env}";;
    warganet-staging) HTML=/usr/local/app/app-warganet-staging/html;;
    *) echo "wajib --html-src untuk container $CTR" >&2; exit 2;;
  esac
fi
exec 9>"$LOCK"
if ! flock -w 60 9; then echo "LOCK-BUSY requeue ditolak bersih"; exit 3; fi
state=$(prl_host_fence_state)
if [ "$state" != "absent" ]; then
  echo "FENCE-REFUSED requeue: fence host $state generation=$(prl_host_fence_get generation) label=$(prl_host_fence_get label) — clear-verify dulu"
  exit 126
fi
if ! docker exec "$CTR" php "$DIR/paylist_fence.php" status >/dev/null 2>&1; then
  echo "FENCE-REFUSED requeue: fence container aktif/rusak/tidak terbukti absen — clear-verify dulu"
  exit 126
fi
export PRL_CTR="$CTR" PRL_DIR="$DIR" PRL_LABEL=requeue PRL_HOST_TIMEOUT=58
export PRL_HTML_SRC="$HTML" PRL_EXTRA_MOUNT="$EXTRA"
case "$CTR" in
  deV2) export PRL_SUPERVISOR="$DIR/run_bounded.php"
        prl_run_job --deadline=45 --grace=5 -- php mikrotik_requeue.php "${ARGS[@]}";;
  *)    export PRL_SUPERVISOR="$DIR/worker_supervisor.php"
        prl_run_job --timeout=50 --grace=5 --label=requeue -- mikrotik_requeue.php "${ARGS[@]}";;
esac
exit $?
