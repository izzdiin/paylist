# Audit63 Worker 1/3 — ZTE route uji terisolasi (B4 kaki APK): **BLOCKED**

**Tanggal:** 15 Desember 2026 ±15:58–16:00 WIB. **Dasar:** review
`a07-merge/review-7728732773.txt` bagian 1 (opsi A owner: route uji
staging terisolasi, nonaktifkan sementara 2 route lama, pulihkan
persis) dengan syarat kerasnya. **Hasil: BLOCKED — berhenti SEBELUM
mutasi route, sebelum poster/fixture, sebelum outbound deny/quiesce.**
Alasan material terbukti dari kode sumber + keadaan perangkat hidup:
aplikasi tidak bisa mengisolasi uji tanpa efek destruktif pada 2
heartbeat pending, dan syarat review secara eksplisit memerintahkan
berhenti pada keadaan itu ("If app cannot isolate without destructive
side effects, stop… rather than bypass guard"). Tidak ada route yang
diubah/dinonaktifkan, tidak ada poster dijalankan, tidak ada replay,
tidak ada kirim live oleh pekerjaan ini, B14/CAPTURE tidak disentuh
(tetap false), antrean lama 918/919/920 tidak disentuh. Status
keseluruhan tetap **PARTIAL / RELEASE HOLD sempit kaki APK B4**;
B4 tetap **HTTP PASS / APK BLOCKED**, D17 tetap **NOT RUN**.

Log mentah teredaksi: `audit63-zte-work/logs/probe1.log`
(SHA256 `a39577f248cf83eb3a6391b5bc2350a0a7123b593dea095ee092cb9b0c6d6c9d`)
dan `probe2.log`
(SHA256 `2e56b01f4755cdd8b0b83d77e0caa865ba9f0df4b5eda2d2dce9cdac8463cf5c`);
skrip probe `audit63-zte-work/probe.sh` + `probe.py` (read-only,
salinan di laptopgrt2 dihapus sesudahnya, salinan prefs sementara di
box dihapus terverifikasi di kedua probe). Secret tidak dicetak;
route/host hanya sidik hash, secret hanya panjangnya.

## 1) Keadaan perangkat (probe read-only 15:59:32 dan 15:59:49 WIB)

- ZTE 9047 (Blade V40s, serial `320326522265`) via ADB laptopgrt2:
  `device`, Android 12, airplane 0, wifi 1,
  `screen_off_timeout=15000`, `stay_on_while_plugged_in=0` (tidak
  diubah), listener `com.netter.paylist/.PaylistListenerService`
  terdaftar aktif, proses jalan (pid 13502), poster
  `com.netter.poster` terpasang, tidak ada notifikasi aktif
  poster/paylist di shade.
- APK terpasang `com.netter.paylist` v2.3 (versionCode 4, DEBUGGABLE,
  firstInstall 2026-12-08, lastUpdate 2026-12-15 12:00:08):
  SHA256 base.apk terpasang =
  `bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`,
  identik dengan APK sumber di laptopgrt2
  (`/home/warganet/paylist-a53-test/.../app-debug.apk`, 2.685.784
  byte) dan hash audit53–62. Hash sumber yang dibaca untuk analisis
  lifecycle (`mvp-p1/app/src/main/java/com/netter/paylist/`):
  `Sender.kt` `b70d61e261ae1c9052fb66e3d3a4270441ea4c98adbddf3220ab11be14ba3b12`,
  `Store.kt` `66e5c6e642661bc4c83770457f017bccb5313d3a8c37582919fbfd260d147a3b`,
  `PaylistListenerService.kt` `1f98523fccd9c80404c797a531d6f61a31411cafa89670784f7d113d4613336b`,
  `MainActivity.kt` `566eaa1fd6b6c469144716d7f1f9882bce7d9f1750cd8c00ffbbcfb6c86b0544`.
  Kesesuaian pohon sumber ↔ APK tidak dibuktikan ulang di sini
  (build tidak dijalankan); yang terbukti adalah APK terpasang =
  APK sumber di box = hash yang selama ini diaudit.
- Snapshot teredaksi prefs (byte-identik di kedua probe, SHA256
  berkas `69f417632bc9fd11cbbfe3830acfa42a3a5593fd00b6e22b97ea8287cc17b302`,
  53.016 byte): `routes` 2 item
  (SHA256 `2526731d7642e399c601309cfe02605b183c0b4daaacd0108dc1ef86c04d4b66`,
  sama dengan audit62), `queue` 3 item
  (SHA256 `fbe664e870535850ce149edd341791b114e424030afdcf63b62cd0ba544e7fb8`),
  `terminal_outcomes` 44, `log_entries` 150,
  `pending_admissions`/`volatile_admissions` tidak ada.
  - route[0] id-hash `15aca3775f52`, **enabled**, https `notify.php`,
    host-hash `985b739fa036`, secret_len 32,
    packages `[com.android.shell, com.netter.poster]`,
    keywords default 6 kata.
  - route[1] id-hash `c2597ca54f09`, **enabled**, https `notify.php`,
    host-hash `17e3ea948c0e`, secret_len 23, packages/keywords sama.
  - queue[0] `chain` payment poster Rp101.618, **evidence_hold=true**,
    quarantined, attempts=100, next=0, route_ids 2, snapshot 2,
    item sidik `4dd7c5a987c06925` (sama audit61/62),
    last_error "rute tujuan diubah sesudah enqueue".
  - queue[1] `single` heartbeat → route[0], attempts=**2**,
    last_try 2026-12-15 14:44:52 WIB, last_error
    `SocketTimeoutException: timeout`, bucket heartbeat 1997022,
    item sidik `6509f2f05a3951e4`.
  - queue[2] `single` heartbeat → route[1], attempts=**2**,
    last_try ±14:44:59 WIB, last_error `server menjawab HTTP 502`,
    bucket 1997022, item sidik `9286279709715999`.
  - `retry_heartbeat_pending=true`, request_version 679 >
    ack_version 672; job persisted `RetryJobService` ID 4101 masih
    terdaftar di JobScheduler; alarm heartbeat berikutnya
    2026-12-15 16:01:49 WIB. Sender **tidak quiesce** dan tidak bisa
    di-quiesce tanpa force-stop (lihat §2.4).
- Perubahan alami sejak audit62 (bukan pekerjaan ini): attempts kedua
  heartbeat naik 2/1 → 2/2 dengan last_try 14:44 WIB dan error
  timeout/HTTP 502 — flush alami aplikasi sudah mencoba dispatch
  heartbeat ke route existing sesudah probe audit62 14:30. Bucket
  heartbeat 1997022 kini berjarak ≥2 jendela 15 menit dari bucket
  berjalan (±1997028 pada 15:59), jadi heartbeat itu **kedaluwarsa**
  menurut aturan aplikasi sendiri.

## 2) Mengapa isolasi opsi A tidak bisa dijalankan tanpa efek destruktif

Verifikasi lifecycle yang diminta review ("verify disabling route
does not delete/rebind queue") **gagal** — menonaktifkan route
memang menghapus item pending:

1. **Route nonaktif = item `single` dihapus.** `Sender.kt:944-945`:
   item single yang route-nya hilang (`routeById == null`) atau
   `!route.enabled` dikembalikan `true` ("selesai"), dan
   `flushSerial` menghapus item selesai dari antrean. URL/secret
   kosong juga `return true`. Kedua heartbeat adalah item `single`
   yang terikat route[0]/route[1]; menonaktifkan kedua route lalu
   flush apa pun menghapus keduanya permanen (attempts/hops hilang),
   melanggar "preserve old queue… verify pending items unchanged".
2. **Flush tidak bisa selektif dan tidak bisa dihindari.**
   Enqueue fixture dari listener (`PaylistListenerService.kt:223`
   `enqueueChain`) memicu `triggerFlush()` (`Sender.kt:311/318`),
   dan `flushSerial` (`Sender.kt:606/627`) memproses **seluruh**
   antrean otoritatif, bukan hanya item fixture. `RetryJobService`
   juga `flushSync()` seluruh antrean. Tidak ada jalur
   listener→enqueue→HTTP fixture yang tidak ikut memproses kedua
   heartbeat lama.
3. **Bahkan tanpa menonaktifkan route, pending pasti berubah.**
   Heartbeat kedaluwarsa (bucket selisih ≥2) dibuang tanpa kirim
   (`Sender.kt:948-956`); bila belum kedaluwarsa, flush
   mendispatch-nya live ke endpoint produksi dan mengubah
   attempts/last_try/last_error. Outbound deny independen (airplane/
   VPN/firewall) tidak menolong: cek route-nonaktif dan kedaluwarsa
   terjadi **sebelum** jaringan, dan deny jaringan hanya mengubah
   attempts/error — pending tetap tidak utuh, dan endpoint uji
   HTTPS ikut terblokir kecuali ada pengecualian per-host yang tidak
   disediakan aplikasi/perangkat tanpa root/VPN baru.
4. **Quiesce + snapshot-restore eksternal = mengakali guard.**
   Satu-satunya cara "menyelamatkan" heartbeat adalah force-stop
   aplikasi (membatalkan job persisted 4101 + alarm heartbeat +
   binding listener — keadaan in-flight yang tidak bisa dipulihkan
   persis lewat aplikasi), mengedit `shared_prefs` langsung di luar
   aplikasi, lalu menulis kembali antrean verbatim. Itu bypass
   lifecycle yang dilarang review dan tugas ini. Selain itu sesudah
   pemulihan fungsional, `retry_heartbeat_pending` (679>672) + alarm
   heartbeat membuat flush otomatis berikutnya menghapus heartbeat
   kedaluwarsa itu — "no automatic replay on restore" tidak bisa
   diverifikasi sambil memulihkan keadaan berfungsi; membiarkan
   aplikasi berhenti berarti konfigurasi tidak pulih.
5. Evidence hold queue[0] sendiri aman dari flush (early-return
   sebelum jaringan, attempts 100 utuh sejak audit61) — yang
   destruktif khusus lifecycle item `single`/heartbeat.

Kesimpulan: syarat keras review tidak dapat dipenuhi bersamaan pada
instans aplikasi ini. Sesuai instruksi, pekerjaan **berhenti di
BLOCKED** sebelum mutasi apa pun; tidak ada guard yang diakali,
tidak ada fixture/poster, tidak ada kredensial uji dibuat, tidak ada
route uji ditambahkan, tidak ada endpoint staging disentuh oleh
pekerjaan ini.

## 3) Matriks penilaian

| Butir | Nilai | Dasar |
|---|---|---|
| Probe ZTE read-only + hash APK | **PASS** | §1; APK terpasang = sumber = `bec746a5…`, prefs byte-identik 2 probe |
| Snapshot teredaksi route/antrean/heartbeat/hold | **PASS** | §1; tanpa secret/URL penuh |
| Verifikasi disable-route tidak menghapus antrean | **FAIL (terbukti menghapus)** | `Sender.kt:944-945` + flush seluruh antrean |
| Outbound deny + quiesce sebelum mutasi | **NOT RUN** | Tidak ada mutasi; quiesce hanya via force-stop destruktif (§2.4) |
| Route uji terisolasi + fixture listener→enqueue→HTTP→ledger | **BLOCKED / NOT RUN** | §2; poster tidak dijalankan |
| Duplikat/retry fixture, tanpa mutasi nonfixture | **NOT RUN** | Mengikuti BLOCKED di atas |
| Cabut kredensial uji, pulihkan persis, pending utuh, tanpa replay restore | **NOT RUN** | Tidak ada yang diubah untuk dipulihkan; pending utuh apa adanya per probe |
| Tanpa capture/replay 918/919/920/kirim live oleh pekerjaan ini | **PASS** | Hanya probe read-only; perubahan attempts 14:44 adalah flush alami aplikasi sebelum pekerjaan ini |

## 4) Jalan keluar yang butuh keputusan owner (tidak dijalankan)

1. **Instans/perangkat uji bersih terisolasi** (saran review):
   perangkat lain atau instans aplikasi bersih tanpa antrean lama,
   route hanya endpoint uji staging — kaki APK bisa dilatih tanpa
   menyentuh antrean ZTE ini. D17 tetap NOT RUN sampai ada
   perangkatnya.
2. **Perubahan kode lifecycle** (PR + review independen sesuai MES):
   item `single` pada route nonaktif/hilang diparkir (bukan
   dihapus), heartbeat kedaluwarsa tidak dihapus selama route
   dinonaktifkan untuk uji, dan/atau flush selektif per route —
   sesudah itu opsi A bisa diulang di ZTE ini. Ini perubahan
   perilaku produk, bukan sekadar uji.
3. Menerima HOLD sempit kaki APK apa adanya.

Sampai salah satu dipilih, B4 tetap **HTTP PASS / APK BLOCKED** dan
rekomendasi tetap **HOLD sempit — bukan RELEASE APPROVED**. Port
kandidat butir 3 review mensyaratkan B4 APK PASS, jadi belum
terbuka oleh hasil ini.
