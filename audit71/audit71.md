# Audit71 — Immutable callback identity PASS klon exact-version + staging (82/0 + 85/0, DDL revisi WG `7b87781d…` v2New `b2eae0df…` 74 trigger), bootstrap/refresh/status deny + merchant PASS mekanisme klon (warganet 58/0, v2New 40/0), registrasi v2New propagasi router PASS staging (21/0 + E2E 10/0), D35 deV2 alert nonaktif PASS, definer least-privilege + usulan jendela siap direview; HOLD preflight, bukan RELEASE APPROVED

**Tanggal:** 16 Desember 2026. **Status: PARTIAL / RELEASE HOLD /
NO-GO — HOLD preflight, bukan RELEASE APPROVED.** Audit71
menjalankan enam butir sesudah review independen audit70
(`7752367061`) dan keputusan owner (`7752473437`): (1) immutable
callback identity kedua billing; (2) bootstrap/refresh/status
deny + merchant mapping kedua billing; (3) registrasi v2New
propagasi router terverifikasi; (4) D35 deV2 alert nonaktif;
(5) persiapan akun migrasi/definer least-privilege; (6) usulan
jendela maintenance per billing. **Produksi tidak dieksekusi /
tidak dimutasi** kedua billing; tanpa merge, pilot, capture,
replay live, kirim live, charge, backfill/reallocation/
settlement historis, atau pembuatan akun/grant produksi. Log
**918/919/920 lestari** `logged`, `amount=NULL`,
`applied_at=NULL` awal–akhir kedua staging, **containment ON**
(containment B produksi tetap berlaku), checkout Midtrans tetap
**OFF**, `min_writer_version=1` (min=1), B14 dan
CAPTURE_TO_ROOM_READY tetap **false**, Tripay tetap **DEFERRED**
di luar MVP, D19 owner, D35 tetap (kini ditegakkan juga di deV2,
§4). **Jadwal jendela belum dikonfirmasi owner**: usulan
warganet **02:00–03:00 WIB** (60 menit) dan v2New
**01:30–03:00 WIB** (90 menit) pada **malam berbeda**, v2New
sesudah warganet terverifikasi; tanggal/jam persis menunggu
konfirmasi tertulis owner (§5).

Berkas bundle: `audit71.md` (ini), `audit71-callback.md`
(butir 1), `audit71-bootstrap.md` (butir 2),
`audit71-registrasi-d35.md` (butir 3+4),
`audit71-definer-jendela.md` (butir 5+6). Paket SQL revisi
diterbitkan terpisah di `audit71-sql/` (§1) dan source
bootstrap/merchant di `audit71-bootstrap/` (§2). Artefak lokal
`audit71-work/` dan `audit71-callback-work/` tidak diterbitkan;
tidak ada secret/data pelanggan diterbitkan.

## 1) Butir 1 — Immutable callback identity: PASS staging + klon exact-version, DDL revisi hash baru

Rincian `audit71-callback.md`, manifest `audit71-sql/manifest.md`.

- Temuan audit70 §5 (7 update terlarang lolos di level DB,
  termasuk `authoritative_txn_id` yang tidak disebut trigger)
  **tertutup di staging + klon exact-version**: collation
  identity `utf8mb4_bin` eksplisit untuk `account`, `provider`,
  `provider_ref`, `provider_ref_hash`, `id_pelanggan`,
  `merchant_account`, `authoritative_txn_id` kedua billing
  (sebelumnya warganet `utf8mb4_uca1400_ai_ci`, v2New campuran
  `general_ci`/`utf8mb4_bin`); badan `trg_a58_cb_upd`
  byte-aware (`BINARY ... <=>` termasuk nullable) mencakup
  semua field immutable lama + `authoritative_txn_id`, binding
  awal dari NULL sah (`authoritative` juga dari `''` legacy),
  ubah/hapus sesudah terikat ditolak byte persis di state apa
  pun termasuk ke NULL/`''`/spasi akhir/case beda,
  `merchant_account` tetap strict termasuk NULL tidak boleh
  diisi; trigger baru `trg_a71_cb_identity_ins` (BEFORE INSERT)
  menolak whitespace/non-ASCII/alfabet di luar kontrak provider
  sejak INSERT, binding awal lewat UPDATE divalidasi alfabet
  yang sama. Jumlah trigger DDL **73 → 74**. Hash badan trigger
  staging identik kedua billing: `trg_a58_cb_upd`
  `16e4f75a…`, `trg_a71_cb_identity_ins` `7474770d…`.
- Semantik kunci unik `(account, authoritative_txn_id)` kini
  sama kedua billing dan selaras aplikasi (perbandingan persis
  `!==` sesudah `trim`, tanpa normalisasi case): varian case =
  kunci beda, txn byte sama akun sama = 1062, txn sama akun
  beda = kunci beda, NULL ganda tetap diizinkan (belum terikat).
- Bukti: harness identity **82 PASS / 0 FAIL** di klon MariaDB
  **10.11.14** dan **82 PASS / 0 FAIL** di klon MariaDB
  **10.5.28** (image resmi, suffix build distro berbeda dari
  produksi, dinyatakan apa adanya); harness yang sama
  **85 PASS / 0 FAIL** di staging warganet dan
  **85 PASS / 0 FAIL** di deV2 (82 + 918/919/920 awal/akhir +
  rollback fixture utuh); regresi terdampak suite mt
  **82 PASS / 0 FAIL** warganet dan **100 PASS / 0 FAIL** deV2.
  Satu FAIL awal (`''`→NULL lolos, 81/1 kedua versi) diperbaiki
  di trigger sebelum staging disentuh, rerun 82/0. Backup
  definisi lama sebelum mutasi staging di luar webroot mode
  600 kedua host.
- DDL revisi di `audit71-sql/` (basis warganet `dd3fa64d…`,
  basis v2New seed-gate `21638ab3…` utuh; diff hanya kepala
  berkas + blok tabel callback):

  | Berkas | Byte | Baris | SHA256 |
  |---|---:|---:|---|
  | `audit71-ddl-warganet.sql` | 61.828 | 1.176 | `7b87781dd166bc431a4494e79869a4f33f3398435992063c101ab10ce43f8476` |
  | `audit71-ddl-v2new.sql` | 65.710 | 1.091 | `b2eae0dfd3e1c73deb15a57bcc98a8628fd1a8310c84bd6af772217f4532cc88` |
  | `manifest.md` | — | — | `21e1b9fa07a7ded6711ba4fd78e6e85a339fcd646958efd6369680ae90aefc34` |

- Batas dinyatakan: rehearsal berkas DDL utuh atas skema
  produksi **NOT RUN** di butir ini; regresi kanonis penuh
  639/503 **NOT RUN** di butir ini (suite mt adalah suite
  terdampak langsung). `audit70-verify-v2new.sql` masih
  menghitung 73 trigger/badan lama — verifikasi v2New wajib
  diperbarui ke **74 trigger** + hash badan baru sebelum
  jendela. Review independen atas hash DDL revisi
  `7b87781d…`/`b2eae0df…` **menunggu**; berkas bukan izin
  eksekusi.

## 2) Butir 2 — Bootstrap/refresh/status deny + merchant mapping: PASS mekanisme klon, eksekusi produksi BLOCKED jendela

Rincian `audit71-bootstrap.md`; source terpublish di
`audit71-bootstrap/` (`deny_bootstrap.php` `55590adb…`,
`deny_cli.php` `4c71c3cb…`, `deny-refresh.cron` `28c441d8…`,
patch reader TTL warganet `992dc8af…` / v2new `aff5897b…`,
harness warganet `8fbf086e…`, harness v2new `73d80a42…`,
harness worker `0f17628a…`).

- Rancangan final: snapshot otoritatif ekspor read-only satu
  transaksi dari billing sumber (eligible matcher
  `UNPAID/PENDING/EXPIRED` berkode, saring kelas lawan mod
  059–199 / 200–999, epoch DB sumber di transaksi yang sama);
  validasi penuh sebelum tulis (label sumber persis produksi,
  epoch ≥1 umur −300..86.400 detik, total int unik kelas mod
  benar, count + digest kanonik cocok; snapshot kosong hanya
  sah bila ekspor membuktikan eligible nol); bootstrap atomik
  CAS di bawah GET_LOCK alokator yang sama pada koneksi yang
  sama (meta hilang warganet → gen1/ver1; meta seed persis
  v2New → CAS ke gen2/ver2; keadaan lain ditolak, tanpa jendela
  meta-segar-kosong fabrikasi); refresh 6 jam CAS generation +
  epoch monotonik + log append-only, epoch sama digest sama =
  no-op idempoten, snapshot basi/sumber tidak tersedia =
  fail-closed, dilarang bump `synced_at` saja; **TTL umur
  sumber, bukan impor** (`source_epoch`, bukan `synced_at`) di
  validasi/status/patch reader; CLI operator
  `status|bootstrap|refresh|export|merchant` exit 0 FRESH /
  1 WARN / 2 STALE-INVALID tanpa WA/email (D35 tetap mati);
  merchant mapping idempoten satu merchant + tepat satu alias
  terbuka per label nyata, tanpa fallback, tanpa menyentuh
  tabel legacy. Deny resiprokal hanya melindungi klaim legacy
  lintas-kelas yang sudah ada; tidak diklaim atomik global
  antar-billing.
- Merchant: warganet tepat 3 label bernama (`Ridwan`,
  `Ilham suherman`, `Izzudin`; UNPAID 40/1/6 = 47); kohort
  historis 35 NULL + 14 kosong UNPAID = `__default__` hanya
  lewat flag kohort historis eksplisit, label kosong masa depan
  tanpa kohort = `null` fail-closed, label historis tidak
  diubah (tanpa backfill). v2New: `BANGKA` satu merchant/satu
  alias; baris legacy `router` id 1+2 tidak dihapus/diubah;
  label kosong tanpa otorisasi eksplisit = `null`.
- Bukti klon terisolasi (trigger 73 + seed persis, allocator
  ter-patch; klon dihapus sesudah uji; staging asli hanya
  dibaca): warganet **PHP 7.4.33 target 58 PASS / 0 FAIL**;
  v2New **PHP 8.4.27 deV2 40 PASS / 0 FAIL** (run pertama 39/1
  karena assert harness salah, diperbaiki, klon dibuat ulang
  bersih, run final 40/0). Termasuk validasi negatif,
  bootstrap + penolakan bootstrap ulang, alokator melewati
  total deny, ensure idempoten + duplikat/alias lintas ditolak,
  historis vs masa depan, refresh CAS + noop tumpang tindih +
  penolakan tanpa tulis, TTL sumber STALE walau `synced_at`
  segar + rollover, concurrency 2 refresh + 4 alokator
  (generation naik tepat 1, kode unik), bootstrap kosong
  tervalidasi, router legacy 1+2 BANGKA utuh, 918/919/920 klon
  lestari. Snapshot harness berlabel `*-staging` (mekanisme,
  bukan klaim snapshot otoritatif produksi; snapshot produksi
  **NOT RUN** butir ini); cron refresh **belum terpasang** di
  mana pun (pemasangan = langkah jendela).
- Residual butir ini: **wiring flag kohort historis ke
  alokator/registrasi aplikasi belum ke freeze** — alokator
  lama masih memetakan NULL/kosong → `__default__` tanpa
  membedakan kohort historis vs masa depan, jadi klaim "masa
  depan tidak diam-diam default" baru berlaku di lapisan
  kebijakan, bukan jalur alokator lama; **patch reader TTL
  belum ke staging asli/freeze** (hanya salinan klon; deV2
  `source_epoch=24` fixture akan STALE fail-closed sampai
  refresh otoritatif pertama — patch diterapkan
  bersamaan/sesudah refresh itu). Urutan jendela per billing:
  DDL → ekspor resiprokal segar → validasi → bootstrap →
  merchant ensure → status FRESH + verifikasi digest/count dua
  kali baca → patch reader + kode kandidat → cron 6 jam +
  status terpasang.

## 3) Butir 3 — Registrasi v2New propagasi router terverifikasi: PASS staging deV2

Rincian `audit71-registrasi-d35.md` bagian A. Deploy 4 berkas
staging deV2 lewat wrapper resmi generation 12522, DEPLOY-OK,
fence bersih, backup `.bak` di luar webroot mode 600:
`regist/index.php` `57a2ccee…`→`4cc0ed6e…`,
`regist/proses_registrasi.php` `55464b41…`→`389970eb…`,
`functions/router_scope.php` `a2596cc2…`→`1d1fd7fe…`,
`bayarQR/qris_match.php` `60e246d2…`→`e85f52b0…`
(`alert_worker.php` tidak diubah); mode/owner live 644
www-data:www-data.

- Helper bersama `rs_verifiedRegistrationRouter()`: non-super-
  admin terkunci ke sesi router yang diizinkan (POST diabaikan,
  anti-tamper; akun tanpa router ditolak); super admin/publik
  wajib router persis ada di tabel `router`;
  kosong/unknown/case-beda ditolak; **`__default__` tidak
  pernah menjadi router registrasi**; label wajib resolve ke
  tepat satu merchant terdaftar — tidak dikenal/ambigu ditolak
  sebelum INSERT apa pun. Kedua caller kini menulis
  `pelanggan.router` **dan** `proforma.router` yang sama
  (celah lama: `index.php` tidak menulis `proforma.router`;
  `proses_registrasi.php` tanpa sesi/router sama sekali, kini
  `session_start()` + helper, tolak = HTTP 422 tanpa INSERT).
  Baris lama tidak di-backfill: proforma `router IS NULL`
  tetap **332** sebelum dan sesudah; tanpa assign BANGKA
  diam-diam. Router staging `zdin` belum punya merchant
  terdaftar sehingga registrasi `zdin` ditolak fail-closed
  sampai merchant-nya dibuat eksplisit — perilaku yang diminta,
  bukan fallback ke BANGKA.
- Bukti: harness helper+guard **21 PASS / 0 FAIL** (termasuk
  ambigu alias dua merchant ditolak + rollback, sesi terkunci
  mengabaikan POST); E2E HTTP **10 PASS / 0 FAIL** (unknown/
  tanpa router/`__default__`/zdin → 422 tanpa INSERT; BANGKA →
  200, `pelanggan.router=BANGKA`, `proforma.router=BANGKA`,
  snapshot merchant alokasi bukan `__default__`, kode unik 151
  total mod 200, alokasi ulang mempertahankan kode; fixture
  dibersihkan). UI tidak diubah: render GET 200, dropdown
  utuh, script inline lolos `node --check`; simulasi browser
  klik-through **NOT RUN** (POST sukses `index.php` terhalang
  captcha + akan memicu WA — sengaja tidak dijalankan).
- Konsekuensi port: **merchant BANGKA produksi wajib dibuat di
  jendela** (DDL → create merchant → port), kalau tidak
  registrasi produksi menolak semua tenant. Regresi kanonis
  deV2 penuh **NOT RUN** atas freeze baru `e85f52b0…`; suite
  penuh wajib sebelum port.

## 4) Butir 4 — D35 deV2 alert nonaktif tiga lapis: PASS staging

Rincian `audit71-registrasi-d35.md` bagian B.

- Cron alert diparkir persis satu baris (backup crontab root
  di luar webroot, diff tepat 1 baris, enam cron lain utuh);
  config `qris_alert_config enabled=0` (affected=1, sha256
  nomor tujuan tidak berubah, nomor tidak dicetak); guard
  `qris_alert_flush()` memeriksa `enabled` di awal sebelum
  fence/reaper/klaim/kirim — nonaktif/config tidak terbaca =
  return `disabled:1` tanpa mutasi antrean dari pemanggil mana
  pun.
- Bukti nol dispatch: flush langsung `disabled:1` nol mutasi;
  enqueue sintetis NO-OP; worker manual lewat wrapper resmi
  `alert nonaktif, lewati` exit 0; batas cron terjadwal
  dilewati tanpa tick baru. Antrean historis **42 baris**
  (sent 6, failed 12, cancelled 24, pending/sending 0) digest
  identik awal–akhir, tanpa hapus/replay. 918/919/920 lestari.
- Produksi: tidak ada cron alert dipasang dan seed
  `enabled=1` tidak disentuh pekerjaan ini; kewajiban seed
  produksi `enabled=0` + tanpa cron alert tetap gerbang
  preflight port, belum dieksekusi di produksi.

## 5) Butir 5+6 — Definer least-privilege + usulan jendela: persiapan siap direview, rehearsal NOT RUN, jadwal belum dikonfirmasi owner

Rincian `audit71-definer-jendela.md`. Tidak ada eksekusi
produksi, akun/grant produksi, kredensial ditampilkan, atau
probe produksi baru pada butir ini.

- Desain akun: satu akun migrasi stabil per billing
  (`paylist_migrator_wg` / `paylist_migrator_v2`, host bukan
  `%`, dikunci jalur koneksi eksekusi) menjadi definer trigger
  karena SQL tanpa `DEFINER=` eksplisit; desain `DEFINER=`
  akun lain ditolak (menuntut SUPER/SET USER, lebih besar).
  Fase DDL di dalam jendela: satu grant per billing hanya pada
  satu DB target — `SELECT, INSERT, CREATE, ALTER, INDEX,
  TRIGGER, CREATE TEMPORARY TABLES` — diturunkan per privilege
  dari isi berkas SQL, tanpa root/`ALL`/grant global; yang
  sengaja tidak diberikan: `DROP`, `UPDATE`, `DELETE`,
  `REFERENCES`, routine/view/event, `LOCK TABLES`,
  `GRANT OPTION`, `CREATE USER`, `SUPER`, dan hak DB lain.
  Sesudah verifikasi pasca-DDL, grant DDL dicabut di jendela
  yang sama dan akun tertinggal hanya `USAGE` + `SELECT (id,
  min_writer_version)` pada `paylist_writer_fence` (satu-
  satunya akses tabel badan trigger); fallback mempertahankan
  `TRIGGER` saja hanya bila rehearsal membuktikan perlu, atas
  persetujuan owner. Akun definer tidak dihapus selama trigger
  hidup. Binlog: kedua produksi tercatat `log_bin=0`; preflight
  hari-H membaca `@@log_bin`/`@@log_bin_trust_function_creators`/
  `@@binlog_format` read-only, nilai berbeda = STOP; default
  **tanpa SUPER**. Runtime aplikasi tidak diubah; user aplikasi
  bukan root + cakupan DML tabel kandidat = gerbang preflight
  read-only.
- Batas dinyatakan persis: daftar privilege diturunkan dari
  SQL lama (`dd3fa64d…`/`21638ab3…`, 73 trigger) sehingga
  **wajib diturunkan ulang terhadap SQL final audit71**
  (`7b87781d…`/`b2eae0df…`, 74 trigger) sebelum diajukan final;
  **rehearsal DDL utuh + definer/binlog least-privilege NOT
  RUN** (rencana matriks persis tertulis: positif fase DDL,
  binlog dua keadaan, negatif privilege, idempotensi terbatas
  + pemulihan checkpoint, pencabutan + runtime definer,
  kegagalan parsial, durasi resmi; bukti audit68 tidak
  menggantikannya karena berjalan root/`ALL`); manifest
  integrasi final kerangka + gerbang siap, isi final belum
  lengkap; **regresi kanonis penuh atas freeze final NOT RUN**
  (639/0 warganet freeze `40db6c8b…` dan 503/0 deV2 freeze
  audit69 hanya atas freeze lama).
- Usulan jendela (bentuk dikunci keputusan owner butir 6: satu
  jendela per billing, checkpoint DB lalu port kode jendela
  sama, warganet dulu terverifikasi sebelum v2New):
  **warganet 60 menit usulan 02:00–03:00 WIB**;
  **v2New 90 menit usulan 01:30–03:00 WIB pada malam berbeda**
  sesudah warganet terverifikasi (jarak dari `cronetter`
  00:01; cronetter penuh tidak dijalankan siang hari, DB
  bersama production). **Tanggal/jam persis belum dikonfirmasi
  owner** — usulan ini bukan jadwal yang disetujui dan tidak
  membuka jendela apa pun. Preflight sebelum menit 0 tertulis
  (konfirmasi owner, manifest lengkap + review hash final +
  rehearsal + regresi PASS, beban host, disk, backup hari-H +
  restore drill, perbandingan definisi skema, akun definer,
  inventaris cron/writer; gagal satu = batal), susunan menit,
  quiescence, dan penanganan kegagalan tengah jendela
  (checkpoint sukses tetapi gerbang kode gagal = berhenti di
  skema kompatibel containment ON kode legacy, tanpa
  restore/drop membabi buta) ada di berkas butir 5+6.
- Yang diminta dari owner: (1) setujui/ubah desain akun §2
  berkas butir 5+6; (2) konfirmasi pola jendela + tanggal
  persis bila gerbang PASS, atau nyatakan tanggal dipilih
  sesudah gerbang PASS; (3) otorisasi rehearsal klon
  terisolasi atas SQL final. Pembuatan akun/grant produksi
  tetap menunggu daftar privilege final ter-review + preflight
  hari-H PASS.

## 6) Matriks closure Audit71

| Butir | Status | Bukti / sisa |
|---|---|---|
| Immutable `authoritative_txn_id` + identity byte-aware, tolak whitespace/invalid sejak INSERT, kunci unik selaras kontrak tanpa normalisasi case | **PASS** staging + klon exact-version | klon 10.11.14 82/0, klon 10.5.28 82/0, staging 85/0 + 85/0, mt 82/0 + 100/0 |
| DDL revisi kedua billing 74 trigger + hash | **PASS** berkas; review independen **BELUM** | WG `7b87781d…`, v2New `b2eae0df…`, manifest `21e1b9fa…` |
| Bootstrap deny meta-hilang/meta-seed atomik CAS + snapshot otoritatif tervalidasi + refresh 6 jam + TTL umur sumber + CLI status | **PASS** mekanisme klon; snapshot/cron produksi **NOT RUN/belum terpasang** | warganet 58/0 PHP 7.4, v2New 40/0 |
| Merchant warganet 3 label + kohort historis `__default__`; BANGKA satu merchant/satu alias legacy utuh | **PASS** klon; eksekusi produksi **BLOCKED** jendela | §2; merchant BANGKA produksi di jendela |
| Concurrency alokator + refresh tumpang tindih | **PASS** klon kedua billing | generation tepat +1, kode unik |
| Wiring flag kohort historis ke alokator aplikasi | **FAIL/BLOCKED** — belum ke freeze | alokator lama NULL/kosong→`__default__` tanpa flag kohort |
| Patch reader TTL di staging asli/freeze | **BELUM** — hanya salinan klon | terapkan bersamaan/sesudah refresh otoritatif pertama |
| Registrasi v2New propagasi router kedua caller, tolak unknown/ambigu/kosong/case-beda/`__default__`, tanpa backfill | **PASS** staging deV2 | harness 21/0, E2E 10/0, proforma NULL tetap 332; klik-through browser NOT RUN |
| D35 deV2 `enabled=0` + cron terparkir + guard flush, 42 baris lestari, nol dispatch | **PASS** staging; seed produksi **BLOCKED** gerbang port | digest antrean identik awal–akhir |
| Daftar privilege definer DDL vs runtime tanpa root/`ALL`/SUPER default | **Siap direview**, belum final | wajib diturunkan ulang dari SQL final 74 trigger |
| Rehearsal DDL utuh + definer/binlog least-privilege klon exact-version | **NOT RUN** | rencana matriks persis siap; audit68 bukan buktinya |
| Verifikasi v2New 74 trigger + hash badan baru | **BELUM** | `audit70-verify-v2new.sql` masih 73/badan lama |
| Regresi kanonis penuh atas freeze final | **NOT RUN** | 639/503 hanya freeze lama; mt terdampak PASS butir 1 |
| Usulan jendela WG 02:00–03:00 / v2New 01:30–03:00 malam berbeda | **Siap dikonfirmasi owner** | jadwal **belum dikonfirmasi**; tanggal pilihan owner |
| Eksekusi produksi / akun / grant / port / merge / pilot / capture | **Tidak dilakukan / BLOCKED** | HOLD preflight, bukan RELEASE APPROVED |

## 7) Residual dan gerbang sebelum jendela

1. Review independen atas SQL revisi hash WG `7b87781d…` dan
   v2New `b2eae0df…` (74 trigger) + source bootstrap/merchant
   + desain definer/jendela — menunggu.
2. Rehearsal DDL utuh + definer/binlog least-privilege di klon
   terisolasi exact-version atas hash final — **NOT RUN**.
3. Regresi kanonis penuh kedua billing atas freeze final
   (termasuk freeze deV2 baru `e85f52b0…`) — **NOT RUN**.
4. Verifikasi v2New diperbarui ke 74 trigger + hash badan
   `16e4f75a…`/`7474770d…` sebelum jendela v2New.
5. Wiring flag kohort historis ke alokator + patch reader TTL
   masuk freeze dan teruji; urutan patch reader sesudah
   refresh otoritatif pertama.
6. Merchant BANGKA (dan 3 label warganet) dibuat di produksi
   di dalam jendela sesudah DDL, sebelum port; snapshot
   otoritatif segar + bootstrap + cron refresh 6 jam di
   jendela yang sama per billing.
7. Daftar privilege final diturunkan ulang dari SQL final,
   manifest integrasi final dikunci, preflight hari-H PASS,
   dan **jadwal jendela dikonfirmasi tertulis owner**
   (usulan WG 02:00–03:00, v2New 01:30–03:00 malam berbeda).

Produksi tidak dieksekusi, 918/919/920 lestari, containment
ON, checkout OFF, min=1, B14/CAPTURE false, Tripay deferred,
D19 owner, D35 tetap. Mohon re-audit independen atas matriks
closure ini — immutable callback + DDL revisi, bootstrap/
merchant + residual wiring/patch reader, registrasi + D35,
definer + jendela — tanpa menghidupkan backlog pasca-MVP
sebagai prasyarat. **HOLD preflight tetap — bukan RELEASE
APPROVED.**
