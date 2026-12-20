# Audit109-B — Composed smoke CLI (disposable exact schema/runtime)

Tanggal: 20 Des 2026 08:58–09:28 WIB. Status tetap
**NO-GO / RELEASE HOLD, release/checkout OFF di luar iso**.
Produksi tidak disentuh/dimutasi; staging live hanya
schema-only read-only (`--no-data --triggers --routines
--events --single-transaction --no-tablespaces` WG di
laptopgrt2 + deV2 di dalam `deV2-db-iso` stbjkt, password
root hanya dari env container, tidak dicetak). Nol baris
pelanggan, nol dispatch, tidak publish/posting.
Menjawab re-audit audit108 `7878617790` butir composed
smoke saja, bukan omnibus.

Hasil final `run3.log` sha256
`57a7ebdd510e5c921394760a6a2ed3e81a26203bd71d043d28def20e2761f173`:
**PASS=63 FAIL=0 (runner 48/0 + harness 15/0)**.
Unlock-loss internal 3/0 tercatat terpisah di log dan
dihitung runner sebagai 1 cek, tidak dijumlah ganda
(baris `PASS` mentah di log = 66 karena itu).
Riwayat jujur: run1 60/3 (runner 47/1 + harness 13/2;
CLI release WG/deV2 persis lolos, duplikat pasca-release
500 `quarantine_failed_retry` karena harness mengubah
`notif_time` tiap post — payload tak identik; diperbaiki
ke fixture A106 `notif_time` tetap per event, bukan
mengubah kandidat), run2 gagal start DB WG iso
(timeout tunggu 120 dtk, kontensi leg paralel di
laptopgrt2 2 GB; bukan bukti pass/gagal kandidat),
run3 final sesudah timeout tunggu DB 300 dtk.

## Lingkungan disposable persis

- Host laptopgrt2, network `a109b-net` 172.43.0.0/16,
  TLS verify per DB, secret acak per run tidak dicetak.
- WG `mariadb:11.8.9` image `sha256:10257c00055f…`,
  efektif `11.8.9-MariaDB-ubu2404`, server_id 10901
  (staging WG host `11.8.9-MariaDB-0+deb13u1`; versi
  persis, build beda — residual sama audit108).
- deV2 `mariadb:11.4.14` image `sha256:db5bdb1c703d…`,
  efektif `11.4.14-MariaDB-ubu2404` persis deV2-db-iso,
  server_id 10902.
- Web/executor `html-v2-php8:latest` `sha256:faae0a736491…`,
  tree kandidat final A102 di atas basis audit89 persis
  resep audit106; manifest kandidat 28 entri digest
  `68f0ea0a…` terverifikasi runner.

## Skema aktual 74 trigger tiap billing

- WG `warganet_staging`: dump 173148 byte, INSERT 0,
  trigger 74, definer semua `warganet_stg@172.%`.
  deV2 `deV2`: dump 171779 byte, INSERT 0, trigger 74,
  definer semua `dev2_stg@%`. Salinan VM di-shred,
  salinan stbjkt/laptopgrt2 dihapus cleanup.
- Counts impor persis staging: WG 96 tabel/74 trigger/
  0 view/0 rutin; deV2 94/74/0/0.
- Fingerprint kanonis staging segar: WG
  `8354a7cfe467996df0b34ed97167265350c37a7f9616772e22e5ed76003ab721`
  (1172 baris), deV2
  `6fdd5bebf44a43625865dce42f168c1e29fe7fac6720e088ce34befad7287b84`
  (1174 baris, diukur read-only stbjkt hari ini).
  Non-trigger iso == staging persis kedua billing.
  74 body trigger semantik ternormalisasi identik
  staging kedua billing (WG `c0a7dc94…`, deV2
  `4300b373…`; metode audit108, hash mentah 2/74 body
  berubah normalisasi dump/import — bukan bukti
  semantik sendiri, jalur fingerprint leg lain).
- DDL kandidat: topup varchar WG (preservasi multiset
  5 nilai sintetis identik, `varchar(20)
  utf8mb4_general_ci`), qris tuple deV2 (94→96 tabel),
  marker guard kedua billing (74→76 trigger).
  Inventaris 74 trigger existing (nama/event/timing/
  tabel/definer/body-hash) utuh sesudah DDL+marker,
  sesudah provision, dan akhir composed.

## Wrapper final + config final restricted

- `provision-a108.py` persis sha256
  `399cb56c1002ce7b2642115fbbc20703e29b74a5e24bb52b7b34e9e056b66ca6`
  (bukan a107). Salinan harness hanya di-re-pin terukur
  target/fingerprint/rendered iso a109 (fresh WG
  `589161cf…`→provisioned `ef4d50ef…`; deV2
  `f6484bba…`→`4081b4b7…`; rendered delta WG
  `bd95ab42…`, deV2 `1562ee9c…`); logika wrapper,
  grant, delta tidak diubah. Pin ini pin iso, bukan
  pin staging apply.
- Provision pada skema aktual: tahap WG partial-held
  6/6 terkunci deV2 nol akun → tahap deV2 12/12
  terkunci → `CONTROL_STATE=locked-held`.
- `--activate` tanpa `--external-hold-confirmed`
  ditolak rc=2 nol unlock (12/12 tetap terkunci).
- Config final restricted, bukan stub legacy:
  `db_config` executor hanya `paylist_notify_wg`,
  non-executor hanya `qris_notify_v2` (TLS verify,
  mode 0640); authority JSON executor-only berisi
  ro/writer restricted per billing (REQUIRE SSL,
  TLS verify host persis), operator Izzudin uid1000,
  backup Ridwan uid1001, web uid1002/gid1006 disjoint
  dan terbukti tidak bisa membaca config otoritas
  (harness X1). Kandidat fail-closed audit108-A tidak
  dipakai di sini: pin-nya target staging legacy
  `dev2_stg`, bertentangan principal final restricted
  iso; runtime config itu jalur leg A, tidak diklaim.
- Genesis journal + checkpoint sink CAS iso +
  config enabled hanya di dalam disposable.

## Targeted unlock-verification-loss + recovery

`unlock-loss-a109.py` mengimpor salinan harness wrapper
final, prepared locked-exact kedua DB nyata, lalu
monkeypatch hanya di proses itu: unlock wg/notify dan
wg/writer benar-benar terpasang di MariaDB, sesudah
unlock writer verifikasi disimulasikan hilang
(RuntimeError). Hasil 3/0: `attempted=[('wg','notify'),
('wg','writer')]` tercatat sebelum unlock,
recover-park kedua target terverifikasi (bukan
PARTIAL), postcondition DB nyata kedua billing
`state=locked-parked`, 6/6 `account_locked=True`,
sesi kandidat 0. Sesudah itu provision ulang
`--gate-held --activate --external-hold-confirmed`
sukses active-exact, definer tetap terkunci (1/6
terkunci tiap billing). Label persis: kegagalan
verifikasi disimulasikan di batas wrapper; bukan bukti
kegagalan jaringan nyata.

## CLI operator release + duplikat ACK (harness 15/15)

Fixture pola A106, notify HTTP aktual principal
restricted, release **CLI aktual** operator uid1000
(bukan writer SQL bypass), di bawah 74+marker trigger:

- WG W1–W5: hold 200 ambiguous candidates=1 terikat
  payment/pelanggan persis (`999910901` string),
  UNPAID poin7 masa5 ledger0 → duplikat pra-release
  200 ambiguous tepat 1 baris → CLI
  `paylist/containment_release.php` ok/applied, PAID,
  ledger `pemasukan` tepat 1, poin 7→17, masa 5→35,
  `applied_at` terisi → duplikat pasca-release
  **ACK 200 matched** id string persis, tepat 1 baris,
  ledger/poin/masa nol efek kedua → retry CLI tuple
  identik idempoten ledger1 poin17 masa35.
- deV2 V1–V5: pola sama via non-executor notify +
  CLI `bayarQR/containment_release.php` executor:
  hold terikat proforma persis → duplikat pra-release
  200 ambiguous 1 baris → CLI ok/applied PAID ledger
  tepat 1 poin 7→17 masa 5→35 → duplikat
  pasca-release **ACK 200 matched** tepat 1 baris nol
  efek kedua → retry CLI idempoten.
- Outbox attempts effect/alert 0/0 kedua billing
  (nol dispatch).

## Merchant EXPIRED deadline hilang (M1–M4)

Proforma EXPIRED snapshot merchant sintetis tanpa
`retention_deadline_utc`: M1 200 `route_hold=true`
candidates=0 eksplisit, `apply_note` route-hold +
antrean operator + SLA ≤24 jam, applied kosong,
proforma tetap EXPIRED, ledger0. M2 duplikat 200
duplicate route_hold tepat 1 baris nol efek kedua.
M3 query antrean operator tepat 1 baris route-hold
belum applied (manual terlihat). M4 notify deV2
tanpa grant registry/retention mentah (struktural).
**Registry merchant/operator tidak diklaim terlatih**;
cabang terbukti hanya fail-closed EXPIRED-tanpa-
deadline → route-hold durabel.

## Residual / NOT RUN jujur

1. Bukan GO staging apply/merge/pilot/capture/release:
   pin fingerprint/rendered di atas pin iso a109;
   staging apply wajib render+pin nilai staging persis
   + GO owner + hold/drain eksternal terverifikasi.
2. WG build beda (`ubu2404` docker vs `deb13u1` host
   staging), versi persis 11.8.9. deV2 versi+build persis.
3. Normalisasi fingerprint/body trigger bukan bukti
   semantik (re-audit); perilaku 2 trigger callback
   jalur leg fingerprint, tidak diklaim di sini.
4. Unlock-loss disimulasikan di batas wrapper pada DB
   nyata; kegagalan jaringan/unknown lain NOT RUN
   di leg ini (logika in-memory audit108-C tetap scoped).
5. Merchant registry, worker E2E no-send, Shopee route
   owner facts, rotasi kredensial, config fail-closed
   runtime: NOT RUN di leg ini, jalur lain/owner.
6. Verifikasi akhir read-only 09:28 WIB: staging WG
   tetap 96/74, `matched_id_pelanggan` bigint, nol user
   kandidat; deV2 tetap 94/74, `qris_release_operations`
   belum ada, nol user kandidat; container staging
   tetap Up. Cleanup disposable terverifikasi
   container/network/schema/secret/TLS sisa 0;
   `/root/audit109b-work` laptopgrt2 dihapus sesudah
   log diambil.

Artefak: `run-a109b.sh` (`221cbf53…`),
`harness-a109b.php` (`9de6fcc2…`),
`gen-config-a109.py` (`9b532101…`),
`unlock-loss-a109.py` (`bb19aed8…`),
`provision-a108.py` (`399cb56c…`),
`canonical-fp.sql`, `normalize-triggers.py`,
`run1.log`/`run2.log`/`run3.log`.
