<?php
require_once __DIR__ . '/c2_fence.php';
require_once __DIR__ . '/effect_outbox.php';
require_once __DIR__ . '/first_delivery_guard.php'; // Audit88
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
 * proformanya masih UNPAID/PENDING/EXPIRED berkode unik (Audit54/Audit55,
 * 14 Des 2026: PENDING/EXPIRED dari kanal callback Midtrans/Tripay ikut
 * dilunasi; klaim atomik
 * UPDATE ... status IN ('UNPAID','PENDING','EXPIRED') + re-read binding/nominal
 * di bawah kunci adalah serialisasi lintas kanal — kanal pertama yang
 * mengubah proforma ke PAID menang, berikutnya kalah tanpa kredit
 * kedua); pemasukan dengan idtrx sama tidak dibuat ganda.
 *
 * GERBANG UJI: selama QRIS_APPLY_TEST_ONLY bernilai true, hanya pelanggan
 * dalam QRIS_APPLY_TEST_CUSTOMERS yang diproses. Ubah ke false untuk
 * mengaktifkan bagi semua pelanggan (butuh persetujuan user).
 */

define('QRIS_APPLY_TEST_ONLY', false);
define('QRIS_APPLY_TEST_CUSTOMERS', [11000026]);

require_once __DIR__ . '/../functions/poin.php';
require_once __DIR__ . '/../functions/kontak.php';

// $spentReleaseEvidenceKey: hanya diisi jalur pelepasan operator
// (force-match / resolve tertaut) sesudah ikatan bukti unik tercatat;
// jalur otomatis (notify/rematch) selalu null dan tunduk klaim spent
// dasar. Apply memverifikasi ikatan bukti di DB sebelum melepas.
// Audit57: retry transaksi utuh maks 3x untuk deadlock 1213 /
// lock-wait 1205 / 1020 (lomba callback lintas tagihan: apply
// memegang log->proforma lalu insert klaim spent menunggu callback,
// callback memegang proforma lain lalu klaim yang sama). Idempoten:
// percobaan gagal rollback penuh, klaim menilai ulang keadaan segar.
function qris_apply_payment(mysqli $db, int $logId, $spentReleaseEvidenceKey = null): array
{
    $res = null;
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $res = qris_apply_payment_once($db, $logId, $spentReleaseEvidenceKey);
        if (!empty($res['applied'])) { $res['attempts'] = $attempt; return $res; }
        $steps = implode(' ', array_map('strval', $res['steps'] ?? []));
        $deadlock = stripos($steps, 'Deadlock found') !== false
            || stripos($steps, 'Lock wait timeout') !== false
            || stripos($steps, 'Record has changed') !== false
            || strpos($steps, 'deadlock-1213') !== false
            || strpos($steps, 'deadlock-1205') !== false;
        if (!$deadlock) { $res['attempts'] = $attempt; return $res; }
        if ($attempt < 3) usleep((int)(50000 * $attempt + random_int(0, 50000)));
    }
    $res['attempts'] = 3;
    $res['held'] = true;
    return $res;
}
function qris_apply_payment_once(mysqli $db, int $logId, $spentReleaseEvidenceKey = null): array
{
    $db->query("SET @paylist_writer_version = 2"); // Audit57 fenced rollback: writer generasi 2 (klaim/tombstone-aware)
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
    if (!in_array($prof['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true)) {
        $res['steps'][] = 'dilewati: proforma sudah ' . $prof['status'];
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
    // Audit41 P1 timezone: received_at tersimpan zona DB (UTC di
    // deV2); tanggal ledger = tanggal Asia/Jakarta dari instanta
    // itu, bukan substr tanggal UTC (00:01 WIB tercatat hari
    // sebelumnya bila memakai tanggal UTC).
    $tanggalBayar = date('Y-m-d');
    if (!empty($log['received_at'])) {
        try {
            $tanggalBayar = (new DateTimeImmutable((string)$log['received_at'], new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('Y-m-d');
        } catch (Throwable $e) {
            $tanggalBayar = substr((string)$log['received_at'], 0, 10) ?: date('Y-m-d');
        }
    }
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
        $lock = $db->prepare("SELECT amount, match_status, matched_id_pelanggan, matched_id_proforma, applied_at, receipt_ref, source_pkg, raw_title, raw_text, notif_time, received_at FROM qris_notif_log WHERE id = ? FOR UPDATE");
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
        // baris segar di bawah kuncinya sendiri: status masih
        // UNPAID/PENDING/EXPIRED berkode (Audit54/Audit55),
        // pelanggan cocok, dan nominal harapan (rumus matcher yang sama
        // dengan qris_match.php) sama dengan amount log. Ini menangkap
        // perubahan tagihan di antara seleksi dan kunci (mis. admin
        // mengubah total) yang tidak terlihat di binding log.
        $profSegar = null;
        if ($tolak === null) {
            $pf = $db->prepare("SELECT id, idtrx, id_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik, status, expired_at, code_retired_at, router, tanggal_terbit, (SELECT MIN(pay.waktu) FROM payment pay WHERE pay.idtrx = REPLACE(proforma.idtrx, 'PRO-', 'INV-')) AS a56_birth FROM proforma WHERE id = ? FOR UPDATE");
            $pf->bind_param('i', $segarProforma);
            $pf->execute();
            $profSegar = $pf->get_result()->fetch_assoc();
            $pf->close();
            if (!$profSegar) {
                $tolak = 'proforma ' . $segarProforma . ' tidak ditemukan (di bawah kunci)';
            } elseif (!in_array($profSegar['status'], ['UNPAID', 'PENDING', 'EXPIRED'], true)) {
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
                } elseif ($spentReleaseEvidenceKey === null || (string)$spentReleaseEvidenceKey === '') {
                    // Audit57 P0 temporal di bawah kunci baris: binding
                    // matched lama (termasuk lahir di bawah toleransi
                    // audit56) tidak auto-settle bila kandidat/generasi
                    // alokasi lahir sesudah event atau urutannya tak
                    // pasti. Evidence key operator = klaim historis.
                    if (!function_exists('qris_a57_temporal_classify')) {
                        require_once __DIR__ . '/qris_match.php';
                    }
                    try {
                        [$a57Cls, $a57Reason] = qris_a57_temporal_classify($db, $logKunci, $profSegar, $segarAmount);
                    } catch (Throwable $e) {
                        $a57Cls = 'uncertain';
                        $a57Reason = 'urutan temporal tak pasti: ledger generasi alokasi tidak dapat diperiksa (' . get_class($e) . ')';
                    }
                    if ($a57Cls !== 'eligible') {
                        $tolak = 'karantina temporal: ' . $a57Reason . ' (proforma ' . $segarProforma . ') — pelunasan otomatis ditahan untuk tinjauan operator; lepas hanya force-match berbukti independen';
                    }
                    // Audit56 D36 gerbang retensi di bawah kunci baris
                    // (clock + kebijakan sama dengan matcher/alokator).
                    // Jalur operator berbukti (evidence key terisi,
                    // diverifikasi di bawah) adalah jalan karantina;
                    // jalur otomatis tidak auto-settle EXPIRED di luar
                    // retensi/retired atau nominal bertombstone lain.
                    $d36TombA = qris_d36_tombstone_nominals($db);
                    if ($tolak === null && (!qris_d36_row_eligible($db, $profSegar)
                        || (isset($d36TombA[$segarAmount]) && $d36TombA[$segarAmount] !== $segarProforma))) {
                        $tolak = 'karantina D36: proforma ' . $segarProforma . ' EXPIRED di luar retensi/retired atau nominal bertombstone — pelunasan otomatis ditahan untuk tinjauan operator';
                    }
                }
            }
        }

        if ($tolak !== null) {
            // Tolak TANPA efek bisnis: satu-satunya tulisan adalah
            // catatan penolakan di baris log, di dalam transaksi yang
            // sama dan di bawah kunci — agar tidak menimpa catatan apply
            // sukses aktor lain bila ditulis sesudah rollback.
            $noteTolak = mb_substr('ditolak (binding basi): ' . $tolak, 0, 255);
            // Audit57: karantina temporal terlihat sebagai logged
            // (binding dipertahankan sebagai bukti), bukan matched.
            $updN = (strpos($tolak, 'karantina temporal:') === 0)
                ? $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', apply_note = ? WHERE id = ? AND applied_at IS NULL")
                : $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ?");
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
        // Audit34: perlindungan wajib — TIDAK ada fallback diam-diam.
        // Bila fungsi klaim hilang (mis. qris_match.php belum dimuat),
        // muat dulu berkasnya; bila tetap hilang, pelunasan DITOLAK
        // tanpa efek (fail-closed), bukan dilewati diam-diam.
        if (!function_exists('qris_receipt_ref') || !function_exists('qris_claim_receipt_ref')) {
            require_once __DIR__ . '/qris_match.php';
        }
        if (!function_exists('qris_receipt_ref') || !function_exists('qris_claim_receipt_ref')) {
            $noteFc = mb_substr('ditolak (lapisan klaim-resi tidak tersedia): fungsi klaim hilang — pelunasan ditahan, periksa manual', 0, 255);
            $updF = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ?");
            $updF->bind_param('si', $noteFc, $logId);
            $updF->execute(); $updF->close();
            c2_fence_check_commit();
            $db->commit();
            $res['steps'][] = 'ditolak tanpa efek (lapisan klaim-resi tidak tersedia)';
            return $res;
        }
        if ($refKlaim === null || $refKlaim === '') {
            $refKlaim = qris_receipt_ref((string)($logKunci['source_pkg'] ?? ''), (string)($logKunci['raw_title'] ?? ''), (string)($logKunci['raw_text'] ?? ''));
            if ($refKlaim !== null) {
                $upR = $db->prepare("UPDATE qris_notif_log SET receipt_ref = ? WHERE id = ? AND receipt_ref IS NULL");
                $upR->bind_param('si', $refKlaim, $logId);
                $upR->execute(); $upR->close();
            }
        }
        if ($refKlaim !== null && $refKlaim !== '') {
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

        // Rekonsiliasi ledger manual Audit38 (penegak di apply,
        // sesudah klaim resi, sebelum klaim spent): event yang
        // cocok dengan pemasukan manual baru-baru ini (nominal
        // persis / harapan proforma manual / pelanggan+dasar
        // kandidat) TIDAK melunasi otomatis. Karantina logged +
        // suspected + catatan menyebut idtrx manual (tanpa silent
        // drop). Satu-satunya lepas: pelepasan operator yang ikatan
        // buktinya terverifikasi untuk log+proforma ini.
        if (!function_exists('qris_manual_ledger_hold')) {
            require_once __DIR__ . '/qris_match.php';
        }
        if (!function_exists('qris_manual_ledger_hold')) {
            $noteFm = mb_substr('ditolak (lapisan ledger manual tidak tersedia): fungsi hilang — pelunasan ditahan, periksa manual', 0, 255);
            $updFm = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ?");
            $updFm->bind_param('si', $noteFm, $logId);
            $updFm->execute(); $updFm->close();
            c2_fence_check_commit();
            $db->commit();
            $res['steps'][] = 'ditolak tanpa efek (lapisan ledger manual tidak tersedia); baris dikarantina';
            $res['quarantined'] = true;
            return $res;
        }
        $manualHoldA = qris_manual_ledger_hold($db, $segarAmount, $segarPelanggan, qris_base_from_proforma_row($profSegar), str_replace('PRO-', 'INV-', (string)$profSegar['idtrx']));
        if ($manualHoldA !== null) {
            $manualReleased = false;
            if ($spentReleaseEvidenceKey !== null && (string)$spentReleaseEvidenceKey !== '') {
                $evKeyM = (string)$spentReleaseEvidenceKey;
                $evQM = $db->prepare("SELECT log_id, target_id FROM qris_evidence_bindings WHERE evidence_key = ? LIMIT 1");
                $evQM->bind_param('s', $evKeyM);
                $evQM->execute();
                $evRowM = $evQM->get_result()->fetch_assoc();
                $evQM->close();
                $manualReleased = $evRowM && (int)$evRowM['log_id'] === $logId && (int)$evRowM['target_id'] === $segarProforma;
            }
            if (!$manualReleased) {
                // Audit41: klaim karantina durable ditanam DI DALAM
                // transaksi penolakan ini (commit bersama catatan
                // karantina); gagal tanam = rollback fail-closed.
                if (function_exists('qris_legacy_quarantine_plant')) {
                    qris_legacy_quarantine_plant($db, $logId, $segarAmount, $manualHoldA);
                }
                $noteMan = mb_substr('karantina ambiguitas legacy: diduga pembayaran sama dengan ledger manual ' . $manualHoldA['idtrx'] . ' (' . $manualHoldA['tanggal_pembayaran'] . ', kelas ' . $manualHoldA['match_kind'] . ', account ' . ($manualHoldA['account'] ?? '') . ') — settlement otomatis ditolak; lepas hanya dengan bukti independen', 0, 255);
                $updMan = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ?");
                $updMan->bind_param('si', $noteMan, $logId);
                $updMan->execute(); $updMan->close();
                c2_fence_check_commit();
                $db->commit();
                $res['steps'][] = 'ditolak tanpa efek (ledger manual ' . $manualHoldA['idtrx'] . '); baris dikarantina';
                $res['quarantined'] = true;
                $res['manual_ledger'] = $manualHoldA;
                return $res;
            }
            // Audit41: pelepasan atomik — klaim karantina ditandai
            // released terikat hash bukti DI DALAM transaksi
            // settlement ini; rollback settlement membatalkan
            // pelepasan, commit mengesahkan keduanya bersama.
            if (function_exists('qris_legacy_quarantine_plant')) {
                qris_legacy_quarantine_plant($db, $logId, $segarAmount, $manualHoldA);
            }
            if (function_exists('qris_legacy_quarantine_release')) {
                qris_legacy_quarantine_release($db, $logId, (string)$spentReleaseEvidenceKey);
            }
            $res['steps'][] = 'karantina ambiguitas legacy ' . $manualHoldA['idtrx'] . ' dilepas operator dengan bukti terikat (klaim released atomik)';
        }

        // Klaim spent durable Audit37 (P0 D20 lanjutan): insert atomik
        // (account, amount) di transaksi pelunasan ini — penegak
        // terhadap dua log berbeda yang sama-sama matched sebelum
        // commit, mutasi judul/teks, referensi muncul/hilang, dan
        // log pemenang yang kelak dihapus/dibalik/ter-retensi.
        // Pemilik lain + tanpa pelepasan operator berbukti =
        // karantina (logged + suspected, catatan menyebut pemilik
        // klaim), tanpa efek bisnis dan tanpa silent drop.
        if (!function_exists('qris_claim_spent') || !function_exists('qris_spent_account')) {
            require_once __DIR__ . '/qris_match.php';
        }
        if (!function_exists('qris_claim_spent') || !function_exists('qris_spent_account')) {
            $noteFc2 = mb_substr('ditolak (lapisan klaim spent tidak tersedia): fungsi klaim hilang — pelunasan ditahan, periksa manual', 0, 255);
            $updF2 = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ?");
            $updF2->bind_param('si', $noteFc2, $logId);
            $updF2->execute(); $updF2->close();
            c2_fence_check_commit();
            $db->commit();
            $res['steps'][] = 'ditolak tanpa efek (lapisan klaim spent tidak tersedia); baris dikarantina';
            $res['quarantined'] = true;
            return $res;
        }
        $spentAccount = qris_spent_account();
        $fpHash = qris_spent_fingerprint_hash($segarAmount, (string)($logKunci['raw_title'] ?? ''), (string)($logKunci['raw_text'] ?? ''));
        [$spentOk, $spentErr, $spentOwner] = qris_claim_spent($db, $spentAccount, $segarAmount, $logId, $segarProforma, $fpHash, ($refKlaim !== null && $refKlaim !== '') ? (string)$refKlaim : null);
        if (!$spentOk && $spentReleaseEvidenceKey !== null && (string)$spentReleaseEvidenceKey !== '') {
            // Pelepasan operator: ikatan bukti WAJIB ada untuk log +
            // proforma ini (bukan sekadar parameter pemanggil), lalu
            // klaim pelepasan terikat bukti itu yang ditanam.
            $evKey = (string)$spentReleaseEvidenceKey;
            $evQ = $db->prepare("SELECT log_id, target_id FROM qris_evidence_bindings WHERE evidence_key = ? LIMIT 1");
            $evQ->bind_param('s', $evKey);
            $evQ->execute();
            $evRow = $evQ->get_result()->fetch_assoc();
            $evQ->close();
            if ($evRow && (int)$evRow['log_id'] === $logId && (int)$evRow['target_id'] === $segarProforma) {
                [$spentOk, $spentErr, $spentOwner] = qris_claim_spent($db, $spentAccount, $segarAmount, $logId, $segarProforma, $fpHash, ($refKlaim !== null && $refKlaim !== '') ? (string)$refKlaim : null, $evKey);
                if ($spentOk) {
                    $res['steps'][] = 'klaim spent dilepas operator dengan bukti terikat (klaim pelepasan tertanam)';
                }
            } else {
                $spentErr = 'pelepasan klaim spent ditolak: ikatan bukti tidak ditemukan untuk log/proforma ini';
            }
        }
        if (!$spentOk) {
            $noteSpent = mb_substr('diduga pembayaran ganda (klaim spent durable): ' . (string)$spentErr . ' — ditahan untuk tinjauan operator; lepas hanya dengan bukti independen', 0, 255);
            $updS = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', matched_id_pelanggan = NULL, matched_id_proforma = NULL, apply_note = ? WHERE id = ?");
            $updS->bind_param('si', $noteSpent, $logId);
            $updS->execute(); $updS->close();
            c2_fence_check_commit();
            $db->commit();
            $res['steps'][] = 'ditolak tanpa efek (klaim spent): ' . (string)$spentErr . '; baris dikarantina';
            $res['quarantined'] = true;
            $res['spent_owner'] = (int)$spentOwner;
            return $res;
        }
        $res['steps'][] = 'klaim spent nominal Rp ' . $segarAmount . ' terklaim untuk log ini';

        // Audit56: klaim per-event durable atomik di transaksi yang
        // sama (sesudah klaim spent nominal, sebelum klaim proforma).
        // Event yang sama tidak pernah melunasi tagihan kedua walau
        // dedupe_key berubah atau baris log di-rebind; konflik =
        // tolak tanpa efek + karantina terlihat. Pelepasan operator
        // memakai bukti terikat yang sama dengan klaim spent.
        if (!function_exists('qris_claim_event')) {
            require_once __DIR__ . '/qris_match.php';
        }
        if (!function_exists('qris_claim_event')) {
            $noteFc3 = mb_substr('ditolak (lapisan klaim per-event tidak tersedia): fungsi klaim hilang — pelunasan ditahan, periksa manual', 0, 255);
            // Audit56 regresi: rollback dulu agar klaim spent/resi yang
            // baru ditanam transaksi ini tidak ikut persisten pada
            // penolakan; catatan karantina ditulis transaksi baru.
            $db->rollback();
            $db->begin_transaction();
            $updF3 = $db->prepare("UPDATE qris_notif_log SET apply_note = ? WHERE id = ? AND applied_at IS NULL");
            $updF3->bind_param('si', $noteFc3, $logId);
            $updF3->execute(); $updF3->close();
            c2_fence_check_commit();
            $db->commit();
            $res['steps'][] = 'ditolak tanpa efek (lapisan klaim per-event tidak tersedia); baris dikarantina';
            return $res;
        }
        try {
            [$evOk, $evErr, $evOwner] = qris_claim_event($db, $logId, $segarAmount, (string)($logKunci['raw_title'] ?? ''), (string)($logKunci['raw_text'] ?? ''), (string)($logKunci['notif_time'] ?? ''), ($refKlaim !== null && $refKlaim !== '') ? (string)$refKlaim : null, $segarProforma, $spentReleaseEvidenceKey);
        } catch (Throwable $e) {
            $evOk = false; $evOwner = 0;
            $evErr = 'klaim per-event tidak dapat ditanam (' . get_class($e) . ') — pelunasan ditahan fail-closed';
        }
        if (!$evOk) {
            $noteEv = mb_substr('diduga retarget/bayar ganda (klaim per-event durable): ' . (string)$evErr, 0, 255);
            // Audit56 regresi: rollback dulu agar klaim spent/resi yang
            // baru ditanam transaksi ini tidak ikut persisten pada
            // penolakan event-claim (sebelumnya commit karantina
            // mengesahkan klaim spent log yang ditolak, memblokir
            // nominal untuk pembayaran sah berikutnya). Klaim lama
            // yang sudah commit tidak terpengaruh rollback.
            $db->rollback();
            $db->begin_transaction();
            $updEv = $db->prepare("UPDATE qris_notif_log SET match_status = 'logged', apply_note = ? WHERE id = ? AND applied_at IS NULL");
            $updEv->bind_param('si', $noteEv, $logId);
            $updEv->execute(); $updEv->close();
            c2_fence_check_commit();
            $db->commit();
            $res['steps'][] = 'ditolak tanpa efek (klaim per-event): ' . (string)$evErr . '; baris dikarantina';
            $res['event_owner'] = (int)$evOwner;
            return $res;
        }
        $res['steps'][] = 'klaim per-event terklaim untuk log ini';

        // Audit89: jalur operator wajib mengonsumsi ikatan
        // pelepasan + memvalidasi tuple durabel fase 'applying' di
        // transaksi settlement ini (mirror paylist_apply audit84
        // C3). Tanpa ini operasi tuple tetap 'bound' sesudah
        // kredit: retry idempoten dan closure lintas-host gagal
        // terbukti. Jalur otomatis (tanpa evidence key) tidak
        // menyentuh tuple.
        $tuple89 = null;
        if ($spentReleaseEvidenceKey !== null && (string)$spentReleaseEvidenceKey !== '') {
            if (!function_exists('qris_release_tuple_validate')) {
                require_once __DIR__ . '/qris_match.php';
            }
            $idtrxInv89 = str_replace('PRO-', 'INV-', (string)$profSegar['idtrx']);
            $updC89 = $db->prepare("UPDATE qris_manual_releases SET consumed_at = NOW(), idtrx = ? WHERE log_id = ? AND payment_id = ? AND consumed_at IS NULL");
            $updC89->bind_param('sii', $idtrxInv89, $logId, $segarProforma);
            $updC89->execute();
            $consumed89 = $updC89->affected_rows === 1;
            $updC89->close();
            if (!$consumed89) {
                $rel89 = qris_manual_release_row($db, $logId);
                if (!$rel89 || $rel89['consumed_at'] === null
                    || (string)($rel89['idtrx'] ?? '') !== $idtrxInv89) {
                    throw new RuntimeException('klaim spent: ikatan pelepasan manual tidak dapat dikonsumsi untuk ledger ini — pelunasan ditahan');
                }
            }
            [$tupleOk89, $tupleNote89, $tuple89] = qris_release_tuple_validate($db, $logId,
                ['payment_id' => $segarProforma, 'target' => (string)$segarPelanggan,
                 'amount' => $segarAmount], 'applying', true);
            if (!$tupleOk89) {
                throw new RuntimeException('klaim spent: ' . $tupleNote89);
            }
            $res['steps'][] = 'tuple pelepasan operator tervalidasi (applying), ikatan terkonsumsi';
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
        // Urutan kunci: log -> proforma -> klaim spent -> pelanggan —
        // seragam dengan manual finance/in.php Audit41 (operation ->
        // proforma -> klaim -> pelanggan); tidak ada jalur yang
        // mengunci pelanggan sebelum proforma/klaim. Tidak ada entrypoint C2 lain yang mengunci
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

        // Klaim atomik lintas kanal (Audit54): predikat status terbuka
        // yang sama dengan kandidat matcher. Callback/manual yang sudah
        // mengubah baris ini ke PAID membuat affected_rows 0 di sini
        // (atau tertangkap re-read di bawah kunci di atas) — tanpa
        // pemasukan/poin/masa kedua.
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

        // Audit89: catatan tuple dipertahankan persis melewati
        // settlement jalur operator; tuple settled dalam transaksi
        // yang sama dengan kredit/outbox/applied (mirror
        // paylist_apply). Jalur otomatis memakai catatan generik.
        $note = $tuple89 !== null
            ? qris_release_tuple_note_from($tuple89)
            : mb_substr('ok: proforma ' . $proformaId . ' PAID; pemasukan ' . $idtrxInv, 0, 255);
        $updL = $db->prepare("UPDATE qris_notif_log SET applied_at = NOW(), apply_note = ? WHERE id = ? AND applied_at IS NULL AND match_status = 'matched' AND matched_id_proforma = ? AND matched_id_pelanggan = ?");
        $updL->bind_param('siii', $note, $logId, $proformaId, $idPelanggan);
        $updL->execute();
        $appliedRows89 = $updL->affected_rows;
        $updL->close();
        if ($appliedRows89 !== 1) {
            throw new RuntimeException('penanda applied kalah konkuren — pelunasan dibatalkan');
        }
        if ($tuple89 !== null) {
            qris_release_tuple_settle($db, $tuple89, $idtrxInv);
            $res['steps'][] = 'tuple pelepasan operator settled atomik';
        }


        // D16 outbox transaksional: INSERT efek di transaksi yang sama
        // dengan pelunasan + applied_at. Duplikat kunci
        // unik (log_id, kind) = no-op; error insert lain melempar -> rollback.
        // Payload tanpa password router/gateway.
        if ($router && !empty($router['host'])) {
            // A34-MT: provisioning (desired state + generation) dibuat
            // DALAM transaksi yang sama, SEBELUM enqueue — generation
            // dihitung di bawah kunci baris pelanggan yang sudah
            // dipegang transaksi ini. Gagal di sini -> rollback
            // (pelunasan batal, seperti gagal enqueue outbox).
            [$provIdA34, $provGenA34] = qris_mikrotik_prov_create($db, $logId, $idPelanggan, (string)$usernamePppoe, $layanan, (string)$routerPelanggan, 'qris');
            qris_effect_enqueue($db, $logId, 'mikrotik', [
                'username' => (string)$usernamePppoe,
                'id_pelanggan' => $idPelanggan,
                'nama_pelanggan' => $namaPelanggan,
                'layanan' => $layanan,
                'router' => (string)$routerPelanggan,
                'status_lama' => (string)$statusLama,
                'provisioning_id' => $provIdA34,
                'generation' => $provGenA34,
            ]);
        }
        // Struk ke 2 penerima: satu baris outbox per alamat/nomor.
        foreach (kontak_daftar_email($pel) as $penerimaEmail) {
            qris_effect_enqueue($db, $logId, 'email', [
                'email' => $penerimaEmail['target'],
                'id_pelanggan' => $idPelanggan,
                'nama_pelanggan' => $namaPelanggan,
                'layanan' => $layanan,
                'total' => $total,
                'expired' => $tanggalExpired,
                'idtrx' => $idtrxInv,
            ]);
        }
        if (!empty(kontak_daftar_wa($pel))) {
            $message = "*Pelanggan Yth*,\n\n"
                . "Pembayaran tagihan kamu sudah kami terima, berikut detail layanan kamu saat ini:\n\n"
                . "*ID:* $idPelanggan\n"
                . "*Nama:* $namaPelanggan\n"
                . "*Layanan:* $layanan\n"
                . "*Berlaku Sampai:* $tanggalExpired\n\n"
                . "Demikian informasi yang dapat kami sampaikan.\n\n"
                . "Salam";
            foreach (kontak_daftar_wa($pel) as $penerimaWa) {
                qris_effect_enqueue($db, $logId, 'wa', ['phone' => $penerimaWa['target'], 'message' => $message]);
            }
        }

        c2_fence_check_commit();
        // Audit91-composed: commit EKONOMI lewat helper otoritas
        // bila otoritas aktif — ack hilang sesudah commit ekonomi
        // = UNKNOWN applied=null, bukan klaim rollback. Jalur web
        // otomatis tanpa otoritas tetap commit biasa.
        if (function_exists('paylist_release_authority_active')
            && paylist_release_authority_active()
            && function_exists('paylist_release_authority_commit')) {
            paylist_release_authority_commit($db);
        } else {
            $db->commit();
        }
        $res['applied'] = true;
    } catch (Throwable $e) {
        if (class_exists('PaylistCommitUnknownException')
            && $e instanceof PaylistCommitUnknownException) {
            $res['applied'] = null;
            $res['commit_status'] = 'UNKNOWN';
            $res['authority_decision'] = 'UNKNOWN_COMMIT';
            $res['note'] = 'UNKNOWN commit ekonomi: ' . $e->getMessage();
            $res['steps'][] = 'UNKNOWN commit ekonomi, ack hilang — rekonsiliasi tuple persis wajib';
            return $res;
        }
        $db->rollback();
        $res['steps'][] = 'GAGAL transaksi, rollback: ' . $e->getMessage();
        return $res;
    }

    // Efek luar sudah diantrikan di dalam transaksi; tidak ada I/O
    // luar di jalur notify (D16). Worker: bayarQR/effect_worker.php.
    $res['steps'][] = 'efek luar diantrikan ke qris_effect_outbox';

    return $res;
}
