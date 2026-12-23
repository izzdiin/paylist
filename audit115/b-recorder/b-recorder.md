# Audit115 leg B — recorder strict INSERT

Tanggal: 23 Des 2026 WIB. Status keseluruhan tetap
**NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi/diprobe; staging live tidak
disentuh (basis `catat.php` salinan pin audit113/114
`531fedda…`). Iso disposable laptopgrt2 saja, cleanup
terverifikasi, 4 container staging tetap Up, direktori
kerja laptopgrt2 dihapus. Tanpa publish/PR.

Menjawab re-audit audit114 (`7977886126`) poin recorder:
blanket `INSERT IGNORE` audit114 diganti INSERT strict.
Grant kolom least-privilege audit114 tidak berubah.

## Patch final

- `catat-strict-insert.patch` (`b606419b…`), basis
  `catat.php` staging `531fedda…` (ON DUPLICATE KEY
  UPDATE id=id), hasil `catat-patched.php`
  (`f13fa750…`). Terverifikasi `git apply -p1` bersih
  ke salinan basis dan menghasilkan SHA terpatch
  persis yang diuji iso.
- Semantik: `INSERT` biasa 8 kolom. Hanya kegagalan
  error 1062 yang pesan servernya berakhir persis
  `for key '…uq_catat_dedupe'` (unique key dedupe
  terverifikasi; principal tanpa SELECT `catat_uang`
  untuk baca-balik) diperlakukan idempoten
  200 `recorded=false`. 1062 unique key lain dan
  semua kegagalan persistensi lain = 500
  `insert_failed`, nol baris parsial. Sukses wajib
  `affected_rows=1` selain itu 500. Jalur exception
  `mysqli_sql_exception` (REPORT_STRICT) ditangani
  diskriminasi yang sama.
- `recorder-grant-delta.sql` v2 (`366f5cc5…`) /
  `recorder-grant-rollback.sql` v2 (`e86ed782…`):
  komentar diselaraskan ke patch strict, isi 2 GRANT /
  2 REVOKE persis audit114 (10 grant kolom append-only:
  SELECT id+secret_hash `catat_config`, INSERT 8 kolom
  `catat_uang`; nol UPDATE/SELECT/DELETE `catat_uang`,
  nol settlement). `recorder-state-check.sql`
  (`da7908f5…`) dan `provision-a108-recorder.patch`
  (`65e4fd08…`) tidak berubah. Urutan kopling sama:
  kode dulu baru grant; rollback cabut grant dulu.

## Bukti iso run1 PASS=29 FAIL=0

Runner 8/0 + harness 21/0, 23 Des 10:32–10:33 WIB,
`run1.log`. MariaDB 11.8.9 + web PHP 8.4.28 uid1002,
db_config notify restricted TLS-verify, principal
subset kandidat restricted, fixture collision payment
UNPAID 80674 poin7 masa5, sql_mode sesi recorder
`STRICT_TRANS_TABLES,…` terverifikasi (S2c).
Fault-injection disposable oleh root iso (constraint/
indeks sementara, dicabut sebelum retry payload
persis termasuk notif_time tetap).

- S0–S2 pra-delta absent grant_fp `e3b0c442…`, recorder
  401 nol catatan/settlement; apply delta exact 10
  grant kolom grant_fp `4e9e63b4…` (sama audit114),
  schema_fp `4547a573…` utuh. S2b kode lama di bawah
  grant sempit prepare_failed 500.
- S3 sah 200 recorded=true direction=in tepat1 baris
  persis nol settlement. S4 duplikat persis 200
  recorded=false tepat1. S5 duplikat dedupe nominal/
  teks beda recorded=false baris asli utuh. S6 secret
  salah 401 + heartbeat nol baris. S7 arah out baris
  kedua.
- S7a fault nonduplikat nyata CHECK constraint
  sementara (`ck_a115_fault`): strict 500
  insert_failed, nol baris parsial, total tetap2, nol
  settlement. S7b constraint dicabut, retry data
  persis 200 recorded=true tepat1 baris utuh semua
  field (device/pkg/direction/amount/title/text/
  notif_time/dedupe), total3.
- S7c 1062 unique key lain sementara
  (`uq_a115_other` raw_title+raw_text, dedupe baru):
  kontrol `INSERT IGNORE` audit114 (`060530d9…`)
  menelan jadi 200 recorded=false nol baris (sukses
  semu terbukti), strict audit115 500 insert_failed
  nol baris parsial total tetap3. S7d indeks dicabut,
  retry data persis 200 recorded=true tepat1 utuh
  total4, schema_fp kembali fingerprint awal.
- S8 settlement/baca-balik ditolak 14/14 (1142/1143)
  termasuk blind mass-UPDATE + SELECT id. S9 kontrol
  positif SELECT (id,secret_hash) jalan. S10 re-apply
  idempoten fingerprint sama. S11 grant lebar sisa
  test terdeteksi drift=BLOCK, S12 kembali exact.
- S13 rollback absent fingerprint == pra-delta
  `e3b0c442…`, rute 401, 4 baris lama utuh, skema
  utuh. S14 re-apply exact fingerprint sama, simpan
  lagi tepat1 (total5). Cleanup container/network/
  berkas secret-tls sisa 0.

## Residual / NOT RUN jujur

- Belum masuk kandidat terintegrasi/manifest, belum
  apply staging/produksi, belum deploy — GO owner
  terpisah di gerbang GO3 (integrasi leg A+B satu
  kandidat terverioning per re-audit).
- Semantik strict data-error (mis. 1406/1366) bergantung
  `STRICT_TRANS_TABLES` sesi target; terbukti di iso,
  wajib diverifikasi pada postcondition apply GO3.
  Kode tidak memaksa sql_mode sesi.
- Iso subset principal kandidat + skema catat_* persis
  staging, bukan composed penuh; device g57/rute live
  tidak diuji (custody owner, nol capture/replay).
- Diskriminasi duplikat bertumpu errno 1062 + nama key
  persis di pesan server MariaDB/MySQL; format pesan
  lain = 500 fail-closed (retry aman), bukan sukses
  semu.

Artefak: `b-recorder.md`, `catat-strict-insert.patch`,
`catat-patched.php`, `catat.php` (pin staging),
`catat-ignore-a114.php` (kontrol), delta/rollback/
state-check SQL, `provision-a108-recorder.patch`,
`run-a115b.sh` (`b23b82af…`), `harness-a115b.php`
(`7c655335…`), `run1.log`. Semua sanitized: tanpa
secret/data pelanggan.
