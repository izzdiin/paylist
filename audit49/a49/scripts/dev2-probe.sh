#!/bin/bash
set -u
HTML=/usr/local/app/deV2/html
hostname; date '+%F %T %Z'
docker ps --format '{{.Names}} {{.Status}} {{.Ports}}' | grep -iE 'dev2|v2new|wa-' || true
for f in cust/in.php task/servicechange.php member/otp_auth.php member/login.php finance/in.php functions/kontak.php wa/wa_config.php .htaccess; do
  if [ -e "$HTML/$f" ]; then stat -c '%a %s %n' "$HTML/$f"; else echo "ABSENT $f"; fi
done
echo "-- grep nama berkas saja webroot deV2"
grep -rliE 'fonnte|tokenwa' "$HTML" 2>/dev/null | sed "s#$HTML/##" | sort > /tmp/a49-dev2-grep.txt
echo "jumlah=$(wc -l < /tmp/a49-dev2-grep.txt)"; cat /tmp/a49-dev2-grep.txt
echo "-- otp_auth struktur"
grep -nE 'function|WA_|getenv|stub|curl_|http|return|otp|session' "$HTML/member/otp_auth.php" | cut -c1-190 | head -50
echo "-- wa_config nama konstanta/fungsi saja"
grep -oE "(define\('[A-Z_]+'|function [a-zA-Z_]+)" "$HTML/wa/wa_config.php" 2>/dev/null | head -30
grep -rnE 'define\(.WA_BASE_URL|WA_BASE_URL.*=|function getWaHeaders|function kontak_wa' "$HTML/wa/wa_config.php" "$HTML/functions/kontak.php" "$HTML/db_config.php" 2>/dev/null | cut -c1-120
echo "-- kontak.php endpoint stub"
grep -nE 'function kontak|PAYLIST_WA_STUB|NOTIF2_WA|getenv|127\.0\.0\.1' "$HTML/functions/kontak.php" | cut -c1-190 | head -30
echo "-- finance/in kontrak (kunci POST/session/fungsi)"
grep -nE '\$_POST\[|\$_SESSION\[|csrf|operation_key|function |http_response_code|permission|finance|router' "$HTML/finance/in.php" | cut -c1-190 | head -70
echo "-- login.php OTP"
grep -nE 'otp|member_send|submit|nomor|no_hp' "$HTML/member/login.php" | cut -c1-190 | head -40
