# Audit103 — M1 migrasi state-aware + preflight read-only

Tanggal: 19 Des 2026. Bahasa: Indonesia.
Status **NO-GO / RELEASE HOLD, release OFF**. Produksi
tidak dimutasi, staging live tidak diubah (preflight
read-only saja), tanpa merge/deploy/pilot/capture/replay/
charge/live. Minta re-audit.

Menjawab re-audit audit102 PR #8 7866143408 / PR #7
7866145254: R1/R2/v2 diterima scoped iso, A102-M1
BLOCK staging apply, stop open-ended re-audit loops —
A103 hanya M1 transition/rollback proof + preflight
read-only/matrik gerbang, bukan fitur baru.

## M1 — satu migrasi state-aware (`m1.md`)

Jalur alternatif audit102.md langkah 2
(`principal-delta.sql` ATAU `validated-watch-contract.sql`)
**dihapus**: berkas kedua tidak dijalankan lagi (revoke-only
prerequisite kini fase internal; prosedur basi VARCHAR(32)
non-BINARY tidak pernah terpasang), `revoke-rawkey-v2.sql`
terserap fase yang sama. Satu skrip `migrate-a102.py`
untuk fresh A94, existing/partial A101, rerun, interrupted:
verifikasi hash kandidat → gate/park → revoke kondisional
hanya bila sumber privilege ada (kolom/tabel/db/global/role
warisan; role bersama/wildcard = BLOCK) → definer terpisah
REQUIRE SSL host scoped → delta terintegrasi penuh R1+R2
sesi charset/collation/sql_mode terpaku → ACCOUNT LOCK
definer + postcondition. Rollback aman = rollback-park
(cabut SELECT view + EXECUTE prosedur), bukan view/grant lama.

Bukti iso laptopgrt2 (`harness.sh`, `harness-run6.log`,
WG MariaDB 10.11.14 + v2 10.5.28, cleanup sisa 0):
**PASS=71 FAIL=0 VULN_PRA=1** (poisoning INSERT watch
keadaan A101 pra-migrasi; postcondition 93 PASS/0 FAIL
per jalur di dalam angka harness, jangan dijumlahkan).
Fresh dan existing/partial konvergen persis: hash SHOW
CREATE ternormalisasi 9 objek/billing, SHOW GRANTS efektif
notify/writer/definer (`manifest-fresh.json` =
`manifest-existing.json`), account_locked sama; interrupted
sesudah revoke/delta-WG lalu rerun konvergen; rerun penuh
idempoten already-revoked aman; duplicate ACK positif,
mutasi candidates recomputed≠stored (R1 ditolak), INSERT
watch langsung ditolak, jangkar sah persis, SELECT mentah
ditolak, writer tanpa EXECUTE, definer tidak bisa login
aplikasi sedangkan DEFINER view/prosedur tetap jalan;
rollback-park kedua jalur lalu rerun pulih; kandidat
ditamper = BLOCK sebelum mutasi. Run1–5 kegagalan
dipertahankan di laptopgrt2, tidak dihapus.

Residual M1 jujur: iso skema sintetis minimal bukan dump
staging; grant lebar pra-ada lain tidak diubah (gerbang
containment terpisah); role bersama/wildcard BLOCK by
design; pola host staging nyata, binlog function policy,
charset/collation aktual = preflight/keputusan provisi.

## Preflight read-only aktual (`preflight.md`)

Segar laptopgrt2 staging 19 Des 18:43 WIB (SSH read-only,
agregat saja, nol secret/baris pelanggan): MariaDB host
**11.8.9** (versi ketiga belum teruji composed), skema
`warganet_staging` uca1400 campuran, `matched_id_pelanggan`
masih bigint, checkout staging **OFF terverifikasi segar**,
principal kandidat absen total (delta A101/A102 belum
terpasang, keadaan segar), pool lebar + EXECUTE, nol
REQUIRE SSL, `account_locked` tidak ada di 11.8.9 host ini
(cara definer non-login di versi target = UNKNOWN, wajib
bukti iso), binlog OFF host staging bukan bukti produksi.
deV2/WG produksi tidak diprobe segar — UNKNOWN, bukti
audit98 berlabel jam dipakai. Peta containment grant
hold-only + usulan REVOKE/filter bersyarat bukti (nol
diterapkan), receipt claims UNKNOWN (notify tanpa INSERT
klaim sengaja), custody g57/Midtrans/ingress UNKNOWN.

## Matriks gerbang (`gate-matrix.md`)

Satu SHA kandidat `c62ee105…`, 17 gerbang: R1/R2/v2/suite
+ M1 PASS-iso; provisi staging, containment, topup,
ingress, sink/principal, backup A100-B, migrasi produksi,
operator/SLA, merge/pilot BLOCKED; receipt claims, custody
g57, Midtrans dashboard UNKNOWN. Keputusan owner terkecil
7 butir di matriks. Backup A100-B tetap pending terpisah,
publish STOP, tanpa perubahan backup di audit103.

Staging apply tetap kondisional: re-audit M1 hijau +
grant scoped ter-review + staging terisolasi/checkout OFF
+ izin eksplisit owner + preflight ditandatangani.
Produksi/pilot NO-GO, release OFF.
