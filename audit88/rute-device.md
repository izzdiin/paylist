# Audit88 — rute/device READ-ONLY (18 Des 2026, probe 09:01–09:06 WIB)

Status keseluruhan tetap **NO-GO/HOLD, RELEASE HOLD** (register
audit87 terintegrasi). Bagian ini hanya inventaris rute/device;
tidak membuka jendela, bukan GO, bukan izin mutasi apa pun.

Metode read-only persis: SSH tunnel cloudflared kunci
`muse_bridge` ke laptopgrt (warganet produksi), stbjkt (v2New
produksi + deV2 staging), laptopgrt2 (warganet_staging + ADB
yang servernya sudah jalan sejak 15 Des). Hanya `SELECT`
agregat, `ls`, `sha256sum`, `adb devices`, `dumpsys package`,
`settings get`, `pidof`, `run-as ls/cat` prefs yang diurai di
host dengan secret tidak pernah dicetak (hanya hadir/tidak).
Tidak ada mutasi route/prefs/antrean, tidak ada pembersihan
Aquos/ZTE, tidak ada POST/kirim/charge, produksi tidak
dimutasi. Teks notifikasi dan data pelanggan tidak dibaca.

## Terbukti segar hari ini

### 1. Tiga rute enabled berlabel `g57` mengirim heartbeat ke produksi

`dedupe_key` heartbeat berbentuk `hb-<route.id>-<bucket 15
menit>` (sumber APK `MainActivity.kt` RetryJobService; heartbeat
hanya dienqueue untuk rute `enabled && url && secret` terisi).
Agregat DB produksi membuktikan tiga route-id berbeda aktif:

| Endpoint penerima | Route-id heartbeat | Pertama | Terakhir | Total | 24 jam |
|---|---|---|---|---|---|
| Warganet prod `warganet.paylist_log` (laptopgrt) | `354c3ec1-d858-458b-9cac-117969935002` | 2 Nov 11:57 | 18 Des 08:51:48 | 4.079 | 87 |
| v2New prod `v2.qris_notif_log` (stbjkt) | `68fb176d-8953-4d55-90c5-478234eeabf3` | 2 Nov 10:57 | 18 Des 08:51:47 | 4.270 | 87 |
| v2New prod `v2.qris_notif_log` (stbjkt) | `cd9fbadf-e73d-4885-a3c9-ce7473c92f1f` | 1 Des 06:04 | 18 Des 08:51:46 | 1.615 | 90 |

- Kadens ±15 menit per rute (WG 4/jam, v2New 8/jam = 2 rute),
  heartbeat terakhir ±10 menit sebelum probe; cek ulang
  09:06 tidak ada bucket baru (belum waktunya). Listener
  pengirim hidup pagi ini di kedua billing.
- Rute v2New kedua mulai 1 Des 06:04, bertepatan QRIS ganda
  v2New LIVE 1 Des (memori) — konsisten dengan rute
  ShopeePay tambahan, tetapi atribusi paket per rute **tidak**
  terbukti dari DB (event non-heartbeat tidak membawa
  route-id; pola dedupe event = `pkg|epoch|amount|...`).
- Satu-satunya label device di kedua DB produksi adalah
  `g57` (selain `uji-faseb`/`uji-topup` 2 Nov). Tidak ada
  baris ZTE/Aquos di produksi. **Tetapi** label `g57` adalah
  default `Store.deviceLabel()` bila prefs `device` kosong
  (terbukti di ZTE di bawah), jadi label bukan bukti hardware:
  yang terbukti adalah tiga rute enabled pada pengirim
  berlabel `g57`, bukan bahwa ketiganya pasti di HP g57 fisik
  yang sama.
- Paket sumber event produksi terakhir: WG
  `com.gojek.gopaymerchant` matched 17 Des 11:19, logged
  17 Des 21:04; v2New GoPay Merchant logged 17 Des 21:04,
  ShopeePay Merchant/id terakhir 16 Des 05:10. Event yang
  sama tiba di kedua billing (21:04:04 WG / 21:04:05 v2New)
  — fan-out lintas billing masih berjalan.

### 2. Antrean sisi server (bukan antrean device)

- Ambiguous/matched-belum-applied: **0 / 0** kedua billing
  produksi.
- Logged non-heartbeat belum applied (historis, bukan
  pending device): WG 39 (terbaru 17 Des 21:04), v2New 105
  (terbaru 17 Des 21:04). Definisi antrean
  `route_inventory.php` menghitung heartbeat `logged` juga
  (WG 4.118, v2New 6.541) — angka itu bukan backlog
  pembayaran dan tidak boleh dipakai sebagai backlog.
- Baris 918/919/920 lestari kedua billing: `logged`,
  amount NULL, applied_at NULL.
- Total log: WG 4.154 baris (max id 4258), v2New 6.562
  (max id 6827), keduanya per 08:51 hari ini.

### 3. Endpoint penerima produksi = legacy audit80, tanpa jeda

- Hash segar cocok baseline audit80 register audit85: WG
  `paylist/notify.php` `6e4682a8…`, `containment_b.php`
  `b73d71ff…`, `containment_release.php` `9ec43cdf…`,
  `paylist_apply.php` `90a9f75d…`; v2New `bayarQR/notify.php`
  `7569ac53…`, `containment_b.php` `c87912cb…`,
  `qris_match.php` `e4969090…`.
- Direktori endpoint produksi hanya berisi berkas legacy
  (WG: catat/containment_b/containment_release/notify/
  paylist_apply/qris_helper; v2New: bayarQR legacy serupa).
  Berkas kandidat audit87 (`first_delivery_guard`,
  `disburse_guard`, `release_authority`, `route_inventory`,
  dll.) **ABSENT** di produksi — konsisten register audit87.
- Marker `C2_FENCE`, `LEGACY_PAUSE`, `PAYLIST_INGRESS_HOLD`,
  config `paylist-release-authority.json`: **ABSENT** kedua
  billing produksi (juga deV2 dan warganet_staging). Jeda
  ingress/rute eksternal **belum terpasang**; rute di atas
  masih bisa mengirim dan endpoint legacy masih menerima.

### 4. ZTE (ADB read-only, terhubung USB di laptopgrt2)

Serial `320326522265`, ZTE 9047, Android 12. Paylist
versionName 2.3 / versionCode 4 (update terakhir 15 Des
12:00), `PaylistListenerService` ada di
`enabled_notification_listeners`, proses berjalan, prefs
`device` kosong (label efektif `g57` — lihat catatan label
di atas), `seeded=true`, `listener_connected=true` sejak
09:04:13 hari ini, event listener terakhir 08:52:06.

Rute ZTE persis dua, **keduanya enabled**, urutan prefs:

| # | Nama | Route-id | URL | Paket | Secret |
|---|---|---|---|---|---|
| 0 | Staging A deV2 | `3bf4fbda-6845-492f-bc16-37f140c7d4dd` | `https://dev2.netter.my.id/bayarQR/notify.php` | `com.android.shell`, `com.netter.poster` | hadir |
| 1 | Staging B warganet | `e2e-wg-001` | `https://warganet.netter.my.id/paylist/notify.php` | `com.android.shell`, `com.netter.poster` | hadir |

Kata kunci keduanya default (qris/pembayaran/berhasil/
diterima/masuk/transfer). Kedua URL adalah staging
(`e2e-stable-routes.md`: warganet.netter.my.id = warganet
staging). Tidak ada rute produksi dan tidak ada paket
merchant (GoPay/ShopeePay) di ZTE — ZTE dalam keadaan ini
tidak bisa menangkap notifikasi merchant. Heartbeat rute
`e2e-wg-001` pernah sampai `warganet_staging` 269 baris
terakhir 15 Des 12:58; heartbeat rute `3bf4fbda…` tidak
pernah tercatat di deV2 (0 baris) dan tidak ada heartbeat
ZTE di DB produksi mana pun (0 baris).

Antrean ZTE **tidak kosong** (3 item, tidak dibersihkan):

1. Chain payment Rp101.618, pkg `com.netter.poster`,
   route_ids [Staging A, Staging B], `next=0`,
   attempts=100, `quarantined=true`, `evidence_hold=true`,
   last_try 10 Des 23:15.
2. Heartbeat single Staging A, attempts=2, last_try
   16 Des 19:23.
3. Heartbeat single Staging B, attempts=1, last_try
   16 Des 19:23; `last_failure` prefs: heartbeat ke
   Staging B dijawab HTTP 502 (19:23).

`pending_admissions=0`, `terminal_outcomes=44`,
`retry_heartbeat_pending=true`. ZTE bukan instans bersih.

### 5. Staging tidak menerima heartbeat segar

deV2 heartbeat terakhir 12 Nov 08:27 (route-id
`68fb176d…` lama), warganet_staging terakhir 15 Des 12:58
(ZTE `e2e-wg-001`). Tidak ada rute staging yang heartbeat-nya
sampai hari ini; yang segar hanya tiga rute produksi di §1.

## UNKNOWN / NOT RUN (jujur, tidak diklaim bersih)

- **g57 fisik: UNKNOWN.** Tidak ada jalur ADB/Termux ke g57
  dari VM/laptopgrt2 (memori 14 Nov, belum berubah). Nama
  rute, urutan prioritas/fallback persis, paket+keyword per
  rute, versi APK terpasang, antrean pending di device,
  izin notifikasi, dan battery optimisation g57 **NOT RUN**.
  Yang terbukti hanya tiga route-id enabled berlabel `g57`
  dari heartbeat server (§1); rute disabled/tambahan yang
  tidak heartbeat tidak terlihat dari server.
- **Aquos: NOT RUN hari ini.** Tidak terhubung ADB di
  laptopgrt2 (hanya ZTE yang terdaftar). Keadaan terakhir
  tercatat audit65 (2 rute ENABLED sama ZTE, antrean 4
  pending termasuk chain Rp101.618 attempts 81 dan
  Rp100.950 attempts 65) — itu data lama, bukan keadaan
  aktual 18 Des; jangan dipakai sebagai bukti bersih
  maupun kotor hari ini. Antrean/route Aquos tidak
  disentuh.
- **Urutan fallback lintas billing: UNKNOWN.** Event sama
  tiba di WG dan v2New (§1), tetapi urutan pengiriman dan
  rute mana yang menjawab matched lebih dulu tidak terbukti
  dari agregat ini.
- **Jeda rute eksternal: NOT RUN / belum ada.** Marker dan
  config otoritas ABSENT (§3); belum terbukti antrean
  device lestari selama jeda, legacy tidak apply, dan
  pemulihan hanya ke endpoint aman. Ini tetap gerbang
  Fase 0/1 register audit87.
- `actual_route_proven` dari server saja tetap **false**
  untuk g57/Aquos. Inventaris ini menaikkan bukti dari
  "rute aktual UNKNOWN" menjadi "tiga route-id enabled
  berlabel g57 terbukti heartbeat ke produksi + ZTE
  terinventaris penuh staging-only berantrean", tetapi
  **tidak** menutup gerbang rute/device register audit87:
  inventaris device g57 oleh operator (rute/urutan/APK/
  antrean) dan Aquos aktual masih wajib sebelum GO.

## Ringkasan gerbang

| Butir | Status |
|---|---|
| Rute enabled pengirim produksi (route-id) | TERBUKTI 3 (1 WG + 2 v2New), heartbeat segar 08:51 |
| Nama/urutan/paket/keyword rute g57 | UNKNOWN |
| APK + antrean pending g57 | NOT RUN / UNKNOWN |
| ZTE rute/antrean/APK/listener | TERBUKTI (2 rute staging enabled, antrean 3, bukan bersih) |
| Aquos aktual | NOT RUN (tidak terhubung; data audit65 basi) |
| Endpoint penerima produksi | TERBUKTI legacy audit80, kandidat ABSENT |
| Jeda ingress/legacy | FAIL/ABSENT — belum terpasang |
| Antrean server ambiguous/matched-unapplied | 0/0 kedua billing; 918/919/920 lestari |
