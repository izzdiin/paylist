# Audit65 — A Aquos BLOCKED antrean tidak kosong + 2 route existing aktif, B persiapan port selesai tanpa eksekusi, port tidak jalan, HOLD sempit kaki APK B4

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD /
NO-GO — HOLD sempit hanya kaki APK B4, bukan RELEASE APPROVED.**
Audit65 menjalankan keputusan owner sesudah audit64: Aquos
dinyalakan dan dicolok USB ke laptopgrt2, port kandidat disetujui
bersyarat hanya sesudah B4 kaki APK PASS (PR #8 7728732773).
Hasilnya: (A) **BLOCKED sebelum mutasi apa pun** — Aquos kini
terdeteksi dan listener aktif, tetapi antreannya berisi 4 item
pending dan 2 route existing ENABLED yang sama dengan route ZTE
audit63, jadi syarat bersih/terisolasi gagal terbukti (§2);
(B) **persiapan port selesai tanpa eksekusi** — manifest hash
kandidat, checklist preflight/paritas caller, containment +
checkout OFF, backup luar webroot + rollback pause/manual,
invarian/smoke, dan celah sebelum eksekusi tercatat (§3); port
kandidat **TIDAK dijalankan** karena syarat B4 APK PASS belum
terpenuhi (§4). B4 tetap **HTTP PASS / APK BLOCKED**, D17 tetap
**NOT RUN**. Tanpa merge, port, pilot, capture, replay, fixture,
route uji, atau kirim live dalam audit65; produksi/staging tidak
diubah pekerjaan ini dan containment B produksi kedua billing
tetap berlaku, residual first-delivery P0 tetap terbuka. B14 dan
CAPTURE_TO_ROOM_READY tetap false. Tripay tetap DEFERRED di luar
MVP, D19 owner. Log 918/919/920 lestari.

Berkas bundle: `audit65.md` (ini), `audit65-aquos.md` (pekerja A,
probe Aquos read-only), `audit65-port-prep.md` (pekerja B,
persiapan port tanpa eksekusi). Artefak lokal teredaksi:
`audit65-work/` — tidak diterbitkan.

## 1) Matriks closure B1–B6

| Butir | Status audit65 | Bukti / alasan |
|---|---|---|
| B1 env Midtrans eksplisit, checkout fail-closed; fee VA 4.440; Status API production read-only | **PASS** staging (audit62, tidak berubah) | Env production + checkout OFF kedua staging, fee VA selaras, Status API warganet read-only PASS; kanal Midtrans v2New NONAKTIF di luar scope MVP |
| B2 timestamp bukan bukti beda; linkage+waktu; monoton; EXPIRED sesudah deadline | **PASS** staging (audit62) | Harness A61D 24/0 kedua billing pada kandidat beku |
| B3 retry worker terjadwal + lease atomik + env kanonis | **PASS** staging (audit62) | A61D 24/0 + harness audit60 34/0 warganet, 36/0 deV2 |
| B4 E2E terautentikasi + dedupe + regresi final | **HTTP PASS / APK BLOCKED**; regresi agregat **639/0 provenance campuran** audit63, deV2 **503/0** audit62, keduanya tidak diulang | Kaki APK: ZTE BLOCKED audit63, Aquos BLOCKED audit64 (tak terjangkau) dan audit65 (antrean/route kotor, §2); E2E listener, duplikat/retry, auth negatif **NOT RUN** mengikuti BLOCKED; B4 bukan PASS penuh |
| B5 instal D34 ZTE label/ekspor; D17; provenance | **PASS sebatas audit61**; D17 **NOT RUN**; provenance **FAIL → backlog** | Tidak berubah audit65 |
| B6 containment B / port kandidat produksi + first-delivery | **PASS containment B kedua billing** (audit62, tetap berlaku); persiapan port **selesai tanpa eksekusi** (§3); **port kandidat TIDAK dijalankan**; residual first-delivery **tetap terbuka (P0)** | §3–§4; syarat port B4 APK PASS belum terpenuhi |

Satu-satunya penahan material yang tersisa adalah kaki APK B4
(BLOCKED) beserta D17 NOT RUN. Persiapan port (§3) adalah
checklist kesiapan, **bukan** bukti port dan tidak mengubah
matriks di atas.

## 2) A — Aquos BLOCKED sebelum mutasi apa pun

Rincian di `audit65-aquos.md`. Probe read-only 15 Des
18:29:56 dan 18:30:11 WIB via SSH laptopgrt2, ADB serial Aquos:

- **Aquos terdeteksi persis seperti diharapkan: PASS.** Serial
  `VGOLHMA041407645`, model `SH-C02`, Android 9, status `device`,
  USB 1-1. ZTE 9047 serial `320326522265` juga terlihat di daftar
  ADB yang sama — tidak ada perintah ADB apa pun ke serial ZTE,
  ZTE tidak disentuh sama sekali.
- **Listener Paylist aktif: PASS.**
  `enabled_notification_listeners` memuat
  `com.netter.paylist/.PaylistListenerService`,
  `listener_connected=true` sejak 2026-12-15 18:26:06 WIB, proses
  jalan, poster `com.netter.poster` terpasang. APK terpasang
  `com.netter.paylist` v2.3 (versionCode 4), SHA256 base.apk
  `5cf5e386b974168f74eea3151c79a354b18208775acd9397d42f1b26d104c78a`
  — **berbeda** dari APK sumber di box/ZTE audit63
  (`bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`);
  kesesuaian sumber↔APK Aquos tidak dibuktikan dan tidak diklaim.
- **Antrean kosong/terisolasi: FAIL / BLOCKED.** Antrean berisi
  **4 item pending**: 2 `chain` payment poster (Rp101.618
  attempts=81; Rp100.950 attempts=65) terikat 2 route existing,
  plus 2 `single` heartbeat (masing-masing attempts=2) terikat
  masing-masing route. `queue`/`routes` byte-identik di kedua
  probe; yang berubah hanya `log_entries` dan
  `listener_last_event_at`, aktivitas alami aplikasi.
- **Route existing/produksi tidak aktif: FAIL / BLOCKED.** Kedua
  route **ENABLED** https `notify.php`, id-hash `c2597ca54f09`
  dan `15aca3775f52`, host-hash sama persis dengan 2 route
  existing ZTE audit63 — ini route existing yang sama, bukan
  route uji staging terisolasi. Sender tidak quiesce:
  `retry_heartbeat_pending=true` (request_version 406 >
  ack_version 404), job persisted `RetryJobService` ID 4101,
  alarm heartbeat tercatat, listener terhubung, wifi hidup.
- Karena flush tidak selektif dan lifecycle APK terpasang ini
  menghapus permanen item `single` pada route nonaktif/hilang
  (perbaikan Sender.kt audit64 masih PR draft #9, belum
  terpasang di Aquos), pekerjaan **berhenti BLOCKED sebelum
  mutasi apa pun**: tidak ada route dinonaktifkan/diubah/dibuat,
  tidak ada kredensial uji, poster, fixture, outbound
  deny/airplane, replay, kirim live, atau charge. Route uji
  staging terisolasi, E2E listener→enqueue→HTTP
  terautentikasi→matching/ledger, duplikat/retry idempoten, auth
  negatif, dan pencabutan kredensial/pemulihan konfigurasi:
  **NOT RUN / BLOCKED** mengikuti penghentian ini — tidak diklaim
  dari ingatan.
- **Staging tidak disentuh**, log 918/919/920 lestari apa adanya.
  Tanpa merge/port/pilot/capture; B14/CAPTURE tetap false.

Jadi kaki APK B4 tetap **BLOCKED**, kali ini bukan karena
perangkat tak terjangkau (audit64) melainkan karena Aquos
ternyata **bukan instans bersih**: antrean dan route-nya sama
kotornya dengan ZTE audit63, bahkan antreannya lebih banyak
(4 item berbanding 1 chain + 2 heartbeat di ZTE). Guard tidak
diakali, ZTE tidak dipakai sebagai pengganti.

## 3) B — Persiapan port selesai tanpa eksekusi

Rincian di `audit65-port-prep.md`. Statusnya **PERSIAPAN SAJA —
port TIDAK dijalankan, produksi/staging tidak dimutasi**:

- **Manifest hash kandidat staging** (freeze audit62) tercatat
  per berkas untuk warganet staging dan deV2 staging, termasuk
  tambahan dari log deploy audit62 yang provenance-nya berbeda.
  Notify versi uji B4 sudah dicabut/dipulihkan ke hash freeze —
  jangan port versi uji. Wajib probe ulang satu manifest utuh
  sebelum port; angka persiapan adalah acuan beku, bukan bukti
  keadaan staging hari eksekusi.
- **Hash produksi saat ini** (containment B audit62) tercatat
  sebagai acuan preflight dari salinan lokal; wajib verifikasi
  live sebelum port, selisih apa pun = berhenti + lapor.
- **Checklist preflight + paritas caller** per billing
  berurutan: gerbang B4 APK PASS + otorisasi owner eksplisit per
  billing, single-writer/fence, probe manifest + hash produksi,
  snapshot antrean dan 918/919/920, env SAPI web
  (`PAYLIST_MIDTRANS_ENV=production`,
  `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0`, checkout tetap OFF),
  paritas skema DB staging↔produksi + migrasi idempoten
  terverifikasi sebelum kode aktif, `php -l`/mode/owner/OPcache
  web; inventaris caller rematch/checkout legacy diulang dengan
  grep di produksi, jendela cron dihindari.
- **Containment dipertahankan + checkout OFF:** port tidak boleh
  diam-diam mematikan containment — putuskan tertulis sebelum
  eksekusi (hardcode aktif seperti audit62, atau
  `PAYLIST_CONTAINMENT_B=1` + bukti SAPI web + fixture karantina
  nol kredit); `containment_b.php` + `containment_release.php`
  (CLI saja, web 403) dan SLA pelepasan manual berbukti ≤24 jam
  tetap berlaku. Menghidupkan checkout Midtrans adalah
  keputusan owner tersendiri, bukan bagian port.
- **Backup luar webroot + rollback pause/manual:** backup
  sebelum mengubah berkas apa pun mengikuti pola audit62
  (direktori 700, .bak 600, hash sebelum/sesudah), pasang dengan
  rename atomik, verifikasi hash sesudah = manifest persis.
  Rollback = tahan di containment + eskalasi owner +
  forward-fix; dilarang membuka ulang rematch rentan dan
  dilarang restore .bak audit55.
- **Invarian finansial + smoke pasca-port** per billing sebelum
  billing berikutnya disentuh: 918/919/920 lestari persis,
  karantina nol kredit + pelepasan manual tepat sekali, tepat
  sekali tanpa kredit kedua, checkout OFF tanpa
  payment/binding/token baru, smoke root/login/notify/bayar/
  worker-403 + log tanpa fatal baru + bukti SAPI web.
- **Celah yang harus ditutup sebelum eksekusi** dinyatakan apa
  adanya: (1) manifest kandidat belum satu probe utuh
  (`callback_alloc.php`, status-handler callback, checkout
  legacy, berkas containment staging terlewat probe freeze);
  (2) paritas skema produksi belum terbukti di dokumen
  audit62–64, migrasi produksi butuh otorisasi + backup DB
  tersendiri; (3) mekanisme containment hasil port belum
  diputuskan; (4) hash produksi dari salinan lokal, belum probe
  live audit65; (5) D17 NOT RUN dan provenance B5 backlog tidak
  ditutup persiapan ini. Urutan port bila syarat terpenuhi:
  **Warganet dulu, lalu v2New**, checkout Midtrans tetap OFF.

Kesimpulan kesiapan pekerja B: persiapan port + struktur
publish siap sebagai checklist; eksekusi port **BELUM siap**
sampai B4 kaki APK PASS + otorisasi owner per billing + celah
di atas tertutup di preflight hari eksekusi.

## 4) Port kandidat TIDAK dijalankan; containment B tetap berlaku

Port kandidat tidak dijalankan karena syaratnya — B4 kaki APK
PASS — belum terpenuhi: Aquos BLOCKED (§2), dan persiapan port
(§3) bukan pengganti syarat itu. Containment B produksi kedua
billing (audit62) tetap berlaku apa adanya, termasuk SLA
peninjauan/pelepasan manual berbukti <=24 jam dan rollback
pause/manual. Residual **first-delivery P0 tetap terbuka**:
notify event pertama + callback tidak diubah containment B; itu
tidak tertutup persiapan port dan dinyatakan apa adanya.
Produksi tidak diubah pekerjaan audit65 ini.

## 5) Rekomendasi dan keputusan owner yang dibutuhkan

**HOLD sempit kaki APK B4 — bukan RELEASE APPROVED.** Alasan
material tunggal: B4 belum tertutup penuh karena kaki APK
listener BLOCKED secara terbukti tiga kali berturut-turut (ZTE
antrean kotor audit63, Aquos tak terjangkau audit64, Aquos
terjangkau tetapi antrean 4 item + 2 route existing aktif
audit65), D17 NOT RUN menyertainya. B1–B3 PASS staging, B6
tertutup containment B produksi dengan residual first-delivery
terbuka, regresi agregat 639/0 provenance campuran + deV2 503/0
audit62, B5 PASS sebatas instal/label/ekspor dengan provenance
backlog pasca-MVP yang tidak menahan rilis. Persiapan port
selesai sebagai checklist dan menunggu syaratnya; ia tidak
membuka port selama kaki APK belum PASS.

Keputusan owner yang dibutuhkan untuk membuka BLOCKED — pilih
satu:

1. **Perangkat/instans uji bersih sungguhan** tanpa antrean lama
   dan tanpa route existing (mis. instans aplikasi baru yang
   belum pernah dikonfigurasi route), lalu ulangi urutan persis
   dari probe read-only; lanjut route uji terisolasi hanya bila
   antrean kosong/terisolasi terbukti.
2. **Owner bersihkan antrean + route Aquos secara eksplisit**
   (rekonsiliasi/hapus antrean lama dan route existing oleh
   owner lewat aplikasi atas izin spesifik), sesudah itu probe
   ulang membuktikan antrean kosong sebelum route uji dipasang.
   Pekerjaan ini tidak menghapus apa pun tanpa izin spesifik
   itu.
3. **Merge + pasang APK lifecycle PR #9 atas keputusan owner
   tersendiri** (review independen = approval owner + auditor
   yang ditunjuk per PR, MES D3), lalu nilai ulang isolasi —
   tetap tidak otomatis membuka uji selama antrean lama belum
   direkonsiliasi.

Peringatan jujur: jangan akali guard, jangan pakai ZTE, jangan
nonaktifkan route Aquos/ZTE untuk memaksa fixture jalan —
item `single` lama bisa terhapus permanen oleh lifecycle APK
yang terpasang sekarang. Sesudah kaki APK hijau barulah port
kandidat (Warganet dulu lalu v2New, checkout Midtrans tetap
OFF) dan RELEASE APPROVED dapat direkomendasikan;
merge/port/pilot/capture tetap butuh otorisasi owner tersendiri.
Residual first-delivery dan provenance tetap backlog terbuka
yang dinyatakan, bukan prasyarat yang disembunyikan.

Mohon **re-audit independen** atas bundle audit65 ini: periksa
matriks closure B1–B6 §1, bukti BLOCKED Aquos §2 (serial/model
+ listener PASS, antrean 4 item pending 2 chain payment + 2
heartbeat, 2 route ENABLED sama ZTE, hash APK berbeda kandidat,
sender tidak quiesce, berhenti sebelum mutasi, ZTE/staging tak
disentuh, NOT RUN dinyatakan), persiapan port §3 (manifest +
checklist + containment/checkout OFF + backup/rollback +
invarian/smoke + celah §3 dinyatakan, tanpa eksekusi), port
yang tidak dijalankan §4, dan nilai apakah HOLD sempit kaki APK
B4 memang proporsional — tanpa menghidupkan backlog pasca-MVP
sebagai prasyarat rilis.
