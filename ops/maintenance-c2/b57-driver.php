<?php
/** Suite b57 — core pemeliharaan v11 (jawaban CPA43).
 *  Jangkar suite: core v13.2 (patch_core_v13_2.py).
 *  Mewarisi SELURUH b49 (T1–T18: regresi b47/b48 + RB-18/16/17 +
 *  SEC-06 + mutasi) dan menambah:
 *  T19 RB-19 klaim terlambat masuk karantina -> disposisi durable,
 *      state TIDAK idle, fence_lower terkunci, resolve -> idle;
 *  T20 RB-19 crash sesudah renama campur -> resume tidak menandai
 *      idle tanpa memeriksa karantina;
 *  T21 RB-19 isi seed config diubah (count tetap 1) -> fresh ditolak;
 *  T22 RB-16 crash antara INSERT abandoned dan reset state ->
 *      restart ulang konsisten, tepat 1 baris;
 *  T23 ledger DIPERLUAS (pelanggan) dilacak snapshot -> perubahan
 *      validitas pelanggan memblokir resume rollback.
 *  Metode crash-state sama dengan b49 (konstruksi keadaan durable,
 *  tanpa penghentian proses — keputusan pemilik 6 Des 2026).
 *  Argumen: [1]=wrapper v8, [2]=nama DB coretan.
 */
$wrapper = $argv[1]; $DBN = $argv[2];
require $wrapper;
require '/var/www/html/db_config.php';
// b52: bangkitkan wrapper uji = wrapper rilis + kunci
// settlement + settle_callback FIXTURE (meniru tulisan
// ledger jalur apply: pemasukan + klaim live + sumber
// PAID; idempoten via idtrx deterministik). Adapt
// ulang dari wrapper uji untuk driver + pekerja.
$_P52 = c2a('prefix'); $_LOG52 = c2a('log_table');
$_src52 = ($_P52 === 'qris') ? 'proforma' : 'payment';
$_tables52 = var_export([$_P52 . '_receipt_claims', $_LOG52, 'pemasukan', $_src52, 'pelanggan'], true);
$_cbTpl52 = <<<'CB52'
    'settle_callback' => function (mysqli $db, array $claim, array $log) {
        if ($ov = getenv('B57_PROOF_OVERRIDE')) return $ov;
        $claims = c2_tables()[0];
        $ref = (string)$claim['receipt_ref'];
        $esc = $db->real_escape_string($ref);
        $ex = $db->query("SELECT log_id FROM `$claims` WHERE receipt_ref = '$esc'")->fetch_assoc();
        if ($ex) { $pm = $db->query("SELECT id_pembayaran FROM pemasukan WHERE idtrx = 'settle-" . (int)$ex['log_id'] . "'")->fetch_assoc(); if ($pm) return (string)$pm['id_pembayaran']; throw new RuntimeException('klaim live ada tetapi pemasukan settlement tidak ditemukan'); }
        $idtrx = 'settle-' . (int)$log['id'];
        $db->query("INSERT INTO pemasukan (idtrx, id_pelanggan, tagihan) VALUES ('$idtrx', 11000026, 160000)");
        $pid = (int)$db->insert_id;
        $db->query("INSERT INTO `$claims` (receipt_ref, log_id, account) VALUES ('$esc', " . (int)$log['id'] . ", '" . $db->real_escape_string((string)($claim['account'] ?? '')) . "')");
        if (!empty($log['matched_id_proforma'])) $db->query("UPDATE proforma SET status = 'PAID' WHERE id = " . (int)$log['matched_id_proforma']);
        if (!empty($log['matched_id_payment'])) $db->query("UPDATE payment SET status = 'PAID' WHERE id = " . (int)$log['matched_id_payment']);
        return (string)$pid;
    },
    'settle_verify' => function (mysqli $db, array $proofRow, array $claim, array $log) {
        return ($proofRow['idtrx'] ?? '') === 'settle-' . (int)$log['id'];
    },
CB52;
$_cb52 = "
    'settle_proof_table' => 'pemasukan',
    'settle_proof_pk' => 'id_pembayaran',
    'evidence_loss_authorizers' => ['b57-harness'],
    'reject_authorizers' => ['b57-harness'],
    'settle_tables' => " . $_tables52 . ",
" . $_cbTpl52;
$_w52 = file_get_contents($wrapper);
$_pos52 = strrpos($_w52, ']);');
$_w52 = substr_replace($_w52, $_cb52 . "
]);", $_pos52, 3);
file_put_contents('/tmp/b52-wrapper.php', $_w52);
require '/tmp/b52-wrapper.php';
$wrapper = '/tmp/b52-wrapper.php';
$db = $conn;
$P = c2a('prefix'); $LOG = c2a('log_table');
$pass = 0; $fail = 0;
function ck($c, $l) { global $pass, $fail; if ($c) { $pass++; echo "PASS $l\n"; } else { $fail++; echo "FAIL $l\n"; } }
// Luncurkan proses PHP latar (selesai sendiri; dipakai
// untuk penulis terlambat + pemegang jeda uji).
// Kembalikan PID; keluaran pekerja ke $outFile.
function launch(string $script, string $env, string $outFile): int {
    $pid = (int)trim((string)shell_exec("$env nohup php $script > $outFile 2>&1 & echo \$!"));
    return $pid;
}
function wait_file(string $path, int $maxSec = 40): bool {
    for ($i = 0; $i < $maxSec * 5; $i++) { if (file_exists($path)) return true; usleep(200000); }
    return false;
}
function wait_worker(string $outFile, int $maxSec = 40): bool {
    for ($i = 0; $i < $maxSec * 5; $i++) {
        $c = @file_get_contents($outFile);
        if ($c !== false && (strpos($c, 'OK|') === 0 || strpos($c, 'EX|') === 0)) return true;
        usleep(200000);
    }
    return false;
}
// Pekerja generik b49: op rollback|restore|restart.
file_put_contents('/tmp/b50-worker.php', "<?php
\$wrapper = \$argv[1]; \$DBN = \$argv[2]; \$op = \$argv[3]; \$stop = \$argv[4] ?? '';
require \$wrapper;
require '/var/www/html/db_config.php';
\$db = \$conn; \$db->select_db(\$DBN);
\$WR = '/tmp/b47-webroot'; \$BR = '/tmp/b47-backuproot';
try {
    if (\$op === 'rollback') \$r = c2_rollback(\$db, \$WR, \$stop, \$BR);
    elseif (\$op === 'restore') \$r = c2_restore(\$db, \$WR, \$BR);
    elseif (\$op === 'restart') \$r = c2_rollback_restart(\$db, \$WR);
    else throw new RuntimeException('op tidak dikenal: ' . \$op);
    echo 'OK|' . implode(' | ', \$r);
} catch (Throwable \$e) { echo 'EX|' . \$e->getMessage(); }
");
$WR = '/tmp/b47-webroot';
@mkdir($WR . '/bayarQR', 0777, true);
@mkdir($WR . '/paylist', 0777, true);
@mkdir('/tmp/b47-backuproot', 0777, true);
$BR = '/tmp/b47-backuproot';
// Bersihkan sisa jalan sebelumnya (jurnal/ekspor generasi lama
// akan diadopsi sebagai resume — benar untuk produk, salah untuk uji).
foreach (glob("$BR/c2export-g*") as $d) { array_map('unlink', glob("$d/*")); @rmdir($d); }
@unlink('/tmp/b47-arsip.sql');

$db->query("DROP DATABASE IF EXISTS `$DBN`");
ck($db->query("CREATE DATABASE `$DBN` CHARACTER SET utf8mb4") === true, 'DB coretan dibuat');
$db->select_db($DBN);
$db->query("CREATE TABLE `$LOG` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `received_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `device` varchar(64) NOT NULL, `source_pkg` varchar(128) NOT NULL DEFAULT '',
  `amount` bigint(20) unsigned DEFAULT NULL, `raw_title` varchar(500) NOT NULL DEFAULT '',
  `raw_text` varchar(500) NOT NULL DEFAULT '', `notif_time` varchar(32) NOT NULL DEFAULT '',
  `dedupe_key` varchar(128) NOT NULL,
  `match_status` enum('logged','matched','ambiguous') NOT NULL DEFAULT 'logged',
  `matched_id_pelanggan` int(10) unsigned DEFAULT NULL,
  `matched_id_payment` int(10) unsigned DEFAULT NULL,
  `matched_id_proforma` int(10) unsigned DEFAULT NULL,
  `applied_at` timestamp NULL DEFAULT NULL, `apply_note` varchar(255) DEFAULT NULL,
  `payload_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`payload_json`)),
  PRIMARY KEY (`id`), UNIQUE KEY `uq_dedupe` (`dedupe_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
// Ledger DIPERLUAS (CPA40): hash-nya dilacak snapshot,
// jadi tabelnya harus ada sebelum rollback pertama.
if ($P === 'qris') {
    $db->query("CREATE TABLE IF NOT EXISTS `proforma` (`id` int NOT NULL AUTO_INCREMENT, `id_pelanggan` int DEFAULT NULL, `tagihan` bigint DEFAULT NULL, `addon` bigint DEFAULT 0, `biaya_instalasi` bigint DEFAULT 0, `pajak` bigint DEFAULT 0, `diskon` bigint DEFAULT 0, `total_tagihan` bigint DEFAULT NULL, `kode_unik` int DEFAULT NULL, `status` varchar(32) DEFAULT 'UNPAID', PRIMARY KEY (`id`)) ENGINE=InnoDB");
} else {
    $db->query("CREATE TABLE IF NOT EXISTS `payment` (`id` int NOT NULL AUTO_INCREMENT, `id_pelanggan` int DEFAULT NULL, `nama_pelanggan` varchar(128) DEFAULT '', `tagihan` bigint DEFAULT NULL, `kode_unik` int DEFAULT NULL, `status` varchar(32) DEFAULT 'UNPAID', PRIMARY KEY (`id`)) ENGINE=InnoDB");
    $db->query("CREATE TABLE IF NOT EXISTS `pemasukan_hotspot` (`id` int NOT NULL AUTO_INCREMENT, `username` varchar(64) DEFAULT '', `nominal` bigint DEFAULT 0, PRIMARY KEY (`id`)) ENGINE=InnoDB");
}
$db->query("CREATE TABLE IF NOT EXISTS `pemasukan` (`id_pembayaran` int NOT NULL AUTO_INCREMENT, `idtrx` varchar(64) DEFAULT NULL, `id_pelanggan` int DEFAULT NULL, `tagihan` bigint DEFAULT NULL, PRIMARY KEY (`id_pembayaran`)) ENGINE=InnoDB");
$db->query("CREATE TABLE IF NOT EXISTS `pelanggan` (`id_pelanggan` varchar(32) NOT NULL, `status` varchar(32) DEFAULT 'PAID', `masa_aktif` int DEFAULT 30, PRIMARY KEY (`id_pelanggan`)) ENGINE=InnoDB");
$db->query("CREATE TABLE IF NOT EXISTS `mitra` (`id` int NOT NULL AUTO_INCREMENT, `username` varchar(64) DEFAULT '', `saldo` bigint DEFAULT 0, PRIMARY KEY (`id`)) ENGINE=InnoDB");
$db->query("CREATE TABLE IF NOT EXISTS `saldo_mitra` (`username` varchar(64) NOT NULL, `saldo` bigint DEFAULT 0, PRIMARY KEY (`username`)) ENGINE=InnoDB");
$db->query("CREATE TABLE IF NOT EXISTS `saldo_history` (`id` int NOT NULL AUTO_INCREMENT, `username` varchar(64) DEFAULT '', `saldo_after` bigint DEFAULT 0, PRIMARY KEY (`id`)) ENGINE=InnoDB");
$db->query("CREATE TABLE IF NOT EXISTS `hotspot` (`id` int NOT NULL AUTO_INCREMENT, `nama` varchar(64) DEFAULT '', PRIMARY KEY (`id`)) ENGINE=InnoDB");
$mig = ($P === 'qris') ? '/tmp/migrasi_c2_v2new.php' : '/tmp/migrasi_c2_warganet.php';
require $mig;
function fixture(mysqli $db, string $P, string $LOG, string $suf = 'a'): int {
    $D = '1021571685507770' . $suf;
    $db->query("INSERT INTO `$LOG` (device, source_pkg, amount, raw_title, raw_text, notif_time, dedupe_key, match_status, receipt_ref)
                VALUES ('b47', 'com.pushnotif.shopeepaymerchantid', 160214, 'Pembayaran', 'transaksi $D', 'x', 'b47-$suf', 'matched', 'shopee:$D')");
    $logA = (int)$db->insert_id;
    $db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:$D', $logA, '" . c2a('account') . "')");
    return $logA;
}

function resolve_all_items(mysqli $db, int $gen): void {
    foreach (c2_disposition_items_pending($db, $gen) as $it) {
        if ((int)$it['rows_found'] === -1) c2_disposition_resolve_item($db, $gen, (string)$it['item_key'], 'b57-harness', 'evidence_loss', 'uji-b57-bukti-hilang', 'tabel karantina hilang diverifikasi pada suite b57');
        else c2_disposition_resolve_item($db, $gen, (string)$it['item_key'], 'b57-harness', 'rejected', 'uji-b57-rekonsiliasi', 'tulisan terlambat direkonsiliasi pada suite b57');
    }
}
// ---- T1 RB-10: crash sesudah RENAME sebelum update state
c2_steps($db);
$logA = fixture($db, $P, $LOG);
c2_rollback($db, $WR, 'exported', $BR);
ck(c2_state($db)['phase'] === 'exported', 'T1a berhenti di exported');
$gen = (int)c2_state($db)['gen'];
$pairs = [];
foreach (c2_tables() as $t) $pairs[] = "`$t` TO `c2off_g{$gen}_$t`";
$db->query('RENAME TABLE ' . implode(', ', $pairs)); // simulasi crash: renama jalan, state belum done
ck(c2_topology($db, $gen) === 'post-swap', 'T1b topologi pasca-swap terdeteksi');
$r = c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T1c resume pasca-swap -> done: ' . implode(' | ', $r));
ck($db->query("SELECT COUNT(*) c FROM `c2off_g{$gen}_{$P}_receipt_claims`")->fetch_assoc()['c'] == 1, 'T1d bukti utuh di c2off (klaim tetap 1)');
ck(file_exists("$BR/c2export-g$gen/export-$gen.sql"), 'T1e ekspor tetap ada + terverifikasi');

// ---- T2 RB-12: crash sesudah publikasi sebelum metadata
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'b');
c2_rollback($db, $WR, 'published', $BR);
$st = c2_state($db);
$meta = $db->query("SELECT export_published FROM c2_rb_gen WHERE gen = " . (int)$st['gen'])->fetch_assoc();
ck($st['phase'] === 'exported' && (int)$meta['export_published'] === 0, 'T2a crash: fase exported, metadata belum tercatat');
$r = c2_rollback($db, $WR, '', $BR);
$meta = $db->query("SELECT export_published, export_sha256 FROM c2_rb_gen WHERE gen = " . (int)$st['gen'])->fetch_assoc();
ck(c2_state($db)['phase'] === 'done' && (int)$meta['export_published'] === 1 && strlen($meta['export_sha256']) === 64, 'T2b resume mengadopsi dari jurnal -> done, metadata tercatat');

// ---- T3 RB-11: drain — Sleep pemegang kunci + penulis terlambat
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'c');
$claims = "{$P}_receipt_claims";
file_put_contents('/tmp/b47-blocker.php', "<?php\nrequire '/var/www/html/db_config.php'; \$db = \$conn; \$db->select_db('$DBN');\n\$db->begin_transaction(); \$db->query(\"SELECT receipt_ref FROM `$claims` LIMIT 1 FOR UPDATE\"); sleep(9); \$db->commit(); file_put_contents('/tmp/b47-blocker.done', 'ok');\n");
$acc = c2a('account');
file_put_contents('/tmp/b47-late.php', "<?php\nrequire '/var/www/html/db_config.php'; \$db = \$conn; \$db->select_db('$DBN');\nfile_put_contents('/tmp/b47-late.start', microtime(true));\ntry { \$r = \$db->query(\"INSERT INTO `$claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550777099', $logA, '$acc')\"); \$o = \$r ? 'OK' : \$db->error; } catch (Throwable \$e) { \$o = 'EX:' . \$e->getMessage(); }\nfile_put_contents('/tmp/b47-late.end', microtime(true) . '|' . \$o);\n");
@unlink('/tmp/b47-blocker.done'); @unlink('/tmp/b47-late.start'); @unlink('/tmp/b47-late.end');
shell_exec('nohup php /tmp/b47-blocker.php >/dev/null 2>&1 &');
sleep(1);
$t0 = microtime(true);
try { c2_rollback($db, $WR, '', $BR, 5); ck(false, 'T3a drain gagal-tertutup saat Sleep pemegang kunci'); }
catch (RuntimeException $e) { $dt = microtime(true) - $t0; ck($dt >= 4.5 && strpos($e->getMessage(), 'drain gagal') !== false, "T3a drain gagal-tertutup saat Sleep pemegang kunci ({$dt}s)"); }
for ($i = 0; $i < 12 && !file_exists('/tmp/b47-blocker.done'); $i++) sleep(1);
// Volume agar fase ekspor cukup lama untuk menjebak penulis terlambat di tengah drain.
for ($b = 0; $b < 20; $b++) {
    $vals = [];
    for ($i = 0; $i < 1000; $i++) { $n = $b * 1000 + $i; $vals[] = "('b47v', 'com.pushnotif.shopeepaymerchantid', 1000, 'Pembayaran', 'transaksi 10215716855077" . str_pad((string)$n, 4, '0', STR_PAD_LEFT) . "', 'x', 'b47v-$n', 'logged', NULL)"; }
    $db->query("INSERT INTO `$LOG` (device, source_pkg, amount, raw_title, raw_text, notif_time, dedupe_key, match_status, receipt_ref) VALUES " . implode(',', $vals));
}
// Pengamat: begitu berkas temp ekspor muncul (drain terkunci), luncurkan penulis terlambat.
file_put_contents('/tmp/b47-watch.php', "<?php
for (\$i = 0; \$i < 60; \$i++) { \$f = glob('$BR/c2export-g*/export-*.sql.tmp'); if (\$f) break; usleep(200000); }
shell_exec('nohup php /tmp/b47-late.php >/dev/null 2>&1 &');
file_put_contents('/tmp/b47-watch.done', 'ok');
");
@unlink('/tmp/b47-watch.done');
shell_exec('nohup php /tmp/b47-watch.php >/dev/null 2>&1 &');
$t0 = microtime(true);
try { $r = c2_rollback($db, $WR, '', $BR, 60); $abort = ''; }
catch (RuntimeException $e) { $abort = $e->getMessage(); }
$dt = microtime(true) - $t0;
ck(true, "T3b0 hasil rollback: " . ($abort === '' ? 'selesai ke done' : "abort fail-closed ($abort)"));
for ($i = 0; $i < 15 && !file_exists('/tmp/b47-late.end'); $i++) sleep(1);
$late = file_exists('/tmp/b47-late.end') ? file_get_contents('/tmp/b47-late.end') : 'belum kembali';
$inserted = strpos($late, '|OK') !== false;
// Dua hasil sah, keduanya tanpa bukti hilang:
//  A: penulis menyelinap di jendela mikro -> abort fail-closed -> restart -> generasi baru.
//  B: penulis tiba sesudah renama -> INSERT gagal (tabel hilang) -> rollback selesai.
ck(true, "T3b penulis terlambat: $late");
if ($inserted) {
    ck(strpos($abort, 'RENAME DITOLAK') !== false, 'T3c abort fail-closed di jendela renama');
    ck($db->query("SELECT COUNT(*) c FROM `$claims` WHERE receipt_ref = 'shopee:102157168550777099'")->fetch_assoc()['c'] == 1, 'T3d tulisan terlambat utuh di tabel live (tidak hilang)');
    ck(c2_state($db)['phase'] === 'exported', 'T3e fase tetap exported sesudah abort');
    $r = c2_rollback_restart($db, $WR);
    ck(strpos(implode(' ', $r), 'ditinggalkan') !== false, 'T3f restart meninggalkan generasi macet (bukti lama tetap)');
    $r = c2_rollback($db, $WR, '', $BR, 60);
    ck(c2_state($db)['phase'] === 'done', 'T3g generasi baru selesai ke done');
    $gen3 = (int)$db->query("SELECT MAX(gen) g FROM c2_rb_gen")->fetch_assoc()['g'];
    ck($db->query("SELECT COUNT(*) c FROM `c2off_g{$gen3}_{$claims}` WHERE receipt_ref = 'shopee:102157168550777099'")->fetch_assoc()['c'] == 1, 'T3h tulisan terlambat ikut tersnapshot di generasi baru (tidak ada bukti hilang)');
} else {
    ck($abort === '' && c2_state($db)['phase'] === 'done', 'T3c rollback selesai; penulis terlambat gagal sesudah renama (tabel hilang, tidak ada bukti hilang)');
}

// ---- T4 RB-09: restore — fence hilang + penulis aktif
$gen = (int)c2_state($db)['gen'];
@unlink(c2_fence_path($WR));
try { c2_restore($db, $WR, $BR); ck(false, 'T4a restore tanpa fence -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'fence tidak ada') !== false, 'T4a restore tanpa fence -> DITOLAK'); }
file_put_contents(c2_fence_path($WR), "b48\n");
file_put_contents('/tmp/b47-rblock.php', "<?php\nrequire '/var/www/html/db_config.php'; \$db = \$conn; \$db->select_db('$DBN');\n\$db->begin_transaction(); \$db->query(\"SELECT receipt_ref FROM `c2off_g{$gen}_{$claims}` LIMIT 1 FOR UPDATE\"); sleep(9); \$db->commit();\n");
shell_exec('nohup php /tmp/b47-rblock.php >/dev/null 2>&1 &');
sleep(1);
$t0 = microtime(true);
try { c2_restore($db, $WR, $BR, 5); ck(false, 'T4b restore gagal-tertutup saat penulis aktif'); }
catch (RuntimeException $e) { $dt = microtime(true) - $t0; ck($dt >= 4.5, "T4b restore gagal-tertutup saat penulis aktif ({$dt}s)"); }
sleep(9);
$r = c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T4c restore selesai sesudah penulis pergi: ' . implode(' | ', $r));
$want = $inserted ? 2 : 1; // cabang A: fixture + tulisan terlambat; cabang B: fixture saja
ck($db->query("SELECT COUNT(*) c FROM `$claims`")->fetch_assoc()['c'] == $want, "T4d klaim kembali utuh sesudah restore (harap $want)");

// ---- T5 SEC-05 + I5/I6: root tidak valid, tabrakan, no-op, arsip rusak
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'd');
try { c2_rollback($db, $WR, '', $WR); ck(false, 'T5a root backup di dalam webroot -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'di dalam webroot') !== false, 'T5a root backup di dalam webroot -> DITOLAK'); }
@mkdir('/tmp/b47-linktarget', 0777, true);
@unlink('/tmp/b47-linkroot'); symlink('/tmp/b47-linktarget', '/tmp/b47-linkroot');
try { c2_rollback($db, $WR, '', '/tmp/b47-linkroot'); ck(false, 'T5b root backup symlink -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'symlink') !== false, 'T5b root backup symlink -> DITOLAK'); }
c2_rollback($db, $WR, '', $BR);
$r = c2_rollback($db, $WR, '', $BR);
ck(strpos(implode(' ', $r), 'sudah selesai') !== false, 'T5c rollback ganda = no-op');
$gen = (int)$db->query("SELECT MAX(gen) g FROM c2_rb_gen")->fetch_assoc()['g'];
$db->query("DELETE FROM `c2arch_g{$gen}_{$P}_receipt_claims`");
try { c2_restore($db, $WR, $BR); ck(false, 'T5d restore menolak arsip rusak'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'tidak utuh') !== false || strpos($e->getMessage(), 'arsip') !== false, 'T5d restore menolak arsip rusak'); }

// ---- T6 rehearsal cutover kode-lama (webroot staging nyata)
$realWR = '/var/www/html';
$EP = ($P === 'qris') ? 'bayarQR' : 'paylist';
$notify = "http://127.0.0.1/$EP/notify.php";
function http_code(string $url): string {
    $c = curl_init($url); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_POST => true, CURLOPT_POSTFIELDS => '']);
    curl_exec($c); $code = (string)curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c); return $code;
}
@unlink($realWR . "/$EP/C2_FENCE");
$code = http_code($notify);
ck($code !== '503', "T6a hook netral tanpa fence: notify -> $code (bukan 503)");
c2_fence_raise($realWR);
ck(file_exists($realWR . "/$EP/C2_FENCE"), 'T6b1 fence naik lewat core mendarat di direktori adapter');
$code = http_code($notify);
ck($code === '503', "T6b fence naik: notify -> $code (harap 503)");
c2_fence_lower($db, $realWR);
$code = http_code($notify);
ck($code !== '503', "T6c buka terkendali: notify -> $code (bukan 503)");
ck(file_exists("/var/www/html/$EP/c2_fence.php"), 'T6d hook fence terpasang di staging');

// ---- T7 RB-13: fence per-adapter lewat core
c2_fence_raise($WR);
ck(file_exists(c2_fence_path($WR)), 'T7a fence naik lewat core di path adapter');
ck(strpos(c2_fence_path($WR), ($P === 'qris' ? '/bayarQR/' : '/paylist/')) !== false, 'T7b path fence cocok adapter (' . c2_fence_path($WR) . ')');
c2_fence_lower($db, $WR);
ck(!file_exists(c2_fence_path($WR)), 'T7c fence dicabut lewat core');

// ---- T8 RB-14: fill idempotent + arsip final tak tersentuh
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'e');
$snap = c2_snapshot($db);
$gen = (int)$db->query("SELECT MAX(gen) g FROM c2_rb_gen")->fetch_assoc()['g'] + 1;
c2_state_set($db, 'fenced', $gen);
c2_fence_raise($WR);
foreach (array_merge(c2_tables(), [$LOG]) as $t) c2_archive_prepare($db, $gen, $t, $snap);
foreach (array_merge(c2_tables(), [$LOG]) as $t) c2_archive_fill($db, $gen, $t, $snap);
ck($db->query("SELECT COUNT(*) c FROM `c2arch_g{$gen}_{$P}_receipt_claims`")->fetch_assoc()['c'] == 1, 'T8a fill pertama: arsip 1 baris');
// Crash sesudah fill sebelum transisi fase: resume fill
// tidak boleh menduplikasi.
foreach (array_merge(c2_tables(), [$LOG]) as $t) c2_archive_fill($db, $gen, $t, $snap);
ck($db->query("SELECT COUNT(*) c FROM `c2arch_g{$gen}_{$P}_receipt_claims`")->fetch_assoc()['c'] == 1, 'T8b fill ulang idempotent: arsip tetap 1 baris');
// Arsip final yang tidak cocok: prepare MENOLAK, bukan DROP.
$db->query("DELETE FROM `c2arch_g{$gen}_{$P}_receipt_claims`");
try { c2_archive_prepare($db, $gen, "{$P}_receipt_claims", $snap, 'exported'); ck(false, 'T8c arsip final tidak cocok -> MENOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'MENOLAK') !== false, 'T8c arsip final tidak cocok -> MENOLAK'); }
ck($db->query("SELECT COUNT(*) c FROM `c2arch_g{$gen}_{$P}_receipt_claims`")->fetch_assoc()['c'] == 0, 'T8d arsip rusak final TIDAK di-drop (bukti dipertahankan)');
c2_state_set($db, 'idle', 0);
c2_fence_lower($db, $WR);

// ---- T9 RB-15: restore ketat
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'f');
c2_rollback($db, $WR, '', $BR);
$gen = (int)$db->query("SELECT MAX(gen) g FROM c2_rb_gen")->fetch_assoc()['g'];
ck(c2_state($db)['phase'] === 'done', 'T9a rollback selesai');
c2_steps($db); // migrasi ulang: live kosong + baris seed
ck($db->query("SELECT COUNT(*) c FROM `$claims`")->fetch_assoc()['c'] == 0, 'T9b live pasca-migrasi-ulang kosong');
$r = c2_restore($db, $WR, $BR);
// Klaim harap 2: fixture 'e' (T8) masih live saat snapshot
// T9a + fixture 'f' (T9) — restore mengembalikan keduanya.
ck(c2_state($db)['phase'] === 'idle' && $db->query("SELECT COUNT(*) c FROM `$claims`")->fetch_assoc()['c'] == 2, 'T9c restore fresh: arsip dikembalikan lewat swap (klaim 2)');
c2_rollback($db, $WR, '', $BR);
$gen = (int)$db->query("SELECT MAX(gen) g FROM c2_rb_gen")->fetch_assoc()['g'];
c2_steps($db);
$db->query("INSERT INTO `{$P}_evidence_bindings` (evidence_key, log_id, target_id, action) VALUES ('shopee:102157168550777099', 999, 999, 'resolve')");
try { c2_restore($db, $WR, $BR); ck(false, 'T9d live bukan-fresh (binding asing) -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'bukan keadaan pasca-migrasi-ulang') !== false, 'T9d live bukan-fresh (binding asing) -> DITOLAK'); }
$db->query("DELETE FROM `{$P}_evidence_bindings` WHERE evidence_key = 'shopee:102157168550777099'");
$r = c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T9e restore sesudah bersih selesai');
c2_rollback($db, $WR, '', $BR);
$gen = (int)$db->query("SELECT MAX(gen) g FROM c2_rb_gen")->fetch_assoc()['g'];
@unlink("$BR/c2export-g$gen/export-$gen.sql");
@unlink("$BR/c2export-g$gen/manifest-g$gen.json");
try { c2_restore($db, $WR, $BR); ck(false, 'T9f ekspor+jurnal hilang -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'ekspor hilang') !== false, 'T9f ekspor+jurnal hilang -> DITOLAK'); }

// ---- T10 RB-16: restart berkunci + batasan topologi
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'g');
c2_rollback($db, $WR, 'exported', $BR);
$gen = (int)c2_state($db)['gen'];
// Restart saat operator lain memegang kunci -> DITOLAK.
// GET_LOCK per-koneksi: pemegangnya proses PHP terpisah.
file_put_contents('/tmp/b48-lock.php', "<?php\nrequire '/var/www/html/db_config.php'; \$db = \$conn; \$db->select_db('$DBN');\n\$db->query(\"SELECT GET_LOCK('c2_rollback', 10) g\"); sleep(15);\n");
shell_exec('nohup php /tmp/b48-lock.php >/dev/null 2>&1 &');
sleep(1);
try { c2_rollback_restart($db, $WR); ck(false, 'T10a restart saat kunci dipegang -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'proses lain') !== false, 'T10a restart saat kunci dipegang -> DITOLAK'); }
sleep(15); // tunggu pemegang kunci keluar
$r = c2_rollback($db, $WR, '', $BR); // selesaikan ke done
ck(c2_state($db)['phase'] === 'done', 'T10b rollback selesai ke done');
try { c2_rollback_restart($db, $WR); ck(false, 'T10c restart pada fase done -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'tidak boleh di-restart') !== false || strpos($e->getMessage(), 'topologi') !== false, 'T10c restart pada fase done -> DITOLAK'); }

// ---- T11 RB-17: pemeriksaan fence di titik tulis + tulisan log terlambat
// Tabel C2 live direnama pergi oleh rollback T10 — migrasi ulang dulu.
c2_steps($db);
if ($P === 'qris') {
    $db->query("CREATE TABLE IF NOT EXISTS `proforma` (`id` int NOT NULL AUTO_INCREMENT, `id_pelanggan` int DEFAULT NULL, `tagihan` bigint DEFAULT NULL, `addon` bigint DEFAULT 0, `biaya_instalasi` bigint DEFAULT 0, `pajak` bigint DEFAULT 0, `diskon` bigint DEFAULT 0, `total_tagihan` bigint DEFAULT NULL, `kode_unik` int DEFAULT NULL, `status` varchar(32) DEFAULT 'UNPAID', PRIMARY KEY (`id`)) ENGINE=InnoDB");
    $db->query("INSERT INTO `proforma` (id_pelanggan, tagihan, total_tagihan, kode_unik, status) VALUES (11000026, 160000, 160000, 103, 'UNPAID')");
    $profId = (int)$db->insert_id;
} else {
    $db->query("CREATE TABLE IF NOT EXISTS `payment` (`id` int NOT NULL AUTO_INCREMENT, `id_pelanggan` int DEFAULT NULL, `nama_pelanggan` varchar(128) DEFAULT '', `tagihan` bigint DEFAULT NULL, `kode_unik` int DEFAULT NULL, `status` varchar(32) DEFAULT 'UNPAID', PRIMARY KEY (`id`)) ENGINE=InnoDB");
    $db->query("INSERT INTO `payment` (id_pelanggan, nama_pelanggan, tagihan, kode_unik, status) VALUES (11000026, 'STG', 160000, 103, 'UNPAID')");
    $profId = (int)$db->insert_id;
}
// Nominal cocok kode-birth: 160000 + ceil(160000*0.007)=1120 + 103 = 161223.
$EP = ($P === 'qris') ? 'bayarQR' : 'paylist';
require_once "/var/www/html/$EP/" . ($P === 'qris' ? 'qris_match.php' : 'paylist_match.php');
$matchFn = ($P === 'qris') ? 'qris_match_notification' : 'paylist_match_notification';
$db->query("INSERT INTO `$LOG` (device, source_pkg, amount, raw_title, raw_text, notif_time, dedupe_key, match_status, receipt_ref)
            VALUES ('b48', 'com.pushnotif.shopeepaymerchantid', 161223, 'Pembayaran', 'transaksi 1021571685507770h', 'x', 'b48-h', 'logged', 'shopee:1021571685507770h')");
$logH = (int)$db->insert_id;
file_put_contents("/var/www/html/$EP/C2_FENCE", "b48\n");
$out = $matchFn($db, $logH);
ck(isset($out['note']) && strpos($out['note'], 'C2_FENCE') !== false, 'T11a matcher menolak tulis saat fence naik: ' . ($out['note'] ?? '(tanpa note)'));
ck($db->query("SELECT match_status FROM `$LOG` WHERE id = $logH")->fetch_assoc()['match_status'] === 'logged', 'T11b baris log tidak berubah saat ditolak');
ck($db->query("SELECT COUNT(*) c FROM `{$P}_receipt_claims` WHERE log_id = $logH")->fetch_assoc()['c'] == 0, 'T11b2 tidak ada klaim yang lahir saat ditolak');
@unlink("/var/www/html/$EP/C2_FENCE");
$out = $matchFn($db, $logH);
ck(($out['status'] ?? '') === 'matched', 'T11c matcher normal sesudah fence dicabut (status ' . ($out['status'] ?? '?') . ')');
ck($db->query("SELECT match_status FROM `$LOG` WHERE id = $logH")->fetch_assoc()['match_status'] === 'matched', 'T11c2 baris log matched sesudah fence dicabut');
// Tulisan log terlambat di jendela renama terdeteksi.
c2_rollback($db, $WR, 'exported', $BR);
$gen = (int)c2_state($db)['gen'];
$db->query("UPDATE `$LOG` SET receipt_ref = 'shopee:102157168550777100' WHERE id = $logH");
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T11d tulisan log terlambat -> RENAME DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'DITOLAK') !== false || strpos($e->getMessage(), 'tidak cocok') !== false, 'T11d tulisan log terlambat -> RENAME DITOLAK'); }
ck($db->query("SELECT receipt_ref FROM `$LOG` WHERE id = $logH")->fetch_assoc()['receipt_ref'] === 'shopee:102157168550777100', 'T11e tulisan terlambat utuh di live (tidak hilang)');
$r = c2_rollback_restart($db, $WR);
$r = c2_rollback($db, $WR, '', $BR, 60);
ck(c2_state($db)['phase'] === 'done', 'T11f generasi baru selesai sesudah restart');

// ---- T12 SEC-06: jurnal — symlink, manifest rusak, generasi salah
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'i');
c2_rollback($db, $WR, 'exported', $BR);
$gen = (int)c2_state($db)['gen'];
@mkdir('/tmp/b48-linktarget', 0777, true);
@unlink("$BR/c2export-g$gen"); rename("$BR/c2export-g$gen", '/tmp/b48-linktarget');
symlink('/tmp/b48-linktarget', "$BR/c2export-g$gen");
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T12a direktori generasi symlink -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'symlink') !== false, 'T12a direktori generasi symlink -> DITOLAK'); }
@unlink("$BR/c2export-g$gen"); rename('/tmp/b48-linktarget', "$BR/c2export-g$gen");
file_put_contents("$BR/c2export-g$gen/manifest-g$gen.json", '{"gen":999,"account":"' . c2a('account') . '"}');
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T12b manifest generasi salah -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'tidak cocok generasi') !== false, 'T12b manifest generasi salah -> DITOLAK'); }
file_put_contents("$BR/c2export-g$gen/manifest-g$gen.json", '{"gen":' . $gen . ',"account":"akun-asing","tmp":"x","final":"y","bytes":1,"sha256":"z"}');
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T12c manifest instalasi salah -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'tidak cocok generasi') !== false, 'T12c manifest instalasi salah -> DITOLAK'); }
@unlink("$BR/c2export-g$gen/manifest-g$gen.json");
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T12d final tanpa jurnal = tabrakan -> MENOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'tabrakan') !== false, 'T12d final tanpa jurnal = tabrakan -> MENOLAK'); }
@unlink("$BR/c2export-g$gen/export-$gen.sql");
$r = c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T12e resume sesudah ekspor+jurnal dibuang: ekspor ulang dari live -> done');

// ---- T13 uji mutasi: core tanpa pemeriksaan fence restore harus TERDETEKSI
$mutWBase = basename($wrapper, '.php') . '-mut.php';
file_put_contents('/tmp/b48-mut.php', "<?php
require '/tmp/$mutWBase';
require '/var/www/html/db_config.php';
\$db = \$conn; \$db->select_db('$DBN');
@unlink(c2_fence_path('/var/www/html'));
try { c2_restore(\$db, '/var/www/html', '$BR'); echo 'PROCEED'; }
catch (Throwable \$e) { echo 'REFUSED:' . \$e->getMessage(); }
");
$mut = file_get_contents('/tmp/c2_maintenance.php');
$mut = str_replace("if (!file_exists(c2_fence_path(\$webroot))) throw new RuntimeException('RESTORE DITOLAK: fence tidak ada — naikkan fence sebelum restore');", '', $mut);
$mut = str_replace("if (!file_exists(c2_fence_path(\$webroot))) throw new RuntimeException('RESTORE DITOLAK: fence hilang sebelum operasi berjalan di bawah kunci — pasang kembali fence sebelum restore');", '', $mut);
ck(strpos($mut, 'RESTORE DITOLAK: fence tidak ada') === false, 'T13a0 mutasi terbentuk (pemeriksaan fence dicopot)');
file_put_contents('/tmp/c2_maintenance-mut.php', $mut);
$mutW = file_get_contents($wrapper);
$mutW = str_replace("require_once __DIR__ . '/c2_maintenance.php';", "require_once '/tmp/c2_maintenance-mut.php';", $mutW);
ck(strpos($mutW, '/tmp/c2_maintenance-mut.php') !== false, 'T13a0b wrapper mutasi menunjuk core rusak');
file_put_contents("/tmp/$mutWBase", $mutW);
$det = shell_exec('php /tmp/b48-mut.php 2>&1');
ck(strpos($det, 'PROCEED') === 0, "T13a core rusak (tanpa pemeriksaan fence) restore BERJALAN tanpa fence — mutasi terdeteksi (berperilaku beda dari core utuh): $det");
file_put_contents('/tmp/b48-mut2.php', "<?php
require '$wrapper';
require '/var/www/html/db_config.php';
\$db = \$conn; \$db->select_db('$DBN');
@unlink(c2_fence_path('/var/www/html'));
try { c2_restore(\$db, '/var/www/html', '$BR'); echo 'TIDAK-DITOLAK'; }
catch (Throwable \$e) { echo 'DITOLAK:' . \$e->getMessage(); }
");
$det2 = shell_exec('php /tmp/b48-mut2.php 2>&1');
ck(strpos($det2, 'DITOLAK:') === 0 && strpos($det2, 'fence tidak ada') !== false, 'T13b core utuh menolak restore tanpa fence');

// ---- T14 RB-18: restore 'campur' — validasi ulang di bawah kunci + karantina
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'j');
c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T14a0 rollback selesai (dasar)');
// (a) Sisipan terlambat antara pra-cek dan kunci -> restore MENOLAK, baris utuh.
c2_steps($db); // migrasi ulang: live fresh
@unlink('/tmp/c2-test-prelock'); @unlink('/tmp/b49-w14a.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RESTORE_LOCK=15', '/tmp/b49-w14a.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prelock', 30), 'T14a1 pekerja jeda sebelum kunci restore');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:1021571685507770late', 999, '" . c2a('account') . "')");
ck(wait_worker('/tmp/b49-w14a.out', 40), 'T14a2 pekerja selesai sesudah sisipan terlambat');
$out14a = (string)@file_get_contents('/tmp/b49-w14a.out');
ck(strpos($out14a, 'EX|') === 0 && strpos($out14a, 'DITOLAK') !== false, 'T14a3 restore MENOLAK tulisan terlambat');
ck($db->query("SELECT COUNT(*) c FROM `{$P}_receipt_claims` WHERE receipt_ref = 'shopee:1021571685507770late'")->fetch_assoc()['c'] == 1, 'T14a4 klaim terlambat utuh (tidak terhapus)');
$db->query("DELETE FROM `{$P}_receipt_claims` WHERE receipt_ref = 'shopee:1021571685507770late'");
$r = c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T14a5 restore sesudah klaim dibersihkan -> idle');
// (b) Tulisan terlambat di jeda pra-rename -> karantina mempertahankannya.
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'j2');
c2_rollback($db, $WR, '', $BR);
c2_steps($db); // migrasi ulang: fresh
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b49-w14b.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=15', '/tmp/b49-w14b.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 30), 'T14b1 pekerja jeda sebelum RENAME restore');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:1021571685507770late', 999, '" . c2a('account') . "')");
ck(wait_worker('/tmp/b49-w14b.out', 40), 'T14b2 pekerja selesai sesudah sisipan terlambat');
$out14b = (string)@file_get_contents('/tmp/b49-w14b.out');
$gen14b = (int)$db->query("SELECT MAX(gen) g FROM c2_rb_gen")->fetch_assoc()['g'];
ck(strpos($out14b, 'OK|') === 0 && c2_state($db)['phase'] === 'disposition', 'T14b3 restore selesai DENGAN DISPOSISI (v8: bukan idle)');
ck($db->query("SELECT COUNT(*) c FROM `{$P}_receipt_claims` WHERE receipt_ref = 'shopee:1021571685507770j2'")->fetch_assoc()['c'] == 1, 'T14b4 klaim snapshot kembali di live');
ck($db->query("SELECT COUNT(*) c FROM `c2quar_g{$gen14b}_{$P}_receipt_claims` WHERE receipt_ref = 'shopee:1021571685507770late'")->fetch_assoc()['c'] == 1, 'T14b5 klaim terlambat ada di KARANTINA (dipertahankan, bukan dihapus)');
ck(strpos($out14b, 'karantina') !== false, 'T14b6 log restore mencatat karantina');
resolve_all_items($db, $gen14b);
ck(c2_state($db)['phase'] === 'idle' && !c2_disposition_pending($db), 'T14b7 disposisi diselesaikan -> idle');
// (c) Keadaan durable crash sesudah fase 'restoring'
//     dicatat tapi sebelum RENAME — dibangun persis
//     (fase diset manual; tanpa penghentian paksa).
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'j3');
c2_rollback($db, $WR, '', $BR);
c2_steps($db);
$gen14c = (int)$db->query("SELECT MAX(gen) g FROM c2_rb_gen")->fetch_assoc()['g'];
$db->query("UPDATE c2_rb_state SET phase = 'restoring' WHERE id = 1");
ck(c2_state($db)['phase'] === 'restoring' && c2_topology($db, $gen14c) === 'campur', 'T14c2 keadaan durable: fase restoring + campur');
$r = c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T14c3 resume restore -> idle');
// (d) Keadaan durable crash sesudah RENAME restore —
//     dibangun persis (RENAME atomik manual, fase
//     tetap 'restoring').
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'j4');
c2_rollback($db, $WR, '', $BR);
$gen14d = (int)$db->query("SELECT MAX(gen) g FROM c2_rb_gen")->fetch_assoc()['g'];
c2_steps($db);
$pairs = [];
foreach (c2_tables() as $t) { $pairs[] = "`$t` TO `c2quar_g{$gen14d}_$t`"; $pairs[] = "`c2off_g{$gen14d}_$t` TO `$t`"; }
$db->query('RENAME TABLE ' . implode(', ', $pairs));
$db->query("UPDATE c2_rb_state SET phase = 'restoring' WHERE id = 1");
ck(c2_state($db)['phase'] === 'restoring' && c2_topology($db, $gen14d) === 'live', 'T14d2 keadaan durable: fase restoring + live kembali');
$r = c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T14d3 resume restore idempotent -> idle');

// ---- T15 RB-16: restart — topologi dulu + catatan durable
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'k');
c2_rollback($db, $WR, 'exported', $BR);
$gen = (int)c2_state($db)['gen'];
$pairs = [];
foreach (c2_tables() as $t) $pairs[] = "`$t` TO `c2off_g{$gen}_$t`";
$db->query('RENAME TABLE ' . implode(', ', $pairs)); // keadaan durable pasca-swap, fase tetap exported
ck(c2_topology($db, $gen) === 'post-swap', 'T15a0 topologi pasca-swap');
try { c2_rollback_restart($db, $WR); ck(false, 'T15a restart exported+pasca-swap -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'topologi') !== false && strpos($e->getMessage(), 'post-swap') !== false, 'T15a restart exported+pasca-swap -> DITOLAK'); }
ck(c2_state($db)['phase'] === 'exported', 'T15a2 fase tetap exported (tidak direset)');
$r = c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T15a3 resume pasca-swap -> done');
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'l');
c2_rollback($db, $WR, 'exported', $BR);
$gen2 = (int)c2_state($db)['gen'];
$r = c2_rollback_restart($db, $WR);
ck(strpos(implode(' ', $r), 'ditinggalkan') !== false, 'T15b restart sah meninggalkan generasi');
ck($db->query("SELECT COUNT(*) c FROM c2_rb_abandoned WHERE gen = $gen2")->fetch_assoc()['c'] == 1, 'T15b2 generasi ditinggalkan tercatat durable (c2_rb_abandoned)');
ck(c2_state($db)['phase'] === 'idle', 'T15b3 fase kembali idle sesudah restart');
$r = c2_rollback($db, $WR, '', $BR);
$gen3 = (int)$db->query("SELECT MAX(gen) g FROM c2_rb_gen")->fetch_assoc()['g'];
c2_steps($db);
ck(c2_topology($db, $gen3) === 'campur', 'T15c0 topologi campur');
try { c2_rollback_restart($db, $WR); ck(false, 'T15c restart campur -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'topologi') !== false, 'T15c restart campur -> DITOLAK'); }
$r = c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T15c2 restore fresh sesudah penolakan -> idle');

// ---- T16 RB-17: resume pasca-swap cek fence+drain; ledger dilacak
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'm');
c2_rollback($db, $WR, 'exported', $BR);
$gen = (int)c2_state($db)['gen'];
$pairs = [];
foreach (c2_tables() as $t) $pairs[] = "`$t` TO `c2off_g{$gen}_$t`";
$db->query('RENAME TABLE ' . implode(', ', $pairs));
@unlink(c2_fence_path($WR));
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T16a resume pasca-swap tanpa fence -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'fence hilang') !== false, 'T16a resume pasca-swap tanpa fence -> DITOLAK'); }
file_put_contents(c2_fence_path($WR), "b49\n");
$r = c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T16a2 resume pasca-swap sesudah fence kembali -> done');
$ledT = ($P === 'qris') ? 'proforma' : 'payment';
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'n');
c2_rollback($db, $WR, 'exported', $BR);
$db->query("UPDATE `$ledT` SET tagihan = tagihan + 1 WHERE id = $profId");
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T16b perubahan ledger -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'berubah') !== false || strpos($e->getMessage(), 'tidak cocok') !== false, 'T16b perubahan ledger -> DITOLAK'); }
$db->query("UPDATE `$ledT` SET tagihan = tagihan - 1 WHERE id = $profId");
$r = c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T16b2 resume sesudah ledger dikembalikan -> done');
$gen16 = (int)$db->query("SELECT MAX(gen) g FROM c2_rb_gen")->fetch_assoc()['g'];
$db->query("UPDATE `$ledT` SET tagihan = tagihan + 1 WHERE id = $profId");
try { c2_restore($db, $WR, $BR); ck(false, 'T16c perubahan ledger -> restore DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'ledger') !== false, 'T16c perubahan ledger -> restore DITOLAK'); }
ck(c2_topology($db, $gen16) === 'post-swap', 'T16c2 swap BELUM terjadi (topologi tetap pasca-swap)');
$db->query("UPDATE `$ledT` SET tagihan = tagihan - 1 WHERE id = $profId");
$r = c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T16c3 restore sesudah ledger dikembalikan -> idle');

// ---- T17 SEC-06: jurnal temp + keadaan durable crash (dibangun persis)
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'o');
c2_rollback($db, $WR, 'fenced', $BR);
$gen = (int)c2_state($db)['gen'];
@mkdir("$BR/c2export-g$gen", 0700, true);
file_put_contents("$BR/c2export-g$gen/manifest-g$gen.json.tmp", 'sampah-bukan-json');
$r = c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T17a resume dengan jurnal temp tertinggal -> done');
$quars = glob("$BR/c2export-g$gen/manifest-g$gen.json.tmp.quarantine-*");
ck(count($quars) === 1, 'T17a2 jurnal temp dikarantina (bukan gagal)');
ck(is_array(json_decode((string)file_get_contents("$BR/c2export-g$gen/manifest-g$gen.json"), true)), 'T17a3 jurnal final valid');
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'p');
// Keadaan durable crash sesudah publikasi sebelum
// metadata — dibangun persis: rollback berhenti di
// 'archived', lalu c2_export dipanggil langsung
// dengan stopAfter 'published' (jurnal + ekspor
// terbit, fase tidak maju, metadata tidak tercatat).
c2_rollback($db, $WR, 'archived', $BR);
$gen = (int)c2_state($db)['gen'];
c2_export($db, $gen, $BR, 'published');
$st = c2_state($db);
$meta = $db->query("SELECT export_published FROM c2_rb_gen WHERE gen = $gen")->fetch_assoc();
ck($st['phase'] === 'archived' && (int)$meta['export_published'] === 0, 'T17b2 keadaan durable persis: fase archived, metadata belum tercatat (bukan exported)');
ck(file_exists("$BR/c2export-g$gen/manifest-g$gen.json") && file_exists("$BR/c2export-g$gen/export-$gen.sql"), 'T17b3 jurnal + ekspor final ada');
$r = c2_rollback($db, $WR, '', $BR);
$meta = $db->query("SELECT export_published FROM c2_rb_gen WHERE gen = $gen")->fetch_assoc();
ck(c2_state($db)['phase'] === 'done' && (int)$meta['export_published'] === 1, 'T17b4 resume mengadopsi dari jurnal -> done, metadata tercatat');
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'q');
// Keadaan durable crash sesudah RENAME rollback —
// dibangun persis seperti T1 (RENAME manual, fase
// tetap 'exported').
c2_rollback($db, $WR, 'exported', $BR);
$gen = (int)c2_state($db)['gen'];
$pairs = [];
foreach (c2_tables() as $t) $pairs[] = "`$t` TO `c2off_g{$gen}_$t`";
$db->query('RENAME TABLE ' . implode(', ', $pairs));
ck(c2_state($db)['phase'] === 'exported' && c2_topology($db, $gen) === 'post-swap', 'T17c2 keadaan durable: fase exported + pasca-swap');
$r = c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T17c3 resume pasca-swap -> done');
c2_steps($db);
$logA = fixture($db, $P, $LOG, 'r');
// Keadaan durable crash sebelum RENAME rollback =
// persis keadaan sesudah stopAfter 'exported'.
c2_rollback($db, $WR, 'exported', $BR);
$gen = (int)c2_state($db)['gen'];
ck(c2_state($db)['phase'] === 'exported' && c2_topology($db, $gen) === 'live', 'T17d2 keadaan durable: fase exported + live utuh');
$r = c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T17d3 resume -> done');

// ---- T18 uji mutasi RB-18: core dengan DROP (bukan karantina) harus TERDETEKSI
$mut = file_get_contents('/tmp/c2_maintenance.php');
$anchor = <<<'MUT'
        $pairs = [];
        foreach (c2_tables() as $t) { $pairs[] = "`$t` TO `c2quar_g{$gen}_$t`"; $pairs[] = "`c2off_g{$gen}_$t` TO `$t`"; }
        c2_q($db, 'RENAME TABLE ' . implode(', ', $pairs));
        $live = c2_snapshot($db);
        if ($live !== $snap) throw new RuntimeException('restore gagal: snapshot live sesudah swap tidak cocok');
MUT;
$anchor .= "\n" . <<<'MUT2'
        // RB-19 (v8): baris tak terduga di karantina =
        // disposisi unresolved yang DURABLE (bukan lagi
        // sekadar peringatan): state TIDAK menjadi idle
        // dan fence tidak bisa dicabut sampai operator
        // menyelesaikan disposisi generasi ini.
        $bad = c2_quarantine_check($db, $gen);
        c2_test_pause('C2_TEST_PAUSE_AFTER_RENAME', 'c2-test-postrename');
        if ($bad > 0) {
            c2_state_set($db, 'disposition', $gen);
            $log[] = "restore selesai DENGAN DISPOSISI: $bad tabel karantina berisi tulisan terlambat — tercatat di c2_rb_disposition (generasi $gen); fence TETAP naik sampai semua item disposisi resolved";
            return $log;
        }
MUT2;
ck(strpos($mut, 'c2quar_g') !== false && strpos($mut, $anchor) !== false, 'T18a0 jangkar mutasi ditemukan di core v8');
$mutDrop = <<<'MUT3'
        foreach (c2_tables() as $t) c2_q($db, "DROP TABLE `$t`");
        $pairs = [];
        foreach (c2_tables() as $t) $pairs[] = "`c2off_g{$gen}_$t` TO `$t`";
        c2_q($db, 'RENAME TABLE ' . implode(', ', $pairs));
        $live = c2_snapshot($db);
        if ($live !== $snap) throw new RuntimeException('restore gagal: snapshot live sesudah swap tidak cocok');
MUT3;
$mut = str_replace($anchor, $mutDrop, $mut);
ck(strpos($mut, 'TO `c2quar_g') === false, 'T18a0b mutasi terbentuk (karantina diganti DROP)');
file_put_contents('/tmp/c2_maintenance-mut7.php', $mut);
$mutW = file_get_contents($wrapper);
$mutW = str_replace("require_once __DIR__ . '/c2_maintenance.php';", "require_once '/tmp/c2_maintenance-mut7.php';", $mutW);
file_put_contents('/tmp/b50-wrapper-mut.php', $mutW);
file_put_contents('/tmp/b50-worker-mut.php', "<?php
require '/tmp/b50-wrapper-mut.php';
require '/var/www/html/db_config.php';
\$db = \$conn; \$db->select_db('$DBN');
\$WR = '/tmp/b47-webroot'; \$BR = '/tmp/b47-backuproot';
try { \$r = c2_restore(\$db, \$WR, \$BR); echo 'OK|' . implode(' | ', \$r); }
catch (Throwable \$e) { echo 'EX|' . \$e->getMessage(); }
");
c2_steps($db);
$logA = fixture($db, $P, $LOG, 's');
c2_rollback($db, $WR, '', $BR);
c2_steps($db); // migrasi ulang: fresh
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b49-w18.out');
$pid = launch('/tmp/b50-worker-mut.php', 'C2_TEST_PAUSE_BEFORE_RENAME=15', '/tmp/b49-w18.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 30), 'T18a1 pekerja-rusak jeda sebelum RENAME');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:1021571685507770late', 999, '" . c2a('account') . "')");
ck(wait_worker('/tmp/b49-w18.out', 40), 'T18a2 pekerja-rusak selesai');
$out18 = (string)@file_get_contents('/tmp/b49-w18.out');
ck(strpos($out18, 'OK|') === 0, 'T18a3 core rusak tetap menyelesaikan restore (DROP, bukan karantina)');
ck($db->query("SELECT COUNT(*) c FROM `{$P}_receipt_claims` WHERE receipt_ref = 'shopee:1021571685507770late'")->fetch_assoc()['c'] == 0, 'T18a4 core rusak MENGHAPUS klaim terlambat — mutasi terdeteksi (berbeda dari core utuh T14b)');


// ===== T19 RB-19: klaim terlambat masuk karantina -> disposisi
c2_steps($db); $gen = 0;
try { c2_rollback($db, $WR, '', $BR); $gen = (int)c2_state($db)['gen']; ck($gen > 0, 'T19a rollback selesai (dasar)'); }
catch (Throwable $e) { ck(false, 'T19a rollback: ' . $e->getMessage()); }
$db->query("DROP TABLE IF EXISTS " . implode(', ', array_map(fn($t) => "`$t`", c2_tables())));
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b50-w19.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=20', '/tmp/b50-w19.out');
ck(wait_file('/tmp/c2-test-prerename', 25), 'T19b pekerja jeda sebelum RENAME restore');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:1021571685507710999', 999, '" . c2a('account') . "')");
ck(wait_worker('/tmp/b50-w19.out', 90), 'T19c pekerja restore selesai');
ck(strpos((string)@file_get_contents('/tmp/b50-w19.out'), 'OK|') === 0, 'T19c2 pekerja restore menjawab OK');
$st = c2_state($db);
ck($st['phase'] === 'disposition' && (int)$st['gen'] === $gen, 'T19d state = disposition (BUKAN idle)');
$pend = c2_disposition_pending($db);
ck(count($pend) >= 1 && (int)$pend[0]['gen'] === $gen, 'T19e disposisi unresolved tercatat');
$qc = (int)$db->query("SELECT COUNT(*) c FROM `c2quar_g{$gen}_{$P}_receipt_claims`")->fetch_assoc()['c'];
ck($qc === 1, 'T19f klaim terlambat utuh di karantina');
try { c2_fence_lower($db, $WR); ck(false, 'T19g fence_lower -> DITOLAK selama disposisi'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'disposisi') !== false, 'T19g fence_lower -> DITOLAK selama disposisi'); }
ck(file_exists(c2_fence_path($WR)), 'T19g2 berkas fence tetap ada');
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T19h rollback baru -> DITOLAK selama disposisi'); }
catch (Throwable $e) { ck(true, 'T19h rollback baru -> DITOLAK selama disposisi'); }
resolve_all_items($db, $gen);
ck(c2_state($db)['phase'] === 'idle' && !c2_disposition_pending($db), 'T19i resolve -> idle + tanpa pending');
try { c2_fence_lower($db, $WR); ck(!file_exists(c2_fence_path($WR)), 'T19j fence_lower lolos sesudah resolve'); }
catch (Throwable $e) { ck(false, 'T19j fence_lower: ' . $e->getMessage()); }

// ===== T20 RB-19: crash sesudah renama campur -> resume tidak idle
c2_steps($db); $gen = 0;
try { c2_rollback($db, $WR, '', $BR); $gen = (int)c2_state($db)['gen']; ck($gen > 0, 'T20a rollback selesai (dasar)'); }
catch (Throwable $e) { ck(false, 'T20a rollback: ' . $e->getMessage()); }
$db->query("DROP TABLE IF EXISTS " . implode(', ', array_map(fn($t) => "`$t`", c2_tables())));
c2_steps($db);
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:1021571685507710888', 998, '" . c2a('account') . "')");
$pairs = [];
foreach (c2_tables() as $t) { $pairs[] = "`$t` TO `c2quar_g{$gen}_$t`"; $pairs[] = "`c2off_g{$gen}_$t` TO `$t`"; }
$db->query('RENAME TABLE ' . implode(', ', $pairs));
$db->query("UPDATE c2_rb_state SET phase = 'restoring', gen = $gen WHERE id = 1");
ck(c2_topology($db, $gen) === 'live', 'T20b keadaan durable: pasca-renama + fase restoring');
try { c2_restore($db, $WR, $BR); ck(true, 'T20c resume restore berjalan'); }
catch (Throwable $e) { ck(false, 'T20c resume restore: ' . $e->getMessage()); }
ck(c2_state($db)['phase'] === 'disposition', 'T20d resume TIDAK idle — disposition');
ck(count(c2_disposition_pending($db)) >= 1, 'T20e disposisi tercatat dari resume');
resolve_all_items($db, $gen);
ck(c2_state($db)['phase'] === 'idle', 'T20f resolve -> idle');

// ===== T21 RB-19: isi seed diubah (count 1) -> restore DITOLAK
c2_steps($db); $gen = 0;
try { c2_rollback($db, $WR, '', $BR); $gen = (int)c2_state($db)['gen']; ck($gen > 0, 'T21a rollback selesai (dasar)'); }
catch (Throwable $e) { ck(false, 'T21a rollback: ' . $e->getMessage()); }
$db->query("DROP TABLE IF EXISTS " . implode(', ', array_map(fn($t) => "`$t`", c2_tables())));
c2_steps($db);
$cfgT = c2_tables()[4];
$db->query("UPDATE `$cfgT` SET enabled = 1");
ck(!c2_fresh_live($db), 'T21b fresh_live menolak isi seed yang diubah');
try { c2_restore($db, $WR, $BR); ck(false, 'T21c restore -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'bukan keadaan') !== false, 'T21c restore -> DITOLAK'); }
ck(c2_state($db)['phase'] === 'done', 'T21d fase tetap done');
$db->query("UPDATE `$cfgT` SET enabled = 0");
try { c2_restore($db, $WR, $BR); ck(c2_state($db)['phase'] === 'idle', 'T21e seed diperbaiki -> restore -> idle'); }
catch (Throwable $e) { ck(false, 'T21e restore: ' . $e->getMessage()); }

// ===== T22 RB-16: crash antara INSERT abandoned dan reset state
c2_steps($db);
try { c2_rollback($db, $WR, 'exported', $BR); ck(true, 'T22a rollback -> exported'); }
catch (Throwable $e) { ck(false, 'T22a rollback: ' . $e->getMessage()); }
$gen = (int)c2_state($db)['gen'];
$db->query("INSERT INTO c2_rb_abandoned (gen, phase, reason) VALUES ($gen, 'exported', 'restart operator') ON DUPLICATE KEY UPDATE phase = VALUES(phase)");
ck(c2_state($db)['phase'] === 'exported', 'T22b keadaan crash: abandoned tercatat, state belum reset');
try { c2_rollback_restart($db, $WR); ck(true, 'T22c restart ulang berjalan'); }
catch (Throwable $e) { ck(false, 'T22c restart: ' . $e->getMessage()); }
$ab = (int)$db->query("SELECT COUNT(*) c FROM c2_rb_abandoned WHERE gen = $gen")->fetch_assoc()['c'];
ck($ab === 1, 'T22d tepat 1 baris abandoned untuk generasi itu');
ck(c2_state($db)['phase'] === 'idle', 'T22e state idle sesudah restart');

// ===== T23 ledger diperluas: perubahan pelanggan memblokir resume
c2_steps($db); fixture($db, $P, $LOG, 'p23');
$db->query("INSERT INTO `pelanggan` (id_pelanggan, status, masa_aktif) VALUES ('STG-B50', 'PAID', 30)");
try { c2_rollback($db, $WR, 'exported', $BR); ck(true, 'T23a rollback -> exported'); }
catch (Throwable $e) { ck(false, 'T23a rollback: ' . $e->getMessage()); }
$db->query("UPDATE `pelanggan` SET masa_aktif = 29 WHERE id_pelanggan = 'STG-B50'");
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T23b perubahan pelanggan -> DITOLAK'); }
catch (RuntimeException $e) { ck(strpos($e->getMessage(), 'snapshot') !== false || strpos($e->getMessage(), 'berubah') !== false, 'T23b perubahan pelanggan -> DITOLAK'); }
$db->query("UPDATE `pelanggan` SET masa_aktif = 30 WHERE id_pelanggan = 'STG-B50'");
try { c2_rollback($db, $WR, '', $BR); ck(c2_state($db)['phase'] === 'done', 'T23c resume sesudah dikembalikan -> done'); }
catch (Throwable $e) { ck(false, 'T23c resume: ' . $e->getMessage()); }
try { c2_restore($db, $WR, $BR); ck(c2_state($db)['phase'] === 'idle', 'T23d restore -> idle'); }
catch (Throwable $e) { ck(false, 'T23d restore: ' . $e->getMessage()); }


// ===== T24 RB-19 v10: resolusi PER ITEM + finalisasi persamaan
c2_steps($db); fixture($db, $P, $LOG, 't24');
$db->query("INSERT INTO pelanggan (id_pelanggan, masa_aktif) VALUES ('STG-B52', 30) ON DUPLICATE KEY UPDATE masa_aktif = 30");
$gen = 0;
try { c2_rollback($db, $WR, '', $BR); $gen = (int)c2_state($db)['gen']; ck($gen > 0, 'T24a rollback selesai (dasar)'); }
catch (Throwable $e) { ck(false, 'T24a rollback: ' . $e->getMessage()); }
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b52-w24.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=20', '/tmp/b52-w24.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 25), 'T24b pekerja jeda sebelum RENAME restore');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550772401', 999, '" . c2a('account') . "')");
$db->query("INSERT INTO `{$P}_evidence_bindings` (evidence_key, log_id, target_id, action) VALUES ('shopee:102157168550772402', 999, 999, 'resolve')");
ck(wait_worker('/tmp/b52-w24.out', 40), 'T24c pekerja restore selesai');
ck(c2_state($db)['phase'] === 'disposition', 'T24d state = disposition');
$items = c2_disposition_items_pending($db, $gen);
ck(count(c2_disposition_pending($db)) === 2 && count($items) === 2, 'T24e dua agregat + dua ITEM tercatat (klaim + binding)');
$iC = 'claim:shopee:102157168550772401'; $iB = 'binding:shopee:102157168550772402';
try { c2_disposition_resolve_item($db, $gen, $iC, 'op-uji', 'rejected', 'bukti-x', ''); ck(false, 'T24f note kosong -> DITOLAK'); }
catch (Throwable $e) { ck(strpos($e->getMessage(), 'catatan') !== false, 'T24f note kosong -> DITOLAK'); }
try { c2_disposition_resolve_item($db, $gen, $iC, '', 'rejected', 'bukti-x', 'catatan'); ck(false, 'T24g operator kosong -> DITOLAK'); }
catch (Throwable $e) { ck(true, 'T24g operator kosong -> DITOLAK'); }
try { c2_disposition_resolve_item($db, $gen, $iC, 'op-uji', 'settled', 'bukti-x', 'catatan'); ck(false, 'T24h settled lewat resolve_item -> DITOLAK'); }
catch (Throwable $e) { ck(strpos($e->getMessage(), 'settle_item') !== false, 'T24h settled lewat resolve_item -> DITOLAK'); }
try { c2_disposition_resolve_item($db, $gen, $iC, 'op-uji', 'evidence_loss', 'bukti-x', 'catatan'); ck(false, 'T24i evidence_loss pada baris nyata -> DITOLAK'); }
catch (Throwable $e) { ck(true, 'T24i evidence_loss pada baris nyata -> DITOLAK'); }
c2_disposition_resolve_item($db, $gen, $iB, 'b57-harness', 'rejected', 'bukti-tolak-001', 'binding terlambat tidak cocok pembayaran mana pun');
ck(c2_state($db)['phase'] === 'disposition' && count(c2_disposition_items_pending($db, $gen)) === 1, 'T24j resolusi parsial -> state TETAP disposition, 1 item tersisa');
$r = c2_disposition_resolve_item($db, $gen, $iB, 'b57-harness', 'rejected', 'bukti-tolak-001', 'binding terlambat tidak cocok pembayaran mana pun');
ck(strpos($r, 'idempoten') !== false, 'T24k resolusi duplikat data sama -> idempoten');
try { c2_disposition_resolve_item($db, $gen, $iB, 'b57-harness', 'rejected', 'bukti-lain', 'catatan'); ck(false, 'T24l resolusi ulang bukti berbeda -> DITOLAK'); }
catch (Throwable $e) { ck(true, 'T24l resolusi ulang bukti berbeda -> DITOLAK'); }
$db->query("UPDATE pelanggan SET masa_aktif = masa_aktif + 1 WHERE id_pelanggan = 'STG-B52'");
try { c2_disposition_resolve_item($db, $gen, $iC, 'b57-harness', 'rejected', 'bukti-tolak-002', 'klaim terlambat ditolak'); ck(false, 'T24m finalisasi dengan ledger rusak -> DITOLAK'); }
catch (Throwable $e) { ck(strpos($e->getMessage(), 'FINALISASI DITOLAK') !== false, 'T24m finalisasi dengan ledger rusak -> DITOLAK'); }
ck(c2_state($db)['phase'] === 'disposition', 'T24n state tetap disposition sesudah finalisasi gagal');
$db->query("UPDATE pelanggan SET masa_aktif = masa_aktif - 1 WHERE id_pelanggan = 'STG-B52'");
c2_disposition_finalize($db, $gen);
ck(c2_state($db)['phase'] === 'idle' && !c2_disposition_items_pending($db), 'T24o finalize terpisah -> idle');

// ===== T25 RB-20: fence_lower berkunci + syarat fase aman
c2_steps($db); fixture($db, $P, $LOG, 't25');
c2_rollback($db, $WR, 'exported', $BR);
ck(c2_state($db)['phase'] === 'exported', 'T25a0 rollback berhenti di exported');
try { c2_fence_lower($db, $WR); ck(false, 'T25a fence_lower pada exported -> DITOLAK'); }
catch (Throwable $e) { ck(strpos($e->getMessage(), 'FENCE DITOLAK') !== false, 'T25a fence_lower pada exported -> DITOLAK'); }
ck(file_exists(c2_fence_path($WR)), 'T25a2 berkas fence tetap ada');
c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T25a3 rollback diteruskan -> done');
c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T25a4 restore -> idle');
// kunci operator dipegang proses lain -> fence_lower DITOLAK
file_put_contents('/tmp/b51-lock.php', "<?php\nrequire '/var/www/html/db_config.php'; \$db = \$conn; \$db->select_db('$DBN');\n\$db->query(\"SELECT GET_LOCK('c2_rollback', 10) g\"); sleep(16);\n");
shell_exec('nohup php /tmp/b51-lock.php >/dev/null 2>&1 &');
sleep(3);
try { c2_fence_lower($db, $WR); ck(false, 'T25b fence_lower saat kunci dipegang -> DITOLAK'); }
catch (Throwable $e) { ck(true, 'T25b fence_lower saat kunci dipegang -> DITOLAK'); }
sleep(5);
// crash SEBELUM quarantine check: swap selesai, fase restoring, kind mixed, disposisi belum tercatat
c2_steps($db); fixture($db, $P, $LOG, 't25c');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550772501', 999, '" . c2a('account') . "')");
$pairs = [];
foreach (c2_tables() as $t) { $pairs[] = "`$t` TO `c2quar_g{$gen}_$t`"; $pairs[] = "`c2off_g{$gen}_$t` TO `$t`"; }
$db->query('RENAME TABLE ' . implode(', ', $pairs));
c2_state_set($db, 'restoring', $gen);
c2_state_set_restore_kind($db, 'mixed');
ck(c2_topology($db, $gen) === 'live' && !c2_disposition_pending($db), 'T25c0 keadaan crash terpasang (live + restoring + tanpa disposisi)');
try { c2_fence_lower($db, $WR); ck(false, 'T25c fence_lower pada restoring -> DITOLAK'); }
catch (Throwable $e) { ck(strpos($e->getMessage(), 'FENCE DITOLAK') !== false, 'T25c fence_lower pada restoring -> DITOLAK'); }
c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'disposition' && count(c2_disposition_pending($db)) === 1, 'T25d resume restore mencatat disposisi -> disposition');
resolve_all_items($db, $gen);
ck(c2_state($db)['phase'] === 'idle', 'T25e resolve -> idle');
try { c2_fence_lower($db, $WR); ck(!file_exists(c2_fence_path($WR)), 'T25f fence_lower lolos pada idle'); }
catch (Throwable $e) { ck(false, 'T25f fence_lower: ' . $e->getMessage()); }

// ===== T26 RB-20: tabel karantina HILANG pada restore campuran
c2_steps($db); fixture($db, $P, $LOG, 't26');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
$pairs = [];
foreach (c2_tables() as $t) { $pairs[] = "`$t` TO `c2quar_g{$gen}_$t`"; $pairs[] = "`c2off_g{$gen}_$t` TO `$t`"; }
$db->query('RENAME TABLE ' . implode(', ', $pairs));
$db->query("DROP TABLE `c2quar_g{$gen}_{$P}_evidence_watch`");
c2_state_set($db, 'restoring', $gen);
c2_state_set_restore_kind($db, 'mixed');
c2_restore($db, $WR, $BR);
$iMiss = 'missing:' . $P . '_evidence_watch';
try { c2_disposition_resolve_item($db, $gen, $iMiss, 'op-uji', 'rejected', 'bukti-x', 'catatan'); ck(false, 'T26a0 item hilang + rejected -> DITOLAK'); }
catch (Throwable $e) { ck(strpos($e->getMessage(), 'evidence_loss') !== false, 'T26a0 item hilang + rejected -> DITOLAK'); }
try { c2_disposition_settle_item($db, $gen, $iMiss, 'op-uji'); ck(false, 'T26a1 item hilang + settle -> DITOLAK'); }
catch (Throwable $e) { ck(true, 'T26a1 item hilang + settle -> DITOLAK'); }
$pend = c2_disposition_pending($db);
$adaHilang = false;
foreach ($pend as $row) if ($row['tbl'] === $P . '_evidence_watch' && (int)$row['rows_found'] === -1) $adaHilang = true;
ck(c2_state($db)['phase'] === 'disposition' && $adaHilang, 'T26a tabel karantina hilang -> disposisi tercatat (rows_found -1), BUKAN dilewati');
resolve_all_items($db, $gen);
ck(c2_state($db)['phase'] === 'idle', 'T26b resolve -> idle');

// ===== T27 RB-17: sapu tulisan terlambat di saldo_history (ledger baru)
c2_steps($db); fixture($db, $P, $LOG, 't27');
c2_rollback($db, $WR, 'exported', $BR);
$db->query("INSERT INTO saldo_history (username, saldo_after) VALUES ('b51-sweep', 12345)");
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T27a resume dengan saldo_history berubah -> DITOLAK'); }
catch (Throwable $e) { ck(true, 'T27a resume dengan saldo_history berubah -> DITOLAK'); }
$db->query("DELETE FROM saldo_history WHERE username = 'b51-sweep'");
c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T27b resume bersih -> done');
c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T27c restore -> idle');


// ===== T28 SEC-06 v10: hasil sync diperiksa — gagal = fail-closed
c2_steps($db); fixture($db, $P, $LOG, 't28');
putenv('C2_TEST_SYNC_FAIL=1');
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T28a rollback dengan sync gagal -> DITOLAK'); }
catch (Throwable $e) { ck(strpos($e->getMessage(), 'SYNC GAGAL') !== false, 'T28a rollback dengan sync gagal -> DITOLAK'); }
putenv('C2_TEST_SYNC_FAIL');
ck(c2_state($db)['phase'] !== 'done', 'T28b generasi TIDAK done (publikasi tidak durable)');
ck(count(glob("$BR/c2export-g*/manifest-g*.json")) >= 1, 'T28c jurnal dipertahankan untuk resume');
c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T28d resume bersih -> done');
c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T28e restore -> idle');

// ===== T29 RB-17 v10: tulisan ledger-saja pada resume pasca-swap
c2_steps($db); fixture($db, $P, $LOG, 't29');
$db->query("INSERT INTO pelanggan (id_pelanggan, masa_aktif) VALUES ('STG-B52', 30) ON DUPLICATE KEY UPDATE masa_aktif = 30");
@unlink('/tmp/c2-test-postrename'); @unlink('/tmp/b52-w29.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' rollback', 'C2_TEST_PAUSE_AFTER_RENAME=30', '/tmp/b52-w29.out');
ck($pid > 0 && wait_file('/tmp/c2-test-postrename', 25), 'T29a pekerja jeda sesudah RENAME rollback');
$db->query("UPDATE pelanggan SET masa_aktif = 31 WHERE id_pelanggan = 'STG-B52'");
shell_exec('kill -9 ' . $pid);
sleep(1);
ck(c2_state($db)['phase'] === 'exported' && c2_topology($db, (int)c2_state($db)['gen']) === 'post-swap', 'T29b keadaan crash pasca-swap terpasang');
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T29c resume pasca-swap + ledger berubah -> DITOLAK'); }
catch (Throwable $e) { ck(strpos($e->getMessage(), 'ledger berubah') !== false, 'T29c resume pasca-swap + ledger berubah -> DITOLAK'); }
$db->query("UPDATE pelanggan SET masa_aktif = 30 WHERE id_pelanggan = 'STG-B52'");
c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T29d resume bersih -> done');
c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T29e restore -> idle');

// ===== T30 RB-20 v10: fence_lower idle menuntut topologi live
c2_steps($db); fixture($db, $P, $LOG, 't30');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
ck(c2_state($db)['phase'] === 'done', 'T30a rollback -> done');
c2_state_set($db, 'idle', $gen);
try { c2_fence_lower($db, $WR); ck(false, 'T30b fence_lower idle + topologi pasca-swap -> DITOLAK'); }
catch (Throwable $e) { ck(strpos($e->getMessage(), 'FENCE DITOLAK') !== false, 'T30b fence_lower idle + topologi pasca-swap -> DITOLAK'); }
c2_state_set($db, 'done', $gen);
c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T30c restore -> idle (gen 0)');
try { c2_fence_lower($db, $WR); ck(!file_exists(c2_fence_path($WR)), 'T30d fence_lower lolos pada idle gen 0'); }
catch (Throwable $e) { ck(false, 'T30d fence_lower: ' . $e->getMessage()); }

// ===== T31 RB-19/RB-21 v10: settlement PER PEMBAYARAN (dua klaim satu tabel)
c2_steps($db);
$srcT = ($P === 'qris') ? 'proforma' : 'payment';
$mid = ($P === 'qris') ? 'matched_id_proforma' : 'matched_id_payment';
if ($P === 'qris') { $db->query("INSERT INTO proforma (id_pelanggan, tagihan, total_tagihan, kode_unik, status) VALUES (11000026, 160000, 160000, 103, 'UNPAID')"); $pf1 = (int)$db->insert_id; $db->query("INSERT INTO proforma (id_pelanggan, tagihan, total_tagihan, kode_unik, status) VALUES (11000026, 160000, 160000, 104, 'UNPAID')"); $pf2 = (int)$db->insert_id; }
else { $db->query("INSERT INTO payment (id_pelanggan, nama_pelanggan, tagihan, kode_unik, status) VALUES (11000026, 'STG', 160000, 103, 'UNPAID')"); $pf1 = (int)$db->insert_id; $db->query("INSERT INTO payment (id_pelanggan, nama_pelanggan, tagihan, kode_unik, status) VALUES (11000026, 'STG', 160000, 104, 'UNPAID')"); $pf2 = (int)$db->insert_id; }
$R1 = 'shopee:102157168550773101'; $R2 = 'shopee:102157168550773102';
$db->query("INSERT INTO `$LOG` (device, source_pkg, amount, raw_title, raw_text, notif_time, dedupe_key, match_status, receipt_ref, $mid) VALUES ('b52', 'com.pushnotif.shopeepaymerchantid', 160214, 'Pembayaran', 'transaksi 102157168550773101', 'x', 'b52-t31a', 'matched', '$R1', $pf1)");
$L1 = (int)$db->insert_id;
$db->query("INSERT INTO `$LOG` (device, source_pkg, amount, raw_title, raw_text, notif_time, dedupe_key, match_status, receipt_ref, $mid) VALUES ('b52', 'com.pushnotif.shopeepaymerchantid', 160214, 'Pembayaran', 'transaksi 102157168550773102', 'x', 'b52-t31b', 'matched', '$R2', $pf2)");
$L2 = (int)$db->insert_id;
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b52-w31.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=20', '/tmp/b52-w31.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 25), 'T31a0 pekerja jeda sebelum RENAME restore');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('$R1', $L1, '" . c2a('account') . "')");
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('$R2', $L2, '" . c2a('account') . "')");
ck(wait_worker('/tmp/b52-w31.out', 40), 'T31a1 pekerja restore selesai');
$items = c2_disposition_items_pending($db, $gen);
ck(c2_state($db)['phase'] === 'disposition' && count($items) === 2, 'T31a DUA item klaim dalam SATU tabel tercatat per pembayaran');
$i1 = 'claim:' . $R1; $i2 = 'claim:' . $R2;
$r = c2_disposition_settle_item($db, $gen, $i1, 'op-uji');
$pm1 = $db->query("SELECT id_pembayaran FROM pemasukan WHERE idtrx = 'settle-$L1'")->fetch_assoc();
ck(strpos($r, 'SETTLED') !== false && $pm1 && (int)$db->query("SELECT COUNT(*) c FROM pemasukan")->fetch_assoc()['c'] === 1, 'T31b settle item 1 -> pemasukan nyata 1 baris, bukti dari sistem');
ck($db->query("SELECT status FROM `$srcT` WHERE id = $pf1")->fetch_assoc()['status'] === 'PAID', 'T31c sumber item 1 PAID');
ck(c2_state($db)['phase'] === 'disposition', 'T31d settle parsial -> state TETAP disposition');
putenv('B57_PROOF_OVERRIDE=999999');
try { c2_disposition_settle_item($db, $gen, $i2, 'op-uji'); ck(false, 'T31e bukti palsu (tidak ada di ledger) -> DITOLAK'); }
catch (Throwable $e) { ck(strpos($e->getMessage(), 'TIDAK ADA di ledger') !== false, 'T31e bukti palsu (tidak ada di ledger) -> DITOLAK'); }
putenv('B57_PROOF_OVERRIDE');
putenv('B57_PROOF_OVERRIDE=' . (int)$pm1['id_pembayaran']);
try { c2_disposition_settle_item($db, $gen, $i2, 'op-uji'); ck(false, 'T31f bukti dipakai ulang -> DITOLAK'); }
catch (Throwable $e) { ck(strpos($e->getMessage(), 'sudah terikat') !== false || strpos($e->getMessage(), 'tidak terikat ke pembayaran ini') !== false, 'T31f bukti dipakai ulang -> DITOLAK'); }
putenv('B57_PROOF_OVERRIDE');
$db->query("UPDATE c2_rb_disposition_item SET status = 'unresolved', delta = NULL WHERE gen = $gen AND item_key = '$i1'");
$r = c2_disposition_settle_item($db, $gen, $i1, 'op-uji');
ck(strpos($r, 'SETTLED') !== false && (int)$db->query("SELECT COUNT(*) c FROM pemasukan")->fetch_assoc()['c'] === 1, 'T31g settle ulang sesudah crash pencatatan -> idempoten, pemasukan TETAP 1');
$r = c2_disposition_settle_item($db, $gen, $i2, 'op-uji');
ck(strpos($r, 'SETTLED') !== false && c2_state($db)['phase'] === 'idle', 'T31h settle item 2 -> persamaan finalisasi lolos -> idle');
$r = c2_disposition_settle_item($db, $gen, $i2, 'op-uji');
ck(strpos($r, 'idempoten') !== false && (int)$db->query("SELECT COUNT(*) c FROM pemasukan")->fetch_assoc()['c'] === 2, 'T31i settle duplikat -> idempoten, pemasukan TETAP 2 (tanpa settlement ganda)');


// ===== T32 RB-17 v11: tulisan ledger-saja di jalur NORMAL rollback
c2_steps($db); fixture($db, $P, $LOG, 't32');
$st = c2_state($db); ck($st['phase'] === 'idle', 'T32 awal idle');
@unlink('/tmp/c2-test-postrename'); @unlink('/tmp/b57-w32.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' rollback', 'C2_TEST_PAUSE_AFTER_RENAME=25', '/tmp/b57-w32.out');
ck($pid > 0 && wait_file('/tmp/c2-test-postrename', 25), 'T32a pekerja jeda sesudah RENAME rollback');
$db->query("UPDATE pelanggan SET masa_aktif = 31 WHERE id_pelanggan = 'STG-B52'");
ck(wait_worker('/tmp/b57-w32.out', 90), 'T32b pekerja rollback selesai');
$w = (string)@file_get_contents('/tmp/b57-w32.out');
ck(str_starts_with($w, 'EX|') && str_contains($w, 'ledger berubah'), 'T32c jalur normal rollback MENOLAK done saat ledger berubah pasca-RENAME', $w);
ck(c2_state($db)['phase'] === 'exported', 'T32d state tetap exported (bukan done)');
$db->query("UPDATE pelanggan SET masa_aktif = 30 WHERE id_pelanggan = 'STG-B52'");
$o = c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T32e resume sesudah revert tuntas done');
$o = c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T32f restore idle');

// ===== T33 SEC-06 v11: kegagalan sync persisten + jalur adopsi terperiksa
c2_steps($db); fixture($db, $P, $LOG, 't33');
putenv('C2_TEST_SYNC_FAIL=1');
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T33a rollback sync gagal harus menolak'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'SYNC GAGAL'), 'T33a rollback menolak saat sync gagal'); }
try { c2_rollback($db, $WR, '', $BR); ck(false, 'T33b resume sync gagal harus menolak'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'SYNC GAGAL'), 'T33b resume tetap fail-closed saat sync persisten gagal'); }
putenv('C2_TEST_SYNC_FAIL');
$o = c2_rollback($db, $WR, 'exported', $BR);
$gen = (int)c2_state($db)['gen'];
ck(c2_state($db)['phase'] === 'exported', 'T33c rollback berhenti di exported tanpa kegagalan');
$db->query("UPDATE c2_rb_gen SET export_published = 0, export_path = NULL WHERE gen = $gen");
putenv('C2_TEST_SYNC_FAIL=1');
try { c2_export($db, $gen, $BR); ck(false, 'T33d adopsi jurnal sync gagal harus menolak'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'SYNC GAGAL'), 'T33d jalur adopsi jurnal ikut fail-closed'); }
putenv('C2_TEST_SYNC_FAIL');
[$ep, $es] = c2_export($db, $gen, $BR);
ck($ep !== '' && $es !== '', 'T33e adopsi jurnal berhasil sesudah sync pulih');
$o = c2_rollback($db, $WR, '', $BR);
ck(c2_state($db)['phase'] === 'done', 'T33f rollback tuntas done');
$o = c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T33g restore idle');

// ===== T34 RB-22 v11: keterkaitan pembayaran sama + integritas inventaris + item sintetis
c2_steps($db); fixture($db, $P, $LOG, 't34');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w34.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w34.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T34 pekerja jeda sebelum RENAME restore');
$RP = 'shopee:102157168550773401';
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('$RP', 999, '" . $P . "_test')");
$db->query("INSERT INTO `{$P}_evidence_bindings` (evidence_key, log_id, target_id, action) VALUES ('$RP', 999, 999, 'resolve')");
ck(wait_worker('/tmp/b57-w34.out', 90), 'T34 pekerja restore selesai');
$it = c2_disposition_items_pending($db, $gen);
ck(count($it) === 2, 'T34a dua item tercatat (klaim + binding)', json_encode($it));
$keys = array_column($it, 'pay_key');
ck($keys === [$RP, $RP], 'T34b klaim + binding pembayaran SAMA terhubung lewat pay_key kanonis', json_encode($keys));
foreach ($it as $i) if (str_starts_with($i['item_key'], 'binding:')) c2_disposition_resolve_item($db, $gen, $i['item_key'], 'b57-harness', 'rejected', 'bukti-t34', 'binding duplikat dari pembayaran yang sama');
$db->query("UPDATE `c2quar_g{$gen}_{$P}_receipt_claims` SET account = 'diubah' WHERE receipt_ref = '$RP'");
$claimKey = null;
foreach ($it as $i) if (str_starts_with($i['item_key'], 'claim:')) $claimKey = $i['item_key'];
try { c2_disposition_resolve_item($db, $gen, $claimKey, 'b57-harness', 'rejected', 'bukti-t34', 'klaim ditolak sesudah verifikasi'); ck(false, 'T34c finalisasi harus menolak baris karantina yang berubah'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'BERUBAH sejak inventaris'), 'T34c finalisasi MENOLAK: baris karantina berubah sejak inventaris', $e->getMessage()); }
ck(c2_state($db)['phase'] === 'disposition', 'T34d state tetap disposition');
$db->query("UPDATE `c2quar_g{$gen}_{$P}_receipt_claims` SET account = '{$P}_test' WHERE receipt_ref = '$RP'");
$fin = c2_disposition_finalize($db, $gen);
ck(str_contains($fin, 'idle'), 'T34e finalisasi tuntas sesudah baris dipulihkan');
$db->query("DELETE FROM `c2quar_g{$gen}_" . c2_tables()[4] . "`");
c2_quarantine_check($db, $gen);
$db->query("UPDATE c2_rb_state SET phase = 'disposition', gen = $gen WHERE id = 1");
$syn = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_contains($i['item_key'], '__tanpa_baris__')) $syn = $i;
ck($syn !== null, 'T34f tabel menyimpang tanpa baris mendapat item sintetis');
if ($syn) c2_disposition_resolve_item($db, $gen, $syn['item_key'], 'b57-harness', 'rejected', 'bukti-t34f', 'seed hilang terverifikasi dari arsip');
ck(true, 'T34g item sintetis dapat diresolusi');

// ===== T35 RB-20 v11: otorisasi evidence_loss + jaga fase + retry agregat + fence item
c2_steps($db); fixture($db, $P, $LOG, 't35');
c2_fence_raise($WR);
$db->query("INSERT INTO c2_rb_disposition_item (gen, item_key, tbl, pay_key, rows_found, status) VALUES (999, 'claim:uji-menggantung', '{$P}_receipt_claims', 'uji', 1, 'unresolved')");
try { c2_fence_lower($db, $WR); ck(false, 'T35a fence_lower harus menolak item menggantung'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'ITEM disposisi unresolved'), 'T35a fence_lower MENOLAK item unresolved tanpa agregat'); }
$db->query("DELETE FROM c2_rb_disposition_item WHERE gen = 999");
c2_fence_lower($db, $WR);
ck(!file_exists(c2_fence_path($WR)), 'T35b fence_lower lolos sesudah item dibersihkan');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w35.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w35.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T35 pekerja jeda sebelum RENAME restore');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550773501', 999, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w35.out', 90), 'T35 pekerja restore selesai');
ck(c2_state($db)['phase'] === 'disposition', 'T35c restore pekerja berakhir disposition (klaim terlambat)');
$db->query("DROP TABLE `c2quar_g{$gen}_{$P}_evidence_watch`");
c2_quarantine_check($db, $gen);
ck(c2_state($db)['phase'] === 'disposition', 'T35c2 cek karantina: tabel watch hilang tercatat, tetap disposition');
$missKey = null; $claimKey = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) {
    if (str_starts_with($i['item_key'], 'missing:')) $missKey = $i['item_key'];
    if (str_starts_with($i['item_key'], 'claim:')) $claimKey = $i['item_key'];
}
ck($missKey !== null && $claimKey !== null, 'T35d item hilang + item klaim tercatat');
c2_disposition_resolve_item($db, $gen, $claimKey, 'b57-harness', 'rejected', 'bukti-t35', 'klaim uji ditolak');
try { c2_disposition_resolve_item($db, $gen, $missKey, 'op-uji', 'evidence_loss', 'bukti-palsu', 'klaim hilang tanpa dasar'); ck(false, 'T35e evidence_loss operator tak terdaftar harus menolak'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'tidak terdaftar'), 'T35e evidence_loss MENOLAK operator tidak terdaftar'); }
$db->query("UPDATE c2_rb_disposition SET status = 'unresolved', resolved_at = NULL WHERE gen = $gen AND tbl = '{$P}_evidence_watch'");
$r = c2_disposition_resolve_item($db, $gen, $missKey, 'b57-harness', 'evidence_loss', 'bukti-hilang-t35', 'tabel watch hilang terverifikasi');
$agg = c2_q($db, "SELECT status FROM c2_rb_disposition WHERE gen = $gen AND tbl = '{$P}_evidence_watch'")->fetch_assoc();
ck($agg && $agg['status'] === 'resolved', 'T35f agregat watch resolved oleh resolusi item');
$db->query("UPDATE c2_rb_disposition SET status = 'unresolved', resolved_at = NULL WHERE gen = $gen AND tbl = '{$P}_evidence_watch'");
$r = c2_disposition_resolve_item($db, $gen, $missKey, 'b57-harness', 'evidence_loss', 'bukti-hilang-t35', 'tabel watch hilang terverifikasi');
$agg = c2_q($db, "SELECT status FROM c2_rb_disposition WHERE gen = $gen AND tbl = '{$P}_evidence_watch'")->fetch_assoc();
ck($agg && $agg['status'] === 'resolved' && c2_state($db)['phase'] === 'idle', 'T35g retry idempoten merekonsiliasi agregat + finalisasi ke idle');
$db->query("INSERT INTO c2_rb_disposition_item (gen, item_key, tbl, pay_key, rows_found, status) VALUES ($gen, 'claim:uji-fase', '{$P}_receipt_claims', 'uji', 1, 'unresolved')");
try { c2_disposition_resolve_item($db, $gen, 'claim:uji-fase', 'b57-harness', 'rejected', 'bukti-x', 'uji fase'); ck(false, 'T35h resolusi di luar fase disposition harus menolak'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'tidak dalam fase disposition'), 'T35h resolusi item MENOLAK di luar fase disposition'); }
$db->query("DELETE FROM c2_rb_disposition_item WHERE gen = $gen AND item_key = 'claim:uji-fase'");

// ===== T36 RB-19 v11: ikatan bukti settlement + niat/seq durable
c2_steps($db); fixture($db, $P, $LOG, 't36');
$base = $P === 'qris' ? 160214 : 159000;
$srcT = $P === 'qris' ? 'proforma' : 'payment';
$srcAmt = $P === 'qris' ? 'total_tagihan' : 'tagihan';
$cust = '11000026'; // id_pelanggan integer di kedua skema coretan
$db->query("INSERT INTO $srcT (id_pelanggan, $srcAmt, status) VALUES ('$cust', $base, 'UNPAID')");
$profId = (int)$db->insert_id;
$db->query("INSERT INTO `$LOG` (device, source_pkg, amount, raw_title, raw_text, notif_time, dedupe_key, match_status) VALUES ('b57', 'com.pushnotif.shopeepaymerchantid', " . ($base + 2000) . ", 'Pembayaran', 'transaksi uji t36', 'x', 'b57-t36', 'logged')");
$logId = (int)$db->insert_id;
$db->query("INSERT INTO pemasukan (idtrx, id_pelanggan, tagihan) VALUES ('settle-999999', '$cust', 1)");
$unrel = (int)$db->insert_id;
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w36.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w36.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T36 pekerja jeda sebelum RENAME restore');
$ref = 'shopee:102157168550773601';
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('$ref', $logId, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w36.out', 90), 'T36 pekerja restore selesai');
$key = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'claim:')) $key = $i['item_key'];
ck($key !== null, 'T36a item klaim tercatat');
putenv('B57_PROOF_OVERRIDE=' . $unrel);
try { c2_disposition_settle_item($db, $gen, $key, 'b57-harness'); ck(false, 'T36b bukti tak terkait harus menolak'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'tidak terikat ke pembayaran ini'), 'T36b settle MENOLAK bukti yang ada tapi tak terikat pembayaran ini', $e->getMessage()); }
putenv('B57_PROOF_OVERRIDE');
$it = c2__item_row($db, $gen, $key);
ck($it && $it['intent'] !== '' && (int)$it['seq'] >= 1, 'T36c niat durable + seq tercatat SEBELUM callback (terlihat walau settle ditolak)');
$r = c2_disposition_settle_item($db, $gen, $key, 'b57-harness');
ck(str_contains($r, 'SETTLED'), 'T36d settle sah dengan bukti terikat berhasil');
ck(c2_state($db)['phase'] === 'idle', 'T36e finalisasi persamaan -> idle');


// ===== T37 RB-22 v12: manifes dua arah — penghapusan bukti terinventaris
c2_steps($db); fixture($db, $P, $LOG, 't37');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w37.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w37.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T37 pekerja jeda sebelum RENAME restore');
$RP37 = 'shopee:102157168550773701';
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('$RP37', 999, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w37.out', 90), 'T37 pekerja restore selesai');
$key37 = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'claim:')) $key37 = $i['item_key'];
ck($key37 !== null, 'T37a item klaim tercatat');
$qq37 = "c2quar_g{$gen}_{$P}_receipt_claims";
$row37 = $db->query("SELECT * FROM `$qq37` WHERE receipt_ref = '$RP37'")->fetch_assoc();
ck($row37 !== null, 'T37b baris karantina tertangkap untuk uji hapus');
// Tanaman ledger: baris log live ekstra memblokir PERSAMAAN
// finalisasi (bukan inventaris) -> semua item bisa resolved
// sementara fase tetap disposition untuk uji hapus.
$db->query("INSERT INTO `$LOG` (device, source_pkg, amount, raw_title, raw_text, notif_time, dedupe_key, match_status) VALUES ('b57', 'uji', 1, 'x', 'x', 'x', 'b57-t37-plant', 'logged')");
$plant37 = (int)$db->insert_id;
try { c2_disposition_resolve_item($db, $gen, $key37, 'b57-harness', 'rejected', 'bukti-t37', 'klaim uji ditolak sebelum uji hapus'); ck(false, 'T37c resolusi harus tertahan persamaan tanaman'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'persamaan rekonsiliasi'), 'T37c resolusi item tertahan PERSAMAAN (tanaman ledger) — item resolved, fase tetap disposition'); }
$cols37 = array_keys($row37);
$vals37 = array_map(fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string((string)$v) . "'", array_values($row37));
$db->query("DELETE FROM `$qq37` WHERE receipt_ref = '$RP37'");
try { c2_disposition_finalize($db, $gen); ck(false, 'T37d finalisasi harus menolak baris resolved yang dihapus'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'HILANG sejak inventaris'), 'T37d finalisasi MENOLAK: baris resolved DIHAPUS (jumlah kembali ke harapan pun tertangkap)', $e->getMessage()); }
$db->query("INSERT INTO `$qq37` (`" . implode('`,`', $cols37) . "`) VALUES (" . implode(',', $vals37) . ")");
$db->query("DROP TABLE `$qq37`");
try { c2_disposition_finalize($db, $gen); ck(false, 'T37e finalisasi harus menolak tabel karantina yang dihapus'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'HILANG'), 'T37e finalisasi MENOLAK: tabel karantina DIHAPUS utuh', $e->getMessage()); }
$db->query("CREATE TABLE `$qq37` LIKE `{$P}_receipt_claims`");
$db->query("INSERT INTO `$qq37` (`" . implode('`,`', $cols37) . "`) VALUES (" . implode(',', $vals37) . ")");
try { c2_disposition_finalize($db, $gen); ck(false, 'T37f finalisasi masih harus tertahan persamaan'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'persamaan rekonsiliasi'), 'T37f inventaris LOLOS sesudah bukti pulih; persamaan tetap menolak (tanaman)'); }
$db->query("DELETE FROM `$LOG` WHERE id = $plant37");
$fin37 = c2_disposition_finalize($db, $gen);
ck(str_contains($fin37, 'idle') && c2_state($db)['phase'] === 'idle', 'T37g finalisasi tuntas sesudah tanaman dicabut');
$db->query("CREATE TEMPORARY TABLE uji_hash (isi VARBINARY(64))");
$db->query("INSERT INTO uji_hash VALUES (0xFFFE)");
$bad37 = $db->query("SELECT * FROM uji_hash")->fetch_assoc();
try { c2__row_hash($bad37); ck(false, 'T37h row_hash byte rusak harus melempar'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'row_hash gagal'), 'T37h row_hash MENOLAK byte rusak (bukan hash string kosong)'); }

// ===== T38 RB-20 v12: spoof owner + agregat nol-item + sapuan post-swap
c2_steps($db); fixture($db, $P, $LOG, 't38');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w38.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w38.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T38 pekerja jeda sebelum RENAME restore');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550773801', 999, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w38.out', 90), 'T38 pekerja restore selesai');
$db->query("DROP TABLE `c2quar_g{$gen}_{$P}_evidence_watch`");
c2_quarantine_check($db, $gen);
$miss38 = null; $claim38 = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) {
    if (str_starts_with($i['item_key'], 'missing:')) $miss38 = $i['item_key'];
    if (str_starts_with($i['item_key'], 'claim:')) $claim38 = $i['item_key'];
}
ck($miss38 !== null && $claim38 !== null, 'T38a item hilang + klaim tercatat');
try { c2_disposition_resolve_item($db, $gen, $miss38, 'owner', 'evidence_loss', 'bukti-t38', 'mengaku owner lewat string'); ck(false, 'T38b evidence_loss oleh string owner harus menolak'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'tidak terdaftar'), 'T38b evidence_loss MENOLAK spoof string owner (bukan autentikasi)'); }
$r38 = c2_disposition_resolve_item($db, $gen, $miss38, 'b57-harness', 'evidence_loss', 'bukti-hilang-t38', 'tabel watch hilang terverifikasi');
ck(is_string($r38), 'T38c evidence_loss oleh operator terdaftar berjalan (kontrol)');
$db->query("INSERT INTO c2_rb_disposition (gen, tbl, rows_found, detail, status) VALUES ($gen, 'uji_nol_item', 0, 'agregat tanpa item', 'unresolved')");
c2__aggregate_sync_all($db, $gen);
$agg38 = c2_q($db, "SELECT status FROM c2_rb_disposition WHERE gen = $gen AND tbl = 'uji_nol_item'")->fetch_assoc();
ck($agg38 && $agg38['status'] === 'unresolved', 'T38d agregat NOL item tetap unresolved (fail-closed)');
$db->query("DELETE FROM c2_rb_disposition WHERE gen = $gen AND tbl = 'uji_nol_item'");
c2_disposition_resolve_item($db, $gen, $claim38, 'b57-harness', 'rejected', 'bukti-t38', 'klaim uji ditolak');
ck(c2_state($db)['phase'] === 'idle', 'T38e resolusi tuntas -> idle');
c2_rollback($db, $WR, '', $BR);
$gen38 = (int)c2_state($db)['gen'];
$db->query("UPDATE c2_rb_state SET phase = 'idle', gen = 0, last_closed_gen = " . ($gen38 - 1) . " WHERE id = 1");
c2_fence_raise($WR);
try { c2_fence_lower($db, $WR); ck(false, 'T38f fence_lower harus menolak idle post-swap generasi belum tertutup'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'post-swap'), 'T38f fence_lower MENOLAK idle dengan topologi post-swap menggantung', $e->getMessage()); }
$db->query("UPDATE c2_rb_state SET phase = 'done', gen = $gen38 WHERE id = 1");
c2_restore($db, $WR, $BR);
ck(c2_state($db)['phase'] === 'idle', 'T38g restore normal dari done -> idle (pembersihan)');
try { c2_fence_lower($db, $WR); ck(!file_exists(c2_fence_path($WR)), 'T38h fence_lower lolos pada keadaan live bersih'); }
catch (Throwable $e) { ck(false, 'T38h fence_lower: ' . $e->getMessage()); }

// ===== T39 RB-19/21: wrapper RILIS menolak settle (tanpa callback fixture)
c2_steps($db); fixture($db, $P, $LOG, 't39');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w39.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w39.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T39 pekerja jeda sebelum RENAME restore');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550773901', 999, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w39.out', 90), 'T39 pekerja restore selesai');
$key39 = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'claim:')) $key39 = $i['item_key'];
ck($key39 !== null, 'T39a item klaim tercatat');
file_put_contents('/tmp/b57-settle-raw.php', "<?php\n\$w = \$argv[1]; \$DBN = \$argv[2]; \$gen = (int)\$argv[3]; \$key = \$argv[4];\nrequire \$w;\nrequire '/var/www/html/db_config.php';\n\$db = \$conn; \$db->select_db(\$DBN);\ntry { \$r = c2_disposition_settle_item(\$db, \$gen, \$key, 'operator-uji'); echo 'OK|' . \$r; } catch (Throwable \$e) { echo 'EX|' . \$e->getMessage(); }\n");
$out39 = (string)shell_exec('php /tmp/b57-settle-raw.php ' . escapeshellarg($argv[1]) . ' ' . escapeshellarg($DBN) . ' ' . $gen . ' ' . escapeshellarg((string)$key39) . ' 2>&1');
ck(str_contains($out39, 'EX|SETTLE DITOLAK: instalasi ini belum memasang settle_callback'), 'T39b wrapper RILIS menolak settle (jalur settlement nonaktif)', $out39);
ck(c2_state($db)['phase'] === 'disposition', 'T39c generasi tetap ter-fence disposition sesudah penolakan');
resolve_all_items($db, $gen);
ck(c2_state($db)['phase'] === 'idle', 'T39d resolusi manual terverifikasi -> idle');


// ===== T40 RB-22 v13: manifes immutable — mutasi + inventaris ulang, hapus tabel sehat
c2_steps($db); fixture($db, $P, $LOG, 't40');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w40.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w40.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T40 pekerja jeda sebelum RENAME restore');
$RP40 = 'shopee:102157168550774001';
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('$RP40', 999, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w40.out', 90), 'T40 pekerja restore selesai');
$key40 = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'claim:')) $key40 = $i['item_key'];
ck($key40 !== null, 'T40a item klaim tercatat');
$qq40 = "c2quar_g{$gen}_{$P}_receipt_claims";
$acc40 = (string)$db->query("SELECT account FROM `$qq40` WHERE receipt_ref = '$RP40'")->fetch_assoc()['account'];
$db->query("UPDATE `$qq40` SET account = 'diubah-penyerang' WHERE receipt_ref = '$RP40'");
c2_quarantine_check($db, $gen);
try { c2_disposition_resolve_item($db, $gen, $key40, 'b57-harness', 'rejected', 'bukti-t40', 'klaim uji ditolak sesudah mutasi'); ck(false, 'T40b resolusi harus tertahan bukti berubah'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'BERUBAH sejak inventaris'), 'T40b mutasi + inventaris ulang TIDAK mengganti baseline: finalisasi MENOLAK (hash pertama immutable)'); }
$db->query("UPDATE `$qq40` SET account = '" . $db->real_escape_string($acc40) . "' WHERE receipt_ref = '$RP40'");
$fin40 = c2_disposition_finalize($db, $gen);
ck(str_contains($fin40, 'idle') && c2_state($db)['phase'] === 'idle', 'T40c finalisasi tuntas sesudah bukti dikembalikan persis');
c2_steps($db); fixture($db, $P, $LOG, 't40b');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w40b.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w40b.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T40d pekerja jeda (kasus tabel sehat)');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550774101', 999, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w40b.out', 90), 'T40e pekerja restore selesai');
$key40b = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'claim:')) $key40b = $i['item_key'];
$bind40 = c2_tables()[1];
$db->query("DROP TABLE `c2quar_g{$gen}_{$bind40}`");
try { c2_disposition_resolve_item($db, $gen, $key40b, 'b57-harness', 'rejected', 'bukti-t40b', 'klaim uji ditolak'); ck(false, 'T40f resolusi harus tertahan tabel sehat hilang'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'manifes'), 'T40f finalisasi MENOLAK: tabel karantina yang awalnya SEHAT/kosong dihapus (manifes)'); }
$db->query("CREATE TABLE `c2quar_g{$gen}_{$bind40}` LIKE `{$bind40}`");
$fin40b = c2_disposition_finalize($db, $gen);
ck(str_contains($fin40b, 'idle') && c2_state($db)['phase'] === 'idle', 'T40g finalisasi tuntas sesudah tabel dipulihkan');

// ===== T41 RB-20 v13: gerbang penolakan bukti pembayaran
c2_steps($db); fixture($db, $P, $LOG, 't41');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w41.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w41.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T41 pekerja jeda sebelum RENAME restore');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550774201', 999, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w41.out', 90), 'T41 pekerja restore selesai');
$key41 = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'claim:')) $key41 = $i['item_key'];
ck($key41 !== null, 'T41a item klaim tercatat');
file_put_contents('/tmp/b57-op-raw.php', "<?php\n\$w = \$argv[1]; \$DBN = \$argv[2]; \$gen = (int)\$argv[3]; \$key = \$argv[4]; \$op = \$argv[5]; \$opr = \$argv[6];\nrequire \$w;\nrequire '/var/www/html/db_config.php';\n\$db = \$conn; \$db->select_db(\$DBN);\ntry { \$r = c2_disposition_resolve_item(\$db, \$gen, \$key, \$opr, 'rejected', 'bukti-palsu-t41', 'uji penolakan wrapper rilis'); echo 'OK|' . \$r; } catch (Throwable \$e) { echo 'EX|' . \$e->getMessage(); }\n");
$out41 = (string)shell_exec('php /tmp/b57-op-raw.php ' . escapeshellarg($argv[1]) . ' ' . escapeshellarg($DBN) . ' ' . $gen . ' ' . escapeshellarg((string)$key41) . ' reject owner 2>&1');
ck(str_contains($out41, 'EX|') && str_contains($out41, 'penolakan bukti pembayaran'), 'T41b wrapper RILIS menolak penolakan klaim (bukti palsu, operator bebas)', $out41);
try { c2_disposition_resolve_item($db, $gen, $key41, 'owner', 'rejected', 'bukti-palsu-t41', 'spoof owner di jalur fixture'); ck(false, 'T41c spoof owner harus menolak'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'penolakan bukti pembayaran'), 'T41c penolakan oleh string owner MENOLAK (bukan authorizer)'); }
ck(c2_state($db)['phase'] === 'disposition', 'T41d generasi tetap disposition sesudah dua penolakan');
$r41 = c2_disposition_resolve_item($db, $gen, $key41, 'b57-harness', 'rejected', 'bukti-terverifikasi-t41', 'ditolak operator terdaftar dengan bukti');
ck(is_string($r41) && c2_state($db)['phase'] === 'idle', 'T41e penolakan oleh authorizer terdaftar berjalan -> idle (kontrol)');


// ===== T42 RB-23 v13.1: topologi eksak (information_schema + hitung)
$db->query("CREATE TABLE `tabelXujiXada` (id INT)");
ck(!c2_table_exists($db, 'tabel_uji_ada'), 'T42a nama mirip wildcard TIDAK menyamar sebagai tabel ada');
$db->query("CREATE TABLE `tabel_uji_ada` (id INT)");
ck(c2_table_exists($db, 'tabel_uji_ada'), 'T42a2 tabel asli terdeteksi eksak');
$db->query("DROP TABLE `tabel_uji_ada`, `tabelXujiXada`");
$TC = c2_tables()[0]; $TW = c2_tables()[2];
$lookC = 'c2off_g777_' . preg_replace('/_/', 'X', $TC, 1);
$db->query("RENAME TABLE `$TC` TO `c2off_g777_$TC`");
$db->query("CREATE TABLE `" . preg_replace('/_/', 'X', $TC, 1) . "` (id INT)");
ck(c2_topology($db, 777) === 'campur', 'T42b satu pasang ter-rename + lookalike live -> campur (bukan live)');
$db->query("DROP TABLE `" . preg_replace('/_/', 'X', $TC, 1) . "`");
$db->query("RENAME TABLE `c2off_g777_$TC` TO `$TC`");
foreach (c2_tables() as $t) $db->query("CREATE TABLE `c2off_g778_$t` LIKE `$t`");
$db->query("RENAME TABLE `$TW` TO `tmp_watch_t42`");
ck(c2_topology($db, 778) === 'campur', 'T42c live parsial + off lengkap -> campur (bukan post-swap)');
$db->query("RENAME TABLE `tmp_watch_t42` TO `$TW`");
foreach (c2_tables() as $t) $db->query("DROP TABLE `c2off_g778_$t`");
ck(c2_topology($db, 778) === 'live', 'T42d keadaan bersih kembali live');

// ===== T43 RB-22 v13.1: kelengkapan manifes + baseline sehat
c2_steps($db); fixture($db, $P, $LOG, 't43');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w43.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w43.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T43 pekerja jeda sebelum RENAME restore');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550774301', 999, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w43.out', 90), 'T43 pekerja restore selesai');
$key43 = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'claim:')) $key43 = $i['item_key'];
ck($key43 !== null, 'T43a0 item klaim tercatat');
$watchT = c2_tables()[2];
$db->query("DELETE FROM c2_rb_disposition WHERE gen = $gen AND tbl = '" . $db->real_escape_string($watchT) . "'");
try { c2_disposition_resolve_item($db, $gen, $key43, 'b57-harness', 'rejected', 'bukti-t43', 'klaim uji ditolak'); ck(false, 'T43a resolusi harus tertahan manifes hilang'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'tidak lengkap'), 'T43a baris manifes dihapus -> finalisasi MENOLAK (tidak lengkap)'); }
c2_quarantine_check($db, $gen);
$fin43 = c2_disposition_finalize($db, $gen);
ck(str_contains($fin43, 'idle') && c2_state($db)['phase'] === 'idle', 'T43a2 inventaris ulang memulihkan manifes -> finalisasi tuntas');
c2_steps($db); fixture($db, $P, $LOG, 't43b');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w43b.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w43b.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T43b pekerja jeda (kasus baseline sehat)');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550774401', 999, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w43b.out', 90), 'T43b pekerja restore selesai');
$key43b = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'claim:')) $key43b = $i['item_key'];
$bindT = c2_tables()[1];
$base43 = $db->query("SELECT base_hash, manifest_hash FROM c2_rb_disposition WHERE gen = $gen AND tbl = '" . $db->real_escape_string($bindT) . "'")->fetch_assoc();
ck($base43 && $base43['base_hash'] !== null && $base43['base_hash'] === $base43['manifest_hash'], 'T43b0 baseline sehat binding tercatat');
$db->query("DROP TABLE `c2quar_g{$gen}_{$bindT}`");
c2_quarantine_check($db, $gen);
$row43 = $db->query("SELECT base_hash, manifest_hash, anomaly FROM c2_rb_disposition WHERE gen = $gen AND tbl = '" . $db->real_escape_string($bindT) . "'")->fetch_assoc();
ck($row43 && $row43['manifest_hash'] === 'missing' && $row43['base_hash'] === $base43['base_hash'] && $row43['anomaly'] !== null, 'T43b1 sehat->hilang: baseline ASLI dipertahankan + anomali tercatat + manifes missing');
// Penanda hilang BUKAN penahan resolusi per item — ia
// menahan FINALISASI: klaim dapat diselesaikan saat
// item hilang masih pending; finalisasi dicoba saat
// item terakhir diselesaikan dan di sanalah ia menolak.
$db->query("UPDATE c2_rb_state SET manifest_gen = 0 WHERE id = 1");
try { c2_disposition_resolve_item($db, $gen, $key43b, 'b57-harness', 'rejected', 'bukti-t43b', 'klaim uji ditolak'); ck(false, 'T43c resolusi harus tertahan inventaris belum lengkap'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'belum lengkap'), 'T43c penanda inventaris lengkap hilang -> finalisasi MENOLAK'); }
$miss43b = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'missing:')) $miss43b = $i['item_key'];
ck($miss43b !== null, 'T43c1 item hilang binding tercatat');
$db->query("UPDATE c2_rb_state SET manifest_gen = $gen WHERE id = 1");
c2_disposition_resolve_item($db, $gen, $miss43b, 'b57-harness', 'evidence_loss', 'bukti-hilang-t43b', 'tabel binding hilang terverifikasi dari arsip staging');
$fin43b = c2_disposition_finalize($db, $gen);
ck(str_contains($fin43b, 'idle') && c2_state($db)['phase'] === 'idle', 'T43c2 finalisasi tuntas sesudah penanda dipulihkan');
c2_steps($db); fixture($db, $P, $LOG, 't43d');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w43d.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w43d.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T43d pekerja jeda (kasus manifes null)');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550774501', 999, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w43d.out', 90), 'T43d pekerja restore selesai');
$key43d = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'claim:')) $key43d = $i['item_key'];
$claimT = c2_tables()[0];
$savedHash = (string)$db->query("SELECT manifest_hash FROM c2_rb_disposition WHERE gen = $gen AND tbl = '" . $db->real_escape_string($claimT) . "'")->fetch_assoc()['manifest_hash'];
$db->query("UPDATE c2_rb_disposition SET manifest_hash = NULL WHERE gen = $gen AND tbl = '" . $db->real_escape_string($claimT) . "'");
try { c2_disposition_resolve_item($db, $gen, $key43d, 'b57-harness', 'rejected', 'bukti-t43d', 'klaim uji ditolak'); ck(false, 'T43d resolusi harus tertahan manifes null'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'tidak lengkap'), 'T43d manifes null -> finalisasi MENOLAK (tidak lengkap)'); }
$db->query("UPDATE c2_rb_disposition SET manifest_hash = '" . $db->real_escape_string($savedHash) . "' WHERE gen = $gen AND tbl = '" . $db->real_escape_string($claimT) . "'");
$fin43d = c2_disposition_finalize($db, $gen);
ck(str_contains($fin43d, 'idle') && c2_state($db)['phase'] === 'idle', 'T43d2 finalisasi tuntas sesudah manifes dipulihkan manual (jalur pemulihan terdokumentasi)');


// ===== T44 RB-22 v13.2: invalidasi penanda + manifes null + kardinalitas
c2_steps($db); fixture($db, $P, $LOG, 't44');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w44.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w44.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T44 pekerja jeda sebelum RENAME restore');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550774601', 999, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w44.out', 90), 'T44 pekerja restore selesai');
$key44 = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'claim:')) $key44 = $i['item_key'];
ck($key44 !== null, 'T44a0 item klaim tercatat');
ck((int)c2_state($db)['manifest_gen'] === $gen, 'T44a1 penanda lengkap sesudah scan utuh');
// Pekerja karantina dengan jeda di tengah scan: saat
// jeda (scan BERJALAN), penanda wajib 0 — invalidasi
// di awal scan, bukan hanya di akhir.
file_put_contents('/tmp/b57-qc-worker.php', "<?php\n\$wrapper = \$argv[1]; \$DBN = \$argv[2]; \$gen = (int)\$argv[3];\nrequire \$wrapper;\nrequire '/var/www/html/db_config.php';\n\$db = \$conn; \$db->select_db(\$DBN);\ntry { \$n = c2_quarantine_check(\$db, \$gen); echo 'OK|' . \$n; } catch (Throwable \$e) { echo 'EX|' . \$e->getMessage(); }\n");
@unlink('/tmp/c2-test-pause-quarantine'); @unlink('/tmp/b57-w44qc.out');
$pid = launch('/tmp/b57-qc-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' ' . $gen, 'C2_TEST_PAUSE_QUARANTINE=25', '/tmp/b57-w44qc.out');
ck($pid > 0 && wait_file('/tmp/c2-test-pause-quarantine', 60), 'T44a2 pekerja karantina jeda di tengah scan');
ck((int)c2_state($db)['manifest_gen'] === 0, 'T44a3 penanda 0 saat scan berjalan (invalidasi di awal)');
ck(wait_worker('/tmp/b57-w44qc.out', 90), 'T44a4 pekerja karantina selesai');
ck((int)c2_state($db)['manifest_gen'] === $gen, 'T44a5 penanda kembali lengkap sesudah scan utuh');
// manifest_items NULL -> finalisasi MENOLAK.
$claimT44 = c2_tables()[0];
$db->query("UPDATE c2_rb_disposition SET manifest_items = NULL WHERE gen = $gen AND tbl = '" . $db->real_escape_string($claimT44) . "'");
try { c2_disposition_resolve_item($db, $gen, $key44, 'b57-harness', 'rejected', 'bukti-t44b', 'klaim uji ditolak'); ck(false, 'T44b resolusi harus tertahan manifest_items null'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'manifest_items'), 'T44b manifest_items null -> finalisasi MENOLAK'); }
c2_quarantine_check($db, $gen);
$fin44 = c2_disposition_finalize($db, $gen);
ck(str_contains($fin44, 'idle') && c2_state($db)['phase'] === 'idle', 'T44b2 inventaris ulang memulihkan manifest_items -> finalisasi tuntas');
// Kardinalitas: hapus satu baris item dari luar jalur
// inventaris -> finalisasi MENOLAK (tidak cocok manifes).
c2_steps($db); fixture($db, $P, $LOG, 't44c');
c2_rollback($db, $WR, '', $BR);
$gen = (int)c2_state($db)['gen'];
foreach (c2_tables() as $t) $db->query("DROP TABLE IF EXISTS `$t`");
c2_steps($db);
@unlink('/tmp/c2-test-prerename'); @unlink('/tmp/b57-w44c.out');
$pid = launch('/tmp/b50-worker.php ' . escapeshellarg($wrapper) . ' ' . escapeshellarg($DBN) . ' restore', 'C2_TEST_PAUSE_BEFORE_RENAME=30', '/tmp/b57-w44c.out');
ck($pid > 0 && wait_file('/tmp/c2-test-prerename', 60), 'T44c pekerja jeda (kasus kardinalitas)');
$db->query("INSERT INTO `{$P}_receipt_claims` (receipt_ref, log_id, account) VALUES ('shopee:102157168550774602', 999, '" . $P . "_test')");
ck(wait_worker('/tmp/b57-w44c.out', 90), 'T44c pekerja restore selesai');
$key44c = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'claim:')) $key44c = $i['item_key'];
ck($key44c !== null, 'T44c0 item klaim tercatat');
$db->query("DELETE FROM c2_rb_disposition_item WHERE gen = $gen AND item_key = '" . $db->real_escape_string($key44c) . "'");
try { c2_disposition_finalize($db, $gen); ck(false, 'T44c finalisasi harus tertahan kardinalitas'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'tidak cocok manifes'), 'T44c item dihapus -> finalisasi MENOLAK (tidak cocok manifes)'); }
c2_quarantine_check($db, $gen);
$key44c2 = null;
foreach (c2_disposition_items_pending($db, $gen) as $i) if (str_starts_with($i['item_key'], 'claim:')) $key44c2 = $i['item_key'];
ck($key44c2 === $key44c, 'T44c2 inventaris ulang mencatat ulang item yang dihapus');
c2_disposition_resolve_item($db, $gen, $key44c2, 'b57-harness', 'rejected', 'bukti-t44c', 'klaim uji ditolak');
ck(c2_state($db)['phase'] === 'idle', 'T44c3 finalisasi tuntas sesudah kardinalitas pulih');

// ===== T45 RB-22 v13.2: hash PK-komposit deterministik + encoding dicek
function t45_old_hash($db, $table) {
    $pk = $db->query("SHOW INDEX FROM `$table` WHERE Key_name = 'PRIMARY'")->fetch_assoc()['Column_name'] ?? null;
    $o = $pk ? "ORDER BY `$pk`" : '';
    $res = $db->query("SELECT * FROM `$table` $o");
    $ctx = hash_init('md5'); $n = 0;
    while ($r = $res->fetch_assoc()) { $n++; hash_update($ctx, json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"); }
    return [$n, hash_final($ctx)];
}
$db->query("CREATE TABLE `t45_hash` (a INT NOT NULL, b INT NOT NULL, v VARCHAR(50) NOT NULL, PRIMARY KEY (a, b))");
$db->query("INSERT INTO `t45_hash` VALUES (2,1,'x'), (1,2,'y'), (1,1,'z')");
[$n45, $h45a] = c2_table_hash($db, 't45_hash');
// Koreksi premis T45a (r2): ORDER BY kolom-PK-pertama
// saja pada tabel PK-komposit masih bisa menghasilkan
// digest yang SAMA lewat pemindaian indeks (urutan tie
// tidak dijamin SQL) — "berbeda dari hash lama" bukan
// properti yang bisa diuji deterministik. Yang diuji:
// hash baru SAMA dengan referensi ORDER BY PK-komposit
// eksplisit (urutan dipin), dan deterministik apa pun
// urutan insert (T45b).
$res45 = $db->query("SELECT * FROM `t45_hash` ORDER BY `a`, `b`");
$ctx45 = hash_init('md5');
while ($r45 = $res45->fetch_assoc()) hash_update($ctx45, json_encode($r45, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
$h45ref = hash_final($ctx45);
ck($h45a === $h45ref, 'T45a hash baru SAMA dengan referensi ORDER BY PK-komposit eksplisit (urutan dipin)');
$db->query("DROP TABLE `t45_hash`");
$db->query("CREATE TABLE `t45_hash` (a INT NOT NULL, b INT NOT NULL, v VARCHAR(50) NOT NULL, PRIMARY KEY (a, b))");
$db->query("INSERT INTO `t45_hash` VALUES (1,1,'z'), (1,2,'y'), (2,1,'x')");
[$n45b, $h45b] = c2_table_hash($db, 't45_hash');
ck($h45a === $h45b && $n45b === 3, 'T45b hash PK-komposit deterministik apa pun urutan insert');
$db->query("DROP TABLE `t45_hash`");
$db->query("CREATE TABLE `t45_single` (id INT NOT NULL PRIMARY KEY, v VARCHAR(20) NOT NULL)");
$db->query("INSERT INTO `t45_single` VALUES (2,'b'), (1,'a')");
[$n45s, $h45s] = c2_table_hash($db, 't45_single');
[$n45so, $h45so] = t45_old_hash($db, 't45_single');
ck($h45s === $h45so, 'T45c tabel PK-tunggal: digest SAMA seperti v13/v13.1 (kompatibilitas dipertahankan)');
$db->query("DROP TABLE `t45_single`");
$db->query("CREATE TABLE `t45_bin` (id INT NOT NULL PRIMARY KEY, raw VARBINARY(16) NOT NULL)");
$db->query("INSERT INTO `t45_bin` VALUES (1, UNHEX('FFFE'))");
try { c2_table_hash($db, 't45_bin'); ck(false, 'T45d hash byte rusak harus throw'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'tidak dapat di-encode'), 'T45d byte rusak/UTF-8 tidak valid -> hash GAGAL tertutup (bukan kolaps)'); }
$db->query("DROP TABLE `t45_bin`");
try { c2__row_hash(['raw' => "\xFF\xFE"]); ck(false, 'T45e row_hash byte rusak harus throw'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'row_hash gagal'), 'T45e row_hash byte rusak -> throw'); }

// ===== T46 RB-23 minor v13.2: SHOW TABLES gagal = throw
$dead46 = mysqli_init();
try { c2_table_exists($dead46, 'apa_pun'); ck(false, 'T46a SHOW TABLES gagal harus throw'); }
catch (Throwable $e) { ck(str_contains($e->getMessage(), 'SHOW TABLES gagal'), 'T46a SHOW TABLES gagal -> throw fail-closed (bukan false)'); }
$liveT46 = c2_tables()[0];
ck(c2_table_exists($db, $liveT46), 'T46b tabel live terdeteksi identitas harness');
ck(!c2_table_exists($db, 'tabel_tidak_ada_xyz'), 'T46c tabel tidak ada -> false (bukan throw)');

$db->query("DROP DATABASE `$DBN`");
@unlink(c2_fence_path($WR));
ck(true, 'DB coretan dibuang');
echo "== b57 core v13.2: PASS=$pass FAIL=$fail ==\n";
