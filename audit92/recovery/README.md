# Audit92 butir 3 — recovery controls, staging saja

Status: **PASS terarah lokal 31/0** (`test_recovery.py`, rc=0,
18 Des 2026); keseluruhan tetap **NO-GO/HOLD, release OFF**.
Produksi tidak disentuh, tidak publish/post, tidak ada klaim
produksi. Menjawab re-audit audit91 `review-7841267958` butir 3
saja. Basis: merged-final audit91 authority `8b7626d3…bedc9`
(kedua tree identik).

## 1. Checkpoint off-host append-only/restricted

Masalah audit91: trusted recorded head/seq = atestasi operator,
tidak terauntentikasi kode. Desain + implementasi staging:

- `checkpoint_sink.py`: layanan di host terpisah dari eksekutor.
  Owner mempin `authority_id` + `genesis_sha256` + kunci HMAC di
  config sink; otoritas/genesis asing ditolak, tidak pernah
  auto-provisioning. Checkpoint pertama wajib genesis seq 0.
- Kredensial eksekutor hanya bisa `POST /checkpoint` (append) dan
  `GET /latest`. Tidak ada rute PUT/PATCH/DELETE (501 teruji).
  Riwayat = rantai hash di berkas O_APPEND mode 0600, fsync
  sebelum ack; load memverifikasi rantai penuh, tamper = BLOCK.
- Head dicatat per append kritis: `authority_genesis`,
  `origin_reservation`, `release_decision`, `release_outcome`,
  `handoff_hold_closed`, `origin_takeover` — mencakup tiap
  reservasi kritis dan tiap release berhasil (outcome). Seq boleh
  melompat (append non-kritis di antaranya); rantai journal
  membuktikan record antaranya. Rollback (seq lama) dan fork
  (seq sama head beda) ditolak; retry identik dedupe (ack hilang
  aman diulang persis).
- `checkpoint_client.py` (teruji) + `checkpoint_client.php`
  (cermin protokol untuk integrasi otoritas, **NOT RUN**: belum
  terintegrasi ke tree final, tidak ada PHP di VM ini).
- Gate fail-closed, di bawah lock otoritas tunggal yang sudah ada:
  1. `release_enabled=true` tanpa config checkpoint valid
     (https, key/ca file 0600 di luar webroot) = BLOCK, sekelas
     `journal_anchor_provisioned` audit91.
  2. Sebelum append kritis: latest sink wajib persis tail journal
     (seq+head). Tak terjangkau/tertinggal/di depan/fork = BLOCK
     sebelum reservasi, nol efek ekonomi.
  3. Sesudah append kritis + anchor exact: ack checkpoint head
     baru wajib sebelum langkah berikut (apply ekonomi untuk
     reservasi; release baru apa pun untuk outcome). Timeout =
     unknown, ulangi identik; jangan menyimpulkan dari ack hilang.
- Rollback config+anchor bersama bukan sumber trust: sink mempin
  genesis dan menolak fork/rollback; config lama yang mematikan
  checkpoint tidak menghapus riwayat sink, dan gate exact-tail
  tetap BLOCK sampai checkpoint menyusul tail. Satu eksekutor:
  lock+pin audit91 tetap; eksekutor kedua ber-authority sama akan
  fork di sink dan ditolak.
- Trusted record anchor-recover/restore diambil dari `GET /latest`
  sink (HMAC+TLS), bukan atestasi operator semata. Manifest backup
  wajib persis latest sink saat backup atau BLOCK.
- Residual/BLOCKED provisi owner: host sink nyata, TLS, admin sink
  berbeda dari eksekutor, hardening append-only tingkat storage
  (chattr +a/object-lock), rotasi kunci, integrasi PHP ke tree
  final + harness iso. Root host eksekutor yang kompromi di luar
  cakupan; kredensial append saja tidak bisa menulis ulang riwayat.

## 2. Runbook backup / lock loss (release OFF)

Melengkapi runbook anchor audit91 (`anchor.md`), tidak mengganti:

1. Insiden anchor/lock/journal: `release_enabled=false` dulu,
   jangan enable, jangan hapus journal/anchor/lock, jangan init
   genesis ulang. Provisioning (flag belum true, disabled) dan
   release enabled adalah scope berbeda: repair hanya pada scope
   disabled; tidak ada repair sambil enabled.
2. Diagnosis read-only: `--journal-reconcile` +
   `--journal-identity`, catat `anchor_status` + seq/head.
   Ambil trusted record dari sink checkpoint `GET /latest`
   (bukan dari journal yang mungkin terpotong, bukan ingatan
   operator). Sink tak terjangkau/latest tidak persis kandidat =
   BLOCK, eskalasi owner.
3. Anchor missing/behind/corrupt: `--journal-anchor-recover`
   (flag true) atau `--journal-anchor-provision` (satu kali)
   dengan trusted seq/head dari sink, persis tail journal,
   divergensi tuntas lulus. Trusted di depan journal/anchor ahead
   = tail-loss: jangan repair; restore backup persis
   anchor/trusted sink, re-pin `journal_identity`, reconcile
   read-only PASS, keputusan enable terpisah owner.
4. Backup journal: hanya anchor exact + latest sink persis tail;
   manifest `trusted_record` = latest sink. Backup dari snapshot
   basi yang sama dengan anchor tidak membuktikan freshness.
   Simpan salinan backup+manifest off-host terpisah dari sink.
5. Lock hilang/diganti (inode beda): release OFF, buktikan tidak
   ada proses eksekutor berjalan (satu eksekutor), jangan buat/
   pin lock baru diam-diam. Pulihkan berkas lock asli terpin,
   atau eskalasi owner untuk re-pin sesudah verifikasi tidak ada
   writer bersamaan + latest sink persis tail + reconcile
   read-only PASS. Checkpoint fork sesudah re-pin = BLOCK,
   jangan paksa.
6. Gagal tulis anchor/checkpoint/restore: release tetap OFF,
   perbaiki sebab (izin, disk, jaringan sink), ulangi operasi
   identik dengan trusted yang sama; bukti karantina dipreservasi.

## 3. Scan snapshot konsisten RO

`scan_ro_snapshot.patch` (49 baris) terhadap merged-final
authority `8b7626d3…bedc9`, berlaku kedua tree (identik):
hasil patch sha256 `43434e11…23fd`.

- Per DB: `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ` +
  `START TRANSACTION WITH CONSISTENT SNAPSHOT` di sesi RO yang
  sudah terverifikasi `billing_conn` (CURRENT_USER, sesi
  read-only, grant SELECT-only scoped, pin). Seluruh COUNT +
  paging marker/ops billing itu di dalam satu snapshot InnoDB.
- COUNT sebelum/sesudah tidak lagi diklaim bukti stabil; di dalam
  snapshot COUNT stabil menurut definisi, ceknya membuktikan
  paging tuntas terhadap snapshot. Sukses = COMMIT eksplisit;
  gagal = rollback; return divergensi menutup koneksi = rollback
  RO implisit.
- Lintas DB tidak atomik — dinyatakan eksplisit: pemanggil
  memegang lock otoritas tunggal selama scan, mutasi marker hanya
  oleh otoritas di bawah lock itu, ingress notify hanya menambah
  baris log non-marker. Itu bukti sole-authority + snapshot
  per-DB yang diminta reviewer.
- **NOT RUN** terhadap MariaDB: tidak ada PHP/MariaDB lokal dan
  host staging tidak disentuh pada bagian ini. Wajib harness iso
  (mutasi marker konkuren di luar lock harus tetap BLOCK;
  insert non-marker konkuren tidak memalsukan scan) sebelum
  dianggap PASS runtime.

## 4. Inventaris marker legacy 85/86 read-only

Temuan dari kode audit91: scan divergensi mencocokkan note
handoff-closed 85/86 dan payload `audit85/86_handoff`, lalu
mewajibkan format note audit87 — marker closed 85/86 asli akan
BLOCK sebagai legacy tak terparse. Lebih jauh, dedupe
`audit85-handoff:` tidak ada di WHERE scan sama sekali: baris
seperti itu tak terlihat kecuali note/payload-nya ikut cocok.

- `marker_inventory.sql`: SELECT saja dalam transaksi RO snapshot
  konsisten, pola scan audit91 + `audit85-handoff:%`. Principal
  RO scoped, staging dulu; produksi hanya izin owner eksplisit.
- `marker_inventory.py`: klasifikasi ekspor terhadap origin_hash
  journal — legacy closed 85/86, payload 85/86, dedupe 85 tak
  terscan, dedupe 86, marker tanpa reservasi journal, korup;
  keluaran hitungan+id saja, tanpa payload/PII. Teruji sintetis.
- Inventaris nyata staging/produksi: **NOT RUN/BLOCKED** — butuh
  principal RO + izin owner; tidak diklaim dari sintetis. Hasil
  blocker > 0 = rekonsiliasi owner sebelum enable, bukan
  dihapus/di-replay/diberkati.

## 5. Principal notify terbatas (desain)

`notify_principal.sql` — desain, **belum dijalankan di mana pun**:

- User DB khusus per billing (`paylist_notify_wg`,
  `qris_notify_v2`), REQUIRE SSL, hanya endpoint notify Paylist
  yang memakainya; pool web umum dan aplikasi billing lain tidak
  diubah.
- Capture: SELECT kolom secret config + SELECT/INSERT tabel log.
  Matcher monolitik: UPDATE kolom status log saja
  (match_status/apply_note/matched_*/applied_at/spent_of_log_id);
  amount/dedupe_key/payload_json immutable sesudah insert, tanpa
  DELETE/DDL, tanpa akses ops/releases/bindings, tanpa skema lain.
- Daftar tabel ekonomi matcher (payment/proforma, pelanggan,
  pemasukan, outbox) **wajib dienumerasi dari kode notify aktual**
  — kode itu tidak ada di merged-final audit91, jadi daftar final
  BLOCKED sampai kode aktual dibaca; contoh bentuk grant saja.
- Validasi staging wajib: SHOW GRANTS persis, ingress positif
  (notify sah 200 durabel, duplikat satu baris, tanpa secret 401
  nol baris), negatif (update amount, DELETE, tabel ops, skema
  lain, DDL semua ditolak), CURRENT_USER pool aktual dari request
  uji — bukan sekadar config file.

## Bukti uji terarah

`python3 test_recovery.py` → **31/0 rc=0**: gate kosong/non-genesis
BLOCK, genesis+reservasi+outcome ack, dedupe retry, tail belum
tercheckpoint BLOCK, rollback/fork/HMAC/authority/kind ditolak,
PUT/PATCH/DELETE 501, sink mati BLOCK, restart latest lestari,
store tamper BLOCK, classifier marker sintetis 7 cek, cek statis
patch/SQL/PHP 5 cek. Cakupan ini protokol+logika lokal; bukan
bukti runtime MariaDB/PHP/host sink.

## Register

PASS staging lokal: protokol checkpoint + gate fail-closed,
classifier inventaris, desain runbook/principal.
BLOCKED/NOT RUN: integrasi PHP checkpoint + harness iso, scan
snapshot terhadap MariaDB, inventaris marker nyata, provisi sink
off-host + principal notify + daftar tabel matcher aktual, GO
owner. Release tetap OFF; satu gerbang wajib FAIL = jendela tidak
dibuka, tanpa reschedule otomatis.
