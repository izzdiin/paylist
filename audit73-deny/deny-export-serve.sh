#!/bin/bash
# Audit73 — sisi SUMBER ekspor deny, dipasang sebagai forced-command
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

CONFIG="${DENY_EXPORT_CONFIG:-/opt/paylist/deny-export.env}"
log() { printf '%s deny-export-serve %s\n' "$(date '+%F %T %z')" "$*" >&2; }

[ -f "$CONFIG" ] || { log "GAGAL config tidak ada: $CONFIG"; exit 2; }
perm="$(stat -c %a "$CONFIG" 2>/dev/null || echo '?')"
case "$perm" in
    600|400) ;;
    *) log "GAGAL config wajib mode 600/400, sekarang $perm"; exit 2 ;;
esac
# shellcheck disable=SC1090
. "$CONFIG"
: "${EXPORT_CMD:?config: EXPORT_CMD wajib}"
RUN_DIR="${RUN_DIR:-/run/paylist-deny}"

mkdir -p "$RUN_DIR" || { log "GAGAL mkdir $RUN_DIR"; exit 2; }
chmod 700 "$RUN_DIR" || { log "GAGAL chmod 700 $RUN_DIR"; exit 2; }

exec 9>"$RUN_DIR/export.lock" || { log "GAGAL lock tidak terbuka"; exit 2; }
if ! flock -n 9; then
    log "SKIP overlap: ekspor lain masih berjalan"
    exit 3
fi

tmp="$(mktemp "$RUN_DIR/.export.XXXXXX")" || { log "GAGAL mktemp"; exit 2; }
trap 'rm -f "$tmp"' EXIT
export SNAPSHOT_OUT="$tmp"

# stdout EXPORT_CMD dialihkan ke stderr agar stdout murni JSON.
bash -c "$EXPORT_CMD" >&2
rc=$?
if [ "$rc" -ne 0 ]; then
    log "GAGAL stage=export rc=$rc tanpa keluaran snapshot"
    exit 2
fi
if [ ! -s "$tmp" ] || [ "$(head -c 1 "$tmp")" != "{" ]; then
    log "GAGAL stage=export snapshot kosong/bukan JSON"
    exit 2
fi
chmod 600 "$tmp" || { log "GAGAL chmod snapshot"; exit 2; }
log "ekspor segar bytes=$(stat -c %s "$tmp") sha256_12=$(sha256sum "$tmp" | cut -c1-12)"
cat "$tmp"
