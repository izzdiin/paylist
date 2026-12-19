# Audit98-D1 — Kesiapan backup standby laptopgrt2: BLOCK, tanpa mutasi

Tanggal probe: **19 Des 2026, 11:18–11:25 WIB**, SSH read-only ke
laptopgrt2 (hostname terkonfirmasi, jam WIB). Status Paylist tetap
**NO-GO / RELEASE HOLD**; dokumen ini bukan GO.

Syarat owner yang diuji: integrasi standby-only hanya sesudah
prasyarat terverifikasi semua — (1) publisher eksklusif/immutability
aktual, (2) dump+baseline unik immutable di bawah sync lock,
(3) permission privat, (4) konsumen validator, (5) tanpa ubah
retention/sync/cron. Hasil: **tidak semua terverifikasi, jadi
integrasi TIDAK dilakukan**. Tidak ada mutasi apa pun di box, remote,
cron, sync, retensi, atau produksi billing; arsip lama lestari;
publish terenkripsi dan restore iso **NOT RUN** karena gerbang
prasyarat gagal lebih dulu. Persetujuan ulang tidak diminta di sini;
yang dicatat adalah prasyarat persis yang gagal beserta buktinya.

## Bukti aktual (read-only)

### Skrip, cron, lock

- `/usr/local/bin/backup-to-drive.sh` 755 root:root, 8.512 byte,
  sha256 `6cbe6080…d85170` — identik salinan kanonis workspace
  (versi retry 19 Des 08:35; `.bak-20261219-083526-retry` ada di
  `/usr/local/bin`, di luar webroot). Isi: **tanpa flock**, dump
  streaming `mysqldump | gzip | rclone rcat
  crypt:YYYY-MM-DD/mariadb-warganet.sql.gz` (nama tetap per tanggal =
  clobber rerun), retry sekali sesudah 60 detik, tanpa baseline,
  tanpa sidecar sha256, tanpa marker `.complete`, tanpa validator.
  Langkah lain (billing-code, hermes-state, docker-inspect, dll.)
  juga `rcat` nama tetap; retensi langkah 8 `rclone purge` folder
  tanggal >14 hari (folder tgl 01 disimpan ≤92 hari).
- `/usr/local/bin/sync-from-laptopgrt.sh` 755 root:root, sha256
  `c000b0a8…db2b` identik kanonis. Sync memegang `flock -n` fd 9 pada
  `/var/tmp/sync/sync.lock` selama seluruh run termasuk DROP+restore
  DB standby `warganet` (39 tabel terkonfirmasi; sync terakhir
  11:00:41 SELESAI). Backup 04:30 tetap bertabrakan jadwal sync
  `*/30` dan tidak ikut lock itu.
- Cron aktual: `/etc/cron.d/laptopgrt2-backup`
  `30 4 * * * root /usr/local/bin/backup-to-drive.sh` dan
  `/etc/cron.d/laptopgrt2-sync` `*/30 * * * * root
  /usr/local/bin/sync-from-laptopgrt.sh` (keduanya 644 root:root);
  crontab root tanpa ref backup/sync/rclone; tidak ada systemd timer
  backup/sync/rclone; tidak ada proses backup/sync/rclone berjalan
  saat probe. Penulis rclone lokal yang ditemukan hanya
  `backup-to-drive.sh` (+ `.bak`-nya) dan cron di atas.
- Kegagalan nyata hari ini membuktikan celahnya: log backup
  19 Des 04:30:21 `GAGAL: mysqldump exit 3` (tabrakan sync 04:30),
  dan folder remote `crypt:2026-12-19/` kini hanya berisi
  `mariadb-warganet.sql.gz` **10.346 byte** tanpa sidecar/marker —
  artefak parsial yang tidak terbedakan dari backup sah oleh nama.
  Folder tanggal remote ada 2026-12-07 s.d. 2026-12-19; semuanya
  dibiarkan utuh.

### Backend rclone crypt / immutability

- rclone **v1.60.1-DEV** (Debian 13). Config (nilai secret tidak
  dibaca/dicetak): seksi `gdrive` type `drive`, scope **`drive`**
  (akses Drive penuh, bukan `drive.file`), `root_folder_id` ada;
  seksi `crypt` type `crypt` di atas `gdrive:<path>`,
  `filename_encryption=standard`, `directory_name_encryption=true`.
- `rclone backend features crypt:` — `Purge: true`, `Copy: true`,
  `Move: true`, `DuplicateFiles: true`, `Hashes: []`,
  `BucketBased: false`. Tidak ada fitur object-lock/immutability/
  versioning yang terekspos backend; arsip yang sudah terpublish
  dapat ditimpa dan di-purge oleh pemegang token yang sama, dan
  retensi di skrip yang sama memang mem-purge folder lama.
- Flag klien `--immutable` ada di versi ini ("Do not modify files,
  fail if existing files have been modified"), tetapi itu cek sisi
  klien rclone, bukan immutability backend: penulis lain (host lain
  berpola backup sama, akses Drive manual, token scope `drive`)
  tidak terikat flag itu, dan publisher audit96
  (`backup-publish.sh` sha256 `4a457fd3…78df`) belum memakainya.
  Eksklusivitas penulis lintas host/akun **tidak dapat diverifikasi
  dari box ini saja** dan tidak terbukti aktual.

### Permission

- Baik: `/root` 700, `/root/.config/rclone/rclone.conf` 600
  root:root.
- Gagal privat: `/var/tmp/sync` **755**, `sync.lock` **644**,
  dump standby `/var/tmp/sync/warganet.sql` **644** (dump DB billing
  terbaca user lokal non-root; ada user `warganet` uid 1000),
  log backup dan log sync **644**. Direktori stage privat publisher
  (`/root/backup-staging` dsb.) **belum ada** — bisa dibuat 700 saat
  integrasi, tetapi dump sync yang sudah ada tetap terekspos dan
  memperbaikinya berarti mengubah sync, yang dilarang syarat (5).

### Baseline, validator, konsumen

- `baseline-agregat.sql` **tidak ada** di box maupun salinan kanonis
  workspace; audit94 sendiri mencatat isi baseline persis perlu
  persetujuan owner sebelum dipasang. Jadi pasangan dump+baseline
  unik immutable di bawah sync lock belum siap aktual: desain
  audit94 (flock bersama) + audit96 (snapshot per-run 400, marker
  `.complete` sesudah readback, harness iso 25/0) ada sebagai
  kandidat, tetapi komponen baseline-nya belum terdefinisi terpasang.
- `backup-validate.sh` (kandidat audit96 sha256 `f9113362…dcb7a`)
  **belum terpasang** di box; tidak ada ref validator/`.complete` di
  skrip/cron standby. Konsumen retensi aktual adalah purge folder
  tanggal tanpa validasi marker apa pun, dan syarat (5) melarang
  mengubah retensi — jadi konsumen validator untuk retensi tidak
  bisa terpenuhi dalam batas integrasi yang diizinkan. Konsumen
  restore yang ada hanya skrip drill lama di `/root/audit*-restore`
  tanpa validator marker.

## Vonis per prasyarat

| Prasyarat owner | Hasil |
|---|---|
| Publisher eksklusif / immutability aktual | **BLOCK** — backend crypt-di-atas-Drive tidak immutable (Purge/Copy/Move true, tanpa object-lock/versioning terekspos), token scope `drive` penuh, `--immutable` hanya cek klien dan belum dipakai publisher, eksklusivitas penulis lintas host/akun tidak terbukti |
| Dump+baseline unik immutable di bawah sync lock | **BLOCK** — aktualnya dump streaming nama tetap tanpa flock/baseline/marker (terbukti gagal 19 Des 04:30 menyisakan artefak parsial 10.346 byte); definisi baseline agregat belum ada/terpasang |
| Permission privat | **BLOCK (sebagian)** — rclone.conf 600 dan /root 700 lulus, tetapi `/var/tmp/sync` 755, dump sync 644, log 644; stage privat belum ada |
| Konsumen validator | **BLOCK** — validator belum terpasang; retensi purge folder tanpa validasi marker dan tidak boleh diubah menurut syarat |
| Tanpa ubah retention/sync/cron | Terpenuhi sebagai batas (tidak ada yang diubah), tetapi batas ini sekaligus membuat dua BLOCK di atas tidak bisa ditutup dari sisi standby-only |

Karena prasyarat tidak terverifikasi semua, sesuai syarat owner:
**integrasi standby-only tidak dijalankan, satu publish terenkripsi
teramati NOT RUN, restore iso NOT RUN, nol mutasi** (probe hanya
`stat/sha256sum/grep/ls/ps`, `rclone version/backend features/lsf/lsl`
read-only, dan `SELECT COUNT(*)` tabel; nilai secret tidak dibaca).
Produksi billing tidak disentuh; arsip lama 2026-12-07 s.d.
2026-12-19 lestari apa adanya, termasuk artefak parsial hari ini
yang pembersihannya bukan wewenang bagian ini.

## Yang harus berubah agar gerbang ini bisa lulus (fakta, bukan permintaan persetujuan)

1. Bukti immutability backend tujuan (object-lock/versioning yang
   benar-benar menahan overwrite/purge) **atau** kontrak penulis
   eksklusif yang dapat diverifikasi lintas host/akun pemegang
   token, bukan hanya daftar penulis lokal di satu box.
2. Definisi baseline agregat yang terpasang dan disepakati, agar
   dump+baseline di bawah `sync.lock` bisa dijalankan apa adanya.
3. Permission privat artefak dump/log yang sudah ada, yang
   penyelesaiannya menyentuh sync — di luar batas syarat saat ini.
4. Konsumen retensi/restore yang menjalankan validator marker,
   yang untuk retensi berarti mengubah langkah purge — juga di
   luar batas syarat saat ini.

Sampai keempatnya terbukti, backup standby tetap pada kontrak lama
(streaming `rcat` nama tetap, tanpa flock) dengan risiko torn/clobber
yang sudah teramati, dan status keseluruhan tetap NO-GO / RELEASE
HOLD.
