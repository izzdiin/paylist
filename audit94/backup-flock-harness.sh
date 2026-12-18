#!/bin/bash
# Audit94-C harness iso LOKAL (VM Muse, mktemp) — simulasi flock bersama
# sync+backup. TIDAK menyentuh laptopgrt2/produksi/skrip standby.
# Model: "DB standby" = berkas state; sync menimpa bertahap (DROP+restore),
# backup mengambil baseline+dump di dalam flock yang sama, menerbitkan
# arsip timestamp no-clobber, lalu "upload" di LUAR lock.
set -u
PASS=0; FAIL=0
ck() { if [ "$2" -eq 0 ]; then echo "PASS $1"; PASS=$((PASS+1));
       else echo "FAIL $1"; FAIL=$((FAIL+1)); fi; }

ROOT=$(mktemp -d /tmp/a94c-flock.XXXXXX)
trap 'rm -rf "$ROOT"' EXIT
LOCK="$ROOT/sync.lock"          # padanan /var/tmp/sync/sync.lock
DB="$ROOT/db-state.txt"          # padanan DB standby warganet
OUT="$ROOT/archives"; mkdir -p "$OUT"
echo "iso_root=$ROOT"

# --- sync simulasi: flock -n (persis pola sync-from-laptopgrt.sh),
#     DROP lalu restore bertahap; state tengah = torn bila dibaca. ---
sync_sim() { # $1=label state akhir, $2=detik tahap torn
  (
    exec 9>"$LOCK"
    flock -n 9 || { echo "sync-skip lock terpegang"; exit 10; }
    echo "TORN-DROP" > "$DB"; sleep "$2"
    printf 'state=%s\ntables=39\npaylist_log_max=4307\n' "$1" > "$DB"
    echo "sync-selesai state=$1"
  )
}

# --- backup usulan: flock -w (menunggu sync), baseline+dump DALAM lock
#     ke .part, terbit no-clobber (set -C), lock lepas, upload di luar. ---
backup_sim() { # $1=timestamp arsip, $2=gagal-dump(0/1), $3=detik upload
  local ts="$1" faildump="${2:-0}" upload_s="${3:-0}"
  local arc="$OUT/mariadb-warganet-$ts.sql.gz"
  local part="$OUT/.mariadb-warganet-$ts.part.$$"
  (
    exec 9>"$LOCK"
    flock -w 10 9 || { echo "backup-timeout flock"; exit 11; }
    # baseline + dump: keduanya di dalam lock yang sama
    baseline=$(cat "$DB")
    if [ "$faildump" = 1 ]; then
      echo "parsial" > "$part"; rm -f "$part"
      echo "backup-gagal dump, .part dibersihkan, nol terbit"; exit 12
    fi
    { echo "-- baseline:"; echo "$baseline"; echo "-- dump:";
      cat "$DB"; echo "-- Dump completed"; } | gzip > "$part" || exit 13
    gzip -t "$part" || { rm -f "$part"; exit 14; }
    # no-clobber: ln gagal bila tujuan sudah ada (atomik, tanpa race mv)
    if ! ln "$part" "$arc" 2>/dev/null; then
      rm -f "$part"; echo "backup-no-clobber arsip sudah ada: $arc"; exit 15
    fi
    rm -f "$part"
    echo "backup-terbit $arc baseline_state=$(echo "$baseline"|head -1)"
  ) || return $?
  # upload simulasi DI LUAR lock
  [ "$upload_s" != 0 ] && sleep "$upload_s"
  echo "backup-upload-selesai $arc"
}

echo "state=awal" > "$DB"

# T1: sync berjalan (torn 2 dtk) -> backup MENUNGGU, lalu baseline+dump
#     membaca state akhir sync, bukan TORN-DROP.
sync_sim "sync-baru" 2 & SPID=$!
sleep 0.3
OUT1=$(backup_sim 20261219-043000 0 0); RC1=$?
wait $SPID
echo "$OUT1"
[ $RC1 -eq 0 ] && echo "$OUT1" | grep -q 'baseline_state=state=sync-baru'
ck "T1 backup menunggu flock sync, baseline+dump state akhir (bukan torn)" $?
zcat "$OUT/mariadb-warganet-20261219-043000.sql.gz" | grep -q TORN
[ $? -ne 0 ]; ck "T1b arsip nol jejak torn" $?

# T2: backup memegang lock -> sync flock -n melewati siklus (exit 10 sim;
#     skrip asli exit 0 + log), DB tidak disentuh sync.
( exec 9>"$LOCK"; flock -n 9; sleep 2 ) & HPID=$!
sleep 0.3
sync_sim "tidak-boleh" 0; RC2=$?
wait $HPID
[ $RC2 -eq 10 ] && grep -q 'state=sync-baru' "$DB"
ck "T2 sync skip saat backup pegang flock, DB utuh" $?

# T3: no-clobber — arsip timestamp sama kedua ditolak, hash pertama utuh.
H1=$(sha256sum "$OUT/mariadb-warganet-20261219-043000.sql.gz" | cut -d' ' -f1)
OUT3=$(backup_sim 20261219-043000 0 0); RC3=$?
H2=$(sha256sum "$OUT/mariadb-warganet-20261219-043000.sql.gz" | cut -d' ' -f1)
echo "$OUT3"
[ $RC3 -eq 15 ] && [ "$H1" = "$H2" ]
ck "T3 timestamp sama no-clobber, arsip pertama tidak tertimpa" $?

# T4: dump gagal -> nol arsip terbit, nol .part sisa.
OUT4=$(backup_sim 20261219-043100 1 0); RC4=$?
echo "$OUT4"
[ $RC4 -eq 12 ] && [ ! -e "$OUT/mariadb-warganet-20261219-043100.sql.gz" ] \
  && [ -z "$(ls -A "$OUT" | grep part || true)" ]
ck "T4 dump gagal fail-closed, nol terbit, nol .part" $?

# T5: lock dilepas sebelum upload — sync bisa jalan selama upload backup.
backup_sim 20261219-043200 0 3 > "$ROOT/t5.log" 2>&1 & BPID=$!
sleep 0.5   # backup sudah terbit, sedang "upload" 3 dtk di luar lock
sync_sim "selama-upload" 0; RC5=$?
wait $BPID; cat "$ROOT/t5.log"
[ $RC5 -eq 0 ] && grep -q 'state=selama-upload' "$DB"
ck "T5 sync jalan selama upload (lock hanya baseline+dump lokal)" $?

# T6: timeout flock — lock dipegang > timeout pendek -> backup gagal
#     keras tanpa arsip (padanan flock -w 900 usulan, diskalakan).
( exec 9>"$LOCK"; flock -n 9; sleep 3 ) & HPID=$!
sleep 0.3
( exec 9>"$LOCK"; flock -w 1 9 ) 2>/dev/null; RC6=$?
wait $HPID
[ $RC6 -ne 0 ]; ck "T6 flock -w timeout = gagal keras, bukan dump torn" $?

echo "TOTAL PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ]
