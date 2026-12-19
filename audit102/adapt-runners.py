#!/usr/bin/env python3
"""Adaptasi runner/harness audit101+v2 ke kandidat terintegrasi audit102."""
import pathlib, hashlib
ROOT = pathlib.Path(__file__).resolve().parents[2]
OUT = pathlib.Path(__file__).resolve().parent
CAND = OUT / "candidate"
def h(p): return hashlib.sha256(p.read_bytes()).hexdigest()
WG_MATCH = h(CAND/"final/paylist/paylist_match.php")
QRIS_MATCH = h(CAND/"final/bayarQR/qris_match.php")
DELTA = h(CAND/"principal-delta.sql")
def rep(s, old, new, n=1, label=""):
    c = s.count(old); assert c == n, f"{label}: {c}!={n} {old[:70]!r}"
    return s.replace(old, new)

# ---------- final-run (gabungan+topup) ----------
s = (ROOT/"audit101-publish/audit101/final-run.sh").read_text()
s = rep(s, "BASE=/root/audit101-final-work", "BASE=/root/audit102-integrated-work", label="base")
s = rep(s, '854e9937344e5d72a1a6af432400506cfa81258cdac8bbff303fad02e7e0e38b', WG_MATCH, label="wgmatch")
s = rep(s, '6322cb9c020490d93bcf4aaaacedf59202a79dc0a334ec8f314c5d533da38797', DELTA, label="delta")
# v2 DB 10.5.28 sesuai + collation sed
s = rep(s, """start_db() {
  docker run -d --name "$1" --network a101c-net --ip "$2" --hostname "$3" \\
    --memory=320m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \\
    mariadb:10.11.14""", """start_db() {
  docker run -d --name "$1" --network a101c-net --ip "$2" --hostname "$3" \\
    --memory=320m -v "$5:/tls:ro" -e MARIADB_ROOT_PASSWORD="$6" \\
    "$7\"""", label="startdb")
s = rep(s, 'start_db a101c-db-wg 172.32.0.98 a101c-db-wg 10101 "$BASE/tls/wg" "$ROOT_WG_PW"',
        'start_db a101c-db-wg 172.32.0.98 a101c-db-wg 10101 "$BASE/tls/wg" "$ROOT_WG_PW" mariadb:10.11.14', label="wgdb")
s = rep(s, 'start_db a101c-db-v2 172.32.0.99 a101c-db-v2 10102 "$BASE/tls/v2" "$ROOT_V2_PW"',
        'start_db a101c-db-v2 172.32.0.99 a101c-db-v2 10102 "$BASE/tls/v2" "$ROOT_V2_PW" mariadb:10.5.28', label="v2db")
s = rep(s, """docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a101c-db-v2 mariadb -h127.0.0.1 -uroot a101c_v2_iso \\
  < "$DEV2_SCHEMA" || { echo "GAGAL impor skema deV2"; exit 2; }""",
"""sed 's/utf8mb4_uca1400_ai_ci/utf8mb4_general_ci/g' "$DEV2_SCHEMA" \\
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a101c-db-v2 mariadb -h127.0.0.1 -uroot a101c_v2_iso \\
  || { echo "GAGAL impor skema deV2"; exit 2; }""", label="collation")
# overlay bayarQR terintegrasi + paylist helper
s = rep(s, 'docker cp "$BASE/$FINAL/bayarQR/qris_apply.php" "$1:/srv/a101c/html/bayarQR/qris_apply.php" || return 1',
'''docker cp "$BASE/$FINAL/bayarQR/qris_apply.php" "$1:/srv/a101c/html/bayarQR/qris_apply.php" || return 1
  for f in qris_match.php notify.php first_delivery_guard.php; do
    docker cp "$BASE/$FINAL/bayarQR/$f" "$1:/srv/a101c/html/bayarQR/$f" || return 1
  done''', label="overlay v2")
s = rep(s, "for f in paylist_match.php first_delivery_guard.php notify.php; do",
        "for f in paylist_match.php first_delivery_guard.php notify.php c2_fence.php disburse_guard.php; do", label="overlay wg")
s = s.replace("AUDIT101-FINAL", "AUDIT102-INTEGRATED").replace("audit101 final", "audit102 integrated")
(OUT/"final-run.sh").write_text(s)

# ---------- principal-run ----------
s = (ROOT/"audit101-publish/audit101/principal-run.sh").read_text()
s = rep(s, "BASE=/root/audit101-principal-work", "BASE=/root/audit102-integrated-work", label="pbase")
s = rep(s, "FINAL=final", "FINAL=candidate/final", label="pfinal")
s = rep(s, "TRIGGER=marker_guard_trigger.sql", "TRIGGER=candidate/marker_guard_trigger.sql", label="ptrig")
for old, new in [
 ("for f in principal-harness.php principal-gen-config.py finaltree-poin.php \\",
  "for f in principal-harness.php principal-gen-config.py candidate/finaltree-poin.php \\"),
 ("finaltree-kontak.php qris-release-ddl.sql support/kode_unik_alloc.php \\",
  "candidate/finaltree-kontak.php candidate/qris-release-ddl.sql candidate/support/kode_unik_alloc.php \\"),
 ("$FINAL/bayarQR/qris_apply.php $FINAL/paylist/paylist_apply.php checkpoint_sink.py \\",
  "$FINAL/bayarQR/qris_apply.php $FINAL/paylist/paylist_apply.php candidate/checkpoint_sink.py \\"),
 ("marker_guard_trigger.sql notify_principal.sql principal-delta.sql; do",
  "candidate/marker_guard_trigger.sql candidate/notify_principal.sql candidate/principal-delta.sql candidate/hashes-final.txt; do"),
 ("finaltree-poin.php finaltree-kontak.php; do", "candidate/finaltree-poin.php candidate/finaltree-kontak.php; do"),
 ('(cd "$BASE" && sha256sum -c "hashes-principal.txt")', '(cd "$BASE/candidate" && sha256sum -c hashes-final.txt)'),
 ('"$BASE/checkpoint_sink.py"', '"$BASE/candidate/checkpoint_sink.py"'),
 ('"$BASE/notify_principal.sql"', '"$BASE/candidate/notify_principal.sql"',),
 ('"$BASE/finaltree-poin.php"', '"$BASE/candidate/finaltree-poin.php"'),
 ('"$BASE/finaltree-kontak.php"', '"$BASE/candidate/finaltree-kontak.php"'),
]:
    n = s.count(old); assert n >= 1, old
    s = s.replace(old, new)
# sisa path candidate
for old, new in [
 ('"$BASE/qris-release-ddl.sql"', '"$BASE/candidate/qris-release-ddl.sql"'),
 ('"$BASE/topup-ddl.sql"', '"$BASE/candidate/topup-ddl.sql"'),
 ('"$BASE/notify_principal.sql"', '"$BASE/candidate/notify_principal.sql"'),
 ('"$BASE/principal-delta.sql"', '"$BASE/candidate/principal-delta.sql"'),
 ('"$BASE/support/kode_unik_alloc.php"', '"$BASE/candidate/support/kode_unik_alloc.php"'),
]:
    s = s.replace(old, new)
assert '"$BASE/principal-delta.sql"' not in s and '"$BASE/notify_principal.sql"' not in s
s = rep(s, "mariadb:10.11.14 --default-time-zone", '"$7" --default-time-zone', label="pstartdb")
s = rep(s, 'start_db a101a-db-wg 172.33.0.98 a101a-db-wg 10101 "$BASE/tls/wg" "$ROOT_WG_PW"',
        'start_db a101a-db-wg 172.33.0.98 a101a-db-wg 10101 "$BASE/tls/wg" "$ROOT_WG_PW" mariadb:10.11.14', label="pwgdb")
s = rep(s, 'start_db a101a-db-v2 172.33.0.99 a101a-db-v2 10102 "$BASE/tls/v2" "$ROOT_V2_PW"',
        'start_db a101a-db-v2 172.33.0.99 a101a-db-v2 10102 "$BASE/tls/v2" "$ROOT_V2_PW" mariadb:10.5.28', label="pv2db")
s = rep(s, """docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a101a-db-v2 mariadb -h127.0.0.1 -uroot a101a_v2_iso \\
  < "$DEV2_SCHEMA" || { echo "GAGAL impor skema deV2"; exit 2; }""",
"""sed 's/utf8mb4_uca1400_ai_ci/utf8mb4_general_ci/g' "$DEV2_SCHEMA" \\
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a101a-db-v2 mariadb -h127.0.0.1 -uroot a101a_v2_iso \\
  || { echo "GAGAL impor skema deV2"; exit 2; }""", label="pcollation")
s = rep(s, 'docker cp "$BASE/$FINAL/bayarQR/qris_apply.php" "$1:/srv/a101a/html/bayarQR/qris_apply.php" || return 1',
'''docker cp "$BASE/$FINAL/bayarQR/qris_apply.php" "$1:/srv/a101a/html/bayarQR/qris_apply.php" || return 1
  for f in qris_match.php notify.php first_delivery_guard.php; do
    docker cp "$BASE/$FINAL/bayarQR/$f" "$1:/srv/a101a/html/bayarQR/$f" || return 1
  done''', label="poverlay")
s = rep(s, "for f in paylist_match.php first_delivery_guard.php notify.php; do",
        "for f in paylist_match.php first_delivery_guard.php notify.php c2_fence.php disburse_guard.php; do", label="poverlaywg")
(OUT/"principal-run.sh").write_text(s)

# ---------- v2-run ----------
s = (ROOT/"audit102-work/v2/v2-run.sh").read_text()
s = rep(s, "BASE=/root/audit102v2-work", "BASE=/root/audit102-integrated-work", label="vbase")
s = rep(s, '854e9937344e5d72a1a6af432400506cfa81258cdac8bbff303fad02e7e0e38b', WG_MATCH, label="vwg")
s = rep(s, '6322cb9c020490d93bcf4aaaacedf59202a79dc0a334ec8f314c5d533da38797', DELTA, label="vdelta")
s = rep(s, '"$BASE/candidate/qris_match.php"', '"$BASE/$FINAL/bayarQR/qris_match.php"', n=3, label="vqrispath")
s = rep(s, '322d15db3a3d98b6784caa6ab11cb3b831b3acff30142af71d86188a069126ef', QRIS_MATCH, label="vqris")
s = rep(s, '"$BASE/candidate/notify.php"', '"$BASE/$FINAL/bayarQR/notify.php"', n=3, label="vnotifypath")
s = s.replace('candidate/qris_match.php candidate/notify.php principal-delta-v2.sql revoke-rawkey-v2.sql',
              'candidate/revoke-rawkey-v2.sql')
s = rep(s, '"$BASE/principal-delta-v2.sql"', '"$BASE/candidate/principal-delta.sql"', n=2, label="vdeltafile")
s = s.replace('11672dd0c5ba8cba8d720bfb70a0e2f03329d9288acf6becc51da04fb69f9333', DELTA)
s = rep(s, '"$BASE/revoke-rawkey-v2.sql"', '"$BASE/candidate/revoke-rawkey-v2.sql"', n=2, label="vrevoke")
s = rep(s, """sed -e "s/<schema_v2>/audit102v2_v2_iso/g" -e "s/<host>/172.%/g" \\
        -e "s/<writer_v2>/audit102v2_writer_v2/g" -e "s/<writer_host>/172.%/g" \\
        "$BASE/candidate/principal-delta.sql" \\""",
"""sed -n '/=== v2New ===/,$p' "$BASE/candidate/principal-delta.sql" \\
  | sed -e "s/<schema_v2>/audit102v2_v2_iso/g" -e "s/<host>/172.%/g" \\
        -e "s/<writer_v2>/audit102v2_writer_v2/g" -e "s/<writer_host>/172.%/g" \\""", label="vdeltaapply")
s = rep(s, "for f in paylist_match.php first_delivery_guard.php notify.php; do",
        "for f in paylist_match.php first_delivery_guard.php notify.php c2_fence.php disburse_guard.php; do", label="voverlaywg")
s = rep(s, '''  docker cp "$BASE/$FINAL/bayarQR/notify.php" "$c:/srv/a102v2/html/bayarQR/notify.php" || exit 2''',
'''  docker cp "$BASE/$FINAL/bayarQR/notify.php" "$c:/srv/a102v2/html/bayarQR/notify.php" || exit 2
  docker cp "$BASE/$FINAL/bayarQR/first_delivery_guard.php" "$c:/srv/a102v2/html/bayarQR/first_delivery_guard.php" || exit 2''', label="vfdg")
s = s.replace("chown 1000:1005 /srv/a102v2/html/bayarQR/qris_match.php /srv/a102v2/html/bayarQR/notify.php; chmod 0644 /srv/a102v2/html/bayarQR/qris_match.php /srv/a102v2/html/bayarQR/notify.php",
              "chown 1000:1005 /srv/a102v2/html/bayarQR/qris_match.php /srv/a102v2/html/bayarQR/notify.php /srv/a102v2/html/bayarQR/first_delivery_guard.php; chmod 0644 /srv/a102v2/html/bayarQR/qris_match.php /srv/a102v2/html/bayarQR/notify.php /srv/a102v2/html/bayarQR/first_delivery_guard.php")
(OUT/"v2-run.sh").write_text(s)

# definer terpisah di ketiga runner
for _f, _p, _u in [("final-run.sh", "A101C", "a101c"), ("principal-run.sh", "A101A", "a101a"),
                   ("v2-run.sh", "A102V2", "audit102v2")]:
    s = (OUT/_f).read_text()
    s = rep(s, f"export {_p}_NOTIFY_WG_PW=$(pw) {_p}_NOTIFY_V2_PW=$(pw)",
            f"export {_p}_NOTIFY_WG_PW=$(pw) {_p}_NOTIFY_V2_PW=$(pw)\nexport {_p}_DEF_WG_PW=$(pw) {_p}_DEF_V2_PW=$(pw)", label="defpw")
    s = rep(s, f"CREATE USER '{_u}_writer_wg'@'172.%' IDENTIFIED BY '${_p}_WR_WG_PW' REQUIRE SSL;",
            f"CREATE USER '{_u}_writer_wg'@'172.%' IDENTIFIED BY '${_p}_WR_WG_PW' REQUIRE SSL;\n  CREATE USER '{_u}_definer_wg'@'172.%' IDENTIFIED BY '${_p}_DEF_WG_PW' REQUIRE SSL;", label="defwg")
    s = rep(s, f"CREATE USER '{_u}_writer_v2'@'172.%' IDENTIFIED BY '${_p}_WR_V2_PW' REQUIRE SSL;",
            f"CREATE USER '{_u}_writer_v2'@'172.%' IDENTIFIED BY '${_p}_WR_V2_PW' REQUIRE SSL;\n  CREATE USER '{_u}_definer_v2'@'172.%' IDENTIFIED BY '${_p}_DEF_V2_PW' REQUIRE SSL;", label="defv2")
    s = s.replace(f's/<writer_wg>/{_u}_writer_wg/g', f's/<definer_wg>/{_u}_definer_wg/g')
    s = s.replace(f's/<writer_v2>/{_u}_writer_v2/g', f's/<definer_v2>/{_u}_definer_v2/g')
    s = s.replace('s/<writer_host>/172.%/g', 's/<definer_host>/172.%/g')
    (OUT/_f).write_text(s)

# ---------- harness: topup T1/G1 bound ----------
s = (ROOT/"audit101-publish/audit101/topup-harness.php").read_text()
s = rep(s, """ck('T1 notify topup 089900000001 composed principal: HTTP 200 ACK ambiguous durabel (route-hold, principal tanpa SELECT tombstone/generasi), nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && ($row1['match_status'] ?? '') === 'ambiguous'""",
"""ck('T1 notify topup 089900000001 composed principal: HTTP 200 ACK ambiguous durabel candidates=1 karantina terikat payment/pelanggan persis, nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($r[1]['match']['candidates'] ?? -1) === 1
    && ($r[1]['match']['quarantined'] ?? null) === true
    && ($row1['matched_id_pelanggan'] ?? null) === '089900000001'
    && (int)($row1['matched_id_payment'] ?? 0) === $pid1
    && ($row1['match_status'] ?? '') === 'ambiguous'""", label="T1")
s = rep(s, """ck('G1 pelanggan legacy 999900001 composed principal: 200 ACK ambiguous durabel nol kredit (kontrol route-hold sama)',
    $r[0] === 200 && ($rowC1['match_status'] ?? '') === 'ambiguous'""",
"""ck('G1 pelanggan legacy 999900001 composed principal: 200 ACK ambiguous durabel candidates=1 karantina terikat payment/pelanggan persis, nol kredit',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'ambiguous'
    && (int)($r[1]['match']['candidates'] ?? -1) === 1
    && ($r[1]['match']['quarantined'] ?? null) === true
    && ($rowC1['matched_id_pelanggan'] ?? null) === '999900001'
    && (int)($rowC1['matched_id_payment'] ?? 0) === $pidC1
    && ($rowC1['match_status'] ?? '') === 'ambiguous'""", label="G1")
(OUT/"topup-harness.php").write_text(s)
for f in ["gabungan-harness.php", "gabungan-gen-config.py", "principal-harness.php", "principal-gen-config.py"]:
    (OUT/f).write_text((ROOT/"audit101-publish/audit101"/f).read_text())
for f in ["v2-harness.php", "v2-gen-config.py"]:
    (OUT/f).write_text((ROOT/"audit102-work/v2"/f).read_text())

# principal harness +R8g/R8h mutasi candidates/snapshot
s = (OUT/"principal-harness.php").read_text()
s = rep(s, """// ===== C: pelanggan biasa WG =====""",
"""// Audit102 integrasi R1 composed: mutasi candidates saja
// (hash tersimpan utuh) wajib 500 park, pulih ACK 200.
$opDoc = json_decode((string)$opOrig['result_json'], true);
$opDoc['tuple']['candidates'] = [424242];
$opMut = json_encode($opDoc, JSON_UNESCAPED_SLASHES);
$stT = $wg->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE payment_id=?");
$stT->bind_param('si', $opMut, $pid1); $stT->execute(); $stT->close();
$r = postNotify('A101A-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8g mutasi candidates saja hash tersimpan utuh: duplikat 500 park nol efek (hash kanonis penuh R1)',
    $r[0] === 500 && saldoMitra($mitra1) === 57000
    && qn($wg, "SELECT COUNT(*) n FROM pemasukan_hotspot WHERE idtrx='A101A-T1'") === 1,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$opDoc = json_decode((string)$opOrig['result_json'], true);
$opDoc['tuple']['ledger_snapshot_ids'] = [424243];
$opMut = json_encode($opDoc, JSON_UNESCAPED_SLASHES);
$stT = $wg->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE payment_id=?");
$stT->bind_param('si', $opMut, $pid1); $stT->execute(); $stT->close();
$r = postNotify('A101A-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8h mutasi ledger_snapshot_ids saja hash tersimpan utuh: duplikat 500 park nol efek',
    $r[0] === 500 && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));
$stT = $wg->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE payment_id=?");
$stT->bind_param('si', $origJson, $pid1); $stT->execute(); $stT->close();
$r = postNotify('A101A-E1', $amt1, $T_WG, sprintf($X_WG, $fmt($amt1)));
ck('R8i tuple dipulihkan sesudah mutasi candidates/snapshot: ACK 200 lagi',
    $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
    && saldoMitra($mitra1) === 57000,
    'http=' . $r[0] . ' resp=' . json_encode($r[1]));

// ===== C: pelanggan biasa WG =====""", label="R8g")
(OUT/"principal-harness.php").write_text(s)

# v2 harness +N13/N14/N15
s = (OUT/"v2-harness.php").read_text()
s = rep(s, """    // ===== U: UNKNOWN commit ekonomi v2 =====""",
"""    // Audit102 integrasi cermin R1 v2: mutasi candidates/
    // snapshot saja (hash tersimpan utuh) wajib 500 park.
    $opDoc = json_decode((string)$opOrig['result_json'], true);
    $opDoc['tuple']['candidates'] = [424242];
    $opMut = json_encode($opDoc, JSON_UNESCAPED_SLASHES);
    $stT = $v2->prepare("UPDATE qris_release_operations SET result_json=? WHERE payment_id=?");
    $stT->bind_param('si', $opMut, $pid); $stT->execute(); $stT->close();
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('N13 mutasi candidates saja hash tersimpan utuh v2: duplikat 500 park nol efek (hash kanonis penuh)',
        $r[0] === 500 && fin($pel, $pid)['ledger'] === 1,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $opDoc = json_decode((string)$opOrig['result_json'], true);
    $opDoc['tuple']['ledger_snapshot_ids'] = [424243];
    $opMut = json_encode($opDoc, JSON_UNESCAPED_SLASHES);
    $stT = $v2->prepare("UPDATE qris_release_operations SET result_json=? WHERE payment_id=?");
    $stT->bind_param('si', $opMut, $pid); $stT->execute(); $stT->close();
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('N14 mutasi ledger_snapshot_ids saja hash tersimpan utuh v2: duplikat 500 park nol efek',
        $r[0] === 500 && fin($pel, $pid)['ledger'] === 1,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));
    $stT = $v2->prepare("UPDATE qris_release_operations SET result_json=? WHERE payment_id=?");
    $stT->bind_param('si', $origJson, $pid); $stT->execute(); $stT->close();
    $r = postNotify('A102V2-E1', $amt, $T, $X($amt));
    ck('N15 tuple dipulihkan sesudah mutasi candidates/snapshot v2: ACK 200 lagi',
        $r[0] === 200 && ($r[1]['match']['status'] ?? '') === 'matched'
        && fin($pel, $pid)['ledger'] === 1,
        'http=' . $r[0] . ' resp=' . json_encode($r[1]));

    // ===== U: UNKNOWN commit ekonomi v2 =====""", label="N13")
(OUT/"v2-harness.php").write_text(s)
print("WG_MATCH", WG_MATCH); print("QRIS_MATCH", QRIS_MATCH); print("DELTA", DELTA)
