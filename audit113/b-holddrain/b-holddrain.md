# Audit113-B — Rencana hold/drain staging-only reversibel + verifikasi #11

Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Basis: re-audit `review-7955780911.txt` poin 3–4, audit111-B
`b-exit.md` (#11/#12, GO2/GO3), audit107 `target-identity.md`,
konfirmasi owner 22 Des 2026. Leg ini **hanya rencana +
verifikasi non-mutating**. Nol eksekusi hold/drain, nol mutasi
staging/produksi, nol curl ke endpoint pengubah state, nol
publish. Produksi yang berjalan (callback Midtrans
`warga.netter.my.id`, listener g57 ke `warga.netter.my.id` /
`bill.netterhome.net`, settlement otomatis warganet) **tidak
disentuh rencana ini sama sekali**.

## 1. Fakta terpin (bukan asumsi baru)

| Item | Fakta | Sumber |
|---|---|---|
| Hostname staging | `dev2.netter.my.id` → deV2, `warganet.netter.my.id` → staging Warganet (dari memori owner) | konfirmasi owner #4 |
| NAT / direct-origin / hold | **Belum ada** (owner konfirmasi); rekomendasi hold Cloudflare/tunnel + drain + tutup direct-origin **disetujui owner**, eksekusi GO terpisah | konfirmasi owner #4 |
| deV2 (stbjkt) | container `deV2` `0.0.0.0:4600->80`, DB efektif `deV2-db-iso` MariaDB 11.4.14 via `172.20.0.1:3307`, egress terisolasi iptables, worker cron tiap menit AKTIF (pending 0 saat probe 20 Des), INPUT policy ACCEPT, ingress tunnel UNKNOWN (cloudflared token mode) | audit107 §1 |
| WG staging (laptopgrt2) | container `warganet-staging` `0.0.0.0:3110->80`, MariaDB 11.8.9 host `:3306`, STAGING-FW `:3110` hanya loopback/docker/LAN tertentu/tailscale CGNAT, worker cron tertahan fence fail-closed (bukan drain terencana), ingress tunnel UNKNOWN | audit107 §2 |
| Checkout staging | OFF kedua staging (`PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0`, fail-closed) | audit107 |
| Callback Midtrans terdaftar | `https://warga.netter.my.id/payment/status-handler.php`, sama untuk warganet + v2New; otomatis = warganet, v2New manual klik pelunasan saat email Midtrans; retry aktif; custody keys owner | konfirmasi owner #3 |
| DNS probe leg ini | Resolver sandbox memberi fake-IP `198.18.x.x` untuk keempat hostname — **bukan bukti** ingress/DNS publik, tidak dipakai | probe 22 Des |

Konsekuensi penting: callback Midtrans yang terdaftar menunjuk
**produksi warganet**, bukan staging. Jadi hold staging tidak
boleh dan tidak perlu menyentuh `warga.netter.my.id` /
`bill.netterhome.net`; yang di-hold hanya ingress staging
`dev2.netter.my.id` + `warganet.netter.my.id` dan direct-origin
`:4600` (stbjkt) / `:3110`+`:3306` (laptopgrt2). Bila verifikasi
§3 menemukan hostname staging ternyata menunjuk layanan
produksi, **hard stop** — rencana batal, bukan diteruskan.

## 2. Verifikasi #11 callback mapping + retry horizon (non-mutating)

### 2.1 Mapping callback → merchant/billing: BELUM terbukti benar

Alamat sama bukan bukti tujuan benar (re-audit poin 3). Yang
terbukti dari salinan lokal handler warganet
(`~/workspace/warganet-payment/status-handler.php`, 11 Nov 2026,
**belum terverifikasi identik dengan yang live**):

- Handler memuat satu `serverKey` dari DB warganet, memverifikasi
  notifikasi via SDK Midtrans (`new Notification()`), memetakan
  settlement/capture-accept → PAID, pending/challenge → PENDING,
  deny/expire/cancel → DENY/EXPIRED/CANCEL.
- Order dicari di tabel `payment` warganet berdasarkan `idtrx =
  order_id` (baris terbaru); gross_amount < tagihan ditolak;
  klaim PAID atomik `WHERE status <> 'PAID'` (idempoten terhadap
  notifikasi ganda).
- **Tidak ada diskriminator merchant/billing** di handler ini:
  tidak ada cabang berdasarkan merchant_id, prefix order, atau
  server key kedua. Maka callback v2New yang masuk ke URL ini
  hanya bisa berakhir salah satu dari: (a) signature gagal karena
  server key merchant v2New ≠ warganet → notifikasi ditolak SDK;
  (b) order_id v2New tidak ditemukan di `payment` warganet →
  `error_log` + `exit` **tanpa kode HTTP non-2xx** = ACK 200
  untuk callback yang dibuang; atau (c) tabrakan order_id dengan
  baris warganet → risiko kredit ke billing salah (mitigasi
  parsial: cek gross_amount ≥ tagihan baris itu).
- Jalur v2New yang dinyatakan owner adalah manual (klik
  pelunasan saat email Midtrans). Email adalah **alert, bukan
  bukti bayar**: pelunasan manual wajib memverifikasi status
  otoritatif (Midtrans Status API / dashboard merchant v2New),
  nominal, akun/order tujuan, dan idempotensi (cek belum PAID /
  belum terkredit sebelum klik) — checklist §2.3.

Status #11 sesudah leg ini: custody + retry-aktif diterima
sebagai fakta owner; **mapping callback→merchant/billing tetap
UNKNOWN/BLOCKED** sampai salah satu bukti non-mutating berikut
diberikan owner (tanpa keys): screenshot/ekspor teredaksi
pengaturan Payment Notification URL per merchant (warganet dan
v2New terpisah, nama merchant terlihat), atau pernyataan owner
bahwa kedua merchant memang satu akun Midtrans yang sama
sehingga satu server key sah untuk keduanya + konvensi prefix
order_id per billing. Tanpa itu jangan klaim mapping benar.
Checkout tetap OFF; tidak ada uji callback live di leg ini.

### 2.2 Retry horizon Midtrans: pendek dan tidak konsisten antar-dokumen

Dokumen resmi Midtrans (diakses 22 Des 2026,
`docs.midtrans.com/reference/best-practices-to-handle-notification`
dan `.../handle-notifications`) tidak sepakat satu sama lain:

- 2xx = sukses, **tidak ada retry**. 301/302/303 = tidak ada
  retry. 500 = retry 1×. 400/404 = retry 2×. 503 = retry 4×.
  Kegagalan lain = retry maks 5×.
- Interval: satu halaman menyebut 2, 10, 30, 90, 210 menit
  (horizon total ≈5,7 jam); halaman lain menyebut interval
  1 menit (horizon ≈5 menit).

Kesimpulan operasional yang aman: **jangan mengandalkan horizon
retry lebih dari hitungan menit**. Hold yang membalas 2xx/3xx
ke callback = callback hilang permanen. Hold harus membalas
**503** (retry 4×) atau memutus koneksi (kegagalan lain, maks
5×), dan jendela hold/cutover yang menyentuh jalur callback
mana pun wajib diakhiri rekonsiliasi Status API untuk order
yang dibuat selama jendela, bukan mengandalkan retry. Untuk
hold staging leg ini callback produksi tidak disentuh, jadi
retry horizon hanya relevan bila kelak hold diterapkan ke jalur
produksi (di luar rencana ini, GO terpisah).

Catatan ACK-discard yang sudah ada: handler lokal di atas
membalas 200 (exit polos) untuk order tak ditemukan dan nominal
kurang. Itu perilaku produksi eksisting, di luar scope leg ini,
dicatat sebagai residual #11: callback v2New ke handler
warganet bisa ter-ACK lalu dibuang tanpa retry. Perbaikannya
(kode non-2xx / park durabel) adalah perubahan produksi —
butuh GO tersendiri, tidak dikerjakan/dijanjikan di sini.

### 2.3 Checklist pelunasan manual v2New (pengganti bukti email)

1. Dari email hanya ambil order_id; jangan klik dari email saja.
2. Cek status otoritatif di dashboard/Status API merchant
   v2New: `transaction_status` settlement/capture-accept,
   `gross_amount` = tagihan + fee kanal yang sah, order milik
   pelanggan v2New yang benar.
3. Cek idempotensi di billing v2New: proforma belum PAID, belum
   ada pemasukan untuk order itu; bila sudah PAID → berhenti,
   catat duplikat, jangan kredit kedua.
4. Klik pelunasan sekali; verifikasi sesudahnya tepat satu
   kredit/status PAID/struk; catat order_id + waktu + operator.

## 3. Rencana hold/drain staging-only (untuk otorisasi terbatas §5)

Prinsip: reversibel penuh, ter-tag, timeboxed, fail-closed.
Hold = ingress staging membalas **503 + `Retry-After`** untuk
semua request eksternal (bukan 2xx, bukan redirect, bukan 404);
tidak ada callback/notify yang di-ACK lalu dibuang. Urutan
tidak bisa dilompati; gagal di langkah mana pun → rollback §4,
hold dipertahankan sampai owner memutuskan bila rollback pun
gagal (park, bukan improvisasi).

### Fase 0 — Preflight read-only (tanpa otorisasi eksekusi)

1. Inventaris ingress aktual kedua hostname staging dari
   dashboard/API Cloudflare (ekspor teredaksi: hostname →
   tunnel → service lokal; tanpa token): buktikan
   `dev2.netter.my.id` → stbjkt `:4600` dan
   `warganet.netter.my.id` → laptopgrt2 `:3110`, dan tidak ada
   hostname produksi (`warga`, `bill`, `wa`, `wawarga`) di
   tunnel/rule yang akan diubah. Ambigu/produksi → hard stop.
2. Inventaris direct-origin: listen + firewall aktual
   stbjkt `:4600`/`:3306`/`:3307`, laptopgrt2 `:3110`/`:3306`
   (ss + iptables-save teredaksi), NAT/port-forward router bila
   ada (pernyataan owner: belum ada — verifikasi, bukan asumsi).
3. Baseline in-flight: hitungan antrean kedua staging
   (effect_outbox pending/attempts, cb-retry pending,
   manual_review), processlist DB, log worker 15 menit terakhir,
   checkout OFF segar, `release_enabled=false`. Catat angka
   persis sebagai baseline drain.
4. Snapshot konfigurasi yang akan diubah (ingress tunnel JSON,
   ruleset firewall) ke berkas bertimestamp di luar webroot +
   hash; ini bahan rollback. Tanpa snapshot terbaca → jangan
   lanjut.

### Fase 1 — Pasang hold ingress staging

5. Di Cloudflare, khusus dua hostname staging: arahkan ingress
   ke hold-responder lokal yang membalas 503 + `Retry-After: 120`
   untuk semua path/method, atau rule WAF/transform setara yang
   membalas 503. Dilarang: redirect 301/302/303 (membunuh
   retry), 404/400 (retry hanya 2×), 500 (1×), halaman 200.
   Hostname produksi tidak diubah; buktikan dengan diff ekspor
   sebelum/sesudah bahwa hanya dua hostname staging berubah.
6. Verifikasi eksternal dari luar LAN/tunnel: request ke kedua
   hostname staging = 503; request kontrol ke hostname produksi
   tetap perilaku normal (hanya GET halaman publik yang sudah
   dikenal aman, bukan endpoint state). 503 tidak terbukti →
   rollback.

### Fase 2 — Tutup direct-origin staging

7. stbjkt: batasi `:4600` hanya dari cloudflared lokal/
   loopback (iptables ter-tag `AUDIT113-HOLD`), tolak NEW dari
   LAN/internet; `:3307` tetap hanya gateway docker seperti
   sekarang; jangan sentuh `:3306` produksi v2New dan container
   `v2New :4660`.
8. laptopgrt2: persempit STAGING-FW `:3110` selama hold hanya
   loopback + jalur tunnel (cabut sementara allow LAN), dan
   batasi `:3306` hanya subnet staging/loopback; jangan sentuh
   container produksi lain di box itu.
9. Verifikasi direct-origin dari host lain di LAN: koneksi ke
   `:4600`/`:3110` staging ditolak/timeout, sedangkan layanan
   produksi tetangga tetap hidup (cek listen/log, bukan mutasi).

### Fase 3 — Drain in-flight

10. Hentikan pengambilan kerja baru worker staging secara
    terkendali (pause cron effect/cb-retry/watchdog kedua
    staging dengan penanda; worker kandidat Paylist tetap OFF).
    WG yang tertahan fence: catat keadaan fence apa adanya,
    jangan clear fence sebagai bagian drain.
11. Tunggu in-flight selesai: processlist tanpa transaksi
    aplikasi staging aktif, hitungan antrean stabil dua kali
    cek berjarak ≥2 menit, attempts tidak bergerak, tidak ada
    sesi HTTP staging established selain probe sendiri.
    Antrean tidak harus kosong — yang wajib: **berhenti bergerak
    dan durabel** (baris pending tetap di DB, tidak dihapus,
    tidak di-ACK). Pending yang tersisa dicatat jumlahnya untuk
    resume sesudah rollback/cutover.
12. Durabilitas antrean: buktikan pending effect/cb-retry
    tersimpan di DB staging (bukan memori proses) dengan
    hitungan sebelum/sesudah restart terkendali **hanya bila**
    owner mengizinkan restart di otorisasi §5; tanpa izin itu,
    cukup bukti skema+hitungan dan statusnya dinyatakan
    sebagian. Antrean g57 (produksi) tidak disentuh; custody
    antrean bersih fakta owner 22 Des tetap berlaku apa adanya.

### Fase 4 — Bukti hold/drain (demonstrasi sebelum GO2)

13. Matriks bukti: (a) eksternal → staging 503; (b) direct LAN
    → staging ditolak; (c) produksi kontrol normal; (d) antrean
    stabil + attempts diam; (e) checkout OFF; (f) diff config
    hanya dua hostname + rule ter-tag. Semua PASS → hold/drain
    staging **terdemonstrasi**; satu FAIL → rollback §4 dan
    status tetap BLOCKED.
14. Hold dipertahankan hanya selama jendela yang diotorisasi;
    lewat batas waktu tanpa keputusan owner → rollback otomatis
    ke keadaan sebelum Fase 1 (kecuali owner memperpanjang
    eksplisit). Demonstrasi ini bukan GO2 cutover dan bukan
    izin menyentuh produksi.

## 4. Rollback

1. Pulihkan ingress dua hostname staging dari snapshot Fase 0
   (hash cocok), hapus hanya rule firewall ter-tag
   `AUDIT113-HOLD`, pulihkan cron worker staging seperti
   baseline (termasuk membiarkan fence WG apa adanya).
2. Verifikasi: hostname staging kembali perilaku baseline,
   direct-origin kembali baseline, worker jalan, antrean
   pending yang tertahan mulai bergerak/terproses tepat sekali
   (cek attempts + tidak ada kredit ganda pada hitungan
   agregat), produksi tidak berubah selama seluruh jendela.
3. Rollback gagal/ambigu → hold dipertahankan (fail-closed),
   keadaan parsial dinyatakan eksplisit per hostname/box,
   berhenti dan minta keputusan owner. Tidak pernah rollback
   dengan membuka direct-origin lebih lebar dari baseline, dan
   tidak pernah membalas 2xx untuk mengosongkan antrean.

## 5. Otorisasi terbatas yang diminta (belum diminta/diberikan)

Sesudah Fase 0 selesai dan buktinya diserahkan, bentuk GO yang
sah misalnya: *"GO demonstrasi hold/drain staging audit113-B,
jendela [tanggal/jam–jam WIB], hanya `dev2.netter.my.id` +
`warganet.netter.my.id`, direct-origin `:4600` stbjkt +
`:3110`/`:3306` laptopgrt2, pause cron worker staging,
[restart terkendali antrean: ya/tidak], rollback otomatis
lewat jendela; produksi/checkout/release tetap OFF/tidak
disentuh."* Persetujuan rekomendasi owner 22 Des, jawaban fakta
#11, atau diam **bukan** otorisasi ini. GO2 cutover config dan
GO3 staging apply tetap terpisah sesudah demonstrasi lulus.

## 6. Residual jujur

- Ingress tunnel aktual kedua hostname staging: **UNKNOWN**
  (token mode, belum ekspor dashboard) — Fase 0 wajib.
- Mapping callback Midtrans per merchant: **UNKNOWN/BLOCKED**
  (§2.1); ACK-200-discard handler eksisting dicatat, tidak
  diperbaiki leg ini.
- Retry horizon: dokumen Midtrans tidak konsisten; asumsi aman
  hitungan menit (§2.2).
- Hold/drain aktual: **NOT RUN**; rencana ini belum dieksekusi
  dan tidak membuktikan apa pun tentang keadaan live selain
  fakta terpin §1.
- Nol mutasi, nol publish pada leg ini.
