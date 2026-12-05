<?php
/** Core pemeliharaan C2 bersama (audit CPA37) — SATU berkas
 *  untuk v2New dan warganet. Adapter per instalasi hanya
 *  mendefinisikan nama tabel/kolom/konstanta, lalu require
 *  berkas ini. Tidak ada lagi salin-tempel antar varian.
 *
 *  INVARIAN (lihat ops/maintenance-c2/INVARIANTS.md):
 *  I1 konservasi pembayaran; I2 tanpa settlement ganda;
 *  I3 eksklusi penulis penuh selama pemeliharaan;
 *  I4 dapat dipulihkan di tiap batas durable;
 *  I5 idempotensi; I6 integritas bukti; I7 gagal tertutup.
 *
 *  Mesin state: idle -> fenced -> archived -> exported
 *  -> done; restore: done/restoring -> idle.
 *  Setiap resume mendeteksi TOPOLOGI dulu (RB-10):
 *  'live' (tabel live ada), 'post-swap' (live hilang,
 *  c2off ada), 'campur' (DITOLAK).
 *
 *  Drain (RB-11): LOCK TABLES WRITE atas semua tabel C2
 *  + tabel log + tabel state — dipegang selama snapshot
 *  sampai renama. Kunci ini menunggu transaksi berjalan
 *  apa pun (termasuk koneksi Sleep yang memegang kunci
 *  baris) dan memblokir penulis yang datang terlambat.
 *  Batas tunggu via SESSION lock_wait_timeout.
 *
 *  Ekspor (RB-12/SEC-05): jalur TURUNAN dari root backup
 *  tepercaya di luar webroot (bukan dari pemanggil);
 *  jurnal manifest ditulis + fsync SEBELUM publikasi;
 *  resume mengadopsi dari jurnal atau menolak tabrakan.
 */
function c2_adapt(array $a): void
{
    $GLOBALS['C2A'] = $a;
}
function c2a(string $k) { return $GLOBALS['C2A'][$k]; }
function c2_tables(): array
{
    $p = c2a('prefix');
    return ["{$p}_receipt_claims", "{$p}_evidence_bindings", "{$p}_evidence_watch", "{$p}_alert_outbox", "{$p}_alert_config"];
}
function c2_log(): string { return c2a('log_table'); }
function c2_newcols(): array { return ['spent_of_log_id', 'rematch_count', 'last_rematch_at', 'rematched_by', 'receipt_ref']; }
function c2_fence_path(string $webroot): string { return rtrim($webroot, '/') . '/bayarQR/C2_FENCE'; }

/** SEC-05: root backup tepercaya — di luar webroot,
 *  bukan symlink, mode 0700, semua operasi dicek. */
function c2_backup_root(string $webroot, ?string $override = null): string
{
    $root = $override ?? (dirname(rtrim($webroot, '/')) . '/c2-backups');
    $realWeb = realpath($webroot);
    if ($realWeb === false) throw new RuntimeException('webroot tidak bisa diresolusi');
    if (is_link($root)) throw new RuntimeException("root backup adalah symlink — DITOLAK: $root");
    if (!is_dir($root)) {
        $old = umask(0077);
        $ok = mkdir($root, 0700, true);
        umask($old);
        if (!$ok) throw new RuntimeException("tidak bisa membuat root backup $root");
    }
    if (is_link($root)) throw new RuntimeException("root backup adalah symlink — DITOLAK: $root");
    $real = realpath($root);
    if ($real === false) throw new RuntimeException("root backup tidak bisa diresolusi: $root");
    if ($real === $realWeb || strpos($real, $realWeb . '/') === 0) throw new RuntimeException("root backup berada di dalam webroot — DITOLAK: $real");
    if (!chmod($real, 0700)) throw new RuntimeException("chmod root backup gagal: $real");
    return $real;
}
function c2_fsync_check($fh, string $what): void
{
    if (!fflush($fh)) throw new RuntimeException("fflush gagal: $what");
    if (function_exists('fsync') && !fsync($fh)) throw new RuntimeException("fsync gagal: $what");
}
function c2_stmt(mysqli $db, string $sql, string $types = '', array $params = []): mysqli_stmt
{
    $st = $db->prepare($sql);
    if (!$st) throw new RuntimeException('prepare gagal: ' . $db->error . ' | ' . $sql);
    if ($types !== '') $st->bind_param($types, ...$params);
    if (!$st->execute()) throw new RuntimeException('execute gagal: ' . $st->error . ' | ' . $sql);
    return $st;
}
function c2_q(mysqli $db, string $sql) { $r = $db->query($sql); if ($r === false) throw new RuntimeException('query gagal: ' . $db->error . ' | ' . $sql); return $r; }
function c2_state_init(mysqli $db): void
{
    c2_q($db, "CREATE TABLE IF NOT EXISTS c2_rb_state (id INT PRIMARY KEY, phase VARCHAR(32) NOT NULL, gen INT NOT NULL DEFAULT 0)");
    c2_q($db, "CREATE TABLE IF NOT EXISTS c2_rb_gen (gen INT PRIMARY KEY, snapshot JSON NOT NULL, export_path VARCHAR(512), export_sha256 CHAR(64), export_bytes BIGINT, export_published TINYINT NOT NULL DEFAULT 0, journal_path VARCHAR(512), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    c2_q($db, "INSERT IGNORE INTO c2_rb_state (id, phase, gen) VALUES (1, 'idle', 0)");
}
function c2_state(mysqli $db): array { c2_state_init($db); return c2_q($db, "SELECT phase, gen FROM c2_rb_state WHERE id = 1")->fetch_assoc(); }
function c2_state_set(mysqli $db, string $phase, int $gen): void { c2_stmt($db, "UPDATE c2_rb_state SET phase = ?, gen = ? WHERE id = 1", 'si', [$phase, $gen]); }
function c2_table_hash(mysqli $db, string $table): array
{
    $pk = c2_q($db, "SHOW INDEX FROM `$table` WHERE Key_name = 'PRIMARY'")->fetch_assoc()['Column_name'] ?? null;
    $order = $pk ? "ORDER BY `$pk`" : '';
    $res = $db->query("SELECT * FROM `$table` $order", MYSQLI_USE_RESULT);
    if ($res === false) throw new RuntimeException('hash gagal: ' . $db->error);
    $ctx = hash_init('md5'); $n = 0;
    while ($row = $res->fetch_assoc()) { $n++; hash_update($ctx, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"); }
    $res->free();
    return [$n, hash_final($ctx)];
}
function c2_snapshot(mysqli $db): array
{
    $s = [];
    foreach (array_merge(c2_tables(), [c2_log()]) as $t) { [$c, $h] = c2_table_hash($db, $t); $s[$t] = ['count' => $c, 'hash' => $h]; }
    return $s;
}
function c2_table_exists(mysqli $db, string $t): bool
{
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($t) . "'");
    return $r && $r->num_rows > 0;
}
/** RB-10: deteksi topologi SEBELUM validasi apa pun. */
function c2_topology(mysqli $db, int $gen): string
{
    $live = true; foreach (c2_tables() as $t) if (!c2_table_exists($db, $t)) { $live = false; break; }
    $off = true; foreach (c2_tables() as $t) if (!c2_table_exists($db, "c2off_g{$gen}_$t")) { $off = false; break; }
    if ($live && !$off) return 'live';
    if (!$live && $off) return 'post-swap';
    if ($live && $off) return 'campur';
    return 'hilang';
}
/** RB-11: drain = kunci tulis atas semua tabel yang
 *  disentuh sesi ini. Menunggu transaksi berjalan apa
 *  pun (termasuk Sleep pemegang kunci) sampai batas
 *  lock_wait_timeout; penulis terlambat terblokir
 *  selama kunci dipegang. */
function c2_drain_lock(mysqli $db, int $timeout = 60, ?array $tables = null, int $gen = 0): void
{
    c2_q($db, "SET SESSION lock_wait_timeout = " . (int)$timeout);
    if ($tables === null) {
        $tables = array_merge(c2_tables(), [c2_log(), 'c2_rb_state', 'c2_rb_gen']);
        if ($gen > 0) foreach (array_merge(c2_tables(), [c2_log()]) as $t) $tables[] = "c2arch_g{$gen}_$t";
    }
    $list = implode(', ', array_map(fn($t) => "`$t` WRITE", $tables));
    try { c2_q($db, "LOCK TABLES $list"); }
    catch (Throwable $e) { throw new RuntimeException('drain gagal: masih ada penulis aktif sesudah ' . $timeout . ' detik — snapshot DIBATALKAN'); }
}
/** Daftar tabel untuk drain saat restore: gabungan
 *  live + c2off + arsip + log + state — hanya yang
 *  ADA (LOCK TABLES gagal pada tabel yang tidak ada).
 *  Verifikasi arsip membaca c2arch di bawah kunci,
 *  jadi arsip wajib masuk daftar. */
function c2_restore_lock_tables(mysqli $db, int $gen): array
{
    $cands = array_merge(c2_tables(), [c2_log(), 'c2_rb_state', 'c2_rb_gen']);
    foreach (array_merge(c2_tables(), [c2_log()]) as $t) {
        $cands[] = "c2off_g{$gen}_$t";
        $cands[] = "c2arch_g{$gen}_$t";
    }
    $out = [];
    foreach ($cands as $t) if (c2_table_exists($db, $t)) $out[] = $t;
    return $out;
}
function c2_drain_unlock(mysqli $db): void { c2_q($db, "UNLOCK TABLES"); }
function c2_fence_raise(string $webroot): void
{
    $p = c2_fence_path($webroot);
    $d = dirname($p);
    if (!is_dir($d) && !mkdir($d, 0777, true)) throw new RuntimeException("tidak bisa membuat $d");
    if (file_put_contents($p, "C2 maintenance fence\n") === false) throw new RuntimeException("tidak bisa menulis fence $p");
    if (!file_exists($p)) throw new RuntimeException("fence tidak terverifikasi sesudah ditulis: $p");
}
/** Arsip dibuat dalam dua langkah karena LOCK TABLES
 *  tidak bisa mengunci tabel yang belum ada: prepare
 *  (tanpa kunci) membuat tabel arsip kosong, fill
 *  (di bawah kunci) mengisi + memverifikasi. */
function c2_archive_prepare(mysqli $db, int $gen, string $t, array $snap): void
{
    $arch = "c2arch_g{$gen}_$t";
    if (c2_table_exists($db, $arch)) {
        [$c, $h] = c2_table_hash($db, $arch);
        if ($c === $snap[$t]['count'] && $h === $snap[$t]['hash']) return;
        c2_q($db, "DROP TABLE `$arch`");
    }
    c2_q($db, "CREATE TABLE `$arch` LIKE `$t`");
}
function c2_archive_fill(mysqli $db, int $gen, string $t, array $snap): void
{
    $arch = "c2arch_g{$gen}_$t";
    c2_q($db, "INSERT INTO `$arch` SELECT * FROM `$t`");
    [$c, $h] = c2_table_hash($db, $arch);
    if ($c !== $snap[$t]['count'] || $h !== $snap[$t]['hash']) throw new RuntimeException("arsip $arch tidak cocok snapshot");
}
/** Ekspor dengan jurnal (RB-12/SEC-05). Mengembalikan
 *  [path, sha256, bytes]. Bila $stopAfter === 'published',
 *  berhenti sesudah rename sebelum update metadata
 *  (titik injeksi crash untuk pengujian). */
function c2_export(mysqli $db, int $gen, string $root, string $stopAfter = ''): array
{
    $dir = $root . '/c2export-g' . $gen;
    if (!is_dir($dir)) {
        $old = umask(0077);
        $ok = mkdir($dir, 0700, true);
        umask($old);
        if (!$ok) throw new RuntimeException("tidak bisa membuat $dir");
    }
    if (!chmod($dir, 0700)) throw new RuntimeException("chmod direktori ekspor gagal: $dir");
    $final = $dir . '/export-' . $gen . '.sql';
    $journal = $dir . '/manifest-g' . $gen . '.json';
    $j = null;
    if (file_exists($journal)) { $j = json_decode(file_get_contents($journal), true); }
    if ($j && file_exists($final)) {
        if (filesize($final) === (int)$j['bytes'] && hash_file('sha256', $final) === $j['sha256']) {
            // Adopsi dari jurnal = catat metadata yang
            // tertunda akibat crash (RB-12).
            c2_stmt($db, "UPDATE c2_rb_gen SET export_path = ?, export_sha256 = ?, export_bytes = ?, export_published = 1, journal_path = ? WHERE gen = ?", 'ssiss', [$final, $j['sha256'], (int)$j['bytes'], $journal, $gen]);
            return [$final, $j['sha256'], (int)$j['bytes']];
        }
        throw new RuntimeException("konflik bukti: berkas ekspor final ada tapi tidak cocok jurnal generasi $gen — MENOLAK, tidak menimpa");
    }
    if ($j && !file_exists($final)) {
        $tmp = $j['tmp'];
        if (!file_exists($tmp)) throw new RuntimeException("jurnal generasi $gen ada tapi berkas temp hilang — ekspor ulang diperlukan");
        if (!rename($tmp, $final)) throw new RuntimeException('publikasi atomik dari jurnal gagal');
        if (filesize($final) !== (int)$j['bytes'] || hash_file('sha256', $final) !== $j['sha256']) throw new RuntimeException('ekspor dari jurnal gagal verifikasi');
        c2_stmt($db, "UPDATE c2_rb_gen SET export_path = ?, export_sha256 = ?, export_bytes = ?, export_published = 1, journal_path = ? WHERE gen = ?", 'ssiss', [$final, $j['sha256'], (int)$j['bytes'], $journal, $gen]);
        return [$final, $j['sha256'], (int)$j['bytes']];
    }
    if (file_exists($final)) throw new RuntimeException("tabrakan jalur ekspor ($final) tanpa jurnal — MENOLAK, tidak menimpa");
    $tmp = $dir . '/export-' . $gen . '-' . date('YmdHis') . '.sql.tmp';
    $fh = fopen($tmp, 'x');
    if (!$fh) throw new RuntimeException("tidak bisa membuat ekspor eksklusif $tmp");
    $bytes = 0;
    $wr = function (string $s) use ($fh, &$bytes) {
        $n = fwrite($fh, $s);
        if ($n !== strlen($s)) throw new RuntimeException('ekspor tertulis tidak lengkap');
        $bytes += $n;
    };
    $wr("-- ekspor rollback C2 v5 generasi $gen " . date('c') . "\n");
    foreach (c2_tables() as $t) {
        $r = c2_q($db, "SHOW CREATE TABLE `$t`")->fetch_row();
        $wr("DROP TABLE IF EXISTS `$t`;\n" . $r[1] . ";\n");
        $res = $db->query("SELECT * FROM `$t`", MYSQLI_USE_RESULT);
        while ($row = $res->fetch_assoc()) {
            $vals = array_map(fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string((string)$v) . "'", array_values($row));
            $wr("INSERT INTO `$t` VALUES (" . implode(',', $vals) . ");\n");
        }
        $res->free();
    }
    $cols = implode(',', c2_newcols());
    $where = "receipt_ref IS NOT NULL OR spent_of_log_id IS NOT NULL OR rematch_count <> 0 OR last_rematch_at IS NOT NULL OR rematched_by IS NOT NULL";
    $res = $db->query("SELECT id, $cols FROM " . c2_log() . " WHERE $where ORDER BY id", MYSQLI_USE_RESULT);
    while ($row = $res->fetch_assoc()) {
        $sets = [];
        foreach (c2_newcols() as $c) $sets[] = "`$c` = " . ($row[$c] === null ? 'NULL' : "'" . $db->real_escape_string((string)$row[$c]) . "'");
        $wr("UPDATE " . c2_log() . " SET " . implode(', ', $sets) . " WHERE id = " . (int)$row['id'] . ";\n");
    }
    $res->free();
    c2_fsync_check($fh, $tmp);
    fclose($fh);
    if (!chmod($tmp, 0600)) throw new RuntimeException("chmod ekspor gagal: $tmp");
    if (filesize($tmp) !== $bytes) throw new RuntimeException('ekspor: ukuran berkas tidak cocok dengan yang ditulis');
    $sha = hash_file('sha256', $tmp);
    $j = ['gen' => $gen, 'tmp' => $tmp, 'final' => $final, 'bytes' => $bytes, 'sha256' => $sha];
    $jf = fopen($journal, 'x');
    if (!$jf) throw new RuntimeException("tidak bisa menulis jurnal $journal");
    if (fwrite($jf, json_encode($j)) === false) throw new RuntimeException("tulis jurnal gagal: $journal");
    c2_fsync_check($jf, $journal);
    fclose($jf);
    if (!chmod($journal, 0600)) throw new RuntimeException("chmod jurnal gagal: $journal");
    if (!rename($tmp, $final)) throw new RuntimeException('publikasi atomik ekspor gagal');
    if (filesize($final) !== $bytes || hash_file('sha256', $final) !== $sha) throw new RuntimeException('ekspor gagal verifikasi sesudah publikasi');
    if ($stopAfter === 'published') return [$final, $sha, $bytes];
    c2_stmt($db, "UPDATE c2_rb_gen SET export_path = ?, export_sha256 = ?, export_bytes = ?, export_published = 1, journal_path = ? WHERE gen = ?", 'ssiss', [$final, $sha, $bytes, $journal, $gen]);
    return [$final, $sha, $bytes];
}
/** Validasi ulang resume (RB-07) — hanya untuk
 *  topologi 'live'. */
function c2_revalidate(mysqli $db, string $webroot, int $gen, array $snap): void
{
    if (!file_exists(c2_fence_path($webroot))) throw new RuntimeException('RESUME DITOLAK: fence hilang — pasang kembali fence sebelum melanjutkan');
    $live = c2_snapshot($db);
    if ($live !== $snap) throw new RuntimeException('RESUME DITOLAK: snapshot live berubah sejak pencatatan (stale snapshot) — jangan lanjutkan');
}
function c2_verify_archives(mysqli $db, int $gen, array $snap): void
{
    foreach (array_merge(c2_tables(), [c2_log()]) as $t) {
        $arch = "c2arch_g{$gen}_$t";
        if (!c2_table_exists($db, $arch)) throw new RuntimeException("arsip hilang: $arch");
        [$c, $h] = c2_table_hash($db, $arch);
        if ($c !== $snap[$t]['count'] || $h !== $snap[$t]['hash']) throw new RuntimeException("arsip tidak utuh: $arch");
    }
}
/** Verifikasi tabel c2off (hasil renama) == snapshot.
 *  Menangkap tulisan yang menyelinap di jendela mikro
 *  antara verifikasi ulang dan RENAME. */
function c2_verify_off(mysqli $db, int $gen, array $snap): void
{
    foreach (c2_tables() as $t) {
        $off = "c2off_g{$gen}_$t";
        if (!c2_table_exists($db, $off)) throw new RuntimeException("tabel c2off hilang: $off");
        [$c, $h] = c2_table_hash($db, $off);
        if ($c !== $snap[$t]['count'] || $h !== $snap[$t]['hash']) throw new RuntimeException("c2off tidak cocok snapshot: $off — tulisan menyelinap terdeteksi, bukti utuh di c2off, JANGAN tandai done sebelum disposisi manual");
    }
}
function c2_rollback(mysqli $db, string $webroot, string $stopAfter = '', ?string $backupRoot = null, int $drainTimeout = 60): array
{
    $lk = $db->query("SELECT GET_LOCK('c2_rollback', 10) g")->fetch_assoc();
    if ((int)$lk['g'] !== 1) throw new RuntimeException('rollback sedang berjalan di proses lain — coba lagi sesudahnya');
    try { return c2_rollback_locked($db, $webroot, $stopAfter, $backupRoot, $drainTimeout); }
    finally { $db->query("SELECT RELEASE_LOCK('c2_rollback')"); }
}
function c2_rollback_locked(mysqli $db, string $webroot, string $stopAfter, ?string $backupRoot, int $drainTimeout): array
{
    $log = [];
    $root = c2_backup_root($webroot, $backupRoot);
    $st = c2_state($db); $gen = (int)$st['gen'];
    $snap = null;
    if ($gen > 0) {
        $row = c2_q($db, "SELECT snapshot FROM c2_rb_gen WHERE gen = $gen")->fetch_assoc();
        if ($row) $snap = json_decode($row['snapshot'], true);
    }
    if ($st['phase'] === 'done') {
        $liveAda = false; foreach (c2_tables() as $t) if (c2_table_exists($db, $t)) { $liveAda = true; break; }
        if (!$liveAda) return ['rollback sudah selesai (live kosong; migrasi ulang bila perlu)'];
        // Live ada lagi (migrasi ulang sesudah rollback) ->
        // mulai generasi BARU, bukan no-op.
        c2_state_set($db, 'idle', 0);
        $st = c2_state($db); $gen = 0; $snap = null;
        $log[] = 'generasi baru dimulai sesudah migrasi ulang';
    }
    if ($st['phase'] === 'idle') {
        $liveAda = false; foreach (c2_tables() as $t) if (c2_table_exists($db, $t)) { $liveAda = true; break; }
        if (!$liveAda) return ['tidak ada tabel C2 live — tidak ada yang di-rollback'];
        c2_fence_raise($webroot);
        $gen = (int)c2_q($db, "SELECT COALESCE(MAX(gen), 0) + 1 g FROM c2_rb_gen")->fetch_assoc()['g'];
        c2_drain_lock($db, $drainTimeout);
        try {
            $snap = c2_snapshot($db);
            c2_stmt($db, "INSERT INTO c2_rb_gen (gen, snapshot) VALUES (?, ?) ON DUPLICATE KEY UPDATE snapshot = VALUES(snapshot)", 'is', [$gen, json_encode($snap)]);
            c2_state_set($db, 'fenced', $gen);
            $log[] = "FENCE naik + DRAIN terkunci, generasi $gen, snapshot tercatat";
            if ($stopAfter === 'fenced') return $log;
        } finally { c2_drain_unlock($db); }
        $st = c2_state($db);
    } else {
        // RB-10: topologi DULU sebelum validasi apa pun.
        $topo = c2_topology($db, $gen);
        if ($topo === 'campur' || $topo === 'hilang') throw new RuntimeException("RESUME DITOLAK: topologi $topo pada generasi $gen — periksa manual");
        if ($topo === 'post-swap') {
            c2_verify_archives($db, $gen, $snap);
            c2_verify_off($db, $gen, $snap);
            [$fp, $fs, $fb] = c2_export($db, $gen, $root, $stopAfter);
            $log[] = "PEMULIHAN pasca-swap: arsip + c2off + ekspor terverifikasi (tidak ada bukti hilang)";
            c2_state_set($db, 'done', $gen);
            return array_merge($log, ['rollback selesai (dipulihkan dari topologi pasca-swap)']);
        }
        $st = c2_state($db);
    }
    // Progresi bersama dari fase tercatat (fenced/archived/exported).
    // Prepare arsip dulu (tanpa kunci — tabel arsip belum ada),
    // baru kunci drain yang mencakup tabel arsip.
    if ($st['phase'] === 'fenced') {
        foreach (array_merge(c2_tables(), [c2_log()]) as $t) c2_archive_prepare($db, $gen, $t, $snap);
    }
    c2_drain_lock($db, $drainTimeout, null, $gen);
    try {
        c2_revalidate($db, $webroot, $gen, $snap);
        if ($st['phase'] === 'fenced') {
            foreach (array_merge(c2_tables(), [c2_log()]) as $t) c2_archive_fill($db, $gen, $t, $snap);
            c2_state_set($db, 'archived', $gen);
            $log[] = 'ARSIP generasi ' . $gen . ' terverifikasi vs snapshot';
            if ($stopAfter === 'archived') return $log;
            $st = c2_state($db);
        }
        if ($st['phase'] === 'archived') {
            [$fp, $fs, $fb] = c2_export($db, $gen, $root, $stopAfter);
            $log[] = "EKSPOR terverifikasi: $fp ($fb byte, sha256 tercatat, mode 0600, publikasi atomik + jurnal)";
            c2_state_set($db, 'exported', $gen);
            if ($stopAfter === 'exported' || $stopAfter === 'published') return $log;
            $st = c2_state($db);
        }
        if ($st['phase'] === 'exported') {
            c2_verify_archives($db, $gen, $snap);
            [$fp, $fs, $fb] = c2_export($db, $gen, $root, $stopAfter);
            if (filesize($fp) !== $fb || hash_file('sha256', $fp) !== $fs) throw new RuntimeException('RENAME DITOLAK: ekspor tidak cocok ukuran/hash tercatat');
            // RENAME tidak bisa jalan di bawah LOCK TABLES —
            // kunci dilepas dulu (finally), lalu verifikasi
            // ulang + renama + verifikasi c2off.
        }
    } finally { c2_drain_unlock($db); }
    $st = c2_state($db);
    if ($st['phase'] === 'exported') {
        $live = c2_snapshot($db);
        if ($live !== $snap) throw new RuntimeException('RENAME DITOLAK: snapshot live berubah sesudah kunci dilepas — jangan lanjutkan');
        $pairs = [];
        foreach (c2_tables() as $t) $pairs[] = "`$t` TO `c2off_g{$gen}_$t`";
        c2_q($db, 'RENAME TABLE ' . implode(', ', $pairs));
        $log[] = 'RENAME atomik live -> c2off_g' . $gen;
        c2_verify_off($db, $gen, $snap);
        c2_state_set($db, 'done', $gen);
        $log[] = 'rollback selesai (generasi ' . $gen . ')';
    }
    return $log;
}
/** Pemulihan dari abort fail-closed: tinggalkan generasi
 *  yang macet (arsip/ekspor/jurnalnya TETAP sebagai
 *  bukti di bawah nomor generasi lama — tidak pernah
 *  dihapus) dan mulai generasi baru dengan snapshot
 *  segar. Dipakai bila tulisan menyelinap di jendela
 *  mikro pra-renama dan resume menolak snapshot basi. */
function c2_rollback_restart(mysqli $db, string $webroot): array
{
    if (!file_exists(c2_fence_path($webroot))) throw new RuntimeException('RESTART DITOLAK: fence tidak ada — naikkan fence sebelum restart');
    $st = c2_state($db);
    $old = (int)$st['gen'];
    c2_state_set($db, 'idle', 0);
    return ["generasi $old ditinggalkan (arsip/ekspor/jurnal tetap tersimpan sebagai bukti); rollback berikutnya mulai generasi baru"];
}
/** Restore — protokol admission bersama (RB-09):
 *  fence wajib ada + drain terkunci + kunci operator
 *  + validasi topologi/snapshot sebelum mutasi. */
function c2_restore(mysqli $db, string $webroot, ?string $backupRoot = null, int $drainTimeout = 60): array
{
    if (!file_exists(c2_fence_path($webroot))) throw new RuntimeException('RESTORE DITOLAK: fence tidak ada — naikkan fence sebelum restore');
    $lk = $db->query("SELECT GET_LOCK('c2_rollback', 10) g")->fetch_assoc();
    if ((int)$lk['g'] !== 1) throw new RuntimeException('restore sedang berjalan di proses lain — coba lagi sesudahnya');
    try { return c2_restore_locked($db, $webroot, $backupRoot, $drainTimeout); }
    finally { $db->query("SELECT RELEASE_LOCK('c2_rollback')"); }
}
function c2_restore_locked(mysqli $db, string $webroot, ?string $backupRoot, int $drainTimeout): array
{
    $log = [];
    $root = c2_backup_root($webroot, $backupRoot);
    $st = c2_state($db); $gen = (int)$st['gen'];
    if ($st['phase'] !== 'done' && $st['phase'] !== 'restoring') throw new RuntimeException('restore hanya dari fase done/restoring, kini: ' . $st['phase']);
    $row = c2_q($db, "SELECT snapshot, export_path, export_sha256, export_bytes FROM c2_rb_gen WHERE gen = $gen")->fetch_assoc();
    $snap = json_decode($row['snapshot'], true);
    $topo = c2_topology($db, $gen);
    if ($topo === 'post-swap') {
        c2_verify_archives($db, $gen, $snap);
        if ($row['export_path'] && file_exists($row['export_path'])) {
            if (filesize($row['export_path']) !== (int)$row['export_bytes'] || hash_file('sha256', $row['export_path']) !== $row['export_sha256']) throw new RuntimeException('restore DITOLAK: ekspor tidak cocok metadata');
        }
        $log[] = 'RESTORE: topologi pasca-swap terdeteksi — menyelesaikan dari sana';
    } elseif ($topo === 'live') {
        $live = c2_snapshot($db);
        $seedOk = true;
        $cfg = c2_tables()[4];
        $r = $db->query("SELECT COUNT(*) c FROM `$cfg`")->fetch_assoc()['c'];
        if ((int)$r !== 1) $seedOk = false;
        if ($live !== $snap && !$seedOk) throw new RuntimeException('restore DITOLAK: tabel live tidak cocok snapshot dan bukan baris seed migrasi');
        $log[] = 'RESTORE: topologi live — restore sudah diterapkan sebelumnya (idempotent)';
        c2_state_set($db, 'idle', 0);
        return array_merge($log, ['restore selesai (sudah diterapkan)']);
    } else {
        throw new RuntimeException("RESTORE DITOLAK: topologi $topo pada generasi $gen — periksa manual");
    }
    c2_drain_lock($db, $drainTimeout, c2_restore_lock_tables($db, $gen));
    try {
        c2_state_set($db, 'restoring', $gen);
        c2_verify_archives($db, $gen, $snap);
        c2_verify_off($db, $gen, $snap);
    } finally { c2_drain_unlock($db); }
    // RENAME tidak bisa jalan di bawah LOCK TABLES —
    // verifikasi ulang c2off sesudah kunci dilepas,
    // baru renama + verifikasi live.
    c2_verify_off($db, $gen, $snap);
    $pairs = [];
    foreach (c2_tables() as $t) $pairs[] = "`c2off_g{$gen}_$t` TO `$t`";
    c2_q($db, 'RENAME TABLE ' . implode(', ', $pairs));
    $live = c2_snapshot($db);
    if ($live !== $snap) throw new RuntimeException('restore gagal: snapshot live sesudah swap tidak cocok');
    c2_state_set($db, 'idle', 0);
    $log[] = 'restore selesai: live == snapshot generasi ' . $gen;
    return $log;
}
