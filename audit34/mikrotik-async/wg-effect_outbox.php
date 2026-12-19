<?php
// Outbox transaksional efek luar Paylist (prototipe staging D16).
// Baris di-INSERT di dalam transaksi apply yang sama dengan pelunasan;
// notify tidak melakukan I/O luar. Worker (effect_worker.php) mengklaim
// dengan fencing token, backoff, dan batas 5 percobaan. Payload TIDAK
// memuat password router/gateway: kredensial dibaca worker dari DB
// pada saat eksekusi.

function paylist_effect_enqueue(mysqli $db, $logId, $kind, array $payload) {
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) throw new RuntimeException('payload outbox tidak bisa di-encode JSON');
    if (!in_array($kind, ['mikrotik', 'wa', 'email'], true)) throw new InvalidArgumentException('kind outbox tidak dikenal: ' . $kind);
    if ((int)$logId <= 0) throw new InvalidArgumentException('log_id outbox tidak valid');
    // INSERT biasa, bukan INSERT IGNORE: duplikat kunci unik
    // (log_id, kind) adalah no-op idempoten (retry apply), tetapi
    // kegagalan insert lain (kind tidak valid, payload rusak, dsb.)
    // WAJIB melempar agar transaksi apply rollback, bukan tertelan
    // diam-diam sementara pelunasan ter-commit tanpa efek.
    try {
        $stmt = $db->prepare("INSERT INTO paylist_effect_outbox (log_id, kind, payload) VALUES (?, ?, ?)");
        $stmt->bind_param('iss', $logId, $kind, $json);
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
function paylist_mikrotik_prov_create(mysqli $db, $logId, $idPelanggan, $username, $layanan, $router) {
    $idPelanggan = (int)$idPelanggan;
    $logId = (int)$logId;
    if ($idPelanggan <= 0 || $layanan === '' || $router === '') throw new InvalidArgumentException('provisioning mikrotik tidak lengkap');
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
    try {
        $ins = $db->prepare("INSERT INTO paylist_mikrotik_provisioning (id_pelanggan, log_id, source, router, username, desired_profile, generation, status, last_known_profile) VALUES (?, ?, 'qris', ?, ?, ?, ?, 'pending', ?)");
        $ins->bind_param('iisssis', $idPelanggan, $logId, $router, $username, $layanan, $gen, $prevKnown);
        $ins->execute();
        $id = (int)$ins->insert_id;
        $ins->close();
        return [$id, $gen];
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() !== 1062) throw $e;
        $f = $db->prepare("SELECT id, log_id FROM paylist_mikrotik_provisioning WHERE id_pelanggan = ? AND generation = ? LIMIT 1");
        $f->bind_param('ii', $idPelanggan, $gen);
        $f->execute();
        $row = $f->get_result()->fetch_assoc();
        $f->close();
        if ($row && (int)$row['log_id'] === $logId) return [(int)$row['id'], $gen];
        throw $e;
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
function paylist_mikrotik_requeue(mysqli $db, $provId, $force = false) {
    $prov = paylist_mikrotik_prov_get($db, (int)$provId);
    if (!$prov) return [false, 'provisioning tidak ditemukan: ' . $provId];
    if ($prov['status'] === 'active') return [false, 'provisioning sudah active — tidak perlu requeue'];
    if ($prov['status'] === 'pending') return [false, 'provisioning masih pending — tidak perlu requeue'];
    $db->begin_transaction();
    try {
        $rq = (int)$prov['requeue_count'] + 1;
        $fn = $force ? 1 : 0;
        $u = $db->prepare("UPDATE paylist_mikrotik_provisioning SET status = 'pending', last_error = NULL, force_next = ?, requeue_count = ?, verified_at = NULL WHERE id = ?");
        $u->bind_param('iii', $fn, $rq, $provId);
        $u->execute();
        $u->close();
        $sel = $db->prepare("SELECT id, payload FROM paylist_effect_outbox WHERE kind = 'mikrotik' AND status IN ('failed','cancelled')");
        $sel->execute();
        $rows = $sel->get_result()->fetch_all(MYSQLI_ASSOC);
        $sel->close();
        $nOut = 0;
        foreach ($rows as $r) {
            $pl = json_decode((string)$r['payload'], true);
            if (!is_array($pl) || (int)($pl['provisioning_id'] ?? 0) !== (int)$provId) continue;
            $o = $db->prepare("UPDATE paylist_effect_outbox SET status = 'pending', attempts = 0, next_attempt_at = NULL, last_error = NULL, claimed_at = NULL, claim_token = NULL WHERE id = ?");
            $oid = (int)$r['id'];
            $o->bind_param('i', $oid);
            $o->execute();
            $nOut += (int)$o->affected_rows;
            $o->close();
        }
        $db->commit();
        return [true, 'provisioning ' . $provId . ' kembali pending (requeue ke-' . $rq . ', force=' . ($force ? 'ya' : 'tidak') . '), outbox mikrotik direset: ' . $nOut];
    } catch (Throwable $e) {
        $db->rollback();
        return [false, 'requeue gagal: ' . $e->getMessage()];
    }
}
// ================= Akhir Audit34-MT =================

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

function paylist_effect_execute_wa(array $payload, $logId = null, $db = null) {
    $phone = (string)($payload['phone'] ?? '');
    $message = (string)($payload['message'] ?? '');
    if ($phone === '' || $message === '') return [false, null, 'payload wa tidak lengkap'];
    $dedupeKey = ($logId !== null && (int)$logId > 0) ? 'wg:effect-' . (int)$logId . '-wa' : null;
    if ($db instanceof mysqli && $dedupeKey !== null) {
        $logIdInt = (int)$logId;
        $chk = $db->prepare("SELECT message_id FROM paylist_effect_outbox WHERE log_id = ? AND kind = 'wa' AND message_id IS NOT NULL AND message_id <> '' LIMIT 1");
        $chk->bind_param('i', $logIdInt);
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
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://wawarga.netter.my.id/send/message',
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

function paylist_effect_execute_mikrotik(mysqli $db, array $payload) {
    $idPelanggan = (string)($payload['id_pelanggan'] ?? '');
    $namaPelanggan = (string)($payload['nama_pelanggan'] ?? '');
    $layanan = (string)($payload['layanan'] ?? '');
    $routerName = (string)($payload['router'] ?? '');
    $provId = (int)($payload['provisioning_id'] ?? 0);
    if ($idPelanggan === '' || $layanan === '' || $routerName === '') return [false, null, 'payload mikrotik tidak lengkap'];
    $prov = null;
    if ($provId > 0) {
        $prov = paylist_mikrotik_prov_get($db, $provId);
        if ($prov === null) error_log('[A34-MT] provisioning ' . $provId . ' tidak ditemukan; eksekusi legacy tanpa fencing');
    }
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
            if ($prov !== null) paylist_mikrotik_prov_update($db, $provId, ['attempts' => (int)$prov['attempts'] + 1, 'last_error' => 'mikrotik connect gagal']);
            return [false, null, 'mikrotik connect gagal'];
        }
        // A34-MT: fencing generasi — hanya generasi terbaru pelanggan
        // yang boleh diterapkan; generasi lama = superseded.
        if ($prov !== null) {
            $q = $db->prepare("SELECT COALESCE(MAX(generation), 0) AS m FROM paylist_mikrotik_provisioning WHERE id_pelanggan = ?");
            $idPelProv = (int)$prov['id_pelanggan'];
            $q->bind_param('i', $idPelProv);
            $q->execute();
            $maxGen = (int)$q->get_result()->fetch_assoc()['m'];
            $q->close();
            if ((int)$prov['generation'] < $maxGen) {
                paylist_mikrotik_prov_update($db, $provId, ['status' => 'superseded', 'last_error' => 'generasi kedaluwarsa: gen ' . $prov['generation'] . ' < gen ' . $maxGen]);
                $API->disconnect();
                error_log('[A34-SUPERSEDED] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' gen=' . $prov['generation'] . ' < max=' . $maxGen . '; tidak diterapkan');
                return [false, null, 'TERMINAL-CANCEL: generasi kedaluwarsa (gen ' . $prov['generation'] . ' < gen ' . $maxGen . ')'];
            }
        }
        // A30-OUTBOX butir 3: profil harus ada di router sebelum set.
        $API->write('/ppp/profile/print', false);
        $API->write('?name=' . $layanan);
        $profiles = $API->read();
        if (count($profiles) === 0) {
            $API->disconnect();
            if ($prov !== null) paylist_mikrotik_prov_update($db, $provId, ['attempts' => (int)$prov['attempts'] + 1, 'last_error' => 'profil mikrotik tidak ditemukan: ' . $layanan]);
            return [false, null, 'profil mikrotik tidak ditemukan: ' . $layanan];
        }
        $API->write('/ppp/secret/print', false);
        $API->write('?name=' . $idPelanggan);
        $secrets = $API->read();
        if (count($secrets) === 0) {
            $API->disconnect();
            return [false, null, 'secret ppp tidak ditemukan: ' . $idPelanggan];
        }
        $liveProfile = (string)($secrets[0]['profile'] ?? '');
        if ($prov !== null) {
            // Konvergensi: live sudah == desired — tidak ada set,
            // langsung catat terverifikasi (idempoten).
            if ($liveProfile === $layanan) {
                paylist_mikrotik_prov_update($db, $provId, ['status' => 'active', 'live_profile' => $layanan, 'last_known_profile' => $layanan, 'verified_at' => 'NOW', 'attempts' => (int)$prov['attempts'] + 1]);
                $API->disconnect();
                return [true, null, null];
            }
            paylist_mikrotik_prov_update($db, $provId, ['live_profile' => $liveProfile]);
            if ((int)$prov['force_next'] === 1) {
                paylist_mikrotik_prov_update($db, $provId, ['force_next' => 0, 'operator_note' => 'override diakui operator (force requeue)']);
            } elseif ($prov['last_known_profile'] !== null && (string)$prov['last_known_profile'] !== '' && $liveProfile !== (string)$prov['last_known_profile']) {
                // Perubahan manual TAK DIKENAL: live bukan desired dan
                // bukan profil terakhir yang diverifikasi sistem.
                // JANGAN timpa: batalkan + flag untuk operator.
                paylist_mikrotik_prov_update($db, $provId, ['status' => 'overridden', 'last_error' => 'override manual tak dikenal: live="' . $liveProfile . '"', 'operator_note' => 'Tinjau manual di router sebelum requeue --force']);
                $API->disconnect();
                error_log('[A34-OVERRIDE] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' live="' . $liveProfile . '" desired="' . $layanan . '" last_known="' . $prov['last_known_profile'] . '"; tidak ditimpa');
                return [false, null, 'TERMINAL-OVERRIDE: override manual tak dikenal (live="' . $liveProfile . '")'];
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
            if ($prov !== null) paylist_mikrotik_prov_update($db, $provId, ['attempts' => (int)$prov['attempts'] + 1, 'last_error' => 'verifikasi profil mikrotik gagal: terbaca bukan layanan']);
            return [false, null, 'verifikasi profil mikrotik gagal: terbaca bukan layanan'];
        }
        if ($prov !== null) {
            paylist_mikrotik_prov_update($db, $provId, ['status' => 'active', 'live_profile' => $layanan, 'last_known_profile' => $layanan, 'verified_at' => 'NOW', 'attempts' => (int)$prov['attempts'] + 1]);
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
    // A34-MT: TERMINAL-* = batalkan, bukan requeue: status 'cancelled'.
    // (OVERRIDE: provisioning sudah 'overridden' oleh executor;
    // SUPERSEDED: sudah 'superseded'.) Tanpa failed-log.
    if (strpos((string)$err, 'TERMINAL-CANCEL:') === 0 || strpos((string)$err, 'TERMINAL-OVERRIDE:') === 0) {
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
    $stats = ['reaped' => 0, 'sent' => 0, 'failed' => 0, 'requeued' => 0, 'skipped' => 0, 'cancelled' => 0, 'by_kind' => ['mikrotik' => 0, 'wa' => 0, 'email' => 0]];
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
    $db->query("UPDATE paylist_effect_outbox SET status = 'pending', claimed_at = NULL, claim_token = NULL WHERE status = 'sending' AND claimed_at < (NOW() - INTERVAL 120 SECOND)");
    $stats['reaped'] = (int)$db->affected_rows;
    $selLimit = max($totalCap * 3, 15);
    if ($selLimit > 60) $selLimit = 60;
    // A30-OUTBOX butir 3: dalam satu log_id, mikrotik diproses sebelum
    // wa (ORDER BY log_id, prioritas kind, id) — walau apply mengantrikan
    // wa lebih dulu (id wa lebih kecil), eksekusi tetap mikrotik dulu.
    $res = $db->query("SELECT id, log_id, kind, payload, attempts FROM paylist_effect_outbox WHERE status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW()) ORDER BY log_id ASC, CASE kind WHEN 'mikrotik' THEN 0 WHEN 'wa' THEN 1 ELSE 2 END, id ASC LIMIT $selLimit");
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
                        [$ok, $messageId, $err] = paylist_effect_execute_wa($payload, (int)$row['log_id'], $db);
                    }
                } else {
                    [$ok, $messageId, $err] = paylist_effect_execute_wa($payload, (int)$row['log_id'], $db);
                }
            } elseif ($row['kind'] === 'mikrotik') {
                [$ok, $messageId, $err] = paylist_effect_execute_mikrotik($db, $payload);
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
