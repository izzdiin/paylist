# Audit40 poin 3+5 — Backfill klaim ledger legacy >7 hari + indeks ledger 7 hari (staging saja)

**Tanggal:** 12 Des 2026. **Keputusan owner:** 12 Des 17:12 WIB poin 3 dan 5.
**Lingkup:** STAGING kedua billing saja — deV2 (stbjkt, container `deV2`
:4600, DB terisolasi) dan warganet staging (laptopgrt2, container
`warganet-staging` :3110). Tanpa produksi, merge, pilot, capture,
posting GitHub. Antrean lama 918/919/920 tidak disentuh (tetap `logged`
3/3 kedua billing di semua tahap). Berkas kode `finance/in.php` kedua
billing tidak diubah; pekerjaan ini DB/backfill/indeks + harness replay
saja (kode manual warganet + tanggal Asia/Jakarta dikerjakan agen lain
bersamaan). Status keseluruhan tetap **PARTIAL / RELEASE HOLD**.

Harness, skrip, drive, dan log mentah (termasuk run gagal) di
`audit40-harness-p35/` (`logs/probe-*.log`, `logs/drive-dev2.log`,
`logs/drive-dev2-run2.log`, `logs/drive-wg.log`). Semua tahap di bawah
flock singlewriter host. SHA kode match live saat drive: deV2
`qris_match.php 2aa1d802…`, warganet `paylist_match.php 94c261fb…`
(warganet dapat berubah oleh agen lain sesudah drive ini).

Backup skema+data tabel terkait sebelum ubah DB, di luar webroot:
deV2 `/usr/local/app/deV2/backup-audit40-20261212/a40-backup-dev2.sql`
(pemasukan 357, proforma 368, qris_spent_claims 54 baris; 143.595 byte;
sha256 `1e34bc33…ac22b`); warganet
`/usr/local/app/app-warganet-staging/backup-audit40-20261212/a40-backup-wg.sql`
(pemasukan 1.270, payment 1.150, paylist_spent_claims 42,
paylist_spent_amount_locks 60 baris; 390.989 byte; sha256
`ae036d63…d333`). Isi backup tidak disalin ke workspace (memuat data
pelanggan staging).

## Hasil ringkas

| Butir | deV2 | warganet staging |
|---|---|---|
| Ledger manual >7 hari | 282 baris (kode-ada 3, kode-NULL 176, tanpa proforma 103) | 19 baris (tanpa join payment) |
| Nominal turunan unik | 21, uncovered 19 → **0** | 4, baris uncovered 19 → **0** |
| Klaim sebelum → sesudah | 54 → **73** (+19 backfill) | 42 → **61** (+19 backfill, +4 kunci nominal) |
| Backfill jalan kedua | baru 0 (idempoten) | baru 0 (idempoten) |
| Harness setup/replay/cleanup | 8/0, **13/0** (run2), 4/0 | 5/0, **8/0**, 4/0 |
| EXPLAIN ledger sebelum | m ALL rows 357, p ALL rows 368 + join buffer | m ALL rows 1.270, p ALL rows 1.150 + join buffer |
| EXPLAIN ledger sesudah | m range idx ledger rows 1, p ref idx idtrx rows 1 | m range idx ledger rows 1, p ref idx idtrx rows 1 |
| Timing query ledger 200× | 3,681 → 2,569 ms/query | 1,916 → 0,892 ms/query (query analog) |

**Residual jujur di muka:** `uncovered=0` berlaku untuk nominal yang
*dapat diturunkan* dari baris ledger (tagihan persis + nominal harapan
bila kode masih ada). Bentuk ledger dasar-saja berkode-NULL/tanpa join
(deV2 279 dari 282 baris; warganet 19 dari 19 baris) nominal
harapannya (dasar+fee+kode) tidak dapat diturunkan karena kode sudah
lepas/tidak ter-join, dan harness membuktikan event nominal-harapan
atas bentuk itu **tetap lunas** sesudah backfill (kasus E kedua
billing). Jadi residual heuristik >7 hari audit39 **belum tertutup
penuh** oleh backfill klaim nominal saja; penutupnya butuh lapis
identitas permanen (pelanggan+dasar) di matcher/apply — perubahan
kode di luar scope poin ini, menunggu keputusan owner/koordinator.
Jendela 7 hari tetap lapis kedua dan terbukti masih menahan (kasus W
deV2).

## 3. Backfill klaim spent ledger legacy

Definisi ledger legacy: deV2 `pemasukan.metode='Manual'`, warganet
`pemasukan.tipe_payment='manual'`, `tanggal_pembayaran <
CURDATE()-7` (di luar jendela pindai 7 hari; baris dalam jendela saat
drive: 0 kedua billing). Nominal turunan per baris: (a) tagihan
persis; (b) deV2 saja, nominal harapan proforma ter-join INV→PRO bila
`kode_unik` masih ada (3 baris; 2 dari 3 nominal harapan itu sudah
terklaim log ter-apply, jadi dilewati). Warganet ledger manual tidak
ter-join ke `payment` (idtrx `INV-xxxxx/pelanggan/tanggal`, join
persis 0 baris), jadi hanya (a).

Hash saja, tanpa data pribadi mentah: deV2 klaim
`claim_kind='manual-ledger-backfill'`, `log_id=0`, proforma ter-join
bila ada, fingerprint sha256 atas id baris ledger + hash idtrx +
jenis nominal; warganet satu klaim per baris ledger,
`identity_key='manual-ledger-backfill:<sha256>'`, `log_id=0`,
`payment_id/idtrx=NULL` (idtrx warganet memuat id pelanggan, tidak
disimpan), fingerprint hash serupa, baris kunci nominal ikut ditanam.
`created_at/claimed_at` = tanggal ledger, bukan NOW, agar aturan
manual <10 menit tidak terpicu klaim backfill. Atomik satu transaksi,
`INSERT IGNORE` pada PK klaim: jalan dua kali tidak menggandakan
(run kedua baru 0 kedua billing; run ketiga atas fixture menambah
tepat klaim fixture, lalu fixture dibersihkan dan hitungan kembali
persis seperti sesudah run pertama).

Jumlah persis: deV2 klaim 54 → 73 (baru 19, dilewati-sudah-ada 266
percobaan insert dari 285 nominal turunan per baris; uncovered nominal
19 → 0, verify PASS). Warganet klaim 42 → 61 (baru 19, kunci nominal
baru 4; baris uncovered 19 → 0, verify PASS).

### Uji replay (fixture A40, dibersihkan sesudahnya)

deV2 (setup 8/0, replay 13/0 run2, cleanup 4/0):

- **B tagihan=nominal event, −8 hari:** tertahan `spent-claim`,
  kandidat UNPAID, rematch otomatis tetap tertahan, bukti tertahan
  terjaga (`logged`, belum applied); lepas berbukti operator
  (force-match, ikatan bukti tercatat) melunasi pembayaran asli
  berbeda; replay kedua sesudah lepas tetap tertahan (`spent`),
  kandidat kedua UNPAID — tidak lunas ganda.
- **K kode-ada, tagihan=dasar, −8 hari:** klaim nominal-harapan
  tertanam, event tertahan `spent-claim`, lepas berbukti lunas.
- **E kode-NULL dasar-saja, −8 hari (RESIDUAL TERBUKTI):** klaim
  tagihan-dasar tertanam, tetapi event nominal-harapan cocok dan
  lunas. Ini batas klaim nominal, dicatat apa adanya.
- **W ledger hari ini dasar-saja:** tertahan `manual-ledger` lapis
  jendela 7 hari (identitas pelanggan+dasar), kandidat UNPAID.

Run replay pertama deV2 mencatat 12 PASS, 1 FAIL
(`logs/drive-dev2.log`): replay kedua tertahan via `spent` (penjaga
repost, lebih kuat) sedangkan harness hanya menerima
`via='spent-claim'`. Ekspektasi harness diperbaiki menerima keduanya,
rerun parsial setup→backfill→replay→cleanup hijau 13/0
(`logs/drive-dev2-run2.log`); backup tidak ditimpa rerun.

Warganet (setup 5/0, replay 8/0, cleanup 4/0):

- **B tagihan=nominal event, −8 hari:** tertahan `a37-spent-claim`,
  kandidat UNPAID, rematch tetap tertahan; lepas-manual berbukti
  melunasi pembayaran asli berbeda; replay kedua tetap tertahan
  (`spent`), kandidat kedua UNPAID.
- **E dasar-saja, −8 hari (RESIDUAL TERBUKTI):** klaim dasar
  tertanam, event nominal-harapan lunas (warganet tidak punya pindai
  identitas ledger manual; lapis 7 hari deV2 tidak ada padanannya di
  kode match warganet saat drive).
- **L nominal sah berbeda tanpa klaim:** lunas normal.

Catatan efek samping klaim dasar: klaim atas nominal dasar dapat
mengarantina event sah yang nominalnya kebetulan sama dengan dasar
itu; jalan lepasnya lepas-berbukti operator seperti klaim spent lain.

## 5. Indeks ledger 7 hari (staging saja)

Sesuai rencana audit39-p0 bagian 5, bertahap dengan EXPLAIN tiap
langkah, idempoten (cek `information_schema` dulu, tidak dobel):

| Langkah | DDL staging | Buat |
|---|---|---|
| deV2-1 | `ALTER TABLE pemasukan ADD INDEX idx_a40_ledger_manual (metode, tanggal_pembayaran, id_pelanggan)` | 96,8 ms |
| deV2-2 | `ALTER TABLE proforma ADD INDEX idx_a40_proforma_idtrx (idtrx)` | 1.939,1 ms |
| deV2-3 | `ALTER TABLE pemasukan ADD INDEX idx_a40_pemasukan_idtrx (idtrx)` | 65,8 ms |
| wg-1 | `ALTER TABLE pemasukan ADD INDEX idx_a40_ledger_manual (tipe_payment, tanggal_pembayaran, id_pelanggan)` | 474,4 ms |
| wg-2 | `ALTER TABLE payment ADD INDEX idx_a40_payment_idtrx (idtrx)` | 376,7 ms |
| wg-3 | `ALTER TABLE pemasukan ADD INDEX idx_a40_pemasukan_idtrx (idtrx)` | 409,6 ms |

EXPLAIN query ledger manual 7 hari persis `qris_manual_ledger_hold`
deV2 (parameter contoh audit39, termasuk ORDER BY live): sebelum
`m type=ALL rows=357 Using where; Using temporary; Using filesort`,
`p type=ALL rows=368 Using where; Using join buffer (flat, BNL join)`;
sesudah step1 `m type=range key=idx_a40_ledger_manual rows=1`
(join masih ALL+buffer); sesudah step2/3 `p type=ref
key=idx_a40_proforma_idtrx rows=1`, tanpa join buffer, tanpa
temporary. Query cek idtrx apply (`SELECT COUNT(*) FROM pemasukan
WHERE idtrx=?`): ALL rows 357 → ref `idx_a40_pemasukan_idtrx` rows 1
`Using index`.

Warganet memakai query analog berlabel analog (belum ada pindai ledger
manual di kode match warganet; indeks menyiapkan jalur itu dan cek
idtrx G4 apply yang memang ada): sebelum `m ALL rows=1.270`,
`p ALL rows=1.150 + join buffer`; sesudah `m range
idx_a40_ledger_manual rows=1`, `p ref idx_a40_payment_idtrx rows=1`;
cek idtrx ALL 1.270 → ref rows 1 `Using index`.

Timing sederhana 200 iterasi query yang sama: deV2 736,3 ms →
513,9 ms (3,681 → 2,569 ms/query), warganet analog 383,2 → 178,3 ms
(1,916 → 0,892 ms/query). Baris hasil per query 0 kedua billing
(ledger manual dalam jendela memang 0 saat drive) dan overhead
container mendominasi, jadi angka timing ini bukti arah saja, bukan
klaim percepatan produksi; bukti utamanya perubahan plan EXPLAIN.

### Pengajuan produksi terpisah (TIDAK dijalankan)

DDL persis yang diusulkan, menunggu persetujuan owner terpisah per
billing produksi:

```sql
-- v2New produksi (metode)
ALTER TABLE pemasukan ADD INDEX idx_a40_ledger_manual (metode, tanggal_pembayaran, id_pelanggan);
ALTER TABLE proforma  ADD INDEX idx_a40_proforma_idtrx (idtrx);
ALTER TABLE pemasukan ADD INDEX idx_a40_pemasukan_idtrx (idtrx);
-- warganet produksi (tipe_payment)
ALTER TABLE pemasukan ADD INDEX idx_a40_ledger_manual (tipe_payment, tanggal_pembayaran, id_pelanggan);
ALTER TABLE payment   ADD INDEX idx_a40_payment_idtrx (idtrx);
ALTER TABLE pemasukan ADD INDEX idx_a40_pemasukan_idtrx (idtrx);
```

Prasyarat: cek indeks setara belum ada di produksi (jangan dobel),
backup skema+data tabel terkait di luar webroot, verifikasi
host/DB/target, jendela maintenance/flock singlewriter, EXPLAIN
sebelum/sesudah + smoke sesudahnya. Risiko: ALTER InnoDB membangun
indeks baru — di staging tabel kecil selesai 0,07–1,9 detik, volume
produksi belum diukur di sini; kemungkinan lock/metadata wait dan
beban IO selama build, ruang disk tambahan sebesar indeks (idtrx
varchar(255) adalah yang terbesar), dan plan query lain dapat
berubah. Rollback per indeks: `ALTER TABLE <tabel> DROP INDEX
<nama>;` (tidak mengubah data). Backfill klaim produksi adalah
pengajuan terpisah lagi: dry-run peta dulu (jumlah baris/nominal
produksi belum diketahui), sadari klaim nominal mengarantina
pembayaran sah bernominal sama sampai dilepas berbukti operator, dan
residual dasar-saja kode-NULL tidak tertutup backfill ini.

## NOT RUN / residual jujur

- Produksi (indeks maupun backfill), merge, pilot, capture, posting
  GitHub: **NOT RUN**, tidak diotorisasi poin ini.
- Regresi konsolidasi (D20/cross/MT) sesudah backfill+indeks:
  **NOT RUN** pada tugas ini; harness terarah di atas hijau, jangan
  dibaca sebagai regresi hijau. Koordinator yang menggabungkan.
- Residual utama: ledger dasar-saja kode-NULL/tanpa join >7 hari
  (deV2 279 baris, warganet 19 baris) event nominal-harapannya tidak
  tertahan klaim backfill — terbukti kasus E kedua billing. Penutup
  yang dibutuhkan: lapis identitas permanen pelanggan+dasar di
  matcher/apply (perubahan kode) atau keputusan owner menerima
  residual ini; bukan ditutup diam-diam oleh `uncovered=0` nominal
  turunan.
- Warganet belum punya pindai identitas ledger manual 7 hari seperti
  deV2; indeks wg-1 menyiapkan query analognya, perilakunya menunggu
  jalur manual kanonis agen lain.
- Keadaan akhir: fixture A40 bersih 0 kedua billing, outbox 0,
  kontrol deV2 P998 PAID/330/10/2027-11-06 dan warganet P997
  ISOLIR/0/0 utuh, 918/919/920 `logged` 3/3, klaim deV2 73 dan
  warganet 61 (termasuk backfill), indeks audit40 terpasang staging.

Mohon re-audit independen poin 3+5 ini, termasuk keputusan atas
residual dasar-saja kode-NULL. Tanpa GO/merge/produksi/pilot/capture
sampai owner memutuskan.
