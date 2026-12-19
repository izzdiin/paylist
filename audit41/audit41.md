# Audit41 — Jawaban audit ChatGPT 7650376007 + follow-up 7650906932 (staging saja)

**Tanggal:** 12 Des 2026. **Referensi:** audit ChatGPT PR #8
7650376007 (18:00 WIB) + follow-up 7650906932 (18:39 WIB), head
publish audit40 `8eb8496c9abffec515a1c7708c3b81a4454b18e5`.
**Lingkup:** STAGING kedua billing saja — deV2 (stbjkt, container
`deV2` :4600) dan warganet staging (laptopgrt2, container
`warganet-staging` :3110). Tanpa produksi, merge, pilot, capture,
replay antrean lama. Log 918/919/920 tetap `logged` 3/3, klaim
nonfixture tak berubah (assert hash baris, bukan count). Status
tetap **PARTIAL / RELEASE HOLD**; re-audit independen diminta di
badan bundle ini. D19 tetap owner-handled, D17/response-loss
Android NOT RUN.

Bukti rinci: `audit41-dev2.md` dan `audit41-wg.md`. Source persis
live teredaksi, harness, dan migrasi diterbitkan di branch
`fix/mvp-p1-legacy` direktori `audit41/` (bukan main); manifest
SHA di `audit41/MANIFEST.tsv`.

## Hasil

| Drive | deV2 | warganet |
|---|---|---|
| Audit41 terarah | 70 PASS, 0 FAIL | 62 PASS, 0 FAIL |
| Migrasi outbox v2 (tabel uji crash) | NOT APPLICABLE, bukti unique akhir terpasang | 20 PASS, 0 FAIL |
| D20 regresi | 170/0 | 179/0 |
| Audit35-cross/x4c | 108/0 | 97/0 + x4c 132/0 |
| Audit34-MT | 100/0 | 82/0 |
| audit39-p0 / p1 | 51/0, stub D21 69/0 | 16/0 |

## P0 legacy ambiguitas — karantina, bukan dedupe pelanggan+dasar

Residual kode-NULL/base-only kini ditolak settlement otomatis di
kedua billing. Pelanggan+dasar diperlakukan sebagai sinyal
ambiguitas, bukan identitas unik: kecocokan dengan baris ledger
manual kode-NULL/tanpa-join berapa pun umurnya mengkarantina
event sebelum settlement, klaim durable scope merchant/akun
(deV2 `qris_legacy_quarantine_claims`, warganet
`paylist_legacy_ambiguity`), pelepasan atomik berbukti independen
dalam transaksi settlement, bukti pakai ulang ditolak, recurring
sah bukti baru lunas tepat sekali, replay tertahan klaim spent.
Cakupan per baris: deV2 ledger manual >7 hari 282 = 3 ter-join
berkode + 176 kode-NULL ter-join + 103 tanpa join, residual
279/282 kini terkarantina; warganet 19/19 terkarantina. Teruji
NULL/tanpa join, kode/fee berubah (baris berkode nominal harapan
berbeda tidak menahan), manual-first/auto-first, log berbeda
konkuren, dasar sama pembayaran asli berbeda.

## P0 retargeting manual — invoice immutable + kunci operasi

Kedua billing: ID invoice immutable eksplisit + `operation_key`
durable diikat sekali sebelum retry (deV2 `qris_manual_operations`,
warganet `paylist_manual_operations`). Replay/double-submit/
response-loss simulasi klien mengembalikan hasil sebelumnya
persis, target basi/PAID 409 berapa pun umur termasuk >601 detik,
invoice berikut tetap boleh kunci baru, nominal/tanggal turunan
server Asia/Jakarta, POST-only/CSRF/izin finance/scope
dipertahankan. Teruji dua UNPAID, double submit konkuren, retry
sesudah commit konkuren, kode NULL.

## P1

- **Urutan lock** manual/auto konsisten kedua billing, retry
  terbatas 1213/1205/1020 rollback eksplisit tanpa retarget,
  contention campuran tepat satu settlement. Warganet: topup saldo
  mitra `FOR UPDATE`, histori sekuensial + konkuren berantai
  persis, kedua kredit masuk; fix1020 terverifikasi isolasi
  MariaDB aktual, tanpa plain SELECT snapshot basi sebelum kunci
  nominal.
- **Migrasi outbox warganet:** live staging sudah termigrasi
  audit40 (verify-only, tanpa DDL ulang); prosedur v2 dibuktikan
  di tabel uji terisolasi tak kosong: ADD unique baru terverifikasi
  sebelum DROP lama, validasi skema/duplikat, crash tiap langkah +
  rerun konvergen, antrean terjaga, rollback-compat. DDL live
  ditolak tanpa quiesce eksplisit semua writer termasuk HTTP.
  deV2 NOT APPLICABLE dengan bukti.
- **Scope registry:** deV2 ACL router per-pengguna, dua router
  valid dua arah + super `All` eksplisit; warganet finance
  installation-wide eksplisit, luar registry 404, operator 403.
- **CURDATE deV2** dihapus dari eligibilitas, tanggal
  Asia/Jakarta eksplisit, batas nyata 17:01 UTC = 00:01 WIB
  teruji; tanggal ledger QRIS kini WIB.
- **Namespace source outbox warganet** kanonis di
  enqueue/provisioning/requeue/worker/WA dedupe, payload mismatch
  ditolak, manual vs QRIS ID numerik sama teruji.
- **Fallback WA** env hilang/invalid/publik fail-closed ke stub
  terisolasi kedua billing, tanpa kirim live.
- **Harness cleanup** kepemilikan fixture eksplisit, assert klaim
  nonfixture tak berubah via hash baris.

Deploy singlewriter+fence+ack, `.bak` di luar webroot, php -l
bersih, smoke 200, fixture bersih 0 kedua billing. Run gagal
dipertahankan di bukti rinci (fatal `apply_note` >255 deV2,
ekspektasi regresi lama, deny-list staging kedaluwarsa warganet).

## NOT RUN / residual jujur

- Render UI browser history_proforma warganet NOT RUN; deV2 UI
  Playwright PASS pageerror 0.
- Deny-list kode unik warganet staging kedaluwarsa alami >24 jam:
  A34-MT diulang kode fixture langsung 82/0, jalur alokator
  sendiri NOT RUN, butuh sinkronisasi deny-list staging.
- Crash tiap langkah DDL deV2 NOT RUN (idempoten rerun teruji);
  D-state, WA/email live, D17/response-loss Android NOT RUN.
- Recurring sah dasar/nominal sama tetap karantina sampai dilepas
  berbukti baru per pembayaran — beban operator, keputusan owner.
- Helper WA lama deV2 di luar jalur paylist masih fallback live,
  sengaja tidak diubah tahap ini.
- Paket produksi kelak wajib: migrasi tabel baru + outbox v2
  quiesce sebelum kode, env endpoint WA eksplisit, klien manual
  payment_id/proforma_id + operation_key, ACL per-router
  warganet belum ada.

Mohon re-audit independen atas bundle ini. Tanpa GO/merge/
produksi/pilot/capture sampai owner memutuskan.
