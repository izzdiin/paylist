# Audit105-B — Backup A100-B: koreksi permission diterapkan + restore iso arsip existing PASS

Tanggal: **19 Des 2026, 22:06–22:31 WIB**. Acuan: re-audit audit104
`review-7869308479.txt`, keputusan owner `review-7868623014.txt` +
detail `review-7868621554.txt` poin 6, `audit100/backup.md`.
Status keseluruhan tetap **NO-GO / RELEASE HOLD / release OFF**;
dokumen ini bukan GO dan bukan penerimaan backup baru.

Scope persis dipatuhi: **permission-only correction standby +
private isolated restore arsip existing. Publish STOP; nol upload,
purge, perubahan retention/cron/provider, nol production restore,
arsip existing lestari, produksi tidak dimutasi, nol posting PR.**

## Hasil ringkas

| Item | Hasil persis |
|---|---|
| Koreksi permission standby (laptopgrt2) | **PASS aktual** — apply 22:07:47 WIB, stage 700, dump/prev/state/lock/kedua log 600, hash skrip = pin patch, uji negatif user `warganet` ditolak |
| Mode bertahan sesudah run sync terjadwal | **PASS** — run 22:30 (lihat §2) |
| Restore iso arsip existing `crypt:2026-12-18/mariadb-warganet.sql.gz` | **PASS** — ambil read-only, restore container `mariadb:11.8.9` network-none 0 port, invarian agregat konsisten, container dibersihkan |
| Arsip remote lestari | **PASS** — `lsl` sebelum/sesudah identik (271.547 byte, 2026-12-18 04:30:07); folder 2026-12-07 s.d. 2026-12-19 utuh |
| Publisher eksklusif / immutability / publish baru | **BLOCK / STOP** — tidak berubah dari audit100; fakta writer owner §3 audit100 belum terjawab, tidak dikerjakan di luar scope |
| Log backup 04:30 berikutnya tetap 600 | **NOT RUN** — observasi pasif run terjadwal 20 Des 04:30, di luar jendela tugas ini |

## 1. Koreksi permission (apply aktual)

Probe read-only 22:06:49 WIB: keadaan persis baseline audit100 —
hash `sync-from-laptopgrt.sh` `c000b0a8…db2b`,
`backup-to-drive.sh` `6cbe6080…5170`, stage 755, dump/prev/state/
lock/log 644, nol proses backup/sync/rclone, cron sync `*/30`,
backup 04:30. Dry-run `apply-permission.sh` (hash
`e534dca7…a4`, identik audit100) bersih nol mutasi.

Apply 22:07:47 WIB dengan `A100_OWNER_APPROVED=permission-only`
(izin owner review-7868623014), rc=0:

- `.bak-audit100-20261219-220747` kedua skrip di `/usr/local/bin`
  (luar webroot), install atomik rename.
- Hash sesudah: sync `d68a61d8…faff`, backup `82707f20…a0dc` —
  persis pin patch audit100 (hanya umask 077 + chmod; nol logika
  sync/backup/retensi/cron/remote berubah).
- Mode sesudah (verifikasi independen di luar apply script):
  `/var/tmp/sync` **700**; `warganet.sql`, `warganet.prev.sql`,
  `last-sync-epoch`, `sync.lock`, `/var/log/laptopgrt-sync.log`,
  `/var/log/backup-to-drive.log` **600** root:root.
- Uji negatif fail-closed: `runuser -u warganet` membaca dump
  rc=1, `ls` stage rc=2, membaca log backup rc=1 — semua ditolak
  (sebelumnya terbaca uid 1000, audit100).

Residual jujur: `chmod` di dalam kedua skrip terpatch tidak
`|| fail` — bila chmod gagal di run mendatang, skrip lanjut jalan
(bukan fail-closed di dalam skrip). Bukti aktual jalur ini:
chmod berhasil dan mode terverifikasi + uji negatif. Menambah
`|| fail` mengubah hash terpin/scope persetujuan; diusulkan
sebagai koreksi sempit terpisah bila owner mau, bukan dikerjakan
diam-diam di sini.

Rollback tersedia: salin `.bak-audit100-20261219-220747` kembali
(perintah persis di `apply.log`).

## 2. Run sync terjadwal sesudah apply

Run sync terjadwal 22:30:02–22:30:57 WIB SELESAI (dump OK 39
tabel, restore OK) dengan skrip terpatch. Cek 22:31:23: stage
tetap 700; dump baru (3.039.612 byte), prev (dump lama
3.039.038 byte), state, lock, kedua log tetap **600**; hash kedua
skrip tetap pin patch; uji negatif baca dump sebagai `warganet`
rc=1. Bukti di `post-sync-verify.log`.

## 3. Restore iso arsip existing (read-only retrieval)

Arsip: `crypt:2026-12-18/mariadb-warganet.sql.gz`, 271.547 byte.
Diambil `rclone copyto` (read-only terhadap remote; nol tulis/
hapus remote) ke `/root/audit105-backup/` (700),
`mariadb-warganet-20261218.sql.gz` 600,
sha256 `2c455a56…7002`, `gzip -t` OK. `lsl` remote sebelum dan
sesudah ambil identik. Catatan: folder remote 2026-12-19 kini
set lengkap (dump 274.921 byte 17:05) — parsial 10.346 byte saat
probe audit100 13:04 sudah tergantikan run backup sore; tidak
disentuh jalur ini.

Restore: container `a105-wg-db-iso`, image `mariadb:11.8.9`
(versi standby aktual), `--network none`, ports `{}`, memori
640m, trap cleanup (terverifikasi container hilang sesudahnya).
Run pertama gagal rc=1 `ERROR 1046 No database selected` (dump
tanpa `CREATE DATABASE`); diperbaiki dengan `CREATE DATABASE
warganet` di container iso lalu restore ke skema itu — run kedua
`restore_rc=0`, 22 detik. Kedua log disimpan apa adanya.

Invarian agregat (tanpa PII, definisi baseline audit100) snapshot
18 Des 04:30: 39 tabel, pelanggan 63, payment 1101, pemasukan
1252, paylist_log 4134 (max id 4238, received terakhir
2026-12-18 03:52:06), ambiguous 0, matched_unapplied 0, kohort
UNPAID `nama_mitra` kosong **49**, 918/919/920
`logged`/amount NULL/unapplied, payment EXPIRED 35 / PAID 965 /
PENDING 5 / UNPAID 96. Konsisten invarian audit93/99/100; selisih
hitungan dari baseline 19 Des wajar (snapshot lebih tua).

Ini menetapkan titik pulih off-host terverifikasi untuk snapshot
18 Des 04:30 — bukan penerimaan backup baru, bukan bukti
immutability/publisher eksklusif (tetap BLOCK, §4).

Salinan lokal arsip disimpan privat 600 di direktori 700
`/root/audit105-backup/` (beserta skrip apply/restore) untuk
re-audit; hapus/simpan terenkripsi keputusan owner. Arsip
terpreservasi audit90 `/root/audit90-v2new-restore/` tidak
disentuh/dihapus.

## 4. Tetap BLOCK (di luar scope persetujuan ini)

- Writer eksklusif/immutability backend crypt-Drive: tiga box
  token scope `drive`, Purge/Copy/Move=true, tanpa object-lock —
  fakta owner audit100 §3 (1)–(2) belum terjawab. Publish STOP
  tetap dibenarkan; nol upload baru jalur ini.
- Publisher/validator/baseline di bawah sync.lock belum terpasang;
  retensi purge tanpa validasi marker tetap apa adanya (tidak
  diubah — di luar scope).
- Observasi log backup 04:30 berikutnya (20 Des) belum terjadi.

## Artefak (`audit105-work/`)

```
probe-readonly.log      probe2-readonly.log   apply-dryrun.log
apply.log               restore-iso.sh        restore-iso.log (run1 FAIL 1046)
restore-iso-run2.log    post-sync-verify.log  backup.md
```
Di laptopgrt2: `/root/audit105-backup/` (700) berisi
`apply-permission.sh`, `patched/`, `restore-iso.sh`,
`mariadb-warganet-20261218.sql.gz` (600).
