# Audit52 — Pemetaan tracker D26–D33 + kerangka final freeze satu kandidat

**Tanggal:** 14 Des 2026. **Sumber keputusan:** relay owner
`a07-merge/review-7682265329.txt` (D26–D33, merujuk PR #8
`7675310509` audit51). **Status: PARTIAL / RELEASE HOLD** — berkas ini
hanya pemetaan label dan persiapan freeze. Tanpa merge, deploy
produksi, pilot, capture, replay, live send, atau perubahan apa pun di
server. Tidak ada keputusan lama yang ditimpa.

## 1) Tracker kanonis lama (hasil penelusuran)

Label keputusan Paylist yang sudah terpakai sebelum D26–D33:

| Label | Isi | Sumber |
|---|---|---|
| D13 | Antrean Android non-blocking + karantina non-destruktif, evidence hold | `d13-d17-start.md`, `d13-queue-fix.md` (10 Des) |
| D14 | Ekspor nominal eligible produksi read-only + interseksi prospektif | `d14-legacy-readonly.md` |
| D15 | Harness staging disconnect/exception/concurrency | `d15-d17-staging.md` |
| D16 | Instrumentasi B4 + outbox transaksional staging | `d16-b4-outbox.md`, `d16-outbox-applied.md` |
| D17 | Response-loss terkontrol staging — sampai audit51 tetap **NOT RUN** | `d15-d17-staging.md`, `audit51.md` |
| D18 | Rotasi kredensial DB staging warganet (selesai staging) | `d18-rotation.md` |
| D19 | Rotasi kredensial produksi — **owner-handled**, OPEN | `d19-checklist.md`, `audit34-keputusan-owner.md` butir 4 |
| D20 | Durable dedupe fail-closed (x4c), staging APPROVED | `audit36-d20.md` (PR #8 `7622735715`) |
| D21 | Lock single-writer cron worker/watchdog + fencing, staging APPROVED | `audit36-d21.md` |
| (tanpa nomor D) | Audit34 butir 1–5: at-least-once WA/email APPROVED bersyarat Opsi A; deny-list produksi DEFERRED; alert deV2 KEEP DISABLED; D19 owner; response-loss DEFERRED/NOT RUN | `audit34-keputusan-owner.md` (11 Des 16:58) |
| (tanpa nomor D) | Relay owner PR #8 `7674043655`: Tripay produksi ditolak, `tokenwa` warganet pending, C1/C2 pemeriksaan+pengetatan akses terbatas, restart daemon Docker stbjkt pending | `audit51.md`, `~/memory/topics/paylist-audit-2026-12.md` |

**D22–D25: tidak pernah dipakai.** Pencarian `\bD2[2-5]\b` di seluruh
`~/workspace/pl28d-work/**/*.md|txt` dan di `~/memory/` + `~/MEMORY.md`
menghasilkan nol hasil. Label melompat dari D21 (11 Des) ke D26
(relay audit52). Celah D22–D25 sebaiknya dinyatakan kosong/terlewat di
tracker agar tidak dipakai belakangan untuk keputusan lain, kecuali
owner menyatakan sebaliknya.

**D26–D33: belum pernah dipakai** untuk hal lain di tracker Paylist
(pencarian yang sama, di luar berkas relay itu sendiri, nol hasil).
Tidak ada bentrok label di dalam tracker Paylist.

Catatan namespace: `~/AGENTS.md` memakai D1–D10 untuk keputusan MES
v1.0 (6 Des). Itu namespace berbeda dan tidak bertabrakan angka dengan
D13–D33 Paylist, tetapi kutipan "D<n>" tanpa konteks tetap ambigu
untuk D1–D10; D26–D33 aman dari tabrakan itu.

## 2) Mapping D26–D33 → tracker lama

| Label baru | Keputusan | Padanan / pendahulu di tracker | Perubahan status |
|---|---|---|---|
| D26 APPROVED | Induk C1/C2: pemeriksaan dependensi + rencana pengamanan saja; ubah permission/ownership atau pindah backup produksi butuh persetujuan eksekusi terpisah | Residual audit51 §3 (rename induk 777 tanpa sticky = FAIL residual, PARTIAL); relay `7674043655` C1/C2 terbatas | Residual terbuka → disetujui tahap pemeriksaan+rencana saja; eksekusi belum diizinkan |
| D27 APPROVED | Backup C3: pemeriksaan + pengamanan akses kompatibel mount container, tanpa hapus/gangguan produksi; berhenti bila dampak tak pasti | Residual audit51 "C3 belum, keputusan owner terpisah" | Belum disentuh → disetujui pemeriksaan+pengamanan terbatas |
| D28 DEFERRED | Drop `tokenwa` produksi warganet: jangan drop/mutasi, post-MVP | Relay `7674043655` "`tokenwa` pending"; audit48 tokenwa warganet 1 baris ditinggalkan | Pending → tegas DEFERRED post-MVP |
| D29 APPROVED | Restart Docker: runbook + preflight read-only saja; eksekusi butuh perintah owner terpisah | Relay `7674043655` restart pending; audit51 egress restart daemon NOT RUN | Pending → persiapan disetujui, eksekusi tetap belum |
| D30 REJECTED | Pemeriksaan source/schema Tripay produksi: jangan periksa/patch; risiko tidak terverifikasi | Relay `7674043655` Tripay produksi ditolak; audit51 mematuhinya | Konsisten, ditegaskan ulang sebagai REJECTED |
| D31 DEFERRED | Provisioning OTP luar staging: jangan promosikan stub ke produksi | Residual audit51 §OTP "provisioning di luar staging: keputusan owner" | Terbuka → DEFERRED post-MVP |
| D32 APPROVED | Kebijakan karantina recurring berbukti per pembayaran + rekonsiliasi harian + KPI pilot mendatang; bukan izin pilot, tanpa pelepasan global | Karantina D13/D20; rekonsiliasi harian pilot audit34 butir 1 (Opsi A); beban operator karantina recurring residual audit51 | Kebijakan disetujui; pilot tetap belum diizinkan |
| D33 APPROVED | Prioritas akar stale fence generation 3872 (alert), evidence hold Android, D17 response-loss hanya bila aman di staging yang sudah disetujui (selain itu BLOCKED/NOT RUN); recovery/fencing tanpa writer overlap; 918/919/920 dipertahankan tanpa hapus/rebind/replay; sesudah perbaikan final freeze satu kandidat + regresi finansial konsolidasi | Fence basi gen3872 audit51 §4 (akar belum diinvestigasi); evidence hold D13; D17 lama (NOT RUN); freeze+regresi kanonis audit49/audit51 | Tiga residual lama digabung satu label prioritas + gerbang freeze/regresi; D17 tidak berubah statusnya sampai terbukti jalan |

Yang ditegaskan ulang tanpa label baru di D33: D19 tetap
owner-handled, alert nonaktif (audit34 butir 3), deny-list produksi
ditunda (audit34 butir 2), B14/CAPTURE/RELEASE HOLD. Ketiganya tidak
berubah oleh D26–D33.

## 3) Kerangka final freeze satu kandidat (sesudah perbaikan D33)

Urutan yang disiapkan: perbaikan D33 selesai di staging → snapshot
freeze awal → regresi finansial konsolidasi → snapshot freeze akhir
harus identik (selain baris fence/intent tick cron yang wajar) →
bundle bukti diterbitkan ke branch, head baru tercatat → re-audit.
Kandidat yang dibekukan adalah konfigurasi staging kedua billing
(warganet laptopgrt2 :3110, deV2 stbjkt :4600), bukan produksi.
Semua pengambilan nilai di bawah read-only; yang butuh SSH dicatat
sebagai langkah dan **tidak dieksekusi** dalam tugas pemetaan ini.

### 3.1 Nilai aktual yang sudah terambil read-only (14 Des 2026)

- Branch `fix/mvp-p1-legacy` head live (GitHub API read,
  `list_commits`): `ee8c9c573a82535cbdc7b766e2c93d7dd82839ac`
  (audit51, 13 Des 2026 15:46:14Z). PR #8 open/draft, head sama,
  base `main` `e55efa6c…`. PR #7 open/draft branch
  `a07/combined-pr4-pr5` head `58a1bd397c5ab758a730daa68467c07c19a28a33`,
  base `phase-1.3` `c502eb04…`. `gh` lokal belum login; bacaan lewat
  konektor GitHub MCP read-only.
- Manifest freeze audit51 lokal:
  `audit51-work/MANIFEST-freeze.tsv`, 96 baris, SHA256
  `6256166fc87aa525e97924f942cf6f7b9a97ff0f535544a927d2307e2d14cbd1`
  (terverifikasi ulang lokal, cocok dengan `audit51-regresi.md`).
  Isinya sudah memaku: container ID + image digest + env `PAYLIST_*`
  + extra_hosts + restart policy kedua billing, SHA256 berkas Paylist
  kanonis + wrapper host, mode/owner berkas kunci, skema OTP 13 kolom,
  dan 13 berkas egress deV2 terpasang. Skrip pengambilnya ada lokal:
  `audit51-work/manifest-wg.sh` dan `manifest-dev2.sh` — pakai ulang
  persis, perluas hanya untuk butir yang belum tercakup di §3.2.
- Nilai terpaku audit51 yang menjadi baseline pembanding freeze
  berikutnya: container warganet `042a49af…` image
  `sha256:faae0a73…` restart `unless-stopped`, extra_hosts WA →
  127.0.0.1, env `PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send`;
  container deV2 `927b24aa…` image `sha256:5670c236…` restart `no`,
  extra_hosts 15 host → sink 172.20.0.250; `login_otp.php`
  `7fc551d2…`, `.htaccess` `6762d395…` 0 baris `A5x_`,
  `member_otp_challenge` InnoDB 13 kolom, challenge 0 baris, `otp`
  legacy 4 baris; egress `dev2-egress-common.sh` `2c8e061c…`,
  `dev2-staging-admission.sh` `562e96d6…`; run-lib kedua host identik
  `4684eca4…`; log 918/919/920 `logged`, `applied_at` NULL, hash
  `c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
  kedua billing; klaim nonfixture warganet 61 baris, deV2 spent 73.

### 3.2 Daftar persis yang dibekukan + cara ambil read-only

| # | Butir freeze | Cara ambil read-only | Catatan |
|---|---|---|---|
| 1 | SHA branch `fix/mvp-p1-legacy` + head PR #8/#7 + base | GitHub API read (`list_commits`, `pull_request_read`) sesudah bundle freeze diterbitkan | Head kandidat = head sesudah perbaikan D33, bukan `ee8c9c57` |
| 2 | Manifest berkas kedua billing (SHA256 + mode/owner) | SSH host staging, jalankan `manifest-wg.sh`/`manifest-dev2.sh` audit51 apa adanya; simpan TSV + SHA256 manifest itu sendiri | Awal dan akhir regresi; diff harus kosong selain fence/intent |
| 3 | Image + container: ID, image digest, status, restart policy, extra_hosts, env `PAYLIST_*`/`NOTIF2_*` (nama + nilai non-rahasia saja) | `docker inspect` terformat seperti skrip manifest; jangan cetak secret | Sudah tercakup skrip audit51 |
| 4 | Schema kedua staging: daftar tabel Paylist/OTP, kolom+tipe, indeks unik, engine | Query `information_schema.COLUMNS/STATISTICS/TABLES` read-only di DB `warganet_staging` dan `deV2` untuk tabel log/outbox/spent-claims/karantina/`member_otp_challenge`/`otp`; tanpa dump data pelanggan | Audit51 baru memaku skema OTP; freeze final perluas ke semua tabel Paylist + hitungan baris nonfixture (918/919/920, klaim per-baris) |
| 5 | Config: `.htaccess`, hash berkas config DB (hash saja, tanpa nilai), pin stub OTP, allowlist (hash/epoch saja) | `sha256sum` + `stat`; epoch config OTP dari bukti audit51 | Nilai rahasia tidak pernah masuk manifest |
| 6 | Firewall egress deV2: 13 berkas terpasang + unit systemd + drop-in docker + `compose.egress.yml`; state ruleset + marker admisi + hasil `check-deny` | `sha256sum` (sudah di manifest audit51) + baca ruleset (`iptables-save`/`nft list ruleset`, hash saja) + `systemctl is-enabled/is-active` unit egress/admission/timer | Ruleset hash + marker belum ada di manifest audit51 — tambahkan |
| 7 | Worker/cron: wrapper cron kedua host, crontab host, timer systemd, generasi+label fence, keberadaan berkas lock/intent | `sha256sum` wrapper (sudah), `crontab -l` (hash), `systemctl list-timers`, baca berkas fence host | Generasi fence akhir harus maju wajar dari tick, bukan basi seperti gen3872 |
| 8 | State integritas: 918/919/920, klaim nonfixture per-baris, outbox/prov 0, smoke root 302 / notify GET 405 / fence web 403 | Probe state audit51 (`state-probe.php`, `per-row-nonfixture.php`) awal–akhir | Alert outbox warganet tidak diklaim identik (36→38 di audit51) |
| 9 | Android evidence hold: versi APK + hash build + status antrean perangkat uji | Baca metadata APK terpasang di perangkat uji (read-only) | Hanya bila D33 menyentuh evidence hold; tanpa capture baru |

### 3.3 Regresi finansial konsolidasi sesudah perbaikan D33

Jalankan harness kanonis audit51 persis, assertion tidak dilemahkan,
log gagal dipertahankan:

- warganet: d20 179, cross 97, x4c 132, mt 82, manual-a41 62,
  manual-a42 43, containment 44 → target **639 PASS / 0 FAIL**
  (ddl-migv3 NOT RUN kecuali DDL berubah oleh perbaikan D33).
- deV2: d20 170, x4c 108, mt 100, manual-a41 70, manual-a42 11,
  containment 44 → target **503 PASS / 0 FAIL**.
- Tambahan khusus D33: uji recovery/fencing tanpa writer overlap dan
  bukti akar stale fence gen3872 tidak terulang (fence tertinggal
  sesudah job mati harus terdeteksi/dibersihkan lewat jalur resmi,
  bukan clear-verify manual di tengah suite); evidence hold Android
  dan D17 hanya bila aman di staging yang sudah disetujui, selain itu
  catat BLOCKED/NOT RUN apa adanya.
- State awal = akhir (§3.2 butir 8) dan manifest awal = akhir
  (§3.2 butir 2) adalah syarat freeze sah; kegagalan run pertama
  tidak dihapus dari hitungan, rerun dicatat terpisah seperti audit51.

## 4) Pemisahan blocker / accepted residual / post-MVP backlog

Berdasarkan bukti audit51 + D26–D33. "Accepted" hanya untuk yang
owner nyatakan eksplisit; sisanya bukan penerimaan diam-diam.

### Release blocker (menahan GO/merge/pilot/capture)

- Re-audit independen bundle audit51 (dan bundle freeze D33 nanti)
  belum ada; GO/NO-GO owner sesudahnya.
- D33: akar stale fence gen3872 belum diinvestigasi; evidence hold
  Android dan D17 response-loss belum terbukti (D17 NOT RUN sejak
  lama; BLOCKED bila tak aman diuji).
- B14/CAPTURE HOLD; CAPTURE_TO_ROOM_READY tetap false.
- D19 rotasi kredensial produksi OPEN, owner-handled, bukti verifikasi
  teredaksi belum ada.
- C1/C2 rename induk 777 tanpa sticky = FAIL residual (D26 baru tahap
  pemeriksaan+rencana); C3 belum diperiksa (D27 baru disetujui).
- Restart daemon Docker nyata + pause-gagal live egress NOT RUN
  (D29 baru runbook/preflight; eksekusi menunggu perintah terpisah).
- Deny-list produksi belum sinkron: settlement legacy ambigu wajib
  rekonsiliasi manual (audit34 butir 2) — blocker untuk settlement
  produksi otomatis, bukan untuk staging.

### Accepted residual (keputusan owner eksplisit)

- D30 REJECTED: risiko Tripay produksi tidak terverifikasi, diterima
  apa adanya; jangan periksa/patch.
- Alert deV2 KEEP DISABLED (audit34 butir 3, ditegaskan D33).
- At-least-once WA/email Opsi A bersyarat (audit34 butir 1):
  duplikasi hanya notifikasi, rekonsiliasi harian pilot.
- Antrean 918/919/920 dipertahankan sebagai bukti `logged` tanpa
  replay/hapus/rebind (keputusan 9 Des + D33).
- D32: karantina recurring berbukti per pembayaran diterima sebagai
  kebijakan pilot mendatang dengan KPI, tanpa pelepasan global.

### Post-MVP backlog (deferred eksplisit)

- D28: drop `tokenwa` produksi warganet (1 baris) — post-MVP.
- D31: provisioning OTP di luar staging — post-MVP; stub tidak
  dipromosikan. Residual terkait yang ikut menunggu: OTP mitra
  plaintext (`mitra/tarik_saldo.php`), `Secure` cookie bergantung
  header forwarded, impostor proses terpisah + crash paksa OTP
  NOT RUN runtime (audit51-otp).
- Sinkronisasi deny-list produksi, aktivasi alert, dan D17 jalur
  Android pasca-outbox bila tetap BLOCKED sesudah D33.

Status akhir berkas ini: **PARTIAL / RELEASE HOLD**. Mapping D26–D33
bersih tanpa bentrok, D22–D25 kosong, kerangka freeze siap dieksekusi
sesudah perbaikan D33 dengan otorisasi pelaksanaan terpisah.
