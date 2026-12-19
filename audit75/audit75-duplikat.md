# Audit75 Worker C — Grup duplikat total aktif 4+4: klasifikasi read-only per billing + bukti karantina ambigu nol kredit; auto-settlement terdampak tidak HOLD, checkpoint DB tidak terblokir blanket

**Tanggal:** 16 Desember 2026. **Status: PASS terarah staging;
HOLD preflight keseluruhan tetap, bukan RELEASE APPROVED.**
Menindaklanjuti review independen Audit74 `7762238010` butir
"4+4 duplicate active totals: classify pre-existing groups
read-only per billing, prove ambiguous matching quarantines with
zero credit, no arbitrary winner, no cleanup/reallocation. If not
proven, affected auto-settlement HOLD; not blanket block additive
compatible DB checkpoint."
**Produksi tidak dieksekusi/dimutasi** (tanpa query produksi baru
di pekerjaan ini; data produksi yang dikutip adalah yang sudah
dilaporkan audit sebelumnya), tanpa cleanup/reallocation, tanpa
replay/kirim live/charge. Klasifikasi staging read-only dalam
transaksi READ ONLY diakhiri ROLLBACK; harness fixture log
terisolasi dalam transaksi diakhiri ROLLBACK dan terverifikasi
bersih. Log **918/919/920 lestari** `logged`, `amount=NULL`,
`applied_at=NULL` awal–akhir kedua staging, containment ON tidak
diubah, checkout OFF, min=1, B14/CAPTURE false, Tripay deferred,
D19/D35 tetap. Tidak ada data pelanggan sensitif di laporan ini:
hanya agregat per grup (G1…), tanpa nama/nomor/nominal persis/ID
pelanggan.

## 1) Definisi 4+4 — terbukti staging, bukan produksi; satu selisih definisi deV2 dicatat jujur

Sumber angka persis Audit74 (`audit74.md` §5, `audit74-deny.md`
§7): "grup total aktif ganda pre-existing 4 grup di masing-masing
**staging** (warganet + deV2, total aktif berkode 36/64, tabrakan
dengan set deny segar 0)". Jadi 4 = warganet staging
(`warganet_staging`, laptopgrt2), 4 = deV2 staging (stbjkt),
bukan v2New produksi. Query persis Audit74 tidak tersimpan
(hanya label `ACTIVE_DUP_TOTAL` di log kerja), sehingga definisi
direproduksi dari label + konteks "total aktif berkode
(UNPAID/PENDING)" dan diuji beberapa varian read-only 16 Des
2026 ±14:15 WIB:

| Definisi grup (UNPAID+PENDING, `kode_unik IS NOT NULL`) | Warganet staging | deV2 staging |
|---|---:|---:|
| Baris aktif berkode | 36 | 64 |
| Grup duplikat total rumus matcher `ceil(base)+ceil(ceil(base)×0,7%)+kode` | **4** | **5** |
| Grup duplikat `base+kode` (tanpa fee) | 4 | **4** |
| Grup duplikat `kode_unik` saja | 4 | 4 |
| Grup duplikat rumus matcher, UNPAID saja | 4 | 5 |
| Grup duplikat rumus matcher, +EXPIRED | 5 | 6 |

Kesimpulan definisi: angka Audit74 4+4 cocok persis pada
warganet di semua definisi, dan pada deV2 cocok pada definisi
`base+kode`/`kode_unik`, **tetapi rumus matcher yang sebenarnya
dipakai auto-settlement menghasilkan 5 grup di deV2** — satu
grup tabrakan total murni (kode beda + base beda, total sesudah
fee sama) yang tidak tertangkap definisi tanpa-fee. Klasifikasi
di §2 memakai definisi rumus matcher (4 warganet + 5 deV2) agar
tidak ada grup ambigu yang terlewat; 4 grup deV2 versi Audit74
adalah subset-nya. Ini koreksi hitungan, bukan grup baru yang
dibuat pekerjaan ini (baris aktif berkode tetap persis 36/64
seperti Audit74).

Data produksi yang sudah dilaporkan (tidak di-query ulang di
sini): duplikat total/kode di dalam masing-masing billing
produksi = 0 pada snapshot D14/audit29 (10 Des 2026), dan
duplikat `kode_unik` aktif produksi warganet = 0 grup pada
audit69 (16 Des 2026, 4 dari 96 UNPAID berkode). Grup 4+4 ini
dengan demikian residual staging pre-existing, bukan bukti
duplikat produksi; hitungan duplikat produksi segar hari-H
tetap gerbang preflight jendela masing-masing billing.

## 2) Klasifikasi tiap grup — read-only, agregat

Semua grup: tepat 2 baris, keduanya UNPAID, terbit Desember
2026, snapshot merchant terisi 2/2, `code_retired_at` kosong,
layanan sama di dalam grup, `idtrx` berbeda di dalam grup.
Tidak ada grup yatim (referensi pelanggan semua ditemukan) dan
tidak ada grup nonpositif (base semua > 0) di kedua staging.

### Warganet staging — 4 grup (36 baris aktif berkode)

| Grup | n | Kode | Base | Pelanggan | Label `nama_mitra` | Kelas mod total | Penyebab |
|---|---:|---|---|---|---|---|---|
| G1 | 2 UNPAID | sama | sama | sama (1) | NULL 2/2 | 059–199 (kelas sendiri) | Pasangan invoice identik satu pelanggan |
| G2 | 2 UNPAID | sama | sama | sama (1) | NULL 2/2 | 200–999 (kelas lawan) | Pasangan invoice identik satu pelanggan |
| G3 | 2 UNPAID | sama | sama | sama (1) | NULL 2/2 | 200–999 (kelas lawan) | Pasangan invoice identik satu pelanggan |
| G4 | 2 UNPAID | sama | sama | sama (1) | NULL 2/2 | 000–058 (tak teralokasi) | Pasangan invoice identik satu pelanggan |

Keempatnya duplikat kode+nominal persis atas pelanggan yang
sama — bukan nominal sama beda pelanggan, bukan yatim, bukan
nonpositif. Label mitra NULL tetapi snapshot merchant terisi,
jadi bukan baris kohort tanpa snapshot; asal-usul persis
(fixture suite staging vs salinan data) tidak dibuktikan query
agregat ini dan tidak diklaim.

### deV2 staging — 5 grup rumus matcher (64 baris aktif berkode; 4 grup pertama subset versi Audit74)

| Grup | n | Kode | Base | Pelanggan | Label `router` | Kelas mod total | Penyebab |
|---|---:|---|---|---|---|---|---|
| G1 | 2 UNPAID | sama | sama | sama (1) | terisi 2/2 | 200–999 (kelas sendiri) | Pasangan invoice identik satu pelanggan |
| G2 | 2 UNPAID | **beda** | **beda** | sama (1) | NULL 2/2 | 200–999 (kelas sendiri) | Tabrakan total murni sesudah fee 0,7% (grup ke-5 di luar hitungan Audit74) |
| G3 | 2 UNPAID | sama | sama | sama (1) | NULL 2/2 | 200–999 (kelas sendiri) | Pasangan invoice identik satu pelanggan |
| G4 | 2 UNPAID | sama | sama | sama (1) | NULL 2/2 | 200–999 (kelas sendiri) | Pasangan invoice identik satu pelanggan |
| G5 | 2 UNPAID | sama | sama | **beda (2)** | terisi 2/2 | 059–199 (kelas lawan) | Kode+nominal sama atas dua pelanggan berbeda |

Satu-satunya grup beda pelanggan di kedua staging adalah deV2
G5. Satu-satunya grup kode-beda/base-beda adalah deV2 G2.
Sisanya pasangan identik satu pelanggan. Tanpa cleanup/
reallocation di pekerjaan ini, sesuai instruksi review.

## 3) Bukti karantina ambigu — harness terarah fixture terisolasi PASS kedua staging

Metode: hash matcher live = Audit74 persis (warganet
`paylist_match.php` `fd15acc6…`, deV2 `qris_match.php`
`decb05c4…`). Per skenario, satu baris log fixture baru
bernominal persis total grup duplikat yang ada di-insert dalam
transaksi, `paylist_match_notification`/`qris_match_notification`
dijalankan atas fixture itu, lalu transaksi di-ROLLBACK dan
fixture terverifikasi hilang; total log dan total `pemasukan`
awal–akhir sama persis, 918/919/920 lestari. Tanpa replay
antrean lama, tanpa kirim live (alert `enabled=0`), tanpa
charge. Artefak kerja lokal `audit75-work/`
(`harness-ambigu.php`, probe klasifikasi, log), tidak
diterbitkan bersama laporan ini.

| Billing | Skenario | Hasil matcher | Kredit |
|---|---|---|---|
| Warganet staging | G1: 2 kandidat, 1 pelanggan, kode sama | `ambiguous`, candidates=2, matched NULL, `applied_at` NULL, kedua kandidat tetap UNPAID | Nol; `pemasukan` tidak bertambah |
| deV2 staging | G1: 2 kandidat, 1 pelanggan, kode sama | `ambiguous`, candidates=2, matched NULL, `applied_at` NULL, kandidat tetap UNPAID | Nol |
| deV2 staging | G5: 2 kandidat, **2 pelanggan**, kode sama | `ambiguous`, candidates=2, matched NULL, `applied_at` NULL, kandidat tetap UNPAID | Nol; tidak ada pemenang sembarang lintas pelanggan |
| deV2 staging | G2: 2 kandidat, 1 pelanggan, **kode beda** (tabrakan fee) | `logged` + suspected, `via=spent-claim` — ditahan penjaga klaim-spent durable sebelum pencarian kandidat, matched NULL, `applied_at` NULL | Nol; karantina lebih awal, bukan settlement |

Angka harness: **warganet 13 PASS / 0 FAIL; deV2 29 PASS /
0 FAIL** (termasuk baseline/akhir 918/919/920, total log =
baseline, pemasukan = baseline, fixture bersih sesudah
rollback di semua skenario). Catatan jujur: run deV2 pertama
mencatat 27 PASS / 2 FAIL karena asersi awal hanya menerima
status `ambiguous`; skenario G2 ternyata masuk karantina
`logged`+suspected lewat spent-claim (totalnya juga sudah
terklaim spent oleh log lain). Asersi diperbaiki menjadi
"masuk karantina (ambiguous atau logged+suspected)" dan run
ulang 29/0 di atas adalah hasil akhirnya; perilaku matcher
tidak diubah. Untuk grup ambigu murni (G1/G5) statusnya persis
`ambiguous` dengan catatan operator, sesuai desain C1.

## 4) Kesimpulan untuk gerbang jendela

- **Terbukti**: total aktif yang duplikat di staging tidak
  menghasilkan auto-settlement ke pemenang sembarang; event
  bernominal sama masuk karantina (`ambiguous`, atau ditahan
  penjaga lebih awal) dengan nol kredit dan kandidat tetap
  UNPAID, termasuk kasus beda pelanggan dan tabrakan fee.
  Karena itu syarat review "if not proven, affected
  auto-settlement HOLD" **tidak terpicu** oleh grup-grup ini:
  auto-settlement terdampak tidak perlu di-HOLD atas dasar
  bukti ini, dan grup duplikat ini **bukan blokir blanket**
  checkpoint DB aditif kompatibel.
- Batas bukti: harness memakai grup staging yang ada dan kode
  matcher staging hash Audit74; perilaku produksi sesudah port
  tetap wajib smoke hari-H per billing (termasuk hitungan
  duplikat total produksi segar read-only sebelum port, karena
  data produksi terakhir yang dilaporkan menunjukkan 0 grup
  tetapi bukan snapshot hari-H). Pelepasan karantina/force-match
  operator tidak diuji di sini.
- Cleanup/reallocation grup staging **NOT RUN** disengaja
  (dilarang review); keputusan membersihkan pasangan identik
  staging adalah keputusan owner terpisah, bukan syarat
  checkpoint DB.

## 5) Matriks PASS / FAIL / NOT RUN

| Butir | Status |
|---|---|
| Definisi 4+4 ditelusuri ke bukti Audit74 (staging, 36/64) | **PASS**; selisih definisi deV2 4 vs 5 rumus matcher dicatat (§1) |
| Klasifikasi tiap grup read-only per billing, agregat tanpa data sensitif | **PASS** (§2; yatim 0, nonpositif 0, beda pelanggan 1 grup deV2) |
| Matching ambigu masuk karantina, nol kredit, tanpa pemenang sembarang | **PASS** staging (WG 13/0, deV2 29/0; §3) |
| 918/919/920 lestari, fixture bersih, total log/pemasukan = baseline | **PASS** kedua staging |
| Cleanup/reallocation grup duplikat | **NOT RUN** disengaja (instruksi review) |
| Query/hitungan duplikat produksi segar | **NOT RUN** di pekerjaan ini; dikutip laporan audit29/audit69, gerbang hari-H |
| Suite regresi penuh, browser, kirim alert live, force-match/pelepasan karantina | **NOT RUN** |
| Mutasi produksi, replay, kirim live, charge | **Tidak dilakukan** |

Status keseluruhan tetap **HOLD preflight, bukan RELEASE
APPROVED**; jadwal jendela owner tidak diubah pekerjaan ini
(Warganet Kamis 17 Desember 2026 02:00–03:00 WIB, v2New Jumat
18 Desember 2026 02:00–03:30 WIB hanya sesudah Warganet
terverifikasi).
