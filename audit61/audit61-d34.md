# Audit61 B5 — D34: instal APK pada ZTE, preserve queue, label + ekspor teredaksi

**Tanggal:** 15 Desember 2026 ±11:58–12:05 WIB. **Keputusan owner:** butir 11
relay `7719960275` — instal APK D34 pada ZTE khusus uji, preserve queue,
label/ekspor teredaksi, D17 NOT RUN, tanpa replay/live. Tanpa unhold, hapus,
rebind, replay, atau kirim live. `screen_off_timeout=15000` dan
`stay_on_while_plugged_in=0` tidak diubah (terverifikasi sebelum dan sesudah).
Log mentah: `audit61-d34-work/logs/`; skrip: `audit61-d34-work/`.

## 1) Preflight (sebelum instal)

- Perangkat: adb di laptopgrt2, satu device berstatus `device`, model
  `ZTE_9047` (Android 12), layar Asleep. Aplikasi terpasang
  `com.netter.paylist` versionName 2.3 / versionCode 4, DEBUGGABLE,
  firstInstall 2026-12-08, lastUpdate 2026-12-10 23:17, proses jalan.
- APK `/home/warganet/paylist-a53-test/app/build/outputs/apk/debug/app-debug.apk`:
  SHA256 `bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`,
  2.685.784 byte — cocok persis dengan yang diperintahkan dan audit53–61.
  Hash diverifikasi ulang di dalam skrip instal; ketidakcocokan membatalkan
  instal (tidak terjadi).
- Antrean perangkat (dibaca via `run-as`, diringkas teredaksi di box; secret,
  title/text, label device, URL/nama rute tidak dicetak): `queue` 1 item,
  `kind=chain`, `evidence_hold=true`, `attempts=100`, `next=0`, payload
  Rp101.618 dari `com.netter.poster`, `notif_time` 2026-12-09T11:55:31.228Z,
  sidik item `4dd7c5a987c06925`, sidik antrean `e165e1e437b67e83`.
  Tidak ada item non-hold, `pending_admissions`/`volatile_admissions` tidak
  ada; `routes` 2, `log_entries` 150, `terminal_outcomes` 44.
  Karena satu-satunya item adalah evidence hold, instal tidak membuka jalur
  replay item biasa.
- Server 918/919/920 kedua billing staging: `logged`, `applied_at` NULL,
  `amount`/`spent_of_log_id` NULL. Hash baris penuh warganet
  `d06e75de5c05f8dc4a9d8262cd62ee0c16084fc5c7ac2c318fa425b6ad8bceed`
  (total `paylist_log` 3106), deV2
  `2a87e48a9f543cd13e8c7cbc187237457325b904e5cf8d091f14aa8e8641d36f`
  (total `qris_notif_log` 1781).

## 2) Instal

- `adb install -r` (preserve data): **Success**, rc=0, ±12:00:08 WIB.
  versionName/versionCode tetap 2.3/4, firstInstall tetap 2026-12-08,
  lastUpdate menjadi 2026-12-15 12:00:08.
- Segera sesudah instal, file `shared_prefs/paylist.xml` **byte-identik**
  dengan sebelum instal (SHA256 `30d4f27a…` di kedua sisi): queue, routes,
  log, dan terminal tidak berubah oleh instal. Proses app belum jalan lagi
  pada cek +5 detik.

## 3) UI sesudah instal (dump uiautomator, layar dibangunkan sesaat per langkah)

Dialog sistem "safe charging mode" menutupi layar pertama; ditutup lewat
tombol OK-nya. Sesudah itu:

- Beranda: "Antrean pengiriman: 1 item tertahan", ringkasan Karantina 1,
  "Pindai ulang terakhir: 12:01 — 0 notifikasi rute aktif (<24 jam),
  0 diantrekan ulang" — listener tersambung ulang tanpa mengantrekan ulang
  apa pun. Kegagalan heartbeat terakhir yang tampil bertanggal 03:31
  (sebelum pekerjaan ini).
- Tab Karantina (16 hasil filter): kartu Rp101.618 berbadge **EVIDENCE HOLD**
  dengan teks "Evidence hold — tertahan permanen, rekonsiliasi manual •
  attempts 100". Label permanen terbukti di perangkat. Tidak ada item
  karantina transien di perangkat, jadi label transien tidak teramati di
  sini (tetap terbukti unit 43/0 audit53).
- Kartu di-expand: detail hold tampil, tidak ada tombol kirim
  ulang/rematch/unhold/hapus pada kartu hold; tombol
  **"SALIN EKSPOR BUKTI TEREDAKSI"** ada dan diklik dua kali tanpa crash dan
  tanpa perubahan UI/antrean. Isi clipboard **NOT RUN**: `dumpsys clipboard`
  mengembalikan 0 byte di perangkat ini dan toast tidak tertangkap dump,
  jadi isi ekspor di perangkat tidak dibaca; allowlist ekspor tetap terbukti
  unit audit53, bukan dari clipboard perangkat ini.

## 4) Verifikasi akhir

- Prefs sesudah UI/rescan: `queue` **identik** (sidik `e165e1e437b67e83`,
  item `4dd7c5a987c06925`, attempts tetap 100), `routes` identik,
  `terminal_outcomes` identik (44). Yang berubah hanya penanda
  `listener_connected_at`/elapsed, `last_rescan`, dan isi `log_entries`
  (tetap 150) — akibat listener tersambung ulang dan rescan 0 notifikasi.
- 918/919/920 kedua billing identik dengan sebelum instal (status, hash
  baris penuh, dan total log 3106/1781 tidak berubah): tidak ada replay,
  tidak ada kiriman baru yang mendarat di log staging selama pekerjaan ini.
- Settings layar tetap `screen_off_timeout=15000`,
  `stay_on_while_plugged_in=0`.
- Salinan sementara prefs/clipboard/dump UI di laptopgrt2, `/sdcard`
  perangkat, dan probe di container dihapus sesudah verifikasi; yang
  tertinggal hanya skrip tanpa secret dan log teredaksi di workspace.

## 5) Penilaian

| Butir | Nilai | Dasar |
|---|---|---|
| Hash APK sebelum instal | **PASS** | `bec746a5…`, 2.685.784 byte, diverifikasi dua kali |
| Instal `-r` preserve data | **PASS** | Success; prefs byte-identik sesudah instal |
| Antrean/evidence hold utuh | **PASS** | 1 item hold identik sebelum/sesudah/UI; attempts 100 |
| Tanpa replay/live/unhold | **PASS** | Rescan 0 diantrekan ulang; 918/919/920 + total log identik kedua billing |
| Label hold permanen di UI | **PASS** | Badge EVIDENCE HOLD + teks tertahan permanen (dump) |
| Label karantina transien di UI | **NOT RUN** | Tidak ada item transien di perangkat; bukti unit audit53 |
| Tombol ekspor teredaksi di UI | **PASS** | Tampil pada kartu hold ter-expand, klik tanpa crash |
| Isi clipboard ekspor | **NOT RUN** | `dumpsys clipboard` 0 byte; toast tidak tertangkap |
| D17 | **NOT RUN** | Sesuai keputusan owner |

Residual jujur: kartu hold menampilkan "waktu tidak tercatat" (payload
`notif_time` berformat ISO tidak terparse sebagai epoch oleh
HistoryActivity), dan Beranda menyebut item hold "dicoba lagi berkala"
padahal hold tidak pernah di-replay — keduanya cacat tampilan, bukan
integritas antrean. Status keseluruhan tetap **PARTIAL / RELEASE HOLD**;
tidak ada temuan dinyatakan CLOSED.
