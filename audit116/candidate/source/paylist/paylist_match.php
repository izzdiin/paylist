<?php
require_once __DIR__ . '/c2_fence.php';
require_once __DIR__ . '/disburse_guard.php'; // Audit81: helper audit80 satu rumah
require_once __DIR__ . '/first_delivery_guard.php'; // Audit82: karantina first-delivery fail-closed
require_once __DIR__ . '/../payment/kode_unik_alloc.php'; // Audit33: helper tombstone + guard reaktivasi (hanya definisi fungsi).
// =====================================================================
// PORT C2 untuk warganet — diadaptasi dari bayarQR/qris_match.php v2New
// (matcher + penjaga repost + re-match + resolve tertaut + force-match
// sempit + alert ambigu WA + hook kode-birth), disesuaikan ke model
// data warganet: log di paylist_log, kandidat dari tabel payment,
// id_pelanggan string, pelunasan via paylist_apply.php. Alokator kode
// unik TIDAK diport (milik warganet ada di payment/checkout.php).
// =====================================================================
/**
 * Matcher bersama notifikasi QRIS v2New + re-match operator (perbaikan C2,
 * desain 08-c2-operator-rematch-design-v1.0.md).
 *
 * Diekstrak VERBATIM dari bayarQR/notify.php — rumus nominal TIDAK berubah:
 * nominal = ceil(dasar) + ceil(dasar * 0,7%) + kode_unik, dasar =
 * total_tagihan (atau hitung ulang komponen bila kosong).
 *
 * ATURAN KANDIDAT (C6, keputusan user 23 Nov 2026 21:13): kandidat = SEMUA
 * proforma UNPAID yang sudah berkode unik — disamakan dengan warganet
 * ("periksa semua tunggakan"). Sebelumnya hanya proforma TERBARU tiap
 * pelanggan (JOIN MAX(id)), sehingga bayar tunggakan lama tidak pernah
 * cocok. Konsekuensi yang disengaja: bayar tunggakan lama kini cocok dan
 * lunas; kembar nominal — termasuk dua tunggakan satu pelanggan — kini
 * ambiguous dan tidak ada yang lunas (sebelumnya yang terbaru yang menang).
 * Harness S5b-R9 menguji perilaku baru ini; S1-S4/S6 harus tetap hijau.
 *
 * Fungsi:
 *   paylist_expected_nominal($dasar, $kode) — rumus nominal, satu tempat.
 *   paylist_find_candidates($db, $amount)   — kandidat yang nominalnya cocok.
 *   paylist_match_notification($db, $logId) — jalankan matcher atas satu baris
 *       log dan tulis transisi statusnya. Dipakai notify.php (insert baru)
 *       dan paylist_rematch_log().
 *   paylist_rematch_log($db, $logId, $oleh) — algoritma re-match per §5 desain:
 *       kunci baris (FOR UPDATE), cocokkan ulang, stempel audit, lunasi
 *       bila cocok lewat paylist_apply_payment() yang sudah ada.
 *   paylist_kode_birth_rematch($db, $paymentId, $kodeUnik) — hook kode-birth
 *       (§4c): cocokkan ulang baris `logged` yang nominalnya sama dengan
 *       nominal baru proforma ini.
 *   paylist_alokasi_kode_unik($db, $paymentId) — alokator kode unik terpusat
 *       (perbaikan alokasi opsi D, 29 Nov 2026): keputusan lahir /
 *       pertahankan / regenerasi legacy duplikat untuk satu proforma.
 *       Dipanggil titik penerbitan (kode lahir saat terbit) dan halaman
 *       bayar (jaring pengaman + regenerasi).
 *   paylist_ambiguous_alert($db, $logId, $candidates) — alert kasus ambigu
 *       (keputusan C1 + (f) owner 30 Nov 2026: WA SAJA, email ditolak).
 *       Hook hanya MENGANTRIKAN alert (klaim atomik di paylist_alert_outbox,
 *       UNIQUE log_id = satu alert per kasus); pengiriman WA dilakukan
 *       paylist_alert_flush() SESUDAH matcher selesai, tidak pernah di dalam
 *       alur matcher. Notifikasi lokal Android tetap jangkar utama.
 *   paylist_maybe_mark_loser($db, $logId) — penanda loser C3 bentuk A: baris
 *       matched + belum diterapkan karena pelunasan kalah klaim atomik;
 *       menulis apply_note yang menyebut proforma + log pemenang.
 *
 * Keputusan C1/C3 (user 23 Nov 2026 21:08): kasus ambigu diputuskan operator
 * setelah pemeriksaan (harus terlihat jelas + terhitung di tampilan log);
 * loser dicocokkan manual operator lewat re-match — karena itu baris
 * matched + belum diterapkan JUGA bisa di-re-match (matcher melepaskan
 * kecocokan lama bila re-match tidak menemukan kandidat). Penandaan loser
 * bentuk B (baris `logged` yang nominalnya sama dengan pembayaran yang
 * sudah dilunasi) ditulis matcher pada hasil 0-hit. C6 DIPUTUSKAN user 23
 * Nov 2026 21:13 (samakan kedua sistem jadi "periksa semua tunggakan") —
 * lihat ATURAN KANDIDAT di atas.
 *
 * Batasan desain (review #6): tanpa kunci dedupe baru; tanpa fuzzy matching;
 * tanpa auto-sweep — re-match hanya dipicu operator (paylist_rematch.php) atau
 * hook kode-birth, dan setiap re-match tercatat (rematch_count,
 * last_rematch_at, rematched_by).
 */

function paylist_expected_nominal($dasar, $kode) {
    $dasarInt = (int)ceil((float)$dasar);
    return $dasarInt + (int)ceil($dasarInt * 0.007) + (int)$kode;
}


// Dasar nominal dari satu baris payment warganet: kolom tagihan
// (model warganet tidak punya total_tagihan/komponen di tabel payment).
function paylist_base_from_payment_row($row) {
    return (float)($row['tagihan'] ?? 0);
}

function paylist_find_candidates(mysqli $db, $amount) {
    $amount = (int)$amount;
    // Audit33 — tombstone: kandidat yang nominalnya sudah dipensiunkan
    // guard reaktivasi TIDAK BOLEH cocok (QR lama atas total pensiun
    // tidak boleh melunasi invoice baru yang kebetulan bertotal sama).
    // Baca tombstone gagal = fail-closed: tanpa kandidat (baris log
    // tetap `logged` untuk operator) + error_log, bukan cocok tanpa
    // pemeriksaan. Helper tinggal di payment/kode_unik_alloc.php.
    try { $tombTotals = warganet_tombstone_totals($db); }
    catch (Throwable $e) { error_log('Matcher tombstone GAGAL: ' . get_class($e)); return []; }
    // Audit56 D36: nominal bertombstone alokasi pensiun juga tidak
    // cocok ke invoice lain (pertahanan kedua di samping tombstone
    // total legacy); baca gagal = fail-closed tanpa kandidat.
    try { $d36Tomb = paylist_d36_tombstone_nominals($db); }
    catch (Throwable $e) { error_log('Matcher tombstone D36 GAGAL: ' . get_class($e)); return []; }
    // Audit54 (keputusan owner 14 Des 2026, insiden Sutarjo warganet):
    // kandidat = proforma UNPAID *dan* PENDING berkode unik. PENDING
    // lahir dari callback Midtrans non-lunas (VA dibuat) atas baris yang
    // sama; pembayaran QRIS berkode unik atas baris itu tetap sah dan
    // harus cocok. Klaim atomik apply (status IN UNPAID,PENDING di bawah
    // kunci baris) + klaim callback dalam satu transaksi kredit yang
    // mencegah dobel lintas kanal.
    // Audit55 (keputusan owner 14 Des 2026, kelanjutan insiden yang
    // sama): payment Sutarjo berlanjut PENDING -> EXPIRED dan pindai
    // ulang notifikasi ditelan dedupe. Kandidat diperluas ke EXPIRED
    // *berkode unik* — uang QRIS berkode unik atas baris itu tetap sah
    // walau VA-nya kedaluwarsa. EXPIRED tanpa kode tetap bukan
    // kandidat (kode_unik IS NOT NULL), ambigu tetap karantina
    // operator, dan klaim atomik apply kini status IN
    // (UNPAID,PENDING,EXPIRED) di bawah kunci baris melawan klaim
    // callback satu transaksi — tepat satu kredit lintas kanal.
    // Status lain (PAID/CANCEL/DENY/FAILED/REFUND/Unknown) tetap
    // BUKAN kandidat. Tanpa batas umur EXPIRED sesuai keputusan
    // owner; kode baris EXPIRED dihitung terpakai alokator/checkout
    // agar nominalnya tidak diterbitkan ulang menjadi ambigu.
    // C6 (keputusan user 23 Nov 2026 21:13): kandidat = SEMUA proforma
    // UNPAID yang sudah berkode unik — disamakan dengan warganet
    // ("periksa semua tunggakan"). Sebelumnya hanya proforma TERBARU tiap
    // pelanggan (JOIN MAX(id) pada subquery), sehingga bayar tunggakan
    // lama tidak pernah cocok. Rumus nominal TIDAK berubah.
    // Audit56 D36: EXPIRED berkode hanya kandidat selama retensi
    // (default 30 hari sejak expired_at UTC, per merchant); retired /
    // batas terlampaui / expired_at hilang-invalid tidak kandidat.
    $candSql = "SELECT p.id, p.id_pelanggan, p.nama_pelanggan, p.tagihan, p.kode_unik, p.status, p.expired_at, p.code_retired_at, p.nama_mitra, p.idtrx, p.waktu AS a56_birth
                FROM payment p
                WHERE p.status IN ('UNPAID','PENDING','EXPIRED') AND p.kode_unik IS NOT NULL";
    $hits = [];
    if ($res = $db->query($candSql)) {
        while ($row = $res->fetch_assoc()) {
            $expected = paylist_expected_nominal(paylist_base_from_payment_row($row), (int)$row['kode_unik']);
            if ($expected === $amount && !isset($tombTotals[$expected])
                && !(isset($d36Tomb[$expected]) && $d36Tomb[$expected] !== (int)$row['id'])
                && paylist_d36_row_eligible($db, $row)) {
                $hits[] = $row;
            }
        }
        $res->free();
    }
    return $hits;
}

// Menjalankan matcher atas satu baris log dan menulis transisi statusnya.
// Penjaga repost (paket identitas repost (b), temuan S3/S4 30 Nov 2026).
// Teks notifikasi pembayaran produksi bersifat generik dan identik antar
// pembayaran berbeda ("Rp 160.217 di Intermedia Network Solution."), jadi
// sidik (nominal + judul + teks) BUKAN identitas struk yang cukup sendiri:
// pengulangan bulanan yang sah memakai sidik yang sama. Yang membedakan
// repost dari pembayaran baru adalah kedekatan waktu tiba — repost adalah
// peristiwa siklus-hidup notifikasi yang sama (tiba dalam hitungan menit),
// sedangkan pengulangan sah berjarak satu periode tagihan. Di dalam
// jendela 72 jam, baris ditahan sebagai spent (paylist_spent_source).
// D20 (keputusan owner 11 Des 2026, D20): DI LUAR jendela, sidik yang
// sama dengan pembayaran yang sudah diterapkan TIDAK LAGI dicocokkan
// normal — klaim spent atas sidik itu DURABLE (tanpa TTL) dan baris
// ditahan sebagai dugaan untuk tinjauan operator
// (paylist_durable_spent_source, via=d20-durable). notif_time hanya sinyal
// tambahan: sama persis = dugaan repost kuat (penjaga x4c, via=x4c-notiftime);
// berbeda/kosong = ambigu (via=d20-durable). Keduanya bukan spent —
// operator melepas lewat pelunasan manual di finance (seperti baris spent)
// atau menolak (tetap logged). Konsekuensi yang disadari: pembayaran
// bulanan sah bernominal sama dengan sidik identik ikut ditahan untuk
// tinjauan (bukan lunas otomatis) dan dipulihkan lewat pelunasan manual
// — harga fail-closed atas pelunasan ganda. Jendela 72 jam tetap konstanta
// yang bisa disetel; mengubahnya mengubah cakupan tahan-spent, bukan
// kebenaran klaim durable.
if (!defined('PAYLIST_REPOST_GUARD_WINDOW_HOURS')) {
    define('PAYLIST_REPOST_GUARD_WINDOW_HOURS', 72);
}

// Mencari pembayaran yang SUDAH diterapkan dengan sidik sama dan waktu
// tiba berdekatan (repost dari uang yang sama). Mengembalikan id baris
// pemenang atau null. $log wajib punya id/amount/raw_title/raw_text/
// received_at.
// Referensi transaksi provider (keputusan D+B owner 1 Des 2026 12:57,
// komentar keputusan PR #7 7302341725; port dari qris_receipt_ref deV2).
// ShopeePay Merchant menyertakan nomor transaksi otoritatif di teks;
// GoPay Merchant tidak. Dinormalisasi berprefix provider; null bila
// notifikasi tidak membawa referensi.
function paylist_receipt_ref($pkg, $title, $text) {
    // D20 (1): referensi provider dinamespacing — 'shopee:<digit>' hanya
    // lahir dari paket ShopeePay DAN tepat SATU deretan digit berbeda
    // sesudah kata 'transaksi'. Dua deretan digit berbeda = ambigu =
    // TANPA referensi kanonis (jatuh ke jalur sidik + klaim durable
    // D20, bukan menebak deretan pertama). Deretan yang sama yang
    // muncul dua kali (judul + teks mengulang nomor yang sama) tetap
    // satu identitas — dihitung unik, seperti paylist_evidence_runs.
    // Audit116: package exact disetujui saja (case-sensitive;
    // trim whitespace tepi). Consumer com.shopeepay.id dan
    // spoof substring (mis. evil.shopeepay.merchant.id,
    // com.shopeepay.merchant.id.evil) TIDAK melahirkan ref.
    if (trim((string)$pkg) === 'com.shopeepay.merchant.id') {
        $hay = (string)$title . ' ' . (string)$text;
        if (preg_match_all('/transaksi\s+(\d{12,})/', $hay, $all)) {
            $uniq = array_values(array_unique($all[1]));
            if (count($uniq) === 1) {
                return 'shopee:' . $uniq[0];
            }
        }
    }
    return null;
}

// Menghitung + menyimpan receipt_ref satu baris paylist_log bila masih
// kosong. Idempoten; prasyarat dedupe eksak.
function paylist_touch_receipt_ref(mysqli $db, $logId) {
    $logId = (int)$logId;
    $sel = $db->prepare("SELECT source_pkg, raw_title, raw_text, receipt_ref FROM paylist_log WHERE id = ?");
    $sel->bind_param('i', $logId);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$row) { return null; }
    if (!empty($row['receipt_ref'])) { return (string)$row['receipt_ref']; }
    $ref = paylist_receipt_ref($row['source_pkg'] ?? '', $row['raw_title'] ?? '', $row['raw_text'] ?? '');
    if ($ref !== null) {
        $upd = $db->prepare("UPDATE paylist_log SET receipt_ref = ? WHERE id = ? AND receipt_ref IS NULL");
        $upd->bind_param('si', $ref, $logId);
        $upd->execute();
        $upd->close();
    }
    return $ref;
}

function paylist_spent_source(mysqli $db, $log) {
    $w = $db->prepare("SELECT id FROM paylist_log WHERE id <> ? AND amount = ? AND raw_title = ? AND raw_text = ? AND match_status = 'matched' AND applied_at IS NOT NULL AND ABS(TIMESTAMPDIFF(HOUR, received_at, ?)) <= " . (int)PAYLIST_REPOST_GUARD_WINDOW_HOURS . " ORDER BY applied_at DESC LIMIT 1");
    $w->bind_param('iisss', $log['id'], $log['amount'], $log['raw_title'], $log['raw_text'], $log['received_at']);
    $w->execute();
    $row = $w->get_result()->fetch_assoc();
    $w->close();
    return $row ? (int)$row['id'] : null;
}

// Temuan x4c Audit35 butir (6) — repost GoPay >72 jam (keputusan owner
// 11 Des 2026 19:58 WIB): struk tanpa referensi di luar jendela sidik
// 72 jam yang notif_time-nya SAMA PERSIS dengan pembayaran pemenang
// bersidik sama adalah repost struk yang sama dikirim ulang, bukan
// pembayaran baru — tetapi penjaga sidik (paylist_spent_source, di
// atas) sudah tidak menangkapnya karena received_at berjarak >72 jam,
// dan matcher lalu mencocokkannya normal ke invoice baru bernominal
// sama: satu pembayaran, dua settlement (terkonfirmasi 3x warganet).
// Mencari pembayaran yang SUDAH diterapkan dengan sidik sama (nominal
// + judul + teks) DAN notif_time sama persis. Mengembalikan id baris
// pemenang atau null. $log wajib punya id/amount/raw_title/raw_text/
// notif_time. Hanya untuk struk tanpa referensi (receipt_ref NULL di
// kedua sisi): struk ber-referensi sudah ditahan permanen oleh dedupe
// eksak receipt_ref, dan klaim atomik apply sudah melindunginya.
// Penempatan penjaga ini SESUDAH penjaga sidik 72 jam berarti pemenang
// yang ditemukan di sini otomatis berjarak received_at >72 jam —
// sebaliknya penjaga sidik sudah menahannya sebagai spent lebih dulu.
function paylist_x4c_source(mysqli $db, $log) {
    if (empty($log['notif_time'])) { return null; }
    $w = $db->prepare("SELECT id FROM paylist_log WHERE id <> ? AND amount = ? AND raw_title = ? AND raw_text = ? AND notif_time = ? AND receipt_ref IS NULL AND match_status = 'matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 1");
    $w->bind_param('iisss', $log['id'], $log['amount'], $log['raw_title'], $log['raw_text'], $log['notif_time']);
    $w->execute();
    $row = $w->get_result()->fetch_assoc();
    $w->close();
    return $row ? (int)$row['id'] : null;
}

// Klaim spent durable D20 (keputusan owner 11 Des 2026, D20; audit
// 7622703152 P0): mencari pembayaran yang SUDAH diterapkan dengan sidik
// SAMA (nominal + judul + teks) TANPA BATAS WAKTU. Baris log yang sudah
// diterapkan ADALAH klaimnya — klaim tidak kedaluwarsa bersama TTL sidik
// 72 jam. Mengembalikan id baris pemenang atau null. $log wajib punya
// id/amount/raw_title/raw_text.
//
// notif_time TIDAK dipakai di sini: penjaga ini sengaja tidak membedakan
// notif_time sama/berbeda/kosong — notif_time hanya sinyal tambahan
// (penjaga x4c di atas sudah menangani kasus sama-persis dengan catatan
// repost yang lebih kuat). Pemenang tidak difilter receipt_ref-nya:
// sidik yang identik berarti teks yang identik; pemenang yang referensinya
// lahir dari aturan lama (satu dari dua deretan) tetap pembayaran yang
// sama — menahannya adalah fail-closed yang benar.
function paylist_durable_spent_source(mysqli $db, $log) {
    $w = $db->prepare("SELECT id FROM paylist_log WHERE id <> ? AND amount = ? AND raw_title = ? AND raw_text = ? AND match_status = 'matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 1");
    $w->bind_param('iiss', $log['id'], $log['amount'], $log['raw_title'], $log['raw_text']);
    $w->execute();
    $row = $w->get_result()->fetch_assoc();
    $w->close();
    return $row ? (int)$row['id'] : null;
}

// Mengembalikan ['status' => matched|ambiguous|logged|not_found,
// 'candidates' => n, ...]. Untuk 'matched', 'transitioned' menandakan
// UPDATE berpenjaga benar-benar mengubah baris (false = aktor lain sudah
// mengubahnya lebih dulu). Fungsi ini TIDAK melunasi — pelunasan adalah
// urusan pemanggil (notify.php / paylist_rematch_log).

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
// Audit42-A P0 (audit ChatGPT 7652400232): karantina legacy PER-EVENT
// + PER-BARIS-LEDGER, meniru deV2 per-log. Semantik Audit41 ditolak
// auditor: klaim per baris ledger (paylist_legacy_ambiguity) yang
// sekali dilepas tidak pernah menahan lagi, dan release UPDATE
// menandai SEMUA baris karantina pelanggan+dasar released — satu
// pelepasan sah menghapus perlindungan terhadap repost log berbeda
// berikutnya (kode/fee berubah pun). Sekarang:
//  - Klaim durable paylist_legacy_quarantine_claims, PK
//    (account, log_id, legacy_pemasukan_id): satu baris per event
//    masuk (log) x baris ledger manual historis yang cocok. Tabel
//    lama paylist_legacy_ambiguity TIDAK diubah/dihapus (klaim asli
//    terjaga sebagai bukti historis) tetapi tidak lagi dibaca untuk
//    keputusan tahan/lepas.
//  - Keputusan tahan SELALU diturunkan segar dari ledger manual
//    (paylist_manual_ledger_hold), tidak pernah dari status klaim:
//    klaim released milik log lain — atau log sama untuk invoice
//    lain — tidak pernah membersihkan ambiguitas event ini. Tiga
//    event berurutan pelanggan+dasar sama, nominal/log berbeda:
//    melepas event pertama tidak melepas event kedua/ketiga; tiap
//    event butuh bukti independen baru.
//  - Pelepasan hanya di transaksi settlement apply
//    (paylist_legacy_quarantine_release): menandai klaim LOG ITU
//    SAJA released, terikat payment_id + hash bukti persis dari
//    ikatan pelepasan operator (paylist_manual_releases) yang
//    dikonsumsi atomik di transaksi yang sama. Tidak ada UPDATE
//    global pelanggan+dasar lagi di jalur mana pun.
// Scope konservatif eksplisit (kelas match_kind), permanen tanpa
// jendela umur, selaras deV2:
//  - nominal-manual-persis: tagihan ledger == nominal event.
//  - nominal-harapan-payment-manual: ledger ter-join berkode dan
//    nominal harapan turunan == nominal event (nominal pembayaran
//    lama diketahui persis sama = ambigu replay).
//  - pelanggan+dasar-kode-null: pelanggan+dasar kandidat sama,
//    ledger ter-join tetapi kode_unik NULL (nominal harapan lama
//    tidak diketahui).
//  - pelanggan+dasar-tanpa-join: pelanggan+dasar kandidat sama,
//    ledger tanpa payment ter-join.
// Baris ter-join BERKODE dengan nominal harapan != nominal event
// TIDAK menahan cabang pelanggan+dasar: nominal lama diketahui
// berbeda, event ini bukan replay pembayaran itu (kode/fee berubah
// = nominal berbeda). Ini membatasi false hold baris historis
// berkode dikenal yang pada Audit41 ikut tertahan cabang
// pelanggan+dasar tanpa syarat NULL/unjoined.
function paylist_legacy_quarantine_plant(mysqli $db, $logId, $amount, array $hold) {
    // Tanam klaim karantina satu event x satu baris ledger.
    // INSERT IGNORE idempoten (rematch event sama tidak menggandakan
    // dan tidak menghidupkan ulang klaim released log itu — tetapi
    // status klaim tidak pernah dipakai untuk meloloskan event;
    // lihat komentar di atas). Tabel hilang = throw (fail-closed:
    // pemanggil menahan, bukan meloloskan). Hash idtrx saja.
    $logId = (int)$logId;
    if ($logId <= 0) return 0;
    $account = paylist_evidence_account();
    $ins = $db->prepare("INSERT IGNORE INTO paylist_legacy_quarantine_claims (account, log_id, legacy_pemasukan_id, legacy_idtrx_hash, id_pelanggan, base_amount, amount, ambiguity_class, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'quarantined')");
    if ($ins === false) throw new RuntimeException('klaim karantina legacy tidak dapat disiapkan');
    $legId = (int)($hold['id_pembayaran'] ?? 0);
    $idtrxHash = hash('sha256', (string)($hold['idtrx'] ?? ''));
    $pelI = (int)($hold['id_pelanggan'] ?? 0);
    $baseI = (int)($hold['tagihan'] ?? 0);
    $amtI = (int)$amount;
    $kelas = (string)($hold['match_kind'] ?? '');
    $ins->bind_param('siisiiis', $account, $logId, $legId, $idtrxHash, $pelI, $baseI, $amtI, $kelas);
    $ins->execute();
    $n = $ins->affected_rows;
    $ins->close();
    return $n;
}
function paylist_legacy_quarantine_release(mysqli $db, $logId, $paymentId, $evidenceKey) {
    // WAJIB di dalam transaksi settlement apply yang sama, sesudah
    // ikatan pelepasan operator terverifikasi + terkonsumsi untuk
    // log+payment+bukti persis ini. Hanya klaim log ini yang
    // ditandai released; klaim log lain pelanggan+dasar sama tidak
    // disentuh dan ambiguitas historis tidak dibersihkan global.
    $account = paylist_evidence_account();
    $evHash = hash('sha256', (string)$evidenceKey);
    $upd = $db->prepare("UPDATE paylist_legacy_quarantine_claims SET status = 'released', payment_id = ?, evidence_key_hash = ?, released_at = NOW() WHERE account = ? AND log_id = ? AND status = 'quarantined'");
    if ($upd === false) throw new RuntimeException('pelepasan karantina legacy tidak dapat disiapkan');
    $payI = (int)$paymentId; $logI = (int)$logId;
    $upd->bind_param('issi', $payI, $evHash, $account, $logI);
    $upd->execute();
    $n = $upd->affected_rows;
    $upd->close();
    return $n;
}
function paylist_legacy_classify_row(array $row, $amount, $candidatePelanggan, $candidateBase) {
    // Klasifikasi satu baris ledger manual terhadap event; null =
    // baris ini tidak mengarantina event ini (termasuk ter-join
    // berkode dengan nominal harapan berbeda).
    $tagihan = paylist_manual_tagihan_nominal($row['tagihan']);
    if ($tagihan === (int)$amount) return 'nominal-manual-persis';
    if ($row['payment_id'] !== null && $row['kode_unik'] !== null) {
        $expected = paylist_expected_nominal(paylist_base_from_payment_row(['tagihan' => $row['p_tagihan']]), (int)$row['kode_unik']);
        if ($expected === (int)$amount) return 'nominal-harapan-payment-manual';
    }
    // Audit56: baris non-manual (callback/legacy) hanya mengarantina
    // lewat nominal persis/harapan persis di atas.
    if ((string)($row['tipe_payment'] ?? 'manual') === 'manual'
        && $candidatePelanggan !== null && $candidateBase !== null
        && (int)$row['id_pelanggan'] === (int)$candidatePelanggan
        && $tagihan === (int)ceil((float)$candidateBase)) {
        if ($row['payment_id'] === null) return 'pelanggan+dasar-tanpa-join';
        if ($row['kode_unik'] === null) return 'pelanggan+dasar-kode-null';
    }
    return null;
}
function paylist_legacy_hold_row(array $row, $kind) {
    return ['id_pembayaran' => (int)$row['id_pembayaran'], 'idtrx' => (string)$row['idtrx'],
            'id_pelanggan' => (int)$row['id_pelanggan'],
            'tagihan' => paylist_manual_tagihan_nominal($row['tagihan']),
            'tanggal_pembayaran' => (string)$row['tanggal_pembayaran'],
            'payment_id' => $row['payment_id'] !== null ? (int)$row['payment_id'] : null,
            'kode_unik' => $row['kode_unik'] !== null ? (int)$row['kode_unik'] : null,
            'match_kind' => $kind];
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
    $baseInt = $candidateBase !== null ? (int)ceil((float)$candidateBase) : -1;
    $pelInt = $candidatePelanggan !== null ? (int)$candidatePelanggan : -1;
    // Pindai terarah permanen (tanpa jendela tanggal): hanya baris
    // yang mungkin cocok — tagihan persis nominal, pelanggan+dasar
    // kandidat, atau ledger ter-join berkode yang dasarnya dalam
    // rentang nominal harapannya bisa == amount (kode <= 9999).
    // Volume ledger tidak dapat menyembunyikan kecocokan, dan baris
    // berkode dikenal berharapan berbeda gugur di klasifikasi.
    $baseLo = max(0, (int)floor(($amount - 10000) / 1.007));
    $sel = $db->prepare("SELECT m.id_pembayaran, m.idtrx, m.id_pelanggan, m.tagihan, m.tanggal_pembayaran, m.tipe_payment, p.id AS payment_id, p.tagihan AS p_tagihan, p.kode_unik FROM pemasukan m LEFT JOIN payment p ON p.idtrx = m.idtrx WHERE (m.tipe_payment IS NULL OR m.tipe_payment <> 'qris') AND (CAST(m.tagihan AS DECIMAL(14,2)) = ? OR (m.id_pelanggan = ? AND CAST(m.tagihan AS DECIMAL(14,2)) = ?) OR (p.kode_unik IS NOT NULL AND CAST(p.tagihan AS DECIMAL(14,2)) BETWEEN ? AND ?)) ORDER BY m.tanggal_pembayaran DESC, m.id_pembayaran DESC");
    if ($sel === false) throw new RuntimeException('pindai ledger manual gagal disiapkan');
    $sel->bind_param('iiiii', $amount, $pelInt, $baseInt, $baseLo, $amount);
    $sel->execute();
    $res = $sel->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) $rows[] = $row;
    $sel->close();
    $found = null;
    $claimCount = 0;
    foreach ($rows as $row) {
        if ($excludeIdtrx !== null && (string)$row['idtrx'] === (string)$excludeIdtrx) continue;
        $kind = paylist_legacy_classify_row($row, $amount, $candidatePelanggan, $candidateBase);
        if ($kind === null) continue;
        $hold = paylist_legacy_hold_row($row, $kind);
        // Klaim per-event+ledger untuk SEMUA baris historis yang
        // cocok (bukan hanya yang pertama): bukti karantina event
        // ini lengkap, dan pelepasan log ini kelak hanya menandai
        // klaim-klaim log ini.
        if ($logId !== null && (int)$logId > 0) {
            paylist_legacy_quarantine_plant($db, (int)$logId, $amount, $hold);
            $claimCount++;
        }
        if ($found === null) $found = $hold;
    }
    if ($found !== null) $found['quarantine_claims'] = $claimCount;
    return $found;
}
// Baca ledger SEGAR sesudah kunci pelanggan bersama dipegang
// (Audit42-A P1 lock kode NULL): locking read (FOR UPDATE) adalah
// current read. Transaksi apply berjalan READ COMMITTED (lihat
// paylist_apply.php) sehingga baris ledger manual yang commit
// selagi apply menunggu kunci pelanggan terlihat di sini; di
// REPEATABLE-READ baris baru itu justru memicu errno 1020
// (record changed) dan hanya retry transaksi yang melihatnya —
// terbukti harness Audit42-A run2, karena itu isolasi diubah. Terarah
// pelanggan+dasar saja: inilah bentuk manual-first kode NULL
// lintas nominal berbeda (nominal event != dasar kunci manual).
// Nominal sama sudah diserikan kunci nominal + klaim spent.
function paylist_legacy_fresh_hold(mysqli $db, $amount, $candidatePelanggan, $candidateBase, $excludeIdtrx = null, $logId = null) {
    $amount = (int)$amount;
    $pelInt = (int)$candidatePelanggan;
    $baseInt = (int)ceil((float)$candidateBase);
    $sel = $db->prepare("SELECT m.id_pembayaran, m.idtrx, m.id_pelanggan, m.tagihan, m.tanggal_pembayaran, p.id AS payment_id, p.tagihan AS p_tagihan, p.kode_unik FROM pemasukan m LEFT JOIN payment p ON p.idtrx = m.idtrx WHERE m.tipe_payment = 'manual' AND m.id_pelanggan = ? AND CAST(m.tagihan AS DECIMAL(14,2)) = ? ORDER BY m.tanggal_pembayaran DESC, m.id_pembayaran DESC FOR UPDATE");
    if ($sel === false) throw new RuntimeException('pindai ledger manual segar gagal disiapkan');
    $sel->bind_param('ii', $pelInt, $baseInt);
    $sel->execute();
    $res = $sel->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) $rows[] = $row;
    $sel->close();
    $found = null;
    $claimCount = 0;
    foreach ($rows as $row) {
        if ($excludeIdtrx !== null && (string)$row['idtrx'] === (string)$excludeIdtrx) continue;
        $kind = paylist_legacy_classify_row($row, $amount, $candidatePelanggan, $candidateBase);
        if ($kind === null) continue;
        $hold = paylist_legacy_hold_row($row, $kind);
        if ($logId !== null && (int)$logId > 0) {
            paylist_legacy_quarantine_plant($db, (int)$logId, $amount, $hold);
            $claimCount++;
        }
        if ($found === null) $found = $hold;
    }
    if ($found !== null) $found['quarantine_claims'] = $claimCount;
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
    paylist_amount_lock_acquire($db, $amount);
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


// ===== Audit56 P0: klaim per-event durable + binding immutable =====
// Cermin deV2 (lihat qris_match.php): event logged lama / event atas
// payment yang sudah dilunasi callback dapat di-rematch ke payment
// BARU bernominal sama (retarget). Klaim per-event durable
// (paylist_event_claims) ditanam atomik di transaksi apply dan
// diperiksa matcher sebelum kandidat; kandidat lahir sesudah event
// dan rebind ikatan matched lama dikarantina terlihat operator;
// pelepasan hanya force-match/manual-release berbukti independen.
function paylist_event_identity($amount, $title, $text, $notifTime, $ref) {
    if ($ref !== null && (string)$ref !== '') return 'ref:' . (string)$ref;
    return 'fp:' . hash('sha256', (int)$amount . "\0" . (string)$title . "\0" . (string)$text)
        . ':nt:' . (string)($notifTime ?? '');
}
function paylist_event_claim_key($account, $identity) {
    return hash('sha256', 'a56-event' . "\0" . (string)$account . "\0" . (string)$identity);
}
function paylist_event_claim_lookup(mysqli $db, $identity) {
    $account = paylist_evidence_account();
    $key = paylist_event_claim_key($account, $identity);
    $sel = $db->prepare("SELECT account, event_key, amount, log_id, target_id, claim_kind, created_at FROM paylist_event_claims WHERE account = ? AND event_key = ? LIMIT 1");
    if ($sel === false) throw new RuntimeException('klaim per-event tidak dapat disiapkan');
    $sel->bind_param('ss', $account, $key);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}
function paylist_claim_event(mysqli $db, $logId, $amount, $title, $text, $notifTime, $ref, $paymentId) {
    $account = paylist_evidence_account();
    $identity = paylist_event_identity($amount, $title, $text, $notifTime, $ref);
    $key = paylist_event_claim_key($account, $identity);
    $fp = paylist_spent_fingerprint_hash((string)$title, (string)$text);
    $refStr = ($ref !== null && (string)$ref !== '') ? (string)$ref : null;
    $amtI = (int)$amount; $logI = (int)$logId; $payI = (int)$paymentId;
    $ins = $db->prepare("INSERT INTO paylist_event_claims (account, event_key, amount, log_id, target_id, receipt_ref, fingerprint_hash, claim_kind, evidence_key_hash) VALUES (?, ?, ?, ?, ?, ?, ?, 'event', NULL)");
    if ($ins === false) throw new RuntimeException('klaim per-event tidak dapat disiapkan');
    $ins->bind_param('ssiiiss', $account, $key, $amtI, $logI, $payI, $refStr, $fp);
    $ok = false; $errno = 0;
    try { $ok = $ins->execute(); if (!$ok) $errno = (int)$ins->errno; }
    catch (Throwable $e) {
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
        else { $ins->close(); throw $e; }
    }
    $ins->close();
    if ($ok) return [true, null, $logI];
    if ($errno !== 1062) return [false, 'klaim per-event gagal (errno ' . $errno . ') — pelunasan ditahan, periksa manual', 0];
    $owner = paylist_event_claim_lookup($db, $identity);
    $ownerLog = $owner ? (int)$owner['log_id'] : 0;
    $ownerTarget = $owner ? (int)$owner['target_id'] : 0;
    if ($ownerLog === $logI && $ownerTarget === $payI) return [true, null, $ownerLog];
    // Pelepasan operator: ikatan manual-release log+payment ini yang
    // sudah terkonsumsi klaim spent di transaksi yang sama.
    $release = paylist_manual_release_row($db, $logI);
    if ($release && (int)$release['payment_id'] === $payI && (int)$release['amount'] === $amtI
        && $release['consumed_at'] !== null) {
        $evHash = !empty($release['evidence_sha256'])
            ? (string)$release['evidence_sha256']
            : hash('sha256', (string)($release['evidence_key'] ?? ''));
        $relKey = hash('sha256', 'a56-event-release' . "\0" . $account . "\0" . $identity . "\0" . $evHash);
        $insR = $db->prepare("INSERT INTO paylist_event_claims (account, event_key, amount, log_id, target_id, receipt_ref, fingerprint_hash, claim_kind, evidence_key_hash) VALUES (?, ?, ?, ?, ?, ?, ?, 'operator-release', ?)");
        $insR->bind_param('ssiiisss', $account, $relKey, $amtI, $logI, $payI, $refStr, $fp, $evHash);
        $okR = false; $errnoR = 0;
        try { $okR = $insR->execute(); if (!$okR) $errnoR = (int)$insR->errno; }
        catch (Throwable $e) {
            if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errnoR = 1062;
            else { $insR->close(); throw $e; }
        }
        $insR->close();
        if ($okR || $errnoR === 1062) return [true, null, $ownerLog];
        return [false, 'klaim pelepasan per-event gagal (errno ' . $errnoR . ') — pelunasan ditahan', $ownerLog];
    }
    return [false, 'klaim per-event: event ini sudah terklaim log #' . $ownerLog . ' untuk payment ' . $ownerTarget . ' — pelunasan ke payment ' . $payI . ' ditahan sebagai dugaan retarget/bayar ganda; lepas manual berbukti bila memang pembayaran berbeda', $ownerLog];
}
function paylist_a56_hold(mysqli $db, $logId, $note, $log = null) {
    // Audit83 B5: CAS atas status+ikatan snapshot + baca-ulang
    // persis; karantina ambiguous tidak diturunkan ke logged
    // (status snapshot dipertahankan, ikatan dipertahankan).
    $note = mb_substr((string)$note, 0, 255);
    $logId = (int)$logId;
    $expStatus = is_array($log) ? (string)($log['match_status'] ?? 'logged') : 'logged';
    if (!in_array($expStatus, ['logged', 'matched', 'ambiguous'], true)) return false;
    if (is_array($log) && paylist_fd_is_operator_bind_note($log['apply_note'] ?? '')) return false;
    $expMid = is_array($log) ? ($log['matched_id_pelanggan'] ?? null) : null;
    $expMpf = is_array($log) && isset($log['matched_id_payment']) && $log['matched_id_payment'] !== null
        ? (int)$log['matched_id_payment'] : null;
    $target = $expStatus === 'ambiguous' ? 'ambiguous' : 'logged';
    try {
        if (is_array($log)) {
            $upd = $db->prepare("UPDATE paylist_log SET match_status = ?, apply_note = ? WHERE id = ? AND match_status = ? AND applied_at IS NULL AND matched_id_payment <=> ? AND BINARY matched_id_pelanggan <=> BINARY ? AND apply_note <=> ? AND " . paylist_fd_protected_note_sql());
            if ($upd === false) return false;
            $expNote = $log['apply_note'] ?? null;
            $upd->bind_param('ssisiss', $target, $note, $logId, $expStatus, $expMpf, $expMid, $expNote);
        } else {
            // Audit84 C1: tanpa snapshot persis tidak ada transisi
            // aman (bisa menimpa ikatan/tuple konkuren).
            return false;
        }
        $okExec = $upd->execute(); $upd->close();
        if (!$okExec) return false;
        $sel = $db->prepare("SELECT match_status, matched_id_pelanggan, matched_id_payment, applied_at, apply_note FROM paylist_log WHERE id = ?");
        if ($sel === false) return false;
        $sel->bind_param('i', $logId);
        if (!$sel->execute()) { $sel->close(); return false; }
        $row = $sel->get_result()->fetch_assoc(); $sel->close();
    } catch (Throwable $e) { return false; }
    if (!$row || $row['match_status'] !== $target || $row['applied_at'] !== null
        || (string)($row['apply_note'] ?? '') !== $note) return false;
    if (is_array($log)) {
        $rowMpf = $row['matched_id_payment'] === null ? null : (int)$row['matched_id_payment'];
        if ($rowMpf !== $expMpf || ($row['matched_id_pelanggan'] ?? null) !== $expMid) return false;
    }
    return true;
}
function paylist_candidate_eligibility(mysqli $db, array $log, array $hits, $amount) {
    $prior = isset($log['matched_id_payment']) && $log['matched_id_payment'] !== null
        ? (int)$log['matched_id_payment'] : 0;
    $eligible = []; $postdated = []; $uncertain = [];
    foreach ($hits as $h) {
        try { [$cls, $reason] = paylist_a57_temporal_classify($db, $log, $h, $amount); }
        catch (Throwable $e) { $cls = 'uncertain'; $reason = 'urutan temporal tak pasti: ledger generasi alokasi tidak dapat diperiksa (' . get_class($e) . ')'; }
        $h['_a57_reason'] = $reason;
        if ($cls === 'eligible') $eligible[] = $h;
        elseif ($cls === 'postdated') $postdated[] = $h;
        else $uncertain[] = $h;
    }
    if ($prior > 0) {
        foreach ($eligible as $h) {
            if ((int)$h['id'] === $prior) return [[$h], null];
        }
        if (count($hits) > 0) {
            $ids = implode(',', array_map(function ($h) { return (int)$h['id']; }, $hits));
            return [[], ['via' => 'binding-immutable',
                'note' => 'ikatan event ke payment ' . $prior . ' tidak di-rebind otomatis ke kandidat lain (' . $ids . ') — ditahan untuk tinjauan operator; lepas hanya force-match berbukti independen']];
        }
        return [[], null];
    }
    // Kandidat tak pasti bisa jadi tujuan sebenarnya: jangan
    // auto-match kandidat eligible lain di nominal yang sama.
    if (count($uncertain) > 0) {
        $ids = implode(',', array_map(function ($h) { return (int)$h['id']; }, $uncertain));
        return [[], ['via' => 'temporal-uncertain',
            'note' => 'karantina temporal: ' . $uncertain[0]['_a57_reason'] . ' (payment ' . $ids . ') — uang tidak otomatis melunasi kandidat ini; ditahan untuk tinjauan operator; lepas hanya force-match berbukti independen']];
    }
    if (count($eligible) === 0 && count($postdated) > 0) {
        $ids = implode(',', array_map(function ($h) { return (int)$h['id']; }, $postdated));
        return [[], ['via' => 'candidate-postdates-event',
            'note' => 'kandidat payment ' . $ids . ' lahir sesudah event diterima — uang lama tidak otomatis melunasi tagihan baru; ditahan untuk tinjauan operator; lepas hanya force-match berbukti independen']];
    }
    return [$eligible, null];
}

function paylist_match_notification(mysqli $db, $logId) {
    $db->query("SET @paylist_writer_version = 2"); // Audit57 fenced rollback: writer generasi 2 (klaim/tombstone-aware)
    // RB-17: pemeriksaan fence di titik masuk — fase penjaga
    // di fungsi ini menulis (autocommit) SEBELUM transaksi;
    // tanpa penjaga di sini, request yang lolos guard HTTP
    // sebelum fence naik masih bisa menulis. Mengembalikan
    // array status yang sama dengan jalur 'tidak cocok'.
    try { c2_fence_check_commit(); } catch (RuntimeException $e) {
        // Audit83 B5: fence = keadaan belum diputuskan durabel;
        // durable=false -> notify 5xx park rute sama, bukan
        // logged yang diteruskan ke billing berikutnya.
        return ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
            'durable' => false, 'note' => 'gagal: ' . $e->getMessage()];
    }
    $logId = (int)$logId;
    $sel = $db->prepare("SELECT id, amount, match_status, applied_at, raw_title, raw_text, received_at, notif_time, receipt_ref, spent_of_log_id, matched_id_pelanggan, matched_id_payment, apply_note FROM paylist_log WHERE id = ?");
    $sel->bind_param('i', $logId);
    $sel->execute();
    $log = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$log) {
        return ['status' => 'not_found', 'candidates' => 0,
            'quarantined' => true, 'durable' => false];
    }
    // Audit85: hold asal yang sudah ditutup handoff tanpa
    // replay tidak pernah di-matcher/di-rebind lagi; ack
    // ambiguous durabel agar rantai rute berhenti.
    if (paylist_fd_is_handoff_closed_note($log['apply_note'] ?? '')
        && $log['applied_at'] === null
        && ($log['matched_id_payment'] ?? null) === null) {
        return ['status' => 'ambiguous', 'candidates' => 0,
            'quarantined' => true, 'handoff_closed' => true,
            'durable' => true, 'note' => 'hold ditutup handoff tanpa replay (audit85)'];
    }
    // Audit87: origin pending reservasi handoff tidak pernah
    // di-matcher/di-rebind/dikonsumsi duplikat selama pending
    // maupun sesudah tujuan commit sebelum closure; ack
    // ambiguous durabel agar rantai rute berhenti, hold dan
    // ikatan tersimpan dipertahankan persis.
    if (paylist_fd_is_origin_pending_note($log['apply_note'] ?? '')
        && $log['applied_at'] === null) {
        return ['status' => 'ambiguous', 'candidates' => 0,
            'quarantined' => true, 'origin_pending' => true,
            'durable' => paylist_fd_origin_pending_hash($log['apply_note'] ?? '') !== null,
            'payment' => $log['matched_id_payment'] !== null
                ? (int)$log['matched_id_payment'] : null,
            'note' => 'origin pending reservasi handoff — nol rebind/kredit origin (audit87)'];
    }
    $amount = $log['amount'];
    if ($amount === null || (int)$amount <= 0) {
        // Audit84 C2: baris tanpa nominal tetapi terikat adalah
        // bentuk rusak; jangan transisi tak-terikat menimpa ikatan.
        if (($log['matched_id_payment'] ?? null) !== null
            || ($log['matched_id_pelanggan'] ?? null) !== null) {
            return ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
                'route_hold' => true, 'durable' => false, 'note' => 'tanpa nominal tetapi terikat — bentuk rusak'];
        }
        // Audit83 B4: pembayaran tanpa nominal tidak diteruskan
        // rantai; route-hold durabel di billing ini.
        $qOk = paylist_fd_quarantine($db, $logId, null, null, 0,
            paylist_fd_route_hold_note('tanpa nominal'), $log);
        return ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
            'route_hold' => true, 'durable' => $qOk, 'note' => 'tanpa nominal'];
    }

    // Audit80: pencairan dana bukan pembayaran — tercatat untuk
    // audit, tidak pernah jadi kandidat match/apply.
    if (paylist_is_disbursement_notification($log['raw_title'] ?? '', $log['raw_text'] ?? '')) {
        $note = 'notifikasi pencairan dana (non-pembayaran) — tidak dicocokkan (audit80)';
        // Audit83 B5: ack tahan hanya bila transisi CAS +
        // baca-ulang persis terbukti; gagal = durable=false
        // -> notify 5xx park rute sama.
        $held = paylist_fd_hold_logged($db, $log, $note);
        return ['status' => 'logged', 'candidates' => 0, 'disbursement' => true, 'quarantined' => true, 'durable' => $held, 'note' => $note];
    }
    // Penjaga repost: baris yang sudah ditandai terpakai tidak pernah
    // dicocokkan lagi; baris yang sidiknya sama dengan pembayaran yang
    // sudah diterapkan dan tiba berdekatan ditahan sebagai repost —
    // status logged + tanda terpakai + catatan untuk operator. Ikatan
    // matched lama (bila ada) dilepas agar tidak menggantung.
    if (!empty($log['spent_of_log_id'])) {
        // Audit84 C2: spent hanya ack atas keputusan persis
        // (sumber ada, alasan dikenal, ikatan/tuple valid);
        // bentuk rusak = durable=false, tidak diteruskan.
        $decision84 = paylist_duplicate_decision($db, $log);
        return ['status' => 'ambiguous', 'candidates' => (int)($decision84['candidates'] ?? 0),
            'spent' => true, 'quarantined' => true,
            'durable' => !empty($decision84['valid']),
            'spent_of' => (int)$log['spent_of_log_id'],
            'payment' => $log['matched_id_payment'] !== null ? (int)$log['matched_id_payment'] : null];
    }
    // Audit83 B5: baris matched terikat oleh release operator
    // yang sedang berjalan tidak diturunkan/dilepas matcher
    // duplikat; ack ambiguous durabel, release menentukan.
    if ((string)$log['match_status'] === 'matched'
        && $log['matched_id_payment'] !== null
        && paylist_fd_is_operator_bind_note($log['apply_note'] ?? '')) {
        [$tupleOk84] = paylist_notify_tuple_validate($db, $logId, 'reserved');
        return ['status' => 'ambiguous', 'candidates' => 1, 'quarantined' => true,
            'durable' => $tupleOk84, 'payment' => (int)$log['matched_id_payment']];
    }
    // Audit84 C1: baris terikat karantina (pasangan payment+
    // pelanggan) tidak pernah dinilai ulang matcher menjadi ikatan
    // lain / tak terikat / logged. Keputusan terikat dinilai apa
    // adanya; kandidat baru yang lahir tidak me-rebind reservasi.
    if (($log['matched_id_payment'] ?? null) !== null
        || ($log['matched_id_pelanggan'] ?? null) !== null) {
        $decision84 = paylist_duplicate_decision($db, $log);
        return ['status' => 'ambiguous',
            'candidates' => (int)($decision84['candidates'] ?? 0),
            'quarantined' => true,
            'durable' => !empty($decision84['valid']),
            'payment' => $log['matched_id_payment'] !== null ? (int)$log['matched_id_payment'] : null,
            'note' => 'ikatan karantina dipertahankan (no rebind audit84 C1)'];
    }
    // Dedupe eksak referensi (keputusan D): referensi sama dengan baris
    // ter-apply = repost pasti, ditahan TANPA jendela waktu.
    $ref = paylist_touch_receipt_ref($db, $logId);
    if ($ref !== null) {
        $rq = $db->prepare("SELECT id FROM paylist_log WHERE id <> ? AND receipt_ref = ? AND match_status = 'matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 1");
        $rq->bind_param('is', $logId, $ref);
        $rq->execute();
        $srcRow = $rq->get_result()->fetch_assoc();
        $rq->close();
        if ($srcRow) {
            $spentOf = (int)$srcRow['id'];
            $note = 'repost referensi persis dari pembayaran log #' . $spentOf . ' yang sudah terpakai — ditahan; periksa manual';
            // Audit83 B5: CAS+baca-ulang persis; gagal = durable=false (5xx park), bukan fallthrough.
            $held = paylist_fd_hold_logged($db, $log, $note, $spentOf);
            return ['status' => 'logged', 'candidates' => 0, 'spent' => true, 'durable' => $held, 'spent_of' => $spentOf, 'via' => 'receipt_ref'];
        }
    }
    // Penjaga watch (provenans A+): digit struk ini pernah
    // dilunasi manual oleh operator dengan provider LAIN — struk
    // otomatis yang asli tidak boleh melunasi kedua kalinya.
    // Ditahan sebagai DUGAAN (spent_of_log_id TIDAK ditulis):
    // baris tetap dapat diputuskan operator lewat rematch.
    if ($ref !== null && strpos($ref, 'shopee:') === 0) {
        $wrow = paylist_evidence_watch_find($db, substr($ref, 7));
        if ($wrow && (int)$wrow['log_id'] !== $logId) {
            $note = 'digit struk ini sudah dilunasi manual via provider ' . $wrow['provider'] . ' (log #' . (int)$wrow['log_id'] . ') — struk otomatis ditahan sebagai dugaan bayar ganda; periksa manual';
            // Audit83 B5: CAS+baca-ulang persis; gagal = durable=false (5xx park), bukan fallthrough.
            $held = paylist_fd_hold_logged($db, $log, $note);
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'durable' => $held, 'via' => 'watch'];
        }
    }
    // Jangkar serialisasi (audit 7416938417): tanam baris watch
    // 'auto' untuk digit struk ini SEBELUM pencocokan berjalan.
    // Kedatangan belakangan dari jalur mana pun menabrak PK
    // (digits, account) yang sama; konflik milik log lain berarti
    // digit ini sudah terkonsumsi — tahan sebagai dugaan.
    if ($ref !== null && strpos($ref, 'shopee:') === 0) {
        [$aOk, $aOwner] = paylist_evidence_watch_add($db, substr($ref, 7), 'auto', $logId, 0);
        if (!$aOk && $aOwner) {
            $note = 'digit struk ini terkonsumsi log #' . (int)$aOwner['log_id'] . ' (provider ' . $aOwner['provider'] . ') — ditahan sebagai dugaan bayar ganda; periksa manual';
            // Audit83 B5: CAS+baca-ulang persis; gagal = durable=false (5xx park), bukan fallthrough.
            $held = paylist_fd_hold_logged($db, $log, $note);
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'durable' => $held, 'via' => 'watch-race'];
        }
    }
    $spentOf = paylist_spent_source($db, $log);
    if ($spentOf !== null) {
        $note = 'repost dari pembayaran log #' . $spentOf . ' yang sudah terpakai — ditahan; periksa manual';
        // Audit83 B5: CAS+baca-ulang persis; gagal = durable=false (5xx park), bukan fallthrough.
        $held = paylist_fd_hold_logged($db, $log, $note, $spentOf);
        return ['status' => 'logged', 'candidates' => 0, 'spent' => true, 'durable' => $held, 'spent_of' => $spentOf];
    }
    // Penjaga x4c (temuan Audit35 butir 6; keputusan owner 11 Des 2026
    // 19:58 WIB): repost tanpa referensi di luar jendela 72 jam yang
    // notif_time-nya sama persis dengan pemenang bersidik sama ditahan
    // sebagai DUGAAN untuk tinjauan operator — status logged +
    // suspected, BUKAN spent: spent_of_log_id TIDAK ditulis supaya
    // baris tetap dapat diputuskan operator (pelunasan manual di
    // finance bila memang pembayaran berbeda, seperti jalan keluar
    // baris spent), dan re-match memanggil matcher ini lagi sehingga
    // menahannya kembali (tidak ada jalan pintas). Tanpa apply, tanpa
    // pemasukan, tanpa perubahan masa/poin. Pembayaran bulanan sah
    // bernominal sama TIDAK tertahan: notif_time-nya berbeda.
    // Baris tertahan tetap terlihat di daftar operator (payment/index.php
    // menampilkan match_status logged yang belum diterapkan).
    if ($ref === null) {
        $x4cOf = paylist_x4c_source($db, $log);
        if ($x4cOf !== null) {
            $note = mb_substr('diduga repost GoPay >72 jam: notif_time sama persis dengan pembayaran log #' . $x4cOf . ' yang sudah terpakai (nominal sama, tanpa referensi) — ditahan untuk tinjauan operator; lunasi manual di finance bila memang pembayaran berbeda', 0, 255);
            // Audit83 B5: CAS+baca-ulang persis; gagal = durable=false (5xx park), bukan fallthrough.
            $held = paylist_fd_hold_logged($db, $log, $note);
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'durable' => $held, 'via' => 'x4c-notiftime'];
        }
    }
    // Penjaga klaim durable D20: struk TANPA referensi yang sidiknya sama
    // dengan pembayaran yang SUDAH diterapkan — BERAPA PUN usianya —
    // adalah AMBIGU (repost lama atau pembayaran baru bersidik identik)
    // dan TIDAK BOLEH dicocokkan normal. Ditahan sebagai DUGAAN
    // (spent_of_log_id TIDAK ditulis, seperti penjaga watch/x4c): baris
    // tetap logged, tanpa apply/pemasukan/perubahan masa/poin, terlihat
    // operator di daftar "Belum cocok", dapat dilepas lewat pelunasan
    // manual di finance (seperti baris spent) atau ditolak (tetap logged).
    // Penempatan sesudah penjaga sidik 72 jam + penjaga notif-time:
    // di dalam jendela sudah spent; notif_time sama sudah via=x4c-notiftime;
    // yang sampai ke sini berjarak >72 jam dengan notif_time berbeda
    // atau kosong. Tanpa penjaga ini, repost dengan notif_time yang
    // berubah (atau tanpa stempel) melunasi invoice baru — satu
    // pembayaran, dua settlement (temuan x4c yang sama, tanpa syarat
    // notif_time sama). Pembayaran bulanan sah bersidik identik ikut
    // tertahan — dipulihkan lewat pelunasan manual (lihat komentar
    // di atas paylist_spent_source).
    if ($ref === null) {
        $d20Of = paylist_durable_spent_source($db, $log);
        if ($d20Of !== null) {
            $ntKet = empty($log['notif_time']) ? 'notif_time kosong' : 'notif_time berbeda';
            $note = mb_substr('diduga pembayaran ganda (D20): sidik sama dengan pembayaran log #' . $d20Of . ' yang sudah diterapkan di luar jendela 72 jam (' . $ntKet . ') — ditahan untuk tinjauan operator; lunasi manual di finance bila memang pembayaran berbeda', 0, 255);
            // Audit83 B5: CAS+baca-ulang persis; gagal = durable=false (5xx park), bukan fallthrough.
            $held = paylist_fd_hold_logged($db, $log, $note);
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'durable' => $held, 'via' => 'd20-durable', 'suspected_of' => $d20Of, 'loser_noted' => true];
        }
    }
    // Penjaga klaim spent A37: nominal ini sudah diklaim pembayaran
    // lain pada akun yang sama (klaim durable atomik di apply, atau
    // pembayaran ter-apply lama) dan identitas struk ini tidak
    // membuktikan pembayaran berbeda (tanpa referensi, referensi
    // hilang/muncul, judul/teks berubah) — karantina sebagai dugaan,
    // tanpa silent drop. Dua referensi provider berbeda lolos di
    // paylist_spent_claim_conflict. Pelepasan manual berbukti untuk
    // log ini juga lolos (operator sudah memutuskan).
    $a37Conflict = paylist_spent_claim_conflict($db, (int)$amount, $ref, $logId);
    if ($a37Conflict !== null) {
        $whoA37 = $a37Conflict > 0 ? 'log #' . $a37Conflict : 'pembayaran sebelumnya';
        $note = mb_substr('diduga pembayaran ganda (A37 klaim spent): nominal sama sudah diklaim ' . $whoA37 . ' pada akun yang sama — ditahan untuk tinjauan operator; lepas manual berbukti bila memang pembayaran berbeda', 0, 255);
        // Audit83 B5: CAS+baca-ulang persis; gagal = durable=false (5xx park), bukan fallthrough.
        $held = paylist_fd_hold_logged($db, $log, $note);
        return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'durable' => $held, 'via' => 'a37-spent-claim', 'suspected_of' => $a37Conflict > 0 ? $a37Conflict : null, 'loser_noted' => true];
    }
    // Audit56: pemenang historis per-event sebelum kandidat saat ini.
    try {
        $evIdentity = paylist_event_identity((int)$amount, (string)($log['raw_title'] ?? ''), (string)($log['raw_text'] ?? ''), (string)($log['notif_time'] ?? ''), $ref);
        $evClaim = paylist_event_claim_lookup($db, $evIdentity);
    } catch (Throwable $e) {
        if (paylist_a56_hold($db, $logId, 'klaim per-event durable tidak dapat diperiksa (' . get_class($e) . ') — ditahan fail-closed untuk tinjauan operator; periksa manual', $log)) {
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'event-claim-unavailable', 'loser_noted' => true, 'binding_preserved' => true, 'durable' => true];
        }
        return ['status' => 'ambiguous', 'candidates' => 0, 'suspected' => true, 'via' => 'event-claim-unavailable', 'quarantined' => true, 'durable' => false];
    }
    if ($evClaim && (int)$evClaim['log_id'] !== $logId) {
        if (paylist_a56_hold($db, $logId, 'event ini sudah terklaim log #' . (int)$evClaim['log_id'] . ' untuk payment ' . (int)$evClaim['target_id'] . ' (klaim per-event durable) — tidak dicocokkan ke tagihan lain; lepas hanya dengan bukti independen', $log)) {
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'event-claim', 'suspected_of' => (int)$evClaim['log_id'], 'loser_noted' => true, 'binding_preserved' => true, 'durable' => true];
        }
        return ['status' => 'ambiguous', 'candidates' => 0, 'suspected' => true, 'via' => 'event-claim', 'quarantined' => true, 'durable' => false];
    }
    // Penjaga ledger manual Audit40: event yang cocok dengan
    // pemasukan manual baru-baru ini ditahan SEBELUM kandidat dicari
    // (port deV2 Audit38). Pelepasan manual berbukti yang belum
    // terkonsumsi untuk log ini melewati penjaga (keputusan operator
    // sudah tercatat); selain itu fail-closed.
    $relA40 = paylist_manual_release_row($db, $logId);
    $relA40Ok = $relA40 && (int)$relA40['amount'] === (int)$amount && $relA40['consumed_at'] === null;
    if (!$relA40Ok) {
        try {
            $manualHold = paylist_manual_ledger_hold($db, (int)$amount, null, null, null, $logId);
        } catch (Throwable $e) {
            $note = 'ledger manual tidak dapat diperiksa (' . get_class($e) . ') — ditahan fail-closed untuk tinjauan operator; periksa manual';
            // Audit83 B5: CAS+baca-ulang persis; gagal = durable=false (5xx park), bukan fallthrough.
            $held = paylist_fd_hold_logged($db, $log, $note);
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'durable' => $held, 'via' => 'manual-ledger-unavailable', 'loser_noted' => true];
            $manualHold = null;
        }
        if ($manualHold !== null) {
            $note = mb_substr('diduga pembayaran sama dengan ledger manual ' . $manualHold['idtrx'] . ' (' . $manualHold['tanggal_pembayaran'] . ', cocok ' . $manualHold['match_kind'] . ') — ditahan untuk tinjauan operator; lepas hanya dengan bukti independen', 0, 255);
            // Audit83 B5: CAS+baca-ulang persis; gagal = durable=false (5xx park), bukan fallthrough.
            $held = paylist_fd_hold_logged($db, $log, $note);
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'durable' => $held, 'via' => 'manual-ledger', 'manual_idtrx' => $manualHold['idtrx'], 'loser_noted' => true];
        }
    }
    $hits = paylist_find_candidates($db, (int)$amount);
    // Audit56: binding immutable + kandidat lahir sesudah event.
    [$hits, $a56Hold] = paylist_candidate_eligibility($db, $log, $hits, (int)$amount);
    if ($a56Hold !== null) {
        if (paylist_a56_hold($db, $logId, $a56Hold['note'], $log)) {
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => $a56Hold['via'], 'loser_noted' => true, 'binding_preserved' => true, 'durable' => true];
        }
        return ['status' => 'ambiguous', 'candidates' => 0, 'suspected' => true, 'via' => $a56Hold['via'], 'quarantined' => true, 'durable' => false];
    }
    if (count($hits) === 1) {
        $mid = (string)$hits[0]['id_pelanggan'];
        $mpf = (int)$hits[0]['id'];
        // Audit40 identitas kandidat vs ledger manual: pelanggan sama
        // + dasar sama dengan pemasukan manual baru-baru ini (kasus
        // kode unik NULL) = diduga pembayaran yang sama sudah
        // dicatat manual. Pelepasan berbukti melewati penjaga ini.
        // Audit42-A: pelepasan log ini hanya melewati karantina
        // kandidat bila terikat payment kandidat PERSIS ini (+
        // nominal sama, belum terkonsumsi). Pelepasan untuk invoice
        // lain tidak membersihkan event ini.
        $relCandOk = $relA40 && (int)$relA40['payment_id'] === $mpf
            && (int)$relA40['amount'] === (int)$amount && $relA40['consumed_at'] === null;
        if (!$relCandOk) {
            try {
                $manualIdHold = paylist_manual_ledger_hold($db, (int)$amount, (int)$mid, paylist_base_from_payment_row($hits[0]), null, $logId);
            } catch (Throwable $e) { $manualIdHold = ['idtrx' => '(ledger tidak terbaca)', 'tanggal_pembayaran' => '', 'match_kind' => 'manual-ledger-unavailable']; }
            // Kecualikan ledger milik kandidat sendiri: payment
            // kandidat masih UNPAID, jadi pemasukan manual ber-idtrx
            // sama tidak mungkin settlement kandidat ini; baris yang
            // cocok identitas adalah settlement payment sebelumnya.
            if ($manualIdHold !== null) {
                $note = mb_substr('diduga pembayaran sama dengan ledger manual ' . $manualIdHold['idtrx'] . ' (' . $manualIdHold['tanggal_pembayaran'] . ', cocok ' . $manualIdHold['match_kind'] . ') — ditahan untuk tinjauan operator; lepas hanya dengan bukti independen', 0, 255);
                // Audit83 B5: CAS+baca-ulang persis; gagal = durable=false (5xx park), bukan fallthrough.
                $held = paylist_fd_hold_logged($db, $log, $note);
                return ['status' => 'logged', 'candidates' => 1, 'suspected' => true, 'durable' => $held, 'via' => 'manual-ledger', 'manual_idtrx' => $manualIdHold['idtrx'], 'loser_noted' => true];
            }
        }
        // Audit82: tepat satu kandidat eligible TIDAK lagi
        // bertransisi matched/auto-apply. Klasifikasi notifikasi
        // QRIS tidak terverifikasi provider (teks non-pembayaran
        // tanpa frasa audit80 bisa bernominal persis tagihan ini),
        // jadi event dikarantina durabel: ambiguous terikat
        // kandidat (klaim tereservasi, kode tidak bebas), nol
        // kredit/pemasukan/poin/masa/outbox. Pelepasan hanya
        // manual berbukti provider independen (operatorOverride).
        // durable=false wajib dijawab notify 500 (retry rute
        // sama), tidak pernah ack/forward.
        $qOk = paylist_fd_quarantine($db, $logId, $mid, $mpf, 1, null, $log);
        if ($qOk) {
            try { paylist_fd_alert($db, $logId, (int)$amount, 1, $mpf); }
            catch (Throwable $e) { /* alert tidak boleh merusak karantina */ }
        }
        return ['status' => 'ambiguous', 'candidates' => 1, 'quarantined' => true,
            'durable' => $qOk, 'id_pelanggan' => $mid, 'payment' => $mpf,
            'note' => paylist_fd_note($mpf, 1)];
    }
    if (count($hits) > 1) {
        // Audit42-A: ambiguitas legacy pelanggan+dasar juga menahan
        // bentuk ambigu (selaras deV2): bila satu kandidat cocok
        // ledger manual kode-NULL/tanpa-join, event dikarantina
        // per-log sebelum settlement apa pun, bukan sekadar
        // ambiguous. Pelepasan berbukti terikat salah satu kandidat
        // persis melewati penjaga ini (operator sudah memilih).
        $relAmbOk = $relA40 && (int)$relA40['amount'] === (int)$amount
            && $relA40['consumed_at'] === null
            && in_array((int)$relA40['payment_id'], array_map(function ($h) { return (int)$h['id']; }, $hits), true);
        if (!$relAmbOk) {
            foreach ($hits as $hitAmb) {
                try {
                    $holdAmb = paylist_manual_ledger_hold($db, (int)$amount, (int)$hitAmb['id_pelanggan'], paylist_base_from_payment_row($hitAmb), null, $logId);
                } catch (Throwable $e) { $holdAmb = ['idtrx' => '(ledger tidak terbaca)', 'tanggal_pembayaran' => '', 'match_kind' => 'manual-ledger-unavailable']; }
                if ($holdAmb !== null) {
                    $noteAmb = mb_substr('diduga pembayaran sama dengan ledger manual ' . $holdAmb['idtrx'] . ' (' . $holdAmb['tanggal_pembayaran'] . ', cocok ' . $holdAmb['match_kind'] . '); ' . count($hits) . ' kandidat — ditahan untuk tinjauan operator; lepas hanya dengan bukti independen', 0, 255);
                    // Audit83 B5: CAS+baca-ulang persis; gagal = durable=false (5xx park), bukan fallthrough.
                    $held = paylist_fd_hold_logged($db, $log, $noteAmb);
                    return ['status' => 'logged', 'candidates' => count($hits), 'suspected' => true, 'durable' => $held, 'via' => 'manual-ledger', 'manual_idtrx' => $holdAmb['idtrx'], 'loser_noted' => true];
                    break;
                }
            }
        }
        // Audit83 B5: ambigu >1 = karantina CAS tak terikat +
        // baca-ulang persis (catatan karantina berawalan tetap,
        // masuk antrean operator); ikatan lama tidak di-rebind,
        // baris matched terikat tidak diturunkan. Alert outbox
        // UNIQUE(log_id) mencegah duplikat pada re-match.
        $ambDurable = paylist_fd_quarantine($db, $logId, null, null, count($hits), null, $log);
        if ($ambDurable) {
            try { paylist_ambiguous_alert($db, $logId, $hits); } catch (Throwable $e) { /* hook tidak boleh merusak matcher */ }
        }
        return ['status' => 'ambiguous', 'candidates' => count($hits),
            'quarantined' => true, 'durable' => $ambDurable];
    }
    // 0 kandidat UNPAID/PENDING/EXPIRED di billing ini.
    // Audit83 B4 route-hold: TIDAK dijawab logged (logged =
    // aplikasi meneruskan ke billing berikutnya; rute
    // v2New-first/legacy aktual belum terbukti fail-closed
    // dan forwarding bisa auto-apply di sana). Event ditahan
    // durabel ambiguous tak terikat di billing pertama ini
    // (tidak drop/discard, antrean operator SLA <=24 jam);
    // duplikat/retry menilai ulang route-hold ini bila
    // kandidat lahir kemudian, lalu mengarantina terikat.
    // Dugaan pemenang C3 dicatat di catatan route-hold.
    $w = $db->prepare("SELECT id, matched_id_payment FROM paylist_log WHERE amount = ? AND match_status = 'matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 5");
    $w->bind_param('i', $amount);
    $w->execute();
    $wres = $w->get_result();
    $winner = null;
    while ($wr = $wres->fetch_assoc()) {
        if ($wr['matched_id_payment'] !== null) { $winner = $wr; break; }
    }
    $w->close();
    $extra = $winner
        ? 'diduga bayar ganda/kalah berebut: nominal sama dengan log #' . (int)$winner['id']
            . ' yang melunasi payment ' . (int)$winner['matched_id_payment'] . ' — BELUM terkonfirmasi'
        : 'kode belum lahir/nominal tidak dikenal di billing ini';
    $qOk = paylist_fd_quarantine($db, $logId, null, null, 0,
        paylist_fd_route_hold_note($extra), $log);
    if ($qOk) {
        try { paylist_fd_alert($db, $logId, (int)$amount, 0, 0); }
        catch (Throwable $e) { /* alert tidak boleh merusak route-hold */ }
    }
    return ['status' => 'ambiguous', 'candidates' => 0, 'quarantined' => true,
        'route_hold' => true, 'durable' => $qOk,
        'loser_noted' => $winner ? true : false,
        'suspected' => $winner ? true : false];
}

// Titik hook alert kasus ambigu (keputusan C1, user 23 Nov 2026 21:08 +
// 21:13): channel alert DIPUTUSKAN berjalan di sisi APLIKASI Android
// (getar/notifikasi/dering HP + lencana jumlah kasus ambigu — tugas agen
// Stage D, membaca status ambiguous dari respons notify). WA/email dari
// server DIPENDING untuk saat ini (nanti dibutuhkan) — JANGAN kirim alert
// WA/email dari sini. Fungsi ini sengaja NO-OP dan dipertahankan sebagai
// titik integrasi bila alert server nanti dibutuhkan. Dipanggil matcher
// hanya pada transisi BARU ke ambiguous (insert baru maupun re-match).
// Catatan implementasi bila nanti diaktifkan: fungsi ini dipanggil dari
// DALAM transaksi matcher — antrekan pengiriman / kirim sesudah commit,
// jangan blokir transaksi dengan HTTP keluar. $candidates = baris kandidat
// (id proforma + id_pelanggan) untuk isi alert nanti.
function paylist_ambiguous_alert(mysqli $db, $logId, array $candidates) {
    // Keputusan (f) owner 30 Nov 2026: alert ambigu via WA SAJA (email
    // ditolak), satu pesan per kasus; notifikasi lokal HP tetap utama.
    // Fungsi ini berjalan di dalam alur matcher: ia TIDAK mengirim HTTP.
    // Ia hanya mengklaim + mengantrikan alert ke paylist_alert_outbox
    // (UNIQUE(log_id) — klaim kedua untuk kasus yang sama gugur diam-diam),
    // pengiriman dilakukan paylist_alert_flush() oleh pemanggil sesudah
    // matcher selesai. Konfigurasi di paylist_alert_config baris pertama
    // (wa_number + enabled); tanpa konfigurasi / nonaktif: diam.
    $logId = (int)$logId;
    $cfg = $db->query("SELECT wa_number, enabled FROM paylist_alert_config ORDER BY id ASC LIMIT 1");
    if (!$cfg || !($row = $cfg->fetch_assoc())) return;
    if ((int)$row['enabled'] !== 1) return;
    $waNumber = trim((string)$row['wa_number']);
    if ($waNumber === '') return;

    $sel = $db->prepare("SELECT amount FROM paylist_log WHERE id = ?");
    $sel->bind_param('i', $logId);
    $sel->execute();
    $log = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$log) return;

    $list = [];
    foreach ($candidates as $c) {
        $list[] = 'payment ' . (int)($c['id'] ?? 0);
    }
    // Isi alert MINIMAL (audit 7324097013 butir 4): tanpa nama
    // pelanggan dan tanpa teks notifikasi mentah — pesan ini
    // keluar ke WhatsApp, rincian kasus cukup dibuka operator di
    // tab Paylist. Yang dipertahankan hanya penunjuk kasus:
    // nomor log, nominal, jumlah + id kandidat.
    $msg = '*Paylist — pembayaran ambigu*' . chr(10)
        . 'Log #' . $logId . ' - Rp' . number_format((int)$log['amount'], 0, ',', '.') . chr(10)
        . count($candidates) . ' kandidat: ' . implode(', ', $list) . chr(10)
        . 'Perlu keputusan operator: buka tab Paylist, periksa, lalu putuskan.';
    $ins = $db->prepare("INSERT IGNORE INTO paylist_alert_outbox (log_id, wa_number, message) VALUES (?, ?, ?)");
    $ins->bind_param('iss', $logId, $waNumber, $msg);
    $ins->execute();
    $ins->close();
}

/**
 * Kirim alert ambigu yang mengantre di paylist_alert_outbox (maks 5 per
 * panggilan). Dipanggil notify.php / paylist_rematch.php SESUDAH matcher
 * selesai — tidak pernah dari dalam matcher. Best-effort total: semua
 * kegagalan dicatat di baris outbox (attempts/last_error) dan fungsi ini
 * tidak pernah melempar. Keberhasilan dicatat juga ke tabel report,
 * sama seperti pengiriman WA lain di sistem ini.
 */
function paylist_alert_claim(mysqli $db, $outboxId) {
    // Klaim atomik satu baris outbox; mengembalikan [token fencing,
    // attempts sesudah klaim], atau null bila baris sudah diklaim
    // flush lain. Percobaan dihitung AWET di klaim (audit
    // 7324097013): kenaikan attempts satu transaksi dengan klaim,
    // jadi crash di titik mana pun sesudah klaim tetap mengonsumsi
    // percobaan itu dan batas 5 tidak bisa dilewati crash berulang.
    $token = bin2hex(random_bytes(16));
    $claim = $db->prepare("UPDATE paylist_alert_outbox SET status = 'sending', claimed_at = NOW(), claim_token = ?, attempts = attempts + 1 WHERE id = ? AND status = 'pending'");
    $claim->bind_param('si', $token, $outboxId);
    $claim->execute();
    $ok = $claim->affected_rows === 1;
    $claim->close();
    if (!$ok) return null;
    $sel = $db->prepare("SELECT attempts FROM paylist_alert_outbox WHERE id = ?");
    $sel->bind_param('i', $outboxId);
    $sel->execute();
    $att = $sel->get_result()->fetch_assoc();
    $sel->close();
    return [$token, $att ? (int)$att['attempts'] : 0];
}

function paylist_alert_send(array $row) {
    // Kirim satu alert ke gateway WA. Murni I/O, tanpa DB.
    // Mengembalikan [messageId|null, err|null].
    $err = null; $messageId = null;
    try {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL            => 'https://wa.netter.my.id/send/message',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => array_merge(
                ['Content-Type: application/json'],
                function_exists('getWaHeaders') ? getWaHeaders() : []),
            CURLOPT_POSTFIELDS     => json_encode([
                'phone'   => (string)$row['wa_number'],
                'message' => (string)$row['message'],
            ]),
        ]);
        $resp = curl_exec($curl);
        $cerr = curl_error($curl);
        // (curl_close dihapus: no-op sejak PHP 8.0, deprecated di 8.5; handle cURL dilepas otomatis.)
        if ($resp === false) {
            $err = 'curl: ' . $cerr;
        } else {
            $jr = json_decode((string)$resp, true);
            if (isset($jr['results']['message_id'])) {
                $messageId = (string)$jr['results']['message_id'];
            } else {
                $err = 'gateway tanpa message_id: ' . mb_substr((string)$resp, 0, 120);
            }
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
    return [$messageId, $err];
}

function paylist_alert_finalize(mysqli $db, $outboxId, $token, $attempts, $messageId, $err, $waNumber, $message) {
    // Finalkan baris HANYA bila klaim masih milik token ini
    // (fencing): pengirim basi yang terhenti melewati ambang reaper
    // lalu bangun sesudah baris diklaim ulang flush lain akan gagal
    // di sini (affected_rows 0) dan tidak menulis apa pun — termasuk
    // tidak menulis baris report ganda. Mengembalikan true bila
    // finalisasi diterapkan.
    if ($messageId !== null) {
        $upd = $db->prepare("UPDATE paylist_alert_outbox SET status = 'sent', attempts = ?, message_id = ?, sent_at = NOW(), last_error = NULL, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
        $upd->bind_param('isis', $attempts, $messageId, $outboxId, $token);
        $upd->execute();
        $ok = $upd->affected_rows === 1;
        $upd->close();
        if (!$ok) return false;
        $rep = $db->prepare("INSERT INTO report(target, message, status, message_id, timestamp) VALUES (?, ?, 'sent', ?, NOW())");
        $rep->bind_param('sss', $waNumber, $message, $messageId);
        $rep->execute(); $rep->close();
        return true;
    }
    $status = $attempts >= 5 ? 'failed' : 'pending';
    $err = mb_substr((string)$err, 0, 255);
    $upd = $db->prepare("UPDATE paylist_alert_outbox SET status = ?, attempts = ?, last_error = ?, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
    $upd->bind_param('sisis', $status, $attempts, $err, $outboxId, $token);
    $upd->execute();
    $ok = $upd->affected_rows === 1;
    $upd->close();
    return $ok;
}

function paylist_alert_flush(mysqli $db) {
    // Audit53 D35 (owner): alert nonaktif = flush NO-OP total.
    // Pemeriksaan enabled SEBELUM reaper/klaim/kirim agar antrean
    // lama utuh persis (tanpa hapus/replay/mutasi status) dan
    // pemanggil mana pun (worker terjadwal maupun jalur lain)
    // tidak bisa mengirim selagi paylist_alert_config.enabled != 1.
    // Baca config saja, tanpa efek; karena itu mendahului gate fence.
    $cfgD35 = $db->query("SELECT enabled FROM paylist_alert_config ORDER BY id ASC LIMIT 1");
    $rowD35 = $cfgD35 ? $cfgD35->fetch_assoc() : null;
    if (!$rowD35 || (int)$rowD35['enabled'] !== 1) {
        return ['reaped' => 0, 'sent' => 0, 'failed' => 0, 'requeued' => 0, 'cancelled' => 0, 'disabled' => 1];
    }
    // Audit44 D21: flush efek kedua hanya di job container
    // terkelola host; web/stub/luar boundary ditolak.
    require_once __DIR__ . '/paylist_fence.php';
    pf_effect_gate('paylist_alert_flush');
    // Reaper klaim basi: pengirim yang mati di tengah kirim (timeout
    // kirim 10 dtk; ambang 120 dtk) meninggalkan status 'sending' -
    // kembalikan ke 'pending' agar at-least-once tetap hidup. Token
    // klaim lama dibersihkan; finalisasi basi apa pun sesudah ini
    // ditolak fencing di paylist_alert_finalize.
    // Mengembalikan ringkasan hitungan putaran ini (reaped/sent/
    // failed/requeued/cancelled) untuk worker terjadwal dan log.
    $stats = ['reaped' => 0, 'sent' => 0, 'failed' => 0, 'requeued' => 0, 'cancelled' => 0];
    $db->query("UPDATE paylist_alert_outbox SET status = 'pending', claimed_at = NULL, claim_token = NULL WHERE status = 'sending' AND claimed_at < (NOW() - INTERVAL 120 SECOND)");
    $stats['reaped'] = (int)$db->affected_rows;
    $res = $db->query("SELECT id, log_id, wa_number, message, attempts FROM paylist_alert_outbox WHERE status = 'pending' ORDER BY id ASC LIMIT 5");
    if (!$res) return $stats;
    $pending = $res->fetch_all(MYSQLI_ASSOC);
    if (!$pending) return $stats;

    $waCfg = __DIR__ . '/../wa/wa_config.php';
    if (file_exists($waCfg)) require_once $waCfg;

    foreach ($pending as $row) {
        $oid = (int)$row['id'];
        // Baris yang percobaannya sudah habis (klaim terakhir mati
        // sebelum finalisasi) tidak pernah diklaim/dikirim lagi:
        // tutup sebagai failed. Tanpa penjaga ini reaper akan
        // menghidupkan baris attempts>=5 selamanya.
        if ((int)$row['attempts'] >= 5) {
            $fx = $db->prepare("UPDATE paylist_alert_outbox SET status = 'failed', last_error = 'batas percobaan tercapai; klaim terakhir tidak terfinalisasi' WHERE id = ? AND status = 'pending'");
            $fx->bind_param('i', $oid);
            $fx->execute();
            if ($fx->affected_rows === 1) $stats['failed']++;
            $fx->close();
            continue;
        }
        $klaim = paylist_alert_claim($db, $oid);
        if ($klaim === null) continue;
        [$token, $attempts] = $klaim;
        // Cek ulang keadaan kasus SEBELUM mengirim: alert hanya
        // bermakna selama kasusnya masih ambigu dan belum diterapkan.
        // Kasus yang sudah selesai lewat jalur apa pun (apply,
        // kecocokan susulan, spent, resolve, force-match) dibatalkan
        // di sini - operator tidak menerima alert basi, dan baris
        // 'cancelled' menjadi jejak auditnya.
        $logId = (int)$row['log_id'];
        $chk = $db->prepare("SELECT match_status, applied_at FROM paylist_log WHERE id = ?");
        $chk->bind_param('i', $logId);
        $chk->execute();
        $lg = $chk->get_result()->fetch_assoc();
        $chk->close();
        $masihTerbuka = $lg && $lg['match_status'] === 'ambiguous' && $lg['applied_at'] === null;
        if (!$masihTerbuka) {
            $alasan = 'kasus selesai sebelum alert terkirim';
            $cx = $db->prepare("UPDATE paylist_alert_outbox SET status = 'cancelled', last_error = ?, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
            $cx->bind_param('sis', $alasan, $oid, $token);
            $cx->execute();
            if ($cx->affected_rows === 1) $stats['cancelled']++;
            $cx->close();
            continue;
        }
        [$messageId, $err] = paylist_alert_send($row);
        $okf = paylist_alert_finalize($db, $oid, $token, $attempts, $messageId, $err, (string)$row['wa_number'], (string)$row['message']);
        if ($okf) {
            if ($messageId !== null) $stats['sent']++;
            elseif ($attempts >= 5) $stats['failed']++;
            else $stats['requeued']++;
        }
    }
    return $stats;
}

// Penanda loser C3 bentuk A: baris matched + belum diterapkan karena
// pelunasan kalah klaim atomik (proforma sudah PAID oleh notifikasi lain).
// Dipanggil pemanggil apply (notify.php dan paylist_rematch_log) SESUDAH
// apply mengembalikan applied=false. Menulis apply_note yang menyebut
// proforma pemenang + log pemenang — hanya bila baris ini memang matched +
// belum diterapkan DAN proformanya kini PAID; bila tidak, diam.
// Best-effort: tidak pernah melempar.
function paylist_maybe_mark_loser(mysqli $db, $logId) {
    $logId = (int)$logId;
    try {
        $sel = $db->prepare("SELECT id, match_status, matched_id_payment, applied_at, apply_note FROM paylist_log WHERE id = ?");
        $sel->bind_param('i', $logId);
        $sel->execute();
        $log = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$log || $log['match_status'] !== 'matched' || $log['applied_at'] !== null || $log['matched_id_payment'] === null) {
            return false;
        }
        // Jangan timpa catatan loser yang sudah ada (idempotent),
        // dan jangan timpa catatan tuple release83 ikatan operator
        // (verifikasi tuple B1/B3 harus tetap terbaca persis).
        if ($log['apply_note'] !== null && (strpos($log['apply_note'], 'kalah berebut') === 0
            || paylist_fd_is_operator_bind_note($log['apply_note']))) {
            return false;
        }
        $pf = (int)$log['matched_id_payment'];
        $p = $db->prepare("SELECT status FROM payment WHERE id = ?");
        $p->bind_param('i', $pf);
        $p->execute();
        $prof = $p->get_result()->fetch_assoc();
        $p->close();
        if (!$prof || $prof['status'] !== 'PAID') {
            return false;
        }
        // Pemenang = log pertama yang menerapkan proforma ini.
        $w = $db->prepare("SELECT id FROM paylist_log WHERE matched_id_payment = ? AND applied_at IS NOT NULL ORDER BY applied_at ASC LIMIT 1");
        $w->bind_param('i', $pf);
        $w->execute();
        $winner = $w->get_result()->fetch_assoc();
        $w->close();
        if ($winner) {
            $note = 'kalah berebut: payment ' . $pf . ' sudah dilunasi notifikasi log #' . (int)$winner['id'] . ' — cocokkan ulang manual bila pembayaran ini untuk tagihan lain';
        } else {
            $note = 'kalah berebut: payment ' . $pf . ' sudah PAID (dilunasi di luar log ini) — cocokkan ulang manual bila pembayaran ini untuk tagihan lain';
        }
        $upd = $db->prepare("UPDATE paylist_log SET apply_note = ? WHERE id = ? AND match_status = 'matched' AND applied_at IS NULL AND matched_id_payment = ? AND apply_note <=> ? AND " . paylist_fd_protected_note_sql());
        $oldNoteLoser = $log['apply_note'] ?? null;
        $upd->bind_param('siis', $note, $logId, $pf, $oldNoteLoser);
        $upd->execute();
        $upd->close();
        return true;
    } catch (Throwable $e) {
        error_log('C3 mark-loser gagal (log ' . $logId . '): ' . $e->getMessage());
        return false;
    }
}

// Re-match satu baris log (§5 desain). Mengembalikan
// ['ok', 'log_id', 'before', 'after', 'applied', 'note', ...] plus
// 'applied_at'/'apply_note' segar sesudah pelunasan (untuk tampilan admin).
function paylist_rematch_log(mysqli $db, $logId, $oleh) {
    $db->query("SET @paylist_writer_version = 2"); // Audit57 fenced rollback: writer generasi 2 (klaim/tombstone-aware)
    $logId = (int)$logId;
    $oleh = mb_substr((string)$oleh, 0, 64);
    $out = ['ok' => false, 'log_id' => $logId, 'before' => null, 'after' => null, 'applied' => false, 'note' => ''];

    $match = null;
    $after = null;
    $db->begin_transaction();
    c2_fence_check_commit();
    try {
        $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_payment, applied_at, spent_of_log_id, apply_note FROM paylist_log WHERE id = ? FOR UPDATE");
        $sel->bind_param('i', $logId);
        $sel->execute();
        $log = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$log) {
            $db->rollback();
            $out['note'] = 'log tidak ditemukan';
            return $out;
        }
        $out['before'] = $log['match_status'];
        // Eligibilitas C2+C3: baris yang sudah diterapkan tidak bisa
        // di-re-match; baris matched + BELUM diterapkan BISA (loser C3 —
        // dicocokkan ulang ke tagihannya sendiri, atau dilepas bila tidak
        // ada kandidat). Baris dengan status di luar ketiganya ditolak.
        if ($log['applied_at'] !== null) {
            $db->rollback();
            $out['after'] = $log['match_status'];
            $out['note'] = 'sudah diterapkan — tidak ada yang dicocokkan ulang';
            return $out;
        }

        // Audit80: baris pencairan dana tidak pernah dilepas ke pelunasan.
        if (paylist_log_is_disbursement($db, $logId)) {
            $db->rollback();
            $out['after'] = $log['match_status'];
            $out['note'] = 'notifikasi pencairan dana (non-pembayaran) — re-match ditolak (audit80)';
            return $out;
        }
        // Penjaga repost: baris yang struknya sudah terpakai tidak bisa
        // di-re-match (termasuk dari hook kelahiran kode). Jalan keluar
        // operator untuk pembayaran yang memang berbeda adalah pelunasan
        // manual di finance — baris log tetap menjadi bukti.
        if (!empty($log['spent_of_log_id'])) {
            $db->rollback();
            $out['after'] = $log['match_status'];
            $out['note'] = 'struk sudah terpakai oleh log #' . (int)$log['spent_of_log_id'] . ' — re-match ditolak; lunasi manual bila memang pembayaran berbeda';
            return $out;
        }
        if (!in_array($log['match_status'], ['logged', 'ambiguous', 'matched'], true)) {
            $db->rollback();
            $out['after'] = $log['match_status'];
            $out['note'] = 'status ' . $log['match_status'] . ' tidak bisa dicocokkan ulang';
            return $out;
        }
        // Audit68 containment B HARDCODE ON (keputusan owner
        // 7738333740 butir 4): env PAYLIST_CONTAINMENT_B tidak lagi
        // menentukan gate — env hilang/invalid/recreate/job-container
        // tanpa env tidak bisa membuka rematch rentan. Pencabutan
        // containment hanya lewat deploy kode atas keputusan owner.
        // Containment menghentikan SEMUA rematch
        // otomatis (duplikat notify, kode-birth, operator) di titik
        // bersama ini: log tetap tidak diterapkan, sebab karantina
        // + pemicu tercatat terlihat operator, nol kredit.
        // Pelepasan hanya force-match berbukti independen.
        // Notify event pertama TIDAK diubah (residual first
        // delivery tertulis di paket containment B).
        if (true) { // Audit68 hardcode ON, lihat komentar di atas
            // Audit70 guard apply_note: titik ini hanya tercapai event
            // belum selesai yang eligible (applied_at NULL, bukan spent,
            // status logged/ambiguous/matched — settled/spent/status lain
            // sudah return di atas tanpa menyentuh catatan). Bukti
            // pemenang yang sudah tercatat (mis. dugaan D20 menyebut log
            // pemenang) TIDAK ditimpa: alasan containment di-append
            // sesudahnya, sekali saja (idempoten pada rematch/kode-birth
            // berikutnya), dalam batas varchar(255) dengan awalan bukti
            // dipertahankan. Catatan kosong menerima teks containment utuh.
            $noteLama = trim((string)($log['apply_note'] ?? ''));
            if (paylist_fd_is_operator_bind_note($noteLama)
                || paylist_fd_is_quarantine_note($noteLama)
                || strpos($noteLama, 'containment B:') === 0) {
                // Audit84 C1: catatan keputusan durabel (tuple
                // release, karantina first-delivery, route-hold,
                // containment) dipertahankan PERSIS; rematch tidak
                // menimpa/memotongnya. Stempel audit di bawah tetap
                // mencatat percobaan rematch ini.
                $noteB = (string)($log['apply_note'] ?? '');
            } elseif ($noteLama === '') {
                $noteB = 'containment B: rematch otomatis dikarantina (pemicu ' . $oleh . ') — pelepasan manual berbukti independen saja';
            } elseif (strpos($noteLama, 'containment B') !== false) {
                $noteB = $noteLama;
            } else {
                $suffixB = ' | containment B: rematch dikarantina (pemicu ' . $oleh . ') — lepas manual berbukti saja';
                $budget = 255 - mb_strlen($suffixB);
                if ($budget < 0) { $suffixB = mb_substr($suffixB, 0, 255); $budget = 0; }
                $noteB = mb_substr($noteLama, 0, $budget) . $suffixB;
            }
            $updB = $db->prepare("UPDATE paylist_log SET apply_note = ?, rematch_count = rematch_count + 1, last_rematch_at = NOW(), rematched_by = ? WHERE id = ? AND applied_at IS NULL AND spent_of_log_id IS NULL AND match_status = ? AND matched_id_payment <=> ? AND BINARY matched_id_pelanggan <=> BINARY ? AND apply_note <=> ?");
            $snapMpfB = isset($log['matched_id_payment']) && $log['matched_id_payment'] !== null ? (int)$log['matched_id_payment'] : null;
            $snapMidB = $log['matched_id_pelanggan'] ?? null;
            $snapNoteB = $log['apply_note'] ?? null;
            $snapStatusB = (string)$log['match_status'];
            $updB->bind_param('ssisiss', $noteB, $oleh, $logId, $snapStatusB, $snapMpfB, $snapMidB, $snapNoteB);
            $updB->execute();
            $updRowsB = $updB->affected_rows;
            $updB->close();
            if ($updRowsB !== 1) {
                $db->rollback();
                $out['after'] = $log['match_status'];
                $out['note'] = 'containment B: keadaan log berubah konkuren — rematch ditahan fail-closed (audit84 C1)';
                return $out;
            }
            c2_fence_check_commit();
            $db->commit();
            $out['ok'] = true;
            $out['after'] = $log['match_status'];
            $out['applied'] = false;
            $out['containment_b'] = true;
            $out['note'] = $noteB;
            return $out;
        }
        // Matcher bersama (transisi status ditulis di sini, masih di dalam
        // transaksi yang sama; baris terkunci FOR UPDATE sehingga dua
        // operator yang bersamaan tidak bisa meloloskan dua transisi).
        $match = paylist_match_notification($db, $logId);
        $after = $match['status'];
        // C3: re-match atas loser matched yang tidak menemukan kandidat
        // melepaskan kecocokan lamanya (proforma lama sudah PAID / tidak
        // cocok lagi) agar baris kembali `logged` dan terlihat di filter
        // "Belum cocok". Catatan matcher (bila ada penanda loser) dipertahankan;
        // bila matcher tidak mencatat apa-apa, tulis catatan lepas generik.
        if ($after === 'logged' && $log['match_status'] === 'matched' && empty($match['binding_preserved'])) {
            // Audit84 C1 (pertahanan berlapis; containment membuat
            // cabang ini tak tercapai): lepas loser hanya CAS atas
            // snapshot ikatan+catatan persis dan catatan tak
            // terproteksi; tuple/karantina tidak pernah dilepas.
            $snapMpfRel = isset($log['matched_id_payment']) && $log['matched_id_payment'] !== null ? (int)$log['matched_id_payment'] : null;
            $snapMidRel = $log['matched_id_pelanggan'] ?? null;
            $snapNoteRel = $log['apply_note'] ?? null;
            if (!empty($match['loser_noted'])) {
                $rel = $db->prepare("UPDATE paylist_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_payment = NULL WHERE id = ? AND applied_at IS NULL AND match_status = 'matched' AND matched_id_payment <=> ? AND BINARY matched_id_pelanggan <=> BINARY ? AND apply_note <=> ? AND " . paylist_fd_protected_note_sql());
                $rel->bind_param('iiss', $logId, $snapMpfRel, $snapMidRel, $snapNoteRel);
            } else {
                $relNote = 'cocok ulang: tidak ada kandidat — kecocokan lama dilepas';
                $rel = $db->prepare("UPDATE paylist_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_payment = NULL, apply_note = ? WHERE id = ? AND applied_at IS NULL AND match_status = 'matched' AND matched_id_payment <=> ? AND BINARY matched_id_pelanggan <=> BINARY ? AND apply_note <=> ? AND " . paylist_fd_protected_note_sql());
                $rel->bind_param('siiss', $relNote, $logId, $snapMpfRel, $snapMidRel, $snapNoteRel);
            }
            $rel->execute();
            $rel->close();
        }
        // Stempel audit setiap percobaan re-match, apa pun hasilnya.
        // apply_note TIDAK disentuh di sini — catatan hasil matcher
        // (ambiguous / loser) sudah ditulis paylist_match_notification.
        $st = $db->prepare("UPDATE paylist_log SET rematch_count = rematch_count + 1, last_rematch_at = NOW(), rematched_by = ? WHERE id = ?");
        $st->bind_param('si', $oleh, $logId);
        $st->execute();
        $st->close();
        c2_fence_check_commit();
        $db->commit();
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $e2) { /* abaikan */ }
        $out['note'] = 'gagal: ' . $e->getMessage();
        return $out;
    }

    $out['after'] = $after;
    $out['candidates'] = (int)($match['candidates'] ?? 0);
    if (isset($match['id_pelanggan'])) { $out['id_pelanggan'] = $match['id_pelanggan']; }
    if (isset($match['payment'])) { $out['payment'] = $match['payment']; }
    if ($after === 'matched' && !empty($match['transitioned'])) {
        // Pelunasan lewat fungsi yang sama dengan jalur notify, SESUDAH
        // commit (fungsi itu membuka transaksinya sendiri). Klaim atomik
        // di dalamnya mengakui paling banyak satu efek bisnis; bila kalah
        // lomba dengan jalur lain, baris tetap matched + belum diterapkan
        // (terlihat operator, tidak pernah hilang diam-diam).
        try {
            require_once __DIR__ . '/paylist_apply.php';
            $applyRes = paylist_apply_payment($db, $logId);
            $out['applied'] = !empty($applyRes['applied']);
            if ($out['applied']) {
                $out['note'] = 'cocok + dilunasi';
            } else {
                $langkah = isset($applyRes['steps']) && is_array($applyRes['steps']) ? implode('; ', $applyRes['steps']) : '';
                $out['note'] = 'cocok, pelunasan dilewati: ' . mb_substr($langkah, 0, 200);
            }
        } catch (Throwable $e) {
            $out['note'] = 'cocok, pelunasan error: ' . $e->getMessage();
        }
    } elseif ($after === 'matched') {
        // Audit31-fix2: `transitioned=false` TIDAK selalu berarti kalah
        // oleh aktor lain. UPDATE transisi matcher menulis nilai yang
        // sama persis bila baris SUDAH `matched` ke payment yang sama
        // (loser konkuren C3) -> affected_rows = 0 walau tidak ada aktor
        // lain yang menang. Karena itu baca ulang state terbaru: bila
        // baris masih `matched` ke payment yang sama, belum diterapkan,
        // dan payment itu masih UNPAID, coba pelunasan SEKALI lewat
        // jalur apply yang sama (klaim atomik payment status<>'PAID' +
        // klaim receipt_ref + update relatif + fence di dalam transaksi
        // apply sendiri). Bila klaim kalah di dalam apply, apply gagal
        // fail-closed dan baris tetap matched + belum diterapkan. Bila
        // baca-ulang menunjukkan payment lain atau payment sudah PAID,
        // itu kekalahan sungguhan — berhenti seperti sebelumnya.
        $ditangani = false;
        try {
            $chk = $db->prepare("SELECT match_status, matched_id_payment, applied_at FROM paylist_log WHERE id = ?");
            $chk->bind_param('i', $logId);
            $chk->execute();
            $seg = $chk->get_result()->fetch_assoc();
            $chk->close();
            $payIdSeg = isset($match['payment']) ? (int)$match['payment'] : 0;
            $targetSama = $seg && $seg['match_status'] === 'matched' && $seg['applied_at'] === null
                && (int)$seg['matched_id_payment'] === $payIdSeg && $payIdSeg > 0;
            if ($targetSama) {
                $chkP = $db->prepare("SELECT status FROM payment WHERE id = ?");
                $chkP->bind_param('i', $payIdSeg);
                $chkP->execute();
                $paySeg = $chkP->get_result()->fetch_assoc();
                $chkP->close();
                if ($paySeg && in_array($paySeg['status'], ['UNPAID','PENDING','EXPIRED'], true)) {
                    require_once __DIR__ . '/paylist_apply.php';
                    $applyRes = paylist_apply_payment($db, $logId);
                    $out['applied'] = !empty($applyRes['applied']);
                    if ($out['applied']) {
                        $out['note'] = 'cocok (sudah matched ke tagihan yang sama) + dilunasi';
                    } else {
                        $out['note'] = 'cocok (sudah matched ke tagihan yang sama), pelunasan dilewati: ' . mb_substr((string)($applyRes['note'] ?? ''), 0, 200);
                    }
                    $ditangani = true;
                }
            }
        } catch (Throwable $e) {
            // Baca-ulang gagal = tidak ada retry; perlakukan sebagai kalah.
        }
        if (!$ditangani) {
            $out['note'] = 'transisi kalah oleh aktor lain — baca ulang, berhenti';
        }
    } elseif ($after === 'ambiguous') {
        $out['note'] = 're-match: ' . (int)$match['candidates'] . ' kandidat (ambiguous)';
    } else {
        $out['note'] = 'tetap logged — tidak ada kandidat yang cocok';
    }
    // C3 bentuk A: bila pelunasan gagal karena kalah klaim (proforma sudah
    // PAID oleh notifikasi lain), tandai kekalahan di baris ini sebelum
    // baca ulang — agar respons memuat catatan loser yang segar.
    if ($after === 'matched' && !$out['applied']) {
        try { paylist_maybe_mark_loser($db, $logId); } catch (Throwable $e) { /* best-effort */ }
    }
    // Baca ulang keadaan akhir baris untuk tampilan admin.
    try {
        $sel2 = $db->prepare("SELECT match_status, applied_at, apply_note, rematch_count, last_rematch_at, rematched_by FROM paylist_log WHERE id = ?");
        $sel2->bind_param('i', $logId);
        $sel2->execute();
        $akhir = $sel2->get_result()->fetch_assoc();
        $sel2->close();
        if ($akhir) {
            $out['after'] = $akhir['match_status'];
            $out['applied_at'] = $akhir['applied_at'];
            $out['apply_note'] = $akhir['apply_note'];
            $out['rematch_count'] = (int)$akhir['rematch_count'];
            $out['last_rematch_at'] = $akhir['last_rematch_at'];
            $out['rematched_by'] = $akhir['rematched_by'];
        }
    } catch (Throwable $e) { /* baca ulang gagal tidak membatalkan hasil */ }
    $out['ok'] = true;
    return $out;
}

// Audit55 (keputusan owner 14 Des 2026): duplikat dedupe_key atas
// baris `logged` menjalankan re-match, bukan ditelan. Insiden
// Sutarjo: notifikasi QRIS tercatat `logged` saat payment PENDING
// (matcher lama hanya UNPAID), payment berlanjut EXPIRED, dan pindai
// ulang notifikasi yang sama gugur di INSERT dedupe sehingga tidak
// pernah dicocokkan lagi. Sekarang pindai ulang itu sendiri yang
// memicu paylist_rematch_log (kunci baris log FOR UPDATE + matcher
// bersama + stempel audit rematched_by='dedupe-duplicate' + apply
// klaim atomik) — semua penjaga matcher (repost/spent/D20/A37/
// ledger manual/ambigu) tetap berlaku, tidak ada jalur uang baru.
// Aturan:
//  - hanya type=payment dan nominal kiriman sama persis dengan
//    nominal tersimpan; nominal beda/kosong = bukan pindai ulang
//    yang sama, kembalikan status tersimpan tanpa re-match;
//  - `logged` belum diterapkan + bukan spent -> re-match;
//  - `matched` belum diterapkan -> re-match juga (retry pelunasan
//    sekali lewat klaim atomik; kalah klaim = loser C3 dilepas
//    matcher, tidak pernah kredit kedua);
//  - `matched` sudah diterapkan -> idempoten murni: kembalikan
//    ikatan tersimpan tanpa stempel/apply/kredit kedua;
//  - `ambiguous`/`logged` spent -> kembalikan status tersimpan
//    (keputusan operator, bukan auto-settle dari pindai ulang).
// Mengembalikan array match bentuk notify.php, atau null bila
// dedupe_key tidak ditemukan.
function paylist_duplicate_notification(mysqli $db, $dedupeKey, $amount, $type = 'payment', $payload = null) {
    // Audit84 C2: ack duplikat hanya atas payload persis +
    // keputusan tersimpan valid persis / rekonstruksi CAS persis.
    // Payload beda (termasuk nominal null-vs-0/beda, judul/teks/
    // device/pkg/notif_time/type beda) bukan replay bersih:
    // durable=false -> notify 500 park rute sama, tidak forward.
    // Route-hold tanpa nominal yang sama persis ack ambiguous
    // stabil. Baris terikat tidak pernah di-rebind/dilepas matcher
    // duplikat. Keadaan tak dikenal/rusak/tuple tidak persis =
    // durable=false. Percobaan baca ulang terbatas menutup lomba
    // transisi konkuren (karantina/release) tanpa ack basi.
    $unknown = ['status' => 'ambiguous', 'quarantined' => true,
        'durable' => false, 'candidates' => 0];
    if (!is_array($payload)) {
        $payload = ['type' => (string)$type, 'amount' => $amount];
        // Tanpa payload lengkap identitas replay tidak terbukti.
        return $unknown;
    }
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        try {
            $sel = $db->prepare("SELECT id, device, source_pkg, amount, raw_title, raw_text, notif_time, match_status, matched_id_pelanggan, matched_id_payment, applied_at, spent_of_log_id, apply_note, payload_json FROM paylist_log WHERE dedupe_key = ?");
            if ($sel === false) return $unknown;
            $dedupeKeyStr = (string)$dedupeKey;
            $sel->bind_param('s', $dedupeKeyStr);
            if (!$sel->execute()) { $sel->close(); return $unknown; }
            $row = $sel->get_result()->fetch_assoc();
            $sel->close();
        } catch (Throwable $e) {
            return $unknown;
        }
        if (!$row) return $unknown;
        [$exactOk] = paylist_duplicate_payload_exact($row, $payload);
        if (!$exactOk) return $unknown;
        // Audit85: duplikat persis hold tertutup handoff =
        // ack ambiguous durabel, nol matcher/kredit/forward.
        if ((string)$type === 'payment'
            && paylist_fd_is_handoff_closed_note($row['apply_note'] ?? '')
            && (string)$row['match_status'] === 'ambiguous'
            && $row['applied_at'] === null
            && $row['matched_id_payment'] === null
            && $row['matched_id_pelanggan'] === null) {
            return ['status' => 'ambiguous', 'candidates' => 0,
                'quarantined' => true, 'handoff_closed' => true,
                'durable' => true, 'rematch' => true];
        }
        // Audit87: duplikat persis origin pending = ack
        // ambiguous durabel, nol matcher/rebind/forward.
        if ((string)$type === 'payment'
            && paylist_fd_is_origin_pending_note($row['apply_note'] ?? '')
            && $row['applied_at'] === null
            && paylist_fd_origin_pending_hash($row['apply_note'] ?? '') !== null) {
            return ['status' => 'ambiguous', 'candidates' => 0,
                'quarantined' => true, 'origin_pending' => true,
                'durable' => true, 'rematch' => true,
                'payment' => $row['matched_id_payment'] !== null
                    ? (int)$row['matched_id_payment'] : null];
        }
        if ((string)$type !== 'payment') {
            if ((string)$row['match_status'] === 'logged'
                && $row['applied_at'] === null
                && $row['matched_id_payment'] === null
                && $row['matched_id_pelanggan'] === null
                && empty($row['spent_of_log_id'])
                && ($row['amount'] === null || (int)$row['amount'] <= 0)) {
                return ['status' => 'logged', 'durable' => true, 'candidates' => 0];
            }
            return $unknown;
        }
        try {
            $decision = paylist_duplicate_decision($db, $row);
        } catch (Throwable $e) {
            return $unknown;
        }
        if (!empty($decision['valid']) && ($decision['action'] ?? '') === 'ack') {
            $match = ['status' => (string)$decision['status'],
                'candidates' => (int)$decision['candidates'],
                'durable' => true, 'rematch' => true];
            if ($match['status'] === 'ambiguous') $match['quarantined'] = true;
            if (!empty($decision['route_hold'])) $match['route_hold'] = true;
            if (($decision['payment'] ?? null) !== null) {
                $match['payment'] = (int)$decision['payment'];
                if ($match['status'] === 'matched') {
                    $match['id_pelanggan'] = (string)($row['matched_id_pelanggan'] ?? ''); // Audit100: target STRING persis (nol depan topup)
                    $match['apply'] = 'ok';
                }
            }
            return $match;
        }
        if (($decision['action'] ?? '') !== 'matcher') {
            if ($attempt < 3) { usleep(50000 * $attempt); continue; }
            return $unknown;
        }
        // Tak terikat logged/ambiguous bernominal: nilai ulang
        // matcher (kandidat lahir, route-hold, ambigu, tahan
        // spent/dugaan/ledger) lalu validasi bentuk akhir persis.
        try {
            $mres = paylist_match_notification($db, (int)$row['id']);
        } catch (Throwable $e) {
            if ($attempt < 3) { usleep(50000 * $attempt); continue; }
            return $unknown;
        }
        if (!is_array($mres) || empty($mres['durable'])) {
            if ($attempt < 3) { usleep(50000 * $attempt); continue; }
            return $unknown;
        }
        try {
            $sel = $db->prepare("SELECT id, device, source_pkg, amount, raw_title, raw_text, notif_time, match_status, matched_id_pelanggan, matched_id_payment, applied_at, spent_of_log_id, apply_note, payload_json FROM paylist_log WHERE id = ?");
            $lid = (int)$row['id'];
            $sel->bind_param('i', $lid);
            $sel->execute();
            $fresh = $sel->get_result()->fetch_assoc();
            $sel->close();
            if (!$fresh) return $unknown;
            [$exactOk2] = paylist_duplicate_payload_exact($fresh, $payload);
            if (!$exactOk2) return $unknown;
            $final = paylist_duplicate_decision($db, $fresh);
            if (($final['action'] ?? '') === 'matcher') {
                $unboundExact = paylist_duplicate_unbound_exact($fresh);
                if ($unboundExact !== null) $final = $unboundExact;
            }
        } catch (Throwable $e) {
            return $unknown;
        }
        if (empty($final['valid']) || ($final['action'] ?? '') !== 'ack'
            || (string)$final['status'] === 'logged') {
            if ($attempt < 3) { usleep(50000 * $attempt); continue; }
            return $unknown;
        }
        try {
            $stDup = $db->prepare("UPDATE paylist_log SET rematch_count = rematch_count + 1, last_rematch_at = NOW(), rematched_by = 'dedupe-duplicate-audit84' WHERE id = ? AND applied_at IS NULL");
            $lidDup = (int)$row['id'];
            $stDup->bind_param('i', $lidDup);
            $stDup->execute();
            $stDup->close();
        } catch (Throwable $e) { /* stempel audit best-effort; keputusan durabel yang menentukan */ }
        $match = ['status' => (string)$final['status'], 'rematch' => true,
            'candidates' => (int)$final['candidates'], 'durable' => true];
        if ($match['status'] === 'ambiguous') $match['quarantined'] = true;
        if (!empty($final['route_hold'])) $match['route_hold'] = true;
        if (($final['payment'] ?? null) !== null) $match['payment'] = (int)$final['payment'];
        return $match;
    }
    return $unknown;
}

// Resolve tertaut untuk baris bertanda spent (§13.13 butir 6, keputusan
// owner 1 Des 2026). Satu-satunya jalan melunasi baris yang struknya
// tertahan penjaga repost: operator menunjuk proforma tujuannya dan
// WAJIB menyertakan referensi bukti independen (id transaksi
// merchant/bank). Berbeda dari re-match biasa:
//  - hanya untuk baris spent_of_log_id NOT NULL + belum diterapkan;
//    baris lain diarahkan ke re-match biasa;
//  - nominal log harus sama persis dengan nominal harapan proforma
//    tujuan (rumus matcher yang sama) dan proforma harus UNPAID;
//  - transisi + stempel audit (rematch_count, last_rematch_at,
//    rematched_by) ditulis di dalam transaksi berkunci FOR UPDATE;
//  - pelunasan lewat paylist_apply_payment yang sama (klaim atomik) —
//    tidak ada jalur tulis uang baru, jadi gerbang anti-ganda apply
//    tetap satu-satunya;
//  - referensi bukti masuk ke apply_note akhir (apply menimpa
//    apply_note dengan catatan 'ok: ...', jadi catatan akhir disusun
//    ulang memuat bukti + catatan apply);
//  - idempoten: baris yang sudah diterapkan (termasuk hasil resolve
//    sebelumnya) ditolak di pemeriksaan applied_at, tanpa stempel
//    baru dan tanpa efek uang. Percobaan yang kalah di apply tetap
//    tercatat sebagai percobaan (pola audit re-match yang sama).
// --- Ikatan referensi bukti (port dari deV2; audit 7301206809 P1-4) ---
// Bukti operator untuk resolve/force-match dinormalisasi menjadi
// kunci kanonik dan diikat di tabel paylist_evidence_bindings dengan
// kunci utama = kunci itu: satu referensi hanya boleh melunasi satu
// log/tagihan, lintas kedua jalur. Binding ditulis di dalam
// transaksi transisi log yang sama, jadi ikatan dan transisi atomik.
// Cakupan keunikan = satu instalasi billing (satu akun merchant).
// Provenans provider v2 — Opsi A (keputusan owner 4 Des 2026,
// menjawab audit 7382124103 yang menolak inferensi dari teks):
// teks bukti saja TIDAK PERNAH mengkanonikkan. Kanonisasi hanya
// bila operator MEMILIH provider secara eksplisit (parameter
// provider dari UI) dan provider itu punya skema referensi —
// hari ini hanya ShopeePay ('shopee:<digit>'). Bukti dengan
// >= 2 deretan >= 12 digit yang berbeda selalu ambigu dan
// ditolak. Tanpa pilihan provider, bukti terikat non-kanonis
// (normalisasi strip, tanpa klaim struk); pilihan provider
// tercatat di catatan penerapan.
function paylist_evidence_runs($buktiRef) {
    preg_match_all('/\d{12,}/', (string)$buktiRef, $mm);
    return array_values(array_unique($mm[0]));
}

function paylist_evidence_ambiguous($buktiRef) {
    return count(paylist_evidence_runs($buktiRef)) >= 2;
}

function paylist_evidence_provider_ok($provider) {
    return in_array((string)$provider, ['shopeepay', 'gopay', 'lainnya'], true);
}

function paylist_evidence_account() {
    return 'warganet';
}

// Watch permanen digit bukti (provenans A+): digit yang pernah
// dilunasi manual dengan provider non-ShopeePay dicatat tanpa
// masa berlaku; jalur otomatis menahan struk berdigit sama
// sebagai dugaan bayar ganda. Jendela sidik 72 jam tidak lagi
// memikul keamanan lintas-jalur untuk struk bereferensi.
function paylist_evidence_watch_add(mysqli $db, $digits, $provider, $logId, $targetId) {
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
    // INSERT polos (bukan IGNORE): PK (digits, account) adalah
    // jangkar serialisasi lintas jalur (audit 7416938417).
    // Kembali: [true, null] tertanam (atau sudah milik log ini);
    // [false, barisPemilik] digit dipegang log lain.
    $ins = $db->prepare("INSERT INTO paylist_evidence_watch (digits, account, provider, log_id, target_id) VALUES (?, ?, ?, ?, ?)");
    $acc = paylist_evidence_account();
    $ins->bind_param('sssii', $digits, $acc, $provider, $logId, $targetId);
    $ok = false; $errno = 0;
    try {
        $ok = $ins->execute();
        if (!$ok) $errno = (int)$ins->errno;
    } catch (Throwable $e) {
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
        else throw $e;
    }
    $ins->close();
    if ($ok) return [true, null];
    if ($errno === 1062) {
        $owner = paylist_evidence_watch_find($db, $digits);
        if ($owner && (int)$owner['log_id'] === (int)$logId) return [true, null];
        return [false, $owner];
    }
    return [false, null];
}

// Audit102-R1: fallback view hash HANYA bila tabel mentah
// ditolak izin (principal notify). Kegagalan DB lain
// (tabel/view absen, koneksi putus, skema drift) bukan
// "tidak terbaca karena izin" dan tidak boleh ditutupi
// fallback yang kebetulan berhasil lewat DEFINER --
// lempar fail-closed dengan errno agar park 500 bisa
// dibedakan dari keadaan terverifikasi/absen.
function paylist_db_permission_denied_errno($errno) {
    return in_array((int)$errno, [1044, 1142, 1143, 1227, 1370], true);
}
function paylist_db_error_errno(mysqli $db, $stmt = null, $e = null) {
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
function paylist_evidence_watch_find(mysqli $db, $digits) {
    $acc = paylist_evidence_account();
    $rawErrno = 0;
    try {
        $sel = $db->prepare("SELECT digits, account, provider, log_id, target_id FROM paylist_evidence_watch WHERE digits = ? AND account = ? LIMIT 1");
        if ($sel !== false) {
            $sel->bind_param('ss', $digits, $acc);
            if ($sel->execute()) {
                $row = $sel->get_result()->fetch_assoc();
                $sel->close();
                return $row ?: null;
            }
            $rawErrno = paylist_db_error_errno($db, $sel);
            $sel->close();
        } else {
            $rawErrno = paylist_db_error_errno($db);
        }
    } catch (Throwable $e) {
        $rawErrno = paylist_db_error_errno($db, null, $e);
    }
    if (!paylist_db_permission_denied_errno($rawErrno)) {
        throw new RuntimeException('watch mentah tidak terbaca bukan penolakan izin (errno ' . $rawErrno . ') -- fail-closed, tanpa fallback view (audit102-R1)');
    }
    // Audit101-A principal notify: digits mentah tidak
    // ter-grant; baca status via view proyeksi hash.
    // View absen/gagal = exception fail-closed (bukan
    // "tidak ada watch").
    $sel = $db->prepare("SELECT account, provider, log_id, target_id FROM paylist_notify_watch_status WHERE digits_sha256 = ? AND account = ? LIMIT 1");
    if ($sel === false) throw new RuntimeException('watch status tidak dapat disiapkan — fail-closed');
    $dh = hash('sha256', (string)$digits);
    $sel->bind_param('ss', $dh, $acc);
    if (!$sel->execute()) { $sel->close(); throw new RuntimeException('watch status tidak terbaca — fail-closed'); }
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$row) return null;
    $row['digits'] = null;
    return $row;
}

function paylist_evidence_fragmented($buktiRef) {
    // K3 diperluas (audit 7427573597): urutan kelompok digit
    // (panjang berapa pun) yang hanya dipisahkan pemisah
    // [spasi/tab/titik/strip/miring/koma] beruntun, tanpa huruf
    // di antaranya; total >= 12 digit dan tidak ada kelompok
    // >= 12 (kelompok sebesar itu = deretan utuh, bukan
    // terpencar) = referensi ditulis terpencar.
    if (!preg_match_all('/\d+(?:[\s.,\/-]+\d+)+/', (string)$buktiRef, $mm)) return null;
    foreach ($mm[0] as $seq) {
        preg_match_all('/\d+/', $seq, $gm);
        $skip = false;
        foreach ($gm[0] as $g) {
            if (strlen($g) >= 12) { $skip = true; break; }
        }
        if ($skip) continue;
        $digits = preg_replace('/\D/', '', $seq);
        if (strlen($digits) >= 12) return $digits;
    }
    return null;
}

function paylist_evidence_key($buktiRef, $provider = '') {
    // Kanonisasi (audit 7324097013 + provenans v2 Opsi A): kunci
    // kanonis 'shopee:<digit>' — bentuk yang sama dengan
    // receipt_ref jalur otomatis — hanya lahir dari pilihan
    // provider eksplisit 'shopeepay' atas bukti berderetan
    // tunggal. Pilihan lain / tanpa pilihan -> normalisasi
    // strip (ikatan non-kanonis, tanpa klaim struk).
    // >= 2 deretan berbeda -> '' (ambigu; ditolak penjaga).
    $runs = paylist_evidence_runs($buktiRef);
    if (paylist_evidence_fragmented($buktiRef) !== null) {
        return ''; // K3: digit terpencar = ambigu, ditolak
    }
    if (count($runs) >= 2) {
        return '';
    }
    if (count($runs) === 1 && $provider === 'shopeepay') {
        return 'shopee:' . $runs[0];
    }
    $k = mb_strtolower(trim((string)$buktiRef));
    $k = preg_replace('/[^a-z0-9]+/', '', (string)$k);
    return $k === null ? '' : $k;
}

// Mengembalikan [bool $ok, string $note]. ok=true bila binding baru
// dibuat ATAU sudah terikat ke log+target yang sama (idempoten:
// retry operator / pemulihan crash sesudah binding, sebelum apply).
// ok=false bila kunci sudah terikat ke log lain. Kegagalan duplikat
// diperiksa lewat nilai balik execute() + errno, bukan hanya
// exception (mysqli bisa berjalan dalam mode senyap).
// Ekuivalensi kanonik bukti <-> struk (audit 7324097013): bila
// kunci bukti adalah referensi provider kanonik (bentuk yang sama
// dengan receipt_ref jalur otomatis), referensi itu WAJIB ikut
// diklaim di tabel klaim struk, di dalam transaksi pemanggil yang
// sama. Tanpa ini kedua ruang kunci tidak pernah berpotongan:
// struk yang sama dapat melunasi sekali lewat notifikasi otomatis
// dan sekali lagi lewat bukti operator. Klaim milik log lain ->
// ikatan ditolak; rollback pemanggil melepaskan ikatan + klaim
// bersama-sama.
function paylist__bind_claim_provider(mysqli $db, $key, $logId) {
    if (strpos((string)$key, 'shopee:') !== 0) {
        return [true, ''];
    }
    [$ok, $err] = paylist_claim_receipt_ref($db, $key, $logId);
    if (!$ok) {
        return [false, (string)$err];
    }
    return [true, ''];
}


// =====================================================================
// Audit84 C1-C3 (re-audit 7809491760): no-rebind semua jalur release,
// ack duplikat durabel persis, tuple release atomik + ledger race.
// SEMUA jalur release QRIS (web resolve/force-match/manual-release +
// CLI containment) memakai SATU transisi reservasi bersama
// paylist_release_reserve_common(): ikatan karantina kosong-atau-
// persis (no-rebind/no-unbind), aktor bernama, provider eksplisit,
// bukti ternormalisasi unik, paid_at Asia/Jakarta tidak di masa
// depan (tanpa toleransi +300 dtk), invoice+target+nominal persis,
// already-paid hold. Ikatan bukti + ikatan pelepasan + tuple durabel
// + transisi log commit SATU transaksi; konsumsi ikatan + tuple
// settled + pemasukan + applied_at commit atomik di transaksi apply
// (catatan tuple dipertahankan persis, tanpa restorasi pasca-commit).
//
// Tuple durabel tanpa DDL baru: struktur operasi yang sudah ada
// paylist_manual_operations (PK operation_key_hash, actor/payment/
// pelanggan/amount/state/idtrx + result_json text) dipakai dengan
// kunci domain-terpisah hash('paylist-release84' + account + log_id)
// dan penanda kind='paylist-release84' di result_json. Tuple JSON
// memuat log/payment/target/nominal/aktor/provider/bukti/paid_at/
// zona/action/kandidat/snapshot ledger + tuple_sha256; validasi
// menyilangkan tuple itu dengan paylist_manual_releases,
// paylist_evidence_bindings, baris log (ikatan+status+catatan
// persis), baris payment, dan bukti settlement. Tuple hilang/rusak/
// legacy tanpa tuple = fail-closed rekonsiliasi eksplisit, bukan
// sukses implisit. Pilihan provider tetap atestasi operator atas
// bukti independen; kode tidak mengklaim verifikasi API provider.
// =====================================================================
function paylist_release_provider_norm($provider) {
    return strtolower(trim((string)$provider));
}
function paylist_release_paid_at_ok($paidAt) {
    $paidAt = trim((string)$paidAt);
    $tz = new DateTimeZone('Asia/Jakarta');
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $paidAt, $tz);
    if ($dt === false || $dt->format('Y-m-d H:i:s') !== $paidAt) return false;
    $ts = $dt->getTimestamp();
    $floor = (new DateTimeImmutable('2020-01-01 00:00:00', $tz))->getTimestamp();
    return $ts >= $floor && $ts <= time();
}
// Mengembalikan [providerNorm, evidenceKey, errorNote|null].
function paylist_release_validate_input($oleh, $buktiRef, $provider, $paidAt) {
    $provider = paylist_release_provider_norm($provider);
    if (trim((string)$oleh) === '') {
        return [$provider, '', 'aktor pelepasan wajib bernama — ditolak (audit83 B1/audit84 C3)'];
    }
    if (!paylist_evidence_provider_ok($provider)) {
        return [$provider, '', 'provider bukti wajib dipilih eksplisit (shopeepay/gopay/lainnya) — ditolak (audit83 B1/audit84 C3)'];
    }
    $buktiRef = trim((string)$buktiRef);
    if ($buktiRef === '') {
        return [$provider, '', 'referensi bukti wajib diisi — ditolak (audit83 B1/audit84 C3)'];
    }
    if (paylist_evidence_fragmented($buktiRef) !== null) {
        return [$provider, '', 'digit bukti terpencar — tulis ulang sebagai satu deretan utuh — ditolak (audit83 B1/audit84 C3)'];
    }
    $key = paylist_evidence_key($buktiRef, $provider);
    if ($key === '' || strlen($key) < 6 || strlen($key) > 191) {
        return [$provider, '', paylist_evidence_ambiguous($buktiRef)
            ? 'referensi bukti memuat lebih dari satu nomor panjang berbeda — ambigu — ditolak (audit83 B1/audit84 C3)'
            : 'referensi bukti tidak punya bentuk ternormalisasi valid (6-191 karakter) — ditolak (audit83 B1/audit84 C3)'];
    }
    if (!paylist_release_paid_at_ok($paidAt)) {
        return [$provider, '', 'waktu bayar bukti (paid_at) wajib format Y-m-d H:i:s zona Asia/Jakarta dan tidak di masa depan — ditolak (audit84 C3)'];
    }
    return [$provider, $key, null];
}
function paylist_release_tuple_canonical(array $t) {
    $cands = array_values(array_unique(array_map('intval', (array)($t['candidates'] ?? []))));
    sort($cands);
    $snap = array_values(array_unique(array_map('intval', (array)($t['ledger_snapshot_ids'] ?? []))));
    sort($snap);
    return [
        'v' => 84,
        'log_id' => (int)($t['log_id'] ?? 0),
        'payment_id' => (int)($t['payment_id'] ?? 0),
        'target' => (string)($t['target'] ?? ''),
        'amount' => (int)($t['amount'] ?? 0),
        'actor' => (string)($t['actor'] ?? ''),
        'provider' => (string)($t['provider'] ?? ''),
        'evidence_key' => (string)($t['evidence_key'] ?? ''),
        'evidence_sha256' => hash('sha256', (string)($t['evidence_key'] ?? '')),
        'paid_at' => trim((string)($t['paid_at'] ?? '')),
        'paid_at_tz' => 'Asia/Jakarta',
        'action' => (string)($t['action'] ?? ''),
        'candidates' => $cands,
        'ledger_snapshot_ids' => $snap,
    ];
}
function paylist_release_tuple_hash(array $t) {
    return hash('sha256', json_encode(paylist_release_tuple_canonical($t), JSON_UNESCAPED_SLASHES));
}
function paylist_release_tuple_note_from(array $t) {
    $t = paylist_release_tuple_canonical($t);
    $note = 'release84 ' . $t['action'] . ': paid_at=' . $t['paid_at']
        . '; provider=' . $t['provider']
        . '; payment=' . $t['payment_id']
        . '; amount=' . $t['amount']
        . '; target=' . mb_substr($t['target'], 0, 32)
        . '; aktor=' . mb_substr($t['actor'], 0, 32)
        . '; bukti_sha256=' . $t['evidence_sha256']
        . '; tuple_sha256=' . substr(paylist_release_tuple_hash($t), 0, 32);
    return mb_substr($note, 0, 255);
}
function paylist_release_tuple_note($action, $oleh, $provider, $evidenceKey, $paidAt, $paymentId, $amount, $targetId, $logId = 0, $candidates = [], $snapshotIds = []) {
    return paylist_release_tuple_note_from([
        'log_id' => (int)$logId, 'payment_id' => (int)$paymentId,
        'target' => (string)$targetId, 'amount' => (int)$amount,
        'actor' => mb_substr(trim((string)$oleh), 0, 64),
        'provider' => (string)$provider, 'evidence_key' => (string)$evidenceKey,
        'paid_at' => trim((string)$paidAt), 'action' => (string)$action,
        'candidates' => (array)$candidates, 'ledger_snapshot_ids' => (array)$snapshotIds,
    ]);
}
function paylist_release_tuple_operation_key($logId) {
    return hash('sha256', "paylist-release84\0" . paylist_evidence_account() . "\0" . (int)$logId);
}
function paylist_release_tuple_op_row(mysqli $db, $logId, $lock = false) {
    $key = paylist_release_tuple_operation_key($logId);
    $sel = $db->prepare("SELECT account, operation_key_hash, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount FROM paylist_manual_operations WHERE operation_key_hash = ? LIMIT 1" . ($lock ? " FOR UPDATE" : ""));
    if ($sel === false) throw new RuntimeException('tuple release84: tabel operasi tidak dapat disiapkan — fail-closed');
    $sel->bind_param('s', $key);
    if (!$sel->execute()) { $sel->close(); throw new RuntimeException('tuple release84: baca operasi gagal — fail-closed'); }
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}
function paylist_evidence_binding_row(mysqli $db, $evidenceKey) {
    $sel = $db->prepare("SELECT evidence_key, log_id, target_id, action, bound_by FROM paylist_evidence_bindings WHERE evidence_key = ? LIMIT 1");
    if ($sel === false) throw new RuntimeException('ikatan bukti tidak dapat disiapkan — fail-closed');
    $k = (string)$evidenceKey;
    $sel->bind_param('s', $k);
    if (!$sel->execute()) { $sel->close(); throw new RuntimeException('baca ikatan bukti gagal — fail-closed'); }
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}
function paylist_evidence_bindings_for_log(mysqli $db, $logId) {
    $sel = $db->prepare("SELECT evidence_key, log_id, target_id, action, bound_by FROM paylist_evidence_bindings WHERE log_id = ? ORDER BY evidence_key");
    if ($sel === false) throw new RuntimeException('ikatan bukti log tidak dapat disiapkan — fail-closed');
    $lid = (int)$logId;
    $sel->bind_param('i', $lid);
    if (!$sel->execute()) { $sel->close(); throw new RuntimeException('baca ikatan bukti log gagal — fail-closed'); }
    $res = $sel->get_result(); $rows = [];
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    $sel->close();
    return $rows;
}
function paylist_release_no_rebind_error(array $log, $paymentId, $target) {
    $mpf = $log['matched_id_payment'] ?? null;
    $mid = $log['matched_id_pelanggan'] ?? null;
    if (($mpf === null) !== ($mid === null)) {
        return 'ikatan karantina log ini parsial/rusak (payment/pelanggan tidak sepasang) — pelepasan ditolak fail-closed, rekonsiliasi eksplisit (audit84 C1)';
    }
    if ($mpf !== null && ((int)$mpf !== (int)$paymentId || (string)$mid !== (string)$target)) {
        return 'log sudah terikat karantina ke payment ' . (int)$mpf
            . ' pelanggan ' . (string)$mid
            . ' — pelepasan ke payment/pelanggan lain ditolak (no rebind, audit84 C1)';
    }
    return null;
}
// Audit84 C3 already-paid/ledger race. Snapshot = semua baris
// pemasukan non-QRIS pelanggan ini yang mungkin terkait invoice
// (layanan sama, atau tagihan = dasar/nominal harapan, atau idtrx
// target) pada saat reservasi; id snapshot masuk tuple. Hold
// pra-ada: kredit manual/ledger non-QRIS layanan sama (termasuk
// split/parsial dan nominal lain) tercatat sejak/sesudah invoice
// lahir dan TIDAK ter-join invoice LAIN yang sungguh PAID.
// Ter-join invoice lain UNPAID/PENDING/EXPIRED tetap hold (kredit
// tercatat tetapi invoice itu masih eligible = pola Dudin);
// ter-join invoice lain PAID bukan hold ini (pembayaran invoice
// lain yang sudah tertutup). Di apply, baris ledger terkait yang
// id-nya TIDAK ada di snapshot reservasi = kredit manual baru
// sesudah reservasi (termasuk injeksi langsung/manual_in) ->
// hold nol kredit kedua, berapa pun linkage/tanggalnya.
function paylist_release_ledger_rows(mysqli $db, $amount, array $prof) {
    $base = (int)ceil((float)($prof['tagihan'] ?? 0));
    $pel = (string)($prof['id_pelanggan'] ?? '');
    $layanan = (string)($prof['layanan'] ?? '');
    $idtrx = (string)($prof['idtrx'] ?? '');
    $targetId = (int)($prof['id'] ?? 0);
    $amountI = (int)$amount;
    $sql = "SELECT m.id_pembayaran, m.idtrx, m.id_pelanggan, m.layanan, m.tagihan, "
        . "m.tanggal_pembayaran, m.tipe_payment, "
        . "EXISTS(SELECT 1 FROM payment p WHERE p.idtrx = m.idtrx AND p.id <> ? "
        . "AND p.status = 'PAID' AND CAST(p.id_pelanggan AS CHAR) = CAST(m.id_pelanggan AS CHAR)) AS other_paid "
        . "FROM pemasukan m WHERE CAST(m.id_pelanggan AS CHAR) = ? "
        . "AND (m.tipe_payment IS NULL OR m.tipe_payment <> 'qris') "
        . "AND CAST(m.tagihan AS DECIMAL(14,2)) > 0 "
        . "AND (m.layanan = ? OR CAST(m.tagihan AS DECIMAL(14,2)) = ? "
        . "OR CAST(m.tagihan AS DECIMAL(14,2)) = ? OR m.idtrx = ?) "
        . "ORDER BY m.id_pembayaran ASC";
    $sel = $db->prepare($sql);
    if ($sel === false) throw new RuntimeException('pemeriksaan kredit manual (already-paid) gagal disiapkan — pelepasan ditahan fail-closed');
    $sel->bind_param('issiis', $targetId, $pel, $layanan, $base, $amountI, $idtrx);
    if (!$sel->execute()) { $sel->close(); throw new RuntimeException('pemeriksaan kredit manual (already-paid) gagal — pelepasan ditahan fail-closed'); }
    $res = $sel->get_result(); $rows = [];
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    $sel->close();
    return $rows;
}
function paylist_release_already_paid_evaluate(array $rows, $amount, array $prof, $snapshotIds = null) {
    $base = (int)ceil((float)($prof['tagihan'] ?? 0));
    $waktu = trim((string)($prof['waktu'] ?? ''));
    $birthDate = $waktu !== '' ? substr($waktu, 0, 10) : '';
    $snap = null;
    if ($snapshotIds !== null) {
        $snap = [];
        foreach ((array)$snapshotIds as $id) $snap[(int)$id] = true;
    }
    $hold = null;
    foreach ($rows as $row) {
        $tag = (float)$row['tagihan'];
        $isNew = $snap !== null && !isset($snap[(int)$row['id_pembayaran']]);
        if ($isNew) {
            $kind = 'kredit-manual-baru-sesudah-reservasi';
        } else {
            if ($birthDate !== '' && (string)$row['tanggal_pembayaran'] < $birthDate) continue;
            if ((string)($row['idtrx'] ?? '') !== (string)($prof['idtrx'] ?? '')
                && !empty($row['other_paid'])) continue;
            if ((int)round($tag) === (int)$amount) $kind = 'nominal-manual-persis';
            elseif ((int)round($tag) === $base) $kind = 'dasar-manual';
            elseif ($tag < $base) $kind = 'split-manual-parsial';
            else $kind = 'manual-layanan-sama';
        }
        $cand = $row;
        $cand['match_kind'] = $kind;
        if ($hold === null
            || (string)$cand['tanggal_pembayaran'] > (string)$hold['tanggal_pembayaran']
            || ((string)$cand['tanggal_pembayaran'] === (string)$hold['tanggal_pembayaran']
                && (int)$cand['id_pembayaran'] > (int)$hold['id_pembayaran'])) {
            $hold = $cand;
        }
    }
    return $hold;
}
function paylist_release_already_paid_snapshot(mysqli $db, $amount, array $prof) {
    $rows = paylist_release_ledger_rows($db, $amount, $prof);
    $ids = [];
    foreach ($rows as $r) $ids[] = (int)$r['id_pembayaran'];
    sort($ids);
    return [paylist_release_already_paid_evaluate($rows, $amount, $prof, null), $ids, $rows];
}
function paylist_release_already_paid_hold(mysqli $db, $amount, array $prof) {
    [$hold] = paylist_release_already_paid_snapshot($db, $amount, $prof);
    return $hold;
}
function paylist_release_already_paid_recheck(mysqli $db, $amount, array $prof, array $tuple) {
    $rows = paylist_release_ledger_rows($db, $amount, $prof);
    return paylist_release_already_paid_evaluate($rows, $amount, $prof, $tuple['ledger_snapshot_ids'] ?? []);
}
function paylist_release_already_paid_note(array $hold) {
    return 'sudah ada kredit manual ' . (string)($hold['idtrx'] ?? '')
        . ' (' . (string)($hold['tanggal_pembayaran'] ?? '') . ', ' . (string)($hold['match_kind'] ?? 'manual')
        . ') untuk pelanggan+layanan invoice ini yang masih eligible'
        . ' — rekonsiliasi pemasukan manual dulu (tutup invoice tanpa kredit kedua), pelepasan ditolak nol kredit/poin/masa kedua (audit83 B2/audit84 C3)';
}
// Validasi tuple tersimpan menyilang semua catatan durabel.
// $phase: reserved (belum apply) | applying (di transaksi apply,
// ikatan sudah terkonsumsi klaim spent) | applied (settled).
// $presented null = turunkan dari tuple tersimpan (apply/ack);
// selain itu field ekonomi yang disajikan wajib persis tuple.
// Kembali [bool, note, tuple|null, opRow|null]. Gagal apa pun =
// fail-closed; pemanggil tidak mengkredit dan tidak meng-ack bersih.
function paylist_release_tuple_validate(mysqli $db, $logId, $presented = null, $phase = 'reserved', $lockOp = false) {
    $logId = (int)$logId;
    $fail = function ($msg) { return [false, $msg . ' — ditolak fail-closed, nol kredit kedua (audit84 C3)', null, null]; };
    try {
        $op = paylist_release_tuple_op_row($db, $logId, $lockOp);
    } catch (Throwable $e) {
        return $fail('tuple pelepasan tidak terbaca (' . $e->getMessage() . ')');
    }
    if (!$op) return $fail('tuple pelepasan durabel tidak ada untuk log ini (legacy/rusak; rekonsiliasi eksplisit, bukan sukses implisit)');
    $doc = json_decode((string)($op['result_json'] ?? ''), true);
    if (!is_array($doc) || ($doc['kind'] ?? '') !== 'paylist-release84'
        || !is_array($doc['tuple'] ?? null)) {
        return $fail('dokumen tuple pelepasan rusak/tidak dikenal');
    }
    $tuple = paylist_release_tuple_canonical($doc['tuple']);
    if (($doc['tuple_sha256'] ?? '') !== paylist_release_tuple_hash($tuple)) {
        return $fail('hash tuple pelepasan tidak cocok (tuple berubah/rusak)');
    }
    if ($tuple['log_id'] !== $logId || $tuple['payment_id'] <= 0
        || $tuple['target'] === '' || $tuple['amount'] <= 0
        || $tuple['actor'] === '' || !paylist_evidence_provider_ok($tuple['provider'])
        || strlen($tuple['evidence_key']) < 6 || strlen($tuple['evidence_key']) > 191
        || !paylist_release_paid_at_ok($tuple['paid_at'])
        || !in_array($tuple['action'], ['resolve', 'forcematch', 'manual-release', 'containment'], true)) {
        return $fail('field tuple pelepasan tidak lengkap/invalid');
    }
    if (is_array($presented)) {
        // Audit87 takeover: aktor penyaji backup/operator yang
        // terautentikasi otoritas boleh melanjutkan tuple aktor
        // asli; field ekonomi tetap persis, aktor DB tidak diubah.
        $takeover = $GLOBALS['paylist_release_authority_takeover'] ?? null;
        if (is_array($takeover)
            && (int)($takeover['log_id'] ?? 0) === $logId
            && (string)($presented['actor'] ?? '') === (string)($takeover['acting_actor'] ?? '')
            && (string)($takeover['original_actor'] ?? '') === $tuple['actor']) {
            $presented['actor'] = $tuple['actor'];
        }
        foreach (['payment_id', 'amount'] as $k) {
            if (isset($presented[$k]) && (int)$presented[$k] !== (int)$tuple[$k]) {
                return $fail('tuple yang disajikan berbeda pada ' . $k);
            }
        }
        foreach (['target', 'actor', 'provider', 'evidence_key', 'paid_at'] as $k) {
            if (isset($presented[$k]) && (string)$presented[$k] !== (string)$tuple[$k]) {
                return $fail('tuple yang disajikan berbeda pada ' . $k);
            }
        }
    }
    $account = paylist_evidence_account();
    $targetInt = preg_match('/^\d+$/', $tuple['target']) && (float)$tuple['target'] <= 2147483647
        ? (int)$tuple['target'] : 0;
    if ((string)$op['account'] !== $account
        || (string)$op['actor'] !== $tuple['actor']
        || (int)$op['payment_id'] !== $tuple['payment_id']
        || (int)($op['amount'] ?? 0) !== $tuple['amount']
        || (int)$op['id_pelanggan'] !== $targetInt) {
        return $fail('baris operasi tuple tidak persis tuple (akun/aktor/payment/target/nominal)');
    }
    try {
        $rel = paylist_manual_release_row($db, $logId);
        $bind = paylist_evidence_binding_row($db, $tuple['evidence_key']);
    } catch (Throwable $e) {
        return $fail('ikatan pelepasan/bukti tidak terbaca (' . $e->getMessage() . ')');
    }
    if (!$rel || (string)$rel['account'] !== $account
        || (int)$rel['payment_id'] !== $tuple['payment_id']
        || (string)$rel['evidence_key'] !== $tuple['evidence_key']
        || (string)$rel['bound_by'] !== $tuple['actor']
        || (string)$rel['provider'] !== $tuple['provider']
        || (int)$rel['amount'] !== $tuple['amount']
        || (string)$rel['action'] !== $tuple['action']) {
        return $fail('ikatan pelepasan manual tidak persis tuple');
    }
    if (!$bind || (int)$bind['log_id'] !== $logId
        || (int)$bind['target_id'] !== $tuple['payment_id']
        || (string)$bind['bound_by'] !== $tuple['actor']
        || (string)$bind['action'] !== $tuple['action']) {
        return $fail('ikatan bukti tidak persis tuple');
    }
    $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_payment, applied_at, spent_of_log_id, apply_note FROM paylist_log WHERE id = ? LIMIT 1");
    if ($sel === false) return $fail('baris log tuple tidak dapat disiapkan');
    $sel->bind_param('i', $logId);
    if (!$sel->execute()) { $sel->close(); return $fail('baris log tuple tidak terbaca'); }
    $log = $sel->get_result()->fetch_assoc(); $sel->close();
    if (!$log || (int)($log['amount'] ?? 0) !== $tuple['amount']
        || (string)$log['match_status'] !== 'matched'
        || (int)($log['matched_id_payment'] ?? 0) !== $tuple['payment_id']
        || (string)($log['matched_id_pelanggan'] ?? '') !== $tuple['target']
        || (string)($log['apply_note'] ?? '') !== paylist_release_tuple_note_from($tuple)) {
        return $fail('baris log tidak persis tuple (nominal/status/ikatan/catatan)');
    }
    if ($tuple['action'] === 'resolve' && empty($log['spent_of_log_id'])) {
        return $fail('tuple resolve atas baris tidak spent');
    }
    if ($tuple['action'] !== 'resolve' && !empty($log['spent_of_log_id'])) {
        return $fail('tuple non-resolve atas baris spent');
    }
    $sel = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, kode_unik, status, waktu FROM payment WHERE id = ? LIMIT 1");
    if ($sel === false) return $fail('payment tuple tidak dapat disiapkan');
    $pid = $tuple['payment_id'];
    $sel->bind_param('i', $pid);
    if (!$sel->execute()) { $sel->close(); return $fail('payment tuple tidak terbaca'); }
    $pay = $sel->get_result()->fetch_assoc(); $sel->close();
    if (!$pay || (string)$pay['id_pelanggan'] !== $tuple['target']) {
        return $fail('identitas target tuple tidak persis payment');
    }
    if ($pay['kode_unik'] === null
        || paylist_expected_nominal(paylist_base_from_payment_row($pay), (int)$pay['kode_unik']) !== $tuple['amount']) {
        return $fail('nominal tuple tidak persis nominal harapan payment');
    }
    $settlement = is_array($doc['settlement'] ?? null) ? $doc['settlement'] : null;
    if ($phase === 'reserved') {
        if ((string)$op['state'] !== 'bound' || $settlement !== null
            || $rel['consumed_at'] !== null || $log['applied_at'] !== null
            || !in_array((string)$pay['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true)) {
            return $fail('keadaan reservasi tuple tidak persis (state/konsumsi/applied/status payment)');
        }
    } elseif ($phase === 'applying') {
        if ((string)$op['state'] !== 'bound' || $settlement !== null
            || $rel['consumed_at'] === null
            || (string)($rel['idtrx'] ?? '') !== (string)$pay['idtrx']
            || $log['applied_at'] !== null
            || !in_array((string)$pay['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true)) {
            return $fail('keadaan apply tuple tidak persis (state/konsumsi/idtrx/applied/status payment)');
        }
    } elseif ($phase === 'applied') {
        if ((string)$op['state'] !== 'settled' || (int)($op['result_code'] ?? 0) !== 200
            || (string)($op['idtrx'] ?? '') !== (string)$pay['idtrx']
            || !$settlement || (string)($settlement['idtrx'] ?? '') !== (string)$pay['idtrx']
            || $rel['consumed_at'] === null
            || (string)($rel['idtrx'] ?? '') !== (string)$pay['idtrx']
            || $log['applied_at'] === null || (string)$pay['status'] !== 'PAID') {
            return $fail('keadaan settlement tuple tidak persis (state/idtrx/konsumsi/applied/status payment)');
        }
        $isTopup = (string)$pay['layanan'] === 'TopUp-Saldo';
        $sql = $isTopup
            ? "SELECT COUNT(*) AS n FROM pemasukan_hotspot WHERE idtrx = ?"
            : "SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ? AND CAST(id_pelanggan AS CHAR) = ?";
        $sel = $db->prepare($sql);
        if ($sel === false) return $fail('ledger settlement tuple tidak dapat disiapkan');
        $idtrx = (string)$pay['idtrx'];
        if ($isTopup) $sel->bind_param('s', $idtrx);
        else $sel->bind_param('ss', $idtrx, $tuple['target']);
        if (!$sel->execute()) { $sel->close(); return $fail('ledger settlement tuple tidak terbaca'); }
        $n = (int)$sel->get_result()->fetch_assoc()['n']; $sel->close();
        if ($n !== 1) return $fail('ledger settlement tuple tidak tepat satu baris');
    } else {
        return $fail('fase validasi tuple tidak dikenal');
    }
    return [true, '', $tuple, $op];
}

// =====================================================================
// Audit101-A principal notify + Audit102-R1 hash integrity:
// validasi tuple duplikat/ACK TANPA SELECT
// ops/bindings/releases mentah. Bila koneksi dapat membaca
// paylist_manual_operations (operator/writer), validasi
// otoritatif lama paylist_release_tuple_validate yang
// berlaku persis (termasuk hash tuple penuh). Bila ditolak
// izin (principal notify), validasi proyeksi view hash +
// tuple_recomputed_sha256: hash kanonis PENUH dihitung
// ulang di dalam boundary DEFINER SQL (result_json mentah
// tidak pernah keluar ke web; candidates/
// ledger_snapshot_ids/evidence_key ikut ter-hash) dan
// wajib sama persis 64 hex dengan tuple_sha256 tersimpan
// -- mutasi candidates/snapshot saja dengan hash tersimpan
// utuh kini ditolak sama seperti validator lama. Bentuk
// dokumen/tuple/settlement invalid/hilang dihitung NULL
// oleh fungsi DEFINER dan ditolak; settlement juga
// diperiksa bentuknya (null persis saat reservasi, objek
// {idtrx:string} tunggal saat settled). Catatan log tetap
// disilangkan persis, tetapi TIDAK dijadikan bukti hash:
// catatan terpotong 255 char sehingga prefix tuple_sha256
// bisa hilang pada aktor/target panjang. Kegagalan DB
// bukan-penolakan-izin (tabel/view absen, koneksi putus)
// tidak fallback dan tidak dianggap absen terverifikasi:
// fail-closed 500 park. Jalur reservasi/apply operator
// tidak memakai fungsi ini.
// =====================================================================
function paylist_notify_ops_state(mysqli $db) {
    // Tanpa cache: keadaan grant/DB bisa berubah antar
    // request dan cache per-objek bisa basi (id objek
    // dipakai ulang). Probe LIMIT 0 murah di jalur duplikat.
    try {
        $res = $db->query("SELECT operation_key_hash FROM paylist_manual_operations LIMIT 0");
        if ($res !== false) {
            $res->free();
            return ['readable', 0];
        }
        $errno = paylist_db_error_errno($db);
    } catch (Throwable $e) {
        $errno = paylist_db_error_errno($db, null, $e);
    }
    if (paylist_db_permission_denied_errno($errno)) {
        return ['denied', $errno];
    }
    return ['error', $errno];
}
function paylist_notify_ops_readable(mysqli $db) {
    [$state] = paylist_notify_ops_state($db);
    return $state === 'readable';
}
function paylist_notify_tuple_validate(mysqli $db, $logId, $phase = 'reserved') {
    $logId = (int)$logId;
    [$opsState, $opsErrno] = paylist_notify_ops_state($db);
    if ($opsState === 'readable') {
        return paylist_release_tuple_validate($db, $logId, null, $phase);
    }
    $fail = function ($msg) { return [false, $msg . ' — ditolak fail-closed, nol kredit kedua (audit102-R1)', null, null]; };
    if ($opsState !== 'denied') {
        return $fail('ops mentah tidak terbaca bukan penolakan izin (errno ' . $opsErrno . ') — tanpa fallback view');
    }
    try {
        $key = paylist_release_tuple_operation_key($logId);
        $sel = $db->prepare("SELECT operation_key_hash, account, actor, payment_id, id_pelanggan, state, result_code, idtrx, amount, tuple_kind, tuple_log_id, tuple_payment_id, tuple_target, tuple_amount, tuple_actor, tuple_provider, tuple_evidence_sha256, tuple_paid_at, tuple_action, tuple_sha256, settlement_idtrx, tuple_recomputed_sha256, settlement_type, settlement_idtrx_type, settlement_key_count FROM paylist_notify_tuple_status WHERE operation_key_hash = ? LIMIT 1");
        if ($sel === false) return $fail('proyeksi tuple tidak dapat disiapkan (errno ' . paylist_db_error_errno($db) . ')');
        $sel->bind_param('s', $key);
        if (!$sel->execute()) { $errno = paylist_db_error_errno($db, $sel); $sel->close(); return $fail('proyeksi tuple tidak terbaca (errno ' . $errno . ')'); }
        $op = $sel->get_result()->fetch_assoc(); $sel->close();
    } catch (Throwable $e) {
        return $fail('proyeksi tuple tidak terbaca (errno ' . paylist_db_error_errno($db, null, $e) . ')');
    }
    if (!$op) return $fail('tuple pelepasan durabel tidak ada untuk log ini');
    $tuple = [
        'v' => 84, 'log_id' => (int)($op['tuple_log_id'] ?? 0),
        'payment_id' => (int)($op['tuple_payment_id'] ?? 0),
        'target' => (string)($op['tuple_target'] ?? ''),
        'amount' => (int)($op['tuple_amount'] ?? 0),
        'actor' => (string)($op['tuple_actor'] ?? ''),
        'provider' => (string)($op['tuple_provider'] ?? ''),
        'evidence_sha256' => (string)($op['tuple_evidence_sha256'] ?? ''),
        'paid_at' => trim((string)($op['tuple_paid_at'] ?? '')),
        'paid_at_tz' => 'Asia/Jakarta',
        'action' => (string)($op['tuple_action'] ?? ''),
    ];
    $tupleSha = (string)($op['tuple_sha256'] ?? '');
    $tupleRecomputed = (string)($op['tuple_recomputed_sha256'] ?? '');
    $tuple['tuple_sha256'] = $tupleSha;
    $tuple['tuple_recomputed_sha256'] = $tupleRecomputed;
    if ((string)($op['operation_key_hash'] ?? '') !== $key
        || (string)($op['tuple_kind'] ?? '') !== 'paylist-release84'
        || $tuple['log_id'] !== $logId || $tuple['payment_id'] <= 0
        || $tuple['target'] === '' || mb_strlen($tuple['target']) > 191
        || $tuple['amount'] <= 0
        || $tuple['actor'] === '' || mb_strlen($tuple['actor']) > 64
        || !paylist_evidence_provider_ok($tuple['provider'])
        || !preg_match('/^[0-9a-f]{64}$/', $tuple['evidence_sha256'])
        || !preg_match('/^[0-9a-f]{64}$/', $tupleSha)
        || !preg_match('/^[0-9a-f]{64}$/', $tupleRecomputed)
        || !hash_equals($tupleSha, $tupleRecomputed)
        || !paylist_release_paid_at_ok($tuple['paid_at'])
        || !in_array($tuple['action'], ['resolve', 'forcematch', 'manual-release', 'containment'], true)) {
        return $fail('field/hash kanonis penuh proyeksi tuple tidak lengkap/invalid/tidak cocok');
    }
    $account = paylist_evidence_account();
    $targetInt = preg_match('/^\d+$/', $tuple['target']) && (float)$tuple['target'] <= 2147483647
        ? (int)$tuple['target'] : 0;
    if ((string)$op['account'] !== $account
        || (string)$op['actor'] !== $tuple['actor']
        || (int)$op['payment_id'] !== $tuple['payment_id']
        || (int)($op['amount'] ?? 0) !== $tuple['amount']
        || (int)$op['id_pelanggan'] !== $targetInt) {
        return $fail('baris operasi proyeksi tidak persis tuple');
    }
    try {
        $sel = $db->prepare("SELECT evidence_sha256, log_id, target_id, action, bound_by FROM paylist_notify_binding_status WHERE log_id = ?");
        if ($sel === false) return $fail('proyeksi ikatan bukti tidak dapat disiapkan');
        $sel->bind_param('i', $logId);
        if (!$sel->execute()) { $sel->close(); return $fail('proyeksi ikatan bukti tidak terbaca'); }
        $res = $sel->get_result(); $binds = [];
        while ($r = $res->fetch_assoc()) $binds[] = $r;
        $sel->close();
        $sel = $db->prepare("SELECT id, account, log_id, payment_id, evidence_sha256, bound_by, provider, amount, action, consumed_at, idtrx FROM paylist_notify_release_status WHERE log_id = ? LIMIT 1");
        if ($sel === false) return $fail('proyeksi pelepasan tidak dapat disiapkan');
        $sel->bind_param('i', $logId);
        if (!$sel->execute()) { $sel->close(); return $fail('proyeksi pelepasan tidak terbaca'); }
        $rel = $sel->get_result()->fetch_assoc(); $sel->close();
    } catch (Throwable $e) {
        return $fail('proyeksi ikatan/pelepasan tidak terbaca (errno ' . paylist_db_error_errno($db, null, $e) . ')');
    }
    if (count($binds) !== 1
        || (int)$binds[0]['log_id'] !== $logId
        || (string)$binds[0]['evidence_sha256'] !== $tuple['evidence_sha256']
        || (int)$binds[0]['target_id'] !== $tuple['payment_id']
        || (string)$binds[0]['bound_by'] !== $tuple['actor']
        || (string)$binds[0]['action'] !== $tuple['action']) {
        return $fail('ikatan bukti proyeksi tidak persis tuple');
    }
    if (!$rel || (string)$rel['account'] !== $account
        || (int)$rel['log_id'] !== $logId
        || (int)$rel['payment_id'] !== $tuple['payment_id']
        || (string)$rel['evidence_sha256'] !== $tuple['evidence_sha256']
        || (string)$rel['bound_by'] !== $tuple['actor']
        || (string)$rel['provider'] !== $tuple['provider']
        || (int)$rel['amount'] !== $tuple['amount']
        || (string)$rel['action'] !== $tuple['action']) {
        return $fail('ikatan pelepasan proyeksi tidak persis tuple');
    }
    $note = 'release84 ' . $tuple['action'] . ': paid_at=' . $tuple['paid_at']
        . '; provider=' . $tuple['provider']
        . '; payment=' . $tuple['payment_id']
        . '; amount=' . $tuple['amount']
        . '; target=' . mb_substr($tuple['target'], 0, 32)
        . '; aktor=' . mb_substr($tuple['actor'], 0, 32)
        . '; bukti_sha256=' . $tuple['evidence_sha256']
        . '; tuple_sha256=' . substr($tupleSha, 0, 32);
    $note = mb_substr($note, 0, 255);
    try {
        $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_payment, applied_at, spent_of_log_id, apply_note FROM paylist_log WHERE id = ? LIMIT 1");
        if ($sel === false) return $fail('baris log tuple tidak dapat disiapkan');
        $sel->bind_param('i', $logId);
        if (!$sel->execute()) { $sel->close(); return $fail('baris log tuple tidak terbaca'); }
        $log = $sel->get_result()->fetch_assoc(); $sel->close();
        $sel = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, kode_unik, status, waktu FROM payment WHERE id = ? LIMIT 1");
        if ($sel === false) return $fail('payment tuple tidak dapat disiapkan');
        $pid = $tuple['payment_id'];
        $sel->bind_param('i', $pid);
        if (!$sel->execute()) { $sel->close(); return $fail('payment tuple tidak terbaca'); }
        $pay = $sel->get_result()->fetch_assoc(); $sel->close();
    } catch (Throwable $e) {
        return $fail('log/payment tuple tidak terbaca (' . get_class($e) . ')');
    }
    if (!$log || (int)($log['amount'] ?? 0) !== $tuple['amount']
        || (string)$log['match_status'] !== 'matched'
        || (int)($log['matched_id_payment'] ?? 0) !== $tuple['payment_id']
        || (string)($log['matched_id_pelanggan'] ?? '') !== $tuple['target']
        || (string)($log['apply_note'] ?? '') !== $note) {
        return $fail('baris log tidak persis tuple proyeksi');
    }
    if ($tuple['action'] === 'resolve' && empty($log['spent_of_log_id'])) {
        return $fail('tuple resolve atas baris tidak spent');
    }
    if ($tuple['action'] !== 'resolve' && !empty($log['spent_of_log_id'])) {
        return $fail('tuple non-resolve atas baris spent');
    }
    if (!$pay || (string)$pay['id_pelanggan'] !== $tuple['target']) {
        return $fail('identitas target tuple tidak persis payment');
    }
    if ($pay['kode_unik'] === null
        || paylist_expected_nominal(paylist_base_from_payment_row($pay), (int)$pay['kode_unik']) !== $tuple['amount']) {
        return $fail('nominal tuple tidak persis nominal harapan payment');
    }
    $settlementIdtrx = $op['settlement_idtrx'] ?? null;
    $settlementType = (string)($op['settlement_type'] ?? '');
    $settlementIdtrxType = (string)($op['settlement_idtrx_type'] ?? '');
    $settlementKeyCount = isset($op['settlement_key_count'])
        ? (int)$op['settlement_key_count'] : -1;
    if ($phase === 'reserved') {
        if ((string)$op['state'] !== 'bound'
            || ($op['result_code'] ?? null) !== null
            || ($op['idtrx'] ?? null) !== null
            || $settlementType !== 'NULL' || $settlementIdtrx !== null
            || $rel['consumed_at'] !== null || $log['applied_at'] !== null
            || !in_array((string)$pay['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true)) {
            return $fail('keadaan reservasi tuple proyeksi tidak persis');
        }
    } elseif ($phase === 'applied') {
        if ((string)$op['state'] !== 'settled' || (int)($op['result_code'] ?? 0) !== 200
            || (string)($op['idtrx'] ?? '') !== (string)$pay['idtrx']
            || $settlementType !== 'OBJECT'
            || $settlementIdtrxType !== 'STRING'
            || $settlementKeyCount !== 1
            || (string)($settlementIdtrx ?? '') !== (string)$pay['idtrx']
            || $rel['consumed_at'] === null
            || (string)($rel['idtrx'] ?? '') !== (string)$pay['idtrx']
            || $log['applied_at'] === null || (string)$pay['status'] !== 'PAID') {
            return $fail('keadaan settlement tuple proyeksi tidak persis');
        }
        $isTopup = (string)$pay['layanan'] === 'TopUp-Saldo';
        $sql = $isTopup
            ? "SELECT COUNT(*) AS n FROM pemasukan_hotspot WHERE idtrx = ?"
            : "SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ? AND CAST(id_pelanggan AS CHAR) = ?";
        try {
            $sel = $db->prepare($sql);
            if ($sel === false) return $fail('ledger settlement tuple tidak dapat disiapkan');
            $idtrx = (string)$pay['idtrx'];
            if ($isTopup) $sel->bind_param('s', $idtrx);
            else $sel->bind_param('ss', $idtrx, $tuple['target']);
            if (!$sel->execute()) { $sel->close(); return $fail('ledger settlement tuple tidak terbaca'); }
            $n = (int)$sel->get_result()->fetch_assoc()['n']; $sel->close();
        } catch (Throwable $e) {
            return $fail('ledger settlement tuple tidak terbaca (' . get_class($e) . ')');
        }
        if ($n !== 1) return $fail('ledger settlement tuple tidak tepat satu baris');
    } else {
        return $fail('fase validasi tuple proyeksi tidak dikenal');
    }
    return [true, '', $tuple, $op];
}
function paylist_release_tuple_create(mysqli $db, array $tuple) {
    $tuple = paylist_release_tuple_canonical($tuple);
    $doc = ['kind' => 'paylist-release84', 'tuple' => $tuple,
        'tuple_sha256' => paylist_release_tuple_hash($tuple), 'settlement' => null,
        'origin_hash' => (string)($GLOBALS['paylist_release_authority_origin_hash'] ?? '')];
    $json = json_encode($doc, JSON_UNESCAPED_SLASHES);
    $key = paylist_release_tuple_operation_key($tuple['log_id']);
    $account = paylist_evidence_account();
    $targetInt = preg_match('/^\d+$/', $tuple['target']) && (float)$tuple['target'] <= 2147483647
        ? (int)$tuple['target'] : 0;
    $ins = $db->prepare("INSERT INTO paylist_manual_operations (operation_key_hash, account, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount) VALUES (?, ?, ?, ?, ?, 'bound', NULL, ?, NULL, ?)");
    if ($ins === false) return [false, 'tuple pelepasan gagal disiapkan — ditolak fail-closed (audit84 C3)'];
    $ins->bind_param('sssiisi', $key, $account, $tuple['actor'], $tuple['payment_id'],
        $targetInt, $json, $tuple['amount']);
    $ok = false; $errno = 0;
    try { $ok = $ins->execute(); if (!$ok) $errno = (int)$ins->errno; }
    catch (Throwable $e) {
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
        else { $ins->close(); throw $e; }
    }
    $ins->close();
    if ($ok) return [true, ''];
    if ($errno === 1062) {
        [$vOk, $vNote] = paylist_release_tuple_validate($db, $tuple['log_id'], $tuple, 'reserved');
        return $vOk ? [true, ''] : [false, $vNote];
    }
    return [false, 'tuple pelepasan gagal dicatat (errno ' . $errno . ') — ditolak fail-closed (audit84 C3)'];
}
function paylist_release_tuple_settle(mysqli $db, array $tuple, $idtrx) {
    $tuple = paylist_release_tuple_canonical($tuple);
    $doc = ['kind' => 'paylist-release84', 'tuple' => $tuple,
        'tuple_sha256' => paylist_release_tuple_hash($tuple),
        'settlement' => ['idtrx' => (string)$idtrx],
        'origin_hash' => (string)($GLOBALS['paylist_release_authority_origin_hash'] ?? '')];
    $json = json_encode($doc, JSON_UNESCAPED_SLASHES);
    $key = paylist_release_tuple_operation_key($tuple['log_id']);
    $account = paylist_evidence_account();
    $idtrxStr = (string)$idtrx;
    $upd = $db->prepare("UPDATE paylist_manual_operations SET state = 'settled', result_code = 200, result_json = ?, idtrx = ? WHERE operation_key_hash = ? AND account = ? AND state = 'bound' AND payment_id = ? AND amount = ? AND actor = ?");
    if ($upd === false) throw new RuntimeException('tuple pelepasan settlement gagal disiapkan — pelunasan dibatalkan');
    $upd->bind_param('ssssiis', $json, $idtrxStr, $key, $account,
        $tuple['payment_id'], $tuple['amount'], $tuple['actor']);
    if (!$upd->execute()) { $upd->close(); throw new RuntimeException('tuple pelepasan settlement gagal — pelunasan dibatalkan'); }
    $n = $upd->affected_rows; $upd->close();
    if ($n !== 1) throw new RuntimeException('tuple pelepasan settlement kalah konkuren/rusak — pelunasan dibatalkan');
    return true;
}
// Transisi reservasi bersama SEMUA jalur release (audit84 C1).
// Prasyarat: transaksi pemanggil aktif, baris log + payment terkunci
// FOR UPDATE, kelayakan khusus jalur (spent/force kandidat/dll)
// sudah dinilai pemanggil. Kembali [ok, note, tuple, alreadyReserved].
// ok=false sesudah sebagian tulis = pemanggil WAJIB rollback.
function paylist_release_reserve_common(mysqli $db, array $log, array $prof, $action, $actor, $buktiFull, $provider, $evidenceKey, $paidAt, $candidates = []) {
    $logId = (int)$log['id'];
    $paymentId = (int)$prof['id'];
    $target = (string)$prof['id_pelanggan'];
    $actor = mb_substr(trim((string)$actor), 0, 64);
    $actingActor = $actor;
    $takeover = $GLOBALS['paylist_release_authority_takeover'] ?? null;
    if (is_array($takeover)
        && (int)($takeover['log_id'] ?? 0) === $logId
        && (string)($takeover['acting_actor'] ?? '') === $actor
        && trim((string)($takeover['original_actor'] ?? '')) !== '') {
        // Tuple/bindings baru tetap aktor asli; aktor bertindak
        // tercatat journal takeover + rematched_by.
        $actor = mb_substr(trim((string)$takeover['original_actor']), 0, 64);
    }
    $amount = (int)($log['amount'] ?? 0);
    if ($amount <= 0) return [false, 'log tanpa nominal — pelepasan ditolak (audit84 C1)', null, false];
    if (!in_array((string)($prof['status'] ?? ''), ['UNPAID', 'PENDING', 'EXPIRED'], true)
        || ($prof['kode_unik'] ?? null) === null) {
        return [false, 'payment tujuan tidak eligible (status/kode) — ditolak (audit84 C1)', null, false];
    }
    $expected = paylist_expected_nominal(paylist_base_from_payment_row($prof), (int)$prof['kode_unik']);
    if ($amount !== $expected) {
        return [false, 'nominal log tidak persis nominal harapan tujuan — ditolak (audit84 C1)', null, false];
    }
    $rebind = paylist_release_no_rebind_error($log, $paymentId, $target);
    if ($rebind !== null) return [false, $rebind, null, false];
    $presented = ['payment_id' => $paymentId, 'target' => $target, 'amount' => $amount,
        'actor' => $actor, 'provider' => (string)$provider,
        'evidence_key' => (string)$evidenceKey, 'paid_at' => trim((string)$paidAt)];
    $op = paylist_release_tuple_op_row($db, $logId);
    $rel = paylist_manual_release_row($db, $logId);
    $binds = paylist_evidence_bindings_for_log($db, $logId);
    if ($op || $rel || count($binds) > 0) {
        [$vOk, $vNote, $tuple] = paylist_release_tuple_validate($db, $logId, $presented, 'reserved');
        if (!$vOk) return [false, $vNote, null, false];
        return [true, '', $tuple, true];
    }
    [$hold, $snapshotIds] = paylist_release_already_paid_snapshot($db, $amount, $prof);
    if ($hold !== null) return [false, paylist_release_already_paid_note($hold), null, false];
    $tuple = paylist_release_tuple_canonical([
        'log_id' => $logId, 'payment_id' => $paymentId, 'target' => $target,
        'amount' => $amount, 'actor' => $actor, 'provider' => (string)$provider,
        'evidence_key' => (string)$evidenceKey, 'paid_at' => trim((string)$paidAt),
        'action' => (string)$action, 'candidates' => (array)$candidates,
        'ledger_snapshot_ids' => $snapshotIds,
    ]);
    [$bindOk, $bindNote] = paylist_bind_evidence($db, $buktiFull, $logId, $paymentId, (string)$action, $actor, (string)$provider);
    if (!$bindOk) return [false, $bindNote, null, false];
    [$relOk, $relNote] = paylist_manual_release_create($db, $logId, $paymentId, (string)$evidenceKey, $actor, (string)$provider, $amount, (string)$action);
    if (!$relOk) return [false, $relNote, null, false];
    [$tupleOk, $tupleNote] = paylist_release_tuple_create($db, $tuple);
    if (!$tupleOk) return [false, $tupleNote, null, false];
    $note = paylist_release_tuple_note_from($tuple);
    $snapMpf = $log['matched_id_payment'] ?? null;
    $snapMid = $log['matched_id_pelanggan'] ?? null;
    $snapNote = $log['apply_note'] ?? null;
    $snapStatus = (string)$log['match_status'];
    $snapSpent = isset($log['spent_of_log_id']) && $log['spent_of_log_id'] !== null
        ? (int)$log['spent_of_log_id'] : null;
    $upd = $db->prepare(
        "UPDATE paylist_log SET match_status = 'matched', matched_id_pelanggan = ?, "
        . "matched_id_payment = ?, rematch_count = rematch_count + 1, "
        . "last_rematch_at = NOW(), rematched_by = ?, apply_note = ? "
        . "WHERE id = ? AND applied_at IS NULL AND match_status = ? "
        . "AND amount <=> ? AND matched_id_payment <=> ? AND BINARY matched_id_pelanggan <=> BINARY ? "
        . "AND spent_of_log_id <=> ? AND apply_note <=> ?"
    );
    if ($upd === false) return [false, 'transisi reservasi release gagal disiapkan — ditolak (audit84 C1)', null, false];
    $upd->bind_param('sissisiisis', $target, $paymentId, $actingActor, $note, $logId,
        $snapStatus, $amount, $snapMpf, $snapMid, $snapSpent, $snapNote);
    if (!$upd->execute()) { $upd->close(); return [false, 'transisi reservasi release gagal — ditolak (audit84 C1)', null, false]; }
    $n = $upd->affected_rows; $upd->close();
    if ($n !== 1) return [false, 'transisi reservasi release kalah konkuren (CAS snapshot) — ditolak, nol kredit (audit84 C1)', null, false];
    [$vOk, $vNote] = paylist_release_tuple_validate($db, $logId, $presented, 'reserved');
    if (!$vOk) return [false, $vNote, null, false];
    return [true, '', $tuple, false];
}
// Retry sesudah applied: ok hanya bila identitas target disajikan
// (bila ada) persis payment + tuple settled + ledger tepat satu.
function paylist_release_applied_check(mysqli $db, array $log, $paymentId, $actor, $provider, $evidenceKey, $paidAt, $targetPresented = null) {
    $sel = $db->prepare("SELECT id, id_pelanggan FROM payment WHERE id = ? LIMIT 1");
    if ($sel === false) return [false, 'payment retry tidak dapat disiapkan — ditolak fail-closed (audit84 C3)'];
    $pid = (int)$paymentId;
    $sel->bind_param('i', $pid);
    if (!$sel->execute()) { $sel->close(); return [false, 'payment retry tidak terbaca — ditolak fail-closed (audit84 C3)']; }
    $pay = $sel->get_result()->fetch_assoc(); $sel->close();
    if (!$pay) return [false, 'payment tujuan retry tidak ditemukan — ditolak (audit84 C3)'];
    $target = (string)$pay['id_pelanggan'];
    if ($targetPresented !== null && (string)$targetPresented !== $target) {
        return [false, 'identitas target retry tidak cocok payment tujuan — ditolak, nol kredit kedua (audit84 C3)'];
    }
    $presented = ['payment_id' => $pid, 'target' => $target,
        'amount' => (int)($log['amount'] ?? 0),
        'actor' => mb_substr(trim((string)$actor), 0, 64),
        'provider' => (string)$provider, 'evidence_key' => (string)$evidenceKey,
        'paid_at' => trim((string)$paidAt)];
    [$vOk, $vNote] = paylist_release_tuple_validate($db, (int)$log['id'], $presented, 'applied');
    if (!$vOk) return [false, $vNote];
    return [true, 'sudah diterapkan dengan tuple pelepasan yang sama — idempoten, nol kredit kedua'];
}
// Apply sesudah reservasi + rekonsiliasi lomba tuple sama: kalah
// apply oleh retry tuple persis yang sama adalah idempoten ok,
// bukan kegagalan; tuple berbeda/legacy/already-paid tetap gagal.
function paylist_release_apply_with_reconcile(mysqli $db, $logId, $paymentId, $actor, $provider, $evidenceKey, $paidAt, $targetPresented = null) {
    require_once __DIR__ . '/paylist_apply.php';
    $lastNote = '';
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        try {
            $res = paylist_apply_payment($db, (int)$logId, true);
        } catch (Throwable $e) {
            // Audit87: exception commit/koneksi = UNKNOWN
            // applied=null, bukan false/nol kredit. Otoritas
            // merekonsiliasi koneksi segar tujuan.
            return [null, 'UNKNOWN pelunasan: ' . $e->getMessage(),
                ['applied' => null, 'commit_status' => 'UNKNOWN',
                 'authority_decision' => 'UNKNOWN_COMMIT',
                 'note' => 'UNKNOWN pelunasan: ' . $e->getMessage()]];
        }
        if (array_key_exists('applied', $res) && $res['applied'] === null) {
            return [null, (string)($res['note'] ?? 'UNKNOWN pelunasan'), $res];
        }
        if (!empty($res['applied'])) return [true, (string)($res['note'] ?? ''), $res];
        $lastNote = (string)($res['note'] ?? '');
        try {
            $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_payment, applied_at, apply_note FROM paylist_log WHERE id = ? LIMIT 1");
            if ($sel === false) throw new RuntimeException('prepare baca rekonsiliasi gagal');
            $lid = (int)$logId;
            $sel->bind_param('i', $lid);
            if (!$sel->execute()) throw new RuntimeException('baca rekonsiliasi gagal');
            $log = $sel->get_result()->fetch_assoc(); $sel->close();
        } catch (Throwable $e) {
            return [null, 'UNKNOWN: baca rekonsiliasi tidak tersedia: ' . $e->getMessage(),
                ['applied' => null, 'commit_status' => 'UNKNOWN',
                 'authority_decision' => 'UNKNOWN_COMMIT',
                 'note' => 'UNKNOWN baca rekonsiliasi (audit87)']];
        }
        if (!$log) break;
        if ($log['applied_at'] !== null) {
            [$aOk, $aNote] = paylist_release_applied_check($db, $log, $paymentId, $actor, $provider, $evidenceKey, $paidAt, $targetPresented);
            if ($aOk) return [true, $aNote, ['applied' => true, 'note' => $aNote]];
            return [false, $aNote, $res];
        }
        $presented = ['payment_id' => (int)$paymentId, 'amount' => (int)($log['amount'] ?? 0),
            'actor' => mb_substr(trim((string)$actor), 0, 64), 'provider' => (string)$provider,
            'evidence_key' => (string)$evidenceKey, 'paid_at' => trim((string)$paidAt)];
        if ($targetPresented !== null) $presented['target'] = (string)$targetPresented;
        [$vOk] = paylist_release_tuple_validate($db, (int)$logId, $presented, 'reserved');
        $transient = $vOk && (strpos($lastNote, 'deadlock') !== false
            || strpos($lastNote, 'klaim spent') !== false
            || strpos($lastNote, 'tuple pelepasan') !== false
            || strpos($lastNote, 'sudah pernah diterapkan') !== false
            || strpos($lastNote, 'sudah diproses pihak lain') !== false);
        if (!$transient || $attempt >= 3) break;
        usleep(100000 * $attempt);
    }
    return [false, $lastNote, ['applied' => false, 'note' => $lastNote]];
}
// Kompatibilitas pemanggil lama: null hanya bila belum ada ikatan
// apa pun atau tuple tersimpan persis yang disajikan; selain itu
// string penolakan. Paid_at hilang/rusak tidak lagi diterima.
function paylist_release_tuple_mismatch(mysqli $db, $logId, $paymentId, $oleh, $provider, $evidenceKey, $paidAt, $amount, $applyNote) {
    $op = paylist_release_tuple_op_row($db, $logId);
    $rel = paylist_manual_release_row($db, $logId);
    $binds = paylist_evidence_bindings_for_log($db, $logId);
    if (!$op && !$rel && count($binds) === 0) return null;
    $sel = $db->prepare("SELECT id_pelanggan FROM payment WHERE id = ? LIMIT 1");
    if ($sel === false) return 'payment tuple tidak dapat disiapkan — ditolak fail-closed (audit84 C3)';
    $pid = (int)$paymentId;
    $sel->bind_param('i', $pid);
    $sel->execute();
    $pay = $sel->get_result()->fetch_assoc(); $sel->close();
    if (!$pay) return 'payment tuple tidak ditemukan — ditolak (audit84 C3)';
    $presented = ['payment_id' => $pid, 'target' => (string)$pay['id_pelanggan'],
        'amount' => (int)$amount, 'actor' => mb_substr(trim((string)$oleh), 0, 64),
        'provider' => (string)$provider, 'evidence_key' => (string)$evidenceKey,
        'paid_at' => trim((string)$paidAt)];
    [$vOk, $vNote] = paylist_release_tuple_validate($db, (int)$logId, $presented, 'reserved');
    return $vOk ? null : $vNote;
}

// ===== Audit84 C2: ack duplikat durabel persis =====
// Duplikat hanya di-ack bersih bila payload yang disajikan persis
// payload tersimpan (type/device/pkg/judul/teks/nominal termasuk
// null-vs-0/notif_time) DAN keputusan tersimpan bentuknya valid
// (status + pasangan pelanggan/payment + alasan + klaim/ledger
// terkait), atau keputusan aman direkonstruksi CAS+baca-ulang
// persis. Payload beda, bentuk tak dikenal/rusak, tuple operator
// tidak persis = durable=false (notify 500 park rute sama, tidak
// forward, tidak ack bersih). Nominal null/0 route-hold yang sama
// persis selalu ack ambiguous route-hold stabil, bukan 500 abadi.
function paylist_duplicate_payload_exact(array $row, $payload) {
    if (!is_array($payload)) return [false, 'payload duplikat tidak disajikan'];
    $stored = json_decode((string)($row['payload_json'] ?? ''), true);
    $storedType = is_array($stored) ? (string)($stored['type'] ?? '') : '';
    if ($storedType === '' || $storedType !== (string)($payload['type'] ?? '')) {
        return [false, 'type payload duplikat tidak persis tersimpan'];
    }
    $pairs = [
        ['device', 'device'], ['pkg', 'source_pkg'], ['title', 'raw_title'],
        ['text', 'raw_text'], ['notif_time', 'notif_time'],
    ];
    foreach ($pairs as [$pk, $ck]) {
        if ((string)($payload[$pk] ?? '') !== (string)($row[$ck] ?? '')) {
            return [false, $pk . ' payload duplikat tidak persis tersimpan'];
        }
    }
    $payAmt = array_key_exists('amount', $payload) ? $payload['amount'] : null;
    $rowAmt = $row['amount'] ?? null;
    if (($payAmt === null) !== ($rowAmt === null)
        || ($payAmt !== null && (int)$payAmt !== (int)$rowAmt)) {
        return [false, 'nominal payload duplikat tidak persis tersimpan'];
    }
    return [true, ''];
}
function paylist_hold_reason_recognized($note) {
    $note = (string)$note;
    if ($note === '') return false;
    foreach ([
        PAYLIST_FD_NOTE_PREFIX, PAYLIST_FD_ROUTE_HOLD_PREFIX,
        'containment B:', 'containment B release:', 'release84 ', 'release83 ',
        'force-match:', 'lepas-manual-a37:', 'resolve:',
        'notifikasi pencairan dana', 'repost ', 'diduga ', 'event ini sudah terklaim',
        'klaim per-event', 'klaim spent:', 'kalah berebut',
        'duplikat nominal tidak konsisten', 'cocok ulang:', 'lunas via Paylist',
        'topup via Paylist', 'gagal:', 'ledger manual',
    ] as $pre) {
        if (strpos($note, $pre) === 0) return true;
    }
    return false;
}
function paylist_duplicate_repair_note(mysqli $db, array $row, $newNote) {
    $newNote = mb_substr((string)$newNote, 0, 255);
    if ((string)($row['apply_note'] ?? '') === $newNote) return true;
    if (paylist_fd_is_operator_bind_note($row['apply_note'] ?? '')) return false;
    try {
        $upd = $db->prepare(
            "UPDATE paylist_log SET apply_note = ? WHERE id = ? AND applied_at IS NULL "
            . "AND match_status = ? AND amount <=> ? AND matched_id_payment <=> ? "
            . "AND BINARY matched_id_pelanggan <=> BINARY ? AND spent_of_log_id <=> ? AND apply_note <=> ? "
            . "AND " . paylist_fd_protected_note_sql()
        );
        if ($upd === false) return false;
        $lid = (int)$row['id'];
        $status = (string)$row['match_status'];
        $amt = isset($row['amount']) && $row['amount'] !== null ? (int)$row['amount'] : null;
        $mpf = isset($row['matched_id_payment']) && $row['matched_id_payment'] !== null
            ? (int)$row['matched_id_payment'] : null;
        $mid = $row['matched_id_pelanggan'] ?? null;
        $spent = isset($row['spent_of_log_id']) && $row['spent_of_log_id'] !== null
            ? (int)$row['spent_of_log_id'] : null;
        $oldNote = $row['apply_note'] ?? null;
        $upd->bind_param('sisiisis', $newNote, $lid, $status, $amt, $mpf, $mid, $spent, $oldNote);
        if (!$upd->execute()) { $upd->close(); return false; }
        $n = $upd->affected_rows; $upd->close();
        if ($n !== 1) return false;
        $sel = $db->prepare("SELECT match_status, amount, matched_id_payment, matched_id_pelanggan, applied_at, spent_of_log_id, apply_note FROM paylist_log WHERE id = ?");
        if ($sel === false) return false;
        $sel->bind_param('i', $lid);
        if (!$sel->execute()) { $sel->close(); return false; }
        $fresh = $sel->get_result()->fetch_assoc(); $sel->close();
    } catch (Throwable $e) {
        return false;
    }
    return $fresh && (string)$fresh['match_status'] === $status
        && $fresh['applied_at'] === null
        && (($fresh['amount'] === null && $amt === null)
            || (int)($fresh['amount'] ?? 0) === (int)$amt)
        && (($fresh['matched_id_payment'] === null && $mpf === null)
            || (int)($fresh['matched_id_payment'] ?? 0) === (int)$mpf)
        && ($fresh['matched_id_pelanggan'] ?? null) === $mid
        && (($fresh['spent_of_log_id'] === null && $spent === null)
            || (int)($fresh['spent_of_log_id'] ?? 0) === (int)$spent)
        && (string)($fresh['apply_note'] ?? '') === $newNote;
}
function paylist_duplicate_payment_row(mysqli $db, $paymentId) {
    $sel = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, kode_unik, status, waktu FROM payment WHERE id = ? LIMIT 1");
    if ($sel === false) return null;
    $pid = (int)$paymentId;
    $sel->bind_param('i', $pid);
    if (!$sel->execute()) { $sel->close(); return null; }
    $row = $sel->get_result()->fetch_assoc(); $sel->close();
    return $row ?: null;
}
function paylist_duplicate_unbound_exact(array $row) {
    // Bentuk akhir sesudah matcher menilai ulang: karantina ambigu
    // tak terikat / route-hold positif dengan catatan persis.
    if ((string)($row['match_status'] ?? '') !== 'ambiguous'
        || ($row['matched_id_payment'] ?? null) !== null
        || ($row['matched_id_pelanggan'] ?? null) !== null
        || ($row['applied_at'] ?? null) !== null
        || !empty($row['spent_of_log_id'])) return null;
    $note = (string)($row['apply_note'] ?? '');
    if (paylist_fd_is_route_hold_note($note)) {
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => true, 'payment' => null, 'action' => 'ack'];
    }
    if (preg_match('/ (\d+) kandidat eligible;/', $note, $m)
        && $note === paylist_fd_note(0, (int)$m[1]) && (int)$m[1] >= 2) {
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => (int)$m[1],
            'route_hold' => false, 'payment' => null, 'action' => 'ack'];
    }
    return null;
}
// Kembali ['valid','status','candidates','route_hold','payment','action']
// action: ack | matcher | unknown. Perbaikan catatan keputusan
// yang rusak bentuknya dilakukan CAS di sini; tuple operator
// tidak pernah diperbaiki/ditimpa jalur duplikat.
function paylist_duplicate_decision(mysqli $db, array $row) {
    $unknown = ['valid' => false, 'status' => 'ambiguous', 'candidates' => 0,
        'route_hold' => false, 'payment' => null, 'action' => 'unknown'];
    $status = (string)($row['match_status'] ?? '');
    $note = (string)($row['apply_note'] ?? '');
    $mpf = $row['matched_id_payment'] ?? null;
    $mid = $row['matched_id_pelanggan'] ?? null;
    $amount = $row['amount'] ?? null;
    if (!in_array($status, ['logged', 'matched', 'ambiguous'], true)) return $unknown;
    if (($mpf === null) !== ($mid === null)) return $unknown;
    if (($row['applied_at'] ?? null) !== null) {
        if ($status !== 'matched' || $mpf === null || $amount === null || (int)$amount <= 0) return $unknown;
        if (paylist_fd_is_operator_bind_note($note)) {
            [$vOk, , $tuple] = paylist_notify_tuple_validate($db, (int)$row['id'], 'applied');
            if (!$vOk) return $unknown;
            return ['valid' => true, 'status' => 'matched', 'candidates' => 1,
                'route_hold' => false, 'payment' => (int)$mpf, 'action' => 'ack'];
        }
        $pay = paylist_duplicate_payment_row($db, (int)$mpf);
        if (!$pay || (string)$pay['id_pelanggan'] !== (string)$mid
            || (string)$pay['status'] !== 'PAID'
            || !paylist_hold_reason_recognized($note)) return $unknown;
        $isTopup = (string)$pay['layanan'] === 'TopUp-Saldo';
        $sel = $db->prepare($isTopup
            ? "SELECT COUNT(*) AS n FROM pemasukan_hotspot WHERE idtrx = ?"
            : "SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ? AND CAST(id_pelanggan AS CHAR) = ?");
        if ($sel === false) return $unknown;
        $idtrx = (string)$pay['idtrx']; $midStr = (string)$mid;
        if ($isTopup) $sel->bind_param('s', $idtrx);
        else $sel->bind_param('ss', $idtrx, $midStr);
        if (!$sel->execute()) { $sel->close(); return $unknown; }
        $n = (int)$sel->get_result()->fetch_assoc()['n']; $sel->close();
        if ($n !== 1) return $unknown;
        return ['valid' => true, 'status' => 'matched', 'candidates' => 1,
            'route_hold' => false, 'payment' => (int)$mpf, 'action' => 'ack'];
    }
    if (paylist_fd_is_origin_pending_note($note)) {
        if (($row['applied_at'] ?? null) !== null
            || paylist_fd_origin_pending_hash($note) === null) return $unknown;
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => false,
            'payment' => $mpf !== null ? (int)$mpf : null, 'action' => 'ack'];
    }
    if (paylist_fd_is_operator_bind_note($note)) {
        [$vOk] = paylist_notify_tuple_validate($db, (int)$row['id'], 'reserved');
        if (!$vOk) return $unknown;
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 1,
            'route_hold' => false, 'payment' => (int)$mpf, 'action' => 'ack'];
    }
    if ($mpf !== null) {
        if ($amount === null || (int)$amount <= 0) return $unknown;
        $pay = paylist_duplicate_payment_row($db, (int)$mpf);
        if (!$pay || (string)$pay['id_pelanggan'] !== (string)$mid) return $unknown;
        if ($pay['kode_unik'] !== null
            && paylist_expected_nominal(paylist_base_from_payment_row($pay), (int)$pay['kode_unik']) !== (int)$amount) {
            return $unknown;
        }
        if (paylist_fd_is_quarantine_note($note) && !paylist_fd_is_route_hold_note($note)) {
            $exact = paylist_fd_note((int)$mpf, 1);
            if ($note !== $exact && !paylist_duplicate_repair_note($db, $row, $exact)) return $unknown;
        } elseif (strpos($note, 'containment B:') === 0 || strpos($note, 'kalah berebut') === 0) {
            // Keputusan karantina/loser terikat yang sah apa adanya.
        } else {
            $exact = $status === 'ambiguous' ? paylist_fd_note((int)$mpf, 1)
                : 'containment B: rematch otomatis dikarantina (pemicu duplikat-audit84) — pelepasan manual berbukti independen saja, SLA review <=24 jam';
            if (!paylist_duplicate_repair_note($db, $row, $exact)) return $unknown;
        }
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 1,
            'route_hold' => false, 'payment' => (int)$mpf, 'action' => 'ack'];
    }
    // Tak terikat.
    if (!empty($row['spent_of_log_id'])) {
        if ($amount === null || (int)$amount <= 0 || !paylist_hold_reason_recognized($note)) return $unknown;
        $sel = $db->prepare("SELECT id FROM paylist_log WHERE id = ? LIMIT 1");
        if ($sel === false) return $unknown;
        $spentId = (int)$row['spent_of_log_id'];
        $sel->bind_param('i', $spentId);
        if (!$sel->execute()) { $sel->close(); return $unknown; }
        $src = $sel->get_result()->fetch_assoc(); $sel->close();
        if (!$src) return $unknown;
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => false, 'payment' => null, 'action' => 'ack'];
    }
    if ($amount === null || (int)$amount <= 0) {
        if (!in_array($status, ['logged', 'ambiguous'], true)) return $unknown;
        $exact = paylist_fd_route_hold_note('tanpa nominal');
        if ($status !== 'ambiguous') {
            // Status logged tanpa nominal belum keputusan durabel:
            // rekonstruksi route-hold ambiguous CAS snapshot.
            $held = paylist_fd_quarantine($db, (int)$row['id'], null, null, 0, $exact, $row);
            if (!$held) return $unknown;
        } elseif ($note !== $exact && !paylist_duplicate_repair_note($db, $row, $exact)) {
            return $unknown;
        }
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => true, 'payment' => null, 'action' => 'ack'];
    }
    if ($status === 'logged'
        && strpos($note, 'notifikasi pencairan dana') === 0
        && paylist_is_disbursement_notification($row['raw_title'] ?? '', $row['raw_text'] ?? '')) {
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => false, 'payment' => null, 'action' => 'ack'];
    }
    if ($status === 'ambiguous' && strpos($note, 'containment B:') === 0) {
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => false, 'payment' => null, 'action' => 'ack'];
    }
    if (in_array($status, ['logged', 'ambiguous'], true)) {
        return ['valid' => false, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => false, 'payment' => null, 'action' => 'matcher'];
    }
    return $unknown;
}

function paylist_bind_evidence(mysqli $db, $buktiRef, $logId, $targetId, $action, $oleh, $provider = '') {
    if (count(paylist_evidence_runs($buktiRef)) === 1 && !paylist_evidence_provider_ok($provider)) {
        return [false, 'bukti memuat nomor panjang — provider wajib dipilih (shopeepay/gopay/lainnya) — ikatan ditolak'];
    }
    $runsF1 = paylist_evidence_runs($buktiRef);
    if (count($runsF1) === 1) {
        $dgF1 = $runsF1[0];
        $cqF1 = $db->prepare("SELECT log_id FROM paylist_receipt_claims WHERE receipt_ref = ? AND log_id <> ? LIMIT 1");
        $refF1 = 'shopee:' . $dgF1;
        $cqF1->bind_param('si', $refF1, $logId);
        $cqF1->execute();
        $crF1 = $cqF1->get_result()->fetch_assoc();
        $cqF1->close();
        if ($crF1) {
            return [false, 'digit bukti sudah ter-klaim kanonis oleh log #' . (int)$crF1['log_id'] . ' — ditolak'];
        }
        $wF1 = paylist_evidence_watch_find($db, $dgF1);
        if ($wF1 && (int)$wF1['log_id'] !== $logId) {
            return [false, 'digit bukti sudah ter-watch oleh pelunasan manual log #' . (int)$wF1['log_id'] . ' — ditolak'];
        }
    }
    $key = paylist_evidence_key($buktiRef, $provider);
    if ($key === '') {
        return [false, paylist_evidence_ambiguous($buktiRef)
            ? 'referensi bukti memuat lebih dari satu nomor panjang berbeda — ambigu — ditolak'
            : 'referensi bukti tidak punya bentuk ternormalisasi — ditolak'];
    }
    $ins = $db->prepare("INSERT INTO paylist_evidence_bindings (evidence_key, log_id, target_id, action, bound_by) VALUES (?, ?, ?, ?, ?)");
    $ins->bind_param('siiss', $key, $logId, $targetId, $action, $oleh);
    $execOk = false;
    $dup = false;
    try {
        $execOk = $ins->execute();
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() !== 1062) {
            $ins->close();
            throw $e;
        }
        $dup = true;
    }
    if (!$execOk && !$dup) {
        $dup = (int)$ins->errno === 1062;
        if (!$dup) {
            $errNo = (int)$ins->errno;
            $ins->close();
            return [false, 'gagal mengikat referensi bukti (errno ' . $errNo . ') — ditolak'];
        }
    }
    $ins->close();
    if ($execOk) {
        $runsW = paylist_evidence_runs($buktiRef);
        if (count($runsW) === 1 && $provider !== '') {
            [$wOk, $wOwner] = paylist_evidence_watch_add($db, $runsW[0], $provider, $logId, $targetId);
            if (!$wOk && (int)($wOwner['log_id'] ?? 0) !== (int)$logId) {
                return [false, 'digit bukti ' . $runsW[0] . ' terkonsumsi log #' . (int)($wOwner['log_id'] ?? 0) . ' dalam transaksi bersamaan — ditolak (serialisasi watch)'];
            }
        }
        return paylist__bind_claim_provider($db, $key, $logId);
    }
    $sel = $db->prepare("SELECT log_id, target_id FROM paylist_evidence_bindings WHERE evidence_key = ?");
    $sel->bind_param('s', $key);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    if ($row && (int)$row['log_id'] === (int)$logId && (int)$row['target_id'] === (int)$targetId) {
        $runsW = paylist_evidence_runs($buktiRef);
        if (count($runsW) === 1 && $provider !== '') {
            [$wOk, $wOwner] = paylist_evidence_watch_add($db, $runsW[0], $provider, $logId, $targetId);
            if (!$wOk && (int)($wOwner['log_id'] ?? 0) !== (int)$logId) {
                return [false, 'digit bukti ' . $runsW[0] . ' terkonsumsi log #' . (int)($wOwner['log_id'] ?? 0) . ' dalam transaksi bersamaan — ditolak (serialisasi watch)'];
            }
        }
        return paylist__bind_claim_provider($db, $key, $logId);
    }
    return [false, 'referensi bukti sudah terikat ke log #' . (int)($row['log_id'] ?? 0) . ' — ditolak'];
}

// Klaim atomik referensi struk otoritatif (audit 7309698701 P1).
// Lookup referensi di matcher (paylist_touch_receipt_ref + pencarian
// baris ter-apply) adalah jalur cepat yang menahan repost SEBELUM
// kandidat dicari — tetapi tidak atomik terhadap pelunasan: dua log
// berbeda ber-referensi sama yang tiba bersamaan bisa sama-sama
// matched sebelum satu pun ter-apply. Klaim ini adalah penegaknya:
// dipanggil paylist_apply_payment DI DALAM transaksi pelunasan; baris
// tabel paylist_receipt_claims (PK receipt_ref) hanya bisa dimiliki
// satu log. Mengembalikan [true, null] bila referensi bebas atau
// sudah milik log ini (idempoten — apply ulang baris yang sama),
// [false, pesan] bila milik log lain. WAJIB dipanggil di dalam
// transaksi pemanggil: rollback pelunasan melepaskan klaim.
// Penanganan duplikat sadar dua mode mysqli (silent: periksa
// hasil execute() + errno; exception: tangkap kode 1062) —
// pelajaran harness b13.
function paylist_claim_receipt_ref(mysqli $db, $receiptRef, $logId) {
    $receiptRef = (string)$receiptRef;
    $logId = (int)$logId;
    if ($receiptRef === '') return [true, null];
    $ins = $db->prepare("INSERT INTO paylist_receipt_claims (receipt_ref, log_id, account) VALUES (?, ?, ?)");
    $accClaim = paylist_evidence_account();
    $ins->bind_param('sis', $receiptRef, $logId, $accClaim);
    $ok = false; $errno = 0;
    try {
        $ok = $ins->execute();
        if (!$ok) $errno = (int)$ins->errno;
    } catch (Throwable $e) {
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
        else throw $e;
    }
    $ins->close();
    if ($ok) return [true, null];
    if ($errno === 1062) {
        $sel = $db->prepare("SELECT log_id FROM paylist_receipt_claims WHERE receipt_ref = ?");
        $sel->bind_param('s', $receiptRef);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if ($row && (int)$row['log_id'] === $logId) return [true, null];
        $owner = $row ? (int)$row['log_id'] : 0;
        return [false, 'referensi struk ' . $receiptRef . ' sudah diklaim log #' . $owner . ' — pelunasan ditahan, periksa manual'];
    }
    return [false, 'klaim referensi struk gagal (errno ' . $errno . ')'];
}

// =====================================================================
// A37 (audit PR #8 7641861227 P0) — klaim spent durable ATOMIK.
// Lookup sidik D20 (paylist_durable_spent_source) hanya penjaga matcher:
// dua log berbeda (dedupe_key berbeda, judul/teks/referensi berubah)
// yang sama-sama matched ke dua invoice sebelum salah satu commit bisa
// sama-sama apply — tidak ada klaim atomik sebelum commit, dan klaim
// lama hidup di baris log yang dapat dihapus/dibalik/retensi.
// Perbaikan: tabel klaim tersendiri, independen dari siklus hidup log:
//   paylist_spent_amount_locks (PK account+amount) — baris kunci yang
//     di-SELECT ... FOR UPDATE di dalam transaksi apply; menyerikan
//     semua apply bernominal sama pada akun yang sama.
//   paylist_spent_claims (UNIQUE account+amount+identity_key) — klaim
//     durable tanpa TTL; identity_key = 'ref:<receipt_ref>' bila struk
//     bereferensi provider, 'noref' bila tanpa referensi, atau
//     'manual:<evidence_key>' untuk pelepasan operator berbukti.
//   paylist_manual_releases (UNIQUE log_id, UNIQUE evidence_key) —
//     ikatan pelepasan manual terautentikasi; dikonsumsi atomik di
//     transaksi apply yang sama dengan pemasukan (ledger manual).
// Aturan konflik (fail-closed, identitas kurang = karantina):
//   - Klaim lama 'noref'/'manual' atas nominal yang sama menahan
//     apply berikutnya berapa pun judul/teks/referensinya berubah
//     (referensi yang muncul belakangan tidak membuktikan pembayaran
//     berbeda dari struk tanpa referensi yang sudah terpakai).
//   - Dua struk bereferensi provider BERBEDA adalah dua pembayaran
//     yang terbukti berbeda: keduanya boleh lunas. Referensi sama
//     ditahan klaim resi + klaim ini.
//   - Struk tanpa referensi sesudah klaim bereferensi ditahan
//     (referensi yang hilang tidak membuktikan pembayaran berbeda).
//   - Satu-satunya jalan lepas: pelepasan manual operator
//     terautentikasi (paylist_manual_release / resolve) dengan bukti
//     unik terikat atomik; bukti yang sama tidak bisa dipakai ulang,
//     dan rematch sesudah lunas ditolak applied_at + klaim manual.
// Namespace: account = paylist_evidence_account() (satu instalasi
// billing / akun merchant). Klaim akun lain tidak menahan akun ini.
// Privasi: klaim hanya menyimpan nominal, hash sidik (SHA-256 judul+
// teks, bukan teks mentah), id log/payment, idtrx — tanpa nama, nomor
// HP, atau isi notifikasi. Retensi permanen (durable, tanpa TTL):
// menghapus klaim membuka kembali replay, jadi klaim tidak ikut
// retensi/penghapusan baris log.
// =====================================================================
function paylist_spent_fingerprint_hash($title, $text) {
    return hash('sha256', (string)$title . "\0" . (string)$text);
}

function paylist_manual_release_row(mysqli $db, $logId, $lock = false) {
    // Audit84 C3: tabel ikatan tidak terbaca bukan "tidak ada
    // ikatan" — lempar fail-closed agar tuple/ack tidak mengira
    // keadaan legacy bersih.
    $lid = (int)$logId;
    if (!$lock) {
        $rawErrno = 0;
        try {
            $sel = $db->prepare("SELECT id, account, log_id, payment_id, evidence_key, bound_by, provider, amount, action, consumed_at, idtrx FROM paylist_manual_releases WHERE log_id = ? LIMIT 1");
            if ($sel !== false) {
                $sel->bind_param('i', $lid);
                if ($sel->execute()) {
                    $row = $sel->get_result()->fetch_assoc();
                    $sel->close();
                    return $row ?: null;
                }
                $rawErrno = paylist_db_error_errno($db, $sel);
                $sel->close();
            } else {
                $rawErrno = paylist_db_error_errno($db);
            }
        } catch (Throwable $e) {
            $rawErrno = paylist_db_error_errno($db, null, $e);
        }
        if (!paylist_db_permission_denied_errno($rawErrno)) {
            throw new RuntimeException('ikatan pelepasan mentah tidak terbaca bukan penolakan izin (errno ' . $rawErrno . ') — fail-closed, tanpa fallback view (audit102-R1)');
        }
        // Audit101-A principal notify: evidence_key mentah
        // tidak ter-grant; status via view proyeksi hash.
        // Pemanggil tulis/kunci ($lock) TIDAK memakai view.
        $sel = $db->prepare("SELECT id, account, log_id, payment_id, evidence_sha256, bound_by, provider, amount, action, consumed_at, idtrx FROM paylist_notify_release_status WHERE log_id = ? LIMIT 1");
        if ($sel === false) throw new RuntimeException('ikatan pelepasan manual tidak dapat disiapkan — fail-closed');
        $sel->bind_param('i', $lid);
        if (!$sel->execute()) { $sel->close(); throw new RuntimeException('ikatan pelepasan manual tidak terbaca — fail-closed'); }
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$row) return null;
        $row['evidence_key'] = null;
        return $row;
    }
    $sel = $db->prepare("SELECT id, account, log_id, payment_id, evidence_key, bound_by, provider, amount, action, consumed_at, idtrx FROM paylist_manual_releases WHERE log_id = ? LIMIT 1 FOR UPDATE");
    if ($sel === false) throw new RuntimeException('ikatan pelepasan manual tidak dapat disiapkan — fail-closed');
    $sel->bind_param('i', $lid);
    if (!$sel->execute()) { $sel->close(); throw new RuntimeException('ikatan pelepasan manual tidak terbaca — fail-closed'); }
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}

// Mengembalikan id log pemilik klaim yang berkonflik, atau null bila
// apply log ini atas nominal ini boleh jalan. Membaca klaim durable +
// baris log ter-apply lama (pra-migrasi A37 / klaim belum ter-backfill)
// dengan aturan konflik yang sama. Tabel klaim hilang = fail-closed
// (konflik semu -1) kecuali pelepasan manual untuk log ini ada.
function paylist_spent_claim_conflict(mysqli $db, $amount, $ref, $logId, $account = null) {
    $amount = (int)$amount; $logId = (int)$logId;
    $account = $account === null ? paylist_evidence_account() : (string)$account;
    if ($amount <= 0) return -1;
    $ref = ($ref === null || $ref === '') ? null : (string)$ref;
    // Audit38: pelepasan manual hanya melewati konflik bila nominalnya
    // cocok dan belum terkonsumsi; baris pelepasan basi/terkonsumsi/
    // beda nominal TIDAK membuka jalan. Tabel pelepasan tidak terbaca
    // = fail-closed (-1), bukan dianggap tidak ada pelepasan.
    try {
        // Audit101-A: helper yang sama dengan matcher
        // (tabel mentah untuk writer, view hash untuk
        // principal notify); gagal baca = -1 fail-closed.
        $relRow = paylist_manual_release_row($db, $logId);
    } catch (Throwable $e) {
        return -1;
    }
    if ($relRow) {
        if ((int)$relRow['amount'] === $amount && $relRow['consumed_at'] === null) return null;
        return -1; // pelepasan tidak berlaku untuk nominal/keadaan ini
    }
    // Audit38: query konflik TERARAH tanpa LIMIT 50. Bentuk lama
    // memindai 50 klaim pertama lalu melewati referensi berbeda:
    // sesudah >50 pembayaran bereferensi berbeda bernominal sama,
    // klaim noref/manual di urutan ke-51+ tidak terlihat dan replay
    // tanpa referensi lolos. Predikat konflik kini di SQL, LIMIT 1.
    try {
        if ($ref !== null) {
            $sel = $db->prepare("SELECT log_id FROM paylist_spent_claims WHERE account = ? AND amount = ? AND log_id <> ? AND NOT (receipt_ref IS NOT NULL AND receipt_ref <> '' AND receipt_ref <> ? AND identity_key LIKE 'ref:%') ORDER BY claimed_at ASC, log_id ASC LIMIT 1");
            $sel->bind_param('siis', $account, $amount, $logId, $ref);
        } else {
            $sel = $db->prepare("SELECT log_id FROM paylist_spent_claims WHERE account = ? AND amount = ? AND log_id <> ? ORDER BY claimed_at ASC, log_id ASC LIMIT 1");
            $sel->bind_param('sii', $account, $amount, $logId);
        }
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if ($row) return (int)$row['log_id'];
    } catch (Throwable $e) {
        return -1; // tabel klaim tidak tersedia: karantina, bukan lolos
    }
    // Jalur lama: pembayaran ter-apply sebelum tabel klaim ada (atau
    // klaimnya belum ter-backfill) tetap menahan dengan aturan sama,
    // juga terarah tanpa LIMIT 50 (Audit38).
    try {
        if ($ref !== null) {
            $sel = $db->prepare("SELECT id FROM paylist_log WHERE id <> ? AND amount = ? AND match_status = 'matched' AND applied_at IS NOT NULL AND NOT (receipt_ref IS NOT NULL AND receipt_ref <> '' AND receipt_ref <> ?) ORDER BY applied_at ASC, id ASC LIMIT 1");
            $sel->bind_param('iis', $logId, $amount, $ref);
        } else {
            $sel = $db->prepare("SELECT id FROM paylist_log WHERE id <> ? AND amount = ? AND match_status = 'matched' AND applied_at IS NOT NULL ORDER BY applied_at ASC, id ASC LIMIT 1");
            $sel->bind_param('ii', $logId, $amount);
        }
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if ($row) return (int)$row['id'];
    } catch (Throwable $e) {
        return -1;
    }
    return null;
}

// Klaim spent atomik. WAJIB dipanggil di dalam transaksi apply:
// baris kunci nominal (FOR UPDATE) menyerikan apply bersamaan, klaim
// + pemasukan + applied_at commit/rollback bersama. Mengembalikan
// [true, null] atau [false, pesan penolakan].
function paylist_claim_spent(mysqli $db, $logId, $amount, $ref, $paymentId, $idtrx, $title = '', $text = '', $account = null) {
    $logId = (int)$logId; $amount = (int)$amount; $paymentId = (int)$paymentId;
    $account = $account === null ? paylist_evidence_account() : (string)$account;
    $ref = ($ref === null || $ref === '') ? null : (string)$ref;
    if ($amount <= 0) {
        return [false, 'klaim spent ditolak: nominal tidak ada — identitas pembayaran kurang, dikarantina untuk tinjauan operator'];
    }
    try {
        paylist_amount_lock_acquire($db, $amount);
    } catch (Throwable $e) {
        // Audit39 P0: deadlock 1213 / lock-wait 1205 saat baris kunci
        // nominal pertama kali lahir bersamaan BUKAN tabel hilang.
        // Audit40: errno 1020 (ER_CHECKREAD) juga retryable — SELECT
        // penjaga ledger manual di apply membuka snapshot baca sebelum
        // klaim, jadi INSERT kunci yang menunggu pemegang lain commit
        // berakhir "Record has changed since last read; try restarting
        // transaction", bukan 1205.
        // Tandai eksplisit agar apply mengulang transaksi utuh
        // (terbatas, idempoten) dan, bila tetap gagal, menahan baris
        // secara durable+terlihat — bukan pembayaran hilang.
        $errnoDl = (int)$e->getCode();
        if ($errnoDl === 1213 || $errnoDl === 1205 || $errnoDl === 1020) {
            return [false, 'klaim spent deadlock-' . $errnoDl . ': kunci nominal bertabrakan — pelunasan ditahan untuk retry terbatas'];
        }
        return [false, 'klaim spent gagal: tabel klaim tidak tersedia (' . get_class($e) . ') — pelunasan ditahan, periksa manual'];
    }
    $conflict = paylist_spent_claim_conflict($db, $amount, $ref, $logId, $account);
    if ($conflict !== null) {
        $who = $conflict > 0 ? 'log #' . $conflict : 'pembayaran sebelumnya';
        return [false, 'klaim spent: nominal ini sudah diklaim ' . $who . ' pada akun yang sama — diduga pembayaran ganda/replay, pelunasan ditahan; lepas manual berbukti bila memang pembayaran berbeda'];
    }
    $release = paylist_manual_release_row($db, $logId, true);
    if ($release !== null) {
        if ((int)$release['payment_id'] !== $paymentId) {
            return [false, 'klaim spent: pelepasan manual log ini terikat ke payment #' . (int)$release['payment_id'] . ', bukan payment #' . $paymentId . ' — pelunasan ditahan'];
        }
        // Konsumsi atomik di transaksi apply ini: ikatan event tertahan
        // ke ledger manual (idtrx pemasukan) commit bersama pemasukan.
        $upd = $db->prepare("UPDATE paylist_manual_releases SET consumed_at = NOW(), idtrx = ? WHERE log_id = ? AND payment_id = ? AND consumed_at IS NULL");
        $idtrxStr = (string)$idtrx;
        $upd->bind_param('sii', $idtrxStr, $logId, $paymentId);
        $upd->execute();
        $consumed = $upd->affected_rows === 1;
        $upd->close();
        if (!$consumed) {
            $again = paylist_manual_release_row($db, $logId);
            if (!$again || $again['consumed_at'] === null || (string)($again['idtrx'] ?? '') !== (string)$idtrx) {
                return [false, 'klaim spent: pelepasan manual sudah dikonsumsi untuk ledger lain — pelunasan ditahan'];
            }
        }
        $identityKey = 'manual:' . (string)$release['evidence_key'];
    } else {
        $identityKey = $ref !== null ? 'ref:' . $ref : 'noref';
    }
    $fpHash = paylist_spent_fingerprint_hash($title, $text);
    $ins = $db->prepare("INSERT IGNORE INTO paylist_spent_claims (account, amount, identity_key, receipt_ref, fingerprint_hash, log_id, payment_id, idtrx) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $idtrxStr = (string)$idtrx;
    $ins->bind_param('sisssiis', $account, $amount, $identityKey, $ref, $fpHash, $logId, $paymentId, $idtrxStr);
    $ins->execute();
    $inserted = $ins->affected_rows === 1;
    $ins->close();
    if (!$inserted) {
        $sel = $db->prepare("SELECT log_id FROM paylist_spent_claims WHERE account = ? AND amount = ? AND identity_key = ? LIMIT 1");
        $sel->bind_param('sis', $account, $amount, $identityKey);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$row || (int)$row['log_id'] !== $logId) {
            $who = $row ? 'log #' . (int)$row['log_id'] : 'pembayaran sebelumnya';
            return [false, 'klaim spent: nominal ini sudah diklaim ' . $who . ' pada akun yang sama — pelunasan ditahan, periksa manual'];
        }
    }
    return [true, null];
}

// Membuat ikatan pelepasan manual (di dalam transaksi pemanggil,
// sesudah paylist_bind_evidence sukses). Idempoten untuk log+payment+
// bukti yang sama; bukti/log yang sama untuk tujuan lain ditolak.
function paylist_manual_release_create(mysqli $db, $logId, $paymentId, $evidenceKey, $oleh, $provider, $amount, $action) {
    $account = paylist_evidence_account();
    $ins = $db->prepare("INSERT INTO paylist_manual_releases (account, log_id, payment_id, evidence_key, bound_by, provider, amount, action) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $ins->bind_param('siisssis', $account, $logId, $paymentId, $evidenceKey, $oleh, $provider, $amount, $action);
    $ok = false; $errno = 0;
    try {
        $ok = $ins->execute();
        if (!$ok) $errno = (int)$ins->errno;
    } catch (Throwable $e) {
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
        else throw $e;
    }
    $ins->close();
    if ($ok) return [true, ''];
    if ($errno === 1062) {
        $row = paylist_manual_release_row($db, $logId);
        if ($row && (string)$row['account'] === $account
            && (int)$row['payment_id'] === (int)$paymentId
            && (string)$row['evidence_key'] === (string)$evidenceKey
            && (string)$row['bound_by'] === (string)$oleh
            && (string)$row['provider'] === (string)$provider
            && (int)$row['amount'] === (int)$amount
            && (string)$row['action'] === (string)$action) {
            return [true, ''];
        }
        return [false, 'pelepasan manual log ini sudah terikat tuple berbeda — ditolak (audit84 C3)'];
    }
    return [false, 'gagal membuat ikatan pelepasan manual (errno ' . $errno . ') — ditolak'];
}

function paylist_resolve_spent(mysqli $db, $logId, $oleh, $buktiRef, $paymentId, $provider = '', $paidAt = '') {
    $logId = (int)$logId;
    $paymentId = (int)$paymentId;
    $oleh = mb_substr(trim((string)$oleh), 0, 64);
    $buktiFull = trim((string)$buktiRef);
    $out = ['ok' => false, 'log_id' => $logId, 'mode' => 'resolve', 'before' => null, 'after' => null, 'applied' => false, 'note' => ''];
    [$provider, $evKey84, $err84] = paylist_release_validate_input($oleh, $buktiFull, $provider, $paidAt);
    if ($err84 !== null) { $out['note'] = $err84 . ' — resolve ditolak'; return $out; }
    $paidAt = trim((string)$paidAt);
    if ($paymentId <= 0) {
        $out['note'] = 'proforma tujuan wajib dipilih — resolve ditolak';
        return $out;
    }
    // Audit85: web own-billing TIDAK bypass — release hanya
    // lewat satu otoritas eksklusif (lock check-through-commit
    // + pin DB + aktor terdaftar + audit fsync sebelum kredit)
    // atau ditolak nol kredit.
    require_once __DIR__ . '/release_authority.php';
    if (!paylist_release_authority_active()) {
        return paylist_release_authority_run($db, [
            'actor' => $oleh, 'evidence' => $buktiFull,
            'provider' => $provider, 'paid_at' => $paidAt,
            'log_id' => $logId, 'payment_id' => $paymentId,
            'action' => 'resolve', 'result_base' => $out,
        ], function ($destConn) use ($logId, $oleh, $buktiFull, $paymentId, $provider, $paidAt) {
            return paylist_resolve_spent($destConn, $logId, $oleh, $buktiFull, $paymentId, $provider, $paidAt);
        });
    }

    $cid = '';
    $db->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
    $db->begin_transaction();
    try {
        c2_fence_check_commit();
        $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_payment, applied_at, spent_of_log_id, apply_note FROM paylist_log WHERE id = ? FOR UPDATE");
        $sel->bind_param('i', $logId);
        $sel->execute();
        $log = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$log) { $db->rollback(); $out['note'] = 'log tidak ditemukan'; return $out; }
        $out['before'] = $log['match_status'];
        $out['after'] = $log['match_status'];
        if ($log['applied_at'] !== null) {
            [$aOk, $aNote] = paylist_release_applied_check($db, $log, $paymentId, $oleh, $provider, $evKey84, $paidAt);
            $db->rollback();
            $out['ok'] = $aOk; $out['applied'] = $aOk; $out['note'] = $aNote;
            return $out;
        }
        if (paylist_log_is_disbursement($db, $logId)) {
            $db->rollback();
            $out['note'] = 'notifikasi pencairan dana (non-pembayaran) — resolve ditolak (audit80)';
            return $out;
        }
        if (empty($log['spent_of_log_id'])) {
            $db->rollback();
            $out['note'] = 'baris tidak bertanda spent — gunakan re-match biasa';
            return $out;
        }
        $pf = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, kode_unik, status, waktu FROM payment WHERE id = ? FOR UPDATE");
        $pf->bind_param('i', $paymentId);
        $pf->execute();
        $prof = $pf->get_result()->fetch_assoc();
        $pf->close();
        if (!$prof) { $db->rollback(); $out['note'] = 'proforma tujuan tidak ditemukan'; return $out; }
        $cid = (string)$prof['id_pelanggan'];
        // Audit84 C1: transisi bersama no-rebind + tuple atomik.
        [$rOk, $rNote] = paylist_release_reserve_common($db, $log, $prof, 'resolve', $oleh, $buktiFull, $provider, $evKey84, $paidAt);
        if (!$rOk) { $db->rollback(); $out['note'] = $rNote; return $out; }
        c2_fence_check_commit();
        paylist_release_authority_commit($db);
    } catch (PaylistCommitUnknownException $e) {
        $out['ok'] = false; $out['applied'] = null;
        $out['commit_status'] = 'UNKNOWN';
        $out['authority_decision'] = 'UNKNOWN_COMMIT';
        $out['note'] = 'UNKNOWN commit pelepasan: ' . $e->getMessage();
        return $out;
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $ignored) {}
        $out['note'] = 'gagal: ' . $e->getMessage();
        return $out;
    }
    $out['after'] = 'matched';
    $out['id_pelanggan'] = $cid;
    $out['payment'] = $paymentId;
    [$applied, $applyNote] = paylist_release_apply_with_reconcile($db, $logId, $paymentId, $oleh, $provider, $evKey84, $paidAt, $cid);
    $out['applied'] = $applied;
    $out['note'] = $applied === null ? 'UNKNOWN commit resolve: ' . mb_substr($applyNote, 0, 220) : ($applied ? 'resolve + dilunasi' : 'resolve terikat tuple, pelunasan dilewati: ' . mb_substr($applyNote, 0, 220));
    if ($applied === null) { $out['commit_status'] = 'UNKNOWN'; $out['authority_decision'] = 'UNKNOWN_COMMIT'; }
    try {
        $sel2 = $db->prepare("SELECT match_status, applied_at, apply_note, rematch_count, last_rematch_at, rematched_by FROM paylist_log WHERE id = ?");
        $sel2->bind_param('i', $logId);
        $sel2->execute();
        $akhir = $sel2->get_result()->fetch_assoc();
        $sel2->close();
        if ($akhir) {
            $out['after'] = $akhir['match_status'];
            $out['applied_at'] = $akhir['applied_at'];
            $out['apply_note'] = $akhir['apply_note'];
            $out['rematch_count'] = (int)$akhir['rematch_count'];
            $out['last_rematch_at'] = $akhir['last_rematch_at'];
            $out['rematched_by'] = $akhir['rematched_by'];
        }
    } catch (Throwable $e) { /* baca ulang gagal tidak membatalkan hasil */ }
    $out['ok'] = !empty($out['applied']);
    return $out;
}

/**
 * Force-match / link-and-close VERSI SEMPIT (keputusan owner 30 Nov 2026
 * butir (d)) untuk baris `ambiguous` atau `logged`: operator menunjuk
 * SATU proforma dari himpunan kandidat nominal saat ini, dengan
 * referensi bukti (konfirmasi pembayar / id transaksi merchant-bank)
 * WAJIB tercatat. Nominal saja bukan identitas — bukti + pilihan
 * operator + audit kandidat yang membuat penautan ini sah.
 *
 * Penolakan (baris tidak berubah): bukti kosong; proforma tidak
 * dipilih; baris tidak ditemukan / sudah diterapkan / bertanda spent
 * (jalurnya resolve tertaut) / sudah matched; proforma tujuan bukan
 * kandidat nominal ini; proforma tujuan tidak lagi UNPAID/berkode.
 *
 * Sukses: baris menjadi matched ke proforma pilihan, daftar kandidat
 * lengkap + bukti + operator tertulis di apply_note, kolom audit
 * re-match terstempel, lalu pelunasan lewat paylist_apply_payment yang
 * sama. Kandidat lain TIDAK disentuh. Idempoten: panggilan kedua
 * ditolak oleh cek applied_at.
 */
function paylist_force_match(mysqli $db, $logId, $oleh, $buktiRef, $paymentId, $provider = '', $paidAt = '') {
    $logId = (int)$logId;
    $paymentId = (int)$paymentId;
    $oleh = mb_substr(trim((string)$oleh), 0, 64);
    $buktiFull = trim((string)$buktiRef);
    $out = ['ok' => false, 'log_id' => $logId, 'mode' => 'forcematch', 'before' => null, 'after' => null, 'applied' => false, 'note' => ''];
    [$provider, $evKey84, $err84] = paylist_release_validate_input($oleh, $buktiFull, $provider, $paidAt);
    if ($err84 !== null) { $out['note'] = $err84 . ' — force-match ditolak'; return $out; }
    $paidAt = trim((string)$paidAt);
    if ($paymentId <= 0) {
        $out['note'] = 'proforma tujuan wajib dipilih — force-match ditolak';
        return $out;
    }
    // Audit85: web own-billing TIDAK bypass — release hanya
    // lewat satu otoritas eksklusif (lock check-through-commit
    // + pin DB + aktor terdaftar + audit fsync sebelum kredit)
    // atau ditolak nol kredit.
    require_once __DIR__ . '/release_authority.php';
    if (!paylist_release_authority_active()) {
        return paylist_release_authority_run($db, [
            'actor' => $oleh, 'evidence' => $buktiFull,
            'provider' => $provider, 'paid_at' => $paidAt,
            'log_id' => $logId, 'payment_id' => $paymentId,
            'action' => 'forcematch', 'result_base' => $out,
        ], function ($destConn) use ($logId, $oleh, $buktiFull, $paymentId, $provider, $paidAt) {
            return paylist_force_match($destConn, $logId, $oleh, $buktiFull, $paymentId, $provider, $paidAt);
        });
    }

    $cid = '';
    $kandidatIds = [];
    $db->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
    $db->begin_transaction();
    try {
        c2_fence_check_commit();
        $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_payment, applied_at, spent_of_log_id, source_pkg, raw_title, raw_text, notif_time, receipt_ref, apply_note FROM paylist_log WHERE id = ? FOR UPDATE");
        $sel->bind_param('i', $logId);
        $sel->execute();
        $log = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$log) { $db->rollback(); $out['note'] = 'log tidak ditemukan'; return $out; }
        $out['before'] = $log['match_status'];
        $out['after'] = $log['match_status'];
        if ($log['applied_at'] !== null) {
            [$aOk, $aNote] = paylist_release_applied_check($db, $log, $paymentId, $oleh, $provider, $evKey84, $paidAt);
            $db->rollback();
            $out['ok'] = $aOk; $out['applied'] = $aOk; $out['note'] = $aNote;
            return $out;
        }
        if (paylist_log_is_disbursement($db, $logId)) {
            $db->rollback();
            $out['note'] = 'notifikasi pencairan dana (non-pembayaran) — force-match ditolak (audit80)';
            return $out;
        }
        if (!empty($log['spent_of_log_id'])) {
            $db->rollback();
            $out['note'] = 'baris spent — gunakan resolve tertaut, bukan force-match';
            return $out;
        }
        // Penjaga x4c/D20/A37: force-match bukan jalan pintas baris
        // tertahan dugaan; pelepasan manual berbukti jalurnya.
        if (empty($log['receipt_ref'])) {
            $refFm = paylist_receipt_ref((string)($log['source_pkg'] ?? ''), (string)($log['raw_title'] ?? ''), (string)($log['raw_text'] ?? ''));
            if ($refFm === null) {
                $x4cFm = paylist_x4c_source($db, $log);
                if ($x4cFm !== null) {
                    $db->rollback();
                    $out['note'] = 'diduga repost GoPay >72 jam (notif_time sama dengan pembayaran log #' . $x4cFm . ' yang sudah terpakai) — force-match ditolak; lunasi manual di finance bila memang pembayaran berbeda';
                    return $out;
                }
                $d20Fm = paylist_durable_spent_source($db, $log);
                if ($d20Fm !== null) {
                    $db->rollback();
                    $out['note'] = 'diduga pembayaran ganda (D20): sidik sama dengan pembayaran log #' . $d20Fm . ' yang sudah diterapkan di luar jendela 72 jam — force-match ditolak; lunasi manual di finance atau lepas-manual berbukti bila memang pembayaran berbeda';
                    return $out;
                }
                $a37Fm = paylist_spent_claim_conflict($db, (int)$log['amount'], $refFm, $logId);
                if ($a37Fm !== null) {
                    $db->rollback();
                    $out['note'] = 'diduga pembayaran ganda (A37 klaim spent): nominal sudah diklaim ' . ($a37Fm > 0 ? 'log #' . $a37Fm : 'pembayaran sebelumnya') . ' — force-match ditolak; gunakan lepas-manual berbukti bila memang pembayaran berbeda';
                    return $out;
                }
            }
        }
        if (!in_array((string)$log['match_status'], ['ambiguous', 'logged', 'matched'], true)) {
            $db->rollback();
            $out['note'] = 'force-match hanya untuk baris ambiguous/logged/matched terikat — status kini ' . $log['match_status'];
            return $out;
        }
        $hits = paylist_find_candidates($db, (int)$log['amount']);
        foreach ($hits as $h) $kandidatIds[] = (int)$h['id'];
        // Retry tuple tereservasi: kandidat bisa berubah sesudah
        // reservasi; ikatan persis tujuan tetap boleh melanjutkan
        // tuple yang sama (validasi tuple di transisi bersama).
        $isRetryBound = (string)$log['match_status'] === 'matched'
            && (int)($log['matched_id_payment'] ?? 0) === $paymentId;
        if (!in_array($paymentId, $kandidatIds, true) && !$isRetryBound) {
            $db->rollback();
            $out['note'] = 'proforma tujuan bukan kandidat nominal ini (kandidat: ' . implode(',', $kandidatIds) . ') — force-match ditolak';
            return $out;
        }
        $sp = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, status, kode_unik, waktu FROM payment WHERE id = ? FOR UPDATE");
        $sp->bind_param('i', $paymentId);
        $sp->execute();
        $prof = $sp->get_result()->fetch_assoc();
        $sp->close();
        if (!$prof) { $db->rollback(); $out['note'] = 'proforma tujuan tidak ditemukan — force-match ditolak'; return $out; }
        $cid = (string)$prof['id_pelanggan'];
        // Audit84 C1: transisi bersama no-rebind + tuple atomik;
        // daftar kandidat masuk tuple JSON (bukan catatan bebas).
        [$rOk, $rNote] = paylist_release_reserve_common($db, $log, $prof, 'forcematch', $oleh, $buktiFull, $provider, $evKey84, $paidAt, $kandidatIds);
        if (!$rOk) { $db->rollback(); $out['note'] = $rNote; return $out; }
        c2_fence_check_commit();
        paylist_release_authority_commit($db);
    } catch (PaylistCommitUnknownException $e) {
        $out['ok'] = false; $out['applied'] = null;
        $out['commit_status'] = 'UNKNOWN';
        $out['authority_decision'] = 'UNKNOWN_COMMIT';
        $out['note'] = 'UNKNOWN commit pelepasan: ' . $e->getMessage();
        return $out;
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $ignored) {}
        $out['note'] = 'gagal: ' . $e->getMessage();
        return $out;
    }
    $out['after'] = 'matched';
    $out['id_pelanggan'] = $cid;
    $out['payment'] = $paymentId;
    $out['candidates'] = $kandidatIds;
    [$applied, $applyNote] = paylist_release_apply_with_reconcile($db, $logId, $paymentId, $oleh, $provider, $evKey84, $paidAt, $cid);
    $out['applied'] = $applied;
    $out['note'] = $applied === null ? 'UNKNOWN commit force-match: ' . mb_substr($applyNote, 0, 220) : ($applied ? 'force-match + dilunasi' : 'force-match terikat tuple, pelunasan dilewati: ' . mb_substr($applyNote, 0, 220));
    if ($applied === null) { $out['commit_status'] = 'UNKNOWN'; $out['authority_decision'] = 'UNKNOWN_COMMIT'; }
    try {
        $sel2 = $db->prepare("SELECT match_status, applied_at, apply_note, rematch_count, last_rematch_at, rematched_by FROM paylist_log WHERE id = ?");
        $sel2->bind_param('i', $logId);
        $sel2->execute();
        $akhir = $sel2->get_result()->fetch_assoc();
        $sel2->close();
        if ($akhir) {
            $out['after'] = $akhir['match_status'];
            $out['applied_at'] = $akhir['applied_at'];
            $out['apply_note'] = $akhir['apply_note'];
            $out['rematch_count'] = (int)$akhir['rematch_count'];
            $out['last_rematch_at'] = $akhir['last_rematch_at'];
            $out['rematched_by'] = $akhir['rematched_by'];
        }
    } catch (Throwable $e) { /* baca ulang gagal tidak membatalkan hasil */ }
    $out['ok'] = !empty($out['applied']);
    return $out;
}


// Pelepasan manual A37 untuk baris tertahan dugaan (D20/x4c/klaim
// spent nominal): jalan pemulihan operator terautentikasi yang
// SEBENARNYA (endpoint paylist_rematch.php action=manual-release:
// sesi admin + CSRF + role administrator/super administrator).
// Berbeda dari force-match yang MENOLAK baris tertahan: di sini
// operator menyatakan pembayaran ini memang berbeda, dengan bukti
// unik wajib. Ikatan bukti (paylist_evidence_bindings) + ikatan
// pelepasan (paylist_manual_releases) + transisi matched ditulis
// dalam SATU transaksi; konsumsi ikatan + klaim spent manual +
// pemasukan (ledger) commit atomik di transaksi apply. Aktor, bukti,
// provider tercatat di ikatan dan apply_note akhir. Bukti yang sama
// tidak bisa dipakai ulang; rematch sesudah lunas ditolak.
function paylist_manual_release(mysqli $db, $logId, $oleh, $buktiRef, $paymentId, $provider = '', $paidAt = '') {
    $logId = (int)$logId;
    $paymentId = (int)$paymentId;
    $oleh = mb_substr(trim((string)$oleh), 0, 64);
    $buktiFull = trim((string)$buktiRef);
    $out = ['ok' => false, 'log_id' => $logId, 'mode' => 'manual-release', 'before' => null, 'after' => null, 'applied' => false, 'note' => ''];
    [$provider, $evKey84, $err84] = paylist_release_validate_input($oleh, $buktiFull, $provider, $paidAt);
    if ($err84 !== null) { $out['note'] = $err84 . ' — pelepasan manual ditolak'; return $out; }
    $paidAt = trim((string)$paidAt);
    if ($paymentId <= 0) { $out['note'] = 'proforma tujuan wajib dipilih — pelepasan manual ditolak'; return $out; }
    // Audit85: web own-billing TIDAK bypass — release hanya
    // lewat satu otoritas eksklusif (lock check-through-commit
    // + pin DB + aktor terdaftar + audit fsync sebelum kredit)
    // atau ditolak nol kredit.
    require_once __DIR__ . '/release_authority.php';
    if (!paylist_release_authority_active()) {
        return paylist_release_authority_run($db, [
            'actor' => $oleh, 'evidence' => $buktiFull,
            'provider' => $provider, 'paid_at' => $paidAt,
            'log_id' => $logId, 'payment_id' => $paymentId,
            'action' => 'manual-release', 'result_base' => $out,
        ], function ($destConn) use ($logId, $oleh, $buktiFull, $paymentId, $provider, $paidAt) {
            return paylist_manual_release($destConn, $logId, $oleh, $buktiFull, $paymentId, $provider, $paidAt);
        });
    }

    $cid = '';
    $db->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
    $db->begin_transaction();
    try {
        c2_fence_check_commit();
        // Audit84 C1: ikatan karantina WAJIB dibaca terkunci di
        // jalur web juga (sebelumnya manual-release tidak mengambil
        // matched_id_payment/matched_id_pelanggan sama sekali).
        $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_payment, applied_at, spent_of_log_id, apply_note FROM paylist_log WHERE id = ? FOR UPDATE");
        $sel->bind_param('i', $logId);
        $sel->execute();
        $log = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$log) { $db->rollback(); $out['note'] = 'log tidak ditemukan'; return $out; }
        $out['before'] = $log['match_status'];
        $out['after'] = $log['match_status'];
        if ($log['applied_at'] !== null) {
            [$aOk, $aNote] = paylist_release_applied_check($db, $log, $paymentId, $oleh, $provider, $evKey84, $paidAt);
            $db->rollback();
            $out['ok'] = $aOk; $out['applied'] = $aOk; $out['note'] = $aNote;
            return $out;
        }
        if (paylist_log_is_disbursement($db, $logId)) {
            $db->rollback();
            $out['note'] = 'notifikasi pencairan dana (non-pembayaran) — pelepasan manual ditolak (audit80)';
            return $out;
        }
        if (!empty($log['spent_of_log_id'])) {
            $db->rollback();
            $out['note'] = 'baris spent — gunakan resolve tertaut, bukan pelepasan manual';
            return $out;
        }
        if (!in_array((string)$log['match_status'], ['logged', 'ambiguous', 'matched'], true)) {
            $db->rollback();
            $out['note'] = 'status ' . $log['match_status'] . ' tidak bisa dilepas manual';
            return $out;
        }
        $pf = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, kode_unik, status, waktu FROM payment WHERE id = ? FOR UPDATE");
        $pf->bind_param('i', $paymentId);
        $pf->execute();
        $prof = $pf->get_result()->fetch_assoc();
        $pf->close();
        if (!$prof) { $db->rollback(); $out['note'] = 'proforma tujuan tidak ditemukan'; return $out; }
        $cid = (string)$prof['id_pelanggan'];
        [$rOk, $rNote] = paylist_release_reserve_common($db, $log, $prof, 'manual-release', $oleh, $buktiFull, $provider, $evKey84, $paidAt);
        if (!$rOk) { $db->rollback(); $out['note'] = $rNote; return $out; }
        c2_fence_check_commit();
        paylist_release_authority_commit($db);
    } catch (PaylistCommitUnknownException $e) {
        $out['ok'] = false; $out['applied'] = null;
        $out['commit_status'] = 'UNKNOWN';
        $out['authority_decision'] = 'UNKNOWN_COMMIT';
        $out['note'] = 'UNKNOWN commit pelepasan: ' . $e->getMessage();
        return $out;
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $ignored) {}
        $out['note'] = 'gagal: ' . $e->getMessage();
        return $out;
    }
    $out['after'] = 'matched';
    $out['id_pelanggan'] = $cid;
    $out['payment'] = $paymentId;
    [$applied, $applyNote] = paylist_release_apply_with_reconcile($db, $logId, $paymentId, $oleh, $provider, $evKey84, $paidAt, $cid);
    $out['applied'] = $applied;
    $out['note'] = $applied === null ? 'UNKNOWN commit lepas-manual: ' . mb_substr($applyNote, 0, 220) : ($applied ? 'lepas-manual + dilunasi' : 'lepas-manual terikat tuple, pelunasan dilewati: ' . mb_substr($applyNote, 0, 220));
    if ($applied === null) { $out['commit_status'] = 'UNKNOWN'; $out['authority_decision'] = 'UNKNOWN_COMMIT'; }
    try {
        $sel2 = $db->prepare("SELECT match_status, applied_at, apply_note, rematch_count, last_rematch_at, rematched_by FROM paylist_log WHERE id = ?");
        $sel2->bind_param('i', $logId);
        $sel2->execute();
        $akhir = $sel2->get_result()->fetch_assoc();
        $sel2->close();
        if ($akhir) {
            $out['after'] = $akhir['match_status'];
            $out['applied_at'] = $akhir['applied_at'];
            $out['apply_note'] = $akhir['apply_note'];
            $out['rematch_count'] = (int)$akhir['rematch_count'];
            $out['last_rematch_at'] = $akhir['last_rematch_at'];
            $out['rematched_by'] = $akhir['rematched_by'];
        }
    } catch (Throwable $e) { /* baca ulang gagal tidak membatalkan hasil */ }
    $out['ok'] = !empty($out['applied']);
    return $out;
}

// Hook kode-birth (§4c): dipanggil dari member/payment.php TEPAT sesudah
// kode_unik berhasil diklaim untuk proforma ini (dan hanya bila klaim itu
// terjadi di request ini). Mencari baris `logged` yang nominalnya sama
// dengan nominal baru proforma (satu lookup berindeks idx_amount; kasus
// umum tidak ada baris menunggu) lalu me-re-match tiap baris itu dengan
// rematched_by = 'kode-birth'. Mengembalikan ringkasan; tidak pernah
// melempar — pemanggil membungkusnya try/catch agar render QR tak terganggu.
function paylist_kode_birth_rematch(mysqli $db, $paymentId, $kodeUnik) {
    $paymentId = (int)$paymentId;
    $kodeUnik = (int)$kodeUnik;
    $out = ['payment' => $paymentId, 'kode_unik' => $kodeUnik, 'expected' => null, 'checked' => 0, 'applied' => 0];
    $sel = $db->prepare("SELECT id, tagihan FROM payment WHERE id = ?");
    $sel->bind_param('i', $paymentId);
    $sel->execute();
    $prof = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$prof) { return $out; }
    $expected = paylist_expected_nominal(paylist_base_from_payment_row($prof), $kodeUnik);
    $out['expected'] = $expected;
    $q = $db->prepare("SELECT id FROM paylist_log WHERE amount = ? AND match_status = 'logged' AND applied_at IS NULL AND spent_of_log_id IS NULL ORDER BY id");
    $q->bind_param('i', $expected);
    $q->execute();
    $res = $q->get_result();
    $ids = [];
    while ($r = $res->fetch_assoc()) { $ids[] = (int)$r['id']; }
    $q->close();
    foreach ($ids as $id) {
        $out['checked']++;
        try {
            $rm = paylist_rematch_log($db, $id, 'kode-birth');
            if (!empty($rm['applied'])) { $out['applied']++; }
        } catch (Throwable $e) {
            error_log('C2 kode-birth rematch gagal (log ' . $id . '): ' . $e->getMessage());
        }
    }
    return $out;
}
