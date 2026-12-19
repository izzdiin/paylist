# Audit103 — Matriks gerbang MVP satu SHA kandidat

Tanggal: 19 Des 2026. Bahasa: Indonesia.
Kandidat persis: head **`c62ee1056a75977638808c0e9deed2f39199c991`**
(audit102, A101→A102 satu commit evidence-only), manifest
`6c81c7a17e308ece4d00918fc4fabd9403e595dc9c08958e8624da5e1383f82c`,
66/66 berkas cocok hitung ulang auditor re-audit
`review-7866143408.txt` + `review-7866145254.txt`.
Status keseluruhan **NO-GO / RELEASE HOLD, release OFF**.
Matriks ini bukan GO, bukan izin merge/deploy/provisi/pilot/
capture/replay/charge. PASS selalu terbatas scope tertulis;
PASS-iso tidak berarti gerbang operasional aktual lulus.
Zero-new-P0 adalah gerbang, bukan klaim keamanan absolut.

Definisi: **PASS-iso** = terbukti di iso/staging sintetis pada
kandidat ini; **BLOCKED** = prasyarat/izin diketahui belum
terpenuhi; **UNKNOWN** = belum terverifikasi (bukan lulus, bukan
gagal).

| # | Gerbang | Status | Bukti pada SHA `c62ee105…` | Pemilik keputusan | Langkah berikut terkecil |
|---|---|---|---|---|---|
| 1 | R1 hash tuple kanonis penuh (false-ACK candidates/snapshot tertutup) | PASS-iso | R1 99/0; principal 66/0 R8g/h + v2 62/0 N13/N14 mutasi = 500 park, tuple pulih 200; diterima re-audit scope iso terintegrasi segar | Auditor (diterima) | Regresi wajib hanya bila kode/role efektif berubah |
| 2 | R2 poisoning INSERT watch langsung tertutup kontrak prosedur tervalidasi | PASS-iso | R2 126 PASS/10 VULN fase lama; prosedur account tetap WG `warganet`/v2 `netter-shopeepay`, definer terpisah wajib; diterima re-audit scope iso | Auditor (diterima) | Sama seperti #1; custody principal kompromi tetap #10 |
| 3 | Paritas v2 duplicate-ACK + revoke raw-key | PASS-iso | v2 62/0 MariaDB 10.5.28 dua fase, revoke dua SELECT mentah lalu jalur view hijau | Auditor (diterima) | Buktikan ulang hanya di provisi aktual #6 |
| 4 | Suite terintegrasi satu kandidat (principal/gabungan/topup/v2) | PASS-iso | 66/0 + 57/0 + 45/0 + 62/0, WG 10.11.14/v2 10.5.28, invarian seed 918/919/920, cleanup 0; jangan jumlahkan tumpang tindih | Muse/auditor | Tidak diulang wholesale; regresi terarah per delta |
| 5 | **M1 migrasi state-aware** segar A94→A102 + parsial A101→A102 konvergen persis, interupsi/rerun, rollback aman, postcondition SHOW CREATE/grant/CURRENT_USER | PASS-iso (staging apply BLOCKED) | Audit103 `m1.md`: satu skrip `migrate-a102.py`, harness run6 PASS=71 FAIL=0 VULN_PRA=1, definisi+grants+account_locked fresh=existing persis, interrupted/rerun/rollback-park terbukti. Alternatif basi audit102.md dihapus. Preflight: staging WG aktual segar tanpa delta (18:43 WIB) | Auditor (re-audit M1) / owner (izin staging apply) | Re-audit M1; staging apply hanya sesudah gerbang #6 + izin eksplisit owner |
| 6 | Provisi staging aktual: delta+definer non-login+principal scoped, checkout OFF, fingerprint skema/grant/manifest, drift versi/collation/bigint ditutup | BLOCKED | Preflight: staging WG MariaDB 11.8.9 (belum teruji), skema uca1400, `matched_id_pelanggan` bigint, nol principal/definer/rutin kandidat, pool lebar+EXECUTE, nol REQUIRE SSL, `account_locked` tidak ada di 11.8.9; checkout WG staging OFF terverifikasi segar. deV2 segar UNKNOWN (audit98 11:17 saja) | Owner (izin provisi staging eksplisit + preflight ditandatangani) | Sesudah #5 hijau: preflight tersanitasi persis (hash skema, SHOW GRANTS, manifest runtime, image ID), lalu provisi staging terkopling kode+delta, release OFF |
| 7 | Containment grant lebar pra-ada: notify hold-only, REVOKE/filter ekonomi/kontrol, negatif mutasi langsung + positif hold | BLOCKED | Peta usulan audit103 `preflight.md` §2 (payment/proforma/pelanggan/mitra UPDATE, ledger/outbox INSERT, v2 merchant/tombstone/generasi/retensi tulis). Nol REVOKE diterapkan, nol uji principal aktual | Owner (setujui scope grant) / Muse (bukti iso/staging) | Uji iso per REVOKE bersyarat, jangan cabut menebak; termasuk cabut tulis pool web umum atas ops/marker |
| 8 | Receipt claims: grant aktual + jalur valid/duplikat di bawah principal notify | UNKNOWN | Kandidat: notify hanya SELECT view hash, tanpa INSERT klaim (sengaja); staging WG 0 baris, nol grant tabel/kolom, pool lebar memegang INSERT. Klaim sah writer + duplikat ACK + negatif INSERT langsung notify belum teruji aktual | Muse (uji) / owner (kontrak klaim bila auto-apply kelak) | Uji tiga jalur itu di iso/staging; tanpa INSERT mentah baru |
| 9 | Topup WG masuk cakupan / eksklusi terbukti | BLOCKED | Audit98: eksklusi terbukti tidak ada, jalur bersama aktif (12 PAID berkode). Audit99 FAIL bigint, audit100 patch varchar PASS iso, tetapi staging live masih bigint (preflight 18:43) | Owner (cakupan topup) | Keputusan masuk/eksklusi + DDL varchar di migrasi staging #5/#6 + acceptance sintetis topup |
| 10 | Custody g57: pkg aktual (termasuk `id.co.shopee.pay`), account/merchant/provider per rute, battery/notifikasi, antrean | UNKNOWN | Terakhir inventaris owner 18 Des 19:10 v2.3, antrean bersih, 4 rute; pkg Shopee + pemetaan rute + battery/notifikasi belum terbukti; heartbeat ≠ custody | Owner (fakta perangkat read-only) | Inventaris terkecil `preflight.md` §3.1, hold-only tanpa live capture |
| 11 | Midtrans custody dashboard + checkout OFF | UNKNOWN (policy jelas) | Owner: production diizinkan, sandbox bukan prasyarat, checkout OFF staging terverifikasi WG segar + deV2 audit98, tanpa live charge. URL notifikasi/retry horizon/keys custody UNKNOWN | Owner (bukti dashboard read-only) | URL notifikasi + retry kedua merchant, tanpa nilai keys |
| 12 | Ingress aktual: tunnel/NAT, direct-origin tertutup, drain/hold eksternal | BLOCKED | Hold/provenance PASS-iso saja; ingress dashboard + NAT UNKNOWN, firewall host tidak membatasi sumber (audit98), staging listen 0.0.0.0 segar | Owner (bukti dashboard/NAT) / Muse (inventaris) | Ekspor teredaksi ingress + port-forward; penutupan direct-origin eksplisit saat provisi |
| 13 | Principal/marker/sink/checkpoint provisi aktual (host/TLS/writer unik) | BLOCKED | Model PASS-iso (marker 76/0+62/0, bootstrap 35/0, gabungan 55/0 audit94/95 terbawa); aktual nol principal/marker/sink, kolom log produksi belum lengkap | Owner (keputusan provisi terpisah) | Hanya sesudah #5–#12 siap; bukan sekarang |
| 14 | Backup standby A100-B (terpisah dari kandidat) | BLOCKED | Patch permission PASS iso 42/0 belum diterapkan; publish STOP writer eksklusif tidak terbukti; arsip 18 Des belum restore-test; RPO off-host terverifikasi tidak ada. A102 nol perubahan backup | Owner (dua izin sempit terpisah) / Ridwan (backup operator) | (a) apply permission-only independen, (b) ambil arsip 18 Des read-only ke restore iso privat — masing-masing izin owner eksplisit; tanpa upload/purge/retensi/cron baru |
| 15 | Migrasi WG produksi + DDL/port, jendela cutover | BLOCKED | Kolom log produksi belum lengkap, grant lebar `%`, topup blocker, ingress/custody belum; jendela malam tidak dikejar (keputusan owner) | Owner (jendela + GO terpisah) | Sesudah gerbang staging terbukti; tidak ada reschedule otomatis |
| 16 | Operator/SLA rekonsiliasi `manual_review` + backup operator | BLOCKED | Model sintetis SLA 24 jam; operator utama owner + backup Ridwan tercatat 18 Des, SLA/prosedur resume nyata belum diratifikasi operasional | Owner (ratifikasi) | Ratifikasi operator+SLA ≤24 jam+prosedur resume sebelum cutover |
| 17 | Merge/pilot/capture/release | BLOCKED | Kedua PR draft, release OFF, nol otorisasi merge/pilot/capture dari re-audit | Owner (GO eksplisit) | GO hanya sesudah #5–#16 terbukti pada satu SHA yang sama |

Di luar matriks (tidak dibuka): fitur baru, refactor infra/
billing luas, audit model sintetis baru, ekspansi backup.

## Keputusan owner terkecil (daftar persis, tanpa pengulangan)

1. **Re-audit M1** (bukti iso audit103 PASS=71/0 sudah ada).
   Provisi staging tetap kondisional: re-audit M1 hijau +
   grant scoped ter-review + staging terisolasi/checkout
   OFF + izin eksplisit owner + preflight ditandatangani.
2. **Scope containment grant §2 preflight**: setujui daftar
   REVOKE/filter bersyarat bukti (termasuk pilihan v2 proforma
   kolom-matcher vs pindah writer, dan merchant/retensi/generasi
   tulis keluar dari notify) — atau nyatakan residual diterima
   tertulis terbatas waktu. Tanpa keputusan ini gerbang #7 tetap
   BLOCKED.
3. **Cakupan topup WG**: masuk cutover atau eksklusi bergate
   terbukti staging (gerbang #9).
4. **Fakta custody terkecil**: inventaris g57 read-only (pkg
   persis termasuk Shopee, rute→provider/account/merchant,
   battery/notifikasi, antrean) + bukti dashboard Midtrans
   (URL notifikasi/retry, tanpa keys) + ingress tunnel/NAT
   teredaksi (gerbang #10–#12). Fakta, bukan izin live.
5. **Backup A100-B dua izin sempit terpisah**: (a) apply
   permission-only standby, (b) ambil arsip 18 Des read-only
   untuk restore iso privat. Publish tetap STOP; jangan waive
   diam-diam (gerbang #14).
6. **Ratifikasi operator/SLA** rekonsiliasi + prosedur resume
   (gerbang #16). Operator utama owner, backup Ridwan sudah
   tercatat; yang kurang ratifikasi SLA/prosedurnya.
7. **GO owner eksplisit** — hanya sesudah #5–#16 matriks terbukti.
   Belum diminta sekarang; produksi/pilot tetap NO-GO.

Tidak ada keputusan lain yang dibutuhkan dari owner pada tahap
ini. Semua gerbang BLOCKED/UNKNOWN di atas tetap demikian sampai
bukti/keputusan persisnya ada; dokumen ini tidak menaikkan status
apa pun.
