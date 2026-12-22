# Audit112 — preflight positif TLS exact-runtime PHP 8.4.27 arm64

Menjawab re-audit audit111 PR #8 `7947390631` / PR #7
`7947395047`: prioritaskan preflight positif TLS exact-runtime
yang tersisa, iso lingkungan yang sudah ada, tanpa memperluas
infrastruktur atau melintasi batas lingkungan. Status tetap
**NO-GO / RELEASE HOLD, release OFF, checkout OFF**. Produksi
tidak dimutasi; staging live tidak disentuh sama sekali (nol
koneksi ke deV2/deV2-db-iso, nol baca skema segar). Kandidat
config audit109-A byte-identik audit111 (`db_config.php`
sha256 `7251034e…`, `env_loader.php` `8d09aae1…`), tidak diubah.

## Runtime persis + isolasi

- Host stbjkt (aarch64) 22 Des 2026 18:33 WIB. PHP image
  `html-iqra:latest` sha256 `5670c236…` **persis image container
  deV2 aktual** (dibandingkan runtime), PHP **8.4.27** arm64.
- DB disposable `mariadb:11.4` sha256 `8ed1c0b6…` arm64 =
  **11.4.14-MariaDB** (versi persis deV2-db-iso), tmpfs, sertifikat
  sintetis CN+SAN `IP:172.20.0.1`, principal sintetis per
  fase/peran (`REQUIRE SSL` phase2).
- Isolasi: DB container `--network none` + alias
  `172.20.0.1/32` di `lo` **hanya di netns disposable itu**
  (cap `NET_ADMIN` container disposable); proxy penghitung
  attempt + PHP berbagi netns yang sama. Pin kandidat
  `172.20.0.1:3307` terpenuhi di dalam netns; netns terbukti
  tanpa default route, tidak ada rute ke `html_default`/
  deV2-db-iso/produksi. Semua container/workdir dibersihkan
  trap, sisa 0 terverifikasi sesudah run.

## Hasil (`logs/harness-exact-tls-stbjkt.log`)

**PASS=16 FAIL=0 NOTRUN=1**, exit 0:

- Image PHP persis deV2, PHP 8.4.27, `php -l` kedua berkas,
  DB 11.4.14, netns tanpa default route.
- **Positif TLS require-verify exact-runtime, tepat 1 attempt
  tiap kasus**: phase1 legacy-web, phase2 notify/worker/cli/web
  dedicated — koneksi sukses, identitas+charset lolos kandidat.
  Ini menutup NOT RUN valid-connect PHP persis 8.4.27 arm64
  audit109–111 (sebelumnya 8.4.28 x86_64 terdekat).
- Negatif terarah: missing `.env` nol-connect, plaintext di
  phase2 nol-connect, bad-CA 1 attempt ditolak, wrong-password
  1 attempt generik, wrong-SAN/CN cert 1 attempt ditolak;
  semua rc=1 generik tanpa bocor marker/host/user/driver.
- NOT RUN jujur: expired-cert di exact-runtime (openssl host
  tidak bisa membuat cert kedaluwarsa; kasus ini sudah PASS di
  iso audit109 PHP 8.4.28, tidak diulang di sini).
- Riwayat run disimpan: run1 (`logs/run1-failed-startdb.log`)
  gagal `start_db` sebelum kasus apa pun (PASS=4 FAIL=1, sebab
  transien tidak terdiagnosis saat itu); diagnostik start_db
  ditambah, run2 di atas PASS penuh. Nol klaim dari run1.

## Residual / gerbang berikut (tidak berubah)

- GO1 rotasi staging Warganet diambil alih owner, belum
  terverifikasi agent; enam konfirmasi owner outstanding.
- GO2 cutover config fail-closed + provisioning TLS CA/
  `REQUIRE SSL` staging aktual + hold/drain aktual: belum,
  butuh GO eksplisit terpisah. Preflight ini iso saja, bukan
  bukti staging aktual siap cutover.
- GO3 staging apply terpisah (snapshot/restore, postcondition
  peran/fungsional aktual), penutupan insiden sebelumnya
  terverifikasi eksplisit sebelum rilis.
- Kill-koneksi/ack-commit hilang tetap NOT RUN (di luar
  permintaan re-audit audit111).

Tanpa merge/pilot/produksi/capture/replay/live
charge/dispatch/staging apply. Backup tidak diubah.
