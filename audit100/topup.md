# Audit100-A — Topup target STRING persis (composed A95, iso staging)

Tanggal: 19 Des 2026, 13:04–13:25 WIB. Bahasa: Indonesia.
Status keseluruhan tetap **NO-GO / RELEASE HOLD, release OFF**.
Bukti staging/iso saja; bukan GO, bukan izin merge/deploy/
pilot/provisi/DDL produksi/capture/replay/charge/kirim live.
Produksi tidak dimutasi, tidak di-query; staging hanya dibaca
skema + agregat pola (tanpa nomor). Tidak publish/post PR.

Dasar: re-audit audit99 `review-7862007817.txt` bagian A,
audit99 `topup.md`+harness, audit95 `gabungan.md` final.

## Kandidat composed yang direproduksi dulu (baseline)

Topologi persis gabungan A95 di laptopgrt2: 2 DB MariaDB
10.11.14 TLS iso (WG skema `warganet_staging` schema-only,
v2 skema deV2 + DDL tuple), executor + non-executor, sink
checkpoint, principal notify audit94 literal, trigger marker
audit95-C, authority terprovisi bootstrap→established di iso.
Tree = audit89 final + overlay A95, hash terpin runner:

- `paylist_apply.php` `23e5c561…076`, `release_authority.php`
  kedua tree identik `c88fd4d1…2148`, `paylist_match.php`
  `ab236d37…1915`, `first_delivery_guard.php` `0934521c…`,
  `notify.php` `bf686ae9…`, trigger `53033a6c…e0c5`,
  principal `d03def75…f977`, sink `e27e9963…a3f20a`.
- Runner `audit100-run.sh` `a25f4a78…`, harness
  `audit100-harness.php` `74603019…` (sama baseline/patched).
- Notify HTTP asli (principal notify, web uid1002), release
  CLI authority asli (operator uid1000), seed sintetis saja.
  Cleanup container/network/secret sisa 0 tiap run.

### Baseline A95: runner 19/0, harness 13 PASS / 11 FAIL

Log `baseline-run3.log` `834bb4f5…` (rc=1). Reproduksi
targeted terkonfirmasi di composed, bukan hanya tree audit87:

- **S0 FAIL**: `paylist_log.matched_id_pelanggan` `bigint(20)`
  vs `payment.id_pelanggan` `varchar(20) utf8mb4_general_ci`.
- **B1/B2 FAIL** (matcher langsung koneksi admin iso, label
  jujur bukan principal): kandidat topup tunggal
  `089900000007` → ambiguous candidates=1 tetapi
  `durable=false`, tersimpan `89900000007` (nol depan hilang);
  duplikat persis juga `durable=false`.
- **D2/D3, R4–R8 FAIL**: release topup `08…` ditolak
  "baris log tidak persis tuple" — reservasi menulis target
  terpotong bigint, validasi tuple string persis gagal.
  Nol kredit di semua jalur (uang aman, settlement mustahil).
- **M1 FAIL**: mutasi marker `matched_id_pelanggan`
  spasi-ekor/nol-depan lolos trigger (perbandingan numerik).
- Notify HTTP baseline justru **200 ACK route-hold durabel**
  (bukan 500): principal notify WG tidak punya SELECT
  `paylist_legacy_tombstone_total`/`paylist_code_tombstone`/
  `paylist_allocation_generations`/`paylist_retention_config`
  sehingga `paylist_find_candidates` fail-closed 0 kandidat
  untuk semua event WG (termasuk pelanggan G1, sama seperti
  W1 gabungan A95 candidates=0). Inferensi audit99 "notify
  500" tidak terjadi di composed; yang patah adalah ikatan
  karantina terikat + release. Gap grant principal ini
  **tidak** diperbaiki di jalur ini (di luar scope STRING,
  pelebaran grant butuh keputusan auditor/owner) — residual.

## Skema/agregat staging read-only (tanpa nomor)

`warganet_staging`: `payment.id_pelanggan varchar(20)
utf8mb4_general_ci` NULL; `mitra.no_hp varchar(15)` sama
collation, indeks `no_hp` **UNIQUE**; `paylist_log.
matched_id_pelanggan bigint(20)` NULL tanpa indeks;
`paylist_manual_operations.id_pelanggan int(11)`.
Agregat: mitra 3, semua pola `08…`, panjang 12, grup duplikat
no_hp 0; topup 144, semua `08…`, UNPAID berkode 2 (tidak
disentuh); log terikat non-null 60, **9 mismatch** terhadap
`payment.id_pelanggan` otoritatif (sudah terpotong/ambigu —
jangan backfill tebakan, karantina/rekonsiliasi eksplisit;
migrasi produksi keputusan owner terpisah).

## Patch minimal (iso saja, `topup.patch` `50f70a4f…`)

1. **DDL WG saja** `topup-ddl.sql` `56eb32a6…`:
   `matched_id_pelanggan VARCHAR(20) NULL COLLATE
   utf8mb4_general_ci` — persis `payment.id_pelanggan`.
   Tanpa perubahan skema v2, tanpa backfill.
2. **Trigger** `marker_guard_trigger-patched.sql`
   `43565a1b…`: `BINARY NEW.matched_id_pelanggan <=>
   BINARY OLD.matched_id_pelanggan` (byte-exact NULL-safe).
3. **CAS byte-exact** `BINARY matched_id_pelanggan <=>
   BINARY ?` / `= BINARY ?` di guard karantina, matcher
   (6 titik), apply (2), containment_b, authority shared
   (1, kedua tree identik `959f4705…`). Bind tetap string.
4. **Recipient unik persis** cabang topup apply: SELECT
   `BINARY no_hp = BINARY ? FOR UPDATE` wajib tepat 1 baris
   (duplikat/ambigu ditolak nol kredit, tidak inferensi dari
   indeks unik); UPDATE saldo per `id_mitra` + BINARY no_hp,
   `affected_rows` wajib 1. Baseline UPDATE per no_hp akan
   mengkredit semua baris duplikat.
5. Duplikat response `id_pelanggan` string persis (bukan
   `(int)`).
6. **Proyeksi ops tidak diubah**: `paylist_manual_operations.
   id_pelanggan int` = 0 untuk target >INT32/`08…`, terbukti
   non-otoritatif dan konsisten — tuple string + hash,
   journal `destination_target` string, log dan payment
   persis yang divalidasi (R5 + journal-reconcile J1 PASS).
   Tidak ada konversi/kolaps identitas target global.

Hash patched: apply `d0580544…`, match `783afebb…`, guard
`813033a9…`, containment_b WG `0518d57b…`, authority
`959f4705…` (manifest `hashes-patched.txt`; baseline
`hashes-baseline.txt`, diverifikasi runner tiap run).

## Hasil patched: runner 19/0, harness 23 PASS / 1 FAIL

Log `patched-run2.log` `76fadc45…` (rc=1 karena 1 FAIL R8).

PASS: S0 varchar persis; T0 401; T1/T2 notify+duplikat
**200 ACK durabel** nol kredit; T3 payload beda 500 park;
C1 tabrakan topup/pelanggan tak terikat nol kredit; G1
pelanggan legacy kontrol; D1 `089900000003` vs
`89900000003` (numerik sama) distinct; **D2 release tepat
sekali** PAID, saldo D1 1000→61000, D2 tetap 2000, tepat 1
`pemasukan_hotspot` + 1 `saldo_history`; D3 retry idempoten;
**B1/B2** karantina terikat STRING persis `089900000007`
durable + duplikat durable (matcher langsung admin iso);
R1 target tanpa nol depan ditolak, R2 payment lain ditolak,
R3 aktor salah ditolak — semua nol efek; **R4 UNKNOWN**
ack hilang sesudah commit ekonomi: `applied=null`,
ekonomi tepat sekali (PAID, saldo 7000→57000, ledger 1+1);
R5 tuple target `089900000001` persis + ops proyeksi 0;
R6 retry UNKNOWN tuple identik nol efek kedua; R7 evidence
beda ditolak nol efek; **U1 recipient duplikat** (indeks
unik dilepas khusus fixture iso) release ditolak, kedua
saldo utuh, UNPAID, nol ledger; **M1 trigger** no-op +
ODKU `id=id` lolos, mutasi spasi-ekor/nol-depan matched
ditolak byte-exact; J1 journal-reconcile PASS; J2 invarian
918/919/920 + outbox attempts 0 nol dispatch. Outbox topup
log utama = 0 baris (cabang topup tidak enqueue outbox;
ledger saldo_history/pemasukan_hotspot tepat satu).

**FAIL R8 (residual composed, bukan regresi patch)**:
duplikat notify sesudah settlement operator → HTTP 500
park, tepat 1 baris, nol kredit kedua. Sebab:
`paylist_duplicate_decision` memvalidasi tuple applied
lewat `paylist_manual_operations` + `paylist_evidence_
bindings`, principal notify WG sengaja tanpa akses kedua
tabel itu (audit94) → keputusan unknown → 500. Berlaku juga
settlement pelanggan operator, bukan khusus topup.
Perbaikan butuh keputusan auditor/owner: grant SELECT
ops/bindings ke principal web (paparan evidence) **atau**
validasi ACK duplikat tanpa ops/bindings — keduanya di luar
patch STRING minimal, tidak dilakukan sepihak. Uang aman
(fail-closed), pengirim retry rute sama.

## Regresi v2 MariaDB 10.5.28 (authority/trigger shared)

`v2-regression-105.sh` `4b643021…`, log `v2-105-run3.log`
`86472268…`: skema deV2 schema-only (collation uca1400
dinormalisasi general_ci khusus iso 10.5) + DDL tuple +
trigger patched literal. `qris_notif_log.matched_id_
pelanggan int unsigned` tidak berubah; semantik CAS
`BINARY 999900001 <=> BINARY '999900001'`=1, nol-depan=0,
NULL<=>NULL=1; marker writer insert lolos, no-op non-writer
lolos, mutasi matched ditolak trigger. Cleanup sisa 0.
Run1/2 gagal setup (redaksi password fixture, collation
10.11 di 10.5, insert marker bukan writer) — dicatat di
log run3 saja yang jadi bukti; bukan bukti artefak.

## Residual / NOT RUN / BLOCKED

1. **R8 duplicate-ACK sesudah settlement operator: FAIL**
   (500 park, nol efek kedua) — keputusan grant/validasi
   auditor/owner di atas. Blocker ACK duplikat composed.
2. **Principal notify WG grant matcher absen**: notify
   selalu route-hold candidates=0, karantina terikat via
   notify HTTP NOT RUN/BLOCKED; B1/B2 dibuktikan matcher
   langsung admin iso saja. Keputusan grant SELECT
   tombstone/generasi/retensi terpisah.
3. Merchant/account eligibility dari matcher: UNKNOWN
   (tanpa filter merchant/pkg; fail-closed menahan kredit;
   custody g57/rute tetap gerbang). Provider release adalah
   deklarasi operator berbukti, tidak dicocokkan ke pkg log.
4. DDL varchar + patch hanya iso; produksi (termasuk 9
   ikatan mismatch staging, 2 topup UNPAID berkode) butuh
   keputusan owner + migrasi terpisah, tanpa backfill
   tebakan nol depan. Tipe kolom produksi UNKNOWN.
5. Gerbang lain tidak berubah: custody g57, Midtrans,
   tunnel/NAT, provisi aktual principal/marker/sink,
   backup standby D1, operator/SLA, GO owner.

Kesimpulan: **patch STRING persis PASS 23/24 harness**
(baseline composed 13/24, reproduksi FAIL terkonfirmasi);
release topup tepat sekali + UNKNOWN/duplicate nol efek
kedua terbukti; **1 FAIL R8** duplicate-ACK composed +
gap grant principal sebagai residual blocker terpisah.
NO-GO / RELEASE HOLD tidak berubah.

## Berkas

Di `audit100-work/`: `topup.md` (ini), `topup.patch`,
`topup-ddl.sql`, `audit100-harness.php`, `audit100-run.sh`,
`audit100-gen-config.py`, `final-baseline/`, `final-patched/`,
`marker_guard_trigger-{baseline,patched}.sql`,
`hashes-{baseline,patched}.txt`, `baseline-run3.log`,
`patched-run2.log`, `v2-regression-105.sh`, `v2-105-run3.log`
(+ salinan pendukung gabungan A95: sink/principal/DDL qris/
support/finaltree). Runner di laptopgrt2 `/root/audit100-work/`.
