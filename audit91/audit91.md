# Audit91 terintegrasi — CLI eksekutor + anchor freshness + composed, staging 18 Des 2026

Status: **PASS staging terarah poin 1–3 re-audit audit90;
keseluruhan tetap NO-GO/HOLD, RELEASE HOLD.** Bukan GO,
bukan izin merge/release/deploy/pilot/membuka jendela.
Produksi tidak disentuh/dipatch, nol pembayaran/dispatch
live, device tidak diubah. Menjawab re-audit audit90
`review-7839601958` poin 1 (CLI), 2 (anchor), 3 (uji
gabungan final singkat). Basis head PR #8
`12aceb456fdc23597105c118397e751ff00519f1` (audit90).
Jendela owner Warganet 18 Des 22:00–23:00 WIB preflight
20:30; v2New 19 Des 02:00–03:30 hanya bila Warganet
terlaksana/terverifikasi DAN gerbangnya sendiri lulus.
Satu gerbang wajib FAIL = tidak dibuka, tanpa reschedule
otomatis.

## 1. CLI eksekutor kedua tree — PASS 59/0

Detail `cli.md`. Run5 19:26:51 WIB laptopgrt2: runner
16/0 + harness 43/0, cleanup iso sisa 0. Run1–4 gagal
harness/anchor-owner/closure dipertahankan apa adanya.

Regresi audit90 ditutup: `bayarQR/containment_release.php`
tidak lagi membuka writer hardcoded `v2new` sebagai entry
otoritas yang menolak release CLI sah dari bayarQR dengan
`BLOCK_NON_EXECUTOR`. Entry eksekutor terpin
`paylist_release_authority_cli_executor_conn()`: billing
selalu `executor_billing` config, kind RO scoped
(SELECT-only skema eksekutor, REQUIRE SSL/TLS CA +
verify-host, pin schema/server_id/hostname, CURRENT_USER,
sesi read-only, grant scoped terverifikasi); otoritas
hanya membaca identitas pin dari entry, writer
tujuan/origin scoped dibuka sendiri per
destination/origin di bawah lock. Uid wajib
operator/backup terdaftar (union; aktor peran non-aktif
ditolak otoritas aktor), uid web ditolak, tanpa
`db_config` primer web (db_config executor +
non-executor sengaja salah 0640 grup web, operator/backup
terbukti tidak bisa membaca, CLI tetap jalan).

Destination plain eksplisit billing tree; handoff
destination default tree; `callback_dialect` divalidasi
terhadap dialek destination sebelum
divergensi/writer/prepare/reservasi — mismatch dua arah
`BLOCK_DIALECT_MISMATCH` nol kredit journal diam, tree
benar sesudahnya applied tanpa reservasi yatim. Closure
tree = dialek tujuan, origin non-eksekutor wajib
`--origin-billing` eksplisit. `--list` tetap RO per tree
(bayarQR antrean `qris_notif_log`, paylist `paylist_log`),
gate uid operator/backup.

Bukti: direct bayarQR→v2 applied
`authority_billing=warganet destination=v2new` PAID ledger
tepat 1×Rp111.000 poin 7→17 masa 35, retry idempoten,
evidence beda `BLOCK_ORIGIN_CONFLICT`; direct paylist→WG
1×Rp112.000; probe entry writer v2new lama tetap
`BLOCK_NON_EXECUTOR` nol kredit (pin tidak dilemahkan);
pin hostname salah `BLOCK_PIN_MISMATCH`; destination
disabled `BLOCK_DESTINATION_DISABLED`; wrong UID/web/
peran non-aktif `BLOCK_ACTOR`; non-executor kedua tree
`BLOCK_DISABLED`; takeover backup Ridwan uid1001 sesudah
UNKNOWN operator applied tepat 1×Rp118.000 aktor tuple
asli Izzudin; handoff WG→v2 1×Rp119.000 + closure
takeover backup, v2→WG 1×Rp120.000 + closure
`--origin-billing=v2new`, semua retry idempoten nol
kredit origin. Journal reconcile read-only final ok seq
44 anchor exact, 918/919/920 lestari kedua DB, outbox
pending attempts 0 nol dispatch.

## 2. Anchor freshness recovery — PASS 71/0

Detail `anchor.md`. Run 19:09–19:13 WIB laptopgrt2:
runner 6/0 + harness 65/0, cleanup sisa 0.

Celah audit90 ditutup: reconcile tidak lagi memanggil
anchor verify `allowMissing/allowBehind` lalu menulis
anchor baru sesudah scan divergensi lulus. Journal yang
dipotong in-place ke prefix valid + anchor hilang kini
tidak diberkati: scan DB tidak membuktikan freshness.

- Provisioning satu kali vs recovery established dipisah
  total lewat config `journal_anchor_provisioned` (bool;
  absen = belum provisioning; non-bool = BLOCK).
  `--journal-anchor-provision` hanya flag belum true DAN
  anchor absen; `--journal-anchor-recover` hanya flag
  `true` terpin owner DAN anchor missing/behind/corrupt;
  anchor exact tidak ditulis ulang; ahead/diverged =
  BLOCK tail-loss. `release_enabled=true` tanpa flag
  `true` = BLOCK di jalur release.
- `--journal-reconcile` + `--journal-identity` read-only
  murni: melaporkan `anchor_status`
  exact|missing|behind|ahead|diverged|corrupt + seq/head
  journal dan anchor + scan divergensi, tidak pernah
  menulis journal/anchor/config/DB. Missing/behind/
  corrupt hasil `BLOCK_JOURNAL_STALE` walau scan lulus.
  `allowMissing`/`allowBehind` dihapus; verify strict
  hanya anchor persis tail.
- Repair wajib CLI operator (backup/web ditolak),
  `release_enabled=false` dicek ulang di bawah lock
  bersama digest config + flag, `--trusted-recorded-seq`
  + `--trusted-recorded-head` wajib persis tail journal,
  divergensi tuntas lulus. Tanpa/tertinggal/di-depan
  trusted = BLOCK tanpa re-anchor, journal+anchor
  dipreservasi. Anchor korup dikarantina
  `.corrupt-<ts>-<pid>`. Gagal tulis anchor = BLOCK,
  journal utuh, release tetap disabled.
- Restore diperketat: operator + disabled, trusted yang
  disuplai wajib persis tail kandidat; tanpa anchor sah
  restore wajib trusted record independen persis
  kandidat termasuk saat journal aktif valid; anchor
  korup dikarantina; gagal verifikasi/tulis anchor
  post-swap = BLOCK release tetap disabled.
- Manifest backup membawa `trusted_record`
  {seq, head_sha256, source} divalidasi persis manifest.
  Anchor+backup dari snapshot basi yang sama tidak
  membuktikan freshness satu sama lain: seq/head wajib
  dicatat off-host terpisah saat sehat, itulah yang
  diatestasi operator. Backup wajib anchor exact.
- Anchor owner operator/backup: append mengganti anchor
  atomik sehingga owner = aktor penulis; baca anchor
  menerima owner operator ATAU backup terdaftar + grup
  authority 0660 tanpa bit other. Takeover backup tidak
  membuat anchor "korup" bagi operator berikutnya.

Skenario teruji: provisioning/recover ditolak pada flag/
trusted/aktor/enabled salah, gagal tulis anchor lalu
PASS, truncasi in-place prefix valid sesudah reservasi
journal-only R2 (reconcile BLOCK tanpa re-anchor, retry
konflik origin ditolak journal utuh, restore stale/tanpa
trusted BLOCK, restore segar persis trusted PASS),
anchor behind/korup/ahead, lock-loss inode baru BLOCK,
invarian 918/919/920, provenance dipertahankan append.
Runbook operator release OFF ada di `anchor.md`.
Residual prosedural: kode memaksa atestasi eksplisit
operator + disabled + divergensi + provenance, tetapi
tidak bisa membuktikan head yang disuplai berasal dari
catatan independen; runbook adalah kontrolnya.

## 3. Composed gabungan final — PASS 42/0 + rerun merged

Detail `composed.md`. Run4 19:22–19:26 WIB laptopgrt2:
runner 13/0 + harness 29/0, cleanup sisa 0. Run1 33/9,
run2 32/10, run3 36/6 dipertahankan (grant harness +
anchor owner backup, ditutup sebelum PASS).

- Reserve-before-handoff: `prepare` dipecah
  `prepare_resolve` (baca hold origin RO, nol tulis
  durabel) + closure create insert log tujuan
  `audit87-handoff:<origin_hash>` idempoten yang hanya
  dijalankan otoritas sesudah reservasi origin durabel,
  lalu baris tujuan dibaca ulang divalidasi persis
  origin/tuple. SIGKILL `before_reservation` rc137: log
  tujuan 0 reservasi 0 nol kredit; SIGKILL
  `after_reservation_before_handoff`: reservasi 1 log 0
  nol kredit; retry tuple identik applied tepat sekali
  closure tanpa replay. Orphan pra-audit91 tetap BLOCK
  scan divergensi, tidak dihapus/di-replay/diberkati.
- UNKNOWN sesudah commit ekonomi: commit
  `qris_apply_payment` lewat
  `paylist_release_authority_commit` bila otoritas aktif;
  ack hilang sesudah commit = `applied=null` UNKNOWN,
  bukan klaim rollback. Teruji `ack_lost:2` +
  reconcile-fail: ekonomi commit tepat sekali PAID
  ledger 1×Rp180.000 poin 7→17 masa 35 outbox 4 pending,
  takeover backup tuple identik sekali aktor asli
  Izzudin, evidence beda ditolak.
- Ingress positif kedua billing: notify WG Rp141.891 +
  v2 Rp146.927 → HTTP 200 ambiguous karantina durabel
  nol kredit, duplikat tepat 1 baris, heartbeat logged,
  tanpa secret 401 nol baris.
- Web pool disjoint: uid web baca
  config/journal/lock/CA + list authority + tulis source
  semua Permission denied, CLI release uid web
  `BLOCK_ACTOR`, user DB web tanpa akses skema lain,
  tanpa tulis tabel operasi, tanpa DELETE;
  non-executor tanpa provisi akhir.
- Helper asli deV2: ISOLIR poin 7→12 masa 5→35 ledger
  1×Rp150.000 outbox 4 pending attempts 0.
- CLI kedua tree di eksekutor WG: direct v2 via bayarQR,
  direct WG via paylist, handoff dua arah + closure —
  semua tepat sekali, `BLOCK_NON_EXECUTOR` audit90 tidak
  muncul. Scan record asli reconcile read-only PASS
  anchor exact, 918/919/920 lestari.

Residual composed: `paylist_apply.php` commit ekonomi WG
belum lewat helper otoritas (UNKNOWN teruji tujuan v2
saja); reconcile-fail = fault injection baca bukan
outage sungguhan; crash = SIGKILL proses CLI bukan mati
host/disk; scan divergensi COUNT sebelum/sesudah di
bawah lock otoritas tunggal, snapshot RO konsisten +
inventaris marker legacy produksi gerbang F0 lain.

## Hash final gabungan terverifikasi

Tiga bagian dikerjakan paralel dengan hash teruji
berbeda (CLI authority `4489b860…`, composed authority
`76d2584a…`, anchor composite `3a507f5a…`). Tree final
gabungan `merged-final/` dibangun deterministik: final
CLI+anchor (`4489b860…`, memuat anchor freshness +
anchor-owner operator/backup sempit) + patch composed
reserve-before-handoff/crash-inject + `qris_apply`
UNKNOWN (`2ba49937…`). Diff merged vs composed teruji
`76d2584a…` hanya refactor anchor-owner (validator
operator/backup terdaftar, lebih sempit dari semua
`cli_actor_uids`); diff merged vs CLI final hanya
tambahan composed. Rerun composed atas tree merged
persis (`composed-run5-merged.log`, containment CLI final
`7ca010e1…`/`406e8612…`, authority merged `8b7626d3…`,
qris_apply `2ba49937…`): **PASS 42/0 runner 13/0 harness
29/0 rc=0 19:33:37 WIB, cleanup container/network/secret
iso sisa 0.**

Hash `merged-final/` (kedua tree authority identik):

- `bayarQR/release_authority.php` +
  `paylist/release_authority.php`
  `8b7626d342e7674d9bf1bd54bc94925fc621396616b6c89b1b1b7350624bedc9`
- `bayarQR/containment_release.php`
  `7ca010e1932a57267dbba44296eea61db05645e157034264701d83187eedb94c`
- `paylist/containment_release.php`
  `406e86125d9c61ad3aa03f2d469d572671167d1763cc9e6cf3ff7f012271e578`
- `bayarQR/containment_b.php`
  `398465c2ff6aea496a37a4d89a650e5cdb8843bd5c27003cf37c22ccd0c36b68`
- `paylist/containment_b.php`
  `2a860ef51575c191cf9eaa9d81323dc7ee88e666c3a91a40aabdc099f25f32d2`
- `bayarQR/qris_apply.php`
  `2ba49937a2d340f878fec9347378eea3035553f08a82d2a22a423e6115a3b8e7`

Patch: `audit91-anchor.patch` sha256 `550f9051…`,
`audit91-cli.patch` `d7c1321c…`, `composed.patch`
`5bb65ece…` (memuat CLI+anchor+composed vs audit90).
Build reproduksibel `build-audit91-anchor.py`,
`build-audit91-cli.py`, `build-composed.py` (assert
penggantian; jangan jalankan build anchor saja sesudah
CLI/composed).

## Restore terisolasi v2New — PASS (audit90-C lanjutan)

Detail `restore-v2new.md`. 18 Des 15:39–15:48 WIB,
otorisasi owner 15:38: unduh
`crypt:2026-12-18/mariadb-all.sql.gz` 29.323.317 byte
persis dari stbjkt ke laptopgrt2 (streaming, tidak
disimpan di stbjkt/VM), SHA256 `dfde9193…`, ekstrak
hanya DB `v2` 16.069.982 byte SHA256 `066228b0…`,
backup+ekstrak mode 600 direktori 700 terpreservasi
jangan dihapus tanpa izin owner. Restore iso container
network-none MariaDB 10.5.28: run1 FAIL kesiapan, run2
deviasi header TZ, run3 final PASS rc=0 62 detik,
`CHECK TABLE` semua OK, cleanup sisa 0, hash backup
sesudah = sebelum. Invarian: 41 tabel InnoDB 0
view/trigger/routine/event, payment 371 UNPAID semua,
proforma PAID 263/UNPAID 11, pelanggan PAID 15/UNPAID 8/
UNSUBSCRIBE 2/SUSPEND 1, qris_notif_log 6.509 max 6.769
match logged 6.488/matched 21 ambiguous-unapplied 0/0,
918/919/920 `logged` amount/applied NULL device g57,
heartbeat 2 rute terakhir snapshot 00:55:04 WIB.
Kohort49 N/A untuk v2 (definisi Warganet).
Containment/checkout tidak terbaca dari dump (tidak ada
kolom flag). Konsistensi lintas-skema all-databases
UNKNOWN (hanya v2 diuji sesuai izin); jeda heartbeat
snapshot 00:55 vs dump 02:00 UNKNOWN sebabnya. Produksi
tidak dimutasi.

## Inventaris g57 owner — tercatat, tanpa klaim lebih

Detail `g57-owner.md`. Owner 18 Des 19:08–19:10 WIB:
Paylist v2.3 label g57, antrean bersih, 4 rute aktif
(Netter shopeepay, warganet, v2New(Netter), mybca
paket+keyword sesuai screenshot owner), notifikasi app
Off, no permissions, kegagalan 18:37 heartbeat bca
mobile DNS bill.netterhome.net. Battery optimisation /
notification access TIDAK terbukti — tidak diklaim.

## Register NO-GO/HOLD

PASS staging: CLI 59/0, anchor 71/0, composed 42/0 +
rerun merged, restore iso v2New PASS, inventaris g57
owner tercatat.
BLOCKED/FAIL/UNKNOWN residual:

- Backup konsisten segar Warganet (tabrakan cron 04:30
  vs sync, restore segar) — belum terbukti.
- Ingress hold kedua billing FAIL/ABSENT, demonstrasi
  pause/rollback/resume NOT RUN.
- Provisi produksi OS/authority/off-host (user/group/
  pool web, direktori authority, trusted record off-host
  berkala, backup journal off-host, config
  `journal_anchor_provisioned=true` sesudah provisioning)
  — Fase 1 sesudah GO, belum ada.
- DDL qris tuple produksi, rute/device aktual di luar
  inventaris owner (battery/notification access g57
  tidak terbukti, Aquos bukan bersih, ZTE UNKNOWN).
- Marker legacy 85/86 inventaris produksi, snapshot RO
  konsisten scan, `paylist_apply` UNKNOWN commit WG.
- GO owner belum ada.

Containment ON, checkout OFF, D35 OFF, B14/CAPTURE
false, `min_writer_version=1` where installed, Tripay +
registry receipt lintas DB umum deferred, release manual
global OFF produksi, 918/919/920 lestari, antrean device
tidak disentuh. Satu gerbang wajib FAIL preflight =
jendela tidak dibuka, cron/rute/backup tidak dijeda,
NO-GO tanpa reschedule otomatis.
