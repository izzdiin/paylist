**Prosedur rekonsiliasi — storage gagal total (audit 08, MVP-01).**

Dokumen ini adalah prosedur eksplisit yang diminta audit 08: apa yang terjadi bila
penyimpanan lokal (SharedPreferences) gagal total, dan bagaimana operator
merekonsiliasi pembayaran yang mungkin hilang. **Tidak ada jaminan zero-loss
saat storage gagal total** — residual ini diungkap, bukan disembunyikan.

### 1. Keadaan yang bisa terjadi

| Keadaan | Arti | Bukti yang terlihat |
|---|---|---|
| Admission di buffer pending (durable) | Tulis antrean gagal, tapi admission tersimpan di kunci `pending_admissions` (terpisah dari antrean). Selamat dari proses mati. Drain mengembalikannya ke antrean begitu storage pulih. | `lastFailure`: "admission gagal — disimpan di buffer pending (durable)…"; log lokal baris yang sama. |
| Admission HANYA di memori proses (volatile) | Tulis antrean gagal DAN tulis buffer durable gagal. Item hanya ada di `pendingMemory` (memori proses). **Hilang bila proses mati sebelum ada capture durable.** | `lastFailure`: "admission gagal + buffer durable gagal — item HANYA di memori proses (volatile): \<dedupe_key/qkey\>"; log lokal baris yang sama. |
| Removal/prune buffer gagal | Commit penghapusan/prune buffer gagal — salinan buffer yang basi tetap ada. Invarian buffer ∩ antrean = ∅ belum terjamin. Drain memeriksa antrean lagi sebelum enqueue, jadi tidak ada duplikat — tapi kegagalan harus terlihat. | `lastFailure`: "gagal menghapus/prune buffer pending (tulis durable gagal)…"; log lokal. |
| Flush ditunda (tulis antrean gagal) | `recoverQueue()` gagal — flush berhenti tanpa jaringan, tanpa buang apa pun. Capture yang belum di-ACK tetap di memori (sumbernya mengirim ulang; sesudah notifikasi di-dismiss pun tidak ada yang dihapus diam-diam). | `lastFailure`: "tulis antrean gagal; keadaan durable terakhir: N item (tidak ada yang dibuang)". |

### 2. Yang TIDAK dijamin

- Bila proses mati saat admission hanya ada di memori proses (volatile), admission
  itu hilang dari app. Tidak ada redelivery yang dijamin dari sisi app — sumber
  notifikasi (aplikasi merchant) tidak mengirim ulang notifikasi yang sudah
  di-dismiss, dan pindai ulang hanya menemukan notifikasi yang masih aktif.
- Bila storage gagal total dan tidak pulih, antrean tidak bisa diproses sampai
  storage pulih. App tidak membuang apa pun dan tidak mengirim apa pun dalam
  keadaan ini (fail-closed).

### 3. Prosedur rekonsiliasi manual (operator)

Lakukan bila `lastFailure` / log menunjukkan admission volatile, atau bila ada
kecurigaan pembayaran hilang sesudah storage gagal:

1. **Catat identitasnya.** Dari `lastFailure` / log lokal, catat `dedupe_key`
   (bila ada) atau `qkey`, dan nominalnya. Identitas ini aman-privasi
   (tidak memuat title/text notifikasi).
2. **Periksa backend.** Di staging/produksi yang bersangkutan, periksa
   `paylist_log` (warganet) / `qris_notif_log` (deV2) untuk nominal +
   `dedupe_key` tersebut, dan tabel `payment`/`proforma` untuk proforma
   yang cocok (kode_unik + nominal yang diharapkan).
3. **Tentukan hasilnya:**
   - Bila backend sudah mencatat `matched` dan proforma PAID → pembayaran
     sudah lunas (tidak ada yang hilang; app hanya kehilangan jejak lokalnya).
   - Bila backend mencatat `logged`/`ambiguous` tapi proforma masih UNPAID →
     ikuti runbook rekonsiliasi manual (E2E-14): verifikasi ke merchant
     (mutasi/riwayat transaksi) lalu tindak lanjuti sesuai keputusan owner.
   - Bila backend TIDAK punya jejak sama sekali → pembayaran tidak pernah
     sampai ke server (capture hilang sebelum POST). Periksa mutasi merchant;
     bila uang memang masuk, buat proforma/pelunasan manual sesuai prosedur
     billing (keputusan owner, bukan otomatis).
4. **Bersihkan keadaan app.** Sesudah storage pulih, pastikan drain berjalan
   (flush berikutnya) dan `lastFailure` bersih. Bila admission volatile sudah
   direkonsiliasi manual, tidak ada lagi yang perlu dipulihkan dari app.

### 4. Pemicu pemulihan (bounded)

- Enqueue yang gagal menjadwalkan satu flush (trigger pemulihan terbatas) —
  drain mencoba lagi begitu storage pulih. Flush aman saat storage masih gagal
  (berhenti tanpa jaringan, tanpa buang).
- Bila storage tidak pulih-pulih, jangan memaksa: app tetap fail-closed dan
  menunggu. Perbaiki storage-nya (ruang disk, izin file, restart HP) lalu
  biarkan flush berikutnya memulihkan.
