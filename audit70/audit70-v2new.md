# Audit70 jalur 3 — SQL verifikasi + seed-gate v2New PASS di bayangan staging, mapping BANGKA satu merchant/satu alias terverifikasi rencana+staging, semantik kunci terbukti, trigger callback FAIL membekukan authoritative_txn_id; produksi tidak dimutasi, HOLD tetap

**Tanggal:** 16 Desember 2026, ±03:04–03:10 WIB. **Jalur 3.**
Acuan: review independen `7747962626` (Audit69 SQL) dan
klarifikasi owner `7748104380` (BANGKA duplikat data).
**Produksi tidak dimutasi**: v2New (stbjkt, container `v2New`,
DB `v2`, MariaDB 10.5.28) hanya dibaca dalam sesi
`TRANSACTION READ ONLY`; uji tulis hanya di staging deV2
(DB `deV2`, MariaDB 11.4.14) berupa tabel temporer, penolakan
yang tidak menulis, dan transaksi callback yang di-rollback.
Tanpa kirim live/charge/replay, checkout OFF, containment ON,
min=1, B14/CAPTURE false, Tripay deferred, D19/D35 tetap.
Log **918/919/920 lestari** `logged`, `amount=NULL`,
`applied_at=NULL` di produksi dan deV2, awal dan akhir.

**Hasil persis: harness deV2 64 PASS / 0 FAIL**, dengan
**7 temuan negatif** trigger callback (§5) yang dicatat sebagai
FAIL klaim immutable di level DB, bukan ditandai PASS.
SQL verifikasi read-only jalan di deV2 30 result set errno 0.
Rehearsal DDL utuh revisi pada klon 10.5.28 **NOT RUN** (§2).

Artefak publish-able di `audit70-sql/`:

| Berkas | Byte | Baris | SHA256 |
|---|---:|---:|---|
| `audit70-ddl-v2new-seedgate.sql` | 60.960 | 1.015 | `21638ab3f156c10f00d6e690cdcb846c5bb257029c0f96685a1105cde3f50b09` |
| `audit70-verify-v2new.sql` | 12.638 | 241 | `e0190a89a81e7026d38d04798e097d0e84945009cabafe4299f01037505f8857` |
| `manifest.md` | 7.262 | 139 | `b346d518f2c2f9fabd29ba2229f7bcf113d5750a2039c2d5541dfd074173e492` |

Alat di `audit70-v2new-work/` (tidak diterbitkan):
`harness-a70.php` `afd08370…`, `probe-prod-a70.php`
`8cf6d000…`, `verify-run-a70.php` `e658d314…`,
`build-sql.py` `24e4dd3e…`, log `logs/run-a70.log`
`9849f1b4…` (log memuat nilai staging, jangan diterbitkan).

## 1) SQL verifikasi v2New publish-able: PASS

`audit70-verify-v2new.sql` menggantikan `audit68-verify.sql`
yang belum terpublish. Murni `SELECT`/`SET NAMES`, tanpa `USE`
(DB dipilih operator), aman dalam `TRANSACTION READ ONLY`,
scan secret bersih (kata `token` hanya nama kolom
`claim_token`; hex panjang hanya digest sha256 string kosong).
Fase A sesudah DDL sebelum aktivasi: target DB/versi, 27 tabel
kandidat, collation tabel dan kunci identitas, kolom+indeks
aditif, 73 trigger beserta definer dan SHA256 badan, seed
persis, deny meta/count/digest hitung ulang/generation/log,
tabel kandidat kosong, router legacy (id+nama+hex saja,
host/user/password tidak dibaca), agregat distribusi router,
log 918/919/920. Fase B sesudah create merchant di jendela:
registry BANGKA tepat 1, alias terbuka tepat 1, satu merchant.
Nilai harapan tertulis di komentar tiap seksi. Dijalankan
read-only di deV2: 30 result set, errno 0; nilai staging
(registry 50, deny generation 37, alert staging aktif) memang
bukan nilai harapan produksi dan tidak diklaim demikian.

## 2) Assert fail-fast sebelum trigger recreation: PASS bayangan, rehearsal utuh NOT RUN

DDL revisi `audit70-ddl-v2new-seedgate.sql` menggantikan untuk
review DDL audit68 `1569ab4c…`. Diff minimum dan terverifikasi:
kepala berkas; seed satu tangkapan timestamp
(`@a70_seed_utc`/`@a70_seed_now`) agar pasangan retention
config/history dan deny meta/log persis sama; blok
`A70-SEED-GATE` sesudah seed **sebelum** seksi 4 trigger.
Seksi CREATE 27 tabel, ALTER, dan trigger 73 **byte-identik**
dengan audit68 (generator membuktikannya, bukan klaim manual).

9 assert fail-fast (tabel temporer `CHECK(ok=1)`, penanda
`SELECT` per gerbang, perbandingan string `BINARY`):
fence min=1/epoch=1; alert mati; retensi `__default__` 30 hari
v1 `effective=updated`; history cocok config nilai+timestamp;
deny meta seed kosong persis (version/generation/source_epoch
=1, count=0, digest `SHA2('',256)`, source/note persis, umur
−300..86.400 detik); deny_total kosong + digest kanonik hitung
ulang (`SHA2` atas total terurut gabung koma, sama dengan
`qris_legacy_deny_digest`) cocok meta; deny sync log 1 baris
dengan generation maksimum dan seluruh field termasuk
`synced_at` persis sama meta; merchant registry/alias/tenant
kosong; callback/claims/evidence/generations kosong.
Kegagalan menghentikan klien (tanpa `--force`) sebelum satu
pun `DROP TRIGGER`.

Bukti di tabel temporer bayangan deV2 (shadow, tanpa mutasi
persisten): seed segar dari berkas persis PASS 9/9; 13 varian
menyimpang ditolak di gerbang yang benar dengan errno 4025 —
fence min=2 (1/9), alert enabled (2/9), retensi 31 hari (3/9),
history effective +1 detik (4/9), digest deny salah, count=1,
generation=2, source spasi akhir, `synced_at` basi 90.000
detik (semua 5/9), deny_total berisi (6/9), log `synced_at`
+1 detik (7/9), registry tidak kosong (8/9), callback tidak
kosong (9/9); seed pra-ada menyimpang (fence min=2) tidak
ditimpa `INSERT IGNORE` dan ditolak gerbang 1/9; sesudah semua
varian dipulihkan gate PASS lagi.

Batas jujur: gerbang ini checkpoint awal — rerun utuh sesudah
deny tersinkron/merchant terdaftar/fence naik berhenti di
gerbang, fail-closed disengaja. Seed kosong bukan bukti sumber
otoritatif kosong; aktivasi alokator tetap menunggu sync deny
tervalidasi. Hash baru wajib review independen + rehearsal
seed/assert pada klon 10.5.28 persis sebelum eksekusi;
rehearsal utuh revisi **NOT RUN** di pekerjaan ini.

## 3) Mapping BANGKA: PASS rencana + staging, eksekusi produksi BLOCKED jendela

Produksi read-only 03:08 WIB terverifikasi ulang: router
id 1 dan 2 keduanya `BANGKA` hex `42414E474B41` (duplikat data
sesuai klarifikasi owner, bukan tenant terpisah); 26/26
pelanggan `router='BANGKA'`; proforma PAID BANGKA 3 / PAID
NULL 259 / UNPAID NULL 11; registry/alias/deny/fence belum
ada; 41 tabel, 0 trigger; 918/919/920 lestari.

Rencana jendela (belum dieksekusi): sesudah DDL + verifikasi
fase A PASS, buat **satu** merchant lewat jalur resmi
`qris_d36_create_merchant($db,'BANGKA',provenance)` —
`merchant_id` dibangkitkan saat itu di produksi, bukan disalin
dari staging — menghasilkan tepat satu alias terbuka `BANGKA`
kind `created`, lalu verifikasi fase B. Dua baris router
legacy tidak dihapus/diubah, perilaku seleksi router tidak
diubah, alias tambahan/varian case tidak dibuat. Jalur
registrasi router NULL/`__default__` tidak diputuskan di sini.

Bukti staging deV2 (registry 50/alias 52 awal=akhir, deny
generation 37/count 4 awal=akhir): resolve `BANGKA` satu
merchant; dua label legacy `BANGKA` resolve identitas yang
sama; alias terbuka BANGKA tepat 1 dari 1 merchant (staging
kind `observed-a59`, provenance observasi migrasi — bukan
bukti bentuk produksi); create merchant `BANGKA` duplikat
ditolak; alias `BANGKA` ke merchant lain ditolak; registry/
alias tidak berubah oleh penolakan; resolve tetap merchant
asal. Router legacy staging hanya dibaca (id 1 BANGKA, id 2
zdin — staging memang beda dari duplikat produksi).

## 4) Semantik kunci trailing space/case/non-ASCII: terbukti, kontrak antar-billing belum sama

Alias merchant (aplikasi): hash SHA-256 atas nama ter-trim,
peka case. ` BANGKA `, `BANGKA\t`, `\nBANGKA` resolve merchant
sama; `bangka`, `Bangka`, `BANG KA`, `BANGKÁ`, fullwidth
`ＢＡＮＧＫＡ`, `BANGKA-2` resolve `null` fail-closed tanpa
membuat merchant. Label produksi persis `BANGKA` aman; varian
case tidak diam-diam jatuh ke tenant lain, tetapi juga tidak
resolve — operator tidak boleh mengarang alias varian.

Kunci unik `(account, authoritative_txn_id)` di tabel temporer:

| Varian | v2New DDL `utf8mb4_bin` (+account `general_ci`) | ai_ci `utf8mb4_uca1400_ai_ci` (WG + staging deV2) |
|---|---|---|
| spasi akhir auth | **duplikat** errno 1062 (PAD SPACE, bukan byte-exact) | duplikat |
| case auth beda | kunci **beda** (insert lolos) | **duplikat** |
| spasi awal auth | kunci beda | — |
| account case+spasi akhir | duplikat (`general_ci`) | duplikat |
| é vs e | kunci beda | **duplikat** (aksen diabaikan) |
| é precomposed vs e+combining | kunci beda | **duplikat** |
| É vs é | kunci beda | **duplikat** |
| auth NULL ganda | diizinkan indeks unik | sama (sifat NULL) |

Catatan: di staging deV2 kolom `authoritative_txn_id` masih
ai_ci; `utf8mb4_bin` adalah transformasi targeted DDL produksi
v2New, jadi semantik bin dibuktikan di tabel temporer
bercollation persis DDL, bukan dari kolom staging. Kesimpulan
review terbukti: `utf8mb4_bin` tidak byte-exact untuk spasi
akhir, dan kontrak identitas WG ai_ci vs v2New bin berbeda —
ID yang hanya beda case/aksen adalah dua kunci di v2New
tetapi satu kunci di WG. Aplikasi membandingkan string persis
(`!==`), jadi varian trailing/case dari provider akan
konflik/karantina di aplikasi walau indeks unik bin menganggap
spasi akhir sama. Keputusan yang masih dibutuhkan sebelum
klaim byte-exact: kanonikalisasi/penolakan ID ambigu di
ingestion (mis. tolak whitespace tepi dan non-ASCII, tetapkan
alfabet+case provider) yang sama kedua billing. Paket ini
tidak mengarang alfabet provider.

## 5) Trigger callback immutable authoritative_txn_id: FAIL di level DB, PASS guard aplikasi

Badan `trg_a58_cb_upd` deV2 tidak menyebut
`authoritative_txn_id` (verifikasi fase A4 menghitung 0).
Uji negatif dalam transaksi yang di-rollback (fixture bersih
sesudahnya, terbukti 0 baris): kontrol settled state/
amount_paid/target_id berubah ditolak errno 1644, ikat awal
NULL→txn lolos. Tetapi **7 update lolos di level DB**:
authoritative settled→txn lain, settled→NULL, settled→spasi
akhir, settled→case beda, pending→txn lain (rebind), serta
account case beda dan provider_ref case beda (perbandingan
immutable trigger memakai collation ci sehingga perubahan
case tidak terdeteksi). Field bebas `reason` berubah memang
lolos sesuai desain dan bukan temuan.

Guard aplikasi deV2 `bayarQR/callback_alloc.php` (baris
938–980 terbaca): hanya mengikat bila lama NULL/kosong
(`UPDATE … AND (authoritative_txn_id IS NULL OR
authoritative_txn_id='')`), lama berbeda = conflict karantina
tanpa retarget, cek lintas order + indeks unik sebagai
penegak atomik. Jadi aplikasi yang ada tidak me-rebind, tetapi
penulis SQL lain/operator bisa; klaim immutable linkage di
level DB **belum terbukti** dan tidak boleh dinyatakan PASS.

Usulan perbaikan terpisah (tidak diterapkan diam-diam di paket
ini karena mengubah seksi trigger kedua billing dan butuh
review+rehearsal sendiri): tambahkan ke `trg_a58_cb_upd`
kedua billing klausa
`OR (OLD.authoritative_txn_id IS NOT NULL AND BINARY OLD.authoritative_txn_id <> BINARY '' AND NOT (BINARY NEW.authoritative_txn_id <=> BINARY OLD.authoritative_txn_id))`
— ikat awal NULL/kosong tetap sah, perubahan byte apa pun
sesudah terikat (termasuk spasi akhir/case/ke NULL) ditolak —
dan pertimbangkan perbandingan `BINARY` untuk
account/provider/provider_ref/merchant_account. Sesudah patch
staging, uji negatif yang sama wajib ditolak semua sebelum
hash DDL berikutnya direview.

## 6) Matriks PASS / FAIL / BLOCKED

| Butir | Status | Bukti |
|---|---|---|
| SQL verifikasi v2New publish-able read-only | **PASS** | §1, 30 result set deV2 errno 0, hash `e0190a89…` |
| Assert fail-fast seed sebelum trigger (deny meta/count/digest/generation/history) | **PASS** bayangan staging; rehearsal klon 10.5.28 **NOT RUN** | §2, 9/9 + 13 penolakan errno 4025 |
| DDL revisi diff minimum, seksi lain byte-identik audit68 | **PASS** | generator + diff, hash `21638ab3…` |
| Mapping BANGKA satu merchant satu alias, legacy utuh | **PASS** rencana+staging; eksekusi produksi **BLOCKED** jendela | §3, harness mapping, probe produksi |
| Semantik trailing/case/non-ASCII bin + ai_ci | **PASS** terbukti; kontrak kanonik antar-billing **BLOCKED** keputusan | §4 tabel temporer + resolve |
| Trigger callback membekukan authoritative_txn_id | **FAIL** level DB; guard aplikasi **PASS** terbaca | §5, 7 update lolos dalam rollback |
| Produksi tidak dimutasi, 918/919/920 lestari | **PASS** | probe read-only + harness awal/akhir |
| Eksekusi DDL/mapping/sync deny produksi | **BLOCKED** — review hash baru, rehearsal, jendela, backup/restore, quiescence | bukan RELEASE APPROVED |

**Kesimpulan:** blocker review `7747962626` untuk v2New
tertutup di sisi berkas — SQL verifikasi terpublish-able dan
seed-gate fail-fast sebelum trigger dengan bukti penolakan —
dan ambiguitas BANGKA tertutup klarifikasi owner dengan
mapping satu merchant/satu alias tanpa menyentuh baris legacy.
Yang tersisa sebelum eksekusi: review independen atas hash
baru, rehearsal klon 10.5.28, keputusan kontrak kanonik
`authoritative_txn_id` antar-billing, patch trigger immutable
(atau terima tertulis residualnya), lalu jendela dengan
backup/restore + quiescence + sync deny otoritatif. HOLD
tetap, bukan RELEASE APPROVED. Mohon re-audit atas
`audit70-sql/` dan temuan §5.
