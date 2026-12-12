#!/usr/bin/env python3
import pathlib, sys
f = pathlib.Path(__file__).parent/"host/paylist-staging-deploy.sh"
s = f.read_text()
def rep(old,new,name):
    global s
    if old not in s: sys.exit(f"POLA TIDAK DITEMUKAN {name}")
    s = s.replace(old,new,1)

rep("# Audit38-D21 — deploy staging single-writer + FENCE PERSISTEN",
    "# Audit39-P1 D21 — deploy staging single-writer + FENCE + ACK\n# (basis Audit38-D21)", "header")
rep("""FENCE_HELD=0
INTENT_HELD=0""",
"""FENCE_HELD=0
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
fi""", "vars")

rep("""fence_cleanup() {
  if [ "$FENCE_HELD" -eq 1 ] && [ -n "$CONTAINER" ]; then
    if docker exec "$CONTAINER" php "$FENCE_PHP" clear-verify --confirm-quiescent; then
      rm -f "$HOST_FENCE"
      echo "FENCE-CLEARED deploy quiescence terverifikasi"
    else
      echo "FENCING-GAGAL deploy: quiescence tidak terbukti — fence host+container ditinggalkan kotor"
    fi
  fi""",
"""fence_cleanup() {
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
          python3 - "$DEPLOY_ACK_DIR/ack.json" "$DEPLOY_TOKEN_HASH" "$DEPLOY_GEN" \\
              "$deploy_rc" "$DEPLOY_CTR_ID" "$DEPLOY_JOB_NAME" <<'PYEOF'
import json,os,sys
path,token_hash,gen,exitc,ctrid,job=sys.argv[1:7]
ack={"v":39,"token_hash":token_hash,"generation":int(gen),"label":"deploy",
     "exit":int(exitc),"container_id":ctrid,"job_name":job,
     "verified_quiescence":1}
tmp=f"{path}.tmp{os.getpid()}"
with open(tmp,"w") as fh:
    fh.write(json.dumps(ack)+"\\n"); fh.flush(); os.fsync(fh.fileno())
os.rename(tmp,path)
PYEOF
          if prl_verify_ack "$DEPLOY_ACK_DIR/ack.json" "$DEPLOY_TOKEN_HASH" \\
               "$DEPLOY_GEN" deploy "$deploy_rc" "$DEPLOY_CTR_ID" "$DEPLOY_JOB_NAME" \\
             && docker exec "$CONTAINER" php "$FENCE_PHP" clear-host \\
                  --generation="$DEPLOY_GEN" --token-hash="$DEPLOY_TOKEN_HASH" \\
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
  fi""", "cleanup")

rep("""  if [ -e "$HOST_FENCE" ]; then
    echo "FENCE-REFUSED deploy: fence host aktif/kotor $(cat "$HOST_FENCE" 2>/dev/null) — tidak ada yang ditulis; clear-verify dulu"
    exit 6
  fi
  if ! docker exec "$CONTAINER" php "$FENCE_PHP" status >/dev/null 2>&1; then
    echo "FENCE-REFUSED deploy: fence container aktif/tidak terbukti absen — tidak ada yang ditulis; clear-verify dulu"
    exit 6
  fi
  token="$(date +%s)-$$-deploy"
  if ! ( set -C; printf 'token=%s label=deploy started=%s host_pid=%s\\n' "$token" "$(date -Is)" "$$" > "$HOST_FENCE" ) 2>/dev/null; then
    echo "FENCE-REFUSED deploy: balapan ambil fence host — tidak ada yang ditulis"
    exit 6
  fi
  if ! docker exec "$CONTAINER" php "$FENCE_PHP" acquire --label=deploy; then
    echo "FENCING-GAGAL deploy: fence container gagal diambil — fence host ditinggalkan kotor (fail-closed)"
    exit 6
  fi
  FENCE_HELD=1
  echo "FENCE-OK: fence host+container dipegang deploy\"""",
"""  command -v prl_run_job >/dev/null 2>&1 || die "paylist-run-lib.sh tidak tersedia — deploy ditolak fail-closed" 6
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
  PRL_F_TOKEN_HASH="$DEPLOY_TOKEN_HASH" PRL_F_GENERATION="$DEPLOY_GEN" \\
  PRL_F_LABEL=deploy PRL_F_CONTAINER="$CONTAINER" \\
  PRL_F_CONTAINER_ID="$DEPLOY_CTR_ID" PRL_F_JOB_NAME="$DEPLOY_JOB_NAME" \\
  PRL_F_JOB_ID="" PRL_F_ACK_DIR="$DEPLOY_ACK_DIR" PRL_F_START_BY=0 \\
  PRL_F_STATE=running PRL_F_STARTED_AT="$(date -Is)" prl_write_host_fence || {
    echo "FENCE-REFUSED deploy: balapan ambil fence host — tidak ada yang ditulis"
    exit 6
  }
  if ! docker exec "$CONTAINER" php "$FENCE_PHP" acquire --label=deploy \\
        --generation="$DEPLOY_GEN" --token-hash="$DEPLOY_TOKEN_HASH" \\
        --container-id="$DEPLOY_CTR_ID" --job-name="$DEPLOY_JOB_NAME"; then
    echo "FENCING-GAGAL deploy: fence container gagal diambil — fence host ditinggalkan kotor (fail-closed)"
    exit 6
  fi
  FENCE_HELD=1
  echo "FENCE-OK: fence host+container dipegang deploy generation=$DEPLOY_GEN\"""", "acquire")
f.write_text(s)
print("deploy patched")
