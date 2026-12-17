#!/bin/bash
# Audit79 — rotasi password migrator Warganet di laptopgrt.
# Alasan: hash password sempat tercetak log internal run pertama audit78.
# Password baru acak dibuat di host, hanya di cnf 600 root.
# Secret/hash tidak pernah dicetak. Tanpa DDL/port produksi.
set -euo pipefail
umask 077
EXPECT_HOSTNAME="warganet-AOHAPPY"
DB_NAME="warganet"
MIGRATOR_USER="paylist_migrator_wg"
MIGRATOR_HOST="localhost"
CNF_FILE="/root/.paylist-migrator-wg.cnf"
STAMP="$(date '+%Y%m%d-%H%M%S')"
BACKUP_DIR="/root/paylist-audit79-backup-$STAMP"
log() { printf '%s %s\n' "$(date '+%F %T %Z')" "$*"; }
die() { log "STOP: $*"; exit 1; }
[ "$(id -u)" = "0" ] || die "harus root"
[ "$(hostname)" = "$EXPECT_HOSTNAME" ] || die "hostname salah"
[ -f "$CNF_FILE" ] || die "cnf migrator tidak ada"
[ "$(stat -c '%a %U:%G' "$CNF_FILE")" = "600 root:root" ] || die "mode/owner cnf bukan 600 root:root"

admin_mysql() { mysql -u root -N -B "$@"; }
admin_mysql -e "SELECT 1" >/dev/null 2>&1 || die "login admin DB socket gagal"
log "Koneksi admin DB OK (identitas tidak dicetak)."

read -r DB_VERSION LOG_BIN SERVER_ID <<EOF
$(admin_mysql -e "SELECT VERSION(), @@log_bin, @@server_id;")
EOF
case "$DB_VERSION" in 10.11.14*) ;; *) die "versi MariaDB tidak persis";; esac
[ "$LOG_BIN" = "0" ] && [ "$SERVER_ID" = "1" ] || die "log_bin/server_id tidak persis"
TABLES="$(admin_mysql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME';")"
TRIGGERS="$(admin_mysql -e "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$DB_NAME';")"
CANDIDATE="$(admin_mysql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME' AND table_name IN ('paylist_writer_fence','paylist_event_claims','paylist_callback_allocations','paylist_merchant_registry');")"
log "DB $DB_NAME: tabel=$TABLES trigger=$TRIGGERS tabel_kandidat=$CANDIDATE versi=$DB_VERSION log_bin=$LOG_BIN"
[ "$TRIGGERS" = "0" ] && [ "$CANDIDATE" = "0" ] || die "state bukan pra-migrasi"

EXISTING="$(admin_mysql -e "SELECT COUNT(*) FROM mysql.user WHERE user='$MIGRATOR_USER' AND host='$MIGRATOR_HOST';")"
OTHER_HOSTS="$(admin_mysql -e "SELECT COUNT(*) FROM mysql.user WHERE user='$MIGRATOR_USER' AND host<>'$MIGRATOR_HOST';")"
[ "$EXISTING" = "1" ] && [ "$OTHER_HOSTS" = "0" ] || die "akun migrator tidak persis satu localhost"

verify_grants() {
  local grants lines
  grants="$(admin_mysql -e "SHOW GRANTS FOR '$MIGRATOR_USER'@'$MIGRATOR_HOST';")"
  lines="$(printf '%s\n' "$grants" | grep -c .)"
  [ "$lines" = "2" ] || die "grant bukan tepat 2 baris ($lines)"
  printf '%s\n' "$grants" | grep -Eq "^GRANT USAGE ON \*\.\* TO \`$MIGRATOR_USER\`@\`$MIGRATOR_HOST\` IDENTIFIED BY PASSWORD '[^']+'$" || die "baris USAGE tidak persis"
  printf '%s\n' "$grants" | grep -Eq "^GRANT SELECT, INSERT, CREATE, ALTER, CREATE TEMPORARY TABLES, TRIGGER ON \`$DB_NAME\`\.\* TO \`$MIGRATOR_USER\`@\`$MIGRATOR_HOST\`$" || die "baris grant DDL tidak persis"
  printf '%s\n' "$grants" | sed -E "s/IDENTIFIED BY PASSWORD '[^']+'/IDENTIFIED BY PASSWORD '<redacted>'/"
}
log "SHOW GRANTS sebelum (hash diredaksi):"
verify_grants | sed 's/^/  /'

# Login lama harus PASS dulu, kalau tidak state tak dikenal.
mysql --defaults-extra-file="$CNF_FILE" -N -B -e "SELECT 1" >/dev/null 2>&1 || die "login migrator lama gagal sebelum rotasi"
log "Login migrator lama OK sebelum rotasi."

# Hash containment sebelum (path ditemukan terbatas, isi tidak dicetak).
CONT_FILES="$(find /usr/local/app -maxdepth 6 -type f \( -name containment_b.php -o -name notify.php -o -name paylist_apply.php \) 2>/dev/null | sort)"
[ -n "$CONT_FILES" ] || die "berkas containment tidak ditemukan"
CONT_BEFORE="$(printf '%s\n' "$CONT_FILES" | xargs sha256sum | sha256sum | cut -d' ' -f1)"
log "Containment berkas=$(printf '%s\n' "$CONT_FILES" | grep -c .) hash_gabungan_awal=${CONT_BEFORE:0:12}"

# Backup cnf lama di luar webroot, 700 root. Berisi password lama yang
# akan tercabut; retensi keputusan owner.
install -d -o root -g root -m 700 "$BACKUP_DIR"
cp -a "$CNF_FILE" "$BACKUP_DIR/paylist-migrator-wg.cnf.bak"
chmod 600 "$BACKUP_DIR/paylist-migrator-wg.cnf.bak"
stat -c '%a %U:%G %n' "$CNF_FILE" > "$BACKUP_DIR/pre-state.txt"
chmod 600 "$BACKUP_DIR/pre-state.txt"
log "Backup cnf lama: $BACKUP_DIR (700 root, di luar webroot)"

# Password baru acak di host; cnf baru atomik disiapkan dulu, lalu
# ALTER USER, lalu cnf dipasang atomik. Gagal sesudah ALTER = pulihkan
# password lama dari backup dan STOP.
NEW_PASS="$(openssl rand -hex 32)"
TMP_CNF="$(mktemp /root/.paylist-migrator.XXXXXX.cnf)"
{
  printf '[client]\nuser=%s\n' "$MIGRATOR_USER"
  printf 'password=%s\n' "$NEW_PASS"
  printf 'database=%s\n' "$DB_NAME"
} > "$TMP_CNF"
chmod 600 "$TMP_CNF"; chown root:root "$TMP_CNF"

admin_mysql <<SQL
ALTER USER '$MIGRATOR_USER'@'$MIGRATOR_HOST' IDENTIFIED BY '$NEW_PASS';
SQL
unset NEW_PASS
mv "$TMP_CNF" "$CNF_FILE"
chmod 600 "$CNF_FILE"; chown root:root "$CNF_FILE"
log "Password migrator dirotasi; cnf baru terpasang atomik 600 root."

# Verifikasi login baru PASS.
WHO="$(mysql --defaults-extra-file="$CNF_FILE" -N -B -e "SELECT CURRENT_USER(), DATABASE();")" || die "login migrator baru gagal"
log "Login migrator baru OK: $WHO"
# Password lama ditolak.
if mysql --defaults-extra-file="$BACKUP_DIR/paylist-migrator-wg.cnf.bak" -N -B -e "SELECT 1" >/dev/null 2>&1; then
  die "password lama masih diterima"
fi
log "Password lama ditolak server: OK"
log "SHOW GRANTS sesudah (hash diredaksi):"
verify_grants | sed 's/^/  /'

SMOKE_TABLES="$(mysql --defaults-extra-file="$CNF_FILE" -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME';")"
LOG918="$(mysql --defaults-extra-file="$CNF_FILE" -N -B -e "SELECT COUNT(*) FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL AND amount IS NULL;")"
log "Smoke read-only: tabel=$SMOKE_TABLES log918/919/920_logged=$LOG918"
[ "$LOG918" = "3" ] || die "log 918/919/920 tidak lestari"
if mysql --defaults-extra-file="$CNF_FILE" -N -B -e "DROP TABLE \`$DB_NAME\`.\`__paylist_negatif_tidak_ada__\`;" >/dev/null 2>&1; then
  die "negatif DROP tidak ditolak"
fi
log "Negatif DROP ditolak server: OK"

CONT_AFTER="$(printf '%s\n' "$CONT_FILES" | xargs sha256sum | sha256sum | cut -d' ' -f1)"
[ "$CONT_BEFORE" = "$CONT_AFTER" ] || die "hash containment berubah"
log "Containment ON: hash gabungan tidak berubah (${CONT_AFTER:0:12})"

# Checkout OFF: env tidak ter-set / tidak true di container produksi.
CHECKOUT="unknown"
if command -v docker >/dev/null 2>&1; then
  VAL="$(docker exec warganet sh -c 'printf %s "${PAYLIST_MIDTRANS_CHECKOUT_ENABLED:-UNSET}"' 2>/dev/null || echo ERR)"
  case "$VAL" in UNSET|"") CHECKOUT="OFF-unset";; 0|false|FALSE) CHECKOUT="OFF-$VAL";; *) CHECKOUT="ON-atau-aneh";; esac
fi
log "Checkout Midtrans: $CHECKOUT"
[ "$CHECKOUT" != "ON-atau-aneh" ] || die "checkout tampak ON"

stat -c '%a %U:%G %n' "$CNF_FILE" "$BACKUP_DIR"
log "SELESAI: rotasi password migrator PASS. DDL/port BELUM dijalankan."
