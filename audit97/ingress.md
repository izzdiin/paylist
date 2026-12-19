# Audit97-A — Provenance sinyal hold ingress (ISO)

Tanggal: 19 Des 2026. Produksi tidak disentuh: tidak ada SSH, tidak ada
request ke host produksi/staging, tidak ada kredensial dipakai, APK
tidak ditransplant. Seluruh uji loopback lokal VM (127.0.0.1, port
efemeral), host sintetis `.iso`. Model sintetis saja — jangan deploy
model ini, jangan transplant ke sender aktual.

Konteks: gap provenance re-audit audit96 (PR #8 `7860514291`).
`Hold._handle` jalur resume meneruskan header `X-Hold-Contract` dan
body hold upstream apa adanya; sender `classify` menganggap
503/header/body cocok sebagai bukti pre-forward, walau origin mungkin
sudah berefek. Sinyal hold harus hanya diterbitkan proxy sebelum
forwarding.

## Hasil

**PASS ISO 71/71, 0 FAIL** (dua run berurutan, exit 0 keduanya;
142 baris PASS, 0 FAIL di log). Angka itu termasuk 3 cek reproduksi
gap lama audit95 dan 2 cek reproduksi gap provenance audit96
(PASS = gap ter-reproduksi pada kode lama). Basis audit96 59/59 tetap
lulus di dalam harness ini; 12 cek baru audit97.
**Gerbang ingress produksi tetap BLOCKED** (provenance aktual, custody
sender nyata, topup NOT RUN). Bukti ini hanya model sintetis di
isolasi; bukan izin deploy, NO-GO/HOLD tidak berubah.

Berkas: `ingress-harness.py` (sha256 `e447e2a5…72aff`),
`ingress-run.log` (dua run aktual, sha256 `f9e0364e…595d`),
`repro97-old-hold.log` (reproduksi sebelum patch, sha256
`a7ddaa26…57bdb`), `ingress-iso-state/results.json` (sha256
`438690cb…ab9bd3c`). Reproduksi: `python3 ingress-harness.py` di
direktori ini.

## Reproduksi gap dulu (Hold lama audit96, sebelum patch)

Upstream sintetis mencatat efek lalu membalas 503 dengan header
`X-Hold-Contract: ingress-hold-v1`, `Retry-After: 60`, dan body
persis `{"forwarded":false,"hold":"ingress-hold-v1"}`. Dijalankan
pada salinan harness audit96 yang belum dipatch (hanya mode FI origin
ditambah), log `repro97-old-hold.log`:

- Pass 1: `pending, hold_verified, attempts=1, efek=1, forwarded=1` —
  sender mengira pre-forward padahal origin sudah berefek.
- Pass 2 (upstream normal): `acked, attempts=2, efek=2, forwarded=2` —
  **efek ganda ter-reproduksi**, persis temuan auditor.

Reproduksi yang sama tertanam di harness final sebagai
`LegacyHold96` (jalur forwarded audit96 apa adanya, origin terpisah)
agar bisa diulang: 2/2 PASS reproduksi.

## Patch minimal (jalur forwarded saja)

Di `Hold._handle`, sesudah dispatch ke upstream:

- Header `X-Hold-Contract` dan `Retry-After` upstream **di-strip**
  (allowlist forwarded kini hanya `X-Ack-Contract`).
- Respons upstream **503 apa pun, atau body persis kontrak hold**,
  dinormalisasi jadi `502 upstream-ambiguous` non-hold — sama seperti
  jalur upstream ambigu transport yang sudah ada. Proxy tidak pernah
  menerbitkan/meneruskan sinyal hold sesudah dispatch.
- Jalur hold sejati (`_hold`, sebelum forwarding) tidak berubah:
  tetap satu-satunya penerbit 503 kontrak persis.

Konsekuensi yang disengaja: 503 upstream yang sebenarnya pre-efek pun
masuk `manual_review`, karena sesudah dispatch proxy tidak bisa
membuktikan origin belum berefek. Harga konservatif itu event
menunggu manusia, bukan duplikat. Dua ekspektasi lama S5 diperbarui
mengikuti perilaku ini: reason sender untuk 503 upstream berubah
`hold_unverified` → `http_5xx_non_hold` (tetap `manual_review`,
tetap nol resend); bukan pelemahan cek.

`X-Ack-Contract` dipertimbangkan dan **sengaja tetap diteruskan**:
ack durabel memang berasal dari upstream sesudah efek, men-strip-nya
memutus jalur ack yang sah (kontrol positif di bawah membuktikan ack
tetap bekerja). Ack palsu tanpa efek adalah pelanggaran kontrak
origin yang tidak bisa dibedakan proxy dari ack sah — itu residual
provenance/auth, bukan sesuatu yang bisa dinormalisasi di jalur ini
tanpa protokol baru.

Tidak ada protokol/arsitektur baru, tidak ada perubahan sender
`classify`, custody, atau kontrak hold/ack.

## Cek baru audit97 (12/12)

- Reproduksi `LegacyHold96` 2/2 (di atas).
- FI utama upstream efek → 503 hold persis, lewat Hold terkoreksi:
  `manual_review http_5xx_non_hold` ber-owner/SLA/reason, bukan
  `pending`, attempts=1, efek tepat 1x, forwarded bertambah 1;
  pass berikut tidak resend (attempts beku, efek tetap 1x,
  forwarded tidak bergerak).
- FI upstream 503 hold persis **tanpa** efek: tetap `manual_review`
  (ambigu sesudah dispatch), nol efek, tidak dikirim ulang.
- Normalisasi di kawat 3/3 varian (kontrak persis+efek, header
  saja+efek, body saja+efek): respons `502 upstream-ambiguous`,
  `X-Hold-Contract` dan `Retry-After` absen, bukan hold terverifikasi.
- Kontrol positif hold sejati pre-forward: `pending hold_verified`
  attempts=1, nol efek, nol forward; resume fail-closed → `acked`
  ack-durable terverifikasi attempts=2, efek tepat 1x; pass sesudah
  ack no-op.

Seluruh 59 cek audit96 (reproduksi lama, hold-only, response-loss,
ack non-durable, ambigu, restart, attempt cap, nol duplikat/hilang)
tetap PASS di run yang sama. Akhir run: 20 enqueue tercatat semua
(5 `acked`, 15 `manual_review` — komposisi FI, bukan KPI), tiap
payload efek ≤1x di origin terkoreksi, legacy nol efek, nol
capture/jurnal. Duplikat satu-satunya adalah reproduksi
`LegacyHold96` di origin terpisah yang memang ditujukan membuktikan
gap lama.

## Residual / BLOCKED (jangan diklaim)

1. **Provenance aktual belum terbukti.** Yang diperbaiki hanya
   provenance di dalam model: proxy tidak lagi meneruskan sinyal hold
   upstream. Siapa yang sebenarnya boleh menerbitkan hold/ack di
   jalur aktual, autentikasi proxy↔origin↔sender, TLS, dan apakah
   ada jalur direct-origin yang melewati proxy: NOT RUN, belum
   dirancang apalagi terbukti. Header+body persis tetap bukan bukti
   identitas penerbit; ack palsu dari origin (di atas) termasuk
   residual ini.
2. **Custody sender nyata BLOCKED.** Belum ada bukti listener g57 dan
   callback Midtrans menyimpan event durabel sebelum kirim,
   single-flight, kunci stabil, retry hanya pada hold terverifikasi,
   ack hanya pada ack durabel, bertahan restart, dan berhenti pada
   batas teratifikasi. Kontrak hold/ack aktual sender nyata belum
   ada/terbukti; model ini jangan ditransplant ke APK.
3. **Topup UNKNOWN — NOT RUN.** Eksklusi topup dari ingress tidak
   diinventaris dan tidak diuji.
4. Host/path/rute aktual, drain in-flight sebelum barrier hold, dan
   resume aman di host aktual: NOT RUN, hanya ISO. Owner/SLA/reason
   `manual_review` dan nilai cap/backoff/Retry-After sintetis;
   prosedur rekonsiliasi nyata belum diratifikasi.

## Kesimpulan

Gap provenance ter-reproduksi pada Hold lama audit96 (upstream
berefek → 503 hold persis diteruskan → `pending` → efek 2x), dan
patch minimal jalur forwarded — strip `X-Hold-Contract`/`Retry-After`
upstream, normalisasi 503/body-hold upstream jadi 502 non-hold,
sinyal hold hanya dari proxy sebelum forwarding — membuat FI yang
sama berakhir `manual_review` tanpa resend dan efek tepat 1x,
sementara hold sejati pre-forward tetap `pending` lalu ack durabel
tepat 1x. **PASS di ISO 71/71**, nol duplikat di jalur terkoreksi,
nol event hilang. Gerbang ingress produksi tetap **BLOCKED** sampai
provenance aktual/TLS/auth, custody sender nyata per pengirim, dan
inventaris rute termasuk topup terverifikasi.
