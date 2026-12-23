# Audit74 — Orkestrasi deny-refresh ujung ke ujung

Menutup blocker operasional review audit72: cron lama hanya mengimpor
berkas snapshot tetap, jadi sesudah 24 jam kedua alokator fail-closed
walau cron impor sukses/noop. Orkestrasi ini melengkapi rantai minimal
tanpa infrastruktur baru:

```text
cron host tujuan (6 jam, flock non-overlap)
  -> SSH ketat (host-key terpin, BatchMode, IdentitiesOnly,
     kunci khusus terikat forced-command di host sumber)
  -> deny-export-serve.sh di sumber: deny_cli.php export segar
     (akun RO SELECT satu DB, host scope persis bukan @%,
      identitas DB terverifikasi) + tanda tangan HMAC-SHA256
  -> snapshot JSON via stdout SSH, ditulis temp + rename atomik
     mode 600 di /run/paylist-deny (dibuat ulang tiap run + tmpfiles)
  -> deny_cli.php refresh: verifikasi HMAC, validasi umur sumber
     <=24 jam, impor atomik CAS (generation naik tepat 1, epoch
     sumber wajib lebih baru; snapshot sama = noop)
  -> deny_cli.php status: FRESH/WARN/STALE dari umur sumber
```

## Berkas

| Berkas | Peran |
|---|---|
| `deny-refresh.sh` | Orkestrator host tujuan (ekspor→transport→impor→status) |
| `deny-export-serve.sh` | Forced-command host sumber (stdout murni JSON segar) |
| `deny-refresh.cron` | Template cron 6 jam + status jam-an per profile |
| `deny-refresh.env.example` | Config tujuan (produksi + varian staging docker) |
| `deny-export.env.example` | Config sumber (produksi + varian staging docker) |
| `deny-ro-grant.sql.template` | Akun RO scope host persis, anti pakai-ulang diam-diam |
| `paylist-deny.tmpfiles.conf` | `/run/paylist-deny` 0700 dibuat ulang saat boot |
| `deny_bootstrap.php`, `deny_cli.php` | Salinan byte-identik audit72 (ekspor/impor/status) |
| `harness-a74-deny-refresh.sh` | Harness stub lokal (17 cek) + uji staging terpasang |
| `paylist-deny.logrotate` | Rotasi `/var/log/paylist-deny.log` (weekly, 8, 600 root) |

## Semantik kegagalan

- Ekspor/transport gagal (sumber mati, host-key beda, kunci ditolak,
  ekspor RO gagal): exit 2, log `stage=transport`, **tanpa impor,
  tanpa bump `synced_at`/`source_epoch`**. Set lama menua dan
  fail-closed sesudah umur sumber >24 jam, sesuai desain reader TTL.
- Impor gagal (HMAC salah, snapshot basi/epoch tidak lebih baru, CAS
  gagal): exit 2 `stage=import`, set deny DB tidak berubah.
- Overlap: run kedua exit 3 `SKIP overlap` (flock), bukan sukses.
- Status sesudah refresh: FRESH exit 0, WARN (>12 jam) exit 1,
  STALE/INVALID exit 2. Status jam-an terpisah mencatat penuaan
  walau cron refresh terhapus; tanpa WA (D35 tetap mati).
- Batas waktu total: `JOB_TIMEOUT` config (refresh default 300
  detik, ekspor sumber 120 detik) membungkus seluruh run via
  `timeout(1)`; ConnectTimeout SSH saja tidak cukup. Timeout =
  exit 2 `stage=job-timeout`; generation committed tidak diketahui
  dari run itu (impor mungkin sudah committed) — baca meta/status
  sebelum retry, jangan anggap rollback.
- Status gagal sesudah impor sukses bukan rollback: log menyebut
  `COMMITTED generation=<n>` persis dari keluaran impor, termasuk
  bila `deny_cli refresh` sendiri exit 2 karena status pasca-impor
  STALE walau impor committed.
- Kepemilikan: saat EUID=0, config/skrip/kunci/known_hosts dan
  direktori induknya wajib milik root dan tidak group/world-
  writable; mode 600 saja tidak membuktikan kepemilikan.
- Secret tidak ke log: pesan `deny_cli` string tetap, PHP
  `display_errors` mati, stderr sumber/ekspor dan keluaran
  impor/status diredaksi pola secret (password/token/hmac/key,
  private key, token panjang) sebelum masuk log. Config operator
  tetap batas kepercayaan: perintah config yang sengaja mencetak
  secret di luar pola redaksi tidak bisa dijamin skrip.
- Kunci pull tidak bisa membuka shell/perintah lain di sumber
  (`restrict,command=...`); permintaan klien apa pun hanya memicu
  ekspor segar yang sama.
- Reboot: `/run` bersih tidak mematikan cron — tmpfiles membuat
  `/run/paylist-deny` saat boot dan kedua skrip `mkdir -p` + `chmod
  700` tiap run sebelum lock/snapshot.

## Batas

Config `*.env` root mode 600 di luar webroot adalah batas kepercayaan
operator (`IMPORT_CMD`/`STATUS_CMD`/`EXPORT_CMD` via `bash -c`).
Label snapshot `*-staging` + `A72_ALLOW_STAGING_SOURCE=1` hanya untuk
staging/rehearsal; produksi wajib label `*-prod` tanpa override itu,
akun RO + kunci HMAC + kunci pull dibuat di dalam jendela sesudah
DDL/bootstrap/reader-gate PASS. Orkestrasi ini bukan izin port,
merge, pilot, atau rilis.

## Pemisahan staging/produksi dan preflight jendela

Host bersama (staging + produksi satu host) tidak boleh berbagi
config/kunci/profile/cron. Urutan parkir saat port, sebelum
pemasangan produksi apa pun:

1. Parkir cron staging eksplisit: pindahkan
   `/etc/cron.d/paylist-deny-refresh` (staging) ke backup `.bak`
   di luar `cron.d` + di luar webroot, catat hash/isi.
2. Cabut baris forced-command staging dari `authorized_keys`
   (backup `.bak` di luar webroot lebih dulu), arsipkan direktori
   staging (mis. `/opt/paylist` staging) ke backup root 700.
3. Verifikasi tidak ada cron/proses staging tersisa dan tidak ada
   impor lintas lingkungan: tidak ada label `*-staging`, tidak
   ada `A72_ALLOW_STAGING_SOURCE=1`, container/DB tujuan produksi
   persis, sumber produksi persis.
4. Pasang produksi di direktori terpisah (mis. `/opt/paylist-prod`
   root 700, berkas 700/600 root) — bukan menimpa staging diam-diam.
5. Kunci segar di dalam jendela saja: HMAC baru, kunci pull baru
   per arah (fingerprint dicatat), akun RO baru scope host persis
   (`SHOW GRANTS` diverifikasi, bukan `@%`, bukan akun lama
   bergrant lebih luas), known_hosts terpin diverifikasi
   fingerprint-nya terhadap catatan operator.
6. Identitas sumber persis dari state live hari-H:
   `--expect-db`, `--expect-user`, `--expect-hostname`,
   `--expect-server-id`, label `*-prod`, profile tujuan persis.
   Satu saja beda = STOP, jangan longgarkan.
7. Uji dua generasi segar + kegagalan sumber + status sebelum
   cron produksi dipasang; containment ON, checkout OFF, min=1
   diverifikasi sesudahnya.

## Audit75 — sumber legacy pra-migrasi + verifikasi meta DB

Exporter penuh hanya sah sesudah billing sumber dimigrasi (kolom
`expired_at/code_retired_at/merchant_id_snapshot/
retention_deadline_utc`, tabel tombstone, fungsi alokator baru).
Sebelum itu (sumber v2New produksi untuk tujuan warganet pada
jendela warganet yang lebih dulu), `EXPORT_CMD` wajib varian
`--legacy=1`: mandiri tanpa `--alloc`, hanya kolom legacy
`proforma/payment` yang sudah ada, superset fail-closed
UNPAID/PENDING/EXPIRED berkode termasuk kode 0, tanpa kurangan
tombstone (belum ada pensiun pra-migrasi). Penjaga kode menolak
ekspor legacy bila skema baru terdeteksi di sumber; di jendela
billing sumber, ganti ke exporter penuh dan buktikan dua generasi
segar manual lagi di tujuan. Arah resiprokal sesudah kedua billing
dimigrasi memakai exporter penuh di kedua arah, kunci HMAC/pull
dan akun RO terpisah per arah, cron hanya di host tujuan masing-
masing (sumber hanya forced-command, tanpa cron lintas lingkungan).

Verifikasi generasi bukan grep teks log: sebelum dan sesudah tiap
refresh manual di jendela, baca meta DB tujuan
(`paylist_legacy_deny_meta`: generation, source_epoch, total_count,
digest, source, synced_at) + `deny_cli status`. Lulus hanya bila
generation naik tepat 1, source_epoch sama dengan epoch snapshot
dan lebih baru dari sebelumnya, count/digest meta sama dengan
snapshot, status FRESH. Exit ambigu (timeout job, rc impor nonzero,
generation terbaca dari teks tetapi status gagal) = keadaan TIDAK
DIKETAHUI, bukan rollback dan bukan sukses: jangan retry buta dan
jangan impor ulang berkas yang sama. Baca meta dulu — meta epoch/
digest sama dengan snapshot berarti committed (selesai, catat
generation meta); meta tidak berubah dan epoch snapshot lebih baru
berarti belum committed (satu retry dengan ekspor segar baru, bukan
berkas lama); meta epoch lebih baru dari snapshot berarti snapshot
usang (buang). Epoch CAS membuat impor snapshot sama sesudah
committed menjadi noop tanpa kenaikan generation.

Dua generasi segar manual di dalam jendela diterima sebagai bukti
jalur; tick cron 6 jam pertama sesudah jendela tidak dituntut di
dalam jendela 60/90 menit, tetapi dilacak sebagai penutupan
terpisah: catat jadwal tick pertama, verifikasi generation naik
tepat 1 + epoch lebih baru + FRESH dari meta/log sesudahnya, dan
kegagalan tick pertama diperlakukan sebagai insiden freshness
(deny menua fail-closed sesudah 24 jam), bukan diam.
