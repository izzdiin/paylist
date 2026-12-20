# Matriks gate audit108 (delta dari audit107)

Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
PASS-iso bukan GO/cutover/apply.

| # | Gate | Status audit108 |
|---|---|---|
| 1–5 | R1/R2/paritas/suite/M1 | PASS-iso diterima, tidak dibuka ulang |
| 6 | Target-version/provisioning | Rehearsal 11.4.14+11.8.9 skema aktual 74 trigger 50/0; **hard blocked** fallback config terpasang sampai cutover GO |
| 7 | Least-privilege composed | PASS-iso; pool legacy/direct-origin cutover pending |
| 8 | Receipt claims | WG PASS-iso, v2 economic PASS-iso, v2 exact NOT RUN; pkg custody fakta owner |
| 9 | Topup WG | Varchar preservation rehearsal skema aktual PASS; DDL aktual pending GO apply |
| 10–12 | Custody/callback/ingress-drain | UNKNOWN/BLOCKED fakta owner sekali; #12 hard blocked fallback+hold aktual |
| 13 | Principal/marker/sink aktual | BLOCKED nol principal kandidat staging; wrapper recovery 36/36 logika |
| 14 | Backup standby | Scope terpisah diterima; cron keputusan owner 07:06, audit108 tidak mengubah |
| 15 | Migrasi produksi | BLOCKED GO terpisah sesudah staging |
| 16 | Operator/SLA/worker OFF | BLOCKED ratifikasi owner |
| 17 | Merge/pilot/capture/release | BLOCKED |
| Baru | Kredensial staging WG compromised | Proposal rotasi siap; **GO rotasi terpisah belum**, jangan tunggu MVP |
| Baru | Merchant/rematch park | Route-hold EXPIRED-snapshot durabel+duplikat PASS iso; registry operator NOT RUN |

Keluar staging finite: GO rotasi → GO cutover config (php-iso
dulu) → fakta owner + hold/drain aktual + pin staging persis +
snapshot rollback → GO apply eksplisit. Tanpa itu nol mutasi.
