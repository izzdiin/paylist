# Audit57 Pekerja C — D36 exhaustion / backfill / cleanup regresi (staging saja)

Tanggal: 14 Desember 2026, ±21:16–21:40 WIB. **Status: PARTIAL /
RELEASE HOLD.** Acuan audit ChatGPT PR #8 `7699301415`, bukti
`audit56-d36.md` + `audit56-regresi.md`. Staging saja: warganet
laptopgrt2 (`warganet-staging` :3110) dan deV2 stbjkt (`deV2` :4600),
SSH cloudflared kunci `muse_bridge`, `UserKnownHostsFile` eksplisit,
stdin `/dev/null`. Tanpa produksi, merge, pilot, capture, replay,
secret, atau kirim live; antrean tidak di-flush (warganet effect
0→0, alert 38→38; deV2 effect 0→0, alert 42→42). Log 918/919/920
kedua billing dilestarikan `logged`, amount NULL, `applied_at` NULL,
rematch_count 0 di awal dan akhir. Pekerja ini tidak mengubah berkas
aplikasi staging; alat baru hanya di
`audit57-d36-work/` (disalin ke `/tmp/a57d36-*` container untuk run).
Pekerja paralel audit57 (P0/callback) mengubah berkas matcher/apply/
callback selama run ini — hash akhir dicatat di bawah, fungsi
`merchant_key` D36 terverifikasi tidak berubah; angka harness adalah
run terakhir atas kode saat itu.

**Hasil persis: model selftest 14 PASS / 0 FAIL; harness warganet
20 PASS / 5 FAIL; harness deV2 20 PASS / 5 FAIL.** Sepuluh FAIL
adalah gap merchant-key yang sama di kedua billing (di bawah), bukan
kegagalan harness. Config-vs-allocate konkuren **NOT RUN** kedua
billing (alasan di bawah). Provenance purge orphan 109/49 audit56
**tidak dapat dibuktikan per baris** (FAIL jujur di bawah).

Alat (`audit57-d36-work/`, SHA-256): `exhaustion-model.php`
`d5af85d6…`, `backfill-classifier.php` `6c04eacd…`,
`cleanup-allowlist.php` `4265c89c…`, `harness-wg.php` `859c5548…`,
`harness-dev2.php` `2f770637…`; log di `audit57-d36-work/logs/`.

## 1. Exhaustion pool tombstone permanen — model + ambang alert

Tombstone total bersifat permanen dan hanya bertambah: nominal
pensiun tidak pernah diterbitkan ulang dan tidak auto-match lagi,
tanpa TTL deletion/release (tidak diimplementasikan, tidak
diusulkan diam-diam). Pool **bersama lintas merchant** —
merchant_key hanya memilih retensi; kode terpegang (held: UNPAID/
PENDING/EXPIRED eligible atau timestamp tidak terbukti) memblokir
kode itu untuk semua base, sedangkan tombstone/deny-list memblokir
nominal persis (untuk satu base setara satu kode kandidat).

Kapasitas per base = kode c=1..999 dengan `(base+fee+c)%1000` di
kelas modulo billing (fee = ceil(0,7% base)): **warganet 059–199 →
140 atau 141** nominal per base (residu yang hilang karena c=1000
tidak ada), **deV2 ≥200 → 799 atau 800**. Artinya base paket yang
sama di warganet hanya menampung ±141 pensiun EXPIRED seumur hidup
sistem sebelum alokator tidak bisa menerbitkan nominal base itu
lagi; deV2 ±800. Kode bebas dipakai ulang untuk nominal/base lain,
jadi exhaustion adalah per base (dan per nominal), bukan global —
tetapi paket populer berbase tetap adalah yang pertama habis.

Proyeksi skenario (rate pensiun per base per hari, bukan ramalan):
warganet cap 141 habis dalam 1410 hari pada 0,1/hari, 141 hari pada
1/hari, 28,2 hari pada 5/hari; deV2 cap 800 dalam 8000/800/160
hari. Rate nyata wajib dihitung dari `retired_at_utc` tombstone per
merchant/base di produksi saat port — staging terlalu sedikit
(warganet 3 tombstone D36, deV2 2, semuanya fixture audit56/57).

Keadaan staging akhir (model read-only, 14 Des ±21:37 WIB):
warganet held codes distinct 34, missing-timestamp held 1,
tombstone D36 3 + legacy 3, deny 1; base teratas 100000: kapasitas
141, terblokir 23 (16,31%), bebas 118. deV2 held 48, missing 1,
tombstone 2+2, deny 4; base 100000: kapasitas 799, terblokir 41
(5,13%), bebas 758. Alert terburuk base teratas kedua billing: OK.

Ambang alert usulan (aktivasi pengiriman = keputusan owner;
alat hanya menghitung): INFO ≥50% terblokir atau proyeksi habis
≤180 hari; WARN ≥70% atau ≤90 hari; HIGH ≥85% atau ≤30 hari;
CRITICAL ≥95%, ≤7 hari, atau sisa bebas ≤ max(5, 5% kapasitas).
Selftest 14/0 membuktikan kapasitas 140/141 dan 799/800,
monotonisitas (bebas hanya menyusut), ambang, dan aritmetika
proyeksi. Relief yang sah hanya: base/fee baru, pelebaran kelas
modulo (keputusan owner, wajib tetap disjoint lintas billing), atau
kebijakan pelepasan berbukti identitas pembayaran lebih kuat
(belum ada). Interim konservatif audit56 tetap aman tetapi tidak
scalable — persis temuan auditor; model ini menutup sisi
pengukuran/alert, bukan sisi kapasitas.

## 2. Stabilitas merchant key — FAIL 5/5 per billing

`merchant_key` = `trim(nama_mitra)` warganet / `trim(router)` deV2,
dipotong 191 char, kosong → `default`, dibaca dari baris invoice
saat ini setiap kali eligibilitas/held/retire dievaluasi. Teruji
fixture A57D36 kedua billing:

- PASS: trim; kosong/null → `default`.
- **FAIL truncasi:** dua merchant berbeda sesudah char 191 menjadi
  kunci yang sama persis.
- **FAIL case:** konfigurasi `…-CaseKey` 7 hari terbaca juga untuk
  lookup huruf kecil (kolasi DB case-insensitive) — merchant
  case-variant berbagi konfigurasi.
- **FAIL `default` literal:** merchant bernama `default` tidak
  terbedakan dari merchant kosong.
- **FAIL rename menghidupkan:** EXPIRED umur 10 hari, merchant
  retensi 7 → tidak eligible; `nama_mitra`/`router` diubah ke
  kosong (default 30) → eligible lagi. Jalur ubah nyata ada:
  `mitra/bayar_tagihan.php` warganet meng-UPDATE `nama_mitra`
  payment; router proforma snapshot saat terbit tetapi barisnya
  sendiri tidak immutable.
- **FAIL rename memensiunkan prematur:** merchant retensi 90
  eligible umur 10 hari; rename ke merchant retensi 7 → tidak
  eligible dan siap di-retire sweep berikut.

Perbaikan yang dibutuhkan (belum dikerjakan — menyentuh skema +
berkas yang sedang diubah pekerja paralel): snapshot
`merchant_key` immutable pada alokasi/transisi EXPIRED (backfill
baris lama hanya sebagai observed-at-migration berprovenance),
tolak kunci >191 dan `default` sebagai nama merchant, kanonikalisasi
case eksplisit, dan eligibilitas membaca snapshot, bukan baris saat
ini. Interim aman: retensi per merchant jangan diaktifkan untuk
merchant yang bisa di-rename; pakai `default` saja sampai snapshot
ada. Konfigurasi staging saat ini: `default=30` + satu merchant
fixture audit56 tersisa per billing (tidak di-purge pekerja ini,
bukan fixture kami).

## 3. Konfigurasi vs sweep/allocate/apply konkuren; tombstone atomik

Harness fixture namespace A57D36, clock beku T0 2026-12-14 03:00
UTC, bukti generasi alokasi audit57 ditanam fixture (alokator nyata
menulisnya saat kode lahir):

- **Config vs apply+sweep: 4/4 PASS per billing.** EXPIRED umur 10
  hari merchant retensi 90, log matched; worker apply bersamaan
  worker ubah konfigurasi ke 7 + retire. Hasil 8/8 putaran: retire
  menang (EXPIRED, pemasukan 0, tombstone 1), apply ditolak
  karantina D36 (warganet) / tidak applied (deV2). Nol kredit
  ganda, nol PAID+tombstone. Catatan linearisasi: konfigurasi
  dibaca di dalam transaksi apply/retire tanpa kunci baris
  konfigurasi, jadi perubahan konkuren boleh berlaku untuk
  putaran ini atau berikutnya — invariant tepat-satu yang
  dibuktikan, bukan urutan konfigurasi tertentu.
- **Config vs allocate: NOT RUN kedua billing.** Alokator nyata
  menjalankan sweep global sebelum alokasi; pra-cek harness
  menemukan 1 baris EXPIRED nonfixture per billing yang akan
  ter-retire sweep itu (fixture pekerja paralel), jadi alokasi
  tidak dijalankan agar tidak mengontaminasi run lain. Alokasi
  temp-table sekuensial audit56 (reuse kode retired, tolak nominal
  bertombstone) tetap acuan; lomba allocate-vs-config perlu
  jendela staging tanpa fixture asing atau sweep ber-scope.
- **Tombstone atomik sebelum reuse: PASS kedua billing.** Retire
  dalam transaksi lalu rollback → 0 tombstone. Lomba retire ×2
  atas baris sama → tepat satu `retired=true`, tepat 1 tombstone
  D36 + 1 tombstone legacy + `code_retired_at=T0`. Sesudah commit,
  invoice reuse berkode sama nominal beda: notifikasi nominal
  pensiun karantina `logged` dan tidak melunasi reuse; notifikasi
  nominal baru settle tepat sekali (pemasukan 1).
- **Timestamp hilang fail-closed: PASS kedua billing.**
  `expired_at` NULL: tidak eligible, kode held, retire_one pada
  T0+365 hari menolak, `code_retired_at` tetap NULL, 0 kandidat
  matcher.

## 4. Penulis EXPIRED terdaftar (grep webroot akhir run)

Warganet (767 berkas PHP): penulis hidup yang menulis `expired_at`
UTC — `payment/status-handler.php` (UPDATE berpenjaga
UNPAID/PENDING) dan `payment/Tripay.php::updateStatusLatest`
(CASE EXPIRED → UTC_TIMESTAMP, diperbaiki pekerja callback selama
run ini). Helper kanonis `paylist_d36_mark_expired` ada tanpa
pemanggil hidup. Residual: `dQuery()` privat di `payment/Tripay.php`
masih membangun UPDATE EXPIRED tanpa `expired_at` tetapi tidak ada
pemanggilnya; `tripay/lib/Tripay.php` + `tripay/example/Tripay.php`
menulis EXPIRED tanpa `expired_at` dan tidak ter-include dari
webroot (require `Tripay.php` relatif folder payment) — mati,
tetapi wajib dihapus/dinonaktifkan sebelum port agar tidak hidup
lagi. `topup/insert.php` + `mitra/insert.php` meng-INSERT payment
dengan `status` dari POST tanpa `expired_at` (tanpa kode unik,
jadi tidak held; tetap penulis tak berpenjaga yang harus
divalidasi allowlist status).

deV2 (352 berkas PHP): `payment/Tripay.php` dan
`payment/status-handler.php` kini lewat
`bayarQR/callback_alloc.php::qris_cb_mark_nonpaid` →
`qris_d36_mark_expired` (expired_at UTC). Residual sama:
`tripay/lib/Tripay.php` EXPIRED tanpa `expired_at`, tidak
ter-include. Penulis dinamis lain yang ditemukan hanya transisi
PAID/UNPAID. Baris EXPIRED dari penulis mana pun yang lolos tanpa
`expired_at` tetap held fail-closed (teruji §3), jadi residual ini
menghabiskan kode, bukan membuka retarget.

## 5. Backfill: hanya bukti transisi otoritatif; 52/56 terklasifikasi

`expired_at` lama: **backfill yang sah = 0 di kedua billing.**
Warganet EXPIRED 40 (berkode tanpa `expired_at` 1 — fixture
audit56 tersisa; tanpa kode 35 `STG-MITRA` + lain), tabel
`log_status_pembayaran` 0 baris dan itu status pelanggan, bukan
transisi payment. deV2 EXPIRED 4 (berkode tanpa `expired_at` 1
fixture), `audit_log` 97 baris, 0 menyebut EXPIRED/transisi
proforma. `updated_at`/`waktu` lahir/`tanggal_terbit` bukan bukti
transisi dan tidak dipakai. Baris berkode tanpa `expired_at` tetap
held sampai operator mengajukan bukti transisi per baris.

Klaim per-event backfill audit56 direkonstruksi persis identitas
migrasi (`backfill-classifier.php`, read-only, exit 2 bila ada
tabrakan — tidak ada INSERT IGNORE di alat ini): warganet applied
59 = 56 lama + 3 fixture audit56 rerun, grup identitas 55,
**tabrakan 4**; klaim `event-backfill` 52, klaim `event` 3.
deV2 applied 73 = 70 lama + 3 fixture, grup 73, **tabrakan 0**;
backfill 70/70 bersih. Keempat tabrakan warganet satu kelas:
**identitas tak terbedakan, kredit ganda tercatat** —
fingerprint+notif_time sama, tanpa receipt_ref, dua target PAID
berbeda, dua baris ledger pemasukan, klaim event+spent hanya milik
pemenang pertama; pelanggan namespace fixture `999999005`:

| # | Log pemenang → kalah | Nominal | Target PAID | Ledger | Notif/applied |
|---|---|---|---|---|---|
| 1 | 2946 → 2947 | 705501 | 1340, 1341 (base 700000 kode 601) | 1611, 1612 qris | 2026-12-03 19:00:43; applied 19:00:43 / 19:00:52 |
| 2 | 2948 → 2949 | 715572 | 1342, 1343 (base 710000 kode 602) | 1613, 1614 qris | 2026-12-03 19:00:52; applied 19:00:52 / 19:00:54 |
| 3 | 3049 → 3050 | 513971 | 1414, 1415 (base 510000 kode 401) | 1656, 1657 qris | 2026-12-05 00:23:46; applied sama detik |
| 4 | 3052 → 3053 | 534113 | 1418, 1419 (base 530000 kode 403) | 1658, 1659 qris | 2026-12-05 00:23:46; applied sama detik |

Keputusan: jangan backfill klaim kedua (melegitimasi kredit
kedua) dan jangan hapus ledger diam-diam. Kredit kedua tanpa
klaim event/spent adalah temuan rekonsiliasi operator; hanya bukti
independen (referensi provider) yang bisa membedakan pembayaran
sah kedua dari duplikat event. Port produksi wajib menjalankan
klasifikasi ini sebagai preflight dan berhenti pada tabrakan,
bukan INSERT IGNORE. Identitas warganet memakai fingerprint
mentah amount+judul+teks, deV2 fingerprint ternormalisasi —
inkonsistensi dicatat untuk disamakan saat port.

## 6. Cleanup regresi: allowlist manifest, digest, provenance 109/49

Alat baru `cleanup-allowlist.php`: purge hanya entri manifest
namespace `A57D36…` dengan provenance `harness-manifest:<ns>`,
tabel allowlist, digest per baris (semua kolom, kanonis) cocok
persis saat purge, satu transaksi (gagal satu = rollback semua).
Log 918/919/920 dan klaim `event-backfill` tidak pernah di-purge
alat ini. Log+target hilang saja **bukan** provenance.

Teruji kedua billing (bagian dari 20 PASS harness): fixture
settle menanam klaim event; sumber (ledger+log+target, 3 entri
manifest) di-purge; **klaim durable selamat** dan event yang sama
atas target baru nominal sama tetap karantina (`via` spent-claim),
target baru tidak lunas, pemasukan 0. Penolakan teruji: digest
tamper → REFUSED exit 2; klaim event-backfill nonfixture →
REFUSED; log 918 → REFUSED. Cleanup akhir fixture sendiri:
warganet manifest 67 entri PURGE-OK sisa 0; deV2 80 entri
PURGE-OK sisa 0; outbox/alert tidak berubah.

**Provenance 109/49 audit56: FAIL, tidak terpulihkan.** Bukti yang
tersisa hanya baris log `purge-orphan-event-claims wg n=109
affected=109` / `dev2 n=49 affected=49` dan skrip purge berpredikat
log+target hilang; tidak ada digest per baris, namespace, atau
daftar amount/log_id yang disimpan sebelum penghapusan, jadi
klaim auditor benar: tidak terbukti per baris bahwa ke-158 klaim
itu fixture. Mitigasi ke depan adalah manifest di atas (digest
dicatat harness saat fixture dibuat, sebelum sumber dihapus).
Sisa fixture audit56 rerun yang masih ada (merchant config,
tombstone, log applied 7451–7455/4933–4937, klaim event 3 per
billing, orphan target warganet 2) **tidak di-purge** pekerja ini:
bukan namespace kami dan run paralel mungkin memakainya sebagai
baseline; CLEANUP-IDS-nya tercatat di log rerun audit56 bila
koordinator mau membersihkannya lewat manifest.

## Hash akhir berkas aplikasi (diubah pekerja paralel, bukan kami)

Warganet: match `349ae421…`, apply `c9f6a3f9…`, kode_unik_alloc
`e8b81adb…`, status-handler `7c92a489…`, Tripay `1723e7a0…`.
deV2: qris_match `98efa5fb…`, qris_apply `115790f9…`, Tripay
`dd6dae64…`, status-handler `c0d7c5a1…`, callback_alloc
`13f33418…`. `php -l` bersih semua alat/harness di container.

## Residual / keputusan owner

1. Merchant-key snapshot immutable + kanonikalisasi (FAIL §2)
   sebelum retensi per merchant diaktifkan di mana pun.
2. Exhaustion: ambang alert §1 untuk diaktifkan pengirimannya;
   kebijakan relief jangka panjang (modulo/identitas) keputusan
   owner; tanpa itu base populer warganet habis ±141 pensiun.
3. Empat tabrakan backfill §5: rekonsiliasi operator; preflight
   klasifikasi wajib di port, tanpa INSERT IGNORE.
4. Provenance 109/49 tidak terpulihkan; cleanup berikutnya wajib
   manifest digest (§6). Sisa fixture audit56 menunggu koordinator.
5. Penulis residual §4: hapus/nonaktifkan `tripay/lib`+`example`
   dan `dQuery` mati; validasi status POST insert topup/mitra.
6. Config-vs-allocate konkuren NOT RUN (sweep global + fixture
   asing); perlu jendela bersih atau sweep ber-scope.
7. Merge/pilot/capture/deploy produksi/replay/kirim live: tidak
   diotorisasi, tidak dilakukan. **PARTIAL / RELEASE HOLD**;
   B14/CAPTURE tetap false. Tidak ada publish/post GitHub.
