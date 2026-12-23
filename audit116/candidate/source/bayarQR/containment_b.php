<?php
// Audit88 paritas bayarQR staging (port audit87 terintegrasi,
// dialek qris_notif_log/proforma). Produksi tidak disentuh;
// release tetap disabled tanpa config otoritas terprovisi.
// Containment B produksi warganet (Audit62, keputusan owner
// PR #8 7724819196): SEMUA rematch dikarantina, nol kredit otomatis.
// Gate hardcoded aktif di kode (bukan env) agar terbukti sama di
// SAPI web dan CLI; env yang tidak sampai ke web tidak bisa
// mematikan/menghidupkannya diam-diam. Notify event pertama dan
// callback provider TIDAK diubah (residual first-delivery terbuka).
// Pelepasan hanya manual per event berbukti independen lewat
// containment_release.php (CLI saja). SLA operator: antrean
// karantina ditinjau dan event sah berbukti lengkap dilepas
// <= 24 jam. Rollback: pause/manual — JANGAN buka ulang rematch
// rentan; bila gate bermasalah, tahan pelepasan dan eskalasi owner,
// jangan kembalikan perilaku rematch otomatis audit55.

date_default_timezone_set('Asia/Jakarta');

if (!defined('PAYLIST_CONTAINMENT_B_ACTIVE')) {
    define('PAYLIST_CONTAINMENT_B_ACTIVE', true);
}
require_once __DIR__ . '/disburse_guard.php'; // Audit81: helper audit80 satu rumah
require_once __DIR__ . '/first_delivery_guard.php'; // Audit82: karantina first-delivery fail-closed
require_once __DIR__ . '/qris_match.php'; // Audit83 B1: ikatan bukti/tuple yang sama dengan jalur web
require_once __DIR__ . '/release_authority.php'; // Audit85: satu otoritas release eksklusif (pin DB+lock+audit fsync)


function qris_containment_b_note($trigger) {
    $trigger = preg_replace('/[^A-Za-z0-9._-]/', '-', (string)$trigger);
    return 'containment B: rematch otomatis dikarantina (pemicu '
        . substr($trigger, 0, 64)
        . ') — pelepasan manual berbukti independen saja, SLA review <=24 jam';
}

// Karantina satu log: status tersimpan dipertahankan (logged tetap
// logged, matched belum diterapkan tetap matched), sebab tercatat
// di apply_note, nol kredit. Mengembalikan true bila baris ditandai.
function qris_containment_b_quarantine(mysqli $db, $logId, $trigger) {
    // Audit84 C1: karantina containment tidak pernah menimpa
    // catatan tuple release / keputusan karantina durabel, tidak
    // me-rebind/melepas ikatan, dan hanya transisi CAS atas
    // snapshot status+ikatan+catatan persis + baca-ulang persis.
    // Baris yang sudah keputusan karantina durabel (first-delivery/
    // route-hold/containment) dipertahankan apa adanya = true.
    // Baris terikat tuple operator = false (bukan karantina biasa;
    // release tuple yang menentukan), catatan utuh persis.
    $note = qris_containment_b_note($trigger);
    $logId = (int)$logId;
    try {
        $sel = $db->prepare("SELECT match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id, apply_note FROM qris_notif_log WHERE id = ?");
        if ($sel === false) return false;
        $sel->bind_param('i', $logId);
        if (!$sel->execute()) { $sel->close(); return false; }
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$row || $row['applied_at'] !== null
            || !in_array((string)$row['match_status'], ['logged', 'matched', 'ambiguous'], true)) {
            return false;
        }
        $oldNote = (string)($row['apply_note'] ?? '');
        if (paylist_fd_is_operator_bind_note($oldNote)) return false;
        if (paylist_fd_is_quarantine_note($oldNote)
            || strpos($oldNote, 'containment B:') === 0) {
            return true;
        }
        $stmt = $db->prepare(
            "UPDATE qris_notif_log SET apply_note = ? WHERE id = ? "
            . "AND applied_at IS NULL AND match_status = ? "
            . "AND matched_id_proforma <=> ? AND matched_id_pelanggan <=> ? "
            . "AND spent_of_log_id <=> ? AND apply_note <=> ? "
            . "AND " . paylist_fd_protected_note_sql()
        );
        if ($stmt === false) return false;
        $status = (string)$row['match_status'];
        $mpf = isset($row['matched_id_proforma']) && $row['matched_id_proforma'] !== null
            ? (int)$row['matched_id_proforma'] : null;
        $mid = $row['matched_id_pelanggan'] ?? null;
        $spent = isset($row['spent_of_log_id']) && $row['spent_of_log_id'] !== null
            ? (int)$row['spent_of_log_id'] : null;
        $oldNoteVal = $row['apply_note'] ?? null;
        $stmt->bind_param('sisissis', $note, $logId, $status, $mpf, $mid, $spent, $oldNoteVal);
        if (!$stmt->execute()) { $stmt->close(); return false; }
        $n = $stmt->affected_rows;
        $stmt->close();
        if ($n !== 1) return false;
        $sel = $db->prepare("SELECT match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id, apply_note FROM qris_notif_log WHERE id = ?");
        if ($sel === false) return false;
        $sel->bind_param('i', $logId);
        if (!$sel->execute()) { $sel->close(); return false; }
        $fresh = $sel->get_result()->fetch_assoc();
        $sel->close();
    } catch (Throwable $e) { return false; }
    return $fresh && (string)$fresh['match_status'] === $status
        && $fresh['applied_at'] === null
        && (($fresh['matched_id_proforma'] === null && $mpf === null)
            || (int)($fresh['matched_id_proforma'] ?? 0) === (int)$mpf)
        && ($fresh['matched_id_pelanggan'] ?? null) === $mid
        && (($fresh['spent_of_log_id'] === null && $spent === null)
            || (int)($fresh['spent_of_log_id'] ?? 0) === (int)$spent)
        && (string)($fresh['apply_note'] ?? '') === $note;
}

// Pelepasan manual berbukti, tepat sekali. Audit83 B1/B2/B3:
// tuple wajib lengkap dan terikat atomik — aktor bernama,
// provider bukti eksplisit (shopeepay/gopay/lainnya), referensi
// bukti ternormalisasi unik lintas semua jalur release dalam
// cakupan akun/billing ini (qris_evidence_bindings +
// qris_manual_releases, sama seperti jalur web), paid_at
// valid, target = id_pelanggan payment tujuan, nominal log
// persis nominal harapan payment (tagihan+fee+kode), payment
// UNPAID/PENDING/EXPIRED berkode. Ikatan bukti + ikatan
// pelepasan + transisi matched + catatan tuple commit SATU
// transaksi; kredit lewat klaim atomik qris_apply_payment
// (konsumsi ikatan + pemasukan satu transaksi). Retry tuple
// sama persis sesudah kegagalan apply / response-loss /
// unknown-commit = idempoten tepat sekali; bukti yang sama
// untuk log/invoice lain, tuple berbeda, bukti kosong/invalid,
// provider kosong/invalid = ditolak nol kredit. Kredit manual
// yang sudah ada untuk invoice eligible ini (residual Dudin)
// = ditolak sampai direkonsiliasi (audit83 B2).
// Audit85: pelepasan CLI hanya lewat satu otoritas eksklusif
// release_authority.php (lock serialisasi check-through-commit
// lintas DB, pin identitas DB config tetap, aktor terdaftar
// bertugas, audit JSONL tetap fsync sebelum kredit).
// Parameter caller-supplied --cross-db/--cross-audit-log
// audit84 DITOLAK; tanpa config otoritas release disabled.
function qris_containment_b_release(mysqli $db, $logId, $paymentId, $actor, $evidenceRef, $paidAt, $targetIdPelanggan, $provider = '', $crossDb = '', $crossAuditLog = '', $merchantAccount = '', $merchantEvidenceRef = '') {
    $out = array('ok' => false, 'applied' => false, 'note' => '');
    $logId = (int)$logId;
    $paymentId = (int)$paymentId;
    $actor = mb_substr(trim((string)$actor), 0, 64);
    $evidenceRef = trim((string)$evidenceRef);
    $paidAt = trim((string)$paidAt);
    $targetIdPelanggan = trim((string)$targetIdPelanggan);
    if ($logId <= 0 || $paymentId <= 0 || $targetIdPelanggan === '') {
        $out['note'] = 'log/payment/target wajib lengkap — pelepasan ditolak';
        return $out;
    }
    [$provider, $evKey84, $err84] = qris_release_validate_input($actor, $evidenceRef, $provider, $paidAt);
    if ($err84 !== null) { $out['note'] = $err84 . ' — pelepasan containment ditolak'; return $out; }
    if (trim((string)$crossDb) !== '' || trim((string)$crossAuditLog) !== '') {
        $out['note'] = 'parameter caller-supplied cross-db/cross-audit-log ditolak — pin DB + path audit hanya dari config tetap otoritas release (audit85)';
        $out['authority_decision'] = 'BLOCK_CALLER_SUPPLIED';
        return $out;
    }
    if (!paylist_release_authority_active()) {
        return paylist_release_authority_run($db, [
            'actor' => $actor, 'evidence' => $evidenceRef,
            'provider' => $provider, 'paid_at' => $paidAt,
            'log_id' => $logId, 'payment_id' => $paymentId,
            'target' => $targetIdPelanggan,
            // Audit91: destination eksplisit billing tree ini +
            // dialek callback; entry otoritas adalah eksekutor
            // terpin, writer tujuan scoped dibuka otoritas.
            'destination_billing' => 'v2new',
            'merchant_account' => trim((string)$merchantAccount),
            'merchant_evidence_ref' => trim((string)$merchantEvidenceRef),
            'callback_dialect' => 'qris',
            'action' => 'containment', 'result_base' => $out,
        ], function ($destConn) use ($logId, $paymentId, $actor, $evidenceRef, $paidAt, $targetIdPelanggan, $provider) {
            return qris_containment_b_release($destConn, $logId, $paymentId, $actor,
                $evidenceRef, $paidAt, $targetIdPelanggan, $provider);
        });
    }
    $db->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
    $db->begin_transaction();
    try {
        c2_fence_check_commit();
        $stmt = $db->prepare("SELECT id, amount, match_status, applied_at, raw_title, raw_text, apply_note, matched_id_pelanggan, matched_id_proforma, spent_of_log_id FROM qris_notif_log WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $logId);
        $stmt->execute();
        $log = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$log) { $db->rollback(); $out['note'] = 'log tidak ditemukan'; return $out; }
        if (!empty($log['applied_at'])) {
            // Audit84 C3: identitas target wajib persis sebelum ok
            // idempoten; tuple settled + ledger tepat satu.
            [$aOk, $aNote] = qris_release_applied_check($db, $log, $paymentId, $actor, $provider, $evKey84, $paidAt, $targetIdPelanggan);
            $db->rollback();
            $out['ok'] = $aOk; $out['applied'] = $aOk; $out['note'] = $aNote;
            return $out;
        }
        if (qris_is_disbursement_notification($log['raw_title'] ?? '', $log['raw_text'] ?? '')) {
            $db->rollback();
            $out['note'] = 'notifikasi pencairan dana (non-pembayaran) — pelepasan ditolak (audit80)';
            return $out;
        }
        if (!in_array((string)$log['match_status'], array('logged', 'matched', 'ambiguous'), true)) {
            $db->rollback();
            $out['note'] = 'status log tidak bisa dilepas: ' . $log['match_status'];
            return $out;
        }
        if (!empty($log['spent_of_log_id'])) {
            $db->rollback();
            $out['note'] = 'baris spent — gunakan resolve tertaut, bukan pelepasan containment';
            return $out;
        }
        $stmt = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit AS waktu FROM proforma WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $paymentId);
        $stmt->execute();
        $pay = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$pay) { $db->rollback(); $out['note'] = 'payment tujuan tidak ditemukan'; return $out; }
        if ((string)$pay['id_pelanggan'] !== $targetIdPelanggan) {
            $db->rollback();
            $out['note'] = 'identitas target tidak cocok payment tujuan — ditolak';
            return $out;
        }
        // Audit85: cek receipt kedua DB pin config + audit fsync
        // sudah dilakukan otoritas release DI BAWAH lock yang
        // sama sebelum inner ini jalan (check-through-commit);
        // tidak ada cek caller-supplied di sini.
        // Audit84 C1: transisi bersama yang sama dengan jalur web
        // (no-rebind + tuple atomik + already-paid snapshot).
        [$rOk, $rNote] = qris_release_reserve_common($db, $log, $pay, 'containment', $actor, $evidenceRef, $provider, $evKey84, $paidAt);
        if (!$rOk) { $db->rollback(); $out['note'] = $rNote; return $out; }
        c2_fence_check_commit();
        paylist_release_authority_commit($db);
    } catch (PaylistCommitUnknownException $e) {
        // Audit86: ack commit hilang = UNKNOWN applied=null,
        // tidak mengklaim nol kredit; otoritas merekonsiliasi
        // tuple persis, retry tuple identik saja.
        $out['ok'] = false; $out['applied'] = null;
        $out['commit_status'] = 'UNKNOWN';
        $out['authority_decision'] = 'UNKNOWN_COMMIT';
        $out['note'] = 'UNKNOWN commit pelepasan: ' . $e->getMessage();
        return $out;
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $ignored) {}
        $out['note'] = 'gagal mengikat pelepasan (rollback, nol kredit baru): ' . $e->getMessage();
        return $out;
    }
    [$applied, $applyNote] = qris_release_apply_with_reconcile($db, $logId, $paymentId, $actor, $provider, $evKey84, $paidAt, $targetIdPelanggan);
    $out['applied'] = $applied;
    $out['ok'] = $applied === true;
    if ($applied === null) {
        $out['commit_status'] = 'UNKNOWN';
        $out['authority_decision'] = 'UNKNOWN_COMMIT';
    }
    $out['note'] = $applyNote;
    return $out;
}
