#!/bin/bash
# Audit110-A: ambil schema-only deV2 staging (stbjkt, deV2-db-iso)
# READ-ONLY: dump --no-data + trghex + fingerprint kanonis.
# Password root hanya dari env container, tidak dicetak.
set -u
DIR=/tmp/a110a-dev2
[ ! -e "$DIR" ] || { echo "GAGAL $DIR sudah ada"; exit 2; }
mkdir -p "$DIR"; chmod 700 "$DIR"
db() {
  docker exec -i deV2-db-iso sh -c '
    PW="${MARIADB_ROOT_PASSWORD:-${MYSQL_ROOT_PASSWORD:-}}"
    [ -n "$PW" ] || exit 3
    MYSQL_PWD="$PW" mariadb -h127.0.0.1 -uroot -N --raw'
}
sed 's/__SCHEMA__/deV2/g' /tmp/a110a-canonical-fp.sql | db > "$DIR/fp-dev2-staging.txt" || exit 2
printf "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,DEFINER,HEX(ACTION_STATEMENT) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='deV2' ORDER BY TRIGGER_NAME" \
  | db > "$DIR/trghex-dev2-staging.tsv" || exit 2
printf "SELECT VERSION(),@@hostname,@@server_id;\nSELECT 'tables',COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='deV2' AND TABLE_TYPE='BASE TABLE';\nSELECT 'triggers',COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='deV2';\nSELECT 'views',COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA='deV2';\nSELECT 'routines',COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='deV2';" \
  | db > "$DIR/meta.txt" || exit 2
docker exec deV2-db-iso sh -c '
  PW="${MARIADB_ROOT_PASSWORD:-${MYSQL_ROOT_PASSWORD:-}}"
  [ -n "$PW" ] || exit 3
  MYSQL_PWD="$PW" mariadb-dump -h127.0.0.1 -uroot --no-data --triggers \
    --routines --events --single-transaction --no-tablespaces deV2' \
  > "$DIR/dev2-schema-raw.sql" 2> "$DIR/dump.err" || { cat "$DIR/dump.err"; exit 2; }
chmod 600 "$DIR"/*
echo "dev2 meta:"; cat "$DIR/meta.txt"
echo "dev2 dump sha256=$(sha256sum "$DIR/dev2-schema-raw.sql" | cut -d' ' -f1) bytes=$(stat -c %s "$DIR/dev2-schema-raw.sql") insert=$(grep -c '^INSERT' "$DIR/dev2-schema-raw.sql" || true) trigger=$(grep -c 'TRIGGER' "$DIR/dev2-schema-raw.sql" || true)"
echo "dev2 fp sha256=$(sha256sum "$DIR/fp-dev2-staging.txt" | cut -d' ' -f1) lines=$(wc -l < "$DIR/fp-dev2-staging.txt")"
echo "dev2 trghex sha256=$(sha256sum "$DIR/trghex-dev2-staging.tsv" | cut -d' ' -f1) lines=$(wc -l < "$DIR/trghex-dev2-staging.tsv")"
