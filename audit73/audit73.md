# Audit73 — Orkestrasi deny-refresh ujung ke ujung PASS staging dua generasi segar (warganet gen29 / deV2 gen41 FRESH, cron terpasang), registrasi v2New harga katalog server-side + captcha/sesi + race PASS 50/0 + 15/0 regresi deV2 503/0 freeze `b25183bf…`, kohort historis warganet tepat 49 ID delta 0; HOLD preflight, bukan RELEASE APPROVED

**Tanggal:** 16 Desember 2026. **Status: PARTIAL / RELEASE HOLD /
NO-GO — HOLD preflight, bukan RELEASE APPROVED.** Audit73
menindaklanjuti review independen audit72 (`7756404799`, head
terpin `9ecfacd7d4c396a67744a334cf1b2b4205281f75`) dalam tiga
worker: (A) orkestrasi deny-refresh ujung ke ujung; (B) registrasi
v2New/deV2; (C) enumerasi kohort historis warganet read-only.
**Produksi tidak dieksekusi/dimutasi** (tanpa DDL/akun RO/HMAC/
cron/bootstrap/patch produksi, tanpa snapshot kohort produksi);
tanpa merge, pilot, rilis umum, capture, replay live, kirim live,
charge, backfill/reallocation/settlement historis. Log
**918/919/920 lestari** `logged`, `amount=NULL`,
`applied_at=NULL`, **containment ON**, checkout Midtrans tetap
**OFF**, `min_writer_version=1` (min=1), B14 dan
CAPTURE_TO_ROOM_READY tetap **false**, Tripay tetap **DEFERRED**
di luar MVP, D19 owner, D35 tetap (alert `enabled=0`).

Berkas bundle: `audit73.md` (ini), `audit73-deny-refresh.md`
(worker A), `audit73-registrasi.md` (worker B),
`audit73-kohort.md` (worker C). Source di `audit73-deny/` dan
`audit73-registrasi/` (§4). Artefak kerja lokal lain
(`audit73-work/` log/harness mentah) tidak diterbitkan; tidak ada
secret/data pelanggan diterbitkan.

## 1) Worker A — Deny-refresh ujung ke ujung: PASS staging kedua billing, cron terpasang

Rincian `audit73-deny-refresh.md`; source `audit73-deny/`.
Review audit72: cron terpublish audit72 hanya mengimpor berkas
snapshot tetap, tidak menjadwalkan ekspor segar + transport
terautentikasi, sehingga sesudah 24 jam kedua alokator
fail-closed walau cron impor sukses/noop. Kini satu cron di host
tujuan menjalankan seluruh rantai (model pull, 6 jam, flock
non-overlap): SSH ketat (BatchMode + IdentitiesOnly +
StrictHostKeyChecking=yes + known_hosts terpin + kunci pull
khusus terikat `restrict,command="/opt/paylist/deny-export-serve.sh"`
di sumber, tanpa shell) → ekspor segar akun RO SELECT satu DB
scope host persis + identitas DB/hostname/server_id terverifikasi
+ HMAC-SHA256, stdout murni JSON → snapshot temp + rename atomik
mode 600 di `/run/paylist-deny` → impor atomik CAS generation
naik tepat 1, epoch wajib lebih baru, umur sumber ≤24 jam →
status FRESH/WARN/STALE. Kegagalan tahap mana pun = exit 2 + log
bertahap, tanpa impor dan tanpa bump `synced_at`/`source_epoch`;
overlap = exit 3 SKIP. `/run/paylist-deny` dibuat ulang tiap run
dan oleh tmpfiles.d saat boot. Template akun RO mewajibkan host
scope persis, melarang `@%` sebagai default, dan melarang memakai
ulang diam-diam akun lama bergrant lebih luas (beda = STOP).

Hasil persis:

- Harness stub lokal **PASS 11/0** (dua generasi segar berurutan,
  kegagalan sumber exit 2 tanpa impor/bump, snapshot sampah,
  overlap, runtime dibuat ulang, deploy-intent, config 644
  ditolak, serve stdout murni/gagal/overlap).
- **Warganet staging** (laptopgrt2 ← deV2 staging): gen26 →
  **gen27 → gen28** dua generasi segar berurutan FRESH; kegagalan
  sumber (known_hosts dikosongkan, strict menolak) exit 2
  `stage=transport rc=255`, meta tetap persis tanpa bump;
  overlap exit 3; `/run` dihapus → lahir lagi mode 700, status
  FRESH; forced-command negatif hanya mengembalikan JSON ekspor
  bertanda tangan HMAC, tanpa shell; run final **gen29** count5
  FRESH, snapshot mode 600.
- **deV2 staging** (stbjkt ← warganet staging): gen38 →
  **gen39 → gen40** dua generasi segar berurutan FRESH; kegagalan
  sumber exit 2 tanpa bump; overlap exit 3; `/run` dibuat ulang
  700; forced-command negatif hanya JSON tanpa shell; run final
  **gen41** count7 FRESH, snapshot mode 600.
- Akun RO scope persis IP container (`paylist_deny_ro@172.21.0.2`
  SELECT `warganet_staging.*`; `paylist_deny_ro@172.20.0.4`
  SELECT `deV2.*`), bukan `@%`; UPDATE sebagai RO ditolak kedua
  DB. Cron terpasang `/etc/cron.d/paylist-deny-refresh` kedua
  host (refresh 6 jam + status jam-an, log mode 600), tmpfiles
  terpasang, backup `.bak` di luar webroot kedua host sebelum
  perubahan. Hash matcher = freeze audit72, containment ON
  lestari; tidak ada berkas aplikasi staging diubah worker ini.

Residual jujur worker A (tidak diklaim selesai):

- **Sumber deny warganet staging berubah** dari snapshot
  otoritatif v2New produksi audit70 (**count1**) ke deV2 staging
  (**count5**) agar staging bisa segar resiprokal tanpa mutasi
  produksi. Isi set deny warganet staging kini fixture staging,
  **bukan snapshot otoritatif produksi**; bila regresi/freeze
  berikutnya mensyaratkan set otoritatif, refresh manual
  read-only dari produksi harus dijadwalkan terpisah dan cron
  staging dijeda selama itu (deploy-intent). Deny deV2 tetap
  dari warganet staging count7.
- **Tembakan cron terjadwal pertama NOT RUN** saat laporan
  worker ditulis (uji memakai perintah cron persis manual;
  terjadwal berikutnya 12:07 WIB warganet dan 12:37 WIB v2new
  16 Des). Reboot host asli NOT RUN (simulasi hapus `/run` +
  tmpfiles PASS). Tamper HMAC audit73 NOT RUN (terbukti harness
  audit72). Kegagalan ekspor sisi sumber PASS stub, staging asli
  NOT RUN. Regresi kanonis sesudah perubahan deny staging NOT
  RUN worker ini.
- IP container sumber adalah scope RO dan hostname DB deV2
  adalah ID container: recreate container membuat ekspor gagal
  tertutup (exit 2 + log) sampai grant/config diperbarui
  operator — disengaja fail-closed.
- Kunci HMAC staging dipakai ulang dari audit72; kunci produksi
  wajib dibuat baru di jendela. Baris forced-command + cron di
  stbjkt adalah perubahan host bersama produksi v2New (tidak
  menyentuh container/DB/berkas produksi); di jendela port ganti
  config staging menjadi profile produksi atau cabut
  baris/cron staging agar tidak ada dua orkestrasi berebut
  generation yang sama. Log belum masuk rotasi log host.
- Orkestrasi/akun RO/HMAC/cron **produksi BLOCKED jendela** —
  tidak dieksekusi.

## 2) Worker B — Registrasi v2New/deV2: harga katalog server-side + captcha/sesi + race PASS staging

Rincian `audit73-registrasi.md`; source `audit73-registrasi/`
(§4). Review audit72: POST tagihan/layanan adalah isu integritas
finansial langsung; endpoint proses publik tanpa captcha; race
MAX+1/telepon hanya boleh residual bila constraint/rollback
terbukti. Lingkup staging deV2 saja, tanpa kirim live
(captcha/WA stub lokal), checkout OFF, containment ON tidak
diubah, D35 utuh, 918/919/920 lestari.

Hasil persis: **harness terarah 50 PASS / 0 FAIL; E2E HTTP stub
kedua caller + race paralel + sesi live terverifikasi DB
15 PASS / 0 FAIL; regresi kanonis deV2 atas freeze baru
503 PASS / 0 FAIL** (d20 170, x4c 108, mt 100, manual-a41 70,
manual-a42 11, containment 44; suite tgz audit72, assertion tidak
diubah). Deploy 3 berkas lewat wrapper resmi generation 13070,
DEPLOY-OK, fence bersih, backup `.bak` di luar webroot mode
700/600 hash = basis audit72. Freeze deV2 baru
**`b25183bf1d03df111f854f65d24c732961675816c257080a83a018bb6d64cc65`**
(manifest 31 berkas, tepat 3 hash berubah, `sha256sum -c` live
31/31 OK sebelum dan sesudah regresi):

| Berkas | SHA256 sesudah |
|---|---|
| `regist/index.php` | `98b97d5050cb680864994d7220da16944b5abd14b87bac294177f13b660f4909` |
| `regist/proses_registrasi.php` | `43fd9acc4e114f9bbb1addebc8a58e18a1db8456541d189c7cb9d03739fed21f` |
| `functions/router_scope.php` | `4941e9aad8133a564e8c51993194f3e7e046b7de2f5b379d13f004db02336202` |

- **Paket/harga terotorisasi server-side, kedua caller.** Satu
  helper bersama sesudah scope router audit72, sebelum INSERT:
  `layanan` wajib persis satu baris katalog `pppoe`
  (case-sensitive); unknown/ambigu/profil sistem ditolak; harga
  katalog kosong/bukan angka/negatif fail-closed. Publik hanya
  paket jual berharga >Rp0 (Free/ISOLIR publik ditolak); sesi
  terautentikasi tetap boleh paket katalog Rp0 yang sah. POST
  `tagihan` wajib sama persis harga katalog format kanonis:
  tampered/negatif/`159000.00`/kosong ditolak sebelum INSERT;
  nilai tertulis adalah nilai server. `biaya_instalasi`
  ditegakkan server-side. Dropdown index kini katalog yang sama
  dengan validasi POST (render live publik tepat 8 paket jual,
  router tepat BANGKA, markup tidak diubah, blok script inline
  lolos `node --check`). E2E: tamper/negatif/unknown/Free-publik/
  ISOLIR/biaya-tamper → 422/alert tanpa INSERT kedua caller;
  sukses Promo 50Mbps 159000/0 tersimpan harga server.
- **Captcha yang sama atau sesi terautentikasi.** Kedua caller
  memakai gerbang yang sama: sesi terautentikasi (username sesi
  benar-benar ada di `users`) atau reCAPTCHA yang sama persis
  (widget/secret/siteverify index sebelumnya; secret kosong/
  jaringan gagal = fail-closed publik). Username sesi palsu
  diperlakukan publik. Tanpa arsitektur auth baru; signup publik
  tidak berubah (sukses 302 stub, render live 200). Sesi operator
  fixture live tanpa captcha: tamper harga tetap 422, sukses
  harga persis 200 router terkunci sesi BANGKA.
- **Race MAX+1/telepon: constraint terbukti tidak cukup,
  perbaikan terarah terpasang.** `pelanggan` hanya PK
  `id_pelanggan`, tidak ada unique `no_hp`, data historis 1 grup
  nomor ganda 25 baris — unique index tidak bisa dipasang tanpa
  membersihkan data lama (tidak dilakukan). Satu
  `GET_LOCK('paylist_registrasi_pelanggan', 10)` menserialkan
  cek-telepon + alokasi ID (`MAX(id_pelanggan)+1 … FOR UPDATE`)
  + INSERT + commit kedua caller; cek duplikat HP kedua caller
  di dalam lock+transaksi dengan normalisasi + pencocokan varian
  lama. Race 8 POST paralel: telepon sama tepat 1×200 + 7×422
  duplikat, tepat 1 akun; telepon beda 8×200, 8 ID unik; tanpa
  duplikat akun/efek finansial, penolakan 0 INSERT.

Residual jujur worker B:

- **Klik-through browser NOT RUN** (markup tidak diubah; HTTP
  stub + render live + `node --check`; review audit72: browser
  tidak wajib dengan bukti HTTP stub).
- Penulis di luar kedua caller registrasi (`cust/add_cust.php`)
  ter-serial ID lewat `MAX…FOR UPDATE` yang sama, tetapi cek
  teleponnya di luar GET_LOCK registrasi dan add_cust sendiri
  tidak mengecek duplikat HP — **race telepon
  registrasi-vs-add_cust dan duplikat historis 25 baris tetap
  residual**; unique index `no_hp` menunggu keputusan
  pembersihan data lama owner.
- `regist/get_tagihan.php` masih mengembalikan comment baris
  pertama untuk nama ganda (hanya disclosure harga, tanpa
  INSERT; validasi POST menolak nama ambigu) — di luar kedua
  caller tugas ini. Katalog `pppoe` tidak punya kolom scope
  router/publik. `.env` staging mode 644 pre-existing tidak
  diubah. Kode unik fixture alokasi perilaku lama, tidak diubah
  dan tidak diklaim unik di pekerjaan ini.
- Port produksi **BLOCKED jendela/gerbang lain**;
  `REGISTRASI_PUBLIK_ROUTER` produksi + merchant BANGKA tetap
  gerbang audit71/72. Migrasi warganet tidak tertunda oleh
  residual registrasi ini (review audit72).

## 3) Worker C — Kohort historis warganet: tepat 49 ID, delta 0, produksi read-only

Rincian `audit73-kohort.md`. Semua query produksi `SELECT` saja
dalam transaksi READ ONLY diakhiri `ROLLBACK`, baca ulang tiga
kali count identik; produksi tidak dimutasi, tanpa
settle/backfill/reallocation. Definisi persis konfirmasi
owner/audit70: `status='UNPAID' AND (nama_mitra IS NULL OR
nama_mitra='')`.

Hasil persis: **49 ID (35 NULL + 14 kosong, semua UNPAID),
delta 0** dari konfirmasi owner 49; spasi-saja 0; UNPAID bernama
47 (3 label, semua ada di tabel `mitra`); total UNPAID 96.
Kolom snapshot/registry produksi masih belum ada — konsisten
pra-DDL. ID persis kohort (urut naik, enumerasi eksplisit inilah
yang dipakai langkah `cohort` jendela dengan
`--expect-count=49`, bukan query ulang label kosong di hari H):

```text
273,377,489,492,518,531,565,566,574,588,714,789,815,847,848,941,960,1001,1002,1003,1004,1005,1006,1007,1008,1009,1010,1011,1037,1050,1142,1143,1144,1145,1146,1148,1194,1196,1197,1232,1239,1241,1243,1247,1248,1251,1257,1264,1286
```

(Per kelompok persis `audit73-kohort.md` §1 — NULL 35:
`273,489,492,518,566,574,588,847,848,1001,1002,1003,1004,1005,1006,1007,1008,1009,1010,1011,1142,1143,1144,1145,1146,1148,1196,1197,1232,1241,1243,1247,1248,1264,1286`;
kosong `''` 14:
`377,531,565,714,789,815,941,960,1037,1050,1194,1239,1251,1257`.)

Residual/provenance jujur worker C:

- **Provenance kohort adalah otoritas owner, bukan bukti DB.**
  DB sendiri tidak membuktikan 49 baris ini pra-sistem-mitra:
  rentang `waktu` 2024-07-04 s.d. 2026-12-15 tumpang tindih
  invoice bernama, yang terbaru lahir 15 Des 2026, 36/49
  referensi pelanggan tidak ditemukan di `pelanggan`, hanya 2/49
  berkode unik, 2/49 tagihan ≤0 (ID 531, 1050, tetap anggota
  menurut definisi). Yang mengikat adalah konfirmasi owner
  (49 historis = `__default__`) + enumerasi ID eksplisit ini.
- Di hari H verifikasi ulang **ID persis daftar ini** masih
  UNPAID + label NULL/kosong + snapshot belum ada. Invoice
  NULL/kosong UNPAID baru sesudah enumerasi **tidak** masuk
  kohort (fail-closed, keputusan owner terpisah). ID yang berubah
  status/label sebelum jendela = delta per ID direkonsiliasi ke
  owner/auditor, `--expect-count` disesuaikan hanya dengan
  konfirmasi — jangan paksa 49, jangan ganti invoice lain.
- Di luar kohort, tidak dimasukkan: PENDING NULL/kosong 5,
  EXPIRED NULL/kosong 20, PAID NULL/kosong 320 (tanpa
  backfill/settlement historis).
- Kompatibilitas kode lama sesudah snapshot writes **PASS
  statis+staging** (DDL aditif nullable default NULL, kode lama
  0 referensi kolom snapshot, INSERT/UPDATE eksplisit per
  kolom); **runtime kode lama pasca-DDL NOT RUN** — smoke kode
  lama (login/checkout/render) wajib di jendela sesudah DDL
  sebelum kode kandidat. Eksekusi `cohort` produksi **BLOCKED
  jendela**.

## 4) Source terpublish dan pengecualian

- `audit73-deny/` (11 berkas): `deny-refresh.sh`,
  `deny-export-serve.sh`, `deny-refresh.cron`,
  `deny-refresh.env.example`, `deny-export.env.example`,
  `deny-ro-grant.sql.template`, `paylist-deny.tmpfiles.conf`,
  `README-deny-refresh.md`, `harness-a73-deny-refresh.sh`,
  `deny_bootstrap.php` + `deny_cli.php` (byte-identik audit72).
  Config contoh hanya placeholder, tanpa secret.
- `audit73-registrasi/` (5 berkas): `patch.diff`
  (`b43df08c…`), `regist/proses_registrasi.php`,
  `functions/router_scope.php`, `freeze-dev2-a73-manifest.txt`,
  `stub-a73.php`.
- **Dikecualikan dengan sengaja, hash dicatat di §2:**
  `regist/index.php` final tidak diterbitkan utuh karena berkas
  lama itu memuat nomor kontak hardcode (data pribadi, bukan
  perubahan audit73); perubahannya terbaca di `patch.diff` dan
  hash finalnya `98b97d50…`. Harness/e2e/verify/drive/deploy
  registrasi tidak diterbitkan karena memuat kredensial/sesi
  fixture; hasil persisnya di `audit73-registrasi.md`.

## 5) Usulan tanggal jendela — untuk konfirmasi owner, bukan eksekusi

Sesuai pola yang direkomendasikan review audit72, diusulkan
tanggal persis berikut **untuk konfirmasi owner**; usulan ini
saja tidak membuka jendela apa pun dan **produksi tidak
dieksekusi** atas dasar bundle ini:

- **Warganet: Jumat 18 Desember 2026, 02:00–03:00 WIB**
  (60 menit).
- **v2New: Sabtu 19 Desember 2026, 01:30–03:00 WIB**
  (90 menit), **malam berbeda sesudah warganet terverifikasi**.

Syarat sebelum jendela tetap berlaku per billing: gerbang
per-billing PASS (termasuk verifikasi hari-H review audit72:
SQL_MODE, identitas DB persis, grant/role akun yang sudah ada,
hash final persis, grant runtime; kohort ID persis §3
direkonsiliasi delta; registrasi v2New §2 sebelum port v2New),
backup/restore terbukti, preflight PASS, dan konfirmasi tanggal
owner di atas. Persetujuan bersyarat yang sudah ada mencakup
rehearsal dan least-privilege yang sudah direview; tidak ada
persetujuan ganda yang diminta di sini.

## 6) Matriks closure review audit72 (`7756404799`)

| Butir review | Status |
|---|---|
| Deny-refresh: ekspor segar terjadwal → HMAC → transport ketat → impor atomik → status, non-overlap, kegagalan tanpa bump, RO scope terbatas, `/run` pasca-reboot, dua generasi segar, staging segar sampai port | **PASS staging** (§1, gen29/gen41 FRESH, cron terpasang); tembakan cron terjadwal pertama + reboot asli **NOT RUN**; produksi **BLOCKED jendela** |
| Kohort WG 49: enumerasi ID eksplisit read-only, provenance/count, delta direkonsiliasi, kompatibilitas kode lama, tanpa settlement/backfill | **PASS enumerasi delta 0** (§3); provenance otoritas owner; runtime kode lama pasca-DDL **NOT RUN**; eksekusi cohort produksi **BLOCKED jendela** |
| Registrasi v2New: lookup paket/harga server-side kedua caller, tolak tampered/unknown/negatif; captcha sama/sesi endpoint publik; race MAX+1/telepon | **PASS staging 50/0 + 15/0, regresi 503/0 freeze `b25183bf…`** (§2); browser **NOT RUN**; race vs `add_cust` residual; port **BLOCKED jendela** |
| Pola jendela WG 02:00–03:00 / v2New 01:30–03:00 malam berbeda, tanggal dikonfirmasi owner | **Usulan tanggal persis §5** menunggu konfirmasi owner; tidak dieksekusi |
| Lestarikan 918/919/920, containment ON, checkout OFF, min=1, B14/CAPTURE false, Tripay deferred, D19/D35 | **PASS lestari** ketiga worker |

Status tetap **HOLD preflight, bukan RELEASE APPROVED**.
Penutupan P0 first-delivery produksi tetap menuntut port
ter-scope terverifikasi di jendela terotorisasi; tanpa merge/
pilot/rilis umum/capture/replay live/kirim live/charge. Mohon
re-audit independen atas matriks closure Audit73 ini.
