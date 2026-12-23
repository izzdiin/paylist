# Audit52 — D33: akar stale fence gen3872, evidence hold, D17 (staging saja)

**Tanggal:** 14 Des 2026 ±06:09–06:22 WIB. **Keputusan:** owner D33
APPROVED (`a07-merge/review-7682265329.txt`): prioritaskan akar stale
fence generation 3872 (alert), evidence hold Android, D17 hanya bila
aman dalam cakupan staging yang sudah disetujui. **Lingkup pekerja ini:**
investigasi + perbaikan staging saja. Tanpa produksi, merge, pilot,
capture, replay, kirim live. Alert tidak diaktifkan. Log 918/919/920
tidak dihapus/di-rebind/di-replay. Bukti gagal run1 audit51
dipertahankan. Status tetap **PARTIAL / RELEASE HOLD**, B14/CAPTURE
HOLD, D19 owner-handled, deny-list produksi ditunda.

## 1) Akar stale fence generation 3872 — TERBUKTI dari log host

Bukan job mati misterius. Rantai persis di `/var/log/dev2-alert-worker.log`
(stbjkt), 13 Des 2026 WIB:

```
20:50:51 RUN label=alert generation=3872 job=paylist-job-3872-123404
13:50:54Z flush {"reaped":0,"sent":0,"failed":0,...} failed_total=12
13:50:54Z supervisor label=alert PGID leader tidak terbaca (bukti hilang, fail-closed) — TERM descendant/pgid teramati
13:50:54Z supervisor ... leader_pid=8 leader_pgid=8 observed_pids=2 observed_pgids=1 observed_sids=1 dur_s=2.214 child_exit=? fencing_event=pgid-hilang verified_quiescence=1
13:50:54Z FENCING-EVENT label=alert pgid-hilang terkandung, quiescence terverifikasi, fence container dibersihkan
FENCING label=alert generation=3872 exit abnormal=125 — tanpa ack positif, fence host+container ditinggalkan kotor sampai clear-verify
20:55:46 alert dilewati: FENCE-ACTIVE host state=ok generation=3872 label=alert
```

Effect (gen3870, 20:50:09 ACK-OK) dan watchdog (gen3871, 20:50:41
ACK-OK) tepat sebelumnya bersih; sesudah gen3872 semua tick
effect/watchdog/alert dilewati FENCE-ACTIVE sampai clear-verify resmi
audit51 22:13:35 (`/var/log/paylist-fence-clear.log` baris 124,
mode isolasi+rekonsiliasi). Flush alert sendiri selesai normal
(sent 0, pending 0); yang gagal adalah bukti supervisor, bukan worker.

Mekanisme di `run_bounded.php` (deV2, basis `a992300f…`) dan
`worker_supervisor.php` (warganet, basis `da9a808b…`), logika identik:

- Leader = `setsid timeout php <worker>`. Snapshot /proc mencatat
  `leaderPgid` hanya bila `scan[leaderPid].sid === leaderPid`
  (setsid sudah jalan). Poll 10 ms.
- Vonis lama: `leaderPgid === null && elapsed > 2.0` →
  `pgidMissing` → terminate → exit 125 tanpa ack → fence host kotor.
- Snapshot diambil di awal iterasi, lalu `persistObserved()`, lalu
  status, lalu vonis memakai `leaderPgid` dari snapshot itu. Bila
  supervisor terblokir/deschedule sesudah snapshot pra-setsid
  (stbjkt ARM cap 1,2 GHz, load tinggi), atau setsid leader sendiri
  kelaparan CPU >2 dtk, vonis dijatuhkan dari snapshot basi padahal
  anak sehat. `dur_s=2.214` cocok: vonis tepat sesudah ambang 2 dtk,
  terminate + quiescence terverifikasi ±0,2 dtk.
- Ini satu-satunya jalur ke `fencing_event=pgid-hilang` di kode, dan
  satu-satunya peristiwa itu di seluruh log deV2 (alert RUN 416,
  ACK-OK 415; effect RUN 2067, watchdog RUN 2090, abnormal lain 0)
  maupun warganet (alert/effect/watchdog RUN 437/2167/2185,
  pgid-hilang 0, abnormal 0). Fail-closed-nya sendiri benar;
  cacatnya vonis tanpa snapshot segar.

Reproduksi deterministik race (SIGSTOP tepat di jendela pra-setsid)
**NOT RUN**: jendelanya milidetik dan tidak deterministik; akar
dibuktikan log host + keunikan jalur kode di atas, bukan diklaim dari
reproduksi.

## 2) Perbaikan staging + uji recovery/fencing

Perbaikan minimal, sama di kedua supervisor staging: sebelum vonis
`pgid-hilang`, polling snapshot+status segar maks 3 dtk lagi. PGID
terbaca = lanjut normal; leader exit = jalur exit normal; scan tak
lengkap = procPartial fail-closed; deadline tercapai = timedOut;
tetap tak terbaca padahal leader hidup sesudah grace = `pgidMissing`
fail-closed seperti lama. Fence dipegang selama grace, deadline tetap
ditegakkan, tidak ada writer overlap, ack tetap hanya sesudah
quiescence terverifikasi. Tidak ada pelemahan fencing.

Deploy lewat wrapper resmi `paylist-staging-deploy.sh` (singlewriter
lock + intent + fence host/container + backup .bak di luar webroot +
php -l www-data + smoke), dua langkah (v1 snapshot segar, lalu v2
grace 3 dtk; backup tiap langkah dipertahankan):

| Billing | Berkas | Basis → live akhir | Deploy gen | Backup asli |
|---|---|---|---|---|
| deV2 (stbjkt :4600) | `bayarQR/run_bounded.php` | `a992300f…` → `0f454c9a36027cb2db2a95697a615931063748719fd5a40096235436ddbc08d4` | 4950, 4955 | `/usr/local/app/deV2/backup-audit52-d33-20261214/run_bounded.php.bak-20261214-audit52d33` |
| warganet (laptopgrt2 :3110) | `paylist/worker_supervisor.php` | `da9a808b…` → `a4c57efa8d13b07590657565e9e21edbd95ad322893d05ad737cb7fe9f0ffa5d` | 4420, 4425 | `/usr/local/app/app-warganet-staging/backup-audit52-d33-20261214/worker_supervisor.php.bak-20261214-audit52d33` |

Smoke tiap deploy: root 200 (sesudah redirect; tanpa redirect 302),
notify POST `{}` tanpa secret 401. Fence/intent bersih sesudah deploy.

Uji sesudah v2 live (log di `audit52-work/d33/`):

- Containment kanonis drive-a44 deV2: **44 PASS / 0 FAIL**
  (`containment-dev2.log`), termasuk detached/leader-child/nested
  rc125/124 fence kotor, writer berikutnya ditolak 126, clear-verify
  isolasi+rekonsiliasi, ack-recovery host-wrapper-mati, watchdog
  nyata ack `verified_quiescence=1`, fence akhir absen, tanpa sisa
  job container.
- Containment kanonis drive-a44 warganet: **44 PASS / 0 FAIL**
  (`containment-wg.log`), cakupan sama; watchdog nyata ack bersih
  (listener stub WA absen = fail-closed, tanpa kirim).
- Tick cron nyata pasca-patch deV2: alert gen4971 06:20:54–06:20:58
  WIB ACK-OK; effect gen4972 ACK-OK. Tick warganet berjalan normal
  selama jendela (gen4425 deploy, containment s.d. gen4442).

Alert: enqueue deV2 tetap NO-OP terbukti kode live
(`qris_ambiguous_alert` kosong, `qris_match.php:998-1000`); tidak
diaktifkan/diubah. Catatan jujur: `alert_enabled=1` di config DB kedua
staging dan enqueue warganet (`paylist_ambiguous_alert`) bukan NO-OP —
ia mengantre ke outbox bila enabled, flush fail-closed ke
gateway/stub (alert outbox deV2 42 pending 0, warganet 38 pending
implisit 0). Itu keadaan pra-ada, tidak diubah pekerja ini; bila
keputusan "alert nonaktif" dimaksudkan juga untuk enqueue warganet,
owner/koordinator perlu memutuskan penonaktifan config-nya secara
eksplisit (residual §5).

## 3) Evidence hold Android — status, opsi, keputusan owner

Status terkini (source lokal `app/`, bukti `evidence-hold-zte-push.md`,
`audit29-legacy-hold.md`):

- Immutable evidence hold D13 terpasang dan teruji: unit 38/38,
  uji ZTE PASS 10 Des (1 item karantina legacy nominal 101618
  dipromosikan `evidence_hold=true` pada flush pertama, attempts tetap
  100, sidik item sama, restart + flush kedua tanpa replay), push
  branch `fix/mvp-p1-legacy` mendarat 11 Des (head `99e29811…`).
  Tidak ada API/jalur pencabutan hold; `processItem` memeriksa hold
  paling awal; antrean hold-saja tidak reschedule dan tidak memblokir
  item eligible lain.
- UI: tab Karantina ada (`MainActivity.kt:577`, filter riwayat
  `HistoryActivity.kt:260` status belum/antre), tetapi labelnya belum
  membedakan evidence hold dari karantina transien; tidak ada UI
  menandai/melepas hold. Item hold ZTE tidak disentuh pekerja ini
  (tanpa replay/hapus/rebind); status perangkat terkini tidak
  diverifikasi ulang dalam D33 ini (NOT RUN).

Opsi recovery/UI (usulan, belum dibangun, butuh keputusan owner):

1. **Label saja (paling aman):** tab Karantina menampilkan penanda
   "evidence hold — tertahan permanen, rekonsiliasi manual" +
   nominal/waktu/attempts, tanpa tombol lepas/hapus. Nol risiko
   replay.
2. **Ekspor bukti:** tombol salin/ekspor JSON item hold untuk
   rekonsiliasi manual operator, tetap tanpa unhold.
3. **Unhold terkendali:** hanya bila owner memutuskan kebijakan
   pelepasan berbukti per item (alasan tertulis, konfirmasi ganda,
   audit log, sesudah rekonsiliasi server membuktikan belum/tidak
   akan settlement). Ini mengubah invariant immutable D13, jadi wajib
   keputusan owner + re-audit, bukan perbaikan diam-diam.

Keputusan yang masih dibutuhkan owner: (a) nasib item hold yang ada
(rekonsiliasi manual lalu apa — tetap tertahan selamanya, atau jalur
pelepasan berbukti opsi 3); (b) mismatch transien pra-upgrade yang
ikut tertahan permanen (konsekuensi fail-closed audit29) diterima atau
perlu jalur pemulihan; (c) UI opsi 1/2 dibangun sebelum pilot atau
post-MVP. Sampai diputuskan: hold tetap immutable, tanpa replay/hapus.

## 4) D17 response-loss — BLOCKED / NOT RUN

Android post-outbox response-loss diblokir kebijakan keselamatan
10 Des dan owner DEFERRED 11 Des. Sesuai D33, tidak ada
workaround/rephrase: **BLOCKED/NOT RUN** dalam audit52. Bukti lama
E2E-909/912 (response-loss terkontrol warganet, 8–9 Des) tetap bukti
historis, bukan pengganti D17. Fixture dipertahankan.

## 5) Integritas state + residual

- Log 918/919/920 kedua billing awal = akhir: `logged` 3/3,
  `applied_at` NULL, hash
  `c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`,
  tanpa replay/hapus/rebind (probe read-only sebelum deploy dan
  sesudah containment kedua host). Klaim nonfixture warganet
  `[61,"115932722886"]`, spent deV2 73, effect 0, prov 0 — identik.
- Release blocker tersisa (bukan D33 pekerja ini): final freeze satu
  kandidat + regresi finansial konsolidasi sesudah perbaikan ini
  (manifest audit51 kini basi untuk 2 berkas supervisor), re-audit,
  GO/NO-GO owner. Merge/pilot/capture/produksi tetap tidak
  diotorisasi.
- Accepted residual: reproduksi deterministik race pgid NOT RUN
  (akar dari log+kode); grace 3 dtk menunda vonis fail-closed maks
  3 dtk pada bukti yang benar-benar hilang (fence tetap dipegang).
- Keputusan owner terbuka: evidence hold §3 (a–c); klarifikasi alert
  enqueue warganet vs "alert nonaktif" §2; D17 tetap DEFERRED.
- Post-MVP backlog: label/ekspor UI evidence hold bila owner memilih
  opsi 1/2; unhold berbukti hanya dengan kebijakan + re-audit.

Status tetap **PARTIAL / RELEASE HOLD**. B14/CAPTURE HOLD.
