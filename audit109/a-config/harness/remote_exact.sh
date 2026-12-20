#!/bin/bash
# Audit109-A cek runtime PERSIS deV2 di stbjkt: image html-iqra:latest
# (sha256:5670c236..., PHP 8.4.27 arm64, image container deV2 aktual).
# Hanya container disposable --rm --network none; nol koneksi DB,
# nol sentuhan staging/produksi. Valid-connect/TLS di remote_iso.sh
# (laptopgrt2, MariaDB 11.4.14 persis, PHP 8.4.28).
set -u
SRC="${1:?usage: remote_exact.sh <dir-berisi-candidate-dan-harness>}"
WORK="$(mktemp -d /var/tmp/a109-exact.XXXXXX)"
trap 'rm -rf "$WORK"' EXIT
PASS=0; FAIL=0
ok(){ PASS=$((PASS+1)); echo "PASS $1"; }
bad(){ FAIL=$((FAIL+1)); echo "FAIL $1"; }
echo "host=$(hostname) date=$(date -Is) arch=$(uname -m)"
docker image inspect html-iqra:latest --format 'php-image={{.Id}}'
docker inspect deV2 --format 'deV2-container-image={{.Image}}'
mkdir -p "$WORK/html"
cp "$SRC/candidate/env_loader.php" "$SRC/candidate/db_config.php" "$WORK/html/"
cp "$SRC/harness/entry.php" "$WORK/html/"
chmod 755 "$WORK" "$WORK/html"; chmod 644 "$WORK/html/"*
docker run --rm --network none --memory 256m --entrypoint php \
  html-iqra:latest -v 2>&1 | head -n 1
for f in env_loader.php db_config.php; do
  if docker run --rm --network none --memory 256m \
       -v "$WORK/html:/var/www/html:ro" --entrypoint php \
       html-iqra:latest -l "/var/www/html/$f" 2>&1 \
       | grep -q 'No syntax errors'; then ok "exact php -l $f"
  else bad "exact php -l $f"; fi
done
# missing .env: CLI exit nonzero generik, network none = nol connect
OUT=$(docker run --rm --network none --memory 256m \
  -v "$WORK/html:/var/www/html:ro" --entrypoint php \
  html-iqra:latest /var/www/html/entry.php 2>&1); RC=$?
if [ "$RC" -ne 0 ] && printf '%s' "$OUT" | grep -q 'Service unavailable'; then
  ok "exact missing .env CLI nonzero (rc=$RC)"
else bad "exact missing .env rc=$RC out=[$OUT]"; fi
# wrong-target: ditolak pre-connect, CLI nonzero
cat > "$WORK/wrong.env" <<'EOF'
DB_HOST=192.168.11.5:3306
DB_USERNAME=dev2_stg
DB_PASSWORD=A109MarkerSecret9xQ7
DB_NAME=v2
INVOICE_DB_HOST=192.168.11.5:3306
INVOICE_DB_NAME=v2
DB_TLS_MODE=require-verify
DB_TLS_CA=/var/www/tls/deV2-db-ca.pem
DB_CONFIG_PHASE=phase1-containment
DB_ROLE=legacy-web
EOF
chmod 640 "$WORK/wrong.env"
OUT=$(docker run --rm --network none --memory 256m \
  -v "$WORK/html:/var/www/html:ro" -v "$WORK/wrong.env:/var/www/.env:ro" \
  --entrypoint php html-iqra:latest /var/www/html/entry.php 2>&1); RC=$?
if [ "$RC" -ne 0 ] && printf '%s' "$OUT" | grep -q 'Service unavailable' \
   && ! printf '%s' "$OUT" | grep -q 'A109MarkerSecret9xQ7'; then
  ok "exact wrong-target CLI nonzero generic (rc=$RC)"
else bad "exact wrong-target rc=$RC out=[$OUT]"; fi
echo "RESULT PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
