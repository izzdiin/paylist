# Audit109 — PHP runtime config + composed CLI smoke + raw fingerprint, minta re-audit

Menjawab re-audit audit108 PR #8 7878617790 / PR #7 7878619519.
Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi; staging live tidak dimutasi (read-only
schema/metadata + iso disposable). Rotasi kredensial staging
Warganet (GO1) diambil alih owner, tidak dikerjakan agent dan
tidak diklaim selesai. Cutover config (GO2) dan staging apply
(GO3) belum diotorisasi/dijalankan.

## A. Config PHP runtime aktual (a-config/)
- Lokal probe+statis **PASS=34 FAIL=0**; image persis deV2
  PHP 8.4.27 arm64 disposable **PASS=4 FAIL=0** (php -l,
  missing/wrong-target CLI rc=1 generik); iso MariaDB 11.4.14
  persis + PHP 8.4.28 **PASS=37 FAIL=0 NOTRUN=0**.
- CLI failure exit(1)+STDERR generik, web 503, tanpa die(string).
  Install map konsisten env_loader.php/db_config.php, require
  __DIR__ persis. Dua fase: phase1 containment legacy dev2_stg
  (plaintext hanya pengecualian eksplisit fase ini), phase2 final
  dedicated notify/worker/cli/web require-verify saja,
  legacy/plaintext ditolak pre-connect. Rollback fail-closed.
- Probe --format eksplisit, hanya literal disetujui/redacted +
  boolean; secret sintetis format-valid teredaksi.
- Negatif missing/unreadable/malformed/wrong-target/silang-fase
  nol-connect; bad-CA/wrong-password/identity/cert/DB-down
  ditolak tepat 1 attempt tanpa retry/fallback.
- Temuan: alias CURRENT_USER() audit108 syntax error MariaDB,
  diperbaiki. NOT RUN: cutover aktual, TLS staging aktual,
  smoke aplikasi terpasang, valid-connect image 8.4.27 arm64.

## B. Composed smoke CLI (b-composed/)
**PASS=63 FAIL=0** (runner 48/0 + harness 15/0), run3 final;
run1 60/3 dan run2 gagal start tercatat.
- Disposable WG 11.8.9 + deV2 11.4.14, skema aktual 74 trigger
  tiap billing, DDL terpasang 76 trigger, wrapper final
  provision-a108, config final restricted notify/authority/web
  terpisah. Kandidat fail-closed leg A tidak dipakai di sini
  (pin legacy bertentangan principal final) — tidak diklaim.
- CLI operator release aktual WG+deV2 bukan writer SQL:
  PAID, ledger tepat 1, poin 7→17, masa 5→35; duplikat
  pasca-release ACK 200 tepat 1 baris nol efek kedua; retry
  CLI idempoten; outbox attempts 0/0.
- Unlock-verification-loss targeted DB nyata: recover-park
  terverifikasi, postcondition locked 12/12, aktivasi ulang
  sukses. Bukan bukti kegagalan jaringan nyata.
- Merchant EXPIRED deadline hilang: route_hold eksplisit,
  duplikat tepat 1, antrean operator terlihat, ledger 0.
  Registry tidak diklaim.

## C. Raw fingerprint + trigger behavioral (c-fingerprint/)
Run5 **PASS=132 FAIL=0 NOT_RUN=0**; run1–4 gagal tercatat.
- Pin raw literal staging before/after identik byte, query
  metadata sama tanpa normalisasi lossy (klaim normalisasi
  audit108 dibuang). Import polos 72/74; beda 2 trigger
  callback karena --skip-comments; import --comments
  **74/74 identik raw staging**.
- Behavioral original vs import 36/36 outcome+SIGNAL identik
  SQL_MODE staging; DDL rendered dipin sebelum mutasi
  disposable; 74 trigger asli identik raw melintasi DDL.

## Keputusan tersisa
GO1 rotasi WG: owner ambil alih, status belum terverifikasi
agent. GO2 cutover config: butuh hold/drain terverifikasi +
keputusan TLS/plaintext fase1 + GO eksplisit. GO3 staging
apply: fakta owner #10–12/16, worker OFF/manual, hold/drain
aktual, render+pin ulang staging persis (--comments), backup
data+config sesudah drain, lalu GO eksplisit terpisah.
Backup tidak diubah; cron owner policy tetap, publish STOP
hanya agent. Tanpa merge/pilot/produksi/capture/replay/live
charge/dispatch/checkout/release.
