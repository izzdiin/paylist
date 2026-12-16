#!/bin/bash
# Audit73 — harness stub lokal orkestrasi deny-refresh.
# Membuktikan semantik orkestrator tanpa DB/jaringan: dua generasi
# segar berurutan, kegagalan sumber tanpa impor/bump, snapshot sampah,
# overlap flock, /run dibuat ulang, config mode longgar ditolak, dan
# deny-export-serve (stdout murni JSON, gagal tanpa keluaran, overlap).
# Bukti staging asli (DB/SSH/cron) dicatat terpisah di laporan audit73.
# Pemakaian: bash harness-a73-deny-refresh.sh [dir-berkas-deny]
set -u
DIR="${1:-$(cd "$(dirname "$0")" && pwd)}"
T="$(mktemp -d /tmp/a73-harness.XXXXXX)"
trap 'rm -rf "$T"' EXIT
PASS=0; FAIL=0
ok() { if [ "$1" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS $2"; else FAIL=$((FAIL+1)); echo "FAIL $2"; fi; }

mkdir -p "$T/bin" "$T/run"
cat > "$T/bin/ssh" <<'EOS'
#!/bin/bash
# Stub transport: mode dari berkas $STUB_DIR/mode
mode="$(cat "$STUB_DIR/mode" 2>/dev/null || echo ok)"
case "$mode" in
  fail) echo "stub: sumber tidak terjangkau" >&2; exit 255 ;;
  garbage) echo "bukan json"; exit 0 ;;
  *)
    n=0; [ -f "$STUB_DIR/counter" ] && n="$(cat "$STUB_DIR/counter")"
    n=$((n+1)); printf '%s' "$n" > "$STUB_DIR/counter"
    printf '{"source_billing":"v2new-staging","epoch":%d,"count":0,"digest":"x","totals":[],"hmac":"y"}\n' $((1700000000+n))
    ;;
esac
EOS
chmod +x "$T/bin/ssh"
printf 'ok' > "$T/mode"
printf 'kunci-stub' > "$T/pull.key"; chmod 600 "$T/pull.key"
printf 'hostkey-stub' > "$T/known_hosts"; chmod 600 "$T/known_hosts"
cat > "$T/import-stub.sh" <<'EOS'
#!/bin/bash
# Stub impor CAS: generation naik hanya bila epoch snapshot lebih baru.
epoch="$(grep -o '"epoch":[0-9]*' "$SNAPSHOT_PATH" | grep -o '[0-9]*')"
gen=0; cur=0
[ -f "$STUB_DIR/gen" ] && gen="$(cat "$STUB_DIR/gen")"
[ -f "$STUB_DIR/cur_epoch" ] && cur="$(cat "$STUB_DIR/cur_epoch")"
[ "$(stat -c %a "$SNAPSHOT_PATH")" = "600" ] || { echo "mode snapshot bukan 600" >&2; exit 2; }
if [ "$epoch" -le "$cur" ]; then echo "epoch tidak lebih baru" >&2; exit 2; fi
printf '%s' $((gen+1)) > "$STUB_DIR/gen"
printf '%s' "$epoch" > "$STUB_DIR/cur_epoch"
echo "IMPORT gen=$((gen+1)) epoch=$epoch"
EOS
chmod +x "$T/import-stub.sh"
cat > "$T/refresh.env" <<EOF
PROFILE=warganet
SOURCE_SSH_HOST=sumber-stub
SOURCE_SSH_USER=root
SOURCE_SSH_KEY=$T/pull.key
SOURCE_KNOWN_HOSTS=$T/known_hosts
RUN_DIR=$T/run
SNAPSHOT_PATH=$T/run/snap-warganet.json
IMPORT_CMD='STUB_DIR=$T $T/import-stub.sh'
STATUS_CMD='echo "DENY state=FRESH"; exit 0'
EOF
chmod 600 "$T/refresh.env"
export STUB_DIR="$T" PATH="$T/bin:$PATH"

bash "$DIR/deny-refresh.sh" "$T/refresh.env" >"$T/log1" 2>&1; rc=$?
[ "$rc" -eq 0 ] && [ "$(cat "$T/gen")" = "1" ]; ok $? "generasi segar 1 exit0 gen1"
bash "$DIR/deny-refresh.sh" "$T/refresh.env" >"$T/log2" 2>&1; rc=$?
[ "$rc" -eq 0 ] && [ "$(cat "$T/gen")" = "2" ]; ok $? "generasi segar 2 berurutan exit0 gen2"

printf 'fail' > "$T/mode"
bash "$DIR/deny-refresh.sh" "$T/refresh.env" >"$T/log3" 2>&1; rc=$?
[ "$rc" -eq 2 ] && [ "$(cat "$T/gen")" = "2" ] && grep -q 'stage=transport rc=255' "$T/log3"
ok $? "kegagalan sumber exit2 stage=transport tanpa impor/bump gen tetap2"

printf 'garbage' > "$T/mode"
bash "$DIR/deny-refresh.sh" "$T/refresh.env" >"$T/log4" 2>&1; rc=$?
[ "$rc" -eq 2 ] && [ "$(cat "$T/gen")" = "2" ]; ok $? "snapshot sampah exit2 tanpa impor"

printf 'ok' > "$T/mode"
( flock -x "$T/run/refresh-warganet.lock" sleep 3 ) &
sleep 1
bash "$DIR/deny-refresh.sh" "$T/refresh.env" >"$T/log5" 2>&1; rc=$?
[ "$rc" -eq 3 ] && grep -q 'SKIP overlap' "$T/log5" && [ "$(cat "$T/gen")" = "2" ]
ok $? "overlap exit3 SKIP tanpa ekspor/impor"
wait

rm -rf "$T/run"
bash "$DIR/deny-refresh.sh" "$T/refresh.env" status-only >"$T/log6" 2>&1; rc=$?
[ "$rc" -eq 0 ] && [ "$(stat -c %a "$T/run")" = "700" ]
ok $? "direktori runtime dibuat ulang mode700 sesudah dihapus (reboot)"

printf 'INTENT_FILE=%s/intent\n' "$T" >> "$T/refresh.env"
touch "$T/intent"
bash "$DIR/deny-refresh.sh" "$T/refresh.env" >"$T/log6b" 2>&1; rc=$?
[ "$rc" -eq 3 ] && grep -q 'SKIP intent' "$T/log6b" && [ "$(cat "$T/gen")" = "2" ]
ok $? "deploy-intent staging exit3 SKIP tanpa ekspor/impor"
rm -f "$T/intent"

chmod 644 "$T/refresh.env"
bash "$DIR/deny-refresh.sh" "$T/refresh.env" >"$T/log7" 2>&1; rc=$?
[ "$rc" -eq 2 ] && grep -q 'mode 600' "$T/log7"; ok $? "config mode644 ditolak exit2"
chmod 600 "$T/refresh.env"

# --- deny-export-serve ---
cat > "$T/export.env" <<EOF
RUN_DIR=$T/run
EXPORT_CMD='printf "{\\"epoch\\":1700000099}" > "\$SNAPSHOT_OUT"; echo log-ekspor'
EOF
chmod 600 "$T/export.env"
out="$(DENY_EXPORT_CONFIG="$T/export.env" bash "$DIR/deny-export-serve.sh" 2>"$T/log8")"; rc=$?
[ "$rc" -eq 0 ] && [ "$out" = '{"epoch":1700000099}' ]
ok $? "serve stdout murni JSON segar, log ke stderr"

cat > "$T/export.env" <<EOF
RUN_DIR=$T/run
EXPORT_CMD='echo ekspor-gagal >&2; exit 2'
EOF
chmod 600 "$T/export.env"
out="$(DENY_EXPORT_CONFIG="$T/export.env" bash "$DIR/deny-export-serve.sh" 2>"$T/log9")"; rc=$?
[ "$rc" -eq 2 ] && [ -z "$out" ]; ok $? "serve ekspor gagal exit2 stdout kosong"

cat > "$T/export.env" <<EOF
RUN_DIR=$T/run
EXPORT_CMD='printf "{\\"epoch\\":1}" > "\$SNAPSHOT_OUT"'
EOF
chmod 600 "$T/export.env"
( flock -x "$T/run/export.lock" sleep 3 ) &
sleep 1
out="$(DENY_EXPORT_CONFIG="$T/export.env" bash "$DIR/deny-export-serve.sh" 2>"$T/log10")"; rc=$?
[ "$rc" -eq 3 ] && [ -z "$out" ]; ok $? "serve overlap exit3 stdout kosong"
wait

echo "HASIL harness-stub PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
