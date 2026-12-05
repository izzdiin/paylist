# Invarian pemeliharaan C2 (CPA37)

Satu core bersama (`c2_maintenance.php`) untuk v2New dan
warganet; adapter per instalasi hanya nama tabel/kolom/
konstanta. Tiap invarian di bawah punya bukti uji di
suite b47 (dan regresi b44/b45/b46 yang dipindahkan).

## I1 — Konservasi pembayaran
Tidak ada pembayaran pelanggan yang hilang atau tercipta
oleh pemeliharaan. Bukti: snapshot hash kolom-penuh
sebelum/sesudah setiap fase; restore menuntut live ==
snapshot; b47 T1/T2.

## I2 — Tanpa settlement ganda
Satu referensi provider hanya pernah diklaim sekali.
Bukti: klaim PK receipt_ref; dedupe uq_dedupe; b45
(pengiriman ulang non-identik tidak matched ke proforma
PAID, pemasukan tetap 1).

## I3 — Eksklusi penulis selama pemeliharaan (DITURUNKAN, CPA38)
Klaim v5 ("eksklusi penuh") TIDAK dipertahankan: deteksi
saja bukan bukti eksklusi. Keadaan yang diklaim sekarang:
eksklusi penuh KECUALI jendela satu statement di titik
commit, dengan deteksi + restart sebagai jaring.
Mekanisme: (1) fence berkas di pintu masuk HTTP
(notify/rematch/worker) — request sesudah fence naik
ditolak 503 / dilewati; (2) pemeriksaan fence ulang di
titik tulis aplikasi — sesudah begin_transaction(),
tepat sebelum commit(), dan di titik masuk
match_notification (fase penjaganya menulis autocommit
sebelum transaksi) — request yang lolos guard sebelum
fence naik tetap ditolak tanpa efek, baris log tetap
bisa didorong ulang; (3) LOCK TABLES WRITE atas semua
tabel C2 + tabel log + tabel state + tabel arsip selama
snapshot sampai verifikasi pra-renama — kunci menunggu
transaksi berjalan apa pun dan memblokir penulis yang
datang terlambat; (4) validasi ulang snapshot di tiap
resume (gagal tertutup bila berubah); (5) verifikasi
c2off + kolom baru tabel log == snapshot sesudah renama.
Sisa jendela yang diakui: antara pemeriksaan fence
terakhir sebelum commit dan COMMIT itu sendiri (satu
statement), dan antara verifikasi ulang dan RENAME
(RENAME tidak bisa jalan di bawah LOCK TABLES — MySQL
menolaknya). Tulisan yang menyelinap di kedua jendela
itu terdeteksi oleh verifikasi sesudah renama — rollback
MENOLAK menandai done, bukti tetap utuh di c2off/live
untuk disposisi manual atau restart generasi baru.
Bukti: b48 T11 (penolakan di titik tulis + tulisan log
terlambat terdeteksi + restart), b48 T3 (= b47 T3).

## I4 — Dapat dipulihkan di tiap batas durable
Tiap batas (fence, snapshot, arsip, ekspor, renama,
state) bisa dilanjutkan atau dipulihkan sesudah crash.
Resume mendeteksi TOPOLOGI dulu (live / post-swap /
campur / hilang) sebelum validasi apa pun; jurnal
manifest memungkinkan adopsi publikasi yang terputus.
Bila resume menolak snapshot basi karena tulisan
menyelinap di jendela mikro pra-renama, `c2_rollback_restart`
meninggalkan generasi macet (arsip/ekspor/jurnalnya
TETAP sebagai bukti di bawah nomor lama) dan memulai
generasi baru dengan snapshot segar yang mencakup
tulisan itu — tidak ada bukti yang hilang di kedua
jalan. Bukti: b47 T1 (crash sesudah RENAME), T2 (crash
sesudah publikasi sebelum metadata), T3 (abort
fail-closed + restart + generasi baru).

## I5 — Idempotensi
Jalan ulang operasi apa pun aman: migrasi SKIP,
arsip yang cocok dipakai ulang, ekspor diadopsi dari
jurnal, restore dari topologi live = no-op, rollback
dari fase done = no-op. Bukti: b41/b42/b44 + b47 T5.

## I6 — Integritas bukti
Arsip tidak pernah di-drop; ekspor tidak pernah
ditimpa; tabrakan jalur atau jurnal yang tidak cocok
= MENOLAK, bukan menimpa. Root backup ditegakkan di
luar webroot, bukan symlink, mode 0700; berkas ekspor
0600; ukuran + sha256 diverifikasi sebelum dan sesudah
publikasi. Bukti: b47 T5.

## I7 — Gagal tertutup
Ketidakpastian apa pun = berhenti tanpa mutasi:
fence hilang, snapshot basi, drain timeout, topologi
campur, arsip tidak utuh, ekspor tidak cocok, kunci
dipegang proses lain. Tidak ada jalan yang melanjutkan
dengan asumsi. Bukti: b46 T1/T2/T4 + b47 T3/T4.

## Matriks transisi state

| Dari | Ke | Pemicu | Syarat |
|---|---|---|---|
| idle | fenced | rollback mulai | fence tertulis + drain terkunci + snapshot tercatat |
| fenced | archived | lanjut | topologi live + validasi ulang lolos + arsip == snapshot |
| archived | exported | lanjut | jurnal ditulis + publikasi atomik + metadata tercatat |
| exported | done | lanjut | arsip + ekspor terverifikasi + RENAME atomik |
| exported | done | resume pasca-swap | topologi post-swap + arsip + ekspor terverifikasi |
| done | restoring | restore mulai | fence ada + kunci operator + drain terkunci + topologi terverifikasi |
| restoring | idle | restore selesai | swap atomik + live == snapshot |
| done | idle | restore idempotent | topologi live + live == snapshot (atau seed migrasi) |
| * | * | crash kapan pun | resume dari state tercatat + deteksi topologi |

## Yang TIDAK dijamin core ini
- Penulis langsung ke DB di luar identitas aplikasi
  selama jendela antar-fase (ditangkap validasi ulang,
  bukan dicegah) — runbook menuntut operator memastikan
  tidak ada sesi langsung saat cutover.
- Ketersediaan: LOCK TABLES memblokir penulis C2
  selama fase berjalan (jendela pemeliharaan memang
  downtime fungsional jalur itu; fence sudah
  mengembalikan 503).
