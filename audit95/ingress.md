# Audit95-B — Ingress hold-only 503 tanpa replay (ISO)

Tanggal: 19 Des 2026. Produksi tidak disentuh: tidak ada SSH, tidak ada request
ke host produksi/staging, tidak ada kredensial dipakai. Seluruh uji loopback
lokal VM (127.0.0.1, port efemeral), host/path sintetis `.iso`.

Konteks: re-audit audit94 (PR #8 `7848469312`) melarang deploy model proxy
jurnal+replay 503 audit94 — Idempotency-Key sintetis bukan dedupe finansial,
rollback ke baseline legacy tidak aman. Komponen ini menggantinya dengan
hold-only 503 + custody sender durabel + recovery terbatas.

## Hasil

**PASS ISO 60/60, 0 fail** (dua run berurutan, exit 0 keduanya;
held=42, forwarded=10 per run).
**Gerbang ingress produksi: BLOCKED.** Custody sender nyata belum terbukti
(lihat residual 1) dan topup **UNKNOWN — NOT RUN** (eksklusi topup tidak
terbukti). Bukti ini hanya membuktikan model hold-only + custody sender
sintetis di isolasi; bukan izin deploy, bukan bukti rute/custody aktual.

Berkas: `ingress-harness.py` (sha256 `efce80fa…be42`),
`ingress-run.log` (dua run, sha256 `32ab8055…302`),
`ingress-iso-state/results.json` (sha256 `cab42221…c9`).
Reproduksi: `python3 ingress-harness.py` di direktori ini.

## Model yang diuji

- **Hold-only:** request mutating eksternal → `503 + Retry-After: 60`.
  Body tidak dibaca, tidak disimpan, tidak dijurnal, tidak di-replay.
  State lapisan hold hanya `config.json` (install atomik tmp+fsync+rename+
  fsync direktori, idempoten). Nol capture, nol live dispatch selama hold.
- **Custody di sender:** antrean durabel sender sintetis (SQLite
  `synchronous=FULL`, proses terpisah). 503 → item tetap `pending`, retry
  terbatas (cap attempts 50 → karantina `manual_review`).
- **Resume hanya ke pohon fail-closed terverifikasi** (target `failclosed` +
  authority cocok). Resume/rollback ke legacy ditolak operator-side dan
  proxy-side (config ditamper ke legacy tetap 503); config korup → 503
  fail-closed. Tidak ada jalur kembali ke baseline legacy.
- **Recovery terbatas, nol replay otomatis:** item `sending` saat crash =
  ambigu → `manual_review`, tidak dikirim ulang. Origin fail-closed
  menerapkan setiap request yang sampai (tanpa dedupe Idempotency-Key),
  jadi duplikat akan terlihat sebagai efek ganda. Tepat-sekali hanya
  diklaim untuk jalur pending/acked teramati; ambigu butuh rekonsiliasi
  manual.
- Rute mutating sintetis: `/notify.php`, `/callback.php`, `/webhook.php`.
  Health GET tetap 200; path tak dikenal 404 tidak diteruskan.

## Cakupan terbukti (60 cek)

- Hold varian host 7/7 → 503 (utama, fallback, tak dikenal, IP literal,
  kapital, trailing-dot, host:port); varian path 12/12 → 503 (`//`, `/./`,
  `/x/../`, persen-encode, trailing-slash, kapital, query retry, fallback
  `/index.php?route=notify`, suffix `;jsessionid`, callback, webhook);
  metode PUT/PATCH/DELETE/GET 4/4 → 503. Semua dengan `Retry-After: 60`
  pada varian host.
- Direct origin: tanpa token proxy → 403 (fail-closed dan legacy), token
  salah → 403, token benar tanpa authority ke fail-closed → 403 nol efek.
- Nol mutasi origin dan nol forward selama seluruh fase hold.
- Nol jurnal/capture: state hold hanya `config.json` sebelum dan sesudah
  resume; canary payload unik (`CANARY95-*`) absen dari seluruh file state
  hold pada kedua pemindaian.
- Custody sender: 6 item di-enqueue proses terpisah; deliver selama hold →
  6 tetap pending, nol acked, nol efek; sender di-`kill -9` di tengah masa
  hold → antrean utuh 6 pending, payload utuh, attempts di bawah cap.
- Resume: ke legacy DITOLAK (config byte-utuh, tetap 503); authority salah
  DITOLAK; config tamper `target=legacy` → proxy tetap 503, legacy nol
  efek; config korup → 503; resume fail-closed + authority sah diterima.
- Sesudah resume: 6 acked, efek fail-closed tepat 6 unik; request langsung
  yang tertahan selama hold (tidak masuk antrean sender) TIDAK muncul di
  origin — nol replay terbukti; legacy tetap nol efek; pass deliver kedua
  no-op; item baru pasca-resume tepat sekali (total 7).
- Ambigu sesudah efek: crash sender sesudah respons 200 sebelum ack
  tercatat (rc=42) → recovery `manual_review`, tidak dikirim ulang pada dua
  pass berikut, attempts beku, efek tetap tepat 1 (total 8).
- Ambigu konservatif: crash sesudah tandai `sending` sebelum POST (rc=43)
  → `manual_review`, nol efek, nol resend otomatis. Harga fail-closed:
  item yang sebenarnya belum terkirim pun menunggu manusia.
- Siklus hold kedua: 2 item bertahan pending selama hold, resume kedua ke
  fail-closed → tepat sekali masing-masing (total 10).
- Attempt cap: item pada cap → karantina `manual_review`, tidak dikirim
  meski resume aktif.
- Forwarded total 10 = hanya request live pasca-resume (6+1+1 ambigu+2);
  legacy nol efek di seluruh run.

## Residual / BLOCKED (jangan diklaim)

1. **Custody sender nyata BLOCKED — belum terbukti.** Yang terbukti hanya
   sender sintetis yang memang dibangun berantrean durabel. Belum ada bukti
   listener g57 dan callback Midtrans (a) menyimpan event secara durabel
   sebelum kirim, (b) me-retry sesudah 503 dengan custody yang sama,
   (c) bertahan restart/crash selama hold, (d) berhenti me-retry pada
   batas yang diratifikasi. Konsekuensi hold-only: event dari sender tanpa
   custody durabel HILANG saat 503 (tidak ada jurnal penyelamat — itu
   memang yang dilarang re-audit). Deploy hold sebelum custody per sender
   terverifikasi = risiko kehilangan event finansial. Ini pemblokir utama.
2. **Topup UNKNOWN — NOT RUN.** Eksklusi topup dari ingress tidak terbukti;
   rute/varian topup tidak diinventaris dan tidak diuji. Cakupan hold untuk
   topup tidak diklaim.
3. Host/path/rute aktual produksi (utama, fallback, tunnel, direct-origin
   Apache/PHP/port langsung) masih UNKNOWN — yang diuji varian sintetis
   `.iso`, direct-origin model token. Allowlist path mutating harus dari
   inventaris rute aktual; path sah di luar allowlist kena 404 pada model
   ini (risiko putus layanan bila inventaris tidak lengkap).
4. Mekanisme authority fail-closed di sini sintetis (token+sha256). Pohon
   fail-closed aktual, cara verifikasi authority-nya, dan siapa menjalankan
   resume + SLA-nya belum diratifikasi owner/auditor.
5. Prosedur rekonsiliasi `manual_review` (ambigu + cap) belum ada: siapa
   memeriksa, bukti apa untuk melepas/membatalkan, SLA. Tanpa itu ambigu
   menumpuk sebagai event finansial menggantung.
6. Nilai cap attempts/backoff/Retry-After sintetis; batas durasi hold aman
   terhadap retry sender nyata (termasuk jendela retry Midtrans) belum
   diukur.
7. Install/resume di host produksi/staging aktual NOT RUN — hanya ISO.
   Cron/rute tidak dijeda, nol mutasi produksi.

## Kesimpulan

Model hold-only 503 (nol jurnal, nol replay, nol capture, nol live dispatch)
+ custody sender durabel sintetis + resume hanya ke fail-closed + recovery
terbatas ambigu-ke-manual **PASS di ISO 60/60**. Gerbang ingress produksi
tetap **BLOCKED** sampai custody sender nyata per pengirim terverifikasi,
inventaris rute aktual termasuk topup ada, dan prosedur resume/rekonsiliasi
diratifikasi. NO-GO/HOLD tidak berubah oleh bukti ini.
