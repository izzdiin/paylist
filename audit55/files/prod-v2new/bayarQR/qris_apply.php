<?php
date_default_timezone_set('Asia/Jakarta');

/**
 * Tahap 2: penanda lunas untuk pembayaran QRIS yang sudah cocok (matched).
 *
 * Meniru alur finance/in.php dengan penyesuaian yang disetujui user 31 Okt 2026:
 *  - Proforma yang dilunasi = yang ditunjuk pencocok (matched_id_proforma),
 *    BUKAN proforma UNPAID tertua seperti in.php.
 *  - Kredensial MikroTik dari tabel router, baris router pelanggan
 *    (perbaikan lintas-router 12 Nov 2026: sebelumnya baris
 *    username = 'admin' — selalu mengarah ke satu router saja).
 *  - Nominal pemasukan = total_tagihan proforma (TANPA fee QRIS 0,7% dan
 *    TANPA kode unik), metode 'QRIS', user 'admin'.
 *  - Email struk memakai total_tagihan sebagai nominal terbayar
 *    (in.php memakai kolom tagihan komponen; di sini total lebih tepat).
 *
 * Idempoten: hanya memproses baris log matched yang applied_at-nya NULL dan
 * proformanya masih UNPAID/PENDING/EXPIRED berkode unik
 * (Audit54/Audit55); pemasukan idtrx sama tidak ganda.
 * Klaim atomik UPDATE ... status IN ('UNPAID','PENDING','EXPIRED')
 * + re-read
 * binding/nominal di bawah kunci baris saat apply.
 *
 * GERBANG UJI: selama QRIS_APPLY_TEST_ONLY bernilai true, hanya pelanggan
 * dalam QRIS_APPLY_TEST_CUSTOMERS yang diproses. Ubah ke false untuk
 * mengaktifkan bagi semua pelanggan (butuh persetujuan user).
 */

define('QRIS_APPLY_TEST_ONLY', false);
define('QRIS_APPLY_TEST_CUSTOMERS', [11000026]);

require_once __DIR__ . '/../functions/poin.php';

function qris_apply_payment(mysqli $db, int $logId): array
{
    $res = ['log_id' => $logId, 'applied' => false, 'steps' => []];

    // --- Baris log ---
    $stmt = $db->prepare("SELECT id, amount, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, received_at FROM qris_notif_log WHERE id = ?");
    $stmt->bind_param('i', $logId);
    $stmt->execute();
    $log = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$log) {
        $res['steps'][] = 'log tidak ditemukan';
        return $res;
    }
    if ($log['match_status'] !== 'matched' || !$log['matched_id_proforma']) {
        $res['steps'][] = 'dilewati: log belum matched';
        return $res;
    }
    if ($log['applied_at'] !== null) {
        $res['steps'][] = 'dilewati: sudah pernah diterapkan';
        return $res;
    }
    $idPelanggan = (int)$log['matched_id_pelanggan'];
    $proformaId  = (int)$log['matched_id_proforma'];
    if (QRIS_APPLY_TEST_ONLY && !in_array($idPelanggan, QRIS_APPLY_TEST_CUSTOMERS, true)) {
        $res['steps'][] = 'dilewati: gerbang uji (hanya pelanggan uji)';
        return $res;
    }

    // --- Proforma yang ditunjuk pencocok ---
    $stmt = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status FROM proforma WHERE id = ?");
    $stmt->bind_param('i', $proformaId);
    $stmt->execute();
    $prof = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$prof) {
        $res['steps'][] = 'proforma tidak ditemukan';
        return $res;
    }
    if (!in_array($prof['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true)) {
        $res['steps'][] = 'dilewati: proforma sudah ' . $prof['status'];
        return $res;
    }
    if ((int)$prof['id_pelanggan'] !== $idPelanggan) {
        $res['steps'][] = 'dilewati: ikatan pelanggan berubah sesudah match';
        return $res;
    }
    $total = (float)$prof['total_tagihan'];

    // --- Pelanggan ---
    $stmt = $db->prepare("SELECT nama_pelanggan, no_hp, no_hp2, email, email2, masa_aktif, username, status_pembayaran, router FROM pelanggan WHERE id_pelanggan = ?");
    $stmt->bind_param('i', $idPelanggan);
    $stmt->execute();
    $pel = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$pel) {
        $res['steps'][] = 'pelanggan tidak ditemukan';
        return $res;
    }
    $namaPelanggan  = $pel['nama_pelanggan'];
    $noHp           = $pel['no_hp'];
    $emailPelanggan = $pel['email'];
    $masaAktifLama  = (int)$pel['masa_aktif'];
    $usernamePppoe  = $pel['username'];
    $statusLama     = $pel['status_pembayaran'];
    $routerPelanggan = $pel['router'];
    $layanan        = $prof['layanan'];

    // --- Kredensial MikroTik dari tabel router (baris router pelanggan) ---
    $router = null;
    $rq = $db->prepare("SELECT host, user, password FROM router WHERE router = ? LIMIT 1");
    $rq->bind_param('s', $routerPelanggan);
    $rq->execute();
    $router = $rq->get_result()->fetch_assoc();
    $rq->close();

    // Masa berlaku baru, pola in.php: hari ini + (masa lama + 30) hari.
    $masaAktifBaru  = $masaAktifLama + 30;
    $dt             = new DateTime();
    $dt->modify("+{$masaAktifBaru} days");
    $tanggalExpired = $dt->format('Y-m-d');
    $tanggalBayar   = substr((string)$log['received_at'], 0, 10) ?: date('Y-m-d');
    $idtrxInv       = str_replace('PRO-', 'INV-', (string)$prof['idtrx']);

    // ============ TULIS DB (satu transaksi) ============
    $db->begin_transaction();
    try {
        // Audit54: baca ulang binding + nominal dari baris tersimpan
        // di bawah kunci; kredit memakai nilai terkunci.
        $stmtL = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status FROM proforma WHERE id = ? FOR UPDATE");
        $stmtL->bind_param('i', $proformaId);
        $stmtL->execute();
        $profLocked = $stmtL->get_result()->fetch_assoc();
        $stmtL->close();
        if (!$profLocked) {
            throw new RuntimeException('proforma hilang di bawah kunci');
        }
        if (!in_array($profLocked['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true)) {
            throw new RuntimeException('proforma berubah status oleh proses lain: ' . $profLocked['status']);
        }
        if ((int)$profLocked['id_pelanggan'] !== $idPelanggan) {
            throw new RuntimeException('ikatan pelanggan berubah di bawah kunci');
        }
        if ($profLocked['kode_unik'] === null) {
            throw new RuntimeException('kode unik hilang di bawah kunci');
        }
        $baseLocked = (float)$profLocked['total_tagihan'];
        if ($baseLocked <= 0) {
            $baseLocked = (float)$profLocked['tagihan'] + (float)$profLocked['addon']
                + (float)$profLocked['biaya_instalasi'] + (float)$profLocked['pajak']
                - (float)$profLocked['diskon'];
        }
        $baseIntLocked = (int)ceil($baseLocked);
        $expectedLocked = $baseIntLocked + (int)ceil($baseIntLocked * 0.007) + (int)$profLocked['kode_unik'];
        if (isset($log['amount']) && $log['amount'] !== null && (int)$log['amount'] !== $expectedLocked) {
            throw new RuntimeException('nominal log tidak cocok nominal harapan baris terkunci');
        }
        $prof = $profLocked;
        $total = (float)$profLocked['total_tagihan'];
        $layanan = $profLocked['layanan'];
        $idtrxInv = str_replace('PRO-', 'INV-', (string)$profLocked['idtrx']);

        $upd = $db->prepare("UPDATE proforma SET status = 'PAID', tanggal_bayar = NOW() WHERE id = ? AND status IN ('UNPAID','PENDING','EXPIRED')");
        $upd->bind_param('i', $proformaId);
        $upd->execute();
        if ($upd->affected_rows !== 1) {
            $upd->close();
            throw new RuntimeException('proforma berubah status oleh proses lain');
        }
        $upd->close();
        $res['steps'][] = 'proforma ' . $proformaId . ' -> PAID';

        $cek = $db->prepare("SELECT COUNT(*) AS n FROM pemasukan WHERE idtrx = ?");
        $cek->bind_param('s', $idtrxInv);
        $cek->execute();
        $ada = (int)$cek->get_result()->fetch_assoc()['n'];
        $cek->close();
        if ($ada > 0) {
            throw new RuntimeException('pemasukan ' . $idtrxInv . ' sudah ada, batalkan untuk mencegah ganda');
        }
        $ins = $db->prepare("INSERT INTO pemasukan (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, metode, user, biaya_instalasi, diskon) VALUES (?, ?, ?, ?, ?, ?, 'QRIS', 'admin', ?, ?)");
        $tagihanStr = number_format($total, 2, '.', '');
        $ins->bind_param('sissssss', $idtrxInv, $idPelanggan, $namaPelanggan, $layanan, $tagihanStr, $tanggalBayar, $prof['biaya_instalasi'], $prof['diskon']);
        $ins->execute();
        $ins->close();
        $res['steps'][] = 'pemasukan ' . $idtrxInv . ' tercatat Rp ' . $tagihanStr;

        // COALESCE 12 Nov 2026: masa_aktif pelanggan baru NULL; tanpa ini NULL + 30 tetap NULL.
        $updP = $db->prepare("UPDATE pelanggan SET status_pembayaran = 'PAID', jatuhTempo = ?, masa_aktif = COALESCE(masa_aktif, 0) + 30, wa = NULL, wa2 = NULL, email_flag = NULL, email_flag2 = NULL WHERE id_pelanggan = ?");
        $updP->bind_param('si', $tanggalExpired, $idPelanggan);
        $updP->execute();
        $updP->close();
        $res['steps'][] = 'pelanggan -> PAID, masa_aktif ' . $masaAktifLama . ' -> ' . $masaAktifBaru . ', jatuhTempo ' . $tanggalExpired;

        // Poin pembayaran (aturan tabel poin_status, berdasar status lama).
        // Di dalam transaksi yang sama: gagal bayar = gagal poin.
        $poinDiberikan = beriPoinPembayaran($db, $idPelanggan, $statusLama);
        if ($poinDiberikan > 0) {
            $res['steps'][] = 'poin +' . $poinDiberikan . ' (status lama ' . $statusLama . ')';
        }

        $note = mb_substr('ok: proforma ' . $proformaId . ' PAID; pemasukan ' . $idtrxInv, 0, 255);
        $updL = $db->prepare("UPDATE qris_notif_log SET applied_at = NOW(), apply_note = ? WHERE id = ?");
        $updL->bind_param('si', $note, $logId);
        $updL->execute();
        $updL->close();

        $db->commit();
        $res['applied'] = true;
    } catch (Throwable $e) {
        $db->rollback();
        $res['steps'][] = 'GAGAL transaksi, rollback: ' . $e->getMessage();
        return $res;
    }

    // ============ EFEK LUAR (best effort, pola in.php) ============
    // MikroTik: kembalikan profile layanan, lalu kick sesi bila status
    // lama ISOLIR/SUSPEND (12 Nov 2026: urutan dibalik + SUSPEND ikut
    // di-kick; sebelumnya kick dulu dan hanya bila ISOLIR).
    // Perbaikan 6 Nov 2026: hasil langkah ini diringkas ke $mtNote dan
    // ditulis ke apply_note di akhir fungsi. Sebelumnya kegagalan di sini
    // SENYAP: set dengan nama profile yang tidak ada di router ditolak
    // RouterOS (!trap) tanpa diperiksa, sehingga secret pelanggan bisa
    // tertinggal di profile ISOLIR sementara pembayaran tercatat lunas
    // (kasus Tikno 11000001, layanan "Promo 100Mbps" belum ada profilenya).
    $mtNote = null;
    if ($router && !empty($router['host'])) {
        try {
            $apiFile = __DIR__ . '/../router/routeros_api.class.php';
            if (!file_exists($apiFile)) {
                $mtNote = 'mt: dilewati (file API router tidak ada)';
                $res['steps'][] = 'mikrotik: ' . $mtNote;
            } else {
                require_once $apiFile;
                $API = new RouterosAPI();
                if (!@$API->connect($router['host'], $router['user'], $router['password'])) {
                    $mtNote = 'mt: GAGAL tidak terhubung ke router; profil PPPoE tidak diubah';
                    $res['steps'][] = 'mikrotik: ' . $mtNote;
                } else {
                    // Kick sesi dipindah ke bawah (sesudah profile diubah).
                    // Nama layanan harus persis sama dengan nama profile
                    // PPPoE di router; bila tidak ada, JANGAN set (pasti
                    // ditolak) dan catat kegagalannya secara eksplisit.
                    $profiles = $API->comm('/ppp/profile/print', ['?name' => $layanan]);
                    if (empty($profiles) || isset($profiles['!trap'])) {
                        $mtNote = 'mt: GAGAL profil "' . $layanan . '" tidak ada di router; secret tetap profil lama';
                        $res['steps'][] = 'mikrotik: ' . $mtNote;
                    } else {
                        $secrets = $API->comm('/ppp/secret/print', ['?name' => $usernamePppoe]);
                        if (empty($secrets) || !isset($secrets[0]['.id'])) {
                            $mtNote = 'mt: secret PPPoE tidak ditemukan (dilewati)';
                            $res['steps'][] = 'mikrotik: ' . $mtNote;
                        } else {
                            $API->write('/ppp/secret/set', false);
                            $API->write('=.id=' . $secrets[0]['.id'], false);
                            $API->write('=comment=' . $namaPelanggan, false);
                            $API->write('=profile=' . $layanan);
                            $setResp = $API->read();
                            if (isset($setResp['!trap'])) {
                                $trapMsg = $setResp['!trap'][0]['message'] ?? 'error router tidak dikenal';
                                $mtNote = 'mt: GAGAL set profil ditolak router: ' . $trapMsg;
                                $res['steps'][] = 'mikrotik: ' . $mtNote;
                            } else {
                                // Verifikasi baca-ulang: jangan percaya set
                                // berhasil sebelum profile terbaca berubah.
                                $cek = $API->comm('/ppp/secret/print', ['?name' => $usernamePppoe]);
                                $profilKini = $cek[0]['profile'] ?? null;
                                if ($profilKini === $layanan) {
                                    $mtNote = 'mt: profil PPPoE -> ' . $layanan . ' (terverifikasi)';
                                } else {
                                    $mtNote = 'mt: GAGAL verifikasi sesudah set; profil terbaca "' . (string)$profilKini . '"';
                                }
                                $res['steps'][] = 'mikrotik: ' . $mtNote;
                            }
                        }
                    }
                    // 12 Nov 2026: kick SESUDAH profile diubah, bila status
                    // lama ISOLIR atau SUSPEND. Kegagalan dicatat ke steps[]
                    // dan ditempel ke $mtNote (masuk apply_note).
                    if ($statusLama === 'ISOLIR' || $statusLama === 'SUSPEND') {
                        $activeUsers = $API->comm("/ppp/active/print", ["?name" => $usernamePppoe]);
                        if (isset($activeUsers['!trap'])) {
                            $kickNote = 'mt: GAGAL membaca sesi PPPoE aktif: ' . ($activeUsers['!trap'][0]['message'] ?? 'error tidak dikenal');
                            $res['steps'][] = 'mikrotik: ' . $kickNote;
                            $mtNote = ($mtNote !== null ? $mtNote . '; ' : '') . $kickNote;
                        } elseif (!empty($activeUsers)) {
                            $kickGagal = 0;
                            foreach ($activeUsers as $activeUser) {
                                $rmResp = $API->comm("/ppp/active/remove", ["numbers" => $activeUser['.id']]);
                                if (isset($rmResp['!trap'])) $kickGagal++;
                            }
                            if ($kickGagal > 0) {
                                $kickNote = 'mt: GAGAL mengakhiri ' . $kickGagal . ' sesi PPPoE aktif';
                                $res['steps'][] = 'mikrotik: ' . $kickNote;
                                $mtNote = ($mtNote !== null ? $mtNote . '; ' : '') . $kickNote;
                            } else {
                                $res['steps'][] = 'mikrotik: sesi PPPoE aktif di-kick (eks ' . $statusLama . ')';
                            }
                        }
                    }
                    $API->disconnect();
                }
            }
        } catch (Throwable $e) {
            $mtNote = 'mt: error dilewati (' . $e->getMessage() . ')';
            $res['steps'][] = 'mikrotik: ' . $mtNote;
        }
    } else {
        $mtNote = 'mt: dilewati (konfigurasi router kosong)';
    }

    // Email struk (pola in.php, nominal = total_tagihan), 2 penerima.
    require_once __DIR__ . '/../functions/kontak.php';
    if (!empty(kontak_daftar_email($pel))) {
        try {
            $sendFile = __DIR__ . '/../finance/send_email.php';
            $tplFile  = __DIR__ . '/../finance/email_template.php';
            if (file_exists($sendFile) && file_exists($tplFile)) {
                require_once $sendFile;
                require_once $tplFile;
                if (function_exists('sendEmailZoho') && function_exists('emailTemplatePembayaran')) {
                    $emailData = [
                        'id'      => $idPelanggan,
                        'nama'    => $namaPelanggan,
                        'layanan' => $layanan,
                        'tagihan' => $total,
                        'expired' => $tanggalExpired,
                    ];
                    $subject   = "Pembayaran Berhasil - $idtrxInv";
                    $htmlEmail = emailTemplatePembayaran($emailData);
                    foreach (kontak_daftar_email($pel) as $penerimaEmail) {
                        @sendEmailZoho($db, $penerimaEmail['target'], $namaPelanggan, $subject, $htmlEmail);
                    }
                    $res['steps'][] = 'email struk dikirim ke pelanggan';
                }
            }
        } catch (Throwable $e) {
            $res['steps'][] = 'email: error dilewati (' . $e->getMessage() . ')';
        }
    }

    // WhatsApp ke pelanggan (pola in.php persis), 2 penerima + catat ke report.
    if (!empty(kontak_daftar_wa($pel))) {
        try {
            $waCfg = __DIR__ . '/../wa/wa_config.php';
            if (file_exists($waCfg)) {
                require_once $waCfg;
            }
            if (function_exists('getWaHeaders')) {
                $imageUrl = 'http://172.17.0.1:4660/img/logo/logo.png';
                $message  = "*Pelanggan Yth*,\n\n"
                    . "Pembayaran tagihan kamu sudah kami terima, berikut detail layanan kamu saat ini:\n\n"
                    . "*ID:* $idPelanggan\n"
                    . "*Nama:* $namaPelanggan\n"
                    . "*Layanan:* $layanan\n"
                    . "*Berlaku Sampai:* $tanggalExpired\n\n"
                    . "Demikian informasi yang dapat kami sampaikan.\n\n"
                    . "Salam";
                foreach (kontak_daftar_wa($pel) as $penerimaWa) {
                $curl = curl_init();
                curl_setopt_array($curl, [
                    CURLOPT_URL            => kontak_wa_endpoint(),
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST           => true,
                    CURLOPT_HTTPHEADER     => getWaHeaders(),
                    CURLOPT_POSTFIELDS     => [
                        'phone'        => $penerimaWa['target'],
                        'caption'      => $message,
                        'image_url'    => $imageUrl,
                        'view_once'    => 'false',
                        'compress'     => 'false',
                        'duration'     => '0',
                        'is_forwarded' => 'false',
                    ],
                ]);
                $response = curl_exec($curl);
                curl_close($curl);
                $resWa = json_decode((string)$response, true);
                if (isset($resWa['results']['status'], $resWa['results']['message_id'])) {
                    $stmtReport = $db->prepare("INSERT INTO report(target, message, status, message_id, timestamp) VALUES (?, ?, ?, ?, NOW())");
                    $stmtReport->bind_param("ssss", $penerimaWa['target'], $message, $resWa['results']['status'], $resWa['results']['message_id']);
                    $stmtReport->execute();
                    $stmtReport->close();
                    $res['steps'][] = 'WA konfirmasi terkirim + tercatat di report';
                } else {
                    $res['steps'][] = 'WA: gateway menjawab tanpa message_id (dianggap terkirim tak terverifikasi)';
                }
                }
            }
        } catch (Throwable $e) {
            $res['steps'][] = 'WA: error dilewati (' . $e->getMessage() . ')';
        }
    }

    // Tulis ringkasan MikroTik ke apply_note (menempel pada catatan DB yang
    // ditulis di dalam transaksi) agar hasil aktivasi — terutama kegagalan —
    // terlihat di tab Paylist admin dan tidak hilang bersama respons sesaat.
    if ($res['applied'] && $mtNote !== null) {
        try {
            $stmtN = $db->prepare("SELECT apply_note FROM qris_notif_log WHERE id = ?");
            $stmtN->bind_param('i', $logId);
            $stmtN->execute();
            $noteRow = $stmtN->get_result()->fetch_assoc();
            $stmtN->close();
            $noteBaru = mb_substr(trim((string)($noteRow['apply_note'] ?? '') . ' | ' . $mtNote), 0, 255);
            $updN = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ?");
            $updN->bind_param('si', $noteBaru, $logId);
            $updN->execute();
            $updN->close();
        } catch (Throwable $e) {
            $res['steps'][] = 'apply_note: gagal menulis ringkasan MikroTik (' . $e->getMessage() . ')';
        }
    }

    return $res;
}
