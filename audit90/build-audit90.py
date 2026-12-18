#!/usr/bin/env python3
"""Audit90-A build: transformasi terassert tree audit89 final ->
audit90 final (staging saja, produksi tidak disentuh).
Menjawab re-audit audit89 poin 1 (CLI-only level OS) + poin 2
(journal scan tuntas + restore freshness/head-hash).
Basis: ../audit89-work/final (authority sha256 2b76bac6...).
"""
import hashlib
import pathlib
import sys

HERE = pathlib.Path(__file__).resolve().parent
BASE = HERE.parent / "audit89-work" / "final"


def rep(src, old, new, n=1, label=""):
    c = src.count(old)
    assert c == n, f"rep {label}: count={c} != {n}\n---\n{old[:300]}"
    return src.replace(old, new)


def build_authority(src):
    # 1. Header audit90
    src = rep(src, "<?php\n", """<?php
// Audit90-A staging: (1) CLI-only level OS — web_identity
// uid/gid terpin config wajib disjoint dari operator/backup/
// trusted owner/grup authority, semua uid/gid non-root,
// parent journal/lock/backup strict tanpa bit other (web di
// luar grup authority tidak bisa melintasi/membaca config/
// journal/lock/anchor), sumber otoritas tidak writable web,
// --list/--journal-identity hanya uid operator/backup.
// (2) Journal: scan divergensi tuntas berpaginasi keyset
// (tanpa LIMIT 500 tanpa ORDER BY), marker korup/tak terparse
// = BLOCK (bukan skip diam), korespondensi reservasi/tuple
// penuh (bukan hash presence), anchor head/seq di luar
// journal (tail-loss journal-only terdeteksi; restore tanpa
// journal aktif valid wajib kandidat persis anchor, selain
// itu BLOCK freshness), manifest restore tervalidasi aman,
// temp+post-swap head/hash diverifikasi terhadap snapshot
// kandidat yang sama, bukti swap gagal dipreservasi.
""", label="header")

    # 2. parent_ok strict mode
    src = rep(src, """function paylist_release_authority_parent_ok($path, $trustedUid, $trustedGid = null) {""",
"""function paylist_release_authority_parent_ok($path, $trustedUid, $trustedGid = null, $strictAuthority = false) {""",
label="parent-sig")
    src = rep(src, """    if (($st['mode'] & 0022) !== 0) return false;
    // Aktor uid berbeda wajib bisa melintasi parent: grup
    // authority terpin dengan bit group-x, atau other-x.
    if ($trustedGid !== null
        && !((int)$st['gid'] === (int)$trustedGid && ($st['mode'] & 0010) !== 0)
        && ($st['mode'] & 0001) === 0) return false;""",
"""    if ($strictAuthority) {
        // Grup authority boleh write (operator+backup dua uid
        // menulis anchor/backup di direktori yang sama);
        // world-write tetap dilarang, bit other nol di bawah.
        if (($st['mode'] & 0002) !== 0) return false;
    } elseif (($st['mode'] & 0022) !== 0) return false;
    if ($strictAuthority) {
        // Audit90: parent journal/lock/backup/anchor wajib
        // grup authority persis, group-x, NOL bit other —
        // uid web di luar grup tidak bisa melintasi sama
        // sekali (bukan hanya berkasnya yang tertutup).
        if ($trustedGid === null || (int)$st['gid'] !== (int)$trustedGid
            || ($st['mode'] & 0070) !== 0070
            || ($st['mode'] & 0007) !== 0) return false;
    } elseif ($trustedGid !== null
        && !((int)$st['gid'] === (int)$trustedGid && ($st['mode'] & 0010) !== 0)
        && ($st['mode'] & 0001) === 0) return false;""",
label="parent-strict")

    # 3. trusted uid/gid non-root
    src = rep(src, """    $trustedUid = $cfg['trusted_owner_uid'] ?? null;
    if (!is_int($trustedUid) || $trustedUid < 0) {
        return [null, 'trusted_owner_uid config wajib integer >=0 — release disabled fail-closed (audit86)'];
    }
    $trustedGid = $cfg['trusted_group_gid'] ?? null;
    if (!is_int($trustedGid) || $trustedGid < 0) {
        return [null, 'trusted_group_gid config wajib integer >=0 (grup authority operator+backup) — release disabled fail-closed (audit87)'];
    }""",
"""    $trustedUid = $cfg['trusted_owner_uid'] ?? null;
    if (!is_int($trustedUid) || $trustedUid <= 0) {
        return [null, 'trusted_owner_uid config wajib integer >0 non-root (operator least-privilege) — release disabled fail-closed (audit90)'];
    }
    $trustedGid = $cfg['trusted_group_gid'] ?? null;
    if (!is_int($trustedGid) || $trustedGid <= 0) {
        return [null, 'trusted_group_gid config wajib integer >0 (grup authority operator+backup, bukan grup web/root) — release disabled fail-closed (audit90)'];
    }""",
label="trusted-nonroot")

    # 4. lock/audit parent strict di config()
    src = rep(src, """        if ($k === 'audit_log_path' && $allowJournalUnpinned) {
            if (!paylist_release_authority_parent_ok($p, $trustedUid, $trustedGid)) {
                return [null, 'audit_log_path parent tidak aman/luar webroot — BLOCK restore (audit89)'];
            }
            continue;
        }
        if (!paylist_release_authority_parent_ok($p, $trustedUid, $trustedGid)""",
"""        if ($k === 'audit_log_path' && $allowJournalUnpinned) {
            if (!paylist_release_authority_parent_ok($p, $trustedUid, $trustedGid, true)) {
                return [null, 'audit_log_path parent tidak aman/luar webroot/strict grup authority tanpa bit other — BLOCK restore (audit90)'];
            }
            continue;
        }
        if (!paylist_release_authority_parent_ok($p, $trustedUid, $trustedGid, true)""",
label="config-parent-strict")

    # 5. cli uids non-root + web_identity disjoint + sumber tidak writable web
    src = rep(src, """        foreach ($uids as $u) {
            if (!is_int($u) || $u < 0) {
                return [null, 'cli_actor_uids config wajib integer >=0 — release disabled fail-closed (audit86)'];
            }
        }""",
"""        foreach ($uids as $u) {
            if (!is_int($u) || $u <= 0) {
                return [null, 'cli_actor_uids config wajib integer >0 non-root (operator/backup least-privilege, bukan root) — release disabled fail-closed (audit90)'];
            }
        }""",
label="cli-uid-nonroot")
    src = rep(src, """    if (count(array_intersect($uidMap[$operator], $uidMap[$backup])) > 0) {
        return [null, 'cli_actor_uids operator dan backup wajib disjoint (uid berbeda per aktor) — release disabled fail-closed (audit87)'];
    }""",
"""    if (count(array_intersect($uidMap[$operator], $uidMap[$backup])) > 0) {
        return [null, 'cli_actor_uids operator dan backup wajib disjoint (uid berbeda per aktor) — release disabled fail-closed (audit87)'];
    }
    // Audit90 poin 1: identitas web terpin wajib disjoint
    // total dari otoritas. Tanpa pin ini config tidak bisa
    // membuktikan web SAPI bukan operator (audit89: web
    // uid1000 = uid CLI Izzudin + grup authority).
    $webIdent = $cfg['web_identity'] ?? null;
    if (!is_array($webIdent)
        || !is_int($webIdent['uid'] ?? null) || (int)$webIdent['uid'] <= 0
        || !is_int($webIdent['gid'] ?? null) || (int)$webIdent['gid'] <= 0) {
        return [null, 'web_identity {uid,gid} config wajib integer >0 terpin (uid/gid proses web aktual) — release disabled fail-closed (audit90)'];
    }
    $webUid = (int)$webIdent['uid']; $webGid = (int)$webIdent['gid'];
    if ($webUid === $trustedUid || $webGid === $trustedGid
        || in_array($webUid, $uidMap[$operator], true)
        || in_array($webUid, $uidMap[$backup], true)) {
        return [null, 'web_identity wajib disjoint dari trusted_owner_uid, trusted_group_gid, dan cli_actor_uids operator/backup (web bukan operator, di luar grup authority) — release disabled fail-closed (audit90)'];
    }
    // Sumber otoritas tidak boleh writable uid/gid web:
    // owner tepercaya/root, tanpa group/world-write, bukan
    // milik web, grup web tanpa bit write.
    foreach ([__FILE__, __DIR__ . '/containment_release.php'] as $srcFile) {
        if (!is_file($srcFile) || is_link($srcFile)) {
            return [null, 'sumber otoritas release hilang/symlink — release disabled fail-closed (audit90)'];
        }
        $sst = @stat($srcFile);
        if ($sst === false || ($sst['mode'] & 0022) !== 0
            || (int)$sst['uid'] === $webUid
            || ((int)$sst['gid'] === $webGid && ($sst['mode'] & 0020) !== 0)
            || !in_array((int)$sst['uid'], [0, $trustedUid, paylist_release_authority_euid()], true)) {
            return [null, 'sumber otoritas release writable web/owner tidak tepercaya — release disabled fail-closed (audit90)'];
        }
    }
    $cfg['_web_uid'] = $webUid; $cfg['_web_gid'] = $webGid;""",
label="web-identity")

    # 6. actor_ok: uid web eksplisit ditolak
    src = rep(src, """    if (php_sapi_name() === 'cli') {
        $uid = paylist_release_authority_euid();
        $allowed = $cfg['cli_actor_uids'][$actor] ?? [];""",
"""    if (php_sapi_name() === 'cli') {
        $uid = paylist_release_authority_euid();
        if ($uid === (int)($cfg['_web_uid'] ?? -1)) {
            return [false, 'uid CLI adalah uid web terpin — direct CLI release dari identitas web ditolak nol kredit (audit90)', 'BLOCK_ACTOR'];
        }
        $allowed = $cfg['cli_actor_uids'][$actor] ?? [];""",
label="actor-web-uid")
    # journal actor_ok uid web
    src = rep(src, """    $uid = paylist_release_authority_euid();
    $allowed = $cfg['cli_actor_uids'][$actor] ?? [];
    if ($uid < 0 || !in_array($uid, $allowed, true)) {
        return [false, 'uid CLI aktor journal tidak di allowlist — BLOCK (audit89)', 'BLOCK_ACTOR'];
    }""",
"""    $uid = paylist_release_authority_euid();
    if ($uid === (int)($cfg['_web_uid'] ?? -1)) {
        return [false, 'uid CLI adalah uid web terpin — operasi journal dari identitas web ditolak (audit90)', 'BLOCK_ACTOR'];
    }
    $allowed = $cfg['cli_actor_uids'][$actor] ?? [];
    if ($uid < 0 || !in_array($uid, $allowed, true)) {
        return [false, 'uid CLI aktor journal tidak di allowlist — BLOCK (audit89)', 'BLOCK_ACTOR'];
    }""",
label="journal-actor-web-uid")

    # 7. dest_ok parent strict (backup/restore di direktori authority saja)
    src = rep(src, """    if ($path === '' || $path[0] !== '/'
        || !paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'])) {
        return false;
    }""",
"""    if ($path === '' || $path[0] !== '/'
        || !paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'], true)) {
        return false;
    }""",
label="dest-strict")
    # CA otoritas di direktori authority strict (0770 grup
    # authority, nol other): parent generic menolak
    # group-write yang memang dibutuhkan operator+backup.
    src = rep(src, "if (!paylist_release_authority_parent_ok($path, $trustedUid, $trustedGid)) return false;\n    if (!function_exists('openssl_x509_parse')) return false;",
"if (!paylist_release_authority_parent_ok($path, $trustedUid, $trustedGid, true)) return false;\n    if (!function_exists('openssl_x509_parse')) return false;",
label="ca-parent-strict")
    return src


ANCHOR_PHP = r'''
// Audit90: anchor head/seq journal DI LUAR berkas journal
// (audit_log_path . '.head-anchor.json', direktori authority
// strict 0660 grup authority). Diperbarui atomik tiap append
// durabel. Tail-loss journal-only (reservasi/keputusan belum
// jadi marker DB) terdeteksi: anchor di depan journal =
// BLOCK. Restore tanpa journal aktif valid wajib kandidat
// persis anchor; anchor hilang = freshness tak terbukti =
// BLOCK eksplisit (bukan blank genesis/stale backup).
function paylist_release_journal_anchor_path(array $cfg) {
    return (string)$cfg['audit_log_path'] . '.head-anchor.json';
}
function paylist_release_journal_anchor_read(array $cfg) {
    // [anchor|null, errorNote|null, missingBool]
    $path = paylist_release_journal_anchor_path($cfg);
    if (!file_exists($path) && !is_link($path)) {
        return [null, 'anchor head journal hilang — freshness journal tidak terbukti independen, BLOCK (audit90)', true];
    }
    if (is_link($path) || !is_file($path)
        || !paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'], true)
        || !paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {
        return [null, 'anchor head journal ownership/mode/symlink/parent tidak aman — BLOCK (audit90)', false];
    }
    $size = @filesize($path);
    $raw = ($size !== false && $size >= 2 && $size <= 65536)
        ? @file_get_contents($path) : false;
    $a = is_string($raw) ? json_decode(trim($raw), true) : null;
    if (!is_array($a) || ($a['kind'] ?? '') !== 'journal_head_anchor'
        || ($a['version'] ?? null) !== 1
        || (string)($a['authority_id'] ?? '') !== (string)$cfg['authority_id']
        || (string)($a['genesis_sha256'] ?? '') !== (string)$cfg['journal_identity']['genesis_sha256']
        || !is_int($a['seq'] ?? null) || (int)$a['seq'] < 0
        || !is_int($a['records'] ?? null) || (int)$a['records'] !== (int)$a['seq'] + 1
        || preg_match('/^[0-9a-f]{64}$/', (string)($a['head_sha256'] ?? '')) !== 1) {
        return [null, 'anchor head journal korup/tidak persis authority/genesis — BLOCK fail-closed (audit90)', false];
    }
    return [$a, null, false];
}
function paylist_release_journal_anchor_write(array $cfg, array $records) {
    if (!function_exists('fsync') || count($records) === 0) return false;
    $tail = $records[count($records) - 1];
    $anchor = ['kind' => 'journal_head_anchor', 'version' => 1,
        'authority_id' => (string)$cfg['authority_id'],
        'genesis_sha256' => (string)$cfg['journal_identity']['genesis_sha256'],
        'seq' => (int)$tail['seq'],
        'head_sha256' => (string)$tail['record_sha256'],
        'records' => count($records),
        'updated_at' => date('Y-m-d H:i:s')];
    $json = json_encode($anchor, JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;
    $path = paylist_release_journal_anchor_path($cfg);
    $tmp = $path . '.tmp-' . getmypid();
    if (file_exists($tmp) || is_link($tmp)) return false;
    $fh = @fopen($tmp, 'xb');
    if ($fh === false) return false;
    $ok = false;
    try {
        $ok = fwrite($fh, $json . "\n") === strlen($json) + 1
            && fflush($fh) && fsync($fh);
    } catch (Throwable $e) { $ok = false; }
    fclose($fh);
    if (!$ok || !@chgrp($tmp, (int)$cfg['trusted_group_gid'])
        || !@chmod($tmp, 0660)
        || !@rename($tmp, $path)
        || !paylist_release_authority_fsync_dir(dirname($path))) {
        @unlink($tmp);
        return false;
    }
    return true;
}
// [ok, errorNote|null, anchor|null] — anchor di depan /
// cabang lain selalu BLOCK; anchor di belakang hanya bila
// $allowBehind (reconcile eksplisit sesudah divergensi lulus,
// crash antara fsync journal dan tulis anchor).
function paylist_release_journal_anchor_verify(array $cfg, array $records, $allowMissing = false, $allowBehind = false) {
    [$anchor, $err, $missing] = paylist_release_journal_anchor_read($cfg);
    if ($missing) {
        return $allowMissing ? [true, null, null] : [false, $err, null];
    }
    if ($err !== null) return [false, $err, null];
    $tail = $records[count($records) - 1];
    if ((int)$anchor['seq'] > (int)$tail['seq']) {
        return [false, 'anchor head seq ' . (int)$anchor['seq']
            . ' di depan journal seq ' . (int)$tail['seq']
            . ' — tail-loss/rollback journal terdeteksi, BLOCK, nol kredit baru, restore backup persis anchor + re-pin + reconcile wajib (audit90)', $anchor];
    }
    if ((string)$records[(int)$anchor['seq']]['record_sha256'] !== (string)$anchor['head_sha256']) {
        return [false, 'anchor head tidak ada persis pada seq-nya di journal (cabang lain) — BLOCK divergensi journal (audit90)', $anchor];
    }
    if ((int)$anchor['seq'] < (int)$tail['seq'] && !$allowBehind) {
        return [false, 'anchor head seq ' . (int)$anchor['seq']
            . ' tertinggal journal seq ' . (int)$tail['seq']
            . ' (crash sesudah fsync journal sebelum anchor?) — BLOCK sampai journal-reconcile eksplisit lulus divergensi (audit90)', $anchor];
    }
    return [true, null, $anchor];
}
// Parse+verifikasi rantai dari bytes snapshot tunggal
// (kandidat/temp/aktif): baris kosong/terpotong/tanpa
// newline akhir = korup BLOCK, bukan skip.
function paylist_release_journal_parse_records(array $cfg, $bytes) {
    if (!is_string($bytes) || $bytes === '' || substr($bytes, -1) !== "\n") {
        return [null, 'journal kosong/terpotong tanpa newline akhir — BLOCK fail-closed (audit90)'];
    }
    $lines = explode("\n", substr($bytes, 0, -1));
    $records = [];
    foreach ($lines as $line) {
        if (trim($line) === '') {
            return [null, 'baris kosong journal — BLOCK rantai rusak (audit90)'];
        }
        $rec = json_decode(trim($line), true);
        if (!is_array($rec) || !isset($rec['kind'])) {
            return [null, 'baris journal rusak/terpotong — BLOCK fail-closed (audit90)'];
        }
        $records[] = $rec;
    }
    if (count($records) === 0) {
        return [null, 'journal kosong tanpa genesis — BLOCK, blank genesis dilarang (audit90)'];
    }
    $prev = str_repeat('0', 64);
    foreach ($records as $i => $rec) {
        if ((int)($rec['seq'] ?? -1) !== $i
            || (string)($rec['prev_sha256'] ?? '') !== $prev
            || (string)($rec['authority_id'] ?? '') !== (string)$cfg['authority_id']
            || (string)($rec['record_sha256'] ?? '') !== paylist_release_journal_record_hash($rec)) {
            return [null, 'rantai hash journal putus pada seq ' . $i . ' (rollback/edit/truncate) — BLOCK kontinuitas (audit90)'];
        }
        $prev = (string)$rec['record_sha256'];
    }
    $g = $records[0];
    if (($g['kind'] ?? '') !== 'authority_genesis'
        || (string)$g['record_sha256'] !== (string)$cfg['journal_identity']['genesis_sha256']) {
        return [null, 'genesis journal tidak persis pin config — BLOCK, genesis baru/blank dilarang (audit90)'];
    }
    return [$records, null];
}
'''


def build_authority2(src):
    # 8. Anchor helpers sebelum audit_read + audit_read pakai parser+anchor
    src = rep(src, "function paylist_release_authority_audit_read(array $cfg) {",
              ANCHOR_PHP.strip() + "\nfunction paylist_release_authority_audit_read(array $cfg, $anchorMode = 'strict') {",
              label="anchor-helpers")
    # audit_read body: ganti loop baca + verifikasi rantai dengan parser snapshot
    old_read = """    $fh = @fopen($path, 'rb');
    if ($fh === false) return [null, 'journal otoritas tidak terbaca — BLOCK (audit87)'];
    $records = []; $err = null;
    try {
        if (!flock($fh, LOCK_SH)) throw new RuntimeException('flock baca journal gagal');
        while (($line = fgets($fh)) !== false) {
            if (trim($line) === '') { $err = 'baris kosong journal — BLOCK rantai rusak (audit87)'; break; }
            $rec = json_decode(trim($line), true);
            if (!is_array($rec) || !isset($rec['kind'])) {
                $err = 'baris journal rusak/terpotong — BLOCK fail-closed (audit87)';
                break;
            }
            $records[] = $rec;
        }
        flock($fh, LOCK_UN);
    } catch (Throwable $e) {
        $err = 'baca journal gagal — BLOCK fail-closed (audit87)';
    } finally { fclose($fh); }
    if ($err !== null) return [null, $err];
    if (count($records) === 0) {
        return [null, 'journal otoritas kosong tanpa genesis — BLOCK kontinuitas, tidak diinisialisasi ulang diam-diam (audit87)'];
    }
    $prev = str_repeat('0', 64);
    foreach ($records as $i => $rec) {
        if ((int)($rec['seq'] ?? -1) !== $i
            || (string)($rec['prev_sha256'] ?? '') !== $prev
            || (string)($rec['authority_id'] ?? '') !== (string)$cfg['authority_id']
            || (string)($rec['record_sha256'] ?? '') !== paylist_release_journal_record_hash($rec)) {
            return [null, 'rantai hash journal putus pada seq ' . $i . ' (rollback/edit/truncate) — BLOCK kontinuitas (audit87)'];
        }
        $prev = (string)$rec['record_sha256'];
    }
    $genesis = $records[0];
    if (($genesis['kind'] ?? '') !== 'authority_genesis'
        || (string)$genesis['record_sha256'] !== (string)$cfg['journal_identity']['genesis_sha256']) {
        return [null, 'genesis journal tidak persis pin config — BLOCK kontinuitas (audit87)'];
    }
    return [$records, null];"""
    new_read = """    $fh = @fopen($path, 'rb');
    if ($fh === false) return [null, 'journal otoritas tidak terbaca — BLOCK (audit87)'];
    $bytes = false;
    try {
        if (!flock($fh, LOCK_SH)) throw new RuntimeException('flock baca journal gagal');
        $bytes = stream_get_contents($fh);
        flock($fh, LOCK_UN);
    } catch (Throwable $e) { $bytes = false; }
    finally { fclose($fh); }
    if (!is_string($bytes)) {
        return [null, 'baca journal gagal — BLOCK fail-closed (audit87)'];
    }
    [$records, $perr] = paylist_release_journal_parse_records($cfg, $bytes);
    if ($perr !== null) return [null, $perr];
    if ($anchorMode === 'strict') {
        [$aok, $aerr] = paylist_release_journal_anchor_verify($cfg, $records);
        if (!$aok) return [null, $aerr];
    }
    return [$records, null];"""
    src = rep(src, old_read, new_read, label="audit-read-anchor")

    # 9. audit_append: parent strict + anchor sesudah append durabel
    src = rep(src, """    if (!paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'])
        || !paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {
        return false;
    }
    [$records, $err] = paylist_release_authority_audit_read($cfg);""",
"""    if (!paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'], true)
        || !paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {
        return false;
    }
    [$records, $err] = paylist_release_authority_audit_read($cfg);""",
label="append-parent-strict")
    src = rep(src, """    finally {
        if ($locked) flock($fh, LOCK_UN);
        fclose($fh);
    }
    return $ok;
}""",
"""    finally {
        if ($locked) flock($fh, LOCK_UN);
        fclose($fh);
    }
    if (!$ok) return false;
    // Anchor head diperbarui atomik sesudah append durabel;
    // gagal anchor = append dilaporkan gagal fail-closed
    // (record mungkin sudah durabel; retry idempoten dan
    // reconcile eksplisit memulihkan anchor tertinggal).
    $records[] = $record;
    return paylist_release_journal_anchor_write($cfg, $records);
}""",
label="append-anchor")

    # 10. read_candidate: snapshot bytes tunggal + parser bersama, kembalikan bytes
    old_cand_start = src.index("// Audit89: verifikasi berkas journal kandidat")
    old_cand_end = src.index("// Aktor journal CLI:")
    new_cand = """// Audit89/90: verifikasi berkas journal kandidat
// (backup/temp) tanpa pin inode: snapshot bytes tunggal di
// bawah flock, rantai seq/prev/hash + authority + genesis
// persis pin. [records|null, errorNote, bytes|null]
function paylist_release_journal_read_candidate(array $cfg, $path) {
    if (is_link($path) || !is_file($path)) {
        return [null, 'berkas journal kandidat hilang/symlink — BLOCK (audit89)', null];
    }
    if (!paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {
        return [null, 'berkas journal kandidat ownership/mode tidak aman (0660 grup authority) — BLOCK (audit89)', null];
    }
    $fh = @fopen($path, 'rb');
    if ($fh === false) return [null, 'berkas journal kandidat tidak terbaca — BLOCK (audit89)', null];
    $bytes = false;
    try {
        if (!flock($fh, LOCK_SH)) throw new RuntimeException('flock');
        $bytes = stream_get_contents($fh);
        flock($fh, LOCK_UN);
    } catch (Throwable $e) { $bytes = false; }
    finally { fclose($fh); }
    if (!is_string($bytes)) {
        return [null, 'baca journal kandidat gagal — BLOCK (audit89)', null];
    }
    [$records, $perr] = paylist_release_journal_parse_records($cfg, $bytes);
    if ($perr !== null) return [null, $perr, null];
    return [$records, null, $bytes];
}
"""
    src = src[:old_cand_start] + new_cand + src[old_cand_end:]
    return src


MANIFEST_PHP = r'''
// Audit90: manifest backup dibaca aman — berkas reguler
// bukan symlink, 0660 grup authority, parent strict,
// ukuran terbatas, field bertipe persis. [manifest|null, err]
function paylist_release_journal_manifest_read(array $cfg, $path) {
    if (is_link($path) || !is_file($path)
        || !paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'], true)
        || !paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {
        return [null, 'manifest backup journal hilang/symlink/ownership/mode/parent tidak aman — restore BLOCK (audit90)'];
    }
    $size = @filesize($path);
    $raw = ($size !== false && $size >= 2 && $size <= 65536)
        ? @file_get_contents($path) : false;
    $man = is_string($raw) ? json_decode(trim($raw), true) : null;
    $actors = [(string)$cfg['actors']['operator'], (string)$cfg['actors']['backup']];
    if (!is_array($man)
        || ($man['kind'] ?? '') !== 'journal_backup_manifest'
        || ($man['version'] ?? null) !== 1
        || (string)($man['authority_id'] ?? '') !== (string)$cfg['authority_id']
        || (string)($man['executor_billing'] ?? '') !== (string)$cfg['executor_billing']
        || (string)($man['genesis_sha256'] ?? '') !== (string)$cfg['journal_identity']['genesis_sha256']
        || !is_int($man['seq'] ?? null) || (int)$man['seq'] < 0
        || !is_int($man['records'] ?? null) || (int)$man['records'] !== (int)$man['seq'] + 1
        || !is_int($man['bytes'] ?? null) || (int)$man['bytes'] <= 0
        || preg_match('/^[0-9a-f]{64}$/', (string)($man['head_sha256'] ?? '')) !== 1
        || preg_match('/^[0-9a-f]{64}$/', (string)($man['file_sha256'] ?? '')) !== 1
        || !is_int($man['source_device'] ?? null) || (int)$man['source_device'] < 0
        || !is_int($man['source_inode'] ?? null) || (int)$man['source_inode'] <= 0
        || !in_array(trim((string)($man['actor'] ?? '')), $actors, true)
        || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)($man['created_at'] ?? '')) !== 1) {
        return [null, 'manifest backup journal korup/field tidak persis authority/genesis/aktor/tipe — restore BLOCK (audit90)'];
    }
    return [$man, null];
}
'''


def build_authority3(src):
    # 11. Backup: verifikasi salinan head+hash snapshot, output anchor
    src = rep(src, """        [$brec, $berr] = paylist_release_journal_read_candidate($cfg, $dest);
        if ($berr !== null || count($brec) !== count($records)
            || (string)$brec[count($brec) - 1]['record_sha256'] !== (string)$tail['record_sha256']) {""",
"""        [$brec, $berr, $bbytes] = paylist_release_journal_read_candidate($cfg, $dest);
        if ($berr !== null || count($brec) !== count($records)
            || (string)$brec[count($brec) - 1]['record_sha256'] !== (string)$tail['record_sha256']
            || !is_string($bbytes) || !hash_equals(hash('sha256', $bytes), hash('sha256', $bbytes))) {""",
label="backup-verify-hash")
    src = rep(src, """        $out['ok'] = true;
        $out['backup_path'] = $dest;""",
"""        $out['ok'] = true;
        $out['anchor_seq'] = (int)$tail['seq'];
        $out['anchor_head_sha256'] = (string)$tail['record_sha256'];
        $out['backup_path'] = $dest;""",
label="backup-anchor-out")

    # 12. Manifest helper sebelum restore
    src = rep(src, "// Restore journal: HANYA CLI operator,",
              MANIFEST_PHP.strip() + "\n// Restore journal: HANYA CLI operator,",
              label="manifest-helper")

    # 13. Restore: kandidat snapshot + manifest aman
    src = rep(src, """        [$records, $rerr] = paylist_release_journal_read_candidate($cfg, $src);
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
        }""",
"""        [$records, $rerr, $bytes] = paylist_release_journal_read_candidate($cfg, $src);
        if ($rerr !== null || !is_string($bytes)) {
            $out['note'] = $rerr; $out['authority_decision'] = 'BLOCK_JOURNAL'; return $out;
        }
        $tail = $records[count($records) - 1];
        [$man, $manErr] = paylist_release_journal_manifest_read($cfg, $src . '.manifest.json');
        if ($manErr !== null
            || (int)$man['seq'] !== (int)$tail['seq']
            || !hash_equals((string)$man['head_sha256'], (string)$tail['record_sha256'])
            || (int)$man['records'] !== count($records)
            || (int)$man['bytes'] !== strlen($bytes)
            || !hash_equals((string)$man['file_sha256'], hash('sha256', $bytes))) {
            $out['note'] = ($manErr !== null ? $manErr . '; ' : '')
                . 'manifest backup journal tidak persis snapshot kandidat (head/seq/records/bytes/file_sha256) — restore BLOCK, journal aktif tidak disentuh (audit90)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }""",
label="restore-manifest")

    # 14. Restore freshness: aktif valid vs hilang/korup + anchor
    old_stale = """        $auditPath = (string)$cfg['audit_log_path'];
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
        }"""
    new_stale = """        $auditPath = (string)$cfg['audit_log_path'];
        $currentExists = file_exists($auditPath) || is_link($auditPath);
        $curRec = null;
        if ($currentExists && !is_link($auditPath) && is_file($auditPath)
            && filesize($auditPath) > 0) {
            [$curRec, $curErr] = paylist_release_journal_read_candidate($cfg, $auditPath);
            if ($curErr !== null) $curRec = null;
        }
        [$anchor, $anchorErr, $anchorMissing] =
            paylist_release_journal_anchor_read($cfg);
        if ($curRec !== null) {
            // Journal aktif valid: kandidat wajib memuat head
            // aktif persis (prefix lebih pendek/cabang = stale)
            // dan tidak tertinggal anchor.
            $curTail = $curRec[count($curRec) - 1];
            $idx = (int)$curTail['seq'];
            if ($idx >= count($records)
                || (string)$records[$idx]['record_sha256'] !== (string)$curTail['record_sha256']) {
                $out['note'] = 'backup journal stale/divergen terhadap journal aktif seq '
                    . $idx . ' (kandidat seq ' . (int)$tail['seq']
                    . ') — restore ditolak, journal aktif tidak disentuh, nol kredit baru (audit89)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
            }
            if (!$anchorMissing && $anchorErr !== null) {
                $out['note'] = $anchorErr . ' — restore BLOCK, journal aktif tidak disentuh (audit90)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
            }
            if ($anchor !== null
                && ((int)$anchor['seq'] >= count($records)
                    || (string)$records[(int)$anchor['seq']]['record_sha256'] !== (string)$anchor['head_sha256'])) {
                $out['note'] = 'backup journal tertinggal/cabang terhadap anchor head seq '
                    . (int)$anchor['seq'] . ' (kandidat seq ' . (int)$tail['seq']
                    . ') — restore ditolak tail-loss, journal aktif tidak disentuh (audit90)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
            }
        } else {
            // Audit90: journal aktif hilang/korup/kosong.
            // Freshness wajib terbukti independen dari anchor
            // di luar journal: kandidat persis anchor
            // head/seq. Anchor hilang/korup atau kandidat
            // lebih lama (tail-loss journal-only sebelum
            // marker DB) / lebih baru tak terverifikasi =
            // BLOCK eksplisit, bukan stale backup diterima.
            if ($anchorMissing || $anchorErr !== null || $anchor === null) {
                $out['note'] = 'journal aktif hilang/korup dan '
                    . ($anchorErr ?? 'anchor tidak terbukti')
                    . ' — freshness kandidat tidak terbukti independen, restore BLOCK, release tetap disabled, rekonsiliasi owner wajib (audit90)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
            }
            if ((int)$tail['seq'] !== (int)$anchor['seq']
                || !hash_equals((string)$tail['record_sha256'], (string)$anchor['head_sha256'])) {
                $out['note'] = 'backup journal seq ' . (int)$tail['seq']
                    . ' tidak persis anchor head seq ' . (int)$anchor['seq']
                    . ' saat journal aktif hilang/korup — tail-loss/stale tidak dapat dibedakan, restore BLOCK, bukti aktif/anchor dipreservasi (audit90)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
            }
        }"""
    src = rep(src, old_stale, new_stale, label="restore-freshness")

    # 15. Restore divergensi stats
    src = rep(src, """        [$divDec, $divNote] = paylist_release_authority_journal_db_divergence_records($cfg, $records);
        if ($divDec !== null) {
            $out['note'] = $divNote . ' — restore backup stale/divergen ditolak sebelum swap, journal aktif tidak disentuh (audit89)';
            $out['authority_decision'] = $divDec; return $out;
        }""",
"""        [$divDec, $divNote, $divStats] = paylist_release_authority_journal_db_divergence_records($cfg, $records);
        $out['journal_scan'] = $divStats;
        if ($divDec !== null) {
            $out['note'] = $divNote . ' — restore backup stale/divergen ditolak sebelum swap, journal aktif tidak disentuh (audit89)';
            $out['authority_decision'] = $divDec; return $out;
        }""",
label="restore-div-stats")

    # 16. Temp verify head/hash + preservasi bukti gagal
    src = rep(src, """        if (!$wok || !@chgrp($tmp, (int)$cfg['trusted_group_gid']) || !@chmod($tmp, 0660)) {
            @unlink($tmp);
            $out['note'] = 'tulis temp restore gagal — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }
        [$trec, $terr] = paylist_release_journal_read_candidate($cfg, $tmp);
        if ($terr !== null || count($trec) !== count($records)) {
            @unlink($tmp);
            $out['note'] = 'verifikasi temp restore gagal — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }""",
"""        $preserveFailed = function ($tmpPath) use ($auditPath) {
            // Audit90: bukti swap gagal dipreservasi, tidak
            // dihapus diam-diam.
            if (!file_exists($tmpPath) && !is_link($tmpPath)) return null;
            $failed = $auditPath . '.restore-failed-' . date('YmdHis') . '-' . getmypid();
            if (file_exists($failed) || is_link($failed)) return $tmpPath;
            return @rename($tmpPath, $failed) ? $failed : $tmpPath;
        };
        if (!$wok || !@chgrp($tmp, (int)$cfg['trusted_group_gid']) || !@chmod($tmp, 0660)) {
            $out['failed_evidence_path'] = $preserveFailed($tmp);
            $out['note'] = 'tulis temp restore gagal, bukti dipreservasi — BLOCK (audit90)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }
        // Temp diverifikasi terhadap snapshot kandidat +
        // manifest yang sama: rantai, records, seq, head,
        // dan file_sha256 persis (bukan count saja).
        [$trec, $terr, $tbytes] = paylist_release_journal_read_candidate($cfg, $tmp);
        if ($terr !== null || count($trec) !== count($records)
            || !is_string($tbytes)
            || !hash_equals((string)$man['file_sha256'], hash('sha256', $tbytes))
            || (int)$trec[count($trec) - 1]['seq'] !== (int)$man['seq']
            || !hash_equals((string)$trec[count($trec) - 1]['record_sha256'], (string)$man['head_sha256'])) {
            $out['failed_evidence_path'] = $preserveFailed($tmp);
            $out['note'] = 'verifikasi temp restore head/hash terhadap manifest+kandidat gagal, bukti dipreservasi — BLOCK (audit90)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }""",
label="restore-temp-verify")

    # 17. Karantina/swap gagal: preservasi temp
    src = rep(src, """            if (file_exists($quarantine) || is_link($quarantine)
                || !@rename($auditPath, $quarantine)) {
                @unlink($tmp);
                $out['note'] = 'karantina journal lama gagal — restore BLOCK, tidak ada old/new bersamaan di audit path (audit89)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
            }""",
"""            if (file_exists($quarantine) || is_link($quarantine)
                || !@rename($auditPath, $quarantine)) {
                $out['failed_evidence_path'] = $preserveFailed($tmp);
                $out['note'] = 'karantina journal lama gagal, temp dipreservasi — restore BLOCK, tidak ada old/new bersamaan di audit path (audit90)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
            }""",
label="restore-quarantine-fail")
    src = rep(src, """        if (!@rename($tmp, $auditPath)
            || !paylist_release_authority_fsync_dir(dirname($auditPath))) {
            if ($quarantine !== null && !file_exists($auditPath)) @rename($quarantine, $auditPath);
            @unlink($tmp);
            paylist_release_authority_fsync_dir(dirname($auditPath));
            $out['note'] = 'swap restore gagal, journal lama dipulihkan bila ada — BLOCK (audit89)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }
        $st = stat($auditPath);""",
"""        if (!@rename($tmp, $auditPath)
            || !paylist_release_authority_fsync_dir(dirname($auditPath))) {
            if ($quarantine !== null && !file_exists($auditPath)) @rename($quarantine, $auditPath);
            $out['failed_evidence_path'] = $preserveFailed($tmp);
            $out['quarantine_path'] = $quarantine;
            paylist_release_authority_fsync_dir(dirname($auditPath));
            $out['note'] = 'swap restore gagal, journal lama dipulihkan bila ada, bukti temp dipreservasi — BLOCK (audit90)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }
        // Verifikasi post-swap terhadap manifest yang sama.
        [$prec, $perr2, $pbytes] = paylist_release_journal_read_candidate($cfg, $auditPath);
        if ($perr2 !== null || !is_string($pbytes)
            || !hash_equals((string)$man['file_sha256'], hash('sha256', $pbytes))
            || (int)$prec[count($prec) - 1]['seq'] !== (int)$man['seq']
            || !hash_equals((string)$prec[count($prec) - 1]['record_sha256'], (string)$man['head_sha256'])
            || !paylist_release_journal_anchor_write($cfg, $prec)) {
            $out['quarantine_path'] = $quarantine;
            $out['note'] = 'verifikasi post-swap head/hash/anchor restore gagal — BLOCK, release tetap disabled, karantina+bukti dipreservasi, rekonsiliasi owner wajib (audit90)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }
        $st = stat($auditPath);""",
label="restore-post-swap")
    return src


def build_authority4(src):
    # 18. Reconcile: anchor missing/behind refresh sesudah divergensi, stats
    src = rep(src, """        $cfg = $cfg2;
        [$records, $rerr] = paylist_release_authority_audit_read($cfg);
        if ($rerr !== null) {
            $out['note'] = $rerr; $out['authority_decision'] = 'BLOCK_JOURNAL'; return $out;
        }
        [$divDec, $divNote] = paylist_release_authority_journal_db_divergence_records($cfg, $records);
        if ($divDec !== null) {
            $out['note'] = $divNote; $out['authority_decision'] = $divDec; return $out;
        }
        $tail = $records[count($records) - 1];
        $out['ok'] = true;""",
"""        $cfg = $cfg2;
        [$records, $rerr] = paylist_release_authority_audit_read($cfg, 'reconcile');
        if ($rerr !== null) {
            $out['note'] = $rerr; $out['authority_decision'] = 'BLOCK_JOURNAL'; return $out;
        }
        // Anchor di depan/cabang = tail-loss BLOCK; anchor
        // hilang/tertinggal hanya dipulihkan di sini (CLI
        // operator/backup eksplisit) sesudah divergensi
        // tuntas lulus — bukan diam-diam di jalur release.
        [$aok, $aerr, $anchor] = paylist_release_journal_anchor_verify(
            $cfg, $records, true, true);
        if (!$aok) {
            $out['note'] = $aerr; $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
        }
        [$divDec, $divNote, $divStats] = paylist_release_authority_journal_db_divergence_records($cfg, $records);
        $out['journal_scan'] = $divStats;
        if ($divDec !== null) {
            $out['note'] = $divNote; $out['authority_decision'] = $divDec; return $out;
        }
        $tail = $records[count($records) - 1];
        if ($anchor === null || (int)$anchor['seq'] !== (int)$tail['seq']) {
            if (!paylist_release_journal_anchor_write($cfg, $records)) {
                $out['note'] = 'tulis anchor head journal gagal sesudah reconcile — BLOCK (audit90)';
                $out['authority_decision'] = 'BLOCK_JOURNAL'; return $out;
            }
            $out['anchor_refreshed'] = true;
        }
        $out['anchor_seq'] = (int)$tail['seq'];
        $out['anchor_head_sha256'] = (string)$tail['record_sha256'];
        $out['ok'] = true;""",
label="reconcile-anchor")

    # 19. Init: web_identity + trusted non-root + parent strict + anchor genesis
    src = rep(src, """    $trustedUid = $cfg['trusted_owner_uid'] ?? null;
    if (!is_int($trustedUid)) { $out['note'] = 'trusted_owner_uid wajib integer — ditolak (audit87)'; return $out; }
    $trustedGid = $cfg['trusted_group_gid'] ?? null;
    if (!is_int($trustedGid) || $trustedGid < 0) { $out['note'] = 'trusted_group_gid wajib integer >=0 — ditolak (audit87)'; return $out; }""",
"""    $trustedUid = $cfg['trusted_owner_uid'] ?? null;
    if (!is_int($trustedUid) || $trustedUid <= 0) { $out['note'] = 'trusted_owner_uid wajib integer >0 non-root — ditolak (audit90)'; return $out; }
    $trustedGid = $cfg['trusted_group_gid'] ?? null;
    if (!is_int($trustedGid) || $trustedGid <= 0) { $out['note'] = 'trusted_group_gid wajib integer >0 — ditolak (audit90)'; return $out; }
    $webIdent = $cfg['web_identity'] ?? null;
    $allCliUids = [];
    foreach (($cfg['cli_actor_uids'] ?? []) as $uu) {
        if (is_array($uu)) $allCliUids = array_merge($allCliUids, $uu);
    }
    if (!is_array($webIdent) || !is_int($webIdent['uid'] ?? null)
        || (int)$webIdent['uid'] <= 0 || !is_int($webIdent['gid'] ?? null)
        || (int)$webIdent['gid'] <= 0
        || (int)$webIdent['uid'] === $trustedUid
        || (int)$webIdent['gid'] === $trustedGid
        || in_array((int)$webIdent['uid'], $allCliUids, true)
        || paylist_release_authority_euid() === (int)$webIdent['uid']) {
        $out['note'] = 'web_identity wajib terpin disjoint operator/backup/trusted/grup authority dan init bukan uid web — ditolak (audit90)';
        $out['authority_decision'] = 'BLOCK_ACTOR';
        return $out;
    }""",
label="init-web-identity")
    src = rep(src, """    foreach ([$lockPath, $auditPath] as $pp) {
        if (!paylist_release_authority_parent_ok($pp, $trustedUid, $trustedGid)) {
            $out['note'] = 'parent lock/journal init tidak aman/luar webroot — ditolak (audit87)';
            return $out;
        }
    }""",
"""    foreach ([$lockPath, $auditPath] as $pp) {
        if (!paylist_release_authority_parent_ok($pp, $trustedUid, $trustedGid, true)) {
            $out['note'] = 'parent lock/journal init wajib strict grup authority tanpa bit other di luar webroot — ditolak (audit90)';
            return $out;
        }
    }""",
label="init-parent-strict")
    src = rep(src, """    if (!$ok) { $out['note'] = 'genesis journal gagal tertulis durabel — ditolak (audit87)'; return $out; }
    $js = stat($auditPath); $ls = stat($lockPath);""",
"""    if (!$ok) { $out['note'] = 'genesis journal gagal tertulis durabel — ditolak (audit87)'; return $out; }
    $anchorCfg = ['audit_log_path' => $auditPath,
        'authority_id' => $authorityId,
        'journal_identity' => ['genesis_sha256' => $genesis['record_sha256']],
        'trusted_group_gid' => $trustedGid];
    if (!paylist_release_journal_anchor_write($anchorCfg, [$genesis])) {
        $out['note'] = 'anchor head genesis gagal tertulis — init BLOCK, journal genesis dipreservasi untuk rekonsiliasi owner (audit90)';
        $out['authority_decision'] = 'BLOCK_JOURNAL';
        return $out;
    }
    $js = stat($auditPath); $ls = stat($lockPath);""",
label="init-anchor")

    # 20. journal_identity: sertakan anchor
    src = rep(src, """    $tail = $records[count($records) - 1];
    return ['ok' => true, 'applied' => false,
        'authority_id' => $cfg['authority_id'],""",
"""    $tail = $records[count($records) - 1];
    [$anchor] = paylist_release_journal_anchor_read($cfg);
    return ['ok' => true, 'applied' => false,
        'anchor_seq' => $anchor !== null ? (int)$anchor['seq'] : null,
        'anchor_head_sha256' => $anchor !== null ? (string)$anchor['head_sha256'] : null,
        'authority_id' => $cfg['authority_id'],""",
label="identity-anchor")

    # 21. Lock parent strict
    src = rep(src, """    if (!paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'])
        || !paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {
        return [null, 0, 'lockfile otoritas hilang/ownership/mode/symlink/parent tidak aman — ditolak fail-closed, tidak dibuat ulang (audit87)'];
    }""",
"""    if (!paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'], true)
        || !paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {
        return [null, 0, 'lockfile otoritas hilang/ownership/mode/symlink/parent strict tidak aman — ditolak fail-closed, tidak dibuat ulang (audit90)'];
    }""",
label="lock-parent-strict")

    # 22. Helper gate CLI operator/backup untuk --list/--journal-identity
    src = rep(src, "// Lock eksklusif timeout fail-closed + instrumentasi wait.",
"""// Audit90: gate CLI operator/backup (uid allowlist, bukan
// uid web) untuk mode baca antrean/identitas journal.
// [ok, errorNote, decision, cfg|null]
function paylist_release_authority_cli_operator_ok() {
    if (php_sapi_name() !== 'cli') {
        return [false, 'mode CLI operator hanya CLI host eksekutor — web SAPI BLOCK_CLI_ONLY (audit90)', 'BLOCK_CLI_ONLY', null];
    }
    [$cfg, $err] = paylist_release_authority_config(['allow_disabled' => true]);
    if ($cfg === null) return [false, $err, 'BLOCK_DISABLED', null];
    $uid = paylist_release_authority_euid();
    if ($uid === (int)($cfg['_web_uid'] ?? -1)) {
        return [false, 'uid CLI adalah uid web terpin — antrean/identitas journal dari identitas web ditolak (audit90)', 'BLOCK_ACTOR', null];
    }
    $union = array_merge(
        $cfg['cli_actor_uids'][$cfg['actors']['operator']] ?? [],
        $cfg['cli_actor_uids'][$cfg['actors']['backup']] ?? []);
    if ($uid <= 0 || !in_array($uid, $union, true)) {
        return [false, 'uid CLI bukan operator/backup terdaftar — antrean/identitas journal ditolak (audit90)', 'BLOCK_ACTOR', null];
    }
    return [true, null, null, $cfg];
}
// Audit90: koneksi CLI operator/backup dari config otoritas
// (RO untuk antrean, writer billing tree untuk release) —
// CLI tidak membaca db_config primer web, sehingga backup
// uid berbeda tidak perlu akses kredensial web dan web uid
// tidak bisa membuka koneksi ini (config tak terbaca web).
// [mysqli|null, errorNote|null]
function paylist_release_authority_cli_conn($billing, $kind) {
    if (php_sapi_name() !== 'cli') {
        return [null, 'koneksi CLI otoritas hanya CLI host eksekutor — BLOCK_CLI_ONLY (audit90)'];
    }
    [$cfg, $err] = paylist_release_authority_config(['allow_disabled' => true]);
    if ($cfg === null) return [null, $err];
    if (paylist_release_authority_euid() === (int)($cfg['_web_uid'] ?? -1)) {
        return [null, 'uid CLI adalah uid web terpin — koneksi otoritas ditolak (audit90)'];
    }
    if (!isset($cfg['billings'][$billing])) {
        return [null, 'billing CLI tidak terdaftar config — BLOCK (audit90)'];
    }
    [$conn, $schema, $cerr] = paylist_release_authority_billing_conn($cfg, $billing, $kind);
    if ($cerr !== null) return [null, $cerr];
    return [$conn, null];
}

// Lock eksklusif timeout fail-closed + instrumentasi wait.""",
label="cli-operator-helper")
    return src


DIVERGENCE_PHP = r'''// Divergensi journal vs DB (audit90): scan TUNTAS
// berpaginasi keyset ORDER BY kunci stabil (log id ASC,
// ops operation_key_hash ASC), halaman terbatas, hitung
// sebelum/sesudah wajib sama dengan yang discan — scan tak
// lengkap = BLOCK_UNVERIFIABLE, bukan truncasi diam.
// Marker yang cocok pola tetapi korup/tak terparse (note
// origin-pending/handoff-closed rusak, payload handoff
// JSON rusak/field hilang, ops origin_hash kosong/rusak,
// dedupe handoff tanpa payload sah) = BLOCK_JOURNAL_
// DIVERGED, bukan skip. Korespondensi penuh reservasi/
// tuple: origin billing/log/dedupe/hash hitung ulang,
// destination/payment/target/amount/provider/paid_at/
// evidence/aktor tuple DB persis reservasi journal.
// [decision|null, note, stats]
function paylist_release_tuple84_canonical_hash(array $t) {
    $cands = array_values(array_unique(array_map('intval', (array)($t['candidates'] ?? []))));
    sort($cands);
    $snap = array_values(array_unique(array_map('intval', (array)($t['ledger_snapshot_ids'] ?? []))));
    sort($snap);
    $canon = [
        'v' => 84,
        'log_id' => (int)($t['log_id'] ?? 0),
        'payment_id' => (int)($t['payment_id'] ?? 0),
        'target' => (string)($t['target'] ?? ''),
        'amount' => (int)($t['amount'] ?? 0),
        'actor' => (string)($t['actor'] ?? ''),
        'provider' => (string)($t['provider'] ?? ''),
        'evidence_key' => (string)($t['evidence_key'] ?? ''),
        'evidence_sha256' => hash('sha256', (string)($t['evidence_key'] ?? '')),
        'paid_at' => trim((string)($t['paid_at'] ?? '')),
        'paid_at_tz' => 'Asia/Jakarta',
        'action' => (string)($t['action'] ?? ''),
        'candidates' => $cands,
        'ledger_snapshot_ids' => $snap,
    ];
    $j = json_encode($canon, JSON_UNESCAPED_SLASHES);
    return $j === false ? '' : hash('sha256', $j);
}
function paylist_release_authority_journal_db_divergence(array $cfg) {
    [$records, $err] = paylist_release_authority_audit_read($cfg);
    if ($err !== null) return ['BLOCK_JOURNAL', $err, null];
    return paylist_release_authority_journal_db_divergence_records($cfg, $records);
}
function paylist_release_authority_journal_db_divergence_records(array $cfg, array $records) {
    $stats = ['reservations' => 0, 'scanned_log' => 0,
        'scanned_ops' => 0, 'page_size' => 200];
    $diverged = function ($msg) use (&$stats) {
        return ['BLOCK_JOURNAL_DIVERGED', $msg
            . ' — BLOCK, rekonsiliasi journal+DB owner SLA <=24 jam, nol kredit baru (audit90)', $stats];
    };
    // Peta reservasi tervalidasi penuh; reservasi korup/
    // duplikat tuple berbeda = divergensi journal sendiri.
    $reserved = [];
    foreach ($records as $rec) {
        if (($rec['kind'] ?? '') !== 'origin_reservation') continue;
        $stats['reservations']++;
        $h = (string)($rec['origin_hash'] ?? '');
        $tuple = is_array($rec['tuple'] ?? null)
            ? paylist_release_tuple_immutable($rec['tuple']) : null;
        if (preg_match('/^[0-9a-f]{64}$/', $h) !== 1 || $tuple === null
            || !isset($cfg['billings'][(string)($rec['origin_billing'] ?? '')])
            || (int)($rec['origin_log_id'] ?? 0) <= 0
            || (string)($rec['origin_dedupe_key'] ?? '') === ''
            || paylist_release_origin_hash($rec['origin_billing'],
                (int)$rec['origin_log_id'], (string)$rec['origin_dedupe_key']) !== $h
            || (string)($rec['tuple_sha256'] ?? '') !== paylist_release_tuple_immutable_hash($tuple)
            || !isset($cfg['billings'][$tuple['destination_billing']])
            || $tuple['destination_payment_id'] <= 0
            || $tuple['destination_target'] === ''
            || $tuple['amount'] <= 0
            || preg_match('/^[0-9a-f]{64}$/', $tuple['evidence_sha256']) !== 1
            || !in_array($tuple['provider'], ['shopeepay', 'gopay', 'lainnya'], true)
            || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $tuple['paid_at']) !== 1) {
            return $diverged('reservasi journal seq ' . (int)($rec['seq'] ?? -1)
                . ' korup/tidak persis origin/tuple hitung ulang');
        }
        if (isset($reserved[$h])) {
            return $diverged("reservasi journal duplikat origin_hash=$h");
        }
        $rec['_tuple'] = $tuple;
        $reserved[$h] = $rec;
    }
    $actors = [(string)$cfg['actors']['operator'], (string)$cfg['actors']['backup']];
    $pageSize = 200;
    $maxScan = 100000;
    foreach (array_keys($cfg['billings']) as $billing) {
        [$conn, $schema, $cerr] = paylist_release_authority_billing_conn($cfg, $billing, 'ro');
        if ($cerr !== null) return ['BLOCK_PIN_MISMATCH', $cerr, $stats];
        try {
            $tb = paylist_release_authority_tables($cfg, $billing);
            // --- Scan log marker: keyset id ASC tuntas ---
            $logWhere = "(apply_note LIKE 'audit87 origin-pending:%'"
                . " OR apply_note LIKE 'audit87 handoff-closed:%'"
                . " OR apply_note LIKE 'audit86 handoff-closed:%'"
                . " OR apply_note LIKE 'audit85 handoff-closed:%'"
                . " OR payload_json LIKE '%audit87!_handoff%' ESCAPE '!'"
                . " OR payload_json LIKE '%audit86!_handoff%' ESCAPE '!'"
                . " OR payload_json LIKE '%audit85!_handoff%' ESCAPE '!'"
                . " OR dedupe_key LIKE 'audit87-handoff:%'"
                . " OR dedupe_key LIKE 'audit86-handoff:%')";
            $countOf = function ($table, $where) use ($conn, $schema) {
                $r = $conn->query("SELECT COUNT(*) AS n FROM `$schema`.`$table` WHERE $where");
                if (!$r) throw new RuntimeException('count scan gagal');
                $row = $r->fetch_assoc();
                $r->close();
                return (int)$row['n'];
            };
            $expectedLog = $countOf($tb['log'], $logWhere);
            if ($expectedLog > $maxScan) {
                $conn->close();
                return ['BLOCK_UNVERIFIABLE', "scan divergensi journal-DB billing '$billing' marker log $expectedLog melebihi batas tuntas $maxScan — BLOCK fail-closed, arsip/rekonsiliasi owner wajib, bukan truncasi (audit90)", $stats];
            }
            $lastId = 0; $scannedLog = 0;
            while (true) {
                $st = $conn->prepare(
                    "SELECT id, dedupe_key, amount, apply_note, payload_json"
                    . " FROM `$schema`.`{$tb['log']}` WHERE $logWhere AND id > ?"
                    . " ORDER BY id ASC LIMIT ?");
                if ($st === false) throw new RuntimeException('prepare scan log gagal');
                $st->bind_param('ii', $lastId, $pageSize);
                if (!$st->execute()) { $st->close(); throw new RuntimeException('scan log gagal'); }
                $res = $st->get_result();
                $rows = [];
                while ($res && ($row = $res->fetch_assoc())) $rows[] = $row;
                $st->close();
                if (count($rows) === 0) break;
                foreach ($rows as $row) {
                    $scannedLog++; $stats['scanned_log']++;
                    $lastId = (int)$row['id'];
                    $note = (string)($row['apply_note'] ?? '');
                    $markers = 0;
                    // Marker note origin-pending / handoff-closed
                    if (strpos($note, 'audit87 origin-pending:') === 0) {
                        $markers++;
                        if (preg_match('/^audit87 origin-pending: origin_hash=([0-9a-f]{64}) destination=([A-Za-z0-9_-]+) payment=(\d+);/', $note, $m) !== 1) {
                            $conn->close();
                            return $diverged("marker origin-pending korup billing '$billing' log " . (int)$row['id']);
                        }
                        $resv = $reserved[$m[1]] ?? null;
                        if ($resv === null) {
                            $conn->close();
                            return $diverged("marker DB billing '$billing' log " . (int)$row['id'] . " origin_hash={$m[1]} tanpa reservasi journal (journal rollback/hilang/tail-loss)");
                        }
                        $t = $resv['_tuple'];
                        if ((string)$resv['origin_billing'] !== $billing
                            || (int)$resv['origin_log_id'] !== (int)$row['id']
                            || (string)$resv['origin_dedupe_key'] !== (string)$row['dedupe_key']
                            || $t['destination_billing'] !== $m[2]
                            || $t['destination_payment_id'] !== (int)$m[3]
                            || (int)($row['amount'] ?? 0) !== $t['amount']) {
                            $conn->close();
                            return $diverged("marker origin-pending billing '$billing' log " . (int)$row['id'] . " origin_hash={$m[1]} tidak berkorespondensi reservasi/tuple journal");
                        }
                    } elseif (preg_match('/^audit(87|86|85) handoff-closed:/', $note) === 1) {
                        $markers++;
                        if (preg_match('/^audit87 handoff-closed: origin_hash=([0-9a-f]{64}) billing=([A-Za-z0-9_-]+) payment=(\d+) evidence_sha256=([0-9a-f]{64}) aktor=([^;]+);/', $note, $m) !== 1) {
                            $conn->close();
                            return $diverged("marker handoff-closed korup/legacy tak terparse billing '$billing' log " . (int)$row['id']);
                        }
                        $resv = $reserved[$m[1]] ?? null;
                        if ($resv === null) {
                            $conn->close();
                            return $diverged("marker DB billing '$billing' log " . (int)$row['id'] . " origin_hash={$m[1]} tanpa reservasi journal (journal rollback/hilang/tail-loss)");
                        }
                        $t = $resv['_tuple'];
                        if ((string)$resv['origin_billing'] !== $billing
                            || (int)$resv['origin_log_id'] !== (int)$row['id']
                            || (string)$resv['origin_dedupe_key'] !== (string)$row['dedupe_key']
                            || $t['destination_billing'] !== $m[2]
                            || $t['destination_payment_id'] !== (int)$m[3]
                            || $t['evidence_sha256'] !== $m[4]
                            || !in_array(trim($m[5]), $actors, true)
                            || (int)($row['amount'] ?? 0) !== $t['amount']) {
                            $conn->close();
                            return $diverged("marker handoff-closed billing '$billing' log " . (int)$row['id'] . " origin_hash={$m[1]} tidak berkorespondensi reservasi/tuple journal");
                        }
                    }
                    // Payload handoff / dedupe handoff
                    $payloadRaw = (string)($row['payload_json'] ?? '');
                    $isHandoffDedupe = preg_match('/^audit(87|86)-handoff:([0-9a-f]{64})$/', (string)$row['dedupe_key'], $dm) === 1;
                    $hasHandoffKey = strpos($payloadRaw, 'audit87_handoff') !== false
                        || strpos($payloadRaw, 'audit86_handoff') !== false
                        || strpos($payloadRaw, 'audit85_handoff') !== false;
                    if ($isHandoffDedupe || $hasHandoffKey
                        || preg_match('/^audit(87|86)-handoff:/', (string)$row['dedupe_key']) === 1) {
                        $markers++;
                        $doc = json_decode($payloadRaw, true);
                        $link = is_array($doc)
                            ? ($doc['audit87_handoff'] ?? $doc['audit86_handoff'] ?? $doc['audit85_handoff'] ?? null)
                            : null;
                        if (!is_array($link)
                            || preg_match('/^[0-9a-f]{64}$/', (string)($link['origin_hash'] ?? '')) !== 1
                            || (string)($link['from_billing'] ?? '') === ''
                            || (int)($link['hold_log_id'] ?? 0) <= 0
                            || (string)($link['hold_dedupe_key'] ?? '') === ''
                            || preg_match('/^[0-9a-f]{64}$/', (string)($link['evidence_sha256'] ?? '')) !== 1
                            || !$isHandoffDedupe
                            || $dm[2] !== (string)$link['origin_hash']) {
                            $conn->close();
                            return $diverged("payload/dedupe handoff korup billing '$billing' log " . (int)$row['id']);
                        }
                        $resv = $reserved[(string)$link['origin_hash']] ?? null;
                        if ($resv === null) {
                            $conn->close();
                            return $diverged("payload handoff billing '$billing' log " . (int)$row['id'] . " origin_hash={$link['origin_hash']} tanpa reservasi journal (journal rollback/hilang/tail-loss)");
                        }
                        $t = $resv['_tuple'];
                        if ((string)$resv['origin_billing'] !== (string)$link['from_billing']
                            || (int)$resv['origin_log_id'] !== (int)$link['hold_log_id']
                            || (string)$resv['origin_dedupe_key'] !== (string)$link['hold_dedupe_key']
                            || $t['destination_billing'] !== $billing
                            || $t['evidence_sha256'] !== (string)$link['evidence_sha256']
                            || (int)($row['amount'] ?? 0) !== $t['amount']
                            || (isset($link['reconciled_by'])
                                && !in_array(trim((string)$link['reconciled_by']), $actors, true))) {
                            $conn->close();
                            return $diverged("payload handoff billing '$billing' log " . (int)$row['id'] . " origin_hash={$link['origin_hash']} tidak berkorespondensi reservasi/tuple journal");
                        }
                    }
                    if ($markers === 0) {
                        $conn->close();
                        return $diverged("baris marker billing '$billing' log " . (int)$row['id'] . " cocok scan tetapi tanpa marker terparse (korup)");
                    }
                }
                if (count($rows) < $pageSize) break;
            }
            if ($scannedLog !== $expectedLog
                || $countOf($tb['log'], $logWhere) !== $expectedLog) {
                $conn->close();
                return ['BLOCK_UNVERIFIABLE', "scan divergensi journal-DB billing '$billing' log tidak tuntas (discan $scannedLog dari $expectedLog / berubah saat scan) — BLOCK fail-closed (audit90)", $stats];
            }
            // --- Scan ops tuple: keyset operation_key_hash ASC ---
            $opsWhere = "result_json LIKE '%\"origin!_hash\"%' ESCAPE '!'";
            $expectedOps = $countOf($tb['ops'], $opsWhere);
            if ($expectedOps > $maxScan) {
                $conn->close();
                return ['BLOCK_UNVERIFIABLE', "scan divergensi journal-DB billing '$billing' ops $expectedOps melebihi batas tuntas $maxScan — BLOCK fail-closed, bukan truncasi (audit90)", $stats];
            }
            $lastKey = ''; $scannedOps = 0;
            while (true) {
                $st = $conn->prepare(
                    "SELECT operation_key_hash, account, actor, payment_id,"
                    . " id_pelanggan, state, result_code, result_json, idtrx, amount"
                    . " FROM `$schema`.`{$tb['ops']}` WHERE $opsWhere"
                    . " AND operation_key_hash > ?"
                    . " ORDER BY operation_key_hash ASC LIMIT ?");
                if ($st === false) throw new RuntimeException('prepare scan ops gagal');
                $st->bind_param('si', $lastKey, $pageSize);
                if (!$st->execute()) { $st->close(); throw new RuntimeException('scan ops gagal'); }
                $res = $st->get_result();
                $rows = [];
                while ($res && ($row = $res->fetch_assoc())) $rows[] = $row;
                $st->close();
                if (count($rows) === 0) break;
                foreach ($rows as $row) {
                    $scannedOps++; $stats['scanned_ops']++;
                    $lastKey = (string)$row['operation_key_hash'];
                    $doc = json_decode((string)($row['result_json'] ?? ''), true);
                    if (!is_array($doc)
                        || ($doc['kind'] ?? '') !== 'paylist-release84'
                        || !is_array($doc['tuple'] ?? null)
                        || preg_match('/^[0-9a-f]{64}$/', (string)($doc['origin_hash'] ?? '')) !== 1
                        || preg_match('/^[0-9a-f]{64}$/', (string)($doc['tuple_sha256'] ?? '')) !== 1) {
                        $conn->close();
                        return $diverged("tuple ops korup billing '$billing' operation_key_hash=$lastKey (origin_hash kosong/rusak bukan skip)");
                    }
                    $resv = $reserved[(string)$doc['origin_hash']] ?? null;
                    if ($resv === null) {
                        $conn->close();
                        return $diverged("tuple ops billing '$billing' origin_hash={$doc['origin_hash']} tanpa reservasi journal (journal rollback/hilang/tail-loss)");
                    }
                    $t = $resv['_tuple'];
                    $dt = $doc['tuple'];
                    $targetInt = preg_match('/^\d+$/', $t['destination_target'])
                        && (float)$t['destination_target'] <= 2147483647
                        ? (int)$t['destination_target'] : 0;
                    $expKey = hash('sha256', "paylist-release84\0"
                        . (string)$cfg['billings'][$billing]['account'] . "\0"
                        . (int)($dt['log_id'] ?? 0));
                    if ((string)$doc['tuple_sha256'] !== paylist_release_tuple84_canonical_hash($dt)
                        || $t['destination_billing'] !== $billing
                        || (int)($dt['payment_id'] ?? 0) !== $t['destination_payment_id']
                        || (string)($dt['target'] ?? '') !== $t['destination_target']
                        || (int)($dt['amount'] ?? 0) !== $t['amount']
                        || (string)($dt['provider'] ?? '') !== $t['provider']
                        || trim((string)($dt['paid_at'] ?? '')) !== $t['paid_at']
                        || (string)($dt['evidence_sha256'] ?? '') !== $t['evidence_sha256']
                        || hash('sha256', (string)($dt['evidence_key'] ?? '')) !== $t['evidence_sha256']
                        || (string)($dt['actor'] ?? '') === ''
                        || ((string)($resv['actor'] ?? '') !== ''
                            && (string)$dt['actor'] !== (string)$resv['actor'])
                        || !in_array((string)($dt['action'] ?? ''), ['resolve', 'forcematch', 'manual-release', 'containment'], true)
                        || (int)($dt['log_id'] ?? 0) <= 0
                        || $lastKey !== $expKey
                        || (string)$row['account'] !== (string)$cfg['billings'][$billing]['account']
                        || (string)$row['actor'] !== (string)$dt['actor']
                        || (int)$row['payment_id'] !== $t['destination_payment_id']
                        || (int)($row['amount'] ?? 0) !== $t['amount']
                        || (int)$row['id_pelanggan'] !== $targetInt
                        || !in_array((string)$row['state'], ['bound', 'settled', 'rejected'], true)) {
                        $conn->close();
                        return $diverged("tuple ops billing '$billing' origin_hash={$doc['origin_hash']} tidak berkorespondensi reservasi/tuple journal");
                    }
                }
                if (count($rows) < $pageSize) break;
            }
            if ($scannedOps !== $expectedOps
                || $countOf($tb['ops'], $opsWhere) !== $expectedOps) {
                $conn->close();
                return ['BLOCK_UNVERIFIABLE', "scan divergensi journal-DB billing '$billing' ops tidak tuntas (discan $scannedOps dari $expectedOps / berubah saat scan) — BLOCK fail-closed (audit90)", $stats];
            }
        } catch (Throwable $e) {
            try { $conn->close(); } catch (Throwable $i) {}
            return ['BLOCK_UNVERIFIABLE', "scan divergensi journal-DB billing '$billing' gagal — BLOCK fail-closed (audit90)", $stats];
        }
        $conn->close();
    }
    return [null, null, $stats];
}
'''


def build_authority5(src):
    start = src.index("// Divergensi journal vs DB:")
    end = src.index("// Tandai origin pending ingress-visible")
    src = src[:start] + DIVERGENCE_PHP.strip() + "\n\n" + src[end:]
    return src


def build_containment(src, label):
    tree_billing = 'v2new' if label == 'bayarQR' else 'warganet'
    # CLI tidak membaca db_config primer web (audit90 OS):
    # journal/list/release memakai config otoritas saja.
    src = rep(src, """require_once __DIR__ . '/../db_config.php';
$db = $conn ?? ($mysqli ?? null);
if (!($db instanceof mysqli)) { fwrite(STDERR, "db_unavailable\\n"); exit(2); }
require_once __DIR__ . '/containment_b.php';""",
"""require_once __DIR__ . '/containment_b.php';
// Audit90: billing tree ini untuk koneksi CLI otoritas
// (RO antrean / writer release), bukan db_config web.
$treeBilling90 = '""" + "TREE_BILLING" + """';
$db = null;""", label=f"containment-no-dbconfig-{label}")
    src = src.replace("TREE_BILLING", tree_billing)
    # Gate --list/--journal-identity hanya uid operator/backup
    src = rep(src, """$opts = getopt('', array('list'""",
"""// Audit90: antrean/identitas journal hanya CLI uid
// operator/backup terdaftar (bukan uid web walau db_config
// primer terbaca web untuk notify karantina).
foreach ($argv as $arg90) {
    if ($arg90 === '--list' || $arg90 === '--journal-identity') {
        [$gateOk, $gateNote, $gateDec] = paylist_release_authority_cli_operator_ok();
        if (!$gateOk) {
            echo json_encode(['ok' => false, 'applied' => false,
                'authority_decision' => $gateDec, 'note' => $gateNote],
                JSON_UNESCAPED_SLASHES) . "\\n";
            exit(1);
        }
    }
}
$opts = getopt('', array('list'""", label=f"containment-gate-{label}")
    # --list memakai RO otoritas billing tree
    src = rep(src, """if (isset($opts['list'])) {""",
"""if (isset($opts['list'])) {
    [$db, $connErr90] = paylist_release_authority_cli_conn($treeBilling90, 'ro');
    if (!($db instanceof mysqli)) {
        echo json_encode(['ok' => false, 'applied' => false,
            'authority_decision' => 'BLOCK_DISABLED', 'note' => $connErr90],
            JSON_UNESCAPED_SLASHES) . "\\n";
        exit(1);
    }""", label=f"containment-list-ro-{label}")
    # Mode non-journal memakai writer otoritas billing tree
    src = rep(src, """if (isset($opts['journal-backup'])) {""",
"""$journalMode90 = isset($opts['journal-backup']) || isset($opts['journal-restore'])
    || isset($opts['journal-reconcile']) || isset($opts['init-journal'])
    || isset($opts['journal-identity']);
if (!$journalMode90) {
    [$db, $connErr90] = paylist_release_authority_cli_conn($treeBilling90, 'writer');
    if (!($db instanceof mysqli)) {
        echo json_encode(['ok' => false, 'applied' => false,
            'authority_decision' => 'BLOCK_DISABLED', 'note' => $connErr90],
            JSON_UNESCAPED_SLASHES) . "\\n";
        exit(1);
    }
}
if (isset($opts['journal-backup'])) {""", label=f"containment-writer-{label}")
    return src


def main():
    auth = (BASE / "bayarQR" / "release_authority.php").read_text()
    auth_paylist = (BASE / "paylist" / "release_authority.php").read_text()
    assert auth == auth_paylist, "basis authority bayarQR/paylist tidak identik"
    out = build_authority(auth)
    out = build_authority2(out)
    out = build_authority3(out)
    out = build_authority4(out)
    out = build_authority5(out)
    assert "LIMIT 500\"" not in out and "LIMIT 500'," not in out, "LIMIT 500 kode masih ada"
    for tree in ("bayarQR", "paylist"):
        p = HERE / "final" / tree / "release_authority.php"
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_text(out)
        print(p, hashlib.sha256(out.encode()).hexdigest())
        csrc = (BASE / tree / "containment_release.php").read_text()
        cout = build_containment(csrc, tree)
        cp = HERE / "final" / tree / "containment_release.php"
        cp.write_text(cout)
        print(cp, hashlib.sha256(cout.encode()).hexdigest())
    return 0


if __name__ == "__main__":
    sys.exit(main())
