# Audit104-C — Checklist gerbang terkonsolidasi + fakta owner sekali

Tanggal: 19 Des 2026. Bahasa: Indonesia.
Bagian C ini **read-only**: tidak ada mutasi produksi/staging, tidak ada
probe baru, tidak ada secret/token/keys diminta atau dicatat.
Status keseluruhan tetap **NO-GO / RELEASE HOLD, release OFF,
checkout OFF**. Checklist ini bukan GO, bukan izin merge/deploy/
provisi/DDL/pilot/capture/replay/live charge/dispatch.

Sumber persis:

- Re-audit audit103 `a07-merge/review-7868596787.txt`.
- Keputusan owner + tindak lanjut rinci audit103
  `a07-merge/review-7868621554.txt`.
- `audit103-work/preflight/gate-matrix.md` (gerbang 1–17, kandidat
  `c62ee1056a75977638808c0e9deed2f39199c991`, manifest audit102
  `6c81c7a17e308ece4d00918fc4fabd9403e595dc9c08958e8624da5e1383f82c`)
  dan `preflight.md` (probe staging WG segar 19 Des 18:43 WIB;
  deV2/WG produksi hanya bukti audit98 11:17–11:24 WIB).

Definisi: **PASS-iso** = terbukti hanya di iso/staging sintetis pada
scope tertulis; **BLOCKED** = prasyarat/izin diketahui belum
terpenuhi; **UNKNOWN** = belum terverifikasi dari bukti yang ada
(bukan lulus, bukan gagal); **APPROVED (bounded)** = pekerjaan
semacam itu disetujui owner, tetapi buktinya belum ada — persetujuan
bukan bukti hasil. Zero-new-P0 adalah gerbang, bukan klaim keamanan
absolut; "tidak ada P0 finansial baru yang ditunjukkan" bukan jaminan
ketiadaan P0.

Yang berubah sejak gate-matrix audit103 (dari re-audit):

- Manifest audit103 **14/14 entri terverifikasi independen**; manifest
  fresh dan existing cocok persis.
- **M1 diterima dalam skenario iso yang diuji**: 71 PASS / 0 FAIL,
  satu kerentanan historis tereproduksi sebelum migrasi. Harness M1
  adalah uji level SQL, **bukan** HTTP end-to-end independen.
- Bukti A102 yang sudah diterima sebelumnya tetap berlaku; tes yang
  tidak terdampak tidak diulang.
- Owner menyetujui pekerjaan terbatas: kompatibilitas versi target
  terisolasi, least-privilege finansial, kompatibilitas topup
  existing (sudah disetujui sebelumnya), dan — scope backup terpisah
  — koreksi permission-only standby terbatas + restore iso privat.
  Deploy staging tetap **kondisional**: bukti final + izin apply
  eksplisit dulu. Produksi/pilot NO-GO; tanpa merge, live charge,
  capture/replay, dispatch.

## 1. Checklist gerbang terkonsolidasi

Satu paket bukti ringkas yang dituju: kompatibilitas versi target +
least-privilege efektif + preflight migrasi + E2E terarah + rollback
hijau, lalu minta GO apply staging eksplisit. Nomor gerbang mengikuti
gate-matrix audit103 agar bisa ditelusuri.

| # | Gerbang | Status kini | Bukti yang ada | Bukti keluar yang masih dibutuhkan |
|---|---|---|---|---|
| 1 | R1 hash tuple kanonis penuh | PASS-iso (diterima) | R1 99/0 + principal 66/0 + v2 62/0 (gate-matrix) | Regresi terarah hanya bila kode/role efektif berubah |
| 2 | R2 poisoning INSERT watch langsung tertutup kontrak prosedur | PASS-iso (diterima) | R2 126 PASS/10 VULN fase lama; account tetap WG `warganet`/v2 `netter-shopeepay` | Sama seperti #1; custody principal kompromi tetap #10 |
| 3 | Paritas v2 duplicate-ACK + revoke raw-key | PASS-iso (diterima) | v2 62/0 MariaDB 10.5.28 dua fase | Buktikan ulang hanya di provisi aktual #6 |
| 4 | Suite terintegrasi satu kandidat | PASS-iso (diterima, A102 tetap) | 66/0 + 57/0 + 45/0 + 62/0; jangan jumlahkan tumpang tindih | Tidak diulang wholesale; regresi per delta saja |
| 5 | M1 migrasi state-aware segar + parsial konvergen, interupsi/rerun, rollback aman | **PASS-iso diterima re-audit** (staging apply tetap BLOCKED) | 71/0, VULN_PRA=1; manifest fresh=existing; definisi+grants+account_locked fresh=existing persis | Pin digest manifest kandidat + path set/script/plan persis; tolak manifest kosong/berubah walau hash internal konsisten. Rollback-park bukan backup restore. Apply staging hanya sesudah #6 + izin eksplisit owner |
| 6 | Provisi staging aktual + kompatibilitas versi target | BLOCKED — pekerjaan iso APPROVED (bounded), bukti belum ada | Staging WG aktual MariaDB **11.8.9** belum teruji composed, skema uca1400, `matched_id_pelanggan` bigint, nol principal/definer/rutin kandidat, pool lebar+EXECUTE, nol REQUIRE SSL, kolom `account_locked` absen di 11.8.9; checkout WG staging OFF terverifikasi segar 18:43 WIB. deV2 segar UNKNOWN | Rehearsal disposable versi target aktual WG 11.8.9 + v2 10.5.28, fingerprint skema tersanitasi termasuk collation campuran, topup varchar, marker, kode final; tanpa data pelanggan live, tanpa ubah versi server. Fingerprint target persis (skema/server/account + identitas TLS + kedua config billing) diverifikasi sebelum mutasi apa pun; material auth diredaksi dari log; tanpa fallback produksi. Preflight ditandatangani + izin provisi staging eksplisit owner |
| 7 | Containment grant lebar pra-ada: notify hold/alert/read-only, tanpa tulis settlement/ledger/balance/effect langsung; writer & worker terpisah | BLOCKED — pekerjaan least-privilege APPROVED (bounded), bukti belum ada | Peta usulan `preflight.md` §2; nol REVOKE diterapkan, nol uji principal aktual | Principal staging segar khusus lebih diutamakan; tolak sebelum mutasi: account bersama tak terduga, grant global/database-wide, wildcard, role inherited/nested. Discovery privilege migrasi existing bukan role closure lengkap; jangan bangun generic privilege engine, jangan revoke privilege legacy bersama membabi buta; hanya transisi sempit A101 yang dikenal bila benar-benar ada. Definer terkunci sebelum grant privileged, tanpa rotasi password tak perlu saat rerun, tolak grant existing tak terduga, buktikan login definer ditolak sementara rutin jalan. Absennya kolom `mysql.user.account_locked` saja tidak membuktikan ACCOUNT LOCK tak didukung. Untuk v2 utamakan writer/job untuk perubahan payment/code/merchant; kolom matcher-only apa pun wajib terbukti tak bisa mengubah identitas/nominal/eligibility. Tanpa insert receipt/watch mentah, tanpa bypass finansial langsung residual. Review dependensi pool legacy persis sebelum cutover scoped, bukan refactor billing luas |
| 8 | Receipt claims: klaim sah writer + duplikat ACK + negatif INSERT langsung notify | UNKNOWN | Kandidat: notify hanya SELECT view hash, tanpa INSERT klaim (sengaja); staging WG 0 baris, nol grant tabel/kolom, pool lebar memegang INSERT | Uji tiga jalur itu di iso/staging target; tanpa INSERT mentah baru; pertahankan hold sah + duplicate ACK |
| 9 | Topup WG: kompatibilitas existing masuk cakupan | BLOCKED — kompatibilitas APPROVED, bukti target belum ada | Eksklusi terbukti tidak ada (jalur bersama aktif, 12 PAID berkode, audit98); patch varchar PASS iso audit100, staging live masih bigint (18:43 WIB) | Acceptance sintetis topup pada rehearsal versi target #6 + DDL varchar hanya di dalam migrasi staging yang diizinkan. 918/919/920 adalah invarian fixture, bukan diasumsikan baris staging live |
| 10 | Custody g57 | UNKNOWN | Lihat §2.1 | Fakta owner sekali §2.1 |
| 11 | Midtrans callback custody + checkout OFF | UNKNOWN (policy jelas) | Lihat §2.2 | Fakta owner sekali §2.2, tanpa keys |
| 12 | Ingress aktual: tunnel/NAT, direct-origin tertutup, drain/hold eksternal | BLOCKED | Hold/provenance PASS-iso saja; ingress dashboard + NAT UNKNOWN; firewall host tidak membatasi sumber (audit98); staging listen 0.0.0.0 segar | Fakta owner sekali §2.3 tanpa token + verifikasi hold eksternal dan drain worker/callback serta checkout OFF yang aktual — assertion gate-held bukan drain aktual; hold dipertahankan bila gagal |
| 13 | Principal/marker/sink/checkpoint provisi aktual (host/TLS/writer unik) | BLOCKED | Model PASS-iso (marker 76/0+62/0, bootstrap 35/0, gabungan 55/0); aktual nol principal/marker/sink | Hanya sesudah #5–#12 siap; keputusan provisi terpisah |
| 14 | Backup standby A100-B (scope terpisah dari kandidat) | BLOCKED — permission-only + restore iso APPROVED (bounded, terpisah), bukti aktual belum ada | Lihat §3 | Lihat §3; publish STOP |
| 15 | Migrasi WG produksi + DDL/port, jendela cutover | BLOCKED | Kolom log produksi belum lengkap, grant lebar `%`, topup/ingress/custody belum; jendela malam tidak dikejar (keputusan owner) | Sesudah gerbang staging terbukti; GO terpisah; tanpa reschedule otomatis |
| 16 | Operator/SLA rekonsiliasi `manual_review` + backup operator | BLOCKED (ratifikasi operasional) | Lihat §2.4 | Konfirmasi kesiapan operasional sekali §2.4 |
| 17 | Merge/pilot/capture/release | BLOCKED | Release OFF, nol otorisasi merge/pilot/capture dari re-audit maupun keputusan owner audit103 | GO eksplisit hanya sesudah #5–#16 terbukti pada satu SHA yang sama |

Uji negatif wajib pada rehearsal #6–#8 (dari tindak lanjut audit103):
manifest tamper, target salah, role/grant tak terduga, login definer,
tulis finansial/kontrol langsung oleh notify dan principal web umum.
Sesudah migrasi A103 di rehearsal: HTTP smoke + R1/R2/duplicate ACK
terarah, writer receipt claim, settlement sah tepat sekali, topup,
rollback. Tanpa dispatch outbox. P0 material apa pun dilaporkan
segera dan jalur terdampak dihentikan; temuan tidak ditekan demi
target zero-new-P0.

Di luar checklist (tidak dibuka): fitur baru, refactor infra/billing
luas, audit model sintetis baru, ekspansi backup, ubah versi server,
data pelanggan live di rehearsal.

## 2. Fakta owner — diminta sekali, tanpa pengulangan vote

Keputusan yang sudah selesai tidak divote ulang: Midtrans production
diizinkan dan sandbox bukan prasyarat; checkout OFF; operator utama
owner + backup Ridwan; model release executor-host-only + CLI-only
dengan `release_enabled=false` (tercatat 18 Des); jendela malam tidak
dikejar. Yang diminta di bawah hanya fakta/konfirmasi yang belum ada
buktinya. **Jangan kirim keys, token, password, atau payload
pelanggan** untuk butir mana pun.

### 2.1 g57

Terverifikasi dari bukti yang ada:

- Inventaris owner terakhir 18 Des 19:10 WIB: listener **v2.3**,
  antrean bersih, **4 rute aktif**.
- Heartbeat hidup kedua billing 19 Des 11:09 WIB (audit97) —
  heartbeat **bukan** bukti custody durabel/routing per-device.
- Selisih 4 rute HP vs 3 rute heartbeat server terjelaskan sebagian
  (rute ke-4 myBCA recorder-only ke `catat.php`, audit97/98/99).

UNKNOWN (belum terverifikasi):

- Package persis tiap aplikasi relevan yang terpasang, termasuk
  apakah `id.co.shopee.pay` adalah pkg Shopee yang benar-benar
  terpasang (fixture v2: pkg itu tidak melahirkan receipt/watch
  karena tidak mengandung `shopeepay`; tanpa pkg aktual jalur Shopee
  hold-only belum terbukti di perangkat nyata).
- Pemetaan per rute: provider + account/merchant tujuan + target
  billing, dikonfirmasi owner.
- Status akses notifikasi dan battery optimisation.
- Jumlah/status antrean saat inventaris terbaru (angka 18 Des tidak
  diasumsikan masih berlaku).

Diminta sekali (read-only, tanpa secret/payload): daftar pkg persis
(GoPay/ShopeePay/myBCA), pemetaan rute→provider/account/merchant/
target billing, status akses notifikasi + battery optimisation,
jumlah/status antrean saat itu. Tetap hold-only, tanpa live capture.

### 2.2 Midtrans callback (tanpa keys)

Terverifikasi dari bukti yang ada:

- Policy owner: integrasi production diizinkan, sandbox bukan
  prasyarat, checkout OFF.
- Checkout OFF staging WG terverifikasi segar 19 Des 18:43 WIB
  (`PAYLIST_MIDTRANS_ENV=production`,
  `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0`); deV2 OFF per audit98
  11:17 WIB, segarnya sesudah itu UNKNOWN.
- Checkout legacy produksi hidup dan terpisah dari release Paylist —
  tidak disimpulkan OFF. Tanpa live charge.

UNKNOWN:

- URL notifikasi/callback terdaftar di dashboard kedua merchant.
- Pengaturan/horizon retry callback kedua merchant.
- Routing callback aktual dan custody keys (siapa memegangnya) —
  nilai keys sendiri tidak diminta dan tidak dicatat di sini.

Diminta sekali: bukti read-only dashboard berupa URL notifikasi +
pengaturan retry kedua merchant, **tanpa nilai keys**.

### 2.3 Ingress/NAT (tanpa token)

Terverifikasi dari bukti yang ada:

- Hold-only 503 + provenance terbukti iso saja (audit94/95/97).
- Staging WG listen `0.0.0.0`+`[::]` segar 18:43 WIB (bukan bukti
  paparan publik); firewall host stbjkt/laptopgrt tidak membatasi
  sumber port billing/DB (audit98); tunnel mode token, ingress
  efektif di dashboard.

UNKNOWN:

- Ingress tunnel efektif per hostname/path di dashboard.
- NAT/port-forward router (stbjkt + Garut) dan penutupan
  direct-origin.
- Drain/in-flight barrier eksternal aktual.

Diminta sekali: ekspor/screenshot teredaksi ingress dashboard tunnel
(hostname → service lokal) + daftar port-forward/NAT router,
**tanpa token**. Tanpa probe endpoint.

### 2.4 Operator/Ridwan + SLA

Terverifikasi dari bukti yang ada:

- Operator utama owner, backup operator Ridwan (tercatat 18 Des).
- Usulan SLA rekonsiliasi `manual_review` ≤24 jam ada sebagai model
  sintetis/proposal.

UNKNOWN / belum diratifikasi operasional:

- Kesiapan operasional nyata owner + Ridwan terhadap SLA ≤24 jam.
- Prosedur resume nyata (siapa bertindak, urutan, eskalasi bila
  operator utama berhalangan) — belum ada bukti ratifikasinya.

Diminta sekali: konfirmasi kesiapan operasional atas usulan yang
sudah ada (owner utama, Ridwan backup, SLA ≤24 jam) + prosedur
resume-nya, atau koreksi persisnya. Ini konfirmasi kesiapan, bukan
vote ulang atas penunjukan operator.

## 3. Backup A100-B — scope terpisah, publish STOP

- **Publish STOP.** Tidak ada upload/purge/retention/cron/provider
  change, dan tidak ada restore produksi. Writer eksklusif tidak
  terbukti (tiga box scope Drive penuh, backend crypt tanpa
  object-lock/versioning, `preflight.md` §3.4).
- Disetujui owner secara terpisah dari deployment: koreksi
  permission-only standby terbatas + pengambilan read-only arsip
  existing untuk uji restore iso privat. Fail closed bila koreksi
  permission gagal.
- Bukti yang ada baru: patch permission fail-closed PASS iso 42/0 —
  itu bukti **intent di stub/iso, bukan bukti koreksi aktual**.
  Permission-only belum diterapkan; restore iso privat belum
  dijalankan; keduanya **belum bukti aktual**.
- Keadaan terakhir terverifikasi (probe audit100, 19 Des 13:04 WIB):
  permission dump/log 644, stage privat belum ada, arsip 07–19 Des
  lestari, parsial 19 Des 10.346 byte tanpa marker, RPO off-host
  terverifikasi tidak ada. Segar 18:43 WIB hanya cron backup 04:30 +
  sync `*/30` terkonfirmasi ada; isi/permission tidak diprobe ulang.
- Gerbang #14 tetap BLOCKED sampai: (a) koreksi permission-only
  benar-benar diterapkan dan terverifikasi, dan (b) arsip existing
  diambil read-only dan restore iso privat terbukti — masing-masing
  dalam scope sempitnya, tanpa membuka publish.

## 4. Urutan keluar (exit)

1. Selesaikan pekerjaan bounded yang sudah disetujui di lingkungan
   disposable/iso: rehearsal versi target (#6), least-privilege
   efektif (#7), receipt claims (#8), topup (#9), uji negatif +
   HTTP smoke/E2E terarah + rollback. Backup A100-B berjalan di
   scope terpisahnya (§3) dan tidak menggerbangi kandidat.
2. Kumpulkan fakta owner sekali (§2) — fakta, bukan izin live.
3. Susun satu paket bukti ringkas; review kontrol keamanan migrasi
   dan isolasi scope secara privat sebelum otorisasi staging aktual
   apa pun.
4. Minta **GO apply staging eksplisit** hanya sesudah preflight dan
   bukti regresi terverifikasi. Staging apply bukan GO produksi.
5. Produksi, pilot, merge, capture/replay, live charge, dispatch,
   release: tetap **NO-GO/OFF** sampai gerbang #5–#16 terbukti pada
   satu SHA yang sama dan ada GO owner terpisah (#17).

Tidak ada status yang dinaikkan oleh dokumen ini. Semua gerbang
BLOCKED/UNKNOWN tetap demikian sampai bukti atau fakta persisnya ada.
