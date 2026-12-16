#!/bin/bash
# Audit74 — harness stub lokal orkestrasi deny-refresh.
# Membuktikan semantik orkestrator tanpa DB/jaringan: dua generasi
# segar berurutan, kegagalan sumber tanpa impor/bump, snapshot sampah,
# overlap flock, /run dibuat ulang, config mode longgar ditolak, dan
# deny-export-serve (stdout murni JSON, gagal tanpa keluaran, overlap).
# Bukti staging asli (DB/SSH/cron) dicatat terpisah di laporan audit73.
# Pemakaian: bash harness-a74-deny-refresh.sh [dir-berkas-deny]
set -u
DIR="${1:-$(cd "$(dirname "$0")" && pwd)}"
T="$(mktemp -d /tmp/a73-harness.XXXXXX)"
trap 'rm -rf "$T"' EXIT
PASS=0; FAIL=0
ok() { if [ "$1" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS $2"; else FAIL=$((FAIL+1)); echo "FAIL $2"; fi; }

mkdir -p "$T/bin" "$T/run" "$T/scripts"
# Layout deploy: skrip di direktori root 700 (workspace sumber bisa
# group-writable dan memang ditolak cek owner audit74).
cp "$DIR/deny-refresh.sh" "$DIR/deny-export-serve.sh" "$T/scripts/"
chmod 700 "$T/scripts" "$T/scripts/deny-refresh.sh" "$T/scripts/deny-export-serve.sh"
DIR="$T/scripts"
cat > "$T/bin/ssh" <<'EOS'
#!/bin/bash
# Stub transport: mode dari berkas $STUB_DIR/mode
mode="$(cat "$STUB_DIR/mode" 2>/dev/null || echo ok)"
case "$mode" in
  fail) echo "stub: sumber tidak terjangkau password=RAHASIA123 token=abcdef" >&2; exit 255 ;;
  sleep) sleep 15; echo '{"epoch":1}'; exit 0 ;;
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
echo "REFRESH profile=warganet ok=1 generation=$((gen+1)) epoch=$epoch"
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

# --- Audit74: status gagal sesudah impor committed bukan rollback ---
printf 'ok' > "$T/mode"
sed -i "s#^STATUS_CMD=.*#STATUS_CMD='echo DENY state=STALE; exit 2'#" "$T/refresh.env"
bash "$DIR/deny-refresh.sh" "$T/refresh.env" >"$T/log7b" 2>&1; rc=$?
gen_now="$(cat "$T/gen")"
[ "$rc" -eq 2 ] && grep -q "COMMITTED generation=$gen_now" "$T/log7b" && grep -q 'BUKAN rollback' "$T/log7b"
ok $? "status STALE sesudah impor exit2 menyebut generation committed $gen_now bukan rollback"
sed -i "s#^STATUS_CMD=.*#STATUS_CMD='echo \"DENY state=FRESH\"; exit 0'#" "$T/refresh.env"

# --- Audit74: secret stderr sumber teredaksi di log ---
printf 'fail' > "$T/mode"
bash "$DIR/deny-refresh.sh" "$T/refresh.env" >"$T/log7c" 2>&1; rc=$?
[ "$rc" -eq 2 ] && ! grep -q 'RAHASIA123' "$T/log7c" && grep -q 'redacted' "$T/log7c"
ok $? "secret di stderr sumber teredaksi, tidak masuk log"

# --- Audit74: owner config bukan root ditolak saat EUID=0 ---
if [ "$(id -u)" -eq 0 ] && id nobody >/dev/null 2>&1; then
  cp "$T/refresh.env" "$T/refresh-nobody.env"; chmod 600 "$T/refresh-nobody.env"
  chown nobody "$T/refresh-nobody.env" 2>/dev/null || chown nobody:nogroup "$T/refresh-nobody.env"
  bash "$DIR/deny-refresh.sh" "$T/refresh-nobody.env" status-only >"$T/log7d" 2>&1; rc=$?
  [ "$rc" -eq 2 ] && grep -q 'wajib milik root' "$T/log7d"
  ok $? "config milik bukan-root ditolak exit2 walau mode600"
else
  echo "SKIP owner bukan-root (harness bukan root/nobody tidak ada)"
fi

# --- Audit74: batas waktu TOTAL refresh (ssh menggantung) ---
printf 'sleep' > "$T/mode"
printf 'JOB_TIMEOUT=10\n' >> "$T/refresh.env"
gen_before="$(cat "$T/gen")"
start_s=$(date +%s)
bash "$DIR/deny-refresh.sh" "$T/refresh.env" >"$T/log7e" 2>&1; rc=$?
elapsed=$(( $(date +%s) - start_s ))
[ "$rc" -eq 2 ] && grep -q 'stage=job-timeout' "$T/log7e" && [ "$(cat "$T/gen")" = "$gen_before" ] && [ "$elapsed" -lt 15 ]
ok $? "timeout total refresh exit2 stage=job-timeout elapsed=${elapsed}s gen tetap"
sed -i '/^JOB_TIMEOUT=/d' "$T/refresh.env"
printf 'ok' > "$T/mode"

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

# --- Audit74 serve: secret teredaksi + timeout total ---
cat > "$T/export.env" <<EOF
RUN_DIR=$T/run
EXPORT_CMD='echo "gagal password=RAHASIA456" >&2; exit 2'
EOF
chmod 600 "$T/export.env"
out="$(DENY_EXPORT_CONFIG="$T/export.env" bash "$DIR/deny-export-serve.sh" 2>"$T/log11")"; rc=$?
[ "$rc" -eq 2 ] && [ -z "$out" ] && ! grep -q 'RAHASIA456' "$T/log11" && grep -q 'redacted' "$T/log11"
ok $? "serve secret stderr ekspor teredaksi stdout kosong"

cat > "$T/export.env" <<EOF
RUN_DIR=$T/run
JOB_TIMEOUT=10
EXPORT_CMD='sleep 15; printf "{\\"epoch\\":1}" > "\$SNAPSHOT_OUT"'
EOF
chmod 600 "$T/export.env"
start_s=$(date +%s)
out="$(DENY_EXPORT_CONFIG="$T/export.env" bash "$DIR/deny-export-serve.sh" 2>"$T/log12")"; rc=$?
elapsed=$(( $(date +%s) - start_s ))
[ "$rc" -eq 2 ] && [ -z "$out" ] && grep -q 'stage=job-timeout' "$T/log12" && [ "$elapsed" -lt 15 ]
ok $? "timeout total serve exit2 stage=job-timeout elapsed=${elapsed}s stdout kosong"

# --- Audit75: exit ambigu = unknown, verifikasi meta, tanpa retry buta ---
# Impor committed (meta gen+1, epoch snapshot) tetapi rc impor nonzero:
# log menyebut COMMITTED generation persis; operator membuktikan dari
# meta (berkas gen/cur_epoch stub = meta DB) bukan dari teks saja.
cat > "$T/import-commit-fail.sh" <<'EOS'
#!/bin/bash
epoch="$(grep -o '"epoch":[0-9]*' "$SNAPSHOT_PATH" | grep -o '[0-9]*')"
gen=0; [ -f "$STUB_DIR/gen" ] && gen="$(cat "$STUB_DIR/gen")"
printf '%s' $((gen+1)) > "$STUB_DIR/gen"
printf '%s' "$epoch" > "$STUB_DIR/cur_epoch"
echo "REFRESH profile=warganet ok=1 generation=$((gen+1))"
echo "status pasca-impor gagal" >&2
exit 2
EOS
chmod +x "$T/import-commit-fail.sh"
printf 'ok' > "$T/mode"
meta_gen_before="$(cat "$T/gen")"; meta_epoch_before="$(cat "$T/cur_epoch")"
sed -i "s#^IMPORT_CMD=.*#IMPORT_CMD='STUB_DIR=$T $T/import-commit-fail.sh'#" "$T/refresh.env"
bash "$DIR/deny-refresh.sh" "$T/refresh.env" >"$T/log13" 2>&1; rc=$?
snap_epoch="$(grep -o '"epoch":[0-9]*' "$T/run/snap-warganet.json" | grep -o '[0-9]*')"
[ "$(cat "$T/gen")" = "$((meta_gen_before+1))" ] && [ "$(cat "$T/cur_epoch")" = "$snap_epoch" ] \
  && [ "$snap_epoch" -gt "$meta_epoch_before" ] && grep -q "COMMITTED generation=$((meta_gen_before+1)) walau rc impor=2" "$T/log13"
ok $? "impor committed rc2: meta gen $meta_gen_before->$((meta_gen_before+1)) epoch=meta=snapshot, bukan rollback"

# Timeout SESUDAH impor committed: run tidak tahu generation, exit2
# stage=job-timeout; meta membuktikan committed; impor ulang berkas
# yang sama ditolak epoch CAS tanpa kenaikan generation (retry buta
# tidak menggandakan generation, tetapi tetap dilarang prosedural).
cat > "$T/import-commit-hang.sh" <<'EOS'
#!/bin/bash
epoch="$(grep -o '"epoch":[0-9]*' "$SNAPSHOT_PATH" | grep -o '[0-9]*')"
gen=0; [ -f "$STUB_DIR/gen" ] && gen="$(cat "$STUB_DIR/gen")"
printf '%s' $((gen+1)) > "$STUB_DIR/gen"
printf '%s' "$epoch" > "$STUB_DIR/cur_epoch"
sleep 15
echo "REFRESH generation=$((gen+1))"
EOS
chmod +x "$T/import-commit-hang.sh"
sed -i "s#^IMPORT_CMD=.*#IMPORT_CMD='STUB_DIR=$T $T/import-commit-hang.sh'#" "$T/refresh.env"
printf 'JOB_TIMEOUT=10\n' >> "$T/refresh.env"
meta_gen_before="$(cat "$T/gen")"
start_s=$(date +%s)
bash "$DIR/deny-refresh.sh" "$T/refresh.env" >"$T/log14" 2>&1; rc=$?
elapsed=$(( $(date +%s) - start_s ))
snap_epoch="$(grep -o '"epoch":[0-9]*' "$T/run/snap-warganet.json" | grep -o '[0-9]*')"
[ "$rc" -eq 2 ] && grep -q 'stage=job-timeout' "$T/log14" && grep -q 'TIDAK diketahui' "$T/log14" \
  && [ "$(cat "$T/gen")" = "$((meta_gen_before+1))" ] && [ "$(cat "$T/cur_epoch")" = "$snap_epoch" ] \
  && [ "$elapsed" -lt 15 ]
ok $? "timeout sesudah commit exit2 unknown elapsed=${elapsed}s, meta membuktikan gen $meta_gen_before->$((meta_gen_before+1)) epoch cocok"
sed -i '/^JOB_TIMEOUT=/d' "$T/refresh.env"
STUB_DIR="$T" SNAPSHOT_PATH="$T/run/snap-warganet.json" "$T/import-stub.sh" >"$T/log15" 2>&1; rc=$?
[ "$rc" -eq 2 ] && [ "$(cat "$T/gen")" = "$((meta_gen_before+1))" ]
ok $? "impor ulang snapshot sama sesudah committed ditolak epoch CAS, gen tidak naik lagi"

echo "HASIL harness-stub PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
