#!/bin/bash
# Audit74 — sisi SUMBER ekspor deny, dipasang sebagai forced-command
# pada kunci SSH khusus di authorized_keys host sumber:
#
#   restrict,command="/opt/paylist/deny-export-serve.sh" ssh-ed25519 AAAA... paylist-deny-pull-<profile>
#
# Kunci itu tidak bisa membuka shell, port-forward, agent, atau
# menjalankan perintah lain: sshd selalu menjalankan berkas ini,
# apa pun yang diminta klien. Satu-satunya keluaran stdout adalah
# JSON snapshot deny yang BARU diekspor saat itu juga oleh
# deny_cli.php export (koneksi read-only khusus, identitas DB
# terverifikasi, ditandatangani HMAC-SHA256). Semua log ke stderr.
#
# Non-overlap ekspor: flock -n; ekspor bersamaan kedua exit 3 tanpa
# keluaran, host tujuan mencatat kegagalan transport dan mencoba
# lagi pada jadwal berikutnya (set deny tujuan menua fail-closed,
# tidak ada timestamp yang di-bump di sisi mana pun).
# /run/paylist-deny dibuat ulang tiap run (reboot aman), mode 700.
#
# Config: /opt/paylist/deny-export.env (root mode 600, di luar
# webroot) mendefinisikan EXPORT_CMD yang menulis snapshot segar ke
# berkas pada env SNAPSHOT_OUT. Contoh: deny-export.env.example.

set -u
umask 077
# Audit74: batas waktu TOTAL ekspor (JOB_TIMEOUT detik, default 120)
# + kepemilikan root config/skrip saat EUID=0 + stderr ekspor
# diredaksi pola secret sebelum diteruskan ke host tujuan/log.
sanitize() {
    sed -E \
      -e 's/((password|passwd|secret|token|hmac|api[_-]?key|private[_-]?key)[[:space:]]*[=:][[:space:]]*)[^[:space:]]+/\1<redacted>/Ig' \
      -e 's/-----BEGIN [A-Z ]*PRIVATE KEY-----/<redacted>/g' \
      -e 's/[A-Za-z0-9+/_-]{40,}={0,2}/<redacted-long>/g'
}
check_root_owned() {
    [ "$(id -u)" -eq 0 ] || return 0
    local owner perm dir downer dperm
    owner="$(stat -c %u "$1" 2>/dev/null || echo '?')"
    perm="$(stat -c %a "$1" 2>/dev/null || echo '?')"
    [ "$owner" = "0" ] || { log "GAGAL $2 wajib milik root (uid=$owner): $1"; exit 2; }
    case "${perm: -2:1}" in 2|3|6|7) log "GAGAL $2 group-writable (mode $perm): $1"; exit 2 ;; esac
    case "${perm: -1}" in 2|3|6|7) log "GAGAL $2 world-writable (mode $perm): $1"; exit 2 ;; esac
    dir="$(dirname "$1")"
    downer="$(stat -c %u "$dir" 2>/dev/null || echo '?')"
    dperm="$(stat -c %a "$dir" 2>/dev/null || echo '?')"
    [ "$downer" = "0" ] || { log "GAGAL direktori induk $2 wajib milik root (uid=$downer): $dir"; exit 2; }
    case "${dperm: -2:1}" in 2|3|6|7) log "GAGAL direktori induk $2 group-writable (mode $dperm): $dir"; exit 2 ;; esac
    case "${dperm: -1}" in 2|3|6|7) log "GAGAL direktori induk $2 world-writable (mode $dperm): $dir"; exit 2 ;; esac
}
SELF="$(readlink -f "$0" 2>/dev/null || printf '%s' "$0")"

CONFIG="${DENY_EXPORT_CONFIG:-/opt/paylist/deny-export.env}"
log() { printf '%s deny-export-serve %s\n' "$(date '+%F %T %z')" "$*" >&2; }

[ -f "$CONFIG" ] || { log "GAGAL config tidak ada: $CONFIG"; exit 2; }
perm="$(stat -c %a "$CONFIG" 2>/dev/null || echo '?')"
case "$perm" in
    600|400) ;;
    *) log "GAGAL config wajib mode 600/400, sekarang $perm"; exit 2 ;;
esac
check_root_owned "$CONFIG" config
check_root_owned "$SELF" skrip
# shellcheck disable=SC1090
. "$CONFIG"
: "${EXPORT_CMD:?config: EXPORT_CMD wajib}"
RUN_DIR="${RUN_DIR:-/run/paylist-deny}"
JOB_TIMEOUT="${JOB_TIMEOUT:-120}"
case "$JOB_TIMEOUT" in ''|*[!0-9]*) log "GAGAL JOB_TIMEOUT wajib integer detik: $JOB_TIMEOUT"; exit 2 ;; esac
if [ "$JOB_TIMEOUT" -lt 10 ] || [ "$JOB_TIMEOUT" -gt 900 ]; then
    log "GAGAL JOB_TIMEOUT di luar rentang 10..900: $JOB_TIMEOUT"; exit 2
fi
if [ "${DENY_JOB_TIMEOUT_APPLIED:-}" != "1" ]; then
    command -v timeout >/dev/null 2>&1 || { log "GAGAL timeout(1) tidak ada"; exit 2; }
    timeout --signal=TERM --kill-after=10s "${JOB_TIMEOUT}s" \
        env DENY_JOB_TIMEOUT_APPLIED=1 "$SELF" "$@"
    rc=$?
    if [ "$rc" -eq 124 ] || [ "$rc" -eq 137 ]; then
        log "GAGAL stage=job-timeout rc=$rc ekspor melebihi batas total ${JOB_TIMEOUT}s, tanpa keluaran snapshot"
        exit 2
    fi
    exit "$rc"
fi

mkdir -p "$RUN_DIR" || { log "GAGAL mkdir $RUN_DIR"; exit 2; }
chmod 700 "$RUN_DIR" || { log "GAGAL chmod 700 $RUN_DIR"; exit 2; }

exec 9>"$RUN_DIR/export.lock" || { log "GAGAL lock tidak terbuka"; exit 2; }
if ! flock -n 9; then
    log "SKIP overlap: ekspor lain masih berjalan"
    exit 3
fi

tmp="$(mktemp "$RUN_DIR/.export.XXXXXX")" || { log "GAGAL mktemp"; exit 2; }
err="$tmp.err"
trap 'rm -f "$tmp" "$err"' EXIT
export SNAPSHOT_OUT="$tmp"

# stdout+stderr EXPORT_CMD ditangkap; stdout serve murni JSON dan
# hanya ekor stderr teredaksi yang diteruskan (tanpa secret).
bash -c "$EXPORT_CMD" >"$err" 2>&1
rc=$?
if [ "$rc" -ne 0 ]; then
    log "stderr ekspor (teredaksi): $(tail -n 3 "$err" 2>/dev/null | sanitize | tr '\n' ' ' | cut -c1-500)"
    log "GAGAL stage=export rc=$rc tanpa keluaran snapshot"
    exit 2
fi
tail -n 3 "$err" 2>/dev/null | sanitize >&2
if [ ! -s "$tmp" ] || [ "$(head -c 1 "$tmp")" != "{" ]; then
    log "GAGAL stage=export snapshot kosong/bukan JSON"
    exit 2
fi
chmod 600 "$tmp" || { log "GAGAL chmod snapshot"; exit 2; }
log "ekspor segar bytes=$(stat -c %s "$tmp") sha256_12=$(sha256sum "$tmp" | cut -c1-12)"
cat "$tmp"
