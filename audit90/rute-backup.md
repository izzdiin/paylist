# Audit90 bagian C — backup v2New existing + rute/ingress read-only

Tanggal: 18 Des 2026, probe 14:00–14:03 WIB.
Menjawab re-audit audit89 (`review-7832932714.txt`) poin 5–6, di atas
`audit89-work/rute-restore.md`.
Status bagian ini: **backup v2New existing DITEMUKAN (koreksi audit89) —
dump harian `--all-databases` stbjkt ke Drive crypt, segar 18 Des 02:00,
tetapi restore terisolasi v2New tetap NOT RUN; heartbeat 3 rute segar
13:51; g57 fisik UNKNOWN, inventaris dibantu owner belum tersedia; Aquos
masih terhubung ADB, ZTE tidak terdaftar; ingress hold tetap FAIL/ABSENT
kedua billing.**
Keseluruhan tetap NO-GO/HOLD, RELEASE HOLD — bagian ini bukan GO, bukan
izin jendela/merge/release/deploy/pilot.

Metode: baca review poin 5–6 + rute-restore audit89; cari lokasi backup
tercatat workspace/memori (termasuk salinan kanonis
`~/workspace/backup-plan-stbjkt-stbjkt2/`); SSH tunnel cloudflared kunci
`muse_bridge` read-only ke stbjkt (v2New produksi), laptopgrt (Warganet
produksi), laptopgrt2 (ADB + log backup). Query produksi hanya `SELECT`
agregat dalam transaksi READ ONLY (tanpa teks notifikasi/data pelanggan);
endpoint hanya `ls`/`sha256sum`/`grep -l`; device hanya `adb devices -l`.
Backup produksi baru TIDAK dibuat, tidak ada yang dihapus, antrean/rute
device tidak disentuh, tidak ada POST/kirim/charge, tidak ada
`adb connect` TCP, dump Drive TIDAK diunduh.

## 1. Backup v2New existing — DITEMUKAN di Drive crypt stbjkt (koreksi audit89)

Audit89 menyimpulkan "tidak ada cron backup dan tidak ada dump DB `v2`
produksi terpreservasi di lokasi yang dicari" di stbjkt. Probe hari ini
menemukan yang terlewat: cron root stbjkt `0 2 * * *`
`/usr/local/bin/backup-to-drive.sh` (mode 700, sejak 17 Nov; salinan
kanonis tercatat di workspace `backup-plan-stbjkt-stbjkt2/`).

- Isi skrip (diredaksi): `mysqldump -u root --all-databases
  --single-transaction --quick --events --routines --triggers | gzip |
  rclone rcat crypt:<tanggal>/mariadb-all.sql.gz`, streaming tanpa
  staging lokal; dilanjutkan sesi WA, docker inspect, crontab/services,
  prune retensi 15 hari.
- DB `v2` produksi ada di MariaDB host stbjkt yang sama (`SHOW
  DATABASES` read-only: termasuk `v2`, `deV2`, `iqra`, `rt12`, `shnet`,
  dll.), jadi termasuk dalam `--all-databases`. Ini dump langsung dari
  host produksi, bukan turunan standby seperti backup Warganet.
- Bukti segar 18 Des: log `/var/log/backup-to-drive.log`
  `mariadb-all.sql.gz OK` 02:00:59, `backup stbjkt 2026-12-18 SELESAI`
  02:02:42 (16–17 Des juga SELESAI, tanpa GAGAL pada rentang itu).
  Listing rclone read-only: `crypt:2026-12-18/mariadb-all.sql.gz`
  **29.323.317 byte**; folder harian tersedia 1 Des dan 4–18 Des
  (2–3 Des sudah ter-prune retensi 15 hari oleh skrip itu sendiri —
  bukan penghapusan oleh audit ini).
- Dump lokal di stbjkt tetap hanya staging deV2
  (`staging-pre-excl*-dev2.sql.gz` 7 Des, backup deny deV2 kecil 16 Des)
  di `/root`/`/var/backups`/`/home` maxdepth 4 — tidak ada dump `v2`
  lokal terpreservasi. Satu-satunya salinan existing adalah Drive crypt
  di atas.
- Batas konsistensi (jujur): `--single-transaction` memberi snapshot
  konsisten per tabel InnoDB dalam satu transaksi dump; konsistensi
  lintas-skema dalam `--all-databases` dan cakupan tabel non-InnoDB
  **UNKNOWN** (engine mix tidak diperiksa). Belum ada metadata snapshot,
  cek tabel/trigger/skema, maupun cek antrean/ledger terhadap baseline
  read-only seperti diminta poin 5 — itu hanya bisa dibuktikan lewat
  restore terisolasi.

### Restore terisolasi v2New — NOT RUN (menunggu otorisasi owner)

Kandidat exact sudah teridentifikasi (`crypt:2026-12-18/mariadb-all.sql.gz`,
29.323.317 byte, dump 02:00:06–02:00:59). Restore TIDAK dijalankan pada
bagian ini: tugas audit90-C read-only dan tidak memuat izin mengunduh
dump `--all-databases` (isinya seluruh DB stbjkt, bukan hanya `v2` —
termasuk data pelanggan DB lain) ke host lain untuk restore iso.
Yang dibutuhkan owner, salah satu: (a) otorisasi eksplisit unduh berkas
itu ke laptopgrt2 (700/600, luar webroot) + restore container
network-none + cek invarian `v2` (tabel/trigger, kohort/antrean/ledger,
918/919/920) seperti pola audit89 Warganet; atau (b) otorisasi membuat
backup konsisten khusus `v2` terproteksi. Sampai itu, gerbang restore
v2New poin 5 tetap **NOT RUN/BLOCKED**, dan backup Warganet tidak
dianggap menutup v2New.

## 2. Backup Warganet — status audit89 berdiri, tabrakan jadwal belum diperbaiki

- Restore iso backup Warganet 18 Des audit89 (PASS sempit, snapshot
  standby ~04:00, 39 tabel/0 trigger, kohort49/Dudin/918-920 persis)
  tidak diulang; artefak terpreservasi di laptopgrt2
  `/root/audit89c-restore/` masih ada (dump 271.547 byte mode 600 +
  checksum + skrip, listing read-only 14:01).
- Backup harian laptopgrt2 18 Des terverifikasi SELESAI 04:30:59 dari
  log (menutup "penyelesaiannya belum terverifikasi" di memori).
- Tabrakan jadwal masih terbukti dari cron aktual laptopgrt2: backup
  `30 4 * * *` dan sync `*/30 * * * *`; log 18 Des sync restore
  04:30:08–04:30:37 tumpang tindih dump backup 04:30. Perbaikan
  (serialisasi sync/dump atau geser jadwal) **belum dikerjakan** —
  tetap tugas terbatas terpisah keputusan owner, di luar jendela.
  Konsistensi backup konsisten segar Warganet sesuai poin 5 karenanya
  tetap **FAIL/terbuka** (snapshot kemarin koheren, keatomikan tidak
  dibuktikan).

## 3. Rollback audit80 — inventaris hash segar PASS, eksekusi NOT RUN

Hash endpoint produksi 14:02 cocok persis baseline audit80/audit89:

- v2New container `v2New` `/var/www/html/bayarQR/`: `notify.php`
  `7569ac53…`, `containment_b.php` `c87912cb…`, `qris_match.php`
  `e4969090…`; berkas legacy saja (catat/containment_b/
  containment_release/decode/index/notify/qris/qris_apply/qris_match/
  simulasi + assets).
- Warganet container `warganet` `/var/www/html/paylist/`: `notify.php`
  `6e4682a8…`, `containment_b.php` `b73d71ff…`,
  `containment_release.php` `9ec43cdf…`, `paylist_apply.php`
  `90a9f75d…`; hanya 6 berkas legacy.
- Berkas kandidat (`first_delivery_guard.php`, `disburse_guard.php`,
  `release_authority.php`, `route_inventory.php`,
  `paylist-release-authority.json`) **ABSENT** kedua billing.
- Jadi sisi "old hash/absent-file" rollback audit80 terinventaris exact
  dan segar (**PASS inventaris**); prosedur rollback-nya sendiri dan
  preservasi catatan finansial baru **NOT RUN** (tidak ada yang
  di-rollback/diuji pada bagian read-only ini), anggaran jendela
  termasuk rollback + abort cutoff belum diukur di bagian ini.

## 4. Heartbeat rute — segar 13:51, tiga rute enabled berlabel g57

Probe 14:02 WIB, transaksi READ ONLY:

| Endpoint penerima | Route-id heartbeat | Total baris memuat route-id | Terakhir (WIB) |
|---|---|---:|---|
| Warganet prod `warganet.paylist_log` | `354c3ec1-d858-458b-9cac-117969935002` | 4.100 | 18 Des 13:51:40 |
| v2New prod `v2.qris_notif_log` | `68fb176d-8953-4d55-90c5-478234eeabf3` | 4.287 | 18 Des 13:51:40 |
| v2New prod `v2.qris_notif_log` | `cd9fbadf-e73d-4885-a3c9-ce7473c92f1f` | 1.632 | 18 Des 13:51:39 |

- Umur heartbeat terakhir ±11 menit saat probe, dalam kadens ±15 menit
  per rute; fan-out ke kedua billing hidup siang ini. Total log WG
  4.172 (max id 4276), v2New 6.596 (max id 6861). Satu-satunya label
  device aktif kedua DB adalah `g57` (label lama `uji-faseb`/
  `uji-topup` Nov di WG bukan rute aktif).
- Catatan kejujuran hitungan: kenaikan total v2New dari audit89
  (+14) persis sama dengan kenaikan dua rute v2New (+7+7); kenaikan
  total WG (+8) lebih kecil dari kenaikan hitungan route-id WG (+11),
  jadi definisi hitungan route-id audit89 vs probe ini mungkin tidak
  identik — sebabnya **UNKNOWN**, tidak dipakai sebagai bukti selain
  kesegaran `MAX(received_at)` yang terbukti langsung.
- Antrean sisi server: ambiguous-unapplied **0**, matched-unapplied
  **0** kedua billing (unapplied hanya berstatus `logged`).
  918/919/920 lestari `logged`, amount NULL, applied_at NULL kedua
  billing.
- Label `g57` tetap bukan bukti hardware (prefs `device` absen =
  label efektif `g57`, terbukti di Aquos audit89). g57 fisik — identitas
  APK/sumber, nama+urutan rute, paket+keyword, antrean pending, izin
  notifikasi, battery optimisation — tetap **UNKNOWN/NOT RUN**.
  Inventaris read-only dibantu owner yang diminta poin 6 **belum
  tersedia** (tidak ada catatan inventaris g57 di tugas/workspace yang
  dicari); tidak ada device yang dibangunkan/diubah untuk audit ini.

## 5. Aquos / ZTE — status tercatat + cek ADB segar

- ADB laptopgrt2 14:01 dan 14:02: tepat satu device, **Aquos SH-C02**
  (serial `VGOLHMA041407645`, usb:1-2, status `device`) — masih
  terhubung sejak inventaris audit89 11:26. Prefs/antrean Aquos TIDAK
  dibaca ulang pada bagian ini (menghindari memicu retry/mutasi);
  status tercatat terakhir audit89 11:34: Paylist 2.3 (vc4), listener
  enabled, 2 rute staging enabled (`e2e-wg-001` Staging B warganet,
  `3bf4fbda…` Staging A deV2; paket poster/shell, tanpa rute produksi/
  paket merchant), antrean 6 item retry hidup — **bukan instans
  bersih**. Keadaan antrean Aquos pukul 14:02 **UNKNOWN** (tidak
  diukur ulang); keputusan membersihkan/menonaktifkan tetap milik
  owner, tidak disentuh.
- ZTE `320326522265` **tidak terdaftar** ADB 14:01–14:02 (sama seperti
  11:34 audit89). `adb connect` TCP sengaja **NOT RUN** agar tidak
  memicu retry antreannya. Keadaan aktual ZTE (rute/antrean/listener,
  termasuk bukti tereksklusi dari rute produksi) **UNKNOWN**; data
  audit88 pagi tidak dipakai sebagai bukti sekarang.

## 6. Ingress hold / jeda legacy — FAIL/ABSENT kedua billing

Marker `C2_FENCE`, `LEGACY_PAUSE`, `PAYLIST_INGRESS_HOLD`,
`INGRESS_HOLD`, `route_hold` **ABSENT** sebagai isi berkas endpoint
kedua billing (grep read-only 14:02, rc=1 = tidak ada yang cocok), dan
tidak ada berkas jeda di direktori endpoint §3. Endpoint legacy audit80
masih menerima dan tiga rute §4 masih mengirim. Demonstrasi jeda
eksternal dengan antrean durable + semantik retry melalui
rollback/resume (tanpa event live) **NOT RUN** — tetap gerbang Fase
0/1 yang FAIL sesuai poin 6. Refresh F0 pukul 20:30 WIB (hash, flag
containment, antrean read-only) belum jatuh tempo pada probe ini;
angka §3–§4 adalah baseline siang, bukan pengganti refresh 20:30.

## Register bagian C

| Butir | Status |
|---|---|
| Backup v2New existing | **PASS ditemukan** — `crypt:2026-12-18/mariadb-all.sql.gz` 29.323.317 B, dump langsung host produksi `--all-databases --single-transaction --events --routines --triggers`, SELESAI 02:02:42; koreksi atas kesimpulan audit89 |
| Konsistensi lintas-skema / non-InnoDB backup v2New | UNKNOWN (belum diperiksa) |
| Restore terisolasi v2New | **NOT RUN / BLOCKED** — kandidat exact teridentifikasi; unduh dump all-DB + restore iso butuh otorisasi owner |
| Backup konsisten segar Warganet (poin 5) | FAIL/terbuka — tabrakan cron backup 04:30 vs sync */30 masih terbukti; restore iso audit89 PASS sempit berdiri |
| Inventaris hash/absent rollback audit80 | PASS segar 14:02 kedua billing; eksekusi rollback + anggaran jendela NOT RUN |
| Heartbeat 3 rute enabled berlabel g57 | TERBUKTI segar 13:51:40, kadens ±15 mnt, fan-out 2 billing |
| g57 fisik + inventaris dibantu owner | UNKNOWN / NOT RUN — inventaris owner belum tersedia |
| Aquos | TERBUKTI terhubung ADB 14:02; tercatat 11:34: 2 rute staging enabled, antrean 6 retry, bukan bersih; antrean 14:02 UNKNOWN |
| ZTE aktual | UNKNOWN (tidak terdaftar ADB; TCP NOT RUN) |
| Ingress hold / jeda legacy eksternal | **FAIL/ABSENT** kedua billing; demonstrasi pause/rollback/resume NOT RUN |
| Antrean server ambiguous/matched-unapplied | 0/0 kedua billing; 918/919/920 lestari |
| Refresh F0 20:30 WIB | NOT RUN (belum jatuh tempo) |

Tidak ada backup produksi dibuat, tidak ada berkas dihapus, tidak ada
mutasi produksi/device/antrean, tidak ada publish/post pada bagian ini.
