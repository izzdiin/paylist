#!/bin/sh
# Audit60 inventaris writer nyata: file PHP menulis tabel moneter + versi file
# (sha256 12 + mtime + gen2?) + entrypoint (web/cron/cli?) heuristik path.
MODE=$1
if [ "$MODE" = wg ]; then C=warganet-staging; else C=deV2; fi
docker exec $C sh -c '
cd /var/www/html || exit 1
PAT="(INSERT INTO|UPDATE|DELETE FROM)[[:space:]]+\`?(pemasukan|pemasukan_hotspot|saldo_mitra|deposit|saldo_history|payment|proforma|pelanggan|paylist_|qris_)"
grep -rliE "$PAT" --include="*.php" . 2>/dev/null | sort > /tmp/a60-writers.txt
grep -rli "paylist_writer_version" --include="*.php" . 2>/dev/null | sort > /tmp/a60-gen2.txt
echo "writers_total=$(wc -l < /tmp/a60-writers.txt) gen2_total=$(wc -l < /tmp/a60-gen2.txt)"
echo "--file sha12 mtime gen2 tables"
while read f; do
  h=$(sha256sum "$f" | cut -c1-12); m=$(stat -c %y "$f" | cut -c1-16)
  g=no; grep -qx "$f" /tmp/a60-gen2.txt && g=yes
  t=$(grep -oiE "(INSERT INTO|UPDATE|DELETE FROM)[[:space:]]+\`?(pemasukan_hotspot|pemasukan|saldo_mitra|deposit|saldo_history|payment|proforma|pelanggan|paylist_[a-z_]+|qris_[a-z_]+)" "$f" 2>/dev/null | sed -E "s/.*[[:space:]]\`?//" | sort -u | tr "\n" "," )
  echo "$f $h $m gen2=$g tables=$t"
done < /tmp/a60-writers.txt
echo "--invoice creators INSERT payment/proforma"
grep -rliE "INSERT INTO[[:space:]]+\`?(payment|proforma)\b" --include="*.php" . 2>/dev/null | sort
echo "--d36 snapshot callers"
grep -rln "d36_snapshot_merchant\|d36_mark_expired\|d36_set_retention" --include="*.php" . 2>/dev/null | sort
echo "--cron/cli hints"
ls cron* 2>/dev/null; grep -rliE "php_sapi_name|PHP_SAPI" --include="*.php" . 2>/dev/null | head -20
'
