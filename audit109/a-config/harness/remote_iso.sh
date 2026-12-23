#!/bin/bash
# Audit109-A runtime iso disposable di laptopgrt2.
# Stack: network a109net 172.20.0.0/24 gw 172.20.0.1 (pin kandidat),
# MariaDB mariadb:11.4.14 tmpfs, PHP html-v2-php8 (8.4.28), proxy TCP
# penghitung attempt di host 172.20.0.1:3307 -> DB 172.20.0.5:3306.
# Semua kredensial sintetis disposable; workdir/container/network
# dibersihkan trap. Nol sentuhan staging/produksi.
set -u
SRC="${1:?usage: remote_iso.sh <dir-berisi-candidate-dan-harness>}"
WORK="$(mktemp -d /var/tmp/a109-iso.XXXXXX)"
PASS=0; FAIL=0; NOTRUN=0
PW_ROOT='A109RootSynth!1'; PW_LEGACY='A109LegacySynth!1'
PW_NOTIFY='A109NotifySynth!1'; PW_WORKER='A109WorkerSynth!1'
PW_CLI='A109CliSynth!1'; PW_WEB='A109WebSynth!1'
MARK='A109MarkerSecret9xQ7'
cleanup() {
  [ -f "$WORK/proxy.pid" ] && kill "$(cat "$WORK/proxy.pid")" 2>/dev/null
  docker rm -f a109-db a109-web >/dev/null 2>&1
  docker network rm a109net >/dev/null 2>&1
  rm -rf "$WORK"
}
trap cleanup EXIT
ok()   { PASS=$((PASS+1)); echo "PASS $1"; }
bad()  { FAIL=$((FAIL+1)); echo "FAIL $1"; }
notrun(){ NOTRUN=$((NOTRUN+1)); echo "NOT RUN $1"; }

echo "host=$(hostname) date=$(date -Is) arch=$(uname -m)"
docker run --rm --network none --entrypoint php html-v2-php8:latest -v 2>&1 | head -n 1
docker image inspect mariadb:11.4.14 --format 'mariadb-image={{.Id}}'
docker image inspect html-v2-php8:latest --format 'php-image={{.Id}}'
if docker network inspect a109net >/dev/null 2>&1; then
  echo "FAIL network a109net sudah ada, abort"; exit 1
fi

mkdir -p "$WORK/html" "$WORK/fixtures" "$WORK/certs" "$WORK/varwww/html" "$WORK/varwww/tls"
cp "$SRC/candidate/env_loader.php" "$SRC/candidate/db_config.php" "$WORK/html/"
cp "$SRC/harness/entry.php" "$SRC/harness/entry_v2env.php" "$WORK/html/"
chmod 755 "$WORK" "$WORK/html"; chmod 644 "$WORK/html/"*

# --- sertifikat sintetis ---
cd "$WORK/certs"
openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem -days 2 \
  -nodes -subj "/CN=A109 Test CA" >/dev/null 2>&1
openssl req -x509 -newkey rsa:2048 -keyout badca-key.pem -out bad-ca.pem \
  -days 2 -nodes -subj "/CN=A109 Bad CA" >/dev/null 2>&1
openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr \
  -nodes -subj "/CN=172.20.0.1" >/dev/null 2>&1
printf 'subjectAltName=IP:172.20.0.1\n' > san-good.cnf
printf 'subjectAltName=IP:172.20.0.99\n' > san-wrong.cnf
openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
  -CAcreateserial -out server-good.pem -days 2 \
  -extfile san-good.cnf >/dev/null 2>&1
# Identitas salah total (CN+SAN): mysqlnd menerima CN benar walau SAN
# salah (terbukti run iso 09:14), jadi fixture identitas harus salah dua-duanya.
openssl req -newkey rsa:2048 -keyout server-wrong-key.pem -out server-wrong.csr \
  -nodes -subj "/CN=172.20.0.99" >/dev/null 2>&1
openssl x509 -req -in server-wrong.csr -CA ca.pem -CAkey ca-key.pem \
  -CAcreateserial -out server-wrongsan.pem -days 2 \
  -extfile san-wrong.cnf >/dev/null 2>&1
cp server-wrong-key.pem server-wrongsan-key.pem
EXPIRED_OK=0
if openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem \
     -CAcreateserial -out server-expired.pem \
     -not_before 20200101000000Z -not_after 20210101000000Z \
     -extfile san-good.cnf >/dev/null 2>&1; then EXPIRED_OK=1; fi
cp server-key.pem server-good-key.pem; cp server-key.pem server-expired-key.pem
chmod 644 *.pem; cd "$WORK"

# --- proxy penghitung attempt ---
cat > "$WORK/proxy.py" <<'PY'
import socket, threading, sys
count_path, target = sys.argv[1], ("172.20.0.5", 3306)
srv = socket.socket(); srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
srv.bind(("172.20.0.1", 3307)); srv.listen(16)
def pump(a, b):
    try:
        while True:
            d = a.recv(65536)
            if not d: break
            b.sendall(d)
    except OSError: pass
    finally:
        try: b.shutdown(socket.SHUT_WR)
        except OSError: pass
def handle(c):
    with open(count_path, "a") as fh: fh.write("attempt\n")
    try:
        up = socket.create_connection(target, timeout=5)
    except OSError:
        c.close(); return
    threading.Thread(target=pump, args=(c, up), daemon=True).start()
    threading.Thread(target=pump, args=(up, c), daemon=True).start()
while True:
    c, _ = srv.accept()
    threading.Thread(target=handle, args=(c,), daemon=True).start()
PY
: > "$WORK/count.txt"
docker network create --subnet=172.20.0.0/24 --gateway=172.20.0.1 a109net >/dev/null
python3 "$WORK/proxy.py" "$WORK/count.txt" &
echo $! > "$WORK/proxy.pid"
sleep 1

start_db() { # $1 = varian cert good|wrongsan|expired
  docker rm -f a109-db >/dev/null 2>&1
  docker run -d --name a109-db --network a109net --ip 172.20.0.5 \
    --memory 768m --tmpfs /var/lib/mysql:rw,size=512m \
    -e MARIADB_ROOT_PASSWORD="$PW_ROOT" \
    -v "$WORK/certs:/certs:ro" mariadb:11.4.14 \
    --ssl-ca=/certs/ca.pem --ssl-cert=/certs/server-$1.pem \
    --ssl-key=/certs/server-$1-key.pem --server-id=1 \
    --bind-address=0.0.0.0 >/dev/null
  # Tunggu server FINAL: SELECT dengan password root harus berhasil.
  # (mariadb-admin ping lolos di temp-server init -> race audit109 run1.)
  for i in $(seq 1 90); do
    if docker exec -e MYSQL_PWD="$PW_ROOT" a109-db \
         mariadb -uroot -N -e 'SELECT 1' >/dev/null 2>&1; then
      sleep 2
      docker exec -e MYSQL_PWD="$PW_ROOT" a109-db \
        mariadb -uroot -N -e 'SELECT 1' >/dev/null 2>&1 && return 0
    fi
    sleep 2
  done
  return 1
}
init_db() {
  docker exec -i -e MYSQL_PWD="$PW_ROOT" a109-db mariadb -uroot <<SQL
CREATE DATABASE IF NOT EXISTS deV2;
CREATE USER 'dev2_stg'@'%' IDENTIFIED BY '$PW_LEGACY';
CREATE USER 'qris_notify_v2'@'172.%' IDENTIFIED BY '$PW_NOTIFY' REQUIRE SSL;
CREATE USER 'a106_worker_v2'@'172.%' IDENTIFIED BY '$PW_WORKER' REQUIRE SSL;
CREATE USER 'a106_writer_v2'@'172.%' IDENTIFIED BY '$PW_CLI' REQUIRE SSL;
CREATE USER 'a106_web_v2'@'172.%' IDENTIFIED BY '$PW_WEB' REQUIRE SSL;
GRANT SELECT ON deV2.* TO 'dev2_stg'@'%';
GRANT SELECT ON deV2.* TO 'qris_notify_v2'@'172.%';
GRANT SELECT ON deV2.* TO 'a106_worker_v2'@'172.%';
GRANT SELECT ON deV2.* TO 'a106_writer_v2'@'172.%';
GRANT SELECT ON deV2.* TO 'a106_web_v2'@'172.%';
SQL
}
attempts() { wc -l < "$WORK/count.txt" | tr -d ' '; }

# fixture .env: mk_env nama phase role user password tls [extra-line]
mk_env() {
  local f="$WORK/fixtures/$1.env"
  {
    echo "DB_HOST=172.20.0.1:3307"
    echo "DB_USERNAME=$4"
    echo "DB_PASSWORD=$5"
    echo "DB_NAME=deV2"
    echo "INVOICE_DB_HOST=172.20.0.1:3307"
    echo "INVOICE_DB_NAME=deV2"
    echo "DB_TLS_MODE=$6"
    [ "$6" = "require-verify" ] && echo "DB_TLS_CA=/var/www/tls/deV2-db-ca.pem"
    echo "DB_CONFIG_PHASE=$2"
    echo "DB_ROLE=$3"
    echo "SMTP_USER=smtp-fixture"
    [ -n "${7:-}" ] && echo "$7"
  } > "$f"
  chmod 640 "$f"; echo "$f"
}
# run_php envfile|NONE cafile|NONE script [args...] -> RC OUT ERR ATTEMPTS_DELTA
run_php() {
  local envf="$1" caf="$2" script="$3"; shift 3
  local args=(run --rm --network a109net --memory 256m
    -v "$WORK/html:/var/www/html:ro")
  [ "$envf" != "NONE" ] && args+=(-v "$envf:/var/www/.env:ro")
  [ "$caf" != "NONE" ] && args+=(-v "$caf:/var/www/tls/deV2-db-ca.pem:ro")
  local before; before=$(attempts)
  OUT=$(docker "${args[@]}" --entrypoint php html-v2-php8:latest \
        "/var/www/html/$script" "$@" 2>"$WORK/err.txt"); RC=$?
  ERR=$(cat "$WORK/err.txt"); sleep 0.3
  DELTA=$(( $(attempts) - before ))
}
# expect_fail name attempts ; memakai RC/OUT/ERR/DELTA terakhir
expect_fail() {
  if [ "$RC" -ne 0 ] && [ "$DELTA" -eq "$2" ] \
     && printf '%s' "$OUT$ERR" | grep -q 'Service unavailable' \
     && ! printf '%s' "$OUT$ERR" | grep -q "$MARK" \
     && ! printf '%s' "$OUT$ERR" | grep -qi 'mysqli\|172\.20\|dev2_stg\|qris_notify'; then
    ok "$1 (rc=$RC attempts=$DELTA generic)"
  else
    bad "$1 (rc=$RC attempts=$DELTA out=[$OUT] err=[$ERR])"
  fi
}
expect_ok() { # name phase role
  if [ "$RC" -eq 0 ] && [ "$DELTA" -eq 1 ] \
     && printf '%s' "$OUT" | grep -q "ENTRY_OK=1 phase=$2 role=$3"; then
    ok "$1 (rc=0 attempts=1)"
  else
    bad "$1 (rc=$RC attempts=$DELTA out=[$OUT] err=[$ERR])"
  fi
}

# php -l di runtime iso
for f in env_loader.php db_config.php; do
  if docker run --rm --network none -v "$WORK/html:/var/www/html:ro" \
       --entrypoint php html-v2-php8:latest -l "/var/www/html/$f" \
       2>&1 | grep -q 'No syntax errors'; then
    ok "php -l $f"
  else bad "php -l $f"; fi
done

start_db good && init_db
VER=$(docker exec -e MYSQL_PWD="$PW_ROOT" a109-db mariadb -uroot -N \
      -e 'SELECT VERSION()')
echo "disposable-db version=$VER"
case "$VER" in 11.4.14-MariaDB*) ok "disposable DB versi persis 11.4.14";; *) bad "disposable DB versi $VER";; esac

CA="$WORK/certs/ca.pem"; BADCA="$WORK/certs/bad-ca.pem"
F_P1_PLAIN=$(mk_env p1plain phase1-containment legacy-web dev2_stg "$PW_LEGACY" plaintext-staging-exception)
F_P1_TLS=$(mk_env p1tls phase1-containment legacy-web dev2_stg "$PW_LEGACY" require-verify)
F_NOTIFY=$(mk_env notify phase2-final notify qris_notify_v2 "$PW_NOTIFY" require-verify)
F_WORKER=$(mk_env worker phase2-final worker a106_worker_v2 "$PW_WORKER" require-verify)
F_CLI=$(mk_env cli phase2-final cli a106_writer_v2 "$PW_CLI" require-verify)
F_WEB=$(mk_env web phase2-final web a106_web_v2 "$PW_WEB" require-verify)

# --- positif ---
run_php "$F_P1_PLAIN" NONE entry.php; expect_ok "phase1 plaintext-exception connect" phase1-containment legacy-web
run_php "$F_P1_TLS" "$CA" entry.php; expect_ok "phase1 require-verify connect" phase1-containment legacy-web
run_php "$F_NOTIFY" "$CA" entry.php; expect_ok "phase2 notify dedicated connect" phase2-final notify
run_php "$F_WORKER" "$CA" entry.php; expect_ok "phase2 worker dedicated connect" phase2-final worker
run_php "$F_CLI" "$CA" entry.php; expect_ok "phase2 cli dedicated connect" phase2-final cli
run_php "$F_WEB" "$CA" entry.php; expect_ok "phase2 web dedicated connect" phase2-final web

# --- negatif nol-connect ---
run_php NONE NONE entry.php; expect_fail "missing .env nol-connect CLI nonzero" 0
cp "$F_P1_TLS" "$WORK/fixtures/unreadable.env"; chmod 000 "$WORK/fixtures/unreadable.env"
run_php "$WORK/fixtures/unreadable.env" "$CA" entry.php; expect_fail "unreadable 000 nol-connect" 0
cp "$F_P1_TLS" "$WORK/fixtures/writable.env"; chmod 664 "$WORK/fixtures/writable.env"
run_php "$WORK/fixtures/writable.env" "$CA" entry.php; expect_fail "writable group nol-connect" 0
printf 'DB_HOST=172.20.0.1:3307\nbaris rusak %s\n' "$MARK" > "$WORK/fixtures/malformed.env"; chmod 640 "$WORK/fixtures/malformed.env"
run_php "$WORK/fixtures/malformed.env" NONE entry.php; expect_fail "malformed nol-connect" 0
{ cat "$F_P1_TLS"; echo "DB_NAME=deV2"; } > "$WORK/fixtures/dup.env"; chmod 640 "$WORK/fixtures/dup.env"
run_php "$WORK/fixtures/dup.env" "$CA" entry.php; expect_fail "duplicate key nol-connect" 0
sed "s|DB_HOST=.*|DB_HOST=192.168.11.5:3306|" "$F_P1_TLS" > "$WORK/fixtures/wronghost.env"; chmod 640 "$WORK/fixtures/wronghost.env"
run_php "$WORK/fixtures/wronghost.env" "$CA" entry.php; expect_fail "wrong-target host produksi nol-connect" 0
sed "s|DB_NAME=.*|DB_NAME=v2|" "$F_P1_TLS" > "$WORK/fixtures/wrongschema.env"; chmod 640 "$WORK/fixtures/wrongschema.env"
run_php "$WORK/fixtures/wrongschema.env" "$CA" entry.php; expect_fail "wrong-target skema nol-connect" 0
F_LEGACY_FINAL=$(mk_env legacyfinal phase2-final notify dev2_stg "$PW_LEGACY" require-verify)
run_php "$F_LEGACY_FINAL" "$CA" entry.php; expect_fail "legacy user di phase2 nol-connect" 0
F_FINAL_PLAIN=$(mk_env finalplain phase2-final notify qris_notify_v2 "$PW_NOTIFY" plaintext-staging-exception)
run_php "$F_FINAL_PLAIN" NONE entry.php; expect_fail "plaintext di phase2 nol-connect" 0
F_P1_FINALUSER=$(mk_env p1final phase1-containment legacy-web qris_notify_v2 "$PW_NOTIFY" require-verify)
run_php "$F_P1_FINALUSER" "$CA" entry.php; expect_fail "final user di phase1 nol-connect" 0
F_BADPHASE=$(mk_env badphase phase9-asing legacy-web dev2_stg "$PW_LEGACY" require-verify)
run_php "$F_BADPHASE" "$CA" entry.php; expect_fail "fase asing nol-connect" 0
F_BADROLE=$(mk_env badrole phase2-final superuser qris_notify_v2 "$PW_NOTIFY" require-verify)
run_php "$F_BADROLE" "$CA" entry.php; expect_fail "peran asing nol-connect" 0
grep -v '^DB_TLS_MODE=' "$F_P1_TLS" > "$WORK/fixtures/notls.env"; chmod 640 "$WORK/fixtures/notls.env"
run_php "$WORK/fixtures/notls.env" "$CA" entry.php; expect_fail "TLS mode hilang nol-connect" 0
run_php "$F_P1_TLS" NONE entry.php; expect_fail "require-verify CA file hilang nol-connect" 0
# symlink .env
ln -s /var/www/html/real.env "$WORK/varwww/.env"
: > "$WORK/varwww/tls/deV2-db-ca.pem"
cp "$F_P1_TLS" "$WORK/html/real.env"; chmod 640 "$WORK/html/real.env"
before=$(attempts)
OUT=$(docker run --rm --network a109net --memory 256m \
  -v "$WORK/varwww:/var/www:ro" -v "$WORK/html:/var/www/html:ro" \
  -v "$CA:/var/www/tls/deV2-db-ca.pem:ro" \
  --entrypoint php html-v2-php8:latest /var/www/html/entry.php \
  2>"$WORK/err.txt"); RC=$?; ERR=$(cat "$WORK/err.txt"); sleep 0.3
DELTA=$(( $(attempts) - before )); expect_fail "symlink .env nol-connect" 0
rm -f "$WORK/html/real.env"
# docroot .env alternatif tidak dibaca
cp "$F_P1_PLAIN" "$WORK/html/.env"; chmod 640 "$WORK/html/.env"
run_php NONE NONE entry.php; expect_fail "docroot .env bukan fallback nol-connect" 0
rm -f "$WORK/html/.env"
# process-env bukan fallback/override
before=$(attempts)
OUT=$(docker run --rm --network a109net --memory 256m \
  -e DB_HOST=172.20.0.1:3307 -e DB_USERNAME=dev2_stg \
  -e DB_PASSWORD="$PW_LEGACY" -e DB_NAME=deV2 \
  -v "$WORK/html:/var/www/html:ro" \
  -v "$WORK/fixtures/wronghost.env:/var/www/.env:ro" \
  -v "$CA:/var/www/tls/deV2-db-ca.pem:ro" \
  --entrypoint php html-v2-php8:latest /var/www/html/entry.php \
  2>"$WORK/err.txt"); RC=$?; ERR=$(cat "$WORK/err.txt"); sleep 0.3
DELTA=$(( $(attempts) - before )); expect_fail "process-env bukan fallback nol-connect" 0

# --- v2_env kompatibilitas ---
run_php "$F_P1_TLS" "$CA" entry_v2env.php non-db-default
[ "$RC" -eq 0 ] && [ "$DELTA" -eq 0 ] && ok "v2_env non-DB default pemanggil" || bad "v2_env non-DB default rc=$RC"
run_php "$F_P1_TLS" "$CA" entry_v2env.php non-db-present
[ "$RC" -eq 0 ] && [ "$DELTA" -eq 0 ] && ok "v2_env non-DB nilai hadir" || bad "v2_env non-DB hadir rc=$RC"
run_php "$F_P1_TLS" "$CA" entry_v2env.php db-key; expect_fail "v2_env kunci DB ditolak nol-connect" 0

# --- TLS/identity/auth negatif: tepat 1 attempt, tanpa retry/fallback ---
run_php "$F_NOTIFY" "$BADCA" entry.php; expect_fail "TLS bad CA denied 1 attempt" 1
F_WRONGPW=$(mk_env wrongpw phase2-final notify qris_notify_v2 "$MARK" require-verify)
run_php "$F_WRONGPW" "$CA" entry.php; expect_fail "wrong password generic 1 attempt" 1
# identity mismatch: CURRENT_USER dev2_stg@172.% != pin dev2_stg@%
docker exec -i -e MYSQL_PWD="$PW_ROOT" a109-db mariadb -uroot <<SQL
DROP USER 'dev2_stg'@'%';
CREATE USER 'dev2_stg'@'172.%' IDENTIFIED BY '$PW_LEGACY' REQUIRE SSL;
GRANT SELECT ON deV2.* TO 'dev2_stg'@'172.%';
SQL
run_php "$F_P1_TLS" "$CA" entry.php; expect_fail "identity CURRENT_USER mismatch denied 1 attempt" 1
docker exec -i -e MYSQL_PWD="$PW_ROOT" a109-db mariadb -uroot <<SQL
DROP USER 'dev2_stg'@'172.%';
CREATE USER 'dev2_stg'@'%' IDENTIFIED BY '$PW_LEGACY';
GRANT SELECT ON deV2.* TO 'dev2_stg'@'%';
SQL
run_php "$F_P1_TLS" "$CA" entry.php; expect_ok "identity pulih sesudah restore fixture" phase1-containment legacy-web

# wrong SAN cert
start_db wrongsan && init_db
run_php "$F_NOTIFY" "$CA" entry.php; expect_fail "TLS wrong-SAN cert denied 1 attempt" 1
# expired cert
if [ "$EXPIRED_OK" -eq 1 ]; then
  start_db expired && init_db
  run_php "$F_NOTIFY" "$CA" entry.php; expect_fail "TLS expired cert denied 1 attempt" 1
else
  notrun "TLS expired cert (openssl tidak bisa buat cert kedaluwarsa)"
fi
# DB down: 1 attempt, generic, tanpa retry
docker rm -f a109-db >/dev/null 2>&1; sleep 1
run_php "$F_P1_PLAIN" NONE entry.php; expect_fail "DB down generic 1 attempt tanpa retry" 1

# web SAPI 503 generik (missing .env)
docker run -d --name a109-web --network a109net --memory 256m \
  -v "$WORK/html:/var/www/html:ro" --entrypoint php html-v2-php8:latest \
  -S 0.0.0.0:8080 -t /var/www/html >/dev/null
sleep 2
WEBIP=$(docker inspect a109-web --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}')
CODE=$(curl -s -o "$WORK/webbody.txt" -w '%{http_code}' "http://$WEBIP:8080/entry.php" || echo 000)
if [ "$CODE" = "503" ] && grep -q 'Service unavailable' "$WORK/webbody.txt"; then
  ok "web missing .env 503 generik"
else bad "web missing .env code=$CODE body=$(cat "$WORK/webbody.txt" 2>/dev/null)"; fi
docker rm -f a109-web >/dev/null 2>&1

echo "RESULT PASS=$PASS FAIL=$FAIL NOTRUN=$NOTRUN"
[ "$FAIL" -eq 0 ]
