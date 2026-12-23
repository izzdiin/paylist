# Runbook rekonsiliasi manual — keputusan owner 12 Des 2026 poin 2 & 4

Berlaku untuk jalur manual kanonis kedua billing (deV2
`finance/in.php`, warganet `finance/manual_in.php`) sejak Audit40
staging. Produksi mengikuti sesudah paket produksi disetujui owner
terpisah.

## Tanggal pencatatan (poin 2)

- Tanggal pembayaran manual = **tanggal server zona Asia/Jakarta**
  (WIB), ditetapkan eksplisit di kode (`DateTimeZone('Asia/Jakarta')`),
  bukan timezone container/DB. Tanggal kiriman klien, termasuk
  backdate, diabaikan.
- **Catat terlambat tercatat tanggal pencatatan**, bukan tanggal
  terima uang. Contoh: tunai diterima Senin, baru dicatat Rabu —
  ledger bertanggal Rabu. Rekonsiliasi harian/bulanan membaca
  tanggal pencatatan ini apa adanya; selisih dengan tanggal terima
  dijelaskan dari bukti terima di luar sistem, bukan dengan mengubah
  tanggal ledger.
- Konsekuensi jendela ledger manual 7 hari dihitung dari tanggal
  pencatatan WIB ini.

## Manual sesudah auto < 10 menit: 409 tanpa override (poin 4)

- Pencatatan manual dalam 600 detik sesudah klaim jalur lain
  (otomatis/manual) atas nominal harapan yang sama ditolak **409**
  sebagai dugaan pencatatan ganda pembayaran yang sama.
- **Tidak ada jalur override**: tidak ada field, parameter, tombol,
  atau peran yang melewati 409 ini. Mengirim `override`/`force`
  tidak berpengaruh.
- Pembayaran sah kedua (memang uang berbeda) dipulihkan lewat
  **rekonsiliasi manual berbukti**: baris event tertahan dilepas
  operator dengan referensi bukti independen yang terikat atomik
  (lepas manual berbukti di antrean Perlu Tindakan), atau pencatatan
  manual diulang sesudah lewat 10 menit sesudah memeriksa
  ledger/log. Bukti yang sama tidak bisa dipakai ulang.
- Frekuensi rekonsiliasi tetap keputusan owner 2 Des: harian selama
  pilot, bulanan sesudahnya.
