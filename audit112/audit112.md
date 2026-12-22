# Audit112 — preflight positif TLS exact-runtime, minta re-audit

Menjawab re-audit audit111 PR #8 `7947390631` / PR #7
`7947395047` (accept targeted regression 48/0, RELEASE HOLD).
Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi; staging live tidak disentuh. Laporan
ini hanya perubahan pada gerbang yang sudah ada (GO2 #7
exact-runtime), tanpa fitur baru/omnibus.

## A. TLS exact-runtime (`a-tls-exact/`)
Satu run iso disposable stbjkt (aarch64) 22 Des 2026 18:33 WIB
**PASS=16 FAIL=0 NOTRUN=1**: PHP image persis container deV2
(`5670c236…`, 8.4.27 arm64) + MariaDB disposable 11.4.14 arm64,
netns `--network none` tanpa default route (alias pin
`172.20.0.1` hanya di netns disposable; nol rute ke staging/
produksi). Positif require-verify tepat 1 attempt: phase1
legacy-web + phase2 notify/worker/cli/web. Negatif: missing
`.env`/plaintext-phase2 nol-connect; bad-CA/wrong-password/
wrong-SAN-CN 1 attempt ditolak generik. NOT RUN expired-cert
exact-runtime (openssl host; sudah PASS iso audit109).
Run1 gagal `start_db` disimpan jujur, run2 PASS penuh.
Kandidat config audit109-A byte-identik audit111, tidak diubah.
Ini menutup NOT RUN valid-connect PHP persis 8.4.27 arm64.

## Residual
GO1 rotasi staging Warganet owner belum terverifikasi; enam
konfirmasi owner outstanding; GO2 cutover + provisioning TLS
staging aktual + hold/drain aktual dan GO3 staging apply tetap
GO eksplisit terpisah; kill-koneksi NOT RUN. Backup tidak diubah.

Tanpa merge/pilot/produksi/capture/replay/live
charge/dispatch/staging apply.
