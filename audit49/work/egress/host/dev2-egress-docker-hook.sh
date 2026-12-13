#!/bin/bash
# Audit49 — hook docker.service untuk egress deV2 staging.
# Dipanggil drop-in docker.service.d/10-dev2-egress.conf TANPA
# awalan '-' pengabaian audit46. Kegagalan prearm/reconcile
# TIDAK diabaikan: tercatat di journal + marker kegagalan,
# marker verified dihapus, container staging di-pause bila
# jalan, dan admisi staging ditolak (deV2 restart=no + unit
# admisi mengulang prearm/apply/check/verify sebelum start).
# Hook sendiri exit 0 sesudah pencatatan+penahanan itu supaya
# kegagalan staging tidak menggagalkan start docker.service
# host bersama yang melayani produksi — batas fail-closed-nya
# adalah admisi/pause staging, bukan ketersediaan produksi.
# Restart daemon Docker nyata tetap butuh otorisasi owner
# terpisah; hook ini tidak pernah me-restart apa pun.
set -u
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
MODE="${1:-}"
case "$MODE" in
  prearm)
    if /usr/local/sbin/dev2-egress-firewall.sh prearm; then
      rm -f /run/dev2-egress-prearm-failed
      echo "dev2-egress-hook: prearm OK deny persisten terpasang sebelum dockerd"
    else
      rc=$?
      printf 'failed_at=%s rc=%s\n' "$(date -Is)" "$rc" > /run/dev2-egress-prearm-failed 2>/dev/null || true
      rm -f /run/dev2-egress-verified
      echo "dev2-egress-hook: PREARM GAGAL rc=$rc — admisi staging ditolak fail-closed (deV2 restart=no, unit admisi wajib prearm ulang)" >&2
    fi
    ;;
  post)
    if /usr/local/sbin/dev2-egress-reconcile.sh; then
      rm -f /run/dev2-egress-reconcile-failed
      echo "dev2-egress-hook: reconcile sesudah dockerd OK"
    else
      rc=$?
      printf 'failed_at=%s rc=%s\n' "$(date -Is)" "$rc" > /run/dev2-egress-reconcile-failed 2>/dev/null || true
      rm -f /run/dev2-egress-verified
      echo "dev2-egress-hook: RECONCILE GAGAL rc=$rc — staging di-pause/tidak diterima fail-closed, timer+admisi mengulang" >&2
    fi
    ;;
  *) echo "pakai: $0 [prearm|post]" >&2; exit 2 ;;
esac
exit 0
