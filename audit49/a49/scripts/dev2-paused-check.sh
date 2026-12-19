#!/bin/bash
set -u
date '+%F %T %Z'
docker ps -a --format '{{.Names}} {{.Status}}' | grep -iE 'dev2|v2new|wa-'
docker inspect -f 'deV2 state={{.State.Status}} paused={{.State.Paused}} started={{.State.StartedAt}} finished={{.State.FinishedAt}}' deV2
echo "-- docker events 30 menit terakhir deV2 (aksi+waktu saja)"
docker events --since 30m --until 0s --filter container=deV2 --format '{{.Time}} {{.Action}}' 2>/dev/null | tail -20 || echo "(events tidak tersedia)"
