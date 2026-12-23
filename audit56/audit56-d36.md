# Audit56 D36 — Retensi EXPIRED berkode unik (staging saja)

Tanggal: 14 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Keputusan owner relay PR #8 7694695881 dijalankan hanya di staging
kedua billing: warganet staging laptopgrt2 (container
`warganet-staging` :3110, DB `warganet_staging`) dan deV2 stbjkt
(container `deV2` :4600, DB terisolasi `deV2`). Tanpa deploy
produksi, merge, pilot, capture, replay, atau kirim live. Fixture
sintetis tanpa kontak; antrean efek/alert tidak di-flush (warganet
effect 0→0, alert 38→38; deV2 outbox+alert 42→42). Log 918/919/920
kedua billing dilestarikan `logged`, amount NULL, `applied_at` NULL
di awal, akhir, dan sesudah cleanup fixture. Tanpa secret di bukti
ini. D36 tidak menutup P0 rematch Audit55 atau D20; integrasi final
freeze/regresi konsolidasi D33–D35 adalah pekerjaan terpisah.

## Desain

Satu kebijakan + clock yang sama dipakai matcher, alokator,
checkout/halaman bayar, dan apply di masing-masing billing
(`paylist_d36_*` di `payment/kode_unik_alloc.php` warganet,
`qris_d36_*` di `bayarQR/qris_match.php` deV2):

- **Retensi default 30 hari sejak `expired_at`**, configurable per
  merchant di tabel baru `paylist_retention_config`
  (`merchant_key` = `nama_mitra` baris payment warganet / `router`
  baris proforma deV2; fallback baris `default`, fallback akhir 30
  bila belum ada baris). Nilai sah bilangan bulat 1..3650;
  `paylist_d36_set_retention`/`qris_d36_set_retention` adalah jalur
  ubah konfigurasi operator. Konfigurasi tidak terbaca/invalid =
  fail-closed.
- **UTC eksplisit.** Kolom baru `expired_at` dan `code_retired_at`
  (DATETIME) menyimpan waktu UTC; perbandingan dalam epoch detik,
  tidak bergantung zona DB/PHP (DB warganet WIB, deV2 UTC saat
  diperiksa). `updated_at` tidak dipakai. Eligible hanya bila
  `now_utc < expired_at + retensi×86400`; pada/setelah batas retired.
- **`expired_at` hilang/invalid/di masa depan = fail-closed:** tidak
  eligible auto-match/apply, tetapi kode tetap terpegang alokator
  (held) dan tidak di-retire sampai operator membetulkan stempel —
  kode tidak dilepas atas data yang tidak terbukti.
- **Pensiun bukan hapus.** Sweep retire (dipanggil alokator sebelum
  lock/transaksinya, satu transaksi per baris, baris invoice dikunci
  `FOR UPDATE`) menulis: (1) tombstone alokasi append-only
  `paylist_code_tombstone` (invoice, idtrx, merchant, kode, nominal
  harapan, `expired_at_utc`, `retired_at_utc`, retensi, alasan;
  unik per invoice+kode+expired_at), (2) tombstone total legacy
  Audit33 `paylist_legacy_tombstone_total` untuk nominal pensiun,
  (3) `code_retired_at` pada baris invoice. `kode_unik` tetap di
  baris; durable spent claim, bukti pembayaran, dan riwayat alokasi
  tidak dihapus/diubah sweep (teruji hitungan + baris log fixture
  utuh). Sweep idempoten.
- **Reuse hanya aman.** Kode retired bebas dipakai ulang untuk
  nominal lain. Nominal pensiun persis tidak diterbitkan ulang
  alokator dan tidak cocok ke invoice lain di matcher (tombstone
  total + tombstone D36, pertahanan ganda), karena identitas
  notifikasi (nominal + teks generik, dedupe key bisa berubah,
  pembayaran lama bisa belum pernah matched) tidak cukup membedakan
  pembayaran lama dari baru. Invoice reuse nominal sama yang
  dipaksa manual pun karantina: 0 kandidat, log `logged` tersimpan,
  tidak auto-settle; keputusan operator berbukti adalah jalannya
  (warganet lepas-manual, deV2 resolve-spent; apply menerima
  override operator hanya dari jalur berbukti itu, gerbang D36 di
  bawah kunci baris untuk jalur otomatis). Nominal sama lintas
  billing dicegah kelas modulo yang disjoint (warganet 059–199,
  v2New ≥200) plus deny-list legacy yang sudah ada.
- **Perubahan konfigurasi tidak menghidupkan retired:**
  `code_retired_at`/tombstone diperiksa sebelum retensi, permanen.
  Memperpanjang retensi sesudah retire tidak mengubah apa pun;
  mempersingkat sebelum retire membuat baris langsung tidak
  eligible dan ter-retire pada sweep berikut.
- **Penulis `expired_at`:** helper kanonis
  `paylist_d36_mark_expired`/`qris_d36_mark_expired` (transisi
  UNPAID/PENDING→EXPIRED + `expired_at=UTC_TIMESTAMP()` satu UPDATE
  berpenjaga) dan callback warganet `payment/status-handler.php`
  staging kini menulis `expired_at` UTC pada transisi EXPIRED yang
  sama. deV2 tidak punya handler callback hidup; penulis EXPIRED
  deV2 lain wajib memakai helper itu (residual di bawah).
- Clock uji harness lewat env `PAYLIST_D36_NOW_UTC` /
  `QRIS_D36_NOW_UTC` (epoch atau `Y-m-d H:i:s` UTC); tidak ada jalur
  HTTP yang mengisinya, nilai invalid = fail-closed.

Migrasi staging idempoten (`audit56-d36-work/migrate-a56.php`,
SHA-256 `29ce2c80bba5ce052d1f9ba9d1448e88645cbaa9cc4a85877ee14798fe3a92b6`):
kolom `expired_at` + `code_retired_at` pada `payment` (warganet) /
`proforma` (deV2), tabel `paylist_retention_config` (seed
`default=30`) dan `paylist_code_tombstone`. Dijalankan sebelum kode
baru dipasang; sesudah cleanup fixture kedua staging berisi tepat
1 baris konfigurasi (`default=30`) dan 0 tombstone D36.

## Berkas diubah + hash

Hash sebelum diverifikasi cocok baseline Audit55 sebelum menimpa
(abort bila beda); backup `.bak` di luar webroot
(`backup-audit56-20261214/` di masing-masing staging, termasuk
`hash-sebelum.txt`, `hash-sesudah.txt`, `rollback.sh`); mode akhir
644; `php -l` bersih semua berkas di container sebelum dan sesudah
pasang. Urutan pasang: migrasi → alokator/matcher → apply →
checkout/status-handler.

Warganet staging:

| Berkas | Sebelum | Sesudah D36 |
|---|---|---|
| paylist/paylist_match.php | `0aa4a38523492e20ab37e79228e9b7c67cbe4ae80ac8b9c9f098e1c95430cce1` | `68862373e7885c96ad7aa727732618a101bb6f156d46e427c2368a3db2deda25` |
| paylist/paylist_apply.php | `018435a8cd4f9b3fe8a7edcadbe596ecf2476877398a81854f720efa2272a1ec` | `32d1e7f0293a35ab752f0780c6a234f69895adb406dfe10627cfef990c000783` |
| payment/kode_unik_alloc.php | `00e1c93c40b21b2f86f8ca347648cac33496a69613523425a8beb64bfeb2e1e7` | `bb1791ee13f80eb4548b5dc7cb2dc7c9ec952d0d1e47a418c64974257a03dd24` |
| payment/checkout.php | `34afc320ce0638697f3f539f849926f20d9d382faf230c47729e848cddcb94ee` | `6634c83bcaa2318c764176623cf15da31c654cc060ef063bcfb6e1ab6cfeae43` |
| payment/status-handler.php | `ddaa6917c7af50f96fa63892621ae45aaa989a5bd4f21a1dc56e30f2f6231979` | `98a2ed6796f896f210f766d5f97d1e9ba82ee4f890de0845ecc5f05ee1d4ead4` |

deV2 staging:

| Berkas | Sebelum | Sesudah D36 |
|---|---|---|
| bayarQR/qris_match.php | `fac41eb3671e7d1905e3a207b9368d47f6ebc6b9ed5a4383679fb29c1f1770da` | `5460eab12324c55b5f779d6ba831a1679d9723f0c3d8e4f5f2d9e30298b3c1a6` |
| bayarQR/qris_apply.php | `c3f50f446dfccbf9f35a5d4b4ea142c56136af4fdadfe6ecfc8a3b088c152109` | `dcb65852943ff7c9ce8563f26db71cc966650cfcbbf0330a5dda1c47ad81d6fd` |

Catatan tabrakan run paralel: sesudah deploy D36, run Audit56 P0
yang berjalan bersamaan memasang perubahan rematch di atas berkas
D36 yang sama (diff terverifikasi: baris D36 utuh, perubahan P0
aditif). Hash saat pemeriksaan terakhir berubah karena itu
(warganet match `e024592a…`, apply `0952b67e…`; deV2 match
`e5594e98…`, apply `8c20e597…`) dan pemeriksaan ringan kebijakan
D36 di berkas terkini kedua staging tetap benar
(`eligible-1s=1 eligible-batas=0 retensi=30`). Angka harness di
bawah adalah run final atas hash D36 di tabel.

## Harness fixture sintetis (angka persis)

Harness: `audit56-d36-work/a56d36-harness-wg.php`
(SHA-256 `a0603d1f5475cc3754b65c98e0809ee7b36837dc253734a7524a9d8f3319dc63`)
dan `audit56-d36-work/a56d36-harness-dev2.php`
(SHA-256 `c9271fc03ca69d62910812448cdd8d19c681c299e61b3935e3c827c9bd53cc4c`).
Clock dibekukan T0 = 2026-12-14 03:00:00 UTC. Fungsi
matcher/apply/alokator dipanggil langsung (secret notify tidak
dipakai); smoke HTTP terpisah di bawah.

- **Main warganet: 49 PASS / 0 FAIL. Main deV2: 49 PASS / 0 FAIL.**
  Isi sama di kedua billing:
  - Batas persis: `expired_at+30 hari` kurang 1 detik eligible+held,
    tepat pada batas tidak eligible+tidak held, +1 detik tidak
    eligible. Hari 29 eligible; 30/31/60/90 tidak eligible.
  - `expired_at` NULL/kosong/`0000-00-00`/bukan tanggal/tanggal
    mustahil/masa depan: fail-closed (tidak eligible, kode held).
    Retired tidak eligible walau umur dalam retensi. Clock env
    invalid fail-closed. Konfigurasi invalid (0) fail-closed held;
    set retensi 0/3651 ditolak; merchant 7 hari membuat umur 8 hari
    tidak eligible sementara default 30 tetap eligible.
  - EXPIRED 29 hari berkode: match + settle tepat sekali (PAID,
    pemasukan 1, masa +30), duplikat dedupe sesudahnya idempoten
    tanpa kredit kedua.
  - EXPIRED 31 hari: 0 kandidat, log `logged` karantina tersimpan,
    tanpa settlement; binding manual + apply otomatis ditolak
    gerbang D36 di bawah kunci; lepas operator berbukti
    (warganet manual-release / deV2 resolve-spent) settle tepat
    sekali.
  - Sweep EXPIRED 60 hari: retired, `kode_unik` tetap,
    `code_retired_at` = T0 UTC, tombstone alokasi lengkap +
    tombstone total legacy tertanam, bukti log/spent claim utuh;
    sweep ulang idempoten (tombstone tetap 1). Config 30→90 sesudah
    retire tidak menghidupkan (tetap 0 kandidat). Config 30→7
    sebelum retire: eligible→tidak eligible→ter-retire sweep.
    `expired_at` hilang: tidak retired walau sweep pada T0+90 hari,
    kode held, 0 kandidat. deV2: alokator pada proforma retired
    mengembalikan kode null.
  - Reuse: invoice baru berkode retired yang sama, nominal beda —
    notifikasi lama belum pernah matched dengan dedupe key berubah
    atas nominal lama tidak melunasinya (log `logged` tersimpan),
    notifikasi nominal baru settle tepat sekali. Reuse nominal
    persis sama (dipaksa manual): karantina 0 kandidat, tidak
    auto-settle, bukti tersimpan.
  - `mark_expired`: menulis `expired_at` UTC (selisih ≤5 detik dari
    `UTC_TIMESTAMP()`), panggilan ulang menolak.
  - Alokator nyata di TEMPORARY TABLE terisolasi per sesi (deny-list
    fixture segar; deny-list staging asli basi, lihat residual):
    semua kode kandidat lain diisi, alokator me-reuse kode retired
    (warganet 630 / deV2 800) untuk nominal beda sesudah sweep
    menanam tombstone; untuk base yang sama alokator menolak nominal
    bertombstone dan memilih kode lain (700 / 801). Tabel asli
    kembali terlihat sesudah temp table di-drop.
- **Lomba retire vs settle: 4/4 PASS tiap billing.** Fixture EXPIRED
  tepat batas, matched pada T0−1 detik; worker apply (clock T0−1)
  dan worker sweep (clock T0) bersamaan. Tepat satu hasil tiap
  putaran: settle menang (PAID, pemasukan 1, masa 30, tombstone 0)
  atau retire menang (EXPIRED, pemasukan 0, masa 0, tombstone 1,
  apply ditolak karantina D36). Warganet retire menang 3, settle 1;
  deV2 settle menang 3, retire 1. Nol pembayaran hilang/ganda.
  Lomba tambahan warganet apply+sweep+duplikat: retire menang,
  duplikat rematch `logged`, tanpa settlement ganda.
- **Restart:** proses + koneksi PHP segar (`check-state`) membaca
  keadaan retired + tombstone alokasi + tombstone total utuh di
  kedua staging. Restart container tidak dilakukan (staging dipakai
  run paralel; keadaan D36 seluruhnya di DB).
- **Rollback rehearsal:** salinan backup `.bak` kedua staging
  dipulihkan ke direktori temp di server; hash hasil pulih cocok
  persis hash sebelum D36 untuk ketujuh berkas. Rollback DB tidak
  dijalankan: kolom/tabel D36 aditif dan membuangnya akan menghapus
  riwayat tombstone; skrip rollback berkas siap di
  `backup-audit56-20261214/rollback.sh` masing-masing staging.
- **Cleanup fixture:** sisa 0 (pelanggan/invoice/log/tombstone
  fixture) kedua billing; 918/919/920 utuh sesudahnya. Tombstone
  fixture ikut dibersihkan harness — jalur kode tidak pernah
  menghapus tombstone.
- **Smoke:** root 302, notify GET 405, notify POST tanpa secret 401
  kedua staging; log container 15 menit tanpa fatal/parse error.

Total run final: **106 PASS / 0 FAIL** (49+49 main, 4+4 lomba),
di luar pemeriksaan restart/rollback/smoke di atas.

## NOT RUN / residual

- **Alokasi kode baru end-to-end di tabel staging asli: NOT
  RUN/BLOCKED** deny-list legacy basi di kedua staging (warganet
  synced 2026-12-12, deV2 2026-12-11; TTL 24 jam) sehingga
  alokator fail-closed sebelum memilih kandidat — keadaan lama sejak
  Audit54/55, bukan akibat D36. Sweep D36 berjalan sebelum
  alokator dan tetap ter-commit walau alokasi gagal. Alokasi nyata
  teruji di TEMPORARY TABLE terisolasi (di atas); sinkronisasi
  deny-list produksi/staging butuh keputusan owner terpisah.
- **HTTP notify terautentikasi end-to-end: NOT RUN** (secret tidak
  dipakai/ditampilkan); fungsi yang dipanggil notify teruji
  langsung + smoke 405/401.
- **Baris EXPIRED lama tanpa `expired_at`** (warganet staging 35
  baris EXPIRED tanpa kode saat diperiksa; produksi warganet
  payment 1284 EXPIRED berkode dari Audit55 tidak disentuh): tidak
  eligible dan kodenya held selamanya sampai operator mengisi
  `expired_at` terbukti atau memutuskan lain. Backfill dari
  `updated_at`/waktu lokal sengaja tidak dilakukan (keputusan D36:
  jangan `updated_at`, missing fail-closed). Port produksi butuh
  keputusan backfill terpisah sebelum D36 diaktifkan di sana.
- **Penulis EXPIRED deV2** selain helper baru belum ada yang hidup;
  callback/operator yang menandai EXPIRED tanpa helper akan
  menghasilkan baris held fail-closed (aman, tetapi kode tidak
  bebas). Callback Midtrans/Tripay warganet selain status-handler
  staging tidak diaudit di sini.
- **Nominal pensiun terblokir permanen** untuk auto-match/alokasi
  (tombstone total + D36). Kode bebas, tetapi nominal persis yang
  sama untuk paket yang sama tidak pernah auto-settle lagi;
  pembayaran sah bernominal itu masuk karantina operator. Pool
  nominal per base menyusut seiring pensiun; kebijakan pelepasan
  tombstone nominal (mis. sesudah umur jauh lebih panjang dengan
  identitas pembayaran lebih kuat) butuh keputusan owner terpisah.
- **Force-match** tetap hanya untuk kandidat eligible; target
  retired/karantina D36 dilepas lewat manual-release (warganet) /
  resolve-spent (deV2) berbukti, bukan force-match.
- Regresi konsolidasi D33–D35 dan final freeze: belum dijalankan di
  pekerjaan ini (run paralel Audit56 P0 menyentuh berkas yang sama;
  harness Audit55 lama yang membuat EXPIRED tanpa `expired_at` kini
  memang fail-closed oleh D36 dan perlu fixture `expired_at`).
- Produksi tidak berubah. Merge/pilot/capture/release tetap
  **RELEASE HOLD**; B14/CAPTURE tetap false.
