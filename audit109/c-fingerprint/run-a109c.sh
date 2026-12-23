#!/bin/bash
# Audit109-C orchestrator (VM): pin raw staging WG+deV2 before/after
# (read-only schema/metadata), disposable di laptopgrt2, cleanup.
# Produksi tidak disentuh. Jalankan: bash run-a109c.sh 2>&1 | tee runN.log
set -u
cd "$(dirname "$0")" || exit 2
PASS=0; FAIL=0
ck() { if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "PASS $1";
       else FAIL=$((FAIL+1)); echo "FAIL $1"; fi; }
SSH_WG=(ssh -o UserKnownHostsFile="$HOME/.ssh/known_hosts" -i "$HOME/.ssh/muse_bridge"
  -o ConnectTimeout=30
  -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname laptopgrt2.netter.my.id"
  root@laptopgrt2.netter.my.id)
SCP_WG=(scp -q -o UserKnownHostsFile="$HOME/.ssh/known_hosts" -i "$HOME/.ssh/muse_bridge"
  -o ConnectTimeout=30
  -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname laptopgrt2.netter.my.id")
SSH_V2=(ssh -o UserKnownHostsFile="$HOME/.ssh/known_hosts" -i "$HOME/.ssh/muse_bridge"
  -o ConnectTimeout=30
  -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname stbjkt.netter.my.id"
  root@stbjkt.netter.my.id)
SCP_V2=(scp -q -o UserKnownHostsFile="$HOME/.ssh/known_hosts" -i "$HOME/.ssh/muse_bridge"
  -o ConnectTimeout=30
  -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname stbjkt.netter.my.id")
echo "MODE=audit109c-orchestrator mulai=$(date -Is)"
for f in raw-fp.sql raw-fp-full.sql a109c-helpers.py run-a109c-remote.sh \
  wg-pin.sh fetch-dev2.sh; do
  echo "script $f sha256=$(sha256sum "$f" | cut -d' ' -f1)"
done
python3 -m py_compile a109c-helpers.py; ck "py_compile a109c-helpers.py" $?
bash -n run-a109c-remote.sh wg-pin.sh fetch-dev2.sh run-a109c.sh
ck "bash -n semua script" $?
CAND_LOCAL=../../audit106-work/candidate-sql
for pair in "topup-ddl.sql 56eb32a6a02d79d6e57c445cbf9f3fda7dc13a64c0ce2b65e33f540b1b7153d9" \
  "qris-release-ddl.sql e6d37f3f67e4bfdde5186ed06476e13ac19994703e6bbcba030c8a574077a487" \
  "marker_guard_trigger.sql 43565a1b7d664bdb28697d60a86b09f838dcf6a988e948c672a44c1dc95f04d8" \
  "hashes-final.txt 68f0ea0abe634e469db35475e94d8ad4890c43aadaa5fda86a192d2ebca9df44"; do
  set -- $pair
  [ "$(sha256sum "$CAND_LOCAL/$1" | cut -d' ' -f1)" = "$2" ]
  ck "kandidat lokal $1 pin cocok" $?
done

# --- Workdir laptopgrt2: harus belum ada ---
"${SSH_WG[@]}" 'test ! -e /root/audit109c-work && mkdir -p /root/audit109c-work && chmod 700 /root/audit109c-work && echo workdir-dibuat'
ck "workdir /root/audit109c-work dibuat (belum ada sebelumnya)" $?
"${SCP_WG[@]}" raw-fp.sql raw-fp-full.sql a109c-helpers.py \
  run-a109c-remote.sh wg-pin.sh root@laptopgrt2.netter.my.id:/root/audit109c-work/
ck "transfer script ke laptopgrt2" $?

# --- Pin raw WG staging BEFORE (read-only) ---
echo "== pin raw WG staging before =="
"${SSH_WG[@]}" 'bash /root/audit109c-work/wg-pin.sh before'
ck "pin raw WG staging before (summary+full-hex+show-create, read-only)" $?

# --- Pin raw deV2 staging BEFORE + dump schema-only (read-only stbjkt) ---
echo "== pin raw deV2 staging before =="
"${SCP_V2[@]}" raw-fp.sql root@stbjkt.netter.my.id:/tmp/a109c-raw-fp.sql \
  && "${SCP_V2[@]}" raw-fp-full.sql root@stbjkt.netter.my.id:/tmp/a109c-raw-fp-full.sql \
  && "${SCP_V2[@]}" fetch-dev2.sh root@stbjkt.netter.my.id:/tmp/a109c-fetch-dev2.sh
ck "transfer script pin ke stbjkt" $?
"${SSH_V2[@]}" 'bash /tmp/a109c-fetch-dev2.sh before'
ck "pin raw deV2 staging before + dump schema-only (read-only)" $?

# --- Transfer dump/summary/show-create deV2 via VM (shred salinan VM) ---
echo "== transfer artefak deV2 ke laptopgrt2 =="
TMPD=$(mktemp -d /tmp/a109c-transfer.XXXXXX); chmod 700 "$TMPD"
transfer_v2() { # remote_name local_name wg_name
  "${SCP_V2[@]}" "root@stbjkt.netter.my.id:/tmp/a109c-dev2-before/$1" "$TMPD/$2" \
    && echo "transfer $2 sha256=$(sha256sum "$TMPD/$2" | cut -d' ' -f1) bytes=$(stat -c %s "$TMPD/$2")" \
    && "${SCP_WG[@]}" "$TMPD/$2" "root@laptopgrt2.netter.my.id:/root/audit109c-work/$3"
  RC=$?
  shred -u "$TMPD/$2" 2>/dev/null || rm -f "$TMPD/$2"
  return $RC
}
transfer_v2 dump.sql dev2-dump.sql dev2-schema-raw.sql
ck "transfer dump schema deV2 stbjkt->laptopgrt2 (salinan VM di-shred)" $?
transfer_v2 summary.tsv dev2-summary.tsv summary-v2-staging.tsv
ck "transfer summary raw deV2 (salinan VM di-shred)" $?
transfer_v2 show-trg_a58_cb_upd.tsv show-v2-a58.tsv show-v2-orig-trg_a58_cb_upd.tsv
ck "transfer show-create deV2 trg_a58_cb_upd (salinan VM di-shred)" $?
transfer_v2 show-trg_a71_cb_identity_ins.tsv show-v2-a71.tsv show-v2-orig-trg_a71_cb_identity_ins.tsv
ck "transfer show-create deV2 trg_a71_cb_identity_ins (salinan VM di-shred)" $?
transfer_v2 hex2.tsv dev2-hex2.tsv hex-v2-orig-2.tsv
ck "transfer hex2 deV2 2 trigger (salinan VM di-shred)" $?
rmdir "$TMPD" 2>/dev/null; [ ! -e "$TMPD" ]; ck "dir transfer VM bersih" $?
"${SSH_V2[@]}" 'rm -f /tmp/a109c-dev2-before/dump.sql /tmp/a109c-dev2-before/show-trg_a58_cb_upd.tsv /tmp/a109c-dev2-before/show-trg_a71_cb_identity_ins.tsv /tmp/a109c-dev2-before/dump.err /tmp/a109c-dev2-before/hex2.tsv && ls /tmp/a109c-dev2-before'
ck "dump/show-create deV2 di stbjkt dihapus sesudah transfer (pin before dipertahankan)" $?
"${SSH_WG[@]}" 'chmod 600 /root/audit109c-work/dev2-schema-raw.sql /root/audit109c-work/summary-v2-staging.tsv /root/audit109c-work/show-v2-orig-*.tsv /root/audit109c-work/hex-v2-orig-2.tsv && ls -la /root/audit109c-work'
ck "artefak laptopgrt2 chmod 600" $?

# --- Disposable remote ---
echo "== disposable laptopgrt2 =="
"${SSH_WG[@]}" 'bash /root/audit109c-work/run-a109c-remote.sh' \
  > remote-output.log 2>&1; RRC=$?
cat remote-output.log
RPASS=$(grep -o 'RESULT audit109c-remote PASS=[0-9]*' remote-output.log | tail -1 | cut -d= -f2)
RFAIL=$(grep -o 'FAIL=[0-9]*' remote-output.log | tail -1 | cut -d= -f2)
RNR=$(grep -o 'NOT_RUN=[0-9]*' remote-output.log | tail -1 | cut -d= -f2)
echo "remote rc=$RRC PASS=${RPASS:-?} FAIL=${RFAIL:-?} NOT_RUN=${RNR:-?}"
[ "$RRC" = "0" ]; ck "remote disposable rc=0" $?

# --- Pin raw staging AFTER + cleanup host ---
echo "== pin raw staging after =="
"${SSH_WG[@]}" 'bash /root/audit109c-work/wg-pin.sh after'
ck "WG staging raw before==after + workdir laptopgrt2 bersih" $?
"${SSH_V2[@]}" 'bash /tmp/a109c-fetch-dev2.sh after; echo "docker stbjkt:"; docker ps --format "{{.Names}} {{.Status}}"'
ck "deV2 staging raw before==after + temp stbjkt bersih" $?

TOTAL_PASS=$((PASS+${RPASS:-0}))
TOTAL_FAIL=$((FAIL+${RFAIL:-1}))
echo "RESULT audit109c PASS=$TOTAL_PASS FAIL=$TOTAL_FAIL NOT_RUN=${RNR:-?} (orchestrator=$PASS/$FAIL remote=${RPASS:-?}/${RFAIL:-?}) selesai=$(date -Is)"
[ "$TOTAL_FAIL" = "0" ] && [ "${RNR:-1}" = "0" ]
