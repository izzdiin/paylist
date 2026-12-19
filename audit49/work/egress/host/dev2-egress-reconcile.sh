#!/bin/bash
# Audit49 — rekonsiliasi egress deV2 idempoten, fail-closed.
# Dipanggil: unit PartOf docker.service, hook ExecStartPost
# docker.service, timer tiap menit, gerbang worker cron, admisi.
# Audit49 (re-audit 7668597945): kegagalan rekonsiliasi TIDAK
# diabaikan dan gerbang cron bukan satu-satunya batas — bila
# aturan tidak persis atau verifikasi gagal, container staging
# deV2 di-PAUSE (proses HTTP/worker yang sudah jalan ikut
# berhenti) dan hanya di-unpause sesudah aturan prefix kontigu
# persis + verifikasi penuh lolos. Container yang belum diterima
# (stopped, restart=no) tidak di-start di sini; itu tugas unit
# admisi sesudah egress terverifikasi.
set -u
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
PAUSED_MARKER=/run/dev2-egress-paused-by-reconcile
exec 9>/var/lock/dev2-egress-reconcile.lock
flock -w 30 9 || { echo "EGRESS-RECONCILE-GAGAL: lock sibuk 30dtk"; rm -f /run/dev2-egress-verified; exit 1; }

ctr_state() { local s; s=$(docker inspect deV2 --format '{{.State.Status}}|{{.State.Paused}}' 2>/dev/null) || s="tidak-ada|false"; case "$s" in paused\|true) echo "running|true";; *) echo "$s";; esac; }
pause_staging() { # pause hanya transisi running->paused oleh kita
  local st; st=$(ctr_state)
  case "$st" in
    "running|false")
      if docker pause deV2 >/dev/null 2>&1; then
        printf 'paused_at=%s\n' "$(date -Is)" > "$PAUSED_MARKER"
        echo "EGRESS-FAIL-CLOSED: deV2 di-pause sampai egress terverifikasi"
      else
        echo "EGRESS-RECONCILE-GAGAL: docker pause deV2 gagal" >&2
      fi
      ;;
    "running|true") echo "EGRESS-FAIL-CLOSED: deV2 sudah paused" ;;
    *) echo "EGRESS-FAIL-CLOSED: deV2 tidak berjalan ($st), tidak diterima" ;;
  esac
}
fail_closed() { echo "EGRESS-RECONCILE-GAGAL: $1 fail-closed $(date -Is)"; rm -f /run/dev2-egress-verified; pause_staging; exit 1; }

# Aturan menyimpang: pause DULU sebelum apply, supaya proses
# staging yang sudah jalan tidak punya jendela egress selama
# update (update rantai khusus sendiri atomik, lihat firewall).
if ! /usr/local/sbin/dev2-egress-firewall.sh check >/dev/null 2>&1; then
  pause_staging
  /usr/local/sbin/dev2-egress-firewall.sh apply || fail_closed "apply gagal"
fi
/usr/local/sbin/dev2-egress-firewall.sh check >/dev/null 2>&1 \
  || fail_closed "aturan tidak persis sesudah apply"

st=$(ctr_state)
case "$st" in
  "running|true")
    if [ -e "$PAUSED_MARKER" ]; then
      docker unpause deV2 >/dev/null 2>&1 || fail_closed "unpause sesudah aturan persis gagal"
      echo "EGRESS-RECONCILE: aturan persis, deV2 di-unpause untuk verifikasi penuh"
    else
      echo "EGRESS-RECONCILE-GAGAL: deV2 paused bukan oleh rekonsiliasi, verifikasi penuh NOT RUN fail-closed"
      rm -f /run/dev2-egress-verified; exit 1
    fi
    ;;
  "running|false") ;;
  *)
    # Belum diterima admisi (restart=no): aturan persis adalah
    # syarat admisi; probe penuh jalan di unit admisi sesudah start.
    echo "EGRESS-RECONCILE-OK: aturan persis, deV2 belum diterima ($st) $(date -Is)"
    exit 0
    ;;
esac

if /usr/local/sbin/dev2-egress-verify.sh; then
  rm -f "$PAUSED_MARKER"
  echo "EGRESS-RECONCILE-OK: terpasang + terverifikasi $(date -Is)"
  exit 0
fi
fail_closed "verifikasi penuh gagal"
