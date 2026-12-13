#!/usr/bin/env python3
"""Runner Audit50: deploy staging + fase harness. Pepper dibuat per run,
tidak dicetak, hanya hidup di .htaccess selama run lalu dipulihkan."""
import secrets, subprocess, sys, os

BASE = ["-o", "UserKnownHostsFile=/home/hatch/.ssh/known_hosts", "-i",
        "/home/hatch/.ssh/muse_bridge", "-o",
        "ProxyCommand=/home/hatch/workspace/bin/cloudflared access ssh --hostname laptopgrt2.netter.my.id",
        "-o", "ConnectTimeout=25"]
HOST = "root@laptopgrt2.netter.my.id"
SRC = "/home/hatch/workspace/pl28d-work/mvp-p1/a50"
pepper = secrets.token_hex(32)
sessdir = "/tmp/a50-sess-" + secrets.token_hex(8)

def run(cmd, timeout=300):
    r = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout)
    sys.stdout.write(r.stdout); sys.stderr.write(r.stderr)
    return r

files = [f"{SRC}/login_otp.php", f"{SRC}/migration.sql",
         f"{SRC}/scripts/a50-stub.php", f"{SRC}/scripts/a50-harness.php"]
for f in files:
    r = run(["scp"] + BASE + [f, f"{HOST}:/tmp/a50-{os.path.basename(f)}"])
    if r.returncode:
        sys.exit(r.returncode)

script = r'''
set -u
HTML=/usr/local/app/app-warganet-staging/html
BK=/usr/local/app/app-warganet-staging/backup-audit50-20261213
PEPPER='__PEPPER__'
SESSDIR='__SESSDIR__'
ALLOW='6289900000501,6289900000502'
mkdir -p "$BK"; chmod 700 "$BK"
cleanup() {
  cp -a "$BK/htaccess.bak" "$HTML/.htaccess" 2>/dev/null; chmod 644 "$HTML/.htaccess" 2>/dev/null
  docker exec warganet-staging sh -c 'kill $(ps aux | grep "[a]50-stub" | awk "{print \$2}") 2>/dev/null' 2>/dev/null
  docker exec warganet-staging rm -rf "$SESSDIR" /tmp/a50-stub.php /tmp/a50-harness.php /tmp/a50-stub-hits.log /tmp/a50-stub-mode /tmp/a50-baseline.json /tmp/a50-migration.sql 2>/dev/null
  rm -f /tmp/a50-login_otp.php /tmp/a50-migration.sql /tmp/a50-a50-stub.php /tmp/a50-a50-harness.php /tmp/a50-run.sh
}
trap cleanup EXIT
echo "sha sebelum: $(sha256sum "$HTML/member/login_otp.php" | cut -d' ' -f1)"
CUR=$(sha256sum "$HTML/member/login_otp.php" | cut -d' ' -f1)
NEW=$(sha256sum /tmp/a50-login_otp.php | cut -d' ' -f1)
if [ "$CUR" != "ed4107331b4f231b3dc6f61907ce4a322d4e10b41305d3e45c2a3943ddcbbfe0" ] && [ "$CUR" != "$NEW" ]; then
  echo "ABORT: login_otp.php staging bukan snapshot audit49 maupun berkas audit50, tidak ditimpa"; exit 3
fi
[ -f "$BK/member__login_otp.php.pre-audit50.bak" ] || cp -a "$HTML/member/login_otp.php" "$BK/member__login_otp.php.pre-audit50.bak"
chmod 600 "$BK/member__login_otp.php.pre-audit50.bak"
[ -f "$BK/htaccess.bak" ] || cp -a "$HTML/.htaccess" "$BK/htaccess.bak"
chmod 600 "$BK/htaccess.bak"
echo "backup login_otp sha: $(sha256sum "$BK/member__login_otp.php.pre-audit50.bak" | cut -d' ' -f1)"
echo "backup: $BK (700) berkas 600"
# migrasi tabel challenge (idempoten)
docker cp /tmp/a50-migration.sql warganet-staging:/tmp/a50-migration.sql
docker exec warganet-staging php -r 'require "/var/www/html/db_config.php"; $sql=file_get_contents("/tmp/a50-migration.sql"); $sql=preg_replace("/^--.*$/m","",$sql); foreach(array_filter(array_map("trim",explode(";",$sql))) as $q){ if($q==="")continue; $conn->query($q); } echo "migrasi member_otp_challenge OK\n";' || { echo "ABORT migrasi gagal"; exit 4; }
# deploy berkas baru mode 644 owner sama seperti semula
install -o warganet -g www-data -m 644 /tmp/a50-login_otp.php "$HTML/member/login_otp.php"
echo "sha sesudah: $(sha256sum "$HTML/member/login_otp.php" | cut -d' ' -f1)"
stat -c 'mode %a %U:%G %n' "$HTML/member/login_otp.php"
docker cp /tmp/a50-a50-stub.php warganet-staging:/tmp/a50-stub.php
docker cp /tmp/a50-a50-harness.php warganet-staging:/tmp/a50-harness.php
docker exec warganet-staging sh -c 'chmod 644 /tmp/a50-stub.php /tmp/a50-harness.php; php -l /var/www/html/member/login_otp.php; php -l /tmp/a50-stub.php; php -l /tmp/a50-harness.php; rm -f /tmp/a50-stub-hits.log; echo success > /tmp/a50-stub-mode; mkdir -p '"$SESSDIR"'; chown www-data:www-data '"$SESSDIR"'; chmod 700 '"$SESSDIR"
docker exec -d warganet-staging php -S 127.0.0.1:18097 /tmp/a50-stub.php
sleep 2
docker exec warganet-staging curl -s http://127.0.0.1:18097/identity; echo " <- identitas stub"
set_env() {
  cp -a "$BK/htaccess.bak" "$HTML/.htaccess"
  case "$1" in
    stub) printf 'SetEnv A50_WA_GATEWAY_URL http://127.0.0.1:18097/send/message\nSetEnv A50_OTP_PEPPER %s\nSetEnv A50_OTP_ALLOWED_NUMBERS %s\n' "$PEPPER" "$ALLOW" >> "$HTML/.htaccess";;
    noenv) printf 'SetEnv A50_OTP_PEPPER %s\nSetEnv A50_OTP_ALLOWED_NUMBERS %s\n' "$PEPPER" "$ALLOW" >> "$HTML/.htaccess";;
    live) printf 'SetEnv A50_WA_GATEWAY_URL https://wawarga.netter.my.id/send/message\nSetEnv A50_OTP_PEPPER %s\nSetEnv A50_OTP_ALLOWED_NUMBERS %s\n' "$PEPPER" "$ALLOW" >> "$HTML/.htaccess";;
    isolated) printf 'SetEnv A50_WA_GATEWAY_URL http://127.0.0.1:18097/send/message\nSetEnv A50_OTP_PEPPER %s\nSetEnv A50_OTP_ALLOWED_NUMBERS %s\nSetEnv A50_SESSION_SAVE_PATH %s\n' "$PEPPER" "$ALLOW" "$SESSDIR" >> "$HTML/.htaccess";;
  esac
  chmod 644 "$HTML/.htaccess"
}
RC=0
fase() { echo "=== fase $* ==="; docker exec warganet-staging php /tmp/a50-harness.php "$@"; r=$?; echo "fase $1 rc=$r"; [ $r -ne 0 ] && RC=1; }
set_env stub;     fase setup
set_env noenv;    fase deny tanpa-env-gateway
set_env live;     fase deny env-url-live
set_env stub;     fase main
set_env isolated; fase isolated "$SESSDIR"
echo "=== fase cleanup-selftest (rc 1 diharapkan) ==="
OUT=$(docker exec warganet-staging php /tmp/a50-harness.php cleanup-selftest "$SESSDIR"); r=$?
echo "$OUT"; echo "cleanup-selftest rc=$r (diharapkan 1)"
SF=$(echo "$OUT" | sed -n 's/.*dibuat: \([^ ]*\).*/\1/p')
if [ $r -eq 1 ] && [ -n "$SF" ] && ! docker exec warganet-staging test -e "$SF"; then
  echo "PASS cleanup saat gagal: berkas sesi selftest terhapus shutdown"
else
  echo "FAIL cleanup saat gagal"; RC=1
fi
set_env stub;     fase final
# pemulihan + verifikasi akhir (trap juga menjalankan cleanup)
cp -a "$BK/htaccess.bak" "$HTML/.htaccess"; chmod 644 "$HTML/.htaccess"
echo "htaccess pulih sha cocok backup: $([ "$(sha256sum "$HTML/.htaccess" | cut -d' ' -f1)" = "$(sha256sum "$BK/htaccess.bak" | cut -d' ' -f1)" ] && echo ya || echo TIDAK)"
grep -c 'A50_' "$HTML/.htaccess" || echo "0 baris A50_ di htaccess pulih"
docker exec warganet-staging curl -s -o /dev/null -w 'GET login_otp sesudah pulih: %{http_code}\n' http://127.0.0.1/member/login_otp.php
echo "RUNNER RC=$RC"
exit $RC
'''.replace("__PEPPER__", pepper).replace("__SESSDIR__", sessdir)

path = "/tmp/a50-run.sh"
with open(path, "w") as fh:
    fh.write(script)
os.chmod(path, 0o600)
r = run(["scp"] + BASE + [path, f"{HOST}:/tmp/a50-run.sh"])
if r.returncode:
    sys.exit(r.returncode)
os.unlink(path)
r = run(["ssh"] + BASE + [HOST, "chmod 600 /tmp/a50-run.sh && bash /tmp/a50-run.sh"], timeout=600)
sys.exit(r.returncode)
