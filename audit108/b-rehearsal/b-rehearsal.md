# Audit108-B — Rehearsal disposable DDL/provision/hold-release (staging/iso saja)

Tanggal: 20 Des 2026 08:16–08:35 WIB. Status tetap
**NO-GO / RELEASE HOLD, release/checkout OFF**. Produksi
tidak dimutasi, staging live tidak dimutasi (hanya dump
schema `--no-data --single-transaction` read-only), tidak
publish/posting. Menjawab re-audit audit107
`7878066769` butir 3 jalur terdampak saja, bukan omnibus.

Hasil final `run3.log` sha256
`be2958b1e7c31b8a398769f1ccfd073553a5c4cd06480934671ced01de627947`:
**PASS=50 FAIL=0 (runner 41/0 + harness 9/0)**.
Riwayat jujur: run1 28/13 (cleanup awal runner menghapus
dump deV2 sebelum impor + overlay web salah berkas),
run2 42/6 (fingerprint mentah 2 body trigger beda
normalisasi dump, fixture generasi detik-sama, concat
`apply_note` varchar(255) overflow). Keduanya bukan bukti
pass; akar masalah diperbaiki di runner/harness, bukan di
kandidat.

## Lingkungan disposable persis

- Host laptopgrt2, network `a108b-net` 172.42.0.0/16,
  TLS verify per DB, secret acak per run tidak dicetak.
- WG: `mariadb:11.8.9` image
  `sha256:10257c00055f…`, digest
  `mariadb@sha256:e1d5495f4456…`, versi efektif
  `11.8.9-MariaDB-ubu2404` (staging WG host binary
  `11.8.9-MariaDB-0+deb13u1`; versi persis, build beda).
- deV2: `mariadb:11.4.14` image `sha256:db5bdb1c703d…`,
  digest `mariadb@sha256:a106fece95d9…`, versi efektif
  `11.4.14-MariaDB-ubu2404` persis deV2-db-iso. Image
  11.4.14 di-pull ke laptopgrt2 pada run1 dan **tersisa**
  sesudah cleanup (satu-satunya residu host; container/
  network/skema/secret sisa 0, `/root/audit108b-work`
  dihapus sesudah verifikasi).
- Web: `html-v2-php8:latest` `sha256:faae0a736491…`,
  tree kandidat final A102 di atas basis audit89 persis
  resep audit106, `db_config` principal notify saja.

## Schema-only aktual 74 trigger tiap billing

- WG `warganet_staging`: dump root socket laptopgrt2
  `--no-data --triggers --routines --events
  --single-transaction --no-tablespaces`, 173148 byte,
  INSERT 0, trigger 74, definer semua
  `warganet_stg@172.%`. Raw run3 sha256
  `9abab18eafe1aac29546836bcc49845f6d2de24a203f5c2838bf03c4d034afcd`
  (hash raw berubah tiap dump karena header tanggal;
  isi skema dibuktikan fingerprint di bawah). Import
  rendered (strip `AUTO_INCREMENT=` saja) sha256
  `cd2574396b4280251153da012296549317edb37c92a65f65e06732f84341a4e7`.
- deV2 `deV2`: dump di dalam container `deV2-db-iso`
  dengan password root hanya dari env container (tidak
  pernah dicetak/ditransfer), opsi sama, 171779 byte,
  INSERT 0, trigger 74, definer semua `dev2_stg@%`.
  Raw run3 sha256
  `86e1b62b268eb5cff8159cb5eb80d2fa5c1d395752f5376e54b5969c7fa588c9`;
  import rendered sha256
  `7170e698fba8605698115c26722e0e913fa11ea36a501cdf8ed632370ecfb4fb`.
  Salinan VM di-shred, salinan laptopgrt2 dihapus cleanup.
  Kata password/secret/token di dump hanya nama kolom;
  dua DEFAULT string panjang adalah kolom `reason`/
  `reply_to`. Nol baris pelanggan.
- Definer placeholder iso dibuat persis user@host staging
  (`warganet_stg@172.%`, `dev2_stg@%`), REQUIRE SSL,
  password acak tak dikenal aplikasi, ALL hanya pada
  skema iso (scope setara ALL skema staging).
- Counts impor: WG 96 tabel/74 trigger/0 view/0 rutin;
  deV2 94/74/0/0 — persis audit107 target-identity.
- Fingerprint kanonis (tabel/kolom/indeks/trigger+hash
  body/view/rutin/FK, `canonical-fp.sql`): staging WG
  `8354a7cfe467996df0b34ed97167265350c37a7f9616772e22e5ed76003ab721`
  (1172 baris), staging deV2
  `6fdd5bebf44a43625865dce42f168c1e29fe7fac6720e088ce34befad7287b84`
  (1174 baris, diukur read-only stbjkt). Iso mentah beda
  hanya pada **2/74 body trigger**
  (`trg_a58_cb_upd`, `trg_a71_cb_identity_ins`, keduanya
  di `paylist_callback_allocations`, berisi komentar +
  REGEXP `\\A…\\z`): normalisasi dump/import mengubah
  hash mentah. Bukti pengganti yang dieksekusi:
  (1) fingerprint non-trigger persis identik staging
  (WG `cd5aec9975963522aa32a1922b1944c2f6c0ca4eb93388e9a2878aa98d96932c`,
  deV2 `2336e264005b7c1c58f77f2579173b6d85a435329c2aea888687ddd50e7ec034`);
  (2) 74 body trigger semantik ternormalisasi (strip
  komentar, collapse whitespace, unescape backslash
  ganda; `normalize-triggers.py`) identik staging
  (WG `c0a7dc94c76c499e64d66740ed611a43b0217d98b8dd71f35d139b183f478a4a`,
  deV2 `4300b373f16556960dcc923842245bd1f03de55a7e3012c432631d4dad541d3e`).
  Jadi rehearsal memakai semantik trigger aktual, bukan
  fixture 2-trigger, dan tidak ada trigger dinonaktifkan.
  Catatan untuk plan apply: pin fingerprint staging
  jangan dibandingkan mentah terhadap hasil dump/import
  tanpa normalisasi dua body ini.

## Pin raw vs rendered DDL

Kandidat manifest `68f0ea0a…` 28 entri terverifikasi.

| Berkas | Raw sha256 | Rendered iso sha256 |
|---|---|---|
| topup-ddl.sql | `56eb32a6a02d79d6e57c445cbf9f3fda7dc13a64c0ce2b65e33f540b1b7153d9` | sama (tanpa placeholder) |
| qris-release-ddl.sql | `e6d37f3f67e4bfdde5186ed06476e13ac19994703e6bbcba030c8a574077a487` | sama (tanpa placeholder) |
| marker_guard_trigger.sql | `43565a1b7d664bdb28697d60a86b09f838dcf6a988e948c672a44c1dc95f04d8` | WG `6d976e0c74fd0a819fd6a17772c0cc0738de0e3e7c6b4fd1f72178c8b05416c0`; v2 `18caf07ff17c8826be2f499e7c121c4d90f000e34746744a32168aed8c78f861` |
| principal-delta.sql | `b1ec48520d242fa1f43ba2c9655fab092962a3d705ab2ae4a4ed942e93fd7744` | WG `f7aa801c261ed9fe95ed363567c23ea23096a872b17aa816a66f4931e0114ef7`; v2 `c3cad0f553f9ff30446ef055e512876a8f260db36b91d42ba19503974c2561e3` (skema/host/definer iso a108; staging apply wajib render+pin ulang nilai staging persis) |

Provision fingerprint (fungsi provision-a107, literal):
WG fresh `589161cfb8355bd5500f7c0f2490442810dd1573d567957e62c8702c4426767d`
→ provisioned `a53bfc5d20f8e3fc3a33b5d3d428b3047ec7ca5f1225fb77c2609c2b44200883`;
v2 fresh `f6484bbaede148d344509cc5ad34e0b6f73f3bfdd75386294727dba15425239a`
→ provisioned `74bb5b3a9790fd6fb2419758195e554328cc9649bffd8e72af9137762fbe8e20`.
Pin kiriman provision-a107 tidak diubah; salinan harness
di-re-pin terukur (target/fingerprint/rendered).

## DDL + varchar preservation

- WG topup: 5 baris sintetis existing
  (89900000101 ×2, 12345, 9999999999999 13-digit, NULL)
  di bawah 3 trigger `paylist_log` existing; sesudah
  ALTER multiset string identik persis (hash sebelum=
  sesudah `ee31aca81a83ec99d42d3cf5a988ade5be4f6db26cc79698f61a52969c41945b`),
  kolom `varchar(20) utf8mb4_general_ci` NULL. Nilai
  positif existing staging (60 non-null audit107) dengan
  demikian terkonversi apa adanya; nol depan yang sudah
  hilang tidak ditebak (sesuai topup-ddl).
- v2 qris tuple: tabel 94→96
  (`qris_release_operations`, `qris_manual_releases`),
  trigger tetap 74.
- Marker guard kedua billing terpasang: trigger 74→76
  tiap billing, definer marker `root@172.%` di iso
  (staging apply: definer admin apply harus dipin di
  plan). Inventaris 74 existing (nama/event/timing/
  tabel/definer/body-hash iso) utuh sesudah DDL+marker,
  sesudah provision, dan akhir rehearsal.

## Provision terdampak

Provision-a107 pada skema aktual: tahap WG partial-held
6/6 terkunci v2 nol akun → tahap v2 12/12 terkunci →
`CONTROL_STATE=locked-held` → aktivasi cutover iso
non-definer unlock, definer tetap terkunci. Counts akhir
tiap billing 96 tabel basis/76 trigger/5 view/4 rutin.
Grant tabel kandidat semua ada di skema aktual (WG 29/29;
v2 28/30 sebelum DDL, 30/30 sesudah qris tuple).
Outbox attempts effect/alert 0/0 kedua billing (nol
dispatch).

## Hold + operator release + merchant/rematch (harness 9/9)

Kode notify kandidat aktual via HTTP, principal notify
restricted, fixture sintetis:

- WG1 hold: 200 ambiguous candidates=1 terikat
  payment/pelanggan persis, `matched_id_pelanggan`
  string `999910801`, nol kredit.
- WG2 duplikat rematch sebelum release: 200
  duplicate=true rematch=true, tepat 1 baris durabel
  terlihat (`apply_note` karantina audit82 + SLA),
  nol kredit.
- WG3 notify mutasi `amount` ditolak marker guard
  (`identitas log immutable non-writer (audit95)`).
- WG4 operator release **writer-principal SQL** (insert
  `paylist_manual_releases` + log matched/applied +
  payment PAID) lolos di bawah 74+marker trigger.
  Ini bukan rerun CLI release E2E audit106; ia membuktikan
  jalur tulis writer pada skema/trigger aktual.
- WG5 duplikat sesudah release SQL: tepat 1 baris,
  releases tetap 1, nol kredit kedua — **tetapi HTTP 500
  `quarantine_failed_retry`**, bukan ACK matched. Itu
  artefak release SQL tanpa tuple CLI lengkap, dicatat
  sebagai residual jujur: ACK duplikat sesudah release
  hanya terbukti pada jalur CLI audit106, tidak pada
  simulasi SQL ini.
- V2M1 merchant dikecualikan: proforma EXPIRED snapshot
  merchant sintetis `mid_…` tanpa retention deadline →
  200 ambiguous candidates=0 route_hold, baris durabel
  antrean operator (`apply_note` route-hold audit83 +
  SLA ≤24 jam, applied kosong), proforma tetap EXPIRED,
  nol kredit. Label persis: cabang yang terpicu adalah
  fail-closed EXPIRED-tanpa-deadline/route-hold, bukan
  query registry/retention merchant (matcher memang
  tidak meng-query-nya; deadline snapshot saja).
- V2M2 duplikat merchant: 200 duplicate=true
  rematch=true durable=true, tepat 1 baris, nol kredit
  kedua, tidak hilang diam-diam.
- V2M3 operator writer menindaklanjuti baris parkir
  (update `apply_note`) lolos di bawah trigger.
- V2M4 notify v2 tanpa grant merchant/retention mentah
  (SELECT registry/retention + INSERT registry ditolak).

## Residual / BLOCK jujur

1. Bukan GO staging apply: pin rendered/fingerprint di
   atas adalah pin iso a108 (skema `a108_*_iso`, host
   `172.%`, server_id 10801/10802). Staging apply wajib
   render+pin nilai staging persis + GO owner terpisah.
2. WG build beda (`ubu2404` docker vs `deb13u1` host
   staging), versi persis 11.8.9. deV2 versi+build persis.
3. Hash mentah 2 body trigger berubah normalisasi
   dump/import; semantik ternormalisasi identik terbukti.
   Plan apply yang mem-pin fingerprint staging harus
   memakai metode yang sama di kedua sisi.
4. Operator release di sini writer-SQL, bukan CLI;
   duplikat sesudahnya 500 pada simulasi ini (WG5).
   Bukti CLI tetap audit106 scoped.
5. Merchant yang terbukti: EXPIRED merchant-snapshot
   tanpa deadline → route-hold durabel+duplikat. Registry
   merchant/retention sebagai notify tetap terlarang
   grant (V2M4); fungsi operator merchant tidak diuji.
6. Fallback config deV2, rotasi kredensial WG, wrapper
   activate/recover, fakta owner: jalur audit108 lain,
   tidak disentuh di sini.
7. Verifikasi akhir read-only: staging WG tetap
   96 tabel/74 trigger/`matched_id_pelanggan` bigint,
   nol user kandidat; deV2 tetap 94/74,
   `qris_release_operations` belum ada. Container
   staging/produksi semua tetap Up. Residu host hanya
   image `mariadb:11.4.14` di laptopgrt2.

Artefak: `run-a108b.sh` (`1093c4ac…`),
`harness-a108b.php` (`d25220b1…`), `canonical-fp.sql`,
`normalize-triggers.py`, `run1.log`/`run2.log`/`run3.log`,
preflight + grep pendukung di direktori ini.
