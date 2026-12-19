<?php
require_once('../db_config.php');
require_once('../functions/audit.php');

// Fase 2: wajib sesi admin (sebelumnya tanpa guard).
audit_guard_session($conn, 'task_servicechange', 'task', $_GET['id'] ?? null, 'redirect');

if (isset($_GET['id']) && isset($_GET['id_pelanggan']) && isset($_GET['layanan'])) {
    $id = $_GET['id'];
    $id_pelanggan = $_GET['id_pelanggan'];
    $layananNew = $_GET['layanan'];

    try {
        // Ambil data comment dari tabel pppoe berdasarkan $layananNew
        $sqlSelectComment = "SELECT comment FROM pppoe WHERE name = ?";
        $stmtSelectComment = $conn->prepare($sqlSelectComment);
        $stmtSelectComment->bind_param("s", $layananNew);
        $stmtSelectComment->execute();
        $result = $stmtSelectComment->get_result();
        
        if ($result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $comment = $row['comment'];

            // Mulai transaksi
            $conn->begin_transaction();

            // Update kolom layanan dan tagihan di tabel pelanggan
            $sqlUpdatePelanggan = "UPDATE pelanggan SET layanan = ?, tagihan = ? WHERE id_pelanggan = ?";
            $stmtPelanggan = $conn->prepare($sqlUpdatePelanggan);
            $stmtPelanggan->bind_param("ssi", $layananNew, $comment, $id_pelanggan);
            $stmtPelanggan->execute();

            // Cek tabel proforma untuk bulan berjalan
            $currentMonth = date('Y-m'); // Format tahun-bulan
            $sqlSelectProforma = "SELECT * FROM proforma WHERE id_pelanggan = ? AND DATE_FORMAT(tanggal_terbit, '%Y-%m') = ?";
            $stmtSelectProforma = $conn->prepare($sqlSelectProforma);
            $stmtSelectProforma->bind_param("is", $id_pelanggan, $currentMonth);
            $stmtSelectProforma->execute();
            $resultProforma = $stmtSelectProforma->get_result();

            if ($resultProforma->num_rows > 0) {
                // Update data jika ada data untuk bulan berjalan
                $sqlUpdateProforma = "UPDATE proforma SET layanan = ?, tagihan = ? WHERE id_pelanggan = ? AND DATE_FORMAT(tanggal_terbit, '%Y-%m') = ?";
                $stmtProforma = $conn->prepare($sqlUpdateProforma);
                $stmtProforma->bind_param("ssis", $layananNew, $comment, $id_pelanggan, $currentMonth);
                $stmtProforma->execute();
            }


            // Update kolom note di tabel task
            $sqlUpdateTask = "UPDATE task SET note = 'Approved' WHERE id = ?";
            $stmtTask = $conn->prepare($sqlUpdateTask);
            $stmtTask->bind_param("i", $id);
            $stmtTask->execute();

            // Ambil data nama_pelanggan dan no_hp dari tabel pelanggan berdasarkan $id_pelanggan
            $sqlSelectPelanggan = "SELECT nama_pelanggan, no_hp FROM pelanggan WHERE id_pelanggan = ?";
            $stmtSelectPelanggan = $conn->prepare($sqlSelectPelanggan);
            $stmtSelectPelanggan->bind_param("i", $id_pelanggan);
            $stmtSelectPelanggan->execute();
            $resultPelanggan = $stmtSelectPelanggan->get_result();
            
            if ($resultPelanggan->num_rows > 0) {
                $rowPelanggan = $resultPelanggan->fetch_assoc();
                $nama_pelanggan = $rowPelanggan['nama_pelanggan'];
                $no_hp = $rowPelanggan['no_hp'];

                // Audit45: notifikasi WA eksternal lama dihapus
                // keseluruhan (keputusan owner 13 Des 2026); tidak ada
                // panggilan keluar dari jalur ini. Perubahan layanan
                // tetap dicatat lewat audit_event sesudah commit.
            } else {
                throw new Exception("Pelanggan tidak ditemukan.");
            }

            // Commit transaksi
            $conn->commit();
            audit_event($conn, 'task_servicechange', 'task', $id,
                ['id_pelanggan' => [null, $id_pelanggan], 'layanan' => [null, $layananNew]],
                ['source' => 'web', 'result' => 'sukses',
                 'detail' => 'Task perubahan layanan disetujui']);

            // Redirect jika berhasil
            header("Location: index.php?success=1");
            exit();
        } else {
            echo "Layanan tidak ditemukan.";
        }
    } catch (Exception $e) {
        // Rollback transaksi jika terjadi error
        $conn->rollback();
        echo "Error: " . $e->getMessage();
    }
} else {
    echo "Invalid parameters.";
}

$conn->close();
?>