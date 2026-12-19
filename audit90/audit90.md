# Audit90 — OS/journal + finaltree + backup/rute, staging siang 18 Des 2026

Status: **PASS staging terarah bagian A+B; keseluruhan tetap
NO-GO/HOLD, RELEASE HOLD.** Bukan izin merge/release/deploy/
pilot/membuka jendela, bukan GO. Produksi tidak disentuh/
dipatch, tidak ada DDL/port/capture/pembayaran/dispatch live,
device tidak dibangunkan/diubah. Menjawab re-audit independen
Audit89 PR #8 `7832932714` / PR #7 `7832930918`
(PARTIAL ACCEPTED / NO-GO) poin 1–6. Basis head PR #8
`fe416e8e04da4d385d60e8b5b1e78323a5f15150` (tree final audit89).
Jendela owner: Warganet 18 Des 22:00–23:00 WIB preflight 20:30;
v2New 19 Des 02:00–03:30 hanya bila Warganet terlaksana/
terverifikasi DAN gerbang backup/ingress/DDL-nya sendiri lulus.
Satu gerbang wajib FAIL = jendela tidak dibuka, tanpa
reschedule otomatis.

## A. CLI-only level OS + journal scan/restore (poin 1–2) — PASS 100/0

Detail `os-journal.md`. Run8 final 18 Des 14:29 WIB laptopgrt2:
runner 7/0 + harness 93/0, cleanup container/network/secret
iso sisa 0. Run1–6 gagal provisi/harness dipertahankan apa
adanya. Patch 4 berkas vs audit89 final: `audit90.patch`
sha256 `4ce008b01f8b99e79cfdcf9e4d1079df19150cab1a069bac71defb557f145975`,
build reproduksibel `build-audit90.py`.

- Poin 1: web uid1002/gid1006 disjoint operator uid1000 +
  backup uid1001 grup authority gid1005; config v3 wajib
  `web_identity` terpin disjoint (web uid=operator atau web
  gid=grup authority = BLOCK); direktori authority 0770 grup
  authority nol bit other, config/journal/lock/anchor 0660/
  0640, sumber otoritas tidak writable web, tanpa sudo/
  run-as web→operator. Dari uid web aktual: baca config/
  journal/lock/anchor/CA, list direktori authority, buat
  berkas, direct CLI release/list/identity/reconcile/backup/
  restore/init semua ditolak nol kredit journal tidak
  bergerak; notify heartbeat terautentikasi logged, payment
  tanpa nominal dikarantina ambiguous durabel, duplikat
  idempoten, tanpa secret 401. `containment_release.php`
  tidak lagi membaca `db_config.php` primer web.
- Poin 2: scan divergensi paginasi keyset tuntas
  `ORDER BY id`/`operation_key_hash`, halaman 200,
  `COUNT(*)` sebelum/sesudah wajib sama, batas 100.000
  baris/tabel fail-closed `BLOCK_UNVERIFIABLE`; tidak ada
  lagi `LIMIT 500` tanpa `ORDER BY`. Marker korup/tak
  terparse = BLOCK, bukan skip. Korespondensi reservasi/
  tuple penuh divalidasi (origin_hash + tuple_sha256 +
  field persis), bukan hash presence. Anchor head/seq di
  luar journal: tail-loss/truncasi prefix =
  `BLOCK_JOURNAL_STALE`. Restore: manifest divalidasi aman
  dan wajib persis snapshot kandidat (head/seq/records/
  bytes/file_sha256), freshness terhadap journal aktif +
  anchor (backup lama tail-loss dan backup lebih baru tak
  terverifikasi sama-sama ditolak, anchor hilang = BLOCK,
  blank genesis ditolak), temp + post-swap diverifikasi
  rantai/records/seq/head/file_sha256, bukti swap gagal
  dipreservasi. Terbukti 520 reservasi + 520 marker +
  520 tuple ops reconcile PASS; orphan di luar halaman
  pertama BLOCK; missing active + restore segar persis
  anchor PASS re-pin + reconcile.
- Residual A: provisi OS produksi (user/group/pool web,
  direktori authority, backup journal off-host terbatas)
  belum ada — Fase 1 sesudah GO; skema iso sintetis satu
  host DB dua skema; marker legacy 85/86 tanpa format
  audit87 BLOCK sampai rekonsiliasi owner (inventaris
  produksi belum dilakukan); fault injection korupsi temp
  di tengah swap NOT RUN.

## B. Finaltree helper asli + takeover + WG-only legacy (poin 3–4) — PASS 41/0

Detail `finaltree.md`. Run3 final 18 Des 14:12:03 WIB:
runner 14/0 + harness 27/0, cleanup sisa 0. Run1 25/1 dan
run2 39/2 dipertahankan. Dua DB iso TLS terpisah, tree
final audit89 persis terverifikasi hash, helper poin/kontak
ASLI dari staging deV2 (bukan stub +2 audit89), hash
digerbang di runner.

- Oracle helper asli jalur otomatis containment ON: ISOLIR
  poin 7→12 (+5, bukan stub +2), masa 5→35, ledger tepat
  1×Rp150.000, outbox kontak asli 4 baris pending nol
  dispatch live. Duplikat ditolak nol efek kedua; 2 apply
  konkuren tepat satu menang, poin PAID +0, masa sekali.
  CAS `qris_apply` audit89 tidak mematahkan apply biasa/
  duplikat. Notify kandidat karantina ambiguous, direct
  apply baris karantina ditolak.
- Backup takeover UNKNOWN tuple asli: operator release
  ack hilang + baca rekonsiliasi gagal (fault injection,
  bukan outage DB sungguhan) → `UNKNOWN_COMMIT` ekonomi
  nol tuple bound aktor Izzudin; backup Ridwan uid salah
  `BLOCK_ACTOR`; sesudah `active_role=backup` retry tuple
  identik takeover dilunasi tepat sekali 1×Rp180.000 poin
  +10 masa 35 tuple settled aktor asli; retry idempoten,
  evidence berbeda `BLOCK_ORIGIN_CONFLICT`.
- Poin 4: tabel dialek v2 dibuang di DB iso (legacy tanpa
  DDL kandidat): ingress WG karantina durabel, release
  global OFF `BLOCK_DISABLED`, WG-only tetap fail-closed
  `BLOCK_UNVERIFIABLE` karena cek lintas-billing v2new
  gagal — tidak dilemahkan, tanpa fallback; ingress v2
  legacy karantina first-delivery; keadaan final global
  OFF. Release manual wajib tetap global OFF sampai kedua
  dependensi remote terverifikasi.
- Residual B: baris matched seed sintetis harness;
  rekonsiliasi gagal fault injection baca; web SAPI iso
  bagian B masih uid1000 (pemisahan OS dibuktikan bagian
  A, bukan digabung dalam satu run — A 100/0 dan B 41/0
  adalah dua run terpisah, bukan satu run terintegrasi
  141 kasus).

## C. Backup v2New + rute/ingress read-only (poin 5–6)

Detail `rute-backup.md`, probe 14:00–14:03 WIB read-only.

- Backup v2New existing **DITEMUKAN** (koreksi audit89):
  cron root stbjkt `0 2 * * *` `backup-to-drive.sh`,
  `mysqldump --all-databases --single-transaction --quick
  --events --routines --triggers` streaming ke Drive crypt;
  `crypt:2026-12-18/mariadb-all.sql.gz` **29.323.317 byte**,
  SELESAI 02:02:42, folder harian 1 + 4–18 Des. Dump
  langsung host produksi (DB `v2` termasuk), bukan turunan
  standby. Konsistensi lintas-skema/non-InnoDB UNKNOWN.
- Restore terisolasi v2New **NOT RUN/BLOCKED**: kandidat
  exact teridentifikasi, tetapi unduh dump
  `--all-databases` (seluruh DB stbjkt, bukan hanya `v2`)
  ke laptopgrt2 + restore network-none butuh otorisasi
  eksplisit owner; alternatif otorisasi backup konsisten
  khusus `v2`. Backup Warganet tidak menutup v2New.
- Backup Warganet: restore iso audit89 PASS sempit berdiri
  (snapshot standby ~04:00, 39 tabel/0 trigger, kohort49/
  Dudin/918-920 persis); backup 18 Des SELESAI 04:30:59
  terverifikasi; tabrakan cron backup 04:30 vs sync */30
  masih terbukti, perbaikan belum dikerjakan — backup
  konsisten segar tetap FAIL/terbuka.
- Rollback audit80: inventaris hash/absent-file segar PASS
  14:02 kedua billing (endpoint legacy persis, berkas
  kandidat ABSENT); eksekusi rollback + anggaran jendela/
  abort cutoff NOT RUN.
- Heartbeat 3 rute enabled berlabel g57 segar 13:51:40
  kedua billing, kadens ±15 menit; antrean server
  ambiguous/matched-unapplied 0/0, 918/919/920 lestari.
  g57 fisik UNKNOWN, inventaris dibantu owner belum
  tersedia. Aquos terhubung ADB 14:02 (tercatat 11:34:
  2 rute staging enabled, antrean 6 retry, bukan bersih;
  antrean 14:02 UNKNOWN). ZTE tidak terdaftar ADB, aktual
  UNKNOWN, TCP NOT RUN.
- Ingress hold/jeda legacy **FAIL/ABSENT** kedua billing;
  demonstrasi pause eksternal + antrean durable + retry
  melalui rollback/resume NOT RUN. Refresh F0 20:30 WIB
  belum jatuh tempo.

## Register

PASS staging: A OS/journal 100/0, B finaltree 41/0,
backup v2New existing ditemukan, inventaris rollback
audit80 segar, heartbeat 3 rute segar.
BLOCKED/FAIL: restore terisolasi v2New NOT RUN (izin
unduh all-databases owner), backup konsisten segar
Warganet (tabrakan jadwal), ingress hold FAIL/ABSENT,
provisi produksi OS/authority/off-host, DDL qris
deV2/produksi, GO owner Fase 0/1.
UNKNOWN: g57 fisik + urutan fallback, ZTE aktual, antrean
Aquos 14:02, konsistensi lintas-skema backup v2New.
Containment B ON, checkout OFF, D35 OFF, B14/CAPTURE
false, `min_writer_version=1` where installed, Tripay +
registry lintas DB umum deferred, 918/919/920 lestari,
antrean device tidak dibersihkan/di-replay.

## Artefak + hash

Direktori `audit90/` 31 berkas bukti (laporan A/B/C +
`audit90.md` + `audit90-terintegrasi.md`, patch, build,
harness/runner/seed/gen-config, log run A1–8 + B1–3
termasuk gagal, config contoh sanitized disabled default,
manifest). Pohon `final/` 4 berkas berubah tidak
diterbitkan (pola audit89); hash-nya di manifest.
`audit90-manifest.txt` sha256
`0303304407842f8e1373597794feae4a5c3c458adc5d315f36a1f2242b610d2b`,
`finaltree-manifest.txt` sha256
`53050be97c4f29542d143fcadb58975cb2756103907fd3ded0dce0f4b86c163b`
(keduanya `sha256sum -c` lulus lokal 18 Des).
`audit90-manifest-final.txt` memuat sha256 semua berkas
terbit kecuali dirinya + 4 berkas `final/`.
