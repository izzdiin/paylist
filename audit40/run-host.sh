#!/bin/bash
# Pakai: run-host.sh dev2|wg <label-log> <subdir-lokal-rel-a40final> <perintah-drive...>
# Menyalin subdir ke /tmp/a40final-<label> di host staging, menjalankan drive di sana,
# menyimpan log mentah ke a40-final/logs/<label>.log. Staging saja.
set -u
B="$(cd "$(dirname "$0")" && pwd)"
HOST="$1"; LABEL="$2"; SUB="$3"; shift 3
case "$HOST" in
  dev2) HN=stbjkt.netter.my.id ;;
  wg)   HN=laptopgrt2.netter.my.id ;;
  *) echo "host tidak dikenal"; exit 2 ;;
esac
SSH="ssh -o UserKnownHostsFile=$HOME/.ssh/known_hosts -i $HOME/.ssh/muse_bridge -o ProxyCommand=$HOME/workspace/bin/cloudflared\ access\ ssh\ --hostname\ $HN"
# ProxyCommand dengan spasi: bangun array
SSHCMD=(ssh -o UserKnownHostsFile="$HOME/.ssh/known_hosts" -i "$HOME/.ssh/muse_bridge" -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname $HN" "root@$HN")
SCPCMD=(scp -o UserKnownHostsFile="$HOME/.ssh/known_hosts" -i "$HOME/.ssh/muse_bridge" -o "ProxyCommand=$HOME/workspace/bin/cloudflared access ssh --hostname $HN")
REMOTE="/tmp/a40final-$LABEL"
echo "=== $LABEL host=$HN sub=$SUB cmd=$* $(date -Is) ===" | tee "$B/logs/$LABEL.log"
"${SSHCMD[@]}" "rm -rf $REMOTE && mkdir -p $REMOTE" </dev/null >>"$B/logs/$LABEL.log" 2>&1 || { echo "SSH-GAGAL setup $LABEL" | tee -a "$B/logs/$LABEL.log"; exit 10; }
"${SCPCMD[@]}" -r "$B/$SUB/." "root@$HN:$REMOTE/" </dev/null >>"$B/logs/$LABEL.log" 2>&1 || { echo "SCP-GAGAL $LABEL" | tee -a "$B/logs/$LABEL.log"; exit 11; }
"${SSHCMD[@]}" "cd $REMOTE && chmod +x *.sh 2>/dev/null; $*" </dev/null 2>&1 | tee -a "$B/logs/$LABEL.log"
RC=${PIPESTATUS[0]}
echo "=== $LABEL SELESAI rc=$RC $(date -Is) ===" | tee -a "$B/logs/$LABEL.log"
exit "$RC"
