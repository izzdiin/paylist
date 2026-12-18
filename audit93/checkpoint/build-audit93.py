#!/usr/bin/env python3
"""Audit93: terapkan integrasi checkpoint CAS + scan snapshot/
legacy ke release_authority.php kedua tree (identik) dan dispatch
--checkpoint-recover ke containment_release.php kedua tree.
Basis: merged-final audit92 takeover (authority d0b10db7)."""
import hashlib, pathlib, sys

BASE = pathlib.Path(__file__).resolve().parent
TREES = ["paylist", "bayarQR"]

def sub(src, old, new, label):
    if src.count(old) != 1:
        print("GAGAL anchor %s count=%d" % (label, src.count(old)))
        sys.exit(2)
    return src.replace(old, new)

HEADER = """<?php
// Audit93 checkpoint integrasi P0 staging (re-audit audit92
// 7842318680): checkpoint off-host CAS single-writer untuk
// SETIAP append journal termasuk receipt_check, di choke-point
// audit_append di bawah lock otoritas. Pre-gate latest sink
// persis tail sebelum append (nol efek ekonomi bila BLOCK);
// ack CAS prev seq/head/checkpoint wajib sesudah journal+anchor
// sebelum langkah berikut; ack hilang diulang identik (dedupe
// sink), gagal persisten = suffix tertunda, append baru BLOCK
// sampai --checkpoint-recover disabled operator memverifikasi
// rantai+divergensi lalu mendorong suffix berurutan + anchor.
// release_enabled=true tanpa config checkpoint valid = BLOCK.
// Scan divergensi: snapshot RO konsisten per DB + dedupe
// audit85-handoff ikut scan + marker legacy 85/86 BLOCK
// rekonsiliasi owner (tidak dihapus/di-replay). Produksi tidak
// disentuh, release OFF sampai provisi sink/principal + GO owner.
"""

CHECKPOINT_FUNCS = r'''
// --- Audit93 checkpoint off-host CAS (klien otoritas) ---
function paylist_checkpoint_kinds() {
    return ['authority_genesis', 'origin_reservation',
        'origin_takeover', 'release_decision', 'release_outcome',
        'receipt_check', 'handoff_hold_closed'];
}
function paylist_checkpoint_configured(array $cfg) {
    return !empty($cfg['_checkpoint_configured']);
}
// [ok, configured, errorNote|null]; dipanggil config() sesudah
// environment/trusted uid/gid terbaca. Config checkpoint yang
// ada tetapi tidak valid selalu BLOCK (tidak diabaikan diam).
function paylist_checkpoint_config_validate(array $cfg) {
    if (!array_key_exists('checkpoint', $cfg)) {
        return [true, false, null];
    }
    $cp = $cfg['checkpoint'];
    $bad = [false, true,
        'config checkpoint tidak valid (url https, key_file 0600/0640-grup-authority '
        . 'luar webroot, ca_file terpin, timeout 1..10) — release '
        . 'BLOCK fail-closed (audit93)'];
    if (!is_array($cp)) return $bad;
    $url = trim((string)($cp['url'] ?? ''));
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])) {
        return $bad;
    }
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $httpStaging = $scheme === 'http'
        && ($cfg['environment'] ?? '') === 'staging'
        && ($cp['allow_http_staging'] ?? null) === true;
    if ($scheme !== 'https' && !$httpStaging) return $bad;
    if (isset($cp['allow_http_staging'])
        && !is_bool($cp['allow_http_staging'])) return $bad;
    $keyFile = (string)($cp['key_file'] ?? '');
    if ($keyFile === '' || $keyFile[0] !== '/' || is_link($keyFile)
        || !is_file($keyFile)
        || !paylist_release_authority_parent_ok($keyFile,
            (int)$cfg['trusted_owner_uid'],
            (int)$cfg['trusted_group_gid'], true)) {
        return $bad;
    }
    $kst = @stat($keyFile);
    // Gabungan rerun audit93: aktor backup (uid berbeda, grup
    // authority sama) wajib bisa membaca kunci untuk append
    // takeover tercheckpoint; 0600 operator saja memblokirnya
    // (BLOCK_AUDIT). Terima 0600 pemilik tepercaya, atau 0640
    // grup authority terpin (disjoint grup web); bit grup
    // tulis/eksekusi dan bit other selalu ditolak.
    $kmode = $kst === false ? -1 : ((int)$kst['mode'] & 0777);
    $kuidOk = $kst !== false && in_array((int)$kst['uid'],
        [(int)$cfg['trusted_owner_uid'],
         paylist_release_authority_euid()], true);
    $kmodeOk = $kmode === 0600
        || ($kmode === 0640 && $kst !== false
            && (int)$kst['gid'] === (int)$cfg['trusted_group_gid']);
    if ($kst === false || !$kuidOk || !$kmodeOk) {
        return $bad;
    }
    $caFile = trim((string)($cp['ca_file'] ?? ''));
    if ($scheme === 'https') {
        if ($caFile === '' || !paylist_release_authority_ca_ok(
                $caFile, (int)$cfg['trusted_owner_uid'],
                (int)$cfg['trusted_group_gid'])) {
            return $bad;
        }
    } elseif ($caFile !== '') {
        return $bad;
    }
    $t = $cp['timeout_seconds'] ?? 3;
    if (!is_int($t) || $t < 1 || $t > 10) return $bad;
    return [true, true, null];
}
function paylist_checkpoint_key(array $cfg) {
    $keyHex = trim((string)@file_get_contents(
        (string)$cfg['checkpoint']['key_file']));
    return preg_match('/^[0-9a-f]{64}$/', $keyHex) === 1
        ? $keyHex : null;
}
function paylist_checkpoint_hmac($keyHex, array $body) {
    $canon = json_encode(paylist_release_journal_canonical($body),
        JSON_UNESCAPED_SLASHES);
    return $canon === false ? ''
        : hash_hmac('sha256', $canon, hex2bin($keyHex));
}
// [status|null, body|null]; null = transport unknown/tak terbukti.
function paylist_checkpoint_call(array $cfg, $method, $path,
                                 $payload, $headers = []) {
    $cp = $cfg['checkpoint'];
    $ch = curl_init(rtrim((string)$cp['url'], '/') . $path);
    if ($ch === false) return [null, null];
    $timeout = (int)($cp['timeout_seconds'] ?? 3);
    $opts = [CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_CUSTOMREQUEST => $method];
    if (strpos((string)$cp['url'], 'https://') === 0) {
        $opts[CURLOPT_CAINFO] = (string)$cp['ca_file'];
        $opts[CURLOPT_SSL_VERIFYPEER] = true;
        $opts[CURLOPT_SSL_VERIFYHOST] = 2;
    }
    $hdrs = $headers;
    if ($payload !== null) {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($json === false) { curl_close($ch); return [null, null]; }
        $opts[CURLOPT_POSTFIELDS] = $json;
        $hdrs[] = 'Content-Type: application/json';
    }
    if ($hdrs) $opts[CURLOPT_HTTPHEADER] = $hdrs;
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $body = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($body) || $status === 0) return [null, null];
    return [$status, $body];
}
// [latest|null, errorNote|null, emptyBool]; latest terverifikasi
// HMAC dua arah. empty hanya terbukti bila sink menjawab 409
// bertanda sah (jalur recovery genesis).
function paylist_checkpoint_latest(array $cfg) {
    if (!paylist_checkpoint_configured($cfg)) {
        return [null, 'checkpoint belum terkonfigurasi — BLOCK (audit93)', false];
    }
    $keyHex = paylist_checkpoint_key($cfg);
    if ($keyHex === null) {
        return [null, 'kunci checkpoint tidak terbaca valid — BLOCK (audit93)', false];
    }
    $status = null; $body = null; $ts = 0;
    for ($i = 0; $i < 3; $i++) {
        $ts = time();
        $auth = paylist_checkpoint_hmac($keyHex, [
            'op' => 'latest',
            'authority_id' => (string)$cfg['authority_id'],
            'genesis_sha256' =>
                (string)$cfg['journal_identity']['genesis_sha256'],
            'ts' => $ts]);
        [$status, $body] = paylist_checkpoint_call($cfg, 'GET',
            '/latest', null,
            ['X-CP-Ts: ' . $ts, 'X-CP-Auth: ' . $auth]);
        if ($status !== null) break;
    }
    if ($status === null || $body === null) {
        return [null, 'sink checkpoint tak terjangkau/ack hilang — BLOCK fail-closed (audit93)', false];
    }
    $signed = ['authority_id' => $body['authority_id'] ?? null,
        'genesis_sha256' => $body['genesis_sha256'] ?? null,
        'seq' => $body['seq'] ?? null,
        'head_sha256' => $body['head_sha256'] ?? null,
        'kind' => $body['kind'] ?? null,
        'checkpoint_sha256' => $body['checkpoint_sha256'] ?? null,
        'ts' => $body['ts'] ?? null];
    if (($body['authority_id'] ?? '') !== (string)$cfg['authority_id']
        || ($body['genesis_sha256'] ?? '')
            !== (string)$cfg['journal_identity']['genesis_sha256']
        || ($body['ts'] ?? null) !== $ts
        || !hash_equals(paylist_checkpoint_hmac($keyHex, $signed),
            (string)($body['hmac'] ?? ''))) {
        return [null, 'respons latest sink tidak terautentikasi HMAC persis authority/genesis — BLOCK (audit93)', false];
    }
    if ($status === 409
        && ($body['error'] ?? '') === 'BLOCK_CHECKPOINT_EMPTY') {
        return [null, 'sink checkpoint kosong, genesis belum tercheckpoint — BLOCK sampai checkpoint-recover disabled (audit93)', true];
    }
    if ($status !== 200 || !is_int($body['seq'] ?? null)
        || preg_match('/^[0-9a-f]{64}$/',
            (string)($body['head_sha256'] ?? '')) !== 1
        || preg_match('/^[0-9a-f]{64}$/',
            (string)($body['checkpoint_sha256'] ?? '')) !== 1
        || !in_array($body['kind'] ?? '',
            paylist_checkpoint_kinds(), true)) {
        return [null, 'latest sink checkpoint tidak valid (' . (string)($body['error'] ?? $status) . ') — BLOCK (audit93)', false];
    }
    return [$body, null, false];
}
// [latest|null, errorNote|null] pre-gate exact tail journal.
function paylist_checkpoint_assert_exact_tail(array $cfg,
                                              array $records) {
    $tail = $records[count($records) - 1];
    [$latest, $err] = paylist_checkpoint_latest($cfg);
    if ($latest === null) return [null, $err];
    if ((int)$latest['seq'] !== (int)$tail['seq']
        || (string)$latest['head_sha256']
            !== (string)$tail['record_sha256']
        || (string)$latest['kind'] !== (string)$tail['kind']) {
        return [null, 'latest sink seq ' . (int)$latest['seq']
            . ' tidak persis tail journal seq ' . (int)$tail['seq']
            . ' (suffix tertunda/fork/rollback) — BLOCK sebelum '
            . 'append/efek ekonomi; pulihkan hanya '
            . '--checkpoint-recover release_enabled=false (audit93)'];
    }
    return [$latest, null];
}
// Checkpoint satu record journal dengan CAS prev persis.
// Transport unknown diulang identik maks 3x (dedupe sink);
// 409/500 definitif langsung false (suffix tertunda).
function paylist_checkpoint_append_record(array $cfg, array $record,
        $prevSeq, $prevHead, $prevCheckpoint) {
    $keyHex = paylist_checkpoint_key($cfg);
    if ($keyHex === null
        || !in_array($record['kind'] ?? '',
            paylist_checkpoint_kinds(), true)) {
        return false;
    }
    $req = ['v' => 2,
        'authority_id' => (string)$cfg['authority_id'],
        'genesis_sha256' =>
            (string)$cfg['journal_identity']['genesis_sha256'],
        'seq' => (int)$record['seq'],
        'head_sha256' => (string)$record['record_sha256'],
        'kind' => (string)$record['kind'],
        'prev_seq' => (int)$prevSeq,
        'prev_head_sha256' => (string)$prevHead,
        'prev_checkpoint_sha256' => (string)$prevCheckpoint];
    $req['hmac'] = paylist_checkpoint_hmac($keyHex, $req);
    for ($i = 0; $i < 3; $i++) {
        [$status, $body] = paylist_checkpoint_call($cfg, 'POST',
            '/checkpoint', $req);
        if ($status === null) continue;
        if ($status !== 200 || $body === null) return false;
        $signed = ['ack' => $body['ack'] ?? null,
            'seq' => $body['seq'] ?? null,
            'head_sha256' => $body['head_sha256'] ?? null,
            'checkpoint_sha256' => $body['checkpoint_sha256'] ?? null,
            'prev_checkpoint_sha256' =>
                $body['prev_checkpoint_sha256'] ?? null];
        return in_array($body['ack'] ?? '',
                ['appended', 'duplicate'], true)
            && ($body['seq'] ?? null) === (int)$record['seq']
            && ($body['head_sha256'] ?? '')
                === (string)$record['record_sha256']
            && ($body['prev_checkpoint_sha256'] ?? '')
                === (string)$prevCheckpoint
            && preg_match('/^[0-9a-f]{64}$/',
                (string)($body['checkpoint_sha256'] ?? '')) === 1
            && hash_equals(paylist_checkpoint_hmac($keyHex, $signed),
                (string)($body['hmac'] ?? ''));
    }
    return false;
}
// Audit93 recovery suffix tertunda: HANYA CLI operator,
// release_enabled=false, di bawah lock otoritas. Verifikasi
// rantai journal penuh + divergensi DB, latest sink wajib
// persis prefix journal (atau kosong untuk genesis), dorong
// suffix berurutan CAS, perbaiki anchor, verifikasi exact.
// Ancestry/freshness tak terbukti = BLOCK, artefak dipreservasi,
// nol kredit baru, tidak enable.
function paylist_release_authority_checkpoint_recover($actor) {
    $out = ['ok' => false, 'applied' => false, 'note' => '',
        'read_only' => false];
    [$cfg, $err] = paylist_release_authority_config(
        ['allow_disabled' => true]);
    if ($cfg === null) {
        $out['note'] = $err;
        $out['authority_decision'] = 'BLOCK_DISABLED';
        return $out;
    }
    if (!empty($cfg['_release_enabled'])) {
        $out['note'] = 'checkpoint-recover hanya release_enabled=false (hentikan release dulu) — BLOCK, journal/anchor/sink tidak disentuh (audit93)';
        $out['authority_decision'] = 'BLOCK_CHECKPOINT_RECOVER';
        return $out;
    }
    if (!paylist_checkpoint_configured($cfg)) {
        $out['note'] = 'checkpoint belum terkonfigurasi terpin owner — recovery BLOCK, provisi sink+kunci wajib dulu (audit93)';
        $out['authority_decision'] = 'BLOCK_CHECKPOINT_RECOVER';
        return $out;
    }
    [$okA, $errA, $decA] = paylist_release_journal_actor_ok(
        $cfg, $actor, true);
    if (!$okA) {
        $out['note'] = $errA;
        $out['authority_decision'] = $decA;
        return $out;
    }
    [$lockFh, $waitMs, $lockErr] =
        paylist_release_authority_lock($cfg);
    if ($lockFh === null) {
        $out['note'] = $lockErr;
        $out['authority_decision'] = 'BLOCK_LOCK_BUSY';
        return $out;
    }
    try {
        [$cfg2] = paylist_release_authority_config(
            ['allow_disabled' => true]);
        if ($cfg2 === null || $cfg2['_digest'] !== $cfg['_digest']
            || !empty($cfg2['_release_enabled'])
            || !paylist_checkpoint_configured($cfg2)) {
            $out['note'] = 'config berubah/release aktif/checkpoint hilang di bawah lock — checkpoint-recover BLOCK (audit93)';
            $out['authority_decision'] = 'BLOCK_CONFIG_CHANGED';
            return $out;
        }
        $cfg = $cfg2;
        [$records, $rerr] = paylist_release_authority_audit_read(
            $cfg, 'reconcile');
        if ($rerr !== null) {
            $out['note'] = $rerr;
            $out['authority_decision'] = 'BLOCK_JOURNAL';
            return $out;
        }
        $tail = $records[count($records) - 1];
        [$status, $anchor, $statusErr] =
            paylist_release_journal_anchor_status($cfg, $records);
        $out['anchor_status_before'] = $status;
        $out['seq'] = (int)$tail['seq'];
        $out['head_sha256'] = (string)$tail['record_sha256'];
        $out['release_enabled'] = false;
        if ($status === 'ahead' || $status === 'diverged') {
            $out['note'] = $statusErr;
            $out['authority_decision'] = 'BLOCK_JOURNAL_STALE';
            return $out;
        }
        [$divDec, $divNote, $divStats] =
            paylist_release_authority_journal_db_divergence_records(
                $cfg, $records);
        $out['journal_scan'] = $divStats;
        if ($divDec !== null) {
            $out['note'] = $divNote
                . ' — checkpoint-recover BLOCK tanpa mendorong suffix (audit93)';
            $out['authority_decision'] = $divDec;
            return $out;
        }
        [$latest, $lerr, $empty] = paylist_checkpoint_latest($cfg);
        if ($latest === null && !$empty) {
            $out['note'] = $lerr;
            $out['authority_decision'] = 'BLOCK_CHECKPOINT';
            return $out;
        }
        $startSeq = 0;
        $prevSeq = -1;
        $prevHead = str_repeat('0', 64);
        $prevCp = str_repeat('0', 64);
        if (!$empty) {
            $lseq = (int)$latest['seq'];
            if ($lseq > (int)$tail['seq']
                || (string)$records[$lseq]['record_sha256']
                    !== (string)$latest['head_sha256']
                || (string)$records[$lseq]['kind']
                    !== (string)$latest['kind']) {
                $out['note'] = 'latest sink seq ' . $lseq
                    . ' bukan prefix persis journal seq '
                    . (int)$tail['seq']
                    . ' (fork/di depan/cabang) — BLOCK, artefak '
                    . 'dipreservasi, rekonsiliasi owner wajib (audit93)';
                $out['authority_decision'] = 'BLOCK_CHECKPOINT';
                return $out;
            }
            $startSeq = $lseq + 1;
            $prevSeq = $lseq;
            $prevHead = (string)$latest['head_sha256'];
            $prevCp = (string)$latest['checkpoint_sha256'];
        }
        $out['checkpoint_seq_before'] = $prevSeq;
        $pushed = 0;
        for ($i = $startSeq; $i < count($records); $i++) {
            $rec = $records[$i];
            if (!paylist_checkpoint_append_record($cfg, $rec,
                    $prevSeq, $prevHead, $prevCp)) {
                $out['note'] = 'dorong suffix checkpoint gagal pada seq '
                    . (int)$rec['seq'] . ' sesudah ' . $pushed
                    . ' record ter-ack — BLOCK, suffix sisa tetap '
                    . 'tertunda, ulangi checkpoint-recover disabled '
                    . 'yang sama sesudah sebab diperbaiki (audit93)';
                $out['authority_decision'] = 'BLOCK_CHECKPOINT';
                $out['checkpoint_pushed'] = $pushed;
                return $out;
            }
            // Ack terverifikasi; checkpoint hash record ini
            // diambil dari latest untuk CAS berikutnya.
            [$now, $nerr] = paylist_checkpoint_latest($cfg);
            if ($now === null
                || (int)$now['seq'] !== (int)$rec['seq']
                || (string)$now['head_sha256']
                    !== (string)$rec['record_sha256']) {
                $out['note'] = 'latest sink sesudah ack seq '
                    . (int)$rec['seq'] . ' tidak persis — BLOCK (audit93)';
                $out['authority_decision'] = 'BLOCK_CHECKPOINT';
                $out['checkpoint_pushed'] = $pushed;
                return $out;
            }
            $prevSeq = (int)$rec['seq'];
            $prevHead = (string)$rec['record_sha256'];
            $prevCp = (string)$now['checkpoint_sha256'];
            $pushed++;
        }
        $out['checkpoint_pushed'] = $pushed;
        if ($status !== 'exact') {
            if ($status === 'corrupt') {
                $anchorPath =
                    paylist_release_journal_anchor_path($cfg);
                $quar = $anchorPath . '.corrupt-'
                    . date('YmdHis') . '-' . getmypid();
                if (file_exists($quar) || is_link($quar)
                    || !@rename($anchorPath, $quar)
                    || !paylist_release_authority_fsync_dir(
                        dirname($anchorPath))) {
                    $out['note'] = 'karantina anchor korup gagal — checkpoint-recover BLOCK, suffix sudah tercheckpoint, anchor dipreservasi (audit93)';
                    $out['authority_decision'] =
                        'BLOCK_CHECKPOINT_RECOVER';
                    return $out;
                }
                $out['anchor_quarantine_path'] = $quar;
            }
            $prov = ['anchor_established_via' =>
                    'checkpoint-recover',
                'anchor_established_by' => trim((string)$actor),
                'anchor_established_at' => date('Y-m-d H:i:s'),
                'trusted_recorded_seq' => (int)$tail['seq'],
                'trusted_recorded_head_sha256' =>
                    (string)$tail['record_sha256']];
            if (!paylist_release_journal_anchor_write(
                    $cfg, $records, $prov)) {
                $out['note'] = 'tulis anchor sesudah suffix tercheckpoint gagal — BLOCK, ulangi checkpoint-recover disabled yang sama (audit93)';
                $out['authority_decision'] =
                    'BLOCK_CHECKPOINT_RECOVER';
                return $out;
            }
        }
        [$vLatest, $vErr] = paylist_checkpoint_assert_exact_tail(
            $cfg, $records);
        [$vStatus] = paylist_release_journal_anchor_status(
            $cfg, $records);
        if ($vLatest === null || $vStatus !== 'exact') {
            $out['note'] = 'verifikasi akhir checkpoint/anchor tidak exact — BLOCK, release tetap disabled (audit93)';
            $out['authority_decision'] = 'BLOCK_CHECKPOINT_RECOVER';
            return $out;
        }
        $out['ok'] = true;
        $out['checkpoint_seq'] = (int)$vLatest['seq'];
        $out['checkpoint_head_sha256'] =
            (string)$vLatest['head_sha256'];
        $out['checkpoint_sha256'] =
            (string)$vLatest['checkpoint_sha256'];
        $out['anchor_status'] = 'exact';
        $out['note'] = 'suffix checkpoint tertunda pulih berurutan CAS '
            . $pushed . ' record, anchor+latest sink persis tail '
            . 'journal; reconcile read-only lulus + keputusan '
            . 'enable owner terpisah wajib, release tetap disabled (audit93)';
        return $out;
    } finally {
        paylist_release_authority_unlock($lockFh);
    }
}
'''

def patch_authority(src):
    src = sub(src, "<?php\n", HEADER, "header")
    # Config gate checkpoint sebelum _environment ditetapkan.
    src = sub(src,
        "    $cfg['_environment'] = $environment;\n",
        "    // Audit93: checkpoint wajib valid bila release enabled;\n"
        "    // config checkpoint ada-tetapi-invalid selalu BLOCK.\n"
        "    [$cpOk, $cpConfigured, $cpErr] =\n"
        "        paylist_checkpoint_config_validate($cfg);\n"
        "    if (!$cpOk) return [null, $cpErr];\n"
        "    if (($cfg['release_enabled'] ?? null) === true\n"
        "        && !$cpConfigured && empty($opts['allow_disabled'])) {\n"
        "        return [null, 'checkpoint off-host belum terkonfigurasi terpin owner — release_enabled=true BLOCK sampai sink CAS terprovisi + genesis tercheckpoint (audit93)'];\n"
        "    }\n"
        "    $cfg['_checkpoint_configured'] = $cpConfigured;\n"
        "    $cfg['_environment'] = $environment;\n",
        "config-checkpoint")
    # Fungsi checkpoint sebelum audit_append.
    src = sub(src,
        "// Append JSONL durabel berantai:",
        CHECKPOINT_FUNCS.strip() + "\n\n// Append JSONL durabel berantai:",
        "checkpoint-funcs")
    # audit_append: kind + checkpoint wajib + pre-gate + ack.
    src = sub(src,
        "function paylist_release_authority_audit_append(array $cfg, array $record) {\n"
        "    if (!function_exists('fsync')) return false;\n",
        "function paylist_release_authority_audit_append(array $cfg, array $record) {\n"
        "    if (!function_exists('fsync')) return false;\n"
        "    // Audit93: setiap append journal (termasuk receipt_check)\n"
        "    // tercheckpoint; tanpa config checkpoint append BLOCK.\n"
        "    if (!paylist_checkpoint_configured($cfg)\n"
        "        || !in_array($record['kind'] ?? '',\n"
        "            paylist_checkpoint_kinds(), true)) {\n"
        "        return false;\n"
        "    }\n",
        "append-kind")
    src = sub(src,
        "    [$records, $err] = paylist_release_authority_audit_read($cfg);\n"
        "    if ($err !== null) return false;\n"
        "    $tail = $records[count($records) - 1];\n",
        "    [$records, $err] = paylist_release_authority_audit_read($cfg);\n"
        "    if ($err !== null) return false;\n"
        "    $tail = $records[count($records) - 1];\n"
        "    // Audit93 pre-gate: latest sink persis tail sebelum\n"
        "    // append; suffix tertunda/fork/sink mati = BLOCK nol\n"
        "    // append baru, nol efek ekonomi sesudahnya.\n"
        "    [$cpLatest, $cpErr] =\n"
        "        paylist_checkpoint_assert_exact_tail($cfg, $records);\n"
        "    if ($cpLatest === null) return false;\n",
        "append-pregate")
    src = sub(src,
        "    $records[] = $record;\n"
        "    return paylist_release_journal_anchor_write($cfg, $records);\n"
        "}\n",
        "    $records[] = $record;\n"
        "    if (!paylist_release_journal_anchor_write($cfg, $records)) {\n"
        "        return false;\n"
        "    }\n"
        "    // Audit93: ack checkpoint CAS record baru wajib sebelum\n"
        "    // langkah berikut (apply ekonomi untuk reservasi/\n"
        "    // decision; release baru untuk outcome). Gagal persisten\n"
        "    // = record durabel suffix tertunda, append berikutnya\n"
        "    // BLOCK pre-gate sampai checkpoint-recover disabled.\n"
        "    return paylist_checkpoint_append_record($cfg, $record,\n"
        "        (int)$tail['seq'], (string)$tail['record_sha256'],\n"
        "        (string)$cpLatest['checkpoint_sha256']);\n"
        "}\n",
        "append-ack")
    # Backup: latest sink persis tail wajib bila terkonfigurasi.
    src = sub(src,
        "        $tail = $records[count($records) - 1];\n"
        "        $fh = @fopen($dest, 'xb');\n",
        "        $tail = $records[count($records) - 1];\n"
        "        // Audit93: manifest backup hanya dari tail yang\n"
        "        // persis latest sink checkpoint (freshness off-host).\n"
        "        $cpLatest93 = null;\n"
        "        if (paylist_checkpoint_configured($cfg)) {\n"
        "            [$cpLatest93, $cpErr93] =\n"
        "                paylist_checkpoint_assert_exact_tail($cfg, $records);\n"
        "            if ($cpLatest93 === null) {\n"
        "                $out['note'] = $cpErr93 . ' — backup BLOCK (audit93)';\n"
        "                $out['authority_decision'] = 'BLOCK_CHECKPOINT';\n"
        "                return $out;\n"
        "            }\n"
        "        }\n"
        "        $fh = @fopen($dest, 'xb');\n",
        "backup-gate")
    src = sub(src,
        "            'trusted_record' => ['seq' => (int)$tail['seq'],\n"
        "                'head_sha256' => (string)$tail['record_sha256'],\n"
        "                'source' => 'journal_backup_manifest']];\n",
        "            'trusted_record' => ['seq' => (int)$tail['seq'],\n"
        "                'head_sha256' => (string)$tail['record_sha256'],\n"
        "                'source' => 'journal_backup_manifest'],\n"
        "            'checkpoint_sha256' => $cpLatest93 !== null\n"
        "                ? (string)$cpLatest93['checkpoint_sha256'] : null];\n",
        "backup-manifest")
    # Reconcile: checkpoint exact wajib bila terkonfigurasi/enabled.
    src = sub(src,
        "        if ($status !== 'exact') {\n"
        "            $out['note'] = $statusErr\n"
        "                . ' Scan divergensi lulus tetapi tidak membuktikan freshness; anchor TIDAK ditulis reconcile read-only (audit91)';\n"
        "            $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;\n"
        "        }\n"
        "        $out['ok'] = true;\n",
        "        if ($status !== 'exact') {\n"
        "            $out['note'] = $statusErr\n"
        "                . ' Scan divergensi lulus tetapi tidak membuktikan freshness; anchor TIDAK ditulis reconcile read-only (audit91)';\n"
        "            $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;\n"
        "        }\n"
        "        // Audit93: latest sink wajib persis tail; suffix\n"
        "        // tertunda = BLOCK sampai checkpoint-recover disabled.\n"
        "        $out['checkpoint_configured'] =\n"
        "            paylist_checkpoint_configured($cfg);\n"
        "        if (!empty($cfg['_release_enabled'])\n"
        "            && !paylist_checkpoint_configured($cfg)) {\n"
        "            $out['note'] = 'release enabled tanpa checkpoint off-host terkonfigurasi — BLOCK (audit93)';\n"
        "            $out['authority_decision'] = 'BLOCK_CHECKPOINT';\n"
        "            return $out;\n"
        "        }\n"
        "        if (paylist_checkpoint_configured($cfg)) {\n"
        "            [$cpLatest93, $cpErr93] =\n"
        "                paylist_checkpoint_assert_exact_tail($cfg, $records);\n"
        "            if ($cpLatest93 === null) {\n"
        "                $out['note'] = $cpErr93;\n"
        "                $out['authority_decision'] = 'BLOCK_CHECKPOINT';\n"
        "                return $out;\n"
        "            }\n"
        "            $out['checkpoint_seq'] = (int)$cpLatest93['seq'];\n"
        "            $out['checkpoint_sha256'] =\n"
        "                (string)$cpLatest93['checkpoint_sha256'];\n"
        "        }\n"
        "        $out['ok'] = true;\n",
        "reconcile-checkpoint")
    # Scan: snapshot RO konsisten per DB.
    src = sub(src,
        "        try {\n"
        "            $tb = paylist_release_authority_tables($cfg, $billing);\n",
        "        try {\n"
        "            // Audit93: snapshot RO konsisten per DB (sesi RO\n"
        "            // terverifikasi billing_conn); seluruh COUNT +\n"
        "            // paging marker/ops billing ini satu snapshot\n"
        "            // InnoDB. Lintas DB tidak atomik: pemanggil\n"
        "            // memegang lock otoritas, marker hanya ditulis\n"
        "            // writer otoritas (trigger eksklusif + grant\n"
        "            // notify tanpa tulis marker/ops, audit93);\n"
        "            // snapshot sendiri tidak diklaim memblokir\n"
        "            // mutasi tak sah konkuren. Sukses COMMIT\n"
        "            // eksplisit; divergensi menutup koneksi = rollback\n"
        "            // RO implisit; exception rollback eksplisit.\n"
        "            if (!$conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')\n"
        "                || !$conn->query('START TRANSACTION WITH CONSISTENT SNAPSHOT')) {\n"
        "                throw new RuntimeException('snapshot RO konsisten gagal dimulai');\n"
        "            }\n"
        "            $tb = paylist_release_authority_tables($cfg, $billing);\n",
        "scan-snapshot")
    src = sub(src,
        "                . \" OR dedupe_key LIKE 'audit87-handoff:%'\"\n"
        "                . \" OR dedupe_key LIKE 'audit86-handoff:%')\";\n",
        "                . \" OR dedupe_key LIKE 'audit87-handoff:%'\"\n"
        "                . \" OR dedupe_key LIKE 'audit86-handoff:%'\"\n"
        "                . \" OR dedupe_key LIKE 'audit85-handoff:%')\";\n",
        "scan-dedupe85")
    # Scan: marker legacy 85/86 BLOCK rekonsiliasi owner.
    src = sub(src,
        "                    $note = (string)($row['apply_note'] ?? '');\n"
        "                    $markers = 0;\n",
        "                    $note = (string)($row['apply_note'] ?? '');\n"
        "                    // Audit93: marker legacy 85/86 (note/dedupe/\n"
        "                    // payload) = rekonsiliasi owner tertunda,\n"
        "                    // BLOCK divergensi; tidak dihapus/di-replay/\n"
        "                    // diberkati scan walau hash ada di journal.\n"
        "                    $payloadRaw93 = (string)($row['payload_json'] ?? '');\n"
        "                    if (preg_match('/^audit(85|86) handoff-closed:/', $note) === 1\n"
        "                        || preg_match('/^audit(85|86)-handoff:/', (string)$row['dedupe_key']) === 1\n"
        "                        || strpos($payloadRaw93, 'audit85_handoff') !== false\n"
        "                        || strpos($payloadRaw93, 'audit86_handoff') !== false) {\n"
        "                        $conn->close();\n"
        "                        return $diverged(\"marker legacy 85/86 billing '$billing' log \" . (int)$row['id'] . \" rekonsiliasi owner tertunda sebelum enable\");\n"
        "                    }\n"
        "                    $markers = 0;\n",
        "scan-legacy")
    # Scan catch rollback + commit sukses.
    src = sub(src,
        "        } catch (Throwable $e) {\n"
        "            try { $conn->close(); } catch (Throwable $i) {}\n"
        "            return ['BLOCK_UNVERIFIABLE', \"scan divergensi journal-DB billing '$billing' gagal — BLOCK fail-closed (audit90)\", $stats];\n"
        "        }\n"
        "        $conn->close();\n",
        "        } catch (Throwable $e) {\n"
        "            try { $conn->rollback(); } catch (Throwable $i) {}\n"
        "            try { $conn->close(); } catch (Throwable $i) {}\n"
        "            return ['BLOCK_UNVERIFIABLE', \"scan divergensi journal-DB billing '$billing' gagal — BLOCK fail-closed (audit90)\", $stats];\n"
        "        }\n"
        "        if (!$conn->commit()) {\n"
        "            $conn->close();\n"
        "            return ['BLOCK_UNVERIFIABLE', \"scan divergensi journal-DB billing '$billing' snapshot RO gagal COMMIT — BLOCK fail-closed (audit93)\", $stats];\n"
        "        }\n"
        "        $conn->close();\n",
        "scan-commit")
    return src

def patch_release(src):
    src = sub(src,
        "'journal-anchor-provision', 'journal-anchor-recover',",
        "'journal-anchor-provision', 'journal-anchor-recover', "
        "'checkpoint-recover',",
        "cli-opt")
    src = sub(src,
        "    || isset($opts['journal-anchor-provision'])\n"
        "    || isset($opts['journal-anchor-recover']);",
        "    || isset($opts['journal-anchor-provision'])\n"
        "    || isset($opts['journal-anchor-recover'])\n"
        "    || isset($opts['checkpoint-recover']);",
        "cli-journalmode")
    src = sub(src,
        "} elseif (isset($opts['journal-reconcile'])) {",
        "} elseif (isset($opts['checkpoint-recover'])) {\n"
        "    // Audit93: pulihkan suffix checkpoint tertunda, hanya\n"
        "    // operator CLI release_enabled=false (dicek otoritas).\n"
        "    $res = paylist_release_authority_checkpoint_recover(\n"
        "        (string)($opts['actor'] ?? ''));\n"
        "} elseif (isset($opts['journal-reconcile'])) {",
        "cli-dispatch")
    return src

hashes = {}
for tree in TREES:
    p = BASE / "merged-final" / tree / "release_authority.php"
    out = patch_authority(p.read_text())
    p.write_text(out)
    hashes[tree + "/release_authority.php"] = \
        hashlib.sha256(out.encode()).hexdigest()
    p2 = BASE / "merged-final" / tree / "containment_release.php"
    out2 = patch_release(p2.read_text())
    p2.write_text(out2)
    hashes[tree + "/containment_release.php"] = \
        hashlib.sha256(out2.encode()).hexdigest()
for k, v in hashes.items():
    print(k, v)
assert hashes["paylist/release_authority.php"] == \
    hashes["bayarQR/release_authority.php"], "authority tidak identik"
print("authority kedua tree identik")
