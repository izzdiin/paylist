# Audit98 — Checklist gerbang operasional MVP (satu SHA kandidat)

Tanggal: 19 Des 2026. Bahasa: Indonesia. Tanpa arsitektur baru.

## Kandidat persis

- **SHA kandidat: `d8539e730e26a1afb679cba6dc826c5faa299452`** (PR #8 head audit97, draft).
- PR #7 pendamping tidak berubah: `58a1bd397c5ab758a730daa68467c07c19a28a33` (draft).
- Re-audit audit97: `~/workspace/pl28d-work/a07-merge/review-7860676010.txt`
  (review atas komentar Muse #7860638948 / #7860648812). Manifest audit97
  SHA256 `cc0017beafa47597c8b310f9b4a3a5f056c1709ee05a833b975c7498e8df1bd2`,
  6/6 berkas cocok hitung ulang auditor, harness diulang auditor 71/71 rc=0.
- **Status keseluruhan: NO-GO / RELEASE HOLD, release OFF.** Checklist ini
  bukan GO, bukan izin merge/deploy/pilot/jendela/provisi/DDL/capture/replay/charge.
- Bukti audit93–96 berada pada head masing-masing dan terbawa ke kandidat ini
  sebagai artefak beku; PASS di bawah selalu dibatasi scope-nya (iso/staging/
  sintetis). PASS model **tidak** berarti gerbang operasional aktual lulus.
- Containment B ON, checkout staging OFF, release OFF (audit95–97).

Definisi status: **PASS** = terbukti pada scope yang tertulis;
**BLOCKED** = prasyarat/izin yang diketahui belum terpenuhi;
**UNKNOWN** = belum terverifikasi (bukan gagal, bukan lulus).

## Checklist

| # | Gerbang | Status | Bukti (audit + SHA kandidat `d8539e73…`) | Pemilik keputusan | Langkah berikut |
|---|---|---|---|---|---|
| 1 | Pembekuan artefak kandidat | PASS | Re-audit97: A96→A97 1 commit, 7 penambahan hanya di `audit97/`, 6/6 SHA256 cocok, manifest `cc0017be…`; C/D finansial dan Android aktual tidak disentuh, nol P0 produksi baru dari delta (bukan jaminan keamanan runtime) | Owner (freeze) / auditor | Bekukan; delta kecil hanya untuk blocker MVP terbukti; regresi tiap delta; stop/isolasi/revert bila P0 finansial/keamanan aktual muncul |
| 2 | Marker/principal: trigger tolak ubah nyata non-writer 20/20 kolom + 10 identitas, cabut grant notify | PASS (iso) | Audit94-A 76/0 run3 (basis head `16fa9739`); terbawa beku ke `d8539e73…` | Muse (bukti) / auditor (re-audit) | Tidak diulang; validasi ulang hanya pada provisi aktual (gerbang 17) |
| 3 | Marker byte-equality (mutasi setara-collation ditolak) | PASS (iso) | Audit95-C 62/0 run4, trigger sha256 `53033a6c…e0c5`; celah lama 47/52 direproduksi dulu | Muse / auditor | Collation host aktual tetap gerbang 17 |
| 4 | Checkpoint bootstrap BLOCK (pin provisi, established hilang = BLOCK, tanpa auto-create) | PASS (lokal+iso) | Audit94-B 35/0 lokal + 11/0 PHP asli iso laptopgrt2; authority `c88fd4d1…2148` | Muse / auditor | Flip bootstrap→established aktual = gerbang 18 |
| 5 | Gabungan final MariaDB dua billing (trigger+principal+authority+sink, invarian 918/919/920) | PASS (iso) | Audit95-D 55/0 run3, MariaDB iso 10.11.14 TLS; audit93 gabungan 47/0 + checkpoint 41/0 & 48/0 | Muse / auditor | Jangan ulang suite model; kesesuaian versi host aktual = gerbang 17 |
| 6 | Backup atomik no-clobber + marker `.complete` fail-closed + validator konsumen | PASS (harness iso) | Audit95-A 20/0; audit96-A 25/0 (`.prepared`→`.complete` sesudah readback cocok, validator tolak 8/8 negatif); re-audit96 menerima backup sempit ISO | Muse / auditor | Integrasi standby aktual = gerbang 7; rclone/mysqldump nyata NOT RUN |
| 7 | D1 backup standby: publisher eksklusif + backend immutable + input immutable berpasangan di bawah sync lock, satu publish terenkripsi teramati + restore iso SQL/invarian | BLOCKED | Audit93 backup segar PASS (restore iso 25 dtk, invarian identik) tetapi tabrakan cron 04:30 BLOCKED; audit94-C flock desain 7/0 penerapan BLOCKED; audit95/96 penerapan standby BLOCKED. Owner #7860327863 sudah menyetujui bersyarat (ditegaskan re-audit97) | Owner (syarat) / Ridwan (backup operator) / Muse (eksekusi terbatas) | Laporkan kesiapan aktual tiap prasyarat; bila terpenuhi, integrasi standby-only terbatas + satu publish teramati + restore iso; bila tidak, sebut prasyarat persis yang gagal — jangan minta persetujuan duplikat. Pertahankan retention/cron/sync dan semua arsip lama |
| 8 | Ingress hold-only 503 (nol capture/jurnal/replay, direct-origin sintetis 403, config korup fail-closed) | PASS (iso sintetis) | Audit94-D 42/42; audit95-B 60/60; hold eksternal produksi audit93 FAIL/ABSENT | Muse / auditor | Host/path aktual + direct-origin aktual = gerbang 16 |
| 9 | Response-loss sender sintetis (retry hanya hold terverifikasi, ack hanya durable, ambigu→`manual_review`, nol blind resend) | PASS (iso sintetis) | Audit96-B 59/59; 16 enqueue: 3 acked/13 manual_review komposisi FI — bukan KPI pembayaran | Muse / auditor | Kontrak sender nyata = gerbang 11 |
| 10 | Provenance hold (sinyal hold hanya dari proxy pre-forward; upstream 503/body-hold→502 non-hold, tanpa resend) | PASS (iso, diterima sempit) | Audit97-A 71/71 (basis 59/59 + 12 cek baru), diulang auditor 71/71 rc=0 pada `d8539e73…`; temuan model provenance ditutup re-audit97. Residual: X-Ack palsu tak terbedakan proxy | Auditor (diterima) | Model tetap non-deployable; jangan tambah fitur/arsitektur sintetis; provenance/TLS/auth aktual = gerbang 16/18 |
| 11 | Custody sender nyata: listener g57 (build/versi, antrean, retry/ACK, battery optimisation, akses notifikasi, durabilitas) | BLOCKED | Audit95–97: custody g57 BLOCKED belum terbukti. Preflight audit97-B: heartbeat hidup kedua billing (terakhir 11:09:08 WIB 19 Des) — re-audit97: heartbeat ≠ custody durabel/ID stabil/routing per-device | Owner (fakta perangkat) / Muse (inventaris) | Inventaris teredaksi berbantuan owner: build/versi terpasang, tiap rute logis/provider/target, status+jumlah antrean, kontrak retry/ACK; tanpa secret URL/payload. APK beku, antrean tidak disentuh |
| 12 | Pemetaan rute 4 vs 3 (termasuk myBCA recorder-only) | UNKNOWN | Audit97-B: v2New ±8 hb/jam (2 rute), warganet ±4 hb/jam (1 rute), rute ke-4 myBCA ke `catat.php` di-ack tanpa dicatat. Re-audit97: penjelasan masuk akal, **belum terpetakan penuh** sampai owner mengonfirmasi tiap rute; myBCA recorder-only bukan settlement pembayaran | Owner (konfirmasi rute) | Owner konfirmasi tiap rute logis; laporkan VERIFIED/UNKNOWN/langkah berikut |
| 13 | Custody Midtrans: dashboard callback routing + horizon retry, keys/URL notifikasi | UNKNOWN | Audit97-B: prod tanpa flag `PAYLIST_MIDTRANS_*`, `isProduction=true` hardcoded; custody dashboard/keys/URL UNKNOWN. Re-audit97: Midtrans production diizinkan owner, jangan tuntut migrasi sandbox | Owner (bukti read-only dashboard) | Verifikasi routing callback + horizon retry lewat bukti read-only terotorisasi owner; tanpa charge/callback live, tanpa nilai secret |
| 14 | Pemisahan checkout legacy produksi vs release Paylist | UNKNOWN | Audit97-B: checkout OFF hanya staging deV2. Re-audit97: `isProduction` hardcoded + tak ada toggle **tidak** membuktikan checkout produksi OFF; checkout existing tidak boleh dimatikan sembarangan | Owner / Muse (read-only) | Buktikan perilaku rute khusus-Paylist fail-closed saat cutover tanpa merusak checkout existing; jangan klaim produksi OFF dari bukti staging |
| 15 | Eksklusi topup dari jalur Paylist | BLOCKED | Audit93–96: topup UNKNOWN NOT RUN. Audit97-B: topup v2New mati (stub pensiun mitra); topup warganet hidup lewat jalur `payment` layanan `TopUp-Saldo`. Re-audit97: jalur bersama ⇒ eksklusi **belum terbukti** dari ketiadaan endpoint khusus; ini blocker cutover material | Muse (telusur read-only) / owner (izin uji staging bila perlu) | Telusuri cabang existing read-only; buktikan eksklusi efektif atau penerimaan staging sintetis terfokus tanpa efek saldo/pembayaran nyata. Tanpa rewrite topup/billing, tanpa penonaktifan, tanpa uji live |
| 16 | Ingress aktual: rute host/path produksi, penutupan direct-origin efektif, drain/in-flight barrier, target terverifikasi + recovery | BLOCKED | Audit94/95: host/path aktual, direct-origin aktual, retry pengirim nyata terhadap 503 belum terbukti. Audit97-B: kontainer prod listen `0.0.0.0` (4660/3100, MariaDB 3306), vhost tanpa ServerName — re-audit97: listen all-interface ≠ bukti paparan publik; direct-origin dari luar tunnel tidak di-probe | Muse (inventaris read-only) / owner (izin provisi terpisah) | Inventaris firewall/tunnel routing + grant ter-scope read-only (ringkasan teredaksi, tanpa secret/probe endpoint); drain/direct-origin/target/recovery tetap gerbang sebelum provisi |
| 17 | Inventaris marker existing + collation + grant host aktual; validasi trigger/grant/authority pada MariaDB 10.5 terisolasi | UNKNOWN | Audit95-C: collation host belum diverifikasi live. Audit97-B: collation `utf8mb4_general_ci` v2/deV2/warganet; user aplikasi ALL PRIVILEGES skemanya, `paylist_migrator_wg` terbatas; checkpoint/marker/trigger/hold/drain belum ada di prod. Re-audit97: inventaris marker wajib agregat terbatas baris existing (dedupe/note/payload), bukan hanya ketiadaan tabel bernama marker; iso memakai MariaDB 10.11 vs host aktual 10.5.28 | Muse (read-only + iso 10.5) / owner (izin provisi) | Agregat marker existing terbatas + inventaris grant; sebelum provisi terotorisasi, validasi trigger/grant/authority kandidat persis pada 10.5 terisolasi yang cocok (terarah; bukan upgrade PHP/DB). Tanpa DDL/provisi sekarang |
| 18 | Provisi sink off-host nyata + principal/trigger host aktual (TLS+CA terpin, append-only, rotasi kunci, username writer unik, host/SSL persis, cabut tulis pool web, pin hash sink/authority, larangan binary/config lama release-enabled) | BLOCKED | Audit93–95 residual: provisi sink/principal/trigger host aktual belum ada; audit97-B mengonfirmasi belum ada di prod. Re-audit97: grant lebar existing + tak ada trigger/sink adalah prasyarat deployment, bukan temuan baru A97 | Owner (keputusan provisi ter-scope terpisah) / Muse | Minta keputusan provisi/jendela terpisah hanya sesudah prasyarat gerbang 7, 11–17 siap; tidak sekarang |
| 19 | Rekonsiliasi `manual_review` nyata: owner operator + SLA teratifikasi, prosedur resume/rekonsiliasi | BLOCKED | Audit95/96: ambigu→manual_review terbukti sintetis (owner `operator-rekonsiliasi-iso`, SLA 24 jam sintetis); owner/SLA nyata belum diratifikasi, semantik resume belum teratifikasi | Owner (ratifikasi operator+SLA) | Ratifikasi operator rekonsiliasi + SLA + prosedur resume sebelum cutover; angka antrean sintetis audit97 (20 item, 5 acked/15 manual_review) bukan KPI pembayaran |
| 20 | Merge / deploy / pilot / capture / jendela produksi | BLOCKED | Audit93–97 + re-audit97: NO-GO / RELEASE HOLD, release OFF; kedua PR draft; nol otorisasi baru dari review | Owner (GO terpisah) | Satu checklist ini + SHA kandidat persis disampaikan; gerbang belum selesai tetap BLOCKED; keputusan provisi/jendela ter-scope terpisah hanya bila prasyarat siap |

## Urutan kritis berikut (re-audit97, bukan audit model lagi)

1. Lanjutkan inventaris read-only D2 yang sudah disetujui; minta ke owner
   hanya fakta perangkat/dashboard yang hilang (gerbang 11–14), tanpa nilai
   secret. Laporkan ringkas VERIFIED / UNKNOWN / langkah berikut + izin
   persis yang hilang bila ada.
2. D1 backup (gerbang 7): laporkan kesiapan aktual prasyarat standby;
   persetujuan bersyarat owner #7860327863 sudah ada — jangan minta ulang.
3. Telusur eksklusi topup warganet read-only (gerbang 15) dan inventaris
   firewall/grant/marker-existing (gerbang 16–17) sebagai bagian D2.
4. Jangan perluas audit ke billing/infrastruktur tak terkait, jangan ulang
   suite model, jangan refactor C/D/Android yang sudah lulus.

## Yang tidak diklaim

- Tidak ada gerbang operasional aktual (custody, ingress aktual, provisi,
  topup, checkout produksi, drain, direct-origin) yang PASS pada kandidat
  `d8539e730e26a1afb679cba6dc826c5faa299452`.
- Heartbeat, listen `0.0.0.0`, ketiadaan tabel marker, ketiadaan endpoint
  topup khusus, dan checkout OFF staging masing-masing **tidak** membuktikan
  custody, paparan publik, ketiadaan marker existing, eksklusi topup, atau
  checkout produksi OFF.
