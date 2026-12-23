# Audit64 — B4 kaki APK via Sharp Aquos V SH-C02: **BLOCKED sebelum mutasi (Aquos tidak terjangkau)**

**Tanggal:** 15 Desember 2026, probe 17:54–17:56 WIB.
**Dasar:** Paylist audit63 (PR #8 komentar 7730013984), persetujuan
7728732773, keputusan owner 15 Des 17:53 WIB opsi A Aquos.
**Hasil: BLOCKED — berhenti SEBELUM mutasi apa pun.** Aquos tidak
bisa diakses lewat SSH Termux/Tailscale maupun ADB, jadi syarat
awal tugas ("bila Aquos tidak bisa diakses: berhenti sebelum
mutasi berisiko, laporkan BLOCKED persis dengan bukti probe
read-only, jangan pakai ZTE, jangan akali guard") terpenuhi.
Tidak ada route diubah, tidak ada kredensial uji dibuat, tidak ada
poster/fixture dijalankan, tidak ada endpoint staging disentuh,
tidak ada replay/kirim live/charge nyata oleh pekerjaan ini.
ZTE tidak dipakai sama sekali untuk uji (hanya terlihat di daftar
`adb devices` laptopgrt2, tidak disentuh). B14 dan
CAPTURE_TO_ROOM_READY tetap false. Tanpa merge/pilot/capture.
Status keseluruhan tetap **PARTIAL / RELEASE HOLD sempit kaki APK
B4**; B4 tetap **HTTP PASS / APK BLOCKED**, D17 tetap **NOT RUN**.

## 1) Bukti probe read-only

### SSH Termux/Tailscale Aquos — FAIL (4 percobaan)

Target persis sesuai catatan: `u0_a557@100.107.63.71:8022`, kunci
`~/.ssh/muse_phone`, `StrictHostKeyChecking=yes` dengan
`UserKnownHostsFile=$HOME/.ssh/known_hosts`, ProxyCommand
`~/workspace/bin/connect-proxy.py %h %p` (CONNECT lewat proxy
runtime port 3130, jalur yang terbukti hidup 3 Nov dan 9 Des).

| Percobaan | Waktu | Hasil |
|---|---|---|
| 1 | 15 Des 17:54 WIB | `Proxy menutup koneksi` + `Connection closed by UNKNOWN port 65535`, rc=255 |
| 2 | 15 Des 17:55:19 WIB | `Proxy menutup koneksi` + `kex_exchange_identification: Connection closed by remote host`, rc=255 |
| 3 | 15 Des 17:55:30 WIB | sama persis dengan percobaan 2, rc=255 |
| 4 | 15 Des 17:56:00 WIB | `Proxy menutup koneksi` + `Connection closed by UNKNOWN port 65535`, rc=255 |

Kegagalan terjadi pada tahap CONNECT tunnel, sebelum banner SSH:
tidak ada bukti sshd Aquos menjawab. Penyebab persis tidak dapat
dibedakan dari sisi VM (Tailscale Aquos mati / sshd Termux mati /
perangkat mati atau offline) — ketiganya menghasilkan proxy
menutup koneksi yang sama. Socket LocalAPI tailscaled lokal VM
(`~/workspace/.tailscale-persist/tailscaled.sock`) menjawab
`Connection refused`, jadi status peer tidak bisa dibaca dari VM;
itu bukan bukti Aquos mati, hanya jalur status lokal tidak jalan.
Tidak ada autorecover Tailscale yang dijalankan (sesuai aturan).

### ADB via laptopgrt2 — Aquos absen

SSH laptopgrt2 hidup (17:55:05 WIB, hostname `laptopgrt2`).
`/opt/android-sdk/platform-tools/adb devices -l` hanya
menunjukkan satu perangkat USB: ZTE 9047 serial `320326522265`
(model `ZTE_9047`). Aquos SH-C02 (`VGOLHMA041407645`, serial yang
tercatat pada `copy-routes-aquos.py`) tidak ada di USB
laptopgrt2. ZTE tidak disentuh: tidak ada perintah ADB ke serial
ZTE selain daftar perangkat.

### Staging — tidak disentuh

Container `warganet-staging` di laptopgrt2 Up 3 jam (probe
17:55:49 WIB, hanya `docker ps` + `ls`). Tidak ada fixture,
route uji, atau kredensial uji dibuat; tidak ada tulisan ke
staging/produksi oleh pekerjaan ini, jadi log 918/919/920
lestari apa adanya dari audit63 (`logged`, `amount=NULL`,
`applied_at=NULL`) tanpa perlu probe ulang yang menulis berkas
ke container.

## 2) Matriks penilaian

| Butir | Nilai | Dasar |
|---|---|---|
| Akses SSH Aquos hidup | **FAIL / BLOCKED** | §1: 4 percobaan, proxy menutup CONNECT sebelum banner, rc=255 |
| Akses ADB Aquos hidup | **FAIL / BLOCKED** | §1: Aquos absen dari USB laptopgrt2; hanya ZTE (tidak dipakai) |
| Versi APK + hash APK terpasang | **NOT RUN** | Perangkat tidak terjangkau; hash Audit17 tidak diklaim dari ingatan |
| Antrean kosong/terisolasi (snapshot ID/attempts, evidence hold) | **NOT RUN** | Sama; antrean Aquos tidak terbaca, jadi isolasi tidak terbukti |
| Listener notification access aktif | **NOT RUN** | Sama; tidak dapat diverifikasi tanpa akses perangkat |
| Route hanya endpoint staging uji terisolasi + kredensial uji khusus | **NOT RUN** | Berhenti sebelum mutasi; tidak ada kredensial dibuat |
| Outbound deny produksi | **NOT RUN** | Mengikuti BLOCKED |
| E2E poster→listener→durable enqueue→HTTP terautentikasi→matching/ledger tepat 1 kredit | **BLOCKED / NOT RUN** | Poster tidak dijalankan |
| Duplikat/retry idempoten tepat 1; auth negatif ditolak | **NOT RUN** | Mengikuti BLOCKED |
| Tanpa mutasi nonfixture; 918/919/920 lestari | **PASS (tanpa sentuh)** | Tidak ada tulisan staging/produksi/perangkat oleh pekerjaan ini |
| Pulihkan route Aquos persis, cabut kredensial uji, pending tidak berubah tanpa replay | **NOT RUN** | Tidak ada yang diubah untuk dipulihkan |
| Tanpa merge/pilot/capture/replay/kirim live; B14/CAPTURE false | **PASS** | Hanya probe read-only di atas |

## 3) Yang dibutuhkan untuk membuka BLOCKED

Owner menyalakan di Aquos: (1) Tailscale tersambung sebagai
`aquos-v` (100.107.63.71) dan (2) sshd Termux jalan di port 8022
— atau colok Aquos via USB ke laptopgrt2 agar ADB hidup. Sesudah
itu ulangi urutan persis tugas ini dari probe read-only: versi/
hash APK, snapshot antrean (ID/attempts, evidence hold jangan
disentuh), listener aktif; hanya lanjut ke route uji terisolasi
bila antrean kosong/terisolasi terbukti. Bila antrean Aquos
ternyata berisi item pending terikat route existing (seperti
ZTE audit63), kaki APK tetap BLOCKED di titik itu juga — jangan
akali guard, jangan pakai ZTE.

Sampai akses pulih, rekomendasi tetap **HOLD sempit kaki APK B4 —
bukan RELEASE APPROVED**; port kandidat tetap mensyaratkan B4
APK PASS.
