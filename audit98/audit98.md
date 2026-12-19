# Audit98 — D2 read-only lanjutan + kesiapan D1 + checklist gerbang (staging)

Atas re-audit audit97 PR #8 7860676010 / PR #7 7860677583
(ACCEPT provenance fix ISO / NO-GO / RELEASE HOLD, release OFF).
Model sintetis dibekukan, tidak ada fitur/audit model baru.
Produksi tidak dimutasi: hanya SSH read-only, SELECT/SHOW,
agregat, dan iso lokal. Tanpa merge/pilot/deploy/provisi/
capture/replay/kirim live/charge. SHA kandidat persis
`d8539e730e26a1afb679cba6dc826c5faa299452` (audit97).

## A — D2 read-only lanjutan (detail `d2.md`)

Probe 19 Des 2026 11:17–11:24 WIB.

- Firewall/tunnel: tidak ada firewall host membatasi sumber
  port billing/DB di stbjkt/laptopgrt (INPUT ACCEPT, ufw absen,
  DOCKER-USER kosong); tunnel mode token, ingress efektif di
  dashboard. UNKNOWN ingress dashboard + NAT router.
- Grants prod lebar level-database host `%`, nol grant
  tabel/kolom, nol REQUIRE SSL, nol trigger prod.
- Marker existing: nol baris marker/handoff/checkpoint pada
  13 pola dedupe/note/payload (v2 6.749, warganet 4.249 baris);
  kolom log prod belum lengkap, trigger kandidat belum bisa
  dipasang apa adanya.
- Topup warganet blocker material terbukti: eksklusi tidak
  ada, jalur payment/TopUp-Saldo bersama, 12 topup PAID
  berkode + 2 UNPAID berkode kandidat aktif. Butuh keputusan
  owner cakupan topup atau eksklusi digerbang + bukti staging.
- Checkout OFF hanya staging; checkout legacy produksi hidup
  hardcoded isProduction, dipisahkan dari release Paylist.
  Custody dashboard Midtrans UNKNOWN.
- MariaDB 10.5.28 iso targeted: trigger marker audit95
  PASS 62/0 (`iso105-run.log`), grant principal apply OK
  atas stub, cleanup sisa 0.

## B — Kesiapan backup standby D1: BLOCK (detail `d1-backup.md`)

Integrasi standby tidak dijalankan, nol mutasi, persetujuan
ulang tidak diminta. Prasyarat gagal persis: backend crypt
Google Drive tanpa object-lock/versioning terekspos,
publisher eksklusif/immutability tidak terbukti; dump aktual
streaming nama tetap tanpa flock/baseline/sidecar/marker
(gagal 04:30 hari ini, artefak parsial tanpa marker);
permission stage privat belum ada; validator belum terpasang
dan retensi purge tanpa validasi marker. Publish teramati
dan restore iso NOT RUN. Arsip lama lestari.

## C — Checklist gerbang MVP satu SHA (detail `checklist.md`)

20 gerbang PASS/BLOCKED/UNKNOWN dengan bukti, pemilik
keputusan, langkah berikut. PASS hanya scope iso/staging.
BLOCKED antara lain D1, custody g57, eksklusi topup,
ingress aktual/direct-origin/drain, provisi sink/principal,
merge/deploy/pilot/jendela.

Status keseluruhan NO-GO / RELEASE HOLD, release OFF.
Minta re-audit.
