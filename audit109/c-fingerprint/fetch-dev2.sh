#!/bin/bash
# Audit109-C: pin raw deV2 staging (stbjkt, container deV2-db-iso)
# READ-ONLY schema/metadata saja. Mode before|after.
# Password root hanya dari env container, tidak dicetak/ditransfer.
set -u
MODE="${1:-}"
DIR=/tmp/a109c-dev2-before
RAWFP=/tmp/a109c-raw-fp.sql
RAWFULL=/tmp/a109c-raw-fp-full.sql
db() { # stdin = SQL
  docker exec -i deV2-db-iso sh -c '
    PW="${MARIADB_ROOT_PASSWORD:-${MYSQL_ROOT_PASSWORD:-}}"
    [ -n "$PW" ] || exit 3
    MYSQL_PWD="$PW" mariadb -h127.0.0.1 -uroot -N --raw'
}
db_e() { # $1 = SQL string (tanpa secret)
  docker exec deV2-db-iso sh -c '
    PW="${MARIADB_ROOT_PASSWORD:-${MYSQL_ROOT_PASSWORD:-}}"
    [ -n "$PW" ] || exit 3
    MYSQL_PWD="$PW" mariadb -h127.0.0.1 -uroot -N --raw -e "$1"' _ "$1"
}
meta() {
  db_e "SELECT VERSION(),@@hostname,@@server_id,@@sql_mode;
SELECT 'tables',COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='deV2' AND TABLE_TYPE='BASE TABLE';
SELECT 'triggers',COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='deV2';
SELECT 'views',COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA='deV2';
SELECT 'routines',COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='deV2';
SELECT 'definer',DEFINER,COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='deV2' GROUP BY DEFINER;"
}
if [ "$MODE" = "before" ]; then
  [ ! -e "$DIR" ] || { echo "GAGAL $DIR sudah ada"; exit 2; }
  mkdir -p "$DIR"; chmod 700 "$DIR"
  sed 's/__SCHEMA__/deV2/g' "$RAWFP" | db > "$DIR/summary.tsv" || exit 2
  sed 's/__SCHEMA__/deV2/g' "$RAWFULL" | db > "$DIR/full.tsv" || exit 2
  meta > "$DIR/meta.txt" || exit 2
  docker exec deV2-db-iso sh -c '
    PW="${MARIADB_ROOT_PASSWORD:-${MYSQL_ROOT_PASSWORD:-}}"
    [ -n "$PW" ] || exit 3
    MYSQL_PWD="$PW" mariadb-dump -h127.0.0.1 -uroot --no-data --triggers \
      --routines --events --single-transaction --no-tablespaces deV2' \
    > "$DIR/dump.sql" 2> "$DIR/dump.err" || { cat "$DIR/dump.err"; exit 2; }
  for t in trg_a58_cb_upd trg_a71_cb_identity_ins; do
    db_e "SHOW CREATE TRIGGER deV2.$t" > "$DIR/show-$t.tsv" || exit 2
  done
  grep -E '^(trg_a58_cb_upd|trg_a71_cb_identity_ins)\b' "$DIR/full.tsv" > "$DIR/hex2.tsv"
  chmod 600 "$DIR"/*
  echo "dev2-before hex2 sha256=$(sha256sum "$DIR/hex2.tsv" | cut -d' ' -f1) lines=$(wc -l < "$DIR/hex2.tsv")"
  echo "dev2-before meta:"; cat "$DIR/meta.txt"
  echo "dev2-before summary sha256=$(sha256sum "$DIR/summary.tsv" | cut -d' ' -f1) lines=$(wc -l < "$DIR/summary.tsv")"
  echo "dev2-before full-hex sha256=$(sha256sum "$DIR/full.tsv" | cut -d' ' -f1) lines=$(wc -l < "$DIR/full.tsv")"
  echo "dev2-before dump sha256=$(sha256sum "$DIR/dump.sql" | cut -d' ' -f1) bytes=$(stat -c %s "$DIR/dump.sql") insert_lines=$(grep -c '^INSERT' "$DIR/dump.sql" || true) trigger_lines=$(grep -c 'TRIGGER' "$DIR/dump.sql" || true)"
  echo "dev2-before dump definers: $(grep -o 'DEFINER=`[^`]*`@`[^`]*`' "$DIR/dump.sql" | sort | uniq -c | tr '\n' ';')"
  for t in trg_a58_cb_upd trg_a71_cb_identity_ins; do
    echo "dev2-before show-create $t sha256=$(sha256sum "$DIR/show-$t.tsv" | cut -d' ' -f1) bytes=$(stat -c %s "$DIR/show-$t.tsv")"
  done
elif [ "$MODE" = "after" ]; then
  [ -d "$DIR" ] || { echo "GAGAL $DIR tidak ada"; exit 2; }
  sed 's/__SCHEMA__/deV2/g' "$RAWFP" | db > "$DIR/summary-after.tsv" || exit 2
  sed 's/__SCHEMA__/deV2/g' "$RAWFULL" | db > "$DIR/full-after.tsv" || exit 2
  meta > "$DIR/meta-after.txt" || exit 2
  echo "dev2-after meta:"; cat "$DIR/meta-after.txt"
  echo "dev2-after summary sha256=$(sha256sum "$DIR/summary-after.tsv" | cut -d' ' -f1) lines=$(wc -l < "$DIR/summary-after.tsv")"
  echo "dev2-after full-hex sha256=$(sha256sum "$DIR/full-after.tsv" | cut -d' ' -f1) lines=$(wc -l < "$DIR/full-after.tsv")"
  RC=0
  cmp -s "$DIR/summary.tsv" "$DIR/summary-after.tsv" || { RC=1; echo "dev2 summary beda nama:"; diff "$DIR/summary.tsv" "$DIR/summary-after.tsv" | cut -f1 | head -n 20; }
  cmp -s "$DIR/full.tsv" "$DIR/full-after.tsv" || { RC=1; echo "dev2 full-hex beda"; }
  cmp -s "$DIR/meta.txt" "$DIR/meta-after.txt" || { RC=1; echo "dev2 meta beda"; diff "$DIR/meta.txt" "$DIR/meta-after.txt" | head -n 20; }
  echo "dev2 staging before/after raw identik rc=$RC"
  rm -rf "$DIR" "$RAWFP" "$RAWFULL" /tmp/a109c-fetch-dev2.sh
  [ ! -e "$DIR" ] && echo "dev2 temp cleanup sisa=0"
  exit $RC
else
  echo "mode before|after"; exit 2
fi
