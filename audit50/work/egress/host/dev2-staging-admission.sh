#!/bin/bash
# Audit50 — admisi proses staging deV2 fail-closed.
# Menjawab P1 egress re-audit ChatGPT PR #8 7673656985:
# identitas terkonfigurasi (ID container immutable terpin,
# network html_default ber-ID pin, IP IPAMConfig persis, IPv6
# ditolak) divalidasi SEBELUM start/unpause apa pun — bukan
# cek IP aktual sesudah start seperti audit49. Lifecycle lock
# bersama rekonsiliasi; marker terikat ID; pause manual/tak
# terkait tidak di-unpause; pause gagal = deny independen
# terbukti check-deny. deV2 restart=no: dockerd tidak pernah
# menerima container staging sendiri.
# Pakai:
#   dev2-staging-admission.sh [--resume-manual]
#   dev2-staging-admission.sh --pin-current   (operator eksplisit,
#     hanya saat deV2 berhenti/pause; memin ID aktual sesudah
#     validasi konfigurasi persis + aturan firewall persis;
#     tidak men-start apa pun)
set -u
if [ "${DEV2_EGRESS_ALLOW_TEST_OVERRIDES:-}" = "1" ] && [ -n "${DEV2_EGRESS_COMMON:-}" ]; then
  # shellcheck disable=SC1090
  . "$DEV2_EGRESS_COMMON" || { echo "ADMISSION-GAGAL: common tidak terbaca" >&2; exit 1; }
else
  # shellcheck disable=SC1091
  . /usr/local/sbin/dev2-egress-common.sh || { echo "ADMISSION-GAGAL: common tidak terbaca" >&2; exit 1; }
fi

RESUME_MANUAL=0; PIN_CURRENT=0
for arg in "$@"; do
  case "$arg" in
    --resume-manual) RESUME_MANUAL=1;;
    --pin-current) PIN_CURRENT=1;;
    *) echo "pakai: $0 [--resume-manual|--pin-current]" >&2; exit 2;;
  esac
done
[ "$RESUME_MANUAL" -eq 1 ] && [ "$PIN_CURRENT" -eq 1 ] && { echo "pakai: --resume-manual dan --pin-current tidak bisa bersama" >&2; exit 2; }

acquire_lifecycle_lock "$ADMISSION_LOCK_WAIT" admission

fail_admission() { # $1=reason — deV2 tidak diterima, contained
  local reason="$1"
  rm -f "$VERIFIED_MARKER"
  ensure_contained "$reason"
  local contained_rc=$?
  write_marker "$ADMISSION_FAILED_MARKER" "$reason" "contained_rc=$contained_rc" || true
  echo "ADMISSION-GAGAL: $reason — deV2 TIDAK diterima fail-closed id=$CTR_ID $(date -Is)" >&2
  exit 1
}

# --- Mode pin operator -------------------------------------------------
if [ "$PIN_CURRENT" -eq 1 ]; then
  echo "ADMISSION-PIN: validasi konfigurasi aktual sebelum pin (tanpa pin lama)"
  validate_dev2_identity nopin configured || {
    write_marker "$ADMISSION_FAILED_MARKER" "pin-current-identitas-ditolak" || true
    echo "ADMISSION-PIN-GAGAL: identitas aktual tidak persis, pin tidak ditulis" >&2; exit 1; }
  validate_deps_identity nopin configured || {
    write_marker "$ADMISSION_FAILED_MARKER" "pin-current-dependensi-ditolak" || true
    echo "ADMISSION-PIN-GAGAL: identitas sink/db aktual tidak persis, pin tidak ditulis" >&2; exit 1; }
  case "$CTR_STATUS|$CTR_PAUSED" in
    "running|false")
      echo "ADMISSION-PIN-GAGAL: deV2 jalan tidak ter-pause; pin hanya saat berhenti/pause (stop/pause dulu, lalu pin, lalu admisi)" >&2
      exit 1;;
  esac
  # Container contained: bersihkan deny lama, buktikan aturan
  # persis, baru pin ID aktual.
  "$FIREWALL_BIN" clear-deny 8>&- || { echo "ADMISSION-PIN-GAGAL: clear-deny gagal" >&2; exit 1; }
  "$FIREWALL_BIN" apply 8>&- || { echo "ADMISSION-PIN-GAGAL: firewall apply gagal" >&2; exit 1; }
  "$FIREWALL_BIN" check 8>&- >/dev/null || { echo "ADMISSION-PIN-GAGAL: firewall check gagal" >&2; exit 1; }
  # ID tidak boleh berubah selama pin.
  local_ctr="$CTR_ID"; local_net="$NET_ID"; local_sink="$SINK_ID"; local_db="$DB_ID"
  validate_dev2_identity nopin configured || { echo "ADMISSION-PIN-GAGAL: identitas berubah selama pin" >&2; exit 1; }
  validate_deps_identity nopin configured || { echo "ADMISSION-PIN-GAGAL: dependensi berubah selama pin" >&2; exit 1; }
  if [ "$CTR_ID" != "$local_ctr" ] || [ "$NET_ID" != "$local_net" ] || [ "$SINK_ID" != "$local_sink" ] || [ "$DB_ID" != "$local_db" ]; then
    echo "ADMISSION-PIN-GAGAL: ID berubah selama pin (penggantian), pin tidak ditulis" >&2; exit 1
  fi
  write_pin "$CTR_ID" "$NET_ID" "$SINK_ID" "$DB_ID" || { echo "ADMISSION-PIN-GAGAL: tulis pin gagal" >&2; exit 1; }
  echo "ADMISSION-PIN-OK: container_id=$CTR_ID network_id=$NET_ID sink_id=$SINK_ID db_id=$DB_ID (deV2 tidak di-start; jalankan admisi normal)"
  exit 0
fi

# --- 1) Identitas terkonfigurasi SEBELUM start/unpause apa pun --------
echo "ADMISSION: validasi identitas terkonfigurasi (ID pin, network, IP, IPv6) sebelum admisi"
if ! validate_dev2_identity pin configured; then
  # Identitas salah: bila jalan, pause by ID aktual; deny IP
  # aktual + .4 independen (aturan -s .4 mungkin tidak
  # menjangkau IP aktual pengganti).
  rm -f "$VERIFIED_MARKER"
  ensure_contained "identitas-ditolak"
  contained_rc=$?
  containment_deny "identitas-ditolak"
  deny_rc=$?
  write_marker "$ADMISSION_FAILED_MARKER" "identitas-ditolak:$CTR_REASON" \
    "contained_rc=$contained_rc" "deny_rc=$deny_rc" || true
  echo "ADMISSION-GAGAL: identitas ditolak sebelum admisi ($CTR_REASON) id=$CTR_ID — tidak di-start/di-unpause" >&2
  exit 1
fi
ADMITTED_ID="$CTR_ID"; ADMITTED_NET="$NET_ID"
echo "ADMISSION: identitas persis id=$CTR_ID network_id=$NET_ID ip_terkonfigurasi=$CTR_CONFIGURED_IP status=$CTR_STATUS paused=$CTR_PAUSED"

# Dependensi terkonfigurasi juga sebelum start apa pun.
validate_deps_identity pin configured || fail_admission "identitas-dependensi-ditolak"

# --- 2) Keadaan awal: pause manual tidak di-unpause -------------------
STATE="$CTR_STATUS|$CTR_PAUSED"
PAUSED_OURS=0
if paused_marker_is_ours; then PAUSED_OURS=1; fi
case "$STATE" in
  "paused|true"|"running|true")
    if [ "$PAUSED_OURS" -ne 1 ] && [ "$RESUME_MANUAL" -ne 1 ]; then
      write_marker "$ADMISSION_FAILED_MARKER" "pause-manual-tidak-diunpause" || true
      rm -f "$VERIFIED_MARKER"
      echo "ADMISSION-GAGAL: deV2 id=$CTR_ID paused bukan oleh egress (marker tidak cocok ID), TIDAK di-unpause; operator: unpause manual lalu admisi, atau admisi --resume-manual eksplisit" >&2
      exit 1
    fi
    if [ "$PAUSED_OURS" -ne 1 ] && [ "$RESUME_MANUAL" -eq 1 ]; then
      echo "ADMISSION: --resume-manual eksplisit operator; pause manual akan di-unpause hanya sesudah validasi+aturan persis"
      write_marker "$PAUSED_MARKER" "resume-manual-operator" || fail_admission "tulis-marker-resume-manual-gagal"
      PAUSED_OURS=1
    fi
    ;;
esac

# --- 3) Jalan tapi aturan menyimpang/deny aktif: pause dulu -----------
if [ "$STATE" = "running|false" ]; then
  if deny_present || ! firewall_check_ok; then
    echo "ADMISSION: deV2 jalan tapi aturan tidak persis/deny aktif; pause sebelum perbaikan"
    ensure_contained "admisi-aturan-menyimpang" || fail_admission "pause-sebelum-perbaikan-gagal-deny-independen"
    PAUSED_OURS=1
    STATE="$CTR_STATUS|$CTR_PAUSED"
  fi
fi

# --- 4) Deny persisten + aturan penuh saat contained / jalan-persis ---
# Clear-deny hanya saat contained (berhenti/pause-ours/resume
# manual): membuka deny saat jalan hanya sesudah aturan normal
# terbukti persis di langkah ini juga.
case "$STATE" in
  "running|false") : ;; # aturan sudah persis + tanpa deny (langkah 3)
  *)
    "$FIREWALL_BIN" clear-deny 8>&- || fail_admission "clear-deny-gagal"
    ;;
esac
echo "ADMISSION: prearm deny persisten FORWARD+INPUT"
"$FIREWALL_BIN" prearm 8>&- || fail_admission "prearm-gagal"
"$FIREWALL_BIN" check-prearm 8>&- >/dev/null || fail_admission "check-prearm-gagal"

# --- 5) Dependensi: start hanya ID terpin terkonfigurasi persis -------
for dep in sink db; do
  if [ "$dep" = "sink" ]; then dep_id="$SINK_ID"; dep_status="$SINK_STATUS"; dep_paused="$SINK_PAUSED"; dep_name=staging-sink
  else dep_id="$DB_ID"; dep_status="$DB_STATUS"; dep_paused="$DB_PAUSED"; dep_name=deV2-db-iso; fi
  case "$dep_status|$dep_paused" in
    "running|false") : ;;
    "paused|true"|"running|true")
      fail_admission "dependensi-$dep_name-paused-manual-tidak-diunpause";;
    *)
      echo "ADMISSION: start dependensi $dep_name id=$dep_id (identitas terkonfigurasi persis)"
      "$DOCKER_BIN" start "$dep_id" </dev/null 8>&- >/dev/null 2>&1 \
        || fail_admission "docker-start-$dep_name-gagal"
      ;;
  esac
done
# Runtime dependensi wajib persis sebelum deV2 diterima.
validate_deps_identity pin runtime || fail_admission "runtime-dependensi-menyimpang"
[ "$SINK_ID" = "$PIN_SINK_ID" ] && [ "$DB_ID" = "$PIN_DB_ID" ] \
  || fail_admission "id-dependensi-berubah-selama-admisi"

echo "ADMISSION: apply+check aturan penuh"
"$FIREWALL_BIN" apply 8>&- || fail_admission "apply-penuh-gagal"
"$FIREWALL_BIN" check 8>&- >/dev/null || fail_admission "check-penuh-gagal"
deny_present && fail_admission "deny-independen-masih-aktif-sesudah-apply"

# ID deV2 tidak boleh berubah selama admisi (penggantian).
validate_container dev2 deV2 configured pin || fail_admission "identitas-berubah-selama-admisi"
[ "$CTR_ID" = "$ADMITTED_ID" ] && [ "$NET_ID" = "$ADMITTED_NET" ] \
  || fail_admission "id-container-berubah-selama-admisi-penggantian"
STATE="$CTR_STATUS|$CTR_PAUSED"

# --- 6) Start/unpause hanya sekarang ----------------------------------
case "$STATE" in
  "running|false") echo "ADMISSION: deV2 sudah jalan id=$CTR_ID, verifikasi ulang";;
  "paused|true"|"running|true")
    paused_marker_is_ours || fail_admission "pause-bukan-milik-egress-tidak-diunpause"
    echo "ADMISSION: unpause deV2 id=$CTR_ID (pause egress terikat ID)"
    "$DOCKER_BIN" unpause "$CTR_ID" </dev/null 8>&- >/dev/null 2>&1 \
      || fail_admission "unpause-gagal"
    ;;
  *)
    echo "ADMISSION: start deV2 id=$CTR_ID (identitas terkonfigurasi persis, aturan persis)"
    "$DOCKER_BIN" start "$CTR_ID" </dev/null 8>&- >/dev/null 2>&1 \
      || fail_admission "docker-start-deV2-gagal"
    ;;
esac

# Runtime persis + ID sama sesudah start/unpause, lalu verifikasi
# penuh (probe sintetis sink saja). Gagal = pause/deny lagi.
validate_container dev2 deV2 runtime pin || fail_admission "runtime-deV2-menyimpang-sesudah-start"
[ "$CTR_ID" = "$ADMITTED_ID" ] || fail_admission "id-berubah-sesudah-start"
if ! "$VERIFY_BIN" 8>&-; then
  fail_admission "verifikasi-penuh-sesudah-start-gagal"
fi
# Deny/aturan tidak boleh berubah di jendela verifikasi.
firewall_check_ok || fail_admission "aturan-berubah-sesudah-verifikasi"
deny_present && fail_admission "deny-aktif-sesudah-verifikasi"
validate_container dev2 deV2 runtime pin || fail_admission "runtime-berubah-sesudah-verifikasi"
[ "$CTR_ID" = "$ADMITTED_ID" ] || fail_admission "id-berubah-sesudah-verifikasi"

rm -f "$ADMISSION_FAILED_MARKER" "$RECONCILE_FAILED_MARKER" "$PREARM_FAILED_MARKER" "$HOOK_FAILED_MARKER" "$PAUSED_MARKER"
echo "ADMISSION-OK: deV2 id=$CTR_ID diterima sesudah identitas+egress terverifikasi $(date -Is)"
exit 0
