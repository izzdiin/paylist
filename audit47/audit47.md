# Audit47 — Env stub WA warganet staging + inventaris Fonnte produksi (read-only)

**Tanggal:** 13 Des 2026. **Keputusan owner:** 13 Des 2026 12:44 WIB.
**Lingkup:** (1) staging warganet saja (laptopgrt2, container
`warganet-staging` :3110) untuk env stub WA + rerun manual audit41;
(2) inventaris referensi Fonnte produksi **read-only** (v2New stbjkt
:4660 dan warganet laptopgrt :3100) — produksi tidak diubah.
Tanpa merge, pilot, capture, replay antrean lama, atau kirim
WA/email/router live. Status keseluruhan tetap
**PARTIAL / RELEASE HOLD**; bundle ini bukan GO.

Bukti diterbitkan di direktori `audit47/` pada branch
`fix/mvp-p1-legacy`: `audit47.md` (bundle ini),
`audit47-wg-env.md`, `audit47-fonnte-prod.md`, beserta
skrip/log jalur env di `wg-env/` dan `MANIFEST.tsv` (SHA256 semua
berkas terbit selain manifest itu sendiri). Nilai token/rahasia
tidak dicetak di mana pun.

## 1) Env stub WA warganet — rerun manual a41 62/0 (dari 61/1)

Menutup temuan audit46-regresi: `wg-manual-a41` **61 PASS / 1 FAIL**
karena assertion WA stub membutuhkan `PAYLIST_WA_GATEWAY_URL` di
dalam job worker, sedangkan env itu tidak bisa diteruskan pemanggil
ke job nyata (`PRL_TEST_ENV` stub-only audit44).

Env container utama saja tidak cukup: job worker adalah container
efemeral baru dari image yang sama, jadi env container utama tidak
diwarisi otomatis. Dua lapis dipasang, tanpa bypass containment:

1. **Definisi container** `warganet-staging` di-recreate identik
   (image `sha256:faae0a736491f9cb33547d9204632f9b67a903966ceaf3bf2743d7d6c4f3fb96`,
   restart `unless-stopped`, network `staging-net` IP 172.21.0.2,
   DNS 172.21.0.1, port 3110:80, volume
   `/usr/local/app/app-warganet-staging/html:/var/www/html`,
   extra_hosts `wa.netter.my.id` + `wawarga.netter.my.id` →
   127.0.0.1) ditambah satu env:
   `PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send` (stub WA
   terisolasi harness audit41 di loopback container; job berbagi
   network namespace container, jadi loopback job = stub itu,
   bukan gateway nyata). ID container berubah `694a33fd370d…` →
   `042a49af4abf…`; IP dipertahankan eksplisit 172.21.0.2.
2. **Definisi job kanonis** `/usr/local/bin/paylist-run-lib.sh`
   (host laptopgrt2 saja): helper baru `prl_wa_stub_env` membaca
   `PAYLIST_WA_GATEWAY_URL` dari definisi container target dan
   mewariskannya ke job **hanya** bila persis pola stub loopback
   `http://127.0.0.1:<port>/send`. Nilai ada tetapi bukan loopback
   stub (gateway nyata, IP LAN, path lain, query/userinfo, nama
   `localhost`) atau definisi tidak terbaca = **fail-closed return
   125 sebelum fence diambil**. Env absen = tidak diwariskan
   (worker fail-closed seperti sebelumnya). Guard audit44 tidak
   berubah: `PRL_TEST_ENV` tetap ditolak untuk label nyata, label
   `effect` + supervisor allowlist + fence/ack kanonis tetap jalur
   satu-satunya. SHA run-lib `83a5990a…` →
   `02785f7156e0f64eb516aaa51ad95f39fe226e4f4b499fd3edc869c72cc05ac2`
   (mode 755 dipertahankan). Salinan run-lib deV2 di stbjkt tidak
   disentuh tugas ini, jadi **SHA run-lib deV2/wg kini berbeda** —
   penyamaan/re-audit adalah keputusan terpisah.

Berkas aplikasi staging tidak diubah. Harness/drive audit41 tidak
diubah (SHA host = workspace: drive `a80594da…`, harness
`f3205c03…`); assertion asal dipertahankan persis.

### Backup dan rollback

Backup `.bak` **di luar webroot** sebelum perubahan apa pun,
`/usr/local/app/app-warganet-staging/backup-audit47-20261213/`
(mode 700): `paylist-run-lib.sh.bak` SHA `83a5990a…` (asli
pra-audit47), `paylist-wg-cron.sh.bak` SHA `84a916fc…` (tidak
diubah, cadangan), `warganet-staging.inspect.json.bak` (mode 600)
SHA `e3cee399…`.

Container lama tidak dihapus: berhenti dengan nama
`warganet-staging-pre-a47-20261213` (ID `694a33fd370d…`, Exited 0)
sebagai rollback instan. Rollback env, di bawah singlewriter lock
+ intent dan fence absen: (1) `docker rm -f warganet-staging`;
(2) `docker rename warganet-staging-pre-a47-20261213 warganet-staging`
lalu `docker start warganet-staging`; (3) salin kembali
`paylist-run-lib.sh.bak` ke `/usr/local/bin/paylist-run-lib.sh`;
(4) smoke `curl http://127.0.0.1:3110/` harap 302, fence absen,
state probe 918/919/920 `logged`. Sesudah rollback,
`wg-manual-a41` kembali 61/1 (env stub absen di job) — itu keadaan
pra-audit47 yang diketahui. Container lama boleh dihapus operator
sesudah audit47 diterima; penghapusan tidak dilakukan tugas ini.

### Hasil persis

| Uji | Hasil |
|---|---|
| Helper `prl_wa_stub_env` unit lokal (fake docker) | **15 PASS, 0 FAIL** (loopback lolos; absen kosong; https gateway nyata, IP LAN, path lain, query, `localhost`, inspect gagal semua ditolak) |
| Uji negatif live host | **7 PASS, 0 FAIL** (`PRL_TEST_ENV` label `effect` → 125 sebelum fence; dummy container env `https://wawarga.netter.my.id/send` tidak pernah start → helper rc=1 dan job ditolak 125 sebelum fence; fence absen, tidak ada job container) |
| Rerun `wg-manual-a41` 12:48:33–12:48:54 WIB | rc=0 **62 PASS, 0 FAIL** (setup 2, legacy 14, manual 21, lockorder 3, topup 3, source 6, wa-prep 5, wa 1, cleanup 7) |
| Flush job kanonis di rerun | `sent=1, cancelled=1, requeued=0, by_kind.wa=1, pending_total=0`, hits stub **2**, assertion lama `worker source kanonis: mismatch cancelled, benar sent via stub` **PASS** |
| Smoke akhir | root 302, notify GET 405, fence host+container absen, intent absen, stub 18099 mati sesudah harness (port ditolak errno 111) |

Tick cron alami sesudah recreate juga terbukti jalan lewat jalur
kanonis: ack generation 2061 `watchdog` dan 2063 `effect` dengan
`container_id` baru `042a49af…`, `verified_quiescence=1`, fence
bersih. Effect outbox tetap 0, jadi tick itu tidak mengirim WA apa
pun.

### Egress: stub saja, tanpa WA live

- Env job hanya bisa loopback: pewarisan menolak nilai
  bukan-`127.0.0.1` sebelum fence (uji negatif di atas), dan kode
  worker tidak punya fallback URL gateway live.
- Nama gateway nyata di container resolve ke loopback:
  `getent hosts wa.netter.my.id wawarga.netter.my.id` →
  `127.0.0.1` keduanya (extra_hosts dipertahankan di definisi baru).
- Probe TCP tanpa payload dari container: `wa.netter.my.id:443`,
  `wawarga.netter.my.id:443`, dan `127.0.0.1:18099` (stub mati)
  semua **ditolak errno 111**. Tidak ada koneksi ke gateway nyata
  dan tidak ada payload WA yang dikirim ke mana pun selain stub
  loopback harness (hits=2, nomor fixture).
- Konsekuensi env permanen: tick cron worker yang menemukan baris
  WA saat stub tidak jalan akan mencoba loopback 18099, ditolak,
  lalu requeue backoff — tetap tanpa kirim live, setara fail-closed
  env-hilang sebelumnya dari sisi egress. Jalur alert tidak memakai
  env ini dan tidak diubah (`alert_outbox=34`, `alert_enabled=1`
  sebelum dan sesudah).

### Integritas state (awal = akhir)

- Log 918/919/920 tetap `logged` 3/3, `applied_at` NULL, hash
  `c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`,
  tanpa replay — di state awal, sesudah recreate, dan akhir.
- Klaim nonfixture identik: `[61,"115932722886"]`, root
  `paylist_spent_claims` n=61
  `f8729922390c3a088d69e71c345466ac3057551a810773626f4fe4a9b3306057`,
  quarantine/ambiguity 0, **PER-ROW-IDENTIK** awal–akhir.
- Effect outbox 0, prov 0, fixture bersih (cleanup harness 7/0).

## 2) Inventaris Fonnte produksi — read-only, menunggu persetujuan per item

Inventaris saja (±12:44–12:52 WIB): SSH read-only ke kedua box
berhasil (stbjkt hostname `warganet`, container `v2New` :4660,
mount live `/usr/local/app/v2New/html` → `/var/www/html`;
laptopgrt hostname `warganet-AOHAPPY`, container `warganet` :3100,
mount live `/usr/local/app/app-warganet/html` → `/var/www/html`).
Pencarian `grep -R -I -i -E "fonnte|tokenwa"`; baris konteks
disaring redaksi lokal sebelum tampil sehingga nilai token tidak
pernah tercetak. **Tidak ada berkas produksi diubah, tidak ada
restart.** Database produksi tidak di-query; isi/jumlah baris
tabel `tokenwa` live **tidak diperiksa** (butuh kredensial; di
luar cakupan inventaris berkas). "Live" = di dalam `html/` yang
ter-mount ke container; backup di luar `html/` didaftar terpisah
(C1–C3).

| Produksi | Berkas live cocok | Helper curl API Fonnte | Token hardcoded | Tautan promo bertoken | Komentar saja | Rujukan tabel `tokenwa` |
|---|---|---|---|---|---|---|
| v2New (stbjkt :4660) | 9 | 5 | 5 berkas | 2 | 2 | 2 berkas |
| warganet (laptopgrt :3100) | 16 | 11 | 8 berkas | 3 | 0 | 8 berkas |

Temuan paling mendesak untuk keputusan owner (bukan tindakan di
inventaris ini):

1. **Token Fonnte hardcoded di tautan promo halaman member**
   (v2New 2 berkas, warganet 3 berkas): URL
   `api.fonnte.com/send?target=…&token=…&redirect=…` tertanam di
   JavaScript halaman member, jadi token terekspos ke siapa pun
   yang membuka halaman itu. Nomor target juga hardcoded (tidak
   dicetak di sini).
2. **`hotspot-review.rsc` warganet di webroot** memuat 4 entri
   netwatch MikroTik `disabled=yes` dengan URL API Fonnte bertoken
   hardcoded di query. Berkas ekspor konfigurasi ini berada di
   `html/` live.
3. **Header `Authorization:` literal** (token hardcoded di kode,
   bukan dari DB) di 3 berkas `regist/` v2New dan 4 berkas
   warganet (`cust/save.php`, `finance/bill_wa.php`,
   `finance/bill_addproforma+wa.php`, `member/login_otp.php`).
4. Sisanya mengambil token dari tabel DB `tokenwa`
   (`SELECT token FROM tokenwa`) lalu curl ke API Fonnte —
   penghapusannya berarti mengganti jalur kirim WA di titik-titik
   itu, bukan sekadar menghapus teks.

### Daftar persetujuan penghapusan per item (centang = setuju ditindaklanjuti)

Produksi v2New — stbjkt, `/usr/local/app/v2New/html` (live):

- [ ] **V1. `cust/in.php`** (baris 69, 79) — helper curl API Fonnte
  notifikasi pembayaran berhasil; token dari tabel `tokenwa`.
  Token hardcoded: tidak.
- [ ] **V2. `task/servicechange.php`** (baris 72–82) — komentar +
  `SELECT token FROM tokenwa` + helper curl API Fonnte.
  Token hardcoded: tidak.
- [ ] **V3. `regist/grup.php`** (baris 6, 15) — helper curl API
  Fonnte; header Authorization literal. Token hardcoded: ya.
- [ ] **V4. `regist/grup_list.php`** (baris 6, 15) — sama seperti
  V3. Token hardcoded: ya.
- [ ] **V5. `regist/send_grup.php`** (baris 6, 16) — sama seperti
  V3. Token hardcoded: ya.
- [ ] **V6. `member/index_promonotif.php`** (baris 243) — tautan
  promo JavaScript bertoken. Token hardcoded: ya, terekspos di
  halaman member.
- [ ] **V7. `member/index_trafik.php`** (baris 343) — tautan promo
  sama seperti V6. Token hardcoded: ya, terekspos di halaman
  member.
- [ ] **V8. `member/login.php`** (baris 142) — komentar saja
  ("bukan Fonnte"). Bukan jalur Fonnte; penghapusan hanya
  kosmetik. Token hardcoded: tidak.
- [ ] **V9. `wa/import_session.php`** (baris 22) — komentar saja
  soal format ID sesi Fonnte. Token hardcoded: tidak.

Produksi warganet — laptopgrt, `/usr/local/app/app-warganet/html`
(live):

- [ ] **W1. `cron/status-fonnte.php`** (baris 35, 43) —
  `SELECT token FROM tokenwa` + helper curl API Fonnte.
  Token hardcoded: tidak.
- [ ] **W2. `cron/wa_isolir.php`** (baris 4, 12) — token dari
  `tokenwa` + helper curl API Fonnte. Token hardcoded: tidak.
- [ ] **W3. `cron/wa-paid.php`** (baris 4, 12) — sama seperti W2.
  Token hardcoded: tidak.
- [ ] **W4. `cron/wa-unpaid.php`** (baris 5, 14) — sama seperti
  W2. Token hardcoded: tidak.
- [ ] **W5. `cust/in.php`** (baris 59, 69) — notifikasi pembayaran
  berhasil, token dari `tokenwa`, helper curl API Fonnte.
  Token hardcoded: tidak.
- [ ] **W6. `cust/save.php`** (baris 16–17, 37) — endpoint API
  Fonnte, header Authorization literal. Token hardcoded: ya.
- [ ] **W7. `finance/in.php`** (baris 60, 70) — token dari
  `tokenwa`, helper curl API Fonnte. Token hardcoded: tidak.
- [ ] **W8. `finance/bill_wa.php`** (baris 49, 63) — helper curl
  API Fonnte, header Authorization literal. Token hardcoded: ya.
- [ ] **W9. `finance/bill_addproforma+wa.php`** (baris 81, 95) —
  sama seperti W8. Token hardcoded: ya.
- [ ] **W10. `member/index.php`** (baris 244) — tautan promo
  bertoken di JavaScript member. Token hardcoded: ya, terekspos
  di halaman member.
- [ ] **W11. `member/index_promonotif.php`** (baris 244) — sama
  seperti W10. Token hardcoded: ya, terekspos di halaman member.
- [ ] **W12. `member/index_trafik.php`** (baris 344) — sama
  seperti W10. Token hardcoded: ya, terekspos di halaman member.
- [ ] **W13. `member/login_otp.php`** (baris 61, 66) — helper curl
  API Fonnte untuk OTP, header Authorization literal.
  Token hardcoded: ya.
- [ ] **W14. `payment/Tripay.php`** (baris 248) — hanya rujukan
  tabel `SELECT token FROM tokenwa`; curl sesudahnya (baris 258)
  menuju gateway internal `wa.netter.my.id`, bukan API Fonnte,
  dan `$token` tidak terlihat dipakai pada blok itu. Query
  `tokenwa` tampak sisa tak terpakai — verifikasi ulang sebelum
  dihapus. Token hardcoded (Fonnte): tidak.
- [ ] **W15. `task/servicechange.php`** (baris 68–78) — komentar +
  `SELECT token FROM tokenwa` + helper curl ke
  `warga.fonnte.com/send`. Token hardcoded: tidak.
- [ ] **W16. `hotspot-review.rsc`** (baris 1742, 1745, 1748, 1751)
  — ekspor konfigurasi MikroTik di webroot: 4 entri netwatch
  `disabled=yes` dengan URL API Fonnte dan token hardcoded di
  query, target grup WA hardcoded (tidak dicetak di sini).
  Token hardcoded: ya, di berkas webroot.

Di luar webroot live (backup/karantina) — bukan jalur aktif:

- [ ] **C1.** v2New `/usr/local/app/v2New/backup-cutover-20261024/`:
  `v2-html/` dan `v2New-html/` masing-masing 11 berkas pola sama
  (`cust/in.php`, `cust/save.php`, `member/index.php`,
  `member/index_promonotif.php`, `member/index_trafik.php`,
  `member/login_otp.php`, `regist/grup_list.php`, `regist/grup.php`,
  `regist/send_grup.php`, `task/servicechange.php`,
  `wa/import_session.php`). Salinan cutover 24 Okt 2026, tidak
  ter-mount ke container.
- [ ] **C2.** `v2-dump-20261024.sql` di direktori yang sama —
  memuat struktur tabel `tokenwa` (`CREATE TABLE tokenwa`,
  `LOCK TABLES tokenwa`); tidak ditemukan `INSERT INTO tokenwa`
  (0 baris cocok), jadi dump tidak terdeteksi menyimpan nilai
  token. Isi kolom tidak diperiksa lebih jauh.
- [ ] **C3.** warganet `/usr/local/app/app-warganet-backups/`
  (ter-mount `/var/backups-warganet`, bukan webroot):
  `20261125-bak-webroot/payment/Tripay.php.bak-tipepayment-20261022`,
  `20261125-bak-webroot/finance/in.php.bak-tipepayment-20261022`,
  `20261125-bak-webroot/cust/in.php.bak-tipepayment-20261022` —
  salinan .bak lama pola tokenwa/API Fonnte yang sama seperti
  versi live-nya. Karantina
  `/usr/local/app/app-warganet/quarantine-20261022`: tidak ada
  kecocokan fonnte/tokenwa.

Tabel database:

- [ ] **D1. Tabel `tokenwa`** dirujuk kode live kedua produksi
  (`SELECT token FROM tokenwa`): v2New 2 berkas (V1–V2), warganet
  8 berkas (W1–W5, W7, W14, W15). Struktur tabel terkonfirmasi
  dari dump backup C2. Isi/jumlah baris tabel live **tidak
  diperiksa** dalam inventaris ini (membutuhkan kredensial DB);
  nilai token tidak dicetak di mana pun. Penghapusan tabel hanya
  aman sesudah semua rujukan kode di atas dicabut.

Item V8–V9 hanya komentar; item lain adalah jalur kirim WA aktif
atau token terekspos, sehingga penghapusan per item perlu
pengganti jalur kirim (gateway internal) dan, untuk token yang
pernah terekspos (V3–V7, W6, W8–W13, W16), pertimbangan rotasi
token oleh owner. **Penghapusan produksi menunggu persetujuan
owner per item (V1–V9, W1–W16, C1–C3, D1) sebelum tindakan apa
pun; produksi tidak diubah dalam audit47.**

## Residual / NOT RUN gabungan

- Suite regresi lain audit46 (D20, cross, x4c, MT, manual a42,
  containment, DDL migv3) **NOT RUN** di audit47; yang di-rerun
  hanya manual audit41 warganet sesuai tugas. Hasil audit46 suite
  lain tidak diklaim ulang sebagai bukti audit47.
- **SHA run-lib deV2/wg kini berbeda** (`02785f71…` di laptopgrt2,
  salinan deV2 di stbjkt tidak disentuh); penyamaan adalah
  keputusan terpisah. deV2 **NOT RUN / tidak disentuh** di audit47.
- Render UI browser: **NOT RUN** (tidak ada perubahan UI; smoke
  HTTP saja).
- Container lama `warganet-staging-pre-a47-20261213` masih ada
  berhenti di host sebagai rollback; penghapusannya menunggu
  penerimaan operator.
- **Isi tabel `tokenwa` live tidak diperiksa** (database produksi
  tidak di-query); yang tercatat rujukan kodenya dan struktur
  tabel di dump backup C2.
- **Penghapusan/penggantian jalur Fonnte produksi menunggu
  persetujuan owner per item** (V1–V9, W1–W16, C1–C3, D1);
  produksi tidak diubah, tidak ada restart.
- **Pencabutan/rotasi token di provider tetap owner**, NOT RUN di
  sini; token yang pernah terekspos wajib dianggap berpotensi
  terekspos.
- **Restart daemon Docker sungguhan NOT RUN**, menunggu jam sepi
  dan persetujuan owner terpisah (residual audit46); yang terbukti
  simulasi wipe rantai + prearm + rekonsiliasi + gerbang worker.
- D17/response-loss Android: **NOT RUN**. D19 tetap
  owner-handled. DDL live, D-state: NOT RUN.
- Produksi (selain inventaris read-only), merge, pilot, capture,
  replay antrean lama, kirim WA/email/router live: **NOT RUN**,
  tidak diotorisasi.

Mohon **re-audit independen terarah** atas audit47 ini:
pewarisan env stub WA loopback-only di definisi container/job
warganet staging + rerun manual a41 62/0 (negatif 7/0, unit
15/0, tanpa WA live, rollback container lama dipertahankan), dan
inventaris Fonnte produksi read-only beserta daftar persetujuan
per item V1–V9/W1–W16/C1–C3/D1 (dengan NOT RUN isi tabel
`tokenwa` live dinyatakan). Tanpa GO/merge/produksi/pilot/capture
sampai owner memutuskan sesudah re-audit. Status
**PARTIAL / RELEASE HOLD**.
