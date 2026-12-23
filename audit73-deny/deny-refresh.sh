#!/bin/bash
# Audit73 — orkestrasi refresh deny ujung ke ujung (host TUJUAN).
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

set -u
umask 077

CONFIG="${1:-${DENY_REFRESH_CONFIG:-/opt/paylist/deny-refresh.env}}"
MODE="${2:-refresh}"
PROFILE="?"
log() { printf '%s deny-refresh[%s] %s\n' "$(date '+%F %T %z')" "$PROFILE" "$*"; }
fail() { log "GAGAL stage=$1 rc=$2 $3"; exit 2; }

[ "$MODE" = "refresh" ] || [ "$MODE" = "status-only" ] \
    || fail config 2 "mode tidak dikenal: $MODE (refresh|status-only)"
[ -f "$CONFIG" ] || fail config 2 "config tidak ada: $CONFIG"
perm="$(stat -c %a "$CONFIG" 2>/dev/null || echo '?')"
case "$perm" in
    600|400) ;;
    *) fail config 2 "config wajib mode 600/400, sekarang $perm: $CONFIG" ;;
esac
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
    local rc
    bash -c "$STATUS_CMD"
    rc=$?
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
    log "stderr sumber: $(tail -n 3 "$err" 2>/dev/null | tr '\n' ' ')"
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

bash -c "$IMPORT_CMD"
rc=$?
[ "$rc" -eq 0 ] || fail import "$rc" "impor atomik gagal, set deny lama tidak berubah"
log "impor atomik selesai"

run_status
rc=$?
[ "$rc" -le 1 ] && { log "SELESAI rc=$rc"; exit "$rc"; }
fail status "$rc" "refresh selesai tetapi status tidak FRESH/WARN"
