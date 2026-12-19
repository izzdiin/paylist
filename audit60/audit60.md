# Audit60 — Containment B preflight + Midtrans otoritatif wajib/EXPIRED + KPI kohort eligible + D36 deadline/tenant + fence deferred + network/Android + regresi kanonis (staging saja)

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD /
NO-GO.** Staging saja: deV2 (stbjkt, container `deV2` :4600) dan
warganet staging (laptopgrt2, container `warganet-staging` :3110).
Produksi tidak disentuh pekerjaan audit60: tidak diakses untuk
patch, tidak di-replay, tanpa kirim live, tanpa secret di bundle
ini. Persetujuan pekerjaan staging ini **bukan** izin merge,
pilot, capture, replay, live send, atau deploy produksi; tidak
ada temuan dinyatakan CLOSED. Log 918/919/920 kedua billing
dilestarikan `logged`, `amount=NULL`, `applied_at=NULL` di awal
dan akhir (hash agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`).
Antrean akhir warganet effect 0/alert 38, deV2 effect 0/alert 42.
B14/CAPTURE_TO_ROOM_READY tetap false. **Containment B produksi
belum dieksekusi**; gate terpasang di staging default OFF, paket
eksekusi menunggu otorisasi owner per billing. Tripay tetap
DEFERRED di luar MVP (D30 REJECTED), berkas Tripay tidak diubah;
D19 owner; D35 tetap berlaku. Rincian: `audit60-p0.md`,
`audit60-d36-fence.md`, `audit60-network-android.md`,
`audit60-regresi.md`; berkas final di `files/` (sumber staging
kedua billing + harness/migrasi/patch). Acuan: audit independen
audit59 `7719329178` dan keputusan owner relay `7719960275`
(12 keputusan, mapping §1).

## 1) Mapping 12 keputusan owner `7719960275` + acceptance criteria

| # | Keputusan owner | Acceptance criteria | Hasil audit60 (jujur) |
|---|---|---|---|
| 1 | APPROVED persiapan/preflight containment B kedua billing; eksekusi produksi terpisah; first-delivery residual tetap ditangani | Gate di titik bersama rematch kedua billing; gate ON = karantina tercatat nol kredit, force-match berbukti tetap jalan tepat sekali; paket eksekusi produksi + rollback + SLA tertulis; residual first-delivery dinyatakan | **Preflight staging selesai**: gate `PAYLIST_CONTAINMENT_B=1` di `qris_rematch_log()`/`paylist_rematch_log()`, semua pemanggil rematch staging terinventaris melewati titik ini, harness C1/C1b/C2/C3 kedua billing hijau (dalam 36/0 deV2, 34/0 warganet). **Produksi BELUM dieksekusi**, menunggu otorisasi owner per billing + SLA. First-delivery residual terbuka: event pertama yang tiba sesudah tagihan lahir tidak ditutup B; mitigasi interim + port P0 penuh (opsi C) keputusan owner |
| 2 | APPROVED Midtrans sandbox, verifikasi otoritatif wajib, durable retry/fail-closed, egress terbatas; key via konfigurasi aman, secret tidak ditampilkan | Semua transisi finansial wajib Status API otoritatif; env UNSET/invalid tidak settle; egress hanya host resmi persis per environment, TLS verify, tanpa redirect/proxy; durable retry + karantina; sandbox nyata diuji bila key terkonfigurasi | **Kode + harness mock selesai; sandbox nyata NOT RUN.** Otoritatif wajib settlement/capture/pending/expire/cancel/deny, fetch tanpa lock DB, validasi persis order/gross/status/status_code/fraud, `transaction_id` immutable, retry queue durable maks 12 + worker CLI (belum dijadwal cron). Probe: `PAYLIST_MIDTRANS_ENV` UNSET kedua staging, baris `midtrans` berkelas production-prefix, **key sandbox owner belum terkonfigurasi** → staging fail-closed karantina+retry, nol settlement otomatis; bukti mock loopback bukan bukti API sandbox. Env UNSET checkout masih token production (perilaku lama) |
| 3 | APPROVED kebijakan callback EXPIRED: dana provider terverifikasi, binding immutable invoice/account/amount, tepat sekali, ambigu karantina; bukan izin port produksi | EXPIRED settle hanya bila dana terverifikasi otoritatif + binding persis + state eligible dalam retensi D36 + klaim atomik tepat sekali; selain itu karantina durable | **Staging selesai (harness E1–E4)**: EXPIRED tanpa snapshot/deadline karantina, binding amount beda karantina, referensi ambigu dua payment karantina, duplikat tanpa kredit kedua. Port produksi tidak diotorisasi |
| 4 | APPROVED pengukuran staging/KPI: auto-settle ≥95%, karantina ≤5%, review ≤24 jam, nol loss/double/wrong/unproven; tanpa melonggarkan keamanan/pilot | Definisi eligible ditetapkan sebelum run; kohort eligible diukur per billing; kohort tidak-eligible + throughput manual terpisah; kejujuran statistik dinyatakan | **Kohort sintetis eligible 60/60 (100,00%) kedua billing, karantina 0, loss/double/wrong/unproven 0** (KPI harness 10/0 kedua billing; Wilson 95% 60/60 = 93,98–100% per billing). **100% ini bukan estimasi produksi** (kohort bersih menurut konstruksi) dan bukan izin pilot. Tidak-eligible 20/20 karantina + manual release tepat sekali 20/20; waktu sistem terukur, **review manusia ≤24 jam NOT RUN** |
| 5 | APPROVED D36 snapshot deadline `expired_at` UTC + config efektif saat expiry, caller by-ID konfigurasi billing terautentikasi, staging | Deadline = `expired_at` + days versi efektif pada `expired_at`, snapshot immutable; backfill tanpa perpanjangan retroaktif; tanpa riwayat menutupi = fail-closed held; tenant binding by-ID, lintas-tenant ditolak | **Fungsi + harness 36/0 kedua billing selesai** (boundary deadline/effective persis, transisi tertunda 7 bukan 90, backfill kedua ditolak, held warganet 1/deV2 2 lestari). **Caller wiring belum**: 18 berkas pembuat invoice warganet + 9 deV2 masih label, tabel tenant nyata kosong; seed binding + wiring per berkas pekerjaan lanjutan terpisah |
| 6 | DEFERRED aktivasi fence min=2; lanjutkan inventaris writer, least privilege, pengujian staging | Inventaris writer + versi file tercatat; uji peran least-privilege di fixture terisolasi; min=2 tidak diaktifkan | **Inventaris + fixture selesai, aktivasi NOT RUN**: writer warganet 57 (gen2 5, belum 52), deV2 43 (gen2 3, belum 40); fence fixture terisolasi **24/0 kedua billing** (peran lama SELECT-saja ditolak walau `@paylist_writer_version=2`). Kredensial runtime nyata masih `ALL PRIVILEGES` (warganet juga 10 DB `dryrun_rb*`); min tetap 1 (epoch warganet 3, deV2 2) |
| 7 | APPROVED investigasi 158 klaim read-only terbatas; sumber+jendela disepakati dahulu; tanpa restore/delete; provenance FAIL tetap | Tanpa akses sumber sebelum kesepakatan; rencana sumber/jendela/keluaran/penghentian tertulis; FAIL dipertahankan | **Berhenti di rencana sesuai keputusan**: tidak ada sumber diakses/dibuka/dipulihkan. **158 klaim (109 warganet + 49 deV2) FAIL dipertahankan**, menunggu kesepakatan sumber + jendela owner (atau terima FAIL sebagai residual permanen) |
| 8 | APPROVED migrasi dedicated staging network 172.30.0.0/24 bersyarat: preflight, prearm deny, sink identity, IPv4/IPv6, rollback aman, tanpa restart daemon/perubahan produksi; hentikan bila berisiko ganggu produksi | Overlap 0 terukur; rehearsal terisolasi membuktikan identitas + egress negatif; migrasi nyata hanya bila aman | **Migrasi network nyata DIHENTIKAN / NOT RUN** (blocker terukur: pin egress/compose hardcode 172.20, identitas HTTP sink live belum ada, rollback belum terpin). Rehearsal dummy: identitas HTTP PASS dummy saja, egress negatif IPv4 9/11, **FAIL 2/11 bocor host 192.168.11.5:22 + gateway 172.30.0.1:80**, IPv6 2/2 tertutup, rollback rehearsal PASS. deV2 tetap 172.20.0.4 egress deny-default check OK |
| 9 | DEFERRED IP statis produksi | Tidak dikerjakan | **Tidak dikerjakan** (residual IP container produksi tidak statis tetap terbuka) |
| 10 | APPROVED inventaris + rencana pemindahan backup C1/C2/C3; eksekusi terpisah; D26/D27 dipertahankan | Inventaris metadata+digest+permission sebelum=sesudah; rencana pindah + rollback tertulis; tanpa eksekusi | **Inventaris + rencana selesai, pemindahan tidak dieksekusi.** C1/C2 stbjkt: 250 direktori, 2.872 berkas, 157.616.213 byte, digest agregat sama baseline audit51, 700/600 root, induk 777 risiko rename terbuka. **C3 laptopgrt: 57 berkas `.bak*`** (koreksi catatan lama 3 berkas), 1.036.718 byte, terbaca user lokal (644/664/775) + mount rw ke container produksi; opsi A ketatkan di tempat / B cabut mount menunggu owner |
| 11 | APPROVED instal APK D34 ZTE khusus uji, preserve queue, label/export redacted; D17 NOT RUN bila tidak aman; tanpa replay/live | APK hash terverifikasi; instal hanya ZTE serial persis; verifikasi timeout/ghost/label/ekspor di device | **BLOCKED: ZTE 320326522265 tidak terhubung** (`adb devices` hanya Sharp SH-C02, TCP 192.168.199.12:5555 no route); tidak dipasang ke perangkat lain. APK SHA256 `bec746a5…` sama audit53/58/59, unit D34 tests=43/0. Instal/UI device **NOT RUN**, **D17 NOT RUN**. Provenance Android: `notif_time` = postTime OS saja, identitas device/event belum terautentikasi, desain capture terstruktur diusulkan belum dibangun |
| 12 | NO-GO sampai seluruh gate relevan terpenuhi; Tripay DEFERRED, D30 REJECTED, D19 owner, D35 berlaku; tracker selaras nomor keputusan; prioritaskan keamanan finansial, provenance Android, authenticated E2E, final freeze/regresi | Status dinyatakan jujur; regresi kanonis + freeze kandidat; E2E terautentikasi dibuktikan atau NOT RUN jujur | **PARTIAL / RELEASE HOLD / NO-GO dipertahankan.** Regresi kanonis beku **warganet 639 PASS / 0 FAIL, deV2 503 PASS / 0 FAIL** (manifest 63 berkas, raw log dihitung ulang lokal, tanpa kegagalan pertama), D35 negatif 3/3 kedua billing, freeze kandidat 09:09–09:10 WIB tercatat. **E2E notify terautentikasi NOT RUN** (kredensial uji terisolasi tidak tersedia; negatif GET 405/POST tanpa secret 401 terukur), D17 NOT RUN |

## 2) P0 Midtrans otoritatif wajib + EXPIRED + containment B (pekerja A)

Keadaan audit59 yang ditutup: env UNSET masih mengizinkan
settlement bertumpu inti bertanda tangan. Sekarang kedua billing:
otoritatif wajib untuk semua transisi finansial (settlement,
capture accept/challenge/deny, pending, expire, cancel, deny);
refund/status tak dikenal karantina manual durable tanpa transisi.
Fetch Status API terautentikasi tanpa lock DB/transaksi terbuka
(harness K3). Konfigurasi aman env container di luar webroot:
`PAYLIST_MIDTRANS_ENV=sandbox|production` wajib eksplisit, kunci
status opsional wajib sama merchant/environment, basis opsional
wajib persis basis resmi, kelas kunci diperiksa terhadap
environment; mock loopback hanya `PAYLIST_MIDTRANS_TEST_MODE=1`
env sandbox. Egress allowlist persis
`https://api.sandbox.midtrans.com` / `https://api.midtrans.com`,
TLS peer+hostname verify, tanpa redirect, `CURLOPT_PROXY=''`,
order_id `rawurlencode`, timeout 3/8 detik. Checkout/callback/
status satu environment (`Config::$isProduction` + snap.js dari
env sama; handler warganet tidak lagi SDK `Notification`).
Validasi respons tanpa mengarang field wajib: order_id, gross
desimal persis (sen integer), transaction_status, status_code,
fraud_status bila dinyatakan; currency/merchant/payment_type/
transaction_id/signature bila hadir wajib cocok. `settlement_time`
vs `transaction_time` dibedakan (H11 karantina, H12 settle).
`transaction_id` otoritatif terikat immutable ke alokasi checkout
(kolom `authoritative_txn_id`); berubah/tanpa binding karantina.
Durable retry queue (payload tanpa signature/secret) backoff
eksponensial maks 12 lalu `quarantined`; mismatch karantina manual
tanpa retry; worker CLI web 403, crash sesudah fetch/commit aman
tepat satu kredit (H2/H3/H5); worker belum dijadwal cron.
`qris_cb_settle` deV2 menolak settlement Midtrans tanpa
`authoritative_verified`. Migrasi idempoten sebelum kode aktif,
backup `.bak-audit60-20261215` di luar webroot, `php -l` bersih,
mode 644, smoke root 302 + notify GET 405 + callback kosong 400 +
worker web 403.

**Sandbox nyata NOT RUN:** kedua staging env UNSET, merchant DB
berkelas production-prefix, key sandbox owner belum
terkonfigurasi; staging fail-closed. Jalur owner: set env sandbox
+ merchant sandbox sama + egress hanya `api.sandbox.midtrans.com`,
uji satu transaksi sandbox end-to-end, catat skema respons apa
adanya sebelum field dijadikan wajib.

EXPIRED staging: settle hanya dana terverifikasi otoritatif +
binding immutable persis + eligible UNPAID/PENDING atau EXPIRED
berkode dalam retensi D36 (snapshot+deadline) + tepat sekali;
ambigu karantina (E1–E4). Transisi expire/cancel juga otoritatif.

Containment B staging default OFF, gate titik bersama rematch,
inventaris jalur duplikat notify/hook kode lahir/rematch operator
semua karantina tercatat nol kredit saat ON, force-match berbukti
tetap jalan, notify pertama + callback tidak diubah B, sweep/cron
rematch tidak ditemukan di staging (produksi wajib verifikasi
ulang). Paket eksekusi produksi per billing + rollback + SLA
operator usulan tertulis di `audit60-p0.md` §3; **belum
dieksekusi, menunggu otorisasi owner per billing**.

Harness pekerja A: **deV2 36 PASS / 0 FAIL, warganet 34 PASS /
0 FAIL** (fixture sintetis, mock loopback mode uji, handler asli,
WA stub mati). Run gagal awal dicatat jujur di laporan pekerja
(backoff `'0'` falsy, fixture EXPIRED, race binding, retry `done`
palsu; warganet `php://input` CLI) — diperbaiki di kode, bukan
assertion dilonggarkan. Simulasi browser penuh checkout sesi +
token Snap NOT RUN. Residue append-only binding/generasi fixture
tercatat (deV2 cb_alloc 31→79, warganet 27→59), bukan bukti
produksi.

## 3) KPI + D36 + fence + 158 klaim (pekerja B)

KPI kohort eligible sintetis (definisi sebelum run: UNPAID
berkode unik, generasi sebelum event, nominal persis unik,
`notif_time` tepercaya terbaru): **60/60 auto-settle (100,00%)
kedua billing, karantina 0, loss/double/wrong/unproven 0**,
rematch ulang tanpa kredit kedua; latensi p50/p95 warganet
115,6/435,3 ms, deV2 275,0/543,6 ms. Target ≥95%/≤5% terpenuhi
pada kohort ini saja; **bukan estimasi produksi/pilot** (Wilson
93,98–100% per billing). Null-rate historis staging tidak dipakai
penyebut. Kohort tidak-eligible 20 event `notif_time` kosong per
billing 20/20 karantina durable, manual release tepat sekali
20/20, waktu sistem p50 64,7 ms/item warganet, 250,6 ms/item
deV2; kapasitas turunan sistem bukan kapasitas operator,
**review manusia ≤24 jam NOT RUN**.

D36: riwayat config efektif append-only, deadline dari config
efektif pada `expired_at` UTC, `mark_expired` eksplisit +
merchant by-ID, tanpa riwayat menutupi fail-closed, backfill
tanpa perpanjangan retroaktif + kedua ditolak, held lestari
(warganet 1, deV2 2), tenant binding `paylist_merchant_tenant`
by-ID konfigurasi billing terautentikasi, lintas-tenant/ambigu/
tak terikat ditolak. Harness **36/0 kedua billing**. **Caller
wiring belum**: pembuat invoice nyata 18/9 berkas masih label,
tabel tenant kosong; urutan aman seed binding disetujui owner
lalu wiring per berkas.

Fence deferred: inventaris writer warganet 57 (gen2 5, belum 52),
deV2 43 (gen2 3, belum 40), hash+mtime per berkas di log;
kredensial runtime nyata masih `ALL PRIVILEGES` (+10 DB dryrun
warganet); fixture terisolasi **24/0 kedua billing** membuktikan
peran lama SELECT-saja ditolak walau writer version 2, runtime
tanpa versi `FENCED-ROLLBACK`, runtime tidak bisa DDL/GRANT/
turunkan fence/INSERT tenant. **Aktivasi min=2 NOT RUN** (min=1).
Rencana least-privilege steady-state tertulis, belum dieksekusi.

158 klaim: **FAIL dipertahankan**, tanpa akses sumber apa pun,
rencana sumber/jendela/keluaran/penghentian menunggu kesepakatan
owner (§1 butir 7).

## 4) Network + backup C1/C2/C3 + Android (pekerja C)

Network 172.30: preflight overlap 0, dependensi terpin 172.20
terukur (compose/extra_hosts/skrip egress host FORWARD posisi 1),
identitas HTTP sink live belum ada. Rehearsal dummy internal:
identitas PASS dummy, egress negatif IPv4 9/11, **FAIL bocor
host:22 + gateway:80 (2/11)**, IPv6 2/2 tertutup, rollback PASS,
smoke produksi/staging 302 sebelum/sesudah. **Migrasi nyata
DIHENTIKAN/NOT RUN** sesuai syarat keputusan 8; syarat lanjut
(a)–(e) tertulis di laporan pekerja C.

Backup: C1/C2 inventaris 2.872 berkas digest sama baseline,
700/600 root, induk 777 risiko rename terbuka, rencana rename ke
induk root-only + verifikasi digest + tanpa symlink. **C3 57
berkas**, terbaca user lokal + mount rw produksi, opsi A
ketatkan di tempat (D27) / B cabut mount + pindah. Pemindahan
tidak dieksekusi, permission sebelum=sesudah.

Android D34: **BLOCKED ZTE tidak terhubung**, APK hash sama,
unit 43/0, instal/UI NOT RUN, D17 NOT RUN, B14/CAPTURE HOLD.
Provenance: postTime OS saja, waktu provider tidak terstruktur,
device label editable, secret rute bukan identitas device/event,
dedupe `pkg|postTime|amount|hashCode32(prefix40)` berisiko dobel
update + tabrakan prefix, clock skew belum ditolak client;
desain capture terstruktur + tanda tangan per-device diusulkan,
belum dibangun.

## 5) Regresi kanonis + E2E + freeze (pekerja D)

Suite beku salinan audit59 (63 berkas, manifest sha256
`93067cf7…`, assertion tidak diubah; hanya label run + pin
`SHA_MATCH` kandidat audit60), dijalankan sesudah pekerja A/B/C
selesai, satu suite penuh per billing berurutan: **warganet
639 PASS / 0 FAIL** (d20 179, cross 97, x4c 132, mt 82,
manual-a41 62, manual-a42 43, containment 44), **deV2 503 PASS /
0 FAIL** (d20 170, x4c 108, mt 100, manual-a41 70, manual-a42 11,
containment 44); raw log dihitung ulang lokal persis, tanpa
kegagalan pertama. Purge-orphan tidak dijalankan; residu
append-only bertanda terisolasi tercatat tanpa purge
(callback_allocations warganet 59/deV2 79 tidak bertambah selama
regresi, generations 1025/717, event_claims 55/73); per-row
nonfixture identik, 918/919/920 identik. D35 negatif 3/3 kedua
billing, D34 unit tests=43/0. **E2E notify terautentikasi NOT
RUN** (tanpa kredensial uji terisolasi, secret tidak ditebak;
negatif 405/401 terukur), **D17 NOT RUN**. Freeze kandidat
09:09–09:10 WIB: container/image/network, SHA berkas kandidat
(warganet match `cc9a85d3…`, callback `bf64ba97…`, status-handler
`a13bb7cb…`, kode_unik_alloc `de17092b…`; deV2 match `3ae764de…`,
callback `79255f7d…`, status-handler `4ab13984…`), skema/trigger
hash, fence min=1, env Midtrans UNSET, firewall hash, smoke
302/405 — rincian di `audit60-regresi.md` §4. Network 172.30
tidak terpasang di freeze.

## 6) Residual jujur / NOT RUN / keputusan owner

1. **Containment B produksi belum dieksekusi** (gate staging
   default OFF); paket menunggu otorisasi owner per billing +
   SLA; first-delivery residual terbuka di luar B.
2. **Sandbox Midtrans nyata NOT RUN**: key/merchant sandbox owner
   belum terkonfigurasi, staging fail-closed karantina+retry;
   worker retry belum dijadwal cron; env UNSET checkout masih
   token production.
3. **KPI kohort sintetis 100% bukan estimasi produksi**; kohort
   lebih besar/beragam + **review manusia ≤24 jam NOT RUN**.
4. **D36 caller wiring belum** (18/9 pembuat invoice, tenant
   kosong); held tanpa deadline lestari.
5. **Fence min=2 NOT RUN**; inventaris belum-gen2 52/40;
   kredensial runtime nyata `ALL PRIVILEGES`.
6. **158 klaim FAIL dipertahankan**, menunggu kesepakatan
   sumber + jendela owner; tanpa akses sumber.
7. **Migrasi network nyata DIHENTIKAN**, rehearsal dummy saja,
   **FAIL host/gateway 2/11**; identitas sink live belum ada.
8. Backup C1/C2/C3 pemindahan belum dieksekusi; **C3 57 berkas**
   terbaca lokal + mount rw produksi; induk C1/C2 777 terbuka.
9. **APK D34 BLOCKED ZTE tidak terhubung**; provenance Android
   postTime-saja tanpa identitas terautentikasi; desain capture
   belum dibangun.
10. **E2E notify terautentikasi NOT RUN, D17 NOT RUN**; IP statis
    produksi DEFERRED; residu fixture append-only staging
    menunggu kebijakan retensi owner.
11. Merge/pilot/capture/replay/live send/deploy produksi: tidak
    diotorisasi, tidak dilakukan. Tripay DEFERRED/D30 REJECTED,
    D19 owner, D35 berlaku, B14/CAPTURE false.

Status akhir: **PARTIAL / RELEASE HOLD / NO-GO** sampai seluruh
gate relevan terpenuhi dan owner memberi GO/NO-GO. Mohon
**re-audit independen terarah** atas bundle audit60 ini terhadap
keputusan owner `7719960275` dan audit independen `7719329178`:
periksa mapping 12 keputusan + acceptance criteria §1, klaim
harness pekerja A 36/0 + 34/0, KPI 60/60 + D36 36/0 + fence 24/0,
rehearsal network FAIL 2/11, C3 57 berkas, regresi **639 PASS /
0 FAIL + 503 PASS / 0 FAIL**, dan seluruh residual/NOT RUN §6
apa adanya tanpa menaikkan status.
