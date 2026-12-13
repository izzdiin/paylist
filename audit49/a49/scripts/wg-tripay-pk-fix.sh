#!/bin/bash
set -eu
HTML=/usr/local/app/app-warganet-staging/html
BK=/usr/local/app/app-warganet-staging/backup-audit49-20261213
mkdir -p "$BK"; chmod 700 "$BK"
cp -a "$HTML/payment/Tripay.php" "$BK/payment__Tripay.php.pre-pk-fix.bak"
chmod 600 "$BK/payment__Tripay.php.pre-pk-fix.bak"
echo "backup: $BK/payment__Tripay.php.pre-pk-fix.bak mode $(stat -c %a "$BK/payment__Tripay.php.pre-pk-fix.bak")"
echo "sebelum: $(grep -c "SELECT id FROM pemasukan" "$HTML/payment/Tripay.php") kemunculan SELECT id FROM pemasukan"
python3 - <<'PY'
p = '/usr/local/app/app-warganet-staging/html/payment/Tripay.php'
s = open(p).read()
old = 'SELECT id FROM pemasukan WHERE idtrx = '
assert s.count(old) == 1, s.count(old)
s = s.replace(old, 'SELECT id_pembayaran FROM pemasukan WHERE idtrx = ')
open(p, 'w').write(s)
print('patched 1x')
PY
chmod 644 "$HTML/payment/Tripay.php"
docker exec warganet-staging php -l /var/www/html/payment/Tripay.php
stat -c 'mode %a %s %n' "$HTML/payment/Tripay.php"
grep -n "SELECT id_pembayaran FROM pemasukan" "$HTML/payment/Tripay.php" | cut -c1-160
sha256sum "$HTML/payment/Tripay.php" "$BK/payment__Tripay.php.pre-pk-fix.bak" | awk '{print $1, $2}'
