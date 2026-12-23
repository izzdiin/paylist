# Audit117-B — Exit checklist GO2 (ringkas)

Status **NO-GO / RELEASE HOLD**. `release_enabled=false`, checkout OFF,
worker OFF/manual. Leg ini checklist saja: nol mutasi/publish/posting,
nol otorisasi eksekusi. Basis: re-audit audit116
`review-7980873771.txt`, audit115-C `c-go-request.md`, audit113-B
`b-holddrain.md`.

## Kandidat beku (audit116, diterima scope iso)

- Commit `67daf33b`; composed 71 berkas, manifest digest
  `be0ad5f2faea23bd0ca22641b4646f1a24ad20cf69df73b1d95e26c9bdc05843`;
  installed-tree 48 berkas
  `14b0433b5edd7f5e1d5a85d93c1931d24ba958a8818ee573bf03f5207eb9567b`;
  entri audit 85/85
  `a33352ccf644ecfe8f18dba04c5b41054e91d6aec14234ef0847b9d27da48102`.
- Smoke gabungan 78/0 (22 harness), parser exact 12/12, provenance
  4/4, recorder 5/5, outbox attempts 0. Blocker composed-source/
  combined-smoke audit115 **tertutup** untuk scope terisolasi.
  Bukan validasi deployment live. Kandidat fungsional dibekukan;
  tidak ada siklus audit/omnibus baru, suite diterima tidak diulang.

Keputusan owner lama tetap, **tidak ditanyakan ulang**: worker
manual OFF, checkout/release OFF, TLS require-verify sejak GO2,
residual human-review MVP manual tertutup
(#7979533635/#7979536676; CLI-only, verifikasi merchant aktual,
bukti audit, rekonsiliasi ≤24 jam tetap wajib; tanpa registry baru).

## Blocker tersisa (persis lima)

- [ ] **GO1** — bukti nonsecret auth lama staging Warganet sudah
  dicabut/ditolak. Konfirmasi owner/evidence saja; rotasi tidak diulang.
- [ ] **#11** — routing efektif callback/merchant/order terbukti dari
  evidence aktual teredaksi (Payment Notification URL per merchant
  warganet + v2New terpisah, nama merchant terlihat; atau pernyataan
  satu akun sama + konvensi prefix order_id). Tanpa keys, **tanpa
  live charge**. Sampai itu ada: UNKNOWN/BLOCKED, jangan klaim benar.
- [ ] **Hold/drain staging** — demonstrasi aktual terotorisasi
  (audit113-B Fase 0–4), bukan rencana: ingress
  `dev2.netter.my.id` + `warganet.netter.my.id` 503 + `Retry-After`,
  direct-origin `:4600` stbjkt + `:3110`/`:3306` laptopgrt2 tertutup,
  antrean berhenti bergerak + durabel (pending tidak dihapus/di-ACK),
  checkout OFF segar, diff hanya dua hostname staging + rule ter-tag,
  kontrol produksi normal. Hostname staging menunjuk produksi = hard stop.
- [ ] **TLS exact-runtime staging** — koneksi sukses require-verify
  (CA terpin, tanpa downgrade/plaintext) terbukti di runtime target
  persis sebelum cutover GO2; missing/malformed/wrong-target ditolak
  pre-connect.
- [ ] **Deployment guard (leg A)** — `assemble.py` wajib kedua input
  parser + hash persis, gagal sebelum manifest final (bukan skip
  diam-diam `parser_applied=false`); verifikasi 71 berkas composed
  tidak diganti baseline lama 28 entri provision-final; artefak
  immutable + digest + set berkas persis diverifikasi sebelum mutasi
  apa pun, missing/extra/drift ditolak; render/pin khusus target
  direview terpisah tanpa pelebaran grant. Effective grants
  provision-final + strict SQL mode target dibuktikan di GO3.

## Fakta/keputusan owner yang masih dibutuhkan (hanya ini)

1. Bukti GO1: auth lama ditolak — ya/tidak/belum dicek, tanpa nilai
   kredensial (atau izin probe auth read-only terbatas).
2. Bukti #11 teredaksi seperti di atas, tanpa keys/live charge.
3. **Jendela hold eksplisit**: tanggal, jam mulai–selesai WIB,
   pelaksana hold Cloudflare, restart terkendali bukti durabilitas
   antrean ya/tidak.
4. **Otorisasi hold/drain terbatas** menyebut cakupan + jendela itu
   (dua hostname staging + direct-origin di atas; produksi/checkout/
   release/worker tidak disentuh). Persetujuan rekomendasi, jawaban
   fakta, atau diam bukan otorisasi ini, dan bukan GO2/GO3.

## Urutan terkunci (tidak dibundel)

1. Preflight non-mutating + permintaan keputusan owner (paralel).
2. Hold/drain staging terotorisasi → **terbukti** matriksnya.
   Satu FAIL = tetap BLOCKED, rollback rencana audit113-B.
3. **GO2 terpisah** (cutover config fail-closed + TLS require-verify
   deV2 staging saja, tutup pool legacy/direct-origin deV2, di bawah
   hold terbukti). Bukan DDL/provisi/aktivasi.
4. Postcondition GO2 aktual lulus (config = pin persis, TLS sah hanya
   ke target terpin, hold tetap, checkout/release/worker OFF,
   produksi tetangga tidak berubah) + **pin target segar terverifikasi**.
   Baseline diterima tidak diganti nilai target tak terverifikasi.
5. **GO3 terpisah** (staging apply kedua staging, smoke bounded
   termasuk package invalid/unknown nominal eligible → held, nol
   kredit ekstra/dispatch, restore disabled state).

Rollback/timeout: gagal/unknown/interupsi/timeout = **held
fail-closed**, park menunggu keputusan owner. Tidak pernah
auto-reopen ingress/direct-origin, rollback-ke-fallback produksi,
unlock principal, balas 2xx pengosong antrean, atau perpanjangan
otomatis. Keadaan parsial dinyatakan eksplisit per hostname/box.

## Permintaan GO2: BELUM SIAP — belum diminta

Syarat sebelum GO2 boleh diminta: kelima blocker di atas terbukti/
tertutup (GO1 + #11 evidence masuk, hold/drain demonstrasi PASS,
TLS exact-runtime terbukti, deployment guard leg A selesai), jendela
GO2 eksplisit + pelaksana tercatat, snapshot rollback siap
(`.bak` di luar webroot). Bila siap, bentuk sah misalnya: *"GO2
cutover config+TLS deV2 staging, kandidat beku audit116
`be0ad5f2…`, jendela [tanggal jam–jam WIB], di bawah hold/drain
terbukti, timeout = held; produksi/checkout/release/worker tetap
OFF/tidak disentuh; GO3 tidak termasuk."*

Tidak diotorisasi checklist ini: merge/pilot/produksi/live payment/
capture/replay/dispatch/aktivasi checkout-release/worker, mutasi
staging, pelepasan hold, perluasan scope.
