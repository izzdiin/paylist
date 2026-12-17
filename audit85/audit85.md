# Audit85 — Satu otoritas release eksklusif: lock check-through-commit lintas DB + pin identitas DB + aktor terdaftar + audit fsync + handoff tanpa replay + rollback penuh ingress ditahan, harness PASS 246/0, NO-GO/HOLD

**Tanggal:** 17–18 Desember 2026 WIB (harness final
18 Des 00:01–00:06 WIB).
**Status: PASS staging terisolasi atas tree audit85;
NO-GO/HOLD, RELEASE HOLD, bukan izin membuka jendela,
bukan izin merge/release/deploy/pilot.** Menjawab re-audit
independen Audit84 `review-7813286930.txt` butir C4/C5.
Basis `audit84-final/final` (32 berkas) + `audit84.md`.
Produksi tidak dipatch, tidak
ada DDL baru, tidak ada pembayaran nyata; fixture sintetis
saja di staging terisolasi laptopgrt2. Tanpa
merge/pilot/capture/replay/kirim live/charge dari catatan
ini. Containment B tetap ON, checkout OFF, B14/CAPTURE
false, D35 OFF, `min_writer_version=1`, Tripay deferred,
baris 918/919/920 lestari.

## Paket — tree `audit85-work/final` (33 berkas)

8 berkas diubah + 1 baru, tanpa DDL baru:

- Baru: `paylist/release_authority.php` — satu otoritas
  release eksklusif (config tetap, lock, pin, audit,
  handoff, closure).
- Diubah: `paylist/containment_b.php`,
  `paylist/containment_release.php`,
  `paylist/cross_receipt_check.php`,
  `paylist/cross_receipt_guard.php`,
  `paylist/first_delivery_guard.php`,
  `paylist/paylist_match.php`,
  `paylist/paylist_rematch.php`,
  `paylist/route_inventory.php`.
- Manifest final `audit85-manifest-final.txt` 33 entri
  SHA256
  `1196f1c82649309a027d674802820492fe99a85f38f2e9bfe6b810a60c31b42a`
  (terverifikasi `sha256sum -c` 33/33 di container staging
  atas tree yang diuji, sebelum harness).
- Diff persis vs Audit84 `audit85-patch.diff` (1348 baris)
  SHA256
  `32de50f51c33c2f3b6b5405507642be03c9607d8462bfdeb9860d87c7a76ff44`.
- Contoh config (placeholder, bukan secret):
  `release-authority.config.example.json`. Config asli
  TIDAK disertakan paket dan TIDAK dibuat di produksi:
  tanpa config yang diprovisikan owner, release QRIS
  manual disabled fail-closed (dibuktikan cek 1a–1c).

## Hasil uji persis — harness gabungan atas tree final

Runner `audit85-run.sh` SHA256
`e815530a6eb8422d4dd35373a1df410f5746572292a0010039f6032912c7ecea`
di laptopgrt2, container `warganet-staging`, DB iso
sintetis `a85_wg_iso` + `a85_v2_iso` (skema klon staging
tanpa data), HTTP SAPI asli `php -S` dua instance.
Lint PHP 9 berkas berubah/baru + 4 harness PASS; manifest
33/33 PASS sebelum harness. Log mentah lengkap
`audit85-harness-final.log` SHA256
`e85ad937be552c51e19e0d2f0bbeb7f701012c503f263c4b063d0fc3a0865821`
(**246 PASS, 0 FAIL**, semua rc=0):

- Regresi C1–C3 teradaptasi otoritas
  (`audit85-regression-c13.php` SHA256
  `a9ae988fdc753301a63c28f8373f4d1278d8a8885abae2579053ded532464ef8`):
  **67/0** rc=0.
- Regresi B13 teradaptasi
  (`audit85-regression-b13.php` SHA256
  `87ab3967942c68d42ee250bd73d5248c219146504096e530965097977b889399`):
  **78/0** rc=0.
- Regresi B45 teradaptasi
  (`audit85-regression-b45.php` SHA256
  `129391e199d134212b9e0fb4c0487a46406a7b99057d22cd016dcc0cceb98337`):
  **48/0** rc=0.
- Harness Audit85 (`audit85-harness.php` SHA256
  `a491f62d9fa532499a2f4c2d012a67d4c2ab2c1772b8fa57ecab6aaba68db192`):
  **53/0** rc=0.
- Cleanup terverifikasi: DB iso sisa=0, berkas container
  sisa=0, salinan host `/root/audit85-work` + tarball
  dihapus (sisa=0). Baris 918/919/920 lestari kedua DB iso.

Adaptasi regresi hanya yang diwajibkan perilaku baru:
argumen caller-supplied `--cross-db/--cross-audit-log`
dihapus, config otoritas iso diprovisikan harness (pin
`a85_*_iso`, aktor harness terdaftar bertugas, lock/audit
bersama di luar webroot iso), nama DB iso `a85_*`, sesi web
B45 disamakan ke aktor CLI terdaftar. Tanpa adaptasi itu
release ditolak fail-closed — dibuktikan cek 1a–2f.

Run gagal sebelumnya dicatat apa adanya, bukan disembunyi-
kan: run1 harness utama crash loop baca socket konkurensi
(`feof` sesudah `fclose`, rc=255 sesudah 3a; regresi
67/78/48 sudah hijau, cleanup 0); run2 FAIL 3 (ack
duplikat hold tertutup 500 → diperbaiki kandidat;
stub ingress kalah race worker `php -S`; hitung berkas
rollback memuat `db_config.php` iso); run3 FAIL 2 (stub
ingress race); run4 FAIL 1 (flake `paid_at` harness
melewati batas detik pada retry tuple). Sesudah perbaikan
harness/kandidat di atas, run final penuh 246/0.

## 1. Satu otoritas release eksklusif — PASS staging

`paylist_release_authority_run()` adalah satu-satunya
jalur release QRIS manual. Semua entry point membungkus
dirinya ke otoritas ini di dalam fungsi release itu
sendiri, jadi pemanggil mana pun tidak bisa bypass:

- Web own-billing: `paylist_resolve_spent`,
  `paylist_force_match`, `paylist_manual_release`
  (`paylist_match.php`) — bypass web audit84 mati; session
  username wajib persis aktor terdaftar yang bertugas.
- CLI: `paylist_containment_b_release`
  (`containment_b.php`/`containment_release.php`),
  termasuk mode handoff dan closure hold.
- Checker: `cross_receipt_check.php` di bawah lock yang
  sama.

Mekanisme: config tetap di luar webroot
(`dirname(webroot)/paylist-release-authority.json`, bukan
symlink, tidak group/world-writable) memuat `lock_path`
tetap absolut di luar webroot. Lock `flock` eksklusif
dipegang dari **sebelum** cek receipt kedua DB, melewati
audit keputusan, reservasi tuple, apply, rekonsiliasi,
sampai audit outcome tertulis; baru dilepas. Timeout
config (1–30 detik) = `BLOCK_LOCK_BUSY` fail-closed,
inner tidak jalan, nol kredit (cek 2l, elapsed 2,1 dtk
pada timeout 2). Prasyarat jujur yang ditegakkan config:
`shared_filesystem: true` wajib — kedua billing harus
berbagi filesystem yang sama untuk lock+audit; bila beda
host tanpa FS bersama, release **tidak boleh diaktifkan**
(registry bersama tetap gerbangnya; atestasi config bukan
bukti teknis FS bersama, verifikasi owner saat provisi).

Aktor: `actors.operator` + `actors.backup` bernama di
config, `active_role` memilih tepat satu yang bertugas.
Aktor tak terdaftar (2b), backup tidak bertugas (2c),
web admin bukan operator terdaftar (2d) ditolak
`BLOCK_ACTOR` nol kredit; pelepasan bersamaan diserialkan
lock (butir 7). Config kosong/absent/tidak lengkap =
release disabled semua jalur (1a CLI, 1b web, 1c checker
`BLOCK_DISABLED`/`BLOCK_UNVERIFIABLE` nol kredit). Nama
operator/backup produksi **belum ditetapkan owner** —
selama belum, config tidak diprovisikan dan release tetap
disabled; itu keadaan fail-closed yang disengaja, bukan
PASS provisi produksi.

## 2. Identitas DB otoritatif dipin — PASS staging iso

`other_db` tidak lagi caller-supplied: opsi
`--cross-db/--cross-audit-log/--other-db/--audit-log`
ditolak eksplisit `BLOCK_CALLER_SUPPLIED` (2e/2f), fungsi
lama `paylist_cross_receipt_check()` /
`paylist_cross_receipt_audit_append()` dimatikan selalu
menolak. Config tetap memetakan billing →
`{schema, server_id, hostname, other, ro}`. Billing saat
ini dikenali dari `DATABASE()+@@server_id+@@hostname`
yang cocok **tepat satu** pin; billing lain dari peta.
DB lain diverifikasi read-only: koneksi RO terpisah dari
config (sesi `TRANSACTION READ ONLY`, identitas
schema/server_id/hostname diverifikasi terhadap pin)
bila `ro` ada; tanpa `ro`, hanya sah bila pin billing
lain menyatakan server yang sama persis dan skemanya ada.
Mismatch/kosong/tabel tak terbaca = BLOCK nol kredit.
Dibuktikan iso: pin `server_id` billing lain salah →
`BLOCK_PIN_MISMATCH` nol kredit (2h); pin schema saat ini
salah → `BLOCK_PIN_MISMATCH` (2i); checker pin sah ALLOW
dengan `other_db` dari config (2g). Di iso kedua DB satu
server (`server_id=1`, hostname laptopgrt2) dengan koneksi
RO terpisah per billing — ini bukti mekanisme pin+RO,
**bukan** bukti transport/kredensial RO produksi antar-
host (NOT RUN, lihat residual).

## 3. JSONL tetap + fsync sebelum kredit — PASS staging

`audit_log_path` hanya dari config, wajib absolut di luar
webroot (path dalam webroot = release disabled, cek 2k).
Append keputusan: `flock` + tulis penuh + `fflush` +
`fsync` + verifikasi readback baris persis + fsync
direktori saat berkas baru dibuat, **sebelum** inner
reservasi/apply jalan; gagal = `BLOCK_AUDIT` nol kredit
(2j, path direktori). Audit outcome (settled/tidak +
linkage closure) juga append+fsync selagi lock dipegang;
kegagalan outcome sesudah settlement ditandai eksplisit
di hasil untuk rekonsiliasi operator (kredit tidak
diklaim bisa dibatalkan audit). Isi audit: hash receipt
saja, tanpa bukti mentah/secret (2o). Checker menulis
audit yang sama di bawah lock (2g).

## 4. Handoff event tertahan tanpa replay — PASS staging

Skenario dibuktikan ujung-ke-ujung (4a–4g), bukan posting
event terpisah ke billing benar:

1. Event tertahan route-hold di WG (0 kandidat), belum ada
   baris/event apa pun di v2 (4a).
2. Operator menjalankan di billing benar (v2):
   `containment_release.php --handoff-hold-dedupe=<dedupe
   hold asal> --payment=… --actor=… --evidence=…
   --paid-at=… --target=… --provider=…`. Di bawah lock
   otoritas yang sama: hold asal dibaca read-only dari DB
   lain pin config dan diverifikasi route-hold/jeda tak
   terikat belum diterapkan; baris rekonsiliasi lokal
   dibuat idempoten (dedupe deterministik
   `audit85-handoff:<hash>`, payload `audit85_handoff`
   berisi billing asal + hold log id + dedupe asal + hash
   receipt) — bukan event notify, tidak masuk matcher;
   lalu cek receipt kedua DB + audit fsync + release tuple
   audit84 tepat sekali (4b). Tidak ada POST notify ke v2
   (baris dedupe asal tetap tidak ada di v2).
3. Linkage durabel di audit bersama: decision+outcome
   memuat `handoff_hold_dedupe_key`, billing asal/tujuan,
   `closure=handoff_settled_close_origin_hold` (4c).
4. Closure hold asal di WG:
   `containment_release.php --close-hold --log=… …`
   memverifikasi outcome settlement billing lain di audit
   bersama + dedupe/nominal/tak-terikat persis, lalu CAS
   catatan hold → `audit85 handoff-closed: …` + audit
   fsync di bawah lock; nol kredit WG, tanpa replay (4d).
5. Sesudah closure: duplikat notify persis ack
   `ambiguous` durabel nol kredit/forward (4e; matcher
   juga menolak me-rebind hold tertutup), web 409
   `handoff_closed` (4f), CLI release receipt sama
   ditolak nol kredit (4g). Catatan closure terproteksi
   dari transisi karantina biasa.

SOP operator: handoff hanya sesudah bukti provider
independen + identitas tagihan billing benar terverifikasi;
closure hold asal wajib dijalankan sesudahnya (≤24 jam,
antrean yang sama); hold yang belum ditutup tetap terlihat
di antrean dan receipt-nya sudah terikat billing benar
sehingga release kedua BLOCK. Replay event ke endpoint
mana pun dilarang sebagai jalan penyelesaian.

## 5. LEGACY_PAUSE hanya kandidat — PASS staging + SOP eksternal; produksi NOT RUN

Fakta jujur dipertahankan: `LEGACY_PAUSE` (dan penanda
baru `PAYLIST_INGRESS_HOLD` di luar webroot, dibaca
kandidat yang sama) hanya dikenal kode kandidat; endpoint
legacy audit80 tidak mengenal keduanya (hash notify
audit80 `6e4682a8…` tanpa `LEGACY_PAUSE`, cek 6a).
Karena itu sebelum port dan sesudah rollback, ingress
**wajib ditahan di lapisan eksternal** dan release
dinonaktifkan — penanda kandidat tidak pernah jadi bukti
route hold produksi.

SOP route hold eksternal (owner-approved, sebelum mutasi
apa pun, urutan wajib):

1. Tetapkan operator + backup bernama, jendela, dan jalur
   hold eksternal per endpoint penerima (route/WAF/proxy
   503, penonaktifan route aplikasi, atau firewall) untuk
   **setiap** jalur penerima kedua billing; buktikan hold
   dari luar (request uji ditolak/ditahan, bukan ack
   sukses) sebelum menyentuh berkas/DB.
2. Antrean aplikasi tidak dihapus dan rute tidak dihapus:
   event tertahan di antrean aplikasi (retry) atau tercatat
   durabel sebagai hold; nol event diteruskan ke legacy,
   nol replay.
3. Release dinonaktifkan selama transisi: config otoritas
   dicabut/`release_enabled=false` (kandidat) dan endpoint
   release legacy dinonaktifkan operator (web rematch
   tidak ada di baseline WG; CLI containment legacy
   dinonaktifkan/dijadikan tidak bisa dieksekusi) sampai
   kandidat terpasang + hash manifest cocok + smoke PASS.
4. Pulihkan ingress hanya ke endpoint aman terverifikasi
   (kandidat fail-closed); backlog hold diselesaikan
   operator ≤24 jam lewat otoritas/handoff, tidak
   di-replay otomatis ke legacy.

Bukti staging iso: hold eksternal disimulasikan stub 503
di port ingress — event ditolak 503, nol baris DB, nol
kredit, antrean klien utuh (6b0/6b); penanda hold
eksternal luar webroot menahan ingress kandidat durabel
ambiguous + web beku 409 + CLI otoritas tetap bisa
melepas baris tertahan tepat sekali (5a–5c). Route hold
eksternal produksi aktual, urutan rute/APK device
g57/ZTE/Aquos, dan tree v2New bayarQR aktual tetap
**UNKNOWN/NOT RUN** — inventaris server tidak membuktikan
rute (`actual_route_proven` selalu false).

## 6. Rollback penuh ingress ditahan — PASS staging iso (baseline audit84); baseline audit80 produksi NOT RUN penuh

Rollback iso bukan swap 2 berkas: selagi ingress eksternal
ditahan stub 503 (6b), **seluruh** tree WG diganti baseline
audit84 dan diverifikasi hash persis 32/32 berkas +
`release_authority.php` ABSENT (6c); CLI release rollback
tanpa otoritas/cross ditolak nol kredit baru (6d); sesudah
hold dicabut terkendali ke tree rollback berjeda, retry
antrean ditahan durabel legacy-pause nol kredit (6f), web
beku 409 (6g); kandidat audit85 dipulihkan penuh, duplikat
menilai ulang terikat kandidat (6i), release otoritas
tepat sekali (6j). Antrean/hold lestari melewati rollback,
nol kredit ganda, 918/919/920 lestari.

Batasan jujur: rollback penuh iso memakai baseline audit84
(tree lengkap tersedia). Baseline produksi audit80 hanya
terinventaris manifest hash (WG 32 entri: 12 hash + 20
ABSENT; v2New bayarQR) dan 2 berkas isi tersedia di paket
audit84 (`notify.php.patched`, `containment_b.php.patched`)
— isi lengkap baseline audit80 produksi untuk rollback
penuh **NOT RUN** di paket ini. Sebelum port, baseline
aktual semua berkas terdampak kedua billing wajib ditangkap
dan diverifikasi hash-nya terhadap manifest rollback
audit84, ingress eksternal ditahan selama rollback,
release dinonaktifkan, dan paritas standby dibuktikan;
tanpa itu rollback tidak boleh diklaim siap. Restore
terisolasi aktual juga tetap NOT RUN (gerbang F1 terpisah).

## 7. Konkurensi receipt sama lintas dua DB via HTTP — PASS staging

Dua route-hold receipt sama di WG+v2, kandidat lahir di
kedua DB, lalu **dua POST web manual-release bersamaan**
(socket dibuka dan dikirim sebelum respons dibaca) dengan
evidence sama: tepat satu `applied`, total pemasukan
kedua DB tepat 1 (3b); pihak kalah menunggu lock lalu
`BLOCK_OTHER_DB` nol kredit kedua (3c); CLI receipt sama
sesudahnya di billing kalah juga `BLOCK_OTHER_DB` nol
ganda (3d). Ini serialisasi check-through-commit yang
sebelumnya tidak ada: cek pihak kalah membaca ikatan
pemenang karena lock dipegang sampai settlement selesai.

## NOT RUN / residual / gerbang — jujur

- **NOT RUN:** provisi config produksi (operator/backup
  bernama owner, pin DB produksi, FS bersama lock/audit,
  kredensial/transport RO antar-host). Sampai itu ada,
  release disabled — migration hanya boleh jalan dengan
  karantina durabel + rencana pemulihan operator yang
  disetujui owner, bukan settlement tidak aman.
- **NOT RUN:** route hold eksternal produksi aktual,
  inventaris device g57/ZTE/Aquos (urutan rute, fallback,
  APK, antrean), tree/rute v2New bayarQR aktual + paritas
  kandidat v2New. Tree kandidat ini bentuk paylist WG;
  port v2New belum terbukti.
- **NOT RUN:** rollback penuh isi baseline audit80
  produksi (lihat butir 6), restore drill terisolasi,
  register Fase 0 kumulatif, kohort/allowlist hari-H,
  race registrasi-vs-add_cust, browser UI/registrasi,
  callback Midtrans (tidak diubah).
- **NOT RUN:** unknown DB commit-ack sesudah reservasi/
  settlement (bukan HTTP response-loss). Lock otoritas
  tidak menyelesaikan unknown-commit; retry tuple sama
  tetap jalur rekonsiliasinya, hasil tak pasti tetap
  dinilai auditor/owner.
- Topup/penyesuaian saldo manual di luar tree tidak
  tercakup snapshot already-paid/otoritas ini; release
  terkait tetap disabled bila perlindungan setara tidak
  ada. `finance/manual_in.php` (tunai manual) bukan jalur
  release QRIS dan tidak diubah paket ini.
- Provider tetap atestasi operator atas bukti independen,
  bukan autentikasi provider. Aktor web = session username
  persis nama terdaftar; pemetaan akun web operator ke
  nama config adalah keputusan provisi owner.
- Audit outcome gagal sesudah settlement tidak membatalkan
  kredit; ditandai di hasil + wajib rekonsiliasi operator.
  Audit keputusan sebelum kredit adalah gerbang kerasnya.
- Scan secret atas diff/berkas terbit bersih: hanya
  placeholder fixture sintetis + contoh config placeholder,
  tanpa kredensial/secret/data pelanggan nyata. Config iso
  harness (kredensial staging sintetis di DB iso) terhapus
  bersama cleanup iso.

## Permintaan

Mohon re-audit independen Audit85 sebelum Fase 0.
Verdict pekerja: **PASS staging terisolasi 246/0;
NO-GO/HOLD** sampai re-audit + route hold eksternal
aktual + provisi config/operator bernama + baseline
rollback produksi lengkap + restore drill + register
Fase 0 + owner GO terpenuhi. Produksi tidak dipatch dari
catatan ini; tanpa merge/release/pilot/DDL/capture/
replay/kirim live/charge.

---

# Audit85 — Register Fase 0 kumulatif jendela Warganet 18 Des 2026

**Disusun:** 17 Desember 2026 ±23:47–23:52 WIB, read-only + dokumen
saja. **Tanpa mutasi produksi, tanpa jeda cron/rute, tanpa patch.**
**Jendela:** Warganet Jumat **18 Des 05:00–06:00 WIB**, Fase 0
**03:30–04:00**; v2New 19 Des 02:00–03:30 hanya sesudah Warganet
terverifikasi PASS + gerbangnya sendiri. Keputusan owner PR #8
`7811695293` / PR #7 `7811696486`; re-audit independen Audit84
PR #8 `7813286930` (identik PR #7 `7813288213`); Audit84 head
`479ba77029a435ce5a0c80e0da13e3f7e265ed20`. Checklist dasar
`audit75-checklist.md` + klarifikasi `audit76.md` — jam lama
(21:00/21:45/22:25/22:30, tick 00:07) **usang**, tidak dipakai
diam-diam (re-audit Audit83 `7809491760`/`7809489160`).

## Verdict Fase 0 (per penyusunan register ini)

**NO-GO / HOLD.** Satu FAIL/UNKNOWN gerbang wajib = jendela tidak
dibuka, cron/rute tidak dijeda, tanpa reschedule otomatis (owner
butir 5). Register ini bukan GO owner, bukan izin
merge/release/deploy/pilot/capture/replay/kirim live/charge.
Pemblokir utama saat ini: serialisasi pelepasan lintas DB +
bypass web belum tertutup (C4 kritis), rute/device aktual
UNKNOWN, jeda legacy eksternal belum terbukti (marker kandidat
ABSENT di produksi), restore drill aktual NOT RUN, operator
bernama belum ditetapkan, topup manual di luar tree belum
terlindungi/dinonaktifkan, kapasitas waktu F1 belum terbukti.

Status: **PASS** = bukti persis ada; **FAIL** = terbukti belum
memenuhi; **NOT RUN** = belum dijalankan; **UNKNOWN** = keadaan
aktual tidak diketahui. PASS staging tidak pernah ditulis PASS
produksi.

## A. Paket kandidat + re-audit

| # | Gerbang | Status | Bukti |
|---|---|---|---|
| A1 | Manifest final Audit84 32 berkas | PASS (staging) | `c13c340ade8b2b62022c3191dba4e327ab6749bad1c80e13205df6683ffce882`, `sha256sum -c` 32/32 sebelum harness |
| A2 | Diff vs Audit83 | PASS (staging) | `audit84-patch.diff` `de7f317240d059f01be07f5e913365142f68c50801b35b95973be955b9a8daf8` |
| A3 | Harness gabungan C1–C5 | PASS (staging) | 67+78+48+39=**232/0**, log `95ee9ca01a89cb25f5b000886a09dd751bfe015189d48d1229a50af86d8537c0`; re-audit menerima di level laporan, bukan eksekusi independen |
| A4 | C1 no-rebind / C2 ack duplikat persis / C3 tuple atomik | PASS provisional (staging) | Diterima sementara re-audit `7813286930`; tanpa regresi luas ulang selama tidak ada drift |
| A5 | Unknown DB commit-ack sesudah reservasi/settlement | **NOT RUN** | HTTP response-loss ≠ unknown-commit; pelepasan terdampak tetap nonaktif bila hasil tak bisa direkonsiliasi aman |
| A6 | C4 serialisasi cek→commit lintas DB | **FAIL** | `flock` hanya melindungi append JSONL; C45-3c–3e/4a–4b sekuensial, bukan pelepasan bersaing bersamaan kedua DB. Wajib: satu jalur pelepasan eksklusif terotorisasi membentang cek s.d. settlement/rekonsiliasi definitif + uji simultan receipt sama kedua DB, kredit kedua nol |
| A7 | Bypass pelepasan web own-billing | **FAIL** | Web tidak memeriksa DB lain di kode; wajib nonaktifkan untuk akun terekspos lintas billing (atau semua pelepasan manual QRIS) sampai aman; SOP saja belum terbukti bisa ditegakkan |
| A8 | Identitas DB checker + akses RO remote | **FAIL** | Checker menerima skema dari pemanggil, koneksi mysqli sama, iso satu server ≠ bukti produksi; wajib pin identitas DB otoritatif + RO remote read-only. Kredensial/transport lintas host belum diprovisikan |
| A9 | Audit JSONL durabel | **FAIL** | Path dari pemanggil; fopen/flock/fflush bukan bukti di luar webroot/fsync; wajib path tetap tepercaya terbatas + audit durabel terverifikasi sebelum kredit |
| A10 | Handoff event tertahan lintas billing | **FAIL** | C45-4a POST event sintetis terpisah ke v2, bukan handoff event tertahan aktual tanpa replay; wajib rekonsiliasi receipt di billing benar + tautan/penutupan durabel hold asal, tanpa replay live |
| A11 | Registry bersama lintas DB | DEFERRED (owner butir 3) | Bukan izin kredit ganda; wajib sebelum settlement lintas billing otomatis tanpa review operator. Jangan bangun sekarang |
| A12 | Provider = atestasi operator | Residual | Bukan autentikasi provider; bukti provider independen tetap wajib per pelepasan |

## B. Rute, device, jeda legacy (ingress)

| # | Gerbang | Status | Bukti |
|---|---|---|---|
| B1 | Rute pertama aktual + urutan fallback g57/ZTE/Aquos | **UNKNOWN** | Inventaris berkas server tidak membuktikan rute; `actual_route_proven` selalu false |
| B2 | APK terpasang + antrean pending tiap device | **NOT RUN / UNKNOWN** | Inventaris device aktual belum dijalankan |
| B3 | Tree/rute v2New aktual kandidat | **UNKNOWN / NOT RUN** | Produksi berbentuk `bayarQR/`, bukan tree kandidat `paylist/`; paritas kandidat v2New belum terbukti |
| B4 | `LEGACY_PAUSE` di produksi | **FAIL (absent)** | Verifikasi segar 23:47 WIB: marker `paylist/LEGACY_PAUSE`, `paylist/C2_FENCE`, `bayarQR/LEGACY_PAUSE`, `bayarQR/C2_FENCE` ABSENT kedua billing. Marker hanya ada di kandidat — tidak bisa diandalkan sebelum port / sesudah rollback |
| B5 | Jeda rute eksternal durabel semua jalur penerima | **NOT RUN** | Wajib terbukti sebelum mutasi: antrean lestari, legacy tidak apply, tanpa hapus rute/kehilangan antrean; pulihkan hanya endpoint aman. Urutan owner: jeda hanya sesudah endpoint penerima aman terverifikasi |
| B6 | Rollback dengan ingress tetap dijeda | **UNKNOWN** | Notify audit80 tanpa route-hold/jeda: ingress baru sesudah rollback tidak aman (first-delivery legacy); antrean tidak di-replay, jangan buka legacy rentan |

## C. Baseline produksi segar (read-only 17 Des 23:47 WIB)

SSH tunnel cloudflared, kunci `muse_bridge`,
`UserKnownHostsFile` eksplisit; laptopgrt root
(`warganet-AOHAPPY`), stbjkt root (`warganet`). Hanya
hash/df/env-flag/SELECT agregat; tanpa secret tercetak.

| # | Gerbang | Status | Bukti segar |
|---|---|---|---|
| C1 | Hash baseline audit80 Warganet | PASS | notify `6e4682a853098f232309e1759f2be409fbf2dd77e763d79bf9476fdfe2eacebf`, containment_b `b73d71ff2a91072a7fb3ab01de4a3a2d87675853d0200372f16c30eb0d714dc5`, containment_release `9ec43cdf707edff983cef3a7c1602ddb02af688b6450c9fb8062e2fa78237d9a`, paylist_apply `90a9f75d595a413466f195f2482e243e33828f862769ea0013e92d960b0a623f`, checkout `ed539964…`, payment/index `2ab145ad…`, status-handler `bce5d809…`, finance/in `10206f0c…`, cust/in `0378f382…`, bayar+midtrans `706c14f3…`, history_proforma `b8825208…`, kode_unik_alloc `a4a870bf…` = 12/12 manifest rollback WG `248a2922e74c2900c8218d568fa65348c412e07ef4aec9517f771e2c1920025d`; guard kandidat ABSENT |
| C2 | Hash baseline audit80 v2New | PASS | bayarQR/notify `7569ac53d0f440e20f6711cf1dd5a2a7c07ae3c556ddda762d5873ae23b0813f`, qris_match `e49690901a2c892e49d063fcc0ab35b7cc054624fe41013ad1d0e5f17a552a8e`, containment_b `c87912cbc2b246bf758ff6c2e24fb3a71a61edddf0dd4e83977942163869013e`, containment_release `df559a95…`, qris_apply `d3dd6098…`, payment/index `797000d3…`, finance/in `99e45145…`, cust/in `bf92674e…` = manifest rollback v2New `e110869b16da02b10c6f39b3e253138d7068a4e9cd93adff45d51018868063d3`; guard ABSENT |
| C3 | Containment B ON | PASS (hash) | Berkas containment kedua billing = baseline audit62/80 persis (hardcoded); caller web/CLI/cron tidak diuji runtime malam ini |
| C4 | Checkout Midtrans OFF | PASS (env) | Tidak ada env flag checkout/enabled di container `warganet` maupun `v2New` (UNSET = OFF, konsisten audit79) |
| C5 | `min_writer_version=1` | **UNKNOWN produksi** | Seed staging/fence pra-DDL; tabel fence belum ada produksi (tabel WG 39, trigger 0; v2 41, trigger 0). Verifikasi seed wajib Fase 2 sesudah DDL |
| C6 | B14/CAPTURE false, D35 OFF, Tripay deferred, D19 owner | PASS tercatat | Tidak diverifikasi runtime segar malam ini; lestari per Audit84/owner |
| C7 | Log 918/919/920 | PASS segar | Kedua billing: 3 baris, `logged`, amount NULL, applied_at NULL (WG `paylist_log`, v2 `qris_notif_log`) |
| C8 | Matched-unapplied / ambiguous | PASS segar | 0 / 0 kedua billing |
| C9 | Disk laptopgrt `/` | PASS | Tersedia **424.556.318.720 B** (9% terpakai) |
| C10 | Disk stbjkt `/` | PASS bersyarat | Tersedia **2.694.266.880 B** (83%); rumus §4 checklist (dump+klon+temp ALTER+indeks/temp/undo/binlog per filesystem + margin ≥1 GiB) wajib dihitung ulang hari-H v2New, tanpa hapus backup |
| C11 | DDL belum jalan | PASS segar | WG tabel 39 trigger 0; v2 tabel 41 trigger 0 |

## D. Kohort, allowlist, registrasi

| # | Gerbang | Status | Bukti |
|---|---|---|---|
| D1 | Kohort `__default__` 49 ID | PASS segar | 49 = 35 NULL + 14 kosong (definisi owner), sama audit73/81; delta per ID 0 per audit81, enumerasi ulang agregat malam ini cocok |
| D2 | 36 yatim + 2 nonpositif | PASS tercatat | Tidak pernah auto-allocate/settle; snapshot hanya enumerasi ID eksplisit di jendela, tanpa backfill label |
| D3 | Eligible berkode | PASS segar | WG 4 UNPAID berkode; v2New 7 berkode — sama audit81; manual-lunas-eligible 0 kedua scope (audit81) |
| D4 | Grup duplikat eligible / ambigu kredit nol | PASS tercatat | Grup eligible 0 (audit81); hitungan segar hari-H tetap wajib F0 |
| D5 | Allowlist BANGKA produksi | **NOT RUN** | `REGISTRASI_PUBLIK_ROUTER=BANGKA` belum terpasang (= fail-closed); pasang Fase 3 v2New, render tepat BANGKA + 8 paket, Promo 50Mbps 169000 server-side, POST router lain/`__default__` ditolak. Gerbang hari-H v2New, bukan WG |
| D6 | Browser registrasi / race registrasi-vs-add_cust | **NOT RUN** | Residual Audit84; wajib tertutup atau registrasi terdampak dinonaktifkan sebelum v2New |
| D7 | Provenans kohort | PASS tercatat | Audit81 delta 0; kolom snapshot merchant produksi masih 0 pra-DDL |

## E. Deny / exporter

| # | Gerbang | Status | Bukti |
|---|---|---|---|
| E1 | Exporter legacy RO ter-stage nonaktif | PASS tercatat | Audit78: 20/0, superset EXPIRED diratifikasi owner (`audit76-ratifikasi.md`), tanpa mutasi EXPIRED; akun RO/kunci produksi belum dibuat (benar: hanya di jendela) |
| E2 | Cron deny produksi | **NOT RUN (belum aktif)** | laptopgrt `/etc/cron.d/` tanpa entri deny (segar); stbjkt ada `paylist-deny-refresh` = staging deV2, wajib diparkir eksplisit Fase 3 + cabut forced-command staging |
| E3 | Dua generasi deny segar manual di jendela | **NOT RUN** | Bukti meta DB generation +1 tepat, epoch naik, count/digest/FRESH, HMAC per arah, identitas sumber persis, grant RO scope host persis; gagal sumber = fail-closed, tanpa retry buta |
| E4 | Tick deny terjadwal pertama pasca-WG | **UNKNOWN** | Tick 00:07 usang (jadwal bergeser 05:00); jam tick pertama yang sah sesudah instalasi WG belum ditetapkan — wajib ditetapkan + pending closure (rc=0, generation +1, epoch naik, FRESH) sebelum F0 v2New |
| E5 | Kunci/HMAC/akun RO produksi segar | **NOT RUN** | Hanya dibuat di jendela; kunci staging tidak dipakai produksi |

## F. Backup, restore drill, sync, rollback

| # | Gerbang | Status | Bukti |
|---|---|---|---|
| F1 | Restore drill terisolasi aktual | **NOT RUN** | Feasibilitas PASS audit81 (instans socket/datadir sendiri, skip-networking, DB drill beda, disk 424,5 GB); aktual wajib PASS Fase 1 sebelum mutasi. Backup harian ≠ bukti restore |
| F2 | Dump final pasca-quiescence | **NOT RUN** | Fase 1B di jendela: 700/600 luar webroot, SHA256+ukuran, `gzip -t` PASS |
| F3 | Jeda backup 04:30 | **NOT RUN (terjadwal)** | Owner konfirmasi jeda backup 04:30 hanya urutan aman, pulihkan sesudah jendela/pembatalan. Urutan wajib: F0 PASS dulu → jeda entri persis (backup berkas cron dulu, catat jam/mode/owner/hash) → verifikasi tidak ada proses backup/sync berjalan → drill/quiescence → pulihkan persis walau NO-GO/abort, verifikasi run berikutnya/pending closure. Entri persis host backup 04:30 belum diverifikasi ulang malam ini |
| F4 | Jeda sync `*/30` laptopgrt2 | **UNKNOWN malam ini** | Entri tercatat audit75: `/etc/cron.d/laptopgrt2-sync` di laptopgrt2 (tujuan standby), arah laptopgrt→laptopgrt2. Tidak diprobe malam ini (di luar cakupan SSH register); wajib verifikasi ulang isi/hash skrip/sync terakhir sah di F0. Jeda hanya sesudah F0 PASS; pulihkan walau NO-GO |
| F5 | Paritas standby | **NOT RUN** | Sync pertama pasca-DDL diharapkan 70 tabel (39+31) — hitungan saja bukan paritas; definisi tabel/kolom/indeks/trigger + kompatibilitas restore wajib; laptopgrt2 bukan failover sebelum terbukti |
| F6 | Manifest rollback audit80 | PASS (dokumen) | WG `248a2922…` (12 hash + 20 ABSENT), v2New `e110869b…`; hash segar C1/C2 cocok |
| F7 | Uji rollback rantai penuh | **NOT RUN** | Uji iso hanya swap notify+containment (2 berkas), bukan rantai rollback penuh; wajib verifikasi baseline pra-port aktual, semua jalur terdampak, ingress dijeda selama rollback, paritas standby |
| F8 | Backup `.bak` luar webroot sebelum timpa | **NOT RUN** | Fase 3; mode/owner diverifikasi sesudah, bukan hanya `php -l` |

## G. Operator, topup, migrator, kapasitas

| # | Gerbang | Status | Bukti |
|---|---|---|---|
| G1 | Operator bernama + cadangan bernama otoritas tunggal | **FAIL (pending owner)** | Belum ditetapkan; saling eksklusif, review ≤24 jam, backlog terlihat. Tanpa nama = pelepasan lintas billing nonaktif |
| G2 | Topup manual saldo di luar tree | **FAIL** | Snapshot already-paid berbasis `pemasukan`; penyesuaian saldo manual di luar tree tidak tercakup. Wajib perlindungan setara atau nonaktifkan pelepasan terdampak |
| G3 | Migrator WG | PASS tercatat | Audit78 rerun PASS, audit79 rotasi PASS 07:18 WIB (password lama ditolak), grant 2 baris sempit; salinan CNF tercabut terhapus terverifikasi 22:54 WIB (Audit84), CNF aktif 600. Kredensial dipakai jendela lalu dicabut; backup/recovery dipertahankan |
| G4 | Hash DDL final + verify SQL 74 trigger | **NOT RUN malam ini** | Checklist mencatat DDL WG `f3556454…`/v2New `142007f6…` (terpotong); hash penuh persis wajib diverifikasi F0, berkas dilandingkan = berkas teruji |
| G5 | Anggaran disk per filesystem + durasi fase | **NOT RUN** | Rumus checklist §4 + durasi DDL/port/rollback terukur + cadangan recovery wajib muat jendela 60 menit; ALTER tak terbatas tidak dekat hard stop |
| G6 | Kapasitas F1 04:00–05:00 | **UNKNOWN** | Sesudah F0 ≤04:00: jeda rute eksternal + jeda sync + jeda backup 04:30 + restore drill aktual + quiescence/dump final sebelum mutasi 05:00 — belum ada jadwal menit-per-menit terkonfirmasi owner/auditor; jangan pakai deadline lama 21:45/22:25 |
| G7 | GO owner jendela | **Belum ada** | Persetujuan owner `7811695293` bersyarat port final, bukan eksekusi sekarang; GO terpisah wajib sesudah semua gerbang PASS |
| G8 | Callback Midtrans uji | **NOT RUN** | Tidak diubah (hash manifest sama Audit83); checkout tetap OFF |

## Urutan F0/F1 yang mengikat (18 Des)

1. **03:30–04:00 Fase 0 read-only.** Semua butir A–G dinilai ulang
   segar. Satu FAIL/UNKNOWN wajib / lewat 04:00 belum PASS =
   **jendela tidak dibuka, cron/rute/backup tidak dijeda**, tanpa
   reschedule otomatis.
2. **Fase 1 hanya sesudah F0 PASS:** jeda rute eksternal durabel
   (B5) + jeda sync persis (F4) + **jeda backup 04:30** (F3)
   urutan aman, lalu restore drill aktual PASS (F1),
   quiescence + dump final (F2). Drill/gate FAIL = tanpa mutasi,
   pulihkan cron/backup/sync persis, antrean lestari.
3. **05:00–06:00 jendela** hanya bila F1 PASS + GO owner (G7):
   DDL checkpoint → verify 74 trigger/seed min=1 → smoke kode
   lama → port manifest persis → deny dua generasi → smoke SAPI
   nyata → verifikasi pasca. DDL parsial bukan checkpoint
   kompatibel otomatis. Hard stop mutasi baru wajib ditetapkan
   sebelum F0 (belum tercatat untuk jadwal baru — UNKNOWN).
4. **Penutupan:** pulihkan sync/backup/cron, verifikasi run
   berikutnya atau pending closure tercatat (sync paritas F5,
   tick deny E4, backup berikutnya); antrean tertahan
   diselesaikan operator ≤24 jam, tidak di-replay otomatis.
5. **v2New 19 Des** hanya sesudah WG terverifikasi PASS +
   paritas standby + closure tick deny + gerbang sendiri
   (allowlist BANGKA D5, browser/race D6, drill sendiri).

## Kesimpulan

**Fase 0 per register ini: NO-GO.** Baseline produksi bersih dan
cocok audit80, kohort 49 utuh, containment ON, checkout OFF,
918/919/920 lestari — tetapi gerbang kritis re-audit `7813286930`
(A6–A10, B1–B6, F1, G1–G2) belum tertutup. Prioritas auditor:
jeda rute eksternal terbukti, restore drill aktual, dan
penonaktifan/serialisasi pelepasan yang bisa ditegakkan.
Produksi tidak dimutasi dari register ini.
