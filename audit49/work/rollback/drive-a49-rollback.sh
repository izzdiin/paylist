#!/bin/bash
# Audit49 drive SIGKILL tiap tahap deploy/rollback di staging.
# Fixture sintetis a49rb saja. Env: A49_CTR A49_DIR A49_PORT
# A49_BACKUP A49_WORK A49_TOOL_OLD_SHA
set -u
CTR="${A49_CTR:?}"; DIR="${A49_DIR:?}"; PORT="${A49_PORT:?}"
BACKUP="${A49_BACKUP:?}"; WORK="${A49_WORK:?}"
LOCK=/var/lock/paylist-staging-singlewriter.lock
INTENT=/var/lock/paylist-staging-deploy-intent
HOST_FENCE=/var/lock/paylist-staging-fence.host
TOOL=/usr/local/bin/paylist-staging-deploy.sh
FENCE_PHP="/var/www/html/$DIR/paylist_fence.php"
JOURNAL="/var/lib/paylist-staging-deploy/journal-$CTR.jsonl"
PASS=0; FAIL=0
ck(){ if [ "$2" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; fi; }
intent_on(){ printf 'drive-a49-rollback pid=%s started=%s\n' "$$" "$(date -Is)" > "$INTENT"; }
intent_off(){ rm -f "$INTENT"; }
fence_absent(){ [ ! -e "$HOST_FENCE" ] && docker exec "$CTR" php "$FENCE_PHP" status >/dev/null 2>&1; }
wait_fence_absent(){ local i; for i in $(seq 1 60); do intent_on; fence_absent && return 0; sleep 2; done; return 1; }
clear_verify(){
  local CID; CID=$(docker inspect -f '{{.Id}}' "$CTR" </dev/null)
  intent_on
  /usr/local/bin/paylist-staging-fence.sh clear-verify --container "$CTR" \
    --fence-php "$FENCE_PHP" --confirm-quiescent --expect-container-id "$CID" \
    --reconcile-uncertain-effects="audit49 rollback fixture sintetis a49rb: SIGKILL tiap tahap, recovery journal hash terverifikasi persis pra-deploy, tanpa efek uang/WA/email/router, antrean tidak disentuh"
  local rc=$?; intent_on; return $rc
}
manual_lock(){
  local i
  for i in $(seq 1 10); do
    wait_fence_absent || continue
    exec 9>"$LOCK"
    if flock -w 30 9; then
      if fence_absent; then echo "MANUAL-LOCK-OK"; return 0; fi
      flock -u 9; exec 9>&-
    else exec 9>&-; fi
    sleep 2
  done
  return 1
}
manual_unlock(){ flock -u 9; exec 9>&-; intent_on; }
state_now(){ docker cp "$WORK/state-probe.php" "$CTR:/tmp/a49-state-probe.php" >/dev/null 2>&1; docker exec "$CTR" php /tmp/a49-state-probe.php </dev/null; }
FILES="f1.php f2.php f3.php f4.php config.php sub/config.php"
sha_host(){ sha256sum "$1" | cut -d' ' -f1; }
sha_ctr(){ docker exec "$CTR" sha256sum "/var/www/html/$1" </dev/null 2>/dev/null | cut -d' ' -f1; }
declare -A V1 V2
for f in $FILES; do V1[$f]=$(sha_host "$WORK/patch-v1/$f"); V2[$f]=$(sha_host "$WORK/patch-v2/$f"); done
hashes_eq(){ local ok=0 f want got
  for f in $FILES; do
    want="${V1[$f]}"; [ "$2" = v2 ] && want="${V2[$f]}"
    [ "$2" = f1v2 ] && [ "$f" = f1.php ] && want="${V2[$f]}"
    got=$(sha_ctr "$DIR/a49rb/$f")
    [ "$got" = "$want" ] || { echo "  hash-beda $f got=$got want=$want"; ok=1; }
  done
  ck "hash fixture persis $2 ($1)" $ok
}
mode_owner_ok(){ local ok=0 f st
  for f in $FILES; do
    st=$(docker exec "$CTR" stat -c '%a %U:%G' "/var/www/html/$DIR/a49rb/$f" </dev/null 2>/dev/null)
    [ "$st" = "644 www-data:www-data" ] || { echo "  mode/owner beda $f: $st"; ok=1; }
  done
  ck "mode/owner 644 www-data ($1)" $ok
}
temps_absent(){
  local n
  n=$(docker exec "$CTR" sh -c "find /var/www/html/$DIR/a49rb -name '.*a35tmp' 2>/dev/null | wc -l; ls /tmp/a35-*.new /tmp/a35-*.rb 2>/dev/null | wc -l" </dev/null | awk '{s+=$1} END {print s}')
  [ "$n" = 0 ]; ck "temp absen ($1) n=$n" $?
}
state_eq(){ local now; now=$(state_now)
  [ "$now" = "$STATE0" ]; ck "state pembayaran/antrean/log918 identik ($1)" $?
  if [ "$now" != "$STATE0" ]; then echo "AWAL: $STATE0"; echo "KINI: $now"; fi
}
run_tool(){ local label="$1"; shift; local attempt rc
  for attempt in 1 2 3 4 5 6 7 8; do
    intent_off
    "$TOOL" --lock "$LOCK" --container "$CTR" --fence-php "$FENCE_PHP" \
      --backup-dir "$BACKUP" --bak-tag audit49 "$@" > "$WORK/last-tool.log" 2>&1
    rc=$?; intent_on
    if { [ "$rc" -eq 6 ] || [ "$rc" -eq 3 ]; } && [ "$attempt" -lt 8 ]; then
      echo "RETRY $label rc$rc attempt $attempt"; sleep 10; wait_fence_absent || true; continue
    fi
    break
  done
  echo "--- alat $label rc=$rc ---"; cat "$WORK/last-tool.log"; return $rc
}
# tanpa retry: untuk kill/recovery/blocked (rc diharapkan persis)
run_tool_exact(){ local label="$1"; shift; intent_off
  "$TOOL" --lock "$LOCK" --container "$CTR" --fence-php "$FENCE_PHP" \
    --backup-dir "$BACKUP" --bak-tag audit49 "$@" > "$WORK/last-tool.log" 2>&1
  local rc=$?; intent_on
  echo "--- alat $label rc=$rc ---"; cat "$WORK/last-tool.log"; return $rc
}
expect_dirty_clear(){ local label="$1"
  [ -e "$HOST_FENCE" ]; ck "fence kotor dipertahankan ($label)" $?
  clear_verify > "$WORK/last-clear.log" 2>&1; local rc=$?
  cat "$WORK/last-clear.log"
  [ "$rc" -eq 0 ]; ck "clear-verify ($label)" $?
  wait_fence_absent; ck "fence absen sesudah clear ($label)" $?
}

echo "=== A49 rollback SIGKILL drive $CTR dir=$DIR port=$PORT $(date -Is) host=$(hostname) ==="
mkdir -p "$BACKUP"; chmod 700 "$BACKUP"
intent_on; wait_fence_absent; ck "fence awal absen" $?
STATE0=$(state_now); echo "$STATE0"
[ "$(echo "$STATE0" | grep -o '"match_status":"logged"' | wc -l)" -eq 3 ]; ck "log 918/919/920 logged 3/3 awal" $?
echo "$STATE0" > "$WORK/state-awal.txt"
TOOL_SHA0=$(sha_host "$TOOL"); RUNLIB_SHA0=$(sha_host /usr/local/bin/paylist-run-lib.sh)
FENCE_SHA0=$(sha_ctr "$DIR/paylist_fence.php"); DBCFG_SHA0=$(sha_ctr "db_config.php")
echo "tool_awal=$TOOL_SHA0 runlib=$RUNLIB_SHA0 fence_php=$FENCE_SHA0 db_config_prefix=${DBCFG_SHA0:0:12}"
docker exec "$CTR" test ! -e "/var/www/html/$DIR/a49rb" </dev/null; ck "fixture a49rb belum ada" $?

manual_lock; ck "manual lock pasang alat" $?
if [ "$TOOL_SHA0" = "$(sha_host "$WORK/paylist-staging-deploy.sh")" ]; then
  echo "alat audit49 sudah terpasang"
else
  [ -f "$BACKUP/paylist-staging-deploy.sh.bak-20261213-audit49-orig" ] || \
    cp -a "$TOOL" "$BACKUP/paylist-staging-deploy.sh.bak-20261213-audit49-orig"
  [ "$(sha_host "$BACKUP/paylist-staging-deploy.sh.bak-20261213-audit49-orig")" = "${A49_TOOL_OLD_SHA:?}" ]
  ck "backup .bak alat lama luar webroot sha persis lama" $?
  install -m 755 -o root -g root "$WORK/paylist-staging-deploy.sh" /usr/local/bin/.paylist-staging-deploy.sh.a49tmp
  bash -n /usr/local/bin/.paylist-staging-deploy.sh.a49tmp; ck "bash -n alat baru" $?
  mv /usr/local/bin/.paylist-staging-deploy.sh.a49tmp "$TOOL"
fi
[ "$(sha_host "$TOOL")" = "$(sha_host "$WORK/paylist-staging-deploy.sh")" ]; ck "alat terpasang sha persis sumber audit49" $?
stat -c '%a %U:%G %n' "$TOOL"
docker exec "$CTR" mkdir -p "/var/www/html/$DIR/a49rb/sub" </dev/null
docker exec "$CTR" chown www-data:www-data "/var/www/html/$DIR/a49rb" "/var/www/html/$DIR/a49rb/sub" </dev/null
docker exec "$CTR" chmod 755 "/var/www/html/$DIR/a49rb" "/var/www/html/$DIR/a49rb/sub" </dev/null
manual_unlock

mk_spec(){ : > "$1"; local f safe
  case "$2" in
    g-install) for f in g1.php g2.php g3.php; do
      echo "$DIR/a49rb/$f||$(sha_host "$WORK/patch-v1/$f")|$WORK/patch-v1/$f|0" >> "$1"; done;;
    f1v2) echo "$DIR/a49rb/f1.php|${V1[f1.php]}|${V2[f1.php]}|$WORK/patch-v2/f1.php|0" >> "$1";;
    *) for f in $FILES; do safe=0; [ "$f" = config.php ] && safe=1
      case "$2" in
        install-v1) echo "$DIR/a49rb/$f||${V1[$f]}|$WORK/patch-v1/$f|$safe" >> "$1";;
        v2) echo "$DIR/a49rb/$f|${V1[$f]}|${V2[$f]}|$WORK/patch-v2/$f|$safe" >> "$1";;
        v1back) echo "$DIR/a49rb/$f|${V2[$f]}|${V1[$f]}|$WORK/patch-v1/$f|$safe" >> "$1";;
      esac; done;;
  esac
}
for s in install-v1 v2 v1back f1v2 g-install; do mk_spec "$WORK/spec-$s.txt" "$s"; done
SMOKE_OK="http://127.0.0.1:$PORT/$DIR/a49rb/f1.php:200"

run_tool install-v1 --mode install-new --spec "$WORK/spec-install-v1.txt" --smoke-url "$SMOKE_OK"; rc=$?
[ "$rc" -eq 0 ]; ck "install-new fixture v1 rc0" $?
hashes_eq install-v1 v1; mode_owner_ok install-v1; temps_absent install-v1
wait_fence_absent; ck "fence absen install sukses (ack)" $?
grep -q '"phase": "DEPLOY_OK"' "$JOURNAL"; ck "journal DEPLOY_OK install" $?
state_eq install-v1

for stage in phasea begin backup:3 stage:3 preflight:3 prerename:3 postrename:3 smoke rollback-begin rollback-file:6 rollback-file:1 deploy-ok; do
  extra=""; case "$stage" in rollback-*) extra="--inject-fail-at smoke";; esac
  echo "=== KILL $stage ==="
  run_tool_exact "kill-$stage" --mode deploy --spec "$WORK/spec-v2.txt" --smoke-url "$SMOKE_OK" $extra --inject-kill-at "$stage"; rc=$?
  [ "$rc" -ge 128 ]; ck "SIGKILL rc=$rc tahap $stage" $?
  [ -e "$HOST_FENCE" ]; ck "fence kotor sesudah SIGKILL $stage (retensi)" $?
  if [ "$stage" = phasea ]; then
    hashes_eq kill-phasea v1
    run_tool_exact recover-phasea --recover-rollback; rc=$?
    [ "$rc" -ne 0 ]; ck "recovery journal terminal/absen ditolak jujur rc=$rc phasea" $?
    expect_dirty_clear kill-phasea; state_eq kill-phasea; continue
  fi
  [ -s "$JOURNAL" ]; ck "journal durable ada $stage" $?
  tail -n 2 "$JOURNAL"
  if [ "$stage" != deploy-ok ]; then
    run_tool_exact "blocked-$stage" --mode deploy --spec "$WORK/spec-v2.txt" --smoke-url "$SMOKE_OK"; rc=$?
    [ "$rc" -eq 7 ]; ck "deploy baru ditolak RECOVERY-REQUIRED rc=$rc $stage" $?
  fi
  run_tool_exact "recover-$stage" --recover-rollback; rc=$?
  [ "$rc" -eq 0 ]; ck "recovery rc0 $stage" $?
  [ -e "$HOST_FENCE" ]; ck "fence DIPERTAHANKAN sesudah recovery $stage" $?
  if [ "$stage" = deploy-ok ]; then
    hashes_eq recover-deploy-ok v2; mode_owner_ok recover-deploy-ok
    expect_dirty_clear kill-deploy-ok
    run_tool v1back --mode deploy --spec "$WORK/spec-v1back.txt" --smoke-url "$SMOKE_OK"; rc=$?
    [ "$rc" -eq 0 ]; ck "kembali v1 sesudah deploy-ok rc0" $?
    hashes_eq v1back v1
  else
    hashes_eq "recover-$stage" v1; mode_owner_ok "recover-$stage"; temps_absent "recover-$stage"
    expect_dirty_clear "kill-$stage"
  fi
  state_eq "kill-$stage"
done

echo "=== install-new SIGKILL postrename:2 ==="
run_tool_exact kill-g --mode install-new --spec "$WORK/spec-g-install.txt" --smoke-url "$SMOKE_OK" --inject-kill-at postrename:2; rc=$?
[ "$rc" -ge 128 ]; ck "SIGKILL install-new rc=$rc" $?
run_tool_exact recover-g --recover-rollback; rc=$?
[ "$rc" -eq 0 ]; ck "recovery install-new rc0" $?
g_absent=0; for f in g1.php g2.php g3.php; do
  docker exec "$CTR" test ! -e "/var/www/html/$DIR/a49rb/$f" </dev/null || g_absent=1
done
ck "berkas install-new kembali absen semua" $g_absent
expect_dirty_clear kill-g; state_eq kill-g

echo "=== already-patched parsial SIGKILL smoke ==="
run_tool f1-v2 --mode deploy --spec "$WORK/spec-f1v2.txt" --smoke-url "$SMOKE_OK"; rc=$?
[ "$rc" -eq 0 ]; ck "deploy f1 v2 rc0" $?
hashes_eq f1-v2 f1v2
run_tool_exact kill-partial --mode deploy --spec "$WORK/spec-v2.txt" --smoke-url "$SMOKE_OK" --inject-kill-at smoke; rc=$?
[ "$rc" -ge 128 ]; ck "SIGKILL parsial rc=$rc" $?
run_tool_exact recover-partial --recover-rollback; rc=$?
[ "$rc" -eq 0 ]; ck "recovery parsial rc0" $?
hashes_eq recover-partial f1v2; mode_owner_ok recover-partial
expect_dirty_clear kill-partial; state_eq kill-partial
# kembalikan f1 ke v1 untuk cleanup konsisten
echo "$DIR/a49rb/f1.php|${V2[f1.php]}|${V1[f1.php]}|$WORK/patch-v1/f1.php|0" > "$WORK/spec-f1back.txt"
run_tool f1-back2 --mode deploy --spec "$WORK/spec-f1back.txt" --smoke-url "$SMOKE_OK"; rc=$?
[ "$rc" -eq 0 ]; ck "f1 kembali v1 rc0" $?
hashes_eq f1-back2 v1

echo "=== php -l www-data fixture+fence ==="
lint_ok=0
for f in $FILES; do
  docker exec -u www-data "$CTR" php -l "/var/www/html/$DIR/a49rb/$f" </dev/null | grep -q 'No syntax errors' || lint_ok=1
done
docker exec -u www-data "$CTR" php -l "$FENCE_PHP" </dev/null | grep -q 'No syntax errors' || lint_ok=1
ck "php -l www-data bersih" $lint_ok
bash -n "$TOOL"; ck "bash -n alat akhir" $?
[ "$(sha_host /usr/local/bin/paylist-run-lib.sh)" = "$RUNLIB_SHA0" ]; ck "run-lib tidak berubah" $?
[ "$(sha_ctr "$DIR/paylist_fence.php")" = "$FENCE_SHA0" ]; ck "fence php tidak berubah" $?
[ "$(sha_ctr db_config.php)" = "$DBCFG_SHA0" ]; ck "db_config tidak berubah" $?
ls -la "$JOURNAL"* 2>/dev/null | head -n 20
echo "aset .bak di backup: $(ls "$BACKUP"/*.bak-* 2>/dev/null | wc -l) berkas (dipertahankan)"

echo "=== cleanup fixture ==="
manual_lock; ck "manual lock cleanup" $?
docker exec "$CTR" rm -rf "/var/www/html/$DIR/a49rb" </dev/null
docker exec "$CTR" test ! -e "/var/www/html/$DIR/a49rb" </dev/null; ck "fixture a49rb dibersihkan" $?
manual_unlock
wait_fence_absent; ck "fence absen akhir" $?
curl -s -m 5 -o /dev/null -w "root$PORT %{http_code}\n" "http://127.0.0.1:$PORT/"
state_eq akhir
echo "DRIVE-PASS=$PASS DRIVE-FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
