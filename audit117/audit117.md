# Audit117 — deployment guard manifest + checklist exit GO2

Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi, staging live tidak disentuh.
Menjawab re-audit audit116 PR #8 7980873771 / PR #7
7980877479 poin 2 dan 4; kandidat fungsional audit116
dibekukan, tanpa omnibus/suite ulang.

## A. Deployment guard (`a-guard/`)
- `verify-composed.py`: guard mandiri read-only atas
  kandidat beku audit116. Digest byte manifest dipin
  `be0ad5f2…05843` dicek sebelum isi dipercaya; exact
  71 berkas, urutan/duplikat/format, pin parser
  `paylist_match.php` `61e93009…` + `qris_match.php`
  `f3a5239d…`, exact set aktual (missing/extra/symlink/
  `__pycache__`/dir liar ditolak), hash tiap berkas.
  Baseline provision-final 28 entri ditegaskan bukan
  pengganti verifikasi 71.
- `assemble-guarded.py` (+ `assemble-guarded.diff`):
  salinan `assemble.py` audit116 fail-closed — kedua
  input parser wajib ada + hash persis pin pada
  preflight sebelum mutasi apa pun, cabang skip
  diam-diam `parser_applied=false` dihapus, manifest
  final diverifikasi di memori (exact 71 + digest pin +
  pin parser) sebelum ditulis; tidak cocok = manifest
  tidak terbit, exit 1.
- Harness disposable **9/9 PASS, 0 FAIL**
  (`harness.log`): utuh 71/71 exit 0; missing, extra,
  drift 1 byte, manifest tamper, subset 28, parser
  kandidat drift → exit 1; parser input absent dan
  parser hash salah → assemble exit 1, sentinel utuh,
  manifest tidak terbit. Kandidat beku tidak diubah.
- NOT RUN jujur: full re-assembly (base audit116 tidak
  dipublish) dan pemasangan guard ke jalur deploy/GO;
  yang terbukti preflight fail-closed + guard atas
  kandidat beku. Effective grants provision-final +
  strict SQL mode target tetap dibuktikan di GO3.

## B. Checklist exit GO2 (`b-exit/exit-checklist.md`)
Ringkas, lima blocker persis: bukti GO1 auth lama
dicabut, bukti routing callback #11 teredaksi tanpa
live charge, hold/drain staging terotorisasi+terbukti,
TLS exact-runtime staging, deployment guard leg A.
Fakta owner tersisa hanya bukti GO1/#11, jendela hold
eksplisit, otorisasi hold/drain terbatas. Urutan
terkunci hold/drain terbukti → GO2 terpisah →
postcondition + pin segar → GO3 terpisah; timeout =
held fail-closed tanpa auto-reopen/fallback.
**Permintaan GO2 belum siap, belum diminta.**

Minta re-audit. Tanpa merge/pilot/produksi/capture/
replay/live charge/dispatch/staging apply.
