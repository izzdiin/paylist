<?php
// Outbox transaksional efek luar QRIS deV2 (prototipe staging D16).
// Baris di-INSERT di dalam transaksi apply yang sama dengan pelunasan;
// notify tidak melakukan I/O luar. Worker (effect_worker.php) mengklaim
// dengan fencing token, backoff, dan batas 5 percobaan. Payload TIDAK
// memuat password router/gateway: kredensial dibaca worker saat eksekusi.

function qris_effect_enqueue(mysqli $db, $logId, $kind, array $payload, $source = 'qris') {
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) throw new RuntimeException('payload outbox tidak bisa di-encode JSON');
    if (!in_array($kind, ['mikrotik', 'wa', 'email'], true)) throw new InvalidArgumentException('kind outbox tidak dikenal: ' . $kind);
    if (!in_array($source, ['qris', 'manual'], true)) throw new InvalidArgumentException('source outbox tidak dikenal: ' . $source);
    if ((int)$logId <= 0) throw new InvalidArgumentException('log_id outbox tidak valid');
    // INSERT biasa, bukan INSERT IGNORE: duplikat kunci unik
    // (log_id, kind) adalah no-op idempoten (retry apply), tetapi
    // kegagalan insert lain (kind tidak valid, payload rusak, dsb.)
    // WAJIB melempar agar transaksi apply rollback, bukan tertelan
    // diam-diam sementara pelunasan ter-commit tanpa efek.
    // A34-MT: source membedakan baris QRIS (log_id = qris_notif_log.id)
    // dari baris manual finance/in.php (log_id = proforma.id); kunci
    // unik (source, log_id, kind) mencegah tabrakan antar jalur.
    // Notif 2 penerima (12 Des 2026): kunci unik diperluas kolom target
    // (source, log_id, kind, target) — satu baris outbox per penerima,
    // penerima kedua tidak tertolak dedupe penerima pertama. Mikrotik
    // target '' seperti sebelumnya.
    $target = '';
    if ($kind === 'wa') $target = (string)($payload['phone'] ?? '');
    elseif ($kind === 'email') $target = (string)($payload['email'] ?? '');
    try {
        $stmt = $db->prepare("INSERT INTO qris_effect_outbox (source, log_id, kind, target, payload) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param('sisss', $source, $logId, $kind, $target, $json);
        $stmt->execute();
        $n = $stmt->affected_rows;
        $stmt->close();
        return $n;
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() === 1062) return 0; // duplikat unik: sudah terantri
        throw $e;
    }
}

// Audit31: kunci dedupe deterministik per efek luar, TERLINGKUP
// tenant/billing + event: '<tenant>:effect-<log_id>-<kind>'.
// Tanpa prefix tenant, log_id numerik yang sama di deV2 dan warganet
// menghasilkan kunci identik (kunci juga dipakai korelasi log).
// Gateway WA dan SMTP Zoho TIDAK punya API idempotensi: kunci yang sama
// dikirim ulang tidak menjamin gateway mengabaikan kiriman kedua. Kunci
// ini dipakai sebagai field + header (WA) dan korelasi log. Sisa risiko
// at-least-once didokumentasikan pada tiap executor di bawah.
function qris_effect_dedupe_key($logId, $kind, $source = 'qris', $target = '') {
    $base = $source === 'manual'
        ? 'dev2:effect-manual-' . (int)$logId . '-' . $kind
        : 'dev2:effect-' . (int)$logId . '-' . $kind;
    // 2 penerima: sertakan channel (kind, sudah di base) + target
    // (hash, nomor/email tidak bocor ke header/log) agar dedupe
    // penerima kedua tidak menabrak penerima pertama.
    if ((string)$target !== '') $base .= '-' . substr(md5((string)$target), 0, 8);
    return $base;
}

// Audit31 WA-basi (11 Des 2026): payload WA yang diantrikan apply memuat
// tanggal "Berlaku Sampai" dari masa segar PADA SAAT apply itu commit
// (qris_apply.php membaca ulang masa_aktif di bawah kunci pelanggan).
// Bila DUA apply atas pelanggan yang sama sama-sama lolos, WA pertama
// tetap membawa tanggal lama (hari ini+30) padahal apply kedua sudah
// menggeser jatuhTempo ke hari ini+60 SEBELUM worker sempat mengirim —
// payload pertama basi terhadap state akhir. Worker mengirim pesan
// tersimpan apa adanya, jadi perbaikan ada di sisi kirim: SEBELUM
// mengirim, baca ulang jatuhTempo pelanggan dari state akhir dan tulis
// ulang baris "*Berlaku Sampai:*" dengan tanggal itu.
// Audit31 Fail-open (11 Des 2026): refresh ini FAIL-CLOSED, disamakan
// dengan email (qris_effect_email_render) dan dengan WA warganet
// (paylist_wa_render_receipt -> [false, ...]). Sebelumnya fail-open:
// bila lookup gagal, pesan tersimpan dipakai apa adanya — sehingga
// tanggal basi yang SUDAH diketahui usang tetap bisa terkirim, diam-diam,
// tanpa jejak kegagalan. Kini bila tanggal segar tidak bisa diverifikasi
// (log_id tidak valid, pesan tanpa baris Berlaku Sampai, log belum
// matched, pelanggan tidak ada, jatuhTempo tidak valid, atau hasil
// tulis-ulang tidak memuat tanggal segar) refresh mengembalikan
// [false, ...] -> execute_wa / flush mengembalikan gagal -> finalize
// me-requeue dengan backoff (maks 5 percobaan), BUKAN kirim basi.
// Pesan tanpa baris Berlaku Sampai ikut gagal: satu-satunya pembangun
// payload WA outbox adalah qris_apply.php (selalu memuat baris itu),
// jadi pesan tanpa baris itu adalah payload anomali. Uang/pelunasan
// TIDAK terdampak: refresh hanya menunda struk WA, bukan apply.
// Kembalikan: [bool $ok, string $message, string $err].
function qris_effect_wa_refresh_message(mysqli $db, int $logId, string $message, $source = 'qris', array $payload = []): array {
    if ($logId <= 0) return [false, $message, 'log_id WA tidak valid'];
    if (strpos($message, 'Berlaku Sampai:') === false) {
        return [false, $message, 'pesan WA tidak memuat baris Berlaku Sampai'];
    }
    // A34-MT: baris manual (source='manual') tidak punya baris
    // qris_notif_log; pelanggan diambil dari payload (id_pelanggan).
    if ($source === 'manual') {
        $idp = (int)($payload['id_pelanggan'] ?? 0);
        if ($idp <= 0) return [false, $message, 'payload WA manual tanpa id_pelanggan'];
        $p = $db->prepare("SELECT jatuhTempo FROM pelanggan WHERE id_pelanggan = ? LIMIT 1");
        if (!$p) return [false, $message, 'lookup pelanggan WA gagal'];
        $p->bind_param('i', $idp);
        $p->execute();
        $prow = $p->get_result()->fetch_assoc();
        $p->close();
        $exp = (string)($prow['jatuhTempo'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp)) {
            return [false, $message, 'jatuhTempo pelanggan tidak valid'];
        }
        $segar = preg_replace_callback(
            '/(\*Berlaku Sampai:\* )\d{4}-\d{2}-\d{2}/',
            static fn(array $m): string => $m[1] . $exp,
            $message,
            1
        );
        if (!is_string($segar) || strpos($segar, $exp) === false) {
            return [false, $message, 'tulis-ulang tanggal WA gagal'];
        }
        return [true, $segar, ''];
    }
    $s = $db->prepare("SELECT matched_id_pelanggan FROM qris_notif_log WHERE id = ? LIMIT 1");
    if (!$s) return [false, $message, 'lookup log WA gagal'];
    $s->bind_param('i', $logId);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    if (!$row || empty($row['matched_id_pelanggan'])) {
        return [false, $message, 'log WA belum matched ke pelanggan'];
    }
    $p = $db->prepare("SELECT jatuhTempo FROM pelanggan WHERE id_pelanggan = ? LIMIT 1");
    if (!$p) return [false, $message, 'lookup pelanggan WA gagal'];
    $idp = (int)$row['matched_id_pelanggan'];
    $p->bind_param('i', $idp);
    $p->execute();
    $prow = $p->get_result()->fetch_assoc();
    $p->close();
    $exp = (string)($prow['jatuhTempo'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp)) {
        return [false, $message, 'jatuhTempo pelanggan tidak valid'];
    }
    // preg_replace_callback dipakai (bukan '$1' . $exp): '$1' yang
    // diikuti digit tanggal ("2027-...") dibaca preg_replace sebagai
    // referensi grup $12 — label + "20" hilang ("027-02-09").
    $segar = preg_replace_callback(
        '/(\*Berlaku Sampai:\* )\d{4}-\d{2}-\d{2}/',
        static fn(array $m): string => $m[1] . $exp,
        $message,
        1
    );
    if (!is_string($segar) || strpos($segar, $exp) === false) {
        return [false, $message, 'tulis-ulang tanggal WA gagal'];
    }
    return [true, $segar, ''];
}

// Audit31 — cek lokal EVENT-scoped: baris outbox untuk (log_id,
// 'wa') yang sama dan sudah PERNAH terkirim (message_id tercatat)
// menahan kirim ulang. Status SENGAJA tidak difilter: re-drive/reaper
// mengembalikan status ke 'pending' sementara message_id tetap
// tercatat — dengan filter status='sent', cek ini tidak pernah kena
// (temuan uji H1c putaran pertama). Cek lama (target+message di report)
// bersifat PESAN-scoped: dua event berbeda dengan nomor+teks sama (teks
// struk tidak memuat idtrx — dua pembayaran pelanggan yang sama bisa
// identik byte-per-byte) akan salah menahan kiriman kedua. Tenant
// tercakup karena tabel outbox per-billing.
// Cek ini TIDAK menutup jendela crash antara gateway sukses dan finalize
// (message_id belum tercatat): kirim ganda masih mungkin di jendela itu
// (at-least-once, residual).
function qris_effect_wa_already_sent(mysqli $db, $logId, $source = 'qris', $phone = '') {
    $logId = (int)$logId;
    if ($logId <= 0) return null;
    // 2 penerima: cek per target. Baris lama target='' dicocokkan lewat
    // payload phone-nya supaya kiriman ke nomor lain tidak menahan
    // penerima kedua, dan sebaliknya.
    $s = $db->prepare("SELECT message_id, target, payload FROM qris_effect_outbox WHERE source = ? AND log_id = ? AND kind = 'wa' AND message_id IS NOT NULL AND message_id <> '' ORDER BY id DESC");
    if (!$s) return null;
    $s->bind_param('si', $source, $logId);
    $s->execute();
    $rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $s->close();
    foreach ($rows as $row) {
        $rowTarget = (string)($row['target'] ?? '');
        if ($rowTarget === '') {
            $pl = json_decode((string)($row['payload'] ?? ''), true);
            $rowTarget = is_array($pl) ? (string)($pl['phone'] ?? '') : '';
        }
        if ((string)$phone === '' || $rowTarget === (string)$phone) {
            return (string)$row['message_id'];
        }
    }
    return null;
}
// Audit31 Email-basi (11 Des 2026): payload email yang diantrikan apply
// memuat field 'expired' dari tanggal saat apply itu commit (qris_apply.php
// menghitung $tanggalExpired dari masa segar di bawah kunci pelanggan).
// Bila DUA apply atas pelanggan yang sama sama-sama lolos, email pertama
// tetap membawa tanggal lama (hari ini+30) padahal apply kedua sudah
// menggeser jatuhTempo ke hari ini+60 SEBELUM worker sempat mengirim —
// pola basi yang sama dengan WA (Audit31 WA-basi). Perbaikan ada di sisi
// kirim, mengikuti pola WA: SEBELUM mengirim, render ulang struk dari
// state akhir — baca ulang jatuhTempo pelanggan dari DB, lalu panggil
// emailTemplatePembayaran dengan tanggal segar itu. Field 'expired'
// tersimpan di payload TIDAK PERNAH dipakai saat kirim.
// Gagal render = [false, ...] -> execute_email mengembalikan gagal ->
// finalize me-requeue fail-closed (backoff, maks 5 percobaan), BUKAN
// kirim basi. Refresh WA kini fail-closed juga (Audit31 Fail-open):
// struk (WA maupun email) tidak boleh terkirim dengan tanggal yang
// sudah diketahui usang. Penjaga template: hasil render WAJIB memuat tanggal segar;
// bila template berubah/rusak sehingga baris Berlaku Sampai hilang,
// render dianggap gagal.
// Kembalikan: [bool $ok, string $html, string $expiredSegar, string $err].
function qris_effect_email_render(mysqli $db, int $logId, array $payload, $source = 'qris'): array {
    $email = (string)($payload['email'] ?? '');
    if ($email === '' || strpos($email, '@') === false) {
        return [false, '', '', 'payload email tidak lengkap'];
    }
    foreach (['id_pelanggan', 'nama_pelanggan', 'layanan', 'total', 'idtrx'] as $k) {
        if (!isset($payload[$k]) || (string)$payload[$k] === '') {
            return [false, '', '', "payload email tidak lengkap: $k kosong"];
        }
    }
    if ($logId <= 0) return [false, '', '', 'log_id email tidak valid'];
    // A34-MT: baris manual tidak punya baris log; pelanggan diambil
    // langsung dari payload (tanpa cross-check log).
    if ($source === 'manual') {
        $idp = (int)($payload['id_pelanggan'] ?? 0);
        if ($idp <= 0) return [false, '', '', 'payload email manual tanpa id_pelanggan'];
    } else {
        $s = $db->prepare("SELECT matched_id_pelanggan FROM qris_notif_log WHERE id = ? LIMIT 1");
        if (!$s) return [false, '', '', 'lookup log email gagal'];
        $s->bind_param('i', $logId);
        $s->execute();
        $row = $s->get_result()->fetch_assoc();
        $s->close();
        if (!$row || empty($row['matched_id_pelanggan'])) {
            return [false, '', '', 'log email belum matched ke pelanggan'];
        }
        $idp = (int)$row['matched_id_pelanggan'];
        // Cross-check: id pelanggan payload harus sama dengan matched log,
        // supaya render tidak memakai jatuhTempo pelanggan yang salah.
        if ((int)$payload['id_pelanggan'] !== $idp) {
            return [false, '', '', 'id_pelanggan payload tidak cocok dengan log'];
        }
    }
    $p = $db->prepare("SELECT jatuhTempo FROM pelanggan WHERE id_pelanggan = ? LIMIT 1");
    if (!$p) return [false, '', '', 'lookup pelanggan email gagal'];
    $p->bind_param('i', $idp);
    $p->execute();
    $prow = $p->get_result()->fetch_assoc();
    $p->close();
    $exp = (string)($prow['jatuhTempo'] ?? '');
    if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $exp)) {
        return [false, '', '', 'jatuhTempo pelanggan tidak valid'];
    }
    $tplFile = __DIR__ . '/../finance/email_template.php';
    if (!file_exists($tplFile)) return [false, '', '', 'file template email tidak ada'];
    require_once $tplFile;
    if (!function_exists('emailTemplatePembayaran')) {
        return [false, '', '', 'fungsi template email tidak tersedia'];
    }
    $data = [
        'id' => $payload['id_pelanggan'],
        'nama' => $payload['nama_pelanggan'],
        'layanan' => $payload['layanan'],
        'tagihan' => $payload['total'],
        'expired' => $exp,
    ];
    try {
        $html = emailTemplatePembayaran($data);
    } catch (Throwable $e) {
        return [false, '', '', 'render template email gagal: ' . $e->getMessage()];
    }
    if (!is_string($html) || $html === '') {
        return [false, '', '', 'render template email kosong'];
    }
    if (strpos($html, $exp) === false) {
        return [false, '', '', 'render template email tidak memuat tanggal segar'];
    }
    return [true, $html, $exp, ''];
}

function qris_effect_email_already_sent(mysqli $db, $email, $subject) {
    $s = $db->prepare("SELECT id FROM email_report WHERE email = ? AND subject = ? AND status = 'success' ORDER BY id DESC LIMIT 1");
    if (!$s) return false;
    $s->bind_param('ss', $email, $subject);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return $row !== null && $row !== false;
}
function qris_effect_backoff_seconds($attempts) {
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

function qris_a34_lock_name_pelanggan($idPelanggan) { return 'a34mt-dev2-p-' . (int)$idPelanggan; }
function qris_a34_lock_name_router($router) { return 'a34mt-dev2-r-' . substr(md5((string)$router), 0, 16); }
function qris_a34_get_lock(mysqli $db, $name, $timeout = 0) {
    // A35: timeout opsional (detik) — requeue menunggu kunci pelanggan
    // sebentar agar tidak kalah dengan worker yang sedang mengeksekusi;
    // pemanggil lama (flush) tetap non-blocking (0).
    $s = $db->prepare("SELECT GET_LOCK(?, ?) AS g");
    if (!$s) return false;
    $s->bind_param('si', $name, $timeout);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return $row && (int)$row['g'] === 1;
}
function qris_a34_release_lock(mysqli $db, $name) {
    try {
        $s = $db->prepare("SELECT RELEASE_LOCK(?) AS r");
        if (!$s) return;
        $s->bind_param('s', $name);
        $s->execute();
        $s->close();
    } catch (Throwable $e) { /* lepas kunci best-effort */ }
}


// ================= Audit35-P1 (11 Des 2026, deV2 staging) =================
// Temuan P1 Audit35 atas bayarQR/effect_outbox.php (head 72956397):
//  (1) provisioning hilang jatuh ke legacy tanpa fencing + username kosong
//      / secret hilang dianggap sukses.
//  (2) generasi pertama last_known_profile NULL melewati deteksi override.
//  (3) cek generasi sebelum I/O router tidak sinkron dengan pembuatan
//      generasi (settlement/reversal/migrasi selama perintah lama in-flight).
//  (4) requeue baca sebelum transaksi + reset by id tanpa CAS status.
//  (5) reaper bisa membatalkan klaim sementara update provisioning
//      tidak terpagar (tanpa kepemilikan klaim).
// Prinsip: tidak ada 'sent'/'active' tanpa efek terverifikasi; setiap
// tulis status provisioning terpagar kepemilikan klaim (lease) dan/atau
// CAS; kegagalan data fail-closed dengan status operator yang durable
// (prov 'failed' + operator_note, failed-log, [A31-FAILED-ALERT]).

// Kepemilikan klaim (lease): baris outbox masih 'sending' dengan token
// yang sama. Reaper (flush/watchdog) boleh merebut baris basi >120 dtk,
// tetapi worker yang direbut TIDAK BOLEH lagi menulis status provisioning.
function qris_a35_claim_owns(mysqli $db, int $outboxId, ?string $token): bool {
    if ($outboxId <= 0 || $token === null || $token === '') return false;
    try {
        $s = $db->prepare("SELECT 1 AS y FROM qris_effect_outbox WHERE id = ? AND status = 'sending' AND claim_token = ? LIMIT 1");
        $s->bind_param('is', $outboxId, $token);
        $s->execute();
        $ok = $s->get_result()->fetch_assoc() !== null;
        $s->close();
        return $ok;
    } catch (Throwable $e) { error_log('A35 claim-owns gagal: outbox=' . $outboxId . ' ' . $e->getMessage()); return false; }
}

// Tulis provisioning terpagar klaim. Kembalikan 'ok' (tertulis /
// best-effort seperti semula), 'lost' (klaim tidak lagi dimiliki —
// pemanggil WAJIB batal tanpa tulis status), atau 'nofence' (dipanggil
// tanpa konteks klaim — hanya jalur langsung lama; tulis jalan tanpa
// pagar + dicatat; flush SELALU memberi konteks).
function qris_a35_prov_update_owned(mysqli $db, int $provId, array $fields, int $claimOutboxId = 0, ?string $claimToken = null): string {
    if ($claimOutboxId > 0 && $claimToken !== null) {
        if (!qris_a35_claim_owns($db, $claimOutboxId, $claimToken)) {
            error_log('[A35-CLAIM] tulis provisioning ditahan (klaim hilang): prov=' . $provId . ' outbox=' . $claimOutboxId);
            return 'lost';
        }
        qris_mikrotik_prov_update($db, $provId, $fields);
        return 'ok';
    }
    error_log('[A35-NOFENCE] tulis provisioning tanpa konteks klaim: prov=' . $provId);
    qris_mikrotik_prov_update($db, $provId, $fields);
    return 'nofence';
}

// Generasi tertinggi pelanggan saat ini (baca segar, tanpa cache).
function qris_a35_prov_max_gen(mysqli $db, int $idPelanggan): int {
    try {
        $q = $db->prepare("SELECT COALESCE(MAX(generation), 0) AS m FROM qris_mikrotik_provisioning WHERE id_pelanggan = ?");
        $q->bind_param('i', $idPelanggan);
        $q->execute();
        $m = (int)$q->get_result()->fetch_assoc()['m'];
        $q->close();
        return $m;
    } catch (Throwable $e) { error_log('A35 max-gen gagal: pelanggan=' . $idPelanggan . ' ' . $e->getMessage()); return 0; }
}

// Desired-state generasi terbaru pelanggan (untuk rekonsiliasi sesudah
// set basi). Kembalikan ['generation'=>int,'layanan'=>string,
// 'router'=>string] atau null bila tidak ada.
function qris_a35_prov_newest_desired(mysqli $db, int $idPelanggan): ?array {
    try {
        $q = $db->prepare("SELECT generation, desired_profile AS layanan, router FROM qris_mikrotik_provisioning WHERE id_pelanggan = ? ORDER BY generation DESC LIMIT 1");
        $q->bind_param('i', $idPelanggan);
        $q->execute();
        $r = $q->get_result()->fetch_assoc();
        $q->close();
        return $r ?: null;
    } catch (Throwable $e) { error_log('A35 newest-desired gagal: pelanggan=' . $idPelanggan . ' ' . $e->getMessage()); return null; }
}

// Fail-closed durable: prov 'failed' + last_error + operator_note, HANYA
// dari status 'pending' (CAS). Kembalikan true bila benar-benar berubah.
// Bila sudah 'failed', perbarui catatan saja. Tanpa konteks klaim pun
// tetap jalan (fail-closed tidak boleh tergantung klaim).
function qris_a35_prov_fail_closed(mysqli $db, int $provId, string $errShort, string $note): bool {
    $errShort = mb_substr($errShort, 0, 255);
    $note = mb_substr($note, 0, 255);
    try {
        $s = $db->prepare("UPDATE qris_mikrotik_provisioning SET status = 'failed', last_error = ?, operator_note = ? WHERE id = ? AND status = 'pending'");
        $s->bind_param('ssi', $errShort, $note, $provId);
        $s->execute();
        $n = $s->affected_rows;
        $s->close();
        if ($n === 1) return true;
        $s2 = $db->prepare("UPDATE qris_mikrotik_provisioning SET last_error = ?, operator_note = ? WHERE id = ? AND status = 'failed'");
        $s2->bind_param('ssi', $errShort, $note, $provId);
        $s2->execute();
        $n2 = $s2->affected_rows;
        $s2->close();
        if ($n2 !== 1) error_log('[A35-FAIL-CLOSED] prov=' . $provId . ' status bukan pending/failed saat fail-closed');
        return $n2 === 1;
    } catch (Throwable $e) { error_log('A35 fail-closed gagal: prov=' . $provId . ' ' . $e->getMessage()); return false; }
}

// Tandai superseded (CAS pending). Kembalikan 'ok' | 'lost' (klaim
// hilang — jangan tulis apa pun) | 'changed' (status sudah bukan pending).
function qris_a35_prov_mark_superseded(mysqli $db, int $provId, int $gen, int $maxGen, int $claimOutboxId = 0, ?string $claimToken = null): string {
    if ($claimOutboxId > 0 && $claimToken !== null && !qris_a35_claim_owns($db, $claimOutboxId, $claimToken)) {
        error_log('[A35-CLAIM] superseded ditahan (klaim hilang): prov=' . $provId);
        return 'lost';
    }
    try {
        $err = 'generasi kedaluwarsa: gen ' . $gen . ' < gen ' . $maxGen;
        $s = $db->prepare("UPDATE qris_mikrotik_provisioning SET status = 'superseded', last_error = ? WHERE id = ? AND status = 'pending'");
        $s->bind_param('si', $err, $provId);
        $s->execute();
        $n = $s->affected_rows;
        $s->close();
        return $n === 1 ? 'ok' : 'changed';
    } catch (Throwable $e) { error_log('A35 superseded gagal: prov=' . $provId . ' ' . $e->getMessage()); return 'changed'; }
}

// Tandai overridden (CAS pending) + catatan operator. Kembalikan
// 'ok' | 'lost' (klaim hilang) | 'changed' (status sudah bukan pending).
function qris_a35_prov_mark_overridden(mysqli $db, int $provId, string $errShort, string $note, int $claimOutboxId = 0, ?string $claimToken = null): string {
    if ($claimOutboxId > 0 && $claimToken !== null && !qris_a35_claim_owns($db, $claimOutboxId, $claimToken)) {
        error_log('[A35-CLAIM] overridden ditahan (klaim hilang): prov=' . $provId);
        return 'lost';
    }
    try {
        $errShort = mb_substr($errShort, 0, 255);
        $note = mb_substr($note, 0, 255);
        $s = $db->prepare("UPDATE qris_mikrotik_provisioning SET status = 'overridden', last_error = ?, operator_note = ? WHERE id = ? AND status = 'pending'");
        $s->bind_param('ssi', $errShort, $note, $provId);
        $s->execute();
        $n = $s->affected_rows;
        $s->close();
        return $n === 1 ? 'ok' : 'changed';
    } catch (Throwable $e) { error_log('A35 overridden gagal: prov=' . $provId . ' ' . $e->getMessage()); return 'changed'; }
}

// Tandai active HANYA bila generasi ini masih yang terbaru DAN status
// masih pending DAN klaim masih dimiliki (revalidasi + CAS + lease).
// Kembalikan 'active' | 'superseded' (generasi lebih baru lahir selama
// eksekusi — prov ditandai superseded, JANGAN klaim active) | 'lost'
// (klaim hilang) | 'changed' (status sudah bukan pending).
function qris_a35_prov_mark_active(mysqli $db, int $provId, string $liveProfile, int $claimOutboxId = 0, ?string $claimToken = null): string {
    $prov = qris_mikrotik_prov_get($db, $provId);
    if ($prov === null) return 'changed';
    if ((string)$prov['status'] !== 'pending') return 'changed';
    if ($claimOutboxId > 0 && $claimToken !== null && !qris_a35_claim_owns($db, $claimOutboxId, $claimToken)) {
        error_log('[A35-CLAIM] mark-active ditahan (klaim hilang): prov=' . $provId);
        return 'lost';
    }
    $idPel = (int)$prov['id_pelanggan'];
    $gen = (int)$prov['generation'];
    $maxGen = qris_a35_prov_max_gen($db, $idPel);
    if ($gen < $maxGen) {
        qris_a35_prov_mark_superseded($db, $provId, $gen, $maxGen, $claimOutboxId, $claimToken);
        return 'superseded';
    }
    try {
        $s = $db->prepare("UPDATE qris_mikrotik_provisioning SET status = 'active', live_profile = ?, last_known_profile = ?, verified_at = NOW(), attempts = attempts + 1 WHERE id = ? AND status = 'pending' AND generation = ?");
        $s->bind_param('ssii', $liveProfile, $liveProfile, $provId, $gen);
        $s->execute();
        $n = $s->affected_rows;
        $s->close();
        return $n === 1 ? 'active' : 'changed';
    } catch (Throwable $e) { error_log('A35 mark-active gagal: prov=' . $provId . ' ' . $e->getMessage()); return 'changed'; }
}

// Profil awal otoritatif yang diharapkan sebelum generasi ini (untuk
// generasi pertama / last_known NULL): layanan proforma PAID terakhir
// pelanggan itu (di luar proforma event ini), lalu layanan pelanggan
// yang tercatat di billing. NULL = tidak ada baseline otoritatif —
// pemanggil WAJIB fail-closed (override) kecuali force eksplisit.
function qris_a35_expected_prior_profile(mysqli $db, array $prov): ?string {
    $idPel = (int)($prov['id_pelanggan'] ?? 0);
    if ($idPel <= 0) return null;
    try {
        // A35-P1 (2/3): urutan bukti prior (yang paling segar didahulukan).
        // (1) Live TERAMATI terakhir oleh worker: generasi sebelumnya
        // menulis live_profile dari hasil baca router (diagnostik).
        // Ini yang benar bila generasi sebelumnya TIDAK PERNAH teraplikasi
        // (superseded sebelum set): live masih seperti yang ia baca,
        // BUKAN layanan proformanya (terbukti drive A35 u3a: gen2
        // baseline harus OLD yang dibaca gen1, bukan Profile milik gen1
        // yang tidak pernah mendarat di router).
        // BATAS KETAT (pelajaran drive A35 ke-4): HANYA generasi
        // SEBELUMNYA (generation < gen ini) DAN yang berakhir
        // 'superseded'. Baris gen ini sendiri baru saja ditulisi
        // live_profile = live SAAT INI oleh executor — memakainya sebagai
        // baseline berarti live apa pun diterima sebagai prior dan
        // deteksi override mati total (u2b/u2d regresi: MANUAL lolos).
        // Baris 'overridden' juga dikecualikan: live yang ia amati
        // ADALAH override manual — generasi baru harus tetap menandainya,
        // bukan menerimanya sebagai prior yang sah.
        $genKini = (int)($prov['generation'] ?? 0);
        $s = $db->prepare("SELECT live_profile FROM qris_mikrotik_provisioning WHERE id_pelanggan = ? AND generation < ? AND status = 'superseded' AND live_profile IS NOT NULL AND live_profile <> '' ORDER BY generation DESC LIMIT 1");
        $s->bind_param('ii', $idPel, $genKini);
        $s->execute();
        $r = $s->get_result()->fetch_assoc();
        $s->close();
        if ($r && (string)($r['live_profile'] ?? '') !== '') return (string)$r['live_profile'];
        $curProf = 0;
        if ((string)($prov['source'] ?? 'qris') === 'manual') {
            $curProf = (int)($prov['log_id'] ?? 0);
        } else {
            $s = $db->prepare("SELECT matched_id_proforma FROM qris_notif_log WHERE id = ? LIMIT 1");
            $lid = (int)($prov['log_id'] ?? 0);
            $s->bind_param('i', $lid);
            $s->execute();
            $r = $s->get_result()->fetch_assoc();
            $s->close();
            $curProf = $r ? (int)($r['matched_id_proforma'] ?? 0) : 0;
        }
        // A35-P1 (2): prior = proforma PAID terakhir SEBELUM event ini
        // (id < proforma event ini). 'id <> ?' SALAH: proforma yang
        // LEBIH BARU (settlement lain yang lahir selama eksekusi gen ini)
        // ikut terpilih sebagai "prior", sehingga baseline gen lama =
        // desired gen baru dan live yang sah ditolak sebagai override
        // (terbukti drive A35 u3a: gen1 baseline=Profile2 milik gen2).
        // (2) Lewati proforma yang settlement-nya TIDAK PERNAH teraplikasi
        // (punya baris provisioning dengan status bukan 'active'):
        // layanannya tidak pernah menjadi live, jadi bukan prior.
        // Tanpa baris provisioning = pembayaran legacy (diterapkan
        // sinkron pra-A34) -> layanannya prior yang sah.
        $s = $db->prepare("SELECT id, layanan FROM proforma WHERE id_pelanggan = ? AND status = 'PAID' AND id < ? ORDER BY id DESC LIMIT 5");
        $s->bind_param('ii', $idPel, $curProf);
        $s->execute();
        $cands = $s->get_result()->fetch_all(MYSQLI_ASSOC);
        $s->close();
        foreach ($cands as $cand) {
            $pid = (int)($cand['id'] ?? 0);
            $lay = (string)($cand['layanan'] ?? '');
            if ($lay === '') continue;
            $pc = $db->prepare("SELECT status FROM qris_mikrotik_provisioning WHERE id_pelanggan = ? AND (log_id IN (SELECT id FROM qris_notif_log WHERE matched_id_proforma = ?) OR (source = 'manual' AND log_id = ?)) ORDER BY generation DESC LIMIT 1");
            $pc->bind_param('iii', $idPel, $pid, $pid);
            $pc->execute();
            $pr = $pc->get_result()->fetch_assoc();
            $pc->close();
            if ($pr) {
                if ((string)($pr['status'] ?? '') !== 'active') continue; // settlement tidak pernah teraplikasi
                return $lay;
            }
            // Tanpa baris provisioning: hanya proforma TANPA jejak apply
            // (tanpa baris qris_notif_log yang merujuknya) yang dianggap
            // riwayat legacy yang diterapkan sinkron pra-A34. Proforma
            // yang PUNYA log tetapi prov-nya hilang (dihapus / gagal
            // dibuat) TIDAK boleh dianggap teraplikasi — lewati.
            // (Terbukti regresi A34 t5: proforma F1 yang prov-nya dihapus
            // t4clean ikut terpilih sebagai prior dan memalsukan baseline.)
            $lc = $db->prepare("SELECT COUNT(*) n FROM qris_notif_log WHERE matched_id_proforma = ?");
            $lc->bind_param('i', $pid);
            $lc->execute();
            $nlog = (int)($lc->get_result()->fetch_assoc()['n'] ?? 0);
            $lc->close();
            if ($nlog > 0) continue;
            return $lay;
        }
        $s = $db->prepare("SELECT layanan FROM pelanggan WHERE id_pelanggan = ? LIMIT 1");
        $s->bind_param('i', $idPel);
        $s->execute();
        $r = $s->get_result()->fetch_assoc();
        $s->close();
        if ($r && (string)($r['layanan'] ?? '') !== '') return (string)$r['layanan'];
        return null;
    } catch (Throwable $e) { error_log('A35 expected-prior gagal: pelanggan=' . $idPel . ' ' . $e->getMessage()); return null; }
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
// di transaksi settlement — kedua pemanggil (qris_apply.php,
// finance/in.php) sudah melakukannya.
function qris_mikrotik_prov_create(mysqli $db, $logId, $idPelanggan, $username, $layanan, $router, $source = 'qris') {
    $idPelanggan = (int)$idPelanggan;
    $logId = (int)$logId;
    if ($idPelanggan <= 0 || $layanan === '' || $router === '') throw new InvalidArgumentException('provisioning mikrotik tidak lengkap');
    if (!in_array($source, ['qris', 'manual'], true)) throw new InvalidArgumentException('source provisioning tidak dikenal: ' . $source);
    $q = $db->prepare("SELECT COALESCE(MAX(generation), 0) AS m FROM qris_mikrotik_provisioning WHERE id_pelanggan = ?");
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
    $pq = $db->prepare("SELECT last_known_profile FROM qris_mikrotik_provisioning WHERE id_pelanggan = ? ORDER BY generation DESC LIMIT 1");
    $pq->bind_param('i', $idPelanggan);
    $pq->execute();
    $prow = $pq->get_result()->fetch_assoc();
    $pq->close();
    if ($prow && $prow['last_known_profile'] !== null && (string)$prow['last_known_profile'] !== '') $prevKnown = (string)$prow['last_known_profile'];
    try {
        $ins = $db->prepare("INSERT INTO qris_mikrotik_provisioning (id_pelanggan, log_id, source, router, username, desired_profile, generation, status, last_known_profile) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?)");
        $ins->bind_param('iissssis', $idPelanggan, $logId, $source, $router, $username, $layanan, $gen, $prevKnown);
        $ins->execute();
        $id = (int)$ins->insert_id;
        $ins->close();
        return [$id, $gen];
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() !== 1062) throw $e;
        // Duplikat (id_pelanggan, generation): hanya boleh dipakai ulang
        // bila baris itu milik event yang sama (retry dalam transaksi
        // yang sama); bila milik event lain -> tabrakan nyata, lempar.
        $f = $db->prepare("SELECT id, log_id, source FROM qris_mikrotik_provisioning WHERE id_pelanggan = ? AND generation = ? LIMIT 1");
        $f->bind_param('ii', $idPelanggan, $gen);
        $f->execute();
        $row = $f->get_result()->fetch_assoc();
        $f->close();
        if ($row && (int)$row['log_id'] === $logId && (string)$row['source'] === $source) return [(int)$row['id'], $gen];
        throw $e;
    }
}
function qris_mikrotik_prov_get(mysqli $db, $provId) {
    $s = $db->prepare("SELECT * FROM qris_mikrotik_provisioning WHERE id = ? LIMIT 1");
    $s->bind_param('i', $provId);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return $row ?: null;
}
// Update best-effort atas kolom provisioning (whitelist); tidak pernah
// melempar — kegagalan catat tidak boleh menggagalkan eksekusi MT.
// Nilai 'NOW' untuk verified_at diterjemahkan ke NOW() SQL.
function qris_mikrotik_prov_update(mysqli $db, $provId, array $fields) {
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
        $sql = "UPDATE qris_mikrotik_provisioning SET " . implode(', ', $sets) . " WHERE id = ?";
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
function qris_mikrotik_prov_mark_failed(mysqli $db, $provId, $errShort) {
    try {
        $s = $db->prepare("UPDATE qris_mikrotik_provisioning SET status = 'failed', last_error = ? WHERE id = ? AND status = 'pending'");
        $s->bind_param('si', $errShort, $provId);
        $s->execute();
        $s->close();
    } catch (Throwable $e) { error_log('A34 prov mark-failed gagal: prov=' . $provId . ' ' . $e->getMessage()); }
}
// Requeue manual operator (CLI mikrotik_requeue.php): provisioning
// kembali pending (+1 requeue, force_next bila --force) dan baris outbox
// mikrotik terkait (failed/cancelled) kembali pending attempts=0.
// TIDAK menyentuh payment/proforma/pelanggan: status bayar tetap PAID.
// Audit35-P1 (4): baca segar DI DALAM transaksi (SELECT ... FOR UPDATE),
// kunci pelanggan GET_LOCK (serialisasi lawan worker), CAS status pada
// prov DAN tiap baris outbox (tepat satu reset eligible), nol baris
// eligible = gagal + rollback (bukan sukses), jejak audit paksa:
// actor + reason (reason WAJIB bila --force), operator_note + audit_log.
function qris_mikrotik_requeue(mysqli $db, $provId, $force = false, $actor = '', $reason = '') {
    $provId = (int)$provId;
    if ($provId <= 0) return [false, 'provisioning tidak ditemukan: ' . $provId];
    if ($force && trim((string)$reason) === '') return [false, 'requeue --force wajib menyertakan alasan (reason) — tanpa alasan, override tidak diakui'];
    $actor = trim((string)$actor) === '' ? 'cli' : trim((string)$actor);
    $reason = trim((string)$reason);
    // Kunci pelanggan (butuh id_pelanggan: baca awal HANYA untuk nama
    // kunci; keputusan status diambil dari baca segar di transaksi).
    $prov0 = qris_mikrotik_prov_get($db, $provId);
    if (!$prov0) return [false, 'provisioning tidak ditemukan: ' . $provId];
    $idPel = (int)$prov0['id_pelanggan'];
    $lockName = qris_a34_lock_name_pelanggan($idPel);
    if (!qris_a34_get_lock($db, $lockName, 5)) return [false, 'pelanggan ' . $idPel . ' sedang dieksekusi worker — requeue ditolak, coba lagi'];
    try {
        if (!$db->begin_transaction()) return [false, 'requeue gagal: transaksi tidak bisa dimulai'];
        try {
            $s = $db->prepare("SELECT * FROM qris_mikrotik_provisioning WHERE id = ? FOR UPDATE");
            $s->bind_param('i', $provId);
            $s->execute();
            $prov = $s->get_result()->fetch_assoc();
            $s->close();
            if (!$prov) { $db->rollback(); return [false, 'provisioning tidak ditemukan: ' . $provId]; }
            $statusAwal = (string)$prov['status'];
            if ($statusAwal === 'active') { $db->rollback(); return [false, 'provisioning sudah active — tidak perlu requeue']; }
            if ($statusAwal === 'pending') { $db->rollback(); return [false, 'provisioning masih pending — tidak perlu requeue']; }
            if (!in_array($statusAwal, ['failed', 'overridden', 'superseded'], true)) { $db->rollback(); return [false, 'status provisioning "' . $statusAwal . '" tidak bisa di-requeue']; }
            $rq = (int)$prov['requeue_count'] + 1;
            $fn = $force ? 1 : 0;
            $jejak = 'rq ' . $actor . ($force ? ' FORCE' : '') . ($reason !== '' ? ': ' . $reason : '');
            $noteLama = (string)($prov['operator_note'] ?? '');
            $noteBaru = mb_substr(($noteLama !== '' ? $noteLama . ' | ' : '') . $jejak, 0, 255);
            // CAS: hanya dari status yang baru dibaca di transaksi ini.
            $u = $db->prepare("UPDATE qris_mikrotik_provisioning SET status = 'pending', last_error = NULL, force_next = ?, requeue_count = ?, verified_at = NULL, operator_note = ? WHERE id = ? AND status = ?");
            $u->bind_param('iisis', $fn, $rq, $noteBaru, $provId, $statusAwal);
            $u->execute();
            $nProv = $u->affected_rows;
            $u->close();
            if ($nProv !== 1) { $db->rollback(); return [false, 'status provisioning berubah saat requeue (bukan "' . $statusAwal . '" lagi) — coba lagi']; }
            // Reset outbox mikrotik terkait: filter provisioning_id di
            // PHP (tanpa fungsi JSON SQL, agar sama di MySQL/MariaDB),
            // tetapi UPDATE tiap baris DENGAN CAS status — hanya baris
            // yang masih failed/cancelled yang benar-benar direset.
            $sel = $db->prepare("SELECT id, payload FROM qris_effect_outbox WHERE kind = 'mikrotik' AND status IN ('failed','cancelled')");
            $sel->execute();
            $rows = $sel->get_result()->fetch_all(MYSQLI_ASSOC);
            $sel->close();
            $nOut = 0;
            foreach ($rows as $r) {
                $pl = json_decode((string)$r['payload'], true);
                if (!is_array($pl) || (int)($pl['provisioning_id'] ?? 0) !== $provId) continue;
                $o = $db->prepare("UPDATE qris_effect_outbox SET status = 'pending', attempts = 0, next_attempt_at = NULL, last_error = NULL, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status IN ('failed','cancelled')");
                $oid = (int)$r['id'];
                $o->bind_param('i', $oid);
                $o->execute();
                $nOut += (int)$o->affected_rows;
                $o->close();
            }
            if ($nOut === 0) {
                $db->rollback();
                return [false, 'tidak ada baris outbox mikrotik eligible (failed/cancelled) untuk provisioning ' . $provId . ' — requeue dibatalkan, tidak ada yang diubah'];
            }
            // Jejak audit durable di transaksi yang sama (gagal tulis =
            // gagal requeue — audit adalah syarat, bukan tempelan).
            $detail = 'A35 requeue prov=' . $provId . ' pelanggan=' . $idPel . ' gen=' . (int)$prov['generation'] . ' status_awal=' . $statusAwal . ' force=' . ($force ? 'ya' : 'tidak') . ' actor=' . $actor . ' reason=' . ($reason !== '' ? $reason : '-') . ' outbox_reset=' . $nOut;
            $au = $db->prepare("INSERT INTO audit_log (username, role, action, router, target_id, detail) VALUES (?, 'operator-cli', 'mikrotik_requeue', ?, ?, ?)");
            if (!$au) throw new RuntimeException('prepare audit_log gagal: ' . $db->error);
            $actor50 = mb_substr($actor, 0, 50);
            $routerAu = (string)$prov['router'];
            $targetAu = (string)$provId;
            $au->bind_param('ssss', $actor50, $routerAu, $targetAu, $detail);
            $au->execute();
            $au->close();
            $db->commit();
            error_log('[A35-REQUEUE] prov=' . $provId . ' pelanggan=' . $idPel . ' status_awal=' . $statusAwal . ' force=' . ($force ? 'ya' : 'tidak') . ' actor=' . $actor . ' reason=' . ($reason !== '' ? $reason : '-') . ' outbox_reset=' . $nOut);
            return [true, 'provisioning ' . $provId . ' kembali pending (requeue ke-' . $rq . ', force=' . ($force ? 'ya' : 'tidak') . ', actor=' . $actor . '), outbox mikrotik direset: ' . $nOut];
        } catch (Throwable $e) {
            try { $db->rollback(); } catch (Throwable $ignored) {}
            return [false, 'requeue gagal: ' . $e->getMessage()];
        }
    } finally {
        qris_a34_release_lock($db, $lockName);
    }
}
// ================= Akhir Audit34-MT =================

function qris_effect_claim(mysqli $db, $outboxId) {
    $token = bin2hex(random_bytes(16));
    $claim = $db->prepare("UPDATE qris_effect_outbox SET status = 'sending', claimed_at = NOW(), claim_token = ?, attempts = attempts + 1 WHERE id = ? AND status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW())");
    $claim->bind_param('si', $token, $outboxId);
    $claim->execute();
    $ok = $claim->affected_rows === 1;
    $claim->close();
    if (!$ok) return null;
    $sel = $db->prepare("SELECT attempts FROM qris_effect_outbox WHERE id = ?");
    $sel->bind_param('i', $outboxId);
    $sel->execute();
    $att = $sel->get_result()->fetch_assoc();
    $sel->close();
    return [$token, $att ? (int)$att['attempts'] : 0];
}

function qris_effect_execute_mikrotik(mysqli $db, array $payload, $claimOutboxId = 0, $claimToken = null) {
    // A35-P1 (5): konteks klaim (lease) dari flush — semua tulis status
    // provisioning di fungsi ini terpagar kepemilikan klaim. Tanpa
    // konteks (pemanggil langsung lama), tulis status dilewati.
    $claimOutboxId = (int)$claimOutboxId;
    $username = (string)($payload['username'] ?? '');
    $nama = (string)($payload['nama_pelanggan'] ?? '');
    $layanan = (string)($payload['layanan'] ?? '');
    $routerName = (string)($payload['router'] ?? '');
    $statusLama = (string)($payload['status_lama'] ?? '');
    $provId = (int)($payload['provisioning_id'] ?? 0);
    if ($layanan === '' || $routerName === '') return [false, null, 'payload mikrotik tidak lengkap'];
    // A35-P1 (1): klasifikasi eksplisit — baris TANPA provisioning
    // (legacy pra-A34) TIDAK BOLEH dieksekusi tanpa fencing; provisioning
    // yang dirujuk tetapi tidak ditemukan juga fail-closed. Tidak ada
    // lagi jalur "legacy tanpa fencing".
    if ($provId <= 0) {
        error_log('[A35-LEGACY] baris mikrotik tanpa provisioning_id ditolak (tanpa fencing): router=' . $routerName . ' layanan=' . $layanan);
        return [false, null, 'TERMINAL-LEGACY: baris mikrotik tanpa provisioning (pra-A34) — tidak dieksekusi tanpa fencing; periksa manual'];
    }
    $prov = qris_mikrotik_prov_get($db, $provId);
    if ($prov === null) {
        error_log('[A35-PROV-HILANG] provisioning ' . $provId . ' tidak ditemukan; eksekusi ditolak (fail-closed)');
        return [false, null, 'TERMINAL-FAILED: provisioning ' . $provId . ' tidak ditemukan'];
    }
    // A35-P1 (1): username PPPoE kosong BUKAN sukses — pelanggan tanpa
    // username tidak bisa diaktivasi; fail-closed dengan status operator
    // durable (prov 'failed' + catatan), tanpa 'sent'/'active'.
    if ($username === '') {
        qris_a35_prov_fail_closed($db, $provId, 'username PPPoE kosong', 'A35: pelanggan tanpa username PPPoE — isi username dulu, lalu requeue');
        error_log('[A35-EMPTY-USERNAME] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' username kosong — fail-closed');
        return [false, null, 'TERMINAL-FAILED: username PPPoE kosong (pelanggan tanpa username)'];
    }
    try {
        $stmt = $db->prepare("SELECT host, user, password FROM router WHERE router = ? LIMIT 1");
        $stmt->bind_param('s', $routerName);
        $stmt->execute();
        $rtr = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$rtr || empty($rtr['host'])) return [false, null, 'router tidak ditemukan/kosong: ' . $routerName];
        $apiFile = __DIR__ . '/../router/routeros_api.class.php';
        if (!file_exists($apiFile)) return [false, null, 'file API router tidak ada'];
        require_once $apiFile;
        $API = new RouterosAPI();
        // Retry milik outbox, bukan loop kelas (akar B4).
        $API->attempts = 1;
        $API->delay = 0;
        $API->timeout = 3;
        // Audit30 (butir 2): deadline total 10 detik untuk koneksi + baca RouterOS.
        $API->setDeadlineSeconds(10);
        if (!@$API->connect($rtr['host'], $rtr['user'], $rtr['password'])) {
            qris_a35_prov_update_owned($db, $provId, ['attempts' => (int)$prov['attempts'] + 1, 'last_error' => 'mikrotik connect gagal'], $claimOutboxId, $claimToken);
            return [false, null, 'mikrotik connect gagal'];
        }
        // A34-MT: fencing generasi — hanya generasi terbaru pelanggan
        // yang boleh diterapkan; generasi lama = superseded.
        // A35-P1 (3): ini gerbang AWAL; cek ulang dilakukan tepat sebelum
        // set (di bawah), karena settlement/reversal/migrasi bisa lahir
        // selama I/O router. Penandaan superseded terpagar klaim (CAS).
        if ($prov !== null) {
            $maxGen = qris_a35_prov_max_gen($db, (int)$prov['id_pelanggan']);
            if ((int)$prov['generation'] < $maxGen) {
                $mk = qris_a35_prov_mark_superseded($db, $provId, (int)$prov['generation'], $maxGen, $claimOutboxId, $claimToken);
                $API->disconnect();
                if ($mk === 'lost') return [false, null, 'A35-CLAIM-HILANG: klaim tidak lagi dimiliki worker ini'];
                error_log('[A34-SUPERSEDED] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' gen=' . $prov['generation'] . ' < max=' . $maxGen . '; tidak diterapkan');
                return [false, null, 'TERMINAL-CANCEL: generasi kedaluwarsa (gen ' . $prov['generation'] . ' < gen ' . $maxGen . ')'];
            }
        }
        $profiles = $API->comm('/ppp/profile/print', ['?name' => $layanan]);
        if (empty($profiles) || isset($profiles['!trap'])) {
            $API->disconnect();
            qris_a35_prov_update_owned($db, $provId, ['attempts' => (int)$prov['attempts'] + 1, 'last_error' => 'profil "' . $layanan . '" tidak ada di router'], $claimOutboxId, $claimToken);
            return [false, null, 'profil "' . $layanan . '" tidak ada di router'];
        }
        $secrets = $API->comm('/ppp/secret/print', ['?name' => $username]);
        if (empty($secrets) || !isset($secrets[0]['.id'])) {
            // A35-P1 (1): secret tidak ada BUKAN sukses — tanpa secret,
            // tidak ada efek yang bisa diverifikasi; fail-closed dengan
            // status operator durable (prov 'failed' + catatan).
            $API->disconnect();
            qris_a35_prov_fail_closed($db, $provId, 'secret PPPoE "' . $username . '" tidak ada di router', 'A35: secret ' . $username . ' tidak ada di router ' . $routerName . ' — buat/pulihkan secret, lalu requeue');
            return [false, null, 'TERMINAL-FAILED: secret PPPoE "' . $username . '" tidak ada di router'];
        }
        $liveProfile = (string)($secrets[0]['profile'] ?? '');
        if ($prov !== null) {
            // Konvergensi: live sudah == desired — tidak ada set,
            // langsung catat terverifikasi (idempoten). Penandaan active
            // terpagar: revalidasi generasi + kepemilikan klaim (CAS).
            if ($liveProfile === $layanan) {
                $mark = qris_a35_prov_mark_active($db, $provId, $layanan, $claimOutboxId, $claimToken);
                $API->disconnect();
                if ($mark === 'active') return [true, null, null];
                if ($mark === 'superseded') return [false, null, 'TERMINAL-CANCEL: generasi kedaluwarsa (generasi lebih baru lahir selama eksekusi)'];
                if ($mark === 'lost') return [false, null, 'A35-CLAIM-HILANG: klaim tidak lagi dimiliki worker ini'];
                return [false, null, 'status provisioning berubah saat eksekusi (bukan pending) — tidak diklaim active'];
            }
            // Catat live yang terbaca (diagnostik; dilewati bila klaim hilang).
            qris_a35_prov_update_owned($db, $provId, ['live_profile' => $liveProfile], $claimOutboxId, $claimToken);
            if ((int)$prov['force_next'] === 1) {
                qris_a35_prov_update_owned($db, $provId, ['force_next' => 0, 'operator_note' => 'override diakui operator (force requeue)'], $claimOutboxId, $claimToken);
            } else {
                // A35-P1 (2): baseline = last_known yang terverifikasi;
                // bila NULL (generasi pertama / belum pernah terverifikasi),
                // baseline otoritatif = layanan proforma PAID terakhir,
                // lalu layanan pelanggan di billing. Tanpa baseline,
                // live yang tak dikenal = override (fail-closed) — hanya
                // force eksplisit yang boleh melanjutkan.
                $baseline = ($prov['last_known_profile'] !== null && (string)$prov['last_known_profile'] !== '')
                    ? (string)$prov['last_known_profile']
                    : qris_a35_expected_prior_profile($db, $prov);
                if ($baseline === null || $baseline === '') {
                    $mk = qris_a35_prov_mark_overridden($db, $provId, 'generasi pertama tanpa baseline otoritatif: live="' . $liveProfile . '"', 'Tinjau manual di router sebelum requeue --force', $claimOutboxId, $claimToken);
                    $API->disconnect();
                    if ($mk === 'lost') return [false, null, 'A35-CLAIM-HILANG: klaim tidak lagi dimiliki worker ini'];
                    error_log('[A35-OVERRIDE-NOBASELINE] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' live="' . $liveProfile . '" desired="' . $layanan . '"; tanpa baseline otoritatif, tidak ditimpa');
                    return [false, null, 'TERMINAL-OVERRIDE: generasi pertama tanpa baseline otoritatif (live="' . $liveProfile . '")'];
                }
                if ($liveProfile !== $baseline) {
                    // Perubahan manual TAK DIKENAL: live bukan desired dan
                    // bukan profil terakhir yang diverifikasi sistem /
                    // bukan layanan sebelumnya yang tercatat otoritatif.
                    // JANGAN timpa: batalkan + flag untuk operator.
                    $mk = qris_a35_prov_mark_overridden($db, $provId, 'override manual tak dikenal: live="' . $liveProfile . '"', 'Tinjau manual di router sebelum requeue --force', $claimOutboxId, $claimToken);
                    $API->disconnect();
                    if ($mk === 'lost') return [false, null, 'A35-CLAIM-HILANG: klaim tidak lagi dimiliki worker ini'];
                    error_log('[A34-OVERRIDE] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' live="' . $liveProfile . '" desired="' . $layanan . '" baseline="' . $baseline . '"; tidak ditimpa');
                    return [false, null, 'TERMINAL-OVERRIDE: override manual tak dikenal (live="' . $liveProfile . '")'];
                }
            }
        }
        // A35-P1 (3): cek ulang TEPAT sebelum set — settlement, reversal,
        // atau migrasi router yang lahir selama I/O router (antara cek
        // generasi awal dan set ini) membuat perintah lama kedaluwarsa.
        // Tanpa cek ini, set basi menimpa desired-state yang lebih baru
        // dan penandaan 'active' mengklaim state basi.
        if ($claimOutboxId > 0 && $claimToken !== null && !qris_a35_claim_owns($db, $claimOutboxId, $claimToken)) {
            $API->disconnect();
            return [false, null, 'A35-CLAIM-HILANG: klaim tidak lagi dimiliki worker ini'];
        }
        if ($prov !== null) {
            $maxGen2 = qris_a35_prov_max_gen($db, (int)$prov['id_pelanggan']);
            if ((int)$prov['generation'] < $maxGen2) {
                $mk = qris_a35_prov_mark_superseded($db, $provId, (int)$prov['generation'], $maxGen2, $claimOutboxId, $claimToken);
                $API->disconnect();
                if ($mk === 'lost') return [false, null, 'A35-CLAIM-HILANG: klaim tidak lagi dimiliki worker ini'];
                error_log('[A35-SUPERSEDED-LATE] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' gen=' . $prov['generation'] . ' < max=' . $maxGen2 . ' saat hendak set; tidak diterapkan');
                return [false, null, 'TERMINAL-CANCEL: generasi kedaluwarsa (gen ' . $prov['generation'] . ' < gen ' . $maxGen2 . ')'];
            }
        }
        $API->write('/ppp/secret/set', false);
        $API->write('=.id=' . $secrets[0]['.id'], false);
        $API->write('=comment=' . $nama, false);
        $API->write('=profile=' . $layanan);
        $setResp = $API->read();
        if (isset($setResp['!trap'])) {
            $msg = $setResp['!trap'][0]['message'] ?? 'error router tidak dikenal';
            $API->disconnect();
            qris_a35_prov_update_owned($db, $provId, ['attempts' => (int)$prov['attempts'] + 1, 'last_error' => 'set profil ditolak router: ' . $msg], $claimOutboxId, $claimToken);
            return [false, null, 'set profil ditolak router: ' . $msg];
        }
        $cek = $API->comm('/ppp/secret/print', ['?name' => $username]);
        $profilKini = $cek[0]['profile'] ?? null;
        if ($profilKini !== $layanan) {
            $API->disconnect();
            qris_a35_prov_update_owned($db, $provId, ['attempts' => (int)$prov['attempts'] + 1, 'last_error' => 'verifikasi profil gagal, terbaca "' . (string)$profilKini . '"'], $claimOutboxId, $claimToken);
            return [false, null, 'verifikasi profil gagal, terbaca "' . (string)$profilKini . '"'];
        }
        // Penandaan active terpagar: revalidasi generasi + kepemilikan
        // klaim (CAS). Bila generasi lebih baru lahir selama set,
        // JANGAN klaim active — generasi baru yang akan mengonvergensi.
        if ($prov !== null) {
            $mark = qris_a35_prov_mark_active($db, $provId, $layanan, $claimOutboxId, $claimToken);
            if ($mark === 'superseded') {
                // A35-P1 (3): REKONSILIASI — set basi SUDAH mendarat di
                // router (generasi baru lahir antara cek pra-set dan
                // penandaan active). Kembalikan live ke desired generasi
                // terbaru (router yang sama) sebelum batalkan, agar set
                // basi tidak meracuni deteksi override generasi baru:
                // generasi baru yang jalan berikutnya akan melihat live
                // == desired-nya dan mengonvergensi tanpa set tambahan.
                // Bila generasi terbaru di router LAIN (migrasi), set
                // basi di router lama dibiarkan — router lama tidak lagi
                // dipakai pelanggan; generasi baru mengonvergensi di
                // router barunya sendiri.
                $newest = qris_a35_prov_newest_desired($db, (int)$prov['id_pelanggan']);
                if ($newest !== null && (string)$newest['router'] === $routerName && (string)$newest['layanan'] !== '' && (string)$newest['layanan'] !== $layanan) {
                    $API->write('/ppp/secret/set', false);
                    $API->write('=.id=' . $secrets[0]['.id'], false);
                    $API->write('=comment=' . $nama, false);
                    $API->write('=profile=' . (string)$newest['layanan']);
                    $rvResp = $API->read();
                    if (!isset($rvResp['!trap'])) {
                        $rvCek = $API->comm('/ppp/secret/print', ['?name' => $username]);
                        $rvProfil = $rvCek[0]['profile'] ?? null;
                        if ($rvProfil === (string)$newest['layanan']) {
                            error_log('[A35-REVERT] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' gen=' . $prov['generation'] . ' set basi "' . $layanan . '" dikembalikan ke desired gen ' . (int)$newest['generation'] . ' "' . (string)$newest['layanan'] . '"');
                            // Catat live pasca-revert pada baris superseded:
                            // generasi baru memakai live_profile ini sebagai
                            // baseline (langkah 1 expected-prior); tanpa
                            // ini ia membaca OLD pra-set dan menolak live
                            // hasil revert sebagai override.
                            qris_a35_prov_update_owned($db, $provId, ['live_profile' => (string)$newest['layanan']], $claimOutboxId, $claimToken);
                        } else {
                            error_log('[A35-REVERT-GAGAL] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' verifikasi revert gagal, terbaca "' . (string)$rvProfil . '" (desired "' . (string)$newest['layanan'] . '")');
                        }
                    } else {
                        error_log('[A35-REVERT-GAGAL] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' set revert ditolak router');
                    }
                } elseif ($newest !== null && (string)$newest['router'] !== $routerName) {
                    error_log('[A35-REVERT-LEWAT] prov=' . $provId . ' pelanggan=' . $prov['id_pelanggan'] . ' gen terbaru di router lain (' . (string)$newest['router'] . '); set basi di ' . $routerName . ' dibiarkan');
                }
                $API->disconnect();
                return [false, null, 'TERMINAL-CANCEL: generasi kedaluwarsa (generasi lebih baru lahir selama eksekusi)'];
            }
            if ($mark === 'lost') {
                $API->disconnect();
                return [false, null, 'A35-CLAIM-HILANG: klaim tidak lagi dimiliki worker ini'];
            }
            if ($mark !== 'active') {
                $API->disconnect();
                return [false, null, 'status provisioning berubah saat eksekusi (bukan pending) — tidak diklaim active'];
            }
        }
        if ($statusLama === 'ISOLIR' || $statusLama === 'SUSPEND') {
            $active = $API->comm('/ppp/active/print', ['?name' => $username]);
            if (!empty($active) && !isset($active['!trap'])) {
                foreach ($active as $a) $API->comm('/ppp/active/remove', ['numbers' => $a['.id']]);
            }
        }
        $API->disconnect();
        return [true, null, null];
    } catch (Throwable $e) {
        return [false, null, $e->getMessage()];
    }
}

// RESIDUAL Audit31 (butir 1): gateway WA tidak punya API idempotensi.
// X-Idempotency-Key + field dedupe_key 'dev2:effect-<log_id>-wa'
// dikirim, dan cek lokal EVENT-scoped menahan kirim ulang event yang
// sama bila message_id-nya sudah tercatat; tetapi crash antara gateway
// sukses dan finalize tetap bisa mengirim ganda (at-least-once). Keputusan
// owner diperlukan untuk menerima residual ini.
function qris_effect_execute_wa(mysqli $db, array $payload, $logId = 0, $source = 'qris') {
    $phone = (string)($payload['phone'] ?? '');
    $message = (string)($payload['message'] ?? '');
    if ($phone === '' || $message === '') return [false, null, 'payload wa tidak lengkap'];
    // Audit31: cek lokal event-scoped sebelum kirim ulang — didahulukan
    // dari refresh: kirim ulang idempoten tetap sukses tanpa perlu
    // refresh (message_id sudah tercatat, tidak ada kirim baru).
    $sudah = qris_effect_wa_already_sent($db, (int)$logId, $source, $phone);
    if ($sudah !== null) return [true, $sudah, null];
    // Audit31 WA-basi: segarkan tanggal "Berlaku Sampai" dari state akhir
    // sebelum kirim (lihat qris_effect_wa_refresh_message).
    // Audit31 Fail-open: refresh gagal = requeue fail-closed, bukan
    // kirim pesan tersimpan yang bisa basi.
    [$refreshOk, $message, $refreshErr] = qris_effect_wa_refresh_message($db, (int)$logId, $message, $source, $payload);
    if (!$refreshOk) return [false, null, 'refresh WA gagal: ' . $refreshErr];
    $dedupeKey = qris_effect_dedupe_key($logId, 'wa', $source, $phone);
    // Audit41 P1: staging fail-closed — TIDAK ada fallback gateway
    // live bila env hilang/invalid. Endpoint wajib stub terisolasi
    // (PAYLIST_WA_STUB_URL / NOTIF2_WA_URL berhost loopback/RFC1918/
    // sink internal); selain itu gagal tanpa curl, baris outbox
    // retry terbatas lalu failed, tanpa kirim live.
    $waKontak = __DIR__ . '/../functions/kontak.php';
    if (file_exists($waKontak)) require_once $waKontak;
    $waUrl = function_exists('kontak_wa_stub_endpoint')
        ? kontak_wa_stub_endpoint('image') : null;
    if ($waUrl === null) {
        return [false, null, 'gateway WA stub tidak dikonfigurasi/invalid (fail-closed staging, tanpa kirim live)'];
    }
    // Audit49: identitas listener stub tetap wajib terbukti tepat
    // sebelum POST; listener salah/hilang = payload tidak dikirim.
    if (!function_exists('kontak_wa_stub_identity_ok') || !kontak_wa_stub_identity_ok()) {
        return [false, null, 'identitas stub WA tidak terbukti di 127.0.0.1:18099/identity (listener salah/hilang) — payload tidak dikirim, fail-closed'];
    }
    try {
        $waCfg = __DIR__ . '/../wa/wa_config.php';
        if (file_exists($waCfg)) require_once $waCfg;
        if (!function_exists('getWaHeaders')) return [false, null, 'getWaHeaders tidak tersedia'];
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $waUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => array_merge(getWaHeaders(), ['X-Idempotency-Key: ' . $dedupeKey]),
            CURLOPT_POSTFIELDS => [
                'phone' => $phone,
                'caption' => $message,
                'dedupe_key' => $dedupeKey,
                'image_url' => 'http://172.17.0.1:4660/img/logo/logo.png',
                'view_once' => 'false',
                'compress' => 'false',
                'duration' => '0',
                'is_forwarded' => 'false',
            ],
        ]);
        $response = curl_exec($curl);
        $curlErr = curl_error($curl);
        $res = json_decode((string)$response, true);
        if (isset($res['results']['status'], $res['results']['message_id'])) {
            return [true, (string)$res['results']['message_id'], null];
        }
        return [false, null, $curlErr !== '' ? 'curl: ' . $curlErr : 'gateway menjawab tanpa message_id'];
    } catch (Throwable $e) {
        return [false, null, $e->getMessage()];
    }
}

function qris_effect_execute_email(mysqli $db, array $payload, $logId = 0, $source = 'qris', $deadlineSeconds = null) {
    $email = (string)($payload['email'] ?? '');
    if ($email === '') return [false, null, 'payload email tidak lengkap'];
    // idtrx dipakai menyusun subject untuk cek-kirim-ulang; tanpa itu
    // subject tidak bisa dibedakan dari kiriman lain -> gagal fail-closed.
    if ((string)($payload['idtrx'] ?? '') === '') return [false, null, 'payload email tidak lengkap: idtrx kosong'];
    try {
        $sendFile = __DIR__ . '/../finance/send_email.php';
        if (!file_exists($sendFile)) return [false, null, 'file email tidak ada'];
        require_once $sendFile;
        if (!function_exists('sendEmailZoho')) {
            return [false, null, 'fungsi email tidak tersedia'];
        }
        $subject = 'Pembayaran Berhasil - ' . (string)($payload['idtrx'] ?? '');
        // Audit30 (butir 1): cek lokal sebelum kirim ulang (SMTP tidak
        // punya padanan header idempotensi; residual at-least-once sama
        // seperti WA bila crash antara SMTP sukses dan finalize).
        if (qris_effect_email_already_sent($db, $email, $subject)) return [true, null, null];
        // Audit31 Email-basi: render ulang struk dari state akhir saat
        // kirim (lihat qris_effect_email_render); gagal render = requeue
        // fail-closed, bukan kirim basi. 'expired' tersimpan tidak dipakai.
        [$renderOk, $html, $expiredSegar, $renderErr] = qris_effect_email_render($db, (int)$logId, $payload, $source);
        if (!$renderOk) return [false, null, 'render email gagal: ' . $renderErr];
        // Audit37: deadline SMTP mengikuti sisa deadline putaran
        // flush (maks 15 dtk), bukan default 30 dtk yang bisa
        // melewati batas tick.
        $smtpOpts = ['deadline_seconds' => $deadlineSeconds !== null ? max(3, min(15, (int)$deadlineSeconds)) : 15];
        $ok = @sendEmailZoho($db, $email, (string)($payload['nama_pelanggan'] ?? ''), $subject, $html, $smtpOpts);
        // sendEmailZoho lama tidak selalu mengembalikan status tegas;
        // false eksplisit = gagal, selain itu dianggap terkirim.
        if ($ok === false) return [false, null, 'sendEmailZoho mengembalikan false'];
        return [true, null, null];
    } catch (Throwable $e) {
        return [false, null, $e->getMessage()];
    }
}

// Audit31 lajur 3 (failed-alert, 11 Des 2026) — pencatatan INTERNAL
// saja untuk baris outbox yang mencapai failed (maks 5 percobaan).
// Satu baris per outbox_id di qris_effect_failed_log (UNIQUE
// outbox_id) + satu baris error_log '[A31-FAILED-ALERT]' yang masuk
// log worker cron. TIDAK mengirim WA/email dan TIDAK mengantrikan
// alert strategis apa pun. Kegagalan pencatatan tidak boleh
// menggagalkan finalisasi (ditangkap, hanya error_log).
function qris_effect_record_failed(mysqli $db, int $outboxId, string $kind, int $attempts, string $errShort, int $logId = 0): void {
    if ($logId <= 0) {
        try {
            $q = $db->prepare("SELECT log_id FROM qris_effect_outbox WHERE id = ? LIMIT 1");
            $q->bind_param('i', $outboxId);
            $q->execute();
            $r = $q->get_result()->fetch_assoc();
            $q->close();
            if ($r) $logId = (int)$r['log_id'];
        } catch (Throwable $e) { /* log_id tetap 0; pencatatan jalan terus */ }
    }
    try {
        $ins = $db->prepare("INSERT IGNORE INTO qris_effect_failed_log (outbox_id, log_id, kind, attempts, last_error, failed_at) VALUES (?, ?, ?, ?, ?, NOW())");
        $ins->bind_param('iisis', $outboxId, $logId, $kind, $attempts, $errShort);
        $ins->execute();
        $ins->close();
    } catch (Throwable $e) {
        error_log('qris effect failed-log gagal: outbox_id=' . $outboxId . ' ' . $e->getMessage());
    }
    error_log('[A31-FAILED-ALERT] outbox_id=' . $outboxId . ' log_id=' . $logId . ' kind=' . $kind . ' attempts=' . $attempts . ' last_error=' . $errShort);
}

function qris_effect_finalize(mysqli $db, $outboxId, $token, $attempts, $kind, array $payload, $ok, $messageId, $err) {
    if ($ok) {
        $upd = $db->prepare("UPDATE qris_effect_outbox SET status = 'sent', message_id = ?, sent_at = NOW(), last_error = NULL, next_attempt_at = NULL, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
        $upd->bind_param('sis', $messageId, $outboxId, $token);
        $upd->execute();
        $done = $upd->affected_rows === 1;
        $upd->close();
        if (!$done) return false;
        if ($kind === 'wa') {
            $phone = (string)($payload['phone'] ?? '');
            $message = (string)($payload['message'] ?? '');
            $status = 'sent';
            // Audit31: jangan tulis baris report duplikat bila kirim ini
            // berhasil lewat cek-lokal event-scoped (message_id sama
            // sudah tercatat sent) — report tetap satu baris per pesan
            // terkirim (paritas dengan warganet, Audit30).
            // Audit31 WA-basi: kunci cek-duplikat report adalah
            // (message_id, target) saja. message_id gateway unik per
            // kirim; teks pesan tidak lagi dipakai karena refresh
            // segar bisa mengubah tanggal antara kirim pertama dan
            // re-drive baris yang sama — dengan kunci lama, re-drive
            // menulis baris report kedua yang palsu.
            $chk = $db->prepare("SELECT id FROM report WHERE message_id = ? AND target = ? AND status = 'sent' LIMIT 1");
            $chk->bind_param('ss', $messageId, $phone);
            $chk->execute();
            $sudahAda = $chk->get_result()->fetch_assoc();
            $chk->close();
            if (!$sudahAda) {
                $rep = $db->prepare("INSERT INTO report (target, message, status, message_id, timestamp) VALUES (?, ?, ?, ?, NOW())");
                $rep->bind_param('ssss', $phone, $message, $status, $messageId);
                try { $rep->execute(); } catch (Throwable $e) { error_log('qris effect report gagal: ' . $e->getMessage()); }
                $rep->close();
            }
        }
        return true;
    }
    $errShort = mb_substr(preg_replace('/\s+/', ' ', trim((string)$err)), 0, 255);
    // A34-MT: TERMINAL-* = batalkan, bukan requeue: status 'cancelled'.
    // (OVERRIDE: provisioning sudah 'overridden' oleh executor;
    // SUPERSEDED: sudah 'superseded'.) Tanpa failed-log — kecuali
    // A35-P1 (1): TERMINAL-FAILED / TERMINAL-LEGACY = kegagalan data
    // fail-closed — catat failed-log durable untuk operator.
    if (strpos((string)$err, 'TERMINAL-CANCEL:') === 0 || strpos((string)$err, 'TERMINAL-OVERRIDE:') === 0 || strpos((string)$err, 'TERMINAL-FAILED:') === 0 || strpos((string)$err, 'TERMINAL-LEGACY:') === 0) {
        $upd = $db->prepare("UPDATE qris_effect_outbox SET status = 'cancelled', last_error = ?, next_attempt_at = NULL, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
        $upd->bind_param('sis', $errShort, $outboxId, $token);
        $upd->execute();
        $done = $upd->affected_rows === 1;
        $upd->close();
        if ($done && (strpos((string)$err, 'TERMINAL-FAILED:') === 0 || strpos((string)$err, 'TERMINAL-LEGACY:') === 0)) {
            qris_effect_record_failed($db, $outboxId, (string)$kind, (int)$attempts, $errShort);
        }
        return $done;
    }
    if ($attempts >= 5) {
        $upd = $db->prepare("UPDATE qris_effect_outbox SET status = 'failed', last_error = ?, next_attempt_at = NULL, claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
        $upd->bind_param('sis', $errShort, $outboxId, $token);
        $upd->execute();
        $done = $upd->affected_rows === 1;
        $upd->close();
        if ($done) qris_effect_record_failed($db, $outboxId, (string)$kind, (int)$attempts, $errShort);
        // A34-MT: gagal permanen mikrotik -> provisioning 'failed'
        // (pemulihan operator via requeue). Pembayaran tetap PAID:
        // fungsi ini tidak menyentuh proforma/pelanggan/pemasukan.
        if ($done && (string)$kind === 'mikrotik' && !empty($payload['provisioning_id'])) {
            qris_mikrotik_prov_mark_failed($db, (int)$payload['provisioning_id'], $errShort);
        }
        return $done;
    }
    $delay = qris_effect_backoff_seconds($attempts);
    $upd = $db->prepare("UPDATE qris_effect_outbox SET status = 'pending', last_error = ?, next_attempt_at = (NOW() + INTERVAL ? SECOND), claimed_at = NULL, claim_token = NULL WHERE id = ? AND status = 'sending' AND claim_token = ?");
    $upd->bind_param('siis', $errShort, $delay, $outboxId, $token);
    $upd->execute();
    $done = $upd->affected_rows === 1;
    $upd->close();
    return $done;
}

function qris_effect_flush(mysqli $db, $limit = 5, $deadlineTs = null) {
    // Audit44 D21: flush efek kedua hanya di job container
    // terkelola host; web/stub/luar boundary ditolak.
    require_once __DIR__ . '/paylist_fence.php';
    pf_effect_gate('qris_effect_flush');
    $stats = ['reaped' => 0, 'sent' => 0, 'failed' => 0, 'requeued' => 0, 'skipped' => 0, 'cancelled' => 0, 'deadline_hit' => 0, 'by_kind' => ['mikrotik' => 0, 'wa' => 0, 'email' => 0]];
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
    $db->query("UPDATE qris_effect_outbox SET status = 'pending', claimed_at = NULL, claim_token = NULL WHERE status = 'sending' AND claimed_at < (NOW() - INTERVAL 120 SECOND)");
    $stats['reaped'] = (int)$db->affected_rows;
    $selLimit = max($totalCap * 3, 15);
    if ($selLimit > 60) $selLimit = 60;
    // Audit30 (butir 3): urutan flush per log_id — mikrotik dulu
    // (entitlement/profil), baru email, lalu wa. ORDER BY id saja bisa
    // mendahulukan wa/email bila barisnya ter-insert lebih dulu.
    $res = $db->query("SELECT id, source, log_id, kind, payload, attempts FROM qris_effect_outbox WHERE status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW()) ORDER BY log_id ASC, FIELD(kind, 'mikrotik', 'email', 'wa'), id ASC LIMIT $selLimit");
    if (!$res) return $stats;
    $pending = $res->fetch_all(MYSQLI_ASSOC);
    foreach ($pending as $row) {
        // Audit37: deadline putaran — jangan klaim baris baru
        // melewati deadline. Baris yang sedang dieksekusi dibatasi
        // timeout per-efek (WA curl 10 dtk, MT deadline 10 dtk,
        // email SMTP maks 15 dtk); supervisor cron adalah pagar
        // kerasnya. Sisa backlog tetap pending tick berikutnya.
        if ($deadlineTs !== null && microtime(true) >= (float)$deadlineTs) { $stats['deadline_hit'] = 1; break; }
        $oid = (int)$row['id'];
        $kind = (string)$row['kind'];
        $source = (string)($row['source'] ?? 'qris');
        if (!isset($budgets[$kind]) || $used[$kind] >= $budgets[$kind]) { $stats['skipped']++; continue; }
        $payload = json_decode((string)$row['payload'], true);
        if (!is_array($payload)) $payload = [];
        $routerName = ($kind === 'mikrotik') ? (string)($payload['router'] ?? '') : '';
        // A34-MT: cap 1 mikrotik per router per putaran (anggaran
        // concurrency per router; cap antar proses lewat GET_LOCK).
        if ($kind === 'mikrotik' && $routerName !== '' && ($mtRouterCount[$routerName] ?? 0) >= A34_MT_PER_ROUTER_PER_PASS) { $stats['skipped']++; continue; }
        if ((int)$row['attempts'] >= 5) {
            $fx = $db->prepare("UPDATE qris_effect_outbox SET status = 'failed', last_error = 'batas percobaan tercapai; klaim terakhir tidak terfinalisasi', next_attempt_at = NULL WHERE id = ? AND status = 'pending'");
            $fx->bind_param('i', $oid);
            $fx->execute();
            $failedNow = $fx->affected_rows === 1;
            $fx->close();
            if ($failedNow) {
                $stats['failed']++;
                qris_effect_record_failed($db, $oid, (string)$row['kind'], (int)$row['attempts'], 'batas percobaan tercapai; klaim terakhir tidak terfinalisasi', (int)$row['log_id']);
                if ($kind === 'mikrotik' && !empty($payload['provisioning_id'])) {
                    qris_mikrotik_prov_mark_failed($db, (int)$payload['provisioning_id'], 'batas percobaan tercapai');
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
                $lnR = qris_a34_lock_name_router($routerName);
                if (!qris_a34_get_lock($db, $lnR)) $lockOk = false; else $locks[] = $lnR;
            }
            if ($lockOk) {
                $idPel = (int)($payload['id_pelanggan'] ?? 0);
                if ($idPel <= 0 && !empty($payload['provisioning_id'])) {
                    $pv = qris_mikrotik_prov_get($db, (int)$payload['provisioning_id']);
                    if ($pv) $idPel = (int)$pv['id_pelanggan'];
                }
                $lnP = ($idPel > 0) ? qris_a34_lock_name_pelanggan($idPel) : 'a34mt-dev2-u-' . substr(md5((string)($payload['username'] ?? '')), 0, 16);
                if (!qris_a34_get_lock($db, $lnP)) $lockOk = false; else $locks[] = $lnP;
            }
        }
        if (!$lockOk) {
            foreach (array_reverse($locks) as $ln) qris_a34_release_lock($db, $ln);
            $stats['skipped']++;
            continue;
        }
        try {
            $klaim = qris_effect_claim($db, $oid);
            if ($klaim === null) { $stats['skipped']++; continue; }
            [$token, $attempts] = $klaim;
            $used[$kind]++;
            $stats['by_kind'][$kind] = $used[$kind];
            if ($kind === 'mikrotik' && $routerName !== '') $mtRouterCount[$routerName] = ($mtRouterCount[$routerName] ?? 0) + 1;
            if ($row['kind'] === 'wa') {
                // Audit31 WA-basi: segarkan payload di sini juga agar baris
                // report di finalize mencatat TEKS YANG TERKIRIM (bukan
                // tersimpan yang bisa basi); execute_wa menyegarkan lagi
                // secara idempoten untuk pemanggil langsung.
                // Audit31 Fail-open: refresh gagal -> finalize(false) di
                // sini (requeue/backoff, maks 5 percobaan), TANPA memanggil
                // gateway — pesan basi tidak boleh terkirim.
                [$refreshOk, $pesanSegar, $refreshErr] = qris_effect_wa_refresh_message($db, (int)$row['log_id'], (string)($payload['message'] ?? ''), $source, $payload);
                if (!$refreshOk) {
                    $done = qris_effect_finalize($db, $oid, $token, $attempts, 'wa', $payload, false, null, 'refresh WA gagal: ' . $refreshErr);
                    if (!$done) { $stats['skipped']++; continue; }
                    if ($attempts >= 5) $stats['failed']++;
                    else $stats['requeued']++;
                    continue;
                }
                $payload['message'] = $pesanSegar;
                [$ok, $messageId, $err] = qris_effect_execute_wa($db, $payload, (int)$row['log_id'], $source);
            } elseif ($row['kind'] === 'mikrotik') {
                [$ok, $messageId, $err] = qris_effect_execute_mikrotik($db, $payload, $oid, $token);
            } elseif ($row['kind'] === 'email') {
                $sisaDeadline = $deadlineTs !== null ? (int)ceil((float)$deadlineTs - microtime(true)) : null;
                [$ok, $messageId, $err] = qris_effect_execute_email($db, $payload, (int)$row['log_id'], $source, $sisaDeadline);
            } else {
                [$ok, $messageId, $err] = [false, null, 'kind tidak dikenal: ' . $row['kind']];
            }
            $done = qris_effect_finalize($db, $oid, $token, $attempts, (string)$row['kind'], $payload, $ok, $messageId, $err);
            if (!$done) { $stats['skipped']++; continue; }
            if ($ok) $stats['sent']++;
            elseif (strpos((string)$err, 'TERMINAL-') === 0) $stats['cancelled']++;
            elseif ($attempts >= 5) $stats['failed']++;
            else $stats['requeued']++;
        } finally {
            foreach (array_reverse($locks) as $ln) qris_a34_release_lock($db, $ln);
        }
    }
    // A34-MT: heartbeat worker (dipakai watchdog): jejak putaran flush
    // terakhir; gagal tulis tidak menggagalkan statistik.
    try {
        $statsJson = json_encode($stats, JSON_UNESCAPED_UNICODE);
        $hb = $db->prepare("INSERT INTO qris_effect_worker_heartbeat (kind, last_flush_at, last_stats) VALUES ('effect', NOW(), ?) ON DUPLICATE KEY UPDATE last_flush_at = NOW(), last_stats = ?");
        $hb->bind_param('ss', $statsJson, $statsJson);
        $hb->execute();
        $hb->close();
    } catch (Throwable $e) { error_log('A34 heartbeat gagal: ' . $e->getMessage()); }
    return $stats;
}
