# Audit78 — Persiapan migrator Warganet di laptopgrt: FAIL verifikasi skrip audit77, lalu PASS rerun skrip perbaikan audit78; DDL/port tidak dijalankan

**Tanggal:** 17 Desember 2026, 06:52–06:57 WIB. **Host:** laptopgrt
(`warganet-AOHAPPY`), SSH root via tunnel kunci `muse_bridge`.
**Status akhir: PASS** — rerun idempoten skrip perbaikan
`audit78-persiapan-migrator-laptopgrt.sh` SHA256
`da7b4fc0aeb528e52ea5344952744f189766ac214fa1eef13650f46023617d0d`
rc=0, baris `SELESAI: persiapan migrator PASS` tercetak
06:56:28 WIB (addendum di bawah). Catatan FAIL run pertama
skrip audit77 dipertahankan utuh sesudah paragraf ini.
DDL migrasi dan port produksi **tidak** dijalankan (dilarang
siang ini; jendela 22:30–23:30 WIB). Cron deny tetap nonaktif.
Containment ON, checkout OFF, log 918/919/920 lestari.

## Skrip dan hash

- Lokal `audit77-persiapan-migrator-laptopgrt.sh` SHA256
  `2f95b021c34ff839790b5866578b4cfebd7895fd4af2908531f29fa02c38b37f`
  — persis yang disyaratkan.
- Transfer ke `/root/audit77-persiapan-migrator-laptopgrt.sh`
  (600 root), SHA256 sesudah transfer persis sama, `bash -n` OK.
- Backup sebelum mutasi, di luar webroot:
  `/root/paylist-audit78-backup-20261217-065342/` (700 root)
  berisi `pre-state.txt` (stat target + hash containment +
  cron.d sebelum) dan `app-warganet-backups.bak/` (salinan
  `cp -a` 1,9M direktori backup lama). Berkas target lain
  semuanya ABSENT sebelum run, jadi tidak ada `.bak` berkas
  yang perlu dibuat.

## Output run (06:53:55–06:53:57 WIB, rc=1)

```
Koneksi admin DB OK (identitas tidak dicetak).
DB warganet: tabel=39 trigger=0 tabel_kandidat=0 versi=10.11.14-MariaDB-0ubuntu0.24.04.1 log_bin=0
Akun migrator dibuat; password tersimpan hanya di /root/.paylist-migrator-wg.cnf (600 root).
SHOW GRANTS migrator:
  GRANT USAGE ON *.* TO `paylist_migrator_wg`@`localhost` IDENTIFIED BY PASSWORD '<redacted>'
  GRANT SELECT, INSERT, CREATE, ALTER, CREATE TEMPORARY TABLES, TRIGGER ON `warganet`.* TO `paylist_migrator_wg`@`localhost`
STOP: grant fase DDL tidak persis template audit72, STOP
SCRIPT_RC=1
```

Catatan: output mentah skrip mencetak hash password MariaDB pada
baris USAGE; nilai itu tidak dicatat di berkas ini maupun laporan.

## Akar FAIL

Bukan grant berlebih/kurang. Set privilege persis template
audit72 (SELECT, INSERT, CREATE, ALTER, TRIGGER,
CREATE TEMPORARY TABLES pada `warganet.*` saja, dua baris
termasuk USAGE, tanpa ALL/SUPER/GRANT OPTION/DROP/UPDATE/
DELETE/INDEX). MariaDB 10.11.14 menampilkan urutan
`…, CREATE TEMPORARY TABLES, TRIGGER`, sedangkan regex
verifikasi skrip menuntut urutan `…, TRIGGER,
CREATE TEMPORARY TABLES`, sehingga grep gagal dan skrip STOP
fail-closed. Rerun skrip yang sama akan STOP di titik yang sama;
perbaikan butuh versi skrip baru (hash baru) yang menerima
urutan tampil MariaDB atau memeriksa set privilege tanpa
bergantung urutan. Sesudah itu rerun idempoten: akun sudah ada,
password tidak diganti, grant/direktori tidak berubah.

Seksi direktori skrip berjalan sebelum verifikasi akhir, jadi
state di bawah sudah terpasang meski rc=1. Cek internal skrip
sesudah titik STOP (login migrator, smoke, negatif DROP, cetak
stat) NOT RUN di dalam skrip; semuanya diverifikasi independen
read-only di bawah.

## Verifikasi independen sesudah run (06:54 WIB, read-only)

| Butir | Hasil |
|---|---|
| Akun | `paylist_migrator_wg`@`localhost` saja, tidak ada host lain |
| SHOW GRANTS | persis 2 baris: USAGE `*.*` + `SELECT, INSERT, CREATE, ALTER, CREATE TEMPORARY TABLES, TRIGGER` pada `warganet.*` |
| Login migrator | OK, `paylist_migrator_wg@localhost`, DB `warganet` |
| Smoke DB | tabel=39, trigger=0, tabel kandidat migrasi=0 (DDL belum jalan) |
| Log 918/919/920 | ketiganya `logged`, `amount=NULL`, `applied_at=NULL` — lestari |
| Negatif DROP | ditolak: `ERROR 1142 (42000) DROP command denied` |
| `/opt/paylist-prod` | 700 root:root |
| `/usr/local/app/app-warganet-backups/audit-jendela` | 700 root:root, kosong |
| `/root/.paylist-migrator-wg.cnf` | 600 root:root, 126 byte (isi tidak dibaca/dicetak) |
| `/var/log/paylist-deny.log` | 600 root:root, 0 byte |
| `/etc/tmpfiles.d/paylist-deny.conf` | 644 root, `d /run/paylist-deny 0700 root root -`; `/run/paylist-deny` 700 root |
| `/etc/logrotate.d/paylist-deny` | 644 root, weekly rotate 8, create 0600 root |
| Cron deny | NONAKTIF: hanya `/opt/paylist-prod/deny-refresh.cron.disabled` (600 root, kedua baris cron ter-komentar menit 7/17); `/etc/cron.d/` tetap hanya anacron, e2scrub_all, php, zfsutils-linux; tidak ada `paylist-deny-refresh` |
| Containment ON | hash persis audit62 sebelum=sesudah: `containment_b.php 41e2f37a…`, `notify.php 0044c922…`, `paylist_apply.php 90a9f75d…` |
| Checkout OFF | `PAYLIST_MIDTRANS_CHECKOUT_ENABLED` UNSET di container produksi `warganet`; tidak ada berkas PHP produksi yang mereferensikan env itu |
| Smoke HTTP :3100 | root 302 → `/login.php`, login 200, notify GET 405 |

## Efek samping yang dicatat

Skrip menjalankan `install -d -o root -g root -m 700` pada
direktori induk backup, sehingga
`/usr/local/app/app-warganet-backups` berubah dari
775 `warganet:warganet` menjadi 700 `root:root`. User
`warganet` tidak lagi bisa mengakses backup lama di dalamnya
(audit54/55/62b). Metadata sebelum tercatat di `pre-state.txt`
dan salinan utuh ada di
`/root/paylist-audit78-backup-20261217-065342/app-warganet-backups.bak/`.
Pemulihan owner/mode induk adalah keputusan owner/parent;
tidak diubah sepihak di run ini.

## Kesimpulan

**FAIL** sebagai gerbang skrip (rc=1, PASS tidak tercetak),
**state substantif persis maksud persiapan**: akun migrator
grant sempit, cnf 600 root, direktori root-owned, cron deny
nonaktif, tanpa DDL/port, 918/919/920 lestari, containment ON,
checkout OFF. Langkah berikut yang dibutuhkan sebelum jendela
22:30: skrip perbaikan verifikasi grant (hash baru) lalu rerun
idempoten sampai PASS tercetak, plus keputusan soal
owner/mode direktori induk backup di atas.

## Addendum perbaikan + rerun — PASS (17 Des 2026, 06:55–06:57 WIB)

Skrip baru `audit78-persiapan-migrator-laptopgrt.sh` (14.371 byte,
SHA256 `da7b4fc0aeb528e52ea5344952744f189766ac214fa1eef13650f46023617d0d`),
turunan audit77 dengan tiga perbaikan, tanpa perubahan lain:

1. **Verifikasi grant urutan MariaDB persis, ter-anchor penuh.**
   Regex `^GRANT SELECT, INSERT, CREATE, ALTER, CREATE TEMPORARY
   TABLES, TRIGGER ON \`warganet\`.* TO
   \`paylist_migrator_wg\`@\`localhost\`$` dan baris USAGE
   ter-anchor serupa; tetap tepat 2 baris. Privilege ekstra,
   `WITH GRANT OPTION`, user/host/DB lain, atau urutan lain =
   STOP. Urutan tulis `GRANT_DDL` diselaraskan ke urutan tampil.
2. **Redaksi hash password.** Output SHOW GRANTS melewati
   `sed -E` yang mengganti `IDENTIFIED BY PASSWORD '<hash>'`
   menjadi `IDENTIFIED BY PASSWORD '<redacted>'` sebelum dicetak;
   hash tidak lagi masuk output/log.
3. **Induk backup tidak dijadikan root.** Baris
   `install -d -o root` pada induk dihapus. Induk
   `/usr/local/app/app-warganet-backups`: belum ada → dibuat
   775 `warganet:warganet`; sudah 775 `warganet:warganet` →
   tidak disentuh; 700 `root:root` (efek samping audit77 yang
   diketahui) → dipulihkan ke 775 `warganet:warganet`; state
   lain → STOP. Subdirektori `audit-jendela` tetap 700
   `root:root`. Catatan residual: induk 775 milik `warganet`
   berarti user itu dapat me-rename/menghapus subdirektori
   `audit-jendela` meski modenya 700 root — konsekuensi
   pemulihan state asal, dicatat apa adanya.

Uji lokal sebelum transfer: `bash -n` PASS, `DRY_RUN=1` PASS,
uji stub mysql/hostname/id (path dialihkan ke `/tmp`, owner
induk stub `root` karena VM tidak punya user `warganet`):
run dari induk 700 root → pulih 775 + PASS rc=0, rerun
idempoten PASS rc=0, cnf tidak berubah, hash stub tidak
tercetak (`<redacted>` tercetak), negatif privilege ekstra
SUPER STOP rc=1, negatif `WITH GRANT OPTION` STOP rc=1.
Shellcheck NOT RUN (tidak tersedia di VM).

Backup sebelum mutasi rerun, di luar webroot:
`/root/paylist-audit78-fix-backup-20261217-065600/` (700 root)
berisi `pre-state.txt` (stat target, isi induk nama saja,
cron.d, grant teredaksi, hitung DB, 918/919/920, hash
containment, checkout bool), `cnf.sha256.before` +
`containment.sha256.before` (600, hash cnf tidak dicetak),
dan `.bak` berkas yang ditimpa skrip
(`paylist-deny.tmpfiles.conf.bak`, `paylist-deny.logrotate.bak`,
`deny-refresh.cron.disabled.bak`, `paylist-deny.log.bak`).
Probe read-only 06:55:38 WIB mengonfirmasi state persis
catatan FAIL di atas sebelum backup.

Transfer scp root via tunnel ke
`/root/audit78-persiapan-migrator-laptopgrt.sh` (600 root),
SHA256 sesudah transfer persis hash lokal di atas,
`bash -n` remote OK (06:56:21 WIB).

Output rerun (06:56:26–06:56:28 WIB, rc=0):

```
Koneksi admin DB OK (identitas tidak dicetak).
DB warganet: tabel=39 trigger=0 tabel_kandidat=0 versi=10.11.14-MariaDB-0ubuntu0.24.04.1 log_bin=0
Akun migrator sudah ada; verifikasi grant + login, password tidak diganti.
Induk backup dipulihkan dari 700 root:root ke 775 warganet:warganet (efek samping audit77).
SHOW GRANTS migrator (hash password diredaksi):
  GRANT USAGE ON *.* TO `paylist_migrator_wg`@`localhost` IDENTIFIED BY PASSWORD '<redacted>'
  GRANT SELECT, INSERT, CREATE, ALTER, CREATE TEMPORARY TABLES, TRIGGER ON `warganet`.* TO `paylist_migrator_wg`@`localhost`
Login migrator OK: paylist_migrator_wg@localhost  warganet
Smoke read-only: tabel=39 log918/919/920_logged=3
Negatif DROP ditolak server: OK
700 root:root /opt/paylist-prod
775 warganet:warganet /usr/local/app/app-warganet-backups
700 root:root /usr/local/app/app-warganet-backups/audit-jendela
600 root:root /root/.paylist-migrator-wg.cnf
600 root:root /var/log/paylist-deny.log
600 root:root /opt/paylist-prod/deny-refresh.cron.disabled
SELESAI: persiapan migrator PASS. DDL migrasi BELUM dijalankan.
SCRIPT_RC=0
```

Pemeriksaan output: `persiapan migrator PASS` 1×,
`IDENTIFIED BY PASSWORD '<redacted>'` 1×, hash mentah sesudah
`IDENTIFIED BY PASSWORD` tidak ada.

Verifikasi independen sesudah rerun (06:56:38 WIB, read-only):

| Butir | Hasil |
|---|---|
| Grant | persis 2 baris teredaksi seperti output di atas; akun hanya `paylist_migrator_wg`@`localhost` |
| Password/cnf | `cnf_unchanged=yes` (`sha256sum -c` vs sebelum, hash tidak dicetak); 600 root, 126 byte — password tidak diganti |
| Induk backup | 775 `warganet:warganet` (pulih); `audit-jendela` 700 `root:root`, kosong |
| Direktori/berkas | `/opt/paylist-prod` 700 root; deny log 600 root 0 byte; tmpfiles 644; logrotate 644; `/run/paylist-deny` 700 root |
| Cron deny | NONAKTIF: `/etc/cron.d/` hanya anacron, e2scrub_all, php, zfsutils-linux; template disabled 600 root, 2 baris cron ter-komentar, 0 baris aktif |
| DB/smoke | MariaDB 10.11.14, log_bin=0, server_id=1, tabel=39, trigger=0, tabel kandidat=0 (DDL belum jalan); login migrator OK; negatif DROP ditolak |
| Log 918/919/920 | ketiganya `logged`, `amount=NULL`, `applied_at=NULL` — lestari |
| Containment ON | `sha256sum -c` vs sebelum rerun: `containment_b.php`, `notify.php`, `paylist_apply.php` semua OK (tidak berubah) |
| Checkout OFF | `PAYLIST_MIDTRANS_CHECKOUT_ENABLED` UNSET di container produksi `warganet` |
| Smoke HTTP :3100 | root 302 → `/login.php`, login 200, `GET /paylist/notify.php` 405 |

**Kesimpulan akhir: PASS.** Persiapan migrator selesai dan
terverifikasi; induk backup pulih ke state asal; tidak ada
DDL/port produksi, cron deny tetap nonaktif, containment ON,
checkout OFF, 918/919/920 lestari. Langkah berikut tetap
gerbang jendela 22:30–23:30 WIB sesuai checklist (grant
runtime + aktivasi cron hanya di dalam jendela sesudah
DDL/verify PASS).
