# Audit50 — OTP member warganet fail-closed, egress deV2 identitas terpin, backup cutover C1/C2 diketatkan (staging + pembatasan akses saja)

**Tanggal:** 13 Des 2026. **Referensi:** re-audit ChatGPT PR #8
`7673656985` (Audit49, PARTIAL/RELEASE HOLD) dan keputusan owner
relay PR #8 `7674043655`.
**Status: PARTIAL / RELEASE HOLD** — bukan GO. Tanpa merge, pilot,
capture, replay, dan kirim WA/email/router live. D19 tetap
owner-handled, D17/response-loss **NOT RUN**, B14/CAPTURE tetap HOLD.
Log 918/919/920 tetap `logged` utuh (`applied_at` NULL, 3/3) di kedua
billing awal–akhir semua bagian.

Keputusan owner yang dipatuhi persis: **Tripay produksi ditolak**
(tidak diperiksa, tidak di-patch), **`tokenwa` pending** (tidak
di-drop, tidak dimutasi), **C1/C2 terbatas disetujui** (hanya
pengetatan permission backup cutover), **restart daemon Docker
pending** (tidak di-restart). Produksi aplikasi tidak diubah.

Bukti terbit di direktori `audit50/` branch `fix/mvp-p1-legacy`:
empat berkas bukti di bawah, manifest, source/harness/log
(`a50/` = OTP warganet, `work/` = egress deV2). Log run gagal
dipertahankan, tidak dihapus dari hitungan.

## 1) P1 OTP member + P2 session harness warganet — `audit50-otp.md`

- `member/login_otp.php` staging ditulis ulang fail-closed: lock
  transaksional per penerima (`SELECT ... FOR UPDATE` baris
  challenge tabel baru `member_otp_challenge`), konsumsi atomik
  tepat satu (`affected_rows === 1`), maks 5 attempts gagal lintas
  sesi lalu `locked`, kuota kirim 3/15 menit + jeda 60 detik
  persisten per nomor, OTP 6 digit hanya HMAC-SHA256 ber-pepper
  env, regenerasi sesi saat pending dan login, cookie
  HttpOnly+SameSite=Lax, respons generik identik untuk semua hasil
  kirim dan semua kegagalan verifikasi.
- **Fallback live dihapus:** string gateway live tidak ada lagi di
  berkas (grep `wawarga` staging 0). Satu-satunya tujuan diterima
  env stub loopback persis `http://127.0.0.1:<port>/send/message`
  dengan identitas stub `PAYLIST-WA-STUB-IDENTITY-v1` dicek sebelum
  POST, penerima terpaku allowlist fixture, pepper/allowlist/URL
  absen atau salah = fail-closed generik tanpa challenge aktif dan
  tanpa kiriman. Sesudah env run dicabut kirim OTP staging nonaktif
  sampai env stub dipasang lagi — tidak ada jalur live terpicu.
- P2: berkas sesi fixture di direktori terisolasi 700, berkas sesi
  mode 600 milik www-data (bukan 666), cleanup shutdown terbukti
  lewat selftest sengaja gagal.
- Hasil: harness **53 PASS / 0 FAIL** run3 bersih (termasuk dua sesi
  konkuren mengonsumsi kode sama tepat satu login, resend vs verify
  konkuren, kuota/attempts lintas sesi, gateway 500, identitas stub
  salah nol POST), simulasi browser UI **7 PASS / 0 FAIL** pageerror
  nol. Run1 gagal migrasi dan run2 34/1 cacat harness dipertahankan
  di log dan dinyatakan jujur. Tabel `otp` legacy utuh (4 baris),
  klaim nonfixture utuh (spent 61, receipt 0).

## 2) P1 egress deV2 — `audit50-egress.md`

- Identitas terkonfigurasi divalidasi **sebelum** admisi: nama
  di-resolve sekali ke ID container immutable yang wajib cocok pin
  persisten (container+network+sink+db+image, 700/600), tepat satu
  network ber-ID pin, IP terkonfigurasi persis, IPv6 apa pun
  ditolak, DNS/extra_hosts/sysctl/restart policy/port/MAC/alias
  persis; ID dicek ulang sebelum start/unpause dan sesudah
  verifikasi. Penggantian sah hanya `--pin-current` eksplisit saat
  berhenti/pause, tidak men-start apa pun.
- Lifecycle lock bersama admisi+rekonsiliasi (verify shared lock),
  admisi konkuren terserialisasi idempoten. Deny independen rantai
  `DEV2-EGRESS-DENY` terbukti: pause gagal/lock timeout/identitas
  salah memasang deny IP aktual + 172.20.0.4 dan membuktikannya
  `check-deny`, tanpa apply sesudah pause gagal. Marker
  pause/verified/failed terikat container+network ID; pause manual
  tidak di-unpause, pulih hanya `--resume-manual` eksplisit.
- Hasil: unit stub **41 PASS / 0 FAIL** (run1 31/10 dipertahankan),
  install live staging PASS smoke root **302** notify tanpa secret
  **401**, sim negatif live **59 PASS / 2 FAIL**.
- **2 FAIL dinyatakan apa adanya, tidak ditutupi:** cek alasan
  spesifik IP terkonfigurasi dan IPv6 pada pin-current atas
  pengganti `created` tidak tercatat live karena validator berhenti
  lebih awal di `endpoint-network-id-menyimpang` (NetworkID endpoint
  kosong sebelum start). Penolakannya sendiri + tidak pernah
  di-start PASS live; alasan spesifik IP/IPv6 hanya terbukti di
  unit stub. Ini fail-closed, bukan lubang, tetapi bukti live
  alasan spesifiknya belum ada.

## 3) Backup cutover C1/C2 — `audit50-c1c2.md`

- Pohon `/usr/local/app/v2New/backup-cutover-20261024/` di stbjkt
  diketatkan rekursif: 250 direktori **700 root:root**, 2.872 berkas
  **600 root:root**, hitungan dan ukuran byte sama persis
  sebelum–sesudah, tidak ada data dihapus/diubah isinya, tidak ada
  nilai rahasia dibaca/ditampilkan.
- Uji negatif: `www-data` dan `nobody` ditolak membaca; backup di
  luar webroot, 0 symlink webroot menunjuk ke sana, tidak ter-mount
  ke container produksi; container produksi tetap Up tanpa restart.
- **C3 ditinggalkan, tidak disentuh:** lokasinya host produksi
  warganet (laptopgrt, SSH bukan root), ter-mount ke container
  sebagai `/var/backups-warganet` sehingga pengetatan root-only
  berisiko memutus akses container, dan persetujuan owner hanya
  menyebut C1/C2. C3 perlu keputusan owner terpisah.

## 4) Regresi terdampak — `audit50-regresi.md`

Sesudah ketiga jalur (±21:43–21:45 WIB), secukupnya saja: unit stub
egress rerun lokal **41 PASS / 0 FAIL**; deV2 smoke root **302**,
notify tanpa secret **401**, container ID terpin `927b24aa…` running
tidak paused `restart=no`, timer+docker active; warganet smoke root
**302**, `login_otp.php` GET **200** fail-closed, SHA cocok bukti,
`php -l` bersih, grep `wawarga` 0, `.htaccess` 0 baris `A50_`;
state kedua billing 918/919/920 `logged` `applied_at` NULL 3/3 hash
`c4134a04…`, deV2 spent 73 effect 0 alert 42 pending 0 prov 0,
warganet klaim nonfixture 61 utuh effect 0 prov 0. Tidak ada FAIL
baru. Rerun harness OTP/UI dan sim live **NOT RUN** (baru selesai
run bersih; 2 FAIL sim tidak ditutupi rerun), suite kanonis penuh
audit49 **NOT RUN** karena tidak terkait langsung.

## Residual / NOT RUN jujur

- **Alasan spesifik IP/IPv6 pin-current live: tidak terbukti**
  (2 FAIL §2, tertutup cek endpoint lebih dulu). Perbaikan urutan
  cek validator atau ekspektasi sim adalah keputusan terpisah.
- **Restart daemon Docker nyata: NOT RUN** — keputusan owner
  pending, host bersama produksi. Pause gagal live juga NOT RUN
  (tidak bisa diinduksi aman; unit stub membuktikannya).
- **Provisioning OTP di luar staging: keputusan owner.** Kode OTP
  fail-closed tanpa pepper+allowlist+stub loopback; kirim nyata
  butuh desain provisioning dan jalur gateway yang disetujui owner.
  OTP mitra `mitra/tarik_saldo.php` masih plaintext tabel `otp`
  lama, di luar temuan ini, dicatat untuk keputusan owner. CSRF
  token form login OTP belum ditambah (di luar temuan Audit49).
- **C3 backup warganet: belum, keputusan owner terpisah** (§3).
  Direktori induk produksi `/usr/local/app/v2New` yang longgar
  tidak diubah, di luar cakupan persetujuan.
- Tripay produksi, drop/mutasi `tokenwa`, kirim WA/OTP nyata,
  merge, pilot, capture, replay, D17/response-loss: **NOT RUN**,
  tidak diotorisasi. D19 owner-handled, B14/CAPTURE HOLD.

Mohon **re-audit independen terarah** atas bundle audit50 ini:
P1 OTP member + P2 session harness warganet, P1 egress deV2
termasuk sim live 59 PASS / 2 FAIL, dan pengetatan C1/C2.
Tanpa GO/merge/produksi/pilot/capture sampai owner memutuskan
sesudah re-audit, termasuk otorisasi terpisah untuk restart daemon
Docker nyata, provisioning OTP kirim nyata, C3, Tripay produksi,
dan `tokenwa`. Status **PARTIAL / RELEASE HOLD**.
