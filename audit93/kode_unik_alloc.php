<?php
// Alokasi kode unik warganet: kelas modulo total 059-199, GET_LOCK serialisasi.
// Audit27/29 staging (10 Des 2026): kepemilikan lock ketat + commit sebelum
// release. Wrapper hanya melepas lock bila inner benar-benar memperolehnya
// ($acquired); exception sebelum GET_LOCK berhasil tidak melepas lock milik
// caller (reentrant: GET_LOCK sesi sama menaikkan hitungan, release wrapper
// menurunkannya sekali, kepemilikan caller utuh). Alokasi berjalan dalam
// transaksi milik alokator yang dimulai SESUDAH GET_LOCK (snapshot
// REPEATABLE READ segar sesudah lock) dan di-commit SEBELUM lock dilepas di
// finally wrapper. Bila caller sudah membuka transaksi luar pada sesi fisik
// yang sama, alokasi ditolak fail-closed (null): snapshot caller bisa basi
// dan UPDATE alokasi tidak bisa di-commit sebelum release tanpa men-commit
// pekerjaan caller. Caller wajib memanggil ulang sesudah commit/rollback-nya.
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
//      warganet_legacy_deny_sync() di bawah, yang menahan GET_LOCK
//      alokator yang sama selama satu transaksi (deny + meta + baris
//      log) — alokator tidak pernah membaca himpunan separuh tertulis.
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
//  (g) guard reaktivasi (Audit33): warganet_guard_reaktivasi() di bawah —
//      warganet tidak punya endpoint reaktivasi HTTP aktif di aplikasi
//      (temuan Audit31 §3), jadi guard ini fungsi pustaka yang dipakai
//      harness + calon pemanggil reaktivasi; kondisinya cermin guard
//      deV2 delete_income.php (kelas-lawan atau total di deny-list).
// Residual yang diakui: edit DB manual di luar fungsi ini (termasuk
// penghapusan baris log) tetap di luar jangkauan mekanisme ini; log
// adalah append-only menurut konvensi — tidak ada jalur kode DELETE/
// UPDATE ke tabel itu.
// Tombstone total pensiun (Audit33, staging 11 Des 2026): total yang
// dipensiunkan guard reaktivasi late QR. Dibaca sebagai himpunan
// total=>true; tabel hilang/rusak = exception (fail-closed) agar tidak
// ada pencocokan/alokasi tanpa pemeriksaan tombstone.

// ===== Audit57 P0 temporal (PR #8 7699301415) =====
// Toleransi kandidat lahir +60 detik dan fallback date+1 hari
// audit56 DIHAPUS sebagai jalan retarget. Kandidat hanya eligible
// otomatis bila (a) lahir terbukti sebelum event dan (b) generasi
// alokasi kode_unik/nominalnya terbukti sudah ada sebelum event,
// dari ledger append-only paylist_allocation_generations yang ditulis alokator dalam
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
// (paylist_callback_allocations origin='checkout', referensi =
// receipt_ref log, target+nominal persis, lahir+generasi sebelum
// binding dibuat). Lepas lain hanya operator berbukti.
// Urutan tak pasti (detik sama, date-only same-day, generasi
// hilang/tidak cocok, waktu event tak terbukti) = karantina
// terlihat; lepas hanya force-match/manual-release berbukti
// independen (klaim historis operator), bukan rematch otomatis.
function paylist_a57_parse_ts($s, $tzName) {
    if (!is_string($s)) return null;
    $s = trim($s);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $s, $m)) return null;
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    if ((int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59) return null;
    try { return (new DateTimeImmutable($s, new DateTimeZone($tzName)))->getTimestamp(); }
    catch (Throwable $e) { return null; }
}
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
function paylist_a58_parse_notif_ts($s) {
    if (!is_string($s)) return null;
    $s = trim($s);
    if ($s === '') return null;
    if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(?:\.\d{1,9})?(Z|[+-]\d{2}:?\d{2})$/', $s, $m)) {
        $off = $m[3] === 'Z' ? '+00:00' : (strlen($m[3]) === 5 ? substr($m[3],0,3).':'.substr($m[3],3) : $m[3]);
        $base = paylist_a57_parse_ts($m[1].' '.$m[2], 'UTC');
        if ($base === null) return null;
        $sign = $off[0] === '-' ? -1 : 1;
        $oh = (int)substr($off,1,2); $om = (int)substr($off,4,2);
        if ($oh > 14 || $om > 59 || ($oh === 14 && $om > 0)) return null;
        return $base - $sign * ($oh * 3600 + $om * 60);
    }
    if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.\d{1,9})?$/', $s, $m)) {
        return paylist_a57_parse_ts($m[1], 'Asia/Jakarta');
    }
    return null;
}
// [eventTs|null, alasan]. received_at (basis WIB DB ini) hanya
// batas atas kewarasan notif_time, tidak pernah waktu event.
function paylist_a58_event_ts(array $log) {
    $recv = paylist_a57_parse_ts((string)($log['received_at'] ?? ''), 'Asia/Jakarta');
    if ($recv === null) return [null, 'waktu terima (received_at) tidak terbukti'];
    $raw = trim((string)($log['notif_time'] ?? ''));
    if ($raw === '') return [null, 'notif_time kosong: waktu event tidak terbukti (received_at bukan bukti waktu uang bergerak; delayed first delivery tidak dapat dibedakan)'];
    $nt = paylist_a58_parse_notif_ts($raw);
    if ($nt === null) return [null, 'notif_time tidak valid: waktu event tidak terbukti'];
    if ($nt > $recv) return [null, 'notif_time di masa depan terhadap received_at: jam perangkat tidak tepercaya'];
    return [$nt, null];
}
function paylist_a57_event_ts(array $log) {
    [$ts] = paylist_a58_event_ts($log);
    return $ts;
}
function paylist_a58_provider_binding_ts(mysqli $db, array $log, $targetId, $amount) {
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
function paylist_a57_generation_latest(mysqli $db, $targetId) {
    $targetId = (int)$targetId;
    $sel = $db->prepare("SELECT id, payment_id, kode_unik, expected_nominal, kind, allocated_at FROM paylist_allocation_generations WHERE payment_id = ? ORDER BY id DESC LIMIT 1");
    if ($sel === false) throw new RuntimeException('ledger generasi alokasi tidak dapat disiapkan');
    $sel->bind_param('i', $targetId);
    $sel->execute();
    $row = $sel->get_result()->fetch_assoc();
    $sel->close();
    return $row ?: null;
}
function paylist_a57_record_generation(mysqli $db, $targetId, $kode, $nominal, $kind) {
    $targetId = (int)$targetId;
    $kodeI = ($kode === null) ? null : (int)$kode;
    $nomI = ($nominal === null) ? null : (int)$nominal;
    $ins = $db->prepare("INSERT INTO paylist_allocation_generations (payment_id, kode_unik, expected_nominal, kind, allocated_at) VALUES (?, ?, ?, ?, NOW())");
    if ($ins === false) throw new RuntimeException('ledger generasi alokasi tidak dapat disiapkan');
    $ins->bind_param('iiis', $targetId, $kodeI, $nomI, $kind);
    $ok = $ins->execute();
    $ins->close();
    if (!$ok) throw new RuntimeException('ledger generasi alokasi gagal ditulis');
}
// Catat first-observed hanya bila generasi terakhir belum membuktikan
// kode+nominal yang sama (hindari baris observed berulang yang
// menggeser bukti ke waktu lebih baru).
function paylist_a57_observe_generation(mysqli $db, $targetId, $kode, $nominal) {
    $gen = paylist_a57_generation_latest($db, $targetId);
    if ($gen && in_array((string)$gen['kind'], ['alloc', 'observed', 'backfill-observed'], true)
        && (int)$gen['kode_unik'] === (int)$kode
        && (int)$gen['expected_nominal'] === (int)$nominal) return;
    paylist_a57_record_generation($db, $targetId, $kode, $nominal, 'observed');
}
// Klasifikasi temporal satu kandidat: ['eligible'|'postdated'|
// 'uncertain', alasan]. Tabel generasi tidak tersedia = exception
// (pemanggil karantina fail-closed).
function paylist_a57_temporal_classify(mysqli $db, array $log, array $hit, $amount) {
    [$eventTs, $eventWhy] = paylist_a58_event_ts($log);
    if ($eventTs === null) {
        $bindingTs = paylist_a58_provider_binding_ts($db, $log, (int)$hit['id'], $amount);
        if ($bindingTs === null) return ['uncertain', 'urutan temporal tak pasti: ' . $eventWhy];
        $eventTs = $bindingTs;
    }
    $gen = paylist_a57_generation_latest($db, (int)$hit['id']);
    $genOk = $gen && in_array((string)$gen['kind'], ['alloc', 'observed', 'backfill-observed'], true)
        && (int)$gen['kode_unik'] === (int)($hit['kode_unik'] ?? 0)
        && (int)$gen['expected_nominal'] === (int)$amount;
    $genTs = $gen ? paylist_a57_parse_ts((string)$gen['allocated_at'], 'Asia/Jakarta') : null;
    $genBefore = $genOk && $genTs !== null && $genTs < $eventTs;
    $birthRaw = $hit['a56_birth'] ?? null;
    if (!empty($birthRaw)) {
        $birthTs = paylist_a57_parse_ts((string)$birthRaw, 'Asia/Jakarta');
        if ($birthTs === null) return ['uncertain', 'urutan temporal tak pasti: waktu lahir kandidat tidak valid'];
        if ($birthTs > $eventTs) return ['postdated', 'kandidat lahir sesudah event'];
        if ($birthTs === $eventTs && !$genBefore) return ['uncertain', 'urutan temporal tak pasti: kandidat lahir pada detik yang sama dengan event tanpa bukti generasi sebelum event'];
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

function warganet_tombstone_totals($conn) {
    $res = $conn->query("SELECT total FROM paylist_legacy_tombstone_total");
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
function warganet_tombstone_retire($conn, $total, $origin, $note) {
    $total = (int)$total;
    if ($total <= 0) { throw new RuntimeException('tombstone total tidak valid'); }
    $mod = $total % 1000;
    $ins = $conn->prepare("INSERT INTO paylist_legacy_tombstone_total (total, `mod`, origin, retired_at, note) VALUES (?, ?, ?, NOW(), ?) ON DUPLICATE KEY UPDATE retired_at = retired_at");
    if ($ins === false) { throw new RuntimeException('tombstone prepare gagal'); }
    $ins->bind_param('iiss', $total, $mod, $origin, $note);
    if (!$ins->execute()) { throw new RuntimeException('tombstone tulis gagal'); }
    $ins->close();
}

// =====================================================================
// Audit56 D36 (keputusan owner relay PR #8 7694695881, 14 Des 2026) —
// retensi EXPIRED berkode unik, staging saja. Default 30 hari sejak
// expired_at, configurable per merchant (paylist_retention_config,
// merchant_key = nama_mitra baris payment, fallback baris 'default',
// fallback akhir 30 bila belum ada baris konfigurasi). Matcher,
// alokator, checkout, dan apply memakai kebijakan + clock yang SAMA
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
// payment, durable spent claim/bukti/riwayat utuh; yang ditulis
// adalah tombstone alokasi append-only paylist_code_tombstone +
// tombstone total legacy Audit33 (nominal pensiun tidak diterbitkan
// ulang dan tidak cocok ke invoice baru) + code_retired_at.
// Perubahan konfigurasi tidak menghidupkan alokasi retired:
// code_retired_at/tombstone diperiksa sebelum retensi, permanen.
// Clock uji: env PAYLIST_D36_NOW_UTC (epoch atau 'Y-m-d H:i:s' UTC)
// hanya untuk harness staging; tidak ada jalur HTTP yang mengisinya.
// Nilai env invalid = clock null = EXPIRED tidak eligible (fail-closed).
// =====================================================================
function paylist_d36_parse_utc($s) {
    if (!is_string($s)) return null;
    $s = trim($s);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $s, $m)) return null;
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    if ((int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59) return null;
    $ts = gmmktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
    return $ts === false ? null : $ts;
}
function paylist_d36_now_ts() {
    $env = getenv('PAYLIST_D36_NOW_UTC');
    if ($env === false || trim((string)$env) === '') return time();
    $env = trim((string)$env);
    if (preg_match('/^\d{1,12}$/', $env)) return (int)$env;
    return paylist_d36_parse_utc($env);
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
// nama_mitra sesudahnya tidak menghidupkan/memensiunkan prematur.
// Baris berkode tanpa snapshot (insert langsung melewati alokator)
// fail-closed: EXPIRED tidak eligible, kode held, tidak di-retire,
// sampai snapshot operator paylist_d36_snapshot_merchant().
// Konfigurasi retensi berkunci merchant_id biner; 'default' literal
// kini merchant biasa, konfigurasi default hanya lewat '__default__'.
// =====================================================================
function paylist_d36_default_merchant_id() { return '__default__'; }
function paylist_d36_merchant_name_hash($raw) {
    $m = trim((string)($raw ?? ''));
    if ($m === '') return hash('sha256', "paylist-default-sentinel-v1 ");
    return hash('sha256', "paylist-merchant-v1 " . $m);
}
function paylist_d36_merchant_key($row) {
    // Kompatibilitas lama: kembalikan snapshot opaque, bukan nama.
    $snap = $row['merchant_id_snapshot'] ?? null;
    // Audit72: tanpa snapshot persisten tidak ada merchant; kohort
    // historis dibuktikan snapshot __default__ persisten, bukan
    // label kosong. Invoice baru tanpa mitra = null fail-closed.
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
function paylist_d36_alias_hash($raw) {
    return hash('sha256', "paylist-merchant-alias-v1\0" . trim((string)$raw));
}
function paylist_d36_create_merchant($db, $displayName, $provenance = 'create-a59') {
    $db->query("SET @paylist_writer_version = 2");
    $name = trim((string)$displayName);
    if ($name === '' || mb_strlen($name) > 512) return null;
    $hash = paylist_d36_alias_hash($name);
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
function paylist_d36_add_alias($db, $merchantId, $alias, $provenance = 'alias-a59') {
    $db->query("SET @paylist_writer_version = 2");
    $name = trim((string)$alias);
    if ($name === '' || mb_strlen($name) > 512) return false;
    if (!preg_match('/^mid_[0-9a-f]{32}$/', (string)$merchantId)) return false;
    $hash = paylist_d36_alias_hash($name);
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
function paylist_d36_snapshot_merchant_by_id($db, $invoiceId, $merchantId, $source = 'by-id-a59') {
    $db->query("SET @paylist_writer_version = 2");
    $invoiceId = (int)$invoiceId;
    if ($merchantId !== '__default__' && !preg_match('/^mid_[0-9a-f]{32}$/', (string)$merchantId)) return null;
    try {
        $st = $db->prepare("SELECT merchant_id FROM paylist_merchant_registry WHERE merchant_id = ?");
        $st->bind_param('s', $merchantId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) return null; // ID tidak terdaftar: fail-closed
        $src = mb_substr((string)$source, 0, 32);
        $upd = $db->prepare("UPDATE payment SET merchant_id_snapshot = ?, merchant_snapshot_at_utc = UTC_TIMESTAMP(), merchant_snapshot_source = ? WHERE id = ? AND merchant_id_snapshot IS NULL");
        $upd->bind_param('ssi', $merchantId, $src, $invoiceId);
        $upd->execute(); $n = $upd->affected_rows; $upd->close();
        if ($n === 1) return $merchantId;
        return paylist_d36_merchant_id_for_row($db, ['id' => $invoiceId]);
    } catch (Throwable $e) {
        error_log('D36 snapshot by-id GAGAL: ' . get_class($e));
        return null;
    }
}
function paylist_d36_retention_config_for($db, $merchantId) {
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
function paylist_d36_deadline_for_row($db, $row) {
    $dl = $row['retention_deadline_utc'] ?? null;
    if ($dl !== null && $dl !== '') return paylist_d36_parse_utc($dl);
    $id = isset($row['id']) ? (int)$row['id'] : 0;
    if ($id <= 0) return null;
    try {
        $st = $db->prepare("SELECT retention_deadline_utc FROM payment WHERE id = ?");
        if ($st === false) return null;
        $st->bind_param('i', $id); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r || $r['retention_deadline_utc'] === null || $r['retention_deadline_utc'] === '') return null;
        return paylist_d36_parse_utc($r['retention_deadline_utc']);
    } catch (Throwable $e) { return null; }
}

function paylist_d36_resolve_merchant_id($db, $rawName, $provenance = 'resolve-a59') {
    // Audit59: label -> ID hanya lewat alias terbuka yang tidak ambigu
    // historis. Tidak pernah membuat merchant/ID baru dari nama.
    $m = trim((string)($rawName ?? ''));
    // Audit72: label kosong TIDAK memetakan __default__. Kohort
    // historis hanya lewat merchant_id_snapshot persisten yang
    // ditulis langkah bootstrap kohort; mitra hilang baru null.
    if ($m === '') return null;
    if (mb_strlen($m) > 512) return null;
    $hash = paylist_d36_alias_hash($m);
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

function paylist_d36_rename_merchant($db, $merchantId, $newDisplayName) {
    $db->query("SET @paylist_writer_version = 2");
    $name = trim((string)$newDisplayName);
    if ($name === '' || mb_strlen($name) > 512) return false;
    if (!preg_match('/^mid_[0-9a-f]{32}$/', (string)$merchantId)) return false;
    $newHash = paylist_d36_alias_hash($name);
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
            $oldHash = paylist_d36_alias_hash($oldName);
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
function paylist_d36_merchant_id_for_row($db, $row) {
    $snap = $row['merchant_id_snapshot'] ?? null;
    if ($snap !== null && $snap !== '') return (string)$snap;
    $id = isset($row['id']) ? (int)$row['id'] : 0;
    if ($id <= 0) return null;
    try {
        $st = $db->prepare("SELECT merchant_id_snapshot FROM payment WHERE id = ?");
        if ($st === false) return null;
        $st->bind_param('i', $id); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r || $r['merchant_id_snapshot'] === null || $r['merchant_id_snapshot'] === '') return null;
        return (string)$r['merchant_id_snapshot'];
    } catch (Throwable $e) { return null; }
}
// Snapshot pertama-menang dari nama merchant baris saat ini. Dipanggil
// alokator, transisi EXPIRED, atau operator untuk baris tanpa snapshot.
function paylist_d36_snapshot_merchant($db, $invoiceId, $source = 'operator-a58') {
    $invoiceId = (int)$invoiceId;
    try {
        $st = $db->prepare("SELECT nama_mitra AS nm, merchant_id_snapshot FROM payment WHERE id = ?");
        if ($st === false) return null;
        $st->bind_param('i', $invoiceId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) return null;
        if ($r['merchant_id_snapshot'] !== null && $r['merchant_id_snapshot'] !== '') return (string)$r['merchant_id_snapshot'];
        $mid = paylist_d36_resolve_merchant_id($db, $r['nm'], $source);
        if ($mid === null) return null;
        $src = mb_substr((string)$source, 0, 32);
        $upd = $db->prepare("UPDATE payment SET merchant_id_snapshot = ?, merchant_snapshot_at_utc = UTC_TIMESTAMP(), merchant_snapshot_source = ? WHERE id = ? AND merchant_id_snapshot IS NULL");
        if ($upd === false) return null;
        $upd->bind_param('ssi', $mid, $src, $invoiceId);
        $upd->execute(); $n = $upd->affected_rows; $upd->close();
        if ($n === 1) return $mid;
        return paylist_d36_merchant_id_for_row($db, ['id' => $invoiceId]);
    } catch (Throwable $e) {
        error_log('D36 snapshot merchant GAGAL: ' . get_class($e));
        return null;
    }
}
// Retensi hari per merchant_id opaque, atau null bila konfigurasi
// tidak terbaca/invalid (fail-closed). Tanpa baris merchant maupun
// sentinel = default owner 30 hari.
function paylist_d36_retention_days($db, $merchantId) {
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

function paylist_d36_set_retention($db, $merchant, $days, $oleh) {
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
        $mid = paylist_d36_resolve_merchant_id($db, $merchant, 'config-a59');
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
        $cfg = paylist_d36_retention_config_for($db, $mid);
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
// untuk EXPIRED juga expired_at, code_retired_at, nama_mitra.

function paylist_d36_row_eligible($db, $row, $now = null) {
    if (($row['kode_unik'] ?? null) === null) return false;
    $status = (string)($row['status'] ?? '');
    if ($status === 'UNPAID' || $status === 'PENDING') return true;
    if ($status !== 'EXPIRED') return false;
    if (!empty($row['code_retired_at'])) return false;
    if ($now === null) $now = paylist_d36_now_ts();
    if ($now === null) return false;
    $expired = paylist_d36_parse_utc($row['expired_at'] ?? null);
    if ($expired === null || $expired > $now) return false;
    $mid = paylist_d36_merchant_id_for_row($db, $row);
    if ($mid === null) return false;
    $deadline = paylist_d36_deadline_for_row($db, $row);
    if ($deadline === null) return false; // tanpa deadline snapshot: fail-closed
    return $now < $deadline;
}
// Terpegang alokator/checkout: UNPAID/PENDING berkode selalu; EXPIRED
// berkode selama eligible ATAU datanya tidak terbukti (expired_at
// hilang/invalid, konfigurasi/clock invalid) — fail-closed. Bebas
// hanya bila sudah retired atau batas retensi terbukti terlampaui
// (sweep menanam tombstone sebelum kode dipakai ulang).

function paylist_d36_row_held($db, $row, $now = null) {
    if (($row['kode_unik'] ?? null) === null) return false;
    $status = (string)($row['status'] ?? '');
    if ($status === 'UNPAID' || $status === 'PENDING') return true;
    if ($status !== 'EXPIRED') return false;
    if (!empty($row['code_retired_at'])) return false;
    if ($now === null) $now = paylist_d36_now_ts();
    if ($now === null) return true;
    $expired = paylist_d36_parse_utc($row['expired_at'] ?? null);
    if ($expired === null) return true;
    $mid = paylist_d36_merchant_id_for_row($db, $row);
    if ($mid === null) return true;
    $deadline = paylist_d36_deadline_for_row($db, $row);
    if ($deadline === null) return true;
    return $now < $deadline;
}
// Nominal bertombstone D36: nominal => invoice_id pemilik pensiun.
// Baca gagal = exception (pemanggil fail-closed).
function paylist_d36_tombstone_nominals($db) {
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
function paylist_d36_retire_one($db, $paymentId, $now = null) {
    if ($now === null) $now = paylist_d36_now_ts();
    if ($now === null) return false;
    $st = $db->prepare("SELECT id, idtrx, tagihan, kode_unik, status, expired_at, code_retired_at, nama_mitra, merchant_id_snapshot, retention_days_snapshot, retention_config_version_snapshot, retention_deadline_utc FROM payment WHERE id = ? FOR UPDATE");
    if ($st === false) throw new RuntimeException('D36 retire prepare gagal');
    $paymentId = (int)$paymentId;
    $st->bind_param('i', $paymentId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row || $row['status'] !== 'EXPIRED' || $row['kode_unik'] === null || !empty($row['code_retired_at'])) return false;
    $expired = paylist_d36_parse_utc($row['expired_at'] ?? null);
    if ($expired === null || $expired > $now) return false;
    $merchant = $row['merchant_id_snapshot'] ?? null;
    if ($merchant === null || $merchant === '') return false; // tanpa snapshot: held, operator snapshot dulu
    $deadline = paylist_d36_deadline_for_row($db, $row);
    if ($deadline === null) return false; // tanpa deadline snapshot: held
    $days = isset($row['retention_days_snapshot']) && $row['retention_days_snapshot'] !== null ? (int)$row['retention_days_snapshot'] : (int)round(($deadline - $expired) / 86400);
    if ($now < $deadline) return false;
    $base = (int)ceil((float)$row['tagihan']);
    $nominal = $base + (int)ceil($base * 0.007) + (int)$row['kode_unik'];
    $retiredUtc = gmdate('Y-m-d H:i:s', $now);
    $ins = $db->prepare("INSERT INTO paylist_code_tombstone (invoice_id, idtrx, merchant_key, merchant_id, kode_unik, expected_nominal, expired_at_utc, retired_at_utc, retention_days, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'd36-retention') ON DUPLICATE KEY UPDATE id = id");
    if ($ins === false) throw new RuntimeException('D36 tombstone prepare gagal');
    $kode = (int)$row['kode_unik'];
    $ins->bind_param('isssiissi', $paymentId, $row['idtrx'], $merchant, $merchant, $kode, $nominal, $row['expired_at'], $retiredUtc, $days);
    if (!$ins->execute()) { $ins->close(); throw new RuntimeException('D36 tombstone tulis gagal'); }
    $ins->close();
    // Tombstone total legacy Audit33: nominal pensiun tidak cocok ke
    // invoice baru dan tidak diterbitkan ulang alokator, walau kode
    // yang sama bebas untuk nominal lain.
    warganet_tombstone_retire($db, $nominal, 'd36-retention', 'warganet payment ' . $paymentId);
    $upd = $db->prepare("UPDATE payment SET code_retired_at = ? WHERE id = ? AND status = 'EXPIRED' AND code_retired_at IS NULL");
    if ($upd === false) throw new RuntimeException('D36 retire update prepare gagal');
    $upd->bind_param('si', $retiredUtc, $paymentId);
    if (!$upd->execute() || $upd->affected_rows !== 1) { $upd->close(); throw new RuntimeException('D36 retire update gagal'); }
    $upd->close();
    return true;
}
// Sweep pensiun. Di dalam transaksi pemanggil (alokator): tanpa
// begin/commit sendiri, kegagalan melempar agar pemanggil rollback
// fail-closed. Berdiri sendiri: satu transaksi per baris.
function paylist_d36_retire_sweep($db, $now = null, $limit = 500) {
    if ($now === null) $now = paylist_d36_now_ts();
    $out = ['checked' => 0, 'retired' => 0, 'errors' => 0];
    if ($now === null) return $out;
    $limit = max(1, min(5000, (int)$limit));
    $res = $db->query("SELECT id FROM payment WHERE status = 'EXPIRED' AND kode_unik IS NOT NULL AND code_retired_at IS NULL AND expired_at IS NOT NULL ORDER BY id ASC LIMIT " . $limit);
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
            if (paylist_d36_retire_one($db, $id, $now)) $out['retired']++;
        } else {
            try {
                $db->begin_transaction();
                $done = paylist_d36_retire_one($db, $id, $now);
                $db->commit();
                if ($done) $out['retired']++;
            } catch (Throwable $e) {
                try { $db->rollback(); } catch (Throwable $ignored) {}
                $out['errors']++;
                error_log('D36 sweep payment ' . $id . ' GAGAL: ' . get_class($e));
            }
        }
    }
    return $out;
}
// Transisi EXPIRED kanonis untuk penulis callback/operator: status +
// expired_at UTC dalam satu UPDATE berpenjaga. code_retired_at tidak
// disentuh (retired tidak hidup lagi oleh transisi apa pun).

function paylist_d36_mark_expired($db, $invoiceId, $expiredAtUtc = null, $merchantId = null) {
    $db->query("SET @paylist_writer_version = 2");
    // Audit60: $expiredAtUtc = instant expiry sebenarnya (UTC) untuk
    // transisi tertunda; null = sekarang. Masa depan/invalid ditolak.
    // $merchantId = ID otoritatif pembuat invoice (by-ID); null =
    // snapshot label terpenjaga lama. Deadline dari config efektif
    // PADA expired_at, bukan config terkini saat transisi berjalan.
    if ($expiredAtUtc === null) { $expired = time(); }
    elseif (is_int($expiredAtUtc)) { $expired = $expiredAtUtc; }
    else { $expired = paylist_d36_parse_utc((string)$expiredAtUtc); }
    if ($expired === null || $expired > time()) return false;
    $mid = $merchantId !== null
        ? paylist_d36_snapshot_merchant_by_id($db, $invoiceId, $merchantId, 'expired-by-id-a60')
        : paylist_d36_snapshot_merchant($db, $invoiceId, 'expired-transition');
    if ($mid === null) return false;
    if ($merchantId !== null && $mid !== $merchantId) return false;
    $cfg = paylist_d36_retention_config_at($db, $mid, $expired);
    if ($cfg === null) return false; // tanpa bukti config saat expiry: tak transisi, held
    $expiredUtc = gmdate('Y-m-d H:i:s', $expired);
    $deadlineUtc = gmdate('Y-m-d H:i:s', $expired + $cfg['days'] * 86400);
    $st = $db->prepare("UPDATE payment SET status = 'EXPIRED', expired_at = ?, retention_days_snapshot = ?, retention_config_version_snapshot = ?, retention_deadline_utc = ?, retention_snapshot_source = 'expired-transition-a60' WHERE id = ? AND status IN ('UNPAID','PENDING') AND retention_deadline_utc IS NULL");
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
function paylist_d36_retention_config_at($db, $merchantId, $tsUtc) {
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
                $eff = $row ? paylist_d36_parse_utc($row['effective_from_utc'] ?? null) : null;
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
            $eff = paylist_d36_parse_utc($row['effective_from_utc'] ?? null);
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
function paylist_d36_bind_merchant_tenant($db, $merchantId, $tenantKey, $provenance = 'tenant-a60') {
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
function paylist_d36_merchant_id_from_billing_config($db, $tenantKey) {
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
function paylist_d36_propagate_invoice_merchant($db, $invoiceId, $tenantKey, $source = 'invoice-creator-a60') {
    $db->query("SET @paylist_writer_version = 2");
    $mid = paylist_d36_merchant_id_from_billing_config($db, $tenantKey);
    if ($mid === null) return null;
    $invoiceId = (int)$invoiceId;
    try {
        $st = $db->prepare("SELECT nama_mitra AS nm, merchant_id_snapshot FROM payment WHERE id = ?");
        if ($st === false) return null;
        $st->bind_param('i', $invoiceId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) return null;
        if ($r['merchant_id_snapshot'] !== null && $r['merchant_id_snapshot'] !== '') {
            return $r['merchant_id_snapshot'] === $mid ? $mid : null; // beda tenant: tolak, tak ditimpa
        }
        $label = trim((string)($r['nm'] ?? ''));
        if ($label !== '') {
            $labelMid = paylist_d36_resolve_merchant_id($db, $label, 'tenant-check-a60');
            if ($labelMid !== null && $labelMid !== $mid && $labelMid !== '__default__') return null; // lintas-tenant
        }
        return paylist_d36_snapshot_merchant_by_id($db, $invoiceId, $mid, $source);
    } catch (Throwable $e) { return null; }
}
function paylist_d36_snapshot_merchant_by_id_tenant($db, $invoiceId, $merchantId, $tenantKey, $source = 'by-id-tenant-a60') {
    $cfgMid = paylist_d36_merchant_id_from_billing_config($db, $tenantKey);
    if ($cfgMid === null || $cfgMid !== $merchantId) return null; // otorisasi tenant
    return paylist_d36_propagate_invoice_merchant($db, $invoiceId, $tenantKey, $source);
}
// Backfill deadline baris EXPIRED lama tanpa deadline: hanya dari
// config efektif pada expired_at baris itu. Tanpa bukti riwayat:
// false, baris held lestari tanpa deadline (tidak diarang).
function paylist_d36_backfill_deadline($db, $invoiceId) {
    $db->query("SET @paylist_writer_version = 2");
    $invoiceId = (int)$invoiceId;
    try {
        $st = $db->prepare("SELECT status, expired_at, merchant_id_snapshot, retention_deadline_utc FROM payment WHERE id = ?");
        if ($st === false) return false;
        $st->bind_param('i', $invoiceId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r || $r['status'] !== 'EXPIRED') return false;
        if ($r['retention_deadline_utc'] !== null && $r['retention_deadline_utc'] !== '') return false;
        $expired = paylist_d36_parse_utc($r['expired_at'] ?? null);
        if ($expired === null) return false;
        $mid = ($r['merchant_id_snapshot'] !== null && $r['merchant_id_snapshot'] !== '')
            ? (string)$r['merchant_id_snapshot']
            : paylist_d36_snapshot_merchant($db, $invoiceId, 'backfill-a60');
        if ($mid === null) return false;
        $cfg = paylist_d36_retention_config_at($db, $mid, $expired);
        if ($cfg === null) return false; // held lestari
        $deadlineUtc = gmdate('Y-m-d H:i:s', $expired + $cfg['days'] * 86400);
        $upd = $db->prepare("UPDATE payment SET retention_days_snapshot = ?, retention_config_version_snapshot = ?, retention_deadline_utc = ?, retention_snapshot_source = 'backfill-a60' WHERE id = ? AND status = 'EXPIRED' AND retention_deadline_utc IS NULL");
        if ($upd === false) return false;
        $upd->bind_param('iisi', $cfg['days'], $cfg['version'], $deadlineUtc, $invoiceId);
        $ok = $upd->execute() && $upd->affected_rows === 1;
        $upd->close();
        return (bool)$ok;
    } catch (Throwable $e) { return false; }
}

// Digest kanonik deny-list (Audit31): SHA-256 atas total terurut naik,
// digabung koma tanpa spasi. Himpunan kosong -> sha256('') (terdefinisi).
// Isi sama -> digest sama apa pun urutan baca; isi berbeda (termasuk
// swap sama-jumlah) -> digest berbeda.
function warganet_legacy_deny_digest(array $totals) {
    $t = array_map('intval', $totals);
    sort($t, SORT_NUMERIC);
    return hash('sha256', implode(',', array_map('strval', $t)));
}

// Sinkronisasi deny-list (Audit31, staging): SATU-SATUNYA jalur tulis
// deny-list + meta yang sah. Menahan GET_LOCK alokator yang sama selama
// transaksi, jadi alokator tidak pernah membaca himpunan separuh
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
function warganet_legacy_deny_sync($conn, array $newTotals, $source, $note, $expectedGeneration = null, $sourceEpoch = null) {
    $res = ['ok' => false, 'generation' => null, 'version' => null, 'digest' => null, 'error' => null, 'expected_generation' => null, 'current_generation' => null, 'source_epoch' => null, 'current_source_epoch' => null];
    $clean = [];
    foreach ($newTotals as $t) {
        $t = (int)$t;
        if ($t <= 0) { $res['error'] = 'total deny tidak valid'; return $res; }
        $clean[$t] = true;
    }
    $totals = array_keys($clean);
    $digest = warganet_legacy_deny_digest($totals);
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
    $tx = $conn->query("SELECT @@in_transaction AS it");
    $txRow = $tx ? $tx->fetch_assoc() : null;
    if ($txRow && (int)$txRow['it'] === 1) { $res['error'] = 'transaksi luar aktif'; return $res; }
    $lockRes = $conn->query("SELECT GET_LOCK('paylist_kode_unik_warganet', 10) AS l");
    $lockRow = $lockRes ? $lockRes->fetch_assoc() : null;
    if (!$lockRow || (int)$lockRow['l'] !== 1) { $res['error'] = 'GET_LOCK tidak didapat'; return $res; }
    $acquired = true;
    $ownTx = false;
    try {
        $conn->begin_transaction();
        $ownTx = true;
        $nowRow = $conn->query("SELECT NOW() AS n")->fetch_assoc();
        $now = $nowRow['n'];
        $metaRes = $conn->query("SELECT version, generation, source_epoch FROM paylist_legacy_deny_meta WHERE id = 1 FOR UPDATE");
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
        $curRes = $conn->query("SELECT total FROM paylist_legacy_deny_total ORDER BY total ASC");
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
        $maxRes = $conn->query("SELECT MAX(generation) AS mx FROM paylist_legacy_deny_sync_log");
        if ($maxRes === false) { throw new RuntimeException('deny-list log tidak terbaca'); }
        $maxRow = $maxRes->fetch_assoc();
        $maxRes->free();
        $newGen = ($maxRow['mx'] === null) ? 1 : ((int)$maxRow['mx'] + 1);
        $newVer = (int)$m['version'] + 1;
        if ($conn->query("DELETE FROM paylist_legacy_deny_total") === false) { throw new RuntimeException('deny-list hapus gagal'); }
        $denyNote = 'sync-a31-gen' . $newGen;
        $ins = $conn->prepare("INSERT INTO paylist_legacy_deny_total (total, note) VALUES (?, ?)");
        foreach ($totals as $t) {
            $ins->bind_param('is', $t, $denyNote);
            if (!$ins->execute()) { throw new RuntimeException('deny-list tulis gagal'); }
        }
        $ins->close();
        $tc = count($totals);
        $upd = $conn->prepare("UPDATE paylist_legacy_deny_meta SET version = ?, generation = ?, digest = ?, total_count = ?, synced_at = ?, source = ?, note = ?, source_epoch = ? WHERE id = 1");
        $upd->bind_param('iisisssi', $newVer, $newGen, $digest, $tc, $now, $source, $note, $sourceEpoch);
        if (!$upd->execute() || $upd->affected_rows !== 1) { throw new RuntimeException('deny-list meta tulis gagal'); }
        $upd->close();
        $log = $conn->prepare("INSERT INTO paylist_legacy_deny_sync_log (generation, version, digest, total_count, synced_at, source, note, source_epoch) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $log->bind_param('iisisssi', $newGen, $newVer, $digest, $tc, $now, $source, $note, $sourceEpoch);
        if (!$log->execute()) { throw new RuntimeException('deny-list log tulis gagal'); }
        $log->close();
        $conn->commit();
        $ownTx = false;
        $res['ok'] = true; $res['generation'] = $newGen; $res['version'] = $newVer; $res['digest'] = $digest;
        return $res;
    } catch (Throwable $e) {
        error_log('Deny-list sync warganet GAGAL: ' . get_class($e) . ' code=' . (int)$e->getCode());
        $res['error'] = 'sync deny-list gagal';
        return $res;
    } finally {
        if ($ownTx) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
        if ($acquired) { try { $conn->query("SELECT RELEASE_LOCK('paylist_kode_unik_warganet')"); } catch (Throwable $ignored) {} }
    }
}

function warganet_legacy_deny_totals($conn) {
    $meta = $conn->query("SELECT version, generation, digest, total_count, source_epoch, (UNIX_TIMESTAMP() - source_epoch) AS age_s FROM paylist_legacy_deny_meta WHERE id = 1");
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
    $res = $conn->query("SELECT total FROM paylist_legacy_deny_total");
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
    $computed = warganet_legacy_deny_digest(array_keys($deny));
    if (!hash_equals($computed, (string)$m['digest'])) {
        throw new RuntimeException('deny-list digest tidak cocok meta');
    }
    // Audit31: generation monotonik berjangkar log append-only — meta
    // yang dipulihkan ke snapshot lama (generation lebih kecil) ditolak
    // karena MAX(log) sudah lebih besar; baris log generasi itu harus
    // sama persis dengan meta (version/digest/count).
    $logRes = $conn->query("SELECT generation, version, digest, total_count, source_epoch FROM paylist_legacy_deny_sync_log WHERE generation = " . (int)$m['generation']);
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
    $maxRes = $conn->query("SELECT MAX(generation) AS mx FROM paylist_legacy_deny_sync_log");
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


function warganet_alokasi_kode_unik_inner($conn, $rowId, $amount, &$acquired, &$ownTx) {
    $kodeUnik = null;
    $lockRes = $conn->query("SELECT GET_LOCK('paylist_kode_unik_warganet', 10) AS l");
    $lockRow = $lockRes ? $lockRes->fetch_assoc() : null;
    $gotLock = $lockRow && (int)$lockRow['l'] === 1;
    if (!$gotLock) {
        return null;
    }
    $acquired = true;
    $conn->begin_transaction();
    $ownTx = true;
    for ($attempt = 0; $attempt < 5 && $kodeUnik === null; $attempt++) {
        // Audit54: kode baris PENDING (VA Midtrans terbuat) masih
        // terpakai — kandidat matcher kini UNPAID+PENDING, jadi kode/
        // nominalnya tidak boleh diterbitkan ulang ke baris lain
        // (akan melahirkan kandidat ambigu atas nominal yang sama).
        // Audit55: sama untuk EXPIRED berkode unik (kandidat matcher
        // diperluas) — kode/nominalnya tetap terpegang selama baris
        // itu kandidat, tanpa batas umur sesuai keputusan owner.
        // Audit56 D36: EXPIRED hanya terpegang selama eligible retensi
        // atau datanya tidak terbukti (held fail-closed); retired /
        // batas terlampaui bebas kodenya (nominal pensiun tetap
        // terblokir tombstone total di bawah).
        $usedRes = $conn->query("SELECT id, tagihan, kode_unik, status, expired_at, code_retired_at, nama_mitra, merchant_id_snapshot FROM payment WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL");
        $used = []; $usedNominal = [];
        if ($usedRes) {
            while ($u = $usedRes->fetch_assoc()) { if (!paylist_d36_row_held($conn, $u)) continue; $used[(int)$u['kode_unik']] = true; $b=(int)ceil($u['tagihan']); $usedNominal[$b+(int)ceil($b*0.007)+(int)$u['kode_unik']] = true; }
        }
        $denyTotals = warganet_legacy_deny_totals($conn);
        // Audit33 — tombstone: total pensiun tidak boleh diterbitkan lagi.
        // Baca gagal = exception -> wrapper null (fail-closed).
        $tombTotals = warganet_tombstone_totals($conn);
        $candidate = null;
        for ($c = 1; $c <= 999; $c++) {
            $totalKandidat = (int)ceil($amount) + (int)ceil((int)ceil($amount) * 0.007) + $c;
            $modTotal = $totalKandidat % 1000;
            if ($modTotal >= 59 && $modTotal <= 199 && !isset($used[$c]) && !isset($usedNominal[$totalKandidat]) && !isset($denyTotals[$totalKandidat]) && !isset($tombTotals[$totalKandidat])) { $candidate = $c; break; }
        }
        if ($candidate === null) { break; }
        $midAlloc = paylist_d36_snapshot_merchant($conn, $rowId, 'allocation');
        if ($midAlloc === null) { break; }
        $upd = $conn->prepare("UPDATE payment SET kode_unik = ? WHERE id = ? AND kode_unik IS NULL");
        $upd->bind_param('ii', $candidate, $rowId);
        $upd->execute(); $klaimA57 = $upd->affected_rows; $upd->close();
        $chk = $conn->prepare("SELECT kode_unik, tagihan FROM payment WHERE id = ?");
        $chk->bind_param('i', $rowId); $chk->execute();
        $kr = $chk->get_result()->fetch_assoc(); $chk->close();
        if ($kr && $kr['kode_unik'] !== null) {
            $kodeUnik = (int)$kr['kode_unik'];
            // Audit57: generasi alokasi lahir/teramati dalam
            // transaksi alokator yang sama (append-only).
            $dasarA57 = (int)ceil((float)$kr['tagihan']);
            $nominalA57 = $dasarA57 + (int)ceil($dasarA57 * 0.007) + $kodeUnik;
            if ($klaimA57 === 1 && $kodeUnik === (int)$candidate) {
                paylist_a57_record_generation($conn, $rowId, $kodeUnik, $nominalA57, 'alloc');
            } else {
                paylist_a57_observe_generation($conn, $rowId, $kodeUnik, $nominalA57);
            }
        }
    }
    // Commit SEBELUM release: finally wrapper melepas lock sesudah ini.
    $conn->commit();
    $ownTx = false;
    return $kodeUnik;
}

// Guard reaktivasi warganet (Audit33, staging 11 Des 2026).
// Warganet TIDAK punya endpoint reaktivasi HTTP aktif di aplikasi
// (temuan Audit31 §3 — flip hanya simulasi pada fixture sendiri), jadi
// guard ini adalah fungsi pustaka yang dipakai harness + calon pemanggil
// reaktivasi, cermin guard deV2 finance/delete_income.php: di bawah
// GET_LOCK alokator yang sama, dalam satu transaksi — proforma PAID
// berkode yang totalnya kelas-lawan (mod < 59 atau >= 200, kelas
// sendiri warganet 059-199) ATAU ada di deny-list kembali UNPAID dengan
// kode dilepas, dan total lamanya ditulis sebagai tombstone.
// Freshness deny-list diverifikasi lewat warganet_legacy_deny_totals()
// (digest + generation + epoch; pelanggaran = exception = rollback,
// tanpa mutasi). Bukan PAID berkode / total kelas sendiri yang tidak
// di deny-list = ok=false tanpa mutasi (bukan late QR yang harus
// dipensiunkan). Kembalikan ['ok'=>bool,'retired_total'=>?int,
// 'retired_mod'=>?int,'error'=>?string].
function warganet_guard_reaktivasi($conn, $paymentId) {
    $res = ['ok' => false, 'retired_total' => null, 'retired_mod' => null, 'error' => null];
    $paymentId = (int)$paymentId;
    $lockRes = $conn->query("SELECT GET_LOCK('paylist_kode_unik_warganet', 10) AS l");
    $lockRow = $lockRes ? $lockRes->fetch_assoc() : null;
    if (!$lockRow || (int)$lockRow['l'] !== 1) { $res['error'] = 'GET_LOCK tidak didapat'; return $res; }
    $acquired = true;
    $ownTx = false;
    try {
        $conn->begin_transaction();
        $ownTx = true;
        $denyTotals = warganet_legacy_deny_totals($conn);
        $sel = $conn->prepare("SELECT id, tagihan, kode_unik, status FROM payment WHERE id = ? FOR UPDATE");
        $sel->bind_param('i', $paymentId);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$row) { $res['error'] = 'payment tidak ditemukan'; return $res; }
        if ($row['status'] !== 'PAID' || $row['kode_unik'] === null || (int)$row['kode_unik'] <= 0) {
            $res['error'] = 'bukan PAID berkode (tidak ada yang dipensiunkan)';
            return $res;
        }
        $base = (int)ceil((float)$row['tagihan']);
        $total = $base + (int)ceil($base * 0.007) + (int)$row['kode_unik'];
        $mod = $total % 1000;
        if ($mod >= 59 && $mod <= 199 && !isset($denyTotals[$total])) {
            $res['error'] = 'total kelas sendiri, bukan late QR';
            return $res;
        }
        $upd = $conn->prepare("UPDATE payment SET status = 'UNPAID', kode_unik = NULL WHERE id = ? AND status = 'PAID'");
        $upd->bind_param('i', $paymentId);
        if (!$upd->execute() || $upd->affected_rows !== 1) { throw new RuntimeException('reaktivasi update gagal'); }
        $upd->close();
        paylist_a57_record_generation($conn, $paymentId, (int)$row['kode_unik'], $total, 'release');
        warganet_tombstone_retire($conn, $total, 'guard-reaktivasi', 'warganet payment ' . $paymentId);
        $conn->commit();
        $ownTx = false;
        $res['ok'] = true; $res['retired_total'] = $total; $res['retired_mod'] = $mod;
        return $res;
    } catch (Throwable $e) {
        error_log('Guard reaktivasi warganet GAGAL: ' . get_class($e) . ' code=' . (int)$e->getCode());
        $res['error'] = 'guard reaktivasi gagal';
        return $res;
    } finally {
        if ($ownTx) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
        if ($acquired) { try { $conn->query("SELECT RELEASE_LOCK('paylist_kode_unik_warganet')"); } catch (Throwable $ignored) {} }
    }
}

// Penanganan exception alokator (staging, 10 Des 2026): fail-closed.
// Exception ditangkap, dicatat tanpa pesan/secret (kelas + kode saja), null
// dikembalikan. Rollback transaksi milik alokator dan RELEASE_LOCK hanya
// dilakukan di finally dan hanya untuk yang benar-benar dimiliki panggilan
// ini ($ownTx/$acquired); lock/transaksi caller tidak disentuh. Bila
// koneksi sudah mati, lock lepas sendiri di server dan kegagalan pelepasan
// diabaikan. Kode yang sempat ter-commit sebelum exception tetap utuh di
// DB; retry berikutnya membacanya, bukan kode parsial.
function warganet_alokasi_kode_unik($conn, $rowId, $amount) {
    $conn->query("SET @paylist_writer_version = 2"); // Audit57 fenced rollback
    $acquired = false;
    $ownTx = false;
    try {
        $txRes = $conn->query("SELECT @@in_transaction AS it");
        $txRow = $txRes ? $txRes->fetch_assoc() : null;
        if ($txRow && (int)$txRow['it'] === 1) {
            error_log('Alokasi kode unik warganet DITOLAK: transaksi luar aktif pada sesi yang sama, payment ' . (int)$rowId . ' tanpa kode unik');
            return null;
        }
        // Audit56 D36: sweep pensiun SEBELUM lock/transaksi alokator,
        // dalam transaksi per barisnya sendiri — tombstone ter-commit
        // sebelum kode bebas dipakai ulang, dan kegagalan alokasi
        // sesudahnya (mis. deny-list basi) tidak me-rollback pensiun.
        // Lomba sweep vs settle serial oleh kunci baris payment;
        // lomba dua alokator: sweep idempoten, alokasi serial GET_LOCK.
        paylist_d36_retire_sweep($conn);
        return warganet_alokasi_kode_unik_inner($conn, $rowId, $amount, $acquired, $ownTx);
    } catch (Throwable $e) {
        error_log('Alokasi kode unik warganet GAGAL exception: payment ' . (int)$rowId . ' ' . get_class($e) . ' code=' . (int)$e->getCode());
        return null;
    } finally {
        if ($ownTx) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
        }
        if ($acquired) {
            try { $conn->query("SELECT RELEASE_LOCK('paylist_kode_unik_warganet')"); } catch (Throwable $ignored) {}
        }
    }
}
