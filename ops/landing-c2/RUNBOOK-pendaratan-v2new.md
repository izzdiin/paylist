# RUNBOOK — Pendaratan C2 Fase 1 (v2New produksi)

Checklist eksekusi mekanis. Prasyarat mutlak: penilaian
auditor atas Consolidated Pre-Pilot Audit sudah turun DAN
owner memberi persetujuan pendaratan terpisah. Tanpa dua
itu, runbook ini tidak dijalankan.

Jendela: di luar jam sibuk pembayaran. Alert mulai
NONAKTIF. Verifikasi produksi = BACA-SAJA saja (CPA34
menggantikan pola harness bermutasi) — tanpa pembayaran
uji nyata; verifikasi perilaku penuh di staging.

PRINSIP CUTOVER (CPA35 CUT-01): fence + drain berlaku
di SETIAP langkah yang menulis, bukan hanya di bagian
rollback. Urutan kaku: fence naik -> drain terverifikasi
-> langkah menulis -> verifikasi -> lanjut / abort.
Abort aman di tiap fase = fence dicabut + verifikasi
pembukaan kembali (Fase 5) + laporan. Backlog yang
belum terproses DIAWETKAN (bukan diselesaikan diam-diam)
dan direplay sesudah cutover bila relevan.

## Fase 0 — Verifikasi selisih final (baca-saja)

- [ ] Probe skema produksi: 5 tabel C2 belum ada; 5 kolom
      + idx_receipt_ref belum ada di qris_notif_log
      (skrip probe baca-saja; hasil dicatat).
- [ ] md5 berkas matcher produksi dicatat (keadaan awal).
- [ ] Preflight di STAGING LOLOS pada hari yang sama.

## Fase 1 — Backup (di luar webroot) + verifikasi restore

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

## Fase 2 — Migrasi skema (di bawah fence)

- [ ] NAIKKAN FENCE dulu (berkas C2_FENCE di bayarQR/):
      notify/rematch menjawab 503, worker melewati
      putaran. Verifikasi 503-nya dari luar.
- [ ] DRAIN: tunggu sampai tidak ada transaksi C2
      berjalan (cek daftar proses/transaksi; batas 60
      detik; bila masih ada -> abort, cabut fence).
- [ ] Jalankan landing/migrasi_c2_v2new.php ke webroot
      produksi. Semua langkah harus BUAT/TAMBAH (bukan
      SKIP tak terduga). Jalankan SEKALI lagi: semua SKIP
      (idempoten).
- [ ] Verifikasi: 5 tabel ada, 5 kolom + indeks ada,
      qris_alert_config 1 baris enabled=0.
- [ ] Fence TETAP naik sampai Fase 4 selesai (kode baru
      belum terpasang -> fence melindungi jendela ini).

## Fase 3 — Preflight (gerbang keras)

- [ ] Jalankan landing/preflight_c2.php ke webroot
      produksi. Wajib LOLOS rc 0. Bila DITOLAK: berhenti,
      jangan lanjutkan kode; skema aditif boleh dibiarkan
      (tidak dipakai kode lama) dan dilaporkan.

## Fase 3b — Backfill historis + gerbang konflik (fence tetap naik)

- [ ] Fence masih naik dari Fase 2 (verifikasi 503).
- [ ] Jalankan alat backfill watch mode laporan
      (backfill_watch.php): kandidat + backfill_conflicts.
- [ ] GERBANG: konflik NOL atau terdisposisi tertulis
      satu per satu oleh owner. Konflik menggantung =
      matching TIDAK diaktifkan; berhenti di sini.
- [ ] Terapkan backfill; laporan ulang harus idempoten
      (0 perubahan pada jalan kedua).

## Fase 4 — Kode (fence tetap naik)

- [ ] Pasang berkas C2 dari paket repo (ops/provenans-c2
      @ commit yang dinilai auditor) ke webroot produksi;
      php -l setiap berkas; chmod 644. Termasuk hook
      fence (bayarQR/c2_fence.php + patch notify/rematch/
      worker) dan guard invarian di bayarQR/decode.php.
- [ ] Pasang cron alert worker produksi (interval 5 mnt)
      — config masih enabled=0 sehingga worker tidak
      mengirim apa pun.
- [ ] Smoke baca-saja: halaman pembayaran pelanggan
      tampil normal (HTTP 200/302 seperti biasa).
- [ ] BARU CABUT FENCE sesudah semua verifikasi Fase 5
      lolos (pembukaan kembali terverifikasi): notify
      tanpa secret -> 401 (bukan 503/5xx), rematch tanpa
      sesi -> tertolak, halaman bayarQR 200/302.
- [ ] Backlog yang diawetkan di Fase 1 direplay/diproses
      HANYA sesudah fence dicabut dan 15 menit observasi
      bersih.

## Fase 5 — Verifikasi produksi BACA-SAJA (CPA34)

Harness bermutasi di produksi DITOLAK auditor (apply
menulis ledger + efek samping walau kontak kosong).
Verifikasi perilaku penuh tetap di STAGING (kode identik).

- [ ] Preflight rc 0 (Fase 3) + paritas skema vs staging.
- [ ] Smoke baca-saja: halaman pembayaran 200/302;
      notify tanpa secret -> 401 (bukan 5xx); rematch
      tanpa sesi -> tertolak.
- [ ] Amati 15 menit: tail log notify, hitungan baris
      per status vs baseline Fase 1 — selisih hanya dari
      transaksi nyata pelanggan.
- [ ] TIDAK ada pembayaran uji, harness bermutasi, atau
      kiriman keluar dari langkah verifikasi.

## Fase 6 — Masa pantau

- [ ] Rekonsiliasi merchant HARIAN mulai hari pendaratan
      (keputusan owner 2 Des).
- [ ] Alert tetap nonaktif; aktivasi = keputusan owner
      terpisah sesudah masa pantau.
- [ ] Laporan harian singkat ke owner selama 3 hari
      pertama: jumlah matched/ambiguous/spent + anomali.

## Rollback (bila gerbang mana pun gagal / anomali uang)

Ikuti landing/rollback_c2_v3.php (fence terpadu +
quiescence terverifikasi, arsip generasi imutabel yang
bisa dipulihkan, kunci operator tunggal, hash + ekspor
streaming mode 0600 — rehearsal b44 15/15 + b44w 15/15,
bukti cutover b45 12/12):
1. Pasang fence (berkas C2_FENCE — SATU fence yang sama
   dengan hook HTTP; endpoint 503, worker melewati
   putaran) + hentikan cron worker. Transaksi berjalan
   dibiarkan DRAIN selesai (bukti b43 14/14).
2. Jalankan c2_rollback(): fence tercatat, snapshot,
   arsip c2arch_g<N>_*, ekspor SQL terverifikasi
   (sha256), renama atomik -> c2off_g<N>_*. Tidak ada
   arsip yang di-drop; jalan ulang melanjutkan fase.
3. Kembalikan berkas kode dari .bak Fase 1.
4. Verifikasi: halaman pembayaran normal; hitungan baris
   tabel lama sama dengan Fase 1 + transaksi nyata.
Restore memakai c2_restore(): preflight arsip sebelum
mutasi apa pun, swap atomik, snapshot harus identik.
