# Audit66 — B4 emulator Android bersih API 28: **FAIL (matching/ledger) — kaki APK terbukti jalan, auto-settle terkarantina temporal karena `notif_time` APK berfraksi detik ditolak parser staging**

**Tanggal:** 15 Desember 2026, 18:56–19:36 WIB. **Dasar:** keputusan
owner PR #8 7733962305 + audit independen 7733908250 (emulator
bersih terisolasi API 28, prioritas CI existing, alternatif lokal
KVM/profil baru). **Hasil: B4 FAIL, bukan BLOCKED dan bukan PASS.**
Emulator lokal KVM di laptopgrt2 berhasil dibuat bersih dan seluruh
rantai poster → listener nyata → enqueue durable offline → restart
proses → HTTP terautentikasi → dedupe/retry/response-loss terbukti
jalan dengan APK kandidat persis. Yang **gagal** adalah ujungnya:
kedua fixture payment masuk karantina temporal (`logged`,
`applied_at=NULL`, payment tetap UNPAID, pemasukan 0) karena APK
mengirim `notif_time` ISO-8601 berfraksi detik
(`2026-12-15T12:26:48.454Z`, `Instant.ofEpochMilli(...).toString()`)
sedangkan parser temporal staging
(`paylist_a58_parse_notif_ts`, `payment/kode_unik_alloc.php`
SHA256 `de17092b…`) hanya menerima detik utuh tanpa fraksi.
`apply_note` log 9101 persis: "karantina temporal: urutan temporal
tak pasti: notif_time tidak valid: waktu event tidak terbukti
(payment 8511)". Ini ketidakcocokan nyata APK kandidat
`bec746a5…` ↔ matcher staging kandidat, bukan artefak emulator:
klien HTTP audit62 lolos karena mengirim `notif_time` tanpa fraksi.
**Port kandidat TIDAK boleh jalan**; B4 belum PASS, first-delivery
P0 justru terbukti material di jalur APK asli. Tanpa merge PR #9,
tanpa replay/kirim live/charge, antrean/route ZTE/Aquos tidak
disentuh, 918/919/920 lestari, fixture+route uji dicabut dan
dibersihkan, notify staging dipulihkan ke hash basis. B14 dan
CAPTURE_TO_ROOM_READY tetap false, checkout tetap OFF.

Log mentah teredaksi: `audit66-work/logs/` (probe, boot, guest,
staging, cleanup); skrip di `audit66-work/`. Secret uji tidak pernah
dicetak, berkasnya dihapus terverifikasi.

## 1) Ketersediaan read-only (sebelum mutasi)

- **CI existing:** workflow emulator API 28 ada di salinan
  `src/.github/workflows/android-ci.yml` (job instrumented +
  process-death, `reactivecircus/android-emulator-runner@v2`,
  api-level 28, target default, x86_64, pixel_4), tetapi itu milik
  branch phase-1.3/src dan membangun APK dari source + menjalankan
  `connectedDebugAndroidTest`. Workflow cabang kandidat
  (`mvp-p1/.github/workflows/android-ci.yml`, legacy) **tidak punya
  job emulator sama sekali**. Memakai CI untuk uji ini berarti
  workflow baru + APK biner `bec746a5…` harus masuk repo + secret
  fixture staging harus masuk GitHub + endpoint staging laptopgrt2
  harus terekspos ke runner publik — melanggar syarat deny egress
  produksi/isolasi dan butuh otorisasi tersendiri. Karena itu jalur
  alternatif yang disetujui owner (emulator lokal KVM) yang dipakai;
  CI existing dinilai **tidak layak untuk E2E fixture ini** apa
  adanya.
- **laptopgrt2:** Celeron N3350 2 core, RAM total 1.837 MB
  (tersedia ±1.066 MB saat probe), swap 1.910 MB, disk bebas 263 GB,
  `/dev/kvm` ada + flag `vmx`, accel-check "KVM (version 12) is
  installed and usable". SDK `/opt/android-sdk` hanya
  platform-tools 37.0.3, build-tools 34/35, platform 34/35,
  cmdline-tools — **tanpa paket emulator, tanpa system-images,
  tanpa AVD**. Java Temurin 17 ada di `/usr/lib/jvm` (tidak di PATH
  root). Egress ke dl.google.com hidup (HEAD 200). Container
  staging warganet/paylist/shnet/iqra Up.
- **VM Muse:** tanpa `/dev/kvm`, RAM tersedia ±1 GB — tidak layak.
- **APK kandidat:** tidak ada di workspace VM; ketemu persis di
  laptopgrt2 `/home/warganet/paylist-a53-test/app/build/outputs/apk/debug/app-debug.apk`,
  SHA256
  `bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`,
  2.685.784 byte, `com.netter.paylist` v2.3 versionCode 4,
  minSdk 28 targetSdk 34. Signer (apksigner build-tools 34):
  `CN=Android Debug, O=Android, C=US`, sertifikat SHA-256
  `08631f0a3af8c1086eec5fb6ccbda5a03d0ecb7d4c0f11f2c33db6f2e20b5c93`.
  Poster `com.netter.poster` `/home/warganet/poster.apk` SHA256
  `798073f1cffb6d7c35f85a237061cbf316ab51eba5e88d5cd7d6ea178fe2d262`,
  signer sama persis. Tidak ada build ulang.

## 2) Instans bersih terisolasi yang dibuat

- Emulator 37.3.10.0 + `system-images;android-28;default;x86_64`
  dipasang ke SDK terisolasi `/root/audit66-sdk` (3,5 GB; `/opt`
  tidak diubah, hanya platform-tools disalin masuk). Dependensi
  sistem yang kurang dipasang via apt: libpulse0, libnss3, libdrm2,
  libxkbcommon0, libxkbfile1, libgl1/libegl1 dan kawan-kawannya
  (rc=0, tanpa restart layanan).
- AVD `audit66-api28` dibuat manual (avdmanager cmdline-tools lama
  tidak membaca SDK terisolasi): guest RAM 1024 MB, 1 core, heap
  192, data 2048 MB, swiftshader_indirect, headless, `-wipe-data`,
  tanpa snapshot. Dijalankan dalam systemd scope terbatas:
  `MemoryMax=1400M`, `MemorySwapMax=900M`, `CPUQuota=160%`,
  **`IPAddressDeny=any` + `IPAddressAllow=127.0.0.0/8`** — egress
  qemu hanya loopback host, jadi produksi/internet tertolak secara
  independen dari konfigurasi route. Bukti: guest `ping 8.8.8.8`
  100% loss; guest hanya bisa ke host `10.0.2.2`.
- Boot selesai 439 detik (19:11:16→19:18:33 WIB), Android 9 /
  API 28, model "Android SDK built for x86_64". Beban host puncak:
  scope 961 MB RAM + 793 MB swap, load 5,58, RAM tersedia host
  terendah ±132 MB — berat tetapi staging tetap Up sepanjang run
  dan host pulih sesudah emulator dimatikan (tersedia 1.151 MB).
- APK kandidat + poster dipasang; `base.apk` di guest di-hash
  ulang: **`bec746a5…` persis**. Antrean awal kosong, belum pernah
  ada route: prefs ditulis sebelum app pertama jalan
  (`seeded=true` supaya seed route produksi v2New tidak muncul),
  satu-satunya route = `https://10.0.2.2:3443/paylist/notify.php`
  paket `[com.netter.poster]`, device label `a66-fixture-emu`.
  APK hanya mengirim ke URL HTTPS, jadi endpoint staging
  `127.0.0.1:3110` diekspos ke guest lewat proxy TLS lokal host
  (sertifikat SAN IP 10.0.2.2, CA uji 2 hari dipasang ke trust
  store guest via bind-mount cacerts; proxy mengunci tujuan ke
  `127.0.0.1:3110` dan membuang respons pertama amount fixture2
  untuk response-loss). MainActivity tidak pernah diluncurkan
  (menghindari heartbeat/seed); listener diaktifkan via
  `cmd notification allow_listener` dan terbukti live di
  `dumpsys notification`.

## 3) Fixture staging terisolasi (pola audit62, diadaptasi APK)

- Notify warganet-staging: basis `5fa5302d…` diverifikasi,
  backup `.bak` 600 di luar webroot
  (`backup-audit66-20261215/`), versi uji `bdc05ccc…` dipasang
  atomik mode 644 (adaptasi audit62: scope `device=a66-fixture-emu`,
  dedupe prefix `com.netter.poster|`, nominal persis, heartbeat
  fixture-scoped dijawab tanpa insert), `php -l` bersih, GET 405.
- Fixture: pelanggan 999966001–003 kontak kosong, payment
  8511/8512/8513 UNPAID, expected 99.593 / 98.498 / 97.402,
  ledger generasi alokasi kemarin, route uji id 3 kedaluwarsa +2
  jam, secret acak 64 hex hanya hash di DB, berkas secret 600.
  `paylist_config` 1 baris tidak disentuh. Probe awal: log total
  3.110, 918/919/920 `logged`/NULL/NULL, effect outbox 0, alert
  outbox 38 (pra-ada).
- **Auth negatif HTTP: PASS.** Tanpa secret 401, secret salah 401,
  nominal lain 403, device lain 403, dedupe lain 403 — nol baris
  log fixture sesudahnya.

## 4) Rangkaian E2E dan hasilnya

1. **Offline enqueue durable: PASS.** Airplane on (ping host
   unreachable), poster Rp99.593 → listener menangkap, antrean
   1 item `chain` attempts=1, dedupe
   `com.netter.poster|1797337608454|99593|51196500`, error
   ConnectException ke 10.0.2.2:3443, staging belum menerima apa
   pun.
2. **Restart proses: PASS.** `am force-stop` (pid hilang), antrean
   tetap 1 item utuh di prefs. Listener di-rebind; pindai ulang
   otomatis mengenali notifikasi yang sama tanpa menggandakan
   antrean (attempts naik ke 3 saat jaringan belum pulih).
   Catatan jujur: jaringan guest tidak langsung pulih sesudah
   airplane off (route default hilang); pulih sesudah
   `svc wifi/data enable` + broadcast ulang, ping 10.0.2.2 OK.
   Flush dipaksa lewat `cmd jobscheduler run -f … 4101` (job
   persisted RetryJobService memang terdaftar, backoff 30 detik,
   constraint VALIDATED yang tidak terpenuhi di jaringan emulator
   terisolasi — pemaksaan job adalah intervensi operator, dicatat
   apa adanya).
3. **HTTP terautentikasi: PASS; matching/ledger tepat sekali:
   FAIL.** POST lewat proxy TLS upstream 200, log 9101 tercatat
   sekali, antrean guest kosong — tetapi `match_status=logged`,
   `applied_at=NULL`, payment 8511 tetap UNPAID, pemasukan 0,
   masa 0, poin 0. Akar masalah §pembuka: `notif_time` APK
   berfraksi detik ditolak parser temporal staging → karantina
   temporal. App membaca jawaban `logged` sebagai "semua rute
   menjawab logged" dan menyelesaikan item — pembayaran parkir di
   log server untuk tinjauan operator, tidak hilang, tetapi tidak
   auto-settle.
4. **Duplikat/retry: PASS mekanik, kredit tetap 0.** Poster ulang
   nominal sama (dedupe baru) → log 9102 `logged`, tanpa kredit
   kedua. Replay HTTP dedupe persis → 200 `duplicate:true`,
   status tersimpan `logged`, log total tidak berubah.
5. **Response-loss (D17 jalur APK): PASS mekanik, kredit 0
   mengikuti akar masalah yang sama.** Scope digeser ke fixture2
   Rp98.498, proxy meneruskan POST (upstream 200, log 9104) lalu
   membuang respons; guest mencatat IOException unexpected end of
   stream, item tetap antre attempts=1; retry job mengirim dedupe
   sama, server menjawab duplikat, antrean kosong, tepat 1 baris
   log untuk fixture2, payment 8512 tetap UNPAID pemasukan 0.
   (ID log 9103 terlewat tanpa baris fixture — celah auto-increment
   di luar fixture, log total tetap konsisten 3.110→3.113.)
6. **Revoke + cleanup: PASS.** Route dicabut → POST secret yang
   sama 401; hash di-scrub; fixture/payment/pelanggan/log A66
   dihapus (route 0 baris, log total kembali 3.110, 918/919/920
   utuh); notify dipulihkan persis `5fa5302d…` marker uji 0,
   smoke root 302 / GET 405 / POST tanpa secret 401; secret dan
   snapshot prefs dihapus; proxy+emulator dimatikan; AVD dan kunci
   TLS uji dihapus (prefs guest memuat secret route yang sudah
   dicabut). Residu jujur: 3 baris `paylist_allocation_generations`
   append-only fixture tertinggal (pola audit62), SDK terisolasi
   3,5 GB + skrip/log di `/root/audit66*` laptopgrt2 untuk rerun,
   paket apt dependensi emulator, direktori backup staging.
   ZTE `320326522265` dan Aquos `VGOLHMA041407645` hanya terlihat
   di daftar ADB; tidak ada perintah ke kedua serial itu.

## 5) Matriks penilaian

| Butir | Nilai | Dasar |
|---|---|---|
| CI emulator existing untuk E2E ini | **FAIL / tidak layak apa adanya** | §1: job API 28 hanya di branch src, bangun APK sendiri, butuh secret+ekspos staging |
| Emulator lokal KVM bersih API 28 | **PASS** | §2: boot 439 dtk, scope terbatas, deny egress loopback terbukti |
| APK kandidat persis + signer | **PASS** | §1–§2: `bec746a5…` di host dan guest, signer `08631f0a…` |
| Antrean bersih, tanpa route produksi | **PASS** | §2: seeded=true, 1 route fixture HTTPS lokal |
| Listener nyata → enqueue durable offline | **PASS** | §4.1 |
| Restart proses, antrean selamat | **PASS** | §4.2 |
| HTTP terautentikasi ke staging fixture | **PASS** | §4.3: upstream 200, log sekali |
| Matching/ledger tepat sekali (auto-settle) | **FAIL** | §4.3: karantina temporal, UNPAID, pemasukan 0 |
| Duplikat/retry idempoten | **PASS** (tanpa kredit) | §4.4 |
| Auth negatif + scope + revoke | **PASS** | §3, §4.6: 401/403, revoke 401 |
| Response-loss retry tepat 1 log | **PASS** mekanik; kredit **FAIL** | §4.5 |
| 918/919/920 lestari; ZTE/Aquos tak disentuh | **PASS** | §4.6, cleanup probe |
| Tanpa merge/replay/kirim live/charge | **PASS** | Seluruh run staging fixture lokal |

## 6) Kesimpulan dan yang dibutuhkan

**B4 FAIL.** Emulator bukan lagi penahan: instans bersih terbukti
bisa dibuat dan dipakai ulang (SDK terisolasi tertinggal di
laptopgrt2, boot ±7,5 menit, RAM host sangat ketat tetapi staging
selamat). Penahan sekarang adalah cacat integrasi nyata yang
selama ini tertutup klien HTTP audit62: **APK kandidat dan parser
temporal staging tidak sepakat soal format `notif_time`**, sehingga
setiap pembayaran asli dari APK ini akan terkarantina temporal dan
tidak auto-settle — persis residual first-delivery P0, kini
terbukti di jalur APK, bukan hipotesis.

Perbaikan butuh keputusan owner/auditor, tidak dijalankan di sini
karena mengubah kandidat beku:

1. **Server (disarankan, APK tetap `bec746a5…`):** parser
   `paylist_a58_parse_notif_ts` menerima fraksi detik ISO-8601
   (`.454Z`, juga offset), dengan regression test format APK persis
   + harness temporal B2 diulang + freeze manifest baru. Berlaku
   untuk kedua billing (parser yang sama di deV2).
2. Atau APK memformat `notif_time` tanpa fraksi — APK baru, hash
   baru, provenance/install ulang, lebih besar biayanya.

Sesudah perbaikan terpasang di staging, ulangi persis rangkaian
audit66 ini (skrip tertinggal di `audit66-work/` + `/root/audit66*`);
syarat lulusnya payment PAID tepat sekali, pemasukan tepat 1,
duplikat/response-loss tanpa kredit kedua. Sampai itu PASS, port
kandidat (Warganet dulu lalu v2New, checkout OFF) tetap **tidak
boleh jalan** dan rekomendasi tetap HOLD — sekarang dengan alasan
FAIL terbukti, bukan BLOCKED perangkat.
