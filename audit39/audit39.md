# Audit39 — Jawaban audit ChatGPT 7648648274: P0 + P1 + regresi konsolidasi (staging saja)

**Tanggal:** 12 Des 2026. **Referensi:** audit ChatGPT PR #8
`7648648274` (PARTIAL/RELEASE HOLD, head publish audit38
`f8860fab0c848247f76fb630cbfc5fc2e0c21f2d`). **Lingkup:** STAGING
kedua billing saja — deV2 (stbjkt, container `deV2` :4600) dan
warganet staging (laptopgrt2, container `warganet-staging` :3110).
Tanpa produksi, merge, pilot, capture, replay antrean lama. Log
918/919/920 tidak disentuh (tetap `logged` 3/3 kedua billing di
semua tahap, termasuk sesudah regresi dan rerun final). Status
keseluruhan tetap **PARTIAL / RELEASE HOLD**; re-audit independen
diminta. Tanpa GO/merge/produksi/pilot/capture sampai owner
memutuskan.

Bukti rinci: `audit39-p0.md` (penulis manual lama, otorisasi
finance, deadlock warganet) dan `audit39-p1.md` (ack positif
bertoken/generasi + boundary job container). Source persis live,
harness/drive, dan log mentah termasuk run gagal diterbitkan di
branch `fix/mvp-p1-legacy` direktori `audit39/` (bukan main);
manifest SHA di `audit39/MANIFEST.tsv`.

## Hasil

| Drive | deV2 | warganet |
|---|---|---|
| Audit39 P0 (drive terarah) | 51 PASS, 0 FAIL | 16 PASS, 0 FAIL |
| Audit39 P1 stub sintetis terisolasi | 69 PASS, 0 FAIL | 69 PASS, 0 FAIL |
| Regresi D20 | 170/0 | 179/0 |
| Regresi Audit35-cross (x4c deV2; a35x warganet) | 108/0 | 97/0 |
| Regresi x4c warganet | — | 132/0 |
| Regresi Audit34-MT | 100/0 | 82/0 |
| Rerun drive audit38-d20 | 51/0 | 38/0 |
| Rerun drive audit39-p0 (sesudah P0+P1) | 51/0 | 16/0 |
| Rerun drive audit39-p1 (sesudah P0+P1) | 69/0 | 69/0 |
| Rerun drive audit38-d21 | NOT RUN (lihat bawah) | NOT RUN (lihat bawah) |

Regresi konsolidasi final dijalankan sesudah patch P0+P1, kedua
billing. Migrasi harness lama (salinan di `audit39/regress-*/`,
`audit39/a38drive-*/`, pembangun `audit39/patch-regress.py`):
gerbang SHA warganet diarahkan ke SHA live audit39
(`paylist_match.php 0f08675f…`, `paylist_apply.php a77e730c…`);
pemanggilan supervisor/requeue langsung — kini ditolak 126 by
design — dimigrasi ke job kanonis terkelola host
(`paylist-run-lib.sh` `prl_run_job`, token+generasi+ack+boundary
job container, drive memegang flock singlewriter): tick worker
D20 sesudah restart container, requeue t4/t6 dan watchdog t7
Audit34-MT (harness dipecah fase prep/check, drive host yang
menjalankan job di antaranya; label dan ekspektasi `ck` tidak
diubah). Argumen tick worker ditulis bentuk `--mt=2 --wa=0
--email=0` (supervisor menolak angka telanjang; pada audit38 tick
deV2 karena itu tidak pernah jalan, rc=2 tercatat — kini tick
benar-benar jalan lewat job dan ack cocok). Pemanggilan finance
manual lama (runner audit38-d20, driver t11 Audit34-MT) dimigrasi
ke POST + CSRF, klien hanya mengirim id pelanggan; nominal/nama/
layanan/tanggal diturunkan server sesuai P0. Isi ekspektasi
harness selain migrasi itu tidak diubah.

Satu run regresi Audit34-MT deV2 pertama (`logs/final-regress-a34-dev2-run1.log`)
mencatat 100 PASS, 0 FAIL tetapi flag gagal drive menyala karena
grep drive mencocokkan kata "FAILED" pada baris PASS
"provisioning FAILED"; grep diperbaiki ke `^FAIL` dan run kedua
bersih 100/0, SEMUA LULUS. Kedua log diterbitkan. Fixture
dibersihkan; dua baris sisa `paylist_manual_releases` berbukti
sintetis regresi D20 warganet (id 21/22, `A36D20-uji`) ditemukan
saat cek state dan dibersihkan di bawah flock, terverifikasi
kembali 0 (`audit39/logs/final-cleanup-rilis-wg.log`). Keadaan
akhir: outbox/prov 0, kontrol P998 PAID/330/10/2027-11-06 dan
P997 ISOLIR/0/0 utuh, fence host/container absen kedua billing.

## P0 — penulis manual lama, otorisasi finance, deadlock

deV2: `finance/in.php` kanonis fail-closed berurutan — POST saja
(405), sesi wajib (401), CSRF wajib (403), izin finance eksplisit
dari DB (role `super administrator`/`administrator`/`finance`,
selain itu 403), scope router/tenant (lintas router 404). Klien
hanya mengirim id pelanggan; nama/layanan/nominal/tanggal
diturunkan server (nominal dasar proforma, tanggal server;
backdate kiriman klien diabaikan). Penulis manual lama
`cust/in.php` dan `finance/status.php` dinonaktifkan stub 410
tanpa tulis apa pun; pemanggil UI diperbarui POST + CSRF.
Teruji auth 27 + jendela 7 hari/10 menit 15 + EXPLAIN 1 (drive
51/0, termasuk run gagal harness yang dipertahankan di
`audit39/p0/logs/`).

Warganet: manual tunai dinonaktifkan 410 (`finance/in.php`,
`cust/in.php`; `finance/status.php` memang tidak ada, 404;
tombol Bayar diganti teks nonaktif) karena belum ada jalur manual
tunai transaksional + klaim. Deadlock klaim 1213/lock-wait 1205
ditangani retry transaksi utuh maks 3 percobaan + jeda/jitter;
sesudah 3 kali gagal baris ditahan durable (`logged` + catatan
tertahan + label TERTAHAN-DEADLOCK di antrean Perlu Tindakan,
tanpa settlement/outbox/klaim) dan Re-match memulihkan tepat
sekali. Lomba klaim 8 proses kelahiran kunci pertama: 1 MENANG,
7 KALAH, 6 di antaranya deadlock 1213 nyata, tanpa settlement
ganda (drive 16/0). Rincian di `audit39-p0.md`.

Residual P0 yang dicatat apa adanya: ledger legacy backdate
> 7 hari tanpa klaim (termasuk kode unik NULL) tidak menahan
event yang cocok — batas heuristik pindai 7 hari; pindai ledger
manual 7 hari deV2 belum terindeks (EXPLAIN `type=ALL` +
join buffer, kecil di staging, tumbuh sebanding ledger; rencana
indeks di `audit39-p0.md` §5, belum diterapkan).

## P1 — ack positif bertoken/generasi + boundary job

Host otoritas run: per run token acak 32 byte + generasi
monotonik; fence host/container hanya menyimpan hash token,
generasi, label, ID container target persis, nama/ID job,
`start_by`, ack dir. Supervisor berjalan sebagai PID 1 job
container efemeral terkelola host (image sama, netns sama, mount
html sama; PID/cgroup namespace job sendiri — orphan
reparent/new-session tetap anggota cgroup job). Ack positif
atomik (hash token, generasi, label, exit, ID container persis,
nama job, `verified_quiescence=1`) hanya sesudah quiescence
terverifikasi dan exit anak normal; host membersihkan fence
hanya bila ack cocok persis + exit normal. Exit abnormal
124/125/126/137, timeout host, client/wrapper mati, ack
absen/salah field, ID container berubah, start terlambat
(`LATE-START-REFUSED` 125 sebelum spawn), visibilitas `/proc`
parsial, fence/generasi rusak — semua fail-closed, fence
ditinggalkan kotor, tidak pernah clear dari ketiadaan. ENOENT
dibedakan dari tak terbaca/rusak. Supervisor/requeue/worker
langsung tanpa konteks run host lengkap + boundary job ditolak
126. Clear-verify hanya tiga jalan terikat ID persis:
ack-recovery, isolasi terverifikasi + rekonsiliasi operator
tercatat, restart terkendali old/new ID persis + rekonsiliasi;
`--confirm-quiescent` saja tidak lagi cukup. Teruji stub
sintetis terisolasi 69/0 kedua billing (orphan cepat, bypass
saat kotor, ack salah field, start tertunda, proc parsial,
client mati + ack-recovery, timeout host, deploy
idempotent/SHA-mismatch, generasi rusak; run gagal sebelumnya
dipertahankan di `audit39/p1/logs/`), tick cron alami pasca-instal
ACK-OK kedua billing. Rincian di `audit39-p1.md`.

## Manifest SHA live

Source persis diambil dari live staging kedua billing sesudah
regresi + rerun final (16 berkas deV2, 14 berkas warganet, wrapper
host kedua host) dan diverifikasi terhadap spec P0, manifest P1,
dan manifest audit38 untuk berkas yang tidak berubah:
**40 cek, drift 0** (`audit39/logs/final-manifest-verify.log`,
daftar SHA live `audit39/logs/final-manifest-live-sha.txt`,
pemeriksa `audit39/verify-live.py`). Wrapper host bersama
(`paylist-run-lib.sh d71fe7f1…`, deploy `c41966a7…`, fence
`65329185…`, requeue `3edfa9b1…`) identik persis di kedua host;
cron deV2 `9bf36eab…`, cron warganet `84a916fc…`. SHA kunci:
deV2 `finance/in.php 6fd7f511…`, `qris_match.php 2aa1d802…`,
`qris_apply.php b086decf…`, `paylist_fence.php 0f817d2d…`,
`run_bounded.php e80cd157…`; warganet `paylist_match.php
0f08675f…`, `paylist_apply.php a77e730c…`, `paylist_fence.php
0f817d2d…`, `worker_supervisor.php 3a9ad892…`,
`payment/index.php fd86d3bf…` (SHA penuh di
`audit39/MANIFEST.tsv`). Tidak ada drift tak terjelaskan. Backup
`.bak` di luar webroot kedua billing (rincian di bukti P0/P1).
Publish ke branch `fix/mvp-p1-legacy` direktori `audit39/`; head
sebelum publish `f8860fab0c848247f76fb630cbfc5fc2e0c21f2d`, head
sesudah publish diverifikasi dari remote dan dilaporkan terpisah
(berkas ini diterbitkan bersama source/bukti, jadi head final
tidak bisa ditulis di dalam berkas ini sendiri tanpa drift).

## Lima keputusan owner yang diminta (dari audit39-p0 §5)

Belum diputuskan owner; tidak ada indeks yang dibuat pada tahap
ini.

1. **Manual tunai warganet nonaktif.** `finance/in.php` dan
   `cust/in.php` warganet dinonaktifkan 410 untuk MVP karena belum
   ada jalur manual tunai transaksional + klaim. Owner memutuskan:
   bangun jalur kanonis setara deV2 (POST + CSRF + izin finance +
   scope + klaim manual-ledger), atau tetap nonaktif dan
   pencatatan manual tunai warganet hanya lewat lepas-berbukti
   operator.
2. **Tanggal pembayaran = tanggal server.** `finance/in.php` deV2
   mengabaikan `tanggal_pembayaran` kiriman klien, termasuk
   backdate, agar jendela ledger 7 hari tidak bisa dilewati.
   Konsekuensi: pembayaran tunai yang baru dicatat beberapa hari
   kemudian tercatat pada tanggal pencatatan, bukan tanggal
   terima. Owner mengesahkan perilaku ini atau meminta jalur
   koreksi tanggal yang teraudit.
3. **Residual heuristik > 7 hari diterima apa adanya.** Ledger
   legacy backdate > 7 hari tanpa klaim (termasuk kode unik NULL)
   tidak menahan event yang cocok; event lunas. Ini batas
   heuristik pindai 7 hari, bukan bukti tidak ada pembayaran
   ganda. Owner menerima residual ini untuk MVP, atau meminta
   jendela lebih panjang / backfill klaim ledger lama.
4. **Manual sesudah auto < 10 menit ditolak 409.** Pencatatan
   manual dalam 10 menit sesudah klaim jalur lain atas nominal
   yang sama ditolak 409 sebagai dugaan pencatatan ganda
   pembayaran yang sama; sesudah 601 detik boleh (`exists-old`).
   Operator yang memang mencatat pembayaran berbeda harus menunggu
   lewat 10 menit atau memeriksa ledger/log lebih dulu. Owner
   mengesahkan ambang dan perilaku ini.
5. **Indeks ledger.** Owner menyetujui rencana indeks
   (`pemasukan(metode, tanggal_pembayaran, id_pelanggan)` +
   indeks join idtrx, diuji EXPLAIN sebelum/sesudah di staging)
   untuk diuji dan diterapkan di staging, dan memutuskan apakah
   indeks yang sama ikut paket produksi nanti atau ditunda sampai
   volume ledger membenarkannya.

## NOT RUN / residual jujur

- **Rerun drive audit38-d21: NOT RUN.** Drive itu menguji semantik
  fence lama (stub langsung di container utama, clear-verify
  `--confirm-quiescent` saja, fence host format legacy) yang
  sengaja digantikan P1 audit39; menjalankannya apa adanya akan
  gagal by design dan tidak membuktikan apa-apa tentang kandidat
  kini. Penggantinya drive stub audit39-p1, direrun final 69/0
  kedua billing sesudah P0+P1.
- **Render UI warganet: NOT RUN** (terblokir kebijakan pada tahap
  P0). Teks "Bayar manual nonaktif" dan label TERTAHAN-DEADLOCK
  terverifikasi dari patch/spec/deploy dan query antrean harness,
  bukan render halaman di browser. Simulasi browser UI tetap
  wajib sebelum klaim UI selesai.
- **Restart container target terkendali (mode clear-verify
  restart): NOT RUN** live; jalur kode old/new ID persis +
  rekonsiliasi terpasang dan penolakan target salah teruji.
  Survivor D-state sungguhan: NOT RUN (tidak bisa dibuat aman di
  staging).
- **Produksi, merge, pilot, capture, replay antrean lama:
  NOT RUN**, tidak diotorisasi. Semua perubahan staging saja.
- **D17 / response-loss Android pasca-commit: NOT RUN** (tetap
  BLOCKED seperti tahap sebelumnya, tidak dipaksakan). **D19
  rotasi kredensial produksi: owner-handled**, tidak disentuh.
- Residual yang tetap terbuka: heuristik > 7 hari (keputusan 3),
  pindai ledger belum terindeks (keputusan 5), manual tunai
  warganet nonaktif (keputusan 1), root host/container yang
  menulis langsung di luar entrypoint kanonis tidak bisa dicegah
  fence, daemon docker adalah trust boundary job, berkas generasi
  yang dihapus root akan mengulang nomor generasi (token acak
  tetap membedakan ack), exit abnormal/timeout/deploy gagal
  selain 0/4 meninggalkan fence kotor yang butuh operator
  clear-verify + rekonsiliasi (disengaja fail-closed), writer web
  tidak mengambil fence host (keselamatan via transaksi DB +
  klaim spent + GET_LOCK), legacy collision/cross-channel/
  evidence hold tetap terbuka.

Mohon re-audit independen atas P0 + P1 + regresi konsolidasi di
atas. Tanpa GO/merge/produksi/pilot/capture sampai owner
memutuskan, termasuk lima keputusan di atas.
