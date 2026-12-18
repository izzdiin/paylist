# Audit89 bagian A — uji gabungan lintas-host P0 (staging iso laptopgrt2)

Status: **PASS staging iso saja. Keseluruhan Paylist tetap NO-GO/HOLD,
RELEASE HOLD.** Hasil ini bukan izin merge/release/deploy/pilot/
membuka jendela. Produksi tidak disentuh; tidak ada DDL/port/merge/
pilot/capture/pembayaran nyata. Shared journal/lock antar-host tidak
ada dan tidak diklaim: modelnya executor-host-only,
`shared_filesystem=true` berarti operator/backup di host eksekutor
berbagi filesystem journal/lock yang sama di host itu.

Hasil akhir run3 (18 Des 2026 11:43:49 WIB):
`AUDIT89-A PASS=90 FAIL=0 (runner=19/0 harness=71/0)`, cleanup
container/network/secret iso sisa 0 terverifikasi.
Run1 72/18 dan run2 88/2 dipertahankan apa adanya sebagai bukti
perbaikan (log tidak dihapus/ditimpa).

## Topologi iso

Network baru `a89x-net` 172.23.0.0/16 (`staging-net` tidak diubah),
semua container mounts `[]`, FS terpisah:

- `a89x-db-wg` 172.23.0.98, hostname `a89-db-wg`, server_id 8901,
  schema `a89_wg_iso`, MariaDB 10.11.14, CA sendiri SAN IP+DNS.
  Schema dari dump schema-only `warganet_staging` laptopgrt2
  (read-only, tanpa data, DEFINER dibuang, dump dihapus cleanup).
- `a89x-db-v2` 172.23.0.99, hostname `a89-db-v2`, server_id 8902,
  schema `a89_v2_iso` dari `dev2-schema.sql` audit88
  (sha256 6337f236…be98a) + DDL tuple qris hanya di DB iso ini.
- `a89x-exec` 172.23.0.100 executor: webroot paylist+bayarQR+
  payment/kode_unik_alloc.php, db_config warganet
  `mysqli_report(MYSQLI_REPORT_OFF)`, config/journal/lock/CA hanya
  di executor di luar webroot, web SAPI uid1000 port 18493.
- `a89x-nonexec` 172.23.0.101 non-executor: hanya bayarQR,
  db_config v2 REPORT_OFF, tanpa config/journal/lock/CA/tree
  paylist (diasertakan sebelum dan sesudah), web port 18494.

User DB per schema: admin harness/DDL; RO `REQUIRE SSL` hanya
SELECT schema sendiri; writer `REQUIRE SSL` hanya
SELECT/INSERT/UPDATE/DELETE schema sendiri; primary aplikasi
db_config. Tidak ada user lintas schema/host untuk RO/writer.

## Config sanitized validator v3

`release-authority-config.example.json` persis bentuk validator v3
(tanpa kunci datar audit88, tanpa `_comment`): `version:3`,
`actors {operator:Izzudin, backup:Ridwan}`,
`cli_actor_uids {Izzudin:[1000], Ridwan:[1001]}` disjoint,
`journal_identity`/`lock_identity`, `trusted_owner_uid:1000`,
`trusted_group_gid:1005`, `executor_billing:warganet`,
dialect warganet=`paylist` account=`warganet`, v2new=`qris`
account=`netter-shopeepay`, TLS wajib + CA per host +
`ssl_verify_host` persis host, password placeholder
`REPLACE_FROM_SECRET_STORE`. Contoh disabled default
(`release_enabled:false`, kedua destination false); parser aktual
BLOCK saat contoh dipasang. Urutan iso: config disabled → genesis
journal operator uid1000 → pin identity → config enabled hanya di
iso, destination keduanya true, fault injection false (diaktifkan
sementara hanya untuk uji unknown, lalu dimatikan).
Generator `audit89-gen-config.py` mengambil secret hanya dari env,
tidak mencetaknya; secret fixture acak per run terhapus cleanup.

## Yang terbukti di run3

- Config v3 valid operator uid1000 dan backup uid1001;
  dialect/account per billing persis.
- Bootstrap aplikasi `MYSQLI_REPORT_OFF`: jalur release memakai
  mode exception lokal lalu memulihkan `report_mode` pemanggil
  persis; query buruk sesudahnya kembali `false`, bukan exception.
- Empat koneksi RO/writer TLS scoped kedua DB (cipher, CURRENT_USER,
  hostname, server_id terpin; RO menolak INSERT, writer menolak
  DDL); plain tanpa TLS dan kredensial lintas host DB ditolak.
- Heartbeat notify non-executor; karantina kandidat v2, duplicate
  pending, notifikasi pencairan dana nol kredit.
- Destination v2 disabled → `BLOCK_DESTINATION_DISABLED`; sesudah
  enabled iso, settlement tujuan v2 dari executor tepat sekali.
- Settlement ekonomi penuh tepat sekali: direct v2, handoff
  v2→warganet, handoff warganet→v2, lokal warganet. Fixture awal
  poin 7 masa 5 UNPAID → PAID, pemasukan tepat 1, ledger persis
  base tagihan, masa 35; poin v2 9 (stub +2), poin warganet 17
  (`poin_status` UNPAID=10 diseed sintetis, schema-only kosong).
- Retry tuple sama idempoten ok nol kredit kedua; conflict
  evidence berbeda ditolak; duplicate notify sesudah applied
  matched idempoten.
- Web manual-release executor dan non-executor `BLOCK_CLI_ONLY`
  nol kredit; direct `qris_apply_payment` atas baris karantina
  ditolak nol kredit.
- Pending duplicate origin sebelum settlement, sesudah settlement
  sebelum closure, dan sesudah closure; closure kedua arah tanpa
  replay, `applied_at` origin tetap null, retry closure idempoten.
- Unknown commit `ack_lost:2`: ack hilang sesudah commit apply,
  rekonsiliasi tepat sekali, retry idempoten.
  `kill_before_commit:1`: belum settled, ekonomi nol, retry tuple
  identik lunas tepat sekali.
- Legacy pause non-executor: notify v2 durabel ambiguous,
  `legacy_pause=true`, nol kredit.
- DB outage: DB v2 dimatikan → RO v2 BLOCK, RO warganet tetap ok,
  release tujuan v2 BLOCK sebelum settlement, journal tidak
  bergerak; DB hidup lagi → ekonomi masih nol, retry tuple sama
  lunas tepat sekali, retry kedua idempoten.
- DDL exact schema/index/engine/charset kedua dialect
  (`audit89-ddl-verify.php`: urutan/tipe/nullable/default/extra/
  charset kolom, engine InnoDB, nama+uniqueness+urutan indeks).
  Negatif: `IF NOT EXISTS` atas tabel salah bentuk (MyISAM,
  amount VARCHAR, indeks hilang) terdeteksi verifier exit 1.
  Catatan jujur: collation qris `utf8mb4_general_ci` (DDL hanya
  `DEFAULT CHARSET=utf8mb4`), paylist `utf8mb4_uca1400_ai_ci`;
  verifier mensyaratkan keluarga utf8mb4, tidak memaksa collation
  qris sama dengan paylist.
- 16 mutasi config negatif semua BLOCK + pulih persis digest
  (version, release_enabled, shared_filesystem, production+fault,
  journal/lock inode, genesis, trusted gid, backup=operator, CLI
  uid overlap, dialect invalid, account kosong, require_tls false
  remote, ssl_verify_host salah, destination hilang, dll).
- 6 mutasi koneksi negatif semua BLOCK + pulih persis (server_id
  pin, hostname pin, RO memakai user writer, writer memakai user
  RO, password writer salah, CA ditukar antar-host).
- Journal/lock hilang BLOCK dan tidak dibuat ulang; config mode
  0666 BLOCK; provisi pulih persis.
- Absent-file rollback (`audit89-rollback-absent.php`): install
  tree bayarQR ke scratch dengan sentinel `alert_status.php` dan
  `qris_match.php` lama; absent_before ≥20, existed_before=1,
  rollback menghapus absent (hash persis install), memulihkan
  existed persis, `alert_status.php` utuh, total pemasukan kedua
  DB tidak berubah. `alert_status` absent di bayarQR dan grep
  dependensi kosong: tidak ada dependensi terpengaruh; D35 tetap
  OFF, pekerjaan alert tidak diperluas.
- Route inventory bayarQR dialect qris, `actual_route_proven=false`
  jujur; seed log 918/919/920 lestari kedua DB; journal chain utuh
  records >10.

## Temuan dan perbaikan selama uji

1. **Graft tuple qris audit88 belum lengkap (P0)**: 
   `qris_release_tuple_settle()` terdefinisi tapi tidak pernah
   dipanggil, ikatan pelepasan manual tidak pernah dikonsumsi,
   `apply_note` tuple tertimpa catatan generik. Akibatnya operasi
   tuple v2 tetap `bound` sesudah kredit: applied_check/retry
   idempoten gagal dan closure origin warganet→tujuan v2 mustahil
   terbukti (run1/run2 FAIL 9d). Bentuk idtrx juga tidak konsisten
   (validator tuple PRO- vs dest_applied_ok ledger INV-).
   Perbaikan di `build-audit89.py`, hanya jalur operator
   (evidence key terisi), jalur otomatis notify tidak berubah:
   konsumsi ikatan + validasi tuple fase `applying` di transaksi
   settlement, catatan tuple dipertahankan persis, tuple settled
   atomik dengan idtrx ledger INV-, validator tuple diselaraskan
   ke INV-. Run3 membuktikan closure dua arah + retry ok.
2. **mysqli exception lokal**: helper strict-enter/restore di kedua
   `release_authority.php`; jalur billing_conn/commit/run/
   check_only/handoff_close memakai `MYSQLI_REPORT_ERROR|STRICT`
   hanya selama operasi, mode pemanggil dipulihkan persis.
   Bootstrap REPORT_OFF tidak mematahkan fallback
   `transaction_read_only`→`tx_read_only` MariaDB lama.
3. Perbaikan harness/runner run1→run3 (bukan kode produksi):
   probe koneksi (variabel conn tertimpa, semantik blocked di
   REPORT_OFF), seed `poin_status`, normalisasi default DDL
   MariaDB, urutan destination contoh config, kriteria mutasi
   genesis/CA, rollback PHP (python3 absen di container app),
   pembuatan file sesi web.

Tree final juga memuat perubahan bagian B (journal backup/restore/
reconcile, CLI-only release) di `release_authority.php`/
`containment_release.php`/`*_rematch.php`; harness A menguji tree
gabungan final termasuk perubahan B. `audit89.patch` adalah diff
bayarQR vs audit88 final + paylist vs audit87 integrated final,
jadi mencakup perubahan A+B pada file bersama.

## Hash

- `final/bayarQR/release_authority.php` =
  `final/paylist/release_authority.php`:
  `2b76bac6592792e3e48376b2dc2659e285d5f2d1de7d38796c34c2bdd60ff8e0`
- `final/bayarQR/qris_apply.php`:
  `07fcb6d45ed4b49957c24b4d46bc49da0ad9c613bb012d3a205d08e1dcc92285`
- `final/bayarQR/qris_match.php`:
  `333568e6adea42e0078490224e91dd82c049d2e5aebc84e5c20a0a8eaa3663e1`
- `audit89-harness.php`:
  `6d9f9e46145363a7cfbb5466564b278c08561d9c348a206ca555653315d2bf65`
- `audit89-run.sh`:
  `c9dbd4f95cd1d05bb3e786ed6fb93a087b63ebc9746b45c71673ed2f9db00ea8`
- `release-authority-config.example.json`:
  `b9dd1ffed522993484ed47014be672b5573f4448e60e94ca4904e36de730d1fc`
- `audit89-run3.log`:
  `631f6cbc628f8a2f13ac36996cd8f1b9215264376fa5b2852ed8ee8f053d19c1`
- `audit89.patch`:
  `05e04487f0da82dc344e70b8adc6c4203bb82cd24895e7ce76a8bad897466b26`
- `audit89-manifest-final.txt` (sha256sum -c lulus lokal):
  `c130b08ce930afdf69800d32d43371edf6fbfc217312f96c2a4e1b25c122d60a`

## Residual / BLOCKED / NOT RUN

- Provisi produksi belum ada; jalur jaringan/TLS produksi
  executor→DB v2 belum terbukti; account pin tree aktual produksi
  belum terbukti dari iso; DDL qris belum terprovisi deV2/produksi.
- Rute/device aktual tetap UNKNOWN di luar bagian A; restore
  backup produksi tetap NOT RUN di luar bagian A; GO owner belum
  ada.
- Collation qris vs paylist berbeda keluarga utf8mb4 sama (lihat
  catatan DDL); keputusan menyelaraskan collation DDL qris belum
  diambil.
- Status keseluruhan tetap **NO-GO/HOLD, RELEASE HOLD**.
