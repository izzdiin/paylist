# Audit79 — Rotasi password migrator Warganet PASS sebelum jendela malam ini

**Tanggal:** 17 Desember 2026, 07:18 WIB. **Status: HOLD
preflight, bukan RELEASE APPROVED.** Owner menyetujui rotasi
karena hash password migrator sempat tercetak log internal run
pertama audit78 (nilai tidak dicatat). DDL/port produksi tidak
dijalankan siang ini. Jendela Warganet Kamis 17 Desember
22:30–23:30 WIB; v2New Jumat 18 Desember 02:00–03:30 WIB
preflight mulai 00:30, hanya sesudah Warganet terverifikasi.

## Rotasi — PASS

Skrip `audit79-rotasi-migrator-laptopgrt.sh` SHA256
`e307ce1dc3eba656d6016046f4a3d16c7461baaae0ba065fa81079734c134145`
dijalankan root di laptopgrt (`warganet-AOHAPPY`) via tunnel
kunci, rc=0, `SELESAI: rotasi password migrator PASS` 07:18:13
WIB. Password acak baru dibuat di host; secret/hash tidak
tercetak di output (SHOW GRANTS teredaksi
`IDENTIFIED BY PASSWORD '<redacted>'`).

- State sebelum persis: MariaDB 10.11.14, log_bin=0,
  server_id=1, tabel=39, trigger=0, tabel kandidat=0.
- Backup cnf lama di luar webroot:
  `/root/paylist-audit79-backup-20261217-071809/` 700 root,
  cnf `.bak` 600 root. Berisi password lama yang sudah
  tercabut; retensi menunggu keputusan owner, tidak dihapus
  sepihak.
- `ALTER USER` + cnf baru `/root/.paylist-migrator-wg.cnf`
  terpasang atomik 600 root:root, 126 byte.
- Login migrator baru PASS (`paylist_migrator_wg@localhost`,
  DB `warganet`); password lama ditolak server.
- Grant tetap tepat 2 baris sempit: USAGE + `SELECT, INSERT,
  CREATE, ALTER, CREATE TEMPORARY TABLES, TRIGGER` pada
  `warganet.*` saja. Negatif DROP ditolak.
- Smoke: tabel=39, log 918/919/920 ketiganya `logged`
  amount/applied_at NULL lestari.
- Containment ON: hash gabungan 3 berkas tidak berubah
  sebelum=sesudah (`f1ad65561a05…`). Checkout Midtrans OFF
  (env UNSET di container produksi). Cron deny tetap nonaktif
  (`/etc/cron.d/` tanpa entri deny). min_writer_version=1,
  B14/CAPTURE false, Tripay deferred, D19 owner, D35 tetap.

Verifikasi independen sesudah rotasi (read-only): login cnf
baru OK, log 918/919/920 logged=3, grant 2 baris teredaksi,
cnf 600 root.

## Gerbang tersisa malam ini

Re-audit independen Audit76/77/78/79 belum ada per catatan ini
(komentar terakhir PR #8 `7789990698`, PR #7 `7789999514`,
keduanya bundle Audit78). Backup/restore drill tetap BLOCKED
belum dijalankan, bukan PASS — gerbang Fase 1 PASS ≤22:25
sebelum mutasi. Fase 0 read-only PASS ≤21:30, jeda sync
21:45–21:55, hard stop 23:25. Satu FAIL = NO-GO, cron yang
dijeda dipulihkan. Tanpa merge/pilot/rilis umum/capture/
replay/kirim live/charge. **HOLD preflight.**
