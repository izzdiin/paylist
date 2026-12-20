# Audit108 jalur A — fail-closed config deV2 + allowlist probe + proposal rotasi WG

Status: **kandidat staging/iso saja. Produksi tidak dimutasi, staging tidak
dideploy/di-cutover, tidak dipublish/diposting.** Gate #6/#12 tetap hard
blocked sampai kandidat ini terpasang lewat cutover ber-GO owner eksplisit
+ hold terverifikasi (re-audit `review-7878066769.txt` butir 1–2).
Dokumen ini membedakan tegas config saat ini vs kandidat.

## Sumber

- Re-audit 7878066769 butir 1 (fallback cross-environment) dan butir 2
  (insiden kredensial staging WG, allowlist-output, rotasi terpisah GO).
- Audit107 `target-identity.md`: deV2 efektif = deV2-db-iso MariaDB
  11.4.14, `DB_HOST=172.20.0.1:3307`, `DB_USERNAME=dev2_stg`,
  `DB_NAME=deV2`, INVOICE sama; default kode lama bila `.env` hilang =
  host/user/skema produksi v2New; TLS aplikasi plaintext
  (`Ssl_cipher` kosong, `require_secure_transport=0`, tanpa REQUIRE SSL);
  `.env` di `/var/www/.env` (ro, 644 root:root); egress deV2 ter-allowlist.
  WG staging = laptopgrt2 MariaDB 11.8.9, skema `warganet_staging`,
  user `warganet_stg`, 74 trigger definer `warganet_stg@172.%`.

## Kandidat (`candidate/`)

1. `env_loader_failclosed.php` — pengganti `env_loader.php` saat cutover.
   - Satu path wajib `/var/www/.env` (luar docroot). Path alternatif
     docroot dihapus; process-env tidak dibaca; tidak ada default apa pun.
   - Parse ketat, gagal tertutup: hilang, bukan regular file, symlink,
     unreadable (termasuk mode 000), writable group/other, kosong/oversize,
     BOM, baris malformed, kunci lowercase/berindentasi, kutip tak tertutup,
     kunci duplikat, karakter kontrol.
   - `v2_env()` tetap untuk pemanggil non-DB, tetapi kunci `DB_*` /
     `INVOICE_DB_*` dilarang lewat jalur itu (anti baca-tanpa-validasi).
   - Fungsi murni `a108_parse_env_file` / `a108_validate_target` /
     `a108_verify_identity` agar harness iso bisa menguji fixture
     disposable tanpa menyentuh path terpin atau membuka koneksi.
2. `db_config_failclosed.php` — pengganti `db_config.php` saat cutover.
   - Kunci wajib tanpa default: `DB_HOST`, `DB_USERNAME`, `DB_PASSWORD`,
     `DB_NAME`, `INVOICE_DB_HOST`, `INVOICE_DB_NAME`, `DB_TLS_MODE`.
   - Allowlist pre-connect persis (perbandingan string): host:port
     `172.20.0.1:3307` (DB + INVOICE), skema `deV2`, user `dev2_stg`.
     Hostname, port hilang/lain, beda case, target produksi: semua ditolak
     sebelum koneksi dibuka. Tidak ada koneksi alternatif/retry.
   - Tepat satu call site `mysqli_real_connect`, timeout 5 dtk, error
     generik berkode (tanpa nilai config / pesan driver ke klien/log).
   - Identitas terautentikasi diverifikasi sesudah connect dan sebelum
     charset/query aplikasi apa pun: `DATABASE()=deV2`,
     `CURRENT_USER()=dev2_stg@%`, `VERSION()` berawalan `11.4.14-MariaDB`,
     `@@port=3306`, `@@server_id=1`, plus `Ssl_cipher` sesuai mode TLS.
     `@@hostname` sengaja tidak dipin (container-id berubah saat recreate).
     Mismatch = koneksi ditutup, proses berhenti.
   - Konstanta lama `DB_HOST/DB_USERNAME/DB_PASSWORD/DB_NAME` dipertahankan
     untuk kompatibilitas, ditambah `DB_HOST_ONLY`/`DB_PORT_INT`.
3. `allowlist_probe.py` — probe output allowlist (butir 2), lihat bawah.

### Desain identity/TLS

TLS server saat ini belum terprovisi untuk verifikasi klien, jadi kandidat
tidak berpura-pura TLS sudah ada. `DB_TLS_MODE` wajib eksplisit, tanpa
default, tepat satu dari:

- `require-verify`: `DB_TLS_CA` wajib persis `/var/www/tls/deV2-db-ca.pem`,
  file CA dicek pre-connect (regular, bukan symlink, terbaca, tidak
  writable group/other); koneksi memakai `MYSQLI_CLIENT_SSL |
  MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT`; `Ssl_cipher` kosong sesudah
  connect = gagal. Kegagalan TLS tidak pernah dicoba ulang tanpa TLS.
- `plaintext-staging-exception`: pengecualian eksplisit dan tercatat,
  hanya sah karena host terpin gateway docker privat + egress allowlist
  audit107. `DB_TLS_CA` harus kosong (tidak setengah-TLS). Ini bukan
  downgrade diam-diam: mode hilang/asing = tolak.

Prasyarat provisioning menuju `require-verify` (GO terpisah, belum
dikerjakan): CA privat + sertifikat deV2-db-iso dengan SAN iPAddress
`172.20.0.1` (verifikasi klien mencocokkan host yang dipakai koneksi),
CA dipasang ro di path terpin, bukti cipher terisi di iso/staging, baru
kemudian `REQUIRE SSL` untuk `dev2_stg@%`. `require_secure_transport=1`
global berdampak ke user lain (healthcheck/root) — keputusan terpisah,
bukan bagian kandidat ini. Pool legacy lebar `dev2_stg@%` tanpa SSL tetap
residual di luar jalur A.

Catatan cutover: `.env` deV2 saat ini belum punya `DB_TLS_MODE`, jadi
kandidat akan menolak config saat ini apa adanya (memang fail-closed).
Cutover wajib menambah baris mode secara eksplisit dalam GO yang sama,
sekalian mengetatkan `.env` 644 → 640 root:www-data, `.bak` di luar
webroot, di bawah hold/drain terverifikasi (worker deV2 aktif tiap menit),
smoke login/checkout-OFF + identitas, rollback = pulihkan pasangan file
lama + `.env` lama di bawah hold yang sama. Pin IP/versi yang kaku berarti
recreate network/upgrade patch MariaDB akan memblokir staging sampai owner
me-re-pin — itu perilaku yang disengaja, bukan bug.

## Allowlist-output probe (butir 2)

`candidate/allowlist_probe.py <path>` untuk format `.env` dan `define()`
PHP. Ia tidak mencetak isi file dan tidak memakai regex-redaction: output
JSON hanya berisi field nonsecret allowlist (`DB_HOST`, `DB_NAME`,
`DB_USERNAME`, `INVOICE_DB_HOST`, `INVOICE_DB_NAME`, `DB_TLS_MODE`,
`PAYLIST_MIDTRANS_ENV`, `PAYLIST_MIDTRANS_CHECKOUT_ENABLED`, `APP_ENV`)
dengan pola nilai per-field yang sempit, boolean `target_match` terhadap
pin deV2, metadata file (exists/readable/symlink/mode), flag
malformed/duplikat, hitungan kunci tak dikenal, dan boolean
`db_password_present` (tanpa nilai/panjang). Kunci secret lain tidak
keluar sama sekali — bukan nama, bukan nilai. Nilai allowlist yang tidak
cocok bentuk field-nya keluar sebagai `<invalid-format>`, menutup
penyelundupan secret lewat field allowlist. Untuk `define()`, regex hanya
dibangun untuk kunci allowlist sehingga nilai kunci lain tidak pernah
tertangkap proses probe. Aturan operasional: probe config berikutnya
wajib memakai pola ini; dump config mentah dilarang.

## Harness disposable (`harness/harness_a108.py`, log `logs/harness.log`)

Fixture sintetis di direktori temporer, dibersihkan sesudah jalan.
"Koneksi" adalah stub penghitung; tidak ada socket/koneksi DB, apalagi ke
produksi. Nilai target produksi audit107 hanya dipakai sebagai fixture
penolakan wrong-target dan stub membuktikan nol percobaan koneksi.

Cakupan: config valid persis; missing/directory/empty/unreadable-000/
writable-group; malformed (tanpa `=`, lowercase, indentasi, kutip, BOM,
duplikat); required hilang/kosong (password, TLS mode); wrong-target
(host/skema/user produksi, port 3306, tanpa port, hostname, beda case,
INVOICE host/skema, TLS mode/CA); symlink; `.env` alternatif docroot
tidak dibaca; process-env bukan fallback/override; identitas exact +
penolakan db/user/versi (termasuk drift 11.4.15)/port/cipher/mode;
cek statis sumber PHP (tanpa literal produksi, tanpa fallback env, satu
path wajib, pin persis, satu call site koneksi, urutan
validasi→koneksi→identitas→charset, flag TLS verify, error generik);
probe valid + negative test secret sintetis (kunci secret `.env`, komentar,
baris JSON, penyelundupan ke `DB_HOST`/`DB_NAME`/`DB_TLS_MODE`/checkout,
`define()` ala WG) dengan marker tidak muncul di stdout/stderr.

**Hasil: PASS=70 FAIL=0** (`logs/harness.log`, exit 0).

Keterbatasan jujur: validator harness adalah model referensi Python yang
mencerminkan aturan kandidat PHP, diikat cek statis ke sumber PHP.
**Eksekusi runtime PHP NOT RUN** — VM ini tidak punya php/docker.
Sebelum cutover: `php -l` kedua file + jalankan kasus yang sama terhadap
fungsi murni kandidat di container iso disposable (tanpa koneksi produksi),
lalu smoke staging di bawah hold. Klaim jalur A sebatas itu.

## Proposal rotasi staging WG

Terpisah di `proposal-rotasi-wg-staging.md`. Ringkas: kredensial staging
WG diperlakukan compromised; rotasi in-place `warganet_stg@172.%` di
laptopgrt2 (definer 74 trigger terjaga), secret baru dibuat di box dan
tidak pernah transit output agent/chat, verifikasi auth baru + penolakan
auth lama + trigger tetap 74, tanpa rotasi produksi. **Tidak dirotasi
dalam tugas ini; butuh GO eksplisit terpisah, tidak menunggu seluruh MVP.**

## Residual / keputusan owner

1. GO cutover config deV2 (termasuk baris `DB_TLS_MODE`, pengetatan mode
   `.env`, hold/drain, php-iso exec dulu) — belum diotorisasi.
2. GO rotasi staging WG terpisah — belum diotorisasi.
3. Provisioning TLS `require-verify` + `REQUIRE SSL` — desain siap,
   eksekusi GO terpisah; sampai itu plaintext-exception adalah residual
   tercatat, bukan keadaan aman final.
4. Gate #6/#12 tetap hard blocked; status keseluruhan tetap
   NO-GO / RELEASE HOLD, checkout OFF.
