# Audit114 — reverse-order receipt + delta grant recorder

Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**. Produksi tidak dimutasi, staging live hanya schema-only read-only. Menjawab re-audit audit113 PR #8 7974957038 / PR #7 7974960284 poin 1–2; tanpa omnibus.

## A. Reverse-order receipt shared/enabled (`a-reverse/`)
Defect terbukti run1 kandidat apa adanya **PASS=57 FAIL=12**: release billing salah duluan mengkredit (Shopee salah rute WG, GoPay shared v2 tanpa bukti merchant, mismatch provider), cek lintas DB hanya menolak kredit kedua. Perbaikan sempit provenance gate + atestasi `--merchant-account` + saringan jangkar watch asing (6 diff). Run4 **PASS=69 FAIL=0** (runner 51/0 + harness 18/0): reverse ditolak held nol kredit, release benar tepat1, retry ditolak, total kredit tepat3 nol billing salah, outbox attempts 0. Residual atestasi operator bohong shared GoPay tercatat journal; patch belum masuk manifest kandidat, config `providers` belum diprovisi (fail-closed).

## B. Delta grant recorder least-privilege (`b-recorder/`)
**PASS=24 FAIL=0 run6** (runner 8/0 + harness 16/0). Grant kode lama terbukti membuka blind mass-UPDATE, ditolak. Delta v1 append-only: patch kode `INSERT IGNORE` 1 baris + 2 GRANT kolom (SELECT id,secret_hash `catat_config`; INSERT 8 kolom `catat_uang`), rollback REVOKE cermin, state-check absent/exact/drift+fingerprint, provision patch 2 entri WG. Recorder simpan tepat1 duplikat aman, settlement/baca-balik ditolak 14/14, rollback absent fingerprint==pra-delta. Residual masuk manifest kandidat + apply = GO owner terpisah sebelum GO3.

Residual: mapping Midtrans #11 BLOCKED, hold/drain aktual NOT RUN, penutupan rotasi belum terverifikasi, GO2/GO3 terpisah.

Minta re-audit. Tanpa merge/pilot/produksi/capture/replay/live charge/dispatch/staging apply.
