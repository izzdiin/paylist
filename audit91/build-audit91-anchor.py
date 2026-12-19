#!/usr/bin/env python3
"""Audit91 bagian anchor: bangun final/ dari tree final audit90.

Menjawab re-audit audit90 (review-7839601958) poin 2 saja:
anchor recovery freshness. Provisioning anchor satu kali
(A89->A90, config journal_anchor_provisioned belum true)
dipisah total dari recovery established (flag true);
reconcile menjadi read-only murni (tidak pernah menulis
anchor); anchor repair hanya CLI operator,
release_enabled=false, trusted recorded head/seq independen
persis tail journal atau BLOCK; restore tanpa anchor sah
wajib trusted record persis kandidat.

Basis persis final audit90 (hash diassert). Penggantian
diassert jumlahnya; gagal = berhenti, tidak menulis parsial
per berkas. Produksi tidak disentuh.
"""
import hashlib
import os
import sys

BASE = os.path.dirname(os.path.abspath(__file__))
A90 = os.path.join(BASE, "..", "audit90-work", "final")
OUT = os.path.join(BASE, "final")

EXPECTED = {
    "bayarQR/release_authority.php":
        "14400098ef9b3a7b16bf452065d4bc828c41ffea823c446ffecfe34720224025",
    "paylist/release_authority.php":
        "14400098ef9b3a7b16bf452065d4bc828c41ffea823c446ffecfe34720224025",
    "bayarQR/containment_release.php":
        "c0acb17009b2f704e37f07b14d24bd0c3716059049291668a1810e6e26fcc98c",
    "paylist/containment_release.php":
        "5843617660d371e23a66d10f357eb4a41b0de30ef42eccf778dcb18360832bf4",
}


def rep(text, old, new, count=1, label=""):
    found = text.count(old)
    if found != count:
        raise SystemExit(
            f"GAGAL penggantian {label or old[:60]!r}: "
            f"ditemukan {found}, wajib {count}")
    return text.replace(old, new)


def patch_authority(s):
    # 1. Header audit91.
    s = rep(s, "<?php\n// Audit90-A staging:", r'''<?php
// Audit91-anchor staging: freshness anchor recovery.
// Provisioning anchor satu kali (A89->A90; config
// journal_anchor_provisioned belum true) dipisah total
// dari recovery established (flag true terpin owner).
// journal-reconcile read-only murni: tidak pernah menulis
// anchor, anchor hilang/tertinggal/di depan/korup hanya
// dilaporkan BLOCK_JOURNAL_STALE sesudah scan divergensi.
// Anchor repair (--journal-anchor-provision /
// --journal-anchor-recover) hanya CLI operator,
// release_enabled=false sebelum repair, trusted recorded
// head/seq independen (catatan off-host terpisah dari
// snapshot journal+anchor) wajib persis tail journal atau
// BLOCK tanpa re-anchor; anchor di depan/cabang selalu
// BLOCK tail-loss (restore backup persis anchor/trusted).
// Restore tanpa anchor sah wajib trusted record persis
// kandidat. Release enabled tanpa flag provisioning true
// = BLOCK. Produksi tidak disentuh.
// Audit90-A staging:''', label="header")

    # 2. Config: flag provisioning.
    s = rep(s, """    $environment = trim((string)($cfg['environment'] ?? ''));""",
            r'''    // Audit91: provisioning anchor satu kali dipisah dari
    // recovery established. Flag absen = belum provisioning
    // (config A89/A90 lama); non-bool = BLOCK. Release
    // enabled tanpa flag true = BLOCK untuk jalur release
    // (config tanpa allow_disabled); reconcile read-only,
    // backup, dan repair disabled tetap tersedia diagnosis.
    if (array_key_exists('journal_anchor_provisioned', $cfg)
        && !is_bool($cfg['journal_anchor_provisioned'])) {
        return [null, 'journal_anchor_provisioned config wajib bool eksplisit bila ada — release disabled fail-closed (audit91)'];
    }
    if (($cfg['release_enabled'] ?? null) === true
        && ($cfg['journal_anchor_provisioned'] ?? null) !== true
        && empty($opts['allow_disabled'])) {
        return [null, 'journal_anchor_provisioned belum true terpin owner — provisioning anchor satu kali + pin config wajib sebelum release_enabled=true, release BLOCK (audit91)'];
    }
    $environment = trim((string)($cfg['environment'] ?? ''));''',
            label="config flag")
    s = rep(s, """    $cfg['_release_enabled'] = (($cfg['release_enabled'] ?? null) === true);""",
            """    $cfg['_release_enabled'] = (($cfg['release_enabled'] ?? null) === true);
    $cfg['_anchor_provisioned'] = (($cfg['journal_anchor_provisioned'] ?? null) === true);""",
            label="config flag norm")

    # 3. Pesan anchor hilang/korup audit91.
    s = rep(s, "'anchor head journal hilang — freshness journal tidak terbukti independen, BLOCK (audit90)'",
            "'anchor head journal hilang — freshness journal tidak terbukti independen, BLOCK; reconcile read-only saja, repair wajib release_enabled=false + trusted recorded head/seq independen (audit91)'",
            label="anchor missing msg")
    s = rep(s, "'anchor head journal korup/tidak persis authority/genesis — BLOCK fail-closed (audit90)'",
            "'anchor head journal korup/tidak persis authority/genesis — BLOCK fail-closed; repair wajib release_enabled=false + trusted recorded head/seq independen, anchor korup dikarantina (audit91)'",
            label="anchor corrupt msg")

    # 4. anchor_write provenance dipertahankan lintas append.
    s = rep(s, r'''function paylist_release_journal_anchor_write(array $cfg, array $records) {
    if (!function_exists('fsync') || count($records) === 0) return false;
    $tail = $records[count($records) - 1];
    $anchor = ['kind' => 'journal_head_anchor', 'version' => 1,
        'authority_id' => (string)$cfg['authority_id'],
        'genesis_sha256' => (string)$cfg['journal_identity']['genesis_sha256'],
        'seq' => (int)$tail['seq'],
        'head_sha256' => (string)$tail['record_sha256'],
        'records' => count($records),
        'updated_at' => date('Y-m-d H:i:s')];''',
            r'''function paylist_release_journal_anchor_write(array $cfg, array $records, $provenance = null) {
    if (!function_exists('fsync') || count($records) === 0) return false;
    $tail = $records[count($records) - 1];
    $anchor = ['kind' => 'journal_head_anchor', 'version' => 1,
        'authority_id' => (string)$cfg['authority_id'],
        'genesis_sha256' => (string)$cfg['journal_identity']['genesis_sha256'],
        'seq' => (int)$tail['seq'],
        'head_sha256' => (string)$tail['record_sha256'],
        'records' => count($records),
        'updated_at' => date('Y-m-d H:i:s')];
    // Audit91: provenance establishment anchor (provision
    // satu kali / recover established / restore / init +
    // aktor + trusted recorded head/seq yang diatestasi)
    // dipertahankan lintas append berikutnya. Informasional
    // untuk audit; freshness tetap dibuktikan seq/head
    // anchor + trusted record independen, bukan field ini.
    $prov = is_array($provenance) ? $provenance : null;
    if ($prov === null) {
        $existing = @file_get_contents(paylist_release_journal_anchor_path($cfg));
        $ea = is_string($existing) ? json_decode(trim($existing), true) : null;
        if (is_array($ea) && isset($ea['anchor_established_via'])) $prov = $ea;
    }
    if (is_array($prov)) {
        foreach (['anchor_established_via', 'anchor_established_by',
                  'anchor_established_at'] as $pk) {
            if (isset($prov[$pk]) && is_string($prov[$pk]) && $prov[$pk] !== '') {
                $anchor[$pk] = $prov[$pk];
            }
        }
        if (isset($prov['trusted_recorded_seq'])
            && is_int($prov['trusted_recorded_seq'])) {
            $anchor['trusted_recorded_seq'] = $prov['trusted_recorded_seq'];
        }
        if (isset($prov['trusted_recorded_head_sha256'])
            && preg_match('/^[0-9a-f]{64}$/',
                (string)$prov['trusted_recorded_head_sha256']) === 1) {
            $anchor['trusted_recorded_head_sha256'] =
                $prov['trusted_recorded_head_sha256'];
        }
    }''', label="anchor_write provenance")

    # 5. Status anchor read-only + verify strict tanpa
    #    allowMissing/allowBehind (celah audit90 ditutup:
    #    tidak ada jalur yang memberkati anchor hilang/
    #    tertinggal hanya dari scan DB).
    old_verify = r'''// [ok, errorNote|null, anchor|null] — anchor di depan /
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
}'''
    new_status = r'''// Audit91: status anchor TANPA menulis apa pun.
// [status, anchor|null, errorNote|null]; status =
// exact|missing|behind|ahead|diverged|corrupt. Scan
// divergensi DB tidak pernah membuktikan freshness:
// reservasi/keputusan journal-only yang terpotong dari
// prefix valid tidak meninggalkan marker DB, jadi anchor
// hilang/tertinggal tidak boleh di-re-anchor hanya karena
// scan lulus (celah re-audit audit90 poin 2).
function paylist_release_journal_anchor_status(array $cfg, array $records) {
    [$anchor, $err, $missing] = paylist_release_journal_anchor_read($cfg);
    if ($missing) return ['missing', null, $err];
    if ($err !== null) return ['corrupt', null, $err];
    $tail = $records[count($records) - 1];
    if ((int)$anchor['seq'] > (int)$tail['seq']) {
        return ['ahead', $anchor, 'anchor head seq ' . (int)$anchor['seq']
            . ' di depan journal seq ' . (int)$tail['seq']
            . ' — tail-loss/rollback journal terdeteksi, BLOCK, nol kredit baru, restore backup persis anchor + re-pin + reconcile read-only wajib; anchor repair dilarang memberkati prefix terpotong (audit91)'];
    }
    if ((string)$records[(int)$anchor['seq']]['record_sha256'] !== (string)$anchor['head_sha256']) {
        return ['diverged', $anchor, 'anchor head tidak ada persis pada seq-nya di journal (cabang lain) — BLOCK divergensi journal, anchor repair dilarang (audit91)'];
    }
    if ((int)$anchor['seq'] < (int)$tail['seq']) {
        return ['behind', $anchor, 'anchor head seq ' . (int)$anchor['seq']
            . ' tertinggal journal seq ' . (int)$tail['seq']
            . ' (crash/gagal tulis anchor sesudah fsync journal, atau truncasi di atas anchor?) — BLOCK sampai anchor-recover release_enabled=false + trusted recorded head/seq persis tail + divergensi lulus; reconcile read-only tidak menulis anchor (audit91)'];
    }
    return ['exact', $anchor, null];
}
// [ok, errorNote|null, anchor|null] strict: hanya anchor
// persis tail yang lulus. Tidak ada allowMissing/
// allowBehind lagi di jalur mana pun (audit91).
function paylist_release_journal_anchor_verify(array $cfg, array $records) {
    [$status, $anchor, $err] = paylist_release_journal_anchor_status($cfg, $records);
    if ($status === 'exact') return [true, null, $anchor];
    return [false, $err, $anchor];
}
// Audit91: parse trusted recorded head/seq atestasi
// operator dari catatan independen off-host (manifest
// backup yang disimpan terpisah / catatan identity saat
// sehat), BUKAN dibaca dari journal/anchor saat insiden.
// [seq|null, head|null, errorNote|null]; keduanya absen =
// [null, null, null] (pemanggil memutuskan wajib/tidak).
function paylist_release_journal_trusted_parse($seqRaw, $headRaw) {
    $seqRaw = is_int($seqRaw) ? (string)$seqRaw : trim((string)($seqRaw ?? ''));
    $headRaw = trim((string)($headRaw ?? ''));
    if ($seqRaw === '' && $headRaw === '') return [null, null, null];
    if (preg_match('/^\d{1,18}$/', $seqRaw) !== 1
        || preg_match('/^[0-9a-f]{64}$/', $headRaw) !== 1) {
        return [null, null, 'trusted recorded head/seq wajib pasangan --trusted-recorded-seq=<int>=0.. + --trusted-recorded-head=<sha256 hex> dari catatan independen off-host — BLOCK tanpa re-anchor (audit91)'];
    }
    return [(int)$seqRaw, $headRaw, null];
}'''
    s = rep(s, old_verify, new_status, label="anchor status/verify")

    # 6. Komentar append gagal anchor.
    s = rep(s, """    // Anchor head diperbarui atomik sesudah append durabel;
    // gagal anchor = append dilaporkan gagal fail-closed
    // (record mungkin sudah durabel; retry idempoten dan
    // reconcile eksplisit memulihkan anchor tertinggal).""",
            """    // Anchor head diperbarui atomik sesudah append durabel;
    // gagal anchor = append dilaporkan gagal fail-closed
    // (record mungkin sudah durabel, anchor tertinggal;
    // pemulihan hanya anchor-recover release_enabled=false
    // + trusted recorded head/seq persis tail, audit91).""",
            label="append anchor comment")
    return s


def patch_authority2(s):
    # 7. Backup: manifest membawa trusted_record eksplisit.
    s = rep(s, """            'actor' => trim((string)$actor), 'created_at' => date('Y-m-d H:i:s')];""",
            """            'actor' => trim((string)$actor), 'created_at' => date('Y-m-d H:i:s'),
            // Audit91: seq/head ini adalah trusted record
            // HANYA bila manifest dicatat off-host terpisah
            // dari snapshot journal+anchor yang sama; dua
            // berkas dari snapshot basi yang sama tidak
            // membuktikan freshness satu sama lain.
            'trusted_record' => ['seq' => (int)$tail['seq'],
                'head_sha256' => (string)$tail['record_sha256'],
                'source' => 'journal_backup_manifest']];""",
            label="backup trusted_record")
    s = rep(s, """        $out['note'] = 'backup journal terverifikasi rantai+head di bawah lock; restore wajib release_enabled=false + re-pin + reconcile (audit89)';""",
            """        $out['note'] = 'backup journal terverifikasi rantai+head di bawah lock; catat seq/head manifest off-host terpisah dari snapshot journal+anchor sebagai trusted record; restore/repair wajib release_enabled=false + trusted record persis + reconcile read-only (audit91)';""",
            label="backup note")

    # 8. Manifest read: trusted_record bila ada wajib persis.
    s = rep(s, """        return [null, 'manifest backup journal korup/field tidak persis authority/genesis/aktor/tipe — restore BLOCK (audit90)'];
    }
    return [$man, null];""",
            """        return [null, 'manifest backup journal korup/field tidak persis authority/genesis/aktor/tipe — restore BLOCK (audit90)'];
    }
    if (array_key_exists('trusted_record', $man)) {
        $tr = $man['trusted_record'];
        if (!is_array($tr)
            || ($tr['seq'] ?? null) !== (int)$man['seq']
            || (string)($tr['head_sha256'] ?? '') !== (string)$man['head_sha256']
            || (string)($tr['source'] ?? '') !== 'journal_backup_manifest') {
            return [null, 'trusted_record manifest backup journal tidak persis seq/head manifest — restore BLOCK (audit91)'];
        }
    }
    return [$man, null];""",
            label="manifest trusted_record")

    # 9. Restore: trusted record wajib tanpa anchor sah.
    s = rep(s, """function paylist_release_authority_journal_restore($actor, $src) {""",
            """function paylist_release_authority_journal_restore($actor, $src, $trustedSeqRaw = null, $trustedHeadRaw = null) {""",
            label="restore signature")
    s = rep(s, """    $src = trim((string)$src);
    if (!paylist_release_journal_dest_ok($cfg, $src)) {""",
            """    [$trustedSeq, $trustedHead, $trustedErr] =
        paylist_release_journal_trusted_parse($trustedSeqRaw, $trustedHeadRaw);
    if ($trustedErr !== null) {
        $out['note'] = $trustedErr;
        $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
    }
    $src = trim((string)$src);
    if (!paylist_release_journal_dest_ok($cfg, $src)) {""",
            label="restore trusted parse")

    old_fresh = r'''        [$anchor, $anchorErr, $anchorMissing] =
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
        }'''
    new_fresh = r'''        [$anchor, $anchorErr, $anchorMissing] =
            paylist_release_journal_anchor_read($cfg);
        $anchorUsable = ($anchor !== null && $anchorErr === null);
        $out['anchor_status_before'] = $anchorMissing ? 'missing'
            : ($anchorUsable ? 'present' : 'corrupt');
        // Audit91: trusted record yang disuplai wajib persis
        // tail kandidat; konflik atestasi = BLOCK. Tanpa
        // anchor sah, trusted record independen adalah
        // satu-satunya bukti freshness (scan DB tidak cukup:
        // reservasi journal-only terpotong tanpa marker).
        if ($trustedSeq !== null
            && ($trustedSeq !== (int)$tail['seq']
                || !hash_equals($trustedHead, (string)$tail['record_sha256']))) {
            $out['note'] = 'trusted recorded seq ' . $trustedSeq
                . ' tidak persis tail kandidat restore seq ' . (int)$tail['seq']
                . ' — restore BLOCK tanpa swap/re-anchor, journal aktif+anchor dipreservasi, release tetap disabled (audit91)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
        }
        if ($curRec !== null) {
            // Journal aktif valid: kandidat wajib memuat head
            // aktif persis (prefix lebih pendek/cabang = stale)
            // dan tidak tertinggal anchor sah.
            $curTail = $curRec[count($curRec) - 1];
            $idx = (int)$curTail['seq'];
            if ($idx >= count($records)
                || (string)$records[$idx]['record_sha256'] !== (string)$curTail['record_sha256']) {
                $out['note'] = 'backup journal stale/divergen terhadap journal aktif seq '
                    . $idx . ' (kandidat seq ' . (int)$tail['seq']
                    . ') — restore ditolak, journal aktif tidak disentuh, nol kredit baru (audit89)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
            }
            if ($anchorUsable
                && ((int)$anchor['seq'] >= count($records)
                    || (string)$records[(int)$anchor['seq']]['record_sha256'] !== (string)$anchor['head_sha256'])) {
                $out['note'] = 'backup journal tertinggal/cabang terhadap anchor head seq '
                    . (int)$anchor['seq'] . ' (kandidat seq ' . (int)$tail['seq']
                    . ') — restore ditolak tail-loss, journal aktif tidak disentuh (audit90)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
            }
            if (!$anchorUsable && $trustedSeq === null) {
                $out['note'] = ($anchorErr ?? 'anchor tidak terbukti')
                    . ' — restore tanpa anchor sah wajib trusted recorded head/seq independen persis kandidat; scan DB saja tidak membuktikan freshness prefix valid, restore BLOCK tanpa swap/re-anchor (audit91)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
            }
        } else {
            // Journal aktif hilang/korup/kosong. Freshness
            // wajib terbukti independen: kandidat persis
            // anchor sah, atau persis trusted record
            // independen bila anchor hilang/korup. Selain
            // itu BLOCK eksplisit, bukan stale diterima.
            if ($anchorUsable) {
                if ((int)$tail['seq'] !== (int)$anchor['seq']
                    || !hash_equals((string)$tail['record_sha256'], (string)$anchor['head_sha256'])) {
                    $out['note'] = 'backup journal seq ' . (int)$tail['seq']
                        . ' tidak persis anchor head seq ' . (int)$anchor['seq']
                        . ' saat journal aktif hilang/korup — tail-loss/stale tidak dapat dibedakan, restore BLOCK, bukti aktif/anchor dipreservasi (audit90)';
                    $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
                }
            } elseif ($trustedSeq === null) {
                $out['note'] = 'journal aktif hilang/korup dan '
                    . ($anchorErr ?? 'anchor tidak terbukti')
                    . ' — freshness kandidat tidak terbukti independen, restore BLOCK tanpa trusted recorded head/seq persis kandidat, release tetap disabled, rekonsiliasi owner wajib (audit91)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
            }
        }'''
    s = rep(s, old_fresh, new_fresh, label="restore freshness")

    # 10. Restore post-swap: karantina anchor korup +
    #     provenance; gagal anchor-write tetap BLOCK disabled.
    old_post = r'''        // Verifikasi post-swap terhadap manifest yang sama.
        [$prec, $perr2, $pbytes] = paylist_release_journal_read_candidate($cfg, $auditPath);
        if ($perr2 !== null || !is_string($pbytes)
            || !hash_equals((string)$man['file_sha256'], hash('sha256', $pbytes))
            || (int)$prec[count($prec) - 1]['seq'] !== (int)$man['seq']
            || !hash_equals((string)$prec[count($prec) - 1]['record_sha256'], (string)$man['head_sha256'])
            || !paylist_release_journal_anchor_write($cfg, $prec)) {
            $out['quarantine_path'] = $quarantine;
            $out['note'] = 'verifikasi post-swap head/hash/anchor restore gagal — BLOCK, release tetap disabled, karantina+bukti dipreservasi, rekonsiliasi owner wajib (audit90)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }'''
    new_post = r'''        // Verifikasi post-swap terhadap manifest yang sama.
        [$prec, $perr2, $pbytes] = paylist_release_journal_read_candidate($cfg, $auditPath);
        $postOk = ($perr2 === null && is_string($pbytes)
            && hash_equals((string)$man['file_sha256'], hash('sha256', $pbytes))
            && (int)$prec[count($prec) - 1]['seq'] === (int)$man['seq']
            && hash_equals((string)$prec[count($prec) - 1]['record_sha256'], (string)$man['head_sha256']));
        if ($postOk && !$anchorUsable && !$anchorMissing) {
            // Anchor korup lama dikarantina, tidak ditimpa
            // diam-diam oleh anchor hasil restore.
            $anchorQuar = paylist_release_journal_anchor_path($cfg)
                . '.corrupt-' . date('YmdHis') . '-' . getmypid();
            if (file_exists($anchorQuar) || is_link($anchorQuar)
                || !@rename(paylist_release_journal_anchor_path($cfg), $anchorQuar)
                || !paylist_release_authority_fsync_dir(dirname($auditPath))) {
                $postOk = false;
            } else {
                $out['anchor_quarantine_path'] = $anchorQuar;
            }
        }
        if ($postOk) {
            $prov = ['anchor_established_via' => 'restore',
                'anchor_established_by' => trim((string)$actor),
                'anchor_established_at' => date('Y-m-d H:i:s'),
                'trusted_recorded_seq' => $trustedSeq !== null
                    ? $trustedSeq : (int)$anchor['seq'],
                'trusted_recorded_head_sha256' => $trustedHead !== null
                    ? $trustedHead : (string)$anchor['head_sha256']];
            $postOk = paylist_release_journal_anchor_write($cfg, $prec, $prov);
        }
        if (!$postOk) {
            $out['quarantine_path'] = $quarantine;
            $out['note'] = 'verifikasi post-swap head/hash/anchor restore gagal — BLOCK, release tetap disabled, journal hasil swap+karantina+bukti dipreservasi, jangan enable; perbaiki sebab lalu ulangi restore kandidat+trusted yang sama atau anchor-recover disabled+trusted (audit91)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
        }'''
    s = rep(s, old_post, new_post, label="restore post-swap")
    s = rep(s, """        $out['note'] = 'journal ter-restore satu berkas di audit path; release tetap BLOCK sampai owner re-pin journal_identity ini + journal-reconcile lulus + release_enabled=true (audit89)';""",
            """        $out['trusted_recorded_seq'] = $trustedSeq;
        $out['trusted_recorded_head_sha256'] = $trustedHead;
        $out['note'] = 'journal ter-restore satu berkas di audit path; release tetap BLOCK sampai owner re-pin journal_identity ini + journal_anchor_provisioned=true + journal-reconcile read-only lulus + keputusan enable terpisah (audit91)';""",
            label="restore note")
    return s


def patch_authority3(s):
    # 11. Reconcile read-only murni + anchor repair terpisah.
    old_rec = r'''// Reconcile sesudah re-pin (boleh release_enabled=false):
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
        $out['ok'] = true;
        $out['seq'] = (int)$tail['seq'];
        $out['head_sha256'] = (string)$tail['record_sha256'];
        $out['release_enabled'] = !empty($cfg['_release_enabled']);
        $out['note'] = 'journal rantai+identitas terpin+divergensi DB lulus reconcile; enable hanya keputusan owner terpisah (audit89)';
        return $out;
    } finally { paylist_release_authority_unlock($lockFh); }
}'''
    new_rec = r'''// Audit91: reconcile rutin READ-ONLY murni (operator/
// backup CLI, boleh release_enabled true/false): rantai +
// identitas terpin + status anchor + divergensi journal-DB
// di bawah lock. Tidak pernah menulis journal/anchor/
// config/DB. Anchor hilang/tertinggal/di depan/cabang/
// korup = BLOCK_JOURNAL_STALE dengan status+seq/head
// dilaporkan; scan divergensi tetap dijalankan untuk
// diagnosis missing/behind/corrupt, tetapi scan lulus
// TIDAK memberkati freshness dan tidak me-re-anchor.
// Lulus (exact+divergensi) = syarat enable, bukan enable.
function paylist_release_authority_journal_reconcile($actor) {
    $out = ['ok' => false, 'applied' => false, 'note' => '',
        'read_only' => true];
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
        [$records, $rerr] = paylist_release_authority_audit_read($cfg, 'reconcile');
        if ($rerr !== null) {
            $out['note'] = $rerr; $out['authority_decision'] = 'BLOCK_JOURNAL'; return $out;
        }
        $tail = $records[count($records) - 1];
        [$status, $anchor, $statusErr] =
            paylist_release_journal_anchor_status($cfg, $records);
        $out['anchor_status'] = $status;
        $out['anchor_seq'] = $anchor !== null ? (int)$anchor['seq'] : null;
        $out['anchor_head_sha256'] = $anchor !== null
            ? (string)$anchor['head_sha256'] : null;
        $out['seq'] = (int)$tail['seq'];
        $out['head_sha256'] = (string)$tail['record_sha256'];
        $out['release_enabled'] = !empty($cfg['_release_enabled']);
        $out['anchor_provisioned'] = !empty($cfg['_anchor_provisioned']);
        if ($status === 'ahead' || $status === 'diverged') {
            $out['note'] = $statusErr;
            $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
        }
        [$divDec, $divNote, $divStats] = paylist_release_authority_journal_db_divergence_records($cfg, $records);
        $out['journal_scan'] = $divStats;
        if ($divDec !== null) {
            $out['note'] = $divNote
                . ($status !== 'exact' ? '; anchor_status=' . $status
                    . ' juga belum exact, reconcile read-only tidak menulis anchor (audit91)' : '');
            $out['authority_decision'] = $divDec; return $out;
        }
        if ($status !== 'exact') {
            $out['note'] = $statusErr
                . ' Scan divergensi lulus tetapi tidak membuktikan freshness; anchor TIDAK ditulis reconcile read-only (audit91)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
        }
        $out['ok'] = true;
        $out['note'] = 'journal rantai+identitas terpin+anchor exact+divergensi DB lulus reconcile read-only; enable hanya keputusan owner terpisah (audit91)';
        return $out;
    } finally { paylist_release_authority_unlock($lockFh); }
}
// Audit91: anchor repair terpisah total dari reconcile.
// mode=provision: satu kali A89->A90, hanya bila config
// journal_anchor_provisioned belum true DAN anchor absen.
// mode=recover: established, hanya bila flag true DAN
// anchor missing/behind/corrupt. Keduanya: CLI operator
// saja, release_enabled=false SEBELUM repair (dicek ulang
// di bawah lock), trusted recorded head/seq independen
// wajib persis tail journal, divergensi tuntas lulus.
// Anchor ahead/diverged/exact tidak pernah di-re-anchor di
// sini. Gagal tulis = BLOCK, journal utuh, release tetap
// disabled, retry repair yang sama sesudah sebab diperbaiki.
function paylist_release_authority_journal_anchor_repair($actor, $mode, $trustedSeqRaw, $trustedHeadRaw) {
    $out = ['ok' => false, 'applied' => false, 'note' => '',
        'read_only' => false];
    $mode = trim((string)$mode);
    if (!in_array($mode, ['provision', 'recover'], true)) {
        $out['note'] = 'mode anchor repair wajib provision|recover — BLOCK tanpa re-anchor (audit91)';
        $out['authority_decision'] = 'BLOCK_JOURNAL_ANCHOR_REPAIR'; return $out;
    }
    $out['anchor_repair_mode'] = $mode;
    [$cfg, $err] = paylist_release_authority_config(['allow_disabled' => true]);
    if ($cfg === null) { $out['note'] = $err; $out['authority_decision'] = 'BLOCK_DISABLED'; return $out; }
    if (!empty($cfg['_release_enabled'])) {
        $out['note'] = 'anchor repair hanya release_enabled=false (hentikan release dulu, destination toggle bukan pengganti) — BLOCK tanpa re-anchor, journal+anchor tidak disentuh (audit91)';
        $out['authority_decision'] = 'BLOCK_JOURNAL_ANCHOR_REPAIR'; return $out;
    }
    [$okA, $errA, $decA] = paylist_release_journal_actor_ok($cfg, $actor, true);
    if (!$okA) { $out['note'] = $errA; $out['authority_decision'] = $decA; return $out; }
    [$trustedSeq, $trustedHead, $trustedErr] =
        paylist_release_journal_trusted_parse($trustedSeqRaw, $trustedHeadRaw);
    if ($trustedErr !== null || $trustedSeq === null) {
        $out['note'] = $trustedErr
            ?? 'trusted recorded head/seq independen wajib untuk anchor repair; tanpa catatan independen = BLOCK tanpa re-anchor (audit91)';
        $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
    }
    $provisioned = !empty($cfg['_anchor_provisioned']);
    if ($mode === 'provision' && $provisioned) {
        $out['note'] = 'journal_anchor_provisioned sudah true terpin owner — provisioning satu kali sudah selesai, jalur anchor hilang/tertinggal adalah anchor-recover established, bukan provision ulang (audit91)';
        $out['authority_decision'] = 'BLOCK_JOURNAL_ANCHOR_REPAIR'; return $out;
    }
    if ($mode === 'recover' && !$provisioned) {
        $out['note'] = 'journal_anchor_provisioned belum true — anchor belum established, jalur satu kali adalah anchor-provision lalu owner pin flag; recover established ditolak (audit91)';
        $out['authority_decision'] = 'BLOCK_JOURNAL_ANCHOR_REPAIR'; return $out;
    }
    [$lockFh, $waitMs, $lockErr] = paylist_release_authority_lock($cfg);
    if ($lockFh === null) {
        $out['note'] = $lockErr; $out['authority_decision'] = 'BLOCK_LOCK_BUSY';
        $out['authority_lock_wait_ms'] = $waitMs; return $out;
    }
    try {
        [$cfg2] = paylist_release_authority_config(['allow_disabled' => true]);
        if ($cfg2 === null || $cfg2['_digest'] !== $cfg['_digest']
            || !empty($cfg2['_release_enabled'])
            || !empty($cfg2['_anchor_provisioned']) !== $provisioned) {
            $out['note'] = 'config berubah/release aktif/flag provisioning berubah di bawah lock — anchor repair BLOCK tanpa re-anchor (audit91)';
            $out['authority_decision'] = 'BLOCK_CONFIG_CHANGED'; return $out;
        }
        $cfg = $cfg2;
        [$records, $rerr] = paylist_release_authority_audit_read($cfg, 'reconcile');
        if ($rerr !== null) {
            $out['note'] = $rerr; $out['authority_decision'] = 'BLOCK_JOURNAL'; return $out;
        }
        $tail = $records[count($records) - 1];
        [$status, $anchor, $statusErr] =
            paylist_release_journal_anchor_status($cfg, $records);
        $out['anchor_status_before'] = $status;
        $out['seq'] = (int)$tail['seq'];
        $out['head_sha256'] = (string)$tail['record_sha256'];
        $out['release_enabled'] = false;
        $out['anchor_provisioned'] = $provisioned;
        $out['trusted_recorded_seq'] = $trustedSeq;
        $out['trusted_recorded_head_sha256'] = $trustedHead;
        if ($mode === 'provision' && $status !== 'missing') {
            $out['note'] = 'anchor sudah ada (status=' . $status
                . ') — bukan provisioning satu kali; provision ditolak tanpa menulis ulang anchor, gunakan reconcile read-only/recover established/restore sesuai status (audit91)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_ANCHOR_REPAIR'; return $out;
        }
        if ($status === 'exact') {
            $out['note'] = 'anchor sudah persis tail journal — repair tidak diperlukan dan tidak ditulis ulang; reconcile read-only untuk verifikasi (audit91)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_ANCHOR_REPAIR'; return $out;
        }
        if ($status === 'ahead' || $status === 'diverged') {
            $out['note'] = $statusErr;
            $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
        }
        if ($trustedSeq !== (int)$tail['seq']
            || !hash_equals($trustedHead, (string)$tail['record_sha256'])) {
            $out['note'] = 'trusted recorded seq ' . $trustedSeq
                . ' tidak persis tail journal seq ' . (int)$tail['seq']
                . ($trustedSeq > (int)$tail['seq']
                    ? ' (trusted di depan journal: tail-loss/truncasi prefix valid, reservasi journal-only mungkin hilang tanpa marker DB)'
                    : ' (trusted tertinggal/cabang terhadap journal)')
                . ' — anchor repair BLOCK tanpa re-anchor, journal+anchor dipreservasi, release tetap disabled; restore backup persis trusted/anchor wajib (audit91)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
        }
        [$divDec, $divNote, $divStats] = paylist_release_authority_journal_db_divergence_records($cfg, $records);
        $out['journal_scan'] = $divStats;
        if ($divDec !== null) {
            $out['note'] = $divNote . ' — anchor repair BLOCK tanpa re-anchor (audit91)';
            $out['authority_decision'] = $divDec; return $out;
        }
        if ($status === 'corrupt') {
            $anchorPath = paylist_release_journal_anchor_path($cfg);
            $quar = $anchorPath . '.corrupt-' . date('YmdHis') . '-' . getmypid();
            if (file_exists($quar) || is_link($quar)
                || !@rename($anchorPath, $quar)
                || !paylist_release_authority_fsync_dir(dirname($anchorPath))) {
                $out['note'] = 'karantina anchor korup gagal — anchor repair BLOCK, anchor korup dipreservasi, release tetap disabled (audit91)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_ANCHOR_REPAIR'; return $out;
            }
            $out['anchor_quarantine_path'] = $quar;
        }
        $prov = ['anchor_established_via' => $mode === 'provision'
                ? 'provision-one-time' : 'recover-established',
            'anchor_established_by' => trim((string)$actor),
            'anchor_established_at' => date('Y-m-d H:i:s'),
            'trusted_recorded_seq' => $trustedSeq,
            'trusted_recorded_head_sha256' => $trustedHead];
        if (!paylist_release_journal_anchor_write($cfg, $records, $prov)) {
            $out['note'] = 'tulis anchor head journal gagal — anchor repair BLOCK, journal utuh, release tetap disabled; perbaiki sebab (izin/direktori authority) lalu ulangi repair yang sama dengan trusted record yang sama (audit91)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_ANCHOR_REPAIR'; return $out;
        }
        [$vStatus, $vAnchor, $vErr] =
            paylist_release_journal_anchor_status($cfg, $records);
        if ($vStatus !== 'exact' || $vAnchor === null) {
            $out['note'] = 'verifikasi anchor sesudah repair tidak exact (' . $vStatus
                . ') — BLOCK, release tetap disabled, rekonsiliasi owner wajib (audit91)';
            $out['authority_decision'] = 'BLOCK_JOURNAL_ANCHOR_REPAIR'; return $out;
        }
        $out['ok'] = true;
        $out['anchor_refreshed'] = true;
        $out['anchor_status'] = 'exact';
        $out['anchor_seq'] = (int)$vAnchor['seq'];
        $out['anchor_head_sha256'] = (string)$vAnchor['head_sha256'];
        $out['note'] = $mode === 'provision'
            ? 'anchor terprovisi satu kali persis trusted record+tail journal; owner wajib pin journal_anchor_provisioned=true di config + reconcile read-only lulus sebelum keputusan enable terpisah, release tetap disabled (audit91)'
            : 'anchor established pulih persis trusted record+tail journal; reconcile read-only lulus + keputusan enable owner terpisah wajib, release tetap disabled (audit91)';
        return $out;
    } finally { paylist_release_authority_unlock($lockFh); }
}'''
    s = rep(s, old_rec, new_rec, label="reconcile read-only + repair")
    return s


def patch_authority4(s):
    # 12. Init genesis: anchor yatim / flag inkonsisten BLOCK,
    #     provenance init, pin flag wajib.
    s = rep(s, """    if (is_link($auditPath) || (file_exists($auditPath)
        && (!is_file($auditPath) || filesize($auditPath) > 0))) {""",
            """    if (($cfg['journal_anchor_provisioned'] ?? null) === true) {
        $out['note'] = 'journal_anchor_provisioned sudah true tetapi genesis belum terpin — config inkonsisten, init ditolak, rekonsiliasi owner wajib (audit91)';
        $out['authority_decision'] = 'BLOCK_JOURNAL';
        return $out;
    }
    $anchorPathInit = $auditPath . '.head-anchor.json';
    if (file_exists($anchorPathInit) || is_link($anchorPathInit)) {
        $out['note'] = 'anchor head journal sudah ada sebelum genesis terpin — anchor yatim/established tidak ditimpa init, rekonsiliasi owner wajib (audit91)';
        $out['authority_decision'] = 'BLOCK_JOURNAL';
        return $out;
    }
    if (is_link($auditPath) || (file_exists($auditPath)
        && (!is_file($auditPath) || filesize($auditPath) > 0))) {""",
            label="init anchor yatim")
    s = rep(s, """    if (!paylist_release_journal_anchor_write($anchorCfg, [$genesis])) {""",
            """    if (!paylist_release_journal_anchor_write($anchorCfg, [$genesis],
        ['anchor_established_via' => 'init-genesis',
         'anchor_established_by' => trim((string)$actor),
         'anchor_established_at' => date('Y-m-d H:i:s'),
         'trusted_recorded_seq' => 0,
         'trusted_recorded_head_sha256' => $genesis['record_sha256']])) {""",
            label="init provenance")
    s = rep(s, """    $out['note'] = 'genesis journal terprovisi; owner pin identitas ini ke config sebelum release_enabled=true (audit87)';""",
            """    $out['note'] = 'genesis journal+anchor terprovisi; owner pin journal_identity+lock_identity+journal_anchor_provisioned=true ke config + reconcile read-only lulus sebelum keputusan enable terpisah (audit91)';""",
            label="init note")

    # 13. Identity read-only: laporkan status anchor walau
    #     release disabled / anchor belum exact, tanpa menulis.
    old_ident = r'''function paylist_release_authority_journal_identity() {
    [$cfg, $err] = paylist_release_authority_config();
    if ($cfg === null) return ['ok' => false, 'applied' => false, 'note' => $err];
    [$records, $rerr] = paylist_release_authority_audit_read($cfg);
    if ($rerr !== null) return ['ok' => false, 'applied' => false, 'note' => $rerr];
    $tail = $records[count($records) - 1];
    [$anchor] = paylist_release_journal_anchor_read($cfg);
    return ['ok' => true, 'applied' => false,
        'anchor_seq' => $anchor !== null ? (int)$anchor['seq'] : null,
        'anchor_head_sha256' => $anchor !== null ? (string)$anchor['head_sha256'] : null,
        'authority_id' => $cfg['authority_id'],
        'executor_billing' => $cfg['executor_billing'],
        'journal_identity' => $cfg['journal_identity'],
        'lock_identity' => $cfg['lock_identity'],
        'seq' => (int)$tail['seq'], 'head_sha256' => (string)$tail['record_sha256'],
        'note' => 'journal berantai terverifikasi read-only (audit87)'];
}'''
    new_ident = r'''// Audit91: identity read-only (gate uid operator/backup di
// pemanggil CLI). Boleh release disabled; anchor belum
// exact dilaporkan BLOCK_JOURNAL_STALE beserta seq/head
// journal untuk diagnosis. Seq/head dari sini hanya boleh
// dicatat off-host saat sehat sebagai trusted record masa
// depan; membacanya sesudah insiden dari journal yang
// mungkin terpotong BUKAN bukti freshness independen.
function paylist_release_authority_journal_identity() {
    [$cfg, $err] = paylist_release_authority_config(['allow_disabled' => true]);
    if ($cfg === null) {
        return ['ok' => false, 'applied' => false, 'read_only' => true,
            'note' => $err, 'authority_decision' => 'BLOCK_DISABLED'];
    }
    [$records, $rerr] = paylist_release_authority_audit_read($cfg, 'reconcile');
    if ($rerr !== null) {
        return ['ok' => false, 'applied' => false, 'read_only' => true,
            'note' => $rerr, 'authority_decision' => 'BLOCK_JOURNAL'];
    }
    $tail = $records[count($records) - 1];
    [$status, $anchor, $statusErr] =
        paylist_release_journal_anchor_status($cfg, $records);
    $out = ['ok' => $status === 'exact', 'applied' => false,
        'read_only' => true,
        'anchor_status' => $status,
        'anchor_seq' => $anchor !== null ? (int)$anchor['seq'] : null,
        'anchor_head_sha256' => $anchor !== null ? (string)$anchor['head_sha256'] : null,
        'anchor_provisioned' => !empty($cfg['_anchor_provisioned']),
        'release_enabled' => !empty($cfg['_release_enabled']),
        'authority_id' => $cfg['authority_id'],
        'executor_billing' => $cfg['executor_billing'],
        'journal_identity' => $cfg['journal_identity'],
        'lock_identity' => $cfg['lock_identity'],
        'seq' => (int)$tail['seq'], 'head_sha256' => (string)$tail['record_sha256'],
        'note' => $status === 'exact'
            ? 'journal berantai+anchor exact terverifikasi read-only; catat seq/head off-host terpisah sebagai trusted record saat sehat (audit91)'
            : $statusErr];
    if ($status !== 'exact') $out['authority_decision'] = 'BLOCK_JOURNAL_STALE';
    return $out;
}'''
    s = rep(s, old_ident, new_ident, label="identity read-only")
    return s


def patch_containment(s):
    # CLI anchor provision/recover + trusted record restore.
    s = rep(s, """// --origin-billing dari host eksekutor. --init-journal
// provisi genesis (release_enabled=false), --journal-
// identity verifikasi rantai read-only.""",
            """// --origin-billing dari host eksekutor. --init-journal
// provisi genesis (release_enabled=false), --journal-
// identity verifikasi rantai read-only. Audit91:
// --journal-reconcile read-only murni (tidak menulis
// anchor); --journal-anchor-provision (satu kali A89->A90)
// / --journal-anchor-recover (established) hanya operator
// release_enabled=false + --trusted-recorded-seq=N
// --trusted-recorded-head=SHA256 independen persis tail;
// --journal-restore tanpa anchor sah wajib trusted sama.""",
            label="containment header")
    # getopt berbeda bayarQR (proforma:) vs paylist: sisipkan
    # opsi baru sebelum penutup array, sekali per berkas.
    s = rep(s, "'journal-backup:', 'journal-restore:', 'journal-reconcile'));",
            "'journal-backup:', 'journal-restore:', 'journal-reconcile', 'journal-anchor-provision', 'journal-anchor-recover', 'trusted-recorded-seq:', 'trusted-recorded-head:'));",
            label="containment getopt")
    s = rep(s, """$journalMode90 = isset($opts['journal-backup']) || isset($opts['journal-restore'])
    || isset($opts['journal-reconcile']) || isset($opts['init-journal'])
    || isset($opts['journal-identity']);""",
            """$journalMode90 = isset($opts['journal-backup']) || isset($opts['journal-restore'])
    || isset($opts['journal-reconcile']) || isset($opts['init-journal'])
    || isset($opts['journal-identity'])
    || isset($opts['journal-anchor-provision'])
    || isset($opts['journal-anchor-recover']);""",
            label="containment journal mode")
    s = rep(s, """} elseif (isset($opts['journal-restore'])) {
    $res = paylist_release_authority_journal_restore(
        (string)($opts['actor'] ?? ''), (string)$opts['journal-restore']);
} elseif (isset($opts['journal-reconcile'])) {""",
            """} elseif (isset($opts['journal-restore'])) {
    $res = paylist_release_authority_journal_restore(
        (string)($opts['actor'] ?? ''), (string)$opts['journal-restore'],
        $opts['trusted-recorded-seq'] ?? null,
        $opts['trusted-recorded-head'] ?? null);
} elseif (isset($opts['journal-anchor-provision'])
    || isset($opts['journal-anchor-recover'])) {
    $res = paylist_release_authority_journal_anchor_repair(
        (string)($opts['actor'] ?? ''),
        isset($opts['journal-anchor-provision']) ? 'provision' : 'recover',
        $opts['trusted-recorded-seq'] ?? null,
        $opts['trusted-recorded-head'] ?? null);
} elseif (isset($opts['journal-reconcile'])) {""",
            label="containment dispatch")
    return s


def main():
    for rel, want in EXPECTED.items():
        src = os.path.normpath(os.path.join(A90, rel))
        with open(src, "rb") as fh:
            raw = fh.read()
        got = hashlib.sha256(raw).hexdigest()
        if got != want:
            raise SystemExit(f"GAGAL basis {rel}: sha256 {got} != {want}")
        text = raw.decode("utf-8")
        if rel.endswith("release_authority.php"):
            text = patch_authority4(patch_authority3(
                patch_authority2(patch_authority(text))))
        else:
            text = patch_containment(text)
        dst = os.path.join(OUT, rel)
        os.makedirs(os.path.dirname(dst), exist_ok=True)
        with open(dst, "w", encoding="utf-8", newline="\n") as fh:
            fh.write(text)
        print(f"{hashlib.sha256(text.encode()).hexdigest()}  final/{rel}")
    print("build audit91-anchor selesai dari basis audit90 final")


if __name__ == "__main__":
    main()
