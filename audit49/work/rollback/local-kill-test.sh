#!/bin/bash
# Uji lokal audit49: SIGKILL tiap tahap + recovery journal.
set -u
WORK="$(cd "$(dirname "$0")" && pwd)"
TOOL="$WORK/paylist-staging-deploy.sh"
ROOT="${1:-/tmp/a49-local}"
rm -rf "$ROOT"; mkdir -p "$ROOT/root/paylist/a49rb/sub" "$ROOT/backup" "$ROOT/journal"
OWNER="$(id -un):$(id -gn)"
PASS=0; FAIL=0
ck(){ if [ "$2" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS $1"; else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
FILES="f1.php f2.php f3.php f4.php config.php sub/config.php"
for f in $FILES; do cp "$WORK/patch-v1/$f" "$ROOT/root/paylist/a49rb/$f"; chmod 644 "$ROOT/root/paylist/a49rb/$f"; done
sha(){ sha256sum "$1" | cut -d' ' -f1; }
: > "$ROOT/spec-v2.txt"; : > "$ROOT/spec-v1back.txt"
for f in $FILES; do
  echo "paylist/a49rb/$f|$(sha "$WORK/patch-v1/$f")|$(sha "$WORK/patch-v2/$f")|$WORK/patch-v2/$f|0" >> "$ROOT/spec-v2.txt"
  echo "paylist/a49rb/$f|$(sha "$WORK/patch-v2/$f")|$(sha "$WORK/patch-v1/$f")|$WORK/patch-v1/$f|0" >> "$ROOT/spec-v1back.txt"
done
hashes(){ # $1=v1|v2
  local ok=0 f
  for f in $FILES; do
    [ "$(sha "$ROOT/root/paylist/a49rb/$f")" = "$(sha "$WORK/patch-$1/$f")" ] || { echo "  hash beda $f"; ok=1; }
  done
  return $ok
}
run(){ "$TOOL" --lock /tmp/a49-local.lock --local-root "$ROOT/root" --backup-dir "$ROOT/backup" \
  --journal-dir "$ROOT/journal" --bak-tag audit49 --owner "$OWNER" --allow-no-php --no-smoke "$@"; }
recover(){ "$TOOL" --lock /tmp/a49-local.lock --local-root "$ROOT/root" --backup-dir "$ROOT/backup" \
  --journal-dir "$ROOT/journal" --owner "$OWNER" --allow-no-php --no-smoke --recover-rollback; }

for stage in phasea begin backup:3 stage:3 preflight:3 prerename:3 postrename:3 smoke rollback-begin rollback-file:6 rollback-file:1 deploy-ok; do
  extra=""
  case "$stage" in rollback-*) extra="--inject-fail-at smoke";; esac
  echo "=== KILL $stage ==="
  run --mode deploy --spec "$ROOT/spec-v2.txt" $extra --inject-kill-at "$stage" > "$ROOT/last.log" 2>&1; rc=$?
  cat "$ROOT/last.log" | tail -n 6
  [ "$rc" -ge 128 ]; ck "SIGKILL rc=$rc tahap $stage" $?
  if [ "$stage" = phasea ]; then
    hashes v1; ck "hash v1 utuh kill phasea (belum ada tulisan)" $?
    recover > "$ROOT/rec.log" 2>&1; rc=$?; cat "$ROOT/rec.log"
    [ "$rc" -ne 0 ]; ck "recovery journal absen ditolak jujur rc=$rc" $?
    continue
  fi
  # deploy baru wajib ditolak journal non-terminal (kecuali deploy-ok terminal)
  if [ "$stage" != deploy-ok ]; then
    run --mode deploy --spec "$ROOT/spec-v2.txt" > "$ROOT/block.log" 2>&1; rc=$?
    [ "$rc" -eq 7 ]; ck "deploy baru ditolak RECOVERY-REQUIRED rc=$rc" $?
  fi
  recover > "$ROOT/rec.log" 2>&1; rc=$?; cat "$ROOT/rec.log"
  [ "$rc" -eq 0 ]; ck "recovery rc0 tahap $stage" $?
  if [ "$stage" = deploy-ok ]; then
    hashes v2; ck "hash v2 utuh recovery deploy-ok" $?
    run --mode deploy --spec "$ROOT/spec-v1back.txt" > "$ROOT/back.log" 2>&1; rc=$?
    [ "$rc" -eq 0 ]; ck "kembali v1 rc0" $?
  else
    hashes v1; ck "hash persis v1 sesudah recovery $stage" $?
  fi
  # recovery ulang idempoten
  recover > "$ROOT/rec2.log" 2>&1; rc=$?
  [ "$rc" -eq 0 ]; ck "recovery ulang idempoten rc0 $stage" $?
done

echo "=== torn journal line ==="
run --mode deploy --spec "$ROOT/spec-v2.txt" --inject-kill-at smoke > "$ROOT/last.log" 2>&1; rc=$?
[ "$rc" -ge 128 ]; ck "kill smoke untuk torn rc=$rc" $?
printf '{"phase":"RENAMED","idx":' >> "$ROOT/journal/journal-local.jsonl"
recover > "$ROOT/rec.log" 2>&1; rc=$?; cat "$ROOT/rec.log"
[ "$rc" -eq 0 ]; ck "recovery abaikan baris robek terakhir rc0" $?
hashes v1; ck "hash v1 sesudah torn recovery" $?

echo "=== sukses normal + journal terminal ==="
run --mode deploy --spec "$ROOT/spec-v2.txt" > "$ROOT/ok.log" 2>&1; rc=$?; tail -n 4 "$ROOT/ok.log"
[ "$rc" -eq 0 ]; ck "deploy sukses rc0" $?
hashes v2; ck "hash v2 deploy sukses" $?
grep -q '"phase": "DEPLOY_OK"' "$ROOT/journal/journal-local.jsonl"; ck "journal DEPLOY_OK" $?
run --mode deploy --spec "$ROOT/spec-v1back.txt" > "$ROOT/back.log" 2>&1; rc=$?
[ "$rc" -eq 0 ]; ck "deploy kembali v1 rc0 (journal terminal diarsipkan)" $?
ls "$ROOT/journal/" | grep -c archive || true
echo "LOCAL-PASS=$PASS LOCAL-FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
