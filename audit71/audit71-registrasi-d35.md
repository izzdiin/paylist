# Audit71 item 3+4 — Registrasi v2New/deV2 propagasi router terverifikasi PASS staging, D35 deV2 alert nonaktif PASS; produksi tidak disentuh

**Tanggal:** 16 Desember 2026, ±06:01–06:12 WIB. **Worker item 3+4.**
Acuan: review independen Audit70 `7752367061` dan keputusan owner
`7752473437` butir 3 (registrasi v2New) + butir 4 (D35 deV2).
**Lingkup staging deV2 saja** (stbjkt, container `deV2` :4600, DB
`deV2`): tanpa kirim live, tanpa replay, tanpa charge, checkout OFF,
containment tidak diubah. Produksi v2New/warganet tidak dimutasi
(cron produksi di crontab root hanya dibaca, tidak dijalankan).
Log **918/919/920 lestari** `logged`, `amount=NULL`,
`applied_at=NULL` awal–akhir; **42 baris alert historis lestari**
digest identik awal–akhir.

**Hasil persis: harness helper+guard 21 PASS / 0 FAIL; E2E
registrasi+alokasi 10 PASS / 0 FAIL.** Deploy 4 berkas lewat wrapper
resmi `paylist-staging-deploy.sh` generation **12522**, DEPLOY-OK,
fence bersih, backup `.bak` di luar webroot
`/usr/local/app/deV2/backup-audit71-20261216/` (mode 700; crontab
backup 600, `.bak` berkas 600).

| Berkas | SHA256 basis → live |
|---|---|
| `regist/index.php` | `57a2ccee…` → `4cc0ed6e…` |
| `regist/proses_registrasi.php` | `55464b41…` → `389970eb…` |
| `functions/router_scope.php` | `a2596cc2…` → `1d1fd7fe…` |
| `bayarQR/qris_match.php` | `60e246d2…` → `e85f52b0…` |

`bayarQR/alert_worker.php` tidak diubah (`00131207…`).
Mode/owner live keempat berkas 644 www-data:www-data (standar
wrapper; sebelumnya 644 root:root). Diff + alat harness di
`audit71-work/` (`patch.diff`, `harness-a71.php`, `e2e-a71.sh`,
`verify-e2e-a71.php`, `deploy.log`), tidak diterbitkan.

## A. Registrasi: propagasi router/tenant terverifikasi — PASS staging

Celah lama (audit69-C §1 butir 4): `regist/index.php` sudah
memverifikasi router (sesi terkunci untuk non-super-admin, dropdown
tervalidasi untuk super admin/publik) dan menulis `pelanggan.router`,
tetapi **tidak** menulis `proforma.router` (NULL → snapshot
`__default__` saat alokasi). `regist/proses_registrasi.php` lebih
parah: tanpa sesi, tanpa router sama sekali, kedua kolom NULL.

Perbaikan minimum, satu helper bersama agar kedua caller tidak
berbeda perilaku:

1. **`rs_verifiedRegistrationRouter()`** baru di
   `functions/router_scope.php`: non-super-admin terkunci ke sesi
   router yang diizinkan (POST diabaikan, anti-tamper; akun tanpa
   router ditolak); super admin/publik wajib router persis ada di
   tabel `router`; kosong/unknown/case-beda ditolak;
   **`__default__` tidak pernah menjadi router registrasi** (tidak
   ada otorisasi eksplisit default di jalur ini, jadi registrasi
   tanpa tenant terverifikasi ditolak, bukan jatuh diam-diam ke
   default atau merchant mana pun); label wajib resolve ke tepat
   satu merchant terdaftar lewat `qris_d36_resolve_merchant_id()` —
   tidak dikenal atau ambigu (alias dimiliki >1 merchant) ditolak
   **sebelum INSERT apa pun**.
2. **`regist/index.php`**: blok router POST diganti panggilan helper;
   `proforma` INSERT kini menulis `router` yang sama dengan
   pelanggan. Markup/UI tidak diubah.
3. **`regist/proses_registrasi.php`**: `session_start()` + helper
   yang sama (tolak = HTTP 422 tanpa INSERT); `pelanggan.router` dan
   `proforma.router` ditulis; audit event mencatat router + aktor
   sesi/publik.
4. Baris lama **tidak di-backfill**: proforma `router IS NULL` tetap
   **332** (300 PAID + 32 UNPAID) sebelum dan sesudah; tidak ada
   assign BANGKA diam-diam ke data lama.

Konsekuensi yang disengaja: router staging `zdin` ada di tabel
router dan punya 1 pelanggan, tetapi **belum punya merchant
terdaftar**, jadi registrasi `zdin` kini ditolak fail-closed sampai
merchant-nya dibuat eksplisit lewat jalur resmi. Itu perilaku yang
diminta keputusan owner (tolak unknown), bukan fallback ke BANGKA.
Untuk port produksi: merchant BANGKA wajib sudah dibuat di jendela
(DDL → create merchant → port), kalau tidak registrasi produksi
akan menolak semua tenant — urutan itu memang sudah rencana jendela.

### Bukti uji registrasi + alokasi

Harness helper (di container deV2, fixture dibersihkan): publik
BANGKA ok dengan merchant `mid_6d150e02…` yang sama dengan resolve;
spasi tepi ter-trim; unknown/kosong/null/`__default__`/case-beda/
zdin semua ditolak; **ambigu** dibuktikan dengan alias BANGKA
merchant kedua di dalam transaksi (helper menolak, rollback, resolve
pulih, alias fixture 0); sesi terkunci fixture operator BANGKA
mengabaikan POST zdin; sesi di luar izin jatuh ke izin pertama;
akun tanpa router ditolak walau POST BANGKA.

E2E HTTP `proses_registrasi.php` di staging: unknown, tanpa router,
`__default__`, zdin → **422** tanpa INSERT (hanya 1 pelanggan
fixture lahir dari 5 POST); BANGKA → 200 "Registrasi berhasil",
`pelanggan.router=BANGKA`, **`proforma.router=BANGKA`**,
snapshot merchant alokasi `mid_6d150e02…` (bukan `__default__`,
source `allocation`), kode unik lahir 151 dengan total 151200
(mod 200, kelas v2New ≥200), alokasi ulang mempertahankan kode.
Fixture proforma+pelanggan dihapus sesudah verifikasi (generasi
alokasi append-only 1 baris dan audit_log fixture tetap, hanya
dihitung); fixture akhir 0.

UI: markup tidak disentuh. Render GET `regist/index.php` 200,
dropdown router berisi BANGKA + zdin, 1 blok script inline lolos
`node --check`, POST tanpa reCAPTCHA tetap ditolak gerbang captcha
sebelum router (tanpa INSERT). Simulasi browser klik-through
**NOT RUN** (tidak ada perubahan UI; jalur POST sukses `index.php`
tidak bisa diuji tanpa captcha + akan memicu WA notifikasi —
sengaja tidak dijalankan; logika router-nya helper yang sama persis
dengan yang teruji E2E lewat caller kedua).

## B. D35 deV2: alert nonaktif tiga lapis — PASS staging

Pola D35 warganet (audit53) diterapkan ke deV2, urutan
snapshot → parkir cron → config off → deploy guard → verifikasi:

1. **Cron alert diparkir persis satu baris**: backup crontab root
   `crontab-root.bak-20261216-audit71` (sha256 `ea1be00a…`, di luar
   webroot), diff tepat 1 baris — baris
   `*/5 * * * * sleep 45; /usr/local/bin/paylist-dev2-cron.sh alert …`
   menjadi komentar `# AUDIT71-D35-PARKED 2026-12-16: …`. Enam cron
   lain utuh (trafik, cronetter, cek_storage, backup-to-drive,
   trim-wa-media, cleanup_traffic_logs).
2. **Config `enabled=0`**: `qris_alert_config` 1 baris, update
   affected=1, sha256 nomor tujuan tidak berubah
   (`76b0002f…75483`, nomor tidak dicetak).
3. **Guard flush**: `qris_alert_flush()` kini memeriksa `enabled`
   di awal, **sebelum** fence/reaper/klaim/kirim; nonaktif atau
   config tidak terbaca = return
   `{reaped:0,sent:0,failed:0,requeued:0,cancelled:0,deadline_hit:0,disabled:1}`
   tanpa mutasi antrean, dari pemanggil mana pun.

### Bukti nol dispatch, antrean lestari

- Flush langsung di container: `disabled:1`, sent/reaped/cancelled
  0; enqueue sintetis `qris_ambiguous_alert(999999071)` NO-OP,
  baris sintetis 0.
- Worker manual lewat wrapper resmi
  (`paylist-dev2-cron.sh alert`, generation 12534): child
  `alert nonaktif, lewati`, exit 0, ACK-OK, fence bersih.
- Jalur terjadwal: tick terakhir 06:05 (generation 12517, sudah
  `alert nonaktif` karena config off mendahului tick-nya); batas
  cron 06:10:45 dilewati — log worker tetap **10501 baris** pada
  06:11:29, tidak ada tick baru. Nol dispatch keluar.
- Antrean historis **42 baris** (sent 6, failed 12, cancelled 24,
  pending 0, sending 0), digest utuh
  `0ffc7e7e0ef272753114dea6948fce8307e06a256c0c1f46f1a512494157ab74`
  **identik** awal, sesudah config off, sesudah harness, dan akhir.
  Tanpa hapus, tanpa replay. Registry/alias merchant tetap 50/52.
- Smoke akhir: root 302, regist 200, notify GET 405; fence/intent
  tidak ada (bersih).

Produksi: tidak ada cron alert dipasang dan tidak ada seed
`enabled=1` disentuh di pekerjaan ini; kewajiban seed produksi
`enabled=0` + tanpa cron alert tetap gerbang preflight port
(keputusan owner butir 4), belum dieksekusi di produksi.

## Matriks PASS / FAIL / NOT RUN

| Butir | Status | Bukti |
|---|---|---|
| Propagasi router terverifikasi kedua caller registrasi | **PASS** staging | helper bersama, E2E proforma.router=BANGKA |
| Tolak unknown/ambigu/kosong/case-beda | **PASS** | harness 21/0 + E2E 422 ×4 |
| `__default__` hanya terotorisasi eksplisit | **PASS** | tidak ada jalur default; `__default__` ditolak, snapshot bukan default |
| Tanpa assign BANGKA diam-diam / backfill lama | **PASS** | proforma NULL tetap 332, zdin ditolak bukan dialihkan |
| Alokasi invoice tenant benar | **PASS** | kode 151, total mod 200, snapshot merchant BANGKA, idempoten |
| UI registrasi | **PASS** render + node --check; klik-through browser **NOT RUN** (UI tidak diubah, POST sukses index terhalang captcha/WA) | GET 200 dropdown utuh |
| D35 enabled=0 | **PASS** | affected=1, nomor tujuan utuh |
| Parkir cron alert persis, cron lain utuh | **PASS** | diff 1 baris, 6 cron lain aktif, batas 06:10 tanpa tick |
| Guard flush sebelum claim/send | **PASS** | flush langsung disabled:1 nol mutasi |
| 42 baris historis lestari tanpa hapus/replay | **PASS** | digest identik awal–akhir |
| Jalur disabled langsung + terjadwal nol dispatch | **PASS** | flush disabled, worker manual nonaktif, tick terjadwal berhenti |
| 918/919/920 lestari | **PASS** | logged/NULL/NULL awal–akhir |
| Regresi kanonis deV2 penuh | **NOT RUN** | hanya harness terarah 21/0 + E2E 10/0 + smoke; freeze qris_match berubah `60e246d2…`→`e85f52b0…`, suite penuh wajib sebelum port |
| Port produksi registrasi + seed alert produksi | **BLOCKED** jendela/gerbang lain | merchant BANGKA + DDL dulu; bukan RELEASE APPROVED |

Status tetap **PARTIAL / RELEASE HOLD**. Item 3+4 tertutup di
staging deV2; yang tersisa untuk kedua butir ini adalah regresi
kanonis atas freeze baru dan port dalam jendela yang terotorisasi,
bukan pekerjaan staging tambahan.
