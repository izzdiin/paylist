<?php
require_once __DIR__ . '/c2_fence.php';
require_once __DIR__ . '/disburse_guard.php'; // Audit88
require_once __DIR__ . '/first_delivery_guard.php'; // Audit88 // Audit34: dipulihkan dari .bak-20261205-fenceentry — qris_resolve_spent/qris_force_match memanggil c2_fence_check_commit().
/**
 * Matcher bersama notifikasi QRIS v2New + re-match operator (perbaikan C2,
 * desain 08-c2-operator-rematch-design-v1.0.md).
 *
 * Diekstrak VERBATIM dari bayarQR/notify.php — rumus nominal TIDAK berubah:
 * nominal = ceil(dasar) + ceil(dasar * 0,7%) + kode_unik, dasar =
 * total_tagihan (atau hitung ulang komponen bila kosong).
 *
 * ATURAN KANDIDAT (C6, keputusan user 23 Nov 2026 21:13; Audit54 +
 * Audit55 14 Des 2026): kandidat = SEMUA proforma UNPAID, PENDING,
 * atau EXPIRED yang sudah berkode unik — disamakan dengan warganet
 * ("periksa semua tunggakan"). PENDING/EXPIRED ikut karena
 * kanal callback (Midtrans/Tripay) dapat menandai tagihan PENDING
 * lalu EXPIRED sebelum notifikasi QRIS tiba; mengecualikannya membuat
 * pembayaran yang sah tercatat logged tanpa match (insiden warganet
 * 14 Des 2026). EXPIRED tanpa kode unik tetap bukan kandidat.
 * Klaim atomik apply (UPDATE ... status IN ('UNPAID','PENDING','EXPIRED')) adalah
 * titik serialisasi lintas kanal: kanal pertama yang mengubah ke PAID
 * menang, kanal berikutnya kalah klaim tanpa kredit kedua.
 * Sebelumnya hanya proforma TERBARU tiap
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
 *   qris_duplicate_rematch($db, $dedupeKey) — Audit55: duplikat dedupe
 *       atas baris `logged` di-re-match (bukan short-circuit status
 *       tersimpan); duplikat matched/ambiguous/spent/applied idempoten.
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
 *   qris_ambiguous_alert($db, $logId, $candidates) — titik hook alert kasus
 *       ambigu (keputusan C1). NO-OP: channel alert diputuskan berjalan di
 *       sisi APLIKASI Android (Stage D); WA/email dari server DIPENDING.
 *       Hook dipertahankan sebagai titik integrasi bila WA/email nanti
 *       dibutuhkan.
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
 * tanpa auto-sweep — re-match hanya dipicu operator (qris_rematch.php),
 * hook kode-birth, atau duplikat dedupe notify atas baris `logged`
 * (Audit55), dan setiap re-match tercatat (rematch_count,
 * last_rematch_at, rematched_by).
 */

// Audit34 (11 Des 2026, staging deV2): lapisan klaim-resi dipulihkan
// selektif dari qris_match.php.bak-20261205-fenceentry — qris_receipt_ref,
// qris_touch_receipt_ref, qris_spent_source, qris_evidence_*,
// qris_bind_evidence, qris_claim_receipt_ref, qris_resolve_spent,
// qris_force_match — TANPA menimpa perbaikan terbaru (fix2 loser rematch,
// fix3 deny sync CAS, epoch sumber, tombstone late QR, alert outbox
// Audit31, fail-closed refresh). qris_apply.php: fallback diam-diam
// function_exists pada klaim diganti fail-closed.

// Audit40 poin 2 (keputusan owner 12 Des 2026): tanggal manual =
// tanggal server zona Asia/Jakarta EKSPLISIT di kode, bukan timezone
// container/DB/default PHP. $timestamp null = sekarang.
function qris_tanggal_wib($timestamp = null) {
    $ts = $timestamp === null ? time() : (int)$timestamp;
    return (new DateTimeImmutable('@' . $ts))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
        ->format('Y-m-d');
}
function qris_expected_nominal($dasar, $kode) {
    $dasarInt = (int)ceil((float)$dasar);
    return $dasarInt + (int)ceil($dasarInt * 0.007) + (int)$kode;
}

// Audit80 (insiden Dudin 89049, 16 Des 2026): notifikasi PENCAIRAN
// DANA merchant (GoPay Merchant: judul "Pencairan dana berhasil",
// teks "Proses pencairan dana sebesar Rp... telah selesai") BUKAN
// pembayaran pelanggan. Nominal pencairan bisa sama persis dengan
// nominal transaksi (satu-satunya transaksi hari itu) sehingga
// tanpa saringan ini ia cocok ke tagihan UNPAID berkode dan
// melunasi kedua kalinya. Frasa sempit "pencairan dana"
// (case-insensitive, spasi fleksibel) pada judul/teks; notifikasi
// pembayaran asli tidak memuat frasa ini. Baris pencairan tetap
// tercatat di log untuk audit, tetapi tidak pernah jadi kandidat
// match/apply dan tidak bisa dilepas lewat rematch/force-match/
// resolve/pelepasan manual.
if (!function_exists('qris_is_disbursement_notification')) {
function qris_is_disbursement_notification($title, $text) {
    // Per bidang, bukan gabungan: frasa yang terbelah judul/teks
    // bukan notifikasi pencairan.
    return preg_match('/pencairan\s+dana/i', (string)$title) === 1
        || preg_match('/pencairan\s+dana/i', (string)$text) === 1;
}
}
if (!function_exists('qris_log_is_disbursement')) {
function qris_log_is_disbursement(mysqli $db, $logId) {
    $sel = $db->prepare("SELECT raw_title, raw_text FROM qris_notif_log WHERE id = ?");
    if ($sel === false) { return true; } // fail-closed
    $logId = (int)$logId;
    $sel->bind_param('i', $logId);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ? qris_is_disbursement_notification($row['raw_title'] ?? '', $row['raw_text'] ?? '') : false;
}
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

// =====================================================================
// Audit56 D36 (keputusan owner relay PR #8 7694695881, 14 Des 2026) —
// retensi EXPIRED berkode unik, staging saja. Default 30 hari sejak
// expired_at, configurable per merchant (paylist_retention_config,
// merchant_key = router baris proforma, fallback baris 'default',
// fallback akhir 30 bila belum ada baris konfigurasi). Matcher,
// alokator, halaman bayar, dan apply memakai kebijakan + clock yang SAMA
// di bawah ini: EXPIRED berkode eligible hanya bila code_retired_at
// kosong, expired_at valid, dan now_utc < expired_at + retensi hari;
// pada/setelah batas ia retired. Semua stempel D36 adalah UTC
// eksplisit: kolom expired_at/code_retired_at DATETIME menyimpan
// waktu UTC (bukan zona DB/PHP), perbandingan dalam epoch detik.
// updated_at TIDAK dipakai. expired_at hilang/invalid/di masa depan
// atau konfigurasi invalid = fail-closed: tidak eligible, tetapi
// kode tetap terpegang alokator (held) sampai operator membetulkan
// expired_at — kode tidak dilepas atas data yang tidak terbukti.
// Pensiun (retire) TIDAK menghapus apa pun: kode_unik tetap di baris
// proforma, durable spent claim/bukti/riwayat utuh; yang ditulis
// adalah tombstone alokasi append-only paylist_code_tombstone +
// tombstone total legacy Audit33 (nominal pensiun tidak diterbitkan
// ulang dan tidak cocok ke invoice baru) + code_retired_at.
// Perubahan konfigurasi tidak menghidupkan alokasi retired:
// code_retired_at/tombstone diperiksa sebelum retensi, permanen.
// Clock uji: env QRIS_D36_NOW_UTC (epoch atau 'Y-m-d H:i:s' UTC)
// hanya untuk harness staging; tidak ada jalur HTTP yang mengisinya.
// Nilai env invalid = clock null = EXPIRED tidak eligible (fail-closed).
// =====================================================================
function qris_d36_parse_utc($s) {
    if (!is_string($s)) return null;
    $s = trim($s);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $s, $m)) return null;
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    if ((int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59) return null;
    $ts = gmmktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
    return $ts === false ? null : $ts;
}
function qris_d36_now_ts() {
    $env = getenv('QRIS_D36_NOW_UTC');
    if ($env === false || trim((string)$env) === '') return time();
    $env = trim((string)$env);
    if (preg_match('/^\d{1,12}$/', $env)) return (int)$env;
    return qris_d36_parse_utc($env);
}
// =====================================================================
// Audit58 D36 merchant identity (staging): ID merchant opaque stabil
// di paylist_merchant_registry (mid_<32hex> acak, sekali dibuat tidak
// berubah; rename hanya display_name). Kunci identitas = SHA-256 nama
// persis sesudah trim (case dipertahankan, panjang penuh di-hash,
// tanpa truncasi 191 dan tanpa kolasi case-insensitive). Merchant
// kosong/null = sentinel eksplisit '__default__', terbedakan dari
// merchant yang benar-benar bernama 'default'. Snapshot
// merchant_id_snapshot pada baris invoice ditulis saat alokasi /
// transisi EXPIRED (pertama menang, trigger DB menolak perubahan),
// eligibilitas/held/retire membaca snapshot itu saja — rename
// router sesudahnya tidak menghidupkan/memensiunkan prematur.
// Baris berkode tanpa snapshot (insert langsung melewati alokator)
// fail-closed: EXPIRED tidak eligible, kode held, tidak di-retire,
// sampai snapshot operator qris_d36_snapshot_merchant().
// Konfigurasi retensi berkunci merchant_id biner; 'default' literal
// kini merchant biasa, konfigurasi default hanya lewat '__default__'.
// =====================================================================
function qris_d36_default_merchant_id() { return '__default__'; }
function qris_d36_merchant_name_hash($raw) {
    $m = trim((string)($raw ?? ''));
    if ($m === '') return hash('sha256', "paylist-default-sentinel-v1\0");
    return hash('sha256', "paylist-merchant-v1\0" . $m);
}
function qris_d36_merchant_key($row) {
    // Kompatibilitas lama: kembalikan snapshot opaque, bukan nama.
    $snap = $row['merchant_id_snapshot'] ?? null;
    // Audit72: tanpa snapshot persisten tidak ada merchant;
    // label/router kosong bukan __default__ diam-diam.
    return ($snap !== null && $snap !== '') ? (string)$snap : null;
}
// ===== Audit59 D36: ID merchant otoritatif, label bukan identitas =====
// Identitas = merchant_id opaque yang dibuat eksplisit
// (create_merchant) dan dibawa invoice lewat snapshot_by_id.
// Nama/display/alias HANYA label: resolve nama tidak lagi membuat
// ID baru (auto-create audit58 dihapus) dan fail-closed bila nama
// tidak dikenal, sudah di-rename pergi (alias tertutup), atau pernah
// dipakai merchant lain (reuse/ambigu). Rename menutup alias lama
// dan membuka alias baru untuk merchant_id yang SAMA. Reuse nama
// lama oleh merchant baru wajib create eksplisit + snapshot_by_id;
// resolve nama lama sesudah reuse tetap fail-closed (ambigu historis).
// Semantik konfigurasi/deadline: set_retention menaikkan
// config_version monoton per merchant, effective_from_utc = waktu
// commit UTC. Deadline baris = expired_at + retention_days versi
// yang efektif saat transisi EXPIRED kanonis, di-snapshot immutable
// (retention_days_snapshot/config_version_snapshot/deadline_utc).
// Perubahan konfigurasi sesudah expiry TIDAK memendekkan/
// memanjangkan deadline baris itu dan tidak menghidupkan retired;
// ia berlaku untuk baris yang expire sesudah effective_from.
// Eligible/held/retire membaca deadline snapshot; EXPIRED berkode
// tanpa deadline snapshot = fail-closed held, tidak eligible/retire.
function qris_d36_alias_hash($raw) {
    return hash('sha256', "paylist-merchant-alias-v1\0" . trim((string)$raw));
}
function qris_d36_create_merchant($db, $displayName, $provenance = 'create-a59') {
    $db->query("SET @paylist_writer_version = 2");
    $name = trim((string)$displayName);
    if ($name === '' || mb_strlen($name) > 512) return null;
    $hash = qris_d36_alias_hash($name);
    try {
        $db->begin_transaction();
        $st = $db->prepare("SELECT COUNT(*) n FROM paylist_merchant_alias WHERE alias_hash = ? AND valid_to_utc IS NULL FOR UPDATE");
        $st->bind_param('s', $hash); $st->execute();
        $n = (int)$st->get_result()->fetch_assoc()['n']; $st->close();
        if ($n > 0) { $db->rollback(); return null; } // nama sedang aktif milik merchant lain
        $id = 'mid_' . bin2hex(random_bytes(16));
        $nameHash = hash('sha256', 'paylist-merchant-id-v2' . "\0" . $id);
        $prov = mb_substr((string)$provenance, 0, 64);
        $ins = $db->prepare("INSERT INTO paylist_merchant_registry (merchant_id, name_hash, display_name, is_default, created_at_utc, provenance) VALUES (?, ?, ?, 0, UTC_TIMESTAMP(), ?)");
        $ins->bind_param('ssss', $id, $nameHash, $name, $prov); $ins->execute(); $ins->close();
        $al = $db->prepare("INSERT INTO paylist_merchant_alias (merchant_id, alias_name, alias_hash, kind, valid_from_utc, valid_to_utc, provenance) VALUES (?, ?, ?, 'created', UTC_TIMESTAMP(), NULL, ?)");
        $al->bind_param('ssss', $id, $name, $hash, $prov); $al->execute(); $al->close();
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $x) {}
        error_log('D36 create merchant GAGAL: ' . get_class($e));
        return null;
    }
}
function qris_d36_add_alias($db, $merchantId, $alias, $provenance = 'alias-a59') {
    $db->query("SET @paylist_writer_version = 2");
    $name = trim((string)$alias);
    if ($name === '' || mb_strlen($name) > 512) return false;
    if (!preg_match('/^mid_[0-9a-f]{32}$/', (string)$merchantId)) return false;
    $hash = qris_d36_alias_hash($name);
    try {
        $db->begin_transaction();
        $st = $db->prepare("SELECT merchant_id FROM paylist_merchant_alias WHERE alias_hash = ? FOR UPDATE");
        $st->bind_param('s', $hash); $st->execute();
        $res = $st->get_result(); $owners = [];
        while ($r = $res->fetch_assoc()) $owners[$r['merchant_id']] = true;
        $st->close();
        if (count($owners) > 0 && !isset($owners[$merchantId])) { $db->rollback(); return false; }
        if (count($owners) > 1) { $db->rollback(); return false; }
        $prov = mb_substr((string)$provenance, 0, 64);
        $al = $db->prepare("INSERT INTO paylist_merchant_alias (merchant_id, alias_name, alias_hash, kind, valid_from_utc, valid_to_utc, provenance) VALUES (?, ?, ?, 'alias', UTC_TIMESTAMP(), NULL, ?)");
        $al->bind_param('ssss', $merchantId, $name, $hash, $prov); $al->execute(); $al->close();
        $db->commit();
        return true;
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $x) {}
        return false;
    }
}
function qris_d36_snapshot_merchant_by_id($db, $invoiceId, $merchantId, $source = 'by-id-a59') {
    $db->query("SET @paylist_writer_version = 2");
    $invoiceId = (int)$invoiceId;
    if ($merchantId !== '__default__' && !preg_match('/^mid_[0-9a-f]{32}$/', (string)$merchantId)) return null;
    try {
        $st = $db->prepare("SELECT merchant_id FROM paylist_merchant_registry WHERE merchant_id = ?");
        $st->bind_param('s', $merchantId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) return null; // ID tidak terdaftar: fail-closed
        $src = mb_substr((string)$source, 0, 32);
        $upd = $db->prepare("UPDATE proforma SET merchant_id_snapshot = ?, merchant_snapshot_at_utc = UTC_TIMESTAMP(), merchant_snapshot_source = ? WHERE id = ? AND merchant_id_snapshot IS NULL");
        $upd->bind_param('ssi', $merchantId, $src, $invoiceId);
        $upd->execute(); $n = $upd->affected_rows; $upd->close();
        if ($n === 1) return $merchantId;
        return qris_d36_merchant_id_for_row($db, ['id' => $invoiceId]);
    } catch (Throwable $e) {
        error_log('D36 snapshot by-id GAGAL: ' . get_class($e));
        return null;
    }
}
function qris_d36_retention_config_for($db, $merchantId) {
    if (!is_string($merchantId) || !preg_match('/^(__default__|mid_[0-9a-f]{32})$/', $merchantId)) return null;
    try {
        foreach (array_unique([$merchantId, '__default__']) as $key) {
            $st = $db->prepare("SELECT retention_days, config_version, effective_from_utc FROM paylist_retention_config WHERE merchant_id = ?");
            if ($st === false) return null;
            $st->bind_param('s', $key);
            if (!$st->execute()) { $st->close(); return null; }
            $row = $st->get_result()->fetch_assoc(); $st->close();
            if ($row) {
                $d = $row['retention_days'];
                if (!is_numeric($d) || (int)$d != $d || (int)$d < 1 || (int)$d > 3650) return null;
                return ['days' => (int)$d, 'version' => (int)($row['config_version'] ?? 1),
                        'effective_from_utc' => $row['effective_from_utc'] ?? null, 'merchant_id' => $key];
            }
        }
        return ['days' => 30, 'version' => 0, 'effective_from_utc' => null, 'merchant_id' => '__default__'];
    } catch (Throwable $e) { return null; }
}
function qris_d36_deadline_for_row($db, $row) {
    $dl = $row['retention_deadline_utc'] ?? null;
    if ($dl !== null && $dl !== '') return qris_d36_parse_utc($dl);
    $id = isset($row['id']) ? (int)$row['id'] : 0;
    if ($id <= 0) return null;
    try {
        $st = $db->prepare("SELECT retention_deadline_utc FROM proforma WHERE id = ?");
        if ($st === false) return null;
        $st->bind_param('i', $id); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r || $r['retention_deadline_utc'] === null || $r['retention_deadline_utc'] === '') return null;
        return qris_d36_parse_utc($r['retention_deadline_utc']);
    } catch (Throwable $e) { return null; }
}

function qris_d36_resolve_merchant_id($db, $rawName, $provenance = 'resolve-a59') {
    // Audit59: label -> ID hanya lewat alias terbuka yang tidak ambigu
    // historis. Tidak pernah membuat merchant/ID baru dari nama.
    $m = trim((string)($rawName ?? ''));
    // Audit72: label kosong TIDAK memetakan __default__/BANGKA.
    if ($m === '') return null;
    if (mb_strlen($m) > 512) return null;
    $hash = qris_d36_alias_hash($m);
    try {
        $st = $db->prepare("SELECT merchant_id, valid_to_utc FROM paylist_merchant_alias WHERE alias_hash = ?");
        if ($st === false) return null;
        $st->bind_param('s', $hash); $st->execute();
        $res = $st->get_result(); $owners = []; $open = [];
        while ($r = $res->fetch_assoc()) {
            $owners[$r['merchant_id']] = true;
            if ($r['valid_to_utc'] === null) $open[$r['merchant_id']] = true;
        }
        $st->close();
        if (count($owners) !== 1 || count($open) !== 1) return null;
        return (string)array_key_first($open);
    } catch (Throwable $e) {
        error_log('D36 resolve merchant GAGAL: ' . get_class($e));
        return null;
    }
}

function qris_d36_rename_merchant($db, $merchantId, $newDisplayName) {
    $db->query("SET @paylist_writer_version = 2");
    $name = trim((string)$newDisplayName);
    if ($name === '' || mb_strlen($name) > 512) return false;
    if (!preg_match('/^mid_[0-9a-f]{32}$/', (string)$merchantId)) return false;
    $newHash = qris_d36_alias_hash($name);
    try {
        $db->begin_transaction();
        $st = $db->prepare("SELECT display_name FROM paylist_merchant_registry WHERE merchant_id = ? AND is_default = 0 FOR UPDATE");
        $st->bind_param('s', $merchantId); $st->execute();
        $cur = $st->get_result()->fetch_assoc(); $st->close();
        if (!$cur) { $db->rollback(); return false; }
        $oldName = trim((string)($cur['display_name'] ?? ''));
        if ($oldName === $name) { $db->commit(); return true; }
        // Nama baru tidak boleh pernah dipakai merchant lain / sedang terbuka di lain.
        $st = $db->prepare("SELECT merchant_id, valid_to_utc FROM paylist_merchant_alias WHERE alias_hash = ? FOR UPDATE");
        $st->bind_param('s', $newHash); $st->execute();
        $res = $st->get_result(); $bad = false;
        while ($r = $res->fetch_assoc()) { if ($r['merchant_id'] !== $merchantId) $bad = true; }
        $st->close();
        if ($bad) { $db->rollback(); return false; }
        if ($oldName !== '') {
            $oldHash = qris_d36_alias_hash($oldName);
            $cl = $db->prepare("UPDATE paylist_merchant_alias SET valid_to_utc = UTC_TIMESTAMP() WHERE merchant_id = ? AND alias_hash = ? AND valid_to_utc IS NULL");
            $cl->bind_param('ss', $merchantId, $oldHash); $cl->execute(); $cl->close();
        }
        $up = $db->prepare("UPDATE paylist_merchant_registry SET display_name = ? WHERE merchant_id = ? AND is_default = 0");
        $up->bind_param('ss', $name, $merchantId);
        $ok = $up->execute() && $up->affected_rows === 1; $up->close();
        if (!$ok) { $db->rollback(); return false; }
        $al = $db->prepare("INSERT INTO paylist_merchant_alias (merchant_id, alias_name, alias_hash, kind, valid_from_utc, valid_to_utc, provenance) VALUES (?, ?, ?, 'rename_to', UTC_TIMESTAMP(), NULL, 'rename-a59')");
        $al->bind_param('sss', $merchantId, $name, $newHash); $al->execute(); $al->close();
        $db->commit();
        return true;
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $x) {}
        return false;
    }
}
function qris_d36_merchant_id_for_row($db, $row) {
    $snap = $row['merchant_id_snapshot'] ?? null;
    if ($snap !== null && $snap !== '') return (string)$snap;
    $id = isset($row['id']) ? (int)$row['id'] : 0;
    if ($id <= 0) return null;
    try {
        $st = $db->prepare("SELECT merchant_id_snapshot FROM proforma WHERE id = ?");
        if ($st === false) return null;
        $st->bind_param('i', $id); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r || $r['merchant_id_snapshot'] === null || $r['merchant_id_snapshot'] === '') return null;
        return (string)$r['merchant_id_snapshot'];
    } catch (Throwable $e) { return null; }
}
// Snapshot pertama-menang dari nama merchant baris saat ini. Dipanggil
// alokator, transisi EXPIRED, atau operator untuk baris tanpa snapshot.
function qris_d36_snapshot_merchant($db, $invoiceId, $source = 'operator-a58') {
    $invoiceId = (int)$invoiceId;
    try {
        $st = $db->prepare("SELECT router AS nm, merchant_id_snapshot FROM proforma WHERE id = ?");
        if ($st === false) return null;
        $st->bind_param('i', $invoiceId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) return null;
        if ($r['merchant_id_snapshot'] !== null && $r['merchant_id_snapshot'] !== '') return (string)$r['merchant_id_snapshot'];
        $mid = qris_d36_resolve_merchant_id($db, $r['nm'], $source);
        if ($mid === null) return null;
        $src = mb_substr((string)$source, 0, 32);
        $upd = $db->prepare("UPDATE proforma SET merchant_id_snapshot = ?, merchant_snapshot_at_utc = UTC_TIMESTAMP(), merchant_snapshot_source = ? WHERE id = ? AND merchant_id_snapshot IS NULL");
        if ($upd === false) return null;
        $upd->bind_param('ssi', $mid, $src, $invoiceId);
        $upd->execute(); $n = $upd->affected_rows; $upd->close();
        if ($n === 1) return $mid;
        return qris_d36_merchant_id_for_row($db, ['id' => $invoiceId]);
    } catch (Throwable $e) {
        error_log('D36 snapshot merchant GAGAL: ' . get_class($e));
        return null;
    }
}
// Retensi hari per merchant_id opaque, atau null bila konfigurasi
// tidak terbaca/invalid (fail-closed). Tanpa baris merchant maupun
// sentinel = default owner 30 hari.
function qris_d36_retention_days($db, $merchantId) {
    if (!is_string($merchantId) || !preg_match('/^(__default__|mid_[0-9a-f]{32})$/', $merchantId)) return null;
    try {
        foreach (array_unique([$merchantId, '__default__']) as $key) {
            $st = $db->prepare("SELECT retention_days FROM paylist_retention_config WHERE merchant_id = ?");
            if ($st === false) return null;
            $st->bind_param('s', $key);
            if (!$st->execute()) { $st->close(); return null; }
            $row = $st->get_result()->fetch_assoc();
            $st->close();
            if ($row) {
                $d = $row['retention_days'];
                if (!is_numeric($d) || (int)$d != $d || (int)$d < 1 || (int)$d > 3650) return null;
                return (int)$d;
            }
        }
        return 30;
    } catch (Throwable $e) {
        error_log('D36 retensi tidak terbaca: ' . get_class($e));
        return null;
    }
}
// Ubah konfigurasi retensi (operator). $merchant: '__default__'
// (sentinel), merchant_id opaque terdaftar, atau nama merchant persis
// (di-resolve ke registry). Nama kosong ditolak — default wajib
// eksplisit. Tidak menyentuh baris retired/tombstone.

function qris_d36_set_retention($db, $merchant, $days, $oleh) {
    $db->query("SET @paylist_writer_version = 2");
    $merchant = trim((string)$merchant);
    if ($merchant === '' || mb_strlen($merchant) > 512) return ['ok' => false, 'note' => 'merchant tidak valid (default wajib __default__)'];
    if (!is_numeric($days) || (int)$days != $days || (int)$days < 1 || (int)$days > 3650) return ['ok' => false, 'note' => 'retention_days harus bilangan bulat 1..3650'];
    $days = (int)$days;
    if ($merchant === '__default__') {
        $mid = '__default__'; $display = '__default__';
    } elseif (preg_match('/^mid_[0-9a-f]{32}$/', $merchant)) {
        $mid = $merchant;
        try {
            $st = $db->prepare("SELECT display_name FROM paylist_merchant_registry WHERE merchant_id = ?");
            $st->bind_param('s', $mid); $st->execute();
            $r = $st->get_result()->fetch_assoc(); $st->close();
            if (!$r) return ['ok' => false, 'note' => 'merchant_id tidak terdaftar'];
            $display = (string)($r['display_name'] ?? $mid);
        } catch (Throwable $e) { return ['ok' => false, 'note' => 'registry tidak terbaca']; }
    } else {
        // Nama hanya label alias terbuka tak-ambigu; tidak auto-create.
        $mid = qris_d36_resolve_merchant_id($db, $merchant, 'config-a59');
        if ($mid === null) return ['ok' => false, 'note' => 'nama merchant tidak dikenal/ambigu/tertutup — pakai merchant_id'];
        $display = $merchant;
    }
    $nowUtc = gmdate('Y-m-d H:i:s', time());
    $oleh = mb_substr((string)$oleh, 0, 64);
    try {
        $db->begin_transaction();
        $st = $db->prepare("INSERT INTO paylist_retention_config (merchant_id, merchant_key, retention_days, updated_at_utc, updated_by, config_version, effective_from_utc) VALUES (?, ?, ?, ?, ?, 1, ?) ON DUPLICATE KEY UPDATE merchant_key = VALUES(merchant_key), retention_days = VALUES(retention_days), updated_at_utc = VALUES(updated_at_utc), updated_by = VALUES(updated_by), config_version = config_version + 1, effective_from_utc = VALUES(effective_from_utc)");
        if ($st === false) { $db->rollback(); return ['ok' => false, 'note' => 'prepare gagal']; }
        $st->bind_param('ssisss', $mid, $display, $days, $nowUtc, $oleh, $nowUtc);
        $ok = $st->execute(); $st->close();
        if (!$ok) { $db->rollback(); return ['ok' => false, 'note' => 'tulis gagal']; }
        $cfg = qris_d36_retention_config_for($db, $mid);
        $hist = $db->prepare("INSERT INTO paylist_retention_config_history (merchant_id, config_version, retention_days, effective_from_utc, updated_by) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE retention_days = VALUES(retention_days), effective_from_utc = VALUES(effective_from_utc), updated_by = VALUES(updated_by)");
        if ($hist === false) { $db->rollback(); return ['ok' => false, 'note' => 'riwayat config prepare gagal']; }
        $histVer = (int)($cfg['version'] ?? 1);
        $hist->bind_param('siiss', $mid, $histVer, $days, $nowUtc, $oleh);
        $histOk = $hist->execute(); $hist->close();
        if (!$histOk) { $db->rollback(); return ['ok' => false, 'note' => 'riwayat config tulis gagal']; }
        $db->commit();
        return ['ok' => true, 'merchant_id' => $mid, 'merchant_key' => $mid, 'retention_days' => $days,
                'config_version' => $cfg['version'] ?? null, 'effective_from_utc' => $cfg['effective_from_utc'] ?? $nowUtc];
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $x) {}
        return ['ok' => false, 'note' => 'gagal: ' . get_class($e)];
    }
}
// Eligible auto-match/apply. $row wajib memuat status, kode_unik, dan
// untuk EXPIRED juga expired_at, code_retired_at, router.

function qris_d36_row_eligible($db, $row, $now = null) {
    if (($row['kode_unik'] ?? null) === null) return false;
    $status = (string)($row['status'] ?? '');
    if ($status === 'UNPAID' || $status === 'PENDING') return true;
    if ($status !== 'EXPIRED') return false;
    if (!empty($row['code_retired_at'])) return false;
    if ($now === null) $now = qris_d36_now_ts();
    if ($now === null) return false;
    $expired = qris_d36_parse_utc($row['expired_at'] ?? null);
    if ($expired === null || $expired > $now) return false;
    $mid = qris_d36_merchant_id_for_row($db, $row);
    if ($mid === null) return false;
    $deadline = qris_d36_deadline_for_row($db, $row);
    if ($deadline === null) return false; // tanpa deadline snapshot: fail-closed
    return $now < $deadline;
}
// Terpegang alokator/checkout: UNPAID/PENDING berkode selalu; EXPIRED
// berkode selama eligible ATAU datanya tidak terbukti (expired_at
// hilang/invalid, konfigurasi/clock invalid) — fail-closed. Bebas
// hanya bila sudah retired atau batas retensi terbukti terlampaui
// (sweep menanam tombstone sebelum kode dipakai ulang).

function qris_d36_row_held($db, $row, $now = null) {
    if (($row['kode_unik'] ?? null) === null) return false;
    $status = (string)($row['status'] ?? '');
    if ($status === 'UNPAID' || $status === 'PENDING') return true;
    if ($status !== 'EXPIRED') return false;
    if (!empty($row['code_retired_at'])) return false;
    if ($now === null) $now = qris_d36_now_ts();
    if ($now === null) return true;
    $expired = qris_d36_parse_utc($row['expired_at'] ?? null);
    if ($expired === null) return true;
    $mid = qris_d36_merchant_id_for_row($db, $row);
    if ($mid === null) return true;
    $deadline = qris_d36_deadline_for_row($db, $row);
    if ($deadline === null) return true;
    return $now < $deadline;
}
// Nominal bertombstone D36: nominal => invoice_id pemilik pensiun.
// Baca gagal = exception (pemanggil fail-closed).
function qris_d36_tombstone_nominals($db) {
    $res = $db->query("SELECT expected_nominal, invoice_id FROM paylist_code_tombstone");
    if ($res === false) throw new RuntimeException('tombstone D36 tidak terbaca');
    $out = [];
    while ($r = $res->fetch_assoc()) {
        $n = (int)$r['expected_nominal'];
        if (!isset($out[$n])) $out[$n] = (int)$r['invoice_id'];
    }
    $res->free();
    return $out;
}
// Pensiunkan satu baris EXPIRED yang batasnya terbukti terlampaui.
// Pemanggil memegang transaksi (sweep/alokator); baris dikunci
// FOR UPDATE sehingga lomba retire vs settle serial: settle yang
// menang mengubah status ke PAID (retire melewati), retire yang
// menang menulis code_retired_at (apply auto menolak di bawah kunci).
// Idempoten: baris retired/status lain/belum batas = false tanpa tulis.
function qris_d36_retire_one($db, $proformaId, $now = null) {
    if ($now === null) $now = qris_d36_now_ts();
    if ($now === null) return false;
    $st = $db->prepare("SELECT id, idtrx, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, expired_at, code_retired_at, router, merchant_id_snapshot, retention_days_snapshot, retention_config_version_snapshot, retention_deadline_utc FROM proforma WHERE id = ? FOR UPDATE");
    if ($st === false) throw new RuntimeException('D36 retire prepare gagal');
    $proformaId = (int)$proformaId;
    $st->bind_param('i', $proformaId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row || $row['status'] !== 'EXPIRED' || $row['kode_unik'] === null || !empty($row['code_retired_at'])) return false;
    $expired = qris_d36_parse_utc($row['expired_at'] ?? null);
    if ($expired === null || $expired > $now) return false;
    $merchant = $row['merchant_id_snapshot'] ?? null;
    if ($merchant === null || $merchant === '') return false; // tanpa snapshot: held, operator snapshot dulu
    $deadline = qris_d36_deadline_for_row($db, $row);
    if ($deadline === null) return false; // tanpa deadline snapshot: held
    $days = isset($row['retention_days_snapshot']) && $row['retention_days_snapshot'] !== null ? (int)$row['retention_days_snapshot'] : (int)round(($deadline - $expired) / 86400);
    if ($now < $deadline) return false;
    $nominal = qris_expected_nominal(qris_base_from_proforma_row($row), (int)$row['kode_unik']);
    $retiredUtc = gmdate('Y-m-d H:i:s', $now);
    $ins = $db->prepare("INSERT INTO paylist_code_tombstone (invoice_id, idtrx, merchant_key, merchant_id, kode_unik, expected_nominal, expired_at_utc, retired_at_utc, retention_days, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'd36-retention') ON DUPLICATE KEY UPDATE id = id");
    if ($ins === false) throw new RuntimeException('D36 tombstone prepare gagal');
    $kode = (int)$row['kode_unik'];
    $ins->bind_param('isssiissi', $proformaId, $row['idtrx'], $merchant, $merchant, $kode, $nominal, $row['expired_at'], $retiredUtc, $days);
    if (!$ins->execute()) { $ins->close(); throw new RuntimeException('D36 tombstone tulis gagal'); }
    $ins->close();
    // Tombstone total legacy Audit33: nominal pensiun tidak cocok ke
    // invoice baru dan tidak diterbitkan ulang alokator, walau kode
    // yang sama bebas untuk nominal lain.
    qris_tombstone_retire($db, $nominal, 'd36-retention', 'deV2 proforma ' . $proformaId);
    $upd = $db->prepare("UPDATE proforma SET code_retired_at = ? WHERE id = ? AND status = 'EXPIRED' AND code_retired_at IS NULL");
    if ($upd === false) throw new RuntimeException('D36 retire update prepare gagal');
    $upd->bind_param('si', $retiredUtc, $proformaId);
    if (!$upd->execute() || $upd->affected_rows !== 1) { $upd->close(); throw new RuntimeException('D36 retire update gagal'); }
    $upd->close();
    return true;
}
// Sweep pensiun. Di dalam transaksi pemanggil (alokator): tanpa
// begin/commit sendiri, kegagalan melempar agar pemanggil rollback
// fail-closed. Berdiri sendiri: satu transaksi per baris.
function qris_d36_retire_sweep($db, $now = null, $limit = 500) {
    if ($now === null) $now = qris_d36_now_ts();
    $out = ['checked' => 0, 'retired' => 0, 'errors' => 0];
    if ($now === null) return $out;
    $limit = max(1, min(5000, (int)$limit));
    $res = $db->query("SELECT id FROM proforma WHERE status = 'EXPIRED' AND kode_unik IS NOT NULL AND code_retired_at IS NULL AND expired_at IS NOT NULL ORDER BY id ASC LIMIT " . $limit);
    if ($res === false) throw new RuntimeException('D36 sweep tidak terbaca');
    $ids = [];
    while ($r = $res->fetch_assoc()) $ids[] = (int)$r['id'];
    $res->free();
    $txRes = $db->query("SELECT @@in_transaction AS it");
    $txRow = $txRes ? $txRes->fetch_assoc() : null;
    $inTx = $txRow && (int)$txRow['it'] === 1;
    foreach ($ids as $id) {
        $out['checked']++;
        if ($inTx) {
            if (qris_d36_retire_one($db, $id, $now)) $out['retired']++;
        } else {
            try {
                $db->begin_transaction();
                $done = qris_d36_retire_one($db, $id, $now);
                $db->commit();
                if ($done) $out['retired']++;
            } catch (Throwable $e) {
                try { $db->rollback(); } catch (Throwable $ignored) {}
                $out['errors']++;
                error_log('D36 sweep proforma ' . $id . ' GAGAL: ' . get_class($e));
            }
        }
    }
    return $out;
}
// Transisi EXPIRED kanonis untuk penulis callback/operator: status +
// expired_at UTC dalam satu UPDATE berpenjaga. code_retired_at tidak
// disentuh (retired tidak hidup lagi oleh transisi apa pun).

function qris_d36_mark_expired($db, $invoiceId, $expiredAtUtc = null, $merchantId = null) {
    $db->query("SET @paylist_writer_version = 2");
    // Audit60: $expiredAtUtc = instant expiry sebenarnya (UTC) untuk
    // transisi tertunda; null = sekarang. Masa depan/invalid ditolak.
    // $merchantId = ID otoritatif pembuat invoice (by-ID); null =
    // snapshot label terpenjaga lama. Deadline dari config efektif
    // PADA expired_at, bukan config terkini saat transisi berjalan.
    if ($expiredAtUtc === null) { $expired = time(); }
    elseif (is_int($expiredAtUtc)) { $expired = $expiredAtUtc; }
    else { $expired = qris_d36_parse_utc((string)$expiredAtUtc); }
    if ($expired === null || $expired > time()) return false;
    $mid = $merchantId !== null
        ? qris_d36_snapshot_merchant_by_id($db, $invoiceId, $merchantId, 'expired-by-id-a60')
        : qris_d36_snapshot_merchant($db, $invoiceId, 'expired-transition');
    if ($mid === null) return false;
    if ($merchantId !== null && $mid !== $merchantId) return false;
    $cfg = qris_d36_retention_config_at($db, $mid, $expired);
    if ($cfg === null) return false; // tanpa bukti config saat expiry: tak transisi, held
    $expiredUtc = gmdate('Y-m-d H:i:s', $expired);
    $deadlineUtc = gmdate('Y-m-d H:i:s', $expired + $cfg['days'] * 86400);
    $st = $db->prepare("UPDATE proforma SET status = 'EXPIRED', expired_at = ?, retention_days_snapshot = ?, retention_config_version_snapshot = ?, retention_deadline_utc = ?, retention_snapshot_source = 'expired-transition-a60' WHERE id = ? AND status IN ('UNPAID','PENDING') AND retention_deadline_utc IS NULL");
    if ($st === false) return false;
    $invoiceId = (int)$invoiceId;
    $st->bind_param('siisi', $expiredUtc, $cfg['days'], $cfg['version'], $deadlineUtc, $invoiceId);
    $ok = $st->execute() && $st->affected_rows === 1;
    $st->close();
    return (bool)$ok;
}

// ===== Audit60 D36: config efektif saat expiry + tenant =====
// Riwayat config append-only paylist_retention_config_history:
// set_retention menulis baris riwayat dalam transaksi yang sama.
// Deadline = expired_at UTC + days versi yang efektif PADA
// expired_at (effective_from_utc <= expired_at, versi tertinggi),
// bukan config terkini saat transisi tertunda/backfill dijalankan.
// Tanpa riwayat yang menutupi expired_at dan tanpa config yang
// sudah efektif saat itu: null fail-closed, baris held lestari
// (tidak ada perpanjangan retroaktif dari config yang lebih baru).
// Tenant: paylist_merchant_tenant mengikat merchant_id ke
// tenant_key dari konfigurasi billing terautentikasi (sesi/router/
// mitra yang sudah diautentikasi pemanggil, bukan input pelanggan).
// Propagasi pembuat invoice hanya lewat binding itu; label invoice
// yang resolve ke merchant lain = tolak lintas-tenant.
function qris_d36_retention_config_at($db, $merchantId, $tsUtc) {
    if (!is_string($merchantId) || !preg_match('/^(__default__|mid_[0-9a-f]{32})$/', $merchantId)) return null;
    if (!is_int($tsUtc) || $tsUtc <= 0) return null;
    $atUtc = gmdate('Y-m-d H:i:s', $tsUtc);
    try {
        // Merchant yang punya config sendiri (kapan pun) tidak jatuh
        // ke default untuk masa sebelum config pertamanya efektif:
        // baris lama held lestari, bukan deadline default karangan.
        if ($merchantId !== '__default__') {
            $st = $db->prepare("SELECT (SELECT COUNT(*) FROM paylist_retention_config_history WHERE merchant_id = ?) + (SELECT COUNT(*) FROM paylist_retention_config WHERE merchant_id = ?) AS n, (SELECT COUNT(*) FROM paylist_retention_config_history WHERE merchant_id = ? AND effective_from_utc <= ?) AS covered");
            if ($st === false) return null;
            $st->bind_param('ssss', $merchantId, $merchantId, $merchantId, $atUtc);
            if (!$st->execute()) { $st->close(); return null; }
            $chk = $st->get_result()->fetch_assoc(); $st->close();
            if ((int)($chk['n'] ?? 0) > 0 && (int)($chk['covered'] ?? 0) === 0) {
                // Masih mungkin config terkini sudah efektif saat itu
                // walau riwayat belum ada; periksa di bawah tanpa default.
                $st = $db->prepare("SELECT retention_days, config_version, effective_from_utc FROM paylist_retention_config WHERE merchant_id = ?");
                if ($st === false) return null;
                $st->bind_param('s', $merchantId);
                if (!$st->execute()) { $st->close(); return null; }
                $row = $st->get_result()->fetch_assoc(); $st->close();
                $eff = $row ? qris_d36_parse_utc($row['effective_from_utc'] ?? null) : null;
                if ($row && $eff !== null && $eff <= $tsUtc) {
                    $d = $row['retention_days'];
                    if (!is_numeric($d) || (int)$d != $d || (int)$d < 1 || (int)$d > 3650) return null;
                    return ['days' => (int)$d, 'version' => (int)($row['config_version'] ?? 1),
                            'effective_from_utc' => $row['effective_from_utc'], 'merchant_id' => $merchantId, 'source' => 'current-effective-a60'];
                }
                return null;
            }
        }
        foreach (array_unique([$merchantId, '__default__']) as $key) {
            $st = $db->prepare("SELECT retention_days, config_version, effective_from_utc FROM paylist_retention_config_history WHERE merchant_id = ? AND effective_from_utc <= ? ORDER BY effective_from_utc DESC, config_version DESC LIMIT 1");
            if ($st === false) return null;
            $st->bind_param('ss', $key, $atUtc);
            if (!$st->execute()) { $st->close(); return null; }
            $row = $st->get_result()->fetch_assoc(); $st->close();
            if ($row) {
                $d = $row['retention_days'];
                if (!is_numeric($d) || (int)$d != $d || (int)$d < 1 || (int)$d > 3650) return null;
                return ['days' => (int)$d, 'version' => (int)$row['config_version'],
                        'effective_from_utc' => $row['effective_from_utc'], 'merchant_id' => $key, 'source' => 'history-a60'];
            }
        }
        // Belum ada riwayat menutupi: config terkini hanya sah bila
        // sudah efektif pada/ sebelum expired_at. Config yang baru
        // efektif sesudah expiry tidak boleh dipakai retroaktif.
        $anyConfig = false;
        foreach (array_unique([$merchantId, '__default__']) as $key) {
            $st = $db->prepare("SELECT retention_days, config_version, effective_from_utc FROM paylist_retention_config WHERE merchant_id = ?");
            if ($st === false) return null;
            $st->bind_param('s', $key);
            if (!$st->execute()) { $st->close(); return null; }
            $row = $st->get_result()->fetch_assoc(); $st->close();
            if (!$row) continue;
            $anyConfig = true;
            $eff = qris_d36_parse_utc($row['effective_from_utc'] ?? null);
            if ($eff !== null && $eff <= $tsUtc) {
                $d = $row['retention_days'];
                if (!is_numeric($d) || (int)$d != $d || (int)$d < 1 || (int)$d > 3650) return null;
                return ['days' => (int)$d, 'version' => (int)($row['config_version'] ?? 1),
                        'effective_from_utc' => $row['effective_from_utc'], 'merchant_id' => $key, 'source' => 'current-effective-a60'];
            }
            return null; // config ada tetapi belum efektif saat expiry: held
        }
        if (!$anyConfig) return ['days' => 30, 'version' => 0, 'effective_from_utc' => null,
                                 'merchant_id' => '__default__', 'source' => 'default-owner-a60'];
        return null;
    } catch (Throwable $e) { return null; }
}
function qris_d36_bind_merchant_tenant($db, $merchantId, $tenantKey, $provenance = 'tenant-a60') {
    $db->query("SET @paylist_writer_version = 2");
    $tenant = trim((string)$tenantKey);
    if ($tenant === '' || mb_strlen($tenant) > 191) return false;
    if ($merchantId !== '__default__' && !preg_match('/^mid_[0-9a-f]{32}$/', (string)$merchantId)) return false;
    try {
        $st = $db->prepare("SELECT merchant_id FROM paylist_merchant_registry WHERE merchant_id = ?");
        $st->bind_param('s', $merchantId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) return false;
        $prov = mb_substr((string)$provenance, 0, 64);
        $ins = $db->prepare("INSERT INTO paylist_merchant_tenant (merchant_id, tenant_key, provenance, created_at_utc) VALUES (?, ?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE merchant_id = merchant_id");
        $ins->bind_param('sss', $merchantId, $tenant, $prov);
        $ok = $ins->execute(); $ins->close();
        return (bool)$ok;
    } catch (Throwable $e) { return false; }
}
function qris_d36_merchant_id_from_billing_config($db, $tenantKey) {
    $tenant = trim((string)$tenantKey);
    if ($tenant === '' || mb_strlen($tenant) > 191) return null;
    try {
        $st = $db->prepare("SELECT merchant_id FROM paylist_merchant_tenant WHERE tenant_key = ?");
        if ($st === false) return null;
        $st->bind_param('s', $tenant); $st->execute();
        $res = $st->get_result(); $ids = [];
        while ($r = $res->fetch_assoc()) $ids[$r['merchant_id']] = true;
        $st->close();
        if (count($ids) !== 1) return null; // tak terikat / ambigu: fail-closed
        return (string)array_key_first($ids);
    } catch (Throwable $e) { return null; }
}
function qris_d36_propagate_invoice_merchant($db, $invoiceId, $tenantKey, $source = 'invoice-creator-a60') {
    $db->query("SET @paylist_writer_version = 2");
    $mid = qris_d36_merchant_id_from_billing_config($db, $tenantKey);
    if ($mid === null) return null;
    $invoiceId = (int)$invoiceId;
    try {
        $st = $db->prepare("SELECT router AS nm, merchant_id_snapshot FROM proforma WHERE id = ?");
        if ($st === false) return null;
        $st->bind_param('i', $invoiceId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) return null;
        if ($r['merchant_id_snapshot'] !== null && $r['merchant_id_snapshot'] !== '') {
            return $r['merchant_id_snapshot'] === $mid ? $mid : null; // beda tenant: tolak, tak ditimpa
        }
        $label = trim((string)($r['nm'] ?? ''));
        if ($label !== '') {
            $labelMid = qris_d36_resolve_merchant_id($db, $label, 'tenant-check-a60');
            if ($labelMid !== null && $labelMid !== $mid && $labelMid !== '__default__') return null; // lintas-tenant
        }
        return qris_d36_snapshot_merchant_by_id($db, $invoiceId, $mid, $source);
    } catch (Throwable $e) { return null; }
}
function qris_d36_snapshot_merchant_by_id_tenant($db, $invoiceId, $merchantId, $tenantKey, $source = 'by-id-tenant-a60') {
    $cfgMid = qris_d36_merchant_id_from_billing_config($db, $tenantKey);
    if ($cfgMid === null || $cfgMid !== $merchantId) return null; // otorisasi tenant
    return qris_d36_propagate_invoice_merchant($db, $invoiceId, $tenantKey, $source);
}
// Backfill deadline baris EXPIRED lama tanpa deadline: hanya dari
// config efektif pada expired_at baris itu. Tanpa bukti riwayat:
// false, baris held lestari tanpa deadline (tidak diarang).
function qris_d36_backfill_deadline($db, $invoiceId) {
    $db->query("SET @paylist_writer_version = 2");
    $invoiceId = (int)$invoiceId;
    try {
        $st = $db->prepare("SELECT status, expired_at, merchant_id_snapshot, retention_deadline_utc FROM proforma WHERE id = ?");
        if ($st === false) return false;
        $st->bind_param('i', $invoiceId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r || $r['status'] !== 'EXPIRED') return false;
        if ($r['retention_deadline_utc'] !== null && $r['retention_deadline_utc'] !== '') return false;
        $expired = qris_d36_parse_utc($r['expired_at'] ?? null);
        if ($expired === null) return false;
        $mid = ($r['merchant_id_snapshot'] !== null && $r['merchant_id_snapshot'] !== '')
            ? (string)$r['merchant_id_snapshot']
            : qris_d36_snapshot_merchant($db, $invoiceId, 'backfill-a60');
        if ($mid === null) return false;
        $cfg = qris_d36_retention_config_at($db, $mid, $expired);
        if ($cfg === null) return false; // held lestari
        $deadlineUtc = gmdate('Y-m-d H:i:s', $expired + $cfg['days'] * 86400);
        $upd = $db->prepare("UPDATE proforma SET retention_days_snapshot = ?, retention_config_version_snapshot = ?, retention_deadline_utc = ?, retention_snapshot_source = 'backfill-a60' WHERE id = ? AND status = 'EXPIRED' AND retention_deadline_utc IS NULL");
        if ($upd === false) return false;
        $upd->bind_param('iisi', $cfg['days'], $cfg['version'], $deadlineUtc, $invoiceId);
        $ok = $upd->execute() && $upd->affected_rows === 1;
        $upd->close();
        return (bool)$ok;
    } catch (Throwable $e) { return false; }
}

function qris_find_candidates(mysqli $db, $amount) {
    $amount = (int)$amount;
    // Audit33 — tombstone: kandidat yang nominalnya sudah dipensiunkan
    // guard reaktivasi TIDAK BOLEH cocok (QR lama atas total pensiun
    // tidak boleh melunasi invoice baru yang kebetulan bertotal sama).
    // Baca tombstone gagal = fail-closed: tanpa kandidat (baris log
    // tetap `logged` untuk operator) + error_log, bukan cocok tanpa
    // pemeriksaan.
    try { $tombTotals = qris_tombstone_totals($db); }
    catch (Throwable $e) { error_log('Matcher tombstone GAGAL: ' . get_class($e)); return []; }
    // Audit56 D36: nominal bertombstone alokasi pensiun juga tidak
    // cocok ke invoice lain; baca gagal = fail-closed tanpa kandidat.
    try { $d36Tomb = qris_d36_tombstone_nominals($db); }
    catch (Throwable $e) { error_log('Matcher tombstone D36 GAGAL: ' . get_class($e)); return []; }
    // C6 (keputusan user 23 Nov 2026 21:13) + Audit54/Audit55
    // (14 Des 2026): kandidat = SEMUA proforma UNPAID/PENDING/EXPIRED
    // yang sudah berkode unik
    // — disamakan dengan warganet
    // ("periksa semua tunggakan"). Sebelumnya hanya proforma TERBARU tiap
    // pelanggan (JOIN MAX(id) pada subquery), sehingga bayar tunggakan
    // lama tidak pernah cocok. Rumus nominal TIDAK berubah.
    // Audit56 D36: EXPIRED berkode hanya kandidat selama retensi
    // (default 30 hari sejak expired_at UTC, per merchant/router).
    $candSql = "SELECT p.id, p.idtrx, p.id_pelanggan, p.tagihan, p.addon, p.biaya_instalasi,
                       p.pajak, p.diskon, p.total_tagihan, p.kode_unik, p.status, p.expired_at, p.code_retired_at, p.router, p.tanggal_terbit,
                       (SELECT MIN(pay.waktu) FROM payment pay WHERE pay.idtrx = REPLACE(p.idtrx, 'PRO-', 'INV-')) AS a56_birth
                FROM proforma p
                WHERE p.status IN ('UNPAID','PENDING','EXPIRED') AND p.kode_unik IS NOT NULL";
    $hits = [];
    if ($res = $db->query($candSql)) {
        while ($row = $res->fetch_assoc()) {
            $expected = qris_expected_nominal(qris_base_from_proforma_row($row), (int)$row['kode_unik']);
            if ($expected === $amount && !isset($tombTotals[$expected])
                && !(isset($d36Tomb[$expected]) && $d36Tomb[$expected] !== (int)$row['id'])
                && qris_d36_row_eligible($db, $row)) {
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
// jendela 72 jam, baris ditahan sebagai spent (qris_spent_source).
// D20 (keputusan owner 11 Des 2026, D20): DI LUAR jendela, sidik yang
// sama dengan pembayaran yang sudah diterapkan TIDAK LAGI dicocokkan
// normal — klaim spent atas sidik itu DURABLE (tanpa TTL) dan baris
// ditahan sebagai dugaan untuk tinjauan operator
// (qris_durable_spent_source, via=d20-durable). notif_time hanya sinyal
// tambahan: sama persis = dugaan repost kuat (penjaga x4c, via=notif-time);
// berbeda/kosong = ambigu (via=d20-durable). Keduanya bukan spent —
// operator melepas lewat force-match berbukti atau menolak (tetap logged).
// Konsekuensi yang disadari: pembayaran bulanan sah bernominal sama
// dengan sidik identik ikut ditahan untuk tinjauan (bukan lunas otomatis)
// dan dipulihkan lewat pelepasan operator — harga fail-closed atas
// pelunasan ganda. Jendela 72 jam tetap konstanta yang bisa disetel;
// mengubahnya mengubah cakupan tahan-spent, bukan kebenaran klaim durable.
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
    // D20 (1): referensi provider dinamespacing — 'shopee:<digit>' hanya
    // lahir dari paket ShopeePay DAN tepat SATU deretan digit berbeda
    // sesudah kata 'transaksi'. Dua deretan digit berbeda = ambigu =
    // TANPA referensi kanonis (jatuh ke jalur sidik + klaim durable
    // D20, bukan menebak deretan pertama). Deretan yang sama yang
    // muncul dua kali (judul + teks mengulang nomor yang sama) tetap
    // satu identitas — dihitung unik, seperti qris_evidence_runs.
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

// Penjaga notif-time (Audit35-x4c, keputusan owner 11 Des 2026 19:58).
// Mencari pembayaran yang SUDAH diterapkan dengan sidik SAMA
// (nominal + judul + teks) DAN notif_time SAMA PERSIS, dengan jarak
// tiba (received_at) LEBIH dari jendela 72 jam. Mengembalikan id baris
// pemenang atau null. $log wajib punya id/amount/raw_title/raw_text/
// notif_time/received_at.
//
// Alasan: teks notifikasi GoPay generik dan identik antar pembayaran,
// sehingga sidik saja tidak membedakan repost dari pembayaran bulanan
// sah berikutnya — tetapi notif_time adalah stempel waktu perangkat
// atas peristiwa notifikasi itu sendiri: dua pembayaran berbeda
// praktis tidak mungkin berbagi notif_time yang sama persis sampai
// detiknya, sedangkan struk yang sama yang dikirim ulang membawa
// notif_time yang sama persis. Di DALAM jendela 72 jam penjaga sidik
// (qris_spent_source) sudah menahan sebagai spent; penjaga ini hanya
// menutup celah DI LUAR jendela. notif_time kosong ('') tidak pernah
// dianggap sama (baris lama tanpa stempel tidak boleh saling menahan).
function qris_notiftime_repost_source(mysqli $db, $log) {
    if (($log['notif_time'] ?? '') === '') {
        return null;
    }
    $w = $db->prepare("SELECT id FROM qris_notif_log WHERE id <> ? AND amount = ? AND raw_title = ? AND raw_text = ? AND notif_time = ? AND notif_time <> '' AND match_status = 'matched' AND applied_at IS NOT NULL AND ABS(TIMESTAMPDIFF(HOUR, received_at, ?)) > " . (int)QRIS_REPOST_GUARD_WINDOW_HOURS . " ORDER BY applied_at DESC LIMIT 1");
    $w->bind_param('iissss', $log['id'], $log['amount'], $log['raw_title'], $log['raw_text'], $log['notif_time'], $log['received_at']);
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
function qris_durable_spent_source(mysqli $db, $log) {
    $w = $db->prepare("SELECT id FROM qris_notif_log WHERE id <> ? AND amount = ? AND raw_title = ? AND raw_text = ? AND match_status = 'matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 1");
    $w->bind_param('iiss', $log['id'], $log['amount'], $log['raw_title'], $log['raw_text']);
    $w->execute();
    $row = $w->get_result()->fetch_assoc();
    $w->close();
    return $row ? (int)$row['id'] : null;
}

// ===== Audit37 (P0 D20 lanjutan): klaim spent durable independen =====
// Lookup sidik ter-apply (qris_durable_spent_source) TIDAK atomik untuk
// dua log berbeda sebelum commit, dan klaimnya hidup di baris log yang
// bisa diubah/dihapus/retensi. Klaim spent kini baris tersendiri di
// qris_spent_claims (tanpa FK ke log): insert atomik DI DALAM transaksi
// apply (qris_claim_spent), PK (account, claim_key). Satu pembayaran
// maksimal satu settlement otomatis per (account, amount): nominal
// memuat kode unik, sedangkan judul/teks notifikasi generik dan bisa
// berubah (mutasi judul/teks, referensi muncul/hilang, lintas aplikasi
// GoPay/ShopeePay atas pembayaran QRIS yang sama) — identitas tanpa
// referensi otoritatif TIDAK cukup untuk membedakan replay dari
// pembayaran asli kedua bernominal sama, jadi yang kedua DIKARANTINA
// (logged + suspected + catatan, tanpa silent drop), bukan dilunasi.
// Pemulihan pembayaran asli: operator melepas dengan bukti independen
// (force-match untuk baris suspected, resolve tertaut untuk baris spent
// <72 jam); pelepasan menulis klaim kedua yang terikat hash kunci bukti
// unik itu, sehingga replay tanpa bukti baru tetap tertahan klaim
// pertama dan bukti yang sama tidak bisa dipakai dua kali.
// Namespace account = pool settlement billing ini, BUKAN aplikasi
// provider: GoPay Merchant dan ShopeePay Merchant memberi tahu
// pembayaran QRIS yang sama ke pool yang sama, jadi memisahkan
// namespace per provider justru membuka replay lintas aplikasi.
// Privasi: tabel klaim hanya menyimpan hash sidik + nominal + id log/
// proforma + referensi provider + hash kunci bukti; TIDAK menyimpan
// judul/teks mentah, nomor HP, atau payload. Retensi: permanen selama
// pool aktif (itulah gunanya klaim durable); purge/retensi log TIDAK
// menghapus klaim. Tinjau berkala bersama retensi data keuangan.
function qris_spent_account() {
    return defined('QRIS_SPENT_ACCOUNT') ? (string)QRIS_SPENT_ACCOUNT : 'qris-pool';
}
function qris_spent_fingerprint_hash($amount, $title, $text) {
    $norm = mb_strtolower((string)$title . ' ' . (string)$text);
    $norm = preg_replace('/\d{12,}/', '<ref>', $norm);
    $norm = preg_replace('/rp\s*[\d.]+/', 'rp<amount>', $norm);
    $norm = preg_replace('/[^a-z0-9<>]+/', ' ', $norm);
    $norm = trim(preg_replace('/\s+/', ' ', (string)$norm));
    return hash('sha256', 'a37-fp' . "\0" . (int)$amount . "\0" . $norm);
}
function qris_spent_claim_key($account, $amount) {
    return hash('sha256', 'a37-amt' . "\0" . (string)$account . "\0" . (int)$amount);
}
function qris_spent_release_claim_key($account, $amount, $evidenceKey) {
    return hash('sha256', 'a37-amt-release' . "\0" . (string)$account . "\0" . (int)$amount . "\0" . hash('sha256', (string)$evidenceKey));
}
// Lookup klaim dasar (account, amount). Mengembalikan baris klaim atau
// null. Melempar bila tabel tidak tersedia — pemanggil matcher
// mengkarantina fail-closed, pemanggil apply membatalkan transaksi.
function qris_spent_claim_lookup(mysqli $db, $account, $amount) {
    $key = qris_spent_claim_key($account, $amount);
    $sel = $db->prepare("SELECT account, claim_key, amount, log_id, proforma_id, claim_kind, created_at FROM qris_spent_claims WHERE account = ? AND claim_key = ? LIMIT 1");
    $sel->bind_param('ss', $account, $key);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}
// Klaim spent atomik. WAJIB di dalam transaksi pemanggil: rollback
// pelunasan melepaskan klaim. Tanpa $evidenceKey: klaim dasar
// (account, amount). Dengan $evidenceKey (pelepasan operator yang
// ikatan buktinya sudah diverifikasi pemanggil): klaim pelepasan
// terikat bukti itu. Kembali [true, null, ownerLogId] bila klaim baru
// tertanam atau sudah milik log ini (idempoten); [false, pesan,
// ownerLogId] bila milik log lain.
function qris_claim_spent(mysqli $db, $account, $amount, $logId, $proformaId, $fingerprintHash, $receiptRef = null, $evidenceKey = null) {
    $account = (string)$account; $amount = (int)$amount; $logId = (int)$logId;
    $isRelease = ($evidenceKey !== null && (string)$evidenceKey !== '');
    $key = $isRelease ? qris_spent_release_claim_key($account, $amount, (string)$evidenceKey)
                      : qris_spent_claim_key($account, $amount);
    $kind = $isRelease ? 'operator-release' : 'amount';
    $evHash = $isRelease ? hash('sha256', (string)$evidenceKey) : null;
    $ins = $db->prepare("INSERT INTO qris_spent_claims (account, claim_key, amount, log_id, proforma_id, fingerprint_hash, receipt_ref, claim_kind, evidence_key_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $ins->bind_param('ssiisssss', $account, $key, $amount, $logId, $proformaId, $fingerprintHash, $receiptRef, $kind, $evHash);
    $ok = false; $errno = 0;
    try {
        $ok = $ins->execute();
        if (!$ok) $errno = (int)$ins->errno;
    } catch (Throwable $e) {
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
        else { $ins->close(); throw $e; }
    }
    $ins->close();
    if ($ok) return [true, null, $logId];
    if ($errno === 1062) {
        $sel = $db->prepare("SELECT log_id, claim_kind, proforma_id FROM qris_spent_claims WHERE account = ? AND claim_key = ? LIMIT 1");
        $sel->bind_param('ss', $account, $key);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        $owner = $row ? (int)$row['log_id'] : 0;
        if ($owner === $logId && $logId > 0) return [true, null, $owner];
        if ($row && (string)$row['claim_kind'] === 'manual-ledger') {
            return [false, 'klaim spent nominal Rp ' . $amount . ' sudah dimiliki settlement manual proforma ' . (int)$row['proforma_id'] . ' (ledger manual, tanpa log) — pelunasan otomatis ditahan sebagai dugaan pembayaran ganda; periksa manual / lepas dengan bukti independen', $owner];
        }
        return [false, 'klaim spent nominal Rp ' . $amount . ' sudah dimiliki log #' . $owner . ' — pelunasan ditahan sebagai dugaan pembayaran ganda; periksa manual / lepas dengan bukti independen', $owner];
    }
    return [false, 'klaim spent gagal (errno ' . $errno . ') — pelunasan ditahan, periksa manual', 0];
}

// ===== Audit38 (P0 D20): rekonsiliasi ledger manual deV2 =====
// Settlement manual finance/in.php tidak membuat baris log, jadi
// sebelum Audit38 ia tidak menanam klaim spent: event Paylist atas
// pembayaran yang sama dapat melunasi proforma berikutnya secara
// otomatis (bypass eksplisit temuan Audit37). Dua lapis penutup:
//  (1) Prospektif: finance/in.php menanam klaim dasar yang sama
//      (claim_kind='manual-ledger', log_id=0, proforma_id manual)
//      DI DALAM transaksi manual, atas nominal harapan QRIS
//      (dasar + fee 0,7% + kode_unik proforma manual). Event
//      berikutnya tertahan penjaga klaim spent / apply, permanen.
//      Lomba manual vs otomatis atas nominal sama diserikan insert
//      klaim yang sama: yang kalah tidak melunasi kedua kalinya
//      (apply dikarantina; manual menerima 409 bila klaim pemenang
//      baru lahir <10 menit — lihat qris_manual_claim_plant).
//  (2) Retrospektif: matcher + apply memindai pemasukan manual
//      BARU-BARU INI (jendela 7 hari dari tanggal_pembayaran, yang
//      hanya bergranularitas tanggal dan bisa di-backdate operator)
//      sebelum settlement otomatis. Cocok bila: (a) tagihan manual
//      == nominal event persis (operator mencatat nominal QRIS
//      penuh), atau (b) proforma manual ter-join (INV->PRO) masih
//      berkode unik dan nominal harapannya == nominal event, atau
//      (c) identitas kandidat: pelanggan kandidat == pelanggan
//      manual DAN tagihan manual == dasar kandidat (kasus umum:
//      operator mencatat dasar tagihan, kode_unik proforma manual
//      sudah lepas sesudah PAID sehingga nominal harapan lama
//      tidak dapat dihitung ulang dari ledger saja).
//      Event cocok DITAHAN review (logged + suspected + catatan
//      menyebut idtrx manual; tanpa silent drop, tanpa spent_of).
//      Operator melepas hanya lewat force-match/resolve berbukti
//      independen unik; apply memverifikasi ikatan bukti itu.
// Batas jujur: manual berkode_unik NULL tidak dapat menanam klaim
// nominal harapan (nominal QRIS-nya tidak diketahui); lapis (2c)
// menahannya 7 hari. Manual lewat penulis lama lain (cust/in.php,
// finance/status.php) tidak menanam klaim; hanya tertangkap lapis
// (2) bila barisnya masuk pemasukan metode='Manual' dalam jendela.
if (!defined('QRIS_MANUAL_LEDGER_WINDOW_DAYS')) {
    define('QRIS_MANUAL_LEDGER_WINDOW_DAYS', 7);
}
function qris_manual_tagihan_nominal($tagihan) {
    $s = trim((string)$tagihan);
    if (preg_match('/^\d+(\.\d{1,2})?$/', $s)) return (int)round((float)$s);
    $digits = preg_replace('/\D+/', '', $s);
    return $digits === '' ? 0 : (int)$digits;
}
// Audit41 P0 legacy (12 Des 2026, audit 7650376007): residual
// kode-NULL/tanpa join (deV2 279/282 baris ledger manual >7 hari)
// DITOLAK settlement otomatis. Pelanggan+dasar adalah sinyal
// AMBIGUITAS, bukan identitas unik struk: pembayaran bulanan sah
// memakai pelanggan+dasar yang sama, jadi kecocokan itu tidak
// pernah membuktikan event ini replay — tetapi juga tidak pernah
// membuktikan event ini pembayaran baru, karena nominal QRIS
// pembayaran manual lama (dasar + fee + kode yang sudah lepas)
// tidak dapat diturunkan. Karena itu event yang cocok kelas
// ambiguitas legacy DIKARANTINA sebelum settlement (permanen,
// bukan jendela 7 hari Audit38), dengan klaim karantina durable
// (qris_legacy_quarantine_plant) dan pelepasan atomik hanya lewat
// bukti independen unik (force-match/resolve -> apply memverifikasi
// ikatan bukti + menandai klaim released dalam transaksi yang sama
// dengan settlement; bukti tidak bisa dipakai ulang). Pembayaran
// berulang sah terjaga lewat pelepasan berbukti itu, tepat sekali
// per bukti; replay sesudah pelepasan tertahan klaim spent nominal.
// Scope: account pool settlement billing ini (qris_spent_account)
// + DB billing ini saja; merchant/akun lain tidak ikut menahan.
// Kelas ambiguitas (match_kind):
//  - nominal-manual-persis: tagihan ledger == nominal event.
//  - nominal-harapan-proforma-manual: proforma manual ter-join
//    berkode, nominal harapan == nominal event.
//  - pelanggan+dasar-kode-null: pelanggan+dasar kandidat sama,
//    proforma manual ter-join tetapi kode_unik NULL (nominal
//    harapan lama tidak diketahui).
//  - pelanggan+dasar-tanpa-join: pelanggan+dasar kandidat sama,
//    baris ledger tanpa proforma ter-join.
// Baris ter-join berkode dengan nominal harapan != nominal event
// TIDAK menahan: nominal pembayaran lama diketahui dan berbeda,
// jadi event ini bukan replay pembayaran itu (kode/fee berubah =
// nominal berbeda = bukan pembayaran yang sama).
function qris_manual_ledger_hold(mysqli $db, $amount, $candidatePelanggan = null, $candidateBase = null, $excludeIdtrx = null) {
    $amount = (int)$amount;
    if ($amount <= 0) return null;
    // Query terarah permanen (tanpa jendela tanggal): hanya baris
    // yang mungkin cocok — tagihan persis nominal, pelanggan+dasar
    // kandidat, atau proforma manual berkode yang dasarnya dalam
    // rentang yang nominal harapannya bisa == amount (dasar <=
    // amount; kode smallint <= 65535 tetapi alokasi deV2 <= 999,
    // batas bawah longgar amount-10000 sesudah fee). Volume ledger
    // manual tidak dapat menyembunyikan kecocokan.
    $baseInt = $candidateBase !== null ? (int)ceil((float)$candidateBase) : -1;
    $pelInt = $candidatePelanggan !== null ? (int)$candidatePelanggan : -1;
    $baseLo = max(0, (int)floor(($amount - 10000) / 1.007));
    $sel = $db->prepare("SELECT m.id_pembayaran, m.idtrx, m.id_pelanggan, m.tagihan, m.tanggal_pembayaran, m.metode, p.id AS proforma_id, p.tagihan AS p_tagihan, p.addon, p.biaya_instalasi, p.pajak, p.diskon, p.total_tagihan, p.kode_unik FROM pemasukan m LEFT JOIN proforma p ON p.idtrx = REPLACE(m.idtrx, 'INV-', 'PRO-') WHERE (m.metode IS NULL OR m.metode <> 'QRIS') AND (CAST(m.tagihan AS DECIMAL(14,2)) = ? OR (m.id_pelanggan = ? AND CAST(m.tagihan AS DECIMAL(14,2)) = ?) OR (p.kode_unik IS NOT NULL AND p.total_tagihan BETWEEN ? AND ?)) ORDER BY m.tanggal_pembayaran DESC, m.id_pembayaran DESC");
    if ($sel === false) throw new RuntimeException('pindai ledger manual gagal disiapkan');
    $sel->bind_param('iiiii', $amount, $pelInt, $baseInt, $baseLo, $amount);
    $sel->execute();
    $res = $sel->get_result();
    $found = null;
    while ($row = $res->fetch_assoc()) {
        if ($excludeIdtrx !== null && (string)$row['idtrx'] === (string)$excludeIdtrx) continue;
        $tagihan = qris_manual_tagihan_nominal($row['tagihan']);
        $kind = null;
        if ($tagihan === $amount) {
            $kind = 'nominal-manual-persis';
        } elseif ($row['proforma_id'] !== null && $row['kode_unik'] !== null) {
            $expected = qris_expected_nominal(qris_base_from_proforma_row($row), (int)$row['kode_unik']);
            if ($expected === $amount) $kind = 'nominal-harapan-proforma-manual';
        }
        // Audit56: baris non-manual (callback/legacy) hanya mengarantina
        // lewat nominal persis/harapan persis di atas; kelas ambigu
        // pelanggan+dasar tetap khusus ledger manual.
        if ($kind === null && (string)($row['metode'] ?? '') === 'Manual' && $candidatePelanggan !== null && $candidateBase !== null
            && (int)$row['id_pelanggan'] === (int)$candidatePelanggan
            && $tagihan === (int)ceil((float)$candidateBase)) {
            // Pelanggan+dasar sama: ambiguitas HANYA bila nominal
            // harapan lama tidak diketahui (kode NULL / tanpa join).
            // Ter-join berkode dengan harapan != amount sudah gugur
            // di cabang atas — nominal lama diketahui berbeda.
            if ($row['proforma_id'] === null) {
                $kind = 'pelanggan+dasar-tanpa-join';
            } elseif ($row['kode_unik'] === null) {
                $kind = 'pelanggan+dasar-kode-null';
            }
        }
        if ($kind !== null) {
            $found = ['id_pembayaran' => (int)$row['id_pembayaran'], 'idtrx' => (string)$row['idtrx'],
                      'id_pelanggan' => (int)$row['id_pelanggan'], 'tagihan' => $tagihan,
                      'tanggal_pembayaran' => (string)$row['tanggal_pembayaran'],
                      'proforma_id' => $row['proforma_id'] !== null ? (int)$row['proforma_id'] : null,
                      'account' => qris_spent_account(),
                      'match_kind' => $kind];
            break;
        }
    }
    $sel->close();
    return $found;
}
// Klaim karantina legacy durable (Audit41): satu baris per
// (account, log, baris ledger legacy) di qris_legacy_quarantine_claims.
// INSERT IGNORE idempoten; dipanggil matcher saat karantina dan
// apply saat penolakan, sehingga bukti karantina tidak hidup hanya
// di apply_note baris log. Hash idtrx saja, tanpa data pribadi.
// Melempar bila tabel tidak tersedia — pemanggil apply membatalkan
// transaksi (fail-closed), pemanggil matcher tetap mengkarantina
// lewat catatan log dan mencatat kegagalan di note.
function qris_legacy_quarantine_plant(mysqli $db, $logId, $amount, array $hold) {
    $account = qris_spent_account();
    $ins = $db->prepare("INSERT IGNORE INTO qris_legacy_quarantine_claims (account, log_id, legacy_pemasukan_id, legacy_idtrx_hash, id_pelanggan, base_amount, amount, ambiguity_class, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'quarantined')");
    if ($ins === false) throw new RuntimeException('klaim karantina legacy tidak dapat disiapkan');
    $idtrxHash = hash('sha256', (string)($hold['idtrx'] ?? ''));
    $logIdI = (int)$logId; $legId = (int)($hold['id_pembayaran'] ?? 0);
    $pelI = (int)($hold['id_pelanggan'] ?? 0); $baseI = (int)($hold['tagihan'] ?? 0);
    $amtI = (int)$amount; $kelas = (string)($hold['match_kind'] ?? '');
    $ins->bind_param('siisiiis', $account, $logIdI, $legId, $idtrxHash, $pelI, $baseI, $amtI, $kelas);
    $ins->execute();
    $n = $ins->affected_rows;
    $ins->close();
    return $n;
}
// Tandai klaim karantina log ini released. WAJIB di dalam transaksi
// settlement apply yang sama, sesudah ikatan bukti terverifikasi:
// pelepasan dan settlement commit/rollback bersama (atomik).
function qris_legacy_quarantine_release(mysqli $db, $logId, $evidenceKey) {
    $account = qris_spent_account();
    $evHash = hash('sha256', (string)$evidenceKey);
    $upd = $db->prepare("UPDATE qris_legacy_quarantine_claims SET status = 'released', evidence_key_hash = ?, released_at = NOW() WHERE account = ? AND log_id = ? AND status = 'quarantined'");
    if ($upd === false) throw new RuntimeException('pelepasan karantina legacy tidak dapat disiapkan');
    $logIdI = (int)$logId;
    $upd->bind_param('ssi', $evHash, $account, $logIdI);
    $upd->execute();
    $n = $upd->affected_rows;
    $upd->close();
    return $n;
}
// Tanam klaim manual-ledger di transaksi settlement manual pemanggil.
// Kembali [status, info]: 'planted' klaim baru; 'exists-old' klaim
// nominal ini sudah ada dari pembayaran lama (manual bulan berikut
// tetap boleh jalan; event berikutnya tetap tertahan klaim itu);
// 'exists-recent' klaim baru lahir <10 menit dari settlement lain
// (otomatis/manual) atas nominal sama — pemanggil WAJIB rollback +
// 409, karena inilah bentuk lomba manual vs otomatis yang kalah /
// pencatatan ganda pembayaran yang baru saja dilunasi jalur lain.
// Operator yang memang mencatat pembayaran berbeda dapat mengulang
// sesudah jendela itu / sesudah review; tidak ada override diam-diam.
function qris_manual_claim_plant(mysqli $db, $amount, $proformaId) {
    $account = qris_spent_account();
    $amount = (int)$amount; $proformaId = (int)$proformaId;
    $key = qris_spent_claim_key($account, $amount);
    $fp = hash('sha256', 'a38-manual-ledger' . "\0" . $account . "\0" . $amount . "\0" . $proformaId);
    $ins = $db->prepare("INSERT INTO qris_spent_claims (account, claim_key, amount, log_id, proforma_id, fingerprint_hash, receipt_ref, claim_kind, evidence_key_hash) VALUES (?, ?, ?, 0, ?, ?, NULL, 'manual-ledger', NULL)");
    $ins->bind_param('ssiis', $account, $key, $amount, $proformaId, $fp);
    $ok = false; $errno = 0;
    try { $ok = $ins->execute(); if (!$ok) $errno = (int)$ins->errno; }
    catch (Throwable $e) {
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
        else { $ins->close(); throw $e; }
    }
    $ins->close();
    if ($ok) return ['planted', ['proforma_id' => $proformaId]];
    if ($errno !== 1062) throw new RuntimeException('tanam klaim manual gagal (errno ' . $errno . ')');
    $sel = $db->prepare("SELECT log_id, proforma_id, claim_kind, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_seconds FROM qris_spent_claims WHERE account = ? AND claim_key = ? LIMIT 1");
    $sel->bind_param('ss', $account, $key);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$row) throw new RuntimeException('klaim manual duplikat tetapi baris pemilik tidak terbaca');
    $age = (int)$row['age_seconds'];
    $info = ['log_id' => (int)$row['log_id'], 'proforma_id' => $row['proforma_id'] !== null ? (int)$row['proforma_id'] : null,
             'claim_kind' => (string)$row['claim_kind'], 'age_seconds' => $age];
    return [$age < 600 ? 'exists-recent' : 'exists-old', $info];
}

// Mengembalikan ['status' => matched|ambiguous|logged|not_found,
// 'candidates' => n, ...]. Untuk 'matched', 'transitioned' menandakan
// UPDATE berpenjaga benar-benar mengubah baris (false = aktor lain sudah
// mengubahnya lebih dulu). Fungsi ini TIDAK melunasi — pelunasan adalah
// urusan pemanggil (notify.php / qris_rematch_log).

// ===== Audit56 P0: klaim per-event durable + binding immutable =====
// Reproduksi staging 14 Des 2026: event `logged` lama dan event atas
// tagihan yang sudah dilunasi callback (tanpa klaim spent) dapat
// di-rematch ke tagihan BARU bernominal sama yang lahir sesudah event
// (retarget, kredit kedua atas uang yang sama). Klaim spent nominal
// yang ada hanya menahan bila pemenang historisnya lewat jalur QRIS/
// manual berklaim. Perbaikan: (1) klaim per-event durable
// (qris_event_claims, PK account+event_key) ditanam atomik di
// transaksi apply dan diperiksa matcher SEBELUM kandidat saat ini;
// (2) kandidat yang lahir sesudah event diterima tidak eligible
// otomatis; (3) ikatan matched lama tidak pernah di-rebind otomatis
// ke tagihan lain. Ketiganya karantina terlihat operator (logged +
// catatan, tanpa silent drop); pelepasan hanya force-match berbukti
// independen. Identitas event: referensi provider bila ada, selain
// itu sidik ternormalisasi + notif_time — dedupe_key yang berubah
// tidak melahirkan event baru. Tabel tidak tersedia = fail-closed.
function qris_event_identity($amount, $title, $text, $notifTime, $ref) {
    if ($ref !== null && (string)$ref !== '') return 'ref:' . (string)$ref;
    return 'fp:' . qris_spent_fingerprint_hash((int)$amount, (string)$title, (string)$text)
        . ':nt:' . (string)($notifTime ?? '');
}
function qris_event_claim_key($account, $identity) {
    return hash('sha256', 'a56-event' . "\0" . (string)$account . "\0" . (string)$identity);
}
function qris_event_claim_lookup(mysqli $db, $identity) {
    $account = qris_spent_account();
    $key = qris_event_claim_key($account, $identity);
    $sel = $db->prepare("SELECT account, event_key, amount, log_id, target_id, claim_kind, created_at FROM qris_event_claims WHERE account = ? AND event_key = ? LIMIT 1");
    if ($sel === false) throw new RuntimeException('klaim per-event tidak dapat disiapkan');
    $sel->bind_param('ss', $account, $key);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}
// Tanam klaim per-event. WAJIB di dalam transaksi apply: rollback
// pelunasan melepaskan klaim. Kembali [true,null,owner] bila klaim
// baru/milik log+target ini; [false,pesan,owner] bila event ini
// sudah terklaim log/target lain. Pelepasan operator: bukti yang
// ikatannya terverifikasi untuk log+target ini menanam klaim
// pelepasan terikat bukti itu (bukti sama tidak bisa dipakai ulang
// untuk event lain karena kunci memuat identitas event + hash bukti).
function qris_claim_event(mysqli $db, $logId, $amount, $title, $text, $notifTime, $ref, $proformaId, $evidenceKey = null) {
    $account = qris_spent_account();
    $identity = qris_event_identity($amount, $title, $text, $notifTime, $ref);
    $key = qris_event_claim_key($account, $identity);
    $fp = qris_spent_fingerprint_hash((int)$amount, (string)$title, (string)$text);
    $refStr = ($ref !== null && (string)$ref !== '') ? (string)$ref : null;
    $ins = $db->prepare("INSERT INTO qris_event_claims (account, event_key, amount, log_id, target_id, receipt_ref, fingerprint_hash, claim_kind, evidence_key_hash) VALUES (?, ?, ?, ?, ?, ?, ?, 'event', NULL)");
    if ($ins === false) throw new RuntimeException('klaim per-event tidak dapat disiapkan');
    $amtI = (int)$amount; $logI = (int)$logId; $pfI = (int)$proformaId;
    $ins->bind_param('ssiiiss', $account, $key, $amtI, $logI, $pfI, $refStr, $fp);
    $ok = false; $errno = 0;
    try { $ok = $ins->execute(); if (!$ok) $errno = (int)$ins->errno; }
    catch (Throwable $e) {
        if ((int)$e->getCode() === 1062 || (int)$db->errno === 1062) $errno = 1062;
        else { $ins->close(); throw $e; }
    }
    $ins->close();
    if ($ok) return [true, null, $logI];
    if ($errno !== 1062) return [false, 'klaim per-event gagal (errno ' . $errno . ') — pelunasan ditahan, periksa manual', 0];
    $owner = qris_event_claim_lookup($db, $identity);
    $ownerLog = $owner ? (int)$owner['log_id'] : 0;
    $ownerTarget = $owner ? (int)$owner['target_id'] : 0;
    if ($ownerLog === $logI && $ownerTarget === $pfI) return [true, null, $ownerLog];
    if ($evidenceKey !== null && (string)$evidenceKey !== '') {
        $evQ = $db->prepare("SELECT log_id, target_id FROM qris_evidence_bindings WHERE evidence_key = ? LIMIT 1");
        $evKey = (string)$evidenceKey;
        $evQ->bind_param('s', $evKey);
        $evQ->execute();
        $evRow = $evQ->get_result()->fetch_assoc();
        $evQ->close();
        if ($evRow && (int)$evRow['log_id'] === $logI && (int)$evRow['target_id'] === $pfI) {
            $relKey = hash('sha256', 'a56-event-release' . "\0" . $account . "\0" . $identity . "\0" . hash('sha256', $evKey));
            $evHash = hash('sha256', $evKey);
            $insR = $db->prepare("INSERT INTO qris_event_claims (account, event_key, amount, log_id, target_id, receipt_ref, fingerprint_hash, claim_kind, evidence_key_hash) VALUES (?, ?, ?, ?, ?, ?, ?, 'operator-release', ?)");
            $insR->bind_param('ssiiisss', $account, $relKey, $amtI, $logI, $pfI, $refStr, $fp, $evHash);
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
    }
    return [false, 'event ini sudah terklaim log #' . $ownerLog . ' untuk proforma ' . $ownerTarget . ' — pelunasan ke proforma ' . $pfI . ' ditahan sebagai dugaan retarget/bayar ganda; lepas hanya dengan bukti independen', $ownerLog];
}
// Tahan baris sebagai karantina terlihat: status logged + catatan,
// ikatan matched lama DIPERTAHANKAN sebagai bukti (tidak di-null-kan).

// ===== Audit57 P0 temporal (PR #8 7699301415) =====
// Toleransi kandidat lahir +60 detik dan fallback date+1 hari
// audit56 DIHAPUS sebagai jalan retarget. Kandidat hanya eligible
// otomatis bila (a) lahir terbukti sebelum event dan (b) generasi
// alokasi kode_unik/nominalnya terbukti sudah ada sebelum event,
// dari ledger append-only qris_allocation_generations yang ditulis alokator dalam
// transaksi alokasi yang sama (alloc/observed/release/
// backfill-observed; allocated_at = NOW() basis jam DB billing ini,
// sama dengan received_at/waktu kandidat). Backfill migrasi hanya
// mencatat first-observed saat migrasi, BUKAN mengarang waktu lahir
// lampau: event sebelum migrasi atas kandidat lama = karantina.
// Audit58 (PR #8 7716184073): fallback received_at DIHAPUS.
// received_at hanya membuktikan kapan notifikasi tiba di server,
// bukan kapan uang bergerak; delayed first delivery tanpa
// notif_time dapat menggeser event semu ke sesudah kandidat baru
// lahir (retarget). Waktu event tepercaya HANYA notif_time yang
// terparse ketat (naif = Asia/Jakarta, atau offset eksplisit/Z)
// dan tidak di masa depan terhadap received_at. notif_time
// kosong/invalid/masa depan = karantina temporal, kecuali ada
// binding invoice provider immutable saat checkout
// (qris_callback_allocations origin='checkout', referensi =
// receipt_ref log, target+nominal persis, lahir+generasi sebelum
// binding dibuat) — binding itu membuktikan tagihan tujuan tanpa
// bergantung jam perangkat. Lepas lain hanya operator berbukti.
// Urutan tak pasti (detik sama, date-only same-day, generasi
// hilang/tidak cocok, waktu event tak terbukti) = karantina
// terlihat; lepas hanya force-match/manual-release berbukti
// independen (klaim historis operator), bukan rematch otomatis.
function qris_a57_parse_ts($s, $tzName) {
    if (!is_string($s)) return null;
    $s = trim($s);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $s, $m)) return null;
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    if ((int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59) return null;
    try { return (new DateTimeImmutable($s, new DateTimeZone($tzName)))->getTimestamp(); }
    catch (Throwable $e) { return null; }
}
// Parse notif_time ketat: 'Y-m-d H:i:s' naif = Asia/Jakarta;
// bentuk ISO dengan offset eksplisit (+07:00/+0700) atau Z
// dikonversi dari offsetnya sendiri, bukan ditebak zona lokal.
// Audit67: APK kandidat mengirim notif_time Instant.toString()
// berfraksi detik (mis. 2026-12-15T12:26:48.454Z); parser lama
// hanya menerima detik utuh sehingga event APK asli terkarantina
// temporal (audit66 B4 FAIL). Fraksi 1-9 digit kini diterima
// HANYA pada bentuk yang sudah diterima sebelumnya (ISO dengan
// Z/offset eksplisit, atau naif 'Y-m-d H:i:s' = Asia/Jakarta),
// dengan validasi tanggal/jam/offset yang sama ketatnya (offset
// maksimum 14:00). Nilai kembali tetap epoch detik utuh hasil
// floor: lahir/generasi alokasi dan received_at berpresisi detik,
// jadi fraksi tidak membuktikan urutan di dalam detik yang sama
// (alokasi detik-sama tetap uncertain/karantina) dan cek masa
// depan tetap floor(event) <= received_at seperti event
// detik-utuh. Ini bukan fallback received_at: received_at tetap
// tidak pernah menjadi waktu event (audit58).
function qris_a58_parse_notif_ts($s) {
    if (!is_string($s)) return null;
    $s = trim($s);
    if ($s === '') return null;
    if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(?:\.\d{1,9})?(Z|[+-]\d{2}:?\d{2})$/', $s, $m)) {
        $off = $m[3] === 'Z' ? '+00:00' : (strlen($m[3]) === 5 ? substr($m[3],0,3).':'.substr($m[3],3) : $m[3]);
        $base = qris_a57_parse_ts($m[1].' '.$m[2], 'UTC');
        if ($base === null) return null;
        $sign = $off[0] === '-' ? -1 : 1;
        $oh = (int)substr($off,1,2); $om = (int)substr($off,4,2);
        if ($oh > 14 || $om > 59 || ($oh === 14 && $om > 0)) return null;
        return $base - $sign * ($oh * 3600 + $om * 60);
    }
    if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.\d{1,9})?$/', $s, $m)) {
        return qris_a57_parse_ts($m[1], 'Asia/Jakarta');
    }
    return null;
}
// [eventTs|null, alasanBilaTakTepercaya]. received_at TIDAK pernah
// menjadi waktu event (Audit58); ia hanya batas atas kewarasan
// notif_time (masa depan = jam perangkat tak tepercaya).
function qris_a58_event_ts(array $log) {
    $recv = qris_a57_parse_ts((string)($log['received_at'] ?? ''), 'UTC');
    if ($recv === null) return [null, 'waktu terima (received_at) tidak terbukti'];
    $raw = trim((string)($log['notif_time'] ?? ''));
    if ($raw === '') return [null, 'notif_time kosong: waktu event tidak terbukti (received_at bukan bukti waktu uang bergerak; delayed first delivery tidak dapat dibedakan)'];
    $nt = qris_a58_parse_notif_ts($raw);
    if ($nt === null) return [null, 'notif_time tidak valid: waktu event tidak terbukti'];
    if ($nt > $recv) return [null, 'notif_time di masa depan terhadap received_at: jam perangkat tidak tepercaya'];
    return [$nt, null];
}
function qris_a57_event_ts(array $log) {
    [$ts] = qris_a58_event_ts($log);
    return $ts;
}
// Binding invoice provider immutable saat checkout sebagai bukti
// tujuan pengganti waktu event. Kembali epoch binding dibuat atau
// null. Syarat persis: origin checkout, referensi = receipt_ref
// log, target = kandidat, nominal harapan/terbayar = nominal
// event, mata uang IDR. Tabel/kolom belum migrasi = null
// (fail-closed karantina, bukan fallback).
function qris_a58_provider_binding_ts(mysqli $db, array $log, $targetId, $amount) {
    // Audit59: receipt_ref lahir dari teks notifikasi perangkat
    // yang tidak tepercaya (judul/teks/paket diklaim pengirim
    // notify). Teks itu TIDAK mengotorisasi pengecualian checkout:
    // menyebut order_id binding yang benar di teks notifikasi
    // tidak membuktikan uang provider itu yang bergerak. Tanpa
    // verifikasi provider otoritatif yang mengikat event QRIS ini
    // ke invoice itu, pengecualian audit58 dimatikan fail-closed:
    // notif_time tak terbukti = karantina operator, lepas hanya
    // force-match/manual-release berbukti independen.
    return null;
}
function qris_a57_generation_latest(mysqli $db, $targetId) {
    $targetId = (int)$targetId;
    $sel = $db->prepare("SELECT id, proforma_id, kode_unik, expected_nominal, kind, allocated_at FROM qris_allocation_generations WHERE proforma_id = ? ORDER BY id DESC LIMIT 1");
    if ($sel === false) throw new RuntimeException('ledger generasi alokasi tidak dapat disiapkan');
    $sel->bind_param('i', $targetId);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}
function qris_a57_record_generation(mysqli $db, $targetId, $kode, $nominal, $kind) {
    $targetId = (int)$targetId;
    $kodeI = ($kode === null) ? null : (int)$kode;
    $nomI = ($nominal === null) ? null : (int)$nominal;
    $ins = $db->prepare("INSERT INTO qris_allocation_generations (proforma_id, kode_unik, expected_nominal, kind, allocated_at) VALUES (?, ?, ?, ?, NOW())");
    if ($ins === false) throw new RuntimeException('ledger generasi alokasi tidak dapat disiapkan');
    $ins->bind_param('iiis', $targetId, $kodeI, $nomI, $kind);
    $ok = $ins->execute();
    $ins->close();
    if (!$ok) throw new RuntimeException('ledger generasi alokasi gagal ditulis');
}
// Catat first-observed hanya bila generasi terakhir belum membuktikan
// kode+nominal yang sama (hindari baris observed berulang yang
// menggeser bukti ke waktu lebih baru).
function qris_a57_observe_generation(mysqli $db, $targetId, $kode, $nominal) {
    $gen = qris_a57_generation_latest($db, $targetId);
    if ($gen && in_array((string)$gen['kind'], ['alloc', 'observed', 'backfill-observed'], true)
        && (int)$gen['kode_unik'] === (int)$kode
        && (int)$gen['expected_nominal'] === (int)$nominal) return;
    qris_a57_record_generation($db, $targetId, $kode, $nominal, 'observed');
}
// Klasifikasi temporal satu kandidat: ['eligible'|'postdated'|
// 'uncertain', alasan]. Tabel generasi tidak tersedia = exception
// (pemanggil karantina fail-closed).
function qris_a57_temporal_classify(mysqli $db, array $log, array $hit, $amount) {
    [$eventTs, $eventWhy] = qris_a58_event_ts($log);
    $bindingTs = null;
    if ($eventTs === null) {
        // Satu-satunya pengecualian fallback: binding invoice
        // provider immutable saat checkout. Batas urutan memakai
        // waktu binding dibuat: lahir+generasi wajib sebelum
        // binding, karena uang event hanya dapat bergerak sesudah
        // checkout atas tagihan yang sudah ada itu.
        $bindingTs = qris_a58_provider_binding_ts($db, $log, (int)$hit['id'], $amount);
        if ($bindingTs === null) return ['uncertain', 'urutan temporal tak pasti: ' . $eventWhy];
        $eventTs = $bindingTs;
    }
    $gen = qris_a57_generation_latest($db, (int)$hit['id']);
    $genOk = $gen && in_array((string)$gen['kind'], ['alloc', 'observed', 'backfill-observed'], true)
        && (int)$gen['kode_unik'] === (int)($hit['kode_unik'] ?? 0)
        && (int)$gen['expected_nominal'] === (int)$amount;
    $genTs = $gen ? qris_a57_parse_ts((string)$gen['allocated_at'], 'UTC') : null;
    $genBefore = $genOk && $genTs !== null && $genTs < $eventTs;
    $birthRaw = $hit['a56_birth'] ?? null;
    if (!empty($birthRaw)) {
        $birthTs = qris_a57_parse_ts((string)$birthRaw, 'UTC');
        if ($birthTs === null) return ['uncertain', 'urutan temporal tak pasti: waktu lahir kandidat tidak valid'];
        if ($birthTs > $eventTs) return ['postdated', 'kandidat lahir sesudah event'];
        if ($birthTs === $eventTs && !$genBefore) return ['uncertain', 'urutan temporal tak pasti: kandidat lahir pada detik yang sama dengan event tanpa bukti generasi sebelum event'];

    } elseif (!empty($hit['tanggal_terbit']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$hit['tanggal_terbit'])) {
        // Date-only: lahir pada suatu saat dalam interval tanggal itu
        // (basis jam DB). Same-day = urutan tak pasti kecuali generasi
        // alokasi sebelum event membuktikan sebaliknya; TANPA
        // tenggang +1 hari audit56.
        $d0 = qris_a57_parse_ts((string)$hit['tanggal_terbit'] . ' 00:00:00', 'UTC');
        if ($d0 === null) return ['uncertain', 'tanggal_terbit tidak valid'];
        if ($d0 > $eventTs) return ['postdated', 'kandidat lahir sesudah event (tanggal_terbit sesudah hari event)'];
        if ($eventTs < $d0 + 86400 && !$genBefore) return ['uncertain', 'urutan temporal tak pasti: kandidat date-only same-day tanpa bukti generasi sebelum event'];
    } elseif (!$genBefore) {
        return ['uncertain', 'urutan temporal tak pasti: waktu lahir kandidat tidak terbukti'];
    }
    if (!$gen) return ['uncertain', 'urutan temporal tak pasti: generasi alokasi kandidat tidak terbukti (ledger kosong)'];
    if (!$genOk) return ['uncertain', 'urutan temporal tak pasti: generasi alokasi terakhir tidak cocok kode/nominal kandidat'];
    if ($genTs === null) return ['uncertain', 'urutan temporal tak pasti: waktu generasi alokasi tidak valid'];
    if ($genTs > $eventTs) return ['postdated', 'generasi alokasi kandidat lahir sesudah event'];
    if ($genTs === $eventTs) return ['uncertain', 'urutan temporal tak pasti: generasi alokasi pada detik yang sama dengan event'];
    return ['eligible', 'kandidat dan generasi alokasi terbukti sebelum event'];
}

function qris_a56_hold(mysqli $db, $logId, $note) {
    $note = mb_substr((string)$note, 0, 255);
    $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
    $upd->bind_param('si', $note, $logId);
    $upd->execute();
    $held = $upd->affected_rows === 1;
    $upd->close();
    if (!$held) {
        $chk = $db->prepare("SELECT match_status FROM qris_notif_log WHERE id = ? AND applied_at IS NULL");
        $chk->bind_param('i', $logId);
        $chk->execute();
        $row = $chk->get_result()->fetch_assoc();
        $chk->close();
        $held = $row && $row['match_status'] === 'logged';
    }
    return $held;
}
// Eligibilitas kandidat Audit56. Kembali [hitsEligible, hold|null]:
// hold = ['via'=>..., 'note'=>...] bila event wajib karantina.
// - Ikatan matched lama (prior) immutable: prior eligible = satu-
//   satunya kandidat; prior tidak eligible tetapi kandidat lain ada
//   = karantina, TIDAK rebind otomatis.
// - Kandidat lahir sesudah event diterima (payment.waktu > received_at
//   + 60 dtk; fallback tanggal_terbit bergranularitas tanggal +
//   tenggang 1 hari zona waktu) tidak eligible: uang yang tiba
//   sebelum tagihan ada tidak membuktikan tagihan itu tujuannya.
function qris_candidate_eligibility(mysqli $db, array $log, array $hits, $amount) {
    $prior = isset($log['matched_id_proforma']) && $log['matched_id_proforma'] !== null
        ? (int)$log['matched_id_proforma'] : 0;
    $eligible = []; $postdated = []; $uncertain = [];
    foreach ($hits as $h) {
        try { [$cls, $reason] = qris_a57_temporal_classify($db, $log, $h, $amount); }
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
                'note' => 'ikatan event ke proforma ' . $prior . ' tidak di-rebind otomatis ke kandidat lain (' . $ids . ') — ditahan untuk tinjauan operator; lepas hanya force-match berbukti independen']];
        }
        return [[], null];
    }
    // Kandidat tak pasti bisa jadi tujuan sebenarnya: jangan
    // auto-match kandidat eligible lain di nominal yang sama.
    if (count($uncertain) > 0) {
        $ids = implode(',', array_map(function ($h) { return (int)$h['id']; }, $uncertain));
        return [[], ['via' => 'temporal-uncertain',
            'note' => 'karantina temporal: ' . $uncertain[0]['_a57_reason'] . ' (proforma ' . $ids . ') — uang tidak otomatis melunasi kandidat ini; ditahan untuk tinjauan operator; lepas hanya force-match berbukti independen']];
    }
    if (count($eligible) === 0 && count($postdated) > 0) {
        $ids = implode(',', array_map(function ($h) { return (int)$h['id']; }, $postdated));
        return [[], ['via' => 'candidate-postdates-event',
            'note' => 'kandidat proforma ' . $ids . ' lahir sesudah event diterima — uang lama tidak otomatis melunasi tagihan baru; ditahan untuk tinjauan operator; lepas hanya force-match berbukti independen']];
    }
    return [$eligible, null];
}

function qris_match_notification(mysqli $db, $logId) {
    $db->query("SET @paylist_writer_version = 2"); // Audit57 fenced rollback: writer generasi 2 (klaim/tombstone-aware)
    $logId = (int)$logId;
    $sel = $db->prepare("SELECT id, amount, match_status, applied_at, raw_title, raw_text, notif_time, received_at, receipt_ref, spent_of_log_id, matched_id_pelanggan, matched_id_proforma FROM qris_notif_log WHERE id = ?");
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

    // Audit80: pencairan dana bukan pembayaran — tercatat untuk
    // audit, tidak pernah jadi kandidat match/apply.
    if (qris_is_disbursement_notification($log['raw_title'] ?? '', $log['raw_text'] ?? '')) {
        $note = 'notifikasi pencairan dana (non-pembayaran) — tidak dicocokkan (audit80)';
        $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ? AND applied_at IS NULL");
        $upd->bind_param('si', $note, $logId);
        $upd->execute();
        $upd->close();
        return ['status' => 'logged', 'candidates' => 0, 'disbursement' => true, 'note' => $note];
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
    // Penjaga notif-time (Audit35-x4c): struk TANPA referensi di luar
    // jendela 72 jam yang notif_time-nya SAMA PERSIS dengan pembayaran
    // yang sudah diterapkan dan sidiknya sama adalah repost struk yang
    // sama — bukan pembayaran baru. Pembayaran bulanan sah memakai
    // sidik sama tetapi notif_time berbeda, jadi tidak tertahan.
    // Ditahan sebagai DUGAAN (spent_of_log_id TIDAK ditulis, seperti
    // penjaga watch): baris tetap logged, tanpa apply/pemasukan/
    // perubahan masa/poin, dan dapat dilepas operator lewat
    // force-match berbukti; re-match memanggil matcher yang sama
    // sehingga ikut tertahan. Hanya untuk ref NULL — struk bereferensi
    // sudah ditahan permanen oleh dedupe eksak di atas.
    if ($ref === null && ($log['notif_time'] ?? '') !== '') {
        $ntOf = qris_notiftime_repost_source($db, $log);
        if ($ntOf !== null) {
            $note = 'diduga repost log #' . $ntOf . ' (notif_time sama persis dengan pembayaran yang sudah diterapkan; sidik sama; di luar jendela 72 jam) — ditahan untuk tinjauan operator; periksa manual';
            $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
            $upd->bind_param('si', $note, $logId);
            $upd->execute();
            $held = $upd->affected_rows === 1;
            $upd->close();
            if (!$held) {
                // Tahan harus idempoten: menulis catatan yang sama
                // persis menghasilkan affected_rows 0 — baris yang
                // masih belum diterapkan + logged tetap tertahan.
                $chkN = $db->prepare("SELECT match_status FROM qris_notif_log WHERE id = ? AND applied_at IS NULL");
                $chkN->bind_param('i', $logId);
                $chkN->execute();
                $rowN = $chkN->get_result()->fetch_assoc();
                $chkN->close();
                $held = $rowN && $rowN['match_status'] === 'logged';
            }
            if ($held) {
                // loser_noted=true: catatan ini sekaligus penanda
                // pemenang (dipakai cabang 0-kandidat di bawah dan
                // pelepas kecocokan lama di qris_rematch_log, yang
                // mempertahankan catatan ini bila baris tadinya matched).
                return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'notif-time', 'suspected_of' => $ntOf, 'loser_noted' => true];
            }
        }
    }
    // Penjaga klaim durable D20: struk TANPA referensi yang sidiknya sama
    // dengan pembayaran yang SUDAH diterapkan — BERAPA PUN usianya —
    // adalah AMBIGU (repost lama atau pembayaran baru bersidik identik)
    // dan TIDAK BOLEH dicocokkan normal. Ditahan sebagai DUGAAN
    // (spent_of_log_id TIDAK ditulis, seperti penjaga watch/x4c): baris
    // tetap logged, tanpa apply/pemasukan/perubahan masa/poin, terlihat
    // operator di filter "Belum cocok", dapat dilepas lewat force-match
    // berbukti (jejak lepas-tahan-d20) atau ditolak (tetap logged).
    // Penempatan sesudah penjaga sidik 72 jam + penjaga notif-time:
    // di dalam jendela sudah spent; notif_time sama sudah via=notif-time;
    // yang sampai ke sini berjarak >72 jam dengan notif_time berbeda
    // atau kosong. Tanpa penjaga ini, repost dengan notif_time yang
    // berubah (atau tanpa stempel) melunasi invoice baru — satu
    // pembayaran, dua settlement (temuan x4c yang sama, tanpa syarat
    // notif_time sama). Pembayaran bulanan sah bersidik identik ikut
    // tertahan — dipulihkan lewat pelepasan operator (lihat komentar
    // di atas qris_spent_source).
    if ($ref === null) {
        $d20Of = qris_durable_spent_source($db, $log);
        if ($d20Of !== null) {
            $ntKet = ($log['notif_time'] ?? '') === '' ? 'notif_time kosong' : 'notif_time berbeda';
            $note = 'diduga pembayaran ganda (D20): sidik sama dengan pembayaran log #' . $d20Of . ' yang sudah diterapkan di luar jendela 72 jam (' . $ntKet . ') — ditahan untuk tinjauan operator; periksa manual';
            $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
            $upd->bind_param('si', $note, $logId);
            $upd->execute();
            $held = $upd->affected_rows === 1;
            $upd->close();
            if (!$held) {
                // Tahan harus idempoten (pola penjaga watch/x4c):
                // menulis catatan yang sama persis menghasilkan
                // affected_rows 0 — baris yang masih belum diterapkan
                // + logged tetap tertahan.
                $chkD = $db->prepare("SELECT match_status FROM qris_notif_log WHERE id = ? AND applied_at IS NULL");
                $chkD->bind_param('i', $logId);
                $chkD->execute();
                $rowD = $chkD->get_result()->fetch_assoc();
                $chkD->close();
                $held = $rowD && $rowD['match_status'] === 'logged';
            }
            if ($held) {
                return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'd20-durable', 'suspected_of' => $d20Of, 'loser_noted' => true];
            }
        }
    }
    // Penjaga klaim spent Audit37: klaim durable independen
    // (qris_spent_claims) atas (account, amount) milik log lain menahan
    // baris ini sebagai DUGAAN — termasuk bila judul/teks berubah,
    // referensi muncul/hilang, atau baris log pemenang sudah
    // dihapus/dibalik/ter-retensi (lookup sidik di atas tidak lagi
    // menemukannya). Penegak atomiknya insert klaim di transaksi apply;
    // penjaga ini karantina dini agar baris terlihat operator dan
    // tidak pernah hilang diam-diam. spent_of_log_id TIDAK ditulis:
    // pembayaran asli kedua dipulihkan operator dengan bukti
    // (force-match). Tabel klaim tidak tersedia = fail-closed karantina.
    try {
        $spentClaim = qris_spent_claim_lookup($db, qris_spent_account(), (int)$amount);
    } catch (Throwable $e) {
        $spentClaim = null;
        $note = 'klaim spent durable tidak dapat diperiksa (' . get_class($e) . ') — ditahan fail-closed untuk tinjauan operator; periksa manual';
        $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
        $upd->bind_param('si', $note, $logId);
        $upd->execute();
        $held = $upd->affected_rows === 1;
        $upd->close();
        if (!$held) {
            $chkS = $db->prepare("SELECT match_status FROM qris_notif_log WHERE id = ? AND applied_at IS NULL");
            $chkS->bind_param('i', $logId);
            $chkS->execute();
            $rowS = $chkS->get_result()->fetch_assoc();
            $chkS->close();
            $held = $rowS && $rowS['match_status'] === 'logged';
        }
        if ($held) {
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'spent-claim-unavailable', 'loser_noted' => true];
        }
    }
    if ($spentClaim && (int)$spentClaim['log_id'] !== $logId) {
        $claimOwner = (int)$spentClaim['log_id'];
        $note = (string)($spentClaim['claim_kind'] ?? '') === 'manual-ledger'
            ? 'diduga pembayaran ganda (klaim spent durable): nominal Rp ' . (int)$amount . ' sudah terklaim settlement manual proforma ' . (int)$spentClaim['proforma_id'] . ' pada ' . (string)$spentClaim['created_at'] . ' — ditahan untuk tinjauan operator; lepas hanya dengan bukti independen'
            : 'diduga pembayaran ganda (klaim spent durable): nominal Rp ' . (int)$amount . ' sudah terklaim log #' . $claimOwner . ' pada ' . (string)$spentClaim['created_at'] . ' — ditahan untuk tinjauan operator; lepas hanya dengan bukti independen';
        $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
        $upd->bind_param('si', $note, $logId);
        $upd->execute();
        $held = $upd->affected_rows === 1;
        $upd->close();
        if (!$held) {
            $chkS = $db->prepare("SELECT match_status FROM qris_notif_log WHERE id = ? AND applied_at IS NULL");
            $chkS->bind_param('i', $logId);
            $chkS->execute();
            $rowS = $chkS->get_result()->fetch_assoc();
            $chkS->close();
            $held = $rowS && $rowS['match_status'] === 'logged';
        }
        if ($held) {
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'spent-claim', 'suspected_of' => $claimOwner, 'loser_noted' => true];
        }
    }
    // Audit56: pemenang historis per-event SEBELUM kandidat saat ini.
    // Event yang sudah terklaim log lain (dedupe berubah, baris log
    // pemenang berubah/ter-retensi) tidak pernah dicocokkan ke
    // tagihan baru. Tabel klaim tidak tersedia = karantina fail-closed.
    try {
        $evIdentity = qris_event_identity((int)$amount, (string)($log['raw_title'] ?? ''), (string)($log['raw_text'] ?? ''), (string)($log['notif_time'] ?? ''), $ref);
        $evClaim = qris_event_claim_lookup($db, $evIdentity);
    } catch (Throwable $e) {
        if (qris_a56_hold($db, $logId, 'klaim per-event durable tidak dapat diperiksa (' . get_class($e) . ') — ditahan fail-closed untuk tinjauan operator; periksa manual')) {
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'event-claim-unavailable', 'loser_noted' => true, 'binding_preserved' => true];
        }
        $evClaim = null;
    }
    if ($evClaim && (int)$evClaim['log_id'] !== $logId) {
        if (qris_a56_hold($db, $logId, 'event ini sudah terklaim log #' . (int)$evClaim['log_id'] . ' untuk proforma ' . (int)$evClaim['target_id'] . ' (klaim per-event durable) — tidak dicocokkan ke tagihan lain; lepas hanya dengan bukti independen')) {
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'event-claim', 'suspected_of' => (int)$evClaim['log_id'], 'loser_noted' => true, 'binding_preserved' => true];
        }
    }
    // Penjaga ledger manual Audit38: event yang nominalnya cocok
    // dengan pemasukan manual baru-baru ini (persis / nominal
    // harapan proforma manual) ditahan SEBELUM kandidat dicari dan
    // sebelum settlement otomatis apa pun. Identitas kandidat
    // (pelanggan+dasar) diperiksa lagi di cabang 1 kandidat di
    // bawah; penegak lombanya ada di apply + klaim manual-ledger.
    try {
        $manualHold = qris_manual_ledger_hold($db, (int)$amount);
    } catch (Throwable $e) {
        $note = 'ledger manual tidak dapat diperiksa (' . get_class($e) . ') — ditahan fail-closed untuk tinjauan operator; periksa manual';
        $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
        $upd->bind_param('si', $note, $logId);
        $upd->execute();
        $held = $upd->affected_rows === 1;
        $upd->close();
        if (!$held) {
            $chkM = $db->prepare("SELECT match_status FROM qris_notif_log WHERE id = ? AND applied_at IS NULL");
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
        // Audit41: klaim karantina durable sebelum settlement.
        try { qris_legacy_quarantine_plant($db, $logId, (int)$amount, $manualHold); }
        catch (Throwable $e) { error_log('klaim karantina legacy gagal log ' . $logId . ': ' . get_class($e)); }
        $note = mb_substr('karantina ambiguitas legacy: diduga pembayaran sama dengan ledger manual ' . $manualHold['idtrx'] . ' (' . $manualHold['tanggal_pembayaran'] . ', kelas ' . $manualHold['match_kind'] . ', account ' . $manualHold['account'] . ') — settlement otomatis ditolak, ditahan untuk tinjauan operator; lepas hanya dengan bukti independen', 0, 255);
        $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
        $upd->bind_param('si', $note, $logId);
        $upd->execute();
        $held = $upd->affected_rows === 1;
        $upd->close();
        if (!$held) {
            $chkM = $db->prepare("SELECT match_status FROM qris_notif_log WHERE id = ? AND applied_at IS NULL");
            $chkM->bind_param('i', $logId); $chkM->execute();
            $rowM = $chkM->get_result()->fetch_assoc(); $chkM->close();
            $held = $rowM && $rowM['match_status'] === 'logged';
        }
        if ($held) {
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => 'manual-ledger', 'manual_idtrx' => $manualHold['idtrx'], 'loser_noted' => true];
        }
    }
    $hits = qris_find_candidates($db, (int)$amount);
    // Audit56: binding immutable + kandidat lahir sesudah event.
    [$hits, $a56Hold] = qris_candidate_eligibility($db, $log, $hits, (int)$amount);
    if ($a56Hold !== null) {
        if (qris_a56_hold($db, $logId, $a56Hold['note'])) {
            return ['status' => 'logged', 'candidates' => 0, 'suspected' => true, 'via' => $a56Hold['via'], 'loser_noted' => true, 'binding_preserved' => true];
        }
    }
    if (count($hits) === 1) {
        $mid = (int)$hits[0]['id_pelanggan'];
        $mpf = (int)$hits[0]['id'];
        // Audit38 identitas kandidat vs ledger manual: pelanggan sama
        // + dasar sama dengan pemasukan manual baru-baru ini (idtrx
        // manual berbeda dari kandidat) = diduga pembayaran yang
        // sama sudah dicatat manual untuk proforma sebelumnya.
        try {
            $manualIdHold = qris_manual_ledger_hold($db, (int)$amount, $mid, qris_base_from_proforma_row($hits[0]), str_replace('PRO-', 'INV-', (string)($hits[0]['idtrx'] ?? '')));
        } catch (Throwable $e) { $manualIdHold = ['idtrx' => '(ledger tidak terbaca)', 'tanggal_pembayaran' => '', 'match_kind' => 'manual-ledger-unavailable']; }
        if ($manualIdHold !== null) {
            try { qris_legacy_quarantine_plant($db, $logId, (int)$amount, $manualIdHold); }
            catch (Throwable $e) { error_log('klaim karantina legacy gagal log ' . $logId . ': ' . get_class($e)); }
            $note = mb_substr('karantina ambiguitas legacy: diduga pembayaran sama dengan ledger manual ' . $manualIdHold['idtrx'] . ' (' . $manualIdHold['tanggal_pembayaran'] . ', kelas ' . $manualIdHold['match_kind'] . ', account ' . ($manualIdHold['account'] ?? qris_spent_account()) . ') — settlement otomatis ditolak, ditahan untuk tinjauan operator; lepas hanya dengan bukti independen', 0, 255);
            $upd = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
            $upd->bind_param('si', $note, $logId);
            $upd->execute();
            $held = $upd->affected_rows === 1;
            $upd->close();
            if (!$held) {
                $chkM = $db->prepare("SELECT match_status FROM qris_notif_log WHERE id = ? AND applied_at IS NULL");
                $chkM->bind_param('i', $logId); $chkM->execute();
                $rowM = $chkM->get_result()->fetch_assoc(); $chkM->close();
                $held = $rowM && $rowM['match_status'] === 'logged';
            }
            if ($held) {
                return ['status' => 'logged', 'candidates' => 1, 'suspected' => true, 'via' => 'manual-ledger', 'manual_idtrx' => $manualIdHold['idtrx'], 'loser_noted' => true];
            }
        }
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
        // Audit41: ambiguitas kandidat + ambiguitas legacy bersamaan
        // (mis. dua log konkuren, dua invoice dasar sama, ledger
        // manual kode-NULL lama) tetap karantina legacy durable,
        // bukan sekadar ambiguous generik.
        foreach ($hits as $hitAmb) {
            try {
                $holdAmb = qris_manual_ledger_hold($db, (int)$amount, (int)$hitAmb['id_pelanggan'],
                    qris_base_from_proforma_row($hitAmb),
                    str_replace('PRO-', 'INV-', (string)($hitAmb['idtrx'] ?? '')));
            } catch (Throwable $e) { $holdAmb = null; }
            if ($holdAmb !== null) {
                try { qris_legacy_quarantine_plant($db, $logId, (int)$amount, $holdAmb); }
                catch (Throwable $e) { error_log('klaim karantina legacy gagal log ' . $logId . ': ' . get_class($e)); }
                $noteAmb = mb_substr('karantina ambiguitas legacy: diduga pembayaran sama dengan ledger manual ' . $holdAmb['idtrx'] . ' (' . $holdAmb['tanggal_pembayaran'] . ', kelas ' . $holdAmb['match_kind'] . ', account ' . ($holdAmb['account'] ?? qris_spent_account()) . '); ' . count($hits) . ' kandidat — settlement otomatis ditolak; lepas hanya dengan bukti independen', 0, 255);
                $updAmb = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
                $updAmb->bind_param('si', $noteAmb, $logId);
                $updAmb->execute();
                $heldAmb = $updAmb->affected_rows === 1;
                $updAmb->close();
                if (!$heldAmb) {
                    $chkAmb = $db->prepare("SELECT match_status FROM qris_notif_log WHERE id = ? AND applied_at IS NULL");
                    $chkAmb->bind_param('i', $logId); $chkAmb->execute();
                    $rowAmb = $chkAmb->get_result()->fetch_assoc(); $chkAmb->close();
                    $heldAmb = $rowAmb && $rowAmb['match_status'] === 'logged';
                }
                if ($heldAmb) {
                    return ['status' => 'logged', 'candidates' => count($hits), 'suspected' => true, 'via' => 'manual-ledger', 'manual_idtrx' => $holdAmb['idtrx'], 'loser_noted' => true];
                }
                break;
            }
        }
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
    // 0 kandidat UNPAID/PENDING/EXPIRED berkode. C3 bentuk B: periksa apakah nominal ini sama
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
        $note = 'nominal sama dengan pembayaran log #' . (int)$winner['id'] . ' yang melunasi proforma ' . (int)$winner['matched_id_proforma'] . ' — kemungkinan bayar ganda / kalah berebut; periksa manual';
        $upd = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ? AND match_status IN ('logged','ambiguous','matched') AND applied_at IS NULL");
        $upd->bind_param('si', $note, $logId);
        $upd->execute();
        $loserNoted = $upd->affected_rows === 1;
        $upd->close();
    }
    return ['status' => 'logged', 'candidates' => 0, 'loser_noted' => $loserNoted];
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
    // Hook point — channel alert = aplikasi Android (Stage D); WA/email server DIPENDING.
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
    // Audit41 P1: staging fail-closed — TIDAK ada fallback gateway
    // live. Endpoint wajib env stub terisolasi yang valid
    // (kontak_wa_stub_endpoint); env hilang/invalid/host publik =
    // gagal tanpa curl, baris alert tetap pending/failed terbatas.
    $err = null; $messageId = null;
    $waKontak = __DIR__ . '/../functions/kontak.php';
    if (file_exists($waKontak)) require_once $waKontak;
    $waUrl = function_exists('kontak_wa_stub_endpoint')
        ? kontak_wa_stub_endpoint('message') : null;
    if ($waUrl === null) {
        return [null, 'gateway WA stub tidak dikonfigurasi/invalid (fail-closed staging, tanpa kirim live)'];
    }
    // Audit49: jalur alert diverifikasi terpisah dari effect —
    // identitas listener stub tetap wajib terbukti tepat sebelum
    // POST alert; listener salah/hilang = payload alert tidak
    // dikirim, baris tetap pending/failed terbatas.
    if (!function_exists('kontak_wa_stub_identity_ok') || !kontak_wa_stub_identity_ok()) {
        return [null, 'identitas stub WA tidak terbukti di 127.0.0.1:18099/identity (listener salah/hilang) — payload alert tidak dikirim, fail-closed'];
    }
    try {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL            => $waUrl,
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

function qris_alert_flush(mysqli $db, $deadlineTs = null) {
    // Audit71 D35 (keputusan owner 16 Des 2026): guard enabled di
    // awal flush, SEBELUM fence/reaper/klaim/kirim, pola D35
    // warganet. Alert nonaktif (enabled != 1, termasuk config tidak
    // terbaca) = return disabled=1 tanpa mutasi antrean, dari
    // pemanggil mana pun; antrean historis lestari tanpa replay.
    $stats = ['reaped' => 0, 'sent' => 0, 'failed' => 0, 'requeued' => 0, 'cancelled' => 0, 'deadline_hit' => 0, 'disabled' => 0];
    $cfgRes = $db->query("SELECT enabled FROM qris_alert_config ORDER BY id ASC LIMIT 1");
    $cfg = $cfgRes ? $cfgRes->fetch_assoc() : null;
    if (!$cfg || (int)$cfg['enabled'] !== 1) { $stats['disabled'] = 1; return $stats; }
    // Audit44 D21: flush efek kedua hanya di job container
    // terkelola host; web/stub/luar boundary ditolak.
    require_once __DIR__ . '/paylist_fence.php';
    pf_effect_gate('qris_alert_flush');
    // Reaper klaim basi: pengirim yang mati di tengah kirim (timeout
    // kirim 10 dtk; ambang 120 dtk) meninggalkan status 'sending' -
    // kembalikan ke 'pending' agar at-least-once tetap hidup. Token
    // klaim lama dibersihkan; finalisasi basi apa pun sesudah ini
    // ditolak fencing di qris_alert_finalize.
    // Mengembalikan ringkasan hitungan putaran ini (reaped/sent/
    // failed/requeued/cancelled) untuk worker terjadwal dan log.
    $db->query("UPDATE qris_alert_outbox SET status = 'pending', claimed_at = NULL, claim_token = NULL WHERE status = 'sending' AND claimed_at < (NOW() - INTERVAL 120 SECOND)");
    $stats['reaped'] = (int)$db->affected_rows;
    $res = $db->query("SELECT id, log_id, wa_number, message, attempts FROM qris_alert_outbox WHERE status = 'pending' ORDER BY id ASC LIMIT 5");
    if (!$res) return $stats;
    $pending = $res->fetch_all(MYSQLI_ASSOC);
    if (!$pending) return $stats;

    $waCfg = __DIR__ . '/../wa/wa_config.php';
    if (file_exists($waCfg)) require_once $waCfg;

    foreach ($pending as $row) {
        // Audit37: deadline putaran — jangan klaim baris baru melewati
        // deadline; baris tersisa tetap pending untuk tick berikutnya.
        if ($deadlineTs !== null && microtime(true) >= (float)$deadlineTs) { $stats['deadline_hit'] = 1; break; }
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

// Audit55 (14 Des 2026) — duplikat dedupe notify atas baris `logged`
// WAJIB di-re-match, bukan short-circuit mengembalikan status
// tersimpan: notifikasi pertama bisa tiba saat kandidat belum
// eligible (mis. proforma masih EXPIRED berkode sebelum Audit55,
// atau kode belum lahir), lalu pengiriman ulang notifikasi yang sama
// (dedupe_key sama) adalah pemicu sah untuk mencoba lagi. Tanpa ini
// baris tertahan `logged` selamanya sampai operator turun tangan.
// Hanya baris `logged` + belum diterapkan + tanpa tanda spent +
// bernominal yang di-re-match (lewat qris_rematch_log yang sama
// dengan jalur operator: kunci FOR UPDATE, stempel audit
// rematched_by='notify-duplicate', apply + klaim atomik yang sama).
// Duplikat matched/ambiguous/spent/sudah diterapkan idempoten:
// status tersimpan dikembalikan apa adanya tanpa rematch/kredit
// kedua. Mengembalikan bentuk respons match notify.php, atau null
// bila baris tidak ditemukan.
function qris_duplicate_rematch(mysqli $db, $dedupeKey) {
    $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id FROM qris_notif_log WHERE dedupe_key = ?");
    if (!$sel) return null;
    $sel->bind_param('s', $dedupeKey);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$row) return null;
    $tersimpan = ['status' => $row['match_status'], 'rematched' => false];
    if ($row['match_status'] === 'matched') {
        $tersimpan['id_pelanggan'] = (int)$row['matched_id_pelanggan'];
        $tersimpan['proforma'] = (int)$row['matched_id_proforma'];
    }
    $layak = $row['match_status'] === 'logged'
        && $row['applied_at'] === null
        && empty($row['spent_of_log_id'])
        && $row['amount'] !== null && (int)$row['amount'] > 0;
    if (!$layak) return $tersimpan;
    $rm = qris_rematch_log($db, (int)$row['id'], 'notify-duplicate');
    $hasil = ['status' => $rm['after'] ?? $row['match_status'], 'rematched' => true];
    if ($hasil['status'] === 'matched') {
        if (isset($rm['id_pelanggan'])) $hasil['id_pelanggan'] = (int)$rm['id_pelanggan'];
        if (isset($rm['proforma'])) $hasil['proforma'] = (int)$rm['proforma'];
        $hasil['apply'] = !empty($rm['applied']) ? 'ok' : 'skip';
    } elseif ($hasil['status'] === 'ambiguous') {
        $hasil['candidates'] = (int)($rm['candidates'] ?? 0);
    }
    return $hasil;
}

// Re-match satu baris log (§5 desain). Mengembalikan
// ['ok', 'log_id', 'before', 'after', 'applied', 'note', ...] plus
// 'applied_at'/'apply_note' segar sesudah pelunasan (untuk tampilan admin).
function qris_rematch_log(mysqli $db, $logId, $oleh) {
    $db->query("SET @paylist_writer_version = 2"); // Audit57 fenced rollback: writer generasi 2 (klaim/tombstone-aware)
    $logId = (int)$logId;
    $oleh = mb_substr((string)$oleh, 0, 64);
    $out = ['ok' => false, 'log_id' => $logId, 'before' => null, 'after' => null, 'applied' => false, 'note' => ''];

    $match = null;
    $after = null;
    $db->begin_transaction();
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

        // Audit80: baris pencairan dana tidak pernah dilepas ke pelunasan.
        if (qris_log_is_disbursement($db, $logId)) {
            $db->rollback();
            $out['after'] = $log['match_status'];
            $out['note'] = 'notifikasi pencairan dana (non-pembayaran) — re-match ditolak (audit80)';
            return $out;
        }
        // Audit34: baris bertanda spent TIDAK boleh di-re-match (jalurnya
        // resolve tertaut qris_resolve_spent) — dipulihkan dari .bak.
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
            $noteB = 'containment B: rematch otomatis dikarantina (pemicu ' . $oleh . ') — pelepasan manual berbukti independen saja';
            $updB = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ? AND applied_at IS NULL");
            $updB->bind_param('si', $noteB, $logId);
            $updB->execute();
            $updB->close();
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
        $match = qris_match_notification($db, $logId);
        $after = $match['status'];
        // C3: re-match atas loser matched yang tidak menemukan kandidat
        // melepaskan kecocokan lamanya (proforma lama sudah PAID / tidak
        // cocok lagi) agar baris kembali `logged` dan terlihat di filter
        // "Belum cocok". Catatan matcher (bila ada penanda loser) dipertahankan;
        // bila matcher tidak mencatat apa-apa, tulis catatan lepas generik.
        if ($after === 'logged' && $log['match_status'] === 'matched' && empty($match['binding_preserved'])) {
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
        // Audit31-fix2 (port warganet): `transitioned=false` TIDAK selalu
        // berarti kalah oleh aktor lain. UPDATE transisi matcher menulis
        // nilai yang sama persis bila baris SUDAH `matched` ke proforma
        // yang sama (loser konkuren C3) -> affected_rows = 0 walau tidak
        // ada aktor lain yang menang. Karena itu baca ulang state
        // terbaru: bila baris masih `matched` ke proforma yang sama,
        // belum diterapkan, dan proforma itu masih UNPAID, coba pelunasan
        // SEKALI lewat jalur apply yang sama (kunci FOR UPDATE log ->
        // proforma -> pelanggan, klaim proforma status IN ('UNPAID','PENDING','EXPIRED'), klaim
        // receipt_ref, guard pemasukan, update relatif + fence di dalam
        // transaksi apply sendiri). Bila klaim kalah di dalam apply,
        // apply gagal fail-closed dan baris tetap matched + belum
        // diterapkan. Bila baca-ulang menunjukkan proforma lain atau
        // proforma sudah PAID, itu kekalahan sungguhan — berhenti seperti
        // sebelumnya.
        $ditangani = false;
        try {
            $chk = $db->prepare("SELECT match_status, matched_id_proforma, applied_at FROM qris_notif_log WHERE id = ?");
            $chk->bind_param('i', $logId);
            $chk->execute();
            $seg = $chk->get_result()->fetch_assoc();
            $chk->close();
            $profIdSeg = isset($match['proforma']) ? (int)$match['proforma'] : 0;
            $targetSama = $seg && $seg['match_status'] === 'matched' && $seg['applied_at'] === null
                && (int)$seg['matched_id_proforma'] === $profIdSeg && $profIdSeg > 0;
            if ($targetSama) {
                $chkP = $db->prepare("SELECT status FROM proforma WHERE id = ?");
                $chkP->bind_param('i', $profIdSeg);
                $chkP->execute();
                $profSeg = $chkP->get_result()->fetch_assoc();
                $chkP->close();
                if ($profSeg && $profSeg['status'] !== 'PAID') {
                    require_once __DIR__ . '/qris_apply.php';
                    $applyRes = qris_apply_payment($db, $logId);
                    $out['applied'] = !empty($applyRes['applied']);
                    if ($out['applied']) {
                        $out['note'] = 'cocok (sudah matched ke tagihan yang sama) + dilunasi';
                    } else {
                        $langkah = isset($applyRes['steps']) && is_array($applyRes['steps']) ? implode('; ', $applyRes['steps']) : '';
                        $out['note'] = 'cocok (sudah matched ke tagihan yang sama), pelunasan dilewati: ' . mb_substr($langkah, 0, 200);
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

// Audit34 (11 Des 2026, staging deV2): lapisan klaim-resi dipulihkan
// selektif dari qris_match.php.bak-20261205-fenceentry (verbatim, kecuali
// tanpa perubahan lain) — evidence/watch/bind/klaim/resolve/force-match.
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
    // Audit102 R2: jangkar auto principal notify wajib lewat
    // prosedur tervalidasi qris_notify_watch_anchor
    // (account/provider/target tetap di SQL, digit persis
    // receipt_ref log belum ter-apply). Grant INSERT watch
    // langsung TIDAK diberikan ke notify (poisoning terbukti
    // fase A R2); fallback INSERT di bawah hanya berhasil
    // untuk writer/operator pemegang grant itu, notify
    // fail-closed. SIGNAL validasi 1644 = ditolak, bukan ACK.
    if ($provider === 'auto' && (int)$targetId === 0) {
        $call = $db->prepare("CALL qris_notify_watch_anchor(?, ?)");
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
                $owner = qris_evidence_watch_find($db, $digits);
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
    $acc = qris_evidence_account();
    $rawErrno = 0;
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
    }
    // Audit102 paritas v2: digits mentah tidak ter-grant ke
    // principal notify; baca status via view proyeksi hash.
    // View absen/gagal = exception fail-closed (bukan
    // "tidak ada watch").
    $sel = $db->prepare("SELECT account, provider, log_id, target_id FROM qris_notify_watch_status WHERE digits_sha256 = ? AND account = ? LIMIT 1");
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
//    tujuan (rumus matcher yang sama) dan proforma harus
//    UNPAID/PENDING/EXPIRED berkode (Audit54/Audit55);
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
function qris_resolve_spent(mysqli $db, $logId, $oleh, $buktiRef, $proformaId, $provider = '', $paidAt = '') {
    // Audit88: satu otoritas release eksklusif + tuple;
    // tanpa config/non-eksekutor ditolak nol kredit.
    require_once __DIR__ . '/release_authority.php';
    if (!paylist_release_authority_active()) {
        [$pv88, $ek88, $err88] = qris_release_validate_input($oleh, trim((string)$buktiRef), $provider, $paidAt);
        if ($err88 !== null) return ['ok' => false, 'log_id' => (int)$logId, 'mode' => 'resolve', 'applied' => false, 'note' => $err88];
        return paylist_release_authority_run($db, [
            'actor' => mb_substr(trim((string)$oleh), 0, 64),
            'evidence' => trim((string)$buktiRef), 'provider' => $pv88,
            'paid_at' => trim((string)$paidAt), 'log_id' => (int)$logId,
            'payment_id' => (int)$proformaId, 'action' => 'resolve',
        ], function ($destConn) use ($logId, $oleh, $buktiRef, $proformaId, $pv88, $paidAt) {
            return qris_resolve_spent($destConn, $logId, $oleh, $buktiRef, $proformaId, $pv88, $paidAt);
        });
    }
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

        // Audit80: baris pencairan dana tidak pernah dilepas ke pelunasan.
        if (qris_log_is_disbursement($db, $logId)) {
            $db->rollback();
            $out['after'] = $log['match_status'];
            $out['note'] = 'notifikasi pencairan dana (non-pembayaran) — resolve ditolak (audit80)';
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
        if (!in_array($prof['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true)) {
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
        paylist_release_authority_commit($db);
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
        // Audit37: bukti independen operator adalah dasar pelepasan
        // klaim spent (pembayaran asli di dalam jendela 72 jam yang
        // tertahan sebagai spent tetap dapat dipulihkan, tanpa
        // membuka replay tanpa bukti).
        [$applied88, $applyNote88] = qris_release_apply_with_reconcile($db, $logId, $proformaId, $oleh, $provider, qris_evidence_key($buktiFull, $provider), trim((string)$paidAt), (string)$cid);
        $out['applied'] = $applied88;
        if ($applied88 === true) {
            $out['note'] = 'resolve + dilunasi';
        } elseif ($applied88 === null) {
            $out['commit_status'] = 'UNKNOWN';
            $out['authority_decision'] = 'UNKNOWN_COMMIT';
            $out['note'] = 'UNKNOWN commit resolve: ' . mb_substr((string)$applyNote88, 0, 200);
        } else {
            $out['note'] = 'resolve cocok, pelunasan dilewati: ' . mb_substr((string)$applyNote88, 0, 200);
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
 * kandidat nominal ini; proforma tujuan tidak lagi
 * UNPAID/PENDING/EXPIRED/berkode (Audit54/Audit55).
 *
 * Sukses: baris menjadi matched ke proforma pilihan, daftar kandidat
 * lengkap + bukti + operator tertulis di apply_note, kolom audit
 * re-match terstempel, lalu pelunasan lewat qris_apply_payment yang
 * sama. Kandidat lain TIDAK disentuh. Idempoten: panggilan kedua
 * ditolak oleh cek applied_at.
 */
function qris_force_match(mysqli $db, $logId, $oleh, $buktiRef, $proformaId, $provider = '', $paidAt = '') {
    // Audit88: satu otoritas release eksklusif + tuple;
    // tanpa config/non-eksekutor ditolak nol kredit.
    require_once __DIR__ . '/release_authority.php';
    if (!paylist_release_authority_active()) {
        [$pv88, $ek88, $err88] = qris_release_validate_input($oleh, trim((string)$buktiRef), $provider, $paidAt);
        if ($err88 !== null) return ['ok' => false, 'log_id' => (int)$logId, 'mode' => 'forcematch', 'applied' => false, 'note' => $err88];
        return paylist_release_authority_run($db, [
            'actor' => mb_substr(trim((string)$oleh), 0, 64),
            'evidence' => trim((string)$buktiRef), 'provider' => $pv88,
            'paid_at' => trim((string)$paidAt), 'log_id' => (int)$logId,
            'payment_id' => (int)$proformaId, 'action' => 'forcematch',
        ], function ($destConn) use ($logId, $oleh, $buktiRef, $proformaId, $pv88, $paidAt) {
            return qris_force_match($destConn, $logId, $oleh, $buktiRef, $proformaId, $pv88, $paidAt);
        });
    }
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
    $ntLepas = '';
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

        // Audit80: baris pencairan dana tidak pernah dilepas ke pelunasan.
        if (qris_log_is_disbursement($db, $logId)) {
            $db->rollback();
            $out['after'] = $log['match_status'];
            $out['note'] = 'notifikasi pencairan dana (non-pembayaran) — force-match ditolak (audit80)';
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
        if (!in_array($prof['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true) || $prof['kode_unik'] === null) {
            $db->rollback();
            $out['note'] = 'proforma tujuan berstatus ' . $prof['status'] . ($prof['kode_unik'] === null ? ' dan belum berkode unik' : '') . ' — force-match ditolak';
            return $out;
        }
        // Audit35-x4c: bila baris ini sedang ditahan sebagai dugaan
        // repost notif-time, force-match adalah SATU-SATUNYA jalan lepas
        // — dan hanya sebagai tindakan operator terverifikasi (bukti
        // wajib di atas) dengan jejak eksplisit di catatan audit.
        // Bukan jalan pintas diam-diam: tanpa jejak ini operator
        // berikutnya tidak tahu pelepasan itu menimpa dugaan repost.
        $ntLepas = '';
        $frow = null;
        $fs = $db->prepare("SELECT id, amount, raw_title, raw_text, notif_time, received_at, receipt_ref FROM qris_notif_log WHERE id = ?");
        $fs->bind_param('i', $logId);
        $fs->execute();
        $frow = $fs->get_result()->fetch_assoc();
        $fs->close();
        if ($frow && ($frow['receipt_ref'] ?? null) === null && ($frow['notif_time'] ?? '') !== '') {
            $ntW = qris_notiftime_repost_source($db, $frow);
            if ($ntW !== null) {
                $ntLepas = '; lepas-tahan-notif-time: diduga repost log #' . $ntW . ' (notif_time sama) — dilepas manual operator dengan bukti';
            }
        }
        // D20: bila baris ini ditahan klaim durable (sidik sama dengan
        // pembayaran lama yang sudah diterapkan; notif_time berbeda atau
        // kosong — penjaga x4c di atas tidak menangkapnya), force-match
        // tetap SATU-SATUNYA jalan lepas, dengan jejak eksplisit yang
        // sama. Tanpa jejak ini pelepasan atas dugaan D20 tidak terlacak.
        if ($frow && ($frow['receipt_ref'] ?? null) === null && $ntLepas === '') {
            $d20W = qris_durable_spent_source($db, $frow);
            if ($d20W !== null) {
                $ntLepas = '; lepas-tahan-d20: diduga pembayaran ganda log #' . $d20W . ' (sidik sama, di luar jendela 72 jam) — dilepas manual operator dengan bukti';
            }
        }
        // Audit38: pelepasan atas tahan ledger manual wajib berjejak.
        if ($frow && $ntLepas === '') {
            // Audit41: periksa juga kelas pelanggan+dasar kandidat
            // tujuan, bukan hanya nominal persis/harapan.
            try {
                $profW = null;
                foreach ($hits as $hW) if ((int)$hW['id'] === $proformaId) $profW = $hW;
                $mhW = $profW
                    ? qris_manual_ledger_hold($db, (int)$frow['amount'], (int)$profW['id_pelanggan'],
                        qris_base_from_proforma_row($profW),
                        str_replace('PRO-', 'INV-', (string)($profW['idtrx'] ?? '')))
                    : qris_manual_ledger_hold($db, (int)$frow['amount']);
            } catch (Throwable $e) { $mhW = null; }
            if ($mhW !== null) {
                $ntLepas = '; lepas-tahan-manual-ledger: cocok ledger manual ' . $mhW['idtrx'] . ' (' . $mhW['match_kind'] . ') — dilepas manual operator dengan bukti';
            }
        }
        // Audit37: pelepasan atas klaim spent durable (judul/teks
        // berubah, referensi muncul/hilang, log pemenang terhapus)
        // juga wajib berjejak eksplisit.
        if ($frow && $ntLepas === '') {
            try {
                $scW = qris_spent_claim_lookup($db, qris_spent_account(), (int)$frow['amount']);
            } catch (Throwable $e) { $scW = null; }
            if ($scW && (int)$scW['log_id'] !== $logId) {
                $ntLepas = '; lepas-tahan-spent-claim: diduga pembayaran ganda log #' . (int)$scW['log_id'] . ' (klaim spent durable) — dilepas manual operator dengan bukti';
            }
        }
        $cid = (int)$prof['id_pelanggan'];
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
        paylist_release_authority_commit($db);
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
        // Audit37: bukti operator = dasar pelepasan klaim spent.
        [$applied88, $applyNote88] = qris_release_apply_with_reconcile($db, $logId, $proformaId, $oleh, $provider, qris_evidence_key($buktiFull, $provider), trim((string)$paidAt), (string)$cid);
        $out['applied'] = $applied88;
        if ($applied88 === true) {
            $out['note'] = 'force-match + dilunasi' . $ntLepas;
        } elseif ($applied88 === null) {
            $out['commit_status'] = 'UNKNOWN';
            $out['authority_decision'] = 'UNKNOWN_COMMIT';
            $out['note'] = 'UNKNOWN commit force-match: ' . mb_substr((string)$applyNote88, 0, 200);
        } else {
            $out['note'] = 'force-match cocok, pelunasan dilewati: ' . mb_substr((string)$applyNote88, 0, 200);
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
//   - himpunan terpakai = SEMUA proforma UNPAID/PENDING/EXPIRED yang
//     sudah berkode (cakupan yang sama dengan kandidat matcher
//     C6+Audit54+Audit55; pemegang PENDING/EXPIRED tetap memegang
//     kodenya, tidak diterbitkan ulang);
//   - kandidat juga ditolak bila nominal akhirnya (rumus
//     qris_expected_nominal) sama dengan nominal tagihan
//     UNPAID/PENDING/EXPIRED lain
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
// Legacy fail-closed staging (10 Des 2026): deny-list total eligible kelas
// lawan lintas billing, di-seed manual ke tabel staging
// paylist_legacy_deny_total (staging TIDAK terhubung DB produksi; sinkronisasi
// produksi butuh keputusan owner terpisah). Kandidat yang totalnya ada di
// deny-list dilewati; bila semua kandidat terlarang/terpakai, alokasi null
// (fail-closed). Tabel tidak terbaca = exception -> wrapper null, bukan
// alokasi tanpa pemeriksaan.
// Kontrak freshness/version deny-list (Audit30, staging 11 Des 2026):
// tabel paylist_legacy_deny_meta baris id=1 adalah satu-satunya sumber
// kebenaran kesegaran snapshot deny-list. Alokator menolak (exception ->
// wrapper null, fail-closed) bila: meta tidak terbaca, baris meta hilang,
// version < 1, umur snapshot > 24 jam (86400 detik, dihitung per-DB dari
// TIMESTAMPDIFF agar konsisten dengan zona waktu sesi DB itu), synced_at
// di masa depan (umur negatif), atau jumlah baris deny-list tidak sama
// dengan meta.total_count (sinkronisasi parsial / baris deny berubah
// tanpa pembaruan meta). Perubahan deny-list WAJIB dalam satu transaksi
// bersama pembaruan meta (total_count + version + synced_at).
// Sinkronisasi berkelanjutan + TTL produksi diputuskan owner terpisah.
// Audit31 (staging 11 Des 2026) — TTL 24 jam BUKAN invarian keamanan:
// perubahan di DALAM jendela TTL tetap bisa bertabrakan, count tidak bisa
// mendeteksi swap sama-jumlah, dan version >= 1 tidak mencegah rollback
// ke snapshot lama. Karena itu kontrak ditambah tiga lapis:
//  (a) digest kanonik isi (SHA-256 atas total terurut naik, koma, tanpa
//      spasi) yang disimpan di meta.digest dan diverifikasi pembaca;
//  (b) generation monotonik berjangkar tabel append-only
//      paylist_legacy_deny_sync_log: setiap sync memakai generation =
//      MAX(log)+1 dan version = meta.version+1; pembaca menolak bila
//      meta.generation != MAX(log) atau baris log generasi itu tidak sama
//      persis dengan meta (version/digest/count) — snapshot lama yang
//      dipulihkan (deny + meta) tetap ditolak walau count/digest-nya
//      kembali sama dengan seed;
//  (c) tulis atomik konsisten: satu-satunya jalur tulis sah adalah
//      qris_legacy_deny_sync() di bawah, yang menahan GET_LOCK alokator
//      yang sama selama satu transaksi (deny + meta + baris log) —
//      alokator/guard tidak pernah membaca himpunan separuh tertulis.
//      yang dibandingkan adalah keadaan terbaru, bukan snapshot
//      pemanggil sebelum lock. Bila generasi bergerak, sync GAGAL
//      tanpa menulis apa pun (return di dalam try -> finally
//      rollback + lepas lock); pemanggil wajib baca ulang + coba lagi.
//  (e) epoch sumber (Audit33, 11 Des 2026): generasi adalah urutan
//      LOKAL, jadi replay snapshot sumber yang basi tetap melahirkan
//      generasi lokal baru yang tampak segar. Karena itu setiap sync
//      membawa $sourceEpoch (urutan/stempel snapshot SUMBER, monotonik);
//      sync dari sumber yang epoch-nya LEBIH LAMA dari yang tersimpan
//      ditolak tanpa tulis walau generasi lokal segar; epoch sama
//      (sinkron ulang snapshot yang sama) atau lebih baru diterima.
//      Meta + log menyimpan source_epoch; pembaca menolak snapshot
//      tanpa epoch (migrasi belum jalan) dan log yang epoch-nya tidak
//      sama dengan meta.
//  (f) tombstone total pensiun (Audit33): total yang dipensiunkan guard
//      reaktivasi late QR dicatat di paylist_legacy_tombstone_total
//      (total eksak + mod + asal + waktu). Matcher TIDAK mencocokkan
//      total bertombstone ke invoice baru; alokator TIDAK mengalokasikan
//      total bertombstone. Tabel append-only menurut konvensi; baca
//      gagal = fail-closed.
// Residual yang diakui: edit DB manual di luar fungsi ini (termasuk
// penghapusan baris log) tetap di luar jangkauan mekanisme ini; log
// adalah append-only menurut konvensi — tidak ada jalur kode DELETE/
// UPDATE ke tabel itu.
// Tombstone total pensiun (Audit33, staging 11 Des 2026): total yang
// dipensiunkan guard reaktivasi late QR. Dibaca sebagai himpunan
// total=>true; tabel hilang/rusak = exception (fail-closed) agar tidak
// ada pencocokan/alokasi tanpa pemeriksaan tombstone.
function qris_tombstone_totals(mysqli $db) {
    $res = $db->query("SELECT total FROM paylist_legacy_tombstone_total");
    if ($res === false) { throw new RuntimeException('tombstone total tidak terbaca'); }
    $tomb = [];
    while ($r = $res->fetch_assoc()) { $tomb[(int)$r['total']] = true; }
    $res->free();
    return $tomb;
}

// Tulis tombstone untuk satu total pensiun. Dipanggil DI DALAM transaksi
// + GET_LOCK pemanggil (guard reaktivasi); gagal = exception = rollback
// pemanggil. Idempoten: pensiun ulang total yang sama mempertahankan
// waktu pensiun pertama (ON DUPLICATE KEY UPDATE retired_at = retired_at).
function qris_tombstone_retire(mysqli $db, $total, $origin, $note) {
    $total = (int)$total;
    if ($total <= 0) { throw new RuntimeException('tombstone total tidak valid'); }
    $mod = $total % 1000;
    $ins = $db->prepare("INSERT INTO paylist_legacy_tombstone_total (total, `mod`, origin, retired_at, note) VALUES (?, ?, ?, NOW(), ?) ON DUPLICATE KEY UPDATE retired_at = retired_at");
    if ($ins === false) { throw new RuntimeException('tombstone prepare gagal'); }
    $ins->bind_param('iiss', $total, $mod, $origin, $note);
    if (!$ins->execute()) { throw new RuntimeException('tombstone tulis gagal'); }
    $ins->close();
}

// Digest kanonik deny-list (Audit31): SHA-256 atas total terurut naik,
// digabung koma tanpa spasi. Himpunan kosong -> sha256('') (terdefinisi).
// Isi sama -> digest sama apa pun urutan baca; isi berbeda (termasuk
// swap sama-jumlah) -> digest berbeda.
function qris_legacy_deny_digest(array $totals) {
    $t = array_map('intval', $totals);
    sort($t, SORT_NUMERIC);
    return hash('sha256', implode(',', array_map('strval', $t)));
}

// Sinkronisasi deny-list (Audit31, staging): SATU-SATUNYA jalur tulis
// deny-list + meta yang sah. Menahan GET_LOCK alokator yang sama selama
// transaksi, jadi alokator/guard tidak pernah membaca himpunan separuh
// tertulis: pembaca melihat seluruh himpunan lama ATAU seluruh himpunan
// baru. Generation dan version HANYA naik (generation = MAX(log)+1,
// version = meta.version+1); penulisan dengan generation <= MAX(log)
// ditolak sebelum ada tulis (UNIQUE uq_generation menjadi jaring kedua).
// Perubahan deny + meta + baris log terjadi dalam satu transaksi: gagal
// di tengah = rollback penuh, keadaan lama utuh.
// Kembalikan ['ok'=>bool,'generation'=>?int,'version'=>?int,
// 'digest'=>?string,'error'=>?string,'expected_generation'=>?int,
// 'current_generation'=>?int]. $source/$note dicatat di meta+log.
// Fix3: $expectedGeneration WAJIB (null = ditolak fail-closed);
// bila generasi sudah bergerak sejak pemanggil membaca, sync
// mengembalikan ok=false + error 'generation berubah' TANPA menulis.
// Audit33: $sourceEpoch JUGA WAJIB (null = ditolak fail-closed); epoch
// sumber yang lebih lama dari yang tersimpan ditolak TANPA menulis
// walau generasi lokal segar.
function qris_legacy_deny_sync(mysqli $db, array $newTotals, $source, $note, $expectedGeneration = null, $sourceEpoch = null) {
    $res = ['ok' => false, 'generation' => null, 'version' => null, 'digest' => null, 'error' => null, 'expected_generation' => null, 'current_generation' => null, 'source_epoch' => null, 'current_source_epoch' => null];
    $clean = [];
    foreach ($newTotals as $t) {
        $t = (int)$t;
        if ($t <= 0) { $res['error'] = 'total deny tidak valid'; return $res; }
        $clean[$t] = true;
    }
    $totals = array_keys($clean);
    $digest = qris_legacy_deny_digest($totals);
    // Audit31 fix3 — optimistic concurrency: generasi yang diharapkan
    // pemanggil WAJIB diisi (dibaca bersama himpunan yang dibawa).
    // Tanpa ini sync tidak bisa tahu himpunannya sudah basi.
    if ($expectedGeneration === null) { $res['error'] = 'expected generation wajib diisi'; return $res; }
    $expectedGeneration = (int)$expectedGeneration;
    $res['expected_generation'] = $expectedGeneration;
    // Audit33 — epoch sumber WAJIB diisi (dibaca bersama himpunan yang
    // dibawa). Tanpa ini sync tidak bisa tahu snapshot sumbernya basi.
    if ($sourceEpoch === null) { $res['error'] = 'source epoch wajib diisi'; return $res; }
    $sourceEpoch = (int)$sourceEpoch;
    $res['source_epoch'] = $sourceEpoch;
    if ($sourceEpoch < 1) { $res['error'] = 'source epoch tidak valid'; return $res; }
    $tx = $db->query("SELECT @@in_transaction AS it");
    $txRow = $tx ? $tx->fetch_assoc() : null;
    if ($txRow && (int)$txRow['it'] === 1) { $res['error'] = 'transaksi luar aktif'; return $res; }
    $lockRes = $db->query("SELECT GET_LOCK('paylist_kode_unik_v2new', 10) AS l");
    $lockRow = $lockRes ? $lockRes->fetch_assoc() : null;
    if (!$lockRow || (int)$lockRow['l'] !== 1) { $res['error'] = 'GET_LOCK tidak didapat'; return $res; }
    $acquired = true;
    $ownTx = false;
    try {
        $db->begin_transaction();
        $ownTx = true;
        $nowRow = $db->query("SELECT NOW() AS n")->fetch_assoc();
        $now = $nowRow['n'];
        $metaRes = $db->query("SELECT version, generation, source_epoch FROM paylist_legacy_deny_meta WHERE id = 1 FOR UPDATE");
        if ($metaRes === false) { throw new RuntimeException('deny-list meta tidak terbaca'); }
        $m = $metaRes->fetch_assoc();
        $metaRes->free();
        if (!$m) { throw new RuntimeException('deny-list meta hilang'); }
        // Audit31 fix3 — baca-ulang DI DALAM lock: generasi + isi
        // deny-list dibaca ulang sesudah FOR UPDATE atas meta, jadi
        // yang dibandingkan adalah keadaan terbaru, bukan snapshot
        // pemanggil sebelum lock. Bila generasi bergerak, sync GAGAL
        // tanpa menulis apa pun (return di dalam try -> finally
        // rollback + lepas lock); pemanggil wajib baca ulang + coba lagi.
        $curRes = $db->query("SELECT total FROM paylist_legacy_deny_total ORDER BY total ASC");
        if ($curRes === false) { throw new RuntimeException('deny-list tidak terbaca ulang'); }
        $currentTotals = [];
        while ($cr = $curRes->fetch_assoc()) { $currentTotals[] = (int)$cr['total']; }
        $curRes->free();
        $currentGen = (int)$m['generation'];
        $res['current_generation'] = $currentGen;
        if ($expectedGeneration !== $currentGen) {
            $res['error'] = 'generation berubah (harap ' . $expectedGeneration . ', saat ini ' . $currentGen . ') — baca ulang deny-list lalu coba lagi';
            $res['current_count'] = count($currentTotals);
            return $res;
        }
        // Audit33 — epoch sumber DI DALAM lock: tolak snapshot sumber
        // yang lebih lama dari yang tersimpan, TANPA menulis apa pun
        // (return di dalam try -> finally rollback + lepas lock).
        // Epoch tersimpan < 1 / NULL = migrasi Audit33 belum jalan.
        $currentEpoch = ($m['source_epoch'] === null) ? null : (int)$m['source_epoch'];
        $res['current_source_epoch'] = $currentEpoch;
        if ($currentEpoch === null || $currentEpoch < 1) {
            $res['error'] = 'source epoch tersimpan belum diinisialisasi — migrasi Audit33 belum jalan';
            return $res;
        }
        if ($sourceEpoch < $currentEpoch) {
            $res['error'] = 'source epoch lebih lama (sumber ' . $sourceEpoch . ', tersimpan ' . $currentEpoch . ') — snapshot basi ditolak tanpa tulis';
            $res['current_count'] = count($currentTotals);
            return $res;
        }
        $maxRes = $db->query("SELECT MAX(generation) AS mx FROM paylist_legacy_deny_sync_log");
        if ($maxRes === false) { throw new RuntimeException('deny-list log tidak terbaca'); }
        $maxRow = $maxRes->fetch_assoc();
        $maxRes->free();
        $newGen = ($maxRow['mx'] === null) ? 1 : ((int)$maxRow['mx'] + 1);
        $newVer = (int)$m['version'] + 1;
        if ($db->query("DELETE FROM paylist_legacy_deny_total") === false) { throw new RuntimeException('deny-list hapus gagal'); }
        $denyNote = 'sync-a31-gen' . $newGen;
        $ins = $db->prepare("INSERT INTO paylist_legacy_deny_total (total, note) VALUES (?, ?)");
        foreach ($totals as $t) {
            $ins->bind_param('is', $t, $denyNote);
            if (!$ins->execute()) { throw new RuntimeException('deny-list tulis gagal'); }
        }
        $ins->close();
        $tc = count($totals);
        $upd = $db->prepare("UPDATE paylist_legacy_deny_meta SET version = ?, generation = ?, digest = ?, total_count = ?, synced_at = ?, source = ?, note = ?, source_epoch = ? WHERE id = 1");
        $upd->bind_param('iisisssi', $newVer, $newGen, $digest, $tc, $now, $source, $note, $sourceEpoch);
        if (!$upd->execute() || $upd->affected_rows !== 1) { throw new RuntimeException('deny-list meta tulis gagal'); }
        $upd->close();
        $log = $db->prepare("INSERT INTO paylist_legacy_deny_sync_log (generation, version, digest, total_count, synced_at, source, note, source_epoch) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $log->bind_param('iisisssi', $newGen, $newVer, $digest, $tc, $now, $source, $note, $sourceEpoch);
        if (!$log->execute()) { throw new RuntimeException('deny-list log tulis gagal'); }
        $log->close();
        $db->commit();
        $ownTx = false;
        $res['ok'] = true; $res['generation'] = $newGen; $res['version'] = $newVer; $res['digest'] = $digest;
        return $res;
    } catch (Throwable $e) {
        error_log('Deny-list sync GAGAL: ' . get_class($e) . ' code=' . (int)$e->getCode());
        $res['error'] = 'sync deny-list gagal';
        return $res;
    } finally {
        if ($ownTx) { try { $db->rollback(); } catch (Throwable $ignored) {} }
        if ($acquired) { try { $db->query("SELECT RELEASE_LOCK('paylist_kode_unik_v2new')"); } catch (Throwable $ignored) {} }
    }
}

function qris_legacy_deny_totals(mysqli $db) {
    $meta = $db->query("SELECT version, generation, digest, total_count, source_epoch, (UNIX_TIMESTAMP() - source_epoch) AS age_s FROM paylist_legacy_deny_meta WHERE id = 1");
    if ($meta === false) {
        throw new RuntimeException('deny-list meta tidak terbaca');
    }
    $m = $meta->fetch_assoc();
    $meta->free();
    if (!$m) {
        throw new RuntimeException('deny-list meta hilang');
    }
    if ((int)$m['version'] < 1) {
        throw new RuntimeException('deny-list meta versi tidak valid');
    }
    if ((int)$m['generation'] < 1) {
        throw new RuntimeException('deny-list generation tidak valid');
    }
    // Audit33 — epoch sumber: snapshot tanpa epoch (migrasi belum jalan
    // / meta rusak) ditolak fail-closed; alokator mengembalikan null.
    if ($m['source_epoch'] === null || (int)$m['source_epoch'] < 1) {
        throw new RuntimeException('deny-list source epoch hilang');
    }
    $age = $m['age_s'] === null ? null : (int)$m['age_s'];
    if ($age === null || $age < -300 || $age > 86400) { // Audit72: umur SUMBER, pasang hanya sesudah bootstrap segar terverifikasi (reader-gate)
        throw new RuntimeException('deny-list snapshot basi');
    }
    $res = $db->query("SELECT total FROM paylist_legacy_deny_total");
    if ($res === false) {
        throw new RuntimeException('deny-list legacy tidak terbaca');
    }
    $deny = [];
    while ($r = $res->fetch_assoc()) { $deny[(int)$r['total']] = true; }
    $res->free();
    if (count($deny) !== (int)$m['total_count']) {
        throw new RuntimeException('deny-list jumlah tidak cocok meta');
    }
    // Audit31: digest kanonik isi — swap sama-jumlah (count + version
    // tidak berubah) tetap terdeteksi karena digest isi berbeda.
    $computed = qris_legacy_deny_digest(array_keys($deny));
    if (!hash_equals($computed, (string)$m['digest'])) {
        throw new RuntimeException('deny-list digest tidak cocok meta');
    }
    // Audit31: generation monotonik berjangkar log append-only — meta
    // yang dipulihkan ke snapshot lama (generation lebih kecil) ditolak
    // karena MAX(log) sudah lebih besar; baris log generasi itu harus
    // sama persis dengan meta (version/digest/count).
    $logRes = $db->query("SELECT generation, version, digest, total_count, source_epoch FROM paylist_legacy_deny_sync_log WHERE generation = " . (int)$m['generation']);
    if ($logRes === false) {
        throw new RuntimeException('deny-list log sinkronisasi tidak terbaca');
    }
    $logRow = $logRes->fetch_assoc();
    $logRes->free();
    if (!$logRow) {
        throw new RuntimeException('deny-list generation tidak ada di log');
    }
    if ((int)$logRow['version'] !== (int)$m['version'] || (int)$logRow['total_count'] !== (int)$m['total_count'] || !hash_equals((string)$logRow['digest'], (string)$m['digest']) || (int)$logRow['source_epoch'] !== (int)$m['source_epoch']) {
        throw new RuntimeException('deny-list log generasi tidak cocok meta');
    }
    $maxRes = $db->query("SELECT MAX(generation) AS mx FROM paylist_legacy_deny_sync_log");
    if ($maxRes === false) {
        throw new RuntimeException('deny-list log sinkronisasi tidak terbaca');
    }
    $maxRow = $maxRes->fetch_assoc();
    $maxRes->free();
    if ($maxRow['mx'] === null || (int)$maxRow['mx'] !== (int)$m['generation']) {
        throw new RuntimeException('deny-list generation bukan yang terbaru');
    }
    return $deny;
}


function qris_alokasi_kode_unik_inner(mysqli $db, $proformaId, &$acquired, &$ownTx) {
    $proformaId = (int)$proformaId;
    $out = ['kode' => null, 'lahir' => false, 'regenerasi' => false, 'kode_lama' => null];

    // Audit27/29 staging: GET_LOCK dulu, lalu transaksi milik alokator.
    // Snapshot REPEATABLE READ transaksi ini lahir pada SELECT pertama
    // sesudah lock, jadi himpunan terpakai tidak basi oleh snapshot caller.
    // Wrapper menolak panggilan dalam transaksi luar sesi yang sama dan
    // hanya melepas lock yang benar-benar diperoleh panggilan ini
    // ($acquired); commit di bawah selalu mendahului release di finally.
    $lockRes = $db->query("SELECT GET_LOCK('paylist_kode_unik_v2new', 10) AS l"); $lockRow = $lockRes ? $lockRes->fetch_assoc() : null; $gotLock = $lockRow && (int)$lockRow['l'] === 1;
    if (!$gotLock) { error_log('Alokasi kode unik GAGAL: GET_LOCK tidak didapat — proforma ' . $proformaId . ' tanpa kode unik'); return $out; }
    $acquired = true;
    $db->begin_transaction();
    $ownTx = true;

    $sel = $db->prepare("SELECT id, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit, expired_at, code_retired_at, router, merchant_id_snapshot FROM proforma WHERE id = ?");
    $sel->bind_param('i', $proformaId);
    $sel->execute();
    $prof = $sel->get_result()->fetch_assoc();
    $sel->close();
    if (!$prof) {
        $db->commit(); $ownTx = false;
        return $out;
    }
    $kodeTersimpan = ($prof['kode_unik'] === null) ? 0 : (int)$prof['kode_unik'];
    if ($prof['status'] === 'PAID') {
        // Sudah lunas: kode historis tidak disentuh dan tidak dialokasi.
        $out['kode'] = $kodeTersimpan > 0 ? $kodeTersimpan : null;
        $db->commit(); $ownTx = false;
        return $out;
    }
    // Audit56 D36: proforma EXPIRED di luar retensi/retired/tidak
    // terbukti tidak diterbitkan QR/kode aktif lagi (kode historis
    // tetap tersimpan di baris, tidak dihapus, tidak dialokasi ulang
    // ke baris ini).
    if ($prof['status'] === 'EXPIRED' && !qris_d36_row_eligible($db, $prof)) {
        $out['kode'] = null;
        $db->commit(); $ownTx = false;
        return $out;
    }

    if ($kodeTersimpan > 0) {
        // Legacy duplikat: ada pemegang UNPAID/PENDING/EXPIRED lain yang LEBIH TUA?
        // Audit56 D36: pemegang tua EXPIRED retired/batas terlampaui
        // tidak lagi memegang kode; data tidak terbukti tetap held.
        $dup = $db->prepare("SELECT id, status, kode_unik, expired_at, code_retired_at, router, merchant_id_snapshot FROM proforma WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik = ? AND id <> ? AND (tanggal_terbit < ? OR (tanggal_terbit = ? AND id < ?))");
        $dup->bind_param('iissi', $kodeTersimpan, $proformaId, $prof['tanggal_terbit'], $prof['tanggal_terbit'], $proformaId);
        $dup->execute();
        $adaPemegangTua = false;
        $dupRes = $dup->get_result();
        while ($dupRow = $dupRes->fetch_assoc()) {
            if (qris_d36_row_held($db, $dupRow)) { $adaPemegangTua = true; break; }
        }
        $dup->close();
        if (!$adaPemegangTua) {
            qris_d36_snapshot_merchant($db, $proformaId, 'observed-allocation');
            // Audit57: first-observed generasi alokasi tersimpan.
            qris_a57_observe_generation($db, $proformaId, $kodeTersimpan,
                qris_expected_nominal(qris_base_from_proforma_row($prof), $kodeTersimpan));
            $out['kode'] = $kodeTersimpan;
            $db->commit(); $ownTx = false;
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
            $db->commit(); $ownTx = false;
            return $out;
        }
        // Audit57: generasi lama dilepas tercatat append-only.
        qris_a57_record_generation($db, $proformaId, $kodeTersimpan,
            qris_expected_nominal(qris_base_from_proforma_row($prof), $kodeTersimpan), 'release');
        $out['regenerasi'] = true;
        $out['kode_lama'] = $kodeTersimpan;
        error_log('Kode unik regenerasi: proforma ' . $proformaId . ' melepas kode ' . $kodeTersimpan . ' (duplikat dengan proforma UNPAID/PENDING/EXPIRED yang terbit lebih dulu)');
        $prof['kode_unik'] = null;
    }

    // Alokasi: kandidat terkecil 200-999 (rentang v2New, keputusan owner 9 Des 2026; warganet 059-199) di luar himpunan kode terpakai
    // dan himpunan nominal terpakai (satu snapshot konsisten per
    // percobaan, pola birth-fix).
    $dasarInt = (int)ceil(qris_base_from_proforma_row($prof));
    $feeInt = (int)ceil($dasarInt * 0.007);
    for ($percobaan = 0; $percobaan < 5; $percobaan++) {
        $terpakai = [];
        $nominalTerpakai = [];
        // Audit56 D36: EXPIRED terpegang hanya selama eligible atau
        // data tidak terbukti (held fail-closed).
        $qUsed = $db->query("SELECT id, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, expired_at, code_retired_at, router, merchant_id_snapshot FROM proforma WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL");
        if ($qUsed) {
            while ($rUsed = $qUsed->fetch_assoc()) {
                if (!qris_d36_row_held($db, $rUsed)) continue;
                $terpakai[(int)$rUsed['kode_unik']] = true;
                $nominalTerpakai[qris_expected_nominal(qris_base_from_proforma_row($rUsed), (int)$rUsed['kode_unik'])] = true;
            }
            $qUsed->free();
        }
        $denyTotals = qris_legacy_deny_totals($db);
        // Audit33 — tombstone: total pensiun tidak boleh diterbitkan lagi.
        // Baca gagal = exception -> wrapper null (fail-closed).
        $tombTotals = qris_tombstone_totals($db);
        $calon = 0;
        // Rentang v2New 200-999; kode lama < 200 yang sudah
        // tersimpan TIDAK diubah oleh alokasi ini.
        for ($k = 1; $k <= 999; $k++) {
            $modTotal = ($dasarInt + $feeInt + $k) % 1000;
            if ($modTotal >= 200 && !isset($terpakai[$k]) && !isset($nominalTerpakai[$dasarInt + $feeInt + $k]) && !isset($denyTotals[$dasarInt + $feeInt + $k]) && !isset($tombTotals[$dasarInt + $feeInt + $k])) {
                $calon = $k;
                break;
            }
        }
        if ($calon === 0) {
            // Gagal eksplisit dan tercatat: proforma tetap terbit
            // tanpa kode unik (tidak menggagalkan penerbitan).
            error_log('Alokasi kode unik GAGAL: himpunan penuh (seluruh kode terpegang) — proforma ' . $proformaId . ' tanpa kode unik');
            $db->commit(); $ownTx = false;
            return $out;
        }
        if (qris_d36_snapshot_merchant($db, $proformaId, 'allocation') === null) { break; }
        $updKode = $db->prepare("UPDATE proforma SET kode_unik = ? WHERE id = ? AND kode_unik IS NULL");
        $updKode->bind_param('ii', $calon, $proformaId);
        $updKode->execute();
        $klaim = $updKode->affected_rows;
        $updKode->close();
        if ($klaim > 0) {
            // Audit57: generasi alokasi lahir dalam transaksi yang sama.
            qris_a57_record_generation($db, $proformaId, $calon,
                qris_expected_nominal(qris_base_from_proforma_row($prof), $calon), 'alloc');
            $out['kode'] = $calon;
            $out['lahir'] = true;
            // Commit SEBELUM release: finally wrapper melepas lock sesudah ini.
            $db->commit(); $ownTx = false;
            return $out;
        }
        // Kalah klaim dari request lain: baca ulang nilai tersimpan.
        $cekKode = $db->prepare("SELECT kode_unik FROM proforma WHERE id = ?");
        $cekKode->bind_param('i', $proformaId);
        $cekKode->execute();
        $rowKode = $cekKode->get_result()->fetch_assoc();
        $cekKode->close();
        if ($rowKode && !empty($rowKode['kode_unik'])) {
            qris_a57_observe_generation($db, $proformaId, (int)$rowKode['kode_unik'],
                qris_expected_nominal(qris_base_from_proforma_row($prof), (int)$rowKode['kode_unik']));
            $out['kode'] = (int)$rowKode['kode_unik'];
            $db->commit(); $ownTx = false;
            return $out;
        }
        // Masih NULL (mis. baru dilepas aktor lain) — coba lagi.
    }
    $db->commit(); $ownTx = false;
    return $out;
}

// Penanganan exception alokator (staging, 10 Des 2026): fail-closed.
// Audit27/29: kepemilikan ketat — rollback hanya transaksi milik alokator
// ($ownTx) dan RELEASE_LOCK hanya bila panggilan ini memperoleh lock
// ($acquired), keduanya di finally sesudah commit inner. Exception sebelum
// GET_LOCK berhasil tidak melepas lock caller; reentrant (caller sudah
// memegang lock sesi sama) release sekali mengembalikan hitungan caller.
// Transaksi luar aktif pada sesi fisik yang sama ditolak fail-closed:
// snapshot REPEATABLE READ caller bisa basi dan UPDATE alokasi tidak bisa
// di-commit sebelum release tanpa men-commit pekerjaan caller. Exception
// dicatat tanpa pesan/secret (kelas + kode saja); bila koneksi mati, lock
// lepas sendiri di server. Kode ter-commit sebelum exception tetap utuh.
function qris_alokasi_kode_unik(mysqli $db, $proformaId) {
    $db->query("SET @paylist_writer_version = 2"); // Audit57 fenced rollback: writer generasi 2 (klaim/tombstone-aware)
    $acquired = false;
    $ownTx = false;
    try {
        $txRes = $db->query("SELECT @@in_transaction AS it");
        $txRow = $txRes ? $txRes->fetch_assoc() : null;
        if ($txRow && (int)$txRow['it'] === 1) {
            error_log('Alokasi kode unik DITOLAK: transaksi luar aktif pada sesi yang sama — proforma ' . (int)$proformaId . ' tanpa kode unik');
            return ['kode' => null, 'lahir' => false, 'regenerasi' => false, 'kode_lama' => null];
        }
        // Audit56 D36: sweep pensiun sebelum lock/transaksi alokator
        // (transaksi per baris sendiri; tombstone ter-commit sebelum
        // kode bebas, kegagalan alokasi tidak me-rollback pensiun).
        qris_d36_retire_sweep($db);
        return qris_alokasi_kode_unik_inner($db, $proformaId, $acquired, $ownTx);
    } catch (Throwable $e) {
        error_log('Alokasi kode unik GAGAL exception: proforma ' . (int)$proformaId . ' ' . get_class($e) . ' code=' . (int)$e->getCode());
        return ['kode' => null, 'lahir' => false, 'regenerasi' => false, 'kode_lama' => null];
    } finally {
        if ($ownTx) {
            try { $db->rollback(); } catch (Throwable $ignored) {}
        }
        if ($acquired) {
            try { $db->query("SELECT RELEASE_LOCK('paylist_kode_unik_v2new')"); } catch (Throwable $ignored) {}
        }
    }
}

// ===== Audit88 graft mesin release tuple/manual (port
// paylist_match audit84-87, dialek qris) =====
function qris_release_provider_norm($provider) {
    return strtolower(trim((string)$provider));
}
function qris_release_paid_at_ok($paidAt) {
    $paidAt = trim((string)$paidAt);
    $tz = new DateTimeZone('Asia/Jakarta');
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $paidAt, $tz);
    if ($dt === false || $dt->format('Y-m-d H:i:s') !== $paidAt) return false;
    $ts = $dt->getTimestamp();
    $floor = (new DateTimeImmutable('2020-01-01 00:00:00', $tz))->getTimestamp();
    return $ts >= $floor && $ts <= time();
}
// Mengembalikan [providerNorm, evidenceKey, errorNote|null].
function qris_release_validate_input($oleh, $buktiRef, $provider, $paidAt) {
    $provider = qris_release_provider_norm($provider);
    if (trim((string)$oleh) === '') {
        return [$provider, '', 'aktor pelepasan wajib bernama — ditolak (audit83 B1/audit84 C3)'];
    }
    if (!qris_evidence_provider_ok($provider)) {
        return [$provider, '', 'provider bukti wajib dipilih eksplisit (shopeepay/gopay/lainnya) — ditolak (audit83 B1/audit84 C3)'];
    }
    $buktiRef = trim((string)$buktiRef);
    if ($buktiRef === '') {
        return [$provider, '', 'referensi bukti wajib diisi — ditolak (audit83 B1/audit84 C3)'];
    }
    if (qris_evidence_fragmented($buktiRef) !== null) {
        return [$provider, '', 'digit bukti terpencar — tulis ulang sebagai satu deretan utuh — ditolak (audit83 B1/audit84 C3)'];
    }
    $key = qris_evidence_key($buktiRef, $provider);
    if ($key === '' || strlen($key) < 6 || strlen($key) > 191) {
        return [$provider, '', qris_evidence_ambiguous($buktiRef)
            ? 'referensi bukti memuat lebih dari satu nomor panjang berbeda — ambigu — ditolak (audit83 B1/audit84 C3)'
            : 'referensi bukti tidak punya bentuk ternormalisasi valid (6-191 karakter) — ditolak (audit83 B1/audit84 C3)'];
    }
    if (!qris_release_paid_at_ok($paidAt)) {
        return [$provider, '', 'waktu bayar bukti (paid_at) wajib format Y-m-d H:i:s zona Asia/Jakarta dan tidak di masa depan — ditolak (audit84 C3)'];
    }
    return [$provider, $key, null];
}
function qris_release_tuple_canonical(array $t) {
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
function qris_release_tuple_hash(array $t) {
    return hash('sha256', json_encode(qris_release_tuple_canonical($t), JSON_UNESCAPED_SLASHES));
}
function qris_release_tuple_note_from(array $t) {
    $t = qris_release_tuple_canonical($t);
    $note = 'release84 ' . $t['action'] . ': paid_at=' . $t['paid_at']
        . '; provider=' . $t['provider']
        . '; payment=' . $t['payment_id']
        . '; amount=' . $t['amount']
        . '; target=' . mb_substr($t['target'], 0, 32)
        . '; aktor=' . mb_substr($t['actor'], 0, 32)
        . '; bukti_sha256=' . $t['evidence_sha256']
        . '; tuple_sha256=' . substr(qris_release_tuple_hash($t), 0, 32);
    return mb_substr($note, 0, 255);
}
function qris_release_tuple_note($action, $oleh, $provider, $evidenceKey, $paidAt, $paymentId, $amount, $targetId, $logId = 0, $candidates = [], $snapshotIds = []) {
    return qris_release_tuple_note_from([
        'log_id' => (int)$logId, 'payment_id' => (int)$paymentId,
        'target' => (string)$targetId, 'amount' => (int)$amount,
        'actor' => mb_substr(trim((string)$oleh), 0, 64),
        'provider' => (string)$provider, 'evidence_key' => (string)$evidenceKey,
        'paid_at' => trim((string)$paidAt), 'action' => (string)$action,
        'candidates' => (array)$candidates, 'ledger_snapshot_ids' => (array)$snapshotIds,
    ]);
}
function qris_release_tuple_operation_key($logId) {
    return hash('sha256', "paylist-release84\0" . qris_evidence_account() . "\0" . (int)$logId);
}
function qris_release_tuple_op_row(mysqli $db, $logId, $lock = false) {
    $key = qris_release_tuple_operation_key($logId);
    $sel = $db->prepare("SELECT account, operation_key_hash, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount FROM qris_release_operations WHERE operation_key_hash = ? LIMIT 1" . ($lock ? " FOR UPDATE" : ""));
    if ($sel === false) throw new RuntimeException('tuple release84: tabel operasi tidak dapat disiapkan — fail-closed');
    $sel->bind_param('s', $key);
    if (!$sel->execute()) { $sel->close(); throw new RuntimeException('tuple release84: baca operasi gagal — fail-closed'); }
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}
function qris_evidence_binding_row(mysqli $db, $evidenceKey) {
    $sel = $db->prepare("SELECT evidence_key, log_id, target_id, action, bound_by FROM qris_evidence_bindings WHERE evidence_key = ? LIMIT 1");
    if ($sel === false) throw new RuntimeException('ikatan bukti tidak dapat disiapkan — fail-closed');
    $k = (string)$evidenceKey;
    $sel->bind_param('s', $k);
    if (!$sel->execute()) { $sel->close(); throw new RuntimeException('baca ikatan bukti gagal — fail-closed'); }
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}
function qris_evidence_bindings_for_log(mysqli $db, $logId) {
    $sel = $db->prepare("SELECT evidence_key, log_id, target_id, action, bound_by FROM qris_evidence_bindings WHERE log_id = ? ORDER BY evidence_key");
    if ($sel === false) throw new RuntimeException('ikatan bukti log tidak dapat disiapkan — fail-closed');
    $lid = (int)$logId;
    $sel->bind_param('i', $lid);
    if (!$sel->execute()) { $sel->close(); throw new RuntimeException('baca ikatan bukti log gagal — fail-closed'); }
    $res = $sel->get_result(); $rows = [];
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    $sel->close();
    return $rows;
}
function qris_release_no_rebind_error(array $log, $paymentId, $target) {
    $mpf = $log['matched_id_proforma'] ?? null;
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
function qris_release_ledger_rows(mysqli $db, $amount, array $prof) {
    $base = (int)ceil(qris_base_from_proforma_row($prof));
    $pel = (string)($prof['id_pelanggan'] ?? '');
    $layanan = (string)($prof['layanan'] ?? '');
    $idtrx = str_replace('PRO-', 'INV-', (string)($prof['idtrx'] ?? ''));
    $targetId = (int)($prof['id'] ?? 0);
    $amountI = (int)$amount;
    $sql = "SELECT m.id_pembayaran, m.idtrx, m.id_pelanggan, m.layanan, m.tagihan, "
        . "m.tanggal_pembayaran, m.metode AS tipe_payment, "
        . "EXISTS(SELECT 1 FROM proforma p WHERE REPLACE(p.idtrx, 'PRO-', 'INV-') = m.idtrx AND p.id <> ? "
        . "AND p.status = 'PAID' AND CAST(p.id_pelanggan AS CHAR) = CAST(m.id_pelanggan AS CHAR)) AS other_paid "
        . "FROM pemasukan m WHERE CAST(m.id_pelanggan AS CHAR) = ? "
        . "AND (m.metode IS NULL OR m.metode <> 'QRIS') "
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
function qris_release_already_paid_evaluate(array $rows, $amount, array $prof, $snapshotIds = null) {
    $base = (int)ceil(qris_base_from_proforma_row($prof));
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
            if ((string)($row['idtrx'] ?? '') !== str_replace('PRO-', 'INV-', (string)($prof['idtrx'] ?? ''))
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
function qris_release_already_paid_snapshot(mysqli $db, $amount, array $prof) {
    $rows = qris_release_ledger_rows($db, $amount, $prof);
    $ids = [];
    foreach ($rows as $r) $ids[] = (int)$r['id_pembayaran'];
    sort($ids);
    return [qris_release_already_paid_evaluate($rows, $amount, $prof, null), $ids, $rows];
}
function qris_release_already_paid_hold(mysqli $db, $amount, array $prof) {
    [$hold] = qris_release_already_paid_snapshot($db, $amount, $prof);
    return $hold;
}
function qris_release_already_paid_recheck(mysqli $db, $amount, array $prof, array $tuple) {
    $rows = qris_release_ledger_rows($db, $amount, $prof);
    return qris_release_already_paid_evaluate($rows, $amount, $prof, $tuple['ledger_snapshot_ids'] ?? []);
}
function qris_release_already_paid_note(array $hold) {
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
function qris_release_tuple_validate(mysqli $db, $logId, $presented = null, $phase = 'reserved', $lockOp = false) {
    $logId = (int)$logId;
    $fail = function ($msg) { return [false, $msg . ' — ditolak fail-closed, nol kredit kedua (audit84 C3)', null, null]; };
    try {
        $op = qris_release_tuple_op_row($db, $logId, $lockOp);
    } catch (Throwable $e) {
        return $fail('tuple pelepasan tidak terbaca (' . $e->getMessage() . ')');
    }
    if (!$op) return $fail('tuple pelepasan durabel tidak ada untuk log ini (legacy/rusak; rekonsiliasi eksplisit, bukan sukses implisit)');
    $doc = json_decode((string)($op['result_json'] ?? ''), true);
    if (!is_array($doc) || ($doc['kind'] ?? '') !== 'paylist-release84'
        || !is_array($doc['tuple'] ?? null)) {
        return $fail('dokumen tuple pelepasan rusak/tidak dikenal');
    }
    $tuple = qris_release_tuple_canonical($doc['tuple']);
    if (($doc['tuple_sha256'] ?? '') !== qris_release_tuple_hash($tuple)) {
        return $fail('hash tuple pelepasan tidak cocok (tuple berubah/rusak)');
    }
    if ($tuple['log_id'] !== $logId || $tuple['payment_id'] <= 0
        || $tuple['target'] === '' || $tuple['amount'] <= 0
        || $tuple['actor'] === '' || !qris_evidence_provider_ok($tuple['provider'])
        || strlen($tuple['evidence_key']) < 6 || strlen($tuple['evidence_key']) > 191
        || !qris_release_paid_at_ok($tuple['paid_at'])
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
    $account = qris_evidence_account();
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
        $rel = qris_manual_release_row($db, $logId);
        $bind = qris_evidence_binding_row($db, $tuple['evidence_key']);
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
    $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id, apply_note FROM qris_notif_log WHERE id = ? LIMIT 1");
    if ($sel === false) return $fail('baris log tuple tidak dapat disiapkan');
    $sel->bind_param('i', $logId);
    if (!$sel->execute()) { $sel->close(); return $fail('baris log tuple tidak terbaca'); }
    $log = $sel->get_result()->fetch_assoc(); $sel->close();
    if (!$log || (int)($log['amount'] ?? 0) !== $tuple['amount']
        || (string)$log['match_status'] !== 'matched'
        || (int)($log['matched_id_proforma'] ?? 0) !== $tuple['payment_id']
        || (string)($log['matched_id_pelanggan'] ?? '') !== $tuple['target']
        || (string)($log['apply_note'] ?? '') !== qris_release_tuple_note_from($tuple)) {
        return $fail('baris log tidak persis tuple (nominal/status/ikatan/catatan)');
    }
    if ($tuple['action'] === 'resolve' && empty($log['spent_of_log_id'])) {
        return $fail('tuple resolve atas baris tidak spent');
    }
    if ($tuple['action'] !== 'resolve' && !empty($log['spent_of_log_id'])) {
        return $fail('tuple non-resolve atas baris spent');
    }
    $sel = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit AS waktu FROM proforma WHERE id = ? LIMIT 1");
    if ($sel === false) return $fail('payment tuple tidak dapat disiapkan');
    $pid = $tuple['payment_id'];
    $sel->bind_param('i', $pid);
    if (!$sel->execute()) { $sel->close(); return $fail('payment tuple tidak terbaca'); }
    $pay = $sel->get_result()->fetch_assoc(); $sel->close();
    if (!$pay || (string)$pay['id_pelanggan'] !== $tuple['target']) {
        return $fail('identitas target tuple tidak persis payment');
    }
    if ($pay['kode_unik'] === null
        || qris_expected_nominal(qris_base_from_proforma_row($pay), (int)$pay['kode_unik']) !== $tuple['amount']) {
        return $fail('nominal tuple tidak persis nominal harapan payment');
    }
    $settlement = is_array($doc['settlement'] ?? null) ? $doc['settlement'] : null;
    // Audit89: idtrx tuple/ikatan = idtrx ledger INV-, sama dengan
    // dest_applied_ok otoritas release (bukan idtrx proforma PRO-).
    $ledgerIdtrx89 = str_replace('PRO-', 'INV-', (string)$pay['idtrx']);
    if ($phase === 'reserved') {
        if ((string)$op['state'] !== 'bound' || $settlement !== null
            || $rel['consumed_at'] !== null || $log['applied_at'] !== null
            || !in_array((string)$pay['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true)) {
            return $fail('keadaan reservasi tuple tidak persis (state/konsumsi/applied/status payment)');
        }
    } elseif ($phase === 'applying') {
        if ((string)$op['state'] !== 'bound' || $settlement !== null
            || $rel['consumed_at'] === null
            || (string)($rel['idtrx'] ?? '') !== $ledgerIdtrx89
            || $log['applied_at'] !== null
            || !in_array((string)$pay['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true)) {
            return $fail('keadaan apply tuple tidak persis (state/konsumsi/idtrx/applied/status payment)');
        }
    } elseif ($phase === 'applied') {
        if ((string)$op['state'] !== 'settled' || (int)($op['result_code'] ?? 0) !== 200
            || (string)($op['idtrx'] ?? '') !== $ledgerIdtrx89
            || !$settlement || (string)($settlement['idtrx'] ?? '') !== $ledgerIdtrx89
            || $rel['consumed_at'] === null
            || (string)($rel['idtrx'] ?? '') !== $ledgerIdtrx89
            || $log['applied_at'] === null || (string)$pay['status'] !== 'PAID') {
            return $fail('keadaan settlement tuple tidak persis (state/idtrx/konsumsi/applied/status payment)');
        }
        $isTopup = (string)$pay['layanan'] === 'TopUp-Saldo';
        $sql = $isTopup
            ? "SELECT COUNT(*) AS n FROM pemasukan_hotspot WHERE idtrx = ?"
            : "SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ? AND CAST(id_pelanggan AS CHAR) = ?";
        $pay['idtrx'] = str_replace('PRO-', 'INV-', (string)$pay['idtrx']);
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
// Audit102 paritas v2: validasi tuple duplikat/ACK TANPA SELECT
// ops/bindings/releases mentah (cermin audit101-A warganet).
// Bila koneksi dapat membaca qris_release_operations
// (operator/writer), validasi otoritatif lama
// qris_release_tuple_validate berlaku persis termasuk hash
// tuple penuh. Bila tidak (principal notify), validasi
// proyeksi view hash: field tuple non-bukti +
// evidence_sha256 + tuple_sha256 tersimpan disilangkan
// dengan catatan log persis, proforma, ledger tepat satu,
// ikatan bukti dan pelepasan via hash. Keterbatasan yang
// sama dengan WG (re-audit101 R1, belum tertutup di sini):
// hash tuple tidak dihitung ulang dari proyeksi
// (evidence_key/kandidat/snapshot tidak diekspos);
// mutasi hanya candidates/ledger_snapshot_ids dengan hash
// tersimpan utuh tidak terlihat proyeksi. Keadaan tak
// dikenal/view absen/DB gagal = fail-closed, bukan ack.
// Jalur reservasi/apply operator tidak memakai fungsi ini.
// =====================================================================
function qris_db_permission_denied_errno($errno) {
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
}
function qris_notify_tuple_validate(mysqli $db, $logId, $phase = 'reserved') {
    $logId = (int)$logId;
    [$opsState, $opsErrno] = qris_notify_ops_state($db);
    if ($opsState === 'readable') {
        return qris_release_tuple_validate($db, $logId, null, $phase);
    }
    $fail = function ($msg) { return [false, $msg . ' — ditolak fail-closed, nol kredit kedua (audit102 integrasi)', null, null]; };
    if ($opsState !== 'denied') {
        return $fail('ops mentah tidak terbaca bukan penolakan izin (errno ' . $opsErrno . ') — tanpa fallback view');
    }
    try {
        $key = qris_release_tuple_operation_key($logId);
        $sel = $db->prepare("SELECT operation_key_hash, account, actor, payment_id, id_pelanggan, state, result_code, idtrx, amount, tuple_kind, tuple_log_id, tuple_payment_id, tuple_target, tuple_amount, tuple_actor, tuple_provider, tuple_evidence_sha256, tuple_paid_at, tuple_action, tuple_sha256, settlement_idtrx, tuple_recomputed_sha256, settlement_type, settlement_idtrx_type, settlement_key_count FROM qris_notify_tuple_status WHERE operation_key_hash = ? LIMIT 1");
        if ($sel === false) return $fail('proyeksi tuple tidak dapat disiapkan');
        $sel->bind_param('s', $key);
        if (!$sel->execute()) { $sel->close(); return $fail('proyeksi tuple tidak terbaca'); }
        $op = $sel->get_result()->fetch_assoc(); $sel->close();
    } catch (Throwable $e) {
        return $fail('proyeksi tuple tidak terbaca (' . get_class($e) . ')');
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
        || !hash_equals($tupleSha, $tupleRecomputed)
        || !qris_release_paid_at_ok($tuple['paid_at'])
        || !in_array($tuple['action'], ['resolve', 'forcematch', 'manual-release', 'containment'], true)) {
        return $fail('field/hash kanonis penuh proyeksi tuple tidak lengkap/invalid/tidak cocok');
    }
    $account = qris_evidence_account();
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
        $sel = $db->prepare("SELECT evidence_sha256, log_id, target_id, action, bound_by FROM qris_notify_binding_status WHERE log_id = ?");
        if ($sel === false) return $fail('proyeksi ikatan bukti tidak dapat disiapkan');
        $sel->bind_param('i', $logId);
        if (!$sel->execute()) { $sel->close(); return $fail('proyeksi ikatan bukti tidak terbaca'); }
        $res = $sel->get_result(); $binds = [];
        while ($r = $res->fetch_assoc()) $binds[] = $r;
        $sel->close();
        $sel = $db->prepare("SELECT id, account, log_id, payment_id, evidence_sha256, bound_by, provider, amount, action, consumed_at, idtrx FROM qris_notify_release_status WHERE log_id = ? LIMIT 1");
        if ($sel === false) return $fail('proyeksi pelepasan tidak dapat disiapkan');
        $sel->bind_param('i', $logId);
        if (!$sel->execute()) { $sel->close(); return $fail('proyeksi pelepasan tidak terbaca'); }
        $rel = $sel->get_result()->fetch_assoc(); $sel->close();
    } catch (Throwable $e) {
        return $fail('proyeksi ikatan/pelepasan tidak terbaca (' . get_class($e) . ')');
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
        $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id, apply_note FROM qris_notif_log WHERE id = ? LIMIT 1");
        if ($sel === false) return $fail('baris log tuple tidak dapat disiapkan');
        $sel->bind_param('i', $logId);
        if (!$sel->execute()) { $sel->close(); return $fail('baris log tuple tidak terbaca'); }
        $log = $sel->get_result()->fetch_assoc(); $sel->close();
        $sel = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit AS waktu FROM proforma WHERE id = ? LIMIT 1");
        if ($sel === false) return $fail('proforma tuple tidak dapat disiapkan');
        $pid = $tuple['payment_id'];
        $sel->bind_param('i', $pid);
        if (!$sel->execute()) { $sel->close(); return $fail('proforma tuple tidak terbaca'); }
        $pay = $sel->get_result()->fetch_assoc(); $sel->close();
    } catch (Throwable $e) {
        return $fail('log/proforma tuple tidak terbaca (' . get_class($e) . ')');
    }
    if (!$log || (int)($log['amount'] ?? 0) !== $tuple['amount']
        || (string)$log['match_status'] !== 'matched'
        || (int)($log['matched_id_proforma'] ?? 0) !== $tuple['payment_id']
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
        return $fail('identitas target tuple tidak persis proforma');
    }
    if ($pay['kode_unik'] === null
        || qris_expected_nominal(qris_base_from_proforma_row($pay), (int)$pay['kode_unik']) !== $tuple['amount']) {
        return $fail('nominal tuple tidak persis nominal harapan proforma');
    }
    $ledgerIdtrx = str_replace('PRO-', 'INV-', (string)$pay['idtrx']);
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
            || (string)($op['idtrx'] ?? '') !== $ledgerIdtrx
            || $settlementType !== 'OBJECT'
            || $settlementIdtrxType !== 'STRING'
            || $settlementKeyCount !== 1
            || (string)($settlementIdtrx ?? '') !== $ledgerIdtrx
            || $rel['consumed_at'] === null
            || (string)($rel['idtrx'] ?? '') !== $ledgerIdtrx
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
            if ($isTopup) $sel->bind_param('s', $ledgerIdtrx);
            else $sel->bind_param('ss', $ledgerIdtrx, $tuple['target']);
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
function qris_release_tuple_create(mysqli $db, array $tuple) {
    $tuple = qris_release_tuple_canonical($tuple);
    $doc = ['kind' => 'paylist-release84', 'tuple' => $tuple,
        'tuple_sha256' => qris_release_tuple_hash($tuple), 'settlement' => null,
        'origin_hash' => (string)($GLOBALS['paylist_release_authority_origin_hash'] ?? '')];
    $json = json_encode($doc, JSON_UNESCAPED_SLASHES);
    $key = qris_release_tuple_operation_key($tuple['log_id']);
    $account = qris_evidence_account();
    $targetInt = preg_match('/^\d+$/', $tuple['target']) && (float)$tuple['target'] <= 2147483647
        ? (int)$tuple['target'] : 0;
    $ins = $db->prepare("INSERT INTO qris_release_operations (operation_key_hash, account, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount) VALUES (?, ?, ?, ?, ?, 'bound', NULL, ?, NULL, ?)");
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
        [$vOk, $vNote] = qris_release_tuple_validate($db, $tuple['log_id'], $tuple, 'reserved');
        return $vOk ? [true, ''] : [false, $vNote];
    }
    return [false, 'tuple pelepasan gagal dicatat (errno ' . $errno . ') — ditolak fail-closed (audit84 C3)'];
}
function qris_release_tuple_settle(mysqli $db, array $tuple, $idtrx) {
    $tuple = qris_release_tuple_canonical($tuple);
    $doc = ['kind' => 'paylist-release84', 'tuple' => $tuple,
        'tuple_sha256' => qris_release_tuple_hash($tuple),
        'settlement' => ['idtrx' => (string)$idtrx],
        'origin_hash' => (string)($GLOBALS['paylist_release_authority_origin_hash'] ?? '')];
    $json = json_encode($doc, JSON_UNESCAPED_SLASHES);
    $key = qris_release_tuple_operation_key($tuple['log_id']);
    $account = qris_evidence_account();
    $idtrxStr = (string)$idtrx;
    $upd = $db->prepare("UPDATE qris_release_operations SET state = 'settled', result_code = 200, result_json = ?, idtrx = ? WHERE operation_key_hash = ? AND account = ? AND state = 'bound' AND payment_id = ? AND amount = ? AND actor = ?");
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
function qris_release_reserve_common(mysqli $db, array $log, array $prof, $action, $actor, $buktiFull, $provider, $evidenceKey, $paidAt, $candidates = []) {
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
    $expected = qris_expected_nominal(qris_base_from_proforma_row($prof), (int)$prof['kode_unik']);
    if ($amount !== $expected) {
        return [false, 'nominal log tidak persis nominal harapan tujuan — ditolak (audit84 C1)', null, false];
    }
    $rebind = qris_release_no_rebind_error($log, $paymentId, $target);
    if ($rebind !== null) return [false, $rebind, null, false];
    $presented = ['payment_id' => $paymentId, 'target' => $target, 'amount' => $amount,
        'actor' => $actor, 'provider' => (string)$provider,
        'evidence_key' => (string)$evidenceKey, 'paid_at' => trim((string)$paidAt)];
    $op = qris_release_tuple_op_row($db, $logId);
    $rel = qris_manual_release_row($db, $logId);
    $binds = qris_evidence_bindings_for_log($db, $logId);
    if ($op || $rel || count($binds) > 0) {
        [$vOk, $vNote, $tuple] = qris_release_tuple_validate($db, $logId, $presented, 'reserved');
        if (!$vOk) return [false, $vNote, null, false];
        return [true, '', $tuple, true];
    }
    [$hold, $snapshotIds] = qris_release_already_paid_snapshot($db, $amount, $prof);
    if ($hold !== null) return [false, qris_release_already_paid_note($hold), null, false];
    $tuple = qris_release_tuple_canonical([
        'log_id' => $logId, 'payment_id' => $paymentId, 'target' => $target,
        'amount' => $amount, 'actor' => $actor, 'provider' => (string)$provider,
        'evidence_key' => (string)$evidenceKey, 'paid_at' => trim((string)$paidAt),
        'action' => (string)$action, 'candidates' => (array)$candidates,
        'ledger_snapshot_ids' => $snapshotIds,
    ]);
    [$bindOk, $bindNote] = qris_bind_evidence($db, $buktiFull, $logId, $paymentId, (string)$action, $actor, (string)$provider);
    if (!$bindOk) return [false, $bindNote, null, false];
    [$relOk, $relNote] = qris_manual_release_create($db, $logId, $paymentId, (string)$evidenceKey, $actor, (string)$provider, $amount, (string)$action);
    if (!$relOk) return [false, $relNote, null, false];
    [$tupleOk, $tupleNote] = qris_release_tuple_create($db, $tuple);
    if (!$tupleOk) return [false, $tupleNote, null, false];
    $note = qris_release_tuple_note_from($tuple);
    $snapMpf = $log['matched_id_proforma'] ?? null;
    $snapMid = $log['matched_id_pelanggan'] ?? null;
    $snapNote = $log['apply_note'] ?? null;
    $snapStatus = (string)$log['match_status'];
    $snapSpent = isset($log['spent_of_log_id']) && $log['spent_of_log_id'] !== null
        ? (int)$log['spent_of_log_id'] : null;
    $upd = $db->prepare(
        "UPDATE qris_notif_log SET match_status = 'matched', matched_id_pelanggan = ?, "
        . "matched_id_proforma = ?, rematch_count = rematch_count + 1, "
        . "last_rematch_at = NOW(), rematched_by = ?, apply_note = ? "
        . "WHERE id = ? AND applied_at IS NULL AND match_status = ? "
        . "AND amount <=> ? AND matched_id_proforma <=> ? AND matched_id_pelanggan <=> ? "
        . "AND spent_of_log_id <=> ? AND apply_note <=> ?"
    );
    if ($upd === false) return [false, 'transisi reservasi release gagal disiapkan — ditolak (audit84 C1)', null, false];
    $upd->bind_param('sissisiisis', $target, $paymentId, $actingActor, $note, $logId,
        $snapStatus, $amount, $snapMpf, $snapMid, $snapSpent, $snapNote);
    if (!$upd->execute()) { $upd->close(); return [false, 'transisi reservasi release gagal — ditolak (audit84 C1)', null, false]; }
    $n = $upd->affected_rows; $upd->close();
    if ($n !== 1) return [false, 'transisi reservasi release kalah konkuren (CAS snapshot) — ditolak, nol kredit (audit84 C1)', null, false];
    [$vOk, $vNote] = qris_release_tuple_validate($db, $logId, $presented, 'reserved');
    if (!$vOk) return [false, $vNote, null, false];
    return [true, '', $tuple, false];
}
// Retry sesudah applied: ok hanya bila identitas target disajikan
// (bila ada) persis payment + tuple settled + ledger tepat satu.
function qris_release_applied_check(mysqli $db, array $log, $paymentId, $actor, $provider, $evidenceKey, $paidAt, $targetPresented = null) {
    $sel = $db->prepare("SELECT id, id_pelanggan FROM proforma WHERE id = ? LIMIT 1");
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
    [$vOk, $vNote] = qris_release_tuple_validate($db, (int)$log['id'], $presented, 'applied');
    if (!$vOk) return [false, $vNote];
    return [true, 'sudah diterapkan dengan tuple pelepasan yang sama — idempoten, nol kredit kedua'];
}
// Apply sesudah reservasi + rekonsiliasi lomba tuple sama: kalah
// apply oleh retry tuple persis yang sama adalah idempoten ok,
// bukan kegagalan; tuple berbeda/legacy/already-paid tetap gagal.
function qris_release_apply_with_reconcile(mysqli $db, $logId, $paymentId, $actor, $provider, $evidenceKey, $paidAt, $targetPresented = null) {
    require_once __DIR__ . '/qris_apply.php';
    $lastNote = '';
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        try {
            $res = qris_apply_payment($db, (int)$logId, $evidenceKey);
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
        if (!empty($res['applied'])) return [true, (string)($res['note'] ?? 'dilunasi'), $res];
        $lastNote = (string)($res['note'] ?? (isset($res['steps']) && is_array($res['steps']) ? implode('; ', $res['steps']) : ''));
        try {
            $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, apply_note FROM qris_notif_log WHERE id = ? LIMIT 1");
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
            [$aOk, $aNote] = qris_release_applied_check($db, $log, $paymentId, $actor, $provider, $evidenceKey, $paidAt, $targetPresented);
            if ($aOk) return [true, $aNote, ['applied' => true, 'note' => $aNote]];
            return [false, $aNote, $res];
        }
        $presented = ['payment_id' => (int)$paymentId, 'amount' => (int)($log['amount'] ?? 0),
            'actor' => mb_substr(trim((string)$actor), 0, 64), 'provider' => (string)$provider,
            'evidence_key' => (string)$evidenceKey, 'paid_at' => trim((string)$paidAt)];
        if ($targetPresented !== null) $presented['target'] = (string)$targetPresented;
        [$vOk] = qris_release_tuple_validate($db, (int)$logId, $presented, 'reserved');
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
function qris_release_tuple_mismatch(mysqli $db, $logId, $paymentId, $oleh, $provider, $evidenceKey, $paidAt, $amount, $applyNote) {
    $op = qris_release_tuple_op_row($db, $logId);
    $rel = qris_manual_release_row($db, $logId);
    $binds = qris_evidence_bindings_for_log($db, $logId);
    if (!$op && !$rel && count($binds) === 0) return null;
    $sel = $db->prepare("SELECT id_pelanggan FROM proforma WHERE id = ? LIMIT 1");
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
    [$vOk, $vNote] = qris_release_tuple_validate($db, (int)$logId, $presented, 'reserved');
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
function qris_manual_release_row(mysqli $db, $logId, $lock = false) {
    // Audit84 C3: tabel ikatan tidak terbaca bukan "tidak ada
    // ikatan" — lempar fail-closed agar tuple/ack tidak mengira
    // keadaan legacy bersih.
    $lid = (int)$logId;
    if (!$lock) {
        $rawErrno = 0;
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
        }
        // Audit102 paritas v2: evidence_key mentah tidak
        // ter-grant ke principal notify; status via view
        // proyeksi hash. Pemanggil tulis/kunci ($lock) TIDAK
        // memakai view.
        $sel = $db->prepare("SELECT id, account, log_id, payment_id, evidence_sha256, bound_by, provider, amount, action, consumed_at, idtrx FROM qris_notify_release_status WHERE log_id = ? LIMIT 1");
        if ($sel === false) throw new RuntimeException('ikatan pelepasan manual tidak dapat disiapkan — fail-closed');
        $sel->bind_param('i', $lid);
        if (!$sel->execute()) { $sel->close(); throw new RuntimeException('ikatan pelepasan manual tidak terbaca — fail-closed'); }
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$row) return null;
        $row['evidence_key'] = null;
        return $row;
    }
    $sel = $db->prepare("SELECT id, account, log_id, payment_id, evidence_key, bound_by, provider, amount, action, consumed_at, idtrx FROM qris_manual_releases WHERE log_id = ? LIMIT 1 FOR UPDATE");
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
// =====================================================================
// Audit102 paritas v2 duplicate-ACK (cermin audit84 C2 /
// audit101-A warganet): duplikat hanya di-ack bersih bila
// payload persis tersimpan DAN keputusan tersimpan valid
// persis (status + pasangan pelanggan/proforma + alasan +
// tuple/ledger terkait), atau keputusan aman direkonstruksi
// CAS+baca-ulang persis. applied_at saja TIDAK pernah cukup:
// baris applied ber-catatan operator wajib tuple terverifikasi
// fase applied; baris applied lain wajib proforma PAID +
// target persis + catatan dikenal + ledger tepat satu.
// Payload beda/bentuk rusak/tuple tidak persis =
// durable=false (notify 500 park rute sama, tidak forward,
// tidak ack bersih).
// =====================================================================
function qris_duplicate_payload_exact(array $row, $payload) {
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
function qris_hold_reason_recognized($note) {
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
        'karantina ambiguitas legacy:', 'nominal sama dengan pembayaran log #',
        'ambiguous: ',
    ] as $pre) {
        if (strpos($note, $pre) === 0) return true;
    }
    return false;
}
function qris_duplicate_repair_note(mysqli $db, array $row, $newNote) {
    $newNote = mb_substr((string)$newNote, 0, 255);
    if ((string)($row['apply_note'] ?? '') === $newNote) return true;
    if (paylist_fd_is_operator_bind_note($row['apply_note'] ?? '')) return false;
    try {
        $upd = $db->prepare(
            "UPDATE qris_notif_log SET apply_note = ? WHERE id = ? AND applied_at IS NULL "
            . "AND match_status = ? AND amount <=> ? AND matched_id_proforma <=> ? "
            . "AND matched_id_pelanggan <=> ? AND spent_of_log_id <=> ? AND apply_note <=> ? "
            . "AND " . paylist_fd_protected_note_sql()
        );
        if ($upd === false) return false;
        $lid = (int)$row['id'];
        $status = (string)$row['match_status'];
        $amt = isset($row['amount']) && $row['amount'] !== null ? (int)$row['amount'] : null;
        $mpf = isset($row['matched_id_proforma']) && $row['matched_id_proforma'] !== null
            ? (int)$row['matched_id_proforma'] : null;
        $mid = isset($row['matched_id_pelanggan']) && $row['matched_id_pelanggan'] !== null
            ? (int)$row['matched_id_pelanggan'] : null;
        $spent = isset($row['spent_of_log_id']) && $row['spent_of_log_id'] !== null
            ? (int)$row['spent_of_log_id'] : null;
        $oldNote = $row['apply_note'] ?? null;
        $upd->bind_param('sisiisis', $newNote, $lid, $status, $amt, $mpf, $mid, $spent, $oldNote);
        if (!$upd->execute()) { $upd->close(); return false; }
        $n = $upd->affected_rows; $upd->close();
        if ($n !== 1) return false;
        $sel = $db->prepare("SELECT match_status, amount, matched_id_proforma, matched_id_pelanggan, applied_at, spent_of_log_id, apply_note FROM qris_notif_log WHERE id = ?");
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
        && (($fresh['matched_id_proforma'] === null && $mpf === null)
            || (int)($fresh['matched_id_proforma'] ?? 0) === (int)$mpf)
        && (($fresh['matched_id_pelanggan'] === null && $mid === null)
            || (int)($fresh['matched_id_pelanggan'] ?? 0) === (int)$mid)
        && (($fresh['spent_of_log_id'] === null && $spent === null)
            || (int)($fresh['spent_of_log_id'] ?? 0) === (int)$spent)
        && (string)($fresh['apply_note'] ?? '') === $newNote;
}
function qris_duplicate_proforma_row(mysqli $db, $proformaId) {
    $sel = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit AS waktu FROM proforma WHERE id = ? LIMIT 1");
    if ($sel === false) return null;
    $pid = (int)$proformaId;
    $sel->bind_param('i', $pid);
    if (!$sel->execute()) { $sel->close(); return null; }
    $row = $sel->get_result()->fetch_assoc(); $sel->close();
    return $row ?: null;
}
function qris_duplicate_unbound_exact(array $row) {
    if ((string)($row['match_status'] ?? '') !== 'ambiguous'
        || ($row['matched_id_proforma'] ?? null) !== null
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
    if (preg_match('/^ambiguous: (\d+) kandidat/', $note, $m) && (int)$m[1] >= 2) {
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => (int)$m[1],
            'route_hold' => false, 'payment' => null, 'action' => 'ack'];
    }
    return null;
}
// Kembali ['valid','status','candidates','route_hold','payment','action']
// action: ack | matcher | unknown. payment = id proforma v2.
function qris_duplicate_decision(mysqli $db, array $row) {
    $unknown = ['valid' => false, 'status' => 'ambiguous', 'candidates' => 0,
        'route_hold' => false, 'payment' => null, 'action' => 'unknown'];
    $status = (string)($row['match_status'] ?? '');
    $note = (string)($row['apply_note'] ?? '');
    $mpf = $row['matched_id_proforma'] ?? null;
    $mid = $row['matched_id_pelanggan'] ?? null;
    $amount = $row['amount'] ?? null;
    if (!in_array($status, ['logged', 'matched', 'ambiguous'], true)) return $unknown;
    if (($mpf === null) !== ($mid === null)) return $unknown;
    if (($row['applied_at'] ?? null) !== null) {
        if ($status !== 'matched' || $mpf === null || $amount === null || (int)$amount <= 0) return $unknown;
        if (paylist_fd_is_operator_bind_note($note)) {
            [$vOk] = qris_notify_tuple_validate($db, (int)$row['id'], 'applied');
            if (!$vOk) return $unknown;
            return ['valid' => true, 'status' => 'matched', 'candidates' => 1,
                'route_hold' => false, 'payment' => (int)$mpf, 'action' => 'ack'];
        }
        $pay = qris_duplicate_proforma_row($db, (int)$mpf);
        if (!$pay || (string)$pay['id_pelanggan'] !== (string)$mid
            || (string)$pay['status'] !== 'PAID'
            || !qris_hold_reason_recognized($note)) return $unknown;
        $isTopup = (string)$pay['layanan'] === 'TopUp-Saldo';
        $sel = $db->prepare($isTopup
            ? "SELECT COUNT(*) AS n FROM pemasukan_hotspot WHERE idtrx = ?"
            : "SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ? AND CAST(id_pelanggan AS CHAR) = ?");
        if ($sel === false) return $unknown;
        $idtrx = str_replace('PRO-', 'INV-', (string)$pay['idtrx']);
        $midStr = (string)$mid;
        if ($isTopup) $sel->bind_param('s', $idtrx);
        else $sel->bind_param('ss', $idtrx, $midStr);
        if (!$sel->execute()) { $sel->close(); return $unknown; }
        $n = (int)$sel->get_result()->fetch_assoc()['n']; $sel->close();
        if ($n !== 1) return $unknown;
        return ['valid' => true, 'status' => 'matched', 'candidates' => 1,
            'route_hold' => false, 'payment' => (int)$mpf, 'action' => 'ack'];
    }
    if (paylist_fd_is_origin_pending_note($note)) {
        if (paylist_fd_origin_pending_hash($note) === null) return $unknown;
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => false,
            'payment' => $mpf !== null ? (int)$mpf : null, 'action' => 'ack'];
    }
    if (paylist_fd_is_operator_bind_note($note)) {
        // Baris tereservasi operator belum applied: status log
        // matched + tuple fase reserved wajib persis.
        if ($status !== 'matched' || $mpf === null) return $unknown;
        [$vOk] = qris_notify_tuple_validate($db, (int)$row['id'], 'reserved');
        if (!$vOk) return $unknown;
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 1,
            'route_hold' => false, 'payment' => (int)$mpf, 'action' => 'ack'];
    }
    if ($mpf !== null) {
        if ($amount === null || (int)$amount <= 0) return $unknown;
        $pay = qris_duplicate_proforma_row($db, (int)$mpf);
        if (!$pay || (string)$pay['id_pelanggan'] !== (string)$mid) return $unknown;
        if ($pay['kode_unik'] !== null
            && qris_expected_nominal(qris_base_from_proforma_row($pay), (int)$pay['kode_unik']) !== (int)$amount) {
            return $unknown;
        }
        if (paylist_fd_is_quarantine_note($note) && !paylist_fd_is_route_hold_note($note)) {
            $exact = paylist_fd_note((int)$mpf, 1);
            if ($note !== $exact && !qris_duplicate_repair_note($db, $row, $exact)) return $unknown;
        } elseif (strpos($note, 'containment B:') === 0 || strpos($note, 'kalah berebut') === 0) {
            // Keputusan karantina/loser terikat yang sah apa adanya.
        } else {
            $exact = $status === 'ambiguous' ? paylist_fd_note((int)$mpf, 1)
                : 'containment B: rematch otomatis dikarantina (pemicu duplikat-audit102) — pelepasan manual berbukti independen saja, SLA review <=24 jam';
            if (!qris_duplicate_repair_note($db, $row, $exact)) return $unknown;
        }
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 1,
            'route_hold' => false, 'payment' => (int)$mpf, 'action' => 'ack'];
    }
    // Tak terikat.
    if (!empty($row['spent_of_log_id'])) {
        if ($amount === null || (int)$amount <= 0 || !qris_hold_reason_recognized($note)) return $unknown;
        $sel = $db->prepare("SELECT id FROM qris_notif_log WHERE id = ? LIMIT 1");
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
            $held = paylist_fd_quarantine($db, (int)$row['id'], null, null, 0, $exact, $row);
            if (!$held) return $unknown;
        } elseif ($note !== $exact && !qris_duplicate_repair_note($db, $row, $exact)) {
            return $unknown;
        }
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => true, 'payment' => null, 'action' => 'ack'];
    }
    if ($status === 'logged'
        && strpos($note, 'notifikasi pencairan dana') === 0
        && qris_is_disbursement_notification($row['raw_title'] ?? '', $row['raw_text'] ?? '')) {
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => false, 'payment' => null, 'action' => 'ack'];
    }
    if ($status === 'logged'
        && (strpos($note, 'karantina ambiguitas legacy:') === 0
            || strpos($note, 'nominal sama dengan pembayaran log #') === 0
            || strpos($note, 'diduga ') === 0
            || strpos($note, 'event ini sudah terklaim') === 0
            || strpos($note, 'klaim per-event') === 0
            || strpos($note, 'klaim spent:') === 0
            || strpos($note, 'repost ') === 0)) {
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => false, 'payment' => null, 'action' => 'ack'];
    }
    if ($status === 'ambiguous' && strpos($note, 'containment B:') === 0) {
        return ['valid' => true, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => false, 'payment' => null, 'action' => 'ack'];
    }
    $unbound = qris_duplicate_unbound_exact($row);
    if ($unbound !== null) return $unbound;
    if (in_array($status, ['logged', 'ambiguous'], true)) {
        return ['valid' => false, 'status' => 'ambiguous', 'candidates' => 0,
            'route_hold' => false, 'payment' => null, 'action' => 'matcher'];
    }
    return $unknown;
}
function qris_duplicate_notification(mysqli $db, $dedupeKey, $amount, $type = 'payment', $payload = null) {
    $unknown = ['status' => 'ambiguous', 'quarantined' => true,
        'durable' => false, 'candidates' => 0];
    if (!is_array($payload)) return $unknown;
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        try {
            $sel = $db->prepare("SELECT id, device, source_pkg, amount, raw_title, raw_text, notif_time, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id, apply_note, payload_json FROM qris_notif_log WHERE dedupe_key = ?");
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
        [$exactOk] = qris_duplicate_payload_exact($row, $payload);
        if (!$exactOk) return $unknown;
        if ((string)$type === 'payment'
            && paylist_fd_is_handoff_closed_note($row['apply_note'] ?? '')
            && (string)$row['match_status'] === 'ambiguous'
            && $row['applied_at'] === null
            && $row['matched_id_proforma'] === null
            && $row['matched_id_pelanggan'] === null) {
            return ['status' => 'ambiguous', 'candidates' => 0,
                'quarantined' => true, 'handoff_closed' => true,
                'durable' => true, 'rematch' => true];
        }
        if ((string)$type === 'payment'
            && paylist_fd_is_origin_pending_note($row['apply_note'] ?? '')
            && $row['applied_at'] === null
            && paylist_fd_origin_pending_hash($row['apply_note'] ?? '') !== null) {
            return ['status' => 'ambiguous', 'candidates' => 0,
                'quarantined' => true, 'origin_pending' => true,
                'durable' => true, 'rematch' => true];
        }
        if ((string)$type !== 'payment') {
            if ((string)$row['match_status'] === 'logged'
                && $row['applied_at'] === null
                && $row['matched_id_proforma'] === null
                && $row['matched_id_pelanggan'] === null
                && empty($row['spent_of_log_id'])
                && ($row['amount'] === null || (int)$row['amount'] <= 0)) {
                return ['status' => 'logged', 'durable' => true, 'candidates' => 0];
            }
            return $unknown;
        }
        try {
            $decision = qris_duplicate_decision($db, $row);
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
                $match['proforma'] = (int)$decision['payment'];
                if ($match['status'] === 'matched') {
                    $match['id_pelanggan'] = (int)($row['matched_id_pelanggan'] ?? 0);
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
        // matcher + pasca-proses karantina yang sama dengan
        // first-delivery notify (nol auto-apply), lalu validasi
        // bentuk akhir persis.
        try {
            $mres = qris_match_notification($db, (int)$row['id']);
            $stM = (string)($mres['status'] ?? '');
            if ($stM === 'matched') {
                $qOk = paylist_fd_quarantine($db, (int)$row['id'],
                    $mres['id_pelanggan'] ?? null, $mres['proforma'] ?? null, 1);
                if (!$qOk) throw new RuntimeException('karantina duplikat gagal');
                try { paylist_fd_alert($db, (int)$row['id'], (int)$amount, 1, (int)($mres['proforma'] ?? 0)); } catch (Throwable $e) {}
            } elseif ($stM === 'logged'
                && empty($mres['disbursement']) && empty($mres['spent'])
                && empty($mres['suspected'])) {
                $qOk = paylist_fd_quarantine($db, (int)$row['id'], null, null, 0,
                    paylist_fd_route_hold_note(''));
                if (!$qOk) throw new RuntimeException('route-hold duplikat gagal');
            } elseif (!in_array($stM, ['ambiguous', 'logged'], true)) {
                throw new RuntimeException('status matcher duplikat tidak dikenal');
            }
        } catch (Throwable $e) {
            if ($attempt < 3) { usleep(50000 * $attempt); continue; }
            return $unknown;
        }
        try {
            $sel = $db->prepare("SELECT id, device, source_pkg, amount, raw_title, raw_text, notif_time, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id, apply_note, payload_json FROM qris_notif_log WHERE id = ?");
            $lid = (int)$row['id'];
            $sel->bind_param('i', $lid);
            $sel->execute();
            $fresh = $sel->get_result()->fetch_assoc();
            $sel->close();
            if (!$fresh) return $unknown;
            [$exactOk2] = qris_duplicate_payload_exact($fresh, $payload);
            if (!$exactOk2) return $unknown;
            $final = qris_duplicate_decision($db, $fresh);
            if (($final['action'] ?? '') === 'matcher') {
                $unboundExact = qris_duplicate_unbound_exact($fresh);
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
            $stDup = $db->prepare("UPDATE qris_notif_log SET rematch_count = rematch_count + 1, last_rematch_at = NOW(), rematched_by = 'dedupe-duplicate-audit102' WHERE id = ? AND applied_at IS NULL");
            $lidDup = (int)$row['id'];
            $stDup->bind_param('i', $lidDup);
            $stDup->execute();
            $stDup->close();
        } catch (Throwable $e) { /* stempel audit best-effort */ }
        $match = ['status' => (string)$final['status'], 'rematch' => true,
            'candidates' => (int)$final['candidates'], 'durable' => true];
        if ($match['status'] === 'ambiguous') $match['quarantined'] = true;
        if (!empty($final['route_hold'])) $match['route_hold'] = true;
        if (($final['payment'] ?? null) !== null) {
            $match['payment'] = (int)$final['payment'];
            $match['proforma'] = (int)$final['payment'];
        }
        return $match;
    }
    return $unknown;
}
function qris_manual_release_create(mysqli $db, $logId, $paymentId, $evidenceKey, $oleh, $provider, $amount, $action) {
    $account = qris_evidence_account();
    $ins = $db->prepare("INSERT INTO qris_manual_releases (account, log_id, payment_id, evidence_key, bound_by, provider, amount, action) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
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
        $row = qris_manual_release_row($db, $logId);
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

function qris_manual_release(mysqli $db, $logId, $oleh, $buktiRef, $paymentId, $provider = '', $paidAt = '') {
    $logId = (int)$logId;
    $paymentId = (int)$paymentId;
    $oleh = mb_substr(trim((string)$oleh), 0, 64);
    $buktiFull = trim((string)$buktiRef);
    $out = ['ok' => false, 'log_id' => $logId, 'mode' => 'manual-release', 'before' => null, 'after' => null, 'applied' => false, 'note' => ''];
    [$provider, $evKey84, $err84] = qris_release_validate_input($oleh, $buktiFull, $provider, $paidAt);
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
            return qris_manual_release($destConn, $logId, $oleh, $buktiFull, $paymentId, $provider, $paidAt);
        });
    }

    $cid = '';
    $db->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
    $db->begin_transaction();
    try {
        c2_fence_check_commit();
        // Audit84 C1: ikatan karantina WAJIB dibaca terkunci di
        // jalur web juga (sebelumnya manual-release tidak mengambil
        // matched_id_proforma/matched_id_pelanggan sama sekali).
        $sel = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, spent_of_log_id, apply_note FROM qris_notif_log WHERE id = ? FOR UPDATE");
        $sel->bind_param('i', $logId);
        $sel->execute();
        $log = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$log) { $db->rollback(); $out['note'] = 'log tidak ditemukan'; return $out; }
        $out['before'] = $log['match_status'];
        $out['after'] = $log['match_status'];
        if ($log['applied_at'] !== null) {
            [$aOk, $aNote] = qris_release_applied_check($db, $log, $paymentId, $oleh, $provider, $evKey84, $paidAt);
            $db->rollback();
            $out['ok'] = $aOk; $out['applied'] = $aOk; $out['note'] = $aNote;
            return $out;
        }
        if (qris_notif_log_is_disbursement($db, $logId)) {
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
        $pf = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, tanggal_terbit AS waktu FROM proforma WHERE id = ? FOR UPDATE");
        $pf->bind_param('i', $paymentId);
        $pf->execute();
        $prof = $pf->get_result()->fetch_assoc();
        $pf->close();
        if (!$prof) { $db->rollback(); $out['note'] = 'proforma tujuan tidak ditemukan'; return $out; }
        $cid = (string)$prof['id_pelanggan'];
        [$rOk, $rNote] = qris_release_reserve_common($db, $log, $prof, 'manual-release', $oleh, $buktiFull, $provider, $evKey84, $paidAt);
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
    $out['proforma'] = $paymentId;
    [$applied, $applyNote] = qris_release_apply_with_reconcile($db, $logId, $paymentId, $oleh, $provider, $evKey84, $paidAt, $cid);
    $out['applied'] = $applied;
    $out['note'] = $applied === null ? 'UNKNOWN commit lepas-manual: ' . mb_substr($applyNote, 0, 220) : ($applied ? 'lepas-manual + dilunasi' : 'lepas-manual terikat tuple, pelunasan dilewati: ' . mb_substr($applyNote, 0, 220));
    if ($applied === null) { $out['commit_status'] = 'UNKNOWN'; $out['authority_decision'] = 'UNKNOWN_COMMIT'; }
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
