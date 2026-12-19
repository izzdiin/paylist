# Audit81 (bagian kohort + provenance) — Dudin PASS, kohort manual-lunas-eligible 0 kedua scope, provenance 49 delta 0; first-delivery teks tak dikenal FAIL (residual P0), produksi read-only tanpa mutasi

**Tanggal:** 17 Desember 2026, 19:46–19:50 WIB. **Status: PASS
untuk Dudin/kohort/provenance; FAIL/BLOCKED untuk kontrol
first-delivery umum — bukan WG GO, bukan RELEASE APPROVED.**
Acuan: `review-7806247001.txt` butir 2 + 5 (re-audit Audit76–80),
`audit80.md`, `audit73-kohort.md`, `audit62-containment-b-produksi.md`.

**Produksi tidak dimutasi.** Semua query `SELECT` saja dalam
`SET SESSION TRANSACTION READ ONLY` + `START TRANSACTION READ
ONLY` + `ROLLBACK`, via probe PHP stdin ke container (tanpa berkas
di host/container, tanpa mencetak secret): warganet laptopgrt
`warganet-AOHAPPY`, container `warganet`, DB `warganet`, MariaDB
10.11.14; v2New stbjkt, container `v2New`, DB `v2`, MariaDB
10.5.28. Kode produksi hanya dibaca (grep/hash). Tanpa
replay/bulk-cleanup/backfill/settlement/kirim live/charge.
Agregat tersanitasi: tanpa nama/telepon pelanggan; ID yang disebut
hanya ID yang sudah ada di tugas/review (Dudin, kohort 49).
Hitungan awal→akhir sesi warganet identik (payment 1101,
paylist_log 4107, pemasukan 1252); log 918/919/920 lestari
`logged`, `amount=NULL`, `applied_at=NULL` di kedua produksi.

## 1) Rekonsiliasi Dudin (warganet) — PASS

| Cek | Hasil 19:47 WIB |
|---|---|
| payment 1288 | `PAID`, tagihan 150000, kode_unik 9, metode `qris`, processed 0, waktu 2026-12-16 13:11:59 — **non-eligible** (matcher hanya UNPAID/PENDING/EXPIRED berkode) |
| pemasukan manual 1591 | **absen** (query 1591+1592 hanya mengembalikan 1592) |
| pemasukan qris 1592 | ada, 150000, 2026-12-16, tipe `qris` |
| kredit ekonomi | tepat **1** pemasukan 2026-12-16 untuk pelanggan ini (1592); tidak ada kredit kedua |
| masa aktif | **29** saat baca; log koreksi owner `/root/backup-dudin-20261217/koreksi.log` (08:41 WIB) membuktikan sesudah koreksi masa=**30**, poin=82, pemasukan 16 Des hanya 1592. `cron/status.php` mengurangi `masa_aktif` 1/hari untuk semua pelanggan >0, jadi 30→29 sesudah cron harian adalah decay normal, **bukan** sisa lunas ganda (60 tidak kembali) |
| poin | **82** (sama sebelum/sesudah koreksi) |
| paylist_log 4115 | `matched`, amount 151059, matched payment 1288, applied 2026-12-16 21:04:38, apply_note lunas via Paylist — riwayat applied **tidak diubah**; satu-satunya log matched ke payment 1288 |

Tidak ada replay/pembersihan. Residual akar (2) notif pembayaran
hilang di listener g57 dan (3) manual tidak menutup payment
berkode tetap terbuka di luar bukti ini (audit80 §Residual).

## 2) Kohort manual-lunas tapi payment berkode eligible — PASS agregat (0 kedua scope)

Definisi eligible persis matcher produksi kedua billing:
`status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT
NULL` (kode 0 pada status eligible: 0 baris kedua scope, jadi
berkode = kode>0 di bawah). Nominal harapan =
`ceil(tagihan)+ceil(ceil(tagihan)*0,7%)+kode_unik` (v2New:
`total_tagihan` sebagai dasar).

| Scope | Eligible berkode | PENDING/EXPIRED berkode | Indikasi manual-lunas |
|---|---|---|---|
| warganet `payment` | **4 UNPAID** (2026-11-02, 3 pelanggan distinct, 4 nominal distinct) | 0 / 0 | **0** |
| v2New `proforma` | **7 UNPAID** (2026-08-06 s.d. 2026-12-16, 7 pelanggan, 7 nominal distinct; 1 total ≤0) | 0 / 0 | **0** |

Indikasi manual-lunas diuji tiga lensa, semuanya 0:
(a) pelanggan berstatus `PAID` — warganet eligible: 2 yatim +
2 SUSPEND; v2New: 5 UNPAID + 1 SUSPEND + 1 UNSUBSCRIBE;
(b) pemasukan pelanggan yang sama bertanggal ≥ tanggal
invoice/terbit (semua tipe, lalu khusus manual/NULL) — 0/4 dan
0/7; (c) masa aktif >7 — warganet 0/4, v2New 1/7 (pelanggan
tetap UNPAID/SUSPEND/UNSUBSCRIBE dan tanpa pemasukan sesudah
terbit, jadi bukan bukti lunas manual). Lensa (a)+(b) akan
menangkap keadaan Dudin pra-koreksi (pelanggan PAID + pemasukan
manual sesudah invoice), jadi nol di sini bermakna; tetap dicatat
DB tidak punya tautan manual→invoice, sehingga ini bukti agregat
kuat, bukan bukti per-invoice mutlak. Tidak ada pemenang arbitrer
yang dipilih; tidak ada koreksi yang diusulkan atas baris mana pun.

Di luar kohort berkode (bukan kandidat matcher): warganet UNPAID
tak berkode 92, PENDING 5, EXPIRED 35; v2New UNPAID tak berkode 3.

## 3) Payout tak terjelaskan / matched-unapplied — PASS agregat, 1 historis terjelaskan

Frasa persis audit80 `pencairan dana` (judul atau teks):

| Scope | logged, belum applied | matched+applied | matched-unapplied | ambiguous |
|---|---:|---:|---:|---:|
| warganet | 29 (2026-11-03 s.d. 2026-12-15) | **1 = log 4115 Dudin** (historis, sudah dikoreksi §1; patch audit80 tidak membatalkan applied historis) | 0 | 0 |
| v2New | 30 (2026-10-31 s.d. 2026-12-15) | 0 | 0 | 0 |

Frasa longgar `pencairan` memberi angka sama persis; frasa
`withdraw/settlement/dana keluar/penarikan/transfer keluar/saldo
berkurang` 0 baris kedua scope. Log `logged` yang nominalnya
sama dengan nominal harapan invoice eligible berkode: **0**
kedua scope (antrean karantina containment saat ini kosong:
apply_note `containment%` 0, `audit80%` 0 — belum ada payout
masuk sesudah deploy 09:05; payout terakhir 15 Des 21:12).
Sumber log: warganet matched hanya `com.gojek.gopaymerchant`
(36 matched+applied, 35 logged) + 4033 logged tanpa paket;
v2New matched GoPay Merchant 14 + ShopeePay 7, logged termasuk
payout di atas. Payout logged tak terjelaskan tetap nol kredit
dan tidak boleh di-replay/di-apply; varian redaksi provider lain
belum terbukti ada, tetapi juga belum disaring (§5).

## 4) Perlindungan realokasi + apply otomatis — realokasi PASS, apply first-delivery FAIL

Hash produksi terverifikasi sama dengan audit80/audit62:
warganet notify `6e4682a8…`, containment_b `b73d71ff…`,
containment_release `9ec43cdf…`, paylist_apply `90a9f75d…`,
kode_unik_alloc `a4a870bf…`; v2New qris_match `e4969090…`,
containment_b `c87912cb…`, containment_release `df559a95…`,
notify `7569ac53…` (tidak berubah audit80).

- **Realokasi kode/nominal: PASS (statis).** Alokator kedua
  billing (`warganet_alokasi_kode_unik`, `qris_alokasi_kode_unik`)
  menghitung himpunan terpakai dari semua invoice
  UNPAID/PENDING/EXPIRED berkode — kode **dan** nominal harapan —
  di bawah GET_LOCK, klaim atomik `kode_unik IS NULL`. Invoice
  manual-lunas yang masih UNPAID berkode karena itu tetap memegang
  klaimnya; kodenya tidak terbit ulang ke invoice lain. Duplikat
  eligible saat ini: grup nominal sama 0, grup kode sama 0 kedua
  scope (warganet 1 pelanggan memegang 2 dari 4 eligible, nominal
  berbeda).
- **Apply otomatis rematch/duplikat: PASS karantina nol kredit.**
  Containment B hardcoded aktif kedua billing
  (`*_CONTAINMENT_B_ACTIVE=true`): semua rematch (duplikat notify
  warganet; duplikat + kode-birth v2New) dikarantina `logged` +
  apply_note, nol kredit. Ambiguous (>1 kandidat) → `ambiguous`,
  nol kredit, perlu operator. Pelepasan manual hanya CLI
  (web 403) `containment_release.php` dengan
  `--actor --evidence --paid-at --target`, tepat sekali; baris
  pencairan dana ditolak eksplisit di release (audit80).
- **Apply otomatis first-delivery: FAIL untuk teks tak dikenal.**
  Event pertama yang nominalnya cocok tepat 1 kandidat eligible
  langsung `matched` + apply dalam request yang sama (warganet
  notify inline; v2New qris_match→apply), tanpa karantina —
  kecuali frasa persis `pencairan dana` yang kini `logged` nol
  kredit. Teks non-pembayaran lain (varian payout provider lain,
  transfer masuk, dsb.) yang nominalnya kebetulan sama dengan
  invoice eligible — termasuk invoice yang kelak dilunasi manual
  tanpa menutup payment berkode — tetap bisa mengkredit sekali.
  Containment B + checkout OFF bukan bukti keamanan
  first-delivery, persis peringatan review butir 2. Jalur
  pause yang terdokumentasi adalah rollback pause/manual audit62
  (jangan buka ulang rematch rentan, eskalasi owner) + antrean
  karantina SLA ≤24 jam; **tidak ada** saklar pause/karantina
  first-delivery yang terbukti di kode produksi saat ini.
  Mitigasi faktual malam ini: kohort manual-lunas-eligible
  kosong (§2) dan tidak ada log logged cocok nominal (§3),
  sehingga tidak ada invoice terdampak yang perlu dilindungi
  saat ini — tetapi itu keadaan data, bukan kontrol. Sesuai
  review: tanpa kontrol terbukti, **NO-GO untuk jalur settlement
  first-delivery tak terbatas / pilot auto-settlement**; jangan
  pasang deny frasa luas/allowlist positif membabi buta malam
  ini. Perbaikan transaksional manual-settlement + idempotensi
  receipt + listener durable tetap keputusan owner terpisah.

## 5) Provenance kohort 49 `__default__` warganet — PASS delta 0

Enumerasi ulang definisi owner `status='UNPAID' AND (nama_mitra
IS NULL OR nama_mitra='')`: **35 NULL + 14 kosong + 0 spasi-saja
= 49**, sama persis audit73. Delta per ID terhadap daftar 49
audit73: 49/49 ada, semua masih UNPAID, 35 NULL + 14 kosong,
**0 berubah, 0 ID baru** di luar daftar. Label×status kini:
UNPAID 35/14/47 bernama=96; PENDING 1/4/0=5; EXPIRED
18/2/15=35; PAID 198/123/644=965 (PAID kosong +1 dan bernama +1
sejak audit73 = lalu lintas live, di luar kohort). Kolom snapshot
merchant di produksi masih 0 (pra-DDL, belum ada backfill).

Agregat kohort: rentang 2024-07-04 s.d. 2026-12-15,
`metode='Unknown'` 49/49, `processed=0` 49/49, id_pelanggan
distinct 14, idtrx distinct 33.

- **36 yatim** (id_pelanggan tidak ada di `pelanggan`): 34
  tagihan positif + **2 nonpositif** (ID 531, 1050, tagihan 0,
  keduanya yatim dan tak berkode). 13 cocok pelanggan.
- **Tak bisa auto-settle ber-kredit:** 47/49 tak berkode bukan
  kandidat matcher; 2 berkode (ID 1247 kode 103 nominal harapan
  3628; ID 1248 kode 104 nominal 43909, keduanya yatim, nominal
  tidak bertabrakan dengan eligible lain) — kalaupun nominalnya
  masuk dan termatch, `paylist_apply.php` menolak
  `pelanggan tidak ditemukan` sebelum kredit (nol pemasukan/masa/
  poin; baris bisa tertinggal matched-unapplied untuk operator,
  saat ini 0). Nonpositif tak berkode tidak pernah jadi kandidat.
  Alokasi baru untuk yatim/nonpositif tidak boleh otomatis:
  snapshot kohort hanya lewat enumerasi ID eksplisit audit73 di
  jendela, tanpa backfill label, tanpa invoice pengganti.
- **Duplikat ambigu:** grup tagihan sama di dalam 49 ada 10 grup
  / 42 invoice (maks 7) — tetapi 47 tak berkode sehingga bukan
  kandidat matcher dan tidak bisa menang arbitrer; 2 berkode
  nominal harapannya distinct dan tanpa tabrakan eligible.
  Grup nominal/kode sama di antara eligible berkode produksi: 0
  (§4). Bila kelak >1 kandidat cocok, matcher menandai
  `ambiguous` nol kredit (§4), bukan memilih pemenang.
- Provenance DB sendiri tetap tidak membuktikan pra-sistem-mitra
  (tanggal tumpang tindih invoice bernama, terbaru 15 Des 2026,
  mayoritas yatim) — otoritas kohort adalah konfirmasi owner +
  enumerasi ID eksplisit, persis audit73 §2. PENDING 5 + EXPIRED
  20 NULL/kosong tetap di luar kohort, tidak terserap.

## 6) Matriks

| Butir review 7806247001 | Status | Bukti |
|---|---|---|
| Dudin rekonsiliasi read-only (1288 non-eligible, 1591 absen, 1592, 1 kredit, masa 30→29 decay, poin 82, log 4115 utuh) | **PASS** | §1 |
| Agregat manual-lunas tapi eligible berkode UNPAID/PENDING/EXPIRED kedua scope | **PASS: 0/4 warganet, 0/7 v2New** | §2 |
| Payout tak terjelaskan / matched-unapplied kedua scope | **PASS agregat** (29+30 logged nol kredit; 1 applied historis Dudin terjelaskan; matched-unapplied 0, ambiguous 0) | §3 |
| Klaim berkode terlindung realokasi | **PASS statis** alokator kedua billing | §4 |
| Klaim berkode terlindung apply otomatis, karantina nol kredit | **PASS rematch/ambiguous/payout-frasa; FAIL first-delivery teks tak dikenal** | §4 |
| Jalur pause/karantina/manual-evidence mencakup first-delivery | **FAIL/BLOCKED** — manual-evidence ada (CLI release), pause hanya rollback pause/manual; first-delivery 1-hit auto-apply | §4 |
| Provenance 49: 35 NULL+14 kosong, delta per ID | **PASS delta 0, 0 baru** | §5 |
| 36 yatim + 2 nonpositif tak auto-allocate/settle | **PASS** (tak berkode / apply tolak yatim, nol kredit) | §5 |
| Duplikat ambigu dikarantina, nol kredit, tanpa pemenang arbitrer | **PASS** (grup eligible 0; ambiguous→nol kredit) | §4–§5 |

**Kesimpulan:** bagian kohort+provenance Audit81 **PASS** —
Dudin terekonsiliasi, tidak ada invoice manual-lunas yang masih
eligible berkode di kedua scope, tidak ada matched-unapplied/
ambiguous, payout applied satu-satunya adalah historis Dudin
yang sudah dikoreksi, dan kohort 49 utuh delta 0 dengan
yatim/nonpositif tidak bisa berkredit otomatis. Satu-satunya
FAIL adalah kontrol first-delivery umum (teks non-pembayaran tak
dikenal, 1 kandidat, auto-apply) — residual P0 yang sama seperti
audit62/80, bukan temuan baru dan bukan tertutup oleh kosongnya
kohort malam ini. Karena itu bukti ini mendukung Fase 0 dari sisi
kohort/provenance, tetapi **bukan** izin auto-settlement tak
terbatas/pilot dan bukan WG GO keseluruhan; gerbang lain review
(drill, paket final audit80, deny legacy, BANGKA/registrasi)
di luar bagian ini. Produksi tidak dimutasi, 918/919/920 lestari.
Tanpa merge/pilot/capture/replay/kirim live/charge.
