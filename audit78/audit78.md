# Audit78 — Persiapan jendela Warganet Kamis 17 Des 2026 22:30–23:30 WIB: migrator PASS rerun skrip perbaikan, exporter PASS persiapan nonaktif, backup/restore drill BLOCKED belum dijalankan

**Tanggal:** 17 Desember 2026. **Status: HOLD preflight, bukan
RELEASE APPROVED**, bukan izin merge/pilot/rilis umum/capture/
replay antrean lama/kirim live/charge nyata. Jendela Warganet
**Kamis 17 Desember 2026 22:30–23:30 WIB**; v2New **Jumat
18 Desember 2026 02:00–03:30 WIB, preflight mulai 00:30**,
hanya sesudah Warganet terverifikasi. DDL/port produksi tidak
dijalankan siang ini; cron deny produksi tidak diaktifkan;
checkout Midtrans OFF, containment B ON, log 918/919/920
lestari, `min_writer_version=1`, B14/CAPTURE false, Tripay
deferred, D19 owner, D35 alert disabled.

Berkas bukti bundle ini: `audit78-migrator.md`,
`audit78-exporter.md`, `audit78-jadwal.md`, dan skrip perbaikan
`audit78-persiapan-migrator-laptopgrt.sh`. Checklist fase
operatif (`audit75-checklist.md` revisi) dan `audit73-jadwal.md`
revisi sudah terpublish lebih dulu di direktori `audit78/` yang
sama (lihat butir 4).

## 1) Migrator Warganet — PASS rerun skrip perbaikan

Rerun idempoten skrip perbaikan
`audit78-persiapan-migrator-laptopgrt.sh` (14.371 byte, SHA256
`da7b4fc0aeb528e52ea5344952744f189766ac214fa1eef13650f46023617d0d`)
di laptopgrt **rc=0**, baris `SELESAI: persiapan migrator PASS`
tercetak 06:56:28 WIB. Akun `paylist_migrator_wg`@`localhost`
grant sempit persis template audit72 (tepat 2 baris: USAGE +
`SELECT, INSERT, CREATE, ALTER, CREATE TEMPORARY TABLES, TRIGGER`
pada `warganet.*` saja; tanpa ALL/SUPER/GRANT OPTION/DROP/
UPDATE/DELETE/INDEX), password tidak diganti (cnf 600 root
tidak berubah), login migrator OK, negatif DROP ditolak server,
cron deny tetap **nonaktif** (hanya template `.disabled`,
`/etc/cron.d/` tanpa entri deny), tabel=39 trigger=0 tabel
kandidat=0 (DDL belum jalan), log 918/919/920 ketiganya
`logged` `amount=NULL` `applied_at=NULL` lestari, containment
ON (hash sebelum=sesudah), checkout OFF.

FAIL asli run pertama skrip audit77 dicatat apa adanya, tidak
dihapus: rc=1 karena regex verifikasi grant menuntut urutan
`…, TRIGGER, CREATE TEMPORARY TABLES`, sedangkan MariaDB
10.11.14 menampilkan `…, CREATE TEMPORARY TABLES, TRIGGER` —
set privilege persis, skrip STOP fail-closed. Output mentah run
itu juga mencetak hash password MariaDB pada baris USAGE (nilai
tidak dicatat di berkas bukti maupun laporan ini), dan direktori
induk backup berubah 775 `warganet:warganet` menjadi 700
`root:root`. Ketiganya diperbaiki skrip audit78: (1) verifikasi
grant urutan tampil MariaDB persis, ter-anchor penuh, tetap
tepat 2 baris — privilege ekstra/`WITH GRANT OPTION`/urutan
lain tetap STOP; (2) hash password diredaksi
(`IDENTIFIED BY PASSWORD '<redacted>'`) sebelum dicetak;
(3) induk backup tidak lagi dijadikan root — state 700
`root:root` efek samping audit77 dipulihkan ke 775
`warganet:warganet`, subdirektori `audit-jendela` tetap 700
`root:root`. Uji lokal sebelum transfer: `bash -n` + `DRY_RUN=1`
+ stub PASS termasuk negatif SUPER dan `WITH GRANT OPTION`
STOP; shellcheck NOT RUN (tidak tersedia di VM). Rincian penuh,
output rerun, dan tabel verifikasi independen:
`audit78-migrator.md`.

## 2) Exporter deny legacy stbjkt — PASS persiapan, nonaktif

Bundle exporter siap pasang ter-stage **nonaktif** di stbjkt
`/opt/paylist-prod` (direktori baru root 700 di luar webroot,
hash host = hash workspace persis; config aktif, `ro-v2new.php`,
dan `*.key` absen, serve gagal tertutup rc=2 stdout 0 byte).
Harness orkestrasi **20/0** PASS ulang; uji klon skema legacy
terisolasi **13/0** PASS (superset UNPAID+PENDING+EXPIRED
berkode diratifikasi owner, tanpa mutasi EXPIRED; penjaga skema
baru gagal tertutup). Akun RO/kunci HMAC/kunci pull produksi
**belum dibuat** — dibuat segar di dalam jendela. DDL/port
produksi tidak dijalankan, cron produksi tidak diaktifkan, DB
produksi tidak dimutasi; staging berdampingan tidak diubah.

Sisa Fase 1 malam ini persis `audit78-exporter.md` §6, berurutan:
kunci pull segar di laptopgrt → pemasang di stbjkt dengan
`A78_JENDELA_WARGANET=1` (grant persis 2 baris teredaksi, HMAC
sha256_12, fingerprint pull, snapshot uji `source=v2new-prod`)
→ HMAC byte-identik ke tujuan → config refresh produksi tujuan
→ dua generasi segar manual dari meta DB → kegagalan sumber
fail-closed → cron tujuan saja (menit 7 `*/6` + menit 17
status; sumber tetap tanpa cron) → lestari + catat. Exporter
dipasang sesudah DDL Warganet + bootstrap deny siap dan sebelum
alokator diaktifkan; gerbang DDL/bootstrap abort = pemasangan
ikut ditahan. **Tick cron pertama 00:07 WIB 18 Desember =
pending closure** (meta generation +1, epoch naik, FRESH,
rc=0); gagal = insiden freshness sebelum umur sumber 24 jam.
Residual: transport SSH tujuan→sumber belum dipin butir ini;
skrip pemasang belum pernah jalan terhadap produksi (by design,
gerbang jendela); regresi suite penuh perubahan deny NOT RUN.

## 3) Backup/restore drill — BLOCKED, belum dijalankan, bukan PASS

Backup/restore drill ke klon terisolasi **BLOCKED** pada probe
oleh classifier dan **belum dijalankan**. Ini **bukan PASS** dan
tidak diklaim terbukti. Drill adalah gerbang Fase 1 malam ini
sebelum mutasi apa pun: Fase 1 (jeda sync + preflight read-only
ulang + backup/restore drill) wajib PASS ≤22:25; belum PASS =
NO-GO, cron sync dipulihkan persis, tanpa mutasi. Bukti
backup/restore tidak boleh digantikan klaim dari inspeksi atau
persiapan lain di bundle ini.

## 4) Jadwal/checklist terpublish

Jadwal baru + checklist fase terpublish lebih dulu di branch
`fix/mvp-p1-legacy` (bukan main) direktori `audit78/`
(`audit78-jadwal.md`, `audit75-checklist.md` revisi,
`audit73-jadwal.md` revisi), head
`a1d9a4c3c90d040fe542cefd9e54f6bea5d6f81e`, blob remote 3/3
persis lokal, scan secret bersih. Catatan jadwal + permintaan
re-audit Audit76/77 terposting isi identik: PR #8 komentar
`7789893676`, PR #7 komentar `7789899945`. Bundle Audit78 ini
menerbitkan berkas bukti butir 1–3 + skrip perbaikan ke
direktori yang sama; head dan ID komentar bundle dicatat pada
komentar PR, bukan di berkas ini, agar blob tidak menunjuk
dirinya sendiri.

## 5) Fase malam ini

- Persiapan mulai **21:00**; **Fase 0 read-only PASS ≤21:30**
  (lewat = jendela tidak dibuka, cron tidak dijeda).
- **Jeda sync `*/30` laptopgrt2 21:45–21:55**: entri persis
  `/etc/cron.d/laptopgrt2-sync` dipindah ke `.bak` di luar
  `cron.d` (backup dulu, catat jam/mode/owner/hash), tembakan
  22:00/22:30/23:00/23:30 tidak jalan, sync terakhir sah 21:30;
  entri dipulihkan persis walau NO-GO/abort pada semua jalur
  keluar, run berikutnya diverifikasi atau dicatat pending
  closure malam itu juga.
- **Fase 1 PASS ≤22:25** (jeda + preflight ulang +
  backup/restore drill butir 3); belum PASS = NO-GO.
- Di dalam jendela: Fase 1B quiescence + dump final
  22:30–22:45; Fase 2 checkpoint DB/DDL mulai ≤22:45, verify
  PASS ≤23:00; Fase 3 port kode mulai ≤23:00, selesai ≤23:20,
  hanya bila gerbang kode PASS; Fase 4 verifikasi pasca ≤23:30;
  **hard stop mutasi baru 23:25**. Satu fase FAIL = berhenti di
  titik aman fase itu; ALTER tak terbatas tidak dimulai dekat
  hard stop.
- v2New Jumat 18 Desember 02:00–03:30 WIB, preflight mulai
  00:30, hard stop 03:25, hanya sesudah Warganet terverifikasi;
  belum terverifikasi = jendela v2New tidak dibuka. Tick deny
  pertama 00:07 WIB 18 Desember (butir 2) adalah pending closure
  yang dibaca sebelum preflight v2New.

## Permintaan re-audit

Mohon re-audit independen atas bundle Audit78 ini (migrator +
skrip perbaikan `da7b4fc0…`, exporter nonaktif + sisa Fase 1
§6, drill BLOCKED sebagai gerbang Fase 1, jadwal/fase butir 5),
bersama Audit76/77 yang sudah diminta pada catatan jadwal
butir 4, sebelum jendela Warganet 22:30 dibuka. Temuan blocking
re-audit = jendela tidak dibuka, bukan dikejar di dalam jendela.
Tanpa merge/pilot/rilis umum/capture/replay/kirim live/charge.
First-delivery P0 produksi baru tertutup sesudah port ter-scope
terverifikasi per billing. **HOLD preflight, bukan RELEASE
APPROVED.**
