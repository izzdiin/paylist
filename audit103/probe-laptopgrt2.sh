#!/bin/bash
# Audit103 preflight READ-ONLY laptopgrt2 staging. No writes, no endpoint probe,
# no secret/customer rows. Grants sanitized via sed.
set -u
echo "host=$(hostname) date=$(date '+%F %T %Z')"
echo "== docker staging (name/status/ports) =="
docker ps --format '{{.Names}} {{.Status}} {{.Ports}}' 2>&1 | grep -iE 'staging|paylist|shnet|iqra|maria|mysql' || echo none-match
echo "== listen staging ports =="
ss -ltn 2>/dev/null | awk 'NR==1 || $4 ~ /:(3110|4211|4111|4701|3306)$/' || true
echo "== checkout flags staging containers (nonsecret keys only) =="
for c in warganet-staging paylist-staging shnet-staging; do
  echo "-- $c"
  docker inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$c" 2>/dev/null | grep -E '^PAYLIST_MIDTRANS_(ENV|CHECKOUT_ENABLED|LEGACY_CHECKOUT_ENABLED)=' || echo "no-such-flag-or-container"
done
echo "== cron.d names + staging/paylist refs =="
ls /etc/cron.d/ 2>/dev/null
grep -hE 'staging|paylist|qris|cronetter' /etc/cron.d/* 2>/dev/null | grep -vE 'token|password|secret' || echo no-cron-ref
echo "root-crontab-lines=$(crontab -l 2>/dev/null | grep -cvE '^\s*(#|$)')"
crontab -l 2>/dev/null | grep -E 'staging|paylist|qris|cronetter' | grep -vE 'token|password|secret' || echo no-root-crontab-ref
echo "== mariadb version/vars =="
mysql -u root -N -e "SELECT VERSION(); SHOW VARIABLES WHERE Variable_name IN ('log_bin','log_bin_trust_function_creators','binlog_format','sql_mode','character_set_server','collation_server','character_set_database','collation_database','require_secure_transport','have_ssl');" 2>&1
echo "== schemas charset/collation =="
mysql -u root -N -e "SELECT SCHEMA_NAME, DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN ('warganet','warganet_staging','deV2','v2') ORDER BY 1;" 2>&1
echo "== candidate tables existence =="
mysql -u root -N -e "SELECT TABLE_SCHEMA, TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA IN ('warganet_staging','warganet') AND TABLE_NAME IN ('paylist_log','paylist_evidence_watch','paylist_receipt_claims','paylist_manual_operations','paylist_evidence_bindings','paylist_manual_releases','paylist_notify_tuple_status','paylist_notify_watch_anchor','payment','pelanggan','mitra','pemasukan','pemasukan_hotspot','saldo_history','paylist_effect_outbox','paylist_alert_outbox') ORDER BY 1,2;" 2>&1
echo "== routines notify/definer =="
mysql -u root -N -e "SELECT ROUTINE_SCHEMA, ROUTINE_NAME, ROUTINE_TYPE, DEFINER, SQL_MODE, CHARACTER_SET_CLIENT, COLLATION_CONNECTION, DATABASE_COLLATION FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA IN ('warganet_staging','warganet') AND (ROUTINE_NAME LIKE '%notify%' OR ROUTINE_NAME LIKE '%tuple%' OR ROUTINE_NAME LIKE '%watch%') ORDER BY 1,2;" 2>&1
echo "== columns key charset/collation =="
mysql -u root -N -e "SELECT TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA IN ('warganet_staging','warganet') AND COLUMN_NAME IN ('result_json','operation_key_hash','receipt_ref','matched_id_pelanggan','digits','account','provider') ORDER BY 1,2,3;" 2>&1
echo "== principals candidate existence (user/host/ssl only) =="
mysql -u root -N -e "SELECT User, Host, ssl_type FROM mysql.user WHERE User LIKE '%paylist%' OR User LIKE '%qris%' OR User LIKE '%notify%' OR User LIKE '%writer%' OR User LIKE '%definer%' OR User LIKE '%staging%' OR User LIKE '%deny%' ORDER BY 1,2;" 2>&1
echo "== triggers staging =="
mysql -u root -N -e "SELECT TRIGGER_SCHEMA, TRIGGER_NAME, EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA IN ('warganet_staging','warganet') ORDER BY 1,2;" 2>&1
echo "probe1-done"
