# Audit39-P1 — D21 ack positif bertoken/generasi + boundary job container (staging saja)

**Tanggal:** 12 Des 2026. **Referensi:** audit ChatGPT PR #8
`7648648274` (PARTIAL/RELEASE HOLD), P1 D21. **Lingkup:** STAGING
kedua billing saja — deV2 (stbjkt, container `deV2` :4600, ID
`7a38509fb05346a7f91811367ea4ab5a72939f72592fdb3d85b63d32d0deb635`)
dan warganet staging (laptopgrt2, container `warganet-staging`
:3110, ID `41d6fc896001a90adf06ce50c76013b884622039efff3f8424d73f9bf3352009`).
Tanpa produksi, merge, pilot, capture, replay antrean lama, router
nyata. Log 918/919/920 tidak disentuh (drive tanpa akses DB).
Status keseluruhan tetap **PARTIAL / RELEASE HOLD**; re-audit
independen diminta. P0 finance audit yang sama di luar scope
tugas ini.

Source persis live + drive + stub + log mentah (termasuk run
gagal) di `a39-p1/`, manifest SHA `a39-p1/MANIFEST.tsv`.

## Hasil

| Drive stub sintetis terisolasi | deV2 | warganet |
|---|---|---|
| Run final | **69 PASS, 0 FAIL** (run3, generasi 19→30) | **69 PASS, 0 FAIL** (run3, generasi 24→35) |
| Run gagal sebelumnya | run1 54/15, run2 60/9 | run1 68/1, run2 68/1 |
| Tick cron alami pasca-instal | effect+watchdog ACK-OK (gen 37–42) | effect+watchdog ACK-OK (gen 13, 36, 37) |
| php -l www-data / bash -n | bersih | bersih |
| Web fence/supervisor / notify kosong | 403 / 403 / 401 | 403 / 403 / 401 |

Run gagal dipertahankan apa adanya di `a39-p1/logs/`:
deV2 run1 `--hostname` konflik `--network container:` (job gagal
create, fence kotor fail-closed, dibersihkan isolasi+rekonsiliasi);
run2 log stderr job tertelan `docker logs 2>/dev/null`, client
dibunuh sebelum job start (sisa job `Created` gen15 dihapus persis
nama), spec SHA-mismatch ternyata idempotent. Warganet run1/run2
cek ack balapan waktu (run2 drive lama ter-upload ke path salah).
Semua diperbaiki dan run final bersih kedua billing.

## 1. Temuan yang dijawab

Audit `7648648274`: `paylist_fence.php` melewati entri `/proc` tak
terbaca diam-diam, hanya memverifikasi PID/PGID/SID teramati,
memperlakukan kegagalan baca sebagai absen, status kembali 0;
wrapper host menyamakan ketiadaan dengan quiescence termasuk exit
docker abnormal sebelum supervisor acquire. Dituntut ack
penyelesaian positif spesifik-run (token/generasi), tidak pernah
clear dari ketiadaan sesudah exit abnormal, ENOENT dibedakan dari
tak terbaca/rusak fail-closed, boundary cgroup/container job
terkelola host atau larangan spawn yang ditegakkan, uji orphan
cepat/visibilitas parsial/start tertunda/client mati/pemulihan,
clear-verify bukan himpunan teramati+regex, target recovery
terikat ID container persis, tanpa bypass requeue/deploy langsung.

## 2. Desain yang dipasang (kedua billing)

**Host otoritas run** (`paylist-run-lib.sh` baru, di-source
cron/requeue/deploy/fence):

- Per run host membangkitkan token acak 32 byte + **generasi
  monotonik** (`/var/lock/paylist-staging-generation`, tmp+rename+
  fsync di bawah flock; berkas rusak/tak terbaca = fail-closed
  125, tidak pernah di-reset). Fence host JSON + fence container
  utama hanya menyimpan **hash** token, generasi, label, ID
  container target persis, nama/ID job, `start_by`, ack dir.
  Token plaintext hanya berkas mode 600 di ack dir host yang
  di-mount ke job; tidak dicetak.
- **Boundary job container efemeral terkelola host**: supervisor
  berjalan sebagai PID 1 job container dari image container
  target yang sama, `--network container:<target>` (netns sama,
  DB sama), mount html yang sama (+ `.env` deV2), ack dir di
  `/run/paylist-job`. PID/cgroup namespace job sendiri: orphan
  reparent/new-session tetap anggota cgroup job; supervisor exit
  menghancurkan namespace. Kelayakan dibuktikan sebelum
  implementasi kedua host (orphan `setsid sleep 20` mati seketika
  saat PID 1 job exit).
- **Ack positif atomik**: supervisor menulis
  `/run/paylist-job/ack.json` (tmp+rename+fsync) berisi hash
  token, generasi, label, exit, ID container persis, nama job,
  `verified_quiescence=1` **hanya** sesudah quiescence
  terverifikasi dan exit anak normal (bukan 124/125/126).
  Quiescence boundary job = scan `/proc` lengkap + `cgroup.procs`
  job hanya supervisor sendiri (zombie adopsi di-reap); survivor
  orphan di-TERM→grace→KILL semua pid job selain supervisor,
  exit 125 tanpa ack.
- **Host clear hanya ack cocok + exit normal**: `docker wait`
  exit abnormal 124/125/126/137, timeout host (job di-kill persis
  ID), wait gagal, ack absen/salah field apa pun, ID container
  berubah, job gagal dihapus, clear-host container gagal — semua
  meninggalkan fence host+container kotor, tick berikutnya
  dilewati FENCE-ACTIVE, requeue 126, deploy exit 6 tanpa tulis.
  Ketiadaan fence/proses tidak pernah jadi alasan clear.
- **Start terlambat ditolak**: supervisor memeriksa
  `PAYLIST_RUN_START_BY` (host: sekarang+20 dtk) sebelum acquire
  dan sebelum spawn; lewat batas = exit 125
  `LATE-START-REFUSED`, anak tidak dimulai, tanpa ack.
- **ENOENT vs tak terbaca/rusak**: fence (absent rc0 / aktif rc6 /
  rusak-tak terbaca rc125), scan `/proc` (entri stat tak
  terbaca/rusak yang direktorinya masih ada = scan tidak lengkap
  = bukti tidak cukup fail-closed; direktori hilang = proses exit
  sah), `cgroup.procs` ENOENT vs tak terbaca dibedakan di pesan,
  job persis ID absent hanya bila docker menjawab "no such"
  (error lain = unknown fail-closed), berkas generasi rusak
  fail-closed tanpa reset.
- **Supervisor/requeue/worker langsung ditolak**: target nyata
  tanpa konteks run host lengkap (token/generasi/label/start_by/
  ID container/job/ack) + boundary job = 126. Requeue berjalan
  lewat wrapper host di job yang sama (supervisor allowlist +
  argumen `--actor/--reason` terbatas); requeue langsung di
  container utama 126 baik fence kotor maupun bersih. Deploy
  host memakai token/generasi yang sama; ack deploy hanya exit 0
  (sukses/idempotent) atau 4 (SHA-MISMATCH tanpa tulis), exit
  lain/dibunuh = fence kotor.
- **Clear-verify** (`paylist-staging-fence.sh`) hanya tiga jalan:
  (a) ack-recovery — ack cocok persis fence + job persis ID
  exit/absen + `--expect-container-id` sama persis fence dan
  container kini, tanpa rekonsiliasi; (b) isolasi terverifikasi —
  job persis ID exit/absen (atau `--kill-job-exact-id` yang cocok
  persis, atau job `Created` belum pernah start dihapus persis
  ID; wrapper mati saat create dicari via nama job persis fence)
  + `--reconcile-uncertain-effects="..."` operator, tercatat di
  `/var/log/paylist-fence-clear.log`; (c) restart terkendali —
  `--expect-old-container-id` persis fence +
  `--expect-new-container-id` persis container kini + job
  exit/absen + rekonsiliasi. Target salah, job masih jalan, ack
  salah tanpa rekonsiliasi, fence legacy/rusak tanpa
  rekonsiliasi = 125 fence tetap kotor. Sisi container
  (`paylist_fence.php clear-verify`) menegakkan scan lengkap,
  tidak ada writer/survivor, ikatan generasi+ID persis, dan mode
  ack/isolasi/restart yang sama; `--confirm-quiescent` saja tidak
  lagi cukup.

## 3. Bukti uji stub sintetis terisolasi (69/0 kedua billing)

Stub `/tmp/a39-stub-*.php` di-mount read-only ke job hanya bersama
env uji drive (cron tidak menyetelnya); tanpa router/DB/antrean
lama; fixture dibersihkan, tidak ada sisa job container:

1. Stub normal rc0 + exit7: ack cocok, fence dibersihkan, generasi
   naik monotonik.
2. **Orphan cepat reparented/new-session** (`setsid` + leader exit
   segera): rc125 fencing event, marker tidak tertulis sesudah
   9 dtk, tanpa ack, fence kotor.
3. Bypass saat kotor: requeue wrapper 126, deploy exit 6 tanpa
   tulis (SHA tetap), requeue langsung 126, worker langsung 126,
   supervisor langsung tanpa konteks host 126, cron tick dilewati
   FENCE-ACTIVE.
4. Clear-verify target salah (ID nol) 125 fence tetap; tanpa
   ack/rekonsiliasi 125; isolasi+rekonsiliasi 0 pemulihan.
5. **Exit abnormal 125 tanpa ack**; ack token/generasi salah
   ditanam → recovery tanpa rekonsiliasi 125; unit verifikasi ack:
   cocok diterima, salah token_hash/generation/label/exit/
   container_id/job_name/verified_quiescence semua ditolak.
6. **Start tertunda sebelum acquire** (`start_by` lampau):
   `LATE-START-REFUSED` 125, anak tidak dimulai, tanpa ack,
   pemulihan isolasi+rekonsiliasi.
7. **Visibilitas proc parsial** (fake proc root, entri stat rusak):
   125 anak tidak dimulai, fence kotor, pemulihan. Fence ENOENT
   rc0 vs rusak rc125 vs tak terbaca rc125.
8. **Client/wrapper mati** saat job running (kill process group
   wrapper): job selesai, ack positif tertulis, fence tetap
   kotor, pemulihan **ack-recovery** rc0 tanpa rekonsiliasi.
9. **Timeout host** 3 dtk vs stub sleep 20: job di-kill persis ID
   (state exited), marker absen, fence kotor, pemulihan
   isolasi+rekonsiliasi.
10. Deploy idempotent rc0 ack-clear; SHA-mismatch rc4 ack-clear
    tanpa tulis. Generasi rusak unit rc125 tanpa reset.
11. Pemulihan akhir stub normal rc0, fence absen, generasi
    monotonik, tidak ada sisa job/fixture.

Tick cron alami sesudah instal (operasi staging normal, bukan uji
router): deV2 effect gen39/41 + watchdog gen40/42 ACK-OK
`pending_total=0`; warganet effect gen13/37 + watchdog gen36
ACK-OK `pending_total=0`. Overhead job container teramati
~2–5 dtk/tick termasuk create/start/wait/rm di kedua host.

## 4. SHA sebelum/sesudah, backup

Sebelum (persis manifest audit38, terverifikasi preflight):
`paylist_fence.php d71cad92…` kedua billing; deV2
`run_bounded.php d51c9a0a…`, cron `2fb5ba60…`; warganet
`worker_supervisor.php 23be3c7e…`, cron `0be730fd…`; fence tool
`e1b3de7e…`, requeue `5d351b6b…`, deploy `2c3bb26d…` kedua host;
`paylist-run-lib.sh` belum ada.

Sesudah (live terverifikasi = `a39-p1/MANIFEST.tsv`):
`paylist_fence.php 0f817d2d…` kedua billing; deV2
`run_bounded.php e80cd157…`, cron `9bf36eab…`; warganet
`worker_supervisor.php 3a9ad892…`, cron `84a916fc…`; lib
`d71fe7f1…`, fence tool `65329185…`, requeue `3edfa9b1…`,
deploy `c41966a7…` kedua host.

Backup `.bak` di luar webroot sebelum ubah berkas:
`/usr/local/app/deV2/backup-a39p1-20261212/` dan
`/usr/local/app/app-warganet-staging/backup-a39p1-20261212/`
(berkas container + wrapper host pra-patch, termasuk salinan
pra-perbaikan hostname/fix2 deV2). Instal di bawah intent+flock,
fence absen dicek sebelum/sesudah, php -l www-data + bash -n
bersih, smoke web 403/403/401 kedua billing.

## 5. NOT RUN / residual jujur

- Produksi, merge, pilot, capture, posting GitHub: **NOT RUN**,
  tidak diotorisasi. P0 finance audit `7648648274`: di luar scope
  tugas ini, tidak disentuh.
- Restart container target terkendali: **NOT RUN** (container
  staging tidak di-restart untuk uji ini). Jalur kode
  old/new ID persis + rekonsiliasi terpasang dan penolakan target
  salah teruji, tetapi mode restart belum dieksekusi live.
- Survivor D-state sungguhan: NOT RUN (tidak bisa dibuat aman di
  staging); jalur exit125+fence kotor dibuktikan orphan/timeout/
  proc-parsial sintetis.
- Regresi konsolidasi D20/cross/MT: **NOT RUN** pada tugas ini.
  Catatan migrasi: harness lama yang memanggil supervisor
  langsung untuk target nyata kini ditolak 126 by design; regresi
  berikutnya wajib lewat wrapper cron/requeue/job atau konteks
  host yang sama.
- Residual: root host/container yang menulis langsung di luar
  entrypoint kanonis tidak bisa dicegah fence (token file ack dir
  mode 600 host, mount job saja); daemon docker adalah trust
  boundary job; berkas generasi yang dihapus root akan mengulang
  nomor generasi (token acak tetap membedakan ack, hash tidak
  cocok lintas run); exit abnormal/timeout/deploy gagal selain
  0/4 kini meninggalkan fence kotor yang butuh operator
  clear-verify+rekonsiliasi — disengaja fail-closed sesuai audit,
  bukan auto-recovery. Writer web (notify/rematch/payment) tetap
  tidak mengambil fence host; keselamatan konkurensinya transaksi
  DB + klaim spent + GET_LOCK seperti sebelumnya. D17 NOT RUN,
  D19 owner-handled, legacy collision/cross-channel/evidence hold
  tetap terbuka. Status **PARTIAL / RELEASE HOLD**.

Mohon re-audit independen P1 D21 atas ack bertoken/generasi +
boundary job ini. Tanpa GO/merge/produksi/pilot/capture sampai
owner memutuskan.
