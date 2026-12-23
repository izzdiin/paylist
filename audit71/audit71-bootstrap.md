# Audit71 item 2 — Bootstrap/refresh/status deny + merchant mapping kedua billing: PASS mekanisme staging (warganet PHP 7.4 klon trigger+seed 58/0, v2New deV2 klon trigger+seed 40/0), eksekusi produksi BLOCKED jendela

**Tanggal:** 16 Desember 2026, ±06:00–06:20 WIB. **Status: PASS
mekanisme + source terpublish; bukan RELEASE APPROVED.** Acuan:
review independen `7752367061`, keputusan owner `7752473437` butir 2,
klarifikasi `7752443669` (kohort historis warganet NULL/kosong =
`__default__`) dan `7748104380` (BANGKA satu merchant, baris legacy
utuh). **Produksi tidak dieksekusi/dimutasi** kedua billing; tanpa
backfill/reallocation/settlement historis, tanpa WA live, tanpa
charge/replay. Uji tulis hanya di klon terisolasi
`a71wg_clone`/`a71wg_clone2` (laptopgrt2) dan `a71v2_clone`
(stbjkt/deV2), semuanya **dihapus** sesudah uji. Staging asli hanya
dibaca: warganet deny gen26 epoch 1797366073 count1 registry 54
fence=1 alert=0; deV2 deny gen37 epoch24 count4 registry 50 fence=1;
**918/919/920 lestari** `logged`, `amount=NULL`, `applied_at=NULL`
di kedua staging awal–akhir. Containment ON, checkout OFF,
min=1, B14/CAPTURE false, Tripay deferred tidak diubah.

## 1) Source terpublish (`audit71-bootstrap/`, SHA-256)

| Berkas | Byte | SHA256 |
|---|---:|---|
| `deny_bootstrap.php` | 18.575 | `55590adb532746283f8effb09528cf7595c1ff6bc46ac60da4904b8119b23a8c` |
| `deny_cli.php` | 5.578 | `4c71c3cbdc8d51e273b6c014d9c25959ae8e8bf39cff1b61df58f11dcf49e1bd` |
| `deny-refresh.cron` | 1.812 | `28c441d89251771a0c0e251f577cfca3fff5105bc7f4c355e177f2575b25e136` |
| `patch-reader-ttl-warganet.diff` | 1.150 | `992dc8af84096f25e99c1c66a9564630cd569bdada5ca0b540404046c7270815` |
| `patch-reader-ttl-v2new.diff` | 1.135 | `aff5897b03b1299bd31988e5f07755bba341ff7980efcdc608713cba443714f7` |
| `harness-a71-warganet.php` | 14.568 | `8fbf086e432e112b3d1ef08e9b215e5f58a9edd102de3d1efa476427a0f6fbce` |
| `harness-a71-v2new.php` | 11.661 | `73d80a421f28fdeca79821ed0f10cfb9583e62eacf144bc7975f4f8188245459` |
| `harness-worker.php` | 1.533 | `0f17628aa03bb82340fdcd2b1db22edd9537b0364bd556f1ae06f38605fc4fa7` |

Basis patch reader: `payment/kode_unik_alloc.php` staging
81.205 byte `7516c010…` dan `bayarQR/qris_match.php` deV2
223.335 byte `60e246d2…` (freeze audit68, tidak diubah di staging;
patch hanya diterapkan pada salinan klon).

## 2) Rancangan final

- **Snapshot otoritatif** (`a71_export_snapshot`): ekspor read-only
  satu transaksi dari billing sumber, eligible matcher
  `UNPAID/PENDING/EXPIRED` berkode, total
  `ceil(base)+ceil(ceil(base)×0,007)+kode_unik` (v2New base
  `total_tagihan` bila >0 selain itu komponen), disaring kelas
  lawan (deny warganet mod 059–199 dari v2New; deny v2New mod
  200–999 dari warganet), epoch = `UNIX_TIMESTAMP()` DB sumber di
  transaksi yang sama. Berkas JSON mode 600 via CLI `export`.
- **Validasi sebelum tulis**: `source_billing` persis label
  produksi (`v2new-prod`/`warganet-prod`; override staging hanya
  dengan env `A71_ALLOW_STAGING_SOURCE=1`), epoch ≥1, umur sumber
  −300..86.400 detik, total int unik kelas mod benar, count +
  digest kanonik sha256 cocok. Snapshot kosong hanya sah bila
  ekspor membuktikan eligible nol (count 0 + digest sha256 string
  kosong). Gagal = tanpa tulis.
- **Bootstrap atomik CAS**: GET_LOCK alokator yang sama
  (`paylist_kode_unik_warganet`/`paylist_kode_unik_v2new`) +
  satu transaksi pada **koneksi yang sama**; meta+total+log lahir
  bersama. Meta hilang (seed warganet) → gen1/ver1; meta seed
  persis gen1/epoch1/count0/digest-kosong (seed v2New) → CAS
  `WHERE generation=1 AND source_epoch=1` ke gen2/ver2. Keadaan
  lain/inkonsisten ditolak. Tidak ada jendela meta-segar-kosong
  fabrikasi.
- **Refresh 6 jam**: meta hilang/seed → bootstrap; selain itu sync
  resmi yang ada (CAS generation + epoch monotonik + log
  append-only, GET_LOCK koneksi sama). Epoch sama + digest sama =
  no-op idempoten tanpa tulis (refresh tumpang tindih aman);
  epoch sama digest beda / epoch lama / snapshot basi ditolak
  tanpa tulis. Sumber tidak tersedia = tidak sync = menua →
  fail-closed; dilarang bump `synced_at` saja. Contoh cron +
  alur salin snapshot antar-host di `deny-refresh.cron`
  (**belum terpasang** di mana pun; pemasangan = langkah jendela).
- **TTL umur sumber, bukan impor**: status, validasi, dan patch
  reader memakai `UNIX_TIMESTAMP() - source_epoch` (tolak
  <−300 atau >86.400). `synced_at` hanya jejak audit. Snapshot
  lama yang baru diimpor tidak mendapat TTL baru — terbukti §3.
- **Status operator CLI** (`deny_cli.php status|bootstrap|refresh|
  export|merchant`): satu baris state/umur-sumber/generation/
  count/source/digest12, exit 0 FRESH, 1 WARN (>12 jam),
  2 STALE/INVALID (termasuk meta hilang/seed/isi-log tidak cocok).
  Tidak mengirim WA/email (D35 tetap mati).
- **Merchant mapping** (`a71_merchant_ensure` idempoten): satu
  merchant + tepat satu alias terbuka per label nyata,
  `merchant_id` opaque dibangkitkan di tempat, resolve stabil,
  duplikat/alias lintas merchant ditolak, tanpa fallback, tanpa
  menyentuh tabel legacy. Warganet: `Ridwan`, `Ilham suherman`,
  `Izzudin` (3 label bernama terverifikasi konfigurasi produksi
  audit70: UNPAID 40/1/6 = 47). Kohort historis 35 NULL + 14
  kosong UNPAID = `__default__` hanya lewat
  `a71_resolve_label(..., historicalCohort=true)`; label kosong
  masa depan tanpa kohort = `null` fail-closed; label historis
  tidak diubah (tanpa backfill). v2New: `BANGKA` satu
  merchant/satu alias; baris legacy `router` id 1+2 tidak
  dihapus/diubah, seleksi router tidak diubah; label kosong tanpa
  otorisasi eksplisit = `null` (bukan diam-diam BANGKA/default).
- Deny resiprokal hanya melindungi klaim legacy lintas-kelas yang
  sudah ada; **tidak** diklaim atomik global antar-billing.

## 3) Bukti uji klon (trigger 73 + seed persis, allocator ter-patch)

Klon dibuat dari struktur+trigger staging asli (warganet 96 tabel,
deV2 94 tabel, masing-masing 73 trigger) + seed minimum persis DDL
(fence min=1, retensi `__default__`, registry hanya `__default__`;
warganet deny meta kosong + alert=0; v2New deny meta seed
gen1/epoch1). Snapshot harness berlabel `*-staging` (mekanisme,
bukan klaim snapshot otoritatif produksi; snapshot produksi tidak
diambil pada item ini). Ekspor bentuk-query dari klon menghasilkan
count 0 (eligible kelas lawan di klon memang nol) dan lolos
validasi profil seberang.

**Warganet — PHP 7.4.33 target** (image `html-v2`, jaringan
staging, DB MariaDB 11.8.9): **58 PASS / 0 FAIL**. Termasuk:
validasi negatif 7 (digest/mod/count/epoch basi/masa depan/label/
duplikat); status INVALID + alokasi null sebelum bootstrap;
bootstrap gen1 + reader ter-patch + status FRESH + bootstrap
ulang ditolak; alokator melewati total deny (kode 2→3); ensure 3
label created + idempoten + duplikat/alias lintas ditolak;
historis NULL/`''` → `__default__`, masa depan kosong → null,
tak dikenal/`ridwan` → null; alokasi 3 label snapshot benar label
lestari; alokasi historis NULL snapshot `__default__` label tetap
NULL; refresh CAS gen1→2, noop tumpang tindih, epoch sama digest
beda + epoch lama ditolak tanpa tulis; CLI status FRESH exit0;
**TTL sumber**: `synced_at=NOW()` tetapi `source_epoch` basi
90.000 detik → status STALE exit2, reader menolak, alokasi null,
CLI exit2; rollover refresh gen2→3 FRESH alokasi lahir;
**concurrency** 2 refresh snapshot sama + 4 alokator bersamaan:
generation naik tepat 1 (3→4, satu ok satu noop), 4 kode unik;
bootstrap kosong tervalidasi di clone2 (digest salah ditolak
dulu); 918/919/920 klon lestari.

**v2New — PHP 8.4.27 runtime deV2** (MariaDB 11.4.14):
**40 PASS / 0 FAIL** (run pertama 39/1 karena assert harness salah
mengira kode ≥200; kode v2New mulai 150, mod total 200 — assert
diperbaiki, klon dibuat ulang bersih, run final 40/0). Termasuk:
seed meta persis + status INVALID seed + alokasi null sebelum
bootstrap; bootstrap seed CAS gen2/ver2 + reader + FRESH +
bootstrap ulang ditolak; BANGKA ensure satu merchant/satu alias
idempoten, duplikat ditolak, **router legacy 1+2 BANGKA utuh**
awal–akhir; kosong/tak dikenal/`bangka` → null; alokasi BANGKA
kode 150 mod 200 snapshot benar; router asing fail-closed;
refresh CAS gen2→3 + noop + epoch lama ditolak; CLI FRESH exit0;
TTL sumber STALE walau `synced_at` segar + reader menolak +
alokasi null; rollover gen3→4; concurrency 2 refresh + 4
alokator generation tepat +1 (4→5) kode 152–155 unik;
918/919/920 klon lestari.

Klon, berkas sementara, dan salinan `db_config.php` di host
**dihapus** sesudah uji; merchant_id klon ikut terhapus (tidak
disalin ke mana pun).

## 4) Matriks PASS / FAIL / BLOCKED

| Butir | Status | Bukti |
|---|---|---|
| Bootstrap deny meta-hilang (warganet) + meta-seed (v2New), atomik GET_LOCK koneksi sama | **PASS** klon trigger+seed | §3 gen1 / gen2 CAS |
| Snapshot otoritatif: ekspor read-only + validasi + kosong hanya terbukti nol | **PASS** mekanisme; snapshot produksi **NOT RUN** item ini | §2–§3 ekspor klon count0 valid |
| Refresh CAS 6 jam + noop tumpang tindih + penolakan tanpa tulis | **PASS** klon; cron **belum terpasang** | §3; `deny-refresh.cron` contoh |
| TTL umur sumber (bukan impor) di validasi/status/reader | **PASS** klon ter-patch | §3 STALE walau `synced_at` segar |
| Stale fail-closed + rollover | **PASS** klon kedua billing | §3 |
| CLI operator/status exit 0/1/2 tanpa WA | **PASS** klon (FRESH/STALE teruji; WARN dari ambang yang sama) | §3 |
| Merchant warganet 3 label + kohort historis `__default__` label lestari | **PASS** klon; eksekusi produksi **BLOCKED** jendela | §3 |
| BANGKA satu merchant/satu alias, legacy router utuh | **PASS** klon; eksekusi produksi **BLOCKED** jendela | §3 |
| Concurrency alokator + refresh tumpang tindih | **PASS** klon kedua billing | §3 generation tepat +1, kode unik |
| PHP 7.4 target warganet / runtime v2New, trigger+seed | **PASS** | 58/0 PHP 7.4.33; 40/0 PHP 8.4.27 |
| Wiring kohort historis ke alokator/registrasi aplikasi | **FAIL/BLOCKED** — `a71_resolve_label` belum dipanggil alokator; resolve lama masih memetakan NULL→`__default__` tanpa flag kohort | §5 |
| Patch reader TTL di staging asli/freeze | **BELUM** — hanya salinan klon; deV2 epoch fixture 24 akan STALE fail-closed sampai refresh otoritatif | §5 |
| Bootstrap/merchant/cron produksi | **BLOCKED** DDL/jendela/konfirmasi jadwal | produksi tidak dieksekusi |

## 5) Residual / urutan jendela

1. **Wiring label kosong wajib sebelum port**: alokator lama
   (`paylist_d36_resolve_merchant_id`/`qris_d36_resolve_merchant_id`)
   masih memetakan NULL/kosong → `__default__` tanpa membedakan
   kohort historis vs masa depan. Port harus memanggil kebijakan
   `a71_resolve_label` dengan flag kohort hanya untuk invoice
   historis terverifikasi (warganet pra-mitra), dan menolak label
   kosong masa depan; registrasi v2New adalah item 3 terpisah.
   Sampai wiring itu teruji, klaim "masa depan tidak diam-diam
   default" hanya berlaku di lapisan kebijakan ini, bukan jalur
   alokator lama.
2. **Urutan patch reader**: terapkan `patch-reader-ttl-*.diff`
   bersamaan/sesudah refresh snapshot otoritatif pertama. Di deV2
   saat ini `source_epoch=24` (fixture), jadi patch tanpa refresh
   membuat deny STALE dan alokasi fail-closed — perilaku yang
   benar, tetapi harus disadari sebelum diterapkan ke staging
   bersama/produksi.
3. Urutan jendela per billing: DDL → ekspor resiprokal segar →
   validasi → bootstrap → merchant ensure (3 label warganet /
   BANGKA) → status FRESH + verifikasi digest/count dua kali baca
   → patch reader + kode kandidat → cron 6 jam + status terpasang.
   Tanpa snapshot otoritatif segar, alokasi tetap fail-closed.

**Kesimpulan:** mekanisme bootstrap/refresh/status deny dan
merchant mapping kedua billing final dan teruji di klon
trigger+seed pada runtime target, dengan TTL umur sumber dan
concurrency terbukti. Yang tersisa: wiring kohort ke alokator,
review source ini, lalu eksekusi jendela — bukan RELEASE
APPROVED. Produksi tidak dieksekusi, 918/919/920 lestari.
