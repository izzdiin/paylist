#!/bin/bash
# Wrapper cron warganet staging Audit39-P1 D21 — job terkelola host + ack.
# Host membangkitkan token+generasi monotonik, supervisor berjalan
# di job container efemeral (boundary PID/cgroup), fence dibersihkan
# HANYA bila ack positif cocok persis + exit normal. Exit abnormal/
# timeout/client mati = fence kotor, tick berikutnya dilewati
# FENCE-ACTIVE sampai clear-verify operator. Intent deploy dihormati.
#   paylist-wg-cron.sh worker|watchdog|alert
set -u
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
# shellcheck source=/usr/local/bin/paylist-run-lib.sh
. /usr/local/bin/paylist-run-lib.sh || { echo "FENCING-GAGAL paylist-run-lib.sh tidak terbaca"; exit 125; }
export PRL_CTR=warganet-staging
export PRL_DIR=/var/www/html/paylist
export PRL_HTML_SRC=/usr/local/app/app-warganet-staging/html
export PRL_EXTRA_MOUNT=""
export PRL_SUPERVISOR=/var/www/html/paylist/worker_supervisor.php
role="${1:-}"
intent_active() {
  [ -f "$INTENT" ] || return 1
  local now mtime age
  now=$(date +%s); mtime=$(stat -c %Y "$INTENT" 2>/dev/null || echo 0)
  age=$((now - mtime)); [ "$age" -lt 180 ]
}
case "$role" in
  worker)   WAIT_ARGS="-n";    export PRL_LABEL=effect;   export PRL_HOST_TIMEOUT=58; SUP_ARGS="--timeout=50 --grace=5 --label=effect -- effect_worker.php" ;;
  watchdog) WAIT_ARGS="-w 25"; export PRL_LABEL=watchdog; export PRL_HOST_TIMEOUT=38; SUP_ARGS="--timeout=25 --grace=5 --label=watchdog -- mikrotik_watchdog.php" ;;
  alert)    WAIT_ARGS="-w 10"; export PRL_LABEL=alert;    export PRL_HOST_TIMEOUT=58; SUP_ARGS="--timeout=50 --grace=5 --label=alert -- alert_worker.php" ;;
  *) echo "pakai: $0 worker|watchdog|alert" >&2; exit 2 ;;
esac
if intent_active; then echo "$(date -Is) $role dilewati: intent deploy aktif"; exit 0; fi
exec 9>"$LOCK"
# shellcheck disable=SC2086
if ! flock $WAIT_ARGS 9; then echo "$(date -Is) $role dilewati: lock sibuk (tick terlewat)"; exit 0; fi
if intent_active; then echo "$(date -Is) $role dilewati: intent deploy aktif (sesudah lock)"; exit 0; fi
state=$(prl_host_fence_state)
if [ "$state" != "absent" ]; then
  echo "$(date -Is) $role dilewati: FENCE-ACTIVE host state=$state generation=$(prl_host_fence_get generation) label=$(prl_host_fence_get label) — clear-verify operator diperlukan"
  exit 0
fi
if ! docker exec "$PRL_CTR" php "$PRL_DIR/paylist_fence.php" status >/dev/null 2>&1; then
  echo "$(date -Is) $role dilewati: FENCE-ACTIVE container/rusak/tidak terbukti absen — clear-verify operator diperlukan"
  exit 0
fi
# shellcheck disable=SC2086
prl_run_job $SUP_ARGS
exit $?
