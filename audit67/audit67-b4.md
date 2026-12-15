# Audit67 — Rerun B4 emulator API 28 bersih sesudah parser fraksi detik: **B4 PASS** (payment PAID tepat sekali kedua fixture); regresi kanonis warganet **639 PASS / 0 FAIL**, deV2 **502 PASS / 1 FAIL** (flake containment yang sama, bukan 503/0)

**Tanggal:** 15 Desember 2026, 20:39–21:10 WIB. **Status: B4 PASS
sebatas rangkaian emulator + regresi kandidat beku di bawah.
Ini bukan RELEASE APPROVED dan bukan izin merge/port/pilot/
capture** — preflight port audit66 §3 (migrasi DB produksi,
keputusan containment env/hardcode, diff drift, infrastruktur
host) tetap belum PASS dan tidak dikerjakan di sini. Dasar:
`audit67-parser.md` (parser fraksi detik terpasang kedua staging,
siap rerun) + rangkaian persis `audit66-b4.md` diulang dengan
identitas fixture baru A67. Staging saja: warganet laptopgrt2
container `warganet-staging` :3110, deV2 stbjkt container `deV2`
:4600, SSH cloudflared kunci `muse_bridge`,
`UserKnownHostsFile` eksplisit, skrip berkas di host. Produksi
tidak disentuh, containment B produksi tetap berlaku apa adanya,
checkout Midtrans tetap **OFF**
(`PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` di container kedua
staging, terverifikasi awal dan akhir), B14 dan
CAPTURE_TO_ROOM_READY tetap **false**, Tripay tetap **DEFERRED**,
D19 owner. Tanpa replay live/kirim live/charge (replay yang ada
hanya dedupe fixture staging persis pola audit66); secret uji
tidak pernah ditampilkan dan berkasnya dihapus terverifikasi.
ZTE/Aquos hanya terlihat di daftar ADB; tidak ada perintah ke
kedua serial itu, antrean/route keduanya tidak disentuh. Log
918/919/920 lestari identik awal–akhir kedua billing (`logged`,
`amount=NULL`, `applied_at=NULL`, hash agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`).
Alat + raw log lokal: `audit67-b4-work/` (tidak diterbitkan).

## 1) Freeze ulang kandidat — persis, awal dan akhir

Hash artefak inti dihitung ulang live metode audit66 (SHA256 atas
baris `<sha256>␣␣<path>\n` terurut path) sebelum rangkaian dan
sesudah regresi; keduanya persis freeze parser audit67:

| Billing | Set inti | Hash artefak inti awal | Hash artefak inti akhir |
|---|---|---|---|
| Warganet staging | 21 berkas | `fdbb22c6f11e8a082770259f4d933b3961761ad8556caff8da4eae9aa8237679` | sama persis |
| deV2 staging | 22 berkas | `682044aba5ce9a59bee335ca45628b7eb2e3e8e56fb5083464eaef8802d98e2b` | sama persis |

Parser live: warganet `payment/kode_unik_alloc.php`
`7516c0108ba1d282fe351e1ea0a5d89bb03d5cf8619840dd2dc9a31c46590488`,
deV2 `bayarQR/qris_match.php`
`3b866ed34b04f68c4c7a06d2c3d147adfc88c0198a8bfe198e850565515263d4`.
Notify basis warganet `5fa5302d…` di awal, dipulihkan persis
sesudah fixture (§3), dan freeze akhir membuktikannya. Smoke
kedua staging awal–akhir: root 302, notify GET 405. Artefak
final tetap belum bisa dinyatakan sampai berkas drift audit66 §3
diputuskan; yang beku di sini set inti.

## 2) Emulator bersih + APK kandidat persis

- AVD baru `audit67-api28` (Android 9/API 28, x86_64, guest RAM
  1024 MB, 1 core, `-wipe-data`, tanpa snapshot) dari SDK
  terisolasi audit66 `/root/audit66-sdk` di laptopgrt2, systemd
  scope `audit67-emu` `MemoryMax=1400M`, `MemorySwapMax=900M`,
  `CPUQuota=160%`, **`IPAddressDeny=any` +
  `IPAddressAllow=127.0.0.0/8`**. Boot 20:40:51 WIB,
  `boot_completed=1` teramati 20:45:21 WIB. Egress publik guest
  tertolak: `ping 8.8.8.8` 100% loss; guest hanya ke host
  `10.0.2.2` (proxy TLS lokal terkunci ke `127.0.0.1:3110`
  staging warganet). Beban host berat selama boot/install
  (RAM tersedia terendah teramati ±99 MB, staging tetap Up,
  smoke GET notify sempat timeout `000` di bawah beban tetapi
  POST auth negatif dan proxy membuktikan upstream hidup;
  smoke akhir sesudah emulator mati 302/405/401). Host pulih
  sesudah emulator dimatikan (tersedia ±1.149 MB).
- APK kandidat persis tanpa build ulang: `com.netter.paylist`
  v2.3 versionCode 4, minSdk 28 targetSdk 34, SHA256
  `bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`
  di host dan ter-hash ulang persis di guest (`base.apk`).
  Signer terverifikasi apksigner build-tools 34: `CN=Android
  Debug, O=Android, C=US`, sertifikat SHA-256
  `08631f0a3af8c1086eec5fb6ccbda5a03d0ecb7d4c0f11f2c33db6f2e20b5c93`;
  poster `com.netter.poster` `798073f1…`, signer sama persis.
- Antrean awal kosong, `seeded=true` mencegah seed route
  produksi, satu-satunya route = fixture HTTPS lokal
  `https://10.0.2.2:3443/paylist/notify.php` paket
  `[com.netter.poster]`, device `a67-fixture-emu`.
  MainActivity APK kandidat tidak pernah diluncurkan; listener
  diaktifkan dan terbukti live di `dumpsys notification`.

## 3) Fixture staging terisolasi + auth negatif

Pola audit66, identitas baru: pelanggan 999967001–003 kontak
kosong/invalid, payment 8695/8696/8697 UNPAID, expected
99.392 / 98.296 / 97.201 (base 98.511/97.422/96.333, kode unik
191/192/193), ledger generasi alokasi kemarin, route uji id 4
kedaluwarsa +2 jam, secret acak 64 hex hanya hash di DB, berkas
secret 600. Notify uji `70e7dadb…` (adaptasi label A67 dari
versi audit66; scope device/dedupe prefix/nominal persis,
heartbeat fixture-scoped tanpa insert) dipasang atomik mode 644
sesudah backup `.bak` 600 di luar webroot
(`backup-audit67b4-20261215/`, hash backup = basis
`5fa5302d…`), `php -l` bersih. `paylist_config` 1 baris tidak
disentuh. Probe awal: log total 3.110, 918/919/920
`logged`/NULL/NULL, effect outbox 0, alert outbox 38.

**Auth negatif HTTP: 5 PASS / 0 FAIL.** Tanpa secret 401, secret
salah 401, nominal lain 403, device lain 403, dedupe lain 403 —
nol baris log fixture sesudahnya, log total tetap 3.110.

Kejadian operasional jujur: percobaan pertama staging-setup
terputus sesudah backup (skrip lewat stdin ditelan `docker
exec`, ditambah restart layanan VM); state diverifikasi dulu
(notify masih basis, secret belum ada, fixture belum ada) baru
diulang sebagai berkas di host. Pengulangan sempat putus
koneksi sesudah phase1; state diverifikasi lagi (route aktif,
payment 8695–8697 ada) dan auth negatif dijalankan terpisah.
Tidak ada fixture ganda; salinan secret di container dihapus.

## 4) Rangkaian E2E — matching/ledger kini PAID tepat sekali

1. **Offline enqueue durable: PASS.** Airplane on (ping host
   unreachable), poster Rp99.392 → listener menangkap, antrean
   1 item `chain` attempts=1, dedupe
   `com.netter.poster|1797342799588|99392|1157586385`, error
   ConnectException ke 10.0.2.2:3443, staging belum menerima
   apa pun (log total 3.110).
2. **Restart proses: PASS.** `am force-stop` (pid hilang),
   antrean tetap 1 item utuh di prefs. Listener rebind, pindai
   ulang mengenali notifikasi yang sama tanpa menggandakan
   antrean (attempts naik ke 3 saat jaringan belum pulih).
   Jaringan guest pulih sesudah `svc wifi/data enable`
   (ping 10.0.2.2 OK); flush dipaksa lewat
   `cmd jobscheduler run -f … 4101` karena constraint VALIDATED
   job persisted tidak terpenuhi di jaringan terisolasi —
   intervensi operator dicatat apa adanya, persis audit66.
3. **HTTP terautentikasi + matching/ledger tepat sekali:
   PASS.** POST lewat proxy TLS upstream 200, log 9238 tercatat
   sekali `status=matched`, `applied_at=2026-12-15 20:58:06`,
   `matched_payment=8695`, note "lunas via Paylist (payment
   8695, idtrx A67-TRX-WG-1)", antrean guest kosong. Payment
   8695 **PAID**, pemasukan **tepat 1** (sum 98.511), masa 30,
   poin 10, pelanggan PAID. Inilah beda dari audit66: format
   `notif_time` berfraksi detik APK kini diterima parser dan
   pembayaran auto-settle, tidak lagi karantina temporal.
   Effect outbox tetap 0, alert outbox tetap 38 (tidak ada
   kirim live).
4. **Duplikat/retry idempoten: PASS, tanpa kredit kedua.**
   Poster ulang nominal sama (dedupe baru) → log 9239 `logged`,
   `applied_at=NULL`, note repost dari log #9238 yang sudah
   terpakai ditahan; pemasukan tetap 1. Replay HTTP dedupe
   persis fixture1 (dengan `notif_time` berfraksi) → 200
   `duplicate:true`, status tersimpan `matched`/`applied:true`,
   log total tidak berubah (3.112).
5. **Response-loss: PASS, kredit tepat sekali.** Scope digeser
   ke fixture2 Rp98.296, proxy meneruskan POST (upstream 200,
   log 9241 `matched`, payment 8696 PAID, pemasukan tepat 1
   sum 97.422, masa 30, poin 10) lalu membuang respons; guest
   mencatat IOException unexpected end of stream, item tetap
   antre attempts=1. Retry job mengirim dedupe sama, server
   menjawab duplikat, antrean kosong, log total tetap 3.113,
   tepat 1 baris log fixture2, tanpa kredit kedua. (ID log
   9240 terlewat tanpa baris fixture — celah auto-increment di
   luar fixture, pola sama audit66.)
6. **Revoke + cleanup: PASS.** Route dicabut → POST secret yang
   sama 401; hash di-scrub; fixture/payment/pelanggan/log A67
   dihapus (route 0 baris, log total kembali 3.110,
   918/919/920 utuh, spent claims fixture terhapus 2); notify
   dipulihkan persis `5fa5302d…` marker uji 0, smoke root 302 /
   GET 405 / POST tanpa secret 401; secret + snapshot prefs +
   AVD + kunci TLS uji dihapus terverifikasi; proxy+emulator
   dimatikan. Residu jujur: 3 baris
   `paylist_allocation_generations` append-only fixture
   tertinggal (pola audit62/66), SDK terisolasi 3,5 GB +
   skrip/log di `/root/audit67*` laptopgrt2, direktori backup
   staging di luar webroot.

## 5) Regresi kanonis kandidat beku — hitungan persis

Suite yang sama dengan audit67-parser (tarball
`c5f1a07f6ae1191d10e70a5fbd32f4f974d4f1c45f81f0265174735c812e4fe0`,
assertion tidak diubah), dijalankan sesudah B4 di kedua host
staging, cron ditahan intent deploy selama suite:

| Suite | Warganet | deV2 |
|---|---|---|
| d20 | 179 PASS / 0 FAIL | 170 PASS / 0 FAIL |
| cross | 97 PASS / 0 FAIL | — |
| x4c | 132 PASS / 0 FAIL | 108 PASS / 0 FAIL |
| mt (Midtrans) | 82 PASS / 0 FAIL | 100 PASS / 0 FAIL |
| manual-a41 | 62 PASS / 0 FAIL | 70 PASS / 0 FAIL |
| manual-a42 | 43 PASS / 0 FAIL | 11 PASS / 0 FAIL |
| containment (stub fence audit44) | 44 PASS / 0 FAIL | 43 PASS / 1 FAIL |
| **Total** | **639 PASS / 0 FAIL** | **502 PASS / 1 FAIL** |

Satu-satunya FAIL: containment deV2 `nested deadline rc124` —
FAIL yang sama persis dengan run audit67-parser (502/1), di
stub fence audit44, bukan jalur parser/matcher. Seluruh suite
matcher deV2 (d20/x4c/mt/manual) 0 FAIL dan containment
warganet 44/0. Angka jujur deV2 tetap **502/1**, bukan 503/0;
jangan klaim suite deV2 hijau penuh. `wg-ddl-migv3` **NOT RUN**
(di luar daftar kanonis, DDL tidak berubah), purge-orphan
**NOT RUN** (provenance tidak cukup, pola audit57-d36).
Flush langsung container utama ditolak `FENCE-REFUSED` kedua
billing, smoke root 302 / notify GET 405 / fence web 403,
fence akhir absen, tidak ada sisa job container,
`PER-ROW-IDENTIK` kedua billing, 918/919/920 identik
awal–akhir, antrean awal=akhir (warganet effect 0/alert 38,
deV2 effect 0/alert 42 pending 0).

Kejadian lingkungan warganet: fence host kotor sejak 20:41 WIB
(sisa job cron selama emulator berjalan) tanpa job container
hidup; suite menangani persis prosedur audit62 — clear-verify
operator tercatat 21:03:24 WIB sebelum suite, assertion fence
di dalam suite tidak diubah. Tidak ada container yang dihapus
manual.

## 6) Matriks penilaian

| Butir | Nilai | Dasar |
|---|---|---|
| Freeze ulang set inti kedua staging | **PASS** | §1: `fdbb22c6…` / `682044ab…` awal–akhir persis |
| Emulator lokal KVM bersih API 28 + deny egress | **PASS** | §2: AVD baru wipe-data, scope loopback, ping publik 100% loss |
| APK kandidat persis + signer | **PASS** | §2: `bec746a5…` host+guest, signer `08631f0a…` |
| Antrean bersih, tanpa route produksi | **PASS** | §2: seeded=true, 1 route fixture HTTPS lokal |
| Auth negatif + scope | **PASS** (5/0) | §3: 401/403, nol log fixture |
| Listener nyata → enqueue durable offline | **PASS** | §4.1 |
| Restart proses, antrean selamat | **PASS** | §4.2 |
| HTTP terautentikasi ke staging fixture | **PASS** | §4.3: upstream 200, log sekali |
| Matching/ledger tepat sekali (auto-settle) | **PASS** | §4.3+§4.5: kedua fixture PAID, pemasukan tepat 1 tiap fixture |
| Duplikat/retry idempoten | **PASS** | §4.4: repost ditahan, replay `duplicate:true`, tanpa kredit kedua |
| Response-loss retry tepat 1 log/kredit | **PASS** | §4.5 |
| Revoke kredensial uji + cleanup | **PASS** | §4.6: revoke 401, fixture bersih, notify basis pulih |
| Regresi kanonis warganet | **PASS** 639/0 | §5 |
| Regresi kanonis deV2 | **FAIL 1** dari 503 (502 PASS) | §5: containment `nested deadline rc124`, sama seperti audit67-parser |
| 918/919/920 lestari; ZTE/Aquos tak disentuh | **PASS** | §4.6, §5 |
| Tanpa merge/port/pilot/capture/replay live/charge | **PASS** | Seluruh run staging fixture lokal |

## 7) Kesimpulan dan residual

**B4 PASS.** Rangkaian yang di audit66 gagal di matching/ledger
kini lulus ujung ke ujung di emulator bersih yang sama: listener
→ enqueue offline → restart → HTTP terautentikasi → payment
**PAID tepat sekali** (dua fixture), duplikat/response-loss
tanpa kredit kedua, auth negatif/revoke bersih, 918/919/920
lestari. Defect format `notif_time` berfraksi detik tertutup di
jalur APK asli, bukan hanya harness parser.

Residual yang tetap terbuka dan tidak ditutup dokumen ini:

- Regresi deV2 **502 PASS / 1 FAIL** (`nested deadline rc124`
  containment stub fence, berulang dari audit67-parser; rerun
  containment audit67-parser juga menunjukkan flake timing
  berbeda). Akar timing fence/cron di host stbjkt bersama belum
  didiagnosis. B4 sendiri menarget staging warganet (639/0),
  tetapi klaim "regresi final kedua billing hijau" **belum**
  boleh dibuat sampai FAIL ini hijau atau diterima tertulis.
- Preflight port audit66 §3 tetap **FAIL/BLOCKED kedua
  billing**: migrasi DB produksi butuh izin terpisah per
  billing + DDL konsolidasi + rehearsal klon; keputusan
  containment env=1 vs hardcode + rehearsal SAPI; diff drift
  3 berkas warganet + 7 v2New lalu freeze artefak final;
  infrastruktur host produksi worker/fence/lock namespace
  sendiri. B4 PASS memenuhi syarat kaki APK port bersyarat,
  tetapi port tetap tidak boleh jalan sebelum celah itu
  tertutup dan ada otorisasi port tersendiri. Urutan tetap
  Warganet dulu lalu v2New, checkout Midtrans tetap OFF.
- Alokasi yang lahir pada detik yang sama dengan event
  berfraksi tetap karantina operator (batas presisi detik,
  fail-closed yang disengaja, audit67-parser §2).
- Residu append-only 3 baris generasi alokasi fixture A67 +
  berkas kerja `/root/a67b4-regresi`, `/tmp/a67b4-regresi.tgz`
  kedua host, direktori backup staging, salinan lokal
  `audit67-b4-work/`. Tidak ada penghapusan lain yang dilakukan.

Mohon **re-audit independen** atas hasil rerun ini: periksa
freeze §1, bukti B4 PASS §2–§4 (emulator bersih API 28, APK
`bec746a5…` persis, PAID tepat sekali kedua fixture,
duplikat/response-loss, auth/revoke/cleanup, 918/919/920
lestari, ZTE/Aquos tak disentuh), hitungan regresi §5
(warganet 639/0, deV2 502/1 dengan FAIL containment yang sama),
dan nilai apakah B4 kini layak dinyatakan PASS sementara
regresi deV2 dan preflight port tetap menahan rilis — tanpa
menghidupkan backlog pasca-MVP sebagai prasyarat.
