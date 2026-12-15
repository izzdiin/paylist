# Audit66 — B4 FAIL material: emulator API 28 bersih membuktikan rantai APK jalan, tetapi matching/ledger terkarantina temporal karena `notif_time` berfraksi detik; persiapan port preflight FAIL/BLOCKED kedua billing; port TIDAK dijalankan; HOLD, bukan RELEASE APPROVED

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD /
NO-GO — HOLD, bukan RELEASE APPROVED.** Audit66 menjalankan
keputusan owner + audit independen sesudah audit65: (A) kaki APK
B4 diuji di **emulator Android bersih API 28** terisolasi di
laptopgrt2 dengan APK kandidat persis; (B) **persiapan port
read-only** diperdalam sampai manifest lengkap + paritas live.
Hasilnya mengubah alasan HOLD dari BLOCKED perangkat menjadi
**FAIL terbukti**: rantai listener → enqueue durable offline →
restart proses → HTTP terautentikasi 200 tepat sekali log →
duplikat/response-loss idempoten **jalan**, tetapi
**matching/ledger GAGAL** — kedua fixture payment masuk
**karantina temporal**, payment tetap **UNPAID**, pemasukan **0**,
karena APK mengirim `notif_time` berfraksi detik
(`Instant.ofEpochMilli(...).toString()`, mis.
`2026-12-15T12:26:48.454Z`) sedangkan parser temporal staging
hanya menerima detik utuh tanpa fraksi. Ini ketidakcocokan nyata
APK kandidat ↔ matcher staging, bukan artefak emulator, dan
persis residual first-delivery P0 kini terbukti material di jalur
APK asli. **Port kandidat TIDAK dijalankan** karena syarat B4
PASS gagal; persiapan port pun **preflight FAIL/BLOCKED kedua
billing** (skema produksi belum paritas, migrasi DB produksi
butuh izin terpisah, mekanisme containment belum diputuskan,
drift berkas bersama belum di-diff). Tanpa merge, port, pilot,
capture, atau replay; containment B produksi kedua billing tetap
berlaku, residual first-delivery P0 tetap terbuka. Checkout tetap
**OFF**, B14 dan CAPTURE_TO_ROOM_READY tetap **false**, Tripay
tetap **DEFERRED** di luar MVP, D19 owner. Log 918/919/920
lestari.

Berkas bundle: `audit66.md` (ini), `audit66-b4.md` (pekerja A,
emulator API 28 bersih), `audit66-port-prep.md` (pekerja B,
persiapan port read-only). Artefak lokal teredaksi:
`audit66-work/` — tidak diterbitkan.

## 1) Matriks closure B1–B6

| Butir | Status audit66 | Bukti / alasan |
|---|---|---|
| B1 env Midtrans eksplisit, checkout fail-closed; fee VA 4.440; Status API production read-only | **PASS** staging (audit62, tidak berubah) | Env production + checkout OFF kedua staging, fee VA selaras, Status API warganet read-only PASS; kanal Midtrans v2New NONAKTIF di luar scope MVP; checkout tetap OFF |
| B2 timestamp bukan bukti beda; linkage+waktu; monoton; EXPIRED sesudah deadline | **PASS sebatas harness staging** (audit62, A61D 24/0); **defect format nyata ditemukan audit66** | Harness temporal lolos dengan `notif_time` detik utuh dari klien HTTP; format APK asli berfraksi detik ditolak parser (§2) — closure B2 tidak boleh diklaim untuk jalur APK sampai parser diperbaiki + regression format APK hijau |
| B3 retry worker terjadwal + lease atomik + env kanonis | **PASS** staging (audit62) | A61D 24/0 + harness audit60 34/0 warganet, 36/0 deV2 |
| B4 E2E terautentikasi + dedupe + regresi final | **FAIL material** (kaki APK emulator bersih); HTTP fixture PASS audit62; regresi agregat 639/0 provenance campuran audit63 + deV2 503/0 audit62 tidak diulang | §2: listener→enqueue offline/restart→HTTP 200 tepat sekali log, duplikat/response-loss idempoten, auth negatif PASS — tetapi matching/ledger gagal karantina temporal, payment UNPAID, pemasukan 0. B4 bukan PASS, bukan lagi BLOCKED |
| B5 instal D34 ZTE label/ekspor; D17; provenance | **PASS sebatas audit61**; D17 **NOT RUN** (response-loss jalur APK mekanik PASS audit66, kredit 0 mengikuti akar masalah yang sama — bukan penutupan D17); provenance **FAIL → backlog** | §2 butir 5; tidak berubah selain itu |
| B6 containment B / port kandidat produksi + first-delivery | **PASS containment B kedua billing** (audit62, tetap berlaku); persiapan port **manifest lengkap, preflight FAIL/BLOCKED kedua billing** (§3); **port kandidat TIDAK dijalankan**; residual first-delivery **tetap terbuka (P0) dan kini terbukti material** | §3–§4; syarat port B4 PASS gagal |

Penahan material sekarang bukan lagi perangkat: emulator bersih
terbukti bisa dibuat dan dipakai ulang. Penahannya adalah cacat
integrasi `notif_time` (§2) ditambah preflight port yang belum
PASS (§3).

## 2) A — B4 emulator API 28 bersih: FAIL matching/ledger

Rincian di `audit66-b4.md`. Dasar: keputusan owner PR #8
7733962305 + audit independen 7733908250.

- **Instans bersih: PASS.** CI existing dinilai tidak layak apa
  adanya untuk E2E fixture ini (job emulator API 28 hanya di
  branch src, membangun APK sendiri, butuh secret fixture +
  ekspos staging ke runner publik). Jalur alternatif yang
  disetujui owner dipakai: emulator lokal KVM di laptopgrt2,
  SDK terisolasi, AVD `audit66-api28` Android 9/API 28
  `-wipe-data` tanpa snapshot, systemd scope terbatas dengan
  `IPAddressDeny=any` + allow loopback saja (egress guest hanya
  ke host; ping 8.8.8.8 100% loss). Boot 439 detik; beban host
  berat tetapi staging tetap Up dan host pulih sesudahnya.
- **APK kandidat persis: PASS.** `com.netter.paylist` v2.3
  versionCode 4, SHA256
  `bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`
  di host dan ter-hash ulang persis di guest (`base.apk`),
  signer Android Debug `08631f0a…`; poster signer sama. Tanpa
  build ulang. Antrean awal kosong, `seeded=true` mencegah seed
  route produksi, satu-satunya route = fixture HTTPS lokal ke
  staging warganet; MainActivity tidak pernah diluncurkan;
  listener diaktifkan dan terbukti live. ZTE/Aquos hanya
  terlihat di daftar ADB, tidak ada perintah ke kedua serial
  itu; antrean/route keduanya tidak disentuh.
- **Listener → enqueue durable offline: PASS.** Airplane on,
  poster Rp99.593 ditangkap listener, antrean 1 item `chain`
  attempts=1, staging belum menerima apa pun.
- **Restart proses: PASS.** `am force-stop`, antrean tetap utuh
  di prefs; listener rebind mengenali notifikasi yang sama
  tanpa menggandakan antrean. Jaringan guest pulih sesudah
  intervensi `svc wifi/data enable`; flush dipaksa lewat
  jobscheduler (job persisted RetryJobService memang terdaftar,
  constraint VALIDATED tak terpenuhi di jaringan terisolasi) —
  intervensi operator dicatat apa adanya.
- **HTTP terautentikasi tepat sekali log: PASS;
  matching/ledger: FAIL.** POST upstream 200, log 9101 tercatat
  sekali, antrean guest kosong — tetapi `match_status=logged`,
  `applied_at=NULL`, payment 8511 tetap **UNPAID**, pemasukan
  **0**, masa 0, poin 0. `apply_note` persis: "karantina
  temporal: urutan temporal tak pasti: notif_time tidak valid:
  waktu event tidak terbukti (payment 8511)". Akar masalah: APK
  mengirim `notif_time` ISO-8601 berfraksi detik
  (`2026-12-15T12:26:48.454Z` dari
  `Instant.ofEpochMilli(...).toString()`), parser temporal
  staging `paylist_a58_parse_notif_ts`
  (`payment/kode_unik_alloc.php` SHA256 `de17092b…`) hanya
  menerima detik utuh tanpa fraksi. Klien HTTP audit62 lolos
  karena mengirim tanpa fraksi — defect ini selama ini tertutup
  klien uji, bukan tidak ada. App membaca jawaban `logged`
  sebagai selesai: pembayaran parkir di log server untuk
  tinjauan operator, tidak hilang, tetapi **tidak auto-settle**.
- **Duplikat/retry idempoten: PASS mekanik, kredit tetap 0.**
  Poster ulang nominal sama → log 9102 `logged` tanpa kredit
  kedua; replay HTTP dedupe persis → 200 `duplicate:true`, log
  total tidak berubah.
- **Response-loss: PASS mekanik, kredit 0 akar masalah sama.**
  Fixture2 Rp98.498: proxy meneruskan POST (upstream 200, log
  9104) lalu membuang respons; guest tetap antre attempts=1;
  retry dedupe sama dijawab duplikat, antrean kosong, tepat 1
  baris log, payment 8512 tetap UNPAID pemasukan 0.
- **Auth negatif + scope + revoke + cleanup: PASS.** Tanpa
  secret/salah 401, nominal/device/dedupe lain 403, nol log
  fixture; route dicabut → 401; fixture/payment/pelanggan/log
  uji dihapus, log total kembali 3.110, **918/919/920 utuh**,
  notify staging dipulihkan ke hash basis `5fa5302d…`, smoke
  302/405/401, secret + snapshot prefs + AVD + kunci TLS uji
  dihapus, proxy+emulator dimatikan. Residu jujur: 3 baris
  `paylist_allocation_generations` append-only fixture, SDK
  terisolasi 3,5 GB + skrip/log untuk rerun, paket apt
  dependensi emulator, direktori backup staging.
- Tanpa merge PR #9, tanpa replay/kirim live/charge. B14 dan
  CAPTURE_TO_ROOM_READY tetap false, checkout tetap OFF.

Kesimpulan pekerja A: **B4 FAIL, bukan BLOCKED dan bukan PASS.**
Setiap pembayaran asli dari APK kandidat ini akan terkarantina
temporal dan tidak auto-settle sampai format `notif_time`
disepakati — first-delivery P0 terbukti di jalur APK, bukan
hipotesis.

## 3) B — Persiapan port: manifest lengkap, preflight FAIL/BLOCKED kedua billing

Rincian di `audit66-port-prep.md`. Status **PERSIAPAN READ-ONLY —
port TIDAK dijalankan, produksi dan staging TIDAK dimutasi,
tanpa fixture/replay/kirim live/charge**; probe live SSH
read-only ke keempat lingkungan, tanpa secret/data pelanggan
dicetak, 918/919/920 lestari di keempatnya.

- **Manifest kandidat lengkap: tertutup dari celah audit65.**
  Satu probe live utuh termasuk `callback_alloc.php`,
  status-handler, checkout legacy, containment, worker, caller
  aktif. Warganet set inti 21 berkas, hash artefak inti
  `8e7338fbb2aff87f503ce0587794645e5c904c84bf34fd7bb3cccc47bdb25f74`;
  v2New set inti 22 berkas, hash artefak inti
  `217697895c0c4518ba3e4ce4b379e68fa90b06abbe24e0233f8015d1c3186a4e`.
  Semua hash freeze audit62 cocok persis live, kandidat tidak
  bergerak, notify versi uji B4 tidak ada. Hash artefak
  **final** belum bisa dinyatakan sampai berkas drift
  diputuskan; merge drift = hash baru = freeze ulang. Hash
  produksi terverifikasi live (containment B audit62 persis,
  tidak bergerak), bukan salinan lokal.
- **Skema produksi belum paritas: FAIL/BLOCKED.** Tabel
  kandidat yang belum ada di produksi **~30 tabel warganet /
  ~23 tabel v2New**, ditambah kolom/indeks yang kurang di tabel
  lama (`paylist_log`/`qris_notif_log`, `payment`/`proforma`,
  `pemasukan`, callback allocations/retry queue) dan seed
  config yang harus diputuskan. Ini **migrasi DB produksi baru
  di luar scope port bersyarat**: butuh otorisasi owner
  spesifik per billing (nama tabel/kolom, jendela, backup),
  DDL konsolidasi idempoten dari `SHOW CREATE TABLE` staging,
  rehearsal klon terisolasi dari backup produksi tersanitasi
  (jalan dua kali, ukur durasi/lock MariaDB 10.11/10.5), baru
  izin migrasi. Menjalankan ulang puluhan skrip inkremental
  lama di produksi dilarang sebagai rencana.
- **Containment env vs hardcode: belum diputuskan.**
  Produksi gate hardcoded aktif (audit62); kandidat staging
  gate dari env `PAYLIST_CONTAINMENT_B=1`, default OFF, dan env
  `PAYLIST_*` **absen sama sekali** di kedua produksi maupun
  kedua staging saat probe. Rekomendasi pekerja B: **env=1**
  (artefak teruji tidak berubah), syaratnya mekanisme env
  produksi dibangun + direhearsal, recreate container adalah
  maintenance tersendiri, bukti `getenv` terbaca SAPI web
  `apache2handler` + CLI worker/cron + fixture karantina nol
  kredit; env hanya terbaca CLI = berhenti. Alternatif
  hardcode aktif di matcher mengubah hash → freeze + harness
  containment + targeted rerun atas hash persis itu. Checkout
  tetap OFF kedua billing; kanal Midtrans v2New tetap
  dikecualikan — `payment/status-handler.php` + `checkout.php`
  legacy v2New hanya boleh landing fail-closed terbukti atau
  ditahan atas keputusan tertulis, jangan landing diam-diam.
- **Drift berkas bersama: diff wajib sebelum timpa.** Warganet
  3 caller bersama drift (`finance/in.php`, `cust/in.php`,
  `payment/index.php`; `finance/manual_in.php` landing baru),
  v2New 7 berkas drift (termasuk `functions/kontak.php` —
  kandidat butuh versi staging, produksi memuat jalur notif2
  live; caller kode-birth regist/cust/cronetter; 
  `payment/index.php`, `finance/send_email.php`,
  `router/routeros_api.class.php`). Arah drift dua arah;
  port dilarang menimpa tanpa diff tertinjau, hasil merge =
  freeze + regresi terdampak ulang.
- **Infrastruktur host produksi belum ada / bertabrakan.**
  Warganet produksi (laptopgrt): direktori `paylist/` hanya 6
  berkas, belum ada matcher/rematch/outbox/worker/fence, tidak
  ada `/usr/local/bin/paylist-*` maupun lock/fence host. v2New
  produksi (stbjkt): belum ada rematch/outbox/callback_alloc/
  fence/worker/`payment/status-handler.php`; deV2 dan v2New
  satu host — fence/lock/cron/job bernama staging dipakai deV2
  tiap menit, port v2New wajib namespace sendiri terbukti
  tidak saling mengunci. Nama staging pada skrip host tidak
  boleh dibawa apa adanya ke produksi.
- **Rencana backup/migrasi/rollback/maintenance tercatat:**
  backup berkas+compose+cron dan dump DB konsisten di luar
  webroot (700/600, hash dicatat, restore drill klon wajib
  sebelum migrasi, sisa disk stbjkt 3,1 GB dihitung); landing
  rename atomik per berkas di bawah fence dengan penahan jalur
  masuk di lapisan depan (notify produksi lama tidak mengenal
  fence), `notify.php` terakhir, `php -l`/mode 644/owner/
  OPcache web, verifikasi hash sesudah = manifest persis;
  rollback = pause/manual + containment tetap aktif + eskalasi
  owner + forward-fix, dilarang membuka rematch rentan,
  dilarang restore .bak audit55, dilarang restore DB menimpa
  transaksi sah. Invarian fixture terisolasi staging sebelum
  port (delayed first-delivery, binding immutable, ledger
  tepat sekali, containment ON, checkout OFF, fence) **NOT RUN
  baru, butuh otorisasi tersendiri**; bukti lama di atas
  kandidat beku yang sama tidak menggantikannya.

Kesimpulan pekerja B: manifest, hash artefak inti, paritas
live, dan rencana backup/migrasi/rollback/maintenance lengkap
dan terukur; **preflight port FAIL/BLOCKED kedua billing**
sampai celah di §5 tertutup.

## 4) Port kandidat TIDAK dijalankan

Port tidak dijalankan karena syaratnya — **B4 PASS** — gagal:
kaki APK FAIL material (§2), dan preflight port sendiri
FAIL/BLOCKED kedua billing (§3). Persiapan port bukan pengganti
syarat itu. Containment B produksi kedua billing (audit62)
tetap berlaku apa adanya, termasuk SLA peninjauan/pelepasan
manual berbukti ≤24 jam dan rollback pause/manual. Residual
**first-delivery P0 tetap terbuka**, kini dengan bukti jalur
APK bahwa pembayaran asli terkarantina temporal. Produksi
tidak diubah audit66; staging hanya fixture uji terisolasi
yang sudah dicabut/dibersihkan dan notify dipulihkan ke hash
basis (§2).

## 5) Rekomendasi dan keputusan owner yang dibutuhkan

**HOLD — bukan RELEASE APPROVED.** Alasan material: B4 FAIL
terbukti (matching/ledger karantina temporal, payment UNPAID,
pemasukan 0) dan preflight port FAIL/BLOCKED kedua billing.
Ini bukan lagi HOLD sempit menunggu perangkat; emulator bersih
sudah tersedia dan justru membuktikan defect integrasi nyata.
B1/B3 PASS staging, B2 PASS sebatas harness dengan defect
format APK terbuka, B6 containment B produksi berlaku dengan
first-delivery P0 terbuka dan terbukti, B5 provenance backlog,
D17 NOT RUN.

Usulan perbaikan (butuh keputusan owner/auditor, tidak
dijalankan di sini karena mengubah kandidat beku):

1. **Server (disarankan, APK tetap `bec746a5…`):** parser
   `paylist_a58_parse_notif_ts` menerima fraksi detik ISO-8601
   (`.454Z`, juga offset), dengan **regression test format APK
   persis** + harness temporal B2 diulang + **freeze manifest
   baru** kedua billing (parser yang sama di deV2). Atau APK
   memformat `notif_time` tanpa fraksi — APK baru, hash baru,
   provenance/install ulang, biaya lebih besar.
2. Sesudah perbaikan terpasang di staging, **ulangi persis
   rangkaian audit66** di emulator bersih (skrip + SDK
   terisolasi tertinggal di laptopgrt2); syarat lulus: payment
   **PAID tepat sekali**, pemasukan tepat 1, duplikat/
   response-loss tanpa kredit kedua, 918/919/920 lestari.
3. Baru sesudah B4 PASS: tutup celah preflight port —
   (a) izin migrasi DB produksi terpisah per billing + DDL
   konsolidasi + rehearsal klon + seed config; (b) keputusan
   containment env=1 (rekomendasi) vs hardcode + rehearsal
   bukti SAPI; (c) diff 3 berkas drift warganet + 7 v2New,
   freeze artefak final + regresi terdampak; (d) infrastruktur
   host produksi worker/fence/lock/job namespace sendiri +
   penahan jalur masuk saat landing; (e) otorisasi fixture
   invarian staging + keputusan landing status-handler/
   checkout v2New dalam keadaan dikecualikan. Urutan port
   tetap **Warganet dulu, lalu v2New**, checkout Midtrans
   tetap **OFF**.

Keputusan owner yang dibutuhkan sekarang: **setujui perbaikan
parser fraksi detik di server (opsi 1) atau perbaikan format di
APK (opsi 2)**, lalu otorisasi regression + freeze ulang +
ulangi audit66. Merge/port/pilot/capture tetap butuh otorisasi
tersendiri dan tidak direkomendasikan sebelum B4 PASS ulang.
B14/CAPTURE tetap false, Tripay DEFERRED, D19 owner, tanpa
replay.

Mohon **re-audit independen** atas bundle audit66 ini: periksa
matriks closure B1–B6 §1, bukti B4 FAIL §2 (emulator bersih
API 28, APK `bec746a5…` persis, listener→enqueue offline/
restart→HTTP 200 tepat sekali log, duplikat/response-loss
idempoten, karantina temporal fraksi detik `notif_time`,
payment UNPAID pemasukan 0, auth negatif/revoke/cleanup,
918/919/920 lestari, ZTE/Aquos tak disentuh), persiapan port
§3 (manifest lengkap + hash artefak inti, skema produksi belum
paritas ~30/23 tabel + migrasi izin terpisah, containment env
vs hardcode, drift bersama 3/7, infrastruktur host, rencana
backup/rollback/maintenance, invarian NOT RUN), port yang
tidak dijalankan §4, dan nilai apakah HOLD (bukan RELEASE
APPROVED) serta usulan perbaikan parser server + regression +
freeze ulang + ulangi audit66 memang proporsional — tanpa
menghidupkan backlog pasca-MVP sebagai prasyarat rilis.
