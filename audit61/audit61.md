# Audit61 — Scope reset, rekonsiliasi 12 keputusan, blocker B1–B6 sesudah pekerjaan hari ini, dan backlog pasca-MVP

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD (sempit) / NO-GO.**
HOLD kini hanya karena **B4 + B6** (ditambah konfigurasi env production
staging oleh owner, lihat §3/B1 dan §6). B1, B2, B3 PASS di staging;
B5 instal D34 di ZTE PASS untuk label/ekspor, D17 NOT RUN, provenance
event FAIL dan masuk backlog terstruktur. Tanpa merge, deploy produksi,
pilot, capture, replay, atau kirim live dalam audit61; produksi tidak
diubah (satu-satunya akses produksi: GET Status API Midtrans read-only,
§3/B1). B14/CAPTURE_TO_ROOM_READY tetap false. Tripay tetap DEFERRED di
luar MVP (D30 REJECTED), D19 owner, D35 berlaku. Tidak ada temuan
dinyatakan CLOSED di luar status per butir di bawah. Log 918/919/920
kedua billing lestari `logged`, `applied_at` NULL di awal dan akhir
pekerjaan hari ini.

Rincian: `audit61-blockers.md` (rekonsiliasi + daftar blocker awal),
`audit61-midtrans.md` (B1), `audit61-b2b3.md` (B2+B3),
`audit61-e2e.md` (B4 + penilaian E2E/provenance),
`audit61-d34.md` (B5 instal ZTE).

## 1) Directive scope reset owner `7723750108`

- **P0** — kehilangan transaksi, salah pelunasan, duplikasi pelunasan,
  kebocoran data/otorisasi kritis: wajib selesai sebelum rilis.
- **P1** — kegagalan fungsi inti/integrasi material: blocker hanya bila
  benar-benar menghalangi MVP.
- **P2** — improvement/non-blocking: backlog pasca-MVP, **bukan** alasan
  RELEASE HOLD.
- Midtrans **sandbox tidak lagi prasyarat**. Midtrans production untuk
  integrasi/pengujian Paylist yang diperlukan: APPROVED, dengan
  verifikasi Status API + validasi identitas/nominal/status, dan hindari
  transaksi finansial tidak disengaja.
- Directive ini **bukan** izin merge, deploy/pilot, replay antrean,
  kirim live, atau perubahan produksi di luar lingkup Midtrans tersebut.
- Konsekuensi: tuntutan auditor audit60 (`7721753480`) "sandbox-only
  staging, tolak key production" digantikan tuntutan setara risikonya:
  environment harus **eksplisit dan konsisten** (checkout = callback =
  Status API), bukan implisit. Yang ditolak bukan kelas key production,
  melainkan environment tak dinyatakan/tak konsisten.
- Gate dinilai proporsional: butir tidak menjadi blocker hanya karena
  disebut auditor; harus ada risiko material P0/P1 penghalang MVP.

## 2) Rekonsiliasi 12 keputusan owner `7719960275` terhadap directive

| # | Keputusan | Status bukti audit58–61 | Klasifikasi audit61 |
|---|---|---|---|
| 1 | Persiapan containment B; eksekusi produksi terpisah; first-delivery ditangani | Gate staging terpasang default OFF, harness C1–C3 hijau kedua billing; produksi belum dieksekusi; first-delivery terbuka di produksi | **Blocker B6** (jalur produksi): B terverifikasi paritas/SAPI **atau** port kandidat penuh langsung, keputusan owner per billing |
| 2 | Midtrans sandbox + otoritatif wajib + durable retry/fail-closed + egress terbatas | Otoritatif wajib semua transisi finansial + retry queue durable staging; checkout fail-closed audit61 (B1); worker terjadwal audit61 (B3); Status API production read-only PASS warganet (B1) | Sandbox **gugur sebagai prasyarat**. B1 PASS, B3 PASS; sisa material = **B4** E2E production terkendali + konfigurasi env owner |
| 3 | Kebijakan callback EXPIRED: dana terverifikasi + binding immutable + tepat sekali; ambigu karantina; bukan izin port | Staging selesai harness E1–E4; audit61 B2 menambah: dana sesudah deadline karantina terlihat + pelepasan manual berbukti tepat sekali | Selesai di staging (B2 PASS); port produksi = B6 |
| 4 | KPI staging auto-settle ≥95%, karantina ≤5%, review ≤24 jam, nol loss/double/wrong/unproven | Kohort sintetis eligible 60/60 kedua billing, Wilson 93,98–100%; bukan estimasi produksi; review manusia NOT RUN | **Backlog pengukuran** representatif; bukan gate rilis |
| 5 | D36 snapshot deadline + config efektif saat expiry + caller by-ID, staging | Fungsi + harness 36/0 kedua billing; caller 18/9 berkas masih label, tabel tenant kosong | Fungsi **PASS**; caller wiring **backlog** (tanpa snapshot = karantina fail-closed, aman) |
| 6 | Fence min=2 DEFERRED; inventaris writer + least privilege + uji staging | Inventaris 57/43 (gen2 5/3), fixture peran 24/0; runtime nyata masih `ALL PRIVILEGES`, min tetap 1 | **Backlog** sesuai keputusan deferred itu sendiri |
| 7 | Investigasi 158 klaim read-only terbatas; sumber+jendela disepakati dulu; FAIL dipertahankan | Berhenti di rencana, tanpa akses sumber; FAIL dipertahankan | **Backlog/terima residual tertulis**; klaim staging, tidak menyentuh dana produksi |
| 8 | Migrasi network staging 172.30.0.0/24 bersyarat; hentikan bila berisiko ganggu produksi | Migrasi nyata dihentikan; rehearsal dummy FAIL bocor host/gateway 2/11; deV2 tetap 172.20.0.4 egress deny-default check OK | **Backlog**; penghentian itu benar, bukan fungsi MVP |
| 9 | IP statis produksi DEFERRED | Tidak dikerjakan | **Backlog** |
| 10 | Inventaris + rencana C1/C2/C3; eksekusi terpisah; D26/D27 dipertahankan | Inventaris selesai; C3 57 berkas terbaca user lokal + mount rw container produksi; induk C1/C2 777 | **Backlog prioritas tinggi** (minimum murah bersamaan jendela B6), bukan gate kode MVP |
| 11 | Instal APK D34 di ZTE uji; preserve queue; label/ekspor teredaksi; D17 NOT RUN bila tidak aman | Audit61: instal `-r` di ZTE PASS, antrean/evidence hold utuh, label hold + tombol ekspor teredaksi PASS di UI; D17 NOT RUN; provenance event FAIL | **B5 PASS sebatas instal/label/ekspor**; D17 NOT RUN; provenance penuh + dedupe stabil = **backlog terstruktur** (§5) |
| 12 | NO-GO sampai gate relevan terpenuhi; Tripay DEFERRED, D30 REJECTED, D19 owner, D35 berlaku | Regresi kanonis audit60 639/0 + 503/0; E2E terautentikasi NOT RUN; D35 negatif 3/3 | NO-GO **tetap**, tetapi kini hanya karena B4+B6 (+ konfigurasi env owner). Tripay/D30/D19/D35 dipertahankan apa adanya |

## 3) Blocker B1–B6 + status sesudah pekerjaan hari ini

### B1 — P0 environment Midtrans eksplisit; checkout UNSET tidak boleh membuat token — **PASS** (staging) + Status API production read-only **PASS** warganet, v2New **tidak terverifikasi**

- **Perbaikan:** gerbang checkout kedua staging (termasuk berkas legacy
  `bayar_old.php`, `checkout.php`, `bayar+midtrans.php`): token Snap
  hanya bila `PAYLIST_MIDTRANS_ENV=sandbox|production` eksplisit **dan**
  opt-in terpisah `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=1` **dan** bukan
  mode uji mock **dan** kelas server/client key cocok environment.
  `is_production()` hanya true untuk production eksplisit; snap.js
  production hanya untuk environment production eksplisit. Mengaktifkan
  env production untuk Status API tidak menghidupkan checkout.
- **Bukti:** unit gate **19 PASS / 0 FAIL** deV2 dan **19 PASS / 0 FAIL**
  warganet; HTTP nyata staging env UNSET: POST checkout deV2 → 503 tanpa
  baris/binding baru (payment 415→415, binding 77→77), legacy
  `checkout.php` → 503, warganet checkout 200 dengan "Midtrans sedang
  tidak tersedia" + opsi QRIS tetap ada, binding 57→57; regresi harness
  audit60 deV2 **36/0**, warganet **34/0**. Pembuatan token Snap nyata
  **NOT RUN** disengaja (akan membuat transaksi); gerbang "diizinkan"
  terbukti unit.
- **Status API production read-only** (11 GET, tanpa POST/token/tulisan
  DB produksi; secret tidak ditampilkan): **warganet PASS** — transaksi
  settlement nyata 2026-12-04 menjawab HTTP 200,
  `transaction_status=settlement`, `order_id`/`merchant_id` cocok DB,
  `transaction_id` + `signature_key` hadir dan signature valid, field
  `currency/merchant_id/transaction_id/signature_key/settlement_time`
  terkonfirmasi hadir pada skema production. **v2New tidak
  terverifikasi:** 371 payment Midtrans di DB v2 semuanya UNPAID dan
  kandidatnya menjawab `status_code=404`/400 — tidak ada transaksi
  Midtrans v2New yang dikenal Midtrans saat ini; ini bukan bukti Status
  API rusak (merchant/kelas kunci sama dengan warganet yang PASS),
  penyebabnya belum terbukti, dan jalur Midtrans v2New produksi belum
  pernah menghasilkan payment PAID. Jangan klaim terverifikasi.
- **Gross/fee/binding wajib sama:** `gross_amount` nyata warganet
  104440.00 = tagihan Rp100.000 **+ fee 4.440**, sedangkan checkout
  staging saat ini `admin_fee=0` dan binding `amount_expected=tagihan`.
  Gross, binding, dan fee checkout **wajib satu angka yang sama**;
  mengaktifkan fee 4.440 di checkout tanpa mengubah binding akan
  dikarantina verifikasi otoritatif karena gross beda persis. Keputusan
  fee bukan cakupan audit61, tidak diubah; kesamaan ini syarat sebelum
  checkout production diaktifkan di mana pun (masuk acceptance B4).
- **Residual konfigurasi owner:** env container kedua staging tetap
  UNSET (fail-closed). Audit61 tidak mengubah env/restart. Jalur aman
  owner di env container luar webroot: `PAYLIST_MIDTRANS_ENV=production`
  menghidupkan Status API otoritatif production dengan kunci DB
  existing, checkout tetap OFF; opt-in checkout hanya untuk jendela uji
  yang disengaja, lalu dikosongkan lagi + verifikasi `getenv` di SAPI
  web. Respons 404-dalam-200 saat ini mismatch karantina manual
  fail-closed; menjadikannya retryable-transient = keputusan semantik
  terpisah (backlog, §5).

### B2 — P0 pengecualian timestamp lintas kanal + state otoritatif monoton — **PASS** (staging, 24/0)

- Pengecualian `settlement_time` **dihapus**: tabrakan klaim spent
  lintas kanal mengkarantina berapa pun lambatnya `settlement_time`.
  Satu-satunya jalan settle: **keduanya** terbukti — (a) linkage
  independen (`transaction_id` otoritatif hadir, terikat immutable ke
  binding checkout invoice ini, belum terikat order lain) **dan** (b)
  `settlement_time` otoritatif sesudah klaim lama dibuat. Timestamp saja
  tidak pernah cukup; linkage saja juga tidak cukup. `transaction_id`
  hilang → karantina; `transaction_id` sama di dua order → karantina
  (cek lintas order + indeks unik `uq_auth_txn` penegak atomik lomba).
- State monoton memakai status **efektif otoritatif**: PAID otoritatif
  atas callback pending/expire/cancel/deny/capture basi → settle tepat
  sekali; expire/cancel/deny otoritatif atas pending basi → transisi
  non-lunas; otoritatif belum semaju callback → retry durable;
  konflik terminal lain → karantina manual terlihat; PAID tercatat
  tidak diturunkan expire basi.
- Dana EXPIRED sesudah deadline D36: baris alokasi `quarantined`
  terlihat operator, nol kredit, tidak ditolak diam-diam; pelepasan
  hanya CLI `cb_release.php` dengan bukti operator + verifikasi ulang
  otoritatif PAID + binding/nominal/klaim/tepat-sekali tetap
  ditegakkan; pelepasan kedua ditolak.
- **Bukti:** harness baru A61D **24 PASS / 0 FAIL** kedua billing
  (termasuk dana sama settlement lambat karantina, linkage unik settle
  sekali, txn sama dua order karantina, monoton dua arah, EXPIRED
  sesudah deadline + release sekali); regresi harness audit60
  **36/0 + 34/0**.

### B3 — P1 retry worker terjadwal + lease atomik + env kanonis — **PASS** (staging)

- Worker terjadwal bounded via supervisor/fence existing: role
  `cb-retry`, cron tiap menit `sleep 20` kedua staging, `--limit=5`,
  deadline supervisor 50 dtk; terbukti runtime log cron
  `RUN label=cb-retry … worker due=0 … ACK-OK … fence dibersihkan`
  berulang kedua billing. Env job diteruskan allowlist dari definisi
  container target (nilai tidak dicetak).
- Klaim/lease atomik: satu UPDATE bersyarat, lease 180 dtk; dua worker
  konkuren baris sama tepat satu menang; lease kedaluwarsa → diklaim
  ulang selesai tepat sekali; fetch otoritatif tanpa lock DB (NOWAIT
  lolos saat fetch mock 3 detik); backoff eksponensial maks 12
  percobaan lalu `quarantined` terlihat di ringkasan antrean tiap run
  (tanpa data pelanggan, tanpa mengubah D35).
- Satu nama env kanonis `PAYLIST_MIDTRANS_SERVER_KEY`; nama lama
  `PAYLIST_MIDTRANS_STATUS_API_KEY` **ditolak eksplisit** di verifikasi
  dan probe, bukan diam-diam diabaikan.
- **Bukti:** harness A61D 24/0 kedua billing mencakup konkuren/lease/
  backoff/terminal/env lama; runtime cron ACK-OK kedua billing.
  **NOT RUN:** worker terjadwal dengan env Midtrans nyata terkonfigurasi
  (env staging masih UNSET fail-closed; baris retry sebelum konfigurasi
  owner akan backoff lalu `quarantined` terlihat sesudah 12 percobaan).

### B4 — P1 E2E kandidat terautentikasi ujung-ke-ujung + regresi final — **NOT RUN**

- E2E notify HTTP terautentikasi **NOT RUN**: verifikasi segar staging
  hanya negatif (root 302, `GET notify` 405, `POST notify` tanpa secret
  401 kedua billing); `paylist_config` 1 baris tiap staging tanpa
  mekanisme secret uji terisolasi. Dedupe HTTP ikut NOT RUN. Penutup
  sahnya kredensial uji terisolasi dari owner, bukan swap secret.
- Simulasi browser checkout sesi + token Snap **NOT RUN**; pembuatan
  token nyata NOT RUN (B1). Bukti Status API production read-only B1
  membuktikan skema/jalur baca warganet, bukan rangkaian
  checkout→binding→callback→pelunasan kandidat.
- **Regresi kanonis final kandidat beku NOT RUN:** angka 639/0 + 503/0
  adalah kandidat audit60 dan tidak dipakai ulang untuk kandidat yang
  berubah oleh B1–B3/B5. Wajib satu rerun final (manifest + raw log)
  sesudah perubahan hari ini, sebelum rilis.
- Acceptance B4 (production terkendali sesuai directive, tanpa
  transaksi finansial tidak disengaja): per billing sesi login uji →
  checkout → binding lahir sebelum token → gross/binding/fee satu angka
  (B1) → verifikasi Status API otoritatif → callback/redelivery
  duplikat tepat satu kredit; notify positif terautentikasi kredensial
  uji terisolasi → event tercatat ter-matching/terkarantina sesuai
  bukti waktu, notify tanpa secret tetap 401; antrean akhir bersih
  dari fixture; lalu regresi final 639/503 rerun hijau pada kandidat
  beku yang sama.

### B5 — P1 bukti perangkat Android D34/D17 — **instal PASS (label/ekspor), D17 NOT RUN, provenance event FAIL → backlog terstruktur**

- **Instal PASS:** APK hash terverifikasi dua kali (SHA256
  `bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`,
  2.685.784 byte, sama audit53–61), `adb install -r` di ZTE khusus uji
  **Success** preserve data; `shared_prefs/paylist.xml` byte-identik
  sesudah instal; antrean 1 item evidence hold identik
  sebelum/sesudah/UI (attempts 100), routes/terminal identik; rescan
  0 diantrekan ulang; 918/919/920 + total log kedua billing identik —
  tanpa replay/live/unhold. `screen_off_timeout=15000` +
  `stay_on_while_plugged_in=0` tidak diubah.
- **Label/ekspor PASS di UI:** badge **EVIDENCE HOLD** + teks tertahan
  permanen tampil; kartu hold tanpa tombol kirim ulang/rematch/unhold/
  hapus; tombol **"SALIN EKSPOR BUKTI TEREDAKSI"** tampil dan diklik
  tanpa crash/perubahan antrean. **NOT RUN jujur:** isi clipboard
  ekspor (`dumpsys clipboard` 0 byte; allowlist tetap bukti unit
  audit53), label karantina transien di UI (tidak ada item transien di
  perangkat; bukti unit 43/0), **D17 response-loss NOT RUN** sesuai
  keputusan owner.
- **Provenance event FAIL:** waktu event hanya `postTime` OS, label
  device editable, secret adalah secret rute bukan identitas
  device/event, dedupe `hashCode32`/prefix-40 berisiko event dobel
  repost + tabrakan. Ini **backlog terstruktur** (§5 butir 3), bukan
  gate tambahan di luar B4/B6: risiko pemalsuan pada pilot satu device
  dibatasi secret rute + karantina temporal/klaim spent sisi server,
  dan tanda tangan device mengautentikasi device, bukan dana.
  Residual tampilan jujur: kartu hold menampilkan "waktu tidak
  tercatat" (payload `notif_time` ISO tidak terparse epoch oleh
  HistoryActivity) dan teks "dicoba lagi berkala" padahal hold tidak
  pernah di-replay — cacat tampilan, bukan integritas antrean.

### B6 — P0 jalur produksi containment B / port kandidat + first-delivery — **NOT RUN** (keputusan owner per billing)

- Produksi kedua billing masih perilaku audit55 tanpa klaim per-event
  durable, binding event-ke-tagihan immutable, dan eligibilitas
  waktu-lahir kandidat; retarget rematch R1/R2 terbuka. Gate B baru di
  staging default OFF; paket eksekusi menunggu otorisasi owner per
  billing; B tidak menutup first-delivery tertunda. Rollback B yang
  membuka lagi rematch menghidupkan lagi R1/R2.
- Dua jalan sah, pilih satu terpendek per billing: (a) eksekusi
  containment B persis paket audit60-p0 §3 — preflight read-only
  paritas berkas/fungsi produksi (termasuk sweep/cron rematch
  produksi), backup `.bak` luar webroot, verifikasi `getenv` terbaca
  di **SAPI web** lewat fixture rematch terkendali, SLA karantina
  disepakati, rollback hanya ke pause/manual atas keputusan owner;
  **atau** (b) lewati B dan port kandidat penuh (B1–B3/B5 selesai +
  B4 hijau) langsung per billing dengan preflight classifier tabrakan
  dan smoke jalur pengguna. Selama B berjalan tanpa port,
  first-delivery hanya mitigasi interim (daftar periksa harian +
  larangan kode baru nominal sama dengan event `logged` lama) dan
  dinyatakan residual, bukan tertutup.
- Acceptance per billing: bukti gate/port aktif di SAPI web (fixture
  rematch terkendali → karantina nol kredit, force-match berbukti
  tepat sekali, notify pertama + callback tidak terblokir), hash berkas
  sebelum/sesudah, antrean karantina awal tercatat, rencana
  pause/manual tertulis. Tanpa bukti SAPI web, gate tidak dinyatakan
  aktif.
- **Status:** staging **PASS**; produksi **NOT RUN**; first-delivery di
  produksi **FAIL/terbuka** sampai port kandidat. Directive scope reset
  tidak mengotorisasi deploy, jadi B6 hanya tertutup keputusan owner
  per billing.

## 4) Ringkasan PASS / FAIL / NOT RUN

| Klaim | Status | Alasan material |
|---|---|---|
| B1 checkout fail-closed UNSET + legacy tergate | PASS staging | Unit 19/0×2, HTTP 503 tanpa baris/binding baru, regresi 36/0+34/0 |
| B1 Status API production read-only warganet | PASS | Settlement nyata 200, order/merchant/signature cocok, skema terkonfirmasi |
| B1 Status API production v2New | FAIL / tidak terverifikasi | 371 payment UNPAID, kandidat 404/400; bukan bukti API rusak |
| B1 gross = binding = fee | FAIL bila fee 4.440 diaktifkan tanpa binding sama | Syarat aktivasi checkout; masuk acceptance B4 |
| B1 token Snap nyata, browser penuh | NOT RUN | Disengaja, akan membuat transaksi |
| B1 env production staging terkonfigurasi | NOT RUN | Konfigurasi owner; staging fail-closed sampai diisi |
| B2 timestamp bukan bukti beda; linkage+waktu; monoton; EXPIRED sesudah deadline | PASS staging | Harness A61D 24/0 kedua billing + regresi 36/0+34/0 |
| B3 worker terjadwal lease; env kanonis | PASS staging | Cron ACK-OK runtime + harness 24/0; env nyata NOT RUN |
| B4 E2E terautentikasi + dedupe HTTP | NOT RUN | Tanpa kredensial uji terisolasi; negatif 405/401 saja |
| B4 regresi final 639/503 rerun kandidat berubah | NOT RUN | Angka audit60 tidak dipakai ulang |
| B5 instal D34 ZTE preserve queue; label hold; tombol ekspor | PASS | Hash cocok, prefs byte-identik, UI dump, tanpa replay |
| B5 isi clipboard ekspor; label transien UI; D17 | NOT RUN | Clipboard 0 byte; tanpa item transien; D17 keputusan owner |
| B5 provenance event | FAIL → backlog | `postTime` OS, label editable, secret rute, dedupe hashCode32/prefix-40 |
| B6 containment B/port produksi; first-delivery produksi | NOT RUN / FAIL terbuka | Keputusan owner per billing; risiko rematch hidup |
| EXPIRED E1–E4, D36 fungsi 36/0, fence fixture 24/0, D35 negatif 3/3, unit D34 43/0, KPI kohort 60/60 | PASS staging/kohort | Caller/fence steady-state/KPI representatif = backlog |
| Network 172.30, sink HTTP live, 158 klaim, C3 permission | FAIL/NOT RUN | Semua backlog §5, bukan gate |

## 5) Backlog pasca-MVP eksplisit (bukan alasan HOLD)

Urutan = prioritas saran, bukan gate. Tidak satu pun butir ini boleh
menahan rilis sesudah B4+B6 hijau.

1. **C3/C1/C2 backup** — C3 57 berkas terbaca user lokal + mount rw
   container produksi; induk C1/C2 777 risiko rename. Bukan kebocoran
   kritis terbukti; minimum murah disarankan bersamaan jendela B6
   (ketatkan 700/600 + verifikasi digest sama). Pemindahan penuh/cabut
   mount/induk root-only = eksekusi terpisah owner.
2. **KPI representatif** — kohort bersih 60/60 bukan estimasi produksi.
   Pasca-MVP/pilot: penyebut semua pembayaran sah berbeda yang masuk,
   fraksi eligible dan sukses kondisional terpisah, stratifikasi
   delayed/duplicate/missing-time, SLA review manusia ≤24 jam diukur
   nyata. Target ≥95%/≤5% tidak menahan rilis sebelum data
   representatif.
3. **Provenance Android penuh (terstruktur)** — event ID stabil per
   notifikasi + digest penuh menggantikan `hashCode32`/prefix-40;
   enrollment per-device + tanda tangan Keystore; capture terstruktur
   waktu provider vs `postTime`; penolakan clock skew di client;
   `notif_time` parseable terbukti dari APK kini; perbaikan tampilan
   "waktu tidak tercatat"/"dicoba lagi berkala" pada kartu hold; D17
   response-loss (respons hilang sesudah server menerima → retry →
   dedupe server → tepat satu event/kredit) bila owner mengizinkan
   menjalankannya. Sesudah B5; tanda tangan mengautentikasi device,
   bukan dana.
4. **D36 caller wiring** — seed binding tenant dari konfigurasi billing
   terautentikasi, wiring 18/9 berkas pembuat invoice by-ID, uji semua
   creator aktif + penolakan lintas-tenant di caller nyata. Sampai itu
   EXPIRED tanpa snapshot karantina fail-closed, held dilepas manual
   berbukti.
5. **158 klaim + 4 tabrakan fixture** — provenance FAIL dipertahankan;
   investigasi backup read-only hanya sesudah sumber+jendela disepakati
   owner, atau terima FAIL residual permanen tertulis; rekonsiliasi 4
   tabrakan per baris berbukti independen; classifier tetap preflight
   B6. Keduanya staging.
6. **Fence min=2 + least privilege steady-state** — tutup inventaris
   writer gen2, peran migrasi/runtime/lama pada kredensial nyata, uji
   manual/checkout/cron min=2, keputusan aktivasi per billing.
   Mengaktifkan sekarang justru menolak penulis sah. D19 rotasi owner.
7. **Network staging 172.30 + sink identity** — migrasi dihentikan
   dengan benar (rehearsal FAIL host/gateway 2/11); lanjut hanya
   prearm deny INPUT/FORWARD + IPv6, identitas sink HTTP positif
   terautentikasi, rollback terpin, tanpa restart daemon. Endpoint
   identitas sink live ikut di sini.
8. **IP statis produksi** — deferred keputusan 9; ditangani aturan
   restart daemon hanya atas perintah eksplisit.
9. **Tripay** — tetap DEFERRED, D30 REJECTED; syarat rilis hanya
   konfigurasi: kanal Tripay tidak ditawarkan ke pelanggan pada rilis
   MVP agar tidak ada pembayaran terdampar. Wiring + validasi server =
   pasca-MVP bila kanal dihidupkan lagi.
10. **Lain-lain** — respons Midtrans 404-dalam-200 menjadi
    retryable-transient (keputusan semantik terpisah); penyebab 371
    payment Midtrans v2New UNPAID tanpa transaksi dikenal (keputusan
    owner apakah jalur itu pernah hidup); verifikasi kebijakan D35
    nyata (deV2 `enabled=1` NO-OP/fenced; alert tetap disabled,
    visibilitas antrean lewat B3); retensi residu fixture append-only
    staging; exhaustion tombstone jangka panjang; beban operator
    karantina QRIS dipantau dari data pilot, bukan log historis.

## 6) Rekomendasi

**HOLD sempit — hanya B4 + B6** (ditambah konfigurasi env production
staging oleh owner agar Status API otoritatif staging jalan; checkout
tetap OFF sampai opt-in jendela uji disengaja). B1, B2, B3 PASS staging
dengan bukti hari ini; B5 instal/label/ekspor PASS, D17 NOT RUN, dan
provenance FAIL masuk backlog terstruktur. Seluruh §5 — sandbox,
network 172.30, C1/C2/C3, fence, 158 klaim, KPI representatif, D36
caller, sink, IP statis, Tripay, provenance penuh — **dikeluarkan dari
gate** dan tidak boleh lagi menahan rilis.

Jalur terpendek: owner mengonfigurasi env production staging (checkout
tetap OFF) → B4 E2E production terkendali per billing dengan kredensial
uji terisolasi + gross/binding/fee sama + regresi final 639/503 rerun
kandidat beku → keputusan owner B6 per billing (containment B
terverifikasi SAPI web **atau** port kandidat langsung). Sesudah B4+B6
berbukti hijau, rekomendasikan **RELEASE APPROVED** kepada owner
**tanpa menunggu sandbox dan tanpa menunggu backlog §5**;
merge/deploy/pilot tetap butuh otorisasi owner tersendiri sesuai
directive `7723750108`.

Mohon **re-audit independen terarah dengan gate proporsional** atas
bundle audit61 ini: periksa B1 PASS (19/0 + Status API production
read-only warganet PASS, v2New tidak terverifikasi, fee 4.440
binding wajib sama), B2 PASS 24/0, B3 PASS worker terjadwal lease,
B5 instal/label/ekspor PASS + D17 NOT RUN + provenance backlog, dan
nilai apakah sisa HOLD memang hanya B4+B6 (+ konfigurasi env owner) —
tanpa menghidupkan lagi sandbox/backlog §5 sebagai prasyarat rilis.
