#!/bin/bash
# Audit77 — Persiapan migrator Paylist Warganet di laptopgrt (opsi 1 owner).
#
# Dijalankan OWNER sendiri sebagai root di laptopgrt:
#   sudo bash audit77-persiapan-migrator-laptopgrt.sh
# Periksa isi berkas ini sebelum menjalankan. Skrip TIDAK menjalankan
# DDL migrasi, TIDAK mengubah berkas aplikasi, TIDAK mengaktifkan
# cron deny-refresh, dan TIDAK mencetak secret apa pun.
#
# Yang dilakukan (idempoten, fail-closed):
#   1. Verifikasi host/DB persis: hostname warganet-AOHAPPY, MariaDB
#      10.11.14, DB `warganet`, log_bin=0, trigger=0, tabel kandidat
#      migrasi belum ada (bila sudah ada = STOP, state tak dikenal).
#   2. Buat akun DB `paylist_migrator_wg`@`localhost` bila belum ada,
#      password acak dibuat di host, disimpan hanya di
#      /root/.paylist-migrator-wg.cnf (600 root). Akun yang sudah ada
#      dengan grant lebih luas dari template = STOP, tidak dipakai
#      ulang diam-diam.
#   3. Grant fase DDL persis audit72 (satu DB, tanpa ALL/SUPER/
#      GRANT OPTION/DROP/UPDATE/DELETE/INDEX):
#        SELECT, INSERT, CREATE, ALTER, TRIGGER,
#        CREATE TEMPORARY TABLES ON `warganet`.*
#      Grant runtime definer TIDAK diberikan sekarang: tabel subject
#      belum ada sebelum DDL; revoke+grant runtime dilakukan di dalam
#      jendela sesudah DDL+verify PASS (audit72-grants-warganet.sql).
#   4. Direktori root-owned: /opt/paylist-prod (700),
#      /usr/local/app/app-warganet-backups/audit-jendela (700, di luar
#      webroot), /var/log/paylist-deny.log (600), tmpfiles
#      /run/paylist-deny, logrotate. Cron deny-refresh ditulis
#      NONAKTIF di /opt/paylist-prod/deny-refresh.cron.disabled;
#      pengaktifan hanya di dalam jendela sesudah dua generasi deny
#      segar terbukti (checklist audit75 Fase 3).
#   5. Verifikasi: SHOW GRANTS persis, login migrator, smoke read-only
#      (hitung tabel, log 918/919/920), negatif DROP ditolak.
#
# Rollback persiapan (manual, keputusan owner):
#   DROP USER 'paylist_migrator_wg'@'localhost';
#   rm -f /root/.paylist-migrator-wg.cnf
#   rm -rf /opt/paylist-prod   # hanya bila belum ada isi produksi
# Direktori backup jangan dihapus tanpa izin per item owner.
#
# Dry-run (tanpa mutasi, tanpa root): DRY_RUN=1 bash berkas-ini
set -euo pipefail
umask 077

DRY_RUN="${DRY_RUN:-0}"
EXPECT_HOSTNAME="warganet-AOHAPPY"
DB_NAME="warganet"
MIGRATOR_USER="paylist_migrator_wg"
MIGRATOR_HOST="localhost"
CNF_FILE="/root/.paylist-migrator-wg.cnf"
OPT_DIR="/opt/paylist-prod"
BACKUP_DIR="/usr/local/app/app-warganet-backups/audit-jendela"
DENY_LOG="/var/log/paylist-deny.log"
GRANT_DDL="SELECT, INSERT, CREATE, ALTER, TRIGGER, CREATE TEMPORARY TABLES"

log() { printf '%s %s\n' "$(date '+%F %T %Z')" "$*"; }
die() { log "STOP: $*"; exit 1; }

if [ "$DRY_RUN" = "1" ]; then
  log "DRY_RUN: tidak ada mutasi. Rencana:"
  log "  akun   : '$MIGRATOR_USER'@'$MIGRATOR_HOST' (password acak di host -> $CNF_FILE 600 root)"
  log "  grant  : GRANT $GRANT_DDL ON \`$DB_NAME\`.* (fase DDL audit72 saja)"
  log "  dir    : $OPT_DIR 700 root, $BACKUP_DIR 700 root, $DENY_LOG 600 root"
  log "  cron   : $OPT_DIR/deny-refresh.cron.disabled (NONAKTIF, bukan di /etc/cron.d)"
  log "  verify : SHOW GRANTS persis, login migrator, smoke read-only, negatif DROP"
  exit 0
fi

[ "$(id -u)" = "0" ] || die "harus root: jalankan dengan sudo bash $0"
[ "$(hostname)" = "$EXPECT_HOSTNAME" ] || die "hostname $(hostname) != $EXPECT_HOSTNAME, host salah"
command -v mysql >/dev/null || die "mysql client tidak ditemukan"
command -v openssl >/dev/null || die "openssl tidak ditemukan"

# --- Koneksi admin DB -------------------------------------------------------
# Coba root via socket (unix_socket auth). Bila gagal, minta kredensial
# admin secara interaktif; password tidak dicetak dan tidak disimpan.
ADMIN_CNF=""
cleanup() { if [ -n "$ADMIN_CNF" ]; then rm -f "$ADMIN_CNF"; fi; return 0; }
trap cleanup EXIT

admin_mysql() {
  if [ -n "$ADMIN_CNF" ]; then
    mysql --defaults-extra-file="$ADMIN_CNF" -N -B "$@"
  else
    mysql -u root -N -B "$@"
  fi
}

if ! admin_mysql -e "SELECT 1" >/dev/null 2>&1; then
  log "Login root DB via socket gagal; minta kredensial admin DB."
  read -r -p "User admin DB [root]: " ADMIN_USER
  ADMIN_USER="${ADMIN_USER:-root}"
  read -r -s -p "Password admin DB (tidak ditampilkan): " ADMIN_PASS; echo
  [ -n "$ADMIN_PASS" ] || die "password admin kosong"
  ADMIN_CNF="$(mktemp /root/.paylist-admin.XXXXXX.cnf)"
  chmod 600 "$ADMIN_CNF"
  {
    printf '[client]\nuser=%s\n' "$ADMIN_USER"
    printf 'password=%s\n' "$ADMIN_PASS"
  } > "$ADMIN_CNF"
  unset ADMIN_PASS
  admin_mysql -e "SELECT 1" >/dev/null 2>&1 || die "login admin DB tetap gagal"
fi
log "Koneksi admin DB OK (identitas tidak dicetak)."

# --- Verifikasi state persis (fail-closed) ----------------------------------
read -r DB_VERSION LOG_BIN SERVER_ID <<EOF
$(admin_mysql -e "SELECT VERSION(), @@log_bin, @@server_id;")
EOF
case "$DB_VERSION" in
  10.11.14*) ;;
  *) die "versi MariaDB $DB_VERSION != 10.11.14 target rehearsal" ;;
esac
[ "$LOG_BIN" = "0" ] || die "log_bin=$LOG_BIN; binlog aktif = STOP keputusan owner (errno 1419), jangan tambah SUPER"
[ "$SERVER_ID" = "1" ] || die "server_id=$SERVER_ID != 1"

TABLES="$(admin_mysql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME';")"
TRIGGERS="$(admin_mysql -e "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$DB_NAME';")"
CANDIDATE="$(admin_mysql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME' AND table_name IN ('paylist_writer_fence','paylist_event_claims','paylist_callback_allocations','paylist_merchant_registry');")"
log "DB $DB_NAME: tabel=$TABLES trigger=$TRIGGERS tabel_kandidat=$CANDIDATE versi=$DB_VERSION log_bin=$LOG_BIN"
[ "$TRIGGERS" = "0" ] || die "trigger sudah ada ($TRIGGERS); state bukan pra-migrasi, STOP"
[ "$CANDIDATE" = "0" ] || die "tabel kandidat migrasi sudah ada; DDL mungkin parsial, STOP nilai state dulu"

# --- Akun migrator ----------------------------------------------------------
EXISTING="$(admin_mysql -e "SELECT COUNT(*) FROM mysql.user WHERE user='$MIGRATOR_USER' AND host='$MIGRATOR_HOST';")"
OTHER_HOSTS="$(admin_mysql -e "SELECT COUNT(*) FROM mysql.user WHERE user='$MIGRATOR_USER' AND host<>'$MIGRATOR_HOST';")"
[ "$OTHER_HOSTS" = "0" ] || die "akun $MIGRATOR_USER ada di host lain; periksa manual, STOP"

if [ "$EXISTING" = "1" ]; then
  [ -f "$CNF_FILE" ] || die "akun migrator sudah ada tetapi $CNF_FILE tidak ada; tidak bisa verifikasi, STOP"
  log "Akun migrator sudah ada; verifikasi grant + login, password tidak diganti."
else
  [ ! -e "$CNF_FILE" ] || die "$CNF_FILE ada tetapi akun belum ada; state tak konsisten, STOP"
  MIGRATOR_PASS="$(openssl rand -hex 32)"
  admin_mysql <<SQL
CREATE USER '$MIGRATOR_USER'@'$MIGRATOR_HOST' IDENTIFIED BY '$MIGRATOR_PASS';
SQL
  # Tulis cnf atomik 600 root; password tidak pernah dicetak.
  TMP_CNF="$(mktemp /root/.paylist-migrator.XXXXXX.cnf)"
  {
    printf '[client]\nuser=%s\n' "$MIGRATOR_USER"
    printf 'password=%s\n' "$MIGRATOR_PASS"
    printf 'database=%s\n' "$DB_NAME"
  } > "$TMP_CNF"
  chmod 600 "$TMP_CNF"
  chown root:root "$TMP_CNF"
  mv "$TMP_CNF" "$CNF_FILE"
  unset MIGRATOR_PASS
  log "Akun migrator dibuat; password tersimpan hanya di $CNF_FILE (600 root)."
fi

# Grant fase DDL persis audit72. Idempoten; grant ekstra terdeteksi di
# verifikasi bawah dan menyebabkan STOP (tidak dicabut diam-diam).
admin_mysql <<SQL
GRANT $GRANT_DDL ON \`$DB_NAME\`.* TO '$MIGRATOR_USER'@'$MIGRATOR_HOST';
SQL

# --- Direktori + berkas root-owned ------------------------------------------
install -d -o root -g root -m 700 "$OPT_DIR"
install -d -o root -g root -m 700 "$(dirname "$BACKUP_DIR")"
install -d -o root -g root -m 700 "$BACKUP_DIR"
[ -e "$DENY_LOG" ] || install -o root -g root -m 600 /dev/null "$DENY_LOG"
chmod 600 "$DENY_LOG"; chown root:root "$DENY_LOG"

# tmpfiles /run/paylist-deny (dibuat ulang tiap boot; juga dibuat sekarang)
printf 'd /run/paylist-deny 0700 root root -\n' > /etc/tmpfiles.d/paylist-deny.conf
chmod 644 /etc/tmpfiles.d/paylist-deny.conf
install -d -o root -g root -m 700 /run/paylist-deny

cat > /etc/logrotate.d/paylist-deny <<'EOF'
/var/log/paylist-deny.log {
    weekly
    rotate 8
    compress
    missingok
    notifempty
    create 0600 root root
}
EOF
chmod 644 /etc/logrotate.d/paylist-deny

# Cron deny-refresh NONAKTIF: template di /opt, BUKAN /etc/cron.d.
# Pengaktifan hanya dalam jendela sesudah dua generasi segar terbukti.
cat > "$OPT_DIR/deny-refresh.cron.disabled" <<'EOF'
# NONAKTIF — jangan salin ke /etc/cron.d sebelum gerbang Fase 3
# checklist audit75 PASS (dua generasi deny segar manual + kegagalan
# sumber fail-closed terbukti). Menit warganet 7 (audit75).
# 7  */6 * * * root /opt/paylist-prod/deny-refresh.sh /opt/paylist-prod/deny-refresh-warganet.env >> /var/log/paylist-deny.log 2>&1
# 17 * * * * root /opt/paylist-prod/deny-refresh.sh /opt/paylist-prod/deny-refresh-warganet.env status-only >> /var/log/paylist-deny.log 2>&1
EOF
chmod 600 "$OPT_DIR/deny-refresh.cron.disabled"
chown root:root "$OPT_DIR/deny-refresh.cron.disabled"
if [ -e /etc/cron.d/paylist-deny-refresh ]; then
  log "PERINGATAN: /etc/cron.d/paylist-deny-refresh sudah ada di laptopgrt; tidak diubah skrip ini, periksa manual sebelum jendela."
fi

# --- Verifikasi -------------------------------------------------------------
GRANTS="$(admin_mysql -e "SHOW GRANTS FOR '$MIGRATOR_USER'@'$MIGRATOR_HOST';")"
log "SHOW GRANTS migrator:"
printf '%s\n' "$GRANTS" | sed 's/^/  /'
# Persis dua baris: USAGE + grant fase DDL satu DB. Baris/privilege lain
# (ALL, SUPER, GRANT OPTION, DB lain) = STOP.
GRANT_LINES="$(printf '%s\n' "$GRANTS" | grep -c .)"
[ "$GRANT_LINES" = "2" ] || die "grant migrator $GRANT_LINES baris != 2; ada grant ekstra, STOP periksa manual"
printf '%s\n' "$GRANTS" | grep -q "GRANT USAGE ON \*\.\* TO" || die "baris USAGE tidak ditemukan"
printf '%s\n' "$GRANTS" | grep -q "GRANT SELECT, INSERT, CREATE, ALTER, TRIGGER, CREATE TEMPORARY TABLES ON \`$DB_NAME\`\.\* TO" \
  || die "grant fase DDL tidak persis template audit72, STOP"

migrator_mysql() { mysql --defaults-extra-file="$CNF_FILE" -N -B "$@"; }
WHO="$(migrator_mysql -e "SELECT CURRENT_USER(), DATABASE();")"
log "Login migrator OK: $WHO"
SMOKE_TABLES="$(migrator_mysql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME';")"
LOG918="$(migrator_mysql -e "SELECT COUNT(*) FROM paylist_log WHERE id IN (918,919,920) AND match_status='logged' AND applied_at IS NULL;")"
log "Smoke read-only: tabel=$SMOKE_TABLES log918/919/920_logged=$LOG918"
[ "$LOG918" = "3" ] || die "log 918/919/920 tidak utuh logged (dapat $LOG918), STOP"
if migrator_mysql -e "DROP TABLE \`$DB_NAME\`.\`__paylist_negatif_tidak_ada__\`;" >/dev/null 2>&1; then
  die "negatif FAIL: migrator bisa DROP, grant terlalu luas"
fi
log "Negatif DROP ditolak server: OK"

for p in "$OPT_DIR" "$BACKUP_DIR"; do
  stat -c '%a %U:%G %n' "$p"
done
stat -c '%a %U:%G %n' "$CNF_FILE" "$DENY_LOG" "$OPT_DIR/deny-refresh.cron.disabled"

log "SELESAI: persiapan migrator PASS. DDL migrasi BELUM dijalankan."
log "Langkah berikut: laporkan output ini ke Muse; reschedule jendela"
log "sesudah re-audit Audit76. Grant runtime + cron deny aktif hanya"
log "di dalam jendela sesudah DDL/verify PASS."
