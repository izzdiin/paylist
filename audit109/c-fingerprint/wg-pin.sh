#!/bin/bash
# Audit109-C: pin raw WG staging (laptopgrt2, warganet_staging)
# READ-ONLY schema/metadata saja. Mode before|after.
set -u
MODE="${1:-}"
BASE=/root/audit109c-work
DIR="$BASE/before"
if [ "$MODE" = "before" ]; then
  [ -d "$BASE" ] || { echo "GAGAL $BASE tidak ada"; exit 2; }
  [ ! -e "$DIR" ] || { echo "GAGAL $DIR sudah ada"; exit 2; }
  mkdir -p "$DIR"; chmod 700 "$DIR"
  sed 's/__SCHEMA__/warganet_staging/g' "$BASE/raw-fp.sql" \
    | mariadb -uroot -N --raw > "$DIR/summary.tsv" || exit 2
  sed 's/__SCHEMA__/warganet_staging/g' "$BASE/raw-fp-full.sql" \
    | mariadb -uroot -N --raw > "$DIR/full.tsv" || exit 2
  mariadb -uroot -N --raw -e "
SELECT VERSION(),@@hostname,@@server_id,@@sql_mode;
SELECT 'tables',COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='warganet_staging' AND TABLE_TYPE='BASE TABLE';
SELECT 'triggers',COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='warganet_staging';
SELECT 'views',COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA='warganet_staging';
SELECT 'routines',COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='warganet_staging';
SELECT 'definer',DEFINER,COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='warganet_staging' GROUP BY DEFINER;" \
    > "$DIR/meta.txt" || exit 2
  for t in trg_a58_cb_upd trg_a71_cb_identity_ins; do
    mariadb -uroot -N --raw -e "SHOW CREATE TRIGGER warganet_staging.$t" \
      > "$DIR/show-$t.tsv" || exit 2
  done
  chmod 600 "$DIR"/*
  cp "$DIR/summary.tsv" "$BASE/summary-wg-staging.tsv"
  cp "$DIR/show-trg_a58_cb_upd.tsv" "$BASE/show-wg-orig-trg_a58_cb_upd.tsv"
  cp "$DIR/show-trg_a71_cb_identity_ins.tsv" "$BASE/show-wg-orig-trg_a71_cb_identity_ins.tsv"
  grep -E '^(trg_a58_cb_upd|trg_a71_cb_identity_ins)\b' "$DIR/full.tsv" > "$BASE/hex-wg-orig-2.tsv"
  chmod 600 "$BASE/hex-wg-orig-2.tsv"
  echo "wg-before hex2 sha256=$(sha256sum "$BASE/hex-wg-orig-2.tsv" | cut -d' ' -f1) lines=$(wc -l < "$BASE/hex-wg-orig-2.tsv")"
  echo "wg-before meta:"; cat "$DIR/meta.txt"
  echo "wg-before summary sha256=$(sha256sum "$DIR/summary.tsv" | cut -d' ' -f1) lines=$(wc -l < "$DIR/summary.tsv")"
  echo "wg-before full-hex sha256=$(sha256sum "$DIR/full.tsv" | cut -d' ' -f1) lines=$(wc -l < "$DIR/full.tsv")"
  for t in trg_a58_cb_upd trg_a71_cb_identity_ins; do
    echo "wg-before show-create $t sha256=$(sha256sum "$DIR/show-$t.tsv" | cut -d' ' -f1) bytes=$(stat -c %s "$DIR/show-$t.tsv")"
  done
elif [ "$MODE" = "after" ]; then
  [ -d "$DIR" ] || { echo "GAGAL $DIR tidak ada"; exit 2; }
  sed 's/__SCHEMA__/warganet_staging/g' "$BASE/raw-fp.sql" \
    | mariadb -uroot -N --raw > "$DIR/summary-after.tsv" || exit 2
  sed 's/__SCHEMA__/warganet_staging/g' "$BASE/raw-fp-full.sql" \
    | mariadb -uroot -N --raw > "$DIR/full-after.tsv" || exit 2
  mariadb -uroot -N --raw -e "
SELECT VERSION(),@@hostname,@@server_id,@@sql_mode;
SELECT 'tables',COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='warganet_staging' AND TABLE_TYPE='BASE TABLE';
SELECT 'triggers',COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='warganet_staging';
SELECT 'views',COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA='warganet_staging';
SELECT 'routines',COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='warganet_staging';
SELECT 'definer',DEFINER,COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='warganet_staging' GROUP BY DEFINER;" \
    > "$DIR/meta-after.txt" || exit 2
  echo "wg-after meta:"; cat "$DIR/meta-after.txt"
  echo "wg-after summary sha256=$(sha256sum "$DIR/summary-after.tsv" | cut -d' ' -f1) lines=$(wc -l < "$DIR/summary-after.tsv")"
  echo "wg-after full-hex sha256=$(sha256sum "$DIR/full-after.tsv" | cut -d' ' -f1) lines=$(wc -l < "$DIR/full-after.tsv")"
  RC=0
  cmp -s "$DIR/summary.tsv" "$DIR/summary-after.tsv" || { RC=1; echo "wg summary beda nama:"; diff "$DIR/summary.tsv" "$DIR/summary-after.tsv" | cut -f1 | head -n 20; }
  cmp -s "$DIR/full.tsv" "$DIR/full-after.tsv" || { RC=1; echo "wg full-hex beda"; }
  cmp -s "$DIR/meta.txt" "$DIR/meta-after.txt" || { RC=1; echo "wg meta beda"; diff "$DIR/meta.txt" "$DIR/meta-after.txt" | head -n 20; }
  echo "wg staging before/after raw identik rc=$RC"
  echo "docker staging laptopgrt2:"; docker ps --format '{{.Names}} {{.Status}}'
  rm -rf "$BASE"
  [ ! -e "$BASE" ] && echo "wg workdir cleanup sisa=0"
  exit $RC
else
  echo "mode before|after"; exit 2
fi
