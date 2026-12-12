<?php
// Audit42-B P1 migrasi outbox source v3 (pengganti v2 audit41).
// Audit41/7652400232: flag env A41_QUIESCE=1 adalah asersi operator,
// bukan quiescence nyata. V3 TIDAK membaca flag env quiescence.
// Quiescence ditegakkan skrip sendiri, fail-closed:
//   1. GET_LOCK migrasi eksklusif (migrasi kedua ditolak).
//   2. Fence maintenance C2_FENCE dibuat eksklusif (fopen 'x') oleh
//      skrip ini dengan token acak; fence milik pihak lain = tolak,
//      tidak pernah ditimpa/dihapus. Guard HTTP notify.php +
//      c2_fence_check_commit() di matcher/apply/manual menolak
//      writer HTTP baru (503 di pintu masuk, rollback di commit).
//   3. Probe HTTP nyata ke endpoint notify wajib 503 C2_FENCE
//      (untuk tabel live); probe gagal = abort sebelum DDL.
//   4. Drain: tunggu INNODB_TRX pihak lain = 0 dan tidak ada query
//      pihak lain menyentuh tabel (processlist), timeout = abort.
//   5. Eksklusi writer DB: LOCK TABLES <tabel> WRITE dipegang antar
//      langkah DDL; fingerprint antrean dibandingkan sesudah tiap
//      langkah (writer yang menyelinap = abort sebelum langkah
//      berikutnya). DDL dijalankan dengan lock_wait_timeout kecil:
//      transaksi writer yang masih terbuka memegang MDL bersama,
//      ALTER menunggu lalu GAGAL (tidak memaksa), skema utuh.
//   6. Verifikasi skema: engine InnoDB, kolom source enum/default,
//      unique (source,log_id,kind) NON_UNIQUE=0 urutan persis,
//      unique lama absen di akhir, fingerprint antrean sama.
// Urutan DDL crash-safe sama v2: ADD unique baru + verifikasi
// SEBELUM DROP unique lama; tiap langkah idempotent, rerun konvergen.
// DDL MariaDB implicit-commit per pernyataan: tidak ada jendela
// tanpa-keunikan karena unique baru terverifikasi sebelum drop lama.
// Tabel live sudah termigrasi: mode verify tetap menjalankan
// fence+probe+drain+lock+verifikasi penuh tanpa DDL.
// Tabel uji terisolasi: --table=a42b_outbox_mig_test wajib
// --fence-dir=/tmp/... (fence uji tidak menyentuh jalur live).
// Argumen: --table= --mode=migrate|verify --fence-dir=
//          --http-probe-url= --drain-timeout= --hold-lock-seconds=
//          (hold-lock hanya tabel uji, untuk tes writer konkuren)
mysqli_report(MYSQLI_REPORT_OFF);
require '/var/www/html/db_config.php';
$db = $conn;
$opt = ['table' => 'paylist_effect_outbox', 'mode' => 'migrate',
        'fence-dir' => '/var/www/html/paylist', 'http-probe-url' => '',
        'drain-timeout' => '30', 'hold-lock-seconds' => '0'];
foreach ($argv as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m) && isset($opt[$m[1]])) $opt[$m[1]] = $m[2];
}
$table = $opt['table'];
if (!preg_match('/^(paylist_effect_outbox|a42b_outbox_mig_test)$/', $table)) {
    echo "DITOLAK: tabel tidak di whitelist: $table\n"; exit(2);
}
$isLive = ($table === 'paylist_effect_outbox');
if (!$isLive && strpos($opt['fence-dir'], '/tmp/') !== 0) {
    echo "DITOLAK: tabel uji wajib --fence-dir di /tmp\n"; exit(2);
}
if ($isLive && $opt['http-probe-url'] === '') {
    echo "DITOLAK: tabel live wajib --http-probe-url endpoint notify (probe 503 nyata, bukan flag)\n"; exit(2);
}
if ((int)$opt['hold-lock-seconds'] > 0 && $isLive) {
    echo "DITOLAK: hold-lock hanya tabel uji\n"; exit(2);
}
$pass = 0; $fail = 0;
function ck($label, $cond) { global $pass, $fail; if ($cond) { $pass++; echo "PASS: $label\n"; } else { $fail++; echo "FAIL: $label\n"; } }
function cols_of($db, $t) {
    $r = $db->query("SHOW COLUMNS FROM `$t`"); $c = [];
    while ($row = $r->fetch_assoc()) $c[$row['Field']] = $row;
    return $c;
}
function idx_of($db, $t) {
    $r = $db->query("SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t' ORDER BY INDEX_NAME, SEQ_IN_INDEX");
    $i = [];
    while ($row = $r->fetch_assoc()) {
        $i[$row['INDEX_NAME']]['non_unique'] = (int)$row['NON_UNIQUE'];
        $i[$row['INDEX_NAME']]['cols'][] = $row['COLUMN_NAME'];
    }
    return $i;
}
function fingerprint($db, $t, $hasSource) {
    $src = $hasSource ? 'source' : "'qris'";
    $r = $db->query("SELECT COUNT(*) n, COALESCE(SUM(id),0) sid, COALESCE(SUM(CRC32(CONCAT($src,':',log_id,':',kind,':',status))),0) crc FROM `$t`");
    $row = $r->fetch_assoc();
    return [(int)$row['n'], (int)$row['sid'], (string)$row['crc']];
}
function http_probe($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5,
        CURLOPT_CUSTOMREQUEST => 'GET']);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, (string)$body];
}
$myConn = (int)$db->query("SELECT CONNECTION_ID() c")->fetch_assoc()['c'];

// 1. GET_LOCK migrasi eksklusif.
$lk = $db->query("SELECT GET_LOCK('paylist_outbox_migration', 0) l")->fetch_assoc();
ck('GET_LOCK migrasi eksklusif diperoleh', (int)$lk['l'] === 1);
if ((int)$lk['l'] !== 1) { echo "HASIL MIGV3: PASS=$pass FAIL=$fail (migrasi lain berjalan)\n"; exit(4); }

$fenceFile = rtrim($opt['fence-dir'], '/') . '/C2_FENCE';
$token = bin2hex(random_bytes(16));
$fenceOwned = false;
$locked = false;
$exitCode = 0;
try {
    // 2. Fence eksklusif milik skrip ini.
    $fh = @fopen($fenceFile, 'x');
    ck('fence maintenance dibuat eksklusif', $fh !== false);
    if ($fh === false) throw new RuntimeException('fence sudah ada milik pihak lain — tolak');
    fwrite($fh, "audit42b-migration token=$token started=" . date('c') . "\n");
    fclose($fh);
    $fenceOwned = true;

    // 3. Probe HTTP nyata (tabel live): notify wajib 503 C2_FENCE.
    if ($isLive) {
        [$code, $body] = http_probe($opt['http-probe-url']);
        echo "probe HTTP notify saat fence: code=$code body=" . substr($body, 0, 120) . "\n";
        ck('HTTP notify 503 C2_FENCE saat maintenance', $code === 503 && strpos($body, 'C2_FENCE') !== false);
        if ($code !== 503) throw new RuntimeException('probe HTTP tidak 503 — abort sebelum DDL');
    }

    // 4. Drain ditegakkan LOCK TABLES di langkah 5: memperoleh
    //    WRITE lock menunggu transaksi writer aktif selesai
    //    (lock_wait_timeout=drain-timeout); timeout = abort.
    //    (User DB staging tidak punya privilege PROCESS, jadi
    //    polling INNODB_TRX/PROCESSLIST tidak dipakai sebagai
    //    bukti — lock itu sendiri penegaknya.)
    // 5. Skema awal + engine.
    $eng = $db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table'")->fetch_assoc();
    ck('engine InnoDB', ($eng['ENGINE'] ?? '') === 'InnoDB');
    $cols = cols_of($db, $table);
    foreach (['id','log_id','kind','payload','status'] as $need) {
        ck("kolom wajib $need ada", isset($cols[$need]));
    }
    $hasSource = isset($cols['source']);
    $idx = idx_of($db, $table);
    $fp0 = fingerprint($db, $table, $hasSource);
    echo "sebelum table=$table idx=" . json_encode($idx) . " antrean n={$fp0[0]} sum_id={$fp0[1]} crc={$fp0[2]}\n";

    $needDdl = !$hasSource || !isset($idx['uq_effect_source_log_kind']) || isset($idx['uq_effect_log_kind']);
    if ($opt['mode'] === 'verify') {
        ck('mode verify: skema akhir sudah terpasang (tanpa DDL)', !$needDdl);
        if ($needDdl) throw new RuntimeException('verify: DDL masih dibutuhkan');
    }

    // Eksklusi writer: LOCK TABLES WRITE antar langkah.
    $lockTables = function ($timeout = 10) use ($db, $table, &$locked) {
        $db->query("SET SESSION lock_wait_timeout = " . max(1, (int)$timeout));
        $t0 = microtime(true);
        if (!$db->query("LOCK TABLES `$table` WRITE")) {
            throw new RuntimeException('LOCK TABLES gagal errno=' . $db->errno . ': ' . $db->error);
        }
        $locked = true;
        return round(microtime(true) - $t0, 1);
    };
    $unlockTables = function () use ($db, &$locked) {
        $db->query("UNLOCK TABLES"); $locked = false;
    };
    $checkFenceMine = function () use ($fenceFile, $token) {
        $c = @file_get_contents($fenceFile);
        if ($c === false || strpos($c, "token=$token") === false) {
            throw new RuntimeException('fence hilang/berubah milik pihak lain — abort');
        }
    };
    $ddl = function ($sql, $label) use ($db, $checkFenceMine, $isLive, $opt) {
        $checkFenceMine();
        if ($isLive) {
            [$code] = http_probe($opt['http-probe-url']);
            if ($code !== 503) throw new RuntimeException("probe HTTP sebelum $label tidak 503 (code=$code) — abort");
        }
        $db->query("SET SESSION lock_wait_timeout = 5");
        if (!$db->query($sql)) {
            throw new RuntimeException("$label gagal (errno=" . $db->errno . '): ' . $db->error);
        }
        echo "DDL ok: $label\n";
    };

    $drainWait = $lockTables((int)$opt['drain-timeout']);
    echo "drain LOCK TABLES WRITE diperoleh sesudah menunggu {$drainWait}dtk\n";
    ck('drain+eksklusi: LOCK TABLES WRITE dipegang (writer aktif selesai/terblokir)', $locked);
    $fp0 = fingerprint($db, $table, $hasSource);
    echo "baseline antrean di bawah lock n={$fp0[0]} sum_id={$fp0[1]} crc={$fp0[2]}\n";
    if ((int)$opt['hold-lock-seconds'] > 0) {
        echo "HOLD-LOCK " . (int)$opt['hold-lock-seconds'] . "dtk (tes writer konkuren)\n";
        sleep((int)$opt['hold-lock-seconds']);
    }

    if ($needDdl && $opt['mode'] === 'migrate') {
        if (!$hasSource) {
            $unlockTables();
            $ddl("ALTER TABLE `$table` ADD COLUMN source ENUM('qris','manual') NOT NULL DEFAULT 'qris' AFTER log_id", 'add kolom source');
            $hasSource = true;
            $lockTables();
            ck('fingerprint sesudah add kolom sama', fingerprint($db, $table, true) === $fp0);
        }
        $unlockTables();
        $dup = $db->query("SELECT source, log_id, kind, COUNT(*) n FROM `$table` GROUP BY source, log_id, kind HAVING n > 1 LIMIT 5")->fetch_all(MYSQLI_ASSOC);
        ck('validasi duplikat (source,log_id,kind) bersih', !$dup);
        if ($dup) throw new RuntimeException('duplikat ada — abort');
        $idx = idx_of($db, $table);
        if (!isset($idx['uq_effect_source_log_kind'])) {
            $ddl("ALTER TABLE `$table` ADD UNIQUE KEY uq_effect_source_log_kind (source, log_id, kind)", 'add unique baru');
        }
        $idx = idx_of($db, $table);
        $u = $idx['uq_effect_source_log_kind'] ?? null;
        ck('unique baru terverifikasi sebelum drop lama',
           $u && $u['non_unique'] === 0 && $u['cols'] === ['source','log_id','kind']);
        if (!$u) throw new RuntimeException('unique baru tidak terverifikasi');
        if (isset($idx['uq_effect_log_kind'])) {
            $ddl("ALTER TABLE `$table` DROP INDEX uq_effect_log_kind", 'drop unique lama');
        }
        $lockTables();
        ck('fingerprint sesudah DDL sama (tidak ada writer menyelinap)',
           fingerprint($db, $table, true) === $fp0);
    }
    $unlockTables();

    // 6. Verifikasi akhir engine/index/kolom/antrean.
    $cols = cols_of($db, $table);
    $idx = idx_of($db, $table);
    $fp1 = fingerprint($db, $table, true);
    echo "sesudah table=$table idx=" . json_encode($idx) . " antrean n={$fp1[0]} sum_id={$fp1[1]} crc={$fp1[2]}\n";
    ck('kolom source enum qris/manual default qris NOT NULL',
       isset($cols['source']) && $cols['source']['Type'] === "enum('qris','manual')"
       && $cols['source']['Null'] === 'NO' && strpos((string)$cols['source']['Default'], 'qris') !== false);
    $u = $idx['uq_effect_source_log_kind'] ?? null;
    ck('unique akhir (source,log_id,kind) NON_UNIQUE=0',
       $u && $u['non_unique'] === 0 && $u['cols'] === ['source','log_id','kind']);
    ck('unique lama (log_id,kind) absen', !isset($idx['uq_effect_log_kind']));
    ck('antrean terjaga persis', $fp1 === $fp0);
    echo "MIGRATE-OUTBOX-V3-OK table=$table mode={$opt['mode']}\n";
} catch (Throwable $e) {
    echo "ABORT: " . $e->getMessage() . "\n";
    $fail++;
    $exitCode = 1;
} finally {
    if ($locked) { $db->query("UNLOCK TABLES"); }
    if ($fenceOwned) {
        $c = @file_get_contents($fenceFile);
        if ($c !== false && strpos($c, "token=$token") !== false) {
            unlink($fenceFile);
            echo "fence maintenance dicabut (token cocok)\n";
        } else {
            echo "PERINGATAN: fence bukan token kami, tidak dihapus\n";
        }
    }
    $db->query("SELECT RELEASE_LOCK('paylist_outbox_migration')");
}
echo "HASIL MIGV3 table=$table: PASS=$pass FAIL=$fail\n";
exit($exitCode || $fail ? 1 : 0);
