# Audit70 Jalur 2 — Bootstrap deny + merchant mapping warganet: mekanisme PASS di staging laptopgrt2 (harness klon 62/0, refresh staging asli gen25→26 FRESH), aplikasi produksi tetap BLOCKED gerbang jendela

**Tanggal:** 16 Desember 2026, ±03:19–03:28 WIB. **Status: PASS
mekanisme staging; port alokasi produksi tetap BLOCKED** sampai
bootstrap + seed merchant dieksekusi di jendela migrasi/port yang
sudah disetujui bersyarat, sesudah DDL. Acuan: review independen
`review-7747962626.txt` (audit69: deny meta warganet kosong tidak
bisa bootstrap, merchant registry kosong, 47 UNPAID bernama
terblokir, sumber otoritatif deny warganet = eligible v2New kelas
mod 059–199) dan `audit69.md` + `audit69-wg-compat.md` §4 +
`audit69-v2new-mapping-deny.md` §2/§4. **Produksi tidak dimutasi**
kedua billing (hanya `SELECT` sesi `TRANSACTION READ ONLY`), tanpa
kirim live/charge/replay, log **918/919/920 lestari** `logged`,
`amount=NULL`, `applied_at=NULL` di produksi warganet, produksi
v2New, dan staging warganet awal–akhir. Containment B hardcode
**ON** (staging `paylist_match.php` `if (true)` audit68; produksi
containment audit62 tetap), checkout Midtrans **OFF**
(`PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0`, env production), fence
`min_writer_version=1`, alert staging `enabled=0` (D35 tetap mati),
B14/CAPTURE false, Tripay deferred.

Artefak (`audit70-wg-work/`, SHA-256): `deny_bootstrap_wg.php`
`121d6729…` (prototipe validasi + bootstrap + status operator,
**belum** bagian freeze kandidat — port ke kode aplikasi butuh
review terpisah), `harness-a70.php` `936d188c…`,
`refresh-staging-a70.php` `420d941b…`; log di
`audit70-wg-work/logs/`. Snapshot berisi total eksak mode 600 dan
**dihapus** dari VM, stbjkt, container v2New, laptopgrt2, dan
container staging sesudah uji; laporan ini hanya count/mod/digest.

## 1) Sumber otoritatif + label merchant produksi (read-only)

**Deny warganet** = total eligible kelas lawan dari **v2New
produksi** (stbjkt, container `v2New`, DB `v2`, 03:21 WIB):
eligible = kandidat matcher `UNPAID/PENDING/EXPIRED` berkode
(perluasan audit54/55; definisi lama deny-sync 10 Des hanya UNPAID
— hari ini tidak ada beda hasil karena PENDING/EXPIRED berkode 0),
total = `ceil(base)+ceil(ceil(base)×0,007)+kode_unik`, base =
`total_tagihan` bila >0 selain itu fallback komponen. Hasil:
eligible 8 (6 mod ≥200 kelas sendiri, **1 mod 100 kelas
059–199**, 1 mod 9), jadi snapshot deny warganet **count=1,
mod=100, digest `ad5736686512…`, epoch 1797366073** (unix snapshot
sumber). Isi set sama persis dengan deny staging yang tersimpan
sejak snapshot manual 10 Des; yang basi hanya kesegarannya.

**Merchant warganet** = label `payment.nama_mitra` produksi
(laptopgrt, container `warganet`, DB `warganet`, 03:20 WIB),
terverifikasi terhadap tabel konfigurasi `mitra`: tepat **3 label
bernama, byte-exact sama** di kedua tabel — `Ridwan` (UNPAID 40),
`Ilham suherman` (UNPAID 1), `Izzudin` (UNPAID 6); total **47
UNPAID bernama** persis temuan audit69. (Angka "4 nama distinct"
audit69-wg-compat menghitung string kosong sebagai nilai keempat;
label bernama sebenarnya 3.) NULL 35 + kosong 14 = **49 UNPAID
tanpa label**. Registry/deny produksi belum ada (menunggu DDL
audit68). `pelanggan.router` = `WARGANET` 58 + `Netter` 4 — bukan
kunci merchant warganet, tidak dipakai mapping ini.

## 2) Rancangan bootstrap deny (tanpa fabrikasi kosong/fixture)

Masalah audit69: seed DDL meninggalkan `paylist_legacy_deny_meta`
**0 baris** dan `warganet_legacy_deny_sync()` menolak meta hilang,
jadi deny tidak pernah terinisialisasi; mengisi meta kosong segar
dengan `NOW()` adalah fabrikasi (review audit69 melarangnya).

Rancangan prototipe `a70_deny_bootstrap()`:

1. **Ekspor sumber** read-only satu snapshot transaksi dari v2New
   produksi: `{source_billing:'v2new-prod', epoch, count, digest,
   totals[]}`, berkas mode 600, tidak diterbitkan.
2. **Validasi sebelum tulis** (`a70_validate_snapshot`):
   source_billing persis, epoch ≥1, tidak masa depan (>now+300
   ditolak), umur epoch ≤24 jam, total int >0 unik, **mod
   059–199** semua, count + digest kanonik sha256 cocok. Gagal =
   tidak menulis apa pun.
3. **Bootstrap satu transaksi** di bawah GET_LOCK alokator yang
   sama (`paylist_kode_unik_warganet`): meta (id=1, version=1,
   generation=1, source_epoch=epoch snapshot, synced_at=NOW() DB)
   + total + baris log generasi 1 lahir **bersama**. Tidak ada
   jendela meta-segar-kosong: sebelum commit pembaca fail-closed
   (meta hilang), sesudah commit isi = snapshot tervalidasi
   persis. Meta sudah ada → ditolak (pakai sync CAS); total/log
   tidak kosong tanpa meta → ditolak (keadaan tidak konsisten).
4. **Snapshot kosong** (count=0) hanya sah bila ekspor otoritatif
   membuktikan eligible kelas lawan nol (digest sha256 string
   kosong + epoch segar + source benar). Mekanismenya teruji
   sintetis di klon2 (§3); hari ini sumber **tidak** kosong
   (count=1), jadi jalur kosong tidak dipakai.
5. **Refresh berkala** memakai sync yang sudah ada:
   `warganet_legacy_deny_sync(..., expectedGeneration, sourceEpoch)`
   — CAS generation + epoch monotonik + log append-only, satu
   transaksi; epoch lebih lama/generasi bergerak ditolak tanpa
   tulis. Jadwal usulan cron **tiap 6 jam** (jauh di dalam TTL
   24 jam): ekspor v2New → validasi → sync; sumber tidak tersedia
   = tidak sync = menua → fail-closed, **dilarang bump
   `synced_at`** tanpa set tervalidasi segar.
6. **Status operator** CLI read-only (`a70_deny_status`): satu
   baris state/age/generation/count/source/digest12, exit
   0 FRESH, 1 WARN (>12 jam), 2 STALE/INVALID (meta hilang).
   Cron mencatat baris + exit code; tidak mengaktifkan alert WA
   (D35). Pemasangan cron/status ke host adalah langkah jendela
   port, belum terpasang.

Urutan jendela produksi yang diusulkan: DDL → ekspor resiprokal
segar → validasi → bootstrap deny (gen1) → create merchant 3 label
(§4) → verifikasi digest/count dua kali baca + status FRESH →
baru kode kandidat mengalokasi. Mengalokasi sebelum bootstrap =
fail-closed terbukti, bukan celah.

## 3) Bukti uji staging laptopgrt2 — harness klon 62 PASS / 0 FAIL

Klon terisolasi `a70wg_clone`/`a70wg_clone2` di MariaDB host
laptopgrt2: struktur `CREATE TABLE LIKE` 96 tabel staging (tanpa
trigger — lapisan trigger sudah rehearsal audit68, tidak diulang),
seed minimum persis DDL (fence min=1, alert mati, retention
`__default__` 30/v1, registry hanya `__default__`, **deny
meta/total/log kosong**). PHP container staging 8.4.28; prototipe
tanpa sintaks >7.4. Klon + grant dibersihkan sesudah uji.
Dua kegagalan run awal dicatat apa adanya: user staging tidak bisa
`CREATE DATABASE` (klon dibuat root host), bug `bind_param`
prototipe (7 tipe/6 placeholder) dan rentang pencarian fixture —
keduanya diperbaiki, run final bersih 62/0.

Deny: alokasi sebelum bootstrap `null` fail-closed; sync lama
tanpa meta gagal (blocker audit69 tereproduksi); status meta
hilang INVALID exit2; 7 validasi negatif (digest salah, mod 200,
count salah, epoch basi >24 jam, epoch masa depan, sumber
fixture, duplikat) semua ditolak dan bootstrap invalid tanpa
tulis; **bootstrap snapshot otoritatif gen1/ver1**, pembaca
menerima set persis, status FRESH exit0; bootstrap ulang ditolak
tanpa tulis; alokator **melewati total deny nyata** (kandidat
kode2 = total deny mod100 dilewati → kode3 mod101); refresh
expected-generation salah dan epoch lebih lama ditolak tanpa
tulis; **refresh CAS atomik gen1→2** + baris log cocok; status
WARN age 50000 exit1; **stale age 90000 exit2 + alokasi `null`
fail-closed**; **rollover >24 jam**: snapshot segar epoch kini →
sync gen2→3 → FRESH → alokasi lahir lagi; bootstrap kosong
tervalidasi di klon2 gen1 count0 terbaca `[]`, kosong digest
salah ditolak (mekanisme sintetis, bukan klaim sumber kosong).

Merchant: resolve 3 label sebelum create `null` semua dan alokasi
bernama `null` (47 terblokir tereproduksi dalam skala fixture);
**create merchant per label** `Ridwan`/`Ilham suherman`/`Izzudin`
provenance `owner-mapping-audit70`, `merchant_id` opaque
dibangkitkan di tempat (bukan disalin dari mana pun), resolve
cocok, alias terbuka tepat 1 per label; create duplikat label
aktif ditolak; alias label ke merchant lain ditolak; retensi
merchant baru fallback `__default__` 30 hari; alokasi ketiga label
lahir dengan snapshot merchant benar; label tak dikenal `null`
tanpa fallback dan snapshot tetap NULL.

**Refresh staging asli** (bukan klon): deny `warganet_staging`
sebelum WARN age_s=73384 gen25 source `audit59-fixture` →
snapshot otoritatif tervalidasi → sync CAS **gen25→26**, source
`v2new-prod-audit70`, epoch 1797084753→1797366073, digest/count
tidak berubah (`ad5736686512…`/1) → status **FRESH exit0**,
pembaca menerima set. (Skrip refresh sempat fatal di baris exit
karena variabel `$r` tertimpa hasil query log sesudah sync sukses;
keadaan akhir diverifikasi skrip read-only terpisah: FRESH age
14 dtk, 918/919/920 lestari, fence=1, alert=0, registry staging
tetap 54 baris — merchant fixture klon tidak masuk staging asli.)

## 4) Kebijakan mapping merchant + NULL/default eksplisit

Rencana jendela (dieksekusi hanya sesudah DDL, di produksi):
**satu merchant per label nyata** `Ridwan`, `Ilham suherman`,
`Izzudin` lewat `paylist_d36_create_merchant($db, label,
'owner-mapping-audit70')`; `merchant_id` dibangkitkan saat itu di
produksi, satu alias terbuka persis labelnya, tanpa alias
tambahan, tanpa fallback lintas tenant. Label baru di masa depan
wajib create eksplisit dulu; invoice berlabel tak terdaftar
fail-closed + terlihat operator (alokasi `null`), tidak pernah
ditebak ke merchant lain atau `__default__`.

**NULL/kosong → `__default__` eksplisit, dengan syarat
konfirmasi owner:** kode resolve memetakan NULL/`''`/spasi-saja ke
`__default__` (terbukti harness; alokasi NULL lahir snapshot
`__default__`). Kebijakan yang diusulkan: 49 UNPAID NULL/kosong
adalah invoice tanpa atribusi mitra = tenant default warganet
sendiri, sehingga `__default__` sah untuk mereka — **tetapi**
sesuai review audit69, ini hanya boleh bila owner mengonfirmasi
NULL memang tenant default yang terotorisasi, bukan data mitra
yang labelnya hilang. Tanpa konfirmasi itu, alternatifnya
memblokir alokasi NULL/kosong sebelum port. Varian huruf kecil
`ridwan` resolve `null` (alias hash case-sensitive, fail-closed);
spasi ekor `Ridwan ` ter-trim ke merchant sama — dicatat sebagai
perilaku, label produksi saat ini bersih tanpa varian.

## 5) Matriks PASS / FAIL / BLOCKED

| Butir | Status | Bukti |
|---|---|---|
| Bootstrap deny dari meta kosong, sumber otoritatif tervalidasi, tanpa fabrikasi kosong/impor fixture | **PASS** staging klon | §2–§3, gen1 digest persis snapshot v2New produksi |
| Snapshot awal + refresh CAS atomik sebelum kedaluwarsa | **PASS** klon + staging asli | CAS gen1→2 klon; staging asli WARN gen25→FRESH gen26 |
| Stale >24 jam fail-closed + rollover fixture | **PASS** klon | age 90000 alokasi null; rollover gen3 FRESH alokasi lahir |
| Status operator FRESH/WARN/STALE/INVALID + exit code | **PASS** prototipe; **FAIL** belum terpasang host/cron/web | §2 butir 6; pemasangan = langkah jendela |
| Merchant mapping per label terverifikasi konfigurasi produksi | **PASS** rencana + klon | 3 label `mitra`=`payment` byte-exact, 47 UNPAID; create di klon per label |
| Kebijakan NULL/default eksplisit | **PASS** perilaku; **BLOCKED** konfirmasi owner NULL=tenant default | §4 |
| Label tak dikenal fail-closed tanpa fallback | **PASS** klon | alokasi null, snapshot NULL |
| Aplikasi produksi (bootstrap, create 3 merchant, cron 6 jam, status terpasang) | **BLOCKED** gerbang DDL/jendela | produksi tidak dimutasi |
| Port prototipe bootstrap ke kode aplikasi/freeze | **BELUM** — butuh review terpisah | prototipe di `audit70-wg-work/`, freeze tidak diubah |

**Kesimpulan:** dua blocker port alokasi warganet audit69 kini
punya mekanisme yang teruji: bootstrap deny atomik dari snapshot
otoritatif v2New (bukan kosong fabrikasi, bukan impor fixture),
refresh CAS + stale fail-closed + rollover + status operator, dan
mapping merchant 3 label nyata + kebijakan NULL/default
eksplisit. Yang tersisa: konfirmasi owner NULL=tenant default,
review/port prototipe bootstrap ke kode kandidat, dan eksekusi di
jendela (bootstrap gen1 + create 3 merchant + cron 6 jam + status
terpasang) sesudah DDL — bukan RELEASE APPROVED. Produksi tidak
dimutasi, 918/919/920 lestari, containment ON, checkout OFF,
fence min=1, alert mati. Mohon re-audit independen atas rancangan
§2, bukti harness §3, dan kebijakan §4.
