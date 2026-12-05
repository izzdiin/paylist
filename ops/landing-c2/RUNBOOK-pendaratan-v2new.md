# RUNBOOK — Pendaratan C2 Fase 1 (v2New produksi)

Checklist eksekusi mekanis. Prasyarat mutlak: penilaian
auditor atas Consolidated Pre-Pilot Audit sudah turun DAN
owner memberi persetujuan pendaratan terpisah. Tanpa dua
itu, runbook ini tidak dijalankan.

Jendela: di luar jam sibuk pembayaran. Alert mulai
NONAKTIF. Verifikasi = harness fungsi saja (keputusan
owner 1 Des) — tanpa pembayaran uji nyata.

## Fase 0 — Verifikasi selisih final (baca-saja)

- [ ] Probe skema produksi: 5 tabel C2 belum ada; 5 kolom
      + idx_receipt_ref belum ada di qris_notif_log
      (skrip probe baca-saja; hasil dicatat).
- [ ] md5 berkas matcher produksi dicatat (keadaan awal).
- [ ] Preflight di STAGING LOLOS pada hari yang sama.

## Fase 1 — Backup (di luar webroot)

- [ ] mkdir /usr/local/app/v2New-backups/<tgl>-c2-landing/
- [ ] Salin berkas yang akan diganti (bayarQR/*.php yang
      berubah) sebagai .bak ke direktori itu.
- [ ] mysqldump qris_notif_log + proforma + pelanggan
      (struktur + data) ke direktori itu; verifikasi
      ukuran berkas > 0 dan dump selesai.
- [ ] Catat hitungan baris awal: qris_notif_log,
      proforma UNPAID/PAID, pemasukan hari berjalan.

## Fase 2 — Migrasi skema

- [ ] Jalankan landing/migrasi_c2_v2new.php ke webroot
      produksi. Semua langkah harus BUAT/TAMBAH (bukan
      SKIP tak terduga). Jalankan SEKALI lagi: semua SKIP
      (idempoten).
- [ ] Verifikasi: 5 tabel ada, 5 kolom + indeks ada,
      qris_alert_config 1 baris enabled=0.

## Fase 3 — Preflight (gerbang keras)

- [ ] Jalankan landing/preflight_c2.php ke webroot
      produksi. Wajib LOLOS rc 0. Bila DITOLAK: berhenti,
      jangan lanjutkan kode; skema aditif boleh dibiarkan
      (tidak dipakai kode lama) dan dilaporkan.

## Fase 4 — Kode

- [ ] Pasang berkas C2 dari paket repo (ops/provenans-c2
      @ commit yang dinilai auditor) ke webroot produksi;
      php -l setiap berkas; chmod 644.
- [ ] Pasang cron alert worker produksi (interval 5 mnt)
      — config masih enabled=0 sehingga worker tidak
      mengirim apa pun.
- [ ] Smoke baca-saja: halaman pembayaran pelanggan
      tampil normal (HTTP 200/302 seperti biasa).

## Fase 5 — Verifikasi fungsi (harness, kontak fixture kosong)

- [ ] Harness fungsi inti di produksi (transaksi uji
      internal, di-rollback): match, resolve, force,
      bind — pola harness staging, WAJIB memakai fixture
      berkontak kosong (aturan insiden 5 Des).
- [ ] Cek tidak ada baris fixture tertinggal.
- [ ] Bandingkan hitungan baris dengan Fase 1: selisih
      hanya dari transaksi nyata pelanggan.

## Fase 6 — Masa pantau

- [ ] Rekonsiliasi merchant HARIAN mulai hari pendaratan
      (keputusan owner 2 Des).
- [ ] Alert tetap nonaktif; aktivasi = keputusan owner
      terpisah sesudah masa pantau.
- [ ] Laporan harian singkat ke owner selama 3 hari
      pertama: jumlah matched/ambiguous/spent + anomali.

## Rollback (bila gerbang mana pun gagal / anomali uang)

Ikuti landing/rollback_c2.php (write-fenced):
1. Pasang fence (endpoint 503) + hentikan cron worker.
2. Arsip c2arch_* + ekspor file ke direktori backup
   Fase 1.
3. Renama tabel live -> c2arch_live_* (TIDAK di-drop).
4. Kembalikan berkas kode dari .bak Fase 1.
5. Verifikasi: halaman pembayaran normal; hitungan baris
   tabel lama sama dengan Fase 1 + transaksi nyata.
Restore/replay mengikuti prosedur yang sama dengan
rehearsal b41 (13/13).
