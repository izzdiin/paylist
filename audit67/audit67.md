# Audit67 — B4 PASS: parser `notif_time` berfraksi detik ketat terpasang kedua staging dan rerun emulator API 28 bersih membuktikan payment PAID tepat sekali; rencana migrasi DB persis (31/27 tabel, 73 trigger) siap untuk keputusan owner; port TIDAK dieksekusi karena izin migrasi DB produksi terpisah belum ada; HOLD sempit preflight port, bukan RELEASE APPROVED

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD /
NO-GO — HOLD sempit preflight port, bukan RELEASE APPROVED.**
Audit67 menjalankan tiga pekerjaan sesudah audit66 (B4 FAIL
material karena parser temporal menolak `notif_time` APK
berfraksi detik; preflight port FAIL/BLOCKED kedua billing):
(A) **perbaikan parser fraksi detik di server** (opsi 1 audit66
§5, keputusan owner) terpasang dan teruji di **kedua staging**;
(B) **rerun persis rangkaian B4 audit66** di emulator Android
bersih API 28 dengan APK kandidat yang sama — hasilnya **B4
PASS**, payment **PAID tepat sekali** pada kedua fixture;
(C) **rencana migrasi DB + port per billing read-only persis**
(daftar tabel/kolom/indeks/trigger, seed, collation, containment,
drift, backup/rollback, estimasi) untuk keputusan owner —
**tanpa eksekusi apa pun**. **Port kandidat TIDAK dieksekusi**:
syarat kaki APK B4 PASS kini terpenuhi, tetapi migrasi DB
produksi adalah **izin terpisah per billing yang belum ada**,
dan preflight port (DDL konsolidasi + rehearsal klon, keputusan
containment env/hardcode, diff drift + freeze artefak final,
infrastruktur host produksi) tetap belum PASS. Tanpa merge,
port, pilot, capture, replay live, kirim live, atau charge;
produksi tidak disentuh, **containment B produksi kedua billing
tetap berlaku apa adanya**, residual first-delivery P0 kini
tertutup di jalur APK asli sebatas bukti emulator di bawah,
tetapi tetap terbuka di produksi sampai port benar-benar jalan.
Checkout Midtrans tetap **OFF**, B14 dan CAPTURE_TO_ROOM_READY
tetap **false**, Tripay tetap **DEFERRED** di luar MVP, D19
owner. Log **918/919/920 lestari** identik awal–akhir kedua
billing dan terverifikasi di keempat lingkungan pada probe
migrasi (`logged`, `amount=NULL`, `applied_at=NULL`, hash
agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`).

Berkas bundle: `audit67.md` (ini), `audit67-parser.md` (pekerja
A, parser fraksi detik kedua staging), `audit67-b4.md` (pekerja
B, rerun B4 emulator + regresi kanonis), `audit67-migrasi.md`
(pekerja C, rencana migrasi/port read-only). Artefak lokal
teredaksi `audit67-work/` dan `audit67-b4-work/` tidak
diterbitkan; secret uji tidak pernah ditampilkan dan berkasnya
dihapus terverifikasi.

## 1) Matriks closure B1–B6

| Butir | Status audit67 | Bukti / alasan |
|---|---|---|
| B1 env Midtrans eksplisit, checkout fail-closed; fee VA 4.440; Status API production read-only | **PASS** staging (audit62, tidak berubah) | Env production + checkout **OFF** (`PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` terverifikasi awal–akhir kedua staging audit67), fee VA selaras, Status API warganet read-only PASS; kanal Midtrans v2New NONAKTIF di luar scope MVP |
| B2 timestamp bukan bukti beda; linkage+waktu; monoton; EXPIRED sesudah deadline | **PASS** staging, termasuk format APK asli | A61D temporal B2 + callback B3 **24 PASS / 0 FAIL** kedua billing sesudah parser baru (§2); defect format fraksi detik audit66 tertutup di harness parser 60/0 dan dibuktikan ujung-ke-ujung di B4 (§3); fallback `received_at` tidak dihidupkan lagi |
| B3 retry worker terjadwal + lease atomik + env kanonis | **PASS** staging (audit62, diulang audit67) | A61D 24/0 + A60 env/EXPIRED/containment B/konkuren **34/0** warganet, **36/0** deV2 (§2) |
| B4 E2E terautentikasi + dedupe + regresi final | **PASS** sebatas rangkaian emulator + regresi kandidat beku | §3: emulator API 28 bersih, APK `bec746a5…` persis, listener→enqueue offline→restart→HTTP terautentikasi→payment **PAID tepat sekali kedua fixture**, duplikat/response-loss tanpa kredit kedua, auth negatif 5/0 + revoke 401. Regresi kanonis warganet **639 PASS / 0 FAIL**; deV2 **502 PASS / 1 FAIL** (containment `nested deadline rc124`, §3) — klaim "regresi final kedua billing hijau penuh" **belum** boleh dibuat |
| B5 instal D34 ZTE label/ekspor; D17; provenance | **PASS sebatas audit61**; D17 **NOT RUN**; provenance **FAIL → backlog** | Tidak berubah audit67; ZTE/Aquos hanya terlihat di daftar ADB, tidak ada perintah ke kedua serial itu, antrean/route keduanya tidak disentuh |
| B6 containment B / port kandidat produksi + first-delivery | **PASS containment B kedua billing** (audit62, tetap berlaku); **rencana migrasi/port persis selesai read-only** (§4); **port kandidat TIDAK dieksekusi** — izin migrasi DB produksi terpisah belum ada dan preflight port belum PASS; residual first-delivery tertutup di jalur APK staging, **tetap terbuka di produksi** sampai port jalan | §4–§5 |

Penahan material sekarang menyempit menjadi **preflight port**
saja: bukan lagi perangkat, bukan lagi defect integrasi
`notif_time`. Yang menahan adalah keputusan + izin owner atas
rencana §4 dan bukti rehearsal sesudahnya.

## 2) A — Parser fraksi detik ketat kedua staging: terpasang + teruji

Rincian di `audit67-parser.md` (15 Des 2026, 20:11–20:38 WIB;
staging saja: warganet laptopgrt2 `warganet-staging` :3110,
deV2 stbjkt `deV2` :4600; produksi tidak disentuh).

- **Perubahan hanya fungsi parser**, patch byte-persis di luar
  blok fungsi itu (assert hash asal + blok lama tepat 1
  kemunculan, backup `.bak` di luar webroot kedua staging,
  `install -m 644`, `php -l` + smoke root 302 / notify GET 405,
  verifikasi akhir hash/mode/state/checkout OFF cocok):
  warganet `payment/kode_unik_alloc.php`
  (`paylist_a58_parse_notif_ts`) `de17092b…` →
  `7516c0108ba1d282fe351e1ea0a5d89bb03d5cf8619840dd2dc9a31c46590488`;
  deV2 `bayarQR/qris_match.php` (`qris_a58_parse_notif_ts`)
  `3ae764de…` →
  `3b866ed34b04f68c4c7a06d2c3d147adfc88c0198a8bfe198e850565515263d4`.
  Hash sebelum persis manifest freeze audit66.
- **Semantik ketat, bukan pelonggaran:** fraksi **1–9 digit**
  diterima hanya pada bentuk yang sudah diterima sebelumnya
  (ISO `Y-m-d[T ]H:i:s[.fraksi]` dengan `Z` atau offset
  eksplisit, atau naif `Y-m-d H:i:s[.fraksi]` = Asia/Jakarta);
  bentuk lain tetap ditolak (`T` naif, `z` kecil, koma desimal,
  fraksi kosong/10 digit, tanpa detik, date-only, junk,
  non-string). Validasi range tetap ketat (`checkdate`, jam
  ≤23, menit/detik ≤59 termasuk detik leap 60 ditolak, offset
  maksimum **14:00** — pengetatan kecil dari parser lama).
  Nilai kembali tetap epoch **detik utuh hasil floor**, karena
  lahir kandidat, `allocated_at`, dan `received_at` semuanya
  berpresisi detik: alokasi pada detik yang sama dengan event
  `.001` maupun `.999` tetap **uncertain/karantina**
  (fail-closed yang disengaja, tidak dilonggarkan); alokasi
  detik sebelum event eligible; cek masa depan tetap
  `floor(event) <= received_at`. **Fallback `received_at`
  tidak dihidupkan lagi** — `notif_time` kosong/invalid/masa
  depan tetap karantina temporal.
- **Freeze hash set inti baru** (metode audit66, hanya hash
  parser diganti; hash lama terproduksi persis sebagai
  validasi metode): warganet 21 berkas `8e7338fb…` →
  **`fdbb22c6f11e8a082770259f4d933b3961761ad8556caff8da4eae9aa8237679`**;
  deV2 22 berkas `21769789…` →
  **`682044aba5ce9a59bee335ca45628b7eb2e3e8e56fb5083464eaef8802d98e2b`**.
  Artefak final tetap belum bisa dinyatakan sampai berkas
  drift diputuskan (§4).
- **Bukti harness persis, kedua billing:** harness parser +
  boundary baru **60 PASS / 0 FAIL** kedua billing (14 parser
  valid, 24 invalid, 6 `event_ts`, 12 boundary/karantina,
  918/919/920 awal–akhir); A61D temporal B2 + callback B3
  **24/0** kedua billing; A60 env/EXPIRED/containment
  B/konkuren **34/0** warganet, **36/0** deV2; suite regresi
  matcher kanonis audit62 (assertion tidak diubah, hanya pin
  hash parser deV2): warganet **639 PASS / 0 FAIL**, deV2
  **502 PASS / 1 FAIL** — satu-satunya FAIL containment
  `nested deadline rc124` (stub fence audit44, bukan jalur
  parser/matcher; rerun containment deV2 saja 42/2 dengan
  FAIL timing berbeda dan `nested deadline rc124` justru
  PASS — pola flake fence/cron host stbjkt bersama). Angka
  jujur deV2 **502/1, bukan 503/0**; flake dicatat residual
  operasional, tidak ditutup diam-diam.
- Residu jujur: 8 baris append-only
  `paylist_allocation_generations` target sintetis dari run
  harness pertama warganet yang fatal di cleanup (run itu
  tidak dihitung; rerun resmi transaksional 60/0 tanpa residu
  baru), residu append-only terhitung A60 sesuai desain
  harness, berkas kerja + direktori backup staging di luar
  webroot. Tidak ada penghapusan yang dilakukan.

## 3) B — Rerun B4 emulator API 28 bersih: **B4 PASS**

Rincian di `audit67-b4.md` (15 Des 2026, 20:39–21:10 WIB;
rangkaian persis audit66 diulang dengan identitas fixture baru
A67; staging saja, tanpa replay live/kirim live/charge).

- **Freeze ulang persis awal dan akhir:** hash artefak inti
  warganet `fdbb22c6…` dan deV2 `682044ab…` (§2) sama persis
  sebelum rangkaian dan sesudah regresi; parser live persis
  hash §2; notify basis warganet `5fa5302d…` dipulihkan persis
  sesudah fixture; smoke kedua staging root 302 / notify GET
  405; checkout OFF awal–akhir.
- **Emulator bersih + APK persis:** AVD baru `audit67-api28`
  (Android 9/API 28, x86_64, `-wipe-data`, tanpa snapshot),
  systemd scope `IPAddressDeny=any` + allow loopback saja
  (ping publik 100% loss; guest hanya ke proxy TLS lokal
  terkunci ke staging warganet :3110). APK kandidat tanpa
  build ulang `com.netter.paylist` v2.3 versionCode 4, SHA256
  `bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`
  di host dan ter-hash ulang persis di guest, signer Android
  Debug `08631f0a…`. Antrean awal kosong, `seeded=true`
  mencegah seed route produksi, satu-satunya route fixture
  HTTPS lokal; MainActivity tidak pernah diluncurkan;
  listener terbukti live. Beban host berat selama boot/install
  dicatat apa adanya; staging tetap Up, host pulih sesudah
  emulator mati.
- **Auth negatif 5 PASS / 0 FAIL:** tanpa secret 401, secret
  salah 401, nominal lain 403, device lain 403, dedupe lain
  403 — nol baris log fixture. Kejadian operasional jujur
  (percobaan setup pertama terputus, state diverifikasi dulu
  baru diulang sebagai berkas di host, tanpa fixture ganda)
  tercatat di `audit67-b4.md` §3.
- **Rangkaian E2E — matching/ledger kini PAID tepat sekali:**
  (1) offline enqueue durable PASS (airplane on, antrean 1
  item, staging belum menerima apa pun); (2) restart proses
  PASS (`am force-stop`, antrean utuh, listener rebind tanpa
  menggandakan; flush dipaksa jobscheduler karena constraint
  VALIDATED tak terpenuhi di jaringan terisolasi — intervensi
  operator dicatat, persis audit66); (3) HTTP terautentikasi
  + matching/ledger tepat sekali **PASS**: log 9238 sekali
  `status=matched`, payment 8695 **PAID**, pemasukan **tepat
  1**, masa 30, poin 10, antrean guest kosong, effect/alert
  outbox tidak berubah (tidak ada kirim live) — inilah beda
  dari audit66: `notif_time` berfraksi detik APK kini diterima
  parser dan pembayaran auto-settle, tidak lagi karantina
  temporal; (4) duplikat/retry idempoten PASS tanpa kredit
  kedua (repost ditahan, replay dedupe persis 200
  `duplicate:true`, log total tidak berubah); (5)
  **response-loss PASS, kredit tepat sekali** (fixture2
  payment 8696 PAID pemasukan tepat 1, respons dibuang proxy,
  retry dedupe sama dijawab duplikat, tepat 1 baris log,
  tanpa kredit kedua); (6) revoke + cleanup PASS (route
  dicabut → POST secret sama 401, fixture/payment/pelanggan/
  log A67 dihapus, log total kembali 3.110, 918/919/920 utuh,
  notify pulih persis basis, secret + snapshot prefs + AVD +
  kunci TLS uji dihapus terverifikasi; residu jujur 3 baris
  generasi alokasi append-only fixture + berkas kerja).
- **Regresi kanonis kandidat beku sesudah B4, hitungan
  persis:** warganet **639 PASS / 0 FAIL** (d20 179, cross 97,
  x4c 132, mt 82, manual-a41 62, manual-a42 43, containment
  44); deV2 **502 PASS / 1 FAIL** (d20 170, x4c 108, mt 100,
  manual-a41 70, manual-a42 11, containment 43/1) —
  satu-satunya FAIL containment `nested deadline rc124`,
  **FAIL yang sama persis dengan run audit67-parser**, di stub
  fence audit44, bukan jalur parser/matcher; seluruh suite
  matcher deV2 0 FAIL. Angka jujur deV2 tetap **502/1, bukan
  503/0**. `wg-ddl-migv3` NOT RUN (di luar daftar kanonis,
  DDL tidak berubah), purge-orphan NOT RUN. Flush langsung
  `FENCE-REFUSED` kedua billing, `PER-ROW-IDENTIK`,
  918/919/920 identik awal–akhir, antrean awal=akhir.

Kesimpulan pekerja B: **B4 PASS** sebatas rangkaian emulator +
regresi kandidat beku. Defect format `notif_time` berfraksi
detik tertutup di jalur APK asli, bukan hanya harness parser.
Residual: regresi deV2 502/1 belum hijau penuh (akar timing
fence/cron stbjkt belum didiagnosis; B4 menarget staging
warganet 639/0, tetapi klaim regresi final kedua billing
hijau belum boleh dibuat sampai FAIL itu hijau atau diterima
tertulis), preflight port tetap FAIL/BLOCKED (§4), alokasi
detik-sama dengan event berfraksi tetap karantina operator
(fail-closed disengaja).

## 4) C — Rencana migrasi DB + port persis (read-only, TANPA eksekusi)

Rincian di `audit67-migrasi.md` (probe read-only ±20:10–20:40
WIB: metadata `information_schema` staging+produksi kedua
billing, hitungan baris, trigger, seed non-rahasia tersamar,
diff statistik drift, nama env saja; produksi dan staging
**tidak dimutasi**, tanpa fixture/replay/kirim live/charge,
tanpa secret/data pelanggan dicetak, 918/919/920 lestari di
keempat lingkungan). Temuan baru yang mengubah rencana
audit66, dan isi rencana yang siap diputuskan owner:

- **Tabel kurang persis: 31 Warganet, 27 v2New** (audit66:
  "~30 / ~23"; termasuk `paylist_legacy_ambiguity` yang belum
  terdaftar audit66; v2New tidak punya 4 tabel khusus
  Warganet). Daftar persis per tabel (kolom, baris staging,
  indeks termasuk unik, kelas A wajib MVP / B wajib sebagai
  teruji dengan seed keputusan owner, seed produksi per tabel)
  di `audit67-migrasi.md` §3. Seed produksi dirancang per
  tabel, **bukan salin staging**: seed staging mengandung data
  fixture berbahaya (`qris_alert_config` deV2 `enabled=1`,
  deny-list fixture audit59, merchant registry/alias turunan
  staging 52/57 dan 48/50 baris, retention merchant fixture,
  evidence fixture, outbox alert historis 38/42) — semua
  dilarang disalin; alert config lahir `enabled=0` nomor dari
  owner, retention hanya `__default__` 30 hari v1, deny/
  tombstone kosong tanpa backfill (D36 terpisah).
- **Kolom + indeks kurang di tabel lama persis** (§2 migrasi):
  Warganet `payment` +9 kolom nullable (snapshot merchant/
  retention, `expired_at`, `code_retired_at`) + indeks
  `idx_a40_payment_idtrx`; `paylist_log` +5 kolom
  (`spent_of_log_id`, `rematch_count` default 0,
  `last_rematch_at`, `rematched_by`, `receipt_ref`) + 2
  indeks; `pemasukan` +2 indeks. v2New cerminnya di
  `proforma`/`qris_notif_log`/`pemasukan` dengan perbedaan
  tipe yang **tidak boleh diseragamkan diam-diam**
  (`spent_of_log_id` unsigned, `last_rematch_at` datetime,
  kolom pertama indeks manual `metode`). Semua kolom tambahan
  nullable/default dan tidak dibaca kode lama; tabel terbesar
  yang di-ALTER <2,5 MiB. Backfill `expired_at`/snapshot lama
  tidak termasuk rencana (terbuka, D36; kolom lahir NULL,
  perilaku kandidat atas NULL wajib terbukti rehearsal).
  `paylist_config`/`midtrans` paritas, isi produksi
  dipertahankan jangan ditimpa staging.
- **Trigger: 73 per staging, 0 di kedua produksi** — temuan
  baru audit67, audit66 tidak menyebut trigger. Kelompok:
  fence penulis `trg_a58_f_*`/`a59`/`a60` (inert selama
  `paylist_writer_fence` `min_writer_version=1`, tetap satu
  SELECT per tulis tabel legacy), append-only generasi
  alokasi dan binding callback/registry/snapshot-deadline
  immutable (**aktif seketika**, null-safe untuk data lama),
  fence transisi tagihan dan hapus klaim (inert selama
  min=1). Keputusan melekat: trigger ikut migrasi bersama
  tabelnya (tanpa trigger invarian teruji tidak ada di
  produksi); `min_writer_version` tetap **1** sesudah migrasi
  dan port (menaikkannya ke 2 keputusan terpisah yang sudah
  ditunda owner); skrip `DROP TRIGGER` darurat kelompok fence
  tabel legacy disiapkan sebelum eksekusi, pemakaian butuh
  izin owner saat kejadian. Rehearsal klon wajib menjalankan
  alur legacy kode lama di atas skema+trigger baru dan
  membuktikan tidak ada penolakan; definer/binlog trigger
  ditentukan di rehearsal, bukan hari eksekusi.
- **Collation v2New tidak bisa disalin apa adanya — keputusan
  owner:** 29/31 tabel kandidat Warganet dan 18/27 tabel
  kandidat v2New ber-collation `utf8mb4_uca1400_ai_ci`;
  produksi Warganet MariaDB 10.11.14 mendukungnya, produksi
  v2New MariaDB **10.5.28 tidak mendukungnya sama sekali**
  (0 collation uca1400) — DDL `SHOW CREATE TABLE` deV2 akan
  **gagal** di v2New untuk 18 tabel itu. Rencana memetakan
  collation v2New ke `utf8mb4_general_ci` (collation tabel
  produksi v2New sekarang) dan membuktikan di rehearsal
  MariaDB 10.5 persis bahwa pemetaan tidak mengubah semantik
  unik/perbandingan kunci kandidat (nilai ASCII/hex; nama
  merchant beraksen bisa berbeda — diterima tertulis atau
  registry/alias ditunda). Alternatifnya upgrade MariaDB
  v2New, pekerjaan jauh lebih besar di luar MVP. Versi DB
  staging ≠ produksi di kedua billing (11.8.9 vs 10.11.14;
  11.4.14 vs 10.5.28) — rehearsal wajib versi persis
  produksi. PHP Warganet produksi 7.4.33 vs staging 8.4.28 —
  artefak final wajib `php -l` di container produksi tujuan
  sebelum landing.
- **Containment env vs hardcode — opsi + rekomendasi:**
  kandidat membaca `PAYLIST_CONTAINMENT_B` dan
  `PAYLIST_MIDTRANS_*` lewat `getenv()` persis; menulis
  `PAYLIST_*` ke `.env` v2New **tidak** akan terbaca kandidat
  (`getenv()` ≠ berkas `.env`), Warganet produksi tidak punya
  mekanisme `.env`. Opsi: A env container (**rekomendasi
  audit67 bila recreate terbukti aman di rehearsal**: image
  ID persis sama, mount sama, bukti `getenv` SAPI web
  `apache2handler` + CLI worker/cron + fixture karantina nol
  kredit; env hanya terbaca CLI = berhenti); B `SetEnv`
  Apache (cadangan Warganet bila image recreate tidak bisa
  dijamin persis, utang konfigurasi dicatat, worker CLI butuh
  env wrapper); C `auto_prepend_file` + `putenv` (**tidak
  direkomendasikan**, artefak baru di jalur kritis); D
  hardcode aktif di matcher (sah bila owner memilih kepastian
  gate, biaya freeze + harness containment + targeted rerun
  atas hash persis itu dinyatakan di muka). Apa pun
  pilihannya `PAYLIST_MIDTRANS_ENV=production` +
  `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` terbaca jalur yang
  sama, checkout tetap **OFF**, kanal Midtrans v2New tetap
  dikecualikan, berkas containment lama dipertahankan sebagai
  jalur rollback, SLA tinjau/lepas manual ≤24 jam tetap
  sampai owner mencabut tertulis.
- **Drift berkas bersama persis + opsi sinkronisasi:**
  Warganet 3 berkas + 1 landing baru — stub 410
  `finance/in.php` + `cust/in.php` staging vs jalur manual
  lama aktif produksi (**keputusan perilaku owner eksplisit
  berpasangan** dengan landing `finance/manual_in.php`
  kanonis; mempertahankan produksi = bypass manual P0 tetap
  hidup, tidak direkomendasikan), `payment/index.php` staging
  superset landing + verifikasi UI browser wajib. v2New 7
  berkas — merge 3-arah per berkas di staging
  (direkomendasikan): pertahankan notif2 live produksi di
  `functions/kontak.php`/`cron/cronetter.php`, fungsi stub WA
  dan sink email staging **tidak boleh aktif di produksi**
  (buktikan nonaktif atau strip = hash baru + freeze), caller
  kode-birth regist/cust/cronetter tetap lewat
  `qris_kode_birth_rematch()`, `payment/index.php` merge +
  verifikasi UI, `router/routeros_api.class.php` landing
  sesudah uji MikroTik dummy. Menimpa produksi dengan staging
  apa adanya **ditolak**; menunda berkas drift hanya sah per
  berkas tertulis. Hasil merge apa pun = hash baru = freeze +
  regresi terdampak ulang; artefak final dihitung sesudah
  keputusan drift, bukan sebelumnya.
- **Urutan migrasi idempoten + backup + rollback + estimasi:**
  prasyarat DDL konsolidasi satu berkas per billing dari
  `SHOW CREATE TABLE` + `SHOW CREATE TRIGGER` staging §2–§4
  saja ditinjau baris per baris (menjalankan ulang puluhan
  skrip inkremental audit31–61 di produksi tetap dilarang),
  rehearsal klon terisolasi backup produksi tersanitasi versi
  MariaDB persis produksi dijalankan **dua kali** (idempoten
  terbukti, durasi/kunci diukur, kode lama + kandidat di atas
  klon, seed kosong kelas B fail-closed), backup + restore
  drill terbukti sebelum jendela dibuka. Eksekusi dalam
  jendela fence: snapshot awal → backup berkas+DB di luar
  webroot (700/600, dump `--single-transaction`, hash
  dicatat; disk stbjkt bebas 3,0 GB dihitung untuk dump v2
  ±103 MiB + satu klon) → `CREATE TABLE IF NOT EXISTS` 31/27
  → `ALTER` kolom/indeks per tabel → seed assert → 73 trigger
  → verifikasi paritas `information_schema` (gerbang: selisih
  apa pun = jendela tidak ditutup sukses) + smoke kode lama →
  titik pisah keputusan owner (berhenti di fase DB atau lanjut
  landing kode jendela sama). Rollback = pause/manual +
  forward-fix idempoten, **jangan drop tabel baru, jangan
  restore dump menimpa transaksi sah**, jangan restore .bak
  audit55, jangan membuka rematch rentan. Estimasi fase DB
  dalam fence <15 menit Warganet / <20 menit v2New
  (**estimasi**, angka resmi dari rehearsal), jendela
  maintenance yang diminta 60 menit Warganet / 90 menit
  v2New; hindari cron Warganet 10:00–10:05 dan cronetter
  v2New 00:01, jangan cronetter penuh siang hari (D4).

## 5) Port TIDAK dieksekusi

Port tidak dieksekusi karena **migrasi DB produksi adalah izin
terpisah per billing yang belum ada** — rencana §4 baru selesai
dibuat untuk keputusan owner, belum ada otorisasi eksekusi
atas daftar persisnya. Syarat kaki APK B4 PASS dari port
bersyarat kini terpenuhi (§3), tetapi preflight port sendiri
tetap belum PASS: DDL konsolidasi + rehearsal klon versi
persis produksi belum dibuat/dijalankan, keputusan containment
env/hardcode belum diambil, diff drift belum di-merge dan
freeze artefak final belum ada, infrastruktur host produksi
worker/fence/lock namespace sendiri belum dibangun. Urutan
tetap **Warganet dulu, lalu v2New**, checkout Midtrans tetap
**OFF**. Containment B produksi kedua billing (audit62) tetap
berlaku apa adanya termasuk SLA peninjauan/pelepasan manual
berbukti ≤24 jam; produksi tidak diubah audit67.

## 6) Rekomendasi dan keputusan owner yang dibutuhkan

**HOLD sempit preflight port — bukan RELEASE APPROVED.**
Alasan material yang tersisa bukan lagi B4: parser fraksi
detik ketat terpasang kedua staging (60/0, A61D 24/0, A60
34/0 + 36/0), B4 emulator **PASS** PAID tepat sekali kedua
fixture dengan duplikat/response-loss/auth negatif/revoke
bersih, regresi warganet 639/0 dan deV2 502/1 jujur (FAIL
containment `nested deadline rc124`, bukan 503/0), freeze set
inti `fdbb22c6…` / `682044ab…`. Yang menahan rilis: izin +
keputusan migrasi/port §4 dan bukti rehearsal sesudahnya,
ditambah FAIL regresi deV2 yang harus hijau atau diterima
tertulis sebelum klaim regresi final kedua billing hijau.
B1/B2/B3 PASS staging, B4 PASS sebatas emulator, B5
provenance backlog + D17 NOT RUN, B6 containment B produksi
berlaku dengan first-delivery tertutup di staging dan tetap
terbuka di produksi sampai port jalan.

Keputusan owner yang dibutuhkan persis dari
`audit67-migrasi.md` §12 (butir 1 kini sudah terpenuhi oleh
§2–§3 audit67 ini; butir 2–7 yang menentukan langkah
berikutnya, boleh bertahap, urutan disarankan):

1. ~~Perbaikan B4 dulu~~ — **sudah terpenuhi audit67**: parser
   `notif_time` fraksi detik di server terpasang kedua
   staging + regression + freeze set inti baru + B4 emulator
   PASS (§2–§3). DDL konsolidasi + rehearsal klon kini boleh
   disiapkan atas izin terpisah tanpa risiko skema berubah
   karena B4.
2. **Izin migrasi DB produksi terpisah per billing** atas
   daftar persis §2–§4 migrasi (31/27 tabel, kolom/indeks, 73
   trigger), termasuk apakah fase DB dan fase kode satu
   jendela atau dipisah (titik pisah §5.2 butir 8 migrasi).
3. **Seed kelas B**: merchant registry/alias dibangun dari apa
   (daftar owner / turunan produksi / kosong fail-closed),
   alert config nomor + tetap `enabled=0`, retention hanya
   default, legacy deny/tombstone kosong tanpa backfill, epoch
   `writer_fence` awal dan `min_writer_version` tetap 1.
4. **Pemetaan collation v2New** `utf8mb4_uca1400_ai_ci` →
   `utf8mb4_general_ci` diterima, atau upgrade MariaDB v2New
   dijadwalkan di luar MVP.
5. **Containment**: opsi A env container (rekomendasi, dengan
   syarat rehearsal), B SetEnv, atau D hardcode — per billing
   boleh beda, ditulis sebelum eksekusi.
6. **Drift**: stub 410 `finance/in.php` + `cust/in.php`
   Warganet landing (matikan jalur manual lama, manual_in
   pengganti) atau tidak; merge 3-arah 7 berkas v2New + strip
   stub/sink; landing `payment/status-handler.php` +
   `checkout.php` legacy v2New dalam keadaan fail-closed atau
   ditahan dari artefak.
7. **Jendela + backup**: jendela maintenance per billing
   (estimasi §9 migrasi), lokasi/retensi dump+klon (khusus
   disk stbjkt), dan otorisasi fixture invarian staging atas
   artefak final.

Sesudah keputusan 2–7 dan preflight hijau, urutan tetap
**Warganet dulu, lalu v2New**, checkout Midtrans tetap **OFF**,
containment tetap aktif sampai owner mencabut tertulis.
Merge/pilot/capture tetap otorisasi tersendiri. D17 NOT RUN,
provenance B5 backlog, Tripay DEFERRED, D19 owner, B14 dan
CAPTURE_TO_ROOM_READY tetap false, 918/919/920 lestari — tidak
ditutup audit67.

Mohon **re-audit independen** atas bundle audit67 ini: periksa
matriks closure B1–B6 §1, parser fraksi detik ketat §2 (60/0
kedua billing, A61D 24/0, A60 34/0 + 36/0, semantik
detik-sama tetap karantina, fallback `received_at` tidak
hidup lagi, freeze `fdbb22c6…` / `682044ab…`), bukti B4 PASS
§3 (emulator bersih API 28, APK `bec746a5…` persis, PAID tepat
sekali kedua fixture, duplikat/response-loss tanpa kredit
kedua, auth negatif 5/0 + revoke, regresi warganet 639/0
deV2 502/1 FAIL containment `nested deadline rc124` jujur
bukan 503/0, 918/919/920 lestari, ZTE/Aquos tak disentuh),
rencana migrasi persis §4 (31/27 tabel, kolom/indeks, 73
trigger, collation v2New, seed kelas B, containment env
rekomendasi, drift, urutan idempoten, backup/rollback,
estimasi), port yang tidak dieksekusi §5 karena izin migrasi
DB produksi terpisah belum ada, dan nilai apakah HOLD sempit
preflight port (bukan RELEASE APPROVED) serta keputusan owner
§6 memang proporsional — tanpa menghidupkan backlog pasca-MVP
sebagai prasyarat rilis.
