#!/usr/bin/env python3
"""Audit102 integrasi: gabung R1+R2+v2 ke kandidat audit101.
Reproduksibel, assert penggantian persis, tanpa secret."""
import pathlib, shutil, hashlib, sys
ROOT = pathlib.Path(__file__).resolve().parents[2]  # mvp-p1
OUT = pathlib.Path(__file__).resolve().parent
CAND = OUT / "candidate"
A101 = ROOT / "audit101-publish/audit101/candidate"
R1 = ROOT / "audit102-work/r1"
R2 = ROOT / "audit102-work/r2"
V2 = ROOT / "audit102-work/v2"

def rep(s, old, new, n=1, label=""):
    c = s.count(old)
    assert c == n, f"rep {label}: count {c} != {n} old={old[:80]!r}"
    return s.replace(old, new)

WATCH_CALL_WG = '''function paylist_evidence_watch_add(mysqli $db, $digits, $provider, $logId, $targetId) {
    // Audit102 R2: jangkar auto principal notify wajib lewat
    // prosedur tervalidasi paylist_notify_watch_anchor
    // (account/provider/target tetap di SQL, digit persis
    // receipt_ref log belum ter-apply). Grant INSERT watch
    // langsung TIDAK diberikan ke notify (poisoning terbukti
    // fase A R2); fallback INSERT di bawah hanya berhasil
    // untuk writer/operator pemegang grant itu, notify
    // fail-closed. SIGNAL validasi 1644 = ditolak, bukan ACK.
    if ($provider === 'auto' && (int)$targetId === 0) {
        $call = $db->prepare("CALL paylist_notify_watch_anchor(?, ?)");
        if ($call !== false) {
            $call->bind_param('si', $digits, $logId);
            $ok = false; $errno = 0;
            try {
                $ok = $call->execute();
                if (!$ok) $errno = (int)$call->errno;
            } catch (Throwable $e) {
                $errno = (int)$e->getCode();
                if ($errno === 0) $errno = (int)$db->errno;
            }
            $call->close();
            while ($db->more_results() && $db->next_result()) {
                $r = $db->store_result();
                if ($r) $r->free();
            }
            if ($ok) return [true, null];
            if ($errno === 1062) {
                $owner = paylist_evidence_watch_find($db, $digits);
                if ($owner && (int)$owner['log_id'] === (int)$logId)
                    return [true, null];
                return [false, $owner];
            }
            if ($errno === 1644) return [false, null];
            if (!in_array($errno, [1305, 1370], true)) {
                throw new RuntimeException(
                    'watch anchor gagal errno ' . $errno);
            }
        }
    }
'''
WATCH_CALL_V2 = WATCH_CALL_WG.replace("paylist_evidence_watch_add", "qris_evidence_watch_add") \
    .replace("paylist_notify_watch_anchor", "qris_notify_watch_anchor") \
    .replace("paylist_evidence_watch_find", "qris_evidence_watch_find")

# --- candidate tree ---
if CAND.exists(): shutil.rmtree(CAND)
shutil.copytree(A101, CAND)
# WG match = R1 + R2
wg = (R1 / "candidate/paylist/paylist_match.php").read_text()
wg = rep(wg, "function paylist_evidence_watch_add(mysqli $db, $digits, $provider, $logId, $targetId) {\n",
         WATCH_CALL_WG, label="wg watch")
(CAND / "final/paylist/paylist_match.php").write_text(wg)
# inherited WG helpers (notify.php require)
for f in ["c2_fence.php", "disburse_guard.php"]:
    shutil.copy(R1 / "candidate/paylist" / f, CAND / "final/paylist" / f)
# v2 matcher = v2 candidate + R2 + R1-mirror
q = (V2 / "candidate/qris_match.php").read_text()
q = rep(q, "function qris_evidence_watch_add(mysqli $db, $digits, $provider, $logId, $targetId) {\n",
        WATCH_CALL_V2, label="v2 watch")
# R1-mirror: tri-state ops + errno helper (cermin WG)
q = rep(q, '''function qris_notify_ops_readable(mysqli $db) {
    static $cache = [];
    $id = spl_object_id($db);
    if (array_key_exists($id, $cache)) return $cache[$id];
    try {
        $res = $db->query("SELECT operation_key_hash FROM qris_release_operations LIMIT 0");
        $ok = $res !== false;
        if ($res) $res->free();
    } catch (Throwable $e) { $ok = false; }
    return $cache[$id] = $ok;
}''', '''function qris_db_permission_denied_errno($errno) {
    return in_array((int)$errno, [1044, 1142, 1143, 1227, 1370], true);
}
function qris_db_error_errno(mysqli $db, $stmt = null, $e = null) {
    if ($e instanceof Throwable && (int)$e->getCode() !== 0) {
        return (int)$e->getCode();
    }
    try {
        if ($stmt instanceof mysqli_stmt && (int)$stmt->errno !== 0) {
            return (int)$stmt->errno;
        }
        return (int)$db->errno;
    } catch (Throwable $ignored) {
        return 0;
    }
}
// Audit102 integrasi (cermin R1 WG): ops-state tri-state
// tanpa cache; fallback view HANYA penolakan izin.
// Kegagalan DB lain fail-closed, bukan absen terverifikasi.
function qris_notify_ops_state(mysqli $db) {
    try {
        $res = $db->query("SELECT operation_key_hash FROM qris_release_operations LIMIT 0");
        if ($res !== false) {
            $res->free();
            return ['readable', 0];
        }
        $errno = qris_db_error_errno($db);
    } catch (Throwable $e) {
        $errno = qris_db_error_errno($db, null, $e);
    }
    if (qris_db_permission_denied_errno($errno)) {
        return ['denied', $errno];
    }
    return ['error', $errno];
}
function qris_notify_ops_readable(mysqli $db) {
    [$state] = qris_notify_ops_state($db);
    return $state === 'readable';
}''', label="v2 ops-state")
# watch_find fallback hanya izin
q = rep(q, '''    $sel = $db->prepare("SELECT digits, account, provider, log_id, target_id FROM qris_evidence_watch WHERE digits = ? AND account = ? LIMIT 1");
    if ($sel !== false) {
        $sel->bind_param('ss', $digits, $acc);
        if ($sel->execute()) {
            $row = $sel->get_result()->fetch_assoc();
            $sel->close();
            return $row ?: null;
        }
        $sel->close();
    }''', '''    $rawErrno = 0;
    try {
        $sel = $db->prepare("SELECT digits, account, provider, log_id, target_id FROM qris_evidence_watch WHERE digits = ? AND account = ? LIMIT 1");
        if ($sel !== false) {
            $sel->bind_param('ss', $digits, $acc);
            if ($sel->execute()) {
                $row = $sel->get_result()->fetch_assoc();
                $sel->close();
                return $row ?: null;
            }
            $rawErrno = qris_db_error_errno($db, $sel);
            $sel->close();
        } else {
            $rawErrno = qris_db_error_errno($db);
        }
    } catch (Throwable $e) {
        $rawErrno = qris_db_error_errno($db, null, $e);
    }
    if (!qris_db_permission_denied_errno($rawErrno)) {
        throw new RuntimeException('watch mentah tidak terbaca bukan penolakan izin (errno ' . $rawErrno . ') -- fail-closed, tanpa fallback view (audit102 integrasi)');
    }''', label="v2 watch_find")
# tuple validate: ops-state + recomputed + settlement shape
q = rep(q, '''    if (qris_notify_ops_readable($db)) {
        return qris_release_tuple_validate($db, $logId, null, $phase);
    }
    $fail = function ($msg) { return [false, $msg . ' — ditolak fail-closed, nol kredit kedua (audit102 v2)', null, null]; };''',
'''    [$opsState, $opsErrno] = qris_notify_ops_state($db);
    if ($opsState === 'readable') {
        return qris_release_tuple_validate($db, $logId, null, $phase);
    }
    $fail = function ($msg) { return [false, $msg . ' — ditolak fail-closed, nol kredit kedua (audit102 integrasi)', null, null]; };
    if ($opsState !== 'denied') {
        return $fail('ops mentah tidak terbaca bukan penolakan izin (errno ' . $opsErrno . ') — tanpa fallback view');
    }''', label="v2 validate ops")
q = rep(q, "tuple_action, tuple_sha256, settlement_idtrx FROM qris_notify_tuple_status",
        "tuple_action, tuple_sha256, settlement_idtrx, tuple_recomputed_sha256, settlement_type, settlement_idtrx_type, settlement_key_count FROM qris_notify_tuple_status",
        label="v2 validate cols")
q = rep(q, '''    $tupleSha = (string)($op['tuple_sha256'] ?? '');
    if ((string)($op['tuple_kind'] ?? '') !== 'paylist-release84'
        || $tuple['log_id'] !== $logId || $tuple['payment_id'] <= 0
        || $tuple['target'] === '' || $tuple['amount'] <= 0
        || $tuple['actor'] === '' || !qris_evidence_provider_ok($tuple['provider'])
        || !preg_match('/^[0-9a-f]{64}$/', $tuple['evidence_sha256'])
        || !preg_match('/^[0-9a-f]{64}$/', $tupleSha)''',
'''    $tupleSha = (string)($op['tuple_sha256'] ?? '');
    // Audit102 integrasi cermin R1: hash kanonis PENUH
    // dihitung ulang boundary DEFINER (candidates/
    // ledger_snapshot_ids/evidence_key ikut); mutasi field
    // itu saja dengan hash tersimpan utuh ditolak.
    $tupleRecomputed = (string)($op['tuple_recomputed_sha256'] ?? '');
    $tuple['tuple_sha256'] = $tupleSha;
    $tuple['tuple_recomputed_sha256'] = $tupleRecomputed;
    if ((string)($op['operation_key_hash'] ?? '') !== $key
        || (string)($op['tuple_kind'] ?? '') !== 'paylist-release84'
        || $tuple['log_id'] !== $logId || $tuple['payment_id'] <= 0
        || $tuple['target'] === '' || mb_strlen($tuple['target']) > 191
        || $tuple['amount'] <= 0
        || $tuple['actor'] === '' || mb_strlen($tuple['actor']) > 64
        || !qris_evidence_provider_ok($tuple['provider'])
        || !preg_match('/^[0-9a-f]{64}$/', $tuple['evidence_sha256'])
        || !preg_match('/^[0-9a-f]{64}$/', $tupleSha)
        || !preg_match('/^[0-9a-f]{64}$/', $tupleRecomputed)
        || !hash_equals($tupleSha, $tupleRecomputed)''', label="v2 recomputed")
q = rep(q, "return $fail('field proyeksi tuple tidak lengkap/invalid');",
        "return $fail('field/hash kanonis penuh proyeksi tuple tidak lengkap/invalid/tidak cocok');",
        label="v2 failmsg")
q = rep(q, '''    if (count($binds) !== 1
        || (string)$binds[0]['evidence_sha256'] !== $tuple['evidence_sha256']''',
'''    if (count($binds) !== 1
        || (int)$binds[0]['log_id'] !== $logId
        || (string)$binds[0]['evidence_sha256'] !== $tuple['evidence_sha256']''', label="v2 bind log")
# hanya validator notify (kemunculan ke-2); validator lama
# operator tidak diubah
_parts = q.split("function qris_notify_tuple_validate", 1)
assert len(_parts) == 2
_parts[1] = rep(_parts[1], '''    if (!$rel || (string)$rel['account'] !== $account
        || (int)$rel['payment_id'] !== $tuple['payment_id']''',
'''    if (!$rel || (string)$rel['account'] !== $account
        || (int)$rel['log_id'] !== $logId
        || (int)$rel['payment_id'] !== $tuple['payment_id']''', label="v2 rel log")
q = "function qris_notify_tuple_validate".join(_parts)
# manual_release_row fallback view hanya penolakan izin
q = rep(q, '''        $sel = $db->prepare("SELECT id, account, log_id, payment_id, evidence_key, bound_by, provider, amount, action, consumed_at, idtrx FROM qris_manual_releases WHERE log_id = ? LIMIT 1");
        if ($sel !== false) {
            $sel->bind_param('i', $lid);
            if ($sel->execute()) {
                $row = $sel->get_result()->fetch_assoc();
                $sel->close();
                return $row ?: null;
            }
            $sel->close();
        }''', '''        $rawErrno = 0;
        try {
            $sel = $db->prepare("SELECT id, account, log_id, payment_id, evidence_key, bound_by, provider, amount, action, consumed_at, idtrx FROM qris_manual_releases WHERE log_id = ? LIMIT 1");
            if ($sel !== false) {
                $sel->bind_param('i', $lid);
                if ($sel->execute()) {
                    $row = $sel->get_result()->fetch_assoc();
                    $sel->close();
                    return $row ?: null;
                }
                $rawErrno = qris_db_error_errno($db, $sel);
                $sel->close();
            } else {
                $rawErrno = qris_db_error_errno($db);
            }
        } catch (Throwable $e) {
            $rawErrno = qris_db_error_errno($db, null, $e);
        }
        if (!qris_db_permission_denied_errno($rawErrno)) {
            throw new RuntimeException('ikatan pelepasan mentah tidak terbaca bukan penolakan izin (errno ' . $rawErrno . ') -- fail-closed, tanpa fallback view (audit102 integrasi)');
        }''', label="v2 rel row fallback")
q = rep(q, '''    $settlementIdtrx = $op['settlement_idtrx'] ?? null;
    if ($settlementIdtrx === 'null' || $settlementIdtrx === '') $settlementIdtrx = null;
    if ($phase === 'reserved') {
        if ((string)$op['state'] !== 'bound' || $settlementIdtrx !== null''',
'''    $settlementIdtrx = $op['settlement_idtrx'] ?? null;
    $settlementType = (string)($op['settlement_type'] ?? '');
    $settlementIdtrxType = (string)($op['settlement_idtrx_type'] ?? '');
    $settlementKeyCount = isset($op['settlement_key_count'])
        ? (int)$op['settlement_key_count'] : -1;
    if ($phase === 'reserved') {
        if ((string)$op['state'] !== 'bound'
            || ($op['result_code'] ?? null) !== null
            || ($op['idtrx'] ?? null) !== null
            || $settlementType !== 'NULL' || $settlementIdtrx !== null''', label="v2 settle reserved")
q = rep(q, '''        if ((string)$op['state'] !== 'settled' || (int)($op['result_code'] ?? 0) !== 200
            || (string)($op['idtrx'] ?? '') !== $ledgerIdtrx
            || (string)($settlementIdtrx ?? '') !== $ledgerIdtrx''',
'''        if ((string)$op['state'] !== 'settled' || (int)($op['result_code'] ?? 0) !== 200
            || (string)($op['idtrx'] ?? '') !== $ledgerIdtrx
            || $settlementType !== 'OBJECT'
            || $settlementIdtrxType !== 'STRING'
            || $settlementKeyCount !== 1
            || (string)($settlementIdtrx ?? '') !== $ledgerIdtrx''', label="v2 settle applied")
(CAND / "final/bayarQR/qris_match.php").write_text(q)
shutil.copy(V2 / "candidate/notify.php", CAND / "final/bayarQR/notify.php")
shutil.copy(V2 / "src-orig/first_delivery_guard.php", CAND / "final/bayarQR/first_delivery_guard.php")

# --- integrated principal-delta.sql ---
r1delta = (R1 / "candidate/principal-delta.sql").read_text()
wg_sec = r1delta.split("-- === Warganet ===\n", 1)[1].split("\n-- === v2New ===\n", 1)[0]
# fungsi R1 WG (DELIMITER..GRANT EXECUTE writer) untuk cermin v2
funcs = wg_sec[wg_sec.index("DELIMITER $$"):wg_sec.index("CREATE OR REPLACE\n  DEFINER='<writer_wg>'@'<writer_host>' SQL SECURITY DEFINER\n  VIEW")]
funcs_v2 = (funcs.replace("<schema_wg>", "<schema_v2>")
    .replace("<writer_wg>", "<writer_v2>")
    .replace("paylist_php_json_string", "qris_php_json_string")
    .replace("paylist_tuple_id_array_canonical", "qris_tuple_id_array_canonical")
    .replace("paylist_notify_tuple_recomputed_sha256", "qris_notify_tuple_recomputed_sha256")
    .replace("paylist_manual_operations", "qris_release_operations")
    .replace("paylist_release_tuple_canonical", "qris_release_tuple_canonical"))
assert "paylist_" not in funcs_v2.replace("paylist-release84", ""), "sisa paylist_ di fungsi v2"

PROC_WG = '''-- Audit102 R2: kontrak watch tervalidasi (mengganti GRANT
-- INSERT watch langsung audit101 yang terbukti bisa
-- diracuni principal notify). Tanpa parameter account/
-- provider/target: account 'warganet', provider 'auto',
-- target 0, digit 12-32 persis receipt_ref log belum
-- ter-apply; selain itu SIGNAL 1644. EXECUTE notify +
-- writer DEFINER (MariaDB mewajibkan EXECUTE sendiri).
DROP PROCEDURE IF EXISTS `<schema_wg>`.paylist_notify_watch_anchor;
DELIMITER $$
CREATE DEFINER='<writer_wg>'@'<writer_host>'
  PROCEDURE `<schema_wg>`.paylist_notify_watch_anchor(
    IN p_digits VARCHAR(32), IN p_log_id BIGINT)
  SQL SECURITY DEFINER
BEGIN
  IF p_digits IS NULL OR p_digits NOT REGEXP '^[0-9]{12,32}$'
     OR p_log_id IS NULL OR p_log_id <= 0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'watch anchor: digit/log tidak sah';
  END IF;
  IF NOT EXISTS (
    SELECT 1 FROM `<schema_wg>`.paylist_log
     WHERE id = p_log_id
       AND receipt_ref = CONCAT('shopee:', p_digits)
       AND applied_at IS NULL) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'watch anchor: log/receipt tidak cocok';
  END IF;
  INSERT INTO `<schema_wg>`.paylist_evidence_watch
    (digits, account, provider, log_id, target_id)
  VALUES (p_digits, 'warganet', 'auto', p_log_id, 0);
END$$
DELIMITER ;
GRANT EXECUTE ON PROCEDURE
  `<schema_wg>`.paylist_notify_watch_anchor
  TO 'paylist_notify_wg'@'<host>';
GRANT EXECUTE ON PROCEDURE
  `<schema_wg>`.paylist_notify_watch_anchor
  TO '<writer_wg>'@'<writer_host>';
'''
PROC_V2 = (PROC_WG.replace("<schema_wg>", "<schema_v2>")
    .replace("<writer_wg>", "<writer_v2>")
    .replace("paylist_notify_watch_anchor", "qris_notify_watch_anchor")
    .replace("paylist_log", "qris_notif_log")
    .replace("paylist_evidence_watch", "qris_evidence_watch")
    .replace("'paylist_notify_wg'", "'qris_notify_v2'")
    .replace("account 'warganet'", "account 'netter-shopeepay' (qris_evidence_account kode aktual)")
    .replace("'warganet', 'auto'", "'netter-shopeepay', 'auto'"))

wg_sec = rep(wg_sec, """GRANT INSERT (digits, account, provider, log_id, target_id)
  ON `<schema_wg>`.paylist_evidence_watch
  TO 'paylist_notify_wg'@'<host>';
""", PROC_WG, label="wg proc")

v2delta = (V2 / "principal-delta-v2.sql").read_text()
v2_sec = v2delta.split("-- === v2New ===\n", 1)[1]
# sisip fungsi R1-mirror sebelum view tuple + kolom view baru
v2_sec = rep(v2_sec, "CREATE OR REPLACE\n  DEFINER='<writer_v2>'@'<writer_host>' SQL SECURITY DEFINER\n  VIEW `<schema_v2>`.qris_notify_tuple_status AS",
    "-- Audit102 integrasi cermin R1: hash tuple kanonis penuh\n"
    "-- boundary DEFINER qris (fungsi cermin WG, tabel\n"
    "-- qris_release_operations); EXECUTE hanya writer.\n"
    + funcs_v2 +
    "CREATE OR REPLACE\n  DEFINER='<writer_v2>'@'<writer_host>' SQL SECURITY DEFINER\n  VIEW `<schema_v2>`.qris_notify_tuple_status AS",
    label="v2 funcs")
v2_sec = rep(v2_sec, """         JSON_UNQUOTE(JSON_EXTRACT(result_json,
           '$.settlement.idtrx')) AS settlement_idtrx
    FROM `<schema_v2>`.qris_release_operations;""",
"""         JSON_UNQUOTE(JSON_EXTRACT(result_json,
           '$.settlement.idtrx')) AS settlement_idtrx,
         `<schema_v2>`.qris_notify_tuple_recomputed_sha256(
           operation_key_hash) AS tuple_recomputed_sha256,
         JSON_TYPE(JSON_EXTRACT(result_json, '$.settlement'))
           AS settlement_type,
         JSON_TYPE(JSON_EXTRACT(result_json,
           '$.settlement.idtrx')) AS settlement_idtrx_type,
         JSON_LENGTH(JSON_EXTRACT(result_json, '$.settlement'))
           AS settlement_key_count
    FROM `<schema_v2>`.qris_release_operations;""", label="v2 view cols")
v2_sec = rep(v2_sec, """GRANT INSERT (digits, account, provider, log_id, target_id)
  ON `<schema_v2>`.qris_evidence_watch
  TO 'qris_notify_v2'@'<host>';
""", PROC_V2, label="v2 proc")

header = """-- Audit102 integrasi final: delta principal terpaku
-- R1 (hash tuple kanonis penuh WG + cermin v2) + R2
-- (kontrak watch tervalidasi, TANPA grant INSERT watch
-- langsung) + paritas v2 duplicate-ACK. Basis audit101
-- principal-delta 6322cb9c; WG dari R1 78385aa1, v2 dari
-- principal-delta-v2 11672dd0 + fungsi cermin R1.
-- USULAN iso/staging saja; BELUM dijalankan staging live/
-- produksi. Provisi = keputusan owner + gerbang terpisah.
-- Kopling kode: paylist_match/qris_match audit102 wajib
-- satu jendela dengan delta ini (kode baru tanpa delta =
-- 500 park fail-closed; delta tanpa kode = celah lama).
-- Bila staging sudah terpasang delta audit101 (grant
-- INSERT watch ada), jalankan validated-watch-contract.sql
-- (REVOKE + prosedur) sebagai pengganti bagian prosedur
-- di sini; jangan beri INSERT watch mentah baru.
-- Revoke raw-key v2 terpisah: revoke-rawkey-v2.sql, hanya
-- sesudah kode+view+prosedur hijau composed.
-- Definer fungsi/view/prosedur = writer otoritas (bukan
-- notify/web/root produksi), wajib SELECT tabel dasar +
-- EXECUTE rutinnya sendiri. Binlog: periksa privilege
-- pembuatan fungsi NOT DETERMINISTIC preflight.
-- result_json utf8mb4 wajib diverifikasi saat provisi;
-- emoji aktor/bukti di MariaDB 10.5 park fail-closed.
"""
DEFINER_WG = """-- Akun DEFINER terpisah dari writer authority: grant
-- EXECUTE rutin ke writer melanggar whitelist DML-scoped
-- authority (terbukti composed run1 BLOCK_PIN_MISMATCH),
-- jadi definer = akun minimal tersendiri (bukan login
-- aplikasi): SELECT tabel dasar view/fungsi, SELECT kolom
-- log prosedur, INSERT kolom watch prosedur, EXECUTE
-- rutinnya sendiri (di bawah). Tanpa UPDATE/DELETE/DDL.
GRANT SELECT ON `<schema_wg>`.paylist_manual_operations
  TO '<definer_wg>'@'<definer_host>';
GRANT SELECT ON `<schema_wg>`.paylist_evidence_bindings
  TO '<definer_wg>'@'<definer_host>';
GRANT SELECT ON `<schema_wg>`.paylist_manual_releases
  TO '<definer_wg>'@'<definer_host>';
GRANT SELECT ON `<schema_wg>`.paylist_evidence_watch
  TO '<definer_wg>'@'<definer_host>';
GRANT SELECT ON `<schema_wg>`.paylist_receipt_claims
  TO '<definer_wg>'@'<definer_host>';
GRANT SELECT (id, receipt_ref, applied_at)
  ON `<schema_wg>`.paylist_log
  TO '<definer_wg>'@'<definer_host>';
GRANT INSERT (digits, account, provider, log_id, target_id)
  ON `<schema_wg>`.paylist_evidence_watch
  TO '<definer_wg>'@'<definer_host>';
"""
DEFINER_V2 = (DEFINER_WG.replace("<schema_wg>", "<schema_v2>")
    .replace("<definer_wg>", "<definer_v2>")
    .replace("paylist_manual_operations", "qris_release_operations")
    .replace("paylist_evidence_bindings", "qris_evidence_bindings")
    .replace("paylist_manual_releases", "qris_manual_releases")
    .replace("paylist_evidence_watch", "qris_evidence_watch")
    .replace("paylist_receipt_claims", "qris_receipt_claims")
    .replace("paylist_log", "qris_notif_log"))
delta = (header + "\n-- === Warganet ===\n" + DEFINER_WG + wg_sec.rstrip()
         + "\n\n-- === v2New ===\n" + DEFINER_V2 + v2_sec.rstrip() + "\n")
delta = (delta.replace("<writer_wg>", "<definer_wg>")
    .replace("<writer_v2>", "<definer_v2>")
    .replace("<writer_host>", "<definer_host>")
    .replace("writer DEFINER", "akun DEFINER terpisah")
    .replace("DEFINER wajib writer otoritas", "DEFINER akun minimal terpisah"))
assert "<writer_" not in delta
# Collation: DB general_ci + kolom operation_key_hash
# uca1400 -> illegal mix di WHERE param (exception
# tertelan handler = recomputed NULL, terbukti repro
# minimal + composed). Param ascii + banding BINARY.
delta = rep(delta, "    p_key CHAR(64))", "    p_key CHAR(64) CHARSET ascii)", n=2, label="pkey charset")
delta = rep(delta, "WHERE operation_key_hash = p_key LIMIT 1;",
            "WHERE BINARY operation_key_hash = BINARY p_key LIMIT 1;", n=2, label="pkey binary")
delta = rep(delta, "IN p_digits VARCHAR(32), IN p_log_id BIGINT)",
            "IN p_digits VARCHAR(32) CHARSET ascii, IN p_log_id BIGINT)", n=2, label="pdigits charset")
delta = rep(delta, "AND receipt_ref = CONCAT('shopee:', p_digits)",
            "AND BINARY receipt_ref = BINARY CONCAT('shopee:', p_digits)", n=2, label="receipt binary")
(CAND / "principal-delta.sql").write_text(delta)
# revoke + contract migrasi (account v2 terkonfirmasi kode)
shutil.copy(V2 / "revoke-rawkey-v2.sql", CAND / "revoke-rawkey-v2.sql")
contract = (R2 / "validated-watch-contract.sql").read_text()
contract = rep(contract, "'<account_v2>'", "'netter-shopeepay'", label="contract acct")
contract = rep(contract, """-- <account_v2> WAJIB dikonfirmasi dari kode/skema v2 aktual
-- sebelum provisi (matcher v2 tidak ada di tree audit101;
-- iso memakai 'v2new' sintetik, bukan bukti nilai live).""",
"""-- Account v2 terkonfirmasi audit102 integrasi dari kode
-- aktual qris_evidence_account() = 'netter-shopeepay'
-- (iso R2 memakai 'v2new' sintetik; nilai itu BUKAN live).
-- Verifikasi ulang SHOW GRANTS + account watch existing
-- saat preflight staging sebelum REVOKE.""", label="contract note")
contract = (contract.replace("<writer_wg>", "<definer_wg>")
    .replace("<writer_v2>", "<definer_v2>")
    .replace("<writer_host>", "<definer_host>"))
contract += """
-- Audit102 integrasi: definer WAJIB akun minimal terpisah
-- dari writer authority (EXECUTE ke writer melanggar
-- whitelist DML-scoped authority, BLOCK terbukti composed).
-- Grant definer persis: SELECT (id,receipt_ref,applied_at)
-- log + INSERT kolom watch + EXECUTE prosedurnya sendiri
-- (+ SELECT tabel dasar view/fungsi bila delta terintegrasi
-- yang dipakai; lihat principal-delta.sql). Tanpa
-- UPDATE/DELETE/DDL/grant lebar.
"""
(CAND / "validated-watch-contract.sql").write_text(contract)
# hashes-final.txt baru
lines = []
for p in sorted(CAND.rglob("*")):
    if p.is_file() and p.name != "hashes-final.txt":
        lines.append(f"{hashlib.sha256(p.read_bytes()).hexdigest()}  ./{p.relative_to(CAND)}")
(CAND / "hashes-final.txt").write_text("\n".join(lines) + "\n")
print("\n".join(lines))
print("delta sha256", hashlib.sha256(delta.encode()).hexdigest())
