# Audit75 Worker B — Jalur deny Warganet dari exporter read-only produksi v2New legacy: exporter saat ini FAIL pra-migrasi, varian `--legacy=1` PASS klon staging + kompatibel skema produksi hari ini; resiprokal pasca-v2New dirancang, eksekusi NOT RUN jendela

**Tanggal:** 16 Desember 2026. **Status: PARTIAL / HOLD preflight,
bukan RELEASE APPROVED, bukan izin port/merge/pilot.** Menindaklanjuti
review independen Audit74 `7762238010` bagian deny: sumber deny
Warganet wajib exporter read-only **produksi v2New yang kompatibel
legacy SEBELUM port v2New** (bukan staging, bukan bergantung migrasi
skema v2New), refresh resiprokal produksi sesudah v2New, tanpa
kunci/cron lintas lingkungan; generasi dibuktikan dari meta DB
sebelum/sesudah + epoch, bukan grep teks; exit ambigu = unknown
tanpa retry buta; dua generasi segar manual di dalam jendela
diterima, tick 6 jam pertama pasca-jendela dilacak.
**Produksi tidak dimutasi**: query produksi hanya `SELECT` dalam
transaksi READ ONLY diakhiri ROLLBACK (agregat/skema saja, tanpa
secret/data pelanggan); tanpa kunci/akun/config/cron/DDL produksi
dibuat, tanpa kirim live/replay/charge. Perubahan hanya source
`audit75-deny/` + uji staging (klon fixture laptopgrt2 dibuat lalu
dibersihkan; refresh manual staging warganet gen30→31). Log
918/919/920, containment ON, checkout OFF, min=1, B14/CAPTURE false,
Tripay deferred, D19/D35 tidak disentuh pekerjaan ini. Jadwal owner
tetap: **Warganet Kamis 17 Des 2026 02:00–03:00 WIB, v2New Jumat
18 Des 2026 02:00–03:30 WIB** hanya sesudah Warganet terverifikasi.

## 1) Exporter saat ini FAIL pra-migrasi — bukti kode + skema produksi

Inspeksi `audit74-deny/deny_bootstrap.php` `a72_export_snapshot()`
+ `deny_cli.php export`: ekspor dari v2New mewajibkan berkas
`--alloc` berisi fungsi alokator baru (`qris_d36_row_eligible`,
`qris_tombstone_totals`, `qris_d36_tombstone_nominals`) dan membaca

```sql
SELECT id,tagihan,addon,biaya_instalasi,pajak,diskon,total_tagihan,
  kode_unik,status,expired_at,code_retired_at,router,
  merchant_id_snapshot,retention_deadline_utc
FROM proforma WHERE status IN ('UNPAID','PENDING','EXPIRED')
  AND kode_unik IS NOT NULL
```

ditambah `paylist_legacy_tombstone_total` dan
`paylist_code_tombstone` (dan untuk EXPIRED: deadline retensi +
snapshot merchant). Skema produksi hari ini (read-only 16 Des
±14:08–14:09 WIB, SSH cloudflared kunci `muse_bridge`,
`UserKnownHostsFile` eksplisit, stdin `/dev/null`):

| Sumber | Identitas DB | Tabel invoice | Kolom baru yang belum ada | Tabel paylist/qris yang ada |
|---|---|---|---|---|
| v2New produksi (stbjkt, container `v2New`) | DB `v2`, hostname `warganet`, server_id 1, MariaDB 10.5.28 | `proforma` **17 kolom** legacy persis (`id,idtrx,tripayRef,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,biaya_instalasi,addon,diskon,total_tagihan,pajak,status,tanggal_bayar,kode_unik`) | `expired_at`, `code_retired_at`, `merchant_id_snapshot`, `retention_deadline_utc` — **tidak ada** | hanya `paylist_config`, `qris_notif_log`, `qris_statis` |
| Warganet produksi (laptopgrt, container `warganet`) | DB `warganet`, hostname `warganet-AOHAPPY`, server_id 1, MariaDB 10.11.14 | `payment` **12 kolom** legacy persis (`id,nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,waktu,processed,nama_mitra,metode,kode_unik`) | sama, **tidak ada** | hanya `paylist_config`, `paylist_log`, `qris_statis` |

`bayarQR/qris_match.php` produksi v2New juga tidak memuat ketiga
fungsi alokator di atas (grep hitung 0/0/0). Jadi jalur Audit74 apa
adanya **tidak bisa** menjadi sumber deny Warganet sebelum migrasi
v2New: gagal di fungsi hilang, dan bila berkas alloc staging
disalin, gagal di kolom/tabel tidak ada. Ini **FAIL** untuk syarat
review, bukan residual kosmetik — tanpa perbaikan, bootstrap deny
Warganet di jendela 17 Des hanya bisa memakai snapshot manual
sekali jalan yang menua fail-closed sesudah 24 jam.

Agregat legacy hari ini (formula total matcher yang sama,
`ceil(base)+ceil(ceil(base)×0,007)+kode_unik`, base `total_tagihan`
bila >0 selain itu fallback komponen): v2New berkode
UNPAID/PENDING/EXPIRED = **7, semuanya UNPAID**, kelas mod
059–199 = **1** (persis count1 otoritatif Audit70), 200–999 = 5,
000–058 = 1, kode 0 = 0, PENDING/EXPIRED berkode = 0. Warganet
berkode aktif = **5, semuanya UNPAID**, kelas 200–999 = **4**,
059–199 = 1. Angka ini hitungan saja; isi set tidak diterbitkan.

## 2) Varian exporter legacy `--legacy=1` — PASS klon staging

Source `audit75-deny/` (salinan Audit74, 6 berkas berubah §6).
`a72_export_snapshot_legacy()` + `deny_cli.php export --legacy=1`:

- **Mandiri tanpa `--alloc`**/fungsi alokator; identitas RO tetap
  diverifikasi persis (DATABASE/CURRENT_USER/hostname/server_id +
  grant tanpa tulis/DDL), transaksi READ ONLY, HMAC-SHA256 wajib
  di produksi, label `*-prod` wajib di luar staging.
- **Hanya kolom legacy** yang terbukti ada §1:
  `proforma(id,tagihan,addon,biaya_instalasi,pajak,diskon,
  total_tagihan,kode_unik,status,router)` /
  `payment(id,tagihan,kode_unik,status,nama_mitra)`, status
  UNPAID/PENDING/EXPIRED, `kode_unik IS NOT NULL` (kode 0 ikut).
- **Eligibilitas superset fail-closed**: semua baris di atas
  dihitung terpegang. Tanpa `expired_at`/deadline, EXPIRED berkode
  tidak bisa dibuktikan bebas, jadi tetap masuk deny (alokator
  lawan melewati total ekstra; arah aman). Hari ini beda hasil nol
  di kedua produksi karena EXPIRED/PENDING berkode = 0 (§1), tetapi
  semantik superset ini **keputusan yang perlu diterima
  auditor/owner** sebelum jendela, bukan diklaim setara exporter
  penuh.
- **Tanpa kurangan tombstone**: tabel/kolom pensiun belum ada dan
  sweep pensiun belum berjalan pra-migrasi, jadi himpunan pensiun
  kosong karena konstruksi.
- **Penjaga transisi**: bila kolom `merchant_id_snapshot` atau
  tabel `paylist_code_tombstone` terdeteksi di sumber, ekspor
  legacy **ditolak** — sesudah DDL billing sumber, operator wajib
  mengganti `EXPORT_CMD` ke exporter penuh di jendela billing itu.
  Kelalaian menjadi kegagalan tertutup terlihat (deny menua),
  bukan superset basi berjalan diam-diam.

Uji staging laptopgrt2 (klon `a75_legacy_clone` berbentuk persis
skema legacy §1 + akun RO fixture scope `172.21.0.2` SELECT satu
DB, PHP container `warganet-staging`; fixture sintetis, dibersihkan
sesudahnya — DB/user/berkas fixture terverifikasi hilang):

- Legacy dari v2New: **count=5**, digest12 `80ea0b9232cf` = sha256
  persis total fixture yang diharapkan `[100089,100100,100101,
  100102,100103]` (UNPAID+PENDING+EXPIRED berkode + kode 0 +
  fallback `total_tagihan=0` masuk; PAID, kode NULL, mod kelas
  sendiri keluar), HMAC=1, validasi snapshot OK, tamper total
  ditolak HMAC.
- Legacy dari warganet: **count=2**, digest12 `6878fef15587` =
  `[100250,100251]`, validasi+HMAC OK, tamper ditolak.
- Exporter penuh atas klon legacy yang sama: **GAGAL rc=2** fungsi
  eligibilitas tidak termuat — mereproduksi FAIL §1 di staging.
- UPDATE sebagai akun RO ditolak server; grant terverifikasi
  USAGE + SELECT satu DB saja.
- Sesudah kolom `merchant_id_snapshot` ditambahkan ke klon:
  ekspor legacy **GAGAL rc=2** "skema baru terdeteksi" — penjaga
  transisi terbukti.

**NOT RUN**: ekspor legacy terhadap produksi asli (butuh akun RO +
kunci produksi = hanya di dalam jendela), impor snapshot legacy ke
deny produksi, dan regresi suite penuh atas perubahan
`deny_bootstrap/deny_cli` ini (harness terarah §4 + uji klon di
atas; berkas aplikasi staging tidak diubah).

## 3) Fase jendela — sumber Warganet dulu, resiprokal sesudah v2New

Checkpoint terpisah pra-mutasi vs pasca-DDL/port, tanpa kunci/cron
lintas lingkungan dan tanpa kunci lintas arah:

**Fase WG (17 Des, di dalam jendela Warganet).** Sesudah DDL +
bootstrap deny Warganet siap dan sebelum alokator Warganet
diaktifkan: pasang exporter legacy di host stbjkt direktori
terpisah `/opt/paylist-prod` (root 700, berkas 700/600, di luar
webroot) — akun RO baru DB `v2` scope host pengekspor persis
(host php stbjkt ada; pin persis host/IP + `--expect-db=v2
--expect-user/--expect-hostname=warganet/--expect-server-id=1`
dari state live hari-H), kunci HMAC arah-warganet baru
(`deny-hmac-warganet.key`), kunci pull arah-warganet baru terikat
`restrict,command="/opt/paylist-prod/deny-export-serve.sh"`,
`EXPORT_CMD` varian `--legacy=1 --from=v2new` label `v2new-prod`
tanpa `A72_ALLOW_STAGING_SOURCE`. Host tujuan laptopgrt menjalankan
refresh + cron profile warganet; stbjkt sisi sumber **tanpa cron**
(forced-command saja). Ini pembuatan akun/kunci/config produksi di
host v2New **di dalam** jendela Warganet yang terotorisasi, murni
read-only tanpa DDL/perubahan aplikasi v2New — **gerbang keputusan
owner**: cakupan jendela Warganet harus menyebut pemasangan RO
exporter legacy di stbjkt secara eksplisit; tanpa itu, aktivasi
alokator Warganet HOLD (snapshot manual <24 jam bukan pengganti
refresh). Kunci staging yang sudah ada di stbjkt (forced-command
deV2) tidak dipakai ulang; dua baris forced-command berbeda kunci/
direktori/label hidup berdampingan hanya sampai fase v2New, dengan
fingerprint + label diverifikasi agar tidak tertukar lingkungan.

**Fase v2New (18 Des, hanya sesudah Warganet terverifikasi).**
(a) Sesudah DDL v2New: ganti `EXPORT_CMD` stbjkt legacy → exporter
penuh (`--alloc` alokator produksi v2New, tombstone kini ada),
buktikan **dua generasi segar manual lagi** di deny Warganet
(meta §4) sebelum cron dianggap sehat; penjaga legacy membuat
kelalaian gagal tertutup. (b) Resiprokal: pasang exporter penuh di
host laptopgrt `/opt/paylist-prod` (sumber Warganet yang sudah
dimigrasi; akun RO baru DB `warganet` scope persis,
`--expect-hostname=warganet-AOHAPPY`, HMAC arah-v2new baru
`deny-hmac-v2new.key` berbeda dari arah-warganet, kunci pull
arah-v2new baru), refresh+cron profile v2new di stbjkt, sumber
laptopgrt tanpa cron. (c) Parkir staging eksplisit di host bersama
stbjkt + laptopgrt2 (cron staging, baris forced-command staging,
arsip direktori staging) sebelum cron produksi v2new aktif, agar
tidak ada dua orkestrasi berebut generation dan tidak ada label
`*-staging`/`A72_ALLOW_STAGING_SOURCE` di jalur produksi.
Eksekusi seluruh fase ini **NOT RUN** — gerbang jendela.

**Dua generasi + tick pertama.** Di tiap fase, dua refresh manual
berurutan di dalam jendela adalah bukti jalur yang diterima
(generation naik tepat 1 tiap run, epoch naik, FRESH, §4). Cron
6 jam dipasang sesudahnya (warganet menit 7, v2new menit 37);
tick terjadwal pertama pasca-jendela (warganet **06:07**, v2new
**06:37** hari jendela masing-masing) tidak dituntut di dalam
jendela 60/90 menit, tetapi dilacak sebagai penutupan terpisah:
verifikasi meta generation +1, epoch lebih baru, FRESH dari
meta/log; tick pertama gagal = insiden freshness yang ditangani
sebelum umur sumber 24 jam, bukan diam dan bukan retry buta.

## 4) Generasi dari meta DB + exit ambigu — PASS staging/harness

Prosedur operator (tertulis di `README-deny-refresh.md` Audit75):
sebelum dan sesudah tiap refresh manual, baca
`paylist_legacy_deny_meta` (generation, source_epoch, total_count,
digest, source, synced_at) + `deny_cli status` dari DB tujuan.
Lulus hanya bila generation naik tepat 1, `source_epoch` sama
dengan epoch snapshot dan lebih baru dari sebelumnya, count/digest
meta sama dengan snapshot, status FRESH. Teks log
`generation=<n>` saja bukan bukti commit.

Demonstrasi staging warganet 16 Des 14:12 WIB (refresh manual satu
kali, tanpa deploy-intent): meta DB sebelum **gen30** epoch
1797397628 count5 digest12 `8ae15f9f466a` age 7504 dtk,
total_rows=5 distinct=5 log_max_gen=30 → sesudah **gen31** epoch
1797405142 count5 digest12 sama age 2 dtk, total_rows=5,
log_max_gen=31, status FRESH rc=0. Meta deV2 dibaca read-only
tanpa refresh manual (menghindari ganggu pekerjaan registrasi
staging yang sedang berjalan): gen42 epoch 1797399426 count7
digest12 `75277ce5374f` FRESH, log_max_gen=42 — konsisten tick
terjadwal Audit74.

Exit ambigu = unknown: harness stub diperluas **PASS 20/0**
(17 cek Audit74 + 3 baru): impor committed tetapi rc impor=2 →
log menyebut COMMITTED generation persis dan meta stub membuktikan
gen naik tepat 1 + epoch meta = epoch snapshot; timeout job
sesudah impor committed → exit 2 `stage=job-timeout` menyebut
generation **tidak diketahui**, meta membuktikan committed;
impor ulang berkas snapshot yang sama sesudah committed ditolak
epoch CAS tanpa kenaikan generation. Prosedur: jangan retry buta,
jangan impor ulang berkas sama — baca meta dulu; meta epoch/digest
= snapshot berarti committed (selesai), meta tak berubah + epoch
snapshot lebih baru berarti satu retry dengan ekspor segar baru,
meta epoch lebih baru berarti snapshot usang dibuang. Kegagalan
ambigu asli di staging/produksi **NOT RUN** disengaja (tidak
merusak staging untuk membuktikannya; harness + semantik CAS
adalah buktinya).

## 5) Matriks PASS / FAIL / NOT RUN

| Butir review `7762238010` (deny) | Status |
|---|---|
| Sumber deny WG = exporter RO produksi v2New legacy sebelum port v2New, bukan staging/migrasi v2New | Exporter Audit74 **FAIL** (§1); varian `--legacy=1` **PASS** klon staging + skema produksi kompatibel (§2); pemasangan produksi **NOT RUN**, gerbang keputusan owner cakupan jendela WG (§3) |
| Refresh resiprokal produksi sesudah v2New | Rancangan fase + ganti legacy→penuh + parkir staging **tertulis** (§3); eksekusi **NOT RUN** jendela v2New |
| Tanpa kunci/cron lintas lingkungan | Staging terpisah terverifikasi Audit74; kunci HMAC/pull per arah + cron hanya host tujuan dirancang (§3); kunci produksi **NOT RUN** disengaja |
| Query exporter hanya tabel/kolom legacy hari ini | **PASS** legacy (§1–2: kolom persis skema produksi, klon count/digest persis); exporter penuh **FAIL** pra-migrasi |
| Generasi dari meta DB sebelum/sesudah + epoch, bukan grep teks | **PASS** staging WG gen30→31 meta langsung; deV2 meta read-only gen42 (§4); prosedur tertulis |
| Exit ambigu = unknown tanpa retry buta | **PASS** harness 20/0 (committed rc2, timeout sesudah commit, CAS tolak impor ulang); ambigu asli staging/produksi **NOT RUN** |
| Dua generasi segar manual di jendela; tick 6 jam pertama dilacak | Prosedur + jadwal tick 06:07/06:37 tertulis (§3); produksi **NOT RUN** jendela |
| Tanpa mutasi produksi/kunci/akun/config sebelum jendela, tanpa kirim live/replay | **PASS** — produksi SELECT READ ONLY + ROLLBACK saja; fixture staging dibersihkan |

Residual jujur: semantik superset EXPIRED legacy perlu penerimaan
auditor/owner; ganti legacy→penuh di jendela v2New adalah langkah
wajib yang bila terlewat membuat deny Warganet menua fail-closed
(terlihat, bukan diam); scope host RO + jalur php host vs container
+ fingerprint known_hosts dipin dari state live hari-H, satu beda =
STOP; regresi suite penuh atas `deny_bootstrap/deny_cli` Audit75
NOT RUN; first-delivery P0 produksi tetap terbuka sampai port
ter-scope terverifikasi per billing.

## 6) Source `audit75-deny/` — berkas berubah dari Audit74

| Berkas | SHA256 | Perubahan |
|---|---|---|
| `deny_bootstrap.php` | `fbe235bf5fc4552960eb2a2713b0b324dbca23e341ec10e16ea1b133e504d0bc` | `a72_export_snapshot_legacy()` + penjaga skema baru |
| `deny_cli.php` | `4e0c7e5d614fcd9944a19c6f588ce892418912ad25a625db1e5e776ca7ad91b8` | `export --legacy=1` tanpa `--alloc` |
| `harness-a75-deny-refresh.sh` | `79b61ccf362444153c1ca50b9d128ff02dc89c7d16d4976edbc201f718ea41ea` | +3 cek exit ambigu/meta (20/0) |
| `README-deny-refresh.md` | `b4c5eac061197ea34ea0fd837365d5009d020288c4f1c5c673d27b3567008dff` | fase legacy, kunci per arah, prosedur meta/ambigu/tick |
| `deny-export.env.example` | `f77ae8c922db80cca2f2c603303fc9f5575f9982bf96ea479932f36193d79716` | contoh `EXPORT_CMD --legacy=1` + kunci per arah |
| `deny-refresh.cron` | `ff2ddcc3488dd3ef99c8d7c939483e6af454be69b2be71780137066732f4343f` | catatan tick pertama pasca-jendela |

Berkas lain byte-identik Audit74 (`deny-refresh.sh`,
`deny-export-serve.sh`, template grant/logrotate/tmpfiles).
Status tetap **HOLD preflight, bukan RELEASE APPROVED**. Mohon
re-audit independen atas: FAIL exporter penuh pra-migrasi,
semantik superset legacy, penjaga transisi, dan gerbang keputusan
owner pemasangan RO exporter legacy di stbjkt dalam jendela
Warganet.
