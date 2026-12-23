# Audit44 — Egress durable deV2 + rekonsiliasi bukti (staging saja)

**Tanggal:** 13 Des 2026 ±08:49–08:56 WIB. **Referensi:** re-audit
ChatGPT Audit42/43, PARTIAL / RELEASE HOLD, head
`6098a65fe6136a2074a92630d74366fdae7009c1` (branch
`fix/mvp-p1-legacy`, PR #8 draft). **Lingkup:** STAGING saja —
deV2 stbjkt container `deV2` :4600, warganet laptopgrt2 container
`warganet-staging` :3110, baca-saja. **Tanpa** restart/recreate
deV2, produksi, merge, pilot, capture, replay, kirim WA/email
nyata. Status tetap **PARTIAL / RELEASE HOLD**; berkas ini bukan GO.

Bahan kerja: `audit44-work/` (`per-row-nonfixture.php`,
`per-row-dev2.log`, `per-row-wg.log`,
`dev2-egress-usulan.compose.yml`). Catatan: direktori yang sama
dipakai kerja paralel audit44 lain (inventaris/migrasi v3); berkas
di atas tidak menimpa berkas mereka.

## Hasil ringkas

| Item | Hasil |
|---|---|
| Pin fonnte deV2 saat ini | **FAIL** — pin sudah hilang, resolve publik (di bawah) |
| Desain egress durable | **SELESAI sebagai desain**; penerapan/recreate **NOT RUN** (butuh persetujuan owner) |
| Pemetaan semantik assertion Audit41 lama→baru | **PASS** rekonsiliasi; run gagal asli dipertahankan |
| Provenance/manifest head `6098a65f` | **PASS** manifest audit43 persis; **drift live** cronetter deV2 terdeteksi |
| Integritas nonfixture per baris | **PASS** kedua billing; agregat lama tereproduksi persis |
| Log 918/919/920 | **PASS** `logged` 3/3, `applied_at` NULL, kedua billing |

## 1) Egress deV2 — keadaan aktual (inspeksi read-only)

Container `deV2` id `7a38509fb053…`, image `html-iqra:latest`
(id `sha256:5670c236…`, tanpa RepoDigests), Up, restart `always`,
jaringan `html_default` 172.20.0.4/16 gateway 172.20.0.1,
`Internal=false`. Jaringan yang sama dipakai `v2New` (produksi),
`rt12`, `iqra`, `shnetNew`, `deV2-db-iso` 172.20.0.5, dan
`staging-sink` 172.20.0.250 — **tidak ada pemisahan jaringan
staging dari produksi**, dan egress internet terbuka lewat gateway.
`DOCKER-USER` host hanya `RETURN` (tanpa aturan deny).

ExtraHosts persisten saat ini hanya tiga:
`wa.netter.my.id`, `wawarga.netter.my.id`, `smtp.zoho.com` →
172.20.0.250. `/etc/hosts` container **tidak lagi memuat
`api.fonnte.com`**: pin audit42-b hilang sesudah container start
12 Des 21:29 WIB (sesudah deploy audit42-b 21:12 WIB) — persis
risiko non-durable yang dicatat, dan kini sudah terjadi, bukan
hipotetis. Resolusi saja (tanpa koneksi) 13 Des 08:50 WIB:
`api.fonnte.com` → **103.52.212.50 (publik)**;
`wa`/`wawarga`/`smtp.zoho.com` ahostsv4 → 172.20.0.250.
`getent hosts wa/wawarga` juga mengembalikan AAAA publik
(2606:4700:…) dari DNS embedded 127.0.0.11 — extra_hosts hanya
IPv4, jadi bila IPv6 container diaktifkan kelak, pin bisa
terlewati lewat AAAA. Saat ini ahostsv6 kosong.

Definisi container bukan compose berversi: dibuat `docker run`
(`recreate-dev2.sh` di workspace, 9 Des) dengan tiga `--add-host`;
`docker-compose.yml` di `html/` adalah definisi layanan lain
(container_name v2New) dan tidak boleh dipakai untuk deV2.
Mount `.env` dan `html` rw. Kunci `.env` yang relevan egress:
`SMTP_HOST/PORT/USER/PASS`, `WA_BASIC_AUTH_*`, `TRIPAY_*`,
`RECAPTCHA_SECRET` (nilai tidak dibaca/dicatat). Env endpoint
stub `WA_STUB_URL`/`WA_URL` dipakai `functions/kontak.php` +
`bayarQR/effect_outbox.php` dan fail-closed sejak audit42-b
(SHA live kontak `eebf5c0b…` = manifest audit42).

### Inventaris destinasi legacy hardcoded (grep host saja)

- **Fonnte (7 berkas, server-side):** `regist/send_grup.php`,
  `regist/grup_list.php`, `regist/grup.php`, `cust/save.php`,
  `task/servicechange.php` (`/send`, `/get-whatsapp-group`,
  `/fetch-group`), `member/index_promonotif.php`,
  `member/index_trafik.php` (`/send`). Ini jalur yang kini
  resolve publik.
- **Gateway WA:** `wa.netter.my.id` (11 ref), IP literal
  `http://172.17.0.1:4660` (8 ref: `wa/send*.php`,
  `wa/resend_message.php`, `wa/index.php`, `cron/cronetter.php`,
  `cust/notify_unsubscribe.php`, `bayarQR/effect_outbox.php`,
  `payment/tripay_generate-3bank-wa.php`) — IP literal **tidak
  bisa** ditutup extra_hosts/DNS, hanya firewall/network.
- **ACS:** `http://192.168.11.5:7557` (5 ref: `acs.php`,
  `acsUser.php`, `check_param_ready.php`,
  `trigger_getparam.php`, `map/get_customer_coordinates.php`) —
  IP LAN host produksi, sama: hanya firewall.
- **Pembayaran:** `tripay.co.id` (36), `assets.tripay.co.id`,
  `api/app(.sandbox).midtrans.com`. **Lain:** `www.google.com`
  (reCAPTCHA server-side di `regist/index.php`, `bayar.php`,
  `mitra/login.php`, `member/login.php`), `web.whatsapp.com`,
  `bill.netterhome.net`, `nominatim.openstreetmap.org`,
  `router.project-osrm.org`, `wa.me` (tautan browser).
  CDN/font (jsdelivr, jquery, tailwind, googleapis) adalah aset
  browser pengguna, bukan egress server — tidak di-pin, dicatat
  agar tidak salah klaim.
- **SMTP:** host dari `.env` (`SMTP_HOST`), pin `smtp.zoho.com`
  hanya menutup bila nilai env memang host itu; sink hanya
  mendengarkan 443+465, port 587 di IP sink refused (terkandung,
  tetapi tanpa log SNI/banner).

Sink `staging-sink` (`python:3-alpine`, restart unless-stopped,
172.20.0.250, mount `/root/staging-sink`): listener TLS 443+465,
mencatat SNI lalu menutup, tidak meneruskan. Kelemahan: log
`DATA` 200 byte pertama payload bisa memuat token/header —
desain di bawah mewajibkan redaksi (catat SNI/port/asal saja).

### Desain durable (usulan, BELUM diterapkan)

Prinsip: jangan andalkan satu lapis. Urutan penerapan sesudah
persetujuan owner, di jendela quiesce + fence + backup definisi
lama, recreate terkendali satu kali, lalu verifikasi stub.

1. **Definisi berversi.** Ganti `docker run` ad-hoc dengan berkas
   compose khusus deV2 di host di luar webroot + salinan di repo
   staging (usulan: `audit44-work/dev2-egress-usulan.compose.yml`,
   YAML ter-validasi lokal, 15 extra_hosts termasuk fonnte).
   Pin image ke digest, `.env` mount `ro`, IP statis 172.20.0.4.
   Setiap perubahan definisi = diff ter-review, bukan edit
   `/etc/hosts` container.
2. **ExtraHosts lengkap** ke sink 172.20.0.250 untuk semua host
   server-side di inventaris (fonnte, wa, wawarga, smtp, tripay,
   midtrans + sandbox, google recaptcha, web.whatsapp,
   bill.netterhome, nominatim, osrm). Pin DNS saja tidak cukup
   (IP literal + host baru), jadi lapis 3 wajib.
3. **Deny-default jaringan.** Aturan host persisten (script
   berversi + unit systemd, bukan iptables ad-hoc) di
   `DOCKER-USER` berkunci IP sumber deV2 statis: izinkan hanya
   `deV2-db-iso:3306`, `staging-sink:443/465/587/53`, stub
   MikroTik harness bila sedang uji; **tolak + log** sisanya,
   eksplisit termasuk 172.17.0.1:4660, 192.168.11.0/24
   (ACS/router/host produksi), dan internet. Tahap lanjut:
   jaringan khusus staging terpisah dari `html_default` agar
   deV2 tidak satu segmen dengan v2New produksi; `internal:true`
   saja tidak dipakai sebagai satu-satunya kontrol karena
   perilaku published-port perlu dibuktikan dulu di staging.
4. **DNS tertutup.** Resolver sink di 172.20.0.250:53 menjawab
   hanya nama terdaftar (→ sink), selain itu NXDOMAIN/refused +
   log; `dns:` container menunjuk ke sana, menggantikan
   forwarder 127.0.0.11 yang kini me-resolve nama publik apa pun.
   Nonaktifkan IPv6 container (`disable_ipv6=1`) menutup bypass
   AAAA; bila IPv6 kelak dibutuhkan, sink wajib punya AAAA dan
   aturan ip6tables setara sebelum diaktifkan.
5. **Aplikasi fail-closed.** Perluas pola `kontak_wa_endpoint()`
   ke 7 pemanggil fonnte legacy: endpoint dari env stub saja,
   host publik/hilang = null + catat FAILED, tanpa curl. Ini
   menutup jalur walau pin/firewall bocor, dan membuat staging
   tidak bergantung pada kredensial fonnte nyata (rotasi token
   staging tetap residual terpisah).
6. **Sink diperkeras.** Tambah listener 587 (banner SMTP palsu
   lalu tutup), 80, dan DNS 53; log hanya waktu/asal/port/SNI,
   tanpa payload; rotasi log; healthcheck + alert bila sink mati
   (pin ke IP mati = fail-closed, tetapi harus terlihat).
7. **Verifikasi sesudah recreate (stub saja):** `docker inspect`
   ExtraHosts/Dns/sysctl persis definisi; getent v4/v6 semua host
   inventaris → sink/none; POST sintetis nomor dummy ke fonnte +
   wa mendarat log sink (errno TLS), SMTP 587 mendarat sink,
   koneksi ke 172.17.0.1:4660 + 192.168.11.5:7557 + IP publik
   ditolak firewall + tercatat; smoke :4600; state nonfixture
   per baris (bagian 4) tak berubah; restart container sekali
   lagi dan ulangi cek pin — itulah bukti durable yang kini
   belum ada. **Semua langkah ini NOT RUN tahap ini** sesuai
   larangan restart/verifikasi live.

Residual desain: root host/container tetap bisa memaksa keluar
(di luar model); host baru di kode masa depan tertutup deny-default
tetapi bisa mematahkan fitur staging secara terlihat (itu
disengaja); tautan browser pengguna (promo fonnte, wa.me) bukan
egress server dan tidak ditutup desain ini.

## 2) Pemetaan semantik assertion Audit41 lama → baru

Sumber: harness lama `audit41-wg-work/harness-wg.php`
(SHA `2be5c292…`, identik salinan publish audit41) vs harness
disesuaikan `audit43/regress/a41/harness-wg.php`
(SHA `a07f51a6…`, di manifest audit43). Diff 136 baris.
Label assertion: 67 lama, 67 baru, **60 label sama persis**,
7 diganti — dan 7 itu persis 7 FAIL run2 semantik-lama
(`regress-a41-run2-semantik-lama.log`, 55 PASS/7 FAIL).
Run1 harness lama (18/8 + fatal `Unknown column 'operation_key'`)
dan run2 dipertahankan di log publish audit43, tidak dihapus/
ditulis ulang. Hasil akhir harness baru 62 PASS/0 FAIL
(SETUP 2, LEGACY 14, MANUAL 21, LOCKORDER 3, TOPUP 3, SOURCE 6,
WA 6, CLEANUP 7) — jumlah sama dengan audit41 wg 62/0, bukan
pengurangan cakupan.

| # | Assertion lama (audit41) | Assertion baru (audit42/43) | Jenis perubahan |
|---|---|---|---|
| 1 | legacy NULL: klaim ambiguity durable quarantined (`paylist_legacy_ambiguity` per ledger) | klaim karantina **per-event** durable (`paylist_legacy_quarantine_claims` per log_id) | Model klaim diganti; kekuatan sama, granularitas naik |
| 2 | ambiguity released + release consumed (released_log_id) | klaim per-event released **terikat payment_id** + release consumed | Ikatan pelepasan diperketat |
| 3 | berulang sah sesudah lepas **lunas otomatis** | berulang sah **tetap karantina per-event**, lepas bukti baru baru lunas | Semantik sengaja diperketat (beban operator, keputusan audit) |
| 4 | legacy tanpa join: karantina (klaim ambiguity) | tanpa join: karantina per-event | Sama seperti #1 |
| 5 | legacy kode berubah: **karantina** | ter-join harapan berbeda: **tidak false-hold, lunas, tanpa klaim** | Scope dipersempit eksplisit audit42; satu-satunya pelonggaran, beralasan paparan historis 0 + fixture audit42 |
| 6 | konkuren dua log: keduanya karantina, **1** klaim ambiguity | keduanya karantina per-event, **2** klaim | Per-event, bukan global |
| 7 | konkuren: pembayaran asli berbeda kedua **lunas sesudah lepas** | kedua tetap karantina, lepas bukti baru lunas | Sama seperti #3 |

Perubahan skema pendamping (bukan assertion): lookup/cleanup/
insert operasi manual `operation_key` mentah →
`operation_key_hash` SHA-256 (kolom mentah di-drop audit42),
cleanup ops via aktor fixture, cleanup klaim karantina per-event
ditambah. Sisa 60 assertion (manual retargeting, lock order,
topup, source outbox, WA fail-closed, cleanup, 918/919/920)
tidak berubah label maupun maksud. Kesimpulan: **tidak ada
assertion yang dilemahkan diam-diam**; satu pelonggaran (#5)
adalah keputusan scope audit42 yang terdokumentasi, lima
perketatan/perubahan model, satu pengetatan ikatan.

## 3) Provenance source/build + manifest persis head 6098a65f

- PR #8 draft, head branch `fix/mvp-p1-legacy` =
  `6098a65fe6136a2074a92630d74366fdae7009c1`, base `main`
  `e55efa6c…`. Head adalah commit terakhir dari rangkaian
  publish per-berkas audit43 (73 berkas, pesan sama), bukan
  commit kode aplikasi/Android — **tidak ada build kandidat
  rilis dari head ini**; APK/CI provenance tetap NOT RUN di
  tahap ini dan tidak diklaim.
- `audit43/MANIFEST.tsv` di head (dibaca via GitHub read-only)
  **identik byte-per-byte** dengan salinan lokal
  (SHA256 berkas manifest `bd555a1e…`, 72 baris). Verifikasi
  lokal: audit43 72/72 hash cocok (73 berkas termasuk manifest
  itu sendiri), audit42 40/40 (41 berkas), audit41 66/66
  (67 berkas). Nol mismatch/hilang.
- Source live staging vs manifest: warganet supervisor
  `23c1555d…`, match `716ff717…`, apply `286b8d4a…`,
  manual_in `0a9990b7…`, history `c7881ba1…` — semua persis
  manifest audit43. deV2 kontak `eebf5c0b…`,
  notify_unsubscribe `79c0078b…`, finance/in `93e3966b…` —
  persis manifest audit42.
- **Drift terdeteksi (jujur):** `cron/cronetter.php` deV2 live
  `d80d819d…` ≠ manifest audit42 `4dd120d1…`. Mtime 13 Des
  03:44 WIB, isi memuat `functions/audit.php` + kolom
  `no_hp2/email2` — perubahan audit-log fase 1 + notif-2
  penerima yang memang ter-deploy sesudah audit42. Manifest
  audit42 karena itu **tidak lagi persis live** untuk berkas
  ini (dan `qris_apply.php` mtime 12 Des 18:53 notif2 perlu
  masuk diff re-audit berikut). Kandidat rilis kelak wajib
  manifest baru mencakup diff tersebut; jangan pakai manifest
  audit42 sebagai bukti source live utuh.
- Image staging tanpa RepoDigests (`html-iqra:latest`,
  `html-v2-php8:latest` tag lokal) — provenance image hanya
  id lokal di atas, tidak bisa ditarik ulang dari registry.
  Pin digest adalah syarat desain bagian 1.

## 4) Integritas nonfixture per baris (menggantikan agregat)

Metode (`audit44-work/per-row-nonfixture.php`, SELECT saja di
kedua container): setiap baris diserialisasi kanonis semua kolom
skema (nama + tag NULL/nilai + panjang byte + nilai mentah),
SHA-256 per baris, root = SHA-256 daftar hash terurut PK.
Ini menggantikan cek agregat lama: warganet `SUM(CRC32(...))`
subset kolom (rawan kolisi + tak menunjuk baris mana berubah)
dan hash agregat subset kolom deV2/log918 (tak menunjuk baris).
Log per baris penuh: `per-row-dev2.log` (SHA `4973f318…`),
`per-row-wg.log` (SHA `6bfd4b8c…`).

| Tabel | n | Root SHA-256 per baris |
|---|---|---|
| deV2 `qris_spent_claims` | 73 | `8bbd15717aa54b5ad29541e6bf1b615392ce69e6ddf66f0bd7c96cf32f5b49b6` |
| deV2 `qris_legacy_quarantine_claims` | 0 | `e3b0c442…` (kosong) |
| wg `paylist_spent_claims` | 61 | `f8729922390c3a088d69e71c345466ac3057551a810773626f4fe4a9b3306057` |
| wg `paylist_legacy_quarantine_claims` | 0 | `e3b0c442…` (kosong) |
| wg `paylist_legacy_ambiguity` | 0 | `e3b0c442…` (kosong) |

Seluruh baris klaim adalah nonfixture (total tabel = jumlah
nonfixture tercatat; tidak ada baris fixture tersisa yang perlu
dikecualikan, sehingga pengecualian berbasis nominal/idtrx lama
tidak dipakai). Rekonsiliasi ke catatan lama persis:
agregat deV2 tereproduksi `6794358c…:73`, agregat wg
`[61,"115932722886"]`, agregat log918 kedua billing
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
— jadi per-baris adalah penguatan, bukan penggantian angka
yang bertentangan.

Log 918/919/920 per baris, kedua billing `logged`,
`applied_at` NULL, 3/3. Hash subset lama per baris identik
lintas billing (918 `a04977cf…`, 919 `19832050…`, 920
`5de385d6…`); hash semua-kolom berbeda antar billing karena
skema/kolom tambahan berbeda (deV2 918 `01ad22c7…`, wg 918
`c5a65905…`; lengkap di log). Baris dipertahankan apa adanya,
tidak disentuh.

## NOT RUN / residual jujur

- Penerapan desain egress (recreate deV2, firewall, DNS sink,
  patch fonnte legacy), verifikasi efek live/WA-email nyata:
  **NOT RUN**, butuh persetujuan owner per item. Sampai itu,
  **egress fonnte deV2 terbuka ke publik** bila pemanggil legacy
  terpicu — ini temuan FAIL aktif, bukan sekadar non-durable.
- Produksi/merge/pilot/capture/replay, D17/response-loss
  Android, build APK dari head `6098a65f`: **NOT RUN**.
  D19 owner-handled.
- Drift cronetter/qris_apply deV2 (audit-log + notif2) belum
  masuk manifest publish mana pun; wajib di bundle re-audit
  berikutnya sebelum klaim source-live persis.

Mohon re-audit independen atas berkas ini. Tanpa GO/merge/
produksi/pilot/capture sampai owner memutuskan.
