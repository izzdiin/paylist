# Audit44 — Migrasi outbox v3 fail-closed (staging saja)

**Tanggal:** 13 Des 2026 08:49–09:06 WIB. **Referensi:** feedback
re-audit ChatGPT Audit42/43 (PARTIAL / RELEASE HOLD, head
`6098a65f`), berkas `audit42/wg/migrate-outbox-source-v3.php`
versi audit42 SHA `e7a7eab9…`. **Lingkup:** STAGING warganet saja
(laptopgrt2, container `warganet-staging` :3110). Tabel uji
`a44_outbox_mig_test` untuk semua DDL; tabel live staging
`paylist_effect_outbox` hanya mode verify tanpa DDL (sudah S3).
Tanpa produksi, merge, pilot, capture, replay, kirim WA/email
live. Status tetap **PARTIAL / RELEASE HOLD**; berkas ini bukan
GO. D17/response-loss Android NOT RUN, D19 owner-handled.

Skrip perbaikan SHA `cb79ac6c…`, harness, drive, dan log run
terakhir siap publish di `audit44-publish/audit44/wg/`
(manifest `audit44-publish/audit44/MANIFEST.tsv`); belum
di-push. Backup di luar webroot:
`/usr/local/app/app-warganet-staging/backup-audit44-20261213/`
(`migrate-outbox-source-v3.php.bak-audit42`,
`migrate-outbox-source-v3.php.audit44`, `state-before.json`).
`php -l` bersih untuk migrasi, harness, dan probe router.

**Hasil drive akhir: 95 PASS, 0 FAIL** (run4,
`audit44-work/logs/drive-a44-run4.log`). Run gagal sebelumnya
dipertahankan: run1/run2 65/30 dan 67/28 (fake probe tidak
hidup, lihat catatan), run3 91/4 (bug recover, lihat di bawah).

State awal dan akhir identik persis: log 918/919/920 `logged`
3/3 hash
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`,
klaim spent nonfixture `[61,"115932722886"]`, outbox live 0
baris, tabel fixture 0, `C2_FENCE` live absen, notify kembali
405, fake probe dimatikan, fixture dibersihkan.

## Perbaikan per cacat auditor

1. **`ck()` menghitung gagal tanpa berhenti** → dipisah tegas:
   `must()` precondition/invarian wajib, gagal = abort seketika
   sebelum mutasi berikutnya; `info()` informasional (mis.
   `idx_effect_due` ada, auto_increment), tidak pernah
   menggerbangi dan dilaporkan terpisah di baris HASIL.
2. **HTTP 503 marker fence salah bisa lanjut** → setiap probe
   (pra-lock, sebelum tiap DDL, sebelum unlock akhir) wajib
   status 503 **dan** marker `C2_FENCE` di body, keduanya
   `must()`. Probe tabel live wajib; tabel uji wajib bila URL
   diberikan.
3. **Definisi indeks pengganti salah bisa tetap DROP lama** →
   definisi persis divalidasi sebagai precondition sebelum
   mutasi apa pun dan divalidasi ulang tepat sebelum DROP:
   `NON_UNIQUE=0`, urutan kolom persis, BTREE, tanpa prefix
   (`SUB_PART` null). Berlaku unique baru, unique lama, dan
   PRIMARY KEY; unique tak dikenal = abort. Keadaan skema
   hanya boleh S0 lama / S1 kolom / S2 unique-baru / S3 akhir;
   enum `source`/`kind`/`status`, tipe kolom wajib, engine
   InnoDB, dan duplikat `(source,log_id,kind)` juga
   precondition `must()` di bawah lock sebelum DDL pertama.
4. **Fingerprint mismatch tak menghentikan DDL** → digest
   `must()` sesudah tiap DDL dan tepat sebelum DROP; mismatch
   abort, tidak ada DDL lanjutan.
5. **CRC agregat mengecualikan payload** → digest SHA-256
   deterministik per baris atas **semua** kolom baseline
   antrean termasuk payload mentah, encoding length-prefixed,
   NULL dibedakan dari string kosong, urut `id`, agregat
   hash-chain + jumlah baris. `source` disintesis `'qris'`
   sebelum kolom ditambah agar digest sebelum/sesudah DDL
   dapat dibandingkan persis. Digest fixture 3 baris tetap
   `c1b20b99…` melintasi migrasi, rerun, dan semua recover.
6. **Finally membersihkan fence sesudah migrasi parsial** →
   fence kotor persisten. Sesudah DDL pertama dicoba (sukses
   atau hasil tak pasti) kegagalan apa pun menulis ulang fence
   `state=dirty` + token + langkah terakhir + digest baseline,
   exit 3, fence tidak dicabut. Pemulihan hanya lewat
   `--mode=recover --fence-token=<token>`: token/owner/tabel
   wajib cocok, digest antrean wajib sama persis baseline
   fence sebelum DDL pemulihan, skema dikonvergenkan, semua
   invarian diverifikasi, baru fence dicabut. Kegagalan
   recover apa pun juga mempertahankan fence kotor warisan
   (bug ini ditemukan run3: recover pra-DDL sempat
   membersihkan fence; diperbaiki dan dibuktikan run4).
   Abort pra-mutasi run biasa (precondition/probe/drain)
   membersihkan fence sendiri karena belum ada mutasi
   parsial. Fence pihak lain ditolak dan tidak pernah
   ditimpa/dihapus; fence berubah di tengah run sesudah
   mutasi dilaporkan `FENCE-TAMPERED` dan berkas yang ada
   dibiarkan (writer tetap terblokir).
7. **Marker sukses walau assertion gagal** →
   `MIGRATE-OUTBOX-V3-OK` hanya dicetak sesudah semua `must()`
   lulus, unlock, dan pencabutan fence bertoken cocok; exit 0
   hanya bersama marker. Semua negatif di bawah membuktikan
   tanpa marker.

## Eksklusi writer tiap celah unlock/DDL

Celah unlock dihilangkan, bukan hanya dideteksi:
`LOCK TABLES WRITE` dipegang terus dari baseline sampai
verifikasi akhir, termasuk melintasi ketiga ALTER. Perilaku
ini dibuktikan empiris dulu di tabel probe staging: lock
bertahan melintasi ALTER dan writer konkuren gagal 1205 di
tiap fase, baru lolos sesudah UNLOCK. Di drive akhir, migrasi
dengan pause 4 detik di tiap fase (baseline, sesudah DDL1,
DDL2, DDL3) sambil writer DB bergantian INSERT dan UPDATE
payload: **9 percobaan, ok=0**, semua terblokir; kontrol
sesudah lock dilepas writer lolos. Drain: transaksi writer
terbuka membuat perolehan lock timeout dan migrasi abort
rc1 pra-mutasi, fence bersih, lalu konvergen sesudah writer
rollback. GET_LOCK migrasi kedua ditolak rc4.

## Tes negatif yang dibuktikan (drive run4)

| Negatif | Hasil |
|---|---|
| Indeks malformed: urutan kolom salah, non-unique, kolom kurang, prefix `kind(2)`, unique lama terbalik, enum source salah, unique tak dikenal, duplikat kunci | 8/8 abort rc1 pra-mutasi, skema+data utuh (hash sama), tanpa marker, fence bersih |
| Body HTTP salah (503 tanpa marker) dan kode salah (200 bermarker) | abort rc1 pra-mutasi, skema utuh, tanpa marker |
| Probe berubah salah di tengah migrasi sesudah DDL1 | abort rc3, fence kotor persisten, recover sesudah probe pulih rc0 |
| Gagal sesudah tiap DDL (1 add kolom, 2 add unique, 3 drop lama) | rc3, tanpa marker, fence `state=dirty`; migrate biasa ditolak; recover token salah ditolak fence tetap kotor; recover token benar konvergen (ddl sisa 2/1/0), digest sama, fence dicabut sesudah verifikasi |
| Mutasi payload saja sesudah DDL2 | digest `must()` gagal, abort rc3, fence kotor; recover menolak digest ≠ baseline dan fence tetap kotor; sesudah payload dipulihkan persis, recover rc0 |
| Fence pihak lain | ditolak, berkas utuh tidak ditimpa |
| Happy path + rerun + verify tabel uji | rc0 + marker, rerun ddl=0, namespace manual hidup, duplikat qris ditolak unique baru |
| Verify live staging | rc0 + marker ddl=0, MUST 30/0, probe notify 503+C2_FENCE pra-lock dan sebelum unlock, fence dicabut, notify kembali 405 |

## Catatan run gagal (jujur)

Run1/run2: fake probe server tidak pernah hidup karena
`pkill -f` mencocokkan command line shell pemanggil sendiri
(teks perintah server ada di command line yang sama) dan
membunuhnya; semua tes berprobe gagal di probe pra-lock.
Tes malformed pada run itu lulus karena alasan salah dan
**tidak dihitung**; drive diperbaiki memakai pidfile +
`setsid`, lalu run4 mengulang semuanya dari awal. Run3
menemukan bug recover di atas (91/4), diperbaiki, run4
95/0. Selama pengerjaan terlihat fence job/host staging
label deploy generation 1493–1495 dari aktivitas lain;
tidak disentuh, dan verify live menunggu jendela bersih.

## NOT RUN / residual jujur

- DDL pada tabel live staging: **NOT RUN** (sudah S3; hanya
  verify). Paket produksi kelak tetap wajib menjalankan
  migrasi ini dalam quiesce yang sama dengan migrasi
  karantina + transformasi operation hash, sesudah
  re-audit dan keputusan owner.
- Fence kotor yang prosesnya mati total (SIGKILL mesin) di
  tengah DDL: pemulihan recover teruji untuk kegagalan
  sesudah tiap DDL, tetapi crash mesin di tengah satu ALTER
  MariaDB tidak disimulasikan; recover akan menolak bila
  keadaan skema di luar S0–S3 atau digest ≠ baseline, dan
  fence tetap kotor untuk operator.
- Writer DB langsung yang memegang transaksi terbuka sangat
  lama hanya ditangani timeout drain (abort), bukan dipaksa.
- Produksi/merge/pilot/capture/replay antrean lama, kirim
  WA/email live, D17/response-loss Android: **NOT RUN**,
  tidak diotorisasi. D19 owner-handled.

Mohon re-audit independen atas perbaikan ini. Tanpa
GO/merge/produksi/pilot/capture sampai owner memutuskan.
