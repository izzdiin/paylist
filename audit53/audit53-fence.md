# Audit53 — Injeksi sintetis stale fence supervisor (staging saja)

**Tanggal:** 14 Des 2026 ±07:08 WIB. **Menanggapi:** audit52
`a07-merge/review-7683017079.txt` butir P1 stale fence: log mendukung
jalur gagal pgid-hilang, tetapi sebab penjadwalan persis tetap hipotesis
tanpa reproduksi deterministik; 44/44 containment bukan penutup. Diminta
injeksi sintetis supervisor clock/proc snapshot (tanpa fault live):
snapshot basi, leader exit, partial scan, grace deadline, tanpa writer
overlap, backlog berulang, recovery; fail-closed dipertahankan; race
yang tak teruji jangan ditandai accepted. Konteks: `audit52-d33.md`.

**Lingkup pekerja ini:** injeksi sintetis lokal saja. Tanpa produksi,
merge, pilot, capture, replay, kirim live, fault live, atau perubahan
kode staging. Status tetap **PARTIAL / RELEASE HOLD**, B14/CAPTURE HOLD,
D19 owner-handled. Tidak ada temuan dinyatakan CLOSED atau accepted.

## Metode — transkripsi deterministik, bukan eksekusi PHP

Berkas sumber yang dibaca persis:

| Berkas | SHA-256 |
|---|---|
| `audit52-work/d33/run_bounded.patched.php` (deV2, live akhir audit52) | `0f454c9a36027cb2db2a95697a615931063748719fd5a40096235436ddbc08d4` |
| `audit52-work/d33/worker_supervisor.patched.php` (warganet, live akhir audit52) | `a4c57efa8d13b07590657565e9e21edbd95ad322893d05ad737cb7fe9f0ffa5d` |

Loop vonis kedua supervisor (dari `$timedOut = false;` sampai akhir)
identik kecuali komentar, jadi satu simulator mencakup keduanya.
Harness `audit53-work/fence_inject.py`
(SHA-256 `39c02e601379f1f4f59e9903cd5a1201d682dbd5083c59e3ac11391eec74a244`)
mentranskripsi urutan ceknya persis: snapshot → scanIncomplete →
persist → status → (`leaderPgid` null dan elapsed > 2 dtk → polling
snapshot+status segar maks 3 dtk dengan urutan cek partial → exit →
PGID → deadline) → deadline → usleep 10 ms; pasca-loop snapshot +
fallback pgid=sid=leader; vonis procPartial > pgidMissing > timedOut >
descendant-sesudah-leader-exit; tidak quiet = 125 fence kotor tanpa ack;
fencing/timeout = fence sendiri dibersihkan, tanpa ack, 125/124 (fence
host tinggal kotor sampai clear-verify); exit anak 124/125/126 tanpa
ack; selain itu ack + clear. Jam virtual, snapshot /proc, status leader,
quiescence, dan blokir/deschedule supervisor disuntik per skenario.
Fence dimodelkan dari semantik `pf_acquire` O_EXCL (fence ada = tolak
126, dipegang selama run termasuk grace) dan clear-verify terdokumentasi
di audit52-d33 (hanya sesudah quiescence terverifikasi); wrapper host
tidak dieksekusi dalam pekerjaan ini.

PHP tidak tersedia di VM ini, jadi kode PHP-nya sendiri **NOT RUN** di
sini; yang jalan adalah transkripsi Python di atas. Rerun harness
menghasilkan log identik byte-per-byte (deterministik).

**Hasil: 34 PASS / 0 FAIL** (`audit53-work/fence-inject.log`,
SHA-256 `5c60cea88231f8a1c984da44ae26534e3d0a47bd7ce1e82f2f0d3163f0bbe7aa`),
termasuk sapuan grid 360 kombinasi (blokir × waktu setsid × exit leader
× kode exit): ack hanya pada exit normal + quiet (196 kasus), abnormal
selalu tanpa ack + fence host kotor, nol writer overlap, 40 kasus
pgid-hilang semuanya fail-closed.

## Hasil per kelompok

**A. Snapshot basi.** Replay gen3872 (snapshot pra-setsid, supervisor
terblokir 2,214 dtk sesudah snapshot, leader sehat sudah setsid) sembuh:
snapshot segar pertama di grace membaca PGID, leader exit 0, ack, tanpa
fencing (A1). Kontrafaktual logika lama pra-D33 pada injeksi yang sama
menghasilkan persis kegagalan gen3872: pgid-hilang 125 tanpa ack pada
t=2,214 (A1b) — mekanisme sebabnya kini tereproduksi deterministik di
level logika, bukan lagi hanya hipotesis dari log. Blokir 10 dtk di loop
luar juga sembuh karena grace dihitung dari saat bangun (A2); setsid
leader yang baru jalan t=2,5 terbaca dalam grace (A3); PGID yang tak
pernah terbaca padahal leader hidup tetap pgid-hilang 125 sesudah grace
penuh ±301 snapshot (A4); leader yang mati selama blokir masuk jalur
exit normal, termasuk exit 7 + ack (A6/A6b); scan /proc kosong tanpa
incomplete tetap pgid-hilang fail-closed (A7).

**Temuan residual A5 (baru, bukan accepted).** Bila deschedule terjadi
*di dalam* grace sesudah snapshot null dan melewati graceEnd (disuntik:
blokir 4 dtk pada usleep pertama grace, leader sehat dan sudah setsid
sejak t=2,5), loop grace keluar karena jam, bukan karena snapshot segar,
dan vonis pgid-hilang 125 dijatuhkan dari snapshot basi terakhir
(t≤2,01) tanpa snapshot segar sesudah bangun. Fail-closed-nya utuh
(tanpa ack, fence host kotor, tanpa overlap, recovery lewat
clear-verify), tetapi false-positive fence yang sama seperti gen3872
masih mungkin bila supervisor tak bisa polling selama sisa grace
(maks ~3 dtk). Bangun sebelum graceEnd sembuh normal (A5b). Perbaikan
kandidat — satu snapshot+status segar terakhir sesudah graceEnd sebelum
vonis, dengan cek deadline sesudahnya — **tidak diimplementasikan**
dalam pekerjaan ini; butuh keputusan owner/auditor dan re-audit, dan
race ini tidak ditandai accepted.

**B. Leader exit.** Exit sangat cepat sebelum PGID terbaca memakai
fallback pgid=leader lalu ack bila quiet (B1). Descendant hidup sesudah
leader exit 0, baik di loop luar maupun exit di dalam grace, menjadi
fencing descendant 125 tanpa ack (B2/B3). Exit anak 125 di dalam grace
tanpa ack (B4). Survivor sesudah KILL dan leader yang masih running
sesudah terminate sama-sama menggugurkan quiescence: 125, fence sendiri
ditinggalkan kotor (B5/B6).

**C. Partial scan.** Scan tidak lengkap di loop luar, di dalam grace
(label procPartial, bukan pgidMissing), dan sesudah PGID terbaca semuanya
125 tanpa ack (C1–C3). Quiescence yang tak terbukti pasca-exit (model
partial pada `pf_quiescence`, yang menolak scan tak lengkap) 125 tanpa
ack (C4). Partial transien satu snapshot langsung 125 tanpa retry (C5):
fail-closed dipertahankan, biaya ketersediaannya dinyatakan apa adanya.

**D. Grace vs deadline.** Deadline di dalam grace menang sebagai
timedOut 124 (D1, D3b); deadline = ambang pgid 2 dtk masuk grace sesaat
karena cek pgid mendahului cek deadline, lalu cek deadline di dalam
grace langsung menang tanpa perpanjangan (D2); PGID terbaca tepat di
deadline lanjut ke loop luar lalu timedOut (D5); grace tidak
memperpanjang deadline run sehat (D6). Dua presedensi label batas:
graceEnd = deadline persis (D3) dan blokir melewati deadline+graceEnd
sekaligus (D4) menghasilkan pgid-hilang 125, bukan timedOut 124 —
keduanya tanpa ack dan fence host kotor, hanya label/exit yang berbeda.

**E. Writer overlap, backlog berulang, recovery.** Writer kedua yang
mencoba acquire pada t=2,5/3,5/4,5 selama grace ditolak semua, maks 1
writer, run sembuh + ack (E1). Sesudah pgid-hilang 125, backlog 5 tick
ditolak semua (126), nol spawn baru, tanpa overlap (E2); tick berikut
tak pernah spawn sebelum clear-verify (E5). Clear-verify tanpa
quiescence terverifikasi ditolak dan fence tetap menahan; sesudah
quiescence terverifikasi clear-verify lolos dan run berikut normal ack
(E3). Backlog stale berulang 3 run berturut-turut semuanya sembuh + ack
tanpa fence menumpuk dan tanpa clear-verify (E4).

## NOT RUN jujur — tidak ditandai accepted

- Reproduksi race live deterministik di staging (SIGSTOP/deschedule
  nyata di jendela pra-setsid atau di dalam grace): **NOT RUN**, sesuai
  larangan fault live. A5 adalah hasil injeksi logika, bukan bukti
  frekuensi di host.
- Eksekusi PHP supervisor dan `paylist_fence.php` staging saat ini:
  **NOT RUN** (PHP tidak ada di VM ini; hash fence staging terkini tidak
  diverifikasi ulang dalam pekerjaan ini — semantik partial/quiescence
  dibaca dari salinan `audit44-work/patched/.../paylist_fence.php`).
- Wrapper host, clear-verify, containment cgroup/orphan/new-session:
  **NOT RUN** di sini (dimodelkan); bukti live terakhir tetap containment
  44/44 kedua billing audit52, tidak dijalankan ulang.
- Snapshot /proc robek antar-entri (entri leader dibaca sebelum setsid,
  entri lain sesudahnya dalam satu scan), lompatan jam dinding
  (microtime bukan monotonik; lompat maju setara blokir A2/A5 dalam
  elapsed, lompat mundur menunda vonis/deadline dengan fence tetap
  terpegang), PID reuse/starttime, dan kegagalan tulis
  `persistObserved` (nilai balik `pf_update` diabaikan supervisor):
  **NOT RUN** / tidak dimodelkan, tidak dinyatakan aman.
- Regresi konsolidasi 639/503, freeze manifest, evidence hold, alert,
  D17: di luar lingkup pekerja ini, statusnya seperti audit52.

## Kesimpulan terbatas

Injeksi sintetis membuktikan di level logika: perbaikan D33 menyembuhkan
snapshot basi loop luar persis seperti mekanisme gen3872 (dan logika lama
gagal pada injeksi yang sama), fail-closed dipertahankan pada partial
scan, PGID hilang sungguhan, descendant, survivor, dan deadline, tanpa
writer overlap selama grace maupun backlog sesudah 125, dan recovery
hanya lewat ack normal atau clear-verify terverifikasi. Satu residual
baru A5 (deschedule di dalam grace melewati graceEnd) masih bisa
menghasilkan pgid-hilang false-positive yang fail-closed; race itu
**belum accepted** dan menunggu keputusan owner/auditor soal snapshot
segar terakhir sesudah graceEnd. Status tetap **PARTIAL / RELEASE HOLD**;
tidak ada temuan dinyatakan CLOSED.
