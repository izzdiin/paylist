<?php
require_once __DIR__ . '/c2_fence.php';
require_once __DIR__ . '/effect_outbox.php';
require_once __DIR__ . '/disburse_guard.php'; // Audit81: helper audit80 satu rumah
require_once __DIR__ . '/first_delivery_guard.php'; // Audit82: karantina first-delivery fail-closed
// Pelunasan otomatis Paylist untuk warganet (Fase B).
//
// Meniru cabang TAGIHAN pada payment/status-handler.php (mesin pelunasan
// notifikasi Midtrans), dengan penyesuaian yang disengaja:
//  - Pemicunya baris paylist_log yang 'matched', bukan notifikasi Midtrans.
//  - Baris payment yang dilunasi adalah baris yang ditunjuk matcher
//    (berdasarkan nominal tagihan + fee 0,7% + kode unik), dan metode
//    dicatat sebagai 'qris' dengan tipe_payment pemasukan 'qris'.
//  - Penulisan DB (klaim payment + pelanggan + pemasukan + penanda log)
//    dibungkus SATU transaksi; status-handler asli tidak memakainya.
//  - Efek luar (WhatsApp + MikroTik) diantrikan ke paylist_effect_outbox
//    di dalam transaksi yang sama (D16); worker yang mengeksekusi.
//
// Gerbang rollout: selama PAYLIST_APPLY_TEST_ONLY true, hanya pelanggan
// dalam PAYLIST_APPLY_TEST_CUSTOMERS yang dilunasi. Aktivasi umum =
// ubah konstanta itu menjadi false.

define('PAYLIST_APPLY_TEST_ONLY', false);
define('PAYLIST_APPLY_TEST_CUSTOMERS', array(999999997));

// Audit39 P0 (audit 7648648274): deadlock 1213/lock-wait 1205
// (terbukti Audit38 saat baris kunci nominal pertama lahir
// bersamaan) tidak boleh menjadi pembayaran hilang. Apply diulang
// sebagai TRANSAKSI UTUH maks 3 percobaan dengan jeda+jitter;
// idempoten karena percobaan gagal rollback penuh dan penjaga
// klaim spent/payment/applied_at yang sama menilai ulang. Bila
// tetap gagal: baris ditahan durable+terlihat (match_status
// 'logged' + apply_note tertahan, masuk antrean Perlu Tindakan,
// tombol Re-match memulihkan) — tidak ada settlement/outbox.
// Audit56 D36: $operatorOverride hanya true dari jalur operator
// berbukti (resolve/force/manual-release); jalur otomatis
// (notify/rematch/duplikat) selalu false dan tunduk gerbang retensi.
// Audit83 B5: kunci baris log di dalam transaksi apply
// (sesudah kunci nominal klaim spent: urutan nominal -> log)
// dan verifikasi keadaan persis matched terikat payment ini
// + belum diterapkan. Rebind/downgrade/apply konkuren sejak
// baca pra-transaksi = throw -> rollback nol kredit; kunci
// dipegang sampai commit sehingga keadaan tidak berubah di
// tengah kredit. Mengembalikan baris terkunci.
function paylist_apply_lock_log_exact(mysqli $db, $logId, $payId, $expectedCustomer = null) {
    // Audit84 C1: pasangan ikatan wajib persis payment DAN target;
    // payment saja tidak cukup (target beda = rebind tersembunyi).
    $stmt = $db->prepare("SELECT amount, match_status, matched_id_pelanggan, matched_id_payment, applied_at, spent_of_log_id, apply_note FROM paylist_log WHERE id = ? FOR UPDATE");
    if ($stmt === false) throw new Exception('klaim spent: kunci log tidak dapat disiapkan — pelunasan ditahan fail-closed');
    $lid = (int)$logId;
    $stmt->bind_param('i', $lid);
    if (!$stmt->execute()) { $stmt->close(); throw new Exception('klaim spent: kunci log tidak terbaca — pelunasan ditahan fail-closed'); }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || (string)$row['match_status'] !== 'matched'
        || $row['applied_at'] !== null
        || (int)($row['matched_id_payment'] ?? 0) !== (int)$payId
        || ($row['matched_id_pelanggan'] ?? null) === null
        || (string)$row['matched_id_pelanggan'] === ''
        || ($expectedCustomer !== null && (string)$row['matched_id_pelanggan'] !== (string)$expectedCustomer)) {
        throw new Exception('klaim spent: keadaan log berubah konkuren (status/pasangan ikatan payment+target/applied_at) — pelunasan ditahan, periksa ulang');
    }
    return $row;
}
function paylist_apply_payment(mysqli $db, $logId, $operatorOverride = false) {
    $db->query("SET @paylist_writer_version = 2"); // Audit57 fenced rollback: writer generasi 2 (klaim/tombstone-aware)
    $percobaan = 0;
    while (true) {
        $percobaan++;
        $hasil = paylist_apply_payment_once($db, $logId, $operatorOverride);
        // Audit92: UNKNOWN commit ekonomi (applied=null) tidak
        // pernah di-retry sebagai deadlock/transaksi utuh —
        // ekonomi mungkin sudah commit; rekonsiliasi tuple
        // persis oleh otoritas/backup, bukan kredit kedua.
        if (array_key_exists('applied', $hasil) && $hasil['applied'] === null) {
            $hasil['attempts'] = $percobaan;
            return $hasil;
        }
        $note = (string)($hasil['note'] ?? '');
        $deadlock = !empty($hasil['applied']) === false
            && (strpos($note, 'deadlock-1213') !== false
                || strpos($note, 'deadlock-1205') !== false
                || strpos($note, 'deadlock-1020') !== false
                || stripos($note, 'Deadlock found') !== false
                || stripos($note, 'Lock wait timeout') !== false);
        if (!$deadlock) {
            $hasil['attempts'] = $percobaan;
            return $hasil;
        }
        if ($percobaan >= 3) {
            try {
                $noteHold = mb_substr('tertahan deadlock: ' . $percobaan
                    . ' percobaan apply gagal (1213/1205/1020), pembayaran TIDAK hilang — '
                    . 'tekan Re-match untuk memulihkan; ' . $note, 0, 255);
                $updHold = $db->prepare("UPDATE paylist_log SET match_status = 'logged', apply_note = ? WHERE id = ? AND applied_at IS NULL AND " . paylist_fd_protected_note_sql());
                $lidHold = (int)$logId;
                $updHold->bind_param('si', $noteHold, $lidHold);
                $updHold->execute();
                $updHold->close();
                $hasil['note'] = $noteHold;
            } catch (Throwable $ignored) { /* catatan best-effort; note asal tetap dikembalikan */ }
            $hasil['attempts'] = $percobaan;
            $hasil['held'] = true;
            return $hasil;
        }
        usleep((int)(50000 * $percobaan + random_int(0, 50000)));
    }
}
function paylist_apply_payment_once(mysqli $db, $logId, $operatorOverride = false) {
    $out = array('applied' => false, 'note' => '');

    $stmt = $db->prepare("SELECT matched_id_payment, matched_id_pelanggan, match_status, applied_at, receipt_ref, source_pkg, raw_title, raw_text, amount, notif_time, received_at, apply_note FROM paylist_log WHERE id = ?");
    $stmt->bind_param('i', $logId);
    $stmt->execute();
    $log = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$log) { $out['note'] = 'log tidak ditemukan'; return $out; }
    // Audit81: direct apply atas baris pencairan dana yang sudah
    // matched-tetapi-belum-diterapkan (mis. matched sebelum hotfix
    // audit80) ditolak nol kredit — saringan matcher/operator saja
    // tidak menutup panggilan apply langsung. Ikatan matched
    // dilepas + catatan pencairan, sama seperti guard matcher.
    if (empty($log['applied_at'])
        && paylist_is_disbursement_notification($log['raw_title'] ?? '', $log['raw_text'] ?? '')) {
        $noteDisb = 'notifikasi pencairan dana (non-pembayaran) — direct apply ditolak (audit81)';
        // Audit84 C1: pencairan tidak pernah melepas ikatan
        // tereservasi / menimpa catatan tuple; hanya baris benar-
        // benar tak terikat yang ditransisikan CAS snapshot.
        if (($log['matched_id_payment'] ?? null) === null
            && ($log['matched_id_pelanggan'] ?? null) === null
            && !paylist_fd_is_operator_bind_note($log['apply_note'] ?? '')) {
            $updDisb = $db->prepare("UPDATE paylist_log SET match_status = 'logged', apply_note = ? WHERE id = ? AND applied_at IS NULL AND matched_id_payment IS NULL AND matched_id_pelanggan IS NULL AND match_status = ? AND apply_note <=> ? AND " . paylist_fd_protected_note_sql());
            $lidDisb = (int)$logId;
            $statusDisb = (string)$log['match_status'];
            $oldNoteDisb = $log['apply_note'] ?? null;
            $updDisb->bind_param('siss', $noteDisb, $lidDisb, $statusDisb, $oldNoteDisb);
            $updDisb->execute();
            $updDisb->close();
        }
        $out['note'] = $noteDisb;
        $out['disbursement'] = true;
        return $out;
    }
    // Audit82 guard direct-apply: apply TANPA operatorOverride
    // (notify/rematch/duplikat/panggilan langsung atas baris
    // matched-tetapi-belum-diterapkan sisa kode lama) tidak
    // pernah mengkredit event QRIS tak terverifikasi — baris
    // dikarantina ambiguous terikat kandidat dan ditolak nol
    // kredit. Satu-satunya jalan kredit adalah pelepasan
    // manual operator berbukti provider independen, yang
    // memanggil apply dengan operatorOverride=true sesudah
    // ikatan bukti unik + nominal persis + aktor tercatat.
    if (!$operatorOverride && empty($log['applied_at'])) {
        $fdCand = !empty($log['matched_id_payment']) ? 1 : 0;
        // Release operator konkuren yang sudah mengikat baris
        // tidak diturunkan direct-apply basi; tolak saja.
        if (paylist_fd_is_operator_bind_note($log['apply_note'] ?? '')
            && !function_exists('paylist_release_tuple_validate')) {
            require_once __DIR__ . '/paylist_match.php';
        }
        $qOk = paylist_fd_is_operator_bind_note($log['apply_note'] ?? '')
            ? (function_exists('paylist_release_tuple_validate')
                ? paylist_release_tuple_validate($db, (int)$logId, null, 'reserved')[0]
                : false)
            : paylist_fd_quarantine($db, (int)$logId,
                $log['matched_id_pelanggan'] ?? null,
                $log['matched_id_payment'] ?? null, $fdCand, null, $log);
        $out['note'] = paylist_fd_note((int)($log['matched_id_payment'] ?? 0), $fdCand)
            . ' — direct apply ditolak (audit82)';
        $out['quarantined'] = true;
        $out['durable'] = $qOk;
        return $out;
    }
    if ($log['match_status'] !== 'matched' || empty($log['matched_id_payment'])) {
        $out['note'] = 'bukan matched tunggal'; return $out;
    }
    if (!empty($log['applied_at'])) { $out['note'] = 'sudah pernah diterapkan'; return $out; }

    $payId = (int)$log['matched_id_payment'];
    $stmt = $db->prepare("SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, nama_mitra, status FROM payment WHERE id = ?");
    $stmt->bind_param('i', $payId);
    $stmt->execute();
    $pay = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$pay) { $out['note'] = 'baris payment tidak ditemukan'; return $out; }
    $idPelanggan = $pay['id_pelanggan'];
    if (($log['matched_id_pelanggan'] ?? null) === null
        || (string)$log['matched_id_pelanggan'] !== (string)$idPelanggan) {
        $out['note'] = 'klaim spent: pasangan ikatan log tidak persis target payment — pelunasan ditahan fail-closed (audit84 C1)';
        return $out;
    }

    // G0: gerbang uji (satu-satunya gerbang yang dilepas saat aktivasi)
    if (PAYLIST_APPLY_TEST_ONLY && !in_array($idPelanggan, PAYLIST_APPLY_TEST_CUSTOMERS)) {
        $out['note'] = 'gerbang uji: pelanggan di luar daftar tes';
        return $out;
    }
    // Audit35-butir6 (x1a/x1b): lapisan klaim-resi WAJIB tersedia.
    // Sebelumnya, bila paylist_match.php belum dimuat pemanggil,
    // function_exists() di bawah bernilai false dan klaim atomik
    // dilewati DIAM-DIAM (fail-open): dua apply konkuren ber-resi
    // sama sama-sama lunas tanpa satu pun baris klaim (terbukti
    // staging: x1a 0/8, x1b 0/6). Pemanggil produksi (notify.php,
    // rematch) memang memuat match.php dulu, tapi apply tidak boleh
    // bergantung pada itu — muat sendiri seperti deV2 (qris_apply
    // require_once qris_match.php + tolak bila tetap hilang).
    // Bila berkas tetap tidak dapat dimuat, tolak tanpa efek.
    if (!function_exists('paylist_receipt_ref') || !function_exists('paylist_claim_receipt_ref') || !function_exists('paylist_claim_spent') || !function_exists('paylist_d36_row_eligible')) {
        require_once __DIR__ . '/paylist_match.php';
    }
    if (!function_exists('paylist_receipt_ref') || !function_exists('paylist_claim_receipt_ref') || !function_exists('paylist_claim_spent') || !function_exists('paylist_d36_row_eligible')) {
        $out['note'] = 'ditolak (lapisan klaim-resi tidak tersedia): fungsi klaim hilang, pelunasan ditahan, periksa manual';
        return $out;
    }
    // Referensi struk otoritatif baris ini (untuk klaim atomik di
    // dalam transaksi cabang terkait; audit 7309698701 P1).
    $refKlaim = $log['receipt_ref'] ?? null;
    if (($refKlaim === null || $refKlaim === '') && function_exists('paylist_receipt_ref')) {
        $refKlaim = paylist_receipt_ref((string)($log['source_pkg'] ?? ''), (string)($log['raw_title'] ?? ''), (string)($log['raw_text'] ?? ''));
    }
    if ($pay['layanan'] === 'TopUp-Saldo') {
        return paylist_apply_topup($db, $logId, $pay, $refKlaim, (int)($log['amount'] ?? 0), (string)($log['raw_title'] ?? ''), (string)($log['raw_text'] ?? ''), $operatorOverride, (string)($log['notif_time'] ?? ''), (string)($log['received_at'] ?? ''));
    }

    $idtrx = $pay['idtrx'];
    $namaPelanggan = $pay['nama_pelanggan'];
    $layanan = $pay['layanan'];
    $tagihan = $pay['tagihan'];
    $namaMitra = $pay['nama_mitra'];
    $tanggalBayar = date('Y-m-d H:i:s');

    // Audit54: masa aktif TIDAK dibaca pra-transaksi dari layanan basi;
    // dibaca di dalam transaksi dari layanan baris payment TERKUNCI
    // (lihat di bawah). Poin juga di dalam transaksi (Audit31-poin).
    $masaPppoe = 30;

    // ---- Transaksi DB tunggal ----
    // Audit42-A P1: READ COMMITTED hanya untuk transaksi ini
    // (SET TRANSACTION = transaksi berikut saja). Snapshot
    // REPEATABLE-READ yang terbuka sebelum kunci pelanggan membuat
    // baca ledger segar sesudah kunci itu melempar errno 1020 atas
    // baris manual yang baru commit; READ COMMITTED membaca
    // keadaan commit terbaru per pernyataan, sementara serialisasi
    // tetap dipegang kunci nominal -> pelanggan -> invoice.
    $db->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
    $db->begin_transaction();
    c2_fence_check_commit();
    try {
        // A37 P0: klaim spent durable ATOMIK di dalam transaksi apply
        // (baris kunci nominal FOR UPDATE + klaim unik + konsumsi
        // pelepasan manual). Dua log berbeda bernominal sama yang
        // bersamaan matched ke dua invoice: tepat satu yang commit;
        // yang lain rollback tanpa efek dan tercatat di apply_note.
        [$spentOk, $spentErr] = paylist_claim_spent($db, $logId, (int)($log['amount'] ?? 0), $refKlaim, $payId, $idtrx, (string)($log['raw_title'] ?? ''), (string)($log['raw_text'] ?? ''));
        if (!$spentOk) { throw new Exception($spentErr); }
        // Audit56: klaim per-event durable atomik di transaksi yang sama.
        if (!function_exists('paylist_claim_event')) {
            require_once __DIR__ . '/paylist_match.php';
        }
        if (!function_exists('paylist_claim_event')) {
            throw new Exception('klaim per-event: lapisan klaim per-event tidak tersedia — pelunasan ditahan, periksa manual');
        }
        try {
            [$evOk, $evErr] = paylist_claim_event($db, $logId, (int)($log['amount'] ?? 0), (string)($log['raw_title'] ?? ''), (string)($log['raw_text'] ?? ''), (string)($log['notif_time'] ?? ''), $refKlaim, $payId);
        } catch (Throwable $e) {
            $evOk = false;
            $evErr = 'klaim per-event tidak dapat ditanam (' . get_class($e) . ') — pelunasan ditahan fail-closed';
        }
        if (!$evOk) { throw new Exception($evErr); }
        $lockedLog84 = paylist_apply_lock_log_exact($db, $logId, $payId, $idPelanggan); // Audit84 C1
        // Audit40: penegak ledger manual di apply (lomba matcher vs
        // settlement manual), SESUDAH klaim spent memegang baris
        // kunci nominal (lihat catatan fix1020 tahap 2: pindai
        // sebelum klaim membuka snapshot yang membuat INSERT kunci
        // berakhir errno 1020 sesudah pemegang lain commit).
        // Pelepasan manual berbukti untuk log+payment ini melewati
        // penjaga (klaim di atas sudah mengonsumsinya untuk idtrx
        // ini); selain itu throw -> rollback tanpa efek + catatan.
        if (!function_exists('paylist_manual_ledger_hold')) {
            require_once __DIR__ . '/paylist_match.php';
        }
        $relA40 = function_exists('paylist_manual_release_row') ? paylist_manual_release_row($db, $logId) : null;
        $relA40Ok = $relA40 && (int)$relA40['payment_id'] === $payId
            && (int)$relA40['amount'] === (int)($log['amount'] ?? 0)
            && ($relA40['consumed_at'] === null || (string)($relA40['idtrx'] ?? '') === (string)$idtrx);
        if ($relA40Ok) {
            // Audit42-A P0: pelepasan karantina per-event di
            // transaksi settlement INI. Turunkan + tanam klaim
            // log x ledger yang cocok sekarang (event bisa tertahan
            // penjaga lain sebelum klaim karantina sempat tertanam),
            // lalu tandai HANYA klaim log ini released terikat
            // payment + hash bukti persis ikatan pelepasan yang baru
            // terkonsumsi klaim spent di atas. Klaim log lain
            // pelanggan+dasar sama tidak disentuh; ambiguitas
            // historis tidak dibersihkan global. Rollback settlement
            // membatalkan pelepasan ini juga (atomik).
            paylist_manual_ledger_hold($db, (int)($log['amount'] ?? 0), (int)$idPelanggan, paylist_base_from_payment_row($pay), (string)$idtrx, (int)$logId);
            paylist_legacy_quarantine_release($db, (int)$logId, $payId, (string)$relA40['evidence_key']);
        } else {
            $manualHoldA = paylist_manual_ledger_hold($db, (int)($log['amount'] ?? 0), (int)$idPelanggan, paylist_base_from_payment_row($pay), (string)$idtrx, (int)$logId);
            if ($manualHoldA !== null) {
                throw new Exception('klaim spent: ledger manual ' . $manualHoldA['idtrx'] . ' (' . $manualHoldA['match_kind'] . ') — pelunasan otomatis ditahan, lepas manual berbukti bila memang pembayaran berbeda');
            }
        }
        // Audit31-poin: baca pelanggan + poin DI DALAM transaksi,
        // dengan kunci baris (FOR UPDATE). Sebelumnya keduanya dibaca
        // pra-transaksi: dua apply konkuren sama-sama membaca status
        // ISOLIR lalu masing-masing +5 (poin akhir 10), sedangkan
        // sekuensial / menang+rematch memberi 5 (5+0) — hasil yang
        // sama bergantung pada urutan baca. Kunci baris menyerikan
        // urutan apply: apply kedua menunggu commit pertama, lalu
        // membaca PAID -> poin 0. Hasil konkuren = hasil sekuensial
        // (5 dari ISOLIR), dan perilaku apply tunggal tidak berubah
        // (UNPAID 10 / ISOLIR 5 / SUSPEND 1, sama seperti
        // status-handler). Update poin sendiri sudah relatif
        // (poin = poin + ?); yang diperbaiki adalah NILAI poinnya.
        $stmt = $db->prepare("SELECT status_pembayaran, no_hp, router, masa_aktif FROM pelanggan WHERE id_pelanggan = ? FOR UPDATE");
        $stmt->bind_param('s', $idPelanggan);
        $stmt->execute();
        $pel = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$pel) { throw new Exception('pelanggan tidak ditemukan'); }
        // Audit41 urutan lock seragam: nominal (klaim spent di atas)
        // -> pelanggan -> payment. Baris payment dikunci eksplisit dan
        // divalidasi ulang dari keadaan terkunci (status/dasar/kode):
        // nominal event harus tetap nominal harapan baris terkunci;
        // kode/dasar berubah sejak matcher = target basi, rollback
        // tanpa settlement (bukan retarget ke invoice lain).
        // Audit54: baca ulang SELURUH ikatan di bawah kunci baris dan
        // turunkan ulang semua nilai kredit dari baris tersimpan ini —
        // bukan dari baca pra-transaksi. Status yang boleh dilunasi
        // QRIS UNPAID/PENDING (PENDING = VA Midtrans terbuat, insiden
        // 14 Des 2026) dan sejak Audit55 juga EXPIRED berkode unik
        // (VA kedaluwarsa sesudah PENDING, uang QRIS tetap sah;
        // kode/nominal divalidasi dari baris terkunci di bawah).
        // PAID/CANCEL/DENY/FAILED/REFUND/Unknown ditolak fail-closed.
        // Id pelanggan terkunci wajib sama dengan ikatan matcher (kunci pelanggan di atas
        // menyerikan pelanggan itu); berubah = target basi, rollback.
        $stmt = $db->prepare("SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, nama_mitra, kode_unik, status, expired_at, code_retired_at, waktu AS a56_birth FROM payment WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $payId);
        $stmt->execute();
        $payLocked = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$payLocked || !in_array((string)$payLocked['status'], ['UNPAID','PENDING','EXPIRED'], true)) { throw new Exception('baris payment sudah diproses pihak lain'); }
        if ((string)$payLocked['idtrx'] !== (string)$idtrx || (string)$payLocked['layanan'] === 'TopUp-Saldo'
            || (string)$payLocked['id_pelanggan'] !== (string)$idPelanggan
            || (!empty($log['matched_id_pelanggan']) && (string)$payLocked['id_pelanggan'] !== (string)$log['matched_id_pelanggan'])) {
            throw new Exception('klaim spent: target basi — ikatan pelanggan payment berubah sejak matcher, pelunasan ditahan untuk tinjauan operator');
        }
        if ($payLocked['kode_unik'] === null
            || paylist_expected_nominal(paylist_base_from_payment_row($payLocked), (int)$payLocked['kode_unik']) !== (int)($log['amount'] ?? 0)) {
            throw new Exception('klaim spent: target basi — kode/dasar payment berubah sejak matcher, pelunasan ditahan untuk tinjauan operator');
        }
        // Audit56 D36 gerbang retensi di bawah kunci baris (clock +
        // kebijakan sama dengan matcher/alokator): EXPIRED yang sudah
        // retired / batas terlampaui / expired_at tidak terbukti, dan
        // nominal bertombstone alokasi lain, tidak auto-settle —
        // karantina operator (lepas manual berbukti). Lomba retire
        // vs settle serial oleh kunci baris ini.
        if (!$operatorOverride) {
            // Audit57 P0 temporal di bawah kunci baris (binding lama
            // toleransi audit56 ikut tertahan); operatorOverride
            // berbukti = klaim historis.
            try {
                [$a57Cls, $a57Reason] = paylist_a57_temporal_classify($db, $log, $payLocked, (int)($log['amount'] ?? 0));
            } catch (Throwable $e) {
                $a57Cls = 'uncertain';
                $a57Reason = 'urutan temporal tak pasti: ledger generasi alokasi tidak dapat diperiksa (' . get_class($e) . ')';
            }
            if ($a57Cls !== 'eligible') {
                throw new Exception('klaim spent: karantina temporal: ' . $a57Reason . ' (payment ' . $payId . ') — pelunasan otomatis ditahan untuk tinjauan operator; lepas manual berbukti');
            }
            $d36TombA = paylist_d36_tombstone_nominals($db);
            if (!paylist_d36_row_eligible($db, $payLocked)
                || (isset($d36TombA[(int)($log['amount'] ?? 0)]) && $d36TombA[(int)($log['amount'] ?? 0)] !== $payId)) {
                throw new Exception('klaim spent: karantina D36 — EXPIRED di luar retensi/retired atau nominal bertombstone, pelunasan otomatis ditahan untuk tinjauan operator');
            }
        }
        // Audit84 C3: tuple durabel + recheck ledger manual di
        // serialisasi ekonomi yang sama (kunci nominal -> log ->
        // pelanggan -> payment -> operasi tuple), sebelum kredit.
        if (!function_exists('paylist_release_tuple_validate')) {
            require_once __DIR__ . '/paylist_match.php';
        }
        if (!$operatorOverride || !function_exists('paylist_release_tuple_validate')) {
            throw new Exception('klaim spent: tuple pelepasan operator tidak tersedia — pelunasan ditahan fail-closed (audit84 C3)');
        }
        [$tupleOk84, $tupleNote84, $tuple84] = paylist_release_tuple_validate($db, (int)$logId,
            ['payment_id' => $payId, 'target' => (string)$idPelanggan, 'amount' => (int)($log['amount'] ?? 0)],
            'applying', true);
        if (!$tupleOk84) throw new Exception('klaim spent: ' . $tupleNote84);
        $prof84 = $payLocked;
        $prof84['waktu'] = $payLocked['a56_birth'];
        $ledgerHold84 = paylist_release_already_paid_recheck($db, (int)($log['amount'] ?? 0), $prof84, $tuple84);
        if ($ledgerHold84 !== null) {
            throw new Exception('klaim spent: ledger manual ' . paylist_release_already_paid_note($ledgerHold84));
        }
        $idtrx = $payLocked['idtrx'];
        $namaPelanggan = $payLocked['nama_pelanggan'];
        $layanan = $payLocked['layanan'];
        $tagihan = $payLocked['tagihan'];
        $namaMitra = $payLocked['nama_mitra'];
        $stmt = $db->prepare("SELECT masa_aktif FROM pppoe WHERE name = ?");
        $stmt->bind_param('s', $layanan);
        $stmt->execute();
        $mr = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($mr) $masaPppoe = (int)$mr['masa_aktif'];
        // Audit42-A P1 lock kode NULL: baca ledger SEGAR (locking
        // read/current read) SESUDAH kunci bersama pelanggan +
        // invoice dipegang. Pindai sebelum kunci pelanggan memakai
        // snapshot yang bisa mendahului commit manual kode NULL
        // lintas nominal berbeda (manual mengunci nominal dasar,
        // auto nominal harapan — kunci nominal tidak menyerikan
        // keduanya; kunci pelanggan yang menyerikan). Manual yang
        // commit selagi apply menunggu kunci pelanggan kini
        // terlihat dan menahan settlement kedua ini. Pelepasan
        // berbukti persis log+payment ini melewati penjaga (klaim
        // karantinanya sudah dilepas di atas).
        if (!$relA40Ok) {
            $freshHoldA = paylist_legacy_fresh_hold($db, (int)($log['amount'] ?? 0), (int)$idPelanggan, paylist_base_from_payment_row($payLocked), (string)$idtrx, (int)$logId);
            if ($freshHoldA !== null) {
                throw new Exception('klaim spent: ledger manual ' . $freshHoldA['idtrx'] . ' (' . $freshHoldA['match_kind'] . ', baca segar sesudah kunci pelanggan) — pelunasan otomatis ditahan, lepas manual berbukti bila memang pembayaran berbeda');
            }
        }

        $poin = 0;
        $stmt = $db->prepare("SELECT poin FROM poin_status WHERE status_pembayaran = ?");
        $stmt->bind_param('s', $pel['status_pembayaran']);
        $stmt->execute();
        $pr = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($pr) $poin = (int)$pr['poin'];

        // Klaim atomik referensi struk: satu referensi hanya boleh
        // melunasi satu baris payment, di semua jalur (klaim log
        // lain -> Exception -> rollback tanpa efek).
        if ($refKlaim !== null && $refKlaim !== '' && function_exists('paylist_claim_receipt_ref')) {
            if (($log['receipt_ref'] ?? null) === null) {
                $stmt = $db->prepare("UPDATE paylist_log SET receipt_ref = ? WHERE id = ? AND receipt_ref IS NULL");
                $stmt->bind_param('si', $refKlaim, $logId);
                $stmt->execute(); $stmt->close();
            }
            [$refOk, $refErr] = paylist_claim_receipt_ref($db, (string)$refKlaim, $logId);
            if (!$refOk) { throw new Exception($refErr); }
        }

        // G4: cegah pemasukan ganda untuk idtrx yang sama
        $stmt = $db->prepare("SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ?");
        $stmt->bind_param('s', $idtrx);
        $stmt->execute();
        $n = (int)$stmt->get_result()->fetch_assoc()['n'];
        $stmt->close();
        if ($n > 0) { throw new Exception('pemasukan untuk idtrx ini sudah ada'); }

        // G3 + klaim atomik lintas kanal: hanya
        // UNPAID/PENDING/EXPIRED (Audit55) yang boleh bertransisi ke
        // PAID di transaksi ini. Callback
        // Midtrans/Tripay yang menang lebih dulu membuat klaim ini
        // affected_rows=0 (atau status terkunci PAID di atas) —
        // tepat satu kredit.
        $metode = 'qris';
        $stmt = $db->prepare("UPDATE payment SET status = 'PAID', metode = ? WHERE id = ? AND status IN ('UNPAID','PENDING','EXPIRED')");
        $stmt->bind_param('si', $metode, $payId);
        $stmt->execute();
        $claimed = $stmt->affected_rows;
        $stmt->close();
        if ($claimed !== 1) { throw new Exception('baris payment sudah diproses pihak lain'); }

        $stmt = $db->prepare("UPDATE pelanggan SET status_pembayaran = 'PAID', masa_aktif = masa_aktif + ?, poin = poin + ? WHERE id_pelanggan = ?");
        $stmt->bind_param('iis', $masaPppoe, $poin, $idPelanggan);
        $stmt->execute();
        $stmt->close();

        $tipe = 'qris';
        $stmt = $db->prepare("INSERT INTO pemasukan (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, tipe_payment) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('sssssss', $idtrx, $idPelanggan, $namaPelanggan, $layanan, $tagihan, $tanggalBayar, $tipe);
        $stmt->execute();
        $stmt->close();

        // Bonus mitra (sama seperti status-handler): hanya bila transaksi
        // ini diarahkan mitra yang terdaftar di saldo_mitra.
        if ($namaMitra !== null && $namaMitra !== '') {
            $stmt = $db->prepare("SELECT saldo_tambahan FROM saldo_mitra WHERE nama_mitra = ?");
            $stmt->bind_param('s', $namaMitra);
            $stmt->execute();
            $sr = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($sr && $sr['saldo_tambahan'] !== null) {
                $tambahan = (int)$sr['saldo_tambahan'];
                $stmt = $db->prepare("SELECT saldo FROM mitra WHERE nama_mitra = ? FOR UPDATE");
                $stmt->bind_param('s', $namaMitra);
                $stmt->execute();
                $mrow = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($mrow) {
                    $before = (int)$mrow['saldo'];
                    $stmt = $db->prepare("UPDATE mitra SET saldo = saldo + ? WHERE nama_mitra = ?");
                    $stmt->bind_param('is', $tambahan, $namaMitra);
                    $stmt->execute();
                    $stmt->close();
                    $noteBonus = 'Bonus saldo';
                    $after = $before + $tambahan;
                    $stmt = $db->prepare("INSERT INTO saldo_history (username, saldo_before, saldo_after, transaction_amount, transaction_date, note) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmt->bind_param('siisss', $namaMitra, $before, $after, $tambahan, $tanggalBayar, $noteBonus);
                    $stmt->execute();
                    $stmt->close();
                }
            }
        }

        // Audit84 C3: catatan tuple dipertahankan PERSIS melewati
        // settlement (tanpa restorasi pasca-commit); tuple settled
        // dalam transaksi yang sama dengan kredit/outbox/applied.
        $note = paylist_release_tuple_note_from($tuple84);
        $stmt = $db->prepare("UPDATE paylist_log SET applied_at = NOW(), apply_note = ? WHERE id = ? AND applied_at IS NULL AND match_status = 'matched' AND matched_id_payment = ? AND BINARY matched_id_pelanggan = BINARY ? AND apply_note <=> ?");
        $oldNote84 = $lockedLog84['apply_note'] ?? null;
        $stmt->bind_param('siiss', $note, $logId, $payId, $idPelanggan, $oldNote84);
        $stmt->execute();
        $appliedRows = $stmt->affected_rows;
        $stmt->close();
        if ($appliedRows !== 1) { throw new Exception('klaim spent: penanda applied kalah konkuren — pelunasan dibatalkan'); }
        paylist_release_tuple_settle($db, $tuple84, $idtrx);

        // D16 outbox transaksional: INSERT efek di transaksi yang sama
        // dengan pelunasan + applied_at. Duplikat kunci
        // unik (log_id, kind) = no-op; error insert lain melempar -> rollback.
        // Payload tanpa password router/gateway.
        // Audit31-fix-wa-basi: payload WA struk TIDAK lagi memanggang
        // 'Masa Aktif' saat apply. Dua apply konkuren yang sama-sama
        // lolos membaca masa pra-transaksi yang sama, sehingga satu
        // payload bisa bermasa 30 padahal masa akhir 60. Payload kini
        // hanya membawa identitas + templat; 'Masa Aktif' di-render
        // worker dari baca-ulang pelanggan yang segar pada saat kirim
        // (paylist_wa_render_receipt di effect_outbox.php). Nomor HP
        // tetap snapshot saat apply (routing), bukan di-render ulang.
        if (!empty($pel['no_hp'])) {
            paylist_effect_enqueue($db, $logId, 'wa', array(
                'phone' => $pel['no_hp'],
                'template' => 'receipt',
                'id_pelanggan' => (string)$idPelanggan,
                'nama_pelanggan' => $namaPelanggan,
                'layanan' => $layanan,
            ));
        }
        if (!empty($pel['router'])) {
            // A34-MT: provisioning (desired state + generation) dibuat
            // DALAM transaksi yang sama, SEBELUM enqueue — generation
            // dihitung di bawah kunci baris pelanggan (FOR UPDATE) yang
            // sudah dipegang transaksi ini. Secret PPPoE warganet
            // bernama id_pelanggan, jadi username = id_pelanggan.
            // A35-2: status PRA-BAYAR ($pel dibaca FOR UPDATE sebelum
            // UPDATE status ke PAID) diteruskan sebagai expected-prior:
            // pelanggan ISOLIR berarti live='ISOLIR' (isolasi
            // administratif, bukan override manual). Tanpa ini,
            // prov_create hanya melihat status sesudah UPDATE (PAID).
            [$provIdA34, $provGenA34] = paylist_mikrotik_prov_create($db, $logId, (int)$idPelanggan, (string)$idPelanggan, $layanan, $pel['router'], (string)$pel['status_pembayaran']);
            paylist_effect_enqueue($db, $logId, 'mikrotik', array(
                'id_pelanggan' => (string)$idPelanggan,
                'nama_pelanggan' => $namaPelanggan,
                'layanan' => $layanan,
                'router' => $pel['router'],
                'provisioning_id' => $provIdA34,
                'generation' => $provGenA34,
            ));
        }

        c2_fence_check_commit();
        // Audit86: commit apply lewat helper unknown-safe bila
        // otoritas release aktif; ack hilang direkonsiliasi
        // tuple persis oleh pemanggil/otoritas, bukan nol kredit.
        if (function_exists('paylist_release_authority_commit')
            && function_exists('paylist_release_authority_active')
            && paylist_release_authority_active()) {
            paylist_release_authority_commit($db);
        } else {
            $db->commit();
        }
    } catch (Throwable $e) {
        // Audit92 (port qris_apply audit91-composed): ack hilang
        // sesudah commit EKONOMI otoritas = UNKNOWN tri-state
        // applied=null, bukan throw yang bisa ditelan pemanggil
        // jadi applied=false/nol kredit, dan bukan rollback.
        // Kelas hanya ada bila otoritas dimuat; jalur web
        // non-otoritas tidak pernah melemparnya (commit biasa).
        if (class_exists('PaylistCommitUnknownException')
            && $e instanceof PaylistCommitUnknownException) {
            $out['applied'] = null;
            $out['commit_status'] = 'UNKNOWN';
            $out['authority_decision'] = 'UNKNOWN_COMMIT';
            $out['note'] = 'UNKNOWN commit ekonomi: ' . $e->getMessage();
            return $out;
        }
        // Audit41: rollback eksplisit SEBELUM retry transaksi utuh
        // (1213/1205/1020) — snapshot/kunci percobaan gagal tidak
        // boleh terbawa; retry menilai ulang dari keadaan segar.
        try { $db->rollback(); } catch (Throwable $ignored) {}
        $errnoA41 = (int)$e->getCode();
        $out['note'] = 'gagal: ' . $e->getMessage()
            . (in_array($errnoA41, [1213, 1205, 1020], true) ? ' deadlock-' . $errnoA41 : '');
        // Audit41 P0: karantina legacy yang terdeteksi di dalam
        // transaksi ikut rollback; catat ulang durable sesudah
        // rollback (autocommit) agar bukti karantina tidak hilang.
        if (strpos($e->getMessage(), 'ledger manual') !== false && function_exists('paylist_manual_ledger_hold')) {
            try { paylist_manual_ledger_hold($db, (int)($log['amount'] ?? 0), (int)$idPelanggan, paylist_base_from_payment_row($pay), (string)$idtrx, (int)$logId); }
            catch (Throwable $ignored) { /* apply_note di bawah tetap mencatat */ }
        }
        if (strpos($e->getMessage(), 'sudah diklaim') !== false || strpos($e->getMessage(), 'klaim spent') !== false) {
            try {
                $noteTolak = mb_substr($out['note'], 0, 255);
                $updN = (strpos($e->getMessage(), 'karantina temporal:') !== false)
                    ? $db->prepare("UPDATE paylist_log SET match_status = 'logged', apply_note = ? WHERE id = ? AND applied_at IS NULL AND " . paylist_fd_protected_note_sql())
                    : $db->prepare("UPDATE paylist_log SET apply_note = ? WHERE id = ? AND applied_at IS NULL AND " . paylist_fd_protected_note_sql());
                $updN->bind_param('si', $noteTolak, $logId);
                $updN->execute();
                $updN->close();
            } catch (Throwable $ignored) { /* catatan best-effort */ }
        }
        return $out;
    }

    // Efek luar sudah diantrikan di dalam transaksi; tidak ada I/O
    // luar di jalur notify (D16). Worker: paylist/effect_worker.php.

    $out['applied'] = true;
    $out['note'] = $note;
    return $out;
}

// Cabang top-up saldo mitra: meniru cabang TopUp-Saldo pada
// payment/status-handler.php (klaim baris payment, kredit saldo mitra,
// saldo_history, pemasukan_hotspot). Tanpa WhatsApp dan tanpa MikroTik,
// sama seperti aslinya. Penulisan DB dibungkus satu transaksi.
function paylist_apply_topup(mysqli $db, $logId, $pay, $refKlaim = null, $amountLog = 0, $titleLog = '', $textLog = '', $operatorOverride = false, $notifTimeLog = '', $receivedAtLog = '') {
    $out = array('applied' => false, 'note' => '');
    $payId = (int)$pay['id'];
    $idtrx = $pay['idtrx'];
    $noHp = $pay['id_pelanggan']; // pada baris top-up, id_pelanggan = no_hp mitra
    $namaPelanggan = $pay['nama_pelanggan'];
    $tagihan = (int)$pay['tagihan'];
    $tanggalBayar = date('Y-m-d H:i:s');

    $db->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
    $db->begin_transaction();
    c2_fence_check_commit();
    try {
        // A37 P0 + Audit41: klaim spent atomik juga di cabang top-up.
        // Nominal/judul/teks dibaca PRA-transaksi oleh pemanggil:
        // plain SELECT di dalam transaksi sebelum kunci nominal
        // membuka snapshot basi (errno 1020, fix1020) — dilarang.
        // Urutan lock: nominal -> mitra (saldo FOR UPDATE) -> payment.
        [$spentOk, $spentErr] = paylist_claim_spent($db, $logId, (int)$amountLog, $refKlaim, $payId, $idtrx, (string)$titleLog, (string)$textLog);
        if (!$spentOk) { throw new Exception($spentErr); }
        // Audit56: klaim per-event durable juga di cabang top-up.
        if (!function_exists('paylist_claim_event')) {
            require_once __DIR__ . '/paylist_match.php';
        }
        if (!function_exists('paylist_claim_event')) {
            throw new Exception('klaim per-event: lapisan klaim per-event tidak tersedia — pelunasan ditahan, periksa manual');
        }
        try {
            [$evOk, $evErr] = paylist_claim_event($db, $logId, (int)$amountLog, (string)$titleLog, (string)$textLog, (string)$notifTimeLog, $refKlaim, $payId);
        } catch (Throwable $e) {
            $evOk = false;
            $evErr = 'klaim per-event tidak dapat ditanam (' . get_class($e) . ') — pelunasan ditahan fail-closed';
        }
        if (!$evOk) { throw new Exception($evErr); }
        $lockedLog84 = paylist_apply_lock_log_exact($db, $logId, $payId, $noHp); // Audit84 C1
        // Klaim atomik referensi struk (cabang top-up; sama seperti
        // cabang reguler — satu referensi satu pelunasan).
        if ($refKlaim !== null && $refKlaim !== '' && function_exists('paylist_claim_receipt_ref')) {
            [$refOk, $refErr] = paylist_claim_receipt_ref($db, (string)$refKlaim, $logId);
            if (!$refOk) { throw new Exception($refErr); }
        }
        // Audit41 P1 riwayat topup: saldo mitra dikunci FOR UPDATE
        // SEBELUM kredit; saldo_before/after riwayat dibaca dari
        // baris terkunci sehingga dua topup konkuren berbeda nominal
        // menghasilkan riwayat sekuensial persis (before/after
        // berantai), bukan dua before yang sama.
        // Audit100: penerima topup wajib tepat satu baris
        // BINARY no_hp persis (08... != 8..., spasi ekor !=
        // persis). Duplikat/ambigu ditolak nol kredit; jangan
        // inferensi unik dari indeks skema, dan UPDATE saldo
        // per no_hp tanpa kardinalitas akan mengkredit semua
        // baris duplikat.
        $stmt = $db->prepare("SELECT id_mitra, nama_mitra, saldo FROM mitra WHERE BINARY no_hp = BINARY ? FOR UPDATE");
        $stmt->bind_param('s', $noHp);
        $stmt->execute();
        $mitraRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        if (count($mitraRows) !== 1) {
            throw new Exception('mitra penerima topup tidak tepat satu baris persis (' . count($mitraRows) . ') — pelunasan ditahan fail-closed');
        }
        $mitra = $mitraRows[0];
        // Audit54: ikatan top-up juga dibaca ulang penuh di bawah
        // kunci + nominal divalidasi dari baris tersimpan (sebelumnya
        // cabang ini tanpa validasi kode/nominal sama sekali).
        $stmt = $db->prepare("SELECT id, idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, nama_mitra, kode_unik, status, expired_at, code_retired_at, waktu AS a56_birth FROM payment WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $payId);
        $stmt->execute();
        $payLockedT = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$payLockedT || !in_array((string)$payLockedT['status'], ['UNPAID','PENDING','EXPIRED'], true)) { throw new Exception('baris payment sudah diproses pihak lain'); }
        if ((string)$payLockedT['id_pelanggan'] !== (string)$noHp || (string)$payLockedT['layanan'] !== 'TopUp-Saldo') {
            throw new Exception('klaim spent: target basi — ikatan top-up berubah sejak matcher, pelunasan ditahan untuk tinjauan operator');
        }
        if ($payLockedT['kode_unik'] === null
            || paylist_expected_nominal(paylist_base_from_payment_row($payLockedT), (int)$payLockedT['kode_unik']) !== (int)$amountLog) {
            throw new Exception('klaim spent: target basi — kode/dasar top-up berubah sejak matcher, pelunasan ditahan untuk tinjauan operator');
        }
        // Audit56 D36: gerbang retensi cabang top-up, sama dengan reguler.
        if (!$operatorOverride) {
            try {
                [$a57ClsT, $a57ReasonT] = paylist_a57_temporal_classify($db,
                    ['received_at' => $receivedAtLog, 'notif_time' => $notifTimeLog, 'receipt_ref' => $refKlaim ?? null], $payLockedT, (int)$amountLog);
            } catch (Throwable $e) {
                $a57ClsT = 'uncertain';
                $a57ReasonT = 'urutan temporal tak pasti: ledger generasi alokasi tidak dapat diperiksa (' . get_class($e) . ')';
            }
            if ($a57ClsT !== 'eligible') {
                throw new Exception('klaim spent: karantina temporal: ' . $a57ReasonT . ' (payment ' . $payId . ') — pelunasan otomatis ditahan untuk tinjauan operator; lepas manual berbukti');
            }
            $d36TombT = paylist_d36_tombstone_nominals($db);
            if (!paylist_d36_row_eligible($db, $payLockedT)
                || (isset($d36TombT[(int)$amountLog]) && $d36TombT[(int)$amountLog] !== $payId)) {
                throw new Exception('klaim spent: karantina D36 — EXPIRED di luar retensi/retired atau nominal bertombstone, pelunasan otomatis ditahan untuk tinjauan operator');
            }
        }
        if (!function_exists('paylist_release_tuple_validate')) {
            require_once __DIR__ . '/paylist_match.php';
        }
        if (!$operatorOverride || !function_exists('paylist_release_tuple_validate')) {
            throw new Exception('klaim spent: tuple pelepasan operator tidak tersedia — topup ditahan fail-closed (audit84 C3)');
        }
        [$tupleOk84, $tupleNote84, $tuple84] = paylist_release_tuple_validate($db, (int)$logId,
            ['payment_id' => $payId, 'target' => (string)$noHp, 'amount' => (int)$amountLog],
            'applying', true);
        if (!$tupleOk84) throw new Exception('klaim spent: ' . $tupleNote84);
        $prof84 = $payLockedT;
        $prof84['waktu'] = $payLockedT['a56_birth'];
        $ledgerHold84 = paylist_release_already_paid_recheck($db, (int)$amountLog, $prof84, $tuple84);
        if ($ledgerHold84 !== null) {
            throw new Exception('klaim spent: ledger manual ' . paylist_release_already_paid_note($ledgerHold84));
        }
        $idtrx = $payLockedT['idtrx'];
        $namaPelanggan = $payLockedT['nama_pelanggan'];
        $tagihan = (int)$payLockedT['tagihan'];
        $stmt = $db->prepare("SELECT COUNT(*) AS n FROM pemasukan_hotspot WHERE idtrx = ?");
        $stmt->bind_param('s', $idtrx);
        $stmt->execute();
        $nHot = (int)$stmt->get_result()->fetch_assoc()['n'];
        $stmt->close();
        if ($nHot > 0) { throw new Exception('pemasukan_hotspot untuk idtrx ini sudah ada'); }
        $metode = 'qris';
        $stmt = $db->prepare("UPDATE payment SET status = 'PAID', metode = ? WHERE id = ? AND status IN ('UNPAID','PENDING','EXPIRED')");
        $stmt->bind_param('si', $metode, $payId);
        $stmt->execute();
        $claimed = $stmt->affected_rows;
        $stmt->close();
        if ($claimed !== 1) { throw new Exception('baris payment sudah diproses pihak lain'); }

        $before = (int)$mitra['saldo'];
        $stmt = $db->prepare("UPDATE mitra SET saldo = saldo + ? WHERE id_mitra = ? AND BINARY no_hp = BINARY ?");
        $mitraId100 = (int)$mitra['id_mitra'];
        $stmt->bind_param('iis', $tagihan, $mitraId100, $noHp);
        $stmt->execute();
        $saldoRows100 = $stmt->affected_rows;
        $stmt->close();
        if ($saldoRows100 !== 1) { throw new Exception('kredit saldo mitra tidak tepat satu baris — pelunasan dibatalkan'); }
        $after = $before + $tagihan;

        $noteHist = 'Topup saldo';
        $stmt = $db->prepare("INSERT INTO saldo_history (username, saldo_before, saldo_after, transaction_amount, transaction_date, note) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('siisss', $namaPelanggan, $before, $after, $tagihan, $tanggalBayar, $noteHist);
        $stmt->execute();
        $stmt->close();

        $tipe = 'qris';
        $stmt = $db->prepare("INSERT INTO pemasukan_hotspot (idtrx, id_mitra, nama_mitra, nominal, tanggal_pembayaran, tipe_payment) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('sissss', $idtrx, $mitra['id_mitra'], $mitra['nama_mitra'], $tagihan, $tanggalBayar, $tipe);
        $stmt->execute();
        $stmt->close();

        // Audit84 C3: catatan tuple topup dipertahankan PERSIS;
        // tidak ada catatan polos/restorasi pasca-commit.
        $note = paylist_release_tuple_note_from($tuple84);
        $stmt = $db->prepare("UPDATE paylist_log SET applied_at = NOW(), apply_note = ? WHERE id = ? AND applied_at IS NULL AND match_status = 'matched' AND matched_id_payment = ? AND BINARY matched_id_pelanggan = BINARY ? AND apply_note <=> ?");
        $oldNote84 = $lockedLog84['apply_note'] ?? null;
        $stmt->bind_param('siiss', $note, $logId, $payId, $noHp, $oldNote84);
        $stmt->execute();
        $appliedRows = $stmt->affected_rows;
        $stmt->close();
        if ($appliedRows !== 1) { throw new Exception('klaim spent: penanda applied kalah konkuren — pelunasan dibatalkan'); }
        paylist_release_tuple_settle($db, $tuple84, $idtrx);

        c2_fence_check_commit();
        // Audit86: commit apply lewat helper unknown-safe bila
        // otoritas release aktif; ack hilang direkonsiliasi
        // tuple persis oleh pemanggil/otoritas, bukan nol kredit.
        if (function_exists('paylist_release_authority_commit')
            && function_exists('paylist_release_authority_active')
            && paylist_release_authority_active()) {
            paylist_release_authority_commit($db);
        } else {
            $db->commit();
        }
    } catch (Throwable $e) {
        // Audit92: UNKNOWN commit ekonomi topup, pola cabang reguler.
        if (class_exists('PaylistCommitUnknownException')
            && $e instanceof PaylistCommitUnknownException) {
            $out['applied'] = null;
            $out['commit_status'] = 'UNKNOWN';
            $out['authority_decision'] = 'UNKNOWN_COMMIT';
            $out['note'] = 'UNKNOWN commit ekonomi: ' . $e->getMessage();
            return $out;
        }
        try { $db->rollback(); } catch (Throwable $ignored) {}
        $errnoA41 = (int)$e->getCode();
        $out['note'] = 'gagal: ' . $e->getMessage()
            . (in_array($errnoA41, [1213, 1205, 1020], true) ? ' deadlock-' . $errnoA41 : '');
        // Audit35-butir6 (x1a/x1b): penolakan karena klaim-resi WAJIB
        // tercatat di baris log (apply_note) lewat commit khusus —
        // seperti deV2 — supaya operator tahu alasan penolakan dari
        // baris itu sendiri, bukan hanya dari JSON balasan yang
        // sementara. Hanya untuk konflik klaim; dijaga applied_at IS
        // NULL agar tidak pernah menimpa catatan apply sukses.
        if (strpos($e->getMessage(), 'sudah diklaim') !== false || strpos($e->getMessage(), 'klaim spent') !== false) {
            try {
                $noteTolak = mb_substr($out['note'], 0, 255);
                $updN = (strpos($e->getMessage(), 'karantina temporal:') !== false)
                    ? $db->prepare("UPDATE paylist_log SET match_status = 'logged', apply_note = ? WHERE id = ? AND applied_at IS NULL AND " . paylist_fd_protected_note_sql())
                    : $db->prepare("UPDATE paylist_log SET apply_note = ? WHERE id = ? AND applied_at IS NULL AND " . paylist_fd_protected_note_sql());
                $updN->bind_param('si', $noteTolak, $logId);
                $updN->execute();
                $updN->close();
            } catch (Throwable $ignored) { /* catatan best-effort */ }
        }
        return $out;
    }

    $out['applied'] = true;
    $out['note'] = $note;
    return $out;
}
