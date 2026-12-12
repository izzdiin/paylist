#!/usr/bin/env python3
# Audit40 poin 1/2/4: patch staging dari salinan live audit39.
import pathlib, sys
ROOT = pathlib.Path(__file__).parent

def patch(rel, pairs):
    p = ROOT / rel
    s = p.read_text()
    for old, new in pairs:
        if s.count(old) != 1:
            print(f"ANCHOR GAGAL {rel}: count={s.count(old)} :: {old[:120]!r}")
            sys.exit(1)
        s = s.replace(old, new)
    p.write_text(s)
    print("patched", rel)

MATCH_ADD = r'''
// ===== Audit40 poin 1/2/4 (keputusan owner 12 Des 2026 17:12 WIB) =====
// Tanggal manual = tanggal server zona Asia/Jakarta EKSPLISIT di kode,
// bukan timezone container/DB/default PHP. $timestamp null = sekarang.
function paylist_tanggal_wib($timestamp = null) {
    $ts = $timestamp === null ? time() : (int)$timestamp;
    return (new DateTimeImmutable('@' . $ts))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
        ->format('Y-m-d');
}
if (!defined('PAYLIST_MANUAL_LEDGER_WINDOW_DAYS')) {
    define('PAYLIST_MANUAL_LEDGER_WINDOW_DAYS', 7);
}
function paylist_manual_tagihan_nominal($tagihan) {
    $s = trim((string)$tagihan);
    if (preg_match('/^\d+(\.\d{1,2})?$/', $s)) return (int)round((float)$s);
    $digits = preg_replace('/\D+/', '', $s);
    return $digits === '' ? 0 : (int)$digits;
}
// Rekonsiliasi ledger manual warganet (port pola deV2 Audit38):
// pemasukan tipe_payment='manual' dalam jendela 7 hari dari tanggal
// WIB hari ini. Cocok bila tagihan manual == nominal event persis,
// nominal harapan payment manual (join idtrx, kode_unik masih ada)
// == nominal event, atau identitas kandidat pelanggan+dasar sama.
// Ledger legacy backdate >7 hari tanpa klaim tidak menahan (residual
// heuristik yang sama seperti deV2, dicatat apa adanya).
function paylist_manual_ledger_hold(mysqli $db, $amount, $candidatePelanggan = null, $candidateBase = null, $excludeIdtrx = null) {
    $amount = (int)$amount;
    if ($amount <= 0) return null;
    $days = (int)PAYLIST_MANUAL_LEDGER_WINDOW_DAYS;
    $wib = paylist_tanggal_wib();
    $baseInt = $candidateBase !== null ? (int)ceil((float)$candidateBase) : -1;
    $pelInt = $candidatePelanggan !== null ? (int)$candidatePelanggan : -1;
    $sel = $db->prepare("SELECT m.id_pembayaran, m.idtrx, m.id_pelanggan, m.tagihan, m.tanggal_pembayaran, p.id AS payment_id, p.tagihan AS p_tagihan, p.kode_unik FROM pemasukan m LEFT JOIN payment p ON p.idtrx = m.idtrx WHERE m.tipe_payment = 'manual' AND m.tanggal_pembayaran BETWEEN DATE_SUB(?, INTERVAL ? DAY) AND DATE_ADD(?, INTERVAL 1 DAY) AND (CAST(m.tagihan AS DECIMAL(14,2)) = ? OR CAST(m.tagihan AS DECIMAL(14,2)) = ? OR m.id_pelanggan = ? OR p.kode_unik IS NOT NULL) ORDER BY m.tanggal_pembayaran DESC, m.id_pembayaran DESC");
    if ($sel === false) throw new RuntimeException('pindai ledger manual gagal disiapkan');
    $sel->bind_param('sisiii', $wib, $days, $wib, $amount, $baseInt, $pelInt);
    $sel->execute();
    $res = $sel->get_result();
    $found = null;
    while ($row = $res->fetch_assoc()) {
        if ($excludeIdtrx !== null && (string)$row['idtrx'] === (string)$excludeIdtrx) continue;
        $tagihan = paylist_manual_tagihan_nominal($row['tagihan']);
        $kind = null;
        if ($tagihan === $amount) {
            $kind = 'nominal-manual-persis';
        } elseif ($row['payment_id'] !== null && $row['kode_unik'] !== null) {
            $expected = paylist_expected_nominal(paylist_base_from_payment_row(['tagihan' => $row['p_tagihan']]), (int)$row['kode_unik']);
            if ($expected === $amount) $kind = 'nominal-harapan-payment-manual';
        }
        if ($kind === null && $candidatePelanggan !== null && $candidateBase !== null
            && (int)$row['id_pelanggan'] === (int)$candidatePelanggan
            && $tagihan === (int)ceil((float)$candidateBase)) {
            $kind = 'pelanggan+dasar-kandidat';
        }
        if ($kind !== null) {
            $found = ['id_pembayaran' => (int)$row['id_pembayaran'], 'idtrx' => (string)$row['idtrx'],
                      'id_pelanggan' => (int)$row['id_pelanggan'], 'tagihan' => $tagihan,
                      'tanggal_pembayaran' => (string)$row['tanggal_pembayaran'],
                      'payment_id' => $row['payment_id'] !== null ? (int)$row['payment_id'] : null,
                      'match_kind' => $kind];
            break;
        }
    }
    $sel->close();
    return $found;
}
// Tanam klaim spent manual-ledger DI DALAM transaksi settlement
// manual pemanggil (finance/manual_in.php). Baris kunci nominal
// FOR UPDATE menyerikan lomba manual vs otomatis atas nominal sama
// (kunci yang sama dipakai paylist_claim_spent di apply).
// Kembali [status, info]:
//  'planted'       klaim manual-ledger baru tertanam;
//  'exists-recent' klaim jalur lain atas nominal sama baru lahir
//                  <600 detik — pemanggil WAJIB rollback + 409
//                  (keputusan owner poin 4: TANPA override; field
//                  override/force kiriman klien tidak dibaca sama
//                  sekali di jalur ini). Pembayaran sah kedua
//                  dipulihkan lewat rekonsiliasi manual berbukti
//                  (paylist_manual_release), bukan override 409.
//  'exists-old'    klaim lama (>=600 detik) sudah ada; klaim manual
//                  tetap ditanam (identity_key per payment) dan
//                  settlement boleh jalan.
// Kode unik NULL tidak sampai sini (nominal harapan tidak diketahui);
// lapis ledger 7 hari yang menahan event-nya.
function paylist_manual_claim_plant(mysqli $db, $amount, $paymentId, $idtrx) {
    $account = paylist_evidence_account();
    $amount = (int)$amount; $paymentId = (int)$paymentId;
    $identityKey = 'manual-ledger:' . $paymentId;
    $insLock = $db->prepare("INSERT IGNORE INTO paylist_spent_amount_locks (account, amount) VALUES (?, ?)");
    $insLock->bind_param('si', $account, $amount);
    $insLock->execute(); $insLock->close();
    $selLock = $db->prepare("SELECT account FROM paylist_spent_amount_locks WHERE account = ? AND amount = ? FOR UPDATE");
    $selLock->bind_param('si', $account, $amount);
    $selLock->execute();
    $lockRow = $selLock->get_result()->fetch_assoc();
    $selLock->close();
    if (!$lockRow) throw new RuntimeException('baris kunci nominal manual tidak tersedia');
    $sel = $db->prepare("SELECT identity_key, log_id, payment_id, TIMESTAMPDIFF(SECOND, claimed_at, NOW()) AS age_seconds FROM paylist_spent_claims WHERE account = ? AND amount = ? ORDER BY claimed_at ASC");
    $sel->bind_param('si', $account, $amount);
    $sel->execute();
    $res = $sel->get_result();
    $recent = null; $old = null; $own = null;
    while ($row = $res->fetch_assoc()) {
        if ((string)$row['identity_key'] === $identityKey) { $own = $row; continue; }
        if ((int)$row['age_seconds'] < 600) { if ($recent === null) $recent = $row; }
        elseif ($old === null) $old = $row;
    }
    $sel->close();
    if ($recent !== null) {
        return ['exists-recent', ['identity_key' => (string)$recent['identity_key'],
            'log_id' => (int)$recent['log_id'],
            'payment_id' => $recent['payment_id'] !== null ? (int)$recent['payment_id'] : null,
            'age_seconds' => (int)$recent['age_seconds']]];
    }
    if ($own !== null) {
        return [(int)$own['age_seconds'] < 600 ? 'exists-recent' : 'exists-old',
            ['identity_key' => $identityKey, 'log_id' => 0, 'payment_id' => $paymentId,
             'age_seconds' => (int)$own['age_seconds']]];
    }
    $fp = hash('sha256', 'a40-manual-ledger' . "\0" . $account . "\0" . $amount . "\0" . $paymentId);
    $idtrxStr = (string)$idtrx;
    $ins = $db->prepare("INSERT INTO paylist_spent_claims (account, amount, identity_key, receipt_ref, fingerprint_hash, log_id, payment_id, idtrx) VALUES (?, ?, ?, NULL, ?, 0, ?, ?)");
    $ins->bind_param('sissis', $account, $amount, $identityKey, $fp, $paymentId, $idtrxStr);
    $ok = false; $errno = 0;
    try { $ok = $ins->execute(); if (!$ok) $errno = (int)$ins->errno; }
    catch (Throwable $e) {
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
        else { $ins->close(); throw $e; }
    }
    $ins->close();
    if (!$ok) throw new RuntimeException('tanam klaim manual-ledger gagal (errno ' . $errno . ')');
    if ($old !== null) {
        return ['exists-old', ['identity_key' => (string)$old['identity_key'],
            'log_id' => (int)$old['log_id'],
            'payment_id' => $old['payment_id'] !== null ? (int)$old['payment_id'] : null,
            'age_seconds' => (int)$old['age_seconds'], 'planted_identity_key' => $identityKey]];
    }
    return ['planted', ['identity_key' => $identityKey, 'payment_id' => $paymentId]];
}

'''

MATCHER_HOLD = r'''    // Penjaga ledger manual Audit40: event yang cocok dengan
    // pemasukan manual baru-baru ini ditahan SEBELUM kandidat dicari
    // (port deV2 Audit38). Pelepasan manual berbukti yang belum
    // terkonsumsi untuk log ini melewati penjaga (keputusan operator
    // sudah tercatat); selain itu fail-closed.
    $relA40 = paylist_manual_release_row($db, $logId);
    $relA40Ok = $relA40 && (int)$relA40['amount'] === (int)$amount && $relA40['consumed_at'] === null;
    if (!$relA40Ok) {
        try {
            $manualHold = paylist_manual_ledger_hold($db, (int)$amount);
        } catch (Throwable $e) {
            $note = 'ledger manual tidak dapat diperiksa (' . get_class($e) . ') — ditahan fail-closed untuk tinjauan operator; periksa manual';
            $upd = $db->prepare("UPDATE paylist_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_payment = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
            $upd->bind_param('si', $note, $logId);
            $upd->execute();
            $held = $upd->affected_rows === 1;
            $upd->close();
            if (!$held) {
                $chkM = $db->prepare("SELECT match_status FROM paylist_log WHERE id = ? AND applied_at IS NULL");
                $chkM->bind_param('i', $logId); $chkM->execute();
                $rowM = $chkM->get_result()->fetch_assoc(); $chkM->close();
                $held = $rowM && $rowM['match_status'] === 'logged';
            }
            if ($held) {
                return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'manual-ledger-unavailable', 'loser_noted' => true];
            }
            $manualHold = null;
        }
        if ($manualHold !== null) {
            $note = mb_substr('diduga pembayaran sama dengan ledger manual ' . $manualHold['idtrx'] . ' (' . $manualHold['tanggal_pembayaran'] . ', cocok ' . $manualHold['match_kind'] . ') — ditahan untuk tinjauan operator; lepas hanya dengan bukti independen', 0, 255);
            $upd = $db->prepare("UPDATE paylist_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_payment = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
            $upd->bind_param('si', $note, $logId);
            $upd->execute();
            $held = $upd->affected_rows === 1;
            $upd->close();
            if (!$held) {
                $chkM = $db->prepare("SELECT match_status FROM paylist_log WHERE id = ? AND applied_at IS NULL");
                $chkM->bind_param('i', $logId); $chkM->execute();
                $rowM = $chkM->get_result()->fetch_assoc(); $chkM->close();
                $held = $rowM && $rowM['match_status'] === 'logged';
            }
            if ($held) {
                return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'manual-ledger', 'manual_idtrx' => $manualHold['idtrx'], 'loser_noted' => true];
            }
        }
    }
    $hits = paylist_find_candidates($db, (int)$amount);'''

IDENTITY_HOLD = r'''        $mid = (string)$hits[0]['id_pelanggan'];
        $mpf = (int)$hits[0]['id'];
        // Audit40 identitas kandidat vs ledger manual: pelanggan sama
        // + dasar sama dengan pemasukan manual baru-baru ini (kasus
        // kode unik NULL) = diduga pembayaran yang sama sudah
        // dicatat manual. Pelepasan berbukti melewati penjaga ini.
        if (!$relA40Ok) {
            try {
                $manualIdHold = paylist_manual_ledger_hold($db, (int)$amount, (int)$mid, paylist_base_from_payment_row($hits[0]), null);
            } catch (Throwable $e) { $manualIdHold = ['idtrx' => '(ledger tidak terbaca)', 'tanggal_pembayaran' => '', 'match_kind' => 'manual-ledger-unavailable']; }
            // Kecualikan ledger milik kandidat sendiri: payment
            // kandidat masih UNPAID, jadi pemasukan manual ber-idtrx
            // sama tidak mungkin settlement kandidat ini; baris yang
            // cocok identitas adalah settlement payment sebelumnya.
            if ($manualIdHold !== null) {
                $note = mb_substr('diduga pembayaran sama dengan ledger manual ' . $manualIdHold['idtrx'] . ' (' . $manualIdHold['tanggal_pembayaran'] . ', cocok ' . $manualIdHold['match_kind'] . ') — ditahan untuk tinjauan operator; lepas hanya dengan bukti independen', 0, 255);
                $upd = $db->prepare("UPDATE paylist_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_payment = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
                $upd->bind_param('si', $note, $logId);
                $upd->execute();
                $held = $upd->affected_rows === 1;
                $upd->close();
                if (!$held) {
                    $chkM = $db->prepare("SELECT match_status FROM paylist_log WHERE id = ? AND applied_at IS NULL");
                    $chkM->bind_param('i', $logId); $chkM->execute();
                    $rowM = $chkM->get_result()->fetch_assoc(); $chkM->close();
                    $held = $rowM && $rowM['match_status'] === 'logged';
                }
                if ($held) {
                    return ['status' => 'logged', 'candidates' => 1, 'suspected' => true, 'via' => 'manual-ledger', 'manual_idtrx' => $manualIdHold['idtrx'], 'loser_noted' => true];
                }
            }
        }'''

patch('patched-wg/paylist/paylist_match.php', [
    ("function paylist_match_notification(mysqli $db, $logId) {",
     MATCH_ADD + "function paylist_match_notification(mysqli $db, $logId) {"),
    ("    $hits = paylist_find_candidates($db, (int)$amount);", MATCHER_HOLD),
    ("""        $mid = (string)$hits[0]['id_pelanggan'];
        $mpf = (int)$hits[0]['id'];""", IDENTITY_HOLD),
])

APPLY_HOLD = r'''    try {
        // Audit40: penegak ledger manual di apply (lomba matcher vs
        // settlement manual). Pelepasan manual berbukti yang belum
        // terkonsumsi untuk log+payment ini melewati penjaga;
        // selain itu rollback tanpa efek + catatan klaim.
        if (!function_exists('paylist_manual_ledger_hold')) {
            require_once __DIR__ . '/paylist_match.php';
        }
        $relA40 = function_exists('paylist_manual_release_row') ? paylist_manual_release_row($db, $logId) : null;
        $relA40Ok = $relA40 && (int)$relA40['payment_id'] === $payId
            && (int)$relA40['amount'] === (int)($log['amount'] ?? 0) && $relA40['consumed_at'] === null;
        if (!$relA40Ok) {
            $manualHoldA = paylist_manual_ledger_hold($db, (int)($log['amount'] ?? 0), (int)$idPelanggan, paylist_base_from_payment_row($pay), (string)$idtrx);
            if ($manualHoldA !== null) {
                throw new Exception('klaim spent: ledger manual ' . $manualHoldA['idtrx'] . ' (' . $manualHoldA['match_kind'] . ') — pelunasan otomatis ditahan, lepas manual berbukti bila memang pembayaran berbeda');
            }
        }
        // A37 P0: klaim spent durable ATOMIK di dalam transaksi apply'''

patch('patched-wg/paylist/paylist_apply.php', [
    ("""    try {
        // A37 P0: klaim spent durable ATOMIK di dalam transaksi apply""", APPLY_HOLD),
])

patch('patched-wg/paylist/effect_outbox.php', [
    ("function paylist_effect_enqueue(mysqli $db, $logId, $kind, array $payload) {",
     "function paylist_effect_enqueue(mysqli $db, $logId, $kind, array $payload, $source = 'qris') {"),
    ("""    if ((int)$logId <= 0) throw new InvalidArgumentException('log_id outbox tidak valid');""",
     """    if ((int)$logId <= 0) throw new InvalidArgumentException('log_id outbox tidak valid');
    // Audit40: source membedakan log_id baris log QRIS dari payment.id
    // settlement manual (kunci unik (source, log_id, kind), pola deV2).
    if (!in_array($source, ['qris', 'manual'], true)) throw new InvalidArgumentException('source outbox tidak dikenal: ' . $source);"""),
    ("""        $stmt = $db->prepare("INSERT INTO paylist_effect_outbox (log_id, kind, payload) VALUES (?, ?, ?)");
        $stmt->bind_param('iss', $logId, $kind, $json);""",
     """        $stmt = $db->prepare("INSERT INTO paylist_effect_outbox (log_id, source, kind, payload) VALUES (?, ?, ?, ?)");
        $stmt->bind_param('isss', $logId, $source, $kind, $json);"""),
    ("function paylist_mikrotik_prov_create(mysqli $db, $logId, $idPelanggan, $username, $layanan, $router, $statusSebelum = null) {",
     "function paylist_mikrotik_prov_create(mysqli $db, $logId, $idPelanggan, $username, $layanan, $router, $statusSebelum = null, $source = 'qris') {"),
    ("""            $ins = $db->prepare("INSERT INTO paylist_mikrotik_provisioning (id_pelanggan, log_id, source, router, username, desired_profile, generation, status, last_known_profile, expected_prior_profile) VALUES (?, ?, 'qris', ?, ?, ?, ?, 'pending', ?, ?)");
            $ins->bind_param('iisssiss', $idPelanggan, $logId, $router, $username, $layanan, $gen, $prevKnown, $expectedPrior);""",
     """            $srcProv = in_array($source, ['qris', 'manual'], true) ? $source : 'qris';
            $ins = $db->prepare("INSERT INTO paylist_mikrotik_provisioning (id_pelanggan, log_id, source, router, username, desired_profile, generation, status, last_known_profile, expected_prior_profile) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)");
            $ins->bind_param('iissssiss', $idPelanggan, $logId, $srcProv, $router, $username, $layanan, $gen, $prevKnown, $expectedPrior);"""),
    ("""            $chk = $db->prepare("SELECT id, status FROM paylist_effect_outbox WHERE log_id = ? AND kind = 'mikrotik' LIMIT 1");
            $logIdProv = (int)$prov['log_id'];
            $chk->bind_param('i', $logIdProv);""",
     """            $chk = $db->prepare("SELECT id, status FROM paylist_effect_outbox WHERE source = ? AND log_id = ? AND kind = 'mikrotik' LIMIT 1");
            $logIdProv = (int)$prov['log_id'];
            $srcProv = in_array($prov['source'] ?? 'qris', ['qris', 'manual'], true) ? (string)$prov['source'] : 'qris';
            $chk->bind_param('si', $srcProv, $logIdProv);"""),
    ("""    $dedupeKey = ($logId !== null && (int)$logId > 0) ? 'wg:effect-' . (int)$logId . '-wa' : null;""",
     """    $srcWa = (($payload['source'] ?? 'qris') === 'manual') ? 'manual' : 'qris';
    $dedupeKey = ($logId !== null && (int)$logId > 0)
        ? ($srcWa === 'manual' ? 'wg:effect-manual-' . (int)$logId . '-wa' : 'wg:effect-' . (int)$logId . '-wa')
        : null;"""),
    ("""        $chk = $db->prepare("SELECT message_id FROM paylist_effect_outbox WHERE log_id = ? AND kind = 'wa' AND message_id IS NOT NULL AND message_id <> '' LIMIT 1");
        $chk->bind_param('i', $logIdInt);""",
     """        $chk = $db->prepare("SELECT message_id FROM paylist_effect_outbox WHERE source = ? AND log_id = ? AND kind = 'wa' AND message_id IS NOT NULL AND message_id <> '' LIMIT 1");
        $chk->bind_param('si', $srcWa, $logIdInt);"""),
])

patch('patched-wg/finance/history_proforma.php', [
    ("""$username = $_SESSION['username'];""",
     """$username = $_SESSION['username'];
// Audit40: token CSRF sesi untuk form pembayaran manual kanonis
// (pola paylist_rematch.php: hash_equals $_SESSION['csrf_token']).
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}"""),
    ("""                    if ($show_bayar_link && $user_role == 'super administrator') {
                        // Audit39 P0: finance/in.php warganet dinonaktifkan
                        // untuk MVP (GET + nominal klien, tanpa klaim).
                        echo "<span class='text-gray-400' title='Pembayaran manual dinonaktifkan untuk MVP (Audit39 P0)'>Bayar manual nonaktif</span>";
                    }""",
     """                    if ($show_bayar_link && in_array($user_role, ['super administrator', 'administrator', 'finance'], true)) {
                        // Audit40 poin 1: jalur kanonis manual tunai
                        // finance/manual_in.php (POST + CSRF, klien
                        // hanya mengirim id pelanggan; nominal/nama/
                        // layanan/tanggal diturunkan server). Jalur
                        // lama finance/in.php + cust/in.php tetap 410.
                        echo "<form method='POST' action='manual_in.php' style='display:inline'>"
                            . "<input type='hidden' name='id' value='" . (int)$customer_id . "'>"
                            . "<input type='hidden' name='csrf_token' value='" . htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') . "'>"
                            . "<button type='submit'>Bayar manual</button></form>";
                    }"""),
])

# deV2 poin 2: helper tanggal WIB eksplisit + jendela ledger berbasis WIB
patch('patched-dev2/bayarQR/qris_match.php', [
    ("function qris_expected_nominal($dasar, $kode) {",
     """// Audit40 poin 2 (keputusan owner 12 Des 2026): tanggal manual =
// tanggal server zona Asia/Jakarta EKSPLISIT di kode, bukan timezone
// container/DB/default PHP. $timestamp null = sekarang.
function qris_tanggal_wib($timestamp = null) {
    $ts = $timestamp === null ? time() : (int)$timestamp;
    return (new DateTimeImmutable('@' . $ts))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
        ->format('Y-m-d');
}
function qris_expected_nominal($dasar, $kode) {"""),
    ("""    $sel = $db->prepare("SELECT m.id_pembayaran, m.idtrx, m.id_pelanggan, m.tagihan, m.tanggal_pembayaran, p.id AS proforma_id, p.tagihan AS p_tagihan, p.addon, p.biaya_instalasi, p.pajak, p.diskon, p.total_tagihan, p.kode_unik FROM pemasukan m LEFT JOIN proforma p ON p.idtrx = REPLACE(m.idtrx, 'INV-', 'PRO-') WHERE m.metode = 'Manual' AND m.tanggal_pembayaran BETWEEN DATE_SUB(CURDATE(), INTERVAL ? DAY) AND DATE_ADD(CURDATE(), INTERVAL 1 DAY) AND (CAST(m.tagihan AS DECIMAL(14,2)) = ? OR CAST(m.tagihan AS DECIMAL(14,2)) = ? OR m.id_pelanggan = ? OR p.kode_unik IS NOT NULL) ORDER BY m.tanggal_pembayaran DESC, m.id_pembayaran DESC");
    if ($sel === false) throw new RuntimeException('pindai ledger manual gagal disiapkan');
    $sel->bind_param('iiii', $days, $amount, $baseInt, $pelInt);""",
     """    // Audit40 poin 2: jendela ledger dihitung dari tanggal WIB
    // eksplisit, bukan CURDATE() zona DB.
    $wib = qris_tanggal_wib();
    $sel = $db->prepare("SELECT m.id_pembayaran, m.idtrx, m.id_pelanggan, m.tagihan, m.tanggal_pembayaran, p.id AS proforma_id, p.tagihan AS p_tagihan, p.addon, p.biaya_instalasi, p.pajak, p.diskon, p.total_tagihan, p.kode_unik FROM pemasukan m LEFT JOIN proforma p ON p.idtrx = REPLACE(m.idtrx, 'INV-', 'PRO-') WHERE m.metode = 'Manual' AND m.tanggal_pembayaran BETWEEN DATE_SUB(?, INTERVAL ? DAY) AND DATE_ADD(?, INTERVAL 1 DAY) AND (CAST(m.tagihan AS DECIMAL(14,2)) = ? OR CAST(m.tagihan AS DECIMAL(14,2)) = ? OR m.id_pelanggan = ? OR p.kode_unik IS NOT NULL) ORDER BY m.tanggal_pembayaran DESC, m.id_pembayaran DESC");
    if ($sel === false) throw new RuntimeException('pindai ledger manual gagal disiapkan');
    $sel->bind_param('sisiii', $wib, $days, $wib, $amount, $baseInt, $pelInt);"""),
])

patch('patched-dev2/finance/in.php', [
    ("$tanggalPembayaran = date('Y-m-d');",
     """// Audit40 poin 2: tanggal pencatatan manual = tanggal server zona
// Asia/Jakarta eksplisit (DateTimeZone), bukan timezone container/
// DB/default PHP. Catat terlambat tercatat tanggal pencatatan.
$tanggalPembayaran = qris_tanggal_wib();"""),
    ("""$masaAktifBaru  = $masaAktifLama + 30;
$dt             = new DateTime();""",
     """$masaAktifBaru  = $masaAktifLama + 30;
$dt             = new DateTime('now', new DateTimeZone('Asia/Jakarta'));"""),
])
print("PATCH-OK")
