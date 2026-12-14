# Audit55 — Kandidat EXPIRED berkode unik + duplikat dedupe rematch (staging warganet)

Tanggal: 14 Des 2026. Lingkungan: staging warganet laptopgrt2, container
`warganet-staging` :3110, DB `warganet_staging`. Produksi TIDAK
disentuh. Payment produksi 1284 (Sutarjo, Rp151.059,
UNPAID→PENDING→EXPIRED, paylist_log 3866 `logged`) tidak
di-settle/replay/diubah oleh pekerjaan ini. Log 918/919/920
dilestarikan `logged`, `applied_at` NULL, amount NULL. Tanpa secret
di bukti ini. Status MVP tetap PARTIAL/RELEASE HOLD.

Keputusan owner yang dijalankan: kandidat
UNPAID+PENDING+EXPIRED berkode unik; duplikat `dedupe_key` atas
baris `logged` menjalankan rematch; duplikat `matched` idempoten
tanpa kredit kedua; EXPIRED tanpa kode/ambigu tidak settle; klaim
atomik lintas kanal tetap.

## Reproduksi sebelum patch (fixture sintetis, RUN A55084350657)

Urutan insiden persis: payment fixture UNPAID tagihan Rp150.000
kode unik 9 (nominal Rp151.059) → PENDING → notifikasi tercatat
`logged` → EXPIRED → pindai ulang duplikat.

Hasil: **6 PASS, 0 FAIL** untuk pembuktian celah — kandidat
EXPIRED berkode = 0 di matcher audit54, duplikat dedupe ditelan
`notify.php` (matcher hanya jalan saat insert baru), payment tetap
EXPIRED, pemasukan 0, masa 0. Fixture bersih 0 sisa, antrean lama
tidak berubah (effect 0→0, alert 38→38), 918/919/920 utuh.

## Perbaikan staging (5 berkas, mode 644, php -l bersih)

Backup sebelum ubah di luar webroot:
`laptopgrt2:/usr/local/app/app-warganet-staging/backup-audit55-20261214/`
(`{paylist,payment}/*.bak-20261214-audit55`, `hash-sebelum.txt`,
`hash-sesudah.txt`, `rollback.sh`). Hash sebelum diverifikasi cocok
baseline final audit54 sebelum menimpa; owner berkas dipertahankan
(notify/checkout root, tiga lainnya www-data).

1. `paylist/paylist_match.php`
   - Kandidat `status IN ('UNPAID','PENDING','EXPIRED') AND
     kode_unik IS NOT NULL`. EXPIRED tanpa kode tetap bukan
     kandidat; PAID/CANCEL/DENY/FAILED/REFUND/Unknown tetap bukan
     kandidat. Tanpa batas umur EXPIRED sesuai keputusan owner.
   - Gerbang rematch-retry, resolve-spent, force-match, dan
     pelepasan manual menerima EXPIRED berkode (force-match tetap
     wajib bukti operator dan tujuan wajib kandidat nominal itu).
   - Fungsi baru `paylist_duplicate_notification()`: duplikat
     dedupe atas baris `logged` belum diterapkan + bukan spent
     menjalankan `paylist_rematch_log()` (kunci baris log
     FOR UPDATE, matcher bersama, stempel
     `rematched_by='dedupe-duplicate'`, apply klaim atomik) —
     semua penjaga matcher (repost/spent/D20/A37/ledger
     manual/ambigu) tetap berlaku, tidak ada jalur uang baru.
     Duplikat `matched` belum diterapkan ikut rematch (retry
     pelunasan sekali; kalah klaim = loser C3, tidak pernah kredit
     kedua). Duplikat `matched` sudah diterapkan idempoten murni
     (tanpa stempel/apply/kredit kedua). Duplikat `ambiguous`/
     spent tetap keputusan operator. Nominal kiriman beda/kosong
     atau type bukan payment tidak memicu rematch.
2. `paylist/paylist_apply.php` — validasi status terkunci + klaim
   atomik `UPDATE ... status IN ('UNPAID','PENDING','EXPIRED')`
   affected_rows=1 di cabang pelanggan dan top-up; ikatan
   pelanggan/idtrx/layanan/kode/nominal tetap dibaca ulang dari
   baris terkunci (audit54).
3. `paylist/notify.php` — blok duplikat tidak lagi hanya
   mengembalikan status tersimpan; memanggil
   `paylist_duplicate_notification()` dan mengembalikan status
   akhir (+ `rematch:true` bila rematch jalan) agar app berantai
   tetap tahu pembayaran sudah diputuskan di sini.
4. `payment/kode_unik_alloc.php` — himpunan kode/nominal terpakai
   mencakup EXPIRED berkode, agar nominal kandidat EXPIRED tidak
   diterbitkan ulang menjadi ambigu.
5. `payment/checkout.php` — cek duplikat kode mencakup EXPIRED
   berkode yang lebih tua.

Callback Midtrans/Tripay tidak diubah: klaim PAID-nya sudah
`status <> 'PAID'` di bawah kunci baris dalam satu transaksi
kredit (audit54), jadi settlement callback atas baris EXPIRED
sudah mungkin sebelumnya dan tetap berlomba atomik melawan klaim
QRIS di atas — tepat satu kredit.

Hash SHA-256 sebelum → sesudah (staging = salinan final workspace
`audit55/warganet/{paylist,payment}/`):

| Berkas | Sebelum | Sesudah |
|---|---|---|
| paylist/notify.php | d1cc12df0970e7e7329a24d545217a6473dd7c1a4659becd1538747814ca555d | 5fa5302d685b61653308c65e8029afcd6d0423459e26e8d2be85e70e4c824dc7 |
| paylist/paylist_match.php | 3a8733d4bfbe9ab6ba3e3628cf147844d7b5a0cbfc40935bd9216e8982fad7fa | 0aa4a38523492e20ab37e79228e9b7c67cbe4ae80ac8b9c9f098e1c95430cce1 |
| paylist/paylist_apply.php | d82fb7d67f75514fc237e378a6cf22a6353d4058dfcc845ed4b9d25d4280e0f2 | 018435a8cd4f9b3fe8a7edcadbe596ecf2476877398a81854f720efa2272a1ec |
| payment/kode_unik_alloc.php | 109abac51904498636b91ffe87e983525e2aad0804bafa1ce375207bf037a04d | 00e1c93c40b21b2f86f8ca347648cac33496a69613523425a8beb64bfeb2e1e7 |
| payment/checkout.php | b02599f701ba4c589b3bd044c8c8c6f44d166445da2623ba35eb09a7a199d254 | 34afc320ce0638697f3f539f849926f20d9d382faf230c47729e848cddcb94ee |

Harness: `audit55/harness/a55-harness.php`
(SHA-256 c5ee4716b957d633514069f08713c80f8dc1ea3974ce95d403a5837a02288e2a).

## Harness fixture sintetis staging (RUN A55084831132)

Fungsi matcher/apply/duplikat dipanggil langsung di container
(secret notify tidak dipakai/ditampilkan); jalur HTTP diuji smoke
terpisah di bawah. Antrean lama tidak di-flush (effect 0→0, alert
38→38); hanya baris fixture dibersihkan (terverifikasi 0 sisa
pelanggan/payment/log). Hasil persis: **24 PASS, 0 FAIL**.

- PASS S1 insiden persis UNPAID→PENDING→log `logged`→EXPIRED lalu
  pindai ulang duplikat Rp151.059: rematch matched+apply ok, PAID,
  pemasukan 1, masa 30, poin 10, stempel `dedupe-duplicate`.
- PASS S1b duplikat matched sesudahnya idempoten: pemasukan tetap
  1, masa/poin sekali, rematch_count tidak bertambah.
- PASS S2 EXPIRED berkode jalur insert baru lunas sekali, apply
  ulang noop.
- PASS S3 EXPIRED tanpa kode: insert + duplikat tetap `logged`,
  tidak settle, pemasukan 0.
- PASS S4 ambigu EXPIRED+UNPAID nominal sama: ambiguous 2
  kandidat, tidak ada yang lunas, duplikat tetap ambigu;
  force-match operator berbukti ke baris EXPIRED lunas tepat satu,
  baris UNPAID utuh.
- PASS S5 duplikat nominal beda tidak rematch (tetap EXPIRED);
  duplikat nominal benar settle sekali.
- PASS S6 duplikat matched-belum-applied settle sekali, duplikat
  berikutnya idempoten.
- PASS S7 CANCEL berkode bukan kandidat, tidak settle.
- PASS S8 regresi UNPAID dan PENDING berkode lunas sekali
  (masing-masing masa 30, poin 10, pemasukan 1).
- PASS S9/S9b statis: himpunan terpakai alokator + cek duplikat
  checkout mencakup EXPIRED.
- PASS S10 konkuren duplikat x2 atas logged EXPIRED: tepat satu
  kredit (satu apply ok, satu skip; pemasukan 1, masa 30, poin 10).
- PASS S11 konkuren duplikat-QRIS vs klaim callback 3 putaran
  EXPIRED: tepat satu tiap putaran (callback menang 3/3 pada run
  final). Worker callback adalah simulasi predikat klaim
  status-handler audit54 persis (kunci payment FOR UPDATE, PAID =
  duplikat, klaim `status<>'PAID'`, kredit satu transaksi), bukan
  handler Midtrans asli — dinyatakan apa adanya.
- PASS S11b konkuren arah sebaliknya (callback ditunda 200 ms):
  QRIS duplikat menang, klaim callback duplikat, tepat satu.
- PASS S12 callback settlement menyusul sesudah QRIS settle
  EXPIRED: duplikat, tanpa kredit kedua.
- PASS S13 top-up EXPIRED berkode via duplikat logged settle
  sekali (saldo mitra +tagihan sekali, pemasukan_hotspot 1),
  duplikat berikutnya idempoten.
- PASS Z fixture bersih, antrean lama utuh, 918/919/920 utuh.

Regresi/smoke: php -l 5 berkas bersih sebelum dan sesudah deploy;
HTTP staging root 302, notify GET 405, notify POST tanpa secret
401; log container 10 menit terakhir tanpa fatal/parse error.
UI tidak disentuh, simulasi browser tidak berlaku.

## NOT RUN / BLOCKED

- HTTP notify terautentikasi end-to-end (insert + duplikat lewat
  secret asli): NOT RUN — secret tidak dipakai/ditampilkan;
  fungsi duplikat yang dipanggil notify diuji langsung, smoke
  405/401 di atas.
- Handler callback Midtrans/Tripay asli: NOT RUN pada audit55
  (simulasi predikat klaim saja; handler asli teruji audit54
  24/0 dan tidak diubah di sini).
- Alokator kode baru end-to-end: NOT RUN/BLOCKED deny-list
  snapshot staging basi (fail-closed pra-ada sejak audit54, bukan
  akibat patch ini); himpunan terpakai EXPIRED hanya terverifikasi
  statis (S9/S9b).

## Residual

- EXPIRED berkode tanpa batas umur: baris EXPIRED lama tetap
  kandidat selamanya dan kode/nominalnya terpegang di alokator.
  Akibat yang disadari: nominal sama dengan baris EXPIRED lama
  menjadi ambigu (tidak auto-settle, operator force-match), dan
  pool kode unik menyusut seiring EXPIRED berkode menumpuk.
  Keputusan retensi/pensiun kode EXPIRED lama (mis. tombstone
  sesudah umur tertentu) belum ada — perlu keputusan owner
  terpisah sebelum pool terasa sempit. Staging saat ini EXPIRED
  berkode = 0 di luar fixture.
- Urutan kunci apply QRIS (pelanggan→payment) vs callback
  (payment→pelanggan) masih bisa deadlock pada lomba persis
  (residual audit54, tidak berubah): yang kalah rollback, tepat
  satu kredit tetap terjaga; apply QRIS retry deadlock maks 3x,
  callback mengandalkan retry provider/pindai ulang duplikat.
- Produksi belum berubah oleh pekerjaan ini. Port ke produksi
  warganet (matcher inline lama, lihat audit54) + pindai ulang
  notifikasi Sutarjo oleh owner di HP g57 adalah langkah terpisah
  dengan otorisasi deploy tersendiri; sesudahnya verifikasi payment
  1284 PAID + pemasukan tepat 1. Tanpa settle manual/replay oleh
  agen.
