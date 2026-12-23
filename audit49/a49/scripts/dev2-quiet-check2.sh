#!/bin/bash
set -u
date '+%F %T %Z'
docker inspect -f 'deV2 state={{.State.Status}} paused={{.State.Paused}}' deV2
docker events --since 90s --until 0s --filter container=deV2 --format '{{.Time}} {{.Action}}' 2>/dev/null \
  | sed -E 's/(token-hash=)[a-f0-9]+/\1[X]/; s/(--label=)[^ ]+/\1[X]/' | cut -c1-150 | tail -25
