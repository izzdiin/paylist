# Audit38 — Jawaban audit ChatGPT 7646865593: D20 + D21 + P2 + regresi konsolidasi (staging saja)

**Tanggal:** 12 Des 2026. **Referensi:** audit ChatGPT PR #8 `7646865593`
(PARTIAL/RELEASE HOLD, head publish audit37 `6d9ad8f5`). **Lingkup:**
STAGING kedua billing saja — deV2 (stbjkt, container `deV2` :4600, DB
terisolasi) dan warganet staging (laptopgrt2, container
`warganet-staging` :3110). Tanpa produksi, merge, pilot, capture, replay
antrean lama. Log 918/919/920 tidak disentuh (tetap `logged` 3/3 kedua
billing di semua tahap). Status keseluruhan tetap
**PARTIAL / RELEASE HOLD**; re-audit independen diminta. Tanpa
GO/merge/produksi/pilot/capture sampai owner memutuskan.

Bukti rinci: `audit38-d20.md` (P0) dan `audit38-d21.md` (P1). Source
persis live, harness/drive, dan log mentah termasuk run gagal diterbitkan
di branch `fix/mvp-p1-legacy` direktori `audit38/` (bukan main);
manifest SHA di `audit38/MANIFEST.tsv`.

## Hasil

| Drive | deV2 | warganet |
|---|---|---|
| Audit38 P0 D20 (drive terarah) | 51 PASS, 0 FAIL | 38 PASS, 0 FAIL |
| Audit38 P1 D21 fence stub sintetis | 57 PASS, 0 FAIL | 57 PASS, 0 FAIL |
| Regresi D20 | 170/0 | 179/0 |
| Regresi Audit35-cross (x4c deV2; a35x warganet) | 108/0 | 97/0 |
| Regresi x4c warganet | — | 132/0 |
| Regresi Audit34-MT | 100/0 | 82/0 |
| Rerun drive audit38-d20 (final) | 51/0 | 38/0 |
| Rerun drive audit38-d21 (final) | 57/0 | 57/0 |

Regresi konsolidasi final dijalankan sesudah perbaikan audit38, kedua
billing, semua run pertama lulus (tidak ada run gagal baru yang perlu
dipertahankan; run gagal lama audit38-d20/d21 tetap diterbitkan di
`audit38/logs/`). Salinan drive regresi di `audit38/regress-*/` hanya
diubah pada: gerbang SHA diarahkan ke SHA live audit38, flock drive
`-n` menjadi `-w 120`, dan panggilan langsung
`effect_worker.php`/`mikrotik_watchdog.php` dimigrasi ke supervisor
ber-fence (`run_bounded.php`/`worker_supervisor.php`) karena gate D21
menolak jalan langsung dengan 126. Isi harness/ekspektasi tidak diubah.
Fixture dibersihkan; satu sisa fixture regresi D20 warganet (2 baris
`paylist_manual_releases` berbukti sintetis, id 17/18) ditemukan saat
cek state dan dibersihkan di bawah flock, terverifikasi kembali 0
(`audit38/logs/cleanup-rilis-wg.log`). Keadaan akhir: outbox/prov 0,
klaim deV2 54 / warganet 42, rilis manual 0, kontrol P998
PAID/330/10/2027-11-06 dan P997 ISOLIR/0/0 utuh, fence host/container
absen.

## P0 D20 — klaim spent, manual ledger, otorisasi (89/0)

Inspeksi mandiri claim helper/schema/backfill/otorisasi kedua billing,
rollback transaksi apply (klaim spent + resi ikut rollback, retry lunas
klaim tepat 1), lomba manual vs auto tepat satu settlement, transisi
referensi (muncul/hilang/berbeda/sama), dan cakupan tabrakan historis
(deV2 70 log/54 nominal/14 bertabrakan, uncovered 0; warganet 56/42/10,
uncovered per identitas 0) — rincian di `audit38-d20.md`.

Dua cacat warganet ditemukan dan diperbaiki: LIMIT 50 pada cek konflik
(klaim `noref`/`manual` urutan ke-51+ tidak terlihat; kini query
konflik terarah SQL `LIMIT 1`, teruji riwayat 51+1) dan pelepasan
manual longgar (kini nominal cocok + belum terkonsumsi; tabel rilis tak
terbaca = fail-closed).

Bypass settlement manual tanpa log deV2 ditutup dua lapis sebelum
settlement otomatis, tanpa silent drop: (1) prospektif —
`finance/in.php` menanam klaim `manual-ledger` di transaksi manual atas
nominal harapan QRIS proforma berkode unik; klaim pemenang berumur
<10 menit membuat finance rollback + 409; (2) retrospektif — matcher +
apply memindai ledger manual 7 hari (tagihan persis nominal/dasar,
proforma manual berkode, identitas pelanggan+dasar) dan mengarantina
event cocok `logged` + suspected + catatan idtrx manual. Satu-satunya
lepas: operator berbukti independen unik, ikatan bukti diverifikasi
apply. Batas jujur: backdate >7 hari, kode-unik NULL + event >7 hari,
penulis manual lama lain (`cust/in.php`, `finance/status.php`) tetap
residual; `finance/in.php` tanpa CSRF/cek role dan menerima GET
dicatat residual, bukan diubah di luar scope.

Privasi/retensi/beban operator didokumentasikan di `audit38-d20.md` §4
dan diverifikasi konsisten pada tahap akhir ini: klaim hanya menyimpan
nominal + hash sidik/kunci + ID + receipt_ref (rilis/ikatan menyimpan
evidence_key apa adanya + aktor — data keuangan sensitif), retensi
permanen tanpa TTL selama pool nominal aktif (purge hanya keputusan
owner tertulis saat pool ditutup permanen), pembayaran asli bernominal
sama dibedakan dari replay hanya dengan bukti independen berbeda yang
dicocokkan ke sumber tepercaya, bukan nominal/sidik generik.

## P1 D21 — fence persisten bersama (57/0 kedua billing)

Fence persisten dua lapis (container
`/run/lock/paylist-staging-fence.json` via `paylist_fence.php` + host
`/var/lock/paylist-staging-fence.host`), diambil sebelum writer mulai,
dibersihkan hanya sesudah quiescence proses/cgroup terverifikasi;
bukti POSIX/`/proc`/`cgroup.procs` hilang = fail-closed exit 125 +
fence kotor, writer berikutnya 126. Dicek setiap
writer/deploy/requeue termasuk alert; deploy fence-aware menolak
exit 6 tanpa tulis; cron kedua billing lewat wrapper ber-fence.
Supervisor: leader exit normal memeriksa descendant (TERM→grace→KILL
himpunan teramati, exit 125), PGID/SID semua descendant dicatat sebelum
deadline, process group GNU timeout sendiri ditangani himpunan
pgid/sid/pid teramati. Teruji stub sintetis terisolasi: gate langsung
126, leader exit + child hidup, nested process group, bukti proc
hilang, supervisor SIGKILL, host client + wrapper SIGKILL sebelum
deadline (tick berikutnya dilewati FENCE-ACTIVE, bukan flock), deploy
idempotent, backlog berkelanjutan + watchdog (progres 2/tick ×4,
heartbeat 4/4), contention intent deploy. 41 entrypoint lock lama
dinonaktifkan eksplisit guard `DINONAKTIFKAN-A38D21` exit 126.
Cgroup per-worker tidak bisa dibuat dari dalam container (sysfs
read-only, terbukti); supervisi setara snapshot `/proc` +
`cgroup.procs` + fence persisten yang dipakai. Rincian
`audit38-d21.md`.

## P2 — manifest persis, konkurensi + EXPLAIN, retensi

**Manifest.** `a38-d21/MANIFEST.tsv` vs berkas lokal: 25/25 cocok,
0 drift; vs live staging: seluruh berkas container + wrapper host
cocok persis SHA manifest (`audit38/logs/manifest-live-*.log`), fence
absen kedua billing. Manifest audit37 vs lokal: 48 cocok, 2 drift
terjelaskan — `audit37.md` (baris head publish ditambahkan sesudah
manifest dibuat) dan `a37-dev2/drive-a37-p1-dev2.sh` (guard
`DINONAKTIFKAN-A38D21` D21). Manifest audit37 vs live: drift persis
pada berkas yang memang diubah audit38 — deV2 `qris_match.php`
9bb82b38→2aa1d802, `qris_apply.php` 97c3a764→b086decf,
`alert_worker.php`/`effect_worker.php`/`mikrotik_watchdog.php`/
`run_bounded.php`/`paylist-dev2-cron.sh` (D21 fence), warganet
`paylist_match.php` 433fd38b→00bae631 dan `worker_supervisor.php`
(D21); berkas lain cocok persis (`effect_outbox.php` kedua billing,
`paylist_apply.php`, `paylist_rematch.php`, `payment/index.php`).
`finance/in.php` deV2 cb8c57e7 (audit38, tidak ada di manifest
audit37). Tidak ada drift tak terjelaskan.

**EXPLAIN + konkurensi representatif** (`audit38/logs/p2-*.log`,
harness `audit38/p2-*.php`, di bawah flock singlewriter, fixture
klaim sintetis dibersihkan 0, 918/919/920 tetap logged):

- deV2 (log 1765, klaim 54): lookup klaim spent PK `type=const`
  rows=1; matcher sidik `idx_amount` ref rows=1; receipt_ref
  `idx_receipt_ref` ref rows=1; lookup klaim 200× rata-rata
  3,708 ms/call. Pindai ledger manual 7 hari: `type=ALL` pemasukan
  rows=357 + join proforma rows=368 (tanpa indeks
  metode/tanggal/idtrx) — kecil di staging, tumbuh sebanding ledger;
  dicatat residual performa, bukan diklaim terindeks.
- Warganet (log 3088, klaim 42, locks 53): konflik klaim ref/noref
  PK `type=ref` rows=1 (query terarah, tanpa LIMIT-50 scan),
  identitas PK const rows=1, matcher log
  `idx_a37_amount_status_applied` range rows=1; konflik 200×
  rata-rata 0,671 ms/call.
- Lomba klaim sintetis 8 proses bersamaan: deV2 tepat 1 MENANG,
  7 KALAH 1062 (PK sama); warganet tepat 1 MENANG, 7 KALAH
  (4 konflik terlihat sesudah amount-lock, 3 deadlock 1213 saat
  baris kunci nominal pertama kali lahir bersamaan). Jalur apply
  nyata menangkap Throwable pada klaim dan fail-closed menahan
  pelunasan tanpa retry — deadlock pertama-kali-nominal itu residual
  yang dicatat apa adanya; tidak ada settlement ganda.

**Retensi** konsisten dengan `audit38-d20.md` §4 (permanen tanpa TTL
selama pool aktif, purge keputusan owner tertulis); tidak ada
perubahan kebijakan pada tahap akhir ini.

## SHA / publish

Source live audit38 (terverifikasi = berkas diterbitkan): deV2
`qris_match.php 2aa1d802…`, `qris_apply.php b086decf…`,
`finance/in.php cb8c57e7…`, `paylist_fence.php d71cad92…`,
`run_bounded.php d51c9a0a…`; warganet `paylist_match.php 00bae631…`,
`paylist_apply.php 26a92826…`, `worker_supervisor.php 23be3c7e…`,
`paylist_fence.php d71cad92…` (SHA penuh di `audit38/MANIFEST.tsv`).
Backup `.bak` di luar webroot kedua billing (rincian di bukti D20/D21).
Publish ke branch `fix/mvp-p1-legacy` direktori `audit38/`; head
sebelum publish `6d9ad8f5c2bade500dc721c9d557e81b39e1f06e`, head
sesudah publish diverifikasi dari remote dan dilaporkan terpisah
(berkas ini diterbitkan bersama source/bukti, jadi head final tidak
bisa ditulis di dalam berkas ini sendiri tanpa drift).

## NOT RUN / residual

- Produksi, merge, pilot, capture: **NOT RUN**, tidak diotorisasi.
- Response-loss Android pasca-commit: **BLOCKED/NOT RUN**. D17
  **NOT RUN**, D19 owner-handled. Legacy collision/cross-channel/
  evidence hold tetap terbuka.
- Survivor D-state sungguhan: NOT RUN (tidak bisa dibuat aman di
  staging); jalur exit125 + fence kotor dibuktikan sintetis.
- Residual D20: manual backdate >7 hari, kode-unik NULL + event
  >7 hari, penulis manual lama lain, `finance/in.php` tanpa
  CSRF/role + menerima GET, fungsi release tanpa otorisasi internal
  (endpoint yang menjaga), evidence_key tersimpan apa adanya, PK
  klaim resi deV2 tanpa account, klaim nominal deV2 menahan ref
  berbeda, pindai ledger manual tanpa indeks, deadlock 1213
  amount-lock warganet saat nominal pertama lahir bersamaan
  (fail-closed, tanpa retry).
- Residual D21: restart container menghilangkan fence container
  (fence host tetap menahan sampai clear-verify), writer web tidak
  mengambil fence host (keselamatan via transaksi DB + klaim +
  GET_LOCK), root menulis langsung di luar entrypoint kanonis tidak
  bisa dicegah fence. Tanpa klaim deadlock-free global.

Mohon re-audit independen atas D20 + D21 + P2 + regresi konsolidasi
di atas. Tanpa GO/merge/produksi/pilot/capture sampai owner
memutuskan.
