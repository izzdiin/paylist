# RUNBOOK — Pendaratan C2 Fase 1 (v2New produksi)

Checklist eksekusi mekanis. Prasyarat mutlak: penilaian
auditor atas Consolidated Pre-Pilot Audit sudah turun DAN
owner memberi persetujuan pendaratan terpisah. Tanpa dua
itu, runbook ini tidak dijalankan.

Jendela: di luar jam sibuk pembayaran. Alert mulai
NONAKTIF. Verifikasi produksi = BACA-SAJA saja (CPA34
menggantikan pola harness bermutasi) — tanpa pembayaran
uji nyata; verifikasi perilaku penuh di staging.

PRINSIP CUTOVER (CPA35 CUT-01, direvisi CPA36 CUT-02):
fence + drain berlaku di SETIAP langkah yang menulis.
Urutan kaku — PASANG HOOK FENCE DULU (Fase 0.5), lalu
fence naik + drain, BARU backup, migrasi, backfill,
instalasi kode, cek tertutup, buka terkendali, cek
terbuka, replay. Backup mendahului fence = backup tidak
konsisten; hook dipasang sesudah migrasi = kode lama
mengabaikan fence. Selama fence naik, notify/rematch
menjawab **503**; sesudah fence dicabut, notify tanpa
secret menjawab **401** (bukan 503, bukan 5xx) — jangan
tertukar. Abort aman di tiap fase = fence DICABUT hanya
bila keadaan terverifikasi aman; bila keadaan tidak
aman, fence TETAP naik dan dilaporkan — pembukaan
kembali tanpa syarat DILARANG. Backlog yang belum
terproses DIAWETKAN (bukan diselesaikan diam-diam) dan
direplay sesudah cutover bila relevan.

## Fase 0 — Verifikasi selisih final (baca-saja)

- [ ] Probe skema produksi: 5 tabel C2 belum ada; 5 kolom
      + idx_receipt_ref belum ada di qris_notif_log
      (skrip probe baca-saja; hasil dicatat).
- [ ] md5 berkas matcher produksi dicatat (keadaan awal).
- [ ] Preflight di STAGING LOLOS pada hari yang sama.

## Fase 0.5 — Pasang hook fence DULU (sebelum tulisan apa pun)

Hook ini netral perilaku sampai berkas C2_FENCE muncul,
jadi aman dipasang pada kode lama — dan justru inilah
yang membuat fence efektif sejak detik dinaikkan.

- [ ] Pasang bayarQR/c2_fence.php + patch hook ke
      notify.php, qris_rematch.php, alert_worker.php
      (ops/fence-c2 @ commit yang dinilai auditor);
      php -l setiap berkas; chmod 644.
- [ ] Warganet (instalasi kedua): pasang paylist/
      c2_fence.php + patch hook ke paylist/notify.php,
      paylist/paylist_rematch.php, paylist/
      alert_worker.php (ops/fence-c2/patch_fence_wg.py);
      php -l setiap berkas; chmod 644. Hook warganet
      TERPASANG + terverifikasi di staging 5 Des
      (400 -> 503 -> 400).
- [ ] Pasang guard invarian di bayarQR/decode.php
      (menolak payload kanal tak dikenal/ganda/duplikat
      saat penyimpanan).
- [ ] Verifikasi: tanpa berkas C2_FENCE, notify tanpa
      secret menjawab 400/401 (bukan 503) — hook tidak
      mengubah perilaku normal.

## Fase 1 — Fence naik + drain (sebelum backup)

- [ ] NAIKKAN FENCE (berkas bayarQR/C2_FENCE):
      notify/rematch menjawab **503**, worker melewati
      putaran. Verifikasi 503-nya dari luar.
- [ ] DRAIN: tunggu sampai tidak ada penulis C2 aktif
      (daftar proses identitas DB aplikasi — termasuk
      yang menunggu kunci; batas 60 detik; bila masih
      ada -> abort, fence TETAP naik, laporkan).
- [ ] Hentikan cron alert worker produksi sementara
      (akan dipasang kembali di Fase 5).

## Fase 2 — Backup (di bawah fence) + verifikasi restore

- [ ] mkdir /usr/local/app/v2New-backups/<tgl>-c2-landing/
- [ ] Salin berkas yang akan diganti (bayarQR/*.php yang
      berubah) sebagai .bak ke direktori itu.
- [ ] mysqldump SEMUA tabel yang disentuh jalur
      C2/apply: qris_notif_log, proforma, pelanggan,
      pemasukan, report, email_report, paylist_config,
      qris_statis, tabel saldo/riwayat mitra (topup)
      (struktur + data) ke direktori itu; verifikasi
      ukuran berkas > 0 dan dump selesai.
- [ ] VERIFIKASI RESTORE: restore dump ke DB coretan,
      hitungan baris per tabel identik dengan produksi;
      hanya lanjut bila lolos.
- [ ] Catat hitungan baris awal: qris_notif_log,
      proforma UNPAID/PAID, pemasukan hari berjalan.
- [ ] Rekonsiliasi backlog: hitung + daftar log
      logged/ambiguous yang belum terproses; tidak ada
      yang diselesaikan diam-diam saat cutover.

## Fase 3 — Migrasi skema (fence tetap naik)

- [ ] Fence masih naik (verifikasi 503) + drain bersih.
- [ ] Jalankan landing/migrasi_c2_v2new.php ke webroot
      produksi. Semua langkah harus BUAT/TAMBAH (bukan
      SKIP tak terduga). Jalankan SEKALI lagi: semua SKIP
      (idempoten).
- [ ] Verifikasi: 5 tabel ada, 5 kolom + indeks ada,
      qris_alert_config 1 baris enabled=0.

## Fase 4 — Preflight (gerbang keras, fence tetap naik)

- [ ] Jalankan landing/preflight_c2.php ke webroot
      produksi. Wajib LOLOS rc 0. Bila DITOLAK: berhenti,
      jangan lanjutkan kode; skema aditif boleh dibiarkan
      (tidak dipakai kode lama) dan dilaporkan.

## Fase 4b — Backfill historis + gerbang konflik (fence tetap naik)

- [ ] Fence masih naik (verifikasi 503).
- [ ] Jalankan alat backfill watch mode laporan
      (backfill_watch.php): kandidat + backfill_conflicts.
- [ ] GERBANG: konflik NOL atau terdisposisi tertulis
      satu per satu oleh owner. Konflik menggantung =
      matching TIDAK diaktifkan; berhenti di sini.
- [ ] Terapkan backfill; laporan ulang harus idempoten
      (0 perubahan pada jalan kedua).

## Fase 5 — Kode C2 (fence tetap naik)

- [ ] Pasang berkas C2 dari paket repo (ops/provenans-c2
      @ commit yang dinilai auditor) ke webroot produksi;
      php -l setiap berkas; chmod 644.
- [ ] Pasang cron alert worker produksi (interval 5 mnt)
      — config masih enabled=0 sehingga worker tidak
      mengirim apa pun.

## Fase 6 — Cek keadaan TERTUTUP (fence masih naik)

- [ ] notify/rematch masih menjawab **503** (fence
      efektif pada kode baru).
- [ ] Halaman pembayaran pelanggan tampil normal
      (HTTP 200/302 seperti biasa).
- [ ] Worker melewati putaran (log "putaran dilewati").

## Fase 7 — Buka terkendali + cek keadaan TERBUKA

- [ ] Cabut berkas C2_FENCE.
- [ ] Verifikasi pembukaan: notify tanpa secret -> **401**
      (bukan 503, bukan 5xx); rematch tanpa sesi ->
      tertolak; halaman bayarQR 200/302.
- [ ] Bila verifikasi pembukaan GAGAL: naikkan kembali
      fence, keadaan dianggap tidak aman, abort dan
      laporkan — jangan biarkan terbuka tanpa bukti.

## Fase 8 — Replay backlog + observasi

- [ ] Backlog yang diawetkan di Fase 2 direplay/diproses
      HANYA sesudah fence dicabut dan 15 menit observasi
      bersih.
- [ ] Amati 15 menit: tail log notify, hitungan baris
      per status vs baseline Fase 2 — selisih hanya dari
      transaksi nyata pelanggan.
- [ ] TIDAK ada pembayaran uji, harness bermutasi, atau
      kiriman keluar dari langkah verifikasi.

## Fase 9 — Masa pantau

- [ ] Rekonsiliasi merchant HARIAN mulai hari pendaratan
      (keputusan owner 2 Des).
- [ ] Alert tetap nonaktif; aktivasi = keputusan owner
      terpisah sesudah masa pantau.
- [ ] Laporan harian singkat ke owner selama 3 hari
      pertama: jumlah matched/ambiguous/spent + anomali.

## Rollback (bila gerbang mana pun gagal / anomali uang)

Ikuti ops/maintenance-c2/c2_maintenance.php (core v13,
CPA45) + wrapper rollback_c2_v13.php — satu fence
berkas + drain LOCK TABLES (menunggu transaksi
berjalan apa pun termasuk koneksi Sleep, memblokir
penulis terlambat), deteksi topologi resume, jurnal
manifest ekspor, root backup tepercaya di luar webroot,
kunci operator bersama untuk rollback DAN restore,
arsip generasi imutabel — rehearsal kumulatif b50
146/146 (v2New) + b50w 141/141 (warganet), mewarisi
b47–b49, bukti
cutover b45 12/12. Snapshot v9 memuat tabel ledger
yang diperluas (v2New: proforma, pemasukan, pelanggan,
mitra, saldo_mitra, saldo_history, hotspot; warganet:
payment, pemasukan, pemasukan_hotspot, pelanggan,
mitra, saldo_mitra, saldo_history, hotspot): perubahan
ledger selama pemeliharaan membatalkan
rollback/restore.
1. Pasang fence (berkas C2_FENCE — SATU fence yang sama
   dengan hook HTTP; endpoint 503, worker melewati
   putaran) + hentikan cron worker. Transaksi berjalan
   dibiarkan DRAIN selesai.
2. Jalankan c2_rollback(): fence tercatat, snapshot,
   arsip c2arch_g<N>_*, ekspor SQL terverifikasi
   (sha256 + jurnal), renama atomik -> c2off_g<N>_*.
   Tidak ada arsip yang di-drop; jalan ulang
   melanjutkan fase dengan deteksi topologi +
   validasi ulang fence/drain/snapshot.
   CATATAN JUJUR: RENAME tidak bisa jalan di bawah
   LOCK TABLES, jadi kunci dilepas sebelum renama;
   jendela mikro itu ditutup verifikasi ulang snapshot
   + verifikasi c2off == snapshot. Bila tulisan
   menyelinap di jendela itu, rollback MENOLAK renama
   secara fail-closed (fase tetap exported, bukti
   utuh) — jalan keluarnya `c2_rollback_restart()`
   yang meninggalkan generasi macet (arsip/ekspor/
   jurnal tetap sebagai bukti) dan memulai generasi
   baru dengan snapshot segar yang mencakup tulisan
   itu. JANGAN hapus generasi lama. Restart v7
   menuntut topologi persis 'live' (generasi pasca-swap
   TIDAK bisa di-restart — pakai restore) dan mencatat
   generasi yang ditinggalkan di tabel c2_rb_abandoned
   sebelum state direset.
3. Kembalikan berkas kode dari .bak Fase 2.
4. Verifikasi: halaman pembayaran normal; hitungan baris
   tabel lama sama dengan Fase 2 + transaksi nyata.
Restore memakai c2_restore(): fence wajib ada, kunci
operator yang sama, drain LOCK TABLES sebelum swap,
preflight arsip + c2off + verifikasi ledger sebelum
mutasi apa pun, swap atomik, snapshot harus identik;
deteksi topologi pasca-swap memungkinkan resume
restore yang terputus. Jalur live-segar ('campur')
v9: keadaan segar diverifikasi ULANG di bawah kunci —
termasuk ISI baris seed config (seluruh kolom template
migrasi harus cocok, bukan hanya jumlah baris) — lalu
tabel live segar di-RENAME ke karantina
c2quar_g<N>_* dalam statement yang sama dengan swap
c2off->live (tidak ada DROP). Bila isi karantina
menyimpang dari keadaan segar, restore berakhir di
fase DISPOSITION (bukan idle): catatan durable
tertulis di c2_rb_disposition, fence TIDAK bisa
dicabut (c2_fence_lower menolak selama disposisi
unresolved) dan rollback baru tertolak. Langkah
operator: rekonsiliasi baris c2quar_g<N>_* (tulisan
terlambat yang dipertahankan — JANGAN dihapus tanpa
persetujuan owner), lalu panggil
c2_disposition_settle_item($db, <gen>, '<item_key>', '<operator>');  // settlement per pembayaran lewat callback instalasi (bukti dihasilkan sistem + diverifikasi ke ledger)
c2_disposition_resolve_item($db, <gen>, '<item_key>', '<operator>', 'rejected|evidence_loss', '<referensi bukti>', '<catatan>');  // per item; evidence_loss KHUSUS item tabel hilang
// idle tercapai otomatis lewat persamaan rekonsiliasi (live == snapshot + delta settled) atau c2_disposition_finalize($db, <gen>)
state menjadi idle dan fence baru boleh dicabut.

## Jendela pemeliharaan: kuiesens penulis (CPA43)

Sebelum operasi pemeliharaan apa pun, jalankan
protokol kuiesens (bukti rehearsal staging:
QUIESCENCE-REHEARSAL-20261206.md): naikkan fence
(notify wajib 503), jeda cron pekerja alert (backup
crontab dulu), catat baseline hitungan tabel penulis
(log + outbox), jalankan operasi, verifikasi hitungan
tidak berubah, pulihkan cron, dan turunkan fence
TERAKHIR lewat c2_fence_lower.

## Jendela pemeliharaan: eksklusi penulis (CPA45, RB-17; diperluas CPA46)

Topologi eksak (v13.1): keberadaan tabel dicek
`SHOW TABLES` + samakan persis; keadaan parsial =
'campur' (manual), bukan 'live'/'post-swap'.
Kelengkapan manifes (v13.1): finalisasi menuntut
penanda manifest_gen cocok + manifes non-null
untuk semua tabel yang diharapkan; baseline sehat
immutable (base_count/base_hash) dengan kolom
anomaly. Kasus abort (v13.1): grants dipulihkan,
fence + cron TETAP naik sampai penutupan operator
terpisah. Berkas pemulihan grants RAW (hash utuh,
0600, tidak pernah dicetak) terpisah dari salinan
tersanitasi untuk log — jangan pernah memulihkan
dari salinan tersanitasi.

## Jendela pemeliharaan: eksklusi penulis (CPA45, RB-17)

Sebelum RENAME pada jendela pemeliharaan: naikkan fence,
jeda cron worker, snapshot SHOW GRANTS identitas aplikasi,
cabut hak tulisnya pada DB ybs dan bunuh sesinya; pekerjaan
pemeliharaan berjalan dengan identitas pemeliharaan khusus
(c2_maint_*). Kontrol negatif wajib: INSERT baru, UPDATE
sama-jumlah, dan commit sesi lama semuanya tertolak/
rollback; hash ledger diverifikasi identik lewat identitas
pemeliharaan. Pulihkan grants dari snapshot sesudah
verifikasi. Rehearsal lulus kedua staging 7 Des 2026
(EXCLUSION-REHEARSAL-20261207). Residual: MariaDB 10.5.28
di stbjkt TIDAK menjamin atomicity crash RENAME (baru
terjamin >= 10.6.1) — topologi parsial pasca-crash
ditangani deteksi + disposisi fail-closed; jangan klaim
sebaliknya.

## Disposisi evidence_loss (CPA44, diperluas CPA45)

Disposisi 'evidence_loss' NONAKTIF di wrapper rilis
v13: daftar 'evidence_loss_authorizers' KOSONG —
dan sejak v13 penolakan 'rejected' atas bukti pembayaran
(klaim/binding) juga NONAKTIF: daftar 'reject_authorizers'
KOSONG —
string operator bukan autentikasi, jadi tidak ada
jalur pencatatan kehilangan bukti sampai ada kanal
otorisasi owner yang terverifikasi. Item tabel
hilang tetap ter-fence; tangani lewat pemulihan
manual terverifikasi bersama pemilik (arsip/backup),
bukan disposisi sepihak.
