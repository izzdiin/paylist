# Audit54 — Deploy produksi matcher PENDING berkode unik (kedua billing)

Tanggal: 14 Des 2026, deploy ±08:23–08:25 WIB atas persetujuan eksplisit
owner 14 Des 08:00 WIB. Bukti staging: `audit54-warganet.md`
(harness 24/0) dan `audit54-dev2.md` (39/0 + regresi 503/0).
Tanpa settle manual, tanpa replay/kirim notify oleh agen, data payment
Sutarjo 1284 tidak diubah. Tanpa secret di bukti ini. Status MVP tetap
PARTIAL/RELEASE HOLD; deploy ini perbaikan insiden minimal, bukan rilis
bundle MVP.

## Warganet produksi (laptopgrt, container `warganet` :3100, PHP 7.4.33)

Produksi masih matcher inline lama tanpa `paylist_match.php` dsb, jadi
dilakukan PORT MINIMAL ke berkas produksi aktual (bukan salin staging):

1. `paylist/notify.php` — kandidat `status IN ('UNPAID','PENDING')`
   berkode unik.
2. `paylist/paylist_apply.php` — hanya UNPAID/PENDING berkode; ikatan
   pelanggan + nominal harapan dari baris tersimpan divalidasi awal dan
   diulang di bawah kunci baris (`FOR UPDATE`) di dalam transaksi;
   klaim atomik `UPDATE ... status IN ('UNPAID','PENDING')` cek
   affected_rows; kredit memakai nilai terkunci. Cabang top-up sama +
   cek `pemasukan_hotspot` ganda + kunci mitra.
3. `payment/status-handler.php` (Midtrans) — jalur PAID satu transaksi:
   kunci payment, status harus UNPAID/PENDING (PAID = duplikat keluar,
   final ditolak), gross divalidasi terhadap tagihan terkunci, cek
   pemasukan/pemasukan_hotspot ganda, klaim atomik IN, kredit
   pelanggan/topup/bonus commit bersama; WA/MikroTik sesudah commit.
   Non-lunas hanya dari UNPAID/PENDING.
4. `payment/Tripay.php` — pola staging teruji diadaptasi ke struktur
   produksi: callback PAID satu transaksi, kunci baris terbaru
   `FOR UPDATE`, duplikat (PAID/pemasukan) idempoten, status final
   ditolak, `amount_received`/`total_amount` divalidasi terhadap
   tagihan tersimpan, klaim per-id IN, kredit prepared + kunci
   mitra/pelanggan, WA/MikroTik sesudah commit; non-lunas baris terbaru
   + guard UNPAID/PENDING; signature `hash_equals`. Konstruktor
   produksi dipertahankan; URL WA produksi tetap (tanpa override env).
5. `payment/checkout.php` — cek duplikat kode mencakup PENDING
   (hasil port identik hash final staging).
6. `payment/kode_unik_alloc.php` — himpunan kode/nominal terpakai
   mencakup pemegang PENDING.

Hash SHA-256 sebelum -> sesudah (terverifikasi di server sebelum dan
sesudah pasang; mode akhir 644 `warganet:warganet` semua):

| Berkas | Sebelum | Sesudah |
|---|---|---|
| paylist/notify.php | a7403af61bf9f53f2b14b980d62795b407588df389a8f566306067ac16d7a1a0 | e2e0f4eefbf663148cb8571ba6cbb04ebd6998bcc91d690c67bda53f247f8f4e |
| paylist/paylist_apply.php | dfebb8db583ada95762c023be0657805bb881c9e1ce5a703ae8acad727dd14dd | 045ede4a049aae5d39a7470cbf2ef1fdf5652c229270a3b4f6f0fa4cb5592d8d |
| payment/status-handler.php | 5ef7f57902a04ba3fb10e0f67acf04398ece1eb0a56492548c24a8bb379ca499 | bce5d80958d01294b33c80cd7aacdd279dc5cd961b59cff566bf2ee8985826d6 |
| payment/Tripay.php | ffdcc0a95d97cd7e9c209ad11efddcffcdccc5b0e57cd88045ab0321b52afffb | 09898a5581ed9232335268aaa90144b42ce0bfe1056fb16ccb2ad202adbdf0ee |
| payment/checkout.php | 2ed5d3041590e7881e2622733c8eb74befc8466d621c48438e0041f1812bcf19 | b02599f701ba4c589b3bd044c8c8c6f44d166445da2623ba35eb09a7a199d254 |
| payment/kode_unik_alloc.php | 5a2167e7cb26ee1234e1fd3cb2452ef3fa522ca6f6c17534a288720164f1dfad | f3549712952421312d887a4888a4777943a5a7aad3630f4b341f5d01d8791a3e |

Catatan: hash Tripay/checkout produksi laptopgrt berbeda dari salinan
garut di stbjkt yang dibaca audit staging (Tripay garut 633bccf1…,
checkout garut c59250de…); port dibuat dari berkas laptopgrt aktual.
Salinan garut di stbjkt TIDAK diubah (bukan host produksi menurut
tugas; perlu keputusan sinkronisasi terpisah bila salinan itu dipakai).

Backup di luar webroot:
`laptopgrt:/usr/local/app/app-warganet-backups/audit54-20261214/`
(`paylist/*.bak-audit54-20261214`, `payment/*.bak-audit54-20261214`,
`hash-sebelum.txt`, `hash-sesudah.txt`, `rollback.sh` siap jalan).
Salinan final terdeploy: `audit54-files/prod-warganet/`.

Uji sebelum deploy: diff review semua berkas; `php -l` 6 berkas bersih
di container produksi PHP 7.4.33 (salinan /tmp, sebelum pasang) dan
ulang sesudah pasang pada jalur terdeploy. Harness fixture sintetis
berkas port `paylist_apply.php` di staging warganet laptopgrt2:
**13 PASS / 0 FAIL** — kandidat lama tidak menemukan PENDING, kandidat
port menemukan, apply PENDING Rp151.059 lunas sekali (PAID, pemasukan
1, masa +30), apply ulang noop, klaim ulang affected 0, EXPIRED
ditolak, nominal salah ditolak, ikatan berubah ditolak, fixture bersih
0 sisa, log 918/919/920 utuh `logged` applied_at NULL. WA fixture
gagal konek dari staging (tidak terkirim). Callback Midtrans/Tripay
berkas port TIDAK diuji end-to-end live (pola staging 24/0 + lint +
diff); settlement callback produksi berikutnya perlu dipantau.

Smoke sesudah deploy (08:24 WIB, sama dengan baseline sebelum):
root 302 -> /login.php; login 200; member 302 -> /member/login.php;
notify GET 405 `method_not_allowed`; notify POST tanpa secret 401
`unauthorized`; checkout `cek_status` idtrx fiktif 200 "Transaksi
tidak ditemukan."; callback GET 200 (signature tidak valid, berkas
Tripay terparse web). OPcache: `validate_timestamps` default aktif,
revalidate 2 dtk — berkas baru terbaca web tanpa reset manual. Log
container sesudah deploy: tidak ada error/fatal/warning baru.

Status Sutarjo sesudah deploy (read-only 08:25 WIB): payment 1284
tetap **PENDING**, tagihan 150000, kode_unik 9, metode bank_transfer,
pemasukan untuk idtrx-nya 0. Menunggu pindai ulang notifikasi aktif
HP g57 oleh owner; sesudah itu verifikasi matched+applied sekali dan
callback VA susulan tidak menambah pemasukan/masa/poin.

## v2New produksi (stbjkt, container `v2New` :4660, PHP 8.4.27)

Hash produksi TIDAK sama dengan hash-sebelum staging deV2
(match produksi 40b888f7… vs staging-sebelum ceedfaf6…; apply produksi
9b1a2eda… vs 2786a2a9…), jadi dilakukan PORT MINIMAL, bukan salin
berkas final staging:

1. `bayarQR/qris_match.php` — kandidat `status IN ('UNPAID','PENDING')`
   berkode unik; cek duplikat legacy dan himpunan terpakai alokator
   mencakup pemegang PENDING. Rumus nominal tidak berubah.
2. `bayarQR/qris_apply.php` — cek awal UNPAID/PENDING + ikatan
   pelanggan; di dalam transaksi baca ulang binding + nominal harapan
   dari baris proforma tersimpan di bawah kunci (`FOR UPDATE`), kredit
   memakai nilai terkunci; klaim atomik
   `UPDATE ... status IN ('UNPAID','PENDING')` wajib affected_rows=1
   (sudah ada, dipertahankan).

Handler callback produksi diperiksa: tidak ada `status-handler.php`
Midtrans; `payment/callback.php` -> `Tripay::callBack` legacy mati
(koneksi DB `bs`, tabel `trx`, hanya UPDATE status tabel itu, tanpa
kredit proforma/pelanggan). Jadi tidak ada handler hidup yang
mengkredit berdasar `payment.status` saja; titik serialisasi lintas
kanal adalah klaim atomik proforma di atas. Callback legacy tidak
diubah (di luar cakupan; menghidupkannya butuh perbaikan tersendiri).

Hash SHA-256 sebelum -> sesudah (mode akhir 644 `www-data:www-data`;
qris_apply sebelumnya root:root):

| Berkas | Sebelum | Sesudah |
|---|---|---|
| bayarQR/qris_match.php | 40b888f75d6a74954078dc647d1254a772fdabfb7977f4dc66309165a920a60b | fa6db9794b1cc2785593eb8e08aedd51ad6913b7251304e54181ca615a293378 |
| bayarQR/qris_apply.php | 9b1a2edaead8f32d0007b9bc1e7d92839a1cb2bb3c38c44a6e33d6b76a5731e5 | 1398e54c79315a79139e2b2b699ca025b0ad5482073a80f2a837d033d501fed9 |

Backup di luar webroot:
`stbjkt:/usr/local/app/v2New-backups/audit54-20261214/`
(`bayarQR/*.bak-audit54-20261214`, `hash-sebelum.txt`,
`hash-sesudah.txt`, `rollback.sh`). Salinan final:
`audit54-files/prod-v2new/`. `php -l` bersih sebelum (salinan /tmp)
dan sesudah pasang. Tanpa migrasi DB.

Smoke sesudah deploy (08:24 WIB, sama dengan baseline): root 302 ->
/login.php; login 200; member 302 -> /member/login.php; notify GET
405; notify POST tanpa secret 401; bayar.php 200. Hitungan read-only
tidak berubah: proforma berkode PAID 29 / UNPAID 4 (tidak ada PENDING
berkode), qris_notif_log logged 5786 / matched 20. Log container:
tidak ada fatal/parse/warning baru. OPcache validate_timestamps
default aktif.

## Residual / NOT RUN

- Pindai ulang notifikasi Sutarjo oleh owner: NOT RUN (menunggu
  owner). Verifikasi sesudahnya: payment 1284 PAID, pemasukan tepat 1.
- Settlement callback Midtrans/Tripay produksi pertama sesudah deploy:
  NOT RUN, pantau log + pemasukan/masa/poin tepat sekali.
- Salinan garut app-warganet di stbjkt tidak disinkronkan.
- Rotasi kunci Tripay staging (insiden stack trace harness staging,
  lihat audit54-warganet.md): keputusan koordinator/owner, terutama
  bila sama dengan produksi.
- Urutan kunci apply QRIS vs callback bisa deadlock pada lomba persis
  (yang kalah rollback; tepat satu kredit) — perbaikan lanjutan.
- Merge/pilot/capture MVP: tidak diotorisasi, tidak dilakukan.
