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
    $meta = $conn->query("SELECT version, generation, digest, total_count, source_epoch, TIMESTAMPDIFF(SECOND, synced_at, NOW()) AS age_s FROM paylist_legacy_deny_meta WHERE id = 1");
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
    if ($age === null || $age < 0 || $age > 86400) {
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
        $usedRes = $conn->query("SELECT tagihan, kode_unik FROM payment WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL");
        $used = []; $usedNominal = [];
        if ($usedRes) {
            while ($u = $usedRes->fetch_assoc()) { $used[(int)$u['kode_unik']] = true; $b=(int)ceil($u['tagihan']); $usedNominal[$b+(int)ceil($b*0.007)+(int)$u['kode_unik']] = true; }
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
        $upd = $conn->prepare("UPDATE payment SET kode_unik = ? WHERE id = ? AND kode_unik IS NULL");
        $upd->bind_param('ii', $candidate, $rowId);
        $upd->execute(); $upd->close();
        $chk = $conn->prepare("SELECT kode_unik FROM payment WHERE id = ?");
        $chk->bind_param('i', $rowId); $chk->execute();
        $kr = $chk->get_result()->fetch_assoc(); $chk->close();
        if ($kr && $kr['kode_unik'] !== null) { $kodeUnik = (int)$kr['kode_unik']; }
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
    $acquired = false;
    $ownTx = false;
    try {
        $txRes = $conn->query("SELECT @@in_transaction AS it");
        $txRow = $txRes ? $txRes->fetch_assoc() : null;
        if ($txRow && (int)$txRow['it'] === 1) {
            error_log('Alokasi kode unik warganet DITOLAK: transaksi luar aktif pada sesi yang sama, payment ' . (int)$rowId . ' tanpa kode unik');
            return null;
        }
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
