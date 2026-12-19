<?php
// Audit92 staging: klien checkpoint off-host append-only untuk
// otoritas release. NOT RUN: belum diintegrasikan ke tree final
// dan tidak ada PHP di VM ini; protokolnya diuji lewat cermin
// Python (checkpoint_client.py + checkpoint_sink.py).
//
// Integrasi yang dirancang (di bawah lock otoritas tunggal):
// 1. Config wajib bila release_enabled=true:
//    "checkpoint": {"url": "https://<sink-host>", "key_file":
//    "/srv/authority/checkpoint.key" (0600 owner operator, di
//    luar webroot), "ca_file": "...", "timeout_seconds": 3}
//    Absen/tidak valid + release enabled = BLOCK (sekelas
//    journal_anchor_provisioned audit91). Rollback config+anchor
//    bersama bukan sumber trust: sink mempin authority_id+
//    genesis dan menolak fork/rollback; mematikan checkpoint
//    lewat config lama tidak menghapus riwayat sink dan gate
//    exact-tail tetap BLOCK sampai checkpoint menyusul.
// 2. Sebelum append kritis: paylist_checkpoint_assert_exact_tail
//    atas tail journal saat ini; gagal = BLOCK sebelum reservasi,
//    nol efek ekonomi.
// 3. Sesudah audit_append kritis (origin_reservation,
//    release_decision, release_outcome, handoff_hold_closed,
//    origin_takeover, authority_genesis) + anchor exact:
//    paylist_checkpoint_append(seq, head, kind) wajib ack persis
//    sebelum langkah berikut (apply ekonomi untuk reservasi;
//    release baru apa pun untuk outcome). Ack hilang = unknown:
//    ulangi (seq, head, kind) identik, sink dedupe; jangan
//    menyimpulkan sukses/gagal dari timeout.
// 4. Trusted record untuk anchor-recover/restore/backup diambil
//    dari GET /latest sink (terauntentikasi HMAC+TLS), bukan
//    atestasi operator semata; manifest backup wajib persis
//    latest sink saat backup atau BLOCK.

function paylist_checkpoint_kinds() {
    return ['authority_genesis', 'origin_reservation',
        'release_decision', 'release_outcome',
        'handoff_hold_closed', 'origin_takeover'];
}
function paylist_checkpoint_canonical($v) {
    if (is_array($v)) {
        $isList = array_keys($v) === range(0, count($v) - 1);
        if (!$isList) ksort($v);
        foreach ($v as $k => $x) $v[$k] = paylist_checkpoint_canonical($x);
    }
    return $v;
}
function paylist_checkpoint_config_ok(array $cfg) {
    $cp = $cfg['checkpoint'] ?? null;
    if (!is_array($cp)) return false;
    $url = (string)($cp['url'] ?? '');
    if (strpos($url, 'https://') !== 0) return false;
    foreach (['key_file', 'ca_file'] as $k) {
        $p = (string)($cp[$k] ?? '');
        if ($p === '' || $p[0] !== '/' || is_link($p) || !is_file($p)) return false;
        $st = @stat($p);
        if ($st === false || (($st['mode'] & 0077)) !== 0) return false;
    }
    $t = $cp['timeout_seconds'] ?? 3;
    return is_int($t) && $t >= 1 && $t <= 10;
}
// [status|null, body|null]; null = tak terbukti, pemanggil BLOCK.
function paylist_checkpoint_call(array $cfg, $method, $path, $payload) {
    $cp = $cfg['checkpoint'];
    $ch = curl_init(rtrim((string)$cp['url'], '/') . $path);
    if ($ch === false) return [null, null];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => (int)($cp['timeout_seconds'] ?? 3),
        CURLOPT_CONNECTTIMEOUT => (int)($cp['timeout_seconds'] ?? 3),
        CURLOPT_CAINFO => (string)$cp['ca_file'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CUSTOMREQUEST => $method,
    ]);
    if ($payload !== null) {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($json === false) { curl_close($ch); return [null, null]; }
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $body = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($body) || $status === 0) return [null, null];
    return [$status, $body];
}
function paylist_checkpoint_latest(array $cfg) {
    if (!paylist_checkpoint_config_ok($cfg)) return null;
    [$status, $body] = paylist_checkpoint_call($cfg, 'GET', '/latest', null);
    if ($status !== 200 || $body === null) return null;
    if (($body['authority_id'] ?? '') !== (string)$cfg['authority_id']
        || ($body['genesis_sha256'] ?? '')
            !== (string)$cfg['journal_identity']['genesis_sha256']
        || !is_int($body['seq'] ?? null)
        || preg_match('/^[0-9a-f]{64}$/', (string)($body['head_sha256'] ?? '')) !== 1) {
        return null;
    }
    return $body;
}
function paylist_checkpoint_assert_exact_tail(array $cfg, $tailSeq, $tailHead) {
    $last = paylist_checkpoint_latest($cfg);
    return $last !== null && $last['seq'] === (int)$tailSeq
        && $last['head_sha256'] === (string)$tailHead;
}
function paylist_checkpoint_append(array $cfg, $seq, $head, $kind) {
    if (!paylist_checkpoint_config_ok($cfg)
        || !in_array($kind, paylist_checkpoint_kinds(), true)
        || preg_match('/^[0-9a-f]{64}$/', (string)$head) !== 1) {
        return false;
    }
    $keyHex = trim((string)@file_get_contents((string)$cfg['checkpoint']['key_file']));
    if (preg_match('/^[0-9a-f]{64}$/', $keyHex) !== 1) return false;
    $req = ['v' => 1, 'authority_id' => (string)$cfg['authority_id'],
        'genesis_sha256' => (string)$cfg['journal_identity']['genesis_sha256'],
        'seq' => (int)$seq, 'head_sha256' => (string)$head, 'kind' => $kind];
    $canon = json_encode(paylist_checkpoint_canonical($req),
        JSON_UNESCAPED_SLASHES);
    if ($canon === false) return false;
    $req['hmac'] = hash_hmac('sha256', $canon, hex2bin($keyHex));
    [$status, $body] = paylist_checkpoint_call($cfg, 'POST', '/checkpoint', $req);
    return $status === 200 && $body !== null
        && ($body['seq'] ?? null) === (int)$seq
        && ($body['head_sha256'] ?? '') === (string)$head;
}
