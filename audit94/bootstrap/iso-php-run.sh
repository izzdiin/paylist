#!/bin/bash
# Audit94-B iso PHP di laptopgrt2 saja. Prasyarat berkas sudah
# di-scp ke /root/audit94-bootstrap-iso/. Cleanup selalu.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "GAGAL host bukan laptopgrt2"; exit 2; }
BASE=/root/audit94-bootstrap-iso
cleanup() { rm -rf "$BASE"; }
trap cleanup EXIT
mkdir -p "$BASE/html/paylist" "$BASE/keydir"
cp "$BASE/release_authority.php" "$BASE/html/paylist/release_authority.php"
printf '<?php // stub iso audit94-B\n' > "$BASE/html/paylist/cross_receipt_guard.php"
cp "$BASE/php-gate94.php" "$BASE/html/paylist/php-gate94.php"
printf '%s\n' "$(printf 'ab%.0s' $(seq 1 32))" > "$BASE/keydir/checkpoint.key"
chmod 0770 "$BASE/keydir"
chmod 0600 "$BASE/keydir/checkpoint.key"
# PHP hanya di image iso html-v2-php8 (host tanpa php):
# container sekali pakai --rm, mount direktori iso saja.
docker run --rm -v "$BASE:/iso" html-v2-php8 \
  php -l /iso/html/paylist/release_authority.php || exit 2
docker run --rm -v "$BASE:/iso" html-v2-php8 \
  php -l /iso/html/paylist/php-gate94.php || exit 2
docker run --rm -v "$BASE:/iso" html-v2-php8 \
  php /iso/html/paylist/php-gate94.php /iso/keydir/checkpoint.key
RC=$?
echo "php-gate rc=$RC"
exit $RC
