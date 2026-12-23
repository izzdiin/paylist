<?php
// Audit44 P1 migrasi outbox source v3 FAIL-CLOSED (perbaikan atas
// feedback re-audit ChatGPT Audit42/43, 13 Des 2026, PARTIAL /
// RELEASE HOLD). Menggantikan versi audit42 (SHA e7a7eab9...).
// Cacat versi lama yang diperbaiki:
//   1. ck() menghitung gagal tanpa berhenti -> kini must()
//      (precondition/invarian wajib: gagal = abort seketika,
//      sebelum mutasi berikutnya) dipisah tegas dari info()
//      (assertion informasional: tidak pernah menggerbangi).
//   2. Probe HTTP hanya cek status di sebagian titik -> kini
//      SETIAP probe wajib status 503 DAN marker C2_FENCE di body.
//   3. Definisi indeks pengganti salah bisa tetap DROP unique
//      lama -> kini definisi persis (NON_UNIQUE=0, urutan kolom,
//      BTREE, tanpa prefix) divalidasi sebagai precondition
//      SEBELUM mutasi apa pun dan divalidasi ulang tepat
//      sebelum DROP, semua di bawah lock yang sama.
//   4. Fingerprint mismatch tidak menghentikan DDL -> digest
//      kini must() sesudah tiap DDL; mismatch = abort.
//   5. CRC agregat mengecualikan payload -> digest kriptografis
//      SHA-256 deterministik per baris atas SEMUA kolom antrean
//      yang ada (termasuk payload mentah), encoding
//      length-prefixed, NULL dibedakan dari string kosong;
//      source disintesis 'qris' sebelum kolom ditambah agar
//      digest sebelum/sesudah dapat dibandingkan persis.
//   6. finally membersihkan fence sesudah migrasi parsial ->
//      fence KOTOR persisten: sesudah DDL pertama dicoba
//      (sukses atau hasil tak pasti) kegagalan apa pun TIDAK
//      menghapus fence; fence ditulis ulang state=dirty +
//      token + digest baseline + langkah terakhir. Fence hanya
//      dicabut sesudah pemulihan terverifikasi lewat
//      --mode=recover --fence-token=<token> yang mengkonvergen
//      skema dan membuktikan digest == baseline fence.
//      Kegagalan SEBELUM mutasi (precondition/probe/drain)
//      membersihkan fence sendiri: belum ada mutasi parsial.
//   7. Marker sukses bisa tercetak walau assertion gagal ->
//      MIGRATE-OUTBOX-V3-OK hanya dicetak bila semua must()
//      lulus; exit 0 hanya bersama marker itu.
// Eksklusi writer: LOCK TABLES WRITE dipegang TERUS dari baseline
// sampai verifikasi akhir, termasuk melintasi semua ALTER (diuji
// empiris MariaDB staging audit44: lock bertahan melintasi ALTER,
// writer konkuren gagal 1205 di tiap fase). Tidak ada celah
// unlock/DDL. Urutan DDL crash-safe: ADD kolom -> ADD unique baru
// terverifikasi persis -> DROP unique lama; tiap langkah
// idempotent dari 4 keadaan antara yang dikenal; keadaan skema
// lain (indeks malformed, enum salah, unique tak dikenal) =
// precondition gagal, abort sebelum mutasi.
// Quiescence: GET_LOCK migrasi eksklusif + fence C2_FENCE
// eksklusif bertoken (milik pihak lain ditolak, tidak ditimpa)
// + probe HTTP nyata 503+C2_FENCE sebelum lock, sebelum tiap
// DDL, dan sebelum unlock akhir (tabel live wajib probe; tabel
// uji wajib bila URL diberikan) + drain via LOCK TABLES WRITE
// ber-timeout (writer aktif = abort sebelum mutasi).
// Mode: migrate|verify|recover. verify tanpa DDL, skema akhir
// wajib persis. recover hanya untuk fence dirty bertoken cocok.
// Tabel uji a44_outbox_mig_test wajib --fence-dir di /tmp;
// hook tes (--pause-seconds, --inject-*) hanya tabel uji.
// Exit: 0 ok+marker | 1 abort bersih pra-mutasi | 2 argumen/
// whitelist | 3 abort fence kotor persisten | 4 GET_LOCK sibuk.
mysqli_report(MYSQLI_REPORT_OFF);
require '/var/www/html/db_config.php';
$db = $conn;
$opt = ['table' => 'paylist_effect_outbox', 'mode' => 'migrate',
        'fence-dir' => '/var/www/html/paylist', 'http-probe-url' => '',
        'drain-timeout' => '30', 'fence-token' => '',
        'pause-seconds' => '0', 'inject-fail-after-ddl' => '0',
        'inject-mutate-payload-after-ddl' => '0'];
foreach ($argv as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m) && isset($opt[$m[1]])) $opt[$m[1]] = $m[2];
}
$table = $opt['table'];
$isLive = ($table === 'paylist_effect_outbox');
$reject = function ($msg) { echo "DITOLAK: $msg\n"; exit(2); };
if (!preg_match('/^(paylist_effect_outbox|a44_outbox_mig_test)$/', $table)) $reject("tabel tidak di whitelist: $table");
if (!in_array($opt['mode'], ['migrate', 'verify', 'recover'], true)) $reject('mode harus migrate|verify|recover');
if (!$isLive && strpos($opt['fence-dir'], '/tmp/') !== 0) $reject('tabel uji wajib --fence-dir di /tmp');
if ($isLive && $opt['http-probe-url'] === '') $reject('tabel live wajib --http-probe-url endpoint notify (probe nyata, bukan flag)');
if ($opt['mode'] === 'recover' && !preg_match('/^[0-9a-f]{32}$/', $opt['fence-token'])) $reject('recover wajib --fence-token 32 hex dari fence kotor');
$testHooks = (int)$opt['pause-seconds'] > 0 || (int)$opt['inject-fail-after-ddl'] > 0
    || (int)$opt['inject-mutate-payload-after-ddl'] > 0;
if ($testHooks && $isLive) $reject('hook tes hanya tabel uji');

$mustPass = 0; $mustFail = 0; $infoPass = 0; $infoFail = 0;
class MigAbort extends RuntimeException {}
// Invarian wajib: gagal = abort seketika, tidak ada mutasi lanjut.
function must($label, $cond) {
    global $mustPass, $mustFail;
    if ($cond) { $mustPass++; echo "PASS(must): $label\n"; }
    else { $mustFail++; echo "FAIL(must): $label\n"; throw new MigAbort("invarian wajib gagal: $label"); }
}
// Informasional: dicatat, tidak pernah menggerbangi keputusan.
function info($label, $cond) {
    global $infoPass, $infoFail;
    if ($cond) { $infoPass++; echo "INFO-ok: $label\n"; }
    else { $infoFail++; echo "INFO-tidak: $label (informasional, bukan gerbang)\n"; }
}
function cols_of($db, $t) {
    $r = $db->query("SHOW COLUMNS FROM `$t`");
    if (!$r) throw new MigAbort('SHOW COLUMNS gagal: ' . $db->error);
    $c = [];
    while ($row = $r->fetch_assoc()) $c[$row['Field']] = $row;
    return $c;
}
function idx_of($db, $t) {
    $r = $db->query("SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE "
        . "FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t' "
        . "ORDER BY INDEX_NAME, SEQ_IN_INDEX");
    if (!$r) throw new MigAbort('STATISTICS gagal: ' . $db->error);
    $i = [];
    while ($row = $r->fetch_assoc()) {
        $n = $row['INDEX_NAME'];
        $i[$n]['non_unique'] = (int)$row['NON_UNIQUE'];
        $i[$n]['index_type'] = $row['INDEX_TYPE'];
        $i[$n]['cols'][] = $row['COLUMN_NAME'];
        $i[$n]['sub_part'][] = $row['SUB_PART'] === null ? null : (int)$row['SUB_PART'];
    }
    return $i;
}
// Definisi indeks persis: unik, urutan kolom persis, BTREE, tanpa prefix.
function idx_exact($idx, $name, $cols) {
    $u = $idx[$name] ?? null;
    return $u !== null && $u['non_unique'] === 0 && $u['cols'] === $cols
        && strtoupper((string)$u['index_type']) === 'BTREE'
        && $u['sub_part'] === array_fill(0, count($cols), null);
}
// Digest SHA-256 deterministik per baris, semua kolom baseline
// (source disintesis 'qris' bila kolom belum ada), urut id.
function queue_digest($db, $t, $fieldList) {
    $sel = [];
    foreach ($fieldList as $f) $sel[] = ($f === 'source' && !column_exists($db, $t, 'source'))
        ? "'qris' AS source" : "`$f`";
    $r = $db->query("SELECT " . implode(',', $sel) . " FROM `$t` ORDER BY id");
    if (!$r) throw new MigAbort('digest SELECT gagal: ' . $db->error);
    $agg = hash_init('sha256'); $n = 0;
    while ($row = $r->fetch_assoc()) {
        $h = hash_init('sha256');
        foreach ($fieldList as $f) {
            $v = $row[$f];
            hash_update($h, $f . "\x00" . ($v === null ? "N\x00" : 'V' . strlen((string)$v) . ':' . (string)$v . "\x00"));
        }
        hash_update($agg, hash_final($h, true));
        $n++;
    }
    hash_update($agg, 'count=' . $n);
    return [hash_final($agg), $n];
}
function column_exists($db, $t, $c) {
    $r = $db->query("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t' AND COLUMN_NAME='$c'");
    return $r && (int)$r->fetch_assoc()['n'] === 1;
}
function http_probe($url, $label) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5,
        CURLOPT_CUSTOMREQUEST => 'GET']);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    echo "probe HTTP [$label]: code=$code body=" . substr((string)$body, 0, 120) . ($err ? " curl_err=$err" : '') . "\n";
    // Status DAN marker wajib, di setiap probe, tanpa kecuali.
    must("probe HTTP $label status 503", $code === 503);
    must("probe HTTP $label marker C2_FENCE di body", is_string($body) && strpos($body, 'C2_FENCE') !== false);
}
function fence_write($file, $kv) {
    $s = '';
    foreach ($kv as $k => $v) $s .= "$k=$v\n";
    if (file_put_contents($file, $s, LOCK_EX) === false) throw new MigAbort('tulis fence gagal');
}
function fence_read($file) {
    $c = @file_get_contents($file);
    if ($c === false) return null;
    $kv = [];
    foreach (preg_split('/\r?\n/', trim($c)) as $line) {
        if (preg_match('/^([a-z_]+)=(.*)$/', $line, $m)) $kv[$m[1]] = $m[2];
    }
    return $kv;
}

// 1. GET_LOCK migrasi eksklusif (migrasi kedua ditolak, fence utuh).
$lk = $db->query("SELECT GET_LOCK('paylist_outbox_migration', 0) l");
if (!$lk || (int)$lk->fetch_assoc()['l'] !== 1) {
    echo "ABORT: GET_LOCK migrasi sibuk (migrasi lain berjalan)\n";
    echo "HASIL MIGV3 table=$table mode={$opt['mode']}: MUST $mustPass/$mustFail INFO $infoPass/$infoFail\n";
    exit(4);
}

$fenceFile = rtrim($opt['fence-dir'], '/') . '/C2_FENCE';
$mode = $opt['mode'];
$token = $mode === 'recover' ? $opt['fence-token'] : bin2hex(random_bytes(16));
$fenceOwned = false;   // fence ini milik run ini (token cocok)
$locked = false;
$ddlAttempted = 0;     // >0 => kegagalan = fence kotor persisten
$ddlDone = 0;
$lastStep = 'start';
$baselineDigest = null; $baselineCount = null;
$exitCode = 0;
// Recover mewarisi fence kotor: kegagalan recover apa pun
// (termasuk pra-DDL) TIDAK pernah membersihkan fence itu.
$dirty = ($mode === 'recover');
$pause = function ($phase) use ($opt) {
    $s = (int)$opt['pause-seconds'];
    echo "PHASE $phase" . ($s > 0 ? " pause {$s}dtk (lock dipegang)" : '') . "\n";
    flush();
    if ($s > 0) sleep($s);
};
try {
    // 2. Fence: buat eksklusif (migrate/verify) atau ambil alih
    //    fence kotor bertoken cocok (recover). Milik pihak lain
    //    selalu ditolak dan tidak pernah ditimpa/dihapus.
    if ($mode === 'recover') {
        $kv = fence_read($fenceFile);
        must('recover: fence kotor ada', $kv !== null);
        must('recover: fence milik migrasi ini (owner+token+tabel cocok)',
            ($kv['owner'] ?? '') === 'audit44-migration' && ($kv['token'] ?? '') === $token
            && ($kv['table'] ?? '') === $table);
        must('recover: fence state=dirty', ($kv['state'] ?? '') === 'dirty');
        must('recover: digest baseline fence tercatat',
            preg_match('/^[0-9a-f]{64}$/', $kv['baseline_digest'] ?? '') === 1);
        $baselineDigest = $kv['baseline_digest'];
        $baselineCount = isset($kv['baseline_count']) ? (int)$kv['baseline_count'] : null;
        $lastStep = $kv['step'] ?? 'recover';
        $fenceOwned = true;
        echo "recover: fence kotor diambil alih token=$token langkah_terakhir=" . ($kv['step'] ?? '?') . "\n";
    } else {
        $fh = @fopen($fenceFile, 'x');
        must('fence maintenance dibuat eksklusif (tidak ada fence pihak lain)', $fh !== false);
        fclose($fh);
        $fenceOwned = true;
        fence_write($fenceFile, ['owner' => 'audit44-migration', 'token' => $token,
            'table' => $table, 'state' => 'active', 'step' => 'start',
            'started' => date('c')]);
    }
    $checkFenceMine = function ($label) use ($fenceFile, $token, $table) {
        $kv = fence_read($fenceFile);
        must("fence masih milik run ini [$label]",
            $kv !== null && ($kv['owner'] ?? '') === 'audit44-migration'
            && ($kv['token'] ?? '') === $token && ($kv['table'] ?? '') === $table);
    };
    // 3. Probe HTTP nyata sebelum mutasi apa pun.
    if ($opt['http-probe-url'] !== '') http_probe($opt['http-probe-url'], 'pra-lock');

    // 4. Drain + eksklusi: LOCK TABLES WRITE ber-timeout.
    //    Writer aktif membuat lock menunggu lalu abort
    //    pra-mutasi; lock dipegang terus melintasi semua DDL.
    $db->query("SET SESSION lock_wait_timeout = " . max(1, (int)$opt['drain-timeout']));
    $t0 = microtime(true);
    $lockOk = $db->query("LOCK TABLES `$table` WRITE");
    must('drain+eksklusi: LOCK TABLES WRITE diperoleh', $lockOk !== false);
    $locked = true;
    echo 'LOCK TABLES WRITE dipegang sesudah menunggu ' . round(microtime(true) - $t0, 1) . "dtk\n";
    $pause('baseline-locked');

    // 5. Precondition wajib lengkap di bawah lock, SEBELUM mutasi.
    $eng = $db->query("SELECT ENGINE, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table'")->fetch_assoc();
    must('engine InnoDB', ($eng['ENGINE'] ?? '') === 'InnoDB');
    info('auto_increment tercatat (' . ($eng['AUTO_INCREMENT'] ?? '?') . ')', isset($eng['AUTO_INCREMENT']));
    $cols = cols_of($db, $table);
    foreach (['id', 'log_id', 'kind', 'payload', 'status'] as $need) {
        must("kolom wajib $need ada", isset($cols[$need]));
    }
    must('id bigint unsigned auto_increment', strpos($cols['id']['Type'], 'bigint') === 0
        && strpos($cols['id']['Type'], 'unsigned') !== false
        && strpos((string)$cols['id']['Extra'], 'auto_increment') !== false
        && $cols['id']['Null'] === 'NO');
    must('log_id bigint unsigned NOT NULL', strpos($cols['log_id']['Type'], 'bigint') === 0
        && strpos($cols['log_id']['Type'], 'unsigned') !== false && $cols['log_id']['Null'] === 'NO');
    must("kind enum persis", $cols['kind']['Type'] === "enum('mikrotik','wa','email')" && $cols['kind']['Null'] === 'NO');
    must("status enum persis", $cols['status']['Type'] === "enum('pending','sending','sent','failed','cancelled')" && $cols['status']['Null'] === 'NO');
    must('payload longtext NOT NULL', $cols['payload']['Type'] === 'longtext' && $cols['payload']['Null'] === 'NO');
    $hasSource = isset($cols['source']);
    if ($hasSource) {
        must("source enum('qris','manual') NOT NULL default 'qris' persis",
            $cols['source']['Type'] === "enum('qris','manual')" && $cols['source']['Null'] === 'NO'
            && (string)$cols['source']['Default'] === 'qris');
    }
    $idx = idx_of($db, $table);
    must('PRIMARY KEY persis (id) unik', idx_exact($idx, 'PRIMARY', ['id']));
    $hasNew = isset($idx['uq_effect_source_log_kind']);
    $hasOld = isset($idx['uq_effect_log_kind']);
    if ($hasNew) must('unique baru definisi persis (source,log_id,kind) unik BTREE tanpa prefix',
        idx_exact($idx, 'uq_effect_source_log_kind', ['source', 'log_id', 'kind']));
    if ($hasOld) must('unique lama definisi persis (log_id,kind) unik BTREE tanpa prefix',
        idx_exact($idx, 'uq_effect_log_kind', ['log_id', 'kind']));
    foreach ($idx as $name => $def) {
        if ($def['non_unique'] === 0 && !in_array($name, ['PRIMARY', 'uq_effect_source_log_kind', 'uq_effect_log_kind'], true)) {
            must("tidak ada unique tak dikenal ($name)", false);
        }
    }
    info('indeks bantu idx_effect_due ada', isset($idx['idx_effect_due']));
    // Keadaan skema harus salah satu dari 4 keadaan antara dikenal.
    $state = null;
    if (!$hasSource && $hasOld && !$hasNew) $state = 'S0-lama';
    elseif ($hasSource && $hasOld && !$hasNew) $state = 'S1-kolom';
    elseif ($hasSource && $hasOld && $hasNew) $state = 'S2-unique-baru';
    elseif ($hasSource && !$hasOld && $hasNew) $state = 'S3-akhir';
    must('keadaan skema dikenal (S0..S3), bukan malformed', $state !== null);
    echo "keadaan awal: $state idx=" . json_encode($idx) . "\n";
    if ($mode === 'verify') must('mode verify: skema akhir S3 sudah terpasang', $state === 'S3-akhir');
    // Duplikat kunci tujuan wajib bersih sebelum ADD UNIQUE.
    $dupSql = $hasSource
        ? "SELECT source, log_id, kind, COUNT(*) n FROM `$table` GROUP BY source, log_id, kind HAVING n > 1 LIMIT 5"
        : "SELECT 'qris' source, log_id, kind, COUNT(*) n FROM `$table` GROUP BY log_id, kind HAVING n > 1 LIMIT 5";
    $dup = $db->query($dupSql);
    must('validasi duplikat (source,log_id,kind) bersih', $dup && $dup->num_rows === 0);

    // Field digest: semua kolom baseline; source disisipkan
    // sesudah log_id bila belum ada (sintesis 'qris').
    $fieldList = array_keys($cols);
    if (!$hasSource) {
        $pos = array_search('log_id', $fieldList, true);
        array_splice($fieldList, $pos + 1, 0, ['source']);
    }
    [$digest0, $count0] = queue_digest($db, $table, $fieldList);
    echo "baseline digest=$digest0 baris=$count0 field=" . implode(',', $fieldList) . "\n";
    if ($mode === 'recover') {
        // Pemulihan hanya sah bila antrean persis baseline fence.
        must('recover: digest antrean == baseline fence kotor', $digest0 === $baselineDigest);
        must('recover: jumlah baris == baseline fence kotor', $baselineCount === null || $count0 === $baselineCount);
    } else {
        $baselineDigest = $digest0; $baselineCount = $count0;
        // Catat baseline ke fence sebelum mutasi: bila run mati
        // di tengah, fence kotor membawa baseline pemulihan.
        fence_write($fenceFile, ['owner' => 'audit44-migration', 'token' => $token,
            'table' => $table, 'state' => 'active', 'step' => 'baseline',
            'baseline_digest' => $baselineDigest, 'baseline_count' => (string)$baselineCount,
            'started' => date('c')]);
    }
    $checkDigest = function ($label) use ($db, $table, $fieldList, $baselineDigest, $baselineCount) {
        [$d, $n] = queue_digest($db, $table, $fieldList);
        must("digest antrean utuh [$label] (semua field incl payload)", $d === $baselineDigest && $n === $baselineCount);
    };

    // 6. DDL berurutan di bawah lock yang sama, tanpa unlock.
    $ddl = function ($sql, $label, $step) use ($db, $opt, $table, $checkFenceMine, $checkDigest,
            $pause, &$ddlAttempted, &$ddlDone, &$lastStep) {
        $checkFenceMine("sebelum $label");
        if ($opt['http-probe-url'] !== '') http_probe($opt['http-probe-url'], "sebelum $label");
        $db->query("SET SESSION lock_wait_timeout = 5");
        $ddlAttempted++;
        $lastStep = $step;
        if (!$db->query($sql)) {
            throw new MigAbort("$label gagal/hasil tak pasti (errno=" . $db->errno . '): ' . $db->error);
        }
        $ddlDone++;
        echo "DDL ok ($ddlDone): $label\n";
        if ((int)$opt['inject-mutate-payload-after-ddl'] === $ddlDone) {
            // Hook tes tabel uji: simulasi mutasi payload saja.
            $db->query("UPDATE `$table` SET payload = CONCAT(payload, ' ') ORDER BY id LIMIT 1");
            echo "INJECT: payload baris pertama dimutasi (tes digest)\n";
        }
        $checkDigest("sesudah $label");
        $pause("ddl$ddlDone-$step");
        if ((int)$opt['inject-fail-after-ddl'] === $ddlDone) {
            throw new MigAbort("INJECT gagal sesudah DDL $ddlDone ($label)");
        }
    };
    if ($mode !== 'verify') {
        if (!$hasSource) {
            $ddl("ALTER TABLE `$table` ADD COLUMN source ENUM('qris','manual') NOT NULL DEFAULT 'qris' AFTER log_id",
                'add kolom source', 'add-source');
            $cols = cols_of($db, $table);
            must("kolom source terpasang persis sesudah ADD",
                isset($cols['source']) && $cols['source']['Type'] === "enum('qris','manual')"
                && $cols['source']['Null'] === 'NO' && (string)$cols['source']['Default'] === 'qris');
            $hasSource = true;
        }
        $idx = idx_of($db, $table);
        if (!isset($idx['uq_effect_source_log_kind'])) {
            $ddl("ALTER TABLE `$table` ADD UNIQUE KEY uq_effect_source_log_kind (source, log_id, kind)",
                'add unique baru', 'add-unique');
            $idx = idx_of($db, $table);
        }
        // Gerbang DROP: definisi pengganti persis, divalidasi
        // ulang tepat sebelum DROP di bawah lock yang sama.
        must('unique pengganti definisi persis sebelum DROP lama',
            idx_exact($idx, 'uq_effect_source_log_kind', ['source', 'log_id', 'kind']));
        if (isset($idx['uq_effect_log_kind'])) {
            must('unique lama definisi persis sebelum DROP',
                idx_exact($idx, 'uq_effect_log_kind', ['log_id', 'kind']));
            $checkDigest('tepat sebelum DROP unique lama');
            $ddl("ALTER TABLE `$table` DROP INDEX uq_effect_log_kind",
                'drop unique lama', 'drop-old');
        }
    }

    // 7. Verifikasi akhir lengkap, masih di bawah lock.
    $cols = cols_of($db, $table);
    $idx = idx_of($db, $table);
    must("akhir: source enum('qris','manual') NOT NULL default 'qris'",
        isset($cols['source']) && $cols['source']['Type'] === "enum('qris','manual')"
        && $cols['source']['Null'] === 'NO' && (string)$cols['source']['Default'] === 'qris');
    must('akhir: unique (source,log_id,kind) definisi persis',
        idx_exact($idx, 'uq_effect_source_log_kind', ['source', 'log_id', 'kind']));
    must('akhir: unique lama absen', !isset($idx['uq_effect_log_kind']));
    $checkDigest('verifikasi akhir');
    $checkFenceMine('verifikasi akhir');
    if ($opt['http-probe-url'] !== '') http_probe($opt['http-probe-url'], 'sebelum unlock akhir');
    echo "sesudah idx=" . json_encode($idx) . "\n";

    // Semua invarian wajib lulus: baru sekarang unlock + cabut
    // fence + marker sukses. Urutan ini tidak boleh dibalik.
    $db->query("UNLOCK TABLES"); $locked = false;
    $kv = fence_read($fenceFile);
    must('fence token cocok sebelum dicabut',
        $kv !== null && ($kv['token'] ?? '') === $token && ($kv['owner'] ?? '') === 'audit44-migration');
    must('fence dicabut sesudah verifikasi penuh', unlink($fenceFile));
    $fenceOwned = false;
    echo "MIGRATE-OUTBOX-V3-OK table=$table mode=$mode digest=$baselineDigest baris=$baselineCount ddl=$ddlDone\n";
} catch (Throwable $e) {
    echo "ABORT: " . $e->getMessage() . "\n";
    if ($mustFail === 0) $mustFail = 1;
    // Fence kotor persisten bila mutasi sudah dicoba/hasil tak
    // pasti, atau fence kotor warisan recover; abort pra-mutasi
    // run biasa membersihkan fence sendiri.
    $dirty = $dirty || $ddlAttempted > 0;
    $exitCode = $dirty ? 3 : 1;
} finally {
    if ($locked) { $db->query("UNLOCK TABLES"); $locked = false; }
    if ($fenceOwned) {
        $kv = fence_read($fenceFile);
        $mine = $kv !== null && ($kv['token'] ?? '') === $token
            && ($kv['owner'] ?? '') === 'audit44-migration';
        if ($exitCode === 0) {
            echo "PERINGATAN: fence masih ada sesudah sukses, tidak dihapus otomatis\n";
        } elseif ($dirty && $mine) {
            fence_write($fenceFile, ['owner' => 'audit44-migration', 'token' => $token,
                'table' => $table, 'state' => 'dirty', 'step' => $lastStep,
                'baseline_digest' => (string)$baselineDigest,
                'baseline_count' => (string)$baselineCount,
                'started' => date('c')]);
            echo "FENCE-DIRTY token=$token step=$lastStep baseline_digest=$baselineDigest\n";
            echo "pemulihan: --mode=recover --fence-token=$token (fence TIDAK dicabut sampai pemulihan terverifikasi)\n";
        } elseif ($dirty && !$mine) {
            echo "FENCE-TAMPERED: fence berubah/hilang sesudah mutasi; berkas yang ada TIDAK ditimpa/dihapus, writer tetap terblokir fence\n";
        } elseif (!$dirty && $mine) {
            unlink($fenceFile);
            echo "fence dicabut (abort pra-mutasi, belum ada DDL)\n";
        } else {
            echo "PERINGATAN: fence bukan token kami, tidak dihapus\n";
        }
    }
    $db->query("SELECT RELEASE_LOCK('paylist_outbox_migration')");
}
echo "HASIL MIGV3 table=$table mode=$mode: MUST $mustPass PASS/$mustFail FAIL, INFO $infoPass ok/$infoFail tidak\n";
exit($exitCode);
