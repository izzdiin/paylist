# Audit97 bagian B — Preflight read-only D2: inventaris aktual

Tanggal probe: **19 Des 2026, 11:06–11:11 WIB**. Status Paylist tetap
**NO-GO / RELEASE HOLD**. Dokumen ini inventaris saja, bukan GO, bukan
izin merge/pilot/deploy/capture/replay/charge/kirim live.

Batasan yang dipatuhi: hanya SSH read-only (`hostname/date/docker ps/
inspect` mount+env-flag, `ls/grep` struktur, `ss -tln`), query DB
`SELECT/SHOW` saja. Tidak ada mutasi config/DB/rute/device, tidak ada
curl ke endpoint apa pun, tidak ada secret/token/kredensial dicetak
(nilai `.env` tidak dibaca; hanya nama kunci; `secret_hash` hanya
dihitung keberadaannya). Host: stbjkt (v2New prod, DB `v2`, kontainer
`v2New` :4660; staging `deV2` :4600 DB `deV2`), laptopgrt (warganet
prod, DB `warganet`, kontainer `warganet` :3100), laptopgrt2 (staging
saja: `warganet-staging` :3110, `paylist-staging` :4211,
`shnet-staging` :4111, `iqra-staging` :4701 — semua Up).

## Tabel verified / unknown

| Butir | VERIFIED (aktual 19 Des 11:06–11:11 WIB) | UNKNOWN / BLOCKED |
|---|---|---|
| g57 custody | Heartbeat g57 hidup di kedua billing: v2 `qris_notif_log` hb terakhir 11:09:08 (2 baris pada menit yang sama), warganet `paylist_log` hb terakhir 11:09:08; device tercatat `g57`. Pola 18–19 Des: v2 ±8 hb/jam, warganet ±4 hb/jam. `paylist_config` 1 baris + hash terisi di v2 (update 2026-11-02), warganet (2026-11-02), deV2 (2026-12-01); endpoint notify mengautentikasi header secret vs hash DB (timing-safe), insert idempotent `ON DUPLICATE KEY`. Log v2: 6.725 `logged` + 22 `matched`; warganet: 4.210 `logged` + 39 `matched`. Sumber notif terakhir v2: ShopeePay merchant 08:31 hari ini, GoPay merchant 18 Des 21:04; warganet: GoPay merchant hari ini 05:54. | Custody HP fisik TIDAK terbukti dari server: versi app aktual (terakhir owner 18 Des 19:10: v2.3), antrean app, battery optimisation, akses notifikasi, durabilitas antrean/retry/ack sender nyata — semua UNKNOWN, butuh inventaris owner di HP. Kontrak hold/ack audit96 belum ada di sender nyata (grep `ingress-hold`/`durable-ack`/`X-Hold-Contract` di html prod: kosong). |
| Rute efektif + selisih 4 vs 3 | Terjelaskan dari data: 8 hb/jam di v2 = 2 rute heartbeat ke v2New (Netter ShopeePay + v2New/Netter), 4 hb/jam di warganet = 1 rute; total 3 rute heartbeat tercatat server. Rute ke-4 myBCA menuju `bayarQR/catat.php` (v2) / `paylist/catat.php` (warganet): heartbeat/test hanya di-ack, TIDAK dicatat (`catat.php:93`), payment dicatat ke `catat_uang` murni pencatat tanpa pelunasan. `catat_uang` v2: 94 baris, terakhir 17 Des 21:02; warganet: 93 baris, terakhir 18 Des 21:03. `qris_statis`: v2 2 baris (id 1 `Netter`, id 4 `Intermedia Network Soluti…`), warganet 1 baris (`Intermedia Network Soluti…`). | Pemetaan persis nama rute di HP ↔ endpoint (URL per rute) UNKNOWN tanpa inventaris HP; apakah rute myBCA menembak v2, warganet, atau keduanya tidak terbukti (catat_uang kedua billing terisi, terakhir beda hari). Kegagalan DNS heartbeat 18:37 18 Des tidak terverifikasi ulang dari server (hb jam 18:00–18:59 tetap 8 di v2 / 4 di warganet — tidak ada lubang sejam penuh). |
| Midtrans custody / checkout flag | Prod TIDAK memakai flag `PAYLIST_MIDTRANS_*`: env kontainer `v2New` dan `warganet` tidak memuat flag itu sama sekali; `Config::$isProduction = true` hardcoded di jalur prod (v2New `bayar.php:334`, `checkout.php:26`, `member/payment.php:317`; warganet `payment/checkout.php:145`, `payment/status-handler.php:8`, `bayar+midtrans.php:206`). Tabel `midtrans` 1 baris di v2 dan 1 baris di warganet (kolom `id,idMerchant,clientKey,serverKey` — nilai tidak dibaca). Callback warganet `status-handler.php` ada (settlement→PAID, expire→EXPIRED, guard status final audit54). Staging deV2 sebaliknya: env `PAYLIST_MIDTRANS_ENV=production`, `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` (checkout OFF fail-closed, audit61) — ini staging, bukan prod. | Custody Midtrans (siapa memegang dashboard/keys, URL notifikasi terdaftar di dashboard, retry callback provider, durabilitas sender callback) UNKNOWN — tidak ada bukti dari server dan tidak diuji (tanpa charge/callback live). Apakah checkout prod saat ini benar-benar dipakai pelanggan hari ini tidak diinventaris (tanpa query transaksi per pelanggan). |
| Topup route efektif | v2New: `mitra/topup.php` sudah dipensiunkan (stub penolakan 13 Des, audit log `mitra_pensiun`) — topup mitra v2New efektif MATI. Warganet: topup masih hidup di kode: `mitra/topup.php` + `topup/index.php` membuat baris `payment` layanan `TopUp-Saldo` lalu mengarah ke `/payment/<metode>` dengan opsi alfa/indo/bni/bri/dana/qris (mitra) dan +bca (topup umum); `topup/insert.php` INSERT ke `payment`. Jadi topup warganet masuk lewat jalur payment/QRIS yang sama, bukan rute Paylist terpisah. | Apakah topup warganet aktif dipakai / lunas otomatis lewat listener g57 saat ini UNKNOWN (tidak diuji, topup tetap NOT RUN sesuai re-audit). Eksklusi topup dari ingress hold belum ada karena hold produksi belum ada. |
| Direct-origin | Kontainer prod listen di semua interface host: v2New `0.0.0.0:4660`, deV2 `0.0.0.0:4600`, warganet `0.0.0.0:3100` (+`[::]:3100`); MariaDB `0.0.0.0:3306` kedua host. Apache host stbjkt aktif di `*:80` (vhost default saja, DocumentRoot `/var/www/html`), lighttpd laptopgrt di `0.0.0.0:80`. Apache di dalam kontainer: vhost default tanpa ServerName (semua Host diterima). cloudflared aktif kedua host (token tidak dicetak); config lokal stbjkt hanya memuat rute ssh + 404, jadi rute HTTP publik diatur di dashboard/token tunnel, bukan file lokal. | Efektivitas direct-origin dari internet/LAN TIDAK diuji (tanpa curl/probe jaringan sesuai batasan): apakah :4660/:3100/:80 terjangkau di luar tunnel, varian host/path fallback, dan apakah ada lapisan hold di depan — UNKNOWN. Yang verified hanya: tidak ada artefak hold/ingress di html prod dan tidak ada kontainer proxy/hold terpisah di `docker ps`. |
| Drain | Tidak ditemukan artefak drain/hold/fence di prod: `find` nama `*drain* *hold* *ingress* *fence*` di v2New + app-warganet kosong; grep kontrak hold kosong (di atas). Satu-satunya penahan rematch prod adalah containment B (lihat flags). | Mekanisme drain antrean g57 / jeda rute legacy eksternal UNKNOWN (butuh HP + keputusan owner). |
| Grants / collation / marker | Collation server+skema+tabel paylist/qris: `utf8mb4` / `utf8mb4_general_ci` (case-insensitive) di v2, deV2, warganet; MariaDB stbjkt 10.5.28, laptopgrt 10.11.14. Marker/checkpoint: TIDAK ADA tabel/kolom `*marker*`/`*checkpoint*` dan TIDAK ADA trigger sama sekali di skema v2/deV2/warganet; tidak ada berkas `*release* *checkpoint* *marker* *ingress* *hold*` di html prod (selain `containment_release.php`). Grants: user aplikasi `v2`@`%` ALL PRIVILEGES on `v2.*` (+`admin.*`), `warganet`@`%` ALL on `warganet.*`, `dev2_stg`@`%` ALL on `deV2.*` (+beberapa `dryrun_*`), `admin`@`%` ALL on banyak skema; `paylist_migrator_wg`@localhost SELECT/INSERT/CREATE/ALTER/CREATE TEMPORARY TABLES/TRIGGER on `warganet.*`. | Principal writer marker/checkpoint aktual belum terprovisi (karena artefaknya belum ada di prod) — UNKNOWN/BLOCKED untuk gerbang audit94/95. Kesetaraan byte marker di collation case-insensitive belum teruji di host aktual (hanya iso). Daftar user lengkap tidak dicatat di sini (minimisasi); hash kredensial tidak dicetak. |
| Checkpoint / flags containment & release | Containment B ON kedua billing: `QRIS_CONTAINMENT_B_ACTIVE=true` (v2New `bayarQR/containment_b.php:18`, dipakai `qris_match.php:374`) dan `PAYLIST_CONTAINMENT_B_ACTIVE=true` (warganet `paylist/containment_b.php:18`); pelepasan hanya CLI `containment_release.php`. Release: tidak ada flag/berkas `release_enabled`/release authority di prod (grep+find kosong), tidak ada env release di kontainer — konsisten release OFF / belum terprovisi. deV2 staging punya fence/callback_alloc/effect_outbox (staging saja), prod tidak. | Checkpoint store/sink off-host/TLS/admin belum terprovisi di prod (tidak ditemukan artefaknya) — BLOCKED gerbang provisi. Status flag di luar server (dashboard Midtrans, HP) UNKNOWN. |

## Bukti perintah ringkas (tanpa secret)

- SSH `root@stbjkt.netter.my.id` / `root@laptopgrt.netter.my.id` /
  `root@laptopgrt2.netter.my.id` via cloudflared + `~/.ssh/muse_bridge`,
  `-o UserKnownHostsFile=$HOME/.ssh/known_hosts`, BatchMode.
  stbjkt up 7 hari, laptopgrt up 11 hari, jam host WIB cocok.
- `docker ps` + `docker inspect` (mount + nama env; nilai hanya flag
  non-secret deV2) + `ss -tln`.
- `ls/grep` struktur: `bayarQR/`, `paylist/`, `mitra/topup.php`,
  `topup/`, flag containment/checkout/isProduction, heartbeat di
  `payment/index.php` (hb = `dedupe_key LIKE 'hb-%'`).
- DB `SELECT/SHOW` saja: `information_schema.TABLES/COLUMNS/TRIGGERS/
  SCHEMATA`, hitung + `MAX(received_at)` per device/source/status,
  hb per jam, `SHOW GRANTS` (hash tidak dicatat), nama `qris_statis`.
- Tidak dijalankan: curl apa pun, POST/GET endpoint, charge, capture,
  replay, kirim live, ubah config/DB/cron/rute, baca nilai `.env`/keys.

## Kesimpulan preflight

Verified: heartbeat g57 hidup dan selisih 4 vs 3 rute terjelaskan
(rute myBCA ack-tanpa-catat); containment B ON; release belum ada di
prod; checkout flag OFF hanya di staging deV2 sedangkan prod
isProduction hardcoded tanpa flag; topup v2New mati, topup warganet
hidup lewat jalur payment; marker/checkpoint/trigger/hold/drain
belum ada di prod; collation case-insensitive; grants aplikasi ALL
PRIVILEGES.

Unknown/blocked yang tersisa persis gerbang re-audit audit96: custody
fisik g57 + Midtrans, kontrak sender nyata, rute per-HP, direct-origin
efektif, drain, provisi marker/checkpoint/principal, topup NOT RUN.
NO-GO / RELEASE HOLD tidak berubah oleh inventaris ini.
