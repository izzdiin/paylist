# Audit63 — ZTE BLOCKED sebelum mutasi, container job terhapus, rerun containment 44/0, HOLD sempit kaki APK B4

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD /
NO-GO — HOLD sempit hanya kaki APK B4, bukan RELEASE APPROVED.**
Audit63 menjalankan dua butir yang dapat dikerjakan dari review
re-audit audit62 dan berhenti pada butir ketiga karena syaratnya
belum terpenuhi: (1) opsi A route uji ZTE terisolasi **BLOCKED
sebelum mutasi apa pun** — aplikasi tidak dapat mengisolasi uji
tanpa efek destruktif pada antrean lama, dan mengakali guard
dilarang (§2); (2) container job exited dihapus persis satu dan
rerun terarah containment warganet hijau **44/0**, sehingga
agregat regresi menjadi **639/0 dengan provenance campuran yang
dinyatakan eksplisit** — bukan suite penuh segar (§3); (3) port
kandidat **TIDAK dijalankan** karena syarat B4 APK PASS belum
terpenuhi (§4). B4 tetap **HTTP PASS / APK BLOCKED**, D17 tetap
**NOT RUN**. Tanpa merge, port, pilot, capture, replay, fixture,
route uji, atau kirim live dalam audit63; produksi tidak diubah
pekerjaan ini dan containment B produksi kedua billing tetap
berlaku. B14 dan CAPTURE_TO_ROOM_READY tetap false. Tripay tetap
DEFERRED di luar MVP, D19 owner. Log 918/919/920 lestari.

Berkas bundle: `audit63.md` (ini), `audit63-zte.md` (pekerja 1,
probe ZTE + analisis lifecycle), `audit63-container-regresi.md`
(pekerja 2, penghapusan container + rerun containment). Artefak
lokal teredaksi: `audit63-zte-work/`, `audit63-work/` — tidak
diterbitkan.

## 1) Matriks closure final

| Butir | Status audit63 | Bukti / alasan |
|---|---|---|
| B1 env Midtrans eksplisit, checkout fail-closed; fee VA 4.440; Status API production read-only | **PASS** staging (audit62, tidak berubah) | Env production + checkout OFF terbaca SAPI web kedua staging, unit fee 13/0 kedua billing, Status API warganet settlement nyata read-only; kanal Midtrans v2New NONAKTIF di luar scope MVP |
| B2 timestamp bukan bukti beda; linkage+waktu; monoton; EXPIRED sesudah deadline | **PASS** staging (audit62) | Harness A61D 24/0 kedua billing pada kandidat beku |
| B3 retry worker terjadwal + lease atomik + env kanonis | **PASS** staging (audit62) | A61D 24/0 + harness audit60 34/0 warganet, 36/0 deV2 |
| B4 E2E terautentikasi + dedupe + regresi final | **HTTP PASS / APK BLOCKED**; regresi agregat **639/0 provenance campuran** (§3), deV2 **503/0** audit62 tidak diulang | Kaki APK BLOCKED sebelum mutasi (§2); B4 bukan PASS penuh |
| B5 instal D34 ZTE label/ekspor; D17; provenance | **PASS sebatas audit61**; D17 **NOT RUN**; provenance **FAIL → backlog** | Probe audit63 read-only (§2) |
| B6 containment B / port kandidat produksi + first-delivery | **PASS containment B kedua billing** (audit62, tetap berlaku); **port kandidat TIDAK dijalankan**; residual first-delivery **tetap terbuka** | §4; syarat port B4 APK PASS belum terpenuhi |

Satu-satunya penahan material yang tersisa adalah kaki APK B4
(BLOCKED) beserta D17 NOT RUN. FAIL lingkungan regresi audit62
(638/1) tertutup oleh penghapusan container + rerun terarah
44/0 dengan provenance §3 — bukan dengan mengklaim suite penuh
segar.

## 2) ZTE opsi A — BLOCKED sebelum mutasi apa pun

Rincian di `audit63-zte.md`. Probe read-only 15:59 WIB: prefs
**byte-identik** di kedua probe (SHA256 berkas
`69f417632bc9fd11cbbfe3830acfa42a3a5593fd00b6e22b97ea8287cc17b302`,
53.016 byte), 2 route existing aktif, antrean 3 item: evidence
hold payment poster Rp101.618 **attempts=100 utuh** dan 2
heartbeat pending **attempts 2/2, last_try 14:44 WIB** — kenaikan
attempts itu flush alami aplikasi sebelum pekerjaan ini, bukan
kirim oleh audit63. APK terpasang `com.netter.paylist` **v2.3
(versionCode 4)**, SHA256 base.apk
`bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`,
identik dengan APK sumber di laptopgrt2 dan hash audit53–62.
Hash sumber yang dianalisis lifecycle-nya: `Sender.kt`
`b70d61e261ae1c9052fb66e3d3a4270441ea4c98adbddf3220ab11be14ba3b12`,
`Store.kt`
`66e5c6e642661bc4c83770457f017bccb5313d3a8c37582919fbfd260d147a3b`,
`PaylistListenerService.kt`
`1f98523fccd9c80404c797a531d6f61a31411cafa89670784f7d113d4613336b`,
`MainActivity.kt`
`566eaa1fd6b6c469144716d7f1f9882bce7d9f1750cd8c00ffbbcfb6c86b0544`.
Kesesuaian pohon sumber ↔ APK tidak dibuktikan ulang (build
tidak dijalankan); yang terbukti APK terpasang = APK sumber di
box = hash yang selama ini diaudit.

Mengapa isolasi tidak bisa dijalankan tanpa efek destruktif,
terbukti dari kode + keadaan perangkat:

1. **Route nonaktif = item `single` dihapus.** `Sender.kt:944-945`:
   item single yang route-nya hilang atau `!route.enabled`
   dikembalikan "selesai" dan `flushSerial` menghapusnya dari
   antrean. Kedua heartbeat adalah item `single` terikat
   route[0]/route[1]; menonaktifkan kedua route lalu flush apa
   pun menghapus keduanya permanen.
2. **Flush tidak selektif dan tidak bisa dihindari.** Enqueue
   fixture dari listener memicu `triggerFlush()`, dan
   `flushSerial` memproses **seluruh** antrean otoritatif, bukan
   hanya item fixture. Tidak ada jalur
   listener→enqueue→HTTP fixture yang tidak ikut memproses
   kedua heartbeat lama.
3. **Heartbeat kedaluwarsa dibuang tanpa kirim**
   (`Sender.kt:948-956`): bucket kedua heartbeat kini berjarak
   ≥2 jendela 15 menit dari bucket berjalan, jadi flush apa pun
   membuangnya sebelum jaringan — outbound deny tidak menolong,
   dan deny jaringan hanya mengubah attempts/error sambil ikut
   memblokir endpoint uji HTTPS.
4. **Satu-satunya penyelamatan adalah mengakali guard:**
   force-stop aplikasi (membatalkan job persisted + alarm
   heartbeat + binding listener, keadaan in-flight yang tidak
   pulih persis) lalu mengedit `shared_prefs` langsung di luar
   aplikasi dan menulis kembali antrean verbatim. Itu bypass
   lifecycle yang dilarang review dan tugas ini, jadi tidak
   dilakukan.

Karena itu pekerjaan berhenti di BLOCKED **sebelum** mutasi
route, sebelum poster/fixture, sebelum outbound deny/quiesce:
tanpa mutasi route/fixture/replay/kirim live oleh audit63,
tanpa kredensial uji dibuat, tanpa endpoint staging disentuh,
B14/CAPTURE tetap false, antrean lama 918/919/920 lestari,
evidence hold attempts 100 utuh. **B4 = HTTP PASS / APK
BLOCKED, D17 NOT RUN.**

## 3) Container job terhapus + rerun containment — provenance eksplisit

Rincian di `audit63-container-regresi.md`. Container
`paylist-job-8248-6950f7` dihapus **persis satu**: ID
`e75a044fae7261f1f98b00ba4a816125cab7545a8f8aa50b00d68901bdf0c1f9`,
exited 255, quiescent dan ter-ack terbukti dari log teredaksi
yang dilestarikan sebelum hapus (inspect + log di host dan
salinan lokal). Penghapusan `docker rm <ID persis>` tanpa
force, tanpa hapus volume, tanpa prune, tanpa menghapus apa
pun selain container itu. Sesudah hapus: ID absen, tidak ada
sisa job container, fence host+container absen, container
utama tetap running ID sama, smoke root 302 / notify GET 405.

Rerun containment tak berubah (`drive-a44.sh` dari arsip suite
audit62, hash cocok manifest, assertion tidak diubah):
**44 PASS / 0 FAIL**, termasuk assertion yang kemarin gagal —
`tidak ada sisa job container` kini PASS — dan fence akhir
absen. State awal=akhir rerun, 918/919/920 lestari `logged`,
`amount=NULL`, `applied_at=NULL`, hash kandidat sama dengan
freeze audit62.

**Agregat 639/0 adalah gabungan provenance campuran, bukan
suite penuh segar audit63:** 595 dari suite penuh audit62 run 2
(d20 179 + cross 97 + x4c 132 + mt 82 + manual-a41 62 +
manual-a42 43, tidak diulang hari ini) + 44 rerun terarah
containment audit63. Kegagalan lama dilestarikan apa adanya
dan tidak ditimpa angka ini: run 1 audit62 FAIL lingkungan
(fence container kotor sisa job 8248) dan run 2 audit62
**638/1** sesudah clear. deV2 **503/0** audit62 tidak diulang
dan tidak diklaim segar.

Gap wrapper fence host-absent/container-active tetap berdiri
dan tidak ditutup diam-diam: pemulihan aman terdokumentasi di
`audit63-container-regresi.md` §4 (tahan writer, rekonsiliasi
efek tak pasti, clear-verify container dengan identitas
persis, verifikasi FENCE-ABSENT sebelum writer berikutnya;
container job exited hanya dihapus atas izin per item sesudah
bukti teredaksi dilestarikan). Gap itu **tidak kambuh** di run
final audit63; dampaknya bila kambuh adalah fail-closed
ketersediaan/beban operator, bukan integritas uang — layak
diperbaiki di wrapper pada pekerjaan tersendiri, bukan alasan
menonaktifkan fence.

## 4) Port kandidat TIDAK dijalankan; containment B tetap berlaku

Port kandidat tidak dijalankan karena syaratnya — B4 kaki APK
PASS — belum terpenuhi (§2). Containment B produksi kedua
billing (audit62) tetap berlaku apa adanya, termasuk SLA
peninjauan/pelepasan manual berbukti <=24 jam dan rollback
pause/manual. Residual **first-delivery P0 tetap terbuka**:
notify event pertama + callback tidak diubah containment B;
itu tidak tertutup B dan dinyatakan apa adanya. Produksi tidak
diubah pekerjaan audit63 ini.

## 5) Rekomendasi dan keputusan owner yang dibutuhkan

**HOLD sempit kaki APK B4 — bukan RELEASE APPROVED.** Alasan
material tunggal: B4 belum tertutup penuh karena kaki APK
listener BLOCKED secara terbukti (bukan karena belum dicoba),
D17 NOT RUN menyertainya. B1–B3 PASS staging, B6 tertutup
containment B produksi dengan residual first-delivery terbuka,
regresi agregat 639/0 provenance campuran + deV2 503/0 audit62,
B5 PASS sebatas instal/label/ekspor dengan provenance backlog
pasca-MVP yang tidak menahan rilis.

Keputusan owner yang dibutuhkan — tiga opsi ZTE, pilih satu:

1. **Perangkat/instans uji bersih terisolasi**: perangkat lain
   atau instans aplikasi bersih tanpa antrean lama, route
   hanya endpoint uji staging — kaki APK dilatih tanpa
   menyentuh antrean ZTE ini. D17 tetap NOT RUN sampai ada
   perangkatnya.
2. **Perubahan kode lifecycle via PR** (+ review independen
   sesuai MES): item `single` pada route nonaktif/hilang
   diparkir bukan dihapus, heartbeat kedaluwarsa tidak dihapus
   selama route dinonaktifkan untuk uji, dan/atau flush
   selektif per route — sesudah itu ulangi opsi A di ZTE ini.
   Ini perubahan perilaku produk, bukan sekadar uji.
3. **Terima HOLD** sempit kaki APK apa adanya.

Sesudah kaki APK hijau lewat opsi 1 atau 2, barulah port
kandidat dan RELEASE APPROVED dapat direkomendasikan; merge/
port/pilot/capture tetap butuh otorisasi owner tersendiri.
Residual first-delivery dan provenance tetap backlog terbuka
yang dinyatakan, bukan prasyarat yang disembunyikan.

Mohon **re-audit independen** atas bundle audit63 ini: periksa
matriks closure final §1, bukti BLOCKED ZTE §2 (lifecycle
`Sender.kt:944-945`, flush tidak selektif, heartbeat
kedaluwarsa, penyelamatan hanya force-stop+edit prefs =
mengakali guard), penghapusan container persis satu +
provenance regresi eksplisit §3 (639/0 = 595 suite penuh
audit62 run2 + 44 rerun terarah audit63, bukan suite penuh
segar; run1 FAIL + 638/1 run2 dilestarikan; deV2 503/0 tidak
diulang), port yang tidak dijalankan §4, dan nilai apakah
HOLD sempit kaki APK B4 memang proporsional — tanpa
menghidupkan backlog pasca-MVP sebagai prasyarat rilis.
