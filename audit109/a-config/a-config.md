# Audit109 jalur A — config PHP runtime (GO2 re-audit 7878617790)

Status: **kandidat staging/iso saja. Produksi tidak dimutasi, staging
tidak dideploy/di-cutover, tidak dipublish/diposting.** Rotasi
kredensial WG diambil owner, tidak dikerjakan di sini. Status
keseluruhan tetap NO-GO / RELEASE HOLD; dokumen ini bukan GO cutover.

## Perbaikan dari kandidat audit108

1. **CLI failure exit nonzero.** `a109_config_fail()` membedakan SAPI:
   CLI/phpdbg menulis `Service unavailable.` ke STDERR lalu `exit(1)`;
   web `503` + body generik lalu `exit(1)`. Tidak ada `die(string)`
   (yang exit 0 di CLI). Terbukti runtime: semua kasus negatif CLI
   rc=1, web missing-.env 503.
2. **Include/install map eksplisit konsisten.** Nama berkas kandidat =
   nama install final, tidak ada nama `*_failclosed` yang tersisa:
   - `candidate/env_loader.php` → `/var/www/html/env_loader.php`
     (host stbjkt: `/usr/local/app/deV2/html/env_loader.php`)
   - `candidate/db_config.php` → `/var/www/html/db_config.php`
     (host: `/usr/local/app/deV2/html/db_config.php`);
     isinya `require_once(__DIR__ . '/env_loader.php')` persis.
   - `/var/www/.env` (mount ro yang sudah ada) ditambah kunci
     `DB_CONFIG_PHASE`, `DB_ROLE`, `DB_TLS_MODE` (+`DB_TLS_CA` bila
     require-verify); mode ditgetatkan 644 → 640 saat cutover.
   - `/var/www/tls/deV2-db-ca.pem` mount ro baru (provisioning CA GO
     terpisah; belum ada di staging).
   - Tidak ada berkas lain yang diubah. Probe read-only 2026-12-20:
     190 berkas meng-include `db_config.php`; yang meng-include
     `env_loader.php` hanya `db_config.php`, `functions/email.php`,
     `wa/wa_auth.php`, `cron/email.php`, `member/login.php`;
     satu-satunya pemanggil `v2_env(DB_*)` adalah `db_config.php`
     lama sendiri. Pemanggil `v2_env` non-DB aktual:
     `SMTP_USER/PASS`, `WA_BASIC_AUTH_USER/PASS`, `RECAPTCHA_SECRET`,
     `REGISTRASI_PUBLIK_ROUTER` (8 panggilan dengan default, 8 tanpa).
     Signature + default `v2_env($key,$default=null)` dipertahankan;
     kunci `DB_*`/`INVOICE_DB_*` lewat `v2_env` ditolak. Perubahan
     perilaku disengaja: `.env` hilang/malformed kini gagal tertutup
     juga untuk pemanggil non-DB (email/wa/login), bukan default diam.
     Tidak ada jalur koneksi alternatif ke produksi: satu-satunya
     `mysqli_real_connect` di `db_config.php`, target terpin.
3. **Dua fase config.** `DB_CONFIG_PHASE` + `DB_ROLE` wajib eksplisit,
   tanpa default:
   - `phase1-containment` / `legacy-web`: principal legacy staging
     `dev2_stg` (`CURRENT_USER()=dev2_stg@%`) HANYA untuk containment
     staging; TLS `require-verify` atau pengecualian eksplisit
     `plaintext-staging-exception` (keputusan owner terbatas untuk
     containment staging terisolasi saat ini, bukan penerimaan final).
     Legacy **tidak** dipin sebagai keadaan final.
   - `phase2-final`: principal dedicated restricted per peran —
     `notify`=`qris_notify_v2@172.%`, `worker`=`a106_worker_v2@172.%`,
     `cli`=`a106_writer_v2@172.%`, `web`=`a106_web_v2@172.%`
     (nama mengikuti provisioning restricted audit106 v2 +
     `HOST_PATTERN=172.%`; perubahan nama saat provisioning staging =
     re-pin eksplisit di bawah GO, bukan fallback). TLS hanya
     `require-verify`; principal legacy dan plaintext ditolak
     pre-connect. Pemanggil lain tidak boleh diarahkan ke grant
     legacy lebar; entri yang belum punya peran final tetap di
     phase1 di bawah hold, bukan diam-diam memakai legacy sebagai final.
   - Fase/peran asing, kombinasi silang (legacy di phase2, final di
     phase1), dan pin yang di-pre-define pemanggil dengan nilai lain:
     semua ditolak pre-connect.
   - Rollback tetap fail-closed/held: perbaiki `.env`/pasangan berkas
     kandidat di bawah hold yang sama; **tidak** memulihkan pasangan
     lama ber-default produksi selagi ingress terbuka.
4. **Probe allowlist literal/enum + boolean.** `allowlist_probe.py`
   wajib `--format env|define` eksplisit (tidak disimpulkan dari teks
   `define()`). Output hanya literal persis dalam himpunan disetujui
   per kunci atau `<redacted-unexpected>`, boolean
   `matches_approved_literal`/`phase_role_user_match`/
   `target_host_schema_match`/`db_password_present`, metadata berkas,
   dan flag malformed/duplikat. Nilai tak terduga selalu teredaksi,
   termasuk secret sintetis format-valid (alfanumerik di
   `DB_NAME`/`DB_USERNAME`, lowercase di `APP_ENV`, dst. — teruji).
   `parse_ok_format` hanya berarti terparse sebagai format yang
   dinyatakan, **bukan** bukti config efektif aplikasi. Kunci di luar
   allowlist tidak keluar sama sekali.
5. **Error generik termasuk warning mysqli.** `MYSQLI_REPORT_OFF` +
   `@` pada init/options/ssl_set/real_connect/query/charset; log hanya
   kode `A109-*`, tanpa nilai config/host/user/pesan driver. Teruji
   pada wrong-password, bad-CA, DB-down: output hanya
   `Service unavailable.` + kode.

Temuan runtime tambahan: alias `CURRENT_USER() AS current_user` pada
kandidat audit108 adalah syntax error MariaDB (kata reserved) —
query identitasnya selalu gagal. Kandidat ini memakai alias
`db/cu/ver/prt/sid`; terbukti di DB disposable 11.4.14.

## Runtime yang dipakai (bukti, bukan asumsi)

- deV2 aktual (probe read-only stbjkt 2026-12-20 08:59 WIB):
  container `deV2` image `sha256:5670c236aa85...` (`html-iqra:latest`),
  PHP 8.4.27 arm64, mount `.env` ro + `html` rw. Cek image persis ini
  (`harness/remote_exact.sh`, container disposable `--network none`):
  `php -l` kedua berkas PASS, missing-.env CLI rc=1 generik,
  wrong-target CLI rc=1 generik — **PASS=4 FAIL=0**
  (`logs/harness-exact-stbjkt.log`).
- Stack disposable penuh di laptopgrt2 (`harness/remote_iso.sh`):
  network `172.20.0.0/24` gw `172.20.0.1` (pin kandidat persis),
  MariaDB `mariadb:11.4.14` (versi persis deV2-db-iso, tmpfs),
  PHP `html-v2-php8:latest` 8.4.28 x86_64 (patch/arch beda dari deV2
  8.4.27 arm64 — dicatat jujur; lint+CLI-negatif dibuktikan di image
  persis di atas), proxy TCP penghitung attempt
  `172.20.0.1:3307` → DB, sertifikat sintetis (CA baik/buruk, SAN
  benar/salah, kedaluwarsa), user sintetis per fase/peran
  (final `REQUIRE SSL`). Semua dibersihkan sesudah jalan
  (container/network/workdir nol sisa).
- Riwayat run iso disimpan, bukan disembunyikan: run1 gagal 9 kasus
  karena race harness (ping lolos di temp-server init MariaDB);
  run2 dihentikan sesudah `A109-ID-MISSING` membongkar bug alias
  reserved di atas; run3 PASS=35 FAIL=2 (mount symlink harness +
  sertifikat SAN-salah tetapi CN-benar diterima mysqlnd — verifikasi
  identitas mysqlnd jatuh ke CN, jadi provisioning wajib CN+SAN
  benar dan fixture identitas salah harus salah dua-duanya).
  Log: `logs/harness-iso-run1-failed.log`,
  `logs/harness-iso-run2-idmissing.log`,
  `logs/harness-iso-run3-2fail.log`.

## Hasil harness

- Lokal probe+statis (`harness/harness_local.py`): **PASS=34 FAIL=0**
  (`logs/harness-local.log`).
- Image persis deV2 (`logs/harness-exact-stbjkt.log`): **PASS=4 FAIL=0**.
- Iso disposable laptopgrt2 (`logs/harness-iso-laptopgrt2.log`):
  **PASS=37 FAIL=0 NOTRUN=0**, sisa container/network 0/0; cakupan: php -l; positif phase1
  plaintext-exception + require-verify dan phase2
  notify/worker/cli/web connect (tepat 1 attempt, identitas+charset
  lolos); negatif nol-connect (attempt=0, CLI rc=1, generik):
  missing/unreadable-000/writable-group/malformed/duplicate/
  wrong-host/wrong-schema/legacy-di-phase2/plaintext-di-phase2/
  final-di-phase1/fase-asing/peran-asing/TLS-mode-hilang/
  CA-file-hilang/symlink/docroot-.env/process-env/`v2_env` kunci DB;
  `v2_env` non-DB default+hadir; negatif tepat-1-attempt tanpa
  retry/fallback: bad-CA, wrong-password, identity
  `CURRENT_USER` mismatch, wrong-SAN, expired-cert, DB-down;
  web missing-.env 503 generik.

## NOT RUN / residual jujur

- **NOT RUN**: cutover staging aktual (butuh GO owner + hold/drain
  terverifikasi); provisioning TLS CA/sertifikat deV2-db-iso +
  `REQUIRE SSL` principal final di staging aktual; smoke aplikasi
  staging (login/checkout-OFF/worker) dengan kandidat terpasang;
  valid-connect di image persis deV2 (8.4.27 arm64) — connect/TLS
  dibuktikan di PHP 8.4.28 x86_64 + MariaDB 11.4.14 persis, lint dan
  CLI-negatif di image persis; rotasi kredensial WG (owner).
- Plaintext phase1 adalah residual tercatat sampai provisioning TLS;
  bukan keadaan aman final. Pool legacy `dev2_stg@%` tanpa SSL tetap
  ada di staging sampai phase2 terprovisi.
- Pin IP/versi kaku: recreate network/upgrade patch MariaDB memblokir
  staging sampai owner me-re-pin — disengaja.
