# Audit65 Pekerja B — Persiapan port kandidat + publish (TANPA eksekusi port)

**Tanggal:** 15 Desember 2026. **Status: PERSIAPAN SAJA — port TIDAK
dijalankan, produksi/staging tidak dimutasi, tidak ada publish/posting.**
Syarat port belum terpenuhi saat dokumen ini ditulis: port kandidat
disetujui bersyarat **hanya sesudah B4 kaki APK PASS** (keputusan owner
PR #8 7728732773), urutan **Warganet dulu, lalu v2New**, checkout
Midtrans tetap **OFF**. Containment B produksi kedua billing PASS
(audit62) dan tetap berlaku; residual **first-delivery P0 tetap
terbuka** sampai port kandidat benar-benar terpasang + terverifikasi.
B14 dan CAPTURE_TO_ROOM_READY tetap false, Tripay DEFERRED di luar MVP,
D19 owner. Sumber: `audit62.md`, `audit62-containment-b-produksi.md`,
`audit62-regresi-final.md`, `audit63.md`, `audit64.md` (dibaca aslinya),
log freeze `audit62-final-c/logs/probe-{wg,dev2}.log`, log deploy
`audit62-work-a/logs/deploy-{wg,dev2}.log`, salinan lokal berkas
containment `audit62-work-b/`.

## 1) Hash kandidat staging yang akan diport (freeze audit62)

Hash awal = hash freeze akhir audit62 (probe 14:33/15:00 WIB warganet,
14:33/15:01 WIB deV2); regresi 639/0 agregat provenance campuran
(audit63) + deV2 503/0 (audit62) berjalan di atas kandidat ini.
**Wajib probe ulang satu manifest utuh sebelum port** — angka di bawah
adalah acuan beku, bukan bukti keadaan staging hari eksekusi.

Warganet staging (laptopgrt2, container `warganet-staging` :3110),
direktori `paylist/` kecuali disebut lain:

| Berkas | SHA256 kandidat |
|---|---|
| paylist_match.php | `cc9a85d3b0091fb72e82d52d0bd047e17f09da08f5d158e6c8180f6968584365` |
| paylist_apply.php | `ecd31564d8a80babdd2ede0b718141303f8232a7c8cca193b25822a10f6a913e` |
| notify.php | `5fa5302d685b61653308c65e8029afcd6d0423459e26e8d2be85e70e4c824dc7` |
| paylist_rematch.php | `875d85fb62d6dfd76ddd43a64e5909388ab838cbfe83f395608f033ba82a9a6a` |
| effect_outbox.php | `28b3b36fc98e75dff252caf3ae4bccc7d1044b5cfb7187537cb8f71b643d17eb` |
| mikrotik_requeue.php | `6f4b696ca9e5c2191a5dac4cf456b2b22965d30bed4601b0a04c7f2097e36f49` |
| mikrotik_watchdog.php | `bdee908e8ee576f80aaad24573da09306fdafb991c931b1fc956c92999e5634b` |
| cb_retry_worker.php | `f11fbe02ea7ef1eb24be7cb38eb40844cc7fe3d5411ac2d875d4d9194ee80671` |
| payment/checkout.php | `93a2b5b1aec6199aef93dc019baf3892c2dd5a3ff7cbe6ec0c0c02663b8e074b` |
| finance/manual_in.php | `0a9990b7fd945abde994c84fc37e3f55cfd4e25eec60e67de4a63c73cdac8b52` |

deV2 staging (stbjkt, container `deV2` :4600), direktori `bayarQR/`
kecuali disebut lain:

| Berkas | SHA256 kandidat |
|---|---|
| qris_match.php | `3ae764deea9c45b46a4fa45c7fb153c9406fc9ca9a1bda2d4de1de092c8fbe0d` |
| qris_apply.php | `115790f95e6512ca2ccde4f609f98276969b7575b03568a52766a23ec73809a2` |
| notify.php | `447d681a47804ce9aa8d4687c3d8bcf67c500d43d66b147d6c8ca74cab3a797a` |
| qris_rematch.php | `140aca7c279900479cf250b03836788433aac9eebd8a87992182f747748b20c3` |
| effect_outbox.php | `c20dcb0108e95f0f5fdef1de0a014621ca28b7ce1ee871870dd6971268d0d79d` |
| mikrotik_requeue.php | `7ac2d3b1270085e0216a99f23b18d2393dfa0f13fa677d2ec8ab944a47130e63` |
| mikrotik_watchdog.php | `91dd3cfc8df1f72421efbb8bc6dab9c9853c20cc83e88d574edba35c0b4aee7a` |
| cb_retry_worker.php | `5552d8b101c6b3977e15bb49fc3b38a235fd446d131582ccae456000a3b6dba4` |
| finance/in.php | `93e3966b1de4a5df377ab1463c315f44046d8f59fe5aa248b67116f86af75f2a` |

Tambahan dari log deploy audit62 pekerja A (provenance berbeda, tidak
masuk probe freeze — **celah manifest, lihat §7**): warganet
`bayar+midtrans.php`
`a8ca22164be006c7909ea1203842b958d52b9daa8b8d43c60bc08c0e7ed33219`,
`paylist/callback_alloc.php`
`8a682c778d2e4800a5e68f0c2881a59c69c90f6ed69d139374c44829d8e33808`;
deV2 `bayar.php`
`566617e7b9718e17f562e720f207e90e9a7081a759122a30f0b507012ff0acbd`,
`member/payment.php`
`1351406b0d63a3103ad5c3d73d24e29d51a2717cd1b651ad7c2849db5572cfc2`,
`bayar_old.php`
`40fb40b99ead7337249f41d3baa446a1c1d8c2f9b70737c83ecf80e8677f46af`,
`checkout.php` (legacy)
`1ba12b2838443d4ab198df515b1c79c8da5c5f093f6d04cc2cefb4fda5f0528d`,
`bayarQR/callback_alloc.php`
`606201a5c761438e416fe644514d1007350b3db76a77ff8a0ca5fa56d191687d`.
Notify versi uji B4 (`0fc64f47…` warganet, `43478f8a…` deV2) sudah
dicabut dan dipulihkan ke hash freeze di atas — jangan port versi uji.

## 2) Hash produksi saat ini (containment B audit62, acuan preflight)

Dihitung dari salinan lokal `audit62-work-b/` yang cocok dengan hash
terpotong di `audit62-containment-b-produksi.md`; **wajib verifikasi
live sebelum port**, selisih apa pun = berhenti + lapor.

- Warganet produksi (laptopgrt, container `warganet` :3100):
  `paylist/notify.php`
  `0044c922664336ad9e13b91990fb70e1fedb2e559d4d1ba0a057bac0e3eb70ad`,
  `paylist/paylist_apply.php`
  `90a9f75d595a413466f195f2482e243e33828f862769ea0013e92d960b0a623f`,
  `paylist/containment_b.php`
  `41e2f37a63822556fbe31eb0b4e932a2ad8af31fe95fb3cb1a8c7d4227d1f305`,
  `paylist/containment_release.php`
  `9ec43cdf707edff983cef3a7c1602ddb02af688b6450c9fb8062e2fa78237d9a`.
- v2New produksi (stbjkt, container `v2New` :4660):
  `bayarQR/qris_match.php`
  `be41de514baa589bbda070dc7a399bbf857ab46eb8bc7b8b7c0b380f7c9d72c6`,
  `bayarQR/notify.php`
  `7569ac53d0f440e20f6711cf1dd5a2a7c07ae3c556ddda762d5873ae23b0813f`
  (tidak diubah containment),
  `bayarQR/qris_apply.php`
  `d3dd60985575c45e9c747cbf101784043b38950f89bfa3ba79ada29d6781dd15`
  (tidak diubah containment),
  `bayarQR/containment_b.php`
  `2c5abddca7f874a6fd8c5e6487f565ef0d28d2198841c17953fe359e6f287a4a`,
  `bayarQR/containment_release.php`
  `df559a95fe86fb8c2298d3f80fccbc941bbdac05754bcba27c36337bf624f430`.

## 3) Checklist preflight + paritas caller (per billing, berurutan)

Gerbang masuk, kedua billing: (a) B4 kaki APK PASS terbukti +
otorisasi owner eksplisit per billing menyebut port + jendela eksekusi;
(b) tidak ada run lain memakai berkas yang sama, lock single-writer
bebas, fence host+container absen terverifikasi; (c) probe ulang
manifest kandidat staging utuh = §1 dan hash produksi live = §2;
(d) snapshot antrean awal: total log, `logged`, matched-unapplied,
ambiguous, kandidat berkode, effect/alert outbox pending;
(e) 918/919/920 snapshot (`logged`, `amount=NULL`, `applied_at=NULL`;
hash agregat acuan audit62
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`);
(f) env terbaca SAPI web (bukan hanya CLI): `PAYLIST_MIDTRANS_ENV=
production`, `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` — checkout tetap
OFF, token Snap tidak boleh terbuat dari produksi hasil port;
(g) paritas skema DB staging↔produksi (kolom/tabel kandidat:
binding checkout, retry queue, effect/alert outbox, alokasi) —
migrasi idempoten dijalankan + terverifikasi **sebelum** kode aktif,
dengan backup DB; (h) `php -l` di container, mode 644 + owner benar
(www-data di v2New), OPcache web dibersihkan lewat request web.

Paritas caller — inventaris ulang dengan grep di produksi, jangan
percaya daftar lama:

- **Warganet:** acuan audit62 = satu-satunya caller rematch produksi
  adalah duplikat notify inline; tidak ada kode-birth/operator/
  force-match; cron host hanya proforma.php 10:05 + status.php 10:00
  (+ pull-memory), container tanpa cron. Port wajib membuktikan
  caller kandidat (kode-birth, rematch operator, force-match,
  callback status-handler, checkout legacy `bayar+midtrans.php`)
  masing-masing: terpasang + tergate, atau dinyatakan tidak diport
  dengan alasan. Hindari jendela cron 10:00–10:05.
- **v2New:** acuan audit62 = semua rematch lewat `qris_rematch_log()`:
  duplikat notify + kode-birth dari regist/index,
  regist/proses_registrasi, bayar.php, cust/add_cust, member/payment,
  cron/cronetter.php (cron host 00:01 harian); tidak ada operator
  rematch UI/force-match. Port wajib membuktikan tiap caller itu
  tetap melewati titik gate/matcher kandidat, termasuk checkout
  legacy `bayar_old.php` + `checkout.php` tergate checkout OFF.
  Hindari jendela cronetter 00:01; jangan jalankan cronetter penuh
  siang hari (DB bersama production, D4).

## 4) Containment dipertahankan + checkout OFF

Gate produksi audit62 **hardcoded aktif** (bukan env); gate staging
kandidat berasal dari env `PAYLIST_CONTAINMENT_B` default OFF
(audit60-p0 §3). Port **tidak boleh** diam-diam mematikan containment:
sebelum eksekusi putuskan tertulis salah satu — (i) hardcode aktif di
berkas hasil port seperti audit62, atau (ii) `PAYLIST_CONTAINMENT_B=1`
di env container produksi + bukti terbaca SAPI web + fixture karantina
nol kredit. `containment_b.php` + `containment_release.php` (CLI saja,
web 403) tetap terpasang; SLA peninjauan/pelepasan manual berbukti
≤24 jam tetap berlaku sesudah port sampai owner mencabutnya tertulis.
Checkout Midtrans tetap OFF di kedua billing sesudah port (env di §3f);
menghidupkan checkout = keputusan owner tersendiri, bukan bagian port.
Kanal Midtrans v2New tetap nonaktif di luar scope MVP.

## 5) Backup luar webroot + rollback pause/manual

- Backup **sebelum** mengubah berkas apa pun, di luar webroot,
  mengikuti pola audit62: warganet
  `laptopgrt:/usr/local/app/app-warganet-backups/audit65-<YYYYMMDD>/`,
  v2New `stbjkt:/usr/local/app/v2New-backups/audit65-<YYYYMMDD>/`
  (direktori 700; .bak tiap berkas diganti 600; `hash-sebelum.txt` +
  `hash-sesudah.txt` 600; README SLA/rollback). Backup audit62
  `audit62b-20261215` di kedua host tidak ditimpa/dihapus.
- Pasang berkas dengan rename atomik dari staging temp di filesystem
  yang sama; verifikasi hash sesudah = manifest §1 persis.
- **Rollback = pause/manual, bukan restore membabi buta:** bila smoke/
  invarian gagal, tahan di containment (rematch tetap karantina,
  pelepasan manual berbukti ≤24 jam), eskalasi owner, forward-fix.
  Dilarang membuka ulang rematch rentan dan dilarang restore .bak
  audit55. Restore hanya ke keadaan containment audit62 (§2, hash
  terverifikasi) atas keputusan owner; event terkarantina selama
  port tidak hilang oleh rollback dan tidak dilepas massal.

## 6) Invarian finansial + smoke pasca-port (per billing)

Semua harus terbukti sebelum billing berikutnya disentuh:

1. 918/919/920 lestari persis (`logged`, `amount=NULL`,
   `applied_at=NULL`) di staging dan produksi; per-row nonfixture
   identik awal–akhir selain efek yang dijelaskan.
2. Karantina containment: rematch fixture/terkendali tetap `logged`,
   nol kredit, `apply_note` mencatat sebab; pelepasan manual berbukti
   tepat sekali (panggilan kedua tanpa kredit kedua). Fixture di
   produksi hanya bila diotorisasi eksplisit; tanpa itu pakai bukti
   staging + antrean nyata terbaca saja dan nyatakan NOT RUN.
3. Tepat sekali: duplikat notify/callback tidak membuat kredit kedua;
   matched-unapplied + ambiguous awal=akhir atau selisihnya
   terjelaskan per baris; antrean effect/alert tidak bertambah liar.
4. Checkout OFF: POST checkout tertahan (deV2/v2New 503, warganet 200
   "Midtrans tidak tersedia") tanpa payment/binding/token baru.
5. Smoke: root 302, login 200, notify GET 405, notify POST tanpa
   secret 401, bayar.php 200 (v2New), worker/release web 403, log
   container tanpa fatal/warning baru; bukti SAPI web
   `apache2handler` untuk gate + env (probe sementara ber-token
   dihapus + 404 sesudahnya, pola audit62).
6. First-delivery: sesudah port, nyatakan statusnya dari bukti
   matcher kandidat terpasang (hash §1 live) — bukan dari niat port;
   sampai bukti itu ada, P0 tetap terbuka.

## 7) Publish audit65 — kesiapan + celah

- Struktur disiapkan kosong: `audit65-publish/audit65/` (mengikuti
  pola `audit62-publish/audit62/`, `audit63-publish/audit63/`,
  `audit64-bundle-publish/audit64/`). Belum diisi, belum diterbitkan.
- **`post-audit65.py` BELUM ADA.** Skrip terakhir `post-audit64.py`
  menunjuk `audit64.md` dengan assert head hardcoded
  `524043bca3842c74f2de53babea55c56471be69b` dan isi bundle audit64 —
  **tidak boleh dipakai untuk audit65**. Skrip audit65 wajib dibuat
  baru menunjuk `audit65.md`, assert judul/status/head bundle audit65
  yang sebenarnya, dan diverifikasi identitas bundle + comment ID
  sesudah posting (pelajaran duplikat bundle 12 Des).
- Daftar berkas publish mengikuti pola `audit6*-paths.bin` (daftar
  path relatif dipisah NUL, mis. `audit65/audit65.md` + berkas
  pekerja); `audit65-paths.bin` belum dibuat karena isi bundle belum
  final. Sebelum publish: scan secret bersih, blob remote persis
  lokal per berkas, satu commit snapshot ke branch `fix/mvp-p1-legacy`
  (bukan main), tanpa merge/self-approve.

## 8) Celah yang harus ditutup sebelum eksekusi port

1. **Manifest kandidat belum satu probe utuh:** probe freeze audit62
   melewatkan `callback_alloc.php` (probe memakai nama
   `paylist_callback_alloc.php` yang tidak ada), status-handler
   callback, checkout legacy, dan berkas containment staging; hash
   tambahan §1 berasal dari log deploy terpisah. Tutup dengan satu
   manifest probe staging lengkap + daftar berkas port final per
   billing (termasuk berkas yang sengaja tidak diport).
2. **Paritas skema produksi belum terbukti di dokumen audit62–64:**
   tidak ada bukti kolom/tabel kandidat sudah ada di DB produksi
   kedua billing. Preflight §3g wajib; migrasi produksi butuh
   otorisasi + backup DB tersendiri.
3. **Mekanisme containment hasil port belum diputuskan** (hardcode vs
   env §4) — putuskan tertulis sebelum eksekusi, jangan di tengah.
4. **Hash produksi §2 dari salinan lokal**, belum probe live audit65;
   verifikasi live adalah gerbang, bukan formalitas.
5. **`post-audit65.py` + `audit65-paths.bin` belum ada** (§7); bundle
   audit65 belum final karena kaki APK (pekerja A) belum PASS.
6. D17 tetap NOT RUN dan provenance B5 backlog — dinyatakan apa
   adanya, bukan ditutup oleh persiapan ini.

**Kesimpulan kesiapan:** persiapan port + struktur publish siap
sebagai checklist; eksekusi port **BELUM siap** sampai B4 kaki APK
PASS + otorisasi owner per billing + celah §8.1–8.4 tertutup di
preflight hari eksekusi. Containment B + SLA ≤24 jam adalah jembatan
yang tetap berlaku selama menunggu.
