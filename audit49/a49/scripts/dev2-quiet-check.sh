#!/bin/bash
set -u
date '+%F %T %Z'
docker inspect -f 'deV2 state={{.State.Status}} paused={{.State.Paused}} started={{.State.StartedAt}}' deV2
echo "-- events deV2 3 menit terakhir (aksi saja, tanpa argumen)"
docker events --since 3m --until 0s --filter container=deV2 --format '{{.Time}} {{.Action}}' 2>/dev/null | sed -E 's/(exec_create|exec_start):.*/\1/' | tail -15
echo "(akhir events)"
