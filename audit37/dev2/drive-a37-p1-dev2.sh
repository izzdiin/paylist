#!/bin/bash
# Drive Audit37 P1 deV2 staging — host stbjkt, /tmp/a37-drive/.
# Fase: inventaris lock/cron, supervisor stub, stub efek eksternal
# sukses + respons tak pasti, worker lama dibunuh supervisor,
# reap/watchdog/requeue, intent deploy, backlog cron nyata.
set -u
cd "$(dirname "$0")"
CTR=deV2
H=/tmp/a37-harness-dev2.php
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
PASS=0; FAIL=0
ck() { if [ "$2" = 0 ]; then PASS=$((PASS+1)); echo "PASS $1"; else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
dexec() { docker exec "$CTR" "$@"; }
run_h() { echo "=== $1 ==="; dexec php "$H" "$1" "${2:-}"; local rc=$?; [ $rc -ne 0 ] && FAIL=$((FAIL+1)); return $rc; }
count_h() { PASS=$((PASS + $(grep -c '^PASS' "$1" || true))); FAIL=$((FAIL + $(grep -c '^FAIL' "$1" || true))); }

echo "===== P1-1 INVENTARIS WRITER/LOCK ====="
echo "--- cron deV2 ---"
cat /etc/cron.d/dev2-effect-worker /etc/cron.d/dev2-a34-watchdog
crontab -l | grep -E 'paylist-dev2-cron|alert_worker' || true
echo "--- wrapper lock ---"
grep -E '^LOCK=|^INTENT=|flock|run_bounded' /usr/local/bin/paylist-dev2-cron.sh
stat -c '%n inode=%i dev=%d' "$LOCK" /var/lock/dev2-alert-worker.lock 2>/dev/null
ls -l /var/lock/*.lock 2>/dev/null
grep -R "dev2-effect-worker.lock\|dev2-a34-watchdog.lock\|dev2-alert-worker.lock" /etc/cron.d /var/spool/cron/crontabs/root 2>/dev/null && echo "LOCK-LAMA-MASIH-DIRUJUK-CRON" || echo "tidak ada cron merujuk lock lama"
grep -q 'paylist-dev2-cron.sh worker' /etc/cron.d/dev2-effect-worker; ck "cron worker via wrapper singlewriter" $?
grep -q 'sleep 30; /usr/local/bin/paylist-dev2-cron.sh watchdog' /etc/cron.d/dev2-a34-watchdog; ck "cron watchdog stagger :31 via wrapper" $?
crontab -l | grep -q 'sleep 45; /usr/local/bin/paylist-dev2-cron.sh alert'; ck "cron alert stagger :45 via wrapper (bukan lock terpisah)" $?
[ "$(grep -c 'paylist-staging-singlewriter.lock' /usr/local/bin/paylist-dev2-cron.sh)" -ge 1 ]; ck "wrapper satu path lock bersama untuk semua role" $?

echo "===== P1-2 SUPERVISOR STUB (proto, logika grup sama dgn final) ====="
docker cp a37-harness-dev2.php "$CTR:$H"
docker cp stub-long.php "$CTR:/tmp/a37-stub.php"
docker cp stub-ignore-term.sh "$CTR:/tmp/a37-stub-ignore.sh"
docker cp run_bounded_proto.php "$CTR:/tmp/a37-rb.php"
dexec php -l "$H"; dexec php -l /tmp/a37-rb.php; dexec php -l /tmp/a37-stub.php
dexec rm -f /tmp/a37-marker
T0=$(date +%s); dexec php /tmp/a37-rb.php --deadline=3 --grace=2 -- php /tmp/a37-stub.php /tmp/a37-marker 20; RC=$?; T1=$(date +%s)
echo "stub php+child: rc=$RC durasi=$((T1-T0))dtk"
[ "$RC" = 124 ]; ck "supervisor deadline rc=124" $?
dexec sh -c 'ps aux | grep -E "a37-stub|sleep 20" | grep -v grep' | grep -q . && R=1 || R=0; ck "tidak ada PHP/child tersisa sesudah deadline" $R
dexec test -f /tmp/a37-marker && R=1 || R=0; ck "marker child tidak tertulis sesudah kill" $R
dexec rm -f /tmp/a37-marker
T0=$(date +%s); dexec php /tmp/a37-rb.php --deadline=3 --grace=2 -- sh /tmp/a37-stub-ignore.sh; RC=$?; T1=$(date +%s)
echo "stub abaikan TERM: rc=$RC durasi=$((T1-T0))dtk"
[ "$RC" = 124 ] && [ $((T1-T0)) -ge 5 ]; ck "stub abaikan TERM dibunuh KILL sesudah grace" $?
dexec sh -c 'ps aux | grep -E "a37-stub|sleep 20" | grep -v grep' | grep -q . && R=1 || R=0; ck "grup ignore-TERM kosong" $R
echo "--- host timeout membunuh docker exec client, supervisor tetap menegakkan ---"
dexec rm -f /tmp/a37-marker
timeout 2 docker exec "$CTR" php /tmp/a37-rb.php --deadline=8 --grace=2 -- php /tmp/a37-stub.php /tmp/a37-marker 20; echo "host timeout rc=$?"
dexec sh -c 'ps aux | grep -E "a37-rb|a37-stub" | grep -v grep' | grep -q .; ck "supervisor+worker masih hidup di container sesudah client mati (bukti host timeout tidak cukup)" $?
sleep 9
dexec sh -c 'ps aux | grep -E "a37-rb|a37-stub|sleep 20" | grep -v grep' | grep -q . && R=1 || R=0; ck "supervisor menegakkan deadline walau client mati, grup kosong" $R
dexec test -f /tmp/a37-marker && R=1 || R=0; ck "marker tidak tertulis (client mati)" $R
echo "--- supervisor dibunuh SIGKILL, lapisan GNU timeout tetap membatasi ---"
dexec rm -f /tmp/a37-marker
dexec sh -c 'nohup php /tmp/a37-rb.php --deadline=30 --grace=2 -- timeout -k 2 6 php /tmp/a37-stub.php /tmp/a37-marker 20 > /tmp/a37-rb-kill.log 2>&1 & echo $! > /tmp/a37-rb.pid; sleep 2; kill -9 $(cat /tmp/a37-rb.pid); echo supervisor-dibunuh'
sleep 8
dexec sh -c 'ps aux | grep -E "a37-stub|sleep 20" | grep -v grep' | grep -q . && R=1 || R=0; ck "worker tetap terbatas GNU timeout sesudah supervisor SIGKILL" $R
dexec test -f /tmp/a37-marker && R=1 || R=0; ck "marker tidak tertulis (supervisor SIGKILL)" $R

echo "===== P1-3 STUB EFEK EKSTERNAL SUKSES + RESPONS TAK PASTI ====="
exec 8>"$LOCK"; flock -n 8 || { echo "LOCK-BUSY"; exit 3; }
echo "flock singlewriter dipegang drive (inode $(stat -c %i "$LOCK"))"
docker cp a37-fake-mt.php "$CTR:/tmp/a37-fake-mt.php"
docker cp a37-fake-wa-router.php "$CTR:/tmp/a37-fake-wa-router.php"
docker cp a37-makefake.php "$CTR:/tmp/a37-makefake.php"
docker cp a37-flush-fake.php "$CTR:/tmp/a37-flush-fake.php"
dexec mkdir -p /tmp/a37fake
docker cp a37-send-email-stub.php "$CTR:/tmp/a37fake/a37-send-email-stub.php"
dexec php -l /tmp/a37-fake-mt.php; dexec php -l /tmp/a37-fake-wa-router.php; dexec php -l /tmp/a37-makefake.php; dexec php -l /tmp/a37-flush-fake.php
run_h p1-setup
dexec php /tmp/a37-makefake.php
docker cp a37-start-fakes.sh "$CTR:/tmp/a37-start-fakes.sh"
docker cp a37-stop-fakes.sh "$CTR:/tmp/a37-stop-fakes.sh"
dexec sh /tmp/a37-start-fakes.sh
dexec php -r '$a=@fsockopen("127.0.0.1",7128,$e,$es,2); echo $a?"FAKE-MT-UP\n":"FAKE-MT-DOWN\n"; if($a) fclose($a); $b=@fsockopen("127.0.0.1",18099,$e,$es,2); echo $b?"FAKE-WA-UP\n":"FAKE-WA-DOWN\n"; if($b) fclose($b);'
OUT=$(dexec php "$H" p1-success-prep); echo "$OUT"; count_h <(echo "$OUT")
LOG=$(echo "$OUT" | grep -o 'P1-LOG=[0-9]*' | cut -d= -f2)
dexec php /tmp/a37-flush-fake.php --mt=2 --wa=2 --email=1
OUT=$(dexec php "$H" p1-success-check "$LOG"); echo "$OUT"; count_h <(echo "$OUT")

OUT=$(dexec php "$H" p1-uncertain-prep); echo "$OUT"; count_h <(echo "$OUT")
LOG=$(echo "$OUT" | grep -o 'P1-LOG=[0-9]*' | cut -d= -f2)
dexec sh -c 'touch /tmp/a37fake/wa-uncertain /tmp/a37fake/email-uncertain /tmp/a37fake/mt-drop-after-set; rm -f /tmp/a37fake/wa-state.json /tmp/a37fake/wa.log /tmp/a37fake/email.log; : > /tmp/a37fake/mt-log.jsonl'
echo "flush respons tak pasti (WA ditahan 12dtk > curl timeout 10)..."
dexec php /tmp/a37-flush-fake.php --mt=2 --wa=2 --email=1
OUT=$(dexec php "$H" p1-uncertain-check1 "$LOG"); echo "$OUT"; count_h <(echo "$OUT")
dexec sh -c 'rm -f /tmp/a37fake/wa-uncertain /tmp/a37fake/email-uncertain /tmp/a37fake/mt-drop-after-set; cat /tmp/a37fake/wa.log; cat /tmp/a37fake/email.log'
dexec php "$H" p1-clear-backoff "$LOG"
sleep 3
dexec php /tmp/a37-flush-fake.php --mt=2 --wa=2 --email=1
OUT=$(dexec php "$H" p1-uncertain-check2 "$LOG"); echo "$OUT"; count_h <(echo "$OUT")

echo "===== P1-4 WORKER LAMA DIBUNUH SUPERVISOR + REAP/REQUEUE ====="
OUT=$(dexec php "$H" p1-long-prep); echo "$OUT"; count_h <(echo "$OUT")
LOG=$(echo "$OUT" | grep -o 'P1-LOG=[0-9]*' | cut -d= -f2)
dexec sh -c 'echo 15 > /tmp/a37fake/mt-delay-print; : > /tmp/a37fake/mt-log.jsonl'
T0=$(date +%s)
dexec php /var/www/html/bayarQR/run_bounded.php --deadline=3 --grace=2 -- timeout -k 2 8 php effect_worker.php --mt=1 --wa=0 --email=0 --deadline-seconds=40; RC=$?
T1=$(date +%s); echo "worker lama: rc=$RC durasi=$((T1-T0))dtk"
[ "$RC" = 124 ]; ck "worker lama dibunuh supervisor rc=124" $?
dexec sh -c 'ps aux | grep -E "effect_worker|run_bounded" | grep -v grep' | grep -q . && R=1 || R=0; ck "tidak ada PHP worker/supervisor tersisa" $R
SETS1=$(dexec grep -c 'secret\/set' /tmp/a37fake/mt-log.jsonl || true)
sleep 6
SETS2=$(dexec grep -c 'secret\/set' /tmp/a37fake/mt-log.jsonl || true)
echo "set router sebelum/sesudah tunggu: $SETS1/$SETS2"
[ "$SETS1" = "$SETS2" ]; ck "tidak ada tulis router sesudah supervisor kill (flock drive masih dipegang)" $?
OUT=$(dexec php "$H" p1-long-check "$LOG"); echo "$OUT"; count_h <(echo "$OUT")
dexec php "$H" p1-age-claim "$LOG"
dexec php /var/www/html/bayarQR/mikrotik_watchdog.php; echo "watchdog rc=$?"
OUT=$(dexec php "$H" p1-reap-check "$LOG"); echo "$OUT"; count_h <(echo "$OUT")
OUT=$(dexec php "$H" p1-fail-prov "$LOG"); echo "$OUT"
OID=$(echo "$OUT" | grep -o 'P1-OUTBOX=[0-9]*' | cut -d= -f2)
dexec php /var/www/html/bayarQR/mikrotik_requeue.php --outbox="$OID" --actor=a37-operator --reason="uji requeue audit37"; echo "requeue rc=$?"
OUT=$(dexec php "$H" p1-requeue-check "$LOG"); echo "$OUT"; count_h <(echo "$OUT")
dexec rm -f /tmp/a37fake/mt-delay-print
dexec php /tmp/a37-flush-fake.php --mt=1 --wa=0 --email=0
OUT=$(dexec php "$H" p1-final-check "$LOG"); echo "$OUT"; count_h <(echo "$OUT")
exec 8>&-
echo "flock drive dilepas"

echo "===== P1-5 INTENT DEPLOY + BATAS TUNGGU FLOCK ====="
rm -f "$INTENT"
( flock -x "$LOCK" sleep 12 ) &
HOLDER=$!
sleep 1
touch "$INTENT"
OUT=$(/usr/local/bin/paylist-dev2-cron.sh worker); echo "wrapper worker saat intent: $OUT"
echo "$OUT" | grep -q 'intent deploy aktif'; ck "tick worker dilewati selama intent deploy" $?
OUT=$(/usr/local/bin/paylist-dev2-cron.sh watchdog); echo "wrapper watchdog saat intent: $OUT"
echo "$OUT" | grep -q 'intent deploy aktif'; ck "tick watchdog dilewati selama intent deploy" $?
T0=$(date +%s)
flock -w 20 "$LOCK" -c 'echo deploy-memperoleh-lock'; RC=$?
T1=$(date +%s); echo "deploy flock -w 20: rc=$RC tunggu=$((T1-T0))dtk"
[ "$RC" = 0 ] && [ $((T1-T0)) -ge 8 ]; ck "deploy menunggu holder lalu memperoleh lock (batas 120 di produksi staging)" $?
wait $HOLDER 2>/dev/null
rm -f "$INTENT"
( flock -x "$LOCK" sleep 6 ) &
HOLDER=$!
sleep 1
T0=$(date +%s); flock -w 3 "$LOCK" -c 'echo tidak-boleh'; RC=$?; T1=$(date +%s)
echo "flock -w 3 saat sibuk: rc=$RC tunggu=$((T1-T0))dtk"
[ "$RC" != 0 ]; ck "tunggu flock terbatas: LOCK-BUSY sesudah batas, tanpa tulis" $?
wait $HOLDER 2>/dev/null
echo "catatan: flock tidak FIFO untuk pendatang -n; intent deploy menutup celah menyalip itu (tick baru dilewati), holder berjalan maks 58dtk + antrean blocking watchdog/alert yang sudah terlanjur menunggu."

echo "===== P1-6 BACKLOG CRON NYATA + STAGGER ====="
exec 8>"$LOCK"; flock -n 8 || { echo "LOCK-BUSY backlog prep"; exit 3; }
run_h p1-setup
OUT=$(dexec php "$H" p1-backlog-prep 12); echo "$OUT"; count_h <(echo "$OUT")
dexec sh -c 'echo 3 > /tmp/a37fake/mt-delay-print'
dexec sh /tmp/a37-start-fakes.sh
dexec sh -c 'echo 3 > /tmp/a37fake/mt-delay-print'
dexec php -r '$a=@fsockopen("127.0.0.1",7128,$e,$es,2); echo $a?"FAKE-MT-UP backlog\n":"FAKE-MT-DOWN backlog\n"; if($a) fclose($a);'
dexec php "$H" p1-backlog-state
W0=$(wc -l < /var/log/dev2-effect-worker.log); D0=$(wc -l < /var/log/dev2-a34-watchdog.log)
exec 8>&-
echo "flock dilepas; mengamati cron nyata 330 dtk (>300 dtk backlog berkelanjutan) (worker :01, watchdog :31, alert :45/5mnt)..."
sleep 330
W1=$(wc -l < /var/log/dev2-effect-worker.log); D1=$(wc -l < /var/log/dev2-a34-watchdog.log)
echo "baris log worker +$((W1-W0)) watchdog +$((D1-D0))"
tail -n 6 /var/log/dev2-effect-worker.log
tail -n 6 /var/log/dev2-a34-watchdog.log
[ $((W1-W0)) -ge 2 ]; ck "tick worker jalan selama backlog (tick terlewat teramati bila ada di log)" $?
[ $((D1-D0)) -ge 2 ]; ck "watchdog tidak kelaparan selama backlog (stagger :31 + tunggu flock)" $?
exec 8>"$LOCK"; flock -w 30 8 || { echo "LOCK-BUSY cleanup"; exit 3; }
dexec php "$H" p1-backlog-state
SENT=$(dexec php "$H" p1-backlog-state | grep -o 'sent=[0-9]*' | cut -d= -f2)
[ "${SENT:-0}" -ge 1 ]; ck "backlog berprogres terbatas per tick (sent=$SENT dari 12)" $?
dexec rm -f /tmp/a37fake/mt-delay-print
run_h cleanup
dexec sh /tmp/a37-stop-fakes.sh
exec 8>&-
echo "HASIL DRIVE P1 (shell+harness): $PASS PASS, $FAIL FAIL"
[ $FAIL -eq 0 ] && echo "DRIVE-A37-P1-DEV2: SEMUA LULUS" || echo "DRIVE-A37-P1-DEV2: ADA YANG GAGAL"
exit $FAIL
