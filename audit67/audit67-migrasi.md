# Audit67 — Rencana migrasi DB + port Paylist per billing (read-only, TANPA eksekusi)

**Tanggal:** 15 Desember 2026, probe read-only ±20:10–20:40 WIB.
**Status: RENCANA SAJA — migrasi/port TIDAK dijalankan, produksi dan
staging TIDAK dimutasi, tanpa fixture/replay/kirim live/charge.**
Acuan: `audit66.md` + `audit66-port-prep.md` (preflight FAIL kedua
billing), `audit65-port-prep.md`, keputusan owner PR #8 7728732773
(port bersyarat hanya sesudah B4 PASS + preflight, Warganet dulu lalu
v2New, checkout Midtrans tetap OFF; migrasi DB produksi = izin
terpisah). Probe audit67: metadata skema `information_schema`
staging+produksi kedua billing, hitungan baris, trigger, seed
non-rahasia (nomor WA tersamar), diff statistik berkas drift, nama
env saja. Tidak ada secret/data pelanggan dicetak. Log 918/919/920
**lestari** di keempat lingkungan (`logged`, `amount=NULL`,
`applied_at=NULL`, terverifikasi probe ini). B14 dan
CAPTURE_TO_ROOM_READY tetap false, Tripay DEFERRED, D19 owner,
containment B produksi audit62 tetap berlaku, residual
first-delivery P0 tetap terbuka (B4 FAIL audit66 belum diperbaiki).

## 0) Temuan baru audit67 yang mengubah rencana audit66

1. **Trigger: 73 per staging, 0 di kedua produksi.** Audit66 tidak
   menyebut trigger. Kandidat bukan hanya tabel/kolom: ada 73
   trigger per billing yang harus ikut migrasi atau dinyatakan
   ditunda tertulis (§4). Sebagian aktif seketika (append-only /
   immutable), sebagian inert selama `paylist_writer_fence`
   `min_writer_version=1`.
2. **Jumlah tabel kurang persis: 31 Warganet, 27 v2New** (audit66:
   "~30 / ~23"). Warganet termasuk `paylist_legacy_ambiguity` yang
   belum terdaftar di audit66. v2New tidak punya 4 tabel khusus
   Warganet (`paylist_legacy_ambiguity`, `paylist_manual_releases`,
   `paylist_mikrotik_requeue_audit`, `paylist_spent_amount_locks`).
3. **Collation tidak bisa disalin apa adanya ke v2New.** 29/31 tabel
   kandidat Warganet dan 18/27 tabel kandidat v2New ber-collation
   `utf8mb4_uca1400_ai_ci` (default MariaDB ≥11.5; collation
   UCA-14.0.0 baru ada sejak MariaDB 10.10.1). Produksi Warganet
   MariaDB **10.11.14** mendukungnya (184 collation uca1400
   terdaftar). Produksi v2New MariaDB **10.5.28 tidak mendukungnya
   sama sekali** (0 collation uca1400). DDL hasil `SHOW CREATE
   TABLE` deV2 akan **gagal** di v2New untuk 18 tabel itu. Rencana
   wajib memetakan collation v2New ke `utf8mb4_general_ci`
   (collation tabel produksi v2New sekarang) dan membuktikan di
   rehearsal bahwa pemetaan itu tidak mengubah semantik unik/
   perbandingan kunci kandidat (§5.3). Ini keputusan owner, bukan
   detail teknis diam-diam: alternatifnya upgrade MariaDB v2New
   (pekerjaan jauh lebih besar, di luar MVP).
4. **Versi DB staging ≠ produksi di kedua billing.** Warganet
   staging MariaDB 11.8.9 vs produksi 10.11.14; deV2 MariaDB
   11.4.14 (container `deV2-db-iso`) vs v2New 10.5.28. Rehearsal
   wajib di versi persis produksi (10.11 / 10.5), bukan di staging.
5. **PHP Warganet produksi 7.4.33, staging 8.4.28** (v2New/deV2
   sama-sama 8.4.27). `php -l` lolos di staging bukan bukti lolos
   di produksi Warganet; artefak final wajib `php -l` di container
   produksi tujuan sebelum landing (di bawah fence, §7).
6. **`getenv()` ≠ berkas `.env`.** Kandidat membaca
   `PAYLIST_CONTAINMENT_B` dan `PAYLIST_MIDTRANS_*` lewat
   `getenv()` persis. v2New produksi punya `/usr/local/app/v2New/.env`
   (600, ter-mount ke `/var/www/.env`) yang dibaca `v2_env()` di
   `env_loader.php` — menulis `PAYLIST_*` ke `.env` itu **tidak**
   akan terbaca kandidat. Warganet produksi tidak punya mekanisme
   `.env` sama sekali. Opsi containment di §8 memperhitungkan ini.
7. **Seed staging mengandung data fixture yang berbahaya bila
   disalin:** `qris_alert_config` deV2 `enabled=1` (Warganet
   staging `enabled=0`), `paylist_legacy_deny_*` berisi sinkronisasi
   fixture audit59, `paylist_merchant_registry/alias` 52/57 baris
   (Warganet) dan 48/50 (deV2) turunan staging, baris
   `paylist_retention_config` merchant fixture, `evidence_watch/
   bindings` fixture, outbox alert historis 38/42 baris. Seed
   produksi dirancang per tabel di §3, **bukan** salin staging.

## 1) Keadaan terukur (probe audit67)

| Lingkungan | Host/container | DB | MariaDB | Tabel | Ukuran DB | Log |
|---|---|---|---|---|---|---|
| Warganet staging | laptopgrt2 `warganet-staging` :3110 | `warganet_staging` | 11.8.9 | 96 | ±12,2 MiB | `paylist_log` 3.110 |
| Warganet produksi | laptopgrt `warganet` :3100 | `warganet` | 10.11.14 | 39 | ±4,7 MiB | `paylist_log` 3.916 |
| deV2 staging | stbjkt `deV2` :4600 | `deV2` | 11.4.14 | 93 | ±73,3 MiB | `qris_notif_log` 1.781 |
| v2New produksi | stbjkt `v2New` :4660 | `v2` | 10.5.28 | 41 | ±103,1 MiB | `qris_notif_log` 6.087 |

- Semua tabel InnoDB; tidak ada view/routine/event di keempatnya;
  FK produksi = FK staging pada tabel bersama (Warganet 5, v2New 2)
  — tidak ada FK baru dari tabel kandidat.
- Tabel staging yang **sengaja tidak dimigrasi**: `c2_rb_*` (5),
  `c2arch_g1/g2/g3_*` (18), `paylist_a62_test_route`,
  `member_otp_challenge` (Warganet, bukan kandidat Paylist),
  `staging_tokenwa_backup_20261205`, `staging_contact_backup_20261205`,
  `tokenwa` (deV2). Tabel produksi yang tidak ada di staging: tidak
  ada (produksi subset staging di kedua billing).
- Disk: laptopgrt bebas ±396 GB; stbjkt bebas **3,0 GB** (79%
  terpakai) — dump v2 (±103 MiB) + klon rehearsal harus dihitung
  terhadap sisa ini; rehearsal v2New disarankan di host lain atau
  klon sekali pakai yang dihapus atas izin sesudahnya.
- User DB aplikasi kedua produksi punya `ALL PRIVILEGES` pada DB-nya
  (termasuk TRIGGER/DDL); tidak perlu grant baru. `log_bin_trust_
  function_creators=0` di keempatnya — rehearsal wajib memeriksa
  `@@log_bin` dan definer trigger hasil migrasi (bila binlog aktif
  tanpa trust, `CREATE TRIGGER` bisa butuh SUPER; tentukan user
  migrasi di rehearsal, jangan di hari eksekusi).

## 2) Kolom + indeks yang kurang di tabel lama (persis)

### 2.1 Warganet produksi (`warganet`, MariaDB 10.11.14)

`payment` (1.099 baris, ±160 KiB; staging 21 kolom vs produksi 12),
tambah 9 kolom nullable tanpa default + 1 indeks:

| Kolom | Tipe | Collation |
|---|---|---|
| `expired_at` | datetime NULL | — |
| `code_retired_at` | datetime NULL | — |
| `merchant_id_snapshot` | varchar(40) NULL | ascii_bin |
| `merchant_snapshot_at_utc` | datetime NULL | — |
| `merchant_snapshot_source` | varchar(32) NULL | ascii_bin |
| `retention_days_snapshot` | int NULL | — |
| `retention_config_version_snapshot` | int NULL | — |
| `retention_deadline_utc` | datetime NULL | — |
| `retention_snapshot_source` | varchar(32) NULL | ascii_bin |

Indeks: `idx_a40_payment_idtrx (idtrx)`.
`proforma` Warganet sudah paritas (8 kolom, tanpa diff).

`paylist_log` (3.916 baris, ±1,8 MiB; 20 vs 15 kolom), tambah:
`spent_of_log_id` bigint NULL, `rematch_count` int NOT NULL
DEFAULT 0, `last_rematch_at` timestamp NULL, `rematched_by`
varchar(64) NULL, `receipt_ref` varchar(64) NULL; indeks
`idx_receipt_ref (receipt_ref)`,
`idx_a37_amount_status_applied (amount, match_status, applied_at)`.
Catatan audit66 "`amount` produksi belum berindeks" tertutup oleh
indeks gabungan ini.

`pemasukan` (1.248 baris): kolom paritas; tambah indeks
`idx_a40_ledger_manual (tipe_payment, tanggal_pembayaran,
id_pelanggan)` dan `idx_a40_pemasukan_idtrx (idtrx)`.

`paylist_config` (1 baris) dan `midtrans` (1 baris): paritas penuh;
isi produksi dipertahankan, **jangan ditimpa staging** (secret
notify produksi).

### 2.2 v2New produksi (`v2`, MariaDB 10.5.28)

`proforma` (270 baris, ±80 KiB; 26 vs 17 kolom): 9 kolom yang sama
persis dengan §2.1 (nama, tipe, collation ascii_bin sama) + indeks
`idx_a40_proforma_idtrx (idtrx)`. `payment` v2New sudah paritas
(10 kolom).

`qris_notif_log` (6.087 baris, ±2,3 MiB; 20 vs 15 kolom), tambah:
`spent_of_log_id` bigint **unsigned** NULL (Warganet signed —
jangan diseragamkan diam-diam), `rematch_count` int NOT NULL
DEFAULT 0, `last_rematch_at` **datetime** NULL (Warganet
timestamp), `rematched_by` varchar(64) NULL, `receipt_ref`
varchar(64) NULL; indeks `idx_receipt_ref (receipt_ref)` saja
(produksi sudah punya `idx_received/idx_amount/idx_device/
uq_dedupe`).

`pemasukan` (308 baris): kolom paritas; tambah
`idx_a40_ledger_manual (metode, tanggal_pembayaran, id_pelanggan)`
(kolom pertama `metode`, bukan `tipe_payment` seperti Warganet) dan
`idx_a40_pemasukan_idtrx (idtrx)`.

`paylist_config`/`midtrans`: paritas, isi produksi dipertahankan.

Risiko §2: rendah. Semua kolom tambahan nullable (kecuali
`rematch_count` ber-default 0) dan tidak dibaca kode lama; indeks
baru non-unik. Tabel terbesar yang di-ALTER <2,5 MiB / <6.100
baris. Backfill `expired_at` lama dan snapshot merchant untuk
tagihan lama **tidak** termasuk rencana ini (terbuka, D36) — kolom
lahir NULL; perilaku kandidat atas NULL wajib terbukti di rehearsal
klon berisi data produksi tersanitasi.

## 3) Tabel kandidat yang belum ada di produksi (persis) + seed + kelas

Kelas: **A** = wajib MVP (jalur settlement/efek/callback kandidat
menyentuhnya; tanpa tabel ini kandidat tidak sama dengan yang
teruji). **B** = wajib sebagai teruji, tetapi seed-nya keputusan
owner dan penundaannya hanya sah bila owner menerima deviasi tak
teruji + audit kode membuktikan jalur tak terjangkau dalam keadaan
checkout OFF/containment ON. Semua tabel di bawah dirujuk kode
kandidat staging (grep audit67: 1–6 berkas per tabel), kecuali
`paylist_writer_fence` yang dirujuk trigger (§4). Baris staging =
keadaan probe, bukan seed yang disalin. Indeks unik disebut (uq).

### 3.1 Warganet — 31 tabel

| Tabel | Kolom | Baris staging | Indeks | Kelas | Seed produksi |
|---|---|---|---|---|---|
| `paylist_alert_config` | 5 | 1 | PRIMARY(uq)(id) | A | 1 baris `enabled=0`, nomor dari owner — JANGAN salin staging |
| `paylist_alert_outbox` | 12 | 38 | PRIMARY(uq)(id), uq_alert_log(uq)(log_id) | A | kosong (historis staging jangan disalin) |
| `paylist_allocation_generations` | 6 | 1429 | idx_paylist_allocgen_target(payment_id,id), PRIMARY(uq)(id) | A | kosong |
| `paylist_callback_allocations` | 17 | 175 | idx_state(state), idx_target(target_id), PRIMARY(uq)(account,provider,provider_ref_hash), uq_auth_txn(uq)(account,authoritative_txn_id) | A | kosong |
| `paylist_callback_retry_queue` | 15 | 0 | idx_due(state,next_attempt_at), PRIMARY(uq)(id), uq_retry(uq)(account,provider,provider_ref_hash) | A | kosong |
| `paylist_code_tombstone` | 11 | 3 | idx_d36_kode(kode_unik), idx_d36_nominal(expected_nominal), PRIMARY(uq)(id), uq_d36_invoice_kode_expired(uq)(invoice_id,kode_unik,expired_at_utc) | A | kosong; backfill EXPIRED = keputusan D36 terpisah |
| `paylist_effect_failed_log` | 7 | 0 | idx_failed_at(failed_at), PRIMARY(uq)(id), uq_failed_outbox(uq)(outbox_id) | A | kosong |
| `paylist_effect_outbox` | 14 | 0 | idx_effect_due(status,next_attempt_at,id), PRIMARY(uq)(id), uq_effect_source_log_kind(uq)(source,log_id,kind) | A | kosong |
| `paylist_effect_worker_heartbeat` | 4 | 1 | PRIMARY(uq)(kind) | A | kosong (worker mengisi) |
| `paylist_event_claims` | 10 | 57 | idx_event_log(log_id), idx_event_target(target_id), PRIMARY(uq)(account,event_key) | A | kosong |
| `paylist_evidence_bindings` | 6 | 6 | PRIMARY(uq)(evidence_key) | B | kosong (staging fixture) |
| `paylist_evidence_watch` | 6 | 1 | PRIMARY(uq)(digits,account) | B | kosong (staging fixture) |
| `paylist_legacy_ambiguity` | 12 | 0 | idx_amb_ledger(id_pembayaran), idx_amb_pel_base_state(account,id_pelanggan,base_amount,state), PRIMARY(uq)(account,ledger_key) | A | kosong |
| `paylist_legacy_deny_meta` | 9 | 1 | PRIMARY(uq)(id) | B | awal kosong/meta awal — JANGAN salin fixture audit59; deny-list prod DEFERRED |
| `paylist_legacy_deny_sync_log` | 10 | 25 | PRIMARY(uq)(id), uq_generation(uq)(generation) | B | kosong |
| `paylist_legacy_deny_total` | 3 | 1 | PRIMARY(uq)(total) | B | kosong — JANGAN salin total fixture |
| `paylist_legacy_quarantine_claims` | 13 | 1 | idx_qc_ledger(legacy_pemasukan_id), idx_qc_pel_base_status(account,id_pelanggan,base_amount,status), PRIMARY(uq)(account,log_id,legacy_pemasukan_id) | A | kosong |
| `paylist_legacy_tombstone_total` | 6 | 6 | PRIMARY(uq)(total) | A | kosong; backfill = keputusan D36 |
| `paylist_manual_operations` | 12 | 0 | idx_manual_op_payment(payment_id), idx_manual_op_state(state), PRIMARY(uq)(operation_key_hash) | A | kosong |
| `paylist_manual_releases` | 12 | 4 | PRIMARY(uq)(id), uq_manual_release_evidence(uq)(evidence_key), uq_manual_release_log(uq)(log_id) | A | kosong |
| `paylist_merchant_alias` | 8 | 57 | idx_alias_hash(alias_hash), idx_alias_merchant(merchant_id), PRIMARY(uq)(id) | B | JANGAN salin staging; bangun dari merchant produksi/daftar owner atau kosong terbukti fail-closed |
| `paylist_merchant_registry` | 6 | 52 | idx_merchant_name_hash(name_hash), PRIMARY(uq)(merchant_id) | B | JANGAN salin staging; sama seperti alias |
| `paylist_merchant_tenant` | 5 | 0 | idx_tenant_merchant(merchant_id), PRIMARY(uq)(id), uq_tenant_merchant(uq)(tenant_key,merchant_id) | B | kosong (staging 0) |
| `paylist_mikrotik_provisioning` | 20 | 0 | idx_prov_log(log_id), idx_prov_pelanggan_status(id_pelanggan,status), PRIMARY(uq)(id), uq_prov_pelanggan_gen(uq)(id_pelanggan,generation) | A | kosong |
| `paylist_mikrotik_requeue_audit` | 8 | 3 | idx_requeue_audit_prov(prov_id), PRIMARY(uq)(id) | A | kosong |
| `paylist_receipt_claims` | 4 | 0 | PRIMARY(uq)(receipt_ref) | A | kosong |
| `paylist_retention_config` | 7 | 2 | PRIMARY(uq)(merchant_id) | B | hanya baris `__default__` 30 hari v1; baris merchant fixture JANGAN |
| `paylist_retention_config_history` | 6 | 7 | idx_hist_lookup(merchant_id,effective_from_utc,config_version), PRIMARY(uq)(id), uq_hist_merchant_version(uq)(merchant_id,config_version) | B | 1 baris default v1 |
| `paylist_spent_amount_locks` | 3 | 324 | PRIMARY(uq)(account,amount) | A | kosong |
| `paylist_spent_claims` | 9 | 45 | idx_spent_claim_idtrx(idtrx), idx_spent_claim_log(log_id), PRIMARY(uq)(account,amount,identity_key) | A | kosong |
| `paylist_writer_fence` | 5 | 1 | PRIMARY(uq)(id) | A | 1 baris id=1, `min_writer_version=1`, epoch awal diputuskan owner |

### 3.2 v2New — 27 tabel

| Tabel | Kolom | Baris staging | Indeks | Kelas | Seed produksi |
|---|---|---|---|---|---|
| `paylist_code_tombstone` | 11 | 2 | idx_d36_kode(kode_unik), idx_d36_nominal(expected_nominal), PRIMARY(uq)(id), uq_d36_invoice_kode_expired(uq)(invoice_id,kode_unik,expired_at_utc) | A | kosong; backfill EXPIRED = keputusan D36 terpisah |
| `paylist_legacy_deny_meta` | 9 | 1 | PRIMARY(uq)(id) | B | awal kosong/meta awal — JANGAN salin fixture audit59; deny-list prod DEFERRED |
| `paylist_legacy_deny_sync_log` | 10 | 34 | PRIMARY(uq)(id), uq_generation(uq)(generation) | B | kosong |
| `paylist_legacy_deny_total` | 3 | 4 | PRIMARY(uq)(total) | B | kosong — JANGAN salin total fixture |
| `paylist_legacy_tombstone_total` | 6 | 4 | PRIMARY(uq)(total) | A | kosong; backfill = keputusan D36 |
| `paylist_merchant_alias` | 8 | 50 | idx_alias_hash(alias_hash), idx_alias_merchant(merchant_id), PRIMARY(uq)(id) | B | JANGAN salin staging; bangun dari merchant produksi/daftar owner atau kosong terbukti fail-closed |
| `paylist_merchant_registry` | 6 | 48 | idx_merchant_name_hash(name_hash), PRIMARY(uq)(merchant_id) | B | JANGAN salin staging; sama seperti alias |
| `paylist_merchant_tenant` | 5 | 0 | idx_tenant_merchant(merchant_id), PRIMARY(uq)(id), uq_tenant_merchant(uq)(tenant_key,merchant_id) | B | kosong (staging 0) |
| `paylist_retention_config` | 7 | 2 | PRIMARY(uq)(merchant_id) | B | hanya baris `__default__` 30 hari v1; baris merchant fixture JANGAN |
| `paylist_retention_config_history` | 6 | 7 | idx_hist_lookup(merchant_id,effective_from_utc,config_version), PRIMARY(uq)(id), uq_hist_merchant_version(uq)(merchant_id,config_version) | B | 1 baris default v1 |
| `paylist_writer_fence` | 5 | 1 | PRIMARY(uq)(id) | A | 1 baris id=1, `min_writer_version=1`, epoch awal diputuskan owner |
| `qris_alert_config` | 5 | 1 | PRIMARY(uq)(id) | A | 1 baris `enabled=0`, nomor dari owner — JANGAN salin staging |
| `qris_alert_outbox` | 12 | 42 | PRIMARY(uq)(id), uq_alert_log(uq)(log_id) | A | kosong (historis staging jangan disalin) |
| `qris_allocation_generations` | 6 | 1055 | idx_qris_allocgen_target(proforma_id,id), PRIMARY(uq)(id) | A | kosong |
| `qris_callback_allocations` | 17 | 311 | idx_state(state), idx_target(target_id), PRIMARY(uq)(account,provider,provider_ref_hash), uq_auth_txn(uq)(account,authoritative_txn_id) | A | kosong |
| `qris_callback_retry_queue` | 15 | 0 | idx_due(state,next_attempt_at), PRIMARY(uq)(id), uq_retry(uq)(account,provider,provider_ref_hash) | A | kosong |
| `qris_effect_failed_log` | 7 | 0 | idx_failed_at(failed_at), PRIMARY(uq)(id), uq_failed_outbox(uq)(outbox_id) | A | kosong |
| `qris_effect_outbox` | 15 | 0 | idx_effect_due(status,next_attempt_at,id), PRIMARY(uq)(id), uq_effect_source_log_kind_target(uq)(source,log_id,kind,target) | A | kosong |
| `qris_effect_worker_heartbeat` | 4 | 1 | PRIMARY(uq)(kind) | A | kosong (worker mengisi) |
| `qris_event_claims` | 10 | 73 | idx_event_log(log_id), idx_event_target(target_id), PRIMARY(uq)(account,event_key) | A | kosong |
| `qris_evidence_bindings` | 6 | 6 | PRIMARY(uq)(evidence_key) | B | kosong (staging fixture) |
| `qris_evidence_watch` | 6 | 1 | PRIMARY(uq)(digits,account) | B | kosong (staging fixture) |
| `qris_legacy_quarantine_claims` | 12 | 0 | idx_legacy_log(log_id), idx_legacy_pel_base(id_pelanggan,base_amount), PRIMARY(uq)(account,log_id,legacy_pemasukan_id) | A | kosong |
| `qris_manual_operations` | 13 | 0 | idx_manual_op_pel(id_pelanggan), idx_manual_op_proforma(proforma_id), PRIMARY(uq)(operation_key_hash) | A | kosong |
| `qris_mikrotik_provisioning` | 19 | 0 | idx_prov_log(log_id), idx_prov_pelanggan_status(id_pelanggan,status), PRIMARY(uq)(id), uq_prov_pelanggan_gen(uq)(id_pelanggan,generation) | A | kosong |
| `qris_receipt_claims` | 4 | 4 | PRIMARY(uq)(receipt_ref) | A | kosong |
| `qris_spent_claims` | 10 | 60 | idx_spent_amount(account,amount), idx_spent_log(log_id), PRIMARY(uq)(account,claim_key) | A | kosong |

Catatan kelas B callback v2New: `qris_callback_allocations` +
`qris_callback_retry_queue` kelas A selama `payment/status-handler.php`
dan/atau checkout legacy ikut landing (walau fail-closed); hanya
boleh turun kelas bila keduanya ditahan tertulis dari artefak
(keputusan §10 butir 6) dan caller `bayar.php`/`member/payment.php`
yang merujuk `callback_alloc` terbukti tidak menyentuhnya dalam
keadaan kanal Midtrans v2New nonaktif. Di Warganet callback kelas A
penuh (status-handler + checkout OFF tetap landing).

## 4) Trigger — 73 per billing, 0 di produksi

Trigger staging per tabel (Warganet / v2New; nama persis di
`information_schema.TRIGGERS` staging, badan trigger disalin dari
staging saat DDL konsolidasi dibuat, bukan ditulis ulang):

| Kelompok | Tabel (jumlah) | Perilaku | Aktif sejak migrasi? |
|---|---|---|---|
| Fence penulis `trg_a58_f_*`/`a59`/`a60` | `deposit`(3), `pemasukan`(3), `pemasukan_hotspot`(3, wg), `saldo_history`(3), `saldo_mitra`(3), `pelanggan`(2: UPDATE/DELETE), log(3), `payment`/`proforma`(sebagian), dan tabel kandidat `code_tombstone`, `event_claims`, `legacy_tombstone_total`, `merchant_alias/registry/tenant`, `receipt_claims`, `retention_config(_history)`, `spent_claims`, `writer_fence` (masing-masing 3) | BEFORE INSERT/UPDATE/DELETE: baca `min_writer_version` dari `paylist_writer_fence` id=1; tolak bila `>=2` dan sesi tidak menyetel `@paylist_writer_version` memadai | **Inert** selama `min_writer_version=1` (keadaan staging dan seed rencana). Tetap menambah satu SELECT per tulis pada tabel legacy |
| Append-only generasi | `*_allocation_generations`: `trg_a58_gen_upd`, `trg_a58_gen_del` (+3 fence) | UPDATE/DELETE selalu ditolak `SIGNAL 45000` | **Aktif seketika** (tabel baru, tanpa penulis lama) |
| Binding callback immutable | `*_callback_allocations`: `trg_a58_cb_upd` (settled tidak bisa berubah), `trg_a58_cb_del` (+3 fence) | DELETE ditolak; UPDATE sesudah settled dibatasi | **Aktif seketika** (tabel baru) |
| Registry immutable | `paylist_merchant_registry`: `trg_a58_registry_immutable` (+3 fence) | `merchant_id`/`name_hash` tidak bisa berubah | **Aktif seketika** (tabel baru) |
| Snapshot/deadline immutable | `payment` wg / `proforma` v2New: `trg_a58_snapshot_immutable`, `trg_a59_deadline_immutable` | Kolom snapshot/deadline yang sudah terisi tidak bisa diubah; NULL bebas diisi pertama kali | **Aktif seketika**, null-safe untuk data lama |
| Fence transisi tagihan | `trg_a57_payment_upd` wg / `trg_a57_proforma_upd` v2New | Transisi ke PAID / perubahan `kode_unik` ditolak bila fence `>=2` dan versi penulis kurang | Inert selama min=1 |
| Fence hapus klaim | `trg_a57_tomb_del`, `trg_a57_claims_del`, `trg_a57_legacy_del` | DELETE ditolak bila fence `>=2` | Inert selama min=1 |

Total 73 = Warganet: payment 6, allocation_generations 5,
callback_allocations 5, code_tombstone 4, event_claims 4,
legacy_tombstone_total 4, merchant_registry 4, dan 3 masing-masing
pada 13 tabel lain + pelanggan 2. v2New sama dengan proforma 6
menggantikan payment 6→3 dan tanpa pemasukan_hotspot.

Keputusan yang melekat: (a) trigger ikut migrasi bersama tabelnya —
tanpa trigger, invarian append-only/immutable yang teruji di
staging tidak ada di produksi dan kandidat tidak sama dengan yang
teruji; (b) `min_writer_version` tetap **1** sesudah migrasi dan
port; menaikkannya ke 2 (mematikan penulis lama yang tidak menyetel
versi) adalah keputusan terpisah yang sudah ditunda owner (fence
min=2 deferred) dan tidak boleh ikut terbawa migrasi; (c) skrip
`DROP TRIGGER` darurat untuk kelompok fence di tabel legacy
disiapkan sebelum eksekusi sebagai jalan rollback sempit (§7),
pemakaiannya butuh izin owner saat kejadian.

Risiko trigger: (i) definer/user migrasi dan binlog (§1); (ii)
trigger fence di tabel legacy (`pemasukan`, `pelanggan`, `deposit`,
`saldo_*`) menyentuh jalur tulis produksi yang hidup hari ini —
rehearsal klon wajib menjalankan alur legacy (catat manual, cron
proforma/status, isolir) di atas skema+trigger baru dengan kode
lama dan membuktikan tidak ada penolakan; (iii) bila baris
`paylist_writer_fence` id=1 hilang, badan fence membaca NULL dan
melewatkan tulis (fail-open) — seed + trigger fence pada tabel itu
sendiri mengurangi, tetapi pemantauan baris ini masuk checklist
pasca-migrasi.

## 5) Urutan migrasi idempoten (per billing, Warganet dulu)

### 5.1 Prasyarat sebelum izin eksekusi diminta

1. Perbaikan `notif_time` fraksi detik (audit66 §5) terpasang di
   staging + regression + **freeze manifest baru**; B4 kaki APK
   PASS ulang. DDL konsolidasi boleh disiapkan dan direhearsal
   sebelum itu, eksekusi migrasi produksi disarankan **sesudah**
   freeze final agar skema tidak berubah di tengah jalan. Bila
   owner memilih migrasi DB mendahului B4 untuk memangkas jendela
   port, terima tertulis risiko DDL diulang bila freeze baru
   mengubah skema.
2. DDL konsolidasi satu berkas per billing dihasilkan dari
   `SHOW CREATE TABLE` + `SHOW CREATE TRIGGER` staging untuk §2–§4
   saja (tanpa data, tanpa tabel uji §1), ditinjau baris per baris,
   hash berkas dicatat. Menjalankan ulang puluhan skrip inkremental
   audit31–61 di produksi tetap dilarang (audit66).
3. Rehearsal klon terisolasi dari backup produksi tersanitasi pada
   MariaDB versi persis produksi (10.11.14 / 10.5.28): jalankan DDL
   **dua kali** (idempoten terbukti), ukur durasi + kunci per
   langkah, jalankan kode lama di atas skema baru (alur legacy §4),
   jalankan kandidat staging menunjuk klon hasil rehearsal tanpa
   ubah kode, dan buktikan perilaku seed kosong kelas B
   (merchant/deny/evidence) tidak fatal dan fail-closed.
4. Backup + restore drill terbukti (§6) sebelum jendela dibuka.

### 5.2 Langkah eksekusi (di dalam jendela maintenance, fence naik)

Urutan ini dirancang agar kegagalan di tengah bisa dilanjutkan
(DDL MariaDB tidak transaksional) dan kode lama tetap jalan di
setiap titik berhenti:

1. Snapshot awal: hitungan log per status, matched-unapplied,
   ambiguous, antrean, 918/919/920; hash berkas produksi = audit66
   §4; tidak ada run lain memakai berkas/DB yang sama.
2. Backup berkas + DB (§6), hash dicatat, restore drill klon
   dinyatakan PASS hari itu juga atau jendela batal.
3. `CREATE TABLE IF NOT EXISTS` 31/27 tabel, urutan:
   `paylist_writer_fence` + config (`alert_config`,
   `retention_config(_history)`) → inti settlement (claims,
   generations, tombstone, manual, legacy) → callback → effect/
   alert/mikrotik → merchant/evidence/deny. Tanpa seed dulu.
4. `ALTER TABLE` tabel lama per §2: satu ALTER per tabel untuk
   kolom (`ADD COLUMN IF NOT EXISTS`, MariaDB mendukungnya),
   ALTER terpisah untuk indeks (`ADD INDEX IF NOT EXISTS`),
   `ALGORITHM=INPLACE, LOCK=NONE` bila rehearsal membuktikan bisa;
   bila tidak, kunci singkat diterima dalam jendela (§9).
5. Seed §3 dengan `INSERT ... ON DUPLICATE KEY UPDATE` terbatas
   atau `INSERT IGNORE` + assert nilai sesudahnya (writer_fence
   min=1, alert enabled=0, retention default 30/v1). Seed yang
   sudah ada dengan nilai berbeda = berhenti, jangan ditimpa.
6. Trigger 73: `DROP TRIGGER IF EXISTS` + `CREATE TRIGGER` per
   trigger di bawah fence (jendela tanpa trigger hanya di dalam
   fence; urutan: tabel kandidat dulu, tabel legacy terakhir).
   Alternatif idempoten tanpa jendela: skrip memeriksa
   `information_schema.TRIGGERS` dan hanya membuat yang belum ada
   — dipilih di rehearsal, hasilnya sama.
7. Verifikasi paritas (§5.4) + smoke kode lama (root, login, notify
   GET 405 / POST tanpa secret 401, cron berikutnya diawasi).
8. Keputusan titik pisah: migrasi DB boleh berhenti di sini
   (kode lama di atas skema baru, containment B hardcoded tetap
   berlaku) dan port kode dijadwalkan jendela berikutnya — ini
   memisahkan risiko DB dari risiko kode. Atau lanjut landing kode
   dalam jendela yang sama sesuai rencana audit66 §7–§8. Pilihan
   owner, dinyatakan sebelum jendela dibuka.

### 5.3 Pemetaan collation v2New (keputusan owner)

DDL v2New memetakan `utf8mb4_uca1400_ai_ci` → `utf8mb4_general_ci`
pada 18 tabel (level tabel dan kolom). Konsekuensi yang harus
dibuktikan di rehearsal 10.5: kunci unik berbasis teks
(`evidence_key`, `receipt_ref`, `alias_hash`, `name_hash`,
`operation_key_hash`, kunci klaim) berperilaku sama untuk nilai
ASCII/hex yang dipakai kandidat; perbandingan nama merchant
beraksen bisa berbeda dari deV2 — diterima tertulis atau merchant
registry/alias ditunda sampai ada keputusan. Warganet 10.11 tidak
perlu pemetaan; collation disalin persis staging agar paritas
terbukti apa adanya. `ascii_bin` pada kolom snapshot (§2) didukung
kedua versi.

### 5.4 Verifikasi paritas (gerbang, bukan formalitas)

Skrip verifikasi read-only membandingkan `information_schema`
produksi hasil migrasi vs staging, dinormalisasi hanya untuk:
pemetaan collation v2New §5.3, lebar tampilan int, dan nama tabel
prefix `paylist_`/`qris_` antar-billing tidak dibandingkan silang.
Yang dibandingkan persis: daftar tabel §3, kolom (nama, tipe, null,
default, extra, collation), indeks (nama, unik, urutan kolom),
CHECK `json_valid(payload)` pada `*_effect_outbox`, trigger (nama,
tabel, timing, event, hash badan ternormalisasi), seed §3, dan
918/919/920 persis. Selisih apa pun = jendela tidak ditutup sebagai
sukses; lanjutkan DDL yang kurang (idempoten) atau rollback §7.
Hasil verifikasi + durasi tiap langkah dicatat sebagai bukti.

## 6) Backup DB + berkas di luar webroot

Mengikuti pola audit62/audit66, direktori baru per billing
`audit67-<YYYYMMDD>` (700, berkas 600), backup lama
`audit62b-20261215` tidak ditimpa/dihapus:

- Warganet: `laptopgrt:/usr/local/app/app-warganet-backups/audit67-<YYYYMMDD>/`
- v2New: `stbjkt:/usr/local/app/v2New-backups/audit67-<YYYYMMDD>/`

Isi wajib: (1) dump DB konsisten `mariadb-dump
--single-transaction --routines --triggers --events` (kredensial
dari konfigurasi host, tidak dicetak), SHA256 + ukuran dicatat,
**restore drill ke klon terisolasi terbukti sebelum migrasi**;
(2) salinan persis setiap berkas yang akan diganti pada fase port
+ daftar "landing baru" untuk berkas yang belum ada di produksi;
(3) compose/container inspect (image ID persis), cron host yang
disentuh, dan untuk v2New salinan `.env` 600 di dalam direktori
backup (secret tidak keluar host, tidak dicetak); (4)
`hash-sebelum.txt`/`hash-sesudah.txt`, README jendela/rollback/SLA.
Ukuran: dump Warganet ±5 MiB di disk bebas 396 GB (aman); dump v2
±103 MiB di sisa disk stbjkt 3,0 GB (cukup untuk dump + satu klon,
tidak untuk klon berulang yang ditinggalkan — retensi dan
penghapusan klon/dump diputuskan owner, penghapusan hanya atas
izin per item). Dump memuat data pelanggan: 600, tidak keluar
host, retensi tertulis.

## 7) Rollback = pause/manual (bukan restore membabi buta)

- Skema hasil migrasi bersifat aditif: tabel/kolom/indeks baru
  inert bagi kode lama (dibuktikan rehearsal §5.1 butir 3).
  Rollback fase DB = berhenti di titik itu, containment B tetap
  aktif, eskalasi owner, forward-fix dengan DDL idempoten yang
  sama. **Jangan drop tabel baru** (bisa berisi karantina/ klaim
  sah), **jangan restore dump menimpa transaksi sah** sesudah
  jendela, jangan restore .bak audit55, jangan membuka rematch
  rentan.
- Bila trigger fence di tabel legacy terbukti mengganggu alur
  produksi: turunkan hanya kelompok trigger itu dengan skrip drop
  yang sudah disiapkan (§4), atas izin owner saat kejadian,
  catat trigger yang diturunkan; trigger append-only/immutable di
  tabel kandidat tetap.
- Rollback fase kode = rencana audit66 §7 butir 5: fence/
  containment tetap naik, antrean ditahan karantina, pelepasan
  manual berbukti ≤24 jam, restore berkas hanya ke keadaan
  containment audit62 atas keputusan owner, berkas landing baru
  dinonaktifkan.
- Event first-delivery yang tertahan selama fence tidak hilang dan
  tidak dilepas massal; sesudah fence turun mereka masuk matcher
  yang berlaku dan tunduk invarian audit66 §9.

## 8) Containment env vs hardcode — opsi + rekomendasi

Keadaan: produksi gate hardcoded aktif (audit62); kandidat
`getenv('PAYLIST_CONTAINMENT_B')==='1'`, default OFF; env
`PAYLIST_*` absen di kedua produksi dan kedua staging saat probe
audit66. Kandidat juga butuh `PAYLIST_MIDTRANS_ENV=production` dan
`PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` terbaca jalur yang sama
(checkout tetap OFF; kanal Midtrans v2New tetap dikecualikan).

| Opsi | Mekanisme | Kelebihan | Risiko/biaya |
|---|---|---|---|
| A. Env container (rekomendasi audit66) | Tambah env ke definisi container produksi, recreate di jendela | Artefak teruji tidak berubah (hash manifest tetap); containment bisa dicabut tanpa deploy kode | Recreate = maintenance tersendiri; image ID harus persis sama (Warganet `html:latest` PHP 7.4 — recreate dari tag yang bergerak bisa mengganti PHP); lokasi compose v2New belum terpetakan di probe; bukti `getenv` SAPI web + CLI wajib |
| B. `SetEnv` Apache (vhost) | `SetEnv PAYLIST_CONTAINMENT_B 1` dst di konfigurasi vhost container, reload Apache | Tanpa recreate; artefak tidak berubah; berlaku semua entry point di vhost itu | Berkas konfigurasi di dalam container hilang saat recreate berikutnya bila tidak masuk definisi image/compose — wajib dicatat sebagai utang konfigurasi; worker CLI/cron tidak membaca SetEnv, butuh env wrapper sendiri; `.htaccess` per-direktori tidak cukup (caller rematch tersebar) |
| C. `auto_prepend_file` + `putenv` dari berkas env | Loader kecil membaca berkas di luar webroot lalu `putenv` | v2New sudah punya `.env` + pola `v2_env`; tanpa recreate | Berkas loader baru = perubahan artefak di luar manifest kandidat (freeze ulang bagian itu); Warganet belum punya berkas env; risiko loader gagal = gate OFF diam-diam, wajib fail-closed terbukti |
| D. Hardcode aktif di matcher | Ubah `paylist_match.php`/`qris_match.php` seperti audit62 | Nol ketergantungan env; containment tidak bisa hilang karena recreate/env kosong | Hash artefak berubah → freeze + harness containment + targeted rerun atas hash persis itu di staging sebelum port; mencabut containment kelak butuh deploy kode |

**Rekomendasi audit67: opsi A (env=1) bila recreate terbukti aman
di rehearsal** (image ID sama, mount sama, bukti SAPI web
`apache2handler` + CLI worker/cron + fixture karantina nol kredit;
env hanya terbaca CLI = berhenti). Bila recreate Warganet tidak
bisa dijamin image-nya persis, pakai **opsi B** untuk Warganet
dengan utang konfigurasi dicatat, bukan memaksakan recreate.
Opsi C tidak direkomendasikan (artefak baru di jalur kritis).
Opsi D sah bila owner lebih memilih kepastian gate daripada
keutuhan hash, dengan biaya freeze+harness ulang dinyatakan di
muka. Apa pun pilihannya: `containment_b.php` +
`containment_release.php` lama dipertahankan di disk sebagai jalur
rollback, SLA tinjau/lepas manual ≤24 jam tetap sampai owner
mencabut tertulis, dan keputusan ditulis sebelum eksekusi.

## 9) Estimasi downtime / kunci tabel (estimasi, wajib diukur di rehearsal)

Angka berikut **estimasi** dari ukuran terukur §1–§2, bukan bukti;
rehearsal klon versi persis produksi yang menetapkan angka resmi.

| Langkah | Warganet | v2New | Kunci/downtime |
|---|---|---|---|
| Backup dump + hash | <1 menit | ±1–3 menit | `--single-transaction`, tanpa kunci tulis berarti |
| CREATE 31/27 tabel kosong | detik | detik | Metadata saja |
| ALTER kolom+indeks tabel lama | detik per tabel (terbesar `paylist_log` 3.916 baris/1,8 MiB) | detik per tabel (terbesar `qris_notif_log` 6.087 baris/2,3 MiB) | Kunci metadata singkat per ALTER; `LOCK=NONE` bila rehearsal membuktikan |
| Seed + 73 trigger | detik | detik | Di bawah fence |
| Verifikasi paritas + smoke | 5–10 menit | 5–10 menit | Baca saja |
| **Total fase DB dalam fence** | **estimasi <15 menit** | **estimasi <20 menit** | Jendela maintenance yang diminta: **60 menit Warganet, 90 menit v2New** (termasuk buffer, snapshot, keputusan titik pisah) |
| Fase port kode (bila jendela terpisah) | sesuai audit66 §8 | sesuai audit66 §8 | Landing di bawah fence + penahan jalur masuk; worker diaktifkan terakhir satu per satu |

Hindari cron Warganet 10:00–10:05 dan cronetter v2New 00:01;
jangan jalankan cronetter penuh siang hari (D4, DB bersama).
Selama fence naik, halaman pelanggan diusahakan tetap hidup;
yang ditahan adalah notify/callback/checkout/rematch.

## 10) Drift berkas bersama — daftar persis + opsi sinkronisasi

Diff statistik probe audit67 (produksi → staging; isi berkas tidak
dicetak). Hasil merge apa pun = hash baru = freeze + regresi
terdampak ulang; artefak final dihitung ulang sesudah keputusan
ini, bukan sebelumnya.

### 10.1 Warganet (3 berkas + 1 landing baru)

| Berkas | Staging | Produksi | Diff | Rekomendasi |
|---|---|---|---|---|
| `finance/in.php` | 816 B/10 baris, stub 410 "jalur manual lama dinonaktifkan" | 6.412 B/143 baris, jalur manual lama aktif | +9/−142 | **Keputusan owner eksplisit:** landing stub mematikan jalur manual lama produksi (penggantinya `finance/manual_in.php` kanonis) — ini perubahan perilaku produksi, bukan sekadar port. Alternatif mempertahankan produksi = bypass manual P0 tetap hidup (tidak direkomendasikan). Alternatif merge manual_in ke in.php = artefak baru + harness |
| `cust/in.php` | 648 B/10 baris, stub 410 sejenis | 7.814 B/152 baris aktif | +9/−151 | Sama seperti di atas, keputusan berpasangan |
| `payment/index.php` | 43.631 B/745 baris, fungsi baru `paylistAksi`, rematch+CSRF | 32.760 B/601 baris | +144/−0 (staging superset) | Landing versi staging; verifikasi UI browser (fungsi tetangga) wajib |
| `finance/manual_in.php` | ada di kandidat (hash audit66) | belum ada | landing baru | Landing bersama keputusan stub di atas; auth+CSRF+scope terbukti di staging |

### 10.2 v2New (7 berkas)

| Berkas | Staging deV2 | Produksi v2New | Diff | Rekomendasi |
|---|---|---|---|---|
| `functions/kontak.php` | 5.021 B/132 baris, +`kontak_wa_stub_endpoint/identity_ok` | 2.658 B/82 baris, jalur notif2 live (`no_hp2/email2/wa2`) | +53/−3 | Merge 3-arah: pertahankan notif2 produksi, ambil kebutuhan kandidat; fungsi stub WA staging **tidak boleh aktif di produksi** — buktikan nonaktif atau strip (strip = hash baru + freeze) |
| `regist/index.php` | 26.858 B/613 | 26.946 B/617 | +18/−22 | Merge 3-arah; caller kode-birth harus tetap lewat `qris_kode_birth_rematch()` kandidat |
| `cust/add_cust.php` | 50.704 B/1.093, notif2 utuh | 50.204 B/1.082, notif2 utuh | +24/−13 | Merge 3-arah, sama seperti regist |
| `cron/cronetter.php` | 23.753 B/672, ada penanda stub | 23.056 B/659, notif2 utuh | +30/−17 | Merge 3-arah; penanda stub staging dibuktikan tidak mengubah perilaku produksi; uji cron di klon, bukan cronetter penuh siang hari |
| `payment/index.php` | 62.827 B/885, UI rematch operator + CSRF | 47.162 B/722 | +170/−7 | Landing hasil merge (staging dominan); verifikasi UI browser wajib |
| `finance/send_email.php` | 4.186 B/132, deadline+sink | 2.558 B/93 | +45/−6 | Merge; sink email staging tidak boleh ikut; deadline dipertahankan bila caller kandidat membutuhkannya |
| `router/routeros_api.class.php` | 20.701 B/546, +4 method deadline | 15.284 B/436 | +145/−35 | Landing staging sesudah uji MikroTik dummy; periksa caller produksi lain di luar kandidat yang memakai class ini |

Opsi sinkronisasi umum: (1) **merge 3-arah per berkas di staging**
(basis = produksi hari ini, cabang kandidat) lalu freeze +
regresi terdampak + verifikasi UI — direkomendasikan untuk semua
kecuali stub Warganet yang butuh keputusan perilaku; (2) timpa
produksi dengan staging apa adanya — **ditolak** (menghapus
notif2/audit-log live dan membawa stub/sink staging); (3) tunda
berkas drift dari artefak — hanya sah per berkas bila caller-nya
terbukti tidak dibutuhkan kandidat, dinyatakan tertulis.

## 11) Risiko per item (ringkas)

| Item | Risiko utama | Mitigasi di rencana |
|---|---|---|
| Tabel kelas A kosong di produksi | Pembayaran lama sah tidak punya klaim/generasi; matcher bisa salah menilai legacy | Rehearsal klon data produksi tersanitasi + invarian audit66 §9; legacy quarantine/deny berperilaku fail-closed terbukti |
| Seed kelas B | Menyalin fixture staging mengaktifkan alert/deny/merchant palsu di produksi | Seed §3 per tabel, assert sesudah seed, alert enabled=0 |
| Collation v2New 10.5 | DDL gagal di tengah jendela; semantik unik berubah | Pemetaan §5.3 + rehearsal 10.5.28 persis, jalan dua kali |
| Trigger fence tabel legacy | Jalur tulis produksi tertolak / melambat | min=1 inert, rehearsal alur legacy kode lama, skrip drop darurat §7 |
| Trigger immutable | Koreksi data sah oleh operator tertolak | Null-safe snapshot; append-only hanya tabel baru; prosedur koreksi lewat pelepasan berbukti, bukan UPDATE langsung |
| ALTER tabel lama | Kunci metadata menahan tulis | Tabel <2,5 MiB, jendela sepi, `LOCK=NONE` bila terbukti, durasi diukur rehearsal |
| Env containment | Gate OFF diam-diam sesudah port/recreate | Bukti SAPI web+CLI+fixture karantina; opsi §8 diputuskan tertulis |
| Drift stub Warganet | Jalur manual lama mati tanpa pengganti siap / bypass tetap hidup | Keputusan owner berpasangan dengan manual_in §10.1 |
| Drift kontak/send_email/cronetter v2New | Notif2 live rusak, stub/sink staging aktif di produksi | Merge 3-arah + strip stub/sink + verifikasi UI + uji sink terisolasi |
| PHP 7.4 Warganet | Kandidat lolos 8.4 gagal parse di produksi | `php -l` container tujuan atas artefak final sebelum landing |
| Disk stbjkt 3,0 GB | Dump+klon memenuhi disk produksi | Hitung sebelum jendela, klon di host lain/di­hapus atas izin, retensi tertulis |
| Fence/lock namespace stbjkt | Port v2New mengunci/membersihkan fence deV2 | Namespace sendiri terbukti tidak saling mengunci (audit66 §2) |

## 12) Keputusan owner yang dibutuhkan persis

Rencana ini tidak menjalankan apa pun. Untuk maju, owner perlu
memutuskan (boleh bertahap, urutan disarankan):

1. **Perbaikan B4 dulu** (audit66 §5): parser `notif_time` fraksi
   detik di server (rekomendasi) atau format APK; otorisasi
   regression + freeze baru + ulangi B4 emulator. Tanpa B4 PASS,
   port tetap tidak jalan; DDL konsolidasi + rehearsal klon boleh
   disiapkan paralel atas izin terpisah.
2. **Izin migrasi DB produksi terpisah per billing** atas daftar
   persis §2–§4 (31/27 tabel, kolom/indeks, 73 trigger), termasuk
   apakah eksekusi DB mendahului B4 PASS atau sesudah freeze final
   (§5.1 butir 1), dan apakah fase DB dan fase kode satu jendela
   atau dipisah (§5.2 butir 8).
3. **Seed kelas B**: merchant registry/alias dibangun dari apa
   (daftar owner / turunan produksi / kosong fail-closed), alert
   config nomor + tetap `enabled=0`, retention hanya default,
   legacy deny/tombstone kosong tanpa backfill, epoch
   `writer_fence` awal dan `min_writer_version` tetap 1.
4. **Pemetaan collation v2New** `utf8mb4_uca1400_ai_ci` →
   `utf8mb4_general_ci` (§5.3) diterima, atau upgrade MariaDB
   v2New dijadwalkan di luar MVP.
5. **Containment**: opsi A env container (rekomendasi, dengan
   syarat rehearsal), B SetEnv, atau D hardcode (§8) — per
   billing boleh beda, ditulis sebelum eksekusi.
6. **Drift**: stub 410 `finance/in.php` + `cust/in.php` Warganet
   landing (matikan jalur manual lama, manual_in pengganti) atau
   tidak; merge 3-arah 7 berkas v2New + strip stub/sink; landing
   `payment/status-handler.php` + `checkout.php` legacy v2New
   dalam keadaan fail-closed atau ditahan dari artefak.
7. **Jendela + backup**: jendela maintenance per billing (estimasi
   §9), lokasi/retensi dump+klon (khusus disk stbjkt), dan
   otorisasi fixture invarian staging audit66 §9 atas artefak
   final.

Sesudah keputusan 1–7 dan B4 PASS + preflight hijau, urutan tetap
**Warganet dulu, lalu v2New**, checkout Midtrans tetap **OFF**,
containment tetap aktif sampai owner mencabut tertulis. Merge/
pilot/capture tetap otorisasi tersendiri. D17 NOT RUN, provenance
B5 backlog, Tripay DEFERRED, D19 owner — tidak ditutup rencana ini.

Mohon **re-audit independen** atas rencana audit67 ini: periksa
daftar persis §2–§4 terhadap staging/produksi, pemetaan collation
§5.3, seed §3, trigger §4, urutan idempoten §5, backup/rollback
§6–§7, opsi containment §8, estimasi §9, drift §10, dan apakah
keputusan §12 memang yang dibutuhkan owner — tanpa menghidupkan
backlog pasca-MVP sebagai prasyarat.
