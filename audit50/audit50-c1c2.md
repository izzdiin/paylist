# Audit 50 — Pembatasan Akses Backup Historis C1/C2

Tanggal: 13 Desember 2026, ±21:27–21:29 WIB.
Dasar: persetujuan terbatas owner relay PR #8 7674043655, butir 3
(backup cutover C1/C2: pemeriksaan dan pembatasan akses backup historis).
Definisi item dari inventaris audit47 (`audit47-fonnte-prod.md`, bagian C).

Sifat pekerjaan: pengetatan permission saja. Data dan bukti dipertahankan,
tidak ada backup dihapus, tidak ada token direstore, tidak ada nilai rahasia
dibaca/ditampilkan/dicatat (hanya nama berkas, permission, owner, ukuran,
dan hitungan), tidak ada perubahan aplikasi produksi, tidak ada restart,
tidak ada posting GitHub.

## Lokasi

- Host: stbjkt (hostname `warganet`), SSH root via cloudflared +
  kunci `~/.ssh/muse_bridge`, `-o UserKnownHostsFile=$HOME/.ssh/known_hosts`.
  SSH berhasil (bukan BLOCKED).
- C1: `/usr/local/app/v2New/backup-cutover-20261024/v2-html/` dan
  `.../v2New-html/` (salinan cutover 24 Okt 2026).
- C2: `/usr/local/app/v2New/backup-cutover-20261024/v2-dump-20261024.sql`.
- Seluruh pohon `backup-cutover-20261024/` adalah wadah C1+C2 (termasuk
  `dump-error.log` 0 byte), jadi pengetatan diterapkan rekursif ke pohon itu.

## Keadaan sebelum

Hitungan pohon: 250 direktori, 2.872 berkas, 0 symlink, 0 berkas khusus.

Distribusi permission direktori sebelum:

| Jumlah | Permission | Owner |
|---:|---|---|
| 9 | 755 | root:root |
| 236 | 755 | www-data:www-data |
| 1 | 777 | root:root |
| 4 | 777 | www-data:www-data |

Distribusi permission berkas sebelum:

| Jumlah | Permission | Owner |
|---:|---|---|
| 2 | 640 | root:root |
| 2 | 640 | www-data:www-data |
| 20 | 644 | root:nogroup |
| 220 | 644 | root:root |
| 2.620 | 644 | www-data:www-data |
| 1 | 664 | www-data:www-data |
| 3 | 666 | www-data:www-data |
| 4 | 755 | www-data:www-data |

Direktori kunci sebelum: `backup-cutover-20261024` 755 root:root;
`v2-html` 755 www-data:www-data; `v2New-html` 755 www-data:www-data.

Berkas C1/C2 sebelum (semua 644; ukuran byte tidak berubah sesudahnya):

| Item | Berkas | Sebelum | Ukuran |
|---|---|---|---:|
| C1 | `v2-html/cust/in.php` | 644 www-data:www-data | 8.133 |
| C1 | `v2-html/cust/save.php` | 644 www-data:www-data | 2.059 |
| C1 | `v2-html/member/index.php` | 644 www-data:www-data | 12.565 |
| C1 | `v2-html/member/index_promonotif.php` | 644 www-data:www-data | 12.739 |
| C1 | `v2-html/member/index_trafik.php` | 644 www-data:www-data | 16.429 |
| C1 | `v2-html/member/login_otp.php` | 644 www-data:www-data | 6.872 |
| C1 | `v2-html/regist/grup_list.php` | 644 www-data:www-data | 500 |
| C1 | `v2-html/regist/grup.php` | 644 www-data:www-data | 493 |
| C1 | `v2-html/regist/send_grup.php` | 644 www-data:www-data | 774 |
| C1 | `v2-html/task/servicechange.php` | 644 www-data:www-data | 5.971 |
| C1 | `v2-html/wa/import_session.php` | 644 www-data:www-data | 3.844 |
| C1 | `v2New-html/cust/in.php` | 644 www-data:www-data | 8.133 |
| C1 | `v2New-html/cust/save.php` | 644 www-data:www-data | 2.059 |
| C1 | `v2New-html/member/index.php` | 644 www-data:www-data | 12.565 |
| C1 | `v2New-html/member/index_promonotif.php` | 644 root:root | 12.685 |
| C1 | `v2New-html/member/index_trafik.php` | 644 root:root | 16.375 |
| C1 | `v2New-html/member/login_otp.php` | 644 www-data:www-data | 6.872 |
| C1 | `v2New-html/regist/grup_list.php` | 644 www-data:www-data | 500 |
| C1 | `v2New-html/regist/grup.php` | 644 www-data:www-data | 493 |
| C1 | `v2New-html/regist/send_grup.php` | 644 www-data:www-data | 774 |
| C1 | `v2New-html/task/servicechange.php` | 644 www-data:www-data | 5.971 |
| C1 | `v2New-html/wa/import_session.php` | 644 www-data:www-data | 3.844 |
| C2 | `v2-dump-20261024.sql` | 644 root:root | 36.597.042 |

## Tindakan

Pada pohon `/usr/local/app/v2New/backup-cutover-20261024/`:

1. `chown -R root:root` (0 symlink, jadi tidak ada target di luar pohon
   yang ikut berubah).
2. Semua direktori `chmod 700`.
3. Semua berkas `chmod 600`.

Tidak ada berkas dihapus, dipindah, atau diubah isinya. Permission
direktori induk produksi `/usr/local/app/v2New` (777 www-data:www-data,
teramati) tidak diubah karena di luar cakupan persetujuan; direktori
backup 700 root tetap memblokir traversal non-root meskipun induknya longgar.

## Keadaan sesudah dan verifikasi

- Hitungan sesudah sama persis: 250 direktori, 2.872 berkas, 0 symlink.
- Distribusi sesudah: 250 direktori 700 root:root; 2.872 berkas
  600 root:root. Tidak ada sisa permission lebih longgar.
- Ke-22 berkas C1 dan dump C2 sesudah: 600 root:root, ukuran byte sama
  dengan sebelum (tabel di atas).
- Uji akses negatif: `runuser -u www-data -- ls` pada direktori backup
  ditolak; `runuser -u www-data -- cat` dump C2 ditolak;
  `runuser -u nobody -- ls` ditolak. Akses root tetap bisa.
- Jalur web: backup berada di luar webroot
  (`/usr/local/app/v2New/html/backup-cutover-20261024` tidak ada);
  0 symlink di webroot yang menunjuk ke `backup-cutover`;
  mount container `v2New` hanya `/usr/local/app/v2New/html` →
  `/var/www/html` dan `/usr/local/app/v2New/.env` → `/var/www/.env`,
  jadi pohon backup tidak ter-mount dan tidak bisa diakses lewat web.
- Container produksi `v2New` tetap Up (±44 jam, port 4660→80),
  tanpa restart.

## C3 — ditinggalkan, tidak disentuh

C3 (3 berkas `.bak` di `/usr/local/app/app-warganet-backups/20261125-bak-webroot/`)
tidak dikerjakan, sesuai aturan bila ragu tinggalkan:

- Lokasinya di host laptopgrt (produksi warganet), bukan laptopgrt2,
  dan akses SSH ke host itu bukan root.
- Direktori itu ter-mount ke container warganet sebagai
  `/var/backups-warganet`, jadi pengetatan root-only 700/600 berisiko
  memutus akses container dan bukan pembatasan murni di luar jalur aplikasi.
- Persetujuan owner relay hanya menyebut C1/C2.

C3 memerlukan keputusan owner terpisah sebelum disentuh.

## Yang tidak dilakukan

Sesuai larangan: tidak ada pemeriksaan/patch Tripay produksi, tidak ada
drop/mutasi tabel `tokenwa`, tidak ada restart daemon Docker, tidak ada
penghapusan data, tidak ada merge/pilot/capture/replay/kirim live,
tidak ada posting GitHub (koordinator yang melakukannya).
RELEASE HOLD tetap berlaku.
