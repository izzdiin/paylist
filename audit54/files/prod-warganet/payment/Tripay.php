<?php
class Tripay {
    protected $api_PKey;
    protected $api_Key;
    protected $dbH;
    protected $field_status = 'status';
    protected $field_kodetrans = 'idtrx';
    protected $tabel_trans = 'payment';

    public $URL_channelPs = 'https://tripay.co.id/api-sandbox/payment/channel';
    public $URL_channelPp = 'https://tripay.co.id/api/payment/channel';
    public $URL_channelMs = 'https://tripay.co.id/api-sandbox/merchant/payment-channel';
    public $URL_channelMp = 'https://tripay.co.id/api/merchant/payment-channel';
    public $URL_calcMs = 'https://tripay.co.id/api-sandbox/merchant/fee-calculator';
    public $URL_calcMp = 'https://tripay.co.id/api/merchant/fee-calculator';
    public $URL_transMs = 'https://tripay.co.id/api/transaction/create';
    public $URL_transMp = 'https://tripay.co.id/api/transaction/create';
    public $URL_transOpenMs = '';
    public $URL_transOpenMp = 'https://tripay.co.id/api/transaction/open-payment/create';
    public $URL_transDetailMs = 'https://tripay.co.id/api-sandbox/transaction/detail';
    public $URL_transDetailMp = 'https://tripay.co.id/api/transaction/detail';
    public $URL_transDetailOpenMs = '';
    public $URL_transDetailOpenMp = 'https://tripay.co.id/api/transaction/open-payment/';
    public $URL_transPembOpenMs = '';
    public $URL_transPembOpenMp = 'https://tripay.co.id/api/transaction/open-payment/';

    public function __construct() {
        include '../db_config.php'; // Sertakan file db_config.php
        $this->dbH = $conn; // Gunakan variabel koneksi dari db_config.php
        
        $query = "SELECT privateKey, apiKey FROM tripay LIMIT 1";
        $result = $this->dbH->query($query);
        
        if ($result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $this->api_PKey = $row['privateKey'];
            $this->api_Key = $row['apiKey'];
        } else {
            exit('Kunci API tidak ditemukan dalam database.');
        }
    }

    private function checkKey() {
        if ($this->api_PKey === null || $this->api_PKey === '' || $this->api_Key === null || $this->api_Key === '') {
            exit('Mohon isikan data private dan api key anda');
        } else {
            return true;
        }
    }

    private function dQuery($merchantH = null, $statusH = null) {
        $this->checkKey();
        if ($merchantH === null || $merchantH === '' || $statusH === null || $statusH === '' || $this->field_status === null || $this->field_status === '' || $this->field_kodetrans === null || $this->field_kodetrans === '' || $this->tabel_trans === null || $this->tabel_trans === '') {
            return false;
        } else {
            if ($statusH === 'UNPAID') {
                return "UPDATE " . addslashes($this->tabel_trans) . " SET " . addslashes($this->field_status) . " = 'UNPAID' WHERE " . addslashes($this->field_status) . " IN ('UNPAID','PENDING') AND " . addslashes($this->field_kodetrans) . " = '" . addslashes($merchantH) . "'";
            } elseif ($statusH === 'PAID') {
                return "UPDATE " . addslashes($this->tabel_trans) . " SET " . addslashes($this->field_status) . " = 'PAID' WHERE " . addslashes($this->field_status) . " IN ('UNPAID','PENDING') AND " . addslashes($this->field_kodetrans) . " = '" . addslashes($merchantH) . "'";
            } elseif ($statusH === 'EXPIRED') {
                return "UPDATE " . addslashes($this->tabel_trans) . " SET " . addslashes($this->field_status) . " = 'EXPIRED' WHERE " . addslashes($this->field_status) . " IN ('UNPAID','PENDING') AND " . addslashes($this->field_kodetrans) . " = '" . addslashes($merchantH) . "'";
            } elseif ($statusH === 'FAILED') {
                return "UPDATE " . addslashes($this->tabel_trans) . " SET " . addslashes($this->field_status) . " = 'FAILED' WHERE " . addslashes($this->field_status) . " IN ('UNPAID','PENDING') AND " . addslashes($this->field_kodetrans) . " = '" . addslashes($merchantH) . "'";
            } elseif ($statusH === 'REFUND') {
                return "UPDATE " . addslashes($this->tabel_trans) . " SET " . addslashes($this->field_status) . " = 'REFUND' WHERE " . addslashes($this->field_status) . " IN ('UNPAID','PENDING') AND " . addslashes($this->field_kodetrans) . " = '" . addslashes($merchantH) . "'";
            }
        }
    }

    // Audit54: transisi non-lunas hanya pada baris payment TERBARU
    // untuk merchant_ref ini (idtrx lama bisa ganda) dan hanya dari
    // UNPAID/PENDING — tidak menghidupkan/menurunkan baris final/PAID.
    private function updateStatusLatest($merchantRef, $status) {
        $stmt = $this->dbH->prepare("SELECT id FROM payment WHERE idtrx = ? ORDER BY waktu DESC, id DESC LIMIT 1");
        $stmt->bind_param('s', $merchantRef);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return false;
        $upd = $this->dbH->prepare("UPDATE payment SET status = ? WHERE id = ? AND status IN ('UNPAID','PENDING')");
        $upd->bind_param('si', $status, $row['id']);
        $ok = $upd->execute();
        $upd->close();
        return $ok;
    }

    public function callBack() {
        $this->checkKey();
        header('Content-Type: application/json');
        $result = array();
        $json = file_get_contents("php://input");
        $callbackSignature = isset($_SERVER['HTTP_X_CALLBACK_SIGNATURE']) ? $_SERVER['HTTP_X_CALLBACK_SIGNATURE'] : '';
        $signature = hash_hmac('sha256', $json, $this->api_PKey);
        if (!hash_equals($signature, (string)$callbackSignature)) {
            exit('Signature tidak valid');
        } else {
            $data = json_decode($json);
            $event = $_SERVER['HTTP_X_CALLBACK_EVENT'];
            if ($event == 'payment_status') {
                if ($data->status == 'UNPAID') {
                    $merchantRef = (string)$data->merchant_ref;
                    $updateUNPAID = $this->updateStatusLatest($merchantRef, $data->status);
                    if ($updateUNPAID) {
                        $result['success'] = true;
                    } else {
                        $result['success'] = false;
                    }
                    
                } elseif ($data->status == 'PAID') {
                    // Audit54 — klaim lintas kanal SATU transaksi.
                    // Sebelumnya: cek PAID/pemasukan lalu UPDATE PAID
                    // tanpa guard status, tanpa transaksi, atas SEMUA
                    // baris ber-idtrx sama, nominal tak divalidasi,
                    // saldo dibaca-tulis absolut tanpa kunci — callback
                    // Tripay konkuren dengan QRIS Paylist/Midtrans bisa
                    // dobel kredit. Sekarang: kunci baris payment
                    // terbaru FOR UPDATE, baca ulang ikatan, validasi
                    // nominal callback terhadap tagihan tersimpan,
                    // klaim transisi, seluruh kredit DB commit/rollback
                    // bersama; WA/MikroTik sesudah commit.
                    $merchantRef = (string)$data->merchant_ref;
                    $idPelanggan = null; $namaPelanggan = null; $layanan = null;
                    $tagihan = null; $waktu = null; $namaMitra = null;
                    $updatePelanggan = false; $insertPemasukan = false;
                    try {
                        $this->dbH->begin_transaction();
                        $stmt = $this->dbH->prepare("SELECT id, id_pelanggan, nama_pelanggan, layanan, tagihan, waktu, nama_mitra, status FROM payment WHERE idtrx = ? ORDER BY waktu DESC, id DESC LIMIT 1 FOR UPDATE");
                        $stmt->bind_param('s', $merchantRef);
                        $stmt->execute();
                        $rowPayment = $stmt->get_result()->fetch_assoc();
                        $stmt->close();
                        if (!$rowPayment) {
                            $this->dbH->rollback();
                            $result['success'] = false;
                            return json_encode($result, JSON_PRETTY_PRINT);
                        }
                        $idPelanggan = $rowPayment['id_pelanggan'];
                        $namaPelanggan = $rowPayment['nama_pelanggan'];
                        $layanan = $rowPayment['layanan'];
                        $tagihan = $rowPayment['tagihan'];
                        $waktu = $rowPayment['waktu'];
                        $namaMitra = $rowPayment['nama_mitra'];
                        $isTopup = ($layanan === 'TopUp-Saldo');
                        $cekMasuk = $this->dbH->prepare($isTopup
                            ? "SELECT id FROM pemasukan_hotspot WHERE idtrx = ? LIMIT 1"
                            : "SELECT id_pembayaran FROM pemasukan WHERE idtrx = ? LIMIT 1");
                        $cekMasuk->bind_param('s', $merchantRef);
                        $cekMasuk->execute();
                        $sudahMasuk = $cekMasuk->get_result()->num_rows > 0;
                        $cekMasuk->close();
                        if ($rowPayment['status'] === 'PAID' || $sudahMasuk) {
                            $this->dbH->rollback();
                            $result['success'] = true;
                            $result['duplicate'] = true;
                            return json_encode($result, JSON_PRETTY_PRINT);
                        }
                        $amtCallback = null;
                        if (isset($data->amount_received)) $amtCallback = (float)$data->amount_received;
                        elseif (isset($data->total_amount)) $amtCallback = (float)$data->total_amount;
                        if ($amtCallback !== null && $amtCallback < (float)$tagihan - 0.01) {
                            $this->dbH->rollback();
                            error_log('Tripay callback: nominal kurang untuk ' . $merchantRef);
                            $result['success'] = false;
                            return json_encode($result, JSON_PRETTY_PRINT);
                        }
                        if (!in_array($rowPayment['status'], array('UNPAID', 'PENDING'), true)) {
                            $this->dbH->rollback();
                            error_log('Tripay callback: PAID untuk payment berstatus ' . $rowPayment['status'] . ' ref ' . $merchantRef . ' ditolak');
                            $result['success'] = false;
                            return json_encode($result, JSON_PRETTY_PRINT);
                        }
                        $claim = $this->dbH->prepare("UPDATE payment SET status = 'PAID' WHERE id = ? AND status IN ('UNPAID','PENDING')");
                        $claim->bind_param('i', $rowPayment['id']);
                        $claim->execute();
                        $claimed = $claim->affected_rows;
                        $claim->close();
                        if ($claimed !== 1) {
                            $this->dbH->rollback();
                            $result['success'] = true;
                            $result['duplicate'] = true;
                            return json_encode($result, JSON_PRETTY_PRINT);
                        }
                        if ($isTopup) {
                            $stmt = $this->dbH->prepare("SELECT saldo FROM mitra WHERE no_hp = ? FOR UPDATE");
                            $stmt->bind_param('s', $idPelanggan);
                            $stmt->execute();
                            $mitraRow = $stmt->get_result()->fetch_assoc();
                            $stmt->close();
                            if (!$mitraRow) throw new Exception('mitra topup tidak ditemukan');
                            $currentSaldo = (int)$mitraRow['saldo'];
                            $newSaldo = $currentSaldo + (int)$tagihan;
                            $stmt = $this->dbH->prepare("UPDATE mitra SET saldo = saldo + ? WHERE no_hp = ?");
                            $stmt->bind_param('is', $tagihan, $idPelanggan);
                            $stmt->execute(); $stmt->close();
                            $stmt = $this->dbH->prepare("INSERT INTO saldo_history (username, saldo_before, saldo_after, transaction_amount, transaction_date) VALUES (?, ?, ?, ?, NOW())");
                            $stmt->bind_param('siii', $namaPelanggan, $currentSaldo, $newSaldo, $tagihan);
                            $stmt->execute(); $stmt->close();
                        }
                        if (!empty($namaMitra)) {
                            $stmt = $this->dbH->prepare("SELECT saldo_tambahan FROM saldo_mitra WHERE nama_mitra = ?");
                            $stmt->bind_param('s', $namaMitra);
                            $stmt->execute();
                            $bonusRow = $stmt->get_result()->fetch_assoc();
                            $stmt->close();
                            if ($bonusRow && $bonusRow['saldo_tambahan'] !== null) {
                                $saldoTambahan = (int)$bonusRow['saldo_tambahan'];
                                $stmt = $this->dbH->prepare("SELECT saldo FROM mitra WHERE nama_mitra = ? FOR UPDATE");
                                $stmt->bind_param('s', $namaMitra);
                                $stmt->execute();
                                $mitraBonus = $stmt->get_result()->fetch_assoc();
                                $stmt->close();
                                if (!$mitraBonus) throw new Exception('mitra bonus tidak ditemukan');
                                $currentMitraSaldo = (int)$mitraBonus['saldo'];
                                $newMitraSaldo = $currentMitraSaldo + $saldoTambahan;
                                $stmt = $this->dbH->prepare("UPDATE mitra SET saldo = saldo + ? WHERE nama_mitra = ?");
                                $stmt->bind_param('is', $saldoTambahan, $namaMitra);
                                $stmt->execute(); $stmt->close();
                                $stmt = $this->dbH->prepare("INSERT INTO saldo_history (username, saldo_before, saldo_after, transaction_amount, transaction_date) VALUES (?, ?, ?, ?, NOW())");
                                $stmt->bind_param('siii', $namaMitra, $currentMitraSaldo, $newMitraSaldo, $saldoTambahan);
                                $stmt->execute(); $stmt->close();
                            }
                        }
                        if (!$isTopup) {
                            $stmt = $this->dbH->prepare("SELECT masa_aktif FROM pppoe WHERE name = ?");
                            $stmt->bind_param('s', $layanan);
                            $stmt->execute();
                            $pppoeRow = $stmt->get_result()->fetch_assoc();
                            $stmt->close();
                            if (!$pppoeRow) throw new Exception('layanan pppoe tidak ditemukan');
                            $masaAktifFromPPPoE = (int)$pppoeRow['masa_aktif'];
                            $stmt = $this->dbH->prepare("SELECT status_pembayaran FROM pelanggan WHERE id_pelanggan = ? FOR UPDATE");
                            $stmt->bind_param('s', $idPelanggan);
                            $stmt->execute();
                            $pelRow = $stmt->get_result()->fetch_assoc();
                            $stmt->close();
                            if (!$pelRow) throw new Exception('pelanggan tidak ditemukan');
                            $additionalPoin = 0;
                            if ($pelRow['status_pembayaran'] === 'SUSPEND') $additionalPoin = 1;
                            elseif ($pelRow['status_pembayaran'] === 'ISOLIR') $additionalPoin = 5;
                            elseif ($pelRow['status_pembayaran'] === 'UNPAID') $additionalPoin = 10;
                            $stmt = $this->dbH->prepare("UPDATE pelanggan SET status_pembayaran = 'PAID', masa_aktif = masa_aktif + ?, poin = poin + ? WHERE id_pelanggan = ?");
                            $stmt->bind_param('iis', $masaAktifFromPPPoE, $additionalPoin, $idPelanggan);
                            $updatePelanggan = $stmt->execute();
                            $stmt->close();
                            $tipePayment = isset($data->payment_method) && $data->payment_method !== '' ? (string)$data->payment_method : null;
                            $stmt = $this->dbH->prepare("INSERT INTO pemasukan (idtrx, id_pelanggan, nama_pelanggan, layanan, tagihan, tanggal_pembayaran, tipe_payment) VALUES (?, ?, ?, ?, ?, ?, ?)");
                            $stmt->bind_param('sssssss', $merchantRef, $idPelanggan, $namaPelanggan, $layanan, $tagihan, $waktu, $tipePayment);
                            $insertPemasukan = $stmt->execute();
                            $stmt->close();
                        }
                        $this->dbH->commit();
                    } catch (Throwable $e) {
                        try { $this->dbH->rollback(); } catch (Throwable $ignored) {}
                        error_log('Tripay callback PAID gagal, rollback penuh untuk ' . $merchantRef . ': ' . get_class($e) . ' ' . mb_substr($e->getMessage(),0,160));
                        $result['success'] = false;
                        return json_encode($result, JSON_PRETTY_PRINT);
                    }
                    $result['success'] = $isTopup ? true : ($updatePelanggan && $insertPemasukan);
                    if (!$isTopup && $result['success']) {
                        date_default_timezone_set('Asia/Jakarta');
                        $stmt = $this->dbH->prepare("SELECT username, password, no_hp, masa_aktif, router FROM pelanggan WHERE id_pelanggan = ?");
                        $stmt->bind_param('s', $idPelanggan);
                        $stmt->execute();
                        $pelangganRow = $stmt->get_result()->fetch_assoc();
                        $stmt->close();
                        if ($pelangganRow) {
                            $usernameppp = $pelangganRow['username'];
                            $noHp = $pelangganRow['no_hp'];
                            $passwordppp = $pelangganRow['password'];
                            $masaAktif = $pelangganRow['masa_aktif'];
                            $message = "*Halo $namaPelanggan*,\n\nPembayaran tagihanmu sudah kami terima, berikut detail layanan kamu saat ini:\r\n\r\n*ID Pelanggan: $idPelanggan*\r\n*Nama Pelanggan: $namaPelanggan*\r\n*Layanan: $layanan*\r\n*Masa Aktif: $masaAktif hari*\r\n\r\nTerimakasih atas kepercayaannya untuk tetap menggunakan layanan internet kami.\r\n\r\nSalam.\r\n\r\n_Pesan ini terkirim otomatis, tidak perlu dibalas._";
                            $curl = curl_init();
                            curl_setopt_array($curl, array(
                                CURLOPT_URL => 'https://wawarga.netter.my.id/send/message',
                                CURLOPT_RETURNTRANSFER => true,
                                CURLOPT_ENCODING => '',
                                CURLOPT_MAXREDIRS => 10,
                                CURLOPT_CONNECTTIMEOUT => 5,
                                CURLOPT_TIMEOUT => 10,
                                CURLOPT_FOLLOWLOCATION => true,
                                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                                CURLOPT_CUSTOMREQUEST => 'POST',
                                CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
                                CURLOPT_POSTFIELDS => json_encode(array('phone' => $noHp, 'message' => $message))
                            ));
                            $response = curl_exec($curl);
                            curl_close($curl);
                            $res = json_decode($response, true);
                            if (is_array($res) && isset($res['code']) && $res['code'] === 'SUCCESS') {
                                $message_id = (string)$res['results']['message_id'];
                                $statusWa = (string)$res['results']['status'];
                                $stmt = $this->dbH->prepare("INSERT INTO report (message_id, target, message, status, timestamp) VALUES (?, ?, ?, ?, NOW())");
                                $stmt->bind_param('ssss', $message_id, $noHp, $message, $statusWa);
                                $stmt->execute();
                                $stmt->close();
                            }
                            require_once('../router/routeros_api.class.php');
                            $resultRouter = $this->dbH->query('SELECT host, user, password FROM router LIMIT 1');
                            if ($resultRouter && $resultRouter->num_rows > 0) {
                                $rowRouter = $resultRouter->fetch_assoc();
                                $API = new RouterosAPI();
                                if ($API->connect($rowRouter['host'], $rowRouter['user'], $rowRouter['password'])) {
                                    $secrets = $API->comm("/ppp/secret/print", ["?name" => $usernameppp]);
                                    if (!$secrets) {
                                        $API->write('/ppp/secret/add', false);
                                        $API->write('=name=' . $usernameppp, false);
                                        $API->write('=password=' . $passwordppp, false);
                                        $API->write('=service=pppoe', false);
                                        $API->write('=profile=' . $layanan, false);
                                        $API->write('=comment=PAID');
                                        $API->read();
                                    } else {
                                        $API->write('/ppp/secret/set', false);
                                        $API->write('=.id=' . $secrets[0]['.id'], false);
                                        $API->write('=profile=' . $layanan, false);
                                        $API->write('=comment=PAID');
                                        $API->read();
                                    }
                                    $activeUsers = $API->comm("/ppp/active/print", ["?name" => $usernameppp]);
                                    if (!empty($activeUsers)) {
                                        foreach ($activeUsers as $activeUser) {
                                            $API->comm("/ppp/active/remove", ["numbers" => $activeUser['.id']]);
                                        }
                                    }
                                    $API->disconnect();
                                }
                            }
                        }
                    }
                } elseif ($data->status == 'EXPIRED') {
                    $merchantRef = (string)$data->merchant_ref;
                    $updateEXPIRED = $this->updateStatusLatest($merchantRef, $data->status);
                    if ($updateEXPIRED) {
                        $result['success'] = true;
                    } else {
                        $result['success'] = false;
                    }
                } elseif ($data->status == 'FAILED') {
                    $merchantRef = (string)$data->merchant_ref;
                    $updateFAILED = $this->updateStatusLatest($merchantRef, $data->status);
                    if ($updateFAILED) {
                        $result['success'] = true;
                    } else {
                        $result['success'] = false;
                    }
                }
            } else {
                exit('Event tidak valid');
            }
        }
        return json_encode($result, JSON_PRETTY_PRINT);
    }

    public function curlAPI($url, $payloads, $method = 'POST') {
        $this->checkKey();
        $curl = curl_init();
        $result = array();
        if ($method === 'get' || $method === 'GET') {
            if (isset($payloads['uuid']) && isset($payloads['uuid_type'])) {
                curl_setopt($curl, CURLOPT_URL, $url . $payloads['uuid'] . $payloads['uuid_type']);
            } else {
                curl_setopt($curl, CURLOPT_URL, $url);
            }
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_HEADER, false);
            curl_setopt($curl, CURLOPT_HTTPHEADER, array("Authorization: Bearer " . $this->api_Key));
            curl_setopt($curl, CURLOPT_FAILONERROR, false);
            $response = curl_exec($curl);
            $err = curl_error($curl);
            $http_status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            if (!empty($err)) {
                $result['error'] = true;
                $result['status'] = $http_status;
                $result['message'] = $err;
            } else {
                $result = $response;
            }
        } elseif ($method === 'post' || $method === 'POST') {
            curl_setopt($curl, CURLOPT_FRESH_CONNECT, true);
            curl_setopt($curl, CURLOPT_URL, $url);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_HEADER, false);
            curl_setopt($curl, CURLOPT_HTTPHEADER, array("Authorization: Bearer " . $this->api_Key));
            curl_setopt($curl, CURLOPT_FAILONERROR, false);
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($payloads));
            $response = curl_exec($curl);
            $err = curl_error($curl);
            $http_status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            if (!empty($err)) {
                $result['error'] = true;
                $result['status'] = $http_status;
                $result['message'] = $err;
            } else {
                $result = $response;
            }
        }
        return json_encode($result, JSON_PRETTY_PRINT);
    }
}
?>