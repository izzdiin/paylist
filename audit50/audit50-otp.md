# Audit50 — P1 OTP warganet + P2 session harness (staging saja)

**Tanggal:** 13 Des 2026 ±21:27–21:40 WIB. **Referensi:** audit ChatGPT
PR #8 `7673656985` (Audit49, PARTIAL/RELEASE HOLD), temuan P1
`member/login_otp.php` L44–66,100–127 + fallback live L13–18, dan P2
harness sesi chmod 666.
**Cakupan:** staging warganet saja (laptopgrt2, container
`warganet-staging` :3110). Tanpa produksi, tanpa pemeriksaan/patch
Tripay produksi, tanpa drop/mutasi `tokenwa`, tanpa restart daemon
Docker, tanpa merge/pilot/capture/replay/kirim live. Semua kiriman ke
stub loopback `127.0.0.1:18097` beridentitas terpaku. Log 918/919/920
tetap `logged` + `applied_at` NULL (3/3) awal–akhir, klaim nonfixture
utuh (spent 61, receipt 0), tabel `otp` legacy utuh (4 baris).
Status keseluruhan tetap **PARTIAL / RELEASE HOLD** menunggu re-audit.

## Berkas berubah (staging)

| Berkas | SHA-256 sebelum | SHA-256 sesudah | Mode |
|---|---|---|---|
| `member/login_otp.php` | `ed4107331b4f231b3dc6f61907ce4a322d4e10b41305d3e45c2a3943ddcbbfe0` | `d474cfde2b0a9c2a771563014a30dfaa19349ec2ea1451c81e5a72612d97b91f` | 644 `warganet:www-data`, `php -l` bersih |

Backup sebelum ubah, di luar webroot:
`/usr/local/app/app-warganet-staging/backup-audit50-20261213/` (700)
berisi `member__login_otp.php.pre-audit50.bak` (600, SHA = SHA sebelum)
dan `htaccess.bak` (600). `.htaccess` sesudah run pulih persis backup
(SHA cocok, 644, 0 baris `A50_`).

Skema staging ditambah satu tabel (migrasi idempoten
`a50/migration.sql`, rollback `DROP TABLE member_otp_challenge`):

```sql
CREATE TABLE member_otp_challenge (
  nomor varchar(20) NOT NULL, otp_hash char(64) DEFAULT NULL,
  status varchar(16) NOT NULL DEFAULT 'none',
  created_at int NOT NULL DEFAULT 0, expires_at int NOT NULL DEFAULT 0,
  attempts int NOT NULL DEFAULT 0, last_sent_at int NOT NULL DEFAULT 0,
  send_window_start int NOT NULL DEFAULT 0, send_count int NOT NULL DEFAULT 0,
  PRIMARY KEY (nomor)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

Tabel `otp` lama tidak disentuh karena masih dipakai
`mitra/tarik_saldo.php`; challenge member pindah ke tabel khusus ini.
Sesudah run tabel kosong (fixture tercleanup).

## Perbaikan P1

- **Lock transaksional per penerima.** Kirim dan verifikasi berjalan
  dalam transaksi dengan baris challenge `SELECT ... FOR UPDATE`
  (baris dipastikan ada lewat `INSERT ... ON DUPLICATE KEY` di dalam
  transaksi yang sama). Cek jeda/kuota, penggantian hash, increment
  attempts, dan konsumsi semuanya di dalam lock per nomor itu, jadi
  tidak ada lagi check/delete/insert tak atomik antar sesi. Kirim ke
  gateway dilakukan sesudah commit (challenge sudah ter-reserve),
  sehingga lock DB tidak ditahan selama curl.
- **Konsumsi atomik tepat satu.** Verifikasi benar menjalankan
  `UPDATE ... SET status='consumed', otp_hash=NULL WHERE nomor=? AND
  status='active' AND otp_hash=?` dan login hanya diberikan bila
  `affected_rows === 1`. Sesi kedua yang konkuren melihat status
  `consumed` dan ditolak generik.
- **Attempts + kuota persisten terbatas.** Maks 5 verifikasi gagal per
  challenge (mengikat semua sesi, bukan counter sesi), lalu `locked`
  dan hash dihapus. Kuota kirim maks 3 per 15 menit per nomor + jeda
  60 detik, disimpan di baris challenge (`send_count`,
  `send_window_start`, `last_sent_at`) sehingga tidak bisa direset
  dengan sesi baru atau sesudah konsumsi/kedaluwarsa.
- **Penyimpanan terlindungi.** OTP 6 digit (`random_int`) hanya
  disimpan sebagai HMAC-SHA256 `nomor:kode` ber-pepper env
  `A50_OTP_PEPPER` (≥32 karakter, dibuat per run, tidak dicetak, tidak
  ada di berkas). Kode tidak ada di respons, report, maupun log
  harness; harness membaca kode dari payload stub seperti penerima.
- **Regenerasi sesi.** `session_regenerate_id(true)` saat pending
  diikat (submit-otp) dan saat login sukses; cookie `HttpOnly` +
  `SameSite=Lax`. Sesi pending tetap bukan sesi login.
- **Respons generik.** Semua hasil kirim menjawab kalimat yang sama
  persis ("Jika nomor terdaftar, kode OTP akan dikirim…") untuk nomor
  tak terdaftar, di luar allowlist, jeda, kuota habis, gateway gagal,
  dan sukses. Semua kegagalan verifikasi menjawab kalimat generik yang
  sama untuk kode salah, kedaluwarsa, terkunci, sudah terkonsumsi,
  dan tanpa challenge.
- **Fallback live ditolak independen.** String gateway live dihapus
  dari berkas (grep `wawarga` di staging = 0). Satu-satunya tujuan
  yang diterima adalah env `A50_WA_GATEWAY_URL` berbentuk persis
  `http://127.0.0.1:<port>/send/message`, dan sebelum POST identitas
  stub wajib cocok (`GET /identity` =
  `PAYLIST-WA-STUB-IDENTITY-v1`). Penerima terpaku allowlist fixture
  env `A50_OTP_ALLOWED_NUMBERS`; pepper/allowlist/URL absen atau
  salah = fail-closed generik, tanpa challenge aktif, tanpa kiriman.
  Konsekuensi yang disengaja: sesudah `.htaccess` dipulihkan (env
  run dicabut), kirim OTP staging nonaktif sampai env stub+pepper+
  allowlist dipasang lagi — tidak ada jalur live yang bisa terpicu.

## Perbaikan P2 (session harness)

- Berkas sesi fixture dibuat di direktori terisolasi
  `/tmp/a50-sess-<acak>` (700 milik `www-data`, diaktifkan lewat env
  `A50_SESSION_SAVE_PATH` yang divalidasi pola ketat di
  `login_otp.php`), berkas sesi **mode 600 milik www-data** (bukan
  666), terbukti untuk sesi Apache, sesi preset harness, dan berkas
  hasil regenerasi.
- Cleanup saat gagal: `register_shutdown_function` harness menghapus
  berkas sesi terlacak dan fixture; dibuktikan dengan fase
  `cleanup-selftest` yang sengaja exit 1 — berkas sesinya terhapus.
  Runner juga memasang trap pemulihan `.htaccess`, mematikan stub,
  dan menghapus direktori sesi + berkas `/tmp/a50-*` di semua jalur
  keluar. Sesudah run stub 18097 mati (koneksi ditolak) dan `/tmp`
  host/container bersih dari sisa a50.

## Hasil uji (run3 bersih; run gagal dipertahankan)

Artefak lokal: `a50/login_otp.php`, `a50/login_otp.before.php`,
`a50/migration.sql`, `a50/scripts/` (stub, harness, runner),
`a50/logs/run1.log`, `run2.log`, `run3.log`, `ui-sim.log`.

| Bagian run3 | PASS | FAIL |
|---|---:|---:|
| Setup fixture + baseline 918/919/920, klaim, otp legacy | 2 | 0 |
| Deny tanpa env gateway | 3 | 0 |
| Deny env menunjuk URL live | 3 | 0 |
| Main OTP (rincian di bawah) | 35 | 0 |
| Isolated session P2 | 6 | 0 |
| Cleanup saat gagal (selftest) | 1 | 0 |
| Final 918/919/920 + klaim/otp utuh + fixture bersih | 3 | 0 |
| **Total harness** | **53** | **0** |
| Simulasi browser UI | 7 | 0 |

Main mencakup: GET form + cookie HttpOnly; nomor tak terdaftar dan
terdaftar di luar allowlist (generik, nol hit, tanpa challenge); kirim
sukses tepat 1 hit stub, hash 64 hex bukan plaintext, kode absen dari
respons/report, regenerasi sesi pending; jeda 60 detik lintas sesi;
attempts global 2 dari dua sesi; **dua sesi konkuren (curl_multi)
mengonsumsi kode sama: tepat satu 302, satu generik, status
`consumed`, sesi pemenang diregenerasi dan terautentikasi di
`index.php`**; pakai ulang ditolak; resend sesudah jeda (kode lama
mati, attempts terhitung); **resend vs verify konkuren** (resend tepat
1 hit, kode baru beda, kode lama sesudahnya selalu ditolak — pada run
ini verify kalah dari resend); kedaluwarsa generik + `expired`;
5x salah lintas sesi → `locked`, kode benar sesudahnya tetap ditolak;
kuota 3/15 menit habis (generik, nol hit) + reset jendela; kirim
konkuren dari kosong tepat 1 hit; kuota konkuren di batas tepat 1 hit
dan count tepat 3; gateway 500 (generik identik, challenge `failed`,
kode kiriman gagal tak bisa dipakai, retry langsung bisa dengan kuota
tetap terhitung); identitas stub salah (nol POST, challenge batal);
binding penerima (kode nomor lain ditolak, attempts nomor pending
naik).

Simulasi browser UI (Chromium Playwright `file://` atas render HTTP
staging, CDN distub route): `node --check` blok inline bersih, judul
dan form nomor/OTP/2 tombol ada, `validatePhoneNumber` (fungsi
tetangga satu blok) menolak awalan `0` dan menerima `62`, isian OTP
jalan, **pageerror nol** — 7 PASS / 0 FAIL
(`~/workspace/tmp-mobile-check/a50-wg-ui-sim.mjs`).

### Run gagal yang dipertahankan (jujur)

- **run1**: migrasi gagal karena titik koma di komentar SQL memecah
  pernyataan; tabel tidak terbentuk dan fase-fase fatal
  (`Table ... doesn't exist`), final baseline FAIL. Berkas baru sempat
  ter-deploy sebelum migrasi terbukti. Perbaikan: komentar tanpa titik
  koma, parsing migrasi membuang baris komentar, runner abort bila
  migrasi gagal, dan backup pra-audit50 tidak ditimpa pada rerun.
- **run2**: 34 PASS / 1 FAIL di main — FAIL kedaluwarsa adalah cacat
  harness (cookie hasil regenerasi dari request paralel resend-vs-
  verify tidak diambil kembali, jadi jar verifikasi basi tanpa
  pending), bukan cacat endpoint. Assertion tidak dilemahkan; jar
  diperbaiki lalu run3 bersih.

## Residual / NOT RUN

- **Provisioning env di luar staging: keputusan owner.** Kode ini
  fail-closed tanpa pepper + allowlist + stub loopback; memakainya di
  lingkungan mana pun yang butuh kirim nyata memerlukan desain
  provisioning pepper dan jalur gateway yang disetujui owner —
  tidak dikerjakan dan tidak diotorisasi di sini. Produksi tidak
  disentuh.
- **OTP mitra plaintext residual:** `mitra/tarik_saldo.php` masih
  memakai tabel `otp` plaintext dengan pola lama; di luar temuan P1
  member ini dan tidak diubah. Dicatat untuk keputusan owner.
- CSRF token pada form login OTP belum ditambah (di luar temuan
  Audit49); sesi diregenerasi dan cookie SameSite=Lax sebagai
  mitigasi parsial.
- Kirim WA nyata, OTP ke pelanggan, restart daemon Docker, Tripay
  produksi, drop `tokenwa`, merge/pilot/capture/replay: **NOT RUN**,
  tidak diotorisasi. D17/response-loss NOT RUN, D19 owner-handled,
  B14/CAPTURE HOLD.

Mohon **re-audit independen terarah** atas perbaikan P1 OTP + P2
session harness ini. Tanpa GO/merge/produksi/pilot/capture sampai
owner memutuskan sesudah re-audit. Status **PARTIAL / RELEASE HOLD**.
