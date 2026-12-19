# Audit59 — P0 callback Midtrans otoritatif (Status API) + temporal `receipt_ref` teks dimatikan + D36 ID merchant otoritatif/fence peran DB + Docker overlap/egress/sink + regresi kanonis (staging saja)

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Staging saja: deV2 (stbjkt, container `deV2` :4600) dan warganet
staging (laptopgrt2, container `warganet-staging` :3110).
Produksi tidak disentuh pekerjaan audit59: tidak diakses, tidak
di-patch, tidak di-replay, tanpa kirim live, tanpa secret di
bundle ini. Persetujuan pekerjaan staging ini **bukan** izin
merge, pilot, capture, atau deploy produksi; tidak ada temuan
dinyatakan CLOSED. Log 918/919/920 kedua billing dilestarikan
`logged`, `amount=NULL`, `applied_at=NULL` di awal dan akhir.
Antrean akhir warganet effect 0/alert 38, deV2 effect 0/alert 42.
B14/CAPTURE_TO_ROOM_READY tetap false. **Containment B produksi
belum dieksekusi**; rencana tertulis audit58 tetap menunggu
otorisasi owner terpisah. Rincian: `audit59-p0.md`,
`audit59-d36-fence.md`, `audit59-docker-regresi.md`; berkas final
di `files/` (sumber staging kedua billing + harness/migrasi/
patch). Acuan: audit PR #8 `7717923114` + koreksi scope owner
`7717963009` — kanal aktif hanya **Midtrans + QRIS**; Tripay
deferred (D30 ditolak per koreksi scope owner), berkas Tripay
tidak diubah.

## 1) P0 callback Midtrans otoritatif + temporal

**Masalah yang ditutup:** signature Midtrans hanya
mengautentikasi `order_id + status_code + gross_amount`.
`transaction_status`, `fraud_status`, `currency`,
`payment_type`, `merchant_id`, dan
`settlement_time`/`transaction_time` (`paid_at`) tidak bertanda
tangan, sehingga tamper field tak bertanda tangan tidak boleh
lagi membuka settlement, nominal alternatif, atau bypass klaim.
Perbaikan kedua billing:

1. **Kelas status terikat `status_code` bertanda tangan:**
   settlement/capture-accept/challenge wajib `200`, pending
   `201`, expire/cancel/deny/capture-deny `202`. Klaim
   settlement dari payload pending yang statusnya diubah ditolak
   (deV2 HTTP 403; warganet handler berhenti) walau signature
   tiga field tetap valid.
2. **`paid_at` payload diabaikan total untuk Midtrans:** tidak
   dibaca handler, tidak melewati klaim spent lintas kanal,
   tidak menjadi exact-check. Bypass klaim nominal sama milik
   target lain hanya boleh memakai `paid_at` Status API
   otoritatif yang terbukti sesudah klaim lama dibuat; tanpa itu
   karantina berapa pun umur klaim.
3. **Verifikasi otoritatif Status API server terautentikasi**
   (`*_cb_midtrans_authoritative()` di `callback_alloc.php`
   kedua billing): `GET {basis}/v2/{order_id}/status`, Basic
   auth server key, timeout 3/8 detik, tanpa redirect. Basis
   dari env `PAYLIST_MIDTRANS_STATUS_API_BASE` (https, atau
   http loopback saja untuk mock staging; http non-loopback
   ditolak), kunci opsional env
   `PAYLIST_MIDTRANS_STATUS_API_KEY` (sandbox; tanpa env ini
   dipakai server key merchant yang memverifikasi signature).
   Respons wajib HTTP 200, `order_id` persis, `status_code`
   `200`, `gross_amount` persis callback, `currency` IDR,
   `merchant_id` bila dinyatakan sama akun binding,
   `transaction_status` settlement atau capture+fraud-accept,
   status/payment_type/merchant callback tidak beda dari
   otoritatif, dan `signature_key` respons valid. `paid_at`
   otoritatif dari `settlement_time`/`transaction_time`
   respons itu (Asia/Jakarta).
4. **Capture wajib otoritatif** (`fraud_status` tak bertanda
   tangan): tanpa sumber terkonfigurasi atau respons
   mismatch/tidak tersedia = karantina durable, nol kredit.
   Settlement dengan sumber terkonfigurasi wajib cocok;
   mismatch/gagal ambil = karantina. Settlement **tanpa**
   sumber terkonfigurasi dan tanpa tabrakan klaim masih settle
   bertumpu inti bertanda tangan + binding checkout persis,
   `paid_at` tidak dipakai — residual tercatat, bukan bukti
   otoritatif. **Env Status API staging saat ini UNSET**
   (probe awal dan akhir kedua billing), jadi capture dan
   bypass klaim lintas kanal saat ini fail-closed karantina di
   staging. Bukti mock loopback bukan bukti API
   sandbox/produksi Midtrans.
5. **Fee/kanal persis saat checkout:** nominal Midtrans wajib
   persis `amount_expected` binding checkout; alternatif
   gross-up `ceil(expected/0,993)` menurut `payment_type` tak
   bertanda tangan dihapus untuk Midtrans. Aritmetika jalur
   non-Midtrans lama dipertahankan apa adanya karena Tripay
   deferred dan tidak disentuh. Kanal Snap belum dibatasi
   `enabled_payments` (keputusan owner belum ada);
   `payment_type` hanya dicocokkan ke otoritatif bila sumber
   terkonfigurasi, tidak pernah membuka nominal alternatif.
6. **Namespace akun/referensi:** binding berkunci (account,
   provider, hash referensi); binding provider lain atas
   referensi sama tidak mengotorisasi Midtrans, checkout-bind
   akun merchant beda atas referensi sama = conflict, akun
   binding wajib sama akun kunci signature, konfigurasi kosong
   = karantina.

**Temporal:** pengecualian audit58 (notif_time hilang tetapi
`receipt_ref` log sama dengan referensi binding checkout →
settle) **dimatikan fail-closed** kedua billing:
`receipt_ref` lahir dari teks notifikasi perangkat yang tidak
tepercaya, jadi menyebut order_id binding yang benar di teks
tidak membuktikan uang provider itu yang bergerak. Tanpa
verifikasi provider otoritatif yang mengikat event QRIS ke
invoice itu, notif_time tak terbukti = karantina operator;
lepas hanya force-match/manual-release berbukti independen.
Konsekuensi jujur: beban operator naik — mayoritas log QRIS
staging tidak punya `notif_time` (deV2 1628/1781 kosong,
warganet 2994/3105 kosong, sama awal dan akhir probe).
Provenance yang dipertahankan: `notif_time` naif = Asia/Jakarta,
ISO ber-offset/`Z` dikonversi dari offsetnya; kosong/invalid/
masa depan terhadap `received_at` = tak tepercaya;
`received_at` tidak pernah menjadi waktu event.

**SLA antrean karantina sintetis** (12 log temporal karantina
per billing, rematch → baris `logged` + alasan terlihat query
antrean, visibilitas dibuktikan proses/koneksi baru 12/12 kedua
billing): deV2 p50 162,7 ms, maks 659,2 ms; warganet p50
48,5 ms, maks 72,4 ms. Ini latensi sintetis staging lokal,
**bukan** SLA operator produksi; SLA tinjauan operator usulan
audit58 belum disetujui owner dan tidak diukur di sini. Manual
release exact-once teruji kedua billing (force-match berbukti
settle tepat sekali, pengulangan tanpa kredit kedua).

Harness (fixture sintetis namespace per-run, mock Status API
loopback berkunci sandbox fixture, handler asli, WA stub mati,
tanpa kirim live): **deV2 26 PASS / 0 FAIL, warganet 25 PASS /
0 FAIL**. Mencakup tamper status 201 ditolak, currency
otoritatif USD karantina, status otoritatif pending karantina,
`paid_at` callback diubah tetapi otoritatif sebelum klaim
karantina dan sesudah klaim settle tepat sekali, fraud-accept
diklaim vs otoritatif challenge karantina, capture tanpa
sumber otoritatif karantina, settlement tanpa sumber tanpa
tabrakan settle inti bertanda tangan (residual), payment_type
beda otoritatif karantina, gross-up karantina lalu persis
settle, namespace provider/akun, receipt_ref teks tetap
karantina. Run gagal awal dicatat jujur di `audit59-p0.md`
(kontaminasi namespace fixture dan assertion string; bukan
assertion keamanan dilonggarkan). Fixture non-append-only
bersih sisa 0; residue append-only tercatat:
`callback_allocations` deV2 1→31 dan warganet 1→27, ledger
generasi deV2 221→289, warganet 583→631 selama seluruh run
harness audit59 — polusi antrean staging, bukan bukti produksi.
Insiden merge paralel pekerja A/B pada `qris_match.php` deV2
dan `kode_unik_alloc.php` warganet terdeteksi lewat hash,
digabung tanpa kehilangan perubahan, hash akhir terverifikasi
(`79fcfe65…` dan `811b05be…`); rincian di bukti.

## 2) D36 ID merchant otoritatif + fence peran DB

**D36:** identitas kini `merchant_id` opaque yang dibuat
eksplisit (`*_d36_create_merchant`) dan dibawa invoice lewat
snapshot by-id (ID tak terdaftar ditolak fail-closed, snapshot
pertama-menang immutable). Nama/display/alias hanya label di
tabel `paylist_merchant_alias`; `name_hash` registry bukan
lagi kunci identitas. Resolve nama tidak lagi membuat ID:
hanya mengembalikan ID bila nama alias terbuka milik tepat satu
merchant dan tidak pernah dipakai merchant lain; nama tak
dikenal, alias tertutup, dan nama ambigu historis (reuse)
semuanya `null` fail-closed. Rename satu transaksi menutup
alias lama dan membuka alias baru untuk `merchant_id` sama,
menolak nama yang pernah dipakai merchant lain; reuse nama
lama hanya lewat create eksplisit (ID baru berbeda) + snapshot
by-id, resolve nama reuse tetap ambigu fail-closed.

**Versi konfigurasi dan deadline:** `config_version` monoton
+ `effective_from_utc`; deadline baris = `expired_at` +
retention_days versi yang efektif saat transisi EXPIRED
kanonis, disnapshot bersama versi dan deadline UTC dalam
UPDATE yang sama, trigger menolak perubahan sesudahnya.
Perubahan konfigurasi sesudah expiry tidak memendekkan,
memanjangkan, atau menghidupkan retired; berlaku untuk baris
yang expire sesudahnya. Ini menggantikan semantik audit58 yang
membaca config terkini — persetujuan owner eksplisit wajib
sebelum port. EXPIRED berkode tanpa deadline snapshot
fail-closed held (akhir: warganet 5 berkode, 4 berdeadline;
deV2 6 berkode, 4 berdeadline). Deny-list disegarkan lewat
jalur sync resmi isi-sama (digest tidak berubah, generation/
epoch maju monoton), lalu alokasi lahir konkuren dengan
`set_retention` merchant sama berhasil kedua billing, config
naik tepat satu versi.

Harness D36: **warganet 39 PASS / 0 FAIL, deV2 39 PASS / 0
FAIL** (create opaque, duplikat ditolak, resolve tak dikenal
tanpa auto-create, snapshot by-id, rename, tagihan baru
sesudah rename, reuse nama lama, alias, konkuren
rename/resolve, config version/deadline, deny-list segar +
config-vs-allocate-lahir). Batasan jujur: caller pembuat
invoice belum membawa `merchant_id` otoritatif (`nama_mitra`/
`router` masih label); alokator mensnapshot lewat resolve
alias terpenjaga, caller yang tahu merchant wajib snapshot
by-id sebelum alokasi.

**Fence:** inventaris penulis moneter pola eksplisit audit59:
**warganet 57 berkas, hanya 5 menyetel writer version; deV2
43 berkas, hanya 3** — sisanya manual finance, checkout, cron,
cust/task, mitra/topup, dsb. belum generasi 2. Karena itu
**aktivasi fence steady-state min=2 NOT RUN** (tetap min=1,
epoch warganet 3, deV2 2) dan tidak dilakukan tanpa
persetujuan owner; kredensial runtime staging masih
`ALL PRIVILEGES` pada DB staging-nya, pemisahan peran
steady-state belum terpasang. Uji peran di fixture terisolasi
(DB/role/user khusus dibuat lalu dibuang, fence fixture
min=2): **18 PASS / 0 FAIL kedua billing** — peran migrasi
DDL jalan; runtime tanpa writer version ditolak
`FENCED-ROLLBACK`, dengan versi 2 tiga jalur terotorisasi
jalan, runtime tidak bisa menurunkan fence/DDL/drop trigger;
peran lama SELECT-saja ditolak privilege INSERT/UPDATE PAID
**termasuk sesudah menyetel writer version 2**, jadi batasnya
privilege DB, bukan session version. Batasan: kode lama diuji
pada predikat SQL + privilege perannya di fixture, bukan
berkas apply lama utuh; trigger fixture salinan pola untuk
tiga tabel, bukan seluruh trigger steady-state.

**158 klaim: FAIL dipertahankan, tanpa akses backup.** Purge
orphan audit56 menghapus 109 klaim warganet + 49 deV2 tanpa
digest per baris/namespace/daftar amount-log_id sebelum
penghapusan; provenance per baris bahwa ke-158 klaim itu
fixture FAIL dan tidak terpulihkan dari bukti tersisa.
Pekerja audit59 tidak mengakses backup apa pun. Menunggu
keputusan owner: (a) otorisasi investigasi backup read-only
dengan sumber+jendela yang disebut owner, (b) terima FAIL
provenance tertulis sebagai residual, atau (c) rekonstruksi
dari bukti independen yang owner tunjuk.

## 3) Docker staging network + regresi kanonis

**Overlap rute/VPN terukur read-only:** subnet desain
172.30.0.0/24 **0 dari 16** subnet non-default terukur overlap
(rute host, ZeroTier, Docker 172.17/172.18/172.20/172.22,
ingress, loopback; laptopgrt2 juga nonoverlap).
`ip route get 172.30.0.1/.4/.5/.250` saat ini via default —
belum ada rute penangkap 172.30. Tidak ada `172.30.` di
compose maupun `/etc/docker`; `daemon.json` tanpa
`live-restore` dan tanpa `default-address-pools`, jadi desain
wajib subnet eksplisit. Ini bukan bukti runtime isolasi:
network belum dibuat, migrasi dan restart daemon NOT RUN.

**Egress dan sink:** dari deV2 **egress negatif 11/11
tertutup** (internet, produksi v2New/iqra/rt12/shnetNew,
gateway, LAN, ZeroTier, subnet desain) dan **positif 7/7
OPEN** (sink tcp 80/443/465/587/53, db-iso :3306, gateway
:3307). Identitas sink via DNS terbukti sumber (log sink
`dari=172.20.0.4`). **FAIL jujur: identitas HTTP sink live
tidak terbukti** — GET dari host membalas kosong, dari deV2
`http=000 bytes=0`; sink live hanya membuktikan TCP OPEN +
log sumber/DNS, bukan HTTP 200 terverifikasi, dan tidak ada
endpoint HTTP identitas. **Simulasi identitas terisolasi PASS
8/0** (token benar 200 JSON + nonce + MAC cocok; token salah/
absen 403, path salah 404) membuktikan desain endpoint usulan
audit58, bukan sink live. Prearm deny terukur read-only
(check OK, timer rekonsiliasi aktif, fixture urutan aturan
5/5); eksekusi prearm/restart sungguhan NOT RUN. Rollback
simulasi semua permutasi: rollback naif ke network dinamis
lama menempatkan produksi di IP egress .4 pada **576/720
(80%)** urutan; rollback aman tertulis (pin statis semua
endpoint + aturan egress lama dipertahankan + admisi
identitas) **0 tabrakan**; desain 172.30 statis **0/5040**.
Eksekusi migrasi/rollback NOT RUN.

**Regresi kanonis satu suite beku** (63 berkas, manifest
tercatat, assertion tidak diubah, kandidat final terpin,
per-row nonfixture identik, antrean akhir utuh, smoke root
302, notify GET 405, flush langsung `FENCE-REFUSED`):

| Billing | Rincian | Hasil persis |
|---|---|---|
| warganet | d20 179, cross 97, x4c 132, mt 82, manual-a41 62, manual-a42 43, containment 44 | **639 PASS / 0 FAIL** |
| deV2 | d20 170, x4c 108, mt 100, manual-a41 70, manual-a42 11, containment 44 | **503 PASS / 0 FAIL** |

Run antara diklasifikasi jujur di bukti: warganet paralel
639/0 digantikan run final sesudah pekerja A/B selesai; deV2
pin-basi abort `SHA-TIDAK-COCOK` (bukan FAIL assertion, tidak
dihitung final) dan run terputus restart VM digantikan run
final detached di atas.

**D34/D35/D17/notify:** D34 unit **tests=43 skipped=0
failures=0 errors=0** (hash source sama audit53/58), tetapi
**uji perangkat/UI NOT RUN** (APK uji tidak dipasang tanpa
izin). D35 negatif **3/3 PASS kedua billing** (antrean utuh
persis, tanpa kirim). **D17 response-loss NOT RUN / terbuka.**
**Notify terautentikasi E2E NOT RUN / terbuka** — negatif
terukur GET 405, POST `{}` tanpa secret 401, root 302; login
HTTP kredensial uji + notify ber-secret tidak dijalankan
karena tidak ada kredensial/secret uji tersedia dan secret
tidak boleh ditebak.

## NOT RUN / residual

- Konfigurasi Status API Midtrans sandbox/produksi (env
  staging UNSET), aktivasi fence steady-state min=2 +
  pemisahan peran DB kredensial nyata, investigasi backup 158
  klaim, migrasi network 172.30.0.0/24, restart daemon desain
  baru, eksekusi prearm, endpoint identitas sink live, D34
  perangkat/UI, D17, notify/login terautentikasi E2E,
  containment B produksi, port produksi: **NOT RUN**. D19
  owner. B14/CAPTURE false.
- FAIL yang dipertahankan: identitas HTTP sink live
  (`http=000`), rollback naif 576/720, provenance 158 klaim,
  run antara regresi pin-basi/terputus.
- Beban operator karantina QRIS tanpa `notif_time` naik karena
  pengecualian `receipt_ref` teks dimatikan; SLA operator
  belum disetujui/diukur produksi. Residue fixture append-only
  staging menunggu kebijakan retensi/pembersihan owner. First
  delivery tertunda tetap residual di luar containment B.
- Merge/pilot/capture/deploy produksi/replay/kirim live:
  tidak diotorisasi, tidak dilakukan. Produksi tidak disentuh.

## Residual keputusan owner (diminta)

1. **Status API Midtrans:** konfigurasi basis + kunci yang
   cocok akun merchant + egress ke Midtrans (sandbox dulu),
   atau terima tertulis settlement tanpa sumber otoritatif
   hanya bertumpu inti bertanda tangan + binding persis dan
   capture/bypass lintas kanal karantina.
2. **Containment B per billing** (v2New + warganet, boleh beda
   keputusan) + jendela eksekusi + SLA karantina, mitigasi
   first delivery, jadwal port P0 penuh, atau risiko diterima
   tertulis tanpa containment. Belum dieksekusi.
3. **D36:** persetujuan semantik deadline snapshot audit59 +
   port produksi (alias, create/snapshot by-id, config
   version/deadline, trigger) + caller pembuat invoice
   membawa `merchant_id` otoritatif; snapshot operator untuk
   EXPIRED berkode tanpa deadline (warganet 1, deV2 2).
4. **Fence min=2 + peran DB:** tutup inventaris penulis
   57/43 (generasi 2 atau pengecualian tertulis), pasang peran
   migrasi/runtime/lama pada kredensial staging steady-state,
   uji manual/checkout/cron pada min=2, lalu keputusan
   aktivasi per billing.
5. **158 klaim:** otorisasi investigasi backup read-only
   (sumber + jendela disebut owner), terima FAIL tertulis,
   atau rekonstruksi bukti independen.
6. **Docker:** otorisasi migrasi network staging
   172.30.0.0/24 + admisi identitas + uji restart terpisah;
   pemasangan endpoint identitas sink live.
7. **D34/D17/notify:** izin pasang APK uji perangkat/UI;
   keputusan D17; kredensial uji untuk notify/login E2E.
8. Kanal Snap dibatasi `enabled_payments` atau tidak; beban
   operator karantina QRIS sebelum port; GO/NO-GO.

## Permintaan re-audit

Mohon **re-audit independen terarah** atas bundle ini: P0
callback Midtrans otoritatif Status API + tamper field tak
bertanda tangan ditolak + `paid_at` payload diabaikan +
capture wajib otoritatif + env staging UNSET fail-closed +
gross-up dihapus (harness deV2 26/0, warganet 25/0), temporal
`receipt_ref` teks dimatikan + SLA karantina sintetis;
D36 ID merchant otoritatif/alias/rename/reuse + config
version/deadline snapshot (39/0 kedua billing), fence fixture
peran DB 18/0 kedua billing + inventaris penulis warganet 57/
deV2 43 + aktivasi min=2 NOT RUN, 158 klaim FAIL tanpa akses
backup; Docker overlap 172.30 0/16, egress negatif 11/11
positif 7/7, identitas HTTP sink live FAIL `http=000` +
simulasi 8/0, rollback naif 576/720 vs aman 0, regresi
kanonis warganet 639/0 deV2 503/0, D34 unit 43/0 perangkat
NOT RUN, D35 3/3 kedua billing, D17 + notify E2E NOT RUN;
containment B belum dieksekusi menunggu owner, produksi tidak
disentuh, 918/919/920 lestari. Status tetap **PARTIAL /
RELEASE HOLD** sampai re-audit dan keputusan owner di atas;
bundle ini **bukan** izin merge, pilot, capture, atau deploy
produksi.
