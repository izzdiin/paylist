# Audit90 bagian A — CLI-only level OS + journal scan/restore, staging iso

Status: **PASS staging terisolasi; keseluruhan Paylist tetap
NO-GO/HOLD, RELEASE HOLD.** Bukan izin merge/release/deploy/
pilot/membuka jendela. Produksi, deV2 live, dan device tidak
disentuh; tidak publish/post. Menjawab re-audit audit89
(`review-7832932714.txt`) poin 1–2 saja. Basis tree audit89
final (`release_authority.php` 2b76bac6…), patch di
`audit90.patch`, build reproduksibel `build-audit90.py`
(assert jumlah penggantian).

Hasil akhir run8 (18 Des 2026, laptopgrt2):
`AUDIT90-A runner PASS=7 FAIL=0`, harness `PASS=93 FAIL=0`
(total 100/0), cleanup container/network/secret iso sisa 0.
Run1–6 dipertahankan apa adanya (gagal provisi/harness:
heredoc SQL tanpa `docker exec -i`, backup uid tak bisa baca
db_config web, direktori authority group-write, CA parent
strict) — temuan itu yang mendorong perbaikan kode di bawah,
bukan dihapus. Hash password fixture yang sempat tercetak
dari `SHOW GRANTS` di run7 diredaksi di log; harness final
meredaksi sebelum mencetak.

## Topologi iso

Network baru `a90a-net` 172.25.0.0/16 (`staging-net` tidak
diubah), container `a90a-db` MariaDB 10.11.14 TLS CA fixture
SAN IP+DNS server_id 9001 hostname `a90-db`, dua skema
sintetis bentuk marker/tuple persis (`a90_wg_iso` paylist,
`a90_v2_iso` qris; bukan dump skema produksi — scan journal
yang diuji, settlement ekonomi bagian lain), container
`a90a-exec` tree audit89 dioverlay `final/` audit90
(authority + containment kedua tree), mounts exec `[]`.

Identitas OS di container eksekutor:

- operator Izzudin uid1000, backup Ridwan uid1001, keduanya
  grup authority gid1005, shell nologin;
- web uid1002/gid1006, grup hanya 1006, shell nologin,
  proses `php -S` aktual uid1002 gid1006 CapEff nol
  NoNewPrivs=1, tanpa sudo/sudoers, `setpriv --reuid=1000`
  dari web ditolak;
- `/srv/a90` 0751 operator:authority (web traverse saja),
  config 0640 operator:authority, direktori authority +
  backups 0770 operator:authority (group-write wajib agar
  operator+backup dua uid bisa menulis anchor/backup;
  nol bit other), journal/lock/anchor 0660, CA 0644 di
  direktori authority, webroot 0755/0644 milik operator
  (web baca, tidak writable), `db_config.php` 0640
  operator:grup-web (hanya kredensial primer notify),
  sess 0700 web.
- User DB: RO/writer per skema `REQUIRE SSL` scoped;
  primer web hanya `USAGE` skema v2 + SELECT
  `paylist_config` + SELECT/INSERT/UPDATE `qris_notif_log`
  (tanpa ops/proforma/skema wg — ditolak terbukti).

## Perubahan kode (4 berkas)

`final/bayarQR/release_authority.php` =
`final/paylist/release_authority.php` persis;
`containment_release.php` kedua tree (billing tree beda).

### Poin 1 — CLI-only level OS

1. Config v3 wajib `web_identity {uid,gid}` terpin, disjoint
   dari `trusted_owner_uid`, `trusted_group_gid`, dan
   `cli_actor_uids` operator/backup; semua uid/gid
   operator/backup/trusted/web wajib >0 non-root. Config
   web uid=operator atau web gid=grup authority = BLOCK
   (terbukti harness). Contoh sanitized
   `release-authority-config.example.json` disabled default,
   password placeholder.
2. Parent journal/lock/backup/anchor/CA strict: grup
   authority persis, group rwx, nol bit other — web di luar
   grup tidak bisa melintasi direktori authority sama sekali.
   Berkas config/journal/lock/anchor tanpa bit other.
3. Sumber otoritas (`release_authority.php` +
   `containment_release.php`) tidak writable web: owner
   tepercaya/root, tanpa group/world-write, bukan milik web.
4. Aktor CLI/journal uid web eksplisit ditolak walau
   allowlist salah konfigurasi.
5. `containment_release.php` tidak lagi membaca
   `db_config.php` primer web: `--list` memakai koneksi RO
   otoritas billing tree, release memakai writer otoritas
   billing tree, mode journal tanpa DB primer. Backup uid
   terbukti tidak bisa baca db_config tetapi list/reconcile/
   backup jalan. `--list`/`--journal-identity` digate uid
   operator/backup (sebelumnya uid CLI mana pun dengan
   db_config bisa membaca antrean).

Terbukti dari uid web aktual: baca config/journal/lock/
anchor/CA ditolak (cat + php), list direktori authority
ditolak, buat berkas di authority/webroot ditolak, sumber
+ config + journal tidak writable, direct CLI release /
list / identity / reconcile / backup / restore / init
semua ditolak nol kredit journal tidak bergerak; notify
heartbeat terautentikasi logged, payment tanpa nominal
dikarantina ambiguous durabel, duplikat idempoten, tanpa
secret 401 — karantina tetap jalan tanpa akses otoritas.

### Poin 2 — Journal scan tuntas + restore freshness

1. Scan divergensi diganti total: paginasi keyset
   `ORDER BY id ASC` (log) / `operation_key_hash ASC`
   (ops), halaman 200, `COUNT(*)` sebelum/sesudah wajib
   sama dengan jumlah discan, batas tuntas 100.000 baris
   per tabel — melebihi/berubah saat scan/query gagal =
   `BLOCK_UNVERIFIABLE`, bukan truncasi. Tidak ada lagi
   `LIMIT 500` tanpa `ORDER BY` di kode.
2. Marker korup = BLOCK, bukan skip: note
   origin-pending/handoff-closed (termasuk legacy 85/86)
   tak terparse, payload handoff JSON rusak/field hilang,
   dedupe handoff tanpa payload sah, ops `origin_hash`
   kosong/rusak/JSON rusak — semua
   `BLOCK_JOURNAL_DIVERGED` (5 kasus terbukti).
3. Korespondensi reservasi/tuple penuh, bukan hash
   presence: reservasi divalidasi hitung ulang
   origin_hash + tuple_sha256 + field tuple; marker
   origin-pending/handoff-closed wajib origin
   billing/log/dedupe + destination/payment/evidence/
   aktor + amount persis reservasi; payload handoff wajib
   from/hold/dedupe/evidence/destination/amount persis;
   tuple ops wajib kind + tuple84 hash kanonik +
   payment/target/amount/provider/paid_at/evidence/aktor
   (aktor reservasi asli) + operation_key_hash/account/
   kolom baris persis. Mismatch payment/amount/evidence
   terbukti BLOCK; payload + closed sah terbukti PASS.
4. Anchor head/seq di luar journal
   (`cross-audit.jsonl.head-anchor.json`, 0660 grup
   authority): diperbarui atomik tiap append durabel +
   genesis. Journal terpotong ke prefix / tail-loss
   journal-only (reservasi belum jadi marker DB) terdeteksi
   anchor di depan = `BLOCK_JOURNAL_STALE`. Anchor
   hilang/tertinggal hanya dipulihkan `journal-reconcile`
   CLI operator/backup eksplisit sesudah divergensi tuntas
   lulus (bootstrap journal lama audit89 tanpa anchor:
   reconcile sekali saat release disabled; jalur release
   sendiri tetap BLOCK sampai anchor ada).
5. Restore: kandidat dibaca snapshot bytes tunggal;
   manifest divalidasi aman (reguler bukan symlink, 0660
   grup authority, parent strict, ukuran terbatas, field
   bertipe persis authority/genesis/executor/aktor) dan
   wajib persis snapshot (head/seq/records/bytes/
   file_sha256). Freshness: journal aktif valid → kandidat
   wajib memuat head aktif + tidak tertinggal anchor;
   journal aktif hilang/korup/kosong → kandidat wajib
   persis anchor head/seq, selain itu BLOCK freshness
   eksplisit (backup lama tail-loss dan backup lebih baru
   tak terverifikasi sama-sama ditolak; anchor hilang =
   BLOCK). Temp diverifikasi rantai+records+seq+head+
   file_sha256 terhadap manifest+kandidat yang sama (bukan
   count saja), post-swap diverifikasi ulang + anchor
   ditulis; bukti swap gagal dipreservasi
   `*.restore-failed-*`, journal lama dikarantina.

Terbukti: 520 reservasi + 520 marker log + 520 tuple ops
berkorespondensi reconcile PASS `scan={reservations:520,
scanned_log:520, scanned_ops:520, page_size:200}`; orphan
log id terbesar dan orphan ops key terbesar di luar halaman
pertama BLOCK; missing active + backup lama BLOCK journal
tetap absen; manifest tamper/symlink BLOCK; missing active
+ restore segar persis anchor PASS head/hash file persis
manifest, re-pin + reconcile PASS; truncasi prefix BLOCK
anchor, restore backup segar PASS karantina prefix
dipreservasi; blank genesis ditolak; seed 918/919/920
lestari kedua skema; anchor=head di journal-identity.

## Provisi produksi yang disyaratkan (belum ada, Fase 1)

- User/group persis model di atas di host eksekutor
  (web pool php-fpm uid web, operator/backup uid terpisah,
  grup authority hanya operator+backup, shell nologin web,
  tanpa sudo/run-as web→operator, source owner
  operator/root 0644 direktori 0755, sess milik web).
- `db_config` primer web grup web saja, user DB primer
  least-privilege tabel notify/config; kredensial
  RO/writer hanya di config otoritas 0640 grup authority.
- Direktori authority 0770 grup authority di luar webroot
  berisi config/journal/lock/anchor/CA/backups; jadwal
  backup journal CLI + salinan off-host terbatas akses
  (direktori grup authority, retensi) — **belum
  diprovisikan**, prosedur restore wajib
  `release_enabled=false` → restore → re-pin
  `journal_identity` → reconcile lulus → enable keputusan
  owner terpisah. Anchor dan backup off-host harus ikut
  terpreservasi; anchor hilang + journal hilang = recovery
  BLOCK sampai rekonsiliasi owner, bukan blank genesis.
- Lock hilang/rusak: semua release/restore/reconcile BLOCK
  fail-closed, jangan buat lock baru diam-diam. Runbook:
  release disabled, preservasi journal+anchor+config+bukti,
  verifikasi rantai+anchor+divergensi dari backup/anchor,
  owner buat lockfile baru 0660 grup authority di direktori
  strict, pin `lock_identity` baru ke config, reconcile
  lulus, enable hanya GO owner. Satu host eksekutor saja;
  jangan jalankan eksekutor lama+baru bersamaan berbagi
  journal/lock (lock lokal host, bukan terdistribusi).

## Residual / BLOCKED / NOT RUN

- Provisi produksi OS/anchor/off-host backup, DDL, rute/
  device aktual, restore backup produksi, GO owner: tetap
  BLOCKED/UNKNOWN di luar bagian A. Containment ON,
  checkout OFF, B14/CAPTURE false, D35 OFF, Tripay
  deferred.
- Skema iso sintetis satu host DB dua skema: membuktikan
  scan/OS/restore, bukan settlement ekonomi final-tree
  (bagian lain) dan bukan skema produksi penuh.
- Marker legacy 85/86 tanpa format audit87 sekarang BLOCK
  diverged sampai rekonsiliasi owner — disengaja
  fail-closed; inventaris marker legacy produksi sebelum
  enable wajib (belum dilakukan, produksi tidak disentuh).
- Scan >100.000 marker per tabel BLOCK fail-closed
  (arsip/rekonsiliasi owner), bukan scan tak terbatas.
- Fault injection korupsi temp restore di tengah swap:
  NOT RUN (tidak ada hook fault di kode produksi);
  verifikasi temp/post-swap terbukti di jalur sukses +
  manifest tamper/symlink negatif.
- Root container iso adalah orkestrator harness saja;
  asersi identitas dijalankan sebagai uid web/operator/
  backup aktual. Klaim produksi mensyaratkan provisi
  user/group/pool di atas terverifikasi di host eksekutor.

## Artefak

- `audit90.patch` — diff 4 berkas vs audit89 final.
- `build-audit90.py`, `audit90-gen-config.py`,
  `release-authority-config.example.json`.
- `audit90-run.sh`, `audit90-harness.php`,
  `audit90-seed.php`, log `audit90-run1.log` … run8
  (run8 final PASS; run1–6 gagal dipertahankan).
- `final/bayarQR|paylist/release_authority.php` identik,
  `final/*/containment_release.php`.
- Hash di `audit90-manifest.txt`.
