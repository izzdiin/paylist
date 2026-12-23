<?php
// Outbox transaksional efek luar Paylist (prototipe staging D16).
// Baris di-INSERT di dalam transaksi apply yang sama dengan pelunasan;
// notify tidak melakukan I/O luar. Worker (effect_worker.php) mengklaim
// dengan fencing token, backoff, dan batas 5 percobaan. Payload TIDAK
// memuat password router/gateway: kredensial dibaca worker dari DB
// pada saat eksekusi.

function paylist_effect_enqueue(mysqli $db, $logId, $kind, array $payload, $source = 'qris') {
    // Audit41 P1 namespace source kanonis: source kolom adalah
    // otoritas; payload yang menyebut source berbeda DITOLAK
    // (bukan dipercaya/ditimpa diam-diam), payload tanpa source
    // dicap source kanonis agar semua jalur konsisten.
    if (isset($payload['source']) && (string)$payload['source'] !== (string)$source) {
        throw new InvalidArgumentException('source payload outbox tidak cocok dengan source kanonis: payload=' . (string)$payload['source'] . ' kanonis=' . (string)$source);
    }
    $payload['source'] = $source;
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) throw new RuntimeException('payload outbox tidak bisa di-encode JSON');
    if (!in_array($kind, ['mikrotik', 'wa', 'email'], true)) throw new InvalidArgumentException('kind outbox tidak dikenal: ' . $kind);
    if ((int)$logId <= 0) throw new InvalidArgumentException('log_id outbox tidak valid');
    // Audit40: source membedakan log_id baris log QRIS dari payment.id
    // settlement manual (kunci unik (source, log_id, kind), pola deV2).
    if (!in_array($source, ['qris', 'manual'], true)) throw new InvalidArgumentException('source outbox tidak dikenal: ' . $source);
    // INSERT biasa, bukan INSERT IGNORE: duplikat kunci unik
    // (log_id, kind) adalah no-op idempoten (retry apply), tetapi
    // kegagalan insert lain (kind tidak valid, payload rusak, dsb.)
    // WAJIB melempar agar transaksi apply rollback, bukan tertelan
    // diam-diam sementara pelunasan ter-commit tanpa efek.
    try {
        $stmt = $db->prepare("INSERT INTO paylist_effect_outbox (log_id, source, kind, payload) VALUES (?, ?, ?, ?)");
        $stmt->bind_param('isss', $logId, $source, $kind, $json);
        $stmt->execute();
        $n = $stmt->affected_rows;
        $stmt->close();
        return $n;
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() === 1062) return 0; // duplikat unik: sudah terantri
        throw $e;
    }
}

function paylist_effect_backoff_seconds($attempts) {
    $map = [1 => 60, 2 => 300, 3 => 900, 4 => 3600];
    return $map[(int)$attempts] ?? 3600;
}

// ================= Audit34-MT (11 Des 2026) =================
// MikroTik asinkron: desired state + generation fencing + serialisasi
// per pelanggan + anggaran per kind + watchdog.
// Anggaran default per putaran worker: mikrotik 2, wa 2, email 1.
// Cap MikroTik per router per putaran: 1 (serialisasi antar proses
// lewat GET_LOCK per router; antar pelanggan lewat GET_LOCK per
// pelanggan, non-blocking — sibuk berarti baris dilewati putaran ini).
define('A34_MT_PER_ROUTER_PER_PASS', 1);

function paylist_a34_lock_name_pelanggan($idPelanggan) { return 'a34mt-wg-p-' . (int)$idPelanggan; }
function paylist_a34_lock_name_router($router) { return 'a34mt-wg-r-' . substr(md5((string)$router), 0, 16); }
function paylist_a34_get_lock(mysqli $db, $name) {
    $s = $db->prepare("SELECT GET_LOCK(?, 0) AS g");
    if (!$s) return false;
    $s->bind_param('s', $name);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return $row && (int)$row['g'] === 1;
}
function paylist_a34_release_lock(mysqli $db, $name) {
    try {
        $s = $db->prepare("SELECT RELEASE_LOCK(?) AS r");
        if (!$s) return;
        $s->bind_param('s', $name);
        $s->execute();
        $s->close();
    } catch (Throwable $e) { /* lepas kunci best-effort */ }
}

// --- Provisioning MikroTik: desired state + generation fencing ---
// Satu baris per (id_pelanggan, generation). Generation naik 1 tiap
// settlement baru atas pelanggan yang sama; worker hanya menerapkan
// baris generation == MAX(generation) pelanggan itu. Baris lama =
// superseded (outbox-nya cancelled, tanpa set ke router).
// last_known_profile = profil live terakhir yang TERVERIFIKASI worker
// (NULL = belum ada baseline; live pertama diterima sebagai baseline
// dan dicatat di live_profile, bukan ditolak sebagai override).
// force_next = 1: operator mengakui override tak dikenal untuk satu
// eksekusi berikutnya (di-set requeue --force, dibersihkan worker).
// WAJIB dipanggil sambil memegang kunci baris pelanggan (FOR UPDATE)
// di transaksi settlement — paylist_apply.php sudah melakukannya.
function paylist_mikrotik_prov_create(mysqli $db, $logId, $idPelanggan, $username, $layanan, $router, $statusSebelum = null, $source = 'qris') {
    $idPelanggan = (int)$idPelanggan;
    $logId = (int)$logId;
    if ($idPelanggan <= 0 || $layanan === '' || $router === '') throw new InvalidArgumentException('provisioning mikrotik tidak lengkap');
    // A35-1: username PPP kosong tidak boleh lolos ke provisioning —
    // executor lama (deV2) menganggapnya sukses; di sini ditolak di
    // pembuatan supaya tidak ada baris provisioning tanpa identitas.
    if ((string)$username === '' || (string)$username === '0') throw new InvalidArgumentException('username provisioning mikrotik kosong');
    // A35-3: sinkronkan pembuatan generasi dengan eksekusi in-flight.
    // Worker memegang GET_LOCK pelanggan selama klaim+eksekusi+finalisasi;
    // pembuatan menunggu kunci itu (maks 3 dtk) supaya generasi baru
    // tidak mendarat di tengah perintah lama. Gagal dapat kunci =
    // lanjut tanpa kunci (dicatat); revalidasi executor tetap jadi
    // penahan — pembuatan TIDAK PERNAH menggagalkan settlement.
    $lockName = paylist_a34_lock_name_pelanggan($idPelanggan);
    $locked = paylist_a34_get_lock_timeout($db, $lockName, 3);
    if (!$locked) error_log('[A35-GEN-LOCK] pelanggan=' . $idPelanggan . ' kunci generasi tidak didapat dalam 3 dtk; lanjut tanpa kunci (revalidasi executor jadi penahan)');
    try {
        $q = $db->prepare("SELECT COALESCE(MAX(generation), 0) AS m FROM paylist_mikrotik_provisioning WHERE id_pelanggan = ?");
        $q->bind_param('i', $idPelanggan);
        $q->execute();
        $gen = (int)$q->get_result()->fetch_assoc()['m'] + 1;
        $q->close();
        // A34-MT: wariskan last_known_profile generasi sebelumnya — tanpa
        // ini, generasi baru mulai dengan last_known NULL sehingga perubahan
        // manual yang terjadi ANTAR settlement tidak terdeteksi sebagai
        // override (celah: operator mengubah profil sesudah gen lama
        // terverifikasi, gen baru menimpanya diam-diam).
        $prevKnown = null;
        $pq = $db->prepare("SELECT last_known_profile FROM paylist_mikrotik_provisioning WHERE id_pelanggan = ? ORDER BY generation DESC LIMIT 1");
        $pq->bind_param('i', $idPelanggan);
        $pq->execute();
        $prow = $pq->get_result()->fetch_assoc();
        $pq->close();
        if ($prow && $prow['last_known_profile'] !== null && (string)$prow['last_known_profile'] !== '') $prevKnown = (string)$prow['last_known_profile'];
        // A35-2: expected_prior_profile otoritatif (snapshot saat
        // pembuatan, di bawah kunci baris pelanggan): profil live yang
        // PALING MUNGKIN sebelum settlement ini. Dipakai executor untuk
        // membedakan override manual tak dikenal dari keadaan sistem
        // yang dikenal — terutama event pertama yang last_known-nya NULL.
        $expectedPrior = paylist_mikrotik_prov_expected_prior($db, $idPelanggan, $logId, $statusSebelum);
        try {
            if (!in_array($source, ['qris', 'manual'], true)) throw new InvalidArgumentException('source provisioning tidak dikenal: ' . $source);
            $srcProv = $source;
            $ins = $db->prepare("INSERT INTO paylist_mikrotik_provisioning (id_pelanggan, log_id, source, router, username, desired_profile, generation, status, last_known_profile, expected_prior_profile) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)");
            $ins->bind_param('iissssiss', $idPelanggan, $logId, $srcProv, $router, $username, $layanan, $gen, $prevKnown, $expectedPrior);
            $ins->execute();
            $id = (int)$ins->insert_id;
            $ins->close();
            return [$id, $gen];
        } catch (mysqli_sql_exception $e) {
            // 1062 duplikat unik; 1020 record berubah sejak snapshot
            // (balapan generasi yang sama di MariaDB) — keduanya
            // dinilai lewat fallback current-read source+log_id.
            if (!in_array((int)$e->getCode(), [1062, 1020], true)) throw $e;
            // Audit41: fallback duplikat WAJIB cocok source+log_id;
            // log_id numerik sama dari namespace lain (manual
            // payment.id vs QRIS log.id) BUKAN baris yang sama.
            try {
                $f = $db->prepare("SELECT id, log_id, source FROM paylist_mikrotik_provisioning WHERE id_pelanggan = ? AND generation = ? LIMIT 1 FOR UPDATE");
                $f->bind_param('ii', $idPelanggan, $gen);
                $f->execute();
                $row = $f->get_result()->fetch_assoc();
                $f->close();
            } catch (mysqli_sql_exception $e2) {
                if ((int)$e2->getCode() === 1020) {
                    // Snapshot transaksi ini lebih tua dari baris
                    // pemenang: source/log_id-nya tidak terverifikasi
                    // di sini. Tolak retryable (kode 1020) agar
                    // transaksi utuh diulang dengan snapshot segar —
                    // JANGAN mengembalikan baris namespace lain.
                    throw new RuntimeException('konflik provisioning: generasi bertabrakan, source/log_id pemenang tidak terverifikasi dalam snapshot ini — rollback dan retry transaksi utuh', 1020);
                }
                throw $e2;
            }
            if ($row && (int)$row['log_id'] === $logId && (string)$row['source'] === (string)$source) return [(int)$row['id'], $gen];
            if ($row && (int)$row['log_id'] === $logId) throw new RuntimeException('konflik provisioning: log_id numerik sama tetapi source berbeda (' . (string)$row['source'] . ' vs ' . (string)$source . ') — ditolak, periksa manual');
            throw $e;
        }
    } finally {
        if ($locked) paylist_a34_release_lock($db, $lockName);
    }
}
function paylist_mikrotik_prov_get(mysqli $db, $provId) {
    $s = $db->prepare("SELECT * FROM paylist_mikrotik_provisioning WHERE id = ? LIMIT 1");
    $s->bind_param('i', $provId);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return $row ?: null;
}
// Update best-effort atas kolom provisioning (whitelist); tidak pernah
// melempar — kegagalan catat tidak boleh menggagalkan eksekusi MT.
// Nilai 'NOW' untuk verified_at diterjemahkan ke NOW() SQL.
function paylist_mikrotik_prov_update(mysqli $db, $provId, array $fields) {
    $allowed = ['status','live_profile','last_known_profile','last_error','operator_note','force_next','verified_at','attempts','requeue_count'];
    $sets = []; $vals = []; $types = '';
    foreach ($fields as $k => $v) {
        if (!in_array($k, $allowed, true)) continue;
        if ($k === 'verified_at' && $v === 'NOW') { $sets[] = "`verified_at` = NOW()"; continue; }
        $sets[] = "`$k` = ?";
        $vals[] = $v;
        $types .= is_int($v) ? 'i' : 's';
    }
    if (!$sets) return false;
    try {
        $sql = "UPDATE paylist_mikrotik_provisioning SET " . implode(', ', $sets) . " WHERE id = ?";
        $vals[] = (int)$provId; $types .= 'i';
        $s = $db->prepare($sql);
        if (!$s) return false;
        $s->bind_param($types, ...$vals);
        $s->execute();
        $ok = $s->affected_rows >= 0;
        $s->close();
        return $ok;
    } catch (Throwable $e) { error_log('A34 prov update gagal: prov=' . $provId . ' ' . $e->getMessage()); return false; }
}
function paylist_mikrotik_prov_mark_failed(mysqli $db, $provId, $errShort) {
    try {
        $s = $db->prepare("UPDATE paylist_mikrotik_provisioning SET status = 'failed', last_error = ? WHERE id = ? AND status = 'pending'");
        $s->bind_param('si', $errShort, $provId);
        $s->execute();
        $s->close();
    } catch (Throwable $e) { error_log('A34 prov mark-failed gagal: prov=' . $provId . ' ' . $e->getMessage()); }
}
// Requeue manual operator (CLI mikrotik_requeue.php): provisioning
// kembali pending (+1 requeue, force_next bila --force) dan baris outbox
// mikrotik terkait (failed/cancelled) kembali pending attempts=0.
// TIDAK menyentuh payment/proforma/pelanggan: status bayar tetap PAID.
// Requeue manual operator (CLI mikrotik_requeue.php): provisioning
// kembali pending (+1 requeue, force_next bila --force) dan baris outbox
// mikrotik terkait (failed/cancelled) kembali pending attempts=0.
// TIDAK menyentuh payment/proforma/pelanggan: status bayar tetap PAID.
// A35-4: baca DI DALAM transaksi dengan kunci baris (FOR UPDATE) +
// UPDATE CAS status + reset outbox CAS per baris + audit actor/reason
// wajib (tabel paylist_mikrotik_requeue_audit, satu baris per reset
// yang lolos). Dua operator konkuren: tepat satu yang lolos CAS;
// yang lain ditolak bersih. Nol baris outbox cocok = DITOLAK (bukan
// sukses palsu) kecuali sudah ada baris pending/sending yang akan
// diproses.
function paylist_mikrotik_requeue(mysqli $db, $provId, $force = false, $actor = '', $reason = '') {
    $provId = (int)$provId;
    $actor = trim((string)$actor);
    $reason = trim((string)$reason);
    if ($actor === '' || $reason === '') return [false, 'requeue ditolak: actor dan reason wajib diisi (audit)'];
    if (mb_strlen($actor) > 128) return [false, 'actor terlalu panjang (maks 128 karakter)'];
    if (mb_strlen($reason) > 255) return [false, 'reason terlalu panjang (maks 255 karakter)'];
    $db->begin_transaction();
    try {
        $s = $db->prepare("SELECT * FROM paylist_mikrotik_provisioning WHERE id = ? FOR UPDATE");
        $s->bind_param('i', $provId);
        $s->execute();
        $prov = $s->get_result()->fetch_assoc();
        $s->close();
        if (!$prov) { $db->rollback(); return [false, 'provisioning tidak ditemukan: ' . $provId]; }
        if ($prov['status'] === 'active') { $db->rollback(); return [false, 'provisioning sudah active — tidak perlu requeue']; }
        if ($prov['status'] === 'pending') { $db->rollback(); return [false, 'provisioning masih pending — tidak perlu requeue']; }
        $prevStatus = (string)$prov['status'];
        $rq = (int)$prov['requeue_count'] + 1;
        $fn = $force ? 1 : 0;
        $u = $db->prepare("UPDATE paylist_mikrotik_provisioning SET status = 'pending', last_error = NULL, force_next = ?, requeue_count = ?, verified_at = NULL WHERE id = ? AND status = ?");
        $u->bind_param('iiis', $fn, $rq, $provId, $prevStatus);
        $u->execute();
        $casOk = $u->affected_rows === 1;
        $u->close();
        if (!$casOk) { $db->rollback(); return [false, 'requeue ditolak: provisioning sudah direset/diproses pihak lain (status berubah)']; }
        $srcProvRq = in_array($prov['source'] ?? 'qris', ['qris', 'manual'], true) ? (string)$prov['source'] : null;
        if ($srcProvRq === null) { $db->rollback(); return [false, 'requeue ditolak: source provisioning tidak dikenal — periksa manual']; }
        $sel = $db->prepare("SELECT id, source, log_id, payload FROM paylist_effect_outbox WHERE kind = 'mikrotik' AND status IN ('failed','cancelled')");
        $sel->execute();
        $rows = $sel->get_result()->fetch_all(MYSQLI_ASSOC);
        $sel->close();
        $nOut = 0;
        foreach ($rows as $r) {
            $pl = json_decode((string)$r['payload'], true);
            if (!is_array($pl) || (int)($pl['provisioning_id'] ?? 0) !== (int)$provId) continue;
            // Audit41: baris outbox terikat provisioning ini tetapi
            // namespace source/log_id berbeda = tidak cocok, tolak
            // seluruh requeue (jangan reset baris namespace lain).
            if ((string)$r['source'] !== $srcProvRq || (int)$r['log_id'] !== (int)$prov['log_id']
                || (isset($pl['source']) && (string)$pl['source'] !== (string)$r['source'])) {
                $db->rollback();
                return [false, 'requeue ditolak: baris outbox ' . (int)$r['id'] . ' source/log_id tidak cocok dengan provisioning ' . $provId . ' (' . (string)$r['source'] . '/' . (int)$r['log_id'] . ' vs ' . $srcProvRq . '/' . (int)$prov['log_id'] . ') — periksa manual'];
            }
            $o = $db->prepare("UPDATE paylist_effect_outbox SET status = 'pending', attempts = 0, next_attempt_at = NULL, last_error = NULL, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status IN ('failed','cancelled')");
            $oid = (int)$r['id'];
            $o->bind_param('i', $oid);
            $o->execute();
            $nOut += (int)$o->affected_rows;
            $o->close();
        }
        $catatan = '';
        if ($nOut === 0) {
            $chk = $db->prepare("SELECT id, status FROM paylist_effect_outbox WHERE source = ? AND log_id = ? AND kind = 'mikrotik' LIMIT 1");
            $logIdProv = (int)$prov['log_id'];
            $srcProv = in_array($prov['source'] ?? 'qris', ['qris', 'manual'], true) ? (string)$prov['source'] : 'qris';
            $chk->bind_param('si', $srcProv, $logIdProv);
            $chk->execute();
            $ada = $chk->get_result()->fetch_assoc();
            $chk->close();
            if (!$ada) { $db->rollback(); return [false, 'requeue ditolak: tidak ada baris outbox mikrotik untuk provisioning ' . $provId . ' (log_id ' . $logIdProv . ') — periksa manual']; }
            if ($ada['status'] === 'pending' || $ada['status'] === 'sending') {
                $catatan = '; outbox sudah ' . $ada['status'] . ', tidak ada yang direset';
            } elseif ($ada['status'] === 'sent') {
                $db->rollback(); return [false, 'requeue ditolak: outbox mikrotik sudah sent tetapi provisioning ' . $prevStatus . ' — keadaan tidak konsisten, periksa manual'];
            } else {
                $db->rollback(); return [false, 'requeue ditolak: baris outbox ' . (int)$ada['id'] . ' berstatus ' . $ada['status'] . ' tetapi tidak terikat provisioning ' . $provId . ' — periksa manual'];
            }
        }
        $au = $db->prepare("INSERT INTO paylist_mikrotik_requeue_audit (prov_id, actor, reason, is_force, prev_status, outbox_reset) VALUES (?, ?, ?, ?, ?, ?)");
        $au->bind_param('issisi', $provId, $actor, $reason, $fn, $prevStatus, $nOut);
        $au->execute();
        $au->close();
        $db->commit();
        return [true, 'provisioning ' . $provId . ' kembali pending (requeue ke-' . $rq . ', force=' . ($force ? 'ya' : 'tidak') . '), outbox mikrotik direset: ' . $nOut . $catatan . ' — dicatat audit oleh ' . $actor];
    } catch (Throwable $e) {
        $db->rollback();
        return [false, 'requeue gagal: ' . $e->getMessage()];
    }
}
// ================= Akhir Audit34-MT =================

// ================= Audit35 (11 Des 2026, temuan P1 Audit 35) =================
// (1) Klasifikasi legacy eksplisit + fail-closed provisioning/secret.
// (2) Expected prior otoritatif untuk deteksi override (event pertama).
// (3) Revalidasi generasi sinkron (pra-set + pra-active CAS).
// (4) Requeue CAS + audit actor/reason.
// (5) Reaper bersama lease+lock + tulis provisioning difence klaim-token.

// Profil live yang dikenal sistem sebagai hasil tindakan ADMINISTRATIF
// (bukan override manual): cron/status.php + cron/status-fonnte.php +
// status.php menaruh profile 'ISOLIR' saat pelanggan diisolir, sampai
// pembayaran berikutnya mengembalikan profile = layanan
// (cust/change_package.php). SUSPEND TIDAK mengubah profil — hanya
// disable secret — jadi bukan anggota set ini.
define('A35_ADMIN_PROFILES', ['ISOLIR']);

function paylist_a34_get_lock_timeout(mysqli $db, $name, $timeout) {
    $s = $db->prepare("SELECT GET_LOCK(?, ?) AS g");
    if (!$s) return false;
    $t = (int)$timeout;
    $s->bind_param('si', $name, $t);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return $row && (int)$row['g'] === 1;
}

// Klaim outbox masih dipegang pemanggil ini? (status 'sending' +
// claim_token cocok.) Dipakai semua tulis provisioning di jalur
// executor supaya penulis basi (klaim sudah direap/difinalisasi pihak
// lain) tidak menimpa state yang lebih baru.
function paylist_mikrotik_prov_claim_held(mysqli $db, $outboxId, $claimToken) {
    if ((int)$outboxId <= 0 || $claimToken === null || (string)$claimToken === '') return false;
    try {
        $c = $db->prepare("SELECT id FROM paylist_effect_outbox WHERE id = ? AND status = 'sending' AND claim_token = ? LIMIT 1");
        $c->bind_param('is', $outboxId, $claimToken);
        $c->execute();
        $hit = $c->get_result()->fetch_assoc();
        $c->close();
        return $hit !== null && $hit !== false;
    } catch (Throwable $e) { error_log('[A35-CLAIM-CEK-GAGAL] outbox=' . $outboxId . ' ' . $e->getMessage()); return false; }
}

// Hitung expected_prior_profile (best-effort, tidak pernah melempar —
// gagal hitung = NULL = executor fail-closed). Urutan otoritatif:
//  1. last_known terwariskan (live terakhir TERVERIFIKASI worker);
//  2. desired generasi 'active' terbaru (niat sistem terakhir yang
//     sudah diterapkan);
//  3. 'ISOLIR' bila status PRA-BAYAR pelanggan ISOLIR (isolasi
//     administratif; SUSPEND tidak mengubah profil, jadi bukan prior);
//  4. layanan terdaftar pelanggan.
// pemasukan.layanan SENGAJA tidak dipakai: itu layanan yang DIBAYAR
// (= desired), bukan prior. Bila settlement sebelumnya tak pernah
// tereksekusi, pemasukan itu justru desired yang belum diterapkan —
// memakainya sebagai prior akan salah mengklasifikasi profil live
// yang sah sebagai override (terbukti regresi A34 t10 B3). Bila
// settlement sebelumnya tereksekusi, cabang 2 sudah menutupnya.
// $statusSebelum = status_pembayaran SEBELUM UPDATE ke PAID (apply
// membacanya FOR UPDATE di awal transaksi); bila null, dibaca segar
// dari pelanggan (sudah PAID untuk jalur apply — cabang 3 tidak kena,
// tetapi cabang 1/4/5 tetap berlaku).
function paylist_mikrotik_prov_expected_prior(mysqli $db, $idPelanggan, $logId, $statusSebelum = null) {
    try {
        $q = $db->prepare("SELECT last_known_profile FROM paylist_mikrotik_provisioning WHERE id_pelanggan = ? ORDER BY generation DESC LIMIT 1");
        $q->bind_param('i', $idPelanggan);
        $q->execute();
        $row = $q->get_result()->fetch_assoc();
        $q->close();
        if ($row && $row['last_known_profile'] !== null && (string)$row['last_known_profile'] !== '') return (string)$row['last_known_profile'];
        $q = $db->prepare("SELECT desired_profile FROM paylist_mikrotik_provisioning WHERE id_pelanggan = ? AND status = 'active' ORDER BY generation DESC LIMIT 1");
        $q->bind_param('i', $idPelanggan);
        $q->execute();
        $row = $q->get_result()->fetch_assoc();
        $q->close();
        if ($row && (string)($row['desired_profile'] ?? '') !== '') return (string)$row['desired_profile'];
        if ($statusSebelum === null) {
            $q = $db->prepare("SELECT status_pembayaran FROM pelanggan WHERE id_pelanggan = ? LIMIT 1");
            $q->bind_param('i', $idPelanggan);
            $q->execute();
            $prow = $q->get_result()->fetch_assoc();
            $q->close();
            $statusSebelum = $prow ? (string)($prow['status_pembayaran'] ?? '') : '';
        }
        if ($statusSebelum === 'ISOLIR') return 'ISOLIR';
        $q = $db->prepare("SELECT layanan FROM pelanggan WHERE id_pelanggan = ? LIMIT 1");
        $q->bind_param('i', $idPelanggan);
        $q->execute();
        $pl = $q->get_result()->fetch_assoc();
        $q->close();
        if ($pl && (string)($pl['layanan'] ?? '') !== '') return (string)$pl['layanan'];
        return null;
    } catch (Throwable $e) {
        error_log('[A35-PRIOR] hitung expected_prior gagal (pelanggan=' . $idPelanggan . '): ' . $e->getMessage());
        return null;
    }
}

// Himpunan prior yang DIKENAL sistem saat eksekusi (A35-2, dihitung
// segar dari DB — bukan hanya snapshot saat pembuatan). Live yang
// TIDAK ada di himpunan ini = override manual tak dikenal.
// Isi: last_known + expected_prior baris ini, profil administratif
// 'ISOLIR', PLUS profil live yang pernah DIAMATI worker pada generasi
// sebelumnya (live_profile tercatat) dan desired generasi 'active'
// sebelumnya. Alasannya: set generasi lama yang sudah mendarat
// (mis. perintah in-flight yang kalah lomba generasi) adalah keadaan
// sistem, bukan intervensi manual — generasi baru harus bisa
// merekonsiliasi dari keadaan itu. Best-effort: bila baca gagal,
// kembali ke dua kolom baris ini (fail-closed, arah aman).
function paylist_mikrotik_prov_known_priors(mysqli $db, array $prov) {
    $known = [];
    foreach ([(string)($prov['last_known_profile'] ?? ''), (string)($prov['expected_prior_profile'] ?? '')] as $p) if ($p !== '') $known[$p] = true;
    foreach (A35_ADMIN_PROFILES as $ap) $known[$ap] = true;
    try {
        $idPel = (int)$prov['id_pelanggan'];
        $gen = (int)$prov['generation'];
        $q = $db->prepare("SELECT live_profile, desired_profile, status FROM paylist_mikrotik_provisioning WHERE id_pelanggan = ? AND generation < ? ORDER BY generation ASC");
        $q->bind_param('ii', $idPel, $gen);
        $q->execute();
        $rows = $q->get_result()->fetch_all(MYSQLI_ASSOC);
        $q->close();
        foreach ($rows as $r) {
            $lp = (string)($r['live_profile'] ?? '');
            if ($lp !== '') $known[$lp] = true;
            if ((string)($r['status'] ?? '') === 'active') {
                $dp = (string)($r['desired_profile'] ?? '');
                if ($dp !== '') $known[$dp] = true;
            }
        }
    } catch (Throwable $e) {
        error_log('[A35-KNOWN-PRIOR] baca generasi sebelumnya gagal (prov=' . (int)($prov['id'] ?? 0) . '): ' . $e->getMessage());
    }
    return $known;
}

// Revalidasi generasi segar dari DB (baca ulang, bukan snapshot awal
// eksekusi). Kembalikan ['ok'=>true,'max_gen'=>N] atau
// ['ok'=>false,'alasan'=>'superseded'|'router'|'baca-gagal', ...].
// 'router' = generasi terbaru pindah router (migrasi) — perintah lama
// tidak boleh menyentuh router lama.
function paylist_mikrotik_prov_revalidate(mysqli $db, array $prov) {
    try {
        $idPel = (int)$prov['id_pelanggan'];
        $q = $db->prepare("SELECT id, generation, router, desired_profile FROM paylist_mikrotik_provisioning WHERE id_pelanggan = ? ORDER BY generation DESC LIMIT 1");
        $q->bind_param('i', $idPel);
        $q->execute();
        $latest = $q->get_result()->fetch_assoc();
        $q->close();
        if (!$latest) return ['ok' => true, 'max_gen' => (int)$prov['generation']];
        $maxGen = (int)$latest['generation'];
        if ((int)$prov['generation'] < $maxGen) {
            return ['ok' => false, 'alasan' => 'superseded', 'max_gen' => $maxGen,
                    'router_terbaru' => (string)$latest['router'], 'desired_terbaru' => (string)$latest['desired_profile']];
        }
        if ((string)$latest['router'] !== (string)$prov['router']) {
            return ['ok' => false, 'alasan' => 'router', 'max_gen' => $maxGen,
                    'router_terbaru' => (string)$latest['router'], 'desired_terbaru' => (string)$latest['desired_profile']];
        }
        return ['ok' => true, 'max_gen' => $maxGen];
    } catch (Throwable $e) {
        return ['ok' => false, 'alasan' => 'baca-gagal', 'galat' => $e->getMessage()];
    }
}

// Update provisioning difence klaim-token (A35-5): tulis DITOLAK bila
// klaim outbox sudah tidak dipegang (direap/difinalisasi pihak lain).
// Tanpa konteks klaim (pemanggil langsung di luar flush — tidak ada di
// jalur produksi), tulis lama tetap jalan tetapi dicatat.
function paylist_mikrotik_prov_update_claim(mysqli $db, $provId, array $fields, $outboxId = 0, $claimToken = null) {
    if ((int)$outboxId > 0 || $claimToken !== null) {
        if (!paylist_mikrotik_prov_claim_held($db, (int)$outboxId, $claimToken)) {
            error_log('[A35-STALE-WRITE-DITOLAK] prov=' . $provId . ' outbox=' . (int)$outboxId . ' klaim sudah tidak dipegang (direap/difinalisasi pihak lain); tulis provisioning ditolak');
            return false;
        }
    } else {
        error_log('[A35-UNFENCED-PROV-UPDATE] prov=' . $provId . ' tulis tanpa konteks klaim (pemanggil langsung, bukan flush)');
    }
    return paylist_mikrotik_prov_update($db, $provId, $fields);
}

// Tandai provisioning 'active' secara atomik (A35-3): klaim harus
// masih dipegang + generasi harus masih maksimum + status masih
// 'pending' (CAS). Kembalikan ['hasil'=>'active'] atau
// ['hasil'=>'superseded'|'stale-claim'|'conflict'|'hilang'|'baca-gagal'].
// 'superseded' sudah menandai prov superseded (bukan active) —
// rekonsiliasi live diserahkan ke generasi terbaru.
function paylist_mikrotik_prov_mark_active_claimed(mysqli $db, $provId, $idPelanggan, $desired, $outboxId, $claimToken) {
    if (!paylist_mikrotik_prov_claim_held($db, (int)$outboxId, $claimToken)) return ['hasil' => 'stale-claim'];
    $prov = paylist_mikrotik_prov_get($db, (int)$provId);
    if ($prov === null) return ['hasil' => 'hilang'];
    $rev = paylist_mikrotik_prov_revalidate($db, $prov);
    if (!$rev['ok']) {
        if (($rev['alasan'] ?? '') === 'baca-gagal') return ['hasil' => 'baca-gagal', 'galat' => $rev['galat'] ?? ''];
        paylist_mikrotik_prov_update_claim($db, (int)$provId, ['status' => 'superseded', 'last_error' => 'generasi kedaluwarsa: gen ' . $prov['generation'] . ' < gen ' . $rev['max_gen'] . ((string)($rev['router_terbaru'] ?? '') !== '' && (string)($rev['router_terbaru'] ?? '') !== (string)$prov['router'] ? '; router terbaru: ' . ($rev['router_terbaru'] ?? '?') : '')], $outboxId, $claimToken);
        return ['hasil' => 'superseded', 'alasan' => $rev['alasan'], 'max_gen' => $rev['max_gen'], 'router_terbaru' => $rev['router_terbaru'] ?? null, 'desired_terbaru' => $rev['desired_terbaru'] ?? null];
    }
    try {
        $u = $db->prepare("UPDATE paylist_mikrotik_provisioning SET status = 'active', live_profile = ?, last_known_profile = ?, verified_at = NOW(), attempts = attempts + 1 WHERE id = ? AND status = 'pending' AND generation = ?");
        $maxGen = (int)$rev['max_gen'];
        $u->bind_param('ssii', $desired, $desired, $provId, $maxGen);
        $u->execute();
        $n = $u->affected_rows;
        $u->close();
        if ($n === 1) return ['hasil' => 'active'];
        return ['hasil' => 'conflict'];
    } catch (Throwable $e) { return ['hasil' => 'baca-gagal', 'galat' => $e->getMessage()]; }
}

// Tandai provisioning 'failed' difence klaim + CAS status pending
// (A35-1: secret hilang = gagal permanen dengan status operator
// durable, bukan retry 5x yang sia-sia).
function paylist_mikrotik_prov_mark_failed_claimed(mysqli $db, $provId, $errShort, $outboxId, $claimToken) {
    if (!paylist_mikrotik_prov_claim_held($db, (int)$outboxId, $claimToken)) return false;
    try {
        $s = $db->prepare("UPDATE paylist_mikrotik_provisioning SET status = 'failed', last_error = ? WHERE id = ? AND status = 'pending'");
        $s->bind_param('si', $errShort, $provId);
        $s->execute();
        $ok = $s->affected_rows === 1;
        $s->close();
        return $ok;
    } catch (Throwable $e) { error_log('[A35] prov mark-failed-fenced gagal: prov=' . $provId . ' ' . $e->getMessage()); return false; }
}

// Reaper BERSAMA (A35-5) — satu-satunya penulis reap, dipakai flush
// DAN watchdog (dulu masing-masing punya UPDATE mentah sendiri).
// Lease: hanya klaim 'sending' yang claimed_at-nya lebih tua dari
// $leaseSeconds. Lock: baris mikrotik hanya direap bila GET_LOCK
// pelanggan BEBAS — pekerja yang masih hidup memegang kunci itu selama
// klaim+eksekusi+finalisasi (crash membebaskan kunci saat koneksi
// putus). Reap sendiri CAS token: baris yang sudah diklaim ulang
// pihak lain tidak tersentuh. Kembalikan
// ['reaped'=>n, 'skipped_alive'=>n, 'stale'=>n].
function paylist_effect_reap_stale(mysqli $db, $leaseSeconds = 120) {
    $leaseSeconds = max(30, (int)$leaseSeconds);
    $out = ['reaped' => 0, 'skipped_alive' => 0, 'stale' => 0];
    $res = $db->query("SELECT id, kind, payload, claim_token FROM paylist_effect_outbox WHERE status = 'sending' AND claimed_at < (NOW() - INTERVAL $leaseSeconds SECOND)");
    if (!$res) return $out;
    $rows = $res->fetch_all(MYSQLI_ASSOC);
    $out['stale'] = count($rows);
    foreach ($rows as $row) {
        $oid = (int)$row['id'];
        $token = (string)($row['claim_token'] ?? '');
        if ((string)$row['kind'] === 'mikrotik') {
            $pl = json_decode((string)$row['payload'], true);
            if (!is_array($pl)) $pl = [];
            $idPel = (int)($pl['id_pelanggan'] ?? 0);
            if ($idPel <= 0 && !empty($pl['provisioning_id'])) {
                $pv = paylist_mikrotik_prov_get($db, (int)$pl['provisioning_id']);
                if ($pv) $idPel = (int)$pv['id_pelanggan'];
            }
            $lnP = ($idPel > 0) ? paylist_a34_lock_name_pelanggan($idPel) : 'a34mt-wg-u-' . substr(md5((string)($pl['id_pelanggan'] ?? '')), 0, 16);
            if (paylist_a34_get_lock($db, $lnP)) {
                // Kunci bebas = tidak ada pekerja hidup yang memegangnya.
                paylist_a34_release_lock($db, $lnP);
            } else {
                $out['skipped_alive']++;
                error_log('[A35-REAP-SKIP] outbox=' . $oid . ' lease kedaluwarsa tetapi kunci pelanggan masih dipegang pekerja hidup; tidak direap');
                continue;
            }
        }
        if ($token === '') {
            $u = $db->prepare("UPDATE paylist_effect_outbox SET status = 'pending', claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token IS NULL");
            $u->bind_param('i', $oid);
        } else {
            $u = $db->prepare("UPDATE paylist_effect_outbox SET status = 'pending', claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
            $u->bind_param('is', $oid, $token);
        }
        $u->execute();
        if ($u->affected_rows === 1) {
            $out['reaped']++;
            error_log('[A35-REAP] outbox=' . $oid . ' kind=' . $row['kind'] . ' klaim basi direap ke pending');
        }
        $u->close();
    }
    return $out;
}
// ================= Akhir Audit35 =================

function paylist_effect_claim(mysqli $db, $outboxId) {
    $token = bin2hex(random_bytes(16));
    $claim = $db->prepare("UPDATE paylist_effect_outbox SET status = 'sending', claimed_at = NOW(), claim_token = ?, attempts = attempts + 1 WHERE id = ? AND status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW())");
    $claim->bind_param('si', $token, $outboxId);
    $claim->execute();
    $ok = $claim->affected_rows === 1;
    $claim->close();
    if (!$ok) return null;
    $sel = $db->prepare("SELECT attempts FROM paylist_effect_outbox WHERE id = ?");
    $sel->bind_param('i', $outboxId);
    $sel->execute();
    $att = $sel->get_result()->fetch_assoc();
    $sel->close();
    return [$token, $att ? (int)$att['attempts'] : 0];
}

// Audit31: dedupe_key deterministik TERLINGKUP tenant/billing + event:
// 'wg:effect-<log_id>-wa', dikirim sebagai field body + header
// X-Idempotency-Key. Gateway wawarga TIDAK punya API idempotensi
// (terverifikasi), jadi kunci ini hanya best-effort di sisi pengirim;
// perlindungan lokal adalah cek EVENT-scoped pada outbox sendiri
// (log_id, kind): baris yang sudah PERNAH terkirim (message_id
// tercatat) menahan kirim ulang — status SENGAJA tidak difilter karena
// re-drive/reaper mengembalikan status ke 'pending' sementara message_id
// tetap tercatat (dengan filter status='sent', cek ini tidak pernah kena
// — temuan uji H1c putaran pertama). Cek (target, message) pada report
// TIDAK dipakai lagi: dua event berbeda dengan nomor+teks sama (teks
// struk tidak memuat idtrx) WAJIB terkirim dua-duanya. Crash sesudah
// gateway sukses tetapi sebelum finalisasi TETAP bisa kirim ganda
// (at-least-once) karena message_id baru tercatat saat finalisasi.
// Audit31-fix-wa-basi: templat struk WA pembayaran. Teks SAMA PERSIS
// dengan yang dulu dibangun paylist_apply.php; hanya nilai masa yang
// kini diisi pada saat kirim, bukan pada saat apply.
function paylist_wa_receipt_message($idPelanggan, $namaPelanggan, $layanan, $masaAktif) {
    return "*Pelanggan Yth*,\n\nPembayaran tagihanmu sudah kami terima, berikut detail layanan kamu saat ini:\r\n\r\n*ID Pelanggan: $idPelanggan*\r\n*Nama Pelanggan: $namaPelanggan*\r\n*Layanan: $layanan*\r\n*Masa Aktif: $masaAktif hari*\r\n\r\nTerimakasih atas kepercayaannya untuk tetap menggunakan layanan internet kami.\r\n\r\nSalam.\r\n\r\n_Pesan ini otomatis dikirimkan melalui sistem, tidak perlu dibalas._";
}

// Audit31-fix-wa-basi: render segar struk WA pada saat kirim.
// Membaca ulang masa_aktif pelanggan DARI DB (bukan dari payload
// apply) sehingga pesan yang benar-benar terkirim selalu memakai
// masa terkini — termasuk bila apply lain mendarat sesudah apply
// yang mengantrikan baris ini. Gagal render = jangan kirim
// (requeue dengan backoff), bukan kirim dengan masa basi.
// Kembalikan [pesan|null, galat|null].
function paylist_wa_render_receipt(mysqli $db, array $payload) {
    if (($payload['template'] ?? '') !== 'receipt') return [null, 'bukan payload struk receipt'];
    $idPelanggan = (string)($payload['id_pelanggan'] ?? '');
    if ($idPelanggan === '') return [null, 'payload struk WA tanpa id_pelanggan'];
    $stmt = $db->prepare("SELECT masa_aktif FROM pelanggan WHERE id_pelanggan = ?");
    $stmt->bind_param('s', $idPelanggan);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return [null, 'pelanggan struk WA tidak ditemukan: ' . $idPelanggan];
    return [paylist_wa_receipt_message($idPelanggan, (string)($payload['nama_pelanggan'] ?? ''), (string)($payload['layanan'] ?? ''), (int)$row['masa_aktif']), null];
}

function paylist_effect_execute_wa(array $payload, $logId = null, $db = null, $sourceKanonis = null) {
    $phone = (string)($payload['phone'] ?? '');
    $message = (string)($payload['message'] ?? '');
    if ($phone === '' || $message === '') return [false, null, 'payload wa tidak lengkap'];
    // Audit41: source kanonis dari kolom baris outbox (worker),
    // BUKAN payload. Payload menyebut source berbeda = tolak
    // terminal; tanpa source kanonis eksplisit = fail-closed
    // (dedupe namespace tidak boleh ditebak dari payload).
    if ($sourceKanonis === null || !in_array($sourceKanonis, ['qris', 'manual'], true)) {
        return [false, null, 'TERMINAL-SOURCE-MISMATCH: source kanonis outbox tidak diberikan/tidak dikenal — kirim WA ditolak'];
    }
    if (isset($payload['source']) && (string)$payload['source'] !== (string)$sourceKanonis) {
        return [false, null, 'TERMINAL-SOURCE-MISMATCH: payload source=' . (string)$payload['source'] . ' != source kanonis=' . (string)$sourceKanonis . ' — kirim WA ditolak'];
    }
    $srcWa = $sourceKanonis;
    $dedupeKey = ($logId !== null && (int)$logId > 0)
        ? ($srcWa === 'manual' ? 'wg:effect-manual-' . (int)$logId . '-wa' : 'wg:effect-' . (int)$logId . '-wa')
        : null;
    if ($db instanceof mysqli && $dedupeKey !== null) {
        $logIdInt = (int)$logId;
        $chk = $db->prepare("SELECT message_id FROM paylist_effect_outbox WHERE source = ? AND log_id = ? AND kind = 'wa' AND message_id IS NOT NULL AND message_id <> '' LIMIT 1");
        $chk->bind_param('si', $srcWa, $logIdInt);
        $chk->execute();
        $hit = $chk->get_result()->fetch_assoc();
        $chk->close();
        if ($hit && !empty($hit['message_id'])) return [true, (string)$hit['message_id'], null];
    }
    try {
        $curl = curl_init();
        $waBody = array('phone' => $phone, 'message' => $message);
        $waHeaders = array('Content-Type: application/json');
        if ($dedupeKey !== null) {
            $waBody['dedupe_key'] = $dedupeKey;
            $waHeaders[] = 'X-Idempotency-Key: ' . $dedupeKey;
        }
        // Audit41 P1: gateway WA WAJIB dikonfigurasi eksplisit lewat
        // environment operator (PAYLIST_WA_GATEWAY_URL). Env hilang/
        // invalid = FAIL-CLOSED ke stub terisolasi (tidak ada kirim
        // live sama sekali; baris requeue dengan backoff sampai
        // operator memasang URL yang benar — staging: URL stub
        // lokal; produksi nanti: URL gateway resmi dipasang
        // eksplisit di environment worker, bukan fallback kode).
        $waUrl = getenv('PAYLIST_WA_GATEWAY_URL');
        $waParts = is_string($waUrl) ? parse_url($waUrl) : false;
        if (!is_string($waUrl) || $waParts === false
            || !in_array(strtolower((string)($waParts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($waParts['host'])) {
            return [false, null, 'gateway WA tidak dikonfigurasi eksplisit (PAYLIST_WA_GATEWAY_URL hilang/invalid) — fail-closed stub terisolasi, tidak ada kirim live'];
        }
        // Audit49: loopback saja bukan identitas. URL loopback wajib
        // PERSIS stub tetap staging dan listener wajib membuktikan
        // penanda identitas lewat GET /identity tepat sebelum POST;
        // listener lokal yang salah / stub hilang = payload TIDAK
        // dikirim (hanya probe identitas tanpa data WA), baris
        // requeue fail-closed. URL non-loopback (gateway resmi
        // produksi nanti, dipasang eksplisit operator) tidak diubah
        // jalur ini; di staging run-lib hanya mewariskan URL tetap.
        if (strtolower((string)$waParts['host']) === '127.0.0.1') {
            if ($waUrl !== 'http://127.0.0.1:18099/send') {
                return [false, null, 'URL WA loopback bukan stub tetap staging http://127.0.0.1:18099/send — ditolak, tanpa kirim'];
            }
            $idc = curl_init('http://127.0.0.1:18099/identity');
            curl_setopt_array($idc, [CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3]);
            $idBody = curl_exec($idc);
            if (!is_string($idBody) || trim($idBody) !== 'PAYLIST-WA-STUB-IDENTITY-v1') {
                return [false, null, 'identitas stub WA tidak terbukti di 127.0.0.1:18099/identity (listener salah/hilang) — payload tidak dikirim, fail-closed'];
            }
        }
        curl_setopt_array($curl, array(
            CURLOPT_URL => $waUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => $waHeaders,
            CURLOPT_POSTFIELDS => json_encode($waBody),
        ));
        $response = curl_exec($curl);
        $curlErr = curl_error($curl);
        $httpCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $res = json_decode((string)$response, true);
        if ($res && isset($res['code']) && $res['code'] === 'SUCCESS' && !empty($res['results']['message_id'])) {
            return [true, (string)$res['results']['message_id'], null];
        }
        if (is_array($res) && !empty($res['message'])) $err = (string)$res['message'];
        elseif ($curlErr !== '') $err = 'curl: ' . $curlErr;
        elseif ($httpCode > 0) $err = 'HTTP ' . $httpCode . ' dari gateway';
        else $err = 'gateway tidak memberi respons yang bisa dibaca';
        return [false, null, $err];
    } catch (Throwable $e) {
        return [false, null, $e->getMessage()];
    }
}

function paylist_effect_execute_mikrotik(mysqli $db, array $payload, $outboxId = 0, $claimToken = null) {
    $idPelanggan = (string)($payload['id_pelanggan'] ?? '');
    $namaPelanggan = (string)($payload['nama_pelanggan'] ?? '');
    $layanan = (string)($payload['layanan'] ?? '');
    $routerName = (string)($payload['router'] ?? '');
    $provId = (int)($payload['provisioning_id'] ?? 0);
    // A35-1: username kosong/tidak valid = cacat payload permanen.
    // JANGAN sukses diam-diam (deV2: empty username dianggap sukses).
    if ($idPelanggan === '' || $idPelanggan === '0' || $layanan === '' || $routerName === '') return [false, null, 'TERMINAL-USERNAME-KOSONG: payload mikrotik tidak lengkap (username/layanan/router kosong)'];
    $prov = null;
    if ($provId > 0) {
        $prov = paylist_mikrotik_prov_get($db, $provId);
        if ($prov === null) {
            // A35-1: provisioning yang DIHARAPKAN ada tetapi hilang =
            // fail-closed TERMINAL, bukan fallback legacy tanpa fence.
            // Status operator durable = outbox 'cancelled' + last_error
            // (finalize) + baris log [A35-PROV-MISSING] + hitungan
            // cancelled di watchdog.
            error_log('[A35-PROV-MISSING] provisioning ' . $provId . ' tidak ditemukan; eksekusi mikrotik ditolak (bukan legacy)');
            return [false, null, 'TERMINAL-PROV-MISSING: provisioning ' . $provId . ' tidak ditemukan'];
        }
    } elseif ($provId === 0) {
        // A35-1: baris pra-A34 tanpa provisioning_id = LEGACY eksplisit
        // (terklasifikasi di log). Boleh jalan tanpa fencing generasi/
        // override TETAPI tetap wajib verifikasi read-back sebelum
        // klaim sukses — tanpa sent tanpa efek terverifikasi.
        error_log('[A35-LEGACY] outbox=' . (int)$outboxId . ' tanpa provisioning_id; eksekusi legacy terklasifikasi (tanpa fencing)');
    }
    // Penulis provisioning di jalur ini SELALU difence klaim-token.
    $up = function (array $fields) use ($db, $provId, $outboxId, $claimToken) {
        return paylist_mikrotik_prov_update_claim($db, $provId, $fields, $outboxId, $claimToken);
    };
    try {
        $stmt = $db->prepare("SELECT host, user, password FROM router WHERE router = ?");
        $stmt->bind_param('s', $routerName);
        $stmt->execute();
        $rtr = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$rtr) return [false, null, 'router tidak ditemukan: ' . $routerName];
        require_once(__DIR__ . '/../payment/routeros_api.class.php');
        $API = new RouterosAPI();
        // Retry milik outbox, bukan loop kelas (akar B4).
        $API->attempts = 1;
        $API->delay = 0;
        $API->timeout = 3;
        // Audit31: deadline total 10 detik (monotonik, hrtime)
        // untuk seluruh percakapan RouterOS (connect + semua read/write).
        $API->setDeadlineSeconds(10);
        if (!$API->connect($rtr['host'], $rtr['user'], $rtr['password'])) {
            if ($prov !== null) $up(['attempts' => (int)$prov['attempts'] + 1, 'last_error' => 'mikrotik connect gagal']);
            return [false, null, 'mikrotik connect gagal'];
        }
        // A35-3: fencing generasi SEBELUM I/O router (cek awal; tetap
        // ada karena murah, tetapi BUKAN satu-satunya penahan — lihat
        // revalidasi pra-set dan pra-active di bawah).
        if ($prov !== null) {
            $rev0 = paylist_mikrotik_prov_revalidate($db, $prov);
            if (!$rev0['ok']) {
                if (($rev0['alasan'] ?? '') === 'baca-gagal') { $API->disconnect(); return [false, null, 'revalidasi generasi gagal: ' . ($rev0['galat'] ?? '')]; }
                $up(['status' => 'superseded', 'last_error' => 'generasi kedaluwarsa: gen ' . $prov['generation'] . ' < gen ' . $rev0['max_gen'] . ((string)($rev0['router_terbaru'] ?? '') !== '' && (string)($rev0['router_terbaru'] ?? '') !== (string)$prov['router'] ? '; router terbaru: ' . ($rev0['router_terbaru'] ?? '?') : '')]);
                $API->disconnect();
                error_log('[A34-SUPERSEDED] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' gen=' . $prov['generation'] . ' < max=' . $rev0['max_gen'] . '; tidak diterapkan');
                return [false, null, 'TERMINAL-CANCEL: generasi kedaluwarsa (gen ' . $prov['generation'] . ' < gen ' . $rev0['max_gen'] . ')'];
            }
        }
        // A30-OUTBOX butir 3: profil harus ada di router sebelum set.
        $API->write('/ppp/profile/print', false);
        $API->write('?name=' . $layanan);
        $profiles = $API->read();
        if (count($profiles) === 0) {
            $API->disconnect();
            if ($prov !== null) $up(['attempts' => (int)$prov['attempts'] + 1, 'last_error' => 'profil mikrotik tidak ditemukan: ' . $layanan]);
            return [false, null, 'profil mikrotik tidak ditemukan: ' . $layanan];
        }
        $API->write('/ppp/secret/print', false);
        $API->write('?name=' . $idPelanggan);
        $secrets = $API->read();
        if (count($secrets) === 0) {
            $API->disconnect();
            if ($prov !== null) {
                // A35-1: secret yang DIHARAPKAN ada tetapi hilang =
                // gagal permanen + status operator durable (prov
                // 'failed' + outbox 'cancelled'), bukan sukses dan
                // bukan retry 5x yang sia-sia.
                paylist_mikrotik_prov_mark_failed_claimed($db, $provId, 'secret ppp tidak ditemukan: ' . $idPelanggan, $outboxId, $claimToken);
                error_log('[A35-SECRET-MISSING] prov=' . $provId . ' pelanggan=' . $idPelanggan . ' secret ppp tidak ada di router ' . $routerName);
            }
            return [false, null, 'TERMINAL-SECRET-MISSING: secret ppp tidak ditemukan: ' . $idPelanggan];
        }
        $liveProfile = (string)($secrets[0]['profile'] ?? '');
        if ($prov !== null) {
            // Konvergensi: live sudah == desired — tidak ada set,
            // langsung catat terverifikasi (idempoten). Klaim active
            // tetap lewat revalidasi + CAS (A35-3).
            if ($liveProfile === $layanan) {
                $ma = paylist_mikrotik_prov_mark_active_claimed($db, $provId, (int)$prov['id_pelanggan'], $layanan, $outboxId, $claimToken);
                $API->disconnect();
                if ($ma['hasil'] === 'active') return [true, null, null];
                if ($ma['hasil'] === 'superseded') { $up(['live_profile' => $layanan]); return [false, null, 'TERMINAL-CANCEL: generasi kedaluwarsa (gen ' . $prov['generation'] . ' < gen ' . ($ma['max_gen'] ?? '?') . ')']; }
                return [false, null, 'konflik status provisioning saat verifikasi konvergensi (' . $ma['hasil'] . ')'];
            }
            $up(['live_profile' => $liveProfile]);
            if ((int)$prov['force_next'] === 1) {
                $up(['force_next' => 0, 'operator_note' => 'override diakui operator (force requeue)']);
            } else {
                // A35-2: live bukan desired dan bukan prior yang dikenal
                // sistem -> override manual TAK DIKENAL: JANGAN timpa.
                // Himpunan dikenal dihitung segar (helper): last_known,
                // expected_prior, 'ISOLIR', plus live yang pernah
                // diamati worker pada generasi sebelumnya dan desired
                // generasi active sebelumnya (set lama yang mendarat
                // adalah keadaan sistem, bukan intervensi manual).
                // Event pertama TANPA baseline ikut ditolak — operator
                // mengakui eksplisit lewat requeue --force.
                $known = paylist_mikrotik_prov_known_priors($db, $prov);
                if (!isset($known[$liveProfile])) {
                    $priorTxt = '';
                    foreach ([(string)($prov['last_known_profile'] ?? ''), (string)($prov['expected_prior_profile'] ?? '')] as $p) if ($p !== '') { $priorTxt = $p; break; }
                    $up(['status' => 'overridden', 'last_error' => 'override manual tak dikenal: live="' . $liveProfile . '"', 'operator_note' => 'Tinjau manual di router sebelum requeue --force']);
                    $API->disconnect();
                    error_log('[A34-OVERRIDE] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' live="' . $liveProfile . '" desired="' . $layanan . '" prior="' . ($priorTxt !== '' ? $priorTxt : 'tidak diketahui') . '"; tidak ditimpa');
                    return [false, null, 'TERMINAL-OVERRIDE: override manual tak dikenal (live="' . $liveProfile . '")'];
                }
            }
        }
        // A35-3: revalidasi generasi TEPAT SEBELUM set — settlement/
        // reversal/migrasi router yang mendarat selama perintah lama
        // in-flight (sesudah cek awal, sebelum set) membatalkan
        // perintah ini SEBELUM satu set pun terkirim.
        if ($prov !== null) {
            $rev1 = paylist_mikrotik_prov_revalidate($db, $prov);
            if (!$rev1['ok']) {
                if (($rev1['alasan'] ?? '') === 'baca-gagal') { $API->disconnect(); return [false, null, 'revalidasi generasi gagal sebelum set: ' . ($rev1['galat'] ?? '')]; }
                $up(['status' => 'superseded', 'last_error' => 'generasi kedaluwarsa sebelum set: gen ' . $prov['generation'] . ' < gen ' . $rev1['max_gen'] . ((string)($rev1['router_terbaru'] ?? '') !== '' && (string)($rev1['router_terbaru'] ?? '') !== (string)$prov['router'] ? '; router terbaru: ' . ($rev1['router_terbaru'] ?? '?') : '')]);
                $API->disconnect();
                error_log('[A35-SUPERSEDED-PRESET] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' gen=' . $prov['generation'] . ' < max=' . $rev1['max_gen'] . '; tidak diterapkan (set dibatalkan sebelum dikirim)');
                return [false, null, 'TERMINAL-CANCEL: generasi kedaluwarsa sebelum set (gen ' . $prov['generation'] . ' < gen ' . $rev1['max_gen'] . ')'];
            }
        }
        $sid = $secrets[0]['.id'];
        $API->write('/ppp/secret/set', false);
        $API->write('=.id=' . $sid, false);
        $API->write('=comment=' . $namaPelanggan);
        $API->read();
        $API->write('/ppp/secret/set', false);
        $API->write('=.id=' . $sid, false);
        $API->write('=profile=' . $layanan);
        $API->read();
        // A30-OUTBOX butir 3: verifikasi read-back — profil yang
        // terbaca sesudah set harus sama dengan layanan; bila bukan,
        // gagal (WA untuk log ini tidak boleh mendahului profil yang
        // benar karena flush memproses mikrotik sebelum wa).
        $API->write('/ppp/secret/print', false);
        $API->write('?name=' . $idPelanggan);
        $again = $API->read();
        if (count($again) === 0 || (string)($again[0]['profile'] ?? '') !== $layanan) {
            $API->disconnect();
            if ($prov !== null) $up(['attempts' => (int)$prov['attempts'] + 1, 'last_error' => 'verifikasi profil mikrotik gagal: terbaca bukan layanan']);
            return [false, null, 'verifikasi profil mikrotik gagal: terbaca bukan layanan'];
        }
        if ($prov !== null) {
            // A35-3: revalidasi + CAS TEPAT SEBELUM klaim active — set
            // yang sudah mendarat TIDAK BOLEH jadi klaim active basi.
            // Bila generasi lebih baru sudah ada: prov ini 'superseded'
            // (bukan active), outbox 'cancelled'; live dibiarkan untuk
            // direkonsiliasi worker generasi terbaru (desired-nya yang
            // berlaku), bukan ditimpa balik ke desired lama.
            $ma = paylist_mikrotik_prov_mark_active_claimed($db, $provId, (int)$prov['id_pelanggan'], $layanan, $outboxId, $claimToken);
            if ($ma['hasil'] === 'superseded') {
                // Set SUDAH mendarat + terverifikasi read-back: catat
                // live terverifikasi agar generasi baru mengenalinya
                // sebagai keadaan sistem (bukan override manual).
                $up(['live_profile' => $layanan]);
                $API->disconnect();
                error_log('[A35-RECONCILE] prov=' . $provId . ' set lama sudah mendarat tetapi generasi ' . ($ma['max_gen'] ?? '?') . ' lebih baru; klaim active DITOLAK, live dibiarkan untuk rekonsiliasi generasi terbaru (desired="' . ($ma['desired_terbaru'] ?? '?') . '")');
                return [false, null, 'TERMINAL-CANCEL: generasi kedaluwarsa sesudah set (gen ' . $prov['generation'] . ' < gen ' . ($ma['max_gen'] ?? '?') . ')'];
            }
            if ($ma['hasil'] !== 'active') {
                $API->disconnect();
                return [false, null, 'konflik status provisioning sesudah set (' . $ma['hasil'] . ')'];
            }
        }
        $active = $API->comm('/ppp/active/print', array('?name' => $idPelanggan));
        if (!empty($active)) {
            foreach ($active as $a) {
                $API->comm('/ppp/active/remove', array('numbers' => $a['.id']));
            }
        }
        $API->disconnect();
        return [true, null, null];
    } catch (Throwable $e) {
        return [false, null, $e->getMessage()];
    }
}

// Audit31 lajur 3 (failed-alert, 11 Des 2026) — pencatatan INTERNAL
// saja untuk baris outbox yang mencapai failed (maks 5 percobaan).
// Satu baris per outbox_id di paylist_effect_failed_log (UNIQUE
// outbox_id) + satu baris error_log '[A31-FAILED-ALERT]' yang masuk
// log worker cron. TIDAK mengirim WA/email dan TIDAK mengantrikan
// alert strategis apa pun. Kegagalan pencatatan tidak boleh
// menggagalkan finalisasi (ditangkap, hanya error_log).
function paylist_effect_record_failed(mysqli $db, int $outboxId, string $kind, int $attempts, string $errShort, int $logId = 0): void {
    if ($logId <= 0) {
        try {
            $q = $db->prepare("SELECT log_id FROM paylist_effect_outbox WHERE id = ? LIMIT 1");
            $q->bind_param('i', $outboxId);
            $q->execute();
            $r = $q->get_result()->fetch_assoc();
            $q->close();
            if ($r) $logId = (int)$r['log_id'];
        } catch (Throwable $e) { /* log_id tetap 0; pencatatan jalan terus */ }
    }
    try {
        $ins = $db->prepare("INSERT IGNORE INTO paylist_effect_failed_log (outbox_id, log_id, kind, attempts, last_error, failed_at) VALUES (?, ?, ?, ?, ?, NOW())");
        $ins->bind_param('iisis', $outboxId, $logId, $kind, $attempts, $errShort);
        $ins->execute();
        $ins->close();
    } catch (Throwable $e) {
        error_log('paylist effect failed-log gagal: outbox_id=' . $outboxId . ' ' . $e->getMessage());
    }
    error_log('[A31-FAILED-ALERT] outbox_id=' . $outboxId . ' log_id=' . $logId . ' kind=' . $kind . ' attempts=' . $attempts . ' last_error=' . $errShort);
}

function paylist_effect_finalize(mysqli $db, $outboxId, $token, $attempts, $kind, array $payload, $ok, $messageId, $err) {
    // Fencing: hanya pemilik token yang boleh memfinalkan; pengirim
    // basi sesudah reaper gagal di sini dan tidak menulis apa pun.
    if ($ok) {
        $upd = $db->prepare("UPDATE paylist_effect_outbox SET status = 'sent', message_id = ?, sent_at = NOW(), last_error = NULL, next_attempt_at = NULL, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
        $upd->bind_param('sis', $messageId, $outboxId, $token);
        $upd->execute();
        $done = $upd->affected_rows === 1;
        $upd->close();
        if (!$done) return false;
        if ($kind === 'wa') {
            // A30-OUTBOX butir 1: jangan tulis baris report duplikat bila
            // kirim ini berhasil lewat cek-lokal (message_id sama sudah
            // tercatat sent) — report tetap satu baris per pesan terkirim.
            $phone = (string)($payload['phone'] ?? '');
            $message = (string)($payload['message'] ?? '');
            // Audit31-fix-wa-basi: kunci cek-duplikat report adalah
            // (message_id, target) saja. message_id gateway unik per
            // kirim; teks pesan tidak lagi dipakai karena render segar
            // bisa mengubah masa antara kirim pertama dan re-drive
            // baris yang sama — dengan kunci lama, re-drive menulis
            // baris report kedua yang palsu.
            $chk = $db->prepare("SELECT id FROM report WHERE message_id = ? AND target = ? AND status = 'sent' LIMIT 1");
            $chk->bind_param('ss', $messageId, $phone);
            $chk->execute();
            $sudah = $chk->get_result()->fetch_assoc();
            $chk->close();
            if (!$sudah) {
                $rep = $db->prepare("INSERT INTO report (message_id, target, message, status, timestamp) VALUES (?, ?, ?, 'sent', NOW())");
                $rep->bind_param('sss', $messageId, $phone, $message);
                try { $rep->execute(); } catch (Throwable $e) { error_log('effect report gagal: ' . $e->getMessage()); }
                $rep->close();
            }
        }
        return true;
    }
    $errShort = mb_substr(preg_replace('/\s+/', ' ', trim((string)$err)), 0, 255);
    // A34-MT/A35-1: TERMINAL-* = batalkan, bukan requeue: status
    // 'cancelled'. (OVERRIDE: provisioning sudah 'overridden' oleh
    // executor; SUPERSEDED: sudah 'superseded'; PROV-MISSING /
    // SECRET-MISSING / USERNAME-KOSONG: tidak ada provisioning yang
    // bisa ditandai — status operator durable adalah baris outbox
    // 'cancelled' + last_error ini.) Tanpa failed-log.
    if (strpos((string)$err, 'TERMINAL-') === 0) {
        $upd = $db->prepare("UPDATE paylist_effect_outbox SET status = 'cancelled', last_error = ?, next_attempt_at = NULL, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
        $upd->bind_param('sis', $errShort, $outboxId, $token);
        $upd->execute();
        $done = $upd->affected_rows === 1;
        $upd->close();
        return $done;
    }
    if ($attempts >= 5) {
        $upd = $db->prepare("UPDATE paylist_effect_outbox SET status = 'failed', last_error = ?, next_attempt_at = NULL, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
        $upd->bind_param('sis', $errShort, $outboxId, $token);
        $upd->execute();
        $done = $upd->affected_rows === 1;
        $upd->close();
        if ($done) paylist_effect_record_failed($db, $outboxId, (string)$kind, (int)$attempts, $errShort);
        // A34-MT: gagal permanen mikrotik -> provisioning 'failed'
        // (pemulihan operator via requeue). Pembayaran tetap PAID:
        // fungsi ini tidak menyentuh payment/pelanggan/pemasukan.
        if ($done && (string)$kind === 'mikrotik' && !empty($payload['provisioning_id'])) {
            paylist_mikrotik_prov_mark_failed($db, (int)$payload['provisioning_id'], $errShort);
        }
        if ($done && $kind === 'wa') {
            $statusGagal = mb_substr('FAILED: ' . $errShort, 0, 100); // report.status varchar(100)
            $phone = (string)($payload['phone'] ?? '');
            $message = (string)($payload['message'] ?? '');
            $rep = $db->prepare("INSERT INTO report (message_id, target, message, status, timestamp) VALUES ('', ?, ?, ?, NOW())");
            $rep->bind_param('sss', $phone, $message, $statusGagal);
            try { $rep->execute(); } catch (Throwable $e) { error_log('effect report gagal: ' . $e->getMessage()); }
            $rep->close();
        }
        return $done;
    }
    $delay = paylist_effect_backoff_seconds($attempts);
    $upd = $db->prepare("UPDATE paylist_effect_outbox SET status = 'pending', last_error = ?, next_attempt_at = (NOW() + INTERVAL ? SECOND), claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
    $upd->bind_param('siis', $errShort, $delay, $outboxId, $token);
    $upd->execute();
    $done = $upd->affected_rows === 1;
    $upd->close();
    return $done;
}

function paylist_effect_flush(mysqli $db, $limit = 5) {
    // Audit44 D21: flush efek kedua hanya di job container
    // terkelola host; web/stub/luar boundary ditolak.
    require_once __DIR__ . '/paylist_fence.php';
    pf_effect_gate('paylist_effect_flush');
    $stats = ['reaped' => 0, 'reap_skipped_alive' => 0, 'sent' => 0, 'failed' => 0, 'requeued' => 0, 'skipped' => 0, 'cancelled' => 0, 'by_kind' => ['mikrotik' => 0, 'wa' => 0, 'email' => 0]];
    // A34-MT: anggaran terpisah per kind. int (legacy) = total lama —
    // tiap kind dibatasi total itu; array = anggaran per kind.
    $budgets = ['mikrotik' => 2, 'wa' => 2, 'email' => 1];
    if (is_int($limit)) {
        $totalCap = max(1, min(20, $limit));
        $budgets = ['mikrotik' => $totalCap, 'wa' => $totalCap, 'email' => $totalCap];
    } elseif (is_array($limit)) {
        foreach (['mikrotik', 'wa', 'email'] as $k) {
            if (isset($limit[$k])) $budgets[$k] = max(0, min(20, (int)$limit[$k]));
        }
        $totalCap = array_sum($budgets);
    } else {
        $totalCap = 5;
    }
    $totalCap = max(1, (int)$totalCap);
    $used = ['mikrotik' => 0, 'wa' => 0, 'email' => 0];
    $mtRouterCount = [];
    // A35-5: reaper bersama (dipakai juga watchdog): hanya klaim basi
    // yang lease-nya kedaluwarsa DAN tidak ada pekerja hidup yang
    // memegang kunci pelanggan — tulis provisioning basi dicegah lewat
    // klaim-token (paylist_mikrotik_prov_update_claim).
    $reapA35 = paylist_effect_reap_stale($db, 120);
    $stats['reaped'] = (int)($reapA35['reaped'] ?? 0);
    $stats['reap_skipped_alive'] = (int)($reapA35['skipped_alive'] ?? 0);
    $selLimit = max($totalCap * 3, 15);
    if ($selLimit > 60) $selLimit = 60;
    // A30-OUTBOX butir 3: dalam satu log_id, mikrotik diproses sebelum
    // wa (ORDER BY log_id, prioritas kind, id) — walau apply mengantrikan
    // wa lebih dulu (id wa lebih kecil), eksekusi tetap mikrotik dulu.
    $res = $db->query("SELECT id, source, log_id, kind, payload, attempts FROM paylist_effect_outbox WHERE status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW()) ORDER BY log_id ASC, CASE kind WHEN 'mikrotik' THEN 0 WHEN 'wa' THEN 1 ELSE 2 END, id ASC LIMIT $selLimit");
    if (!$res) return $stats;
    $pending = $res->fetch_all(MYSQLI_ASSOC);
    foreach ($pending as $row) {
        $oid = (int)$row['id'];
        $kind = (string)$row['kind'];
        if (!isset($budgets[$kind]) || $used[$kind] >= $budgets[$kind]) { $stats['skipped']++; continue; }
        $payload = json_decode((string)$row['payload'], true);
        if (!is_array($payload)) $payload = [];
        $routerName = ($kind === 'mikrotik') ? (string)($payload['router'] ?? '') : '';
        // A34-MT: cap 1 mikrotik per router per putaran (anggaran
        // concurrency per router; cap antar proses lewat GET_LOCK).
        if ($kind === 'mikrotik' && $routerName !== '' && ($mtRouterCount[$routerName] ?? 0) >= A34_MT_PER_ROUTER_PER_PASS) { $stats['skipped']++; continue; }
        if ((int)$row['attempts'] >= 5) {
            $fx = $db->prepare("UPDATE paylist_effect_outbox SET status = 'failed', last_error = 'batas percobaan tercapai; klaim terakhir tidak terfinalisasi', next_attempt_at = NULL WHERE id = ? AND status = 'pending'");
            $fx->bind_param('i', $oid);
            $fx->execute();
            $failedNow = $fx->affected_rows === 1;
            $fx->close();
            if ($failedNow) {
                $stats['failed']++;
                paylist_effect_record_failed($db, $oid, (string)$row['kind'], (int)$row['attempts'], 'batas percobaan tercapai; klaim terakhir tidak terfinalisasi', (int)$row['log_id']);
                if ($kind === 'mikrotik' && !empty($payload['provisioning_id'])) {
                    paylist_mikrotik_prov_mark_failed($db, (int)$payload['provisioning_id'], 'batas percobaan tercapai');
                }
            }
            continue;
        }
        // A34-MT: serialisasi per pelanggan + per router (GET_LOCK
        // non-blocking, dipegang selama klaim + eksekusi + finalisasi).
        // Urutan kunci seragam: router dulu, lalu pelanggan.
        $locks = [];
        $lockOk = true;
        if ($kind === 'mikrotik') {
            if ($routerName !== '') {
                $lnR = paylist_a34_lock_name_router($routerName);
                if (!paylist_a34_get_lock($db, $lnR)) $lockOk = false; else $locks[] = $lnR;
            }
            if ($lockOk) {
                $idPel = (int)($payload['id_pelanggan'] ?? 0);
                if ($idPel <= 0 && !empty($payload['provisioning_id'])) {
                    $pv = paylist_mikrotik_prov_get($db, (int)$payload['provisioning_id']);
                    if ($pv) $idPel = (int)$pv['id_pelanggan'];
                }
                $lnP = ($idPel > 0) ? paylist_a34_lock_name_pelanggan($idPel) : 'a34mt-wg-u-' . substr(md5((string)($payload['id_pelanggan'] ?? '')), 0, 16);
                if (!paylist_a34_get_lock($db, $lnP)) $lockOk = false; else $locks[] = $lnP;
            }
        }
        if (!$lockOk) {
            foreach (array_reverse($locks) as $ln) paylist_a34_release_lock($db, $ln);
            $stats['skipped']++;
            continue;
        }
        try {
            $klaim = paylist_effect_claim($db, $oid);
            if ($klaim === null) { $stats['skipped']++; continue; }
            [$token, $attempts] = $klaim;
            // Audit41: payload source tidak cocok kolom kanonis =
            // batalkan terminal, jangan eksekusi namespace salah.
            if (isset($payload['source']) && (string)$payload['source'] !== (string)($row['source'] ?? '')) {
                $doneM = paylist_effect_finalize($db, $oid, $token, $attempts, (string)$row['kind'], $payload, false, null, 'TERMINAL-SOURCE-MISMATCH: payload source=' . (string)$payload['source'] . ' != source kanonis=' . (string)($row['source'] ?? ''));
                if ($doneM) $stats['cancelled']++; else $stats['skipped']++;
                continue;
            }
            $used[$kind]++;
            $stats['by_kind'][$kind] = $used[$kind];
            if ($kind === 'mikrotik' && $routerName !== '') $mtRouterCount[$routerName] = ($mtRouterCount[$routerName] ?? 0) + 1;
            if ($row['kind'] === 'wa') {
                // Audit31-fix-wa-basi: payload templat 'receipt' di-render
                // segar di sini (baca-ulang masa dari DB) sebelum kirim.
                // Payload lama (pesan jadi) tetap dikirim apa adanya.
                if (($payload['template'] ?? '') === 'receipt') {
                    [$rendered, $renderErr] = paylist_wa_render_receipt($db, $payload);
                    if ($rendered === null) {
                        [$ok, $messageId, $err] = [false, null, $renderErr];
                    } else {
                        $payload['message'] = $rendered;
                        [$ok, $messageId, $err] = paylist_effect_execute_wa($payload, (int)$row['log_id'], $db, (string)($row['source'] ?? ''));
                    }
                } else {
                    [$ok, $messageId, $err] = paylist_effect_execute_wa($payload, (int)$row['log_id'], $db, (string)($row['source'] ?? ''));
                }
            } elseif ($row['kind'] === 'mikrotik') {
                [$ok, $messageId, $err] = paylist_effect_execute_mikrotik($db, $payload, $oid, $token);
            } elseif ($row['kind'] === 'email') {
                // Audit31-fix-email-basi: struk email TIDAK pernah dikirim
                // dari outbox warganet — tidak ada pengirim SMTP/Zoho di
                // codebase ini dan apply tidak pernah mengantrikan kind
                // email (hanya wa + mikrotik). Baris email apa pun (mis.
                // warisan/penyebut lain dengan masa/expired terpanggang)
                // WAJIB requeue fail-closed, bukan dikirim basi. Bila
                // pemilik suatu hari menyetujui pengirim email, pengirim
                // itu WAJIB me-render ulang dari state akhir saat kirim
                // (pola paylist_wa_render_receipt: masa_aktif segar dari
                // DB) dan gagal render = requeue, bukan kirim.
                [$ok, $messageId, $err] = [false, null, 'email struk warganet belum diaktifkan: requeue fail-closed (tanpa kirim)'];
            } else {
                [$ok, $messageId, $err] = [false, null, 'kind tidak dikenal: ' . $row['kind']];
            }
            $done = paylist_effect_finalize($db, $oid, $token, $attempts, (string)$row['kind'], $payload, $ok, $messageId, $err);
            if (!$done) { $stats['skipped']++; continue; }
            if ($ok) $stats['sent']++;
            elseif (strpos((string)$err, 'TERMINAL-') === 0) $stats['cancelled']++;
            elseif ($attempts >= 5) $stats['failed']++;
            else $stats['requeued']++;
        } finally {
            foreach (array_reverse($locks) as $ln) paylist_a34_release_lock($db, $ln);
        }
    }
    // A34-MT: heartbeat worker (dipakai watchdog): jejak putaran flush
    // terakhir; gagal tulis tidak menggagalkan statistik.
    try {
        $statsJson = json_encode($stats, JSON_UNESCAPED_UNICODE);
        $hb = $db->prepare("INSERT INTO paylist_effect_worker_heartbeat (kind, last_flush_at, last_stats) VALUES ('effect', NOW(), ?) ON DUPLICATE KEY UPDATE last_flush_at = NOW(), last_stats = ?");
        $hb->bind_param('ss', $statsJson, $statsJson);
        $hb->execute();
        $hb->close();
    } catch (Throwable $e) { error_log('A34 heartbeat gagal: ' . $e->getMessage()); }
    return $stats;
}
