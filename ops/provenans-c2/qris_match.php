<?php
require_once __DIR__ . '/c2_fence.php';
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
 *   qris_expected_nominal($dasar, $kode) — rumus nominal, satu tempat.
 *   qris_find_candidates($db, $amount)   — kandidat yang nominalnya cocok.
 *   qris_match_notification($db, $logId) — jalankan matcher atas satu baris
 *       log dan tulis transisi statusnya. Dipakai notify.php (insert baru)
 *       dan qris_rematch_log().
 *   qris_rematch_log($db, $logId, $oleh) — algoritma re-match per §5 desain:
 *       kunci baris (FOR UPDATE), cocokkan ulang, stempel audit, lunasi
 *       bila cocok lewat qris_apply_payment() yang sudah ada.
 *   qris_kode_birth_rematch($db, $proformaId, $kodeUnik) — hook kode-birth
 *       (§4c): cocokkan ulang baris `logged` yang nominalnya sama dengan
 *       nominal baru proforma ini.
 *   qris_alokasi_kode_unik($db, $proformaId) — alokator kode unik terpusat
 *       (perbaikan alokasi opsi D, 29 Nov 2026): keputusan lahir /
 *       pertahankan / regenerasi legacy duplikat untuk satu proforma.
 *       Dipanggil titik penerbitan (kode lahir saat terbit) dan halaman
 *       bayar (jaring pengaman + regenerasi).
 *   qris_ambiguous_alert($db, $logId, $candidates) — alert kasus ambigu
 *       (keputusan C1 + (f) owner 30 Nov 2026: WA SAJA, email ditolak).
 *       Hook hanya MENGANTRIKAN alert (klaim atomik di qris_alert_outbox,
 *       UNIQUE log_id = satu alert per kasus); pengiriman WA dilakukan
 *       qris_alert_flush() SESUDAH matcher selesai, tidak pernah di dalam
 *       alur matcher. Notifikasi lokal Android tetap jangkar utama.
 *   qris_maybe_mark_loser($db, $logId) — penanda loser C3 bentuk A: baris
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
 * tanpa auto-sweep — re-match hanya dipicu operator (qris_rematch.php) atau
 * hook kode-birth, dan setiap re-match tercatat (rematch_count,
 * last_rematch_at, rematched_by).
 */

function qris_expected_nominal($dasar, $kode) {
    $dasarInt = (int)ceil((float)$dasar);
    return $dasarInt + (int)ceil($dasarInt * 0.007) + (int)$kode;
}

// Dasar nominal dari satu baris proforma, rumus yang sama dengan matcher
// (total_tagihan bila ada, bila tidak hitung ulang dari komponen).
function qris_base_from_proforma_row($row) {
    $base = (float)($row['total_tagihan'] ?? 0);
    if ($base <= 0) {
        $base = (float)$row['tagihan'] + (float)$row['addon'] + (float)$row['biaya_instalasi'] + (float)$row['pajak'] - (float)$row['diskon'];
    }
    return $base;
}

function qris_find_candidates(mysqli $db, $amount) {
    $amount = (int)$amount;
    // C6 (keputusan user 23 Nov 2026 21:13): kandidat = SEMUA proforma
    // UNPAID yang sudah berkode unik — disamakan dengan warganet
    // ("periksa semua tunggakan"). Sebelumnya hanya proforma TERBARU tiap
    // pelanggan (JOIN MAX(id) pada subquery), sehingga bayar tunggakan
    // lama tidak pernah cocok. Rumus nominal TIDAK berubah.
    $candSql = "SELECT p.id, p.id_pelanggan, p.tagihan, p.addon, p.biaya_instalasi,
                       p.pajak, p.diskon, p.total_tagihan, p.kode_unik
                FROM proforma p
                WHERE p.status = 'UNPAID' AND p.kode_unik IS NOT NULL";
    $hits = [];
    if ($res = $db->query($candSql)) {
        while ($row = $res->fetch_assoc()) {
            if (qris_expected_nominal(qris_base_from_proforma_row($row), (int)$row['kode_unik']) === $amount) {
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
// jendela, baris ditahan untuk operator (gagal-aman); di luar jendela,
// sidik yang sama dicocokkan normal. Jendela ini konstanta yang bisa
// disetel; mengubahnya mengubah cakupan tahan-otomatis, bukan kebenaran.
if (!defined('QRIS_REPOST_GUARD_WINDOW_HOURS')) {
    define('QRIS_REPOST_GUARD_WINDOW_HOURS', 72);
}

// Referensi transaksi provider dari teks notifikasi (keputusan D+B
// owner 1 Des 2026 12:57 — komentar keputusan PR #7 7302341725).
// ShopeePay Merchant menyertakan nomor transaksi otoritatif di teks
// ('... telah diterima pada transaksi 102157168550502758.'); GoPay
// Merchant tidak menyertakan referensi apa pun (terverifikasi dari
// sampel produksi). Referensi dinormalisasi berprefix provider agar
// cakupannya eksplisit. Null bila notifikasi tidak membawa referensi.
function qris_receipt_ref($pkg, $title, $text) {
    if (stripos((string)$pkg, 'shopeepay') !== false) {
        $hay = (string)$title . ' ' . (string)$text;
        if (preg_match('/transaksi\s+(\d{12,})/', $hay, $m)) {
            return 'shopee:' . $m[1];
        }
    }
    return null;
}

// Menghitung receipt_ref satu baris log dan menyimpannya bila kolomnya
// masih kosong. Idempoten. Dipanggil matcher + rematch agar setiap
// baris yang kelak diterapkan punya referensi tersimpan — prasyarat
// dedupe eksak. Mengembalikan referensi (atau null).
function qris_touch_receipt_ref(mysqli $db, $logId) {
    $logId = (int)$logId;
    $sel = $db->prepare("SELECT source_pkg, raw_title, raw_text, receipt_ref FROM qris_notif_log WHERE id = ?");
    $sel->bind_param('i', $logId);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$row) { return null; }
    if (!empty($row['receipt_ref'])) { return (string)$row['receipt_ref']; }
    $ref = qris_receipt_ref($row['source_pkg'] ?? '', $row['raw_title'] ?? '', $row['raw_text'] ?? '');
    if ($ref !== null) {
        $upd = $db->prepare("UPDATE qris_notif_log SET receipt_ref = ? WHERE id = ? AND receipt_ref IS NULL");
        $upd->bind_param('si', $ref, $logId);
        $upd->execute();
        $upd->close();
    }
    return $ref;
}

// Mencari pembayaran yang SUDAH diterapkan dengan sidik sama dan waktu
// tiba berdekatan (repost dari uang yang sama). Mengembalikan id baris
// pemenang atau null. $log wajib punya id/amount/raw_title/raw_text/
// received_at.
function qris_spent_source(mysqli $db, $log) {
    $w = $db->prepare("SELECT id FROM qris_notif_log WHERE id <> ? AND amount = ? AND raw_title = ? AND raw_text = ? AND match_status = 'matched' AND applied_at IS NOT NULL AND ABS(TIMESTAMPDIFF(HOUR, received_at, ?)) <= " . (int)QRIS_REPOST_GUARD_WINDOW_HOURS . " ORDER BY applied_at DESC LIMIT 1");
    $w->bind_param('iisss', $log['id'], $log['amount'], $log['raw_title'], $log['raw_text'], $log['received_at']);
    $w->execute();
    $row = $w->get_result()->fetch_assoc();
    $w->close();
    return $row ? (int)$row['id'] : null;
}

// Mengembalikan ['status' => matched|ambiguous|logged|not_found,
// 'candidates' => n, ...]. Untuk 'matched', 'transitioned' menandakan
// UPDATE berpenjaga benar-benar mengubah baris (false = aktor lain sudah
// mengubahnya lebih dulu). Fungsi ini TIDAK melunasi — pelunasan adalah
// urusan pemanggil (notify.php / qris_rematch_log).
function qris_match_notification(mysqli $db, $logId) {
    // RB-17: pemeriksaan fence di titik masuk — fase penjaga
    // di fungsi ini menulis (autocommit) SEBELUM transaksi;
    // tanpa penjaga di sini, request yang lolos guard HTTP
    // sebelum fence naik masih bisa menulis. Mengembalikan
    // array status yang sama dengan jalur 'tidak cocok'.
    try { c2_fence_check_commit(); } catch (RuntimeException $e) {
        return ['status' => 'logged', 'candidates' => 0, 'note' => 'gagal: ' . $e->getMessage()];
    }
    $logId = (int)$logId;
    $sel = $db->prepare("SELECT id, amount, match_status, applied_at, raw_title, raw_text, received_at, spent_of_log_id FROM qris_notif_log WHERE id = ?");
    $sel->bind_param('i', $logId);
    $sel->execute();
    $log = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$log) {
        return ['status' => 'not_found', 'candidates' => 0];
    }
    $amount = $log['amount'];
    if ($amount === null || (int)$amount <= 0) {
        return ['status' => 'logged', 'candidates' => 0, 'note' => 'tanpa nominal'];
    }
    // Penjaga repost: baris yang sudah ditandai terpakai tidak pernah
    // dicocokkan lagi; baris yang sidiknya sama dengan pembayaran yang
    // sudah diterapkan dan tiba berdekatan ditahan sebagai repost —
    // status logged + tanda terpakai + catatan untuk operator. Ikatan
    // matched lama (bila ada) dilepas agar tidak menggantung.
    if (!empty($log['spent_of_log_id'])) {
        return ['status' => 'logged', 'candidates' => 0, 'spent' => true, 'spent_of' => (int)$log['spent_of_log_id']];
    }
    // Dedupe eksak referensi (keputusan D): referensi yang sama dengan
    // baris yang SUDAH diterapkan adalah repost pasti — ditahan TANPA
    // jendela waktu, sebelum penjaga sidik di bawah berjalan.
    $ref = qris_touch_receipt_ref($db, $logId);
    if ($ref !== null) {
        $rq = $db->prepare("SELECT id FROM qris_notif_log WHERE id <> ? AND receipt_ref = ? AND match_status = 'matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 1");
        $rq->bind_param('is', $logId, $ref);
        $rq->execute();
        $srcRow = $rq->get_result()->fetch_assoc();
        $rq->close();
        if ($srcRow) {
            $spentOf = (int)$srcRow['id'];
            $note = 'repost referensi persis dari pembayaran log #' . $spentOf . ' yang sudah terpakai — ditahan; periksa manual';
            $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, spent_of_log_id = ?, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
            $upd->bind_param('isi', $spentOf, $note, $logId);
            $upd->execute();
            $held = $upd->affected_rows === 1;
            $upd->close();
            if ($held) {
                return ['status' => 'logged', 'candidates' => 0, 'spent' => true, 'spent_of' => $spentOf, 'via' => 'receipt_ref'];
            }
        }
    }
    // Penjaga watch (provenans A+): digit struk ini pernah
    // dilunasi manual oleh operator dengan provider LAIN — struk
    // otomatis yang asli tidak boleh melunasi kedua kalinya.
    // Ditahan sebagai DUGAAN (spent_of_log_id TIDAK ditulis):
    // baris tetap dapat diputuskan operator lewat rematch.
    if ($ref !== null && strpos($ref, 'shopee:') === 0) {
        $wrow = qris_evidence_watch_find($db, substr($ref, 7));
        if ($wrow && (int)$wrow['log_id'] !== $logId) {
            $note = 'digit struk ini sudah dilunasi manual via provider ' . $wrow['provider'] . ' (log #' . (int)$wrow['log_id'] . ') — struk otomatis ditahan sebagai dugaan bayar ganda; periksa manual';
            $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
            $upd->bind_param('si', $note, $logId);
            $upd->execute();
            $held = $upd->affected_rows === 1;
            $upd->close();
            if (!$held) {
                // Tahan harus idempoten: menulis catatan yang sama
                // persis menghasilkan affected_rows 0 — baris yang
                // masih belum diterapkan + logged tetap tertahan.
                $chkW = $db->prepare("SELECT match_status FROM qris_notif_log WHERE id = ? AND applied_at IS NULL");
                $chkW->bind_param('i', $logId);
                $chkW->execute();
                $rowW = $chkW->get_result()->fetch_assoc();
                $chkW->close();
                $held = $rowW && $rowW['match_status'] === 'logged';
            }
            if ($held) {
                return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'watch'];
            }
        }
    }
    // Jangkar serialisasi (audit 7416938417): tanam baris watch
    // 'auto' untuk digit struk ini SEBELUM pencocokan berjalan.
    // Kedatangan belakangan dari jalur mana pun menabrak PK
    // (digits, account) yang sama; konflik milik log lain berarti
    // digit ini sudah terkonsumsi — tahan sebagai dugaan.
    if ($ref !== null && strpos($ref, 'shopee:') === 0) {
        [$aOk, $aOwner] = qris_evidence_watch_add($db, substr($ref, 7), 'auto', $logId, 0);
        if (!$aOk && $aOwner) {
            $note = 'digit struk ini terkonsumsi log #' . (int)$aOwner['log_id'] . ' (provider ' . $aOwner['provider'] . ') — ditahan sebagai dugaan bayar ganda; periksa manual';
            $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
            $upd->bind_param('si', $note, $logId);
            $upd->execute();
            $held = $upd->affected_rows === 1;
            $upd->close();
            if ($held) {
                return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'watch-race'];
            }
        }
    }
    $spentOf = qris_spent_source($db, $log);
    if ($spentOf !== null) {
        $note = 'repost dari pembayaran log #' . $spentOf . ' yang sudah terpakai — ditahan; periksa manual';
        $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, spent_of_log_id = ?, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
        $upd->bind_param('isi', $spentOf, $note, $logId);
        $upd->execute();
        $held = $upd->affected_rows === 1;
        $upd->close();
        if ($held) {
            return ['status' => 'logged', 'candidates' => 0, 'spent' => true, 'spent_of' => $spentOf];
        }
    }
    $hits = qris_find_candidates($db, (int)$amount);
    if (count($hits) === 1) {
        $mid = (int)$hits[0]['id_pelanggan'];
        $mpf = (int)$hits[0]['id'];
        // Penjaga status: hanya baris yang masih logged/ambiguous/matched
        // dan belum diterapkan yang boleh bertransisi. 'matched' ikut
        // dijaga agar loser C3 (matched + belum diterapkan) bisa
        // dicocokkan ulang ke kandidat lain. Untuk insert baru (logged,
        // applied_at NULL) penjaga ini selalu lolos — perilaku sama persis
        // dengan UPDATE berdasarkan dedupe_key sebelumnya.
        $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'matched', matched_id_pelanggan = ?, matched_id_proforma = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
        $upd->bind_param('iii', $mid, $mpf, $logId);
        $upd->execute();
        $changed = $upd->affected_rows;
        $upd->close();
        return ['status' => 'matched', 'candidates' => 1, 'id_pelanggan' => $mid, 'proforma' => $mpf, 'transitioned' => $changed === 1];
    }
    if (count($hits) > 1) {
        // C1: kasus ambigu harus terlihat jelas — catat jumlah kandidat di
        // apply_note dan panggil titik hook alert (no-op sampai channel
        // diputuskan user). Hook hanya dipanggil bila benar-benar ada
        // transisi/perubahan (baris ambiguous yang di-re-match dengan
        // kandidat sama tidak memicu alert baru).
        $note = 'ambiguous: ' . count($hits) . ' kandidat — perlu keputusan operator';
        $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'ambiguous', apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
        $upd->bind_param('si', $note, $logId);
        $upd->execute();
        $changed = $upd->affected_rows;
        $upd->close();
        if ($changed === 1) {
            try { qris_ambiguous_alert($db, $logId, $hits); } catch (Throwable $e) { /* hook tidak boleh merusak matcher */ }
        }
        return ['status' => 'ambiguous', 'candidates' => count($hits)];
    }
    // 0 kandidat UNPAID. C3 bentuk B: periksa apakah nominal ini sama
    // dengan pembayaran yang sudah dilunasi — kalah berebut / bayar ganda.
    // Lookup berindeks pada amount, dibatasi 5 baris terbaru; pemenang
    // dicatat di apply_note agar operator langsung tahu ke mana nominal
    // ini pergi. Bila tidak ada pemenang, baris dibiarkan `logged` polos
    // (kasus C2: kode belum lahir / nominal tidak dikenal).
    $loserNoted = false;
    $w = $db->prepare("SELECT id, matched_id_proforma FROM qris_notif_log WHERE amount = ? AND match_status = 'matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 5");
    $w->bind_param('i', $amount);
    $w->execute();
    $wres = $w->get_result();
    $winner = null;
    while ($wr = $wres->fetch_assoc()) {
        if ($wr['matched_id_proforma'] !== null) { $winner = $wr; break; }
    }
    $w->close();
    if ($winner) {
        // Keputusan D+B (1 Des 2026): kecocokan NOMINAL SAJA bukan
        // identitas spent terkonfirmasi — baris hanya diberi catatan
        // dugaan dan spent_of_log_id TIDAK ditulis, sehingga baris
        // tetap bisa dicocokkan ulang / dilunasi hook kode-birth bila
        // ternyata pembayaran asli yang berbeda. (Sebelumnya cabang ini
        // menandai spent — semantik diturunkan sesuai keputusan owner
        // dan catatan auditor 7301206809.)
        $note = 'diduga bayar ganda / kalah berebut: nominal sama dengan pembayaran log #' . (int)$winner['id'] . ' yang melunasi proforma ' . (int)$winner['matched_id_proforma'] . ' — BELUM terkonfirmasi; periksa manual';
        $upd = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
        $upd->bind_param('si', $note, $logId);
        $upd->execute();
        $loserNoted = $upd->affected_rows === 1;
        $upd->close();
    }
    return ['status' => 'logged', 'candidates' => 0, 'loser_noted' => $loserNoted, 'suspected' => $winner ? true : false];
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
function qris_ambiguous_alert(mysqli $db, $logId, array $candidates) {
    // Keputusan (f) owner 30 Nov 2026: alert ambigu via WA SAJA (email
    // ditolak), satu pesan per kasus; notifikasi lokal HP tetap utama.
    // Fungsi ini berjalan di dalam alur matcher: ia TIDAK mengirim HTTP.
    // Ia hanya mengklaim + mengantrikan alert ke qris_alert_outbox
    // (UNIQUE(log_id) — klaim kedua untuk kasus yang sama gugur diam-diam),
    // pengiriman dilakukan qris_alert_flush() oleh pemanggil sesudah
    // matcher selesai. Konfigurasi di qris_alert_config baris pertama
    // (wa_number + enabled); tanpa konfigurasi / nonaktif: diam.
    $logId = (int)$logId;
    $cfg = $db->query("SELECT wa_number, enabled FROM qris_alert_config ORDER BY id ASC LIMIT 1");
    if (!$cfg || !($row = $cfg->fetch_assoc())) return;
    if ((int)$row['enabled'] !== 1) return;
    $waNumber = trim((string)$row['wa_number']);
    if ($waNumber === '') return;

    $sel = $db->prepare("SELECT amount FROM qris_notif_log WHERE id = ?");
    $sel->bind_param('i', $logId);
    $sel->execute();
    $log = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$log) return;

    $list = [];
    foreach ($candidates as $c) {
        $list[] = 'proforma ' . (int)($c['id'] ?? 0);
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
    $ins = $db->prepare("INSERT IGNORE INTO qris_alert_outbox (log_id, wa_number, message) VALUES (?, ?, ?)");
    $ins->bind_param('iss', $logId, $waNumber, $msg);
    $ins->execute();
    $ins->close();
}

/**
 * Kirim alert ambigu yang mengantre di qris_alert_outbox (maks 5 per
 * panggilan). Dipanggil notify.php / qris_rematch.php SESUDAH matcher
 * selesai — tidak pernah dari dalam matcher. Best-effort total: semua
 * kegagalan dicatat di baris outbox (attempts/last_error) dan fungsi ini
 * tidak pernah melempar. Keberhasilan dicatat juga ke tabel report,
 * sama seperti pengiriman WA lain di sistem ini.
 */
function qris_alert_claim(mysqli $db, $outboxId) {
    // Klaim atomik satu baris outbox; mengembalikan [token fencing,
    // attempts sesudah klaim], atau null bila baris sudah diklaim
    // flush lain. Percobaan dihitung AWET di klaim (audit
    // 7324097013): kenaikan attempts satu transaksi dengan klaim,
    // jadi crash di titik mana pun sesudah klaim tetap mengonsumsi
    // percobaan itu dan batas 5 tidak bisa dilewati crash berulang.
    $token = bin2hex(random_bytes(16));
    $claim = $db->prepare("UPDATE qris_alert_outbox SET status = 'sending', claimed_at = NOW(), claim_token = ?, attempts = attempts + 1 WHERE id = ? AND status = 'pending'");
    $claim->bind_param('si', $token, $outboxId);
    $claim->execute();
    $ok = $claim->affected_rows === 1;
    $claim->close();
    if (!$ok) return null;
    $sel = $db->prepare("SELECT attempts FROM qris_alert_outbox WHERE id = ?");
    $sel->bind_param('i', $outboxId);
    $sel->execute();
    $att = $sel->get_result()->fetch_assoc();
    $sel->close();
    return [$token, $att ? (int)$att['attempts'] : 0];
}

function qris_alert_send(array $row) {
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

function qris_alert_finalize(mysqli $db, $outboxId, $token, $attempts, $messageId, $err, $waNumber, $message) {
    // Finalkan baris HANYA bila klaim masih milik token ini
    // (fencing): pengirim basi yang terhenti melewati ambang reaper
    // lalu bangun sesudah baris diklaim ulang flush lain akan gagal
    // di sini (affected_rows 0) dan tidak menulis apa pun — termasuk
    // tidak menulis baris report ganda. Mengembalikan true bila
    // finalisasi diterapkan.
    if ($messageId !== null) {
        $upd = $db->prepare("UPDATE qris_alert_outbox SET status = 'sent', attempts = ?, message_id = ?, sent_at = NOW(), last_error = NULL, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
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
    $upd = $db->prepare("UPDATE qris_alert_outbox SET status = ?, attempts = ?, last_error = ?, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
    $upd->bind_param('sisis', $status, $attempts, $err, $outboxId, $token);
    $upd->execute();
    $ok = $upd->affected_rows === 1;
    $upd->close();
    return $ok;
}

function qris_alert_flush(mysqli $db) {
    // Reaper klaim basi: pengirim yang mati di tengah kirim (timeout
    // kirim 10 dtk; ambang 120 dtk) meninggalkan status 'sending' -
    // kembalikan ke 'pending' agar at-least-once tetap hidup. Token
    // klaim lama dibersihkan; finalisasi basi apa pun sesudah ini
    // ditolak fencing di qris_alert_finalize.
    // Mengembalikan ringkasan hitungan putaran ini (reaped/sent/
    // failed/requeued/cancelled) untuk worker terjadwal dan log.
    $stats = ['reaped' => 0, 'sent' => 0, 'failed' => 0, 'requeued' => 0, 'cancelled' => 0];
    $db->query("UPDATE qris_alert_outbox SET status = 'pending', claimed_at = NULL, claim_token = NULL WHERE status = 'sending' AND claimed_at < (NOW() - INTERVAL 120 SECOND)");
    $stats['reaped'] = (int)$db->affected_rows;
    $res = $db->query("SELECT id, log_id, wa_number, message, attempts FROM qris_alert_outbox WHERE status = 'pending' ORDER BY id ASC LIMIT 5");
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
            $fx = $db->prepare("UPDATE qris_alert_outbox SET status = 'failed', last_error = 'batas percobaan tercapai; klaim terakhir tidak terfinalisasi' WHERE id = ? AND status = 'pending'");
            $fx->bind_param('i', $oid);
            $fx->execute();
            if ($fx->affected_rows === 1) $stats['failed']++;
            $fx->close();
            continue;
        }
        $klaim = qris_alert_claim($db, $oid);
        if ($klaim === null) continue;
        [$token, $attempts] = $klaim;
        // Cek ulang keadaan kasus SEBELUM mengirim: alert hanya
        // bermakna selama kasusnya masih ambigu dan belum diterapkan.
        // Kasus yang sudah selesai lewat jalur apa pun (apply,
        // kecocokan susulan, spent, resolve, force-match) dibatalkan
        // di sini - operator tidak menerima alert basi, dan baris
        // 'cancelled' menjadi jejak auditnya.
        $logId = (int)$row['log_id'];
        $chk = $db->prepare("SELECT match_status, applied_at FROM qris_notif_log WHERE id = ?");
        $chk->bind_param('i', $logId);
        $chk->execute();
        $lg = $chk->get_result()->fetch_assoc();
        $chk->close();
        $masihTerbuka = $lg && $lg['match_status'] === 'ambiguous' && $lg['applied_at'] === null;
        if (!$masihTerbuka) {
            $alasan = 'kasus selesai sebelum alert terkirim';
            $cx = $db->prepare("UPDATE qris_alert_outbox SET status = 'cancelled', last_error = ?, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
            $cx->bind_param('sis', $alasan, $oid, $token);
            $cx->execute();
            if ($cx->affected_rows === 1) $stats['cancelled']++;
            $cx->close();
            continue;
        }
        [$messageId, $err] = qris_alert_send($row);
        $okf = qris_alert_finalize($db, $oid, $token, $attempts, $messageId, $err, (string)$row['wa_number'], (string)$row['message']);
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
// Dipanggil pemanggil apply (notify.php dan qris_rematch_log) SESUDAH
// apply mengembalikan applied=false. Menulis apply_note yang menyebut
// proforma pemenang + log pemenang — hanya bila baris ini memang matched +
// belum diterapkan DAN proformanya kini PAID; bila tidak, diam.
// Best-effort: tidak pernah melempar.
function qris_maybe_mark_loser(mysqli $db, $logId) {
    $logId = (int)$logId;
    try {
        $sel = $db->prepare("SELECT id, match_status, matched_id_proforma, applied_at, apply_note FROM qris_notif_log WHERE id = ?");
        $sel->bind_param('i', $logId);
        $sel->execute();
        $log = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$log || $log['match_status'] !== 'matched' || $log['applied_at'] !== null || $log['matched_id_proforma'] === null) {
            return false;
        }
        // Jangan timpa catatan loser yang sudah ada (idempotent).
        if ($log['apply_note'] !== null && strpos($log['apply_note'], 'kalah berebut') === 0) {
            return false;
        }
        $pf = (int)$log['matched_id_proforma'];
        $p = $db->prepare("SELECT status FROM proforma WHERE id = ?");
        $p->bind_param('i', $pf);
        $p->execute();
        $prof = $p->get_result()->fetch_assoc();
        $p->close();
        if (!$prof || $prof['status'] !== 'PAID') {
            return false;
        }
        // Pemenang = log pertama yang menerapkan proforma ini.
        $w = $db->prepare("SELECT id FROM qris_notif_log WHERE matched_id_proforma = ? AND applied_at IS NOT NULL ORDER BY applied_at ASC LIMIT 1");
        $w->bind_param('i', $pf);
        $w->execute();
        $winner = $w->get_result()->fetch_assoc();
        $w->close();
        if ($winner) {
            $note = 'kalah berebut: proforma ' . $pf . ' sudah dilunasi notifikasi log #' . (int)$winner['id'] . ' — cocokkan ulang manual bila pembayaran ini untuk tagihan lain';
        } else {
            $note = 'kalah berebut: proforma ' . $pf . ' sudah PAID (dilunasi di luar log ini) — cocokkan ulang manual bila pembayaran ini untuk tagihan lain';
        }
        $upd = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ? AND match_status = 'matched' AND applied_at IS NULL");
        $upd->bind_param('si', $note, $logId);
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
function qris_rematch_log(mysqli $db, $logId, $oleh) {
    $logId = (int)$logId;
    $oleh = mb_substr((string)$oleh, 0, 64);
    $out = ['ok' => false, 'log_id' => $logId, 'before' => null, 'after' => null, 'applied' => false, 'note' => ''];

    $match = null;
    $after = null;
    $db->begin_transaction();
    c2_fence_check_commit();
    try {
        $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id FROM qris_notif_log WHERE id = ? FOR UPDATE");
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
        // Matcher bersama (transisi status ditulis di sini, masih di dalam
        // transaksi yang sama; baris terkunci FOR UPDATE sehingga dua
        // operator yang bersamaan tidak bisa meloloskan dua transisi).
        $match = qris_match_notification($db, $logId);
        $after = $match['status'];
        // C3: re-match atas loser matched yang tidak menemukan kandidat
        // melepaskan kecocokan lamanya (proforma lama sudah PAID / tidak
        // cocok lagi) agar baris kembali `logged` dan terlihat di filter
        // "Belum cocok". Catatan matcher (bila ada penanda loser) dipertahankan;
        // bila matcher tidak mencatat apa-apa, tulis catatan lepas generik.
        if ($after === 'logged' && $log['match_status'] === 'matched') {
            if (!empty($match['loser_noted'])) {
                $rel = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL WHERE id = ?");
                $rel->bind_param('i', $logId);
            } else {
                $relNote = 'cocok ulang: tidak ada kandidat — kecocokan lama dilepas';
                $rel = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ?");
                $rel->bind_param('si', $relNote, $logId);
            }
            $rel->execute();
            $rel->close();
        }
        // Stempel audit setiap percobaan re-match, apa pun hasilnya.
        // apply_note TIDAK disentuh di sini — catatan hasil matcher
        // (ambiguous / loser) sudah ditulis qris_match_notification.
        $st = $db->prepare("UPDATE qris_notif_log SET rematch_count = rematch_count + 1, last_rematch_at = NOW(), rematched_by = ? WHERE id = ?");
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
    if (isset($match['proforma'])) { $out['proforma'] = $match['proforma']; }
    if ($after === 'matched' && !empty($match['transitioned'])) {
        // Pelunasan lewat fungsi yang sama dengan jalur notify, SESUDAH
        // commit (fungsi itu membuka transaksinya sendiri). Klaim atomik
        // di dalamnya mengakui paling banyak satu efek bisnis; bila kalah
        // lomba dengan jalur lain, baris tetap matched + belum diterapkan
        // (terlihat operator, tidak pernah hilang diam-diam).
        try {
            require_once __DIR__ . '/qris_apply.php';
            $applyRes = qris_apply_payment($db, $logId);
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
        $out['note'] = 'transisi kalah oleh aktor lain — baca ulang, berhenti';
    } elseif ($after === 'ambiguous') {
        $out['note'] = 're-match: ' . (int)$match['candidates'] . ' kandidat (ambiguous)';
    } else {
        $out['note'] = 'tetap logged — tidak ada kandidat yang cocok';
    }
    // C3 bentuk A: bila pelunasan gagal karena kalah klaim (proforma sudah
    // PAID oleh notifikasi lain), tandai kekalahan di baris ini sebelum
    // baca ulang — agar respons memuat catatan loser yang segar.
    if ($after === 'matched' && !$out['applied']) {
        try { qris_maybe_mark_loser($db, $logId); } catch (Throwable $e) { /* best-effort */ }
    }
    // Baca ulang keadaan akhir baris untuk tampilan admin.
    try {
        $sel2 = $db->prepare("SELECT match_status, applied_at, apply_note, rematch_count, last_rematch_at, rematched_by FROM qris_notif_log WHERE id = ?");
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

// --- Ikatan referensi bukti (audit 7301206809 butir P1-4) ---
// Bukti operator untuk resolve/force-match dinormalisasi menjadi
// kunci kanonik dan diikat di tabel qris_evidence_bindings dengan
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
function qris_evidence_runs($buktiRef) {
    preg_match_all('/\d{12,}/', (string)$buktiRef, $mm);
    return array_values(array_unique($mm[0]));
}

function qris_evidence_ambiguous($buktiRef) {
    return count(qris_evidence_runs($buktiRef)) >= 2;
}

function qris_evidence_provider_ok($provider) {
    return in_array((string)$provider, ['shopeepay', 'gopay', 'lainnya'], true);
}

function qris_evidence_account() {
    return 'netter-shopeepay';
}

// Watch permanen digit bukti (provenans A+): digit yang pernah
// dilunasi manual dengan provider non-ShopeePay dicatat tanpa
// masa berlaku; jalur otomatis menahan struk berdigit sama
// sebagai dugaan bayar ganda. Jendela sidik 72 jam tidak lagi
// memikul keamanan lintas-jalur untuk struk bereferensi.
function qris_evidence_watch_add(mysqli $db, $digits, $provider, $logId, $targetId) {
    // INSERT polos (bukan IGNORE): PK (digits, account) adalah
    // jangkar serialisasi lintas jalur (audit 7416938417).
    // Kembali: [true, null] tertanam (atau sudah milik log ini);
    // [false, barisPemilik] digit dipegang log lain.
    $ins = $db->prepare("INSERT INTO qris_evidence_watch (digits, account, provider, log_id, target_id) VALUES (?, ?, ?, ?, ?)");
    $acc = qris_evidence_account();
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
        $owner = qris_evidence_watch_find($db, $digits);
        if ($owner && (int)$owner['log_id'] === (int)$logId) return [true, null];
        return [false, $owner];
    }
    return [false, null];
}

function qris_evidence_watch_find(mysqli $db, $digits) {
    $sel = $db->prepare("SELECT digits, account, provider, log_id, target_id FROM qris_evidence_watch WHERE digits = ? AND account = ? LIMIT 1");
    $acc = qris_evidence_account();
    $sel->bind_param('ss', $digits, $acc);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}

function qris_evidence_fragmented($buktiRef) {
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

function qris_evidence_key($buktiRef, $provider = '') {
    // Kanonisasi (audit 7324097013 + provenans v2 Opsi A): kunci
    // kanonis 'shopee:<digit>' — bentuk yang sama dengan
    // receipt_ref jalur otomatis — hanya lahir dari pilihan
    // provider eksplisit 'shopeepay' atas bukti berderetan
    // tunggal. Pilihan lain / tanpa pilihan -> normalisasi
    // strip (ikatan non-kanonis, tanpa klaim struk).
    // >= 2 deretan berbeda -> '' (ambigu; ditolak penjaga).
    $runs = qris_evidence_runs($buktiRef);
    if (qris_evidence_fragmented($buktiRef) !== null) {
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
// ok=false bila kunci sudah terikat ke log lain.
// Ekuivalensi kanonik bukti <-> struk (audit 7324097013): bila
// kunci bukti adalah referensi provider kanonik (bentuk yang sama
// dengan receipt_ref jalur otomatis), referensi itu WAJIB ikut
// diklaim di tabel klaim struk, di dalam transaksi pemanggil yang
// sama. Tanpa ini kedua ruang kunci tidak pernah berpotongan:
// struk yang sama dapat melunasi sekali lewat notifikasi otomatis
// dan sekali lagi lewat bukti operator. Klaim milik log lain ->
// ikatan ditolak; rollback pemanggil melepaskan ikatan + klaim
// bersama-sama.
function qris__bind_claim_provider(mysqli $db, $key, $logId) {
    if (strpos((string)$key, 'shopee:') !== 0) {
        return [true, ''];
    }
    [$ok, $err] = qris_claim_receipt_ref($db, $key, $logId);
    if (!$ok) {
        return [false, (string)$err];
    }
    return [true, ''];
}

function qris_bind_evidence(mysqli $db, $buktiRef, $logId, $targetId, $action, $oleh, $provider = '') {
    if (count(qris_evidence_runs($buktiRef)) === 1 && !qris_evidence_provider_ok($provider)) {
        return [false, 'bukti memuat nomor panjang — provider wajib dipilih (shopeepay/gopay/lainnya) — ikatan ditolak'];
    }
    $runsF1 = qris_evidence_runs($buktiRef);
    if (count($runsF1) === 1) {
        $dgF1 = $runsF1[0];
        $cqF1 = $db->prepare("SELECT log_id FROM qris_receipt_claims WHERE receipt_ref = ? AND log_id <> ? LIMIT 1");
        $refF1 = 'shopee:' . $dgF1;
        $cqF1->bind_param('si', $refF1, $logId);
        $cqF1->execute();
        $crF1 = $cqF1->get_result()->fetch_assoc();
        $cqF1->close();
        if ($crF1) {
            return [false, 'digit bukti sudah ter-klaim kanonis oleh log #' . (int)$crF1['log_id'] . ' — ditolak'];
        }
        $wF1 = qris_evidence_watch_find($db, $dgF1);
        if ($wF1 && (int)$wF1['log_id'] !== $logId) {
            return [false, 'digit bukti sudah ter-watch oleh pelunasan manual log #' . (int)$wF1['log_id'] . ' — ditolak'];
        }
    }
    $key = qris_evidence_key($buktiRef, $provider);
    if ($key === '') {
        return [false, qris_evidence_ambiguous($buktiRef)
            ? 'referensi bukti memuat lebih dari satu nomor panjang berbeda — ambigu — ditolak'
            : 'referensi bukti tidak punya bentuk ternormalisasi — ditolak'];
    }
    $ins = $db->prepare("INSERT INTO qris_evidence_bindings (evidence_key, log_id, target_id, action, bound_by) VALUES (?, ?, ?, ?, ?)");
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
        // Mode senyap mysqli: kegagalan tidak melempar; errno menentukan.
        $dup = (int)$ins->errno === 1062;
        if (!$dup) {
            $errNo = (int)$ins->errno;
            $ins->close();
            return [false, 'gagal mengikat referensi bukti (errno ' . $errNo . ') — ditolak'];
        }
    }
    $ins->close();
    if ($execOk) {
        $runsW = qris_evidence_runs($buktiRef);
        if (count($runsW) === 1 && $provider !== '') {
            [$wOk, $wOwner] = qris_evidence_watch_add($db, $runsW[0], $provider, $logId, $targetId);
            if (!$wOk && (int)($wOwner['log_id'] ?? 0) !== (int)$logId) {
                return [false, 'digit bukti ' . $runsW[0] . ' terkonsumsi log #' . (int)($wOwner['log_id'] ?? 0) . ' dalam transaksi bersamaan — ditolak (serialisasi watch)'];
            }
        }
        return qris__bind_claim_provider($db, $key, $logId);
    }
    $sel = $db->prepare("SELECT log_id, target_id FROM qris_evidence_bindings WHERE evidence_key = ?");
    $sel->bind_param('s', $key);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    if ($row && (int)$row['log_id'] === (int)$logId && (int)$row['target_id'] === (int)$targetId) {
        $runsW = qris_evidence_runs($buktiRef);
        if (count($runsW) === 1 && $provider !== '') {
            [$wOk, $wOwner] = qris_evidence_watch_add($db, $runsW[0], $provider, $logId, $targetId);
            if (!$wOk && (int)($wOwner['log_id'] ?? 0) !== (int)$logId) {
                return [false, 'digit bukti ' . $runsW[0] . ' terkonsumsi log #' . (int)($wOwner['log_id'] ?? 0) . ' dalam transaksi bersamaan — ditolak (serialisasi watch)'];
            }
        }
        return qris__bind_claim_provider($db, $key, $logId);
    }
    return [false, 'referensi bukti sudah terikat ke log #' . (int)($row['log_id'] ?? 0) . ' — ditolak'];
}

// Klaim atomik referensi struk otoritatif (audit 7309698701 P1).
// Lookup referensi di matcher (qris_touch_receipt_ref + pencarian
// baris ter-apply) adalah jalur cepat yang menahan repost SEBELUM
// kandidat dicari — tetapi tidak atomik terhadap pelunasan: dua log
// berbeda ber-referensi sama yang tiba bersamaan bisa sama-sama
// matched sebelum satu pun ter-apply. Klaim ini adalah penegaknya:
// dipanggil qris_apply_payment DI DALAM transaksi pelunasan; baris
// tabel qris_receipt_claims (PK receipt_ref) hanya bisa dimiliki
// satu log. Mengembalikan [true, null] bila referensi bebas atau
// sudah milik log ini (idempoten — apply ulang baris yang sama),
// [false, pesan] bila milik log lain. WAJIB dipanggil di dalam
// transaksi pemanggil: rollback pelunasan melepaskan klaim.
// Penanganan duplikat sadar dua mode mysqli (silent: periksa
// hasil execute() + errno; exception: tangkap kode 1062) —
// pelajaran harness b13.
function qris_claim_receipt_ref(mysqli $db, $receiptRef, $logId) {
    $receiptRef = (string)$receiptRef;
    $logId = (int)$logId;
    if ($receiptRef === '') return [true, null];
    $ins = $db->prepare("INSERT INTO qris_receipt_claims (receipt_ref, log_id, account) VALUES (?, ?, ?)");
    $accClaim = qris_evidence_account();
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
        $sel = $db->prepare("SELECT log_id FROM qris_receipt_claims WHERE receipt_ref = ?");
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
//  - pelunasan lewat qris_apply_payment yang sama (klaim atomik) —
//    tidak ada jalur tulis uang baru, jadi gerbang anti-ganda apply
//    tetap satu-satunya;
//  - referensi bukti masuk ke apply_note akhir (apply menimpa
//    apply_note dengan catatan 'ok: ...', jadi catatan akhir disusun
//    ulang memuat bukti + catatan apply);
//  - idempoten: baris yang sudah diterapkan (termasuk hasil resolve
//    sebelumnya) ditolak di pemeriksaan applied_at, tanpa stempel
//    baru dan tanpa efek uang. Percobaan yang kalah di apply tetap
//    tercatat sebagai percobaan (pola audit re-match yang sama).
function qris_resolve_spent(mysqli $db, $logId, $oleh, $buktiRef, $proformaId, $provider = '') {
    $logId = (int)$logId;
    $proformaId = (int)$proformaId;
    $oleh = mb_substr((string)$oleh, 0, 64);
    $buktiFull = trim((string)$buktiRef);
    $buktiRef = $buktiFull;
    $provider = qris_evidence_provider_ok($provider) ? (string)$provider : '';
    $out = ['ok' => false, 'log_id' => $logId, 'mode' => 'resolve', 'before' => null, 'after' => null, 'applied' => false, 'note' => ''];

    if ($buktiFull === '') {
        $out['note'] = 'referensi bukti wajib diisi — resolve ditolak';
        return $out;
    }
    if (qris_evidence_fragmented($buktiFull) !== null) {
        $out['note'] = 'digit bukti terpencar (terpotong spasi/tanda pisah) — tulis ulang nomor referensi sebagai satu deretan angka utuh — resolve ditolak';
        return $out;
    }
    if (qris_evidence_key($buktiFull, $provider) === '') {
        $out['note'] = qris_evidence_ambiguous($buktiFull)
            ? 'referensi bukti memuat lebih dari satu nomor panjang berbeda — ambigu — resolve ditolak'
            : 'referensi bukti tidak punya bentuk ternormalisasi — resolve ditolak';
        return $out;
    }
    if (count(qris_evidence_runs($buktiFull)) === 1 && $provider === '') {
        $out['note'] = 'bukti memuat nomor panjang — provider wajib dipilih (shopeepay/gopay/lainnya) — resolve ditolak';
        return $out;
    }
    $buktiRef = trim(mb_substr($buktiFull, 0, 128));
    if ($proformaId <= 0) {
        $out['note'] = 'proforma tujuan wajib dipilih — resolve ditolak';
        return $out;
    }

    $cid = 0;
    $db->begin_transaction();
    c2_fence_check_commit();
    try {
        $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id FROM qris_notif_log WHERE id = ? FOR UPDATE");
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
        $out['after'] = $log['match_status'];
        if ($log['applied_at'] !== null) {
            $db->rollback();
            $out['note'] = 'sudah diterapkan — resolve tidak berlaku';
            return $out;
        }
        if (empty($log['spent_of_log_id'])) {
            $db->rollback();
            $out['note'] = 'baris tidak bertanda spent — gunakan re-match biasa';
            return $out;
        }
        $pf = $db->prepare("SELECT id, id_pelanggan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status FROM proforma WHERE id = ? FOR UPDATE");
        $pf->bind_param('i', $proformaId);
        $pf->execute();
        $prof = $pf->get_result()->fetch_assoc();
        $pf->close();
        if (!$prof) {
            $db->rollback();
            $out['note'] = 'proforma tujuan tidak ditemukan';
            return $out;
        }
        if ($prof['status'] !== 'UNPAID') {
            $db->rollback();
            $out['note'] = 'proforma tujuan berstatus ' . $prof['status'] . ' — resolve ditolak';
            return $out;
        }
        if ($prof['kode_unik'] === null) {
            $db->rollback();
            $out['note'] = 'proforma tujuan belum berkode unik — resolve ditolak';
            return $out;
        }
        $expected = qris_expected_nominal(qris_base_from_proforma_row($prof), (int)$prof['kode_unik']);
        if ($expected !== (int)$log['amount']) {
            $db->rollback();
            $out['note'] = 'nominal log ' . (int)$log['amount'] . ' != nominal harapan proforma ' . $expected . ' — resolve ditolak';
            return $out;
        }
        $cid = (int)$prof['id_pelanggan'];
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
        $db->commit();
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $e2) { /* abaikan */ }
        $out['note'] = 'gagal: ' . $e->getMessage();
        return $out;
    }

    $out['after'] = 'matched';
    $out['id_pelanggan'] = $cid;
    $out['proforma'] = $proformaId;
    try {
        require_once __DIR__ . '/qris_apply.php';
        $applyRes = qris_apply_payment($db, $logId);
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
            $out['note'] = 'resolve cocok, pelunasan dilewati: ' . mb_substr($langkah, 0, 200);
            try { qris_maybe_mark_loser($db, $logId); } catch (Throwable $e) { /* best-effort */ }
        }
    } catch (Throwable $e) {
        $out['note'] = 'resolve cocok, pelunasan error: ' . $e->getMessage();
    }
    // Baca ulang keadaan akhir baris (pola re-match).
    try {
        $sel2 = $db->prepare("SELECT match_status, applied_at, apply_note, rematch_count, last_rematch_at, rematched_by FROM qris_notif_log WHERE id = ?");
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
 * re-match terstempel, lalu pelunasan lewat qris_apply_payment yang
 * sama. Kandidat lain TIDAK disentuh. Idempoten: panggilan kedua
 * ditolak oleh cek applied_at.
 */
function qris_force_match(mysqli $db, $logId, $oleh, $buktiRef, $proformaId, $provider = '') {
    $logId = (int)$logId;
    $proformaId = (int)$proformaId;
    $oleh = mb_substr((string)$oleh, 0, 64);
    $buktiFull = trim((string)$buktiRef);
    $buktiRef = $buktiFull;
    $provider = qris_evidence_provider_ok($provider) ? (string)$provider : '';
    $out = ['ok' => false, 'log_id' => $logId, 'mode' => 'forcematch', 'before' => null, 'after' => null, 'applied' => false, 'note' => ''];

    if ($buktiFull === '') {
        $out['note'] = 'referensi bukti wajib diisi — force-match ditolak';
        return $out;
    }
    if (qris_evidence_fragmented($buktiFull) !== null) {
        $out['note'] = 'digit bukti terpencar (terpotong spasi/tanda pisah) — tulis ulang nomor referensi sebagai satu deretan angka utuh — force-match ditolak';
        return $out;
    }
    if (qris_evidence_key($buktiFull, $provider) === '') {
        $out['note'] = qris_evidence_ambiguous($buktiFull)
            ? 'referensi bukti memuat lebih dari satu nomor panjang berbeda — ambigu — force-match ditolak'
            : 'referensi bukti tidak punya bentuk ternormalisasi — force-match ditolak';
        return $out;
    }
    if (count(qris_evidence_runs($buktiFull)) === 1 && $provider === '') {
        $out['note'] = 'bukti memuat nomor panjang — provider wajib dipilih (shopeepay/gopay/lainnya) — force-match ditolak';
        return $out;
    }
    $buktiRef = trim(mb_substr($buktiFull, 0, 128));
    if ($proformaId <= 0) {
        $out['note'] = 'proforma tujuan wajib dipilih — force-match ditolak';
        return $out;
    }

    $cid = 0;
    $kandidatIds = [];
    $db->begin_transaction();
    c2_fence_check_commit();
    try {
        $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id FROM qris_notif_log WHERE id = ? FOR UPDATE");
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
        $out['after'] = $log['match_status'];
        if ($log['applied_at'] !== null) {
            $db->rollback();
            $out['note'] = 'sudah diterapkan — force-match tidak berlaku';
            return $out;
        }
        if (!empty($log['spent_of_log_id'])) {
            $db->rollback();
            $out['note'] = 'baris spent — gunakan resolve tertaut, bukan force-match';
            return $out;
        }
        if ($log['match_status'] !== 'ambiguous' && $log['match_status'] !== 'logged') {
            $db->rollback();
            $out['note'] = 'force-match hanya untuk baris ambiguous/logged — status kini ' . $log['match_status'];
            return $out;
        }
        $hits = qris_find_candidates($db, (int)$log['amount']);
        foreach ($hits as $h) $kandidatIds[] = (int)$h['id'];
        if (!in_array($proformaId, $kandidatIds, true)) {
            $db->rollback();
            $out['note'] = 'proforma tujuan bukan kandidat nominal ini (kandidat: ' . implode(',', $kandidatIds) . ') — force-match ditolak';
            return $out;
        }
        $sp = $db->prepare("SELECT id, id_pelanggan, status, kode_unik FROM proforma WHERE id = ? FOR UPDATE");
        $sp->bind_param('i', $proformaId);
        $sp->execute();
        $prof = $sp->get_result()->fetch_assoc();
        $sp->close();
        if (!$prof) {
            $db->rollback();
            $out['note'] = 'proforma tujuan tidak ditemukan — force-match ditolak';
            return $out;
        }
        if ($prof['status'] !== 'UNPAID' || $prof['kode_unik'] === null) {
            $db->rollback();
            $out['note'] = 'proforma tujuan berstatus ' . $prof['status'] . ($prof['kode_unik'] === null ? ' dan belum berkode unik' : '') . ' — force-match ditolak';
            return $out;
        }
        $cid = (int)$prof['id_pelanggan'];
        $noteAudit = mb_substr('force-match: bukti ' . $buktiRef . '; provider ' . ($provider === '' ? 'tidak-dipilih' : $provider) . '; oleh ' . $oleh . '; kandidat [' . implode(',', $kandidatIds) . ']', 0, 255);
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
        $db->commit();
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $e2) { /* abaikan */ }
        $out['note'] = 'gagal: ' . $e->getMessage();
        return $out;
    }

    $out['after'] = 'matched';
    $out['id_pelanggan'] = $cid;
    $out['proforma'] = $proformaId;
    $out['candidates'] = $kandidatIds;
    try {
        require_once __DIR__ . '/qris_apply.php';
        $applyRes = qris_apply_payment($db, $logId);
        $out['applied'] = !empty($applyRes['applied']);
        if ($out['applied']) {
            $cur = $db->prepare("SELECT apply_note FROM qris_notif_log WHERE id = ?");
            $cur->bind_param('i', $logId);
            $cur->execute();
            $crow = $cur->get_result()->fetch_assoc();
            $cur->close();
            $noteFinal = mb_substr('force-match: bukti ' . $buktiRef . '; provider ' . ($provider === '' ? 'tidak-dipilih' : $provider) . '; oleh ' . $oleh . '; kandidat [' . implode(',', $kandidatIds) . '] — ' . (string)($crow['apply_note'] ?? ''), 0, 255);
            $un = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ?");
            $un->bind_param('si', $noteFinal, $logId);
            $un->execute();
            $un->close();
            $out['note'] = 'force-match + dilunasi';
        } else {
            $langkah = isset($applyRes['steps']) && is_array($applyRes['steps']) ? implode('; ', $applyRes['steps']) : '';
            $out['note'] = 'force-match cocok, pelunasan dilewati: ' . mb_substr($langkah, 0, 200);
            try { qris_maybe_mark_loser($db, $logId); } catch (Throwable $e) { /* best-effort */ }
        }
    } catch (Throwable $e) {
        $out['note'] = 'force-match cocok, pelunasan error: ' . $e->getMessage();
    }
    try {
        $sel2 = $db->prepare("SELECT match_status, applied_at, apply_note, rematch_count, last_rematch_at, rematched_by FROM qris_notif_log WHERE id = ?");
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

// Hook kode-birth (§4c): dipanggil dari member/payment.php TEPAT sesudah
// kode_unik berhasil diklaim untuk proforma ini (dan hanya bila klaim itu
// terjadi di request ini). Mencari baris `logged` yang nominalnya sama
// dengan nominal baru proforma (satu lookup berindeks idx_amount; kasus
// umum tidak ada baris menunggu) lalu me-re-match tiap baris itu dengan
// rematched_by = 'kode-birth'. Mengembalikan ringkasan; tidak pernah
// melempar — pemanggil membungkusnya try/catch agar render QR tak terganggu.
function qris_kode_birth_rematch(mysqli $db, $proformaId, $kodeUnik) {
    $proformaId = (int)$proformaId;
    $kodeUnik = (int)$kodeUnik;
    $out = ['proforma' => $proformaId, 'kode_unik' => $kodeUnik, 'expected' => null, 'checked' => 0, 'applied' => 0];
    $sel = $db->prepare("SELECT id, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan FROM proforma WHERE id = ?");
    $sel->bind_param('i', $proformaId);
    $sel->execute();
    $prof = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$prof) { return $out; }
    $expected = qris_expected_nominal(qris_base_from_proforma_row($prof), $kodeUnik);
    $out['expected'] = $expected;
    $q = $db->prepare("SELECT id FROM qris_notif_log WHERE amount = ? AND match_status = 'logged' AND applied_at IS NULL AND spent_of_log_id IS NULL ORDER BY id");
    $q->bind_param('i', $expected);
    $q->execute();
    $res = $q->get_result();
    $ids = [];
    while ($r = $res->fetch_assoc()) { $ids[] = (int)$r['id']; }
    $q->close();
    foreach ($ids as $id) {
        $out['checked']++;
        try {
            $rm = qris_rematch_log($db, $id, 'kode-birth');
            if (!empty($rm['applied'])) { $out['applied']++; }
        } catch (Throwable $e) {
            error_log('C2 kode-birth rematch gagal (log ' . $id . '): ' . $e->getMessage());
        }
    }
    return $out;
}

// Alokator kode unik terpusat (perbaikan alokasi kode unik opsi D —
// desain kode-unik-allocation/DESIGN.md, disetujui user 29 Nov 2026).
// Satu-satunya logika keputusan kode unik v2New; dipanggil oleh:
//   - titik penerbitan proforma (cron/cronetter.php, cust/add_cust.php,
//     regist/index.php, regist/proses_registrasi.php) — kode lahir saat
//     tagihan terbit, bukan lagi menunggu halaman bayar dibuka;
//   - halaman bayar (member/payment.php, bayar.php) sebagai jaring
//     pengaman untuk proforma lama yang masih NULL, sekaligus tempat
//     regenerasi legacy duplikat.
// Perilaku yang dipertahankan dari birth-fix 24 Nov 2026:
//   - himpunan terpakai = SEMUA proforma UNPAID yang sudah berkode
//     (cakupan yang sama dengan kandidat matcher C6);
//   - kandidat juga ditolak bila nominal akhirnya (rumus
//     qris_expected_nominal) sama dengan nominal tagihan UNPAID lain
//     yang sudah berkode — total berbeda + kode berbeda bisa berjumlah
//     sama;
//   - klaim atomik UPDATE ... WHERE kode_unik IS NULL + baca ulang;
//     loop percobaan ulang maks 5 kali.
// Aturan opsi D:
//   - kode menempel selama proforma UNPAID (termasuk saat pelanggan
//     SUSPEND/UNSUBSCRIBE — status proforma tidak berubah); baris PAID
//     berhenti dihitung dari himpunan terpakai tanpa menghapus nilai
//     historisnya (lepas otomatis, tanpa masa tahan);
//   - legacy duplikat: bila kode proforma ini juga dipegang proforma
//     UNPAID lain yang terbit LEBIH DULU (tanggal_terbit lebih awal;
//     seri -> id lebih kecil yang menang), proforma ini yang melepas
//     kode lalu dialokasi ulang. Yang lebih tua tidak diubah di sini.
// Mengembalikan ['kode' => ?int, 'lahir' => bool, 'regenerasi' => bool,
// 'kode_lama' => ?int]. 'lahir' benar hanya bila klaim terjadi pada
// panggilan ini — pemanggil memakainya untuk memicu hook kode-birth
// (§4c), sama seperti perilaku sebelumnya. Himpunan penuh -> 'kode'
// null dan peristiwa dicatat error_log (gagal eksplisit; proforma
// tetap terbit tanpa kode).
function qris_alokasi_kode_unik(mysqli $db, $proformaId) {
    $proformaId = (int)$proformaId;
    $out = ['kode' => null, 'lahir' => false, 'regenerasi' => false, 'kode_lama' => null];

    $sel = $db->prepare("SELECT id, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit FROM proforma WHERE id = ?");
    $sel->bind_param('i', $proformaId);
    $sel->execute();
    $prof = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$prof) {
        return $out;
    }
    $kodeTersimpan = ($prof['kode_unik'] === null) ? 0 : (int)$prof['kode_unik'];
    if ($prof['status'] === 'PAID') {
        // Sudah lunas: kode historis tidak disentuh dan tidak dialokasi.
        $out['kode'] = $kodeTersimpan > 0 ? $kodeTersimpan : null;
        return $out;
    }

    if ($kodeTersimpan > 0) {
        // Legacy duplikat: ada pemegang UNPAID lain yang LEBIH TUA?
        $dup = $db->prepare("SELECT id FROM proforma WHERE status = 'UNPAID' AND kode_unik = ? AND id <> ? AND (tanggal_terbit < ? OR (tanggal_terbit = ? AND id < ?)) LIMIT 1");
        $dup->bind_param('iissi', $kodeTersimpan, $proformaId, $prof['tanggal_terbit'], $prof['tanggal_terbit'], $proformaId);
        $dup->execute();
        $adaPemegangTua = $dup->get_result()->num_rows > 0;
        $dup->close();
        if (!$adaPemegangTua) {
            $out['kode'] = $kodeTersimpan;
            return $out;
        }
        // Proforma ini yang lebih muda: lepas kodenya, alokasi ulang.
        $rel = $db->prepare("UPDATE proforma SET kode_unik = NULL WHERE id = ? AND kode_unik = ?");
        $rel->bind_param('ii', $proformaId, $kodeTersimpan);
        $rel->execute();
        $terlepas = $rel->affected_rows;
        $rel->close();
        if ($terlepas !== 1) {
            // Aktor lain mengubah baris ini lebih dulu — baca ulang dan
            // pakai nilai tersimpan apa adanya.
            $cekLagi = $db->prepare("SELECT kode_unik FROM proforma WHERE id = ?");
            $cekLagi->bind_param('i', $proformaId);
            $cekLagi->execute();
            $rowLagi = $cekLagi->get_result()->fetch_assoc();
            $cekLagi->close();
            $out['kode'] = ($rowLagi && !empty($rowLagi['kode_unik'])) ? (int)$rowLagi['kode_unik'] : null;
            return $out;
        }
        $out['regenerasi'] = true;
        $out['kode_lama'] = $kodeTersimpan;
        error_log('Kode unik regenerasi: proforma ' . $proformaId . ' melepas kode ' . $kodeTersimpan . ' (duplikat dengan proforma UNPAID yang terbit lebih dulu)');
        $prof['kode_unik'] = null;
    }

    // Alokasi: kandidat terkecil 100-999 di luar himpunan kode terpakai
    // dan himpunan nominal terpakai (satu snapshot konsisten per
    // percobaan, pola birth-fix).
    $dasarInt = (int)ceil(qris_base_from_proforma_row($prof));
    $feeInt = (int)ceil($dasarInt * 0.007);
    for ($percobaan = 0; $percobaan < 5; $percobaan++) {
        $terpakai = [];
        $nominalTerpakai = [];
        $qUsed = $db->query("SELECT tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik FROM proforma WHERE status = 'UNPAID' AND kode_unik IS NOT NULL");
        if ($qUsed) {
            while ($rUsed = $qUsed->fetch_assoc()) {
                $terpakai[(int)$rUsed['kode_unik']] = true;
                $nominalTerpakai[qris_expected_nominal(qris_base_from_proforma_row($rUsed), (int)$rUsed['kode_unik'])] = true;
            }
            $qUsed->free();
        }
        $calon = 0;
        // Rentang 3 digit (100-999); kode lama < 100 yang sudah
        // tersimpan TIDAK diubah oleh alokasi ini.
        for ($k = 100; $k <= 999; $k++) {
            if (!isset($terpakai[$k]) && !isset($nominalTerpakai[$dasarInt + $feeInt + $k])) {
                $calon = $k;
                break;
            }
        }
        if ($calon === 0) {
            // Gagal eksplisit dan tercatat: proforma tetap terbit
            // tanpa kode unik (tidak menggagalkan penerbitan).
            error_log('Alokasi kode unik GAGAL: himpunan penuh (seluruh kode terpegang) — proforma ' . $proformaId . ' tanpa kode unik');
            return $out;
        }
        $updKode = $db->prepare("UPDATE proforma SET kode_unik = ? WHERE id = ? AND kode_unik IS NULL");
        $updKode->bind_param('ii', $calon, $proformaId);
        $updKode->execute();
        $klaim = $updKode->affected_rows;
        $updKode->close();
        if ($klaim > 0) {
            $out['kode'] = $calon;
            $out['lahir'] = true;
            return $out;
        }
        // Kalah klaim dari request lain: baca ulang nilai tersimpan.
        $cekKode = $db->prepare("SELECT kode_unik FROM proforma WHERE id = ?");
        $cekKode->bind_param('i', $proformaId);
        $cekKode->execute();
        $rowKode = $cekKode->get_result()->fetch_assoc();
        $cekKode->close();
        if ($rowKode && !empty($rowKode['kode_unik'])) {
            $out['kode'] = (int)$rowKode['kode_unik'];
            return $out;
        }
        // Masih NULL (mis. baru dilepas aktor lain) — coba lagi.
    }
    return $out;
}
