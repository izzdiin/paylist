# Audit92 WG — UNKNOWN sesudah commit ekonomi Warganet

Status: **PASS staging terisolasi targeted 26/0 (runner 13/0 +
harness 13/0), run1 18 Des 2026 20:12–20:16 WIB laptopgrt2;
keseluruhan Paylist tetap NO-GO/HOLD, RELEASE HOLD/OFF.**
Bukan izin merge/release/deploy/pilot/membuka jendela, bukan GO.
Produksi, deV2 live, device tidak disentuh; tidak publish/post,
nol pembayaran/dispatch live. Menjawab re-audit audit91
`review-7841267958.txt` butir 2 saja (butir 1 takeover =
kerja saudara di `../takeover/`, tidak disentuh di sini).

## Basis + temuan awal

`paylist_apply.php` WG final terbaru tidak ada di
audit91/composed maupun audit88 parity (keduanya hanya overlay
authority + `qris_apply.php`); tree yang dipakai composed
adalah audit89 final. Basis diambil dari sana:
`audit89-work/final/paylist/paylist_apply.php` sha256
`fdf90c6a01e27e727c34c3d66a890a3aa33441c923ead30a8e9e87dfa53e98a4`
(identik audit87-integrated), disalin sebagai
`paylist_apply.orig.php`.

Jujur soal keadaan awal: commit ekonomi WG **sudah** lewat
`paylist_release_authority_commit` bila otoritas aktif sejak
audit86 (kedua cabang reguler + topup), dan ack hilang sudah
melempar `PaylistCommitUnknownException` (audit87) yang
ditangkap `paylist_release_apply_with_reconcile`. Yang belum
setara `qris_apply.php` audit91-composed
(`2ba49937a2d340f878fec9347378eea3035553f08a82d2a22a423e6115a3b8e7`):
`paylist_apply` sendiri melempar exception, bukan mengembalikan
tri-state `applied=null` — pemanggil langsung yang menelan
exception bisa menyimpulkan `applied=false`/nol kredit, persis
yang dilarang review. Port minimal menutup celah itu di jalur
ekonomi aktual, bukan menulis ulang commit.

## Perubahan (`wg.patch`, build reproduksibel `build-wg.py`)

Hasil `final/paylist/paylist_apply.php` sha256
`23e5c56154c9fbe446866258fda7fedc0d35923bc21839e7e25d856fb8425076`:

1. Cabang reguler + cabang topup: catch
   `PaylistCommitUnknownException` (dijaga `class_exists`,
   pola qris) mengembalikan `applied=null` +
   `commit_status=UNKNOWN` + `authority_decision=UNKNOWN_COMMIT`
   + note `UNKNOWN commit ekonomi: …`, tanpa rollback, tanpa
   klaim nol kredit. Pemanggil lama tetap kompatibel:
   `paylist_release_apply_with_reconcile` sudah menangani
   `applied===null`, otoritas merekonsiliasi tuple persis.
2. Wrapper `paylist_apply_payment`: hasil `applied===null`
   langsung dikembalikan, tidak pernah masuk retry
   deadlock/transaksi utuh (kredit kedua).
3. Non-otoritas dipertahankan persis: tanpa otoritas aktif
   tetap `$db->commit()` biasa; kelas exception hanya ada bila
   `release_authority.php` dimuat; catch `Throwable` lama
   (`applied=false` + rollback + catatan karantina) utuh.

Authority basis uji: audit91 merged-final
`8b7626d342e7674d9bf1bd54bc94925fc621396616b6c89b1b1b7350624bedc9`
(kedua tree identik) + containment merged-final + tree audit89
final + helper poin/kontak deV2 terpin hash (sama composed).
Bila fix takeover butir 1 mengubah authority dari hash ini,
merge akhir wajib rerun targeted ini di atas hash baru.

## Harness iso (`wg-run.sh` + `wg-harness.php`, log `wg-run1.log`)

Topologi sama composed, nama/subnet terpisah agar tidak tabrakan
kerja saudara: network `a92w-net` 172.28.0.0/16, DB wg .98
server_id 9101 skema staging schema-only, DB v2 .99 server_id
9102 skema deV2 + DDL tuple, executor .100 kedua tree +
authority, non-executor .101 bayarQR saja tanpa provisi.
RO/writer scoped REQUIRE SSL, web uid1002/gid1006 disjoint
operator 1000/backup 1001/grup authority 1005, grant web
least-privilege. Config iso: genesis `release_enabled=false`,
lalu enabled hanya di dalam iso untuk uji (produksi tetap OFF).
Secret acak per run, dibuang cleanup; container/network/secret
sisa 0 terverifikasi. Runner di laptopgrt2:
`/root/audit92-wg-work/`.

Hasil harness 13/0:

- **1a–1b non-otoritas:** ingress WG nominal positif valid
  Rp172.111 → HTTP 200 ambiguous karantina durabel nol kredit;
  duplikat tepat 1 baris, ekonomi tak berubah.
- **2a–2c UNKNOWN:** direct WG `ack_lost:2` (commit bind #1,
  commit ekonomi #2) + `RECONCILE_FAIL=1` (baca rekonsiliasi
  tidak tersedia) → `applied=null`, `commit_status=UNKNOWN`,
  `authority_decision=UNKNOWN_COMMIT`. Ekonomi ternyata commit
  tepat sekali: PAID, ledger tepat 1×Rp170.000, poin UNPAID
  7→17 (+10), masa 5→35, outbox WG wa+mikrotik pending
  attempts 0 — nol dispatch.
- **3a–3c backup retry:** Ridwan uid operator `BLOCK_ACTOR`
  nol efek; `active_role=backup` uid1001 retry tuple persis →
  takeover sekali, aktor asli Izzudin dipertahankan di tuple DB
  settled, acting Ridwan, ledger/poin/masa/outbox tak berubah
  (nol kredit kedua); evidence berbeda ditolak
  `BLOCK_ORIGIN_CONFLICT` nol kredit kedua.
- **4a–4b normal:** direct WG tanpa injeksi `applied=true`
  tepat sekali (ledger 1×Rp140.000, poin 17, masa 35, outbox
  2 pending); retry tuple identik idempoten.
- **5a–5b:** `journal-reconcile` read-only PASS atas record
  asli run ini; invarian seed 918/919/920 lestari kedua DB;
  total outbox WG attempts 0.

## Residual / batas jujur

- Rekonsiliasi gagal = fault injection baca
  (`RECONCILE_FAIL`), ack hilang = injeksi sesudah commit
  sungguhan di iso; bukan outage DB/host/disk sungguhan, bukan
  kill koneksi. Cabang topup ikut diport + lint, tetapi harness
  targeted hanya menguji cabang reguler (jalur ekonomi yang
  diminta review); topup UNKNOWN NOT RUN.
- Basis authority hash di atas; fix takeover butir 1 saudara
  belum termasuk — rerun targeted wajib bila hash berubah saat
  merge. Broad suite 59+71+42 tidak diulang (sesuai review).
- F0 tetap: backup WG konsisten + restore iso, ingress fence
  g57, provisi produksi, DDL, GO owner — BLOCKED/FAIL register
  audit91, tidak diklaim di sini. Containment B ON, checkout
  OFF, D35 OFF, B14/CAPTURE false, Tripay + registry lintas DB
  umum deferred, antrean device tidak disentuh.

## Berkas

Di `audit92-work/wg/`: `final/paylist/paylist_apply.php`,
`paylist_apply.orig.php`, `build-wg.py`, `wg.patch`,
`wg-harness.php`, `wg-run.sh`, `wg-gen-config.py`,
`wg-run1.log`, `wg.md`, `wg-manifest.txt`.
