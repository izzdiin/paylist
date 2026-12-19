# Audit58 — temporal fallback `received_at` dihapus + callback binding checkout immutable/600 detik dihapus + D36 merchant opaque/snapshot immutable + fence moneter luas + regresi MT/Docker + containment B tertulis (staging saja)

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Staging saja: deV2 (stbjkt, container `deV2` :4600) dan warganet
staging (laptopgrt2, container `warganet-staging` :3110).
Produksi tidak disentuh pekerjaan audit58: tidak diakses, tidak
di-patch, tidak di-replay, tanpa kirim live, tanpa secret di
bundle ini. Persetujuan pekerjaan staging ini **bukan** izin
merge, pilot, capture, atau deploy produksi; tidak ada temuan
dinyatakan CLOSED. Log 918/919/920 kedua billing dilestarikan
`logged`, `applied_at` NULL, amount NULL; antrean akhir warganet
effect 0/alert 38, deV2 effect 0/alert 42; fixture sintetis
dibersihkan (sisa binding fixture append-only dicatat §1).
B14/CAPTURE_TO_ROOM_READY tetap false. Rincian:
`audit58-p0.md`, `audit58-d36-fence.md`,
`audit58-regresi-docker.md`, `audit58-containment-b.md`; berkas
final di `files/` (sumber staging kedua billing + harness/
migrasi/patch). Acuan: audit ChatGPT PR #8 `7716184073`.

## 1) P0 temporal + callback — fallback `received_at` dan 600 detik dihapus, binding checkout immutable

**Temporal:** `received_at` tidak pernah lagi menjadi waktu
event; hanya batas atas kewarasan. Waktu event tepercaya hanya
`notif_time` naif `Y-m-d H:i:s` (Asia/Jakarta) atau ISO
ber-offset eksplisit yang dikonversi dari offsetnya sendiri.
`notif_time` kosong, invalid, masa depan terhadap
`received_at`, atau `received_at` invalid → karantina temporal,
nol kredit otomatis, lepas hanya force-match/manual-release
berbukti operator. Satu-satunya pengecualian: binding invoice
provider immutable saat checkout (`origin='checkout'`,
`provider_ref = receipt_ref` log, target sama, nominal persis,
`currency='IDR'`; lahir kandidat dan generasi alokasi wajib
sebelum binding dibuat; tabel/kolom binding tidak tersedia =
tidak ada pengecualian, fail-closed). Klasifikasi audit57
dipertahankan: lahir/generasi sesudah event = postdated; detik
sama/date-only tanpa bukti generasi = uncertain; generasi
hilang/tidak cocok = uncertain; kandidat uncertain nominal
sama mengkarantina pencocokan; binding matched lama tidak
di-rebind otomatis. Konsekuensi jujur: mayoritas log QRIS
staging tidak punya `notif_time` (deV2 1628/1781 kosong,
warganet 2994/3105 kosong saat probe awal) — pembayaran QRIS
tanpa `notif_time` dan tanpa binding provider kini masuk
karantina operator. Fail-closed sesuai auditor, tetapi beban
operator nyata dan wajib masuk keputusan sebelum port produksi.

**Callback:** migrasi staging idempoten kolom `origin` dan
`merchant_account` pada tabel callback allocations kedua
billing (0 baris saat migrasi). Binding dibuat saat checkout,
bukan callback pertama: duplikat persis idempoten; duplikat
beda target/pelanggan/dasar/nominal/mata uang/akun = conflict;
baris lama origin bukan checkout tidak dapat diangkat menjadi
binding checkout; karantina callback pertama tidak mengangkat
dirinya menjadi binding. Exact-check settlement: wajib binding
checkout; target dan dasar sama; mata uang binding IDR; akun
merchant terkonfigurasi non-kosong dan sama akun kunci
signature; field merchant callback bila dinyatakan wajib sama;
Midtrans currency wajib dinyatakan IDR; nominal bilangan bulat
rupiah dan persis salah satu dari `amount_expected` binding,
aritmetika provider persis Tripay
(`amount_received = total_amount - total_fee`,
`total_amount - fee_customer = amount_expected`,
`amount_received <= amount_expected`), atau gross-up fee QRIS
persis `ceil(expected / 0.993)` hanya qris/gopay/shopeepay.
Rentang lebar dasar..harapan+10.000 audit57 dihapus dari
settlement. `paid_at` bersignature masa depan atau sebelum
binding checkout = karantina. **600 detik dihapus sebagai
bukti uang berbeda:** klaim spent nominal sama milik target
lain, berapa pun umurnya, mengkarantina kecuali `paid_at`
provider tepercaya terbukti sesudah klaim lama dibuat; tanpa
`paid_at` atau `paid_at` sebelum/sama klaim, dugaan uang sama
tetap karantina walau klaim berumur >600 detik. Klaim target
sama tetap idempoten.

Checkout terwire binding: deV2 `bayar.php` dan
`member/payment.php` (Midtrans; POST divalidasi terhadap
proforma server; binding sebelum Snap token; gagal/konflik =
HTTP 409 tanpa token) dan warganet `payment/checkout.php`
(Midtrans; binding sebelum Snap token; konflik = checkout
ditahan fail-closed). **Belum terwire:** channel Tripay legacy
kedua billing (deV2 `payment/alfa.php`, `bca.php`, `bni.php`,
`bri.php`, `dana.php`, `indo.php`, `qris.php`,
`tripay_generate-3bank.php`, `tripay_generate-3bank-wa.php`;
warganet `payment/alfa.php`, `bca.php`, `bni.php`, `bri.php`,
`dana.php`, `indo.php`, `qris.php`, `transaksi.php`,
`transaksi_dana.php`) — banyak mengambil amount/ref dari GET
tanpa validasi server memadai; callback Tripay dari jalur itu
kini karantina fail-closed, bukan settle diam-diam. Jangan
klaim semua checkout provider sudah terikat.

**EXPIRED: kebijakan tetap pending owner.** Tidak diputuskan
di sini. Eligibility D36 audit57 dipertahankan apa adanya di
staging (UNPAID/PENDING eligible; EXPIRED hanya berkode,
`expired_at` UTC valid, belum retired, dalam retensi D36) dan
diuji sebagai perilaku staging saat ini dengan label eksplisit
pending owner.

Harness: **deV2 34 PASS / 0 FAIL, warganet 35 PASS / 0 FAIL**
(temporal kosong/invalid/masa depan karantina + force-match
berbukti tepat sekali; offset `+07:00` postdated karantina,
`Z` settle sah; kosong + binding checkout persis settle,
binding target lain tidak menyelamatkan; alloc-lahir nyata
alokator settle tepat sekali; release/reissue nominal sama:
event sebelum kandidat baru lahir karantina, delayed tanpa
`notif_time` karantina; callback tanpa binding karantina,
+10.000 karantina lalu persis settle + duplikat tanpa kredit
kedua, +1/USD/currency hilang/merchant beda/akun kosong/akun
binding beda semua karantina lalu callback benar settle,
referensi berubah karantina, klaim lama 7200 detik:
`paid_at` sebelum klaim karantina dan sesudah klaim settle
tepat sekali, gross-up +1 karantina lalu persis settle,
EXPIRED eligible D36 settle sebagai perilaku staging pending
owner). Callback warganet lewat handler asli (Midtrans
subprocess stub SDK Notification karena DNS container mati,
signature tetap diverifikasi handler; Tripay HTTP asli lokal).
Run gagal awal dicatat jujur di bukti, tanpa melemahkan
assertion keamanan. Alloc-lahir: deny-list meta disegarkan
sesaat hanya untuk harness lalu `synced_at` dipulihkan persis
— bukan sinkronisasi deny-list produksi.

**Immutability DB:** trigger kedua billing (ledger generasi
append-only, binding tidak dapat dihapus, settled tidak
berubah, account/provider/ref/hash/origin/currency/
merchant_account/created_at immutable, target/pelanggan/base/
expected hanya diisi dari NULL): **11 PASS / 0 FAIL kedua
billing**. Residue: 1 baris binding fixture `A58-IMMUT-*` per
billing tertinggal append-only; keadaan akhir callback
allocations 1 baris `quarantined` per billing. **Residual
privilege jujur:** user aplikasi staging memegang ALL
PRIVILEGES termasuk DROP TRIGGER/ALTER/DROP — trigger adalah
penghalang jalur aplikasi/kode, bukan batas privilege sejati.
Jangan klaim immutability privilege DB tertutup.

Residual §1: QRIS tanpa `notif_time`/binding → karantina
operator (mayoritas log staging); checkout Tripay legacy belum
terwire; jendela 600 detik manual claim masih ada (keputusan
owner lama di luar scope callback); fee kanal selain gross-up
QRIS/aritmetika Tripay dapat karantina sampai jadwal fee exact
dikonfigurasi; `paid_at` hilang + klaim lama = karantina;
privilege DB belum terpisah; kebijakan EXPIRED pending owner;
port produksi belum aman, butuh otorisasi terpisah.

## 2) D36 merchant opaque + snapshot immutable, 4 tabrakan, 158 klaim, fence moneter luas

**Merchant registry opaque:** `paylist_merchant_registry`
dengan `merchant_id` `mid_<32 hex acak>` opaque sekali dibuat
tidak berubah (trigger menolak ubah
`merchant_id`/`name_hash`/`is_default`; rename hanya
`display_name`); kunci identitas `name_hash` = SHA-256 nama
persis sesudah trim, case dipertahankan, panjang penuh
di-hash (tanpa truncasi 191, tanpa kolasi case-insensitive;
nama >512 char ditolak, tidak dipotong). Sentinel default
eksplisit `__default__` untuk merchant kosong/null, terbedakan
dari merchant yang benar-benar bernama `default` (ID opaque
sendiri); `set_retention('')` ditolak; semantik lama
`set_retention('default')` berubah sengaja menjadi merchant
literal bernama default. Konfigurasi retensi berkunci primer
`merchant_id` biner; backfill baris `default` lama → sentinel
30 hari, baris fixture audit56 → ID opaque provenance
`observed-migration-a58` 30 hari, kedua billing. **Snapshot
immutable** `merchant_id_snapshot` (+ waktu + sumber) pada
invoice, ditulis pertama-menang saat alokasi, transisi EXPIRED
kanonis, atau snapshot operator; trigger menolak perubahan
snapshot terisi; eligibilitas/held/retire membaca snapshot
saja — rename sesudah snapshot tidak berpengaruh. Backfill
snapshot baris berkode UNPAID/PENDING/EXPIRED: warganet 41,
deV2 80, sumber `observed-migration-a58` (teramati saat
migrasi, bukan klaim merchant historis). Baris berkode baru
yang masuk melewati alokator/transisi fail-closed sampai
snapshot operator; fixture regresi insert-EXPIRED-langsung
wajib memanggil snapshot helper.

Harness: **warganet 44 PASS / 0 FAIL, deV2 44 PASS / 0 FAIL**
(sentinel vs literal `default`; kosong/>512 ditolak;
case-variant dan nama 210+ char beda ekor ID berbeda; resolve
stabil; rename invoice tidak menghidupkan/memensiunkan;
ubah snapshot ditolak DB; rename registry mempertahankan
ID+retensi; tanpa snapshot fail-closed lalu eligible sesudah
snapshot operator; `mark_expired` mensnapshot; resolve nama
sama ×4 konkuren → satu ID; config-vs-retire konkuren keadaan
koheren tepat satu; deV2 kode tersimpan konkuren config →
kode sama + snapshot + config terpasang). Sepuluh FAIL
merchant-key audit57 (5 per billing) tertutup di staging oleh
desain ini. **Allocate-lahir NOT RUN kedua billing:** deny-list
basi (warganet 203.426 detik, deV2 311.999 detik, batas
86.400) — percobaan alokasi konkuren gagal fail-closed tanpa
kode/snapshot parsial, tetapi itu bukan bukti lomba alokasi
lahir; perlu sinkronisasi deny-list terotorisasi owner dulu.

**Empat tabrakan fixture historis — rekonsiliasi individual:**
classifier read-only 15 Des: warganet applied 69, grup
identitas 65, tabrakan tepat 4 yang sama (log 2946→2947,
2948→2949, 3049→3050, 3052→3053; fingerprint+notif_time
identik, tanpa receipt_ref, dua target PAID berbeda, dua
ledger pemasukan, klaim hanya pemenang pertama, namespace
fixture `999999005`); deV2 applied 73, grup 73, tabrakan 0.
Ledger dilestarikan apa adanya. **Tidak dinyatakan duplikat
nyata:** tanpa bukti independen kredit kedua bisa saja
pembayaran sah kedua. Rekonsiliasi tertulis per baris di
bukti: kredit tanpa klaim ditahan sebagai temuan operator;
jangan backfill klaim kedua, jangan hapus ledger; tutup hanya
bila bukti independen menunjukkan dua pembayaran atau
duplikat, per baris bukan borongan. Port produksi wajib
classifier ini sebagai preflight dan berhenti pada tabrakan
(tanpa INSERT IGNORE).

**158 klaim terhapus — menunggu owner:** purge orphan audit56
menghapus 109 klaim event warganet + 49 deV2 = 158 klaim tanpa
digest per baris yang disimpan sebelum penghapusan; provenance
per baris bahwa ke-158 klaim itu fixture **FAIL dan tidak
terpulihkan dari bukti yang tersisa**. Bila sebagian bukan
fixture, event yang sama dapat settle lagi atas target baru;
mitigasi berjalan klaim durable baru + karantina spent, bukan
pemulihan klaim lama. **Investigasi backup tidak terotorisasi
dan tidak dilakukan** — tidak ada backup dibuka, dicari,
diterima, atau dipulihkan diam-diam. Menunggu keputusan owner
eksplisit: (a) otorisasi investigasi backup read-only (sumber
+ jendela waktu disebut owner), (b) terima FAIL provenance
tertulis sebagai residual, atau (c) rekonstruksi dari bukti
independen lain yang owner tunjuk. Cleanup ke depan manifest
saja (namespace harness berprovenance, allowlist, digest per
baris cocok persis, satu transaksi; log 918/919/920 dan klaim
`event-backfill` tidak pernah di-purge), teruji mode verify:
3 REFUSED, exit 2.

**Fence moneter luas:** 55 trigger `trg_a58%` per billing
(termasuk snapshot/registry immutable), di atas 4 trigger
audit57. Bila `min_writer_version>=2` dan sesi tidak menyetel
`@paylist_writer_version` ≥ min, DB menolak `FENCED-ROLLBACK`
untuk INSERT/UPDATE/DELETE pemasukan (+hotspot warganet),
saldo/deposit/history, klaim event/spent/receipt, generasi
alokasi, callback allocations, tombstone, retention config,
merchant registry; INSERT/DELETE invoice dan UPDATE kolom
moneter invoice; log notifikasi matched/applied; pelanggan
masa/poin/status/tagihan dan DELETE; INSERT/DELETE baris
fence dan menurunkan `min_writer_version` tanpa sesi ≥ min
lama. Teruji: fence min=2 sesaat, 22 bentuk tulisan writer
lama semua ditolak, state utuh; writer generasi 2 lolos;
fence dipulihkan min=1. Batasan jujur: writer lama diuji pada
predikat SQL persisnya, bukan berkas apply lama utuh; pada
min=1 trigger fence tidak aktif. **Session version bukan
security boundary — terbukti:** sesi yang sama menyetel
`@paylist_writer_version=2` lalu INSERT pemasukan lolos.
Batas nyata butuh pemisahan privilege DB — **NOT RUN**,
keputusan + jendela owner. **Aktivasi steady-state min=2
NOT RUN:** inventaris penulis moneter warganet 48 berkas hanya
5 menyetel writer version, deV2 37 berkas hanya 3; mengaktifkan
min=2 sekarang menolak penulis sah yang belum generasi 2.
Syarat: inventaris per berkas ditutup, uji manual/checkout/
cron terautentikasi pada min=2 di staging, keputusan owner per
billing.

## 3) Regresi MT + desain Docker + rekonsiliasi notify/egress

**MT deV2 95/5 audit57 — akar terbukti: fake MikroTik
idle-stop 60 detik.** Fase t7 tidak menyentuh MikroTik, jadi
jeda koneksi MT terakhir t6b ke flush t8 menentukan hidup/mati
fake (audit57 run-1 jeda 62 detik → sent=0; rerun 52 detik →
sent=2). Reproduksi terkendali audit58 (salinan drive audit57
+ `sleep 65` sebelum t8, assertion tidak diubah): **95 PASS /
5 FAIL persis**, FAIL yang sama persis, probe sesudah jeda
`FAKE-DOWN`. Cacat harness (umur fake), bukan kandidat;
perilaku produk saat router tak terjangkau adalah requeue
fail-closed yang benar. Perbaikan di salinan suite audit58:
drive memeriksa fake dan menyalakannya ulang bila idle-stop;
usulan permanen idle-stop ≥300 detik atau keepalive + cek
`FAKE-UP` sebelum setiap fase MT.

**Full frozen run kandidat audit58** (pin SHA diperbarui ke
kandidat kini; hash awal = akhir; run antara diklasifikasi
jujur di bukti: pin basi abort, kaskade cleanup generasi
append-only 427/49, adaptasi fixture tanpa mengubah assertion
— DELETE generasi fixture try/catch, `notif_time` fixture
≤ `received_at`, update waktu kandidat lama dihapus; run wg
623/16 lalu 638/1, deV2 502/1, rerun d20 bersih): final
gabungan run penuh + rerun d20, dinyatakan terbuka bukan satu
run tunggal — **warganet 639 PASS / 0 FAIL** (d20 179, cross
97, x4c 132, mt 82, manual-a41 62, manual-a42 43, containment
44), **deV2 503 PASS / 0 FAIL** (d20 170, x4c 108, mt 100,
manual-a41 70, manual-a42 11, containment 44). Smoke root 302,
notify GET 405, fence web 403, flush langsung `FENCE-REFUSED`;
per-row nonfixture identik awal–akhir; tidak ada sisa job.

**D34 PASS** (unit Android 43/0, hash source sama audit53;
uji perangkat/UI tetap NOT RUN). **D35 PASS read-only**
(alert disabled=1, antrean 38 utuh, guard NO-OP hadir).
**D17 response-loss NOT RUN.** E2E manual terautentikasi sesi
PASS di dalam suite; **E2E login HTTP kredensial pengguna uji
+ notify ber-secret NOT RUN** — tidak ada kredensial/secret
uji tersedia dan secret tidak boleh ditebak/dibypass.

**Desain network staging (simulasi, tanpa mutasi):**
inventaris stbjkt `html_default` 172.20.0.0/16 campuran
produksi + staging; db-iso .5 runtime tidak terpin IPAM.
Simulasi semua permutasi urutan start: desain sekarang pin
deV2 ter-reservasi 0/720 produksi kena .4 tetapi 576/720
db-iso bukan .5; reservasi lepas saat daemon restart (insiden
15 Des) **576/720 (80%)** produksi kena IP egress .4 dan
576/720 db-iso bergeser; usulan subnet khusus + IP statis
semua endpoint staging **0/5040** keduanya. Desain sekarang
bukan sial sekali: mayoritas urutan restart mengulang insiden.
Usulan (eksekusi menunggu otorisasi owner terpisah): network
staging khusus `paylist-staging` **172.30.0.0/24** gateway
172.30.0.1 nonoverlap terverifikasi simulasi; IPAM statis
deV2 172.30.0.4, db-iso 172.30.0.5, sink 172.30.0.250;
firewall egress dipindah sumber 172.30.0.4/32 isi rantai sama
persis, aturan lama dicabut hanya sesudah pindah terverifikasi;
admisi identitas fail-closed (container/network ID terpin, IP
persis, label compose persis, db-iso/sink ID+IP persis, aturan
egress persis + marker segar terikat ID); urutan restart
prearm deny, produksi kembali sendiri, staging hanya lewat
admisi; migrasi jendela pemeliharaan dengan backup `.bak`
compose di luar webroot + smoke produksi sebelum/sesudah +
rollback compose lama. Uji restart daemon sungguhan **NOT
RUN**, butuh perintah owner eksplisit terpisah. Tidak ada
langkah migrasi dijalankan pekerjaan ini.

**Notify 400 vs 401 — sebab terbukti:** urutan validasi
method 405 → ukuran body 400 → parse JSON 400 `bad_json` →
secret 401 `unauthorized` → type 400. POST tanpa body/bukan
JSON = **400 `bad_json`** kedua billing; POST `{}` tanpa
secret = **401 `unauthorized`** kedua billing. Smoke
pasca-restart 15 Des yang mencatat 400 adalah POST tanpa body
JSON; smoke audit50–56 yang mencatat 401 adalah POST `{}`
tanpa secret. Keduanya benar untuk request-nya; tidak ada
regresi autentikasi. Rekomendasi smoke baku selalu `POST {}`
dan catat body-nya.

**Egress 15 vs 17 — rekonsiliasi:** rantai FWD 8 + IN 4 + 3
lompatan = **15 aturan bertanda** `dev2-egress-a49`; angka 17
audit52 adalah hitungan case-insensitive yang ikut menghitung
2 baris deklarasi rantai. Terukur live bertanda persis 15,
case-insensitive 17. Tidak ada aturan hilang/bertambah; angka
baku berikutnya 15 aturan bertanda. Bukti dari dalam deV2:
negatif 1.1.1.1:443, v2New produksi, gateway WA, router semua
REJECT; positif sink TCP 80/443/465/587/53 OPEN, DNS nama
ter-pin dijawab sink dan nama tak diizinkan rcode=3, log sink
sumber persis `dari=172.20.0.4`; positif DB .5:3306 dan
gateway :3307 OPEN. Usulan endpoint identitas terautentikasi
di sink belum dieksekusi.

## 4) Containment B produksi — lengkap tertulis, menunggu otorisasi owner, tidak dieksekusi

Dokumen rencana saja; **tidak ada akses, inspeksi, atau ubahan
produksi**. Risiko: produksi kedua billing belum punya klaim
per-event durable, binding event-ke-tagihan immutable, dan
eligibilitas waktu-lahir kandidat (retarget R1 event `logged`
lama melunasi tagihan baru; R2 dua pemasukan atas satu uang).
Isi B kedua billing: semua jalur rematch berhenti melunasi
otomatis, hasil yang semula settle dikarantina terlihat
operator, pelepasan hanya manual per event berbukti independen
(referensi provider/struk nominal persis + waktu masuk akal +
identitas tujuan, aktor tercatat, tepat satu kredit); notify
event pertama, callback provider, dan manual tunai tidak
diubah; tanpa hapus bukti, tanpa perubahan skema. Gerbang di
titik bersama fungsi rematch (duplikat notify, hook kode
lahir, rematch operator, force match berbukti, sweep/cron bila
ada), fail-closed. **Residual yang B tidak menutup: first
delivery tertunda tetap rentan** — mitigasi interim daftar
periksa harian + jangan buat tagihan bernominal sama dengan
event `logged` lama belum diputuskan; penutupan struktural
hanya port P0 penuh opsi C. SLA usulan antrean ditinjau ≥1×
per hari kerja, pelepasan ≤1 hari kerja sejak bukti lengkap.
Langkah eksekusi per billing sesudah otorisasi: preflight
read-only, uji staging patch sama persis, backup `.bak` luar
webroot, deploy jam sepi satu billing, laporan per billing;
rollback berkas `.bak` hanya bila B memblokir jalur utama.
Diminta owner: setujui/tolak B per billing + jendela, SLA,
mitigasi first delivery + jadwal port C, atau nyatakan risiko
diterima tertulis. Tanpa keputusan itu tidak ada eksekusi.

## NOT RUN / residual

- Allocate-lahir + config-vs-allocate-lahir (deny-list basi),
  aktivasi fence steady-state min=2, pemisahan privilege DB,
  investigasi backup 158 klaim, D17 response-loss, E2E login
  HTTP + notify ber-secret, uji perangkat/UI Android, uji
  restart daemon desain baru, migrasi network staging,
  containment B produksi, wiring checkout Tripay legacy,
  rotasi Tripay: **NOT RUN**. D19 owner. B14/CAPTURE false.
- Beban operator karantina temporal/callback (mayoritas QRIS
  tanpa `notif_time`), 4 tabrakan rekonsiliasi individual,
  provenance 158 klaim FAIL, first delivery tertunda di luar
  containment B, exhaustion tombstone jangka panjang: residual
  §1–4.
- Merge/pilot/capture/deploy produksi/replay/kirim live:
  tidak diotorisasi, tidak dilakukan.

## Residual keputusan owner (diminta)

1. **Containment B per billing** (v2New + warganet, boleh beda
   keputusan) + jendela eksekusi + SLA, mitigasi first
   delivery, jadwal port P0 penuh opsi C, atau risiko diterima
   tertulis tanpa containment.
2. **Kebijakan EXPIRED callback** (eligibility D36 staging
   dipertahankan, keputusan owner belum ada) dan beban operator
   karantina QRIS tanpa `notif_time`/binding sebelum port.
3. **158 klaim:** otorisasi investigasi backup read-only
   (sumber + jendela disebut owner), terima FAIL tertulis, atau
   rekonstruksi bukti independen; 4 tabrakan rekonsiliasi
   operator per baris berbukti independen.
4. **Fence min=2 + privilege DB:** tutup inventaris penulis
   generasi 2, uji manual/checkout/cron pada min=2, lalu
   keputusan aktivasi per billing; pemisahan privilege sebagai
   boundary nyata.
5. **Desain/migrasi network staging 172.30.0.0/24** + admisi
   identitas, dan uji restart daemon terpisah atas perintah
   eksplisit.
6. Sinkronisasi deny-list terotorisasi agar allocate-lahir
   bisa diuji; wiring checkout Tripay legacy + validasi server
   sebelum port; GO/NO-GO.

## Permintaan re-audit

Mohon **re-audit independen terarah** atas bundle ini: temporal
fallback `received_at` dihapus + binding checkout immutable +
callback 600 detik dihapus (harness 34/0 + 35/0, immutability
11/0×2, EXPIRED pending owner, Tripay legacy belum terwire,
beban operator); D36 merchant registry opaque + snapshot
immutable (44/0×2, allocate-lahir NOT RUN), 4 tabrakan
rekonsiliasi individual, 158 klaim investigasi backup menunggu
owner, fence 55 trigger + min=2 steady-state NOT RUN + session
version bukan boundary; regresi MT 95/5 akar fake idle-stop
60 detik reproduksi persis, frozen 639/0 + 503/0, D34 43/0,
D35 PASS, D17 NOT RUN, desain subnet 172.30.0.0/24 simulasi
0/5040 vs sekarang 576/720, notify 400=`bad_json` 401=secret,
egress 15 bertanda vs 17 hitung deklarasi; containment B
lengkap kedua billing menunggu otorisasi owner, tidak
dieksekusi. Status tetap **PARTIAL / RELEASE HOLD** sampai
re-audit dan keputusan owner di atas; bundle ini **bukan** izin
merge, pilot, capture, atau deploy produksi.
