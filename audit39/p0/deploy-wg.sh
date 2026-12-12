#!/bin/bash
set -u
cd /root/a39-deploy
LOCK=/var/lock/paylist-staging-singlewriter.lock
BK=/usr/local/app/app-warganet-staging/backup-audit39-20261212
mkdir -p "$BK"
bash audit35-singlewriter.sh --lock "$LOCK" --mode deploy --wait 120 --container warganet-staging --backup-dir "$BK" --bak-tag audit39 --spec "$PWD/spec-wg.txt" --smoke-url http://127.0.0.1:3110/:200 --auth-probe http://127.0.0.1:3110/paylist/notify.php:401
rc=$?; echo "singlewriter rc=$rc"
docker exec warganet-staging sha256sum /var/www/html/finance/in.php /var/www/html/cust/in.php /var/www/html/finance/history_proforma.php /var/www/html/paylist/paylist_match.php /var/www/html/paylist/paylist_apply.php /var/www/html/payment/index.php
ls -l "$BK"
exit $rc
