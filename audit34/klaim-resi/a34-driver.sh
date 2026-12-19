#!/bin/bash
# a34-driver.sh — Audit34: orkestrasi uji klaim-resi di staging deV2.
# Dijalankan di VM; semua pekerjaan DB lewat docker exec di stbjkt.
# Tanpa produksi/merge/pilot/push, tanpa WA/email eksternal, tanpa
# putus-respons pasca-commit. Antrean 918/919/920 hanya dibaca.
# Keluaran: PASS/FAIL per butir + ringkasan. Keluar 0 bila semua PASS.
set -u
WS=~/workspace/pl28d-work/mvp-p1/audit34-klaim-resi
SSH=(ssh -o UserKnownHostsFile=$HOME/.ssh/known_hosts -o ConnectTimeout=15 -i $HOME/.ssh/muse_bridge -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname stbjkt.netter.my.id" root@stbjkt.netter.my.id)
PASS=0; FAIL=0; FAILED=""
ck() { # ck "nama" "output" "pola-yang-harus-ada"
  if echo "$2" | grep -q "$3"; then echo "PASS: $1"; PASS=$((PASS+1));
  else echo "FAIL: $1 (pola '$3' tidak ada di: $2)"; FAIL=$((FAIL+1)); FAILED="$FAILED $1"; fi
}
cknot() { # pola yang TIDAK boleh ada
  if echo "$2" | grep -q "$3"; then echo "FAIL: $1 (pola terlarang '$3' ada di: $2)"; FAIL=$((FAIL+1)); FAILED="$FAILED $1";
  else echo "PASS: $1"; PASS=$((PASS+1)); fi
}
run() { "${SSH[@]}" "docker exec deV2 php /tmp/a34-dev2.php $*" 2>&1; }
runbg() { # jalankan di latar container, tulis ke berkas host
  "${SSH[@]}" "docker exec deV2 php /tmp/a34-dev2.php $* > /tmp/$1 2>&1 &" 2>&1; }
D1=8888200100002001; D5=8888200500002005; D7=8888200700002007; D9=8888200900002009

echo "== 0. Salin harness ke container =="
scp -o UserKnownHostsFile=$HOME/.ssh/known_hosts -i $HOME/.ssh/muse_bridge -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname stbjkt.netter.my.id" "$WS/a34-dev2.php" root@stbjkt.netter.my.id:/tmp/a34-dev2.php
"${SSH[@]}" 'docker cp /tmp/a34-dev2.php deV2:/tmp/a34-dev2.php && docker exec deV2 php -l /tmp/a34-dev2.php'

echo "== 0b. Baseline state (pasca-deploy, pra-uji) =="
BASE=$(run state); echo "$BASE"
BASE_META=$(echo "$BASE" | grep '^meta '); BASE_SHA_M=$(echo "$BASE" | grep '^sha-match=')
ck "baseline SHA match = patch" "$BASE" "sha-match=c1773f30c56acb0ffb36e87ddf67add938c2cd1fe9a2ad34c415e5fdec269034"
ck "baseline SHA apply = live-mt" "$BASE" "sha-apply=372969e0fa8dce44d5593f24b3596d554c41b142d43b1ee890669e20af1808b3"
ck "baseline outbox = live-mt" "$BASE" "sha-outbox=ef6d60a22a8249a0e58569d71167d09ec77ec2d15314fc014caecc498c1bd335"
ck "baseline in.php = live-mt" "$BASE" "sha-in=0c0aa2e4537275a86d0217e65e8f363a6edf58c529eab0cf614e55c179c9e46c"
ck "baseline antrean 918 logged" "$BASE" "antrean id=918 status=logged applied_null=1"
ck "baseline antrean 919 logged" "$BASE" "antrean id=919 status=logged applied_null=1"
ck "baseline antrean 920 logged" "$BASE" "antrean id=920 status=logged applied_null=1"
ck "baseline fixture kosong" "$BASE" "fixture proforma A34%=0 log a34-%=0 pemasukan A34%=0"

echo "== 0c. Setup fixture =="
run setup

echo "== T1. Dedupe eksak receipt_ref lintas tagihan =="
O=$(run mklog K1 shopee $D1 a34-k1a); echo "$O"
LOGK1=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
ck "T1a log K1 matched" "$O" '"status":"matched"'
O=$(run apply-one "$LOGK1"); echo "$O"; ck "T1b apply K1 ok" "$O" '"applied":true'
O=$(run verify K1); echo "$O"
ck "T1c K1 PAID + pemasukan 1" "$O" "status=PAID.*pemasukan=1"
ck "T1d klaim K1 = 1, watch = 1" "$O" "claims=1 watch=1"
run mkfixture-same K2 K1
O=$(run mklog K2 shopee $D1 a34-k2a); echo "$O"
LOGK2=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
ck "T1e log K2 ditahan spent via receipt_ref" "$O" '"status":"logged".*"spent":true.*"spent_of":'$LOGK1'.*"via":"receipt_ref"'
O=$(run verify K2); echo "$O"
ck "T1f K2 tetap UNPAID + pemasukan 0" "$O" "status=UNPAID.*pemasukan=0"
ck "T1g klaim resi tetap 1 (milik log K1)" "$O" "claims=0"
O=$(run rematch-one "$LOGK2"); echo "$O"
ck "T1h rematch log spent ditolak" "$O" "struk sudah terpakai oleh log #$LOGK1"
O=$(run apply-one "$LOGK2"); echo "$O"
ck "T1i apply langsung log spent dilewati" "$O" "dilewati: log belum matched"
PK2=$(run verify K2 | python3 -c "import sys; print(sys.stdin.read().split('proforma=')[1].split()[0])")
O=$(run resolve-one "$LOGK2" "$PK2" 8888200200002002 gopay); echo "$O"
ck "T1j resolve resi-spent: cocok tapi pelunasan ditolak klaim" "$O" '"applied":false'
ck "T1k K2 tetap UNPAID sesudah resolve" "$(run verify K2)" "status=UNPAID.*pemasukan=0"

echo "== T2. Sidik 72 jam (GoPay, tanpa resi) + batas jendela =="
O=$(run mklog K3 gopay - a34-k3a); echo "$O"
LOGK3A=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
ck "T2a log K3a matched" "$O" '"status":"matched"'
run apply-one "$LOGK3A" >/dev/null
O=$(run mklog K3 gopay - a34-k3b); echo "$O"
LOGK3B=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
ck "T2b repost sidik sama ditahan spent" "$O" '"status":"logged".*"spent":true.*"spent_of":'$LOGK3A
ck "T2c K3 pemasukan tetap 1" "$(run verify K3)" "pemasukan=1"
run mkfixture-same K4 K3
LAMA=$(date -d '-4 days' '+%Y-%m-%d')
O=$(run mklog K4 gopay - a34-k4a "$LAMA"); echo "$O"
LOGK4=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
ck "T2d sidik sama di luar 72 jam dicocokkan normal" "$O" '"status":"matched"'
O=$(run apply-one "$LOGK4"); echo "$O"; ck "T2e apply K4 ok" "$O" '"applied":true'
ck "T2f K4 PAID + pemasukan 1" "$(run verify K4)" "status=PAID.*pemasukan=1"

echo "== T3. Watch lintas-jalur (manual gopay -> auto shopee ditahan dugaan) =="
run mkfixture-same K6 K5
O=$(run mklog K5 gopay - a34-k5a); echo "$O"
LOGK5=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
ck "T3a log K5 ambiguous (2 kandidat)" "$O" '"status":"ambiguous"'
PK5=$(run verify K5 | python3 -c "import sys; print(sys.stdin.read().split('proforma=')[1].split()[0])")
O=$(run force-one "$LOGK5" "$PK5" $D5 gopay); echo "$O"
ck "T3b force-match manual gopay lunas" "$O" '"applied":true'
ck "T3c K5 PAID + watch 1 + binding 1" "$(run verify K5)" "status=PAID.*watch=1 bindings=1"
O=$(run mklog K6 shopee $D5 a34-k6a); echo "$O"
LOGK6=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
ck "T3d struk auto digit sama ditahan dugaan (watch), bukan spent" "$O" '"status":"logged".*"suspected":true.*"via":"watch"'
O=$(run logof a34-k6a); echo "$O"
ck "T3e spent_of log K6 tetap NULL" "$O" '"spent_of_log_id":null'
ck "T3f catatan menyebut provider gopay" "$O" "provider gopay"
PK6=$(run verify K6 | python3 -c "import sys; print(sys.stdin.read().split('proforma=')[1].split()[0])")
O=$(run force-one "$LOGK6" "$PK6" $D5 shopeepay); echo "$O"
ck "T3g force-match digit sama ditolak watch" "$O" "ter-watch"
ck "T3h K6 tetap UNPAID" "$(run verify K6)" "status=UNPAID"
O=$(run force-one "$LOGK6" "$PK6" BANK-REF-7788 lainnya); echo "$O"
ck "T3i force-match bukti independen lunas" "$O" '"applied":true'
ck "T3j K6 PAID" "$(run verify K6)" "status=PAID.*pemasukan=1"

echo "== T4. Rollback (ikatan kalah -> tanpa efek) =="
run mkfixture-same H2 H1
O=$(run mklog H1 shopee 8888201300002013 a34-h1a); echo "$O"
LOGH1=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
ck "T4a log H1 ambiguous" "$O" '"status":"ambiguous"'
PKH1=$(run verify H1 | python3 -c "import sys; print(sys.stdin.read().split('proforma=')[1].split()[0])")
O=$(run force-one "$LOGH1" "$PKH1" $D5 shopeepay); echo "$O"
ck "T4b force-match bukti ter-klaim ditolak" "$O" "ter-klaim kanonis"
O=$(run logof a34-h1a); echo "$O"
ck "T4c log H1 tetap ambiguous + rc 0 (rollback)" "$O" '"match_status":"ambiguous".*"rematch_count":"0"'
ck "T4d H1 tetap UNPAID" "$(run verify H1)" "status=UNPAID"
run mkfixture-same K8 K3
PK8=$(run verify K8 | python3 -c "import sys; print(sys.stdin.read().split('proforma=')[1].split()[0])")
O=$(run resolve-one "$LOGK3B" "$PK8" $D5 shopeepay); echo "$O"
ck "T4e resolve bukti ter-klaim ditolak" "$O" "ter-klaim kanonis"
O=$(run logof a34-k3b); echo "$O"
ck "T4f log K3b tetap spent + rc 0 (rollback)" "$O" '"spent_of_log_id":"'$LOGK3A'".*"rematch_count":"0"'
ck "T4g K8 tetap UNPAID" "$(run verify K8)" "status=UNPAID"

echo "== T5. Idempotensi + retry =="
O=$(run mklog K7 shopee $D7 a34-k7a); echo "$O"
LOGK7=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
run apply-one "$LOGK7" >/dev/null
O=$(run apply-one "$LOGK7"); echo "$O"
ck "T5a apply kedua dilewati" "$O" "dilewati: sudah pernah diterapkan"
ck "T5b pemasukan K7 tetap 1" "$(run verify K7)" "pemasukan=1"
O=$(run claim-one "shopee:$D7" "$LOGK7"); echo "$O"; ck "T5c klaim ulang milik sendiri ok" "$O" '"ok":true'
O=$(run claim-one "shopee:$D7" "$LOGK7"); echo "$O"; ck "T5d klaim ulang kedua ok" "$O" '"ok":true'
O=$(run rematch-one "$LOGK7"); echo "$O"; ck "T5e rematch log ter-apply ditolak" "$O" "sudah diterapkan"

echo "== T6. Concurrency =="
O=$(run mklog K9 shopee $D9 a34-k9a); echo "$O"
LOGK9=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
ck "T6a log K9 matched" "$O" '"status":"matched"'
"${SSH[@]}" "docker exec deV2 php /tmp/a34-dev2.php apply-one $LOGK9 > /tmp/a34-c1.out 2>&1 & docker exec deV2 php /tmp/a34-dev2.php apply-one $LOGK9 > /tmp/a34-c2.out 2>&1 & wait; echo done" >/dev/null
sleep 2
C1=$("${SSH[@]}" 'cat /tmp/a34-c1.out'); C2=$("${SSH[@]}" 'cat /tmp/a34-c2.out'); echo "paralel-apply: [$C1] [$C2]"
NOK=$(echo "$C1 $C2" | grep -o '"applied":true' | wc -l)
if [ "$NOK" = "1" ]; then echo "PASS: T6b tepat satu apply menang"; PASS=$((PASS+1)); else echo "FAIL: T6b pemenang apply = $NOK (harap 1)"; FAIL=$((FAIL+1)); FAILED="$FAILED T6b"; fi
ck "T6c K9 pemasukan tepat 1" "$(run verify K9)" "pemasukan=1"
run mkfixture R1
O=$(run mklog R1 shopee 8888209999999999 a34-r1a); echo "$O"
LOGR1=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
"${SSH[@]}" "docker exec deV2 php /tmp/a34-dev2.php claim-one shopee:8888209999999999 $LOGK9 > /tmp/a34-cc1.out 2>&1 & docker exec deV2 php /tmp/a34-dev2.php claim-one shopee:8888209999999999 $LOGR1 > /tmp/a34-cc2.out 2>&1 & wait; echo done" >/dev/null
sleep 2
CC1=$("${SSH[@]}" 'cat /tmp/a34-cc1.out'); CC2=$("${SSH[@]}" 'cat /tmp/a34-cc2.out'); echo "paralel-klaim: [$CC1] [$CC2]"
NOK=$(echo "$CC1 $CC2" | grep -o '"ok":true' | wc -l)
if [ "$NOK" = "1" ]; then echo "PASS: T6d tepat satu klaim menang"; PASS=$((PASS+1)); else echo "FAIL: T6d pemenang klaim = $NOK (harap 1)"; FAIL=$((FAIL+1)); FAILED="$FAILED T6d"; fi
ck "T6e klaim resi sengketa tepat 1 baris" "$(run count-claims shopee:8888209999999999)" "count=1"

echo "== T7. Fail-closed (berkas klaim hilang) =="
O=$(run mklog H3 shopee 8888201500002015 a34-h3a); echo "$O"
LOGH3=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
ck "T7a log H3 matched" "$O" '"status":"matched"'
"${SSH[@]}" "docker exec deV2 php /tmp/a34-failclosed-probe.php $LOGH3 > /tmp/a34-t7.out 2>&1; echo probe-rc=\$?"
T7=$("${SSH[@]}" 'cat /tmp/a34-t7.out'); echo "$T7"
ck "T7b apply tanpa fungsi klaim ditolak fail-closed" "$T7" "lapisan klaim-resi tidak tersedia"
ck "T7c H3 tetap UNPAID sesudah penolakan" "$(run verify H3)" "status=UNPAID.*pemasukan=0"
O=$(run apply-one "$LOGH3"); echo "$O"; ck "T7d apply live normal lunas" "$O" '"applied":true'
ck "T7e H3 PAID" "$(run verify H3)" "status=PAID"

echo "== T8. Regresi perbaikan terbaru =="
O=$(run mklog F1 shopee 8888201200002012 a34-f1a); echo "$O"
LOGF1=$(echo "$O" | python3 -c "import sys,json; print(json.load(sys.stdin)['log_id'])")
ck "T8a log F1 matched" "$O" '"status":"matched"'
O=$(run rematch-one "$LOGF1"); echo "$O"
ck "T8b fix2: rematch matched-sama lunas via baca-ulang" "$O" "sudah matched ke tagihan yang sama"
ck "T8c F1 PAID" "$(run verify F1)" "status=PAID.*pemasukan=1"
ck "T8d klaim F1 = 1 (lapisan hidup di jalur rematch)" "$(run verify F1)" "claims=1 watch=1"
FIN=$(run state); echo "$FIN"
ck "T8e deny meta tak berubah" "$FIN" "$(echo "$BASE_META" | sed 's/meta //')"
ck "T8f1 SHA match tetap patch" "$FIN" "sha-match=c1773f30c56acb0ffb36e87ddf67add938c2cd1fe9a2ad34c415e5fdec269034"
ck "T8f2 SHA apply tetap live-mt" "$FIN" "sha-apply=372969e0fa8dce44d5593f24b3596d554c41b142d43b1ee890669e20af1808b3"
ck "T8f3 SHA outbox tetap live-mt" "$FIN" "sha-outbox=ef6d60a22a8249a0e58569d71167d09ec77ec2d15314fc014caecc498c1bd335"
ck "T8f4 SHA in.php tetap live-mt" "$FIN" "sha-in=0c0aa2e4537275a86d0217e65e8f363a6edf58c529eab0cf614e55c179c9e46c"
ck "T8g antrean 918/919/920 tetap logged" "$FIN" "antrean id=920 status=logged applied_null=1"
ck "T8h lock bebas" "$FIN" "lock-bebas=1"
O=$("${SSH[@]}" 'docker exec deV2 sha256sum /var/www/html/router/routeros_api.class.php /var/www/html/finance/delete_income.php /var/www/html/bayarQR/notify.php')
echo "$O"
ck "T8i routeros tak berubah" "$O" "95b12126974bc0035f284bc6e1bfe63a2c6f1a8f39916b08a448ceb816ed28fa"
ck "T8j delete_income tak berubah" "$O" "06298ef2b6ba8b9bc3524c6243eb5762c58c7a7a9c4db8208e20bade2d268ae0"
ck "T8k notify tak berubah" "$O" "f6cfd34eb1610fde4187833b3297f1fe0de8f2fdfc73567db9f7da68ca336b73"

echo "== 9. Cleanup =="
run cleanup
FIN2=$(run state); echo "$FIN2"
ck "cleanup fixture 0" "$FIN2" "fixture proforma A34%=0 log a34-%=0 pemasukan A34%=0"
ck "cleanup antrean tetap" "$FIN2" "antrean id=918 status=logged applied_null=1"
ck "cleanup lock bebas" "$FIN2" "lock-bebas=1"

echo "== RINGKASAN: PASS=$PASS FAIL=$FAIL =="
[ "$FAIL" -gt 0 ] && echo "GAGAL: $FAILED" && exit 1
echo "SEMUA PASS"
