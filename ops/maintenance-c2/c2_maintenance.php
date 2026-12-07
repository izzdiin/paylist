<?php
/** Core pemeliharaan C2 bersama (audit CPA43 — core v11) — SATU berkas
 *  untuk v2New dan warganet. Adapter per instalasi hanya
 *  mendefinisikan nama tabel/kolom/konstanta, lalu require
 *  berkas ini. Tidak ada lagi salin-tempel antar varian.
 *
 *  INVARIAN (lihat ops/maintenance-c2/INVARIANTS.md):
 *  I1 konservasi pembayaran; I2 tanpa settlement ganda;
 *  I3 eksklusi penulis selama pemeliharaan (DITURUNKAN
 *  CPA38: penuh kecuali jendela satu statement di titik
 *  commit; deteksi + restart sebagai jaring);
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
/** Tabel ledger yang TIDAK direnama rollback tetapi
 *  hash-nya dilacak di snapshot: perubahan apa pun di
 *  sana selama jendela pemeliharaan menggagalkan
 *  validasi ulang (RB-17). Adapter wajib mengisi. */
function c2_ledger_tables(): array { return c2a('ledger_tables') ?? []; }
function c2_newcols(): array { return ['spent_of_log_id', 'rematch_count', 'last_rematch_at', 'rematched_by', 'receipt_ref']; }
function c2_fence_path(string $webroot): string
{
    $dir = c2a('fence_dir') ?? 'bayarQR';
    return rtrim($webroot, '/') . '/' . $dir . '/C2_FENCE';
}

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
    c2_q($db, "CREATE TABLE IF NOT EXISTS c2_rb_state (id INT PRIMARY KEY, phase VARCHAR(32) NOT NULL, gen INT NOT NULL DEFAULT 0, last_closed_gen INT NOT NULL DEFAULT 0)");
    c2_q($db, "CREATE TABLE IF NOT EXISTS c2_rb_gen (gen INT PRIMARY KEY, snapshot JSON NOT NULL, export_path VARCHAR(512), export_sha256 CHAR(64), export_bytes BIGINT, export_published TINYINT NOT NULL DEFAULT 0, journal_path VARCHAR(512), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    c2_q($db, "CREATE TABLE IF NOT EXISTS c2_rb_abandoned (gen INT PRIMARY KEY, phase VARCHAR(32) NOT NULL, reason VARCHAR(255) NOT NULL DEFAULT '', abandoned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    c2_q($db, "CREATE TABLE IF NOT EXISTS c2_rb_disposition (gen INT NOT NULL, tbl VARCHAR(64) NOT NULL, rows_found INT NOT NULL, detail VARCHAR(255) NOT NULL DEFAULT '', status VARCHAR(16) NOT NULL DEFAULT 'unresolved', note VARCHAR(255) NOT NULL DEFAULT '', operator VARCHAR(64) NOT NULL DEFAULT '', action VARCHAR(16) NOT NULL DEFAULT '', proof_ref VARCHAR(128) NOT NULL DEFAULT '', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, resolved_at TIMESTAMP NULL, PRIMARY KEY (gen, tbl))");
    c2_q($db, "CREATE TABLE IF NOT EXISTS c2_rb_disposition_item (gen INT NOT NULL, item_key VARCHAR(191) NOT NULL, tbl VARCHAR(64) NOT NULL, pay_key VARCHAR(191) NOT NULL DEFAULT '', rows_found INT NOT NULL DEFAULT 1, status VARCHAR(16) NOT NULL DEFAULT 'unresolved', operator VARCHAR(64) NOT NULL DEFAULT '', action VARCHAR(16) NOT NULL DEFAULT '', proof_ref VARCHAR(128) NOT NULL DEFAULT '', note VARCHAR(255) NOT NULL DEFAULT '', delta JSON NULL, row_hash VARCHAR(64) NOT NULL DEFAULT '', seq INT NOT NULL DEFAULT 0, intent VARCHAR(255) NOT NULL DEFAULT '', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, resolved_at TIMESTAMP NULL, PRIMARY KEY (gen, item_key))");
    c2__ensure_col($db, 'c2_rb_disposition_item', 'row_hash', "VARCHAR(64) NOT NULL DEFAULT ''");
    c2__ensure_col($db, 'c2_rb_disposition_item', 'seq', "INT NOT NULL DEFAULT 0");
    c2__ensure_col($db, 'c2_rb_disposition_item', 'intent', "VARCHAR(255) NOT NULL DEFAULT ''");
    c2_q($db, "INSERT IGNORE INTO c2_rb_state (id, phase, gen) VALUES (1, 'idle', 0)");
    // Kolom tambahan v9 untuk DB yang dibuat core lama.
    c2__ensure_col($db, 'c2_rb_state', 'restore_kind', "VARCHAR(16) NULL");
    c2__ensure_col($db, 'c2_rb_state', 'manifest_gen', "INT NOT NULL DEFAULT 0");
    c2__ensure_col($db, 'c2_rb_state', 'last_closed_gen', "INT NOT NULL DEFAULT 0");
    c2__ensure_col($db, 'c2_rb_disposition', 'operator', "VARCHAR(64) NOT NULL DEFAULT ''");
    c2__ensure_col($db, 'c2_rb_disposition', 'action', "VARCHAR(16) NOT NULL DEFAULT ''");
    c2__ensure_col($db, 'c2_rb_disposition', 'proof_ref', "VARCHAR(128) NOT NULL DEFAULT ''");
    c2__ensure_col($db, 'c2_rb_disposition', 'manifest_count', "INT NULL");
    c2__ensure_col($db, 'c2_rb_disposition', 'manifest_hash', "VARCHAR(64) NULL");
    c2__ensure_col($db, 'c2_rb_disposition', 'manifest_items', "INT NULL");
    c2__ensure_col($db, 'c2_rb_disposition', 'base_count', "INT NULL");
    c2__ensure_col($db, 'c2_rb_disposition', 'base_hash', "VARCHAR(64) NULL");
    c2__ensure_col($db, 'c2_rb_disposition', 'anomaly', "VARCHAR(255) NULL");
}
function c2__ensure_col(mysqli $db, string $table, string $col, string $ddl): void
{
    $n = (int)c2_q($db, "SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = '$col'")->fetch_assoc()['c'];
    if ($n === 0) c2_q($db, "ALTER TABLE `$table` ADD COLUMN `$col` $ddl");
}
function c2_state(mysqli $db): array { c2_state_init($db); return c2_q($db, "SELECT phase, gen, restore_kind, last_closed_gen, manifest_gen FROM c2_rb_state WHERE id = 1")->fetch_assoc(); }
function c2_state_set_restore_kind(mysqli $db, ?string $kind): void { c2_stmt($db, "UPDATE c2_rb_state SET restore_kind = ? WHERE id = 1", 's', [$kind]); }
/** Kunci operator bersama untuk operasi pemeliharaan
 *  (nama yang sama dengan rollback/restore/restart). */
function c2__lock(mysqli $db): void
{
    $lk = (int)(c2_q($db, "SELECT GET_LOCK('c2_rollback', 10) g")->fetch_assoc()['g'] ?? 0);
    if ($lk !== 1) throw new RuntimeException('kunci operator c2_rollback dipegang proses lain — operasi ditolak');
}
function c2__unlock(mysqli $db): void { c2_q($db, "SELECT RELEASE_LOCK('c2_rollback')"); }
function c2_state_set(mysqli $db, string $phase, int $gen): void
{
    // RB-20 (v11): penutupan generasi dilacak —
    // transisi ke 'done' menutup generasi itu;
    // transisi ke 'idle' menutup generasi yang
    // sedang tercatat. fence_lower memakai ini
    // untuk membedakan generasi menggantung (belum
    // pernah ditutup) dari generasi lama yang sah.
    $old = $db->query("SELECT gen, last_closed_gen FROM c2_rb_state WHERE id = 1")->fetch_assoc();
    $closed = (int)($old['last_closed_gen'] ?? 0);
    if ($phase === 'done') $closed = max($closed, $gen);
    if ($phase === 'idle') $closed = max($closed, (int)($old['gen'] ?? 0));
    c2_stmt($db, "UPDATE c2_rb_state SET phase = ?, gen = ?, last_closed_gen = ? WHERE id = 1", 'sii', [$phase, $gen, $closed]);
}
function c2_table_hash(mysqli $db, string $table): array
{
    // RB-22 (v13.2): urutan deterministik atas SEMUA
    // kolom PK komposit (dulu hanya kolom pertama —
    // baris berbeda bisa jatuh dalam urutan tak tentu
    // sehingga digest tidak stabil) + encoding JSON
    // yang dicek (byte rusak/UTF-8 tidak valid = gagal
    // tertutup, bukan kolaps jadi string kosong).
    // Kompatibilitas digest: tabel PK-tunggal dengan
    // UTF-8 valid menghasilkan hash yang SAMA seperti
    // v13/v13.1 (ORDER BY + flag JSON sama); tabel
    // PK-komposit mendapat digest baru yang benar —
    // manifes lama untuk tabel itu gagal tertutup di
    // finalisasi, tidak pernah di-rebaseline diam-diam.
    $pkCols = [];
    // SHOW INDEX tidak menerima ORDER BY (sintaks
    // MariaDB) — urutkan di PHP menurut Seq_in_index.
    $ir = $db->query("SHOW INDEX FROM `$table` WHERE Key_name = 'PRIMARY'");
    if (!$ir) throw new RuntimeException('hash gagal: ' . $db->error);
    $pkRows = [];
    while ($ix = $ir->fetch_assoc()) $pkRows[] = $ix;
    $ir->free();
    usort($pkRows, fn($a, $b) => (int)$a['Seq_in_index'] <=> (int)$b['Seq_in_index']);
    foreach ($pkRows as $ix) $pkCols[] = (string)$ix['Column_name'];
    if (!$pkCols) {
        $cr = $db->query("SHOW COLUMNS FROM `$table`");
        if (!$cr) throw new RuntimeException('hash gagal: ' . $db->error);
        while ($col = $cr->fetch_assoc()) $pkCols[] = (string)$col['Field'];
        $cr->free();
    }
    $order = $pkCols ? 'ORDER BY ' . implode(', ', array_map(fn($c) => "`$c`", $pkCols)) : '';
    $res = $db->query("SELECT * FROM `$table` $order", MYSQLI_USE_RESULT);
    if ($res === false) throw new RuntimeException('hash gagal: ' . $db->error);
    $ctx = hash_init('md5'); $n = 0;
    while ($row = $res->fetch_assoc()) {
        $n++;
        try { $j = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }
        catch (JsonException $e) { $res->free(); throw new RuntimeException("hash gagal: baris tabel $table tidak dapat di-encode JSON (byte rusak / UTF-8 tidak valid) — bukti ditolak, bukan di-hash sebagai string kosong"); }
        hash_update($ctx, $j . "\n");
    }
    $res->free();
    return [$n, hash_final($ctx)];
}
function c2_snapshot(mysqli $db): array
{
    $s = [];
    foreach (array_merge(c2_tables(), [c2_log()], c2_ledger_tables()) as $t) { [$c, $h] = c2_table_hash($db, $t); $s[$t] = ['count' => $c, 'hash' => $h]; }
    return $s;
}
/** Verifikasi ledger vs snapshot (RB-17): dipanggil di
 *  bawah drain lock sebelum swap apa pun. */
function c2_verify_ledger(mysqli $db, array $snap): void
{
    foreach (c2_ledger_tables() as $t) {
        if (!isset($snap[$t])) throw new RuntimeException("snapshot tidak memuat ledger $t — jangan lanjutkan");
        [$c, $h] = c2_table_hash($db, $t);
        if ($c !== $snap[$t]['count'] || $h !== $snap[$t]['hash']) throw new RuntimeException("ledger berubah selama pemeliharaan: $t — tulisan (mungkin apply/proforma) terdeteksi, JANGAN lanjutkan sebelum disposisi manual");
    }
}
/** Titik jeda HANYA untuk pengujian injeksi-krash nyata
 *  (CPA39 SEC-06): tidak aktif kecuali variabel
 *  lingkungan C2_TEST_PAUSE_* disetel (detik). Menulis
 *  berkas penanda di /tmp agar harness tahu kapan
 *  proses sedang jeda, lalu tidur. Produksi tidak
 *  pernah menyetel variabel ini. */
function c2_test_pause(string $env, string $marker): void
{
    $s = getenv($env);
    if ($s === false || (int)$s <= 0) return;
    @file_put_contents('/tmp/' . $marker, "paused " . date('c') . "\n");
    sleep((int)$s);
}
/** fsync direktori: PHP tidak bisa fsync stream
 *  direktori (terbukti di container: "Can't fsync this
 *  stream!") — satu-satunya jalan adalah `sync`
 *  sistem. Best-effort: gagal tidak menggagalkan
 *  ekspor; integritas sesungguhnya dijamin verifikasi
 *  hash saat adopsi jurnal. */
function c2__sync_or_fail(string $dir): void
{
    // SEC-06 (v11): sync direktori yang DIPERIKSA,
    // dipakai SEMUA penulis metadata publikasi —
    // gagal = pengecualian fail-closed (metadata
    // tidak dicatat, jurnal dipertahankan).
    if (!c2_fsync_dir($dir)) throw new RuntimeException('SYNC GAGAL — publikasi dianggap TIDAK durable; metadata tidak dicatat, jurnal dipertahankan');
}
function c2_fsync_dir(string $dir): bool
{
    // Kait uji SEC-06 (env, inert di produksi): paksa
    // kegagalan sync agar pemanggil yang fail-closed
    // bisa dibuktikan.
    if (getenv('C2_TEST_SYNC_FAIL')) return false;
    if (!function_exists('shell_exec')) return false;
    $out = @shell_exec('sync 2>/dev/null; echo C2SYNC:$?');
    return $out !== null && strpos($out, 'C2SYNC:0') !== false;
}
function c2_table_exists(mysqli $db, string $t): bool
{
    // RB-23 (v13.1): EKSAK — SHOW TABLES LIKE
    // memperlakukan '_' sebagai wildcard sehingga nama
    // mirip (qrisXnotifXlog) menyamar sebagai tabel
    // yang diharapkan dan topologi parsial salah kelas.
    // Daftar penuh + perbandingan string persis di
    // sini: tanpa wildcard DAN tanpa pindai
    // information_schema lintas-DB (MariaDB 10.5:
    // lambat; r3 deV2 timeout di T35 karenanya).
    // Tanpa cache: tabel lahir/hilang selama satu
    // proses restore, cache akan basi.
    // RB-23 minor (v13.2, CPA47): kegagalan SHOW
    // TABLES wajib THROW, bukan return false — hasil
    // 'tidak ada' yang palsu akan mengklasifikasi
    // topologi secara salah (fail-closed).
    try { $r = $db->query("SHOW TABLES"); }
    catch (Throwable $e) { throw new RuntimeException('SHOW TABLES gagal: ' . $e->getMessage()); }
    if (!$r) throw new RuntimeException('SHOW TABLES gagal: ' . $db->error);
    while ($row = $r->fetch_row()) if ($row[0] === $t) return true;
    return false;
}
/** RB-10: deteksi topologi SEBELUM validasi apa pun. */
function c2_topology(mysqli $db, int $gen): string
{
    // RB-23 (v13.1): hitung EKSAK tiap tabel yang
    // diharapkan — keadaan parsial (rename terputus di
    // tengah, mis. crash MariaDB 10.5) TIDAK lagi
    // terbaca sebagai 'live'/'post-swap' utuh:
    // parsial apa pun = 'campur' (tidak aman, manual).
    $n = count(c2_tables()); $live = 0; $off = 0;
    foreach (c2_tables() as $t) {
        if (c2_table_exists($db, $t)) $live++;
        if (c2_table_exists($db, "c2off_g{$gen}_$t")) $off++;
    }
    if ($live === $n && $off === 0) return 'live';
    if ($live === 0 && $off === $n) return 'post-swap';
    if ($live === 0 && $off === 0) return 'hilang';
    return 'campur';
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
        $tables = array_merge(c2_tables(), [c2_log(), 'c2_rb_state', 'c2_rb_gen', 'c2_rb_abandoned', 'c2_rb_disposition', 'c2_rb_disposition_item'], c2_ledger_tables());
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
    $cands = array_merge(c2_tables(), [c2_log(), 'c2_rb_state', 'c2_rb_gen', 'c2_rb_abandoned', 'c2_rb_disposition', 'c2_rb_disposition_item'], c2_ledger_tables());
    foreach (array_merge(c2_tables(), [c2_log()]) as $t) {
        $cands[] = "c2off_g{$gen}_$t";
        $cands[] = "c2arch_g{$gen}_$t";
    }
    $out = [];
    foreach ($cands as $t) if (c2_table_exists($db, $t)) $out[] = $t;
    return $out;
}
function c2_drain_unlock(mysqli $db): void { c2_q($db, "UNLOCK TABLES"); }
function c2_fence_lower(mysqli $db, string $webroot): void
{
    // RB-20 (v9): pencabutan fence diserialkan dengan
    // kunci operator bersama dan menuntut keadaan aman
    // yang eksplisit — fase idle, atau fase done dengan
    // topologi pasca-swap (rollback tuntas). Fase
    // berjalan apa pun (fenced/archived/exported/
    // restoring/disposition) MENOLAK: fence tidak bisa
    // dicabut di tengah operasi, termasuk di jendela
    // sesudah RENAME sebelum disposisi tercatat.
    c2__lock($db);
    try {
        $gres = c2_q($db, "SELECT DISTINCT gen FROM c2_rb_disposition WHERE status = 'unresolved'");
        $gens = [];
        while ($gr = $gres->fetch_assoc()) $gens[] = (int)$gr['gen'];
        foreach ($gens as $g2) c2__aggregate_sync_all($db, $g2);
        if (c2_disposition_pending($db)) throw new RuntimeException('FENCE DITOLAK dicabut: masih ada disposisi unresolved di c2_rb_disposition — selesaikan dulu per item lewat c2_disposition_resolve_item()/c2_disposition_settle_item()');
        if (c2_disposition_items_pending($db)) throw new RuntimeException('FENCE DITOLAK dicabut: masih ada ITEM disposisi unresolved — selesaikan dulu per item');
        $st = c2_state($db);
        $phase = (string)$st['phase'];
        if ($phase === 'done') {
            if (c2_topology($db, (int)$st['gen']) !== 'post-swap') throw new RuntimeException('FENCE DITOLAK dicabut: fase done tetapi topologi bukan pasca-swap');
        } elseif ($phase === 'idle') {
            // RB-20 (v10): idle saja TIDAK cukup — untuk
            // generasi tercatat, topologi harus persis
            // 'live' (tidak ada swap menggantung).
            if ((int)$st['gen'] > 0 && c2_topology($db, (int)$st['gen']) !== 'live') throw new RuntimeException('FENCE DITOLAK dicabut: fase idle tetapi topologi generasi ' . $st['gen'] . ' bukan live');
            // RB-20 (v11): state gen 0 tidak membebaskan
            // pemeriksaan — sapuan topologi generasi
            // TERAKHIR: swap menggantung (campur/hilang)
            // pada generasi mana pun menolak pencabutan.
            $maxg = (int)c2_q($db, "SELECT COALESCE(MAX(gen), 0) g FROM c2_rb_gen")->fetch_assoc()['g'];
            $closedG = (int)($st['last_closed_gen'] ?? 0);
            if ($maxg > $closedG) {
                // RB-20 (v12): keadaan lepas yang aman untuk
                // generasi belum tertutup HANYA topologi
                // 'live'. post-swap (live masih arsip),
                // campur, dan hilang (tabel live tidak
                // lengkap) semuanya menolak — termasuk
                // kasus artefak swap sudah dibersihkan:
                // tabel live yang hilang itu sendiri adalah
                // buktinya. Generasi TERTUTUP tidak disapu
                // (last_closed_gen), jadi topologi historis
                // tidak ikut campur.
                $tp = c2_topology($db, $maxg);
                if ($tp !== 'live') throw new RuntimeException("FENCE DITOLAK dicabut: topologi generasi terakhir ($maxg) adalah $tp — swap belum tuntas");
            }
        } else {
            throw new RuntimeException("FENCE DITOLAK dicabut: fase '$phase' bukan keadaan aman (idle/done)");
        }
        $p = c2_fence_path($webroot);
        if (file_exists($p) && !unlink($p)) throw new RuntimeException("tidak bisa mencabut fence $p");
    } finally { c2__unlock($db); }
}
function c2_disposition_record(mysqli $db, int $gen, string $tbl, int $rows, string $detail): void
{
    c2_stmt($db, "INSERT INTO c2_rb_disposition (gen, tbl, rows_found, detail, status) VALUES (?, ?, ?, ?, 'unresolved') ON DUPLICATE KEY UPDATE rows_found = VALUES(rows_found), detail = VALUES(detail), status = 'unresolved', resolved_at = NULL", 'isis', [$gen, $tbl, $rows, $detail]);
}
function c2_disposition_pending(mysqli $db): array
{
    c2_state_init($db);
    $out = [];
    $res = c2_q($db, "SELECT gen, tbl, rows_found, detail FROM c2_rb_disposition WHERE status = 'unresolved' ORDER BY gen, tbl");
    while ($r = $res->fetch_assoc()) $out[] = $r;
    return $out;
}
function c2_disposition_finalize_locked(mysqli $db, int $gen): string
{
    // Transisi disposition -> idle HANYA bila: fase
    // memang 'disposition' generasi ini, tidak ada
    // agregat/item unresolved, dan PERSAMAAN
    // REKONSILIASI (RB-21) terpenuhi: keadaan live ==
    // snapshot generasi + delta yang tercatat dari
    // semua item 'settled' (urutan resolusi). Perubahan
    // live apa pun di luar delta terverifikasi itu
    // MENOLAK finalisasi.
    $st = c2_state($db);
    if ($st['phase'] !== 'disposition' || (int)$st['gen'] !== $gen) return 'finalisasi tidak berlaku (fase kini ' . $st['phase'] . ')';
    // RB-22 (v13.1+v13.2): kelengkapan manifes —
    // DIPINDAH ke sini (sebelum soft-return 'tertahan'):
    // pelanggaran integritas bukti adalah penolakan
    // KERAS dan wajib dievaluasi walau masih ada item
    // pending; kalau tidak, finalisasi pulang dengan
    // string 'tertahan' dan penolakan keras tidak
    // pernah tercapai (r2 b57: T44b/T44c lolos diam).
    // RB-22 (v13.1): kelengkapan manifes — penanda
    // inventaris lengkap wajib untuk generasi ini dan
    // SETIAP tabel yang diharapkan wajib bermanifes
    // non-null; baris manifes yang dihapus/null dari
    // luar jalur inventaris menahan finalisasi.
    $stM = c2_state($db);
    if ((int)($stM['manifest_gen'] ?? 0) !== $gen) throw new RuntimeException("FINALISASI DITOLAK: inventaris generasi $gen belum lengkap (penanda manifest_gen tidak cocok) — jalankan pemeriksaan karantina utuh dulu");
    foreach (c2_tables() as $tx) {
        $mx = c2_stmt($db, "SELECT manifest_hash, manifest_items FROM c2_rb_disposition WHERE gen = ? AND tbl = ?", 'is', [$gen, $tx])->get_result()->fetch_assoc();
        if (!$mx || $mx['manifest_hash'] === null) throw new RuntimeException("FINALISASI DITOLAK: manifes tabel $tx tidak lengkap (hilang/null) — bukti inventaris tidak utuh");
        // RB-22 (v13.2): manifest_items null = tidak
        // lengkap; kardinalitas item diverifikasi
        // independen — agregat yang sudah resolved pun
        // tidak lolos tanpa hitungan item yang cocok.
        if ($mx['manifest_items'] === null) throw new RuntimeException("FINALISASI DITOLAK: manifest_items tabel $tx null — bukti inventaris tidak utuh");
        $actual = (int)c2_q($db, "SELECT COUNT(*) c FROM c2_rb_disposition_item WHERE gen = $gen AND tbl = '" . $db->real_escape_string($tx) . "'")->fetch_assoc()['c'];
        if ($actual !== (int)$mx['manifest_items']) throw new RuntimeException("FINALISASI DITOLAK: jumlah item tabel $tx ($actual) tidak cocok manifes ({$mx['manifest_items']}) — bukti inventaris tidak utuh");
    c2__aggregate_sync_all($db, $gen);
    $left = (int)c2_q($db, "SELECT COUNT(*) c FROM c2_rb_disposition WHERE gen = $gen AND status = 'unresolved'")->fetch_assoc()['c'];
    $leftI = (int)c2_q($db, "SELECT COUNT(*) c FROM c2_rb_disposition_item WHERE gen = $gen AND status = 'unresolved'")->fetch_assoc()['c'];
    if ($left > 0 || $leftI > 0) return "finalisasi tertahan: $left agregat + $leftI item generasi $gen belum resolved";
    $row = c2_q($db, "SELECT snapshot FROM c2_rb_gen WHERE gen = $gen")->fetch_assoc();
    if (!$row) throw new RuntimeException("finalisasi gagal: snapshot generasi $gen tidak ditemukan");
    $expect = json_decode((string)$row['snapshot'], true);
    // RB-22 (v12): inventaris DUA ARAH melawan manifes
    // item generasi. (a) Manifes -> kenyataan: SETIAP
    // item ber-row_hash (baris nyata terinventaris)
    // wajib masih ada di karantina dengan hash yang
    // sama — tabel hilang, baris hilang (termasuk
    // penghapusan yang mengembalikan jumlah ke nilai
    // harapan), atau isi berubah MENOLAK finalisasi.
    // (b) Kenyataan -> manifes: SETIAP baris di SETIAP
    // tabel karantina generasi wajib punya item.
    $scanCache = [];
    $scan = function (string $t) use ($db, $gen, &$scanCache) {
        if (isset($scanCache[$t])) return $scanCache[$t];
        $qq = "c2quar_g{$gen}_$t";
        if (!c2_table_exists($db, $qq)) return $scanCache[$t] = null;
        $resq = $db->query("SELECT * FROM `$qq`");
        $rows = $resq->fetch_all(MYSQLI_ASSOC);
        $resq->free();
        $map = [];
        foreach ($rows as $qr) { [$ikx, ] = c2__item_identity($t, $qr); $map[$ikx] = $qr; }
        return $scanCache[$t] = $map;
    };
    $resI = c2_q($db, "SELECT item_key, tbl, row_hash FROM c2_rb_disposition_item WHERE gen = $gen AND row_hash <> ''");
    while ($im = $resI->fetch_assoc()) {
        // Item sintetis tanpa-baris membawa hash
        // SENTINEL (penanda ketiadaan), bukan hash
        // baris nyata — tidak ikut arah (a).
        if (str_ends_with((string)$im['item_key'], ':__tanpa_baris__')) continue;
        $map = $scan((string)$im['tbl']);
        if ($map === null) throw new RuntimeException("FINALISASI DITOLAK: tabel karantina generasi $gen untuk item {$im['item_key']} HILANG — bukti tidak utuh");
        if (!isset($map[(string)$im['item_key']])) throw new RuntimeException("FINALISASI DITOLAK: baris karantina {$im['item_key']} HILANG sejak inventaris — bukti tidak utuh");
        if (c2__row_hash($map[(string)$im['item_key']]) !== (string)$im['row_hash']) throw new RuntimeException("FINALISASI DITOLAK: baris karantina {$im['item_key']} BERUBAH sejak inventaris — bukti tidak utuh");
    }
    // Arah (b) hanya untuk tabel yang MENYIMPANG: baris
    // seed config yang sehat memang tidak punya item
    // (bukan bukti disposisi); baris baru apa pun
    // membuat tabelnya menyimpang, jadi cakupan tidak
    // menyempit. Arah (a) di atas menutup penghapusan.
    foreach (c2_tables() as $t) {
        $qq = "c2quar_g{$gen}_$t";
        if (!c2_table_exists($db, $qq)) continue;
        [$cc] = c2_table_hash($db, $qq);
        $want = ($t === c2_tables()[4]) ? 1 : 0;
        $okc = ($cc === $want);
        if ($okc && $want === 1) $okc = c2_seed_content_ok($db, $qq);
        if ($okc) continue;
        $map = $scan($t);
        foreach ($map as $ikx => $qr) {
            if (!c2__item_row($db, $gen, (string)$ikx)) throw new RuntimeException("FINALISASI DITOLAK: baris karantina $ikx belum terinventaris — jalankan pemeriksaan karantina ulang");
        }
    }
    }
    // RB-22 (v13): manifes per tabel — SETIAP tabel
    // karantina yang terinventaris (termasuk yang sehat/
    // kosong saat inventaris) wajib masih ada dengan
    // (jumlah, hash) persis seperti inventaris awal.
    $resM = c2_q($db, "SELECT tbl, manifest_count, manifest_hash FROM c2_rb_disposition WHERE gen = $gen AND manifest_hash IS NOT NULL");
    while ($mm = $resM->fetch_assoc()) {
        $qq = "c2quar_g{$gen}_" . $mm['tbl'];
        if ((string)$mm['manifest_hash'] === 'missing') {
            if (c2_table_exists($db, $qq)) throw new RuntimeException("FINALISASI DITOLAK: tabel karantina {$mm['tbl']} MUNCUL KEMBUDI sesudah tercatat hilang (manifes) — bukti tidak utuh");
            continue;
        }
        if (!c2_table_exists($db, $qq)) throw new RuntimeException("FINALISASI DITOLAK: tabel karantina {$mm['tbl']} HILANG sejak inventaris awal (manifes) — bukti tidak utuh");
        [$mc, $mh] = c2_table_hash($db, $qq);
        if ($mc !== (int)$mm['manifest_count'] || $mh !== (string)$mm['manifest_hash']) throw new RuntimeException("FINALISASI DITOLAK: isi karantina {$mm['tbl']} BERUBAH sejak inventaris awal (manifes) — bukti tidak utuh");
    }
    $res = c2_q($db, "SELECT delta FROM c2_rb_disposition_item WHERE gen = $gen AND status = 'resolved' AND action = 'settled' AND delta IS NOT NULL ORDER BY seq, resolved_at, item_key");
    while ($r = $res->fetch_assoc()) {
        $d = json_decode((string)$r['delta'], true);
        if (is_array($d)) foreach ($d as $t => $v) $expect[$t] = ['count' => (int)$v['count'], 'hash' => (string)$v['hash']];
    }
    $live = c2_snapshot($db);
    foreach ($live as $t => $v) {
        if (!isset($expect[$t]) || (int)$expect[$t]['count'] !== (int)$v['count'] || (string)$expect[$t]['hash'] !== (string)$v['hash'])
            throw new RuntimeException("FINALISASI DITOLAK: ledger hasil tidak cocok persamaan rekonsiliasi generasi $gen pada tabel $t — ada perubahan live di luar delta settlement terverifikasi");
    }
    c2_state_set($db, 'idle', 0);
    c2_state_set_restore_kind($db, null);
    return "disposisi generasi $gen tuntas terverifikasi (persamaan rekonsiliasi) — state kembali idle";
}
/** Finalisasi terpisah: memulihkan crash di antara
 *  resolusi item terakhir dan transisi state, atau
 *  mencoba ulang sesudah ledger diperbaiki. */
function c2_disposition_finalize(mysqli $db, int $gen): string
{
    c2__lock($db);
    try { return c2_disposition_finalize_locked($db, $gen); }
    finally { c2__unlock($db); }
}
function c2_disposition_items_pending(mysqli $db, ?int $gen = null): array
{
    c2_state_init($db);
    $w = $gen === null ? '' : " AND gen = $gen";
    $out = [];
    $res = c2_q($db, "SELECT gen, item_key, tbl, pay_key, rows_found FROM c2_rb_disposition_item WHERE status = 'unresolved'$w ORDER BY gen, item_key");
    while ($r = $res->fetch_assoc()) $out[] = $r;
    return $out;
}
function c2__row_hash(array $r): string
{
    // Hash kanonis baris karantina (RB-22): kunci
    // diurutkan, nilai sebagai string — perubahan isi
    // apa pun mengubah hash.
    ksort($r);
    $norm = [];
    foreach ($r as $k => $v) $norm[$k] = $v === null ? null : (string)$v;
    $j = json_encode($norm);
    if ($j === false) throw new RuntimeException('row_hash gagal: baris tidak dapat di-encode JSON (byte rusak / UTF-8 tidak valid) — bukti ditolak, bukan di-hash sebagai string kosong');
    return hash('sha256', $j);
}
function c2_disposition_item_record(mysqli $db, int $gen, string $itemKey, string $tbl, string $payKey, int $rowsFound, string $rowHash = ''): void
{
    // Item yang sudah resolved TIDAK pernah dibangkitkan
    // ulang oleh pemeriksaan karantina berikutnya;
    // row_hash hanya diperbarui selama unresolved.
    c2_stmt($db, "INSERT INTO c2_rb_disposition_item (gen, item_key, tbl, pay_key, rows_found, status, row_hash) VALUES (?, ?, ?, ?, ?, 'unresolved', ?) ON DUPLICATE KEY UPDATE rows_found = IF(status = 'unresolved', VALUES(rows_found), rows_found), row_hash = IF(status = 'unresolved' AND (row_hash = '' OR row_hash IS NULL), VALUES(row_hash), row_hash)", 'isssis', [$gen, $itemKey, $tbl, $payKey, $rowsFound, $rowHash]);
}
function c2__item_row(mysqli $db, int $gen, string $itemKey)
{
    return c2_stmt($db, "SELECT tbl, pay_key, rows_found, status, action, proof_ref, row_hash, seq, intent FROM c2_rb_disposition_item WHERE gen = ? AND item_key = ?", 'is', [$gen, $itemKey])->get_result()->fetch_assoc();
}
function c2__aggregate_sync_all(mysqli $db, int $gen): void
{
    // Rekonsiliasi agregat menyeluruh (RB-20 v11):
    // sinkronkan SETIAP agregat generasi ini dari
    // keadaan itemnya. Idempoten — aman dipanggil
    // berulang dari finalize/fence_lower agar agregat
    // yang bangkit kembali oleh quarantine_check
    // sesudah item tuntas tidak menggantung selamanya.
    $res = c2_q($db, "SELECT DISTINCT tbl FROM c2_rb_disposition WHERE gen = $gen");
    $tbls = [];
    while ($r = $res->fetch_assoc()) $tbls[] = (string)$r['tbl'];
    foreach ($tbls as $t) c2__aggregate_sync($db, $gen, $t);
}
function c2__aggregate_sync(mysqli $db, int $gen, string $tbl): void
{
    // Agregat per tabel resolved HANYA bila semua item
    // tabel itu resolved.
    $etbl = $db->real_escape_string($tbl);
    $left = (int)c2_q($db, "SELECT COUNT(*) c FROM c2_rb_disposition_item WHERE gen = $gen AND tbl = '$etbl' AND status = 'unresolved'")->fetch_assoc()['c'];
    $any = (int)c2_q($db, "SELECT COUNT(*) c FROM c2_rb_disposition_item WHERE gen = $gen AND tbl = '$etbl'")->fetch_assoc()['c'];
    // RB-20 (v12): agregat TANPA item sama sekali TIDAK
    // boleh resolved otomatis — tidak ada inventaris
    // yang menopangnya; biarkan unresolved (fail-closed)
    // sampai pemeriksaan karantina mencatat itemnya.
    // RB-22 (v13): jumlah item wajib sama dengan manifes
    // inventaris — inventaris parsial tidak menyelesaikan
    // agregat.
    $mani = c2_stmt($db, "SELECT manifest_items FROM c2_rb_disposition WHERE gen = ? AND tbl = ?", 'is', [$gen, $tbl])->get_result()->fetch_assoc();
    // RB-22 (v13.2): manifes item NULL = belum ada
    // inventaris yang menopang — JANGAN pernah
    // auto-resolve tanpa manifes.
    if ($mani && $mani['manifest_items'] === null) return;
    if ($mani && $any !== (int)$mani['manifest_items']) return;
    if ($left === 0 && $any > 0) c2_stmt($db, "UPDATE c2_rb_disposition SET status = 'resolved', note = 'semua item resolved (v10)', resolved_at = NOW() WHERE gen = ? AND tbl = ? AND status = 'unresolved'", 'is', [$gen, $tbl]);
}
/** Resolusi per ITEM untuk aksi non-settlement
 *  (RB-19 v10): 'rejected' (penolakan beralasan atas
 *  baris yang ADA) atau 'evidence_loss' (KHUSUS baris
 *  tabel yang HILANG, rows_found = -1 — bukti hilang
 *  tidak boleh diselesaikan sebagai settled/rejected).
 *  'settled' TIDAK diterima di sini: settlement wajib
 *  lewat c2_disposition_settle_item agar buktinya
 *  dihasilkan sistem dan diverifikasi ke ledger. */
function c2_disposition_resolve_item(mysqli $db, int $gen, string $itemKey, string $operator, string $action, string $proofRef, string $note): string
{
    if (trim($operator) === '') throw new RuntimeException('RESOLUSI DITOLAK: identitas operator wajib diisi');
    if (!in_array($action, ['rejected', 'evidence_loss'], true)) throw new RuntimeException("RESOLUSI DITOLAK: aksi harus 'rejected' atau 'evidence_loss' (settlement lewat c2_disposition_settle_item)");
    if (trim($proofRef) === '') throw new RuntimeException('RESOLUSI DITOLAK: referensi bukti/dasar wajib diisi');
    if (trim($note) === '') throw new RuntimeException('RESOLUSI DITOLAK: catatan rekonsiliasi wajib diisi');
    if ($action === 'evidence_loss') {
        $auth = (array)(c2a('evidence_loss_authorizers') ?? []);
        if (!in_array($operator, $auth, true)) throw new RuntimeException("RESOLUSI DITOLAK: operator '$operator' tidak terdaftar sebagai pemberi otorisasi evidence_loss pada instalasi ini");
    }
    c2__lock($db);
    try {
        $row = c2__item_row($db, $gen, $itemKey);
        if (!$row) throw new RuntimeException("RESOLUSI DITOLAK: tidak ada item $itemKey pada generasi $gen");
        if ($row['status'] === 'resolved') {
            // Retry idempoten (RB-20 v11): rekonsiliasi
            // agregat dijalankan ULANG — crash di antara
            // update item dan sinkronisasi agregat tidak
            // meninggalkan agregat menggantung.
            if ($row['action'] === $action && $row['proof_ref'] === $proofRef) {
                c2__aggregate_sync($db, $gen, (string)$row['tbl']);
                $fin = c2_disposition_finalize_locked($db, $gen);
                return "item $itemKey generasi $gen sudah resolved (idempoten; agregat direkonsiliasi); $fin";
            }
            throw new RuntimeException("RESOLUSI DITOLAK: item $itemKey generasi $gen sudah resolved dengan aksi/bukti berbeda — konflik bukti");
        }
        $st = c2_state($db);
        if ($st['phase'] !== 'disposition' || (int)$st['gen'] !== $gen) throw new RuntimeException("RESOLUSI DITOLAK: generasi $gen tidak dalam fase disposition (kini " . $st['phase'] . ' gen ' . $st['gen'] . ")");
        $missing = (int)$row['rows_found'] === -1;
        if ($missing && $action !== 'evidence_loss') throw new RuntimeException("RESOLUSI DITOLAK: item $itemKey adalah bukti HILANG — hanya aksi 'evidence_loss' yang sah");
        if (!$missing && $action === 'evidence_loss') throw new RuntimeException("RESOLUSI DITOLAK: item $itemKey punya baris nyata — 'evidence_loss' tidak sah");
        // RB-20 (v13, diperluas v13.1): penolakan BUKTI
        // PEMBAYARAN (klaim + binding + watch) hanya oleh
        // operator terdaftar di 'reject_authorizers' —
        // bukti bebas + operator bebas tidak lagi cukup
        // menandai bukti pembayaran resolved. Wrapper
        // rilis mengosongkan daftar ini: penolakan bukti
        // pembayaran nonaktif sampai ada kanal otorisasi
        // tepercaya. Pemeriksaan item hilang di atas
        // didahulukan: aturan aksi per jenis item lebih
        // spesifik daripada otorisasi.
        if ($action === 'rejected' && in_array((string)$row['tbl'], [c2_tables()[0], c2_tables()[1], c2_tables()[2]], true)) {
            $rauth = (array)(c2a('reject_authorizers') ?? []);
            if (!in_array($operator, $rauth, true)) throw new RuntimeException("RESOLUSI DITOLAK: operator '$operator' tidak terdaftar sebagai pemberi otorisasi penolakan bukti pembayaran pada instalasi ini");
        }
        c2_stmt($db, "UPDATE c2_rb_disposition_item SET status = 'resolved', operator = ?, action = ?, proof_ref = ?, note = ?, resolved_at = NOW() WHERE gen = ? AND item_key = ? AND status = 'unresolved'", 'ssssis', [$operator, $action, $proofRef, $note, $gen, $itemKey]);
        c2__aggregate_sync($db, $gen, (string)$row['tbl']);
        $fin = c2_disposition_finalize_locked($db, $gen);
        return "item $itemKey generasi $gen resolved ($action, bukti $proofRef, oleh $operator); $fin";
    } finally { c2__unlock($db); }
}
/** Settlement per ITEM (RB-19/RB-21 v10): menjalankan
 *  callback settlement instalasi (idempoten, jalur
 *  apply yang ada) atas baris klaim + log dari
 *  KARANTINA, lalu MEMVERIFIKASI bukti yang
 *  dikembalikan callback: (a) baris bukti harus ADA
 *  di tabel ledger settlement adapter; (b) bukti yang
 *  sama tidak boleh terikat ke item resolved lain
 *  (idempotensi unik lintas generasi); (c) delta
 *  ledger akibat settlement dicatat dari diff
 *  snapshot sebelum/sesudah untuk persamaan
 *  finalisasi. Percobaan ulang sesudah crash di
 *  antara callback dan pencatatan: klaim live yang
 *  sudah ada dideteksi, callback idempoten
 *  mengembalikan bukti yang sama, delta dihitung
 *  dari keadaan live atas tabel settlement adapter. */
function c2_disposition_settle_item(mysqli $db, int $gen, string $itemKey, string $operator): string
{
    if (trim($operator) === '') throw new RuntimeException('SETTLE DITOLAK: identitas operator wajib diisi');
    $cb = c2a('settle_callback');
    if (!is_callable($cb)) throw new RuntimeException('SETTLE DITOLAK: instalasi ini belum memasang settle_callback — generasi tetap ter-fence untuk pemulihan manual terverifikasi');
    $claims = c2_tables()[0];
    c2__lock($db);
    try {
        $row = c2__item_row($db, $gen, $itemKey);
        if (!$row) throw new RuntimeException("SETTLE DITOLAK: tidak ada item $itemKey pada generasi $gen");
        if ((string)$row['tbl'] !== $claims) throw new RuntimeException("SETTLE DITOLAK: item $itemKey bukan item klaim ($claims)");
        if ($row['status'] === 'resolved') {
            if ($row['action'] === 'settled') {
                c2__aggregate_sync($db, $gen, $claims);
                $fin = c2_disposition_finalize_locked($db, $gen);
                return "item $itemKey generasi $gen sudah settled (idempoten, bukti " . $row['proof_ref'] . "); $fin";
            }
            throw new RuntimeException("SETTLE DITOLAK: item $itemKey sudah resolved sebagai " . $row['action']);
        }
        $st = c2_state($db);
        if ($st['phase'] !== 'disposition' || (int)$st['gen'] !== $gen) throw new RuntimeException("SETTLE DITOLAK: generasi $gen tidak dalam fase disposition (kini " . $st['phase'] . ' gen ' . $st['gen'] . ")");
        $ref = (string)$row['pay_key'];
        $q = "c2quar_g{$gen}_$claims";
        $claim = c2_q($db, "SELECT * FROM `$q` WHERE receipt_ref = '" . $db->real_escape_string($ref) . "'")->fetch_assoc();
        if (!$claim) throw new RuntimeException("SETTLE DITOLAK: baris klaim karantina untuk $ref tidak ditemukan");
        $logRow = null;
        $lq = "c2quar_g{$gen}_" . c2_log();
        if (c2_table_exists($db, $lq)) $logRow = c2_q($db, "SELECT * FROM `$lq` WHERE id = " . (int)$claim['log_id'])->fetch_assoc();
        if (!$logRow) {
            // Log karantina tidak disimpan terpisah (log
            // bukan tabel swap) — pakai baris log live
            // dengan id yang sama bila ada.
            $logRow = c2_q($db, "SELECT * FROM `" . c2_log() . "` WHERE id = " . (int)$claim['log_id'])->fetch_assoc();
            if (!$logRow) throw new RuntimeException("SETTLE DITOLAK: baris log untuk klaim $ref tidak ditemukan");
        }
        $proofTable = (string)c2a('settle_proof_table');
        $proofPk = (string)c2a('settle_proof_pk');
        $liveClaim = c2_q($db, "SELECT * FROM `$claims` WHERE receipt_ref = '" . $db->real_escape_string($ref) . "'")->fetch_assoc();
        // RB-19 (v11): NIAT durable + seq monoton
        // dicatat SEBELUM callback berjalan — crash di
        // tengah settlement meninggalkan niat yang
        // terlihat (bukan keadaan ambigu), dan
        // finalisasi mengurutkan delta by seq, bukan
        // timestamp detik.
        $seq = (int)c2_q($db, "SELECT COALESCE(MAX(seq), 0) + 1 sq FROM c2_rb_disposition_item WHERE gen = $gen")->fetch_assoc()['sq'];
        c2_stmt($db, "UPDATE c2_rb_disposition_item SET intent = ?, seq = ? WHERE gen = ? AND item_key = ?", 'siis', ["settle oleh $operator pada " . date('c'), $seq, $gen, $itemKey]);
        $before = c2_snapshot($db);
        $proof = (string)$cb($db, $claim, $logRow);
        if ($proof === '') throw new RuntimeException('SETTLE DITOLAK: callback tidak mengembalikan referensi bukti');
        $prow = c2_q($db, "SELECT `$proofPk` pk FROM `$proofTable` WHERE `$proofPk` = '" . $db->real_escape_string($proof) . "'")->fetch_assoc();
        if (!$prow) throw new RuntimeException("SETTLE DITOLAK: bukti settlement $proof TIDAK ADA di ledger $proofTable — bukti palsu ditolak");
        $verify = c2a('settle_verify');
        if (is_callable($verify)) {
            $prowFull = c2_q($db, "SELECT * FROM `$proofTable` WHERE `$proofPk` = '" . $db->real_escape_string($proof) . "'")->fetch_assoc();
            if (!$verify($db, $prowFull, $claim, $logRow)) throw new RuntimeException("SETTLE DITOLAK: bukti $proof tidak terikat ke pembayaran ini (verifikasi ikatan instalasi gagal) — bukti tak terkait ditolak");
        }
        $dupe = c2_q($db, "SELECT gen, item_key FROM c2_rb_disposition_item WHERE status = 'resolved' AND action = 'settled' AND proof_ref = '" . $db->real_escape_string($proof) . "' AND NOT (gen = $gen AND item_key = '" . $db->real_escape_string($itemKey) . "')")->fetch_assoc();
        if ($dupe) throw new RuntimeException("SETTLE DITOLAK: bukti $proof sudah terikat ke item " . $dupe['item_key'] . " generasi " . $dupe['gen'] . " — bukti dipakai ulang ditolak");
        $after = c2_snapshot($db);
        $delta = [];
        if ($liveClaim) {
            // Pemulihan crash: settlement sudah terlanjur
            // live sebelum pencatatan — delta = keadaan
            // live kini atas tabel yang disentuh
            // settlement (adapter: settle_tables).
            foreach ((array)c2a('settle_tables') as $t) if (isset($after[$t])) $delta[$t] = $after[$t];
        } else {
            foreach ($after as $t => $v) if ($v !== $before[$t]) $delta[$t] = $v;
        }
        c2_stmt($db, "UPDATE c2_rb_disposition_item SET status = 'resolved', operator = ?, action = 'settled', proof_ref = ?, note = 'settlement lewat jalur apply instalasi (callback idempoten)', delta = ?, resolved_at = NOW() WHERE gen = ? AND item_key = ? AND status = 'unresolved'", 'sssis', [$operator, $proof, json_encode($delta), $gen, $itemKey]);
        c2__aggregate_sync($db, $gen, $claims);
        $fin = c2_disposition_finalize_locked($db, $gen);
        return "item $itemKey generasi $gen SETTLED (bukti $proof di $proofTable, oleh $operator); $fin";
    } finally { c2__unlock($db); }
}
function c2_quarantine_check(mysqli $db, int $gen): int
{
    // Mengembalikan jumlah TABEL karantina berisi baris
    // TAK TERDUGA dan mencatat disposisi agregat + ITEM
    // per baris (RB-19 v10: identitas pembayaran yang
    // stabil, bukan agregat tabel). Isi baris seed
    // config diverifikasi terhadap template adapter.
    $bad = 0;
    // RB-22 (v13.2): INVALIDASI penanda inventaris
    // lengkap di AWAL scan — inventaris ulang yang
    // terputus (crash/kill di tengah) tidak boleh
    // mempertahankan penanda lengkap dari scan lama;
    // penanda hanya ditulis lagi di akhir scan utuh.
    c2_state_init($db);
    c2_q($db, "UPDATE c2_rb_state SET manifest_gen = 0 WHERE id = 1");
    // Kait jeda uji (env-gated, inert di produksi):
    // harness mengamati penanda saat scan berjalan.
    c2_test_pause('C2_TEST_PAUSE_QUARANTINE', 'c2-test-pause-quarantine');
    // RB-20: untuk restore CAMPURAN (niat durable
    // restore_kind = 'mixed'), topologi karantina wajib
    // LENGKAP — tabel karantina yang hilang adalah
    // penyimpangan tercatat, bukan dilewati diam-diam.
    $stq = c2_state($db);
    $mixed = ((int)$stq['gen'] === $gen && ($stq['restore_kind'] ?? null) === 'mixed');
    foreach (c2_tables() as $t) {
        $q = "c2quar_g{$gen}_$t";
        if (!c2_table_exists($db, $q)) {
            if ($mixed) {
                $bad++;
                c2_disposition_record($db, $gen, $t, -1, 'tabel karantina HILANG pada restore campuran — topologi tidak lengkap');
                c2_disposition_item_record($db, $gen, 'missing:' . $t, $t, 'missing:' . $t, -1);
                // RB-22 (v13r3): manifes inventaris
                // MENYIMPANG pertama (termasuk hilang):
                // penanda 'missing' + 1 item, menimpa
                // manifes sehat; finalisasi menuntut
                // tabel TETAP tidak ada.
                $priorM = c2_stmt($db, "SELECT status, manifest_items, manifest_hash, manifest_count, base_hash, base_count FROM c2_rb_disposition WHERE gen = ? AND tbl = ?", 'is', [$gen, $t])->get_result()->fetch_assoc();
                $firstDevM = !$priorM || $priorM['manifest_hash'] === null || (int)($priorM['manifest_items'] ?? 0) === 0;
                if ($firstDevM) {
                    $anomM = null;
                    if ($priorM && $priorM['base_hash'] !== null && (int)($priorM['manifest_items'] ?? 0) === 0) $anomM = 'baseline sehat berubah saat inventaris ulang: count ' . (int)$priorM['base_count'] . ' hash ' . (string)$priorM['base_hash'] . ' -> tabel HILANG';
                    c2_stmt($db, "UPDATE c2_rb_disposition SET manifest_count = -1, manifest_hash = 'missing', manifest_items = 1, base_count = IF(base_hash IS NULL, -1, base_count), base_hash = IF(base_hash IS NULL, 'missing', base_hash), anomaly = COALESCE(?, anomaly) WHERE gen = ? AND tbl = ?", 'sis', [$anomM, $gen, $t]);
                }
            }
            continue;
        }
        [$c, $ch] = c2_table_hash($db, $q);
        $want = ($t === c2_tables()[4]) ? 1 : 0;
        $okc = ($c === $want);
        if ($okc && $want === 1) $okc = c2_seed_content_ok($db, $q);
        if ($okc) {
            // RB-22 (v13): tabel SEHAT pun masuk manifes
            // (agregat resolved + digest awal) agar
            // penghapusan/perubahan sesudah inventaris
            // terdeteksi finalisasi. Manifes hanya
            // ditulis saat masih kosong (immutable).
            c2_stmt($db, "INSERT INTO c2_rb_disposition (gen, tbl, rows_found, detail, status, manifest_count, manifest_hash, manifest_items, base_count, base_hash) VALUES (?, ?, ?, 'manifes tabel sehat (v13)', 'resolved', ?, ?, 0, ?, ?) ON DUPLICATE KEY UPDATE manifest_count = IF(manifest_hash IS NULL, VALUES(manifest_count), manifest_count), manifest_hash = IF(manifest_hash IS NULL, VALUES(manifest_hash), manifest_hash), manifest_items = IF(manifest_items IS NULL, VALUES(manifest_items), manifest_items), base_count = IF(base_hash IS NULL, VALUES(base_count), base_count), base_hash = IF(base_hash IS NULL, VALUES(base_hash), base_hash)", 'isiisis', [$gen, $t, (int)$c, (int)$c, $ch, (int)$c, $ch]);
        }
        if (!$okc) {
            $bad++;
            c2_disposition_record($db, $gen, $t, (int)$c, "karantina berisi $c baris (harap $want" . ($want === 1 ? ', isi seed harus cocok template' : '') . ')');
            // Satu item per baris nyata di karantina.
            // Baris dibaca SEMUA dulu (buffered) — insert
            // item tidak boleh berjalan di tengah result
            // yang masih streaming (commands out of sync).
            $res = $db->query("SELECT * FROM `$q`");
            $rows = $res->fetch_all(MYSQLI_ASSOC);
            $res->free();
            $nItem = 0;
            foreach ($rows as $r) {
                [$ik, $pk] = c2__item_identity($t, $r);
                c2_disposition_item_record($db, $gen, $ik, $t, $pk, 1, c2__row_hash($r));
                $nItem++;
            }
            if ($nItem === 0) {
                // RB-22 (v11): tabel menyimpang TANPA baris
                // (mis. seed config hilang) tetap mendapat
                // item agar bisa diresolusi eksplisit —
                // bukan menggantung selamanya.
                c2_disposition_item_record($db, $gen, $t . ':__tanpa_baris__', $t, $t, (int)$c, c2__row_hash(['__kosong__' => $t]));
            }
            // RB-22 (v13r3): manifes tabel BEKU pada
            // inventaris MENYIMPANG pertama (digest
            // pertama bukti): menimpa manifes sehat
            // (agregat resolved, 0 item) saat tabel
            // berubah sehat -> menyimpang; inventaris
            // ulang sesudahnya TIDAK mengganti baseline
            // (mutasi + inventaris ulang tertangkap).
            $nMan = $nItem === 0 ? 1 : $nItem;
            $priorD = c2_stmt($db, "SELECT status, manifest_items, manifest_hash, manifest_count, base_hash, base_count FROM c2_rb_disposition WHERE gen = ? AND tbl = ?", 'is', [$gen, $t])->get_result()->fetch_assoc();
            $firstDevD = !$priorD || $priorD['manifest_hash'] === null || (int)($priorD['manifest_items'] ?? 0) === 0;
            if ($firstDevD) {
                // RB-22 (v13.1): baseline PERTAMA tidak
                // pernah ditimpa; perubahan dari baseline
                // sehat dicatat sebagai anomali durable.
                $anomD = null;
                if ($priorD && $priorD['base_hash'] !== null && (int)($priorD['manifest_items'] ?? 0) === 0 && (string)$priorD['base_hash'] !== $ch) $anomD = 'baseline sehat berubah saat inventaris ulang: count ' . (int)$priorD['base_count'] . ' hash ' . (string)$priorD['base_hash'] . ' -> count ' . (int)$c . ' hash ' . $ch;
                c2_stmt($db, "UPDATE c2_rb_disposition SET manifest_count = ?, manifest_hash = ?, manifest_items = ?, base_count = IF(base_hash IS NULL, ?, base_count), base_hash = IF(base_hash IS NULL, ?, base_hash), anomaly = COALESCE(?, anomaly) WHERE gen = ? AND tbl = ?", 'isiissis', [(int)$c, $ch, $nMan, (int)$c, $ch, $anomD, $gen, $t]);
            }
        }
    }
    // RB-22 (v13.1): penanda inventaris LENGKAP hanya
    // ditulis sesudah scan utuh selesai — inventaris
    // terputus tidak pernah menandainya.
    c2_stmt($db, "UPDATE c2_rb_state SET manifest_gen = ? WHERE id = 1", 'i', [$gen]);
    return $bad;
}
/** Identitas stabil per baris karantina: klaim ->
 *  receipt_ref, binding -> evidence_key, watch ->
 *  digits+account, config -> seed, outbox -> id,
 *  selain itu kolom PK pertama. */
function c2__item_identity(string $t, array $r): array
{
    if (strpos($t, '_receipt_claims') !== false && isset($r['receipt_ref'])) return ['claim:' . $r['receipt_ref'], (string)$r['receipt_ref']];
    if (strpos($t, '_evidence_bindings') !== false && isset($r['evidence_key'])) return ['binding:' . $r['evidence_key'], (string)$r['evidence_key']];
    if (strpos($t, '_evidence_watch') !== false && isset($r['digits'])) return ['watch:' . $r['digits'] . ':' . ($r['account'] ?? ''), (string)$r['digits']];
    if (strpos($t, '_alert_config') !== false) return ['config:seed', 'config'];
    if (strpos($t, '_alert_outbox') !== false && isset($r['id'])) return ['outbox:' . $r['id'], 'outbox:' . $r['id']];
    $k = array_key_first($r);
    return [$t . ':' . $r[$k], (string)$r[$k]];
}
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
function c2_archive_prepare(mysqli $db, int $gen, string $t, array $snap, string $phase = 'fenced'): void
{
    $arch = "c2arch_g{$gen}_$t";
    if (c2_table_exists($db, $arch)) {
        [$c, $h] = c2_table_hash($db, $arch);
        if ($c === $snap[$t]['count'] && $h === $snap[$t]['hash']) return;
        // Arsip yang tidak cocok: boleh dibuang HANYA bila
        // belum difinalisasi (fase fenced). Sesudah fase
        // archived, arsip adalah bukti final — MENOLAK.
        if ($phase !== 'fenced') throw new RuntimeException("arsip final tidak cocok snapshot: $arch — MENOLAK, jangan hapus bukti");
        c2_q($db, "DROP TABLE `$arch`");
    }
    c2_q($db, "CREATE TABLE `$arch` LIKE `$t`");
}
function c2_archive_fill(mysqli $db, int $gen, string $t, array $snap): void
{
    $arch = "c2arch_g{$gen}_$t";
    // Idempotent: arsip yang sudah lengkap dilewati —
    // crash sesudah fill sebelum transisi fase tidak
    // menduplikasi baris saat resume.
    [$c, $h] = c2_table_hash($db, $arch);
    if ($c === $snap[$t]['count'] && $h === $snap[$t]['hash']) return;
    if ($c !== 0) throw new RuntimeException("arsip sebagian terisi tapi tidak cocok snapshot: $arch — MENOLAK, jangan timpa bukti");
    c2_q($db, "INSERT INTO `$arch` SELECT * FROM `$t`");
    [$c, $h] = c2_table_hash($db, $arch);
    if ($c !== $snap[$t]['count'] || $h !== $snap[$t]['hash']) throw new RuntimeException("arsip $arch tidak cocok snapshot");
}
/** Ekspor dengan jurnal (RB-12/SEC-05/SEC-06). Mengembalikan
 *  [path, sha256, bytes]. Bila $stopAfter === 'published',
 *  berhenti sesudah rename sebelum update metadata
 *  (titik injeksi crash untuk pengujian). */
function c2_export(mysqli $db, int $gen, string $root, string $stopAfter = ''): array
{
    $dir = $root . '/c2export-g' . $gen;
    if (is_link($dir)) throw new RuntimeException("direktori generasi adalah symlink — DITOLAK: $dir");
    if (!is_dir($dir)) {
        $old = umask(0077);
        $ok = mkdir($dir, 0700, true);
        umask($old);
        if (!$ok) throw new RuntimeException("tidak bisa membuat $dir");
    }
    if (is_link($dir)) throw new RuntimeException("direktori generasi adalah symlink — DITOLAK: $dir");
    $realDir = realpath($dir);
    $realRoot = realpath($root);
    if ($realDir === false || $realRoot === false || strpos($realDir, $realRoot . '/') !== 0) throw new RuntimeException("direktori generasi di luar root backup tepercaya — DITOLAK: $dir");
    if (!chmod($dir, 0700)) throw new RuntimeException("chmod direktori ekspor gagal: $dir");
    $final = $dir . '/export-' . $gen . '.sql';
    $journal = $dir . '/manifest-g' . $gen . '.json';
    $j = null;
    if (file_exists($journal)) {
        if (is_link($journal)) throw new RuntimeException("jurnal adalah symlink — DITOLAK: $journal");
        $raw = file_get_contents($journal);
        if ($raw === false) throw new RuntimeException("jurnal tidak bisa dibaca: $journal");
        $j = json_decode($raw, true);
        if (!is_array($j) || ($j['gen'] ?? null) !== $gen || ($j['account'] ?? null) !== c2a('account')) throw new RuntimeException("jurnal tidak cocok generasi/instalasi — DITOLAK: $journal");
        if (($j['tmp'] ?? '') === '' || ($j['final'] ?? '') === '' || ($j['sha256'] ?? '') === '' || !isset($j['bytes'])) throw new RuntimeException("jurnal tidak lengkap/rusak — DITOLAK: $journal");
        $realTmp = realpath($j['tmp']);
        if ($realTmp !== false && strpos($realTmp, $realDir . '/') !== 0) throw new RuntimeException("path temp jurnal di luar direktori generasi — DITOLAK");
        if ($j['final'] !== $final) throw new RuntimeException("path final jurnal tidak cocok — DITOLAK: $journal");
    }
    if ($j && file_exists($final)) {
        if (filesize($final) === (int)$j['bytes'] && hash_file('sha256', $final) === $j['sha256']) {
            // Adopsi dari jurnal = catat metadata yang
            // tertunda akibat crash (RB-12).
            c2__sync_or_fail($dir);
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
        c2__sync_or_fail($dir);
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
    $wr("-- ekspor rollback C2 v7 generasi $gen " . date('c') . "\n");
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
    $j = ['gen' => $gen, 'account' => c2a('account'), 'tmp' => $tmp, 'final' => $final, 'bytes' => $bytes, 'sha256' => $sha];
    // SEC-06: publikasi jurnal atomik (temp + rename) +
    // hasil tulis dicek penuh (panjang + fsync).
    // SEC-06 (v7): crash sebelum rename jurnal
    // meninggalkan temp. Bila temp itu jurnal lengkap
    // yang cocok (dan temp ekspornya utuh), pulihkan
    // darinya; bila tidak, karantina — jangan gagal
    // dan jangan timpa bukti.
    $jtmp = $journal . '.tmp';
    if (file_exists($jtmp)) {
        $raw = @file_get_contents($jtmp);
        $pj = $raw !== false ? json_decode($raw, true) : null;
        $recoverable = is_array($pj)
            && ($pj['gen'] ?? null) === $gen && ($pj['account'] ?? null) === c2a('account')
            && ($pj['tmp'] ?? '') !== '' && ($pj['final'] ?? '') === $final
            && ($pj['sha256'] ?? '') !== '' && isset($pj['bytes'])
            && file_exists($pj['tmp'])
            && filesize($pj['tmp']) === (int)$pj['bytes']
            && hash_file('sha256', $pj['tmp']) === $pj['sha256'];
        if ($recoverable) {
            if (!rename($pj['tmp'], $final)) throw new RuntimeException('publikasi atomik dari jurnal temp gagal');
            if (!rename($jtmp, $journal)) throw new RuntimeException('publikasi atomik jurnal temp gagal');
            if (filesize($final) !== (int)$pj['bytes'] || hash_file('sha256', $final) !== $pj['sha256']) throw new RuntimeException('ekspor dari jurnal temp gagal verifikasi');
            c2__sync_or_fail($dir);
            c2_stmt($db, "UPDATE c2_rb_gen SET export_path = ?, export_sha256 = ?, export_bytes = ?, export_published = 1, journal_path = ? WHERE gen = ?", 'ssiss', [$final, $pj['sha256'], (int)$pj['bytes'], $journal, $gen]);
            return [$final, $pj['sha256'], (int)$pj['bytes']];
        }
        $q = $jtmp . '.quarantine-' . date('YmdHis') . '-' . getmypid();
        if (!rename($jtmp, $q)) throw new RuntimeException("tidak bisa mengkarantina jurnal temp $jtmp");
    }
    $jf = fopen($jtmp, 'x');
    if (!$jf) throw new RuntimeException("tidak bisa menulis jurnal temp $jtmp");
    $enc = json_encode($j);
    $n = fwrite($jf, $enc);
    if ($n !== strlen($enc)) throw new RuntimeException("tulis jurnal tidak lengkap: $jtmp");
    c2_fsync_check($jf, $jtmp);
    fclose($jf);
    if (!chmod($jtmp, 0600)) throw new RuntimeException("chmod jurnal temp gagal: $jtmp");
    if (!rename($jtmp, $journal)) throw new RuntimeException("publikasi atomik jurnal gagal: $journal");
    if (!rename($tmp, $final)) throw new RuntimeException('publikasi atomik ekspor gagal');
    if (filesize($final) !== $bytes || hash_file('sha256', $final) !== $sha) throw new RuntimeException('ekspor gagal verifikasi sesudah publikasi');
    c2__sync_or_fail($dir);
    c2_test_pause('C2_TEST_PAUSE_AFTER_PUBLISH', 'c2-test-published');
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
/** Verifikasi tabel c2off (hasil renama) == snapshot DAN
 *  kolom baru tabel log == snapshot. Menangkap tulisan
 *  yang menyelinap di jendela mikro antara verifikasi
 *  ulang dan RENAME — termasuk tulisan yang hanya
 *  menyentuh log (apply yang memperbarui kolom baru). */
function c2_verify_off(mysqli $db, int $gen, array $snap): void
{
    foreach (c2_tables() as $t) {
        $off = "c2off_g{$gen}_$t";
        if (!c2_table_exists($db, $off)) throw new RuntimeException("tabel c2off hilang: $off");
        [$c, $h] = c2_table_hash($db, $off);
        if ($c !== $snap[$t]['count'] || $h !== $snap[$t]['hash']) throw new RuntimeException("c2off tidak cocok snapshot: $off — tulisan menyelinap terdeteksi, bukti utuh di c2off, JANGAN tandai done sebelum disposisi manual");
    }
    [$c, $h] = c2_table_hash($db, c2_log());
    if ($c !== $snap[c2_log()]['count'] || $h !== $snap[c2_log()]['hash']) throw new RuntimeException('tabel log berubah sesudah snapshot — tulisan menyelinap (kemungkinan apply) terdeteksi, JANGAN tandai done sebelum disposisi manual');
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
    if ($st['phase'] === 'disposition') throw new RuntimeException('ROLLBACK DITOLAK: disposisi unresolved generasi ' . $gen . ' — selesaikan dulu per item lewat c2_disposition_resolve_item()/c2_disposition_settle_item()');
    if ($st['phase'] === 'idle') {
        $pend = c2_disposition_pending($db);
        if ($pend) throw new RuntimeException('ROLLBACK DITOLAK: disposisi unresolved generasi ' . $pend[0]['gen'] . ' — selesaikan dulu per item lewat c2_disposition_resolve_item()/c2_disposition_settle_item()');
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
            // RB-17 (v7): resume pasca-swap ikut cek fence +
            // drain — sebelumnya langsung verifikasi tanpa
            // keduanya (L382-388 di audit CPA39).
            if (!file_exists(c2_fence_path($webroot))) throw new RuntimeException('RESUME DITOLAK: fence hilang — pasang kembali fence sebelum melanjutkan');
            c2_drain_lock($db, $drainTimeout, c2_restore_lock_tables($db, $gen));
            try {
                c2_verify_archives($db, $gen, $snap);
                c2_verify_off($db, $gen, $snap);
                // RB-17 (v10): penyelesaian pasca-swap WAJIB
                // ikut memverifikasi ledger vs snapshot —
                // tulisan ledger-saja sesudah swap tidak
                // boleh lolos hanya karena arsip utuh.
                c2_verify_ledger($db, $snap);
            } finally { c2_drain_unlock($db); }
            [$fp, $fs, $fb] = c2_export($db, $gen, $root, $stopAfter);
            $log[] = "PEMULIHAN pasca-swap: arsip + c2off + ekspor + ledger terverifikasi (tidak ada bukti hilang)";
            c2_state_set($db, 'done', $gen);
            return array_merge($log, ['rollback selesai (dipulihkan dari topologi pasca-swap)']);
        }
        $st = c2_state($db);
    }
    // Progresi bersama dari fase tercatat (fenced/archived/exported).
    // Prepare arsip dulu (tanpa kunci — tabel arsip belum ada),
    // baru kunci drain yang mencakup tabel arsip.
    if ($st['phase'] === 'fenced') {
        foreach (array_merge(c2_tables(), [c2_log()]) as $t) c2_archive_prepare($db, $gen, $t, $snap, $st['phase']);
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
        c2_test_pause('C2_TEST_PAUSE_BEFORE_RENAME', 'c2-test-prerename');
        $pairs = [];
        foreach (c2_tables() as $t) $pairs[] = "`$t` TO `c2off_g{$gen}_$t`";
        c2_q($db, 'RENAME TABLE ' . implode(', ', $pairs));
        $log[] = 'RENAME atomik live -> c2off_g' . $gen;
        c2_verify_off($db, $gen, $snap);
        c2_test_pause('C2_TEST_PAUSE_AFTER_RENAME', 'c2-test-postrename');
        // RB-17 (v11): jalur NORMAL ikut memverifikasi
        // ledger sesudah RENAME sebelum menandai done —
        // pemeriksaan TERAKHIR sebelum done, sehingga
        // tulisan ledger-saja di jendela pasca-swap
        // (termasuk selama jeda apa pun) tertangkap.
        c2_verify_ledger($db, $snap);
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
    $lk = $db->query("SELECT GET_LOCK('c2_rollback', 10) g")->fetch_assoc();
    if ((int)$lk['g'] !== 1) throw new RuntimeException('restart sedang berjalan di proses lain — coba lagi sesudahnya');
    try {
        if (!file_exists(c2_fence_path($webroot))) throw new RuntimeException('RESTART DITOLAK: fence hilang sebelum operasi berjalan di bawah kunci');
        $st = c2_state($db);
        $old = (int)$st['gen'];
        if ($st['phase'] === 'restoring') throw new RuntimeException('RESTART DITOLAK: restore sedang berjalan');
        // RB-16 (v7): topologi dicek DULU untuk SEMUA fase
        // dengan generasi aktif — bukan hanya 'done'.
        // Crash sesudah RENAME sebelum state done
        // meninggalkan fase 'exported' + topologi
        // pasca-swap; restart di sana akan menghilangkan
        // rujukan generasi. Restart hanya sah bila
        // topologi persis 'live' (semua live ada, tanpa c2off).
        if ($old > 0) {
            $topo = c2_topology($db, $old);
            if ($topo !== 'live') throw new RuntimeException("RESTART DITOLAK: topologi $topo pada generasi $old — pakai restore bila bukti di c2off, atau periksa manual");
        }
        if (!in_array($st['phase'], ['idle', 'fenced', 'archived', 'exported'], true)) throw new RuntimeException('RESTART DITOLAK: fase ' . $st['phase'] . ' tidak boleh di-restart');
        if ($old > 0) {
            c2_stmt($db, "INSERT INTO c2_rb_abandoned (gen, phase, reason) VALUES (?, ?, 'restart operator') ON DUPLICATE KEY UPDATE phase = VALUES(phase), reason = VALUES(reason)", 'is', [$old, $st['phase']]);
        }
        c2_state_set($db, 'idle', 0);
        return ["generasi $old ditinggalkan (arsip/ekspor/jurnal tetap tersimpan sebagai bukti; tercatat di c2_rb_abandoned); rollback berikutnya mulai generasi baru"];
    } finally { $db->query("SELECT RELEASE_LOCK('c2_rollback')"); }
}
/** Restore — protokol admission bersama (RB-09):
 *  fence wajib ada + drain terkunci + kunci operator
 *  + validasi topologi/snapshot sebelum mutasi. */
 /** Keadaan pasca-migrasi-ulang: semua tabel C2 live
 *  kosong KECUALI config berisi persis 1 baris seed
 *  migrasi. Dipakai pra-cek DAN di bawah drain lock. */
function c2_seed_content_ok(mysqli $db, ?string $table = null): bool
{
    // RB-19 (v8): baris seed config harus cocok ISI
    // dengan template adapter (seed_config: wa_number,
    // enabled, updated_by) — satu baris dengan isi salah
    // BUKAN keadaan segar.
    $tpl = c2a('seed_config');
    if (!is_array($tpl) || !$tpl) return false;
    $t = $table ?? c2_tables()[4];
    $row = $db->query("SELECT * FROM `$t` LIMIT 1")->fetch_assoc();
    if (!$row) return false;
    foreach ($tpl as $col => $val) {
        if (!array_key_exists($col, $row)) return false;
        if ((string)$row[$col] !== (string)$val) return false;
    }
    return true;
}
function c2_fresh_live(mysqli $db): bool
{
    foreach (c2_tables() as $t) {
        [$c] = c2_table_hash($db, $t);
        if ($t === c2_tables()[4]) { if ($c !== 1) return false; }
        elseif ($c !== 0) return false;
    }
    return c2_seed_content_ok($db);
}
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
    // RB-20 (v10): fence dicek ULANG sesudah kunci
    // operator diperoleh — pemeriksaan di c2_restore()
    // sebelum kunci tidak cukup (fence_lower yang
    // bersamaan bisa mencabutnya di antaranya; kini
    // keduanya terserialkan oleh kunci yang sama dan
    // restore membatalkan diri bila fence sudah hilang).
    if (!file_exists(c2_fence_path($webroot))) throw new RuntimeException('RESTORE DITOLAK: fence hilang sebelum operasi berjalan di bawah kunci — pasang kembali fence sebelum restore');
    $log = [];
    $root = c2_backup_root($webroot, $backupRoot);
    $st = c2_state($db); $gen = (int)$st['gen'];
    if ($st['phase'] !== 'done' && $st['phase'] !== 'restoring') throw new RuntimeException('restore hanya dari fase done/restoring, kini: ' . $st['phase']);
    $row = c2_q($db, "SELECT snapshot, export_path, export_sha256, export_bytes FROM c2_rb_gen WHERE gen = $gen")->fetch_assoc();
    $snap = json_decode($row['snapshot'], true);
    $topo = c2_topology($db, $gen);
    // RB-15: ekspor WAJIB ada + terverifikasi (atau dapat
    // dipulihkan dari jurnal); tidak boleh dilewati diam-diam.
    if (empty($row['export_path']) || !file_exists($row['export_path'])) {
        // Pemulihan HANYA dari jurnal — ekspor baru dari
        // tabel live akan berisi keadaan saat ini (bukan
        // bukti pra-rollback) sehingga dilarang di sini.
        $journal = $root . '/c2export-g' . $gen . '/manifest-g' . $gen . '.json';
        if (!file_exists($journal)) throw new RuntimeException('RESTORE DITOLAK: ekspor hilang dan jurnal tidak ada — bukti tidak dapat dipulihkan');
        try { [$fp, $fs, $fb] = c2_export($db, $gen, $root); }
        catch (Throwable $e) { throw new RuntimeException('RESTORE DITOLAK: ekspor hilang dan tidak dapat dipulihkan dari jurnal (' . $e->getMessage() . ')'); }
        if (!file_exists($fp) || filesize($fp) !== $fb || hash_file('sha256', $fp) !== $fs) throw new RuntimeException('RESTORE DITOLAK: ekspor hilang dan tidak dapat dipulihkan dari jurnal');
        $row['export_path'] = $fp; $row['export_sha256'] = $fs; $row['export_bytes'] = $fb;
        $log[] = 'RESTORE: ekspor dipulihkan dari jurnal';
    }
    if (filesize($row['export_path']) !== (int)$row['export_bytes'] || hash_file('sha256', $row['export_path']) !== $row['export_sha256']) throw new RuntimeException('RESTORE DITOLAK: ekspor tidak cocok metadata');
    if ($topo === 'post-swap') {
        c2_verify_archives($db, $gen, $snap);
        $log[] = 'RESTORE: topologi pasca-swap terdeteksi — menyelesaikan dari sana';
    } elseif ($topo === 'live') {
        $live = c2_snapshot($db);
        if ($live === $snap) {
            // RB-19 (v8): resume crash TIDAK boleh menandai
            // idle tanpa memeriksa karantina generasi ini.
            $bad = c2_quarantine_check($db, $gen);
            if ($bad > 0) {
                c2_state_set($db, 'disposition', $gen);
                $log[] = "RESTORE: live cocok snapshot TETAPI karantina generasi $gen berisi tulisan terlambat — disposisi dicatat, state TIDAK idle";
                return array_merge($log, ['restore selesai DENGAN DISPOSISI (generasi ' . $gen . ')']);
            }
            $log[] = 'RESTORE: topologi live — restore sudah diterapkan sebelumnya (idempotent)';
            c2_state_set($db, 'idle', 0);
            return array_merge($log, ['restore selesai (sudah diterapkan)']);
        }
        throw new RuntimeException('RESTORE DITOLAK: tabel live tidak cocok snapshot — periksa manual');
    } elseif ($topo === 'campur') {
        // RB-15: keadaan pasca-migrasi-ulang TIBA sebagai
        // 'campur' (live dibuat ulang + c2off masih ada).
        // Satu baris seed BUKAN bukti restore: live hanya
        // sah bila persis kosong kecuali baris seed config,
        // DAN c2off cocok snapshot — maka arsip
        // dikembalikan lewat swap, bukan dianggap sudah
        // direstore.
        $fresh = c2_fresh_live($db);
        if (!$fresh) throw new RuntimeException('RESTORE DITOLAK: topologi campur dan live bukan keadaan pasca-migrasi-ulang — periksa manual');
        $log[] = 'RESTORE: live = keadaan pasca-migrasi-ulang — arsip dikembalikan lewat swap';
        // RB-18 (v7): validasi fresh + seed DIULANG di bawah
        // drain lock — cek sebelum kunci tidak cukup,
        // karena klaim yang masuk terlambat di antaranya
        // akan terhapus oleh DROP lama. DROP diganti SATU
        // RENAME atomik: live -> karantina (dipertahankan,
        // tidak pernah dihapus) + c2off -> live.
        c2_test_pause('C2_TEST_PAUSE_BEFORE_RESTORE_LOCK', 'c2-test-prelock');
        c2_drain_lock($db, $drainTimeout, c2_restore_lock_tables($db, $gen));
        try {
            c2_state_set($db, 'restoring', $gen);
            c2_state_set_restore_kind($db, 'mixed');
            c2_verify_archives($db, $gen, $snap);
            c2_verify_off($db, $gen, $snap);
            c2_verify_ledger($db, $snap);
            if (!c2_fresh_live($db)) throw new RuntimeException('RESTORE DITOLAK: live berubah antara pra-cek dan kunci (tulisan terlambat) — periksa manual');
        } finally { c2_drain_unlock($db); }
        c2_test_pause('C2_TEST_PAUSE_BEFORE_RENAME', 'c2-test-prerename');
        $pairs = [];
        foreach (c2_tables() as $t) { $pairs[] = "`$t` TO `c2quar_g{$gen}_$t`"; $pairs[] = "`c2off_g{$gen}_$t` TO `$t`"; }
        c2_q($db, 'RENAME TABLE ' . implode(', ', $pairs));
        $live = c2_snapshot($db);
        if ($live !== $snap) throw new RuntimeException('restore gagal: snapshot live sesudah swap tidak cocok');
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
        c2_state_set($db, 'idle', 0);
        $log[] = 'restore selesai: live == snapshot generasi ' . $gen;
        return $log;
    } else {
        throw new RuntimeException("RESTORE DITOLAK: topologi $topo pada generasi $gen — periksa manual");
    }
    c2_drain_lock($db, $drainTimeout, c2_restore_lock_tables($db, $gen));
    try {
        c2_state_set($db, 'restoring', $gen);
        c2_state_set_restore_kind($db, 'ordinary');
        c2_verify_archives($db, $gen, $snap);
        c2_verify_off($db, $gen, $snap);
        c2_verify_ledger($db, $snap);
    } finally { c2_drain_unlock($db); }
    // RENAME tidak bisa jalan di bawah LOCK TABLES —
    // verifikasi ulang c2off sesudah kunci dilepas,
    // baru renama + verifikasi live.
    c2_verify_off($db, $gen, $snap);
    c2_test_pause('C2_TEST_PAUSE_BEFORE_RENAME', 'c2-test-prerename');
    $pairs = [];
    foreach (c2_tables() as $t) $pairs[] = "`c2off_g{$gen}_$t` TO `$t`";
    c2_q($db, 'RENAME TABLE ' . implode(', ', $pairs));
    $live = c2_snapshot($db);
    if ($live !== $snap) throw new RuntimeException('restore gagal: snapshot live sesudah swap tidak cocok');
    c2_test_pause('C2_TEST_PAUSE_AFTER_RENAME', 'c2-test-postrename');
    c2_state_set($db, 'idle', 0);
    $log[] = 'restore selesai: live == snapshot generasi ' . $gen;
    return $log;
}
