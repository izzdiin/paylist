<?php
require_once __DIR__ . '/c2_fence.php';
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
 * proformanya masih UNPAID; pemasukan dengan idtrx sama tidak dibuat ganda.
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
    // "Seleksi" yang akan direvalidasi di bawah kunci (perbaikan C2
    // review #8, P1 stale match binding): ketiga nilai ini dibaca TANPA
    // kunci; bila aktor re-match mengubah binding baris log di antara
    // baca ini dan kunci transaksi, nilai segar di bawah kunci akan
    // berbeda — dan apply WAJIB menolak, bukan mengklaim tagihan basi.
    $amountSel   = (int)$log['amount'];
    if (QRIS_APPLY_TEST_ONLY && !in_array($idPelanggan, QRIS_APPLY_TEST_CUSTOMERS, true)) {
        $res['steps'][] = 'dilewati: gerbang uji (hanya pelanggan uji)';
        return $res;
    }

    // --- Proforma yang ditunjuk pencocok ---
    $stmt = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, biaya_instalasi, diskon, total_tagihan, status FROM proforma WHERE id = ?");
    $stmt->bind_param('i', $proformaId);
    $stmt->execute();
    $prof = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$prof) {
        $res['steps'][] = 'proforma tidak ditemukan';
        return $res;
    }
    if ($prof['status'] !== 'UNPAID') {
        $res['steps'][] = 'dilewati: proforma sudah ' . $prof['status'];
        return $res;
    }
    $total = (float)$prof['total_tagihan'];

    // --- Pelanggan ---
    $stmt = $db->prepare("SELECT nama_pelanggan, no_hp, email, masa_aktif, username, status_pembayaran, router FROM pelanggan WHERE id_pelanggan = ?");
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
    $usernamePppoe  = $pel['username'];
    $routerPelanggan = $pel['router'];
    $layanan        = $prof['layanan'];
    // status_pembayaran + masa_aktif TIDAK dibaca di sini (perbaikan C2
    // review #9, P1 points race, 25 Nov 2026): keduanya dibaca ulang di
    // bawah kunci baris pelanggan di dalam transaksi, agar poin mengikuti
    // status SEBELUM pembayaran pada saat pelunasan (bukan status yang
    // bisa sudah berubah sejak baca pra-kunci ini) dan jatuhTempo
    // konsisten dengan masa_aktif segar. $statusLama / $masaAktifLama /
    // $masaAktifBaru / $tanggalExpired didefinisikan di blok kunci
    // pelanggan di bawah; penolakan binding basi keluar sebelum blok itu
    // dan tidak memakai keempatnya.

    // --- Kredensial MikroTik dari tabel router (baris router pelanggan) ---
    $router = null;
    $rq = $db->prepare("SELECT host, user, password FROM router WHERE router = ? LIMIT 1");
    $rq->bind_param('s', $routerPelanggan);
    $rq->execute();
    $router = $rq->get_result()->fetch_assoc();
    $rq->close();

    // Masa berlaku baru dihitung di bawah kunci pelanggan di dalam
    // transaksi (pola in.php: hari ini + (masa lama + 30) hari) — bukan
    // di sini, agar memakai masa_aktif segar (lihat blok kunci pelanggan).
    $tanggalBayar   = substr((string)$log['received_at'], 0, 10) ?: date('Y-m-d');
    $idtrxInv       = str_replace('PRO-', 'INV-', (string)$prof['idtrx']);

    // ============ TULIS DB (satu transaksi) ============
    $db->begin_transaction();
    c2_fence_check_commit();
    try {
        // Kunci baris log DULU (perbaikan C2 review #7, temuan lomba
        // F2-hookrace 24 Nov 2026): apply sebelumnya membaca baris log
        // tanpa kunci lalu baru menulisnya di akhir transaksi; bila
        // aktor re-match mengubah baris yang sama di tengah jalan
        // (stempel rematch_count), MariaDB membatalkan SELURUH
        // transaksi dengan ER_CHECKREAD (1020) "Record has changed
        // since last read in table 'qris_notif_log'" — tagihan batal
        // lunas padahal tidak ada yang kalah klaim, dan tidak ada aktor
        // yang mencoba lagi (semua sudah lewat dengan "transisi kalah").
        // Dengan kunci FOR UPDATE sejak awal, tidak ada modifikasi
        // antar-sela yang mungkin. Penjaga diperiksa ulang di bawah
        // kunci: apply kedua atas baris yang sama gagal di sini (bukan
        // di klaim) bila baris sudah diterapkan aktor lain.
        $lock = $db->prepare("SELECT amount, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, receipt_ref, source_pkg, raw_title, raw_text FROM qris_notif_log WHERE id = ? FOR UPDATE");
        $lock->bind_param('i', $logId);
        $lock->execute();
        $logKunci = $lock->get_result()->fetch_assoc();
        $lock->close();
        if (!$logKunci) {
            throw new RuntimeException('log tidak ditemukan (di bawah kunci)');
        }
        if ($logKunci['match_status'] !== 'matched' || $logKunci['applied_at'] !== null) {
            throw new RuntimeException('log sudah tidak matched / sudah diterapkan oleh proses lain');
        }

        // Revalidasi binding basi (perbaikan C2 review #8, P1 stale match
        // binding, 24 Nov 2026): penjaga review #7 di atas hanya memeriksa
        // match_status/applied_at — TIDAK memeriksa KE MANA baris ini
        // cocok. Bila aktor re-match mengubah matched_id_proforma /
        // matched_id_pelanggan di antara baca-seleksi dan kunci ini,
        // apply lama tetap mengklaim proforma BASI: klaim atomik di bawah
        // hanya gagal bila tagihan lama sudah PAID; bila masih UNPAID,
        // tagihan yang SALAH ikut lunas (celah yang ditunjukkan
        // re-review #8 atas klaim "known-safe edge" §13.5 desain).
        // Di bawah kunci, baca ulang binding segar dari baris log itu
        // sendiri dan TOLAK bila berbeda dengan seleksi — tanpa efek apa
        // pun (tanpa pelunasan, poin, WA, router). Penolakan dicatat di
        // apply_note lewat commit khusus catatan ini; match_status TIDAK
        // diubah — baris tetap matched ke binding segarnya dan tetap bisa
        // dilunasi aktor yang benar.
        $segarPelanggan = (int)$logKunci['matched_id_pelanggan'];
        $segarProforma  = (int)$logKunci['matched_id_proforma'];
        $segarAmount    = (int)$logKunci['amount'];
        $tolak = null;
        if ($segarProforma !== $proformaId || $segarPelanggan !== $idPelanggan || $segarAmount !== $amountSel) {
            $tolak = 'pilihan proforma ' . $proformaId . ' (pelanggan ' . $idPelanggan . ', Rp ' . $amountSel . ') tidak lagi cocok dengan log (proforma ' . $segarProforma . ', pelanggan ' . $segarPelanggan . ', Rp ' . $segarAmount . ')';
        }

        // Kunci baris tagihan KEDUA (urutan kunci seragam di semua
        // entrypoint: baris log dulu, lalu baris tagihan — tidak ada
        // entrypoint yang mengunci tagihan dulu lalu log, jadi tidak ada
        // siklus deadlock baru) dan revalidasi kelayakan + nominal dari
        // baris segar di bawah kuncinya sendiri: status masih UNPAID,
        // pelanggan cocok, dan nominal harapan (rumus matcher yang sama
        // dengan qris_match.php) sama dengan amount log. Ini menangkap
        // perubahan tagihan di antara seleksi dan kunci (mis. admin
        // mengubah total) yang tidak terlihat di binding log.
        $profSegar = null;
        if ($tolak === null) {
            $pf = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status FROM proforma WHERE id = ? FOR UPDATE");
            $pf->bind_param('i', $segarProforma);
            $pf->execute();
            $profSegar = $pf->get_result()->fetch_assoc();
            $pf->close();
            if (!$profSegar) {
                $tolak = 'proforma ' . $segarProforma . ' tidak ditemukan (di bawah kunci)';
            } elseif ($profSegar['status'] !== 'UNPAID') {
                $tolak = 'proforma ' . $segarProforma . ' sudah ' . $profSegar['status'];
            } elseif ((int)$profSegar['id_pelanggan'] !== $segarPelanggan) {
                $tolak = 'proforma ' . $segarProforma . ' milik pelanggan ' . $profSegar['id_pelanggan'] . ', bukan ' . $segarPelanggan;
            } elseif ($profSegar['kode_unik'] === null) {
                $tolak = 'proforma ' . $segarProforma . ' belum berkode unik';
            } else {
                if (!function_exists('qris_expected_nominal')) {
                    require_once __DIR__ . '/qris_match.php';
                }
                $nominalHarapan = qris_expected_nominal(qris_base_from_proforma_row($profSegar), (int)$profSegar['kode_unik']);
                if ($nominalHarapan !== $segarAmount) {
                    $tolak = 'nominal harapan proforma ' . $segarProforma . ' (Rp ' . $nominalHarapan . ') tidak sama dengan amount log (Rp ' . $segarAmount . ')';
                }
            }
        }

        if ($tolak !== null) {
            // Tolak TANPA efek bisnis: satu-satunya tulisan adalah
            // catatan penolakan di baris log, di dalam transaksi yang
            // sama dan di bawah kunci — agar tidak menimpa catatan apply
            // sukses aktor lain bila ditulis sesudah rollback.
            $noteTolak = mb_substr('ditolak (binding basi): ' . $tolak, 0, 255);
            $updN = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ?");
            $updN->bind_param('si', $noteTolak, $logId);
            $updN->execute();
            $updN->close();
            c2_fence_check_commit();
        $db->commit();
            $res['steps'][] = 'ditolak tanpa efek (binding basi): ' . $tolak;
            return $res;
        }

        // Klaim atomik referensi struk otoritatif (audit 7309698701
        // P1): satu referensi provider (mis. ShopeePay 'transaksi
        // <digit>') hanya boleh melunasi SATU tagihan, ditegakkan di
        // dalam transaksi ini — bukan hanya lookup matcher yang
        // berlomba dengan pelunasan log kembar. Klaim milik log lain
        // -> tolak tanpa efek bisnis (pola penolakan yang sama dengan
        // binding basi); rollback/penolakan melepaskan klaim parsial.
        $refKlaim = $logKunci['receipt_ref'] ?? null;
        if (($refKlaim === null || $refKlaim === '') && function_exists('qris_receipt_ref')) {
            $refKlaim = qris_receipt_ref((string)($logKunci['source_pkg'] ?? ''), (string)($logKunci['raw_title'] ?? ''), (string)($logKunci['raw_text'] ?? ''));
            if ($refKlaim !== null) {
                $upR = $db->prepare("UPDATE qris_notif_log SET receipt_ref = ? WHERE id = ? AND receipt_ref IS NULL");
                $upR->bind_param('si', $refKlaim, $logId);
                $upR->execute(); $upR->close();
            }
        }
        if ($refKlaim !== null && $refKlaim !== '' && function_exists('qris_claim_receipt_ref')) {
            [$refOk, $refErr] = qris_claim_receipt_ref($db, (string)$refKlaim, $logId);
            if (!$refOk) {
                $noteRef = mb_substr('ditolak (referensi struk ganda): ' . $refErr, 0, 255);
                $updR = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ?");
                $updR->bind_param('si', $noteRef, $logId);
                $updR->execute(); $updR->close();
                c2_fence_check_commit();
        $db->commit();
                $res['steps'][] = 'ditolak tanpa efek (referensi struk ganda): ' . $refErr;
                return $res;
            }
            $res['steps'][] = 'referensi struk ' . $refKlaim . ' terklaim untuk log ini';
        }

        // Nilai segar di bawah kunci dipakai ke bawah (bukan hasil baca
        // pra-kunci): total/idtrx/layanan proforma bisa berubah di
        // antara seleksi dan kunci.
        $prof = $profSegar;
        $total = (float)$profSegar['total_tagihan'];
        $idtrxInv = str_replace('PRO-', 'INV-', (string)$profSegar['idtrx']);
        $layanan = $profSegar['layanan'];

        // Kunci baris pelanggan KETIGA dan baca ulang status + masa_aktif
        // di bawah kuncinya (perbaikan C2 review #9, P1 points race,
        // 25 Nov 2026): status sebelumnya dibaca TANPA kunci sebelum
        // transaksi — bila status berubah di antara baca itu dan kunci
        // ini (mis. cron membalik UNPAID -> ISOLIR), poin diberikan dari
        // status BASI (10, bukan 5). Poin WAJIB mengikuti status SEBELUM
        // pembayaran; status yang dibaca di sini adalah status pada saat
        // pelunasan, sebelum UPDATE di bawah mengubahnya ke PAID.
        // Masa_aktif dibaca ulang dari baris yang sama agar jatuhTempo
        // konsisten dengan masa_aktif sesudah UPDATE relatif (+30).
        // Status PAID tidak ditolak di sini: pelanggan bisa sah melunasi
        // proforma kedua selagi statusnya sudah PAID dari proforma
        // pertama — beriPoinPembayaran mengembalikan 0 untuk PAID.
        //
        // Urutan kunci: log -> proforma -> pelanggan — seragam di semua
        // situs apply. Tidak ada entrypoint C2 lain yang mengunci
        // pelanggan (re-match: log saja; matcher: tanpa kunci; hook
        // kode-birth: log saja; klaim kode-birth: tagihan saja,
        // autocommit). Satu-satunya inversi yang diketahui ada di luar
        // C2: task/servicechange.php mengunci pelanggan dulu lalu
        // proforma dalam satu transaksi — inversi itu SUDAH ADA sebelum
        // perbaikan ini (apply lama sudah mengunci pelanggan lewat
        // UPDATE-nya sambil memegang kunci proforma); perbaikan ini
        // TIDAK mengubah urutan kunci, hanya memajukan akuisisi kunci
        // pelanggan. Tabrakan dengan servicechange (operator mengubah
        // layanan pelanggan yang sama persis saat QRIS-nya dilunasi)
        // berakhir 1213 -> rollback -> applied=false, baris tetap
        // matched + bisa dicocokkan ulang (jalur yang sama dengan 1205).
        $pl = $db->prepare("SELECT status_pembayaran, masa_aktif FROM pelanggan WHERE id_pelanggan = ? FOR UPDATE");
        $pl->bind_param('i', $idPelanggan);
        $pl->execute();
        $pelSegar = $pl->get_result()->fetch_assoc();
        $pl->close();
        if (!$pelSegar) {
            throw new RuntimeException('pelanggan tidak ditemukan (di bawah kunci)');
        }
        $statusLama    = $pelSegar['status_pembayaran'];
        $masaAktifLama = (int)$pelSegar['masa_aktif'];
        $masaAktifBaru = $masaAktifLama + 30;
        $dtSegar = new DateTime();
        $dtSegar->modify("+{$masaAktifBaru} days");
        $tanggalExpired = $dtSegar->format('Y-m-d');

        $upd = $db->prepare("UPDATE proforma SET status = 'PAID', tanggal_bayar = NOW() WHERE id = ? AND status = 'UNPAID'");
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
        $updP = $db->prepare("UPDATE pelanggan SET status_pembayaran = 'PAID', jatuhTempo = ?, masa_aktif = COALESCE(masa_aktif, 0) + 30, wa = NULL, email_flag = NULL WHERE id_pelanggan = ?");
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

        c2_fence_check_commit();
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

    // Email struk (pola in.php, nominal = total_tagihan).
    if (!empty($emailPelanggan)) {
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
                    @sendEmailZoho($db, $emailPelanggan, $namaPelanggan, $subject, $htmlEmail);
                    $res['steps'][] = 'email struk dikirim ke pelanggan';
                }
            }
        } catch (Throwable $e) {
            $res['steps'][] = 'email: error dilewati (' . $e->getMessage() . ')';
        }
    }

    // WhatsApp ke pelanggan (pola in.php persis) + catat ke report.
    if (!empty($noHp)) {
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
                $curl = curl_init();
                curl_setopt_array($curl, [
                    CURLOPT_URL            => 'https://wa.netter.my.id/send/image',
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST           => true,
                    CURLOPT_HTTPHEADER     => getWaHeaders(),
                    CURLOPT_POSTFIELDS     => [
                        'phone'        => $noHp,
                        'caption'      => $message,
                        'image_url'    => $imageUrl,
                        'view_once'    => 'false',
                        'compress'     => 'false',
                        'duration'     => '0',
                        'is_forwarded' => 'false',
                    ],
                ]);
                $response = curl_exec($curl);
                // (curl_close dihapus: no-op sejak PHP 8.0, deprecated di 8.5; handle cURL dilepas otomatis.)
                $resWa = json_decode((string)$response, true);
                if (isset($resWa['results']['status'], $resWa['results']['message_id'])) {
                    $stmtReport = $db->prepare("INSERT INTO report(target, message, status, message_id, timestamp) VALUES (?, ?, ?, ?, NOW())");
                    $stmtReport->bind_param("ssss", $noHp, $message, $resWa['results']['status'], $resWa['results']['message_id']);
                    $stmtReport->execute();
                    $stmtReport->close();
                    $res['steps'][] = 'WA konfirmasi terkirim + tercatat di report';
                } else {
                    $res['steps'][] = 'WA: gateway menjawab tanpa message_id (dianggap terkirim tak terverifikasi)';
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
