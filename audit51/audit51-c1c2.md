# Audit 51 — C1/C2: Digest, ACL, Risiko Rename Induk, Akses Pemulihan

Tanggal pemeriksaan: 13 Desember 2026, ±21:54 WIB (waktu host).
Dasar: audit ChatGPT PR #8 7674414024 (permintaan bukti lanjutan C1/C2)
dan keputusan owner relay 7674043655 butir 3 (pemeriksaan + pembatasan
akses backup historis C1/C2). Keadaan awal dari `audit50-c1c2.md`
(pengetatan 700/600 root sudah dilakukan pada audit50).

Sifat pekerjaan run ini: **read-only penuh**. Tidak ada berkas dihapus,
dipindah, atau diubah isinya; tidak ada token direstore; tidak ada nilai
rahasia dibaca untuk ditampilkan/dicatat (hanya nama berkas, permission,
owner, ukuran, hash SHA-256, dan hasil uji akses); tidak ada perubahan
aplikasi produksi; C3 tidak disentuh; tabel `tokenwa` tidak disentuh;
tidak ada posting GitHub. Host: stbjkt (hostname `warganet`), SSH root
via cloudflared + kunci `~/.ssh/muse_bridge`.

Lokasi: pohon `/usr/local/app/v2New/backup-cutover-20261024/`
(C1: 22 berkas di `v2-html/` + `v2New-html/`; C2:
`v2-dump-20261024.sql`).

## Ringkasan hasil

| Item | Hasil |
|---|---|
| Digest SHA-256 per berkas C1/C2 (hash saja) | PASS — 23/23 berkas |
| ACL — `getfacl` | NOT RUN — alat tidak terpasang di host; tidak diinstal (instalasi = mutasi di luar cakupan) |
| ACL — verifikasi pengganti via xattr POSIX ACL | PASS — tidak ada ACL/capability di seluruh pohon |
| Akses pemulihan terotorisasi (root) | PASS — metadata + jalur baca terverifikasi tanpa restore |
| Penolakan non-root (www-data, nobody) | PASS — traversal, baca, ls, tulis semua ditolak |
| Risiko rename lewat direktori induk | **FAIL (residual)** — induk 777 tanpa sticky bit; lihat bagian khusus |
| Pengetatan lanjutan run ini | NOT RUN — tidak dilakukan; alasan di bawah |
| Restore / uji pemulihan isi | NOT RUN — tidak diotorisasi, memang tidak dilakukan |

Status keseluruhan item C1/C2: **PARTIAL** — kerahasiaan dan integritas
isi terlindungi dan kini punya baseline digest, tetapi integritas
*jalur* (rename/penggantian entri puncak) belum tertutup dan butuh
keputusan owner terpisah. RELEASE HOLD tidak berubah oleh run ini.

## Keadaan pohon (tidak berubah dari audit50)

- 250 direktori, 2.872 berkas, 0 symlink, 0 berkas khusus.
- 250 direktori `700 root:root`; 2.872 berkas `600 root:root`.
  Tidak ada permission lebih longgar.
- Total ukuran berkas: 156.559.445 byte.
- Ukuran ke-23 berkas C1/C2 sama persis dengan catatan audit50.
- Jalur web: `html/backup-cutover-20261024` tidak ada; 0 symlink di
  webroot yang menunjuk ke `backup-cutover` (cek metadata ulang).

Permission sebelum/sesudah run ini identik (tidak ada pengetatan
lanjutan yang diterapkan — lihat alasan pada bagian risiko rename).

## Digest per berkas C1/C2 (SHA-256, hash saja tanpa isi)

Semua berkas `600 root:root`. Digest dihitung sebagai root di host;
isi berkas tidak ditampilkan dan tidak disalin keluar host.

| Item | Berkas | Byte | SHA-256 |
|---|---|---:|---|
| C1 | `v2-html/cust/in.php` | 8.133 | `57e88043ac295fb8580257af74ac4ae465eae554c13def343acff0c00b77f1ba` |
| C1 | `v2-html/cust/save.php` | 2.059 | `8814dca346e8ea7b1481ef7f03477f29173f23622a618a0111e4339541361ccb` |
| C1 | `v2-html/member/index.php` | 12.565 | `44b9d56c1d9ec7cac6745ba07f8bae99156da7830ad4b7b7eb5c02ff01d1fcf5` |
| C1 | `v2-html/member/index_promonotif.php` | 12.739 | `30ef7dc7f120e779f2b027f97e5e1910905f0907b36ae20f7508e1edd1ceb67b` |
| C1 | `v2-html/member/index_trafik.php` | 16.429 | `42a58c456ddb2bf414aa8afe7bdfd96b5f0db6537c4affd815e9c09b8f28b597` |
| C1 | `v2-html/member/login_otp.php` | 6.872 | `19c971e06456e5274f1dfc06731cd086ac0f998b41bc6e97456836293a665fbb` |
| C1 | `v2-html/regist/grup_list.php` | 500 | `351a195bec416ed7c6dd11833070964d2f7b50d78fc174cc2c385380b1b52bdc` |
| C1 | `v2-html/regist/grup.php` | 493 | `185aa89730ac7d1a556c2f5b93510fd2aa038c1e7bcff140f1c8f352cddf3ffa` |
| C1 | `v2-html/regist/send_grup.php` | 774 | `0ed8d194a96b9c5b255f01a7eb52f278aa43b56d0148b6127dde7d25d6f5e070` |
| C1 | `v2-html/task/servicechange.php` | 5.971 | `2f8122ecae5b4111280c28c0f88e3cd1a8c028cd532e3aebae6aeeba4c167e9e` |
| C1 | `v2-html/wa/import_session.php` | 3.844 | `dceca22b39e2dfd129a03607d33cb047d5efe6d828676cb25877232767ff8d9e` |
| C1 | `v2New-html/cust/in.php` | 8.133 | `57e88043ac295fb8580257af74ac4ae465eae554c13def343acff0c00b77f1ba` |
| C1 | `v2New-html/cust/save.php` | 2.059 | `8814dca346e8ea7b1481ef7f03477f29173f23622a618a0111e4339541361ccb` |
| C1 | `v2New-html/member/index.php` | 12.565 | `44b9d56c1d9ec7cac6745ba07f8bae99156da7830ad4b7b7eb5c02ff01d1fcf5` |
| C1 | `v2New-html/member/index_promonotif.php` | 12.685 | `2231f11cb0a20ddb16a51581e35aa5de6ac532cf9e95257f445109eba6e6c9e5` |
| C1 | `v2New-html/member/index_trafik.php` | 16.375 | `9ab1a20b14c10133164d6cfba8073b3c85cbefe0ab692ea7dba72ddf97677bb7` |
| C1 | `v2New-html/member/login_otp.php` | 6.872 | `19c971e06456e5274f1dfc06731cd086ac0f998b41bc6e97456836293a665fbb` |
| C1 | `v2New-html/regist/grup_list.php` | 500 | `351a195bec416ed7c6dd11833070964d2f7b50d78fc174cc2c385380b1b52bdc` |
| C1 | `v2New-html/regist/grup.php` | 493 | `185aa89730ac7d1a556c2f5b93510fd2aa038c1e7bcff140f1c8f352cddf3ffa` |
| C1 | `v2New-html/regist/send_grup.php` | 774 | `0ed8d194a96b9c5b255f01a7eb52f278aa43b56d0148b6127dde7d25d6f5e070` |
| C1 | `v2New-html/task/servicechange.php` | 5.971 | `2f8122ecae5b4111280c28c0f88e3cd1a8c028cd532e3aebae6aeeba4c167e9e` |
| C1 | `v2New-html/wa/import_session.php` | 3.844 | `dceca22b39e2dfd129a03607d33cb047d5efe6d828676cb25877232767ff8d9e` |
| C2 | `v2-dump-20261024.sql` | 36.597.042 | `bc4a8b82b0142f58b7cad5f715eac9ad54518802e63a08fef82e20d44df52c22` |

Catatan konsistensi: 9 dari 11 pasangan `v2-html`/`v2New-html`
berdigest identik; `index_promonotif.php` dan `index_trafik.php`
berbeda (ukuran juga berbeda, konsisten dengan audit50).

Digest agregat manifes seluruh pohon (2.872 berkas), untuk deteksi
perubahan apa pun ke depan:

- Metode (di dalam direktori puncak backup):
  `find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum`
- Hasil: `4f47cf690041c111405ee54c6edac13fd27774e6bb9aedfb118db59111da6afe`

Keterbatasan jujur: digest ini adalah baseline mulai sekarang.
Integritas isi terhadap keadaan asli cutover 24 Okt 2026 tidak bisa
dibuktikan retroaktif karena tidak ada digest baseline dari saat itu;
yang terverifikasi adalah ukuran berkas C1/C2 tidak berubah sejak
audit50 dan permission tidak melonggar.

## ACL

- `getfacl`/`setfacl`: **tidak terpasang** di host (NOT RUN; tidak
  diinstal karena instalasi paket adalah mutasi di luar cakupan).
- Pengganti read-only: POSIX ACL pada filesystem ext disimpan sebagai
  xattr `system.posix_acl_access` / `system.posix_acl_default`.
  Pemeriksaan langsung `getxattr` (keberadaan saja, nilai tidak
  ditampilkan) pada direktori induk, puncak backup, dump C2, dan satu
  berkas C1: ketiganya (termasuk `security.capability`) tidak ada
  (ENODATA). Pindaian seluruh pohon: 3.122 entri, 0 keberadaan
  `system.posix_acl_access`, 0 `system.posix_acl_default`,
  0 `security.capability`, 0 error selain ENODATA. `listxattr` juga
  kosong di seluruh pohon.
- Kesimpulan: tidak ada entri ACL yang melonggarkan akses di luar mode
  700/600. `lsattr` pada induk dan puncak backup hanya menunjukkan
  flag `e` (extent); tidak ada flag immutable/append-only.

## Akses pemulihan terotorisasi dan penolakan non-root

Uji metadata/`test` saja; isi tidak dibaca sebagai non-root dan tidak
ada restore.

- root: `test -r` dump C2 dan `test -x` direktori backup OK;
  `stat` dump terbaca (600 root:root, 36.597.042 byte); perhitungan
  SHA-256 seluruh berkas C1/C2 berhasil, membuktikan jalur baca root
  untuk pemulihan berfungsi tanpa memulihkan/menampilkan rahasia.
- www-data: `test -x` direktori backup DITOLAK, `test -r` dump C2
  DITOLAK, `ls` direktori backup DITOLAK, `test -w` direktori backup
  DITOLAK.
- nobody: hasil sama, semua DITOLAK.

Prosedur pemulihan yang terverifikasi sebatas akses: login root
(SSH kunci), verifikasi digest terhadap tabel di atas sebelum
pemulihan apa pun. Restore itu sendiri NOT RUN dan memerlukan
otorisasi tersendiri.

## Risiko rename direktori induk — FAIL (residual)

Rantai direktori teramati:

| Path | Mode | Owner |
|---|---|---|
| `/` | 755 | root:root |
| `/usr` | 755 | root:root |
| `/usr/local` | 755 | root:root |
| `/usr/local/app` | **777** | www-data:www-data |
| `/usr/local/app/v2New` | **777** | www-data:www-data |
| `.../backup-cutover-20261024` | 700 | root:root |

- Kedua direktori induk aplikasi 777 **tanpa sticky bit** (bukan 1777)
  dan tanpa flag immutable. Uji `test -w` + `test -x` pada
  `/usr/local/app/v2New` sebagai www-data: BOLEH; sebagai nobody:
  BOLEH juga (others rwx).
- Akibat POSIX: rename entri `backup-cutover-20261024` hanya butuh
  write+execute pada direktori induk, bukan pada direktori backup itu
  sendiri. Jadi www-data maupun pengguna lokal mana pun secara teori
  bisa me-rename/memindahkan entri puncak backup dan menaruh direktori
  pengganti di jalur yang sama, meskipun isi tetap tidak terbaca
  (700/600 root) dan penghapusan rekursif isi terhalang karena
  traversal ditolak. Risiko yang tersisa adalah ketersediaan/integritas
  jalur pemulihan, bukan kerahasiaan isi. Risiko yang sama berlaku
  lebih luas: `/usr/local/app` 777 membuat entri `v2New` sendiri bisa
  di-rename non-root — itu risiko aplikasi produksi di luar cakupan
  C1/C2, dicatat apa adanya.
- Uji rename sungguhan **tidak dilakukan** (itu mutasi); kesimpulan
  ditarik dari mode bit + hasil `test -w/-x` terverifikasi.
- Pengetatan lanjutan tidak diterapkan run ini karena setiap opsi
  efektif menyentuh di luar persetujuan terbatas atau butuh keputusan
  owner: (1) memindah pohon backup ke induk root-only di luar pohon
  aplikasi (mutasi lokasi, jalur pemulihan berubah); (2) `chattr +i`
  pada direktori puncak (mekanisme baru, dampak ke proses
  backup/pemulihan harus diuji dan disetujui); (3) mengetatkan
  permission direktori induk aplikasi 777 (perubahan aplikasi
  produksi, butuh analisis dampak). Sticky bit saja tidak cukup:
  www-data adalah pemilik direktori induk, sehingga tetap bisa
  rename; sticky hanya menghalangi non-pemilik seperti nobody.

Residual ini memerlukan keputusan owner terpisah; sampai itu ada,
status C1/C2 tetap PARTIAL pada aspek jalur.

## Yang tidak dilakukan

Sesuai batas keras: tidak ada penghapusan/mutasi isi backup, tidak ada
restore token, tidak ada nilai rahasia ditampilkan, tidak ada perubahan
aplikasi produksi, C3 tidak disentuh (keputusan terpisah), `tokenwa`
tidak disentuh, tidak ada pemeriksaan Tripay produksi, tidak ada
restart Docker, tidak ada merge/pilot/capture/replay/kirim live, tidak
ada posting GitHub. RELEASE HOLD tetap berlaku.
