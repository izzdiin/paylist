# Audit89 bagian C — rute/device read-only + restore backup produksi terisolasi

Tanggal: 18 Des 2026, probe 11:24–11:34 WIB.
Status bagian ini: **heartbeat rute produksi segar terbukti; Aquos aktual
terinventaris (bukan bersih, antrean retry hidup); ZTE tidak terdaftar ADB;
endpoint produksi legacy audit80 persis, ingress hold ABSENT; restore backup
produksi Warganet terpreservasi PASS terisolasi; restore backup produksi
v2New NOT RUN/BLOCKED (backup terpreservasi tidak ditemukan).**
Keseluruhan tetap mengikuti register audit88: NO-GO/HOLD, RELEASE HOLD —
bagian ini bukan GO, bukan izin jendela/merge/release/deploy/pilot.

Metode: SSH tunnel cloudflared kunci `muse_bridge` ke laptopgrt
(warganet produksi), stbjkt (v2New produksi), laptopgrt2 (ADB + backup).
Query produksi hanya `SELECT` agregat dalam transaksi READ ONLY; endpoint
hanya `ls`/`sha256sum`/`grep -l` nama berkas; device hanya `adb devices`,
`dumpsys package`, `settings get`, `pidof`, `run-as ls/cat` prefs yang
diurai di host dengan secret tidak pernah dicetak (hanya hadir/tidak) dan
teks notifikasi tidak dibaca. Produksi tidak dimutasi, dump produksi baru
tidak dibuat, antrean/rute Aquos/ZTE tidak dibersihkan, tidak ada
POST/kirim/charge, tidak ada `adb connect` TCP.

## 1. Heartbeat rute g57 — segar, tiga rute enabled

| Endpoint penerima | Route-id heartbeat | Total | Terakhir (WIB) | 24 jam | 2 jam |
|---|---|---:|---|---:|---:|
| Warganet prod `warganet.paylist_log` (laptopgrt) | `354c3ec1-d858-458b-9cac-117969935002` | 4.089 | 18 Des 11:21:34 | 87 | 8 |
| v2New prod `v2.qris_notif_log` (stbjkt) | `68fb176d-8953-4d55-90c5-478234eeabf3` | 4.280 | 18 Des 11:21:34 | 87 | 8 |
| v2New prod `v2.qris_notif_log` (stbjkt) | `cd9fbadf-e73d-4885-a3c9-ce7473c92f1f` | 1.625 | 18 Des 11:21:33 | 90 | 8 |

- Probe 11:25 dan cek ulang 11:34:34/11:34:26: heartbeat terakhir 11:21,
  umur ±13 menit saat cek ulang, masih dalam kadens ±15 menit per rute.
  Naik dari audit88 (08:51) persis ±10 bucket per rute. Pengirim berlabel
  `g57` hidup dan fan-out ke kedua billing berjalan pagi–siang ini.
- Satu-satunya label device heartbeat di kedua DB produksi adalah `g57`.
  Baris heartbeat format lama `hb-<bucket>` (tanpa route-id, Okt–6 Nov,
  satu baris per bucket) di v2New bukan rute tambahan.
- Label `g57` tetap bukan bukti hardware: prefs `device` absen = label
  efektif `g57` (terbukti di Aquos §3, payload antreannya berlabel `g57`).
  Yang terbukti: tiga route-id enabled berlabel `g57`; g57 fisik
  (nama/urutan rute, paket+keyword, versi APK, antrean device, izin
  notifikasi, battery optimisation) tetap **UNKNOWN/NOT RUN** — tidak ada
  jalur ADB/Termux ke g57.
- Event non-heartbeat terakhir kedua billing tetap 17 Des 21:04
  (GoPay Merchant; WG matched terakhir 17 Des 11:19, v2New ShopeePay
  terakhir 16 Des 05:10). Tidak ada pembayaran baru tercatat hari ini
  sampai 11:34.
- Antrean sisi server: ambiguous-unapplied **0**, matched-unapplied **0**
  kedua billing. Logged non-heartbeat belum applied historis WG 39,
  v2New 105 (bukan backlog device). Total log WG 4.164 (max id 4268),
  v2New 6.582 (max id 6847).
- Invarian produksi segar: log 918/919/920 lestari `logged`,
  amount NULL, applied_at NULL di kedua billing; kohort49 Warganet
  **49 (35 NULL + 14 kosong + 0 spasi)**; Dudin payment 1288 PAID
  processed 0, pemasukan 1591 absen / 1592 ada, pelanggan 89049 PAID
  masa 28 poin 82 (decay harian normal dari 29 kemarin).

## 2. Endpoint legacy + ingress hold — legacy persis, hold ABSENT

Hash segar 11:25–11:26 cocok persis baseline audit80/audit88:

- WG container `warganet` `/var/www/html/paylist/`: hanya
  catat/containment_b/containment_release/notify/paylist_apply/
  qris_helper; `notify.php` `6e4682a8…`, `containment_b.php`
  `b73d71ff…`, `containment_release.php` `9ec43cdf…`,
  `paylist_apply.php` `90a9f75d…` (mode 644).
- v2New container `v2New` `/var/www/html/bayarQR/`: berkas legacy saja;
  `notify.php` `7569ac53…`, `containment_b.php` `c87912cb…`,
  `qris_match.php` `e4969090…` (mode 644 www-data).
- Berkas kandidat (`first_delivery_guard.php`, `disburse_guard.php`,
  `release_authority.php`, `route_inventory.php`,
  `paylist-release-authority.json`) **ABSENT** kedua billing.
- Marker jeda `C2_FENCE`, `LEGACY_PAUSE`, `PAYLIST_INGRESS_HOLD`,
  `INGRESS_HOLD`, `route_hold`: **ABSENT** sebagai nama berkas maupun
  isi berkas endpoint kedua billing. Jeda ingress/legacy eksternal
  **belum terpasang**; endpoint legacy masih menerima dan tiga rute
  §1 masih bisa mengirim. Ini tetap gerbang Fase 0/1.

## 3. Aquos — aktual terhubung, 2 rute staging enabled, antrean retry hidup

Berbeda dari audit88 (Aquos NOT RUN, hanya ZTE): pukul 11:26:49 ADB
laptopgrt2 mendaftarkan tepat satu device, **Aquos SH-C02**
(serial `VGOLHMA041407645`, Android 9, usb:1-2, status `device`).
Listener Paylist tersambung 11:26:58, event listener terakhir
11:34:36 — device baru bangun/tercolok sesaat sebelum probe.

- Paylist versionName 2.3 / versionCode 4 (install/update 9 Des 17:32),
  `PaylistListenerService` ada di `enabled_notification_listeners`,
  proses berjalan, prefs `device` absen (label efektif `g57`),
  `seeded=true`, `terminal_outcomes` 13 entri uji poster.
- Rute persis dua, **keduanya enabled**, urutan prefs (kebalikan ZTE):

  | # | Nama | Route-id | URL | Paket | Secret |
  |---|---|---|---|---|---|
  | 0 | Staging B warganet | `e2e-wg-001` | `https://warganet.netter.my.id/paylist/notify.php` | `com.android.shell`, `com.netter.poster` | hadir |
  | 1 | Staging A deV2 | `3bf4fbda-6845-492f-bc16-37f140c7d4dd` | `https://dev2.netter.my.id/bayarQR/notify.php` | `com.android.shell`, `com.netter.poster` | hadir |

  Kata kunci keduanya default. Tidak ada rute produksi dan tidak ada
  paket merchant (GoPay/ShopeePay) — Aquos dalam keadaan ini tidak bisa
  menangkap notifikasi merchant dan antreannya tidak bisa mengkredit
  produksi.
- Antrean **tidak kosong dan sedang retry** (tidak dibersihkan):
  11:27 total 4 item, 11:34 total **6 item** —
  chain payment poster Rp101.618 (route_ids [B,A], next=0,
  attempts 102→**109**, last_try 11:34:17), chain Rp100.950
  (next=1, attempts 86→**93**), dan 4 heartbeat single staging
  (attempts 8/8/3/2) yang menumpuk karena endpoint staging menjawab
  HTTP 502 (Staging B, 11:27) dan timeout (Staging A deV2, 11:34).
  `retry_heartbeat_pending=false`. Aquos bukan instans bersih;
  attempts naik ±1 per ±20 detik selama device terjaga.
- Keputusan membersihkan/menonaktifkan rute/antrean Aquos tetap milik
  owner; bagian ini tidak menyentuhnya.

## 4. ZTE — tidak terdaftar, keadaan aktual UNKNOWN

ADB laptopgrt2 11:26 dan 11:34 hanya mendaftarkan Aquos; ZTE
`320326522265` **tidak terdaftar** (audit88 09:04 ZTE terhubung USB
dengan 2 rute staging enabled + antrean 3 item — itu data pagi ini,
bukan keadaan 11:34). `adb connect` TCP ke ZTE sengaja **NOT RUN**
agar tidak memicu retry antreannya. Keadaan aktual ZTE (rute/antrean/
listener) **UNKNOWN** siang ini; jangan pakai data audit88 sebagai
bukti bersih maupun kotor sekarang.

## 5. Restore backup produksi terpreservasi — WG PASS iso, v2New NOT RUN

### Pencarian backup existing (listing read-only, tanpa dump baru)

- laptopgrt (WG prod): tidak ada berkas dump DB produksi di
  `/root`/`/var/backups` (maxdepth 4); direktori backup audit80 hanya
  `.bak` kode; `/home/warganet/backups-warganet` hanya arsip kode Nov.
- stbjkt (v2New prod): dump yang ada hanya staging deV2
  (`staging-pre-excl*-dev2.sql.gz` 7 Des, backup deny deV2 kecil);
  tidak ada cron backup dan tidak ada dump DB `v2` produksi
  terpreservasi di lokasi yang dicari.
- laptopgrt2: backup staging audit88 terpreservasi
  (`warganet_staging-…090618.sql.gz`), dump lama
  `/root/rebuild/warganet-prod.sql` 3 Des (pra-Dudin/kohort terkini,
  tidak layak invarian snapshot), dan **backup harian Drive**:
  cron `laptopgrt2-backup` 04:30 menjalankan
  `/usr/local/bin/backup-to-drive.sh` (mysqldump DB `warganet`
  standby di laptopgrt2 → gzip → rclone crypt Google Drive,
  streaming tanpa staging lokal). Log 18 Des: dump
  `mariadb-warganet.sql.gz` OK 04:30:10, backup SELESAI 04:30:59.
  Listing rclone read-only: `crypt:2026-12-18/mariadb-warganet.sql.gz`
  **271.547 byte**, 04:30:07; folder harian 9–18 Des ada.
  DB standby itu disinkron dari produksi laptopgrt tiap 30 menit
  (sync 11:00 SELESAI, 39 tabel) — backup ini turunan standby,
  bukan dump langsung dari host produksi.

### Restore terisolasi backup 18 Des (Warganet)

- Unduh hanya berkas itu via rclone crypt existing ke
  laptopgrt2 `/root/audit89c-restore/mariadb-warganet-20261218.sql.gz`
  (direktori 700, berkas 600, luar webroot), 4 detik, ukuran persis
  271.547 byte, SHA256
  `2c455a56015f00da00babac1f21cd695d549a48981e3ba149e1b3286b7c27002`,
  `gzip -t` OK sebelum dan checksum OK sesudah restore. Backup
  hasil unduh dipreservasi, tidak dihapus, tidak disalin ke workspace.
- Container iso `a89c-db-iso`, image lokal `mariadb:10.11.14`
  (tidak pull), `--network none`, 0 port terbit, `--memory=512m`,
  zona +07:00, DB tunggal `a89c_restore_iso`, versi
  `10.11.14-MariaDB-ubu2204`, kata sandi root iso acak tidak dicatat.
  Strip `DEFINER=` hanya pada stream impor.
- Run1 11:29:32–11:31:48: restore rc=0 (39 detik) tetapi keluaran
  invarian tidak tercetak karena stdin skrip termakan perintah
  sebelumnya — dicatat apa adanya, tidak diklaim. Run2 11:32:17–
  11:34:04 mengulang restore dari backup terpreservasi lokal yang
  sama (checksum diverifikasi dulu): siap 45 detik, restore rc=0
  **58 detik**, invarian tercetak penuh, cleanup container sisa 0.
  Durasi terpengaruh beban paralel bagian audit89 lain di host sama.
- Invarian snapshot iso (run2):

  | Invarian | Nilai iso |
  |---|---|
  | Tabel / trigger | 39 / 0 |
  | `paylist_log` total / max id / terakhir | 4.134 / 4238 / 18 Des 03:52:06 |
  | Heartbeat rute WG `354c3ec1…` | 4.059, terakhir 03:52:06 |
  | Ambiguous/matched unapplied | 0 / 0 |
  | Log 918/919/920 | ketiganya `logged`, amount NULL, applied NULL |
  | Kohort49 | **49 = 35 NULL + 14 kosong + 0 spasi** |
  | payment / pemasukan / pelanggan | 1.101 / 1.252 / 63 |
  | Dudin payment 1288 | PAID, processed 0, metode qris |
  | Dudin pemasukan 1591 / 1592 | absen / ada (tepat satu kredit) |
  | Dudin pelanggan 89049 | PAID, masa 29, poin 82 |
  | Dudin log 4115 | matched |

- Batas snapshot: isi backup adalah standby sesudah sync 04:00
  (log terakhir 03:52, hitungan payment/pemasukan sama dengan
  audit81 malam 17 Des), bukan produksi 11:34. Dump backup 04:30:06
  berjalan bersamaan sync restore 04:30:08–04:30:37 ke DB standby
  yang sama — tabrakan jadwal nyata; snapshot kali ini koheren
  (restore rc=0 + invarian persis), tetapi keatomikan seluruh tabel
  tidak dibuktikan dan tabrakan 04:30 backup-vs-sync layak
  dijadwalkan ulang owner di luar jendela.
- Verdict restore: **PASS untuk backup produksi Warganet
  terpreservasi 18 Des** (turunan standby) ke iso network-none
  dengan invarian kohort49/Dudin/918-920 persis. Ini menutup
  "restore backup produksi NOT RUN" audit88 **hanya untuk scope
  Warganet**; ia bukan bukti restore v2New dan bukan GO.

### v2New: NOT RUN / BLOCKED

Tidak ditemukan backup DB `v2` produksi terpreservasi (lokal maupun
cron/Drive yang terinventaris) untuk di-restore tanpa membuat dump
produksi baru. Sesuai batas tugas, dump baru tidak dibuat dan hasil
tidak difabrikasi: restore backup produksi v2New tetap
**NOT RUN/BLOCKED** sampai owner mengizinkan dump terpreservasi
v2New atau menunjuk lokasi backup existing lain.

## Register bagian C

| Butir | Status |
|---|---|
| Heartbeat 3 rute enabled berlabel g57 | TERBUKTI segar 11:21, kadens ±15 mnt, fan-out 2 billing |
| g57 fisik (rute/APK/antrean/izin) | UNKNOWN / NOT RUN |
| Aquos aktual | TERBUKTI terhubung 11:26, 2 rute staging enabled, antrean 6 retry hidup, bukan bersih |
| ZTE aktual | UNKNOWN (tidak terdaftar ADB 11:34; TCP NOT RUN) |
| Endpoint produksi | TERBUKTI legacy audit80 persis, kandidat ABSENT |
| Ingress hold / jeda legacy | FAIL/ABSENT — belum terpasang |
| Antrean server ambiguous/matched-unapplied | 0/0 kedua billing; 918/919/920 lestari |
| Restore backup produksi Warganet | **PASS iso** (snapshot standby 04:00, kohort49/Dudin/918-920 persis, cleanup 0) |
| Restore backup produksi v2New | **NOT RUN / BLOCKED** (backup terpreservasi tidak ditemukan; dump baru tidak dibuat) |
| Tabrakan backup 04:30 vs sync 04:30 | TERBUKTI jadwal; snapshot koheren kali ini, risiko torn dump belum tertutup |

Artefak host: backup terpreservasi + checksum + skrip restore di
laptopgrt2 `/root/audit89c-restore/` (700/600, tidak dihapus).
Log probe tersanitasi bagian ini diringkas di berkas ini; tidak ada
secret/teks notifikasi/data pelanggan di dalamnya.
