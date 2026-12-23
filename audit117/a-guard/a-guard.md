# Audit117 leg A — deployment guard composed audit116

Menjawab re-audit audit116 `review-7980873771` poin 2: `assemble.py`
audit116 diam-diam melewati overlay parser bila input parser absen
(`parser_applied = all(p.exists() ...)` + cabang `if`), sehingga
kandidat tanpa parser exact-package bisa terakit dan manifest final
tetap terbit.

Status: **NO-GO / RELEASE HOLD** (tidak berubah). Tanpa mutasi
produksi/staging, tanpa publish/posting. Kandidat beku audit116
tidak diubah; semua kerja di `audit117-work/a-guard/`.

## Pin beku (persis `audit116-publish/audit116/b-composed/composed-manifest.txt`)

- Digest manifest composed:
  `be0ad5f2faea23bd0ca22641b4646f1a24ad20cf69df73b1d95e26c9bdc05843`
- Jumlah berkas kandidat: tepat **71** (exact set).
- `source/paylist/paylist_match.php`:
  `61e93009eaaf6f3803c987437e0646bf364f0d2e236e30c1871501737a2d83d4`
- `source/bayarQR/qris_match.php`:
  `f3a5239d91c420a92815b0de0bf6c81f7a36720daecab94036216db79880fd58`

Manifest baseline 28 entri di dalam `provision-final.py` **bukan**
pengganti manifest composed 71 berkas: baseline 28 hanya mengikat
subset audit106, guard ini mengikat seluruh 71 berkas kandidat
deployment. Subset 28 ditolak harness kasus 8.

## Artefak

- `verify-composed.py` — guard mandiri read-only:
  `verify-composed.py <candidate_dir> <manifest_path>`. Cek berurutan:
  digest byte manifest = pin (tamper terdeteksi sebelum isi
  dipercaya), format/urutan/duplikat manifest, count = 71, pin
  parser di manifest, exact set berkas aktual vs manifest
  (missing/extra/symlink/`__pycache__`/direktori kosong liar
  ditolak), hash tiap berkas = manifest, parser = pin langsung.
  Exit 0 hanya bila semua persis; exit 1 drift/missing/extra/tamper;
  exit 2 argumen salah. Wajib lulus sebelum mutasi apa pun.
- `assemble-guarded.py` — salinan `assemble.py` audit116
  (`assemble.py.orig-ref` = salinan persis aslinya untuk diff)
  dengan: preflight `require_parser_inputs()` sebelum mutasi apa pun
  (sebelum `rmtree` OUT) — kedua input parser wajib ada dan hash
  persis pin, absen/salah = exit 1 tanpa overlay dan tanpa manifest;
  overlay parser tanpa cabang skip; manifest final diverifikasi di
  memori (exact 71 + digest pin + pin parser hasil rakitan) sebelum
  ditulis — tidak cocok = manifest tidak diterbitkan, exit 1;
  pengecualian `__pycache__` di daftar berkas dihapus (fail-closed).
  Override harness disposable via env `AUDIT117_PARSER_DIR`,
  `AUDIT117_OUT_DIR`, `AUDIT117_MANIFEST_PATH` (default = perilaku
  audit116).
- `test-guard.py` + `harness.log` — harness disposable (salinan
  kandidat ke tmp per kasus, kandidat beku tidak disentuh).

## Bukti harness (lokal, disposable)

`python3 test-guard.py` → **9/9 PASS, 0 FAIL** (`harness.log`):

1. utuh → verify exit 0 (71/71, digest + parser cocok pin)
2. missing file → exit 1
3. extra file → exit 1
4. drift 1 byte → exit 1
5. manifest tamper 1 karakter → exit 1 (digest pin)
6. parser input absent → assemble-guarded exit 1, sentinel OUT utuh,
   manifest tidak terbit
7. parser hash salah → assemble-guarded exit 1, sentinel OUT utuh,
   manifest tidak terbit
8. subset 28 berkas → exit 1 (28 bukan pengganti 71)
9. parser kandidat drift → exit 1 (pin parser)

Verify langsung atas kandidat beku audit116 juga PASS 71/71 exit 0.

## Residual / NOT RUN jujur

- Full re-assembly `assemble-guarded.py` **NOT RUN**: `base/`
  audit116 tidak dipublish (hanya kandidat + manifest), jadi jalur
  rakit penuh tidak dibuktikan di leg ini. Yang dibuktikan:
  preflight fail-closed sebelum mutasi (kasus 6–7) dan guard atas
  kandidat beku (kasus 1–5, 8–9). Verifikasi manifest-di-memori
  sebelum terbit ada di kode tetapi belum terpicu runtime.
- Guard belum terpasang ke jalur deploy/GO mana pun; pemasangan +
  GO2/GO3 tetap persetujuan eksplisit terpisah sesudah hold/drain.
- #11 callback BLOCKED, penutupan GO1 belum terverifikasi,
  hold/drain+TLS aktual NOT RUN (tidak berubah leg ini).
