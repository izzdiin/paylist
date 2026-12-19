<?php
// Audit88 paritas bayarQR staging (port audit87 terintegrasi,
// dialek qris_notif_log/proforma). Produksi tidak disentuh;
// release tetap disabled tanpa config otoritas terprovisi.
// Audit82 (review independen 7806657902 butir B): karantina
// first-delivery QRIS Warganet, fail-closed.
//
// Klasifikasi notifikasi Android (judul/teks/nominal dari HP
// merchant) TIDAK terverifikasi provider: tidak ada tanda tangan
// provider, dan teks non-pembayaran yang tidak memuat frasa
// saringan audit80 ("pencairan dana") tetap bisa bernominal sama
// persis dengan tepat satu tagihan eligible lalu melunasinya
// pada first-delivery. Containment B hanya menahan rematch;
// checkout OFF tidak menyentuh jalur ini. Karena klasifikasi
// tidak bisa membedakan pembayaran terverifikasi dari
// non-pembayaran secara andal, mode konservatif sementara:
// event yang AKAN cocok/apply otomatis (tepat satu kandidat
// eligible, atau ambigu >1 kandidat) dikarantina durabel,
// nol auto-apply. Audit83 B4: event 0 kandidat (termasuk tanpa
// nominal) TIDAK lagi diteruskan rantai rute — route-hold
// durabel `ambiguous` tak terikat di billing pertama yang
// menerima, karena billing berikutnya belum terbukti
// fail-closed; duplikat/retry menilai ulang route-hold dan
// kandidat yang lahir kemudian mengarantina terikat. Event
// yang sudah diputuskan tertahan di sini
// (karantina/ambigu/spent/dugaan/pencairan) dijawab `ambiguous`
// ke aplikasi agar rantai rute BERHENTI — `logged` berarti
// "lanjut ke rute berikutnya" (Sender.kt) dan bisa melunasi
// di billing lain.
//
// Gate hardcoded aktif di kode (pola containment B audit68):
// env hilang/berubah tidak bisa membuka auto-apply diam-diam.
// Pencabutan hanya lewat deploy kode atas keputusan owner
// sesudah klasifikasi terverifikasi provider terbukti.
// Callback Midtrans terautentikasi tanda tangan
// (payment/status-handler.php) TIDAK melewati berkas ini dan
// tidak diubah.
//
// Karantina durabel tepat sekali tanpa DDL baru: baris
// qris_notif_log sendiri (dedupe_key unik, INSERT sebelum ack)
// + transisi match_status='ambiguous' terikat kandidat
// (matched_id_pelanggan/matched_id_proforma = klaim tereservasi:
// tagihan tetap UNPAID/PENDING/EXPIRED berkode, kode tidak
// bebas/dialokasikan ulang, ikatan tidak di-rebind otomatis)
// + apply_note berawalan tetap di bawah. Ack HTTP hanya
// sesudah transisi ini commit (autocommit); kegagalan
// karantina = HTTP 500 agar aplikasi mencoba lagi ke rute
// yang SAMA (dedupe), bukan meneruskan ke billing berikutnya.
// Pelepasan hanya manual per event: operator terautentikasi +
// provider bukti dipilih eksplisit + referensi bukti provider
// independen terikat unik + nominal persis + tagihan tujuan
// eksplisit, lewat paylist_force_match / qris_manual_release
// / paylist_resolve_spent / qris_containment_b_release,
// yang memanggil apply dengan operatorOverride=true. Apply
// tanpa override selalu ditolak + dikarantina (guard direct-
// apply). SLA operator: antrean karantina ditinjau dan event
// sah berbukti lengkap dilepas <= 24 jam; alert WA diantrikan
// ke qris_alert_outbox (UNIQUE log_id, satu per kasus)
// bila qris_alert_config.enabled=1 — bila alert nonaktif
// (D35), antrean operator payment/index.php +
// containment_release.php --list adalah permukaan durabelnya.
// Rollback: pause/manual — JANGAN buka ulang auto-apply
// first-delivery rentan; baris karantina tetap ambiguous
// terikat dan hanya dilepas manual berbukti, termasuk
// sesudah rollback kode.

date_default_timezone_set('Asia/Jakarta');

if (!defined('PAYLIST_FIRST_DELIVERY_QUARANTINE_ACTIVE')) {
    define('PAYLIST_FIRST_DELIVERY_QUARANTINE_ACTIVE', true);
}
if (!defined('PAYLIST_FD_NOTE_PREFIX')) {
    define('PAYLIST_FD_NOTE_PREFIX', 'audit82 karantina first-delivery:');
}
if (!defined('PAYLIST_FD_SLA_HOURS')) {
    define('PAYLIST_FD_SLA_HOURS', 24);
}
if (!defined('PAYLIST_ROUTE_HOLD_ACTIVE')) {
    define('PAYLIST_ROUTE_HOLD_ACTIVE', true);
}
if (!defined('PAYLIST_FD_ROUTE_HOLD_PREFIX')) {
    define('PAYLIST_FD_ROUTE_HOLD_PREFIX', 'audit83 route-hold lintas billing:');
}

function paylist_fd_note($paymentId, $candidates) {
    return PAYLIST_FD_NOTE_PREFIX
        . ' klasifikasi notifikasi QRIS tidak terverifikasi provider'
        . ' — ' . (int)$candidates . ' kandidat eligible'
        . ((int)$paymentId > 0 ? ', klaim tereservasi payment ' . (int)$paymentId : '')
        . '; nol auto-apply; lepas manual bukti provider independen saja'
        . '; SLA review <=' . PAYLIST_FD_SLA_HOURS . ' jam';
}

function paylist_fd_is_quarantine_note($note) {
    return strpos((string)$note, PAYLIST_FD_NOTE_PREFIX) === 0
        || strpos((string)$note, PAYLIST_FD_ROUTE_HOLD_PREFIX) === 0
        || strpos((string)$note, 'audit84 jeda legacy:') !== false;
}
function paylist_fd_is_route_hold_note($note) {
    return strpos((string)$note, PAYLIST_FD_ROUTE_HOLD_PREFIX) === 0;
}
function paylist_fd_route_hold_note($extra = '') {
    return PAYLIST_FD_ROUTE_HOLD_PREFIX
        . ' 0 kandidat eligible di billing ini; forwarding ke billing'
        . ' berikutnya ditahan (kandidat/urutan rute aktual belum terbukti'
        . ' fail-closed); event durabel di antrean operator, nol auto-apply'
        . ($extra !== '' ? '; ' . $extra : '')
        . '; SLA review <=' . PAYLIST_FD_SLA_HOURS . ' jam';
}

// Audit84 C4: jeda legacy durabel. Berkas penanda LEGACY_PAUSE
// di direktori ini (dipasang/dicabut operator bernama saat
// cutover/rollback, pola C2_FENCE) membuat notify menahan
// SEMUA event pembayaran sebagai route-hold durabel
// `ambiguous` tak terikat: event tercatat di qris_notif_log
// SEBELUM ack, dijawab ambiguous agar rantai rute berhenti,
// nol matcher/binding/kredit, dan antrean aplikasi terkuras
// ke antrean operator server (tidak hilang, tidak diteruskan
// ke endpoint legacy berikutnya, tidak di-replay otomatis).
// Heartbeat/test tetap logged agar liveness terlihat.
// Pencabutan penanda tidak melunasi apa pun: baris jeda
// dinilai ulang hanya lewat duplikat dedupe yang sama atau
// pelepasan operator CLI berbukti + cek receipt lintas DB
// (cross_receipt_guard.php). Penanda TIDAK ada di paket:
// keadaan normal = tidak jeda.
if (!defined('PAYLIST_FD_LEGACY_PAUSE_PREFIX')) {
    // Varian route-hold: duplikat sesudah jeda dicabut menilai
    // ulang baris ini seperti route-hold audit83.
    define('PAYLIST_FD_LEGACY_PAUSE_PREFIX',
        'audit83 route-hold lintas billing: audit84 jeda legacy:');
}
function paylist_legacy_pause_active() {
    // Audit85: penanda jeda kandidat di direktori ini ATAU
    // penanda hold eksternal di luar webroot (dipasang infra/
    // operator sebelum port & selama rollback). Penanda ini
    // hanya kandidat: endpoint legacy audit80 tidak mengenal
    // keduanya — sebelum port/sesudah rollback ingress wajib
    // ditahan di lapisan eksternal (route/WAF/proxy/app route
    // hold) dan release dinonaktifkan, bukan mengandalkan
    // penanda ini. Lihat audit85-impl.md SOP route hold.
    return file_exists(__DIR__ . '/LEGACY_PAUSE')
        || file_exists(dirname(__DIR__, 2) . '/PAYLIST_INGRESS_HOLD');
}
function paylist_fd_is_handoff_closed_note($note) {
    return strpos((string)$note, 'audit87 handoff-closed:') === 0
        || strpos((string)$note, 'audit86 handoff-closed:') === 0
        || strpos((string)$note, 'audit85 handoff-closed:') === 0;
}
// Audit87: reservasi origin pending terlihat ingress di baris
// origin sendiri (bukan hanya journal operator): duplikat/
// matcher tidak rebind/mengkonsumsi selama handoff pending
// atau sesudah tujuan commit sebelum closure.
function paylist_fd_is_origin_pending_note($note) {
    return strpos((string)$note, 'audit87 origin-pending:') === 0;
}
function paylist_fd_origin_pending_note($originHash, $destination, $paymentId, $evidenceSha) {
    // <=255 kolom apply_note: bukti persis di journal reservasi.
    return mb_substr('audit87 origin-pending: origin_hash=' . $originHash
        . ' destination=' . $destination
        . ' payment=' . (int)$paymentId
        . '; nol rebind/kredit origin; SLA<=24j', 0, 255);
}
function paylist_fd_origin_pending_hash($note) {
    return preg_match('/^audit87 origin-pending: origin_hash=([0-9a-f]{64}) /',
        (string)$note, $m) === 1 ? $m[1] : null;
}
function paylist_fd_is_legacy_pause_note($note) {
    return strpos((string)$note, 'audit84 jeda legacy:') !== false;
}
function paylist_fd_legacy_pause_note($extra = '') {
    return PAYLIST_FD_LEGACY_PAUSE_PREFIX
        . ' ingress pembayaran dijeda operator (cutover/rollback);'
        . ' event durabel di antrean operator, forwarding ditahan,'
        . ' nol matcher/binding/auto-apply'
        . ($extra !== '' ? '; ' . $extra : '')
        . '; SLA review <=' . PAYLIST_FD_SLA_HOURS . ' jam';
}
// Baris lintas billing: kepemilikan billing belum pasti
// (route-hold/jeda legacy tak terikat). Pelepasan baris ini
// hanya lewat otoritas tunggal CLI containment_release.php
// sesudah cek receipt kedua DB; jalur web menolaknya.
function paylist_fd_is_cross_billing_note($note) {
    return paylist_fd_is_route_hold_note($note)
        || paylist_fd_is_legacy_pause_note($note);
}

function paylist_fd_is_operator_bind_note($note) {
    foreach (['release84 ', 'release83 ', 'containment B release:', 'force-match:', 'lepas-manual-a37:', 'resolve:', 'audit87 origin-pending:', 'audit87 handoff-closed:', 'audit86 handoff-closed:', 'audit85 handoff-closed:'] as $pre) {
        if (strpos((string)$note, $pre) === 0) return true;
    }
    return false;
}
// Audit84 C1: predikat SQL catatan operator terproteksi. Transisi
// karantina/tahan biasa tidak pernah menimpa catatan tuple release
// (release84/release83/legacy operator); hanya transisi release
// bersama yang boleh menulis catatan tuple, dan settlement apply
// mempertahankannya persis dalam transaksi yang sama.
function paylist_fd_protected_note_sql($col = 'apply_note') {
    $conds = [];
    foreach (['release84 ', 'release83 ', 'containment B release:', 'force-match:', 'lepas-manual-a37:', 'resolve:', 'audit87 origin-pending:', 'audit87 handoff-closed:', 'audit86 handoff-closed:', 'audit85 handoff-closed:'] as $pre) {
        $conds[] = "LEFT(COALESCE($col, ''), " . strlen($pre) . ") <> '" . $pre . "'";
    }
    return '(' . implode(' AND ', $conds) . ')';
}
function paylist_fd_provider_ok($provider) {
    return in_array((string)$provider, ['shopeepay', 'gopay', 'lainnya'], true);
}

// Transisi karantina durabel + verifikasi keadaan tersimpan
// persis (Audit83 B5 CAS). Predikat UPDATE adalah compare-
// and-swap atas keadaan yang boleh ditransisikan:
//  - applied_at IS NULL (sudah diterapkan tidak disentuh);
//  - ikatan tersimpan kosong ATAU persis ikatan tujuan
//    (baris karantina terikat TIDAK di-rebind ke kandidat
//    lain oleh duplikat/matcher/direct-apply yang basi);
//  - panggilan tak terikat hanya atas baris logged/ambiguous
//    (baris matched terikat tidak diturunkan/dilepas ikatannya).
// UPDATE tunggal atomik adalah batas commit di autocommit;
// di dalam transaksi pemanggil, commit pemanggil adalah
// batasnya dan ack hanya sesudah itu. Baca-ulang wajib
// persis (status, ikatan, applied_at NULL, catatan persis):
// penulis konkuren yang mengubah keadaan sesudah UPDATE
// membuat fungsi ini false -> pemanggil menjawab 5xx park
// rute sama, bukan ack basi. $mid/$mpf null = tak terikat
// (route-hold/ambigu >1); ikatan lama yang sama dipertahankan.
// $noteOverride untuk route-hold; default catatan karantina.
function paylist_fd_quarantine(mysqli $db, $logId, $mid, $mpf, $candidates = 1, $noteOverride = null, $expected = null) {
    $logId = (int)$logId;
    $mpf = ($mpf === null || (int)$mpf <= 0) ? null : (int)$mpf;
    $mid = ($mid === null || (string)$mid === '') ? null : (string)$mid;
    if (($mpf === null) !== ($mid === null)) return false;
    $note = mb_substr($noteOverride !== null ? (string)$noteOverride
        : paylist_fd_note($mpf ?? 0, $candidates), 0, 255);
    // CAS tambahan snapshot pemanggil (status+catatan persis):
    // penulis konkuren (mis. release operator mengikat matched
    // + catatan bukti) tidak ditimpa transisi basi ini.
    $expSql = ''; $expTypes = ''; $expArgs = [];
    if (is_array($expected)) {
        $expSql = " AND match_status = ? AND apply_note <=> ?";
        $expTypes = 'ss';
        $expArgs = [(string)($expected['match_status'] ?? ''), $expected['apply_note'] ?? null];
    }
    try {
        if ($mpf !== null) {
            $upd = $db->prepare(
                "UPDATE qris_notif_log SET match_status = 'ambiguous', "
                . "matched_id_pelanggan = ?, matched_id_proforma = ?, apply_note = ? "
                . "WHERE id = ? AND applied_at IS NULL "
                . "AND match_status IN ('logged','ambiguous','matched') "
                . "AND (matched_id_proforma IS NULL OR matched_id_proforma = ?) "
                . "AND (matched_id_pelanggan IS NULL OR matched_id_pelanggan = ?) "
                . "AND " . paylist_fd_protected_note_sql() . $expSql
            );
            if ($upd === false) return false;
            $upd->bind_param('sisiis' . $expTypes, $mid, $mpf, $note, $logId, $mpf, $mid, ...$expArgs);
        } else {
            $upd = $db->prepare(
                "UPDATE qris_notif_log SET match_status = 'ambiguous', apply_note = ? "
                . "WHERE id = ? AND applied_at IS NULL "
                . "AND match_status IN ('logged','ambiguous') "
                . "AND matched_id_proforma IS NULL AND matched_id_pelanggan IS NULL "
                . "AND " . paylist_fd_protected_note_sql() . $expSql
            );
            if ($upd === false) return false;
            $upd->bind_param('si' . $expTypes, $note, $logId, ...$expArgs);
        }
        $okExec = $upd->execute();
        $upd->close();
        if (!$okExec) return false;
        $sel = $db->prepare(
            "SELECT match_status, matched_id_pelanggan, matched_id_proforma, "
            . "applied_at, apply_note FROM qris_notif_log WHERE id = ?"
        );
        if ($sel === false) return false;
        $sel->bind_param('i', $logId);
        if (!$sel->execute()) { $sel->close(); return false; }
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
    } catch (Throwable $e) {
        return false;
    }
    if (!$row || $row['match_status'] !== 'ambiguous'
        || $row['applied_at'] !== null
        || (string)($row['apply_note'] ?? '') !== $note) {
        return false;
    }
    if ($mpf !== null && ((int)($row['matched_id_proforma'] ?? 0) !== $mpf
        || (string)($row['matched_id_pelanggan'] ?? '') !== $mid)) {
        return false;
    }
    if ($mpf === null && ($row['matched_id_proforma'] !== null
        || $row['matched_id_pelanggan'] !== null)) {
        return false;
    }
    return true;
}

// Keputusan tahan durabel persis untuk cabang spent/dugaan/
// pencairan (Audit83 B5): baris snapshot $log (logged/matched,
// belum diterapkan) ditransisikan logged + ikatan dilepas +
// catatan persis (+ spent_of bila dinyatakan), dengan CAS
// atas status+ikatan snapshot. Penulis konkuren yang sudah
// mengarantina/mengikat/menerapkan baris membuat CAS gagal
// -> false -> pemanggil 5xx park rute sama; tidak pernah
// downgrade karantina ambiguous, tidak pernah ack logged
// yang diteruskan rantai. Baca-ulang wajib persis.
function paylist_fd_hold_logged(mysqli $db, array $log, $note, $spentOf = null) {
    $logId = (int)($log['id'] ?? 0);
    if ($logId <= 0 || !in_array((string)($log['match_status'] ?? ''), ['logged', 'matched'], true)
        || ($log['applied_at'] ?? null) !== null) {
        return false;
    }
    // Audit84 C1: tahan-logged tidak pernah melepas ikatan
    // tereservasi (no-rebind/no-unbind) dan tidak menimpa catatan
    // tuple operator. Baris terikat adalah keputusan karantina/
    // release yang harus dinilai apa adanya, bukan diturunkan.
    if (($log['matched_id_proforma'] ?? null) !== null
        || ($log['matched_id_pelanggan'] ?? null) !== null
        || paylist_fd_is_operator_bind_note($log['apply_note'] ?? '')) {
        return false;
    }
    $note = mb_substr((string)$note, 0, 255);
    $expMid = $log['matched_id_pelanggan'] ?? null;
    $expMpf = isset($log['matched_id_proforma']) && $log['matched_id_proforma'] !== null
        ? (int)$log['matched_id_proforma'] : null;
    $expStatus = (string)$log['match_status'];
    $expSpent = $spentOf !== null ? (int)$spentOf
        : (!empty($log['spent_of_log_id']) ? (int)$log['spent_of_log_id'] : null);
    try {
        $upd = $db->prepare(
            "UPDATE qris_notif_log SET match_status = 'logged', "
            . "matched_id_pelanggan = NULL, matched_id_proforma = NULL, "
            . "spent_of_log_id = ?, apply_note = ? "
            . "WHERE id = ? AND applied_at IS NULL AND match_status = ? "
            . "AND matched_id_proforma <=> ? AND matched_id_pelanggan <=> ? AND apply_note <=> ?"
        );
        if ($upd === false) return false;
        $expNote = $log['apply_note'] ?? null;
        $upd->bind_param('isisiss', $expSpent, $note, $logId, $expStatus, $expMpf, $expMid, $expNote);
        $okExec = $upd->execute();
        $upd->close();
        if (!$okExec) return false;
        $sel = $db->prepare(
            "SELECT match_status, matched_id_pelanggan, matched_id_proforma, "
            . "applied_at, spent_of_log_id, apply_note FROM qris_notif_log WHERE id = ?"
        );
        if ($sel === false) return false;
        $sel->bind_param('i', $logId);
        if (!$sel->execute()) { $sel->close(); return false; }
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
    } catch (Throwable $e) {
        return false;
    }
    return $row && $row['match_status'] === 'logged'
        && $row['applied_at'] === null
        && $row['matched_id_proforma'] === null
        && $row['matched_id_pelanggan'] === null
        && (($row['spent_of_log_id'] === null && $expSpent === null)
            || (int)($row['spent_of_log_id'] ?? 0) === (int)$expSpent)
        && (string)($row['apply_note'] ?? '') === $note;
}

// Alert operator satu per kasus lewat outbox yang sama dengan
// alert ambigu (UNIQUE log_id; pengiriman alert_worker
// terjadwal, tidak pernah HTTP dari jalur notify). Menghormati
// qris_alert_config.enabled (D35: nonaktif = tidak antre,
// karantina + antrean operator tetap durabel). Isi minimal:
// tanpa nama pelanggan / teks notifikasi mentah.
function paylist_fd_alert(mysqli $db, $logId, $amount, $candidates, $paymentId) {
    $logId = (int)$logId;
    $cfg = $db->query("SELECT wa_number, enabled FROM qris_alert_config ORDER BY id ASC LIMIT 1");
    if (!$cfg || !($row = $cfg->fetch_assoc())) return false;
    if ((int)$row['enabled'] !== 1) return false;
    $waNumber = trim((string)$row['wa_number']);
    if ($waNumber === '') return false;
    $msg = '*Paylist — karantina first-delivery QRIS*' . chr(10)
        . 'Log #' . $logId . ' - Rp' . number_format((int)$amount, 0, ',', '.') . chr(10)
        . (int)$candidates . ' kandidat eligible'
        . ((int)$paymentId > 0 ? ', klaim tereservasi payment ' . (int)$paymentId : '')
        . chr(10)
        . 'Klasifikasi tidak terverifikasi provider: nol auto-apply. '
        . 'Periksa bukti provider independen, lalu lepas manual '
        . '(SLA review <=' . PAYLIST_FD_SLA_HOURS . ' jam).';
    $ins = $db->prepare("INSERT IGNORE INTO qris_alert_outbox (log_id, wa_number, message) VALUES (?, ?, ?)");
    if ($ins === false) return false;
    $ins->bind_param('iss', $logId, $waNumber, $msg);
    $ok = $ins->execute();
    $ins->close();
    return (bool)$ok;
}

// Kosakata respons notify ke aplikasi perute: hanya `logged`
// polos (0 kandidat, belum diputuskan di sini) yang boleh
// diteruskan ke billing berikutnya. Setiap keputusan tahan
// durabel di billing ini dijawab `ambiguous` agar rantai
// berhenti dan event tidak melunasi / hilang di billing lain.
function paylist_fd_response_status(array $mres) {
    $status = (string)($mres['status'] ?? 'logged');
    if ($status === 'logged'
        && (!empty($mres['quarantined']) || !empty($mres['disbursement'])
            || !empty($mres['route_hold'])
            || !empty($mres['spent']) || !empty($mres['suspected']))) {
        return 'ambiguous';
    }
    return $status;
}
