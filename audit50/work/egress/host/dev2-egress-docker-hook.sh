#!/bin/bash
# Audit50 — hook docker.service untuk egress deV2 staging.
# Kegagalan prearm/reconcile tidak diabaikan: tercatat marker
# terikat ID (unknown bila dockerd belum bisa ditanya),
# marker verified dihapus, deny independen dicoba bila prearm
# gagal, admisi staging ditolak (deV2 restart=no + admisi
# validasi identitas terpin sebelum start). Hook exit 0
# sesudah pencatatan+penahanan supaya kegagalan staging tidak
# menggagalkan docker host bersama produksi; batas
# fail-closed-nya admisi/pause/deny staging.
# Restart daemon Docker nyata tetap butuh otorisasi owner
# terpisah; hook ini tidak pernah me-restart apa pun.
set -u
if [ "${DEV2_EGRESS_ALLOW_TEST_OVERRIDES:-}" = "1" ] && [ -n "${DEV2_EGRESS_COMMON:-}" ]; then
  # shellcheck disable=SC1090
  . "$DEV2_EGRESS_COMMON" || { echo "dev2-egress-hook: common tidak terbaca" >&2; exit 0; }
else
  # shellcheck disable=SC1091
  . /usr/local/sbin/dev2-egress-common.sh || { echo "dev2-egress-hook: common tidak terbaca" >&2; exit 0; }
fi
MODE="${1:-}"
case "$MODE" in
  prearm)
    if "$FIREWALL_BIN" prearm; then
      rm -f "$PREARM_FAILED_MARKER"
      echo "dev2-egress-hook: prearm OK deny persisten terpasang sebelum dockerd"
    else
      rc=$?
      # Deny independen sebagai penahanan kedua; dockerd belum
      # jalan jadi ID container mungkin unknown (dicatat jujur,
      # admisi memvalidasi ID terpin sebelum start apa pun).
      load_pin >/dev/null 2>&1 || true
      validate_network pin >/dev/null 2>&1 || true
      validate_container dev2 deV2 configured pin >/dev/null 2>&1 || true
      containment_deny "prearm-hook-gagal"
      deny_rc=$?
      rm -f "$VERIFIED_MARKER"
      write_marker "$PREARM_FAILED_MARKER" "prearm-gagal" "rc=$rc" "deny_rc=$deny_rc" || true
      echo "dev2-egress-hook: PREARM GAGAL rc=$rc deny_rc=$deny_rc — admisi staging ditolak fail-closed (deV2 restart=no, ID terpin divalidasi sebelum start)" >&2
    fi
    ;;
  post)
    if "$RECONCILE_BIN"; then
      rm -f "$HOOK_FAILED_MARKER"
      echo "dev2-egress-hook: reconcile sesudah dockerd OK"
    else
      rc=$?
      load_pin >/dev/null 2>&1 || true
      validate_network pin >/dev/null 2>&1 || true
      validate_container dev2 deV2 configured pin >/dev/null 2>&1 || true
      rm -f "$VERIFIED_MARKER"
      write_marker "$HOOK_FAILED_MARKER" "reconcile-hook-gagal" "rc=$rc" || true
      echo "dev2-egress-hook: RECONCILE GAGAL rc=$rc — staging di-pause/deny/tidak diterima fail-closed, timer+admisi mengulang" >&2
    fi
    ;;
  *) echo "pakai: $0 [prearm|post]" >&2; exit 2 ;;
esac
exit 0
