<?php
// Audit94-B bootstrap BLOCK staging (re-audit audit93
// 7847884031 gate 2): provisioning checkpoint eksplisit satu
// kali terpin identitas (mode bootstrap_genesis|established +
// provision_id + authority/genesis persis) wajib di config —
// config lama tanpa pin BLOCK walau release_enabled=true.
// Sink kosong hanya boleh diisi genesis seq0 pada bootstrap
// eksplisit; store established hilang/kosong dan kandidat
// journal lama tail>0 ke sink kosong = BLOCK nol kredit,
// bukan re-bootstrap (pulihkan riwayat tepercaya off-host).
// CAS mempercayai predecessor eksekutor terautentikasi, bukan
// verifikasi independen isi journal thd pemegang kunci jahat.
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
// Audit91 CLI staging: entry otoritas CLI = koneksi RO
// eksekutor terpin config (executor_billing, scoped SELECT-
// only/TLS/pin), bukan writer billing tree hardcoded dan
// bukan db_config web; destination+callback dialek tujuan
// divalidasi sebelum divergensi/writer/reservasi (mismatch
// = BLOCK_DIALECT_MISMATCH nol kredit), writer tujuan
// scoped dibuka otoritas, --list RO per tree. Pin eksekutor
// tidak dilemahkan: entry non-eksekutor tetap
// BLOCK_NON_EXECUTOR. Produksi tidak disentuh.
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
// Audit89 journal+web: owner setuju executor-host-only +
// CLI-only. Release/closure/check/init/backup/restore/
// reconcile journal HANYA CLI aktor terdaftar ber-uid
// allowlist; web SAPI = BLOCK_CLI_ONLY nol kredit
// (notify karantina tidak lewat berkas ini, tetap jalan).
// Journal backup/restore terverifikasi rantai+genesis+
// divergensi DB sebelum swap di bawah lock, restore
// hanya release_enabled=false, stale/blank-genesis
// ditolak, re-pin inode + reconcile wajib sebelum enable.
// Audit89-A staging iso: mode exception mysqli lokal jalur
// release (bootstrap REPORT_OFF tidak mematahkan fallback
// tx_read_only; mode pemanggil dipulihkan). Basis audit88
// paritas bayarQR staging (port audit87 terintegrasi,
// dialek qris_notif_log/proforma). Produksi tidak disentuh;
// release tetap disabled tanpa config otoritas terprovisi.
// Audit87 terintegrasi: otoritas release QRIS manual
// eksklusif terpusat. Menjawab re-audit Audit86
// (7824207395) butir 1-4 dalam satu paket:
// butir 1-3 eksekutor tetap/journal/UNKNOWN-takeover,
// butir 4 RO/TLS/closure di bawah. Integrasi tidak
// melonggarkan kontrol mana pun dari kedua bagian:
// - require_tls=true (ro DAN writer, host apa pun) wajib
//   ssl_ca berkas CA X509 reguler di luar webroot tidak
//   group/world-writable owner tepercaya + ssl_verify_host
//   persis host; koneksi MYSQLI_CLIENT_SSL_VERIFY_SERVER_
//   CERT. require_tls=false (localhost saja) tidak boleh
//   membawa ssl_ca/ssl_verify_host setengah.
// - cli_actor_uids operator/backup wajib disjoint tanpa
//   duplikat; uid CLI tidak boleh terikat aktor lain.
//   Berkas config/journal/lock group authority terpin
//   trusted_group_gid (config 0640, journal/lock 0660,
//   tanpa bit other) agar uid backup berbeda benar-benar
//   bisa membaca/menulis journal+lock; tanpa pin grup
//   yang persis, bit group apa pun = BLOCK.
// - Grant RO SELECT-only hanya skema tujuan yang dipin.
// - account pin per billing wajib; closure hold selalu
//   memvalidasi tuple ekonomi penuh settlement tujuan
//   via RO (linkage handoff, operasi settled+hash tuple,
//   tuple persis reservasi, ikatan pelepasan/bukti,
//   payment PAID nominal harapan, pemasukan tepat satu)
//   sebelum closure, outcome journal ada atau hilang.
//   Mismatch = closure ditolak UNKNOWN, hold lestari.
// Menjawab re-audit Audit86 (7824207395) butir 1-3:
// 1. Eksekutor tetap (warganet) memproses tujuan billing
//    lain (v2New) lewat koneksi writer terpin tujuan di
//    bawah lock/journal yang sama; non-eksekutor dan
//    tujuan disabled ditolak karantina aman. Toggle
//    executor_billing bukan bukti dan tidak dipakai.
// 2. Journal kontinuitas: genesis + rantai hash seq/prev,
//    identitas device/inode journal+lock terpin config,
//    berkas wajib pra-provisi; hilang/rollback/replace =
//    BLOCK, divergensi marker DB vs journal = BLOCK.
//    Reservasi pending terlihat ingress di baris origin
//    (audit87 origin-pending) anti-rebind duplikat/matcher.
// 3. UNKNOWN tri-state applied true/false/null durabel
//    di journal, rekonsiliasi koneksi writer segar tujuan,
//    takeover backup (Ridwan) teraudit tanpa mengubah
//    aktor tuple DB asli.
//
// Menjawab re-audit Audit85 (7822722344) butir 1-6:
// 1. Identitas origin stabil: reservasi durabel di audit
//    JSONL bersama SEBELUM settlement, berdasar origin
//    billing/log/dedupe (bukan hash bukti). Tuple immutable
//    evidence/provider/paid_at/amount/destination; konflik
//    tuple atas origin sama = BLOCK; dedupe lokal handoff
//    audit86-handoff:<origin_hash>; closure idempoten dan
//    dapat direkonsiliasi sesudah crash tepat satu efek.
// 2. Eksekutor terpusat: config executor_billing; jalur
//    release billing non-executor ditolak keras. Lock_wait
//    + pid/sesi terinstrumentasi di audit. Reentransi hanya
//    tuple identik persis.
// 3. Unknown commit: helper commit; ack hilang = UNKNOWN
//    eksplisit applied=null (tidak pernah klaim nol kredit
//    dari exception), rekonsiliasi tuple persis di bawah
//    lock yang sama, retry tuple identik saja.
// 4. Audit/config durabel: fsync wajib (gagal/tidak ada =
//    BLOCK), json_encode dicek, ownership/mode/symlink/
//    parent terverifikasi, path config/lock/audit berbeda,
//    aktor CLI terikat allowlist uid, operator+backup
//    bernama berbeda wajib, digest config di audit dan
//    config dibaca ulang di bawah lock.
// 5. RO billing lain wajib: blok ro tiap billing, tanpa
//    fallback koneksi primer, pin hostname wajib, timeout,
//    CURRENT_USER + sesi read-only + grant SELECT-only
//    scoped terverifikasi, TLS wajib bila host remote
//    (require_tls=false eksplisit hanya localhost).
// 6. Closure/rollback/hold segar diuji harness terisolasi;
//    restore/rute aktual produksi tetap BLOCKED/NOT RUN
//    di register (bukan diklaim dari staging).
//
// Config TETAP di luar webroot:
// dirname(webroot)/paylist-release-authority.json versi 3.
// Berkas ini TIDAK disertakan paket: tanpa config yang
// diprovisikan owner, SEMUA release QRIS manual disabled
// fail-closed. Tanpa DDL baru. Callback Midtrans tidak
// melewati berkas ini. Registry lintas DB umum tetap
// deferred; reservasi origin di audit bersama adalah
// kontrol operator terpusat, bukan registry otomatis.

require_once __DIR__ . '/cross_receipt_guard.php';

class PaylistCommitUnknownException extends RuntimeException {}

// Audit89: mode exception mysqli LOKAL jalur release. Bootstrap
// aplikasi boleh REPORT_OFF; tanpa exception fallback
// transaction_read_only -> tx_read_only (MariaDB lama) tidak jalan
// dan koneksi RO/writer BLOCK fail-closed (audit88 run4). Jalur
// otoritas menegakkan REPORT_ERROR|REPORT_STRICT hanya selama
// operasinya, lalu memulihkan report_mode pemanggil persis.
function paylist_release_authority_mysqli_strict_enter() {
    $driver = new mysqli_driver();
    $prev = (int)$driver->report_mode;
    $strict = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;
    if ($prev !== $strict) mysqli_report($strict);
    return $prev;
}
function paylist_release_authority_mysqli_mode_restore($prev) {
    $driver = new mysqli_driver();
    if ((int)$driver->report_mode !== (int)$prev) {
        mysqli_report((int)$prev);
    }
}
function paylist_release_authority_with_strict_mysqli(callable $fn) {
    $prev = paylist_release_authority_mysqli_strict_enter();
    try {
        return $fn();
    } finally {
        paylist_release_authority_mysqli_mode_restore($prev);
    }
}

function paylist_release_authority_active() {
    return !empty($GLOBALS['paylist_release_authority_depth']);
}

// Audit88 paritas bayarQR: dialek skema per billing terpin.
// warganet=paylist (paylist_log/payment), v2New=qris
// (qris_notif_log/proforma). Nilai di luar whitelist ditolak
// saat validasi config; helper ini fail-closed ke paylist
// hanya untuk config lama tanpa field dialect.
function paylist_release_authority_dialect(array $cfg, $billing) {
    $d = trim((string)($cfg['billings'][$billing]['dialect'] ?? 'paylist'));
    return $d === 'qris' ? 'qris' : 'paylist';
}
function paylist_release_authority_tables(array $cfg, $billing) {
    if (paylist_release_authority_dialect($cfg, $billing) === 'qris') {
        return ['log' => 'qris_notif_log', 'invoice' => 'proforma',
            'matched_col' => 'matched_id_proforma',
            'ops' => 'qris_release_operations',
            'releases' => 'qris_manual_releases',
            'bindings' => 'qris_evidence_bindings',
            'prefix' => 'qris_'];
    }
    return ['log' => 'paylist_log', 'invoice' => 'payment',
        'matched_col' => 'matched_id_payment',
        'ops' => 'paylist_manual_operations',
        'releases' => 'paylist_manual_releases',
        'bindings' => 'paylist_evidence_bindings',
        'prefix' => 'paylist_'];
}
// Fungsi tuple/evidence mengikuti dialek tujuan; kedua tree
// mendefinisikan varian masing-masing dengan kind/hash/catatan
// tuple yang sama persis.
function paylist_release_authority_fn(array $cfg, $billing, $suffix) {
    $fn = paylist_release_authority_tables($cfg, $billing)['prefix'] . $suffix;
    return function_exists($fn) ? $fn : null;
}
function paylist_release_authority_validate_input_any($actor, $evidence, $provider, $paidAt) {
    foreach (['paylist_release_validate_input', 'qris_release_validate_input'] as $fn) {
        if (function_exists($fn)) return $fn($actor, $evidence, $provider, $paidAt);
    }
    return [strtolower(trim((string)$provider)), '', 'validator bukti release tidak tersedia — BLOCK (audit88)'];
}
function paylist_release_authority_evidence_runs_any($evidence) {
    foreach (['paylist_evidence_runs', 'qris_evidence_runs'] as $fn) {
        if (function_exists($fn)) return $fn($evidence);
    }
    return [];
}
function paylist_release_authority_config_path() {
    return dirname(__DIR__, 2) . '/paylist-release-authority.json';
}
function paylist_release_authority_webroot() {
    $wr = realpath(dirname(__DIR__));
    return $wr === false ? dirname(__DIR__) : $wr;
}
function paylist_release_authority_euid() {
    return function_exists('posix_geteuid') ? (int)posix_geteuid() : -1;
}
// Parent aman: direktori nyata (bukan symlink), di luar
// webroot, owner tepercaya, tidak group/world-writable.
function paylist_release_authority_parent_ok($path, $trustedUid, $trustedGid = null, $strictAuthority = false) {
    if (!is_string($path) || $path === '' || $path[0] !== '/') return false;
    $dir = dirname($path);
    if (is_link($dir) || !is_dir($dir)) return false;
    $real = realpath($dir);
    if ($real === false) return false;
    $wr = paylist_release_authority_webroot();
    if ($real === $wr || strpos($real . '/', $wr . '/') === 0) return false;
    $st = @stat($real);
    if ($st === false) return false;
    if ($strictAuthority) {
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
        && ($st['mode'] & 0001) === 0) return false;
    $owner = (int)$st['uid'];
    return $owner === paylist_release_authority_euid()
        || ($trustedUid !== null && $owner === (int)$trustedUid);
}
function paylist_release_authority_outside_webroot($path) {
    return paylist_release_authority_parent_ok($path, null);
}
// Berkas tetap aman bila ada: reguler, bukan symlink, owner
// euid/terpercaya, tanpa bit other. Bit group hanya bila
// gid berkas persis trusted_group_gid terpin: config group
// read saja (0640), journal/lock group rw (0660) supaya
// operator+backup uid berbeda sama-sama terikat journal
// yang sama. Tanpa pin grup persis bit group = BLOCK.
function paylist_release_authority_file_ok($path, $trustedUid, $mustExist, $trustedGid = null, $groupWrite = false) {
    if (is_link($path)) return false;
    if (!file_exists($path)) return !$mustExist;
    if (!is_file($path)) return false;
    $st = @stat($path);
    if ($st === false) return false;
    if ((($st['mode'] & 0007)) !== 0) return false;
    $groupBits = $st['mode'] & 0070;
    if ($groupBits !== 0) {
        if ($trustedGid === null || (int)$st['gid'] !== (int)$trustedGid) return false;
        $allowed = $groupWrite ? 0060 : 0040;
        if (($groupBits & ~$allowed) !== 0) return false;
    }
    $owner = (int)$st['uid'];
    return $owner === paylist_release_authority_euid()
        || ($trustedUid !== null && $owner === (int)$trustedUid);
}
// Berkas CA TLS: absolut, reguler, bukan symlink, tidak
// group/world-writable, owner euid/terpercaya, parent di
// luar webroot aman, terparse sertifikat X509 (PEM). CA
// publik boleh 0644; dilarang dapat diubah pihak lain.
function paylist_release_authority_ca_ok($path, $trustedUid, $trustedGid = null) {
    if (!is_string($path) || $path === '' || $path[0] !== '/') return false;
    if (is_link($path) || !is_file($path) || !is_readable($path)) return false;
    $st = @stat($path);
    if ($st === false || (($st['mode'] & 0022)) !== 0) return false;
    $owner = (int)$st['uid'];
    if ($owner !== paylist_release_authority_euid()
        && ($trustedUid === null || $owner !== (int)$trustedUid)) return false;
    if (!paylist_release_authority_parent_ok($path, $trustedUid, $trustedGid, true)) return false;
    if (!function_exists('openssl_x509_parse')) return false;
    $pem = @file_get_contents($path);
    if (!is_string($pem) || strpos($pem, '-----BEGIN CERTIFICATE-----') === false) return false;
    $parsed = @openssl_x509_parse($pem);
    return is_array($parsed) && !empty($parsed['subject']);
}
function paylist_release_authority_placeholder_name($name) {
    return $name === ''
        || preg_match('/(NAMA_|TODO|PLACEHOLDER|XXX|CONTOH|EXAMPLE|DIISI_)/i', $name) === 1;
}

// Muat + validasi config v2. [cfg|null, errorNote].
// cfg['_digest'] = sha256 isi mentah config.
function paylist_release_authority_config($opts = []) {
    $path = paylist_release_authority_config_path();
    if (is_link($path) || !is_file($path)) {
        return [null, 'config otoritas release tidak ada di path tetap luar webroot — release QRIS manual disabled fail-closed (audit86)'];
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return [null, 'config otoritas release tidak terbaca — release disabled fail-closed (audit86)'];
    }
    $cfg = json_decode($raw, true);
    if (!is_array($cfg) || (int)($cfg['version'] ?? 0) !== 3) {
        return [null, 'config otoritas release wajib versi 3 — release disabled fail-closed (audit87)'];
    }
    $allowDisabled = !empty($opts['allow_disabled']);
    if ((($cfg['release_enabled'] ?? null) !== true
            && !($allowDisabled && ($cfg['release_enabled'] ?? null) === false))
        || ($cfg['shared_filesystem'] ?? null) !== true) {
        return [null, 'release_enabled/shared_filesystem config tidak true — release disabled fail-closed (audit86)'];
    }
    // Audit91: provisioning anchor satu kali dipisah dari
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
    $environment = trim((string)($cfg['environment'] ?? ''));
    if (!in_array($environment, ['staging', 'production'], true)) {
        return [null, 'environment config wajib staging|production — release disabled fail-closed (audit87)'];
    }
    if ($environment === 'production' && !empty($cfg['allow_fault_injection'])) {
        return [null, 'allow_fault_injection wajib false di production — release disabled fail-closed (audit87)'];
    }
    $authorityId = trim((string)($cfg['authority_id'] ?? ''));
    if (preg_match('/^[A-Za-z0-9._-]{8,128}$/', $authorityId) !== 1) {
        return [null, 'authority_id config wajib identitas tetap 8..128 — release disabled fail-closed (audit87)'];
    }
    foreach (['journal_identity', 'lock_identity'] as $ik) {
        $ident = $cfg[$ik] ?? null;
        if (!is_array($ident) || !is_int($ident['device'] ?? null)
            || !is_int($ident['inode'] ?? null)
            || (int)$ident['device'] < 0 || (int)$ident['inode'] <= 0) {
            return [null, "$ik config wajib device/inode terpin pra-provisi — release disabled fail-closed (audit87)"];
        }
    }
    $genesisSha = trim((string)($cfg['journal_identity']['genesis_sha256'] ?? ''));
    if (preg_match('/^[0-9a-f]{64}$/', $genesisSha) !== 1) {
        return [null, 'journal_identity.genesis_sha256 config wajib hash genesis terpin — release disabled fail-closed (audit87)'];
    }
    $trustedUid = $cfg['trusted_owner_uid'] ?? null;
    if (!is_int($trustedUid) || $trustedUid <= 0) {
        return [null, 'trusted_owner_uid config wajib integer >0 non-root (operator least-privilege) — release disabled fail-closed (audit90)'];
    }
    $trustedGid = $cfg['trusted_group_gid'] ?? null;
    if (!is_int($trustedGid) || $trustedGid <= 0) {
        return [null, 'trusted_group_gid config wajib integer >0 (grup authority operator+backup, bukan grup web/root) — release disabled fail-closed (audit90)'];
    }
    if (!paylist_release_authority_file_ok($path, $trustedUid, true, $trustedGid, false)
        || !paylist_release_authority_parent_ok($path, $trustedUid, $trustedGid)) {
        return [null, 'config otoritas release ownership/mode/symlink/parent tidak aman (0640 grup terpin, tanpa bit other) — release disabled fail-closed (audit87)'];
    }
    $allowJournalUnpinned = !empty($opts['allow_journal_unpinned']);
    foreach (['lock_path', 'audit_log_path'] as $k) {
        $p = $cfg[$k] ?? '';
        if ($k === 'audit_log_path' && $allowJournalUnpinned) {
            if (!paylist_release_authority_parent_ok($p, $trustedUid, $trustedGid, true)) {
                return [null, 'audit_log_path parent tidak aman/luar webroot/strict grup authority tanpa bit other — BLOCK restore (audit90)'];
            }
            continue;
        }
        if (!paylist_release_authority_parent_ok($p, $trustedUid, $trustedGid, true)
            || !paylist_release_authority_file_ok($p, $trustedUid, true, $trustedGid, true)) {
            return [null, "$k config wajib pra-provisi absolut di luar webroot, parent aman, bukan symlink, mode 0660 grup authority terpin owner tepercaya — hilang = BLOCK, tidak dibuat ulang kosong (audit87)"];
        }
    }
    $canon = function ($p) {
        $r = realpath(dirname($p));
        return ($r === false ? dirname($p) : $r) . '/' . basename($p);
    };
    $paths = [$canon($path), $canon((string)$cfg['lock_path']),
        $canon((string)$cfg['audit_log_path'])];
    if (count(array_unique($paths)) !== 3) {
        return [null, 'path config/lock/audit wajib berbeda — release disabled fail-closed (audit86)'];
    }
    foreach ([['lock_path', 'lock_identity'], ['audit_log_path', 'journal_identity']] as [$pk, $ik]) {
        if ($pk === 'audit_log_path' && $allowJournalUnpinned) continue;
        $st = @stat((string)$cfg[$pk]);
        if ($st === false || (int)$st['dev'] !== (int)$cfg[$ik]['device']
            || (int)$st['ino'] !== (int)$cfg[$ik]['inode']) {
            return [null, "$pk identitas device/inode tidak persis pin config (berkas diganti/host-local/rollback) — BLOCK kontinuitas, rekonsiliasi owner wajib (audit87)"];
        }
    }
    $timeout = (int)($cfg['lock_timeout_seconds'] ?? 0);
    if ($timeout < 1 || $timeout > 30) {
        return [null, 'lock_timeout_seconds config wajib 1..30 — release disabled fail-closed (audit86)'];
    }
    $actors = is_array($cfg['actors'] ?? null) ? $cfg['actors'] : [];
    $operator = trim((string)($actors['operator'] ?? ''));
    $backup = trim((string)($actors['backup'] ?? ''));
    $activeRole = trim((string)($cfg['active_role'] ?? ''));
    if (paylist_release_authority_placeholder_name($operator)
        || paylist_release_authority_placeholder_name($backup)
        || $backup === $operator
        || !in_array($activeRole, ['operator', 'backup'], true)) {
        return [null, 'operator+backup bernama berbeda (bukan placeholder) + active_role config wajib — release disabled fail-closed (audit86)'];
    }
    $uidMap = is_array($cfg['cli_actor_uids'] ?? null) ? $cfg['cli_actor_uids'] : [];
    foreach ([$operator, $backup] as $name) {
        $uids = $uidMap[$name] ?? null;
        if (!is_array($uids) || count($uids) === 0) {
            return [null, 'cli_actor_uids config wajib allowlist uid untuk operator dan backup — release disabled fail-closed (audit86)'];
        }
        foreach ($uids as $u) {
            if (!is_int($u) || $u <= 0) {
                return [null, 'cli_actor_uids config wajib integer >0 non-root (operator/backup least-privilege, bukan root) — release disabled fail-closed (audit90)'];
            }
        }
        if (count($uids) !== count(array_unique($uids))) {
            return [null, 'cli_actor_uids config wajib tanpa duplikat — release disabled fail-closed (audit87)'];
        }
    }
    // Audit87 RO: uid operator dan backup wajib disjoint —
    // satu uid OS tidak boleh mengikat dua aktor bernama.
    if (count(array_intersect($uidMap[$operator], $uidMap[$backup])) > 0) {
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
    $cfg['_web_uid'] = $webUid; $cfg['_web_gid'] = $webGid;
    $billings = is_array($cfg['billings'] ?? null) ? $cfg['billings'] : [];
    if (count($billings) < 2) {
        return [null, 'peta billing config wajib >=2 entri — release disabled fail-closed (audit86)'];
    }
    $executor = trim((string)($cfg['executor_billing'] ?? ''));
    if ($executor === '' || !isset($billings[$executor])) {
        return [null, 'executor_billing config wajib satu billing terdaftar — release disabled fail-closed (audit86)'];
    }
    foreach ($billings as $name => $b) {
        if (!is_array($b)
            || !paylist_cross_receipt_schema_ok($b['schema'] ?? '')
            || (int)($b['server_id'] ?? 0) <= 0
            || trim((string)($b['hostname'] ?? '')) === ''
            || trim((string)($b['account'] ?? '')) === ''
            || !isset($billings[(string)($b['other'] ?? '')])
            || (string)($b['other'] ?? '') === (string)$name) {
            return [null, "pin billing '$name' config wajib schema+server_id+hostname+account+other — release disabled fail-closed (audit86)"];
        }
        if (isset($b['dialect'])
            && !in_array(trim((string)$b['dialect']), ['paylist', 'qris'], true)) {
            return [null, "dialect billing '$name' config wajib paylist|qris — release disabled fail-closed (audit88)"];
        }
        // Audit114: providers account wajib eksplisit per
        // billing (custody rute); config lama tanpa daftar
        // ini fail-closed, bukan dianggap semua provider sah.
        $providers114 = $b['providers'] ?? null;
        if (!is_array($providers114) || $providers114 === []
            || array_diff($providers114, ['shopeepay', 'gopay', 'lainnya']) !== []
            || count($providers114) !== count(array_unique($providers114))) {
            return [null, "providers billing '$name' config wajib daftar tak kosong subset shopeepay|gopay|lainnya — release disabled fail-closed (audit114)"];
        }
        // Audit115: identifier paket provider wajib exact
        // terpin config per billing (bukan substring): peta
        // provider -> daftar package id persis. Hilang/
        // invalid/overlap antar provider = fail-closed.
        // shopeepay/gopay yang terdaftar di providers wajib
        // punya >=1 package; lainnya boleh daftar kosong
        // eksplisit (jalur nonaktif sampai package disetujui).
        $pkgs115 = $b['provider_packages'] ?? null;
        if (!is_array($pkgs115) || $pkgs115 === []
            || array_diff(array_keys($pkgs115), $providers114) !== []) {
            return [null, "provider_packages billing '$name' config wajib peta provider->daftar package exact subset providers — release disabled fail-closed (audit115)"];
        }
        $seen115 = [];
        foreach ($pkgs115 as $prov115 => $list115) {
            if (!is_array($list115)
                || ($prov115 !== 'lainnya' && $list115 === [])
                || array_filter($list115, 'is_string') !== $list115
                || count($list115) !== count(array_unique($list115))) {
                return [null, "provider_packages['$prov115'] billing '$name' wajib daftar package exact tak kosong (lainnya boleh kosong eksplisit) — release disabled fail-closed (audit115)"];
            }
            foreach ($list115 as $pkg115) {
                if (!is_string($pkg115)
                    || preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $pkg115) !== 1
                    || isset($seen115[$pkg115])) {
                    return [null, "provider_packages billing '$name' memuat package id tidak exact/overlap antar provider — release disabled fail-closed (audit115)"];
                }
                $seen115[$pkg115] = $prov115;
            }
        }
        foreach ($providers114 as $prov115) {
            if ($prov115 !== 'lainnya' && !isset($pkgs115[$prov115])) {
                return [null, "provider_packages billing '$name' wajib memuat provider '$prov115' — release disabled fail-closed (audit115)"];
            }
        }
        $ro = $b['ro'] ?? null;
        if (!is_array($ro)) {
            return [null, "blok ro billing '$name' wajib (tanpa fallback primer) — release disabled fail-closed (audit86)"];
        }
        $host = trim((string)($ro['host'] ?? ''));
        $user = trim((string)($ro['user'] ?? ''));
        $port = (int)($ro['port'] ?? 0);
        $cto = (int)($ro['connect_timeout_seconds'] ?? 0);
        if ($host === '' || $user === '' || $port < 1 || $port > 65535
            || $cto < 1 || $cto > 10
            || !array_key_exists('require_tls', $ro)
            || !is_bool($ro['require_tls'])) {
            return [null, "ro billing '$name' wajib host/user/port/timeout 1..10/require_tls eksplisit — release disabled fail-closed (audit86)"];
        }
        $isLocal = in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);
        if (!$isLocal && $ro['require_tls'] !== true) {
            return [null, "ro billing '$name' host remote wajib require_tls=true (false hanya localhost) — release disabled fail-closed (audit86)"];
        }
        // Audit87 RO: TLS tanpa CA = enkripsi tanpa
        // autentikasi peer, di environment apa pun.
        if ($ro['require_tls'] === true) {
            $ca = trim((string)($ro['ssl_ca'] ?? ''));
            if ($ca === '' || !paylist_release_authority_ca_ok($ca, $trustedUid, $trustedGid)) {
                return [null, "ro.ssl_ca billing '$name' wajib berkas CA X509 reguler di luar webroot, tidak group/world-writable, owner tepercaya — release disabled fail-closed (audit87)"];
            }
            if (trim((string)($ro['ssl_verify_host'] ?? '')) !== $host) {
                return [null, "ro.ssl_verify_host billing '$name' wajib persis ro.host (identitas sertifikat dipin) — release disabled fail-closed (audit87)"];
            }
        } elseif (trim((string)($ro['ssl_ca'] ?? '')) !== ''
            || trim((string)($ro['ssl_verify_host'] ?? '')) !== '') {
            return [null, "ro billing '$name' require_tls=false tidak boleh membawa ssl_ca/ssl_verify_host setengah — release disabled fail-closed (audit87)"];
        }
        $destEnabled = $cfg['destination_release_enabled'] ?? null;
        if (!is_array($destEnabled) || !array_key_exists($name, $destEnabled)
            || !is_bool($destEnabled[$name])) {
            return [null, "destination_release_enabled['$name'] config wajib bool eksplisit — release disabled fail-closed (audit87)"];
        }
        $wr = $b['writer'] ?? null;
        if (!is_array($wr)) {
            return [null, "blok writer billing '$name' wajib (eksekutor tetap memproses tujuan lewat writer terpin) — release disabled fail-closed (audit87)"];
        }
        $whost = trim((string)($wr['host'] ?? ''));
        $wuser = trim((string)($wr['user'] ?? ''));
        $wport = (int)($wr['port'] ?? 0);
        $wcto = (int)($wr['connect_timeout_seconds'] ?? 0);
        if ($whost === '' || $wuser === '' || $wport < 1 || $wport > 65535
            || $wcto < 1 || $wcto > 10
            || !array_key_exists('require_tls', $wr) || !is_bool($wr['require_tls'])) {
            return [null, "writer billing '$name' wajib host/user/port/timeout 1..10/require_tls eksplisit — release disabled fail-closed (audit87)"];
        }
        $wLocal = in_array(strtolower($whost), ['localhost', '127.0.0.1', '::1'], true);
        if (!$wLocal && $wr['require_tls'] !== true) {
            return [null, "writer billing '$name' host remote wajib require_tls=true — release disabled fail-closed (audit87)"];
        }
        // Writer tujuan tunduk kontrol TLS yang sama persis
        // dengan RO (integrasi audit87, tanpa celah staging).
        if ($wr['require_tls'] === true) {
            $wca = trim((string)($wr['ssl_ca'] ?? ''));
            if ($wca === '' || !paylist_release_authority_ca_ok($wca, $trustedUid, $trustedGid)) {
                return [null, "writer.ssl_ca billing '$name' wajib berkas CA X509 reguler di luar webroot, tidak group/world-writable, owner tepercaya — release disabled fail-closed (audit87)"];
            }
            if (trim((string)($wr['ssl_verify_host'] ?? '')) !== $whost) {
                return [null, "writer.ssl_verify_host billing '$name' wajib persis writer.host (identitas sertifikat dipin) — release disabled fail-closed (audit87)"];
            }
        } elseif (trim((string)($wr['ssl_ca'] ?? '')) !== ''
            || trim((string)($wr['ssl_verify_host'] ?? '')) !== '') {
            return [null, "writer billing '$name' require_tls=false tidak boleh membawa ssl_ca/ssl_verify_host setengah — release disabled fail-closed (audit87)"];
        }
    }
    // Audit115: satu package exact tidak boleh menunjuk
    // provider berbeda di billing berbeda (konflik config).
    $pkgMap115 = [];
    foreach ($billings as $b115) {
        foreach ((array)($b115['provider_packages'] ?? []) as $prov115 => $list115) {
            foreach ((array)$list115 as $pkg115) {
                if (isset($pkgMap115[$pkg115]) && $pkgMap115[$pkg115] !== $prov115) {
                    return [null, 'provider_packages konflik antar billing untuk package yang sama — release disabled fail-closed (audit115)'];
                }
                $pkgMap115[$pkg115] = $prov115;
            }
        }
    }
    if (isset($cfg['allow_fault_injection'])
        && !is_bool($cfg['allow_fault_injection'])) {
        return [null, 'allow_fault_injection config wajib bool — release disabled fail-closed (audit86)'];
    }
    // Audit93: checkpoint wajib valid bila release enabled;
    // config checkpoint ada-tetapi-invalid selalu BLOCK.
    [$cpOk, $cpConfigured, $cpErr] =
        paylist_checkpoint_config_validate($cfg);
    if (!$cpOk) return [null, $cpErr];
    if (($cfg['release_enabled'] ?? null) === true
        && !$cpConfigured && empty($opts['allow_disabled'])) {
        return [null, 'checkpoint off-host belum terkonfigurasi terpin owner — release_enabled=true BLOCK sampai sink CAS terprovisi + genesis tercheckpoint (audit93)'];
    }
    $cfg['_checkpoint_configured'] = $cpConfigured;
    $cfg['_environment'] = $environment;
    $cfg['_active_actor'] = trim((string)$actors[$activeRole]);
    $cfg['_active_role'] = $activeRole;
    $cfg['_release_enabled'] = (($cfg['release_enabled'] ?? null) === true);
    $cfg['_anchor_provisioned'] = (($cfg['journal_anchor_provisioned'] ?? null) === true);
    $cfg['_digest'] = hash('sha256', $raw);
    return [$cfg, null];
}

// Aktor bertugas + ikatan CLI uid. [ok, errorNote, decision]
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
    if (php_sapi_name() === 'cli') {
        $uid = paylist_release_authority_euid();
        if ($uid === (int)($cfg['_web_uid'] ?? -1)) {
            return [false, 'uid CLI adalah uid web terpin — direct CLI release dari identitas web ditolak nol kredit (audit90)', 'BLOCK_ACTOR'];
        }
        $allowed = $cfg['cli_actor_uids'][$actor] ?? [];
        if ($uid < 0 || !in_array($uid, $allowed, true)) {
            return [false, 'uid CLI aktor tidak di allowlist config — ditolak nol kredit baru (audit86)', 'BLOCK_ACTOR'];
        }
        foreach (($cfg['cli_actor_uids'] ?? []) as $otherName => $otherUids) {
            if ($otherName !== $actor && is_array($otherUids)
                && in_array($uid, $otherUids, true)) {
                return [false, 'uid CLI terikat lebih dari satu aktor bernama — ditolak nol kredit baru (audit87)', 'BLOCK_ACTOR'];
            }
        }
    }
    return [true, null, null];
}

function paylist_release_authority_db_identity(mysqli $db) {
    try {
        $r = $db->query('SELECT DATABASE() AS d, @@server_id AS sid, @@hostname AS hn');
        $row = $r ? $r->fetch_assoc() : null;
    } catch (Throwable $e) { $row = null; }
    if (!$row || (string)($row['d'] ?? '') === '') return null;
    return ['schema' => (string)$row['d'],
        'server_id' => (int)$row['sid'], 'hostname' => (string)$row['hn']];
}
function paylist_release_authority_pin_match(array $pin, array $identity) {
    return (string)($pin['schema'] ?? '') === $identity['schema']
        && (int)($pin['server_id'] ?? 0) === $identity['server_id']
        && trim((string)($pin['hostname'] ?? '')) !== ''
        && trim((string)$pin['hostname']) === $identity['hostname'];
}
function paylist_release_authority_billings(mysqli $db, array $cfg) {
    $id = paylist_release_authority_db_identity($db);
    if ($id === null) return [null, null, null, 'identitas DB saat ini tidak terbaca — BLOCK (audit86)'];
    $matches = [];
    foreach ($cfg['billings'] as $name => $pin) {
        if (paylist_release_authority_pin_match($pin, $id)) $matches[] = (string)$name;
    }
    if (count($matches) !== 1) {
        return [null, null, null, 'identitas DB saat ini (schema=' . $id['schema']
            . ' server_id=' . $id['server_id'] . ' hostname=' . $id['hostname']
            . ') tidak cocok tepat satu pin billing config — BLOCK pin mismatch (audit86)'];
    }
    $cur = $matches[0];
    $other = (string)$cfg['billings'][$cur]['other'];
    return [$cur, $other, $cfg['billings'][$other], null];
}

// Grant SELECT-only scoped: hanya USAGE + SELECT atas skema
// pin (bukan *.*), tanpa privilege tulis/admin apa pun.
function paylist_release_authority_grants_ok(mysqli $conn, array $cfg, $intendedSchema = null) {
    try {
        $r = $conn->query('SHOW GRANTS FOR CURRENT_USER()');
        if (!$r) return false;
        // Audit87 RO: SELECT hanya skema tujuan yang dipin,
        // bukan skema billing mana pun dalam config.
        $schemas = [];
        if ($intendedSchema !== null && (string)$intendedSchema !== '') {
            $schemas[] = (string)$intendedSchema;
        } else {
            foreach ($cfg['billings'] as $b) $schemas[] = (string)$b['schema'];
        }
        $sawSelect = false;
        while ($row = $r->fetch_array()) {
            $g = (string)$row[0];
            if (!preg_match('/^GRANT (.+?) ON (.+?) TO /', $g, $m)) return false;
            $privs = array_map('trim', explode(',', strtoupper($m[1])));
            $target = trim($m[2]);
            foreach ($privs as $p) {
                if ($p === 'USAGE') continue;
                if ($p !== 'SELECT') return false;
                $okTarget = false;
                foreach ($schemas as $s) {
                    if ($target === '`' . $s . '`.*'
                        || preg_match('/^`' . preg_quote($s, '/') . '`\.\`[A-Za-z0-9_]+`$/', $target)) {
                        $okTarget = true;
                    }
                }
                if (!$okTarget) return false;
                $sawSelect = true;
            }
            if (stripos($g, 'GRANT OPTION') !== false) return false;
        }
        return $sawSelect;
    } catch (Throwable $e) { return false; }
}

// Grant writer scoped: hanya SELECT/INSERT/UPDATE/DELETE
// atas skema pin tujuan (bukan *.*, bukan ALL/GRANT OPTION).
function paylist_release_authority_writer_grants_ok(mysqli $conn, array $pin) {
    try {
        $r = $conn->query('SHOW GRANTS FOR CURRENT_USER()');
        if (!$r) return false;
        $schema = (string)$pin['schema'];
        $saw = [];
        while ($row = $r->fetch_array()) {
            $g = (string)$row[0];
            if (!preg_match('/^GRANT (.+?) ON (.+?) TO /', $g, $m)) return false;
            if (stripos($g, 'GRANT OPTION') !== false) return false;
            $privs = array_map('trim', explode(',', strtoupper($m[1])));
            $target = trim($m[2]);
            foreach ($privs as $priv) {
                if ($priv === 'USAGE') continue;
                if (!in_array($priv, ['SELECT','INSERT','UPDATE','DELETE'], true)) return false;
                $okTarget = $target === '`' . $schema . '`.*'
                    || preg_match('/^`' . preg_quote($schema, '/') . '`\.\`[A-Za-z0-9_]+`$/', $target) === 1;
                if (!$okTarget) return false;
                $saw[$priv] = true;
            }
        }
        return !empty($saw['SELECT']) && !empty($saw['INSERT']) && !empty($saw['UPDATE']);
    } catch (Throwable $e) { return false; }
}

// Koneksi billing terpin generik (ro|writer), selalu koneksi
// terpisah dari config (tanpa fallback primer), timeout, TLS,
// CURRENT_USER, sesi read-only sesuai kind, grant scoped, pin.
// [mysqli|null, schema, errorNote, closeAfter]
function paylist_release_authority_billing_conn(array $cfg, $billing, $kind) {
    return paylist_release_authority_with_strict_mysqli(
        function () use ($cfg, $billing, $kind) {
            return paylist_release_authority_billing_conn_inner($cfg, $billing, $kind);
        });
}
function paylist_release_authority_billing_conn_inner(array $cfg, $billing, $kind) {
    $pin = $cfg['billings'][$billing] ?? null;
    if (!is_array($pin) || !in_array($kind, ['ro','writer'], true)
        || !is_array($pin[$kind] ?? null)) {
        return [null, null, "blok $kind billing '$billing' tidak ada — BLOCK fail-closed (audit87)", false];
    }
    $blk = $pin[$kind];
    $host = trim((string)$blk['host']);
    $user = trim((string)$blk['user']);
    $pass = (string)($blk['password'] ?? '');
    $port = (int)$blk['port'];
    $conn = null;
    try {
        $conn = mysqli_init();
        if ($conn === false) throw new RuntimeException('mysqli_init gagal');
        $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, (int)$blk['connect_timeout_seconds']);
        if (defined('MYSQLI_OPT_READ_TIMEOUT')) {
            $conn->options(MYSQLI_OPT_READ_TIMEOUT, (int)$blk['connect_timeout_seconds'] + 5);
        }
        $flags = 0;
        if (!empty($blk['require_tls'])) {
            // CA wajib (validasi config) + verifikasi
            // sertifikat server & hostname oleh mysqlnd;
            // cipher saja bukan autentikasi peer.
            $ca = trim((string)($blk['ssl_ca'] ?? ''));
            if ($ca === '' || !defined('MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT')) {
                throw new RuntimeException('ssl_ca/verifikasi sertifikat tidak tersedia');
            }
            $conn->ssl_set(null, null, $ca, null, null);
            $flags = MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT;
        }
        $ok = @$conn->real_connect($host, $user, $pass,
            (string)$pin['schema'], $port, null, $flags);
        if (!$ok || $conn->connect_error) throw new RuntimeException('connect gagal');
    } catch (Throwable $e) {
        if ($conn instanceof mysqli) { try { $conn->close(); } catch (Throwable $i) {} }
        return [null, null, "koneksi $kind billing '$billing' gagal/timeout — BLOCK fail-closed (audit87)", false];
    }
    $fail = function ($note) use ($conn) {
        try { $conn->close(); } catch (Throwable $i) {}
        return [null, null, $note, false];
    };
    try {
        if (!empty($blk['require_tls'])) {
            $r = $conn->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
            $row = $r ? $r->fetch_assoc() : null;
            if (!$row || trim((string)($row['Value'] ?? '')) === '') {
                return $fail("TLS $kind billing '$billing' tidak terbukti (Ssl_cipher kosong) — BLOCK (audit87)");
            }
        }
        $conn->query("SET @paylist_writer_version = 2");
        $conn->query($kind === 'ro'
            ? 'SET SESSION TRANSACTION READ ONLY'
            : 'SET SESSION TRANSACTION READ WRITE');
        // MariaDB lama: tx_read_only; baru: transaction_read_only.
        try {
            $r = $conn->query('SELECT CURRENT_USER() AS cu, @@session.transaction_read_only AS ro');
        } catch (Throwable $eRo) {
            $r = $conn->query('SELECT CURRENT_USER() AS cu, @@session.tx_read_only AS ro');
        }
        $row = $r ? $r->fetch_assoc() : null;
        $cuUser = $row ? explode('@', (string)$row['cu'])[0] : '';
        if (!$row || $cuUser !== $user
            || (int)$row['ro'] !== ($kind === 'ro' ? 1 : 0)) {
            return $fail("CURRENT_USER/sesi $kind billing '$billing' tidak terbukti — BLOCK (audit87)");
        }
        $grantsOk = $kind === 'ro'
            ? paylist_release_authority_grants_ok($conn, $cfg, (string)$pin['schema'])
            : paylist_release_authority_writer_grants_ok($conn, $pin);
        if (!$grantsOk) {
            return $fail("grant $kind billing '$billing' bukan " . ($kind === 'ro' ? 'SELECT-only scoped' : 'DML scoped') . " least-privilege — BLOCK (audit87)");
        }
    } catch (Throwable $e) {
        return $fail("verifikasi $kind billing '$billing' gagal — BLOCK fail-closed (audit87)");
    }
    $id = paylist_release_authority_db_identity($conn);
    if ($id === null || !paylist_release_authority_pin_match($pin, $id)) {
        return $fail("identitas DB billing '$billing' tidak cocok pin config — BLOCK pin mismatch (audit87)");
    }
    return [$conn, (string)$pin['schema'], null, true];
}

// Koneksi RO billing lain: SELALU koneksi terpisah blok ro
// (tanpa fallback primer), timeout, TLS bila wajib,
// CURRENT_USER, sesi read-only, grant SELECT-only, pin.
// [mysqli|null, schema, errorNote, closeAfter=true]
function paylist_release_authority_other_conn(mysqli $db, array $cfg, $otherName, array $otherPin) {
    return paylist_release_authority_billing_conn($cfg, $otherName, 'ro');
}

// Fsync direktori wajib. false bila tidak terbukti.
function paylist_release_authority_fsync_dir($dir) {
    if (!function_exists('fsync')) return false;
    $dh = @fopen($dir, 'r');
    if ($dh === false) return false;
    $ok = false;
    try { $ok = fsync($dh); } catch (Throwable $e) { $ok = false; }
    fclose($dh);
    return $ok === true;
}
// Kanonik rekursif untuk hash rantai journal.
function paylist_release_journal_canonical($v) {
    if (is_array($v)) {
        $isList = array_keys($v) === range(0, count($v) - 1);
        if (!$isList) ksort($v);
        foreach ($v as $k => $x) $v[$k] = paylist_release_journal_canonical($x);
    }
    return $v;
}
function paylist_release_journal_record_hash(array $rec) {
    unset($rec['record_sha256']);
    $j = json_encode(paylist_release_journal_canonical($rec), JSON_UNESCAPED_SLASHES);
    return $j === false ? '' : hash('sha256', (string)($rec['prev_sha256'] ?? '') . '|' . $j);
}
// Baca+verifikasi journal penuh: wajib ada, identitas terpin,
// genesis persis, seq/prev/hash berantai, authority sama.
// Hilang/kosong/terpotong/rollback-ke-prefix-tanpa-genesis/
// diganti = error BLOCK (tidak pernah dibaca sebagai kosong).
// [records|null, errorNote]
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
function paylist_release_journal_anchor_file_ok(array $cfg, $path) {
    if (is_link($path) || !is_file($path)) return false;
    $st = @stat($path);
    if ($st === false || (($st['mode'] & 0007)) !== 0) return false;
    if ((int)$st['gid'] !== (int)$cfg['trusted_group_gid']
        || ((($st['mode'] & 0070)) & ~0060) !== 0) return false;
    $owners91 = array_merge(
        [(int)$cfg['trusted_owner_uid']],
        $cfg['cli_actor_uids'][$cfg['actors']['operator']] ?? [],
        $cfg['cli_actor_uids'][$cfg['actors']['backup']] ?? []);
    return in_array((int)$st['uid'], $owners91, true);
}
function paylist_release_journal_anchor_read(array $cfg) {
    // [anchor|null, errorNote|null, missingBool]
    $path = paylist_release_journal_anchor_path($cfg);
    if (!file_exists($path) && !is_link($path)) {
        return [null, 'anchor head journal hilang — freshness journal tidak terbukti independen, BLOCK; reconcile read-only saja, repair wajib release_enabled=false + trusted recorded head/seq independen (audit91)', true];
    }
    if (is_link($path) || !is_file($path)
        || !paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'], true)
        || !paylist_release_journal_anchor_file_ok($cfg, $path)) {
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
        return [null, 'anchor head journal korup/tidak persis authority/genesis — BLOCK fail-closed; repair wajib release_enabled=false + trusted recorded head/seq independen, anchor korup dikarantina (audit91)', false];
    }
    return [$a, null, false];
}
function paylist_release_journal_anchor_write(array $cfg, array $records, $provenance = null) {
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
    }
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
// Audit91: status anchor TANPA menulis apa pun.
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
function paylist_release_authority_audit_read(array $cfg, $anchorMode = 'strict') {
    $path = (string)$cfg['audit_log_path'];
    if (!file_exists($path)) {
        return [null, 'journal otoritas hilang — BLOCK kontinuitas, tidak dibuat ulang kosong; rekonsiliasi DB+journal owner wajib (audit87)'];
    }
    if (!paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {
        return [null, 'journal otoritas ownership/mode/symlink tidak aman — BLOCK (audit87)'];
    }
    $st = @stat($path);
    if ($st === false
        || (int)$st['dev'] !== (int)$cfg['journal_identity']['device']
        || (int)$st['ino'] !== (int)$cfg['journal_identity']['inode']) {
        return [null, 'identitas journal device/inode tidak persis pin (diganti/host-local) — BLOCK kontinuitas (audit87)'];
    }
    $fh = @fopen($path, 'rb');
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
    return [$records, null];
}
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
    // Audit94-B pin identitas provisi: wajib, persis authority
    // + genesis config. Config lama tanpa pin = BLOCK (juga
    // saat release_enabled=true; validate dipanggil selalu
    // bila blok checkpoint ada, absen+enabled BLOCK audit93).
    $prov = $cp['provisioning'] ?? null;
    if (!is_array($prov)
        || !in_array($prov['mode'] ?? '',
            ['bootstrap_genesis', 'established'], true)
        || preg_match('/^[A-Za-z0-9_-]{16,64}$/',
            (string)($prov['provision_id'] ?? '')) !== 1
        || ($prov['authority_id'] ?? '')
            !== (string)($cfg['authority_id'] ?? '')
        || ($prov['genesis_sha256'] ?? '')
            !== (string)($cfg['journal_identity']['genesis_sha256']
                ?? '')) {
        return $bad;
    }
    return [true, true, null];
}
// Audit94-B gerbang sink kosong (murni, teruji unit): null =
// boleh genesis; selain itu error BLOCK. Sink kosong hanya
// bootstrap_genesis eksplisit + journal tail seq0 persis.
// Established kosong/hilang dan kandidat lama tail>0 tidak
// pernah di-re-bootstrap/dibenarkan dari sink kosong.
function paylist_checkpoint_empty_sink_gate(array $cfg, $tailSeq) {
    $mode = (string)($cfg['checkpoint']['provisioning']['mode']
        ?? '');
    if ($mode !== 'bootstrap_genesis') {
        return 'sink checkpoint established kosong/hilang — '
            . 'BLOCK, tidak re-bootstrap; pulihkan riwayat '
            . 'tepercaya off-host + mode established, nol kredit '
            . '(audit94)';
    }
    if ((int)$tailSeq !== 0) {
        return 'sink checkpoint kosong tetapi kandidat journal '
            . 'tail seq ' . (int)$tailSeq . ' bukan genesis — '
            . 'BLOCK kandidat lama tidak dibenarkan dari sink '
            . 'kosong, nol kredit; migrasi journal existing '
            . 'hanya restore riwayat tepercaya teratestasi owner '
            . '(audit94)';
    }
    return null;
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
        'ts' => $body['ts'] ?? null,
        'provision_mode' => $body['provision_mode'] ?? null,
        'provision_id' => $body['provision_id'] ?? null,
        'established' => $body['established'] ?? null];
    $prov = $cfg['checkpoint']['provisioning'] ?? [];
    if (($body['authority_id'] ?? '') !== (string)$cfg['authority_id']
        || ($body['genesis_sha256'] ?? '')
            !== (string)$cfg['journal_identity']['genesis_sha256']
        || ($body['provision_id'] ?? '')
            !== (string)($prov['provision_id'] ?? '')
        || !in_array($body['provision_mode'] ?? '',
            ['bootstrap_genesis', 'established'], true)
        || !is_bool($body['established'] ?? null)
        || ($body['ts'] ?? null) !== $ts
        || !hash_equals(paylist_checkpoint_hmac($keyHex, $signed),
            (string)($body['hmac'] ?? ''))) {
        return [null, 'respons latest sink tidak terautentikasi HMAC persis authority/genesis/pin provisi — BLOCK (audit94)', false];
    }
    if ($status === 409
        && ($body['error'] ?? '') === 'BLOCK_CHECKPOINT_EMPTY') {
        // Signed-empty hanya bootstrap eksplisit belum
        // established di kedua sisi; selain itu established
        // hilang/kosong = BLOCK keras, empty=false agar
        // recovery tidak pernah mendorong kandidat apa pun.
        if (($prov['mode'] ?? '') === 'bootstrap_genesis'
            && ($body['provision_mode'] ?? '')
                === 'bootstrap_genesis'
            && ($body['established'] ?? null) === false) {
            return [null, 'sink checkpoint kosong bootstrap, genesis belum tercheckpoint — BLOCK sampai checkpoint-recover disabled genesis seq0 (audit94)', true];
        }
        return [null, 'sink checkpoint established kosong/hilang — BLOCK, tidak re-bootstrap; pulihkan riwayat tepercaya off-host, nol kredit (audit94)', false];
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
                $body['prev_checkpoint_sha256'] ?? null,
            'provision_id' => $body['provision_id'] ?? null,
            'established' => $body['established'] ?? null];
        return in_array($body['ack'] ?? '',
                ['appended', 'duplicate'], true)
            && ($body['provision_id'] ?? '')
                === (string)($cfg['checkpoint']['provisioning']
                    ['provision_id'] ?? '')
            && is_bool($body['established'] ?? null)
            && ((int)$record['seq'] !== 0
                || ($body['established'] ?? null) === true)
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
        if ($empty) {
            // Audit94-B: sink kosong hanya genesis seq0 pada
            // bootstrap eksplisit. Kandidat lama/established
            // BLOCK sebelum push apa pun, nol kredit.
            $gateErr = paylist_checkpoint_empty_sink_gate(
                $cfg, (int)$tail['seq']);
            if ($gateErr !== null) {
                $out['note'] = $gateErr;
                $out['authority_decision'] =
                    'BLOCK_CHECKPOINT_BOOTSTRAP';
                $out['checkpoint_pushed'] = 0;
                return $out;
            }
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

// Append JSONL durabel berantai: verifikasi rantai dulu di
// bawah lock otoritas pemanggil, seq/prev/hash diisi di sini,
// json_encode dicek, fwrite penuh, fflush, fsync WAJIB,
// readback persis. Berkas wajib pra-provisi identitas terpin.
function paylist_release_authority_audit_append(array $cfg, array $record) {
    if (!function_exists('fsync')) return false;
    // Audit93: setiap append journal (termasuk receipt_check)
    // tercheckpoint; tanpa config checkpoint append BLOCK.
    if (!paylist_checkpoint_configured($cfg)
        || !in_array($record['kind'] ?? '',
            paylist_checkpoint_kinds(), true)) {
        return false;
    }
    $path = (string)$cfg['audit_log_path'];
    if (!paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'], true)
        || !paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {
        return false;
    }
    [$records, $err] = paylist_release_authority_audit_read($cfg);
    if ($err !== null) return false;
    $tail = $records[count($records) - 1];
    // Audit93 pre-gate: latest sink persis tail sebelum
    // append; suffix tertunda/fork/sink mati = BLOCK nol
    // append baru, nol efek ekonomi sesudahnya.
    [$cpLatest, $cpErr] =
        paylist_checkpoint_assert_exact_tail($cfg, $records);
    if ($cpLatest === null) return false;
    $record['authority_id'] = (string)$cfg['authority_id'];
    $record['seq'] = count($records);
    $record['prev_sha256'] = (string)$tail['record_sha256'];
    $record['record_sha256'] = paylist_release_journal_record_hash($record);
    $line = json_encode($record, JSON_UNESCAPED_SLASHES);
    if ($line === false || json_last_error() !== JSON_ERROR_NONE) return false;
    $line .= "\n";
    $fh = @fopen($path, 'ab+');
    if ($fh === false) return false;
    $ok = false; $locked = false;
    try {
        $st = fstat($fh);
        if ($st === false || (($st['mode'] & 0007)) !== 0
            || (int)$st['gid'] !== (int)$cfg['trusted_group_gid']
            || (($st['mode'] & 0070) & ~0060) !== 0
            || (int)$st['dev'] !== (int)$cfg['journal_identity']['device']
            || (int)$st['ino'] !== (int)$cfg['journal_identity']['inode']) {
            throw new RuntimeException('identitas/mode journal tidak aman');
        }
        if (!flock($fh, LOCK_EX)) throw new RuntimeException('flock journal gagal');
        $locked = true;
        $before = fstat($fh);
        $sizeBefore = $before ? (int)$before['size'] : -1;
        if ($sizeBefore < 0) throw new RuntimeException('fstat journal gagal');
        $off = 0;
        while ($off < strlen($line)) {
            $w = fwrite($fh, substr($line, $off));
            if ($w === false || $w === 0) throw new RuntimeException('fwrite journal gagal');
            $off += $w;
        }
        if (!fflush($fh) || !fsync($fh)) throw new RuntimeException('fsync journal gagal');
        $after = fstat($fh);
        if (!$after || (int)$after['size'] !== $sizeBefore + strlen($line)
            || fseek($fh, $sizeBefore) !== 0) {
            throw new RuntimeException('ukuran journal tidak persis');
        }
        $back = fread($fh, strlen($line));
        $ok = ($back === $line);
    } catch (Throwable $e) { $ok = false; }
    finally {
        if ($locked) flock($fh, LOCK_UN);
        fclose($fh);
    }
    if (!$ok) return false;
    // Anchor head diperbarui atomik sesudah append durabel;
    // gagal anchor = append dilaporkan gagal fail-closed
    // (record mungkin sudah durabel, anchor tertinggal;
    // pemulihan hanya anchor-recover release_enabled=false
    // + trusted recorded head/seq persis tail, audit91).
    $records[] = $record;
    if (!paylist_release_journal_anchor_write($cfg, $records)) {
        return false;
    }
    // Audit93: ack checkpoint CAS record baru wajib sebelum
    // langkah berikut (apply ekonomi untuk reservasi/
    // decision; release baru untuk outcome). Gagal persisten
    // = record durabel suffix tertunda, append berikutnya
    // BLOCK pre-gate sampai checkpoint-recover disabled.
    return paylist_checkpoint_append_record($cfg, $record,
        (int)$tail['seq'], (string)$tail['record_sha256'],
        (string)$cpLatest['checkpoint_sha256']);
}

// Audit89/90: verifikasi berkas journal kandidat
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
    if ($uid === (int)($cfg['_web_uid'] ?? -1)) {
        return [false, 'uid CLI adalah uid web terpin — operasi journal dari identitas web ditolak (audit90)', 'BLOCK_ACTOR'];
    }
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
        || !paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'], true)) {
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
        // Audit93: manifest backup hanya dari tail yang
        // persis latest sink checkpoint (freshness off-host).
        $cpLatest93 = null;
        if (paylist_checkpoint_configured($cfg)) {
            [$cpLatest93, $cpErr93] =
                paylist_checkpoint_assert_exact_tail($cfg, $records);
            if ($cpLatest93 === null) {
                $out['note'] = $cpErr93 . ' — backup BLOCK (audit93)';
                $out['authority_decision'] = 'BLOCK_CHECKPOINT';
                return $out;
            }
        }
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
        [$brec, $berr, $bbytes] = paylist_release_journal_read_candidate($cfg, $dest);
        if ($berr !== null || count($brec) !== count($records)
            || (string)$brec[count($brec) - 1]['record_sha256'] !== (string)$tail['record_sha256']
            || !is_string($bbytes) || !hash_equals(hash('sha256', $bytes), hash('sha256', $bbytes))) {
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
            'actor' => trim((string)$actor), 'created_at' => date('Y-m-d H:i:s'),
            // Audit91: seq/head ini adalah trusted record
            // HANYA bila manifest dicatat off-host terpisah
            // dari snapshot journal+anchor yang sama; dua
            // berkas dari snapshot basi yang sama tidak
            // membuktikan freshness satu sama lain.
            'trusted_record' => ['seq' => (int)$tail['seq'],
                'head_sha256' => (string)$tail['record_sha256'],
                'source' => 'journal_backup_manifest'],
            'checkpoint_sha256' => $cpLatest93 !== null
                ? (string)$cpLatest93['checkpoint_sha256'] : null];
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
        $out['anchor_seq'] = (int)$tail['seq'];
        $out['anchor_head_sha256'] = (string)$tail['record_sha256'];
        $out['backup_path'] = $dest;
        $out['manifest'] = $manifest;
        $out['note'] = 'backup journal terverifikasi rantai+head di bawah lock; catat seq/head manifest off-host terpisah dari snapshot journal+anchor sebagai trusted record; restore/repair wajib release_enabled=false + trusted record persis + reconcile read-only (audit91)';
        return $out;
    } finally { paylist_release_authority_unlock($lockFh); }
}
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
    if (array_key_exists('trusted_record', $man)) {
        $tr = $man['trusted_record'];
        if (!is_array($tr)
            || ($tr['seq'] ?? null) !== (int)$man['seq']
            || (string)($tr['head_sha256'] ?? '') !== (string)$man['head_sha256']
            || (string)($tr['source'] ?? '') !== 'journal_backup_manifest') {
            return [null, 'trusted_record manifest backup journal tidak persis seq/head manifest — restore BLOCK (audit91)'];
        }
    }
    return [$man, null];
}
// Restore journal: HANYA CLI operator, release_enabled=false,
// di bawah lock yang sama (tidak ada old/new bersamaan di
// audit path). Kandidat diverifikasi rantai/genesis/manifest
// + divergensi DB + tidak stale terhadap journal aktif yang
// masih valid SEBELUM swap; stale = BLOCK tanpa menyentuh
// journal aktif. Swap temp->audit, aktif lama dikarantina.
// Sesudah swap config pin inode lama: release tetap BLOCK
// sampai owner re-pin identitas baru + reconcile lulus.
function paylist_release_authority_journal_restore($actor, $src, $trustedSeqRaw = null, $trustedHeadRaw = null) {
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
    [$trustedSeq, $trustedHead, $trustedErr] =
        paylist_release_journal_trusted_parse($trustedSeqRaw, $trustedHeadRaw);
    if ($trustedErr !== null) {
        $out['note'] = $trustedErr;
        $out['authority_decision'] = 'BLOCK_JOURNAL_STALE'; return $out;
    }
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
        [$records, $rerr, $bytes] = paylist_release_journal_read_candidate($cfg, $src);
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
        }
        // Stale terhadap journal aktif valid: kandidat wajib
        // memuat head aktif persis pada seq-nya (prefix yang
        // lebih pendek / cabang lain = stale/divergen).
        $auditPath = (string)$cfg['audit_log_path'];
        $currentExists = file_exists($auditPath) || is_link($auditPath);
        $curRec = null;
        if ($currentExists && !is_link($auditPath) && is_file($auditPath)
            && filesize($auditPath) > 0) {
            [$curRec, $curErr] = paylist_release_journal_read_candidate($cfg, $auditPath);
            if ($curErr !== null) $curRec = null;
        }
        [$anchor, $anchorErr, $anchorMissing] =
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
        }
        [$divDec, $divNote, $divStats] = paylist_release_authority_journal_db_divergence_records($cfg, $records);
        $out['journal_scan'] = $divStats;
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
        $preserveFailed = function ($tmpPath) use ($auditPath) {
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
        }
        $quarantine = null;
        if ($currentExists) {
            $quarantine = $auditPath . '.quarantine-' . date('YmdHis') . '-' . getmypid();
            if (file_exists($quarantine) || is_link($quarantine)
                || !@rename($auditPath, $quarantine)) {
                $out['failed_evidence_path'] = $preserveFailed($tmp);
                $out['note'] = 'karantina journal lama gagal, temp dipreservasi — restore BLOCK, tidak ada old/new bersamaan di audit path (audit90)';
                $out['authority_decision'] = 'BLOCK_JOURNAL_RESTORE'; return $out;
            }
        }
        if (!@rename($tmp, $auditPath)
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
        }
        $st = stat($auditPath);
        $out['ok'] = true;
        $out['journal_identity'] = ['device' => (int)$st['dev'], 'inode' => (int)$st['ino'],
            'genesis_sha256' => (string)$cfg['journal_identity']['genesis_sha256']];
        $out['seq'] = (int)$tail['seq'];
        $out['head_sha256'] = (string)$tail['record_sha256'];
        $out['quarantine_path'] = $quarantine;
        $out['trusted_recorded_seq'] = $trustedSeq;
        $out['trusted_recorded_head_sha256'] = $trustedHead;
        $out['note'] = 'journal ter-restore satu berkas di audit path; release tetap BLOCK sampai owner re-pin journal_identity ini + journal_anchor_provisioned=true + journal-reconcile read-only lulus + keputusan enable terpisah (audit91)';
        return $out;
    } finally { paylist_release_authority_unlock($lockFh); }
}
// Audit91: reconcile rutin READ-ONLY murni (operator/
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
        // Audit93: latest sink wajib persis tail; suffix
        // tertunda = BLOCK sampai checkpoint-recover disabled.
        $out['checkpoint_configured'] =
            paylist_checkpoint_configured($cfg);
        if (!empty($cfg['_release_enabled'])
            && !paylist_checkpoint_configured($cfg)) {
            $out['note'] = 'release enabled tanpa checkpoint off-host terkonfigurasi — BLOCK (audit93)';
            $out['authority_decision'] = 'BLOCK_CHECKPOINT';
            return $out;
        }
        if (paylist_checkpoint_configured($cfg)) {
            [$cpLatest93, $cpErr93] =
                paylist_checkpoint_assert_exact_tail($cfg, $records);
            if ($cpLatest93 === null) {
                $out['note'] = $cpErr93;
                $out['authority_decision'] = 'BLOCK_CHECKPOINT';
                return $out;
            }
            $out['checkpoint_seq'] = (int)$cpLatest93['seq'];
            $out['checkpoint_sha256'] =
                (string)$cpLatest93['checkpoint_sha256'];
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
}
// Provisi genesis journal (owner, release_enabled=false):
// hanya berkas audit absent/kosong; lock dibuat bila absent.
// Mengembalikan identitas untuk dipin owner ke config.
// Tidak pernah menimpa journal established.
function paylist_release_authority_journal_init($actor) {
    $out = ['ok' => false, 'applied' => false, 'note' => ''];
    $path = paylist_release_authority_config_path();
    $raw = @file_get_contents($path);
    $cfg = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($cfg) || (int)($cfg['version'] ?? 0) !== 3
        || ($cfg['release_enabled'] ?? null) !== false) {
        $out['note'] = 'init journal hanya config v3 release_enabled=false (provisi owner) — ditolak (audit87)';
        return $out;
    }
    $authorityId = trim((string)($cfg['authority_id'] ?? ''));
    $actors = is_array($cfg['actors'] ?? null) ? $cfg['actors'] : [];
    if (preg_match('/^[A-Za-z0-9._-]{8,128}$/', $authorityId) !== 1
        || trim((string)$actor) !== trim((string)($actors['operator'] ?? ''))) {
        $out['note'] = 'init journal hanya operator terdaftar + authority_id valid — ditolak (audit87)';
        return $out;
    }
    if (php_sapi_name() !== 'cli') {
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
    }
    $trustedUid = $cfg['trusted_owner_uid'] ?? null;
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
    }
    $lockPath = (string)($cfg['lock_path'] ?? '');
    $auditPath = (string)($cfg['audit_log_path'] ?? '');
    foreach ([$lockPath, $auditPath] as $pp) {
        if (!paylist_release_authority_parent_ok($pp, $trustedUid, $trustedGid, true)) {
            $out['note'] = 'parent lock/journal init wajib strict grup authority tanpa bit other di luar webroot — ditolak (audit90)';
            return $out;
        }
    }
    if (($cfg['journal_anchor_provisioned'] ?? null) === true) {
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
        && (!is_file($auditPath) || filesize($auditPath) > 0))) {
        $out['note'] = 'journal sudah established/tidak kosong — init ulang ditolak, rekonsiliasi owner wajib (audit87)';
        return $out;
    }
    if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
        $out['note'] = 'lockfile init tidak reguler/symlink — ditolak (audit87)';
        return $out;
    }
    foreach ([$lockPath, $auditPath] as $pp) {
        if (!file_exists($pp)) {
            $fh = @fopen($pp, 'cb');
            if ($fh === false) { $out['note'] = 'berkas provisi gagal dibuat — ditolak (audit87)'; return $out; }
            fclose($fh);
        }
        if (!@chgrp($pp, $trustedGid) || !@chmod($pp, 0660)
            || !paylist_release_authority_fsync_dir(dirname($pp))) {
            $out['note'] = 'chmod/fsync direktori provisi gagal — ditolak (audit87)';
            return $out;
        }
    }
    $genesis = [
        'kind' => 'authority_genesis',
        'checked_at' => date('Y-m-d H:i:s'),
        'authority_id' => $authorityId,
        'executor_billing' => (string)($cfg['executor_billing'] ?? ''),
        'actor' => trim((string)$actor),
        'seq' => 0,
        'prev_sha256' => str_repeat('0', 64),
    ];
    $genesis['record_sha256'] = paylist_release_journal_record_hash($genesis);
    $line = json_encode($genesis, JSON_UNESCAPED_SLASHES) . "\n";
    $fh = @fopen($auditPath, 'ab+');
    if ($fh === false) { $out['note'] = 'journal genesis gagal dibuka — ditolak (audit87)'; return $out; }
    $ok = false;
    try {
        if (!flock($fh, LOCK_EX)) throw new RuntimeException('flock');
        $st = fstat($fh);
        if (!$st || (int)$st['size'] !== 0) throw new RuntimeException('tidak kosong');
        if (fwrite($fh, $line) !== strlen($line) || !fflush($fh) || !fsync($fh)) {
            throw new RuntimeException('tulis genesis');
        }
        $ok = true;
    } catch (Throwable $e) { $ok = false; }
    finally { flock($fh, LOCK_UN); fclose($fh); }
    if (!$ok) { $out['note'] = 'genesis journal gagal tertulis durabel — ditolak (audit87)'; return $out; }
    $anchorCfg = ['audit_log_path' => $auditPath,
        'authority_id' => $authorityId,
        'journal_identity' => ['genesis_sha256' => $genesis['record_sha256']],
        'trusted_group_gid' => $trustedGid];
    if (!paylist_release_journal_anchor_write($anchorCfg, [$genesis],
        ['anchor_established_via' => 'init-genesis',
         'anchor_established_by' => trim((string)$actor),
         'anchor_established_at' => date('Y-m-d H:i:s'),
         'trusted_recorded_seq' => 0,
         'trusted_recorded_head_sha256' => $genesis['record_sha256']])) {
        $out['note'] = 'anchor head genesis gagal tertulis — init BLOCK, journal genesis dipreservasi untuk rekonsiliasi owner (audit90)';
        $out['authority_decision'] = 'BLOCK_JOURNAL';
        return $out;
    }
    $js = stat($auditPath); $ls = stat($lockPath);
    $out['ok'] = true;
    $out['journal_identity'] = ['device' => (int)$js['dev'], 'inode' => (int)$js['ino'],
        'genesis_sha256' => $genesis['record_sha256']];
    $out['lock_identity'] = ['device' => (int)$ls['dev'], 'inode' => (int)$ls['ino']];
    $out['note'] = 'genesis journal+anchor terprovisi; owner pin journal_identity+lock_identity+journal_anchor_provisioned=true ke config + reconcile read-only lulus sebelum keputusan enable terpisah (audit91)';
    return $out;
}
// Audit91: identity read-only (gate uid operator/backup di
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
}

// Audit90: gate CLI operator/backup (uid allowlist, bukan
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
// Audit91: dialek callback release dari nama fungsi tree.
// qris_* hanya untuk billing dialek qris, paylist_* hanya
// dialek paylist; closure/tidak dikenal = null (tanpa klaim
// dialek, jalur CLI selalu nama fungsi tree eksplisit).
function paylist_release_authority_callback_dialect($releaseFn) {
    if (!is_string($releaseFn)) return null;
    if (strpos($releaseFn, 'qris_') === 0) return 'qris';
    if (strpos($releaseFn, 'paylist_') === 0) return 'paylist';
    return null;
}
// Audit90/91: koneksi CLI operator/backup dari config
// otoritas — CLI tidak membaca db_config primer web, sehingga
// backup uid berbeda tidak perlu akses kredensial web dan
// web uid tidak bisa membuka koneksi ini (config tak terbaca
// web). Audit91: uid wajib operator/backup terdaftar (union,
// bukan hanya peran aktif — aktor peran non-aktif ditolak
// otoritas aktor, bukan di gerbang koneksi), bukan uid web.
// [mysqli|null, errorNote|null]
function paylist_release_authority_cli_conn($billing, $kind) {
    if (php_sapi_name() !== 'cli') {
        return [null, 'koneksi CLI otoritas hanya CLI host eksekutor — BLOCK_CLI_ONLY (audit90)'];
    }
    [$cfg, $err] = paylist_release_authority_config(['allow_disabled' => true]);
    if ($cfg === null) return [null, $err];
    $uid91 = paylist_release_authority_euid();
    if ($uid91 === (int)($cfg['_web_uid'] ?? -1)) {
        return [null, 'uid CLI adalah uid web terpin — koneksi otoritas ditolak (audit90)'];
    }
    $union91 = array_merge(
        $cfg['cli_actor_uids'][$cfg['actors']['operator']] ?? [],
        $cfg['cli_actor_uids'][$cfg['actors']['backup']] ?? []);
    if ($uid91 <= 0 || !in_array($uid91, $union91, true)) {
        return [null, 'uid CLI bukan operator/backup terdaftar — koneksi otoritas ditolak (audit91)'];
    }
    if (!isset($cfg['billings'][$billing])) {
        return [null, 'billing CLI tidak terdaftar config — BLOCK (audit90)'];
    }
    [$conn, $schema, $cerr] = paylist_release_authority_billing_conn($cfg, $billing, $kind);
    if ($cerr !== null) return [null, $cerr];
    return [$conn, null];
}
// Audit91: koneksi ENTRY otoritas CLI release/handoff/closure.
// Selalu billing eksekutor terpin config (executor_billing),
// kind RO scoped (SELECT-only skema eksekutor, TLS, pin
// schema/server_id/hostname, CURRENT_USER, sesi read-only):
// otoritas hanya membaca identitas pin dari entry, writer
// tujuan/origin scoped dibuka sendiri per destination/origin
// di bawah lock. Bukan writer billing tree (regresi audit90
// bayarQR=v2new -> BLOCK_NON_EXECUTOR), bukan db_config web,
// tidak bergantung peran aktif. Pin eksekutor tidak
// dilemahkan: entry billing lain tetap BLOCK_NON_EXECUTOR di
// run/closure, entry host/pin salah BLOCK di sini.
// [mysqli|null, executorBilling|null, errorNote|null, decision|null]
function paylist_release_authority_cli_executor_conn() {
    if (php_sapi_name() !== 'cli') {
        return [null, null, 'entry CLI otoritas hanya CLI host eksekutor — BLOCK_CLI_ONLY (audit91)', 'BLOCK_CLI_ONLY'];
    }
    [$cfg, $err] = paylist_release_authority_config(['allow_disabled' => true]);
    if ($cfg === null) return [null, null, $err, 'BLOCK_DISABLED'];
    $uid91 = paylist_release_authority_euid();
    if ($uid91 === (int)($cfg['_web_uid'] ?? -1)) {
        return [null, null, 'uid CLI adalah uid web terpin — entry otoritas ditolak (audit91)', 'BLOCK_ACTOR'];
    }
    $union91 = array_merge(
        $cfg['cli_actor_uids'][$cfg['actors']['operator']] ?? [],
        $cfg['cli_actor_uids'][$cfg['actors']['backup']] ?? []);
    if ($uid91 <= 0 || !in_array($uid91, $union91, true)) {
        return [null, null, 'uid CLI bukan operator/backup terdaftar — entry otoritas ditolak (audit91)', 'BLOCK_ACTOR'];
    }
    $executor91 = (string)$cfg['executor_billing'];
    [$conn, $schema, $cerr] = paylist_release_authority_billing_conn($cfg, $executor91, 'ro');
    if ($cerr !== null) {
        $dec91 = strpos((string)$cerr, 'pin') !== false
            ? 'BLOCK_PIN_MISMATCH' : 'BLOCK_UNVERIFIABLE';
        return [null, $executor91, $cerr, $dec91];
    }
    return [$conn, $executor91, null, null];
}

// Lock eksklusif timeout fail-closed + instrumentasi wait.
function paylist_release_authority_lock(array $cfg) {
    $path = (string)$cfg['lock_path'];
    if (!paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'], true)
        || !paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {
        return [null, 0, 'lockfile otoritas hilang/ownership/mode/symlink/parent strict tidak aman — ditolak fail-closed, tidak dibuat ulang (audit90)'];
    }
    $fh = @fopen($path, 'cb');
    if ($fh === false) {
        return [null, 0, 'lockfile otoritas release tidak bisa dibuka — ditolak fail-closed (audit87)'];
    }
    $st = fstat($fh);
    if ($st === false || (($st['mode'] & 0007)) !== 0
            || (int)$st['gid'] !== (int)$cfg['trusted_group_gid']
            || (($st['mode'] & 0070) & ~0060) !== 0
        || (int)$st['dev'] !== (int)$cfg['lock_identity']['device']
        || (int)$st['ino'] !== (int)$cfg['lock_identity']['inode']) {
        fclose($fh);
        return [null, 0, 'identitas lockfile device/inode tidak persis pin (diganti/host-local, lock tidak terbukti bersama) — ditolak fail-closed (audit87)'];
    }
    $deadline = microtime(true) + (int)$cfg['lock_timeout_seconds'];
    $t0 = microtime(true);
    while (true) {
        if (flock($fh, LOCK_EX | LOCK_NB)) {
            return [$fh, (int)round((microtime(true) - $t0) * 1000), null];
        }
        if (microtime(true) >= $deadline) {
            fclose($fh);
            return [null, (int)round((microtime(true) - $t0) * 1000),
                'lock otoritas release sibuk melewati timeout — ditolak fail-closed, nol kredit baru (audit87)'];
        }
        usleep(20000);
    }
}
function paylist_release_authority_unlock($fh) {
    if (is_resource($fh)) {
        try { flock($fh, LOCK_UN); } catch (Throwable $e) {}
        fclose($fh);
    }
}
function paylist_release_authority_fail(array $ctx, $decision, $note, $applied = false) {
    $out = is_array($ctx['result_base'] ?? null) ? $ctx['result_base'] : [];
    $out['ok'] = false;
    $out['applied'] = $applied;
    $out['note'] = $note;
    $out['authority_decision'] = $decision;
    if ($applied === null) $out['commit_status'] = 'UNKNOWN';
    return $out;
}
function paylist_release_authority_instrumentation(array $cfg, $waitMs) {
    $sid = function_exists('session_id') ? (string)session_id() : '';
    return [
        'config_digest' => $cfg['_digest'],
        'authority_id' => (string)$cfg['authority_id'],
        'executor_billing' => (string)$cfg['executor_billing'],
        'lock_wait_ms' => (int)$waitMs,
        'pid' => getmypid(),
        'sapi' => php_sapi_name(),
        'session_sha256' => $sid !== '' ? hash('sha256', $sid) : null,
        'uid' => paylist_release_authority_euid(),
    ];
}

// Helper commit unknown-safe. Commit gagal/ack hilang =
// PaylistCommitUnknownException; pemanggil WAJIB menjawab
// UNKNOWN applied=null, tidak mengklaim nol kredit.
// Injeksi ack hilang hanya CLI + config allow_fault_
// injection=true + env PAYLIST_AUDIT86_INJECT_COMMIT_N
// (commit ke-N proses ini benar-benar commit lalu ack
// disimulasikan hilang). Default mati.
function paylist_release_authority_fault_mode() {
    $cfg = $GLOBALS['paylist_release_authority_cfg'] ?? null;
    if (php_sapi_name() !== 'cli' || !is_array($cfg)
        || empty($cfg['allow_fault_injection'])) return [null, 0];
    $raw = trim((string)(getenv('PAYLIST_AUDIT87_INJECT') ?: ''));
    if (preg_match('/^(ack_lost|kill_before_commit|kill_after_commit|reconcile_fail):([1-9][0-9]*)$/', $raw, $m) === 1) {
        return [$m[1], (int)$m[2]];
    }
    $legacy = (int)(getenv('PAYLIST_AUDIT86_INJECT_COMMIT_N') ?: 0);
    if ($legacy > 0) return ['ack_lost', $legacy];
    return [null, 0];
}

// Audit91-composed staging-only: crash proses sungguhan
// (SIGKILL, lock lepas oleh OS) di titik bernama, hanya CLI +
// allow_fault_injection=true + env PAYLIST_AUDIT91_CRASH.
// Default mati; production menolak allow_fault_injection.
function paylist_release_authority_crash_inject(array $cfg, $point) {
    if (php_sapi_name() !== 'cli' || empty($cfg['allow_fault_injection'])) return;
    if (trim((string)(getenv('PAYLIST_AUDIT91_CRASH') ?: '')) !== $point) return;
    if (function_exists('posix_kill') && function_exists('posix_getpid')) {
        posix_kill(posix_getpid(), 9);
    }
    exit(137);
}
function paylist_release_authority_commit(mysqli $db) {
    return paylist_release_authority_with_strict_mysqli(
        function () use ($db) {
            return paylist_release_authority_commit_inner($db);
        });
}
function paylist_release_authority_commit_inner(mysqli $db) {
    static $commitSeq = 0;
    $commitSeq++;
    [$mode, $injectN] = paylist_release_authority_fault_mode();
    $inject = $mode !== null && $injectN === $commitSeq;
    if ($inject && $mode === 'kill_before_commit') {
        // Putus koneksi DB sungguhan sebelum commit: transaksi
        // rollback di server, ack tidak pernah diterima.
        try { $db->query('KILL CONNECTION_ID()'); } catch (Throwable $ignored) {}
        $GLOBALS['paylist_release_authority_commit_unknown_injected'] = true;
        throw new PaylistCommitUnknownException(
            'injeksi koneksi DB putus sebelum commit (harness iso audit87)');
    }
    try {
        $ok = $db->commit();
    } catch (Throwable $e) {
        throw new PaylistCommitUnknownException(
            'commit ack tidak diketahui: ' . $e->getMessage(), 0, $e);
    }
    if ($ok === false) {
        throw new PaylistCommitUnknownException('commit mengembalikan false — ack tidak diketahui');
    }
    if ($inject && $mode === 'kill_after_commit') {
        try { $db->query('KILL CONNECTION_ID()'); } catch (Throwable $ignored) {}
        $GLOBALS['paylist_release_authority_commit_unknown_injected'] = true;
        throw new PaylistCommitUnknownException(
            'injeksi koneksi DB putus sesudah commit, ack hilang (harness iso audit87)');
    }
    if ($inject && $mode === 'ack_lost') {
        $GLOBALS['paylist_release_authority_commit_unknown_injected'] = true;
        throw new PaylistCommitUnknownException(
            'injeksi ack commit hilang sesudah commit (harness iso audit87)');
    }
    return true;
}

// Identitas origin stabil + tuple immutable.
function paylist_release_origin_hash($billing, $logId, $dedupe) {
    return hash('sha256', (string)$billing . '|' . (int)$logId . '|' . (string)$dedupe);
}
function paylist_release_tuple_immutable(array $t) {
    return [
        'evidence_sha256' => (string)($t['evidence_sha256'] ?? ''),
        'provider' => (string)($t['provider'] ?? ''),
        'paid_at' => (string)($t['paid_at'] ?? ''),
        'amount' => (int)($t['amount'] ?? 0),
        'destination_billing' => (string)($t['destination_billing'] ?? ''),
        'destination_payment_id' => (int)($t['destination_payment_id'] ?? 0),
        'destination_target' => (string)($t['destination_target'] ?? ''),
    ];
}
function paylist_release_tuple_immutable_hash(array $t) {
    $j = json_encode(paylist_release_tuple_immutable($t), JSON_UNESCAPED_SLASHES);
    return $j === false ? '' : hash('sha256', $j);
}
// Reservasi origin durabel sebelum settlement. Di bawah
// lock otoritas. [ok, decision, note, existingRecord|null]
function paylist_release_origin_reserve(array $cfg, array $origin, array $tuple, array $meta) {
    $originHash = paylist_release_origin_hash(
        $origin['billing'], $origin['log_id'], $origin['dedupe_key']);
    $tuple = paylist_release_tuple_immutable($tuple);
    $tupleHash = paylist_release_tuple_immutable_hash($tuple);
    [$records, $err] = paylist_release_authority_audit_read($cfg);
    if ($err !== null) return [false, 'BLOCK_AUDIT', $err, null];
    foreach ($records as $rec) {
        if (($rec['kind'] ?? '') !== 'origin_reservation') continue;
        if ((string)($rec['origin_hash'] ?? '') !== $originHash) continue;
        if ((string)($rec['tuple_sha256'] ?? '') === $tupleHash) {
            return [true, 'RESERVATION_IDEMPOTENT',
                'reservasi origin tuple identik sudah durabel (audit87)', $rec];
        }
        return [false, 'BLOCK_ORIGIN_CONFLICT',
            'origin hold sudah tereservasi tuple berbeda (evidence/provider/paid_at/amount/destination immutable) — BLOCK konflik, nol kredit baru, rekonsiliasi operator SLA <=24 jam (audit86)',
            $rec];
    }
    $record = array_merge($meta, [
        'kind' => 'origin_reservation',
        'checked_at' => date('Y-m-d H:i:s'),
        'origin_billing' => (string)$origin['billing'],
        'origin_log_id' => (int)$origin['log_id'],
        'origin_dedupe_key' => (string)$origin['dedupe_key'],
        'origin_hash' => $originHash,
        'tuple' => $tuple,
        'tuple_sha256' => $tupleHash,
    ]);
    if (!paylist_release_authority_audit_append($cfg, $record)) {
        return [false, 'BLOCK_AUDIT',
            'reservasi origin tidak tertulis durabel di journal bersama — nol kredit (audit87)', null];
    }
    return [true, 'RESERVATION_CREATED', 'reservasi origin durabel sebelum settlement (audit87)', $record];
}
function paylist_release_authority_find_records(array $cfg, $kind, $originHash) {
    [$records, $err] = paylist_release_authority_audit_read($cfg);
    if ($err !== null) return [null, $err];
    $out = [];
    foreach ($records as $rec) {
        if (($rec['kind'] ?? '') === $kind
            && (string)($rec['origin_hash'] ?? '') === (string)$originHash) {
            $out[] = $rec;
        }
    }
    return [$out, null];
}


// Audit115 provenance gate (re-audit audit114
// review-7977886126): argumen --merchant-account adalah
// atestasi operator, BUKAN bukti, dan string tujuan yang
// cocok saja bukan bukti. Verifikasi otoritatif eksternal
// (API merchant) tidak tersedia di kandidat/iso, jadi
// gerbang ini TIDAK mengklaim otoritatif: tiap release
// manual wajib evidence reference nonsecret terstruktur
//   v1:<source>:<provider>:<account>:<amount>:<order>:<txn>
// source merchant-app|merchant-dashboard (lainnya boleh
// bank-statement) yang diverifikasi format/sumbernya dan
// dicocokkan persis ke transaksi/akun/nominal/order:
// provider hasil klasifikasi exact, account pin tujuan,
// nominal log, idtrx invoice tujuan, dan txn = evidence
// key kanonis (Shopee: digit receipt_ref kanonis persis).
// Reference sah tercatat di journal existing (reservasi/
// decision/outcome). Hilang/malformed/ambigu/konflik =
// held nol kredit. Residual human-review (operator bisa
// saja mengarang reference yang cocok) butuh penerimaan
// eksplisit owner untuk MVP manual; jangan klaim bukti
// otoritatif. Gerbang berjalan sebelum reservasi origin
// (percobaan salah tidak meracuni tuple).
// Klasifikasi provider/package exact dari provider_packages
// config terpin, bukan substring: package tak dikenal =
// unknown held; receipt_ref non-kanonis atau bertentangan
// dengan package exact = conflicting held.

// Klasifikasi exact: [provider|null, conflict, canonicalReceipt|null, package]
// Union provider_packages semua billing menentukan provider
// package; kecocokan account tujuan dicek terpisah.
function paylist_release_authority_classify_provenance(array $cfg, $pkgRaw, $receiptRaw) {
    $pkg = trim((string)$pkgRaw);
    $receipt = trim((string)$receiptRaw);
    $provider = null;
    $conflict = false;
    foreach ((array)($cfg['billings'] ?? []) as $b) {
        foreach ((array)($b['provider_packages'] ?? []) as $prov => $list) {
            if (is_array($list) && in_array($pkg, $list, true)) {
                if ($provider !== null && $provider !== $prov) $conflict = true;
                $provider = $prov;
            }
        }
    }
    $canonical = null;
    if ($receipt !== '') {
        if (preg_match('/^shopee:([0-9]{12,})$/', $receipt) === 1) {
            $canonical = $receipt;
            // Receipt kanonis Shopee hanya konsisten dengan
            // package merchant exact terdaftar; package lain
            // (konsumen/spoof substring parser hulu) konflik.
            if ($provider !== 'shopeepay') $conflict = true;
        } else {
            $conflict = true;
        }
    }
    return [$provider, $conflict, $canonical, $pkg];
}

// [ok, decision, note, fields]
function paylist_release_authority_provenance_gate(array $cfg, array $ctx, $destination, $provider, $provRow, $amount, $orderIdtrx) {
    $account = trim((string)($cfg['billings'][$destination]['account'] ?? ''));
    $attested = trim((string)($ctx['merchant_account'] ?? ''));
    $evidenceRef = trim((string)($ctx['merchant_evidence_ref'] ?? ''));
    [$pkgProvider, $conflict, $canonical, $pkg] =
        paylist_release_authority_classify_provenance($cfg,
            $provRow['source_pkg'] ?? '', $provRow['receipt_ref'] ?? '');
    $fields = ['provenance_provider' => $pkgProvider,
        'provenance_package' => $pkg !== '' ? $pkg : null,
        'canonical_receipt_ref' => $canonical,
        'merchant_account_attested' => $attested !== '' ? $attested : null,
        'destination_account' => $account,
        'merchant_evidence_ref' => null,
        'evidence_source' => null,
        'evidence_txn' => null];
    if (isset($provRow['amount']) && (int)$provRow['amount'] !== (int)$amount) {
        return [false, 'BLOCK_PROVENANCE_CONFLICT',
            'nominal baris provenance tidak persis nominal release — held nol kredit (audit115)', $fields];
    }
    if ($conflict) {
        return [false, 'BLOCK_PROVENANCE_CONFLICT',
            'provenance package/receipt_ref konflik atau receipt non-kanonis — held nol kredit, rekonsiliasi operator (audit115)', $fields];
    }
    if ($pkgProvider === null) {
        return [false, 'BLOCK_PROVENANCE_UNKNOWN',
            'package provenance tidak termasuk identifier exact terdaftar provider_packages — unknown held nol kredit (audit115)', $fields];
    }
    if ($provider !== $pkgProvider) {
        return [false, 'BLOCK_PROVENANCE_MISMATCH',
            "provider bukti '$provider' tidak persis provenance package exact log '$pkgProvider' — held nol kredit, rekonsiliasi operator (audit115)", $fields];
    }
    $providers = $cfg['billings'][$destination]['providers'] ?? null;
    $destPkgs = $cfg['billings'][$destination]['provider_packages'][$provider] ?? null;
    if (!is_array($providers) || !in_array($provider, $providers, true)
        || !is_array($destPkgs) || !in_array($pkg, $destPkgs, true)) {
        return [false, 'BLOCK_PROVENANCE_ACCOUNT',
            "provider/package exact bukan milik account tujuan '$account' menurut config otoritas — held nol kredit, event milik account lain (audit115)", $fields];
    }
    if ($attested !== '' && $attested !== $account) {
        return [false, 'BLOCK_PROVENANCE_ACCOUNT',
            "atestasi merchant-account menunjuk account '$attested' bukan account tujuan '$account' — held nol kredit (audit115)", $fields];
    }
    // Evidence reference wajib tiap release manual;
    // --merchant-account saja tidak pernah cukup.
    $parts = $evidenceRef === '' ? [] : explode(':', $evidenceRef);
    if (count($parts) !== 7 || $parts[0] !== 'v1') {
        return [false, 'BLOCK_PROVENANCE_EVIDENCE',
            'merchant evidence reference wajib format v1:<source>:<provider>:<account>:<amount>:<order>:<txn> dari pemeriksaan merchant-app/dashboard — atestasi --merchant-account saja bukan bukti, held nol kredit (audit115)', $fields];
    }
    [, $source, $refProvider, $refAccount, $refAmount, $refOrder, $refTxn] = $parts;
    $sources = $provider === 'lainnya'
        ? ['merchant-app', 'merchant-dashboard', 'bank-statement']
        : ['merchant-app', 'merchant-dashboard'];
    [, $evidenceKey, $verr] = paylist_release_authority_validate_input_any(
        (string)($ctx['actor'] ?? ''), trim((string)($ctx['evidence'] ?? '')),
        $provider, (string)($ctx['paid_at'] ?? ''));
    $order = trim((string)$orderIdtrx);
    $txnOk = $verr === null && ($provider === 'shopeepay'
        ? (preg_match('/^[0-9]{12,}$/', $refTxn) === 1
            && $evidenceKey === 'shopee:' . $refTxn
            && ($canonical === null || $canonical === $evidenceKey))
        : (preg_match('/^[a-z0-9]{6,191}$/', $refTxn) === 1
            && $refTxn === $evidenceKey));
    if (!in_array($source, $sources, true)
        || $refProvider !== $provider
        || $refAccount !== $account
        || preg_match('/^[0-9]+$/', $refAmount) !== 1
        || (int)$refAmount !== (int)$amount
        || $order === '' || $refOrder !== $order
        || !$txnOk) {
        return [false, 'BLOCK_PROVENANCE_EVIDENCE',
            'merchant evidence reference tidak persis source/provider/account/nominal/order/transaksi release ini — ambigu/konflik held nol kredit (audit115)', $fields];
    }
    $fields['merchant_evidence_ref'] = $evidenceRef;
    $fields['evidence_source'] = $source;
    $fields['evidence_txn'] = $refTxn;
    return [true, null, null, $fields];
}

function paylist_release_authority_cross_check(array $cfg, array $ctx, $destination, $destLogId) {
    $conns = [];
    $closeAll = function () use (&$conns) {
        foreach ($conns as $c) { try { $c->close(); } catch (Throwable $i) {} }
        $conns = [];
    };
    $evidence = trim((string)($ctx['evidence'] ?? ''));
    [$provider, $evidenceKey, $verr] = paylist_release_authority_validate_input_any(
        (string)($ctx['actor'] ?? ''), $evidence,
        (string)($ctx['provider'] ?? ''), (string)($ctx['paid_at'] ?? ''));
    if ($verr !== null) {
        return ['BLOCK_UNVERIFIABLE', null, $verr . ' — ditolak otoritas release (audit87)', $closeAll];
    }
    $runs = paylist_release_authority_evidence_runs_any($evidence);
    $digits = count($runs) === 1 ? $runs[0] : null;
    $found = [];
    $ignoredForeignWatchAll = [];
    foreach (array_keys($cfg['billings']) as $billing) {
        [$conn, $schema, $err] = paylist_release_authority_billing_conn($cfg, $billing, 'ro');
        if ($err !== null) return ['BLOCK_PIN_MISMATCH', null, $err, $closeAll];
        $conns[] = $conn;
        $f = paylist_cross_receipt_find_in_schema($conn, $schema, $evidenceKey, $digits,
            paylist_release_authority_dialect($cfg, $billing));
        if ($f === null) {
            return ['BLOCK_UNVERIFIABLE', null,
                "tabel receipt billing '$billing' tidak terbaca — BLOCK fail-closed (audit87)", $closeAll];
        }
        // Audit114/115 reverse-order: pengecualian foreign-
        // watch sempit HANYA untuk watch auto target 0 atas
        // log pemilik yang terbukti unbound+unapplied:
        // klasifikasi package exact provider asing bagi
        // account pemilik, belum applied, dan nol ikatan
        // evidence/manual-release/receipt-claim serta nol
        // entri cross-check lain atas log yang sama. Watch
        // manual/settled, provider sah account itu, binding,
        // manual release, receipt claim tetap memblokir
        // persis seperti sebelumnya. Gagal baca fail-closed.
        $ignoredForeignWatch = [];
        if ($digits !== null && $digits !== '') {
            $tb114 = paylist_release_authority_tables($cfg, $billing);
            $watchTable114 = $tb114['prefix'] . 'evidence_watch';
            $kept114 = [];
            foreach ($f as $entry114) {
                if (($entry114['table'] ?? '') !== $watchTable114) {
                    $kept114[] = $entry114;
                    continue;
                }
                $otherEntries115 = 0;
                foreach ($f as $other115) {
                    if ($other115 !== $entry114
                        && (int)($other115['log_id'] ?? 0) === (int)$entry114['log_id']) {
                        $otherEntries115++;
                    }
                }
                try {
                    $st114 = $conn->prepare("SELECT provider, target_id FROM `$schema`.`$watchTable114` WHERE digits = ? AND log_id = ? LIMIT 1");
                    $st114->bind_param('si', $digits, $entry114['log_id']);
                    $st114->execute();
                    $watch114 = $st114->get_result()->fetch_assoc();
                    $st114->close();
                    $st114 = $conn->prepare("SELECT source_pkg, receipt_ref, applied_at FROM `$schema`.`{$tb114['log']}` WHERE id = ? LIMIT 1");
                    $st114->bind_param('i', $entry114['log_id']);
                    $st114->execute();
                    $ownerLog114 = $st114->get_result()->fetch_assoc();
                    $st114->close();
                    $bound115 = 0;
                    foreach ([$tb114['bindings'], $tb114['releases'],
                              $tb114['prefix'] . 'receipt_claims'] as $bindTable115) {
                        $st114 = $conn->prepare("SELECT COUNT(*) AS n FROM `$schema`.`$bindTable115` WHERE log_id = ?");
                        $st114->bind_param('i', $entry114['log_id']);
                        $st114->execute();
                        $bound115 += (int)($st114->get_result()->fetch_assoc()['n'] ?? 0);
                        $st114->close();
                    }
                } catch (Throwable $e114) {
                    return ['BLOCK_UNVERIFIABLE', null,
                        "jangkar watch billing '$billing' tidak terbaca — BLOCK fail-closed (audit115)", $closeAll];
                }
                [$ownerProvider114, $ownerConflict115] =
                    paylist_release_authority_classify_provenance($cfg,
                        $ownerLog114['source_pkg'] ?? '',
                        $ownerLog114['receipt_ref'] ?? '');
                $ownerProviders114 = $cfg['billings'][$billing]['providers'] ?? [];
                if (is_array($watch114) && is_array($ownerLog114)
                    && (string)($watch114['provider'] ?? '') === 'auto'
                    && (int)($watch114['target_id'] ?? -1) === 0
                    && empty($ownerLog114['applied_at'])
                    && $otherEntries115 === 0 && $bound115 === 0
                    && !$ownerConflict115
                    && $ownerProvider114 !== null
                    && !in_array($ownerProvider114, $ownerProviders114, true)) {
                    $ignoredForeignWatch[] = $entry114 + [
                        'owner_provider' => $ownerProvider114];
                    continue;
                }
                $kept114[] = $entry114;
            }
            $f = $kept114;
        }
        if ($ignoredForeignWatch !== []) {
            $ignoredForeignWatchAll[$billing] = $ignoredForeignWatch;
        }
        if ($billing === $destination) {
            $f = array_values(array_filter($f, function ($x) use ($destLogId) {
                return (int)$destLogId <= 0 || (int)$x['log_id'] !== (int)$destLogId;
            }));
        }
        $found[$billing] = $f;
    }
    $record = [
        'billing' => (string)$cfg['executor_billing'],
        'destination_billing' => $destination,
        'provider' => $provider,
        'evidence_sha256' => hash('sha256', $evidenceKey),
        'found_by_billing' => $found,
        'ignored_foreign_watch' => $ignoredForeignWatchAll,
    ];
    foreach ($found as $billing => $f) {
        if (!empty($f)) {
            return [$billing === $destination ? 'BLOCK_CURRENT_DB' : 'BLOCK_OTHER_DB',
                $record,
                "receipt sudah terikat di billing '$billing' log lain — kredit kedua ditolak (audit87)",
                $closeAll];
        }
    }
    return ['ALLOW_OPERATOR_SINGLE', $record, null, $closeAll];
}

// Divergensi journal vs DB (audit90): scan TUNTAS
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
            // Audit93: snapshot RO konsisten per DB (sesi RO
            // terverifikasi billing_conn); seluruh COUNT +
            // paging marker/ops billing ini satu snapshot
            // InnoDB. Lintas DB tidak atomik: pemanggil
            // memegang lock otoritas, marker hanya ditulis
            // writer otoritas (trigger eksklusif + grant
            // notify tanpa tulis marker/ops, audit93);
            // snapshot sendiri tidak diklaim memblokir
            // mutasi tak sah konkuren. Sukses COMMIT
            // eksplisit; divergensi menutup koneksi = rollback
            // RO implisit; exception rollback eksplisit.
            if (!$conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')
                || !$conn->query('START TRANSACTION WITH CONSISTENT SNAPSHOT')) {
                throw new RuntimeException('snapshot RO konsisten gagal dimulai');
            }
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
                . " OR dedupe_key LIKE 'audit86-handoff:%'"
                . " OR dedupe_key LIKE 'audit85-handoff:%')";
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
                    // Audit93: marker legacy 85/86 (note/dedupe/
                    // payload) = rekonsiliasi owner tertunda,
                    // BLOCK divergensi; tidak dihapus/di-replay/
                    // diberkati scan walau hash ada di journal.
                    $payloadRaw93 = (string)($row['payload_json'] ?? '');
                    if (preg_match('/^audit(85|86) handoff-closed:/', $note) === 1
                        || preg_match('/^audit(85|86)-handoff:/', (string)$row['dedupe_key']) === 1
                        || strpos($payloadRaw93, 'audit85_handoff') !== false
                        || strpos($payloadRaw93, 'audit86_handoff') !== false) {
                        $conn->close();
                        return $diverged("marker legacy 85/86 billing '$billing' log " . (int)$row['id'] . " rekonsiliasi owner tertunda sebelum enable");
                    }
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
            try { $conn->rollback(); } catch (Throwable $i) {}
            try { $conn->close(); } catch (Throwable $i) {}
            return ['BLOCK_UNVERIFIABLE', "scan divergensi journal-DB billing '$billing' gagal — BLOCK fail-closed (audit90)", $stats];
        }
        if (!$conn->commit()) {
            $conn->close();
            return ['BLOCK_UNVERIFIABLE', "scan divergensi journal-DB billing '$billing' snapshot RO gagal COMMIT — BLOCK fail-closed (audit93)", $stats];
        }
        $conn->close();
    }
    return [null, null, $stats];
}

// Tandai origin pending ingress-visible (CAS snapshot,
// status+ikatan dipertahankan). [ok, decision, note]
function paylist_release_origin_mark_pending(mysqli $originConn, array $origin, $originHash, array $tuple, $evidenceSha, $cfg = null) {
    $logId = (int)$origin['log_id'];
    $tb = is_array($cfg) ? paylist_release_authority_tables($cfg, (string)($origin['billing'] ?? ''))
        : ['log' => 'paylist_log', 'matched_col' => 'matched_id_payment'];
    try {
        $st = $originConn->prepare("SELECT id, amount, match_status, {$tb['matched_col']} AS matched_id_payment, matched_id_pelanggan, applied_at, spent_of_log_id, apply_note, dedupe_key FROM {$tb['log']} WHERE id = ?");
        $st->bind_param('i', $logId);
        $st->execute();
        $log = $st->get_result()->fetch_assoc();
        $st->close();
    } catch (Throwable $e) { $log = null; }
    if (!$log || (string)$log['dedupe_key'] !== (string)$origin['dedupe_key']
        || (int)$log['amount'] !== (int)$tuple['amount']) {
        return [false, 'BLOCK_UNVERIFIABLE', 'baris origin pending tidak persis origin/nominal — BLOCK (audit87)'];
    }
    $note = (string)($log['apply_note'] ?? '');
    if (paylist_fd_is_handoff_closed_note($note)) {
        return [false, 'BLOCK_HANDOFF_CLOSED', 'origin sudah ditutup handoff — pending tidak dibuka ulang (audit87)'];
    }
    if ($log['applied_at'] !== null) {
        // Origin = tujuan sudah applied: idempoten tuple yang
        // menentukan, bukan pending baru.
        return [true, 'ORIGIN_APPLIED', 'origin sudah applied — validasi tuple tujuan menentukan (audit87)'];
    }
    if (paylist_fd_is_operator_bind_note($note)
        && !paylist_fd_is_origin_pending_note($note)) {
        // Tuple operator terikat: ingress sudah terproteksi
        // catatan tuple; jangan timpa.
        return [true, 'ORIGIN_TUPLE_BOUND', 'origin terikat tuple operator — ingress terproteksi catatan tuple (audit87)'];
    }
    $pending = paylist_fd_origin_pending_note($originHash,
        $tuple['destination_billing'], $tuple['destination_payment_id'], $evidenceSha);
    if ($note === $pending) {
        return [true, 'ORIGIN_PENDING_IDEMPOTENT', 'origin pending tuple sama sudah durabel (audit87)'];
    }
    if (paylist_fd_is_origin_pending_note($note)) {
        return [false, 'BLOCK_ORIGIN_CONFLICT', 'origin pending tuple/destination berbeda — BLOCK konflik, nol rebind (audit87)'];
    }
    try {
        $upd = $originConn->prepare(
            "UPDATE {$tb['log']} SET apply_note = ? WHERE id = ? AND applied_at IS NULL "
            . "AND match_status = ? AND amount <=> ? AND {$tb['matched_col']} <=> ? "
            . "AND BINARY matched_id_pelanggan <=> BINARY ? AND spent_of_log_id <=> ? AND apply_note <=> ?");
        $status = (string)$log['match_status'];
        $amt = (int)$log['amount'];
        $mpf = $log['matched_id_payment'] !== null ? (int)$log['matched_id_payment'] : null;
        $mid = $log['matched_id_pelanggan'] ?? null;
        $spent = $log['spent_of_log_id'] !== null ? (int)$log['spent_of_log_id'] : null;
        $oldNote = $log['apply_note'] ?? null;
        $upd->bind_param('sisiisis', $pending, $logId, $status, $amt, $mpf, $mid, $spent, $oldNote);
        $ok = $upd->execute() && $upd->affected_rows === 1;
        $upd->close();
        if (!$ok) return [false, 'BLOCK_ORIGIN_CONFLICT', 'transisi origin pending kalah CAS — BLOCK, nol rebind (audit87)'];
        $st = $originConn->prepare("SELECT apply_note, applied_at, {$tb['matched_col']} AS matched_id_payment, matched_id_pelanggan FROM {$tb['log']} WHERE id = ?");
        $st->bind_param('i', $logId);
        $st->execute();
        $fresh = $st->get_result()->fetch_assoc();
        $st->close();
    } catch (Throwable $e) { $fresh = null; }
    if (!$fresh || (string)$fresh['apply_note'] !== $pending
        || $fresh['applied_at'] !== null
        || (($fresh['matched_id_payment'] === null) !== ($mpf === null))
        || ($mpf !== null && (int)$fresh['matched_id_payment'] !== $mpf)
        || (($fresh['matched_id_pelanggan'] ?? null) === null) !== ($mid === null)
        || ($mid !== null && (string)$fresh['matched_id_pelanggan'] !== (string)$mid)) {
        return [false, 'BLOCK_UNVERIFIABLE', 'origin pending tidak terbaca persis sesudah CAS — BLOCK (audit87)'];
    }
    return [true, 'ORIGIN_PENDING_MARKED', 'origin pending ingress-visible durabel anti-rebind (audit87)'];
}

function paylist_release_authority_hold_kind($note, $payloadJson) {
    $note = (string)$note;
    if (strpos($note, 'audit87 handoff-closed:') === 0
        || strpos($note, 'audit86 handoff-closed:') === 0
        || strpos($note, 'audit85 handoff-closed:') === 0) return 'handoff_closed';
    if (strpos($note, 'audit87 origin-pending:') === 0) return 'origin_pending';
    $payload = json_decode((string)$payloadJson, true);
    if (is_array($payload) && (!empty($payload['audit87_handoff']) || !empty($payload['audit86_handoff'])
        || !empty($payload['audit85_handoff']))) return 'handoff_reconciled';
    if (paylist_fd_is_legacy_pause_note($note)) return 'legacy_pause_hold';
    if (paylist_fd_is_route_hold_note($note)) return 'route_hold';
    return 'own_billing';
}
function paylist_release_authority_handoff_payload($payloadJson) {
    $payload = json_decode((string)$payloadJson, true);
    if (!is_array($payload)) return null;
    foreach (['audit87_handoff', 'audit86_handoff', 'audit85_handoff'] as $k) {
        if (is_array($payload[$k] ?? null)) return $payload[$k];
    }
    return null;
}
// Rekonsiliasi tri-state sesudah UNKNOWN/exception lewat
// koneksi writer SEGAR tujuan (bukan koneksi rusak/transaksi
// sendiri): true = tuple applied+ledger tepat satu terbukti;
// false = baca otoritatif membuktikan belum applied (log
// belum applied, payment belum PAID, tuple reserved/tidak ada
// persis) sehingga retry tuple identik aman; null = UNKNOWN
// (koneksi/baca gagal atau keadaan tidak konsisten) — tidak
// pernah mengklaim nol kredit dari baca yang tidak tersedia.
function paylist_release_authority_reconcile(array $cfg, $destination, array $ctx, $logId, $evidenceKey, $originalActor) {
    [$mode] = paylist_release_authority_fault_mode();
    if ($mode === 'reconcile_fail'
        || (php_sapi_name() === 'cli'
            && !empty($GLOBALS['paylist_release_authority_cfg']['allow_fault_injection'])
            && getenv('PAYLIST_AUDIT87_RECONCILE_FAIL') === '1')) return null;
    [$conn, $schema, $err] = paylist_release_authority_billing_conn($cfg, $destination, 'writer');
    if ($err !== null) return null;
    $tb = paylist_release_authority_tables($cfg, $destination);
    try {
        $conn->query('SET SESSION innodb_lock_wait_timeout = 5');
        $conn->begin_transaction();
        $st = $conn->prepare("SELECT id, amount, match_status, matched_id_pelanggan, {$tb['matched_col']} AS matched_id_payment, applied_at, apply_note FROM {$tb['log']} WHERE id = ? FOR UPDATE");
        $lid = (int)$logId;
        $st->bind_param('i', $lid);
        $st->execute();
        $log = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$log) { $conn->rollback(); $conn->close(); return null; }
        $pid = (int)($ctx['payment_id'] ?? 0);
        $st = $conn->prepare("SELECT id, id_pelanggan, status FROM {$tb['invoice']} WHERE id = ? FOR UPDATE");
        $st->bind_param('i', $pid);
        $st->execute();
        $pay = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$pay) { $conn->rollback(); $conn->close(); return null; }
        if ($log['applied_at'] !== null) {
            $appliedFn = paylist_release_authority_fn($cfg, $destination, 'release_applied_check');
            if ($appliedFn === null) { $conn->rollback(); $conn->close(); return null; }
            [$aOk] = $appliedFn($conn, $log, $pid,
                (string)$originalActor, (string)($ctx['provider'] ?? ''),
                $evidenceKey, (string)($ctx['paid_at'] ?? ''),
                isset($ctx['target']) ? (string)$ctx['target'] : null);
            $conn->rollback(); $conn->close();
            return $aOk ? true : null;
        }
        if ((string)$pay['status'] === 'PAID') {
            $conn->rollback(); $conn->close();
            return null; // PAID tanpa applied log ini: ambigu
        }
        // Belum applied + payment belum PAID di bawah kunci
        // baris segar: tuple reserved persis atau belum ada
        // tuple = belum settled terbukti.
        $presented = ['payment_id' => $pid,
            'target' => (string)$pay['id_pelanggan'],
            'amount' => (int)$log['amount'],
            'actor' => (string)$originalActor,
            'provider' => (string)($ctx['provider'] ?? ''),
            'evidence_key' => $evidenceKey,
            'paid_at' => trim((string)($ctx['paid_at'] ?? ''))];
        $op = null;
        $opFn = paylist_release_authority_fn($cfg, $destination, 'release_tuple_op_row');
        try { $op = $opFn === null ? 'unreadable' : $opFn($conn, $lid); }
        catch (Throwable $e) { $op = 'unreadable'; }
        if ($op === 'unreadable') { $conn->rollback(); $conn->close(); return null; }
        if ($op) {
            $valFn = paylist_release_authority_fn($cfg, $destination, 'release_tuple_validate');
            [$vOk] = $valFn === null ? [false] : $valFn($conn, $lid, $presented, 'reserved');
            $conn->rollback(); $conn->close();
            return $vOk ? false : null;
        }
        $conn->rollback(); $conn->close();
        return false;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $i) {}
        try { $conn->close(); } catch (Throwable $i) {}
        return null;
    }
}

// Tuple reentransi: identitas panggilan bersarang.
function paylist_release_authority_ctx_tuple(array $ctx) {
    [$provider, $evidenceKey, $err] = paylist_release_authority_validate_input_any(
        (string)($ctx['actor'] ?? ''), trim((string)($ctx['evidence'] ?? '')),
        (string)($ctx['provider'] ?? ''), (string)($ctx['paid_at'] ?? ''));
    if ($err !== null) return null;
    return [
        'actor' => mb_substr(trim((string)($ctx['actor'] ?? '')), 0, 64),
        'evidence_sha256' => hash('sha256', $evidenceKey),
        'provider' => $provider,
        'paid_at' => trim((string)($ctx['paid_at'] ?? '')),
        'log_id' => (int)($ctx['log_id'] ?? 0),
        'payment_id' => (int)($ctx['payment_id'] ?? 0),
        'target' => isset($ctx['target']) ? (string)$ctx['target'] : null,
    ];
}

// Jalur satu-satunya release QRIS manual: hanya host billing
// eksekutor tetap yang menjalankan, tujuan boleh billing lain
// lewat writer terpin tujuan di bawah lock/journal sama.
// Reservasi origin + origin-pending sebelum settlement,
// decision+outcome journal berantai fsync, UNKNOWN tri-state.
function paylist_release_authority_run(mysqli $db, array $ctx, callable $inner) {
    return paylist_release_authority_with_strict_mysqli(
        function () use ($db, $ctx, $inner) {
            return paylist_release_authority_run_inner($db, $ctx, $inner);
        });
}
function paylist_release_authority_run_inner(mysqli $db, array $ctx, callable $inner) {
    if (paylist_release_authority_active()) {
        $active = $GLOBALS['paylist_release_authority_tuple'] ?? null;
        $nested = paylist_release_authority_ctx_tuple($ctx);
        $same = is_array($active) && is_array($nested)
            && $active['actor'] === $nested['actor']
            && $active['evidence_sha256'] === $nested['evidence_sha256']
            && $active['provider'] === $nested['provider']
            && $active['paid_at'] === $nested['paid_at']
            && $active['payment_id'] === $nested['payment_id']
            && ((int)$active['log_id'] === 0 || (int)$nested['log_id'] === 0
                || (int)$active['log_id'] === (int)$nested['log_id'])
            && ($active['target'] === null || $nested['target'] === null
                || (string)$active['target'] === (string)$nested['target']);
        if (!$same) {
            return paylist_release_authority_fail($ctx, 'BLOCK_REENTRANCY',
                'reentransi otoritas hanya tuple identik persis — panggilan bersarang tuple berbeda ditolak nol kredit baru (audit87)');
        }
        $destConn = $GLOBALS['paylist_release_authority_dest_conn'] ?? $db;
        return $inner($destConn);
    }
    $actor = mb_substr(trim((string)($ctx['actor'] ?? '')), 0, 64);
    $ctx['actor'] = $actor;
    [$cfg, $cfgErr] = paylist_release_authority_config();
    if ($cfg === null) {
        return paylist_release_authority_fail($ctx, 'BLOCK_DISABLED', $cfgErr);
    }
    [$actorOk, $actorErr, $actorDec] = paylist_release_authority_actor_ok($cfg, $actor);
    if (!$actorOk) {
        return paylist_release_authority_fail($ctx, $actorDec ?? 'BLOCK_ACTOR', $actorErr);
    }
    [$lockFh, $waitMs, $lockErr] = paylist_release_authority_lock($cfg);
    if ($lockFh === null) {
        $out = paylist_release_authority_fail($ctx, 'BLOCK_LOCK_BUSY', $lockErr);
        $out['authority_lock_wait_ms'] = $waitMs;
        return $out;
    }
    $lockAcquiredAt = microtime(true);
    $closeCross = null;
    $destConn = null;
    $originConn = null;
    $stage = 'pre_settlement';
    $auditRecord = null;
    $evidenceKey = '';
    $destination = '';
    $originHash = '';
    $originalActor = $actor;
    $logId = (int)($ctx['log_id'] ?? 0);
    try {
        [$cfg2, $cfgErr2] = paylist_release_authority_config();
        if ($cfg2 === null || $cfg2['_digest'] !== $cfg['_digest']) {
            return paylist_release_authority_fail($ctx, 'BLOCK_CONFIG_CHANGED',
                'config otoritas berubah/gagal dibaca ulang di bawah lock — ditolak nol kredit baru (audit87)');
        }
        $cfg = $cfg2;
        [$actorOk, $actorErr, $actorDec] = paylist_release_authority_actor_ok($cfg, $actor);
        if (!$actorOk) {
            return paylist_release_authority_fail($ctx, $actorDec ?? 'BLOCK_ACTOR', $actorErr);
        }
        [$records, $journalErr] = paylist_release_authority_audit_read($cfg);
        if ($journalErr !== null) {
            return paylist_release_authority_fail($ctx, 'BLOCK_JOURNAL', $journalErr);
        }
        [$cur, $other, $otherPin, $berr] = paylist_release_authority_billings($db, $cfg);
        if ($berr !== null) {
            return paylist_release_authority_fail($ctx, 'BLOCK_PIN_MISMATCH', $berr);
        }
        if ($cur !== (string)$cfg['executor_billing']) {
            return paylist_release_authority_fail($ctx, 'BLOCK_NON_EXECUTOR',
                'billing ini bukan eksekutor tetap (executor_billing=' . $cfg['executor_billing']
                . ') — release/handoff/closure hanya dari host eksekutor, tujuan diproses lewat writer terpin; nol kredit, karantina aman SLA review <=24 jam (audit87)');
        }
        $destination = trim((string)($ctx['destination_billing'] ?? ''));
        if ($destination === '') $destination = $cur;
        if (!isset($cfg['billings'][$destination])) {
            return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                'destination_billing tidak terdaftar config — BLOCK (audit87)');
        }
        // Audit91: callback wajib dialek billing tujuan persis.
        // Tree bayarQR (qris_*) tidak boleh menjalankan tabel
        // qris atas writer warganet dan sebaliknya; mismatch
        // ditolak sebelum divergensi/writer/prepare/reservasi,
        // nol kredit, journal tidak bergerak. Gunakan CLI tree
        // dialek tujuan di host eksekutor yang sama.
        $cbDialect91 = trim((string)($ctx['callback_dialect'] ?? ''));
        if ($cbDialect91 !== ''
            && $cbDialect91 !== paylist_release_authority_dialect($cfg, $destination)) {
            $out = paylist_release_authority_fail($ctx, 'BLOCK_DIALECT_MISMATCH',
                "callback dialek '$cbDialect91' tidak persis dialek billing tujuan '$destination' — gunakan CLI tree dialek tujuan di host eksekutor, nol kredit (audit91)");
            $out['destination_billing'] = $destination;
            $out['authority_lock_wait_ms'] = $waitMs;
            return $out;
        }
        if (empty($cfg['destination_release_enabled'][$destination])) {
            $out = paylist_release_authority_fail($ctx, 'BLOCK_DESTINATION_DISABLED',
                "release tujuan '$destination' disabled eksplisit config — event tetap karantina durabel antrean operator, nol kredit, SLA review <=24 jam; aktifkan hanya sesudah writer/RO/TLS tujuan terprovisi terbukti (audit87)");
            $out['authority_billing'] = $cur;
            $out['destination_billing'] = $destination;
            $out['authority_lock_wait_ms'] = $waitMs;
            return $out;
        }
        [$divDecision, $divNote] = paylist_release_authority_journal_db_divergence($cfg);
        if ($divDecision !== null) {
            return paylist_release_authority_fail($ctx, $divDecision, $divNote);
        }
        [$destConn, $destSchema, $destErr] =
            paylist_release_authority_billing_conn($cfg, $destination, 'writer');
        if ($destErr !== null) {
            return paylist_release_authority_fail($ctx, 'BLOCK_PIN_MISMATCH', $destErr);
        }
        $GLOBALS['paylist_release_authority_depth'] = 1;
        $GLOBALS['paylist_release_authority_cfg'] = $cfg;
        $GLOBALS['paylist_release_authority_dest_conn'] = $destConn;
        $GLOBALS['paylist_release_authority_destination'] = $destination;
        $GLOBALS['paylist_release_authority_tuple'] =
            paylist_release_authority_ctx_tuple($ctx);
        $origin = is_array($ctx['origin'] ?? null) ? $ctx['origin'] : null;
        // Audit91-composed reserve-before-handoff: resolve hanya
        // membaca origin (nol tulis durabel); insert log tujuan
        // ditunda sampai reservasi origin durabel di journal.
        $deferredCreate = null;
        $resolvedAmount = null;
        if (isset($ctx['prepare_resolve']) && is_callable($ctx['prepare_resolve'])) {
            [$prepOrigin, $resolvedAmount, $prepErr, $deferredCreate] =
                ($ctx['prepare_resolve'])($cfg, $cur, $destination, $destConn);
            if ($prepErr !== null) {
                return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE', $prepErr);
            }
            if (is_array($prepOrigin)) $origin = $prepOrigin;
            if (!is_callable($deferredCreate) || (int)$resolvedAmount <= 0) {
                return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                    'resolve handoff tidak lengkap — ditolak sebelum reservasi (audit91)');
            }
        } elseif (isset($ctx['prepare']) && is_callable($ctx['prepare'])) {
            [$prepLogId, $prepOrigin, $prepErr] =
                ($ctx['prepare'])($cfg, $cur, $destination, $destConn);
            if ($prepErr !== null) {
                return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE', $prepErr);
            }
            $logId = (int)$prepLogId;
            $ctx['log_id'] = $logId;
            if (is_array($prepOrigin)) $origin = $prepOrigin;
            if (is_array($GLOBALS['paylist_release_authority_tuple'])) {
                $GLOBALS['paylist_release_authority_tuple']['log_id'] = $logId;
            }
        }
        $tbDest = paylist_release_authority_tables($cfg, $destination);
        $log = null;
        if ($logId > 0) {
            $st = $destConn->prepare("SELECT id, amount, match_status, applied_at, dedupe_key, apply_note, payload_json, source_pkg, receipt_ref FROM {$tbDest['log']} WHERE id = ?");
            $st->bind_param('i', $logId);
            $st->execute();
            $log = $st->get_result()->fetch_assoc();
            $st->close();
        } elseif ($deferredCreate !== null) {
            $log = ['id' => 0, 'amount' => (int)$resolvedAmount,
                'match_status' => 'logged', 'applied_at' => null,
                'dedupe_key' => '', 'apply_note' => null,
                'payload_json' => null];
        }
        if (!$log) {
            return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                'log tujuan release tidak ditemukan — ditolak otoritas release (audit87)');
        }
        if ((int)($log['amount'] ?? 0) <= 0) {
            return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                'log tanpa nominal positif — ditolak otoritas release (audit87)');
        }
        $paymentId = (int)($ctx['payment_id'] ?? 0);
        $pay = null;
        if ($paymentId > 0) {
            $st = $destConn->prepare("SELECT id, id_pelanggan, idtrx FROM {$tbDest['invoice']} WHERE id = ?");
            $st->bind_param('i', $paymentId);
            $st->execute();
            $pay = $st->get_result()->fetch_assoc();
            $st->close();
        }
        if (!$pay) {
            return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                'payment tujuan tidak ditemukan di billing tujuan — ditolak otoritas release (audit87)');
        }
        $target = (string)$pay['id_pelanggan'];
        if (isset($ctx['target']) && (string)$ctx['target'] !== $target) {
            return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                'target caller tidak persis id_pelanggan payment tujuan — ditolak (audit87)');
        }
        $ctx['target'] = $target;
        [$provider, $evidenceKey, $verr] = paylist_release_authority_validate_input_any(
            $actor, trim((string)($ctx['evidence'] ?? '')),
            (string)($ctx['provider'] ?? ''), (string)($ctx['paid_at'] ?? ''));
        if ($verr !== null) {
            return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                $verr . ' — ditolak otoritas release (audit87)');
        }
        $ctx['provider'] = $provider;
        $handoff = paylist_release_authority_handoff_payload($log['payload_json'] ?? '');
        if ($origin === null && $handoff !== null) {
            $origin = ['billing' => (string)($handoff['from_billing'] ?? ''),
                'log_id' => (int)($handoff['hold_log_id'] ?? 0),
                'dedupe_key' => (string)($handoff['hold_dedupe_key'] ?? '')];
        }
        if ($origin === null) {
            $origin = ['billing' => $destination, 'log_id' => $logId,
                'dedupe_key' => (string)($log['dedupe_key'] ?? '')];
        }
        $origin = ['billing' => trim((string)($origin['billing'] ?? '')),
            'log_id' => (int)($origin['log_id'] ?? 0),
            'dedupe_key' => (string)($origin['dedupe_key'] ?? '')];
        if ($origin['billing'] === '' || $origin['log_id'] <= 0
            || $origin['dedupe_key'] === ''
            || !isset($cfg['billings'][$origin['billing']])) {
            return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                'linkage origin tidak lengkap/valid — ditolak (audit87)');
        }
        $originHash = paylist_release_origin_hash(
            $origin['billing'], $origin['log_id'], $origin['dedupe_key']);
        $GLOBALS['paylist_release_authority_origin_hash'] = $originHash;
        // Audit114 provenance gate sebelum reservasi: baris
        // provenance = log tujuan; handoff deferred (log
        // tujuan belum dibuat) membaca log origin RO terpin.
        $provRow114 = $logId > 0 ? $log : null;
        if ($provRow114 === null) {
            [$provConn114, $provSchema114, $provErr114] =
                paylist_release_authority_billing_conn($cfg, $origin['billing'], 'ro');
            if ($provErr114 !== null) {
                return paylist_release_authority_fail($ctx, 'BLOCK_PROVENANCE_UNVERIFIABLE',
                    'provenance origin tidak terbaca — held nol kredit (audit114)');
            }
            try {
                $provTb114 = paylist_release_authority_tables($cfg, $origin['billing']);
                $st114 = $provConn114->prepare("SELECT source_pkg, receipt_ref, amount FROM `$provSchema114`.`{$provTb114['log']}` WHERE id = ? LIMIT 1");
                $st114->bind_param('i', $origin['log_id']);
                $st114->execute();
                $provRow114 = $st114->get_result()->fetch_assoc();
                $st114->close();
            } catch (Throwable $e114) { $provRow114 = null; }
            $provConn114->close();
            if (!is_array($provRow114)) {
                return paylist_release_authority_fail($ctx, 'BLOCK_PROVENANCE_UNVERIFIABLE',
                    'baris provenance origin tidak ditemukan — held nol kredit (audit114)');
            }
        }
        [$provOk114, $provDec114, $provNote114, $provFields114] =
            paylist_release_authority_provenance_gate($cfg, $ctx, $destination, $provider, $provRow114,
                (int)$log['amount'], (string)($pay['idtrx'] ?? ''));
        if (!$provOk114) {
            $out = paylist_release_authority_fail($ctx, $provDec114, $provNote114);
            $out['origin_hash'] = $originHash;
            $out['destination_billing'] = $destination;
            $out['authority_lock_wait_ms'] = $waitMs;
            return $out;
        }
        $tuple = paylist_release_tuple_immutable([
            'evidence_sha256' => hash('sha256', $evidenceKey),
            'provider' => $provider,
            'paid_at' => trim((string)($ctx['paid_at'] ?? '')),
            'amount' => (int)$log['amount'],
            'destination_billing' => $destination,
            'destination_payment_id' => $paymentId,
            'destination_target' => $target,
        ]);
        $meta = array_merge(paylist_release_authority_instrumentation($cfg, $waitMs), [
            'actor' => $actor, 'actor_role' => $cfg['_active_role'],
            'billing' => $cur, 'destination_billing' => $destination,
            'action' => (string)($ctx['action'] ?? ''),
            'log_id' => $logId, 'payment_id' => $paymentId,
            'provenance_provider' => $provFields114['provenance_provider'],
            'provenance_package' => $provFields114['provenance_package'],
            'canonical_receipt_ref' => $provFields114['canonical_receipt_ref'],
            'merchant_account_attested' => $provFields114['merchant_account_attested'],
            'destination_account' => $provFields114['destination_account'],
            'merchant_evidence_ref' => $provFields114['merchant_evidence_ref'],
            'evidence_source' => $provFields114['evidence_source'],
            'evidence_txn' => $provFields114['evidence_txn'],
        ]);
        // Audit115 retry tuple pra-ada: reservasi origin
        // tuple identik wajib evidence reference persis yang
        // tercatat saat reservasi; reference berbeda (walau
        // field cocok) = konflik held nol kredit baru.
        [$existRes115, $existErr115] = paylist_release_authority_find_records(
            $cfg, 'origin_reservation', $originHash);
        if ($existErr115 !== null) {
            return paylist_release_authority_fail($ctx, 'BLOCK_JOURNAL', $existErr115);
        }
        foreach ((array)$existRes115 as $rec115) {
            if ((string)($rec115['tuple_sha256'] ?? '')
                    === paylist_release_tuple_immutable_hash($tuple)
                && (string)($rec115['merchant_evidence_ref'] ?? '')
                    !== (string)$provFields114['merchant_evidence_ref']) {
                $out = paylist_release_authority_fail($ctx,
                    'BLOCK_PROVENANCE_EVIDENCE_CONFLICT',
                    'retry tuple pra-ada dengan merchant evidence reference berbeda dari reservasi tercatat — held nol kredit baru, rekonsiliasi operator (audit115)');
                $out['origin_hash'] = $originHash;
                $out['destination_billing'] = $destination;
                $out['authority_lock_wait_ms'] = $waitMs;
                return $out;
            }
        }
        paylist_release_authority_crash_inject($cfg, 'before_reservation');
        [$resOk, $resDecision, $resNote, $reservation] =
            paylist_release_origin_reserve($cfg, $origin, $tuple, $meta);
        if (!$resOk) {
            $out = paylist_release_authority_fail($ctx, $resDecision, $resNote);
            $out['origin_hash'] = $originHash;
            $out['destination_billing'] = $destination;
            $out['authority_lock_wait_ms'] = $waitMs;
            return $out;
        }
        $originalActor = trim((string)($reservation['actor'] ?? $actor));
        $takeover = $originalActor !== $actor;
        if ($takeover) {
            $registered = [(string)$cfg['actors']['operator'], (string)$cfg['actors']['backup']];
            if (!in_array($originalActor, $registered, true)
                || !in_array($actor, $registered, true)) {
                return paylist_release_authority_fail($ctx, 'BLOCK_ACTOR',
                    'takeover hanya operator/backup terdaftar atas reservasi aktor terdaftar — BLOCK (audit87)');
            }
            [$takeovers, $terr] = paylist_release_authority_find_records(
                $cfg, 'origin_takeover', $originHash);
            if ($terr !== null) {
                return paylist_release_authority_fail($ctx, 'BLOCK_JOURNAL', $terr);
            }
            $already = false;
            foreach ($takeovers as $rec) {
                if ((string)($rec['from_actor'] ?? '') === $originalActor
                    && (string)($rec['to_actor'] ?? '') === $actor
                    && (string)($rec['tuple_sha256'] ?? '') === paylist_release_tuple_immutable_hash($tuple)) {
                    $already = true;
                }
            }
            if (!$already) {
                $takeRecord = array_merge($meta, [
                    'kind' => 'origin_takeover',
                    'checked_at' => date('Y-m-d H:i:s'),
                    'origin_billing' => $origin['billing'],
                    'origin_log_id' => $origin['log_id'],
                    'origin_dedupe_key' => $origin['dedupe_key'],
                    'origin_hash' => $originHash,
                    'tuple_sha256' => paylist_release_tuple_immutable_hash($tuple),
                    'from_actor' => $originalActor,
                    'to_actor' => $actor,
                    'to_role' => $cfg['_active_role'],
                    'note' => 'takeover backup/operator terautentikasi; aktor tuple DB asli dipertahankan, tuple ekonomi tidak diubah (audit87)',
                ]);
                if (!paylist_release_authority_audit_append($cfg, $takeRecord)) {
                    return paylist_release_authority_fail($ctx, 'BLOCK_AUDIT',
                        'catatan takeover tidak tertulis durabel di journal — nol kredit (audit87)');
                }
            }
            $GLOBALS['paylist_release_authority_takeover'] = [
                'log_id' => $logId, 'original_actor' => $originalActor,
                'acting_actor' => $actor, 'origin_hash' => $originHash];
        }
        // Audit91-composed: reservasi durabel; baru sekarang log
        // handoff tujuan dibuat (idempoten per origin_hash).
        // Crash di sini recoverable retry tuple identik.
        if ($deferredCreate !== null) {
            paylist_release_authority_crash_inject(
                $cfg, 'after_reservation_before_handoff');
            [$createdLogId, $createErr] = ($deferredCreate)($destConn);
            if ($createErr !== null || (int)$createdLogId <= 0) {
                $out = paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                    ($createErr ?? 'log handoff tujuan gagal dibuat')
                    . ' — reservasi durabel, retry tuple identik saja (audit91)');
                $out['origin_hash'] = $originHash;
                $out['destination_billing'] = $destination;
                return $out;
            }
            $logId = (int)$createdLogId;
            $ctx['log_id'] = $logId;
            if (is_array($GLOBALS['paylist_release_authority_tuple'])) {
                $GLOBALS['paylist_release_authority_tuple']['log_id'] = $logId;
            }
            $st = $destConn->prepare("SELECT id, amount, match_status, applied_at, dedupe_key, apply_note, payload_json, source_pkg, receipt_ref FROM {$tbDest['log']} WHERE id = ?");
            $st->bind_param('i', $logId);
            $st->execute();
            $freshLog = $st->get_result()->fetch_assoc();
            $st->close();
            $freshHandoff = $freshLog
                ? paylist_release_authority_handoff_payload($freshLog['payload_json'] ?? '')
                : null;
            // Audit92 takeover deferred: baris tujuan terbuat
            // (atau sudah ada dari percobaan sebelum crash)
            // wajib terverifikasi persis origin/payment/target/
            // evidence/dialek + linkage aktor sebelum binding
            // takeover diikat ke ID-nya dan inner berjalan.
            // reconciled_by payload = aktor pembuat baris,
            // wajib operator/backup terdaftar (retry arah
            // sebaliknya sesudah takeover sah); selain itu BLOCK.
            $takeGlobal = $GLOBALS['paylist_release_authority_takeover'] ?? null;
            if (!$freshLog || (int)$freshLog['id'] !== $logId
                || (string)($freshLog['dedupe_key'] ?? '')
                    !== 'audit87-handoff:' . $originHash
                || (int)$freshLog['amount'] !== (int)$tuple['amount']
                || (int)$tuple['destination_payment_id'] !== $paymentId
                || (string)$tuple['destination_target'] !== $target
                || (string)$tuple['destination_billing'] !== $destination
                || ($cbDialect91 !== ''
                    && $cbDialect91 !== paylist_release_authority_dialect($cfg, $destination))
                || !$freshHandoff
                || (string)($freshHandoff['origin_hash'] ?? '') !== $originHash
                || (string)($freshHandoff['from_billing'] ?? '') !== $origin['billing']
                || (int)($freshHandoff['hold_log_id'] ?? 0) !== $origin['log_id']
                || (string)($freshHandoff['hold_dedupe_key'] ?? '') !== $origin['dedupe_key']
                || (string)($freshHandoff['evidence_sha256'] ?? '')
                    !== (string)$tuple['evidence_sha256']
                || !in_array((string)($freshHandoff['reconciled_by'] ?? ''),
                    [(string)$cfg['actors']['operator'],
                     (string)$cfg['actors']['backup']], true)
                || ($takeover && (!is_array($takeGlobal)
                    || (string)($takeGlobal['original_actor'] ?? '') !== $originalActor
                    || (string)($takeGlobal['acting_actor'] ?? '') !== $actor
                    || (string)($takeGlobal['origin_hash'] ?? '') !== $originHash
                    || !in_array((int)($takeGlobal['log_id'] ?? -1), [0, $logId], true)))) {
                $out = paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                    'log handoff tujuan sesudah reservasi tidak persis origin/tuple — BLOCK, retry tuple identik/rekonsiliasi operator (audit91)');
                $out['origin_hash'] = $originHash;
                $out['destination_billing'] = $destination;
                return $out;
            }
            // Binding takeover global (semula log_id=0 pra-create)
            // diikat ke ID tujuan terverifikasi di bawah lock
            // yang sama, sebelum inner reserve/apply: tuple DB
            // tetap aktor asli, acting backup tercatat journal.
            if ($takeover) {
                $GLOBALS['paylist_release_authority_takeover']['log_id'] = $logId;
            }
            $meta['log_id'] = $logId;
            $log = $freshLog;
        }
        // Origin-pending ingress-visible sebelum settlement.
        if ($origin['billing'] === $destination && $origin['log_id'] === $logId) {
            $originConn = $destConn;
        } else {
            [$originConn, $originSchema, $originErr] =
                paylist_release_authority_billing_conn($cfg, $origin['billing'], 'writer');
            if ($originErr !== null) {
                return paylist_release_authority_fail($ctx, 'BLOCK_PIN_MISMATCH', $originErr);
            }
        }
        [$pendOk, $pendDecision, $pendNote] = paylist_release_origin_mark_pending(
            $originConn, $origin, $originHash, $tuple, hash('sha256', $evidenceKey), $cfg);
        if (!$pendOk) {
            // Handoff ulang sesudah closure + tujuan applied =
            // idempoten; selain itu BLOCK.
            if (!($pendDecision === 'BLOCK_HANDOFF_CLOSED' && $log['applied_at'] !== null)) {
                $out = paylist_release_authority_fail($ctx, $pendDecision, $pendNote);
                $out['origin_hash'] = $originHash;
                $out['destination_billing'] = $destination;
                return $out;
            }
            $pendDecision = 'ORIGIN_CLOSED_DESTINATION_APPLIED';
        }
        [$decision, $record, $checkErr, $closeCross] =
            paylist_release_authority_cross_check($cfg, $ctx, $destination, $logId);
        $auditRecord = array_merge(is_array($record) ? $record : [], $meta, [
            'kind' => 'release_decision',
            'checked_at' => date('Y-m-d H:i:s'),
            'decision' => $decision,
            'paid_at' => trim((string)($ctx['paid_at'] ?? '')),
            'amount' => (int)$log['amount'],
            'hold_kind' => paylist_release_authority_hold_kind(
                $log['apply_note'] ?? '', $log['payload_json'] ?? ''),
            'hold_dedupe_key' => (string)($log['dedupe_key'] ?? ''),
            'origin_billing' => $origin['billing'],
            'origin_log_id' => $origin['log_id'],
            'origin_dedupe_key' => $origin['dedupe_key'],
            'origin_hash' => $originHash,
            'tuple' => $tuple,
            'tuple_sha256' => paylist_release_tuple_immutable_hash($tuple),
            'original_actor' => $originalActor,
            'takeover' => $takeover,
            'origin_pending' => $pendDecision,
            'reservation' => $resDecision,
        ]);
        if (!paylist_release_authority_audit_append($cfg, $auditRecord)) {
            return paylist_release_authority_fail($ctx, 'BLOCK_AUDIT',
                'journal otoritas release tidak tertulis/terverifikasi durabel — nol kredit (audit87)');
        }
        if ($decision !== 'ALLOW_OPERATOR_SINGLE') {
            $out = paylist_release_authority_fail($ctx, $decision,
                ($checkErr ?? 'cek receipt lintas DB menolak') . ' — nol kredit baru (audit87)');
            $out['origin_hash'] = $originHash;
            $out['destination_billing'] = $destination;
            $out['authority_lock_wait_ms'] = $waitMs;
            return $out;
        }
        $stage = 'settlement';
        $result = $inner($destConn);
        if (!is_array($result)) {
            $result = ['ok' => false, 'applied' => null, 'note' => 'inner tidak valid — UNKNOWN (audit87)'];
        }
        $isUnknown = (array_key_exists('applied', $result) && $result['applied'] === null)
            || ($result['authority_decision'] ?? '') === 'UNKNOWN_COMMIT'
            || ($result['commit_status'] ?? '') === 'UNKNOWN';
        if ($isUnknown) {
            $reconciled = paylist_release_authority_reconcile(
                $cfg, $destination, $ctx, $logId, $evidenceKey, $originalActor);
            if ($reconciled === true) {
                $result['ok'] = true;
                $result['applied'] = true;
                $result['commit_status'] = 'RECONCILED_COMMITTED';
                $result['authority_decision'] = $decision;
                $result['note'] = (string)($result['note'] ?? '')
                    . ' [UNKNOWN direkonsiliasi koneksi segar tujuan: settlement tuple persis terbukti tepat sekali (audit87)]';
            } elseif ($reconciled === false) {
                $result['ok'] = false;
                $result['applied'] = false;
                $result['commit_status'] = 'RECONCILED_NOT_SETTLED';
                $result['authority_decision'] = $decision;
                $result['note'] = (string)($result['note'] ?? '')
                    . ' [UNKNOWN direkonsiliasi koneksi segar tujuan: belum settled terbukti, retry tuple identik saja (audit87)]';
            } else {
                $result['ok'] = false;
                $result['applied'] = null;
                $result['commit_status'] = 'UNKNOWN';
                $result['authority_decision'] = 'UNKNOWN_COMMIT';
                $result['note'] = (string)($result['note'] ?? '')
                    . ' [UNKNOWN: applied=null durabel, jangan klaim nol kredit; karantina + rekonsiliasi tuple persis SLA <=24 jam, retry tuple identik saja (audit87)]';
            }
        }
        if (!array_key_exists('applied', $result)) $result['applied'] = false;
        $result['authority_decision'] = $result['authority_decision'] ?? $decision;
        if ($result['applied'] === true) $result['authority_decision'] = $decision;
        if (!empty($GLOBALS['paylist_release_authority_commit_unknown_injected'])) {
            $result['commit_unknown_injected'] = true;
        }
        $result['authority_billing'] = $cur;
        $result['destination_billing'] = $destination;
        $result['origin_hash'] = $originHash;
        $result['original_actor'] = $originalActor;
        $result['acting_actor'] = $actor;
        $result['takeover'] = $takeover;
        $result['authority_lock_wait_ms'] = $waitMs;
        $outcome = array_merge($auditRecord, [
            'kind' => 'release_outcome',
            'checked_at' => date('Y-m-d H:i:s'),
            'ok' => !empty($result['ok']),
            'applied' => $result['applied'],
            'commit_status' => $result['commit_status']
                ?? ($result['applied'] === true ? 'COMMITTED'
                    : ($result['applied'] === null ? 'UNKNOWN' : 'NOT_SETTLED')),
            'closure' => $result['applied'] === null
                ? 'unknown_reconcile_required'
                : ($result['applied'] === true
                    ? ($origin['billing'] !== $destination
                        ? 'handoff_settled_close_origin_hold'
                        : 'settled_in_destination_billing')
                    : 'not_settled_hold_remains'),
            'lock_hold_ms' => (int)round((microtime(true) - $lockAcquiredAt) * 1000),
        ]);
        $outcomeOk = paylist_release_authority_audit_append($cfg, $outcome);
        $result['authority_outcome_audited'] = $outcomeOk;
        if (!$outcomeOk) {
            $result['note'] = (string)($result['note'] ?? '')
                . ' [outcome journal gagal tertulis — rekonsiliasi reservasi+ledger wajib SLA <=24 jam (audit87)]';
            if ($result['applied'] === true) $result['reconcile_required'] = true;
        }
        return $result;
    } catch (Throwable $e) {
        if ($stage === 'settlement' && $destination !== '' && $logId > 0) {
            $reconciled = paylist_release_authority_reconcile(
                $cfg, $destination, $ctx, $logId, $evidenceKey, $originalActor);
            $applied = $reconciled; // true|false|null tri-state
            $out = is_array($ctx['result_base'] ?? null) ? $ctx['result_base'] : [];
            $out['ok'] = $applied === true;
            $out['applied'] = $applied;
            $out['commit_status'] = $applied === true ? 'RECONCILED_COMMITTED'
                : ($applied === false ? 'RECONCILED_NOT_SETTLED' : 'UNKNOWN');
            $out['authority_decision'] = $applied === null
                ? 'UNKNOWN_COMMIT' : 'ALLOW_OPERATOR_SINGLE';
            $out['note'] = 'exception saat settlement: ' . $e->getMessage()
                . ($applied === true
                    ? ' — direkonsiliasi koneksi segar: terbukti tepat sekali (audit87)'
                    : ($applied === false
                        ? ' — direkonsiliasi koneksi segar: belum settled terbukti, retry tuple identik (audit87)'
                        : ' — UNKNOWN applied=null, jangan klaim nol kredit; rekonsiliasi SLA <=24 jam (audit87)'));
            $out['origin_hash'] = $originHash;
            $out['destination_billing'] = $destination;
            $out['original_actor'] = $originalActor;
            $out['acting_actor'] = $actor;
            $out['authority_lock_wait_ms'] = $waitMs;
            if (is_array($auditRecord)) {
                $outcome = array_merge($auditRecord, [
                    'kind' => 'release_outcome',
                    'checked_at' => date('Y-m-d H:i:s'),
                    'ok' => $out['ok'], 'applied' => $applied,
                    'commit_status' => $out['commit_status'],
                    'closure' => $applied === null
                        ? 'unknown_reconcile_required'
                        : ($applied === true ? 'settled_reconciled_after_exception'
                            : 'not_settled_hold_remains'),
                    'exception' => get_class($e),
                    'lock_hold_ms' => (int)round((microtime(true) - $lockAcquiredAt) * 1000),
                ]);
                $out['authority_outcome_audited'] =
                    paylist_release_authority_audit_append($cfg, $outcome);
            } else {
                $out['authority_outcome_audited'] = false;
            }
            return $out;
        }
        return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
            'otoritas release gagal sebelum settlement: ' . $e->getMessage() . ' — nol kredit baru (audit87)');
    } finally {
        if (is_callable($closeCross)) { try { $closeCross(); } catch (Throwable $i) {} }
        if ($originConn instanceof mysqli && $originConn !== $destConn) {
            try { $originConn->close(); } catch (Throwable $i) {}
        }
        if ($destConn instanceof mysqli) {
            try { $destConn->close(); } catch (Throwable $i) {}
        }
        $GLOBALS['paylist_release_authority_depth'] = 0;
        $GLOBALS['paylist_release_authority_tuple'] = null;
        $GLOBALS['paylist_release_authority_cfg'] = null;
        $GLOBALS['paylist_release_authority_dest_conn'] = null;
        $GLOBALS['paylist_release_authority_destination'] = null;
        $GLOBALS['paylist_release_authority_origin_hash'] = null;
        $GLOBALS['paylist_release_authority_takeover'] = null;
        paylist_release_authority_unlock($lockFh);
    }
}

// Cek receipt saja di bawah lock + journal durabel. Read-only,
// hanya host eksekutor tetap.
function paylist_release_authority_check_only(mysqli $db, array $ctx) {
    return paylist_release_authority_with_strict_mysqli(
        function () use ($db, $ctx) {
            return paylist_release_authority_check_only_inner($db, $ctx);
        });
}
function paylist_release_authority_check_only_inner(mysqli $db, array $ctx) {
    $actor = mb_substr(trim((string)($ctx['actor'] ?? '')), 0, 64);
    $ctx['actor'] = $actor;
    [$cfg, $cfgErr] = paylist_release_authority_config();
    if ($cfg === null) {
        return ['decision' => 'BLOCK_UNVERIFIABLE', 'note' => $cfgErr, 'audit_written' => false];
    }
    [$actorOk, $actorErr, $actorDec] = paylist_release_authority_actor_ok($cfg, $actor);
    if (!$actorOk) {
        return ['decision' => $actorDec ?? 'BLOCK_ACTOR', 'audit_written' => false, 'note' => $actorErr];
    }
    [$lockFh, $waitMs, $lockErr] = paylist_release_authority_lock($cfg);
    if ($lockFh === null) {
        return ['decision' => 'BLOCK_LOCK_BUSY', 'note' => $lockErr,
            'audit_written' => false, 'lock_wait_ms' => $waitMs];
    }
    $closeCross = null;
    try {
        [$cfg2] = paylist_release_authority_config();
        if ($cfg2 === null || $cfg2['_digest'] !== $cfg['_digest']) {
            return ['decision' => 'BLOCK_CONFIG_CHANGED', 'audit_written' => false,
                'note' => 'config berubah di bawah lock — BLOCK (audit87)'];
        }
        $cfg = $cfg2;
        [$records, $journalErr] = paylist_release_authority_audit_read($cfg);
        if ($journalErr !== null) {
            return ['decision' => 'BLOCK_JOURNAL', 'audit_written' => false, 'note' => $journalErr];
        }
        [$cur, $other, $otherPin, $berr] = paylist_release_authority_billings($db, $cfg);
        if ($berr !== null) {
            return ['decision' => 'BLOCK_PIN_MISMATCH', 'audit_written' => false, 'note' => $berr];
        }
        if ($cur !== (string)$cfg['executor_billing']) {
            return ['decision' => 'BLOCK_NON_EXECUTOR', 'audit_written' => false,
                'note' => 'cek receipt hanya host eksekutor tetap — BLOCK (audit87)'];
        }
        $destination = trim((string)($ctx['destination_billing'] ?? ''));
        if ($destination === '') $destination = $cur;
        if (!isset($cfg['billings'][$destination])) {
            return ['decision' => 'BLOCK_UNVERIFIABLE', 'audit_written' => false,
                'note' => 'destination_billing tidak terdaftar — BLOCK (audit87)'];
        }
        [$divDecision, $divNote] = paylist_release_authority_journal_db_divergence($cfg);
        if ($divDecision !== null) {
            return ['decision' => $divDecision,
                'audit_written' => false, 'note' => $divNote];
        }
        [$decision, $record, $checkErr, $closeCross] =
            paylist_release_authority_cross_check($cfg, $ctx, $destination, (int)($ctx['log_id'] ?? 0));
        $auditRecord = array_merge(is_array($record) ? $record : [],
            paylist_release_authority_instrumentation($cfg, $waitMs), [
            'kind' => 'receipt_check',
            'checked_at' => date('Y-m-d H:i:s'),
            'actor' => $actor, 'actor_role' => $cfg['_active_role'],
            'decision' => $decision,
            'paid_at' => trim((string)($ctx['paid_at'] ?? '')),
            'amount' => (int)($ctx['amount'] ?? 0),
        ]);
        $auditOk = paylist_release_authority_audit_append($cfg, $auditRecord);
        if (!$auditOk) {
            return ['decision' => 'BLOCK_AUDIT', 'audit_written' => false,
                'note' => 'journal tidak tertulis/terverifikasi durabel — BLOCK (audit87)']
                + $auditRecord;
        }
        return ['decision' => $decision, 'audit_written' => true,
            'note' => $checkErr ?? 'receipt belum terikat di kedua DB pin config (audit87)']
            + $auditRecord;
    } finally {
        if (is_callable($closeCross)) { try { $closeCross(); } catch (Throwable $i) {} }
        paylist_release_authority_unlock($lockFh);
    }
}

// Audit87 closure: validasi tuple ekonomi penuh settlement
// billing tujuan via koneksi RO, setara applied-check
// audit84 tetapi berparameter account/skema tujuan (bukan
// account tree lokal). Semua query schema-qualified.
// [ok, note, destLogId]
function paylist_release_authority_dest_applied_ok(mysqli $conn, $schema, $account, $localDedupe, array $tuple, $originHash, $originBilling, $holdLogId, $holdDedupe, $expectedActor = '', $cfg = null, $destination = '') {
    $fail = function ($msg) { return [false, $msg, 0]; };
    if (!paylist_cross_receipt_schema_ok($schema)) return $fail('skema tujuan tidak valid');
    $tb = is_array($cfg) && $destination !== ''
        ? paylist_release_authority_tables($cfg, $destination)
        : ['log' => 'paylist_log', 'invoice' => 'payment',
           'matched_col' => 'matched_id_payment',
           'ops' => 'paylist_manual_operations',
           'releases' => 'paylist_manual_releases',
           'bindings' => 'paylist_evidence_bindings', 'prefix' => 'paylist_'];
    $pfx = $tb['prefix'];
    $canonFn = $pfx . 'release_tuple_canonical';
    $hashFn = $pfx . 'release_tuple_hash';
    $noteFn = $pfx . 'release_tuple_note_from';
    $expFn = $pfx . 'expected_nominal';
    $baseFn = $pfx === 'qris_' ? 'qris_base_from_proforma_row' : 'paylist_base_from_payment_row';
    if (!function_exists($canonFn) || !function_exists($hashFn)
        || !function_exists($noteFn) || !function_exists($expFn)
        || !function_exists($baseFn)) {
        return $fail('validator tuple audit84 dialek tujuan tidak tersedia (audit88)');
    }
    $q = function ($sql, $types, $params) use ($conn) {
        $st = $conn->prepare($sql);
        if ($st === false) return null;
        if ($types !== '') $st->bind_param($types, ...$params);
        if (!$st->execute()) { $st->close(); return null; }
        $res = $st->get_result();
        $rows = [];
        while ($res && ($row = $res->fetch_assoc())) $rows[] = $row;
        $st->close();
        return $rows;
    };
    try {
        $logs = $q("SELECT id, amount, match_status, {$tb['matched_col']} AS matched_id_payment, matched_id_pelanggan, applied_at, spent_of_log_id, apply_note, payload_json FROM `$schema`.`{$tb['log']}` WHERE dedupe_key = ? LIMIT 2",
            's', [(string)$localDedupe]);
        if ($logs === null || count($logs) !== 1) return $fail('baris handoff tujuan tidak tepat satu');
        $log = $logs[0];
        $destLogId = (int)$log['id'];
        $payload = json_decode((string)($log['payload_json'] ?? ''), true);
        $link = is_array($payload) ? ($payload['audit87_handoff'] ?? $payload['audit86_handoff'] ?? $payload['audit85_handoff'] ?? null) : null;
        if (!is_array($link)
            || (string)($link['origin_hash'] ?? '') !== (string)$originHash
            || (string)($link['from_billing'] ?? '') !== (string)$originBilling
            || (int)($link['hold_log_id'] ?? 0) !== (int)$holdLogId
            || (string)($link['hold_dedupe_key'] ?? '') !== (string)$holdDedupe
            || (string)($link['evidence_sha256'] ?? '') !== (string)$tuple['evidence_sha256']) {
            return $fail('linkage payload handoff tujuan tidak persis origin');
        }
        $opKey = hash('sha256', "paylist-release84\0" . (string)$account . "\0" . $destLogId);
        $ops = $q("SELECT account, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount FROM `$schema`.`{$tb['ops']}` WHERE operation_key_hash = ? LIMIT 2",
            's', [$opKey]);
        if ($ops === null || count($ops) !== 1) return $fail('operasi tuple tujuan tidak tepat satu');
        $op = $ops[0];
        $doc = json_decode((string)($op['result_json'] ?? ''), true);
        if (!is_array($doc) || ($doc['kind'] ?? '') !== 'paylist-release84'
            || !is_array($doc['tuple'] ?? null)) return $fail('dokumen tuple tujuan rusak');
        $dt = $canonFn($doc['tuple']);
        if (($doc['tuple_sha256'] ?? '') !== $hashFn($dt)) {
            return $fail('hash tuple tujuan tidak cocok');
        }
        // Tuple ekonomi tujuan persis tuple origin immutable.
        if ($dt['log_id'] !== $destLogId
            || $dt['payment_id'] !== (int)$tuple['destination_payment_id']
            || $dt['target'] !== (string)$tuple['destination_target']
            || $dt['amount'] !== (int)$tuple['amount']
            || $dt['provider'] !== (string)$tuple['provider']
            || $dt['paid_at'] !== (string)$tuple['paid_at']
            || $dt['evidence_sha256'] !== (string)$tuple['evidence_sha256']
            || $dt['actor'] === ''
            || ($expectedActor !== '' && $dt['actor'] !== $expectedActor)
            || !in_array($dt['action'], ['resolve', 'forcematch', 'manual-release', 'containment'], true)) {
            return $fail('tuple ekonomi tujuan tidak persis reservasi origin');
        }
        $targetInt = preg_match('/^\d+$/', $dt['target']) && (float)$dt['target'] <= 2147483647
            ? (int)$dt['target'] : 0;
        if ((string)$op['account'] !== (string)$account
            || (string)$op['actor'] !== $dt['actor']
            || (int)$op['payment_id'] !== $dt['payment_id']
            || (int)($op['amount'] ?? 0) !== $dt['amount']
            || (int)$op['id_pelanggan'] !== $targetInt
            || (string)$op['state'] !== 'settled'
            || (int)($op['result_code'] ?? 0) !== 200) {
            return $fail('baris operasi tujuan tidak persis tuple settled');
        }
        $invCols = $pfx === 'qris_'
            ? 'id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status'
            : 'id, idtrx, id_pelanggan, layanan, tagihan, kode_unik, status';
        $pays = $q("SELECT $invCols FROM `$schema`.`{$tb['invoice']}` WHERE id = ? LIMIT 2",
            'i', [$dt['payment_id']]);
        if ($pays === null || count($pays) !== 1) return $fail('payment tujuan tidak tepat satu');
        $pay = $pays[0];
        $ledgerIdtrx = $pfx === 'qris_'
            ? str_replace('PRO-', 'INV-', (string)$pay['idtrx']) : (string)$pay['idtrx'];
        if ((string)$pay['id_pelanggan'] !== $dt['target']
            || (string)$pay['status'] !== 'PAID'
            || $pay['kode_unik'] === null
            || $expFn($baseFn($pay), (int)$pay['kode_unik']) !== $dt['amount']
            || (string)($op['idtrx'] ?? '') !== $ledgerIdtrx
            || (string)(($doc['settlement']['idtrx'] ?? '')) !== $ledgerIdtrx) {
            return $fail('payment/idtrx/nominal harapan tujuan tidak persis tuple');
        }
        if ((int)$log['amount'] !== $dt['amount']
            || (string)$log['match_status'] !== 'matched'
            || (int)($log['matched_id_payment'] ?? 0) !== $dt['payment_id']
            || (string)($log['matched_id_pelanggan'] ?? '') !== $dt['target']
            || $log['applied_at'] === null
            || (string)($log['apply_note'] ?? '') !== $noteFn($dt)) {
            return $fail('baris log tujuan tidak persis tuple applied');
        }
        if ($dt['action'] === 'resolve' && empty($log['spent_of_log_id'])) return $fail('tuple resolve tujuan atas baris tidak spent');
        if ($dt['action'] !== 'resolve' && !empty($log['spent_of_log_id'])) return $fail('tuple non-resolve tujuan atas baris spent');
        $rels = $q("SELECT account, payment_id, evidence_key, bound_by, provider, amount, action, consumed_at, idtrx FROM `$schema`.`{$tb['releases']}` WHERE log_id = ? LIMIT 2",
            'i', [$destLogId]);
        if ($rels === null || count($rels) !== 1) return $fail('ikatan pelepasan tujuan tidak tepat satu');
        $rel = $rels[0];
        if ((string)$rel['account'] !== (string)$account
            || (int)$rel['payment_id'] !== $dt['payment_id']
            || (string)$rel['evidence_key'] !== $dt['evidence_key']
            || (string)$rel['bound_by'] !== $dt['actor']
            || (string)$rel['provider'] !== $dt['provider']
            || (int)$rel['amount'] !== $dt['amount']
            || (string)$rel['action'] !== $dt['action']
            || $rel['consumed_at'] === null
            || (string)($rel['idtrx'] ?? '') !== $ledgerIdtrx) {
            return $fail('ikatan pelepasan tujuan tidak persis tuple terkonsumsi');
        }
        $binds = $q("SELECT log_id, target_id, bound_by, action FROM `$schema`.`{$tb['bindings']}` WHERE evidence_key = ? LIMIT 2",
            's', [$dt['evidence_key']]);
        if ($binds === null || count($binds) !== 1) return $fail('ikatan bukti tujuan tidak tepat satu');
        $bind = $binds[0];
        if ((int)$bind['log_id'] !== $destLogId
            || (int)$bind['target_id'] !== $dt['payment_id']
            || (string)$bind['bound_by'] !== $dt['actor']
            || (string)$bind['action'] !== $dt['action']) {
            return $fail('ikatan bukti tujuan tidak persis tuple');
        }
        $isTopup = (string)$pay['layanan'] === 'TopUp-Saldo';
        if ($isTopup) {
            $led = $q("SELECT COUNT(*) AS n FROM `$schema`.`pemasukan_hotspot` WHERE idtrx = ?",
                's', [$ledgerIdtrx]);
        } elseif ($pfx === 'qris_') {
            // Audit88: pemasukan v2New tagihan=total_tagihan,
            // metode='QRIS', idtrx bentuk INV-.
            $led = $q("SELECT COUNT(*) AS n, COALESCE(SUM(CAST(tagihan AS DECIMAL(14,2))),0) AS total, COALESCE(SUM(metode = 'QRIS'),0) AS qris_n, COALESCE(SUM(layanan = ?),0) AS layanan_n FROM `$schema`.`pemasukan` WHERE idtrx = ? AND CAST(id_pelanggan AS CHAR) = ?",
                'sss', [(string)$pay['layanan'], $ledgerIdtrx, $dt['target']]);
            if ($led !== null && count($led) === 1
                && ((int)round((float)$led[0]['total']) !== (int)round((float)($pay['total_tagihan'] ?? 0))
                    || (int)$led[0]['qris_n'] !== 1
                    || (int)$led[0]['layanan_n'] !== 1)) {
                return $fail('pemasukan tujuan tidak persis total/metode/layanan proforma (audit88)');
            }
        } else {
            $led = $q("SELECT COUNT(*) AS n, COALESCE(SUM(CAST(tagihan AS DECIMAL(14,2))),0) AS total, COALESCE(SUM(tipe_payment = 'qris'),0) AS qris_n, COALESCE(SUM(layanan = ?),0) AS layanan_n FROM `$schema`.`pemasukan` WHERE idtrx = ? AND CAST(id_pelanggan AS CHAR) = ?",
                'sss', [(string)$pay['layanan'], $ledgerIdtrx, $dt['target']]);
            if ($led !== null && count($led) === 1
                && ((int)round((float)$led[0]['total']) !== (int)ceil((float)$pay['tagihan'])
                    || (int)$led[0]['qris_n'] !== 1
                    || (int)$led[0]['layanan_n'] !== 1)) {
                return $fail('pemasukan tujuan tidak persis tagihan dasar/tipe/layanan payment');
            }
        }
        if ($led === null || count($led) !== 1 || (int)$led[0]['n'] !== 1) {
            return $fail('ledger pemasukan tujuan tidak tepat satu baris');
        }
        return [true, '', $destLogId];
    } catch (Throwable $e) {
        return $fail('validasi tuple tujuan gagal: ' . $e->getMessage());
    }
}

// Tutup hold origin sesudah settlement tujuan terbukti penuh
// (reservasi + outcome, atau rekonsiliasi RO tuple+ledger
// tujuan). Dijalankan host eksekutor; origin ditulis lewat
// writer terpin origin. Idempoten, takeover teraudit.
function paylist_release_handoff_close(mysqli $db, $logId, $actor, $evidenceRef, $provider, $paidAt, $originBilling = '') {
    return paylist_release_authority_with_strict_mysqli(
        function () use ($db, $logId, $actor, $evidenceRef, $provider, $paidAt, $originBilling) {
            return paylist_release_handoff_close_inner($db, $logId, $actor,
                $evidenceRef, $provider, $paidAt, $originBilling);
        });
}
function paylist_release_handoff_close_inner(mysqli $db, $logId, $actor, $evidenceRef, $provider, $paidAt, $originBilling = '') {
    $out = ['ok' => false, 'applied' => false, 'note' => ''];
    $actor = mb_substr(trim((string)$actor), 0, 64);
    [$providerNorm, $evidenceKey, $verr] = paylist_release_authority_validate_input_any(
        $actor, trim((string)$evidenceRef), $provider, $paidAt);
    if ($verr !== null) { $out['note'] = $verr . ' — closure hold ditolak (audit87)'; return $out; }
    [$cfg, $cfgErr] = paylist_release_authority_config();
    if ($cfg === null) { $out['note'] = $cfgErr; return $out; }
    [$actorOk, $actorErr, $actorDec] = paylist_release_authority_actor_ok($cfg, $actor);
    if (!$actorOk) { $out['note'] = $actorErr; $out['authority_decision'] = $actorDec ?? 'BLOCK_ACTOR'; return $out; }
    [$lockFh, $waitMs, $lockErr] = paylist_release_authority_lock($cfg);
    if ($lockFh === null) { $out['note'] = $lockErr; return $out; }
    $originConn = null;
    try {
        [$cfg2] = paylist_release_authority_config();
        if ($cfg2 === null || $cfg2['_digest'] !== $cfg['_digest']) {
            $out['note'] = 'config berubah di bawah lock — closure ditolak (audit87)';
            return $out;
        }
        $cfg = $cfg2;
        [$records, $journalErr] = paylist_release_authority_audit_read($cfg);
        if ($journalErr !== null) { $out['note'] = $journalErr; return $out; }
        [$cur, $other, $otherPin, $berr] = paylist_release_authority_billings($db, $cfg);
        if ($berr !== null) { $out['note'] = $berr; return $out; }
        if ($cur !== (string)$cfg['executor_billing']) {
            $out['note'] = 'closure hanya host eksekutor tetap — BLOCK non-eksekutor (audit87)';
            $out['authority_decision'] = 'BLOCK_NON_EXECUTOR';
            return $out;
        }
        $originBilling = trim((string)$originBilling) !== ''
            ? trim((string)$originBilling) : $cur;
        if (!isset($cfg['billings'][$originBilling])) {
            $out['note'] = 'origin_billing closure tidak terdaftar — ditolak (audit87)';
            return $out;
        }
        [$divDecision, $divNote] = paylist_release_authority_journal_db_divergence($cfg);
        if ($divDecision !== null) {
            $out['note'] = $divNote;
            $out['authority_decision'] = $divDecision;
            return $out;
        }
        [$originConn, $originSchema, $originErr] =
            paylist_release_authority_billing_conn($cfg, $originBilling, 'writer');
        if ($originErr !== null) { $out['note'] = $originErr; return $out; }
        $logId = (int)$logId;
        $tbOrigin = paylist_release_authority_tables($cfg, $originBilling);
        $st = $originConn->prepare("SELECT id, amount, match_status, {$tbOrigin['matched_col']} AS matched_id_payment, matched_id_pelanggan, applied_at, dedupe_key, apply_note FROM {$tbOrigin['log']} WHERE id = ?");
        $st->bind_param('i', $logId);
        $st->execute();
        $log = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$log) { $out['note'] = 'hold origin tidak ditemukan — closure ditolak (audit87)'; return $out; }
        $originHash = paylist_release_origin_hash($originBilling, $logId, (string)$log['dedupe_key']);
        $evidenceSha = hash('sha256', $evidenceKey);
        [$reservations, $rerr] = paylist_release_authority_find_records(
            $cfg, 'origin_reservation', $originHash);
        if ($rerr !== null) { $out['note'] = $rerr; return $out; }
        $reservation = null;
        foreach ($reservations as $rec) {
            $t = paylist_release_tuple_immutable(is_array($rec['tuple'] ?? null) ? $rec['tuple'] : []);
            if ($t['evidence_sha256'] === $evidenceSha
                && $t['provider'] === $providerNorm
                && $t['paid_at'] === trim((string)$paidAt)
                && $t['amount'] === (int)$log['amount']
                && $t['destination_billing'] !== $originBilling) {
                $reservation = $rec;
            }
        }
        if ($reservation === null) {
            $out['note'] = 'reservasi origin tuple persis tidak terbukti di journal — closure ditolak (audit87)';
            $out['authority_decision'] = 'BLOCK_ORIGIN_CONFLICT';
            return $out;
        }
        $tuple = paylist_release_tuple_immutable($reservation['tuple']);
        $destination = $tuple['destination_billing'];
        $originalActor = trim((string)($reservation['actor'] ?? $actor));
        $takeover = $originalActor !== $actor;
        if ($takeover) {
            $registered = [(string)$cfg['actors']['operator'], (string)$cfg['actors']['backup']];
            if (!in_array($originalActor, $registered, true)
                || !in_array($actor, $registered, true)) {
                $out['note'] = 'takeover closure hanya operator/backup terdaftar — BLOCK (audit87)';
                return $out;
            }
            $takeRecord = array_merge(
                paylist_release_authority_instrumentation($cfg, $waitMs), [
                'kind' => 'origin_takeover',
                'checked_at' => date('Y-m-d H:i:s'),
                'actor' => $actor, 'actor_role' => $cfg['_active_role'],
                'billing' => $cur, 'destination_billing' => $destination,
                'action' => 'handoff-close',
                'origin_billing' => $originBilling, 'origin_log_id' => $logId,
                'origin_dedupe_key' => (string)$log['dedupe_key'],
                'origin_hash' => $originHash,
                'tuple_sha256' => (string)$reservation['tuple_sha256'],
                'from_actor' => $originalActor, 'to_actor' => $actor,
                'to_role' => $cfg['_active_role'],
                'note' => 'takeover closure backup/operator; aktor asli dipertahankan (audit87)',
            ]);
            if (!paylist_release_authority_audit_append($cfg, $takeRecord)) {
                $out['note'] = 'catatan takeover closure gagal durabel — closure ditahan (audit87)';
                return $out;
            }
        }
        [$outcomes, $oerr] = paylist_release_authority_find_records(
            $cfg, 'release_outcome', $originHash);
        if ($oerr !== null) { $out['note'] = $oerr; return $out; }
        $outcome = null;
        foreach ($outcomes as $rec) {
            if (($rec['applied'] ?? null) === true
                && (string)($rec['tuple_sha256'] ?? '') === (string)$reservation['tuple_sha256']) {
                $outcome = $rec;
            }
        }
        // Validasi penuh ledger tujuan selalu (bukan outcome
        // saja): tuple applied + pemasukan tepat satu via RO.
        [$destRo, $destSchema, $destErr] =
            paylist_release_authority_billing_conn($cfg, $destination, 'ro');
        if ($destErr !== null) { $out['note'] = $destErr; return $out; }
        // Audit87 RO: tuple ekonomi tujuan SELALU divalidasi
        // RO berparameter account/skema tujuan sebelum
        // closure, outcome journal ada atau hilang.
        $fullOk = false; $dest = null; $destNote = '';
        foreach (['audit87-handoff:' . $originHash,
                  'audit86-handoff:' . $originHash] as $localDedupe) {
            [$okDest, $noteDest, $destLogId] =
                paylist_release_authority_dest_applied_ok(
                    $destRo, $destSchema,
                    (string)($cfg['billings'][$destination]['account'] ?? ''),
                    $localDedupe, $tuple, $originHash, $originBilling,
                    $logId, (string)$log['dedupe_key'], $originalActor,
                    $cfg, $destination);
            if ($okDest) { $fullOk = true; $dest = ['id' => $destLogId]; break; }
            if ($destNote === '') $destNote = $noteDest;
        }
        $destRo->close();
        if (!$fullOk) {
            $out['note'] = 'settlement billing tujuan tidak terbukti tuple ekonomi penuh RO (' . $destNote . ') — closure ditolak, UNKNOWN rekonsiliasi SLA <=24 jam (audit87)';
            $out['applied'] = null;
            $out['commit_status'] = 'UNKNOWN';
            $out['authority_decision'] = 'UNKNOWN_COMMIT';
            return $out;
        }
        if ($outcome === null) {
            $outcome = array_merge(
                paylist_release_authority_instrumentation($cfg, $waitMs), [
                'kind' => 'release_outcome',
                'checked_at' => date('Y-m-d H:i:s'),
                'actor' => $actor, 'actor_role' => $cfg['_active_role'],
                'billing' => $cur, 'destination_billing' => $destination,
                'decision' => 'ALLOW_OPERATOR_SINGLE',
                'action' => 'handoff-close-reconciled',
                'log_id' => (int)$dest['id'],
                'payment_id' => $tuple['destination_payment_id'],
                'paid_at' => $tuple['paid_at'], 'amount' => $tuple['amount'],
                'provider' => $tuple['provider'],
                'evidence_sha256' => $evidenceSha,
                'origin_billing' => $originBilling, 'origin_log_id' => $logId,
                'origin_dedupe_key' => (string)$log['dedupe_key'],
                'origin_hash' => $originHash,
                'tuple' => $tuple,
                'tuple_sha256' => (string)$reservation['tuple_sha256'],
                'original_actor' => $originalActor, 'takeover' => $takeover,
                'ok' => true, 'applied' => true,
                'commit_status' => 'RECONCILED_COMMITTED',
                'closure' => 'handoff_settled_close_origin_hold',
            ]);
            if (!paylist_release_authority_audit_append($cfg, $outcome)) {
                $out['note'] = 'outcome rekonsiliasi tidak tertulis durabel — closure ditahan (audit87)';
                $out['authority_decision'] = 'BLOCK_AUDIT';
                return $out;
            }
        }
        $meta = array_merge(paylist_release_authority_instrumentation($cfg, $waitMs), [
            'kind' => 'handoff_hold_closed',
            'checked_at' => date('Y-m-d H:i:s'),
            'actor' => $actor, 'actor_role' => $cfg['_active_role'],
            'billing' => $cur, 'origin_billing' => $originBilling,
            'settled_billing' => $destination,
            'hold_log_id' => $logId,
            'hold_dedupe_key' => (string)$log['dedupe_key'],
            'origin_hash' => $originHash,
            'tuple_sha256' => (string)$reservation['tuple_sha256'],
            'evidence_sha256' => $evidenceSha,
            'amount' => (int)$log['amount'],
            'original_actor' => $originalActor, 'takeover' => $takeover,
        ]);
        if (paylist_release_authority_hold_kind($log['apply_note'] ?? '', '') === 'handoff_closed') {
            if (strpos((string)$log['apply_note'], $originHash) === false
                && strpos((string)$log['apply_note'], $evidenceSha) === false) {
                $out['note'] = 'hold sudah tertutup linkage berbeda — closure ditolak (audit87)';
                $out['authority_decision'] = 'BLOCK_ORIGIN_CONFLICT';
                return $out;
            }
            [$closures, $cerr] = paylist_release_authority_find_records(
                $cfg, 'handoff_hold_closed', $originHash);
            if ($cerr !== null) { $out['note'] = $cerr; return $out; }
            $auditOk = true;
            if (count($closures) === 0) {
                $auditOk = paylist_release_authority_audit_append(
                    $cfg, $meta + ['reconciled_after_crash' => true]);
            }
            $out['ok'] = $auditOk;
            $out['applied'] = false;
            $out['idempotent'] = true;
            $out['origin_hash'] = $originHash;
            $out['destination_billing'] = $destination;
            $out['original_actor'] = $originalActor;
            $out['acting_actor'] = $actor;
            $out['takeover'] = $takeover;
            $out['authority_outcome_audited'] = $auditOk;
            $out['note'] = $auditOk
                ? 'hold origin sudah tertutup tuple sama — closure idempoten nol efek kedua (audit87)'
                : 'hold tertutup tetapi audit closure rekonsiliasi gagal — ulangi closure tuple sama (audit87)';
            return $out;
        }
        $noteKind = paylist_release_authority_hold_kind($log['apply_note'] ?? '', '');
        if ($log['applied_at'] !== null
            || $log['matched_id_payment'] !== null
            || $log['matched_id_pelanggan'] !== null
            || !in_array($noteKind, ['route_hold', 'legacy_pause_hold', 'origin_pending'], true)) {
            $out['note'] = 'baris hold origin tidak persis tak terikat/belum diterapkan pending/route-hold — closure ditolak (audit87)';
            return $out;
        }
        $note = 'audit87 handoff-closed: origin_hash=' . $originHash
            . ' billing=' . $destination
            . ' payment=' . $tuple['destination_payment_id']
            . ' evidence_sha256=' . $evidenceSha
            . ' aktor=' . $actor . '; nol kredit di billing origin';
        $note = mb_substr($note, 0, 255);
        $oldNote = $log['apply_note'];
        $upd = $originConn->prepare(
            "UPDATE {$tbOrigin['log']} SET apply_note = ? WHERE id = ? "
            . "AND applied_at IS NULL AND {$tbOrigin['matched_col']} IS NULL "
            . "AND matched_id_pelanggan IS NULL AND apply_note <=> ?");
        $upd->bind_param('sis', $note, $logId, $oldNote);
        try {
            $casOk = $upd->execute() && $upd->affected_rows === 1;
        } catch (Throwable $e) { $casOk = false; }
        $upd->close();
        if (!$casOk) {
            $st = $originConn->prepare("SELECT apply_note FROM {$tbOrigin['log']} WHERE id = ?");
            $st->bind_param('i', $logId);
            $st->execute();
            $fresh = $st->get_result()->fetch_assoc();
            $st->close();
            if ($fresh && paylist_fd_is_handoff_closed_note($fresh['apply_note'] ?? '')
                && strpos((string)$fresh['apply_note'], $originHash) !== false) {
                $out['ok'] = true; $out['idempotent'] = true;
                $out['origin_hash'] = $originHash;
                $out['note'] = 'closure hold origin sudah terjadi tepat sekali — idempoten (audit87)';
                return $out;
            }
            $out['note'] = 'transisi closure hold kalah CAS — ditolak (audit87)';
            return $out;
        }
        $auditOk = paylist_release_authority_audit_append($cfg, $meta);
        $out['ok'] = true;
        $out['applied'] = false;
        $out['origin_hash'] = $originHash;
        $out['destination_billing'] = $destination;
        $out['original_actor'] = $originalActor;
        $out['acting_actor'] = $actor;
        $out['takeover'] = $takeover;
        $out['authority_outcome_audited'] = $auditOk;
        $out['note'] = 'hold origin ditutup tanpa replay, nol kredit billing origin (audit87)'
            . ($auditOk ? '' : ' [audit closure gagal tertulis — ulangi closure tuple sama untuk rekonsiliasi idempoten]');
        return $out;
    } catch (Throwable $e) {
        $out['note'] = 'closure hold gagal: ' . $e->getMessage() . ' (audit87)';
        return $out;
    } finally {
        if ($originConn instanceof mysqli) {
            try { $originConn->close(); } catch (Throwable $i) {}
        }
        paylist_release_authority_unlock($lockFh);
    }
}

// Handoff: origin hold billing asal, settlement billing
// tujuan, dijalankan host eksekutor tetap. Dedupe lokal
// audit87-handoff:<origin_hash> stabil.
function paylist_release_handoff_reconcile(mysqli $db, $holdDedupe, $paymentId, $actor, $evidenceRef, $paidAt, $target, $provider, callable $releaseFn, $destinationBilling = '', $originBilling = '', $merchantAccount = '', $merchantEvidenceRef = '') {
    $out = ['ok' => false, 'applied' => false, 'note' => ''];
    $actor = mb_substr(trim((string)$actor), 0, 64);
    $holdDedupe = trim((string)$holdDedupe);
    if ($holdDedupe === '' || (int)$paymentId <= 0 || trim((string)$target) === '') {
        $out['note'] = 'hold-dedupe/payment/target wajib lengkap — handoff ditolak (audit87)';
        return $out;
    }
    [$providerNorm, $evidenceKey, $verr] = paylist_release_authority_validate_input_any(
        $actor, trim((string)$evidenceRef), $provider, $paidAt);
    if ($verr !== null) { $out['note'] = $verr . ' — handoff ditolak (audit87)'; return $out; }
    $localLogId = 0;
    $holdInfo = ['from_billing' => null, 'hold_log_id' => 0, 'origin_hash' => null];
    // Audit91-composed: resolve baca origin saja; create insert
    // log tujuan dijalankan otoritas sesudah reservasi durabel.
    $prepareResolve = function ($cfg, $executor, $destination, $destConn)
        use ($holdDedupe, $actor, $evidenceKey, $originBilling, &$localLogId, &$holdInfo) {
        $origin = trim((string)$originBilling) !== ''
            ? trim((string)$originBilling)
            : (string)$cfg['billings'][$destination]['other'];
        if (!isset($cfg['billings'][$origin]) || $origin === $destination) {
            return [null, 0, 'origin_billing handoff wajib billing lain terdaftar — ditolak (audit87)', null];
        }
        [$originRo, $originSchema, $oerr] =
            paylist_release_authority_billing_conn($cfg, $origin, 'ro');
        if ($oerr !== null) return [null, 0, $oerr, null];
        try {
            $st = $originRo->prepare(
                "SELECT id, device, source_pkg, amount, raw_title, raw_text, notif_time, "
                . "match_status, " . paylist_release_authority_tables($cfg, $origin)['matched_col'] . " AS matched_id_payment, matched_id_pelanggan, applied_at, dedupe_key, apply_note "
                . "FROM `$originSchema`.`" . paylist_release_authority_tables($cfg, $origin)['log'] . "` WHERE dedupe_key = ? LIMIT 1");
            $st->bind_param('s', $holdDedupe);
            $st->execute();
            $hold = $st->get_result()->fetch_assoc();
            $st->close();
        } catch (Throwable $e) { $hold = null; }
        $originRo->close();
        if (!$hold || (int)($hold['amount'] ?? 0) <= 0) {
            return [null, 0, 'hold origin tidak terbukti — handoff ditolak tanpa replay (audit87)', null];
        }
        $kind = paylist_release_authority_hold_kind($hold['apply_note'] ?? '', '');
        if (!in_array($kind, ['route_hold', 'legacy_pause_hold', 'origin_pending', 'handoff_closed'], true)
            || $hold['applied_at'] !== null
            || $hold['matched_id_payment'] !== null
            || $hold['matched_id_pelanggan'] !== null) {
            return [null, 0, 'hold origin bukan route-hold/pending tak terikat belum diterapkan — handoff ditolak tanpa replay (audit87)', null];
        }
        $originHash = paylist_release_origin_hash($origin, (int)$hold['id'], $holdDedupe);
        $localDedupe = 'audit87-handoff:' . $originHash;
        $payload = json_encode(['audit87_handoff' => [
            'from_billing' => $origin,
            'hold_log_id' => (int)$hold['id'],
            'hold_dedupe_key' => $holdDedupe,
            'origin_hash' => $originHash,
            'evidence_sha256' => hash('sha256', $evidenceKey),
            'reconciled_by' => $actor,
        ]], JSON_UNESCAPED_SLASHES);
        if ($payload === false) return [null, 0, 'payload handoff gagal diserialisasi — ditolak (audit87)', null];
        $holdInfo = ['from_billing' => $origin, 'hold_log_id' => (int)$hold['id'],
            'origin_hash' => $originHash];
        $create = function ($destConn) use ($cfg, $destination, $hold, $origin,
                $holdDedupe, $originHash, $localDedupe, $payload, &$localLogId) {
        $ins = $destConn->prepare(
            "INSERT INTO " . paylist_release_authority_tables($cfg, $destination)['log'] . " (device, source_pkg, amount, raw_title, raw_text, "
            . "notif_time, dedupe_key, match_status, payload_json) "
            . "VALUES (?, ?, ?, ?, ?, ?, ?, 'logged', ?) "
            . "ON DUPLICATE KEY UPDATE id = id");
        $device = (string)($hold['device'] ?? 'operator-handoff');
        $pkg = (string)($hold['source_pkg'] ?? '');
        $amount = (int)$hold['amount'];
        $title = (string)($hold['raw_title'] ?? '');
        $text = (string)($hold['raw_text'] ?? '');
        $notifTime = $hold['notif_time'] ?? null;
        $ins->bind_param('ssisssss', $device, $pkg, $amount, $title, $text,
            $notifTime, $localDedupe, $payload);
        if (!$ins->execute()) {
            $ins->close();
            return [0, 'baris rekonsiliasi handoff gagal dibuat — ditolak (audit87)'];
        }
        $ins->close();
        $sel = $destConn->prepare('SELECT id, amount, payload_json FROM ' . paylist_release_authority_tables($cfg, $destination)['log'] . ' WHERE dedupe_key = ? LIMIT 1');
        $sel->bind_param('s', $localDedupe);
        $sel->execute();
        $local = $sel->get_result()->fetch_assoc();
        $sel->close();
        if (!$local || (int)$local['amount'] !== $amount) {
            return [0, 'baris rekonsiliasi handoff tidak persis origin — ditolak (audit87)'];
        }
        $localPayload = paylist_release_authority_handoff_payload($local['payload_json'] ?? '');
        if (!$localPayload
            || (string)($localPayload['from_billing'] ?? '') !== $origin
            || (int)($localPayload['hold_log_id'] ?? 0) !== (int)$hold['id']
            || (string)($localPayload['hold_dedupe_key'] ?? '') !== $holdDedupe) {
            return [0, 'payload baris handoff lokal tidak persis origin — ditolak (audit87)'];
        }
        $localLogId = (int)$local['id'];
        return [$localLogId, null];
        };
        return [['billing' => $origin, 'log_id' => (int)$hold['id'],
                 'dedupe_key' => $holdDedupe],
            (int)$hold['amount'], null, $create];
    };
    $ctx = [
        'actor' => $actor, 'evidence' => $evidenceRef,
        'provider' => $providerNorm, 'paid_at' => $paidAt,
        'log_id' => 0, 'payment_id' => (int)$paymentId,
        'target' => (string)$target,
        'merchant_account' => trim((string)$merchantAccount),
        'merchant_evidence_ref' => trim((string)$merchantEvidenceRef),
        'action' => 'handoff-reconcile', 'prepare_resolve' => $prepareResolve,
        'callback_dialect' => paylist_release_authority_callback_dialect($releaseFn),
        'result_base' => $out,
    ];
    if (trim((string)$destinationBilling) !== '') {
        $ctx['destination_billing'] = trim((string)$destinationBilling);
    }
    $res = paylist_release_authority_run($db, $ctx,
        function ($destConn) use ($paymentId, $actor, $evidenceRef, $paidAt, $target, $providerNorm, $releaseFn, &$localLogId) {
            return $releaseFn($destConn, $localLogId, (int)$paymentId, $actor,
                $evidenceRef, $paidAt, $target, $providerNorm);
        });
    $res['handoff_local_log_id'] = $localLogId;
    $res['handoff_from_billing'] = $holdInfo['from_billing'];
    $res['handoff_hold_log_id'] = $holdInfo['hold_log_id'];
    if (!isset($res['origin_hash'])) $res['origin_hash'] = $holdInfo['origin_hash'];
    return $res;
}

// Direct destination: log+invoice sah di billing tujuan
// (mis. v2New) diproses host eksekutor tetap (warganet)
// lewat writer tujuan, origin = tujuan.
function paylist_release_destination_direct(mysqli $db, $destinationBilling, $logId, $paymentId, $actor, $evidenceRef, $paidAt, $target, $provider, callable $releaseFn, $merchantAccount = '', $merchantEvidenceRef = '') {
    $out = ['ok' => false, 'applied' => false, 'note' => ''];
    return paylist_release_authority_run($db, [
        'actor' => $actor, 'evidence' => $evidenceRef,
        'provider' => $provider, 'paid_at' => $paidAt,
        'log_id' => (int)$logId, 'payment_id' => (int)$paymentId,
        'target' => (string)$target,
        'destination_billing' => trim((string)$destinationBilling),
        'callback_dialect' => paylist_release_authority_callback_dialect($releaseFn),
        'merchant_account' => trim((string)$merchantAccount),
        'merchant_evidence_ref' => trim((string)$merchantEvidenceRef),
        'action' => 'destination-direct', 'result_base' => $out,
    ], function ($destConn) use ($logId, $paymentId, $actor, $evidenceRef, $paidAt, $target, $provider, $releaseFn) {
        return $releaseFn($destConn, (int)$logId, (int)$paymentId, $actor,
            $evidenceRef, $paidAt, $target, $provider);
    });
}
