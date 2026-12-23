# Audit84 — Integrasi C1–C5: no-rebind semua jalur + ack duplikat persis + tuple atomik + rute/jeda legacy/receipt lintas DB + kandidat final/rollback audit80, harness HTTP gabungan PASS 232/0, NO-GO/HOLD menunggu re-audit + Fase 0

**Tanggal:** 17 Desember 2026 malam WIB (harness final
terintegrasi 23:24–23:28 WIB).
**Status: PASS staging terisolasi atas satu tree gabungan
C1–C5; NO-GO/HOLD, RELEASE HOLD, bukan izin membuka
jendela, bukan izin merge/release/deploy/pilot.**
Menjawab re-audit independen Audit83 PR #8 7809491760 /
PR #7 7809489160 butir C1–C5 dan keputusan owner PR #8
7811695293 / PR #7 7811696486 butir 1/3/4/5. Produksi
tidak dipatch, tidak ada DDL baru, tidak ada pembayaran
nyata; fixture sintetis saja di staging terisolasi.
Satu FAIL/UNKNOWN Fase 0 = jendela tidak dibuka; bila
NO-GO 18 Des, tidak ada reschedule otomatis (owner
butir 5). Tanpa merge/pilot/capture/replay/kirim
live/charge dari catatan ini. Containment B tetap ON,
checkout OFF, B14/CAPTURE false, D35 OFF,
`min_writer_version=1`, Tripay deferred, baris
918/919/920 lestari.

**Jadwal owner tercatat:** Warganet **Jumat 18 Des
05:00–06:00 WIB, preflight/Fase 0 mulai 03:30,
Fase 0 ≤04:00**; v2New **19 Des 02:00–03:30 WIB hanya
sesudah Warganet terverifikasi PASS + gerbangnya
sendiri**. Port bersyarat owner butir 1 hanya bila
manifest final persis ini, rollback produksi aktual,
C1–C5 tertutup/kontrol setara terverifikasi, route
safety, restore drill PASS, semua preflight PASS, dan
owner GO jendela — catatan ini sendiri bukan GO.

## Paket gabungan — satu kandidat final dari basis Audit83

Basis `audit83-work/final` (29 berkas, manifest
`607544a2c0b3e09b47188c4ebada76d9fd5752c2e47b6f0ac6b9719f71c0a623`)
diintegrasikan dari C1–C3 (`audit84-c13/final`, 29
berkas, manifest bagian itu
`7a61208320bc3570d38c430743537368d8fb86a546e7339e4a9220d55c17ccd0`,
harness bagian itu 67/0 + regresi 126/0) dan C4–C5
(`audit84-c45/final`, 32 berkas, manifest bagian itu
`4d6d75acb1f4a2e9858341d1d372286af52a312850123b01089910e720d96757`,
harness bagian itu 38/0) menjadi satu tree
`audit84-final/final` (**32 berkas, 8 diubah + 3 baru,
tanpa DDL baru**).

- Manifest final `audit84-manifest-final.txt` 32 entri
  SHA256
  `c13c340ade8b2b62022c3191dba4e327ab6749bad1c80e13205df6683ffce882`
  (terverifikasi `sha256sum -c` 32/32 di container
  staging atas tree yang diuji, sebelum harness).
- Diff persis vs Audit83 `audit84-patch.diff`
  (11 berkas, 3331 baris) SHA256
  `de7f317240d059f01be07f5e913365142f68c50801b35b95973be955b9a8daf8`.
- Berkas berubah: `paylist/containment_b.php`,
  `paylist/containment_release.php`,
  `paylist/first_delivery_guard.php`,
  `paylist/notify.php`, `paylist/paylist_apply.php`,
  `paylist/paylist_match.php`,
  `paylist/paylist_rematch.php`, `payment/index.php`.
  Berkas baru: `paylist/cross_receipt_check.php`,
  `paylist/cross_receipt_guard.php`,
  `paylist/route_inventory.php`.

Integrasi 3-way merge (basis Audit83), konflik semantik
digabungkan bukan dipilih satu sisi:

- `containment_b.php` (satu-satunya konflik tekstual):
  gerbang receipt lintas DB C4 (semua pelepasan CLI
  belum diterapkan wajib `--cross-db` +
  `--cross-audit-log` luar webroot, keputusan ALLOW
  kedua DB + audit tertulis) dijalankan **sebelum**
  `paylist_release_reserve_common` C1 (no-rebind +
  tuple atomik + already-paid snapshot, transisi
  bersama web/CLI), sehingga penolakan cross = nol
  ikatan/klaim/kredit. Retry tuple sama milik log ini
  sendiri bukan blokir cross; retry applied dinilai
  `paylist_release_applied_check` C3 (identitas target
  persis sebelum ok idempoten).
- `first_delivery_guard.php`: predikat catatan operator
  terproteksi C1 (`release84 `/`release83 `/legacy,
  SQL + PHP, karantina/tahan biasa tidak menimpa
  catatan tuple, tidak me-rebind/melepas ikatan)
  dipadu inventaris/jeda legacy C4
  (`LEGACY_PAUSE`, catatan jeda route-hold).
- `notify.php`: jeda legacy C4 (event pembayaran
  ditahan ambiguous tak terikat durabel, pencairan
  tetap non-pembayaran, heartbeat `logged`) dipadu
  ack duplikat persis C2. Lem integrasi tambahan:
  duplikat selama jeda wajib payload persis tersimpan
  (`paylist_duplicate_payload_exact`: type/device/
  pkg/judul/teks/notif_time/nominal termasuk
  null-vs-0); payload beda = HTTP 500 park rute sama,
  tidak ack bersih, tidak forward — dibuktikan cek
  baru C4-2b2 di harness gabungan.

## Hasil uji persis — harness gabungan atas tree final

Runner `audit84-run-final.sh` di laptopgrt2, container
`warganet-staging`, DB iso sintetis `a84fin_wg_iso` +
`a84fin_v2_iso` (skema klon staging tanpa data), HTTP
SAPI asli `php -S` (multiworker pada harness C1–C3).
Lint PHP 11 berkas berubah/baru + 4 harness PASS;
manifest `sha256sum -c` 32/32 PASS sebelum harness.
Log mentah lengkap `audit84-harness-final.log` SHA256
`95ee9ca01a89cb25f5b000886a09dd751bfe015189d48d1229a50af86d8537c0`
(232 baris PASS, 0 FAIL):

- Harness C1–C3 teradaptasi (`audit84-harness-c13.php`
  SHA256
  `ec5d44bd989bf8ff377f40188bd2a98800c71e3042f057bbd0e4aba535a19d2d`):
  **PASS=67 FAIL=0** rc=0, 23:25 WIB. Oracle before
  bagian C1–C3 atas tree Audit83 sebelumnya
  PASS=28 FAIL=39 (bukan diulang di run gabungan ini).
- Regresi Audit83 B13 teradaptasi
  (`audit84-regression-b13.php` SHA256
  `0574083d42271704e2b48f669bf978456b3c236d746f829037fac51296a0c81d`):
  **78/0** rc=0, 23:26 WIB.
- Regresi Audit83 B45 teradaptasi
  (`audit84-regression-b45.php` SHA256
  `3fe4dc613b66172aec73e2f2247930daafb53e5cc6151df8938415418cdd4470`):
  **48/0** rc=0, 23:27 WIB.
- Harness C4–C5 teradaptasi + rollback audit80
  (`audit84-harness-c45.php` SHA256
  `10b5b0058181b7db76677cf6824fa87b0b262ef73de5e69085e8d4814194d329`):
  **39/0** rc=0, 23:28 WIB (38 cek bagian C4–C5 +
  cek integrasi C4-2b2 duplikat-beda-saat-jeda 500).
- Gabungan: **232/0**, semua rc=0. Cleanup
  terverifikasi: DB iso sisa=0, berkas container
  sisa=0, salinan host `/root/audit84-final` dihapus
  (sisa=0). Baris 918/919/920 lestari di kedua DB iso.

Adaptasi harness integrasi hanya yang diwajibkan
perilaku baru C4: semua `releaseCli` (C1–C3, B13,
B45) meneruskan `--cross-db=<DB billing lain iso>` +
`--cross-audit-log=/tmp/a84fin-cross-audit.jsonl`
(B45: parameter fungsi yang sama), DB billing lain
iso diklon kosong untuk harness satu-DB, nama DB iso
disatukan `a84fin_*`, dan `notif_time` fixture C4–C5
dibuat tetap agar duplikat adalah payload yang sama
persis (syarat C2). Tanpa adaptasi itu pelepasan CLI
ditolak fail-closed — dibuktikan cek C4-3b.

Run gagal bagian-bagian sebelumnya dicatat apa adanya
di laporan bagian (C4–C5 run1 32/6, run2 37/1 sebelum
perbaikan; oracle C1–C3 before 28/39) — bukan bukti
PASS run gagal, dan tidak disembunyikan.

## C1 — no-rebind bersama semua jalur release

Satu transisi reservasi bersama untuk web
manual-release, force-match, resolve, dan CLI
containment. Ikatan karantina kosong-atau-persis
payment+target; ikatan parsial/beda ditolak. Fixture
A terikat lalu kandidat B nominal sama lahir: HTTP
manual-release B, force-match B, resolve B, dan CLI B
ditolak nol ikatan/klaim/kredit/outbox baru; A tepat
sekali. Race HTTP B vs CLI A dan HTTP↔CLI tuple sama
terbukti barrier kunci DB + server multiworker.
`paylist_containment_b_quarantine` tidak menimpa
catatan tuple/keputusan durabel (CAS snapshot persis
+ predikat catatan terproteksi). Apply-lock
memverifikasi payment dan customer persis.

## C2 — ack duplikat durabel persis

Payload duplikat wajib persis tersimpan: type, device,
pkg, title, text, notif_time, dan amount termasuk
null-vs-0. Mismatch 500 park rute sama, tidak forward
— termasuk selama jeda legacy (cek integrasi
C4-2b2). Nominal null route-hold retry persis sesudah
response-loss stabil 200 ambiguous route_hold.
Keputusan tersimpan divalidasi status, pasangan
ikatan, payment/customer, nominal harapan, reason,
spent source, tuple operator, atau bukti settlement;
catatan karantina rusak diperbaiki CAS + readback
sebelum ack. Bentuk applied tanpa ikatan/ledger,
ikatan parsial, dan tuple rusak 500. Body tiap
respons 200 pada kasus duplikat dan konkurensi
diperiksa ambiguous/matched, tidak logged pembayaran.
Konkurensi nyata notify↔release memakai barrier kunci
payment, request ping selesai di worker lain selagi
release dan duplikat tertahan kunci DB, lalu tepat
satu kredit/masa/poin.

## C3 — tuple atomik, ledger race, paid_at immutable

Tuple durabel memakai struktur existing
`paylist_manual_operations` (`result_json` tuple
kanonis + SHA256 + settlement), disilangkan dengan
`paylist_manual_releases`, `paylist_evidence_bindings`,
baris `paylist_log`, payment, dan ledger — tanpa DDL
baru. `paid_at` wajib `Y-m-d H:i:s` zona Asia/Jakarta
dan tidak masa depan sama sekali; +1 detik, +300
detik, format invalid, dan suffix zona ditolak.
Tuple JSON/hash/catatan/manual-release/
evidence-binding/log-binding/payment-target yang
ditamper masing-masing ditolak fail-closed nol
kredit. Legacy binding tanpa tuple ditolak
rekonsiliasi eksplisit. CLI applied retry target salah
ditolak, target benar idempoten. Catatan tuple
dipertahankan persis melewati settlement reguler dan
topup; tuple settled, applied_at, kredit, masa/poin
atau saldo/history/hotspot, konsumsi ikatan, dan
outbox atomik dalam transaksi apply.

Already-paid: kredit manual unlinked dasar,
split/parsial, nominal harapan, dan ter-join invoice
lain UNPAID/PENDING/EXPIRED menahan release; ter-join
invoice lain PAID dan kredit sebelum invoice lahir
tidak menahan. Snapshot ID ledger masuk tuple; kredit
manual baru sesudah reservasi (injeksi langsung,
`manual_in` invoice lain, `manual_in` invoice sama)
tidak menghasilkan kredit kedua. Manual sesudah QRIS
settled untuk invoice sama dan invoice lain nominal
sama segera 409. Injeksi gagal pemasukan/hotspot dan
response-loss release recovery tuple sama tepat
sekali.

## C4 — inventaris rute, jeda legacy, receipt lintas DB

Inventaris produksi read-only 17 Des 22:55 WIB
(bagian C4–C5): kedua endpoint produksi masih legacy
audit80 (Warganet `paylist/notify.php` `6e4682a8…` +
`containment_b.php` `b73d71ff…`; v2New
`bayarQR/notify.php` `7569ac53…` +
`qris_match.php` `e4969090…` +
`containment_b.php` `c87912cb…` = baseline audit80
pasca-09:05 persis; guard kandidat ABSENT; tree v2New
aktual berbentuk bayarQR, bukan tree kandidat
paylist). Rute pertama aktual + urutan fallback + APK
terpasang tiap device **UNKNOWN / NOT RUN** —
inventaris berkas server saja tidak membuktikan rute
(`actual_route_proven` selalu false dari
`route_inventory.php`).

Jeda legacy `paylist/LEGACY_PAUSE`: event pembayaran
dicatat durabel lalu ditahan ambiguous tak terikat
ack ambiguous + `legacy_pause=true`, nol matcher/
binding/kredit, antrean aplikasi terkuras ke antrean
operator server; duplikat persis baris tertahan
ambiguous tanpa mengubah ikatan/catatan, duplikat
payload beda 500; baris sudah diterapkan idempoten
matched; pencairan dana tetap non-pembayaran;
heartbeat/test tetap `logged`. Aksi web
`paylist_rematch.php` dibekukan 409 `legacy_pause`;
baris route-hold/jeda tidak pernah dilepas/di-rematch
lewat web (409 `cross_billing_cli_only`) — hanya CLI
containment. Pencabutan jeda tidak melunasi/replay:
duplikat dedupe sama menilai ulang route-hold →
karantina terikat kandidat yang lahir, lalu
pelepasan operator berbukti. Urutan SOP owner butir
5: pasang jeda hanya sesudah endpoint penerima aman
terverifikasi; verifikasi inventaris + backlog
sebelum/sesudah; pulihkan hanya sesudah kandidat
terpasang + hash manifest cocok + smoke; antrean
tertahan diselesaikan operator ≤24 jam, tidak
di-replay otomatis ke legacy.

Receipt lintas DB (registry bersama ditunda, owner
butir 3): `cross_receipt_guard.php` + CLI
`cross_receipt_check.php` (CLI saja, read-only kedua
skema) mencari ikatan di `paylist_evidence_bindings`,
`paylist_manual_releases`, `paylist_receipt_claims`
(`shopee:<digit>`), `paylist_evidence_watch` di KEDUA
DB; keputusan `ALLOW_OPERATOR_SINGLE` /
`BLOCK_OTHER_DB` / `BLOCK_CURRENT_DB` /
`BLOCK_UNVERIFIABLE`; tanpa aktor/provider/paid_at/
nominal/DB-lain, DB sama, atau tabel tak terbaca =
BLOCK fail-closed; audit JSONL di luar webroot (hash
receipt saja) wajib tertulis. Gerbang di
`paylist_containment_b_release` berlaku **semua**
pelepasan CLI belum diterapkan atas akun lintas
billing, sebelum ikatan apa pun (integrasi: sebelum
reserve C1). Sintetis receipt sama kedua DB terbukti
tidak kredit ganda melalui workflow yang diizinkan
(C4-3b–3f), dan receipt sah billing lain selesai
tepat sekali (C4-4a/4b). Tanpa akses read-only DB
billing lain, pelepasan CLI tertahan fail-closed
(sengaja).

SOP otoritas tunggal (owner butir 3): satu operator
bernama + satu cadangan bernama (owner menetapkan
nama; **belum ditetapkan di paket ini**), bukti
provider independen + cek ledger/receipt kedua DB +
audit durabel sebelum kredit, kepemilikan ambigu =
karantina, review ≤24 jam, backlog terlihat di
antrean/inventaris. Registry bersama tetap wajib
sebelum settlement lintas billing otomatis tanpa
review operator. Residual jujur: pelepasan web atas
baris karantina terikat own-billing tidak memeriksa
DB lain di kode — SOP mewajibkan checker CLI + audit
sebelum pelepasan manual apa pun; bila kontrol itu
tidak bisa ditegakkan, nonaktifkan pelepasan lintas
billing.

## C5 — kandidat final + rollback baseline audit80

Manifest final 32 berkas di atas; harness
memverifikasi hash tree iso = manifest (C5-1) dan
runner `sha256sum -c` 32/32 sebelum harness.

- Rollback WG `audit84-manifest-rollback-wg-audit80.txt`
  32 entri (12 hash produksi pasca-09:05 audit80 + 20
  ABSENT eksplisit termasuk 3 berkas baru) SHA256
  `248a2922e74c2900c8218d568fa65348c412e07ef4aec9517f771e2c1920025d`.
- Rollback v2New
  `audit84-manifest-rollback-v2new-audit80.txt` jalur
  bayarQR dari inventaris produksi read-only (notify/
  qris_match/containment audit80 + ABSENT guard)
  SHA256
  `e110869b16da02b10c6f39b3e253138d7068a4e9cd93adff45d51018868063d3`.
  Ini baseline terinventaris, bukan bukti tree
  kandidat v2New terpasang/teruji.
- Uji rollback iso (di harness gabungan): swap
  notify+containment ke berkas audit80 asli (hash
  baseline terverifikasi), restart SAPI (opcache),
  duplikat route-hold ack `ambiguous` lestari nol
  kredit, heartbeat `logged`; kandidat dipasang lagi
  → route-hold menilai ulang terikat. Notify audit80
  tanpa route-hold/jeda: **ingress event baru sesudah
  rollback tidak aman** (first-delivery legacy) —
  rollback wajib dengan ingress tetap dijeda (jeda
  rute/infrastruktur), antrean tidak di-replay, jangan
  buka legacy rentan.
- Regresi terarah di harness gabungan: pencairan
  audit80 1 kandidat, nonpay karantina, EXPIRED
  berkode retensi D36 karantina + release tepat
  sekali, heartbeat/duplikat, UI antrean render label
  ROUTE-HOLD/LEGACY-PAUSE, 918/919/920 lestari kedua
  instance. Callback Midtrans/status-handler tidak
  diubah (hash manifest sama Audit83); uji callback =
  NOT RUN di sini.

## Migrator CNF (owner butir 4) — status tercatat

Salinan CNF migrator yang tercabut sudah terhapus dan
terverifikasi 22:54 WIB; CNF aktif mode 600, login
PASS, grant 2 baris; 918/919/920 lestari. Kredensial
migrator sempit yang valid dipakai jendela dan
dicabut sesudah selesai; backup DB dan artefak
recovery dipertahankan. Tidak ada penghapusan luas.

## NOT RUN / residual / gerbang — jujur

- **NOT RUN:** unknown DB commit-ack sesudah
  reservasi/settlement. Tidak disimulasikan pada
  batas commit-ack DB; HTTP response-loss yang diuji
  bukan bukti unknown-commit. Bila tidak aman dilatih,
  pelepasan terkait tetap dinilai auditor/owner.
- Inventaris device aktual (g57/ZTE/Aquos: urutan
  rute, fallback, versi APK, antrean pending)
  **NOT RUN**; rute aktual UNKNOWN.
- Tree/rute v2New aktual kandidat **NOT RUN**;
  endpoint produksi kedua billing masih legacy
  audit80; paritas kandidat v2New belum terbukti.
- Akses read-only lintas DB produksi untuk checker
  (kredensial/transport antar-host) belum
  diprovisikan; uji iso kedua DB satu server.
- Operator + cadangan bernama otoritas tunggal belum
  ditetapkan owner; pelepasan web own-billing
  bergantung SOP checker CLI + audit (lihat C4).
- Browser UI/registrasi, race registrasi-vs-add_cust,
  provenans kohort `__default__`, allowlist BANGKA
  produksi hari-H, callback Midtrans, drill
  backup/restore terisolasi, register Fase 0 kumulatif:
  **NOT RUN di paket ini** — gerbang Fase 0/F1
  terpisah, bukan diklaim PASS. Backup harian bukan
  bukti restore.
- Reservasi tuple yang apply-nya tertahan kredit
  manual baru tetap reserved sampai ledger
  direkonsiliasi; retry tuple sama tetap fail-closed.
  Binding legacy Audit83 reserved tanpa tuple Audit84
  tidak bisa ordinary release sesudah paket ini;
  wajib rekonsiliasi eksplisit.
- Topup: snapshot already-paid berbasis `pemasukan`;
  penyesuaian saldo manual di luar tree tidak
  tercakup snapshot itu. Tuple topup sendiri atomik
  dan teruji.
- Provider adalah atestasi operator, bukan
  autentikasi provider.
- Metadata lock-wait InnoDB tidak terbaca user staging
  (`lock_waits_err`/`trx_err` di log bagian C1–C3);
  bukti overlap memakai barrier kunci DB, socket/
  proses belum selesai, ping worker lain selesai, dan
  hasil akhir tepat sekali.
- Scan secret atas berkas terbit bersih: hanya
  placeholder fixture sintetis (`AUDIT84-fixture-*`,
  `AUDIT83-fixture-*`), tanpa kredensial/secret/data
  pelanggan nyata.

## Permintaan

Mohon re-audit independen Audit84 (C1–C5) sebelum
Fase 0 18 Des 03:30 WIB. Verdict pekerja: **PASS
staging terintegrasi 232/0; NO-GO/HOLD** sampai
re-audit + route safety aktual + restore drill +
register Fase 0 + owner GO terpenuhi. Produksi tidak
dipatch dari catatan ini; tanpa merge/release/pilot/
DDL/capture/replay/kirim live/charge.
