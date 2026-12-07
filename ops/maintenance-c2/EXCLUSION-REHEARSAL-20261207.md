# Rehearsal Eksklusi Penulis RB-17 — 7 Des 2026 (kedua staging)

Menjawab tuntutan CPA45: eksklusi NYATA (bukan deteksi) selama
jendela pemeliharaan, dengan identitas pemeliharaan khusus dan
kontrol negatif reconnect / sesi berjalan / UPDATE sama-jumlah /
commit terlambat, diverifikasi dengan HASH ledger penuh.

Prosedur per instalasi (skrip exclusion_dev2.sh / exclusion_wg.sh;
log mentah /root/excl-dev2.log di stbjkt, /root/excl-wg.log di
laptopgrt2):
1. Snapshot SHOW GRANTS identitas aplikasi (dev2_stg / warganet_stg).
2. Identitas pemeliharaan khusus dibuat: c2_maint_stg@'%' (deV2) /
   c2_maint_wg@'172.%' (warganet), ALL hanya pada DB staging ybs;
   kata sandi acak tersimpan root-only di box (/root/c2-maint-*.txt,
   0600), tidak pernah keluar box.
3. Baseline hash (count+md5, 9 tabel: log, klaim, binding, watch,
   outbox, config, ledger) lewat identitas aplikasi.
4. Fence naik (notify 503 di kedua instalasi), cron worker dijeda.
5. Sesi lama dibuka: transaksi berisi satu tulisan belum commit.
6. Hak tulis identitas aplikasi DICABUT (tersisa SELECT pada DB
   staging ybs saja) + semua sesinya dibunuh (KILL processlist).
7. Kontrol negatif sebagai identitas aplikasi:
   - (a) koneksi baru INSERT -> DITOLAK (command denied) — keduanya.
   - (b) UPDATE sama-jumlah (SET enabled = enabled) -> DITOLAK —
     keduanya. (Kelas perubahan yang tak terdeteksi hitungan kini
     tidak dapat ditulis sama sekali selama jendela.)
   - (c) sesi lama: COMMIT GAGAL ("MySQL server has gone away"),
     baris holder 0 — tulisan tak ter-commit ROLLBACK — keduanya.
8. Hash selama jendela lewat identitas pemeliharaan: IDENTIK
   dengan baseline di kedua instalasi.
9. Pemulihan: grants dibangun ulang persis dari snapshot, cron
   kembali, fence turun (notify 401), tulis aplikasi diverifikasi
   pulih (insert+delete bersih, sisa baris uji 0).

Kejujuran cakupan: eksklusi ini prosedural per jendela
pemeliharaan (identitas + grants + fence + jeda layanan), bukan
jaminan kernel; I3 tetap DITURUNKAN (cek fence saat commit adalah
TOCTOU). Untuk pendaratan, runbook mewajibkan langkah 4–6 sebelum
RENAME dan langkah 9 sesudah verifikasi.

Residual mesin DB (CPA45): MariaDB di stbjkt = 10.5.28 — atomicity
crash RENAME TABLE hanya terjamin >= 10.6.1 (dokumentasi MariaDB),
jadi topologi parsial pasca-crash di tengah RENAME MUNGKIN terjadi
di instalasi v2New; mitigasinya adalah deteksi topologi +
karantina/disposisi fail-closed yang sudah ada, BUKAN klaim
atomicity. laptopgrt2 = MariaDB 11.8.9 (>= 10.6.1, atomicity
terjamin untuk engine yang didukung).

## Rehearsal v2 — 7 Des 2026 (jawaban gerbang bukti CPA46)

Skrip exclusion2.sh (Part A inventaris, Part B jendela +
siklus, Part C abort). Log mentah /root/excl2-{dev2,wg}.log
di masing-masing box.

- Hash SEMUA tabel adapter: deV2 13 tabel
  (5 C2/log + outbox + 7 ledger), warganet 14 tabel
  (6 paylist + 8 ledger) — count+md5 per tabel, identik
  sebelum vs sesudah siklus rollback/restore AKTUAL
  (rollback done -> restore idle, topologi live) yang
  dijalankan identitas pemeliharaan di dalam jendela.
- Inventaris penulis: seluruh identitas DB (deV2: 17
  identitas incl. admin@'%' bersama, c2_maint_stg,
  dev2_stg; warganet: 5 identitas) + layanan penulis
  (cron alert-worker, container staging/produksi,
  gateway WA) tercatat di log. Residual: 'admin'@'%'
  terinventaris tapi tidak dicabut (dipakai produksi).
- Part C abort: grants dipulihkan, fence + cron TIDAK
  disentuh — endpoint tetap 503, berkas fence tetap
  ada; penutupan fence + cron oleh langkah operator
  terpisah, endpoint kembali 401, tulis aplikasi
  terverifikasi pulih.
- Insiden ronde pertama v2: pemulihan grants memakai
  salinan tersanitasi -> kedua staging tertahan
  fence-naik + SELECT-only sampai diperbaiki manual
  (snapshot v1 + GRANT eksplisit); v2 diulang penuh
  sampai bersih. Aturan baru: berkas RAW pemulihan
  (0600, tidak pernah dicetak) terpisah dari salinan
  tersanitasi untuk log.

# Rehearsal v3 — 7 Des 2026 (CPA47, skrip exclusion3.sh;
# log /root/excl3-dev2.log di stbjkt, /root/excl3-wg.log
# di laptopgrt2)

Menjawab sisa RB-17 CPA47: bukti ketidakaktifan
admin@'%' bersama selama jendela tanpa mengubah izin
produksi, + probe visibilitas identitas pemeliharaan.
Perubahan atas v2:
- Poller aktivitas admin: loop latar tiap 5 dtk selama
  jendela (Part B dan Part C), mencatat sesi
  information_schema.processlist user='admin' yang
  menyentuh DB staging; dihentikan sebelum pemulihan
  grants / sebelum penutupan operator.
- Probe visibilitas di dalam maint-cycle.php:
  c2_table_exists identitas pemeliharaan = ya untuk
  tabel nyata, tidak untuk 'tabel_tidak_ada_xyz'
  (membuktikan identitas maint melihat topologi yang
  benar, bukan semua/nol).
- Verifikasi akhir: stat mode berkas RAW pemulihan
  (0600), kredensial temp + maint-cycle dibersihkan
  (di dalam container DAN di host).

Hasil kedua staging (deV2 13 tabel, warganet 14 tabel):
- Hash SEMUA tabel adapter IDENTIK sebelum vs sesudah
  siklus rollback/restore aktual oleh identitas
  pemeliharaan (rollback done -> restore idle,
  topologi live).
- Poller: 0 baris sesi admin menyentuh DB staging di
  kedua jendela (Part B dan Part C), kedua instalasi.
- Part C abort benar (fence tetap 503, penutupan
  operator terpisah, endpoint kembali 401, tulis
  aplikasi terverifikasi pulih).
- Berkas RAW pemulihan mode 600 di kedua box;
  kredensial temp bersih.

Residual yang diakui: 0 baris poller adalah bukti
ketidakaktifan SELAMA JENDELA yang disampel (interval
5 dtk), bukan bukti ketidakmampuan menulis di luar
jendela; admin@'%' bersama tetap berprivilege dan
pencabutan izinnya tetap butuh persetujuan pemilik
terpisah. Bila auditor menilai bukti ini tidak cukup,
eskalasi = HOLD.

Temuan kecil v3: salinan HOST /tmp/maint-cycle.php +
/tmp/.maintcred.php tertinggal sesudah run (skrip v3
awal hanya membersihkan salinan di dalam container);
keduanya dibersihkan manual di kedua box (tidak ada
kredensial tertanam — berkas membaca kata sandi dari
/root/c2-maint-*.txt saat jalan), dan skrip diperbaiki
agar membersihkan salinan host juga di akhir run.
