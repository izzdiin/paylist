#!/bin/bash
# Audit49 — admisi proses staging deV2 fail-closed.
# deV2 restart=no: dockerd TIDAK pernah menerima/menjalankan
# container staging sendiri (termasuk restart daemon / boot).
# Satu-satunya jalur admisi adalah skrip ini (unit
# dev2-staging-admission.service, PartOf docker.service):
#   prearm deny persisten FORWARD+INPUT -> sink/db iso jalan ->
#   apply+check prefix kontigu FORWARD/DOCKER-USER/INPUT ->
#   restart policy dipastikan 'no' -> start deV2 -> verifikasi
#   penuh (definisi+probe). Kegagalan di tahap mana pun:
#   deV2 tidak di-start, atau di-pause bila sudah jalan, marker
#   kegagalan tercatat, exit 1 terlihat di systemd/journal.
# Ini batas jaringan/admisi untuk SEMUA proses staging (HTTP,
# worker, cron, exec), bukan hanya gerbang cron audit46.
# Root host yang menjalankan docker start manual tetap di luar
# model ancaman (root bisa mengubah firewall apa pun).
set -u
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
FAIL_MARKER=/run/dev2-egress-admission-failed
exec 9>/var/lock/dev2-staging-admission.lock
flock -w 60 9 || { echo "ADMISSION-GAGAL: lock sibuk 60dtk, deV2 tidak diterima" >&2; exit 1; }

fail_admission() {
  printf 'failed_at=%s reason=%s\n' "$(date -Is)" "$1" > "$FAIL_MARKER" 2>/dev/null || true
  rm -f /run/dev2-egress-verified
  local st; st=$(docker inspect deV2 --format '{{.State.Status}}|{{.State.Paused}}' 2>/dev/null || echo "tidak-ada|false")
  if [ "$st" = "running|false" ]; then
    docker pause deV2 >/dev/null 2>&1 \
      && printf 'paused_at=%s\n' "$(date -Is)" > /run/dev2-egress-paused-by-reconcile \
      && echo "ADMISSION-FAIL-CLOSED: deV2 yang sudah jalan di-pause"
  fi
  echo "ADMISSION-GAGAL: $1 — deV2 TIDAK diterima fail-closed $(date -Is)" >&2
  exit 1
}

# 1) Deny persisten sebelum admisi apa pun.
echo "ADMISSION: prearm deny persisten FORWARD+INPUT"
/usr/local/sbin/dev2-egress-firewall.sh prearm || fail_admission "prearm gagal"
/usr/local/sbin/dev2-egress-firewall.sh check-prearm >/dev/null || fail_admission "check-prearm gagal"

# 2) Dependensi staging (sink + DB iso) jalan di IP persis.
for c in staging-sink deV2-db-iso; do
  st=$(docker inspect "$c" --format '{{.State.Status}}' 2>/dev/null) || fail_admission "container $c tidak ada"
  if [ "$st" != "running" ]; then
    docker start "$c" >/dev/null 2>&1 || fail_admission "docker start $c gagal"
  fi
done
sink_ip=$(docker inspect staging-sink --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' 2>/dev/null)
[ "$sink_ip" = "172.20.0.250" ] || fail_admission "sink IP menyimpang: $sink_ip"
db_ip=$(docker inspect deV2-db-iso --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' 2>/dev/null)
[ "$db_ip" = "172.20.0.5" ] || fail_admission "db-iso IP menyimpang: $db_ip"

# 3) Aturan penuh termasuk DOCKER-USER persis kontigu.
echo "ADMISSION: apply+check aturan penuh"
/usr/local/sbin/dev2-egress-firewall.sh apply || fail_admission "apply penuh gagal"
/usr/local/sbin/dev2-egress-firewall.sh check >/dev/null || fail_admission "check penuh gagal"

# 4) Restart policy wajib 'no' sebelum start (recreate dengan
#    restart=always tidak boleh membypass admisi berikutnya).
pol=$(docker inspect deV2 --format '{{.HostConfig.RestartPolicy.Name}}' 2>/dev/null) || fail_admission "inspect deV2 gagal"
if [ "$pol" != "no" ]; then
  echo "ADMISSION: restart policy deV2 '$pol' -> 'no' (admisi terkendali)"
  docker update --restart=no deV2 >/dev/null 2>&1 || fail_admission "docker update restart=no gagal"
  pol=$(docker inspect deV2 --format '{{.HostConfig.RestartPolicy.Name}}' 2>/dev/null)
  [ "$pol" = "no" ] || fail_admission "restart policy tetap $pol"
fi
# IP hanya terisi saat container jalan; dicek sesudah start di bawah.

# 5) Start/unpause hanya sekarang, lalu verifikasi penuh;
#    gagal verifikasi = pause lagi (tidak diterima).
st=$(docker inspect deV2 --format '{{.State.Status}}|{{.State.Paused}}' 2>/dev/null)
case "$st" in
  "running|false") echo "ADMISSION: deV2 sudah jalan, verifikasi ulang" ;;
  "paused|true"|"running|true") docker unpause deV2 >/dev/null 2>&1 || fail_admission "unpause deV2 gagal" ;;
  *) docker start deV2 >/dev/null 2>&1 || fail_admission "docker start deV2 gagal" ;;
esac
ip=$(docker inspect deV2 --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' 2>/dev/null)
[ "$ip" = "172.20.0.4" ] || fail_admission "deV2 IP menyimpang sesudah start: $ip"
if ! /usr/local/sbin/dev2-egress-verify.sh; then
  fail_admission "verifikasi penuh sesudah start gagal"
fi
rm -f "$FAIL_MARKER" /run/dev2-egress-paused-by-reconcile
echo "ADMISSION-OK: deV2 diterima sesudah egress terverifikasi $(date -Is)"
exit 0
