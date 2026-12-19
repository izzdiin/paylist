# Audit91 bagian CLI — staging iso, 18 Des 2026

Status: **PASS staging terarah 59/0 (runner 16/0 + harness
43/0), run5 19:26:51 WIB laptopgrt2. Keseluruhan tetap
NO-GO/HOLD, RELEASE HOLD.** Bukan GO, bukan izin merge/
release/deploy/pilot/jendela. Produksi tidak disentuh/
dipatch, nol pembayaran/dispatch live, device tidak diubah.
Menjawab re-audit audit90 `review-7839601958.txt` poin 1
saja; poin anchor/composed/F0 bagian lain.

## Regresi + perbaikan (6 berkas final)

Audit90 `bayarQR/containment_release.php` membuka writer
hardcoded `treeBilling90='v2new'` sebagai entry otoritas;
otoritas mengidentifikasi billing dari pin entry dan
menolak `cur != executor_billing (warganet)` =
`BLOCK_NON_EXECUTOR` untuk release CLI sah dari bayarQR
(direct v2/handoff/closure). Pin eksekutor tidak
dilemahkan.

1. **Entry eksekutor terpin**
   `paylist_release_authority_cli_executor_conn()`:
   billing selalu `executor_billing` config, kind **RO
   scoped** (SELECT-only skema eksekutor, REQUIRE SSL/TLS
   CA+verify-host, pin schema/server_id/hostname,
   CURRENT_USER, sesi read-only, grant scoped terverifikasi
   `billing_conn`). Otoritas hanya membaca identitas pin
   dari entry; writer tujuan/origin scoped dibuka sendiri
   per destination/origin di bawah lock. Uid wajib
   operator/backup terdaftar (union, bukan peran aktif —
   aktor peran non-aktif ditolak otoritas aktor), uid web
   ditolak. Tanpa `db_config` primer web.
2. **Destination/callback/dialect scoped**: plain release
   destination eksplisit billing tree di
   `containment_b.php` (`v2new`/`qris`,
   `warganet`/`paylist`); handoff destination default
   tree; direct/handoff `callback_dialect` dari nama
   callback divalidasi otoritas terhadap dialek
   destination **sebelum** divergensi/writer/prepare/
   reservasi — mismatch `BLOCK_DIALECT_MISMATCH` nol
   kredit journal diam, gunakan CLI tree dialek tujuan di
   host eksekutor sama. Closure tree = dialek tujuan
   (validator tuple tujuan), origin non-eksekutor wajib
   `--origin-billing` eksplisit, origin eksekutor default.
3. **RO list per tree**: `--list` tetap RO billing tree
   (bayarQR antrean `qris_notif_log`, paylist
   `paylist_log`), gate uid operator/backup; `cli_conn`
   kini juga menolak uid di luar union operator/backup.
4. **Owner anchor operator/backup** (temuan run3
   gabungan CLI+anchor): anchor diganti atomik tiap
   append sehingga owner = aktor penulis; baca anchor
   menerima owner operator ATAU backup terdaftar + grup
   authority 0660 tanpa bit other. Tanpa ini takeover
   backup membuat anchor "korup" bagi operator berikutnya.

Basis final gabungan: `release_authority.php` +
`containment_release.php` versi anchor audit91 di atas
audit90, `containment_b.php` audit89.
`build-audit91-cli.py` menerapkan perbaikan CLI di atas
final anchor (assert penggantian) — jangan jalankan build
anchor saja sesudahnya. `audit91-cli.patch` sha256
`d7c1321c…0920` (authority/release vs final anchor
`b37b2786/dc0729fe/707f0d3b`, containment_b vs audit89;
`git apply` atas basis itu mereproduksi hash final).

Hash final teruji run5:
- `release_authority.php` kedua tree identik
  `4489b860e39237f49c7b6634b015666f62b024c7fc7d8af9593655105ac4ef76`
- `bayarQR/containment_release.php`
  `7ca010e1932a57267dbba44296eea61db05645e157034264701d83187eedb94c`
- `paylist/containment_release.php`
  `406e86125d9c61ad3aa03f2d469d572671167d1763cc9e6cf3ff7f012271e578`
- `bayarQR/containment_b.php`
  `398465c2ff6aea496a37a4d89a650e5cdb8843bd5c27003cf37c22ccd0c36b68`
- `paylist/containment_b.php`
  `2a860ef51575c191cf9eaa9d81323dc7ee88e666c3a91a40aabdc099f25f32d2`

## Topologi iso run5

Network baru `a91-net` 172.26.0.0/16, mounts `[]`: DB WG
172.26.0.98 server_id 9001 skema staging schema-only
`warganet_staging`, DB v2 172.26.0.99 server_id 9002
skema deV2 + DDL tuple qris, executor 172.26.0.100 kedua
tree final + config/journal/lock/anchor/CA di luar
webroot (authority 0770 grup 1005, config 0640,
journal/lock/anchor 0660), non-executor 172.26.0.101
kedua tree tanpa provisi. `db_config.php` executor +
non-executor host/kredensial **salah**, 0640 root:grup-web
1006 — operator uid1000/backup uid1001 terbukti tidak bisa
membaca, CLI tetap jalan. RO/writer per skema
`REQUIRE SSL` scoped (RO SELECT, writer
SELECT/INSERT/UPDATE/DELETE skema sendiri; USAGE *.*
saja), TLS CA per host SAN IP+DNS, helper poin/kontak
asli deV2 terhash. Secret acak per run, cleanup
container/network/secret sisa 0.

## Bukti run5 (59/0)

- **List RO per tree**: bayarQR hanya antrean v2
  (`matched_id_proforma`), paylist hanya WG
  (`matched_id_payment`); backup uid1001 kedua tree;
  wrong UID1003 `BLOCK_ACTOR`, web UID1002 BLOCK.
- **Direct**: operator plain bayarQR v2 applied
  `authority_billing=warganet destination=v2new` PAID
  ledger tepat 1×Rp111.000 poin 7→17 masa 35; retry
  idempoten; evidence beda `BLOCK_ORIGIN_CONFLICT`.
  Operator plain paylist WG applied 1×Rp112.000 retry
  idempoten. Eksplisit `--destination-billing=v2new`
  applied. Outbox v2 4 pending attempts 0 nol dispatch.
- **Dialect mismatch** kedua arah
  `BLOCK_DIALECT_MISMATCH` nol kredit journal diam;
  sesudahnya tree benar applied tanpa reservasi yatim.
- **Pin tidak dilemahkan**: probe entry writer v2new lama
  `BLOCK_NON_EXECUTOR` nol kredit, lalu plain bayarQR
  tuple sama applied tepat sekali. Pin hostname
  eksekutor salah `BLOCK_PIN_MISMATCH`; destination v2
  disabled `BLOCK_DESTINATION_DISABLED`; pulih applied.
- **Wrong UID/host/peran**: UID1003 `BLOCK_ACTOR`, web
  UID1002 BLOCK, backup saat active operator +
  operator saat active backup `BLOCK_ACTOR`, backup uid
  operator `BLOCK_ACTOR`; non-executor kedua tree
  release+list `BLOCK_DISABLED`.
- **Takeover**: operator plain bayarQR UNKNOWN
  `applied=null` (ack_lost + reconcile-fail fault
  injection staging, ekonomi nol), backup Ridwan uid1001
  plain bayarQR takeover applied tepat 1×Rp118.000 aktor
  tuple asli Izzudin, retry idempoten.
- **Handoff dua arah + closure/retry**: WG→v2 bayarQR
  default destination applied 1×Rp119.000 retry
  idempoten, closure takeover backup via bayarQR
  (origin eksekutor default) + retry idempoten;
  v2→WG paylist default destination applied
  1×Rp120.000 retry idempoten, closure via paylist
  `--origin-billing=v2new` + retry idempoten, closure
  evidence beda BLOCK. Nol kredit origin.
- Journal reconcile read-only final ok seq 44 anchor
  exact, config final enabled kedua destination active
  operator fault off, 918/919/920 lestari kedua DB.

Run gagal dipertahankan: run1 grant-check USAGE +
genesis `journal_anchor_provisioned` (harness/runner),
run2 placeholder INSERT harness + DB wait, run3
anchor owner backup + asersi list, run4 closure tree
dialek tujuan. Bukan kegagalan kredit ganda; semua nol
kredit pada jalur BLOCK.

## Residual

Provisi produksi OS/authority/off-host, DDL, rute/device
aktual, backup/restore produksi, GO owner: tetap
BLOCKED/UNKNOWN register audit90. Hold/log seed harness
sintetis (route-hold note persis, bukan ingress live);
UNKNOWN fault injection baca, bukan outage DB sungguhan.
Release manual tetap global OFF di produksi sampai
gerbang F0/F1 + GO owner terpisah.

Artefak: `build-audit91-cli.py`, `audit91-cli.patch`,
`audit91-cli-run.sh`, `audit91-cli-harness.php`,
`audit91-cli-gen-config.py`,
`audit91-probe-nonexecutor.php`, log run1–run5,
`audit91-cli-manifest.txt`, `final/` 6 berkas berubah.
