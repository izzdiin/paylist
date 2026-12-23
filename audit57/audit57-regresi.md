# Audit57 (Pekerja E) — Regresi kanonis terdampak + freeze segar

**Tanggal:** 14 Desember 2026, ±21:47–22:18 WIB. **Status: PARTIAL /
RELEASE HOLD** (regresi hijau final; status rilis tidak berubah).
Staging saja: warganet laptopgrt2 (`warganet-staging` :3110) dan
deV2 stbjkt (`deV2` :4600), berurutan tanpa run bersamaan. Tanpa
produksi, merge, pilot, capture, replay, kirim live, atau secret.
Log 918/919/920 kedua billing dilestarikan `logged`,
`applied_at` NULL, amount NULL, hash agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
awal–akhir; antrean lama tidak di-flush (warganet effect 0, alert
38; deV2 effect 0, alert 42); per-row nonfixture identik
awal–akhir kedua billing (`PER-ROW-IDENTIK`); fence+intent akhir
absen, tidak ada sisa job container. Acuan: `audit57-p0-temporal.md`,
`audit57-callback.md`, `audit57-d36.md`, `audit57-rollback.md`,
`audit57-containment.md`; audit asal PR #8 `7699301415`.

## Hasil final (kandidat audit57 persis)

| Billing | Suite | Hasil persis |
|---|---|---|
| warganet | d20 / cross / x4c / mt / manual-a41 / manual-a42 / containment | 179/0, 97/0, 132/0, 82/0, 62/0, 43/0, 44/0 → **639 PASS / 0 FAIL** (21:53–21:59 WIB) |
| deV2 | d20 / x4c / mt / manual-a41 / manual-a42 / containment | 170/0, 108/0, 100/0, 70/0, 11/0, 44/0 → **503 PASS / 0 FAIL** (22:00–22:08 WIB; mt+a42 rerun bersih, lihat kejujuran run) |

Smoke kedua staging: root 302, notify GET 405, fence web 403,
flush langsung container utama ditolak `FENCE-REFUSED`.
Uji ulang harness terkait atas kandidat final yang sama:
**P0 temporal deV2 34/0, warganet 34/0; callback warganet 34/0,
deV2 23/0** (server `php -S` lokal container :18057 warganet /
:18058 deV2 untuk HTTP callback asli, dimatikan sesudahnya).
Suite terpatch di `audit57-regresi-work/regresi/` (salinan suite
kanonis audit56, aslinya tidak diubah), terpasang di
`/root/a57-regresi` kedua host; log di `audit57-regresi-work/`
(`freeze-wg.log`, `freeze-dev2.log`, tar log regresi).

## Klasifikasi kegagalan run antara + tindakan

### (a) Fixture lama berkode langsung kena karantina temporal — akar terbukti

Run-1 warganet (pin SHA suite masih audit56): d20/cross/x4c abort
`SHA-TIDAK-COCOK` rc=4 (gerbang jujur, 0 assertion jalan), mt
31 PASS/52 FAIL, manual-a41 42/20, manual-a42 30/13, containment
44/0. Log menunjukkan sebab persis gerbang audit57 P0:
`karantina temporal: kandidat lahir sesudah event` dan
`temporal-uncertain: kandidat lahir pada detik yang sama dengan
event tanpa bukti generasi sebelum event` — fixture lama menanam
payment berkode langsung `waktu=NOW()` tanpa baris
`paylist_allocation_generations`, dan `notif_time` fixture tetap
11 Des sehingga kandidat lahir sesudah waktu event
`min(received_at, notif_time)`. Ini perilaku yang disengaja
audit57 P0, bukan cacat kandidat.

Tindakan (bukan melonggarkan matcher, assertion tidak diubah):
fixture suite kini lahir `2026-11-01 00:00:00` (sebelum semua
`notif_time` fixture Desember, sesuai maksud skenario "tagihan
sudah ada sebelum pembayaran") dan menanam generasi alokasi sah
`kind='alloc'`, `allocated_at` sama, kode+nominal harapan persis,
di `mkFixture`/`mkPay`/`mkProf`/topup kedua billing; cleanup
fixture menghapus generasi milik fixture sebelum payment/proforma
dihapus. Pin SHA drive diperbarui ke kandidat audit57 (warganet
match `349ae421…`, apply `c9f6a3f9…`; deV2 match `98efa5fb…`,
apply `115790f9…`). Patch: `audit57-regresi-work/patch-fixture-gen.py`.
Sesudah itu warganet 639/0 dan deV2 d20 170/0, x4c 108/0,
manual-a41 70/0, containment 44/0 pada run penuh pertama.

### (b) deV2 mt 95/5 + a42 fatal pada run penuh pertama — rerun bersih dicatat

Run penuh deV2 pertama: mt **95 PASS / 5 FAIL** (`cap router:
putaran 2 baris kedua ikut terkirim`, `baris B3 terkirim sesudah
kunci lepas`, `outbox manual MT sent sesudah flush`,
`provisioning manual active`, `profil fake kembali A34-Profile`;
flush effect `sent=0, requeued/skipped` pada putaran cap/manual)
dan manual-a42 rc=1 dengan 5 PASS/0 FAIL karena fatal harness
`Call to undefined function expNom()` — bug patch fixture saya
sendiri di a42 deV2 (fungsi yang ada `qris_expected_nominal`),
bukan kandidat. Keduanya **dipertahankan apa adanya** di sini,
tidak ditutupi: sesudah perbaikan satu baris harness a42, rerun
bersih hanya dua suite terdampak menghasilkan **mt 100/0 dan
a42 11/0**. Angka final 503/0 di tabel adalah gabungan run penuh
(d20/x4c/a41/containment) + rerun bersih mt/a42, dinyatakan
terbuka; bukan satu run tunggal. Penyebab mt run-1 tidak
dibuktikan tuntas (pola requeue/backoff fake-MT; tidak ada FAIL
temporal/settlement, per-row identik, antrean akhir kembali
effect 0/alert 42) — residual kejujuran, bukan diklaim flake
pasti.

### (c) Purge orphan audit56 tidak dijalankan lagi

Skrip `purge-orphan-*.php` audit56 (hapus klaim per-event
log+target hilang) **dinonaktifkan** di run audit57: audit57 D36
membuktikan provenance 109/49 tidak terpulihkan dan
log+target-hilang bukan provenance. Regresi hijau tanpa purge
itu. Cleanup berikutnya wajib manifest digest (audit57-d36 §6).

### (d) Harness callback ulang: server lokal wajib

Run ulang callback pertama tanpa `php -S` lokal menghasilkan
warganet 28/6 dan deV2 7/16, semuanya `http=0` pada jalur HTTP
Tripay/Midtrans (fixture dibersihkan, nol kredit salah). Dengan
server lokal container yang benar: warganet 34/0, deV2 23/0 di
atas. Dicatat agar rerun berikutnya tidak salah baca sebagai
regresi kandidat.

## Freeze segar (14 Des 22:18 WIB)

Hash kandidat final terukur di container (mode berkas aplikasi
644, smoke di atas):

Warganet: `paylist_match.php`
`349ae421a062c9165540ed7c9f29d18aad5ca6050027b60d8c8bfa62bc85e11c`,
`paylist_apply.php`
`c9f6a3f9e94571240348b5e01b0bd509d79cad6b868e915b747e05e701dc1db7`,
`notify.php`
`5fa5302d685b61653308c65e8029afcd6d0423459e26e8d2be85e70e4c824dc7`,
`paylist_rematch.php`
`875d85fb62d6dfd76ddd43a64e5909388ab838cbfe83f395608f033ba82a9a6a`,
`callback_alloc.php` (baru)
`259247c3a10ad81eba85e7546ea2f3cee8867a209de581c0071cb1f7700aea0f`,
`paylist_fence.php`
`c9c8487c397c73a15fdbd584d558c589cf5b51c7f4d5d84e2f3eb9897f6f0339`,
`effect_outbox.php`
`28b3b36fc98e75dff252caf3ae4bccc7d1044b5cfb7187537cb8f71b643d17eb`,
`payment/kode_unik_alloc.php`
`e8b81adb483bf2b07774083159abb42a96c965245e97c1a17ae8645db701913f`,
`payment/checkout.php`
`6634c83bcaa2318c764176623cf15da31c654cc060ef063bcfb6e1ab6cfeae43`,
`payment/status-handler.php`
`6bc24cac64182de6cbdf199e6d561940c7f3bf2ad4d5013c85d961c7328a1038`,
`payment/Tripay.php`
`51eaf7970de95882c7dd792be92ca574f40c23735cab010eea6946155876ef01`,
`payment/callback.php`
`5e872589e248771f451179d8be93ea5f1417d968d758d5e946742bf98b2465d4`,
`finance/manual_in.php`
`0a9990b7fd945abde994c84fc37e3f55cfd4e25eec60e67de4a63c73cdac8b52`,
`.htaccess`
`004fd243945cb72636d5cc0f80d119ce05f538d0be541c2191d12f8753acc800`,
run-lib
`4684eca420cb667cd175dadd28c9e9605712438e5da12b03947e52983ddaf885`,
cron wg
`84a916fc5f22fa1bae1e44e118730aa55db0b26dfc3ad37e844106afb44354d5`.

deV2: `qris_match.php`
`98efa5fb9b0e112392cd6d73464aa0ba9f3ce1c9bb81eef3e71c53883771b680`,
`qris_apply.php`
`115790f95e6512ca2ccde4f609f98276969b7575b03568a52766a23ec73809a2`,
`notify.php`
`447d681a47804ce9aa8d4687c3d8bcf67c500d43d66b147d6c8ca74cab3a797a`,
`qris_rematch.php`
`140aca7c279900479cf250b03836788433aac9eebd8a87992182f747748b20c3`,
`callback_alloc.php` (baru)
`13f3341844a8079b763f0a95e94d3ae4673b7b7deecd15fa0bcf272b77fe2592`,
`paylist_fence.php`
`c9c8487c397c73a15fdbd584d558c589cf5b51c7f4d5d84e2f3eb9897f6f0339`,
`effect_outbox.php`
`c20dcb0108e95f0f5fdef1de0a014621ca28b7ce1ee871870dd6971268d0d79d`,
`payment/status-handler.php` (baru)
`c0d7c5a1c934efd50c47ef7cd2f4fcb7a04e40fba630b7262b74a992011fe319`,
`payment/Tripay.php`
`dd6dae6463d542afcf1da6865832a4443ec7cd4835de0243e24eabe7b08dbf21`,
`payment/callback.php`
`7a5b2dfb983e6af2dab5625434a765971471323a2c3308c30d48f0e0c083ce50`,
`finance/in.php`
`93e3966b1de4a5df377ab1463c315f44046d8f59fe5aa248b67116f86af75f2a`,
`.htaccess`
`8c600f0668a07e9d860f3e086a01c2d44a32972af0b1e3d198588c82cd1891e9`,
run-lib sama dengan warganet, cron deV2
`e648d92e7986c3d0e33870522b90fff63a8bc5527072866e6bbf5156b069d9cd`.

Skema/indeks baru terverifikasi `SHOW CREATE TABLE` kedua billing:
`paylist_allocation_generations`/`qris_allocation_generations`
(PK `id`, KEY `idx_*_allocgen_target (target,id)`; baris akhir
warganet 43, deV2 92 = 53 backfill-observed + 39 alloc alokator,
0 yatim, 0 sisa fixture `2026-11-01`),
`paylist_callback_allocations`/`qris_callback_allocations`
(PK `(account,provider,provider_ref_hash)`, KEY `idx_target`,
`idx_state`; 0 baris akhir — fixture callback bersih),
`paylist_writer_fence` (PK `id`, 1 baris, `min_writer_version=1`,
`fence_epoch=1` — steady-state min=2 **belum** diaktifkan),
klaim per-event audit56 (PK `(account,event_key)`; warganet 55,
deV2 73), tombstone D36 (UNIQUE
`uq_d36_invoice_kode_expired`, KEY nominal/kode; 3/2 baris),
`paylist_retention_config` (PK `merchant_key`; 2 baris).
Trigger fence terpasang kedua billing: `trg_a57_*_upd`
(UPDATE payment/proforma), `trg_a57_claims_del`,
`trg_a57_tomb_del`, `trg_a57_legacy_del` — tidak aktif pada
`min=1`. 918/919/920 identik hash di atas kedua billing.

## Residual / NOT RUN

- Penyebab mt deV2 run-1 95/5 belum dibuktikan tuntas (di atas).
- Alokator alloc-lahir + config-vs-allocate: NOT RUN (deny-list
  basi, audit57 P0/D36). E2E terautentikasi, HTTP notify
  ber-secret, D17 response-loss: NOT RUN. D19 owner.
  B14/CAPTURE tetap false.
- Merge/pilot/capture/deploy produksi/replay: tidak
  diotorisasi, tidak dilakukan. Status tetap **PARTIAL /
  RELEASE HOLD**.
