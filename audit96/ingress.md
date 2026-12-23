# Audit96-A — Koreksi model sender ingress: response-loss & ack durabel (ISO)

Tanggal: 19 Des 2026. Produksi tidak disentuh: tidak ada SSH, tidak ada
request ke host produksi/staging, tidak ada kredensial dipakai. Seluruh
uji loopback lokal VM (127.0.0.1, port efemeral), host/path sintetis
`.iso`. Model sintetis saja — **jangan transplant ke APK/sender aktual**
sebelum kontrak aktual terbukti.

Konteks: gap B re-audit audit95 (PR #8 `7860310671`):
`sender_deliver` audit95 memperlakukan semua non-200/OSError sebagai
`pending` (response-loss sesudah efek → kirim ulang → efek ganda) dan
semua 200 sebagai ack tanpa cek durabilitas aplikasi.

## Hasil

**PASS ISO 59/59, 0 FAIL** (dua run berurutan, exit 0 keduanya;
118 baris PASS, 0 FAIL di log). Angka itu termasuk 3 cek reproduksi gap
lama (PASS = gap ter-reproduksi pada kode lama).
**Gerbang ingress produksi tetap BLOCKED** (custody sender nyata belum
terbukti, topup NOT RUN). Bukti ini hanya model sintetis di isolasi;
bukan izin deploy, bukan bukti rute/custody aktual, NO-GO/HOLD tidak
berubah.

Berkas: `ingress-harness.py` (sha256 `67a26428…e4e81`),
`ingress-run.log` (dua run aktual, sha256 `60f9a7eb…9328`),
`ingress-iso-state/results.json` (sha256 `8f5f97b7…7181`).
Reproduksi: `python3 ingress-harness.py` di direktori ini.

## Reproduksi gap dulu (kode lama audit95)

Logika klasifikasi lama disalin apa adanya ke `old_sender_deliver`
(OSError → status 0; non-200 → `pending`; 200 apa pun → `acked`),
origin loopback mencatat efek lalu memutus koneksi tanpa respons:

- Pass 1 commit→respons hilang: `pending, attempts=1, efek=1`.
- Pass 2: `acked, attempts=2, efek=2` — **duplikat ter-reproduksi**.
- 200 non-durable (`ok`, tanpa efek durabel): tetap `acked` — gap ack
  ter-reproduksi.

## Model terkoreksi

Klasifikasi respons sender sintetis hanya punya dua jalur non-manual:

- **Retry `pending` hanya untuk 503 hold terverifikasi**: status 503 +
  header `X-Hold-Contract: ingress-hold-v1` persis + body persis
  `{"forwarded":false,"hold":"ingress-hold-v1"}` (+ `Retry-After: 60`
  dari lapisan hold). Itu satu-satunya bukti pre-forward dalam model.
- **Ack hanya untuk 200 durabel terverifikasi**: header
  `X-Ack-Contract: durable-ack-v1` persis + body JSON persis
  `{"ack":"durable-ack-v1","durable":true,"event_id":"<id cocok>"}`.
- **Selain itu `manual_review` durabel, tidak blind resend**: timeout/
  OSError/`HTTPException` sesudah dispatch (`transport_ambiguous`),
  5xx non-hold (`http_5xx_non_hold`, termasuk 502 upstream-ambigu dari
  lapisan hold), 503 tak terverifikasi (`hold_unverified`), 200
  non-durable (`ack_non_durable`), respons tak dikenal
  (`unknown_response`). Setiap `manual_review` mencatat owner
  (`operator-rekonsiliasi-iso`), SLA (24 jam, sintetis), dan reason di
  antrean SQLite `synchronous=FULL`.
- **Restart**: `sending` → `manual_review` (`restart_sending`);
  `pending` hold terverifikasi tetap retryable; `manual_review` beku
  (attempts tidak bergerak, tidak dikirim ulang pass otomatis mana pun).
  Attempt cap 50 → `manual_review` (`attempt_cap`).
- OSError yang sebenarnya pre-dispatch pun masuk `manual_review`:
  sender tidak bisa membuktikan pre-dispatch, jadi fail-closed. Harga
  konservatif itu event menunggu manusia, bukan hilang/duplikat.
- Hold-only inti audit95 dipertahankan ringkas: body tidak dibaca/
  disimpan/dijurnal/direplay (state hold hanya `config.json`, canary
  absen), resume hanya ke fail-closed + authority sah, legacy ditolak
  operator- dan proxy-side (tamper/korup tetap hold terverifikasi).
  Origin tanpa dedupe: duplikat akan terlihat sebagai efek ganda.

## Cakupan terbukti (59 cek)

- Reproduksi lama 3/3 (di atas).
- Hold terverifikasi: varian host 4/4, path 6/6 (`//`, `/x/../`,
  persen-encode, kapital, `/index.php?route=notify`, callback), metode
  PUT/DELETE/GET 3/3 → 503 kontrak persis; health 200; path tak dikenal
  404 tidak diteruskan; direct origin tanpa token/authority 403 nol
  efek; nol forward/efek/capture/jurnal selama hold.
- 503 terverifikasi pre-forward: 2 item `pending` dua pass (attempts
  1→2, nol efek), resume legacy ditolak (config utuh), tamper legacy
  dan config korup tetap hold, resume fail-closed → 2 `acked` tepat
  1x tiap item, pass berikut no-op, request langsung tertahan tidak
  muncul di origin (nol replay).
- FI commit→respons hilang via hold (origin commit lalu putus, lapisan
  hold balas 502 non-hold): `manual_review` owner/SLA/reason, efek
  tepat 1x, pass berikut tidak resend (attempts beku).
- FI transport langsung ke origin fault loopback: OSError sesudah
  dispatch dan timeout (client 1 dtk, origin tidur 2,5 dtk sesudah
  efek) → `manual_review transport_ambiguous`, efek 1x, nol resend.
- FI 200 non-durable 3 varian (body `ok`; `durable:false`; event_id
  salah): semua `manual_review ack_non_durable`, nol resend, efek
  0/0/1x, payload event utuh di antrean.
- Ambigu lain: 503 tanpa header kontrak, 503 header benar body salah,
  500 sesudah efek, 201 tak dikenal → `manual_review` dengan reason
  masing-masing, bukan `pending`, nol blind resend.
- Restart: crash sebelum POST (rc=43) dan crash sesudah ack
  terverifikasi sebelum tercatat (rc=42, efek 1x) → `sending` →
  `manual_review restart_sending`, nol resend; pending hold bertahan
  restart, retry lagi, lalu resume → `acked` tepat 1x; snapshot
  `manual_review` beku sepanjang restart+resume; attempt cap →
  `manual_review`, tidak dikirim.
- Akhir: nol duplikat efek (tiap payload ≤1x di semua origin), nol
  event hilang (16 enqueue tercatat semua, payload utuh; 3 `acked`,
  13 `manual_review` — komposisi FI, bukan KPI), semua
  `manual_review` ber-owner/SLA/reason, legacy nol efek.

## Residual / BLOCKED (jangan diklaim)

1. **Custody sender nyata BLOCKED.** Yang terbukti hanya sender
   sintetis berantrean durabel. Belum ada bukti listener g57 dan
   callback Midtrans menyimpan event durabel sebelum kirim, me-retry
   hanya pada hold terverifikasi, meng-ack hanya pada ack durabel,
   bertahan restart, dan berhenti pada batas teratifikasi. Kontrak
   hold/ack aktual sender nyata belum ada/terbukti.
2. **Topup UNKNOWN — NOT RUN.** Eksklusi topup dari ingress tidak
   diinventaris dan tidak diuji.
3. Kontrak hold/ack di sini sintetis dan **belum terautentikasi**:
   header+body persis adalah provenance model, bukan bukti siapa
   menerbitkannya. Upstream yang mengembalikan kontrak persis sesudah
   forward akan dipercaya model ini. Provenance aktual (jalur, TLS,
   penandatanganan, siapa boleh menerbitkan hold/ack) belum dirancang
   apalagi terbukti.
4. Owner/SLA/reason `manual_review` sintetis; prosedur rekonsiliasi
   nyata (siapa memeriksa, bukti melepas/membatalkan, SLA) belum
   diratifikasi. Tanpa itu ambigu menumpuk menggantung — model ini
   memilih menggantung daripada duplikat/hilang.
5. Host/path/rute aktual, direct-origin, drain in-flight sebelum
   barrier hold, dan resume aman di host aktual: NOT RUN, hanya ISO.
   Nilai cap/backoff/Retry-After/SLA sintetis.

## Kesimpulan

Gap response-loss dan ack non-durable ter-reproduksi pada kode lama
(efek 2x; ack tanpa durabilitas), dan model terkoreksi — retry hanya
pada 503 hold terverifikasi, ack hanya pada ack durabel terverifikasi,
ambigu ke `manual_review` ber-owner/SLA tanpa blind resend, restart
fail-closed — **PASS di ISO 59/59** dengan nol duplikat efek dan nol
event hilang. Gerbang ingress produksi tetap **BLOCKED** sampai
custody/kontrak sender nyata per pengirim terverifikasi dan inventaris
rute termasuk topup ada.
