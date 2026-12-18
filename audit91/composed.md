# Audit91 composed — uji gabungan final singkat staging

Status: **PASS staging terisolasi bagian composed 42/0;
keseluruhan Paylist tetap NO-GO/HOLD, RELEASE HOLD.** Bukan
izin merge/release/deploy/pilot/membuka jendela, bukan GO.
Produksi, deV2 live, dan device tidak disentuh; tidak
publish/post, nol pembayaran/dispatch live. Menjawab
re-audit audit90 `review-7839601958.txt` poin 3 (uji
gabungan final singkat), di atas perbaikan poin 1 (CLI
eksekutor) + poin 2 (anchor) yang dikerjakan paralel.

Hasil akhir run4 18 Des 2026 19:22–19:26 WIB laptopgrt2:
`AUDIT91 composed PASS=42 FAIL=0 (runner=13/0 harness=29/0)`,
cleanup container/network/secret iso sisa 0 terverifikasi
(`composed/composed-run4.log`). Run1 33/9, run2 32/10,
run3 36/6 dipertahankan apa adanya (sebab di bawah).

## Basis + perubahan composed

Basis tree uji: audit89 final penuh + `audit91-work/final`
saat run (CLI poin 1 + anchor poin 2) + overlay
`composed/final`. Hash authority teruji
`76d2584a4e57c650d9b5dc71248126c66cef3642f751ada614456a162c462669`
(kedua tree identik), `qris_apply.php`
`2ba49937a2d340f878fec9347378eea3035553f08a82d2a22a423e6115a3b8e7`.
Build reproduksibel `composed/build-composed.py` (assert
jumlah penggantian), patch vs audit90 `composed/composed.patch`
(memuat CLI+anchor+composed). Catatan: `final/` saudara
masih bergerak selama uji paralel; merge akhir wajib
re-verifikasi hash basis + rerun singkat bila basis berubah.

1. **Reserve-before-handoff.** `prepare` handoff dipecah
   `prepare_resolve` (baca hold origin via RO, nol tulis
   durabel) + closure create (insert log tujuan
   `audit87-handoff:<origin_hash>` idempoten) yang hanya
   dijalankan otoritas **sesudah** reservasi origin durabel
   di journal, lalu baris tujuan dibaca ulang dan divalidasi
   persis origin/tuple sebelum origin-pending/settlement.
   Crash sebelum reservasi = nol artefak; crash sesudah
   reservasi sebelum insert = reservasi saja; retry tuple
   identik recoverable tepat sekali. Orphan log tujuan
   tanpa reservasi dari crash pra-audit91 tetap BLOCK scan
   divergensi — tidak dihapus/di-replay/diberkati.
2. **UNKNOWN sesudah commit ekonomi.** Commit ekonomi
   `qris_apply_payment` lewat `paylist_release_authority_commit`
   bila otoritas aktif: ack hilang sesudah commit =
   `PaylistCommitUnknownException` → `applied=null`
   UNKNOWN, bukan klaim rollback/nol kredit. Jalur web
   otomatis tanpa otoritas tetap commit biasa.
3. **Anchor owner aktor terdaftar (temuan composed).**
   Append anchor oleh backup uid1001 (rename atomik)
   membuat operator uid1000 berikutnya BLOCK ownership
   anchor (run2 5a–6a). Validator anchor kini menerima
   owner = trusted owner **atau** uid aktor CLI terdaftar;
   mode 0660, gid authority, parent strict, anti-symlink
   tetap wajib, uid web tetap ditolak.
4. Injeksi crash staging-only SIGKILL
   (`PAYLIST_AUDIT91_CRASH=before_reservation|
   after_reservation_before_handoff`, hanya CLI +
   `allow_fault_injection=true`; production menolak flag itu).

## Topologi

Network iso baru `a91c-net` 172.27.0.0/16: DB wg .98
server_id 9001 skema staging schema-only, DB v2 .99
server_id 9002 skema deV2 + DDL tuple, executor .100 kedua
tree + authority, non-executor .101 bayarQR saja tanpa
config/journal/lock/CA/tree paylist. RO/writer scoped
REQUIRE SSL per skema, TLS CA per host. Web SAPI kedua host
uid1002/gid1006 disjoint operator 1000/backup 1001/grup
authority 1005, NoNewPrivs; `db_config.php` 0640 grup web
berisi user web saja. User DB web: SELECT/INSERT/UPDATE
tabel skema sendiri kecuali tabel operasi/manual release
(SELECT saja untuk matcher), tanpa DELETE, tanpa akses
skema billing lain, tanpa kredensial RO/writer otoritas.
Helper `functions/poin.php`+`kontak.php` asli deV2
(hash digerbang runner, sama audit90-B). Secret acak per
run, dibuang cleanup.

## Hasil per butir poin 3

- **Ingress positif kedua billing:** notify wg nominal
  Rp141.891 dan v2 Rp146.927 (positif valid, kandidat 1)
  → HTTP 200 ambiguous karantina durabel nol kredit;
  duplikat tepat 1 baris antrean; heartbeat kedua billing
  logged; tanpa secret 401 nol baris. Bukan amount=null.
- **Web pool disjoint:** dari uid web, baca
  config/journal/lock/CA + list direktori authority +
  tulis source semua Permission denied; CLI release uid
  web `BLOCK_ACTOR` nol kredit; user DB web v2 tanpa akses
  skema wg, tanpa tulis `qris_release_operations`, tanpa
  DELETE/ALL; non-executor tetap tanpa provisi akhir.
- **Crash handoff:** origin wg route-hold nominal v2
  Rp151.963. SIGKILL `before_reservation` rc137: log
  tujuan 0, reservasi journal 0, nol kredit. SIGKILL
  `after_reservation_before_handoff` rc137: reservasi 1,
  log tujuan 0, nol kredit. Retry tuple identik:
  applied tepat sekali, closure origin tanpa replay,
  retry handoff idempoten 1 baris tujuan.
- **Helper asli:** settlement handoff pelanggan ISOLIR
  poin 7→12 (+5 `poin_status` ISOLIR, bukan stub +2),
  masa 5→35, ledger tepat 1×Rp150.000, outbox kontak asli
  4 baris pending (2 email + 2 WA penerima kedua),
  attempts 0 — nol dispatch.
- **UNKNOWN after commit:** direct v2 `ack_lost:2`
  (commit bind #1, commit ekonomi #2) +
  `RECONCILE_FAIL=1` → `applied=null`,
  `commit_status=UNKNOWN`; ekonomi ternyata commit tepat
  sekali (PAID, ledger 1×Rp180.000, poin UNPAID +10
  7→17, masa 35, outbox 4 pending). Backup Ridwan uid
  operator `BLOCK_ACTOR`; `active_role=backup` uid1001
  takeover tuple identik sekali, aktor asli Izzudin
  dipertahankan di tuple DB settled, acting Ridwan, nol
  kredit kedua; evidence berbeda ditolak konflik tuple.
- **CLI kedua tree di eksekutor wg:** direct v2 via
  bayarQR, direct wg via paylist, handoff wg→v2 +
  closure, handoff v2→wg + closure — semua settle tepat
  sekali (regresi `BLOCK_NON_EXECUTOR` audit90 tidak
  muncul pada basis CLI audit91).
- **Scan record asli:** `journal-reconcile` read-only
  PASS anchor exact + divergensi kedua billing atas
  tuple/marker yang benar-benar diterbitkan run ini;
  invarian seed 918/919/920 lestari, total outbox
  attempts 0.

## Run gagal dipertahankan

- Run1 33/9: notify v2 401 — tabel seed `paylist_config`
  v2 lahir di harness sesudah grant web per-tabel, jadi
  user web tidak punya grant tabel itu. Perbaikan runner:
  tabel seed dibuat sebelum grant. Crash/settlement
  handoff+helper sudah PASS di run1.
- Run2 32/10 + run3 36/6: (a) grant web mengecualikan
  `paylist_manual_releases` total → cek klaim spent
  fail-closed A37, route-hold wg tidak terbentuk;
  perbaikan: SELECT saja tabel operasi/manual untuk
  matcher, tulis tetap writer otoritas. (b) anchor owner
  backup BLOCK operator berikutnya — perbaikan butir 3
  di atas. Bukan temuan produksi; keduanya cacat
  harness/overlay staging yang ditutup sebelum PASS.

## Residual / batas jujur

- Basis `final/` bergerak paralel (CLI/anchor); hash
  teruji tercatat di atas. Merge akhir tiga bagian wajib
  dibuktikan satu tree + rerun composed singkat bila
  hash basis berubah dari yang teruji.
- `paylist_apply.php` commit ekonomi wg belum lewat
  helper otoritas (pola sama `qris_apply` pra-audit91);
  UNKNOWN sesudah commit ekonomi teruji tujuan v2 saja.
- Rekonsiliasi gagal = fault injection baca, bukan
  outage DB/host sungguhan; crash = SIGKILL proses CLI
  di titik bernama, bukan mati host/disk.
- Scan divergensi masih COUNT sebelum/sesudah di bawah
  lock otoritas tunggal; snapshot RO konsisten dan
  inventaris marker legacy produksi = gerbang F0 lain,
  tidak diklaim di sini.
- Provisi OS/authority produksi, backup konsisten +
  restore, ingress fence g57, DDL, GO owner: tetap
  BLOCKED/UNKNOWN register audit90. Containment ON,
  checkout OFF, D35 OFF, B14/CAPTURE false,
  `min_writer_version=1` where installed, Tripay +
  registry lintas DB umum deferred, 918/919/920 lestari,
  antrean device tidak disentuh.

## Berkas

Di `audit91-work/composed/`: `build-composed.py`,
`final/` overlay (authority kedua tree + qris_apply),
`composed.patch`, `composed-harness.php`,
`composed-run.sh`, `composed-gen-config.py`,
`composed-run1..4.log`. Runner di laptopgrt2:
`/root/audit91-composed-work/` (tree audit89 final dari
`/root/audit89-work/final`).
