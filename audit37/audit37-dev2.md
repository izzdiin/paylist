# Audit37 — deV2 STAGING (rekomendasi ChatGPT PR #8 7641861227)

Tanggal: 12 Des 2026. Cakupan: billing deV2 staging saja (container `deV2`
di stbjkt `:4600`, DB staging terisolasi). Tanpa produksi, merge, pilot,
capture, push, atau posting PR. Status Paylist tetap
**PARTIAL / RELEASE HOLD**; re-audit, GO/NO-GO, dan D19 tetap di tangan
owner.

Hasil akhir drive final:

| Drive | Hasil |
|---|---|
| P0 klaim spent durable (`a37-dev2/drive-p0.log`) | **80 PASS, 0 FAIL** |
| P1 eksekusi terbatas + stub eksternal + backlog (`a37-dev2/drive-p1.log`) | **64 PASS, 0 FAIL** |
| Regresi D20 (`a37-dev2/regress-d20.log`) | **170 PASS, 0 FAIL** |
| Regresi Audit35-cross x4c (`a37-dev2/regress-x4c.log`) | **108 PASS, 0 FAIL** |
| Regresi Audit34-MT (`a37-dev2/regress-a34.log`) | **100 PASS, 0 FAIL** |
| P2 scan sidik (`a37-dev2/p2-scan.log`) | selesai, angka di bawah |

Log run gagal dipertahankan: `drive-p0-run1.log` (76 PASS, run pertama),
`drive-p1-run1.log` s.d. `drive-p1-run4.log`, `regress-x4c-run1.log`,
`regress-a34-run1.log` s.d. `regress-a34-run3.log`, `p2-scan-run1.log`.

## P0 — klaim spent durable atomik

### Masalah

Lookup sidik ter-apply (`qris_durable_spent_source` + matcher guard D20)
bukan klaim atomik: dua log berbeda bisa sama-sama lolos sebelum commit,
dan klaim hidup di baris log yang bisa diubah, dihapus, atau kena retensi.

### Desain yang dipasang

- Tabel baru `qris_spent_claims` **tanpa FK ke log**: PK
  `(account, claim_key)`, kolom amount, log_id, proforma_id,
  fingerprint_hash, receipt_ref, claim_kind
  (`amount`/`operator-release`/`backfill`), evidence_key_hash,
  created_at; indeks `(account, amount)` dan `(log_id)`. Hanya hash
  sidik, nominal, id, ref provider, dan hash kunci bukti yang disimpan;
  judul/teks mentah, nomor HP, dan payload tidak disimpan.
- Klaim dasar `claim_key = sha256("a37-amt\0{account}\0{amount}")`.
  Nominal memuat kode unik; judul/teks generik dan bisa berubah
  (mutasi, ref muncul/hilang, lintas aplikasi GoPay/ShopeePay atas
  pembayaran QRIS yang sama). Tanpa ref otoritatif, identitas tidak
  cukup membedakan replay dari pembayaran asli kedua bernominal sama,
  jadi yang kedua **dikarantina** (logged + suspected + catatan),
  bukan dilunasi dan bukan dibuang diam-diam.
- Namespace account = pool settlement (`qris_spent_account()`, konstanta
  `QRIS_SPENT_ACCOUNT` bila terdefinisi, selain itu `'qris-pool'`),
  bukan aplikasi provider. Memisah per provider membuka replay lintas
  aplikasi. Uji namespace antar-akun dilakukan unit-level pada fungsi
  klaim (account A vs B).
- Insert atomik **di dalam transaksi apply** (`qris_claim_spent`),
  sesudah klaim receipt_ref. Pemilik lain tanpa pelepasan operator =
  karantina di apply: `match_status='logged'`, matched_* NULL, catatan
  menyebut klaim spent + log pemilik, `spent_of_log_id` tidak ditulis,
  return `quarantined=true, spent_owner`. Rollback transaksi ikut
  melepas klaim.
- Matcher guard baru sesudah guard D20, sebelum find_candidates:
  lookup klaim; pemilik lain → tahan suspected `via='spent-claim'`;
  tabel tidak tersedia → fail-closed `via='spent-claim-unavailable'`.
  Urutan guard lama dipertahankan (receipt_ref spent → watch → spent
  72 jam → notif-time → d20-durable → spent-claim) agar via regresi
  D20/x4c tidak berubah.
- Pemulihan pembayaran asli: operator force-match (suspected, termasuk
  >72 jam) atau resolve tertaut (spent <72 jam) dengan bukti
  independen unik. Keduanya meneruskan kunci bukti ke
  `qris_apply_payment($db, $logId, $spentReleaseEvidenceKey)`. Apply
  memverifikasi ikatan bukti ada di `qris_evidence_bindings` untuk
  log+proforma itu, lalu menanam klaim pelepasan
  `sha256("a37-amt-release\0{account}\0{amount}\0{sha256(evidenceKey)}")`.
  Replay tanpa bukti baru tetap tertahan klaim dasar; bukti yang sama
  tidak bisa dipakai log ketiga. Force-match menambah jejak
  `lepas-tahan-spent-claim` bila relevan.
- Backfill: satu klaim dasar per nominal dari log ter-apply, pemilik =
  log ter-apply paling awal, `claim_kind='backfill'`. Hasil nyata:
  **70 log ter-apply → 54 klaim baru, 16 dilewati duplikat nominal**
  (bukti historis pembayaran asli bernominal sama memang terjadi).
- Fail-closed bila fungsi klaim hilang di apply (auto-load
  qris_match.php, lalu karantina + tolak).

### Uji nyata P0 (80 PASS)

- `p0-mutate` 12: judul/teks berubah total, teks +"(kirim ulang)",
  pkg/judul/teks kosong, pkg DANA — semua tertahan `via=spent-claim`,
  apply ditolak, invoice baru UNPAID, pemasukan tetap 1.
- `p0-ref` 9: (a) pemenang ShopeePay ber-ref, replay ref hilang
  tertahan spent-claim; (b) replay ref sama nominal beda tertahan
  spent `via=receipt_ref`; (c) pemenang GoPay tanpa ref, replay ref
  muncul tertahan spent-claim, pemulihan force-match berbukti ref itu
  sendiri lunas + klaim pelepasan + jejak `lepas-tahan-spent-claim`,
  replay ketiga tetap tertahan.
- `p0-deleted` 8: log pemenang dihapus (retensi), klaim tetap ada,
  replay tertahan spent-claim (bukan d20); log dibalik
  (applied_at NULL + proforma UNPAID), replay tertahan, pemulihan
  operator lunas.
- `p0-namespace` 5: klaim account A dan B nominal sama sama-sama
  berhasil, klaim kedua A ditolak pemilik pertama, claim_key berbeda,
  rollback melepas.
- `p0-genuine-inside` 11: pembayaran asli kedua <72 jam sidik identik
  tertahan spent, bukti baris + catatan terjaga, resolve tanpa bukti
  ditolak, resolve berbukti lunas invoice kedua, 2 pemasukan, klaim
  dasar + pelepasan, log ketiga tertahan dan bukti sama ditolak,
  invoice ketiga UNPAID. Ini menutup klasifikasi run pertama D20 yang
  menandai pembayaran asli kedua <72 jam sebagai spent tanpa jalan
  pulih.
- `p0-genuine-outside` 6: >72 jam tertahan `via=d20-durable`,
  force-match tanpa bukti ditolak, berbukti lunas, jejak lepas-tahan,
  klaim dasar + pelepasan.
- `p0-rollback` 4: pemasukan idtrx ganda ditanam → apply gagal, klaim
  ikut rollback 0 baris, retry berhasil + klaim tertanam.
- `p0-race` 3+8: dua log matched dedupe berbeda, dua invoice nominal
  sama, apply bersamaan barrier epoch — tepat satu
  PAID/pemasukan/klaim, log kalah dikarantina logged + bukan spent +
  catatan menyebut klaim + log pemilik, replay ketiga judul berubah
  tertahan spent-claim.
- `p0-matchrace` 4: dua log logged, dua invoice → keduanya ambiguous
  2 kandidat, 0 settlement, terlihat operator.
- `p0-matchrace1` 4: dua log logged, satu invoice, match+apply
  barrier — tepat satu applied/PAID/pemasukan/klaim, log kalah
  matched + catatan binding basi.
- Cleanup 6 + state akhir: fixture 0, P998 PAID/330/10/2027-11-06
  utuh, outbox/prov 0, log 918/919/920 logged 3, klaim total 54
  backfill 54.

## P1 — eksekusi terbatas terawasi di dalam container

### Masalah

Cron lama memakai host `timeout 55 docker exec` — itu membunuh client
docker di host, tidak membuktikan PHP di container berhenti. Alert
worker deV2 ternyata enabled dan berjalan dari crontab root dengan lock
terpisah (`dev2-alert-worker.lock`), bypass singlewriter.

### Desain yang dipasang

- Supervisor baru `bayarQR/run_bounded.php` (CLI saja, web 403,
  allowlist worker `effect_worker.php|mikrotik_watchdog.php|alert_worker.php`,
  argumen worker dibatasi pola `--[a-z-]+(=\d+)?`, lapisan opsional
  `timeout -k N N` di dalam grup): spawn via `setsid -w` (grup proses
  sendiri, pgid = pid leader terverifikasi), deadline → TERM grup
  (15), grace sambil grup hidup, KILL grup (9), verifikasi grup kosong
  via `posix_kill(-pgid, 0)`, exit 124 bila deadline + grup kosong,
  125 bila grup masih hidup, selain itu kode worker. Ekstensi pcntl
  tidak ada di container, jadi sinyal memakai angka 15/9.
- Deadline lunak: `qris_effect_flush($db, $limit, $deadlineTs)` berhenti
  mengklaim baris baru melewati deadline (`stats.deadline_hit`); email
  SMTP deadline mengikuti sisa (maks 15 dtk, min 3);
  `effect_worker.php --deadline-seconds=N` default 40 (clamp 1–50);
  `qris_alert_flush` sama, alert_worker deadline 40.
- Wrapper cron host `/usr/local/bin/paylist-dev2-cron.sh
  worker|watchdog|alert`: satu lock singlewriter untuk ketiganya;
  worker `flock -n`, watchdog `flock -w 25` (anti-starvation di
  belakang worker panjang), alert `flock -w 10`; intent deploy
  `/var/lock/paylist-staging-deploy-intent` umur <180 dtk → tick
  dilewati (dicek sebelum + sesudah lock), intent basi diabaikan.
  Batas berlapis worker/alert: flush lunak 40 → supervisor TERM
  45/grace 5 → GNU timeout worker 50/-k5 → host timeout 58 atas
  docker exec (flock dipegang sampai supervisor keluar); watchdog:
  supervisor 25/5, GNU 30/-k5, host 38.
- Cron baru: worker `*/1` wrapper, watchdog `*/1 sleep 30;` wrapper,
  alert crontab root `*/5 sleep 45;` wrapper (stagger :01/:31/:46).
  Alert tidak lagi memakai lock terpisah; berkas lock lama tidak
  dihapus.
- Deploy kanonis A37 (`a37-dev2/deploy-a37-dev2.sh`): pasang intent +
  trap hapus, cek tidak ada worker/supervisor yatim di container
  (tunggu maks 70 dtk), DDL di bawah flock, deploy berkas via
  `audit35-singlewriter.sh --wait 120`, install-new run_bounded,
  backfill di bawah flock, migrasi cron di bawah flock, smoke.
  Intent mencegah tick cron menyalip deploy yang menunggu flock
  non-FIFO; batas tunggu deploy 120 dtk menutup satu tick worker
  (≤58) + antrean blocking watchdog/alert yang sudah terlanjur
  menunggu. Bila holder melewati batas, deploy ditolak LOCK-BUSY
  tanpa tulis dan operator mengulang; intent terhapus saat deploy
  keluar sehingga cron jalan lagi.
- Tanpa klaim deadlock-free global: satu flock host untuk writer
  terjadwal/deploy/harness; GET_LOCK DB + claim token adalah fencing
  lapis DB; lock lama historis tidak dipakai lagi oleh cron.

### Inventaris writer/konsumen

Writer terjadwal deV2 sesudah A37, semua lewat wrapper + lock yang sama
(inode 4, dev 31, terverifikasi di drive P1-1 dan state akhir):

- cron worker `*/1` → `paylist-dev2-cron.sh worker`
- cron watchdog `*/1 sleep 30` → `paylist-dev2-cron.sh watchdog`
- crontab root alert `*/5 sleep 45` → `paylist-dev2-cron.sh alert`
  (sebelumnya `flock -n /var/lock/dev2-alert-worker.lock`, bypass;
  alert config tetap enabled, antrean lama tidak disentuh:
  sent 6, failed 12, cancelled 24, pending 0)
- deploy `audit35-singlewriter.sh --wait 120` + intent
- harness drive (flock singlewriter dipegang drive)
- requeue manual `mikrotik_requeue.php` (di bawah lock operator)
- notify/rematch web (tulis DB, fencing claim token + GET_LOCK)

Tidak ada cron di host yang merujuk lock lama
`dev2-effect-worker.lock`/`dev2-a34-watchdog.lock` (grep cron.d +
spool root bersih; kedua berkas lock lama sudah tidak ada di disk
sesudah reboot tmpfs, `dev2-alert-worker.lock` inode 6 masih ada dan
tidak dihapus). Di workspace ada 25 skrip harness/deploy historis yang
masih merujuk lock lama; itu artefak sejarah, bukan terpasang di host.
Rerun tanpa migrasi ke singlewriter akan bypass — salinan regresi A37
di `a37-dev2/regress-*/` sudah dimigrasi, artefak asli tidak diubah.

### Uji nyata P1 (64 PASS)

- Supervisor stub: PHP + child sh/sleep deadline 3/grace 2 → grup
  kosong, marker tidak tertulis, rc=124; stub shell mengabaikan TERM
  → KILL grup sesudah grace, grup kosong; host `timeout 2 docker exec`
  membunuh client, supervisor tetap hidup di container dan menegakkan
  deadline, grup kosong; supervisor dibunuh SIGKILL, lapisan GNU
  timeout di dalam grup tetap membatasi worker, marker tidak tertulis.
- Stub efek eksternal SUKSES: MT fake (profile set + read-back, prov
  active), WA fake gateway 127.0.0.1:18099 (message_id, 1 kiriman),
  email stub (1 kiriman) — outbox MT/WA/email semua sent. Salinan fake
  effect_outbox hanya menukar URL WA + path wa_config/send_email/
  email_template (anchor terverifikasi tepat satu oleh
  `a37-makefake.php`); tidak ada kiriman sungguhan.
- Respons tidak pasti: MT drop-after-set (set mendarat, koneksi putus
  tanpa `!done`) → requeue attempts=1, prov pending; WA gateway
  mencatat lalu menahan respons 12 dtk melewati curl timeout 10 →
  requeue; email stub mencatat lalu return false → requeue. Retry:
  semua sent, prov active, tepat 1 set profil di fake MT, WA gateway
  2 hit 1 kiriman dengan dedupe_key sama, email stub tercatat 2
  kiriman (duplikat at-least-once, residual di bawah).
- Worker lama nyata: backlog MT fake delay-print 15 di bawah
  `run_bounded.php --deadline=3` versi final → TERM, KILL sesudah
  grace, rc=124 durasi 5 dtk, tidak ada PHP worker/supervisor tersisa,
  tidak ada tulis router sesudahnya (set count tetap), baris MT
  tertinggal `sending`. Klaim dituakan >120 dtk → watchdog reap
  kembali pending; prov dibuat failed → `mikrotik_requeue.php`
  mengembalikan pending attempts=0; flush fake sukses → MT sent,
  prov active.
- Intent deploy: tick worker dan watchdog dilewati selama intent
  aktif; deploy `flock -w 20` menunggu holder 12 dtk lalu memperoleh
  lock; `flock -w 3` saat sibuk gagal LOCK-BUSY sesudah batas tanpa
  tulis.
- Backlog berkelanjutan >300 dtk (cron nyata, bukan simulasi): 12
  baris MT pending, fake delay-print 3, observasi 330 dtk. Worker
  tick tiap menit memproses tepat 1 baris (cap router), sent naik
  0→6, pending 12→6, prov_active 6; watchdog jalan tiap menit di
  :31 tanpa kelaparan; tick terlewat teramati di log
  (`worker dilewati: lock sibuk` saat drive memegang lock, dan
  `watchdog dilewati: intent deploy aktif` saat intent dipasang).
  Progres terbatas per tick, stagger 30 dtk tidak starvation.

Run gagal P1 yang dipertahankan: run1/run2 fake MT/WA tidak pernah
naik karena `pkill -f` di dalam `sh -c` membunuh shell-nya sendiri
(pola cocok dengan cmdline sendiri) — diperbaiki dengan skrip
`a37-start-fakes.sh`/`a37-stop-fakes.sh` di berkas terpisah; run3
satu FAIL hitung set profil (json_encode meng-escape `/` jadi
`\/ppp\/secret\/set`); run4 backlog sent=0 karena fake MT mati di
tengah drive — drive final me-restart fake sebelum fase backlog dan
memverifikasi port. Semua run gagal dibersihkan fixture-nya.

## P2 — pertumbuhan scan sidik + privasi/retensi

Pengukuran `a37-p2-scan.php` (tabel nyata read-only + tabel TEMPORARY
sintetis session-only, di-drop sesudahnya):

- Tabel nyata `qris_notif_log` 1765 baris. EXPLAIN query sidik:
  `type=ref`, key `idx_amount`, rows=1, `Using where; Using filesort`.
  EXPLAIN klaim: `type=const`, key PRIMARY, rows=1.
- Timing 200 iterasi tabel nyata: `qris_durable_spent_source`
  3,887 ms/call, `qris_spent_source` (72 jam) 4,039 ms/call,
  `qris_spent_claim_lookup` 3,683 ms/call. Pada volume sekarang
  ketiganya setara; biaya dominan round-trip, bukan scan.
- Sintetis 100.000 baris, 500 baris senominal target: EXPLAIN
  `type=ref`, key `idx_amount`, rows=500, `Using where; Using
  filesort`; scan senominal 10,013 ms/call (200 iterasi). Pertumbuhan
  scan sidik sebanding jumlah baris **senominal** (idx_amount
  membantu; raw_title/raw_text tanpa indeks jadi filter sidik berjalan
  atas baris senominal), bukan total tabel. Lookup klaim PK tetap
  const 1 baris berapa pun volume log.
- Privasi/retensi klaim: hanya hash sidik + nominal + id + ref
  provider + hash kunci bukti; tanpa judul/teks mentah, HP, payload.
  Retensi permanen selama pool aktif; purge/retensi log tidak
  menghapus klaim (itulah gunanya). Purge klaim hanya aman bila pool
  nominal ditutup permanen; menghapus klaim membuka replay nominal
  itu.

## Berkas dan SHA

Deploy 12 Des 2026 ~11:10 WIB (`a37-dev2/deploy.log`, exit 0): intent →
container bersih worker → DDL → deploy 5 berkas (backup `.bak` di luar
webroot `/usr/local/app/deV2/backup-audit37-20261212/`, 8 berkas:
5 PHP `*.bak-20261211-audit37`, 2 cron.d + root-crontab
`*.bak-20261212-audit37`) → install-new run_bounded → backfill 54
klaim → wrapper + cron termigrasi → smoke bayar.php 200, notify
POST {} 401, run_bounded via web 403. `php -l` bersih semua berkas
patched + migrasi di container.

| Berkas | SHA sebelum | SHA sesudah (live terverifikasi) |
|---|---|---|
| `bayarQR/qris_match.php` | `2edbf78f…` | `9bb82b38aed3fee2c7cf1fb5789ad0375ed6a3e57d7313eedb54a5cc81b17b7a` |
| `bayarQR/qris_apply.php` | `372969e0…` | `97c3a764792d6e277c1a985e59da1d43b3d0af2f9fc4eb590a3ce5c9dd1fe105` |
| `bayarQR/effect_outbox.php` | `a9ac3741…` | `3f79324d621a64fc30f54c0c41f5ec5bb706911f39d0085468c51947516efab3` |
| `bayarQR/effect_worker.php` | `670190a1…` | `af62d95b011bb7c6b8781bda52c0f769d0db12232ce11920fc3028fae02a0655` |
| `bayarQR/alert_worker.php` | `5736bfb0…` | `6dbdc656500bb583644162e123eaa001ee00d7382cd86a6afbce65eac4eb6a35` |
| `bayarQR/run_bounded.php` | baru | `21cdb12a76d567531212e662138b42deaa87667828a8a74af88c76f1e6f42cd1` |
| `bayarQR/mikrotik_watchdog.php` | `c2f94f01…` | tidak berubah |
| `bayarQR/mikrotik_requeue.php` | `849d0bfa…` | tidak berubah |
| `bayarQR/notify.php` | `f6cfd34e…` | tidak berubah |
| `/usr/local/bin/paylist-dev2-cron.sh` | baru | wrapper singlewriter + intent |

Cron sebelum: worker/watchdog `flock -n` singlewriter + host
`timeout 55 docker exec`, watchdog `sleep 30`; alert crontab root
`*/5 flock -n /var/lock/dev2-alert-worker.lock docker exec`.
Cron sesudah: ketiganya lewat wrapper (di atas), alert `sleep 45`.

## Regresi

Salinan harness/drive regresi di `a37-dev2/regress-d20/`,
`regress-x4c/`, `regress-a34/` (artefak asli tidak diubah): cleanup
ditambah hapus `qris_spent_claims` fixture, SHA harapan diperbarui ke
A37, lock lama diganti singlewriter saja.

- D20: **170 PASS, 0 FAIL**, termasuk restart-check dan cleanup;
  state akhir P998 utuh, outbox/prov 0, log 918/919/920 logged 3.
- Audit35-cross x4c: run1 104 PASS 4 FAIL pada `x4c-legit` —
  ekspektasi lama (pembayaran sah langsung matched) sudah berubah
  sejak D20/A37: kini tertahan dugaan `d20-durable` lalu dilepas
  operator berbukti. Ekspektasi salinan diperbarui ke perilaku itu;
  run final **108 PASS, 0 FAIL**.
- Audit34-MT: run1 gagal karena nominal fixture lama (100950 dst.)
  bertabrakan klaim backfill dan dikarantina — bukti klaim bekerja,
  bukan regresi MT. Nominal salinan digeser ke rentang 300000-an;
  run2 gagal baseline override (harness A34 asli usang sejak logika
  baseline A35) sehingga dipakai harness `a35/regress` yang sudah
  diadaptasi; run3 gagal karena klaim fixture run sebelumnya bocor
  (cleanup lama tidak menghapus klaim) — cleanup salinan ditambah
  hapus klaim fixture. Run final **100 PASS, 0 FAIL**. Enam klaim
  fixture bocor dari run gagal (log 3595–3600) dihapus manual di
  bawah flock; total klaim kembali 54 backfill.
- D21: bentuk cron baru + inode lock + intent diverifikasi di drive
  P1-1/P1-5 dan state akhir; tidak ada klaim deadlock-free global.

## Keadaan akhir terverifikasi

- deV2 staging live kode A37 + tabel klaim 54 backfill + cron wrapper;
  smoke bayar 200, notify 401, run_bounded web 403.
- Fixture A37/regresi bersih 0, outbox/prov 0, P998
  PAID/330/10/2027-11-06 utuh, log 918/919/920 logged 3, alert
  pending 0 (antrean lama tidak disentuh).
- Lock singlewriter inode 4 tetap; berkas lock lama tidak dihapus.
- Berkas sementara host/container (`/tmp/a37*`, fake, harness)
  dibersihkan. Backup `.bak` di luar webroot
  `/usr/local/app/deV2/backup-audit37-20261212/` (8 berkas).
- Tidak ada perubahan produksi, merge, pilot, capture, push, posting
  PR, atau kiriman WA/email sungguhan.

## NOT RUN / residual

- Produksi, merge, pilot, capture: **NOT RUN** (di luar cakupan).
  Response-loss Android: BLOCKED kebijakan, tidak dijalankan.
  Re-audit + GO/NO-GO + D19 rotasi produksi: keputusan owner.
- Settlement manual finance/in.php tanpa log tidak menanam klaim
  spent; nominal sama yang sah berikutnya tetap dikarantina sampai
  operator melepas berbukti (harga fail-closed, konsisten D20).
- Email respons tak pasti bisa duplikat (at-least-once): stub mencatat
  2 kiriman sesudah retry. WA aman hanya bila gateway menghormati
  dedupe_key/idempotency seperti fake; MT set ulang idempoten.
- Alert worker tetap enabled di staging (keputusan lama owner),
  kini di bawah singlewriter; aktivasi alert produksi tetap
  keputusan terpisah.
- Harness historis ber-lock lama (25 skrip workspace) tidak dimigrasi;
  rerun tanpa migrasi akan bypass singlewriter.

## Berkas bukti (`a37-dev2/`)

Harness/drive: `a37-harness-dev2.php`, `a37-runner-dev2.php`,
`drive-a37-p0-dev2.sh`, `drive-a37-p1-dev2.sh`, `a37-fake-mt.php`,
`a37-fake-wa-router.php`, `a37-send-email-stub.php`,
`a37-makefake.php`, `a37-flush-fake.php`, `a37-start-fakes.sh`,
`a37-stop-fakes.sh`, `stub-long.php`, `stub-ignore-term.sh`,
`run_bounded_proto.php`, `a37-p2-scan.php`, `probe-schema.php`,
`probe-patterns.php`. Patch/deploy: `patch-a37.py`,
`migrate-spent-claims.php`, `paylist-dev2-cron.sh`,
`migrate-cron-a37.sh`, `deploy-a37-dev2.sh`,
`audit35-singlewriter.sh`, `spec-a37-dev2.txt`,
`spec-a37-runbounded.txt`, `live/`, `patched/`, `regress-d20/`,
`regress-x4c/`, `regress-a34/`. Log: `deploy.log`, `drive-p0.log`,
`drive-p0-run1.log`, `drive-p1.log`, `drive-p1-run1.log` s.d.
`drive-p1-run4.log`, `p2-scan.log`, `p2-scan-run1.log`,
`regress-d20.log`, `regress-x4c.log`, `regress-x4c-run1.log`,
`regress-a34.log`, `regress-a34-run1.log` s.d. `regress-a34-run3.log`,
`schema-probe.log`.
