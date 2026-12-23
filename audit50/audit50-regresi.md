# Audit50 — Regresi terdampak (tahap akhir)

Tanggal: 13 Des 2026 ±21:43–21:45 WIB, sesudah ketiga jalur selesai.
Lingkup secukupnya: suite yang menyentuh OTP/login member warganet,
egress/admisi deV2, smoke kedua billing, state 918/919/920, klaim
nonfixture. Suite hijau tak terkait tidak diulang. Read-only kecuali
unit stub lokal (tanpa jaringan).

| Cek | Hasil |
|---|---|
| Unit stub egress rerun lokal (`unit-a50.py`, log `unit-a50-rerun-regresi.log`) | **41 PASS / 0 FAIL** |
| deV2 smoke root :4600 | **302** PASS |
| deV2 notify tanpa secret | **401** PASS |
| deV2 container ID terpin `927b24aa…` running, tidak paused, `restart=no`, pin 600 root, timer rekonsiliasi + docker active | PASS |
| deV2 state: 918/919/920 `logged` `applied_at` NULL 3/3, hash `c4134a04…` sama bukti egress; spent 73, effect 0, alert 42 pending 0, prov 0 | PASS |
| Warganet smoke root :3110 | **302** PASS |
| Warganet `member/login_otp.php` GET (env run sudah dicabut, fail-closed) | **200** PASS |
| Warganet SHA `login_otp.php` = `d474cfde…` cocok bukti OTP, `php -l` bersih, grep `wawarga` 0, `.htaccess` 0 baris `A50_`, backup audit50 700 | PASS |
| Warganet state: 918/919/920 `logged` `applied_at` NULL 3/3, hash `c4134a04…`; klaim nonfixture 61 utuh, effect 0, alert 36 pending implisit 0 (failed=6,cancelled=30), prov 0 | PASS |
| Harness OTP 53/0 + UI 7/0 rerun | **NOT RUN** — baru selesai 21:27–21:40 run3 bersih; env stub/pepper/allowlist sudah dicabut fail-closed, rerun akan memasang ulang env tanpa kebutuhan baru |
| Sim negatif egress live 59/2 rerun | **NOT RUN** — baru selesai 21:39–21:41; 2 FAIL alasan spesifik IP/IPv6 tetap dicatat apa adanya, tidak ditutupi rerun |
| Suite kanonis penuh kedua billing (639/503 audit49) | **NOT RUN** — tidak terkait langsung perubahan audit50; regresi terdampak di atas yang dijalankan |

Tidak ada FAIL baru pada regresi terdampak. Status tetap
**PARTIAL / RELEASE HOLD**.
