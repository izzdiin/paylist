# Invarian pemeliharaan C2 (CPA37, diperbarui CPA41 / core v9)

Satu core bersama (`c2_maintenance.php`) untuk v2New dan
warganet; adapter per instalasi hanya nama tabel/kolom/
konstanta. Tiap invarian di bawah punya bukti uji di
suite kumulatif b51 (mewarisi b47–b50; regresi
b44/b45/b46 yang dipindahkan).

## I1 — Konservasi pembayaran
Tidak ada pembayaran pelanggan yang hilang atau tercipta
oleh pemeliharaan. Bukti: snapshot hash kolom-penuh
sebelum/sesudah setiap fase; restore menuntut live ==
snapshot; b47 T1/T2. Snapshot juga memuat tabel
ledger instalasi. Himpunan v8 (diperluas CPA40 mengikuti
inventaris penulis nyata di kode staging): v2New =
proforma, pemasukan, pelanggan, mitra, saldo_mitra,
saldo_history, hotspot; warganet = payment, pemasukan,
pemasukan_hotspot, pelanggan, mitra, saldo_mitra,
saldo_history, hotspot. Perubahan ledger selama
pemeliharaan membatalkan rollback maupun restore.
Bukti: b49 T16b/T16c; b50 T23 (validitas pelanggan ikut
snapshot). Tabel report/email_report SENGAJA di luar
cakupan: keduanya log notifikasi append-only yang
ditulis sesudah commit (bukan state uang/validitas);
kelalaiannya tidak mengubah konservasi pembayaran dan
dinyatakan eksplisit di sini agar bisa dinilai.
Verifikasi CPA41 terhadap tulisan transaksional
aktual (bukan asumsi): di v2New, satu-satunya INSERT
report pada jalur apply ada di qris_apply.php baris
522 — ekor notifikasi SESUDAH commit terakhir (baris
354); INSERT report pada qris_match.php berada di
qris_alert_finalize(), finalisasi PENGIRIMAN alert
(autocommit, di luar transaksi settlement);
email_report hanya ditulis helper
finance/send_email.php yang dipanggil dari ekor
pasca-commit. Di warganet, INSERT report pada
paylist_apply.php (baris 208/228/239) berada di LUAR
kedua transaksinya (commit baris 177 dan 351), dan
paylist_match.php memakai pola finalize yang sama;
warganet tidak punya jalur email.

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
Posisi jendela pemeliharaan (CPA40): core bertumpu pada
kuiessensi layanan yang terverifikasi + isolasi penulis
DB — fence naik di pintu HTTP dan titik tulis, worker
alert berhenti, jendela di luar jam sibuk per runbook,
dan LOCK TABLES WRITE selama fase kritis. Lapis
admission-lock bersama yang menjangkau seluruh masa
hidup penulis TIDAK dibangun; I3 tetap diturunkan.
Penambahan v7: (6) resume pasca-swap kini memeriksa
fence + mengambil kunci drain sebelum verifikasi apa
pun; (7) restore memverifikasi hash ledger di bawah
kunci drain SEBELUM swap apa pun; (8) restore jalur
campur memverifikasi ulang keadaan segar di bawah
kunci (bukan hanya pra-cek). Bukti: b49 T14a, T16a,
T16c. Posisi auditor CPA39 dipertahankan: I3 TIDAK
dinyatakan tertutup oleh v7 — pemeriksaan fence di
titik commit tetap TOCTOU dan deteksi bukan eksklusi.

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
Restart v7 menuntut topologi persis 'live' untuk
generasi berapa pun (bukan hanya pada fase done) dan
mencatat generasi yang ditinggalkan secara durable di
tabel c2_rb_abandoned SEBELUM state direset. Restore
jalur 'campur' v7 tidak lagi men-DROP tabel live
segar: tabel itu di-RENAME atomik ke karantina
c2quar_g<N>_* dalam statement yang sama dengan swap
c2off->live, isinya diverifikasi terhadap keadaan
segar yang diharapkan, dan tabel karantina TIDAK
pernah dihapus otomatis. V8 (RB-19): baris tak terduga
di karantina BUKAN lagi sekadar peringatan — restore
berakhir di fase 'disposition' dengan catatan durable
di c2_rb_disposition (per generasi per tabel), state
TIDAK menjadi idle, dan fence TIDAK bisa dicabut
sampai disposisi selesai. V9 (CPA41) memperketat dua
hal. (1) Resolusi PER BARIS: satu baris karantina =
satu keputusan operator tercatat — identitas
operator, aksi 'settled' (settlement idempoten) atau
'rejected' (penolakan beralasan), referensi bukti,
dan catatan semuanya WAJIB
(c2_disposition_resolve_row); resolusi massal dengan
catatan bebas dihapus. Resolusi ulang data yang sama
idempoten; aksi/bukti berbeda ditolak sebagai
konflik bukti. Transisi ke idle adalah finalisasi
TERVALIDASI: snapshot live harus identik dengan
snapshot generasi, dan finalisasi tersedia terpisah
(c2_disposition_finalize) untuk memulihkan crash di
antara resolusi terakhir dan transisi. (2) RB-20:
c2_fence_lower mengambil kunci operator bersama dan
hanya mengizinkan fase 'idle' atau 'done' dengan
topologi pasca-swap — fase berjalan apa pun menolak,
termasuk jendela sesudah RENAME sebelum disposisi
tercatat. Niat restore durable (restore_kind =
'mixed' | 'ordinary', ditulis SEBELUM RENAME)
membedakan restore campuran dari biasa; untuk
campuran, topologi karantina wajib LENGKAP — tabel
karantina yang hilang adalah disposisi tercatat
(rows_found = -1), bukan dilewati diam-diam. Resume crash pada topologi
'live' menjalankan pemeriksaan karantina yang sama
sebelum menandai idle. Isi baris seed config
diverifikasi per KONTEN (c2_seed_content_ok: seluruh
kolom template migrasi harus cocok), bukan hanya
jumlah baris. Bukti: b49 T14b (klaim terlambat utuh di
karantina), T14c/T14d (resume dari keadaan crash
hasil konstruksi), T15 (penolakan restart pasca-swap
+ catatan abandoned), T18 (mutasi); b50 T19 (alur
disposisi penuh: fence terkunci + rollback tertolak +
resolve -> idle), T20 (crash sesudah RENAME dengan
klaim terlambat -> disposition), T21 (seed diubah
isinya -> restore ditolak), T22 (crash di antara
INSERT catatan abandoned dan reset state); b51
T24 (resolusi per baris: field wajib, parsial,
idempoten, konflik, finalisasi tervalidasi), T25
(fence_lower ditolak pada exported/restoring/saat
kunci dipegang; crash sebelum quarantine check),
T26 (tabel karantina hilang -> disposisi -1), T27
(sapu ledger saldo_history).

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
Jurnal v7: tmp jurnal yang tertinggal crash sebelum
renama jurnal DIPULIHKAN bila lengkap dan cocok (gen +
akun terikat + digest ekspor terverifikasi), atau
DIKARANTINA ke <tmp>.quarantine-<waktu>-<pid> — tidak
pernah ditimpa diam-diam. Fsync direktori: PHP tidak
bisa fsync stream direktori di lingkungan ini
(terbukti di container), jadi core menjalankan `sync`
sesudah publikasi dan kini MEMERIKSA kode keluarnya
(v9; kegagalan sync menaikkan pengecualian, bukan
dianggap OK). Durabilitasnya tetap best-effort dari
PHP — bukan bukti fsync per-direktori; integritas
sesudah crash bertumpu pada adopsi jurnal + verifikasi
hash. Bukti: b49 T17; b51.
  RISIKO RESIDUAL (eksplisit, CPA41): daya tahan
  publikasi terhadap crash OS/mesin bertumpu pada
  semantik sync sistem operasi dan TIDAK dibuktikan
  dengan uji kill nyata (keputusan owner menunda uji
  itu); bukti pemulihan yang ada adalah adopsi jurnal
  + verifikasi sha256 yang dilatih berulang di suite
  — crash yang merusak berkas di luar jangkauan hash
  tetap mungkin secara teori dan diterima sebagai
  risiko residual.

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
| restoring | idle | restore selesai | swap atomik + live == snapshot + karantina bersih |
| restoring | disposition | restore selesai dengan karantina menyimpang | swap atomik + live == snapshot, karantina != keadaan segar |
| disposition | idle | c2_disposition_resolve() | seluruh disposisi generasi resolved |
| done | idle | restore idempotent | topologi live + live == snapshot + karantina bersih |
| * | * | crash kapan pun | resume dari state tercatat + deteksi topologi |

## Catatan metode uji (CPA41)
- Suite b50 mewarisi seluruh b49 dan menambah T19–T23
  untuk RB-19/RB-16/isi-seed/ledger-diperluas. Metode
  tanpa penghentian proses sungguhan dipertahankan
  (keputusan pemilik 6 Des 2026); keadaan crash
  dibangun persis dari keadaan durable-nya.
- Jangkar uji mutasi T18 diperbarui ke segmen v9;
  ronde awal b50 juga menangkap asersi warisan b49
  yang belum mengikuti semantik disposisi (T14b) —
  keduanya cacat harness, diperbaiki di suite yang
  sama, bukan di core.

## Catatan metode uji (CPA39)
- Suite b49 TIDAK memakai penghentian proses sungguhan
  (keputusan pemilik 6 Des 2026 + batasan lingkungan
  eksekusi asisten). Keadaan crash dibangun persis dari
  keadaan durable-nya (stopAfter + topologi/state yang
  diset manual) dan diasersi identik dengan yang akan
  ditinggalkan crash sungguhan. Tuntutan auditor atas
  kill sungguhan dinyatakan TERBUKA secara jujur.
- Selama ronde ini suite menangkap dua cacat core v7
  sebelum run hijau: tabel ledger dan tabel
  c2_rb_abandoned belum masuk daftar LOCK TABLES drain
  (snapshot/state di bawah kunci ditolak MySQL).
  Keduanya diperbaiki di core yang dikirim; bukti
  tambahan bahwa suite menggigit, di samping uji
  mutasi T18.

## Yang TIDAK dijamin core ini
- Penulis langsung ke DB di luar identitas aplikasi
  selama jendela antar-fase (ditangkap validasi ulang,
  bukan dicegah) — runbook menuntut operator memastikan
  tidak ada sesi langsung saat cutover.
- Ketersediaan: LOCK TABLES memblokir penulis C2
  selama fase berjalan (jendela pemeliharaan memang
  downtime fungsional jalur itu; fence sudah
  mengembalikan 503).
