<?php
// Audit45 (13 Des 2026, keputusan owner): API WA eksternal lama
// dihapus keseluruhan dari staging deV2. Stub fail-closed ini
// mempertahankan antarmuka URL lama tanpa panggilan keluar,
// tanpa token, dan tanpa pengiriman pesan apa pun.
http_response_code(410);
header('Content-Type: application/json');
echo json_encode(['status' => false, 'error' => 'layanan WA eksternal lama sudah dihapus di staging']);
