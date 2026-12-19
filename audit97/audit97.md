# Audit97 — provenance hold ingress + preflight read-only D2 (staging)

Atas re-audit audit96 PR #8 7860514291 / PR #7 7860516021
(NO-GO / RELEASE HOLD / release OFF). Baseline audit96
`eb3c4d0be6ddff676b322326e17143c97a625b45` dibekukan; backup audit96
diterima sempit auditor, tidak diubah. Produksi tidak dimutasi,
model sintetis tidak ditransplant ke APK/sender aktual, tanpa
merge/pilot/deploy/capture/replay/kirim live/charge.

## A — Provenance hold: PASS iso 71/71, 0 FAIL

Gap direproduksi dulu pada Hold lama audit96: upstream mencatat efek
lalu balas 503 hold persis → pass1 `pending/hold_verified,
attempts=1, efek=1`, pass2 `acked, attempts=2, efek=2` (efek ganda,
`repro97-old-hold.log`, tertanam ulang sebagai `LegacyHold96` 2/2).

Patch minimal jalur forwarded `Hold._handle` saja: strip
`X-Hold-Contract` + `Retry-After` upstream (allowlist forwarded kini
hanya `X-Ack-Contract`); respons upstream 503 apa pun atau body
persis kontrak hold dinormalisasi jadi `502 upstream-ambiguous`
non-hold. Sinyal hold hanya diterbitkan proxy sebelum forwarding;
jalur hold dan sender `classify` tidak berubah, tidak ada protokol
baru. Konsekuensi disengaja: 503 upstream pre-efek pun
`manual_review` (proxy tak bisa membuktikan pre-forward sesudah
dispatch).

Cek baru 12/12: FI upstream-efek→503 persis = `manual_review
http_5xx_non_hold` owner/SLA, efek 1x, pass berikut tanpa resend;
503 persis tanpa efek tetap manual_review nol efek; normalisasi kawat
3 varian (persis/header-saja/body-saja, semua +efek) = 502 tanpa
header hold/Retry-After; kontrol positif hold sejati pre-forward
`pending hold_verified` nol efek/forward → resume → ack durabel
tepat 1x → no-op. Basis audit96 59/59 tetap lulus di harness yang
sama; total 71/71 dua run exit 0, verifikasi koordinator rerun
71/71 rc=0. Akhir 20 enqueue utuh, nol duplikat jalur terkoreksi,
nol capture/jurnal.

X-Ack palsu sengaja tidak di-strip: ack memang berasal dari upstream
sesudah efek; ack palsu tanpa efek tak bisa dibedakan proxy —
residual provenance/auth.

Residual: provenance aktual/TLS/auth + direct-origin NOT RUN,
custody sender nyata g57/Midtrans BLOCKED, topup UNKNOWN NOT RUN,
rute/drain/resume host aktual NOT RUN.

## B — Preflight read-only D2: inventaris aktual 19 Des 11:06–11:11 WIB

Hanya SSH read-only + query `SELECT/SHOW`; tanpa mutasi, tanpa curl
endpoint, tanpa secret dicetak. Detail tabel verified/unknown di
`preflight.md`.

Verified: heartbeat g57 hidup kedua billing (terakhir 11:09:08 WIB);
selisih 4 vs 3 rute terjelaskan — v2New ±8 hb/jam (2 rute), warganet
±4 hb/jam (1 rute), rute ke-4 myBCA ke `catat.php` heartbeat-nya
di-ack tanpa dicatat (`catat_uang` v2 94 baris terakhir 17 Des,
warganet 93 baris terakhir 18 Des). Containment B ON kedua billing;
release authority/flag tidak ada di prod (konsisten release OFF);
checkpoint/marker/trigger/hold/drain belum ada di prod; collation
`utf8mb4_general_ci` case-insensitive v2/deV2/warganet; user aplikasi
ALL PRIVILEGES skemanya, `paylist_migrator_wg` terbatas. Prod tanpa
flag `PAYLIST_MIDTRANS_*`, `isProduction=true` hardcoded; checkout
OFF hanya staging deV2. Topup v2New mati (stub pensiun mitra);
topup warganet hidup lewat jalur `payment` layanan `TopUp-Saldo`,
bukan rute Paylist terpisah. Kontainer prod listen `0.0.0.0`
(4660/3100, MariaDB 3306), vhost tanpa ServerName.

Unknown/blocked: custody fisik g57 (versi app/antrean/battery
optimisation/akses notifikasi/durabilitas sender), custody Midtrans
dashboard/keys/URL notifikasi, pemetaan rute per-HP, direct-origin
efektif dari luar tunnel (tidak di-probe), drain, provisi
marker/checkpoint/principal, topup NOT RUN.

## Status

NO-GO / RELEASE HOLD, release OFF. Minta re-audit. Tanpa merge,
pilot, deploy, DDL produksi, capture, replay, kirim live, charge.
