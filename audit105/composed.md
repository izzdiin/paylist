# Audit105-A — composed restricted roles (staging/iso saja)

Tanggal: 19 Des 2026. Bahasa: Indonesia.
Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi, staging live tidak diubah (hanya
dump skema `--no-data` warganet_staging, nol baris
pelanggan), disposable iso laptopgrt2 saja. Tanpa
merge/deploy/pilot/capture/replay/charge/dispatch outbox,
tanpa publish/post PR (koordinator yang publish).
Menjawab re-audit audit104 `7869307079` bagian A: SATU
kandidat composed, bukan model privilege standalone lagi.

## Hasil persis

Run final `run3.log` sha256
`7714605ec230903144d86ada7a3d7645e54afa62459dbe35fb4ce437a0b4eb7e`
(19 Des 22:20:34–22:24:01 WIB, laptopgrt2):

**PASS=91 FAIL=0 (runner 35/0 + harness HTTP 56/0).**
Cleanup container/network/datadir/secret iso sisa 0
terverifikasi sesudah run (juga dicek ulang terpisah:
container a105 0, network a105-net 0, `/var/tmp/audit105-*` 0).

Riwayat iterasi jujur (log ikut paket): run0 ukur
fingerprint fixture; run1 PASS harness 29/27 FAIL —
matcher park fail-closed karena notify belum SELECT
ledger manual `pemasukan`, writer belum
`paylist_mikrotik_provisioning`, fingerprint rerun beda
state provisioned, fixture worker source enum salah;
run2 harness 56/0, runner 31/4 (fingerprint provisioned
v2 belum terpaku); run3 91/0 sesudah pin dilengkapi.
Tidak ada kegagalan yang disembunyikan; grant tambahan
run1→run2 hanya SELECT ledger manual (baca) +
SELECT/INSERT/UPDATE mikrotik_provisioning writer,
masing-masing dari query persis yang gagal.

## Kandidat composed (satu, kedua versi target)

- WG MariaDB **11.8.9** binary host staging persis
  (disposable datadir sendiri, bind gateway iso
  172.38.0.1:13306, server_id 10501, collation server
  uca1400), v2 docker **10.5.28** (172.38.0.99,
  server_id 10502), TLS keduanya, network iso
  172.38.0.0/16.
- Skema nyata schema-only fixture: WG dump skema staging
  segar 2044 baris (tabel uca1400 45, general_ci 49,
  utf8mb3 2) + `topup-ddl.sql` varchar; v2
  `dev2-schema.sql` (konversi uca1400→general_ci seperti
  audit102/104) + `qris-release-ddl.sql`. Trigger marker
  byte-equality terpasang kedua billing.
- Kode kandidat A102 manifest `68f0ea0a…` 28 berkas apa
  adanya (hash terverifikasi runner), tree audit89 +
  overlay final, sink checkpoint CAS iso, executor
  .100 kedua tree + authority, non-executor .101 bayarQR
  saja tanpa provisi, web SAPI uid1002/gid1006 disjoint
  operator 1000/backup 1001/grup authority 1005.
- **Fresh provisioning path**: nol principal kandidat
  pra-ada terbukti sebelum provisi (staging aktual juga
  nol principal kandidat — jalur ini yang diuji, bukan
  existing A101→M1 audit104). `provision-a105.py`
  membuat 6 principal dedicated per billing host persis
  `172.%` REQUIRE SSL: notify, writer, ro, worker, web,
  definer. Grant efektif = whitelist checker persis:
  WG notify 56, writer 63, ro 29, worker 18, web 4,
  definer 17; v2 notify 51, writer 57, ro 29, worker 18,
  web 4, definer 17. Tanpa global/db-wide/wildcard/
  role/GRANT OPTION/DELETE/DDL untuk principal kandidat.
- **Notify** hold/alert/read saja: matcher baca
  payment/proforma/pelanggan/mitra/ledger-manual/
  tombstone/generasi kolom sempit, tulis log-hold
  (tanpa `applied_at`), alert insert, claims bookkeeping,
  SELECT view hash + EXECUTE anchor proc delta A102.
  Tanpa UPDATE settlement/pelanggan/mitra, tanpa INSERT
  ledger/saldo_history/effect/report, tanpa INSERT
  watch/receipt langsung, tanpa SELECT mentah
  ops/bindings/releases. Kredensial writer tidak
  terjangkau web: config otoritas 0640 uid1000:1005
  tidak terbaca uid1002, `db_config.php` hanya principal
  notify (harness X9).
- **Writer** = otoritas CLI executor-host-only existing
  (`containment_release.php` operator uid1000, journal/
  marker/sink/checkpoint lestari): SELECT/INSERT/UPDATE
  tabel settlement/ledger/balance/effect-enqueue/tuple/
  bindings/releases/watch/receipt-claims/claims/
  mikrotik-provisioning terenumerasi, SELECT tabel baca
  otoritas, tanpa DELETE/DDL/EXECUTE rutin delta.
  RO = SELECT himpunan tabel writer. Tidak ada layanan
  settlement otomatis baru; durable hold/ACK + operator
  release existing dipertahankan apa adanya.
- **Worker** claim/finalisasi effect+alert saja (kolom
  status/attempts/claimed_at/claim_token/message_id/
  sent_at/last_error/+next_attempt_at), tanpa enqueue/
  settlement. **Web** SELECT settle/pelanggan/ledger +
  UPDATE `pelanggan.nama_pelanggan` saja.
- Peta query terjangkau: `query-map.md`.

## Perbaikan preflight re-audit audit104

1. **Fingerprint dipin + dibandingkan sebelum mutasi**
   (`provision-a105.py`): fingerprint skema + constraint
   + index + key-column-usage + trigger (body ternormalisasi)
   + view/rutin, dua state terpaku per billing —
   fresh WG `45f2ec4b…` (96 tabel/797 kolom/200 index/
   125 constraint/2 trigger), provisioned WG
   `f1ffd32a…`; fresh v2 `7317aa07…` (43/388/121/59/2),
   provisioned v2 `12cd262b…`. Preflight kedua billing
   (versi/server_id/hostname/skema/akun/TLS cipher +
   fingerprint) sebelum mutasi pertama. Uji drift
   terbukti: kolom ekstra WG, trigger ekstra v2, index
   ekstra WG — semua BLOCK fingerprint, nol principal
   tercipta; wrong-target skema v2 juga BLOCK nol mutasi.
2. **Definer lock sebelum grant privileged**: dibuat
   `CREATE USER … REQUIRE SSL ACCOUNT LOCK` (nol jendela
   login), `account_locked=True` diverifikasi eksplisit
   sebelum grant apa pun, re-assert sesudah delta.
   Login definer kata sandi benar ditolak kedua billing
   errno 4151 "account is locked" dari jaringan iso
   (host `172.%` cocok), kontrol notify kata sandi salah
   errno 1045 (harness X8); view/proc DEFINER tetap
   jalan via notify (duplicate ACK/anchor hijau).
3. **Checker exact allowlist + locked eksplisit**
   (`check_principals_a105.py`): terikat identitas target
   (versi/server_id/hostname/skema/TLS), allowlist akun/
   host persis per role, whitelist grant efektif skema
   nyata, `account_locked` wajib True definer / False
   lain eksplisit — missing/unparseable = UNKNOWN =
   REJECT fail-closed. Poison terbukti: akun host ekstra
   nama-sama ditolak allowlist; locked dihapus dari
   `global_priv` ditolak UNKNOWN; hijau lagi sesudah
   dibersihkan. Rerun provisioning idempoten
   existing-exact rc=0.

## Bukti fungsional composed (harness 56/0)

- Positive bound hold: topup tunggal karantina terikat
  string `089900000101` persis candidates=1 nol kredit
  (T1), pelanggan tunggal terikat (C1), v2 proforma
  terikat (V1), tabrakan candidates=2 tak terikat (K1),
  08… vs 8… terpisah persis (D1), EXPIRED retensi/
  lewat-deadline (E1/E2), tombstone/generasi (G1–G3).
- Duplicate sebelum release ACK ambiguous lestari
  (T2/C2/K2/S2/V2), payload beda 500 park (T3);
  sesudah release ACK 200 matched idempoten termasuk
  4 konkuren (R8/R8b/R8d/C4/D2/U3), tamper 500 bukan
  ACK palsu (R8c/C5).
- R1: mutasi candidates/ledger_snapshot_ids hash utuh
  → 500 park, pulih ACK 200 (R8g–R8i); tuple target
  tamper 500 (R8e/R8f). R2: anchor Shopee auto lewat
  prosedur (S1), INSERT watch + receipt claim langsung
  notify ditolak (S5).
- Receipt claim writer tepat 1 baris
  `shopee:998877665544` milik log sah (S4).
- Topup release tepat sekali saldo 7000→57000 ledger
  1+1, retry idempoten (T5/T6); pelanggan PAID ledger 1
  poin 7→17 masa 5→35 (C3); UNKNOWN commit ekonomi
  tepat sekali + ACK pulih + retry nol efek (U2–U4).
- Negatif finansial notify WG/v2 + web WG/v2 ditolak
  privilege errno 1142/1143 (X1/X3/X4/X5: settlement,
  masa, poin, saldo, ledger, effect, applied_at, ops,
  releases, bindings, alert-claim, generasi/tombstone
  v2, DELETE), baca matcher + nama web tetap jalan
  (X2/X4/X5). Worker claim effect+alert sintetis 1+1
  kedua billing, tulis settlement/ledger/enqueue/log/
  payload ditolak (X6/X7). Marker byte-exact (M1),
  journal reconcile PASS (J1), invarian 918/919/920 +
  outbox attempts 0 **nol dispatch** (J2).
- Rollback: `--mode park` rc=0, duplikat HTTP saat park
  500 bukan ACK palsu ledger utuh, rerun provisioning
  pulih ACK 200 ledger tetap 1 (runner).

## Artefak B yang hilang — diterbitkan sanitized

`candidate-sql/` (placeholder saja, nol secret):
`schema-iso.sql` `fc5ac956…` dan `principal-delta.sql`
`b1ec4852…` (dua berkas audit104-B yang tidak ikut paket
audit104), plus `notify_principal.sql` `d03def75…`,
`grant-delta.sql` `885c2416…`, `marker_guard_trigger.sql`
`43565a1b…`, `topup-ddl.sql` `56eb32a6…`,
`qris-release-ddl.sql` `e6d37f3f…`, `hashes-final.txt`
`68f0ea0a…`. Path repo kandidat persis di laptopgrt2:
`/root/audit104-work/candidate/` (28 berkas manifest),
basis `/root/audit89-work/final/`, skema v2
`/root/audit88-parity-work/dev2-schema.sql`; harness
audit105 di `/root/audit105-work/` (candidate = symlink
ke kandidat audit104, tidak diubah).

Berkas audit105: `run.sh` `e215758f…`, `harness.php`
`2e4ab44c…`, `provision-a105.py` `aa3d6bd1…`,
`check_principals_a105.py` `11d0bd96…`, `gen-config.py`
`ab072a2d…`, `query-map.md`, log run0–run3.

## Residual / BLOCKED jujur

- Ini bukti composed iso, **bukan izin staging apply**.
  Pin fingerprint/target adalah pin fixture iso; staging
  apply wajib re-pin nilai staging persis (skema aktual
  bisa drift dari dump run ini — fingerprint akan BLOCK,
  itu desainnya) + preflight read-only staging aktual
  (principal/grant/host/TLS nyata, pool legacy) + GO
  eksplisit owner. Produksi/pilot/merge/capture/release
  tetap NO-GO/OFF.
- Cabang matcher tak terlatih harness (spent/
  disbursement/legacy-pause/merchant v2/rematch): grant
  di luar daftar = park fail-closed, bukan kredit;
  belum dibuktikan semua cabang itu hijau restricted.
- Worker dibuktikan claim SQL principal, bukan E2E
  `effect_worker.php`/`alert_worker.php` aktual; dispatch
  tetap nol dan belum diuji. Web grant bukan inventaris
  pool web billing legacy utuh — cutover pool nyata
  gerbang terpisah. Collation host v2 produksi UNKNOWN.
- Gerbang audit104: #6 target-version + fresh
  provisioning PASS-iso / aktual BLOCKED; #7 composed
  restricted PASS-iso / staging apply BLOCKED; #8
  receipt claim restricted composed PASS-iso; #9 topup
  PASS-iso / DDL aktual pending. Penilaian status
  diserahkan ke re-audit.
