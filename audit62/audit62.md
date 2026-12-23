# Audit62 final — B4 HTTP PASS/APK BLOCKED, containment B produksi PASS, HOLD sempit kaki APK

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD /
NO-GO — HOLD sempit hanya kaki APK B4.** Keputusan owner PR #8
7724819196 dijalankan tiga pekerja: A (rerun B4 + ZTE), B
(containment B produksi), C (freeze + regresi final + targeted +
bundle final ini). Hasil material: B6 tertutup containment B
produksi kedua billing, B4 kaki HTTP PASS terautentikasi, regresi
final deV2 503/0 dan warganet 638/1 (satu FAIL lingkungan sisa
container job exited, §4), targeted kedua billing hijau. Yang
belum tertutup material hanya **kaki APK listener ZTE B4
(BLOCKED)** dan D17 NOT RUN, jadi rekomendasi jujur adalah
**HOLD sempit kaki APK — bukan RELEASE APPROVED** (§6). Tanpa
merge, port penuh, pilot, capture, replay, atau kirim live dalam
audit62; produksi hanya diubah containment B atas otorisasi owner
tersebut. B14 dan CAPTURE_TO_ROOM_READY tetap false. Tripay tetap
DEFERRED di luar MVP, D19 owner. Log 918/919/920 lestari
`logged`, `amount=NULL`, `applied_at=NULL` di semua probe
staging dan produksi audit62.

Berkas bundle: `audit62.md` (ini),
`audit62-containment-b-produksi.md` (pekerja B),
`audit62-regresi-final.md` (pekerja C). Artefak lokal:
`audit62-rerun-a/logs/`, `audit62-work-b/`, `audit62-final-c/`.

## 1) Matriks closure B1–B6

| Butir | Status audit62 final | Bukti / alasan |
|---|---|---|
| B1 env Midtrans eksplisit, checkout fail-closed | **PASS** staging | Kedua staging `PAYLIST_MIDTRANS_ENV=production` + `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` terbaca SAPI web (probe dihapus, 404 sesudahnya); checkout deV2 POST → 503 tanpa baris baru, warganet checkout 200 "Midtrans tidak tersedia" binding 0→0. Env production untuk Status API tidak menghidupkan checkout |
| B1 fee VA 4.440, gross = binding = fee | **PASS** unit staging | Unit fee **13 PASS / 0 FAIL** kedua billing (VA bank_transfer/echannel 4.440, QRIS/GoPay 0, unknown null fail-closed, override env). Gross nyata warganet = tagihan + 4.440 persis |
| B1 Status API production read-only | **PASS** warganet; v2New **NONAKTIF / di luar scope MVP** | Warganet settlement nyata: HTTP 200, `transaction_status=settlement`, order/merchant cocok DB, signature valid, gross delta tepat fee, tanpa POST/token/tulisan DB. Kanal Midtrans v2New nonaktif dan di luar scope MVP; bukan PASS, bukan FAIL B1 |
| B2 timestamp bukan bukti beda; linkage+waktu; monoton; EXPIRED sesudah deadline | **PASS** staging | Harness A61D rerun targeted audit62 final **24/0 kedua billing** pada kandidat beku yang sama |
| B3 retry worker terjadwal + lease atomik + env kanonis | **PASS** staging | A61D 24/0 + harness audit60 **34/0 warganet, 36/0 deV2** rerun hari ini; cron `cb-retry` ACK-OK berulang, antrean retry kosong |
| B4 E2E terautentikasi + dedupe + regresi final | **HTTP PASS / APK BLOCKED**; regresi deV2 **503/0 PASS**, warganet **638/1 FAIL lingkungan** | §3–§4. B4 bukan PASS penuh |
| B5 instal D34 ZTE label/ekspor; D17; provenance | **PASS sebatas audit61**; D17 **NOT RUN**; provenance **FAIL → backlog** | Probe ZTE rerun: antrean 3 item (1 evidence hold attempts=100 + 2 heartbeat pending), 2 route publik HTTPS aktif, poster tidak dijalankan, tanpa replay/unhold/kirim |
| B6 containment B / port kandidat produksi + first-delivery | **PASS containment B kedua billing**; residual first-delivery tertunda **tetap terbuka** | §5 + `audit62-containment-b-produksi.md`. Port penuh kandidat tidak dilakukan dan tidak diotorisasi |

## 2) Env, fee, Status API (pekerja A, bundle awal)

- **Env production kedua staging, checkout OFF — PASS.** SAPI web
  warganet staging (laptopgrt2) dan deV2 (stbjkt) membaca
  `PAYLIST_MIDTRANS_ENV=production`,
  `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0`, test mode UNSET; probe
  web dihapus terverifikasi 404. Worker CLI membaca env sama,
  server key dari DB (tidak dicetak), antrean retry kosong.
  Checkout tertahan: deV2 POST → 503 tanpa payment/binding baru;
  warganet 200 Midtrans tidak tersedia, opsi QRIS tetap ada,
  binding 0→0. Token Snap nyata tidak dibuat.
- **Fee VA 4.440 — PASS unit 13/0 kedua billing.** VA
  (bank_transfer, echannel) 4.440; QRIS/GoPay 0; metode tak
  dikenal null fail-closed; override env valid dihormati,
  invalid ditolak null.
- **Status API warganet — PASS read-only.** Settlement nyata:
  HTTP 200, `transaction_status=settlement`,
  `payment_type=bank_transfer`, order/merchant cocok, signature
  valid, `gross_amount` tepat tagihan + 4.440. Percobaan pertama
  404-dalam-200 ditangani fail-closed. Tanpa POST/token/tulisan.
- **v2New Midtrans NONAKTIF, di luar scope MVP.** Menghidupkannya
  butuh keputusan owner tersendiri + verifikasi Status API-nya.

## 3) B4 rerun — HTTP PASS, kaki APK BLOCKED (pekerja A)

Tunnel laptopgrt2 pulih (**PASS**) dan pembersihan sisa B4
warganet staging selesai (**PASS**): notify dipulihkan ke hash
basis `5fa5302d…` marker route uji 0, `php -l` bersih, mode 644,
fixture lama 999962001–003 + payment dihapus, route 0 baris,
secret-file absen, smoke root 302 / notify GET 405 / POST tanpa
secret 401, 918/919/920 lestari. Pencabutan deV2 sudah selesai di
bundle awal dengan cara sama.

**B4 HTTP fixture warganet staging — PASS** (route uji
terisolasi terikat scope fixture, secret-file 600 dihapus akhir
run): auth negatif tanpa/salah secret **401**, scope
amount/device/dedupe lain **403**, payment fixture matched PAID
pemasukan **tepat 1** (masa 0→30, poin 10), duplikat idempoten
tanpa kredit kedua, response-loss (koneksi diputus sesudah
upstream 200) retry **tepat 1** event/kredit, cross-tenant nol
kredit (`test_route_outside_fixture`, tetap `logged`), revoke
kembali **401** termasuk sesudah scrub hash, pencabutan bersih:
route 0 baris, fixture/payment/pemasukan/log A62 dihapus,
918/919/920 lestari, smoke 405/401/302. Residu jujur: **3 baris
`allocation_generations` append-only inert** bertanda fixture
tidak dapat dan tidak dihapus. Run HTTP pertama yang terkarantina
temporal (ledger generasi kosong, nol kredit) dicatat di log
rerun dan dibersihkan; run penentu adalah run kedua di atas.

**Kaki APK listener ZTE — BLOCKED, tidak dijalankan.** Probe
read-only: ZTE terhubung, listener v2.3 hidup, **2 route existing
aktif** yang match paket poster/shell, antrean 3 item termasuk
**2 heartbeat pending** yang berisiko replay dan 1 evidence hold
attempts=100. Notifikasi fixture apa pun pasti terkirim live ke
route existing itu; tanpa otorisasi owner atas metode isolasi
(mis. route uji terpisah + penonaktifan sementara route existing
+ penanganan antrean pending), kaki APK tidak dapat dilatih
tanpa kirim live/replay. D17 **NOT RUN**. Jadi **B4 = HTTP PASS /
APK BLOCKED, bukan PASS penuh.**

## 4) Freeze + regresi final + targeted (pekerja C)

Rincian + hash manifest/raw log di `audit62-regresi-final.md`.
Suite kanonis 63 berkas assertion tidak diubah, kandidat beku
sama kedua billing (hash awal = hash freeze akhir, pin
match/apply cocok live), angka audit60 tidak dipakai ulang.

- **deV2: 503 PASS / 0 FAIL** (170+108+100+70+11+44).
- **Warganet: 638 PASS / 1 FAIL** (179+97+132+82+62+43+43/1).
  Run 1 warganet FAIL lingkungan karena fence container kotor
  sisa watchdog job exited sejak 13:00 WIB (setiap flush job
  `FENCE-REFUSED rc=126`); sesudah clear-verify operator
  isolasi+rekonsiliasi terbukti, run 2 hijau kecuali satu FAIL
  `tidak ada sisa job container` akibat container job exited
  pra-run yang masih ada di `docker ps -a` dan tidak dihapus
  tanpa izin per item. Gap wrapper fence host
  (host-absent+container-aktif tidak punya jalur clear) dicatat
  sebagai temuan operasional di berkas regresi.
- **Targeted:** A61D **24/0 kedua billing**, harness audit60
  **34/0 warganet + 36/0 deV2**, smoke notify 405/401, 918/919/
  920 utuh, per-row nonfixture identik, antrean awal=akhir.

## 5) B6 containment B produksi — PASS kedua billing (pekerja B)

Rincian di `audit62-containment-b-produksi.md`. Urutan
**Warganet dulu lalu v2New**, gate **hardcoded** aktif (bukan
env), backup luar webroot `audit62b-20261215` di kedua host
sebelum ubah, bukti **SAPI web `apache2handler`** karantina nol
kredit di kedua billing, pelepasan manual berbukti **tepat
sekali** (panggilan kedua tanpa kredit kedua), fixture sintetis
dibersihkan penuh, antrean akhir 0, **SLA peninjauan/pelepasan
berbukti <=24 jam**, rollback pause/manual (jangan buka ulang
rematch rentan, jangan restore .bak audit55; eskalasi owner,
forward-fix), smoke akhir bersih (root 302, login 200, notify
GET 405, POST tanpa secret 401), 918/919/920 lestari di kedua
produksi. **Residual first-delivery tertunda tetap terbuka**:
notify event pertama + callback tidak diubah containment B;
itu bukan tertutup B dan dinyatakan apa adanya.

## 6) Rekomendasi dan keputusan owner yang dibutuhkan

**HOLD sempit kaki APK — bukan RELEASE APPROVED.** Alasan
material tunggal: B4 belum tertutup penuh karena kaki APK
listener BLOCKED (D17 NOT RUN menyertainya), ditambah satu FAIL
lingkungan regresi warganet yang penyebabnya terbukti bukan
kandidat tetapi tetap FAIL sampai container job exited itu
dibersihkan atas izin per item dan containment suite rerun
hijau. B1, B2, B3 PASS staging; B6 tertutup containment B
produksi dengan residual first-delivery terbuka; B5 PASS sebatas
instal/label/ekspor dengan provenance backlog pasca-MVP yang
tidak menahan rilis.

Alternatif RELEASE dengan fungsi terdampak dinonaktifkan
dinilai dan **tidak direkomendasikan**: fungsi terdampak adalah
capture notifikasi APK itu sendiri, jalur utama QRIS dinamis;
menonaktifkannya berarti rilis tanpa auto-settle QRIS dan hanya
mengandalkan karantina + pelepasan manual containment B, yang
mengubah karakter MVP dan membebani operator — itu keputusan
produk owner, bukan jalan pintas audit. Bila owner tetap memilih
itu, syarat minimumnya: listener dinonaktifkan terverifikasi,
SLA pelepasan manual <=24 jam berjalan, dan kaki APK tetap
dicatat BLOCKED, bukan PASS.

Keputusan owner yang dibutuhkan, berurutan:

1. **Metode isolasi kaki APK ZTE**: izinkan metode persisnya
   (route uji terisolasi, penonaktifan sementara 2 route
   existing, penanganan 2 heartbeat pending + evidence hold
   tanpa replay/kirim live), atau terima HOLD sempit ini.
2. Izin per item menghapus container job exited
   `paylist-job-8248-6950f7` di laptopgrt2 lalu rerun containment
   warganet agar regresi final 639/0 bersih, atau terima 638/1
   lingkungan apa adanya.
3. Sesudah kaki APK hijau (atau owner memilih RELEASE terbatas
   di atas secara tertulis), barulah RELEASE APPROVED
   direkomendasikan; merge/port penuh/pilot/capture tetap butuh
   otorisasi owner tersendiri. Residual first-delivery dan
   provenance tetap backlog terbuka yang dinyatakan, bukan
   prasyarat yang disembunyikan.

Mohon **re-audit independen** atas bundle final audit62 ini:
periksa matriks B1–B6, kejujuran B4 HTTP PASS/APK BLOCKED,
bukti containment B produksi + residual first-delivery, regresi
638/1 + 503/0 termasuk run 1 FAIL fence dan gap wrapper-nya,
dan nilai apakah HOLD sempit kaki APK memang proporsional —
tanpa menghidupkan backlog pasca-MVP sebagai prasyarat rilis.
