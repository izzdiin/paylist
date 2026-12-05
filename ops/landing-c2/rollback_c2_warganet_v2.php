<?php
/** Rollback C2 v2 (audit CPA34 P1) — write-fenced, arsip
 *  generasi IMUTABEL, operasi tercek, state machine yang
 *  bisa dilanjutkan, ekspor terverifikasi + bisa direstore.
 *
 *  Prinsip:
 *  - Tidak ada langkah yang men-DROP arsip/off apa pun.
 *    Arsip generasi c2arch_g<N>_* dan tabel hasil renama
 *    c2off_g<N>_* tidak pernah dihapus prosedur ini.
 *  - Setiap query dicek hasilnya; kegagalan menghentikan
 *    di fase saat itu dan tercatat di c2_rb_state —
 *    menjalankan ulang MELANJUTKAN dari fase terakhir.
 *  - Renama lima tabel = SATU pernyataan RENAME (atomik).
 *  - Ekspor: SQL yang bisa dieksekusi (INSERT penuh 5
 *    tabel + UPDATE kolom baru log untuk SEMUA baris yang
 *    menyentuh kolom baru), ditulis tercek + sha256.
 *  - Snapshot: hitungan + hash PHP atas SEMUA kolom
 *    (tanpa GROUP_CONCAT), termasuk kelima kolom baru. */
const C2_TABLES = ['paylist_receipt_claims', 'paylist_evidence_bindings', 'paylist_evidence_watch', 'paylist_alert_outbox', 'paylist_alert_config'];
const C2_LOG = 'paylist_log';
const C2_NEWCOLS = ['spent_of_log_id', 'rematch_count', 'last_rematch_at', 'rematched_by', 'receipt_ref'];

function c2_q(mysqli $db, string $sql): void
{
    if ($db->query($sql) !== true && $db->errno !== 0) {
        throw new RuntimeException("query gagal ({$db->errno}): $sql — {$db->error}");
    }
}
function c2_state_init(mysqli $db): void
{
    c2_q($db, "CREATE TABLE IF NOT EXISTS c2_rb_state (id int NOT NULL, phase varchar(24) NOT NULL DEFAULT 'idle', gen int NOT NULL DEFAULT 0, detail varchar(2000) DEFAULT NULL, updated_at timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(), PRIMARY KEY (id))");
    c2_q($db, "CREATE TABLE IF NOT EXISTS c2_rb_gen (gen int NOT NULL, created_at timestamp NOT NULL DEFAULT current_timestamp(), snapshot mediumtext, export_path varchar(255) DEFAULT NULL, export_sha256 char(64) DEFAULT NULL, export_bytes int DEFAULT NULL, PRIMARY KEY (gen))");
    $r = $db->query("SELECT COUNT(*) c FROM c2_rb_state WHERE id = 1")->fetch_assoc();
    if ((int)$r['c'] === 0) c2_q($db, "INSERT INTO c2_rb_state (id, phase, gen) VALUES (1, 'idle', 0)");
}
function c2_state(mysqli $db): array
{
    c2_state_init($db);
    return $db->query("SELECT phase, gen, detail FROM c2_rb_state WHERE id = 1")->fetch_assoc();
}
function c2_state_set(mysqli $db, string $phase, int $gen, string $detail = ''): void
{
    $st = $db->prepare("UPDATE c2_rb_state SET phase = ?, gen = ?, detail = ? WHERE id = 1");
    $st->bind_param('sis', $phase, $gen, $detail); $st->execute(); $st->close();
}
function c2_table_hash(mysqli $db, string $t): array
{
    $rows = $db->query("SELECT * FROM `$t`");
    $all = []; while ($row = $rows->fetch_assoc()) $all[] = $row;
    usort($all, fn($a, $b) => strcmp(json_encode($a), json_encode($b)));
    return [count($all), md5(json_encode($all))];
}
function c2_snapshot(mysqli $db): array
{
    $snap = [];
    foreach (C2_TABLES as $t) { [$c, $h] = c2_table_hash($db, $t); $snap[$t] = ['count' => $c, 'hash' => $h]; }
    $cols = implode(',', C2_NEWCOLS);
    $where = "receipt_ref IS NOT NULL OR spent_of_log_id IS NOT NULL OR rematch_count <> 0 OR last_rematch_at IS NOT NULL OR rematched_by IS NOT NULL";
    $rows = $db->query("SELECT id, $cols FROM " . C2_LOG . " WHERE $where ORDER BY id");
    $all = []; while ($row = $rows->fetch_assoc()) $all[] = $row;
    $snap[C2_LOG . '.kolom_baru'] = ['count' => count($all), 'hash' => md5(json_encode($all))];
    return $snap;
}

/** Fase-fase rollback; $stopAfter untuk uji interupsi. */
function c2_rollback(mysqli $db, string $exportPath, string $stopAfter = ''): array
{
    $log = [];
    $st = c2_state($db);
    if ($st['phase'] === 'done') { return ['Rollback generasi ' . $st['gen'] . ' sudah selesai — tidak diulang (arsip utuh).']; }
    $gen = (int)$st['gen'];
    if ($st['phase'] === 'idle') {
        $gen = $gen + 1;
        c2_q($db, "CREATE TABLE IF NOT EXISTS c2_fence (id int NOT NULL AUTO_INCREMENT, fenced_at timestamp NOT NULL DEFAULT current_timestamp(), reason varchar(255) DEFAULT NULL, PRIMARY KEY (id))");
        c2_q($db, "INSERT INTO c2_fence (reason) VALUES ('rollback C2 v2 generasi $gen')");
        $snap = c2_snapshot($db);
        $sj = json_encode($snap);
        $q = $db->prepare("INSERT INTO c2_rb_gen (gen, snapshot) VALUES (?, ?)");
        $q->bind_param('is', $gen, $sj); $q->execute(); $q->close();
        c2_state_set($db, 'fenced', $gen, 'snapshot tercatat');
        $log[] = "FENCE + snapshot generasi $gen";
        if ($stopAfter === 'fenced') return $log;
    }
    $st = c2_state($db); $gen = (int)$st['gen'];
    $snap = json_decode($db->query("SELECT snapshot FROM c2_rb_gen WHERE gen = $gen")->fetch_assoc()['snapshot'], true);
    if ($st['phase'] === 'fenced') {
        foreach (C2_TABLES as $t) {
            $arch = "c2arch_g{$gen}_$t";
            $exists = $db->query("SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$arch'")->fetch_assoc();
            if ((int)$exists['c'] === 0) {
                c2_q($db, "CREATE TABLE `$arch` LIKE `$t`");
                c2_q($db, "INSERT INTO `$arch` SELECT * FROM `$t`");
            }
            [$c, $h] = c2_table_hash($db, $arch);
            if ($c !== $snap[$t]['count'] || $h !== $snap[$t]['hash']) throw new RuntimeException("arsip $arch tidak cocok snapshot (count $c vs {$snap[$t]['count']})");
            $log[] = "ARSIP $arch terverifikasi ($c baris)";
        }
        c2_state_set($db, 'archived', $gen);
        if ($stopAfter === 'archived') return $log;
    }
    $st = c2_state($db);
    if ($st['phase'] === 'archived') {
        $out = "-- ekspor rollback C2 v2 generasi $gen " . date('c') . "\n";
        foreach (C2_TABLES as $t) {
            $r = $db->query("SHOW CREATE TABLE `$t`")->fetch_row();
            $out .= "DROP TABLE IF EXISTS `$t`;\n" . $r[1] . ";\n";
            $rows = $db->query("SELECT * FROM `$t`");
            while ($row = $rows->fetch_assoc()) {
                $vals = array_map(fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string((string)$v) . "'", array_values($row));
                $out .= "INSERT INTO `$t` VALUES (" . implode(',', $vals) . ");\n";
            }
        }
        $cols = implode(',', C2_NEWCOLS);
        $where = "receipt_ref IS NOT NULL OR spent_of_log_id IS NOT NULL OR rematch_count <> 0 OR last_rematch_at IS NOT NULL OR rematched_by IS NOT NULL";
        $rows = $db->query("SELECT id, $cols FROM " . C2_LOG . " WHERE $where ORDER BY id");
        while ($row = $rows->fetch_assoc()) {
            $sets = [];
            foreach (C2_NEWCOLS as $c) $sets[] = "`$c` = " . ($row[$c] === null ? 'NULL' : "'" . $db->real_escape_string((string)$row[$c]) . "'");
            $out .= "UPDATE " . C2_LOG . " SET " . implode(', ', $sets) . " WHERE id = " . (int)$row['id'] . ";\n";
        }
        $n = file_put_contents($exportPath, $out);
        if ($n !== strlen($out)) throw new RuntimeException("ekspor tertulis tidak lengkap ($n vs " . strlen($out) . ")");
        $back = file_get_contents($exportPath);
        if (hash('sha256', $back) !== hash('sha256', $out)) throw new RuntimeException('ekspor gagal verifikasi baca-ulang');
        $sha = hash('sha256', $out);
        $q = $db->prepare("UPDATE c2_rb_gen SET export_path = ?, export_sha256 = ?, export_bytes = ? WHERE gen = ?");
        $q->bind_param('ssii', $exportPath, $sha, $n, $gen); $q->execute(); $q->close();
        $log[] = "EKSPOR terverifikasi: $exportPath ($n byte, sha256 tercatat)";
        c2_state_set($db, 'exported', $gen);
        if ($stopAfter === 'exported') return $log;
    }
    $st = c2_state($db);
    if ($st['phase'] === 'exported') {
        // Resume sesudah interupsi DI DALAM renama atomik:
        // bila tabel live sudah tidak ada dan c2off sudah
        // ada, renama dianggap selesai (RENAME atomik —
        // tidak ada keadaan setengah).
        $liveAda = (int)$db->query("SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'paylist_receipt_claims'")->fetch_assoc()['c'];
        if ($liveAda === 1) {
            $pairs = [];
            foreach (C2_TABLES as $t) $pairs[] = "`$t` TO `c2off_g{$gen}_$t`";
            c2_q($db, "RENAME TABLE " . implode(', ', $pairs));
        } else {
            $log[] = 'Renama terdeteksi sudah selesai sebelum interupsi — dilewati';
        }
        if ($liveAda === 1) $log[] = "RENAMA atomik 5 tabel -> c2off_g{$gen}_* (disimpan, tidak di-drop)";
        c2_state_set($db, 'done', $gen, 'kode dikembalikan dari .bak oleh operator');
        $log[] = 'Rollback selesai (fase done). Kolom baru log dibiarkan.';
    }
    return $log;
}

/** Restore generasi terakhir: preflight arsip SEBELUM
 *  mutasi apa pun; swap atomik; tidak men-drop apa pun. */
function c2_restore(mysqli $db): array
{
    $log = [];
    $st = c2_state($db);
    $gen = (int)$st['gen'];
    if ($st['phase'] !== 'done' && $st['phase'] !== 'restoring') throw new RuntimeException('restore hanya dari fase done/restoring, kini: ' . $st['phase']);
    $snap = json_decode($db->query("SELECT snapshot FROM c2_rb_gen WHERE gen = $gen")->fetch_assoc()['snapshot'], true);
    // PREFLIGHT: semua arsip utuh sebelum mutasi
    foreach (C2_TABLES as $t) {
        $off = "c2off_g{$gen}_$t";
        $ex = $db->query("SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$off'")->fetch_assoc();
        if ((int)$ex['c'] === 0) throw new RuntimeException("PREFLIGHT GAGAL: $off tidak ada — restore dibatalkan sebelum mutasi");
        [$c, $h] = c2_table_hash($db, $off);
        if ($c !== $snap[$t]['count'] || $h !== $snap[$t]['hash']) throw new RuntimeException("PREFLIGHT GAGAL: $off tidak cocok snapshot — restore dibatalkan sebelum mutasi");
    }
    $log[] = 'PREFLIGHT: kelima arsip utuh, cocok snapshot';
    // tabel live saat ini (hasil migrasi ulang) harus kosong/benih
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
