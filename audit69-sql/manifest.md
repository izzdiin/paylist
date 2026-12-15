# Audit69 — Manifest DDL persis audit68 untuk review independen SQL

Tanggal paket: 16 Desember 2026 WIB. Tujuan paket ini hanya menutup
blocker review audit68 #7747022662 / keputusan owner #7747066385:
menerbitkan dua berkas DDL konsolidasi **persis** yang hash-nya sudah
dilaporkan audit68, bebas secret dan tanpa baris data pelanggan, agar
auditor independen bisa mereview SQL-nya sendiri, bukan ringkasannya.

Paket ini **bukan** izin eksekusi, bukan bukti review lulus, dan tidak
mengubah status HOLD preflight. Migrasi/port produksi tetap menunggu
review SQL ini, regresi final atas artefak terintegrasi persis,
preflight read-only live, backup + restore drill hari-H, jendela
maintenance terkonfirmasi (usulan 60 menit Warganet / 90 menit v2New,
Warganet dulu), serta untuk v2New mapping merchant/router terverifikasi
dan mekanisme kesegaran deny-list. Persetujuan kondisional lama
#7738333740 / #7728732773 tetap berlaku apa adanya; tidak ada blanket
approval baru di paket ini. Checkout Midtrans tetap OFF, containment
hardcode ON, `min_writer_version=1`, B14/CAPTURE false, Tripay
deferred, D19 owner, D35 tetap.

## 1) Berkas dalam paket

| Berkas | Target | Byte | Baris | SHA256 |
|---|---|---:|---:|---|
| `audit68-ddl-warganet.sql` | DB warganet produksi, MariaDB 10.11.14 | 57.289 | 1.104 | `dd3fa64d60f2fd170977be33ba4f438772a6b6e42795b668aea016312a99f8e0` |
| `audit68-ddl-v2new.sql` | DB v2 (v2New) produksi, MariaDB 10.5.28 | 53.063 | 878 | `1569ab4c85b7e2335e8b8f1b266f864d5fd0217b01f796628bb2d39e7eecfe17` |
| `manifest.md` | berkas ini | — | — | dihitung sesudah final, dilaporkan di luar berkas |

Salinan di paket ini byte-identik (`cmp`) dengan sumber lokal
`audit68-work/` audit68. Perubahan satu byte pun sesudah review =
hash baru dan review/rehearsal bagian terdampak wajib diulang.

## 2) Scan secret / data pelanggan (16 Des 2026, atas kedua SQL)

Metode: pencarian pola atas teks penuh kedua berkas + inventarisasi
semua pernyataan `INSERT` dan literalnya.

| Pemeriksaan | Warganet | v2New |
|---|---|---|
| Assignment password/secret/token/api-key/private-key/credential | 0 | 0 |
| Blok private key, `IDENTIFIED BY`, `DEFINER=` eksplisit | 0 | 0 |
| Email, nomor HP Indonesia (08/628), IPv4, URL | 0 | 0 |
| Hex panjang ≥40 | 0 | 2 — keduanya digest sha256 string kosong `e3b0c442…b855` pada seed deny kosong, bukan secret |
| Kata `token`/`secret` | hanya nama kolom `claim_token` (2×) dan komentar "tanpa secret" | hanya nama kolom `claim_token` (2×) |
| Baris data pelanggan | tidak ada | tidak ada |

Semua `INSERT` yang ada adalah seed minimum §4 di bawah (Warganet
4× `INSERT IGNORE` + 4× assert ke tabel temporer; v2New 6×
`INSERT IGNORE`). Tidak ada `CREATE USER`/`GRANT`/`CREATE DATABASE`,
tidak ada `USE` — DB tujuan dipilih eksplisit oleh operator.

## 3) Dependensi dan prasyarat runtime

Kedua berkas adalah DDL aditif satu berkas, dijalankan dengan klien
`mariadb`/`mysql` (memakai `DELIMITER`, jadi bukan prepared statement
driver), **tanpa `--force`** agar error pertama menghentikan eksekusi,
di dalam jendela maintenance + fence sepi (tanpa transaksi terbuka /
penulis in-flight), sesudah backup + restore drill hari-H PASS.
Keduanya menyetel `SET NAMES utf8mb4` dan `sql_mode` ketat di sesi.
Tidak ada foreign key antar-tabel baru (0 `REFERENCES`); semua tabel
baru InnoDB. Definer trigger tidak ditulis eksplisit: definer =
user yang mengeksekusi berkas. Pilihan definer least-privilege yang
stabil dan didukung target adalah keputusan review/eksekusi, bukan
default root. Trigger fence membaca variabel sesi
`@paylist_writer_version` dan baris `paylist_writer_fence` id=1;
dengan seed `min_writer_version=1` fence inert untuk penulis lama.

Urutan internal kedua berkas sama: (1) `CREATE TABLE IF NOT EXISTS`
tabel kandidat, (2) `ALTER TABLE` aditif tabel lama, (3) seed minimum,
(4) `DROP TRIGGER IF EXISTS` + `CREATE TRIGGER` 73 trigger. Urutan
ini penting untuk review: seed (dan di Warganet assert-nya) berjalan
sebelum trigger dibuat ulang; pembuatan ulang trigger hanya aman di
bawah quiescence terbukti.

### 3.1 Warganet — `audit68-ddl-warganet.sql`

- Sumber: skema staging warganet 15 Des 2026, cakupan rencana
  audit67 §2–§4. Collation disalin persis staging; target 10.11.14
  mendukung `utf8mb4_uca1400_ai_ci` (29 kemunculan), ditambah
  `ascii_bin` (15), `utf8mb4_bin` (6), `utf8mb4_general_ci` (2).
- 31 tabel baru: `paylist_writer_fence`, `paylist_alert_config`,
  `paylist_retention_config`, `paylist_retention_config_history`,
  `paylist_event_claims`, `paylist_spent_claims`,
  `paylist_spent_amount_locks`, `paylist_receipt_claims`,
  `paylist_allocation_generations`, `paylist_code_tombstone`,
  `paylist_legacy_tombstone_total`, `paylist_manual_operations`,
  `paylist_manual_releases`, `paylist_legacy_ambiguity`,
  `paylist_legacy_quarantine_claims`, `paylist_callback_allocations`,
  `paylist_callback_retry_queue`, `paylist_effect_outbox`,
  `paylist_effect_failed_log`, `paylist_effect_worker_heartbeat`,
  `paylist_alert_outbox`, `paylist_mikrotik_provisioning`,
  `paylist_mikrotik_requeue_audit`, `paylist_merchant_registry`,
  `paylist_merchant_alias`, `paylist_merchant_tenant`,
  `paylist_evidence_bindings`, `paylist_evidence_watch`,
  `paylist_legacy_deny_meta`, `paylist_legacy_deny_sync_log`,
  `paylist_legacy_deny_total`. Plus 1 tabel temporer assert
  `a68_seed_assert` yang di-drop di berkas yang sama.
- 5 `ALTER TABLE`, semuanya `ALGORITHM=INPLACE, LOCK=NONE`:
  `payment` (9 kolom snapshot retensi nullable + indeks
  `idx_a40_payment_idtrx`), `paylist_log` (5 kolom rematch/receipt +
  indeks `idx_receipt_ref`, `idx_a37_amount_status_applied`),
  `pemasukan` (indeks `idx_a40_ledger_manual`,
  `idx_a40_pemasukan_idtrx`). Kolom baru nullable/default, indeks
  non-unik, tanpa backfill.
- 73 trigger unik (73 `DROP IF EXISTS` + 73 `CREATE`, delimiter
  `$$`), badan persis staging. Target trigger mencakup tabel
  kandidat dan tabel lama yang **wajib sudah ada** sebelum eksekusi:
  `payment`, `paylist_log`, `pemasukan`, `pemasukan_hotspot`,
  `deposit`, `saldo_history`, `saldo_mitra`, `pelanggan`.
- Seed §4.1 + assert in-file sebelum trigger: seed lama yang nilainya
  berbeda membuat CHECK assert gagal dan klien berhenti.

### 3.2 v2New — `audit68-ddl-v2new.sql`

- Sumber: skema staging deV2 15 Des 2026, cakupan rencana audit67
  §2–§4. Produksi 10.5.28 tidak punya `utf8mb4_uca1400_ai_ci`, jadi
  DDL memetakannya ke `utf8mb4_general_ci` (27 tabel), dengan targeted
  exact `utf8mb4_bin` pada `authoritative_txn_id` dan
  `qris_effect_outbox.target` (total `utf8mb4_bin` 8, `ascii_bin` 15).
  Bukti collation audit68: matriks ASCII 9.025 pasangan 0 mismatch,
  korpus kunci aktual distinct identik; kesetaraan blanket non-ASCII
  eksotik FAIL dan dimitigasi di luar alfabet kunci kontrak —
  reviewer diminta menilai semantik byte/case/trailing-space identitas
  bebas dan penegakan alfabet yang diasumsikan.
- 27 tabel baru: `paylist_writer_fence`, `qris_alert_config`,
  `paylist_retention_config`, `paylist_retention_config_history`,
  `qris_event_claims`, `qris_spent_claims`, `qris_receipt_claims`,
  `qris_allocation_generations`, `paylist_code_tombstone`,
  `paylist_legacy_tombstone_total`, `qris_manual_operations`,
  `qris_legacy_quarantine_claims`, `qris_callback_allocations`,
  `qris_callback_retry_queue`, `qris_effect_outbox`,
  `qris_effect_failed_log`, `qris_effect_worker_heartbeat`,
  `qris_alert_outbox`, `qris_mikrotik_provisioning`,
  `paylist_merchant_registry`, `paylist_merchant_alias`,
  `paylist_merchant_tenant`, `qris_evidence_bindings`,
  `qris_evidence_watch`, `paylist_legacy_deny_meta`,
  `paylist_legacy_deny_sync_log`, `paylist_legacy_deny_total`.
- 18 `ALTER TABLE` satu-pernyataan `ADD COLUMN/INDEX IF NOT EXISTS`
  (tanpa klausa `ALGORITHM`/`LOCK` eksplisit — beda dari Warganet,
  mohon dinilai reviewer): `proforma` 9 kolom snapshot retensi
  nullable berurutan sesudah `kode_unik` + indeks
  `idx_a40_proforma_idtrx`; `qris_notif_log` 5 kolom
  rematch/receipt + indeks `idx_receipt_ref`; `pemasukan` indeks
  `idx_a40_ledger_manual`, `idx_a40_pemasukan_idtrx`.
- 73 trigger unik (73 `DROP IF EXISTS` + 73 `CREATE`, delimiter
  `;;`), badan persis deV2. Tabel lama yang wajib sudah ada:
  `proforma`, `qris_notif_log`, `pemasukan`, `payment`, `deposit`,
  `saldo_history`, `saldo_mitra`, `pelanggan`.
- Seed §4.2 **tanpa assert in-file** (beda dari Warganet): komentar
  berkas mewajibkan verifikasi assert sesudahnya; berkas verifikasi
  read-only lokal audit68 (`audit68-verify.sql`, SHA256
  `27cc9576ebf927a0f125b6b4d3df4840bcffeec2b371196cba6c1990d1077386`)
  tidak termasuk paket ini karena cakupan paket adalah dua DDL +
  manifest. Reviewer diminta menilai apakah ketiadaan assert in-file
  ini diterima dengan langkah verifikasi wajib, atau menahan eksekusi.

## 4) Seed minimum persis (satu-satunya data yang ditulis DDL)

### 4.1 Warganet

- `paylist_writer_fence`: id=1, `min_writer_version=1`,
  `fence_epoch=0`.
- `paylist_alert_config`: id=1, `wa_number=''`, `enabled=0`
  (fail-closed; nomor owner diisi sebelum enabled=1).
- `paylist_retention_config`: `__default__`, 30 hari,
  `config_version=1`; `paylist_retention_config_history`: 1 baris v1.
- Assert in-file atas keempatnya sebelum trigger. Tabel kandidat lain
  lahir kosong, termasuk merchant/evidence/deny/klaim/outbox.

### 4.2 v2New

- `paylist_writer_fence`: id=1, `min_writer_version=1`,
  `fence_epoch=1` (beda epoch dari Warganet, apa adanya).
- `qris_alert_config`: id=1, `wa_number=''`, `enabled=0`.
- Retensi `__default__` 30 hari v1 + 1 baris history, sama seperti
  Warganet.
- `paylist_legacy_deny_meta` + `paylist_legacy_deny_sync_log`:
  generasi 1, `total_count=0`, digest sha256 string kosong,
  `source_epoch=1`, `synced_at=NOW()`. Himpunan kosong terdefinisi,
  tetapi kesegarannya kedaluwarsa 24 jam; mekanisme sync deny
  produksi wajib ada sebelum port kode, bukan sebelum DDL saja.
- Tabel kandidat lain lahir kosong, termasuk merchant
  registry/alias/tenant — mapping merchant/router produksi belum ada
  di DDL ini dan tidak boleh diimpor dari fixture.

## 5) Diff script/config fence relevan (audit68, staging)

Bagian ini merangkum diff final audit68 atas script host/supervisor
dan config yang relevan dengan fence, dari catatan audit68
(`audit68-drift-fence.md` + artefak lokal pekerja C). Hash adalah
hash staging terpasang 15 Des 2026; paket audit69 ini tidak
memverifikasi ulang host live dan tidak memutasi staging/produksi.

### 5.1 Supervisor: klasifikasi deadline rc124

Satu hunk identik di kedua billing — warganet
`paylist/worker_supervisor.php`
(`4fba8b56685aef19cf69a5dfdc95906b2467ee0d853b238c7bab8de9e858b6e5`
→ `5ee2d37b494c7806c0fb050b236cafb9b7f0adb0389737629b9a85ca2e3f55d2`)
dan deV2 `bayarQR/run_bounded.php`
(`d2d49cbe69a26925641d1645f3a7b3c3bd0caa61698d5081ea572b2bbd67334b`
→ `2fee65ac549da7fc1e66824ca427c2c44e2d6ae7af939d42e042d8d4d86433c4`):

```diff
-} elseif ($timedOut) {
+} elseif ($timedOut || ($exitCode === 124 && (microtime(true) - $start) >= $deadline)) {
+    // Audit68: balapan klasifikasi deadline. … Exit 124 sesudah
+    // deadline = deadline, bukan leader-exit normal. Keamanan tidak
+    // berubah: terminate + quiescence tetap wajib, exit abnormal
+    // tetap tanpa ack/fence kotor.
+    $timedOut = true;
     [$quiet, $survivors] = $terminate("deadline {$deadline}dtk tercapai");
```

Rerun suite fence sesudah patch: deV2 44 PASS / 0 FAIL, warganet
44 PASS / 0 FAIL, termasuk nested deadline rc124.

### 5.2 Run-lib host staging `paylist-run-lib.sh` (kedua host staging)

Hash berurutan, identik di kedua host staging:
awal `30479a4f4f4ce02689dc0fee2506a22d7cacd4f36d9efaa4fc5b8e8c1abc6e79`
→ sesudah patch start_by
`e190270e16ca5a26fa538df588292a9f54fe138cbe40be6e533a583667670696`
→ final sesudah patch WA/env
`0978dc2a0e7e3f07afbc7a64d20bec68171f11f74eaba94d7e93ed90e9a7cacd`.
`bash -n` OK sesudah tiap patch; backup `.bak-audit68` di luar webroot
di host staging masing-masing.

1. Jendela `start_by` default 20 → 90 detik
   (`PRL_START_BY_OVERRIDE` tetap bisa menimpa): job create+start di
   host terbebani terukur 21–39 detik sehingga 20 detik menolak anak
   sehat dan mengotori fence beruntun. Batas tetap ada; token,
   generasi, dan ID container tetap immutable.
2. Allowlist URL gateway WA: dari hanya stub terisolasi persis menjadi
   stub persis (termasuk suffix `/image`, `/message`) **atau** gateway
   live persis `https://wa.netter.my.id/send` (termasuk suffix yang
   sama); URL lain tetap ditolak sebelum fence. Probe identitas
   listener hanya untuk stub; gateway live persis tidak diprobe ke
   loopback.
3. Penerusan env ke job-container diperluas: pola grep env yang
   diteruskan kini juga mencakup `PAYLIST_CONTAINMENT_B` dan
   `PAYLIST_MIDTRANS_CHECKOUT_ENABLED` (selain env Midtrans/callback
   yang sudah diteruskan sebelumnya; nilai env tidak dicatat di sini).

### 5.3 Config gate terkait

- Containment B: env `PAYLIST_CONTAINMENT_B` terbukti fail-open
  (hilang/invalid = gate OFF di web+CLI), lalu di-hardcode ON di
  matcher kedua staging — warganet `paylist/paylist_match.php`
  `f3fad6404ac39b41ce48fadae7b8096ea9f3f6c53effb7b19a3a18e2af604c38`,
  deV2 `bayarQR/qris_match.php`
  `60e246d23aebcfc02751addf5e4da74d08f400a348ebd6d3fed5d2142778e38e`;
  cabang gate menjadi `if (true)`, env tidak lagi menentukan.
  Harness containment 11 PASS / 0 FAIL kedua billing untuk semua
  varian env. Produksi masih bentuk containment audit62 sampai port.
- Checkout Midtrans tetap OFF: env staging
  `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` terverifikasi awal–akhir
  audit68; gate checkout menolak bila env bukan `1`.
- Resolver gateway WA drift deV2: env hilang/invalid = null tanpa
  curl (fail-closed); email default live. Jalur notifikasi produksi
  yang sah wajib terbukti mempertahankan endpoint terkonfigurasi
  tanpa stub/sink staging sebelum port.
- Freeze artefak final terintegrasi staging audit68: warganet
  25 berkas
  `8e9e0b7d28fb287466096ff59d6432a08958a5949d4b034695e36f4da281cba4`,
  deV2 29 berkas
  `991f732421cf9d22c5ec2e1edf2a7890db7549ef0e62f2e0895c9c9e47181268`.
  Regresi kanonis penuh 639/503 atas freeze ini NOT RUN di audit68.

## 6) Titik yang diminta dinilai reviewer

Sesuai #7747022662, tanpa menghidupkan backlog pasca-MVP:

1. Idempotensi sesudah DDL parsial: `IF NOT EXISTS` tidak membuktikan
   definisi yang sudah ada sama; apa yang terjadi bila tabel/kolom/
   indeks/trigger pra-ada dengan definisi berbeda.
2. Assert seed sebelum `DROP TRIGGER` (Warganet in-file; v2New tidak
   ada in-file, lihat §3.2), dan seed berbeda tidak ditimpa diam-diam.
3. Batas tunggu metadata lock: kedua berkas tidak menyetel
   `lock_wait_timeout`; ALTER Warganet `LOCK=NONE`, ALTER v2New tanpa
   klausa lock eksplisit. Perilaku abort saat error, tanpa `--force`.
4. Definer trigger: privilege, stabilitas, dan badan persis 73
   trigger per berkas; pembuatan ulang (`DROP`+`CREATE`) hanya di
   bawah quiescence terbukti, atau create-if-absent/verifikasi yang
   sudah ada lebih dipilih.
5. Collation v2New §3.2 dan targeted `utf8mb4_bin`; collation
   Warganet tanpa pemetaan.
6. Tidak ada impor data baru selain seed §4; tabel lahir kosong
   fail-closed, termasuk konsekuensi merchant kosong dan deny kosong
   24 jam untuk port v2New.
7. Fence script/config §5: patch rc124, `start_by` 90 detik,
   allowlist WA, penerusan env, containment hardcode, checkout OFF.

## 7) Batas paket

- Rehearsal audit68: Warganet klon skema produksi persis + data
  sintetis berskala (klon tersanitasi NOT RUN, diterima owner
  #7747066385 dengan mitigasi preflight read-only live + backup/
  restore hari-H); v2New klon tersanitasi PASS. Paket ini tidak
  mengulang rehearsal dan tidak mengklaim kompatibilitas data
  produksi terbukti.
- Tidak ada eksekusi produksi, merge, pilot, capture, replay antrean
  lama, kirim live, atau charge dari paket ini.
- Residual UI `showTab`/`toggleNightMode` diterima owner sebagai
  residual pasca-MVP selama fungsi pembayaran/manual/rematch terbukti
  jalan; hasil uji jujur WG 6/2 dan deV2 7/1 tidak diubah.
