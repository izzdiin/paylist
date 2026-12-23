# Audit51 — OTP admisi verifikasi+epoch+CSRF, egress IP/IPv6 teruji independen, digest C1/C2, regresi kanonis manifest segar (staging saja)

**Tanggal:** 13 Des 2026. **Referensi:** audit ChatGPT PR #8
`7674414024` (Audit50, PARTIAL/RELEASE HOLD, head `59b9e91f`) dan
keputusan owner relay PR #8 `7674043655`.
**Status: PARTIAL / RELEASE HOLD** — bukan GO. Tanpa merge, pilot,
capture, replay, dan kirim WA/email/router live. D19 tetap
owner-handled, D17/response-loss **NOT RUN**, B14/CAPTURE tetap HOLD.
Log 918/919/920 tetap `logged` utuh (`applied_at` NULL, 3/3, hash
`c4134a04…`) di kedua billing awal–akhir semua bagian.

Keputusan owner yang dipatuhi persis: **Tripay produksi ditolak**
(tidak diperiksa, tidak di-patch), **`tokenwa` pending** (tidak
di-drop, tidak dimutasi), **C1/C2 terbatas** (pemeriksaan +
pembatasan akses backup historis; run ini read-only, tanpa restore,
tanpa nilai rahasia), **restart daemon Docker pending** (tidak
di-restart). Produksi aplikasi tidak diubah.

Bukti terbit di direktori `audit51/` branch `fix/mvp-p1-legacy`:
lima berkas bukti di bawah, manifest freeze + manifest berkas,
source/harness/log (`a51/` = OTP warganet, `work/` = egress deV2 +
regresi kanonis). Log run gagal dipertahankan, tidak dihapus dari
hitungan.

## 1) P1 OTP warganet — `audit51-otp.md`

- **Admisi verifikasi + epoch:** kirim dan verifikasi sama-sama
  menuntut admisi staging eksplisit (skema valid, pepper, rahasia
  stub, stub terpaku persis `http://127.0.0.1:18097/send/message`,
  nomor di allowlist). Challenge menyimpan sidik epoch konfigurasi
  saat di-reserve; admisi dicabut atau epoch berubah (allowlist
  diperluas, rahasia stub dirotasi, pepper dirotasi) saat verifikasi
  = kode benar pun ditolak generik dan challenge diinvalidasi `stale`
  + hash terhapus — keenam skenario terbukti.
- **State eksplisit + finalisasi generasi:** `reserved -> sent |
  failed | unknown`; hanya `sent` bisa diverifikasi, dan `sent`
  hanya sesudah bukti HMAC SUCCESS terikat nonce+generasi. Penolakan
  pasti = `failed`, timeout/putus/respons tak terbukti = `unknown`,
  keduanya menghapus hash dan melepas jeda, kuota tetap terhitung.
  Finalisasi terikat generasi; kalah generasi = 0 baris + metrik
  `finalize_conflict`, state pengganti utuh. Reserved basi >45 detik
  disapu `unknown`. Metrik teredaksi tanpa OTP/pepper/rahasia/nomor
  utuh.
- **CSRF + cookie + strict mode:** token CSRF terikat sesi wajib pada
  kedua POST dan dirotasi, Origin/Referer cross-origin ditolak,
  cookie `HttpOnly` + `SameSite=Lax` + `Secure` pada HTTPS,
  `session.use_strict_mode` + `use_only_cookies`, fiksasi PHPSESSID
  pilihan klien tidak diadopsi.
- **Pin stub + proxy mati:** satu-satunya tujuan env persis port
  18097, identitas stub wajib bukti HMAC atas nonce, curl
  `CURLOPT_PROXY ''` + `CURLOPT_NOPROXY '*'` sehingga env proxy
  sintetis tidak membelokkan (nol hit proxy terbukti). Listener
  terganti diuji dengan me-restart stub yang sama di port terpaku
  mode rahasia salah: bukti HMAC salah, nol POST, state `failed`.
- **Migrasi sebelum deploy:** backup di luar webroot → migrasi aditif
  idempoten 2x (`generation`, `config_epoch`, `reserved_at`,
  `finalized_at`) → validasi skema InnoDB 13 kolom → deploy hanya
  sesudah validasi PASS. Rollback tanpa DROP (status dinormalisasi
  `failed`, kolom aditif dibiarkan), diuji pada salinan tabel.
  Skema invalid fail-closed tanpa tulis DB dan tanpa kiriman.
- Hasil: harness **121 PASS / 0 FAIL** run2 bersih (termasuk state
  `reserved` teramati nyata selama gateway lambat, race finalisasi
  generasi, timeout gateway nyata 5,1 detik `unknown`, konsumsi
  konkuren tepat satu), simulasi browser UI **8 PASS / 0 FAIL**
  pageerror nol. Run1 gagal cacat harness (main 53/5) dipertahankan
  di log dan dinyatakan jujur. `.htaccess` pulih persis backup,
  stub/proxy mati, tabel `otp` legacy utuh 4 baris, challenge kosong.

## 2) P1 egress deV2 — `audit51-egress.md`

- Cek IP terkonfigurasi dan IPv6 kini teruji **independen** pada
  validator terpasang (`dev2-egress-common.sh` `2c8e061c…`,
  `dev2-staging-admission.sh` `562e96d6…`, tidak diubah run ini)
  lewat fixture inspect sintetis ber-endpoint NetworkID benar, satu
  penyimpangan per kasus, di host stbjkt: harness **37 PASS / 0
  FAIL** + 6 cek state nyata sebelum–sesudah PASS.
- Alasan spesifik tercatat: `ip-terkonfigurasi-menyimpang:172.20.0.9`,
  `ipv6-terkonfigurasi-ditolak`, `ipv6-runtime-ditolak` di stderr dan
  marker admisi; semua kasus negatif fail-closed (exit nonzero, tanpa
  start/unpause/apply, deny independen terbukti `check-deny`, IP
  salah/IPv6 runtime saat jalan = pause by ID + deny).
- **Penolakan endpoint lebih awal tidak dilemahkan:** kontrol
  endpoint kosong (`created`-like) dan endpoint ID lain, keduanya +
  IP salah (+IPv6), tetap ditolak `endpoint-network-id-menyimpang`
  lebih dulu di pin-current maupun admisi. Dua FAIL sim live audit50
  dengan itu terjawab sebagai perilaku fail-closed yang
  dipertahankan: pengganti nyata `created` tetap berhenti di alasan
  endpoint; yang kini terbukti independen adalah cek IP/IPv6 itu
  sendiri. Men-start pengganti menyimpang nyata untuk memancing
  alasan spesifik tidak dilakukan.
- Admisi normal live deV2 + smoke **12 PASS / 0 FAIL**: ADMISSION-OK,
  marker verified terikat ID `927b24aa…`, firewall check persis, deny
  tidak aktif, smoke root **302**, notify tanpa secret **401**,
  StartedAt deV2/v2New, pin, dan generasi fence 3872 tidak berubah.
- **Pause gagal live: NOT RUN** (tidak bisa diinduksi aman di host
  bersama). **Restart daemon Docker nyata: NOT RUN** — keputusan
  owner pending, host bersama produksi.

## 3) C1/C2 backup cutover — `audit51-c1c2.md`

- Run read-only penuh: tidak ada berkas dihapus/dipindah/diubah,
  tidak ada restore, tidak ada nilai rahasia dibaca untuk
  ditampilkan. Pohon tetap 250 direktori `700 root:root`, 2.872
  berkas `600 root:root`, ukuran C1/C2 sama persis audit50, di luar
  webroot, 0 symlink webroot menunjuk ke sana.
- **Digest per berkas PASS 23/23:** SHA-256 ke-22 berkas C1 + dump C2
  `v2-dump-20261024.sql` (36.597.042 byte,
  `bc4a8b82b0142f58b7cad5f715eac9ad54518802e63a08fef82e20d44df52c22`)
  tercatat hash-saja, plus digest agregat manifes seluruh pohon
  `4f47cf69…`. Ini baseline mulai sekarang; integritas terhadap
  keadaan asli cutover 24 Okt 2026 tidak bisa dibuktikan retroaktif
  tanpa digest baseline saat itu.
- **ACL PASS pengganti:** `getfacl` NOT RUN (alat tidak terpasang,
  tidak diinstal); verifikasi xattr POSIX ACL seluruh pohon 3.122
  entri: 0 `system.posix_acl_access`, 0 `system.posix_acl_default`,
  0 `security.capability`. Akses pemulihan root terverifikasi
  metadata + jalur baca (digest) tanpa restore; `www-data` dan
  `nobody` ditolak traversal/baca/ls/tulis.
- **Risiko rename induk FAIL (residual, PARTIAL):** `/usr/local/app`
  dan `/usr/local/app/v2New` mode **777 tanpa sticky bit** milik
  www-data, sehingga www-data maupun pengguna lokal mana pun secara
  teori bisa me-rename entri puncak `backup-cutover-20261024` dan
  menaruh pengganti di jalur yang sama. Isi tetap tidak terbaca
  (700/600 root); risiko tersisa adalah ketersediaan/integritas
  jalur pemulihan, bukan kerahasiaan isi. Uji rename sungguhan tidak
  dilakukan (mutasi). Pengetatan lanjutan tidak diterapkan karena
  setiap opsi efektif (pindah pohon ke induk root-only, `chattr +i`,
  mengetatkan induk aplikasi produksi) butuh keputusan owner
  terpisah; sticky bit saja tidak cukup karena www-data pemilik
  induk.

## 4) Regresi finansial kanonis manifest segar — `audit51-regresi.md`

- Manifest freeze segar konfigurasi final audit51
  (`MANIFEST-freeze.tsv` SHA256 `6256166f…`, snapshot 22:06 WIB,
  manifest akhir identik): memaku `login_otp.php` audit51 + skema
  OTP 13 kolom + skrip egress terpasang; berkas finansial kanonis
  tidak berubah dari freeze audit49.
- warganet **639 PASS / 0 FAIL** (d20 179, cross 97, x4c 132, mt 82,
  manual-a41 62, manual-a42 43, containment 44; ddl-migv3 NOT RUN).
- deV2 **503 PASS / 0 FAIL** final (d20 170, x4c 108, mt 100,
  manual-a41 70, manual-a42 11, containment 44).
- **Kegagalan run1 deV2 dipertahankan jujur:** dev2-mt run1 58/66 dan
  containment run1 39/5 karena fence host basi generation 3872 label
  `alert` sejak 20:50 WIB (sebelum audit51) menolak setiap flush job
  `FENCE-REFUSED` rc=126. Containment run1 membersihkannya lewat
  clear-verify resmi; rerun mt + containment bersih 100/0 + 44/0.
  Akar tertinggalnya fence itu belum diinvestigasi.
- State awal = akhir: 918/919/920 `logged` `applied_at` NULL 3/3
  hash `c4134a04…` kedua billing, klaim nonfixture per-baris identik
  (warganet 61, deV2 spent 73), effect/prov 0, smoke root 302 /
  notify GET 405 / fence web 403 kedua billing. Alert outbox
  warganet 36→38 selama jendela (baris alert staging regresi/cron,
  bukan kirim live).

## Residual / keputusan owner

- **Rename induk C1/C2: keputusan owner** (§3) — pindah pohon backup
  ke induk root-only, `chattr +i` direktori puncak, atau mengetatkan
  permission induk aplikasi 777; sampai itu ada C1/C2 PARTIAL pada
  aspek jalur. Restore isi NOT RUN, butuh otorisasi tersendiri.
- **C3 backup warganet: belum, keputusan owner terpisah** (tidak
  disentuh; persetujuan hanya C1/C2).
- **`tokenwa`: pending keputusan owner** (tidak di-drop/dimutasi).
- **Restart daemon Docker nyata: NOT RUN**, otorisasi owner terpisah,
  host bersama produksi. Pause gagal live juga NOT RUN.
- **Tripay produksi: ditolak owner** — tidak diperiksa, tidak
  di-patch.
- **Provisioning OTP di luar staging: keputusan owner.** Tanpa env
  pepper/rahasia stub/allowlist lengkap endpoint fail-closed dan
  tidak ada jalur kirim live. OTP mitra plaintext
  (`mitra/tarik_saldo.php`, tabel `otp`) residual terpisah. Impostor
  proses terpisah dan crash paksa + shutdown handler NOT RUN runtime;
  `Secure` cookie bergantung header forwarded adalah residual desain
  untuk lingkungan nyata.
- Akar fence basi gen3872 (20:50 WIB) belum diinvestigasi (§4).
- Merge, pilot, capture, replay, kirim WA/OTP nyata, D17/
  response-loss: **NOT RUN**, tidak diotorisasi. D19 owner-handled,
  B14/CAPTURE HOLD.

Mohon **re-audit independen terarah** atas bundle audit51 ini: P1 OTP
admisi verifikasi/epoch/state/CSRF/pin stub/migrasi-sebelum-deploy,
P1 egress cek IP/IPv6 independen tanpa melemahkan penolakan endpoint
lebih awal, digest/ACL/risiko rename C1/C2, dan regresi kanonis
639/0 + 503/0 pada manifest segar termasuk kegagalan fence basi run1
yang dipertahankan. Tanpa GO/merge/produksi/pilot/capture sampai
owner memutuskan sesudah re-audit, termasuk keputusan terpisah untuk
rename induk C1/C2, C3, `tokenwa`, restart daemon Docker nyata,
Tripay produksi, dan provisioning OTP. Status **PARTIAL / RELEASE
HOLD**.
