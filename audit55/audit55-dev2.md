# Audit55 — Kandidat EXPIRED berkode unik + rematch duplikat logged deV2 (staging saja)

**Tanggal:** 14 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Perbaikan + uji hanya di staging deV2 (stbjkt, container deV2 :4600,
DB terisolasi `deV2`). Produksi v2New/warganet tidak disentuh: tanpa
deploy, settle manual, replay, atau perubahan data produksi. Tanpa
kirim WA/email live (fixture tanpa kontak, router `A55-NONE` tanpa
baris router, harness tidak pernah flush antrean; outbox+alert tetap
42 sebelum/sesudah harness). 918/919/920 dilestarikan `logged`,
`applied_at` NULL, `rematch_count` 0. Tanpa secret di bukti ini.

## Pola yang ditemukan di staging aktual

Dua celah, keduanya terbukti reproduksi fixture sebelum patch:

1. **EXPIRED berkode unik tersisih.** Sesudah Audit54 kandidat hanya
   `status IN ('UNPAID','PENDING') AND kode_unik IS NOT NULL`
   (`qris_find_candidates`), dan gerbang yang sama di apply (cek awal,
   re-read di bawah kunci, klaim atomik
   `UPDATE ... status IN ('UNPAID','PENDING')`), force-match,
   resolve-spent, serta himpunan terpakai + cek duplikat legacy
   alokator kode unik. Reproduksi: proforma EXPIRED berkode +
   payment EXPIRED, nominal harapan persis →
   `kandidat=0 match=logged proforma_status=EXPIRED`.
2. **Duplikat dedupe atas baris `logged` short-circuit tanpa
   rematch.** `notify.php` hanya menjalankan matcher bila
   `inserted` benar; duplikat (`ON DUPLICATE KEY UPDATE id = id`,
   affected_rows 0) hanya mengembalikan `match_status` tersimpan.
   Notifikasi pertama yang tiba saat kandidat belum eligible
   tertahan `logged` selamanya sampai operator rematch manual,
   walau pengiriman ulang notifikasi yang sama tiba sesudah
   kandidat eligible. Reproduksi: helper rematch duplikat tidak
   ada, baris tetap `logged`, `rematch_count=0`.

Di deV2 pola itu **laten**: saat diperiksa proforma hanya UNPAID
(56, 48 berkode) / PAID (312) dan `payment` hanya UNPAID (368);
tidak ada baris PENDING/EXPIRED, tidak ada penulis status
PENDING/EXPIRED ke proforma, dan tidak ada handler callback
Midtrans/Tripay hidup (callback Tripay legacy mati, DB `bs`/tabel
`trx` — sama seperti catatan Audit54). Begitu kanal callback/
operator menandai proforma EXPIRED berkode, notifikasi QRIS sah
akan tercatat `logged` tanpa match, dan duplikatnya tidak akan
memulihkannya.

## Berkas diubah (staging deV2) + hash

| Berkas | SHA256 sebelum | SHA256 sesudah |
|---|---|---|
| `bayarQR/notify.php` | `6f6fc006320400956258cceb3ad4be3cdf1469dbc64cc62c6edaaa1335b744ce` | `447d681a47804ce9aa8d4687c3d8bcf67c500d43d66b147d6c8ca74cab3a797a` |
| `bayarQR/qris_match.php` | `3f0eb6dc49a85eae0cee26d6f04aa3acb0c9cae6741b697a6a1d04f614d533a8` | `fac41eb3671e7d1905e3a207b9368d47f6ebc6b9ed5a4383679fb29c1f1770da` |
| `bayarQR/qris_apply.php` | `55a341ab9211d53714b58f717b8d3a15ee8d7036c3b2afd2a09d68b4f76646b0` | `c3f50f446dfccbf9f35a5d4b4ea142c56136af4fdadfe6ecfc8a3b088c152109` |

Backup `.bak` di luar webroot:
`/usr/local/app/deV2/backup-audit55-20261214/bayarQR/{notify,qris_match,qris_apply}.php.bak-audit55-20261214`
(hash = hash sebelum). Mode akhir 644, owner www-data:www-data.
`php -l` bersih ketiga berkas (salinan /tmp sebelum pasang + jalur
terdeploy di container). Smoke staging: root 302, notify GET 405,
notify POST tanpa secret ditolak. Hash sebelum diverifikasi ulang
tepat sebelum pasang (tidak ada run lain menimpa berkas staging);
hash patched diverifikasi sebelum dan sesudah pasang.

Catatan tabrakan direktori kerja lokal: direktori
`audit55-work/` dipakai bersama run warganet paralel dan salinan
patched lokal pertama tertimpa salinan orig oleh run itu sebelum
terpasang ke staging (percobaan pasang pertama menyalin orig atas
orig — berkas staging tidak berubah, hash sesudah = hash sebelum
terdeteksi dari log deploy). Pekerjaan deV2 dilanjutkan di
direktori terpisah `audit55-dev2-work/` dengan assert hash patched
sebelum/sesudah pasang; hasil akhir di atas terverifikasi.

Isi perubahan:

- `qris_find_candidates`: kandidat
  `status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL`.
  Rumus nominal tidak berubah; EXPIRED tanpa kode tetap bukan
  kandidat.
- `qris_apply_payment`: cek awal, re-read proforma di bawah kunci
  (binding log + pelanggan + kode unik wajib + nominal harapan dari
  baris segar), dan klaim atomik semuanya menerima
  UNPAID/PENDING/EXPIRED; klaim
  `UPDATE ... status IN ('UNPAID','PENDING','EXPIRED')` wajib
  `affected_rows=1`.
- `qris_force_match` dan `qris_resolve_spent`: tujuan
  UNPAID/PENDING/EXPIRED berkode diterima (jalur operator).
- Alokator kode unik: himpunan terpakai + cek duplikat legacy
  mencakup pemegang EXPIRED, agar kode/nominal pemegang EXPIRED
  tidak diterbitkan ulang ke proforma lain.
- Helper baru `qris_duplicate_rematch($db, $dedupeKey)` di
  `qris_match.php` + pemanggilan dari `notify.php` pada duplikat
  dedupe bertipe payment: hanya baris `logged` + belum diterapkan
  + tanpa tanda spent + bernominal yang di-re-match, lewat
  `qris_rematch_log` yang sama dengan jalur operator (kunci
  `FOR UPDATE`, stempel audit `rematched_by='notify-duplicate'`,
  apply + klaim atomik yang sama, penanda loser best-effort bila
  kalah klaim). Duplikat matched/ambiguous/spent/sudah diterapkan
  idempoten: status tersimpan dikembalikan tanpa rematch/kredit
  kedua. Kegagalan rematch duplikat tidak menggagalkan jawaban
  duplikat (jatuh kembali ke status tersimpan). Respons duplikat
  menyertakan status akhir (+ `rematched`, `apply` bila matched)
  agar pemanggil berantai tidak meneruskannya ke billing berikutnya.

Tidak diubah: `qris_rematch.php` (memakai matcher + apply yang
sama), `finance/in.php` manual (tetap klaim UNPAID saja —
fail-closed terhadap PENDING/EXPIRED, tidak bisa kredit ganda,
tetapi operator manual juga tidak bisa melunasi proforma
PENDING/EXPIRED; di luar cakupan), `bayar.php`/`member/payment.php`
(QR hanya tampil untuk UNPAID), tabel `payment` (status attempt
tidak diubah apply).

## Harness fixture sintetis (prefix A55, dibersihkan sesudahnya)

Harness: `audit55/a55-harness-dev2.php`
(SHA256 `ea908dbacbb813b114842a20b95ccba349bb731d41e7f1361b20fd5de52ce4b8`).
Main **43 PASS / 0 FAIL**, lomba klaim atomik prep+check
**8 PASS / 0 FAIL** per putaran × 4 putaran.

- **S1 EXPIRED berkode:** match, settle sekali, proforma PAID,
  pemasukan tepat 1 metode QRIS sebesar total tersimpan, masa +30
  sekali, apply ulang skip tanpa kredit kedua, nol enqueue. PASS.
- **S2 EXPIRED tanpa kode:** 0 kandidat, log `logged`; binding
  manual ke EXPIRED tanpa kode pun ditolak apply di bawah kunci
  (kode unik wajib), tanpa pemasukan/masa. PASS.
- **S3 ambigu EXPIRED + UNPAID nominal sama:** `ambiguous`
  2 kandidat, tanpa settlement/masa/pemasukan; force-match
  operator berbukti ke kandidat EXPIRED settle tepat sekali,
  kandidat UNPAID utuh. PASS (ambigu tetap karantina/operator).
- **S4 duplikat logged → rematch:** log tiba saat kandidat belum
  ada (`logged`), proforma EXPIRED berkode kemudian eligible,
  duplikat dedupe me-rematch → matched + applied, tepat 1
  pemasukan, masa 30. Duplikat berikutnya (matched + applied)
  idempoten: status matched dikembalikan, `rematch_count` tidak
  bertambah, tanpa kredit kedua. PASS.
- **S5 duplikat logged tetap tanpa kandidat:** rematch tercatat
  (`rematch_count=1`, `rematched_by='notify-duplicate'`), tetap
  `logged` belum diterapkan; sesudah ditandai spent, duplikat
  tidak di-rematch lagi. PASS.
- **S6 UNPAID + PENDING normal:** masing-masing match + settle
  sekali (regresi Audit54). PASS.
- **S7 alokator:** pemegang EXPIRED mempertahankan kode tersimpan.
  PASS. Alokasi kode **baru NOT RUN**: snapshot deny-list staging
  basi membuat alokator fail-closed sebelum memilih kandidat —
  keadaan lama sejak Audit54, tidak diubah. Himpunan terpakai
  IN ('UNPAID','PENDING','EXPIRED') terverifikasi dari diff.
- **S8 resolve-spent operator ke EXPIRED:** settle tepat sekali.
  PASS.
- **S9 lomba dua kanal atas EXPIRED berkode** (dua proses, barrier
  sama; kanal lain = simulasi klaim atomik predikat sama persis
  dengan apply, bukan handler callback asli — handler hidup tidak
  ada di deV2): 3 putaran tanpa jeda kanal lain menang + QRIS
  `logged`; 1 putaran jeda kanal lain 150 ms QRIS menang + kanal
  lain kalah klaim. Semua putaran: proforma PAID, tepat 1
  pemasukan, masa tepat +30 sekali, log terlihat operator. PASS.
- Akhir harness: fixture bersih, outbox+alert tetap 42,
  918/919/920 utuh.

Duplikat notify diuji lewat helper yang sama persis dipanggil
`notify.php`; HTTP notify ber-secret **NOT RUN** (secret perangkat
tidak dipegang agen dan tidak diekstrak/dirotasi). Wiring
`notify.php` terverifikasi dari diff + `php -l` + smoke GET 405 /
POST tanpa secret ditolak.

## Regresi terdampak

Regresi kanonis deV2 (salinan suite audit54, pin SHA match/apply
diperbarui ke hash Audit55, assertion tidak dilemahkan):
d20 **170/0**, x4c **108/0**, mt **100/0**, manual-a41 **70/0**,
manual-a42 **11/0**, containment **44/0** → **503 PASS / 0 FAIL**,
sama dengan audit54. Per-row nonfixture **PER-ROW-IDENTIK**
awal-akhir, spent total 73 root `8bbd1571…` sama, karantina 0,
effect outbox 0, alert 42 pending 0, 918/919/920 `logged` 3/3 hash
agregat `c4134a04…` sama, smoke root 302 / notify GET 405 / fence
web 403, flush langsung ditolak fence, tidak ada sisa job
container.

## Pola produksi v2New — perlu deploy?

**Ya, pola yang sama ada di berkas produksi v2New hasil deploy
Audit54, sehingga port minimal perlu di-deploy sesudah persetujuan
owner** (tidak dilakukan di tugas ini, produksi tidak disentuh;
penilaian dari salinan final Audit54 lokal
`audit54-files/prod-v2new/`, hash match `fa6db979…` / apply
`1398e54c…`):

- `qris_find_candidates` produksi: kandidat hanya
  `status IN ('UNPAID','PENDING')` berkode — EXPIRED berkode
  tersisih persis seperti deV2 sebelum patch.
- `qris_apply_payment` produksi: cek awal, re-read di bawah kunci,
  dan klaim atomik semuanya hanya UNPAID/PENDING.
- Alokator produksi: himpunan terpakai + cek duplikat legacy hanya
  UNPAID/PENDING — kode pemegang EXPIRED bisa diterbitkan ulang.
- Produksi tidak punya `qris_force_match`/`qris_resolve_spent`
  (jalur operator itu hanya staging), tetapi punya
  `qris_rematch_log`, jadi helper `qris_duplicate_rematch` bisa
  di-port apa adanya. `notify.php` produksi tidak ada di salinan
  Audit54 dan tidak diperiksa di tugas ini — pola duplikat
  short-circuit di notify produksi **wajib diverifikasi read-only
  saat deploy** sebelum port notify; pola deV2 berasal dari
  endpoint yang sama sehingga besar kemungkinan sama.
- Urgensi laten, bukan insiden berjalan: per Audit54 tidak ada
  penulis PENDING/EXPIRED hidup di v2New (handler callback legacy
  mati) dan tidak ada proforma PENDING berkode saat itu. Deploy
  adalah penyamaan pola sebelum kanal callback dihidupkan, bukan
  pemulihan pembayaran tertahan yang diketahui.

Langkah deploy yang disarankan (port minimal ke berkas produksi
aktual, bukan salin berkas staging — struktur produksi berbeda):

1. Verifikasi hash berkas produksi saat ini = hash final Audit54
   di atas (match/apply) dan baca `notify.php` produksi untuk
   pola duplikat; bila berbeda, port ke isi aktual.
2. Backup berkas produksi ke direktori backup di luar webroot
   (`.bak-audit55-<tanggal>`), catat SHA256 sebelum.
3. Port: kandidat + gerbang apply + klaim atomik +
   himpunan terpakai/duplikat alokator menjadi
   IN ('UNPAID','PENDING','EXPIRED'); tambah helper
   `qris_duplicate_rematch` + pemanggilan duplikat di notify
   (bila pola short-circuit terkonfirmasi). Mode 644, owner
   www-data, `php -l` bersih, verifikasi SHA256 sesudah.
4. Smoke: root, notify GET 405, notify POST tanpa secret ditolak,
   halaman bayar proforma UNPAID tampil normal; pantau log error
   PHP dan `qris_notif_log` pada notifikasi berikutnya.
5. Rollback bila perlu: kembalikan berkas `.bak`, mode 644, smoke
   ulang. Tidak ada migrasi DB.

## NOT RUN / residual

Deploy produksi v2New/warganet, HTTP notify ber-secret end-to-end,
handler callback produksi, alokasi kode baru (deny snapshot basi),
kirim live, merge/pilot/capture/replay: **NOT RUN**. Status MVP
tetap **PARTIAL / RELEASE HOLD**; tidak ada temuan dinyatakan
CLOSED.
