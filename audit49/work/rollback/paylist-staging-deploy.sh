#!/bin/bash
# Audit49 P1 — journal durable + pemulihan SIGKILL di tengah
# deploy/rollback (lihat journal_append/--recover-rollback):
# setiap tahap dicatat+fsync di luar webroot sebelum langkah
# berikutnya; deploy berikutnya menolak journal non-terminal;
# recovery memulihkan hash persis dari journal tanpa
# membersihkan fence (clear-verify tetap terpisah).
# Audit46 P1 — rollback off-by-one diperbaiki (lihat rollback()):
# Audit39-P1 D21 — deploy staging single-writer + FENCE + ACK
# (basis Audit38-D21)
# (deV2 + warganet staging). Basis audit35-singlewriter.sh.
# Fence: intent deploy dipasang sebelum menunggu flock; sesudah
# flock, fence host (/var/lock/paylist-staging-fence.host) +
# fence container (paylist_fence.php acquire) diambil SEBELUM
# tulisan apa pun. Fence aktif/kotor = exit 6 FENCE-REFUSED,
# tidak ada yang ditulis. Fence dibersihkan hanya sesudah
# clear-verify membuktikan quiescence container; deploy yang
# dibunuh paksa meninggalkan kedua fence kotor (fail-closed).
# Wajib --fence-php PATH_CONTAINER pada mode container.
#
# Masalah yang dijawab (Audit34 §6 butir 3 + temuan Audit35):
# TIGA lock terpisah yang tidak saling menahan, di host yang sama:
#   1. lock deploy Audit33 : /var/lock/audit33-deploy-dev2.lock (stbjkt)
#      / /var/lock/audit33-deploy-wg.lock (laptopgrt2) — dipakai skrip
#      deploy Audit33, installer berkas baru A34, dan migrasi A34-MT.
#   2. lock deploy Audit34 : /var/lock/audit34-deploy-dev2.lock — NAMA
#      BERBEDA dari Audit33, dipakai salinan skrip deploy klaim-resi.
#      Akibat nyata 11 Des 2026: run A34 dan run A34-MT mendeploy ke deV2
#      yang sama pada 17:04 dan 17:18 WIB tanpa lock bersama; beruntung
#      perubahan MT aditif dan berbasis patch A34, tetapi pola ini
#      melanggar aturan 7 Des (cek pekerjaan lain sebelum menimpa) dan
#      akan menimpa diam-diam bila kedua run menyentuh berkas yang sama.
#   3. lock cron worker + watchdog : /var/lock/dev2-effect-worker.lock +
#      /var/lock/dev2-a34-watchdog.lock (dan padanan wg-staging-*) —
#      dipakai cron tiap menit dan ditahan drive harness selama uji,
#      tetapi TIDAK menahan deploy apa pun, dan deploy TIDAK menahan
#      cron: deploy bisa mendarat di tengah flush worker, dan harness
#      bisa menguji berkas yang sedang diganti deploy paralel.
#
# Skrip ini menggantikan ketiganya dengan SATU lock bersama per host:
#   /var/lock/paylist-staging-singlewriter.lock
# Satu flock di HOST mencakup SELURUH urutan deploy (cek SHA live ->
# backup .bak di luar webroot -> stage -> php -l www-data -> rename
# atomik -> chmod 644 + owner www-data -> smoke). Lock yang sama dipakai
# migrasi, pemasang berkas baru, drive harness, dan cron worker +
# watchdog (flock -n: tick cron dilewati bila deploy/harness memegang
# lock). Nama lock lama DITOLAK tegas oleh skrip ini (exit 2) supaya
# tidak ada lagi yang tidak sengaja memakai jalur lama.
#
# Mode:
#   deploy     : berkas yang SUDAH ADA di live; SHA basis wajib cocok
#                (format spec: rel|sha_live|sha_patch|jalur_patch|include_safe)
#   install-new: berkas BARU (belum ada di live); bila sudah ada dan
#                SHA-nya == SHA patch -> idempotent; bila sudah ada dan
#                berbeda -> SHA-MISMATCH, ABORT. Tanpa .bak (tidak ada
#                live sebelumnya; rollback = hapus berkas baru).
#                (format spec: rel||sha_patch|jalur_patch|include_safe)
#   staging    : --container NAMA (docker exec/docker cp di host staging)
#   lokal      : --local-root DIR (simulasi di VM; smoke dilewati, php -l
#                wajib kecuali --allow-no-php yang HANYA untuk simulasi
#                dan dicatat eksplisit di keluaran)
#
# Kode keluar:
#   0 = DEPLOY-OK / ALREADY-PATCHED (idempotent)
#   1 = gagal di tengah jalan (rollback sudah dicoba; lihat keluaran)
#   2 = pemakaian salah / ditolak jalan di container / php tidak ada /
#       lock lama dipakai
#   3 = LOCK-BUSY (lock dipegang penulis lain; tidak ada yang ditulis)
#   6 = FENCE-REFUSED (fence aktif/kotor; tidak ada yang ditulis)
#   4 = SHA-MISMATCH (SHA live != basis yang diharapkan / berkas baru
#       sudah ada dengan isi berbeda; tidak ada yang ditulis)
#
# Tanpa produksi/merge/pilot/push. Tanpa sentuhan antrean lama.
# Bahasa keluaran: Bahasa Indonesia.
set -uo pipefail

LOCK=""
MODE="deploy"
WAIT=0
CONTAINER=""
LOCAL_ROOT=""
BACKUP_DIR=""
BAK_TAG="audit35"
OWNER="www-data:www-data"
SPEC=""
NO_SMOKE=0
ALLOW_NO_PHP=0
INJECT_FAIL_AT=""
INJECT_FAIL_INDEX=0
INJECT_KILL_AT=""
INJECT_KILL_INDEX=0
RECOVER=0
JOURNAL_DIR=""
JOURNAL_FILE=""
JOURNAL_ACTIVE=0
HOLD=0
SMOKE_URLS=()
AUTH_PROBE=""
FENCE_PHP=""
HOST_FENCE=/var/lock/paylist-staging-fence.host
INTENT=/var/lock/paylist-staging-deploy-intent
FENCE_HELD=0
INTENT_HELD=0
DEPLOY_GEN=""
DEPLOY_TOKEN_HASH=""
DEPLOY_CTR_ID=""
DEPLOY_ACK_DIR=""
DEPLOY_JOB_NAME=""
# Library run host: token+generasi+ack (fail-closed bila hilang).
if [ -f /usr/local/bin/paylist-run-lib.sh ]; then
  # shellcheck source=/usr/local/bin/paylist-run-lib.sh
  . /usr/local/bin/paylist-run-lib.sh
fi

die() { echo "GAGAL: $1" >&2; exit "${2:-1}"; }

while [ $# -gt 0 ]; do
  case "$1" in
    --lock) LOCK="$2"; shift 2;;
    --mode) MODE="$2"; shift 2;;
    --wait) WAIT="$2"; shift 2;;
    --container) CONTAINER="$2"; shift 2;;
    --local-root) LOCAL_ROOT="$2"; shift 2;;
    --backup-dir) BACKUP_DIR="$2"; shift 2;;
    --bak-tag) BAK_TAG="$2"; shift 2;;
    --owner) OWNER="$2"; shift 2;;
    --spec) SPEC="$2"; shift 2;;
    --smoke-url) SMOKE_URLS+=("$2"); shift 2;;
    --auth-probe) AUTH_PROBE="$2"; shift 2;;
    --fence-php) FENCE_PHP="$2"; shift 2;;
    --no-smoke) NO_SMOKE=1; shift;;
    --allow-no-php) ALLOW_NO_PHP=1; shift;;
    --inject-fail-at) INJECT_FAIL_AT="$2"; shift 2;;
    --inject-kill-at) INJECT_KILL_AT="$2"; shift 2;;
    --recover-rollback) RECOVER=1; shift;;
    --journal-dir) JOURNAL_DIR="$2"; shift 2;;
    --hold) HOLD="$2"; shift 2;;  # uji saja: tahan lock N detik sesudah dipegang
    *) die "argumen tidak dikenal: $1" 2;;
  esac
done

[ -n "$LOCK" ] || die "--lock wajib diisi" 2
if [ "$RECOVER" -eq 0 ]; then
[ -n "$BACKUP_DIR" ] || die "--backup-dir wajib diisi" 2
[ -n "$SPEC" ] || die "--spec wajib diisi (deploy: rel|sha_live|sha_patch|jalur_patch|include_safe; install-new: rel||sha_patch|jalur_patch|include_safe)" 2
[ -f "$SPEC" ] || die "spec tidak ditemukan: $SPEC" 2
fi
case "$MODE" in deploy|install-new) ;; *) die "--mode harus deploy atau install-new (diberi: $MODE)" 2;; esac
if [ -n "$CONTAINER" ] && [ -n "$LOCAL_ROOT" ]; then die "--container dan --local-root tidak boleh dipakai bersamaan" 2; fi
if [ -z "$CONTAINER" ] && [ -z "$LOCAL_ROOT" ]; then die "isi salah satu: --container NAMA atau --local-root DIR" 2; fi
if [ -n "$CONTAINER" ] && [ -z "$FENCE_PHP" ]; then die "mode container wajib --fence-php PATH (fence persisten Audit38-D21)" 2; fi

# 0a0. Validasi format smoke/auth-probe (url:code, code 3 digit) dan
# --inject-fail-at SEBELUM intent/lock/fence/tulisan apa pun. Format
# smoke salah adalah pemicu insiden rollback audit44; kini ditolak
# exit 2 tanpa menyentuh live/fence.
for u in "${SMOKE_URLS[@]}" ${AUTH_PROBE:+"$AUTH_PROBE"}; do
  case "$u" in
    http://*:[0-9][0-9][0-9]|https://*:[0-9][0-9][0-9]) ;;
    *) die "format --smoke-url/--auth-probe harus url:code (code 3 digit), diberi: $u" 2;;
  esac
done
if [ -n "$INJECT_FAIL_AT" ]; then
  case "$INJECT_FAIL_AT" in
    *:*)
      INJECT_FAIL_INDEX="${INJECT_FAIL_AT##*:}"
      INJECT_FAIL_AT="${INJECT_FAIL_AT%:*}"
      case "$INJECT_FAIL_INDEX" in ''|*[!0-9]*) die "--inject-fail-at indeks harus angka 1-based: $INJECT_FAIL_AT:$INJECT_FAIL_INDEX" 2;; esac
      [ "$INJECT_FAIL_INDEX" -ge 1 ] || die "--inject-fail-at indeks harus >= 1" 2
      ;;
  esac
  case "$INJECT_FAIL_AT" in
    backup|stage|preflight|prerename|postrename|smoke|rollback-asset) ;;
    *) die "--inject-fail-at tidak dikenal: $INJECT_FAIL_AT (backup|stage|preflight|prerename|postrename|smoke|rollback-asset, opsional :indeks-1based)" 2;;
  esac
fi
# inject_hit TAHAP INDEKS_SPEC_0BASED -> 0 bila injeksi berlaku di titik ini.
inject_hit() {
  [ "$INJECT_FAIL_AT" = "$1" ] || return 1
  [ "$INJECT_FAIL_INDEX" -eq 0 ] && return 0
  [ "$INJECT_FAIL_INDEX" -eq $(($2 + 1)) ]
}
# Audit49 injeksi SIGKILL uji saja: membunuh proses alat sendiri
# (trap EXIT tidak jalan, fence+journal tertinggal persis crash
# nyata). Tanpa flag tidak pernah jalan.
if [ -n "$INJECT_KILL_AT" ]; then
  case "$INJECT_KILL_AT" in
    *:*) INJECT_KILL_INDEX="${INJECT_KILL_AT##*:}"; INJECT_KILL_AT="${INJECT_KILL_AT%:*}";
      case "$INJECT_KILL_INDEX" in ''|*[!0-9]*) die "--inject-kill-at indeks harus angka 1-based" 2;; esac;;
  esac
  case "$INJECT_KILL_AT" in
    phasea|begin|backup|stage|preflight|prerename|postrename|smoke|rollback-begin|rollback-file|deploy-ok) ;;
    *) die "--inject-kill-at tidak dikenal: $INJECT_KILL_AT" 2;;
  esac
fi
maybe_kill() { # $1=tahap $2=indeks spec 0-based (opsional)
  [ "$INJECT_KILL_AT" = "$1" ] || return 0
  if [ "$INJECT_KILL_INDEX" -ne 0 ] && [ "${2:-}" != "" ] && [ "$INJECT_KILL_INDEX" -ne $(($2 + 1)) ]; then return 0; fi
  echo "INJEKSI-KILL: SIGKILL diri di tahap $1 indeks ${2:-} (uji crash audit49)"
  kill -9 $$
}
# --- Journal durable audit49 -------------------------------------
# Satu berkas JSONL per container/lokal di luar webroot. Setiap
# baris di-append + fsync berkas + fsync direktori sebelum
# langkah berikutnya, jadi SIGKILL/power-loss meninggalkan
# tahap terakhir yang terbukti. Baris terakhir yang robek
# (torn write) diabaikan pembaca; baris robek di tengah = korup.
journal_path_init() {
  local dir="$JOURNAL_DIR"
  if [ -z "$dir" ]; then
    if [ -n "$CONTAINER" ]; then dir="/var/lib/paylist-staging-deploy"; else dir="$BACKUP_DIR"; fi
  fi
  mkdir -p "$dir" || die "journal dir tidak bisa dibuat: $dir" 1
  chmod 700 "$dir" 2>/dev/null || true
  if [ -n "$CONTAINER" ]; then JOURNAL_FILE="$dir/journal-$CONTAINER.jsonl"; else JOURNAL_FILE="$dir/journal-local.jsonl"; fi
}
journal_append() { # $1=phase $2=idx $3=rel $4=bak $5=extra
  [ "$JOURNAL_ACTIVE" -eq 1 ] || return 0
  python3 - "$JOURNAL_FILE" "$1" "${2:-}" "${3:-}" "${4:-}" "${5:-}" <<'PYEOF'
import json,os,sys,datetime
path,phase,idx,rel,bak,extra=sys.argv[1:7]
rec={"ts":datetime.datetime.now(datetime.timezone.utc).isoformat(),"phase":phase}
if idx!="": rec["idx"]=int(idx)
if rel: rec["rel"]=rel
if bak: rec["bak"]=bak
if extra: rec["extra"]=extra
with open(path,"a") as fh:
    fh.write(json.dumps(rec)+"\n"); fh.flush(); os.fsync(fh.fileno())
dfd=os.open(os.path.dirname(path) or ".",os.O_DIRECTORY)
try: os.fsync(dfd)
finally: os.close(dfd)
PYEOF
}
journal_state() { # cetak ABSENT|TERMINAL:<phase>|NONTERMINAL:<phase>|CORRUPT
  python3 - "$JOURNAL_FILE" <<'PYEOF'
import json,os,sys
path=sys.argv[1]
if not os.path.exists(path) or os.path.getsize(path)==0:
    print("ABSENT"); raise SystemExit
lines=[l for l in open(path).read().splitlines() if l.strip()]
phases=[]
for i,l in enumerate(lines):
    try: phases.append(json.loads(l)["phase"])
    except Exception:
        if i==len(lines)-1: break
        print("CORRUPT"); raise SystemExit
term={"DEPLOY_OK","ROLLBACK_OK","ABORT_NO_WRITE","RECOVERY_ROLLBACK_OK","RECOVERY_DEPLOY_VERIFIED","RECOVERY_ROLLBACK_VERIFIED"}
last=phases[-1] if phases else "ABSENT"
print(("TERMINAL:" if last in term else "NONTERMINAL:")+last)
PYEOF
}
journal_begin() { # sesudah Fase A: entries+already+live persis
  local entries="" i
  for i in "${!RELS[@]}"; do
    entries+="${i}|${RELS[$i]}|${EXPECTS[$i]}|${PATCHED[$i]}|${ALREADY[$i]}|${LIVE_SHAS[$i]}"$'\n'
  done
  JOURNAL_ACTIVE=1
  J_ENTRIES="$entries" J_MODE="$MODE" J_CONTAINER="$CONTAINER" J_GEN="${DEPLOY_GEN:-}" \
  J_CTRID="${DEPLOY_CTR_ID:-}" J_BACKUP="$BACKUP_DIR" python3 - "$JOURNAL_FILE" <<'PYEOF'
import json,os,sys,datetime
path=sys.argv[1]
entries=[]
for line in os.environ["J_ENTRIES"].splitlines():
    if not line: continue
    idx,rel,exp,pat,already,live=line.split("|")
    entries.append({"idx":int(idx),"rel":rel,"expect":exp,"patch":pat,"already":int(already),"live_before":live})
rec={"ts":datetime.datetime.now(datetime.timezone.utc).isoformat(),"phase":"BEGIN",
     "mode":os.environ["J_MODE"],"container":os.environ["J_CONTAINER"],
     "generation":os.environ["J_GEN"],"container_id":os.environ["J_CTRID"],
     "backup_dir":os.environ["J_BACKUP"],"entries":entries}
with open(path,"w") as fh:
    fh.write(json.dumps(rec)+"\n"); fh.flush(); os.fsync(fh.fileno())
os.chmod(path,0o600)
dfd=os.open(os.path.dirname(path) or ".",os.O_DIRECTORY)
try: os.fsync(dfd)
finally: os.close(dfd)
PYEOF
  echo "JOURNAL-OK: $JOURNAL_FILE BEGIN fsync (${#RELS[@]} berkas, mode $MODE)"
}

journal_repair_torn() {
  # Potong baris terakhir yang robek (torn write saat SIGKILL)
  # sebelum append apa pun, supaya baris robek tidak menjadi
  # korup di tengah sesudah recovery menulis baris baru.
  python3 - "$JOURNAL_FILE" <<'PYEOF'
import json,os,sys
path=sys.argv[1]
data=open(path,"rb").read()
if not data: raise SystemExit
lines=data.split(b"\n")
# baris terakhir non-kosong
idx=len(lines)-1
while idx>=0 and not lines[idx].strip(): idx-=1
if idx<0: raise SystemExit
try:
    json.loads(lines[idx]); raise SystemExit
except Exception:
    pass
keep=b"\n".join(lines[:idx])
if keep: keep+=b"\n"
with open(path,"r+b") as fh:
    fh.truncate(0); fh.write(keep); fh.flush(); os.fsync(fh.fileno())
print("JOURNAL-REPAIR: baris robek terakhir dipotong (%d byte)" % len(lines[idx]))
PYEOF
}
# Audit49 recovery: pulihkan dari journal durable sesudah crash.
# Dipanggil dengan intent+singlewriter lock terpegang. TIDAK
# mengambil fence baru dan TIDAK membersihkan fence lama:
# fence kotor dipertahankan sampai clear-verify terpisah
# membuktikan quiescence+rekonsiliasi. Exit 0 hanya bila hash
# akhir persis terbukti (rollback basis / deploy patch).
recover_from_journal() {
  journal_path_init
  local state; state=$(journal_state)
  echo "RECOVERY: journal=$JOURNAL_FILE state=$state"
  if [ "$state" = "ABSENT" ]; then
    echo "RECOVERY-GAGAL: journal absen/kosong — tidak ada yang dipulihkan, fence dipertahankan, periksa manual/clear-verify"
    return 1
  fi
  if [ "$state" = "CORRUPT" ]; then
    echo "RECOVERY-GAGAL: journal korup di tengah — fence+aset dipertahankan, periksa manual"
    return 1
  fi
  # Identitas journal wajib cocok container + generasi fence.
  local meta
  meta=$(python3 - "$JOURNAL_FILE" <<'PYEOF'
import json,sys
lines=[l for l in open(sys.argv[1]).read().splitlines() if l.strip()]
begin=None
for i,l in enumerate(lines):
    try: rec=json.loads(l)
    except Exception:
        if i==len(lines)-1: break
        raise
    if rec.get("phase")=="BEGIN": begin=rec
if begin is None: print("||"); raise SystemExit
print("%s|%s|%s" % (begin.get("container",""),begin.get("generation",""),begin.get("container_id","")))
PYEOF
) || { echo "RECOVERY-GAGAL: metadata journal tidak terbaca"; return 1; }
  local j_ctr="${meta%%|*}" rest="${meta#*|}"
  local j_gen="${rest%%|*}" j_ctrid="${rest#*|}"
  if [ -n "$CONTAINER" ]; then
    if [ "$j_ctr" != "$CONTAINER" ]; then
      echo "RECOVERY-GAGAL: journal container '$j_ctr' != '$CONTAINER' — ditolak"
      return 1
    fi
    local hf_state; hf_state=$(prl_host_fence_state)
    if [ "$hf_state" = "absent" ]; then
      echo "RECOVERY-GAGAL: fence host absen padahal journal $state — seseorang membersihkan fence di luar prosedur, ditolak fail-closed"
      return 1
    fi
    local hf_gen; hf_gen=$(prl_host_fence_get generation)
    if [ -n "$j_gen" ] && [ "$hf_gen" != "$j_gen" ]; then
      echo "RECOVERY-GAGAL: generasi fence $hf_gen != journal $j_gen — ditolak"
      return 1
    fi
    local cur_id; cur_id=$(prl_container_id "$CONTAINER") || cur_id=""
    if [ -n "$j_ctrid" ] && [ "$cur_id" != "$j_ctrid" ]; then
      echo "RECOVERY-GAGAL: container ID berubah sejak journal — ditolak, periksa manual"
      return 1
    fi
    echo "RECOVERY: identitas cocok container=$CONTAINER generation=$j_gen fence=$hf_state (fence DIPERTAHANKAN)"
  fi
  journal_repair_torn
  JOURNAL_ACTIVE=1
  journal_append RECOVERY_BEGIN "" "" "" "state=$state"
  # Entries tergabung: idx|rel|expect|patch|already|bak|mode
  local entries_tsv
  entries_tsv=$(python3 - "$JOURNAL_FILE" <<'PYEOF'
import json,sys
lines=[l for l in open(sys.argv[1]).read().splitlines() if l.strip()]
begin=None; baks={}
for i,l in enumerate(lines):
    try: rec=json.loads(l)
    except Exception:
        if i==len(lines)-1: break
        raise
    if rec.get("phase")=="BEGIN": begin=rec
    if rec.get("phase") in ("BACKUP_DONE","PRE_RENAME") and rec.get("bak"):
        baks[int(rec["idx"])]=rec["bak"]
for e in begin["entries"]:
    print("|".join([str(e["idx"]),e["rel"],e["expect"],e["patch"],str(e["already"]),
                    baks.get(int(e["idx"]),""),begin.get("mode","")]))
PYEOF
) || { echo "RECOVERY-GAGAL: entries journal tidak terbaca"; return 1; }
  local -a R_IDX=() R_REL=() R_EXP=() R_PAT=() R_ALR=() R_BAK=() R_MODE=()
  local idx rel exp pat alr bak md
  while IFS='|' read -r idx rel exp pat alr bak md; do
    [ -n "$idx" ] || continue
    R_IDX+=("$idx"); R_REL+=("$rel"); R_EXP+=("$exp"); R_PAT+=("$pat")
    R_ALR+=("$alr"); R_BAK+=("$bak"); R_MODE+=("$md")
  done <<EOF_TSV
$entries_tsv
EOF_TSV
  local n=${#R_IDX[@]} ok=1 k
  # Terminal DEPLOY_OK: verifikasi patch, jangan rollback.
  case "$state" in
    TERMINAL:DEPLOY_OK|TERMINAL:RECOVERY_DEPLOY_VERIFIED)
      for ((k=0;k<n;k++)); do
        local live; live="$(c_path "${R_REL[$k]}")"
        local rs; rs="$(c_sha "$live" 2>/dev/null)" || rs="?"
        local st; st="$(c_stat "$live" 2>/dev/null)" || st="?"
        if [ "$rs" != "${R_PAT[$k]}" ]; then
          echo "  recovery-verify ${R_REL[$k]}: sha $rs != patch — TIDAK LENGKAP"; ok=0
        elif [ -n "$CONTAINER" ] && [ "$st" != "644 www-data:www-data" ]; then
          echo "  recovery-verify ${R_REL[$k]}: mode/owner $st — TIDAK LENGKAP"; ok=0
        else
          echo "  recovery-verify ${R_REL[$k]}: sha patch persis mode/owner $st"
        fi
      done
      if [ "$ok" -eq 1 ]; then
        journal_append RECOVERY_DEPLOY_VERIFIED "" "" "" ""
        echo "RECOVERY-OK: deploy terbukti utuh dari journal; fence DIPERTAHANKAN sampai clear-verify"
        return 0
      fi
      journal_append RECOVERY_INCOMPLETE "" "" "" "deploy-verify"
      echo "RECOVERY-TIDAK-LENGKAP: fence+aset dipertahankan"
      return 1
      ;;
  esac
  # Selain itu: rollback ke basis persis pra-deploy, urutan terbalik.
  # Berlaku juga terminal ROLLBACK_OK (verifikasi ulang idempoten).
  for ((k=n-1;k>=0;k--)); do
    idx="${R_IDX[$k]}"; rel="${R_REL[$k]}"; exp="${R_EXP[$k]}"
    pat="${R_PAT[$k]}"; alr="${R_ALR[$k]}"; bak="${R_BAK[$k]}"; md="${R_MODE[$k]}"
    local name="${rel##*/}"
    local dir="${rel%/*}"; [ "$dir" = "$rel" ] && dir=""
    local live="$(c_path "$rel")"
    local tmp="$(c_path "${dir:+$dir/}.${name}.a35tmp")"
    c_rm_f "$tmp"
    if [ -n "$CONTAINER" ]; then
      docker exec "$CONTAINER" rm -f "/tmp/a35-${name}.new" "/tmp/a35-${name}.rb" 2>/dev/null || true
    fi
    if [ "$alr" = "1" ]; then
      local rs; rs="$(c_sha "$live" 2>/dev/null)" || rs="?"
      if [ "$rs" = "$pat" ]; then
        echo "  recovery $rel: already-patched pra-deploy, dibiarkan persis"
        journal_append ROLLBACK_FILE_OK "$idx" "$rel" "$bak" "already"
      else
        echo "  recovery $rel: already-patched berubah ($rs) — TIDAK ditimpa, manual"; ok=0
        journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "$bak" "already-changed"
      fi
      continue
    fi
    if [ "$md" = "install-new" ]; then
      if ! c_exists "$live"; then
        echo "  recovery $rel: berkas baru sudah absen"
        journal_append ROLLBACK_FILE_OK "$idx" "$rel" "" "absent"
      else
        local rs; rs="$(c_sha "$live" 2>/dev/null)" || rs="?"
        if [ "$rs" = "$pat" ]; then
          c_rm_f "$live"
          if c_exists "$live"; then
            echo "  recovery $rel: hapus berkas baru GAGAL"; ok=0
            journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "" "delete"
          else
            echo "  recovery $rel: berkas baru dihapus (kembali belum ada)"
            journal_append ROLLBACK_FILE_OK "$idx" "$rel" "" "deleted"
          fi
        else
          echo "  recovery $rel: isi bukan patch ($rs) — TIDAK dihapus, manual"; ok=0
          journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "" "unknown-content"
        fi
      fi
      continue
    fi
    # mode deploy
    local rs; rs="$(c_sha "$live" 2>/dev/null)" || rs="?"
    local st; st="$(c_stat "$live" 2>/dev/null)" || st="?"
    if [ "$rs" = "$exp" ] && { [ -z "$CONTAINER" ] || [ "$st" = "644 www-data:www-data" ]; }; then
      echo "  recovery $rel: sha sudah basis persis mode/owner $st"
      journal_append ROLLBACK_FILE_OK "$idx" "$rel" "$bak" "already-basis"
      continue
    fi
    if [ -z "$bak" ]; then
      echo "  recovery $rel: live bukan basis ($rs) dan journal tanpa aset .bak terverifikasi — TIDAK ditimpa, manual"; ok=0
      journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "" "no-bak"
      continue
    fi
    local bs; bs="$(sha256sum "$bak" 2>/dev/null | cut -d' ' -f1)" || bs=""
    if [ "$bs" != "$exp" ]; then
      echo "  recovery $rel: aset .bak sha != basis (${bs:-hilang}) — live TIDAK ditimpa, aset dipertahankan"; ok=0
      journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "$bak" "bak-sha"
      continue
    fi
    if [ -n "$CONTAINER" ]; then
      docker cp "$bak" "$CONTAINER:/tmp/a35-${name}.rb" && \
      docker exec "$CONTAINER" sh -c "cp /tmp/a35-${name}.rb \"\$1\" && chown $OWNER \"\$1\" && chmod 644 \"\$1\" && mv \"\$1\" \"\$2\" && rm -f /tmp/a35-${name}.rb" _ "$tmp" "$live" || ok=0
    else
      cp "$bak" "$tmp" && chown "$OWNER" "$tmp" && chmod 644 "$tmp" && mv "$tmp" "$live" || ok=0
    fi
    rs="$(c_sha "$live" 2>/dev/null)" || rs="?"
    st="$(c_stat "$live" 2>/dev/null)" || st="?"
    if [ "$rs" != "$exp" ]; then
      echo "  recovery $rel: sha kembali basis = TIDAK ($rs)"; ok=0
      journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "$bak" "sha"
    elif [ -n "$CONTAINER" ] && [ "$st" != "644 www-data:www-data" ]; then
      echo "  recovery $rel: sha basis tapi mode/owner $st"; ok=0
      journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "$bak" "mode"
    else
      echo "  recovery $rel: sha kembali basis = ya mode/owner $st"
      journal_append ROLLBACK_FILE_OK "$idx" "$rel" "$bak" "restored"
    fi
  done
  if [ "$ok" -eq 1 ]; then
    journal_append RECOVERY_ROLLBACK_OK "" "" "" ""
    echo "RECOVERY-OK: rollback dari journal persis basis; fence DIPERTAHANKAN sampai clear-verify"
    return 0
  fi
  journal_append ROLLBACK_INCOMPLETE "" "" "" "recovery"
  echo "RECOVERY-TIDAK-LENGKAP: fence+aset+journal dipertahankan, recovery boleh diulang sesudah perbaikan manual"
  return 1
}

# 0a. Tolak jalan di dalam container: lock harus di host.
if [ -f /.dockerenv ]; then
  die "DITOLAK: skrip ini jalan di dalam container — lock harus dipegang di HOST (cron worker jalan di host)" 2
fi
case "$LOCK" in
  /var/lock/*|/tmp/*) ;;
  *) die "lock harus di /var/lock/ atau /tmp/ (host), bukan $LOCK" 2;;
esac
# 0b. Tolak lock lama (Audit33/Audit34/MT): satu-satunya lock yang sah
# adalah lock bersama. Ini mencegah terulangnya tabrakan 11 Des 2026
# (dua skrip deploy dengan nama lock berbeda yang tidak saling menahan).
case "$(basename "$LOCK")" in
  audit33-deploy-*.lock|audit34-deploy-*.lock|dev2-effect-worker.lock|wg-staging-effect-worker.lock|dev2-a34-watchdog.lock|wg-staging-a34-watchdog.lock)
    die "DITOLAK: $LOCK adalah lock LAMA yang sudah digantikan — pakai lock bersama /var/lock/paylist-staging-singlewriter.lock" 2;;
esac

# --- Lapisan eksekusi: container (docker) atau lokal (filesystem) --------
# c_path REL -> jalur container /var/www/html/REL atau lokal $LOCAL_ROOT/REL
c_path() { if [ -n "$CONTAINER" ]; then printf '/var/www/html/%s' "$1"; else printf '%s/%s' "$LOCAL_ROOT" "$1"; fi; }
c_sha()  { if [ -n "$CONTAINER" ]; then docker exec "$CONTAINER" sha256sum "$1" | cut -d' ' -f1; else sha256sum "$1" | cut -d' ' -f1; fi; }
c_exists() { if [ -n "$CONTAINER" ]; then docker exec "$CONTAINER" test -e "$1"; else test -e "$1"; fi; }
c_stat() { if [ -n "$CONTAINER" ]; then docker exec "$CONTAINER" stat -c '%a %U:%G' "$1"; else stat -c '%a %U:%G' "$1"; fi; }
c_cp_tmp_to_stage() { # $1=patch_tmp $2=stage
  if [ -n "$CONTAINER" ]; then docker exec "$CONTAINER" sh -c "cp \"\$1\" \"\$2\" && chown $OWNER \"\$2\" && chmod 644 \"\$2\"" _ "$1" "$2";
  else cp "$1" "$2" && chown "$OWNER" "$2" && chmod 644 "$2"; fi; }
c_mv() { if [ -n "$CONTAINER" ]; then docker exec "$CONTAINER" mv "$1" "$2"; else mv "$1" "$2"; fi; }
c_rm_f() { if [ -n "$CONTAINER" ]; then docker exec "$CONTAINER" rm -f "$1" 2>/dev/null || true; else rm -f "$1" 2>/dev/null || true; fi; }
c_phplint() { # $1=jalur; return 0 bila bersih. Dijalankan sebagai www-data bila container.
  if [ -n "$CONTAINER" ]; then docker exec -u www-data "$CONTAINER" php -l "$1";
  else php -l "$1"; fi; }
c_test_readable() { # sebagai www-data bila container
  if [ -n "$CONTAINER" ]; then docker exec -u www-data "$CONTAINER" test -r "$1";
  else test -r "$1"; fi; }
c_include() { # $1=jalur; hanya untuk berkas include-safe
  if [ -n "$CONTAINER" ]; then docker exec -u www-data "$CONTAINER" php -r "require \"$1\"; echo \"INCLUDE-OK\";";
  else php -r "require \"$1\"; echo \"INCLUDE-OK\";"; fi; }
c_cp_patch_in() { # $1=host_tmp $2=container_tmp (staging saja)
  docker cp "$1" "$CONTAINER:$2"; }

# --- 1. Ambil lock BERSAMA di host; mencakup SELURUH urutan sampai smoke ---
mkdir -p "$(dirname "$LOCK")"
fence_cleanup() {
  local deploy_rc=$?
  if [ "$FENCE_HELD" -eq 1 ] && [ -n "$CONTAINER" ]; then
    # Ack deploy hanya untuk penyelesaian terverifikasi tanpa
    # efek tak pasti: exit 0 (sukses/idempotent) atau 4
    # (SHA-MISMATCH, tidak ada yang ditulis). Exit lain/timeout/
    # dibunuh = TANPA ack, fence kotor sampai clear-verify
    # isolasi+rekonsiliasi. Ketiadaan tidak pernah clear.
    case "$deploy_rc" in
      0|4)
        if command -v prl_verify_ack >/dev/null 2>&1 && [ -n "$DEPLOY_ACK_DIR" ]; then
          mkdir -p "$DEPLOY_ACK_DIR"
          python3 - "$DEPLOY_ACK_DIR/ack.json" "$DEPLOY_TOKEN_HASH" "$DEPLOY_GEN" \
              "$deploy_rc" "$DEPLOY_CTR_ID" "$DEPLOY_JOB_NAME" <<'PYEOF'
import json,os,sys
path,token_hash,gen,exitc,ctrid,job=sys.argv[1:7]
ack={"v":39,"token_hash":token_hash,"generation":int(gen),"label":"deploy",
     "exit":int(exitc),"container_id":ctrid,"job_name":job,
     "verified_quiescence":1}
tmp=f"{path}.tmp{os.getpid()}"
with open(tmp,"w") as fh:
    fh.write(json.dumps(ack)+"\n"); fh.flush(); os.fsync(fh.fileno())
os.rename(tmp,path)
PYEOF
          if prl_verify_ack "$DEPLOY_ACK_DIR/ack.json" "$DEPLOY_TOKEN_HASH" \
               "$DEPLOY_GEN" deploy "$deploy_rc" "$DEPLOY_CTR_ID" "$DEPLOY_JOB_NAME" \
             && docker exec "$CONTAINER" php "$FENCE_PHP" clear-host \
                  --generation="$DEPLOY_GEN" --token-hash="$DEPLOY_TOKEN_HASH" \
                  --container-id="$DEPLOY_CTR_ID"; then
            prl_archive_ack "$DEPLOY_ACK_DIR/ack.json" "$DEPLOY_GEN" deploy "$deploy_rc"
            rm -rf "$DEPLOY_ACK_DIR"
            prl_clear_host_fence
            echo "FENCE-CLEARED deploy ack terverifikasi generation=$DEPLOY_GEN exit=$deploy_rc"
          else
            echo "FENCING-GAGAL deploy: ack/clear-host gagal — fence host+container ditinggalkan kotor"
          fi
        else
          echo "FENCING-GAGAL deploy: library ack tidak tersedia — fence ditinggalkan kotor"
        fi
        ;;
      *)
        echo "FENCING deploy exit=$deploy_rc abnormal — tanpa ack, fence host+container ditinggalkan kotor sampai clear-verify isolasi+rekonsiliasi"
        ;;
    esac
  fi
  if [ "$INTENT_HELD" -eq 1 ]; then rm -f "$INTENT"; fi
  flock -u 9 2>/dev/null; exec 9>&-
  echo "LOCK-LEPAS: $LOCK"
}
trap fence_cleanup EXIT
if [ -n "$CONTAINER" ]; then
  printf 'deploy pid=%s started=%s\n' "$$" "$(date -Is)" > "$INTENT"
  INTENT_HELD=1
  echo "INTENT-OK: $INTENT dipasang (tick cron dilewati selagi deploy menunggu)"
fi
exec 9>"$LOCK"
if [ "$WAIT" -gt 0 ]; then
  if ! flock -w "$WAIT" 9; then echo "LOCK-BUSY: $LOCK dipegang penulis lain sesudah menunggu ${WAIT} dtk — ditolak bersih, tidak ada yang ditulis"; exit 3; fi
else
  if ! flock -n 9; then echo "LOCK-BUSY: $LOCK dipegang penulis lain — ditolak bersih, tidak ada yang ditulis"; exit 3; fi
fi
echo "LOCK-OK: $LOCK dipegang (pid $$, host $(hostname), mode $MODE)"
# Audit49: journal non-terminal = crash sebelumnya belum
# dipulihkan; deploy baru DITOLAK sampai --recover-rollback.
journal_path_init
if [ "$RECOVER" -eq 1 ]; then
  if [ -n "$CONTAINER" ]; then command -v prl_run_job >/dev/null 2>&1 || die "paylist-run-lib.sh tidak tersedia — recovery ditolak fail-closed" 6; fi
  recover_from_journal
  exit $?
fi
jstate=$(journal_state)
case "$jstate" in
  NONTERMINAL:*|CORRUPT)
    echo "RECOVERY-REQUIRED: journal $JOURNAL_FILE state=$jstate — deploy ditolak, jalankan --recover-rollback dulu (fence/aset dipertahankan)"
    exit 7;;
esac
# Fence persisten: diambil sesudah flock, SEBELUM tulisan apa pun.
if [ -n "$CONTAINER" ]; then
  command -v prl_run_job >/dev/null 2>&1 || die "paylist-run-lib.sh tidak tersedia — deploy ditolak fail-closed" 6
  hf_state=$(prl_host_fence_state)
  if [ "$hf_state" != "absent" ]; then
    echo "FENCE-REFUSED deploy: fence host $hf_state generation=$(prl_host_fence_get generation) label=$(prl_host_fence_get label) — tidak ada yang ditulis; clear-verify dulu"
    exit 6
  fi
  if ! docker exec "$CONTAINER" php "$FENCE_PHP" status >/dev/null 2>&1; then
    echo "FENCE-REFUSED deploy: fence container aktif/rusak/tidak terbukti absen — tidak ada yang ditulis; clear-verify dulu"
    exit 6
  fi
  DEPLOY_CTR_ID=$(prl_container_id "$CONTAINER") || die "ID container $CONTAINER tidak terbukti persis — deploy ditolak" 6
  DEPLOY_GEN=$(prl_next_generation) || die "berkas generasi rusak/tak terbaca — deploy ditolak fail-closed" 6
  deploy_token=$(prl_new_token)
  DEPLOY_TOKEN_HASH=$(prl_sha256 "$deploy_token")
  DEPLOY_JOB_NAME="host-deploy-$DEPLOY_GEN"
  DEPLOY_ACK_DIR="$PRL_ACK_ROOT/gen-$DEPLOY_GEN"
  mkdir -p "$DEPLOY_ACK_DIR"
  PRL_F_TOKEN_HASH="$DEPLOY_TOKEN_HASH" PRL_F_GENERATION="$DEPLOY_GEN" \
  PRL_F_LABEL=deploy PRL_F_CONTAINER="$CONTAINER" \
  PRL_F_CONTAINER_ID="$DEPLOY_CTR_ID" PRL_F_JOB_NAME="$DEPLOY_JOB_NAME" \
  PRL_F_JOB_ID="" PRL_F_ACK_DIR="$DEPLOY_ACK_DIR" PRL_F_START_BY=0 \
  PRL_F_STATE=running PRL_F_STARTED_AT="$(date -Is)" prl_write_host_fence || {
    echo "FENCE-REFUSED deploy: balapan ambil fence host — tidak ada yang ditulis"
    exit 6
  }
  if ! docker exec "$CONTAINER" php "$FENCE_PHP" acquire --label=deploy \
        --generation="$DEPLOY_GEN" --token-hash="$DEPLOY_TOKEN_HASH" \
        --container-id="$DEPLOY_CTR_ID" --job-name="$DEPLOY_JOB_NAME"; then
    echo "FENCING-GAGAL deploy: fence container gagal diambil — fence host ditinggalkan kotor (fail-closed)"
    exit 6
  fi
  FENCE_HELD=1
  echo "FENCE-OK: fence host+container dipegang deploy generation=$DEPLOY_GEN"
fi
if [ "$HOLD" -gt 0 ]; then echo "HOLD-UJI: menahan lock ${HOLD} dtk (simulasi saja)"; sleep "$HOLD"; fi

# php wajib ada kecuali simulasi lokal yang mengizinkan secara eksplisit.
if ! command -v php >/dev/null 2>&1 && [ -z "$CONTAINER" ]; then
  if [ "$ALLOW_NO_PHP" -eq 1 ]; then
    echo "PERINGATAN-SIMULASI: php tidak tersedia di VM — gerbang php -l TIDAK DIJALANKAN pada simulasi ini (di staging gerbang ini WAJIB dan gagal tertutup bila php hilang)"
  else
    die "php tidak ditemukan — gerbang php -l tidak bisa dijalankan (pakai --allow-no-php hanya untuk simulasi lokal)" 2
  fi
fi

# --- Baca spec -------------------------------------------------------------
declare -a RELS EXPECTS PATCHED PATCHTMP SAFES
while IFS='|' read -r rel exp pat pt safe; do
  [ -z "$rel" ] && continue
  case "$rel" in \#*) continue;; esac
  if [ "$MODE" = "deploy" ] && [ -z "$exp" ]; then die "mode deploy: $rel tanpa sha_live basis (spec: rel|sha_live|sha_patch|jalur_patch|include_safe)" 2; fi
  if [ "$MODE" = "install-new" ] && [ -n "$exp" ]; then die "mode install-new: $rel mengisi sha_live (harus kosong: rel||sha_patch|jalur_patch|include_safe)" 2; fi
  RELS+=("$rel"); EXPECTS+=("$exp"); PATCHED+=("$pat"); PATCHTMP+=("$pt"); SAFES+=("$safe")
done < "$SPEC"
N=${#RELS[@]}
[ "$N" -gt 0 ] || die "spec kosong: $SPEC" 2
echo "SPEC: $N berkas (mode $MODE)"

# --- Fase A: verifikasi SHA live SEMUA berkas SEBELUM tulisan apa pun ------
declare -a LIVE_SHAS ALREADY
for i in "${!RELS[@]}"; do
  live="$(c_path "${RELS[$i]}")"
  if [ "$MODE" = "install-new" ] && ! c_exists "$live"; then
    LIVE_SHAS[$i]=""
    ALREADY[$i]=0
    echo "[A] ${RELS[$i]}: live BELUM ADA (berkas baru, akan dipasang)"
    continue
  fi
  s="$(c_sha "$live")" || die "tidak bisa membaca sha live ${RELS[$i]}" 1
  LIVE_SHAS[$i]="$s"
  if [ "$s" = "${PATCHED[$i]}" ]; then
    st="$(c_stat "$live")"
    [ "$st" = "644 www-data:www-data" ] || [ -n "$LOCAL_ROOT" ] || die "${RELS[$i]} sudah patch tapi mode/owner $st bukan 644 www-data:www-data" 1
    ALREADY[$i]=1
    echo "[A] ${RELS[$i]}: live SUDAH patch ${s:0:12}… (idempotent, dilewati)"
  elif [ "$MODE" = "install-new" ]; then
    echo "SHA-MISMATCH: ${RELS[$i]} SUDAH ADA dengan sha live ${s} != sha patch ${PATCHED[$i]} (mode install-new menolak menimpa) — ABORT, live tidak tersentuh"
    exit 4
  elif [ "$s" = "${EXPECTS[$i]}" ]; then
    ALREADY[$i]=0
    echo "[A] ${RELS[$i]}: sha live cocok basis ${s:0:12}…"
  else
    echo "SHA-MISMATCH: ${RELS[$i]} sha live ${s} != basis yang diharapkan ${EXPECTS[$i]} (kemungkinan penulis lain sudah mendarat) — ABORT, live tidak tersentuh"
    exit 4
  fi
done

maybe_kill phasea
# Arsipkan journal terminal sebelumnya, lalu BEGIN durable.
if [ -s "$JOURNAL_FILE" ]; then mv "$JOURNAL_FILE" "$JOURNAL_FILE.archive-$(date +%Y%m%d%H%M%S)-$$"; fi
journal_begin
maybe_kill begin
# --- Fase B: deploy per berkas ---------------------------------------------
mkdir -p "$BACKUP_DIR"
declare -a DEPLOYED_IDX=() DEPLOYED_BAK=()
rollback() {
  echo "== ROLLBACK (${#DEPLOYED_IDX[@]} berkas) =="
  journal_append ROLLBACK_BEGIN "" "" "" "files=${#DEPLOYED_IDX[@]}"
  maybe_kill rollback-begin
  # Bersihkan stage temp yang tertinggal (gagal di tengah fase B).
  for i in "${!RELS[@]}"; do
    local r="${RELS[$i]}" n="${RELS[$i]##*/}" d="${RELS[$i]%/*}"
    [ "$d" = "$r" ] && d=""
    c_rm_f "$(c_path "${d:+$d/}.${n}.a35tmp")"
    if [ -n "$CONTAINER" ]; then
      docker exec "$CONTAINER" rm -f "/tmp/a35-${n}.new" "/tmp/a35-${n}.rb" 2>/dev/null || true
    fi
  done
  local ok=1
  for ((k=${#DEPLOYED_IDX[@]}-1; k>=0; k--)); do
    # Audit46 (akar off-by-one audit44): i WAJIB di-assign pada
    # pernyataan local TERPISAH sebelum rel/name diekspansi. Dalam
    # satu pernyataan `local i=... rel="${RELS[$i]}"`, ekspansi $i
    # memakai nilai LAMA (sisa loop sebelumnya), sehingga rel/name
    # bergeser satu berkas: berkas pertama tidak pernah dipulihkan
    # dan verifikasi membandingkan sha terhadap basis berkas lain
    # lalu mengklaim "ya" palsu (ROLLBACK-OK bohong).
    local i="${DEPLOYED_IDX[$k]}"
    local rel="${RELS[$i]}"
    local name="${rel##*/}"
    local dir="${rel%/*}"; [ "$dir" = "$rel" ] && dir=""
    local live="$(c_path "$rel")"
    local tmp="$(c_path "${dir:+$dir/}.${name}.a35tmp")"
    local bak="${DEPLOYED_BAK[$k]}"
    # Bersihkan sisa temp patch/rollback di /tmp container.
    if [ -n "$CONTAINER" ]; then
      docker exec "$CONTAINER" rm -f "/tmp/a35-${name}.new" "/tmp/a35-${name}.rb" 2>/dev/null || true
    fi
    if [ -z "$bak" ]; then
      # install-new: tidak ada live sebelumnya — hapus berkas baru.
      c_rm_f "$live"
      if c_exists "$live"; then echo "  rollback $rel: hapus berkas baru = TIDAK — PERLU PENANGANAN MANUAL"; ok=0;
      else echo "  rollback $rel: berkas baru dihapus (kembali belum ada)"; fi
      journal_append ROLLBACK_FILE_DONE "$i" "$rel" "" "install-new"
      maybe_kill rollback-file "$i"
      continue
    fi
    # Aset rollback diverifikasi SEBELUM menimpa live: .bak hilang/
    # rusak tidak boleh menimpa live; aset + fence dipertahankan
    # (exit abnormal tanpa ack) sampai pemulihan manual terverifikasi.
    local bs; bs="$(sha256sum "$bak" 2>/dev/null | cut -d' ' -f1)" || bs=""
    if [ "$bs" != "${EXPECTS[$i]}" ]; then
      echo "  rollback $rel: aset .bak sha != basis (${bs:-hilang}) — live TIDAK ditimpa, aset dipertahankan, PERLU PENANGANAN MANUAL"
      ok=0
      journal_append ROLLBACK_FILE_FAIL "$i" "$rel" "$bak" "bak-sha"
      maybe_kill rollback-file "$i"
      continue
    fi
    if [ -n "$CONTAINER" ]; then
      docker cp "$bak" "$CONTAINER:/tmp/a35-${name}.rb" && \
      docker exec "$CONTAINER" sh -c "cp /tmp/a35-${name}.rb \"\$1\" && chown $OWNER \"\$1\" && chmod 644 \"\$1\" && mv \"\$1\" \"\$2\" && rm -f /tmp/a35-${name}.rb" _ "$tmp" "$live" || ok=0
    else
      cp "$bak" "$tmp" && chown "$OWNER" "$tmp" && chmod 644 "$tmp" && mv "$tmp" "$live" || ok=0
    fi
    local rs; rs="$(c_sha "$live")" || rs="?"
    local st; st="$(c_stat "$live")" || st="?"
    if [ "$rs" != "${EXPECTS[$i]}" ]; then
      echo "  rollback $rel: sha kembali basis = TIDAK ($rs) — PERLU PENANGANAN MANUAL"; ok=0
    elif [ -n "$CONTAINER" ] && [ "$st" != "644 www-data:www-data" ]; then
      echo "  rollback $rel: sha kembali basis = ya TAPI mode/owner $st bukan 644 www-data:www-data — PERLU PENANGANAN MANUAL"; ok=0
    else
      echo "  rollback $rel: sha kembali basis = ya mode/owner $st"
    fi
    journal_append ROLLBACK_FILE_DONE "$i" "$rel" "$bak" ""
    maybe_kill rollback-file "$i"
  done
  if [ "$ok" -eq 1 ]; then journal_append ROLLBACK_OK "" "" "" ""; else journal_append ROLLBACK_INCOMPLETE "" "" "" ""; fi
  [ "$ok" -eq 1 ] && echo "ROLLBACK-OK" || echo "ROLLBACK-TIDAK-LENGKAP"
}
fail() {
  echo "GAGAL: $*"
  # Injeksi uji saja: rusak aset .bak berkas spec ke-N tepat sebelum
  # rollback, membuktikan rollback menolak aset tak terverifikasi dan
  # fence/aset dipertahankan. Tanpa flag ini tidak pernah jalan.
  if [ "$INJECT_FAIL_AT" = "rollback-asset" ] && [ "${#DEPLOYED_BAK[@]}" -gt 0 ]; then
    local bi=0
    [ "$INJECT_FAIL_INDEX" -ge 1 ] && bi=$((INJECT_FAIL_INDEX - 1))
    if [ -n "${DEPLOYED_BAK[$bi]:-}" ]; then
      echo "INJEKSI-UJI: merusak aset rollback ${DEPLOYED_BAK[$bi]}"
      printf 'a46-injeksi-aset-rusak\n' > "${DEPLOYED_BAK[$bi]}"
    fi
  fi
  rollback
  exit 1
}

for i in "${!RELS[@]}"; do
  [ "${ALREADY[$i]}" -eq 1 ] && continue
  rel="${RELS[$i]}"; name="${rel##*/}"
  dir="${rel%/*}"; [ "$dir" = "$rel" ] && dir=""
  live="$(c_path "$rel")"
  tmp="$(c_path "${dir:+$dir/}.${name}.a35tmp")"
  echo "[B] $rel"
  bak=""
  if [ "$MODE" = "deploy" ]; then
    # B1. Backup .bak di LUAR webroot; jangan timpa backup run lain yang sha-nya beda.
    bak="$BACKUP_DIR/${name}.bak-$(date +%Y%m%d)-$BAK_TAG"
    bak_n=0
    while [ -f "$bak" ]; do
      bs="$(sha256sum "$bak" | cut -d' ' -f1)"
      [ "$bs" = "${LIVE_SHAS[$i]}" ] && break
      bak_n=$((bak_n + 1))
      bak="$BACKUP_DIR/${name}.bak-$(date +%Y%m%d)-$BAK_TAG-$$-$i-$bak_n"
      echo "  [B1] nama .bak sudah ada milik lain — pakai $bak"
    done
    if [ ! -f "$bak" ]; then
      if [ -n "$CONTAINER" ]; then docker cp "$CONTAINER:$live" "$bak" || fail "docker cp backup gagal untuk $rel"; else cp "$live" "$bak" || fail "cp backup gagal untuk $rel"; fi
    fi
    bs="$(sha256sum "$bak" | cut -d' ' -f1)"
    [ "$bs" = "${LIVE_SHAS[$i]}" ] || fail "sha backup $bak != sha live untuk $rel"
    echo "  [B1] backup $bak sha cocok live"
    journal_append BACKUP_DONE "$i" "$rel" "$bak" ""
    maybe_kill backup "$i"
  else
    echo "  [B1] install-new: tanpa .bak (tidak ada live sebelumnya; rollback = hapus berkas)"
    journal_append BACKUP_DONE "$i" "$rel" "" "install-new"
    maybe_kill backup "$i"
  fi
  if inject_hit backup "$i"; then fail "injeksi-kegagalan sesudah backup B1 (uji rollback)"; fi
  # B2. Stage patch sebagai .a35tmp di direktori yang sama + izin benar SEBELUM rename.
  if [ -n "$CONTAINER" ]; then
    [ -f "${PATCHTMP[$i]}" ] || fail "patch host tidak ditemukan: ${PATCHTMP[$i]}"
    c_cp_patch_in "${PATCHTMP[$i]}" "/tmp/a35-${name}.new" || fail "docker cp patch gagal untuk $rel"
    c_cp_tmp_to_stage "/tmp/a35-${name}.new" "$tmp" || fail "stage gagal untuk $rel"
  else
    c_cp_tmp_to_stage "${PATCHTMP[$i]}" "$tmp" || fail "stage gagal untuk $rel"
  fi
  ss="$(c_sha "$tmp")"
  [ "$ss" = "${PATCHED[$i]}" ] || fail "sha stage $rel ($ss) != sha patch (${PATCHED[$i]})"
  echo "  [B2] stage $tmp sha cocok patch ${ss:0:12}… 644 $OWNER"
  journal_append STAGED "$i" "$rel" "$bak" ""
  maybe_kill stage "$i"
  if inject_hit stage "$i"; then fail "injeksi-kegagalan sesudah stage B2 (uji rollback)"; fi
  # B3. Preflight sebagai www-data SEBELUM rename.
  if inject_hit preflight "$i"; then fail "injeksi-kegagalan di preflight (uji rollback)"; fi
  if command -v php >/dev/null 2>&1 || [ -n "$CONTAINER" ]; then
    out="$(c_phplint "$tmp" 2>&1)" || fail "php -l www-data GAGAL untuk $rel: $out"
    case "$out" in *"No syntax errors"*) ;; *) fail "php -l tanpa 'No syntax errors' untuk $rel: $out";; esac
    c_test_readable "$tmp" || fail "www-data TIDAK bisa membaca stage $rel"
    if [ "${SAFES[$i]}" = "1" ]; then
      out="$(c_include "$tmp" 2>&1)" || fail "include www-data GAGAL untuk $rel: $out"
      case "$out" in *"INCLUDE-OK"*) ;; *) fail "include tanpa INCLUDE-OK untuk $rel: $out";; esac
      echo "  [B3] preflight www-data OK: php -l + test -r + include"
    else
      echo "  [B3] preflight www-data OK: php -l + test -r (include di-skip: efek samping top-level)"
    fi
  else
    echo "  [B3] preflight DILEWATI (simulasi tanpa php — lihat PERINGATAN-SIMULASI di atas)"
  fi
  journal_append PREFLIGHT_OK "$i" "$rel" "$bak" ""
  maybe_kill preflight "$i"
  # B4. Recheck tepat sebelum mv (anti-timpa walau lock dipegang).
  if [ "$MODE" = "install-new" ] && [ -z "${LIVE_SHAS[$i]}" ]; then
    c_exists "$live" && fail "live $rel MUNCUL sebelum mv (ditulis dari luar lock) — ABORT"
  else
    rs="$(c_sha "$live")"
    [ "$rs" = "${EXPECTS[$i]}" ] || fail "SHA live $rel berubah sebelum mv ($rs != ${EXPECTS[$i]}) — kemungkinan ada yang menulis di luar lock"
  fi
  if inject_hit prerename "$i"; then fail "injeksi-kegagalan sebelum rename (uji rollback)"; fi
  # Audit46: daftarkan ke daftar rollback SEBELUM rename, supaya
  # kegagalan rename/verifikasi sesudah rename (sha/mode) ikut
  # memulihkan berkas ini. Sebelumnya pendaftaran sesudah verifikasi
  # membuat berkas yang gagal verifikasi tertinggal live.
  DEPLOYED_IDX+=("$i"); DEPLOYED_BAK+=("$bak")
  journal_append PRE_RENAME "$i" "$rel" "$bak" ""
  maybe_kill prerename "$i"
  # B5. Rename atomik + verifikasi.
  c_mv "$tmp" "$live" || fail "rename atomik gagal untuk $rel"
  journal_append RENAMED "$i" "$rel" "$bak" ""
  maybe_kill postrename "$i"
  if inject_hit postrename "$i"; then fail "injeksi-kegagalan sesudah rename sebelum verifikasi (uji rollback)"; fi
  rs="$(c_sha "$live")"; st="$(c_stat "$live")"
  if [ "$rs" != "${PATCHED[$i]}" ]; then
    fail "sha live $rel sesudah rename != patch"
  fi
  if [ -n "$CONTAINER" ]; then [ "$st" = "644 www-data:www-data" ] || fail "owner/mode live $rel ($st) bukan 644 www-data:www-data"; fi
  c_rm_f "/tmp/a35-${name}.new"
  echo "  [B5] rename atomik OK: live=${rs:0:12}… $st"
  journal_append VERIFIED_FILE "$i" "$rel" "$bak" ""
done

# --- Fase C: smoke -----------------------------------------------------------
maybe_kill smoke
if [ "$INJECT_FAIL_AT" = "smoke" ] || [ "$INJECT_FAIL_AT" = "rollback-asset" ]; then
  fail "injeksi-kegagalan di smoke Fase C (uji rollback)"
fi
if [ "$NO_SMOKE" -eq 0 ]; then
  for u in "${SMOKE_URLS[@]}"; do
    want="${u##*:}"; url="${u%:*}"
    code="$(curl -s -o /dev/null -w '%{http_code}' -L "$url")" || fail "smoke $url: curl gagal"
    [ "$code" = "$want" ] || fail "smoke $url -> $code (harap $want)"
    echo "[C] smoke $url -> $code OK"
  done
  if [ -n "$AUTH_PROBE" ]; then
    want="${AUTH_PROBE##*:}"; url="${AUTH_PROBE%:*}"
    code="$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d '{}' "$url")" || fail "auth probe $url: curl gagal"
    [ "$code" = "$want" ] || fail "auth probe $url -> $code (harap $want)"
    echo "[C] auth probe $url POST {} -> $code OK"
  fi
else
  echo "[C] smoke DILEWATI (--no-smoke, simulasi lokal)"
fi

journal_append SMOKE_OK "" "" "" ""
journal_append DEPLOY_OK "" "" "" ""
maybe_kill deploy-ok
echo "DEPLOY-OK: ${#DEPLOYED_IDX[@]} berkas diubah, $((N - ${#DEPLOYED_IDX[@]})) sudah patch (idempotent)"
