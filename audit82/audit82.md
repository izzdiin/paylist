# Audit82 — Karantina first-delivery QRIS fail-closed: oracle non-pembayaran terbukti, harness HTTP SAPI tree final PASS 33/0, GO bersyarat preflight bukan RELEASE

**Tanggal:** 17 Desember 2026 malam WIB (harness final 20:10–20:11 WIB).
**Status: GO bersyarat preflight, bukan RELEASE, RELEASE HOLD.**
Menjawab re-audit independen Audit81 NO-GO PR #8 7806657902 /
PR #7 7806660498. Produksi tidak dipatch, tidak ada POST pembayaran
nyata, fixture sintetis saja di staging terisolasi. Patch produksi
dan pembukaan jendela tetap memerlukan persetujuan owner terpisah;
satu FAIL Fase 0 = jendela tidak dibuka. Tanpa merge/pilot/capture/
replay/kirim live/charge dari catatan ini.

## Paket final — PASS staging terisolasi

Basis paket Audit81 28 berkas; hasil Audit82 29 berkas (1 baru +
6 diubah, tanpa DDL baru). Manifest final
`audit82-manifest-final.txt` 29 entri, SHA256
`da8e2b7bac4b7f4831c13a6770935964663689840ad793dab433d606cbcf311b`.
Manifest rollback `audit82-manifest-rollback.txt` 29 entri
(12 hash baseline produksi pasca-hotfix 09:05 + 17 ABSENT eksplisit
termasuk guard baru), SHA256
`1ef91dc2e849ada9e7dfc2cb42c41485402c4fc2b112c069e7b93e47317235d4`.
Patch persis `audit82-patch.diff` (7 berkas), SHA256
`aa06af12065e489cc15f3a8d553decfa9ed75e01f4aff16a3262b7c1bf7e78d4`.
`paylist/notify.php` final SHA256
`400c233f4bb30364adaee1229df86d8b842bf34e22fdc167cc7a64be2bfe1b4f`.
Harness HTTP sanitized `audit82-harness.php` SHA256
`ea94c259f20cffb3675ed1eb48e60781310bdb3104f0c901e9b0384f925a9b1d`
(secret hanya placeholder fixture, email `example.invalid`,
nomor fixture; tanpa secret/data pelanggan/payload asli).

Patch fail-closed hardcoded aktif, pola containment B: baru
`paylist/first_delivery_guard.php` (karantina durabel terverifikasi
baca-ulang, catatan berawalan tetap + SLA review ≤24 jam, alert
outbox menghormati konfigurasi alert); `paylist_match.php` tepat
1 kandidat eligible kini karantina `ambiguous` terikat kandidat
(klaim tereservasi, tidak di-rebind otomatis), nol auto-apply,
ambigu >1 karantina durabel, pencairan dikenal keputusan tahan,
duplikat dinilai ulang matcher dan hanya `logged` polos
0 kandidat yang boleh lanjut rute, provider bukti wajib eksplisit
untuk resolve/force-match/manual-release; `notify.php` ack hanya
sesudah karantina durabel, keputusan tahan dijawab `ambiguous`
(rantai berhenti), 0 kandidat tetap `logged` agar tidak menelan
pembayaran billing berikutnya, tidak ada panggilan apply dari
notify, dan INSERT `paylist_log` dibungkus try/catch (residual
11a di bawah); `paylist_apply.php` direct apply tanpa
operatorOverride selalu ditolak + dikarantina, termasuk
matched-unapplied sisa lama; `containment_b.php` +
`containment_release.php` pelepasan manual audited (aktor +
bukti + waktu + target + nominal persis + provider tercatat)
memanggil apply operatorOverride=true eksplisit, antrean
`--list` memuat karantina Audit82; `payment/index.php` teks
antrean karantina + SLA 24 jam + provider bukti wajib di UI.
Callback Midtrans terpisah terverifikasi signature, tidak diubah.

Semantik yang disengaja: pembayaran sah first-delivery ikut
dikarantina karena klasifikasi notifikasi tidak terverifikasi
provider, lalu dilepas manual berbukti provider independen
≤24 jam. Keamanan forwarding bergantung billing penerima juga
fail-closed; paket v2New adalah gerbang sendiri.

## Oracle sebelum fix — FAIL terbukti (mode before PASS 27 / FAIL 1)

Harness HTTP POST/SAPI asli terisolasi (2 tree salinan, 2 DB
skema-klon staging 96 tabel tanpa data, `php -S` SAPI asli,
POST JSON asli ke `/paylist/notify.php`): mode `before` atas
paket Audit81 PASS=27 FAIL=1. Oracle: teks non-pembayaran tanpa
frasa pencairan dengan tepat 1 kandidat eligible menghasilkan
HTTP 200 `match.status=matched, apply=ok`; payment PAID,
pemasukan +1, masa 5→35, outbox +2 — first-delivery
non-pembayaran melunasi. Forwarding lintas billing juga
mengkredit di billing kedua, dan direct apply baris
matched-unapplied non-pembayaran mengkredit. Satu-satunya FAIL
mode before adalah 11a: INSERT `paylist_log` gagal menghasilkan
HTTP 200 + fatal error HTML, bukan 5xx JSON (risiko
false-success di app). Mode `after` atas kode sebelum fix
PASS=21 FAIL=9 persis di oracle/duplikat/direct-apply/
forwarding/response-loss/11a — harness diskriminatif.

## Harness sesudah fix — PASS 33 / FAIL 0 atas tree final

Run antara atas tree fix semula PASS=32 FAIL=1, residual 11a
saja. Fix 11a: prepare/bind/execute insert `paylist_log`
dibungkus try/catch Throwable menjadi HTTP 500 JSON
`insert_failed_retry` (require duplicate dan karantina
pertahanan berlapis ikut try/catch), menghasilkan notify
`400c233f…`, manifest final `da8e2b7b…`, diff `aa06af12…`.
Rerun mode `after` atas tree final 17 Des 2026 20:10–20:11 WIB:
**PASS=33 FAIL=0, rc=0**, DB iso sisa=0, cleanup bersih,
918/919/920 sintetis lestari. Rinci: oracle karantina durable
`ambiguous, candidates=1, quarantined=true`, payment UNPAID,
pemasukan 0, poin/masa utuh, `applied_at` NULL, nol outbox
baru; duplikat/retry tepat 1 baris log nol kredit tambahan;
tanpa kandidat `logged` nol kredit; ambigu 2 kandidat
karantina nol kredit; pencairan dikenal `ambiguous +
quarantined` nol finansial; pembayaran sah karantina nol
finansial sebelum release, release tanpa bukti ditolak,
release berbukti tepat sekali, release/retry kedua nol kredit
kedua; manual-paid berkode + event nominal sama nol kredit
kedua; direct apply non-pembayaran dan matched-unapplied
ditolak nol finansial; forwarding wg `logged` (belum
memutuskan) lalu billing kedua karantina, nol finansial di
kedua billing, event durable tidak hilang; response-loss +
retry karantina tepat nol; 11a insert gagal HTTP 500
`{"ok":false,"error":"insert_failed_retry"}`, nol baris/kredit,
retry sesudah DB pulih tepat sekali; 11b apply gagal payment
tetap UNPAID, nol pemasukan, log durable, tanpa klaim sukses
palsu, pemulihan release berbukti tepat sekali tanpa kredit
ganda; tanpa secret 401, GET 405.

## Register gate

- PASS: oracle before terbukti (PASS=27 FAIL=1, bug matched+
  apply PAID); harness after tree final PASS=33 FAIL=0 rc=0
  20:10–20:11 WIB; manifest final 29 berkas `da8e2b7b…`;
  manifest rollback 29 entri `1ef91dc2…`; diff 7 berkas
  `aa06af12…`; notify final `400c233f…`; scan secret berkas
  terbit bersih (placeholder fixture saja); cleanup DB iso
  sisa=0.
- FAIL: tidak ada pada tree final. FAIL historis yang sudah
  diperbaiki dan dibuktikan ulang: 11a HTTP 200 fatal HTML
  menjadi HTTP 500 JSON.
- BLOCKED: patch produksi dan pembukaan jendela — menunggu
  penilaian Fase 0 auditor dan persetujuan owner terpisah.
- NOT RUN: patch/deploy produksi (produksi tidak dipatch);
  forwarding aplikasi Android nyata (disimulasikan aturan
  decided di harness); callback Midtrans (di luar cakupan
  harness B); tree asli v2New (instance kedua harness adalah
  salinan tree Warganet, DB terpisah); rerun harness
  fungsi-level Bagian A sesudah fix 11a (perubahan hanya jalur
  insert HTTP notify yang dicakup harness B; match/apply/
  containment fungsi-level tidak tersentuh); merge/pilot/
  capture/replay/kirim live/charge.

## Integrasi dan rollback (prosedur, belum dieksekusi ke produksi)

Pasang tree final utuh 29 berkas, jangan overlay sebagian:
`first_delivery_guard.php` dulu, lalu 6 berkas berubah,
verifikasi `sha256sum -c` manifest final 29/29 dan `php -l`
semua berkas di staging. Rollback ke manifest rollback
baseline pasca-hotfix 09:05 (bukan pra-hotfix) plus hapus
guard baru; baris karantina yang sudah tertulis tetap
`ambiguous` terikat dan hanya dilepas manual berbukti —
rollback kode tidak membuka auto-apply atas baris itu, tetapi
direct apply kode lama tetap risiko sehingga ingress
pause/tahan wajib prosedural selama pergantian kode, jangan
buka first-delivery rentan.

## Verdict

Bukti first-delivery Audit82 siap dinilai preflight: oracle
non-pembayaran satu kandidat yang semula matched+apply PAID
kini karantina fail-closed nol finansial, terbukti harness
HTTP SAPI PASS=33 FAIL=0 atas tree final. Status **GO
bersyarat preflight, bukan RELEASE**. Produksi tidak dipatch;
patch produksi dan jendela memerlukan persetujuan owner
terpisah sesudah penilaian Fase 0. RELEASE HOLD.
