# Audit38-D21 — Fence persisten bersama P1 D21 (staging saja)

**Tanggal:** 12 Des 2026. **Referensi:** audit ChatGPT PR #8
`7646865593` (PARTIAL/RELEASE HOLD), P1 D21 masih OPEN.
**Lingkup:** STAGING kedua billing saja — deV2 (stbjkt :4600) dan
warganet staging (laptopgrt2 :3110). Tanpa produksi, merge, pilot,
capture, replay antrean lama. Status keseluruhan tetap
**PARTIAL / RELEASE HOLD**; re-audit independen diminta.

Bukti mentah: `a38-d21/logs/` (install, redeploy, drive run1/run2,
final), source persis terpasang di `a38-d21/` (`paylist_fence.php`,
`patched-dev2/`, `patched-wg/`, `host/`, `stubs/`, drive),
manifest SHA `a38-d21/MANIFEST.tsv`, inventaris lock lama
`a38-d21/old-lock-inventory.txt`.

## Hasil

| Drive | deV2 | warganet |
|---|---|---|
| Drive fence stub sintetis (final) | **57 PASS, 0 FAIL** (run2) | **57 PASS, 0 FAIL** (run1) |
| Drive run1 deV2 | 54 PASS, 3 FAIL (cacat uji, lihat §4) | — |
| Tick cron nyata pasca-instal | worker/watchdog/alert `verified_quiescence=1` | worker/watchdog/alert `verified_quiescence=1` |
| php -l | bersih semua berkas (www-data) | bersih semua berkas (www-data) |

## 1. Temuan yang dijawab

Audit `7646865593`: `run_bounded.php` kembali saat leader exit tanpa
cek descendant; PGID diambil sesudah timeout dan PGID hilang
dianggap kosong; GNU timeout bisa membuat process group sendiri;
`worker_supervisor.php` exit125 tanpa fencing persisten; cron
melepas flock host saat client docker exit. Logging exit125 bukan
fail-closed.

## 2. Desain yang dipasang (kedua billing)

**Fence persisten bersama dua lapis:**

- Container: `/run/lock/paylist-staging-fence.json` lewat
  `paylist_fence.php` (baru, kedua billing, SHA sama). Diambil
  atomik O_EXCL **sebelum** writer mulai, berisi token, label,
  leader pid, dan snapshot teramati (pid+starttime, pgid, sid) yang
  diperbarui berkala. Dibersihkan **hanya** sesudah quiescence
  terverifikasi: tidak ada pid/pgid/sid teramati yang hidup di
  `/proc`, tidak ada descendant leader, dan tidak ada pid teramati
  di `cgroup.procs` container.
- Host: `/var/lock/paylist-staging-fence.host`, diambil wrapper
  cron/deploy/requeue sebelum mulai, dibersihkan hanya sesudah
  fence container terbukti absen. Exit 125/126, client docker mati,
  atau fence container yang tetap ada sesudah batas tunggu =
  fence host ditinggalkan kotor; tick/deploy/requeue berikutnya
  ditolak/dilewati sampai operator
  `paylist-staging-fence.sh clear-verify --confirm-quiescent`
  membuktikan quiescence (scan writer hidup + survivor teramati)
  lalu membersihkan kedua fence.
- Bukti POSIX (`posix_kill`/`posix_getpgid`), `/proc`, atau
  `cgroup.procs` hilang = **fail-closed**: anak tidak dimulai,
  exit 125, fence ditinggalkan kotor, pihak berikutnya ditolak 126.
- Cgroup per-worker tidak bisa dibuat dari dalam container (sysfs
  cgroup read-only, `mkdir` rc=1 terbukti kedua staging 12 Des);
  supervisi setara yang dipakai: snapshot `/proc`
  descendant+pgid+sid berkala + keanggotaan `cgroup.procs`
  container + fence persisten. `cgroup.kill` container-wide tidak
  dipakai karena akan membunuh Apache juga.

**Dicek setiap writer/deploy/requeue termasuk alert:**

- Supervisor (`run_bounded.php` deV2, `worker_supervisor.php` wg,
  inti sama): ambil fence → spawn `setsid` + lapisan GNU timeout
  internal → token fence diteruskan via env ke anak.
- `effect_worker.php`, `mikrotik_watchdog.php`, `alert_worker.php`
  (kedua billing): gate token fence di kepala berkas; jalan langsung
  tanpa supervisor ditolak **126**.
- `mikrotik_requeue.php` (kedua billing): mengambil fence sendiri
  sebelum menyentuh DB; fence aktif ditolak 126; dibersihkan saat
  shutdown hanya sesudah quiescence descendant terverifikasi.
  Wrapper host kanonis `paylist-staging-requeue.sh` menambah flock
  + fence host.
- Deploy kanonis `paylist-staging-deploy.sh` (pengganti
  audit35-singlewriter): intent dipasang sebelum menunggu flock;
  sesudah flock, fence host+container diambil sebelum tulisan apa
  pun; fence aktif/kotor = **exit 6 FENCE-REFUSED tanpa tulis**;
  fence dibersihkan di trap hanya sesudah clear-verify membuktikan
  quiescence. Deploy dibunuh paksa = kedua fence kotor.
- Cron: deV2 wrapper diperbarui, warganet kini wrapper baru
  `paylist-wg-cron.sh` (sebelumnya baris flock inline); ketiganya
  worker/watchdog/alert lewat satu lock + intent + fence host +
  cek fence container. Watchdog wg deadline supervisor 50→25 dtk
  (host timeout 38, selaras deV2); worker/alert wg host timeout
  55→58 dtk.

**Perbaikan supervisor:**

- Leader exit normal **tidak** langsung kembali: descendant
  diperiksa; bila masih hidup di-TERM → grace → KILL himpunan
  teramati, quiescence diverifikasi, exit **125** fencing event
  (fence container dibersihkan sesudah terverifikasi; wrapper host
  meninggalkan fence host kotor untuk perhatian operator).
- PGID/SID leader + semua descendant dicatat **sebelum** deadline
  (snapshot `/proc` tiap 50 mdtk). PGID leader tidak terbaca
  padahal leader hidup >2 dtk = fail-closed 125, bukan grup kosong.
- GNU timeout process group sendiri ditangani: pembunuhan dan
  verifikasi memakai himpunan pgid/sid/pid teramati (log
  `observed_pgids`), bukan satu PGID tebakan. Lapisan GNU timeout
  tetap di dalam grup agar supervisor yang dibunuh paksa tetap
  membatasi anak; fence persisten menahan writer berikutnya.
- Survivor tak terverifikasi = exit 125 + fence kotor (bukan hanya
  log). Fence aktif saat mulai = exit 126, anak tidak dimulai.

## 3. Bukti uji stub sintetis terisolasi (57/0 kedua billing)

Stub `/tmp/a38-stub-*.php` di container (env
`PAYLIST_SUPERVISOR_ALLOW_TEST=1`, cron tidak menyetelnya), tanpa
router nyata/produksi/antrean lama; fixture dibersihkan, marker
tidak ada yang tertulis:

1. Gate langsung: effect/watchdog/alert tanpa supervisor = 126.
2. Stub normal rc0, fence dibersihkan.
3. **Leader exit normal + child hidup 30 dtk**: supervisor TERM
   descendant, kembali <1 dtk rc125, child mati, marker tidak
   tertulis, quiescence terverifikasi.
4. **Nested process group** (child `setsid` sendiri) + deadline:
   rc124, snapshot mencatat `observed_pgids=2 observed_sids=2`,
   tidak ada survivor.
5. **Bukti proc hilang** (sintetis `PAYLIST_FENCE_PROC_ROOT`):
   exit125 anak tidak dimulai, fence kotor; writer berikutnya 126,
   requeue 126, deploy exit6 tanpa tulis (SHA tetap); clear-verify
   lalu writer jalan lagi.
6. **Supervisor SIGKILL**: fence persisten menolak writer berikutnya
   126; anak yatim dibatasi GNU timeout internal, marker tidak
   tertulis; fence tetap kotor sampai clear-verify.
7. **Host client + wrapper SIGKILL sebelum deadline**: flock bebas,
   tetapi tick cron berikutnya dilewati **FENCE-ACTIVE** (bukan
   flock), writer 126, requeue wrapper 126, deploy exit6;
   supervisor container menegakkan deadline dan membersihkan fence
   container; fence host tetap kotor dan tick tetap dilewati sampai
   clear-verify operator.
8. Deploy idempotent fence-aware rc0, fence+intent bersih.
9. **Backlog berkelanjutan + watchdog**: stub backlog 6 dtk/tick,
   progres terbatas tepat 2/tick ×4 (counter 8), watchdog heartbeat
   4/4 di sela, fence bersih tiap tick.
10. **Contention intent deploy**: holder flock 12 dtk, deploy
    `--wait 30` memasang intent, tick cron dilewati intent (tidak
    menyalip), deploy memperoleh lock rc0, intent bersih, tick
    watchdog nyata jalan lagi `verified_quiescence=1`.

Tick cron nyata pasca-instal kedua billing: worker/watchdog/alert
berjalan dengan baris supervisor `verified_quiescence=1`, outbox
pending_total=0, alert failed_total tetap (deV2 12, wg 6 — antrean
lama tidak disentuh), fence host/container absen, notify POST
kosong 401, fence/supervisor via web 403.

## 4. FAIL run1 deV2 (54/3) — cacat uji, diperbaiki

1. Fence host awal: balapan tick cron nyata 14:20 yang sedang
   berjalan saat drive mulai. Drive kini menunggu fence absen.
2. Flock bebas sesudah SIGKILL + tick fence: GNU timeout membuat
   process group sendiri untuk client docker sehingga client selamat
   dari kill grup wrapper dan tetap memegang flock sampai deadline
   (aman, tetapi bukan skenario yang diuji). Drive kini membunuh
   client docker eksplisit — itu sendiri bukti temuan GNU timeout.
   Run2: **57 PASS, 0 FAIL**.

Insiden instalasi wg: migrasi cron pertama gagal quoting bersarang
(`printf '%s\n'` di dalam `bash -c '...'`); supervisor/gate/fence
sudah terpasang dan cron lama tetap aman lewat supervisor. Diperbaiki
dengan skrip berkas terpisah `migrate-cron-wg.sh` +
`install-host-wrappers.sh` di bawah flock+intent; terverifikasi
cron wrapper + SHA + smoke 403/401.

## 5. Entrypoint harness lock lama

Inventaris `a38-d21/old-lock-inventory.txt` (path + SHA sebelum/
sesudah): **25** entrypoint deV2 lock lama non-generik (angka
audit37) + 10 padanan wg + 6 salinan generik
`audit35-singlewriter.sh` tanpa fence + 1 drive A37 pra-fence =
**41 berkas dinonaktifkan eksplisit** dengan guard
`DINONAKTIFKAN-A38D21` exit 126 di kepala berkas (terverifikasi
41/41 guard ada, sampel .sh exit 126). Isi historis di bawah guard
tidak diubah. Pemakaian ulang wajib migrasi ke fence persisten
dulu. Salinan di `a38/` milik pekerjaan paralel tidak disentuh.

## 6. SHA / backup / keadaan akhir

Container (live terverifikasi = manifest):

- `paylist_fence.php` kedua billing:
  `d71cad928921a1e1805d44f5bfca4d9fd6012854254e67cde7bd213d128e3b32`
- deV2 `run_bounded.php d51c9a0a…`, `effect_worker.php 82f8fee7…`,
  `mikrotik_watchdog.php 91dd3cfc…`, `alert_worker.php 00131207…`,
  `mikrotik_requeue.php 7ac2d3b1…`
- wg `worker_supervisor.php 23be3c7e…`, `effect_worker.php
  17619aea…`, `mikrotik_watchdog.php bdee908e…`,
  `alert_worker.php 08b8ffa9…`, `mikrotik_requeue.php 6f4b696c…`
- Host: `paylist-dev2-cron.sh 2fb5ba60…`, `paylist-wg-cron.sh
  0be730fd…`, `paylist-staging-fence.sh e1b3de7e…`,
  `paylist-staging-requeue.sh 5d351b6b…`,
  `paylist-staging-deploy.sh 2c3bb26d…` (kedua host sama untuk
  tiga terakhir).

Backup `.bak` di luar webroot:
`/usr/local/app/deV2/backup-a38d21-20261212/` dan
`/usr/local/app/app-warganet-staging/backup-a38d21-20261212/`
(berkas container pra-patch, wrapper/cron/crontab lama, `.bak`
deploy per berkas). php -l bersih semua (www-data). Fixture stub
dibersihkan dari container; fence/intent absen; tidak ada proses
stub tersisa.

## 7. NOT RUN / residual

- Produksi/merge/pilot/capture/push/posting PR: NOT RUN, tidak
  diotorisasi.
- Survivor D-state sungguhan: NOT RUN (tidak bisa dibuat aman di
  staging); jalur exit125+fence kotor dibuktikan lewat bukti-hilang
  sintetis dan supervisor-death. D-state akan menghasilkan exit125
  + fence kotor yang sama sampai quiescence terbukti.
- Restart container menghilangkan fence container bersama semua
  prosesnya; fence host tetap ada dan menahan tick sampai
  clear-verify (fail-closed, perlu operator sesudah restart bila
  fence host tertinggal).
- Writer web (notify/rematch/payment) tidak mengambil fence host;
  keselamatan konkurensinya tetap transaksi DB + klaim spent +
  GET_LOCK, seperti sebelumnya. Tidak ada klaim deadlock-free
  global.
- Root yang menulis berkas langsung di luar entrypoint kanonis
  tidak bisa dicegah fence; entrypoint kanonis kini semuanya
  ter-fence dan jalur lama dinonaktifkan.
- D17 NOT RUN, D19 owner-handled, legacy collision/cross-channel/
  evidence hold tetap terbuka. Status **PARTIAL / RELEASE HOLD**.

Mohon re-audit independen P1 D21 atas fence persisten ini. Tanpa
GO/merge/produksi/pilot/capture sampai owner memutuskan.
