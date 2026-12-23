#!/bin/bash
echo "== archives content fonnte count (stream, no lines printed) =="
for f in /usr/local/app/deV2/backup-traffic-logs/traffic_logs_pre_purge_20261119_112625.sql.gz /root/staging-pre-excl2-dev2.sql.gz /root/staging-pre-excl3-dev2.sql.gz /root/staging-pre-excl4-dev2.sql.gz; do
  printf "%s fonnte=" "$f"; gzip -dc "$f" 2>/dev/null | grep -aci fonnte || true
  printf "%s token_eq_literal=" "$f"; gzip -dc "$f" 2>/dev/null | grep -aoE 'token=[A-Za-z0-9_%+-]{8,}' | wc -l
done
for f in /tmp/a39-dev2-drive.tgz /tmp/a39-dev2.tgz /tmp/a39-host-dev2.tgz /tmp/a39-live-dev2.tgz /tmp/a40-dev2.tgz /tmp/a42a-dev2.tgz /tmp/a42b-dev2.tgz /tmp/a42b-dev2b.tgz; do
  [ -f "$f" ] || continue
  printf "%s fonnte=" "$f"; tar -xzOf "$f" 2>/dev/null | grep -aci fonnte || true
done
echo "== docker logs fonnte count =="
for c in deV2 staging-sink; do printf "%s " "$c"; docker logs "$c" 2>&1 | grep -aci fonnte || true; done
echo "== container deV2 /var/log /tmp fonnte files =="
docker exec deV2 sh -c 'grep -rli fonnte /var/log /tmp 2>/dev/null | head -20; echo done' </dev/null
echo "== env key names only =="
cut -d= -f1 /usr/local/app/deV2/.env | grep -v '^#' | grep -v '^$'
echo "== deV2 logs dir =="
ls -la /usr/local/app/deV2/logs/ | head -30
