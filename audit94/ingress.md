# Audit94-D — Ingress hold eksternal (ISO)

Tanggal: 19 Des 2026 00:24 WIB. Produksi tidak disentuh: tidak ada SSH, tidak ada
request ke host produksi/staging, tidak ada kredensial dipakai. Seluruh uji
loopback lokal VM (127.0.0.1, port efemeral) dengan host/path sintetis `.iso`.

## Hasil

**PASS ISO 42/42, 0 fail** (dua run berurutan, exit 0 keduanya).
Topup: **UNKNOWN — NOT RUN** (lihat residual). Keseluruhan gerbang ingress
produksi tetap **belum terbukti**; bukti ini hanya membuktikan mekanisme hold
di isolasi, bukan inventaris rute aktual.

Berkas: `ingress-harness.py` (sha256 `da5af7d7…f3b8fe8`),
`ingress-run.log` (sha256 `13f1ba12…49ed6e`),
`ingress-iso-state/results.json` (sha256 `1b471f74…2aceb0a0f`).
Reproduksi: `python3 ingress-harness.py` di direktori ini.

## Model yang diuji

Origin sintetis (mutasi tercatat per Idempotency-Key, dedupe duplikat) di
belakang lapisan hold/proxy. Semantik hold: ingress mutating eksternal →
`503 + Retry-After: 60`, upaya tercatat di jurnal durabel (append + fsync),
origin nol mutasi. Resume me-replay jurnal berurutan; retry pengirim sesudah
503 ter-dedupe oleh Idempotency-Key sehingga efek tepat sekali. Rute mutating
sintetis: `/notify.php`, `/callback.php`, `/webhook.php`. Health GET tetap
jalan selama hold; path tak dikenal tidak diteruskan (404).

## Cakupan terbukti (42 cek)

- Baseline hold-OFF: notify diterapkan tepat sekali.
- Install: atomik (tmp+fsync+rename+fsync direktori), checksum SHA-256
  terverifikasi, re-install idempoten. Config korup → fail-closed (503,
  nol mutasi origin).
- Hold varian host (7/7 → 503): host utama, host fallback, host tak dikenal,
  IP literal, huruf kapital, trailing-dot, host:port. Hold tidak bergantung
  pada Host — varian apa pun tertahan.
- Hold varian path (12/12 → 503): normal, `//`, `/./`, `/x/../`, persen-encode
  (`%6eotify`), trailing-slash, kapital, query retry, fallback
  `/index.php?route=notify`, suffix `;jsessionid`, callback, webhook.
  Normalisasi path sebelum pencocokan, jadi varian tidak lolos.
- Metode PUT/PATCH/DELETE/GET pada path mutating semua tertahan (4/4).
- Direct origin: request langsung ke origin tanpa token proxy → 403, token
  salah → 403, nol efek. Bypass lapisan hold tidak mencapai mutasi.
- Nol mutasi origin selama seluruh fase hold (efek 1→1).
- Rollback penuh: config kembali byte-identical ke baseline, jurnal tertahan
  lestari (24 entri), rollback kedua idempoten, trafik mengalir lagi sesudah
  rollback. Siklus install→hold→rollback kedua juga PASS.
- Resume penuh: replay 24 entri berurutan; crash disimulasikan sesudah 5
  entri + restart proxy, resume lanjutan menyelesaikan 19 sisanya; efek
  tepat sekali per key (26 efek, 26 unik); retry pengirim pasca-resume
  ter-dedupe; resume kedua no-op; jurnal seluruhnya tertandai done.

## Residual / belum terbukti (jangan diklaim)

1. **Topup UNKNOWN — NOT RUN.** Rute/varian ingress topup tidak diinventaris
   dan tidak diuji atas instruksi tugas. Cakupan hold untuk topup tidak
   diklaim; ini tetap pemblokir sampai inventaris + uji topup ada.
2. Host/path aktual produksi (utama, fallback, tunnel/origin langsung) masih
   UNKNOWN — yang diuji varian sintetis `.iso`. Allowlist path mutating harus
   berasal dari inventaris rute aktual; path sah di luar allowlist akan kena
   404 pada model ini, jadi inventaris tidak lengkap = risiko putus layanan.
3. Direct-origin di produksi (Apache/PHP, port langsung, jalur tunnel) belum
   dibuktikan tertutup token/firewall seperti model ISO; perlu bukti di host
   aktual sebelum jendela.
4. Perilaku retry pengirim nyata (listener g57, callback Midtrans) terhadap
   503 belum dibuktikan; semantik 503+jurnal-replay vs ack-antre perlu
   diratifikasi owner/auditor, termasuk siapa menjalankan resume dan SLA-nya.
5. Install/rollback/resume di host produksi/staging aktual NOT RUN — hanya
   ISO. Tidak ada perubahan produksi, cron/rute tidak dijeda.

## Kesimpulan

Mekanisme hold eksternal (varian host/path/fallback/direct-origin) +
install/rollback/resume penuh **PASS di ISO 42/42**. Gerbang ingress produksi
tetap **FAIL/UNKNOWN** sampai inventaris rute aktual (termasuk topup),
penutupan direct-origin aktual, dan ratifikasi semantik resume terbukti.
NO-GO/HOLD tidak berubah oleh bukti ini.
