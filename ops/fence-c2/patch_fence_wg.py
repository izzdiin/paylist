#!/usr/bin/env python3
"""Pasang fence C2 di warganet staging (port patch_fence.py deV2).
Backup .bak-20261205-fence dulu, lalu patch 3 berkas."""
import pathlib, shutil
base = pathlib.Path('/var/www/html/paylist')
bak = pathlib.Path('/root/staging-backups-20261205-fence-wg')
bak.mkdir(parents=True, exist_ok=True)
for name in ('notify.php', 'paylist_rematch.php', 'alert_worker.php'):
    p = base / name
    shutil.copy2(p, bak / (name + '.bak-20261205-fence'))
    print('backup', name)
# c2_fence.php (berkas sama seperti deV2 — __DIR__-relatif)
shutil.copy2('/tmp/c2_fence.php', base / 'c2_fence.php')
print('c2_fence.php disalin')
p = base / 'notify.php'; s = p.read_text()
anchor = "header('Content-Type: application/json; charset=utf-8');"
assert anchor in s and 'c2_fence' not in s
s = s.replace(anchor, anchor + "\nrequire_once __DIR__ . '/c2_fence.php';\nc2_fence_guard_http();", 1)
p.write_text(s); print('notify.php terpatch')
p = base / 'paylist_rematch.php'; s = p.read_text()
anchor = 'session_start();'
assert anchor in s and 'c2_fence' not in s
s = s.replace(anchor, anchor + "\nrequire_once __DIR__ . '/c2_fence.php';\nc2_fence_guard_http();", 1)
p.write_text(s); print('paylist_rematch.php terpatch')
p = base / 'alert_worker.php'; s = p.read_text()
anchor = "if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }"
assert anchor in s and 'C2_FENCE' not in s
s = s.replace(anchor, anchor + "\nif (file_exists(__DIR__ . '/C2_FENCE')) { echo date('c') . \" C2_FENCE aktif - putaran dilewati\\n\"; exit(0); }", 1)
p.write_text(s); print('alert_worker.php terpatch')
print('SELESAI')
