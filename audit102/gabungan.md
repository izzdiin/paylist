# Audit102 integrasi final — kandidat terpaku R1+R2+v2

Tanggal: 19 Des 2026. Bahasa: Indonesia.
Status keseluruhan tetap **NO-GO / RELEASE HOLD, release OFF**.
Produksi tidak dimutasi dan tidak di-query; staging live
tidak diubah. Bukti iso sintetis laptopgrt2 saja. Tanpa
merge/deploy/pilot/live/publish/post PR dari bagian ini.

Dasar: re-audit audit101 `review-7865145219.txt`
(head `2e3d30cd…`, manifest `7bbe07e9…`), R1 99/0
(`r1.md`), R2 126 PASS/10 VULN fase lama (`r2.md`),
v2 59/0 (`v2.md`). Angka bagian tidak dijumlahkan sebagai
cakupan independen; suite terintegrasi di bawah adalah
bukti kandidat terpaku yang sama.

## Kandidat terpaku

Basis kandidat audit101 + patch R1 + kontrak R2 +
paritas v2, dibangun reproduksibel `build-integrated.py`
+ `adapt-runners.py`, delta `integrated.patch`
`0c9ee515…` terhadap kandidat audit101:

- `candidate/final/paylist/paylist_match.php` `b98c2064…`
  = R1 `c24e9408…` + jangkar watch auto lewat prosedur
  tervalidasi R2 (fallback INSERT hanya writer).
- `candidate/final/bayarQR/qris_match.php` `52c85b43…`
  = v2 `322d15db…` + jangkar watch prosedur R2 + cermin
  R1 v2: ops-state tri-state (fallback view hanya
  penolakan izin), hash tuple kanonis penuh
  `tuple_recomputed_sha256` wajib `hash_equals` 64 hex,
  bentuk settlement persis, ikatan binding/release
  log persis. Validator lama operator tidak diubah.
- `candidate/final/bayarQR/notify.php` `0a680d2a…`
  (v2), `first_delivery_guard.php` warisan `fe7c5fc2…`,
  helper WG `c2_fence.php`/`disburse_guard.php` kini
  eksplisit di kandidat (sebelumnya hanya warisan tree).
- `candidate/principal-delta.sql` `b1ec4852…`: WG R1
  (fungsi DEFINER hash kanonis + view) + cermin v2
  (`qris_notify_tuple_recomputed_sha256` atas
  `qris_release_operations`), TANPA grant INSERT watch
  langsung kedua billing; diganti prosedur
  `paylist_notify_watch_anchor`/`qris_notify_watch_anchor`
  (account tetap `warganet`/`netter-shopeepay` dari
  `qris_evidence_account()` kode aktual — menutup
  `<account_v2>` UNKNOWN R2; provider `auto`, target 0,
  digit persis receipt_ref log belum ter-apply, SIGNAL
  1644 selain itu).
- **Akun DEFINER terpisah minimal** (bukan writer
  authority): SELECT tabel dasar view/fungsi, SELECT
  kolom log prosedur, INSERT kolom watch, EXECUTE
  rutinnya sendiri. Tanpa UPDATE/DELETE/DDL. Ini wajib:
  grant EXECUTE ke writer melanggar whitelist
  DML-scoped authority dan release BLOCK
  `BLOCK_PIN_MISMATCH` (terbukti composed run1
  `principal-run1.log`, 47/19).
- **Perbaikan collation**: parameter fungsi
  `p_key CHAR(64) CHARSET ascii` + banding `BINARY`,
  `p_digits` ascii + receipt BINARY. Tanpa ini DB
  `utf8mb4_general_ci` + kolom `utf8mb4_uca1400_ai_ci`
  = illegal mix collations, exception tertelan handler
  fungsi, recomputed NULL, ACK sesudah settle 500 park
  (terbukti composed run2 `principal-run2.log` 57/9 +
  repro minimal; R1 iso tidak menangkapnya karena DB
  iso R1 se-collation dengan tabel). Fail-closed, bukan
  false-ACK, tetapi wajib diperbaiki sebelum provisi.
- `candidate/validated-watch-contract.sql` `694328b7…`
  jalur migrasi bila delta audit101 sudah terpasang
  (REVOKE INSERT watch + prosedur, account v2
  terkonfirmasi). `candidate/revoke-rawkey-v2.sql`
  `136c60bc…` tetap terpisah sesudah composed hijau.
- Label T1/G1 final-topup diperbaiki: assert bound
  fields `candidates=1`, `quarantined=true`,
  `matched_id_pelanggan`/`matched_id_payment` persis —
  bukan lagi label route-hold (output aktual memang
  terikat sejak audit101).

## Hasil suite terintegrasi (satu kandidat, iso laptopgrt2)

WG MariaDB 10.11.14, v2 MariaDB **10.5.28** di semua
suite (gabungan/topup/principal v2 kini 10.5.28 +
collation skema deV2 `uca1400`→`general_ci` seperti
audit100/v2; collation host v2 aktual tetap residual),
TLS, principal notify aktual, executor/non-executor,
sink CAS, invarian 918/919/920, nol dispatch, cleanup
container/network/secret sisa 0 tiap suite:

- **Principal 66/0** (`principal-run8.log` `cfbb8d61…`,
  runner 21/0 harness 45/0): termasuk R8 ACK sesudah
  settle, R8g/R8h mutasi `candidates`/
  `ledger_snapshot_ids` saja hash tersimpan utuh =
  500 park nol efek, R8i pulih ACK 200, S1 jangkar
  watch Shopee lewat prosedur principal.
- **Gabungan 57/0** (`gabungan-run1.log` `a3b506d9…`,
  runner 21/0 harness 36/0).
- **Topup 45/0** (`topup-run1.log` `c74bc3b6…`,
  runner 21/0 harness 24/0), T1/G1 bound di atas.
- **v2 62/0** (`v2-run2.log` `8dba68be…`, runner 27/0
  harness fase1 27/0 + fase2 8/0): N13/N14 mutasi
  candidates/snapshot v2 = 500 park, N15 pulih 200,
  grant lama dipertahankan fase1 lalu revoke raw-key
  persis fase2 jalur view, jeda legacy, UNKNOWN,
  Shopee sintetis + pkg `id.co.shopee.pay` tanpa
  receipt/watch (G1/G2, apa adanya).

Riwayat gagal dicatat jujur: principal run1 47/19
(EXECUTE ke writer → BLOCK authority), run2–run7 57–58/9
(collation recomputed NULL; run3–run7 diagnostik),
v2 run1 23/26 (overlay `first_delivery_guard.php`
permission 600 dari docker cp, chown terlewat —
runner diperbaiki, bukan kandidat). Run final di atas
atas berkas terkirim.

## Residual / NOT RUN

1. Pkg Shopee aktual g57 tetap UNKNOWN; receipt/watch
   hanya lahir bila pkg mengandung `shopeepay`.
   Custody merchant/account/provider hold-only.
2. Grant lebar pra-ada audit94 (payment/log UPDATE,
   retention/merchant/generasi/tombstone tulis v2,
   ingress log principal) tidak ditutup delta ini;
   principal kompromi masih bisa menyisip log palsu
   lalu menjangkar lognya sendiri — tertahan terlihat
   operator, bukan settlement. View hash bisa di-scan
   principal (SHA enumerable = pseudonim, bukan rahasia).
3. Klaim receipt sah di bawah principal notify:
   delta tidak memberi INSERT receipt claims; verifikasi
   grant aktual staging + keputusan kontrak klaim
   terpisah, jangan tambah INSERT mentah diam-diam.
4. Notify lebih ketat dari validator lama pada bentuk
   tuple tak kanonis + emoji aktor/bukti di MariaDB
   10.5: ACK park 500, pelepasan operator tetap jalan.
5. Collation/charset host aktual WG+v2, binlog
   privilege fungsi, provisi akun definer/principal/
   marker/sink, backup standby, migrasi WG, tunnel/NAT,
   Midtrans checkout OFF, operator/SLA, GO owner —
   gerbang di `audit102.md`.

Kesimpulan: **R1+R2+v2 tertutup di kandidat iso
terpaku** — false-ACK mutasi candidates/snapshot
ditolak kedua billing, poisoning watch langsung
tertutup kontrak tervalidasi composed, paritas v2
duplicate-ACK hijau 10.5.28. NO-GO / RELEASE HOLD
tidak berubah; menunggu re-audit + keputusan owner
provisi staging.
