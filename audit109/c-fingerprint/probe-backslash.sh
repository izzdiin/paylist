#!/bin/bash
# Probe disposable: bagaimana ACTION_STATEMENT tersimpan untuk
# varian backslash/komentar CREATE TRIGGER + dump/import.
set -u
[ "$(hostname)" = "laptopgrt2" ] || { echo "bukan laptopgrt2"; exit 2; }
PW=$(openssl rand -hex 18)
cleanup() { docker rm -f a109c-probe >/dev/null 2>&1; docker network rm a109c-probe-net >/dev/null 2>&1; rm -rf /root/a109c-probe-work; true; }
trap cleanup EXIT
cleanup
mkdir -p /root/a109c-probe-work; chmod 700 /root/a109c-probe-work
docker network create --subnet 172.45.0.0/16 a109c-probe-net >/dev/null || exit 2
docker run -d --name a109c-probe --network a109c-probe-net --ip 172.45.0.11 \
  --memory=320m -e MARIADB_ROOT_PASSWORD="$PW" mariadb:11.8.9 \
  --skip-name-resolve --innodb-buffer-pool-size=32M --performance-schema=OFF \
  --character-set-server=utf8mb4 --collation-server=utf8mb4_uca1400_ai_ci >/dev/null || exit 2
for i in $(seq 1 90); do
  docker exec -e MYSQL_PWD="$PW" a109c-probe mariadb -h127.0.0.1 -uroot -N -e "SELECT 1" >/dev/null 2>&1 && break
  sleep 1
done
root() { MYSQL_PWD="$PW" mariadb --no-defaults --batch -h172.45.0.11 -uroot "$@"; }
docker exec -e MYSQL_PWD="$PW" a109c-probe mariadb -h127.0.0.1 -uroot -e "
  CREATE USER 'root'@'172.%' IDENTIFIED BY '$PW';
  GRANT ALL PRIVILEGES ON *.* TO 'root'@'172.%' WITH GRANT OPTION;
  CREATE DATABASE probe CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
  CREATE TABLE probe.t (account varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, h char(64) NOT NULL);
  FLUSH PRIVILEGES;" || exit 2
printf 'SELECT VERSION(),@@sql_mode' | root -N --raw
mk() { # name backslash_count(1|2)
  local bs='\' ; [ "$2" = "2" ] && bs='\\'
  cat > "/root/a109c-probe-work/$1.sql" <<SQL
DELIMITER //
CREATE TRIGGER probe.$1 BEFORE INSERT ON probe.t FOR EACH ROW
BEGIN
    -- komentar probe Audit71
    IF NOT (BINARY NEW.account REGEXP '${bs}A[A-Za-z0-9][A-Za-z0-9._:/-]*${bs}z')
       OR NOT (BINARY NEW.h REGEXP '${bs}A[0-9a-f]{64}${bs}z') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'identity tidak valid';
    END IF;
  END//
DELIMITER ;
SQL
  echo "file $1 bs=$2 sha256=$(sha256sum "/root/a109c-probe-work/$1.sql" | cut -d' ' -f1)"
}
show() { # name
  printf "SELECT TRIGGER_NAME,SHA2(ACTION_STATEMENT,256),LENGTH(ACTION_STATEMENT),HEX(ACTION_STATEMENT) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='probe' AND TRIGGER_NAME='%s'" "$1" \
    | root -N --raw > "/root/a109c-probe-work/$1.hex.tsv"
  python3 - "$1" <<'PY'
import re,sys
name=sys.argv[1]
parts=open(f'/root/a109c-probe-work/{name}.hex.tsv').read().rstrip('\n').split('\t')
body=bytes.fromhex(parts[3])
print(f"stored {name} sha={parts[1]} len={parts[2]} comment={'komentar probe' in body.decode()} "
      f"bs_runs_before_A={[len(m.group(1)) for m in re.finditer(rb'(\\+)A\[',body)]} "
      f"bs_runs_before_z={[len(m.group(1)) for m in re.finditer(rb'(\\+)z',body)]}")
PY
  root -N --raw -e "SHOW CREATE TRIGGER probe.$1" > "/root/a109c-probe-work/$1.show.tsv"
  python3 - "$1" <<'PY'
import re,sys
name=sys.argv[1]
data=open(f'/root/a109c-probe-work/{name}.show.tsv','rb').read()
print(f"showcreate {name} bytes={len(data)} comment={b'komentar probe' in data} "
      f"bs_runs_before_A={[len(m.group(1)) for m in re.finditer(rb'(\\+)A\[',data)]}")
PY
}
behav() { # label (trigger currently installed is the only one; caller drops)
  for acct in "a109c-acct-1" "A1z!" "bad acct"; do
    OUT=$(printf "INSERT INTO probe.t VALUES ('%s','%064d')" "$acct" 1 | root probe 2>&1); RC=$?
    # h value above is digits only (valid hex); report rc + msg tail
    echo "behav $1 account='$acct' rc=$RC $(echo "$OUT" | grep -o 'identity tidak valid' | head -1)"
    printf "DELETE FROM probe.t" | root probe >/dev/null 2>&1
  done
}
# V1 single + comments
mk v1_single_comments 1; root --comments probe < /root/a109c-probe-work/v1_single_comments.sql; show v1_single_comments; behav v1_single_comments
printf 'DROP TRIGGER probe.v1_single_comments' | root
# V2 double + comments
mk v2_double_comments 2; root --comments probe < /root/a109c-probe-work/v2_double_comments.sql; show v2_double_comments; behav v2_double_comments
# dump V2 schema, probe dump rendering, then import plain vs comments into probe2/probe3
MYSQL_PWD="$PW" mariadb-dump --no-defaults -h172.45.0.11 -uroot --no-data --triggers --routines --events --single-transaction --no-tablespaces probe > /root/a109c-probe-work/dump.sql 2>/root/a109c-probe-work/dump.err; echo "dump rc=$? bytes=$(stat -c %s /root/a109c-probe-work/dump.sql)"
python3 - <<'PY'
import re
data=open('/root/a109c-probe-work/dump.sql','rb').read()
print(f"dump comment={b'komentar probe' in data} bs_runs_before_A={[len(m.group(1)) for m in re.finditer(rb'(\\+)A\[',data)]} bs_runs_before_z={[len(m.group(1)) for m in re.finditer(rb'(\\+)z',data)]}")
PY
printf 'DROP TRIGGER probe.v2_double_comments' | root
# V3 double + skip-comments (default)
mk v3_double_skip 2; root probe < /root/a109c-probe-work/v3_double_skip.sql; show v3_double_skip; behav v3_double_skip
printf 'DROP TRIGGER probe.v3_double_skip' | root
# V4 single + skip
mk v4_single_skip 1; root probe < /root/a109c-probe-work/v4_single_skip.sql; show v4_single_skip; behav v4_single_skip
printf 'DROP TRIGGER probe.v4_single_skip' | root
# Import dump plain (default skip-comments) into probe (table exists, trigger absent)
root probe < /root/a109c-probe-work/dump.sql; echo "import-plain rc=$?"
show v2_double_comments; behav import_plain
printf 'DROP TRIGGER probe.v2_double_comments' | root
# Import dump with --comments
root --comments probe < /root/a109c-probe-work/dump.sql; echo "import-comments rc=$?"
show v2_double_comments; behav import_comments
printf 'DROP TRIGGER probe.v2_double_comments' | root
cleanup; trap - EXIT
echo "probe cleanup container=$(docker ps -a --filter name=a109c-probe -q | wc -l) network=$(docker network ls --filter name=a109c-probe-net -q | wc -l) workdir=$([ -e /root/a109c-probe-work ] && echo ada || echo bersih)"
