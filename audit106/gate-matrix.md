# Matriks 17 gate — diperbarui audit106 (di tempat)

Sumber: audit104-C checklist + re-audit audit105
`7870653984`/`7870657193` + bukti audit106 iso/preflight
read-only 19 Des 2026 malam. Status keseluruhan
**NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
PASS-iso = terbukti iso scope tertulis; bukan GO.

| # | Gate | Status audit106 | Bukti / sisa |
|---|---|---|---|
| 1 | R1 hash tuple | PASS-iso (diterima) | Regresi terarah saja bila kode/role berubah |
| 2 | R2 poisoning watch | PASS-iso (diterima) | Custody principal = #10 |
| 3 | Paritas v2 duplicate-ACK + revoke raw-key | PASS-iso (diterima) | Ulang hanya di provisi aktual |
| 4 | Suite satu kandidat A102 | PASS-iso (diterima) | Audit106 rerun jalur terdampak saja |
| 5 | M1 migrasi state-aware | PASS-iso diterima | Pin manifest kini di entrypoint mutasi (item2) |
| 6 | Target-version + fresh provisioning | **PASS-iso / aktual BLOCKED** | WG 11.8.9 + v2 10.5.28 composed audit105+106; staging aktual belum diprovisi, re-pin + GO owner |
| 7 | Least-privilege composed | **PASS-iso scoped / v2 settlement terbukti iso, cutover aktual pending** | Writer v2 aktual V4–V9; INSERT column-level X10–X13; pool legacy cutover belum |
| 8 | Receipt claims restricted | **PASS-iso WG / v2 restricted lengkap iso** | Klaim writer WG tepat 1; v2 settlement+UNKNOWN tepat sekali; INSERT langsung notify ditolak |
| 9 | Topup WG | **PASS-iso / DDL aktual pending** | Staging matched_id_pelanggan masih bigint (preflight segar) |
| 10 | Custody g57 | UNKNOWN | Fakta owner sekali: pkg persis, peta rute→provider/account/target, notif access + battery, antrean kini. Tanpa secret/payload |
| 11 | Midtrans callback + checkout OFF | UNKNOWN custody / checkout OFF terbukti segar | WG staging + deV2 checkout OFF 19 Des malam; URL callback + retry dashboard kedua merchant diminta sekali, tanpa keys |
| 12 | Ingress/drain aktual | BLOCKED | Listen 0.0.0.0 staging, DB 3306 0.0.0.0 laptopgrt2; ingress tunnel/NAT/drain UNKNOWN — ekspor teredaksi diminta sekali, tanpa token |
| 13 | Principal/marker/sink/checkpoint aktual | BLOCKED | Model PASS-iso; aktual nol principal kandidat staging |
| 14 | Backup standby | **PASS aktual scoped (permission + restore arsip lama) / publish STOP terpisah** | STOP = instruksi saja, cron 04:30 masih aktif publish/purge — keputusan owner terpisah (backup-stop.md) |
| 15 | Migrasi produksi + DDL/port | BLOCKED | Sesudah staging terbukti + GO terpisah; jendela malam tidak dikejar |
| 16 | Operator/SLA manual_review | BLOCKED ratifikasi | Konfirmasi kesiapan owner+Ridwan SLA ≤24 jam + prosedur resume, sekali |
| 17 | Merge/pilot/capture/release | BLOCKED | GO eksplisit sesudah #5–16 satu SHA |

Keluar staging: item1–4 audit106 hijau iso + fakta owner
#10–12/16 + re-pin staging + satu rencana apply
(`staged-apply-plan.md`) → GO owner eksplisit. Tanpa itu
nol mutasi staging. Produksi tetap NO-GO.
