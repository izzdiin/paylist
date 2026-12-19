# Audit67 — Parser temporal staging menerima `notif_time` berfraksi detik (kedua billing): terpasang + teruji, siap rerun emulator B4; B4 belum PASS, HOLD tetap

**Tanggal:** 15 Desember 2026, 20:11–20:38 WIB. **Status: parser
staging SELESAI terpasang dan teruji di kedua billing; siap untuk
rerun emulator B4. Ini bukan B4 PASS dan bukan RELEASE APPROVED**
— kaki APK emulator audit66 wajib diulang persis untuk membuktikan
payment PAID tepat sekali. Dasar: keputusan owner perbaikan parser
fraksi detik di server (opsi 1 audit66 §5), APK kandidat tetap
`bec746a5…`. Staging saja: warganet laptopgrt2 container
`warganet-staging` :3110, deV2 stbjkt container `deV2` :4600, SSH
cloudflared kunci `muse_bridge`, `UserKnownHostsFile` eksplisit,
skrip berkas. Produksi tidak disentuh, containment B produksi
tetap berlaku apa adanya, checkout Midtrans tetap **OFF**
(`PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` terverifikasi kedua
staging awal dan akhir), B14 dan CAPTURE_TO_ROOM_READY tetap
**false**, Tripay tetap **DEFERRED**, D19 owner. Tanpa
replay/kirim live/charge; secret tidak ditampilkan. Log
918/919/920 lestari identik awal–akhir kedua billing
(`logged`, `amount=NULL`, `applied_at=NULL`, hash agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`).
Alat + raw log lokal: `audit67-work/` (tidak diterbitkan).

## 1) Perubahan — hanya fungsi parser, kedua billing

Akar masalah audit66: APK mengirim `notif_time`
`Instant.ofEpochMilli(...).toString()` berfraksi detik (mis.
`2026-12-15T12:26:48.454Z`), parser `*_a58_parse_notif_ts` hanya
menerima detik utuh, sehingga event APK asli terkarantina
temporal dan tidak auto-settle.

Patch byte-persis di luar blok fungsi itu (kedua berkas memuat
byte NUL warisan; patch lewat skrip `audit67-work/patch-a67.py`
dengan assert hash asal + blok lama tepat 1 kemunculan, diff
terbatas pada fungsi parser + komentar Audit67):

| Billing | Berkas | SHA256 sebelum | SHA256 sesudah |
|---|---|---|---|
| Warganet staging | `payment/kode_unik_alloc.php` (`paylist_a58_parse_notif_ts`) | `de17092b1be25dd37a1e8d201c280f2b656ef6fecd40996aeb35b91dc5727860` | `7516c0108ba1d282fe351e1ea0a5d89bb03d5cf8619840dd2dc9a31c46590488` |
| deV2 staging | `bayarQR/qris_match.php` (`qris_a58_parse_notif_ts`) | `3ae764deea9c45b46a4fa45c7fb153c9406fc9ca9a1bda2d4de1de092c8fbe0d` | `3b866ed34b04f68c4c7a06d2c3d147adfc88c0198a8bfe198e850565515263d4` |

Hash sebelum persis manifest freeze audit66 (terverifikasi live
20:11 WIB sebelum deploy dan di-assert ulang di skrip deploy).
Hash artefak inti hasil hitung ulang metode audit66 (21 berkas
warganet / 22 berkas deV2, hanya hash parser diganti; metode
tervalidasi karena hash lama terproduksi persis): warganet
`8e7338fb…` → **`fdbb22c6f11e8a082770259f4d933b3961761ad8556caff8da4eae9aa8237679`**,
deV2 `21769789…` → **`682044aba5ce9a59bee335ca45628b7eb2e3e8e56fb5083464eaef8802d98e2b`**.
Ini freeze parser baru sebatas set inti; artefak final tetap
belum bisa dinyatakan sampai berkas drift audit66 §3 diputuskan.

Deploy per billing: intent deploy menahan cron, assert hash
asal + hash baru, `php -l` berkas baru dan harness di container
sebelum pasang, backup `.bak` **di luar webroot**
(warganet `/usr/local/app/app-warganet-staging/backup-audit67-20261215/payment/kode_unik_alloc.php.bak-audit67-20261215`,
deV2 `/usr/local/app/deV2/backup-audit67-20261215/bayarQR/qris_match.php.bak-audit67-20261215`;
hash backup = hash asal terverifikasi), `install -m 644`,
hash sesudah + mode `644 root:root` + `php -l` path live
container, smoke root 302 / notify GET 405. OPcache kedua
container `validate_timestamps=1, revalidate_freq=2`, jadi web
mengambil berkas baru tanpa restart. Verifikasi akhir 20:37–
20:38 WIB mengulang hash live, mode, `php -l`, state
918/919/920, checkout OFF, smoke — semua cocok.

## 2) Semantik ketat — fraksi diterima, urutan detik-sama tetap karantina

- Fraksi **1–9 digit** diterima hanya pada bentuk yang sudah
  diterima sebelumnya: ISO `Y-m-d[T ]H:i:s[.fraksi]` dengan `Z`
  atau offset eksplisit `±HH:MM`/`±HHMM`, atau naif
  `Y-m-d H:i:s[.fraksi]` = Asia/Jakarta. Bentuk lain tetap
  ditolak: `T` naif tanpa timezone, `z` kecil, koma desimal,
  fraksi kosong/10 digit, tanpa detik, date-only, junk
  kepala/ekor, input non-string.
- Validasi range tetap ketat: `checkdate` (30 Feb, bulan 13
  ditolak; 2024-02-29 diterima), jam ≤23, menit/detik ≤59
  (detik leap 60 ditolak), offset maksimum **14:00**
  (`+15:00`, `+14:01`, `+07:60`, `+0760`, offset berdetik
  ditolak; pengetatan kecil dari parser lama yang meloloskan
  `+14:01`–`+14:59`).
- Nilai kembali tetap epoch **detik utuh hasil floor**. Alasan:
  lahir kandidat, `allocated_at` generasi alokasi, dan
  `received_at` semuanya berpresisi detik (`NOW()` DB), jadi
  fraksi event tidak dapat membuktikan urutan di dalam detik
  yang sama. Konsekuensi yang disengaja dan teruji:
  - alokasi pada detik yang sama dengan event `.001` maupun
    `.999` = **uncertain/karantina** (tidak dilonggarkan);
  - alokasi detik sebelum event `.001` = eligible; alokasi
    detik sesudah event `.999` = postdated; lahir detik sesudah
    event = postdated; lahir detik-sama + generasi sebelum
    event = eligible persis semantik lama;
  - cek masa depan tetap `floor(event) <= received_at`:
    fraksi pada detik yang sama dengan `received_at` diterima
    (toleransi yang sama dengan event detik-utuh lama), event
    detik berikutnya `.001` ditolak masa depan/karantina.
- **Fallback `received_at` tidak dihidupkan lagi**: penghapusan
  audit58 utuh — `notif_time` kosong/invalid/masa depan tetap
  karantina temporal, `received_at` hanya batas atas kewarasan,
  tidak pernah menjadi waktu event. Pengecualian binding
  provider audit59 yang dimatikan fail-closed tidak berubah.

## 3) Bukti harness — hitungan persis

Harness baru `audit67-work/a67-harness.php` jalan di container
staging terhadap fungsi live hasil patch (14 parser valid, 24
parser invalid, 6 `event_ts`, 12 boundary/karantina klasifikasi
dengan fixture generasi alokasi dalam transaksi + rollback,
918/919/920 awal–akhir):

| Harness | Warganet | deV2 |
|---|---|---|
| A67 parser+boundary | **60 PASS / 0 FAIL** | **60 PASS / 0 FAIL** |
| A61D temporal B2 + callback B3 (run `A67P`) | **24 PASS / 0 FAIL** | **24 PASS / 0 FAIL** |
| A60 env/EXPIRED/containment B/konkuren (run `A67P`) | **34 PASS / 0 FAIL** | **36 PASS / 0 FAIL** |
| Suite regresi matcher kanonis audit62 (63 berkas; assertion tidak diubah, hanya pin `SHA_MATCH` deV2 ke hash parser baru + label/path run) | **639 PASS / 0 FAIL** (d20 179, cross 97, x4c 132, mt 82, manual-a41 62, manual-a42 43, containment 44) | **502 PASS / 1 FAIL** (d20 170, x4c 108, mt 100, manual-a41 70, manual-a42 11, containment 43/1) |

Satu-satunya FAIL suite deV2: containment `nested deadline
rc124` (stub fence audit44, bukan jalur parser/matcher).
Rerun containment deV2 saja sesudahnya: **42 PASS / 2 FAIL**
dengan FAIL berbeda (`fence tetap absen sesudah penolakan
langsung`, `watchdog nyata job ack verified_quiescence=1`;
`nested deadline rc124` justru PASS pada rerun) — pola flake
timing fence/cron di host stbjkt bersama, bukan regresi parser:
seluruh suite matcher deV2 (d20/x4c/mt/manual) 0 FAIL,
containment warganet 44/0, dan targeted containment B A60
kedua billing hijau. Angka jujur deV2 tetap **502/1**, bukan
503/0; flake ini dicatat sebagai residual operasional, tidak
ditutup diam-diam.

Kejadian lingkungan warganet: fence host basi sejak 19:17 WIB
+ job container exited `paylist-job-848-c6fb08` (exit 125) sudah
ada sebelum pekerjaan ini mulai. Suite menangani persis
prosedur audit62: tunggu fence absen, tidak ada job hidup,
lalu clear-verify operator tercatat 20:20:30 WIB sebelum suite;
sesudah suite fence absen dan tidak ada sisa job container.
Tidak ada container yang dihapus manual oleh pekerja ini.

Smoke akhir kedua billing: root 302, notify GET 405, notify
POST tanpa secret 401 (targeted), flush langsung container
utama `FENCE-REFUSED` (suite), per-row nonfixture
`PER-ROW-IDENTIK` kedua billing, antrean awal=akhir (warganet
effect 0/alert 38, deV2 effect 0/alert 42 pending 0).

Raw log `audit67-work/logs/` sha256 antara lain: harness A67
warganet `02c53848…`, deV2 `bc7d3f52…`; targeted warganet
`ad2d18f1…`, deV2 `05654b71…`; suite warganet `1922f006…`,
deV2 `3ceefa3c…`; rerun containment deV2 `745638a3…`; deploy
warganet `527daa89…`, deV2 `9612892f…`; final warganet
`f91d1f84…`, deV2 `320a1ecd…`.

## 4) Residual dan residu jujur

- **B4 belum PASS.** Parser terbukti menerima format APK persis
  di harness, tetapi bukti ujung-ke-ujung listener → enqueue →
  POST → matching/ledger PAID tepat sekali hanya bisa datang
  dari rerun emulator audit66. Sampai itu hijau, HOLD dan
  residual first-delivery P0 tetap terbuka; port kandidat tetap
  tidak dijalankan (preflight audit66 §3 juga masih
  FAIL/BLOCKED).
- Alokasi yang lahir pada detik yang sama dengan event
  berfraksi tetap karantina operator (batas presisi detik
  ledger generasi) — perilaku fail-closed yang disengaja, bukan
  defect; pembayaran APK normal yang alokasinya lahir ≥1 detik
  sebelum notifikasi tidak terdampak.
- Flake containment deV2 di atas (502/1 + rerun 42/2) belum
  didiagnosis akar timing-nya; tidak memblokir rerun emulator
  B4 yang menarget staging warganet (639/0), tetapi jangan
  klaim suite deV2 503/0.
- Residu fixture append-only: run pertama harness A67 warganet
  menyisipkan 8 baris `paylist_allocation_generations` target
  sintetis `999999671` sebelum diketahui DELETE ditolak trigger
  append-only (fatal di cleanup, 58 PASS tercetak sebelum itu;
  run itu tidak dihitung). Harness diperbaiki transaksional
  (rollback) dan rerun resmi 60/0 tanpa residu baru
  (target `999999672` = 0 baris, deV2 `999999671` = 0 baris;
  residu 8 baris warganet terverifikasi akhir dan dibiarkan,
  append-only). Targeted A60 menambah residu append-only
  terhitung sesuai desain harnessnya (warganet cb_alloc
  188→205, ledger 1450→1469; deV2 cb_alloc 324→340, ledger
  1068→1086), fixture non-append-only bersih, 918/919/920 utuh.
- Berkas kerja tertinggal: `/tmp/a67/` + `/root/a67-regresi/`
  kedua host staging, direktori backup audit67 di luar webroot
  kedua staging, salinan lokal `audit67-work/`. Tidak ada
  penghapusan yang dilakukan.

## 5) Kesiapan rerun emulator B4

**Siap.** Staging warganet yang menjadi target B4 audit66 kini
memakai parser `7516c010…` yang menerima `notif_time` APK
persis, dengan regresi warganet penuh 639/0 + targeted
24/0 + 34/0 + harness parser 60/0, checkout OFF, 918/919/920
lestari, fence bersih. Rerun persis rangkaian audit66 di
emulator API 28 bersih (APK `bec746a5…` tanpa build ulang);
syarat lulus tetap: payment **PAID tepat sekali**, pemasukan
tepat 1, duplikat/response-loss tanpa kredit kedua,
918/919/920 lestari. Hasil rerun itu yang menentukan B4
PASS/FAIL berikutnya — bukan dokumen ini.
