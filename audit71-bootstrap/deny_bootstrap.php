<?php
// Audit71 item 2 — bootstrap/refresh/status deny + merchant mapping,
// final untuk kedua billing. PHP >= 7.4 (tanpa sintaks > 7.4).
//
// Prinsip (review 7752367061 + keputusan owner 7752473437):
// - Snapshot otoritatif dari billing seberang; tidak ada fabrikasi
//   kosong. Snapshot kosong hanya sah bila ekspor otoritatif
//   membuktikan eligible kelas lawan nol (count 0 + digest sha256
//   string kosong + epoch segar + source_billing persis).
// - TTL dihitung dari UMUR SUMBER (now - source_epoch), bukan dari
//   synced_at/timestamp impor: snapshot lama yang baru diimpor tidak
//   mendapat TTL baru. synced_at hanya jejak audit impor.
// - Bootstrap atomik satu transaksi di bawah GET_LOCK alokator yang
//   sama, pada koneksi yang sama: meta+total+log lahir bersama.
//   Dua keadaan awal yang sah: meta hilang (seed warganet) -> gen 1;
//   meta seed persis gen1/epoch1/count0/digest-kosong (seed v2New)
//   -> CAS ke gen 2. Keadaan lain ditolak (pakai refresh CAS).
// - Refresh memakai sync resmi yang sudah ada (CAS generation +
//   epoch monotonik + log append-only, GET_LOCK koneksi sama).
//   Epoch sama + digest sama = no-op idempoten tanpa tulis (refresh
//   tumpang tindih aman); epoch sama digest beda ditolak.
// - Stale fail-closed: umur sumber > 86400 atau < -300 ditolak di
//   validasi, status, dan patch reader (lihat patch-reader-ttl-*.diff).
// - Merchant: satu merchant + satu alias terbuka per label nyata,
//   idempoten, tanpa fallback lintas tenant, tanpa menyentuh baris
//   legacy. Label kosong hanya memetakan __default__ untuk kohort
//   historis yang dinyatakan eksplisit pemanggil; label kosong masa
//   depan = null fail-closed (tidak diam-diam default).
// - Tidak mengirim WA/email apa pun. Cron refresh 6 jam hanya
//   mencatat baris status + exit code.

function a71_profile($name) {
    if ($name === 'warganet') {
        return [
            'name' => 'warganet',
            'lock' => 'paylist_kode_unik_warganet',
            'expected_source' => 'v2new-prod',
            'mod_min' => 59, 'mod_max' => 199,
            'sync_fn' => 'warganet_legacy_deny_sync',
            'create_fn' => 'paylist_d36_create_merchant',
            'resolve_fn' => 'paylist_d36_resolve_merchant_id',
        ];
    }
    if ($name === 'v2new') {
        return [
            'name' => 'v2new',
            'lock' => 'paylist_kode_unik_v2new',
            'expected_source' => 'warganet-prod',
            'mod_min' => 200, 'mod_max' => 999,
            'sync_fn' => 'qris_legacy_deny_sync',
            'create_fn' => 'qris_d36_create_merchant',
            'resolve_fn' => 'qris_d36_resolve_merchant_id',
        ];
    }
    return null;
}

function a71_digest(array $totals) {
    $t = array_map('intval', $totals);
    sort($t, SORT_NUMERIC);
    return hash('sha256', implode(',', array_map('strval', $t)));
}

// Validasi snapshot sebelum tulis apa pun. $expectedSource default
// label produksi profil; override hanya untuk rehearsal staging dan
// wajib dinyatakan eksplisit pemanggil (CLI menggerbanginya dengan
// env A71_ALLOW_STAGING_SOURCE=1).
function a71_validate_snapshot(array $profile, array $snap, $nowEpoch = null, $expectedSource = null) {
    $expected = $expectedSource === null ? $profile['expected_source'] : $expectedSource;
    if (!isset($snap['source_billing']) || $snap['source_billing'] !== $expected) {
        return 'source_billing bukan ' . $expected;
    }
    if (!isset($snap['epoch']) || (!is_int($snap['epoch']) && !(is_string($snap['epoch']) && ctype_digit($snap['epoch'])))) {
        return 'epoch hilang';
    }
    $epoch = (int)$snap['epoch'];
    if ($epoch < 1) return 'epoch tidak valid';
    $now = $nowEpoch === null ? time() : (int)$nowEpoch;
    $sourceAge = $now - $epoch;
    if ($sourceAge < -300) return 'epoch masa depan';
    if ($sourceAge > 86400) return 'snapshot sumber basi >24 jam (umur sumber)';
    if (!isset($snap['totals']) || !is_array($snap['totals'])) return 'totals hilang';
    $clean = [];
    foreach ($snap['totals'] as $t) {
        if (!is_int($t) && !(is_string($t) && ctype_digit($t))) return 'total bukan int';
        $t = (int)$t;
        if ($t <= 0) return 'total tidak valid';
        $mod = $t % 1000;
        if ($mod < $profile['mod_min'] || $mod > $profile['mod_max']) {
            return 'mod di luar kelas deny ' . $profile['name'];
        }
        if (isset($clean[$t])) return 'total duplikat';
        $clean[$t] = true;
    }
    $totals = array_keys($clean);
    sort($totals, SORT_NUMERIC);
    if (!isset($snap['count']) || (int)$snap['count'] !== count($totals)) return 'count tidak cocok';
    if (!isset($snap['digest']) || !hash_equals(a71_digest($totals), (string)$snap['digest'])) {
        return 'digest tidak cocok';
    }
    return null;
}

function a71_meta($conn) {
    $r = $conn->query("SELECT version,generation,source_epoch,total_count,digest,source,synced_at,UNIX_TIMESTAMP() AS now_epoch FROM paylist_legacy_deny_meta WHERE id=1");
    if ($r === false) return false;
    $m = $r->fetch_assoc();
    $r->free();
    return $m; // null bila meta hilang
}

function a71_is_seed_meta($m) {
    return $m !== null && $m !== false
        && (int)$m['version'] === 1 && (int)$m['generation'] === 1
        && (int)$m['source_epoch'] === 1 && (int)$m['total_count'] === 0
        && hash_equals(hash('sha256', ''), (string)$m['digest']);
}

// Bootstrap atomik. GET_LOCK + transaksi pada koneksi yang sama.
function a71_deny_bootstrap($conn, array $profile, array $snap, $source, $note, $expectedSource = null) {
    $res = ['ok' => false, 'generation' => null, 'version' => null, 'digest' => null, 'error' => null];
    $err = a71_validate_snapshot($profile, $snap, null, $expectedSource);
    if ($err !== null) { $res['error'] = 'snapshot tidak valid: ' . $err; return $res; }
    $totals = array_map('intval', $snap['totals']);
    sort($totals, SORT_NUMERIC);
    $digest = a71_digest($totals);
    $epoch = (int)$snap['epoch'];
    $tx = $conn->query("SELECT @@in_transaction AS it");
    $txRow = $tx ? $tx->fetch_assoc() : null;
    if ($txRow && (int)$txRow['it'] === 1) { $res['error'] = 'transaksi luar aktif'; return $res; }
    $lockRes = $conn->query("SELECT GET_LOCK('" . $profile['lock'] . "', 10) AS l");
    $lockRow = $lockRes ? $lockRes->fetch_assoc() : null;
    if (!$lockRow || (int)$lockRow['l'] !== 1) { $res['error'] = 'GET_LOCK tidak didapat'; return $res; }
    $ownTx = false;
    try {
        $conn->begin_transaction();
        $ownTx = true;
        $now = $conn->query("SELECT NOW() AS n")->fetch_assoc()['n'];
        $m = $conn->query("SELECT version,generation,source_epoch,total_count,digest FROM paylist_legacy_deny_meta WHERE id=1 FOR UPDATE")->fetch_assoc();
        $nTotal = (int)$conn->query("SELECT COUNT(*) c FROM paylist_legacy_deny_total")->fetch_assoc()['c'];
        $nLog = (int)$conn->query("SELECT COUNT(*) c FROM paylist_legacy_deny_sync_log")->fetch_assoc()['c'];
        if ($m === null) {
            if ($nTotal !== 0 || $nLog !== 0) {
                $res['error'] = 'total/log tidak kosong tanpa meta — keadaan tidak konsisten, bootstrap ditolak';
                return $res;
            }
            $gen = 1; $ver = 1;
            $ins = $conn->prepare("INSERT INTO paylist_legacy_deny_meta (id,version,synced_at,source,total_count,digest,generation,source_epoch,note) VALUES (1,1,?,?,?,?,1,?,?)");
            $tc = count($totals);
            $ins->bind_param('ssisis', $now, $source, $tc, $digest, $epoch, $note);
            if (!$ins->execute()) throw new RuntimeException('meta bootstrap gagal');
            $ins->close();
        } elseif (a71_is_seed_meta($m)) {
            if ($nTotal !== 0 || $nLog !== 1) {
                $res['error'] = 'meta seed tetapi total/log tidak persis seed — bootstrap ditolak';
                return $res;
            }
            $gen = 2; $ver = 2;
            $tc = count($totals);
            $upd = $conn->prepare("UPDATE paylist_legacy_deny_meta SET version=2,generation=2,synced_at=?,source=?,total_count=?,digest=?,source_epoch=?,note=? WHERE id=1 AND generation=1 AND source_epoch=1 AND total_count=0");
            $upd->bind_param('ssisis', $now, $source, $tc, $digest, $epoch, $note);
            if (!$upd->execute() || $upd->affected_rows !== 1) throw new RuntimeException('meta seed CAS gagal');
            $upd->close();
        } else {
            $res['error'] = 'meta sudah terinisialisasi — bootstrap ditolak, pakai refresh CAS';
            return $res;
        }
        $it = $conn->prepare("INSERT INTO paylist_legacy_deny_total (total,note) VALUES (?,?)");
        $denyNote = 'bootstrap-a71-gen' . $gen;
        foreach ($totals as $t) {
            $it->bind_param('is', $t, $denyNote);
            if (!$it->execute()) throw new RuntimeException('total bootstrap gagal');
        }
        $it->close();
        $tc = count($totals);
        $log = $conn->prepare("INSERT INTO paylist_legacy_deny_sync_log (generation,source_epoch,version,digest,total_count,synced_at,source,note) VALUES (?,?,?,?,?,?,?,?)");
        $log->bind_param('iiisisss', $gen, $epoch, $ver, $digest, $tc, $now, $source, $note);
        if (!$log->execute()) throw new RuntimeException('log bootstrap gagal');
        $log->close();
        $conn->commit();
        $ownTx = false;
        $res['ok'] = true; $res['generation'] = $gen; $res['version'] = $ver; $res['digest'] = $digest;
        return $res;
    } catch (Throwable $e) {
        error_log('Deny bootstrap ' . $profile['name'] . ' GAGAL: ' . get_class($e) . ' code=' . (int)$e->getCode());
        $res['error'] = 'bootstrap deny gagal';
        return $res;
    } finally {
        if ($ownTx) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
        try { $conn->query("SELECT RELEASE_LOCK('" . $profile['lock'] . "')"); } catch (Throwable $ignored) {}
    }
}

// Refresh berkala (cron 6 jam). Meta hilang/seed -> bootstrap;
// selain itu sync resmi CAS. Sumber basi/tidak tersedia = tidak
// menulis = menua -> fail-closed. Dilarang bump synced_at saja.
function a71_deny_refresh($conn, array $profile, array $snap, $source, $note, $expectedSource = null) {
    $err = a71_validate_snapshot($profile, $snap, null, $expectedSource);
    if ($err !== null) {
        return ['ok' => false, 'generation' => null, 'version' => null, 'digest' => null,
                'error' => 'snapshot tidak valid: ' . $err];
    }
    $m = a71_meta($conn);
    if ($m === false) {
        return ['ok' => false, 'generation' => null, 'version' => null, 'digest' => null,
                'error' => 'meta tidak terbaca'];
    }
    if ($m === null || a71_is_seed_meta($m)) {
        return a71_deny_bootstrap($conn, $profile, $snap, $source, $note, $expectedSource);
    }
    $epoch = (int)$snap['epoch'];
    $curEpoch = (int)$m['source_epoch'];
    $digest = a71_digest(array_map('intval', $snap['totals']));
    if ($epoch === $curEpoch && hash_equals((string)$m['digest'], $digest)) {
        return ['ok' => true, 'noop' => true, 'generation' => (int)$m['generation'],
                'version' => (int)$m['version'], 'digest' => $digest, 'error' => null];
    }
    if ($epoch <= $curEpoch) {
        return ['ok' => false, 'generation' => (int)$m['generation'], 'version' => (int)$m['version'],
                'digest' => (string)$m['digest'],
                'error' => 'source epoch tidak lebih baru (sumber ' . $epoch . ', tersimpan ' . $curEpoch . ') — ditolak tanpa tulis'];
    }
    $syncFn = $profile['sync_fn'];
    return $syncFn($conn, array_map('intval', $snap['totals']), $source, $note,
                   (int)$m['generation'], $epoch);
}

// Status operator read-only. Umur = umur SUMBER. Exit 0 FRESH,
// 1 WARN (>12 jam), 2 STALE/INVALID. Tidak mengirim apa pun.
function a71_deny_status($conn, array $profile) {
    $m = a71_meta($conn);
    if ($m === false) return ['state' => 'INVALID', 'reason' => 'meta-tidak-terbaca', 'exit' => 2];
    if ($m === null) return ['state' => 'INVALID', 'reason' => 'meta-hilang', 'exit' => 2];
    if (a71_is_seed_meta($m)) return ['state' => 'INVALID', 'reason' => 'meta-seed-belum-bootstrap', 'exit' => 2];
    $sourceAge = (int)$m['now_epoch'] - (int)$m['source_epoch'];
    // Konsistensi isi: count + digest hitung ulang + log generasi.
    $r = $conn->query("SELECT total FROM paylist_legacy_deny_total ORDER BY total ASC");
    if ($r === false) return ['state' => 'INVALID', 'reason' => 'total-tidak-terbaca', 'exit' => 2];
    $totals = [];
    while ($x = $r->fetch_assoc()) $totals[] = (int)$x['total'];
    $r->free();
    if (count($totals) !== (int)$m['total_count'] || !hash_equals(a71_digest($totals), (string)$m['digest'])) {
        return ['state' => 'INVALID', 'reason' => 'isi-tidak-cocok-meta', 'exit' => 2];
    }
    $lr = $conn->query("SELECT generation,version,digest,total_count,source_epoch FROM paylist_legacy_deny_sync_log WHERE generation=" . (int)$m['generation']);
    $log = $lr ? $lr->fetch_assoc() : null;
    if (!$log || (int)$log['version'] !== (int)$m['version']
        || (int)$log['total_count'] !== (int)$m['total_count']
        || !hash_equals((string)$log['digest'], (string)$m['digest'])
        || (int)$log['source_epoch'] !== (int)$m['source_epoch']) {
        return ['state' => 'INVALID', 'reason' => 'log-generasi-tidak-cocok', 'exit' => 2];
    }
    $state = ($sourceAge < -300 || $sourceAge > 86400) ? 'STALE' : ($sourceAge > 43200 ? 'WARN' : 'FRESH');
    return ['state' => $state, 'source_age_s' => $sourceAge,
            'generation' => (int)$m['generation'], 'version' => (int)$m['version'],
            'source_epoch' => (int)$m['source_epoch'], 'count' => (int)$m['total_count'],
            'source' => $m['source'], 'synced_at' => $m['synced_at'],
            'digest12' => substr((string)$m['digest'], 0, 12),
            'exit' => $state === 'FRESH' ? 0 : ($state === 'WARN' ? 1 : 2)];
}

// Ekspor snapshot otoritatif dari billing SUMBER (read-only, satu
// transaksi). $sourceName = 'warganet'|'v2new' (billing pemilik
// data); hasil untuk deny billing seberang. Epoch = waktu snapshot
// sumber (UNIX_TIMESTAMP DB sumber di dalam transaksi yang sama).
function a71_export_snapshot($conn, $sourceName, $sourceLabel) {
    $conn->query("SET TRANSACTION READ ONLY");
    $conn->begin_transaction();
    try {
        $epoch = (int)$conn->query("SELECT UNIX_TIMESTAMP() AS e")->fetch_assoc()['e'];
        $totals = [];
        if ($sourceName === 'v2new') {
            $r = $conn->query("SELECT tagihan,addon,biaya_instalasi,pajak,diskon,total_tagihan,kode_unik FROM proforma WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL");
            while ($x = $r->fetch_assoc()) {
                $base = ((float)$x['total_tagihan'] > 0) ? (float)$x['total_tagihan']
                    : (float)$x['tagihan'] + (float)$x['addon'] + (float)$x['biaya_instalasi']
                      + (float)$x['pajak'] - (float)$x['diskon'];
                $b = (int)ceil($base);
                $total = $b + (int)ceil($b * 0.007) + (int)$x['kode_unik'];
                $mod = $total % 1000;
                if ($mod >= 59 && $mod <= 199) $totals[] = $total; // kelas deny warganet
            }
        } elseif ($sourceName === 'warganet') {
            $r = $conn->query("SELECT tagihan,kode_unik FROM payment WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL");
            while ($x = $r->fetch_assoc()) {
                $b = (int)ceil((float)$x['tagihan']);
                $total = $b + (int)ceil($b * 0.007) + (int)$x['kode_unik'];
                $mod = $total % 1000;
                if ($mod >= 200 && $mod <= 999) $totals[] = $total; // kelas deny v2New
            }
        } else {
            throw new InvalidArgumentException('sourceName tidak dikenal');
        }
        $conn->commit();
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        throw $e;
    }
    $totals = array_values(array_unique($totals));
    sort($totals, SORT_NUMERIC);
    return ['source_billing' => $sourceLabel, 'epoch' => $epoch,
            'count' => count($totals), 'digest' => a71_digest($totals), 'totals' => $totals];
}

// Merchant mapping idempoten: satu merchant + satu alias terbuka per
// label nyata. Label yang sudah resolve tidak dibuat ulang; alias
// terbuka >1 atau resolve berubah = gagal keras (tanpa tulis lanjut).
// Tidak menyentuh tabel legacy (router/payment/proforma).
function a71_merchant_ensure($conn, array $profile, array $labels, $provenance) {
    $resolveFn = $profile['resolve_fn'];
    $createFn = $profile['create_fn'];
    $out = [];
    foreach ($labels as $label) {
        $mid = $resolveFn($conn, $label);
        $created = false;
        if ($mid === null) {
            $mid = $createFn($conn, $label, $provenance);
            $created = true;
            if (!is_string($mid) || $mid === '') {
                return ['ok' => false, 'error' => 'create merchant gagal untuk label ' . $label, 'map' => $out];
            }
        }
        if ($resolveFn($conn, $label) !== $mid) {
            return ['ok' => false, 'error' => 'resolve tidak stabil untuk label ' . $label, 'map' => $out];
        }
        $st = $conn->prepare("SELECT COUNT(*) c FROM paylist_merchant_alias WHERE merchant_id=? AND valid_to_utc IS NULL");
        $st->bind_param('s', $mid);
        $st->execute();
        $st->bind_result($n);
        $st->fetch();
        $n = (int)$n;
        $st->close();
        if ($n !== 1) {
            return ['ok' => false, 'error' => 'alias terbuka bukan tepat 1 untuk label ' . $label . ' (' . $n . ')', 'map' => $out];
        }
        $out[$label] = ['merchant_id' => $mid, 'created' => $created];
    }
    return ['ok' => true, 'error' => null, 'map' => $out];
}

// Resolusi label dengan kebijakan kohort historis eksplisit:
// - label bernama: resolve resmi (null = fail-closed, tanpa fallback)
// - label kosong/NULL/spasi: '__default__' HANYA bila pemanggil
//   menyatakan kohort historis terverifikasi (warganet pra-mitra:
//   35 NULL + 14 kosong UNPAID, klarifikasi owner 7752443669);
//   selain itu null. Label historis tidak diubah (tanpa backfill).
function a71_resolve_label($conn, array $profile, $label, $historicalCohort) {
    if ($label === null || trim((string)$label) === '') {
        return $historicalCohort ? '__default__' : null;
    }
    $resolveFn = $profile['resolve_fn'];
    return $resolveFn($conn, $label);
}
