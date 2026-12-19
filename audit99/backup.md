# Audit99 jalur B — Backup standby terbatas bersyarat: BLOCK, nol mutasi standby

Tanggal probe: **19 Des 2026, 11:44 WIB**, SSH read-only ke laptopgrt2
(hostname terkonfirmasi). Acuan: re-audit audit98 `review-7860974714.txt`,
keputusan owner `review-7860995783.txt` (D-A98-2), dan
`audit98-work/d1-backup.md`. Status keseluruhan tetap
**NO-GO / RELEASE HOLD / new release OFF**; dokumen ini bukan GO.

Urutan gerbang sesuai tugas dan D-A98-2: prasyarat diverifikasi dulu —
(1) publisher eksklusif/immutability, (2) dump+baseline unik immutable
di bawah sync lock, (3) permission privat, (4) validator,
(5) tanpa ubah retention/sync/cron. Hasil probe segar: **prasyarat
tidak terpenuhi, jadi BLOCK**. Satu publish manual teramati, validasi
remote kandidat baru, dan restore iso kandidat baru **NOT RUN**.
**Nol mutasi standby**: tidak ada perbaikan permission, pemasangan
publisher/validator/baseline, perubahan skrip/cron/sync/retensi,
upload, hapus, atau timpa arsip lama (termasuk parsial 19 Des).
Produksi billing tidak disentuh sama sekali. Probe hanya
`stat/sha256sum/grep/ls/ps`, `rclone version/backend features/lsf/lsl`
read-only; nilai secret config tidak dibaca/dicetak.

## Bukti aktual 11:44 WIB (tidak berubah dari audit98 11:18–11:25)

### Skrip, cron, lock

- `/usr/local/bin/backup-to-drive.sh` 755 root:root, 8.512 byte,
  sha256 `6cbe608038b56601afd03b0c4e1bd57ba3a4e5337c9072a9b3ae2f2f09d85170`
  — identik salinan kanonis workspace dan catatan audit98. Isi tetap:
  **tanpa flock** (grep flock 0), tanpa baseline (0), tanpa marker
  `.complete` (0), tanpa `--immutable` (0); dump streaming
  `mysqldump | gzip | rclone rcat crypt:YYYY-MM-DD/mariadb-warganet.sql.gz`
  nama tetap per tanggal (clobber rerun), retry sekali sesudah 60 detik,
  retensi langkah purge folder tanggal lama (grep purge 1).
- `/usr/local/bin/sync-from-laptopgrt.sh` 755 root:root, sha256
  `c000b0a8450615daaf168d9a068578268735f009b39c371530df2524c607db2b`
  identik audit98; sync memegang `flock` `/var/tmp/sync/sync.lock`
  (sync terakhir SELESAI 11:30:42), backup 04:30 tidak ikut lock itu.
- Cron aktual tidak berubah: backup `30 4 * * * root
  /usr/local/bin/backup-to-drive.sh`, sync `*/30 * * * * root
  /usr/local/bin/sync-from-laptopgrt.sh`; tabrakan 04:30 tetap ada.
  Tidak ada proses backup/sync/rclone berjalan saat probe; ref rclone
  di `/etc/cron.d` hanya `laptopgrt2-backup`, crontab root 0 ref.
- `/root/backup-staging`, `/usr/local/bin/backup-publish.sh`,
  `/usr/local/bin/backup-validate.sh`, `/usr/local/bin/baseline-agregat.sql`
  **belum ada** di box. Kandidat audit96 di workspace tetap:
  publisher sha256 `4a457fd3cbcfd5ac42948e6dc6f61c790651e10da17d8aa2f6488a1fc6cd78df`,
  validator sha256 `f911336259d31f75ad6e524fa04eb42e85717cee99af88271edae5027e4dcb7a`
  (flock publisher satu host, snapshot per-run 400, marker `.complete`
  sesudah readback; harness iso audit96 25/0) — belum terpasang,
  belum menjadi konsumen retensi/restore aktual.

### Backend rclone crypt / eksklusivitas

- rclone **v1.60.1-DEV**; config (tanpa nilai secret): `gdrive` type
  `drive`, scope **`drive`** (akses Drive penuh, bukan `drive.file`);
  `crypt` type `crypt`, `filename_encryption=standard`,
  `directory_name_encryption=true`.
- `rclone backend features crypt:` — `Purge: true`, `Copy: true`,
  `Move: true`, `DuplicateFiles: true`, `BucketBased: false`,
  `Hashes: []`. Tidak ada object-lock/immutability/versioning yang
  terekspos backend; pemegang token yang sama dapat menimpa dan
  mem-purge arsip terpublish, dan retensi skrip yang sama memang
  mem-purge folder lama.
- Sesuai D-A98-2: flag klien `--immutable`/no-overwrite tidak otomatis
  ekuivalen backend immutable, dan publisher kandidat belum memakainya.
  Kontrak penulis eksklusif lintas host/akun pemegang token **tidak
  dapat diverifikasi dari box ini dan tidak terbukti aktual** —
  daftar penulis lokal satu box bukan bukti eksklusivitas.

### Permission

- Lulus: `/root` 700, `/root/.config/rclone/rclone.conf` 600 root:root.
- Gagal privat: `/var/tmp/sync` **755**, `sync.lock` **644**, dump
  standby `/var/tmp/sync/warganet.sql` **644** (3.024.007 byte, hasil
  sync 11:30; terbaca user lokal non-root), log backup
  `/var/log/backup-to-drive.log` **644**, log sync
  `/var/log/laptopgrt-sync.log` **644**. Direktori stage privat
  publisher belum ada.
- D-A98-2 mengizinkan perbaikan permission minimum standby, tetapi
  urutan tugas ini prasyarat dulu dan **bila prasyarat gagal BLOCK nol
  mutasi standby**; perbaikan permission juga tidak menutup BLOCK
  eksklusivitas, dan penyesuaian pembuatan berkas di skrip sync adalah
  perubahan sync yang dikecualikan batas (5) tugas ini. Karena itu
  permission **tidak diubah** pada jalur ini.

### Baseline dan validator

- Definisi baseline agregat read-only tanpa PII yang disiapkan untuk
  pasangan dump+baseline (belum terpasang, belum dijalankan):
  jumlah tabel skema `warganet`, hitungan baris tabel inti
  (`pelanggan`, `payment`, `pemasukan`, `paylist_log`), max id dan
  timestamp terakhir `paylist_log`, hitungan ambiguous/matched
  unapplied, kohort UNPAID nama_mitra NULL/kosong, serta status
  918/919/920 — agregat saja, tanpa nama/nomor/payload pelanggan.
  Baseline diambil di dalam `sync.lock` sebelum dan sesudah dump dan
  harus identik; pasangan dump+baseline unik per-run immutable
  (snapshot 400, nama timestamp+unik, sidecar sha256, marker
  `.complete` terakhir sesudah readback) mengikuti kandidat audit96.
- Aktualnya pasangan itu **belum siap terpasang**: tidak ada
  `baseline-agregat.sql`, publisher, atau validator di box; konsumen
  retensi aktual tetap purge folder tanggal tanpa validasi marker,
  dan mengubahnya berarti mengubah retensi — di luar batas (5),
  guard retensi memerlukan izin terpisah menurut D-A98-2.

## Backup terakhir yang benar-benar restorable / RPO

- **Terverifikasi restorable: backup lokal audit93**
  `/root/audit93-backup/mariadb-warganet-audit93-20261218.sql.gz`,
  direktori 700, berkas 600, 264.372 byte, dump 18 Des 21:55:38 WIB
  dari snapshot sync 21:30 (sync SELESAI 21:30:57) di bawah flock sync;
  restore iso network-none PASS dan invarian identik baseline pada
  audit93. Probe hari ini: berkas masih ada dan sha256
  `b246a952e83595e627467de493928b9f1f43d26bab15a4afd64c7ce43a6ff98a`
  **identik catatan audit93**. Umur saat probe 11:44: dump ±13 jam
  49 menit, isi snapshot ±14 jam 13 menit. Ini restore point
  terverifikasi terakhir, tetapi **lokal satu host** (laptopgrt2),
  bukan salinan off-host.
- **Remote harian belum terverifikasi restorable.** Folder remote
  `crypt:2026-12-07/` s.d. `crypt:2026-12-19/` utuh tidak disentuh.
  Ukuran `mariadb-warganet.sql.gz`: 07–12 Des 251.636–258.695 byte;
  13 Des 8.034, 14 Des 409, 15 Des 689, 16 Des 9.157, 17 Des 1.009
  (jauh di bawah ukuran dump penuh — tidak kredibel sebagai dump
  utuh, walau log 16/17 Des menulis SELESAI); 18 Des 271.547 byte
  (ukuran masuk akal, log dump OK 04:30:10, SELESAI 04:30:59, tetapi
  tanpa flock bersama dan belum pernah restore-test dari arsip remote
  itu — konsistensi/restorability **tidak diklaim**); 19 Des parsial
  10.346 byte, log `GAGAL: mysqldump exit 3` 04:30:21, tanpa
  sidecar/marker, dibiarkan lestari tidak dihapus/ditimpa.
- Jadi RPO off-host terverifikasi **tidak ada**; RPO lokal
  terverifikasi ±14 jam 13 menit (isi snapshot) dan terus menua
  selama gerbang prasyarat belum lulus.

## Vonis per prasyarat

| Prasyarat | Hasil |
|---|---|
| Publisher eksklusif / immutability aktual | **BLOCK** — backend crypt-di-atas-Drive tidak immutable (Purge/Copy/Move true, tanpa object-lock/versioning terekspos), token scope `drive` penuh, flag klien bukan immutability backend dan belum dipakai publisher, eksklusivitas penulis lintas host/akun tidak terbukti |
| Dump+baseline unik immutable di bawah sync lock | **BLOCK** — aktual dump streaming nama tetap tanpa flock/baseline/marker (gagal lagi 19 Des 04:30, parsial 10.346 byte); definisi baseline disiapkan di dokumen ini tetapi belum terpasang |
| Permission privat | **BLOCK (sebagian)** — rclone.conf 600 dan /root 700 lulus; `/var/tmp/sync` 755, dump sync 644, log 644, stage privat belum ada; tidak diperbaiki karena gerbang gagal = nol mutasi standby |
| Validator | **BLOCK** — kandidat audit96 ada di workspace, belum terpasang; retensi purge folder tanpa validasi marker dan tidak boleh diubah dalam batas ini |
| Tanpa ubah retention/sync/cron | Terpenuhi sebagai batas (nol perubahan), tetapi batas ini membuat BLOCK permission/validator-retensi tidak bisa ditutup dari jalur ini |

## Akibat dan yang tersisa

Sesuai D-A98-2 dan tugas: **STOP/BLOCK — integrasi standby-only tidak
dijalankan, satu publish teramati NOT RUN, validasi remote kandidat
baru NOT RUN, restore iso kandidat baru NOT RUN, nol mutasi standby,
produksi tidak dimutasi, arsip lama 07–19 Des lestari.** Backup harian
tetap kontrak lama (streaming `rcat` nama tetap, tanpa flock, tabrakan
04:30 vs sync `*/30`) dengan risiko torn/clobber yang sudah teramati
13–17 dan 19 Des.

Yang harus terbukti/terpisah agar gerbang bisa lulus, tanpa mengulang
persetujuan yang sudah ada: (1) bukti immutability backend tujuan
atau kontrak penulis eksklusif yang dapat diverifikasi lintas
host/akun pemegang token; (2) pemasangan baseline+publisher+validator
kandidat audit96 di bawah `sync.lock` sesudah (1) terbukti;
(3) perbaikan permission dump/log termasuk pembuatan berkas sync,
yang menyentuh sync; (4) konsumen retensi yang menjalankan validator
marker, yang berarti guard/perubahan retensi berizin terpisah.
Sampai itu terpenuhi status tetap NO-GO / RELEASE HOLD.
