# Audit64 — A Aquos BLOCKED tak terjangkau, B Sender.kt selesai PR draft #9, port tidak jalan, HOLD sempit kaki APK B4

**Tanggal:** 15 Desember 2026. **Status: PARTIAL / RELEASE HOLD /
NO-GO — HOLD sempit hanya kaki APK B4, bukan RELEASE APPROVED.**
Audit64 menjalankan keputusan owner 15 Des 17:53 WIB: **A** kaki
APK B4 via Sharp Aquos V, **B** perbaikan lifecycle Sender.kt
sebagai backlog prioritas tinggi (bukan syarat rilis), **C**
(terima HOLD apa adanya) **ditolak owner**. Hasilnya: (A)
**BLOCKED sebelum mutasi apa pun** — Aquos tidak terjangkau lewat
SSH Termux/Tailscale maupun ADB (§2); (B) **selesai** sebagai PR
draft #9 branch `fix/sender-lifecycle-audit64` head `4c517563`,
unit test 50/0, tanpa APK baru dipasang (§3); port kandidat
**TIDAK dijalankan** karena syarat B4 APK PASS belum terpenuhi
(§4). B4 tetap **HTTP PASS / APK BLOCKED**, D17 tetap **NOT RUN**.
Tanpa merge, port, pilot, capture, replay, fixture, route uji,
atau kirim live dalam audit64; produksi tidak diubah pekerjaan
ini dan containment B produksi kedua billing tetap berlaku,
residual first-delivery P0 tetap terbuka. B14 dan
CAPTURE_TO_ROOM_READY tetap false. Tripay tetap DEFERRED di luar
MVP, D19 owner. Log 918/919/920 lestari.

Berkas bundle: `audit64.md` (ini), `audit64-aquos.md` (pekerja A,
probe Aquos read-only), `audit64-sender.md` (pekerja B, lifecycle
Sender.kt + PR draft #9). Artefak lokal teredaksi:
`audit64-work/` — tidak diterbitkan.

## 1) Matriks closure B1–B6

| Butir | Status audit64 | Bukti / alasan |
|---|---|---|
| B1 env Midtrans eksplisit, checkout fail-closed; fee VA 4.440; Status API production read-only | **PASS** staging (audit62, tidak berubah) | Env production + checkout OFF kedua staging, fee VA selaras, Status API warganet read-only PASS; kanal Midtrans v2New NONAKTIF di luar scope MVP |
| B2 timestamp bukan bukti beda; linkage+waktu; monoton; EXPIRED sesudah deadline | **PASS** staging (audit62) | Harness A61D 24/0 kedua billing pada kandidat beku |
| B3 retry worker terjadwal + lease atomik + env kanonis | **PASS** staging (audit62) | A61D 24/0 + harness audit60 34/0 warganet, 36/0 deV2 |
| B4 E2E terautentikasi + dedupe + regresi final | **HTTP PASS / APK BLOCKED**; regresi agregat **639/0 provenance campuran** audit63, deV2 **503/0** audit62, keduanya tidak diulang | Kaki APK: ZTE BLOCKED audit63, Aquos BLOCKED audit64 (§2); B4 bukan PASS penuh |
| B5 instal D34 ZTE label/ekspor; D17; provenance | **PASS sebatas audit61**; D17 **NOT RUN**; provenance **FAIL → backlog** | Tidak berubah audit64 |
| B6 containment B / port kandidat produksi + first-delivery | **PASS containment B kedua billing** (audit62, tetap berlaku); **port kandidat TIDAK dijalankan**; residual first-delivery **tetap terbuka (P0)** | §4; syarat port B4 APK PASS belum terpenuhi |

Satu-satunya penahan material yang tersisa adalah kaki APK B4
(BLOCKED) beserta D17 NOT RUN. Pekerjaan B (§3) adalah backlog
prioritas tinggi atas keputusan owner, **bukan syarat rilis** dan
tidak mengubah matriks di atas.

## 2) A — Aquos BLOCKED sebelum mutasi apa pun

Rincian di `audit64-aquos.md`. Probe read-only 15 Des
17:54–17:56 WIB:

- **SSH Termux/Tailscale FAIL, 4 percobaan** ke
  `u0_a557@100.107.63.71:8022` (kunci `~/.ssh/muse_phone`,
  StrictHostKeyChecking, jalur CONNECT proxy yang terbukti hidup
  3 Nov dan 9 Des): proxy menutup koneksi pada tahap CONNECT
  sebelum banner SSH, rc=255 keempatnya. Penyebab persis tidak
  dapat dibedakan dari VM (Tailscale Aquos mati / sshd Termux
  mati / perangkat mati atau offline); socket LocalAPI
  tailscaled VM `Connection refused` sehingga status peer tidak
  terbaca — itu bukan bukti Aquos mati. Tidak ada autorecover
  Tailscale dijalankan.
- **ADB via laptopgrt2: Aquos absen.** SSH laptopgrt2 hidup;
  `adb devices -l` hanya menunjukkan ZTE 9047 serial
  `320326522265`. Aquos SH-C02 tidak ada di USB laptopgrt2. ZTE
  tidak disentuh sama sekali untuk uji.
- **Staging tidak disentuh**: container `warganet-staging` Up,
  hanya `docker ps` + `ls`. Tidak ada route diubah, kredensial
  uji dibuat, poster/fixture dijalankan, endpoint staging
  disentuh, replay/kirim live/charge nyata. Versi/hash APK,
  snapshot antrean, listener aktif: **NOT RUN** karena perangkat
  tidak terjangkau — tidak diklaim dari ingatan. Log 918/919/920
  lestari apa adanya (`logged`, `amount=NULL`,
  `applied_at=NULL`).

Jadi kaki APK B4 tetap **BLOCKED**, kali ini karena perangkat
bersih yang ditunjuk owner tidak terjangkau, bukan karena antrean
kotor seperti ZTE audit63. Guard tidak diakali, ZTE tidak
dipakai sebagai pengganti.

## 3) B — Lifecycle Sender.kt selesai, PR draft #9 (backlog, bukan syarat rilis)

Rincian di `audit64-sender.md`. Masalah audit63: item `single`
yang rutenya hilang/dinonaktifkan/belum lengkap dihapus permanen
(`Sender.kt:944-945` lama), heartbeat kedaluwarsa dibuang tanpa
catatan durable. Perbaikan (Sender.kt +127/−11, Store.kt +50/−0,
StoreSenderTest.kt +288/−0 dari kandidat lokal; diff branch
terhadap base memuat sinkronisasi D34 audit53 + audit64 sekaligus
karena `app/` di branch tertinggal — dinyatakan eksplisit di
bukti pekerja B):

- Rute hilang/dinonaktifkan/belum lengkap → item **ditahan
  (held)** sebagai karantina transien durable tercek;
  attempts/last_error/last_try tidak berubah, tidak ada POST,
  item tidak dihapus, flush berulang tidak mengubah apa pun dan
  tidak membanjiri log; item held tidak memblokir item eligible
  lain.
- Rute aktif+lengkap lagi → hold dicabut durable tercek sebelum
  POST; sukses menghapus tepat sekali, gagal jaringan/5xx antre
  lagi dengan dedupe_key yang sama.
- Heartbeat kedaluwarsa: selama rute nonaktif ikut ditahan utuh;
  sesudah rute aktif tidak dikirim basi dan tidak dibuang
  diam-diam — dilepas hanya sesudah catatan durable
  `expired_heartbeats` (kunci terpisah, tanpa secret/URL/payload,
  upsert idempotent, cap 100) tersimpan tercek; pencatatan gagal
  → tetap terkarantina terlihat.
- Evidence hold immutable D34 tetap diperiksa paling awal dan
  tidak disentuh; kontrak terminal single lama (2xx tanpa match
  dan 4xx terminal terlihat, hanya 5xx/jaringan retryable) dan
  jalur chain tidak diubah.

Tes: 7 regresi baru (hold rute nonaktif lalu kirim tepat 1×;
rute hilang/belum lengkap ditahan; heartbeat kedaluwarsa ditahan
lalu tercatat tidak terkirim; gagal catat → karantina bukan
hapus; held tidak memblokir eligible; retry sesudah hold
dedupe sama tepat 1; evidence hold tidak disentuh). Build di
laptopgrt2 direktori uji terisolasi baru: compile PASS, unit
test **50 tests, 0 skipped, 0 failures, 0 errors** (43 lama + 7
baru), GRADLE_RC=0. `assembleDebug` **NOT RUN** sengaja — tidak
ada APK baru dibuat/dipasang/dikirim; APK kandidat ZTE
`bec746a5…` tidak berubah. Uji perangkat/replay/kirim live
**NOT RUN**.

Publish B: branch terpisah `fix/sender-lifecycle-audit64` dari
`fix/mvp-p1-legacy` head `757cd108…`, commit kode+tes
`33a0dfe6…`, head akhir **`4c517563564547a621d0ea1f687611aac538ce37`**,
**PR draft #9** ke `fix/mvp-p1-legacy`, open/draft,
merged=false, mergeable_state clean, head PR terverifikasi sama;
blob remote 3/3 persis lokal, scan secret bersih, main
`e55efa6c…` tidak disentuh, tanpa merge/self-approve. Review
independen = approval owner + auditor yang ditunjuk per PR (MES
D3). Residual jujur: item single pada rute yang dihapus permanen
kini tertahan terkarantina tanpa batas waktu sampai rute id sama
dibuat lagi atau owner merekonsiliasi manual (tidak ada UI hapus
karantina single); perubahan baru hidup bila APK baru
dibangun/dipasang atas keputusan owner tersendiri.

## 4) Port kandidat TIDAK dijalankan; containment B tetap berlaku

Port kandidat tidak dijalankan karena syaratnya — B4 kaki APK
PASS — belum terpenuhi: Aquos BLOCKED (§2), dan B (§3) atas
keputusan owner bukan syarat rilis sehingga tidak menggantikan
syarat itu. Containment B produksi kedua billing (audit62) tetap
berlaku apa adanya, termasuk SLA peninjauan/pelepasan manual
berbukti <=24 jam dan rollback pause/manual. Residual
**first-delivery P0 tetap terbuka**: notify event pertama +
callback tidak diubah containment B; itu tidak tertutup B dan
dinyatakan apa adanya. Produksi tidak diubah pekerjaan audit64
ini.

## 5) Rekomendasi dan keputusan owner yang dibutuhkan

**HOLD sempit kaki APK B4 — bukan RELEASE APPROVED.** Alasan
material tunggal: B4 belum tertutup penuh karena kaki APK
listener BLOCKED secara terbukti dua kali (ZTE antrean kotor
audit63, Aquos tak terjangkau audit64), D17 NOT RUN menyertainya.
B1–B3 PASS staging, B6 tertutup containment B produksi dengan
residual first-delivery terbuka, regresi agregat 639/0
provenance campuran + deV2 503/0 audit62, B5 PASS sebatas
instal/label/ekspor dengan provenance backlog pasca-MVP yang
tidak menahan rilis. B selesai sebagai PR draft #9 dan menunggu
review independen tersendiri; merge-nya pun tidak membuka port
selama kaki APK belum PASS.

Keputusan owner yang dibutuhkan — buka akses perangkat bersih,
pilih satu:

1. **Nyalakan di Aquos**: Tailscale tersambung sebagai `aquos-v`
   (100.107.63.71) **dan** sshd Termux jalan di port 8022, lalu
   ulangi probe read-only persis urutan audit64 (versi/hash APK,
   snapshot antrean ID/attempts tanpa menyentuh evidence hold,
   listener aktif; lanjut route uji terisolasi hanya bila
   antrean kosong/terisolasi terbukti).
2. **Colok Aquos via USB ke laptopgrt2** agar ADB hidup, lalu
   ulangi probe yang sama.
3. **Perangkat/instans uji bersih lain** tanpa antrean lama,
   route hanya endpoint uji staging.

Peringatan jujur: bila antrean Aquos ternyata berisi item pending
terikat route existing (seperti ZTE audit63), kaki APK tetap
BLOCKED di titik itu juga — jangan akali guard, jangan pakai ZTE.
Sesudah kaki APK hijau barulah port kandidat dan RELEASE
APPROVED dapat direkomendasikan; merge/port/pilot/capture tetap
butuh otorisasi owner tersendiri. Residual first-delivery dan
provenance tetap backlog terbuka yang dinyatakan, bukan
prasyarat yang disembunyikan.

Mohon **re-audit independen** atas bundle audit64 ini: periksa
matriks closure B1–B6 §1, bukti BLOCKED Aquos §2 (4 percobaan
SSH rc=255 sebelum banner, Aquos absen ADB, staging tak
disentuh, NOT RUN dinyatakan), pekerjaan B §3 (held bukan hapus,
heartbeat kedaluwarsa tercatat durable, evidence hold D34 utuh,
50/0 unit test, assembleDebug NOT RUN, PR draft #9 head
`4c517563` bukan syarat rilis), port yang tidak dijalankan §4,
dan nilai apakah HOLD sempit kaki APK B4 memang proporsional —
tanpa menghidupkan backlog pasca-MVP sebagai prasyarat rilis.
