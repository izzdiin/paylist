import pathlib
base = pathlib.Path('/usr/local/app/deV2/html/bayarQR')
# notify.php: sesudah baris timezone
p = base / 'notify.php'; s = p.read_text()
anchor = "date_default_timezone_set('Asia/Jakarta');"
assert anchor in s and 'c2_fence' not in s
s = s.replace(anchor, anchor + "\nrequire_once __DIR__ . '/c2_fence.php';\nc2_fence_guard_http();", 1)
p.write_text(s); print('notify.php terpatch')
# qris_rematch.php: sesudah <?php pertama
p = base / 'qris_rematch.php'; s = p.read_text()
assert 'c2_fence' not in s
s = s.replace("<?php\n", "<?php\nrequire_once __DIR__ . '/c2_fence.php';\nc2_fence_guard_http();\n", 1)
p.write_text(s); print('qris_rematch.php terpatch')
# alert_worker.php: sesudah cek CLI
p = base / 'alert_worker.php'; s = p.read_text()
anchor = "if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }"
assert anchor in s and 'c2_fence' not in s
s = s.replace(anchor, anchor + "\nif (file_exists(__DIR__ . '/C2_FENCE')) { echo date('c') . \" C2_FENCE aktif - putaran dilewati\\n\"; exit(0); }", 1)
p.write_text(s); print('alert_worker.php terpatch')
