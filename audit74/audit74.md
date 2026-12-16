# Audit74 — Preflight review Audit73 `7758095338`: tick cron deny terjadwal PASS gen30/gen42, perbaikan regex/overflow registrasi freeze deV2 baru `57ee5f88…`, katalog produksi Promo 169000 + gerbang allowlist BANGKA, kohort yatim/nonpositif ter-guard; HOLD preflight, bukan RELEASE APPROVED

**Tanggal:** 16 Desember 2026. **Status: PARTIAL / HOLD preflight,
bukan RELEASE APPROVED, bukan izin merge/pilot/port/capture.**
Audit74 menindaklanjuti review independen Audit73 `7758095338`
(GO persiapan, HOLD eksekusi sampai gate hari-H) dalam tiga
laporan worker: (A) `audit74-deny.md` — hardening deny-refresh +
observasi tick cron terjadwal; (B) `audit74-registrasi-kohort.md`
— katalog/allowlist/biaya/batas kolom/regex-overflow registrasi
v2New, kohort warganet, inventaris cron host bersama stbjkt;
(C) `audit74-registrasi-fix.md` — perbaikan regex/overflow di
staging deV2. Checklist jadwal terpin `audit73-jadwal.md`
diperbarui Audit74 dan diterbitkan bersama bundle ini.
**Produksi tidak dieksekusi/dimutasi**: tanpa DDL, akun RO, HMAC,
kunci pull, cron, config, allowlist, backfill, alokasi, atau
settlement produksi; query produksi worker B read-only dalam
transaksi READ ONLY diakhiri ROLLBACK; kunci produksi tidak
dibuat. Perubahan hanya staging (deny-refresh kedua host staging
dengan backup `.bak` di luar webroot; satu berkas registrasi deV2
lewat wrapper resmi). Log **918/919/920 lestari** `logged`,
`amount=NULL`, `applied_at=NULL`, **containment ON**, checkout
Midtrans **OFF**, `min_writer_version=1` (min=1), alert
`enabled=0`/D35 utuh, trigger 74 kedua staging, B14/CAPTURE
tetap **false**, Tripay tetap **deferred**, D19 owner. Jadwal
jendela owner tidak berubah: **Warganet Kamis 17 Desember 2026
02:00–03:00 WIB**, **v2New Jumat 18 Desember 2026 02:00–03:30
WIB** hanya sesudah Warganet terverifikasi; satu preflight
hari-H FAIL = jendela tidak dibuka.

Berkas bundle: `audit74.md` (ini), `audit74-deny.md`,
`audit74-registrasi-kohort.md`, `audit74-registrasi-fix.md`,
`audit73-jadwal.md` (terpin, diperbarui Audit74). Source deny
final di `audit74-deny/` (12 berkas). Artefak kerja lokal lain
tidak diterbitkan; tidak ada secret/data pelanggan diterbitkan.

## 1) Worker A — Deny-refresh hardening + tick cron terjadwal PASS

Rincian `audit74-deny.md`; source `audit74-deny/`.

- **Kepemilikan root PASS staging**: config/skrip/direktori induk
  terverifikasi live mode + owner root:root kedua host staging
  (`/opt/paylist` 700, skrip 700, config/kunci 600, cron/logrotate
  644, log 600, `/run/paylist-deny` 700); skrip menolak saat
  EUID=0 config/skrip/kunci bukan milik root atau
  group/world-writable (exit 2 `stage=owner`, harness config
  milik `nobody` ditolak walau mode 600).
- **Batas waktu total job PASS terpasang**: `JOB_TIMEOUT`
  membungkus seluruh run via `timeout(1)` (refresh/status default
  300 detik, ekspor 120 detik); timeout = exit 2
  `stage=job-timeout`, generation committed dinyatakan tidak
  diketahui dari run itu dan wajib baca meta/status sebelum
  retry, bukan dianggap rollback. Harness + stub host elapsed
  10 detik exit 2.
- **Rotasi log PASS terpasang staging**:
  `/etc/logrotate.d/paylist-deny` kedua host (weekly, rotate 8,
  compress, copytruncate, `create 0600 root root`);
  `logrotate --debug` exit 0, tanpa rotasi paksa.
- **Secret tidak di stderr/log PASS dengan residual batas
  config**: scan log kedua host pola secret 0 kemunculan; redaksi
  pola secret pada stderr sumber/tujuan dan keluaran
  impor/status; `display_errors`/`log_errors` PHP dimatikan di
  `deny_cli.php`. Residual jujur: config operator
  (`IMPORT_CMD`/`STATUS_CMD`/`EXPORT_CMD` via `bash -c`) adalah
  batas kepercayaan; perintah config yang sengaja mencetak
  secret di luar pola redaksi tidak bisa dijamin skrip.
- **Status pasca-impor gagal bukan rollback PASS**: log menyebut
  persis `impor atomik selesai COMMITTED generation=<n>`; status
  akhir gagal sesudah impor = exit 2 menyebut generation
  committed + "BUKAN rollback", generation tetap berlaku.
- **Cek terarah set segar PASS read-only** (bukan suite penuh):
  deny segar warganet gen29 count5 / deV2 gen41 count7 sebelum
  tick, tabrakan alokasi aktif berkode dengan set deny = 0 kedua
  billing, 918/919/920 + containment ON + checkout OFF + min=1
  lestari. Harness stub diperluas **PASS 17/0**.
- **Tick cron terjadwal 16 Des 2026 PASS kedua staging**, diamati
  dari log sebelum–sesudah tanpa run manual sebagai pengganti
  (refresh manual tidak dijalankan; status-only manual sebelum
  tick tidak menaikkan generation):
  - **Warganet staging 12:07 WIB**: gen29 → **gen30** tepat naik
    1, epoch 1797397628, count5, digest12 `8ae15f9f466a`, status
    FRESH, `SELESAI rc=0 committed_generation=30` 12:07:10.
  - **deV2 staging 12:37 WIB**: gen41 → **gen42** tepat naik 1,
    epoch 1797399426, count7, digest12 `75277ce5374f`, status
    FRESH, `SELESAI rc=0 committed_generation=42` 12:37:12.
  Status jam-an terjadwal juga terlihat FRESH kedua host. Ini
  menutup residual Audit73 "tembakan cron terjadwal pertama
  NOT RUN" untuk staging; cron produksi tetap BLOCKED jendela.

Pisah staging/produksi: keadaan sekarang terverifikasi
staging-only resiprokal (label/profile/container/DB staging,
kunci pull berbeda per arah, HMAC staging warisan Audit72 tidak
boleh dipakai produksi). Rencana tertulis parkir cron staging
eksplisit + kunci produksi segar + identitas sumber persis di
jendela ada di `audit74-deny/` (`deny-refresh.cron`,
`README-deny-refresh.md`) dan checklist `audit73-jadwal.md`
terpin; eksekusinya **NOT RUN** disengaja sampai jendela port.

## 2) Worker B — Katalog produksi, allowlist BANGKA, biaya, kohort

Rincian `audit74-registrasi-kohort.md`. Produksi read-only saja.

- **Katalog produksi vs staging**: sama-sama 12 baris tanpa nama
  ganda, tepat 8 paket jual publik >Rp0 yang sama namanya.
  Beda satu harga: **Promo 50Mbps produksi 169000**, staging
  deV2 159000. Helper membaca katalog server-side sehingga port
  tidak mengasumsikan harga staging; **smoke hari-H v2New wajib
  mengharapkan Promo 50Mbps = 169000**, bukan 159000. Paket
  Partner tidak ada di katalog `pppoe` (registrasi operator atas
  Partner ditolak unknown; jalur operator tetap
  `cust/add_cust.php`); Free 50Mbps Rp0 operator tetap sah.
  Router produksi tepat dua baris legacy BANGKA id 1 dan 2,
  tidak diubah.
- **Gerbang allowlist BANGKA produksi**: staging
  `REGISTRASI_PUBLIK_ROUTER=BANGKA` terpasang; **produksi kunci
  belum terpasang**, sehingga port apa adanya = registrasi
  publik fail-closed untuk semua router (aman, signup publik
  mati). Gerbang hari-H v2New: pasang
  `REGISTRASI_PUBLIK_ROUTER=BANGKA` eksplisit sebelum port,
  verifikasi render publik tepat BANGKA + 8 paket jual dan POST
  publik router lain/`__default__` ditolak, tanpa mengubah dua
  baris router legacy. Hash registrasi produksi masih kode lama;
  port BLOCKED jendela.
- **Biaya instalasi cocok kebijakan aktual PASS**: JS produksi
  `Family 3Mbps` → 350000, selain itu 0; helper menegakkan
  aturan persis sama server-side. Paket itu absen dari katalog
  produksi maupun staging, jadi biaya efektif paket jual aktual
  = Rp0 dan POST biaya bukan-nol ditolak. Riwayat biaya
  bukan-nol berasal dari jalur operator `add_cust.php`, bukan
  registrasi publik.
- **Nominal dalam batas kolom PASS aktual**: katalog produksi
  maksimum 290000 jauh di dalam `decimal(10,2)`
  (99.999.999,99); SQL_MODE STRICT membuat overflow INSERT
  error + rollback, bukan pemotongan diam-diam. Guard helper
  atas katalog overflow awalnya FAIL — diperbaiki worker C (§3).
- **Kohort warganet 36 yatim + 2 nonpositif PASS guard**:
  49 ID eksplisit Audit73 utuh 35 NULL + 14 kosong, semua
  UNPAID, delta 0; 36/49 referensi pelanggan yatim, 2/49
  tagihan Rp0 (ID 531, 1050, keduanya yatim tanpa kode), hanya
  2/49 berkode (ID 1247/1248, keduanya juga yatim), 47/49 tanpa
  kode. Tanpa mutasi/backfill; snapshot kohort produksi tetap
  BLOCKED jendela. Guard terverifikasi + fixture staging
  **9 PASS / 0 FAIL**: satu-satunya pemanggil alokator adalah
  `payment/checkout.php` dengan status tepat UNPAID dan
  `amount <= 0` ditolak sebelum alokasi, jadi baris Rp0 tidak
  bisa mendapat kode dan 47 baris tanpa kode tidak dialokasikan
  sweep/cron/matcher; tanpa kode bukan kandidat settle matcher;
  berkode yatim masuk karantina `temporal-uncertain` dan apply
  paksa gagal `pelanggan tidak ditemukan` dengan rollback
  (payment tetap UNPAID, pemasukan 0). Identitas kohort
  `__default__` adalah pemetaan merchant saja, bukan kelayakan
  pembayaran. Residual jujur: fungsi alokator inner sendiri
  tidak memeriksa amount/status/pelanggan (bergantung
  pemanggil), dan baris yatim positif yang tautan checkout-nya
  dibuka manual bisa mendapat kode — tindakan manual per
  tautan, settle-nya tetap terblokir; guard di dalam alokator
  disarankan bila berkas itu disentuh lagi, bukan syarat
  jendela.
- **Inventaris cron host bersama stbjkt PASS**: cron deny
  staging di host produksi v2New, worker staging menit-an,
  disk `/` 81% sisa 2,7 GB (ruang dump + klon restore drill
  gerbang nyata), log deny saat itu tanpa logrotate (kini
  terpasang worker A). Quiescence jendela wajib menjeda/
  menghitung worker staging dan memarkir/mengganti orkestrasi
  staging agar tidak berebut generation dengan produksi.

Temuan awal worker B §5 yang wajib diperbaiki sebelum port
v2New: regex lama `/^(0|[1-9][0-9]*)$/` menerima newline akhir
(`"159000\n"`, `"0\n"`) dan helper/dropdown menerima katalog
overflow (`100000000`, 20 digit jenuh `PHP_INT_MAX`). Dampak
finansial saat itu nol (katalog produksi aktual bersih, nilai
tertulis nilai server), tetapi bukan full-string kanonis dan
penolakan overflow sisi katalog belum terbukti. Perbaikan
worker C di bawah menutupnya di staging.

## 3) Worker C — Perbaikan regex/overflow, freeze deV2 baru `57ee5f88…`

Rincian `audit74-registrasi-fix.md`. Staging deV2 saja, produksi
tidak disentuh, deploy 1 berkas lewat wrapper resmi generation
13380 DEPLOY-OK, backup `.bak` di luar webroot (hash backup =
basis Audit73 persis).

- Satu helper kanonis bersama
  `rs_registrationCanonicalAmount()`:
  `preg_match('/\A(0|[1-9][0-9]{0,7})\z/', $v) === 1` untuk
  comment katalog, POST tagihan/biaya, dan dropdown. `\A…\z`
  menolak newline/CRLF akhir; maksimum 8 digit menolak nominal
  >99.999.999 sebelum cast, selaras batas `decimal(10,2)`;
  batas tepat 99999999 tetap diterima. Katalog overflow
  `100000000` dan 20 digit kini ditolak helper **dan** tidak
  ditawarkan dropdown publik maupun operator. Comment katalog
  masih di-trim tepi (perilaku lama dicatat); harga/biaya
  tertulis tetap nilai server; aturan biaya tidak berubah.
- Berkas berubah tepat satu: `functions/router_scope.php`
  `4941e9aa…` → `24e48d0e…`; caller registrasi tidak diubah;
  mode/owner 644 www-data, `php -l` bersih.
- **Harness terarah + regresi terdampak 71 PASS / 0 FAIL; E2E
  POST sesi operator + publik tanpa captcha 8 PASS / 0 FAIL**
  (tamper/newline tagihan/newline biaya/overflow 422 tanpa
  INSERT; normal Promo staging 159000 200 tepat 1 pelanggan +
  1 proforma harga server; publik tanpa captcha 422; fixture
  dibersihkan counts kembali persis). Render live tepat BANGKA
  + 8 paket jual.
- **Freeze deV2 baru
  `57ee5f8898492b48aca3bda8f482e47d96968ca337a4d3369c8d1060bd8da35c`**
  (manifest 31 berkas Audit73 `b25183bf…` dengan tepat 1 hash
  diganti), `sha256sum -c` live 31/31 OK. Checklist jadwal
  terpin diperbarui ke freeze ini. Smoke hari-H tetap
  mengharapkan harga produksi **169000** + allowlist produksi
  BANGKA terpasang lebih dulu (§2).

## 4) Matriks preflight review `7758095338`

| Butir review Audit73 | Status Audit74 | Bukti / gerbang tersisa |
|---|---|---|
| Checklist jadwal terpublish di commit terpin | **Disiapkan bundle ini** | `audit73-jadwal.md` diperbarui Audit74 diterbitkan di `audit74/`; jadwal WG 17 Des 02:00–03:00 / v2New 18 Des 02:00–03:30 tetap |
| Tick cron deny terjadwal 12:07/12:37 WIB | **PASS staging** | 12:07 gen29→30, 12:37 gen41→42, epoch naik, FRESH, rc=0, tanpa run manual pengganti (§1) |
| Root-owned config/skrip/parent dirs | **PASS staging** | mode+owner live + penegakan skrip EUID=0 + harness owner ditolak |
| Batas waktu total job | **PASS terpasang staging** | 300/120 detik, timeout exit 2 generation tidak diketahui |
| Rotasi log deny | **PASS terpasang staging** | logrotate kedua host, debug exit 0, tanpa rotasi paksa |
| Secret tidak di stderr/log | **PASS + residual config** | scan log 0, redaksi, display_errors mati; batas config operator dicatat |
| Status pasca-impor gagal bukan rollback | **PASS** | log menyebut generation committed persis |
| Pisah staging/produksi, parkir cron staging saat port | **Rencana tertulis + staging-only PASS; eksekusi NOT RUN** | parkir cron staging/forced-command + direktori produksi terpisah di jendela (§1, jadwal terpin) |
| Kunci produksi segar + identitas sumber persis | **Checklist tertulis; pembuatan NOT RUN disengaja** | HMAC/pull/RO/known_hosts segar hanya di dalam jendela, identitas live hari-H, satu beda = STOP |
| Cek terarah alokasi/deny/first-delivery set segar | **PASS terarah read-only** | tabrakan deny 0; grup aktif ganda pre-existing 4+4 dicatat (§5); suite penuh NOT RUN |
| Katalog produksi + allowlist BANGKA publik | **PASS verifikasi; gerbang hari-H** | Promo produksi **169000**; allowlist produksi belum terpasang = fail-closed, wajib pasang sebelum port v2New |
| Biaya instalasi cocok kebijakan aktual | **PASS** | Family 3Mbps 350000/selain itu 0, paket absen katalog, efektif Rp0 |
| Nominal batas kolom + regex full-string + tolak overflow | **PASS staging sesudah perbaikan** | `\A…\z` maks 8 digit, harness 71/0 + E2E 8/0, freeze `57ee5f88…` 31/31 |
| Kohort 36 yatim + 2 nonpositif tidak auto-allocate/settle | **PASS guard** | delta 0, checkout satu-satunya alokator + amount>0, tanpa kode bukan kandidat, berkode yatim karantina + apply rollback, fixture 9/0 |
| Inventaris cron host bersama stbjkt | **PASS** | profil staging di host produksi, worker menit-an, disk 81% |
| 918/919/920, containment ON, checkout OFF, min=1, B14/CAPTURE false, Tripay deferred, D19/D35 | **PASS lestari** | tidak diubah Audit74; verifikasi ulang hari-H |

## 5) Residual jujur

- **Regresi kanonis deV2 503 atas freeze baru `57ee5f88…`
  NOT RUN.** Artefak suite lama gagal pemeriksaan risiko
  eksekusi di sesi worker C sehingga tidak diekstrak/dijalankan;
  diganti harness terdampak segar 71/0 + E2E 8/0. Regresi 503/0
  sebelumnya adalah atas freeze lama `b25183bf…` dan tidak
  diklaim berlaku atas freeze baru. Rerun kanonis lewat jalur
  yang disetujui perlu diputuskan parent/owner/auditor bila
  disyaratkan sebelum port v2New.
- **Grup total aktif ganda pre-existing 4 grup di masing-masing
  staging** (warganet + deV2, total aktif berkode 36/64,
  tabrakan dengan set deny segar 0). Bukan akibat deny-refresh,
  tidak dibersihkan Audit74, tidak diklaim PASS; residual lama
  untuk owner/auditor dan verifikasi hari-H.
- **Parkir cron staging + kunci produksi di jendela NOT RUN**:
  cron/forced-command staging masih terpasang dan berjalan di
  kedua host staging (termasuk host bersama stbjkt); kunci
  HMAC/pull/RO produksi belum dibuat dan identitas sumber
  produksi belum dipin dari state live. Keduanya gerbang
  eksekusi jendela, bukan pekerjaan yang boleh diklaim selesai
  dari staging.
- **Allowlist BANGKA produksi belum terpasang** dan smoke harga
  produksi 169000 belum dijalankan (port BLOCKED jendela);
  tanpa allowlist registrasi publik produksi fail-closed.
- Deny warganet staging tetap dari deV2 staging (count5), bukan
  snapshot otoritatif produksi; snapshot otoritatif produksi +
  dua generasi segar produksi adalah gerbang jendela.
  First-delivery P0 produksi tetap terbuka sampai port
  ter-scope terverifikasi per billing. Reboot host asli, tamper
  HMAC staging asli, dan kegagalan ekspor sisi sumber staging
  asli tidak diklaim Audit74 di luar bukti worker A.
- Suite penuh warganet tidak diulang hanya karena fixture deny
  berubah (cek terarah read-only §1); browser registrasi dan
  race registrasi-vs-add_cust residual Audit73 tidak ditutup
  Audit74 di luar E2E POST worker C.

## 6) Batas dan permintaan re-audit

Tanpa merge/pilot/rilis umum/capture/replay antrean lama/kirim
live/charge nyata. Produksi tidak dieksekusi; eksekusi hanya di
jendela masing-masing billing sesudah preflight hari-H PASS
(checklist `audit73-jadwal.md` terpin). Status tetap **HOLD
preflight, bukan RELEASE APPROVED**. Mohon re-audit independen
atas matriks §4 dan residual §5, khususnya: bukti tick
terjadwal gen30/gen42, freeze deV2 baru `57ee5f88…` dengan
regresi kanonis 503 NOT RUN, gerbang allowlist BANGKA + harga
169000, guard kohort yatim/nonpositif, dan gerbang parkir cron
staging + kunci produksi segar di jendela.
