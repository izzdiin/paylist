# Audit107-A — Actual target identity (read-only)

Probe 2026-12-20 07:09–07:14 WIB. Read-only saja: nol mutasi
staging/produksi, nol DDL/grant, nol probe endpoint pengubah
state, nol secret dicatat di file ini. Status tetap
**NO-GO / RELEASE HOLD, release/checkout OFF**. Staging apply
tetap menunggu GO owner eksplisit.

Metode: SSH via cloudflared + `~/.ssh/muse_bridge`,
`-o UserKnownHostsFile=$HOME/.ssh/known_hosts` ke
stbjkt.netter.my.id (root) dan laptopgrt2.netter.my.id (root);
skrip probe disimpan di direktori ini (`probe-*.sh`, log
`probe-*.log`). Identitas DB dibuktikan lewat jalur aplikasi
sendiri (`docker exec <container> php -r 'require
"db_config.php"; SELECT VERSION(),@@hostname,...'`), bukan
asumsi nama container. Fingerprint = SHA-256 atas baris
metadata kanonis information_schema (tabel/kolom/indeks/
trigger+hash body/view/routine), tanpa data pelanggan.

Catatan insiden probe: redaksi awal gagal pada satu baris
`define('DB_PASSWORD', ...)` WG sehingga nilai staging sempat
tampil di output internal agent; log lokal langsung di-scrub
dan nilai tidak dicatat di laporan ini. Rotasi kredensial
staging WG = keputusan owner (disarankan, murah di staging).

## 1. deV2 staging (stbjkt) — identitas EFEKTIF TERKONFIRMASI

- Container `deV2` 0.0.0.0:4600->80, image sha256:5670c236…,
  network html_default 172.20.0.4 gw 172.20.0.1, mount
  `/usr/local/app/deV2/.env -> /var/www/.env (ro)` +
  `html -> /var/www/html (rw)`. Started 2026-12-17T01:57Z.
- Precedence config: `db_config.php` memanggil
  `env_loader.php`; loader mencari `dirname(__DIR__).'/.env'`
  (= `/var/www/.env`, di luar docroot) dulu, lalu
  `__DIR__.'/.env'`; file pertama yang readable menang,
  process-env TIDAK dibaca loader. Nilai efektif dari .env:
  `DB_HOST=172.20.0.1:3307`, `DB_USERNAME=dev2_stg`,
  `DB_NAME=deV2`; `INVOICE_DB_HOST=172.20.0.1:3307`,
  `INVOICE_DB_NAME=deV2` (sama, bukan DB lain; tidak ada
  pemakaian INVOICE_DB di PHP deV2 pada grep ini).
- **Fallback berbahaya (temuan)**: default kode bila .env
  hilang/tidak terbaca = `DB_HOST=192.168.11.5`,
  `DB_USERNAME=admin`, `DB_NAME=v2` — yaitu host/DB produksi
  v2New di box yang sama. Jadi "no fallback to prod" BELUM
  terpenuhi secara struktural; yang terbukti hanya .env saat
  ini menunjuk staging. Rencana apply wajib memuat pin
  fail-closed (tolak jalan bila host/db bukan target terpin)
  atau penghapusan default prod — keputusan owner, belum
  dikerjakan (read-only).
- Koneksi efektif aplikasi (07:14 WIB): MariaDB
  **11.4.14-MariaDB-ubu2404**, @@hostname=0d16dfd89ef7
  (= container deV2-db-iso), port internal 3306,
  server_id=1, charset utf8mb4, collation server
  utf8mb4_uca1400_ai_ci, DATABASE()=deV2,
  USER()=dev2_stg@172.20.0.1, CURRENT_USER()=dev2_stg@%.
  Jadi target staging v2 yang sebenarnya adalah
  **deV2-db-iso 11.4.14**, BUKAN 10.5.28. Bukti iso 10.5.28
  audit105/106 = kompatibilitas versi produksi di iso
  disposable, bukan identitas staging. Smoke DDL/provision/
  hold+release sempit pada versi persis 11.4.14 disposable
  masih diperlukan bila plan mengandalkan perilaku DDL v2.
- Host stbjkt MariaDB binary 10.5.28 (mariadbd --version,
  tanpa connect) listen 0.0.0.0:3306 — itu jalur produksi
  v2New (container v2New 0.0.0.0:4660, tidak disentuh).
  deV2-db-iso publish hanya 172.20.0.1:3307->3306 (gateway
  docker), bukan 0.0.0.0.
- TLS: have_ssl=YES, require_secure_transport=0, sesi aplikasi
  Ssl_cipher kosong = koneksi aplikasi TIDAK terenkripsi;
  ssl_type semua user kosong (tanpa REQUIRE SSL).
- Skema deV2: 94 tabel, **74 trigger**, 0 routine, 0 view.
  Fingerprint metadata: **6dfbfbed39d822ea20568b0ccf08d866
  1514d05e5f614740ebd1461e53037912** (1172 baris kanonis).
  Trigger definer dev2_stg@% (a57/a58/a59/a60/a71, sama pola
  WG). Tabel paylist_*: a62_test_route, code_tombstone,
  config, legacy_deny_meta/sync_log/total,
  legacy_tombstone_total, merchant_alias/registry/tenant,
  retention_config(+history), writer_fence. Tabel kandidat
  qris_release_operations/qris_manual_releases **belum ada**
  (yang ada qris_manual_operations legacy + qris_notif_log
  matched_id_pelanggan int(10) unsigned, receipt_ref
  varchar(64) ada). Nol principal kandidat paylist_notify/
  a10x; user DB: c2_maint_stg@% (ALL schema deV2),
  dev2_stg@% (ALL schema deV2), paylist_deny_ro@172.20.0.4
  (SELECT), root@% + root@localhost, healthcheck lokal.
  Pool legacy = dev2_stg@% lebar tanpa SSL.
- Traffic aktual: docker logs deV2 tail 300 terakhir
  2026-12-17 02:04 UTC (probe curl internal 172.20.0.1);
  tidak ada trafik sesudah restart 17 Des pada tail itu.
  Processlist saat probe: hanya root probe. ss established
  ke 4600/3307/3306: kosong saat probe.
- Worker/cron deV2 AKTIF tiap menit (effect, cb-retry,
  watchdog via paylist-dev2-cron.sh) dan log 07:14 WIB
  menunjukkan jalan normal, pending_total=0, sent=0.
  Artinya worker TIDAK dalam keadaan drain/hold saat ini;
  hold eksternal untuk apply belum terbukti/dipasang.
- Egress deV2 dibatasi iptables DEV2-EGRESS-*: hanya
  172.20.0.1:3307, 172.20.0.5:3306, staging-sink
  172.20.0.250 (80/443/465/587/53), selebihnya REJECT.
  staging-sink = python sink di html_default, tanpa port
  publish. Ini bukti isolasi egress staging yang nyata.
- Checkout OFF segar: container env
  PAYLIST_MIDTRANS_ENV=production,
  PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0; kode checkout.php +
  bayarQR/callback_alloc.php menolak token bila env bukan
  '1' (fail-closed pada nilai selain 1).
- Ingress eksternal (tunnel/NAT ke :4600): UNKNOWN —
  /etc/cloudflared tidak ada di stbjkt (token mode),
  listen 0.0.0.0:4600, INPUT policy ACCEPT. Direct-origin
  dari LAN/internet ke 4600 tidak dibuktikan tertutup.

## 2. WG staging (laptopgrt2) — identitas terkonfirmasi

- Box boot ulang 2026-12-20 06:13 WIB (down 04:28–06:13,
  lihat backup-check.md). Container warganet-staging
  0.0.0.0:3110->80, 172.21.0.2 gw 172.21.0.1, mount
  /usr/local/app/app-warganet-staging/html. Container lain:
  paylist-staging :4211, shnet-staging :4111,
  iqra-staging :4701.
- Config: db_config.php hardcode (tanpa .env):
  DB_HOST=172.21.0.1, DB_USERNAME=warganet_stg,
  DB_NAME=warganet_staging. Tidak ada fallback env; risiko
  fallback prod tidak ada di jalur ini, tapi kredensial
  tertanam di file 640 www-data.
- Koneksi efektif: MariaDB **11.8.9** host laptopgrt2
  port 3306 server_id=1, collation utf8mb4_uca1400_ai_ci,
  DATABASE()=warganet_staging,
  USER()=warganet_stg@172.21.0.2,
  CURRENT_USER()=warganet_stg@172.%. TLS: have_ssl=YES,
  require_secure_transport=0, Ssl_cipher kosong = plaintext;
  ssl_type semua user kosong.
- DB host listen 0.0.0.0:3306 bind_address 0.0.0.0, TETAPI
  iptables STAGING-IN: dari 172.21.0.0/16 hanya NEW ke
  172.21.0.1:3306 diterima, sisa subnet staging DROP;
  INPUT lain RETURN (policy ACCEPT) — direct-origin DB dari
  luar subnet staging (LAN 192.168.199.0/24 dll) TIDAK
  dibuktikan tertutup oleh chain ini. Label: sebagian
  tertutup, direct-origin eksternal UNKNOWN/belum tertutup
  sumber.
- Skema warganet_staging: 96 tabel, **74 trigger**,
  0 routine/view/event. Fingerprint metadata:
  **6c274438fa08ca59aff56cef5f85a42b5b901a94863f7a128268e9
  eb5bf72098** (1172 baris). Trigger definer
  warganet_stg@172.% — termasuk 3 trigger pada paylist_log
  (trg_a58_f_log_ins/upd/del) dan trigger payment/pelanggan/
  pemasukan/saldo_*. Fixture iso marker-only 2 trigger TIDAK
  mewakili ini; DDL kandidat wajib diuji terhadap salinan
  skema aktual 74 trigger, bukan re-pin buta/mematikan
  trigger.
- paylist_log aktual: matched_id_pelanggan **bigint(20)
  NULL** (DDL varchar topup belum diterapkan),
  receipt_ref varchar(64) ada, applied_at timestamp.
  Agregat saja: 3110 baris, matched non-null 60, nol
  zero/negatif, digit maksimum 13, receipt_ref non-null 0.
  Preservation plan bigint->varchar(20): 60 nilai existing
  terkonversi apa adanya sebagai string desimal (tanpa
  nol depan yang sudah hilang — ambigu, karantina/
  rekonsiliasi eksplisit sesuai topup-ddl.sql); verifikasi
  before/after wajib: count non-null, hash multiset nilai
  sebagai string, trigger paylist_log tetap 3 dan body-hash
  sama, fingerprint sesudah = fingerprint sebelum kecuali
  baris kolom matched_id_pelanggan. Belum dijalankan.
- User/pool: warganet_stg@172.% ALL warganet_staging,
  c2_maint_wg@172.% ALL warganet_staging,
  paylist_deny_ro@172.21.0.2 SELECT, paylist_stg@172.17.0.%
  ALL paylist_staging (skema shnet/paylist), iqra_stg,
  shnet_stg, root@localhost saja. Nol principal kandidat.
  Pool legacy lebar 172.% tanpa SSL tetap ada.
- Traffic: docker logs terakhir 2026-12-19 23:15 WIB
  (restart container); sebelumnya probe curl internal
  17 Des. Tidak ada trafik pengguna nyata pada tail.
- Worker WG: cron effect/cb-retry/watchdog tiap menit
  AKTIF, tetapi sejak boot log menunjukkan
  "worker dilewati: FENCE-ACTIVE container/rusak/tidak
  terbukti absen — clear-verify operator diperlukan"
  (07:10–07:14 WIB teramati). Jadi worker saat ini tertahan
  fence (fail-closed), BUKAN drain terencana yang terbukti
  bisa di-resume; callback ingress hold UNKNOWN.
- Firewall web staging STAGING-FW: :3110 hanya dari
  127.0.0.1, 172.21.0.0/16, 192.168.199.0/24,
  192.168.11.0/24, 192.168.5.0/24, 100.64.0.0/10; NEW lain
  DROP. Ingress tunnel publik ke :3110: UNKNOWN
  (cloudflared token mode, tanpa config ingress lokal).
- Checkout OFF segar: PAYLIST_MIDTRANS_ENV=production,
  PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0, kode
  paylist/callback_alloc.php fail-closed bila bukan '1'.

## 3. Kesimpulan untuk rencana apply (bukan GO)

1. Target terpin: deV2 = deV2-db-iso MariaDB 11.4.14
   skema deV2 fp 6dfbfbed…; WG = laptopgrt2 MariaDB 11.8.9
   skema warganet_staging fp 6c274438…. Drift dari fp ini
   = BLOCK, tanpa re-pin diam-diam.
2. Blocker struktural baru/teregaskan: fallback default
   prod di db_config deV2 bila .env hilang; pool legacy
   lebar tanpa SSL kedua staging (dev2_stg@%,
   warganet_stg@172.%, c2_maint_*); TLS DB plaintext;
   direct-origin :4600/:3306 belum tertutup sumber;
   ingress tunnel UNKNOWN; hold/drain eksternal belum ada
   (deV2 worker jalan pending 0; WG worker fence-active
   tak terencana); checkout OFF terbukti kedua staging.
3. DDL topup WG + qris tuple v2 belum diterapkan di aktual;
   interaksi 74 trigger wajib dibuktikan di salinan skema
   aktual versi persis (11.8.9 WG, 11.4.14 deV2) sebelum GO.
4. Nol mutasi dilakukan probe ini. Produksi v2New/warganet
   tidak disentuh selain membaca binary version host dan
   daftar container/listen.
