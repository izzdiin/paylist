#!/usr/bin/env python3
"""Audit89-A: patch release_authority audit88 (ab573364...) agar mode
exception mysqli ditegakkan LOKAL di jalur release.

Bootstrap aplikasi boleh menyetel MYSQLI_REPORT_OFF; jalur otoritas
(billing_conn/run/check_only/handoff_close/commit) masuk mode
REPORT_ERROR|REPORT_STRICT selama operasinya lalu memulihkan mode
pemanggil persis (tanpa efek samping global). Ini memulihkan fallback
transaction_read_only -> tx_read_only MariaDB lama yang bergantung
exception (temuan audit88 run4 / re-audit 7830060742 butir 3).
"""
import pathlib
import sys

BASE = pathlib.Path(__file__).resolve().parent
TARGETS = [BASE / "final/bayarQR/release_authority.php",
           BASE / "final/paylist/release_authority.php"]

HELPER = '''
// Audit89: mode exception mysqli LOKAL jalur release. Bootstrap
// aplikasi boleh REPORT_OFF; tanpa exception fallback
// transaction_read_only -> tx_read_only (MariaDB lama) tidak jalan
// dan koneksi RO/writer BLOCK fail-closed (audit88 run4). Jalur
// otoritas menegakkan REPORT_ERROR|REPORT_STRICT hanya selama
// operasinya, lalu memulihkan report_mode pemanggil persis.
function paylist_release_authority_mysqli_strict_enter() {
    $driver = new mysqli_driver();
    $prev = (int)$driver->report_mode;
    $strict = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;
    if ($prev !== $strict) mysqli_report($strict);
    return $prev;
}
function paylist_release_authority_mysqli_mode_restore($prev) {
    $driver = new mysqli_driver();
    if ((int)$driver->report_mode !== (int)$prev) {
        mysqli_report((int)$prev);
    }
}
function paylist_release_authority_with_strict_mysqli(callable $fn) {
    $prev = paylist_release_authority_mysqli_strict_enter();
    try {
        return $fn();
    } finally {
        paylist_release_authority_mysqli_mode_restore($prev);
    }
}
'''

# (lama, baru, jumlah wajib)
REPLACEMENTS = [
    ("class PaylistCommitUnknownException extends RuntimeException {}\n",
     "class PaylistCommitUnknownException extends RuntimeException {}\n" + HELPER, 1),
    ("function paylist_release_authority_billing_conn(array $cfg, $billing, $kind) {",
     "function paylist_release_authority_billing_conn(array $cfg, $billing, $kind) {\n"
     "    return paylist_release_authority_with_strict_mysqli(\n"
     "        function () use ($cfg, $billing, $kind) {\n"
     "            return paylist_release_authority_billing_conn_inner($cfg, $billing, $kind);\n"
     "        });\n"
     "}\n"
     "function paylist_release_authority_billing_conn_inner(array $cfg, $billing, $kind) {", 1),
    ("function paylist_release_authority_commit(mysqli $db) {",
     "function paylist_release_authority_commit(mysqli $db) {\n"
     "    return paylist_release_authority_with_strict_mysqli(\n"
     "        function () use ($db) {\n"
     "            return paylist_release_authority_commit_inner($db);\n"
     "        });\n"
     "}\n"
     "function paylist_release_authority_commit_inner(mysqli $db) {", 1),
    ("function paylist_release_authority_run(mysqli $db, array $ctx, callable $inner) {",
     "function paylist_release_authority_run(mysqli $db, array $ctx, callable $inner) {\n"
     "    return paylist_release_authority_with_strict_mysqli(\n"
     "        function () use ($db, $ctx, $inner) {\n"
     "            return paylist_release_authority_run_inner($db, $ctx, $inner);\n"
     "        });\n"
     "}\n"
     "function paylist_release_authority_run_inner(mysqli $db, array $ctx, callable $inner) {", 1),
    ("function paylist_release_authority_check_only(mysqli $db, array $ctx) {",
     "function paylist_release_authority_check_only(mysqli $db, array $ctx) {\n"
     "    return paylist_release_authority_with_strict_mysqli(\n"
     "        function () use ($db, $ctx) {\n"
     "            return paylist_release_authority_check_only_inner($db, $ctx);\n"
     "        });\n"
     "}\n"
     "function paylist_release_authority_check_only_inner(mysqli $db, array $ctx) {", 1),
    ("function paylist_release_handoff_close(mysqli $db, $logId, $actor, $evidenceRef, $provider, $paidAt, $originBilling = '') {",
     "function paylist_release_handoff_close(mysqli $db, $logId, $actor, $evidenceRef, $provider, $paidAt, $originBilling = '') {\n"
     "    return paylist_release_authority_with_strict_mysqli(\n"
     "        function () use ($db, $logId, $actor, $evidenceRef, $provider, $paidAt, $originBilling) {\n"
     "            return paylist_release_handoff_close_inner($db, $logId, $actor,\n"
     "                $evidenceRef, $provider, $paidAt, $originBilling);\n"
     "        });\n"
     "}\n"
     "function paylist_release_handoff_close_inner(mysqli $db, $logId, $actor, $evidenceRef, $provider, $paidAt, $originBilling = '') {", 1),
    ("// Audit88 paritas bayarQR staging (port audit87 terintegrasi,",
     "// Audit89-A staging iso: mode exception mysqli lokal jalur\n"
     "// release (bootstrap REPORT_OFF tidak mematahkan fallback\n"
     "// tx_read_only; mode pemanggil dipulihkan). Basis audit88\n"
     "// paritas bayarQR staging (port audit87 terintegrasi,", 1),
]

for target in TARGETS:
    text = target.read_text()
    if "paylist_release_authority_with_strict_mysqli" in text:
        print(f"SUDAH TERPATCH {target}")
        continue
    for old, new, want in REPLACEMENTS:
        got = text.count(old)
        if got != want:
            print(f"GAGAL {target}: pola {old[:60]!r} ketemu {got} wajib {want}")
            sys.exit(1)
        text = text.replace(old, new)
    target.write_text(text)
    print(f"terpatch {target}")
print("OK")

# --- Audit89-A temuan uji gabungan: graft tuple qris audit88 belum
# lengkap. qris_release_tuple_settle() terdefinisi tapi tidak pernah
# dipanggil, ikatan pelepasan manual tidak pernah dikonsumsi, dan
# apply_note tuple tertimpa catatan generik, sehingga operasi tuple
# v2 tetap 'bound', applied_check/retry idempoten gagal, dan closure
# origin warganet -> tujuan v2 mustahil terbukti. Bentuk idtrx juga
# tidak konsisten: validator tuple mengharapkan PRO- sedangkan
# dest_applied_ok otoritas mengharapkan idtrx ledger INV-.
# Perbaikan hanya jalur operator (evidence key terisi); jalur
# otomatis notify tidak berubah.
qm = pathlib.Path('final/bayarQR/qris_match.php')
t = qm.read_text()
old = """    $settlement = is_array($doc['settlement'] ?? null) ? $doc['settlement'] : null;"""
new = """    $settlement = is_array($doc['settlement'] ?? null) ? $doc['settlement'] : null;
    // Audit89: idtrx tuple/ikatan = idtrx ledger INV-, sama dengan
    // dest_applied_ok otoritas release (bukan idtrx proforma PRO-).
    $ledgerIdtrx89 = str_replace('PRO-', 'INV-', (string)$pay['idtrx']);"""
assert old in t and 'ledgerIdtrx89' not in t
t = t.replace(old, new, 1)
t = t.replace("|| (string)($rel['idtrx'] ?? '') !== (string)$pay['idtrx']",
              "|| (string)($rel['idtrx'] ?? '') !== $ledgerIdtrx89")
t = t.replace("|| (string)($op['idtrx'] ?? '') !== (string)$pay['idtrx']",
              "|| (string)($op['idtrx'] ?? '') !== $ledgerIdtrx89")
t = t.replace("|| !$settlement || (string)($settlement['idtrx'] ?? '') !== (string)$pay['idtrx']",
              "|| !$settlement || (string)($settlement['idtrx'] ?? '') !== $ledgerIdtrx89")
qm.write_text(t)

qa = pathlib.Path('final/bayarQR/qris_apply.php')
t = qa.read_text()
old = """        $res['steps'][] = 'klaim per-event terklaim untuk log ini';"""
new = """        $res['steps'][] = 'klaim per-event terklaim untuk log ini';

        // Audit89: jalur operator wajib mengonsumsi ikatan
        // pelepasan + memvalidasi tuple durabel fase 'applying' di
        // transaksi settlement ini (mirror paylist_apply audit84
        // C3). Tanpa ini operasi tuple tetap 'bound' sesudah
        // kredit: retry idempoten dan closure lintas-host gagal
        // terbukti. Jalur otomatis (tanpa evidence key) tidak
        // menyentuh tuple.
        $tuple89 = null;
        if ($spentReleaseEvidenceKey !== null && (string)$spentReleaseEvidenceKey !== '') {
            if (!function_exists('qris_release_tuple_validate')) {
                require_once __DIR__ . '/qris_match.php';
            }
            $idtrxInv89 = str_replace('PRO-', 'INV-', (string)$profSegar['idtrx']);
            $updC89 = $db->prepare("UPDATE qris_manual_releases SET consumed_at = NOW(), idtrx = ? WHERE log_id = ? AND payment_id = ? AND consumed_at IS NULL");
            $updC89->bind_param('sii', $idtrxInv89, $logId, $segarProforma);
            $updC89->execute();
            $consumed89 = $updC89->affected_rows === 1;
            $updC89->close();
            if (!$consumed89) {
                $rel89 = qris_manual_release_row($db, $logId);
                if (!$rel89 || $rel89['consumed_at'] === null
                    || (string)($rel89['idtrx'] ?? '') !== $idtrxInv89) {
                    throw new RuntimeException('klaim spent: ikatan pelepasan manual tidak dapat dikonsumsi untuk ledger ini — pelunasan ditahan');
                }
            }
            [$tupleOk89, $tupleNote89, $tuple89] = qris_release_tuple_validate($db, $logId,
                ['payment_id' => $segarProforma, 'target' => (string)$segarPelanggan,
                 'amount' => $segarAmount], 'applying', true);
            if (!$tupleOk89) {
                throw new RuntimeException('klaim spent: ' . $tupleNote89);
            }
            $res['steps'][] = 'tuple pelepasan operator tervalidasi (applying), ikatan terkonsumsi';
        }"""
assert old in t and 'tuple89' not in t
t = t.replace(old, new, 1)
old = """        $note = mb_substr('ok: proforma ' . $proformaId . ' PAID; pemasukan ' . $idtrxInv, 0, 255);
        $updL = $db->prepare("UPDATE qris_notif_log SET applied_at = NOW(), apply_note = ? WHERE id = ?");
        $updL->bind_param('si', $note, $logId);
        $updL->execute();
        $updL->close();"""
new = """        // Audit89: catatan tuple dipertahankan persis melewati
        // settlement jalur operator; tuple settled dalam transaksi
        // yang sama dengan kredit/outbox/applied (mirror
        // paylist_apply). Jalur otomatis memakai catatan generik.
        $note = $tuple89 !== null
            ? qris_release_tuple_note_from($tuple89)
            : mb_substr('ok: proforma ' . $proformaId . ' PAID; pemasukan ' . $idtrxInv, 0, 255);
        $updL = $db->prepare("UPDATE qris_notif_log SET applied_at = NOW(), apply_note = ? WHERE id = ? AND applied_at IS NULL AND match_status = 'matched' AND matched_id_proforma = ? AND matched_id_pelanggan = ?");
        $updL->bind_param('siii', $note, $logId, $proformaId, $idPelanggan);
        $updL->execute();
        $appliedRows89 = $updL->affected_rows;
        $updL->close();
        if ($appliedRows89 !== 1) {
            throw new RuntimeException('penanda applied kalah konkuren — pelunasan dibatalkan');
        }
        if ($tuple89 !== null) {
            qris_release_tuple_settle($db, $tuple89, $idtrxInv);
            $res['steps'][] = 'tuple pelepasan operator settled atomik';
        }"""
assert old in t
t = t.replace(old, new, 1)
qa.write_text(t)
print('qris tuple graft audit89 diterapkan')
