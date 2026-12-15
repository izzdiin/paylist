# Audit61 — Rekonsiliasi scope-reset: daftar blocker MVP aktual + backlog pasca-MVP

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD (sempit).**
Dokumen rekonsiliasi saja, tanpa perubahan server/produksi. Acuan:
directive owner scope-reset `review-7723750108.txt`, 12 keputusan owner
`review-7719960275.txt`, audit independen audit60 `review-7721753480.txt`,
dan bukti `audit58.md`, `audit59.md`, `audit60.md` (+ subfile audit60).
Riwayat keputusan dipertahankan; yang berubah hanya klasifikasi gate.

## 0) Aturan gate yang dipakai (directive 7723750108)

- **P0** — kehilangan transaksi, salah pelunasan, duplikasi pelunasan,
  kebocoran data/otorisasi kritis: wajib selesai sebelum rilis.
- **P1** — kegagalan fungsi inti/integrasi material: blocker hanya bila
  benar-benar menghalangi MVP.
- **P2** — improvement/non-blocking: backlog pasca-MVP, **bukan** alasan
  RELEASE HOLD.
- Midtrans **sandbox tidak lagi prasyarat**; Midtrans production untuk
  integrasi/pengujian Paylist yang diperlukan: APPROVED, dengan verifikasi
  Status API + validasi identitas/nominal/status, hindari transaksi
  finansial tidak disengaja. Directive ini **bukan** izin merge,
  deploy/pilot, replay antrean, kirim live, atau perubahan produksi di
  luar lingkup Midtrans tersebut.
- Konsekuensi langsung: tuntutan auditor audit60 "sandbox-only staging,
  tolak key production" **digantikan** tuntutan yang setara risikonya di
  bawah directive baru: environment harus **eksplisit dan konsisten**
  (checkout = callback = Status API), bukan implisit. Key production
  tidak lagi ditolak karena kelasnya; yang ditolak adalah environment
  tak dinyatakan/tak konsisten.

## 1) Rekonsiliasi matriks 12 keputusan owner (7719960275) terhadap directive

| # | Keputusan | Status bukti audit58–60 | Klasifikasi audit61 |
|---|---|---|---|
| 1 | Persiapan containment B; eksekusi produksi terpisah; first-delivery ditangani | Gate staging terpasang default OFF, harness C1–C3 hijau kedua billing; produksi belum dieksekusi; first-delivery terbuka (audit60 §1, audit60-p0 §3) | **Blocker B6** (jalur produksi), dengan dua jalan sah: B terverifikasi paritas/SAPI **atau** port kandidat penuh langsung |
| 2 | Midtrans sandbox + otoritatif wajib + durable retry/fail-closed + egress terbatas | Otoritatif wajib semua transisi finansial + retry queue durable terpasang staging, harness mock 36/0 + 34/0; env UNSET, sandbox nyata NOT RUN; checkout UNSET masih token production; worker belum terjadwal (audit60 §2, audit60-p0 §1) | Sandbox **gugur sebagai prasyarat** (directive baru). Sisa material: **B1** env eksplisit checkout, **B3** worker terjadwal, **B4** E2E production terkendali |
| 3 | Kebijakan callback EXPIRED: dana terverifikasi + binding immutable + tepat sekali; ambigu karantina; bukan izin port | Staging selesai harness E1–E4 (audit60-p0 §2) | Selesai di staging; klarifikasi semantik deadline masuk acceptance **B2**, bukan pekerjaan terpisah |
| 4 | KPI staging auto-settle ≥95%, karantina ≤5%, review ≤24 jam, nol loss/double/wrong/unproven | Kohort sintetis eligible 60/60 kedua billing, Wilson 93,98–100%; bukan estimasi produksi; review manusia NOT RUN (audit60 §3) | **Backlog pengukuran** (representatif). Bukan gate rilis; yang wajib hanya definisi penyebut + pemantauan kohort pilot pertama (lihat §3) |
| 5 | D36 snapshot deadline + config efektif saat expiry + caller by-ID, staging | Fungsi + harness 36/0 kedua billing; caller 18/9 berkas masih label, tabel tenant kosong (audit60 §1/§3) | Fungsi **PASS**; caller wiring **backlog** (tanpa snapshot = karantina fail-closed, aman) |
| 6 | Fence min=2 DEFERRED; inventaris writer + least privilege + uji staging | Inventaris 57/43 (gen2 5/3), fixture peran 24/0; runtime nyata masih `ALL PRIVILEGES`, min tetap 1 (audit60 §3) | **Backlog** sesuai keputusan deferred itu sendiri |
| 7 | Investigasi 158 klaim read-only terbatas; sumber+jendela disepakati dulu; FAIL dipertahankan | Berhenti di rencana, tanpa akses sumber; FAIL dipertahankan (audit58 §2, audit60 §3) | **Backlog/terima residual tertulis**. Klaim itu staging; tidak menyentuh dana produksi |
| 8 | Migrasi network staging 172.30.0.0/24 bersyarat; hentikan bila berisiko ganggu produksi | Migrasi nyata dihentikan; rehearsal dummy FAIL bocor host/gateway 2/11; deV2 tetap 172.20.0.4 egress deny-default check OK (audit60 §4) | **Backlog**. Penghentian itu benar; bukan fungsi MVP |
| 9 | IP statis produksi DEFERRED | Tidak dikerjakan | **Backlog** |
| 10 | Inventaris + rencana C1/C2/C3; eksekusi terpisah; D26/D27 dipertahankan | Inventaris selesai; C3 57 berkas terbaca user lokal + mount rw container produksi; induk C1/C2 777 (audit60 §4) | **Backlog prioritas tinggi** (minimum murah di §3), bukan gate kode MVP |
| 11 | Instal APK D34 di ZTE uji; preserve queue; label/ekspor teredaksi; D17 NOT RUN bila tidak aman | BLOCKED: ZTE tidak terhubung; unit 43/0 PASS; instal/UI + D17 NOT RUN; provenance postTime-saja (audit60 §4) | **Blocker B5** sebatas bukti perangkat + dedupe minimum; enrollment/tanda tangan per-device penuh = backlog |
| 12 | NO-GO sampai gate relevan terpenuhi; Tripay DEFERRED, D30 REJECTED, D19 owner, D35 berlaku | Regresi kanonis 639/0 + 503/0; E2E terautentikasi NOT RUN; D35 negatif 3/3 (audit60 §5) | NO-GO **tetap**, tetapi hanya karena B1–B6. Tripay/D30/D19/D35 dipertahankan apa adanya |

Temuan audit60 di luar matriks (cross-channel timestamp, retry tanpa
scheduler, nama env, EXPIRED vs retirement kode, Android dedupe,
KPI penyebut, D36 caller, C3, D35 deV2 `enabled=1` NO-OP) dinilai di
§2–§3 dengan aturan yang sama; tidak ada yang otomatis menjadi gate
hanya karena disebut auditor.

## 2) Daftar blocker MVP aktual (satu-satunya alasan HOLD)

### B1 — P0: environment Midtrans eksplisit; checkout UNSET tidak boleh membuat token

- **Bukti:** env `PAYLIST_MIDTRANS_ENV` UNSET kedua staging, baris
  `midtrans` berkelas production-prefix, dan "env UNSET checkout masih
  membuat token production" sementara settlement/transisinya fail-closed
  retry/karantina (audit60-p0 §1.4, §6.4; audit60 §2). Auditor audit60
  menandai ini P0.
- **Risiko material:** di bawah directive baru token production itu
  sendiri sah, tetapi environment **implisit** berarti checkout bisa
  menciptakan transaksi production nyata yang callback-nya lalu
  dikarantina karena env tak dinyatakan — pelanggan membayar uang asli,
  pelunasan tertahan/terlantar. Itu kehilangan/delay transaksi (P0),
  bukan soal sandbox.
- **Perbaikan minimum:** checkout menolak membuat token Snap sebelum
  SDK/network bila `PAYLIST_MIDTRANS_ENV` UNSET/invalid atau kelas
  kunci/merchant tidak cocok environment itu; satu environment yang
  sama untuk checkout, callback, dan Status API. Tidak perlu sandbox,
  tidak perlu redesign konfigurasi.
- **Acceptance:** harness kedua billing: UNSET → checkout ditolak tanpa
  token dan tanpa request keluar; env production eksplisit + merchant
  cocok → token terbuat dan binding checkout lahir sebelum token;
  env/kunci tak cocok → ditolak. Lalu B4 membuktikan jalur production
  itu ujung-ke-ujung.
- **Status: FAIL** (perilaku UNSET saat ini), perbaikan **NOT RUN**.

### B2 — P0: hapus pengecualian timestamp lintas kanal; state otoritatif monoton

- **Bukti:** bypass klaim spent lintas kanal saat ini boleh hanya dengan
  `settlement_time` otoritatif sesudah klaim lama dibuat (audit60-p0
  §1.5, harness H11/H12). Auditor audit60: settlement_time lebih lambat
  **bukan bukti dana berbeda**. Mismatch otoritatif saat ini =
  karantina manual tanpa retry (audit60-p0 §1.7), termasuk status
  otoritatif yang sudah maju melewati callback (mis. callback pending/
  expire, status otoritatif PAID) — dana sah bisa terdampar.
- **Risiko material:** uang yang sama dapat melunasi target kedua
  (duplikasi/salah pelunasan, P0), atau dana sah terdampar di karantina
  tanpa jalur rekonsiliasi otomatis yang aman (kehilangan, P0).
- **Perbaikan minimum:** tabrakan klaim spent lintas kanal →
  karantina, kecuali ada kaitan transaksi independen yang membuktikan
  dana berbeda (mis. `transaction_id` otoritatif yang belum pernah
  spent dan terikat binding invoice ini); timestamp saja tidak pernah
  cukup. State machine monoton: status otoritatif yang lebih maju
  (PAID) merekonsiliasi callback basi pending/expire dengan aman tepat
  sekali, bukan karantina permanen; status mundur tidak membatalkan
  PAID. Sekalian klarifikasi EXPIRED sesuai auditor: bedakan
  retirement kode QRIS (deadline D36) dari invoice provider berbinding
  immutable; dana terverifikasi sesudah deadline tetap **terlihat** di
  karantina manual, tidak ditolak diam-diam — owner mengonfirmasi
  semantik ini sebelum perilaku diubah.
- **Acceptance:** harness kedua billing: dana sama dengan
  settlement_time lebih lambat → karantina nol kredit kedua;
  `transaction_id` hilang → karantina; `transaction_id` sama di dua
  order → karantina; pending/expire basi vs PAID otoritatif → settle
  tepat sekali; PAID lalu expire basi → tetap PAID; dana EXPIRED
  sesudah deadline → baris karantina terlihat + pelepasan manual
  berbukti tepat sekali.
- **Status: FAIL** (desain pengecualian timestamp), kasus monoton/
  sesudah-deadline **NOT RUN** sebagai acceptance di atas.

### B3 — P1: retry worker benar-benar terjadwal dan terlihat terminalnya

- **Bukti:** retry queue durable + worker CLI ada, crash sesudah
  fetch/commit aman tepat satu kredit (harness H2/H3/H5), tetapi
  "worker belum dijadwalkan cron"; tanpa worker settlement tertahan
  menunggu redelivery provider atau worker manual (audit60-p0 §1.7,
  §6.3). Auditor audit60 menandai P1. Nama env juga belum tunggal:
  audit59 memakai `PAYLIST_MIDTRANS_STATUS_API_KEY`, audit60
  `PAYLIST_MIDTRANS_SERVER_KEY`.
- **Risiko material:** fungsi inti "callback gagal verifikasi sesaat →
  pulih sendiri" belum ada di runtime; antrean durable tanpa
  penjadwal adalah pelunasan tertahan tanpa batas (menghalangi MVP).
  Nama env ganda berisiko salah konfigurasi yang mengkarantina semua
  callback secara diam-diam.
- **Perbaikan minimum:** jadwalkan worker yang sudah ada lewat
  cron/supervisor yang sudah dipakai billing (bounded, satu instance
  efektif), klaim atomik/lease dengan pemulihan lease kedaluwarsa,
  backoff yang sudah ada, status terminal `quarantined` terlihat
  operator (antrean/ringkasan, tanpa mengubah D35), network tetap di
  luar lock DB (sudah terbukti K3). Satu nama env kanonis
  terdokumentasi; nama lama ditolak/diperingatkan eksplisit di probe
  konfigurasi, bukan diam-diam diabaikan.
- **Acceptance:** dua worker konkuren atas baris sama → tepat satu
  kredit; worker mati di tengah lease → baris pulih dan selesai tepat
  sekali; response-loss + redelivery provider → tepat satu kredit;
  sesudah maks percobaan baris `quarantined` terlihat; probe config
  dengan nama env lama memberi peringatan/penolakan eksplisit.
- **Status:** worker **PASS** harness; penjadwalan/lease konkuren
  **NOT RUN**; nama env **FAIL** (belum tunggal).

### B4 — P1: E2E kandidat terautentikasi ujung-ke-ujung (production terkendali)

- **Bukti:** E2E notify terautentikasi NOT RUN (negatif GET 405 / POST
  tanpa secret 401 saja), simulasi browser checkout sesi + token Snap
  NOT RUN, bukti Status API masih mock loopback (audit60 §5,
  audit60-p0 §5, audit59 §1). Regresi kanonis 639/0 + 503/0 dan harness
  mock membuktikan logika, bukan integrasi kandidat rilis.
- **Risiko material:** alur inti MVP (checkout → binding → callback →
  Status API → pelunasan tepat sekali; listener → notify terautentikasi
  → matching) belum pernah terbukti sebagai satu rangkaian pada
  kandidat yang akan dirilis. Kegagalan integrasi material baru akan
  ketahuan di pelanggan.
- **Perbaikan minimum:** satu E2E terkendali per billing di environment
  eksplisit B1 (production diizinkan directive): sesi login uji →
  checkout → binding lahir sebelum token → verifikasi Status API atas
  transaksi nyata yang sudah ada (read-only) atau transaksi terkendali
  milik owner tanpa transaksi finansial tidak disengaja → callback/
  redelivery duplikat → tepat satu kredit; notify positif
  terautentikasi dengan kredensial uji terisolasi → event tercatat dan
  ter-matching/terkarantina sesuai bukti waktunya. Catat skema respons
  Status API apa adanya; field yang belum terverifikasi tidak
  dijadikan wajib.
- **Acceptance:** bukti per billing: binding sebelum token, nominal/
  identitas/status cocok otoritatif, duplikat tanpa kredit kedua,
  notify positif diterima dan notify tanpa secret tetap 401, antrean
  akhir bersih dari fixture. Sesudah perubahan B1–B3/B5, satu run
  regresi kanonis final pada kandidat beku (manifest + raw log) —
  run 639/503 audit60 tidak dipakai ulang untuk kandidat yang berubah.
- **Status: NOT RUN** (bukan FAIL logika; bukti integrasi belum ada).

### B5 — P1: bukti perangkat Android + dedupe minimum (D34/D17)

- **Bukti:** unit D34 tests=43/0 PASS dan hash APK sama
  audit53/58/59, tetapi instal/UI di ZTE BLOCKED (perangkat tidak
  terhubung), D17 response-loss NOT RUN, provenance hanya postTime OS,
  `dedupe_key = pkg|postTime|amount|hashCode32(combined.take(40))`
  berisiko event dobel saat repost +60 detik dan tabrakan prefix/
  hash 32-bit, label device editable, secret rute bukan identitas
  device/event (audit60 §4, audit60-network-android §3). Mayoritas log
  QRIS staging historis tanpa `notif_time` (deV2 1628/1781, warganet
  2994/3105; audit59 §1) — belum terbukti APK kini mengirim
  `notif_time` yang parseable, dan tanpa itu semua event masuk
  karantina operator (audit58 §1, audit59 §1).
- **Risiko material:** mata rantai pertama alur inti belum terbukti di
  perangkat target; dedupe lemah = event dobel/tabrak = risiko
  duplikasi atau kehilangan; `notif_time` tak terbukti = auto-settle
  tidak berfungsi dan MVP jadi manual semua.
- **Perbaikan minimum:** (a) hubungkan ZTE uji, instal APK
  hash-terverifikasi, buktikan antrean durable bertahan restart/
  preserve queue, label/ekspor teredaksi, dan `notif_time` dari APK
  kini parseable serta dibedakan dari waktu provider; (b) event ID
  stabil per notifikasi + digest penuh menggantikan
  hashCode32/prefix-40 (perubahan kecil, lalu unit + hash APK baru
  dicatat); (c) D17 response-loss: respons hilang sesudah server
  menerima → retry device → dedupe server → tepat satu event/kredit.
  Enrollment per-device + tanda tangan Keystore penuh **tidak**
  dituntut untuk MVP (lihat backlog): tanda tangan mengautentikasi
  device, bukan dana, dan risiko pemalsuan dibatasi secret rute +
  karantina temporal/klaim spent sisi server pada pilot satu device.
- **Acceptance:** bukti di ZTE: instal hash cocok, event uji masuk
  antrean, restart device/app tidak menghilangkan antrean, repost
  notifikasi sama tidak membuat event kedua, dua pembayaran nominal
  sama yang berbeda tidak tertabrak dedupe, response-loss tepat
  sekali, ekspor teredaksi. Tidak dipasang ke perangkat lain, tanpa
  replay/live.
- **Status: BLOCKED/NOT RUN** (perangkat absen); unit **PASS**;
  dedupe saat ini **FAIL** terhadap acceptance di atas.

### B6 — P0: jalur produksi — containment B terverifikasi **atau** port kandidat; first-delivery tertutup

- **Bukti:** produksi kedua billing masih perilaku audit55 tanpa klaim
  per-event durable, binding event-ke-tagihan immutable, dan
  eligibilitas waktu-lahir kandidat; retarget rematch R1/R2 terbuka
  (audit58 §4). Gate B baru terpasang di staging default OFF; paket
  eksekusi menunggu otorisasi owner per billing; B tidak menutup
  first-delivery tertunda (audit60-p0 §3). Rollback B yang tertulis
  (matikan env/kembalikan `.bak`) menghidupkan lagi risiko R1/R2.
- **Risiko material:** selama produksi belum berubah, salah/duplikasi
  pelunasan lewat rematch adalah risiko hidup, bukan hipotesis
  staging. Directive scope-reset tidak mengotorisasi deploy, jadi
  blocker ini hanya bisa ditutup dengan keputusan owner per billing.
- **Perbaikan minimum (pilih satu jalan terpendek):**
  (a) eksekusi containment B per billing persis paket audit60-p0 §3 —
  preflight read-only paritas berkas/fungsi produksi (termasuk
  sweep/cron rematch produksi), backup `.bak` luar webroot, verifikasi
  `getenv` terbaca di **SAPI web** lewat fixture rematch terkendali,
  SLA karantina disepakati; rollback hanya ke pause/manual atas
  keputusan owner, tidak otomatis membuka rematch; **atau**
  (b) lewati B dan port kandidat penuh (B1–B5 selesai + B4 hijau)
  langsung per billing dengan preflight classifier tabrakan
  (audit58 §2) dan smoke jalur pengguna. Pada kedua jalan,
  first-delivery hanya tertutup struktural oleh matcher kandidat
  (eligibilitas waktu-lahir + karantina temporal); selama B berjalan
  tanpa port, mitigasi interim daftar periksa harian + larangan kode
  baru nominal sama dengan event `logged` lama tetap wajib dan
  dinyatakan residual, bukan tertutup.
- **Acceptance:** per billing: bukti gate/port aktif di SAPI web
  (fixture rematch terkendali → karantina nol kredit, force-match
  berbukti tepat sekali, notify pertama + callback tidak terblokir),
  hash berkas sebelum/sesudah, antrean karantina awal tercatat,
  rencana pause/manual tertulis. Tanpa bukti SAPI web, gate tidak
  dinyatakan aktif.
- **Status:** staging **PASS**; produksi **NOT RUN**; first-delivery
  di produksi **FAIL/terbuka** sampai port kandidat.

## 3) Backlog pasca-MVP eksplisit (bukan alasan HOLD)

Dinilai proporsional terhadap directive; urutan = prioritas saran,
bukan gate.

1. **C3/C1/C2 backup** — C3 57 berkas terbaca user lokal (644/664/775)
   + mount rw ke container produksi; induk C1/C2 777 risiko rename
   (audit60 §4). Bukti yang ada tidak menyatakan isi berkas memuat
   secret, jadi ini bukan kebocoran kritis terbukti yang menggate MVP;
   tetapi perbaikan minimumnya murah dan disarankan dikerjakan
   bersamaan jendela B6: opsi A ketatkan permission di tempat
   (700/600) + verifikasi digest sama. Pemindahan penuh, cabut mount
   rw, dan induk root-only C1/C2 = eksekusi terpisah owner.
2. **KPI representatif** — kohort bersih 60/60 bukan estimasi produksi
   (audit60 §3). Pasca-MVP/pilot: penyebut = semua pembayaran sah
   berbeda yang masuk, laporkan fraksi eligible dan sukses kondisional
   terpisah, stratifikasi delayed/duplicate/missing-time, SLA review
   manusia ≤24 jam diukur nyata. Target ≥95%/≤5% tidak dipakai
   menahan rilis sebelum ada data representatif.
3. **Provenance Android penuh** — enrollment per-device, tanda tangan
   Keystore, capture terstruktur waktu provider vs postTime, penolakan
   clock skew di client (desain audit60-network-android §3). Sesudah
   B5; tanda tangan mengautentikasi device, bukan dana.
4. **D36 caller wiring** — seed binding tenant dari konfigurasi billing
   terautentikasi lalu wiring 18/9 berkas pembuat invoice by-ID, uji
   semua creator aktif + penolakan lintas-tenant di caller nyata
   (audit60 §3). Sampai itu EXPIRED tanpa snapshot karantina
   fail-closed dan held (warganet 1, deV2 2) dilepas manual berbukti.
5. **158 klaim + 4 tabrakan fixture** — provenance FAIL dipertahankan;
   investigasi backup read-only hanya sesudah sumber+jendela
   disepakati owner, atau terima FAIL sebagai residual permanen
   tertulis (audit58 §2). Rekonsiliasi 4 tabrakan per baris berbukti
   independen; classifier-nya tetap dipakai sebagai preflight B6.
   Keduanya staging, tidak menggate dana produksi.
6. **Fence min=2 + least privilege steady-state** — tutup inventaris
   writer gen2 (52/40 belum), pasang peran migrasi/runtime/lama pada
   kredensial nyata, uji manual/checkout/cron pada min=2, keputusan
   aktivasi per billing (audit60 §3). Mengaktifkan sekarang justru
   menolak penulis sah. D19 rotasi tetap owner.
7. **Network staging 172.30 + sink identity** — migrasi dihentikan
   dengan benar: rehearsal FAIL host/gateway 2/11 karena FORWARD saja
   tidak melindungi INPUT host; lanjut hanya dengan prearm deny
   INPUT/FORWARD + IPv6, identitas sink HTTP positif terautentikasi,
   rollback terpin, tanpa restart daemon (audit60 §4). Staging tetap
   di egress deny-default yang terverifikasi. Endpoint identitas sink
   live (FAIL `http=000` audit59) ikut di sini.
8. **IP statis produksi** — deferred keputusan 9; risiko tabrakan IP
   saat restart daemon ditangani aturan yang ada (restart hanya atas
   perintah eksplisit), bukan gate MVP.
9. **Tripay** — tetap DEFERRED di luar MVP, D30 REJECTED; checkout
   legacy belum terwire dan callback-nya karantina fail-closed
   (audit58 §1). Syarat rilis hanya konfigurasi: kanal Tripay tidak
   ditawarkan ke pelanggan pada rilis MVP agar tidak ada pembayaran
   terdampar; wiring + validasi server = pekerjaan pasca-MVP bila
   kanal dihidupkan lagi. Kanal Snap `enabled_payments` dibatasi
   seperlunya di konfigurasi B1/B4, bukan proyek terpisah.
10. **Lain-lain** — verifikasi kebijakan D35 nyata (deV2 `enabled=1`
    NO-OP/fenced; alert tetap disabled, visibilitas antrean lewat B3);
    kebijakan retensi residu fixture append-only staging; exhaustion
    tombstone jangka panjang; beban operator karantina QRIS dipantau
    dari data pilot (butir 2), bukan ditebak dari log historis.
    Dashboard/riwayat/ekspor sesuai lingkup MVP tidak dinilai bundle
    audit58–60; bila termasuk lingkup rilis, buktinya dicari di luar
    bundle ini, bukan dianggap PASS/FAIL dari dokumen ini.

## 4) Ringkasan PASS / FAIL / NOT RUN

| Klaim | Status | Alasan material |
|---|---|---|
| Temporal fallback `received_at` + 600 detik dihapus, binding checkout immutable | PASS (staging) | Harness 34/0 + 35/0, immutability 11/0×2 (audit58 §1) |
| Callback Midtrans otoritatif wajib semua transisi, `paid_at` payload diabaikan | PASS (mock) | Harness 36/0 + 34/0 audit60; integrasi nyata = B4 |
| Checkout env UNSET | FAIL | Token production implisit, settlement karantina (B1) |
| Pengecualian settlement_time lintas kanal | FAIL | Timestamp bukan bukti dana berbeda (B2) |
| Retry queue durable + worker CLI | PASS (harness) | Crash/recovery tepat satu kredit H2/H3/H5 |
| Penjadwalan worker + lease konkuren | NOT RUN | Tanpa penjadwal pelunasan tertahan (B3) |
| E2E terautentikasi kandidat | NOT RUN | Integrasi inti belum terbukti rangkaian penuh (B4) |
| Unit Android D34 | PASS | tests=43/0, hash APK konsisten |
| Instal/UI ZTE, D17, dedupe stabil | BLOCKED/NOT RUN/FAIL | Perangkat absen; hashCode32 prefix-40 (B5) |
| Containment B staging | PASS | Gate titik bersama, C1–C3 hijau |
| Containment B/port produksi, first-delivery | NOT RUN / FAIL terbuka | Risiko rematch hidup di produksi (B6) |
| EXPIRED staging E1–E4, D36 fungsi 36/0, fence fixture 24/0, D35 negatif 3/3 | PASS (staging) | Caller/fence steady-state = backlog |
| KPI 60/60 | PASS kohort sintetis, FAIL sebagai estimasi produksi | Backlog pengukuran representatif |
| Regresi kanonis 639/0 + 503/0 | PASS kandidat audit60 | Wajib rerun final sesudah B1–B5 mengubah kandidat |
| Network 172.30, sink HTTP live, 158 klaim, C3 permission | FAIL/NOT RUN | Semua backlog §3, bukan gate |

## 5) Rekomendasi

**HOLD — tetapi sempit dan beralasan material:** rilis belum
direkomendasikan hanya karena B1–B6. B1, B2, dan B6 adalah risiko
kehilangan/salah/duplikasi pelunasan yang nyata (P0); B3–B5 adalah
fungsi inti yang belum terbukti bekerja sebagai rangkaian (P1
penghalang MVP). Seluruh butir §3 — network 172.30, C1/C2/C3, fence,
158 klaim, KPI representatif, D36 caller, sink, IP statis, Tripay,
sandbox — **dikeluarkan dari gate** dan tidak boleh lagi menahan rilis.

Jalur terpendek: B1+B2 (perbaikan kode kecil) → B3 (jadwalkan worker
yang sudah ada) → B5 (ZTE terhubung + dedupe minimum) → B4 (E2E
production terkendali + regresi final kandidat beku) → keputusan owner
B6 per billing (B terverifikasi atau port langsung). Sesudah B1–B6
berbukti hijau, rekomendasikan **RELEASE APPROVED** kepada owner tanpa
menunggu backlog §3; merge/deploy/pilot tetap butuh otorisasi owner
tersendiri sesuai directive.
