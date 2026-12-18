#!/bin/bash
# Audit95-A harness iso LOKAL (VM, mktemp) — publisher backup atomik
# no-clobber dengan mock rclone + remote direktori. TIDAK menyentuh
# standby/produksi/sync/cron. Mock copyto TIDAK immutable (menimpa),
# jadi no-clobber harus datang dari desain publisher sendiri.
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
PUB="$HERE/backup-publish.sh"
PASS=0; FAIL=0
ck() { if [ "$2" -eq 0 ]; then echo "PASS $1"; PASS=$((PASS+1));
       else echo "FAIL $1"; FAIL=$((FAIL+1)); fi; }

ROOT=$(mktemp -d /tmp/a95a-backup.XXXXXX)
trap 'rm -rf "$ROOT"' EXIT
export MOCK_REMOTE_ROOT="$ROOT/remote"
export MOCK_LOG="$ROOT/mock.log"; : > "$MOCK_LOG"
REMOTE="mockremote:2026-12-19"
RDIR="$MOCK_REMOTE_ROOT/2026-12-19"
mkdir -p "$RDIR"
echo "iso_root=$ROOT"

# dump sumber sintetis (tanpa data pelanggan)
make_dump() { # $1=path .part  $2=label
  { echo "-- synthetic dump $2"
    for i in $(seq 1 39); do echo "CREATE TABLE t$i (id INT);"; done
    echo "INSERT INTO t1 VALUES (918),(919),(920);"
    echo "-- Dump completed"; } | gzip > "$1"
}
make_base() { printf 'tables=39\npaylist_log_max=4307\nlabel=%s\n' "$2" > "$1"; }

run_pub() { # $1=stage $2=dump $3=base ; env injeksi diteruskan pemanggil
  RCLONE_BIN="python3 $HERE/mock-rclone.py" \
    bash "$PUB" "$1" "$2" "$3" "$REMOTE"
}
# RCLONE_BIN berisi spasi tidak bisa dieksekusi langsung publisher;
# pakai wrapper eksekutabel.
cat > "$ROOT/rclone" <<EOF
#!/bin/bash
exec python3 "$HERE/mock-rclone.py" "\$@"
EOF
chmod +x "$ROOT/rclone"
run_pub() { RCLONE_BIN="$ROOT/rclone" bash "$PUB" "$1" "$2" "$3" "$REMOTE"; }

# arsip lama penanda lestari (harus utuh sesudah SEMUA uji gagal)
OLD="$RDIR/mariadb-warganet-20261218-043000-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.sql.gz"
make_dump "$OLD" lama
echo "old" > "$OLD.complete"
OLD_SHA=$(sha256sum "$OLD" | cut -d' ' -f1)
old_intact() { [ "$(sha256sum "$OLD" | cut -d' ' -f1)" = "$OLD_SHA" ] \
               && [ -f "$OLD.complete" ]; }

new_case() { # $1=nama -> buat stage+dump+base, echo stage
  local d="$ROOT/$1"; mkdir -p "$d/stage"
  make_dump "$d/dump.part" "$1"; make_base "$d/base.part" "$1"
  echo "$d"
}

# T1 happy path nama unik aktual (timestamp sekarang + 128-bit acak):
# sidecar sebelum arsip, marker terakhir, semua terverifikasi.
D=$(new_case t1); : > "$MOCK_LOG"
OUT=$(run_pub "$D/stage" "$D/dump.part" "$D/base.part" 2>&1); RC=$?
echo "$OUT"
NAME1=$(echo "$OUT" | sed -n 's/^PUBLISHED \([^ ]*\).*/\1/p')
echo "T1 name=$NAME1"
[ $RC -eq 0 ] && [ -n "$NAME1" ] \
  && echo "$NAME1" | grep -Eq '^mariadb-warganet-[0-9]{8}-[0-9]{6}-[0-9a-f]{32}\.sql\.gz$' \
  && [ -f "$RDIR/$NAME1" ] && [ -f "$RDIR/$NAME1.sha256" ] \
  && [ -f "$RDIR/${NAME1%.sql.gz}.baseline.txt" ] && [ -f "$RDIR/$NAME1.complete" ] \
  && cmp -s "$RDIR/$NAME1" "$D/dump.part"
ck "T1 happy: nama timestamp+128bit, arsip+sidecar+marker remote utuh" $?
# urutan upload di log: baseline < sha256 < arsip < marker
ORD=$(grep '^copyto' "$MOCK_LOG" | grep -v '\.verify' \
      | sed 's/.*-> mockremote:2026-12-19\///' | head -4 | tr '\n' ' ')
echo "T1 upload-order: $ORD"
echo "$ORD" | grep -q 'baseline.txt .*\.sha256 .*\.sql\.gz .*\.complete'
ck "T1b urutan sidecar -> arsip -> marker terakhir" $?
old_intact; ck "T1c arsip lama lestari" $?

# T2 listing gagal (rc=3): abort, NOL upload, bukan terlihat kosong.
D=$(new_case t2); : > "$MOCK_LOG"
OUT=$(MOCK_FAIL_LSF=1 run_pub "$D/stage" "$D/dump.part" "$D/base.part" 2>&1); RC=$?
echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'lsf rc=3' \
  && ! grep -q '^copyto' "$MOCK_LOG"
ck "T2 listing gagal fail-closed, nol upload" $?
old_intact; ck "T2b arsip lama lestari" $?

# T3 sidecar gagal (baseline lalu sha256): arsip TIDAK terupload, tanpa marker.
D=$(new_case t3); : > "$MOCK_LOG"
OUT=$(FORCE_SUFFIX=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb FORCE_TS=20261219-050000 \
  MOCK_FAIL_COPYTO_MATCH=.baseline.txt \
  run_pub "$D/stage" "$D/dump.part" "$D/base.part" 2>&1); RC=$?
echo "$OUT"
[ $RC -ne 0 ] && [ ! -e "$RDIR/mariadb-warganet-20261219-050000-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.sql.gz" ] \
  && [ ! -e "$RDIR/mariadb-warganet-20261219-050000-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.sql.gz.complete" ]
ck "T3a sidecar baseline gagal: arsip tidak terupload, tanpa marker" $?
D=$(new_case t3b)
OUT=$(FORCE_SUFFIX=cccccccccccccccccccccccccccccccc FORCE_TS=20261219-050100 \
  MOCK_FAIL_COPYTO_MATCH=.sha256 \
  run_pub "$D/stage" "$D/dump.part" "$D/base.part" 2>&1); RC=$?
echo "$OUT"
[ $RC -ne 0 ] && [ ! -e "$RDIR/mariadb-warganet-20261219-050100-cccccccccccccccccccccccccccccccc.sql.gz" ] \
  && [ ! -e "$RDIR/mariadb-warganet-20261219-050100-cccccccccccccccccccccccccccccccc.sql.gz.complete" ]
ck "T3b sidecar sha256 gagal: arsip tidak terupload, tanpa marker" $?
old_intact; ck "T3c arsip lama lestari" $?

# T4 collision: nama sama persis sudah ada di remote -> abort sebelum
# upload, isi lama tidak tertimpa walau mock copyto bisa menimpa.
D=$(new_case t4); : > "$MOCK_LOG"
COLL="mariadb-warganet-20261219-060000-dddddddddddddddddddddddddddddddd.sql.gz"
make_dump "$RDIR/$COLL" preexisting
COLL_SHA=$(sha256sum "$RDIR/$COLL" | cut -d' ' -f1)
OUT=$(FORCE_SUFFIX=dddddddddddddddddddddddddddddddd FORCE_TS=20261219-060000 \
  run_pub "$D/stage" "$D/dump.part" "$D/base.part" 2>&1); RC=$?
echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'collision remote' \
  && [ "$(sha256sum "$RDIR/$COLL" | cut -d' ' -f1)" = "$COLL_SHA" ] \
  && ! grep -q '^copyto' "$MOCK_LOG"
ck "T4 collision ditolak sebelum upload, arsip ada tidak tertimpa" $?
old_intact; ck "T4b arsip lama lestari" $?

# T5 checksum mismatch: arsip remote terkorupsi sesudah upload ->
# verifikasi unduh-balik gagal, TANPA marker (arsip orphan tidak sah).
D=$(new_case t5)
OUT=$(FORCE_SUFFIX=eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee FORCE_TS=20261219-070000 \
  MOCK_CORRUPT_SUFFIX=eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee.sql.gz \
  run_pub "$D/stage" "$D/dump.part" "$D/base.part" 2>&1); RC=$?
echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'checksum mismatch' \
  && [ ! -e "$RDIR/mariadb-warganet-20261219-070000-eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee.sql.gz.complete" ]
ck "T5 checksum mismatch remote: fail-closed, tanpa marker" $?
old_intact; ck "T5b arsip lama lestari" $?

# T6 transfer arsip gagal: tanpa marker.
D=$(new_case t6)
OUT=$(FORCE_SUFFIX=ffffffffffffffffffffffffffffffff FORCE_TS=20261219-080000 \
  MOCK_FAIL_COPYTO_SUFFIX=ffffffffffffffffffffffffffffffff.sql.gz \
  run_pub "$D/stage" "$D/dump.part" "$D/base.part" 2>&1); RC=$?
echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'copyto arsip rc=4' \
  && [ ! -e "$RDIR/mariadb-warganet-20261219-080000-ffffffffffffffffffffffffffffffff.sql.gz.complete" ]
ck "T6 copyto arsip gagal rc dicek, tanpa marker" $?

# T7 marker gagal: backup tidak dinyatakan selesai (exit nonzero).
D=$(new_case t7)
OUT=$(FORCE_SUFFIX=11111111111111111111111111111111 FORCE_TS=20261219-090000 \
  MOCK_FAIL_COPYTO_MATCH=.complete \
  run_pub "$D/stage" "$D/dump.part" "$D/base.part" 2>&1); RC=$?
echo "$OUT"
[ $RC -ne 0 ] && echo "$OUT" | grep -q 'copyto marker rc=4'
ck "T7 copyto marker gagal: tidak dinyatakan selesai" $?
old_intact; ck "T7b arsip lama lestari" $?

# T8 serialisasi publisher: dua publisher paralel stage sama (lock sama),
# copyto lambat; keduanya sukses nama unik beda, log tidak berselang
# (blok copyto publisher pertama selesai sebelum publisher kedua mulai
# listing-nya — dibuktikan dari urutan lsf/copyto di log).
D=$(new_case t8); D2=$(new_case t8b)
# stage bersama = lock bersama; dump/base beda berkas
: > "$MOCK_LOG"
MOCK_SLEEP_COPYTO=0.2 run_pub "$D/stage" "$D/dump.part" "$D/base.part" \
  > "$ROOT/t8a.log" 2>&1 & P1=$!
sleep 0.1
MOCK_SLEEP_COPYTO=0.2 run_pub "$D/stage" "$D2/dump.part" "$D2/base.part" \
  > "$ROOT/t8b.log" 2>&1 & P2=$!
wait $P1; RC1=$?; wait $P2; RC2=$?
cat "$ROOT/t8a.log" "$ROOT/t8b.log"
N1=$(sed -n 's/^PUBLISHED \([^ ]*\).*/\1/p' "$ROOT/t8a.log")
N2=$(sed -n 's/^PUBLISHED \([^ ]*\).*/\1/p' "$ROOT/t8b.log")
echo "T8 names: $N1 / $N2"
# serialisasi: lsf kedua muncul SESUDAH copyto marker pertama di log
python3 - "$MOCK_LOG" <<'PY'
import sys
lines=[l.strip() for l in open(sys.argv[1]) if l.strip()]
lsf=[i for i,l in enumerate(lines) if l.startswith("lsf ")]
marker=[i for i,l in enumerate(lines) if l.startswith("copyto ") and l.endswith(".complete")]
sys.exit(0 if len(lsf)>=2 and marker and lsf[1]>marker[0] else 1)
PY
SER=$?
[ $RC1 -eq 0 ] && [ $RC2 -eq 0 ] && [ -n "$N1" ] && [ -n "$N2" ] \
  && [ "$N1" != "$N2" ] && [ $SER -eq 0 ] \
  && [ -f "$RDIR/$N1.complete" ] && [ -f "$RDIR/$N2.complete" ]
ck "T8 dua publisher paralel terserialisasi flock, nama unik, keduanya bermarker" $?
old_intact; ck "T8b arsip lama lestari" $?

# T9 restore dari arsip timestamp aktual T1: hanya yang bermarker,
# verifikasi sha256 vs sidecar remote, gzip -t, isi = dump sumber.
RESTORE="$ROOT/restore"; mkdir -p "$RESTORE"
cp "$RDIR/$NAME1" "$RESTORE/$NAME1"
cp "$RDIR/$NAME1.sha256" "$RESTORE/$NAME1.sha256"
( cd "$RESTORE" && sha256sum -c "$NAME1.sha256" >/dev/null ) \
  && gzip -t "$RESTORE/$NAME1" \
  && zcat "$RESTORE/$NAME1" | grep -q 'Dump completed' \
  && [ "$(zcat "$RESTORE/$NAME1" | grep -c '^CREATE TABLE')" -eq 39 ] \
  && cmp -s <(zcat "$RESTORE/$NAME1") <(zcat "$ROOT/t1/dump.part")
ck "T9 restore arsip timestamp aktual $NAME1: sha256 sidecar cocok, isi utuh" $?

# T10 rerun detik sama tanpa force: dua nama beda (acak), nol clobber.
D=$(new_case t10); D2=$(new_case t10b)
O1=$(run_pub "$D/stage" "$D/dump.part" "$D/base.part" 2>&1); R1=$?
O2=$(run_pub "$D2/stage" "$D2/dump.part" "$D2/base.part" 2>&1); R2=$?
echo "$O1"; echo "$O2"
M1=$(echo "$O1" | sed -n 's/^PUBLISHED \([^ ]*\).*/\1/p')
M2=$(echo "$O2" | sed -n 's/^PUBLISHED \([^ ]*\).*/\1/p')
[ $R1 -eq 0 ] && [ $R2 -eq 0 ] && [ "$M1" != "$M2" ] \
  && [ -f "$RDIR/$M1.complete" ] && [ -f "$RDIR/$M2.complete" ]
ck "T10 rerun beruntun nama unik beda, nol clobber" $?
old_intact; ck "T10b arsip lama lestari sesudah semua uji" $?

echo "remote listing akhir:"; ls "$RDIR" | sort
echo "TOTAL PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
