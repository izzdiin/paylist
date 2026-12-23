# Audit80 — Saringan notifikasi pencairan dana: staging PASS, deploy produksi kedua billing atas otorisasi owner

**Tanggal:** 17 Desember 2026, 08:42–09:06 WIB. **Status: HOLD
preflight, bukan RELEASE APPROVED.** Owner memerintahkan perbaikan
matcher + posting GitHub, lalu menyetujui eksplisit "Deploy matcher
ke produksi setelah staging PASS" (08:43 WIB). Port produksi
seminimal mungkin: hanya saringan pencairan dana, bukan paket C2
utuh. Jendela migrasi Warganet Kamis 17 Desember 22:30–23:30 WIB
dan v2New Jumat 18 Desember 02:00–03:30 WIB tidak berubah; deploy
ini tidak membuka DDL/port migrasi dan bukan izin
merge/pilot/capture.

## Insiden pemicu (Dudin 89049, warganet, 16 Desember)

QRIS dibayar 13:12 (payment 1288, Rp151.059) tetapi notifikasi
pembayaran GoPay tidak tertangkap listener g57. Owner melunasi
manual 13:59 (masa 30) tanpa menutup payment UNPAID berkode unik
9. Notifikasi **pencairan dana** GoPay Merchant 21:04 nominal
sama persis (satu-satunya transaksi hari itu; paylist_log 4115,
judul "Pencairan dana berhasil", teks "Proses pencairan dana
sebesar Rp151.059 telah selesai. Silakan cek akun bank Anda.")
tertangkap dan **matched** ke payment 1288 → lunas kedua, masa
60, pemasukan ganda. Koreksi data selesai terpisah oleh owner
(pemasukan manual dihapus, masa 60→30, qris dipertahankan);
ronde ini tidak menyentuh data Dudin lagi. Bandingan: pencairan
Sutarjo 14 Des (log 3923) hanya `logged` karena payment sudah
PAID. Asumsi lama "notifikasi pencairan tidak berbahaya" gugur:
berbahaya bila payment masih UNPAID dan nominal pencairan =
nominal transaksi.

Akar: (1) matcher tidak menyaring notifikasi pencairan dana;
(2) notifikasi pembayaran asli hilang di listener; (3) pelunasan
manual tidak menutup payment UNPAID berkode. Ronde ini menutup
(1) saja; (2) dan (3) residual terpisah di bawah.

## Perbaikan

Helper klasifikasi frasa sempit `pencairan\s+dana`
(case-insensitive, per bidang judul/teks — frasa terbelah
judul/teks bukan pencairan) di pintu masuk matcher: baris
pencairan tetap tercatat di log untuk audit dengan catatan
`notifikasi pencairan dana (non-pembayaran) — tidak dicocokkan
(audit80)`, status `logged`, matched NULL, tidak pernah jadi
kandidat match/apply. Jalur operator atas baris pencairan
ditolak eksplisit: staging rematch/force-match/resolve/
pelepasan-manual (warganet) dan rematch/force-match/resolve
(deV2); produksi rematch duplikat + pelepasan containment B
(kedua billing). Notifikasi pembayaran asli tidak memuat frasa
ini dan tetap lolos (dibuktikan harness skenario C).

## Staging — PASS sebelum produksi disentuh

Target terverifikasi: warganet staging laptopgrt2
(`warganet-staging` :3110, DB `warganet_staging`) dan deV2
stbjkt (`deV2` :4600, DB `deV2`). Backup `.bak` di luar webroot
(`/root/paylist-audit80-backup-20261217-084454/` lalu
`-084829/` warganet; `-084511/` lalu `-084921/` deV2), `php -l`
bersih sebelum/sesudah pasang.

- `paylist/paylist_match.php` warganet staging:
  `fd15acc6…` → `d58429d91f92fdac00b2e17469ed234a082e7a245b479ade7977e3f666852718`
- `bayarQR/qris_match.php` deV2:
  `decb05c4…` → `7f9078908541f1f6a6267905c18cd32cc4304029fa7d8264edba38214262f85f`

Harness terarah `audit80-harness.php` (fixture unik nominal
Rp124.638, dibersihkan di akhir, log 918/919/920 lestari,
tanpa flush/kirim live): **warganet 31 PASS / 0 FAIL, deV2
30 PASS / 0 FAIL**. Skenario: (A) pencairan nominal persis sama
+ tagihan UNPAID berkode → tidak settle, pemasukan/masa tidak
berubah; (B) rematch/force-match/resolve/pelepasan-manual atas
baris pencairan ditolak; (C) pembayaran asli nominal sama →
matched + apply tepat sekali (pemasukan +1, masa 30, apply
kedua nol kredit), pencairan sesudah lunas tetap `logged`.
Kejujuran run: run pertama warganet 23/8 — helper awal
menggabung judul+teks (frasa terbelah ikut cocok) dan
`notif_time` fixture di masa depan kena karantina temporal;
helper diperbaiki per-bidang dan fixture memakai waktu lampau
pola suite kanonis, lalu 31/0. Residu staging: baris ledger
generasi alokasi fixture yatim tertinggal (append-only, DELETE
ditolak trigger) — hanya staging, bukan produksi.

Regresi kanonis atas kandidat staging yang sama (salinan suite
a72 → `/root/a80-regresi`, pin SHA matcher diperbarui, berurutan):
**warganet 639 PASS / 0 FAIL** (d20 179, cross 97, x4c 132,
mt 82, manual-a41 62, manual-a42 43, containment 44;
08:50–08:55 WIB) dan **deV2 503 PASS / 0 FAIL** (d20 170,
x4c 108, mt 100, manual-a41 70, manual-a42 11, containment 44;
08:56–09:04 WIB). Smoke staging root 302, notify GET 405,
fence web 403, per-row nonfixture identik kedua billing.

## Deploy produksi — kedua billing, 09:05 WIB

Target terverifikasi sebelum tulis: warganet produksi laptopgrt
(`warganet-AOHAPPY`, container `warganet` :3100, DB `warganet`)
dan v2New produksi stbjkt (container `v2New` :4660, DB `v2`).
Hash berkas produksi cocok salinan yang ditambal (tidak ada
drift). Backup `.bak` di luar webroot:
`/root/paylist-audit80-prod-backup-20261217-090501/` (laptopgrt)
dan `/root/paylist-audit80-prod-backup-20261217-090533/`
(stbjkt), 700 root. Pasang berurutan containment_b dulu lalu
pemanggilnya, atomik per berkas, mode/owner dipertahankan,
`php -l` bersih berkas patched dan sesudah pasang.

- Warganet `paylist/containment_b.php`:
  `41e2f37a…` → `b73d71ff2a91072a7fb3ab01de4a3a2d87675853d0200372f16c30eb0d714dc5`
- Warganet `paylist/notify.php` (matcher inline first-delivery
  + guard duplikat):
  `0044c922…` → `6e4682a853098f232309e1759f2be409fbf2dd77e763d79bf9476fdfe2eacebf`
- v2New `bayarQR/containment_b.php`:
  `2c5abddc…` → `c87912cbc2b246bf758ff6c2e24fb3a71a61edddf0dd4e83977942163869013e`
- v2New `bayarQR/qris_match.php` (guard matcher + rematch):
  `be41de51…` → `e49690901a2c892e49d063fcc0ab35b7cc054624fe41013ad1d0e5f17a552a8e`

Smoke produksi aman (tanpa melunasi tagihan nyata, tanpa POST
bersecret): root 302 dan notify GET 405 kedua billing; helper
CLI pencairan=true, pembayaran=false; **containment B audit62
tetap aktif** kedua billing; hitungan identik sebelum/sesudah
(warganet paylist_log 4065, payment 1100, pemasukan 1250,
applied 35; v2New qris_notif_log 6384, proforma 273,
pemasukan 309, applied 21) — tidak ada settlement berubah
karena deploy ini. Bukti perilaku settle/tidak-settle adalah
harness staging di atas; smoke produksi tidak mengklaim
pelunasan live.

## Residual

- Pelunasan manual tidak menutup payment/proforma UNPAID
  berkode — residual terpisah, belum diperbaiki ronde ini.
  Saringan pencairan menutup jalur lunas-kedua dari notifikasi
  pencairan, tetapi kandidat berkode yang sudah dilunasi manual
  tetap terbuka untuk event pembayaran asli berikutnya.
- Notifikasi pembayaran asli yang hilang di listener (g57
  13:12) — residual terpisah, belum diperbaiki ronde ini.
- Frasa saringan hanya "pencairan dana" (GoPay Merchant).
  Kanal/provider lain dengan redaksi pencairan berbeda belum
  terbukti dan tidak disaring ronde ini.
- Re-audit independen Audit80 belum ada; gerbang jendela malam
  ini (re-audit, backup/restore drill Fase 1, Fase 0 ≤21:30,
  hard stop 23:25) tidak berubah. Tanpa merge/pilot/capture/
  replay/kirim live/charge. **HOLD preflight.**
