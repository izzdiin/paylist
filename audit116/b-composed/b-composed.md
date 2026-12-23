# Audit116 leg B — satu manifest composed immutable

Tanggal: 23 Des 2026 WIB. Status **NO-GO / RELEASE HOLD,
release OFF, checkout OFF**. Produksi tidak dimutasi,
staging live tidak disentuh leg ini (basis diambil
read-only dari laptopgrt2). Menjawab re-audit audit115
`review-7979350700` poin 3: kandidat terpin audit115
belum terverifikasi sebagai kandidat deployment
terintegrasi.

## Rakit deterministik (`assemble.py`)

Satu kandidat di `candidate/` (71 berkas), urutan overlay
persis runner iso audit110/113/115:

1. Tree final audit89 `paylist/` + `bayarQR/` (47 berkas).
2. Kandidat audit106 final subset (hashes-final 28 entri,
   berkas manifest `68f0ea0a…`, terverifikasi `sha256sum
   -c` 28/28 sebelum rakit) + `finaltree-poin/kontak` +
   `support/kode_unik_alloc` + `checkpoint_sink.py`.
3. Audit115-A final provenance 6 berkas
   (containment_b/containment_release/release_authority
   kedua tree).
4. Audit116 parser exact-package `paylist_match.php`
   (`61e93009…`) + `qris_match.php` (`f3a5239d…`).
5. Audit115-B recorder `paylist/catat.php` strict INSERT
   (`f13fa750…`, persis pin audit115).
6. `db_config.php`/`env_loader.php` kandidat fail-closed
   audit109-A byte-identik (`7251034e…`/`8d09aae1…`).

Di luar source: `sql/` 11 berkas (8 SQL kandidat audit106
+ recorder delta/rollback/state-check audit115),
`config/` (generator audit115 + authority-config
sanitized + package-mappings exact), `provision/`
(provision-final + patch recorder + rendered grants).

## Manifest

`composed-manifest.txt`: 71 entri SHA-256 terurut atas
seluruh berkas `candidate/`, digest manifest
`be0ad5f2…`. Verifikasi mandiri sesudah rakit:
`sha256sum -c` 71/71 OK, nol substring parser
`stripos…shopeepay` tersisa di source. Manifest tidak
memuat dirinya; digestnya dipin di laporan audit116 +
komentar PR, jadi tamper manifest terdeteksi dari luar.

## Config + package mappings sanitized

- `config/authority-config.sanitized.json` (`6f0019e4…`)
  dirender generator audit115 persis: providers +
  provider_packages exact per billing (WG gopay saja,
  v2 shopeepay+gopay, `lainnya=[]` nonaktif fail-closed),
  release_enabled=false, executor warganet, operator
  Izzudin/backup Ridwan. Password =
  `<dari-secret-store>`, identitas journal/lock nol
  (genesis diprovisi saat GO), host/schema/server_id
  nilai iso audit115 wajib re-pin target staging GO2.
- `config/package-mappings.json` (`7c3cfe76…`): 4 rute
  g57 custody owner 22 Des + provider_packages +
  package parser exact `com.shopeepay.merchant.id`.
  Consumer `com.shopeepay.id` tercatat di rute Shopee
  tetapi BUKAN merchant: receipt kanonis tidak lahir
  darinya.

## Provision + rendered grants

`provision/provision-final.py` (`9078adee…`) =
provision-a108 final (`399cb56c…`) + grant recorder
audit114-B (SELECT kolom `catat_config` + INSERT 8 kolom
`catat_uang` ke notify WG; komentar diselaraskan strict
INSERT audit115, grant identik patch
`provision-a108-recorder.patch` ikut paket). Pin
manifest baseline 28 entri + rendered-delta +
fingerprint iso di dalam provision tidak berubah:
manifest composed audit116 mengikat overlay di atas
baseline itu, provision tetap menolak tamper baseline.
`provision/rendered-role-grants.sql` (`8fe36679…`)
dirender dari `grants_for()` provision-final persis
(notify/writer/ro/worker/web kedua billing, termasuk 2
grant recorder); schema/host/password placeholder,
REQUIRE SSL + ACCOUNT LOCK awal oleh provision,
definer akun minimal di `sql/principal-delta.sql`.

## Residual / NOT RUN jujur

- Kandidat belum apply staging/produksi; GO2 cutover+TLS
  lalu GO3 apply tetap persetujuan eksplisit terpisah,
  sesudah hold/drain terotorisasi + terbukti.
- Pin target/fingerprint/rendered-delta provision dan
  host/schema config adalah nilai iso; re-pin target
  staging aktual wajib di GO2/GO3 dengan fingerprint
  segar, bukan dianggap sudah cocok staging live.
- Smoke gabungan terbatas leg C membuktikan jalur
  terdampak atas tree yang sama; suite diterima
  audit115 tidak diulang penuh.
- #11 callback BLOCKED, penutupan GO1 belum
  terverifikasi, hold/drain+TLS aktual NOT RUN.

Artefak: `assemble.py`, `composed-manifest.txt`,
`candidate/**` (71 berkas sanitized, scan pola kredensial
hardcoded bersih selain placeholder). Basis mentah
`base/` tidak dipublish (sudah terwakili source rakitan
+ hash baseline di atas).
