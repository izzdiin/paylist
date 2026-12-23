# Audit90 bagian B — finaltree (poin 3–4 review-7832932714)

Status: **PASS staging iso terarah 41/0. Keseluruhan tetap
NO-GO/HOLD, RELEASE HOLD.** Bukan izin merge/release/deploy/
pilot/jendela. Produksi tidak disentuh/dipatch, tidak ada
publish/post/device, nol pembayaran/dispatch live. Menjawab
poin 3–4 re-audit audit89 saja; poin 1–2/5–6 di luar bagian B.

Hasil akhir run3 (18 Des 2026 14:12:03 WIB, laptopgrt2):
`AUDIT90-B finaltree PASS=41 FAIL=0 (runner=14/0 harness=27/0)`,
cleanup container/network/secret iso sisa 0 terverifikasi.
Run1 25/1 (fatal harness: kolom INSERT matched kurang satu
placeholder, fase legacy tetap 10/0) dan run2 39/2 (injeksi
`ack_lost:2` tidak mengenai commit otoritas mana pun sehingga
operator langsung applied — takeover sesudahnya tetap terbukti
idempoten) dipertahankan apa adanya, tidak dihapus/ditimpa.

## Topologi + provenans

Network iso baru `a90ft-net` 172.24.0.0/16 (`staging-net` tidak
diubah), mounts `[]`: DB wg 172.24.0.98 server_id 9001 skema
schema-only `warganet_staging`, DB v2 172.24.0.99 server_id
9002 skema deV2 `dev2-schema.sql`
(sha256 6337f236…be98a) + DDL tuple qris iso, executor
172.24.0.100 (paylist+bayarQR+authority config/journal/lock/CA
di luar webroot), non-executor 172.24.0.101 (bayarQR saja,
tanpa provisi). User DB RO/writer `REQUIRE SSL` scoped per
skema, TLS CA per host, config validator v3 executor
warganet, dialect paylist/qris, actors Izzudin uid1000 /
Ridwan uid1001 disjoint. Secret acak per run, terhapus cleanup.

Tree final audit89 persis, diverifikasi hash di runner:
`qris_apply.php` 07fcb6d4…2285, `release_authority.php`
2b76bac6…8e0 (sama manifest audit89).

Helper asli, BUKAN stub +2 audit89-run.sh:127–144:
`functions/poin.php` + `functions/kontak.php` diambil
read-only dari container staging deV2 (stbjkt) 18 Des,
byte persis `finaltree-poin.php`
sha256 5cb9090b…73a2 dan `finaltree-kontak.php`
0c40a4d2…dbc8, dipasang sebagai `functions/poin.php`/
`kontak.php` di kedua host iso, hash digerbang di runner.
Catatan jujur: dump skema deV2 tidak memuat tabel
`poin_status`/`users`/`router`/`paylist_config`; keempatnya
diseed di DB iso (poin_status UNPAID=10/ISOLIR=5/SUSPEND=1
sesuai komentar helper asli, PAID=99 sebagai pembeda uji).
Kode helper-nya asli; isi tabel poin iso adalah seed harness.

## Poin 3 — helper asli + CAS otomatis + takeover UNKNOWN

- **Oracle helper asli jalur otomatis** (baris `matched`
  sintetis, evidence null, containment B ON terassert
  `PAYLIST_CONTAINMENT_B_ACTIVE=true`): pelanggan ISOLIR
  poin 7 masa 5 → PAID, ledger tepat 1×Rp150.000 (base, tanpa
  fee/kode), masa 35, **poin 12 (+5 ISOLIR dari poin_status,
  bukan stub +2=9, bukan UNPAID +10)**. Outbox kontak asli:
  tepat 4 baris pending attempts 0 (2 email + 2 WA penerima
  kedua berbeda), tanpa mikrotik (router fixture absen),
  nol dispatch live. Penanda applied CAS audit89 terisi
  catatan generik jalur otomatis.
- **Duplikat + konkuren CAS**: apply ulang log sama ditolak
  nol efek kedua; 2 apply konkuren atas proforma kedua tepat
  satu menang (kalah rollback "sudah diterapkan proses
  lain"), status lama PAID → **poin +0** helper asli (walau
  poin_status PAID=99), masa 35→65 sekali, ledger total 2,
  outbox log kedua 4. Jadi CAS `applied_at IS NULL AND
  match_status='matched' AND matched_id_*` audit89 tidak
  mematahkan apply biasa/duplikat jalur otomatis.
- **Containment ON**: notify kandidat v2 karantina
  ambiguous nol auto-apply; direct apply baris karantina
  ditolak nol kredit.
- **Backup takeover UNKNOWN tuple asli**: operator Izzudin
  release tujuan v2 dengan injeksi `ack_lost:1` (ack commit
  ikatan tuple hilang sesudah commit) +
  `PAYLIST_AUDIT87_RECONCILE_FAIL=1` (simulasi baca
  rekonsiliasi tidak tersedia — bukan outage DB sungguhan;
  outage DB sudah dibuktikan audit89) → `applied=null`,
  `commit_status=UNKNOWN`, `UNKNOWN_COMMIT`, ekonomi masih
  nol, tuple DB `bound` aktor Izzudin amount persis.
  Backup Ridwan dengan uid operator 1000 → `BLOCK_ACTOR`.
  Sesudah `active_role=backup`, Ridwan uid1001 retry tuple
  identik → `takeover=true`, `original_actor=Izzudin`,
  `acting_actor=Ridwan`, dilunasi tepat sekali: PAID ledger
  1×Rp180.000, poin UNPAID +10 (7→17), masa 35, tuple DB
  settled aktor asli Izzudin idtrx INV- persis. Retry backup
  tuple sama idempoten; evidence berbeda
  `BLOCK_ORIGIN_CONFLICT` nol kredit kedua.

## Poin 4 — WG-only legacy fail-closed, global OFF, ingress/queue

Fase legacy membuang tabel dialek v2 di DB iso
(`qris_release_operations`, `qris_manual_releases`,
`qris_evidence_bindings` — terverifikasi absen via
information_schema), meniru v2 legacy tanpa DDL kandidat:

- Ingress WG kandidat durabel ambiguous karantina nol
  kredit; duplikat dedupe sama tepat 1 baris antrean;
  heartbeat WG logged.
- **Release manual global OFF** (`release_enabled=false`,
  kedua destination false): CLI release WG
  `BLOCK_DISABLED` nol kredit, antrean utuh applied null.
- **WG-only** (`release_enabled=true`, destination warganet
  true, v2new false) dengan tabel dialek v2 absen: tetap
  **fail-closed** `BLOCK_UNVERIFIABLE` ("scan divergensi
  journal-DB billing 'v2new' gagal") nol kredit — cek
  lintas-billing tidak dilemahkan, tidak ada fallback
  otomatis, migrasi WG tidak mengasumsikan v2 siap.
  Keadaan final dikembalikan global OFF kedua destination.
- Ingress v2 legacy tanpa tabel dialek: notify kandidat
  HTTP 200 ambiguous karantina first-delivery, baris antrean
  durabel applied null nol kredit; heartbeat v2 logged.
  Invarian seed 918/919/920 lestari kedua DB iso.

## Batas / residual jujur

- Baris `matched` jalur otomatis adalah seed sintetis
  harness (matcher live first-delivery tetap mengarantina,
  dibuktikan 4a/6h); yang diuji adalah perilaku apply/CAS
  sesudah matched, bukan pelonggaran karantina.
- Rekonsiliasi gagal adalah fault injection baca, bukan
  pemutusan DB/host sungguhan di tengah UNKNOWN.
- Web SAPI iso masih uid1000 (sama audit89); pemisahan OS
  web UID poin 1 dan kelengkapan scan journal poin 2 di
  luar bagian B, tetap blocker re-audit.
- Provisi produksi, DDL qris deV2/produksi, rute/device
  aktual, restore v2New, GO owner: tetap BLOCKED/UNKNOWN
  seperti register audit89. Release manual wajib tetap
  global OFF sampai kedua dependensi remote terverifikasi.

## Berkas + hash

Di `audit90-work/` prefiks `finaltree-` (tanpa menyentuh
berkas bagian A): `finaltree-run.sh`,
`finaltree-harness.php`, `finaltree-gen-config.py`,
`finaltree-poin.php`, `finaltree-kontak.php`,
`finaltree-run1.log`, `finaltree-run2.log`,
`finaltree-run3.log`, `finaltree-manifest.txt`, ringkasan
ini `finaltree.md`. Runner di laptopgrt2:
`/root/audit90-finaltree-work/` (tree final salinan
`/root/audit89-work/final`).
