#!/bin/bash
set -u
echo "host=$(hostname) date=$(date '+%F %T %Z')"
echo "== SHOW GRANTS sanitized staging principals =="
for u in "'paylist_stg'@'172.17.0.%'" "'paylist_deny_ro'@'172.21.0.2'"; do
  echo "-- $u"
  mysql -u root -N -e "SHOW GRANTS FOR $u;" 2>&1 | sed -E "s/IDENTIFIED BY PASSWORD '[^']*'/IDENTIFIED BY PASSWORD '<redacted>'/g; s/IDENTIFIED BY '[^']*'/IDENTIFIED BY '<redacted>'/g"
done
echo "== table/column priv watch+receipt (all grantees) =="
mysql -u root -N -e "SELECT User,Host,Db,Table_name,Table_priv FROM mysql.tables_priv WHERE Db='warganet_staging' AND Table_name IN ('paylist_evidence_watch','paylist_receipt_claims','paylist_manual_operations') ORDER BY 1,4;" 2>&1
mysql -u root -N -e "SELECT User,Host,Db,Table_name,Column_name,Column_priv FROM mysql.columns_priv WHERE Db='warganet_staging' AND Table_name IN ('paylist_evidence_watch','paylist_receipt_claims') ORDER BY 1,4,5;" 2>&1
echo "== db-level priv staging schemas (user/host/db + priv flags summary) =="
mysql -u root -N -e "SELECT User,Host,Db,Select_priv,Insert_priv,Update_priv,Delete_priv,Create_priv,Drop_priv,Alter_priv,Trigger_priv,Execute_priv,Grant_priv FROM mysql.db WHERE Db IN ('warganet_staging','warganet') ORDER BY Db,User,Host;" 2>&1
echo "== watch account/provider aggregate =="
mysql -u root -N -e "SELECT account, provider, COUNT(*), SUM(target_id=0), SUM(target_id<>0) FROM warganet_staging.paylist_evidence_watch GROUP BY account,provider ORDER BY 1,2;" 2>&1
echo "== receipt claims account aggregate =="
mysql -u root -N -e "SELECT account, COUNT(*) FROM warganet_staging.paylist_receipt_claims GROUP BY account ORDER BY 1;" 2>&1
echo "== log aggregate staging =="
mysql -u root -N -e "SELECT match_status, COUNT(*), SUM(applied_at IS NOT NULL), SUM(receipt_ref IS NOT NULL) FROM warganet_staging.paylist_log GROUP BY match_status ORDER BY 1;" 2>&1
echo "== views staging notify =="
mysql -u root -N -e "SELECT TABLE_NAME, DEFINER, SECURITY_TYPE FROM information_schema.VIEWS WHERE TABLE_SCHEMA='warganet_staging' AND TABLE_NAME LIKE '%notify%' ORDER BY 1;" 2>&1
echo "== account_locked column exists? =="
mysql -u root -N -e "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='mysql' AND TABLE_NAME='user' AND COLUMN_NAME IN ('account_locked','password_expired','ssl_type','max_user_connections');" 2>&1
echo "== roles mapping count =="
mysql -u root -N -e "SELECT COUNT(*) FROM mysql.roles_mapping;" 2>&1
echo "probe2-done"
