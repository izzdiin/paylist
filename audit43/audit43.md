# Audit43 — Sisa NOT RUN audit42 warganet sesudah tunnel laptopgrt2 pulih (staging saja)

**Tanggal:** 13 Des 2026 03:31–03:47 WIB. **Referensi:** bundle
audit42 PR #8 `7653389758` / PR #7 `7653400789` (PARTIAL /
RELEASE HOLD, head `cdf3e5f6`), bukti `audit42.md`. Owner
menyatakan laptopgrt2 nyala lagi 13 Des 03:30 WIB; SSH via
cloudflared terverifikasi hidup 03:31 WIB. **Lingkup:** STAGING
warganet saja (container `warganet-staging` laptopgrt2 :3110).
Tanpa produksi, merge, pilot, capture, replay antrean lama,
kirim WA/email live. Status tetap **PARTIAL / RELEASE HOLD**;
berkas ini bukan GO. D17/response-loss Android NOT RUN/BLOCKED,
D19 owner-handled.

Source persis live teredaksi, harness, drive, dan log (termasuk
run gagal) diterbitkan di branch `fix/mvp-p1-legacy` direktori
`audit43/` (bukan main); manifest SHA di `audit43/MANIFEST.tsv`.

State awal dan akhir identik: log 918/919/920 `logged` 3/3 hash
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`,
klaim nonfixture `[61,"115932722886"]`, outbox/prov 0, fixture 0,
fence host+container absen.

## Hasil

| Item sisa audit42 | Hasil |
|---|---|
| Tunnel/SSH laptopgrt2 | **PASS** hidup 03:31 WIB, container Up |
| Browser warganet staging | **PASS** render 10/0 + Playwright 9/0, pageerror 0 |
| Controlled restart + clear-verify fence | **PASS** recreate ID baru, clear restart old/new persis, watchdog ack |
| Regresi konsolidasi warganet | **PASS** D20 179/0, cross 97/0, x4c 132/0, Audit34-MT 82/0, audit39-p0 16/0, audit41 62/0, audit42 43/0 |
| Verifikasi fence akhir warganet | **PASS** fence absen, watchdog generation 806 ack |
| Race snapshot descendant stub D21 | **DIPERBAIKI** repro 5/6 FAIL → 6/6 PASS, drive stub **57 PASS, 0 FAIL** (sebelumnya 49/8) |

## 1) Browser warganet staging

Harness audit42-b disesuaikan (`ui-sim-wg.php` + `.mjs`):
fixture A43UI + user fixture `finance` di DB staging, sesi CLI
(pola audit42-b, bukan akun admin nyata), render
`history_proforma.php` di bawah singlewriter+intent, lalu
Playwright Chromium lokal file://. Run pertama gagal 4/6
(kolom proforma kurang + session sesudah output + assert
edit-btn tertukar selektor script) dipertahankan di log;
sesudah harness diperbaiki: render **10 PASS, 0 FAIL** (form
Bayar manual kanonis `manual_in.php`, payment_id immutable,
operation_key 32 hex, csrf, tabel riwayat, tetangga Lihat +
dropdown + cancel-btn, finance tanpa tombol Edit) dan
Playwright **9 PASS, 0 FAIL** (hover dropdown menampilkan
Bayar manual + Lihat, handler cancel-btn blok script yang sama
jalan, **pageerror 0**). Request gagal hanya CDN
`cdn.jsdelivr.net`/`cdnjs.cloudflare.com` — artefak file://
tanpa jaringan, bukan error JS. Fixture dibersihkan.
Karantina warganet tidak punya halaman UI (endpoint API
`paylist_rematch.php` saja); jalur karantina terverifikasi
harness audit42 43/0 di regresi di bawah.

## 2) Race snapshot descendant stub D21 — akar + perbaikan

Reproduksi sebelum patch: stub leader-child 6 run, **5 FAIL**
supervisor rc0 `observed_pids=1`, child `sh`+`sleep 30`
tersisa; 1 PASS. Akar terbukti dari log: `leader_pgid` tercatat
grup supervisor (mis. leader_pid=19275, leader_pgid=19269)
karena snapshot pertama mendahului `setsid()` — leader masih di
pgid/sid supervisor — sedangkan orphan descendant ber
pgid=sid=pid leader, sehingga tidak pernah cocok himpunan
teramati dan quiescence dinyatakan bersih palsu. Sid supervisor
juga ikut tercatat di himpunan sids.

Perbaikan `paylist/worker_supervisor.php` (SHA live
`3a9ad892…` → `23c1555d107c3d9686c68afdc88313b82039d0d71934f260f42f81ac1b7caf94`):

- pgid/sid leader hanya dicatat sesudah setsid benar-benar
  jalan (`sid == pid leader`); selama belum, tetap null dan
  fallback sesudah leader exit mengisinya dengan pid leader
  lalu snapshot ulang menemukan orphan via sid.
- Sid supervisor sendiri tidak dicatat sebagai sid job.
- Poll loop utama 50 ms → 10 ms.

Deploy jalur kanonis singlewriter+fence+ack generation 780,
backup `.bak` di luar webroot
`/usr/local/app/app-warganet-staging/backup-audit43-20261213/`,
`php -l` www-data bersih, smoke 302, fence bersih. Sesudah
patch repro leader-child **6/6** rc125 `observed_pids=3` tanpa
survivor/marker, dan drive stub D21 penuh **57 PASS, 0 FAIL**
(leader-child, nested rc124 pgid>1, proc hilang fail-closed,
supervisor/host SIGKILL, deploy idempotent, backlog/watchdog,
intent contention, watchdog nyata generation 785 ack).

Residual jujur: descendant yang membuat sesi sendiri
(setsid) lalu leader exit sebelum snapshot mana pun tetap bisa
lolos jalur stub tanpa boundary job container; jalur cron
nyata memakai boundary job + cgroup. Poll 10 ms memperkecil,
bukan menghapus, jendela itu.

## 3) Controlled restart + clear-verify fence

Fence kotor sah dibuat lewat job stub leader-child abnormal
exit125 generation 789 (tanpa ack, fence host+container kotor
terikat ID lama `41d6fc89…`). Negatif clear-verify restart
dengan new-id/old-id salah ditolak 125, fence tetap kotor.
Container direcreate terkendali di bawah intent+singlewriter:
clone config persis (image `html-v2-php8:latest`, bind html,
port 3110, network staging-net, extra-hosts WA sink, DNS,
restart unless-stopped; env hanya default image), ID baru
`694a33fd…`, smoke 302, fence container baru absen, fence host
tetap kotor. Rekonsiliasi efek tak pasti: stub sintetis
terkandung, marker tidak tertulis, outbox/prov 0, 918/919/920
logged hash tak berubah, klaim nonfixture tak berubah, tanpa
efek uang/WA/email/antrean. Clear-verify mode restart
`--expect-old-container-id`/`--expect-new-container-id` persis
+ rekonsiliasi tertulis: **FENCE-CLEARED generation 789**.
Watchdog nyata sesudahnya generation 790 ack
`verified_quiescence=1`. Container lama rollback (stopped,
rename) dihapus persis ID sesudah verifikasi akhir.
Run pertama clear gagal LOCK-BUSY (pemanggil menahan flock yang
diambil alat fence sendiri) dipertahankan di log; clear sah
dijalankan dengan flock dilepas, intent tetap terpasang.

Catatan: container staging kini hasil recreate audit43 (ID
baru di atas); definisi compose/runbook asal tidak diubah —
clone config terverifikasi smoke + state + watchdog, tetapi
owner perlu tahu ID/container berubah bila ada catatan lama.

## 4) Regresi konsolidasi warganet

Drive lama dijalankan apa adanya kecuali pin SHA match/apply
diperbarui ke live audit42 (`716ff717…`/`286b8d4a…`) dan
harness audit41 disesuaikan ke skema/semantik audit42 (di
bawah). Hasil aktual:

| Regresi | Hasil |
|---|---|
| D20 | **179 PASS, 0 FAIL** |
| Audit35-cross | **97 PASS, 0 FAIL** |
| x4c | **132 PASS, 0 FAIL** |
| Audit34-MT | **82 PASS, 0 FAIL** |
| audit39-p0 | **16 PASS, 0 FAIL** |
| audit41 | **62 PASS, 0 FAIL** (harness disesuaikan, lihat catatan) |
| audit42 | **43 PASS, 0 FAIL** |

Catatan audit41: run pertama harness lama **18 PASS, 8 FAIL**
+ fatal `Unknown column 'operation_key'` — harness audit41
mendahului transformasi operation-key hash audit42 (kolom
mentah di-drop), setup/cleanup fatal dan sisa fixture
outbox/prov tertinggal. Harness disesuaikan (lookup/cleanup
via `operation_key_hash`/aktor fixture, klaim karantina
per-event) → 55/7, sisa FAIL legacy adalah semantik lama yang
sengaja diganti audit42: klaim ambiguity global → karantina
per-event+ledger, berulang sah lunas otomatis → tetap
karantina sampai bukti independen baru, kode berubah ter-join
berharapan berbeda karantina → tidak false-hold. Assert
disesuaikan ke semantik audit42 tanpa melemahkan (termasuk
lepas bukti baru sesudah tertahan) → **62/0**, cleanup bersih
outbox/prov 0. Run gagal dipertahankan di log publish.

## 5) Verifikasi fence akhir

Fence host+container **absen**, intent absen, tidak ada proses
stub, smoke 302, SHA live supervisor `23c1555d…`, match
`716ff717…`, apply `286b8d4a…`, manual_in `0a9990b7…`,
history_proforma `c7881ba1…`. Tick watchdog nyata akhir
generation 806 ack `verified_quiescence=1`, fence bersih
sesudahnya. State akhir identik state awal (918/919/920,
klaim nonfixture, outbox/prov 0).

## NOT RUN / residual jujur

- Produksi/merge/pilot/capture/replay antrean lama, kirim
  WA/email live, D17/response-loss Android: **NOT RUN**, tidak
  diotorisasi. D19 owner-handled.
- Residual audit42 yang tidak disentuh tahap ini tetap terbuka:
  pin fonnte deV2 tidak durable, recurring sah butuh bukti
  independen per pembayaran (beban operator), ACL per-router
  warganet belum ada, deny-list snapshot manual TTL 24 jam,
  paket produksi kelak wajib migrasi karantina + transformasi
  operation hash + outbox v3 dalam quiesce yang sama.
- Descendant setsid + leader exit sangat cepat di jalur stub
  tanpa boundary job: jendela diperkecil, tidak dihapus
  (lihat bagian 2).

Mohon re-audit independen atas bundle ini. Tanpa GO/merge/
produksi/pilot/capture sampai owner memutuskan.
