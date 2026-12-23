# Audit88 — Paritas bayarQR staging (jalur release)

Tanggal: 18 Des 2026. Lingkup: **staging terisolasi saja**.
Produksi stbjkt dan tree deV2 live **tidak disentuh**.
Status keseluruhan tetap **NO-GO/HOLD, RELEASE HOLD**; hasil
di bawah bukan izin merge/release/deploy/pilot/membuka jendela.

## Hasil

**PASS staging iso 27/0** (harness HTTP SAPI asli + CLI,
laptopgrt2, container MariaDB iso TLS CA fixture, cleanup
container sisa 0). Log final `parity-run12.log`
(09:33:31–09:33:40 WIB). Run gagal sebelumnya
(`parity-run1..11.log`) dipertahankan apa adanya: TLS/cleanup
runner, seed fixture, fungsi destination/handoff belum
terport, validator otoritas, kolom ledger `tipe_payment`,
kolom router fixture, dan start DB iso lambat. Password
fixture acak yang sempat tercetak di log run gagal sudah
disanitasi menjadi `REDACTED`; container/DB iso-nya sudah
dihapus.

Baris FAIL Audit87 yang ditutup di staging kandidat:
tree bayarQR deV2 tanpa berkas otoritas
(`containment_b`, `containment_release`, `cross_receipt_*`,
`disburse_guard`, `first_delivery_guard`,
`release_authority`, `route_inventory`). Tree kandidat
`final/bayarQR/` kini memuat semuanya (23 berkas), plus
varian eksekutor `final/paylist/` (`release_authority.php`
bersama persis + `cross_receipt_guard.php`).

## Basis dan port

- Basis deV2 hash terverifikasi sebelum patch: `notify.php`
  `447d681a…`, `qris_match.php` `7f907890…` (audit80),
  `qris_rematch.php` `140aca7c…`, `qris_apply.php`
  `115790f9…`, `c2_fence.php` `bfadac31…`,
  `paylist_fence.php` `c9c8487c…`. Berkas deV2 lain disalin
  hanya bila hash cocok manifest audit75.
- `alert_status.php` deV2: **absent** di tree kandidat —
  salinan lokal yang hash-nya cocok manifest tidak ditemukan.
  Tidak diklaim lengkap untuk berkas itu.
- Port bukan salin mentah: `release_authority.php` menjadi
  berkas bersama sadar-dialek. Pin billing config v3 mendapat
  field opsional `dialect: paylist|qris` (default `paylist`,
  whitelist ditolak di luar itu). Query log/invoice/tuple
  mengikuti dialek billing pemilik baris
  (`qris_notif_log`/`proforma`/`matched_id_proforma` vs
  `paylist_log`/`payment`/`matched_id_payment`); identitas
  tuple/journal lintas billing dipertahankan persis
  (kind `paylist-release84`, kunci operasi sama).
- Mesin release tuple/manual audit84–87 digraft ke
  `qris_match.php` dialek qris (ledger `metode='QRIS'`,
  idtrx `PRO-`→`INV-`, basis `total_tagihan`), tanpa
  mengganti matcher/D36/temporal qris yang ada.
  `qris_force_match`/`qris_resolve_spent` kini lewat otoritas
  release + reservasi tuple; `qris_apply.php` menolak
  direct-apply baris karantina/terikat operator tanpa bukti
  dan mengonsumsi/menyelesaikan tuple atomik di transaksi
  settlement.
- `notify.php` bayarQR: first-delivery cocok/ambigu/
  0-kandidat/tanpa nominal/jeda legacy dikarantina durabel +
  dijawab `ambiguous` (nol auto-apply, nol forward);
  pencairan dana non-pembayaran; duplikat payload wajib
  persis, belum applied tetap karantina, sudah applied
  idempoten; gagal karantina = HTTP 500 retry rute sama.
- `qris_rematch.php`: action `manual-release`, provider +
  `paid_at` wajib, jeda legacy membekukan aksi web (409),
  baris handoff-closed ditolak (409). Sesi admin + CSRF +
  role check lama dipertahankan.

## DDL dan config (belum terprovisi)

- Tabel baru wajib sebelum tree ini dipakai di deV2 mana pun:
  `qris_release_operations` + `qris_manual_releases`
  (`qris-release-ddl.sql`, mirror bentuk tabel tuple paylist;
  kolom `payment_id` semantiknya proforma id). Tabel legacy
  `qris_manual_operations` tidak dipakai ulang (bentuk beda).
  DDL hanya dijalankan di DB iso harness.
- Contoh config tanpa secret:
  `release-authority-config.example.json`
  (`release_enabled=false`, account v2new
  `netter-shopeepay` sesuai `qris_evidence_account()`,
  dialect per billing, pin host/CA/UID/grup placeholder).
- Topologi operator: eksekutor tetap warganet. Release
  tujuan v2New dijalankan dari host eksekutor memakai tree
  `bayarQR/` ber-`db_config` warganet (identitas billing dari
  pin DB config, bukan lokasi tree); release dari host/tree
  v2New sendiri ditolak `BLOCK_NON_EXECUTOR` nol kredit.
  Operator tidak cukup menjalankan CLI dari host v2New.

## Bukti harness (27/0)

Skema wg iso = dump schema-only `warganet_staging`
(read-only, tanpa data); skema v2 iso = `dev2-schema.sql`
deV2 + DDL tuple qris + tabel pendukung fixture
(`users`, `paylist_config`, `router`, `pemasukan_hotspot`,
`report`) + stub iso `functions/poin.php`,
`functions/kontak.php`, `csrf.php` (di luar tree final).
Fixture sintetis saja; baris 918/919/920 di kedua DB lestari.

Lulus antara lain: heartbeat logged; payment 1 kandidat
karantina terikat nol auto-apply; duplikat tepat 1 baris;
pencairan dana nominal sama nol kredit; 0 kandidat/tanpa
nominal route-hold; tanpa config `BLOCK_DISABLED`; tujuan
v2new disabled `BLOCK_DESTINATION_DISABLED`; CLI+web host
v2new `BLOCK_NON_EXECUTOR`; release tujuan v2new dari
eksekutor PAID tepat sekali (pemasukan 1, poin/masa sekali);
retry tuple idempoten; evidence berbeda ditolak; duplikat
sesudah applied idempoten; handoff origin v2new →
settlement warganet tepat sekali + closure origin tanpa
replay + duplikat ambiguous; handoff origin warganet →
settlement v2new tepat sekali; karantina list SLA ≤24 jam;
route inventory berkas otoritas hadir +
`actual_route_proven=false` + dialect `qris`; evidence
terikat log lain ditolak; jeda legacy durabel ambiguous.

Lint PHP semua berkas `final/bayarQR/*.php` +
`final/paylist/*.php` + harness: `lint_fail=0` di container.

## Artefak dan hash

- Manifest tree final: `parity-manifest-final.txt`
  SHA256 `2d15b306ca574e2dcd98403676c5c7b9740b243232368d8c3d814dddc77f39c3`
  (25 berkas, `sha256sum -c` OK).
- Patch: `parity.patch` SHA256
  `60dce278c92acb4ab7c47ed73877b15ce4da29439bd7bc5b1c186bd1d6313fd4`
  (diff basis deV2 → final + berkas baru + varian paylist
  vs Audit87).
- Harness `parity-harness.php` SHA256
  `bd5b650a470b909ab1794853a460bea3144b12b59bd08857a037ee51e62bc102`;
  runner `parity-run.sh` SHA256
  `1aa1692384d245166a1e73e41b2bd720573cb407636ad9cd0ac0affb11d0d176`;
  generator `build-parity.py` SHA256
  `ecbc827ca5b9e44c9ee9c80782f2d35e9aabc2889d4cca673b4b00e89a68e824`.
- DDL `qris-release-ddl.sql` SHA256
  `e6d37f3f67e4bfdde5186ed06476e13ac19994703e6bbcba030c8a574077a487`;
  config contoh SHA256
  `5fc8161bc01b3454c29e3b7b648c9fa055df0fd6a3499d158615a4b982886126`.
- Log final `parity-run12.log` SHA256
  `53451d96c828c19f2624d9e4095b34da6f7e0a39298353526f65c1405dfaf205`.

## Residual / NOT RUN

- DDL tuple qris + config/RO/writer/CA/UID/grup antar-host
  belum terprovisi di deV2/host mana pun; account pin tree
  aktual belum terbukti.
- Shared journal/lock antar-host, rute/device aktual
  (`actual_route_proven=false`), restore backup produksi,
  jeda legacy produksi, rollback audit80 produksi: tetap
  NOT RUN / UNKNOWN seperti register Audit87.
- `alert_status.php` absent (di atas). Regresi besar
  qris_match (D36/a57/a58/spent/watch) tidak diulang di
  harness ini — hanya jalur karantina/release/handoff.
- Release production tetap disabled; containment B ON,
  checkout OFF, B14/CAPTURE false, D35 OFF, Tripay deferred.
  GO owner belum ada. **NO-GO/HOLD.**
