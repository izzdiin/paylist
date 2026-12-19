#!/bin/bash
# Audit46 P1 — drive uji rollback alat deploy di staging (host).
# Fixture sintetis a46rb saja; tanpa produksi/pilot/capture/replay/
# kirim live. Env wajib: A46_CTR A46_DIR A46_PORT A46_BACKUP
# A46_WORK (dir host berisi alat diperbaiki + state-probe.php)
set -u
CTR="${A46_CTR:?}"; DIR="${A46_DIR:?}"; PORT="${A46_PORT:?}"
BACKUP="${A46_BACKUP:?}"; WORK="${A46_WORK:?}"
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
HOST_FENCE=/var/lock/paylist-staging-fence.host
TOOL=/usr/local/bin/paylist-staging-deploy.sh
FENCE_PHP="/var/www/html/$DIR/paylist_fence.php"
PASS=0; FAIL=0
ck(){ if [ "$2" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; fi; }
intent_on(){ printf 'drive-a46-rollback pid=%s started=%s\n' "$$" "$(date -Is)" > "$INTENT"; }
intent_off(){ rm -f "$INTENT"; }
fence_absent(){ [ ! -e "$HOST_FENCE" ] && docker exec "$CTR" php "$FENCE_PHP" status >/dev/null 2>&1; }
fence_dirty(){ [ -e "$HOST_FENCE" ]; }
wait_fence_absent(){ local i; for i in $(seq 1 45); do intent_on; fence_absent && return 0; sleep 2; done; return 1; }
clear_verify(){
  local CID; CID=$(docker inspect -f '{{.Id}}' "$CTR")
  intent_on
  /usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" \
    --fence-php "$FENCE_PHP" --confirm-quiescent --expect-container-id "$CID" \
    --reconcile-uncertain-effects="audit46 rollback fixture sintetis a46rb: hash berkas terverifikasi persis pra-deploy, tanpa efek uang/WA/email/router, antrean tidak disentuh"
  local rc=$?; intent_on; return $rc
}
manual_lock(){ # intent + flock + fence absen terverifikasi (retry)
  local i
  for i in $(seq 1 10); do
    wait_fence_absent || continue
    exec 9>"$LOCK"
    if flock -w 30 9; then
      if fence_absent; then echo "MANUAL-LOCK-OK fence absen"; return 0; fi
      flock -u 9; exec 9>&-
    else exec 9>&-; fi
    sleep 2
  done
  echo "MANUAL-LOCK-GAGAL"; return 1
}
manual_unlock(){ flock -u 9; exec 9>&-; intent_on; }
state_now(){ docker cp "$WORK/state-probe.php" "$CTR:/tmp/a46-state-probe.php" >/dev/null 2>&1; docker exec "$CTR" php /tmp/a46-state-probe.php; }
FILES="f1.php f2.php f3.php f4.php config.php sub/config.php"
sha_host(){ sha256sum "$1" | cut -d' ' -f1; }
sha_ctr(){ docker exec "$CTR" sha256sum "/var/www/html/$1" 2>/dev/null | cut -d' ' -f1; }
declare -A V1 V2
for f in $FILES; do V1[$f]=$(sha_host "$WORK/patch-v1/$f"); V2[$f]=$(sha_host "$WORK/patch-v2/$f"); done
hashes_eq(){ # $1=label $2=v1|v2|f1v2
  local ok=0 f want got
  for f in $FILES; do
    want="${V1[$f]}"; [ "$2" = v2 ] && want="${V2[$f]}"
    [ "$2" = f1v2 ] && [ "$f" = f1.php ] && want="${V2[$f]}"
    got=$(sha_ctr "$DIR/a46rb/$f")
    if [ "$got" != "$want" ]; then echo "  hash-beda $f got=$got want=$want"; ok=1; fi
  done
  ck "hash fixture persis $2 ($1)" $ok
}
mode_owner_ok(){
  local ok=0 f st
  for f in $FILES; do
    st=$(docker exec "$CTR" stat -c '%a %U:%G' "/var/www/html/$DIR/a46rb/$f" 2>/dev/null)
    [ "$st" = "644 www-data:www-data" ] || { echo "  mode/owner beda $f: $st"; ok=1; }
  done
  ck "mode/owner fixture 644 www-data ($1)" $ok
}
temps_absent(){
  local n
  n=$(docker exec "$CTR" sh -c "find /var/www/html/$DIR/a46rb -name '.*a35tmp' 2>/dev/null | wc -l; ls /tmp/a35-*.new /tmp/a35-*.rb 2>/dev/null | wc -l" | awk '{s+=$1} END {print s}')
  [ "$n" = 0 ]; ck "temp stage/rollback absen ($1) n=$n" $?
}
bak_assets_ok(){ # $1=label $2=jumlah berkas pertama (default 6)
  local ok=0 f n=0
  for f in $FILES; do
    n=$((n+1)); [ "$n" -le "${2:-6}" ] || break
    grep -qx "${V1[$f]}" <(sha256sum "$BACKUP"/*.bak-* 2>/dev/null | cut -d' ' -f1) \
      || { echo "  aset .bak basis hilang untuk $f"; ok=1; }
  done
  ck "aset .bak basis v1 dipertahankan di luar webroot ($1)" $ok
}
run_tool(){ # $1=label; sisanya argumen alat. Retry bila rc6 fence job lain.
  local label="$1"; shift
  local attempt rc
  for attempt in 1 2 3 4 5 6 7 8; do
    intent_off
    "$TOOL" --lock "$LOCK" --container "$CTR" --fence-php "$FENCE_PHP" \
      --backup-dir "$BACKUP" --bak-tag audit46 "$@" > "$WORK/last-tool.log" 2>&1
    rc=$?
    intent_on
    if { [ "$rc" -eq 6 ] || [ "$rc" -eq 3 ]; } && [ "$attempt" -lt 8 ]; then
      echo "RETRY $label: rc$rc lock/fence pekerjaan lain, tunggu tenang (attempt $attempt)"
      sleep 10; wait_fence_absent || true
      continue
    fi
    break
  done
  echo "--- alat $label rc=$rc ---"; cat "$WORK/last-tool.log"
  return $rc
}
rollback_lines_ok(){ # $1=label $2=jumlah diharapkan
  local n u
  n=$(grep -c 'rollback .*sha kembali basis = ya' "$WORK/last-tool.log" || true)
  u=$(grep 'rollback .*sha kembali basis = ya' "$WORK/last-tool.log" | sed 's/:.*//' | sort -u | wc -l)
  [ "$n" -eq "$2" ] && [ "$u" -eq "$2" ]
  ck "baris rollback unik $n/$2 ($1)" $?
}
expect_dirty_then_clear(){ # $1=label
  fence_dirty; ck "fence kotor dipertahankan sesudah gagal ($1)" $?
  [ ! -e "$INTENT" ] || intent_on
  clear_verify > "$WORK/last-clear.log" 2>&1; local rc=$?
  cat "$WORK/last-clear.log"
  [ "$rc" -eq 0 ]; ck "clear-verify isolasi+rekonsiliasi ($1)" $?
  wait_fence_absent; ck "fence absen sesudah clear ($1)" $?
}
state_eq(){ # $1=label
  local now; now=$(state_now)
  [ "$now" = "$STATE0" ]; ck "state pembayaran/antrean/log918 identik ($1)" $?
  if [ "$now" != "$STATE0" ]; then echo "STATE-AWAL:"; echo "$STATE0"; echo "STATE-KINI:"; echo "$now"; fi
}

echo "=== A46 rollback drive $CTR dir=$DIR port=$PORT $(date -Is) host=$(hostname) ==="
mkdir -p "$BACKUP"; chmod 700 "$BACKUP"
intent_on
wait_fence_absent; ck "fence awal absen" $?
STATE0=$(state_now); echo "$STATE0"
echo "$STATE0" | grep -c '"match_status":"logged"' >/dev/null
[ "$(echo "$STATE0" | grep -o '"match_status":"logged"' | wc -l)" -eq 3 ]; ck "log 918/919/920 logged 3/3 awal" $?
TOOL_SHA0=$(sha_host "$TOOL"); RUNLIB_SHA0=$(sha_host /usr/local/bin/paylist-run-lib.sh)
FENCE_SHA0=$(sha_ctr "$DIR/paylist_fence.php")
DBCFG_SHA0=$(sha_ctr "db_config.php")
echo "tool_awal=$TOOL_SHA0 runlib=$RUNLIB_SHA0 fence_php=$FENCE_SHA0 db_config_prefix=${DBCFG_SHA0:0:12}"
docker exec "$CTR" test ! -e "/var/www/html/$DIR/a46rb"; ck "fixture a46rb belum ada" $?

# --- Pasang alat diperbaiki (.bak luar webroot, intent+flock+fence) ---
manual_lock; ck "manual lock pasang alat" $?
if [ "$TOOL_SHA0" = "$(sha_host "$WORK/paylist-staging-deploy.sh")" ]; then
  echo "alat diperbaiki sudah terpasang (run sebelumnya); .bak orig tidak ditimpa"
  [ "$(sha_host "$BACKUP/paylist-staging-deploy.sh.bak-20261213-audit46-orig")" = "${A46_TOOL_OLD_SHA:?}" ]
  ck "backup .bak alat lama run pertama sha persis lama" $?
else
  if [ ! -f "$BACKUP/paylist-staging-deploy.sh.bak-20261213-audit46-orig" ]; then
    cp -a "$TOOL" "$BACKUP/paylist-staging-deploy.sh.bak-20261213-audit46-orig"
  fi
  [ "$(sha_host "$BACKUP/paylist-staging-deploy.sh.bak-20261213-audit46-orig")" = "${A46_TOOL_OLD_SHA:?}" ]
  ck "backup .bak alat lama di luar webroot sha persis lama" $?
  cp -a "$TOOL" "$BACKUP/paylist-staging-deploy.sh.bak-20261213-audit46-prev-${TOOL_SHA0:0:8}"
  install -m 755 -o root -g root "$WORK/paylist-staging-deploy.sh" /usr/local/bin/.paylist-staging-deploy.sh.a46tmp
  bash -n /usr/local/bin/.paylist-staging-deploy.sh.a46tmp; ck "bash -n alat baru" $?
  mv /usr/local/bin/.paylist-staging-deploy.sh.a46tmp "$TOOL"
fi
[ "$(sha_host "$TOOL")" = "$(sha_host "$WORK/paylist-staging-deploy.sh")" ]; ck "alat terpasang sha persis sumber diperbaiki" $?
docker exec "$CTR" mkdir -p "/var/www/html/$DIR/a46rb/sub"
docker exec "$CTR" chown www-data:www-data "/var/www/html/$DIR/a46rb" "/var/www/html/$DIR/a46rb/sub"
docker exec "$CTR" chmod 755 "/var/www/html/$DIR/a46rb" "/var/www/html/$DIR/a46rb/sub"
manual_unlock

# --- Spec ---
mk_spec(){ # $1=out $2=mode(install-v1|v2|v1back|mismatch|broken|f1v2|f1back|g-install)
  : > "$1"; local f safe
  case "$2" in
    g-install)
      for f in g1.php g2.php g3.php; do
        echo "$DIR/a46rb/$f||$(sha_host "$WORK/patch-v1/$f")|$WORK/patch-v1/$f|0" >> "$1"
      done;;
    f1v2) echo "$DIR/a46rb/f1.php|${V1[f1.php]}|${V2[f1.php]}|$WORK/patch-v2/f1.php|0" >> "$1";;
    f1back) echo "$DIR/a46rb/f1.php|${V2[f1.php]}|${V1[f1.php]}|$WORK/patch-v1/f1.php|0" >> "$1";;
    *)
      for f in $FILES; do
        safe=0; [ "$f" = config.php ] && safe=1
        case "$2" in
          install-v1) echo "$DIR/a46rb/$f||${V1[$f]}|$WORK/patch-v1/$f|$safe" >> "$1";;
          v2) echo "$DIR/a46rb/$f|${V1[$f]}|${V2[$f]}|$WORK/patch-v2/$f|$safe" >> "$1";;
          v1back) echo "$DIR/a46rb/$f|${V2[$f]}|${V1[$f]}|$WORK/patch-v1/$f|$safe" >> "$1";;
          mismatch)
            if [ "$f" = f2.php ]; then echo "$DIR/a46rb/$f|${V2[$f]}|${V2[$f]}|$WORK/patch-v2/$f|$safe" >> "$1";
            else echo "$DIR/a46rb/$f|${V1[$f]}|${V2[$f]}|$WORK/patch-v2/$f|$safe" >> "$1"; fi;;
          broken)
            if [ "$f" = f3.php ]; then echo "$DIR/a46rb/$f|${V1[$f]}|$(sha_host "$WORK/patch-broken/f3.php")|$WORK/patch-broken/f3.php|$safe" >> "$1";
            else echo "$DIR/a46rb/$f|${V1[$f]}|${V2[$f]}|$WORK/patch-v2/$f|$safe" >> "$1"; fi;;
        esac
      done;;
  esac
}
for s in install-v1 v2 v1back mismatch broken f1v2 f1back g-install; do mk_spec "$WORK/spec-$s.txt" "$s"; done
SMOKE_OK="http://127.0.0.1:$PORT/$DIR/a46rb/f1.php:200"

run_tool install-v1 --mode install-new --spec "$WORK/spec-install-v1.txt" --smoke-url "$SMOKE_OK"; rc=$?
[ "$rc" -eq 0 ]; ck "install-new fixture v1 rc0" $?
hashes_eq install-v1 v1; mode_owner_ok install-v1; temps_absent install-v1
wait_fence_absent; ck "fence absen sesudah install-new sukses (ack)" $?
state_eq install-v1

# Format smoke salah (pemicu insiden): ditolak sebelum tulisan/fence.
run_tool malformed --mode deploy --spec "$WORK/spec-v2.txt" --smoke-url "http://127.0.0.1:$PORT"; rc=$?
[ "$rc" -eq 2 ]; ck "smoke-url malformed rc2" $?
hashes_eq malformed v1; wait_fence_absent; ck "fence absen sesudah malformed" $?

for stage in backup stage preflight prerename postrename; do
  run_tool "inject-$stage" --mode deploy --spec "$WORK/spec-v2.txt" \
    --smoke-url "$SMOKE_OK" --inject-fail-at "$stage:3"; rc=$?
  [ "$rc" -eq 1 ]; ck "injeksi $stage:3 rc1" $?
  grep -q "ROLLBACK-OK" "$WORK/last-tool.log"; ck "ROLLBACK-OK injeksi $stage" $?
  if [ "$stage" = postrename ]; then rollback_lines_ok "inject-$stage" 3; else rollback_lines_ok "inject-$stage" 2; fi
  hashes_eq "inject-$stage" v1; mode_owner_ok "inject-$stage"; temps_absent "inject-$stage"
  bak_assets_ok "inject-$stage" 3
  expect_dirty_then_clear "inject-$stage"
  state_eq "inject-$stage"
done

run_tool inject-smoke --mode deploy --spec "$WORK/spec-v2.txt" \
  --smoke-url "$SMOKE_OK" --inject-fail-at smoke; rc=$?
[ "$rc" -eq 1 ]; ck "injeksi smoke rc1" $?
rollback_lines_ok inject-smoke 6
grep 'rollback .*sha kembali basis = ya' "$WORK/last-tool.log" | sed 's/.*rollback //;s/:.*//' > "$WORK/rb-order.txt"
printf '%s\n' "$DIR/a46rb/sub/config.php" "$DIR/a46rb/config.php" "$DIR/a46rb/f4.php" "$DIR/a46rb/f3.php" "$DIR/a46rb/f2.php" "$DIR/a46rb/f1.php" > "$WORK/rb-order-want.txt"
diff "$WORK/rb-order-want.txt" "$WORK/rb-order.txt" >/dev/null; ck "urutan rollback terbalik persis, f1 terakhir dipulihkan" $?
hashes_eq inject-smoke v1; mode_owner_ok inject-smoke; temps_absent inject-smoke; bak_assets_ok inject-smoke
fence_dirty; ck "fence kotor dipertahankan sesudah injeksi smoke" $?
# Deploy berikutnya ditolak selagi fence kotor (tanpa retry).
intent_off
"$TOOL" --lock "$LOCK" --container "$CTR" --fence-php "$FENCE_PHP" --backup-dir "$BACKUP" \
  --bak-tag audit46 --mode deploy --spec "$WORK/spec-v2.txt" --smoke-url "$SMOKE_OK" \
  > "$WORK/last-tool.log" 2>&1; rc=$?
intent_on; cat "$WORK/last-tool.log"
[ "$rc" -eq 6 ]; ck "deploy selagi fence kotor rc6 FENCE-REFUSED" $?
hashes_eq fence-refused v1
expect_dirty_then_clear inject-smoke
state_eq inject-smoke

run_tool smoke-wrong-code --mode deploy --spec "$WORK/spec-v2.txt" \
  --smoke-url "http://127.0.0.1:$PORT/$DIR/a46rb/f1.php:201"; rc=$?
[ "$rc" -eq 1 ]; ck "smoke kode salah nyata rc1" $?
rollback_lines_ok smoke-wrong-code 6; hashes_eq smoke-wrong-code v1
expect_dirty_then_clear smoke-wrong-code; state_eq smoke-wrong-code

run_tool broken-php --mode deploy --spec "$WORK/spec-broken.txt" --smoke-url "$SMOKE_OK"; rc=$?
[ "$rc" -eq 1 ]; ck "php -l gagal nyata f3 rc1" $?
grep -q "php -l www-data GAGAL" "$WORK/last-tool.log"; ck "gerbang php -l www-data menangkap sintaks rusak" $?
rollback_lines_ok broken-php 2; hashes_eq broken-php v1; temps_absent broken-php
expect_dirty_then_clear broken-php; state_eq broken-php

run_tool sha-mismatch --mode deploy --spec "$WORK/spec-mismatch.txt" --smoke-url "$SMOKE_OK"; rc=$?
[ "$rc" -eq 4 ]; ck "SHA mismatch fase A rc4" $?
hashes_eq sha-mismatch v1; wait_fence_absent; ck "fence ack-dibersihkan sesudah SHA mismatch tanpa tulisan" $?
state_eq sha-mismatch

# Lock busy: drive pegang flock, alat ditolak rc3.
intent_on; exec 9>"$LOCK"; flock -n 9; ck "drive memegang flock untuk uji lock-busy" $?
intent_off
"$TOOL" --lock "$LOCK" --container "$CTR" --fence-php "$FENCE_PHP" --backup-dir "$BACKUP" \
  --bak-tag audit46 --mode deploy --spec "$WORK/spec-v2.txt" --smoke-url "$SMOKE_OK" \
  > "$WORK/last-tool.log" 2>&1; rc=$?
cat "$WORK/last-tool.log"; flock -u 9; exec 9>&-; intent_on
[ "$rc" -eq 3 ]; ck "lock busy rc3" $?
hashes_eq lock-busy v1; wait_fence_absent; ck "fence absen sesudah lock busy" $?

# Already-patched parsial: pra-deploy f1=v2, sisanya v1.
run_tool f1-v2 --mode deploy --spec "$WORK/spec-f1v2.txt" --smoke-url "$SMOKE_OK"; rc=$?
[ "$rc" -eq 0 ]; ck "deploy f1 saja ke v2 rc0" $?
hashes_eq f1-v2 f1v2
run_tool partial-smoke --mode deploy --spec "$WORK/spec-v2.txt" \
  --smoke-url "$SMOKE_OK" --inject-fail-at smoke; rc=$?
[ "$rc" -eq 1 ]; ck "injeksi smoke parsial already-patched rc1" $?
rollback_lines_ok partial-smoke 5
hashes_eq partial-smoke f1v2
expect_dirty_then_clear partial-smoke
run_tool f1-back --mode deploy --spec "$WORK/spec-f1back.txt" --smoke-url "$SMOKE_OK"; rc=$?
[ "$rc" -eq 0 ]; ck "deploy f1 kembali v1 rc0" $?
hashes_eq f1-back v1; state_eq partial

# Install-new rollback: berkas baru dihapus kembali absen.
run_tool g-smoke-wrong --mode install-new --spec "$WORK/spec-g-install.txt" \
  --smoke-url "http://127.0.0.1:$PORT/$DIR/a46rb/f1.php:201"; rc=$?
[ "$rc" -eq 1 ]; ck "install-new smoke salah rc1" $?
n=$(grep -c 'berkas baru dihapus' "$WORK/last-tool.log" || true); [ "$n" -eq 3 ]
ck "rollback install-new menghapus 3 berkas baru n=$n" $?
ok=0; for f in g1.php g2.php g3.php; do docker exec "$CTR" test ! -e "/var/www/html/$DIR/a46rb/$f" || ok=1; done
ck "g1-g3 absen sesudah rollback install-new" $ok
expect_dirty_then_clear g-smoke-wrong
run_tool g-postrename --mode install-new --spec "$WORK/spec-g-install.txt" \
  --smoke-url "$SMOKE_OK" --inject-fail-at postrename:2; rc=$?
[ "$rc" -eq 1 ]; ck "install-new injeksi postrename:2 rc1" $?
ok=0; for f in g1.php g2.php g3.php; do docker exec "$CTR" test ! -e "/var/www/html/$DIR/a46rb/$f" || ok=1; done
ck "g1-g3 absen sesudah rollback postrename install-new" $ok
expect_dirty_then_clear g-postrename; state_eq install-new-rollback

# Aset rollback rusak: live tidak ditimpa aset tak terverifikasi,
# fence+aset dipertahankan, pemulihan manual terverifikasi, baru clear.
run_tool rollback-asset --mode deploy --spec "$WORK/spec-v2.txt" \
  --smoke-url "$SMOKE_OK" --inject-fail-at rollback-asset:3; rc=$?
[ "$rc" -eq 1 ]; ck "injeksi aset rollback rusak rc1" $?
grep -q "ROLLBACK-TIDAK-LENGKAP" "$WORK/last-tool.log"; ck "ROLLBACK-TIDAK-LENGKAP dilaporkan jujur" $?
grep -q "aset .bak sha != basis" "$WORK/last-tool.log"; ck "aset rusak ditolak sebelum menimpa live" $?
[ "$(sha_ctr "$DIR/a46rb/f3.php")" = "${V2[f3.php]}" ]; ck "f3 live tetap v2 (tidak ditimpa aset rusak, menunggu manual)" $?
ok=0; for f in f1.php f2.php f4.php config.php sub/config.php; do
  [ "$(sha_ctr "$DIR/a46rb/$f")" = "${V1[$f]}" ] || ok=1; done
ck "berkas lain kembali v1 pada rollback tak lengkap" $ok
fence_dirty; ck "fence dipertahankan pada rollback tak lengkap" $?
grep -rl "a46-injeksi-aset-rusak" "$BACKUP" >/dev/null; ck "aset rusak dipertahankan untuk forensik" $?
# Pemulihan manual f3 dari sumber v1 di bawah intent+flock, fence
# tetap kotor selama pemulihan; verifikasi hash+mode sebelum clear.
intent_on; exec 9>"$LOCK"; flock -w 30 9; ck "flock pemulihan manual f3" $?
docker cp "$WORK/patch-v1/f3.php" "$CTR:/tmp/a46-f3-recover.php" >/dev/null
docker exec "$CTR" sh -c 'cp /tmp/a46-f3-recover.php "$1" && chown www-data:www-data "$1" && chmod 644 "$1" && mv "$1" "$2" && rm -f /tmp/a46-f3-recover.php' _ \
  "/var/www/html/$DIR/a46rb/.f3.php.a35tmp" "/var/www/html/$DIR/a46rb/f3.php"
[ "$(sha_ctr "$DIR/a46rb/f3.php")" = "${V1[f3.php]}" ]; ck "f3 pulih manual hash persis v1" $?
fence_dirty; ck "fence masih kotor sebelum clear sesudah pemulihan manual" $?
flock -u 9; exec 9>&-; intent_on
expect_dirty_then_clear rollback-asset
hashes_eq rollback-asset-pulih v1; mode_owner_ok rollback-asset-pulih; state_eq rollback-asset

# Sukses penuh v2 lalu kembali v1; aset .bak tetap dipertahankan.
run_tool sukses-v2 --mode deploy --spec "$WORK/spec-v2.txt" --smoke-url "$SMOKE_OK"; rc=$?
[ "$rc" -eq 0 ]; ck "deploy sukses v2 rc0" $?
hashes_eq sukses-v2 v2; mode_owner_ok sukses-v2; bak_assets_ok sukses-v2
wait_fence_absent; ck "fence ack-dibersihkan sesudah sukses terverifikasi" $?
run_tool sukses-v1back --mode deploy --spec "$WORK/spec-v1back.txt" --smoke-url "$SMOKE_OK"; rc=$?
[ "$rc" -eq 0 ]; ck "deploy kembali v1 rc0" $?
hashes_eq sukses-v1back v1; state_eq sukses

# php -l www-data fixture + fence; bash -n alat.
ok=0; for f in $FILES; do
  docker exec -u www-data "$CTR" php -l "/var/www/html/$DIR/a46rb/$f" >/dev/null 2>&1 || ok=1
done
docker exec -u www-data "$CTR" php -l "$FENCE_PHP" >/dev/null 2>&1 || ok=1
ck "php -l www-data bersih fixture+fence" $ok
bash -n "$TOOL"; ck "bash -n alat terpasang bersih" $?
[ "$(sha_host /usr/local/bin/paylist-run-lib.sh)" = "$RUNLIB_SHA0" ]; ck "paylist-run-lib.sh tidak berubah" $?
[ "$(sha_ctr "$DIR/paylist_fence.php")" = "$FENCE_SHA0" ]; ck "paylist_fence.php tidak berubah" $?
[ "$(sha_ctr "db_config.php")" = "$DBCFG_SHA0" ]; ck "db_config.php hash tidak berubah (config persis)" $?
echo "tool_akhir=$(sha_host "$TOOL")"

# Bersihkan fixture di bawah intent+flock+fence absen.
manual_lock; ck "manual lock cleanup fixture" $?
docker exec "$CTR" rm -rf "/var/www/html/$DIR/a46rb"
docker exec "$CTR" rm -f /tmp/a46-state-probe.php
manual_unlock
docker exec "$CTR" test ! -e "/var/www/html/$DIR/a46rb"; ck "fixture a46rb dibersihkan" $?
ls "$BACKUP" | sed 's/^/aset-backup: /'
wait_fence_absent; ck "fence akhir absen" $?
state_eq akhir
code=$(curl -s -o /dev/null -w '%{http_code}' -L "http://127.0.0.1:$PORT/")
[ "$code" = 200 ]; ck "smoke root -L 200 akhir" $?
code=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/$DIR/paylist_fence.php")
[ "$code" = 403 ]; ck "fence web 403 akhir" $?
nj=$(docker ps --format '{{.Names}}' | grep -c '^paylist-job-' || true)
[ "$nj" -eq 0 ]; ck "tidak ada sisa job container n=$nj" $?
intent_off
echo "=== A46 rollback drive $CTR selesai PASS=$PASS FAIL=$FAIL $(date -Is) ==="
[ "$FAIL" -eq 0 ]
