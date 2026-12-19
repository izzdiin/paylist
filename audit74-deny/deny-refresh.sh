#!/bin/bash
# Audit74 — orkestrasi refresh deny ujung ke ujung (host TUJUAN).
#
# Satu cron di host tujuan menjalankan seluruh rantai, berurutan:
#   ekspor segar di host sumber (SSH forced-command, kunci khusus)
#   -> transport SSH ketat (host-key terpin, BatchMode, IdentitiesOnly)
#   -> snapshot HMAC-SHA256 ditulis atomik mode 600 di /run/paylist-deny
#   -> impor atomik deny_cli.php refresh (CAS generation, epoch sumber
#      wajib lebih baru; snapshot sama = noop tanpa bump synced_at)
#   -> status deny_cli.php status (FRESH/WARN/STALE)
#
# Kegagalan tahap mana pun = exit nonzero + log bertahap, TANPA impor
# dan TANPA bump timestamp: set deny lama menua lalu fail-closed
# (reader TTL umur sumber 24 jam). Dilarang mengimpor ulang berkas
# snapshot tetap sebagai pengganti ekspor segar.
#
# Non-overlap: flock -n pada /run/paylist-deny/refresh-<profile>.lock;
# run yang bertabrakan exit 3 (SKIP), bukan antre dan bukan sukses.
# /run/paylist-deny dibuat ulang tiap run (mkdir -p + chmod 700)
# sehingga reboot/tmpfs bersih tidak mematikan cron; tmpfiles.d
# (paylist-deny.tmpfiles.conf) membuat direktori yang sama saat boot.
#
# Pemakaian:
#   deny-refresh.sh /opt/paylist/deny-refresh-<profile>.env
#   deny-refresh.sh /opt/paylist/deny-refresh-<profile>.env status-only
# Exit: 0 FRESH selesai | 1 selesai tetapi status WARN (umur >12 jam)
#       2 gagal tahap/status STALE/INVALID | 3 SKIP overlap.
#
# Config (root:root mode 600 di luar webroot) adalah batas kepercayaan
# operator: IMPORT_CMD/STATUS_CMD dijalankan via bash -c dengan env
# SNAPSHOT_PATH terisi. Contoh: deny-refresh.env.example.
#
# Audit74: batas waktu TOTAL job (JOB_TIMEOUT detik, default 300)
# membungkus seluruh run — ConnectTimeout SSH saja tidak cukup.
# Timeout = exit 2 stage=job-timeout; bila timeout terjadi sesudah
# impor mungkin committed, log menyebut generation tidak diketahui
# dan operator wajib membaca meta/status sebelum retry (epoch CAS
# mencegah impor snapshot yang sama menaikkan generation lagi).
# Status gagal SESUDAH impor sukses bukan rollback: log menyebut
# generation committed persis dari keluaran impor.
# Saat berjalan sebagai root, config/skrip/kunci dan direktori
# induknya wajib milik root dan tidak group/world-writable
# (mode saja bukan kepemilikan). Stderr sumber + keluaran
# impor/status diredaksi pola secret sebelum masuk log.

set -u
umask 077

CONFIG="${1:-${DENY_REFRESH_CONFIG:-/opt/paylist/deny-refresh.env}}"
MODE="${2:-refresh}"
PROFILE="?"
log() { printf '%s deny-refresh[%s] %s\n' "$(date '+%F %T %z')" "$PROFILE" "$*"; }
fail() { log "GAGAL stage=$1 rc=$2 $3"; exit 2; }
# Redaksi pola secret dari teks yang akan masuk log (defense-in-depth;
# pesan deny_cli sendiri string tetap tanpa nilai secret).
sanitize() {
    sed -E \
      -e 's/((password|passwd|secret|token|hmac|api[_-]?key|private[_-]?key)[[:space:]]*[=:][[:space:]]*)[^[:space:]]+/\1<redacted>/Ig' \
      -e 's/-----BEGIN [A-Z ]*PRIVATE KEY-----/<redacted>/g' \
      -e 's/[A-Za-z0-9+/_-]{40,}={0,2}/<redacted-long>/g'
}
# Kepemilikan root: hanya ditegakkan saat EUID=0 (cron produksi/
# staging). Harness non-root tidak bisa membuktikan owner root.
check_root_owned() { # path label
    [ "$(id -u)" -eq 0 ] || return 0
    local owner perm dir downer dperm
    owner="$(stat -c %u "$1" 2>/dev/null || echo '?')"
    perm="$(stat -c %a "$1" 2>/dev/null || echo '?')"
    [ "$owner" = "0" ] || fail owner 2 "$2 wajib milik root (uid=$owner): $1"
    case "${perm: -2:1}" in 2|3|6|7) fail owner 2 "$2 group-writable (mode $perm): $1" ;; esac
    case "${perm: -1}" in 2|3|6|7) fail owner 2 "$2 world-writable (mode $perm): $1" ;; esac
    dir="$(dirname "$1")"
    downer="$(stat -c %u "$dir" 2>/dev/null || echo '?')"
    dperm="$(stat -c %a "$dir" 2>/dev/null || echo '?')"
    [ "$downer" = "0" ] || fail owner 2 "direktori induk $2 wajib milik root (uid=$downer): $dir"
    case "${dperm: -2:1}" in 2|3|6|7) fail owner 2 "direktori induk $2 group-writable (mode $dperm): $dir" ;; esac
    case "${dperm: -1}" in 2|3|6|7) fail owner 2 "direktori induk $2 world-writable (mode $dperm): $dir" ;; esac
}
SELF="$(readlink -f "$0" 2>/dev/null || printf '%s' "$0")"

[ "$MODE" = "refresh" ] || [ "$MODE" = "status-only" ] \
    || fail config 2 "mode tidak dikenal: $MODE (refresh|status-only)"
[ -f "$CONFIG" ] || fail config 2 "config tidak ada: $CONFIG"
perm="$(stat -c %a "$CONFIG" 2>/dev/null || echo '?')"
case "$perm" in
    600|400) ;;
    *) fail config 2 "config wajib mode 600/400, sekarang $perm: $CONFIG" ;;
esac
check_root_owned "$CONFIG" config
check_root_owned "$SELF" skrip
# shellcheck disable=SC1090
. "$CONFIG"

: "${PROFILE:?config: PROFILE wajib}"
case "$PROFILE" in warganet|v2new) ;; *) fail config 2 "PROFILE tidak dikenal: $PROFILE" ;; esac
: "${IMPORT_CMD:?config: IMPORT_CMD wajib}"
: "${STATUS_CMD:?config: STATUS_CMD wajib}"
RUN_DIR="${RUN_DIR:-/run/paylist-deny}"
SNAPSHOT_PATH="${SNAPSHOT_PATH:-$RUN_DIR/snap-$PROFILE.json}"
SSH_TIMEOUT="${SSH_TIMEOUT:-30}"
export SNAPSHOT_PATH PROFILE
JOB_TIMEOUT="${JOB_TIMEOUT:-300}"
case "$JOB_TIMEOUT" in ''|*[!0-9]*) fail config 2 "JOB_TIMEOUT wajib integer detik: $JOB_TIMEOUT" ;; esac
[ "$JOB_TIMEOUT" -ge 10 ] && [ "$JOB_TIMEOUT" -le 1800 ] \
    || fail config 2 "JOB_TIMEOUT di luar rentang 10..1800: $JOB_TIMEOUT"
# Batas waktu total: jalankan ulang diri sendiri di bawah timeout(1).
# Induk hanya meneruskan exit code dan mencatat timeout; flock dan
# seluruh tahap berada di anak sehingga ikut terbatasi.
if [ "${DENY_JOB_TIMEOUT_APPLIED:-}" != "1" ]; then
    command -v timeout >/dev/null 2>&1 || fail config 2 "timeout(1) tidak ada, batas total tidak bisa ditegakkan"
    timeout --signal=TERM --kill-after=10s "${JOB_TIMEOUT}s" \
        env DENY_JOB_TIMEOUT_APPLIED=1 "$SELF" "$@"
    rc=$?
    if [ "$rc" -eq 124 ] || [ "$rc" -eq 137 ]; then
        fail job-timeout "$rc" "job melebihi batas total ${JOB_TIMEOUT}s dan dihentikan; generation committed TIDAK diketahui dari run ini (impor mungkin sudah committed sebelum timeout) — baca meta/status sebelum retry, jangan anggap rollback"
    fi
    exit "$rc"
fi

# Direktori runtime dibuat ulang sesudah reboot; mode ketat selalu.
mkdir -p "$RUN_DIR" || fail rundir 2 "mkdir $RUN_DIR gagal"
chmod 700 "$RUN_DIR" || fail rundir 2 "chmod 700 $RUN_DIR gagal"
[ "$(dirname "$SNAPSHOT_PATH")" = "$RUN_DIR" ] \
    || fail config 2 "SNAPSHOT_PATH wajib di dalam RUN_DIR ($RUN_DIR) agar rename atomik"

# Non-overlap: satu refresh/status per profile pada satu waktu.
exec 9>"$RUN_DIR/refresh-$PROFILE.lock" || fail lock 2 "lock tidak terbuka"
if ! flock -n 9; then
    log "SKIP overlap: run lain masih berjalan, tanpa ekspor/impor/bump"
    exit 3
fi

run_status() {
    local rc out
    out="$(mktemp "${RUN_DIR:-/tmp}/.status-$PROFILE.XXXXXX" 2>/dev/null || mktemp)"
    bash -c "$STATUS_CMD" >"$out" 2>&1
    rc=$?
    sanitize <"$out"
    rm -f "$out"
    case "$rc" in
        0) log "status FRESH" ;;
        1) log "status WARN (umur sumber >12 jam)" ;;
        *) log "status STALE/INVALID rc=$rc" ;;
    esac
    return "$rc"
}

# Staging bersama: hormati deploy-intent worker lain (regresi/deploy
# sedang berjalan) agar refresh tidak mengubah generation di tengah
# suite. Produksi tidak menyetel INTENT_FILE.
if [ "$MODE" = "refresh" ] && [ -n "${INTENT_FILE:-}" ] && [ -e "$INTENT_FILE" ]; then
    log "SKIP intent: $INTENT_FILE ada, tanpa ekspor/impor/bump"
    exit 3
fi

if [ "$MODE" = "status-only" ]; then
    run_status
    rc=$?
    [ "$rc" -le 1 ] && exit "$rc"
    exit 2
fi

: "${SOURCE_SSH_HOST:?config: SOURCE_SSH_HOST wajib}"
: "${SOURCE_SSH_USER:?config: SOURCE_SSH_USER wajib}"
: "${SOURCE_SSH_KEY:?config: SOURCE_SSH_KEY wajib}"
: "${SOURCE_KNOWN_HOSTS:?config: SOURCE_KNOWN_HOSTS wajib (host-key terpin)}"
[ -f "$SOURCE_SSH_KEY" ] || fail config 2 "kunci SSH sumber tidak ada: $SOURCE_SSH_KEY"
[ -f "$SOURCE_KNOWN_HOSTS" ] || fail config 2 "known_hosts terpin tidak ada: $SOURCE_KNOWN_HOSTS"
keyperm="$(stat -c %a "$SOURCE_SSH_KEY" 2>/dev/null || echo '?')"
case "$keyperm" in 600|400) ;; *) fail config 2 "kunci SSH wajib mode 600/400, sekarang $keyperm" ;; esac
check_root_owned "$SOURCE_SSH_KEY" "kunci SSH"
check_root_owned "$SOURCE_KNOWN_HOSTS" known_hosts

tmp="$(mktemp "$RUN_DIR/.snap-$PROFILE.XXXXXX")" || fail transport 2 "mktemp gagal"
err="$tmp.err"
trap 'rm -f "$tmp" "$err"' EXIT

ssh_opts=(
    -o BatchMode=yes
    -o IdentitiesOnly=yes
    -o StrictHostKeyChecking=yes
    -o "UserKnownHostsFile=$SOURCE_KNOWN_HOSTS"
    -o GlobalKnownHostsFile=/dev/null
    -o "ConnectTimeout=$SSH_TIMEOUT"
    -o ServerAliveInterval=10
    -o ServerAliveCountMax=3
    -i "$SOURCE_SSH_KEY"
)
if [ -n "${SOURCE_PROXY_COMMAND:-}" ]; then
    ssh_opts+=(-o "ProxyCommand=$SOURCE_PROXY_COMMAND")
fi

# Kunci di host sumber terikat forced-command deny-export-serve.sh:
# perintah klien diabaikan server, stdout hanya JSON snapshot segar
# yang baru diekspor + ditandatangani HMAC di sumber.
log "ekspor+transport mulai dari $SOURCE_SSH_USER@$SOURCE_SSH_HOST"
ssh "${ssh_opts[@]}" "$SOURCE_SSH_USER@$SOURCE_SSH_HOST" deny-export >"$tmp" 2>"$err"
rc=$?
if [ "$rc" -ne 0 ]; then
    log "stderr sumber (teredaksi): $(tail -n 3 "$err" 2>/dev/null | sanitize | tr '\n' ' ' | cut -c1-500)"
    fail transport "$rc" "ekspor/SSH sumber gagal, tanpa impor, tanpa bump"
fi
if [ ! -s "$tmp" ] || [ "$(head -c 1 "$tmp")" != "{" ]; then
    fail transport 2 "snapshot sumber kosong/bukan JSON, tanpa impor, tanpa bump"
fi
chmod 600 "$tmp" || fail transport 2 "chmod snapshot gagal"
# Rename atomik dalam direktori yang sama; berkas lama tidak pernah
# terlihat setengah tertulis oleh pembaca lain.
mv -f "$tmp" "$SNAPSHOT_PATH" || fail transport 2 "rename snapshot atomik gagal"
trap 'rm -f "$err"' EXIT
log "snapshot segar diterima bytes=$(stat -c %s "$SNAPSHOT_PATH") sha256_12=$(sha256sum "$SNAPSHOT_PATH" | cut -c1-12)"

imp_out="$err.import"
bash -c "$IMPORT_CMD" >"$imp_out" 2>&1
rc=$?
sanitize <"$imp_out"
COMMITTED_GEN="$(grep -oE 'generation=[0-9]+' "$imp_out" | head -n 1 | cut -d= -f2)"
rm -f "$imp_out"
if [ "$rc" -ne 0 ] && [ -z "$COMMITTED_GEN" ]; then
    fail import "$rc" "impor atomik gagal tanpa generation committed terbaca, set deny lama tidak berubah menurut keluaran impor"
fi
if [ "$rc" -ne 0 ]; then
    # deny_cli refresh exit 2 bila status pasca-impor STALE walau
    # impor sudah committed. Itu bukan rollback.
    log "impor COMMITTED generation=$COMMITTED_GEN walau rc impor=$rc; kegagalan status berikutnya TIDAK me-rollback generation ini"
else
    log "impor atomik selesai COMMITTED generation=${COMMITTED_GEN:-tidak-terbaca}"
fi

run_status
rc=$?
[ "$rc" -le 1 ] && { log "SELESAI rc=$rc committed_generation=${COMMITTED_GEN:-tidak-terbaca}"; exit "$rc"; }
fail status "$rc" "status tidak FRESH/WARN SESUDAH impor COMMITTED generation=${COMMITTED_GEN:-tidak-terbaca}; ini BUKAN rollback — generation itu tetap berlaku, periksa meta/status dan jangan impor ulang membabi buta"
