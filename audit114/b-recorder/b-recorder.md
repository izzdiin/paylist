# Audit114 leg B — delta grant recorder least-privilege

Tanggal: 23 Des 2026 WIB. Status keseluruhan tetap
**NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi/diprobe; staging live hanya
read-only (salinan `catat.php` WG sha256 `531fedda…`
persis pin audit113 + `SHOW CREATE TABLE catat_*`
schema-only). Iso disposable laptopgrt2, cleanup
terverifikasi, container staging tetap Up, direktori
kerja laptopgrt2 dihapus. Tanpa publish/PR.

Menjawab re-audit audit113 poin 2: kandidat final
principal-delta (`b1ec4852…`, manifest `68f0ea0a…`
28 entri) tanpa grant `catat_config`/`catat_uang`
sehingga recorder myBCA fail-closed 401; sukses audit113
C2 hanya grant test sementara tabel-utuh bukan kandidat.

## Temuan pengukuran (menentukan bentuk delta)

`catat.php` staging memakai `INSERT ... ON DUPLICATE
KEY UPDATE id=id`. Di MariaDB 11.8.9 cek privilege
klausa itu memaksa UPDATE 9 kolom (id + 8 kolom insert)
+ SELECT(id) `catat_uang`: INSERT8+UPDATE(id) saja =
1143 kolom `device` (prepare_failed, sama audit113
run2), +UPDATE8 tanpa SELECT(id) = 1143 kolom `id`.
Grant minimal kode lama itu terbukti membuka blind
mass-UPDATE isi catatan (`UPDATE catat_uang SET
amount=1` tanpa WHERE sukses, amount fixture berubah)
— bukan least-privilege, jadi tidak dipakai.

Delta v1 karena itu terkopling patch kode satu baris
`INSERT IGNORE` (`catat-insert-ignore.patch`, terpatch
`060530d9…`): semantik duplikat sama (dedupe sama =
nol sisip, `affected_rows` 0; baru = 1), field sudah
dibatasi PHP persis lebar kolom + amount/direction
tervalidasi. Principal recorder menjadi append-only.

## Delta terverioning v1

- `recorder-grant-delta.sql` (`5b443ea4…`): 2 GRANT
  kolom, total 10 grant kolom, nol tabel-utuh/UPDATE:
  SELECT (id, secret_hash) `catat_config`; INSERT
  (device, source_pkg, direction, amount, raw_title,
  raw_text, notif_time, dedupe_key) `catat_uang`.
  Tanpa SELECT/UPDATE/DELETE `catat_uang`, tanpa tulis/
  baca metadata `catat_config`, nol grant settlement.
- `recorder-grant-rollback.sql` (`2446afc6…`): REVOKE
  cermin persis 10 grant; rute kembali 401, baris lama
  utuh. Urutan rollback: cabut grant dulu, baru revert
  kode. Urutan apply: kode dulu, baru grant.
- `recorder-state-check.sql` (`da7908f5…`): klasifikasi
  absent/exact/drift + fingerprint grant kanonis +
  fingerprint skema/indeks unik. Baris `tables_priv`
  `Table_priv=''` adalah placeholder grant kolom
  MariaDB, wajib difilter (run3 membuktikan rows 13
  semu tanpanya).
- `provision-a108-recorder.patch`: 2 entri
  `grants_for` WG notify (mengalir ke
  `expected_grants`), terverifikasi apply ke salinan +
  v2New nol recorder. BELUM diterapkan ke kandidat.

## Bukti iso run6 PASS=24 FAIL=0

Runner 8/0 + harness 16/0, 23 Des 08:56 WIB. DB
MariaDB 11.8.9 + web PHP 8.4.28 uid1002, db_config
notify restricted TLS-verify, principal subset kandidat
restricted (SELECT payment/pelanggan/pemasukan,
paylist_log kolom sempit tanpa applied_at), fixture
collision payment UNPAID 80674 poin7 masa5. Riwayat
jujur: run1 subnet bentrok staging-net, run2 setup SQL
tidak masuk (docker exec tanpa -i), run3 placeholder
tables_priv + db_config tak terbaca web, run4 grant
11-kolom prepare_failed (memicu pengukuran di atas),
run5 sama sesudah mode db_config diperbaiki.

- S0–S1 pra-delta state absent, recorder 401 nol
  catatan/settlement (reproduksi grant-gap C1).
- S2 apply delta state exact 10 grant kolom, grant_fp
  `4e9e63b4…` (absent `e3b0c442…`), schema_fp
  `4547a573…` utuh. S2b kopling negatif: catat.php
  lama di bawah grant sempit prepare_failed 500 nol
  catatan/settlement.
- S3 sah 200 recorded=true direction=in tepat1 baris
  persis, nol settlement walau collision. S4 duplikat
  persis recorded=false tepat1. S5 duplikat dedupe sama
  nominal/teks beda recorded=false baris asli utuh.
  S6 secret salah 401 + heartbeat nol baris. S7 arah
  out tercatat baris kedua.
- S8 settlement/baca-balik ditolak 14/14 (1142/1143):
  UPDATE payment PAID, INSERT pemasukan, UPDATE
  pelanggan poin/masa, UPDATE paylist_log applied_at,
  SELECT catat_uang utuh/amount/id, UPDATE amount
  terarah + blind mass-UPDATE, DELETE catat_uang,
  SELECT updated_by, UPDATE/INSERT/DELETE catat_config.
  S9 kontrol positif SELECT (id,secret_hash) jalan.
- S10 re-apply idempoten fingerprint sama. S11 grant
  lebar sisa test SELECT tabel-utuh terdeteksi
  drift=BLOCK, S12 dibersihkan kembali exact.
- S13 rollback absent fingerprint == pra-delta, rute
  401, 2 baris lama utuh, skema utuh. S14 re-apply
  exact fingerprint sama, simpan lagi tepat1 (total3).

## Residual / NOT RUN jujur

- Belum masuk kandidat: manifest 28→29 entri, re-pin
  PIN_RENDERED_DELTA/fingerprint provision, apply
  staging/produksi, deploy patch kode — semua GO owner
  terpisah sebelum GO3. Delta ini usulan terverioning
  + bukti iso, bukan izin apply.
- Iso memakai subset principal kandidat + skema catat_*
  persis staging, bukan composed penuh audit113
  (receipt/CLI release tidak diulang; perilaku delta
  recorder terisolasi dari jalur itu, grant settlement
  principal tidak diubah delta ini).
- Perilaku device g57/rute live tidak diuji (custody
  owner; nol capture/replay). INSERT IGNORE menelan
  error sisip lain secara teori; permukaan itu dibatasi
  validasi/batas field PHP di atas, dicatat apa adanya.

Artefak: `b-recorder.md`, `recorder-grant-delta.sql`,
`recorder-grant-rollback.sql`, `recorder-state-check.sql`,
`catat-insert-ignore.patch`, `catat.php` (pin staging),
`catat-patched.php`, `provision-a108-recorder.patch`,
`run-a114b.sh`, `harness-a114b.php`, `run1–6.log`.
Semua sanitized: tanpa secret/data pelanggan.
