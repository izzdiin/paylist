# Preflight staging read-only — audit106 (19 Des 2026 malam)

Read-only saja: nol mutasi staging/produksi, nol secret
dicatat, nol probe endpoint pembayaran. Probe via SSH
laptopgrt2 (WG staging) + stbjkt (deV2) 23:41–23:47 WIB.

## WG staging (laptopgrt2)

- Container `warganet-staging` listen 0.0.0.0:3110;
  MariaDB host 11.8.9, server_id 1, hostname laptopgrt2,
  collation server utf8mb4_uca1400_ai_ci, listen
  0.0.0.0:3306 (direct-origin DB belum tertutup sumber).
- Skema `warganet_staging`: 96 tabel, 0 rutin, 0 view,
  74 trigger existing (a57/a58 — bukan trigger kandidat),
  `paylist_log.matched_id_pelanggan` **bigint** (DDL
  varchar topup belum diterapkan), applied_at timestamp,
  receipt_ref varchar(64) ada.
- Nol principal kandidat (paylist_notify/a10x tidak ada).
  Pool aktual: `warganet_stg`@`172.%` tanpa REQUIRE SSL,
  db_config container menunjuk host gateway + user itu.
  Akun lain: c2_maint_wg@172.%, paylist_deny_ro@172.21.0.2,
  paylist_stg@172.17.0.% (skema paylist_staging/shnet).
- Checkout: PAYLIST_MIDTRANS_ENV=production,
  PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0 (segar).
- Drain/hold eksternal aktual: UNKNOWN (tidak ada bukti
  route hold/drain dari probe ini; assertion gate-held
  bukan bukti drain).

## v2 staging deV2 (stbjkt)

- Container `deV2` 0.0.0.0:4600, checkout OFF segar
  (env production + CHECKOUT_ENABLED=0).
- DB: container `deV2-db-iso` mariadb:11.4 di
  172.20.0.5:3307 gateway — BUKAN 10.5.28 target v2
  produksi; identitas DB aktual deV2 (env override
  db_config) tidak diverifikasi tuntas read-only ini.
  Re-pin target v2 staging wajib sebelum apply; jangan
  fallback produksi.
- v2New produksi container 0.0.0.0:4660 tidak disentuh.

## Kesimpulan preflight

Baseline pra-DDL WG terkonfirmasi (bigint, nol
rutin/view/principal kandidat); checkout OFF kedua
staging; pool legacy lebar tanpa SSL; direct-origin
belum tertutup; drain/ingress/NAT UNKNOWN; target DB
v2 staging belum terpin persis. Semua itu prasyarat
rencana apply + GO owner, bukan dikerjakan diam-diam.
Rollback: park terverifikasi + recover-park containment
terbukti iso; DDL staging rollback = rencana terpisah
di staged-apply-plan.md (signed/pinned before/after
wajib saat GO).
