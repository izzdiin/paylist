#!/bin/bash
H=/usr/local/app/deV2/html
echo "== sha256 berkas tersentuh audit45 =="
cd "$H" && sha256sum regist/send_grup.php regist/grup_list.php regist/grup.php task/servicechange.php member/index_promonotif.php member/index_trafik.php member/login.php wa/import_session.php
echo "== php -l servicechange + stub =="
for f in task/servicechange.php regist/send_grup.php member/index_promonotif.php member/index_trafik.php; do docker exec deV2 php -l /var/www/html/$f </dev/null; done
echo "== grep counts servicechange =="
for pat in fonnte tokenwa curl_ audit_event begin_transaction commit rollback; do printf "%s=%s\n" "$pat" "$(grep -ci $pat $H/task/servicechange.php)"; done
echo "== HTTP unauth staging :4600 =="
for path in / /login.php /member/login.php /member/index_promonotif.php /member/index_trafik.php /task/servicechange.php /regist/send_grup.php /regist/grup_list.php /regist/grup.php; do
  printf "%s -> " "$path"
  curl -s -o /tmp/a46k-body.txt -w "%{http_code} redirect=%{redirect_url}\n" --max-time 10 "http://127.0.0.1:4600$path"
done
echo "== stub body regist =="
curl -s --max-time 10 http://127.0.0.1:4600/regist/send_grup.php; echo
rm -f /tmp/a46k-body.txt
