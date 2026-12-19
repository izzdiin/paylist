# Audit55 — Deploy produksi kandidat EXPIRED berkode unik + rematch duplikat logged (kedua billing)

Tanggal: 14 Des 2026, deploy ±08:58–08:59 WIB atas persetujuan eksplisit
owner 14 Des 08:39 WIB. Bukti staging: `audit55-warganet.md`
(harness 24/0) dan `audit55-dev2.md` (43/0 + regresi 503/0). Tanpa
settle manual, tanpa replay/kirim notify oleh agen, payment Sutarjo
1284 tidak diubah. Tanpa secret di bukti ini. Status MVP tetap
PARTIAL/RELEASE HOLD; deploy ini perbaikan insiden minimal, bukan
rilis bundle MVP. Hash produksi kedua billing diverifikasi cocok
baseline final audit54 sebelum pasang (abort bila beda), jadi port
dibuat dari berkas produksi aktual, bukan salin berkas staging.
Salinan final terdeploy: `audit55/prod-warganet/` dan
`audit55/prod-v2new/`. Tanpa migrasi DB.

## Warganet produksi (laptopgrt, container `warganet` :3100, PHP 7.4.33)

Produksi matcher inline lama tanpa `paylist_match.php`, jadi port
minimal ke 4 berkas produksi aktual:

1. `paylist/notify.php` — kandidat insert baru
   `status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL`
   (EXPIRED tanpa kode tetap bukan kandidat). Blok duplikat tidak
   lagi menelan dedupe: baris `logged` belum diterapkan di-re-match
   dengan kandidat yang sama (update berpenjaga
   `match_status='logged' AND applied_at IS NULL`, ambigu tetap
   karantina operator), baris `matched` belum diterapkan dicoba
   lunas sekali lagi lewat klaim atomik apply, `matched` sudah
   diterapkan + `ambiguous` idempoten mengembalikan status
   tersimpan. Hanya type=payment dengan nominal kiriman sama persis
   nominal tersimpan yang memicu rematch; status akhir (+
   `rematch:true`) dikembalikan ke pemanggil berantai.
2. `paylist/paylist_apply.php` — cek awal, baca ulang di bawah kunci
   baris, dan klaim atomik
   `UPDATE ... status IN ('UNPAID','PENDING','EXPIRED')`
   affected_rows=1, di cabang pelanggan dan top-up. Ikatan
   pelanggan/idtrx/layanan/kode/nominal tetap divalidasi dari baris
   terkunci (audit54).
3. `payment/checkout.php` — cek duplikat kode mencakup pemegang
   EXPIRED berkode yang lebih tua.
4. `payment/kode_unik_alloc.php` — himpunan kode/nominal terpakai
   mencakup EXPIRED berkode, agar nominal kandidat EXPIRED tidak
   diterbitkan ulang menjadi ambigu.

Callback Midtrans/Tripay produksi tidak diubah (di luar daftar port
tugas ini): klaim PAID-nya tetap hanya UNPAID/PENDING, jadi tidak
ada kredit ganda melawan klaim QRIS EXPIRED di atas; settlement
callback atas baris EXPIRED tetap ditolak seperti sebelum deploy
(fail-closed, residual lama).

Hash SHA-256 sebelum -> sesudah (terverifikasi di server sebelum dan
sesudah pasang; mode akhir 644 `warganet:warganet` semua):

| Berkas | Sebelum | Sesudah |
|---|---|---|
| paylist/notify.php | e2e0f4eefbf663148cb8571ba6cbb04ebd6998bcc91d690c67bda53f247f8f4e | 16ec6a7157d43877f35338359f0e7cd8f8a0d552274c3363126fd6e919a59093 |
| paylist/paylist_apply.php | 045ede4a049aae5d39a7470cbf2ef1fdf5652c229270a3b4f6f0fa4cb5592d8d | 708fe38e24efd84725c72c17ce01d24ad1c06c61a07f66274a1f747577202901 |
| payment/checkout.php | b02599f701ba4c589b3bd044c8c8c6f44d166445da2623ba35eb09a7a199d254 | ed539964dc70684e13371f3c56473027583172c2cd8973364237ddf7e4228431 |
| payment/kode_unik_alloc.php | f3549712952421312d887a4888a4777943a5a7aad3630f4b341f5d01d8791a3e | a4a870bfbe9308df7516b734507299c2212bec113dda7f68d5e29db1d319ac8f |

Backup di luar webroot:
`laptopgrt:/usr/local/app/app-warganet-backups/audit55-20261214/`
(`{paylist,payment}/*.bak-audit55-20261214`, `hash-sebelum.txt`,
`hash-sesudah.txt`, `rollback.sh` siap jalan). Urutan pasang:
apply → allocator → checkout → notify.

Smoke sesudah deploy (sama dengan baseline sebelum): root 302 ->
/login.php; login 200; notify GET 405; notify POST tanpa secret 401
`unauthorized`. `php -l` 4 berkas bersih di container produksi
sebelum pasang (salinan /tmp) dan sesudah pasang pada jalur
terdeploy. Log container 5 menit sesudah deploy: tanpa
fatal/parse/warning baru.

Status Sutarjo sesudah deploy (read-only): payment 1284 tetap
**EXPIRED**, tagihan 150000, kode_unik 9, metode bank_transfer,
pemasukan untuk idtrx-nya **0**; paylist_log 3866 tetap `logged`
Rp151.059 belum diterapkan. Log 918/919/920 tetap `logged`, amount
NULL, applied_at NULL. Menunggu pindai ulang notifikasi oleh owner
di HP g57; sesudah itu verifikasi payment 1284 PAID + pemasukan
tepat 1 + masa/poin sekali, dan duplikat berikutnya idempoten.

## v2New produksi (stbjkt, container `v2New` :4660, PHP 8.4.27)

Verifikasi read-only `bayarQR/notify.php` produksi dulu: pola
duplikat short-circuit terkonfirmasi (duplikat hanya mengembalikan
status tersimpan), dan matcher inline-nya masih pola lama — hanya
proforma UNPAID terbaru tiap pelanggan, tidak memakai
`qris_match.php`. Skema produksi `qris_notif_log` juga tidak punya
kolom `spent_of_log_id`/`rematch_count`/`last_rematch_at`/
`rematched_by` (beda dari staging deV2), sehingga
`qris_rematch_log` produksi lama akan gagal di stempel auditnya.
Port minimal 3 berkas:

1. `bayarQR/qris_match.php` — kandidat
   `status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL`;
   himpunan terpakai + cek duplikat legacy alokator mencakup
   pemegang EXPIRED. Helper baru `qris_duplicate_rematch($db,
   $dedupeKey, $amount)` adaptasi staging tanpa kolom spent: hanya
   baris `logged` belum diterapkan bernominal sama yang di-re-match
   lewat `qris_rematch_log` (kunci FOR UPDATE + apply klaim atomik);
   duplikat matched/ambiguous/sudah diterapkan idempoten. Stempel
   audit + baca ulang `qris_rematch_log` dibuat toleran skema
   (kolom rematch hanya ditulis/dibaca bila ada), agar rematch
   benar-benar jalan di produksi.
2. `bayarQR/qris_apply.php` — cek awal, re-read di bawah kunci, dan
   klaim atomik semuanya UNPAID/PENDING/EXPIRED berkode.
3. `bayarQR/notify.php` — insert baru didelegasikan ke matcher
   bersama `qris_match_notification` (semua proforma
   UNPAID/PENDING/EXPIRED berkode, aturan C6 + audit54/55) +
   penanda loser C3, menggantikan matcher inline UNPAID-terbaru;
   duplikat type=payment memanggil `qris_duplicate_rematch` dan
   mengembalikan status akhir, jatuh kembali ke status tersimpan
   bila rematch gagal.

Hash SHA-256 sebelum -> sesudah (mode akhir 644
`www-data:www-data` semua):

| Berkas | Sebelum | Sesudah |
|---|---|---|
| bayarQR/notify.php | 2bea5462a886682390a4cf659a197a3b23f5919a0efe3f544b9991655553a552 | 7569ac53d0f440e20f6711cf1dd5a2a7c07ae3c556ddda762d5873ae23b0813f |
| bayarQR/qris_match.php | fa6db9794b1cc2785593eb8e08aedd51ad6913b7251304e54181ca615a293378 | 552db430dda9af7faf6843a4aefb1df620bb1c7d839ef91ac8ccc983da3a15ae |
| bayarQR/qris_apply.php | 1398e54c79315a79139e2b2b699ca025b0ad5482073a80f2a837d033d501fed9 | d3dd60985575c45e9c747cbf101784043b38950f89bfa3ba79ada29d6781dd15 |

Backup di luar webroot:
`stbjkt:/usr/local/app/v2New-backups/audit55-20261214/`
(`bayarQR/*.bak-audit55-20261214`, `hash-sebelum.txt`,
`hash-sesudah.txt`, `rollback.sh`). Urutan pasang: qris_apply →
qris_match → notify.

Smoke sesudah deploy (sama dengan baseline): root 302 ->
/login.php; login 200; notify GET 405; notify POST tanpa secret 401;
bayar.php 200. `php -l` 3 berkas bersih sebelum (salinan /tmp) dan
sesudah pasang. Log container 5 menit: tanpa fatal/parse/warning
baru. Hitungan read-only tidak berubah: proforma PAID 262 (29
berkode) / UNPAID 7 (4 berkode), tidak ada PENDING/EXPIRED;
qris_notif_log logged 5790 / matched 20; 918/919/920 tetap `logged`
amount NULL applied_at NULL. Helper terdaftar dan deteksi kolom
rematch benar (tidak ada, sesuai skema produksi) terverifikasi
read-only di container.

## NOT RUN / residual

- Pindai ulang notifikasi Sutarjo oleh owner: NOT RUN (menunggu
  owner). Verifikasi sesudahnya: payment 1284 PAID, pemasukan tepat
  1, log 3866 matched+applied sekali.
- HTTP notify terautentikasi end-to-end kedua billing: NOT RUN
  (secret tidak dipakai/ditampilkan); fungsi duplikat teruji harness
  staging 24/0 + 43/0, wiring produksi terverifikasi diff + lint +
  smoke 405/401.
- EXPIRED berkode tanpa batas umur (keputusan owner): kode/nominal
  baris EXPIRED terpegang alokator selamanya; retensi/pensiun kode
  EXPIRED lama perlu keputusan terpisah sebelum pool terasa sempit.
  Saat deploy: warganet EXPIRED berkode 1 (payment 1284), v2New 0.
- Callback Midtrans/Tripay warganet produksi tetap hanya
  UNPAID/PENDING (lihat di atas); salinan garut app-warganet di
  stbjkt tidak disinkronkan.
- Merge/pilot/capture MVP: tidak diotorisasi, tidak dilakukan.
