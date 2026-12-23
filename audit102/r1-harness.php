<?php
// Audit102-R1 harness iso: reproduksi false-ACK audit101
// (mode=repro, kode+view lama) dan verifikasi perbaikan
// (mode=final, kode+delta baru). HTTP notify principal
// asli (db_config web = principal notify), validator lama
// operator via koneksi admin, validator notify via
// koneksi principal. Semua data sintetis iso.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_OFF);
$MODE = getenv('A102R1_MODE') ?: 'final';
$DBH = getenv('A102R1_DB_HOST');
$DBN = getenv('A102R1_DB_NAME');
$SECRET = getenv('A102R1_NOTIFY_SECRET');
function conn($user, $pass) {
    global $DBH, $DBN;
    $db = new mysqli($DBH, $user, $pass, $DBN);
    if ($db->connect_error) { fwrite(STDERR, "koneksi gagal $user\n"); exit(2); }
    $db->set_charset('utf8mb4');
    return $db;
}
$admin = conn(getenv('A102R1_ADMIN_USER'), getenv('A102R1_ADMIN_PW'));
$notify = conn(getenv('A102R1_NOTIFY_USER'), getenv('A102R1_NOTIFY_PW'));
require_once '/srv/a102r1/html/paylist/paylist_match.php';

$PASS = 0; $FAIL = 0;
function ck($name, $cond, $detail = '') {
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "PASS $name" . ($detail !== '' ? " [$detail]" : '') . "\n"; }
    else { $FAIL++; echo "FAIL $name" . ($detail !== '' ? " [$detail]" : '') . "\n"; }
}
function q1($db, $sql) {
    $res = $db->query($sql);
    if (!$res) return null;
    $row = $res->fetch_assoc(); $res->free();
    return $row;
}
function esc($db, $s) { return $db->real_escape_string((string)$s); }
$admin->query("DELETE FROM paylist_config");
$admin->query("INSERT INTO paylist_config (secret_hash) VALUES ('" . hash('sha256', $GLOBALS['SECRET']) . "')");

$SEQ = 0;
function scenario($admin, $opts = []) {
    global $SEQ;
    $SEQ++;
    $settled = !empty($opts['settled']);
    $target = $opts['target'] ?? '089900000101';
    $actor = $opts['actor'] ?? 'Izzudin';
    $evidence = $opts['evidence'] ?? ('bukti102r1-' . $SEQ . '-123456');
    $tagihan = $opts['tagihan'] ?? 100000;
    $kode = $opts['kode'] ?? 123;
    $amount = paylist_expected_nominal($tagihan, $kode);
    $idtrx = $opts['idtrx'] ?? ('A102R1-' . $SEQ);
    $pidSql = isset($opts['payment_id']) ? (int)$opts['payment_id'] . ',' : '';
    $pidCol = isset($opts['payment_id']) ? 'id,' : '';
    $status = $settled ? 'PAID' : 'UNPAID';
    $admin->query("INSERT INTO payment ($pidCol id_pelanggan, nama_pelanggan, tagihan, kode_unik, status, idtrx, layanan, waktu) VALUES ($pidSql '" . esc($admin, $target) . "', 'Sintetik R1', $tagihan, $kode, '$status', '" . esc($admin, $idtrx) . "', 'Internet', NOW())");
    $pid = isset($opts['payment_id']) ? (int)$opts['payment_id'] : (int)$admin->insert_id;
    $tuple = [
        'v' => 84, 'log_id' => 0, 'payment_id' => $pid,
        'target' => $target, 'amount' => $amount, 'actor' => $actor,
        'provider' => 'gopay', 'evidence_key' => $evidence,
        'paid_at' => date('Y-m-d H:i:s', time() - 3600),
        'paid_at_tz' => 'Asia/Jakarta', 'action' => 'manual-release',
        'candidates' => $opts['candidates'] ?? [$pid],
        'ledger_snapshot_ids' => $opts['snapshot'] ?? [9001, 9002],
    ];
    $payload = ['type' => 'payment', 'device' => 'g57-iso',
        'pkg' => 'com.gojek.gopay', 'title' => 'Pembayaran diterima',
        'text' => 'Rp ' . $amount . ' diterima', 'amount' => $amount,
        'notif_time' => '2026-12-19 10:00:00',
        'dedupe_key' => 'a102r1-' . $SEQ . '-' . bin2hex(random_bytes(4))];
    $admin->query("INSERT INTO paylist_log (device, source_pkg, amount, raw_title, raw_text, notif_time, dedupe_key, match_status, payload_json) VALUES ('g57-iso','com.gojek.gopay',$amount,'Pembayaran diterima','" . esc($admin, $payload['text']) . "','2026-12-19 10:00:00','" . $payload['dedupe_key'] . "','logged','" . esc($admin, json_encode($payload)) . "')");
    $logId = (int)$admin->insert_id;
    $tuple['log_id'] = $logId;
    $canon = paylist_release_tuple_canonical($tuple);
    $doc = ['kind' => 'paylist-release84', 'tuple' => $canon,
        'tuple_sha256' => paylist_release_tuple_hash($canon),
        'settlement' => $settled ? ['idtrx' => $idtrx] : null,
        'origin_hash' => str_repeat('a', 64)];
    if (isset($opts['stored_tuple'])) {
        // Tuple tersimpan apa adanya (mis. candidates tak
        // terurut/duplikat), hash tetap hash kanonisnya.
        $doc['tuple'] = array_merge($canon, $opts['stored_tuple']);
    }
    $note = paylist_release_tuple_note_from($canon);
    $applied = $settled ? "'" . date('Y-m-d H:i:s') . "'" : 'NULL';
    $admin->query("UPDATE paylist_log SET match_status='matched', matched_id_pelanggan='" . esc($admin, $target) . "', matched_id_payment=$pid, applied_at=$applied, apply_note='" . esc($admin, $note) . "' WHERE id=$logId");
    $key = paylist_release_tuple_operation_key($logId);
    $targetInt = preg_match('/^\d+$/', $target) && (float)$target <= 2147483647 ? (int)$target : 0;
    $state = $settled ? 'settled' : 'bound';
    $rc = $settled ? '200' : 'NULL';
    $opIdtrx = $settled ? "'" . esc($admin, $idtrx) . "'" : 'NULL';
    $admin->query("INSERT INTO paylist_manual_operations (operation_key_hash, account, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount) VALUES ('$key','warganet','" . esc($admin, $actor) . "',$pid,$targetInt,'$state',$rc,'" . esc($admin, json_encode($doc, JSON_UNESCAPED_SLASHES)) . "',$opIdtrx,$amount)");
    $admin->query("INSERT INTO paylist_evidence_bindings (evidence_key, log_id, target_id, action, bound_by) VALUES ('" . esc($admin, $evidence) . "',$logId,$pid,'manual-release','" . esc($admin, $actor) . "')");
    $consumed = $settled ? "'" . date('Y-m-d H:i:s') . "'" : 'NULL';
    $relIdtrx = $settled ? "'" . esc($admin, $idtrx) . "'" : 'NULL';
    $admin->query("INSERT INTO paylist_manual_releases (account, log_id, payment_id, evidence_key, bound_by, provider, amount, action, consumed_at, idtrx) VALUES ('warganet',$logId,$pid,'" . esc($admin, $evidence) . "','" . esc($admin, $actor) . "','gopay',$amount,'manual-release',$consumed,$relIdtrx)");
    if ($settled) {
        $admin->query("INSERT INTO pemasukan (idtrx, id_pelanggan, layanan, tagihan, tanggal_pembayaran, tipe_payment) VALUES ('" . esc($admin, $idtrx) . "','" . esc($admin, $target) . "','Internet',$tagihan,CURDATE(),'qris')");
    }
    return ['log_id' => $logId, 'payment_id' => $pid, 'idtrx' => $idtrx,
        'amount' => $amount, 'target' => $target, 'actor' => $actor,
        'evidence' => $evidence, 'tuple' => $canon, 'doc' => $doc,
        'note' => $note, 'payload' => $payload, 'key' => $key,
        'settled' => $settled];
}
function setDoc($admin, $sc, $doc) {
    $json = is_string($doc) ? $doc : json_encode($doc, JSON_UNESCAPED_SLASHES);
    $st = $admin->prepare("UPDATE paylist_manual_operations SET result_json=? WHERE operation_key_hash=?");
    $st->bind_param('ss', $json, $sc['key']);
    $st->execute(); $st->close();
}
function effects($admin, $sc) {
    $r = q1($admin, "SELECT (SELECT COUNT(*) FROM paylist_log) AS logs, (SELECT COUNT(*) FROM pemasukan WHERE idtrx='" . esc($admin, $sc['idtrx']) . "') AS ledger, (SELECT status FROM payment WHERE id=" . $sc['payment_id'] . ") AS pstatus, (SELECT apply_note FROM paylist_log WHERE id=" . $sc['log_id'] . ") AS note, (SELECT state FROM paylist_manual_operations WHERE operation_key_hash='" . $sc['key'] . "') AS ostate");
    return $r;
}
function httpDup($sc) {
    global $SECRET;
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'ignore_errors' => true, 'timeout' => 10,
        'header' => "Content-Type: application/json\r\nX-QRIS-Secret: $SECRET\r\n",
        'content' => json_encode($sc['payload']),
    ]]);
    $body = @file_get_contents('http://127.0.0.1:18729/paylist/notify.php', false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) $code = (int)$m[1];
    }
    return [$code, json_decode((string)$body, true), (string)$body];
}
function validateBoth($admin, $notify, $sc) {
    $phase = $sc['settled'] ? 'applied' : 'reserved';
    [$oldOk, $oldNote] = paylist_release_tuple_validate($admin, $sc['log_id'], null, $phase);
    [$newOk, $newNote] = paylist_notify_tuple_validate($notify, $sc['log_id'], $phase);
    return [$oldOk, $oldNote, $newOk, $newNote];
}
// Kasus mutasi: HTTP wajib $httpCode, notify wajib $newOk,
// validator lama wajib $oldOk (null = tidak diasertasi,
// dicatat), nol efek kedua selalu.
function mutationCase($admin, $notify, $name, $sc, $mutate, $httpCode, $newOk, $oldOk) {
    $mutate($admin, $sc);
    [$oOk, $oNote, $nOk, $nNote] = validateBoth($admin, $notify, $sc);
    $before = effects($admin, $sc);
    [$code, $body] = httpDup($sc);
    $after = effects($admin, $sc);
    $matchStatus = $body['match']['status'] ?? null;
    $ok = $code === $httpCode && $nOk === $newOk
        && ($oldOk === null || $oOk === $oldOk)
        && $before === $after;
    if ($httpCode === 200 && $sc['settled']) $ok = $ok && $matchStatus === 'matched';
    if ($httpCode === 200 && !$sc['settled']) $ok = $ok && $matchStatus === 'ambiguous';
    ck($name, $ok, "http=$code match=" . var_export($matchStatus, true)
        . " old=" . ($oOk ? 'ok' : 'reject') . " notify=" . ($nOk ? 'ok' : 'reject')
        . " efekSama=" . ($before === $after ? 'ya' : 'TIDAK')
        . ($nOk ? '' : ' notifyNote=' . $nNote));
}

if ($MODE === 'repro') {
    // Baseline sah + false-ACK lama (temuan R1).
    $sc = scenario($admin, ['settled' => true]);
    mutationCase($admin, $notify, 'REPRO baseline settled sah ACK200', $sc,
        function () {}, 200, true, true);
    $sc = scenario($admin, ['settled' => false]);
    mutationCase($admin, $notify, 'REPRO R1 candidates saja dimutasi hash utuh: lama reject, notify lama false-ACK200 reserved', $sc,
        function ($admin, $sc) {
            $doc = $sc['doc']; $doc['tuple']['candidates'] = [$sc['payment_id'], 999999];
            setDoc($admin, $sc, $doc);
        }, 200, true, false);
    $sc = scenario($admin, ['settled' => true]);
    mutationCase($admin, $notify, 'REPRO R1 ledger_snapshot_ids saja dimutasi hash utuh: lama reject, notify lama false-ACK200 settled', $sc,
        function ($admin, $sc) {
            $doc = $sc['doc']; $doc['tuple']['ledger_snapshot_ids'] = [424242];
            setDoc($admin, $sc, $doc);
        }, 200, true, false);
    echo "harness PASS=$PASS FAIL=$FAIL mode=repro\n";
    exit($FAIL === 0 ? 0 : 1);
}

// ================= mode final =================
// Positif
$sc = scenario($admin, ['settled' => false]);
mutationCase($admin, $notify, 'P1 reserved sah HTTP200 ambiguous candidates terverifikasi penuh', $sc,
    function () {}, 200, true, true);
$sc = scenario($admin, ['settled' => true]);
mutationCase($admin, $notify, 'P2 settled sah HTTP200 matched tepat satu ledger nol efek kedua', $sc,
    function () {}, 200, true, true);
[$code2] = httpDup($sc);
ck('P2b duplikat settled kedua tetap ACK200', $code2 === 200, "http=$code2");
// Aktor 64 + target 40 + payment/amount besar: catatan
// terpotong 255, prefix tuple_sha256 hilang, ACK tetap sah.
$longActor = str_repeat('A', 63) . 'é';
$longTarget = str_repeat('0', 39) . '1';
$sc = scenario($admin, ['settled' => true, 'actor' => $longActor,
    'target' => $longTarget, 'payment_id' => 2147483000,
    'tagihan' => 999999000, 'kode' => 999]);
ck('P3a catatan aktor/target panjang terpotong 255 tanpa prefix tuple utuh',
    mb_strlen($sc['note']) === 255
    && strpos($sc['note'], substr($sc['doc']['tuple_sha256'], 0, 32)) === false,
    'noteLen=' . mb_strlen($sc['note']));
mutationCase($admin, $notify, 'P3 settled aktor64 target40 HTTP200 (hash penuh, bukan catatan)', $sc,
    function () {}, 200, true, true);
// Unicode/escape di aktor + evidence_key.
$sc = scenario($admin, ['settled' => true,
    'actor' => "Siti é😀 \"x\" \\ / \u{2028}Z",
    'evidence' => 'bukti-é😀-123456']);
mutationCase($admin, $notify, 'P4 settled unicode/escape aktor+bukti HTTP200 byte-equivalence', $sc,
    function () {}, 200, true, true);
// Candidates/snapshot tersimpan tak terurut + duplikat.
$sc0 = scenario($admin, ['settled' => true]);
$sc = $sc0;
mutationCase($admin, $notify, 'P5 candidates/snapshot tak terurut duplikat tersimpan HTTP500 (notify lebih ketat bentuk kanonis)', $sc,
    function ($admin, $sc) {
        $doc = $sc['doc'];
        // Hash dokumen atas bentuk kanonis terurut unik;
        // bentuk tersimpan diubah urutan/duplikat saja.
        $doc['tuple']['candidates'] = [$sc['payment_id'], 777, $sc['payment_id'], 555];
        $doc['tuple']['ledger_snapshot_ids'] = [9002, 9001, 9002];
        $canon = paylist_release_tuple_canonical($doc['tuple']);
        $doc['tuple_sha256'] = paylist_release_tuple_hash($canon);
        // Catatan log wajib prefix hash kanonis baru.
        $note = paylist_release_tuple_note_from($canon);
        $admin->query("UPDATE paylist_log SET apply_note='" . esc($admin, $note) . "' WHERE id=" . $sc['log_id']);
        setDoc($admin, $sc, $doc);
    }, 500, false, true);

// Mutasi inti R1 kedua fase
foreach ([false, true] as $settled) {
    $fase = $settled ? 'settled' : 'reserved';
    $sc = scenario($admin, ['settled' => $settled]);
    mutationCase($admin, $notify, "M1 $fase candidates saja dimutasi hash utuh HTTP500 park", $sc,
        function ($admin, $sc) {
            $doc = $sc['doc']; $doc['tuple']['candidates'] = [$sc['payment_id'], 999999];
            setDoc($admin, $sc, $doc);
        }, 500, false, false);
    $sc = scenario($admin, ['settled' => $settled]);
    mutationCase($admin, $notify, "M2 $fase ledger_snapshot_ids saja dimutasi hash utuh HTTP500 park", $sc,
        function ($admin, $sc) {
            $doc = $sc['doc']; $doc['tuple']['ledger_snapshot_ids'] = [424242];
            setDoc($admin, $sc, $doc);
        }, 500, false, false);
    // Pulih persis sesudah mutasi candidates.
    $sc = scenario($admin, ['settled' => $settled]);
    $doc = $sc['doc']; $doc['tuple']['candidates'] = [111];
    setDoc($admin, $sc, $doc);
    [$c1] = httpDup($sc);
    setDoc($admin, $sc, $sc['doc']);
    [$c2] = httpDup($sc);
    ck("M3 $fase mutasi 500 lalu pulih persis ACK200", $c1 === 500 && $c2 === 200,
        "mutasi=$c1 pulih=$c2");
}
// Bentuk tuple invalid/hilang
$invalids = [
    'candidates hilang' => function ($doc) { unset($doc['tuple']['candidates']); return $doc; },
    'snapshot hilang' => function ($doc) { unset($doc['tuple']['ledger_snapshot_ids']); return $doc; },
    'candidates string' => function ($doc) { $doc['tuple']['candidates'] = 'x'; return $doc; },
    'candidates elemen string numerik sama (notify lebih ketat)' => function ($doc, $sc) { $doc['tuple']['candidates'] = [(string)$sc['payment_id']]; return $doc; },
    'candidates elemen 0' => function ($doc) { $doc['tuple']['candidates'] = [0]; return $doc; },
    'snapshot elemen negatif' => function ($doc) { $doc['tuple']['ledger_snapshot_ids'] = [-5]; return $doc; },
    'snapshot elemen float' => function ($doc) { $doc['tuple']['ledger_snapshot_ids'] = [9001.5]; return $doc; },
    'tuple kunci ekstra' => function ($doc) { $doc['tuple']['ekstra'] = 1; return $doc; },
    'dokumen kunci ekstra' => function ($doc) { $doc['ekstra'] = 1; return $doc; },
    'v=85' => function ($doc) { $doc['tuple']['v'] = 85; return $doc; },
    'paid_at_tz salah' => function ($doc) { $doc['tuple']['paid_at_tz'] = 'UTC'; return $doc; },
    'evidence_sha256 field salah (notify lebih ketat)' => function ($doc) { $doc['tuple']['evidence_sha256'] = str_repeat('b', 64); return $doc; },
    'kind salah' => function ($doc) { $doc['kind'] = 'lain'; return $doc; },
    'tuple_sha256 huruf besar' => function ($doc) { $doc['tuple_sha256'] = strtoupper($doc['tuple_sha256']); return $doc; },
    'tuple_sha256 salah' => function ($doc) { $doc['tuple_sha256'] = str_repeat('c', 64); return $doc; },
    'actor 65 char' => function ($doc) { $doc['tuple']['actor'] = str_repeat('A', 65); return $doc; },
    'paid_at spasi tepi' => function ($doc) { $doc['tuple']['paid_at'] = ' ' . $doc['tuple']['paid_at'] . ' '; return $doc; },
];
foreach ($invalids as $label => $fn) {
    $sc = scenario($admin, ['settled' => true]);
    mutationCase($admin, $notify, "I settled $label HTTP500", $sc,
        function ($admin, $sc) use ($fn) { setDoc($admin, $sc, $fn($sc['doc'], $sc)); },
        500, false, null);
}
// Target tipe angka (hash kanonis sama, notify ketat)
$sc = scenario($admin, ['settled' => true, 'target' => '12345678']);
mutationCase($admin, $notify, 'I settled target tipe angka HTTP500 (notify lebih ketat)', $sc,
    function ($admin, $sc) {
        $doc = $sc['doc']; $doc['tuple']['target'] = 12345678;
        setDoc($admin, $sc, $doc);
    }, 500, false, null);
// Duplikat kunci JSON mentah: candidates kedua berbeda.
$sc = scenario($admin, ['settled' => true]);
mutationCase($admin, $notify, 'I settled kunci candidates duplikat mentah HTTP500', $sc,
    function ($admin, $sc) {
        $raw = json_encode($sc['doc'], JSON_UNESCAPED_SLASHES);
        $raw = str_replace('"candidates":[' . $sc['payment_id'] . ']',
            '"candidates":[' . $sc['payment_id'] . '],"candidates":[999999]', $raw);
        setDoc($admin, $sc, $raw);
    }, 500, false, false);
// Lone surrogate mentah di aktor.
$sc = scenario($admin, ['settled' => true]);
mutationCase($admin, $notify, 'I settled lone surrogate aktor mentah HTTP500', $sc,
    function ($admin, $sc) {
        $raw = json_encode($sc['doc'], JSON_UNESCAPED_SLASHES);
        $raw = str_replace('"actor":"Izzudin"', '"actor":"Izzu\\ud800din"', $raw);
        setDoc($admin, $sc, $raw);
    }, 500, false, null);
// result_json rusak
$sc = scenario($admin, ['settled' => true]);
mutationCase($admin, $notify, 'I settled result_json bukan JSON HTTP500', $sc,
    function ($admin, $sc) { setDoc($admin, $sc, '{rusak'); },
    500, false, false);

// Settlement invalid/hilang
$settles = [
    'settlement hilang' => function ($doc) { unset($doc['settlement']); return $doc; },
    'settlement null saat settled' => function ($doc) { $doc['settlement'] = null; return $doc; },
    'settlement objek kosong' => function ($doc) { $doc['settlement'] = new stdClass(); return $doc; },
    'settlement idtrx salah' => function ($doc) { $doc['settlement'] = ['idtrx' => 'SALAH']; return $doc; },
    'settlement kunci ekstra' => function ($doc, $sc) { $doc['settlement'] = ['idtrx' => $sc['idtrx'], 'x' => 1]; return $doc; },
    'settlement string' => function ($doc) { $doc['settlement'] = 'x'; return $doc; },
];
foreach ($settles as $label => $fn) {
    $sc = scenario($admin, ['settled' => true]);
    mutationCase($admin, $notify, "S settled $label HTTP500", $sc,
        function ($admin, $sc) use ($fn) { setDoc($admin, $sc, $fn($sc['doc'], $sc)); },
        500, false, null);
}
$sc = scenario($admin, ['settled' => true, 'idtrx' => '12345678']);
mutationCase($admin, $notify, 'S settled settlement idtrx angka HTTP500 (notify lebih ketat)', $sc,
    function ($admin, $sc) {
        $doc = $sc['doc']; $doc['settlement'] = ['idtrx' => 12345678];
        setDoc($admin, $sc, $doc);
    }, 500, false, null);
foreach ([
    'settlement objek saat reserved' => function ($doc, $sc) { $doc['settlement'] = ['idtrx' => $sc['idtrx']]; return $doc; },
    'settlement objek kosong saat reserved' => function ($doc) { $doc['settlement'] = new stdClass(); return $doc; },
    'settlement string saat reserved (notify lebih ketat)' => function ($doc) { $doc['settlement'] = 'x'; return $doc; },
    'settlement hilang saat reserved' => function ($doc) { unset($doc['settlement']); return $doc; },
] as $label => $fn) {
    $sc = scenario($admin, ['settled' => false]);
    mutationCase($admin, $notify, "S reserved $label HTTP500", $sc,
        function ($admin, $sc) use ($fn) { setDoc($admin, $sc, $fn($sc['doc'], $sc)); },
        500, false, null);
}

// Binding/release/ops invalid/hilang
$sc = scenario($admin, ['settled' => true]);
mutationCase($admin, $notify, 'B settled binding hilang HTTP500', $sc,
    function ($admin, $sc) { $admin->query("DELETE FROM paylist_evidence_bindings WHERE log_id=" . $sc['log_id']); },
    500, false, false);
$sc = scenario($admin, ['settled' => false]);
mutationCase($admin, $notify, 'B reserved binding target salah HTTP500', $sc,
    function ($admin, $sc) { $admin->query("UPDATE paylist_evidence_bindings SET target_id=999999 WHERE log_id=" . $sc['log_id']); },
    500, false, false);
$sc = scenario($admin, ['settled' => true]);
mutationCase($admin, $notify, 'B settled binding ekstra log sama HTTP500', $sc,
    function ($admin, $sc) {
        $admin->query("INSERT INTO paylist_evidence_bindings (evidence_key, log_id, target_id, action, bound_by) VALUES ('bukti-ekstra-102r1'," . $sc['log_id'] . "," . $sc['payment_id'] . ",'manual-release','Izzudin')");
    }, 500, false, null);
$sc = scenario($admin, ['settled' => true]);
mutationCase($admin, $notify, 'B settled release hilang HTTP500', $sc,
    function ($admin, $sc) { $admin->query("DELETE FROM paylist_manual_releases WHERE log_id=" . $sc['log_id']); },
    500, false, false);
$sc = scenario($admin, ['settled' => true]);
mutationCase($admin, $notify, 'B settled release belum terkonsumsi HTTP500', $sc,
    function ($admin, $sc) { $admin->query("UPDATE paylist_manual_releases SET consumed_at=NULL WHERE log_id=" . $sc['log_id']); },
    500, false, false);
$sc = scenario($admin, ['settled' => false]);
mutationCase($admin, $notify, 'B reserved release sudah terkonsumsi HTTP500', $sc,
    function ($admin, $sc) { $admin->query("UPDATE paylist_manual_releases SET consumed_at=NOW() WHERE log_id=" . $sc['log_id']); },
    500, false, false);
$sc = scenario($admin, ['settled' => true]);
mutationCase($admin, $notify, 'O settled ops hilang HTTP500', $sc,
    function ($admin, $sc) { $admin->query("DELETE FROM paylist_manual_operations WHERE operation_key_hash='" . $sc['key'] . "'"); },
    500, false, false);
$sc = scenario($admin, ['settled' => false]);
mutationCase($admin, $notify, 'O reserved ops aktor beda HTTP500', $sc,
    function ($admin, $sc) { $admin->query("UPDATE paylist_manual_operations SET actor='OrangLain' WHERE operation_key_hash='" . $sc['key'] . "'"); },
    500, false, false);
$sc = scenario($admin, ['settled' => true]);
mutationCase($admin, $notify, 'O settled ops nominal beda HTTP500', $sc,
    function ($admin, $sc) { $admin->query("UPDATE paylist_manual_operations SET amount=amount+1 WHERE operation_key_hash='" . $sc['key'] . "'"); },
    500, false, false);
$sc = scenario($admin, ['settled' => false]);
mutationCase($admin, $notify, 'O reserved ops result_code terisi HTTP500', $sc,
    function ($admin, $sc) { $admin->query("UPDATE paylist_manual_operations SET result_code=200 WHERE operation_key_hash='" . $sc['key'] . "'"); },
    500, false, null);

// Byte-equivalence SQL vs PHP langsung via view principal
$edgeActors = [
    'Biasa', "Kutip \"dan\" \\ miring /", "Kontrol\x01\x08\x0c\x1f",
    "DEL\x7fAkhir", 'Émoji 😀🎉', 'Arab مرحبا', 'Cina 中文测试',
    "Baris\u{2028}Baru\u{2029}", 'Kombinasi e' . "\u{0301}",
    str_repeat('é', 64),
];
foreach ($edgeActors as $i => $actor) {
    $tuple = ['v' => 84, 'log_id' => 700000 + $i, 'payment_id' => 800000 + $i,
        'target' => '0899' . $i, 'amount' => 100823, 'actor' => $actor,
        'provider' => 'gopay', 'evidence_key' => 'bukti-edge-' . $i . '-123456',
        'paid_at' => date('Y-m-d H:i:s', time() - 3600),
        'paid_at_tz' => 'Asia/Jakarta', 'action' => 'manual-release',
        'candidates' => [800000 + $i, 5, 5, 3],
        'ledger_snapshot_ids' => [9, 7, 7]];
    $canon = paylist_release_tuple_canonical($tuple);
    $doc = ['kind' => 'paylist-release84', 'tuple' => $canon,
        'tuple_sha256' => paylist_release_tuple_hash($canon),
        'settlement' => null, 'origin_hash' => ''];
    $key = hash('sha256', 'a102r1-edge-' . $i);
    $st = $admin->prepare("INSERT INTO paylist_manual_operations (operation_key_hash, account, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount) VALUES (?, 'warganet', ?, ?, 0, 'bound', NULL, ?, NULL, 100823)");
    $actorCol = mb_substr($actor, 0, 64);
    $json = json_encode($doc, JSON_UNESCAPED_SLASHES);
    $pidE = 800000 + $i;
    $st->bind_param('ssis', $key, $actorCol, $pidE, $json);
    $st->execute(); $st->close();
    $row = q1($notify, "SELECT tuple_sha256, tuple_recomputed_sha256 FROM paylist_notify_tuple_status WHERE operation_key_hash='$key'");
    ck('E' . ($i + 1) . ' byte-equivalence hash SQL=PHP aktor edge',
        $row && $row['tuple_recomputed_sha256'] === $doc['tuple_sha256'],
        'php=' . substr($doc['tuple_sha256'], 0, 12) . ' sql=' . substr((string)($row['tuple_recomputed_sha256'] ?? 'NULL'), 0, 12));
}
// Array besar terurut acak deterministik
$big = range(1, 200); $shuffled = $big;
mt_srand(102); shuffle($shuffled);
$tuple = ['v' => 84, 'log_id' => 700999, 'payment_id' => 800999,
    'target' => '0899999', 'amount' => 100823, 'actor' => 'Izzudin',
    'provider' => 'gopay', 'evidence_key' => 'bukti-edge-big-123456',
    'paid_at' => date('Y-m-d H:i:s', time() - 3600),
    'paid_at_tz' => 'Asia/Jakarta', 'action' => 'manual-release',
    'candidates' => $shuffled, 'ledger_snapshot_ids' => array_reverse($big)];
$canon = paylist_release_tuple_canonical($tuple);
$doc = ['kind' => 'paylist-release84', 'tuple' => $canon,
    'tuple_sha256' => paylist_release_tuple_hash($canon),
    'settlement' => null, 'origin_hash' => ''];
$key = hash('sha256', 'a102r1-edge-big');
$st = $admin->prepare("INSERT INTO paylist_manual_operations (operation_key_hash, account, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount) VALUES (?, 'warganet', 'Izzudin', 800999, 0, 'bound', NULL, ?, NULL, 100823)");
$json = json_encode($doc, JSON_UNESCAPED_SLASHES);
$st->bind_param('ss', $key, $json); $st->execute(); $st->close();
$t0 = microtime(true);
$row = q1($notify, "SELECT tuple_recomputed_sha256 FROM paylist_notify_tuple_status WHERE operation_key_hash='$key'");
$ms = (int)((microtime(true) - $t0) * 1000);
ck('E11 array 200 elemen hash SQL=PHP', $row && $row['tuple_recomputed_sha256'] === $doc['tuple_sha256'], "ms=$ms");

// Privilege principal: mentah ditolak, fungsi langsung
// ditolak, view hanya hash/field non-bukti.
$negatives = [
    'N1 SELECT result_json ops ditolak' => "SELECT result_json FROM paylist_manual_operations LIMIT 1",
    'N2 SELECT evidence_key bindings ditolak' => "SELECT evidence_key FROM paylist_evidence_bindings LIMIT 1",
    'N3 SELECT releases mentah ditolak' => "SELECT evidence_key FROM paylist_manual_releases LIMIT 1",
    'N4 EXECUTE fungsi recomputed langsung ditolak' => "SELECT paylist_notify_tuple_recomputed_sha256('" . str_repeat('a', 64) . "')",
    'N5 SELECT candidates dari view ditolak' => "SELECT candidates FROM paylist_notify_tuple_status LIMIT 1",
    'N6 UPDATE ops ditolak' => "UPDATE paylist_manual_operations SET state='bound'",
    'N7 INSERT ops ditolak' => "INSERT INTO paylist_manual_operations (operation_key_hash) VALUES ('x')",
    'N8 SELECT watch mentah ditolak' => "SELECT digits FROM paylist_evidence_watch LIMIT 1",
];
foreach ($negatives as $label => $sql) {
    $res = $notify->query($sql);
    $errno = $notify->errno;
    if ($res) $res->free();
    ck($label, $res === false && $errno !== 0, "errno=$errno");
}
[$opsState, $opsErrno] = paylist_notify_ops_state($notify);
ck('N9 ops_state principal=denied 1142', $opsState === 'denied' && $opsErrno === 1142,
    "state=$opsState errno=$opsErrno");
[$opsStateA] = paylist_notify_ops_state($admin);
ck('N10 ops_state admin=readable (validator lama utuh)', $opsStateA === 'readable');

// DB failure vs view absen vs view ditolak izin
$dead = mysqli_init();
@$dead->real_connect('127.0.0.1', 'x', 'y', 'z', 9);
[$deadState, $deadErrno] = paylist_notify_ops_state($dead);
ck('D1 DB mati ops_state=error bukan denied', $deadState === 'error',
    "state=$deadState errno=$deadErrno");
$sc = scenario($admin, ['settled' => true]);
[$deadOk, $deadNote] = paylist_notify_tuple_validate($dead, $sc['log_id'], 'applied');
ck('D2 DB mati validate fail-closed tanpa fallback',
    $deadOk === false && strpos($deadNote, 'bukan penolakan izin') !== false,
    $deadNote);
// View ditolak izin (provisi oleh root iso, bukan admin)
$root = conn('root', getenv('A102R1_ROOT_PW'));
$root->query("REVOKE SELECT ON " . getenv('A102R1_DB_NAME') . ".paylist_notify_tuple_status FROM '" . getenv('A102R1_NOTIFY_USER') . "'@'172.%'");
[$vOk, $vNote] = paylist_notify_tuple_validate($notify, $sc['log_id'], 'applied');
$before = effects($admin, $sc);
[$code] = httpDup($sc);
$after = effects($admin, $sc);
ck('D3 view ditolak izin validate+HTTP500 errno1142 nol efek',
    $vOk === false && strpos($vNote, 'errno 1142') !== false && $code === 500 && $before === $after,
    "http=$code note=$vNote");
$root->query("GRANT SELECT ON " . getenv('A102R1_DB_NAME') . ".paylist_notify_tuple_status TO '" . getenv('A102R1_NOTIFY_USER') . "'@'172.%'");
[$code] = httpDup($sc);
ck('D3b grant view pulih ACK200 lagi', $code === 200, "http=$code");
// View absen
$root->query("USE " . getenv('A102R1_DB_NAME'));
$root->query("DROP VIEW paylist_notify_tuple_status");
[$vOk, $vNote] = paylist_notify_tuple_validate($notify, $sc['log_id'], 'applied');
$before = effects($admin, $sc);
[$code] = httpDup($sc);
$after = effects($admin, $sc);
ck('D4 view absen validate+HTTP500 errno1146 nol efek',
    $vOk === false && strpos($vNote, 'errno 1146') !== false && $code === 500 && $before === $after,
    "http=$code note=$vNote");
$recreate = file_get_contents('/srv/a102r1/harness/view-recreate.sql');
$root->multi_query($recreate);
while ($root->more_results() && $root->next_result()) {}
$root->query("GRANT SELECT ON " . getenv('A102R1_DB_NAME') . ".paylist_notify_tuple_status TO '" . getenv('A102R1_NOTIFY_USER') . "'@'172.%'");
[$code] = httpDup($sc);
ck('D4b view dibuat ulang ACK200 lagi', $code === 200, "http=$code");

echo "harness PASS=$PASS FAIL=$FAIL mode=final\n";
exit($FAIL === 0 ? 0 : 1);
