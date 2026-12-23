<?php
// Proxy HTTP sintetis Audit51: mencatat setiap request yang dibelokkan
// ke sini lalu menolak. Harness menuntut nol hit walau env proxy terpasang.
file_put_contents('/tmp/a51-proxy-hits.log',
    ($_SERVER['REQUEST_METHOD'] ?? '?') . ' '
    . ($_SERVER['REQUEST_URI'] ?? '?') . "\n", FILE_APPEND);
@chmod('/tmp/a51-proxy-hits.log', 0600);
http_response_code(502);
echo 'proxy sintetis';
