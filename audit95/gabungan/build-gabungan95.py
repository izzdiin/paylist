#!/usr/bin/env python3
"""Audit95-D: bangun runner/harness/gen-config gabungan dari
basis audit93 gabungan (47/0) + komposisi audit94:
authority c88fd4d1 kedua tree, sink e27e9963 + pin provisi
bootstrap->established, trigger audit95-C 53033a6c (rerun run3; run2 memakai
trigger audit94 bc272617) + principal d03def75
diterapkan literal (sed placeholder) di kedua DB iso, harness
+ E1 duplicate sah marker/no-op, E2 notify ditolak ubah marker
+ konsumsi manual-release, E3-E5 suffix recovery.
Overlay final/ + sink + SQL disalin terpisah (hash diverifikasi
runner). Produksi tidak disentuh."""
import pathlib, re, sys
ROOT = pathlib.Path(__file__).resolve().parents[2]
SRC = ROOT / "audit93-work/gabungan"
OUT = pathlib.Path(__file__).resolve().parent

def base(t):
    for a, b in [("a93g", "a95g"), ("A93G", "A95G"),
                 ("audit93-gabungan", "audit95-gabungan"),
                 ("AUDIT93 gabungan", "AUDIT95 gabungan"),
                 ("Audit93 gabungan", "Audit95 gabungan"),
                 ("audit93", "audit95"), ("Audit93", "Audit95"),
                 ("AUDIT93", "AUDIT95"), ("18793", "18795"),
                 ("18607", "18617"), ("18608", "18618"),
                 ("9301", "9501"), ("9302", "9502"),
                 ("9203", "9503"), ("923", "953"),
                 ("921", "951"), ("922", "952")]:
        t = t.replace(a, b)
    return t

# ---------- gen-config: pin provisi audit94 ----------
g = base((SRC / "gabungan-gen-config.py").read_text())
g = g.replace('''Usage: gabungan-gen-config.py <out> <enabled 0|1> <dest_wg 0|1>
       <dest_v2 0|1> <fault 0|1> <jdev> <jino> <genesis>
       <ldev> <lino>''',
'''Usage: gabungan-gen-config.py <out> <enabled 0|1> <dest_wg 0|1>
       <dest_v2 0|1> <fault 0|1> <jdev> <jino> <genesis>
       <ldev> <lino> [bootstrap_genesis|established]''')
g = g.replace('jdev, jino, genesis, ldev, lino = sys.argv[6:11]',
'''jdev, jino, genesis, ldev, lino = sys.argv[6:11]
prov_mode = sys.argv[11] if len(sys.argv) > 11 else "bootstrap_genesis"''')
g = g.replace('''    # Audit95 rerun gabungan: sink CAS iso host laptopgrt2
    # (172.30.0.1 gateway network iso), http hanya staging iso;
    # produksi wajib https + ca_file terpin (belum terprovisi).
    "checkpoint": {
        "url": "http://172.30.0.1:18795",
        "allow_http_staging": True,
        "key_file": "/srv/a95g/authority/checkpoint.key",
        "timeout_seconds": 3,
    },''',
'''    # Audit95 gabungan: sink CAS audit94 iso host laptopgrt2
    # (172.30.0.1 gateway network iso), http hanya staging iso;
    # produksi wajib https + ca_file terpin (belum terprovisi).
    # Pin provisi audit94 wajib persis authority+genesis.
    "checkpoint": {
        "url": "http://172.30.0.1:18795",
        "allow_http_staging": True,
        "key_file": "/srv/a95g/authority/checkpoint.key",
        "timeout_seconds": 3,
        "provisioning": {
            "mode": prov_mode,
            "provision_id": "prov-a95-gabungan-01",
            "authority_id": "audit95-gabungan-staging-executor-host-only",
            "genesis_sha256": genesis,
        },
    },''')
assert "provisioning" in g and "prov-a95" in g
(OUT / "gabungan-gen-config.py").write_text(g)

# ---------- harness: + E1..E5 sebelum C2 ----------
h = base((SRC / "gabungan-harness.php").read_text())
h = h.replace("// Audit95 gabungan deferred handoff",
              "// Audit95-D gabungan final: basis audit93 + trigger/\n"
              "// principal/authority/sink audit94, + E1-E5")
extra = r'''
// ===== E: komposisi audit94 di topologi yang sama =====
// E1 duplicate sah: ingress ulang origin wg yang sudah
// bermarker handoff-closed (closure A7) lewat principal
// notify+trigger audit94: tepat 1 baris, nol kredit kedua.
$fE = finV2($pelH, $pidH);
$rDup = postNotify('warganet', 'A95G-H1', $amtH, $T_WG,
    sprintf($X_WG, $fmt($amtH)));
ck('E1 duplicate sah origin bermarker closure: 1 baris nol kredit kedua',
    ($rDup[0] ?? 0) === 200
    && qn($wg, "SELECT COUNT(*) n FROM paylist_log WHERE dedupe_key='A95G-H1'") === 1
    && finV2($pelH, $pidH) === $fE,
    'http=' . ($rDup[0] ?? '?') . ' ' . json_encode($rDup[1]));
// E2 principal notify audit94: no-op persis marker lolos,
// ubah nyata marker ditolak trigger, konsumsi manual-release
// v2 ditolak grant (dicabut audit94).
function notifyConn95($host, $user, $passEnv, $db, $ca) {
    mysqli_report(MYSQLI_REPORT_OFF);
    $c = mysqli_init();
    $c->ssl_set(null, null, $ca, null, null);
    $ok = $c->real_connect($host, $user, (string)getenv($passEnv),
        $db, 3306, null,
        MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
    return $ok ? $c : null;
}
$ncWg = notifyConn95($WG_HOST, 'paylist_notify_wg',
    'A95G_NOTIFY_WG_PW', 'a95g_wg_iso', "$ROOT/authority/ca-wg.pem");
$ncV2 = notifyConn95($V2_HOST, 'qris_notify_v2',
    'A95G_NOTIFY_V2_PW', 'a95g_v2_iso', "$ROOT/authority/ca-v2.pem");
$noopOk = $ncWg && $ncWg->query(
    "UPDATE paylist_log SET id=id WHERE dedupe_key='A95G-H1'");
$mutOk = $ncWg && $ncWg->query(
    "UPDATE paylist_log SET amount=amount+1 WHERE dedupe_key='A95G-H1'");
$mutErr = $ncWg ? $ncWg->error : 'koneksi notify wg gagal';
$consOk = $ncV2 && $ncV2->query(
    "UPDATE qris_manual_releases SET consumed_at=NOW() WHERE 1=1");
$consErr = $ncV2 ? $ncV2->error : 'koneksi notify v2 gagal';
ck('E2 notify audit94: no-op marker lolos, ubah marker + konsumsi release ditolak',
    $noopOk === true && $mutOk === false && $consOk === false
    && finV2($pelH, $pidH) === $fE,
    "mutErr=$mutErr consErr=$consErr");
if ($ncWg) $ncWg->close();
if ($ncV2) $ncV2->close();
// E3-E5 suffix recovery authority/sink audit94: record sah
// berantai di journal+anchor, sink tertinggal (crash sebelum
// ack) -> reconcile BLOCK, recovery disabled dorong suffix
// tepat 1, reconcile exact, nol kredit baru.
function journalTail95() { global $ROOT;
    $lines = file("$ROOT/authority/cross-audit.jsonl") ?: [];
    $d = json_decode(trim(end($lines)), true);
    return is_array($d) ? $d : [];
}
function canon95($v) {
    if (is_array($v)) {
        $isList = array_keys($v) === range(0, count($v) - 1);
        if (!$isList) ksort($v);
        foreach ($v as $k => $x) $v[$k] = canon95($x);
    }
    return $v;
}
$tail95 = journalTail95(); $cfg95 = cfgRead();
$rec95 = ['kind' => 'release_outcome',
    'checked_at' => date('Y-m-d H:i:s'), 'actor' => 'Izzudin',
    'actor_role' => 'operator',
    'authority_id' => (string)$cfg95['authority_id'],
    'seq' => (int)$tail95['seq'] + 1,
    'prev_sha256' => (string)$tail95['record_sha256'],
    'note' => 'simulasi crash sebelum ack sink audit95'];
$rec95['record_sha256'] = hash('sha256', $rec95['prev_sha256']
    . '|' . json_encode(canon95($rec95), JSON_UNESCAPED_SLASHES));
file_put_contents("$ROOT/authority/cross-audit.jsonl",
    json_encode($rec95, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
$anchor95 = "$ROOT/authority/cross-audit.jsonl.head-anchor.json";
$a95 = json_decode((string)file_get_contents($anchor95), true);
$a95['seq'] = $rec95['seq']; $a95['head_sha256'] = $rec95['record_sha256'];
$a95['records'] = $rec95['seq'] + 1;
$a95['updated_at'] = date('Y-m-d H:i:s');
file_put_contents($anchor95, json_encode($a95) . "\n");
chown($anchor95, 1000); chgrp($anchor95, 1005); chmod($anchor95, 0660);
$rel = cli('paylist', '--journal-reconcile --actor=Izzudin');
ck('E3 suffix tertunda reconcile BLOCK checkpoint (sink audit94 tertinggal)',
    empty($rel['ok'])
    && ($rel['authority_decision'] ?? '') === 'BLOCK_CHECKPOINT',
    json_encode($rel));
$cfg95 = cfgRead(); $cfg95['release_enabled'] = false; cfgWrite($cfg95);
$rel = cli('paylist', '--checkpoint-recover --actor=Izzudin');
ck('E4 recovery disabled dorong suffix pushed1 nol kredit baru',
    !empty($rel['ok']) && (int)($rel['checkpoint_pushed'] ?? -1) === 1
    && finV2($pelH, $pidH) === $fE, json_encode($rel));
$cfg95 = cfgRead(); $cfg95['release_enabled'] = true; cfgWrite($cfg95);
$rel = cli('paylist', '--journal-reconcile --actor=Izzudin');
ck('E5 reconcile exact sesudah suffix recovery seq=' . $rec95['seq'],
    !empty($rel['ok'])
    && (int)($rel['checkpoint_seq'] ?? -1) === (int)$rec95['seq'],
    json_encode($rel));
'''
# D2/D3: baris legacy sintetis hanya bisa disisipkan writer
# otoritas (trigger audit94 menolak admin/notify) — sama
# seperti iso checkpoint audit93. Hapus tetap admin harness.
h = h.replace(
    "$legacyHash = hash('sha256', 'audit95-legacy-marker-sintetis');\n"
    "$wg->query(\"INSERT INTO paylist_log",
    "$legacyHash = hash('sha256', 'audit95-legacy-marker-sintetis');\n"
    "function writerConn95() { global $WG_HOST, $ROOT;\n"
    "    mysqli_report(MYSQLI_REPORT_OFF);\n"
    "    $c = mysqli_init();\n"
    "    $c->ssl_set(null, null, \"$ROOT/authority/ca-wg.pem\", null, null);\n"
    "    $ok = $c->real_connect($WG_HOST, 'a95g_writer_wg',\n"
    "        (string)getenv('A95G_WR_WG_PW'), 'a95g_wg_iso', 3306, null,\n"
    "        MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);\n"
    "    return $ok ? $c : null;\n"
    "}\n"
    "$wr95 = writerConn95();\n"
    "$wr95->query(\"INSERT INTO paylist_log")
h = h.replace(
    "$wg->query(\"INSERT INTO paylist_log (device,source_pkg,amount,"
    "raw_title,raw_text,notif_time,dedupe_key,match_status,apply_note",
    "$wr95->query(\"INSERT INTO paylist_log (device,source_pkg,amount,"
    "raw_title,raw_text,notif_time,dedupe_key,match_status,apply_note")
assert "writerConn95" in h and h.count("$wr95->query") == 2
anchor = "ck('C2 invarian 918/919/920"
assert anchor in h
h = h.replace(anchor, extra + anchor, 1)
(OUT / "gabungan-harness.php").write_text(h)

# ---------- runner ----------
r = base((SRC / "gabungan-run.sh").read_text())
r = r.replace("# Audit95 gabungan runner",
              "# Audit95-D gabungan final runner")
r = r.replace("BASE=/root/audit95-gabungan-work",
              "BASE=/root/audit95-gabungan-work")
# prasyarat + hash audit94
r = r.replace("final/bayarQR/qris_apply.php final/paylist/paylist_apply.php checkpoint_sink.py; do",
              "final/bayarQR/qris_apply.php final/paylist/paylist_apply.php checkpoint_sink.py \\\n         marker_guard_trigger.sql notify_principal.sql; do")
r = r.replace('grep -q "Audit95 checkpoint integrasi"',
              'grep -q "Audit93 checkpoint integrasi"')
r = r.replace('''  && grep -q "audit85-handoff" "$BASE/final/bayarQR/release_authority.php" \\''',
'''  && grep -q "audit85-handoff" "$BASE/final/bayarQR/release_authority.php" \\
  && grep -q "paylist_checkpoint_empty_sink_gate" "$BASE/final/bayarQR/release_authority.php" \\''')
r = r.replace("b0db9ba29b06175c8cf7e8cc41fdb9984cf624f04f5c0f5993d317c149f7d9a6",
              "c88fd4d13cc4aafa2000c0bc223075ff3ba12d0624a35684c19b70af4df72148")
r = r.replace("hash authority checkpoint b0db9ba2",
              "hash authority audit94 c88fd4d1")
r = r.replace("cd530dd796654eb3cb2853f701301f7c405f850e4e2b4663edfc12201bd827c4",
              "e27e9963b5636261e29b97527be394b7217f9e13ce937179521ad7b9a3a3f20a")
r = r.replace("hash sink CAS cd530dd7", "hash sink audit94 e27e9963")
r = r.replace('''[ "$(sha256sum "$BASE/finaltree-poin.php"''',
'''[ "$(sha256sum "$BASE/marker_guard_trigger.sql" | cut -d' ' -f1)" = "53033a6cf406736f8ed2c28afb00578fcded86ae163284415eb43bcbe959e0c5" ] || { echo "GAGAL hash trigger audit95-C 53033a6c"; exit 2; }
[ "$(sha256sum "$BASE/notify_principal.sql" | cut -d' ' -f1)" = "d03def7576ff73372174a14a4f3ffc6e9000f1d49ece5af996726d115e8af977" ] || { echo "GAGAL hash principal audit94 d03def75"; exit 2; }
[ "$(sha256sum "$BASE/finaltree-poin.php"''')
# env notify, buang web pw
r = r.replace("export A95G_WEB_WG_PW=$(pw) A95G_WEB_V2_PW=$(pw)",
              "export A95G_NOTIFY_WG_PW=$(pw) A95G_NOTIFY_V2_PW=$(pw)")
r = r.replace("""  CREATE USER 'a95g_web_wg'@'172.%' IDENTIFIED BY '$A95G_WEB_WG_PW';
""", "")
r = r.replace("""  CREATE USER 'a95g_web_v2'@'172.%' IDENTIFIED BY '$A95G_WEB_V2_PW';
""", "")
# ganti grant_web lebar -> principal+trigger audit94 literal
start = r.index("# Web least-privilege:")
end = r.index("docker run -d --name a95g-exec")
principal = r'''# Principal notify audit94 + trigger marker audit95-C
# (BINARY byte equality) diterapkan LITERAL
# dari notify_principal.sql / marker_guard_trigger.sql (sed
# placeholder schema/host/password/writer/matched_id saja).
# Pool web umum tidak dibuat: db_config = principal notify.
sed -n '/=== Warganet/,/=== v2New/p' "$BASE/notify_principal.sql" \
  | sed -e "s/<schema_wg>/a95g_wg_iso/g" -e "s/<host>/172.%/g" \
        -e "s/<dari-secret-store>/$A95G_NOTIFY_WG_PW/g" \
  | docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a95g-db-wg mariadb -h127.0.0.1 -uroot
ck "principal notify wg audit94 literal (tanpa ops/DELETE/DDL)" $?
sed -n '/=== v2New/,$p' "$BASE/notify_principal.sql" \
  | sed -e "s/<schema_v2>/a95g_v2_iso/g" -e "s/<host>/172.%/g" \
        -e "s/<dari-secret-store>/$A95G_NOTIFY_V2_PW/g" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a95g-db-v2 mariadb -h127.0.0.1 -uroot
ck "principal notify v2 audit94 literal (konsumsi release dicabut)" $?
sed -e 's/<schema>/a95g_wg_iso/g' -e 's/<log>/paylist_log/g' \
  -e 's/<matched_id>/matched_id_payment/g' \
  -e 's/<writer_user>/a95g_writer_wg/g' "$BASE/marker_guard_trigger.sql" \
  | docker exec -i -e MYSQL_PWD="$ROOT_WG_PW" a95g-db-wg mariadb -h127.0.0.1 -uroot
ck "trigger marker audit95-C wg terpasang" $?
sed -e 's/<schema>/a95g_v2_iso/g' -e 's/<log>/qris_notif_log/g' \
  -e 's/<matched_id>/matched_id_proforma/g' \
  -e 's/<writer_user>/a95g_writer_v2/g' "$BASE/marker_guard_trigger.sql" \
  | docker exec -i -e MYSQL_PWD="$ROOT_V2_PW" a95g-db-v2 mariadb -h127.0.0.1 -uroot
ck "trigger marker audit95-C v2 terpasang" $?
'''
r = r[:start] + principal + r[end:]
# setup_common: notify + TLS CA
r = r.replace("setup_common() { # container dbhost webuser webpw dbname",
              "setup_common() { # container dbhost notifyuser notifypw dbname cafile")
r = r.replace('''\\$conn = new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306);
if (\\$conn->connect_error) { die('db iso gagal'); }''',
'''\\$conn = mysqli_init();
\\$conn->ssl_set(null, null, '/srv/a95g/html/ca-db.pem', null, null);
\\$conn->real_connect(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME, 3306, null,
    MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT);
if (\\$conn->connect_error) { die('db iso gagal'); }''')
r = r.replace('''  docker cp "$BASE/gen/db_config.php" "$1:/srv/a95g/html/db_config.php" || return 1
  rm -f "$BASE/gen/db_config.php" "$BASE/gen/csrf.php"''',
'''  docker cp "$BASE/gen/db_config.php" "$1:/srv/a95g/html/db_config.php" || return 1
  docker cp "$6" "$1:/srv/a95g/html/ca-db.pem" || return 1
  rm -f "$BASE/gen/db_config.php" "$BASE/gen/csrf.php"''')
r = r.replace('setup_common a95g-exec 172.30.0.98 a95g_web_wg "$A95G_WEB_WG_PW" a95g_wg_iso',
              'setup_common a95g-exec 172.30.0.98 paylist_notify_wg "$A95G_NOTIFY_WG_PW" a95g_wg_iso "$BASE/tls/wg/ca.pem"')
r = r.replace('setup_common a95g-nonexec 172.30.0.99 a95g_web_v2 "$A95G_WEB_V2_PW" a95g_v2_iso',
              'setup_common a95g-nonexec 172.30.0.99 qris_notify_v2 "$A95G_NOTIFY_V2_PW" a95g_v2_iso "$BASE/tls/v2/ca.pem"')
r = r.replace('ck "setup executor web1002 disjoint db_config web wg saja"',
              'ck "setup executor web1002 db_config principal notify wg saja"')
r = r.replace('ck "setup non-executor web1002 db_config web v2 saja tanpa provisi"',
              'ck "setup non-executor web1002 db_config principal notify v2 saja tanpa provisi"')
# sink config provisioning audit94 + marker established + flip
r = r.replace('''cfg = {"authority_id": "audit95-gabungan-staging-executor-host-only",
       "genesis_sha256": sys.argv[3],
       "hmac_key_hex": open(sys.argv[2]).read().strip(),
       "store_path": sys.argv[4], "bind": "172.30.0.1", "port": 18795}''',
'''cfg = {"authority_id": "audit95-gabungan-staging-executor-host-only",
       "genesis_sha256": sys.argv[3],
       "hmac_key_hex": open(sys.argv[2]).read().strip(),
       "store_path": sys.argv[4], "bind": "172.30.0.1", "port": 18795,
       "provisioning": {"mode": "bootstrap_genesis",
                        "provision_id": "prov-a95-gabungan-01",
                        "authority_id": "audit95-gabungan-staging-executor-host-only",
                        "genesis_sha256": sys.argv[3]}}''')
r = r.replace('ck "genesis tercheckpoint via recovery disabled pushed1" $?; has "$OUT" \'"ok":true\' || exit 2',
'''ck "genesis tercheckpoint via recovery disabled pushed1" $?; has "$OUT" '"ok":true' || exit 2
[ -f "$BASE/gen/cp.jsonl.established.json" ] && [ "$(stat -c %a "$BASE/gen/cp.jsonl.established.json")" = "600" ]
ck "marker established sink audit94 persisten 0600 sesudah ack genesis" $?''')
r = r.replace('''python3 "$BASE/gabungan-gen-config.py" "$BASE/gen/config.json" 1 1 1 0 \\
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" >/dev/null || exit 2''',
'''python3 "$BASE/gabungan-gen-config.py" "$BASE/gen/config.json" 1 1 1 0 \\
  "$JDEV" "$JINO" "$GEN" "$LDEV" "$LINO" established >/dev/null || exit 2''')
r = r.replace("-e A95G_WEB_WG_PW -e A95G_WEB_V2_PW",
              "-e A95G_NOTIFY_WG_PW -e A95G_NOTIFY_V2_PW -e A95G_WR_WG_PW")
r = r.replace("authority identik b0db9ba2", "authority audit94 identik c88fd4d1")
r = r.replace("checkpoint_sink.py cd530dd7", "checkpoint_sink.py audit94 e27e9963")
r = r.replace("checkpoint CAS + scan", "checkpoint bootstrap audit94 + scan")
for bad in ["a93g", "A93G", "b0db9ba2", "cd530dd7", "A95G_WEB", "grant_web"]:
    assert bad not in r, bad
assert "notify_principal.sql" in r and "established" in r
(OUT / "gabungan-run.sh").write_text(r)
print("build audit95 gabungan selesai")
