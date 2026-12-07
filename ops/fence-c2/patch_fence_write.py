#!/usr/bin/env python3
"""RB-17: pemeriksaan fence di TITIK TULIS C2.
Disisipkan sesudah setiap begin_transaction() dan
tepat sebelum setiap $db->commit() di berkas matcher
+ apply (kedua instalasi). Helper c2_fence_check_commit()
tinggal di c2_fence.php (sudah terpasang di kedua staging).
Jalankan dengan cwd = direktori paylist/bayarQR target,
atau beri path sebagai argumen."""
import pathlib, shutil, sys

def patch(path: pathlib.Path) -> None:
    s = path.read_text()
    assert 'c2_fence_check_commit' not in s, f'{path} sudah terpatch'
    bak = path.with_suffix(path.suffix + '.bak-20261205-fencewrite')
    shutil.copy2(path, bak)
    # require helper di baris pertama sesudah <?php
    s = s.replace('<?php\n', "<?php\nrequire_once __DIR__ . '/c2_fence.php';\n", 1)
    n_begin = s.count('$db->begin_transaction();')
    s = s.replace('$db->begin_transaction();',
                  "$db->begin_transaction();\n    c2_fence_check_commit();")
    n_commit = s.count('$db->commit();')
    # Pola berjangkar awal baris (re.MULTILINE) supaya pola
    # 8-spasi tidak menelan bagian dari baris 12-spasi.
    import re
    s = re.sub(r'^            \$db->commit\(\);', '            c2_fence_check_commit();\n            $db->commit();', s, flags=re.MULTILINE)
    s = re.sub(r'^        \$db->commit\(\);', '        c2_fence_check_commit();\n        $db->commit();', s, flags=re.MULTILINE)
    path.write_text(s)
    print(f'{path}: {n_begin} begin + {n_commit} commit terpatch')

if __name__ == '__main__':
    for a in sys.argv[1:]:
        patch(pathlib.Path(a))
