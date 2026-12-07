#!/usr/bin/env python3
"""RB-17 (lanjutan): penjaga fence di titik masuk
match_notification — fase penjaga fungsi ini menulis
(autocommit) SEBELUM transaksi, jadi cek begin/commit
saja tidak cukup. Penjaga melempar di dalam try/catch
sendiri dan mengembalikan array status yang sama dengan
jalur 'tidak cocok' (bukan fatal tak tertangkap)."""
import pathlib, shutil, sys

def patch(path: pathlib.Path, fn: str) -> None:
    s = path.read_text()
    assert 'c2_fence_check_commit' in s, f'{path} belum terpatch write'
    bak = path.with_suffix(path.suffix + '.bak-20261205-fenceentry2')
    shutil.copy2(path, bak)
    i = s.find(f'function {fn}(mysqli $db')
    assert i >= 0, f'{fn} tidak ketemu di {path}'
    j = s.find('{', i)
    guard = ("\n    // RB-17: pemeriksaan fence di titik masuk — fase penjaga\n"
             "    // di fungsi ini menulis (autocommit) SEBELUM transaksi;\n"
             "    // tanpa penjaga di sini, request yang lolos guard HTTP\n"
             "    // sebelum fence naik masih bisa menulis. Mengembalikan\n"
             "    // array status yang sama dengan jalur 'tidak cocok'.\n"
             "    try { c2_fence_check_commit(); } catch (RuntimeException $e) {\n"
             "        return ['status' => 'logged', 'candidates' => 0, 'note' => 'gagal: ' . $e->getMessage()];\n"
             "    }")
    s = s[:j + 1] + guard + s[j + 1:]
    path.write_text(s)
    print(f'{path}: entry guard {fn} terpasang')

if __name__ == '__main__':
    patch(pathlib.Path(sys.argv[1]), sys.argv[2])
