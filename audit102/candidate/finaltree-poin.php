<?php
// Pemberian poin pembayaran (19 Nov 2026).
//
// Aturan dibaca dari tabel poin_status (status_pembayaran -> poin):
// poin diberikan saat status pelanggan berubah ke PAID, besarannya
// mengikuti status SEBELUM pembayaran (mis. UNPAID -> 10, ISOLIR -> 5,
// SUSPEND -> 1). Dipanggil dari jalur pembayaran berhasil:
// finance/in.php, bayarQR/qris_apply.php, cust/in.php.
//
// Anti-ganda: bila status lama sudah PAID (callback/klik ganda, atau
// pembayaran kedua untuk tagihan yang sama), tidak ada poin yang
// diberikan. Kegagalan pemberian poin TIDAK menggagalkan pembayaran —
// dicatat ke error_log saja.

function beriPoinPembayaran(mysqli $conn, int $id_pelanggan, $status_lama): int
{
    if ($status_lama === null || $status_lama === '' || strtoupper((string)$status_lama) === 'PAID') {
        return 0;
    }
    try {
        $stmt = $conn->prepare("SELECT poin FROM poin_status WHERE status_pembayaran = ?");
        if (!$stmt) {
            error_log('[poin] gagal siapkan query poin_status: ' . $conn->error);
            return 0;
        }
        $stmt->bind_param("s", $status_lama);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();
        if (!$row || (int)$row['poin'] <= 0) {
            return 0;
        }
        $poin = (int)$row['poin'];
        $upd = $conn->prepare("UPDATE pelanggan SET poin = COALESCE(poin, 0) + ? WHERE id_pelanggan = ?");
        if (!$upd) {
            error_log('[poin] gagal siapkan update poin: ' . $conn->error);
            return 0;
        }
        $upd->bind_param("ii", $poin, $id_pelanggan);
        $ok = $upd->execute();
        $upd->close();
        if (!$ok) {
            error_log('[poin] gagal tambah poin pelanggan ' . $id_pelanggan . ': ' . $conn->error);
            return 0;
        }
        return $poin;
    } catch (Throwable $e) {
        error_log('[poin] error beriPoinPembayaran pelanggan ' . $id_pelanggan . ': ' . $e->getMessage());
        return 0;
    }
}
