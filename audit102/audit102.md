# Audit102 — integrasi final R1+R2+v2 (kandidat terpaku)

Tanggal: 19 Des 2026. Bahasa: Indonesia.
Status **NO-GO / RELEASE HOLD, release OFF**. Produksi
tidak dimutasi/di-query, staging live tidak diubah,
tanpa merge/deploy/pilot/capture/replay/charge/live.
Paket ini siap publish untuk re-audit; posting PR
keputusan owner/agen utama, bukan bagian ini.

## Ringkasan bukti

Re-audit audit101 (`review-7865145219.txt`) meminta:
(1) hash integrity penuh + privilege negatif aktual,
(2) paritas v2 + identitas g57 read-only, (3) satu
kandidat terpaku + rencana migrasi/preflight/rollback
staging minimal + matriks gerbang terbuka terbatas.

- R1 WG 99/0 (`r1.md`, `r1-run8.log`): false-ACK
  mutasi candidates/snapshot audit101 tereproduksi,
  sesudah patch 500 park nol efek, ACK 200 hanya hash
  kanonis penuh terverifikasi boundary DEFINER.
- R2 privilege 126 PASS/0 FAIL/10 VULN fase lama
  (`r2.md`, `r2-iso.log`): INSERT watch langsung
  terbukti bisa diracuni (10 VULN dua versi MariaDB);
  kontrak prosedur tervalidasi menutupnya iso.
- v2 paritas 59/0 (`v2.md`, `v2-run4.log`) MariaDB
  10.5.28 composed principal, revoke raw-key persis.
- **Integrasi** (`gabungan.md`): satu kandidat
  terpaku dari audit101, cermin R1 ke v2, kontrak R2
  kedua billing, akun DEFINER terpisah minimal,
  perbaikan collation param fungsi/prosedur, label
  T1/G1 bound. Suite composed kandidat sama:
  principal **66/0**, gabungan **57/0**, topup
  **45/0**, v2 **62/0** (WG 10.11.14, v2 10.5.28,
  cleanup sisa 0). Jangan jumlahkan suite tumpang
  tindih sebagai cakupan independen.
- Manifest runtime lengkap: `runtime-manifest.txt`
  (kandidat + warisan tree audit89 termasuk
  qris_match/notify/helper, skema/roles, fingerprint
  config nonsecret, versi runtime/image). Hash paket:
  `audit102-manifest.txt`.

## Matriks gerbang terbuka (terbatas)

| # | Gerbang | Status | Bukti/keputusan dibutuhkan |
|---|---|---|---|
| 1 | Re-audit audit102 | OPEN | Auditor per PR + approval owner |
| 2 | Provisi staging delta+definer+prosedur | OPEN | Keputusan owner eksplisit; preflight di bawah |
| 3 | Custody g57 pkg/merchant/account/provider | OPEN/UNKNOWN | Inventaris perangkat read-only owner; pkg aktual belum terverifikasi |
| 4 | Ingress tunnel/NAT + hold eksternal | OPEN | Bukti ingress aktual + hold, bukan fixture |
| 5 | Principal/marker/sink provisi aktual | OPEN | Provisi host/sink/TLS + checkpoint |
| 6 | Backup standby + restore | OPEN | Koreksi/restore audit100 keputusan owner, jangan waive diam-diam |
| 7 | Migrasi WG produksi + DDL/port | OPEN | Jendela owner + GO terpisah sesudah gerbang staging |
| 8 | Midtrans | HOLD | Checkout OFF; production integration test izin owner, tanpa live charge |
| 9 | Operator/SLA + backup operator | OPEN | Ridwan backup tercatat; SLA karantina ≤24 jam operasional |
| 10 | Grant lebar pra-ada audit94 + klaim receipt | OPEN | Penyempitan terpisah terukur, bukan refactor wholesale |
| 11 | GO owner eksplisit | OPEN | Sesudah 1–10 terbukti; release tetap OFF |

Di luar matriks: fitur baru, refactor infra, audit
billing luas — tidak dibuka audit102.

## Rencana migrasi/preflight/rollback staging minimal

Prasyarat: re-audit hijau + keputusan owner provisi
staging (bukan produksi). Satu jendela terkopling
kode+delta; release OFF sepanjangnya.

Preflight (read-only dulu):
1. Verifikasi hash kandidat = `candidate/hashes-final.txt`,
   tree warisan = `inherited-a89-hashes.txt`, versi
   MariaDB WG/v2, charset/collation DB+kolom
   `result_json`/`operation_key_hash`/`receipt_ref`
   (utf8mb4; collation campuran ditangani param ascii
   + BINARY, tetap catat nilai aktual).
2. `SHOW GRANTS` principal/writer/definer calon;
   pastikan writer authority hanya DML scoped
   (EXECUTE ke writer = BLOCK), definer akun baru
   minimal terpisah, account watch existing
   (`warganet`/`netter-shopeepay`), grant INSERT watch
   existing ada/tidak (menentukan delta segar vs
   `validated-watch-contract.sql`).
3. Binlog: privilege pembuatan fungsi NOT DETERMINISTIC
   READS SQL DATA sesuai kebijakan server; jangan
   longgarkan global. Backup .bak di luar webroot +
   dump skema/grant sebelum mutasi staging.
4. Invarian awal 918/919/920 + hitungan log/ledger,
   checkout OFF terverifikasi, cron/route staging
   dicatat.

Migrasi staging (urutan):
1. Pasang kode kandidat (paylist_match, qris_match,
   notify, helper) — kode baru tanpa delta = 500 park
   fail-closed, jadi jendela singkat terencana.
2. Terapkan `principal-delta.sql` per billing
   (placeholder schema/host/definer), atau
   `validated-watch-contract.sql` bila delta audit101
   sudah terpasang. Verifikasi view/prosedur/fungsi
   definer + SHOW GRANTS persis.
3. Smoke: notify sintetis karantina terikat
   candidates=1, duplikat sebelum/sesudah release,
   mutasi candidates = 500, jangkar Shopee sintetis,
   poisoning INSERT watch langsung ditolak.
4. Sesudah smoke hijau: `revoke-rawkey-v2.sql` persis
   dua SELECT mentah, smoke ulang jalur view.
5. Pantau log/karantina; release tetap OFF.

Rollback staging:
- Aman: kode baru tetap + cabut SELECT view/EXECUTE
  prosedur (ACK park 500, nol kredit kedua), atau
  pulihkan kode+delta pasangan lama bersama-sama.
- DILARANG rollback view ke definisi audit101 dengan
  kode lama (membuka kembali R1 false-ACK) dan
  dilarang mengembalikan grant INSERT watch langsung
  (membuka poisoning R2).
- Data: tuple/watch/ledger yang lahir selama staging
  tidak dihapus tanpa izin per item; catat invarian
  akhir vs awal.

## Residual jujur

Pkg g57 UNKNOWN, grant lebar pra-ada, view scan
pseudonim, klaim receipt principal, notify lebih
ketat bentuk tak kanonis/emoji 10.5, collation host
aktual, custody/ingress/provisi/backup/GO — lihat
`gabungan.md`. Zero-new-P0 belum diklaim sampai
re-audit menerima bukti ini.
