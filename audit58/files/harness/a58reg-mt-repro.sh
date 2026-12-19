#!/bin/bash
# Audit58-C reproduksi terkendali MT 95/5: salinan drive audit57 dengan
# jeda 65 dtk sebelum t8-prep (melewati idle-stop fake 60 dtk sesudah
# koneksi MT terakhir t6b; fase t7 tidak menyentuh MT).
set -u
cd /root/a57-regresi
echo "MULAI-REPRO $(date -Is) host=$(hostname)"
sha256sum dev2/regress-a34/drive-dev2.sh dev2/regress-a34/a34-fake-mt.php dev2/regress-a34/a34-harness-dev2.php
grep -n 'idle 60' dev2/regress-a34/a34-fake-mt.php
# tahan cron staging seperti run-dev2.sh audit57
( while :; do printf 'audit58c-repro pid=%s %s\n' "$$" "$(date -Is)" > /var/lock/paylist-staging-deploy-intent; sleep 45; done ) &
INTENT_PID=$!
trap 'kill $INTENT_PID 2>/dev/null; rm -f /var/lock/paylist-staging-deploy-intent' EXIT
# salinan drive + sisip jeda sebelum t8-prep (assertion tidak diubah)
cp dev2/regress-a34/drive-dev2.sh /tmp/a58c-drive-dev2.sh
cp dev2/regress-a34/a34-harness-dev2.php /tmp/a58c-a34-harness-dev2.php
cp dev2/regress-a34/a34-manual-dev2.php /tmp/a58c-a34-manual-dev2.php
cp dev2/regress-a34/a34-fake-mt.php /tmp/a58c-a34-fake-mt.php
mkdir -p /tmp/a58c-mt && cp /tmp/a58c-drive-dev2.sh /tmp/a58c-mt/drive-dev2.sh
cp /tmp/a58c-a34-harness-dev2.php /tmp/a58c-mt/a34-harness-dev2.php
cp /tmp/a58c-a34-manual-dev2.php /tmp/a58c-mt/a34-manual-dev2.php
cp /tmp/a58c-a34-fake-mt.php /tmp/a58c-mt/a34-fake-mt.php
python3 - <<'PY'
p='/tmp/a58c-mt/drive-dev2.sh'
s=open(p).read()
old='  run_h t8-prep;'
new='  echo "A58C-JEDA-MULAI $(date -Is) tidur 65 dtk sebelum t8 (simulasi fase t7 lambat)"; sleep 65; echo "A58C-JEDA-SELESAI $(date -Is)"; dexec php -r \'$s=@fsockopen("127.0.0.1",7128,$e,$es,2); echo $s?"FAKE-UP\\n":"FAKE-DOWN\\n"; if($s) fclose($s);\'\n  run_h t8-prep;'
assert s.count(old)==1, s.count(old)
open(p,'w').write(s.replace(old,new))
print('patch jeda OK')
PY
bash /tmp/a58c-mt/drive-dev2.sh test
rc=$?
echo "REPRO-RC=$rc $(date -Is)"
ls /var/lock/paylist-staging-fence.host 2>&1
docker ps --format '{{.Names}}' | grep paylist-job || echo "tidak ada sisa job container"
exit 0
