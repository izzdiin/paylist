# Audit54 — Matcher Paylist PENDING (staging warganet)

Tanggal: 14 Des 2026. Lingkungan: staging warganet laptopgrt2, container
`warganet-staging` :3110, DB `warganet_staging`. Produksi TIDAK disentuh
(hanya baca pola + hash). Data Sutarjo tidak disentuh, tidak ada settle
manual/replay. Status MVP tetap PARTIAL/RELEASE HOLD.

## Temuan pola

- Staging `paylist/paylist_match.php:100` kandidat hanya
  `status='UNPAID' AND kode_unik IS NOT NULL` — pola insiden persis.
- Produksi warganet (`stbjkt:/usr/local/app/garut/app-warganet/html`,
  baca-saja) pola sama di matcher inline `paylist/notify.php:136`
  (`status='UNPAID'`). Produksi BELUM punya `paylist_match.php`,
  `payment/kode_unik_alloc.php`, `paylist/c2_fence.php`,
  `paylist/effect_outbox.php` — berkas staging di bawah TIDAK bisa
  disalin begitu saja ke produksi (lihat bagian deploy).
- `paylist_apply.php`: klaim `status<>'PAID'` di dalam transaksi, tetapi
  ikatan kredit (idtrx/nama/layanan/tagihan/nama_mitra/masa) dari baca
  pra-transaksi; baris terkunci hanya divalidasi kode/dasar; status
  EXPIRED/CANCEL pun bisa dilunasi bila match mendahului; cabang top-up
  tanpa validasi kode/nominal.
- `payment/status-handler.php` (Midtrans): klaim PAID autocommit
  TERPISAH dari transaksi kredit (kredit gagal = PAID tanpa kredit,
  replay terblokir), ikatan/nominal dari baca pra-kunci.
- `payment/Tripay.php`: cek-lalu-bertindak tanpa transaksi/kunci,
  UPDATE PAID tanpa guard status atas semua baris ber-idtrx sama,
  nominal callback tidak divalidasi, saldo baca-tulis absolut.
- Alokator/checkout: kode baris PENDING tidak dihitung terpakai,
  bisa diterbitkan ulang menjadi kandidat ambigu.

## Perbaikan staging (7 berkas, mode 644, php -l bersih)

Backup sebelum ubah di luar webroot:
`laptopgrt2:/usr/local/app/app-warganet-staging/backup-audit54-20261214/`
(`*.bak-20261214-audit54` + hash-sebelum/sesudah.txt).

1. `paylist/paylist_match.php` — kandidat `status IN ('UNPAID','PENDING')`
   berkode unik; resolve-spent/force-match/manual-release/rematch-retry
   menerima UNPAID/PENDING. Status lain tetap bukan kandidat.
2. `paylist/paylist_apply.php` — baca ulang ikatan penuh di bawah kunci
   baris; hanya UNPAID/PENDING boleh klaim ke PAID; id_pelanggan/idtrx/
   layanan terkunci wajib cocok ikatan matcher; nominal harapan dari
   baris tersimpan; masa/nama/tagihan/bonus/efek dari baris terkunci.
   Cabang top-up sama + cek pemasukan_hotspot ganda.
3. `payment/status-handler.php` — satu transaksi: kunci payment,
   validasi gross terhadap tagihan tersimpan terkunci, cek pemasukan,
   klaim PAID, kredit pelanggan/topup/bonus commit/rollback bersama;
   WA/MikroTik sesudah commit; transisi non-lunas hanya dari
   UNPAID/PENDING. Override WA gateway localhost-saja untuk harness
   (`A54_WA_GATEWAY_URL`, pola Tripay A49; produksi tanpa env = sama).
4. `payment/Tripay.php` — cabang PAID satu transaksi: kunci baris
   terbaru FOR UPDATE, duplikat (PAID/pemasukan) idempoten, validasi
   `amount_received`/`total_amount` terhadap tagihan tersimpan, klaim
   per-id, kredit topup/bonus/pelanggan/pemasukan prepared + kunci
   mitra/pelanggan, WA/MikroTik sesudah commit. Non-lunas ter-scope
   baris terbaru + guard UNPAID/PENDING. Konstruktor memakai
   `global $conn` (include ganda lama memicu warning).
5. `payment/kode_unik_alloc.php` + `payment/checkout.php` — himpunan
   kode/nominal terpakai dan cek duplikat mencakup PENDING.
6. `paylist/notify.php` — dokumentasi kandidat UNPAID/PENDING saja.

Hash SHA-256 sebelum -> sesudah (staging = salinan final workspace):

| Berkas | Sebelum | Sesudah |
|---|---|---|
| paylist/notify.php | 410a4e37193417add95d3799da3c823714b86700a04db20406c500accaa0a6e5 | d1cc12df0970e7e7329a24d545217a6473dd7c1a4659becd1538747814ca555d |
| paylist/paylist_match.php | 45ea6a2f289522518671903494a2ef7433846bb5d0701d70b549a59eaa1cbbc4 | 3a8733d4bfbe9ab6ba3e3628cf147844d7b5a0cbfc40935bd9216e8982fad7fa |
| paylist/paylist_apply.php | 286b8d4a65b208850c54088d4e9924da86f2451527cbb8e7705b81d327ab5168 | d82fb7d67f75514fc237e378a6cf22a6353d4058dfcc845ed4b9d25d4280e0f2 |
| payment/status-handler.php | 0f45de12887dbe719bff1a12c9dd93b2043f6f6b8f5a97a13b49f09b16ad1b76 | ddaa6917c7af50f96fa63892621ae45aaa989a5bd4f21a1dc56e30f2f6231979 |
| payment/Tripay.php | 11613445ba17738fd3777654e0b29a4eb7cf7db1d9a703affb989e40590dd8bf | 2a91c0c6632d33dcc6366739c88e31d1595967c4be9f19186510fc0440544bec |
| payment/kode_unik_alloc.php | 8b98732eef53e7eb6ecdc8cd779af2f8b6ef71e7f3bcf40807e890807c3e8c08 | 109abac51904498636b91ffe87e983525e2aad0804bafa1ce375207bf037a04d |
| payment/checkout.php | 2ed5d3041590e7881e2622733c8eb74befc8466d621c48438e0041f1812bcf19 | b02599f701ba4c589b3bd044c8c8c6f44d166445da2623ba35eb09a7a199d254 |

Salinan final: `audit54-files/warganet/{paylist,payment}/` (7 berkas).

## Harness fixture sintetis staging (RUN A54081610856)

Antrean lama tidak di-flush (effect_outbox 0 -> 0; alert lama tidak
disentuh); hanya baris fixture dibersihkan sesudahnya (terverifikasi 0
sisa pelanggan/payment/log/pemasukan A54). Log 918/919/920 utuh
`logged`, applied_at NULL, amount NULL. Midtrans diuji menjalankan
berkas `status-handler.php` asli dengan stub Notification harness
(Notification asli memanggil API Midtrans atas transaction_id; stub
memverifikasi signature_key sha512 rumus Midtrans). Tripay diuji HTTP
asli ke `payment/callback.php` lewat server lokal staging, WA stub
127.0.0.1:9, router staging 127.0.0.1:9.

Hasil persis: **24 PASS, 0 FAIL**.

- PASS S1 insiden persis PENDING Rp150.000+fee1.050+kode9=151.059:
  matched+applied, PAID, pemasukan 1, masa 30, poin 10; apply ulang noop.
- PASS S2 UNPAID normal tetap lunas.
- PASS S3 QRIS settle PENDING lalu callback Midtrans settlement +
  Tripay PAID menyusul: duplicate, pemasukan tetap 1, masa/poin sekali.
- PASS S4 callback Midtrans pending (UNPAID->PENDING) lalu settlement
  VA, QRIS menyusul: logged, pemasukan 1.
- PASS S5 Tripay PAID settle, QRIS menyusul logged, Tripay duplikat
  duplicate, pemasukan 1.
- PASS S6 ambigu PENDING+UNPAID nominal sama: ambiguous 2 kandidat,
  tidak ada yang lunas; force-match operator berbukti ke baris PENDING
  lunas tepat satu.
- PASS S7 konkuren QRIS vs Midtrans 5 putaran: tiap putaran PAID,
  pemasukan 1, masa 30, poin 10 (kedua kanal pernah menang).
- PASS S8 konkuren QRIS vs Tripay 3 putaran: sama, tepat satu.
- PASS S9 nominal callback kurang (Midtrans gross, Tripay
  amount_received): ditolak, status tidak berubah, pemasukan 0.
- PASS S10 ikatan pelanggan berubah sesudah match: apply ditolak;
  EXPIRED sesudah match: apply ditolak.
- PASS S11 himpunan terpakai alokator mencakup kode+nominal PENDING.
  Alokator end-to-end BLOCKED: `deny-list snapshot basi`
  (fail-closed pra-ada di staging, bukan akibat patch ini) sehingga
  kode baru NULL; perlu sinkronisasi deny-list terpisah sebelum
  mengandalkan alokasi kode baru di staging.
- PASS S12 rematch log lama ke kandidat PENDING: matched+applied.
- PASS Z log 918 utuh; antrean lama tidak di-flush.

Regresi: php -l 7 berkas bersih; smoke HTTP staging notify GET 405,
root 302. UI tidak disentuh, simulasi browser tidak berlaku.

Catatan insiden harness: satu run awal mencetak stack trace yang memuat
kunci Tripay staging (argumen konstruktor callback.php) ke output alat.
Nilai tidak dicatat di bukti ini. Koordinator perlu menilai rotasi kunci
Tripay staging, terutama bila sama dengan produksi. Perbaikan konstruktor
di atas menghilangkan warning pemicunya, tetapi display_errors staging
tetap bisa membocorkan argumen pada fatal lain.

Residual: urutan kunci callback (payment->pelanggan) vs apply QRIS
(pelanggan->payment) masih bisa deadlock pada lomba persis; hasil tetap
tepat satu kredit (yang kalah rollback; apply QRIS retry deadlock,
callback provider retry/operator rematch). Menyamakan urutan kunci
adalah perbaikan lanjutan, bukan syarat kebenaran settlement.

## Deploy produksi warganet — PERINGATAN + langkah

Berkas staging final di `audit54-files/warganet/` siap sebagai sumber
perbaikan, tetapi TIDAK siap salin langsung ke produksi: produksi masih
matcher inline lama tanpa dependensi staging (paylist_match/c2_fence/
effect_outbox/kode_unik_alloc + tabel-tabelnya). Menyalin 7 berkas ini
saja akan mematahkan notify/apply produksi.

Pilihan koordinator (keputusan owner deploy produksi sudah ada;
jalur teknisnya yang harus dipilih):

A. Port minimal ke berkas produksi saat ini (disarankan untuk insiden):
   1. Backup .bak di luar webroot produksi untuk paylist/notify.php,
      paylist/paylist_apply.php, payment/status-handler.php,
      payment/Tripay.php, payment/checkout.php; catat hash sebelum.
      Hash produksi terbaca 14 Des: notify a7403af6…,
      paylist_apply dfebb8db…, status-handler 5ef7f579…,
      Tripay 633bccf1…, checkout c59250de… (verifikasi ulang saat deploy).
   2. notify.php:136 kandidat `status IN ('UNPAID','PENDING')`.
   3. paylist_apply.php produksi: klaim `status IN ('UNPAID','PENDING')`
      + baca ulang ikatan terkunci seperti patch staging.
   4. status-handler.php + Tripay.php produksi: pola satu-transaksi
      klaim+kredit + validasi nominal dari baris tersimpan seperti
      patch staging, disesuaikan struktur berkas produksi.
   5. checkout.php produksi: himpunan kode terpakai mencakup PENDING.
   6. php -l tiap berkas, mode 644, smoke: notify GET 405; checkout
      cek_status transaksi uji; satu callback VA pending->settlement
      terkendali; pindai ulang notifikasi GoPay insiden di HP g57 oleh
      owner, lalu verifikasi payment Sutarjo PAID + pemasukan tepat 1
      (tanpa settle manual/replay oleh agen).
B. Deploy bundle MVP staging utuh: hanya bila owner menyetujui rilis
   MVP terpisah (status kini PARTIAL/RELEASE HOLD) termasuk migrasi
   tabel + worker; bukan perbaikan insiden minimal.

Sesudah deploy jalur mana pun: pantau paylist_log kasus PENDING pertama,
pastikan matched+applied sekali dan callback VA susulan tidak menambah
pemasukan/masa/poin.
