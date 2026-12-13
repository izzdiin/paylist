#!/bin/bash
# Simulasi lokal (VM) alat deploy: kontrol negatif (alat lama) dan
# positif (alat diperbaiki). Argumen: $1=path alat $2=label $3=smoke|inject-smoke
set -u
TOOL="$1"; LABEL="$2"; MODE="${3:-smoke}"
BASE="$(cd "$(dirname "$0")" && pwd)/local-sim/$LABEL"
rm -rf "$BASE"; mkdir -p "$BASE/root/paylist/a46rb/sub" "$BASE/patch" "$BASE/backup"
FILES="f1.php f2.php f3.php f4.php config.php sub/config.php"
: > "$BASE/spec.txt"
n=0
for f in $FILES; do
  n=$((n+1))
  printf '<?php // a46 fixture %s v1\nreturn ["file"=>"%s","versi"=>1];\n' "$f" "$f" > "$BASE/root/paylist/a46rb/$f"
  mkdir -p "$BASE/patch/$(dirname "$f")"
  printf '<?php // a46 fixture %s v2\nreturn ["file"=>"%s","versi"=>2];\n' "$f" "$f" > "$BASE/patch/$f"
  b=$(sha256sum "$BASE/root/paylist/a46rb/$f" | cut -d' ' -f1)
  p=$(sha256sum "$BASE/patch/$f" | cut -d' ' -f1)
  echo "paylist/a46rb/$f|$b|$p|$BASE/patch/$f|0" >> "$BASE/spec.txt"
done
echo "== hash pra-deploy ($LABEL) =="
(cd "$BASE/root" && sha256sum paylist/a46rb/f1.php paylist/a46rb/f2.php paylist/a46rb/f3.php paylist/a46rb/f4.php paylist/a46rb/config.php paylist/a46rb/sub/config.php)
if [ "$MODE" = inject-smoke ]; then
  bash "$TOOL" --lock /tmp/a46-local-$LABEL.lock --mode deploy \
    --local-root "$BASE/root" --backup-dir "$BASE/backup" --bak-tag audit46 \
    --owner root:root --spec "$BASE/spec.txt" --allow-no-php \
    --inject-fail-at smoke
else
  # Format smoke-url salah persis insiden audit44 (tanpa :code).
  bash "$TOOL" --lock /tmp/a46-local-$LABEL.lock --mode deploy \
    --local-root "$BASE/root" --backup-dir "$BASE/backup" --bak-tag audit46 \
    --owner root:root --spec "$BASE/spec.txt" --allow-no-php \
    --smoke-url http://127.0.0.1:3110
fi
rc=$?
echo "deploy_rc=$rc"
echo "== hash pasca-rollback ($LABEL) =="
(cd "$BASE/root" && sha256sum paylist/a46rb/f1.php paylist/a46rb/f2.php paylist/a46rb/f3.php paylist/a46rb/f4.php paylist/a46rb/config.php paylist/a46rb/sub/config.php)
echo "== isi penanda versi pasca-rollback =="
grep -H "versi" "$BASE"/root/paylist/a46rb/f*.php "$BASE"/root/paylist/a46rb/config.php "$BASE"/root/paylist/a46rb/sub/config.php
echo "== aset .bak =="
sha256sum "$BASE"/backup/*
# Vonis: semua kembali v1 persis?
ok=1
while IFS='|' read -r rel b p pt safe; do
  s=$(sha256sum "$BASE/root/$rel" | cut -d' ' -f1)
  [ "$s" = "$b" ] || { echo "TIDAK-KEMBALI: $rel sha=$s basis=$b"; ok=0; }
done < "$BASE/spec.txt"
[ "$ok" -eq 1 ] && echo "VONIS-$LABEL: SEMUA-KEMBALI-BASIS" || echo "VONIS-$LABEL: ADA-YANG-TIDAK-KEMBALI"
