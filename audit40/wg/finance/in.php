<?php
// Audit39 P0 (audit ChatGPT 7648648274): jalur penulis manual lama
// finance/in.php warganet DINONAKTIFKAN eksplisit untuk MVP. Jalur lama menerima
// GET, nominal dari klien, tanpa CSRF/izin finance/scope tenant,
// tanpa transaksi ledger/klaim spent, dan mengirim efek luar
// langsung — bypass settlement manual tanpa log. Tidak ada tulis
// apa pun di berkas ini. Belum ada jalur manual tunai transaksional+ klaim di warganet; baris tertahan dilepas operator berbukti via paylist_rematch.php (manual-release). Pencatatan manual tunai warganet menunggu keputusan owner (bangun jalur kanonis atau tetap nonaktif).
http_response_code(410);
header('Content-Type: application/json');
echo json_encode(['success' => false, 'message' => 'Jalur pembayaran manual lama dinonaktifkan untuk MVP (Audit39 P0).']);
