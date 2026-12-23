#!/bin/bash
# Audit46 — rekonsiliasi egress deV2 idempoten.
# Dipanggil: unit PartOf docker.service, ExecStartPost
# docker.service, timer tiap menit, dan gerbang worker cron.
# Sudah persis -> no-op terverifikasi. Menyimpang -> apply
# fail-closed lalu verifikasi penuh. Tetap gagal -> exit 1,
# marker terhapus, worker tidak diterima (fail-closed).
set -u
# PATH eksplisit: cron tidak punya /usr/sbin (iptables) di PATH;
# tanpa ini gerbang worker gagal palsu dari cron (temuan audit46).
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
exec 9>/var/lock/dev2-egress-reconcile.lock
flock -w 30 9 || { echo "EGRESS-RECONCILE-GAGAL: lock sibuk 30dtk"; rm -f /run/dev2-egress-verified; exit 1; }
if /usr/local/sbin/dev2-egress-firewall.sh check >/dev/null 2>&1; then
  if /usr/local/sbin/dev2-egress-verify.sh; then
    echo "EGRESS-RECONCILE-OK: sudah persis, no-op $(date -Is)"
    exit 0
  fi
  echo "EGRESS-RECONCILE: aturan persis tetapi verifikasi gagal, apply ulang"
fi
/usr/local/sbin/dev2-egress-firewall.sh apply || {
  echo "EGRESS-RECONCILE-GAGAL: apply gagal, fail-closed $(date -Is)"
  rm -f /run/dev2-egress-verified; exit 1; }
if /usr/local/sbin/dev2-egress-verify.sh; then
  echo "EGRESS-RECONCILE-OK: terpasang + terverifikasi $(date -Is)"
  exit 0
fi
echo "EGRESS-RECONCILE-GAGAL: verifikasi sesudah apply gagal, fail-closed $(date -Is)"
exit 1
