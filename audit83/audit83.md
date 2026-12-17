# Audit83 — Integrasi B1–B5: tuple release atomik + already-paid hold + injeksi/unknown-commit + route-hold lintas billing + CAS/ack durabel persis, harness HTTP SAPI gabungan PASS 126/0, NO-GO malam ini bukan RELEASE

**Tanggal:** 17 Desember 2026 malam WIB (harness final
21:20–21:22 WIB).
**Status: PASS staging terisolasi atas tree gabungan; NO-GO
malam ini, RELEASE HOLD, bukan izin membuka jendela.**
Menjawab re-audit independen Audit82 PR #8 7808221531 /
PR #7 7808219461. Produksi tidak dipatch, tidak ada DDL baru,
tidak ada POST pembayaran nyata; fixture sintetis saja di
staging terisolasi. Patch produksi/jendela memerlukan
persetujuan owner terpisah dan re-audit Audit83; satu FAIL
Fase 0 = jendela tidak dibuka. Tanpa merge/pilot/capture/
replay/kirim live/charge dari catatan ini.

**Jadwal owner tercatat:** Warganet **Jumat 18 Des
05:00–06:00 WIB, preflight 03:30, Fase 0 ≤04:00**; v2New
**19 Des 02:00–03:30 WIB sesudah Warganet terverifikasi**.
**NO-GO malam ini** (17 Des); **sync tidak dijeda**.

## Paket gabungan — satu tree dari basis Audit82

Basis `audit82-work/final` (29 berkas, manifest
`da8e2b7bac4b7f4831c13a6770935964663689840ad793dab433d606cbcf311b`)
diintegrasikan dari B1–B3 (`audit83-work-b13/final`, harness
bagian itu 66/0) dan B4–B5 (`audit83-work-b45/final`, harness
bagian itu 48/0) menjadi satu tree `audit83-work/final`
(29 berkas, 8 berubah, tanpa DDL baru). Manifest final
`audit83-manifest-final.txt` 29 entri SHA256
`607544a2c0b3e09b47188c4ebada76d9fd5752c2e47b6f0ac6b9719f71c0a623`
(terverifikasi `sha256sum -c` 29/29). Manifest rollback ke
tree Audit82 `audit83-manifest-rollback.txt` 29 entri SHA256
`da8e2b7bac4b7f4831c13a6770935964663689840ad793dab433d606cbcf311b`
(= manifest final Audit82 persis, terverifikasi 29/29 atas
tree Audit82). Diff persis vs Audit82 `audit83-patch.diff`
(8 berkas, 2184 baris) SHA256
`ac4b43f8423560d88dcdeceacf821173bf79be7871f698ef4dbf39314a69b96d`.
Berkas berubah: `paylist/paylist_match.php`,
`paylist/containment_b.php`, `paylist/containment_release.php`,
`paylist/paylist_apply.php`, `payment/index.php` (tumpang
tindih kedua bagian), `paylist/paylist_rematch.php` (B1),
`paylist/first_delivery_guard.php` + `paylist/notify.php` (B4/B5).

Integrasi 3-way merge (basis Audit82), konflik semantik
digabungkan bukan dipilih satu sisi:

- `containment_b.php`: transaksi tuple B1/B2/B3 (log+payment
  `FOR UPDATE`, ikatan bukti + ikatan pelepasan + transisi +
  catatan tuple satu transaksi, already-paid hold, retry tuple
  sama idempoten) dipadu no-rebind B5 (ikatan karantina
  tereservasi ke payment/pelanggan lain ditolak) + CAS UPDATE
  ikatan kosong-atau-persis + baca-ulang persis
  status/ikatan/applied_at/catatan tuple di dalam transaksi
  yang sama sebelum commit.
- `paylist_apply.php`: catatan tuple `release83 …`
  dipertahankan dalam transaksi settlement (B1/B3) dipadu
  kunci baris log `FOR UPDATE` + verifikasi matched terikat
  persis + CAS penanda `applied_at` tepat satu baris (B5);
  direct apply tanpa operatorOverride ditolak dan tidak
  menurunkan baris matched hasil bind release operator.
- `paylist_match.php`: helper tuple/already-paid B1/B2 dipadu
  route-hold B4 + CAS/baca-ulang persis cabang tahan +
  duplikat durabel persis B5. Lem integrasi: catatan tuple
  `release83 …` dikenali ikatan operator B5
  (`paylist_fd_is_operator_bind_note`), sehingga duplikat
  matcher (termasuk nominal tak konsisten), rematch
  containment, dan mark-loser tidak menurunkan/menimpa baris
  matched terikat tuple; verifikasi tuple sesudah
  response-loss tetap terbaca persis.
- `containment_release.php`/`payment/index.php`: `--provider`
  wajib + input `paid_at` wajib (B1) dipadu antrean semua
  keputusan tahan tertua dulu + total/paging + label
  ROUTE-HOLD (B4/B5).

## B1 — provider/receipt/tuple semua jalur release

Semua jalur release QRIS (web resolve/force-match/
manual-release ber-sesi admin+CSRF+role, CLI containment)
mewajibkan di server: aktor bernama, provider eksplisit
`shopeepay|gopay|lainnya` ternormalisasi, referensi bukti
ternormalisasi valid (kosong/terpencar/ambigu/terlalu
pendek/panjang ditolak), `paid_at` `Y-m-d H:i:s` tidak di
masa depan, invoice + nominal persis. Receipt ternormalisasi
unik lintas semua jalur release dalam cakupan akun/billing
ini; ikatan bukti + ikatan pelepasan + transisi log + catatan
tuple (aktor/provider/hash bukti/paid_at/invoice/nominal/
target) commit satu transaksi, konsumsi ikatan + pemasukan
atomik di transaksi apply. Competing release receipt sama
(varian kapital/tanda baca, lintas CLI↔HTTP, digit lintas
provider) ke invoice beda ditolak nol kredit kedua; retry
tuple sama persis idempoten, tuple berbeda ditolak; `ok`
hanya bila benar-benar diterapkan.

Residual jujur: pilihan provider (termasuk `lainnya`) adalah
atestasi operator atas bukti independen yang diverifikasi di
luar notifikasi — kode tidak memverifikasi API provider.
Keunikan receipt lintas DB billing terpisah (WG vs v2New)
tidak bisa ditegakkan tanpa registry bersama; mitigasi
forwarding-nya route-hold B4 di bawah, bukan registry.
`paylist/cb_release.php` (callback Midtrans) bukan jalur
release QRIS, tidak diubah.

## B2 — Dudin manual-credit/payment eligible

Untuk payment berkode UNPAID, PENDING, dan EXPIRED (retensi
D36 valid) dengan kredit manual sudah ada sedangkan payment
tetap eligible satu kandidat: notify menjawab `ambiguous`,
log durabel tertahan ledger-manual + klaim karantina legacy
per-event, nol kredit/poin/masa/outbox kedua. Release receipt
manual yang sama ditolak; release bukti beda (already-paid)
juga ditolak di CLI dan HTTP sampai pemasukan manual
direkonsiliasi (tutup invoice tanpa kredit kedua).
Penegakan di semua jalur release; kredit manual ter-join
invoice lain yang sudah PAID bukan hold ini.

## B3 — injeksi aktif + unknown commit/response-loss

Injeksi trigger INSERT ikatan bukti saat HTTP manual-release:
HTTP 200 `ok=false, applied=false` persis, karantina utuh,
nol ikatan/efek; dicabut → retry tuple sama tepat sekali,
retry lagi idempoten, paid_at beda ditolak. Injeksi INSERT
`pemasukan` saat HTTP/CLI release: `ok=false` persis, nol
kredit/PAID/poin/masa, tuple tereservasi, competing receipt
sama ke invoice lain ditolak selagi tereservasi; dicabut →
recovery tuple sama tepat sekali, ikatan terkonsumsi.
Response-loss HTTP release: commit tepat sekali, catatan
tuple utuh; retry tuple sama idempoten, bukti beda ditolak.

## B4 — lintas billing fail-closed: durable route hold

Forwarding 0-kandidat dicabut (hardcoded). Event pembayaran
0 kandidat eligible (termasuk tanpa nominal) di-route-hold
durabel `ambiguous` tak terikat di billing pertama yang
menerima, catatan `audit83 route-hold lintas billing:…`,
dijawab `ambiguous` sehingga rantai rute berhenti — tidak
diteruskan ke billing berikutnya yang belum terbukti
fail-closed. Event tidak drop: baris `paylist_log` +
route-hold + antrean operator SLA ≤24 jam; duplikat/retry
menilai ulang route-hold dan kandidat yang lahir kemudian di
billing yang sama bertransisi CAS ke karantina terikat.
Tepat 1 kandidat karantina terikat, ambigu >1 karantina tak
terikat, direct apply tanpa operatorOverride ditolak +
dikarantina CAS (termasuk matched-unapplied legacy). Baris
route-hold/karantina `ambiguous` tetap dijawab `ambiguous`
pada kode rollback Audit82 (tidak forward); rollback ke kode
pra-guard tetap wajib ingress pause prosedural.

Batas bukti: rantai rute sintetis dua instance kandidat
(wg+v2, tree gabungan sama) membuktikan v2-first dan WG-first
berhenti di billing pertama, nol finansial kedua billing,
billing kedua tanpa log event. Tree v2New aktual, urutan
rute terpasang, dan versi APK terpasang **NOT RUN** —
route-hold hanya melindungi bila paket ini terpasang di rute
pertama yang menerima event (atau rute legacy
dimatikan/dijeda atas izin owner). Jangan buka Warganet
selama rute pertama aktual belum terbukti memakai hold ini
atau kandidat v2New aktual terbukti fail-closed.

## B5 — CAS/row lock, ack durabel persis, 5xx park

`paylist_fd_quarantine` UPDATE CAS (applied_at NULL, ikatan
kosong-atau-persis, status+catatan snapshot) + baca-ulang
persis; karantina terikat tidak di-rebind
duplikat/matcher/direct-apply. Cabang
pencairan/spent/dugaan: transisi tahan CAS snapshot +
baca-ulang persis, gagal = `durable=false` bukan fallthrough.
Duplikat tak ditemukan/status tak dikenal/applied tanpa
ikatan matched = `durable=false`; notify ack hanya atas
`durable=true`, selain itu HTTP 500 park rute sama (retry
dedupe sama, tidak forward). Release containment no-rebind +
bind CAS + baca-ulang persis sebelum apply (terpadu tuple B1
di atas). Apply operator mengunci baris log `FOR UPDATE`
(urutan kunci nominal → log), memverifikasi matched terikat
persis + belum diterapkan, penanda applied CAS tepat satu
baris; kalah konkuren = rollback nol kredit. Antrean
operator CLI `--list --limit/--offset` dan
`payment/index.php?paylist_page=N`: semua baris belum
diterapkan ambiguous/logged/matched/spent tertua dulu +
total + paging, label ROUTE-HOLD/AMBIGU/SPENT + catatan
terlihat. Alert D35 tidak diaktifkan; permukaan durabelnya
antrean ini, SLA ≤24 jam.

## Harness gabungan dan hasil persis

Harness kedua bagian diadaptasi ke tree gabungan (tanpa
melemahkan asersi lama; lint diperluas ke 8 berkas berubah;
cek silang X1–X3 ditambah: duplikat/direct-apply vs tuple
tereservasi, no-rebind dengan tuple valid, route-hold
dilepas tuple). HTTP SAPI asli (`php -S`) di container
warganet-staging laptopgrt2, DB iso sintetis
`a83int_b13_iso`/`a83int_wg_iso`/`a83int_v2_iso` (skema klon
staging 96 tabel, tanpa data), tree salinan terisolasi, sesi
operator + CSRF HTTP, CLI containment asli, rantai rute
sintetis dua instance, injeksi trigger, konkurensi proses
nyata, render SAPI antrean operator. DB staging hanya dibaca
skemanya; produksi tidak disentuh.

Hasil final 17 Des 2026 21:20–21:22 WIB, log SHA256
`0a075bf185cbda6cd7f8bda406c7ac964aa490e2d5914b4c44238dca8470afad`:

- **TOTAL AUDIT83-INTEGRASI-B13 PASS=78 FAIL=0**
  (66 asersi B1–B3 asal + 2 lint tambahan + 10 cek silang X).
- **TOTAL AUDIT83-INTEGRASI-B45 mode=after PASS=48 FAIL=0**.
- Gabungan **PASS=126 FAIL=0**, rc kedua harness 0, cleanup
  terverifikasi DB iso sisa=0, berkas container sisa=0,
  salinan host laptopgrt2 dibersihkan, 918/919/920 lestari.

Harness sanitized terbit: `audit83-harness-b13.php` SHA256
`72ab489d7833446fd4381358bb643704d410241d2922c9d7976d3552bca45d67`,
`audit83-harness-b45.php` SHA256
`0f33d4e2e5751b058e85777c37ad633b0cdd27c514b59baa6e2e8cf004ce53c4`
(secret hanya placeholder fixture `AUDIT83-fixture-…`, email
`example.invalid`, nomor fixture; tanpa secret/data
pelanggan/payload asli). Run integrasi pertama B4–B5 FAIL
14/34 karena server `php -S` sisa run lama di port
18184/18185 (docroot iso sudah terhapus) menjawab 404 —
bukan kegagalan tree; server sisa dimatikan, port harness
diganti segar, run berikutnya dan run final PASS persis di
atas. Kegagalan run pertama dicatat apa adanya, bukan bukti
PASS.

NOT RUN: tree/rute/APK v2New aktual, klik browser UI (render
SAPI saja), regresi penuh Audit82 di luar harness terarah
B1–B5+X ini, drill restore/F0 register. Status: B1–B5
staging PASS atas tree gabungan ini; pembukaan jendela tetap
**NO-GO malam ini** sampai re-audit Audit83 + gate Fase 0
preflight Jumat 03:30/≤04:00 + bukti rute pertama aktual
diputuskan owner/auditor. Produksi tidak dipatch.
