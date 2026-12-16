# Audit74 Worker A — Deny-refresh hardening preflight: owner root + timeout total + logrotate + redaksi secret + generasi committed PASS staging; tick cron terjadwal 12:07/12:37 WIB PASS gen30/gen42

**Tanggal:** 16 Desember 2026. **Status: PARTIAL / HOLD preflight,
bukan RELEASE APPROVED, bukan izin port/merge/pilot.** Menindaklanjuti
review independen Audit73 `7758095338` (bagian deny-refresh saja):
kepemilikan root config/skrip/direktori induk, batas waktu total job,
rotasi log, secret tidak di stderr/log, status pasca-impor gagal bukan
rollback, pemisahan staging/produksi atau parkir cron staging eksplisit
saat port, kunci produksi segar + identitas sumber persis sebagai
preflight jendela, cek terarah alokasi/deny/first-delivery set segar
staging, dan observasi tick cron terjadwal hari ini 12:07 WIB warganet
staging + 12:37 WIB deV2 staging tanpa run manual sebagai pengganti.
**Produksi tidak dimutasi** (tanpa DDL/akun RO/HMAC/kunci pull/cron/
config produksi; kunci produksi tidak dibuat). Perubahan host hanya
staging: `/opt/paylist/deny-refresh.sh`, `deny-export-serve.sh`,
`deny_cli.php` + `/etc/logrotate.d/paylist-deny` di laptopgrt2
(warganet staging) dan stbjkt (deV2 staging, host bersama produksi
v2New — container/DB/berkas produksi tidak disentuh), backup `.bak`
di luar webroot `/root/backup-audit74-20261216/` (700/600) kedua host
sebelum perubahan. Log **918/919/920 lestari** `logged`,
`amount=NULL`, `applied_at=NULL` kedua staging, **containment ON**
(hash matcher = Audit73, §5), checkout Midtrans **OFF** (`0`),
`min_writer_version=1` (min=1), alert `enabled=0`, trigger 74 kedua
staging, B14/CAPTURE false dan Tripay deferred tidak disentuh.
Source final `audit74-deny/` (12 berkas).

## 1) Kepemilikan root config/skrip/direktori induk — PASS staging

Mode saja bukan kepemilikan (review Audit73). Terverifikasi live
kedua host sesudah pemasangan: `/` dan `/opt` 755 root:root,
`/opt/paylist` 700 root:root, skrip/wrapper 700 root:root
(`deny-refresh.sh`, `deny-export-serve.sh`, `deny-import.sh`,
`deny-status.sh`, `deny-export-run.sh`), config/kunci/known_hosts/
ro-config/HMAC/`deny_cli.php`/`deny_bootstrap.php` 600 root:root,
kunci publik pull 644 root:root, `/etc/cron.d/paylist-deny-refresh`
644 root:root, `/etc/logrotate.d/paylist-deny` 644 root:root,
`/var/log/paylist-deny.log` 600 root:root, `/run/paylist-deny` 700
root:root, `/root/.ssh` 700 + `authorized_keys` 600 root:root.
Tidak ada berkas group/world-writable di `/opt/paylist`.

Penegakan di skrip (baru Audit74): saat EUID=0, `deny-refresh.sh` dan
`deny-export-serve.sh` menolak config/skrip (dan kunci SSH +
known_hosts di sisi tujuan) yang bukan milik root atau
group/world-writable, termasuk direktori induknya — exit 2
`stage=owner`. Harness: config mode 600 milik `nobody` ditolak exit 2
walau mode benar. Catatan jujur: penegakan hanya saat EUID=0 (cron
staging/produksi berjalan root); harness non-root tidak membuktikan
owner root dan tidak diklaim demikian.

## 2) Batas waktu total job — PASS (harness + stub host), terpasang staging

Sebelumnya hanya SSH `ConnectTimeout=30` + ServerAlive; impor/status/
ekspor yang menggantung tidak terbatasi. Kini `JOB_TIMEOUT` config
membungkus **seluruh run** via `timeout(1)` (TERM, kill-after 10
detik): refresh/status default **300 detik** (rentang sah 10..1800),
ekspor sumber default **120 detik** (10..900). Config staging yang
sudah ada tidak memuat `JOB_TIMEOUT`, jadi default berlaku tanpa
mengubah config staging. Timeout = exit 2 `stage=job-timeout`; log
menyebut generation committed **tidak diketahui** dari run itu
(impor mungkin sudah committed sebelum timeout) dan mewajibkan baca
meta/status sebelum retry — bukan dianggap rollback. Epoch CAS
mencegah impor snapshot yang sama menaikkan generation lagi.

Bukti: harness stub ssh menggantung 15 detik dengan `JOB_TIMEOUT=10`
→ exit 2 `stage=job-timeout` elapsed 10 detik, generation tetap;
serve ekspor menggantung → exit 2, stdout kosong, elapsed 10 detik.
Di kedua host staging, config salinan sementara `STATUS_CMD='sleep
15'` + `JOB_TIMEOUT=10` status-only → exit 2 `stage=job-timeout`
elapsed 10 detik (config sementara dihapus sesudahnya; ini uji
timeout, bukan pengganti tick). `timeout(1)` ada kedua host
(coreutils 9.7 laptopgrt2, 8.32 stbjkt); skrip gagal tertutup exit 2
bila `timeout(1)` tidak ada.

## 3) Rotasi log — PASS terpasang staging (debug, tanpa rotasi paksa)

Sebelumnya `/var/log/paylist-deny.log` belum masuk rotasi. Kini
`paylist-deny.logrotate` terpasang `/etc/logrotate.d/paylist-deny`
(644 root:root) kedua host: weekly, rotate 8, compress +
delaycompress, missingok, notifempty, copytruncate (cron membuka
log `>>` tiap run), `create 0600 root root`, `su root root`.
`logrotate --debug` kedua host exit 0, log dikenali dan "does not
need rotating" — tidak ada rotasi paksa, log tick hari ini utuh.
Ukuran log saat pasang kecil (warganet 40 baris/4.034 byte, deV2 26
baris/2.410 byte); rotasi mingguan cukup untuk laju status jam-an +
refresh 6 jam.

## 4) Secret tidak di stderr/log — PASS dengan residual batas config

- Scan log kedua host: pola `password/passwd/hmac.key/BEGIN/token/
  secret/ro-config` = 0 kemunculan. Log berisi status, generation,
  epoch, digest12, source label saja.
- Pesan `deny_cli.php` string tetap tanpa nilai secret (grant word,
  invoice ID, nama source saja yang terinterpolasi). Audit74:
  `display_errors`/`log_errors` PHP dimatikan di `deny_cli.php` agar
  warning/stack trace (path/argumen) tidak masuk stderr/log; exit
  code + pesan `GAGAL` tetap keluar.
- Redaksi pola secret (baru): stderr sumber di tujuan, stderr ekspor
  di sumber, dan keluaran impor/status diredaksi sebelum masuk log
  (`password|passwd|secret|token|hmac|api-key|private-key` bernilai,
  header private key, token panjang ≥40 karakter). Harness: stderr
  stub `password=RAHASIA123` dan ekspor `password=RAHASIA456` tidak
  muncul di log, terganti `<redacted>`, stdout serve tetap kosong
  saat gagal.
- Residual jujur: config operator adalah batas kepercayaan
  (`IMPORT_CMD`/`STATUS_CMD`/`EXPORT_CMD` via `bash -c`); perintah
  config yang sengaja mencetak secret di luar pola redaksi tidak
  bisa dijamin skrip. Kunci HMAC/RO/pull tetap berkas 600 root di
  luar webroot, tidak pernah dicetak.

## 5) Status pasca-impor gagal bukan rollback — PASS

Sebelumnya log akhir hanya "refresh selesai tetapi status tidak
FRESH/WARN" dan `deny_cli refresh` sendiri exit 2 bila status
pasca-impor STALE walau impor committed — keduanya bisa dibaca
sebagai rollback. Kini keluaran impor ditangkap, generation
committed diparse, dan log menyebut persis: `impor atomik selesai
COMMITTED generation=<n>`; bila rc impor nonzero tetapi generation
terbaca, log `impor COMMITTED generation=<n> walau rc impor=<rc>;
kegagalan status berikutnya TIDAK me-rollback generation ini`; status
akhir gagal = exit 2 `stage=status ... SESUDAH impor COMMITTED
generation=<n>; ini BUKAN rollback — generation itu tetap berlaku,
periksa meta/status dan jangan impor ulang membabi buta`. Impor gagal
tanpa generation terbaca tetap exit 2 `stage=import` set lama tidak
berubah menurut keluaran impor. Harness: status STALE sesudah impor
→ exit 2 menyebut generation committed 3 + "BUKAN rollback",
generation di DB stub memang naik (tidak di-rollback).

## 6) Pemisahan staging/produksi + kunci segar + identitas persis — rencana preflight, verifikasi tidak ada impor lintas lingkungan PASS; produksi NOT RUN (jendela)

Keadaan staging sekarang (terverifikasi, bukan rencana): kedua arah
resiprokal staging saja. Warganet staging (laptopgrt2) ← deV2
staging: wrapper `C=warganet-staging`, `--source=v2new-staging-audit73`,
`A72_ALLOW_STAGING_SOURCE=1`; ekspor deV2 `--label=v2new-staging`,
`--expect-db=deV2`, `--expect-user=paylist_deny_ro@172.20.0.4`,
`--expect-hostname=0d16dfd89ef7`, `--expect-server-id=1`. deV2 ←
warganet staging: `C=deV2`, `--source=warganet-staging-audit73`;
ekspor warganet `--label=warganet-staging`,
`--expect-db=warganet_staging`,
`--expect-user=paylist_deny_ro@172.21.0.2`,
`--expect-hostname=laptopgrt2`, `--expect-server-id=1`. Tidak ada
container/DB/label produksi di wrapper/cron staging; cron kedua host
hanya profile staging masing-masing. Kunci pull berbeda per arah
(fingerprint warganet `SHA256:GDSgZ6ShwvobrWcEcIUIViMWDHWsXR38+1kgaOEHkiQ`,
v2new `SHA256:zoe+HgzozCCuWdqTYyl0XNbLKbWqf5mPMrcyDLALfs0`); HMAC
staging sama kedua host (sha256 awalan `2a127d9b2517`, warisan
Audit72) — **kunci staging ini tidak boleh dipakai produksi**.

Rencana parkir + pemisahan saat port (tertulis di
`deny-refresh.cron` + `README-deny-refresh.md` `audit74-deny/`,
belum dieksekusi): (1) parkir cron staging eksplisit — pindah
`/etc/cron.d/paylist-deny-refresh` staging ke backup `.bak` di luar
`cron.d`/webroot; (2) cabut baris forced-command staging dari
`authorized_keys` (backup dulu), arsipkan direktori staging root
700; (3) verifikasi tidak ada cron/proses staging tersisa dan tidak
ada label `*-staging`/`A72_ALLOW_STAGING_SOURCE`/container-DB
staging di jalur produksi; (4) pasang produksi di direktori terpisah
(mis. `/opt/paylist-prod` root 700, berkas 700/600 root), bukan
menimpa staging diam-diam — penting di stbjkt yang host-nya bersama
produksi v2New; (5) kunci segar **di dalam jendela saja**: HMAC baru,
kunci pull baru per arah (fingerprint dicatat), akun RO baru scope
host persis (`SHOW GRANTS` diverifikasi, bukan `@%`, bukan akun lama
bergrant lebih luas), known_hosts terpin diverifikasi fingerprint
terhadap catatan operator; (6) identitas sumber persis dari state
live hari-H (`--expect-db/--expect-user/--expect-hostname/
--expect-server-id`, label `*-prod`, profile persis) — satu beda =
STOP; (7) dua generasi segar + kegagalan sumber + status sebelum
cron produksi, lalu containment ON/checkout OFF/min=1. Kunci
produksi **tidak dibuat** di Audit74; identitas produksi tidak
ditebak dari staging.

## 7) Cek terarah alokasi/deny/first-delivery set segar staging — PASS terarah read-only (bukan suite penuh)

Sesuai review: tidak mengulang suite penuh warganet hanya karena
fixture deny berubah. Cek terarah read-only (transaksi READ ONLY,
rollback) atas set segar gen29/gen41 (sebelum tick; akhir gen30/gen42 §8):

- **Deny segar:** warganet gen29 count5 epoch1797387315
  source `v2new-staging-audit73` digest12 `8ae15f9f466a`, deny total
  5 baris/5 distinct; deV2 gen41 count7 epoch1797387558 source
  `warganet-staging-audit73` digest12 `75277ce5374f`, 7/7 distinct.
  Status-only manual (read-only, bukan pengganti tick) FRESH kedua
  staging sesudah pemasangan skrip baru.
- **Alokasi:** total aktif berkode (UNPAID/PENDING) warganet 36,
  deV2 64; **tabrakan dengan set deny segar = 0** kedua billing.
  Hash alokator warganet `298a2a60…` = Audit73. Catatan jujur:
  grup total aktif ganda pre-existing 4 grup di masing-masing
  staging (bukan akibat deny-refresh, tidak dibersihkan di sini,
  tidak diklaim PASS) — residual lama untuk owner/auditor.
- **First-delivery/containment:** 918/919/920 = 3 baris `logged`/
  NULL/NULL kedua staging (`paylist_log` warganet, `qris_notif_log`
  deV2); hash matcher warganet `fd15acc6…`, deV2 `decb05c4…` =
  Audit73 containment ON; checkout `0`, min=1, alert `enabled=0`,
  trigger 74. First-delivery P0 **produksi** tetap terbuka sampai
  port ter-scope terverifikasi di jendela — tidak ditutup staging.

Harness stub lokal diperluas **PASS 17/0** (11 cek Audit73 + status
STALE pasca-impor committed, redaksi secret tujuan+sumber, owner
bukan-root ditolak, timeout total refresh+serve).

## 8) Tick cron terjadwal 12:07/12:37 WIB 16 Des 2026 — PASS kedua staging

Diamati dari log sebelum-sesudah (tangkap 10:40 baseline, 12:02/
12:32 sebelum, 12:12/12:42 sesudah), **tanpa run manual sebagai
pengganti** — refresh manual tidak dijalankan Audit74; status-only
manual §7 hanya uji skrip baru sebelum tick dan tidak menaikkan
generation. Cron `7 */6` + status `17 *` (warganet), `37 */6` +
status `47 *` (deV2), service active kedua host; status jam-an
terjadwal juga terlihat (warganet 10:17/11:17/12:17, deV2
10:47/11:47, semua FRESH).

- **Warganet staging 12:07 WIB — PASS terjadwal.** Sebelum (12:02):
  gen29 epoch1797387315 count5 FRESH. Tick cron 12:07:01 ekspor+
  transport mulai, 12:07:09 snapshot segar 257 byte, `REFRESH
  ok=1 generation=30`, `impor atomik selesai COMMITTED
  generation=30`, status FRESH epoch**1797397628** count5 digest12
  `8ae15f9f466a`, `SELESAI rc=0 committed_generation=30` 12:07:10.
  Generation naik tepat 1 (29→30), epoch lebih baru, isi set sama.
- **deV2 staging 12:37 WIB — PASS terjadwal.** Sebelum (12:32):
  gen41 epoch1797387558 count7 FRESH. Tick cron 12:37:02 mulai,
  12:37:07 snapshot 273 byte, `REFRESH ok=1 generation=42`,
  `COMMITTED generation=42`, status FRESH epoch**1797399426**
  count7 digest12 `75277ce5374f`, `SELESAI rc=0
  committed_generation=42` 12:37:12. Naik tepat 1 (41→42).

Verifikasi akhir read-only 12:42 WIB: meta warganet gen30 count5,
deV2 gen42 count7; 918/919/920 = 3 kedua staging, min=1, trigger
74, alert warganet `enabled=0`, checkout `0`. Tick ini membuktikan
cron terjadwal asli (bukan perintah manual) menjalankan rantai
penuh dengan skrip Audit74 di kedua host.

## 9) Hash source terpasang

| Berkas | SHA256 |
|---|---|
| `deny-refresh.sh` | `ab6369bb4fc6563898a9cfc57cd036365ff2c342ab87956adc22ec706231a023` |
| `deny-export-serve.sh` | `9d211d6b58dc2a3b9dfe97d1164a7a5bd537748f7f861f97a2be2046ec7dd6f5` |
| `deny_cli.php` | `49ab76c6ab70890249377657b407b6e229a5d4762adbaa737946b392ae4141fa` |
| `paylist-deny.logrotate` | `99fff2bc61a4d76fe64db64cde20ba771c6cd26b1d7dace5adf24f3267d7fc77` |
| `deny_bootstrap.php` | `e82f72e1b033fb07ac08053574c1f31fc4369effdeff758980be306ecb304975` (tidak berubah) |

Hash terpasang di kedua host staging sama persis dengan source
`audit74-deny/`. Berkas aplikasi staging (alokator/matcher) tidak
diubah pekerjaan ini.

## 10) Matriks

| Butir review Audit73 (deny) | Status |
|---|---|
| Root-owned config/skrip/parent dirs (mode+owner) | **PASS** staging live + penegakan skrip EUID=0 + harness owner ditolak |
| Batas waktu total job | **PASS** terpasang (300/120 dtk), harness + stub host timeout exit 2 |
| Rotasi log | **PASS** terpasang staging, `logrotate --debug` exit 0, tanpa rotasi paksa |
| Secret tidak di stderr/log | **PASS** scan log 0 + redaksi + display_errors mati; residual batas config operator |
| Status pasca-impor gagal bukan rollback, generation committed | **PASS** harness + log menyebut generation persis |
| Pisahkan config/key/profile staging-produksi / parkir cron staging saat port | **Rencana tertulis + verifikasi staging-only PASS**; eksekusi parkir **NOT RUN** (jendela port) |
| Kunci produksi segar + identitas sumber persis preflight | **Checklist tertulis**; pembuatan kunci produksi **NOT RUN** disengaja (di dalam jendela) |
| Cek terarah alokasi/deny/first-delivery set segar | **PASS terarah read-only**; dup total aktif pre-existing 4+4 dicatat, suite penuh **NOT RUN** |
| Tick terjadwal 12:07/12:37 WIB | **PASS** gen29→30 / gen41→42, epoch naik, FRESH, rc=0 (§8) |
| Produksi tidak dimutasi; 918/919/920, containment ON, checkout OFF, min=1 | **PASS lestari** |

Status tetap **HOLD preflight, bukan RELEASE APPROVED**. Jadwal
jendela owner (warganet 17 Des 02:00–03:00 WIB, v2New 18 Des
02:00–03:30 WIB sesudah warganet terverifikasi) tidak diubah
pekerjaan ini; satu preflight hari-H FAIL = jendela tidak dibuka.
