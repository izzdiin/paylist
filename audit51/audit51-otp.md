# Audit51 — OTP warganet staging: admisi verifikasi, epoch, state, CSRF, pin stub

**Tanggal:** 13 Des 2026 ±21:57–22:10 WIB. **Referensi:** audit ChatGPT
PR #8 `7674414024` (Audit50, PARTIAL/RELEASE HOLD), temuan P1 OTP:
admisi hanya saat kirim, state `active` sebelum hasil gateway, CSRF
absen, identitas stub koneksi terpisah + port loopback bebas, migrasi
sesudah deploy.
**Cakupan:** staging warganet saja (laptopgrt2, container
`warganet-staging` :3110). Tanpa produksi, tanpa kirim live, tanpa
replay, tanpa publish/post GitHub, tanpa merge/pilot/capture. Semua
kiriman ke stub loopback terpaku `127.0.0.1:18097`. Log 918/919/920
tetap `logged` + `applied_at` NULL (3/3) awal–akhir, klaim nonfixture
utuh (spent 61, receipt 0), tabel `otp` legacy utuh (4 baris), tabel
challenge kosong dan fixture bersih sesudah run. Status keseluruhan
tetap **PARTIAL / RELEASE HOLD** menunggu re-audit.

## Berkas berubah (staging)

| Berkas | SHA-256 sebelum | SHA-256 sesudah | Mode |
|---|---|---|---|
| `member/login_otp.php` | `d474cfde2b0a9c2a771563014a30dfaa19349ec2ea1451c81e5a72612d97b91f` (audit50) | `7fc551d206ed53c525ba349f29d1bd2d9a23e6a44dda8604ba908b6cbce19889` | 644 `warganet:www-data`, `php -l` bersih |

Backup sebelum ubah, di luar webroot:
`/usr/local/app/app-warganet-staging/backup-audit51-20261213/` (700)
berisi `member__login_otp.php.pre-audit51.bak` (600, SHA = SHA sebelum)
dan `htaccess.bak` (600). `.htaccess` sesudah run pulih persis backup
(SHA cocok, 644, 0 baris `A5x_`), GET `login_otp.php` sesudah pulih
200, stub 18097 dan proxy sintetis 18098 mati, `/tmp` host dan
container bersih dari sisa a51.

Hash artefak lokal: `a51/login_otp.php` `7fc551d2…9889` (sama dengan
staging), `a51/login_otp.before.php` `d474cfde…91f1`,
`a51/migration.sql` `3f4d9598a1b489e28d27c94984abe129473972526d9078d141c1403ed63e3405`,
`a51/rollback.sql` `d0029d5c40b6f8c286cfc6cd0e0177924c8a9de1f8760d8976d9a26f3f2c55cd`,
`a51/scripts/a51-harness.php` `8043ab2c32b1d816779586e4d08060818bdefab0fc38ef7ecd52b776abc4c2e2`,
`a51/scripts/a51-run.py` `05314fdb5fc1c45afebc7ef46c6f9a86214fd42f790a5f959b4255dc8668fc6e`,
`a51/scripts/a51-stub.php` `914fe2be674718ee42fe5e67f2a4916522157f9993414c348a283806a1771dd2`,
`a51/scripts/a51-proxy.php` `cd136d082a4ae7e41be79e8cfd33c63f0c849659423402ef31505c6f3f64e0a0`,
UI sim `~/workspace/tmp-mobile-check/a51-wg-ui-sim.mjs`
`672a87ed8c845aed5eaf936966ddf00de1a69d76d92a5414a9ddbc090fa11bf1`.
Log: `a51/logs/run1.log`, `run2.log`, `ui-sim.log`.

## Migrasi dan validasi sebelum deploy

Urutan runner dibalik dari audit50: backup → migrasi aditif idempoten
(`generation bigint`, `config_epoch char(64)`, `reserved_at int`,
`finalized_at int`; dijalankan 2x) → validasi skema (engine InnoDB +
13 kolom tipe cocok) → deploy berkas hanya sesudah validasi PASS.
Migrasi/validasi gagal = abort sebelum deploy. Tabel `otp` lama tidak
disentuh. Rollback (`a51/rollback.sql`) tanpa pernyataan DROP:
pulihkan berkas dari `.bak`, normalisasi status
`reserved/sent/unknown/stale` menjadi `failed` + hash terhapus, kolom
aditif dibiarkan (kode lama mengabaikannya, baris/kuota utuh).

## Perbaikan per temuan Audit50

1. **Admisi verifikasi + epoch.** Kirim dan verifikasi sama-sama
   menuntut admisi staging eksplisit: skema valid, pepper, rahasia
   stub, stub terpaku persis, nomor di allowlist. Challenge menyimpan
   sidik epoch konfigurasi (allowlist terurut + URL/identitas/port
   stub + hash rahasia stub, di-HMAC pepper) saat di-reserve. Admisi
   dicabut atau epoch berubah saat verifikasi = kode benar pun ditolak
   generik dan challenge diinvalidasi `stale` + hash terhapus.
2. **State eksplisit + finalisasi generasi.** `reserved -> sent |
   failed | unknown`; hanya `sent` bisa diverifikasi. `sent` hanya
   sesudah bukti HMAC SUCCESS terikat nonce+generasi. Penolakan pasti
   (identitas tak terbukti, koneksi ditolak, HTTP non-200) = `failed`;
   timeout/putus/respons tak terbukti = `unknown`; keduanya menghapus
   hash, melepas jeda, kuota tetap terhitung. Finalisasi terikat
   generasi+status `reserved`+hash; kalah generasi = 0 baris + metrik
   `finalize_conflict`, state pengganti utuh. Reserved basi >45 detik
   disapu `unknown` pada verifikasi berikutnya; shutdown handler
   mencoba finalisasi `unknown` bila request mati di tengah kirim.
   Metrik teredaksi (`event`, hash pendek nomor, generasi, outcome)
   ke berkas 600 pola terpaku atau `error_log`; tanpa OTP, pepper,
   rahasia stub, atau nomor utuh.
3. **CSRF + cookie + strict mode.** Token CSRF terikat sesi wajib pada
   kedua POST, dirotasi saat pending diikat dan login sukses;
   Origin/Referer bila hadir wajib se-host. Cookie `HttpOnly` +
   `SameSite=Lax` + `Secure` pada HTTPS, `session.use_strict_mode` +
   `use_only_cookies`, regenerasi sesi saat pending dan login.
4. **Pin stub + proxy mati.** Satu-satunya tujuan yang diterima env
   persis `http://127.0.0.1:18097/send/message`; identitas stub wajib
   bukti HMAC rahasia stub atas nonce, bukti SUCCESS terikat
   nonce+generasi. Curl `CURLOPT_PROXY ''` + `CURLOPT_NOPROXY '*'` +
   protokol HTTP saja, sehingga env proxy sintetis tidak membelokkan.
5. **Skema invalid fail-closed.** Validasi skema sebelum admisi kirim
   maupun verifikasi; tidak cocok = generik tanpa tulis DB (challenge
   `sent` yang ada tidak dihancurkan) dan tanpa kiriman.

Fondasi audit50 dipertahankan: lock transaksional per penerima,
konsumsi atomik tepat satu, attempts maks 5 dan kuota 3/15 menit +
jeda 60 detik persisten, hash HMAC ber-pepper, respons generik, tanpa
fallback gateway live (grep `wawarga` di berkas ter-deploy = 0).

## Hasil uji (run2 bersih; run1 gagal dipertahankan)

| Bagian run2 | PASS | FAIL |
|---|---:|---:|
| Setup fixture + baseline 918/919/920, klaim, skema | 3 | 0 |
| Main (rincian di bawah) | 59 | 0 |
| Index-auth sesi default | 2 | 0 |
| Prepare challenge aktif (6x) | 6 | 0 |
| Verifikasi sesudah cabut allowlist/stub/pepper + epoch allowlist/rahasia/pepper berubah (6x5) | 30 | 0 |
| Skema invalid fail-closed | 5 | 0 |
| Env proxy sintetis | 2 | 0 |
| Pin port salah + URL live ditolak | 2 | 0 |
| Listener terganti (restart stub port sama, HMAC salah) | 2 | 0 |
| Rollback salinan tanpa DROP | 4 | 0 |
| Final 918/919/920 + klaim/otp utuh + fixture bersih + metrik | 6 | 0 |
| **Total harness** | **121** | **0** |
| Simulasi browser UI | 8 | 0 |

Main mencakup: GET + hidden CSRF; cookie HTTP tanpa Secure dan HTTPS
(`X-Forwarded-Proto: https`) dengan Secure+HttpOnly+SameSite=Lax;
fiksasi PHPSESSID pilihan klien tidak diadopsi; CSRF kirim tanpa
token/token salah/cross-origin Origin/Referer (generik, nol hit,
tanpa challenge, metrik `csrf_reject`); tak terdaftar/di luar
allowlist; kirim sukses state `sent` generasi+epoch+reserved/finalized
terisi, sesi diregenerasi, token dirotasi, kode absen dari
respons/report/metrik, berkas sesi terisolasi 600 www-data; jeda
lintas sesi; CSRF verifikasi kode benar tanpa token/cross-origin
ditolak tanpa attempts; attempts global; konsumsi konkuren tepat
satu + sesi pemenang diregenerasi berisi `nomor_whatsapp`; pakai ulang
ditolak; **state `reserved` teramati nyata selama gateway lambat dan
verifikasi kode benar saat reserved ditolak, lalu finalisasi ke
`sent` dan kode diterima**; **race finalisasi generasi** (generasi
lama masih terbang, pengganti `sent`, finalisasi lama kalah tanpa
mengubah state pengganti, metrik `finalize_conflict`, kode lama
ditolak, kode pengganti diterima); gateway 500 `failed` + retry;
identitas salah nol POST `failed`; respons malformed dan bukti HMAC
SUCCESS salah `unknown` + retry; **timeout gateway nyata 5,1 detik
`unknown`** + kode ditolak + retry; reserved basi >45 detik disapu
`unknown` saat verifikasi; kedaluwarsa; locked 5x; kuota 3/15 menit
+ reset jendela; kirim konkuren tepat satu; binding penerima.
Index-auth membuktikan login_otp → `index.php` terautentikasi pada
konfigurasi sesi default.

Admisi/epoch (prepare challenge `sent` aktif, lalu env diubah):
cabut allowlist, cabut stub, cabut pepper, allowlist diperluas
(epoch berubah walau nomor tetap diizinkan), rahasia stub dirotasi,
pepper dirotasi — keenamnya kode benar ditolak generik, challenge
`stale` + hash terhapus, percobaan kedua tetap ditolak, metrik
penolakan tercatat.

Skema invalid: kolom `reserved_at` di-rename pada tabel fixture,
kirim dan verifikasi kode benar generik fail-closed, nol hit, baris
utuh tanpa tulis DB; sesudah kolom dipulihkan kode yang sama
diterima. Env proxy (`http_proxy`/`https_proxy`/`all_proxy` +
varian kapital ke proxy sintetis 18098): kirim tetap ke stub terpaku,
nol hit proxy. Pin: URL port 18098 dan URL live ditolak generik, nol
hit stub/proxy, tanpa challenge. Penggantian listener diuji dengan
me-restart proses stub yang sama di port terpaku 18097 dengan rahasia
berbeda: bukti HMAC identitas salah, nol POST, state `failed`,
metrik `identity_unproven`; stub lalu dipulihkan. Rollback diuji pada
salinan tabel: `reserved/sent/unknown/stale` menjadi `failed` hash
kosong, `consumed`/baris/kuota/generasi/kolom dipertahankan, tabel
asli tidak disentuh. Metrik akhir 99 baris, event
`csrf_reject, admission_denied_send, reserved, gateway_outcome,
send_throttled, verify, finalize_conflict, reserved_stale_swept,
admission_denied_verify, challenge_stale`; grep runner membuktikan
tanpa pepper/rahasia stub (lama dan rotasi) dan tanpa nomor fixture
utuh; berkas metrik 600 www-data, direktori sesi 700.

Simulasi browser UI (Chromium Playwright `file://` atas render HTTP
staging, CDN distub route): `node --check` blok inline bersih, judul,
form nomor/OTP/2 tombol, hidden `csrf_token` 64hex,
`validatePhoneNumber` menolak awalan `0` dan menerima `62`, isian OTP
jalan, **pageerror nol** — 8 PASS / 0 FAIL.

### Run1 gagal yang dipertahankan (jujur)

Run1: main 53 PASS / 5 FAIL, rollback-copy 1 FAIL, final 1 FAIL.
Penyebabnya cacat harness, bukan endpoint: `curl_multi` belum didorong
sehingga request gateway lambat belum sampai saat state `reserved`
dipolling (uji race generasi sebagian lolos secara kebetulan dan
metrik `finalize_conflict` absen); cek index kalah oleh
session-save-path terisolasi yang hanya dibaca `login_otp.php`; cek
rollback menghitung kata DROP di komentar. Perbaikan harness: multi
didorong 0,6 detik, assertion reserved generasi lama diperketat, fase
index-auth terpisah dengan sesi default, cek DROP sesudah komentar
dibuang. Assertion tidak dilemahkan; run2 bersih 121/0 + UI 8/0.

## Residual / NOT RUN

- **Impostor proses terpisah: NOT RUN.** Penulisan berkas listener
  impostor terpisah pernah ditolak kebijakan keamanan dan tidak
  dibuat. Penggantian listener hanya diuji dengan me-restart proses
  stub yang sama di port terpaku mode rahasia salah + bukti HMAC
  salah. Listener asing yang merebut port sebelum stub sah jalan
  tidak diuji runtime; mitigasi yang terbukti adalah pin port +
  bukti HMAC identitas/SUCCESS.
- **Crash paksa + shutdown handler: NOT RUN runtime.** Worker Apache
  tidak di-kill di tengah kirim. Yang terbukti: reserved basi >45
  detik disapu `unknown`; shutdown handler ada di kode tetapi belum
  dibuktikan runtime. Jalur exception `Throwable` di kirim/verifikasi
  juga NOT RUN runtime (timeout/malformed/HMAC salah terbukti masuk
  `unknown`); metrik exception ada di kode.
- `Secure` cookie bergantung `HTTPS`/`X-Forwarded-Proto`; header
  forwarded yang bisa dispoof di belakang proxy tak tepercaya adalah
  residual desain yang perlu keputusan owner untuk lingkungan nyata.
- Provisioning pepper/rahasia stub/allowlist di luar staging adalah
  keputusan owner; tanpa env lengkap endpoint fail-closed dan tidak
  ada jalur kirim live. Produksi tidak disentuh.
- OTP mitra plaintext (`mitra/tarik_saldo.php`, tabel `otp`) residual
  terpisah, tidak diubah.
- Di luar cakupan run ini dan tetap NOT RUN: egress P1 live/restart
  daemon, digest per berkas C1/C2, C3, Tripay produksi, `tokenwa`,
  regresi finansial kanonis manifest segar, kirim WA nyata,
  merge/pilot/capture/replay. D17/response-loss NOT RUN, D19
  owner-handled, B14/CAPTURE HOLD.

Mohon **re-audit independen terarah** atas perbaikan P1 OTP audit51
ini. Tanpa GO/merge/produksi/pilot/capture sampai owner memutuskan
sesudah re-audit. Status **PARTIAL / RELEASE HOLD**.
