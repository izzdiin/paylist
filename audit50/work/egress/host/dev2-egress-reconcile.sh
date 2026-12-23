#!/bin/bash
# Audit50 — rekonsiliasi egress deV2 idempoten, fail-closed.
# Menjawab P1 egress re-audit ChatGPT PR #8 7673656985:
# identitas terkonfigurasi (ID immutable terpin, network/IP
# persis, IPv6 ditolak) divalidasi sebelum apply/unpause;
# lifecycle lock bersama admisi; marker terikat ID; pause
# gagal/lock timeout/identitas salah = deny independen per IP
# aktual terbukti check-deny dan TIDAK apply (apply bisa
# menghapus deny); pause manual/tak terkait tidak di-unpause.
# Container belum diterima (stopped, restart=no) tidak di-start
# di sini; itu tugas admisi sesudah egress terverifikasi.
set -u
if [ "${DEV2_EGRESS_ALLOW_TEST_OVERRIDES:-}" = "1" ] && [ -n "${DEV2_EGRESS_COMMON:-}" ]; then
  # shellcheck disable=SC1090
  . "$DEV2_EGRESS_COMMON" || { echo "EGRESS-RECONCILE-GAGAL: common tidak terbaca" >&2; exit 1; }
else
  # shellcheck disable=SC1091
  . /usr/local/sbin/dev2-egress-common.sh || { echo "EGRESS-RECONCILE-GAGAL: common tidak terbaca" >&2; exit 1; }
fi
[ "$#" -eq 0 ] || { echo "pakai: $0" >&2; exit 2; }

acquire_lifecycle_lock "$RECONCILE_LOCK_WAIT" reconcile

fail_closed() { # $1=reason — pause/deny, marker ID-bound, exit 1
  local reason="$1"
  rm -f "$VERIFIED_MARKER"
  ensure_contained "$reason"
  local contained_rc=$?
  write_marker "$RECONCILE_FAILED_MARKER" "$reason" "contained_rc=$contained_rc" || true
  echo "EGRESS-RECONCILE-GAGAL: $reason fail-closed id=$CTR_ID $(date -Is)" >&2
  exit 1
}

# --- 1) Identitas dulu, sebelum apply/unpause apa pun -----------------
if ! validate_dev2_identity pin configured; then
  rm -f "$VERIFIED_MARKER"
  ensure_contained "identitas-ditolak"
  contained_rc=$?
  containment_deny "identitas-ditolak"
  deny_rc=$?
  write_marker "$RECONCILE_FAILED_MARKER" "identitas-ditolak:$CTR_REASON" \
    "contained_rc=$contained_rc" "deny_rc=$deny_rc" || true
  echo "EGRESS-RECONCILE-GAGAL: identitas ditolak ($CTR_REASON) id=$CTR_ID, tidak di-apply/di-unpause fail-closed" >&2
  exit 1
fi
RECONCILE_ID="$CTR_ID"
STATE="$CTR_STATUS|$CTR_PAUSED"
PAUSED_OURS=0; paused_marker_is_ours && PAUSED_OURS=1

# --- 2) Belum diterima: perbaiki aturan, jangan start -----------------
case "$STATE" in
  "running|false"|"paused|true"|"running|true") : ;;
  *)
    "$FIREWALL_BIN" clear-deny 8>&- || fail_closed "clear-deny-gagal-belum-diterima"
    "$FIREWALL_BIN" apply 8>&- || fail_closed "apply-gagal-belum-diterima"
    "$FIREWALL_BIN" check 8>&- >/dev/null || fail_closed "aturan-tidak-persis-belum-diterima"
    rm -f "$PAUSED_MARKER" "$RECONCILE_FAILED_MARKER"
    echo "EGRESS-RECONCILE-OK: identitas+aturan persis, deV2 id=$CTR_ID belum diterima ($STATE) $(date -Is)"
    exit 0
    ;;
esac

# --- 3) Pause manual/tak terkait: perbaiki aturan, jangan unpause -----
if [ "$STATE" != "running|false" ] && [ "$PAUSED_OURS" -ne 1 ]; then
  "$FIREWALL_BIN" clear-deny 8>&- || fail_closed "clear-deny-gagal-pause-manual"
  "$FIREWALL_BIN" apply 8>&- || fail_closed "apply-gagal-pause-manual"
  "$FIREWALL_BIN" check 8>&- >/dev/null || fail_closed "aturan-tidak-persis-pause-manual"
  rm -f "$VERIFIED_MARKER"
  write_marker "$RECONCILE_FAILED_MARKER" "pause-manual-tidak-diunpause" || true
  echo "EGRESS-RECONCILE-GAGAL: deV2 id=$CTR_ID paused bukan oleh egress (marker tidak cocok ID), aturan persis tapi TIDAK di-unpause, verifikasi penuh NOT RUN fail-closed" >&2
  exit 1
fi

# --- 4) Jalan: aturan menyimpang/deny aktif = pause dulu --------------
if [ "$STATE" = "running|false" ] && { deny_present || ! firewall_check_ok; }; then
  ensure_contained "aturan-menyimpang" \
    || fail_closed "pause-gagal-deny-independen-tidak-apply"
  PAUSED_OURS=1
  STATE="$CTR_STATUS|$CTR_PAUSED"
fi

# --- 5) Pause-ours: clear-deny+apply+check saat contained -------------
if [ "$STATE" != "running|false" ]; then
  paused_marker_is_ours || fail_closed "pause-bukan-milik-egress-tidak-diunpause"
  "$FIREWALL_BIN" clear-deny 8>&- || fail_closed "clear-deny-gagal"
  "$FIREWALL_BIN" apply 8>&- || fail_closed "apply-gagal"
  "$FIREWALL_BIN" check 8>&- >/dev/null || fail_closed "aturan-tidak-persis-sesudah-apply"
  deny_present && fail_closed "deny-masih-aktif-sesudah-apply"
  # Dependensi runtime persis sebelum unpause (sink salah tidak
  # boleh menerima payload di jendela verifikasi).
  validate_deps_identity pin runtime || fail_closed "runtime-dependensi-menyimpang-tidak-unpause"
  validate_container dev2 deV2 configured pin || fail_closed "identitas-berubah-sebelum-unpause"
  [ "$CTR_ID" = "$RECONCILE_ID" ] || fail_closed "id-berubah-sebelum-unpause-penggantian"
  paused_marker_is_ours || fail_closed "marker-pause-berubah-tidak-diunpause"
  "$DOCKER_BIN" unpause "$CTR_ID" </dev/null 8>&- >/dev/null 2>&1 \
    || fail_closed "unpause-gagal"
  echo "EGRESS-RECONCILE: identitas+aturan+dependensi persis, deV2 id=$CTR_ID di-unpause untuk verifikasi penuh"
fi

# --- 6) Verifikasi penuh; gagal = pause, pause gagal = deny -----------
validate_container dev2 deV2 runtime pin || fail_closed "runtime-menyimpang"
[ "$CTR_ID" = "$RECONCILE_ID" ] || fail_closed "id-berubah-penggantian"
if "$VERIFY_BIN" 8>&-; then
  firewall_check_ok || fail_closed "aturan-berubah-sesudah-verifikasi"
  deny_present && fail_closed "deny-aktif-sesudah-verifikasi"
  validate_container dev2 deV2 runtime pin || fail_closed "runtime-berubah-sesudah-verifikasi"
  [ "$CTR_ID" = "$RECONCILE_ID" ] || fail_closed "id-berubah-sesudah-verifikasi"
  rm -f "$PAUSED_MARKER" "$RECONCILE_FAILED_MARKER"
  echo "EGRESS-RECONCILE-OK: identitas terpin + aturan persis + terverifikasi id=$CTR_ID $(date -Is)"
  exit 0
fi
fail_closed "verifikasi-penuh-gagal"
