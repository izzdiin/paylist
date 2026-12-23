<?php
// Audit88 paritas bayarQR staging (port audit87 terintegrasi,
// dialek qris_notif_log/proforma). Produksi tidak disentuh;
// release tetap disabled tanpa config otoritas terprovisi.
// Audit84 C4 helper pencarian ikatan receipt per skema,
// dipakai otoritas release audit85 (release_authority.php)
// dengan skema PIN CONFIG + lock check-through-commit.
// Fungsi lama paylist_cross_receipt_check() /
// paylist_cross_receipt_audit_append() yang menerima
// other_db/path caller-supplied DIMATIKAN audit85: keduanya
// selalu menolak fail-closed agar tidak ada jalur bypass
// tersisa. Registry bersama tetap wajib sebelum settlement
// lintas billing otomatis tanpa review operator.

require_once __DIR__ . '/paylist_match.php'; // normalisasi bukti yang sama (dialek qris)

function paylist_cross_receipt_schema_ok($name) {
    return is_string($name)
        && preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) === 1;
}

// Cari ikatan receipt di satu skema. Mengembalikan daftar
// temuan [tabel, log_id] atau null bila tak terbaca.
function paylist_cross_receipt_find_in_schema(mysqli $db, $schema, $evidenceKey, $digits, $dialect = 'paylist') {
    if (!paylist_cross_receipt_schema_ok($schema)) return null;
    // Audit88: tabel receipt mengikuti dialek billing pemilik skema.
    $p = ($dialect === 'qris') ? 'qris_' : 'paylist_';
    $found = [];
    $checks = [
        [$p . 'evidence_bindings', 'evidence_key', $evidenceKey],
        [$p . 'manual_releases', 'evidence_key', $evidenceKey],
    ];
    if ($digits !== null && $digits !== '') {
        $checks[] = [$p . 'receipt_claims', 'receipt_ref', 'shopee:' . $digits];
        $checks[] = [$p . 'evidence_watch', 'digits', $digits];
    }
    foreach ($checks as [$table, $col, $val]) {
        try {
            $sel = $db->prepare(
                "SELECT log_id FROM `$schema`.`$table` WHERE `$col` = ? LIMIT 5"
            );
            if ($sel === false) return null;
            $sel->bind_param('s', $val);
            if (!$sel->execute()) { $sel->close(); return null; }
            $res = $sel->get_result();
            while ($row = $res->fetch_assoc()) {
                $found[] = ['table' => $table, 'log_id' => (int)$row['log_id']];
            }
            $sel->close();
        } catch (Throwable $e) {
            return null;
        }
    }
    return $found;
}

// $opts: actor, evidence, provider, paid_at, amount,
// other_db, current_log_id (0 bila belum ada), audit_log
// (path di luar webroot, boleh kosong hanya untuk uji baca;
// pelepasan lintas billing mewajibkannya di pemanggil).
function paylist_cross_receipt_check(mysqli $db, array $opts) {
    // Audit85: jalur caller-supplied dimatikan.
    return ['decision' => 'BLOCK_UNVERIFIABLE',
        'note' => 'cek caller-supplied dimatikan — gunakan otoritas release pin config (audit85)',
        'checked_at' => date('Y-m-d H:i:s')];
    $actor = mb_substr(trim((string)($opts['actor'] ?? '')), 0, 64);
    $evidence = trim((string)($opts['evidence'] ?? ''));
    $provider = paylist_release_provider_norm($opts['provider'] ?? '');
    $paidAt = trim((string)($opts['paid_at'] ?? ''));
    $amount = (int)($opts['amount'] ?? 0);
    $otherDb = trim((string)($opts['other_db'] ?? ''));
    $currentLogId = (int)($opts['current_log_id'] ?? 0);
    $out = [
        'decision' => 'BLOCK_UNVERIFIABLE',
        'actor' => $actor,
        'provider' => $provider,
        'paid_at' => $paidAt,
        'amount' => $amount,
        'other_db' => $otherDb,
        'evidence_sha256' => '',
        'found_current' => [],
        'found_other' => [],
        'note' => '',
        'checked_at' => date('Y-m-d H:i:s'),
    ];
    [$providerNorm, $evidenceKey, $err] =
        paylist_release_validate_input($actor, $evidence, $provider, $paidAt);
    $out['provider'] = $providerNorm;
    if ($err !== null) {
        $out['note'] = $err . ' — cek lintas DB ditolak (audit84 C4)';
        return $out;
    }
    if ($amount <= 0) {
        $out['note'] = 'nominal wajib positif — cek lintas DB ditolak (audit84 C4)';
        return $out;
    }
    if (!paylist_cross_receipt_schema_ok($otherDb)) {
        $out['note'] = 'DB billing lain wajib dinyatakan untuk cek receipt '
            . 'lintas DB (registry ditunda, kontrol operator) — '
            . 'pelepasan lintas billing ditahan fail-closed (audit84 C4)';
        return $out;
    }
    $out['evidence_sha256'] = hash('sha256', $evidenceKey);
    $runs = paylist_evidence_runs($evidence);
    $digits = count($runs) === 1 ? $runs[0] : null;
    $curDb = null;
    try {
        $r = $db->query('SELECT DATABASE() AS d');
        $curDb = $r ? (string)($r->fetch_assoc()['d'] ?? '') : '';
    } catch (Throwable $e) { $curDb = ''; }
    if ($curDb === '' || $curDb === $otherDb) {
        $out['note'] = 'DB saat ini / DB lain tidak terbukti berbeda — '
            . 'cek lintas DB ditolak (audit84 C4)';
        return $out;
    }
    $out['current_db'] = $curDb;
    $foundCur = paylist_cross_receipt_find_in_schema($db, $curDb, $evidenceKey, $digits);
    $foundOther = paylist_cross_receipt_find_in_schema($db, $otherDb, $evidenceKey, $digits);
    if ($foundCur === null || $foundOther === null) {
        $out['note'] = 'tabel receipt salah satu DB tidak terbaca — '
            . 'pelepasan lintas billing ditahan fail-closed (audit84 C4)';
        return $out;
    }
    // Ikatan milik log ini sendiri di DB ini = retry, bukan blokir.
    $foundCurOther = array_values(array_filter($foundCur, function ($f) use ($currentLogId) {
        return $currentLogId <= 0 || (int)$f['log_id'] !== $currentLogId;
    }));
    $out['found_current'] = $foundCurOther;
    $out['found_other'] = $foundOther;
    if (!empty($foundOther)) {
        $out['decision'] = 'BLOCK_OTHER_DB';
        $out['note'] = 'receipt sudah terikat di billing lain — '
            . 'kredit kedua ditolak, karantina kepemilikan ambigu (audit84 C4)';
        return $out;
    }
    if (!empty($foundCurOther)) {
        $out['decision'] = 'BLOCK_CURRENT_DB';
        $out['note'] = 'receipt sudah terikat log lain di billing ini — '
            . 'kredit kedua ditolak (audit84 C4)';
        return $out;
    }
    $out['decision'] = 'ALLOW_OPERATOR_SINGLE';
    $out['note'] = 'receipt belum terikat di kedua DB; pelepasan hanya oleh '
        . 'otoritas tunggal operator ini dengan bukti provider independen '
        . 'dan audit durabel (audit84 C4)';
    return $out;
}

// Catat keputusan ke audit log JSONL di luar webroot
// (hash receipt saja, tanpa referensi mentah/secret).
// Mengembalikan true hanya bila baris benar-benar tertulis.
function paylist_cross_receipt_audit_append($path, array $decision) {
    // Audit85: path caller-supplied dimatikan; audit hanya
    // path tetap config otoritas release dengan fsync.
    return false;
    $path = trim((string)$path);
    if ($path === '') return false;
    $line = json_encode([
        'checked_at' => $decision['checked_at'] ?? date('Y-m-d H:i:s'),
        'actor' => $decision['actor'] ?? '',
        'decision' => $decision['decision'] ?? '',
        'provider' => $decision['provider'] ?? '',
        'paid_at' => $decision['paid_at'] ?? '',
        'amount' => (int)($decision['amount'] ?? 0),
        'current_db' => $decision['current_db'] ?? '',
        'other_db' => $decision['other_db'] ?? '',
        'evidence_sha256' => $decision['evidence_sha256'] ?? '',
        'found_current' => $decision['found_current'] ?? [],
        'found_other' => $decision['found_other'] ?? [],
    ], JSON_UNESCAPED_SLASHES) . "\n";
    $fh = @fopen($path, 'ab');
    if ($fh === false) return false;
    $ok = flock($fh, LOCK_EX) && fwrite($fh, $line) === strlen($line);
    if ($ok) fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return (bool)$ok;
}
