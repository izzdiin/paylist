#!/bin/bash
set -u
cd "$(dirname "$0")"
bash ./audit35-singlewriter.sh --lock /var/lock/paylist-staging-singlewriter.lock --mode install-new --wait 120 \
  --container warganet-staging \
  --backup-dir /usr/local/app/app-warganet-staging/backup-audit37-20261212 \
  --bak-tag audit37 --spec "$PWD/spec-a37-supervisor.txt" \
  --smoke-url http://127.0.0.1:3110/:200 \
  --auth-probe http://127.0.0.1:3110/paylist/notify.php:401
