#!/bin/bash
# Host laptopgrt2: regresi konsolidasi warganet audit43 (D20 sudah jalan).
set -u
cd /root/a43-work/regress
mkdir -p /root/a43-work/logs
run() { # nama dir perintah...
  local nama=$1; local dir=$2; shift 2
  echo "=== $nama : (cd $dir && $*) $(date -Is) ==="
  ( cd "$dir" && "$@" ) > "/root/a43-work/logs/regress-$nama.log" 2>&1
  local rc=$?
  echo "$nama rc=$rc PASS=$(grep -c '^PASS' /root/a43-work/logs/regress-$nama.log) FAIL=$(grep -c '^FAIL' /root/a43-work/logs/regress-$nama.log)"
  grep '^FAIL' "/root/a43-work/logs/regress-$nama.log" | head -n 10
  tail -n 3 "/root/a43-work/logs/regress-$nama.log"
}
run cross . bash drive-a35x-wg.sh test
run x4c . bash drive-a36d20-regress-x4c-wg.sh test
run a34mt . bash drive-a34-wg.sh test
run a39p0 a39p0 bash drive-wg.sh
run a41 a41 bash drive-wg.sh test
run a42 a42 bash drive-wg.sh test
echo "SELESAI $(date -Is)"
