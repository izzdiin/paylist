#!/usr/bin/env python3
"""Runner Audit51: migrasi+validasi skema SEBELUM deploy, lalu fase harness
staging warganet. Pepper/rahasia stub dibuat per run, tidak dicetak, hanya
hidup di .htaccess + berkas 600 container selama run lalu dipulihkan."""
import secrets, subprocess, sys, os

BASE = ["-o", "UserKnownHostsFile=/home/hatch/.ssh/known_hosts", "-i",
        "/home/hatch/.ssh/muse_bridge", "-o",
        "ProxyCommand=/home/hatch/workspace/bin/cloudflared access ssh --hostname laptopgrt2.netter.my.id",
        "-o", "ConnectTimeout=25"]
HOST = "root@laptopgrt2.netter.my.id"
SRC = "/home/hatch/workspace/pl28d-work/mvp-p1/a51"
pepper = secrets.token_hex(32)
pepper2 = secrets.token_hex(32)
stub_secret = secrets.token_hex(32)
stub_secret2 = secrets.token_hex(32)
sessdir = "/tmp/a51-sess-" + secrets.token_hex(8)
metric = "/tmp/a51-metrics-" + secrets.token_hex(8) + ".log"

def run(cmd, timeout=300):
    r = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout)
    sys.stdout.write(r.stdout); sys.stderr.write(r.stderr)
    return r

files = [f"{SRC}/login_otp.php", f"{SRC}/migration.sql", f"{SRC}/rollback.sql",
         f"{SRC}/scripts/a51-stub.php", f"{SRC}/scripts/a51-proxy.php",
         f"{SRC}/scripts/a51-harness.php"]
for f in files:
    r = run(["scp"] + BASE + [f, f"{HOST}:/tmp/a51-{os.path.basename(f)}"])
    if r.returncode:
        sys.exit(r.returncode)

script = r'''
set -u
HTML=/usr/local/app/app-warganet-staging/html
BK=/usr/local/app/app-warganet-staging/backup-audit51-20261213
PEPPER='__PEPPER__'
PEPPER2='__PEPPER2__'
SECRET='__SECRET__'
SECRET2='__SECRET2__'
SESSDIR='__SESSDIR__'
METRIC='__METRIC__'
ALLOW='6289900000511,6289900000512'
cleanup() {
  cp -a "$BK/htaccess.bak" "$HTML/.htaccess" 2>/dev/null; chmod 644 "$HTML/.htaccess" 2>/dev/null
  docker exec warganet-staging php /tmp/a51-harness.php schema-restore 2>/dev/null
  docker exec warganet-staging php /tmp/a51-harness.php cleanup 2>/dev/null
  docker exec warganet-staging sh -c 'kill $(ps aux | grep "[a]51-stub" | awk "{print \$2}") 2>/dev/null; kill $(ps aux | grep "[a]51-proxy" | awk "{print \$2}") 2>/dev/null' 2>/dev/null
  docker exec warganet-staging rm -rf "$SESSDIR" "$METRIC" /tmp/a51-stub.php /tmp/a51-proxy.php /tmp/a51-harness.php /tmp/a51-stub-hits.log /tmp/a51-proxy-hits.log /tmp/a51-stub-mode /tmp/a51-stub-secret /tmp/a51-baseline.json /tmp/a51-state.json /tmp/a51-migration.sql /tmp/a51-rollback.sql 2>/dev/null
  rm -f /tmp/a51-login_otp.php /tmp/a51-migration.sql /tmp/a51-rollback.sql /tmp/a51-a51-stub.php /tmp/a51-a51-proxy.php /tmp/a51-a51-harness.php /tmp/a51-run.sh
}
trap cleanup EXIT
echo "sha sebelum: $(sha256sum "$HTML/member/login_otp.php" | cut -d' ' -f1)"
CUR=$(sha256sum "$HTML/member/login_otp.php" | cut -d' ' -f1)
NEW=$(sha256sum /tmp/a51-login_otp.php | cut -d' ' -f1)
if [ "$CUR" != "d474cfde2b0a9c2a771563014a30dfaa19349ec2ea1451c81e5a72612d97b91f" ] && [ "$CUR" != "$NEW" ]; then
  echo "ABORT: login_otp.php staging bukan berkas audit50 maupun audit51, tidak ditimpa"; exit 3
fi
mkdir -p "$BK"; chmod 700 "$BK"
[ -f "$BK/member__login_otp.php.pre-audit51.bak" ] || cp -a "$HTML/member/login_otp.php" "$BK/member__login_otp.php.pre-audit51.bak"
chmod 600 "$BK/member__login_otp.php.pre-audit51.bak"
[ -f "$BK/htaccess.bak" ] || cp -a "$HTML/.htaccess" "$BK/htaccess.bak"
chmod 600 "$BK/htaccess.bak"
echo "backup di luar webroot: $BK (700), berkas 600"
echo "backup login_otp sha: $(sha256sum "$BK/member__login_otp.php.pre-audit51.bak" | cut -d' ' -f1)"
stat -c 'mode %a %U:%G %n' "$BK" "$BK/member__login_otp.php.pre-audit51.bak" "$BK/htaccess.bak"
# --- migrasi + validasi skema SEBELUM deploy berkas (audit51 gate)
docker cp /tmp/a51-migration.sql warganet-staging:/tmp/a51-migration.sql
docker cp /tmp/a51-rollback.sql warganet-staging:/tmp/a51-rollback.sql
docker cp /tmp/a51-a51-stub.php warganet-staging:/tmp/a51-stub.php
docker cp /tmp/a51-a51-proxy.php warganet-staging:/tmp/a51-proxy.php
docker cp /tmp/a51-a51-harness.php warganet-staging:/tmp/a51-harness.php
docker exec warganet-staging php -r '
require "/var/www/html/db_config.php";
$sql = file_get_contents("/tmp/a51-migration.sql");
$sql = preg_replace("/^--.*$/m", "", $sql);
foreach (array_filter(array_map("trim", explode(";", $sql))) as $q) {
    if ($q === "") continue;
    if (!$conn->query($q)) { fwrite(STDERR, "migrasi gagal: " . $conn->error . "\n"); exit(1); }
}
echo "migrasi audit51 jalan (1)\n";' || { echo "ABORT migrasi gagal, berkas TIDAK di-deploy"; exit 4; }
docker exec warganet-staging php -r '
require "/var/www/html/db_config.php";
$sql = preg_replace("/^--.*$/m", "", file_get_contents("/tmp/a51-migration.sql"));
foreach (array_filter(array_map("trim", explode(";", $sql))) as $q) {
    if ($q === "") continue;
    if (!$conn->query($q)) { fwrite(STDERR, "migrasi idempoten gagal\n"); exit(1); }
}
echo "migrasi audit51 idempoten (2)\n";' || { echo "ABORT migrasi idempoten gagal, berkas TIDAK di-deploy"; exit 4; }
docker exec warganet-staging php -r '
require "/var/www/html/db_config.php";
$harap = ["nomor"=>"varchar","otp_hash"=>"char","status"=>"varchar",
 "created_at"=>"int","expires_at"=>"int","attempts"=>"int",
 "last_sent_at"=>"int","send_window_start"=>"int","send_count"=>"int",
 "generation"=>"bigint","config_epoch"=>"char","reserved_at"=>"int",
 "finalized_at"=>"int"];
$r = $conn->query("SELECT ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='\''member_otp_challenge'\''");
$row = $r ? $r->fetch_assoc() : null;
if (!$row || strcasecmp($row["ENGINE"], "InnoDB") !== 0) { fwrite(STDERR, "engine bukan InnoDB\n"); exit(1); }
$ada = [];
$r = $conn->query("SELECT COLUMN_NAME, DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='\''member_otp_challenge'\''");
while ($x = $r->fetch_assoc()) $ada[$x["COLUMN_NAME"]] = strtolower($x["DATA_TYPE"]);
foreach ($harap as $k => $t) {
    if (($ada[$k] ?? "") !== $t) { fwrite(STDERR, "skema tidak cocok kolom $k\n"); exit(1); }
}
echo "validasi skema sebelum deploy: PASS (InnoDB, 13 kolom tipe cocok)\n";' || { echo "ABORT validasi skema gagal, berkas TIDAK di-deploy"; exit 5; }
# --- deploy sesudah skema terbukti
install -o warganet -g www-data -m 644 /tmp/a51-login_otp.php "$HTML/member/login_otp.php"
echo "sha sesudah: $(sha256sum "$HTML/member/login_otp.php" | cut -d' ' -f1)"
stat -c 'mode %a %U:%G %n' "$HTML/member/login_otp.php"
echo "grep gateway live di berkas ter-deploy: $(grep -c wawarga "$HTML/member/login_otp.php" || true)"
docker exec warganet-staging sh -c 'chmod 644 /tmp/a51-stub.php /tmp/a51-proxy.php /tmp/a51-harness.php; php -l /var/www/html/member/login_otp.php; php -l /tmp/a51-stub.php; php -l /tmp/a51-proxy.php; php -l /tmp/a51-harness.php; rm -f /tmp/a51-stub-hits.log /tmp/a51-proxy-hits.log; echo success > /tmp/a51-stub-mode; mkdir -p '"$SESSDIR"'; chown www-data:www-data '"$SESSDIR"'; chmod 700 '"$SESSDIR"'; touch '"$METRIC"'; chown www-data:www-data '"$METRIC"'; chmod 600 '"$METRIC"
printf '%s' "$SECRET" > /tmp/a51-secret-host; chmod 600 /tmp/a51-secret-host
docker cp /tmp/a51-secret-host warganet-staging:/tmp/a51-stub-secret
rm -f /tmp/a51-secret-host
docker exec warganet-staging chmod 600 /tmp/a51-stub-secret
start_stub() {
  docker exec warganet-staging sh -c 'kill $(ps aux | grep "[a]51-stub" | awk "{print \$2}") 2>/dev/null' 2>/dev/null
  sleep 1
  docker exec -d -e PHP_CLI_SERVER_WORKERS=4 warganet-staging php -S 127.0.0.1:18097 /tmp/a51-stub.php
  sleep 2
}
start_stub
docker exec -d warganet-staging php -S 127.0.0.1:18098 /tmp/a51-proxy.php
sleep 1
echo "stub terpaku 18097 + proxy sintetis 18098 jalan di container"
set_env() {
  cp -a "$BK/htaccess.bak" "$HTML/.htaccess"
  {
    case "$1" in
      full|proxy) printf 'SetEnv A50_WA_GATEWAY_URL http://127.0.0.1:18097/send/message\n';;
      stub-removed) ;;
      pin-wrongport) printf 'SetEnv A50_WA_GATEWAY_URL http://127.0.0.1:18098/send/message\n';;
      pin-live) printf 'SetEnv A50_WA_GATEWAY_URL https://wawarga.netter.my.id/send/message\n';;
      *) printf 'SetEnv A50_WA_GATEWAY_URL http://127.0.0.1:18097/send/message\n';;
    esac
    case "$1" in
      pepper-absent) ;;
      pepper-rotated) printf 'SetEnv A50_OTP_PEPPER %s\n' "$PEPPER2";;
      *) printf 'SetEnv A50_OTP_PEPPER %s\n' "$PEPPER";;
    esac
    case "$1" in
      allow-revoked) printf 'SetEnv A50_OTP_ALLOWED_NUMBERS 6289900000512\n';;
      allow-expanded) printf 'SetEnv A50_OTP_ALLOWED_NUMBERS %s,6289900000513\n' "$ALLOW";;
      *) printf 'SetEnv A50_OTP_ALLOWED_NUMBERS %s\n' "$ALLOW";;
    esac
    case "$1" in
      secret-rotated) printf 'SetEnv A51_STUB_SECRET %s\n' "$SECRET2";;
      *) printf 'SetEnv A51_STUB_SECRET %s\n' "$SECRET";;
    esac
    printf 'SetEnv A51_METRIC_LOG %s\n' "$METRIC"
    if [ "$1" != "full-defaultsess" ]; then
      printf 'SetEnv A50_SESSION_SAVE_PATH %s\n' "$SESSDIR"
    fi
    if [ "$1" = "proxy" ]; then
      printf 'SetEnv http_proxy http://127.0.0.1:18098\nSetEnv https_proxy http://127.0.0.1:18098\nSetEnv all_proxy http://127.0.0.1:18098\nSetEnv HTTP_PROXY http://127.0.0.1:18098\nSetEnv HTTPS_PROXY http://127.0.0.1:18098\n'
    fi
  } >> "$HTML/.htaccess"
  chmod 644 "$HTML/.htaccess"
}
RC=0
fase() { echo "=== fase $* ==="; docker exec warganet-staging php /tmp/a51-harness.php "$@"; r=$?; echo "fase $1 rc=$r"; [ $r -ne 0 ] && RC=1; }
set_env full;           fase setup
set_env full;           fase main "$SESSDIR" "$METRIC"
set_env full-defaultsess; fase index-auth
set_env full;           fase prepare cabut-allowlist
set_env allow-revoked;  fase verify-revoked cabut-allowlist "$METRIC"
set_env full;           fase prepare cabut-stub
set_env stub-removed;   fase verify-revoked cabut-stub "$METRIC"
set_env full;           fase prepare epoch-allowlist
set_env allow-expanded; fase verify-epoch epoch-allowlist-berubah "$METRIC"
set_env full;           fase prepare epoch-secret
set_env secret-rotated; fase verify-epoch epoch-rahasia-stub-berubah "$METRIC"
set_env full;           fase prepare epoch-pepper
set_env pepper-rotated; fase verify-epoch epoch-pepper-berubah "$METRIC"
set_env full;           fase prepare cabut-pepper
set_env pepper-absent;  fase verify-revoked cabut-pepper "$METRIC"
set_env full;           fase schema-invalid
set_env proxy;          fase proxy-send
set_env pin-wrongport;  fase pin-deny port-salah-18098
set_env pin-live;       fase pin-deny url-live
# penggantian listener: restart proses stub di port terpaku yang sama
# dengan rahasia berbeda (bukti HMAC identitas salah), lalu pulihkan.
printf '%s' "$SECRET2" > /tmp/a51-secret-host; chmod 600 /tmp/a51-secret-host
docker cp /tmp/a51-secret-host warganet-staging:/tmp/a51-stub-secret; rm -f /tmp/a51-secret-host
docker exec warganet-staging chmod 600 /tmp/a51-stub-secret
start_stub
echo "stub di-restart di 18097 dengan rahasia berbeda (simulasi listener terganti)"
set_env full;           fase identity-replaced "$METRIC"
printf '%s' "$SECRET" > /tmp/a51-secret-host; chmod 600 /tmp/a51-secret-host
docker cp /tmp/a51-secret-host warganet-staging:/tmp/a51-stub-secret; rm -f /tmp/a51-secret-host
docker exec warganet-staging chmod 600 /tmp/a51-stub-secret
start_stub
echo "stub dipulihkan di 18097 dengan rahasia benar"
set_env full;           fase rollback-copy
set_env full;           fase final "$METRIC"
# metrik teredaksi: pepper/rahasia/nomor utuh tidak boleh ada (tanpa mencetak nilai)
for v in "$PEPPER" "$PEPPER2" "$SECRET" "$SECRET2" 6289900000511 6289900000512; do
  if docker exec warganet-staging grep -q "$v" "$METRIC"; then
    echo "FAIL metrik memuat nilai rahasia/nomor utuh"; RC=1
  fi
done
echo "cek metrik tanpa pepper/rahasia stub/nomor utuh selesai (FAIL di atas bila bocor)"
docker exec warganet-staging stat -c 'mode %a %U:%G %n' "$METRIC" "$SESSDIR"
# pemulihan + verifikasi akhir (trap juga menjalankan cleanup)
cp -a "$BK/htaccess.bak" "$HTML/.htaccess"; chmod 644 "$HTML/.htaccess"
echo "htaccess pulih sha cocok backup: $([ "$(sha256sum "$HTML/.htaccess" | cut -d' ' -f1)" = "$(sha256sum "$BK/htaccess.bak" | cut -d' ' -f1)" ] && echo ya || echo TIDAK)"
echo "baris A5x_ di htaccess pulih: $(grep -c 'A5[01]_' "$HTML/.htaccess" || true)"
docker exec warganet-staging curl -s -o /dev/null -w 'GET login_otp sesudah pulih: %{http_code}\n' http://127.0.0.1/member/login_otp.php
echo "RUNNER RC=$RC"
exit $RC
'''.replace("__PEPPER2__", pepper2).replace("__PEPPER__", pepper) \
   .replace("__SECRET2__", stub_secret2).replace("__SECRET__", stub_secret) \
   .replace("__SESSDIR__", sessdir).replace("__METRIC__", metric)

path = "/tmp/a51-run.sh"
with open(path, "w") as fh:
    fh.write(script)
os.chmod(path, 0o600)
r = run(["scp"] + BASE + [path, f"{HOST}:/tmp/a51-run.sh"])
if r.returncode:
    sys.exit(r.returncode)
os.unlink(path)
r = run(["ssh"] + BASE + [HOST, "chmod 600 /tmp/a51-run.sh && bash /tmp/a51-run.sh"],
        timeout=900)
sys.exit(r.returncode)
