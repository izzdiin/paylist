#!/bin/bash
# Audit44 drive migrasi outbox v3 fail-closed — staging warganet
# saja (host laptopgrt2, container warganet-staging). Tabel uji
# a44_outbox_mig_test + verify live tanpa DDL. Tanpa produksi.
set -u
CTR=warganet-staging
PASS=0; FAIL=0
ck() { if [ "$2" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; fi; }
dexec() { docker exec "$CTR" "$@"; }
MIG="php /tmp/a44-migrate-outbox-source-v3.php"
HAR="php /tmp/a44-harness-migv3.php"
FDIR=/tmp/a44-fence
PROBE=http://127.0.0.1:8899/probe
run_mig() { # run_mig <logfile> <args...> ; echo rc
  local log="$1"; shift
  dexec $MIG "$@" > "$log" 2>&1; echo $?
}
has() { grep -q "$2" "$1"; }
fence_absent() { dexec test ! -e $FDIR/C2_FENCE; }
fence_dirty() { dexec sh -c "grep -q '^state=dirty' $FDIR/C2_FENCE"; }
fence_token() { dexec sh -c "sed -n 's/^token=//p' $FDIR/C2_FENCE"; }
schema_hash() { dexec $HAR schema | sha256sum | cut -d' ' -f1; }
echo "=== A44 migv3 fail-closed $(date -Is) ==="
dexec php -l /tmp/a44-migrate-outbox-source-v3.php; ck "php -l migrasi bersih" $?
dexec php -l /tmp/a44-harness-migv3.php; ck "php -l harness bersih" $?
dexec sh -c "mkdir -p $FDIR && rm -f $FDIR/C2_FENCE && echo ok > /tmp/a44-probe-mode"
# fake probe server
dexec sh -c 'if [ -f /tmp/a44-probe.pid ]; then kill $(cat /tmp/a44-probe.pid) 2>/dev/null; sleep 1; fi; setsid php -S 127.0.0.1:8899 /tmp/a44-probe-router.php > /tmp/a44-probe-server.log 2>&1 < /dev/null & echo $! > /tmp/a44-probe.pid; sleep 1; curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:8899/probe' | grep -q 503
ck "fake probe server hidup 503" $?
dexec $HAR state > /tmp/a44-state-before.json; cat /tmp/a44-state-before.json

echo "--- 1 happy path tabel uji lama -> akhir, probe tiap titik ---"
dexec $HAR setup:old
rc=$(run_mig /tmp/a44-1.log --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE)
cat /tmp/a44-1.log
[ "$rc" -eq 0 ]; ck "migrasi rc0" $?
has /tmp/a44-1.log "MIGRATE-OUTBOX-V3-OK"; ck "marker sukses tercetak" $?
fence_absent; ck "fence dicabut sesudah sukses" $?
dexec $HAR verify-final | tee /tmp/a44-1b.log | grep -q "manual_namespace=ok dup_ditolak=ya"
ck "namespace manual hidup, duplikat qris ditolak" $?
rc=$(run_mig /tmp/a44-1c.log --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE)
[ "$rc" -eq 0 ] && has /tmp/a44-1c.log "ddl=0"; ck "rerun idempotent ddl=0 rc0" $?
rc=$(run_mig /tmp/a44-1d.log --table=a44_outbox_mig_test --mode=verify --fence-dir=$FDIR --http-probe-url=$PROBE)
[ "$rc" -eq 0 ]; ck "verify tabel uji rc0" $?

echo "--- 2 negatif indeks malformed: abort pra-mutasi, skema utuh ---"
for v in malformed-new-order malformed-new-nonunique malformed-new-cols malformed-new-prefix malformed-old malformed-source-enum unknown-unique dup; do
  dexec $HAR setup:$v > /dev/null
  before=$(schema_hash)
  rc=$(run_mig /tmp/a44-2-$v.log --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE)
  after=$(schema_hash)
  [ "$rc" -eq 1 ]; ck "$v abort rc1 pra-mutasi" $?
  ! has /tmp/a44-2-$v.log "MIGRATE-OUTBOX-V3-OK"; ck "$v tanpa marker sukses" $?
  [ "$before" = "$after" ]; ck "$v skema+data utuh (tidak ada DDL/DROP)" $?
  fence_absent; ck "$v fence bersih sesudah abort pra-mutasi" $?
  grep -E "FAIL\(must\)|ABORT" /tmp/a44-2-$v.log | head -2
done

echo "--- 3 negatif probe HTTP body/kode salah: abort pra-mutasi ---"
for m in wrong-body wrong-code; do
  dexec $HAR setup:old > /dev/null
  before=$(schema_hash)
  dexec sh -c "echo $m > /tmp/a44-probe-mode"
  rc=$(run_mig /tmp/a44-3-$m.log --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE)
  after=$(schema_hash)
  [ "$rc" -eq 1 ]; ck "probe $m abort rc1" $?
  ! has /tmp/a44-3-$m.log "MIGRATE-OUTBOX-V3-OK"; ck "probe $m tanpa marker" $?
  [ "$before" = "$after" ]; ck "probe $m skema utuh" $?
  fence_absent; ck "probe $m fence bersih" $?
  grep -E "probe HTTP|FAIL\(must\)" /tmp/a44-3-$m.log | head -3
done
dexec sh -c "echo ok > /tmp/a44-probe-mode"

echo "--- 4 gagal sesudah tiap DDL: fence kotor persisten + recover ---"
for n in 1 2 3; do
  dexec $HAR setup:old > /dev/null
  rc=$(run_mig /tmp/a44-4-$n.log --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE --inject-fail-after-ddl=$n)
  [ "$rc" -eq 3 ]; ck "fail-after-ddl$n rc3 fence kotor" $?
  ! has /tmp/a44-4-$n.log "MIGRATE-OUTBOX-V3-OK"; ck "fail-after-ddl$n tanpa marker" $?
  fence_dirty; ck "fail-after-ddl$n fence state=dirty persisten" $?
  tok=$(fence_token)
  # migrate biasa wajib ditolak selama fence kotor ada
  rc2=$(run_mig /tmp/a44-4-$n-b.log --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE)
  [ "$rc2" -ne 0 ]; ck "fail-after-ddl$n migrate biasa ditolak fence kotor" $?
  # recover token salah ditolak, fence tetap kotor
  rc3=$(run_mig /tmp/a44-4-$n-c.log --table=a44_outbox_mig_test --mode=recover --fence-dir=$FDIR --http-probe-url=$PROBE --fence-token=00000000000000000000000000000000)
  [ "$rc3" -ne 0 ] && fence_dirty; ck "fail-after-ddl$n recover token salah ditolak, fence tetap kotor" $?
  # recover token benar: konvergen + verifikasi + fence dicabut
  rc4=$(run_mig /tmp/a44-4-$n-d.log --table=a44_outbox_mig_test --mode=recover --fence-dir=$FDIR --http-probe-url=$PROBE --fence-token=$tok)
  cat /tmp/a44-4-$n-d.log | tail -5
  [ "$rc4" -eq 0 ] && has /tmp/a44-4-$n-d.log "MIGRATE-OUTBOX-V3-OK"; ck "fail-after-ddl$n recover token benar rc0+marker" $?
  fence_absent; ck "fail-after-ddl$n fence dicabut sesudah pemulihan terverifikasi" $?
done

echo "--- 5 mutasi payload saja terdeteksi digest, recover menolak ---"
dexec $HAR setup:old > /dev/null
rc=$(run_mig /tmp/a44-5.log --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE --inject-mutate-payload-after-ddl=2)
cat /tmp/a44-5.log | grep -E "INJECT|FAIL|ABORT|FENCE"
[ "$rc" -eq 3 ]; ck "mutasi payload abort rc3" $?
! has /tmp/a44-5.log "MIGRATE-OUTBOX-V3-OK"; ck "mutasi payload tanpa marker" $?
fence_dirty; ck "mutasi payload fence kotor" $?
tok=$(fence_token)
rc2=$(run_mig /tmp/a44-5b.log --table=a44_outbox_mig_test --mode=recover --fence-dir=$FDIR --http-probe-url=$PROBE --fence-token=$tok)
[ "$rc2" -ne 0 ] && fence_dirty; ck "recover menolak digest != baseline, fence tetap kotor" $?
dexec $HAR restore-payload
rc3=$(run_mig /tmp/a44-5c.log --table=a44_outbox_mig_test --mode=recover --fence-dir=$FDIR --http-probe-url=$PROBE --fence-token=$tok)
[ "$rc3" -eq 0 ] && fence_absent; ck "recover sesudah payload dipulihkan rc0, fence dicabut" $?

echo "--- 6 probe berubah salah di tengah migrasi (sesudah DDL1) ---"
dexec $HAR setup:old > /dev/null
dexec $MIG --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE --pause-seconds=4 > /tmp/a44-6.log 2>&1 &
MIGPID=$!
for i in $(seq 1 90); do grep -q "PHASE ddl1" /tmp/a44-6.log 2>/dev/null && break; sleep 1; done
# flip mode probe selama pause sesudah DDL1, sebelum probe DDL2
sleep 1
dexec sh -c "echo wrong-body > /tmp/a44-probe-mode"
wait $MIGPID; rc=$?
cat /tmp/a44-6.log
[ "$rc" -eq 3 ]; ck "probe salah tengah migrasi abort rc3" $?
! has /tmp/a44-6.log "MIGRATE-OUTBOX-V3-OK"; ck "probe tengah tanpa marker" $?
fence_dirty; ck "probe tengah fence kotor persisten" $?
dexec sh -c "echo ok > /tmp/a44-probe-mode"
tok=$(fence_token)
rc2=$(run_mig /tmp/a44-6b.log --table=a44_outbox_mig_test --mode=recover --fence-dir=$FDIR --http-probe-url=$PROBE --fence-token=$tok)
[ "$rc2" -eq 0 ] && fence_absent; ck "recover sesudah probe pulih rc0" $?

echo "--- 7 eksklusi writer DB tiap fase lock/DDL ---"
dexec $HAR setup:old > /dev/null
dexec $MIG --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE --pause-seconds=4 > /tmp/a44-7.log 2>&1 &
MIGPID=$!
sleep 2
dexec $HAR writer-loop 12 > /tmp/a44-7-writer.log 2>&1
wait $MIGPID; rc=$?
cat /tmp/a44-7.log; cat /tmp/a44-7-writer.log
[ "$rc" -eq 0 ] && has /tmp/a44-7.log "MIGRATE-OUTBOX-V3-OK"; ck "migrasi pause rc0+marker" $?
grep -q "WRITER-LOOP" /tmp/a44-7-writer.log && grep "WRITER-LOOP" /tmp/a44-7-writer.log | grep -q "ok=0"
ck "writer insert/update-payload semua terblokir selama lock+DDL (ok=0)" $?
# kontrol: sesudah migrasi writer bisa menulis lagi
dexec $HAR writer-loop 2 > /tmp/a44-7-writer2.log 2>&1
grep "WRITER-LOOP" /tmp/a44-7-writer2.log | grep -qv "ok=0"; ck "kontrol writer lolos sesudah lock dilepas" $?

echo "--- 8 fence pihak lain + GET_LOCK + drain writer aktif ---"
dexec $HAR setup:old > /dev/null
dexec sh -c "printf 'milik-lain\n' > $FDIR/C2_FENCE"
rc=$(run_mig /tmp/a44-8a.log --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE)
[ "$rc" -ne 0 ]; ck "fence pihak lain ditolak" $?
[ "$(dexec cat $FDIR/C2_FENCE)" = "milik-lain" ]; ck "fence pihak lain utuh tidak ditimpa" $?
dexec rm -f $FDIR/C2_FENCE
dexec $HAR lock-hold > /tmp/a44-8b.log 2>&1 &
sleep 3
rc=$(run_mig /tmp/a44-8c.log --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE)
[ "$rc" -eq 4 ]; ck "migrasi kedua ditolak GET_LOCK rc4" $?
wait
dexec $HAR writer-txn-hold > /tmp/a44-8d.log 2>&1 &
sleep 3
rc=$(run_mig /tmp/a44-8e.log --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE --drain-timeout=3)
[ "$rc" -eq 1 ]; ck "drain timeout writer aktif abort rc1 pra-mutasi" $?
fence_absent; ck "fence bersih sesudah abort drain" $?
wait
rc=$(run_mig /tmp/a44-8f.log --table=a44_outbox_mig_test --mode=migrate --fence-dir=$FDIR --http-probe-url=$PROBE)
[ "$rc" -eq 0 ]; ck "migrasi konvergen sesudah writer rollback" $?

echo "--- 9 verify live: fence+probe 503+C2_FENCE+drain+lock, tanpa DDL ---"
# tick watchdog bisa membuat fence sesaat; tunggu jendela bersih
for i in $(seq 1 90); do
  dexec php /var/www/html/paylist/paylist_fence.php status 2>/dev/null | grep -q FENCE-ABSENT && [ ! -e /var/lock/paylist-staging-fence.host ] && break
  sleep 2
done
dexec php /var/www/html/paylist/paylist_fence.php status | grep -q FENCE-ABSENT; ck "fence job awal absen" $?
[ ! -e /var/lock/paylist-staging-fence.host ]; ck "fence host awal absen" $?
dexec test ! -e /var/www/html/paylist/C2_FENCE; ck "C2_FENCE live awal absen" $?
rc=$(run_mig /tmp/a44-9.log --table=paylist_effect_outbox --mode=verify --http-probe-url=http://127.0.0.1/paylist/notify.php --drain-timeout=20)
cat /tmp/a44-9.log
[ "$rc" -eq 0 ] && has /tmp/a44-9.log "MIGRATE-OUTBOX-V3-OK" && has /tmp/a44-9.log "ddl=0"
ck "verify live rc0 marker ddl=0" $?
dexec test ! -e /var/www/html/paylist/C2_FENCE; ck "C2_FENCE live dicabut sesudah verify" $?
CODE=$(dexec sh -c 'curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1/paylist/notify.php')
echo "notify GET sesudah verify: $CODE"
[ "$CODE" = "405" ]; ck "notify kembali normal 405" $?

echo "--- 10 cleanup + state akhir ---"
dexec $HAR cleanup
dexec sh -c 'if [ -f /tmp/a44-probe.pid ]; then kill $(cat /tmp/a44-probe.pid) 2>/dev/null; fi; rm -rf /tmp/a44-fence /tmp/a44-probe-mode /tmp/a44-probe.pid'
dexec $HAR state > /tmp/a44-state-after.json; cat /tmp/a44-state-after.json
cmp -s /tmp/a44-state-before.json /tmp/a44-state-after.json; ck "state nonfixture awal==akhir (918/919/920, klaim, outbox, fixture 0)" $?
echo "HASIL A44-MIGV3: PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
