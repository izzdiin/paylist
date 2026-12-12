#!/usr/bin/env python3
# Patch Audit41 warganet staging. Basis = live audit40/fix1020.
import pathlib, sys
B = pathlib.Path(__file__).parent / 'patched-wg'
def load(p): return (B/p).read_text()
def save(p,s): (B/p).write_text(s)
def rep_first(s, old, new, label):
    if old not in s: print(f'GAGAL {label}: tidak ditemukan'); sys.exit(1)
    print(f'OK {label}'); return s.replace(old,new,1)
def rep(s, old, new, label, n=1):
    c = s.count(old)
    if c != n:
        print(f'GAGAL {label}: ditemukan {c}, harap {n}'); sys.exit(1)
    print(f'OK {label}')
    return s.replace(old, new)

# ================= paylist_match.php =================
p='paylist/paylist_match.php'; s=load(p)

# --- 1. Ganti paylist_manual_ledger_hold + helper baru ---
start = s.index('// Rekonsiliasi ledger manual warganet')
end = s.index('// Tanam klaim spent manual-ledger')
new_hold = r'''// Audit41 P0 legacy: pelanggan+dasar adalah SINYAL AMBIGUITAS permanen,
// BUKAN identitas unik (pembayaran bulanan sah berulang memakai dasar
// sama). Ledger manual lama berkode-NULL/tanpa join (warganet 19/19
// baris >7 hari) nominal harapannya tidak dapat diturunkan, jadi
// backfill klaim nominal tidak menutupnya: event kandidat pelanggan+
// dasar sama WAJIB dikarantina sebelum settlement otomatis, berapa pun
// umur ledgernya dan berapa pun kode/fee kandidat sekarang berubah.
// Karantina durable: baris paylist_legacy_ambiguity per (account,
// ledger) — account = namespace merchant/akun instalasi ini
// (paylist_evidence_account); klaim akun lain tidak menahan akun ini.
// Pelepasan atomik: paylist_manual_release (bukti unik) menandai baris
// ambiguity 'released' dalam transaksi yang sama dengan ikatan
// pelepasan; konsumsi ikatan + klaim spent + pemasukan commit atomik
// di apply. Sesudah satu pelepasan berbukti atas satu baris ledger,
// pembayaran berulang sah berikutnya atas pelanggan+dasar yang sama
// TIDAK lagi ditahan baris ledger itu (bukan dedupe permanen) —
// penahan berikutnya hanya klaim spent/sidik yang memang berlaku.
// Kelas ambiguitas yang dilaporkan per baris (match_kind):
//   nominal-manual-persis / nominal-harapan-payment-manual /
//   pelanggan+dasar-kandidat (jendela 7 hari, perilaku Audit40) dan
//   pelanggan+dasar-legacy-permanen (di luar jendela, Audit41).
function paylist_legacy_ambiguity_record(mysqli $db, array $row, $logId = null) {
    // Catat/cek klaim karantina durable untuk satu baris ledger manual.
    // Kembali true bila baris ini masih mengarantina (belum dilepas),
    // false bila sudah dilepas berbukti. Tabel hilang = throw
    // (fail-closed: pemanggil menahan, bukan meloloskan).
    $account = paylist_evidence_account();
    $ledgerKey = hash('sha256', $account . "\0" . (int)$row['id_pembayaran'] . "\0" . (string)$row['idtrx']);
    $ins = $db->prepare("INSERT IGNORE INTO paylist_legacy_ambiguity (account, ledger_key, id_pembayaran, ledger_idtrx, id_pelanggan, base_amount, state, first_log_id) VALUES (?, ?, ?, ?, ?, ?, 'quarantined', ?)");
    $idPemb = (int)$row['id_pembayaran']; $ledgerIdtrx = (string)$row['idtrx'];
    $idPel = (int)$row['id_pelanggan']; $baseAmt = (int)$row['tagihan'];
    $firstLog = $logId !== null && (int)$logId > 0 ? (int)$logId : null;
    $ins->bind_param('ssisiii', $account, $ledgerKey, $idPemb, $ledgerIdtrx, $idPel, $baseAmt, $firstLog);
    $ins->execute(); $ins->close();
    $sel = $db->prepare("SELECT state FROM paylist_legacy_ambiguity WHERE account = ? AND ledger_key = ? LIMIT 1");
    $sel->bind_param('ss', $account, $ledgerKey);
    $sel->execute();
    $r = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$r) throw new RuntimeException('klaim ambiguitas legacy tidak tercatat');
    return (string)$r['state'] !== 'released';
}
function paylist_legacy_ambiguity_release(mysqli $db, $idPelanggan, $base, $evidenceKey, $logId) {
    // Dipanggil DI DALAM transaksi pelepasan operator berbukti:
    // tandai semua karantina pelanggan+dasar ini released bersama
    // ikatan pelepasan (atomik). Tabel hilang = throw -> rollback.
    $account = paylist_evidence_account();
    $idPel = (int)$idPelanggan; $baseAmt = (int)ceil((float)$base);
    $ev = (string)$evidenceKey; $lid = (int)$logId;
    $upd = $db->prepare("UPDATE paylist_legacy_ambiguity SET state = 'released', evidence_key = ?, released_log_id = ?, released_at = NOW() WHERE account = ? AND id_pelanggan = ? AND base_amount = ? AND state = 'quarantined'");
    $upd->bind_param('sisii', $ev, $lid, $account, $idPel, $baseAmt);
    $upd->execute();
    $n = $upd->affected_rows;
    $upd->close();
    return $n;
}
// Kunci nominal kanonis (Audit41 urutan lock): INSERT IGNORE baris
// kunci (current read) lalu SELECT ... FOR UPDATE. WAJIB pernyataan
// pertama transaksi settlement — plain SELECT sebelum ini membuka
// snapshot REPEATABLE-READ basi yang membuat INSERT kunci berakhir
// errno 1020 sesudah pemegang lain commit (fix1020). Urutan lock
// seragam manual+auto: nominal -> pelanggan/mitra -> payment.
function paylist_amount_lock_acquire(mysqli $db, $amount) {
    $account = paylist_evidence_account();
    $amount = (int)$amount;
    if ($amount <= 0) throw new RuntimeException('nominal kunci tidak valid');
    $ins = $db->prepare("INSERT IGNORE INTO paylist_spent_amount_locks (account, amount) VALUES (?, ?)");
    $ins->bind_param('si', $account, $amount);
    $ins->execute(); $ins->close();
    $sel = $db->prepare("SELECT account FROM paylist_spent_amount_locks WHERE account = ? AND amount = ? FOR UPDATE");
    $sel->bind_param('si', $account, $amount);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$row) throw new RuntimeException('baris kunci nominal tidak tersedia');
    return true;
}
function paylist_manual_ledger_hold(mysqli $db, $amount, $candidatePelanggan = null, $candidateBase = null, $excludeIdtrx = null, $logId = null) {
    $amount = (int)$amount;
    if ($amount <= 0) return null;
    $days = (int)PAYLIST_MANUAL_LEDGER_WINDOW_DAYS;
    $wib = paylist_tanggal_wib();
    $baseInt = $candidateBase !== null ? (int)ceil((float)$candidateBase) : -1;
    $pelInt = $candidatePelanggan !== null ? (int)$candidatePelanggan : -1;
    // Pindai: baris manual yang nominalnya persis / pelanggan kandidat
    // (tanpa batas tanggal untuk identitas kandidat — permanen), atau
    // baris berkode dalam jendela untuk nominal harapan. Urutan
    // terbaru dulu; baris yang sudah dilepas berbukti dilewati.
    $sel = $db->prepare("SELECT m.id_pembayaran, m.idtrx, m.id_pelanggan, m.tagihan, m.tanggal_pembayaran, p.id AS payment_id, p.tagihan AS p_tagihan, p.kode_unik FROM pemasukan m LEFT JOIN payment p ON p.idtrx = m.idtrx WHERE m.tipe_payment = 'manual' AND (CAST(m.tagihan AS DECIMAL(14,2)) = ? OR m.id_pelanggan = ? OR (p.kode_unik IS NOT NULL AND m.tanggal_pembayaran BETWEEN DATE_SUB(?, INTERVAL ? DAY) AND DATE_ADD(?, INTERVAL 1 DAY))) ORDER BY m.tanggal_pembayaran DESC, m.id_pembayaran DESC");
    if ($sel === false) throw new RuntimeException('pindai ledger manual gagal disiapkan');
    $sel->bind_param('iisis', $amount, $pelInt, $wib, $days, $wib);
    $sel->execute();
    $res = $sel->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) $rows[] = $row;
    $sel->close();
    $windowStart = (new DateTimeImmutable($wib, new DateTimeZone('Asia/Jakarta')))
        ->modify('-' . $days . ' days')->format('Y-m-d');
    $windowEnd = (new DateTimeImmutable($wib, new DateTimeZone('Asia/Jakarta')))
        ->modify('+1 day')->format('Y-m-d');
    foreach ($rows as $row) {
        if ($excludeIdtrx !== null && (string)$row['idtrx'] === (string)$excludeIdtrx) continue;
        $tagihan = paylist_manual_tagihan_nominal($row['tagihan']);
        $tgl = (string)$row['tanggal_pembayaran'];
        $inWindow = ($tgl >= $windowStart && $tgl <= $windowEnd);
        $kind = null;
        if ($inWindow && $tagihan === $amount) {
            $kind = 'nominal-manual-persis';
        } elseif ($inWindow && $row['payment_id'] !== null && $row['kode_unik'] !== null) {
            $expected = paylist_expected_nominal(paylist_base_from_payment_row(['tagihan' => $row['p_tagihan']]), (int)$row['kode_unik']);
            if ($expected === $amount) $kind = 'nominal-harapan-payment-manual';
        }
        if ($kind === null && $candidatePelanggan !== null && $candidateBase !== null
            && (int)$row['id_pelanggan'] === (int)$candidatePelanggan
            && $tagihan === (int)ceil((float)$candidateBase)) {
            $kind = $inWindow ? 'pelanggan+dasar-kandidat' : 'pelanggan+dasar-legacy-permanen';
        }
        if ($kind === null) continue;
        $found = ['id_pembayaran' => (int)$row['id_pembayaran'], 'idtrx' => (string)$row['idtrx'],
                  'id_pelanggan' => (int)$row['id_pelanggan'], 'tagihan' => $tagihan,
                  'tanggal_pembayaran' => $tgl,
                  'payment_id' => $row['payment_id'] !== null ? (int)$row['payment_id'] : null,
                  'kode_unik' => $row['kode_unik'] !== null ? (int)$row['kode_unik'] : null,
                  'match_kind' => $kind];
        if ($kind === 'pelanggan+dasar-legacy-permanen' || $kind === 'pelanggan+dasar-kandidat') {
            // Karantina durable per baris ledger; yang sudah dilepas
            // berbukti tidak menahan lagi (berulang sah terjaga).
            if (!paylist_legacy_ambiguity_record($db, $found, $logId)) continue;
        }
        return $found;
    }
    return null;
}
'''
s = s[:start] + new_hold + s[end:]
print('OK hold permanen + ambiguity + amount lock')

# --- 2. manual_claim_plant pakai helper kunci ---
s = rep(s, """    $insLock = $db->prepare("INSERT IGNORE INTO paylist_spent_amount_locks (account, amount) VALUES (?, ?)");
    $insLock->bind_param('si', $account, $amount);
    $insLock->execute(); $insLock->close();
    $selLock = $db->prepare("SELECT account FROM paylist_spent_amount_locks WHERE account = ? AND amount = ? FOR UPDATE");
    $selLock->bind_param('si', $account, $amount);
    $selLock->execute();
    $lockRow = $selLock->get_result()->fetch_assoc();
    $selLock->close();
    if (!$lockRow) throw new RuntimeException('baris kunci nominal manual tidak tersedia');""",
"""    paylist_amount_lock_acquire($db, $amount);""", 'manual_claim_plant kunci kanonis')

# --- 3. claim_spent pakai helper ---
s = rep(s, """        $ins = $db->prepare("INSERT IGNORE INTO paylist_spent_amount_locks (account, amount) VALUES (?, ?)");
        $ins->bind_param('si', $account, $amount);
        $ins->execute(); $ins->close();
        $sel = $db->prepare("SELECT account FROM paylist_spent_amount_locks WHERE account = ? AND amount = ? FOR UPDATE");
        $sel->bind_param('si', $account, $amount);
        $sel->execute();
        $lockRow = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$lockRow) return [false, 'klaim spent gagal: baris kunci nominal tidak tersedia — pelunasan ditahan, periksa manual'];""",
"""        paylist_amount_lock_acquire($db, $amount);""", 'claim_spent kunci kanonis')

# --- 4. matcher: teruskan logId ke hold kandidat ---
s = rep(s, "$manualIdHold = paylist_manual_ledger_hold($db, (int)$amount, (int)$mid, paylist_base_from_payment_row($hits[0]), null);",
"$manualIdHold = paylist_manual_ledger_hold($db, (int)$amount, (int)$mid, paylist_base_from_payment_row($hits[0]), null, $logId);",
'matcher hold logId')

# --- 5. pelepasan atomik ambiguity di manual_release/resolve/force ---
# manual_release
s = rep(s, """        [$relOk, $relNote] = paylist_manual_release_create($db, $logId, $paymentId, $evKey, $oleh, $provider, (int)$log['amount'], 'manual-release');
        if (!$relOk) { $db->rollback(); $out['note'] = $relNote; return $out; }""",
"""        [$relOk, $relNote] = paylist_manual_release_create($db, $logId, $paymentId, $evKey, $oleh, $provider, (int)$log['amount'], 'manual-release');
        if (!$relOk) { $db->rollback(); $out['note'] = $relNote; return $out; }
        // Audit41: pelepasan karantina legacy pelanggan+dasar atomik
        // dalam transaksi yang sama (bukti yang sama, log yang sama).
        paylist_legacy_ambiguity_release($db, (int)$prof['id_pelanggan'], paylist_base_from_payment_row($prof), $evKey, $logId);""",
'manual_release ambiguity release')
# resolve
s = rep(s, """        [$relOk, $relNote] = paylist_manual_release_create($db, $logId, $paymentId, paylist_evidence_key($buktiFull, $provider), $oleh, $provider, (int)$log['amount'], 'resolve');
        if (!$relOk) { $db->rollback(); $out['note'] = $relNote; return $out; }""",
"""        [$relOk, $relNote] = paylist_manual_release_create($db, $logId, $paymentId, paylist_evidence_key($buktiFull, $provider), $oleh, $provider, (int)$log['amount'], 'resolve');
        if (!$relOk) { $db->rollback(); $out['note'] = $relNote; return $out; }
        paylist_legacy_ambiguity_release($db, (int)$prof['id_pelanggan'], paylist_base_from_payment_row($prof), paylist_evidence_key($buktiFull, $provider), $logId);""",
'resolve ambiguity release')
save(p,s)

# ================= paylist_apply.php =================
p='paylist/paylist_apply.php'; s=load(p)
# topup: teruskan amount/title/text pra-transaksi
s = rep(s, "        return paylist_apply_topup($db, $logId, $pay, $refKlaim);",
"        return paylist_apply_topup($db, $logId, $pay, $refKlaim, (int)($log['amount'] ?? 0), (string)($log['raw_title'] ?? ''), (string)($log['raw_text'] ?? ''));",
'topup amount pra-tx')
# hold di apply teruskan logId
s = rep(s, "$manualHoldA = paylist_manual_ledger_hold($db, (int)($log['amount'] ?? 0), (int)$idPelanggan, paylist_base_from_payment_row($pay), (string)$idtrx);",
"$manualHoldA = paylist_manual_ledger_hold($db, (int)($log['amount'] ?? 0), (int)$idPelanggan, paylist_base_from_payment_row($pay), (string)$idtrx, (int)$logId);",
'apply hold logId')
# payment FOR UPDATE + revalidasi sesudah pelanggan terkunci, sebelum poin
s = rep(s, """        if (!$pel) { throw new Exception('pelanggan tidak ditemukan'); }

        $poin = 0;""",
"""        if (!$pel) { throw new Exception('pelanggan tidak ditemukan'); }
        // Audit41 urutan lock seragam: nominal (klaim spent di atas)
        // -> pelanggan -> payment. Baris payment dikunci eksplisit dan
        // divalidasi ulang dari keadaan terkunci (status/dasar/kode):
        // nominal event harus tetap nominal harapan baris terkunci;
        // kode/dasar berubah sejak matcher = target basi, rollback
        // tanpa settlement (bukan retarget ke invoice lain).
        $stmt = $db->prepare("SELECT id, idtrx, id_pelanggan, tagihan, kode_unik, status FROM payment WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $payId);
        $stmt->execute();
        $payLocked = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$payLocked || (string)$payLocked['status'] === 'PAID') { throw new Exception('baris payment sudah diproses pihak lain'); }
        if ($payLocked['kode_unik'] === null
            || paylist_expected_nominal(paylist_base_from_payment_row($payLocked), (int)$payLocked['kode_unik']) !== (int)($log['amount'] ?? 0)) {
            throw new Exception('klaim spent: target basi — kode/dasar payment berubah sejak matcher, pelunasan ditahan untuk tinjauan operator');
        }

        $poin = 0;""", 'apply payment FOR UPDATE revalidasi')
# bonus mitra FOR UPDATE (auto reguler)
s = rep(s, """                $stmt = $db->prepare("SELECT saldo FROM mitra WHERE nama_mitra = ?");
                $stmt->bind_param('s', $namaMitra);""",
"""                $stmt = $db->prepare("SELECT saldo FROM mitra WHERE nama_mitra = ? FOR UPDATE");
                $stmt->bind_param('s', $namaMitra);""", 'apply bonus mitra FOR UPDATE')
# catch reguler: catat karantina durable sesudah rollback
s = rep_first(s, """    } catch (Exception $e) {
        $db->rollback();
        $out['note'] = 'gagal: ' . $e->getMessage();
        // Audit35-butir6 (x1a/x1b): penolakan karena klaim-resi WAJIB
        // tercatat di baris log (apply_note) lewat commit khusus —
        // seperti deV2 — supaya operator tahu alasan penolakan dari
        // baris itu sendiri, bukan hanya dari JSON balasan yang
        // sementara. Hanya untuk konflik klaim; dijaga applied_at IS
        // NULL agar tidak pernah menimpa catatan apply sukses.
        if (strpos($e->getMessage(), 'sudah diklaim') !== false || strpos($e->getMessage(), 'klaim spent') !== false) {""",
"""    } catch (Throwable $e) {
        // Audit41: rollback eksplisit SEBELUM retry transaksi utuh
        // (1213/1205/1020) — snapshot/kunci percobaan gagal tidak
        // boleh terbawa; retry menilai ulang dari keadaan segar.
        try { $db->rollback(); } catch (Throwable $ignored) {}
        $out['note'] = 'gagal: ' . $e->getMessage();
        // Audit41 P0: karantina legacy yang terdeteksi di dalam
        // transaksi ikut rollback; catat ulang durable sesudah
        // rollback (autocommit) agar bukti karantina tidak hilang.
        if (strpos($e->getMessage(), 'ledger manual') !== false && function_exists('paylist_manual_ledger_hold')) {
            try { paylist_manual_ledger_hold($db, (int)($log['amount'] ?? 0), (int)$idPelanggan, paylist_base_from_payment_row($pay), (string)$idtrx, (int)$logId); }
            catch (Throwable $ignored) { /* apply_note di bawah tetap mencatat */ }
        }
        if (strpos($e->getMessage(), 'sudah diklaim') !== false || strpos($e->getMessage(), 'klaim spent') !== false) {""",
'apply catch rollback eksplisit + karantina durable')
# --- topup rewrite blok transaksi ---
s = rep(s, "function paylist_apply_topup(mysqli $db, $logId, $pay, $refKlaim = null) {",
"function paylist_apply_topup(mysqli $db, $logId, $pay, $refKlaim = null, $amountLog = 0, $titleLog = '', $textLog = '') {",
'topup signature')
old_topup = """        // A37 P0: klaim spent atomik juga di cabang top-up (nominal
        // notifikasi; judul/teks dibaca dari baris log).
        $stmtA37 = $db->prepare("SELECT amount, raw_title, raw_text FROM paylist_log WHERE id = ?");
        $stmtA37->bind_param('i', $logId);
        $stmtA37->execute();
        $logA37 = $stmtA37->get_result()->fetch_assoc();
        $stmtA37->close();
        [$spentOk, $spentErr] = paylist_claim_spent($db, $logId, (int)($logA37['amount'] ?? 0), $refKlaim, $payId, $idtrx, (string)($logA37['raw_title'] ?? ''), (string)($logA37['raw_text'] ?? ''));
        if (!$spentOk) { throw new Exception($spentErr); }"""
new_topup = """        // A37 P0 + Audit41: klaim spent atomik juga di cabang top-up.
        // Nominal/judul/teks dibaca PRA-transaksi oleh pemanggil:
        // plain SELECT di dalam transaksi sebelum kunci nominal
        // membuka snapshot basi (errno 1020, fix1020) — dilarang.
        // Urutan lock: nominal -> mitra (saldo FOR UPDATE) -> payment.
        [$spentOk, $spentErr] = paylist_claim_spent($db, $logId, (int)$amountLog, $refKlaim, $payId, $idtrx, (string)$titleLog, (string)$textLog);
        if (!$spentOk) { throw new Exception($spentErr); }"""
s = rep(s, old_topup, new_topup, 'topup tanpa plain SELECT pra-kunci')
# topup: mitra FOR UPDATE sebelum payment claim; susun ulang urutan
old2 = """        $metode = 'qris';
        $stmt = $db->prepare("UPDATE payment SET status = 'PAID', metode = ? WHERE id = ? AND status <> 'PAID'");
        $stmt->bind_param('si', $metode, $payId);
        $stmt->execute();
        $claimed = $stmt->affected_rows;
        $stmt->close();
        if ($claimed !== 1) { throw new Exception('baris payment sudah diproses pihak lain'); }

        $stmt = $db->prepare("SELECT id_mitra, nama_mitra, saldo FROM mitra WHERE no_hp = ?");
        $stmt->bind_param('s', $noHp);
        $stmt->execute();
        $mitra = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$mitra) { throw new Exception('mitra tidak ditemukan'); }
"""
new2 = """        // Audit41 P1 riwayat topup: saldo mitra dikunci FOR UPDATE
        // SEBELUM kredit; saldo_before/after riwayat dibaca dari
        // baris terkunci sehingga dua topup konkuren berbeda nominal
        // menghasilkan riwayat sekuensial persis (before/after
        // berantai), bukan dua before yang sama.
        $stmt = $db->prepare("SELECT id_mitra, nama_mitra, saldo FROM mitra WHERE no_hp = ? FOR UPDATE");
        $stmt->bind_param('s', $noHp);
        $stmt->execute();
        $mitra = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$mitra) { throw new Exception('mitra tidak ditemukan'); }
        $stmt = $db->prepare("SELECT id, status FROM payment WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $payId);
        $stmt->execute();
        $payLockedT = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$payLockedT || (string)$payLockedT['status'] === 'PAID') { throw new Exception('baris payment sudah diproses pihak lain'); }
        $metode = 'qris';
        $stmt = $db->prepare("UPDATE payment SET status = 'PAID', metode = ? WHERE id = ? AND status <> 'PAID'");
        $stmt->bind_param('si', $metode, $payId);
        $stmt->execute();
        $claimed = $stmt->affected_rows;
        $stmt->close();
        if ($claimed !== 1) { throw new Exception('baris payment sudah diproses pihak lain'); }
"""
s = rep(s, old2, new2, 'topup mitra FOR UPDATE urutan lock')
# topup catch Throwable + rollback eksplisit (blok kedua yang tersisa)
s = rep(s, """    } catch (Exception $e) {
        $db->rollback();
        $out['note'] = 'gagal: ' . $e->getMessage();""",
"""    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $ignored) {}
        $out['note'] = 'gagal: ' . $e->getMessage();""", 'topup catch rollback eksplisit')
save(p,s)

# ================= effect_outbox.php =================
p='paylist/effect_outbox.php'; s=load(p)
# enqueue canonical source
s = rep(s, """function paylist_effect_enqueue(mysqli $db, $logId, $kind, array $payload, $source = 'qris') {
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);""",
"""function paylist_effect_enqueue(mysqli $db, $logId, $kind, array $payload, $source = 'qris') {
    // Audit41 P1 namespace source kanonis: source kolom adalah
    // otoritas; payload yang menyebut source berbeda DITOLAK
    // (bukan dipercaya/ditimpa diam-diam), payload tanpa source
    // dicap source kanonis agar semua jalur konsisten.
    if (isset($payload['source']) && (string)$payload['source'] !== (string)$source) {
        throw new InvalidArgumentException('source payload outbox tidak cocok dengan source kanonis: payload=' . (string)$payload['source'] . ' kanonis=' . (string)$source);
    }
    $payload['source'] = $source;
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);""",
'enqueue source kanonis')
# prov_create source validasi keras + duplicate fallback source
s = rep(s, "            $srcProv = in_array($source, ['qris', 'manual'], true) ? $source : 'qris';",
"""            if (!in_array($source, ['qris', 'manual'], true)) throw new InvalidArgumentException('source provisioning tidak dikenal: ' . $source);
            $srcProv = $source;""", 'prov_create source keras')
s = rep(s, """            $f = $db->prepare("SELECT id, log_id FROM paylist_mikrotik_provisioning WHERE id_pelanggan = ? AND generation = ? LIMIT 1");
            $f->bind_param('ii', $idPelanggan, $gen);
            $f->execute();
            $row = $f->get_result()->fetch_assoc();
            $f->close();
            if ($row && (int)$row['log_id'] === $logId) return [(int)$row['id'], $gen];
            throw $e;""",
"""            // Audit41: fallback duplikat WAJIB cocok source+log_id;
            // log_id numerik sama dari namespace lain (manual
            // payment.id vs QRIS log.id) BUKAN baris yang sama.
            $f = $db->prepare("SELECT id, log_id, source FROM paylist_mikrotik_provisioning WHERE id_pelanggan = ? AND generation = ? LIMIT 1");
            $f->bind_param('ii', $idPelanggan, $gen);
            $f->execute();
            $row = $f->get_result()->fetch_assoc();
            $f->close();
            if ($row && (int)$row['log_id'] === $logId && (string)$row['source'] === (string)$source) return [(int)$row['id'], $gen];
            if ($row && (int)$row['log_id'] === $logId) throw new RuntimeException('konflik provisioning: log_id numerik sama tetapi source berbeda (' . (string)$row['source'] . ' vs ' . (string)$source . ') — ditolak, periksa manual');
            throw $e;""", 'prov duplicate fallback source')
# requeue namespace
s = rep(s, """        $sel = $db->prepare("SELECT id, payload FROM paylist_effect_outbox WHERE kind = 'mikrotik' AND status IN ('failed','cancelled')");
        $sel->execute();
        $rows = $sel->get_result()->fetch_all(MYSQLI_ASSOC);
        $sel->close();
        $nOut = 0;
        foreach ($rows as $r) {
            $pl = json_decode((string)$r['payload'], true);
            if (!is_array($pl) || (int)($pl['provisioning_id'] ?? 0) !== (int)$provId) continue;""",
"""        $srcProvRq = in_array($prov['source'] ?? 'qris', ['qris', 'manual'], true) ? (string)$prov['source'] : null;
        if ($srcProvRq === null) { $db->rollback(); return [false, 'requeue ditolak: source provisioning tidak dikenal — periksa manual']; }
        $sel = $db->prepare("SELECT id, source, log_id, payload FROM paylist_effect_outbox WHERE kind = 'mikrotik' AND status IN ('failed','cancelled')");
        $sel->execute();
        $rows = $sel->get_result()->fetch_all(MYSQLI_ASSOC);
        $sel->close();
        $nOut = 0;
        foreach ($rows as $r) {
            $pl = json_decode((string)$r['payload'], true);
            if (!is_array($pl) || (int)($pl['provisioning_id'] ?? 0) !== (int)$provId) continue;
            // Audit41: baris outbox terikat provisioning ini tetapi
            // namespace source/log_id berbeda = tidak cocok, tolak
            // seluruh requeue (jangan reset baris namespace lain).
            if ((string)$r['source'] !== $srcProvRq || (int)$r['log_id'] !== (int)$prov['log_id']
                || (isset($pl['source']) && (string)$pl['source'] !== (string)$r['source'])) {
                $db->rollback();
                return [false, 'requeue ditolak: baris outbox ' . (int)$r['id'] . ' source/log_id tidak cocok dengan provisioning ' . $provId . ' (' . (string)$r['source'] . '/' . (int)$r['log_id'] . ' vs ' . $srcProvRq . '/' . (int)$prov['log_id'] . ') — periksa manual'];
            }""", 'requeue namespace source')
# WA execute canonical source + gateway fail-closed
s = rep(s, """function paylist_effect_execute_wa(array $payload, $logId = null, $db = null) {
    $phone = (string)($payload['phone'] ?? '');
    $message = (string)($payload['message'] ?? '');
    if ($phone === '' || $message === '') return [false, null, 'payload wa tidak lengkap'];
    $srcWa = (($payload['source'] ?? 'qris') === 'manual') ? 'manual' : 'qris';""",
"""function paylist_effect_execute_wa(array $payload, $logId = null, $db = null, $sourceKanonis = null) {
    $phone = (string)($payload['phone'] ?? '');
    $message = (string)($payload['message'] ?? '');
    if ($phone === '' || $message === '') return [false, null, 'payload wa tidak lengkap'];
    // Audit41: source kanonis dari kolom baris outbox (worker),
    // BUKAN payload. Payload menyebut source berbeda = tolak
    // terminal; tanpa source kanonis eksplisit = fail-closed
    // (dedupe namespace tidak boleh ditebak dari payload).
    if ($sourceKanonis === null || !in_array($sourceKanonis, ['qris', 'manual'], true)) {
        return [false, null, 'TERMINAL-SOURCE-MISMATCH: source kanonis outbox tidak diberikan/tidak dikenal — kirim WA ditolak'];
    }
    if (isset($payload['source']) && (string)$payload['source'] !== (string)$sourceKanonis) {
        return [false, null, 'TERMINAL-SOURCE-MISMATCH: payload source=' . (string)$payload['source'] . ' != source kanonis=' . (string)$sourceKanonis . ' — kirim WA ditolak'];
    }
    $srcWa = $sourceKanonis;""", 'WA source kanonis')
s = rep(s, """        // A37 P1: URL gateway WA dapat diganti lewat environment
        // operator (PAYLIST_WA_GATEWAY_URL) untuk stub staging —
        // bawaan tetap gateway produksi warganet. Nilai env hanya
        // dikendalikan operator/cron (bukan input pengguna); skema
        // selain http/https ditolak ke bawaan.
        $waUrl = getenv('PAYLIST_WA_GATEWAY_URL');
        if (!is_string($waUrl) || !preg_match('#^https?://#', $waUrl)) {
            $waUrl = 'https://wawarga.netter.my.id/send/message';
        }""",
"""        // Audit41 P1: gateway WA WAJIB dikonfigurasi eksplisit lewat
        // environment operator (PAYLIST_WA_GATEWAY_URL). Env hilang/
        // invalid = FAIL-CLOSED ke stub terisolasi (tidak ada kirim
        // live sama sekali; baris requeue dengan backoff sampai
        // operator memasang URL yang benar — staging: URL stub
        // lokal; produksi nanti: URL gateway resmi dipasang
        // eksplisit di environment worker, bukan fallback kode).
        $waUrl = getenv('PAYLIST_WA_GATEWAY_URL');
        $waParts = is_string($waUrl) ? parse_url($waUrl) : false;
        if (!is_string($waUrl) || $waParts === false
            || !in_array(strtolower((string)($waParts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($waParts['host'])) {
            return [false, null, 'gateway WA tidak dikonfigurasi eksplisit (PAYLIST_WA_GATEWAY_URL hilang/invalid) — fail-closed stub terisolasi, tidak ada kirim live'];
        }""", 'WA gateway fail-closed')
# worker SELECT source + pass canonical + payload mismatch terminal
s = rep(s, '$res = $db->query("SELECT id, log_id, kind, payload, attempts FROM paylist_effect_outbox',
'$res = $db->query("SELECT id, source, log_id, kind, payload, attempts FROM paylist_effect_outbox',
'worker SELECT source')
s = rep(s, """            $klaim = paylist_effect_claim($db, $oid);
            if ($klaim === null) { $stats['skipped']++; continue; }
            [$token, $attempts] = $klaim;""",
"""            $klaim = paylist_effect_claim($db, $oid);
            if ($klaim === null) { $stats['skipped']++; continue; }
            [$token, $attempts] = $klaim;
            // Audit41: payload source tidak cocok kolom kanonis =
            // batalkan terminal, jangan eksekusi namespace salah.
            if (isset($payload['source']) && (string)$payload['source'] !== (string)($row['source'] ?? '')) {
                $doneM = paylist_effect_finalize($db, $oid, $token, $attempts, (string)$row['kind'], $payload, false, null, 'TERMINAL-SOURCE-MISMATCH: payload source=' . (string)$payload['source'] . ' != source kanonis=' . (string)($row['source'] ?? ''));
                if ($doneM) $stats['cancelled']++; else $stats['skipped']++;
                continue;
            }""", 'worker payload source mismatch')
s = s.replace("paylist_effect_execute_wa($payload, (int)$row['log_id'], $db)",
              "paylist_effect_execute_wa($payload, (int)$row['log_id'], $db, (string)($row['source'] ?? ''))")
print('OK worker WA source kanonis x2')
save(p,s)
print('PATCH-SELESAI')
