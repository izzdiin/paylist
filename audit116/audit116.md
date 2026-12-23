# Audit116 — manifest composed immutable + parser exact + smoke gabungan

Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi/diprobe, staging live hanya
schema-only read-only. Menjawab re-audit audit115
PR #8 7979350700 / PR #7 7979353510 poin 3; tanpa
omnibus, suite audit115 tidak diulang. Residual
human-review MVP manual sudah diterima owner dan
terposting PR #8 7979533635 / PR #7 7979536676.

## A. Parser exact package (`a-parser/`)
Kedua situs substring hulu diganti exact:
`trim($pkg) === 'com.shopeepay.merchant.id'` di
`paylist_receipt_ref`/`qris_receipt_ref` (1 hunk per
berkas, logika digit/ambigu utuh). Consumer
`com.shopeepay.id`, spoof substring, unknown, uppercase
tidak melahirkan `shopee:<digit>`. Final
`paylist_match.php` `61e93009…`, `qris_match.php`
`f3a5239d…`.

## B. Satu kandidat composed immutable (`b-composed/`, `candidate/`)
`assemble.py` merakit deterministik 71 berkas: tree
audit89 + kandidat audit106 (manifest 28 entri
`68f0ea0a…` terverifikasi) + audit115-A provenance 6 +
parser audit116 2 + recorder strict `catat.php` +
config fail-closed audit109-A + 11 SQL + config/package
mappings sanitized exact + provision-final
(provision-a108 + grant recorder) + rendered role
grants dari `grants_for()` persis. Tanpa secret
(placeholder secret-store, journal identity nol).
`composed-manifest.txt` 71 entri SHA-256, digest
`be0ad5f2…`, verifikasi mandiri 71/71 OK.

## C. Bounded combined smoke satu build (`c-smoke/`)
Iso disposable laptopgrt2 run1 **PASS=78 FAIL=0**
(runner 56/0 + harness 22/0): tree terpasang 48/48
identik manifest lokal `14b0433b…` dan subset
byte-identik manifest composed leg B; parser exact
12/12 kedua tree, provenance evidence-ref 4/4
(held tanpa/salah, sah tepat1), recorder strict 5/5
dalam build yang sama (sah/duplikat idempoten/fault
500/retry tepat1), config tanpa `provider_packages`
`BLOCK_DISABLED`, outbox attempts 0, cleanup sisa 0,
staging tetap Up.

Residual: kandidat belum apply; pin target/fingerprint
provision + host/schema config nilai iso wajib re-pin
GO2/GO3; #11 callback BLOCKED, penutupan GO1 belum
terverifikasi, hold/drain+TLS aktual NOT RUN, GO2/GO3
persetujuan eksplisit terpisah sesudah hold/drain
terotorisasi.

Minta re-audit. Tanpa merge/pilot/produksi/capture/
replay/live charge/dispatch/staging apply.
