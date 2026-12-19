import pathlib
p = pathlib.Path(__file__).with_name('final-run.sh')
s = p.read_text()
s = s.replace('BASE=/root/audit101c-gabungan-work', 'BASE=/root/audit101-final-work')
s = s.replace('candidate/topup-ddl.sql candidate/hashes-candidate.txt',
              'candidate/topup-ddl.sql candidate/hashes-final.txt candidate/principal-delta.sql candidate/grant-delta.sql')
s = s.replace('(cd "$BASE/candidate" && sha256sum -c hashes-candidate.txt)',
              '(cd "$BASE/candidate" && sha256sum -c hashes-final.txt)')
# hash checks final candidate
s = s.replace('''[ "$(sha256sum "$BASE/candidate/notify_principal.sql" | cut -d' ' -f1)" = "d03def7576ff73372174a14a4f3ffc6e9000f1d49ece5af996726d115e8af977" ] || { echo "GAGAL hash principal audit94 d03def75"; exit 2; }''',
'''[ "$(sha256sum "$BASE/candidate/notify_principal.sql" | cut -d' ' -f1)" = "d03def7576ff73372174a14a4f3ffc6e9000f1d49ece5af996726d115e8af977" ] || { echo "GAGAL hash principal audit94 d03def75"; exit 2; }
[ "$(sha256sum "$BASE/$FINAL/paylist/paylist_match.php" | cut -d' ' -f1)" = "854e9937344e5d72a1a6af432400506cfa81258cdac8bbff303fad02e7e0e38b" ] || { echo "GAGAL hash match principal audit101 854e9937"; exit 2; }
[ "$(sha256sum "$BASE/candidate/principal-delta.sql" | cut -d' ' -f1)" = "6322cb9c020490d93bcf4aaaacedf59202a79dc0a334ec8f314c5d533da38797" ] || { echo "GAGAL hash principal-delta 6322cb9c"; exit 2; }
[ "$(sha256sum "$BASE/candidate/grant-delta.sql" | cut -d' ' -f1)" = "885c241644b122d876f719ee62464d1d996e3ac2dca235779e81dcebe73fe265" ] || { echo "GAGAL hash grant-delta B 885c2416"; exit 2; }''')
# apply principal delta after trigger v2, before docker run exec
anchor = '''ck "trigger marker kandidat A100 v2 terpasang" $?
docker run -d --name a101c-exec'''
delta = '''ck "trigger marker kandidat A100 v2 terpasang" $?
# Audit101 final: delta principal (grant sempit+view hash+INSERT
# watch+REVOKE releases WG; v2 revoke ditahan) — koreksi atas
# grant-delta B, diterapkan literal placeholder saja.
sed -n '/=== Warganet ===/,/=== v2New ===/p' "$BASE/candidate/principal-delta.sql" \\
  | sed -e "s/<schema_wg>/a101c_wg_iso/g" -e "s/<host>/172.%/g" \\
        -e "s/<writer_wg>/a101c_writer_wg/g" -e "s/<writer_host>/172.%/g" \\
  | docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a101c-db-wg mariadb -h127.0.0.1 -uroot
ck "delta principal wg audit101 final (grant sempit+view+revoke releases)" $?
sed -n '/=== v2New ===/,$p' "$BASE/candidate/principal-delta.sql" \\
  | sed -e "s/<schema_v2>/a101c_v2_iso/g" -e "s/<host>/172.%/g" \\
        -e "s/<writer_v2>/a101c_writer_v2/g" -e "s/<writer_host>/172.%/g" \\
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a101c-db-v2 mariadb -h127.0.0.1 -uroot
ck "delta principal v2 audit101 final (legacy tombstone+view, revoke ditahan)" $?
docker run -d --name a101c-exec'''
assert anchor in s
s = s.replace(anchor, delta)
s = s.replace('AUDIT101-C $MODE', 'AUDIT101-FINAL $MODE')
s = s.replace('# Audit100-D gabungan final runner', '# Audit101 final gabungan+topup runner (kandidat beku principal+delta)')
p.write_text(s)
print('adapted', len(s))
