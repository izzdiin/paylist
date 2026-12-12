#!/bin/bash
# Wrapper cron warganet staging Audit38-D21 — fence persisten bersama.
# Perbaikan P1 D21 (audit 7646865593): flock host saja lepas saat
# client docker mati; kini tick mengambil fence HOST
# (/var/lock/paylist-staging-fence.host) sebelum mulai dan supervisor
# container mengambil fence CONTAINER sebelum anak mulai. Fence host
# dibersihkan hanya sesudah docker exec kembali DAN fence container
# terbukti absen (quiescence terverifikasi supervisor). Exit 125/126
# atau fence container yang tetap ada sesudah batas tunggu =
# fence host ditinggalkan kotor: tick/deploy/requeue berikutnya
# ditolak/dilewati sampai operator clear-verify
# (paylist-staging-fence.sh clear-verify --confirm-quiescent).
# Intent deploy tetap dihormati (tick dilewati selagi deploy menunggu
# flock non-FIFO); intent basi >=180 dtk diabaikan.
#   paylist-wg-cron.sh worker|watchdog|alert
set -u
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
HOST_FENCE=/var/lock/paylist-staging-fence.host
CTR=warganet-staging
FENCE_PHP=/var/www/html/paylist/paylist_fence.php
role="${1:-}"
FENCE_WAIT="${PAYLIST_CRON_FENCE_WAIT:-70}"

intent_active() {
  [ -f "$INTENT" ] || return 1
  local now mtime age
  now=$(date +%s); mtime=$(stat -c %Y "$INTENT" 2>/dev/null || echo 0)
  age=$((now - mtime))
  [ "$age" -lt 180 ]
}
container_fence_absent() {
  docker exec "$CTR" php "$FENCE_PHP" status >/dev/null 2>&1
}

case "$role" in
  worker)   WAIT_ARGS="-n";    HOST_TIMEOUT=58; SUP_CMD="php /var/www/html/paylist/worker_supervisor.php --timeout=50 --grace=5 --label=effect -- effect_worker.php" ;;
  watchdog) WAIT_ARGS="-w 25"; HOST_TIMEOUT=38; SUP_CMD="php /var/www/html/paylist/worker_supervisor.php --timeout=25 --grace=5 --label=watchdog -- mikrotik_watchdog.php" ;;
  alert)    WAIT_ARGS="-w 10"; HOST_TIMEOUT=58; SUP_CMD="php /var/www/html/paylist/worker_supervisor.php --timeout=50 --grace=5 --label=alert -- alert_worker.php" ;;
  *) echo "pakai: $0 worker|watchdog|alert" >&2; exit 2 ;;
esac

if intent_active; then
  echo "$(date -Is) $role dilewati: intent deploy aktif"
  exit 0
fi
exec 9>"$LOCK"
# shellcheck disable=SC2086
if ! flock $WAIT_ARGS 9; then
  echo "$(date -Is) $role dilewati: lock sibuk (tick terlewat)"
  exit 0
fi
if intent_active; then
  echo "$(date -Is) $role dilewati: intent deploy aktif (sesudah lock)"
  exit 0
fi
# Fence host kotor/aktif dari run sebelumnya: fail-closed.
if [ -e "$HOST_FENCE" ]; then
  echo "$(date -Is) $role dilewati: FENCE-ACTIVE host $(cat "$HOST_FENCE" 2>/dev/null) — clear-verify operator diperlukan"
  exit 0
fi
# Fence container aktif/kotor (supervisor yatim/survivor): fail-closed.
# Status rc 0=absen, 6=aktif, lain=tidak terbukti -> semua selain 0 menolak.
if ! container_fence_absent; then
  echo "$(date -Is) $role dilewati: FENCE-ACTIVE container/tidak terbukti absen — clear-verify operator diperlukan"
  exit 0
fi
token="$(date +%s)-$$-$role"
( set -C; printf 'token=%s label=cron-%s started=%s host_pid=%s\n' "$token" "$role" "$(date -Is)" "$$" > "$HOST_FENCE" ) 2>/dev/null || {
  echo "$(date -Is) $role dilewati: FENCE-ACTIVE host (balapan ambil fence)"
  exit 0
}
# shellcheck disable=SC2086
timeout "$HOST_TIMEOUT" docker exec "$CTR" $SUP_CMD
rc=$?
if [ "$rc" -eq 125 ] || [ "$rc" -eq 126 ]; then
  echo "$(date -Is) $role FENCING rc=$rc — fence host ditinggalkan kotor, writer berikutnya ditolak sampai clear-verify"
  exit "$rc"
fi
if container_fence_absent; then
  rm -f "$HOST_FENCE"
  exit "$rc"
fi
# Client docker mati/timeout tetapi supervisor container mungkin
# masih menegakkan deadline: tunggu terbatas sampai fence container
# dibersihkan supervisor (quiescence terverifikasi), jangan lepas
# fence host sebelum itu. Batas habis = fence kotor (fail-closed).
echo "$(date -Is) $role rc=$rc fence container masih ada — menunggu quiescence maks ${FENCE_WAIT}dtk"
waited=0
while [ "$waited" -lt "$FENCE_WAIT" ]; do
  sleep 2; waited=$((waited + 2))
  if container_fence_absent; then
    rm -f "$HOST_FENCE"
    echo "$(date -Is) $role quiescence terverifikasi sesudah ${waited}dtk — fence host dibersihkan"
    exit 124
  fi
done
echo "$(date -Is) $role FENCING-GAGAL fence container tetap ada sesudah ${FENCE_WAIT}dtk — fence host kotor, writer berikutnya ditolak"
exit 125
