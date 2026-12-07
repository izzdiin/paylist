# Invarian pemeliharaan C2 (CPA37, diperbarui CPA43 / core v11)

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
T16c. Penambahan v11 (RB-17): (10) jalur NORMAL
rollback kini ikut memverifikasi ledger sebagai
pemeriksaan TERAKHIR sebelum 'done' (sesudah jeda
pasca-RENAME) — tulisan ledger-saja di jendela itu
menolak penyelesaian, sama seperti jalur resume;
bukti b53 T32. Penambahan v10 (RB-17): (9) penyelesaian
rollback dari topologi pasca-swap kini ikut
memverifikasi LEDGER vs snapshot di bawah kunci
drain — sebelumnya hanya arsip/c2off/ekspor, jadi
tulisan ledger-saja sesudah swap bisa lolos;
dibuktikan b52 T29 (resume pasca-swap + ledger
berubah ditolak; bersih -> done). Posisi auditor CPA39 dipertahankan: I3 TIDAK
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
sampai disposisi selesai. V11 (CPA43) memperketat:
resolusi item menjaga fase 'disposition' + generasi;
retry idempoten merekonsiliasi agregat (crash di
antara update item dan sinkronisasi tidak lagi
menggantungkan agregat); fence_lower memeriksa
ITEM (bukan hanya agregat) dan menolak generasi
terakhir yang menggantung (topologi campur/hilang
dengan artefak swap nyata pada generasi yang belum
pernah ditutup — dilacak lewat last_closed_gen);
'evidence_loss' hanya oleh operator terdaftar di
adapter (evidence_loss_authorizers). Agregat
direkonsiliasi dari keadaan item secara idempoten
di finalize dan fence_lower (c2__aggregate_sync_all):
agregat yang bangkit kembali oleh quarantine_check
sesudah itemnya tuntas tidak lagi menggantungkan
fence selamanya (temuan suite b53 ronde 13,
diperbaiki di core yang sama). Bukti b53
T34–T35. V10 (CPA42) mengganti
modelnya menjadi PER PEMBAYARAN. (1) Setiap baris
nyata di karantina menjadi satu ITEM disposisi
dengan identitas stabil (c2_rb_disposition_item:
klaim -> receipt_ref, binding -> evidence_key,
watch -> digits+account, config -> seed, outbox ->
id); dua klaim dalam satu tabel adalah dua
keputusan terpisah — tidak ada lagi resolusi
agregat yang menyembunyikan pembayaran. (2)
Settlement BUKAN teks bebas:
c2_disposition_settle_item menjalankan callback
settlement instalasi (jalur apply yang ada,
idempoten) atas baris karantina, lalu memverifikasi
bukti yang dikembalikan sistem — baris bukti harus
ADA di tabel ledger settlement adapter dan tidak
boleh terikat ke item lain (idempotensi unik lintas
generasi); bukti palsu dan bukti pakai-ulang
ditolak. Delta ledger akibat settlement dicatat
dari diff snapshot. Wrapper rilis TIDAK memasang
callback: tanpa callback settle menolak dan
generasi tetap ter-fence untuk pemulihan manual
terverifikasi. (3) Resolusi non-settlement per item
(c2_disposition_resolve_item): 'rejected' untuk
baris nyata, 'evidence_loss' KHUSUS untuk tabel
yang hilang (rows_found = -1) — bukti hilang tidak
bisa diselesaikan sebagai settled/rejected, dan
baris nyata tidak bisa diakui hilang. (4)
Finalisasi adalah PERSAMAAN REKONSILIASI (RB-21):
live harus sama dengan snapshot generasi + delta
semua item settled (urutan resolusi); perubahan
live lain apa pun menolak finalisasi. Finalisasi
terpisah (c2_disposition_finalize) tetap ada untuk
pemulihan crash. (5) RB-20 diperketat: fence dicek
ULANG di dalam kunci operator pada restore dan
restart; c2_fence_lower pada fase 'idle' menuntut
topologi 'live' untuk generasi tercatat (idle saja
tidak cukup); fence_lower tetap berkunci bersama
dan hanya mengizinkan idle/done-pasca-swap. Niat
restore durable (restore_kind) dan kewajiban
topologi karantina lengkap untuk campuran tetap
dari v9. Resume crash pada topologi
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
(sapu ledger saldo_history). Bukti v10: b52 T24
(resolusi per item + finalisasi persamaan), T26a0/a1
(aksi salah untuk bukti hilang ditolak), T28
(SEC-06 sync gagal fail-closed), T29 (tulisan
ledger-saja pada resume pasca-swap ditolak), T30
(fence_lower idle + topologi pasca-swap ditolak),
T31 (dua klaim satu tabel: settle per pembayaran,
bukti palsu/pakai-ulang ditolak, settle ulang
idempoten tanpa settlement ganda).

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
sesudah publikasi dan MEMERIKSA kode keluarnya di
fungsi itu; V11 (CPA43, SEC-06) mensentralkan
sync terperiksa (c2__sync_or_fail) ke KEEMPAT penulis
metadata publikasi — adopsi jurnal, publikasi dari
jurnal, pemulihan jurnal temp, dan publikasi utama —
dan membuktikan kegagalan persisten pada resume
tetap fail-closed (b53 T33). V10 (CPA42, SEC-06) menutup celah yang
ditemukan auditor: kedua PEMANGGIL publikasi kini
juga memeriksa nilai kembali c2_fsync_dir dan GAGAL
TERTUTUP (pengecualian; metadata tidak dicatat,
jurnal dipertahankan) bila sync gagal — dibuktikan
b52 T28 dengan kait uji C2_TEST_SYNC_FAIL (env,
inert di produksi). Durabilitasnya tetap best-effort dari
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

Penambahan v11 (RB-19/RB-21/RB-22): item disposisi
menyimpan row_hash baris karantina; finalisasi
memverifikasi kelengkapan inventaris (setiap baris
menyimpang terinventaris; baris item resolved tidak
berubah sejak inventaris); tabel menyimpang tanpa
baris mendapat item sintetis yang dapat diresolusi.
Settlement mencatat NIAT durable + seq monoton
SEBELUM callback dan mengurutkan delta finalisasi
by seq; bukti settlement diverifikasi ikatannya ke
pembayaran lewat kait adapter settle_verify (bukti
yang ada tapi tak terkait ditolak). Wrapper rilis
tetap TANPA callback/verify: jalur settlement
nonaktif, generasi terdampak tetap ter-fence untuk
pemulihan manual terverifikasi (prosedur RUNBOOK +
rehearsal kuiesens QUIESCENCE-REHEARSAL-20261206).
Bukti: b53 T34/T36.

Penambahan v12 (CPA44): (1) RB-22 inventaris menjadi
DUA ARAH melawan manifes item generasi: setiap item
ber-row_hash wajib masih ada di karantina dengan
hash yang sama — tabel hilang, baris hilang
(termasuk penghapusan yang mengembalikan jumlah ke
nilai harapan), dan isi berubah semuanya menolak
finalisasi; item sintetis tanpa-baris membawa hash
sentinel dan dikecualikan dari arah ini. row_hash
kini MELEMPAR pada kegagalan encode JSON (byte
rusak), tidak lagi meng-hash string kosong.
(2) RB-20: agregat tanpa item sama sekali tidak
pernah resolved otomatis (fail-closed); sapuan
fence_lower menolak topologi bukan-'live' apa pun
(post-swap/campur/hilang) pada generasi yang belum
tertutup; evidence_loss NONAKTIF di wrapper rilis
(daftar pengotorisasi kosong) — string operator
bukan autentikasi, dan tanpa kanal otorisasi owner
yang terverifikasi, kehilangan bukti tetap ter-fence
untuk pemulihan manual. (3) RB-19/21: suite
membuktikan wrapper RILIS menolak settle_item;
rehearsal kuiesens v2 di KEDUA instalasi staging
(QUIESCENCE-REHEARSAL-V2-20261206): inventaris
penulis + processlist, 503 di notify DAN rematch,
jeda cron, kontrol negatif tulis DB langsung
(terdeteksi oleh hitungan — deteksi, bukan
pencegahan; posisi I3 tidak berubah), jendela
>5 menit nol tulisan di semua tabel ledger/log.
Bukti: b54 T37/T38/T39.

## Lampiran v13 (jawaban CPA45)

- Gerbang penolakan bukti pembayaran (RB-20): aksi 'rejected'
  atas item tabel klaim/binding hanya oleh operator terdaftar
  di 'reject_authorizers' adapter. Wrapper rilis mengosongkan
  daftar itu DAN 'evidence_loss_authorizers': di rilis, bukti
  pembayaran tidak dapat ditolak maupun dinyatakan hilang
  secara sepihak — generasi tetap disposition sampai ada
  kanal otorisasi tepercaya + keputusan pemilik atas prosedur
  manual (keputusan terpisah, belum diberikan).
- Manifes per tabel (RB-22): c2_rb_disposition kini membawa
  manifest_count/manifest_hash/manifest_items per (gen, tbl):
  (a) tabel SEHAT saat inventaris tercatat sebagai agregat
  resolved bermanifes — penghapusan tabel awalnya kosong pun
  tertangkap; (b) manifes BEKU pada inventaris MENYIMPANG
  pertama (menimpa manifes sehat bila tabel berubah
  sehat -> menyimpang; penanda 'missing' untuk tabel hilang);
  (c) digest per baris item (row_hash) hanya ditulis saat
  masih kosong — hash PERTAMA immutable, mutasi +
  inventaris ulang tertangkap arah manifes->kenyataan;
  (d) finalisasi memverifikasi manifes setiap tabel:
  hilang/berubah/muncul-kembali -> DITOLAK; (e) agregat hanya
  resolved bila jumlah item == manifest_items (inventaris
  parsial tidak menyelesaikan agregat).
- Eksklusi penulis (RB-17): rehearsal eksklusi nyata lulus di
  kedua staging 7 Des 2026 (EXCLUSION-REHEARSAL-20261207):
  identitas pemeliharaan khusus + pencabutan hak tulis
  identitas aplikasi + bunuh sesi -> INSERT baru, UPDATE
  sama-jumlah, dan commit sesi lama semuanya tertolak/
  rollback; hash ledger identik; pemulihan terverifikasi.
  I3 tetap DITURUNKAN.
- Residual mesin DB: MariaDB stbjkt 10.5.28 < 10.6.1 —
  atomicity crash RENAME TABLE TIDAK diklaim; topologi
  parsial pasca-crash ditangani deteksi topologi +
  karantina/disposisi fail-closed. laptopgrt2 11.8.9 aman.
- Bukti v13: suite b55 — deV2 287/287, warganet 287/287,
  FAIL=0 (T40 manifes immutable + tabel sehat dihapus;
  T41 gerbang penolakan incl. wrapper mentah).

## Lampiran v13.1 (jawaban CPA46)

- Topologi eksak (RB-23): keberadaan tabel kini
  `SHOW TABLES` + perbandingan string persis — tanpa
  wildcard LIKE (nama mirip tidak menyamar) dan tanpa
  pindai information_schema lintas-DB (MariaDB 10.5
  lambat; ronde b56 r3 deV2 timeout di T35 karenanya).
  Topologi dihitung per tabel: 'live' hanya bila
  SEMUA tabel live ada dan TIDAK ADA off; 'post-swap'
  hanya bila TIDAK ADA live dan SEMUA off ada; keadaan
  parsial apa pun (rename terputus di tengah) =
  'campur' (tidak aman, manual), bukan 'live'/
  'post-swap' utuh. Tanpa cache (tabel lahir/hilang
  selama satu proses restore).
- Kelengkapan manifes (RB-22): (a) penanda
  `manifest_gen` di c2_rb_state — ditulis hanya di
  AKHIR pemeriksaan karantina utuh; finalisasi menolak
  bila penanda tidak cocok dengan generasi (inventaris
  terputus tidak pernah menandainya); (b) finalisasi
  menuntut SETIAP tabel yang diharapkan bermanifes
  non-null — baris manifes yang dihapus/dinull-kan
  dari luar jalur inventaris menahan finalisasi;
  (c) baseline sehat immutable: kolom base_count/
  base_hash hanya ditulis saat pertama (sehat ATAU
  menyimpang); perubahan dari baseline sehat dicatat
  di kolom anomaly sebagai bukti durable, dan
  finalisasi tetap diatur manifes menyimpang + item
  disposisinya; (d) gerbang kelengkapan hidup di
  finalisasi, BUKAN di resolusi per item — resolusi
  item saat item lain masih pending tidak menyentuh
  gerbang; penolakan muncul saat item terakhir
  diselesaikan dan finalisasi dicoba.
- Gerbang penolakan (RB-20 residual): mencakup
  klaim + binding + watch (watch adalah bukti
  pembayaran yang ditahan: membuangnya bisa
  membuka jalan pembayaran yang ditahan). Item
  hilang tetap didahulukan aturan aksinya: item
  'missing' hanya menerima evidence_loss, apa pun
  operatornya. Config/outbox: BUKAN bukti
  pembayaran (config = konfigurasi instalasi,
  outbox = salinan notifikasi) — disposisinya hanya
  menyelesaikan penyimpangan pembukuan, dan
  penyimpangan yang tersisa tetap ter-fence; item
  ambigu default-deny (tidak ada jalur baru yang
  menyelesaikan item tanpa bukti).
- Rehearsal eksklusi v2 (RB-17): lulus kedua
  staging 7 Des 2026 — hash SEMUA tabel adapter
  (13 deV2, 14 warganet) identik sesudah siklus
  rollback/restore AKTUAL oleh identitas
  pemeliharaan di dalam jendela; inventaris
  penulis (identitas DB + layanan) tercatat;
  kasus abort: fence TETAP 503 saat abort, grants
  dipulihkan, penutupan fence oleh operator
  terpisah. Residual yang diakui: identitas
  'admin'@'%' bersama (dipakai aplikasi produksi)
  terinventaris tapi TIDAK dicabut dalam prosedur
  ini — pencabutannya butuh persetujuan pemilik
  terpisah karena akan menghentikan aplikasi
  produksi; eksklusi prosedural ini mencakup
  identitas aplikasi + jeda layanan + fence.
  Insiden skrip v2 ronde pertama: pemulihan grants
  memakai salinan tersanitasi (hash kata sandi
  diganti [REDACTED]) sehingga kedua staging
  sempat tertahan fence-naik + hak tulis dicabut;
  diperbaiki dari snapshot grants v1 + GRANT
  eksplisit, tulis terverifikasi, lalu v2 diulang
  penuh sampai bersih. Pelajaran: berkas pemulihan
  RAW (hash utuh, 0600, tidak pernah dicetak)
  terpisah dari salinan tersanitasi untuk log.
- Bukti v13.1: suite b56 — deV2 308/308,
  warganet 303/303, FAIL=0 (T42 topologi, T43
  manifes; selisih 5 = cabang race T3 yang sah,
  bukan tes terlewat). Ronde-ronde yang diakui:
  r1 T26a0 (urutan gerbang vs aturan item hilang),
  r2 T43c (gerbang di finalisasi), r3 deV2 T35
  (information_schema lambat) -> SHOW TABLES
  persis, r4 deV2 T41 (jendela tunggu pekerja
  20 dtk di deV2 lambat) -> toleransi harness 60 dtk.

- v13.2 (CPA47, 7 Des 2026): empat perbaikan sempit atas
  temuan auditor 7471582624. (1) Invalidasi penanda di
  AWAL scan: c2_quarantine_check menulis manifest_gen = 0
  segera sesudah c2_state_init, sebelum pemeriksaan tabel
  apa pun; penanda lengkap hanya ditulis lagi di akhir
  scan utuh. Scan ulang yang terputus tidak pernah
  mempertahankan penanda lengkap sebelumnya. Hook uji
  C2_TEST_PAUSE_QUARANTINE (env-gated) sesudah
  invalidasi agar harness dapat mengamati penanda 0 di
  tengah scan. (2) Finalisasi menolak manifest_items
  null DAN memverifikasi kardinalitas item secara
  independen per tabel yang diharapkan; c2__aggregate_sync
  tidak pernah auto-resolve bila manifest_items null.
  (3) Hash tabel deterministik atas SELURUH kolom PK
  komposit (ORDER BY semua kolom PK, diurutkan di PHP
  menurut Seq_in_index; SHOW INDEX tidak menerima ORDER
  BY) + json_encode dengan JSON_THROW_ON_ERROR —
  byte rusak/UTF-8 tidak valid membuat hash GAGAL
  tertutup, bukan kolaps menjadi digest yang sama.
  Kompatibilitas digest dipertahankan: tabel PK-tunggal
  dengan UTF-8 valid menghasilkan digest SAMA seperti
  v13/v13.1; tabel PK-komposit mendapat digest baru yang
  benar, dan manifes lama untuk tabel semacam itu gagal
  tertutup di finalisasi, tidak pernah di-rebaseline
  diam-diam. (4) c2_table_exists melempar
  RuntimeException bila SHOW TABLES gagal (koneksi
  tertutup/rusak), bukan false. Revisi r1: blok
  kelengkapan manifes (penanda + null + kardinalitas)
  dipindah ke PALING ATAS c2_disposition_finalize_locked,
  sebelum c2__aggregate_sync_all dan sebelum soft-return
  "finalisasi tertahan" — pelanggaran integritas adalah
  penolakan keras, dan soft-return tidak boleh
  menyembunyikannya. Re-jangkar harness b57 T43c
  mengikuti perubahan ini: penolakan 'belum lengkap'
  kini diharapkan di resolve PERTAMA (dulu di resolve
  kedua, karena soft-return menahannya).
- Bukti v13.2: suite b57 — deV2 327/327, warganet
  327/327, FAIL=0 (T44 manifes, T45 hash komposit,
  T46 SHOW TABLES). Ronde yang diakui: r1 grant DB
  coretan baru, r2 SHOW INDEX ORDER BY tidak valid
  (diurutkan di PHP) + T44b/T44c menemukan bug urutan
  finalisasi v13.2 (diperbaiki r1) + premis T45a salah
  (diganti referensi ORDER BY eksplisit), r3 T43c
  menemukan soft-return menutupi penolakan manifes
  (di-jangkar ulang), r4 bersih ganda. Insiden r2:
  run deV2 ditimpa di tengah jalan saat file core +
  driver diganti (245 PASS, T37); run dihentikan,
  worker yatim dimatikan, marker /tmp dibersihkan,
  diluncurkan ulang bersih. Aturan baru (pemilik,
  7 Des 12:34): sebelum mengubah/menimpa berkas apa
  pun, cek dulu pekerjaan lain apa yang sedang
  memakainya dan apa dampaknya.
- Rehearsal eksklusi v3 (7 Des 2026, skrip
  exclusion3.sh; log /root/excl3-dev2.log di stbjkt,
  /root/excl3-wg.log di laptopgrt2): v2 + poller
  aktivitas admin@'%' (sampel processlist tiap 5 dtk
  selama jendela) + probe visibilitas identitas
  pemeliharaan (c2_table_exists: tabel ada = ya,
  tabel tidak ada = tidak) + verifikasi akhir
  (berkas RAW pemulihan mode 600, kredensial temp
  dibersihkan). Hasil kedua staging: hash SEMUA tabel
  adapter identik sesudah siklus rollback/restore
  aktual (deV2 13, warganet 14); poller mencatat 0
  baris sesi admin menyentuh DB staging di kedua
  jendela (Part B dan Part C); kasus abort benar
  (fence tetap 503). Residual RB-17 yang diakui:
  admin@'%' bersama tetap berprivilege dan 0 baris
  poller adalah bukti ketidakaktifan SELAMA JENDELA
  yang disampel, bukan bukti ketidakmampuan menulis
  di luar jendela — pencabutan izinnya tetap butuh
  persetujuan pemilik terpisah; bila auditor menilai
  bukti ini tidak cukup, eskalasi = HOLD. Temuan
  kecil v3: salinan HOST /tmp/maint-cycle.php +
  /tmp/.maintcred.php tertinggal sesudah run (skrip
  hanya membersihkan salinan di dalam container);
  dibersihkan manual di kedua box, dan skrip
  diperbaiki agar membersihkan salinan host juga.
