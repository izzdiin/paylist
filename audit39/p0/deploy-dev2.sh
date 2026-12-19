#!/bin/bash
set -u
cd /tmp/a39-deploy
LOCK=/var/lock/paylist-staging-singlewriter.lock
BK=/usr/local/app/deV2/backup-audit39-20261212
mkdir -p "$BK"
bash audit35-singlewriter.sh --lock "$LOCK" --mode deploy --wait 120 --container deV2 --backup-dir "$BK" --bak-tag audit39 --spec spec-dev2.txt --smoke-url http://127.0.0.1:4600/bayar.php:200 --auth-probe http://127.0.0.1:4600/bayarQR/notify.php:401
rc=$?; echo "singlewriter rc=$rc"
docker exec deV2 sha256sum /var/www/html/finance/in.php /var/www/html/cust/in.php /var/www/html/finance/status.php /var/www/html/index.php /var/www/html/ajax/index2.php /var/www/html/finance/history_proforma.php
ls -l "$BK"
exit $rc
