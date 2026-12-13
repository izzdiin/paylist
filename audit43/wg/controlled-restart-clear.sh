#!/bin/bash
# Lanjutan audit43: clear-verify restart (flock TIDAK dipegang pemanggil;
# alat fence mengambil singlewriter sendiri). Intent tetap terpasang
# selama clear agar cron dilewati.
set -u
CTR=warganet-staging
INTENT=/var/lock/paylist-staging-deploy-intent
FENCE_PHP=/var/www/html/paylist/paylist_fence.php
OLD_ID=41d6fc896001a90adf06ce50c76013b884622039efff3f8424d73f9bf3352009
NEW_ID=$(docker inspect -f '{{.Id}}' $CTR)
echo "OLD_ID=$OLD_ID NEW_ID=$NEW_ID"
PASS=0; FAIL=0
ck() { if [ "$2" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; fi; }
touch "$INTENT"
/usr/local/bin/paylist-staging-fence.sh clear-verify --container $CTR --fence-php $FENCE_PHP \
  --confirm-quiescent --expect-old-container-id "$OLD_ID" \
  --expect-new-container-id "0000000000000000000000000000000000000000000000000000000000000000" \
  --reconcile-uncertain-effects="audit43 negatif new salah" 2>&1
[ $? -eq 125 ]; ck "clear restart new-id salah ditolak 125" $?
/usr/local/bin/paylist-staging-fence.sh clear-verify --container $CTR --fence-php $FENCE_PHP \
  --confirm-quiescent \
  --expect-old-container-id "1111111111111111111111111111111111111111111111111111111111111111" \
  --expect-new-container-id "$NEW_ID" \
  --reconcile-uncertain-effects="audit43 negatif old salah" 2>&1
[ $? -eq 125 ]; ck "clear restart old-id salah ditolak 125" $?
[ -f /var/lock/paylist-staging-fence.host ]; ck "fence host tetap kotor sesudah negatif" $?
/usr/local/bin/paylist-staging-fence.sh clear-verify --container $CTR --fence-php $FENCE_PHP \
  --confirm-quiescent --expect-old-container-id "$OLD_ID" --expect-new-container-id "$NEW_ID" \
  --reconcile-uncertain-effects="audit43 controlled restart: job stub sintetis leader-child exit125 terkandung supervisor, marker tidak tertulis, outbox/prov 0, log 918/919/920 logged hash tak berubah, klaim nonfixture 61 crc tak berubah, tidak ada efek uang/WA/email/antrean; container lama dihentikan+rename, baru clone config persis"
rc=$?; echo "clear-verify restart rc=$rc"
[ "$rc" -eq 0 ]; ck "clear-verify restart old/new persis + rekonsiliasi" $?
/usr/local/bin/paylist-staging-fence.sh status --container $CTR --fence-php $FENCE_PHP; ck "fence host+container bersih sesudah clear" $?
rm -f "$INTENT"
code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 http://127.0.0.1:3110/)
echo "smoke http=$code"; [ "$code" = "302" ]; ck "smoke sesudah clear 302" $?
OUT=$(/usr/local/bin/paylist-wg-cron.sh watchdog 2>&1); echo "$OUT"
echo "$OUT" | grep -q 'verified_quiescence=1'; ck "watchdog nyata jalan lagi sesudah restart+clear" $?
echo "HASIL CLEAR-RESTART: PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
