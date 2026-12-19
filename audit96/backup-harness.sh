#!/bin/bash
# Audit96-B harness iso LOKAL (VM, mktemp) — kontrak penyelesaian backup.
# Bagian R: reproduksi kedua FI re-audit audit95 pada kode LAMA
# (../audit95-work, read-only) untuk membuktikan gap sebelum koreksi.
# Bagian T: publisher terkoreksi + validator konsumen dengan mock rclone
# lokal. TIDAK menyentuh standby/produksi/sync/cron; rclone nyata NOT RUN.
# Mock copyto TIDAK immutable (menimpa) dan tidak punya delete.
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
PUB="$HERE/backup-publish.sh"
VAL="$HERE/backup-validate.sh"
OLD_DIR="${OLD_AUDIT95_DIR:-$HERE/../audit95-work}"
PASS=0; FAIL=0
ck() { if [ "$2" -eq 0 ]; then echo "PASS $1"; PASS=$((PASS+1));
       else echo "FAIL $1"; FAIL=$((FAIL+1)); fi; }

ROOT=$(mktemp -d /tmp/a96b-backup.XXXXXX)
trap 'rm -rf "$ROOT"' EXIT
export MOCK_REMOTE_ROOT="$ROOT/remote"
export MOCK_LOG="$ROOT/mock.log"; : > "$MOCK_LOG"
REMOTE="mockremote:2026-12-19"
RDIR="$MOCK_REMOTE_ROOT/2026-12-19"
mkdir -p "$RDIR"
echo "iso_root=$ROOT"

make_dump() { # $1=path $2=label
  { echo "-- synthetic dump $2"
    for i in $(seq 1 39); do echo "CREATE TABLE t$i (id INT);"; done
    echo "INSERT INTO t1 VALUES (918),(919),(920);"
    echo "-- Dump completed"; } | gzip > "$1"
}
make_base() { printf 'tables=39\npaylist_log_max=4307\nlabel=%s\n' "$2" > "$1"; }
cat > "$ROOT/rclone" <<EOF
#!/bin/bash
exec python3 "$HERE/mock-rclone.py" "\$@"
EOF
chmod +x "$ROOT/rclone"
cat > "$ROOT/rclone-old" <<EOF
#!/bin/bash
exec python3 "$OLD_DIR/mock-rclone.py" "\$@"
EOF
chmod +x "$ROOT/rclone-old"

run_pub() { # $1=stage $2=dump $3=base [VAR=val ...]
  local stage="$1" dump="$2" base="$3"; shift 3
  env RCLONE_BIN="$ROOT/rclone" "$@" bash "$PUB" "$stage" "$dump" "$base" "$REMOTE"
}
run_old() { # $1=stage $2=dump $3=base $4=remote_root [VAR=val ...]
  local stage="$1" dump="$2" base="$3" rroot="$4"; shift 4
  env RCLONE_BIN="$ROOT/rclone-old" MOCK_REMOTE_ROOT="$rroot" \
    MOCK_LOG="$ROOT/mock-old.log" "$@" \
    bash "$OLD_DIR/backup-publish.sh" "$stage" "$dump" "$base" "$REMOTE"
}
run_val() { bash "$VAL" "$1" "$2"; }
count_complete() { ls "$1" 2>/dev/null | grep -c '\.complete$' || true; }
new_case() { # $1=nama -> echo dir kasus (stage+dump.part+base.part)
  local d="$ROOT/$1"; mkdir -p "$d/stage"
  make_dump "$d/dump.part" "$1"; make_base "$d/base.part" "$1"
  echo "$d"
}

# arsip lama penanda lestari di remote (utuh sesudah SEMUA uji)
OLD="$RDIR/mariadb-warganet-20261218-043000-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.sql.gz"
make_dump "$OLD" lama
printf 'format=1\narchive=%s\nsha256=%s\nbaseline=%s\nbaseline_sha256=%s\npublished_ts=20261218-043000\n' \
  "$(basename "$OLD")" "$(sha256sum "$OLD" | cut -d' ' -f1)" \
  "mariadb-warganet-20261218-043000-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.baseline.txt" \
  "$(printf 'tables=39\n' | sha256sum | cut -d' ' -f1)" > "$OLD.complete"
printf 'tables=39\n' > "$RDIR/mariadb-warganet-20261218-043000-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.baseline.txt"
printf '%s  %s\n' "$(sha256sum "$OLD" | cut -d' ' -f1)" "$(basename "$OLD")" > "$OLD.sha256"
OLD_SHA=$(sha256sum "$OLD" | cut -d' ' -f1)
old_intact() { [ "$(sha256sum "$OLD" | cut -d' ' -f1)" = "$OLD_SHA" ] \
               && [ -f "$OLD.complete" ]; }

echo "=== R: reproduksi FI pada kode lama audit95 ==="
if [ -f "$OLD_DIR/backup-publish.sh" ] && [ -f "$OLD_DIR/mock-rclone.py" ]; then
  # R1 MOCK_FAIL_LSF=1 pada kode lama: rc=1 tapi 1 .complete lokal.
  D=$(new_case r1); mkdir -p "$ROOT/r1-remote/2026-12-19"; : > "$ROOT/mock-old.log"
  OUT=$(run_old "$D/stage" "$D/dump.part" "$D/base.part" "$ROOT/r1-remote" \
        MOCK_FAIL_LSF=1 2>&1); RC=$?
  echo "$OUT"
  LC=$(count_complete "$D/stage"); RCNT=$(count_complete "$ROOT/r1-remote/2026-12-19")
  echo "R1 old-code rc=$RC local_complete=$LC remote_complete=$RCNT"
  [ $RC -ne 0 ] && [ "$LC" -eq 1 ] && [ "$RCNT" -eq 0 ]
  ck "R1 REPRO gap lama: lsf gagal rc!=0 tapi 1 .complete lokal, 0 remote" $?

  # R2 MOCK_CORRUPT_SUFFIX=.complete pada kode lama: rc=1 tapi 1 remote.
  D=$(new_case r2); mkdir -p "$ROOT/r2-remote/2026-12-19"; : > "$ROOT/mock-old.log"
  OUT=$(run_old "$D/stage" "$D/dump.part" "$D/base.part" "$ROOT/r2-remote" \
        MOCK_CORRUPT_SUFFIX=.complete 2>&1); RC=$?
  echo "$OUT"
  LC=$(count_complete "$D/stage"); RCNT=$(count_complete "$ROOT/r2-remote/2026-12-19")
  echo "R2 old-code rc=$RC local_complete=$LC remote_complete=$RCNT"
  [ $RC -ne 0 ] && [ "$LC" -eq 1 ] && [ "$RCNT" -eq 1 ]
  ck "R2 REPRO gap lama: marker korup rc!=0 tapi 1 .complete lokal + 1 remote" $?
else
  echo "SKIP R: kode lama audit95 tidak ditemukan di $OLD_DIR"
fi

echo "=== T: publisher terkoreksi + validator ==="
# T1 kontrol positif: publish + validate remote + validate stage.
D=$(new_case t1); : > "$MOCK_LOG"
OUT=$(run_pub "$D/stage" "$D/dump.part" "$D/base.part" 2>&1); RC=$?
echo "$OUT"
NAME1=$(echo "$OUT" | sed -n 's/^PUBLISHED \([^ ]*\).*/\1/p')
echo "T1 name=$NAME1"
VOUT=$(run_val "$RDIR" "$NAME1" 2>&1); VRC=$?; echo "$VOUT"
VOUT2=$(run_val "$D/stage" "$NAME1" 2>&1); VRC2=$?; echo "$VOUT2"
[ $RC -eq 0 ] && [ -n "$NAME1" ] \
  && [ -f "$RDIR/$NAME1" ] && [ -f "$RDIR/$NAME1.complete" ] \
  && [ -f "$D/stage/$NAME1.complete" ] \
  && [ ! -e "$D/stage/$NAME1.prepared" ] \
  && cmp -s "$RDIR/$NAME1" "$D/dump.part" \
  && [ $VRC -eq 0 ] && [ $VRC2 -eq 0 ]
ck "T1 positif publish+validate PASS, .complete lokal+remote, .prepared hilang" $?
ORD=$(grep '^copyto' "$MOCK_LOG" | grep -v 'verify' \
      | sed 's/.*-> mockremote:2026-12-19\///' | head -4 | tr '\n' ' ')
echo "T1 upload-order: $ORD"
echo "$ORD" | grep -q 'baseline.txt .*\.sha256 .*\.sql\.gz .*\.complete'
ck "T1b urutan sidecar -> arsip -> marker terakhir" $?

# T2 lsf gagal: nol .complete lokal+remote, .prepared tertinggal,
# validator menolak stage maupun remote untuk nama itu.
D=$(new_case t2); : > "$MOCK_LOG"
OUT=$(run_pub "$D/stage" "$D/dump.part" "$D/base.part" \
      FORCE_SUFFIX=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb FORCE_TS=20261219-050000 \
      MOCK_FAIL_LSF=1 2>&1); RC=$?
echo "$OUT"
N2="mariadb-warganet-20261219-050000-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.sql.gz"
LC=$(count_complete "$D/stage")
echo "T2 rc=$RC local_complete=$LC remote_complete_exists=$([ -e "$RDIR/$N2.complete" ] && echo 1 || echo 0)"
VOUT=$(run_val "$D/stage" "$N2" 2>&1); VRC=$?; echo "$VOUT"
[ $RC -ne 0 ] && [ "$LC" -eq 0 ] && [ ! -e "$RDIR/$N2.complete" ] \
  && [ ! -e "$RDIR/$N2" ] && [ -f "$D/stage/$N2.prepared" ] \
  && ! grep -q '^copyto' "$MOCK_LOG" && [ $VRC -ne 0 ]
ck "T2 lsf gagal: nol .complete lokal+remote, nol upload, validator tolak" $?

# T3 marker korup di remote: fail closed, orphan dilaporkan, tanpa
# hapus/retry otomatis (upload marker tepat 1x, berkas tetap ada),
# nol .complete lokal, validator menolak remote.
D=$(new_case t3); : > "$MOCK_LOG"
OUT=$(run_pub "$D/stage" "$D/dump.part" "$D/base.part" \
      FORCE_SUFFIX=cccccccccccccccccccccccccccccccc FORCE_TS=20261219-060000 \
      MOCK_CORRUPT_SUFFIX=.complete 2>&1); RC=$?
echo "$OUT"
N3="mariadb-warganet-20261219-060000-cccccccccccccccccccccccccccccccc.sql.gz"
LC=$(count_complete "$D/stage")
UP=$(grep -c "copyto .* -> mockremote:2026-12-19/$N3.complete" "$MOCK_LOG" || true)
echo "T3 rc=$RC local_complete=$LC remote_marker_uploads=$UP"
VOUT=$(run_val "$RDIR" "$N3" 2>&1); VRC=$?; echo "$VOUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'MARKER-CORRUPT' \
  && [ "$LC" -eq 0 ] && [ -f "$D/stage/$N3.prepared" ] \
  && [ -f "$RDIR/$N3.complete" ] && [ "$UP" -eq 1 ] && [ $VRC -ne 0 ]
ck "T3 marker korup remote: fail closed, orphan utuh tanpa hapus/retry, validator tolak" $?

# T4 readback marker gagal: MARKER-UNKNOWN, nol .complete lokal,
# orphan remote dilaporkan + dibiarkan, upload tepat 1x.
D=$(new_case t4); : > "$MOCK_LOG"
OUT=$(run_pub "$D/stage" "$D/dump.part" "$D/base.part" \
      FORCE_SUFFIX=dddddddddddddddddddddddddddddddd FORCE_TS=20261219-070000 \
      MOCK_FAIL_READBACK_SUFFIX=.complete 2>&1); RC=$?
echo "$OUT"
N4="mariadb-warganet-20261219-070000-dddddddddddddddddddddddddddddddd.sql.gz"
LC=$(count_complete "$D/stage")
UP=$(grep -c "copyto .* -> mockremote:2026-12-19/$N4.complete" "$MOCK_LOG" || true)
echo "T4 rc=$RC local_complete=$LC remote_marker_uploads=$UP"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'MARKER-UNKNOWN' \
  && [ "$LC" -eq 0 ] && [ -f "$RDIR/$N4.complete" ] && [ "$UP" -eq 1 ]
ck "T4 readback marker gagal: fail closed MARKER-UNKNOWN, nol .complete lokal" $?

# T5 readback marker tidak cocok (remote sebenarnya utuh): publisher
# tetap fail closed karena tidak terkonfirmasi; validator atas remote
# lulus — keputusan akhir tetap butuh konfirmasi publisher/owner.
D=$(new_case t5); : > "$MOCK_LOG"
OUT=$(run_pub "$D/stage" "$D/dump.part" "$D/base.part" \
      FORCE_SUFFIX=eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee FORCE_TS=20261219-080000 \
      MOCK_CORRUPT_READBACK_SUFFIX=.complete 2>&1); RC=$?
echo "$OUT"
N5="mariadb-warganet-20261219-080000-eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee.sql.gz"
LC=$(count_complete "$D/stage")
VOUT=$(run_val "$RDIR" "$N5" 2>&1); VRC=$?; echo "$VOUT"
echo "T5 rc=$RC local_complete=$LC validator_remote_rc=$VRC"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'MARKER-CORRUPT' \
  && [ "$LC" -eq 0 ] && [ $VRC -eq 0 ]
ck "T5 readback marker mismatch: publisher fail closed walau remote utuh" $?

# T6 upload marker gagal: MARKER-UNKNOWN, nol .complete lokal+remote.
D=$(new_case t6); : > "$MOCK_LOG"
OUT=$(run_pub "$D/stage" "$D/dump.part" "$D/base.part" \
      FORCE_SUFFIX=ffffffffffffffffffffffffffffffff FORCE_TS=20261219-090000 \
      MOCK_FAIL_COPYTO_SUFFIX=.complete 2>&1); RC=$?
echo "$OUT"
N6="mariadb-warganet-20261219-090000-ffffffffffffffffffffffffffffffff.sql.gz"
LC=$(count_complete "$D/stage")
echo "T6 rc=$RC local_complete=$LC"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'MARKER-UNKNOWN' \
  && [ "$LC" -eq 0 ] && [ ! -e "$RDIR/$N6.complete" ]
ck "T6 upload marker gagal: fail closed, nol .complete lokal+remote" $?

# T7 collision remote: abort sebelum upload, isi lama utuh, nol complete.
D=$(new_case t7); : > "$MOCK_LOG"
COLL="mariadb-warganet-20261219-100000-11111111111111111111111111111111.sql.gz"
make_dump "$RDIR/$COLL" preexisting
COLL_SHA=$(sha256sum "$RDIR/$COLL" | cut -d' ' -f1)
OUT=$(run_pub "$D/stage" "$D/dump.part" "$D/base.part" \
      FORCE_SUFFIX=11111111111111111111111111111111 FORCE_TS=20261219-100000 2>&1); RC=$?
echo "$OUT"
LC=$(count_complete "$D/stage")
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'collision remote' \
  && [ "$(sha256sum "$RDIR/$COLL" | cut -d' ' -f1)" = "$COLL_SHA" ] \
  && [ "$LC" -eq 0 ] && ! grep -q '^copyto' "$MOCK_LOG"
ck "T7 collision ditolak sebelum upload, nol .complete lokal" $?

# T8 checksum mismatch arsip remote: tanpa marker, validator tolak.
D=$(new_case t8)
OUT=$(run_pub "$D/stage" "$D/dump.part" "$D/base.part" \
      FORCE_SUFFIX=22222222222222222222222222222222 FORCE_TS=20261219-110000 \
      MOCK_CORRUPT_SUFFIX=22222222222222222222222222222222.sql.gz 2>&1); RC=$?
echo "$OUT"
N8="mariadb-warganet-20261219-110000-22222222222222222222222222222222.sql.gz"
LC=$(count_complete "$D/stage")
VOUT=$(run_val "$RDIR" "$N8" 2>&1); VRC=$?; echo "$VOUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'checksum mismatch' \
  && [ "$LC" -eq 0 ] && [ ! -e "$RDIR/$N8.complete" ] && [ $VRC -ne 0 ]
ck "T8 checksum mismatch: fail closed, nol .complete, validator tolak" $?

# T9 sidecar gagal: arsip tidak terupload, nol .complete.
D=$(new_case t9)
OUT=$(run_pub "$D/stage" "$D/dump.part" "$D/base.part" \
      FORCE_SUFFIX=33333333333333333333333333333333 FORCE_TS=20261219-120000 \
      MOCK_FAIL_COPYTO_MATCH=.baseline.txt 2>&1); RC=$?
echo "$OUT"
N9="mariadb-warganet-20261219-120000-33333333333333333333333333333333.sql.gz"
LC=$(count_complete "$D/stage")
[ $RC -ne 0 ] && [ "$LC" -eq 0 ] && [ ! -e "$RDIR/$N9" ] \
  && [ ! -e "$RDIR/$N9.complete" ]
ck "T9 sidecar gagal: arsip tidak terupload, nol .complete" $?

echo "=== V: validator negatif atas salinan set valid T1 ==="
BASE1="${NAME1%.sql.gz}.baseline.txt"
copy_set() { # $1=dir tujuan
  mkdir -p "$1"
  cp "$RDIR/$NAME1" "$RDIR/$NAME1.complete" "$RDIR/$NAME1.sha256" \
     "$RDIR/$BASE1" "$1/"
}
# V1 marker hilang
copy_set "$ROOT/v1"; rm "$ROOT/v1/$NAME1.complete"
OUT=$(run_val "$ROOT/v1" "$NAME1" 2>&1); RC=$?; echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'marker hilang'
ck "V1 validator tolak marker hilang" $?
# V2 marker korup (kunci tak dikenal)
copy_set "$ROOT/v2"; echo "extra=1" >> "$ROOT/v2/$NAME1.complete"
OUT=$(run_val "$ROOT/v2" "$NAME1" 2>&1); RC=$?; echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'marker korup'
ck "V2 validator tolak marker korup" $?
# V3 basename mismatch (set diganti nama, isi marker nama lama)
NAME3="${NAME1%????????????????????????????????}.sql.gz"
NAME3="mariadb-warganet-${NAME1:17:15}-99999999999999999999999999999999.sql.gz"
BASE3="${NAME3%.sql.gz}.baseline.txt"
mkdir -p "$ROOT/v3"
cp "$RDIR/$NAME1" "$ROOT/v3/$NAME3"
cp "$RDIR/$NAME1.complete" "$ROOT/v3/$NAME3.complete"
cp "$RDIR/$NAME1.sha256" "$ROOT/v3/$NAME3.sha256"
cp "$RDIR/$BASE1" "$ROOT/v3/$BASE3"
OUT=$(run_val "$ROOT/v3" "$NAME3" 2>&1); RC=$?; echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'basename mismatch'
ck "V3 validator tolak basename mismatch" $?
# V4 hash arsip mismatch
copy_set "$ROOT/v4"; printf 'x' >> "$ROOT/v4/$NAME1"
OUT=$(run_val "$ROOT/v4" "$NAME1" 2>&1); RC=$?; echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'hash mismatch arsip'
ck "V4 validator tolak hash arsip mismatch" $?
# V5 hash baseline mismatch
copy_set "$ROOT/v5"; printf 'x' >> "$ROOT/v5/$BASE1"
OUT=$(run_val "$ROOT/v5" "$NAME1" 2>&1); RC=$?; echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'hash mismatch baseline'
ck "V5 validator tolak hash baseline mismatch" $?
# V6 sidecar mismatch
copy_set "$ROOT/v6"
printf '%064d  %s\n' 0 "$NAME1" > "$ROOT/v6/$NAME1.sha256"
OUT=$(run_val "$ROOT/v6" "$NAME1" 2>&1); RC=$?; echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'sidecar sha256 mismatch'
ck "V6 validator tolak sidecar mismatch" $?
# V7 gzip rusak tapi hash marker+sidecar cocok dengan isi rusak
mkdir -p "$ROOT/v7"
printf 'ini bukan gzip\n' > "$ROOT/v7/$NAME1"
cp "$RDIR/$BASE1" "$ROOT/v7/$BASE1"
BSHA=$(sha256sum "$ROOT/v7/$BASE1" | cut -d' ' -f1)
ASHA=$(sha256sum "$ROOT/v7/$NAME1" | cut -d' ' -f1)
printf 'format=1\narchive=%s\nsha256=%s\nbaseline=%s\nbaseline_sha256=%s\npublished_ts=%s\n' \
  "$NAME1" "$ASHA" "$BASE1" "$BSHA" "${NAME1:17:15}" > "$ROOT/v7/$NAME1.complete"
printf '%s  %s\n' "$ASHA" "$NAME1" > "$ROOT/v7/$NAME1.sha256"
OUT=$(run_val "$ROOT/v7" "$NAME1" 2>&1); RC=$?; echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'gzip -t gagal'
ck "V7 validator tolak gzip rusak walau hash cocok" $?
# V8 hanya .prepared (tanpa .complete)
copy_set "$ROOT/v8"; mv "$ROOT/v8/$NAME1.complete" "$ROOT/v8/$NAME1.prepared"
OUT=$(run_val "$ROOT/v8" "$NAME1" 2>&1); RC=$?; echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'marker hilang'
ck "V8 validator tolak .prepared sebagai pengganti .complete" $?

echo "=== P: permission, snapshot immutable, flock, restore ==="
# P1 permission privat stage T1: dir 700, berkas 600, lock 600.
D1="$ROOT/t1"
P_STAGE=$(stat -c %a "$D1/stage")
P_ARC=$(stat -c %a "$D1/stage/$NAME1")
P_MARK=$(stat -c %a "$D1/stage/$NAME1.complete")
P_BASE=$(stat -c %a "$D1/stage/$BASE1")
P_SHA=$(stat -c %a "$D1/stage/$NAME1.sha256")
P_LOCK=$(stat -c %a "$D1/stage/publish.lock")
echo "P1 perms stage=$P_STAGE archive=$P_ARC marker=$P_MARK baseline=$P_BASE sha=$P_SHA lock=$P_LOCK"
[ "$P_STAGE" = 700 ] && [ "$P_ARC" = 600 ] && [ "$P_MARK" = 600 ] \
  && [ "$P_BASE" = 600 ] && [ "$P_SHA" = 600 ] && [ "$P_LOCK" = 600 ]
ck "P1 permission privat staging 700/600" $?

# P2 snapshot immutable: dump.part bersama dimutasi di tengah publish
# (copyto lambat); arsip remote harus isi snapshot awal, bukan mutasi.
D=$(new_case p2); cp "$D/dump.part" "$ROOT/p2-original.gz"
run_pub "$D/stage" "$D/dump.part" "$D/base.part" MOCK_SLEEP_COPYTO=0.3 \
  > "$ROOT/p2.log" 2>&1 & PID=$!
sleep 0.6
make_dump "$D/dump.part" MUTATED
wait $PID; RC=$?
cat "$ROOT/p2.log"
NP2=$(sed -n 's/^PUBLISHED \([^ ]*\).*/\1/p' "$ROOT/p2.log")
echo "P2 rc=$RC name=$NP2"
[ $RC -eq 0 ] && [ -n "$NP2" ] \
  && cmp -s "$RDIR/$NP2" "$ROOT/p2-original.gz" \
  && ! cmp -s "$RDIR/$NP2" "$D/dump.part" \
  && ! ls "$D/stage" | grep -q '\.part$'
ck "P2 snapshot per-run immutable: mutasi .part di tengah publish tidak masuk arsip" $?

# P3 flock: dua publisher paralel stage sama terserialisasi, nama unik.
D=$(new_case p3); D2=$(new_case p3b); : > "$MOCK_LOG"
run_pub "$D/stage" "$D/dump.part" "$D/base.part" MOCK_SLEEP_COPYTO=0.2 \
  > "$ROOT/p3a.log" 2>&1 & P1=$!
sleep 0.1
run_pub "$D/stage" "$D2/dump.part" "$D2/base.part" MOCK_SLEEP_COPYTO=0.2 \
  > "$ROOT/p3b.log" 2>&1 & P2=$!
wait $P1; RC1=$?; wait $P2; RC2=$?
cat "$ROOT/p3a.log" "$ROOT/p3b.log"
N1=$(sed -n 's/^PUBLISHED \([^ ]*\).*/\1/p' "$ROOT/p3a.log")
N2P=$(sed -n 's/^PUBLISHED \([^ ]*\).*/\1/p' "$ROOT/p3b.log")
python3 - "$MOCK_LOG" <<'PY'
import sys
lines=[l.strip() for l in open(sys.argv[1]) if l.strip()]
lsf=[i for i,l in enumerate(lines) if l.startswith("lsf ")]
marker=[i for i,l in enumerate(lines)
        if l.startswith("copyto ") and l.endswith(".complete")]
sys.exit(0 if len(lsf)>=2 and marker and lsf[1]>marker[0] else 1)
PY
SER=$?
echo "P3 names: $N1 / $N2P serialized=$([ $SER -eq 0 ] && echo yes || echo no)"
[ $RC1 -eq 0 ] && [ $RC2 -eq 0 ] && [ -n "$N1" ] && [ -n "$N2P" ] \
  && [ "$N1" != "$N2P" ] && [ $SER -eq 0 ] \
  && [ -f "$RDIR/$N1.complete" ] && [ -f "$RDIR/$N2P.complete" ]
ck "P3 dua publisher paralel terserialisasi flock eksklusif, nama unik" $?

# P4 restore iso sederhana dari arsip tervalidasi T1.
RESTORE="$ROOT/restore"; mkdir -p "$RESTORE"
cp "$RDIR/$NAME1" "$RDIR/$NAME1.complete" "$RDIR/$NAME1.sha256" \
   "$RDIR/$BASE1" "$RESTORE/"
OUT=$(run_val "$RESTORE" "$NAME1" 2>&1); RC=$?; echo "$OUT"
[ $RC -eq 0 ] && gzip -t "$RESTORE/$NAME1" \
  && zcat "$RESTORE/$NAME1" | grep -q 'Dump completed' \
  && [ "$(zcat "$RESTORE/$NAME1" | grep -c '^CREATE TABLE')" -eq 39 ] \
  && cmp -s <(zcat "$RESTORE/$NAME1") <(zcat "$ROOT/t1/dump.part")
ck "P4 restore iso arsip tervalidasi: validate+gzip+isi 39 tabel utuh" $?

old_intact
ck "P5 arsip lama lestari sesudah semua uji" $?

echo "remote listing akhir:"; ls "$RDIR" | sort
echo "TOTAL PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
