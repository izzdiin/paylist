# Audit100-B — Backup staging: patch permission + baseline siap, writer eksklusif tetap BLOCK

Tanggal: **19 Des 2026, probe 13:04–13:07 WIB**. Acuan: re-audit audit99
`review-7862007817.txt` bagian B, `audit99-work/backup.md`,
`audit98-work/d1-backup.md`, audit95/96 backup. Status keseluruhan tetap
**NO-GO / RELEASE HOLD / new release OFF**; dokumen ini bukan GO.

Sesuai arahan re-audit B, jalur ini tidak mengulang laporan read-only yang
sama: patch permission minimal dan definisi baseline **disiapkan persis +
diuji iso**, dan bukti writer diperluas lintas box. Batas tugas dipatuhi:
**nol mutasi produksi/standby, nol publish remote, nol hapus/timpa arsip,
nol posting PR.** Probe hanya read-only (`stat/sha256sum/grep/ls/ps`,
`rclone version/backend features/lsf/lsl`, SELECT agregat); nilai secret
config tidak dibaca/dicetak — tujuan remote hanya dibandingkan lewat
hash nilainya.

## Hasil ringkas

| Prasyarat | Hasil persis |
|---|---|
| Patch permission minimal (siap apply) | **PASS iso 42/0** — `permission.patch` hanya umask/chmod, nol logika sync/backup/retensi/cron/remote; apply script dry-run default, menolak tanpa izin owner, pin hash, `.bak` + install atomik |
| Permission privat aktual standby | **BLOCK** — belum diterapkan (butuh izin owner terpisah, di bawah); probe segar: `/var/tmp/sync` 755, dump/prev/state/lock/log 644, terbaca user `warganet` uid 1000 |
| Definisi baseline agregat | **PASS sintaks aktual read-only** — `baseline-agregat.sql` jalan di MariaDB standby 13:05 WIB, agregat tanpa PII, deterministik; belum terpasang, belum berpasangan dump di bawah `sync.lock` |
| Publisher eksklusif / immutability | **BLOCK** — backend crypt-di-atas-Drive Purge/Copy/Move=true tanpa object-lock/versioning terekspos; **tiga box** punya penulis rclone scope `drive` penuh; eksklusivitas lintas akun/token tidak terbukti (fakta owner di bawah) |
| Dump+baseline unik immutable di bawah sync lock | **BLOCK aktual** — skrip aktual tetap streaming `rcat` nama tetap, tanpa flock/baseline/marker; kandidat audit94/95/96 belum terpasang |
| Validator konsumen | **BLOCK aktual** — kandidat audit96 PASS iso sebelumnya, belum terpasang; retensi aktual purge folder tanggal tanpa validasi marker |
| Publish remote / restore iso kandidat baru | **STOP / NOT RUN** — dibenarkan re-audit B selama writer eksklusif belum terbukti |
| Arsip lama lestari | **PASS** — folder remote 2026-12-07 s.d. 2026-12-19 utuh; parsial 19 Des 10.346 byte tidak dihapus/ditimpa |

## 1. Patch permission minimal (`permission.patch`)

Basis persis hash aktual standby = kanonis workspace:
`sync-from-laptopgrt.sh` `c000b0a8…db2b`,
`backup-to-drive.sh` `6cbe6080…5170` (probe 13:04, identik audit98/99).
Hasil patch: sync `d68a61d8…faff`, backup `82707f20…a0dc`.

Isi patch, dan hanya ini:

- Kedua skrip: `umask 077` di awal — berkas baru (dump, prev, state,
  lock, log, `.tmp` truncasi) lahir 600, bukan 644.
- Sync: `chmod 700 "$STAGE"` sesudah `mkdir -p` (direktori lama 755 tidak
  diperbaiki `mkdir -p`), dan `chmod 600` eksplisit untuk log/dump/prev/
  state/lock yang sudah ada (truncasi/append tidak mengubah mode lama
  644), plus `chmod 600 "$PREV"` sesudah `mv` (mv mempertahankan mode
  dump lama).
- Backup: `chmod 600 "$LOG"` eksplisit — cron `>>` membuat log sebelum
  skrip jalan, jadi umask skrip saja tidak menutup log lama/baru dari
  cron; append tidak mengubah mode.
- Nol perubahan: urutan/isi sync, dump, restore, upload, retensi purge,
  jadwal cron, nama remote. Harness D1/D2 memeriksa diff baris demi
  baris: hanya umask/chmod/komentar/loop chmod.

Ini persis koreksi permission minimum yang D-A98-2 izinkan, termasuk
pembuatan berkas di sync; re-audit B menegaskan ini bukan terlarang pada
prinsipnya. Yang belum ada adalah izin menerapkan **independen** selagi
publish D1 BLOCK — diminta eksplisit di §5.

### Apply script (`apply-permission.sh`, belum dijalankan di standby)

- Default dry-run read-only: cetak mode + hash, nol mutasi.
- `--apply` menolak (rc=2) tanpa `A100_OWNER_APPROVED=permission-only`,
  hostname bukan `laptopgrt2`, proses backup/sync/rclone berjalan, atau
  hash skrip terpasang tak dikenal (bukan baseline terverifikasi dan
  bukan hasil patch — tidak menimpa pekerjaan lain).
- Apply: `.bak-audit100-<ts>` kedua skrip di `/usr/local/bin` (luar
  webroot, no-clobber), install atomik via rename satu filesystem
  (proses berjalan tetap di inode lama), `chmod 700` stage + `600`
  artefak lama, `bash -n`, verifikasi mode/hash, cetak perintah rollback.
- Sesudah apply, verifikasi yang tersisa: satu run sync terjadwal
  berikutnya (`*/30`) — dump/prev/log tetap 600, stage 700; dan run
  backup 04:30 berikutnya — log tetap 600. Keduanya observasi, bukan
  perubahan jadwal.

### Harness iso (`harness-iso.sh`, TOTAL PASS=42 FAIL=0)

Sandbox lokal, stub ssh/mysql/rclone/docker; salinan skrip hanya path/
PATH dialihkan ke sandbox, isi lain persis. Run pertama 31/11 (bug env
kosong di apply + cek harness mengenai komentar), diperbaiki, rerun
penuh 42/0 — log yang disimpan rerun itu.

- S1 reproduksi kode lama: sync penuh stub rc=0 tetapi stage tetap 755,
  dump/prev/log tetap 644 — kebocoran mode bertahan persis seperti
  standby aktual.
- S2/S3 patch: satu run sync menutup stage 700 + dump/prev/state/lock/
  log 600 (termasuk truncasi log >2000 baris via mv dan rotasi prev),
  isi prev = dump lama, dump baru utuh; run kedua tetap privat.
- B1/B2 backup: log lama 644 bertahan; patch menutup ke 600.
- A1–A5 apply: dry-run nol mutasi; tanpa izin owner ditolak; apply iso
  membuat `.bak`, memasang hash patch, menutup mode; apply ulang
  idempoten; hash tamper ditolak.
- W1–W3 model writer (direktori bersama): arsip+marker sah lulus
  validator audit96; writer-B tanpa lock/flag writer-A menimpa arsip →
  validator menolak; marker dihapus → validator menolak. Ini bukti
  **deteksi sesudah kejadian, bukan pencegahan** — persis alasan
  immutability backend/kontrak eksklusif tetap prasyarat.
- L1/L2 baseline: tanpa kolom PII, deterministik.

Batas jujur: harness membuktikan semantik mode + apply terhadap stub,
bukan run sync/backup nyata di standby. Itu baru terbukti sesudah apply
berizin + observasi run terjadwal di atas.

## 2. Baseline agregat (`baseline-agregat.sql`)

Definisi audit99 kini berkas persis: jumlah tabel skema `warganet`,
hitungan `pelanggan`/`payment`/`pemasukan`/`paylist_log`, max id +
`received_at` terakhir `paylist_log`, ambiguous, matched-unapplied,
kohort UNPAID `nama_mitra` kosong, dan status 918/919/920 (match_status
+ null/tidak amount/applied). Tanpa nama/nomor/payload/teks notifikasi;
tanpa `NOW()`/`RAND()` sehingga pasangan sebelum/sesudah dump di dalam
`sync.lock` harus identik byte-per-byte.

Bukti aktual read-only 13:05:42 WIB di standby (di luar sync.lock,
hanya bukti sintaks + agregat, bukan pasangan dump): 39 tabel,
pelanggan 63, payment 1104, pemasukan 1255, paylist_log 4256,
max id 4364, ambiguous 0, matched_unapplied 0, kohort UNPAID
nama_mitra kosong **49**, 918/919/920 `logged`/amount NULL/unapplied —
konsisten invarian audit93/99. Kolom terverifikasi dari
`information_schema` sebelum menulis SQL. Berkas belum terpasang di box
(`/usr/local/bin/baseline-agregat.sql` ABSENT, sama publisher/validator/
stage audit96).

## 3. Bukti writer eksklusif (read-only lintas box, 13:06 WIB)

Probe baru `probe-writers.sh` ke empat box; nilai `root_folder_id` dan
remote crypt hanya di-hash di box, tidak dicetak:

| Box | Penulis rclone lokal | scope | root_folder_id hash | remote crypt hash |
|---|---|---|---|---|
| laptopgrt2 (standby) | `backup-to-drive.sh` `6cbe6080…5170`, cron 04:30 | `drive` | `5b80be1d…2ce` | `9192a15d…ae7` |
| stbjkt (`warganet`) | `backup-to-drive.sh` `3dc9e603…e4c` | `drive` | `d57dcd6e…f1` | `9192a15d…ae7` |
| stbjkt2 (`aml-s9xx-box`) | `backup-to-drive.sh` `6ddc4b95…334` | `drive` | `8bf469f3…d1` | `9192a15d…ae7` |
| laptopgrt | tidak ada skrip backup, tidak ada rclone.conf | — | — | — |

Fakta yang kini terbukti, bukan asumsi:

- Tiga box menulis pola yang sama ke **folder root berbeda** (hash
  berbeda) dengan path crypt relatif sama (hash sama). Folder tujuan
  laptopgrt2 tidak ditulis skrip box lain **lewat konfigurasi
  root_folder_id-nya**.
- Tetapi `root_folder_id` adalah penunjuk sisi klien, bukan ACL, dan
  ketiga token scope **`drive`** (akses Drive penuh, bukan
  `drive.file`). Bila ketiganya akun Google yang sama — atau folder
  ter-share antar-akun — token box mana pun dapat menimpa/purge arsip
  laptopgrt2; backend mengizinkannya (Purge/Copy/Move/DirMove=true,
  DuplicateFiles=true, Hashes=[], tanpa object-lock/versioning
  terekspos, rclone v1.60.1-DEV). Flag klien `--immutable` tidak
  mengikat penulis lain dan belum dipakai publisher kandidat.
- Di laptopgrt2 sendiri: satu-satunya penulis lokal terdaftar adalah
  cron 04:30 `backup-to-drive.sh` (+ `.bak` retry-nya); crontab root/
  warganet 0 ref, at 0 job, timer systemd satu-satunya yang cocok grep
  adalah `dpkg-db-backup.timer` (tak terkait), tidak ada proses
  backup/sync/rclone saat probe. Daftar lokal ini **bukan** bukti
  eksklusivitas lintas akun — persis batas audit98/99, kini dengan
  inventaris penulis nyata tiga box.
- Retensi di skrip yang sama mem-purge folder tanggal lama: penulis
  sah pun menghapus arsip lama by design, tanpa validasi marker.

### Fakta owner yang dibutuhkan (targeted, bukan persetujuan ulang)

1. Token `gdrive` tiga box itu akun Google yang sama atau berbeda?
   Bila berbeda, apakah folder backup laptopgrt2 ter-share ke akun
   lain (termasuk akun pribadi/keluarga) dengan akses tulis?
2. Ada penulis lain di luar empat box ini (PC/HP/rclone manual/Drive
   web) yang bisa menulis folder itu? Siapa saja pemegang aksesnya?
3. Apakah trash/version history Drive untuk folder itu aktif dan
   berapa lama pemulihannya — dan apakah itu diterima sebagai
   immutability, atau tetap dianggap bukan (rekomendasi: bukan;
   purge permanen + pengosongan trash tetap mungkin bagi pemegang
   token scope `drive`)?
4. Bila eksklusivitas tidak bisa dinyatakan: pilihan owner — akun/
   folder khusus satu penulis dengan scope lebih sempit, backend
   object-lock, atau terima risiko tertulis terbatas waktu. Ini
   perubahan scope/provider/kredensial, di luar wewenang jalur ini.

Sampai (1)–(2) terjawab terbukti, vonis tetap **BLOCK** dan STOP
publish dibenarkan.

## 4. Keadaan aktual standby & RPO (probe 13:04 WIB)

Tidak berubah dari audit99 kecuali umur: hash kedua skrip identik,
cron backup 04:30 vs sync `*/30` tetap bertabrakan, backup tanpa
flock/umask/immutable/marker (grep 0), purge 1, rcat nama tetap.
Permission: `/root` 700 dan `rclone.conf` 600 lulus; stage 755,
dump 3.026.453 byte 644, prev 644, state 644, lock 644, kedua log 644
gagal privat. Publisher/validator/baseline/stage audit96 belum ada.

- Restore point terverifikasi terakhir tetap **lokal audit93**
  `/root/audit93-backup/mariadb-warganet-audit93-20261218.sql.gz`
  (700/600, 264.372 byte, sha256 `b246a952…98a` identik catatan):
  umur isi snapshot ±15 jam 35 menit saat probe, terus menua.
- Off-host terverifikasi **tidak ada**. Remote 18 Des
  `mariadb-warganet.sql.gz` 271.547 byte masuk akal ukurannya tetapi
  belum pernah restore-test dari arsip remote; 19 Des parsial 10.346
  byte lestari. Folder 2026-12-07 s.d. 2026-12-19 utuh tidak disentuh.

## 5. Izin persis yang diminta (terpisah, sempit)

1. **Apply permission independen** selagi publish D1 BLOCK:
   jalankan `apply-permission.sh --apply` di laptopgrt2 (patch +
   chmod artefak lama saja; nol logika/retensi/cron/remote/produksi),
   lalu observasi satu run sync terjadwal + log backup 04:30.
   Rollback `.bak-audit100-*` tersedia. Tanpa izin ini permission
   aktual tetap BLOCK walau patch PASS iso.
2. **Ambil arsip remote 18 Des read-only** untuk restore iso
   tervalidasi (tanpa tulis/hapus remote, kontrol privasi: unduh ke
   direktori 700, restore network-none, hapus salinan kerja sesudah
   bukti atau simpan terenkripsi sesuai keputusan owner) guna
   menetapkan titik pulih off-host nyata. Belum dijalankan jalur ini
   karena menyalin data pelanggan keluar remote butuh izin eksplisit.
3. Fakta writer §3 (1)–(2) dari owner; keputusan §3 (4) hanya bila
   eksklusivitas tidak terbukti.

Tidak diminta di sini: publish baru, pasang publisher/validator/
baseline, ubah retensi/cron/sync-logic, hapus arsip/orphan, atau
perubahan scope/provider/kredensial — semuanya tetap gerbang sesudah
writer eksklusif terbukti.

## Artefak (`audit100-work/`)

```
46e1df5ae8d86eb6d6c9add72fe718138b86610589adffd36172df03ee38aa53  permission.patch
d68a61d8fba07dc0be474cd3eca3afb16ff7260cd27f6d01a2a56de2c20afaff  patched/sync-from-laptopgrt.sh
82707f207767ccf78c4af7d08e2cc517f8b8f1c4c071c96a85f2d6e9480ea0dc  patched/backup-to-drive.sh
e534dca753c8da18f6a6236e0ca758444f1dc335c3568d60bdbcede509c180a4  apply-permission.sh
d598bafa3eeb26b747d447d23b82290108ebf0379ecab17180ce0aad6454d006  harness-iso.sh
c7c9963957887f00e018b2fcdb73c63afd80389705d47773971b14362ac89d37  harness-iso.log
8027eff02827bfa3d37fc1be1a37378ce408e763b80b207e622126e8a671d969  baseline-agregat.sql
11b33580aa4aa99b3d6bc8046453481bfea8e1c357009fd22f371901e9da37a5  baseline-readonly.log
d1974b4d4d07415cbddb0f3112b650a636a664904a69a4cb2eb0c29796a55932  probe-readonly.sh
96271a7925141ab329bb425890c95e85a0f91c325c1f2aa59664adc780ce5089  probe-readonly.log
bd264b757237f4f5b03f6356c8498ae7bb9cff704578869470876118619e444e  probe-writers.sh
b556f933744880db3f4d0c98d58a9463df7741107fd6e6b20d1a92cec7d61bd8  probe-writers-laptopgrt2.log
5da3776f74fd658db100898de25c9b415b9572d4459e8d0c8e77b7b9ff8ab0b9  probe-writers-stbjkt.log
ac2a615bf8642eef90b80d77e2dbb579604a62c7e8c2b8d5a831030a4869da65  probe-writers-stbjkt2.log
62653373d20b091d3ca3fbc986288c1397c4a0e45d6afdc1b2b1d6b29d246342  probe-writers-laptopgrt.log
```

`orig/` = salinan kanonis tak diubah (hash basis di atas),
`make-patch.py` = pembuat patch deterministik dari `orig/`.
