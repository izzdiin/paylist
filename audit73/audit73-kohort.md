# Audit73 Worker C — Enumerasi kohort historis warganet: tepat 49 ID (35 NULL + 14 kosong, semua UNPAID), delta 0 dari konfirmasi owner; produksi read-only, tanpa mutasi/backfill/settlement

**Tanggal:** 16 Desember 2026, ±09:01–09:03 WIB. **Status: PASS
enumerasi read-only; eksekusi snapshot kohort produksi tetap
BLOCKED jendela** (langkah `cohort` audit72 belum dijalankan di
produksi). Acuan: review independen `review-7756404799.txt`
(audit72: enumerasi ID eligible eksplisit read-only, verifikasi
provenance/count, delta direkonsiliasi — jangan paksa count,
jangan masukkan label hilang baru; konfirmasi kompatibilitas kode
lama sesudah snapshot writes; tanpa settlement/backfill label),
`audit70-wg-deny-merchant.md` §1/§4 (49 UNPAID NULL/kosong,
3 label bernama 47 UNPAID), `audit71-bootstrap.md` §2 (kohort
historis = `__default__`, label tidak diubah),
`audit72-bootstrap.md` §2 butir 1 (`a72_cohort_snapshot_historical`,
CLI `cohort --ids=… --expect-count=49`, snapshot
`__default__`/`hist-cohort-a72`, satu baris tidak cocok = rollback
utuh). Owner sudah mengonfirmasi 49 invoice historis NULL/kosong
milik warganet `__default__` sebelum sistem mitra.

**Produksi tidak dimutasi.** Semua query produksi `SELECT` saja di
dalam `SET SESSION TRANSACTION READ ONLY` + `START TRANSACTION
READ ONLY`, diakhiri `ROLLBACK` (laptopgrt `warganet-AOHAPPY`,
container `warganet`, DB `warganet`, MariaDB 10.11.14, PHP 7.4.33,
09:01:18 WIB; baca ulang 09:01:43 dan 09:02:01 WIB count sama).
Tanpa settle/backfill/reallocation, tanpa kirim live/charge/replay,
tanpa publish GitHub. Bukti ini hanya memuat **ID invoice +
agregat** — tanpa nama/telepon pelanggan. Skrip probe sementara
dihapus dari host dan container sesudah jalan. Log
**918/919/920 lestari** `logged`, `amount=NULL`, `applied_at=NULL`
di produksi warganet dan staging warganet.

## 1) Definisi eligible + hasil enumerasi persis

Definisi yang dipakai persis definisi konfirmasi owner/audit70:

```sql
SELECT id FROM payment
WHERE status = 'UNPAID' AND (nama_mitra IS NULL OR nama_mitra = '')
ORDER BY id;
```

Hasil 09:01:18 WIB, terkonfirmasi baca ulang dua kali dalam sesi
terpisah (09:01:43, 09:02:01) count identik:

| Kelompok | Count |
|---|---:|
| `nama_mitra IS NULL`, UNPAID | **35** |
| `nama_mitra = ''`, UNPAID | **14** |
| Spasi-saja (`TRIM=''`, panjang >0), UNPAID | 0 |
| **Total kohort** | **49** |
| UNPAID bernama (3 label, semua ada di tabel `mitra`) | 47 |
| Total UNPAID | 96 |

**Delta terhadap 49 konfirmasi owner: 0.** Tidak ada count yang
dipaksa; angka 35/14/49 sama persis dengan audit70 §1 (03:20 WIB
hari yang sama). Kolom snapshot/registry di produksi masih belum
ada (`merchant_id_snapshot` dkk 0 kolom,
`paylist_merchant_registry`/`paylist_merchant_alias`/
`paylist_legacy_deny_meta` 0 tabel) — konsisten pra-DDL, belum ada
snapshot yang tertulis di produksi.

### ID persis kohort (49, urut naik)

NULL (35):
`273,489,492,518,566,574,588,847,848,1001,1002,1003,1004,1005,1006,1007,1008,1009,1010,1011,1142,1143,1144,1145,1146,1148,1196,1197,1232,1241,1243,1247,1248,1264,1286`

Kosong `''` (14):
`377,531,565,714,789,815,941,960,1037,1050,1194,1239,1251,1257`

Gabungan untuk langkah jendela (enumerasi eksplisit ini yang
dipakai, **bukan** query ulang label kosong di hari H):

```text
php deny_cli.php cohort --profile=warganet --config=... --alloc=... \
  --ids=273,377,489,492,518,531,565,566,574,588,714,789,815,847,848,941,960,1001,1002,1003,1004,1005,1006,1007,1008,1009,1010,1011,1037,1050,1142,1143,1144,1145,1146,1148,1194,1196,1197,1232,1239,1241,1243,1247,1248,1251,1257,1264,1286 \
  --expect-count=49
```

## 2) Provenance: apa yang terbukti dan apa yang tidak

Agregat kohort (read-only, tanpa data pelanggan):

- Rentang `waktu` **2024-07-04 s.d. 2026-12-15** (terbaru ID 1286,
  15 Des 2026, NULL, tanpa kode; terlama ID 273, 4 Jul 2024).
  Distribusi per bulan menyebar 2024-07…2026-12, terbesar
  2026-04 (12), 2026-11 (8), 2026-08 (6).
- `metode='Unknown'` 49/49, `processed=0` 49/49.
- Berkode unik hanya **2/49** (ID 1247, 1248; kode 103, 104, di
  dalam kelas warganet 059–199); 47/49 `kode_unik IS NULL`.
- `tagihan>0` 47/49; **2/49 tagihan ≤0** (ID 531, 1050 — keduanya
  juga `id_pelanggan` kosong dan `layanan` kosong).
- Referensi pelanggan lemah: hanya 14 nilai `id_pelanggan`
  distinct untuk 49 baris (satu nilai dipakai 27 baris), dan
  **36/49 tidak ditemukan** di tabel `pelanggan` (13 cocok, semua
  router `WARGANET`); `idtrx` distinct hanya 33/49.
- Pembanding: 47 UNPAID bernama = tepat 3 label distinct, ketiganya
  byte-exact ada di tabel konfigurasi `mitra` (3 baris, 0 kosong),
  rentang `waktu` 2024-07-16 s.d. 2026-11-02 — **tumpang tindih**
  dengan rentang kohort.

Kesimpulan provenance yang jujur: **DB sendiri tidak membuktikan**
49 baris ini pra-sistem-mitra — tanggalnya tumpang tindih invoice
bernama, yang terbaru lahir 15 Des 2026, dan mayoritas referensi
pelanggannya yatim. Yang mengikat kohort ini adalah **konfirmasi
owner** (49 historis = `__default__`) ditambah enumerasi ID
eksplisit di §1. Karena itu:

1. Di hari H, verifikasi ulang **ID persis daftar §1** masih
   `UNPAID` + label NULL/kosong + snapshot belum ada (persis cek
   `a72_cohort_snapshot_historical`), bukan menjalankan ulang
   query label-kosong lalu mengambil hasilnya.
2. Invoice NULL/kosong UNPAID **baru** yang muncul sesudah
   enumerasi ini (jalur insert kode lama tanpa `nama_mitra` masih
   ada, §4) **tidak** masuk kohort — fail-closed sesuai desain
   audit72, menunggu keputusan owner terpisah.
3. Bila ada ID daftar §1 yang berubah status/label sebelum
   jendela (mis. terbayar), itu **delta per ID** untuk
   direkonsiliasi ke owner/auditor dan `--expect-count`
   disesuaikan hanya dengan konfirmasi — jangan paksa 49, jangan
   ganti dengan invoice lain. Catatan: fungsi kohort audit72
   menerima status `UNPAID/PENDING/EXPIRED`; perubahan ke
   PENDING/EXPIRED tetap harus dilaporkan sebagai delta, bukan
   diam-diam diloloskan, karena definisi owner adalah UNPAID.
   Perubahan ke PAID/berlabel membuat fungsi rollback utuh —
   perilaku yang benar, bukan untuk diakali.

## 3) Di luar kohort (tidak dimasukkan, dicatat sebagai residual)

Distribusi label × status produksi 09:01 WIB:

| Status | NULL | Kosong | Spasi-saja | Bernama | Total |
|---|---:|---:|---:|---:|---:|
| UNPAID | 35 | 14 | 0 | 47 | 96 |
| PENDING | 1 | 4 | 0 | 0 | 5 |
| EXPIRED | 18 | 2 | 0 | 15 | 35 |
| PAID | 198 | 122 | 0 | 643 | 963 |

- **PENDING NULL/kosong 5** (ID 479, 507, 601, 759, 1079; tanpa
  kode, `waktu` 2024-12-19 s.d. 2026-06-05) dan **EXPIRED
  NULL/kosong 20** tidak masuk kohort 49 karena definisi owner
  UNPAID. Bila salah satu PENDING berubah jadi UNPAID sebelum
  jendela, ia adalah label hilang di luar enumerasi — delta untuk
  keputusan owner, bukan tambahan otomatis.
- PAID NULL/kosong 320 tidak disentuh (tanpa backfill/settlement
  historis, sesuai larangan review).
- ID 531 dan 1050 (tagihan ≤0, tanpa referensi pelanggan/layanan)
  tetap anggota kohort menurut definisi label+status dan fungsi
  kohort audit72 tidak memeriksa tagihan; snapshot
  `__default__` untuk keduanya tidak mengubah label/status.
  Alokasi kode untuk tagihan ≤0 adalah residual jalur alokator,
  bukan alasan mengeluarkan/mengganti ID dari enumerasi tanpa
  keputusan owner.

## 4) Kompatibilitas kode lama sesudah snapshot writes

Diperiksa read-only (grep kode produksi + skema staging + DDL
audit72); uji tulis kode lama di klon **NOT RUN** worker ini —
bukti runtime snapshot kohort tetap harness klon audit72
(warganet 54/0, label lestari, idempoten, rollback utuh).

- **DDL aditif nullable:** `audit72-ddl-warganet.sql` menambah
  `merchant_id_snapshot varchar(40)`, `merchant_snapshot_source
  varchar(32)`, `merchant_snapshot_at_utc`, `expired_at`,
  `code_retired_at`, kolom retensi — semua `DEFAULT NULL`.
  Terkonfirmasi di staging warganet laptopgrt2 (DB
  `warganet_staging`, 09:02:49 WIB, 74 trigger, fence min=1):
  ketujuh kolom `IS_NULLABLE=YES`, default NULL; snapshot terisi
  41 baris sumber `observed-migration-a58` (35 `__default__`),
  `hist-cohort-a72` 0 baris di staging asli (kohort hanya di klon
  audit72), trigger `trg_a58_snapshot_immutable` BEFORE UPDATE ada.
- **Kode lama produksi tidak mengenal kolom snapshot:** grep
  read-only `/var/www/html` container `warganet` — 0 referensi
  `merchant_id_snapshot`. Snapshot writes kohort karena itu tidak
  terlihat dan tidak mengubah perilaku kode lama; label
  `nama_mitra` dan status tidak diubah langkah kohort (tanpa
  backfill).
- **INSERT kode lama berdaftar kolom eksplisit** (26 pernyataan
  INSERT/UPDATE `payment` ditemukan; semua INSERT menyebut daftar
  kolom, tidak ada `INSERT INTO payment VALUES` posisional, tidak
  ada `SELECT * FROM payment`): kolom snapshot baru terisi NULL
  default, tidak ada error kolom. Beberapa jalur insert lama tidak
  mengisi `nama_mitra` (mis. `member/payment_midtrans.php`,
  `member/payment_tripay.php`, `voucher/voucher_user.php`,
  `topup/insert.php`, `mitra/index.php`) — inilah sumber label
  hilang masa depan yang harus tetap fail-closed dan tidak boleh
  terserap kohort (§2 butir 2).
- **UPDATE kode lama eksplisit per kolom** (`status`, `metode`,
  `kode_unik`, `tagihan`, `nama_mitra`, `layanan`, `idtrx`,
  `waktu`): tidak menyentuh kolom snapshot, jadi trigger immutable
  tidak terpicu dan fence min=1 tidak memblokir. Checkpoint DB
  (DDL + snapshot kohort tertulis, kode kandidat gagal/belum
  terpasang) karena itu kompatibel dengan kode lama containment ON
  — sesuai urutan jendela audit72 §6 butir 4.
- Residual: kompatibilitas ini bukti statis + skema staging, bukan
  runtime kode lama di atas skema pasca-DDL produksi. Smoke kode
  lama (login/checkout/render) tetap wajib di jendela sesudah DDL
  sebelum kode kandidat, dan satu-satunya cara membuktikan
  runtime-nya adalah di jendela itu sendiri atau klon skema
  produksi — tidak diklaim di sini.

## 5) Matriks

| Butir review 7756404799 (kohort) | Status | Bukti |
|---|---|---|
| Enumerasi ID eligible eksplisit read-only | **PASS** | §1, 49 ID, SELECT READ ONLY 3x baca konsisten |
| Verifikasi provenance/count vs 49 owner | **PASS count, delta 0**; provenance DB saja **tidak membuktikan** pra-mitra | §2 — konfirmasi owner + enumerasi eksplisit yang mengikat |
| Delta direkonsiliasi, tidak paksa count, label hilang baru tidak dimasukkan | **PASS prosedur**; delta saat ini tidak ada | §2 butir 1–3, §3 PENDING 5/EXPIRED 20 di luar kohort |
| Tanpa settlement/backfill label | **PASS** | produksi tidak dimutasi, snapshot produksi belum ada |
| Kompatibilitas kode lama sesudah snapshot writes | **PASS statis+staging**; runtime kode lama pasca-DDL **NOT RUN** | §4 |
| Eksekusi `cohort` produksi | **BLOCKED jendela** | belum dijalankan; `--ids`/`--expect-count=49` siap §1 |

**Kesimpulan:** kohort historis warganet terenumerasi persis
**49 ID (35 NULL + 14 kosong, semua UNPAID), delta 0** dari
konfirmasi owner, siap dipakai sebagai `--ids` eksplisit langkah
`cohort` audit72 di jendela — dengan syarat verifikasi ulang ID
persis ini di hari H dan rekonsiliasi delta per ID bila ada yang
berubah. Provenance tanggal/referensi DB tidak berdiri sendiri;
otoritas kohort adalah konfirmasi owner atas enumerasi ini.
PENDING 5 + EXPIRED 20 NULL/kosong berada di luar kohort dan
tidak boleh terserap diam-diam. Kode lama kompatibel secara
statis dengan snapshot writes (kolom aditif nullable, 0 referensi
snapshot, INSERT/UPDATE eksplisit); runtime pasca-DDL tetap
dibuktikan smoke jendela. Produksi tidak dimutasi, 918/919/920
lestari. Bukan RELEASE APPROVED, bukan izin port/merge/pilot.
