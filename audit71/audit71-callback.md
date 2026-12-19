# Audit71 item 1 — Immutable callback identity kedua billing: PASS staging + klon exact-version, DDL revisi hash baru; produksi tidak dieksekusi, HOLD tetap

**Tanggal:** 16 Desember 2026, ±06:01–06:20 WIB. **Item 1.**
Acuan: review independen `7752367061` butir P0 (7 update terlarang
lolos di level DB audit70) + keputusan owner `7752473437` butir 1.
**Staging saja**: warganet staging laptopgrt2 (DB
`warganet_staging`, MariaDB 11.8.9) dan deV2 stbjkt (DB `deV2`,
MariaDB 11.4.14) dipatch; **produksi tidak dieksekusi / tidak
dimutasi** kedua billing. Log **918/919/920 lestari** `logged`,
`amount=NULL`, `applied_at=NULL` awal–akhir kedua staging,
**containment ON**, checkout Midtrans **OFF**,
`min_writer_version=1` (min=1), B14/CAPTURE tetap false, Tripay
DEFERRED. Tanpa merge, pilot, capture, replay live, kirim live,
atau charge.

**Hasil persis:** harness identity **82 PASS / 0 FAIL** di klon
MariaDB **10.11.14** dan **82 PASS / 0 FAIL** di klon MariaDB
**10.5.28**; harness yang sama **85 PASS / 0 FAIL** di staging
warganet dan **85 PASS / 0 FAIL** di deV2 (82 + 918/919/920
awal/akhir + rollback fixture utuh); regresi terdampak suite mt
**82 PASS / 0 FAIL** warganet dan **100 PASS / 0 FAIL** deV2. DDL revisi
di `audit71-sql/` (manifest di sana).

## 1) Kontrak yang ditegakkan (dari kode aplikasi terbaca)

- Aplikasi mengikat `authoritative_txn_id` hanya dari NULL/`''`
  (`UPDATE ... AND (authoritative_txn_id IS NULL OR
  authoritative_txn_id='')`), sesudah `trim`, membandingkan
  string persis (`!==`); lama berbeda = conflict karantina tanpa
  retarget. Jadi whitespace tepi tidak pernah sah dari aplikasi
  dan case tidak pernah dinormalisasi — DB menolak, bukan
  mengkanonikkan.
- Jalur update sah lain: isi COALESCE dari NULL untuk
  `target_id`/`id_pelanggan`/`amount_base`/`amount_expected`,
  transisi `state` + `amount_paid` sebelum settled, `reason`
  bebas. `merchant_account` tidak pernah di-update aplikasi
  sesudah INSERT (checkout wajib non-kosong, callback NULL).
- Data staging lama kedua billing 100% dalam alfabet aman:
  warganet 205 baris (auth terikat 120, NULL 85, kosong 0),
  deV2 340 baris (auth terikat 231, NULL 109, kosong 0);
  `baris_lama_melanggar_validasi=0`, merchant/id_pelanggan/auth
  kosong = 0 kedua staging sebelum patch.

## 2) Patch (identik kedua billing, hanya nama tabel beda)

1. **Collation identity `utf8mb4_bin`** eksplisit untuk
   `account`, `provider`, `provider_ref`, `provider_ref_hash`,
   `id_pelanggan`, `merchant_account`, `authoritative_txn_id`.
   Sebelumnya warganet `utf8mb4_uca1400_ai_ci` (varian
   case/aksen/spasi akhir = kunci sama) dan v2New campuran
   `general_ci`/`utf8mb4_bin`. Kini kunci unik
   `(account, authoritative_txn_id)` bersemantik sama kedua
   billing dan selaras aplikasi: varian case = kunci beda
   (terbukti insert lolos), txn byte sama akun sama = 1062,
   txn sama akun beda = kunci beda, NULL ganda tetap diizinkan
   indeks unik (belum terikat).
2. **`trg_a58_cb_upd` byte-aware** (`BINARY ... <=>` termasuk
   nullable): semua field immutable lama + `authoritative_txn_id`
   yang sebelumnya tidak disebut trigger (temuan audit70).
   Binding awal dari NULL boleh; `authoritative` juga dari `''`
   legacy; ubah/hapus sesudah terikat ditolak byte persis di
   state apa pun (settled/pending/karantina), termasuk ke
   NULL/`''`/spasi akhir/case beda, dan `''`->NULL ditolak.
   `merchant_account` tetap strict termasuk NULL tidak boleh
   diisi (tidak ada jalur aplikasi; mengizinkan = melemahkan).
   Invariant settled `state`/`amount_paid` dipertahankan,
   `state` kini byte-aware (`SETTLED` ditolak). DELETE tetap
   ditolak trigger lama.
3. **Trigger baru `trg_a71_cb_identity_ins`** (BEFORE INSERT):
   menolak whitespace di mana pun, non-ASCII, alfabet di luar
   kontrak provider sejak INSERT (account/merchant
   `^[A-Za-z0-9][A-Za-z0-9._:/@-]*$`, provider
   `^[A-Za-z][A-Za-z0-9_-]*$`, provider_ref/id_pelanggan/
   authoritative `^[A-Za-z0-9][A-Za-z0-9._:/-]*$`, hash
   `^[0-9a-f]{64}$`; authoritative/id_pelanggan NULL/`''`
   diterima sebagai belum terikat legacy). Binding awal lewat
   UPDATE juga divalidasi alfabet yang sama. Karena varian
   spasi tidak dapat lahir, PAD SPACE `utf8mb4_bin` tidak lagi
   mengaburkan kunci unik: atas domain tervalidasi kunci unik
   byte-exact, tanpa kolom hash tambahan dan tanpa normalisasi
   case. Jumlah trigger DDL 73 -> 74.

Hash badan trigger staging (SHA256 `ACTION_STATEMENT`, identik
kedua billing): `trg_a58_cb_upd`
`16e4f75a7e2b148f7d7b4b8475d8edba767a2ba40f86bd68f8f334d347ce1219`,
`trg_a71_cb_identity_ins`
`7474770d516dbcaa30211f4712247d9728cf30907cce5ec0d23cc1cab31ff9c5`.

## 3) DDL revisi (`audit71-sql/`)

| Berkas | Byte | Baris | SHA256 |
|---|---:|---:|---|
| `audit71-ddl-warganet.sql` | 61.828 | 1.176 | `7b87781dd166bc431a4494e79869a4f33f3398435992063c101ab10ce43f8476` |
| `audit71-ddl-v2new.sql` | 65.710 | 1.091 | `b2eae0dfd3e1c73deb15a57bcc98a8628fd1a8310c84bd6af772217f4532cc88` |
| `manifest.md` | — | — | `21e1b9fa07a7ded6711ba4fd78e6e85a339fcd646958efd6369680ae90aefc34` |

Basis warganet `dd3fa64d…`, basis v2New seed-gate `21638ab3…`
(seed-gate audit70 utuh). Generator `build-sql.py` memaksa tiap
penggantian tepat 1x; diff hanya kepala berkas + blok tabel
callback (collation, badan `trg_a58_cb_upd`, trigger insert
baru). Hash revisi wajib review independen sebelum jendela;
berkas bukan izin eksekusi. Catatan: `audit70-verify-v2new.sql`
masih menghitung 73 trigger/badan lama — verifikasi v2New wajib
diperbarui ke 74 + hash badan §2 sebelum jendela (di luar item
ini, dicatat di manifest).

## 4) Bukti klon exact-version (terisolasi, laptopgrt2)

Image resmi ditarik 06:05–06:07 WIB: `mariadb:10.11.14` digest
`sha256:dbe56e20372fc6d6b8e0e396866ba89c4c7f128c38c4f59aaa54d957db95790c`,
`mariadb:10.5.28` digest
`sha256:c8bb76c7d0fd384a8a9f230c42a879be8e1052783c8007caa1320a630273b425`.
Klon sekali pakai: network khusus tanpa port publik, datadir
tmpfs, buffer pool 64M, dibersihkan sesudahnya (container +
network dihapus; image tersisa sebagai cache di laptopgrt2).
Blok CREATE TABLE + 3 trigger diekstrak persis dari DDL revisi
(`clone-wg.sql` `22c8ec60…`, `clone-v2.sql` `2dc76871…`),
apply + rerun idempoten 0 error, lalu harness yang sama:

- MariaDB `10.11.14-MariaDB-ubu2204`: **82 PASS / 0 FAIL**.
- MariaDB `10.5.28-MariaDB-ubu2004`: **82 PASS / 0 FAIL**.

Nomor versi persis produksi; suffix build distro berbeda dari
produksi (`0ubuntu0.24.04.1` / `0+deb11u1`) — dinyatakan apa
adanya. Rehearsal berkas DDL utuh atas skema produksi **NOT
RUN** di item ini (butuh klon skema produksi; diff dari basis
yang sudah rehearsal audit68/70 hanya blok callback yang
direhearsal persis di sini).

Isi harness (82): insert positif 7 (termasuk varian case kunci
beda, cross-account, duplikat 1062, NULL ganda); insert negatif
identity 20 (spasi awal/akhir/tengah/tab, non-ASCII, karakter
invalid, hash uppercase/pendek, merchant kosong, awalan strip,
plus) semua errno 1644; update positif 9 (ikat NULL->valid,
retry nilai sama, COALESCE fill, ikat `''`->valid, transisi
settled, reason settled, identity nilai sama, reason baris
auth kosong); update negatif settled 25 + DELETE 1; binding
invalid/rebind/cross-order 1062/merchant strict/id_pelanggan
fill 11; collation + keberadaan trigger 3. Satu FAIL awal
(`''`->NULL lolos, 81/1 kedua versi) diperbaiki di trigger
sebelum staging disentuh, rerun 82/0.

## 5) Bukti staging (patch terpasang)

Backup definisi lama (SHOW CREATE + semua trigger tabel) ditulis
sebelum mutasi, di luar webroot, mode 600:
laptopgrt2 `/root/a71/a71-backup-wg-20261216-061248.sql`
SHA256 `541388b8292f2fc939fabc61406846e3cc5794157ed0b9409909b31250966206`;
stbjkt `/root/a71/a71-backup-dev2-20261216-061316.sql`
SHA256 `df5b17bde47de934bdaca020ea18fa73de0704c65611b683ed71499ff9211b07`.
Apply per staging: 1 ALTER collation + DROP/CREATE 2 trigger,
semua ok; baris utuh (205 / 340), fence min=1, 918/919/920
lestari. Harness dalam transaksi rollback: **85 PASS / 0 FAIL**
tiap staging, jumlah baris akhir = awal.

Regresi terdampak suite mt (callback Midtrans, drive kanonis
audit70/audit69, intent lock, fake lokal): warganet **82 PASS /
0 FAIL** (`DRIVE-WG: SEMUA LULUS`, 918/919/920 logged=3), deV2
**100 PASS / 0 FAIL** (`DRIVE-DEV2: SEMUA LULUS`, 918/919/920 logged=3). Regresi kanonis penuh 639/503 **NOT RUN** di item
ini (suite lain tidak menyentuh tabel callback; mt adalah suite
terdampak langsung) — dicatat sebagai batas, bukan klaim PASS.

Alat di `audit71-callback-work/` (tidak diterbitkan):
`harness-a71.php` `18a79a38…`, `build-sql.py` `a520bea3…`,
`extract-clone.py` `3b5d7587…`, `gen-apply.py` `cf7d257e…`,
`apply-wg.php` `3626abc7…`, `apply-dev2.php` `8b64b056…`,
`run-clones.sh` `5747be0a…`, log `logs/clones.log`
`af47dd72…`, `logs/staging-wg.log` `c2c74239…`,
`logs/staging-dev2.log` `2999b2b3…`, `logs/mt-wg.log`
`ba36964a…`, `logs/mt-dev2.log` `1dffb1e8…`. Tanpa secret/data
pelanggan di artefak; fixture sintetis `a71fix-*`.

## 6) Matriks status

| Butir | Status |
|---|---|
| Immutable `authoritative_txn_id` + identity byte-aware nullable, binding awal NULL/`''` sah, ubah/hapus ditolak | **PASS** klon 10.11.14 82/0, klon 10.5.28 82/0, staging 85/0 + 85/0 |
| Tolak whitespace/invalid identity sejak INSERT + binding | **PASS** (20 insert negatif + binding invalid, errno 1644) |
| Semantik kunci unik selaras kontrak provider, tanpa normalisasi case | **PASS** (`utf8mb4_bin` + domain tervalidasi; case beda = kunci beda, byte sama = 1062) |
| DDL revisi kedua billing + hash | **PASS** berkas `7b87781d…` / `b2eae0df…`; review independen hash baru **BELUM** |
| Regresi terdampak mt | **PASS** warganet 82/0; deV2 100/0 |
| Rehearsal DDL utuh skema produksi / regresi kanonis penuh | **NOT RUN** item ini (batas dinyatakan §4–§5) |
| Eksekusi produksi | **BLOCKED** — jendela + review hash + gerbang lain; bukan RELEASE APPROVED |

Produksi tidak dieksekusi, 918/919/920 lestari, containment ON,
checkout OFF, min=1, B14/CAPTURE false, Tripay deferred.
Temuan audit70 §5 (7 update lolos) tertutup di staging + klon
exact-version; klaim immutable level DB kini terbukti untuk
tabel callback, menunggu review independen atas hash DDL revisi
sebelum port. **HOLD tetap — bukan RELEASE APPROVED.**
