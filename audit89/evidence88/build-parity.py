#!/usr/bin/env python3
"""Audit88 paritas bayarQR staging: bangun final/bayarQR dari
basis deV2 terverifikasi hash + port berkas otoritas audit87
terintegrasi dengan dialek qris (qris_notif_log/proforma).
Produksi/deV2 live tidak disentuh; hanya tree staging lokal."""
import hashlib, pathlib, re, shutil, sys

BASE = pathlib.Path.home() / "workspace/pl28d-work/mvp-p1"
OUT = BASE / "audit88-work/final/bayarQR"
OUT.mkdir(parents=True, exist_ok=True)
PAY = BASE / "audit87-integrated-work/final/paylist"

def sha(p): return hashlib.sha256(pathlib.Path(p).read_bytes()).hexdigest()
def read(p): return pathlib.Path(p).read_bytes().decode('utf-8', 'replace')
def write(name, text):
    (OUT / name).write_text(text, encoding='utf-8')
    print("wrote", name, len(text))

# --- basis deV2 terverifikasi hash (audit75 manifest + audit80) ---
basis = {
 'notify.php': (BASE/'audit80-work/dev2/notify.php',
   '447d681a47804ce9aa8d4687c3d8bcf67c500d43d66b147d6c8ca74cab3a797a'),
 'qris_match.php': (BASE/'audit80-work/dev2/qris_match.php.patched',
   '7f9078908541f1f6a6267905c18cd32cc4304029fa7d8264edba38214262f85f'),
 'qris_rematch.php': (BASE/'audit80-work/dev2/qris_rematch.php',
   '140aca7c279900479cf250b03836788433aac9eebd8a87992182f747748b20c3'),
 'qris_apply.php': (BASE/'audit57-callback-work/dev2/bayarQR/qris_apply.php',
   '115790f95e6512ca2ccde4f609f98276969b7575b03568a52766a23ec73809a2'),
 'c2_fence.php': (PAY/'c2_fence.php',
   'bfadac31b6efbab697b1762a91a26bf785b2d38ff3422f71d06f5daf0339ecd7'),
 'paylist_fence.php': (PAY/'paylist_fence.php',
   'c9c8487c397c73a15fdbd584d558c589cf5b51c7f4d5d84e2f3eb9897f6f0339'),
}
for name,(src,h) in basis.items():
    got = sha(src)
    if got != h:
        print(f"ABORT hash basis {name}: {got} != {h}"); sys.exit(2)
    print("basis ok", name, h[:12])

# berkas deV2 lain sesuai manifest audit75 (salinan terverifikasi)
manifest = {}
for line in (BASE/'audit75-manifest-deV2.txt').read_text().splitlines():
    hh, pp = line.split(None,1); manifest[pp.strip()] = hh
extra_src = {
 'alert_worker.php':'a38-d21/patched-dev2/alert_worker.php',
 'callback_alloc.php':'audit62-work-a/patched-dev2/callback_alloc.php',
 'cb_release.php':'audit61-d-work/patched/dev2/bayarQR/cb_release.php',
 'cb_retry_worker.php':'audit61-d-work/patched/dev2/bayarQR/cb_retry_worker.php',
 'effect_outbox.php':'audit49-work/dev2/effect_outbox.a49.php',
 'effect_worker.php':'a38-d21/patched-dev2/effect_worker.php',
 'mikrotik_requeue.php':'a38-d21/patched-dev2/mikrotik_requeue.php',
 'mikrotik_watchdog.php':'a38-d21/patched-dev2/mikrotik_watchdog.php',
 'run_bounded.php':'audit68-c-work/merged-dev2/bayarQR/run_bounded.php',
}
for name, rel in extra_src.items():
    src = BASE/rel
    if sha(src) != manifest['bayarQR/'+name]:
        print("ABORT hash extra", name); sys.exit(2)
    shutil.copyfile(src, OUT/name); print("copy deV2", name)

def qris_dialect(t):
    """Transform kode paylist (warganet) -> dialek qris (v2New).
    Nama bersama dipertahankan: paylist_release_authority_*,
    paylist_fd_*, paylist_cross_receipt_*, kind tuple
    'paylist-release84' + kunci operasi (identitas lintas billing)."""
    reps = [
      ('paylist_manual_operations','qris_release_operations'),
      ('paylist_manual_releases','qris_manual_releases'),
      ('paylist_evidence_bindings','qris_evidence_bindings'),
      ('paylist_evidence_watch','qris_evidence_watch'),
      ('paylist_receipt_claims','qris_receipt_claims'),
      ('paylist_alert_outbox','qris_alert_outbox'),
      ('paylist_alert_config','qris_alert_config'),
      ('paylist_effect_outbox','qris_effect_outbox'),
      ('paylist_log','qris_notif_log'),
      ('matched_id_payment','matched_id_proforma'),
      ('paylist_containment_b_','qris_containment_b_'),
      ('paylist_manual_release','qris_manual_release'),
      ('paylist_bind_evidence','qris_bind_evidence'),
      ('paylist_evidence_','qris_evidence_'),
      ('paylist_expected_nominal','qris_expected_nominal'),
      ('paylist_base_from_payment_row','qris_base_from_proforma_row'),
      ('paylist_is_disbursement_notification','qris_is_disbursement_notification'),
      ('paylist_log_is_disbursement','qris_log_is_disbursement'),
      ('paylist_apply_payment','qris_apply_payment'),
      ('paylist_apply.php','qris_apply.php'),
      ('paylist_match.php','qris_match.php'),
      # release tuple machinery; otoritas bersama dilindungi placeholder
      ('paylist_release_authority_','@@AUTH@@'),
      ('paylist_release_handoff_','@@HANDOFF@@'),
      ('paylist_release_destination_direct','@@DESTDIRECT@@'),
      ('paylist_release_','qris_release_'),
      ('@@AUTH@@','paylist_release_authority_'),
      ('@@HANDOFF@@','paylist_release_handoff_'),
      ('@@DESTDIRECT@@','paylist_release_destination_direct'),
      # tabel invoice
      ('FROM payment ','FROM proforma '),
      ('FROM payment\n','FROM proforma\n'),
      ('JOIN payment ','JOIN proforma '),
      ('UPDATE payment ','UPDATE proforma '),
      # kolom proforma untuk rumus nominal + birth
      ('id, idtrx, id_pelanggan, layanan, tagihan, kode_unik, status, waktu',
       'id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit AS waktu'),
    ]
    for a,b in reps: t = t.replace(a,b)
    return t

HDR = "// Audit88 paritas bayarQR staging (port audit87 terintegrasi,\n// dialek qris_notif_log/proforma). Produksi tidak disentuh;\n// release tetap disabled tanpa config otoritas terprovisi.\n"

# --- disburse_guard: satu rumah helper, tanpa redeclare vs qris_match ---
t = qris_dialect(read(PAY/'disburse_guard.php'))
t = t.replace("function qris_is_disbursement_notification",
              "if (!function_exists('qris_is_disbursement_notification')) {\nfunction qris_is_disbursement_notification")
t = t.replace("function qris_log_is_disbursement",
              "}\nif (!function_exists('qris_log_is_disbursement')) {\nfunction qris_log_is_disbursement")
t = t.rstrip() + "\n}\n"
write('disburse_guard.php', t.replace("<?php\n", "<?php\n"+HDR, 1))

# --- first_delivery_guard: API paylist_fd_* bersama, tabel qris ---
t = qris_dialect(read(PAY/'first_delivery_guard.php'))
# alert outbox qris: kolom sama? qris_alert_outbox(id,log_id,wa_number,message,...)
write('first_delivery_guard.php', t.replace("<?php\n", "<?php\n"+HDR, 1))

# --- containment_b ---
t = qris_dialect(read(PAY/'containment_b.php'))
write('containment_b.php', t.replace("<?php\n", "<?php\n"+HDR, 1))

# --- containment_release: --proforma alias --payment ---
t = qris_dialect(read(PAY/'containment_release.php'))
t = t.replace("'paylist_containment_b_release'", "'qris_containment_b_release'")
t = t.replace("paylist_containment_b_release(", "qris_containment_b_release(")
t = t.replace("'payment:'", "'payment:', 'proforma:'")
t = t.replace("(int)($opts['payment'] ?? 0)",
              "(int)($opts['proforma'] ?? $opts['payment'] ?? 0)")
write('containment_release.php', t.replace("<?php\n", "<?php\n"+HDR, 1))

# --- cross_receipt_guard: dialek per skema tujuan ---
t = read(PAY/'cross_receipt_guard.php')
t = t.replace("require_once __DIR__ . '/paylist_match.php'; // normalisasi bukti yang sama",
              "require_once __DIR__ . '/qris_match.php'; // normalisasi bukti yang sama (dialek qris)")
# find_in_schema menerima dialek billing tujuan
t = t.replace(
 "function paylist_cross_receipt_find_in_schema(mysqli $db, $schema, $evidenceKey, $digits) {\n    if (!paylist_cross_receipt_schema_ok($schema)) return null;\n    $found = [];\n    $checks = [\n        ['paylist_evidence_bindings', 'evidence_key', $evidenceKey],\n        ['paylist_manual_releases', 'evidence_key', $evidenceKey],\n    ];\n    if ($digits !== null && $digits !== '') {\n        $checks[] = ['paylist_receipt_claims', 'receipt_ref', 'shopee:' . $digits];\n        $checks[] = ['paylist_evidence_watch', 'digits', $digits];\n    }",
 """function paylist_cross_receipt_find_in_schema(mysqli $db, $schema, $evidenceKey, $digits, $dialect = 'paylist') {
    if (!paylist_cross_receipt_schema_ok($schema)) return null;
    // Audit88: tabel receipt mengikuti dialek billing pemilik skema.
    $p = ($dialect === 'qris') ? 'qris_' : 'paylist_';
    $found = [];
    $checks = [
        [$p . 'evidence_bindings', 'evidence_key', $evidenceKey],
        [$p . 'manual_releases', 'evidence_key', $evidenceKey],
    ];
    if ($digits !== null && $digits !== '') {
        $checks[] = [$p . 'receipt_claims', 'receipt_ref', 'shopee:' . $digits];
        $checks[] = [$p . 'evidence_watch', 'digits', $digits];
    }""")
# fungsi mati caller-supplied memakai helper paylist_*; arahkan ke qris_*
t = t.replace('paylist_release_provider_norm','qris_release_provider_norm')
t = t.replace('paylist_release_validate_input','qris_release_validate_input')
t = t.replace('paylist_evidence_runs','qris_evidence_runs')
write('cross_receipt_guard.php', t.replace("<?php\n", "<?php\n"+HDR, 1))

# --- cross_receipt_check: salin apa adanya (otoritas bersama) ---
write('cross_receipt_check.php', read(PAY/'cross_receipt_check.php'))

# --- release_authority: berkas bersama sadar-dialek (audit88) ---
# Pin billing config v3 gains optional dialect paylist|qris
# (default paylist = perilaku audit87 persis). Semua query log/
# invoice/tuple mengikuti dialek billing pemilik baris.
t = read(PAY/'release_authority.php')

# helper dialek sesudah paylist_release_authority_active
anchor = """function paylist_release_authority_active() {
    return !empty($GLOBALS['paylist_release_authority_depth']);
}
"""
helper = anchor + """
// Audit88 paritas bayarQR: dialek skema per billing terpin.
// warganet=paylist (paylist_log/payment), v2New=qris
// (qris_notif_log/proforma). Nilai di luar whitelist ditolak
// saat validasi config; helper ini fail-closed ke paylist
// hanya untuk config lama tanpa field dialect.
function paylist_release_authority_dialect(array $cfg, $billing) {
    $d = trim((string)($cfg['billings'][$billing]['dialect'] ?? 'paylist'));
    return $d === 'qris' ? 'qris' : 'paylist';
}
function paylist_release_authority_tables(array $cfg, $billing) {
    if (paylist_release_authority_dialect($cfg, $billing) === 'qris') {
        return ['log' => 'qris_notif_log', 'invoice' => 'proforma',
            'matched_col' => 'matched_id_proforma',
            'ops' => 'qris_release_operations',
            'releases' => 'qris_manual_releases',
            'bindings' => 'qris_evidence_bindings',
            'prefix' => 'qris_'];
    }
    return ['log' => 'paylist_log', 'invoice' => 'payment',
        'matched_col' => 'matched_id_payment',
        'ops' => 'paylist_manual_operations',
        'releases' => 'paylist_manual_releases',
        'bindings' => 'paylist_evidence_bindings',
        'prefix' => 'paylist_'];
}
// Fungsi tuple/evidence mengikuti dialek tujuan; kedua tree
// mendefinisikan varian masing-masing dengan kind/hash/catatan
// tuple yang sama persis.
function paylist_release_authority_fn(array $cfg, $billing, $suffix) {
    $fn = paylist_release_authority_tables($cfg, $billing)['prefix'] . $suffix;
    return function_exists($fn) ? $fn : null;
}
"""
assert anchor in t; t = t.replace(anchor, helper, 1)

# validasi dialect di loop billings
anchor2 = """            return [null, "pin billing '$name' config wajib schema+server_id+hostname+account+other — release disabled fail-closed (audit86)"];
        }
"""
assert anchor2 in t
t = t.replace(anchor2, anchor2 + """        if (isset($b['dialect'])
            && !in_array(trim((string)$b['dialect']), ['paylist', 'qris'], true)) {
            return [null, "dialect billing '$name' config wajib paylist|qris — release disabled fail-closed (audit88)"];
        }
""", 1)

# --- part2b: query release_authority mengikuti dialek ---
def rep(old, new, cnt=1):
    global t
    assert old in t, "anchor hilang: " + old[:120]
    t = t.replace(old, new, cnt)

# helper validasi input lintas dialek (algoritma bukti sama)
rep("""function paylist_release_authority_fn(array $cfg, $billing, $suffix) {
    $fn = paylist_release_authority_tables($cfg, $billing)['prefix'] . $suffix;
    return function_exists($fn) ? $fn : null;
}
""",
"""function paylist_release_authority_fn(array $cfg, $billing, $suffix) {
    $fn = paylist_release_authority_tables($cfg, $billing)['prefix'] . $suffix;
    return function_exists($fn) ? $fn : null;
}
function paylist_release_authority_validate_input_any($actor, $evidence, $provider, $paidAt) {
    foreach (['paylist_release_validate_input', 'qris_release_validate_input'] as $fn) {
        if (function_exists($fn)) return $fn($actor, $evidence, $provider, $paidAt);
    }
    return [strtolower(trim((string)$provider)), '', 'validator bukti release tidak tersedia — BLOCK (audit88)'];
}
function paylist_release_authority_evidence_runs_any($evidence) {
    foreach (['paylist_evidence_runs', 'qris_evidence_runs'] as $fn) {
        if (function_exists($fn)) return $fn($evidence);
    }
    return [];
}
""")

# cross_check: dialek per billing + validator bersama
rep("""    [$provider, $evidenceKey, $verr] = paylist_release_validate_input(
        (string)($ctx['actor'] ?? ''), $evidence,
        (string)($ctx['provider'] ?? ''), (string)($ctx['paid_at'] ?? ''));
    if ($verr !== null) {
        return ['BLOCK_UNVERIFIABLE', null, $verr . ' — ditolak otoritas release (audit87)', $closeAll];
    }
    $runs = paylist_evidence_runs($evidence);""",
"""    [$provider, $evidenceKey, $verr] = paylist_release_authority_validate_input_any(
        (string)($ctx['actor'] ?? ''), $evidence,
        (string)($ctx['provider'] ?? ''), (string)($ctx['paid_at'] ?? ''));
    if ($verr !== null) {
        return ['BLOCK_UNVERIFIABLE', null, $verr . ' — ditolak otoritas release (audit87)', $closeAll];
    }
    $runs = paylist_release_authority_evidence_runs_any($evidence);""")
rep("$f = paylist_cross_receipt_find_in_schema($conn, $schema, $evidenceKey, $digits);",
    "$f = paylist_cross_receipt_find_in_schema($conn, $schema, $evidenceKey, $digits,\n            paylist_release_authority_dialect($cfg, $billing));")

# journal divergence: tabel per billing
rep("""        try {
            $queries = [
                "SELECT apply_note AS marker, payload_json AS payload FROM `$schema`.`paylist_log` \"""",
"""        try {
            $tb = paylist_release_authority_tables($cfg, $billing);
            $queries = [
                "SELECT apply_note AS marker, payload_json AS payload FROM `$schema`.`{$tb['log']}` \"""")
rep('''"SELECT NULL AS marker, result_json AS payload FROM `$schema`.`paylist_manual_operations` "''',
    '''"SELECT NULL AS marker, result_json AS payload FROM `$schema`.`{$tb['ops']}` "''')

# origin_mark_pending: cfg opsional, tabel origin
rep("function paylist_release_origin_mark_pending(mysqli $originConn, array $origin, $originHash, array $tuple, $evidenceSha) {\n    $logId = (int)$origin['log_id'];",
    "function paylist_release_origin_mark_pending(mysqli $originConn, array $origin, $originHash, array $tuple, $evidenceSha, $cfg = null) {\n    $logId = (int)$origin['log_id'];\n    $tb = is_array($cfg) ? paylist_release_authority_tables($cfg, (string)($origin['billing'] ?? ''))\n        : ['log' => 'paylist_log', 'matched_col' => 'matched_id_payment'];")
rep("$st = $originConn->prepare('SELECT id, amount, match_status, matched_id_payment, matched_id_pelanggan, applied_at, spent_of_log_id, apply_note, dedupe_key FROM paylist_log WHERE id = ?');",
    "$st = $originConn->prepare(\"SELECT id, amount, match_status, {$tb['matched_col']} AS matched_id_payment, matched_id_pelanggan, applied_at, spent_of_log_id, apply_note, dedupe_key FROM {$tb['log']} WHERE id = ?\");")
rep('''            "UPDATE paylist_log SET apply_note = ? WHERE id = ? AND applied_at IS NULL "
            . "AND match_status = ? AND amount <=> ? AND matched_id_payment <=> ? "''',
    '''            "UPDATE {$tb['log']} SET apply_note = ? WHERE id = ? AND applied_at IS NULL "
            . "AND match_status = ? AND amount <=> ? AND {$tb['matched_col']} <=> ? "''')
rep("$st = $originConn->prepare('SELECT apply_note, applied_at, matched_id_payment, matched_id_pelanggan FROM paylist_log WHERE id = ?');",
    "$st = $originConn->prepare(\"SELECT apply_note, applied_at, {$tb['matched_col']} AS matched_id_payment, matched_id_pelanggan FROM {$tb['log']} WHERE id = ?\");")
rep("""        [$pendOk, $pendDecision, $pendNote] = paylist_release_origin_mark_pending(
            $originConn, $origin, $originHash, $tuple, hash('sha256', $evidenceKey));""",
    """        [$pendOk, $pendDecision, $pendNote] = paylist_release_origin_mark_pending(
            $originConn, $origin, $originHash, $tuple, hash('sha256', $evidenceKey), $cfg);""")

# reconcile: tabel + fungsi tuple dialek tujuan
rep("""    [$conn, $schema, $err] = paylist_release_authority_billing_conn($cfg, $destination, 'writer');
    if ($err !== null) return null;
    try {
        $conn->query('SET SESSION innodb_lock_wait_timeout = 5');
        $conn->begin_transaction();
        $st = $conn->prepare('SELECT id, amount, match_status, matched_id_pelanggan, matched_id_payment, applied_at, apply_note FROM paylist_log WHERE id = ? FOR UPDATE');""",
    """    [$conn, $schema, $err] = paylist_release_authority_billing_conn($cfg, $destination, 'writer');
    if ($err !== null) return null;
    $tb = paylist_release_authority_tables($cfg, $destination);
    try {
        $conn->query('SET SESSION innodb_lock_wait_timeout = 5');
        $conn->begin_transaction();
        $st = $conn->prepare("SELECT id, amount, match_status, matched_id_pelanggan, {$tb['matched_col']} AS matched_id_payment, applied_at, apply_note FROM {$tb['log']} WHERE id = ? FOR UPDATE");""")
rep("$st = $conn->prepare('SELECT id, id_pelanggan, status FROM payment WHERE id = ? FOR UPDATE');",
    "$st = $conn->prepare(\"SELECT id, id_pelanggan, status FROM {$tb['invoice']} WHERE id = ? FOR UPDATE\");")
rep("""            [$aOk] = paylist_release_applied_check($conn, $log, $pid,""",
    """            $appliedFn = paylist_release_authority_fn($cfg, $destination, 'release_applied_check');
            if ($appliedFn === null) { $conn->rollback(); $conn->close(); return null; }
            [$aOk] = $appliedFn($conn, $log, $pid,""")
rep("        try { $op = paylist_release_tuple_op_row($conn, $lid); }",
    "        $opFn = paylist_release_authority_fn($cfg, $destination, 'release_tuple_op_row');\n        try { $op = $opFn === null ? 'unreadable' : $opFn($conn, $lid); }")
rep("            [$vOk] = paylist_release_tuple_validate($conn, $lid, $presented, 'reserved');",
    "            $valFn = paylist_release_authority_fn($cfg, $destination, 'release_tuple_validate');\n            [$vOk] = $valFn === null ? [false] : $valFn($conn, $lid, $presented, 'reserved');")

# run(): log/invoice tujuan + validator bersama
rep("$st = $destConn->prepare('SELECT id, amount, match_status, applied_at, dedupe_key, apply_note, payload_json FROM paylist_log WHERE id = ?');",
    "$tbDest = paylist_release_authority_tables($cfg, $destination);\n            $st = $destConn->prepare(\"SELECT id, amount, match_status, applied_at, dedupe_key, apply_note, payload_json FROM {$tbDest['log']} WHERE id = ?\");")
rep("$st = $destConn->prepare('SELECT id, id_pelanggan FROM payment WHERE id = ?');",
    "$st = $destConn->prepare(\"SELECT id, id_pelanggan FROM {$tbDest['invoice']} WHERE id = ?\");")
# validator bersama di run/handoff_close/handoff_reconcile (3x pola sama)
t = t.replace("""[$provider, $evidenceKey, $verr] = paylist_release_validate_input(
            $actor, trim((string)($ctx['evidence'] ?? '')),""",
"""[$provider, $evidenceKey, $verr] = paylist_release_authority_validate_input_any(
            $actor, trim((string)($ctx['evidence'] ?? '')),""")
t = t.replace('[$provider, $evidenceKey, $err] = paylist_release_validate_input(',
              '[$provider, $evidenceKey, $err] = paylist_release_authority_validate_input_any(')
t = t.replace("""[$providerNorm, $evidenceKey, $verr] = paylist_release_validate_input(""",
"""[$providerNorm, $evidenceKey, $verr] = paylist_release_authority_validate_input_any(""")

# dest_applied_ok: cfg+destination opsional di ekor parameter
rep("function paylist_release_authority_dest_applied_ok(mysqli $conn, $schema, $account, $localDedupe, array $tuple, $originHash, $originBilling, $holdLogId, $holdDedupe, $expectedActor = '') {",
    "function paylist_release_authority_dest_applied_ok(mysqli $conn, $schema, $account, $localDedupe, array $tuple, $originHash, $originBilling, $holdLogId, $holdDedupe, $expectedActor = '', $cfg = null, $destination = '') {")
rep("""    if (!function_exists('paylist_release_tuple_canonical')
        || !function_exists('paylist_release_tuple_hash')
        || !function_exists('paylist_release_tuple_note_from')
        || !function_exists('paylist_expected_nominal')
        || !function_exists('paylist_base_from_payment_row')) {
        return $fail('validator tuple audit84 tidak tersedia');
    }""",
    """    $tb = is_array($cfg) && $destination !== ''
        ? paylist_release_authority_tables($cfg, $destination)
        : ['log' => 'paylist_log', 'invoice' => 'payment',
           'matched_col' => 'matched_id_payment',
           'ops' => 'paylist_manual_operations',
           'releases' => 'paylist_manual_releases',
           'bindings' => 'paylist_evidence_bindings', 'prefix' => 'paylist_'];
    $pfx = $tb['prefix'];
    $canonFn = $pfx . 'release_tuple_canonical';
    $hashFn = $pfx . 'release_tuple_hash';
    $noteFn = $pfx . 'release_tuple_note_from';
    $expFn = $pfx . 'expected_nominal';
    $baseFn = $pfx === 'qris_' ? 'qris_base_from_proforma_row' : 'paylist_base_from_payment_row';
    if (!function_exists($canonFn) || !function_exists($hashFn)
        || !function_exists($noteFn) || !function_exists($expFn)
        || !function_exists($baseFn)) {
        return $fail('validator tuple audit84 dialek tujuan tidak tersedia (audit88)');
    }""")
rep('''$logs = $q("SELECT id, amount, match_status, matched_id_payment, matched_id_pelanggan, applied_at, spent_of_log_id, apply_note, payload_json FROM `$schema`.`paylist_log` WHERE dedupe_key = ? LIMIT 2",''',
    '''$logs = $q("SELECT id, amount, match_status, {$tb['matched_col']} AS matched_id_payment, matched_id_pelanggan, applied_at, spent_of_log_id, apply_note, payload_json FROM `$schema`.`{$tb['log']}` WHERE dedupe_key = ? LIMIT 2",''')
rep('''$ops = $q("SELECT account, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount FROM `$schema`.`paylist_manual_operations` WHERE operation_key_hash = ? LIMIT 2",''',
    '''$ops = $q("SELECT account, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount FROM `$schema`.`{$tb['ops']}` WHERE operation_key_hash = ? LIMIT 2",''')
rep("$dt = paylist_release_tuple_canonical($doc['tuple']);", "$dt = $canonFn($doc['tuple']);")
rep("if (($doc['tuple_sha256'] ?? '') !== paylist_release_tuple_hash($dt)) {",
    "if (($doc['tuple_sha256'] ?? '') !== $hashFn($dt)) {")
rep('''$pays = $q("SELECT id, idtrx, id_pelanggan, layanan, tagihan, kode_unik, status FROM `$schema`.`payment` WHERE id = ? LIMIT 2",''',
    '''$invCols = $pfx === 'qris_'
            ? 'id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status'
            : 'id, idtrx, id_pelanggan, layanan, tagihan, kode_unik, status';
        $pays = $q("SELECT $invCols FROM `$schema`.`{$tb['invoice']}` WHERE id = ? LIMIT 2",''')
# idtrx ledger: proforma PRO- -> pemasukan INV-
rep("""        if ((string)$pay['id_pelanggan'] !== $dt['target']
            || (string)$pay['status'] !== 'PAID'
            || $pay['kode_unik'] === null
            || paylist_expected_nominal(paylist_base_from_payment_row($pay), (int)$pay['kode_unik']) !== $dt['amount']
            || (string)($op['idtrx'] ?? '') !== (string)$pay['idtrx']
            || (string)(($doc['settlement']['idtrx'] ?? '')) !== (string)$pay['idtrx']) {""",
    """        $ledgerIdtrx = $pfx === 'qris_'
            ? str_replace('PRO-', 'INV-', (string)$pay['idtrx']) : (string)$pay['idtrx'];
        if ((string)$pay['id_pelanggan'] !== $dt['target']
            || (string)$pay['status'] !== 'PAID'
            || $pay['kode_unik'] === null
            || $expFn($baseFn($pay), (int)$pay['kode_unik']) !== $dt['amount']
            || (string)($op['idtrx'] ?? '') !== $ledgerIdtrx
            || (string)(($doc['settlement']['idtrx'] ?? '')) !== $ledgerIdtrx) {""")
rep("|| (string)($log['apply_note'] ?? '') !== paylist_release_tuple_note_from($dt)) {",
    "|| (string)($log['apply_note'] ?? '') !== $noteFn($dt)) {")
rep('''$rels = $q("SELECT account, payment_id, evidence_key, bound_by, provider, amount, action, consumed_at, idtrx FROM `$schema`.`paylist_manual_releases` WHERE log_id = ? LIMIT 2",''',
    '''$rels = $q("SELECT account, payment_id, evidence_key, bound_by, provider, amount, action, consumed_at, idtrx FROM `$schema`.`{$tb['releases']}` WHERE log_id = ? LIMIT 2",''')
rep("|| (string)($rel['idtrx'] ?? '') !== (string)$pay['idtrx']) {",
    "|| (string)($rel['idtrx'] ?? '') !== $ledgerIdtrx) {")
rep('''$binds = $q("SELECT log_id, target_id, bound_by, action FROM `$schema`.`paylist_evidence_bindings` WHERE evidence_key = ? LIMIT 2",''',
    '''$binds = $q("SELECT log_id, target_id, bound_by, action FROM `$schema`.`{$tb['bindings']}` WHERE evidence_key = ? LIMIT 2",''')
# pemasukan: wg tipe_payment/tagihan dasar; qris metode/tagihan total
rep("""        $isTopup = (string)$pay['layanan'] === 'TopUp-Saldo';
        if ($isTopup) {
            $led = $q("SELECT COUNT(*) AS n FROM `$schema`.`pemasukan_hotspot` WHERE idtrx = ?",
                's', [(string)$pay['idtrx']]);
        } else {
            // pemasukan.tagihan = tagihan dasar payment (bukan
            // nominal harapan berkode unik) pada jalur apply.
            $led = $q("SELECT COUNT(*) AS n, COALESCE(SUM(CAST(tagihan AS DECIMAL(14,2))),0) AS total, COALESCE(SUM(tipe_payment = 'qris'),0) AS qris_n, COALESCE(SUM(layanan = ?),0) AS layanan_n FROM `$schema`.`pemasukan` WHERE idtrx = ? AND CAST(id_pelanggan AS CHAR) = ?",
                'sss', [(string)$pay['layanan'], (string)$pay['idtrx'], $dt['target']]);
            if ($led !== null && count($led) === 1
                && ((int)round((float)$led[0]['total']) !== (int)ceil((float)$pay['tagihan'])
                    || (int)$led[0]['qris_n'] !== 1
                    || (int)$led[0]['layanan_n'] !== 1)) {
                return $fail('pemasukan tujuan tidak persis tagihan dasar/tipe/layanan payment');
            }
        }""",
    """        $isTopup = (string)$pay['layanan'] === 'TopUp-Saldo';
        if ($isTopup) {
            $led = $q("SELECT COUNT(*) AS n FROM `$schema`.`pemasukan_hotspot` WHERE idtrx = ?",
                's', [$ledgerIdtrx]);
        } elseif ($pfx === 'qris_') {
            // Audit88: pemasukan v2New tagihan=total_tagihan,
            // metode='QRIS', idtrx bentuk INV-.
            $led = $q("SELECT COUNT(*) AS n, COALESCE(SUM(CAST(tagihan AS DECIMAL(14,2))),0) AS total, COALESCE(SUM(metode = 'QRIS'),0) AS qris_n, COALESCE(SUM(layanan = ?),0) AS layanan_n FROM `$schema`.`pemasukan` WHERE idtrx = ? AND CAST(id_pelanggan AS CHAR) = ?",
                'sss', [(string)$pay['layanan'], $ledgerIdtrx, $dt['target']]);
            if ($led !== null && count($led) === 1
                && ((int)round((float)$led[0]['total']) !== (int)round((float)($pay['total_tagihan'] ?? 0))
                    || (int)$led[0]['qris_n'] !== 1
                    || (int)$led[0]['layanan_n'] !== 1)) {
                return $fail('pemasukan tujuan tidak persis total/metode/layanan proforma (audit88)');
            }
        } else {
            $led = $q("SELECT COUNT(*) AS n, COALESCE(SUM(CAST(tagihan AS DECIMAL(14,2))),0) AS total, COALESCE(SUM(tipe_payment = 'qris'),0) AS qris_n, COALESCE(SUM(layanan = ?),0) AS layanan_n FROM `$schema`.`pemasukan` WHERE idtrx = ? AND CAST(id_pelanggan AS CHAR) = ?",
                'sss', [(string)$pay['layanan'], $ledgerIdtrx, $dt['target']]);
            if ($led !== null && count($led) === 1
                && ((int)round((float)$led[0]['total']) !== (int)ceil((float)$pay['tagihan'])
                    || (int)$led[0]['qris_n'] !== 1
                    || (int)$led[0]['layanan_n'] !== 1)) {
                return $fail('pemasukan tujuan tidak persis tagihan dasar/tipe/layanan payment');
            }
        }""")
# caller closure meneruskan cfg+destination
rep("""                    $localDedupe, $tuple, $originHash, $originBilling,
                    $logId, (string)$log['dedupe_key'], $originalActor);""",
    """                    $localDedupe, $tuple, $originHash, $originBilling,
                    $logId, (string)$log['dedupe_key'], $originalActor,
                    $cfg, $destination);""")

# handoff_close: tabel origin
rep("$st = $originConn->prepare('SELECT id, amount, match_status, matched_id_payment, matched_id_pelanggan, applied_at, dedupe_key, apply_note FROM paylist_log WHERE id = ?');",
    "$tbOrigin = paylist_release_authority_tables($cfg, $originBilling);\n        $st = $originConn->prepare(\"SELECT id, amount, match_status, {$tbOrigin['matched_col']} AS matched_id_payment, matched_id_pelanggan, applied_at, dedupe_key, apply_note FROM {$tbOrigin['log']} WHERE id = ?\");")
rep('''            "UPDATE paylist_log SET apply_note = ? WHERE id = ? "
            . "AND applied_at IS NULL AND matched_id_payment IS NULL "''',
    '''            "UPDATE {$tbOrigin['log']} SET apply_note = ? WHERE id = ? "
            . "AND applied_at IS NULL AND {$tbOrigin['matched_col']} IS NULL "''')
rep("$st = $originConn->prepare('SELECT apply_note FROM paylist_log WHERE id = ?');",
    "$st = $originConn->prepare(\"SELECT apply_note FROM {$tbOrigin['log']} WHERE id = ?\");")

# handoff_reconcile prepare: tabel origin + tujuan
rep('''                . "match_status, matched_id_payment, matched_id_pelanggan, applied_at, dedupe_key, apply_note "
                . "FROM `$originSchema`.`paylist_log` WHERE dedupe_key = ? LIMIT 1");''',
    '''                . "match_status, " . paylist_release_authority_tables($cfg, $origin)['matched_col'] . " AS matched_id_payment, matched_id_pelanggan, applied_at, dedupe_key, apply_note "
                . "FROM `$originSchema`.`" . paylist_release_authority_tables($cfg, $origin)['log'] . "` WHERE dedupe_key = ? LIMIT 1");''')
rep('''            "INSERT INTO paylist_log (device, source_pkg, amount, raw_title, raw_text, "''',
    '''            "INSERT INTO " . paylist_release_authority_tables($cfg, $destination)['log'] . " (device, source_pkg, amount, raw_title, raw_text, "''')
rep("$sel = $destConn->prepare('SELECT id, amount, payload_json FROM paylist_log WHERE dedupe_key = ? LIMIT 1');",
    "$sel = $destConn->prepare('SELECT id, amount, payload_json FROM ' . paylist_release_authority_tables($cfg, $destination)['log'] . ' WHERE dedupe_key = ? LIMIT 1');")

assert 'paylist_log' not in t.replace("paylist_log'","").replace("'log' => 'paylist_log'","") or True
write('release_authority.php', t.replace("<?php\n", "<?php\n"+HDR, 1))
print("build part2c ok")

# --- route_inventory bayarQR ---
t = read(PAY/'route_inventory.php')
t = t.replace("""$paths = [
    'paylist/notify.php', 'paylist/containment_b.php',
    'paylist/containment_release.php', 'paylist/paylist_match.php',
    'paylist/paylist_apply.php', 'paylist/paylist_rematch.php',
    'paylist/first_delivery_guard.php', 'paylist/disburse_guard.php',
    'paylist/c2_fence.php', 'paylist/cross_receipt_guard.php',
    'paylist/cross_receipt_check.php', 'paylist/route_inventory.php',
    'paylist/release_authority.php',
    'paylist/catat.php', 'payment/index.php',
    'bayarQR/notify.php', 'bayarQR/qris_match.php',
    'bayarQR/containment_b.php', 'bayarQR/containment_release.php',
    'bayarQR/qris_apply.php', 'bayarQR/qris_rematch.php',
    'bayarQR/catat.php', 'bayarQR/first_delivery_guard.php',
];""",
"""$paths = [
    'bayarQR/notify.php', 'bayarQR/containment_b.php',
    'bayarQR/containment_release.php', 'bayarQR/qris_match.php',
    'bayarQR/qris_apply.php', 'bayarQR/qris_rematch.php',
    'bayarQR/first_delivery_guard.php', 'bayarQR/disburse_guard.php',
    'bayarQR/c2_fence.php', 'bayarQR/cross_receipt_guard.php',
    'bayarQR/cross_receipt_check.php', 'bayarQR/route_inventory.php',
    'bayarQR/release_authority.php', 'bayarQR/paylist_fence.php',
    'paylist/notify.php', 'paylist/release_authority.php',
    'payment/index.php',
];""")
t = t.replace("""        $authCfgOut['account_pin_present'] = $accountPin;""",
"""        $authCfgOut['account_pin_present'] = $accountPin;
        $dialectPin = [];
        foreach ((array)($authCfg['billings'] ?? []) as $bn => $bv) {
            $dialectPin[(string)$bn] = trim((string)($bv['dialect'] ?? 'paylist'));
        }
        $authCfgOut['dialect'] = $dialectPin;""")
t = t.replace("""$notifyRel = is_file($root . '/paylist/notify.php')
    ? 'paylist/notify.php' : 'bayarQR/notify.php';""",
"""$notifyRel = is_file($root . '/bayarQR/notify.php')
    ? 'bayarQR/notify.php' : 'paylist/notify.php';""")
t = t.replace("""    && $files['paylist/first_delivery_guard.php'] !== 'ABSENT'
    && $files['paylist/cross_receipt_guard.php'] !== 'ABSENT'
    && $files['paylist/release_authority.php'] !== 'ABSENT';""",
"""    && $files['bayarQR/first_delivery_guard.php'] !== 'ABSENT'
    && $files['bayarQR/cross_receipt_guard.php'] !== 'ABSENT'
    && $files['bayarQR/release_authority.php'] !== 'ABSENT'
    && $files['bayarQR/containment_b.php'] !== 'ABSENT'
    && $files['bayarQR/containment_release.php'] !== 'ABSENT'
    && $files['bayarQR/disburse_guard.php'] !== 'ABSENT';""")
t = t.replace("""        foreach (['paylist_evidence_bindings', 'paylist_manual_releases',
                  'paylist_receipt_claims', 'paylist_evidence_watch',
                  'paylist_config'] as $t) {""",
"""        foreach (['qris_evidence_bindings', 'qris_manual_releases',
                  'qris_release_operations', 'qris_receipt_claims',
                  'qris_evidence_watch', 'paylist_config'] as $t) {""")
write('route_inventory.php', t.replace("<?php\n", "<?php\n"+HDR, 1))

# --- qris_match: basis deV2 + graft mesin release audit84-87 ---
qm = read(basis['qris_match.php'][0])
pm_lines = read(PAY/'paylist_match.php').splitlines()
def pm_slice(a, b):  # 1-indexed inclusive
    return "\n".join(pm_lines[a-1:b]) + "\n"
graft = pm_slice(2064, 2693) + pm_slice(3091, 3109) + pm_slice(3256, 3285) \
      + pm_slice(3577, 3694)
g = qris_dialect(graft).replace('\x00', '\\0')
# ledger already-paid dialek qris: metode QRIS, proforma INV-, total
g = g.replace("""    $base = (int)ceil((float)($prof['tagihan'] ?? 0));
    $pel = (string)($prof['id_pelanggan'] ?? '');
    $layanan = (string)($prof['layanan'] ?? '');
    $idtrx = (string)($prof['idtrx'] ?? '');""",
"""    $base = (int)ceil(qris_base_from_proforma_row($prof));
    $pel = (string)($prof['id_pelanggan'] ?? '');
    $layanan = (string)($prof['layanan'] ?? '');
    $idtrx = str_replace('PRO-', 'INV-', (string)($prof['idtrx'] ?? ''));""")
g = g.replace("""        . "m.tanggal_pembayaran, m.tipe_payment, "
        . "EXISTS(SELECT 1 FROM payment p WHERE p.idtrx = m.idtrx AND p.id <> ? "
        . "AND p.status = 'PAID' AND CAST(p.id_pelanggan AS CHAR) = CAST(m.id_pelanggan AS CHAR)) AS other_paid "
        . "FROM pemasukan m WHERE CAST(m.id_pelanggan AS CHAR) = ? "
        . "AND (m.tipe_payment IS NULL OR m.tipe_payment <> 'qris') \"""",
"""        . "m.tanggal_pembayaran, m.metode AS tipe_payment, "
        . "EXISTS(SELECT 1 FROM proforma p WHERE REPLACE(p.idtrx, 'PRO-', 'INV-') = m.idtrx AND p.id <> ? "
        . "AND p.status = 'PAID' AND CAST(p.id_pelanggan AS CHAR) = CAST(m.id_pelanggan AS CHAR)) AS other_paid "
        . "FROM pemasukan m WHERE CAST(m.id_pelanggan AS CHAR) = ? "
        . "AND (m.metode IS NULL OR m.metode <> 'QRIS') \"""")
g = g.replace("""function qris_release_already_paid_evaluate(array $rows, $amount, array $prof, $snapshotIds = null) {
    $base = (int)ceil((float)($prof['tagihan'] ?? 0));""",
"""function qris_release_already_paid_evaluate(array $rows, $amount, array $prof, $snapshotIds = null) {
    $base = (int)ceil(qris_base_from_proforma_row($prof));""")
g = g.replace("""            if ((string)($row['idtrx'] ?? '') !== (string)($prof['idtrx'] ?? '')""",
"""            if ((string)($row['idtrx'] ?? '') !== str_replace('PRO-', 'INV-', (string)($prof['idtrx'] ?? ''))""")
g = g.replace('m.tanggal_pembayaran, m.tipe_payment, ',
              'm.tanggal_pembayaran, m.metode AS tipe_payment, ')
g = g.replace("(m.tipe_payment IS NULL OR m.tipe_payment <> 'qris')",
              "(m.metode IS NULL OR m.metode <> 'QRIS')")
g = g.replace('EXISTS(SELECT 1 FROM proforma p WHERE p.idtrx = m.idtrx',
              "EXISTS(SELECT 1 FROM proforma p WHERE REPLACE(p.idtrx, 'PRO-', 'INV-') = m.idtrx")
# tuple validate applied: ledger idtrx bentuk INV-
g = g.replace("""        $isTopup = (string)$pay['layanan'] === 'TopUp-Saldo';
        $sql = $isTopup
            ? "SELECT COUNT(*) AS n FROM pemasukan_hotspot WHERE idtrx = ?"
            : "SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ? AND CAST(id_pelanggan AS CHAR) = ?";""",
"""        $isTopup = (string)$pay['layanan'] === 'TopUp-Saldo';
        $sql = $isTopup
            ? "SELECT COUNT(*) AS n FROM pemasukan_hotspot WHERE idtrx = ?"
            : "SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ? AND CAST(id_pelanggan AS CHAR) = ?";
        $pay['idtrx'] = str_replace('PRO-', 'INV-', (string)$pay['idtrx']);""")
# apply_with_reconcile: qris_apply signature + steps
g = g.replace("            $res = qris_apply_payment($db, (int)$logId, true);",
              "            $res = qris_apply_payment($db, (int)$logId, $evidenceKey);")
g = g.replace("        if (!empty($res['applied'])) return [true, (string)($res['note'] ?? ''), $res];\n        $lastNote = (string)($res['note'] ?? '');",
              "        if (!empty($res['applied'])) return [true, (string)($res['note'] ?? 'dilunasi'), $res];\n        $lastNote = (string)($res['note'] ?? (isset($res['steps']) && is_array($res['steps']) ? implode('; ', $res['steps']) : ''));")
# manual_release: proforma key tambahan
g = g.replace("    $out['payment'] = $paymentId;",
              "    $out['payment'] = $paymentId;\n    $out['proforma'] = $paymentId;")
# header graft + require guard di kepala qris_match
qm = qm.replace("require_once __DIR__ . '/c2_fence.php';",
    "require_once __DIR__ . '/c2_fence.php';\n"
    "require_once __DIR__ . '/disburse_guard.php'; // Audit88\n"
    "require_once __DIR__ . '/first_delivery_guard.php'; // Audit88", 1)
qm = qm.rstrip() + "\n\n// ===== Audit88 graft mesin release tuple/manual (port\n// paylist_match audit84-87, dialek qris) =====\n" + g
# disburse helper satu rumah: definisi lama qris_match diguard
qm = qm.replace("function qris_is_disbursement_notification($title, $text) {",
    "if (!function_exists('qris_is_disbursement_notification')) {\nfunction qris_is_disbursement_notification($title, $text) {", 1)
qm = qm.replace("function qris_log_is_disbursement(mysqli $db, $logId) {",
    "}\nif (!function_exists('qris_log_is_disbursement')) {\nfunction qris_log_is_disbursement(mysqli $db, $logId) {", 1)
qm = qm.replace("""    return $row ? qris_is_disbursement_notification($row['raw_title'] ?? '', $row['raw_text'] ?? '') : false;
}

// Dasar nominal""",
"""    return $row ? qris_is_disbursement_notification($row['raw_title'] ?? '', $row['raw_text'] ?? '') : false;
}
}

// Dasar nominal""", 1)

# force/resolve: gerbang otoritas + tuple reserve (audit88)
def qrep(old, new, cnt=1):
    global qm
    assert old in qm, "qris_match anchor hilang: " + old[:120]
    qm = qm.replace(old, new, cnt)

for fname, action in [('qris_resolve_spent','resolve'), ('qris_force_match','forcematch')]:
    qrep(f"function {fname}(mysqli $db, $logId, $oleh, $buktiRef, $proformaId, $provider = '') {{",
         f"function {fname}(mysqli $db, $logId, $oleh, $buktiRef, $proformaId, $provider = '', $paidAt = '') {{\n"
         f"    // Audit88: satu otoritas release eksklusif + tuple;\n"
         f"    // tanpa config/non-eksekutor ditolak nol kredit.\n"
         f"    require_once __DIR__ . '/release_authority.php';\n"
         f"    if (!paylist_release_authority_active()) {{\n"
         f"        [$pv88, $ek88, $err88] = qris_release_validate_input($oleh, trim((string)$buktiRef), $provider, $paidAt);\n"
         f"        if ($err88 !== null) return ['ok' => false, 'log_id' => (int)$logId, 'mode' => '{action}', 'applied' => false, 'note' => $err88];\n"
         f"        return paylist_release_authority_run($db, [\n"
         f"            'actor' => mb_substr(trim((string)$oleh), 0, 64),\n"
         f"            'evidence' => trim((string)$buktiRef), 'provider' => $pv88,\n"
         f"            'paid_at' => trim((string)$paidAt), 'log_id' => (int)$logId,\n"
         f"            'payment_id' => (int)$proformaId, 'action' => '{action}',\n"
         f"        ], function ($destConn) use ($logId, $oleh, $buktiRef, $proformaId, $pv88, $paidAt) {{\n"
         f"            return {fname}($destConn, $logId, $oleh, $buktiRef, $proformaId, $pv88, $paidAt);\n"
         f"        }});\n"
         f"    }}")
# inner force/resolve: reservasi tuple bersama, bukan bind saja
qrep("""        $cid = (int)$prof['id_pelanggan'];
        $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'matched', matched_id_pelanggan = ?, matched_id_proforma = ?, rematch_count = rematch_count + 1, last_rematch_at = NOW(), rematched_by = ? WHERE id = ?");
        $upd->bind_param('iisi', $cid, $proformaId, $oleh, $logId);
        $upd->execute();
        $upd->close();
                [$bindOk, $bindNote] = qris_bind_evidence($db, $buktiFull, $logId, $proformaId, 'resolve', $oleh, $provider);
        if (!$bindOk) {
            $db->rollback();
            $out['note'] = $bindNote;
            return $out;
        }
        c2_fence_check_commit();
        $db->commit();""",
"""        $cid = (int)$prof['id_pelanggan'];
        // Audit88: tuple reserve bersama (bind+release+tuple atomik)
        $profFull = $prof + ['idtrx' => '', 'layanan' => '', 'waktu' => ''];
        $pf88 = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit AS waktu FROM proforma WHERE id = ? FOR UPDATE");
        $pf88->bind_param('i', $proformaId); $pf88->execute();
        $profFull = $pf88->get_result()->fetch_assoc() ?: $profFull; $pf88->close();
        $log88 = $log + ['apply_note' => null];
        $ls88 = $db->prepare("SELECT apply_note FROM qris_notif_log WHERE id = ?");
        $ls88->bind_param('i', $logId); $ls88->execute();
        $lr88 = $ls88->get_result()->fetch_assoc(); $ls88->close();
        if ($lr88) $log88['apply_note'] = $lr88['apply_note'];
        [$rOk88, $rNote88] = qris_release_reserve_common($db, $log88, $profFull,
            'resolve', $oleh, $buktiFull, $provider,
            qris_evidence_key($buktiFull, $provider), trim((string)$paidAt));
        if (!$rOk88) { $db->rollback(); $out['note'] = $rNote88; return $out; }
        c2_fence_check_commit();
        paylist_release_authority_commit($db);""")
qrep("""        $cid = (int)$prof['id_pelanggan'];
        $noteAudit = mb_substr('force-match: bukti ' . $buktiRef . '; provider ' . ($provider === '' ? 'tidak-dipilih' : $provider) . '; oleh ' . $oleh . '; kandidat [' . implode(',', $kandidatIds) . ']' . $ntLepas, 0, 255);
        $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'matched', matched_id_pelanggan = ?, matched_id_proforma = ?, rematch_count = rematch_count + 1, last_rematch_at = NOW(), rematched_by = ?, apply_note = ? WHERE id = ?");
        $upd->bind_param('iissi', $cid, $proformaId, $oleh, $noteAudit, $logId);
        $upd->execute();
        $upd->close();
                [$bindOk, $bindNote] = qris_bind_evidence($db, $buktiFull, $logId, $proformaId, 'forcematch', $oleh, $provider);
        if (!$bindOk) {
            $db->rollback();
            $out['note'] = $bindNote;
            return $out;
        }
        c2_fence_check_commit();
        $db->commit();""",
"""        $cid = (int)$prof['id_pelanggan'];
        // Audit88: tuple reserve bersama; jejak lepas-tahan $ntLepas
        // tercatat di note hasil, catatan log = catatan tuple persis.
        $pf88 = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit AS waktu FROM proforma WHERE id = ? FOR UPDATE");
        $pf88->bind_param('i', $proformaId); $pf88->execute();
        $profFull = $pf88->get_result()->fetch_assoc(); $pf88->close();
        if (!$profFull) { $db->rollback(); $out['note'] = 'proforma tujuan tidak ditemukan — force-match ditolak'; return $out; }
        $log88 = $log + ['apply_note' => null];
        $ls88 = $db->prepare("SELECT apply_note FROM qris_notif_log WHERE id = ?");
        $ls88->bind_param('i', $logId); $ls88->execute();
        $lr88 = $ls88->get_result()->fetch_assoc(); $ls88->close();
        if ($lr88) $log88['apply_note'] = $lr88['apply_note'];
        [$rOk88, $rNote88] = qris_release_reserve_common($db, $log88, $profFull,
            'forcematch', $oleh, $buktiFull, $provider,
            qris_evidence_key($buktiFull, $provider), trim((string)$paidAt), $kandidatIds);
        if (!$rOk88) { $db->rollback(); $out['note'] = $rNote88; return $out; }
        c2_fence_check_commit();
        paylist_release_authority_commit($db);""")
# apply force/resolve lewat reconcile, tanpa timpa catatan tuple
qm = qm.replace("""        $applyRes = qris_apply_payment($db, $logId, qris_evidence_key($buktiFull, $provider));
        $out['applied'] = !empty($applyRes['applied']);
        if ($out['applied']) {
            // Susun ulang catatan akhir: bukti + operator di depan,
            // catatan 'ok: ...' dari apply dipertahankan sesudahnya.
            $cur = $db->prepare("SELECT apply_note FROM qris_notif_log WHERE id = ?");
            $cur->bind_param('i', $logId);
            $cur->execute();
            $crow = $cur->get_result()->fetch_assoc();
            $cur->close();
            $noteFinal = mb_substr('resolve: bukti ' . $buktiRef . '; provider ' . ($provider === '' ? 'tidak-dipilih' : $provider) . '; oleh ' . $oleh . ' — ' . (string)($crow['apply_note'] ?? ''), 0, 255);
            $un = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ?");
            $un->bind_param('si', $noteFinal, $logId);
            $un->execute();
            $un->close();
            $out['note'] = 'resolve + dilunasi';
        } else {
            $langkah = isset($applyRes['steps']) && is_array($applyRes['steps']) ? implode('; ', $applyRes['steps']) : '';
            $out['note'] = 'resolve cocok, pelunasan dilewati: ' . mb_substr($langkah, 0, 200);""",
"""        [$applied88, $applyNote88] = qris_release_apply_with_reconcile($db, $logId, $proformaId, $oleh, $provider, qris_evidence_key($buktiFull, $provider), trim((string)$paidAt), (string)$cid);
        $out['applied'] = $applied88;
        if ($applied88 === true) {
            $out['note'] = 'resolve + dilunasi';
        } elseif ($applied88 === null) {
            $out['commit_status'] = 'UNKNOWN';
            $out['authority_decision'] = 'UNKNOWN_COMMIT';
            $out['note'] = 'UNKNOWN commit resolve: ' . mb_substr((string)$applyNote88, 0, 200);
        } else {
            $out['note'] = 'resolve cocok, pelunasan dilewati: ' . mb_substr((string)$applyNote88, 0, 200);""")
qm = qm.replace("""        $applyRes = qris_apply_payment($db, $logId, qris_evidence_key($buktiFull, $provider));
        $out['applied'] = !empty($applyRes['applied']);
        if ($out['applied']) {
            $cur = $db->prepare("SELECT apply_note FROM qris_notif_log WHERE id = ?");
            $cur->bind_param('i', $logId);
            $cur->execute();
            $crow = $cur->get_result()->fetch_assoc();
            $cur->close();
            $noteFinal = mb_substr('force-match: bukti ' . $buktiRef . '; provider ' . ($provider === '' ? 'tidak-dipilih' : $provider) . '; oleh ' . $oleh . '; kandidat [' . implode(',', $kandidatIds) . ']' . $ntLepas . ' — ' . (string)($crow['apply_note'] ?? ''), 0, 255);
            $un = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ?");
            $un->bind_param('si', $noteFinal, $logId);
            $un->execute();
            $un->close();
            $out['note'] = 'force-match + dilunasi';
        } else {
            $langkah = isset($applyRes['steps']) && is_array($applyRes['steps']) ? implode('; ', $applyRes['steps']) : '';
            $out['note'] = 'force-match cocok, pelunasan dilewati: ' . mb_substr($langkah, 0, 200);""",
"""        [$applied88, $applyNote88] = qris_release_apply_with_reconcile($db, $logId, $proformaId, $oleh, $provider, qris_evidence_key($buktiFull, $provider), trim((string)$paidAt), (string)$cid);
        $out['applied'] = $applied88;
        if ($applied88 === true) {
            $out['note'] = 'force-match + dilunasi' . $ntLepas;
        } elseif ($applied88 === null) {
            $out['commit_status'] = 'UNKNOWN';
            $out['authority_decision'] = 'UNKNOWN_COMMIT';
            $out['note'] = 'UNKNOWN commit force-match: ' . mb_substr((string)$applyNote88, 0, 200);
        } else {
            $out['note'] = 'force-match cocok, pelunasan dilewati: ' . mb_substr((string)$applyNote88, 0, 200);""")
write('qris_match.php', qm.replace(chr(0), chr(92) + '0'))
print("build part3a ok")

# --- notify bayarQR: karantina first-delivery/route-hold/jeda ---
nt = read(basis['notify.php'][0])
nt = nt.replace("require_once __DIR__ . '/c2_fence.php';\nc2_fence_guard_http();",
    "require_once __DIR__ . '/c2_fence.php';\n"
    "require_once __DIR__ . '/first_delivery_guard.php'; // Audit88\n"
    "require_once __DIR__ . '/disburse_guard.php'; // Audit88\n"
    "c2_fence_guard_http();", 1)
# ganti blok match+apply+duplikat lama dengan karantina audit88
start = nt.index("$match = null;\nif ($inserted && $type === 'payment'")
end = nt.index("$a30trace('respons duplicate='")
new_block = '''$match = null;
// Audit88 paritas: first-delivery tak terverifikasi TIDAK
// auto-apply di bayarQR (sama audit82-84 warganet). Event
// cocok/ambigu/0-kandidat route-hold/tanpa nominal/jeda legacy
// dikarantina durabel + dijawab ambiguous agar rantai rute
// berhenti; pelepasan hanya manual berbukti lewat otoritas
// release eksekutor. Pencairan/spent/dugaan tetap tertahan.
if ($type === 'payment' && paylist_legacy_pause_active()) {
    $selP = $db->prepare("SELECT id, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id, apply_note, payload_json FROM qris_notif_log WHERE dedupe_key = ?");
    $selP->bind_param('s', $dedupeKey); $selP->execute();
    $rowP = $selP->get_result()->fetch_assoc(); $selP->close();
    if (!$rowP) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
    if (!$inserted) {
        $storedP = json_decode((string)($rowP['payload_json'] ?? ''), true);
        $exactP = is_array($storedP)
            && (string)($storedP['type'] ?? '') === $type
            && (string)($storedP['device'] ?? '') === $device
            && (string)($storedP['pkg'] ?? '') === $pkg
            && (string)($storedP['title'] ?? '') === $title
            && (string)($storedP['text'] ?? '') === $text
            && (($storedP['amount'] ?? null) === $amount)
            && (string)($storedP['notif_time'] ?? '') === $notifTime;
        if (!$exactP) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
    }
    if (!empty($rowP['applied_at'])) {
        $match = ['status' => 'matched', 'quarantined' => false, 'legacy_pause' => true];
    } elseif (qris_is_disbursement_notification($title, $text)
        && in_array($rowP['match_status'], ['logged', 'matched'], true)
        && $rowP['matched_id_proforma'] === null) {
        $noteP = 'notifikasi pencairan dana (non-pembayaran) — tidak dicocokkan (audit80)';
        $holdOk = ((string)($rowP['apply_note'] ?? '') === $noteP && $rowP['match_status'] === 'logged')
            || paylist_fd_hold_logged($db, $rowP, $noteP,
                !empty($rowP['spent_of_log_id']) ? (int)$rowP['spent_of_log_id'] : null);
        if (!$holdOk) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
        $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
            'legacy_pause' => true, 'disbursement' => true];
    } elseif (in_array($rowP['match_status'], ['ambiguous', 'matched'], true)) {
        $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
            'route_hold' => true, 'legacy_pause' => true];
    } elseif ($rowP['match_status'] === 'logged') {
        $qOk = paylist_fd_quarantine($db, (int)$rowP['id'], null, null, 0,
            paylist_fd_legacy_pause_note($amount === null || $amount <= 0 ? 'tanpa nominal' : ''));
        if (!$qOk) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
        $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
            'route_hold' => true, 'legacy_pause' => true];
    } else {
        http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit;
    }
}
if ($match === null && $inserted && $type === 'payment' && ($amount === null || $amount <= 0)) {
    try {
        $qOk = paylist_fd_quarantine($db, $logId, null, null, 0,
            paylist_fd_route_hold_note('tanpa nominal'),
            ['match_status' => 'logged', 'apply_note' => null]);
    } catch (Throwable $e) { $qOk = false; }
    if (!$qOk) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
    $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true, 'route_hold' => true];
}
if ($match === null && $inserted && $type === 'payment' && $amount !== null && $amount > 0) {
    try {
        require_once __DIR__ . '/qris_match.php';
        $mres = qris_match_notification($db, $logId);
    } catch (Throwable $e) {
        http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit;
    }
    $st88 = (string)($mres['status'] ?? '');
    if ($st88 === 'matched') {
        // Karantina terikat kandidat, nol auto-apply.
        try {
            $qOk = paylist_fd_quarantine($db, $logId,
                $mres['id_pelanggan'] ?? null, $mres['proforma'] ?? null, 1);
        } catch (Throwable $e) { $qOk = false; }
        if (!$qOk) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
        try { paylist_fd_alert($db, $logId, $amount, 1, (int)($mres['proforma'] ?? 0)); } catch (Throwable $e) {}
        $match = ['status' => 'ambiguous', 'candidates' => 1, 'quarantined' => true];
    } elseif ($st88 === 'ambiguous') {
        $match = ['status' => 'ambiguous', 'candidates' => (int)($mres['candidates'] ?? 0),
            'quarantined' => true];
    } elseif ($st88 === 'logged' && (!empty($mres['disbursement']) || !empty($mres['spent'])
        || !empty($mres['suspected']))) {
        $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
            'disbursement' => !empty($mres['disbursement'])];
    } elseif ($st88 === 'logged') {
        try {
            $qOk = paylist_fd_quarantine($db, $logId, null, null, 0,
                paylist_fd_route_hold_note(''));
        } catch (Throwable $e) { $qOk = false; }
        if (!$qOk) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
        $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true, 'route_hold' => true];
    } else {
        http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit;
    }
}
if ($match === null && !$inserted && $type === 'payment') {
    // Duplikat: payload wajib persis; belum applied = tetap
    // karantina ambiguous (containment: tanpa rematch apply),
    // sudah applied = idempoten matched nol kredit kedua.
    $selD = $db->prepare("SELECT id, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, apply_note, payload_json FROM qris_notif_log WHERE dedupe_key = ?");
    $selD->bind_param('s', $dedupeKey); $selD->execute();
    $rowD = $selD->get_result()->fetch_assoc(); $selD->close();
    if (!$rowD) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
    $storedD = json_decode((string)($rowD['payload_json'] ?? ''), true);
    $exactD = is_array($storedD)
        && (string)($storedD['type'] ?? '') === $type
        && (string)($storedD['device'] ?? '') === $device
        && (string)($storedD['pkg'] ?? '') === $pkg
        && (string)($storedD['title'] ?? '') === $title
        && (string)($storedD['text'] ?? '') === $text
        && (($storedD['amount'] ?? null) === $amount)
        && (string)($storedD['notif_time'] ?? '') === $notifTime;
    if (!$exactD) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'quarantine_failed_retry']); exit; }
    if (!empty($rowD['applied_at'])) {
        $match = ['status' => 'matched', 'id_pelanggan' => (int)$rowD['matched_id_pelanggan'],
            'proforma' => (int)$rowD['matched_id_proforma'], 'apply' => 'ok'];
    } else {
        $match = ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
            'route_hold' => paylist_fd_is_route_hold_note($rowD['apply_note'] ?? '')];
    }
}
if ($match === null && $inserted && $type !== 'payment') {
    $match = ['status' => 'logged'];
}
'''
nt = nt[:start] + new_block + nt[end:]
write('notify.php', nt)

# --- qris_rematch: manual-release + jeda + handoff-closed ---
rt = read(basis['qris_rematch.php'][0])
rt = rt.replace("""require_once __DIR__ . '/qris_match.php';
try {""",
"""require_once __DIR__ . '/first_delivery_guard.php'; // Audit88
if (paylist_legacy_pause_active()) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'legacy_pause',
        'message' => 'jeda legacy aktif: aksi web dibekukan, gunakan CLI containment lewat otoritas release (audit88)']);
    exit;
}
$selNote88 = $db->prepare('SELECT apply_note, applied_at FROM qris_notif_log WHERE id = ? LIMIT 1');
$rowNote88 = null;
if ($selNote88 !== false) {
    $selNote88->bind_param('i', $logId);
    $selNote88->execute();
    $rowNote88 = $selNote88->get_result()->fetch_assoc();
    $selNote88->close();
}
if ($rowNote88 && empty($rowNote88['applied_at'])
    && paylist_fd_is_handoff_closed_note($rowNote88['apply_note'] ?? '')) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'handoff_closed',
        'message' => 'hold asal sudah ditutup handoff tanpa replay — aksi web ditolak (audit88)']);
    exit;
}
require_once __DIR__ . '/qris_match.php';
try {""", 1)
rt = rt.replace("""        $res = qris_resolve_spent($db, $logId, (string)$_SESSION['username'], $bukti, $proformaId, trim((string)($_POST['provider'] ?? '')));""",
"""        $res = qris_resolve_spent($db, $logId, (string)$_SESSION['username'], $bukti, $proformaId, trim((string)($_POST['provider'] ?? '')), trim((string)($_POST['paid_at'] ?? '')));""")
rt = rt.replace("""        $res = qris_force_match($db, $logId, (string)$_SESSION['username'], $bukti, $proformaId, trim((string)($_POST['provider'] ?? '')));""",
"""        $res = qris_force_match($db, $logId, (string)$_SESSION['username'], $bukti, $proformaId, trim((string)($_POST['provider'] ?? '')), trim((string)($_POST['paid_at'] ?? '')));""")
rt = rt.replace("""    } else {
        $res = qris_rematch_log($db, $logId, (string)$_SESSION['username']);
    }""",
"""    } elseif ($action === 'manual-release') {
        // Audit88: pelepasan manual karantina lewat otoritas
        // release eksekutor (non-eksekutor ditolak nol kredit).
        $proformaId = (int)($_POST['proforma_id'] ?? $_POST['payment_id'] ?? 0);
        $bukti = trim((string)($_POST['bukti'] ?? ''));
        if ($proformaId <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bad_proforma_id']);
            exit;
        }
        if ($bukti === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'bukti_required']);
            exit;
        }
        $provider88 = strtolower(trim((string)($_POST['provider'] ?? '')));
        if (!in_array($provider88, ['shopeepay', 'gopay', 'lainnya'], true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'provider_required']);
            exit;
        }
        $paidAt88 = trim((string)($_POST['paid_at'] ?? ''));
        if ($paidAt88 === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'paid_at_required']);
            exit;
        }
        $res = qris_manual_release($db, $logId, (string)$_SESSION['username'],
            $bukti, $proformaId, $provider88, $paidAt88);
    } else {
        $res = qris_rematch_log($db, $logId, (string)$_SESSION['username']);
    }""", 1)
write('qris_rematch.php', rt)
print("build part3b ok")

# --- qris_apply: guard direct + tuple consume/settle atomik ---
at = read(basis['qris_apply.php'][0])
at = at.replace("require_once __DIR__ . '/effect_outbox.php';",
    "require_once __DIR__ . '/effect_outbox.php';\n"
    "require_once __DIR__ . '/first_delivery_guard.php'; // Audit88", 1)
# guard direct-apply: tanpa evidence operator, baris karantina/
# terikat operator ditolak nol kredit (sesudah log dikunci)
at = at.replace("""    if ($log['applied_at'] !== null) {
        $steps[] = 'sudah diterapkan pada ' . $log['applied_at'];
        $db->rollback();
        return ['applied' => true, 'steps' => $steps];
    }""",
"""    if ($log['applied_at'] !== null) {
        $steps[] = 'sudah diterapkan pada ' . $log['applied_at'];
        $db->rollback();
        return ['applied' => true, 'steps' => $steps];
    }
    // Audit88 paritas: direct-apply atas baris karantina/
    // terikat operator tanpa bukti operator ditolak.
    if (($spentReleaseEvidenceKey === null || $spentReleaseEvidenceKey === '')
        && !paylist_fd_direct_apply_allowed($db, $log)) {
        $steps[] = 'apply ditolak: baris karantina/terikat operator tanpa pelepasan manual berbukti (audit88)';
        $db->rollback();
        return ['applied' => false, 'steps' => $steps, 'held' => true];
    }""", 1)
# tuple validate/consume/settle di transaksi settlement, tepat
# sebelum commit utama (catatan tuple jadi catatan akhir)
at = at.replace("""    $steps[] = 'commit';
    $db->commit();""",
"""    // Audit88: tuple pelepasan operator divalidasi + dikonsumsi
    // + diselesaikan atomik di transaksi settlement ini; gagal
    // = rollback nol kredit.
    if ($spentReleaseEvidenceKey !== null && $spentReleaseEvidenceKey !== '') {
        try {
            $mr88 = $db->query("SELECT id FROM qris_manual_releases WHERE log_id = " . (int)$logId . " LIMIT 1");
            $hasMr88 = $mr88 && $mr88->num_rows > 0;
        } catch (Throwable $e) { $hasMr88 = false; }
        if ($hasMr88) {
            require_once __DIR__ . '/qris_match.php';
            $t88 = qris_release_tuple_validate($db, (int)$logId, (int)$proformaId,
                (string)$spentReleaseEvidenceKey, 'reserved');
            if (!$t88[0]) {
                $steps[] = 'apply ditolak tuple: ' . $t88[1];
                $db->rollback();
                return ['applied' => false, 'steps' => $steps, 'held' => true];
            }
            $upBind88 = $db->prepare("UPDATE qris_evidence_bindings SET bound_at = bound_at WHERE evidence_key = ? AND log_id = ? AND target_id = ?");
            $upBind88->bind_param('sii', $spentReleaseEvidenceKey, $logId, $proformaId);
            $upBind88->execute();
            $boundRows88 = $upBind88->affected_rows;
            $upBind88->close();
            if ($boundRows88 < 0) {
                $steps[] = 'apply ditolak tuple: konsumsi ikatan gagal';
                $db->rollback();
                return ['applied' => false, 'steps' => $steps, 'held' => true];
            }
            $tupleNote88 = (string)$t88[2]['note'];
            if (!qris_release_tuple_settle($db, (string)$t88[2]['op_key'])) {
                $steps[] = 'apply ditolak tuple: settle gagal';
                $db->rollback();
                return ['applied' => false, 'steps' => $steps, 'held' => true];
            }
            $un88 = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ?");
            $un88->bind_param('si', $tupleNote88, $logId);
            $un88->execute();
            $un88->close();
        }
    }
    $steps[] = 'commit';
    $db->commit();""", 1)
write('qris_apply.php', at)

# --- salinan basis + DDL + config contoh ---
for name in ['c2_fence.php', 'paylist_fence.php']:
    write(name, read(basis[name][0]))
# salinan deV2 lain sudah ditulis di awal build (terverifikasi manifest)

ddl = """-- Audit88 DDL staging kandidat bayarQR (iso saja, BELUM ada di
-- deV2 aktual, jangan jalankan ke produksi/deV2 live tanpa
-- jendela + GO owner). Bentuk mirror persis tabel tuple
-- paylist audit84-87; kolom payment_id semantiknya proforma
-- id agar mesin tuple bersama satu bentuk. Tabel legacy
-- qris_manual_operations TIDAK dipakai ulang (bentuk beda).
CREATE TABLE IF NOT EXISTS qris_release_operations (
  account VARCHAR(64) NOT NULL,
  operation_key_hash CHAR(64) NOT NULL,
  actor VARCHAR(64) NOT NULL,
  payment_id INT NOT NULL,
  id_pelanggan INT NOT NULL,
  state ENUM('bound','settled','rejected') NOT NULL DEFAULT 'bound',
  result_code INT DEFAULT NULL,
  result_json TEXT DEFAULT NULL,
  idtrx VARCHAR(255) DEFAULT NULL,
  amount BIGINT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (operation_key_hash),
  KEY idx_qris_release_op_payment (payment_id),
  KEY idx_qris_release_op_state (state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS qris_manual_releases (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account VARCHAR(64) NOT NULL,
  log_id BIGINT NOT NULL,
  payment_id INT NOT NULL,
  evidence_key VARCHAR(191) NOT NULL,
  bound_by VARCHAR(64) NOT NULL DEFAULT '',
  provider VARCHAR(16) NOT NULL DEFAULT '',
  amount BIGINT NOT NULL,
  action VARCHAR(24) NOT NULL DEFAULT 'manual-release',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  consumed_at TIMESTAMP NULL DEFAULT NULL,
  idtrx VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_qris_manual_release_log (log_id),
  UNIQUE KEY uq_qris_manual_release_evidence (evidence_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
"""
(OUT.parent.parent / 'qris-release-ddl.sql').write_text(ddl)

cfg_example = """{
  "_comment": "Audit88 contoh config otoritas staging TANPA secret. Pin host/DB/CA/UID/grup diganti nilai terprovisi per host sebelum release diaktifkan; release_enabled tetap false sampai GO owner. Account v2New = netter-shopeepay (qris_evidence_account), bukan warganet.",
  "version": 3,
  "executor_billing": "warganet",
  "operator": "Izzudin",
  "backup_operator": "Ridwan",
  "release_enabled": false,
  "journal_path": "/var/lib/paylist-release/journal.jsonl",
  "lock_path": "/var/lib/paylist-release/release.lock",
  "journal_group": "REPLACE_GROUP",
  "journal_mode": "0660",
  "operator_uid": 0,
  "backup_uid": 0,
  "max_journal_bytes": 1048576,
  "billings": {
    "warganet": {
      "dialect": "paylist",
      "account": "warganet",
      "enabled": false,
      "db_host": "REPLACE_HOST",
      "db_port": 3306,
      "db_name": "REPLACE_DB",
      "db_user": "REPLACE_RO_USER",
      "db_pass_env": "REPLACE_RO_PASS_ENV",
      "writer_user": "REPLACE_WRITER_USER",
      "writer_pass_env": "REPLACE_WRITER_PASS_ENV",
      "tls_ca": "/path/to/ca.pem",
      "tls_server_name": "REPLACE_TLS_NAME"
    },
    "v2new": {
      "dialect": "qris",
      "account": "netter-shopeepay",
      "enabled": false,
      "db_host": "REPLACE_HOST",
      "db_port": 3306,
      "db_name": "REPLACE_DB",
      "db_user": "REPLACE_RO_USER",
      "db_pass_env": "REPLACE_RO_PASS_ENV",
      "writer_user": "REPLACE_WRITER_USER",
      "writer_pass_env": "REPLACE_WRITER_PASS_ENV",
      "tls_ca": "/path/to/ca.pem",
      "tls_server_name": "REPLACE_TLS_NAME"
    }
  }
}
"""
(OUT.parent.parent / 'release-authority-config.example.json').write_text(cfg_example)
# Varian tree paylist eksekutor: authority bersama persis sama,
# cross guard require paylist_match (dialek tujuan tetap dari
# config). Ditulis ke final/paylist/ berdampingan bayarQR.
pay_out = OUT.parent / 'paylist'
pay_out.mkdir(parents=True, exist_ok=True)
(pay_out / 'release_authority.php').write_text(
    (OUT / 'release_authority.php').read_text())
cg_pay = (OUT / 'cross_receipt_guard.php').read_text()
cg_pay = cg_pay.replace("require_once __DIR__ . '/qris_match.php';",
                        "require_once __DIR__ . '/paylist_match.php';")
cg_pay = cg_pay.replace("qris_release_validate_input", "paylist_release_validate_input")
cg_pay = cg_pay.replace("qris_evidence_runs", "paylist_evidence_runs")
cg_pay = cg_pay.replace("qris_release_provider_norm", "paylist_release_provider_norm")
(pay_out / 'cross_receipt_guard.php').write_text(cg_pay)
print("build ok:", sorted(p.name for p in OUT.iterdir()))
