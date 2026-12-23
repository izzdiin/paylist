#!/bin/bash
set -u
BASE=/usr/local/app/app-warganet-staging
echo "-- direktori staging (nama+mode)"
find "$BASE" -maxdepth 1 -type d -exec stat -c '%a %U:%G %n' {} \; | sort
echo "-- berkas backup/log di luar webroot: nama+mode+ukuran (tanpa isi)"
find "$BASE" -maxdepth 3 -type f \( -name '*.bak*' -o -name '*.log' -o -name '*.sql*' -o -name 'MANIFEST*' \) ! -path "$BASE/html/*" -exec stat -c '%a %s %n' {} \; 2>/dev/null | sort -k3 | head -60
echo "-- hitungan berkas cocok pola rahasia di luar webroot (nama saja)"
grep -rliE 'fonnte|tokenwa' "$BASE" --exclude-dir=html 2>/dev/null | sort > /tmp/a49-exp-names.txt
echo "jumlah=$(wc -l < /tmp/a49-exp-names.txt)"
while read -r f; do stat -c '%a %n' "$f"; done < /tmp/a49-exp-names.txt
echo "-- log container WG staging: hitungan pola saja"
docker logs warganet-staging 2>&1 | grep -ciE 'fonnte|tokenwa' || true
echo "-- berkas log docker host (mode+ukuran saja)"
cid=$(docker inspect -f '{{.Id}}' warganet-staging)
stat -c '%a %U:%G %s %n' "/var/lib/docker/containers/$cid/$cid-json.log" 2>/dev/null || echo "(log path tidak terbaca)"
echo "-- pemanggil endpoint terhapus di webroot staging (nama berkas+hitungan)"
for pat in wa_isolir wa-paid wa-unpaid status-fonnte cust/save bill_wa bill_addproforma hotspot-review; do
  n=$(grep -rl "$pat" "$BASE/html" 2>/dev/null | wc -l)
  echo "$pat dirujuk $n berkas"
  grep -rl "$pat" "$BASE/html" 2>/dev/null | sed "s#$BASE/html/##" | head -5
done
echo "-- cron host laptopgrt2 menyebut endpoint terhapus (hitungan saja)"
for src in /etc/crontab /etc/cron.d /var/spool/cron/crontabs; do
  if [ -e "$src" ]; then echo "$src: $(grep -rE 'wa_isolir|wa-paid|wa-unpaid|status-fonnte|bill_wa|servicechange|login_otp' "$src" 2>/dev/null | wc -l) baris cocok"; fi
done
crontab -l 2>/dev/null | grep -cE 'wa_isolir|wa-paid|wa-unpaid|status-fonnte|bill_wa' || echo "crontab root: 0/tidak ada"
echo "-- systemd timer menyebut endpoint (hitungan saja)"
grep -rlE 'wa_isolir|wa-paid|wa-unpaid|status-fonnte' /etc/systemd/system 2>/dev/null | wc -l
