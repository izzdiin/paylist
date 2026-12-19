#!/usr/bin/env python3
# Migrasi salinan regresi a38-final -> a39-final (Audit39 P0+P1).
# Hanya: gerbang SHA wg ke SHA live a39, pemanggilan supervisor/requeue
# langsung -> job kanonis host (paylist-run-lib.sh prl_run_job, drive
# memegang flock), finance manual -> POST+CSRF. Ekspektasi ck tidak diubah.
import pathlib, re, sys
B = pathlib.Path(__file__).parent
def edit(rel, pairs):
    p = B / rel; s = p.read_text()
    for old, new in pairs:
        if old not in s:
            print(f"GAGAL {rel}: pola tidak ditemukan: {old[:120]!r}"); sys.exit(1)
        s = s.replace(old, new, 1)
    p.write_text(s); print("OK", rel)

SHA_MATCH_OLD="00bae6315b779a365121a3c01b6a25ff4f6e86bbf74fa8aad3baf9a695ebaac2"
SHA_MATCH_NEW="0f08675fb4c30e68ae88471cbc77f080f7fa9f71d8538588585bcdba59512daf"
SHA_APPLY_OLD="26a9282692a04a8b22947dc23d0eb2c026ded4c30f2605d3c80c3d0e4a8892eb"
SHA_APPLY_NEW="a77e730cafcc402b785d93280bc9afa20d151e75c88c678543ffbdb29fdb9a99"
for rel in ["regress-wg/drive-a36d20-wg.sh","regress-wg/drive-a35x-wg.sh","regress-wg/drive-a36d20-regress-x4c-wg.sh"]:
    p=B/rel; s=p.read_text()
    assert SHA_MATCH_OLD in s and SHA_APPLY_OLD in s, rel
    p.write_text(s.replace(SHA_MATCH_OLD,SHA_MATCH_NEW).replace(SHA_APPLY_OLD,SHA_APPLY_NEW))
    print("OK SHA",rel)

JOB_DEV2 = '''job_run() { # $1 label, sisa argumen supervisor; drive memegang flock
  local label=$1; shift
  . /usr/local/bin/paylist-run-lib.sh || return 125
  export PRL_CTR=deV2 PRL_DIR=/var/www/html/bayarQR PRL_HTML_SRC=/usr/local/app/deV2/html
  export PRL_EXTRA_MOUNT="/usr/local/app/deV2/.env:/var/www/.env"
  export PRL_SUPERVISOR=/var/www/html/bayarQR/run_bounded.php
  export PRL_LABEL="$label" PRL_HOST_TIMEOUT=58
  prl_run_job "$@"
}
'''
JOB_WG = '''job_run() { # $1 label, sisa argumen supervisor; drive memegang flock
  local label=$1; shift
  . /usr/local/bin/paylist-run-lib.sh || return 125
  export PRL_CTR=warganet-staging PRL_DIR=/var/www/html/paylist PRL_HTML_SRC=/usr/local/app/app-warganet-staging/html
  export PRL_EXTRA_MOUNT=""
  export PRL_SUPERVISOR=/var/www/html/paylist/worker_supervisor.php
  export PRL_LABEL="$label" PRL_HOST_TIMEOUT=58
  prl_run_job "$@"
}
'''

# D20 tick worker -> job kanonis, argumen bentuk --mt=2 (supervisor menolak angka telanjang)
edit("regress-dev2/regress-d20/drive-a36d20-dev2.sh", [
 ("dexec() { docker exec \"$CTR\" \"$@\"; }", "dexec() { docker exec \"$CTR\" \"$@\"; }\n"+JOB_DEV2),
 ('''  echo "--- satu tick worker --mt saja (tanpa WA/email) sesudah restart ---"
  dexec php /var/www/html/bayarQR/run_bounded.php --deadline=45 --grace=5 -- php /var/www/html/bayarQR/effect_worker.php --mt 2 --wa 0 --email 0 || echo "worker tick rc=$? (dicatat, bukan gagal drive)"''',
  '''  echo "--- satu tick worker job kanonis Audit39-P1 --mt=2 --wa=0 --email=0 sesudah restart ---"
  job_run effect --deadline=45 --grace=5 -- php effect_worker.php --mt=2 --wa=0 --email=0 || echo "worker tick rc=$? (dicatat, bukan gagal drive)"'''),
])
edit("regress-wg/drive-a36d20-wg.sh", [
 ("dexec() { docker exec \"$CTR\" \"$@\"; }", "dexec() { docker exec \"$CTR\" \"$@\"; }\n"+JOB_WG),
 ('''  echo "--- satu tick worker --mt saja (tanpa WA/email) sesudah restart ---"
  dexec php /var/www/html/paylist/worker_supervisor.php --timeout=50 --grace=5 --label=effect -- effect_worker.php --mt 2 --wa 0 --email 0 || echo "worker tick rc=$? (dicatat, bukan gagal drive)"''',
  '''  echo "--- satu tick worker job kanonis Audit39-P1 --mt=2 --wa=0 --email=0 sesudah restart ---"
  job_run effect --timeout=50 --grace=5 --label=effect -- effect_worker.php --mt=2 --wa=0 --email=0 || echo "worker tick rc=$? (dicatat, bukan gagal drive)"'''),
])

# ---- A34 harness split t4/t6/t7 (kedua billing, pola sama) ----
def split_a34(rel, tbl_out, tbl_prov, tbl_hb, flush_fn, prov_create, enqueue, router_fake, user_expr):
    p=B/rel; s=p.read_text()
    # t4
    s=s.replace("if ($mode === 't4') {", "if ($mode === 't4a') {",1)
    old_t4 = re.search(r"    \$out = \[\];\n    exec\('php [^']*mikrotik_requeue\.php --prov=' \. \$provId[^\n]*\n    echo \"requeue cli rc=\$rc: \"[^\n]*\n    ck\('requeue CLI sukses', \$rc === 0\);\n", s)
    assert old_t4, rel+" t4"
    s = s[:old_t4.start()] + '''    echo "A39-PROV=$provId A39-OID=$oid\\n";
    echo "HASIL T4A: $pass PASS, $fail FAIL\\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't4b') {
    $provId = (int)($argv[2] ?? 0); $oid = (int)($argv[3] ?? 0); $rc = (int)($argv[4] ?? 99);
    ck('requeue CLI sukses', $rc === 0);
''' + s[old_t4.end():]
    # t6
    s=s.replace("if ($mode === 't6') {", "if ($mode === 't6a') {",1)
    old_t6 = re.search(r"    \$out = \[\];\n    exec\('php [^']*mikrotik_requeue\.php --prov=' \. \(int\)\$g3\['id'\][^\n]*\n    echo \"requeue --force rc=\$rc: \"[^\n]*\n    ck\('requeue --force sukses', \$rc === 0\);\n", s)
    assert old_t6, rel+" t6"
    s = s[:old_t6.start()] + '''    echo "A39-PROV=" . (int)$g3['id'] . " A39-L4=$l4\\n";
    echo "HASIL T6A: $pass PASS, $fail FAIL\\n";
    exit($fail ? 1 : 0);
}
if ($mode === 't6b') {
    $g3id = (int)($argv[2] ?? 0); $l4 = (int)($argv[3] ?? 0); $rc = (int)($argv[4] ?? 99);
    ck('requeue --force sukses', $rc === 0);
''' + s[old_t6.end():]
    s=s.replace("$g3c = q1($db, \"SELECT * FROM "+tbl_prov+" WHERE id=\" . (int)$g3['id']);",
                "$g3c = q1($db, \"SELECT * FROM "+tbl_prov+" WHERE id=\" . $g3id);",1)
    s=s.replace("$g3d = provRows($db, $P0)[2];", "$g3d = provRows($db, $P0)[2];",1)
    # t7: ganti seluruh blok t7 dengan fase prep/check; ck label sama persis
    start=s.index("if ($mode === 't7') {")
    end=s.index("if ($mode === 't8') {")
    t7 = f'''// Audit39: watchdog dijalankan drive host sebagai job kanonis
// (supervisor langsung ditolak 126); harness hanya prep + check rc/kata.
if ($mode === 't7check') {{
    $sc = $argv[2] ?? ''; $rc = (int)($argv[3] ?? 99); $has = (int)($argv[4] ?? 0);
    if ($sc === 'sehat') ck('watchdog sehat exit 0', $rc === 0);
    elseif ($sc === 'basi') ck('watchdog heartbeat basi exit 2', $rc === 2 && $has === 1);
    elseif ($sc === 'macet') ck('watchdog pending macet exit 2', $rc === 2 && $has === 1);
    elseif ($sc === 'sehat2') ck('watchdog kembali sehat exit 0', $rc === 0);
    else {{ echo "skenario t7 tidak dikenal\\n"; exit(2); }}
    echo "HASIL T7-$sc: $pass PASS, $fail FAIL\\n";
    exit($fail ? 1 : 0);
}}
if ($mode === 't7basi-prep') {{
    $db->query("UPDATE {tbl_hb} SET last_flush_at=(NOW() - INTERVAL 10 MINUTE) WHERE kind='effect'");
    echo "HASIL T7BASI-PREP: $pass PASS, $fail FAIL\\n"; exit(0);
}}
if ($mode === 't7macet-prep') {{
    {flush_fn}($db, ['mikrotik' => 2, 'wa' => 2, 'email' => 1]); // pulihkan heartbeat
    $db->begin_transaction();
    $db->query("SELECT * FROM pelanggan WHERE id_pelanggan=$P0 FOR UPDATE");
    [$pid, $gen] = {prov_create};
    {enqueue};
    $db->commit();
    $db->query("UPDATE {tbl_out} SET created_at=(NOW() - INTERVAL 20 MINUTE) WHERE log_id=9000001 AND kind='mikrotik'");
    echo "A39-PID=$pid\\n";
    echo "HASIL T7MACET-PREP: $pass PASS, $fail FAIL\\n"; exit(0);
}}
if ($mode === 't7sehat-prep') {{
    $pid = (int)($argv[2] ?? 0);
    $db->query("DELETE FROM {tbl_out} WHERE log_id=9000001");
    $db->query("DELETE FROM {tbl_prov} WHERE id=$pid");
    {flush_fn}($db, ['mikrotik' => 2, 'wa' => 2, 'email' => 1]);
    echo "HASIL T7SEHAT-PREP: $pass PASS, $fail FAIL\\n"; exit(0);
}}
'''
    s=s[:start]+t7+s[end:]
    p.write_text(s); print("OK split",rel)

split_a34("regress-dev2/regress-a34/a34-harness-dev2.php",
  "qris_effect_outbox","qris_mikrotik_provisioning","qris_effect_worker_heartbeat",
  "qris_effect_flush",
  "qris_mikrotik_prov_create($db, 9000001, $P0, 'a34-test', 'A34-Profile', 'A34-FAKE', 'qris')",
  "qris_effect_enqueue($db, 9000001, 'mikrotik', ['username' => 'a34-test', 'id_pelanggan' => $P0, 'nama_pelanggan' => 'A34MT Test', 'layanan' => 'A34-Profile', 'router' => 'A34-FAKE', 'status_lama' => 'PAID', 'provisioning_id' => $pid, 'generation' => $gen])",
  "A34-FAKE","a34-test")
split_a34("regress-wg/a34-harness-wg.php",
  "paylist_effect_outbox","paylist_mikrotik_provisioning","paylist_effect_worker_heartbeat",
  "paylist_effect_flush",
  "paylist_mikrotik_prov_create($db, 9000001, $P0, (string)$P0, 'A34-Profile', 'A34FAKE')",
  "paylist_effect_enqueue($db, 9000001, 'mikrotik', ['username' => (string)$P0, 'id_pelanggan' => $P0, 'nama_pelanggan' => 'A34MT Test', 'layanan' => 'A34-Profile', 'router' => 'A34FAKE', 'status_lama' => 'PAID', 'provisioning_id' => $pid, 'generation' => $gen])",
  "A34FAKE","wg")

# A34 drive: orkestrasi t4/t6/t7 lewat job
def drive_a34(rel, job, sup_requeue, sup_watchdog, requeue_t4_args, requeue_t6_args):
    p=B/rel; s=p.read_text()
    s=s.replace('dexec() { docker exec "$CTR" "$@" ; }','dexec() { docker exec "$CTR" "$@" ; }')
    anchor='run_h() { echo "=== $1 ==="; dexec php "$H" "$1"; local rc=$?; [ $rc -ne 0 ] && FAILED=1; return $rc; }'
    assert anchor in s, rel
    helper = anchor + "\n" + job + f'''run_h_args() {{ echo "=== $* ==="; dexec php "$H" "$@"; local rc=$?; [ $rc -ne 0 ] && FAILED=1; return $rc; }}
watchdog_job() {{ # $1 skenario
  echo "=== t7 watchdog job kanonis ($1) ==="
  WD_OUT=$(job_run watchdog {sup_watchdog} 2>&1); WD_RC=$?
  echo "$WD_OUT"; echo "watchdog job rc=$WD_RC"
}}
'''
    s=s.replace(anchor, helper, 1)
    old_seq = """  run_h t4
  run_h t4clean"""
    assert old_seq in s, rel+" t4seq"
    new_seq = f"""  echo "=== t4a ==="; T4_OUT=$(dexec php "$H" t4a); echo "$T4_OUT"
  echo "$T4_OUT" | grep -q "^FAIL" && FAILED=1
  T4_PROV=$(echo "$T4_OUT" | sed -n 's/.*A39-PROV=\\([0-9]*\\).*/\\1/p')
  T4_OID=$(echo "$T4_OUT" | sed -n 's/.*A39-OID=\\([0-9]*\\).*/\\1/p')
  echo "=== t4 requeue job kanonis prov=$T4_PROV ==="
  job_run requeue {sup_requeue} {requeue_t4_args}; T4_RC=$?; echo "requeue job rc=$T4_RC"
  run_h_args t4b "$T4_PROV" "$T4_OID" "$T4_RC"
  run_h t4clean"""
    s=s.replace(old_seq,new_seq,1)
    old_seq2 = """  run_h t6
  run_h t7"""
    assert old_seq2 in s, rel+" t6seq"
    new_seq2 = f"""  echo "=== t6a ==="; T6_OUT=$(dexec php "$H" t6a); echo "$T6_OUT"
  echo "$T6_OUT" | grep -q "^FAIL" && FAILED=1
  T6_PROV=$(echo "$T6_OUT" | sed -n 's/.*A39-PROV=\\([0-9]*\\).*/\\1/p')
  T6_L4=$(echo "$T6_OUT" | sed -n 's/.*A39-L4=\\([0-9]*\\).*/\\1/p')
  echo "=== t6 requeue --force job kanonis prov=$T6_PROV ==="
  job_run requeue {sup_requeue} {requeue_t6_args}; T6_RC=$?; echo "requeue job rc=$T6_RC"
  run_h_args t6b "$T6_PROV" "$T6_L4" "$T6_RC"
  watchdog_job sehat; run_h_args t7check sehat "$WD_RC" 0
  run_h t7basi-prep
  watchdog_job basi; echo "$WD_OUT" | grep -qi worker && WD_HAS=1 || WD_HAS=0; run_h_args t7check basi "$WD_RC" "$WD_HAS"
  echo "=== t7macet-prep ==="; T7_OUT=$(dexec php "$H" t7macet-prep); echo "$T7_OUT"
  T7_PID=$(echo "$T7_OUT" | sed -n 's/.*A39-PID=\\([0-9]*\\).*/\\1/p')
  watchdog_job macet; echo "$WD_OUT" | grep -qi macet && WD_HAS=1 || WD_HAS=0; run_h_args t7check macet "$WD_RC" "$WD_HAS"
  run_h_args t7sehat-prep "$T7_PID"
  watchdog_job sehat2; run_h_args t7check sehat2 "$WD_RC" 0"""
    s=s.replace(old_seq2,new_seq2,1)
    p.write_text(s); print("OK drive",rel)

drive_a34("regress-dev2/regress-a34/drive-dev2.sh", JOB_DEV2,
  "--deadline=45 --grace=5 -- php mikrotik_requeue.php",
  "--deadline=25 --grace=5 -- php mikrotik_watchdog.php",
  '--prov="$T4_PROV"',
  '--prov="$T6_PROV" --force --actor=a34-t6 --reason="A34 t6 override diakui operator uji regresi"')
drive_a34("regress-wg/drive-a34-wg.sh", JOB_WG,
  "--timeout=50 --grace=5 --label=requeue -- mikrotik_requeue.php",
  "--timeout=25 --grace=5 --label=watchdog -- mikrotik_watchdog.php",
  '--prov="$T4_PROV" --actor=a34-harness --reason=t4-requeue',
  '--prov="$T6_PROV" --force --actor=a34-harness --reason=t6-force-override')

# A34 manual dev2: POST + CSRF (Audit39 P0)
edit("regress-dev2/regress-a34/a34-manual-dev2.php", [
 ("session_start();\n$_SESSION['username'] = 'system';",
  "session_start();\n$_SERVER['REQUEST_METHOD'] = 'POST';\n$_SESSION['csrf_token'] = 'a39-regress-token';\n$_SESSION['username'] = 'system';"),
 ("$_POST = ['id' => (string)$P0, 'nama' => 'A34MT Test', 'layanan' => 'A34-Profile', 'tagihan' => '310000', 'tanggal_pembayaran' => date('Y-m-d')];",
  "$_POST = ['id' => (string)$P0, 'csrf_token' => 'a39-regress-token']; // Audit39: klien hanya id+CSRF, sisanya server-derived"),
])
# a38 runner dev2: POST + CSRF
edit("a38drive-dev2/runner-dev2.php", [
 ("  session_start();\n  $_SESSION['username']='system';",
  "  $_SERVER['REQUEST_METHOD']='POST';\n  session_start();\n  $_SESSION['csrf_token']='a39-regress-token';\n  $_SESSION['username']='system';"),
 ("  $_POST=['id'=>(string)$argv[3],'nama'=>'A38 Test','layanan'=>'A38-Profile','tagihan'=>(string)$argv[4]];",
  "  $_POST=['id'=>(string)$argv[3],'csrf_token'=>'a39-regress-token']; // Audit39 POST+CSRF, nominal server-derived"),
])
# drive a38: cd lokal salinan (bukan /tmp deploy lama) agar harness migrasi yang jalan
edit("a38drive-dev2/drive-dev2.sh", [("cd /tmp/a38-deploy", 'cd "$(dirname "$0")"')])
edit("a38drive-wg/drive-wg.sh", [("cd /root/a38-deploy", 'cd "$(dirname "$0")"')])
print("SELESAI")
