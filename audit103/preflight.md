# Audit103 — Preflight read-only aktual staging + peta containment grant

Tanggal: 19 Des 2026. Bahasa: Indonesia.
Status keseluruhan **NO-GO / RELEASE HOLD, release OFF**. Dokumen ini
inventaris read-only + usulan, bukan GO, bukan izin merge/deploy/
provisi/DDL/pilot/capture/replay/charge/kirim live. Tidak ada mutasi
produksi/staging live, tidak ada probe endpoint (HTTP/GET/POST),
tidak ada secret/baris pelanggan dicetak, tidak publish/post.

Dasar: re-audit audit102 `review-7866143408.txt` (ACCEPT R1/R2/v2
scope iso terintegrasi segar; **A102-M1 BLOCK staging apply**:
alternatif migrasi `validated-watch-contract.sql` di audit102.md
salah — hanya REVOKE INSERT watch + prosedur, tanpa fungsi/view
R1 dan definisi prosedurnya basi `VARCHAR(32)` non-BINARY) dan
`review-7866145254.txt` (backup A100-B pending terpisah, publish
STOP). Kandidat terpaku head
`c62ee1056a75977638808c0e9deed2f39199c991`, manifest
`6c81c7a17e308ece4d00918fc4fabd9403e595dc9c08958e8624da5e1383f82c`,
66/66 berkas cocok hitung ulang auditor.

Metode probe segar: SSH read-only laptopgrt2 (staging saja) via
tunnel + kunci dikenal, skrip `probe-laptopgrt2.sh` /
`probe-laptopgrt2-2.sh` dijalankan `bash -s` lewat stdin (nol berkas
ditulis di host), query hanya `SELECT/SHOW` agregat +
`information_schema`/`mysql.*_priv`, `docker ps/inspect` (hanya
kunci env nonsecret checkout), `ss`, daftar cron. Log:
`probe-laptopgrt2-1.log`, `probe-laptopgrt2-2.log`.
deV2/stbjkt dan laptopgrt (produksi) **tidak diprobe segar** pada
bagian ini: deV2 berbagi host produksi stbjkt dan jalur akses DB
read-only-nya tidak terbukti aman dari bukti tersimpan di workspace
ini, jadi keadaan segarnya **UNKNOWN** dan yang dipakai adalah
bukti audit98 berlabel jam. Sesuai instruksi: akses
berisiko/unknown = catat UNKNOWN, jangan probe.

Catatan koeksistensi: saat probe 18:43 WIB ada kontainer
`paylist-job-17941-87752b` baru naik 1 detik di laptopgrt2
(pekerjaan lain berjalan). Tidak disentuh; angka di bawah adalah
snapshot 18:43:35–18:43:50 WIB dan bisa berubah oleh run lain.

## 1. Inventaris aktual: VERIFIED vs UNKNOWN

### 1.1 laptopgrt2 staging WG — VERIFIED segar 19 Des 18:43 WIB

Sumber: probe di atas, host `laptopgrt2`, jam host WIB.

| Butir | Keadaan aktual |
|---|---|
| Kontainer staging | `warganet-staging` Up 2 hari :3110, `paylist-staging` Up 4 hari :4211, `shnet-staging` :4111, `iqra-staging` :4701; semua listen `0.0.0.0`+`[::]`; MariaDB listen `0.0.0.0:3306` |
| Checkout staging | `warganet-staging`: `PAYLIST_MIDTRANS_ENV=production`, `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` — **checkout OFF VERIFIED segar**. `paylist-staging`/`shnet-staging` tanpa flag itu (bukan kontainer checkout Midtrans; status checkout-nya UNKNOWN/tidak relevan, jangan disimpulkan OFF) |
| Cron staging | `paylist-deny-refresh` tiap 6 jam + status-only tiap jam; `wg-staging-a34-watchdog`, `wg-staging-cb-retry-worker`, `wg-staging-effect-worker` tiap menit via `/usr/local/bin/paylist-wg-cron.sh`; backup 04:30 + sync `*/30` (lihat gerbang backup). Crontab root kosong |
| MariaDB host staging | **11.8.9-MariaDB-0+deb13u1** — bukan 10.11.14 (WG produksi/iso WG) dan bukan 10.5.28 (v2/iso v2). Kandidat belum pernah diuji composed di 11.8.9; staging apply di host ini = versi ketiga yang belum terbukti |
| Charset/collation server | `character_set_server=utf8mb4`, `collation_server=utf8mb4_uca1400_ai_ci`, `collation_database=utf8mb4_uca1400_ai_ci`, sql_mode `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION` |
| Skema | `warganet_staging` utf8mb4/**utf8mb4_uca1400_ai_ci**; `warganet` (standby salinan) utf8mb4/utf8mb4_general_ci. Tabel campuran: `paylist_log`/`payment`/`pelanggan`/`mitra`/`pemasukan*`/`paylist_receipt_claims`/`paylist_evidence_bindings` general_ci; `paylist_manual_operations`/`paylist_manual_releases`/`paylist_evidence_watch`/`paylist_alert_outbox`/`paylist_effect_outbox` uca1400_ai_ci |
| Kolom kunci | `paylist_manual_operations.result_json` text utf8mb4/uca1400_ai_ci, `operation_key_hash` char(64) uca1400_ai_ci; `paylist_log.receipt_ref` varchar(64) general_ci; `paylist_receipt_claims.receipt_ref`+`account` general_ci; `paylist_evidence_watch.digits/account/provider` uca1400_ai_ci. Campuran collation persis kelas yang di iso membuat recomputed NULL sebelum param ascii+BINARY — kandidat A102 sudah menanganinya di iso, host aktual ini belum diuji |
| `matched_id_pelanggan` | **`bigint(20)` masih** di `warganet_staging.paylist_log` (dan standby `warganet`). DDL varchar topup audit100 (`topup-ddl.sql`) **belum terpasang staging live** — jalur karantina topup `08…` di staging aktual masih cacat audit99, bukan keadaan kandidat iso |
| Principal kandidat | **Tidak ada** `paylist_notify_wg`, `qris_notify_v2`, writer authority, maupun akun definer di host ini (pencarian user `%paylist%/%qris%/%notify%/%writer%/%definer%/%deny%` hanya menemukan dua di bawah). Delta audit101/A102 **belum terpasang staging live** — keadaan staging adalah jalur segar, bukan parsial A101 |
| Grant aktual (tersanitasi) | `paylist_stg@172.17.0.%`: USAGE + **ALL PRIVILEGES `paylist_staging.*`** (skema pusat shnet, bukan `warganet_staging`). `paylist_deny_ro@172.21.0.2`: SELECT `warganet_staging.*`. Level-database `warganet_staging`: `warganet_stg@172.%` dan `c2_maint_wg@172.%` masing-masing SELECT/INSERT/UPDATE/DELETE/CREATE/DROP/ALTER/TRIGGER/EXECUTE = Y, GRANT = N. `ssl_type` kosong untuk semua yang ditemukan — **REQUIRE SSL belum berlaku siapa pun** |
| Grant INSERT watch | **ABSENT untuk principal notify** (principalnya tidak ada; `tables_priv`/`columns_priv` untuk `paylist_evidence_watch`/`paylist_receipt_claims`/`paylist_manual_operations` kosong). Tetapi pool lebar `warganet_stg`/`c2_maint_wg` memegang INSERT level-database, jadi tulis watch efektif tetap ada lewat pool umum — persis prasyarat provisi audit98, belum berubah |
| Rutin/view kandidat | **Nol** rutin `%notify%/%tuple%/%watch%` dan nol view `%notify%` di `warganet_staging`/`warganet`: fungsi hash R1, view proyeksi, prosedur `paylist_notify_watch_anchor` belum ada staging live |
| Trigger staging | Banyak trigger warisan a57–a71 (fence/claims/callback/registry/dll.) di `warganet_staging`; tidak ada trigger marker kandidat audit94/95 dalam daftar. Keadaan trigger ≠ kandidat iso |
| Watch existing | `paylist_evidence_watch` staging: **1 baris**, account `warganet`, provider `gopay`, target_id ≠ 0. Tidak ada baris account lain/provider `auto`/`shopeepay` |
| Receipt claims existing | `paylist_receipt_claims` staging: **0 baris**, semua account |
| Agregat log staging | `paylist_log` 3.110 baris: logged 3.047, matched 60 (59 applied), ambiguous 3; `receipt_ref` NULL di semua baris. Invarian seed iso 918/919/920 **tidak diverifikasi di staging live** (itu invarian fixture iso; baris pelanggan tidak di-query) — statusnya UNKNOWN/tidak berlaku sebagai invarian staging |
| Binlog/policy fungsi | `log_bin=OFF`, `log_bin_trust_function_creators=OFF`, `binlog_format=MIXED`, `have_ssl=YES`, `require_secure_transport=OFF`. Di host ini binlog mati sehingga privilege pembuatan fungsi NOT DETERMINISTIC tidak menghalangi dari sisi binlog; ini **bukan** bukti kebijakan deV2/produksi dan bukan izin melonggarkan global di mana pun |
| Akun non-login definer | Kolom `mysql.user` yang ada hanya `ssl_type`, `password_expired`, `max_user_connections` — **tidak ada `account_locked`** di MariaDB 11.8.9 host ini. Cara membuat definer tidak bisa login aplikasi tanpa mematahkan DEFINER (password expired? host scope sempit + REQUIRE SSL + tanpa kredensial aplikasi?) **UNKNOWN**, wajib dibuktikan di iso versi target sebelum provisi, sesuai tuntutan re-audit M1 |

### 1.2 deV2/v2 (stbjkt) + WG produksi (laptopgrt) — bukti audit98, segar UNKNOWN

Sumber: audit98 D2 probe 19 Des 2026 **11:17–11:24 WIB**
(`audit98-publish/audit98/d2.md`), tidak diulang segar di sini.

- VERIFIED saat itu: stbjkt MariaDB **10.5.28** (`v2` prod :4660,
  `deV2` staging :4600), laptopgrt MariaDB **10.11.14**
  (`warganet` prod :3100); skema `v2`/`deV2`/`warganet`
  utf8mb4_general_ci; `payload_json` utf8mb4_bin di v2/deV2,
  general_ci di warganet.
- Grant: lebar level-database host `%` (`v2@%`, `admin@%` belasan
  skema, `dev2_stg@%`+`c2_maint_stg@%` di `deV2.*`,
  `warganet@%`), nol grant tabel/kolom produksi, nol REQUIRE SSL,
  nol trigger skema produksi; satu-satunya principal sempit
  `paylist_migrator_wg@localhost` (SELECT/INSERT/CREATE/ALTER/
  TRIGGER). Principal notify/writer/definer kandidat belum
  terprovisi di kedua host.
- Checkout OFF hanya staging (deV2 + warganet-staging, env
  production + enabled=0 fail-closed; warganet-staging ditegaskan
  segar §1.1). Checkout legacy produksi hidup hardcoded
  `isProduction`, dipisahkan dari release Paylist — jangan
  disimpulkan produksi OFF.
- Marker existing nol baris (13 pola, v2 6.749 + warganet 4.249
  baris log); kolom log produksi belum lengkap (tanpa
  `spent_of_log_id`/`rematch_count`/`last_rematch_at`/
  `rematched_by`/`receipt_ref`) sehingga trigger kandidat tidak
  bisa dipasang apa adanya di produksi.
- Firewall host tidak membatasi sumber port billing/DB di
  stbjkt/laptopgrt; tunnel mode token, ingress efektif di
  dashboard. Ingress dashboard + NAT router **UNKNOWN**.
- UNKNOWN segar 18:43 WIB: versi/collation/grant/checkout/cron/
  route deV2 dan WG produksi saat ini, account watch existing v2,
  grant INSERT watch v2, binlog policy stbjkt/laptopgrt, invarian
  apa pun di kedua host. Jangan pakai angka 11:17 sebagai keadaan
  18:43 tanpa label jam.

### 1.3 Konsekuensi preflight untuk M1

1. Staging WG aktual = **keadaan segar tanpa delta A101/A102**,
   jadi jalur `validated-watch-contract.sql` sebagai pengganti
   tidak berlaku di sini; yang dibutuhkan tetap satu rencana
   migrasi state-aware M1 (segar + parsial A101 konvergen ke
   definisi/grant akhir persis sama), dibuktikan iso dua jalur +
   interupsi/rerun + rollback aman. Dokumen ini tidak menggantikan
   bukti M1 itu.
2. Target staging WG berjalan di MariaDB **11.8.9** dengan
   collation skema uca1400 dan `matched_id_pelanggan` bigint —
   tiga drift dari kandidat iso (10.11.14 WG, general_ci, varchar
   topup). Provisi staging tanpa menutup drift ini akan menguji
   sistem yang berbeda dari yang diterima re-audit.
3. Pool lebar `warganet_stg`/`c2_maint_wg` (EXECUTE termasuk) dan
   `paylist_stg` ALL di skema lain adalah keadaan awal yang harus
   masuk fingerprint preflight tersanitasi (SHOW GRANTS persis,
   hash skema kanonis, manifest berkas runtime efektif, image ID)
   sebelum mutasi staging apa pun, per re-audit M1. Hash skema WG
   iso audit102 tidak tercatat (dump hidup) — jangan diulang.

## 2. Peta containment grant lebar pra-ada (usulan, tidak diterapkan)

Dasar: `candidate/notify_principal.sql` (audit94, grant notify
terenumerasi dari kode terjangkau notify saat itu),
`candidate/grant-delta.sql` (audit101-B, SELECT sempit + catatan
REVOKE tertunda), `candidate/principal-delta.sql` A102 (view hash +
prosedur watch, tanpa INSERT watch langsung), kode kandidat
`candidate/final/{paylist,bayarQR}/`, dan bukti audit98 §1.2.
Re-audit A102: grant lebar ini pra-ada, bukan P0 baru, tetapi
principal notify kompromi bisa melewati containment operator-only
— gerbang finansial/provisi konkret. **Semua REVOKE di bawah
usulan bersyarat**: hanya sesudah negatif principal aktual
(mutasi langsung ditolak) + positif jalur hold (karantina terikat,
duplikat ACK, jangkar watch) hijau di iso/staging, satu per satu
terukur. Jangan cabut dengan menebak, jangan lebarkan grant.

### 2.1 Query hold-only yang benar-benar dibutuhkan notify

Mode containment MVP (release OFF, pelepasan hanya operator/
writer berbukti): notify hanya boleh menangkap, mengikat
karantina, menjawab duplikat, menjangkar watch tervalidasi, dan
mengantrikan alert. Yang dibutuhkan:

- SELECT `(id, secret_hash)` `paylist_config` (auth endpoint).
- INSERT `paylist_log`/`qris_notif_log` (ODKU `id=id`) + UPDATE
  kolom log terbatas: kolom identitas untuk cek privilege ODKU
  (trigger marker menolak ubah nyata), `match_status`,
  `apply_note`, `matched_id_payment`/`matched_id_proforma`,
  `matched_id_pelanggan`, `receipt_ref`, `rematch_count`,
  `last_rematch_at`, `rematched_by`. Kandidat penyempitan kolom:
  `applied_at` + `spent_of_log_id` hanya ditulis apply/operator —
  usulan cabut UPDATE dua kolom itu dari notify, buktikan positif
  hold + negatif mutasi langsung dulu (belum terbukti, jangan
  langsung cabut).
- SELECT kandidat: `payment`/`proforma`, `pelanggan`, `mitra`,
  `saldo_mitra`, `poin_status`, `pppoe`/`router` (baca saja).
- SELECT kolom sempit tombstone/generasi dari delta A102:
  `paylist_legacy_tombstone_total(total)`,
  `paylist_code_tombstone(expected_nominal, invoice_id)`,
  generasi `(id, payment_id/proforma_id, kode_unik,
  expected_nominal, kind, allocated_at)`.
- SELECT view proyeksi hash saja (tuple/binding/release/watch/
  receipt-claim status) — tanpa SELECT mentah
  `result_json`/`evidence_key`/`digits`/`receipt_ref`.
- EXECUTE prosedur watch anchor saja (account/provider/target
  tetap di SQL). Tanpa INSERT watch langsung (sudah tertutup R2
  di kandidat; staging aktual grant itu memang absen §1.1).
- INSERT `paylist_alert_outbox`/`qris_alert_outbox` (alert
  karantina first-delivery, `paylist_fd_alert`). UPDATE outbox
  (claim/finalize) + INSERT `report` adalah jalur worker/alert
  flush, bukan kebutuhan notify — usulan pindah ke principal
  worker terpisah, buktikan worker staging tidak memakai
  principal notify sebelum cabut.
- INSERT klaim per-event/spent **di dalam transaksi apply/
  pelepasan operator** — bukan hold-only. Lihat §2.2.

### 2.2 Usulan REVOKE/filter minimal per grant lebar

| Grant pra-ada (notify_principal.sql) | Dipakai siapa di kode kandidat | Usulan minimal (bersyarat bukti) |
|---|---|---|
| WG `UPDATE payment` tabel utuh | `paylist_apply.php` saja (status PAID) | REVOKE UPDATE payment dari notify; writer authority saja. Filter kolom tidak cukup (status+metode adalah efek ekonomi itu sendiri) |
| WG `UPDATE pelanggan`, `UPDATE mitra` tabel utuh | apply saja (masa_aktif/poin/status; saldo mitra topup) | REVOKE UPDATE keduanya dari notify; writer saja |
| v2 `UPDATE proforma` tabel utuh | apply (status PAID) **dan** matcher (merchant_id_snapshot, code_retired_at, transisi EXPIRED+snapshot retensi, kode_unik alloc/release) | Jangan cabut membabi buta: sempitkan ke kolom matcher non-ekonomi saja **atau** pindahkan tulis matcher itu ke writer/job operator, lalu REVOKE sisanya. Kolom status/tanggal_bayar wajib keluar dari notify. Pilihan = keputusan owner + bukti positif hold v2 |
| v2 `UPDATE pelanggan` tabel utuh | `qris_apply.php` saja | REVOKE UPDATE pelanggan dari notify; writer saja |
| WG INSERT `pemasukan`, `pemasukan_hotspot`, `saldo_history`; v2 INSERT `pemasukan` | ledger apply saja | REVOKE INSERT ledger dari notify; writer saja |
| INSERT `paylist_effect_outbox`/`qris_effect_outbox` | enqueue efek sesudah apply | REVOKE dari notify; writer/worker saja |
| INSERT+UPDATE `*_alert_outbox`, INSERT `report` | INSERT alert = notify (keep); UPDATE+report = alert worker/flush | Keep INSERT alert; usulan REVOKE UPDATE alert_outbox + INSERT report dari notify sesudah principal worker terbukti terpisah |
| INSERT `*_event_claims`, `*_spent_claims`, WG `paylist_spent_amount_locks`, INSERT/UPDATE `*_legacy_quarantine_claims` | klaim atomik di transaksi apply/pelepasan operator; legacy quarantine release = operator | Usulan REVOKE tulis klaim dari notify (hold-only tidak mengklaim spent/event), writer saja — **tetapi** buktikan dulu tidak ada jalur first-delivery hold yang menulis klaim sebelum karantina; bila ada, filter per `claim_kind` tidak bisa di level grant, jadi perlu prosedur tervalidasi seperti watch atau tetap keep dengan residual tertulis. Jangan tebak |
| v2 SELECT/INSERT/UPDATE `paylist_merchant_registry`/`paylist_merchant_alias`, SELECT/INSERT `paylist_merchant_tenant` | matcher v2 ensure/rename merchant (kontrol identitas merchant) | Usulan: REVOKE tulis merchant dari notify; registry diisi writer/operator. Risiko: first-delivery merchant baru bisa park fail-closed — itu perilaku containment yang dapat diterima hanya bila owner menyetujui + positif hold merchant dikenal hijau |
| v2 SELECT/INSERT `paylist_retention_config`(+history), INSERT `qris_allocation_generations`, SELECT tabel utuh `paylist_code_tombstone` | matcher v2 retensi/generasi/tombstone (kontrol kode unik) | Sempitkan SELECT tombstone/generasi ke kolom delta A102 (sudah di delta); usulan REVOKE INSERT retention/generasi dari notify, pindah ke writer/job alokasi. Buktikan alokasi kode unik checkout tidak memakai principal notify |
| SELECT tabel utuh `paylist_manual_releases` WG / `qris_evidence_bindings`+`qris_manual_releases` v2 | digantikan view hash | REVOKE persis seperti delta A102 (WG di principal-delta; v2 `revoke-rawkey-v2.sql` sesudah composed hijau) — sudah terencana, belum terpasang staging |
| Pool web umum (`warganet_stg`/`c2_maint_wg` staging; `v2@%`/`warganet@%`/`admin@%` produksi audit98) | semua jalur web | Di luar delta notify tetapi menentukan: tanpa mencabut tulis pool umum atas tabel ops/marker/log, penyempitan notify tidak menutup bypass. Provisi wajib menyebut cabut tulis pool + SHOW GRANTS persis, keputusan owner terpisah |

Yang **tidak** diusulkan: DELETE/DDL baru, SELECT mentah bukti,
INSERT watch/receipt mentah, grant skema lain, melonggarkan
binlog/privilege global, mengubah grant produksi dari dokumen ini.

### 2.3 Receipt claims: grant aktual + jalur valid/duplikat

- Grant aktual staging WG (§1.1): tabel ada, 0 baris, nol
  grant tabel/kolom; tulis efektif hanya lewat pool lebar
  level-database. Kandidat A102 memberi notify hanya SELECT view
  `*_notify_receipt_claim_status` (hash), **tanpa INSERT receipt
  claims** — disengaja (gabungan.md residual 3).
- Kode: `paylist_claim_receipt_ref`/`qris_claim_receipt_ref`
  INSERT klaim hanya di dalam transaksi apply dan ikatan bukti
  operator (`paylist__bind_claim_provider`), bukan jalur
  hold-only notify. Duplikat sesudah settlement dijawab dari view
  tuple hash (R8 ACK idempoten hijau iso principal 66/0 + v2
  62/0), bukan dari INSERT klaim oleh notify.
- Bukti yang **belum** ada: (a) klaim sah oleh writer lalu
  duplikat notify ACK di bawah principal notify aktual staging;
  (b) negatif INSERT receipt claims langsung oleh notify ditolak;
  (c) perilaku first-delivery auto-apply bila suatu hari
  diaktifkan — klaim akan gagal izin dan park fail-closed.
  Itu konsekuensi containment, bukan cacat, selama release OFF;
  mengaktifkan auto-apply tanpa kontrak klaim tervalidasi
  (prosedur seperti watch) adalah keputusan owner terpisah.
  Jangan tambah INSERT mentah diam-diam.
- Account klaim mengikuti `paylist_evidence_account()`/
  `qris_evidence_account()`: WG `warganet`, v2
  `netter-shopeepay` dari kode aktual (A102). Account existing
  staging WG 0 baris; v2 UNKNOWN segar.

## 3. Custody g57 / Midtrans / ingress / backup

### 3.1 g57 — UNKNOWN, fakta terakhir terbatas

- Terverifikasi terakhir: inventaris owner 18 Des 19:10 WIB —
  listener **v2.3**, antrean bersih, **4 rute aktif**; battery
  optimisation + akses notifikasi belum terbukti; selisih 4 rute
  HP vs 3 rute heartbeat server terjelaskan sebagian (rute ke-4
  myBCA recorder-only ke `catat.php`), pemetaan per rute belum
  dikonfirmasi owner (audit97/98/99). Heartbeat hidup kedua
  billing 19 Des 11:09 WIB (audit97) — heartbeat **bukan** bukti
  custody durabel/routing per-device.
- **Pkg Shopee aktual UNKNOWN**, termasuk apakah
  `id.co.shopee.pay` (fixture v2 G1/G2: pkg itu tidak melahirkan
  receipt/watch karena tidak mengandung `shopeepay`) adalah pkg
  yang benar-benar terpasang, dan account/merchant/provider
  aktual per rute UNKNOWN. Receipt/watch Shopee hanya lahir bila
  pkg mengandung `shopeepay` — tanpa pkg aktual, jalur Shopee
  hold-only belum terbukti di perangkat nyata.
- Tetap hold-only, tanpa live capture. Fakta owner terkecil yang
  dibutuhkan (read-only, tanpa secret/payload): daftar pkg
  terpasang yang relevan (GoPay/ShopeePay/myBCA) persis, per rute
  logis: provider + account/merchant tujuan + target billing,
  status akses notifikasi + battery optimisation, jumlah/status
  antrean saat inventaris. Itu saja; tidak perlu APK baru.

### 3.2 Midtrans — policy owner jelas, custody dashboard UNKNOWN

- Keputusan owner: integrasi production diizinkan, sandbox bukan
  prasyarat, **checkout OFF** staging (terverifikasi segar WG
  §1.1; deV2 audit98), tanpa live charge. Checkout legacy
  produksi hidup dan dipisahkan dari release Paylist.
- UNKNOWN: URL notifikasi terdaftar + horizon retry callback di
  dashboard kedua merchant, siapa memegang keys, routing callback
  aktual. Fakta owner terkecil: bukti read-only dashboard
  (URL notifikasi + pengaturan retry, tanpa nilai keys) untuk
  kedua merchant.

### 3.3 Ingress — UNKNOWN aktual

- Hold-only 503 + provenance terbukti iso saja (audit94/95/97).
  Ingress tunnel efektif per hostname/path (dashboard), NAT/
  port-forward router stbjkt+Garut, penutupan direct-origin,
  drain/in-flight barrier: **UNKNOWN/BLOCKED** (audit98 §1).
  Listen `0.0.0.0` staging segar §1.1 menegaskan tidak ada
  pembatasan bind di host staging; itu bukan bukti paparan publik.
- Fakta owner terkecil: ekspor/screenshot teredaksi ingress
  dashboard tunnel (hostname → service lokal, tanpa token) +
  daftar port-forward/NAT router. Tanpa probe endpoint.

### 3.4 Backup — A100-B pending terpisah, publish STOP

- A102 tidak mengubah izin/bukti backup. A100-B tetap pending:
  patch permission fail-closed PASS iso 42/0 **belum diterapkan**;
  apply permission-only standby hanya dengan izin owner
  independen; ambil arsip remote 18 Des read-only ke restore iso
  privat hanya dengan izin owner; publish **STOP** (writer
  eksklusif tidak terbukti: tiga box scope Drive penuh, backend
  crypt tanpa object-lock/versioning), tanpa upload/purge/
  retensi/cron/provider baru (re-audit 7866145254).
- Keadaan terakhir terverifikasi: probe audit100 19 Des 13:04 WIB
  permission dump/log 644, stage privat belum ada, arsip 07–19 Des
  lestari, parsial 19 Des 10.346 byte tanpa marker, RPO off-host
  terverifikasi tidak ada. Segar 18:43: hanya cron backup 04:30 +
  sync `*/30` terkonfirmasi ada; isi/permission tidak diprobe
  ulang di bagian ini (jangan ulang inventaris backup tanpa bukti/
  keputusan baru, per re-audit).

## 4. Residual persis bagian ini

1. M1 migrasi state-aware + bukti transisi/rollback iso: belum
   ada di dokumen ini (gerbang staging apply tetap BLOCK).
2. Drift staging aktual: MariaDB 11.8.9, collation uca1400,
   `matched_id_pelanggan` bigint, trigger warisan a57–a71, pool
   lebar + EXECUTE, nol REQUIRE SSL, nol principal kandidat.
3. deV2/WG produksi segar UNKNOWN; angka audit98 berlabel
   11:17–11:24 WIB saja.
4. Peta containment §2 adalah usulan; nol REVOKE diterapkan, nol
   negatif principal aktual diuji di staging live.
5. Receipt claim valid/duplikat di bawah principal aktual belum
   teruji; grant INSERT klaim sengaja absen di kandidat.
6. Custody g57 pkg/merchant/account/provider, dashboard
   Midtrans, ingress/NAT, backup standby, operator/SLA, GO owner:
   lihat `gate-matrix.md`. NO-GO/RELEASE HOLD tidak berubah.
