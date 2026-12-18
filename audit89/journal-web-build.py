#!/usr/bin/env python3
import pathlib, sys
BASE = pathlib.Path(__file__).resolve().parent / "final" if "__file__" in globals() else pathlib.Path("/home/hatch/workspace/pl28d-work/mvp-p1/audit89-work/final")
def rep(p, old, new, n=1):
    s=p.read_text()
    c=s.count(old)
    assert c==n, f"{p} count {c}!={n} for {old[:80]!r}"
    p.write_text(s.replace(old,new))
    print("OK",p.name,old[:60].replace("\n"," "))

for rel in ["bayarQR/release_authority.php","paylist/release_authority.php"]:
    p=BASE/rel
    rep(p,"<?php\n// Audit89-A staging iso:",
        "<?php\n// Audit89 journal+web: owner setuju executor-host-only +\n"
        "// CLI-only. Release/closure/check/init/backup/restore/\n"
        "// reconcile journal HANYA CLI aktor terdaftar ber-uid\n"
        "// allowlist; web SAPI = BLOCK_CLI_ONLY nol kredit\n"
        "// (notify karantina tidak lewat berkas ini, tetap jalan).\n"
        "// Journal backup/restore terverifikasi rantai+genesis+\n"
        "// divergensi DB sebelum swap di bawah lock, restore\n"
        "// hanya release_enabled=false, stale/blank-genesis\n"
        "// ditolak, re-pin inode + reconcile wajib sebelum enable.\n"
        "// Audit89-A staging iso:")
    # config options
    rep(p,"function paylist_release_authority_config() {",
        "function paylist_release_authority_config($opts = []) {")
    rep(p,"""    if (($cfg['release_enabled'] ?? null) !== true
        || ($cfg['shared_filesystem'] ?? null) !== true) {
        return [null, 'release_enabled/shared_filesystem config tidak true — release disabled fail-closed (audit86)'];
    }""",
        """    $allowDisabled = !empty($opts['allow_disabled']);
    if ((($cfg['release_enabled'] ?? null) !== true
            && !($allowDisabled && ($cfg['release_enabled'] ?? null) === false))
        || ($cfg['shared_filesystem'] ?? null) !== true) {
        return [null, 'release_enabled/shared_filesystem config tidak true — release disabled fail-closed (audit86)'];
    }""")
    rep(p,"""    foreach (['lock_path', 'audit_log_path'] as $k) {
        $p = $cfg[$k] ?? '';
        if (!paylist_release_authority_parent_ok($p, $trustedUid, $trustedGid)
            || !paylist_release_authority_file_ok($p, $trustedUid, true, $trustedGid, true)) {""",
        """    $allowJournalUnpinned = !empty($opts['allow_journal_unpinned']);
    foreach (['lock_path', 'audit_log_path'] as $k) {
        $p = $cfg[$k] ?? '';
        if ($k === 'audit_log_path' && $allowJournalUnpinned) {
            if (!paylist_release_authority_parent_ok($p, $trustedUid, $trustedGid)) {
                return [null, 'audit_log_path parent tidak aman/luar webroot — BLOCK restore (audit89)'];
            }
            continue;
        }
        if (!paylist_release_authority_parent_ok($p, $trustedUid, $trustedGid)
            || !paylist_release_authority_file_ok($p, $trustedUid, true, $trustedGid, true)) {""")
    rep(p,"""    foreach ([['lock_path', 'lock_identity'], ['audit_log_path', 'journal_identity']] as [$pk, $ik]) {
        $st = @stat((string)$cfg[$pk]);""",
        """    foreach ([['lock_path', 'lock_identity'], ['audit_log_path', 'journal_identity']] as [$pk, $ik]) {
        if ($pk === 'audit_log_path' && $allowJournalUnpinned) continue;
        $st = @stat((string)$cfg[$pk]);""")
    rep(p,"    $cfg['_digest'] = hash('sha256', $raw);",
        "    $cfg['_release_enabled'] = (($cfg['release_enabled'] ?? null) === true);\n    $cfg['_digest'] = hash('sha256', $raw);")
    # actor_ok CLI-only + decision
    rep(p,"""// Aktor bertugas + ikatan CLI uid. [ok, errorNote]
function paylist_release_authority_actor_ok(array $cfg, $actor) {
    if ($actor === '' || $actor !== $cfg['_active_actor']) {
        return [false, 'aktor bukan operator/backup terdaftar yang sedang bertugas — ditolak nol kredit baru (audit86)'];
    }
    if (php_sapi_name() === 'cli') {""",
        """// Aktor bertugas + ikatan CLI uid. [ok, errorNote, decision]
// Audit89 CLI-only (keputusan owner): web SAPI apa pun
// ditolak sebelum lock/journal/settlement, walau sesi admin
// + aktor bernama benar. Notify karantina tidak ke sini.
function paylist_release_authority_actor_ok(array $cfg, $actor) {
    if (php_sapi_name() !== 'cli') {
        return [false, 'release hanya CLI host eksekutor (keputusan owner CLI-only) — web SAPI ditolak nol kredit, event tetap karantina antrean operator SLA <=24 jam (audit89)', 'BLOCK_CLI_ONLY'];
    }
    if ($actor === '' || $actor !== $cfg['_active_actor']) {
        return [false, 'aktor bukan operator/backup terdaftar yang sedang bertugas — ditolak nol kredit baru (audit86)', 'BLOCK_ACTOR'];
    }
    if (php_sapi_name() === 'cli') {""")
    rep(p,"return [false, 'uid CLI aktor tidak di allowlist config — ditolak nol kredit baru (audit86)'];",
        "return [false, 'uid CLI aktor tidak di allowlist config — ditolak nol kredit baru (audit86)', 'BLOCK_ACTOR'];")
    rep(p,"return [false, 'uid CLI terikat lebih dari satu aktor bernama — ditolak nol kredit baru (audit87)'];",
        "return [false, 'uid CLI terikat lebih dari satu aktor bernama — ditolak nol kredit baru (audit87)', 'BLOCK_ACTOR'];")
    rep(p,"    return [true, null];\n}\n\nfunction paylist_release_authority_db_identity",
        "    return [true, null, null];\n}\n\nfunction paylist_release_authority_db_identity")
    # journal read helper + divergence records + backup/restore/reconcile: insert before journal_init
    helper = r'''
// Audit89: verifikasi berkas journal kandidat (backup/temp)
// tanpa pin inode: rantai seq/prev/hash + authority +
// genesis persis pin. [records|null, errorNote]
function paylist_release_journal_read_candidate(array $cfg, $path) {
    if (is_link($path) || !is_file($path)) {
        return [null, 'berkas journal kandidat hilang/symlink — BLOCK (audit89)'];
    }
    if (!paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {
        return [null, 'berkas journal kandidat ownership/mode tidak aman (0660 grup authority) — BLOCK (audit89)'];
    }
    $fh = @fopen($path, 'rb');
    if ($fh === false) return [null, 'berkas journal kandidat tidak terbaca — BLOCK (audit89)'];
    $records = []; $err = null;
    try {
        if (!flock($fh, LOCK_SH)) throw new RuntimeException('flock');
        while (($line = fgets($fh)) !== false) {
            if (trim($line) === '') { $err = 'baris kosong journal kandidat — BLOCK (audit89)'; break; }
            $rec = json_decode(trim($line), true);
            if (!is_array($rec) || !isset($rec['kind'])) { $err = 'baris journal kandidat rusak/terpotong — BLOCK (audit89)'; break; }
            $records[] = $rec;
        }
        flock($fh, LOCK_UN);
    } catch (Throwable $e) { $err = 'baca journal kandidat gagal — BLOCK (audit89)'; }
    finally { fclose($fh); }
    if ($err !== null) return [null, $err];
    if (count($records) === 0) {
        return [null, 'journal kandidat kosong tanpa genesis — BLOCK, blank genesis dilarang (audit89)'];
    }
    $prev = str_repeat('0', 64);
    foreach ($records as $i => $rec) {
        if ((int)($rec['seq'] ?? -1) !== $i
            || (string)($rec['prev_sha256'] ?? '') !== $prev
            || (string)($rec['authority_id'] ?? '') !== (string)$cfg['authority_id']
            || (string)($rec['record_sha256'] ?? '') !== paylist_release_journal_record_hash($rec)) {
            return [null, 'rantai hash journal kandidat putus seq ' . $i . ' — BLOCK (audit89)'];
        }
        $prev = (string)$rec['record_sha256'];
    }
    $g = $records[0];
    if (($g['kind'] ?? '') !== 'authority_genesis'
        || (string)$g['record_sha256'] !== (string)$cfg['journal_identity']['genesis_sha256']) {
        return [null, 'genesis journal kandidat tidak persis pin config — BLOCK, genesis baru/blank dilarang (audit89)'];
    }
    return [$records, null];
}
// Aktor journal CLI: operator/backup terdaftar (backup hanya
// untuk backup/reconcile; restore operator saja di pemanggil).
function paylist_release_journal_actor_ok(array $cfg, $actor, $operatorOnly) {
    if (php_sapi_name() !== 'cli') {
        return [false, 'operasi journal hanya CLI host eksekutor — web SAPI BLOCK_CLI_ONLY (audit89)', 'BLOCK_CLI_ONLY'];
    }
    $operator = trim((string)$cfg['actors']['operator']);
    $backup = trim((string)$cfg['actors']['backup']);
    $actor = trim((string)$actor);
    if ($actor !== $operator && ($operatorOnly || $actor !== $backup)) {
        return [false, 'aktor journal bukan ' . ($operatorOnly ? 'operator' : 'operator/backup')
            . ' terdaftar — BLOCK (audit89)', 'BLOCK_ACTOR'];
    }
    $uid = paylist_release_authority_euid();
    $allowed = $cfg['cli_actor_uids'][$actor] ?? [];
    if ($uid < 0 || !in_array($uid, $allowed, true)) {
        return [false, 'uid CLI aktor journal tidak di allowlist — BLOCK (audit89)', 'BLOCK_ACTOR'];
    }
    foreach (($cfg['cli_actor_uids'] ?? []) as $other => $uids) {
        if ($other !== $actor && is_array($uids) && in_array($uid, $uids, true)) {
            return [false, 'uid CLI terikat lebih dari satu aktor — BLOCK (audit89)', 'BLOCK_ACTOR'];
        }
    }
    return [true, null, null];
}
function paylist_release_journal_dest_ok(array $cfg, $path) {
    $path = trim((string)$path);
    if ($path === '' || $path[0] !== '/'
        || !paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'])) {
        return false;
    }
    $canon = function ($p) {
        $r = realpath(dirname($p));
        return ($r === false ? dirname($p) : $r) . '/' . basename($p);
    };
    foreach ([paylist_release_authority_config_path(),
              (string)$cfg['lock_path'], (string)$cfg['audit_log_path']] as $fixed) {
        if ($canon($path) === $canon($fixed)) return false;
    }
    return true;
}
// Backup journal konsisten di bawah lock otoritas: salinan
// persis + manifest head, xb (tidak menimpa), fsync berkas
// + direktori, 0660 grup authority, di luar webroot.
function paylist_release_authority_journal_backup($actor, $dest) {
    $out = ['ok' => false, 'applied' => false, 'note' => ''];
    [$cfg, $err] = paylist_release_authority_config(['allow_disabled' => true]);
    if ($cfg === null) { $out['note'] = $err; $out['authority_decision'] = 'BLOCK_DISABLED'; return $out; }
    [$okA, $errA, $decA] = paylist_release_journal_actor_ok($cfg, $actor, false);
    if (!$okA) { $out['note'] = $errA; $out['authority_decision'] = $decA; return $out; }
    $dest = trim((string)$dest);
    if (!paylist_release_journal_dest_ok($cfg, $dest)
        || file_exists($dest) || is_link($dest)
        || file_exists($dest . '.manifest.json') || is_link($dest . '.manifest.json')) {
        $out['note'] = 'tujuan backup journal wajib path absolut baru di luar webroot parent aman, tidak menimpa backup lama — BLOCK (audit89)';
        $out['authority_decision'] = 'BLOCK_JOURNAL_BACKUP'; return $out;
    }
    [$lockFh, $waitMs, $lockErr] = paylist_release_authority_lock($cfg);
    if ($lockFh === null) {
        $out['note'] = $lockErr; $out['authority_decision'] = 'BLOCK_LOCK_BUSY';
        $out['authority_lock_wait_ms'] = $waitMs; return $out;
    }
    try {
        [$cfg2] = paylist_release_authority_config(['allow_disabled' => true]);
        if ($cfg2 === null || $cfg2['_digest'] !== $cfg['_digest']) {
            $out['note'] = 'config berubah di bawah lock — backup BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_CONFIG_CHANGED'; return $out;
        }
        $cfg = $cfg2;
        [$records, $rerr] = paylist_release_authority_audit_read($cfg);
        if ($rerr !== null) {
            $out['note'] = $rerr; $out['authority_decision'] = 'BLOCK_JOURNAL'; return $out;
        }
        $bytes = @file_get_contents((string)$cfg['audit_log_path']);
        if (!is_string($bytes) || $bytes === '') {
            $out['note'] = 'journal tidak terbaca untuk backup — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL'; return $out;
        }
        $tail = $records[count($records) - 1];
        $fh = @fopen($dest, 'xb');
        if ($fh === false) {
            $out['note'] = 'backup journal gagal dibuat eksklusif — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_BACKUP'; return $out;
        }
        $wok = false;
        try {
            $off = 0;
            while ($off < strlen($bytes)) {
                $w = fwrite($fh, substr($bytes, $off));
                if ($w === false || $w === 0) throw new RuntimeException('fwrite');
                $off += $w;
            }
            if (!fflush($fh) || !fsync($fh)) throw new RuntimeException('fsync');
            $wok = true;
        } catch (Throwable $e) { $wok = false; }
        finally { fclose($fh); }
        if (!$wok || !@chgrp($dest, (int)$cfg['trusted_group_gid'])
            || !@chmod($dest, 0660)
            || !paylist_release_authority_fsync_dir(dirname($dest))) {
            @unlink($dest);
            $out['note'] = 'tulis/fsync/mode backup journal gagal, salinan parsial dihapus — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_BACKUP'; return $out;
        }
        [$brec, $berr] = paylist_release_journal_read_candidate($cfg, $dest);
        if ($berr !== null || count($brec) !== count($records)
            || (string)$brec[count($brec) - 1]['record_sha256'] !== (string)$tail['record_sha256']) {
            @unlink($dest);
            $out['note'] = 'verifikasi ulang backup journal gagal, salinan dihapus — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_BACKUP'; return $out;
        }
        $manifest = ['kind' => 'journal_backup_manifest', 'version' => 1,
            'authority_id' => (string)$cfg['authority_id'],
            'executor_billing' => (string)$cfg['executor_billing'],
            'genesis_sha256' => (string)$cfg['journal_identity']['genesis_sha256'],
            'seq' => (int)$tail['seq'], 'head_sha256' => (string)$tail['record_sha256'],
            'records' => count($records), 'bytes' => strlen($bytes),
            'file_sha256' => hash('sha256', $bytes),
            'source_device' => (int)$cfg['journal_identity']['device'],
            'source_inode' => (int)$cfg['journal_identity']['inode'],
            'actor' => trim((string)$actor), 'created_at' => date('Y-m-d H:i:s')];
        $mj = json_encode($manifest, JSON_UNESCAPED_SLASHES);
        $mfh = $mj === false ? false : @fopen($dest . '.manifest.json', 'xb');
        $mok = false;
        if ($mfh !== false) {
            try {
                $mok = fwrite($mfh, $mj . "\n") === strlen($mj) + 1
                    && fflush($mfh) && fsync($mfh);
            } catch (Throwable $e) { $mok = false; }
            fclose($mfh);
        }
        if (!$mok || !@chgrp($dest . '.manifest.json', (int)$cfg['trusted_group_gid'])
            || !@chmod($dest . '.manifest.json', 0660)
            || !paylist_release_authority_fsync_dir(dirname($dest))) {
            @unlink($dest); @unlink($dest . '.manifest.json');
            $out['note'] = 'manifest backup journal gagal, backup dihapus — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_BACKUP'; return $out;
        }
        $out['ok'] = true;
        $out['backup_path'] = $dest;
        $out['manifest'] = $manifest;
        $out['note'] = 'backup journal terverifikasi rantai+head di bawah lock; restore wajib release_enabled=false + re-pin + reconcile (audit89)';
        return $out;
    } finally { paylist_release_authority_unlock($lockFh); }
}
// Restore journal: HANYA CLI operator, release_enabled=false,
// di bawah lock yang sama (tidak ada old/new bersamaan di
// audit path). Kandidat diverifikasi rantai/genesis/manifest
// + divergensi DB + tidak stale terhadap journal aktif yang
// masih valid SEBELUM swap; stale = BLOCK tanpa menyentuh
// journal aktif. Swap temp->audit, aktif lama dikarantina.
// Sesudah swap config pin inode lama: release tetap BLOCK
// sampai owner re-pin identitas baru + reconcile lulus.
function paylist_release_authority_journal_restore($actor, $src) {
    $out = ['ok' => false, 'applied' => false, 'note' => ''];
    [$cfg, $err] = paylist_release_authority_config(
        ['allow_disabled' => true, 'allow_journal_unpinned' => true]);
    if ($cfg === null) { $out['note'] = $err; $out['authority_decision'] = 'BLOCK_DISABLED'; return $out; }
    if (!empty($cfg['_release_enabled'])) {
        $out['note'] = 'restore journal hanya release_enabled=false (hentikan release dulu) — BLOCK, journal aktif tidak disentuh (audit89)';
        $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
    }
    [$okA, $errA, $decA] = paylist_release_journal_actor_ok($cfg, $actor, true);
    if (!$okA) { $out['note'] = $errA; $out['authority_decision'] = $decA; return $out; }
    $src = trim((string)$src);
    if (!paylist_release_journal_dest_ok($cfg, $src)) {
        $out['note'] = 'sumber restore wajib path absolut di luar webroot parent aman bukan config/lock/audit path — BLOCK (audit89)';
        $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
    }
    [$lockFh, $waitMs, $lockErr] = paylist_release_authority_lock($cfg);
    if ($lockFh === null) {
        $out['note'] = $lockErr; $out['authority_decision'] = 'BLOCK_LOCK_BUSY';
        $out['authority_lock_wait_ms'] = $waitMs; return $out;
    }
    try {
        [$cfg2] = paylist_release_authority_config(
            ['allow_disabled' => true, 'allow_journal_unpinned' => true]);
        if ($cfg2 === null || $cfg2['_digest'] !== $cfg['_digest']
            || !empty($cfg2['_release_enabled'])) {
            $out['note'] = 'config berubah/release aktif di bawah lock — restore BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_CONFIG_CHANGED'; return $out;
        }
        $cfg = $cfg2;
        [$records, $rerr] = paylist_release_journal_read_candidate($cfg, $src);
        if ($rerr !== null) {
            $out['note'] = $rerr; $out['authority_decision'] = 'BLOCK_JOURNAL'; return $out;
        }
        $tail = $records[count($records) - 1];
        $bytes = @file_get_contents($src);
        $manRaw = @file_get_contents($src . '.manifest.json');
        $man = is_string($manRaw) ? json_decode(trim($manRaw), true) : null;
        if (!is_string($bytes) || !is_array($man)
            || ($man['kind'] ?? '') !== 'journal_backup_manifest'
            || (string)($man['authority_id'] ?? '') !== (string)$cfg['authority_id']
            || (string)($man['genesis_sha256'] ?? '') !== (string)$cfg['journal_identity']['genesis_sha256']
            || (int)($man['seq'] ?? -1) !== (int)$tail['seq']
            || (string)($man['head_sha256'] ?? '') !== (string)$tail['record_sha256']
            || (int)($man['records'] ?? -1) !== count($records)
            || (int)($man['bytes'] ?? -1) !== strlen($bytes)
            || (string)($man['file_sha256'] ?? '') !== hash('sha256', $bytes)) {
            $out['note'] = 'manifest backup journal absen/tidak persis kandidat (head/seq/hash) — restore BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }
        // Stale terhadap journal aktif valid: kandidat wajib
        // memuat head aktif persis pada seq-nya (prefix yang
        // lebih pendek / cabang lain = stale/divergen).
        $auditPath = (string)$cfg['audit_log_path'];
        $currentExists = file_exists($auditPath) || is_link($auditPath);
        if ($currentExists && !is_link($auditPath) && is_file($auditPath)
            && filesize($auditPath) > 0) {
            [$curRec, $curErr] = paylist_release_journal_read_candidate($cfg, $auditPath);
            if ($curErr === null) {
                $curTail = $curRec[count($curRec) - 1];
                $idx = (int)$curTail['seq'];
                if ($idx >= count($records)
                    || (string)$records[$idx]['record_sha256'] !== (string)$curTail['record_sha256']) {
                    $out['note'] = 'backup journal stale/divergen terhadap journal aktif seq '
                        . $idx . ' (kandidat seq ' . (int)$tail['seq']
                        . ') — restore ditolak, journal aktif tidak disentuh, nol kredit baru (audit89)';
                    $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
                }
            }
        }
        [$divDec, $divNote] = paylist_release_authority_journal_db_divergence_records($cfg, $records);
        if ($divDec !== null) {
            $out['note'] = $divNote . ' — restore backup stale/divergen ditolak sebelum swap, journal aktif tidak disentuh (audit89)';
            $out['authority_decision'] = $divDec; return $out;
        }
        $tmp = $auditPath . '.restore-tmp-' . getmypid();
        if (file_exists($tmp) || is_link($tmp)) {
            $out['note'] = 'temp restore sudah ada — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }
        $fh = @fopen($tmp, 'xb');
        if ($fh === false) {
            $out['note'] = 'temp restore gagal dibuat — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }
        $wok = false;
        try {
            $off = 0;
            while ($off < strlen($bytes)) {
                $w = fwrite($fh, substr($bytes, $off));
                if ($w === false || $w === 0) throw new RuntimeException('fwrite');
                $off += $w;
            }
            if (!fflush($fh) || !fsync($fh)) throw new RuntimeException('fsync');
            $wok = true;
        } catch (Throwable $e) { $wok = false; }
        finally { fclose($fh); }
        if (!$wok || !@chgrp($tmp, (int)$cfg['trusted_group_gid']) || !@chmod($tmp, 0660)) {
            @unlink($tmp);
            $out['note'] = 'tulis temp restore gagal — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }
        [$trec, $terr] = paylist_release_journal_read_candidate($cfg, $tmp);
        if ($terr !== null || count($trec) !== count($records)) {
            @unlink($tmp);
            $out['note'] = 'verifikasi temp restore gagal — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }
        $quarantine = null;
        if ($currentExists) {
            $quarantine = $auditPath . '.quarantine-' . date('YmdHis') . '-' . getmypid();
            if (file_exists($quarantine) || is_link($quarantine)
                || !@rename($auditPath, $quarantine)) {
                @unlink($tmp);
                $out['note'] = 'karantina journal lama gagal — restore BLOCK, tidak ada old/new bersamaan di audit path (audit89)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
            }
        }
        if (!@rename($tmp, $auditPath)
            || !paylist_release_authority_fsync_dir(dirname($auditPath))) {
            if ($quarantine !== null && !file_exists($auditPath)) @rename($quarantine, $auditPath);
            @unlink($tmp);
            paylist_release_authority_fsync_dir(dirname($auditPath));
            $out['note'] = 'swap restore gagal, journal lama dipulihkan bila ada — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }
        $st = stat($auditPath);
        $out['ok'] = true;
        $out['journal_identity'] = ['device' => (int)$st['dev'], 'inode' => (int)$st['ino'],
            'genesis_sha256' => (string)$cfg['journal_identity']['genesis_sha256']];
        $out['seq'] = (int)$tail['seq'];
        $out['head_sha256'] = (string)$tail['record_sha256'];
        $out['quarantine_path'] = $quarantine;
        $out['note'] = 'journal ter-restore satu berkas di audit path; release tetap BLOCK sampai owner re-pin journal_identity ini + journal-reconcile lulus + release_enabled=true (audit89)';
        return $out;
    } finally { paylist_release_authority_unlock($lockFh); }
}
// Reconcile sesudah re-pin (boleh release_enabled=false):
// rantai + identitas terpin + divergensi journal-DB di
// bawah lock. Lulus = syarat enable, bukan enable itu sendiri.
function paylist_release_authority_journal_reconcile($actor) {
    $out = ['ok' => false, 'applied' => false, 'note' => ''];
    [$cfg, $err] = paylist_release_authority_config(['allow_disabled' => true]);
    if ($cfg === null) { $out['note'] = $err; $out['authority_decision'] = 'BLOCK_DISABLED'; return $out; }
    [$okA, $errA, $decA] = paylist_release_journal_actor_ok($cfg, $actor, false);
    if (!$okA) { $out['note'] = $errA; $out['authority_decision'] = $decA; return $out; }
    [$lockFh, $waitMs, $lockErr] = paylist_release_authority_lock($cfg);
    if ($lockFh === null) {
        $out['note'] = $lockErr; $out['authority_decision'] = 'BLOCK_LOCK_BUSY';
        $out['authority_lock_wait_ms'] = $waitMs; return $out;
    }
    try {
        [$cfg2] = paylist_release_authority_config(['allow_disabled' => true]);
        if ($cfg2 === null || $cfg2['_digest'] !== $cfg['_digest']) {
            $out['note'] = 'config berubah di bawah lock — reconcile BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_CONFIG_CHANGED'; return $out;
        }
        $cfg = $cfg2;
        [$records, $rerr] = paylist_release_authority_audit_read($cfg);
        if ($rerr !== null) {
            $out['note'] = $rerr; $out['authority_decision'] = 'BLOCK_JOURNAL'; return $out;
        }
        [$divDec, $divNote] = paylist_release_authority_journal_db_divergence_records($cfg, $records);
        if ($divDec !== null) {
            $out['note'] = $divNote; $out['authority_decision'] = $divDec; return $out;
        }
        $tail = $records[count($records) - 1];
        $out['ok'] = true;
        $out['seq'] = (int)$tail['seq'];
        $out['head_sha256'] = (string)$tail['record_sha256'];
        $out['release_enabled'] = !empty($cfg['_release_enabled']);
        $out['note'] = 'journal rantai+identitas terpin+divergensi DB lulus reconcile; enable hanya keputusan owner terpisah (audit89)';
        return $out;
    } finally { paylist_release_authority_unlock($lockFh); }
}
'''
    rep(p,"// Provisi genesis journal (owner, release_enabled=false):",
        helper + "// Provisi genesis journal (owner, release_enabled=false):")
    # init CLI-only + blank genesis guard
    rep(p,"""    if (php_sapi_name() === 'cli') {
        $uids = $cfg['cli_actor_uids'][$actor] ?? [];
        if (!is_array($uids) || !in_array(paylist_release_authority_euid(), $uids, true)) {
            $out['note'] = 'uid CLI operator init journal tidak di allowlist — ditolak (audit87)';
            return $out;
        }
    }""",
        """    if (php_sapi_name() !== 'cli') {
        $out['note'] = 'init journal hanya CLI host eksekutor — web SAPI BLOCK_CLI_ONLY (audit89)';
        $out['authority_decision'] = 'BLOCK_CLI_ONLY';
        return $out;
    }
    $uids = $cfg['cli_actor_uids'][$actor] ?? [];
    if (!is_array($uids) || !in_array(paylist_release_authority_euid(), $uids, true)) {
        $out['note'] = 'uid CLI operator init journal tidak di allowlist — ditolak (audit87)';
        return $out;
    }
    // Audit89 no blank genesis: authority yang genesis-nya
    // sudah terpin established tidak pernah di-init ulang
    // dari berkas kosong/absen; jalurnya restore backup
    // terverifikasi + re-pin + reconcile.
    $pinnedGenesis = trim((string)($cfg['journal_identity']['genesis_sha256'] ?? ''));
    if (preg_match('/^[0-9a-f]{64}$/', $pinnedGenesis) === 1
        && $pinnedGenesis !== str_repeat('0', 64)) {
        $out['note'] = 'genesis authority sudah established terpin — init blank ditolak; restore backup journal + re-pin + reconcile wajib (audit89)';
        $out['authority_decision'] = 'BLOCK_JOURNAL';
        return $out;
    }""")
    # divergence records refactor
    rep(p,"""function paylist_release_authority_journal_db_divergence(array $cfg) {
    [$records, $err] = paylist_release_authority_audit_read($cfg);
    if ($err !== null) return ['BLOCK_JOURNAL', $err];""",
        """function paylist_release_authority_journal_db_divergence(array $cfg) {
    [$records, $err] = paylist_release_authority_audit_read($cfg);
    if ($err !== null) return ['BLOCK_JOURNAL', $err];
    return paylist_release_authority_journal_db_divergence_records($cfg, $records);
}
function paylist_release_authority_journal_db_divergence_records(array $cfg, array $records) {""")
    # propagate decision callers: run x2 identical pattern? contexts differ
    s=p.read_text()
    old="""    [$actorOk, $actorErr] = paylist_release_authority_actor_ok($cfg, $actor);
    if (!$actorOk) {
        return paylist_release_authority_fail($ctx, 'BLOCK_ACTOR', $actorErr);
    }
    [$lockFh, $waitMs, $lockErr] = paylist_release_authority_lock($cfg);"""
    assert s.count(old)==1, s.count(old)
    s=s.replace(old,"""    [$actorOk, $actorErr, $actorDec] = paylist_release_authority_actor_ok($cfg, $actor);
    if (!$actorOk) {
        return paylist_release_authority_fail($ctx, $actorDec ?? 'BLOCK_ACTOR', $actorErr);
    }
    [$lockFh, $waitMs, $lockErr] = paylist_release_authority_lock($cfg);""")
    old2="""        [$actorOk, $actorErr] = paylist_release_authority_actor_ok($cfg, $actor);
        if (!$actorOk) {
            return paylist_release_authority_fail($ctx, 'BLOCK_ACTOR', $actorErr);
        }"""
    assert s.count(old2)==1
    s=s.replace(old2,"""        [$actorOk, $actorErr, $actorDec] = paylist_release_authority_actor_ok($cfg, $actor);
        if (!$actorOk) {
            return paylist_release_authority_fail($ctx, $actorDec ?? 'BLOCK_ACTOR', $actorErr);
        }""")
    old3="""    [$actorOk, $actorErr] = paylist_release_authority_actor_ok($cfg, $actor);
    if (!$actorOk) {
        return ['decision' => 'BLOCK_ACTOR', 'audit_written' => false, 'note' => $actorErr];
    }"""
    assert s.count(old3)==1
    s=s.replace(old3,"""    [$actorOk, $actorErr, $actorDec] = paylist_release_authority_actor_ok($cfg, $actor);
    if (!$actorOk) {
        return ['decision' => $actorDec ?? 'BLOCK_ACTOR', 'audit_written' => false, 'note' => $actorErr];
    }""")
    old4="""    [$actorOk, $actorErr] = paylist_release_authority_actor_ok($cfg, $actor);
    if (!$actorOk) { $out['note'] = $actorErr; return $out; }"""
    assert s.count(old4)==1, s.count(old4)
    s=s.replace(old4,"""    [$actorOk, $actorErr, $actorDec] = paylist_release_authority_actor_ok($cfg, $actor);
    if (!$actorOk) { $out['note'] = $actorErr; $out['authority_decision'] = $actorDec ?? 'BLOCK_ACTOR'; return $out; }""")
    p.write_text(s); print("OK decisions",rel)

# containment_release both: journal modes
for rel in ["bayarQR/containment_release.php","paylist/containment_release.php"]:
    p=BASE/rel
    rep(p,"'init-journal', 'journal-identity'));",
        "'init-journal', 'journal-identity', 'journal-backup:', 'journal-restore:', 'journal-reconcile'));")
    rep(p,"""if (isset($opts['init-journal'])) {""",
        """if (isset($opts['journal-backup'])) {
    $res = paylist_release_authority_journal_backup(
        (string)($opts['actor'] ?? ''), (string)$opts['journal-backup']);
} elseif (isset($opts['journal-restore'])) {
    $res = paylist_release_authority_journal_restore(
        (string)($opts['actor'] ?? ''), (string)$opts['journal-restore']);
} elseif (isset($opts['journal-reconcile'])) {
    $res = paylist_release_authority_journal_reconcile((string)($opts['actor'] ?? ''));
} elseif (isset($opts['init-journal'])) {""")

# web rematch endpoints CLI-only after role check
p=BASE/"bayarQR/qris_rematch.php"
rep(p,"""require_once __DIR__ . '/first_delivery_guard.php'; // Audit88""",
    """// Audit89 CLI-only (keputusan owner): semua aksi release/
// rematch web diblok walau sesi admin+CSRF+role lulus;
// notify.php karantina tetap jalan, pelepasan hanya CLI
// containment_release host eksekutor.
http_response_code(403);
echo json_encode(['ok' => false, 'applied' => false, 'error' => 'cli_only',
    'authority_decision' => 'BLOCK_CLI_ONLY',
    'message' => 'release/rematch web disabled CLI-only; event tetap karantina, gunakan CLI host eksekutor (audit89)']);
exit;
require_once __DIR__ . '/first_delivery_guard.php'; // Audit88""")
p=BASE/"paylist/paylist_rematch.php"
rep(p,"""require_once __DIR__ . '/first_delivery_guard.php';""",
    """// Audit89 CLI-only (keputusan owner): semua aksi release/
// rematch web diblok walau sesi admin+CSRF+role lulus;
// notify karantina tetap jalan, pelepasan hanya CLI
// containment_release host eksekutor.
http_response_code(403);
echo json_encode(['ok' => false, 'applied' => false, 'error' => 'cli_only',
    'authority_decision' => 'BLOCK_CLI_ONLY',
    'message' => 'release/rematch web disabled CLI-only; event tetap karantina, gunakan CLI host eksekutor (audit89)']);
exit;
require_once __DIR__ . '/first_delivery_guard.php';""")
print("PATCH DONE")
