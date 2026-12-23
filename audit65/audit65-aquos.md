# Audit65 bagian A — B4 kaki APK via Sharp Aquos V di laptopgrt2: **BLOCKED sebelum mutasi (antrean tidak kosong, 2 route existing aktif)**

**Tanggal:** 15 Desember 2026, probe read-only 18:29:56 dan
18:30:11 WIB. **Dasar:** Paylist MVP HOLD sempit B4; audit64
Aquos BLOCKED tak terjangkau (`audit64.md`, `audit64-aquos.md`
dibaca aslinya); owner menyalakan Aquos dan mencolok USB ke
laptopgrt2; keputusan owner A Aquos, persetujuan port bersyarat
PR #8 7728732773. **Hasil: BLOCKED — berhenti SEBELUM mutasi apa
pun.** Aquos kini terjangkau dan listener aktif, tetapi syarat
bersih/terisolasi **gagal terbukti**: antrean berisi **4 item
pending** dan **2 route existing ENABLED** (id-hash yang sama
dengan route ZTE audit63). Sesuai instruksi tugas ("bila antrean
tidak kosong atau route produksi aktif: BERHENTI BLOCKED, jangan
mutasi apa pun"), tidak ada route uji dibuat, tidak ada
kredensial uji dibuat, tidak ada poster/fixture dijalankan,
tidak ada endpoint staging disentuh, tidak ada replay/kirim
live/charge oleh pekerjaan ini. ZTE terlihat di daftar ADB tetapi
**tidak disentuh sama sekali**. Staging tidak disentuh, log
918/919/920 lestari apa adanya. B14 dan CAPTURE_TO_ROOM_READY
tetap false. Tanpa merge/port/pilot/capture. Status keseluruhan
tetap **PARTIAL / RELEASE HOLD sempit kaki APK B4**; B4 tetap
**HTTP PASS / APK BLOCKED**, D17 tetap **NOT RUN**. Port kandidat
tetap mensyaratkan B4 APK PASS dan tidak dijalankan pekerjaan ini.

Log mentah teredaksi: `audit65-work/logs/probe1.log` (SHA256
`5360b5985aeae72296191a79da442e4d3d42787a27063eae999cd57065598eab`)
dan `probe2.log` (SHA256
`6f4dc9184df3168e20f830c76cccd48b36756827a16b1a25fca8bef49b110fb0`);
skrip probe `audit65-work/probe-aquos.sh` + `probe.py` (adaptasi
probe audit63, read-only, hanya serial diganti ke Aquos; salinan
di laptopgrt2 dan salinan prefs sementara di box dihapus
terverifikasi sesudah probe2). Secret tidak dicetak; route/host
hanya sidik hash, secret hanya panjangnya.

## 1) Bukti probe read-only (SSH laptopgrt2, ADB serial Aquos)

Jalur: `root@laptopgrt2.netter.my.id` via cloudflared, kunci
`~/.ssh/muse_bridge`, `UserKnownHostsFile` eksplisit, stdin
`/dev/null`; ADB `/opt/android-sdk/platform-tools/adb`, semua
perintah perangkat diarahkan `-s VGOLHMA041407645`.

- **Aquos terdeteksi persis seperti diharapkan:** serial
  `VGOLHMA041407645`, model `SH-C02` (`SH_C02` di daftar ADB),
  Android 9, status `device`, USB 1-1. ZTE 9047 serial
  `320326522265` juga terlihat di daftar yang sama — tidak ada
  perintah ADB apa pun ke serial ZTE.
- **Listener Paylist aktif:** `enabled_notification_listeners`
  memuat `com.netter.paylist/.PaylistListenerService`;
  `listener_connected=true` sejak 2026-12-15 18:26:06 WIB,
  proses jalan (pid 3291), poster `com.netter.poster` terpasang,
  tidak ada notifikasi aktif poster/paylist di shade. Airplane 0,
  wifi 1, `screen_off_timeout=120000`, `stay_on=0` (tidak diubah).
- **APK terpasang:** `com.netter.paylist` v2.3 (versionCode 4,
  DEBUGGABLE, firstInstall/lastUpdate 2026-12-09 17:32:42),
  SHA256 base.apk terpasang
  `5cf5e386b974168f74eea3151c79a354b18208775acd9397d42f1b26d104c78a`
  — **berbeda** dari APK sumber di box/ZTE audit63
  (`bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`,
  2.685.784 byte). Hash Aquos tidak diklaim sama dengan kandidat
  yang diaudit; kesesuaian sumber↔APK Aquos tidak dibuktikan.
- **Snapshot teredaksi prefs** (39.372 byte; `queue` dan `routes`
  byte-identik di kedua probe — `queue` SHA256
  `e644bd28ffa4bb8f1021832b8eac88d37e0e6ad2766f80c906f2e750ded5a278`,
  `routes` SHA256
  `32afcb8a1cf542a2b5b48105f49ec5b12f9f9a49027711a1d723acd6574fd59f`;
  yang berubah antarprobe hanya `log_entries` dan
  `listener_last_event_at`, aktivitas alami aplikasi):
  `terminal_outcomes` 13, `log_entries` 150,
  `pending_admissions`/`volatile_admissions` tidak ada.
  - route[0] id-hash `c2597ca54f09`, **enabled**, https
    `notify.php`, host-hash `17e3ea948c0e`, secret_len 23,
    packages `[com.android.shell, com.netter.poster]`, keywords
    default 6 kata.
  - route[1] id-hash `15aca3775f52`, **enabled**, https
    `notify.php`, host-hash `985b739fa036`, secret_len 32,
    packages/keywords sama.
  - Kedua id-hash dan host-hash **sama persis** dengan 2 route
    existing ZTE audit63 — ini route existing yang sama, bukan
    route uji staging terisolasi.
  - queue[0] `chain` payment poster Rp101.618, attempts=**81**,
    next=0, route_ids 2, snapshot 2, item sidik
    `61b124e1c9a80bd1`, last_try 2026-12-15 14:19:26 WIB,
    last_error "rute tujuan diubah sesudah enqueue".
  - queue[1] `chain` payment poster Rp100.950, attempts=**65**,
    next=1, route_ids 2, snapshot 2, item sidik
    `c83abcf99d198212`, last_try ±14:19:26 WIB, last_error sama.
  - queue[2] `single` heartbeat → route[0] (`c2597ca54f09`),
    attempts=**2**, last_try ±14:19:26 WIB, last_error
    `server menjawab HTTP 530`, bucket heartbeat 1997021, item
    sidik `e4b90fc4599d640d`.
  - queue[3] `single` heartbeat → route[1] (`15aca3775f52`),
    attempts=**2**, last_try 2026-12-15 14:19:41 WIB, last_error
    `SocketTimeoutException: timeout`, bucket 1997021, item sidik
    `b67794bd3dcb3b03`.
  - `retry_heartbeat_pending=true`, request_version 406 >
    ack_version 404; job persisted `RetryJobService` ID 4101
    terdaftar di JobScheduler; alarm `HeartbeatReceiver` tercatat
    (when 1797332251410, sudah lewat saat probe). Sender **tidak
    quiesce**.

## 2) Mengapa berhenti BLOCKED

Syarat lanjut tugas ini: hanya bila antrean kosong/terisolasi
terbukti dan tidak ada route produksi/existing aktif. Keadaan
Aquos gagal keduanya sekaligus:

1. **Antrean tidak kosong:** 4 item pending — 2 `chain` payment
   poster (Rp101.618 attempts 81; Rp100.950 attempts 65) terikat
   2 route existing, plus 2 `single` heartbeat terikat masing-
   masing route. Polanya sama dengan ZTE audit63, bahkan lebih
   banyak (di ZTE 1 chain + 2 heartbeat).
2. **Route existing aktif:** kedua route ENABLED https
   `notify.php` dengan id/host yang sama dengan route ZTE
   audit63. Flush apa pun dari enqueue fixture akan memproses
   seluruh antrean (audit63 §2: flush tidak selektif; item
   `single` pada route nonaktif/hilang dihapus permanen oleh
   lifecycle APK terpasang ini — perbaikan Sender.kt audit64
   masih PR draft #9, belum terpasang di Aquos, dan hash APK
   Aquos pun berbeda dari kandidat). Menonaktifkan route atau
   menjalankan fixture berisiko menghapus/mendispatch item lama
   dan mengubah attempts — persis yang dilarang.
3. **Sender tidak quiesce:** `retry_heartbeat_pending=true`
   (406>404), job persisted 4101, alarm heartbeat, listener
   terhubung, wifi hidup. Isolasi tanpa efek destruktif tidak
   tersedia di instans ini, sama seperti kesimpulan audit63.

Karena itu pekerjaan berhenti di BLOCKED sebelum mutasi: tidak
ada guard diakali, tidak ada route dinonaktifkan/diubah, tidak
ada outbound deny/airplane dipasang, tidak ada kredensial uji,
poster, fixture, replay, kirim live, atau charge. Perubahan
`log_entries`/`listener_last_event_at` antarprobe adalah
aktivitas alami aplikasi, bukan pekerjaan ini; `queue`/`routes`
terbukti tidak berubah antarprobe.

## 3) Matriks penilaian

| Butir | Nilai | Dasar |
|---|---|---|
| Aquos terdeteksi serial/model diharapkan | **PASS** | §1: `VGOLHMA041407645`, `SH-C02`, `device` via ADB laptopgrt2 |
| Listener Paylist aktif | **PASS** | §1: terdaftar di `enabled_notification_listeners`, `listener_connected=true`, pid jalan |
| Versi/hash APK terpasang | **PASS (tercatat, berbeda kandidat)** | §1: v2.3 vc4, `5cf5e386…` ≠ sumber/ZTE `bec746a5…` |
| Antrean kosong/terisolasi | **FAIL / BLOCKED** | §1–§2: 4 item pending terikat route existing |
| Route existing/produksi tidak aktif | **FAIL / BLOCKED** | §1–§2: 2 route ENABLED, id/host sama route ZTE audit63 |
| Route uji staging fixture terisolasi + outbound deny | **NOT RUN** | Berhenti sebelum mutasi sesuai instruksi |
| E2E listener→enqueue→HTTP terautentikasi→matching/ledger | **BLOCKED / NOT RUN** | Poster/fixture tidak dijalankan |
| Duplikat/retry idempoten; auth negatif | **NOT RUN** | Mengikuti BLOCKED |
| Cabut kredensial uji, pulihkan konfigurasi persis | **NOT RUN** | Tidak ada yang diubah untuk dipulihkan |
| Tanpa sentuh ZTE; 918/919/920 lestari; tanpa replay/kirim live/charge | **PASS (tanpa sentuh)** | Hanya probe read-only serial Aquos; staging tidak disentuh |
| Tanpa merge/port/pilot/capture; B14/CAPTURE false | **PASS** | Port tetap mensyaratkan B4 APK PASS yang belum terpenuhi |

## 4) Yang dibutuhkan untuk membuka BLOCKED

Aquos ternyata **bukan instans bersih**: antrean dan route-nya
sama kotornya dengan ZTE. Jalan keluar butuh keputusan owner,
tidak dijalankan pekerjaan ini:

1. **Perangkat/instans uji bersih sungguhan** tanpa antrean lama
   dan tanpa route existing (mis. instans aplikasi baru yang
   belum pernah dikonfigurasi route), lalu ulangi urutan persis
   dari probe read-only.
2. **Bersihkan Aquos atas keputusan owner eksplisit** (mis.
   rekonsiliasi/hapus antrean lama dan route existing oleh owner
   lewat aplikasi), sesudah itu probe ulang membuktikan antrean
   kosong sebelum route uji dipasang. Pekerjaan ini tidak
   menghapus apa pun tanpa izin spesifik itu.
3. **Merge + pasang APK lifecycle audit64 (PR draft #9)** atas
   keputusan owner tersendiri, lalu nilai ulang isolasi opsi A —
   tetap butuh review independen dan tidak otomatis membuka uji
   selama antrean lama belum direkonsiliasi.

Sampai salah satu terpenuhi, rekomendasi tetap **HOLD sempit
kaki APK B4 — bukan RELEASE APPROVED**; port kandidat tetap
mensyaratkan B4 APK PASS.
