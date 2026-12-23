#!/bin/bash
# Audit112 preflight positif TLS exact-runtime di stbjkt (arm64).
# PHP: image persis container deV2 (html-iqra:latest, 8.4.27 arm64).
# DB: mariadb:11.4 (=11.4.14 arm64, versi persis deV2-db-iso) disposable.
# Isolasi: DB container --network none + alias lo 172.20.0.1/32 HANYA di
# netns disposable itu (cap NET_ADMIN container disposable); proxy python
# penghitung attempt + PHP berbagi netns yang sama. Pin kandidat
# 172.20.0.1:3307 terpenuhi di dalam netns; TIDAK ada rute ke staging
# html_default/deV2-db-iso/produksi. Semua sintetis, cleanup trap.
set -u
SRC="${1:?usage: remote_exact_tls.sh <dir candidate+harness>}"
WORK="$(mktemp -d /var/tmp/a112-iso.XXXXXX)"
PASS=0; FAIL=0; NOTRUN=0
PW_ROOT='A112RootSynth!1'; PW_LEGACY='A112LegacySynth!1'
PW_NOTIFY='A112NotifySynth!1'; PW_WORKER='A112WorkerSynth!1'
PW_CLI='A112CliSynth!1'; PW_WEB='A112WebSynth!1'
MARK='A112MarkerSecret9xQ7'
cleanup() {
  docker rm -f a112-db a112-proxy >/dev/null 2>&1
  rm -rf "$WORK"
}
trap cleanup EXIT
ok(){ PASS=$((PASS+1)); echo "PASS $1"; }
bad(){ FAIL=$((FAIL+1)); echo "FAIL $1"; }
notrun(){ NOTRUN=$((NOTRUN+1)); echo "NOT RUN $1"; }

echo "host=$(hostname) date=$(date -Is) arch=$(uname -m)"
PHPIMG=$(docker image inspect html-iqra:latest --format '{{.Id}}')
DEV2IMG=$(docker inspect deV2 --format '{{.Image}}')
echo "php-image=$PHPIMG"
echo "deV2-container-image=$DEV2IMG"
[ "$PHPIMG" = "$DEV2IMG" ] && ok "image PHP persis container deV2" || bad "image PHP beda dari deV2"
docker image inspect mariadb:11.4 --format 'mariadb-image={{.Id}} arch={{.Architecture}}'
for c in a112-db a112-proxy; do
  if docker inspect "$c" >/dev/null 2>&1; then echo "FAIL container $c sudah ada, abort"; exit 1; fi
done

mkdir -p "$WORK/html" "$WORK/fixtures" "$WORK/certs"
cp "$SRC/candidate/env_loader.php" "$SRC/candidate/db_config.php" "$WORK/html/"
cp "$SRC/harness/entry.php" "$WORK/html/"
chmod 755 "$WORK" "$WORK/html"; chmod 644 "$WORK/html/"*

PHPVER=$(docker run --rm --network none --memory 128m --entrypoint php html-iqra:latest -v 2>/dev/null | head -n 1)
echo "$PHPVER"
case "$PHPVER" in "PHP 8.4.27 "*) ok "PHP exact 8.4.27";; *) bad "PHP versi $PHPVER";; esac
for f in env_loader.php db_config.php; do
  if docker run --rm --network none --memory 128m -v "$WORK/html:/var/www/html:ro" \
       --entrypoint php html-iqra:latest -l "/var/www/html/$f" 2>&1 \
       | grep -q 'No syntax errors'; then ok "exact php -l $f"; else bad "exact php -l $f"; fi
done

# --- sertifikat sintetis CN+SAN IP:172.20.0.1 ---
cd "$WORK/certs"
openssl req -x509 -newkey rsa:2048 -keyout ca-key.pem -out ca.pem -days 2 -nodes -subj "/CN=A112 Test CA" >/dev/null 2>&1
openssl req -x509 -newkey rsa:2048 -keyout badca-key.pem -out bad-ca.pem -days 2 -nodes -subj "/CN=A112 Bad CA" >/dev/null 2>&1
openssl req -newkey rsa:2048 -keyout server-key.pem -out server.csr -nodes -subj "/CN=172.20.0.1" >/dev/null 2>&1
printf 'subjectAltName=IP:172.20.0.1\n' > san-good.cnf
printf 'subjectAltName=IP:172.20.0.99\n' > san-wrong.cnf
openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem -CAcreateserial -out server-good.pem -days 2 -extfile san-good.cnf >/dev/null 2>&1
openssl req -newkey rsa:2048 -keyout server-wrong-key.pem -out server-wrong.csr -nodes -subj "/CN=172.20.0.99" >/dev/null 2>&1
openssl x509 -req -in server-wrong.csr -CA ca.pem -CAkey ca-key.pem -CAcreateserial -out server-wrongsan.pem -days 2 -extfile san-wrong.cnf >/dev/null 2>&1
cp server-wrong-key.pem server-wrongsan-key.pem
EXPIRED_OK=0
if openssl x509 -req -in server.csr -CA ca.pem -CAkey ca-key.pem -CAcreateserial \
     -out server-expired.pem -not_before 20200101000000Z -not_after 20210101000000Z \
     -extfile san-good.cnf >/dev/null 2>&1; then EXPIRED_OK=1; fi
cp server-key.pem server-good-key.pem; cp server-key.pem server-expired-key.pem
chmod 644 *.pem; cd "$WORK"

cat > "$WORK/proxy.py" <<'PY'
import socket, threading, sys
count_path = sys.argv[1]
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
        up = socket.socket(); up.bind(("172.20.0.1", 0))
        up.settimeout(5); up.connect(("127.0.0.1", 3306))
    except OSError:
        c.close(); return
    threading.Thread(target=pump, args=(c, up), daemon=True).start()
    threading.Thread(target=pump, args=(up, c), daemon=True).start()
while True:
    c, _ = srv.accept()
    threading.Thread(target=handle, args=(c,), daemon=True).start()
PY
: > "$WORK/count.txt"; chmod 666 "$WORK/count.txt"

start_db() { # $1 good|wrongsan|expired
  docker rm -f a112-proxy a112-db >/dev/null 2>&1
  docker run -d --name a112-db --network none --cap-add NET_ADMIN \
    --memory 512m --tmpfs /var/lib/mysql:rw,size=256m \
    -e MARIADB_ROOT_PASSWORD="$PW_ROOT" \
    -v "$WORK/certs:/certs:ro" mariadb:11.4 \
    --ssl-ca=/certs/ca.pem --ssl-cert=/certs/server-$1.pem \
    --ssl-key=/certs/server-$1-key.pem --server-id=1 \
    --bind-address=0.0.0.0 >/dev/null || { echo "start_db: docker run db gagal"; return 1; }
  docker exec a112-db ip addr add 172.20.0.1/32 dev lo || { echo "start_db: ip addr add gagal"; docker logs --tail 5 a112-db; return 1; }
  docker run -d --name a112-proxy --network container:a112-db --memory 64m \
    -v "$WORK/proxy.py:/proxy.py:ro" -v "$WORK/count.txt:/count.txt" \
    python:3-alpine python3 /proxy.py /count.txt >/dev/null || { echo "start_db: docker run proxy gagal"; return 1; }
  sleep 1
  if [ "$(docker inspect a112-proxy --format '{{.State.Running}}')" != "true" ]; then
    echo "start_db: proxy tidak running"; docker logs --tail 5 a112-proxy; return 1
  fi
  for i in $(seq 1 60); do
    if docker exec -e MYSQL_PWD="$PW_ROOT" a112-db mariadb -uroot -N -e 'SELECT 1' >/dev/null 2>&1; then
      sleep 2
      docker exec -e MYSQL_PWD="$PW_ROOT" a112-db mariadb -uroot -N -e 'SELECT 1' >/dev/null 2>&1 && return 0
    fi
    sleep 2
  done
  echo "start_db: DB tidak siap dalam batas tunggu"
  docker ps -a --filter name=a112 --format '{{.Names}} {{.Status}}'
  docker logs --tail 10 a112-db; docker logs --tail 5 a112-proxy
  return 1
}
init_db() {
  docker exec -i -e MYSQL_PWD="$PW_ROOT" a112-db mariadb -uroot <<SQL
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
mk_env() { # nama phase role user password tls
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
  } > "$f"
  chmod 640 "$f"; echo "$f"
}
run_php() { # envfile|NONE cafile|NONE
  local envf="$1" caf="$2"
  local args=(run --rm --network container:a112-db --memory 128m
    -v "$WORK/html:/var/www/html:ro")
  [ "$envf" != "NONE" ] && args+=(-v "$envf:/var/www/.env:ro")
  [ "$caf" != "NONE" ] && args+=(-v "$caf:/var/www/tls/deV2-db-ca.pem:ro")
  local before; before=$(attempts)
  OUT=$(docker "${args[@]}" --entrypoint php html-iqra:latest \
        /var/www/html/entry.php 2>"$WORK/err.txt"); RC=$?
  ERR=$(cat "$WORK/err.txt"); sleep 0.3
  DELTA=$(( $(attempts) - before ))
}
expect_ok() { # name phase role
  if [ "$RC" -eq 0 ] && [ "$DELTA" -eq 1 ] \
     && printf '%s' "$OUT" | grep -q "ENTRY_OK=1 phase=$2 role=$3"; then
    ok "$1 (rc=0 attempts=1)"
  else bad "$1 (rc=$RC attempts=$DELTA out=[$OUT] err=[$ERR])"; fi
}
expect_fail() { # name attempts
  if [ "$RC" -ne 0 ] && [ "$DELTA" -eq "$2" ] \
     && printf '%s' "$OUT$ERR" | grep -q 'Service unavailable' \
     && ! printf '%s' "$OUT$ERR" | grep -q "$MARK" \
     && ! printf '%s' "$OUT$ERR" | grep -qi 'mysqli\|172\.20\|dev2_stg\|qris_notify'; then
    ok "$1 (rc=$RC attempts=$DELTA generic)"
  else bad "$1 (rc=$RC attempts=$DELTA out=[$OUT] err=[$ERR])"; fi
}

start_db good && init_db || { echo "FAIL start_db good"; echo "RESULT PASS=$PASS FAIL=$((FAIL+1)) NOTRUN=$NOTRUN"; exit 1; }
VER=$(docker exec -e MYSQL_PWD="$PW_ROOT" a112-db mariadb -uroot -N -e 'SELECT VERSION()')
echo "disposable-db version=$VER"
case "$VER" in 11.4.14-MariaDB*) ok "disposable DB versi persis 11.4.14";; *) bad "disposable DB versi $VER";; esac
# Bukti isolasi: netns disposable tidak punya rute keluar selain lo.
ROUTES=$(docker exec a112-db ip route)
echo "netns-routes: $ROUTES"
if printf '%s' "$ROUTES" | grep -q 'default'; then bad "netns punya default route"; else ok "netns tanpa default route (isolasi)"; fi

CA="$WORK/certs/ca.pem"; BADCA="$WORK/certs/bad-ca.pem"
F_P1_TLS=$(mk_env p1tls phase1-containment legacy-web dev2_stg "$PW_LEGACY" require-verify)
F_NOTIFY=$(mk_env notify phase2-final notify qris_notify_v2 "$PW_NOTIFY" require-verify)
F_WORKER=$(mk_env worker phase2-final worker a106_worker_v2 "$PW_WORKER" require-verify)
F_CLI=$(mk_env cli phase2-final cli a106_writer_v2 "$PW_CLI" require-verify)
F_WEB=$(mk_env web phase2-final web a106_web_v2 "$PW_WEB" require-verify)

# --- positif TLS exact-runtime (inti audit112) ---
run_php "$F_P1_TLS" "$CA"; expect_ok "exact phase1 require-verify connect" phase1-containment legacy-web
run_php "$F_NOTIFY" "$CA"; expect_ok "exact phase2 notify require-verify connect" phase2-final notify
run_php "$F_WORKER" "$CA"; expect_ok "exact phase2 worker require-verify connect" phase2-final worker
run_php "$F_CLI" "$CA";    expect_ok "exact phase2 cli require-verify connect" phase2-final cli
run_php "$F_WEB" "$CA";    expect_ok "exact phase2 web require-verify connect" phase2-final web

# --- negatif terarah ---
run_php NONE NONE; expect_fail "exact missing .env nol-connect" 0
F_FINAL_PLAIN=$(mk_env finalplain phase2-final notify qris_notify_v2 "$PW_NOTIFY" plaintext-staging-exception)
run_php "$F_FINAL_PLAIN" NONE; expect_fail "exact plaintext di phase2 nol-connect" 0
run_php "$F_NOTIFY" "$BADCA"; expect_fail "exact TLS bad CA denied 1 attempt" 1
F_WRONGPW=$(mk_env wrongpw phase2-final notify qris_notify_v2 "$MARK" require-verify)
run_php "$F_WRONGPW" "$CA"; expect_fail "exact wrong password generic 1 attempt" 1

start_db wrongsan && init_db
run_php "$F_NOTIFY" "$CA"; expect_fail "exact TLS wrong-SAN/CN cert denied 1 attempt" 1
if [ "$EXPIRED_OK" -eq 1 ]; then
  start_db expired && init_db
  run_php "$F_NOTIFY" "$CA"; expect_fail "exact TLS expired cert denied 1 attempt" 1
else
  notrun "exact TLS expired cert (openssl tidak bisa buat cert kedaluwarsa)"
fi

echo "RESULT PASS=$PASS FAIL=$FAIL NOTRUN=$NOTRUN"
[ "$FAIL" -eq 0 ]
