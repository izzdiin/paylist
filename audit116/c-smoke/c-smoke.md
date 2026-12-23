# Audit116 leg C — bounded combined affected-path smoke

Tanggal: 23 Des 2026 WIB. Status keseluruhan tetap
**NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi/diprobe; staging live hanya
schema-only read-only (WG dump `--no-data` di
laptopgrt2; deV2 `deV2-db-iso` di stbjkt via
`fetch-dev2-a116.sh`, dump `f089ef92…` 94 tabel/74
trigger/0 INSERT, fingerprint `6fdd5beb…` sama
audit115; tmp stbjkt dibersihkan). Iso disposable
laptopgrt2 saja (`/root/audit116c-work`, dihapus
sesudah run); nol dispatch/capture/replay/live,
tanpa merge/pilot/staging apply/publish. Menjawab
re-audit audit115 `review-7979350700` poin 3 bagian
satu bounded combined smoke atas build composed yang
sama — bukan omnibus, suite audit115 (92+29) tidak
diulang.

## Build composed satu run (hash terverifikasi terpasang)

Tree executor dirakit persis jalur audit115:
A89 final 47 berkas + overlay kandidat final
(bayarQR 7 + paylist 9) + patch audit115-A 6 berkas
+ parser exact audit116 2 berkas
(`paylist_match.php` `61e93009…`,
`qris_match.php` `f3a5239d…`) + recorder
`catat.php` strict audit115-B (`f13fa750…`) =
48 berkas. Manifest lokal
`composed-tree-hashes.txt` sha256
`14b0433b5edd7f5e1d5a85d93c1931d24ba958a8818ee573bf03f5207eb9567b`;
runner membandingkan `sha256sum` tree terpasang di
container executor vs manifest: **identik 48/48**
(PASS hash tree), qris_match non-executor juga
identik final audit116. Lint `php -l` seluruh tree
+ harness PASS di iso (PHP 8.4.28 x86_64).

Infrastruktur iso sama audit115: skema aktual
staging 74 trigger tiap billing + DDL kandidat +
marker guard + provision-a108 (12 principal
locked-held → aktivasi external-hold iso) +
authority restricted TLS-verify + CLI uid1000 +
checkpoint sink + kandidat config audit109-A
non-executor. Tambahan leg ini hanya: overlay
parser+catat, delta grant recorder 10 kolom
(rendered `653e31ef…`, iso WG saja) + secret
`catat_config` fixture acak. Config
`provider_packages`: WG `gopay=[com.gojek.gopaymerchant]`,
v2 `shopeepay=[com.shopeepay.merchant.id]` +
gopay sama, `lainnya=[]`.

## Hasil run1 aktual: PASS=78 FAIL=0

23 Des 12:16:58–12:21:33 WIB, `run1.log`
(`c67d393b…`): runner infrastruktur 56/0 + harness
smoke baru 22/0. Tidak ada run gagal leg ini.

Harness smoke terdampak saja (22 cek):

- **(a) Parser exact 12/12** via notify HTTP kedua
  tree (WG paylist + v2 bayarQR), nominal tanpa
  kandidat: exact `com.shopeepay.merchant.id` lahir
  `shopee:<digit>` di kedua tree; consumer
  `com.shopeepay.id`, spoof-prefix
  `evil.shopeepay.merchant.id`, spoof-suffix
  `com.shopeepay.merchant.id.evil`, unknown
  `com.unknown.wallet`, uppercase
  `COM.SHOPEEPAY.MERCHANT.ID` masing-masing nol
  `receipt_ref` di kedua tree, semua held
  route-hold/ambiguous nol applied.
- **(b) Provenance 4/4**: event GoPay WG held;
  release tanpa `--merchant-evidence-ref` held
  `BLOCK_PROVENANCE_EVIDENCE` nol kredit; evidence-ref
  amount salah held sama nol kredit; evidence-ref
  sah persis applied PAID ledger tepat1 poin17
  masa35.
- **(c) Recorder strict 5/5 satu build yang sama**
  (container/DB/tree executor yang sama, bukan leg
  terpisah): sah 200 `recorded=true` tepat1;
  duplikat dedupe persis 200 `recorded=false`
  idempoten tetap1; fault nonduplikat CHECK
  constraint sementara root iso 500 `insert_failed`
  nol baris parsial; constraint dicabut, retry
  payload persis 200 `recorded=true` tepat1; total
  `catat_uang` +2. Nol settlement tambahan.
- **D1** outbox attempts kedua billing 0 (nol
  dispatch); proxy kandidat deV2 delta attempt 6
  selama harness (jalur non-executor benar-benar
  lewat pin kandidat).
- **Config fail-closed 1/1** (runner): config tanpa
  `provider_packages` → `BLOCK_DISABLED`; config
  asli dipulihkan byte-identik, journal identity ok.
  Varian config lain audit115 tidak diulang.

Cleanup terverifikasi: container/network/berkas
schema-secret-tls sisa 0 di runner; direktori kerja
`/root/audit116c-work` laptopgrt2 dihapus sesudah
log diambil; 4 container staging tetap Up.

## Residual / NOT RUN jujur

- Smoke ini membuktikan jalur terdampak pada satu
  build composed iso; manifest immutable final leg B
  (71 berkas) memuat 48 berkas tree ini byte-identik
  (terverifikasi koordinator, nol mismatch).
- Residual human-review evidence-ref: sudah diterima
  owner + terposting (konteks audit116); smoke ini
  tidak mengubahnya jadi verifikasi otoritatif.
- Valid-connect PHP persis deV2 8.4.27 arm64 NOT RUN
  (iso 8.4.28 x86_64, sama audit114/115). Device g57
  aktual, rute live, GO1/GO2/GO3, hold/drain aktual,
  mapping callback #11 tetap di luar leg ini dan
  belum diotorisasi.
- Label `MODE=audit116c-provenance` di log adalah
  sisa nama adaptasi runner; isi run adalah smoke
  gabungan leg C sesuai harness di atas.

Artefak: `c-smoke.md`, `run1.log` (PASS, sanitized:
tanpa secret/data pelanggan/schema raw),
`run-a116c.sh` (`5742dfc3…`), `harness-a116c.php`
(`ec40e78a…`), `gen-config-a116.py` (`65a1962b…`),
`fetch-dev2-a116.sh` (`a694134f…`),
`composed-tree-hashes.txt` (`14b0433b…`).
