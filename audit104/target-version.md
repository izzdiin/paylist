# Audit104-A — rehearsal disposable target-version WG 11.8.9 + v2 10.5.28

Tanggal: 19 Des 2026. Bahasa: Indonesia.
Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi, staging live tidak diubah (hanya dump
skema `--no-data` warganet_staging, nol baris pelanggan), tanpa
merge/deploy/pilot/capture/replay/charge/dispatch outbox.
Menjawab re-audit audit103 `review-7868596787.txt` +
`review-7868621554.txt` butir 1 dan 3 (bagian A saja;
least-privilege/checklist bagian lain).

## Hasil persis

Run final `target-version-run6.log`
sha256 `970220cc68ef696c33b1a4923c381dda0fd482cfad5f8dccfa59a8dcd068d09b`,
laptopgrt2 21:36:47–21:40:21 WIB:

**PASS=80 FAIL=0 (runner 33/0 + harness HTTP 47/0).**
Postcondition M1 93 PASS/0 FAIL kedua billing ada di dalam
angka runner, jangan dijumlahkan sebagai cakupan independen.
Cleanup container/network/datadir/secret iso sisa 0
terverifikasi sesudah run.

Riwayat gagal jujur (infra harness, bukan kandidat; log
run1–run5 dipertahankan di laptopgrt2 `/root/audit104-work/`):
run1 datadir di bawah `/root` tak tertembus user mysql;
run2 subnet 172.36 tumpang tindih network kerja paralel
(a104b-net) → pindah 172.37; run3 klien admin host masuk dari
IP LAN box bukan gateway → root disposable `192.168.%`
REQUIRE SSL; run4–5 port sink gen-config 18996 ≠ sink 18997
(ack ditolak fail-closed, benar) → disamakan 18997.

## Lingkungan target persis

- WG: binary host staging persis
  `11.8.9-MariaDB-0+deb13u1`, instance disposable datadir
  sendiri `--no-defaults`, bind hanya gateway network iso
  172.37.0.1:13306, TLS SAN IP itu, server_id 10401,
  collation server `utf8mb4_uca1400_ai_ci` seperti staging.
  Bukan image docker (tag 11.8.9 tidak ada di box) — binary
  yang sama dengan server staging adalah bukti versi target
  terkuat yang tersedia.
- v2: docker `mariadb:10.5.28` id `3fbc716e…`, digest
  `c8bb76c7…`, server_id 10402, TLS.
- Skema WG: dump skema saja staging sha256 `7cae0870…`
  2044 baris, collation campuran nyata (tabel uca1400 45,
  general_ci 49, utf8mb3 2); fingerprint kolom sanitized
  pra-migrasi `dfb76866…` (842 kolom). Topup DDL kandidat
  terpasang iso: `matched_id_pelanggan varchar(20)
  utf8mb4_general_ci` (kompatibilitas topup varchar terbukti
  di 11.8.9). Skema v2 dari berkas deV2 `6337f236…` dengan
  konversi uca1400→general_ci seperti audit102; fingerprint
  `5f433b61…` (433 kolom).
- Keadaan awal existing/partial A101: principal notify A94 +
  trigger marker + delta A101 `6322cb9c…` (view definer
  writer, INSERT watch langsung notify) kedua billing, lalu
  migrasi M1. Definer tidak dibuat runner — diprovisi M1.

## Pin manifest + wrong target (butir 1)

`migrate-a104.py` sha256 `a61a6b4f…` = `migrate-a102.py`
audit103 `89a52a29…` + dua tambahan saja:

1. Pin digest manifest `68f0ea0a…` + himpunan path persis
   28 berkas di kode. Terbukti ditolak sebelum mutasi dengan
   hash grants notify utuh (`d88ba60a…` sebelum=sesudah):
   berkas diubah + hash manifest dihitung ulang konsisten
   internal, manifest kosong, dan path ekstra konsisten.
2. Preflight target kedua billing sebelum mutasi pertama:
   versi, server_id, hostname, skema, nama
   notify/writer/definer, pola host `172.%`, CA TLS wajib,
   cipher sesi admin, fingerprint skema dicetak. Terbukti
   ditolak grants utuh: WG diarahkan ke server v2
   (10.5.28 ≠ pin 11.8.9) dan skema v2 salah (WG benar —
   membuktikan preflight dua billing mendahului mutasi WG).

Pin target di skrip ini adalah pin rehearsal iso
(`a104_wg_iso`/`a104_v2_iso`, server_id 10401/10402).
Staging apply wajib re-pin nilai staging persis di bawah GO
owner; pin iso tidak boleh dipakai apa adanya ke staging.

## Migrasi M1 + HTTP smoke targeted

M1 existing A101→A102 di versi target rc=0, rerun idempoten
already-revoked aman, postcondition 93/0: definisi
fungsi/prosedur/view, definer terpisah REQUIRE SSL +
`ACCOUNT LOCK account_locked=True` kedua billing (termasuk
11.8.9 yang kolom `mysql.user.account_locked`-nya absen —
dibaca dari `mysql.global_priv`), notify tanpa INSERT
watch/SELECT mentah/EXECUTE fungsi, writer tanpa EXECUTE.

HTTP harness kandidat final A102 terpaku (web uid1002
principal notify saja, authority CLI operator uid1000, sink
CAS iso, release hanya di dalam iso): 47/0 mencakup

- R1: mutasi `candidates`/`ledger_snapshot_ids` saja hash
  tersimpan utuh → duplikat 500 park nol efek (R8g/R8h),
  pulih ACK 200 (R8i); tuple target ditamper 500 (R8e).
- R2: watch anchor Shopee auto lewat prosedur (S1), INSERT
  watch langsung + INSERT receipt claim langsung oleh notify
  ditolak efektif (S5), mentah/tulis notify ditolak (P2/V3).
- Duplicate ACK: sesudah settlement ACK 200 matched
  idempoten termasuk 4 konkuren (R8/R8b/R8d), payload tamper
  500 bukan ACK palsu (R8c/C5).
- Writer receipt claim: tepat 1 baris
  `shopee:998877665544` milik log sah, account `warganet`
  (S4).
- Settlement tepat sekali: pelanggan C3 PAID ledger 1 poin
  7→17 masa 5→35; retry tuple idempoten nol kredit kedua
  (T6/U4); UNKNOWN commit ekonomi tepat sekali + ACK pulih
  (U2/U3).
- Topup: karantina terikat string `089900000101` persis
  (T1), release tepat sekali saldo 7000→57000 ledger 1+1
  (T5), tabrakan 08… vs 8… terpisah persis (D1/D2).
- v2 HTTP: karantina terikat proforma + duplikat lestari
  (V1/V2), principal v2 negatif (V3).
- Invarian fixture 918/919/920 lestari kedua DB + outbox
  attempts 0 nol dispatch (J2); journal reconcile PASS (J1).

Rollback: `--mode rollback-park` rc=0, duplikat HTTP saat
park 500 (bukan ACK palsu) ledger 1→1 nol kredit, rerun M1
pulih, duplikat ACK 200 lagi ledger tetap 1.

Berkas: `run.sh` `3da50759…`, `harness.php` `d2010fe3…`
(basis principal-harness audit102 + S4/S5 + port WG),
`gen-config.py` `c028710c…`, `migrate-a104.py` di atas,
kandidat A102 manifest `68f0ea0a…` 28/28 hash cocok.

## Residual / BLOCKED jujur

- Jalur fresh A94→A102 tidak diulang di 11.8.9 (yang diuji
  existing A101, jalur revoke terberat); fresh terbukti di
  audit103 10.11.14/10.5.28. Bila auditor mewajibkan fresh
  di 11.8.9, itu run tambahan, bukan klaim di sini.
- Login langsung definer tidak diprobe terpisah run ini;
  buktinya `account_locked=True` + view/prosedur DEFINER
  jalan lewat HTTP. Probe login langsung terbukti audit103.
- Collation host v2 produksi aktual tetap UNKNOWN (iso v2
  general_ci); skema WG dump staging segar, tetapi data
  staging live, grant staging nyata, dan pola host staging
  nyata tidak diuji di sini — itu preflight/apply staging
  kondisional GO owner.
- Ini rehearsal disposable, bukan izin staging apply.
  Staging apply tetap: re-pin target staging + bukti
  least-privilege bagian B + checklist owner + GO eksplisit.
  Produksi/pilot NO-GO, release OFF, checkout OFF.
