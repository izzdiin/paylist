<?php
/** Rollback C2 v4 (audit CPA36) — perbaikan atas v2:
 *  RB-04 fence SATU (berkas C2_FENCE di webroot; tabel
 *      c2_fence di DB DIHAPUS dari prosedur) + quiescence
 *      terverifikasi sebelum snapshot; fence yang hilang
 *      = rollback MENOLAK berjalan.
 *  RB-05 restore mengenali topologi pasca-swap dan
 *      melanjutkan dari sana (bukan gagal preflight).
 *  RB-06 arsip dibangun terverifikasi + bisa dipulihkan
 *      (arsip tak cocok snapshot dibangun ulang; arsip
 *      adalah SALINAN, bukti hidup di tabel live);
 *      hasil execute prepared statement dicek; alokasi
 *      generasi yang terinterupsi dipakai ulang.
 *  PERF-01 hash + ekspor DIALIRKAN (streaming, memori
 *      terbatas); berkas ekspor chmod 0600. */
const C2_TABLES = ['paylist_receipt_claims', 'paylist_evidence_bindings', 'paylist_evidence_watch', 'paylist_alert_outbox', 'paylist_alert_config'];
const C2_LOG = 'paylist_log';
const C2_NEWCOLS = ['spent_of_log_id', 'rematch_count', 'last_rematch_at', 'rematched_by', 'receipt_ref'];

function c2_q(mysqli $db, string $sql): void
{
    if ($db->query($sql) !== true && $db->errno !== 0) throw new RuntimeException("query gagal ({$db->errno}): $sql — {$db->error}");
}
function c2_stmt(mysqli $db, string $sql, string $types, array $params): void
{
    $st = $db->prepare($sql);
    if (!$st) throw new RuntimeException('prepare gagal: ' . $db->error);
    $st->bind_param($types, ...$params);
    if (!$st->execute()) throw new RuntimeException('execute gagal: ' . $st->error);
    $st->close();
}
function c2_state_init(mysqli $db): void
{
    c2_q($db, "CREATE TABLE IF NOT EXISTS c2_rb_state (id int NOT NULL, phase varchar(24) NOT NULL DEFAULT 'idle', gen int NOT NULL DEFAULT 0, detail varchar(2000) DEFAULT NULL, updated_at timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(), PRIMARY KEY (id))");
    c2_q($db, "CREATE TABLE IF NOT EXISTS c2_rb_gen (gen int NOT NULL, created_at timestamp NOT NULL DEFAULT current_timestamp(), snapshot mediumtext, export_path varchar(255) DEFAULT NULL, export_sha256 char(64) DEFAULT NULL, export_bytes int DEFAULT NULL, PRIMARY KEY (gen))");
    $r = $db->query("SELECT COUNT(*) c FROM c2_rb_state WHERE id = 1")->fetch_assoc();
    if ((int)$r['c'] === 0) c2_q($db, "INSERT INTO c2_rb_state (id, phase, gen) VALUES (1, 'idle', 0)");
}
function c2_state(mysqli $db): array { c2_state_init($db); return $db->query("SELECT phase, gen, detail FROM c2_rb_state WHERE id = 1")->fetch_assoc(); }
function c2_state_set(mysqli $db, string $phase, int $gen, string $detail = ''): void
{
    c2_stmt($db, "UPDATE c2_rb_state SET phase = ?, gen = ?, detail = ? WHERE id = 1", 'sis', [$phase, $gen, $detail]);
}
function c2_fence_path(string $webroot): string { return rtrim($webroot, '/') . '/bayarQR/C2_FENCE'; }
function c2_fence_raise(string $webroot, string $reason): void
{
    $p = c2_fence_path($webroot);
    if (file_put_contents($p, $reason . ' ' . date('c') . "\n") === false) throw new RuntimeException("tidak bisa menulis fence $p");
    if (!file_exists($p)) throw new RuntimeException("fence $p hilang sesudah ditulis — rollback MENOLAK");
}
function c2_fence_lower(string $webroot): void
{
    $p = c2_fence_path($webroot);
    if (file_exists($p) && !unlink($p)) throw new RuntimeException("tidak bisa mencabut fence $p");
    if (file_exists($p)) throw new RuntimeException("fence $p masih ada sesudah dicabut");
}
/** Quiescence: tidak ada transaksi InnoDB lain yang
 *  berjalan saat snapshot. Fail-closed bila timeout. */
/** Drain RB-08: fence menghentikan admission baru;
 *  drain menunggu semua penulis yang sudah lolos guard.
 *  Semua penulis C2 (notify/rematch/apply/worker)
 *  terhubung sebagai SATU identitas DB aplikasi, jadi
 *  SHOW PROCESSLIST identitas itu mencakup semuanya —
 *  termasuk yang sedang menunggu kunci (Command Query).
 *  INNODB_TRX SENGAJA tidak dipakai: tanpa hak PROCESS
 *  ia buta terhadap transaksi koneksi lain (0 palsu).
 *  Dua polling bersih berurutan (grace 1 detik) baru
 *  dinyatakan quiescent; timeout = gagal tertutup.
 *  Sesi operator di luar identitas ini menjadi tanggung
 *  jawab operator (runbook). */
function c2_wait_quiescent(mysqli $db, int $timeout = 60): void
{
    $self = $db->thread_id;
    $clean = 0;
    for ($i = 0; $i < $timeout; $i++) {
        // HANYA SHOW PROCESSLIST: INNODB_TRX tanpa hak
        // PROCESS buta terhadap transaksi koneksi lain
        // (mengembalikan 0 palsu) — tidak boleh dipakai.
        // SHOW PROCESSLIST sebagai identitas aplikasi
        // menampilkan SEMUA utas identitas itu, termasuk
        // yang menunggu kunci (Command Query).
        $n = 0;
        $pl = $db->query("SHOW PROCESSLIST");
        if (!$pl) throw new RuntimeException('quiescence: tidak bisa membaca daftar proses');
        while ($row = $pl->fetch_assoc()) {
            if ((int)$row['Id'] === $self) continue;
            if (($row['Command'] ?? '') === 'Sleep') continue;
            $n++;
        }
        if ($n === 0) { $clean++; if ($clean >= 2) return; }
        else $clean = 0;
        sleep(1);
    }
    throw new RuntimeException('quiescence gagal: masih ada penulis aktif sesudah ' . $timeout . ' detik — snapshot DIBATALKAN');
}
function c2_pk_col(mysqli $db, string $t): string
{
    $r = $db->query("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION LIMIT 1")->fetch_assoc();
    return $r ? $r['COLUMN_NAME'] : '';
}
/** Hash streaming: baris diurutkan PK, di-hash satu per
 *  satu (tanpa memuat tabel ke memori). */
function c2_table_hash(mysqli $db, string $t): array
{
    $pk = c2_pk_col($db, $t);
    $sql = "SELECT * FROM `$t`" . ($pk !== '' ? " ORDER BY `$pk`" : '');
    $res = $db->query($sql, MYSQLI_USE_RESULT);
    if (!$res) throw new RuntimeException("hash gagal membaca $t: " . $db->error);
    $h = hash_init('md5'); $c = 0;
    while ($row = $res->fetch_assoc()) { hash_update($h, json_encode($row)); $c++; }
    $res->free();
    return [$c, hash_final($h)];
}
function c2_snapshot(mysqli $db): array
{
    $snap = [];
    foreach (C2_TABLES as $t) { [$c, $h] = c2_table_hash($db, $t); $snap[$t] = ['count' => $c, 'hash' => $h]; }
    $cols = implode(',', C2_NEWCOLS);
    $where = "receipt_ref IS NOT NULL OR spent_of_log_id IS NOT NULL OR rematch_count <> 0 OR last_rematch_at IS NOT NULL OR rematched_by IS NOT NULL";
    $res = $db->query("SELECT id, $cols FROM " . C2_LOG . " WHERE $where ORDER BY id", MYSQLI_USE_RESULT);
    $h = hash_init('md5'); $c = 0;
    while ($row = $res->fetch_assoc()) { hash_update($h, json_encode($row)); $c++; }
    $res->free();
    $snap[C2_LOG . '.kolom_baru'] = ['count' => $c, 'hash' => hash_final($h)];
    return $snap;
}
/** Arsip satu tabel: bila sudah ada tapi tak cocok
 *  snapshot -> dibangun ulang (salinan, bukan bukti). */
function c2_archive_table(mysqli $db, string $arch, string $live, array $snap): string
{
    $ex = (int)$db->query("SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$arch'")->fetch_assoc()['c'];
    if ($ex === 1) {
        [$c, $h] = c2_table_hash($db, $arch);
        if ($c === $snap[$live]['count'] && $h === $snap[$live]['hash']) return "ARSIP $arch sudah utuh ($c baris)";
        c2_q($db, "DROP TABLE `$arch`");
    }
    c2_q($db, "CREATE TABLE `$arch` LIKE `$live`");
    c2_q($db, "INSERT INTO `$arch` SELECT * FROM `$live`");
    [$c, $h] = c2_table_hash($db, $arch);
    if ($c !== $snap[$live]['count'] || $h !== $snap[$live]['hash']) throw new RuntimeException("arsip $arch tidak cocok snapshot sesudah dibangun ($c vs {$snap[$live]['count']})");
    return "ARSIP $arch terverifikasi ($c baris)";
}
/** RB-07: validasi ulang di tiap resume + sebelum
 *  mutasi kritis: fence ada, drain bersih, snapshot
 *  live masih identik dengan yang tercatat. */
function c2_revalidate(mysqli $db, string $webroot, int $gen, array $snap): void
{
    if (!file_exists(c2_fence_path($webroot))) throw new RuntimeException('RESUME DITOLAK: fence hilang — pasang kembali fence sebelum melanjutkan');
    c2_wait_quiescent($db);
    $live = c2_snapshot($db);
    if ($live !== $snap) throw new RuntimeException('RESUME DITOLAK: snapshot live berubah sejak pencatatan (stale snapshot) — jangan lanjutkan');
}
function c2_verify_export_before_rename(mysqli $db, int $gen): void
{
    $g = $db->query("SELECT export_path, export_sha256, export_bytes FROM c2_rb_gen WHERE gen = $gen")->fetch_assoc();
    if (!$g || !$g['export_path'] || !file_exists($g['export_path'])) throw new RuntimeException('RENAME DITOLAK: berkas ekspor tidak ada');
    if (filesize($g['export_path']) !== (int)$g['export_bytes'] || hash_file('sha256', $g['export_path']) !== $g['export_sha256']) throw new RuntimeException('RENAME DITOLAK: ekspor tidak cocok ukuran/hash tercatat');
    $snap = json_decode($db->query("SELECT snapshot FROM c2_rb_gen WHERE gen = $gen")->fetch_assoc()['snapshot'], true);
    foreach (C2_TABLES as $t) {
        [$c, $h] = c2_table_hash($db, "c2arch_g{$gen}_$t");
        if ($c !== $snap[$t]['count'] || $h !== $snap[$t]['hash']) throw new RuntimeException("RENAME DITOLAK: arsip c2arch_g{$gen}_$t tidak utuh");
    }
}
function c2_rollback(mysqli $db, string $exportPath, string $webroot = '/var/www/html', string $stopAfter = ''): array
{
    // RB-06: operator bersamaan — satu pemegang kunci
    // per instalasi (GET_LOCK 10 dtk); yang kalah MENOLAK
    // dengan jelas, bukan berlomba membangun arsip.
    $lk = $db->query("SELECT GET_LOCK('c2_rollback', 10) g")->fetch_assoc();
    if ((int)$lk['g'] !== 1) throw new RuntimeException('rollback sedang berjalan di proses lain — coba lagi sesudahnya');
    try { return c2_rollback_locked($db, $exportPath, $webroot, $stopAfter); }
    finally { $db->query("SELECT RELEASE_LOCK('c2_rollback')"); }
}
function c2_rollback_locked(mysqli $db, string $exportPath, string $webroot, string $stopAfter): array
{
    $log = [];
    $st = c2_state($db);
    if ($st['phase'] === 'done') {
        $liveAda = (int)$db->query("SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'paylist_receipt_claims'")->fetch_assoc()['c'];
        if ($liveAda === 0) return ['Rollback generasi ' . $st['gen'] . ' sudah selesai — tidak diulang (arsip utuh).'];
        // tabel live ada lagi (migrasi ulang sesudah
        // rollback) -> generasi BARU, bukan pengulangan.
        c2_state_set($db, 'idle', (int)$st['gen'], 'tabel live dibuat ulang sesudah rollback');
        $st = c2_state($db);
    }
    $gen = (int)$st['gen'];
    if ($st['phase'] === 'idle') {
        // RB-06: alokasi generasi terinterupsi -> pakai ulang
        $mg = $db->query("SELECT MAX(gen) g FROM c2_rb_gen")->fetch_assoc();
        $maxGen = $mg['g'] === null ? 0 : (int)$mg['g'];
        if ($maxGen > $gen) {
            $row = $db->query("SELECT snapshot FROM c2_rb_gen WHERE gen = $maxGen")->fetch_assoc();
            if ($row && $row['snapshot'] && file_exists(c2_fence_path($webroot))) {
                $gen = $maxGen;
                c2_state_set($db, 'fenced', $gen, 'generasi terinterupsi dipakai ulang');
                $log[] = "Generasi $gen (terinterupsi) dipakai ulang";
            } else {
                $db->query("DELETE FROM c2_rb_gen WHERE gen = $maxGen");
                $gen = $maxGen + 1;
                c2_fence_raise($webroot, "rollback C2 v3 generasi $gen");
                c2_wait_quiescent($db);
                $snap = c2_snapshot($db);
                c2_stmt($db, "INSERT INTO c2_rb_gen (gen, snapshot) VALUES (?, ?)", 'is', [$gen, json_encode($snap)]);
                c2_state_set($db, 'fenced', $gen, 'snapshot tercatat');
                $log[] = "FENCE (berkas) + quiescence + snapshot generasi $gen";
            }
        } else {
            $gen = $gen + 1;
            c2_fence_raise($webroot, "rollback C2 v3 generasi $gen");
            c2_wait_quiescent($db);
            $snap = c2_snapshot($db);
            c2_stmt($db, "INSERT INTO c2_rb_gen (gen, snapshot) VALUES (?, ?)", 'is', [$gen, json_encode($snap)]);
            c2_state_set($db, 'fenced', $gen, 'snapshot tercatat');
            $log[] = "FENCE (berkas) + quiescence + snapshot generasi $gen";
        }
        if ($stopAfter === 'fenced') return $log;
    }
    $st = c2_state($db); $gen = (int)$st['gen'];
    $snap = json_decode($db->query("SELECT snapshot FROM c2_rb_gen WHERE gen = $gen")->fetch_assoc()['snapshot'], true);
    if ($st['phase'] !== 'idle') c2_revalidate($db, $webroot, $gen, $snap);
    if ($st['phase'] === 'fenced') {
        foreach (C2_TABLES as $t) $log[] = c2_archive_table($db, "c2arch_g{$gen}_$t", $t, $snap);
        c2_state_set($db, 'archived', $gen);
        if ($stopAfter === 'archived') return $log;
    }
    $st = c2_state($db);
    if ($st['phase'] === 'archived') {
        c2_revalidate($db, $webroot, $gen, $snap);
        // SEC-04: direktori privat 0700, nama unik per
        // generasi, pembuatan eksklusif + publikasi atomik.
        $dir = dirname($exportPath) . '/c2export-g' . $gen;
        $oldUmask = umask(0077);
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) { umask($oldUmask); throw new RuntimeException("tidak bisa membuat direktori ekspor $dir"); }
        chmod($dir, 0700);
        $tmpPath = $dir . '/export-' . $gen . '-' . date('YmdHis') . '.sql.tmp';
        if (file_exists($exportPath)) { umask($oldUmask); throw new RuntimeException("ekspor final sudah ada ($exportPath) — tabrakan jalur, rollback MENOLAK"); }
        $fh = fopen($tmpPath, 'x');
        if (!$fh) { umask($oldUmask); throw new RuntimeException("tidak bisa membuat ekspor eksklusif $tmpPath"); }
        umask($oldUmask);
        $bytes = 0;
        $wr = function (string $s) use ($fh, &$bytes) {
            $n = fwrite($fh, $s);
            if ($n !== strlen($s)) throw new RuntimeException('ekspor tertulis tidak lengkap');
            $bytes += $n;
        };
        $wr("-- ekspor rollback C2 v4 generasi $gen " . date('c') . "\n");
        foreach (C2_TABLES as $t) {
            $r = $db->query("SHOW CREATE TABLE `$t`")->fetch_row();
            $wr("DROP TABLE IF EXISTS `$t`;\n" . $r[1] . ";\n");
            $res = $db->query("SELECT * FROM `$t`", MYSQLI_USE_RESULT);
            while ($row = $res->fetch_assoc()) {
                $vals = array_map(fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string((string)$v) . "'", array_values($row));
                $wr("INSERT INTO `$t` VALUES (" . implode(',', $vals) . ");\n");
            }
            $res->free();
        }
        $cols = implode(',', C2_NEWCOLS);
        $where = "receipt_ref IS NOT NULL OR spent_of_log_id IS NOT NULL OR rematch_count <> 0 OR last_rematch_at IS NOT NULL OR rematched_by IS NOT NULL";
        $res = $db->query("SELECT id, $cols FROM " . C2_LOG . " WHERE $where ORDER BY id", MYSQLI_USE_RESULT);
        while ($row = $res->fetch_assoc()) {
            $sets = [];
            foreach (C2_NEWCOLS as $c) $sets[] = "`$c` = " . ($row[$c] === null ? 'NULL' : "'" . $db->real_escape_string((string)$row[$c]) . "'");
            $wr("UPDATE " . C2_LOG . " SET " . implode(', ', $sets) . " WHERE id = " . (int)$row['id'] . ";\n");
        }
        $res->free();
        fflush($fh); fclose($fh);
        if (!chmod($tmpPath, 0600)) throw new RuntimeException('chmod ekspor gagal');
        if (filesize($tmpPath) !== $bytes) throw new RuntimeException('ekspor: ukuran berkas tidak cocok dengan yang ditulis');
        $sha = hash_file('sha256', $tmpPath);
        if (!rename($tmpPath, $exportPath)) throw new RuntimeException('publikasi atomik ekspor gagal');
        if (filesize($exportPath) !== $bytes || hash_file('sha256', $exportPath) !== $sha) throw new RuntimeException('ekspor gagal verifikasi sesudah publikasi');
        c2_stmt($db, "UPDATE c2_rb_gen SET export_path = ?, export_sha256 = ?, export_bytes = ? WHERE gen = ?", 'ssii', [$exportPath, $sha, $bytes, $gen]);
        $log[] = "EKSPOR terverifikasi: $exportPath ($bytes byte, sha256 tercatat, mode 0600, publikasi atomik)";
        c2_state_set($db, 'exported', $gen);
        if ($stopAfter === 'exported') return $log;
    }
    $st = c2_state($db);
    if ($st['phase'] === 'exported') {
        c2_revalidate($db, $webroot, $gen, $snap);
        c2_verify_export_before_rename($db, $gen);
        $liveAda = (int)$db->query("SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'paylist_receipt_claims'")->fetch_assoc()['c'];
        if ($liveAda === 1) {
            $pairs = [];
            foreach (C2_TABLES as $t) $pairs[] = "`$t` TO `c2off_g{$gen}_$t`";
            c2_q($db, "RENAME TABLE " . implode(', ', $pairs));
            $log[] = "RENAMA atomik 5 tabel -> c2off_g{$gen}_* (disimpan, tidak di-drop)";
        } else {
            $log[] = 'Renama terdeteksi sudah selesai sebelum interupsi — dilewati';
        }
        c2_state_set($db, 'done', $gen, 'kode dikembalikan dari .bak oleh operator');
        $log[] = 'Rollback selesai (fase done). Kolom baru log dibiarkan.';
    }
    return $log;
}
function c2_restore(mysqli $db): array
{
    // RB-09: restore memakai kunci operator yang sama
    // dengan rollback — serialisasi rollback/restore.
    $lk = $db->query("SELECT GET_LOCK('c2_rollback', 10) g")->fetch_assoc();
    if ((int)$lk['g'] !== 1) throw new RuntimeException('restore sedang berjalan di proses lain — coba lagi sesudahnya');
    try { return c2_restore_locked($db); }
    finally { $db->query("SELECT RELEASE_LOCK('c2_rollback')"); }
}
function c2_restore_locked(mysqli $db): array
{
    $log = [];
    $st = c2_state($db);
    $gen = (int)$st['gen'];
    if ($st['phase'] !== 'done' && $st['phase'] !== 'restoring') throw new RuntimeException('restore hanya dari fase done/restoring, kini: ' . $st['phase']);
    $snap = json_decode($db->query("SELECT snapshot FROM c2_rb_gen WHERE gen = $gen")->fetch_assoc()['snapshot'], true);
    // RB-05: topologi pasca-swap — swap sudah terjadi
    // sebelum interupsi: live cocok snapshot, c2off hilang.
    $offAda = (int)$db->query("SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'c2off_g{$gen}_paylist_receipt_claims'")->fetch_assoc()['c'];
    if ($offAda === 0) {
        $sesudah = c2_snapshot($db);
        if ($sesudah === $snap) {
            c2_state_set($db, 'idle', $gen, 'restore sudah terjadi sebelum interupsi — diverifikasi');
            return ['Restore terdeteksi sudah selesai sebelum interupsi: snapshot IDENTIK, fase -> idle'];
        }
        throw new RuntimeException('PREFLIGHT GAGAL: c2off hilang DAN live tidak cocok snapshot — restore manual diperlukan');
    }
    foreach (C2_TABLES as $t) {
        $off = "c2off_g{$gen}_$t";
        $ex = $db->query("SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$off'")->fetch_assoc();
        if ((int)$ex['c'] === 0) throw new RuntimeException("PREFLIGHT GAGAL: $off tidak ada — restore dibatalkan sebelum mutasi");
        [$c, $h] = c2_table_hash($db, $off);
        if ($c !== $snap[$t]['count'] || $h !== $snap[$t]['hash']) throw new RuntimeException("PREFLIGHT GAGAL: $off tidak cocok snapshot — restore dibatalkan sebelum mutasi");
    }
    $log[] = 'PREFLIGHT: kelima arsip utuh, cocok snapshot';
    foreach (C2_TABLES as $t) {
        $n = (int)$db->query("SELECT COUNT(*) c FROM `$t`")->fetch_assoc()['c'];
        if ($t === 'paylist_alert_config' && $n === 1) {
            $seed = $db->query("SELECT COUNT(*) c FROM paylist_alert_config WHERE enabled = 0 AND updated_by = 'migrasi_c2'")->fetch_assoc();
            if ((int)$seed['c'] === 1) continue;
        }
        if ($n !== 0) throw new RuntimeException("PREFLIGHT GAGAL: tabel live $t tidak kosong ($n) — restore dibatalkan");
    }
    c2_state_set($db, 'restoring', $gen);
    $pairs = [];
    foreach (C2_TABLES as $t) { $pairs[] = "`$t` TO `c2tmp_g{$gen}_$t`"; $pairs[] = "`c2off_g{$gen}_$t` TO `$t`"; }
    c2_q($db, "RENAME TABLE " . implode(', ', $pairs));
    $log[] = 'SWAP atomik selesai (tabel kosong tersimpan sebagai c2tmp, tidak di-drop)';
    $sesudah = c2_snapshot($db);
    if ($sesudah !== $snap) throw new RuntimeException('snapshot pasca-restore TIDAK identik');
    c2_state_set($db, 'idle', $gen, 'restore selesai terverifikasi');
    $log[] = 'Snapshot pasca-restore IDENTIK; restore selesai';
    return $log;
}
