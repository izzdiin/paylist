#!/bin/bash
# Alat fence host Audit39-P1 D21 (staging kedua billing).
#   paylist-staging-fence.sh status --container CTR --fence-php PATH
#   paylist-staging-fence.sh clear-verify --container CTR \
#       --fence-php PATH --confirm-quiescent \
#       --expect-container-id ID64 \
#       [--reconcile-uncertain-effects="teks rekonsiliasi operator"] \
#       [--kill-job-exact-id JOBID64] \
#       [--expect-old-container-id ID64 --expect-new-container-id ID64]
# Clear HANYA salah satu:
#   a) ack-recovery: ack cocok persis fence (hash/generasi/label/
#      exit normal/ID container/job) + job persis ID sudah exit/
#      absen (namespace hancur) + ID container target sama persis;
#   b) isolasi terverifikasi: job persis ID exit/absen (atau
#      dibunuh terkendali via --kill-job-exact-id yang cocok
#      persis) + rekonsiliasi efek tak pasti tertulis operator;
#   c) restart terkendali: ID container lama persis fence, ID
#      baru persis container kini, job absen/exit + rekonsiliasi.
# Target salah, job masih jalan, ack salah tanpa rekonsiliasi,
# fence rusak tanpa rekonsiliasi = exit 125, fence tetap kotor.
# Ketiadaan proses/fence saja tidak pernah cukup.
set -u
LOCK=/var/lock/paylist-staging-singlewriter.lock
# shellcheck source=/usr/local/bin/paylist-run-lib.sh
. /usr/local/bin/paylist-run-lib.sh || { echo "FENCING-GAGAL paylist-run-lib.sh tidak terbaca"; exit 125; }
mode="${1:-}"; shift || true
CTR=""; FENCE_PHP=""; CONFIRM=0; RECONCILE=""; EXPECT_ID=""
OLD_ID=""; NEW_ID=""; KILL_JOB=""
while [ $# -gt 0 ]; do
  case "$1" in
    --container) CTR="$2"; shift 2;;
    --fence-php) FENCE_PHP="$2"; shift 2;;
    --confirm-quiescent) CONFIRM=1; shift;;
    --reconcile-uncertain-effects=*) RECONCILE="${1#*=}"; shift;;
    --reconcile-uncertain-effects) RECONCILE="$2"; shift 2;;
    --expect-container-id) EXPECT_ID="$2"; shift 2;;
    --expect-old-container-id) OLD_ID="$2"; shift 2;;
    --expect-new-container-id) NEW_ID="$2"; shift 2;;
    --kill-job-exact-id) KILL_JOB="$2"; shift 2;;
    *) echo "argumen tidak dikenal: $1" >&2; exit 2;;
  esac
done
[ -n "$CTR" ] && [ -n "$FENCE_PHP" ] || { echo "wajib --container dan --fence-php" >&2; exit 2; }

case "$mode" in
  status)
    rc=0
    state=$(prl_host_fence_state)
    if [ "$state" = "absent" ]; then echo "FENCE-ABSENT host";
    else
      echo "FENCE-ACTIVE host state=$state generation=$(prl_host_fence_get generation) label=$(prl_host_fence_get label) container=$(prl_host_fence_get container) container_id=$(prl_host_fence_get container_id) job=$(prl_host_fence_get job_name) job_id=$(prl_host_fence_get job_id)"
      rc=6
    fi
    docker exec "$CTR" php "$FENCE_PHP" status; crc=$?
    [ "$crc" -ne 0 ] && rc="$crc"
    exit "$rc"
    ;;
  clear-verify) ;;
  *) echo "pakai: $0 status|clear-verify --container CTR --fence-php PATH [--confirm-quiescent ...]" >&2; exit 2;;
esac

[ "$CONFIRM" -eq 1 ] || { echo "clear-verify wajib --confirm-quiescent" >&2; exit 2; }
exec 9>"$LOCK"
if ! flock -w 30 9; then echo "LOCK-BUSY clear-verify ditolak"; exit 3; fi

cur_id=$(prl_container_id "$CTR") || { echo "FENCING-GAGAL ID container $CTR tidak terbukti persis — TIDAK dibersihkan"; exit 125; }
state=$(prl_host_fence_state)

log_clear() { # $1=mode $2=generation
  printf '%s clear-verify mode=%s container=%s container_id=%s generation=%s reconcile=%s\n' \
    "$(date -Is)" "$1" "$CTR" "$cur_id" "$2" "$RECONCILE" >> "$PRL_CLEAR_LOG" 2>/dev/null || true
}

if [ "$state" = "absent" ]; then
  # Fence host absen: container harus terbukti absen + scan bersih.
  if docker exec "$CTR" php "$FENCE_PHP" clear-verify --confirm-quiescent; then
    echo "FENCE-ABSENT host+container scan lengkap tidak ada writer"
    exit 0
  fi
  echo "FENCING-GAGAL fence container tidak terbukti bersih — TIDAK dibersihkan"
  exit 125
fi

if [ "$state" != "ok" ]; then
  # Legacy/rusak/tak terbaca: ikat target persis + rekonsiliasi +
  # tidak ada job paylist berjalan + scan container bersih.
  if [ "$EXPECT_ID" != "$cur_id" ]; then
    echo "FENCING-GAGAL fence host $state: --expect-container-id tidak cocok ID container kini (target salah?) — TIDAK dibersihkan"
    exit 125
  fi
  if [ -z "$RECONCILE" ]; then
    echo "FENCING-GAGAL fence host $state: wajib --reconcile-uncertain-effects=... — TIDAK dibersihkan"
    exit 125
  fi
  running=$(docker ps --filter 'name=paylist-job-' --format '{{.Names}}' 2>/dev/null)
  if [ -n "$running" ]; then
    echo "FENCING-GAGAL job masih berjalan: $running — isolasi tidak terbukti, TIDAK dibersihkan"
    exit 125
  fi
  if ! docker exec "$CTR" php "$FENCE_PHP" clear-verify --confirm-quiescent \
        --isolation-verified --reconcile-uncertain-effects="$RECONCILE"; then
    echo "FENCING-GAGAL clear-verify container gagal — fence host TIDAK dihapus"
    exit 125
  fi
  log_clear "legacy-$state+rekonsiliasi" "-"
  prl_clear_host_fence
  echo "FENCE-CLEARED host($state)+container isolasi+rekonsiliasi terverifikasi"
  exit 0
fi

# Fence host JSON a39.
gen=$(prl_host_fence_get generation)
label=$(prl_host_fence_get label)
token_hash=$(prl_host_fence_get token_hash)
rec_ctr=$(prl_host_fence_get container)
rec_id=$(prl_host_fence_get container_id)
job_name=$(prl_host_fence_get job_name)
job_id=$(prl_host_fence_get job_id)
ack_dir=$(prl_host_fence_get ack_dir)
if [ "$rec_ctr" != "$CTR" ]; then
  echo "FENCING-GAGAL fence milik container $rec_ctr, bukan $CTR (target salah) — TIDAK dibersihkan"
  exit 125
fi

restart=0
if [ -n "$OLD_ID" ] || [ -n "$NEW_ID" ]; then
  restart=1
  if [ "$OLD_ID" != "$rec_id" ] || [ "$NEW_ID" != "$cur_id" ] || [ "$NEW_ID" = "$OLD_ID" ]; then
    echo "FENCING-GAGAL restart: ID lama/baru tidak terikat persis fence/container kini (target salah?) — TIDAK dibersihkan"
    exit 125
  fi
  if [ -z "$RECONCILE" ]; then
    echo "FENCING-GAGAL restart terkendali wajib --reconcile-uncertain-effects=... — TIDAK dibersihkan"
    exit 125
  fi
else
  if [ "$EXPECT_ID" != "$rec_id" ] || [ "$EXPECT_ID" != "$cur_id" ]; then
    echo "FENCING-GAGAL --expect-container-id tidak cocok fence/container kini (target salah?) — TIDAK dibersihkan"
    exit 125
  fi
fi

# Isolasi job: persis ID tercatat harus exit/absen. Job deploy
# host tidak punya job container; isolasinya scan container +
# tidak ada proses deploy host lain.
job_exit=""
# Wrapper mati saat docker create: job bisa lahir tanpa ID
# tercatat. Nama job persis di fence adalah ikatan cadangan.
if [ -z "$job_id" ] && [ -n "$job_name" ]; then
  job_id=$(docker inspect -f '{{.Id}}' "$job_name" 2>/dev/null || echo "")
  [ -n "$job_id" ] && echo "catatan: job ditemukan via nama persis fence $job_name"
fi
if [ -n "$job_id" ]; then
  read -r job_status job_exit <<< "$(prl_job_state "$job_id")"
  if [ "$job_status" = "running" ] || [ "$job_status" = "created" ] || [ "$job_status" = "paused" ]; then
    if [ -n "$KILL_JOB" ] && [ "$KILL_JOB" = "$job_id" ] && [ -n "$RECONCILE" ]; then
      echo "KILL-JOB terkendali persis ID generation=$gen (rekonsiliasi operator tercatat)"
      docker kill "$job_id" >/dev/null 2>&1 || true
      timeout 15 docker wait "$job_id" >/dev/null 2>&1 || true
      read -r job_status job_exit <<< "$(prl_job_state "$job_id")"
    fi
  fi
  if [ "$job_status" = "created" ] && [ -n "$RECONCILE" ]; then
    # Job belum pernah start (client mati sebelum start):
    # hapus persis ID sesudah rekonsiliasi = isolasi.
    docker rm "$job_id" >/dev/null 2>&1 || true
    read -r job_status job_exit <<< "$(prl_job_state "$job_id")"
  fi
  case "$job_status" in
    exited|absent) ;;
    *) echo "FENCING-GAGAL job persis ID state=$job_status — isolasi tidak terbukti, TIDAK dibersihkan (pakai --kill-job-exact-id=$job_id + rekonsiliasi bila memang terkendali)"; exit 125;;
  esac
else
  # Deploy host: pastikan tidak ada deploy lain berjalan.
  if pgrep -f 'paylist-staging-deploy\.sh' | grep -qv "^$$\$"; then
    # pgrep bisa menangkap shell pemanggil; cek proses selain diri+induk.
    others=$(pgrep -f 'paylist-staging-deploy\.sh' | grep -v "^$$\$" | grep -v "^$PPID\$" || true)
    if [ -n "$others" ]; then
      echo "FENCING-GAGAL proses deploy host masih berjalan pid=$others — TIDAK dibersihkan"
      exit 125
    fi
  fi
  job_status="host-deploy"
fi

# Ack-recovery: ack cocok persis + exit job normal tercatat.
ack_ok=0
if [ "$restart" -eq 0 ] && [ -n "$ack_dir" ] && [ -f "$ack_dir/ack.json" ]; then
  # Exit ack harus sama exit job bila job masih ada; bila job
  # absen, exit diambil dari ack dan wajib normal.
  ack_exit=$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("exit",""))' "$ack_dir/ack.json" 2>/dev/null || echo "")
  eff_exit="$job_exit"
  [ "$job_status" = "absent" ] && eff_exit="$ack_exit"
  case "$eff_exit" in
    124|125|126|137|"") ;;
    *)
      if prl_verify_ack "$ack_dir/ack.json" "$token_hash" "$gen" "$label" \
           "$eff_exit" "$rec_id" "$job_name"; then ack_ok=1; fi
      ;;
  esac
fi
# Deploy ack host-side (ack_dir/ack.json, job_name host-deploy-*).
if [ "$ack_ok" -eq 0 ] && [ -z "$job_id" ] && [ -n "$ack_dir" ] && [ -f "$ack_dir/ack.json" ]; then
  ack_exit=$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("exit",""))' "$ack_dir/ack.json" 2>/dev/null || echo "")
  case "$ack_exit" in
    0|4)
      if prl_verify_ack "$ack_dir/ack.json" "$token_hash" "$gen" "$label" \
           "$ack_exit" "$rec_id" "$job_name"; then ack_ok=1; fi
      ;;
  esac
fi

if [ "$ack_ok" -eq 1 ]; then
  if ! docker exec "$CTR" php "$FENCE_PHP" clear-verify --confirm-quiescent \
        --ack-verified --expect-generation="$gen" --expect-container-id="$rec_id"; then
    echo "FENCING-GAGAL clear-verify container (ack-recovery) gagal — fence host TIDAK dihapus"
    exit 125
  fi
  [ -n "$job_id" ] && docker rm "$job_id" >/dev/null 2>&1 || true
  prl_archive_ack "$ack_dir/ack.json" "$gen" "$label" "${eff_exit:-${ack_exit:-}}"
  [ -n "$ack_dir" ] && rm -rf "$ack_dir"
  log_clear "ack-recovery" "$gen"
  prl_clear_host_fence
  echo "FENCE-CLEARED ack-recovery generation=$gen label=$label job isolasi terverifikasi"
  exit 0
fi

# Tanpa ack cocok: isolasi/restart + rekonsiliasi wajib.
if [ -z "$RECONCILE" ]; then
  echo "FENCING-GAGAL ack absen/tidak cocok/abnormal generation=$gen — wajib --reconcile-uncertain-effects=... sesudah rekonsiliasi efek tak pasti; TIDAK dibersihkan dari ketiadaan"
  exit 125
fi
if [ "$restart" -eq 1 ]; then
  if ! docker exec "$CTR" php "$FENCE_PHP" clear-verify --confirm-quiescent \
        --restart-verified --expect-generation="$gen" \
        --expect-old-container-id="$OLD_ID" --expect-new-container-id="$NEW_ID" \
        --reconcile-uncertain-effects="$RECONCILE"; then
    # Container baru tidak punya fence lama; absen + scan bersih
    # di container baru adalah bukti restart, fence lama ikut
    # namespace lama yang hancur.
    if ! docker exec "$CTR" php "$FENCE_PHP" clear-verify --confirm-quiescent; then
      echo "FENCING-GAGAL clear-verify container baru gagal — fence host TIDAK dihapus"
      exit 125
    fi
    echo "catatan: fence container lama hilang bersama container lama; container baru scan bersih"
  fi
else
  if ! docker exec "$CTR" php "$FENCE_PHP" clear-verify --confirm-quiescent \
        --isolation-verified --expect-generation="$gen" \
        --expect-container-id="$rec_id" \
        --reconcile-uncertain-effects="$RECONCILE"; then
    echo "FENCING-GAGAL clear-verify container (isolasi) gagal — fence host TIDAK dihapus"
    exit 125
  fi
fi
[ -n "$job_id" ] && docker rm "$job_id" >/dev/null 2>&1 || true
[ -n "$ack_dir" ] && rm -rf "$ack_dir"
log_clear "$([ "$restart" -eq 1 ] && echo restart || echo isolasi)+rekonsiliasi" "$gen"
prl_clear_host_fence
echo "FENCE-CLEARED generation=$gen label=$label isolasi/restart+rekonsiliasi terverifikasi"
exit 0
