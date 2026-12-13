# Audit44-D21: Containment job/cgroup wajib, stub-only tanpa efek nyata (staging saja)

**Tanggal:** 13 Des 2026 08:50–09:14 WIB. **Referensi:** re-audit
ChatGPT Audit42/43 (PARTIAL / RELEASE HOLD, head `6098a65f`),
bukti `audit42.md`, `audit42-b.md`, `audit43.md`. **Lingkup:**
STAGING kedua billing saja: deV2 (stbjkt, container `deV2`
:4600, ID `7a38509f…`) dan warganet staging (laptopgrt2,
container `warganet-staging` :3110, ID `694a33fd…`). Tanpa
produksi, merge, pilot, capture, replay antrean lama, kirim
WA/email/router live. Status tetap **PARTIAL / RELEASE HOLD**;
berkas ini bukan GO. D17/response-loss Android NOT RUN,
D19 owner-handled.

Log mentah, stub, drive, spec, dan patch di
`audit44-work/` (direktori ini juga dipakai tugas audit44 lain;
log D21: `logs/drive-wg2.log`, `logs/drive-dev2.log`,
`logs/deploy-*.log`, `logs/final-*.log`).

State awal dan akhir identik kedua billing: log 918/919/920
`logged` 3/3 hash
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`;
warganet klaim nonfixture `[61,"115932722886"]`, effect
outbox 0, alert outbox 32, prov 0; deV2 spent 73, effect
outbox 0, alert outbox 42 (pending 0), prov 0. Fence
host+container absen, intent absen, tidak ada sisa job
container, fixture/marker/stub host dibersihkan.

## Hasil

| Drive stub sintetis di job container | warganet | deV2 |
|---|---|---|
| Run final | **44 PASS, 0 FAIL** | **44 PASS, 0 FAIL** |
| Run gagal sebelumnya (dipertahankan) | 41/3 (pola stub langsung, env uji bocor ke watchdog) | 43/1 (assertion flock balapan) |
| php -l www-data / bash -n | bersih | bersih |
| Smoke root / fence web / supervisor web | 200 / 403 / 403 | 200 / 403 / 403 |
| Effect worker nyata tick job (pending 0) | ACK `verified_quiescence=1` | ACK `verified_quiescence=1` |

## 1) Inventaris entrypoint writer berefek kedua + disposition

Efek kedua = kirim WA/email, provisioning MikroTik, reap/
tulis outbox oleh worker. Containment wajib = job container
efemeral terkelola host (PID namespace + cgroup sendiri,
network namespace container target, token+generasi+ack,
fence host+container). Polling/snapshot `/proc` bukan
invarian; cgroup job yang menegakkan quiescence.

| Entrypoint | warganet (`paylist/`) | deV2 (`bayarQR/`) | Disposition audit44 |
|---|---|---|---|
| `effect_worker.php` (flush WA/email/MikroTik) | cron host `*/1` job | cron host `*/1` job | Job wajib; langsung 126; flush gate boundary |
| `alert_worker.php` (flush alert WA) | cron host `*/5` job | cron host `*/5` job (crontab root) | Job wajib; langsung 126; flush gate boundary |
| `mikrotik_watchdog.php` (reap outbox) | cron host `*/1` job | cron host `*/1` job | Job wajib; langsung 126 |
| `mikrotik_requeue.php` | wrapper host job | wrapper host job | Job wajib; langsung 126 |
| Supervisor `worker_supervisor.php` / `run_bounded.php` |: |: | **Diubah:** stub pun wajib konteks host + boundary job; langsung di container utama 126 |
| Stub uji `/tmp/a44-stubs/a44-stub-*.php` | mount ro ke job | mount ro ke job | **Diubah:** hanya di job, stub-only, tanpa token/generasi anak |
| Flush inline web: `paylist_rematch.php` | flush alert inline |: | **Dihapus:** enqueue saja, alert_worker job mengirim |
| Flush inline web: `notify.php`, `qris_rematch.php` | notify sudah enqueue saja | flush alert inline | **Dihapus (deV2):** enqueue saja |
| `notify.php`, `catat.php`, rematch (matcher/apply) | web, tulis DB + enqueue outbox | web, tulis DB + enqueue outbox | Bukan eksekutor efek kedua; flush kini ditolak gate bila dipanggil |
| `finance/manual_in.php` / `finance/in.php` | web, enqueue mikrotik/wa/email | web, enqueue | Sama: enqueue saja, eksekusi di job |
| `paylist_fence.php` CLI | status/acquire/clear | sama | Web langsung 403; include web untuk gate saja |

Di luar himpunan writer Paylist D21, tidak diubah tahap ini
dan dicatat sebagai residual inventaris: `cron/cronetter.php`
deV2 (CLI billing legacy, tidak terjadwal di container
staging; crontab host menunjuk v2New produksi: tidak
disentuh), `bayarQR/simulasi.php` deV2 (admin login + CSRF,
driver OTP merchant), `finance/bill_wa.php` dan
`cron/wa-*.php` warganet (legacy WA web/cron). Auditor yang
ingin containment untuk legacy itu perlu keputusan scope
tersendiri; klaim audit44 hanya writer Paylist di atas.

## 2) Perubahan yang dipasang (kedua billing)

1. **Supervisor stub wajib job.** Pengecualian lama
   (`PAYLIST_SUPERVISOR_ALLOW_TEST=1` + skrip `/tmp/a38-*.php`
   boleh tanpa konteks host di container utama) dihapus.
   Semua skrip: nyata maupun stub: wajib konteks run host
   lengkap (token/generasi/label/start_by/ID container
   persis/job/ack) + `PAYLIST_JOB_BOUNDARY=1`, kalau tidak
   126 sebelum spawn. Ini menutup residual audit43:
   descendant setsid + leader exit sangat cepat tidak lagi
   bergantung snapshot; ia tetap anggota cgroup job.
2. **Stub-only tidak bisa efek nyata.** Mode uji + worker
   nyata ditolak 126 di supervisor (termasuk di dalam job).
   Anak stub tidak menerima `PAYLIST_FENCE_TOKEN`/
   `PAYLIST_RUN_GENERATION`, menerima `PAYLIST_STUB_ONLY=1`,
   fence job dicap `stub=1`. `paylist-run-lib.sh` menolak
   `PRL_TEST_ENV` untuk label non-stub sebelum fence diambil.
3. **Gate efek kedua di titik flush.** `pf_effect_gate()`
   baru di `paylist_fence.php`: flush efek dan flush alert
   hanya bila boundary job + token/generasi fence cocok
   persis + bukan stub-only/mode uji; selain itu lempar
   `FENCE-REFUSED` fail-closed. `pf_child_gate()` diperketat
   sama (sebelumnya fence tanpa generasi diterima).
4. **Flush inline web dihapus** (warganet rematch; deV2
   notify + rematch). Alert terantri dan dikirim
   `alert_worker` terjadwal di job (kedua billing `*/5`).
   Konsekuensi: latensi alert web naik sampai tick alert
   berikutnya; tidak ada kirim inline tanpa containment.
5. **Port perbaikan snapshot audit43 ke deV2**
   `run_bounded.php` (pgid/sid leader hanya sesudah setsid
   `sid == pid`, sid supervisor tidak dicatat, poll 10 ms)
   deV2 sebelumnya belum memilikinya.
6. Akses HTTP langsung `paylist_fence.php` tetap 403
   (include dari web untuk gate diizinkan; run pertama
   sempat 200, diperbaiki dan di-deploy ulang, smoke 403).

SHA live akhir: warganet `worker_supervisor.php`
`da9a808b…`, deV2 `run_bounded.php` `a992300f…`,
`paylist_fence.php` `c9c8487c…` kedua billing, effect
outbox `4dbff76e…`/`2b0c6978…`, match `69c7a42e…`/
`1064c2b2…`, rematch `875d85fb…`/`140aca7c…`, notify deV2
`6f6fc006…`, `paylist-run-lib.sh` `83a5990a…` kedua host.
Backup `.bak` di luar webroot sebelum ubah:
`/usr/local/app/app-warganet-staging/backup-audit44-20261213/`
dan `/usr/local/app/deV2/backup-audit44-20261213/`
(termasuk run-lib). Deploy lewat alat singlewriter+fence+
ack, `php -l` www-data bersih, smoke 200.

Insiden deploy warganet run pertama (dipertahankan di
`logs/deploy-wg.log`): format `--smoke-url` salah
(`url:code` wajib) → smoke gagal → rollback alat deploy
ternyata off-by-one (berkas bergeser satu, supervisor
tertinggal patch). Terdeteksi dari SHA live, kelima berkas
dipulihkan persis dari `.bak` di bawah intent+flock
(`logs/restore-wg.log`, SHA basis terverifikasi), fence
kotor di-clear-verify isolasi+rekonsiliasi, lalu deploy
ulang bersih generation 1495. Rollback alat deploy itu
sendiri adalah temuan untuk diperbaiki terpisah; tidak
diklaim sehat di sini.

## 3) Bukti tanpa quiescence palsu (stub sintetis, 44/0 kedua billing)

Drive `drive-a44.sh` di host staging; stub di-mount
read-only ke job, marker di direktori bersama host.
Tanpa router/WA/email live, tanpa antrean lama.

1. Supervisor stub langsung di container utama
   (`docker exec` + `ALLOW_TEST`) **126**; effect/watchdog/
   alert/requeue langsung **126**; fence tetap absen.
2. Stub normal di job rc0 + ack, fence bersih.
3. **Descendant detached sesi-sendiri** (`setsid sh -c
   'sleep 8; touch marker'`, leader exit segera): rc125
   fencing event, fence host kotor persisten, writer
   berikutnya 126, marker tidak tertulis sesudah 9 dtk,
   clear-verify isolasi+rekonsiliasi, fence bersih.
   Warganet `observed_pids=1`: descendant tidak teramati
   snapshot, tetapi cgroup job menahannya; inilah bukti
   polling bukan invarian dan boundary yang bekerja.
4. **Leader exit cepat, child hidup:** rc125, fence kotor,
   marker absen, clear-verify.
5. **Nested process group/session** (setsid + leader tidur,
   deadline 3 dtk): rc124, `observed_pgids=2
   observed_sids=2`, fence kotor tanpa ack, marker absen,
   clear-verify.
6. **Stub-only menolak efek nyata:** stub mencoba spawn
   `effect_worker.php` (126), panggil flush efek langsung
   (`FENCE-REFUSED`), panggil flush alert langsung
   (`FENCE-REFUSED`): `REAL-EFFECT-DITOLAK-SEMUA`, outbox
   tidak berubah. Supervisor mode uji + worker nyata di
   dalam job juga 126 sebelum spawn, fence kotor,
   clear-verify.
7. **Supervisor mati:** `docker kill` job (PID 1 supervisor
   SIGKILL) → rc137 tanpa ack, fence kotor persisten,
   marker absen (namespace job hancur), tidak ada job
   berjalan, clear-verify isolasi+rekonsiliasi.
8. **Host wrapper mati:** process group wrapper SIGKILL
   sebelum ack → flock bebas, fence tetap kotor (bukan
   clear dari ketiadaan), job menyelesaikan stub + ack,
   clear-verify **ack-recovery** tanpa rekonsiliasi.
   Run pertama deV2 assertion flock FAIL 1 (balapan cek);
   assertion diperbaiki retry 10 dtk, run ulang 44/0,
   log run pertama dipertahankan.
9. Pemulihan: stub ok lagi, watchdog nyata tick job ack
   `verified_quiescence=1`, fence akhir absen, tidak ada
   sisa job container. Effect worker nyata tick job juga
   ACK di verifikasi akhir kedua billing (pending 0).

Fence kotor persisten wajib bila containment tidak
terbukti: setiap exit abnormal di atas (124/125/126/137,
host wrapper mati) meninggalkan fence host+container
kotor, writer berikutnya ditolak/dilewati, dan clear hanya
lewat ack-recovery persis atau isolasi+rekonsiliasi
tertulis. Tidak ada clear dari ketiadaan.

## 4) Pemetaan 8 FAIL Audit42 → PASS Audit43

Sumber: `audit42.md`/`audit42-b.md` (49 PASS, 8 FAIL),
drive yang sama persis di `audit42/wg/drive-d21-wg.sh`
(57 assertion) dan log PASS audit43
`audit43-work/logs/drive-d21-wg.log` (57/0). Log mentah
run 49/8 audit42 **tidak terbit** di bundle audit42
(hanya ringkasan seksi 3/4), jadi 3 FAIL terkonfirmasi
per-assertion dan 5 sisanya tidak bisa diidentifikasi
persis dari sumber yang ada: tidak difabrikasi di sini.

| # | FAIL Audit42 | Bukti | Assertion PASS Audit43 (log 57/0) |
|---|---|---|---|
| 1 | `leader-child exit125 fencing event`: supervisor rc0 `observed_pids=1` | audit42-b §5, audit43 §2 repro 5/6 | PASS #8 `leader-child exit125 fencing event` (rc125, `observed_pids=3`) |
| 2 | `tidak ada child tersisa`: child `sleep 30` tersisa | audit42-b §5 | PASS #11 `tidak ada child tersisa` |
| 3 | `tidak ada survivor nested`: survivor terdeteksi grep `sleep 30` | audit42-b §5 | PASS #16 `tidak ada survivor nested` |
| 4–8 | Lima FAIL cascade survivor yang sama; label persis **tidak tercatat** di log terbit audit42 | 49+8=57, seksi 3/4 sumbernya | Assertion sekelas yang PASS audit43: #12 fence container dibersihkan sesudah quiescence, #17 fence bersih sesudah nested, #28 anak yatim tidak ada survivor, #39 supervisor membersihkan fence container sesudah deadline, #57 tidak ada proses stub tersisa |

Akar yang sama untuk kedelapan: snapshot pertama
mendahului `setsid()` leader, `leader_pgid` tercatat grup
supervisor, orphan descendant (pgid=sid=pid leader) tidak
pernah cocok himpunan teramati, quiescence dinyatakan
bersih palsu. Audit43 memperkecil jendela itu di jalur
stub container utama; audit44 menghapus jalurnya
stub kini hanya di job cgroup, dan drive §3 di atas
membuktikan descendant detached yang tidak teramati
snapshot tetap terkandung.

## 5) NOT RUN / residual jujur

- Produksi/merge/pilot/capture/replay antrean lama, kirim
  WA/email/router live, D17/response-loss Android:
  **NOT RUN**, tidak diotorisasi. D19 owner-handled.
- Regresi konsolidasi (D20/cross/x4c/MT/audit41/42):
  **NOT RUN** tahap ini. Catatan: harness lama yang
  memanggil flush/supervisor langsung di container utama
  kini ditolak 126/`FENCE-REFUSED` by design; regresi
  berikutnya wajib lewat wrapper host/job atau konteks
  yang sama, dan assertion flush inline web disesuaikan.
- Root host/container yang menulis langsung di luar
  entrypoint kanonis tidak bisa dicegah fence; daemon
  docker adalah trust boundary job. Stub root di dalam
  job secara teori bisa mengakses DB/jaringan container
  target: gate stub-only menolak jalur kanonis efek
  nyata (terbukti §3.6), bukan sandbox melawan root.
- Rollback alat deploy off-by-one (insiden §2) belum
  diperbaiki; deploy berikutnya yang gagal smoke bisa
  menggeser berkas lagi. Perlu perbaikan + uji rollback
  tersendiri.
- Legacy entrypoint di luar writer Paylist (§1) belum
  ter-contain; recurring sah butuh bukti independen per
  pembayaran, ACL per-router, deny-list TTL 24 jam, dan
  residual audit42/43 lain tetap terbuka.
- Survivor D-state sungguhan: NOT RUN (tidak aman dibuat
  di staging); jalur fence kotor dibuktikan orphan/
  timeout/supervisor-mati/host-mati sintetis.

Mohon re-audit independen P1 D21 atas containment ini.
Tanpa GO/merge/produksi/pilot/capture sampai owner
memutuskan.
