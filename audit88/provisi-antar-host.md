# Audit88 — provisi antar-host STAGING: model executor-host-only PASS 49/0, produksi tetap BLOCKED/NO-GO

**Tanggal:** 18 Desember 2026, harness final
09:25–09:27 WIB di laptopgrt2.
**Status: PASS staging terisolasi untuk model
executor-host-only; NO-GO/HOLD, RELEASE HOLD, bukan izin
membuka jendela, bukan izin merge/release/deploy/pilot.**
Produksi tidak disentuh, tidak dipatch, tanpa DDL
produksi, tanpa pembayaran nyata. Tree yang diuji persis
tree terintegrasi audit87 (`release_authority.php`
SHA256
`e56021b5b6b47aba3d463887ffc632f410fb2a8b3f83f1c75b605b578ddff4e4`,
manifest audit87
`b015b59a37bc9cf72501a6e7c6f173a7384cfb82c5fd00c5532c193bb2c469eb`),
tanpa perubahan kode. Fixture sintetis; secret
digenerate acak per run di host, tidak dicetak, berkas
secret/TLS dihapus terverifikasi saat cleanup.

## Kesimpulan model

Residual audit87 "shared journal/lock antar-host
BLOCKED" dijawab **tanpa shared filesystem**: model
**executor-host-only**. Hanya host eksekutor tetap
(warganet) yang memegang config otoritas, journal,
lockfile, CA kedua billing, dan kredensial RO+writer
kedua billing. Host billing lain (v2new/deV2) tidak
diprovisikan config/journal/lock/CA/kredensial otoritas
sama sekali, sehingga jalur release di sana fail-closed
(`BLOCK_DISABLED`, inner settlement tidak pernah jalan),
dan tujuan v2new diproses eksekutor lewat koneksi
writer TLS terpin ke host DB v2new di bawah lock/journal
lokal eksekutor yang sama.

Konsekuensi yang harus diterima owner sebelum Fase 1:

1. **Shared lock/journal antar-host tetap TIDAK ada**
   (dibuktikan negatif di bawah). Keamanan model
   bertumpu pada: (a) hanya eksekutor yang bisa
   release, (b) non-eksekutor tanpa provisi =
   fail-closed, (c) salinan provisi penuh pun ditolak
   pin identitas device/inode + cek non-eksekutor.
   Bila suatu hari release harus bisa jalan dari dua
   host, model ini tidak cukup — shared FS/lock
   terdistribusi harus dibuktikan tersendiri.
2. **Host eksekutor adalah single point** untuk
   release manual: host/journal hilang = release
   BLOCK (fail-closed, bukan kredit ganda). Restore
   journal dari backup ke inode baru wajib prosedur
   re-pin identitas oleh owner + rekonsiliasi;
   prosedur restore itu **NOT RUN** di audit88.
3. `shared_filesystem=true` di config dalam model ini
   berarti "semua proses eksekutor (operator, backup,
   web eksekutor) berbagi filesystem journal/lock yang
   sama di host eksekutor", bukan antar-host. Nama flag
   menyesatkan; semantik ini wajib dicatat di provisi
   Fase 1 agar tidak diklaim sebagai bukti shared FS
   antar-host.

## Topologi staging yang diuji

Empat container iso di laptopgrt2, network iso baru
`a88x-net` 172.22.0.0/16 (dibuat dan dihapus runner;
`staging-net` dan container staging yang berjalan tidak
diubah), tanpa volume bersama antar host aplikasi
(`mounts exec=[] nonexec=[]`):

| Peran | Container | IP | Isi |
|---|---|---|---|
| Host eksekutor warganet | a88x-exec | 172.22.0.100 | tree audit87, config/journal/lock/CA, kredensial RO+writer kedua billing |
| Host non-eksekutor v2new | a88x-nonexec | 172.22.0.101 | tree audit87 + db_config v2 saja, tanpa provisi otoritas |
| DB warganet | a88x-db-wg | 172.22.0.98 | MariaDB 10.11.14, server_id 8801, hostname `a88-db-wg`, skema `a88_wg_iso`, CA sendiri, SAN IP+DNS |
| DB v2new | a88x-db-v2 | 172.22.0.99 | MariaDB 10.11.14, server_id 8802, hostname `a88-db-v2`, skema `a88_v2_iso`, CA sendiri, SAN IP+DNS |

Catatan lapangan: container di `staging-net` yang ada
tidak bisa saling konek (timeout antar-container;
audit87 karena itu berbagi netns DB). Jalur jaringan
produksi eksekutor→DB v2new (firewall, bind MariaDB,
routing antar-host) **belum terbukti** dan tetap
BLOCKED provisi Fase 1.

## Provisi persis pola Fase 1 yang dibuktikan

Urutan provisi di host eksekutor, persis pola yang
wajib dipakai Fase 1 produksi:

1. User DB per billing di host DB masing-masing,
   `REQUIRE SSL`, host pattern terbatas:
   RO `a88_ro_wg`/`a88_ro_v2` hanya
   `GRANT SELECT ON <skema billing itu>.*`;
   writer `a88_writer_wg`/`a88_writer_v2` hanya
   `GRANT SELECT,INSERT,UPDATE,DELETE ON <skema itu>.*`.
   Tidak ada user lintas-skema/lintas-host.
2. CA per host DB terpisah; sertifikat server SAN
   persis IP host DB; CA publik dipasang di eksekutor
   di luar webroot (`/srv/a88/authority/ca-wg.pem`,
   `ca-v2.pem`, 0644 owner operator).
3. UID/grup: operator Izzudin uid 1000, backup Ridwan
   uid 1001 (disjoint), grup authority gid 1005
   (`trusted_group_gid`), `trusted_owner_uid=1000`.
   Direktori `/srv/a88` + `/srv/a88/authority` 0750
   1000:1005; config 0640 1000:1005; journal+lock 0660
   1000:1005; `db_config.php` 0640 1000:1005
   (group-read). Semua di luar webroot kecuali
   db_config.
4. Config v3 `environment=staging`,
   `allow_fault_injection=false`,
   `executor_billing=warganet`, account pin
   `warganet` kedua billing (persis
   `paylist_evidence_account()` tree audit87),
   pin schema/server_id/hostname per billing,
   RO+writer `require_tls=true` + `ssl_ca` +
   `ssl_verify_host` persis host, `lock_timeout=2`.
   Ditulis dulu `release_enabled=false`, journal
   genesis di-init operator uid1000
   (`paylist_release_authority_journal_init`), identitas
   device/inode/genesis hasil init dipin ke config,
   baru `release_enabled=true` +
   `destination_release_enabled` kedua billing true
   (di staging sesudah RO/writer/TLS terbukti; di
   produksi v2new tetap false sampai gerbangnya).
5. Host non-eksekutor: tidak dipasang apa pun dari
   butir 2–4.

## Hasil uji — harness final PASS 49 FAIL 0

Log mentah `audit88-harness-final.log` SHA256
`b46515eb3aa0a0604329e6854a95650aff234193e472cacd240b5ea3c9784039`
(rc=0, 09:27:58 WIB). Harness
`audit88-harness.php`
`2d63036b1fa9d22f85190cbd7cca2174b0c044e5829c20828dd7032c4813b1c8`,
runner `audit88-run.sh`
`85600fc54f4911db7a6d6a8fa49b27c0694cc674b6d13ff4d397f4875472d50d`,
generator config `audit88-gen-config.py`
`5db3004c1a6026b155124d034d01d28d1e45cc7c0fafd32d36bb0ace6500db0b`.

PASS terbukti:

- **Provisi/UID/grup**: genesis init operator uid1000;
  config+journal valid operator 1000 dan backup 1001
  via grup 1005; uid luar 1002 tidak bisa membaca
  config/journal/db_config dan probe fail-closed;
  stat mode/owner/gid persis pola di atas;
  route_inventory eksekutor: executor `warganet`,
  `actual_route_proven=false` jujur, tanpa secret.
- **Non-eksekutor fail-closed**: tanpa config
  `BLOCK_DISABLED` inner tidak jalan; salinan config
  saja BLOCK (journal/lock/CA absen); salinan provisi
  penuh (config+journal+lock+CA) tetap BLOCK pin
  identitas device/inode (device/inode salinan berbeda
  dari pin), inner tidak jalan; sesudah salinan
  dihapus kembali tanpa provisi.
- **RO/writer antar-host TLS**: 4 koneksi
  (wg/v2 × RO/writer) dari eksekutor ke dua host DB
  terpisah, cipher `TLS_AES_256_GCM_SHA384`,
  CURRENT_USER + sesi read-only/read-write + grant
  scoped + pin schema/server_id/hostname terbukti;
  RO menolak INSERT; writer DML probe ok dan DDL
  ditolak; koneksi plain tanpa TLS ditolak
  (`REQUIRE SSL`); kredensial billing A ke host DB
  billing B ditolak.
- **15 mutasi negatif semua BLOCK** + config pulih
  persis (digest sama): require_tls false remote,
  ssl_verify_host salah, CA ditukar antar-host, RO
  memakai user writer, writer memakai user RO, UID
  tidak disjoint, trusted_group_gid salah, account
  kosong, server_id salah, hostname salah,
  shared_filesystem false, release_enabled false,
  lock inode salah, genesis salah, password RO salah.
- **Lock contention di host eksekutor**: holder
  operator 3,5 dtk, waiter backup BLOCK timeout
  (wait 2011 ms, lock_timeout 2); holder backup
  1,2 dtk, waiter operator menunggu 974 ms lalu append
  journal di bawah lock; 6 append konkuren uid
  bergantian 1000/1001 terserialisasi, rantai hash
  journal utuh dibaca backup.
- **Bukti negatif antar-host**: saat lock eksekutor
  dipegang, `flock` lokal di host non-eksekutor
  langsung sukses (212 ms) — lock antar-host memang
  tidak bersama; model tidak mengklaimnya.
- **Release antar-host**: eksekutor warganet release
  tujuan v2new (origin log wg 5001 → log v2 5002,
  payment 7001, nominal sintetis sama) lewat writer
  TLS v2: `ALLOW_OPERATOR_SINGLE`, applied=true tepat
  sekali, log v2 applied=1, origin wg
  origin-pending ingress-visible=1, journal
  reservation→decision→outcome berantai (total 11
  record). Inner settlement sintetis (UPDATE log
  tujuan), bukan settlement ekonomi penuh — itu sudah
  dibuktikan audit87 108/0 dan tidak diulang.
- **DB tujuan mati fail-closed**: container DB v2
  dihentikan → koneksi RO BLOCK, release BLOCK
  sebelum settlement (inner tidak jalan), journal
  tidak bergerak (record sama sebelum/sesudah); DB
  hidup lagi → RO pulih.
- **Berkas hilang/mode longgar**: journal hilang
  BLOCK tidak dibuat ulang; lockfile hilang BLOCK;
  config 0666 BLOCK; sesudah dipulihkan persis probe
  valid lagi. Seed 918/919/920 lestari kedua skema
  iso. Cleanup terverifikasi: container iso 0,
  network iso 0, berkas secret/TLS 0.

Run gagal dicatat apa adanya (log run1–run5 di
direktori ini): run1 socket MariaDB + mode tree
salinan menolak uid1000 + `SHOW GRANTS` mencetak hash
password (sejak itu diredaksi di runner; log run1
direadaksi, hash iso acak container yang sudah
dihapus); run2 IP 172.21.0.88 bentrok container
pekerjaan paralel lain (pindah .98–.101, container
mereka tidak disentuh); run3 PASS 29/20 — container
`staging-net` tidak bisa saling konek (pindah network
iso `a88x-net`); run4 PASS 37/12 —
`MYSQLI_REPORT_OFF` di harness mematahkan fallback
`tx_read_only` audit87 sehingga koneksi RO/writer
BLOCK `CURRENT_USER/sesi tidak terbukti` (fail-closed
tetapi tidak tersedia; lihat temuan di bawah); run5
PASS 48/1 — pola grep penilaian uid luar; run final
49/0 di atas. Bukti hanya run final.

## Temuan untuk Fase 1

1. **`MYSQLI_REPORT_OFF` mematahkan koneksi otoritas.**
   `paylist_release_authority_billing_conn()` mengandalkan
   exception mysqli untuk fallback
   `transaction_read_only` → `tx_read_only` MariaDB
   lama. Bila aplikasi eksekutor menyetel
   `mysqli_report(MYSQLI_REPORT_OFF)`, semua koneksi
   RO/writer BLOCK fail-closed (aman, release tidak
   tersedia). Provisi Fase 1 wajib memastikan mode
   report exception di jalur release, atau kode
   diperbaiki + harness ulang sebelum GO. Di audit88
   kode tidak diubah.
2. **UID web eksekutor belum terbukti.** Audit88
   membuktikan CLI uid operator/backup. Bila release
   web jalan sebagai uid lain (mis. www-data), uid itu
   wajib anggota grup authority agar bisa
   membaca config 0640 dan menulis journal/lock 0660,
   atau release dibatasi CLI operator/backup saja.
   Keputusan + bukti web SAPI uid produksi: BLOCKED.
3. **Jalur jaringan + TLS DB produksi belum ada.**
   CA/sertifikat server MariaDB kedua host produksi,
   bind/firewall agar hanya host eksekutor yang bisa
   konek RO/writer, dan user `REQUIRE SSL` scoped
   produksi: BLOCKED provisi Fase 1 sesudah GO owner.
4. **Account pin tree bayarQR aktual** tetap belum
   terverifikasi (paritas bayarQR FAIL audit87);
   account `warganet` di sini dari tree audit87.
5. **Backup/restore journal eksekutor** (salinan
   berkala, restore + re-pin identitas + rekonsiliasi
   divergensi) belum diprovisikan/dibuktikan: NOT RUN.

## Register bagian ini

- **PASS (staging)**: model executor-host-only,
  provisi config/RO/writer/CA/UID/grup pola Fase 1,
  lock contention antar-proses/uid di eksekutor,
  fail-closed non-eksekutor/salinan/DB mati/berkas
  hilang/mutasi config, release wg→v2 antar-host
  sintetis tepat sekali. Harness 49/0.
- **FAIL**: tidak ada pada run final. Paritas bayarQR
  deV2 (audit87) tetap FAIL di luar bagian ini.
- **BLOCKED (produksi, Fase 1 sesudah GO owner)**:
  provisi config/RO/writer/CA/UID/grup/journal di host
  eksekutor produksi; jalur jaringan/TLS eksekutor→DB
  v2new; UID web eksekutor; account pin tree aktual;
  rute/device aktual; GO owner. Shared journal/lock
  antar-host tetap tidak ada — tertutup hanya bila
  owner menerima model executor-host-only di atas.
- **NOT RUN**: restore journal dari backup + re-pin;
  release web SAPI uid produksi; settlement ekonomi
  penuh antar-host (audit87 108/0 satu filesystem);
  restore backup produksi, jeda legacy, rollback
  audit80 produksi, merge/pilot/capture.

Produksi tidak dipatch, tanpa DDL/port/merge/pilot/
capture, containment B/checkout/B14/CAPTURE/D35 tidak
diubah, RELEASE HOLD.
