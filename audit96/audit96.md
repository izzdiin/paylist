# Audit96 — response-loss sender sintetis + marker .complete fail-closed (staging ISO)

Atas re-audit audit95 PR #8 7860310671 / PR #7 7860312310 (bounded
acceptance / NO-GO / RELEASE HOLD) dan keputusan owner 7860327863.
Baseline audit95 `26738d325e6db1cf33ea4fd2141246c853f7d033` dibekukan;
C/D audit95 tidak diubah. Produksi tidak disentuh, release OFF,
containment ON, checkout OFF. Model sintetis TIDAK ditransplant ke
APK/sender aktual. Standby tidak diubah di audit ini.

## B — Ingress response-loss: PASS iso 59/59, 0 FAIL

Reproduksi gap lama dulu: commit→respons hilang pass1
`pending, attempts=1, efek=1`, pass2 `acked, attempts=2, efek=2`
(duplikat); 200 non-durable `ok` tetap `acked`.

Koreksi (`ingress-harness.py`, loopback saja):
- Retry `pending` hanya 503 hold terverifikasi: status 503 +
  `X-Hold-Contract: ingress-hold-v1` + body persis
  `{"forwarded":false,"hold":"ingress-hold-v1"}` (pre-forward).
- Ack hanya 200 + `X-Ack-Contract: durable-ack-v1` + body JSON
  `{ack, durable:true, event_id cocok}`.
- Ambigu → `manual_review` durabel (owner
  `operator-rekonsiliasi-iso`, SLA 24 jam sintetis, reason tercatat),
  nol blind resend: commit→respons hilang (502 non-hold), OSError,
  timeout, 503 tak terverifikasi/body salah, 500 sesudah efek,
  201 tak dikenal, 200 non-durable 3 varian.
- Restart: crash sebelum POST (rc=43) / sesudah ack sebelum tercatat
  (rc=42) → `sending→manual_review`; pending hold retry lalu resume
  tepat 1x; manual_review beku; attempt cap → manual.
- Hold-only inti: 503 varian host/path/metode, nol
  capture/jurnal/replay, resume legacy ditolak, tamper/korup tetap
  hold, legacy nol efek. Akhir nol duplikat efek, nol event hilang
  (16 enqueue: 3 acked, 13 manual_review komposisi FI).

Residual: custody/kontrak sender nyata g57+Midtrans BLOCKED, topup
UNKNOWN NOT RUN, kontrak hold/ack sintetis belum terautentikasi,
owner/SLA rekonsiliasi nyata belum diratifikasi, rute/direct-origin/
drain/resume host aktual NOT RUN.

## A — Backup marker .complete: PASS iso 25/0

Reproduksi gap lama: `MOCK_FAIL_LSF=1` rc=1 dengan 1 `.complete`
lokal 0 remote; `MOCK_CORRUPT_SUFFIX=.complete` rc=1 dengan
`.complete` lokal + remote korup.

Koreksi (`backup-publish.sh` + `backup-validate.sh` baru):
- Manifest lokal `.prepared` (non-complete) selama proses;
  `.complete` lokal hanya sesudah marker remote terupload + readback
  `cmp` cocok. Upload/readback gagal = `MARKER-UNKNOWN`, isi beda =
  `MARKER-CORRUPT`, fail closed, orphan dilaporkan, tanpa
  hapus/retry otomatis.
- Konsumen `backup-validate.sh`: parse marker ketat (`format=1` +
  5 kunci, tanpa ganda/tak dikenal), basename persis + baseline
  turunan + `published_ts`, hash arsip+baseline+sidecar, `gzip -t`;
  tolak marker hilang/korup, basename/hash mismatch, gzip rusak,
  symlink, `.prepared` sebagai pengganti.
- Snapshot input immutable unik per-run (400), stage 700/berkas
  600, flock eksklusif seluruh publish dipertahankan.
- FI: lsf gagal nol `.complete` lokal+remote; marker korup/readback
  gagal/mismatch fail closed validator tolak; collision/checksum/
  sidecar gagal nol `.complete`; validator negatif 8/8; kontrol
  positif publish+validate PASS; restore iso tervalidasi gzip+isi
  39 tabel (restore SQL MariaDB NOT RUN di bagian ini); arsip lama
  lestari.

Residual: nama acak penghindar tabrakan, bukan no-clobber atomik
remote; immutability backend/kontrak penulis eksklusif, integrasi
standby, satu publish teramati, restore iso sungguhan tetap gerbang
owner terpisah. Rclone nyata NOT RUN.

## Verifikasi koordinator

Kedua harness dijalankan ulang independen: ingress 59/59 rc=0,
backup 25/0 rc=0.

## Status

NO-GO / RELEASE HOLD, release OFF. Minta re-audit. Tanpa merge,
pilot, deploy, DDL produksi, capture, replay, kirim live, charge.
