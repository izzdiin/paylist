#!/bin/bash
set -u
BASE=/usr/local/app/app-warganet-staging
grep -rliE 'fonnte|tokenwa' "$BASE" --exclude-dir=html 2>/dev/null | sort > /tmp/a49-exp-names.txt
echo "berkas cocok pola: $(wc -l < /tmp/a49-exp-names.txt)"
while read -r f; do chmod 600 "$f"; done < /tmp/a49-exp-names.txt
# berkas lain di direktori backup audit49 juga dibatasi
chmod 600 "$BASE"/backup-audit49-20261213/* 2>/dev/null
# direktori induk berkas cocok pola -> 700
while read -r f; do dirname "$f"; done < /tmp/a49-exp-names.txt | sort -u > /tmp/a49-exp-dirs.txt
while read -r d; do chmod 700 "$d"; done < /tmp/a49-exp-dirs.txt
echo "direktori dibatasi 700: $(wc -l < /tmp/a49-exp-dirs.txt)"
echo "-- verifikasi mode sesudah (hitungan per mode)"
while read -r f; do stat -c %a "$f"; done < /tmp/a49-exp-names.txt | sort | uniq -c
while read -r d; do stat -c '%a %n' "$d"; done < /tmp/a49-exp-dirs.txt
echo "-- pemulihan backup audit49: hash manifest vs berkas .bak (hitungan saja)"
python3 - <<'PY'
import hashlib, os
bk = '/usr/local/app/app-warganet-staging/backup-audit49-20261213'
ok = bad = absent = 0
for line in open(os.path.join(bk, 'MANIFEST-sha256.txt')):
    parts = line.split()
    if len(parts) != 2 or len(parts[0]) != 64:
        continue
    h, rel = parts
    cand = os.path.join(bk, rel.replace('/', '__') + '.bak')
    if not os.path.exists(cand):
        absent += 1
        continue
    hh = hashlib.sha256(open(cand, 'rb').read()).hexdigest()
    if hh == h: ok += 1
    else: bad += 1
print(f'manifest cocok={ok} tidak-cocok={bad} hash-saja-tanpa-bak={absent}')
PY
echo "-- php -l salinan pemulihan di /tmp container (tanpa isi)"
for f in "$BASE"/backup-audit49-20261213/*.bak; do
  case "$f" in *htaccess*|*MANIFEST*) continue;; esac
  docker cp "$f" warganet-staging:/tmp/a49-restore-test.php >/dev/null
  docker exec warganet-staging sh -c 'chmod 600 /tmp/a49-restore-test.php; php -l /tmp/a49-restore-test.php' | sed "s#/tmp/a49-restore-test.php#$(basename "$f")#"
done
docker exec warganet-staging rm -f /tmp/a49-restore-test.php
echo "-- akses berkas backup sebagai www-data (harus ditolak)"
docker exec -u www-data warganet-staging sh -c 'cat /tmp/a49-restore-test.php 2>&1 | head -1' || true
stat -c '%a %U:%G %n' "$BASE/backup-audit49-20261213"
