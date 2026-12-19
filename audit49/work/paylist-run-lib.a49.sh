#!/bin/bash
# Library run host Audit39-P1 D21 (staging kedua billing).
# Di-source wrapper cron/requeue/deploy/fence. Host adalah
# otoritas run: membangkitkan token + generasi monotonik,
# menjalankan supervisor di JOB CONTAINER efemeral (PID/cgroup
# namespace sendiri, network namespace container target), dan
# membersihkan fence HANYA bila ack positif spesifik-run cocok
# persis (hash token/generasi/label/exit/ID container/job) dan
# exit job normal. Exit abnormal 124/125/126/timeout/client
# mati TIDAK pernah clear dari ketiadaan.
# Pemanggil wajib memegang flock bersama sebelum fungsi run.
# shellcheck shell=bash

PRL_HOST_FENCE=/var/lock/paylist-staging-fence.host
PRL_GEN_FILE=/var/lock/paylist-staging-generation
PRL_ACK_ROOT=/var/lock/paylist-job-acks
PRL_CLEAR_LOG=/var/log/paylist-fence-clear.log
PRL_ACK_LOG=/var/log/paylist-job-acks.log

prl_die125() { echo "FENCING-GAGAL $*" >&2; return 125; }

# Keadaan fence host: absent|ok|corrupt|unreadable|legacy
prl_host_fence_state() {
  if [ ! -e "$PRL_HOST_FENCE" ]; then
    if [ -d /var/lock ] && [ -r /var/lock ]; then echo absent; else echo unreadable; fi
    return
  fi
  if [ ! -r "$PRL_HOST_FENCE" ]; then echo unreadable; return; fi
  python3 - "$PRL_HOST_FENCE" <<'PY'
import json,sys
try:
    raw=open(sys.argv[1]).read()
except OSError:
    print("unreadable"); raise SystemExit
try:
    d=json.loads(raw)
    ok=isinstance(d,dict) and d.get("v")==39 and "token_hash" in d and "generation" in d
    print("ok" if ok else "corrupt")
except Exception:
    print("legacy" if raw.startswith("token=") else "corrupt")
PY
}
# Baca field fence host JSON (kosong bila tidak ada/rusak).
prl_host_fence_get() {
  python3 - "$PRL_HOST_FENCE" "$1" <<'PY'
import json,sys
try:
    d=json.load(open(sys.argv[1]))
    v=d.get(sys.argv[2],"")
    print("" if v is None else v)
except Exception:
    print("")
PY
}
prl_container_id() { # $1=CTR -> ID 64hex atau kosong
  local id
  id=$(docker inspect -f '{{.Id}}' "$1" 2>/dev/null) || return 1
  case "$id" in *[!a-f0-9]*|"") return 1;; esac
  [ "${#id}" -eq 64 ] || return 1
  printf '%s' "$id"
}
# Job persis ID: running|exited|absent|unknown (ENOENT dibedakan
# dari error docker lain = bukti tidak cukup).
prl_job_state() { # $1=job_id
  local out err st
  err=$(mktemp)
  out=$(docker inspect -f '{{.State.Status}} {{.State.ExitCode}}' "$1" 2>"$err"); st=$?
  if [ "$st" -ne 0 ]; then
    if grep -qi "no such" "$err"; then rm -f "$err"; echo "absent -"; return; fi
    rm -f "$err"; echo "unknown -"; return
  fi
  rm -f "$err"
  echo "$out"
}
# Generasi monotonik: berkas rusak/tak terbaca = fail-closed,
# TIDAK pernah reset. Pemanggil memegang flock.
prl_next_generation() {
  python3 - "$PRL_GEN_FILE" <<'PY'
import os,sys
path=sys.argv[1]
cur=0
if os.path.exists(path):
    try:
        raw=open(path).read().strip()
        cur=int(raw)
        if cur<0: raise ValueError
    except Exception:
        sys.exit(125)
nxt=cur+1
tmp=f"{path}.tmp{os.getpid()}"
with open(tmp,"w") as f:
    f.write(f"{nxt}\n"); f.flush(); os.fsync(f.fileno())
os.rename(tmp,path)
fd=os.open(os.path.dirname(path),os.O_RDONLY); os.fsync(fd); os.close(fd)
print(nxt)
PY
}
prl_new_token() { head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n'; }
prl_sha256() { printf '%s' "$1" | sha256sum | cut -d' ' -f1; }

# Tulis fence host JSON O_EXCL. Env: PRL_F_* (hash, bukan token).
prl_write_host_fence() {
  python3 - "$PRL_HOST_FENCE" <<'PY'
import json,os,sys
path=sys.argv[1]
d={
 "v":39,
 "token_hash":os.environ["PRL_F_TOKEN_HASH"],
 "generation":int(os.environ["PRL_F_GENERATION"]),
 "label":os.environ["PRL_F_LABEL"],
 "container":os.environ["PRL_F_CONTAINER"],
 "container_id":os.environ["PRL_F_CONTAINER_ID"],
 "job_name":os.environ.get("PRL_F_JOB_NAME",""),
 "job_id":os.environ.get("PRL_F_JOB_ID",""),
 "ack_dir":os.environ.get("PRL_F_ACK_DIR",""),
 "start_by":int(os.environ.get("PRL_F_START_BY","0")),
 "state":os.environ.get("PRL_F_STATE","active"),
 "host_pid":os.getppid(),
 "started_at":os.environ.get("PRL_F_STARTED_AT",""),
}
fd=os.open(path,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o644)
with os.fdopen(fd,"w") as f:
    f.write(json.dumps(d)+"\n"); f.flush(); os.fsync(f.fileno())
fd=os.open(os.path.dirname(path),os.O_RDONLY); os.fsync(fd); os.close(fd)
PY
}
# Perbarui field fence host (job_id/state) atomik, di bawah flock.
prl_update_host_fence() { # $1=field $2=value
  PRL_U_FIELD="$1" PRL_U_VALUE="$2" python3 - "$PRL_HOST_FENCE" <<'PY'
import json,os,sys
path=sys.argv[1]
d=json.load(open(path))
d[os.environ["PRL_U_FIELD"]]=os.environ["PRL_U_VALUE"]
tmp=f"{path}.tmp{os.getpid()}"
with open(tmp,"w") as f:
    f.write(json.dumps(d)+"\n"); f.flush(); os.fsync(f.fileno())
os.rename(tmp,path)
fd=os.open(os.path.dirname(path),os.O_RDONLY); os.fsync(fd); os.close(fd)
PY
}
# Verifikasi ack persis. Args: ackfile token_hash generation
# label exit container_id job_name. 0 cocok, 1 tidak.
prl_verify_ack() {
  python3 - "$@" <<'PY'
import json,sys
ackfile,token_hash,gen,label,exitc,ctrid,job=sys.argv[1:8]
try:
    a=json.load(open(ackfile))
except Exception:
    sys.exit(1)
ok=(a.get("v")==39 and a.get("token_hash")==token_hash
    and a.get("generation")==int(gen) and a.get("label")==label
    and a.get("exit")==int(exitc) and a.get("container_id")==ctrid
    and a.get("job_name")==job and a.get("verified_quiescence")==1)
sys.exit(0 if ok else 1)
PY
}
prl_archive_ack() { # $1=ackfile $2=generation $3=label $4=exit
  [ -f "$1" ] && cat "$1" >> "$PRL_ACK_LOG" 2>/dev/null || true
}
prl_clear_host_fence() {
  rm -f "$PRL_HOST_FENCE"
  python3 -c 'import os; fd=os.open("/var/lock",os.O_RDONLY); os.fsync(fd); os.close(fd)' 2>/dev/null || true
}

# Audit49 (menggantikan audit47): env gateway WA staging HANYA
# diwarisi job dari definisi container target, dan HANYA bila
# PERSIS URL stub tetap staging di bawah — loopback saja tidak
# cukup, port lain/path lain ditolak. Job berbagi network
# namespace container target, jadi loopback = stub di dalam
# container itu, bukan gateway nyata. Env ada tetapi bukan URL
# tetap persis = fail-closed SEBELUM fence (return 125 di
# pemanggil). Env absen = kosong (worker fail-closed seperti
# sebelumnya). Ini bukan PRL_TEST_ENV: guard stub-only audit44
# tidak berubah, label nyata tetap tidak bisa menerima env uji
# dari pemanggil.
# Identitas listener dibuktikan terpisah (prl_wa_stub_identity_ok):
# GET /identity di port tetap wajib menjawab penanda persis;
# listener lokal yang salah / stub hilang = env TIDAK diteruskan
# ke job, sehingga payload WA tidak pernah dikirim ke listener
# yang tidak terbukti stub (baris WA requeue fail-closed, efek
# lain tetap jalan). Worker mengulang cek identitas yang sama
# tepat sebelum POST (menutup celah tukar-listener sesudah probe).
PRL_WA_STUB_URL_TETAP='http://127.0.0.1:18099/send'
PRL_WA_STUB_IDENTITY_URL='http://127.0.0.1:18099/identity'
PRL_WA_STUB_IDENTITY_MARKER='PAYLIST-WA-STUB-IDENTITY-v1'
# Cetak URL tetap, atau kosong bila absen; return 1 bila ada tetapi
# tidak persis / definisi container tidak terbaca.
# $1 WAJIB ID container 64-hex immutable (bukan nama): inspect
# tidak boleh dialihkan penggantian nama container di tengah run.
prl_wa_stub_env() { # $1=CTR_ID
  case "$1" in *[!a-f0-9]*|"") return 1;; esac
  [ "${#1}" -eq 64 ] || return 1
  local envs line url
  envs=$(docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$1" 2>/dev/null) || return 1
  line=$(printf '%s\n' "$envs" | grep '^PAYLIST_WA_GATEWAY_URL=' | tail -n 1)
  [ -z "$line" ] && return 0
  url="${line#PAYLIST_WA_GATEWAY_URL=}"
  if [ "$url" = "$PRL_WA_STUB_URL_TETAP" ]; then
    printf '%s' "$url"
    return 0
  fi
  return 1
}
# Bukti identitas listener stub di dalam network namespace
# container target (ID immutable). 0 = penanda persis; selain itu
# listener salah/hilang/timeout = bukan stub terbukti.
prl_wa_stub_identity_ok() { # $1=CTR_ID
  case "$1" in *[!a-f0-9]*|"") return 1;; esac
  [ "${#1}" -eq 64 ] || return 1
  local body
  body=$(docker exec "$1" php -r '
    $c = curl_init("http://127.0.0.1:18099/identity");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3]);
    $r = curl_exec($c);
    echo is_string($r) ? trim($r) : "";
  ' 2>/dev/null) || return 1
  [ "$body" = "$PRL_WA_STUB_IDENTITY_MARKER" ]
}

# Jalankan satu run job terkelola host. Pemanggil memegang flock
# + intent sesuai perannya dan sudah memeriksa fence absen.
# Env wajib: PRL_CTR PRL_DIR(container) PRL_LABEL PRL_HOST_TIMEOUT
#   PRL_HTML_SRC PRL_SUPERVISOR(container path)
# Env opsional: PRL_EXTRA_MOUNT(src:dst) PRL_START_BY_OVERRIDE
#   PRL_TEST_ENV (string "K=V K2=V2" hanya uji stub)
# Argumen: argumen supervisor sesudah path supervisor.
# Return: exit anak normal bila ack cocok + fence dibersihkan;
# 125/126/abnormal = fence host+container DITINGGALKAN kotor.
prl_run_job() {
  local ctr="$PRL_CTR" dir="$PRL_DIR" label="$PRL_LABEL"
  # Audit44: env uji hanya label stub — tolak SEBELUM fence diambil.
  if [ -n "${PRL_TEST_ENV:-}" ]; then
    case "$label" in
      *stub*) ;;
      *) echo "FENCING-GAGAL label=$label PRL_TEST_ENV ditolak untuk label nyata (stub-only)" >&2; return 125;;
    esac
  fi
  # Audit49: identitas container target immutable — nama hanya
  # di-resolve SEKALI ke ID 64-hex di sini; seluruh inspect/exec/
  # create sesudahnya memakai ID itu, jadi penggantian nama
  # container di tengah run tidak bisa mengalihkan env/fence/job
  # ke container lain. Nama di-cek ulang terhadap ID yang sama
  # tepat sebelum docker create dan sesudah run (ack).
  local ctr_id image
  ctr_id=$(prl_container_id "$ctr") || { prl_die125 "label=$label ID container $ctr tidak terbukti persis"; return 125; }
  image=$(docker inspect -f '{{.Image}}' "$ctr_id" 2>/dev/null) || { prl_die125 "label=$label image $ctr ($ctr_id) tidak terbaca"; return 125; }
  # Warisi env stub WA tetap dari definisi container target (ID
  # immutable) saja; nilai bukan URL tetap persis ditolak sebelum
  # fence. Listener stub wajib membuktikan identitasnya; bila
  # tidak, env tidak diteruskan (payload tidak ke listener salah).
  local wa_stub_url
  wa_stub_url=$(prl_wa_stub_env "$ctr_id") || {
    echo "FENCING-GAGAL label=$label PAYLIST_WA_GATEWAY_URL di definisi container $ctr bukan URL stub tetap $PRL_WA_STUB_URL_TETAP / tidak terbaca — fail-closed sebelum fence" >&2
    return 125; }
  if [ -n "$wa_stub_url" ] && ! prl_wa_stub_identity_ok "$ctr_id"; then
    echo "STUB-IDENTITAS-GAGAL label=$label listener $PRL_WA_STUB_IDENTITY_URL di container $ctr tidak membuktikan penanda stub (listener salah/hilang) — env WA tidak diteruskan ke job, WA fail-closed requeue, tanpa kirim ke listener tak terbukti" >&2
    wa_stub_url=""
  fi
  local fence_php="$dir/paylist_fence.php"
  local state; state=$(prl_host_fence_state)
  if [ "$state" != "absent" ]; then
    echo "FENCE-REFUSED label=$label fence host $state — clear-verify operator diperlukan" >&2
    return 126
  fi
  if ! docker exec "$ctr_id" php "$fence_php" status >/dev/null 2>&1; then
    echo "FENCE-REFUSED label=$label fence container aktif/rusak/tidak terbukti absen — clear-verify operator diperlukan" >&2
    return 126
  fi
  local generation token token_hash start_by job_name ack_dir
  generation=$(prl_next_generation) || { prl_die125 "label=$label berkas generasi rusak/tak terbaca — fail-closed, tidak di-reset"; return 125; }
  token=$(prl_new_token)
  token_hash=$(prl_sha256 "$token")
  start_by="${PRL_START_BY_OVERRIDE:-$(( $(date +%s) + 20 ))}"
  job_name="paylist-job-${generation}-$(head -c 3 /dev/urandom | od -An -tx1 | tr -d ' \n')"
  ack_dir="$PRL_ACK_ROOT/gen-$generation"
  mkdir -p "$ack_dir" || { prl_die125 "label=$label ack dir gagal dibuat"; return 125; }
  chmod 755 "$ack_dir"
  printf '%s' "$token" > "$ack_dir/token"
  chmod 600 "$ack_dir/token"
  # Fence host dulu (hash saja), lalu fence container utama.
  PRL_F_TOKEN_HASH="$token_hash" PRL_F_GENERATION="$generation" \
  PRL_F_LABEL="$label" PRL_F_CONTAINER="$ctr" \
  PRL_F_CONTAINER_ID="$ctr_id" PRL_F_JOB_NAME="$job_name" \
  PRL_F_JOB_ID="" PRL_F_ACK_DIR="$ack_dir" \
  PRL_F_START_BY="$start_by" PRL_F_STATE="acquiring" \
  PRL_F_STARTED_AT="$(date -Is)" prl_write_host_fence || {
    echo "FENCE-REFUSED label=$label balapan ambil fence host" >&2; return 126; }
  if ! docker exec "$ctr_id" php "$fence_php" acquire --label="$label" \
        --generation="$generation" --token-hash="$token_hash" \
        --container-id="$ctr_id" --job-name="$job_name" \
        --start-by="$start_by"; then
    echo "FENCING-GAGAL label=$label generation=$generation fence container gagal diambil — fence host ditinggalkan kotor" >&2
    return 125
  fi
  # Buat job container efemeral: boundary PID/cgroup sendiri.
  local -a create_args=(
    create --name "$job_name"
    --network "container:$ctr_id"
    -v "$PRL_HTML_SRC:/var/www/html"
    -v "$ack_dir:/run/paylist-job"
    -e PAYLIST_JOB_BOUNDARY=1
    -e PAYLIST_RUN_TOKEN_FILE=/run/paylist-job/token
    -e "PAYLIST_RUN_GENERATION=$generation"
    -e "PAYLIST_RUN_LABEL=$label"
    -e "PAYLIST_RUN_START_BY=$start_by"
    -e "PAYLIST_CONTAINER_ID=$ctr_id"
    -e "PAYLIST_JOB_NAME=$job_name"
    -e PAYLIST_ACK_PATH=/run/paylist-job/ack.json
    --entrypoint php
  )
  [ -n "${PRL_EXTRA_MOUNT:-}" ] && create_args+=(-v "$PRL_EXTRA_MOUNT")
  [ -n "$wa_stub_url" ] && create_args+=(-e "PAYLIST_WA_GATEWAY_URL=$wa_stub_url")
  if [ -n "${PRL_TEST_ENV:-}" ]; then
    local kv
    for kv in $PRL_TEST_ENV; do create_args+=(-e "$kv"); done
    # Mount uji stub/fake-proc HANYA bersama env uji drive;
    # cron/requeue produksi staging tidak pernah menyetelnya.
    [ -n "${PRL_TEST_MOUNT:-}" ] && create_args+=(-v "$PRL_TEST_MOUNT")
    [ -n "${PRL_TEST_MOUNT2:-}" ] && create_args+=(-v "$PRL_TEST_MOUNT2")
  fi
  local ctr_id_precreate
  ctr_id_precreate=$(prl_container_id "$ctr") || ctr_id_precreate=""
  if [ "$ctr_id_precreate" != "$ctr_id" ]; then
    echo "FENCING-GAGAL label=$label generation=$generation ID container $ctr berubah sebelum create job ($ctr_id -> ${ctr_id_precreate:-tidak terbaca}) — job tidak dibuat, fence ditinggalkan kotor" >&2
    return 125
  fi
  local job_id
  job_id=$(docker "${create_args[@]}" "$image" "$PRL_SUPERVISOR" "$@") || {
    echo "FENCING-GAGAL label=$label generation=$generation docker create job gagal — fence ditinggalkan kotor" >&2
    return 125; }
  prl_update_host_fence job_id "$job_id" || true
  prl_update_host_fence state "running" || true
  echo "$(date -Is) RUN label=$label generation=$generation job=$job_name container=$ctr start_by=$start_by"
  if ! docker start "$job_id" >/dev/null; then
    echo "FENCING-GAGAL label=$label generation=$generation docker start job gagal — fence ditinggalkan kotor, tanpa ack" >&2
    return 125
  fi
  local wait_out wait_rc exit_code
  wait_out=$(timeout "$PRL_HOST_TIMEOUT" docker wait "$job_id" 2>/dev/null); wait_rc=$?
  if [ "$wait_rc" -eq 124 ]; then
    # Timeout host: tegakkan boundary (kill job persis ID),
    # tetapi TIDAK clear — efek tak pasti, clear-verify +
    # rekonsiliasi operator wajib.
    echo "FENCING-GAGAL label=$label generation=$generation timeout host ${PRL_HOST_TIMEOUT}dtk — kill job persis ID, fence kotor, tanpa clear dari ketiadaan" >&2
    docker kill "$job_id" >/dev/null 2>&1 || true
    timeout 15 docker wait "$job_id" >/dev/null 2>&1 || true
    docker logs "$job_id" || true
    return 125
  fi
  if [ "$wait_rc" -ne 0 ] || ! printf '%s' "$wait_out" | grep -Eq '^[0-9]+$'; then
    echo "FENCING-GAGAL label=$label generation=$generation docker wait gagal rc=$wait_rc — fence kotor, tanpa clear dari ketiadaan" >&2
    docker logs "$job_id" || true
    return 125
  fi
  exit_code="$wait_out"
  docker logs "$job_id" || true
  case "$exit_code" in
    124|125|126|137)
      echo "FENCING label=$label generation=$generation exit abnormal=$exit_code — tanpa ack positif, fence host+container ditinggalkan kotor sampai clear-verify" >&2
      return "$exit_code";;
  esac
  # Exit normal saja tidak cukup: ack harus cocok persis.
  if ! prl_verify_ack "$ack_dir/ack.json" "$token_hash" "$generation" \
        "$label" "$exit_code" "$ctr_id" "$job_name"; then
    echo "FENCING-GAGAL label=$label generation=$generation exit=$exit_code tetapi ack absen/tidak cocok (token/generasi/label/exit/ID container/job) — fence ditinggalkan kotor" >&2
    return 125
  fi
  local ctr_id_now
  ctr_id_now=$(prl_container_id "$ctr") || ctr_id_now=""
  if [ "$ctr_id_now" != "$ctr_id" ]; then
    echo "FENCING-GAGAL label=$label generation=$generation ID container berubah selama run — fence ditinggalkan kotor" >&2
    return 125
  fi
  if ! docker rm "$job_id" >/dev/null 2>&1; then
    echo "FENCING-GAGAL label=$label generation=$generation job persis ID gagal dihapus — fence ditinggalkan kotor" >&2
    return 125
  fi
  if ! docker exec "$ctr_id" php "$fence_php" clear-host \
        --generation="$generation" --token-hash="$token_hash" \
        --container-id="$ctr_id"; then
    echo "FENCING-GAGAL label=$label generation=$generation clear-host container gagal — fence ditinggalkan kotor" >&2
    return 125
  fi
  prl_archive_ack "$ack_dir/ack.json" "$generation" "$label" "$exit_code"
  rm -rf "$ack_dir"
  prl_clear_host_fence
  echo "$(date -Is) ACK-OK label=$label generation=$generation exit=$exit_code fence dibersihkan sesudah ack cocok"
  return "$exit_code"
}
