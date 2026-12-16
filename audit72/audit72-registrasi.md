# Audit72 Worker C — Registrasi v2New/deV2: scope otorisasi server-side + insert atomik PASS staging; produksi tidak disentuh

**Tanggal:** 16 Desember 2026, ±07:37–07:50 WIB. **Worker C Audit72.**
Acuan: review independen Audit71 PR #8 `7754730891` butir registrasi
("public selection of existing router alone is not tenant
authorization if registration restricted: verify intended public
registration policy and server-side authorized scope, both callers
including successful index path via isolated captcha/WA stub if
feasible, no live send. Ensure customer+invoice insert atomic or
existing compensation; no historical backfill").
**Lingkup staging deV2 saja** (stbjkt, container `deV2` :4600, DB
`deV2`): tanpa kirim live (WA/captcha stub 127.0.0.1 di dalam
container), tanpa replay/charge/capture, checkout OFF
(`PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` terverifikasi), containment
ON tidak diubah (`bayarQR/qris_match.php` hash tetap `e85f52b0…`),
`min_writer_version=1`, B14/CAPTURE tidak diubah, Tripay deferred,
D19/D35 utuh (alert `enabled=0`, antrean historis 42 digest
`0ffc7e7e…` identik awal–akhir). Log **918/919/920 lestari**
`logged`, `amount=NULL`, `applied_at=NULL` awal–akhir. Produksi
tidak dieksekusi, tidak ada publish/posting GitHub, tidak ada
merge/pilot/rilis.

**Hasil persis: harness scope+atomik 30 PASS / 0 FAIL; E2E HTTP
`proses_registrasi.php` 9 PASS / 0 FAIL; E2E HTTP `regist/index.php`
via stub captcha/WA 7 PASS / 0 FAIL.** Deploy 3 berkas lewat wrapper
resmi `paylist-staging-deploy.sh` generation **12819**, DEPLOY-OK,
fence bersih, backup `.bak` di luar webroot
`/usr/local/app/deV2/backup-audit72-20261216/` (mode 700, `.bak`
600, termasuk `.env.bak-20261216-audit72` 600).

| Berkas | SHA256 sebelum → sesudah |
|---|---|
| `regist/index.php` | `4cc0ed6ed940c2ba86f4fb99c6327ef4d89aad56768547be2ac628f60bcdc0f0` → `40539baa0838f77e95f353ac003bee50fe01556af2ce8bb8e30101a912185c61` |
| `regist/proses_registrasi.php` | `389970ebaa665a2c7bee7afb22eb737b12ab02eaee13364427b9e8cb2721b1a9` → `31ee9fd7f83d9d7f27c5b9c4c673fb7123148e6c4810820e891d63dcc4126d19` |
| `functions/router_scope.php` | `1d1fd7fe6e017945b613c4cd9ecece252c97b3cbae3b43d56676cdc7ac1c6981` → `b35889cb6446c9a9d34d08c4a04a2d912169201d907f52870fcc202f8131e8ba` |
| `.env` staging (di luar webroot) | `d38cdff67a6e2bcf9f3eeaee0f3afe90d41171edb33f2a394aa5a074a925203a` → `74205530cb3fd07d3654cc66cf5dd1656c6e0fa21f81bf078829de0d7df77fa6` (tambah 1 kunci `REGISTRASI_PUBLIK_ROUTER=BANGKA`) |

Mode/owner live ketiga berkas 644 www-data:www-data. Diff + alat
uji di `audit72-work/` (`patch.diff` 450 baris, `harness-a72.php`,
`e2e-a72.sh`, `verify-e2e-a72.php`, `index-e2e-a72.sh`,
`stub-a72.php`, `verify-index-a72.php`, `logs/`), tidak diterbitkan.

## 1. Kebijakan registrasi publik terverifikasi + scope server-side

Bukti dari kode/konfigurasi staging (probe read-only + grep webroot):

- Registrasi publik **memang jalur yang dimaksudkan**:
  `regist/index.php` komentar 13 Nov 2026 "Pengunjung publik (belum
  login) tetap memilih dari dropdown karena tidak punya sesi",
  gerbang reCAPTCHA server-side, persetujuan syarat, task
  "Wait for response", status pelanggan `New`, audit aktor `publik`.
- **Tidak ada konfigurasi pembatas scope**: tidak ada kunci env
  registrasi/publik (nama kunci `.env` + env proses diperiksa, nilai
  secret tidak dicetak), tidak ada tabel config registrasi
  (`paylist_config` hanya `secret_hash`), grep webroot
  `PUBLIC_REGIST|REGIST[A-Z_]*|registrasi (publik|terbuka|aktif)`
  kosong di luar `regist/index.php`. Akibatnya sebelum Audit72:
  pilihan POST publik atas router apa pun yang ada di tabel router
  diterima (asal merchant resolve) — pilihan klien menjadi
  otorisasi tenant. Router baru yang ditambah ke tabel otomatis
  terbuka untuk publik.
- Celah scope kedua: super admin melewati daftar izinnya sendiri —
  helper Audit71 menerima router apa pun di tabel untuk super
  admin, padahal model `router_scope.php` menyatakan kebebasan
  super admin berasal dari `users.router='All'` eksplisit.
- `regist/proses_registrasi.php` tidak dirujuk caller mana pun di
  webroot dan tanpa captcha; sebelum Audit72 publik bisa membuat
  pelanggan+proforma di tenant mana pun yang merchant-nya resolve.

Perbaikan (satu helper bersama kedua caller, perilaku tidak bisa
berbeda antar jalur):

1. **`rs_publicRegistrationRouters()`** baru: allowlist server-side
   eksplisit `REGISTRASI_PUBLIK_ROUTER` (env proses, fallback `.env`
   via `v2_env`), nama router dipisah koma, hanya nama persis
   (case-sensitive) yang ada di tabel router yang berlaku; entri tak
   dikenal diabaikan. **Kosong/tidak diset = registrasi publik
   ditolak fail-closed untuk semua router.** Di staging diset
   `BANGKA` — satu-satunya router staging yang merchant-nya
   terdaftar (`zdin` belum), jadi tidak ada fungsi staging yang
   hilang. Tanpa default BANGKA diam-diam: nilai itu eksplisit di
   `.env`, dan harness membuktikan allowlist diganti ke `zdin`
   membuat publik BANGKA ditolak walau router+merchant sah.
2. **`rs_verifiedRegistrationRouter()`**: publik wajib router ∈
   allowlist; super admin wajib router ∈ daftar izinnya
   (`rs_allowedRouters`, `All` mengembang, daftar eksplisit
   membatasi) ∩ tabel router; operator non-super terkunci sesi
   seperti sebelumnya (POST diabaikan). Sesudah scope, label tetap
   wajib resolve ke tepat satu merchant — unknown/ambigu/
   `__default__`/case-beda ditolak sebelum INSERT. Hasil kini
   menyertakan `scope` (`publik|super|operator`) dan dicatat ke
   audit event kedua caller.
3. **Dropdown `regist/index.php`** hanya menampilkan scope
   terotorisasi: publik melihat allowlist, super admin melihat
   daftar izinnya. Markup tidak diubah. Render live publik sesudah
   deploy: opsi router tepat 1× `BANGKA`, 0× `zdin`.
4. Baris lama **tidak di-backfill**: proforma `router IS NULL`
   tetap **332** awal–akhir; hitungan akhir pelanggan 80 / proforma
   415 sama dengan awal (fixture dibersihkan; baris append-only
   generasi alokasi + audit_log fixture tetap, hanya dihitung).

Gerbang port produksi (belum dieksekusi): `REGISTRASI_PUBLIK_ROUTER`
wajib diset eksplisit di `.env` produksi sebelum port — tanpa itu
registrasi publik produksi ditolak fail-closed (operator/super
tetap jalan). Ini sejalan gerbang Audit71 merchant BANGKA dibuat
dulu di jendela.

## 2. Kedua caller teruji, termasuk jalur sukses index via stub

Harness helper (container deV2, fixture dibersihkan, **30/0**):
allowlist dari `.env` = `[BANGKA]`; publik BANGKA ok
`scope=publik` merchant `mid_6d150e02…`; publik
zdin/unknown/kosong/null/`__default__`/case-beda ditolak;
allowlist=`zdin` → publik BANGKA ditolak, zdin lolos scope tapi
ditolak merchant belum terdaftar; allowlist kosong → fail-closed;
allowlist campuran → hanya BANGKA persis; ambigu dua merchant
ditolak + rollback pulih; operator terkunci; super izin BANGKA
saja → POST zdin ditolak **scope** ("di luar izin"), super `All` →
zdin ditolak merchant; operator tanpa router ditolak.

E2E HTTP `proses_registrasi.php` staging (:4600) + verifikasi DB
(**9/0**): zdin/unknown/tanpa router/`__default__` → **422** tanpa
INSERT; BANGKA → 200 "Registrasi berhasil",
`pelanggan.router=BANGKA`, `proforma.router=BANGKA`, snapshot
merchant BANGKA (bukan `__default__`), kode unik 151 total 151200
mod 200. Hanya 1 pelanggan + 1 proforma fixture dari 6 POST.

E2E HTTP `regist/index.php` via stub terisolasi (**7/0**): salinan
berkas live di `/tmp/a72test` di dalam container, diff terhadap
live **hanya 2 URL** (siteverify reCAPTCHA →
`http://127.0.0.1:18099/siteverify`, WA →
`http://127.0.0.1:18099/send/message`); kode scope/transaksi persis
berkas live, `php -l` bersih, server stub + server index hanya
127.0.0.1 container, dibersihkan sesudahnya (`/tmp` container bebas
sisa a72). Hasil: GET render 200 dropdown publik hanya BANGKA;
POST captcha gagal → ditolak; POST zdin → ditolak scope; POST
sukses BANGKA → **302** `sukses.php`, pelanggan `New` router
BANGKA, proforma router BANGKA + snapshot merchant BANGKA, 1 task
"Wait for response", stub WA kena **tepat 1×** (hanya pada sukses;
captcha stub 4×), report stub tepat 1 baris lalu dibersihkan.
**Tanpa kirim live.** Render live GET 200, 1 blok script inline
lolos `node --check`; klik-through browser **NOT RUN** (markup UI
tidak diubah, hanya opsi dropdown; jalur POST sukses dibuktikan
HTTP+stub).

## 3. Insert pelanggan+invoice atomik, kegagalan di tengah teruji

Celah lama: kedua caller sudah `begin_transaction`/`commit`, tetapi
prepare/bind/execute/commit tidak diperiksa dan `catch (Exception)`
saja — mysqli mode non-strict (PHP 7.4 / `MYSQLI_REPORT_OFF`)
mengembalikan `false` tanpa exception, sehingga kegagalan insert
kedua bisa ter-commit diam-diam. Di index, WA/audit/alokasi juga di
dalam `try` yang sama sesudah commit: kegagalannya memicu rollback
semu + pesan Error atas registrasi yang sudah sah.

Perbaikan kedua caller:

- **`rs_stmt_insert_or_throw()`** bersama: cek eksplisit
  prepare/bind/execute/`affected_rows===1`, melempar
  `RuntimeException` pada kegagalan apa pun.
- Transaksi hanya berisi insert: index pelanggan+proforma+task,
  proses pelanggan+proforma; `begin_transaction` dan `commit`
  diperiksa `=== false`; `catch (Throwable)` → rollback.
- Sesudah commit, alokasi kode/audit/WA best-effort terpisah:
  kegagalannya tidak menggagalkan registrasi ter-commit.
- Tabel pelanggan/proforma/task InnoDB (terverifikasi), sql_mode
  strict.

Bukti kegagalan di tengah (`biaya_instalasi=A72-BUKAN-ANGKA`,
insert proforma gagal sesudah pelanggan, decimal strict):

- Harness mode `MYSQLI_REPORT_OFF` (simulasi false-return):
  helper melempar, rollback, pelanggan fixture 0 + proforma 0;
  jalur sukses mode sama: keduanya lahir router BANGKA.
- HTTP proses: **500**, tanpa sisa pelanggan/proforma fixture.
- HTTP index (stub): Error, tanpa sisa pelanggan/proforma/task,
  stub WA tidak kena.

Tidak ada kompensasi manual yang dibutuhkan; atomik transaksi
terbukti di kedua caller dan kedua mode error mysqli.

## Perintah yang dijalankan (ringkas)

```bash
# probe read-only staging (db, router, users role/router, 918/919/920,
# alert, fence, engine tabel, nama kunci env tanpa nilai secret)
docker exec deV2 php /tmp/probe-a72.php
grep -RInE "PUBLIC_REGIST|REGIST[A-Z_]*|registrasi (publik|terbuka|aktif)" html --include='*.php'
# env staging: backup .bak luar webroot lalu tambah allowlist
bash /root/a72-work/env-a72.sh
# lint patch di container, deploy wrapper resmi (spec basis->patch SHA)
docker exec deV2 php -l /tmp/a72-lint-{index,proses,router}.php
bash /root/a72-work/deploy-a72.sh   # generation 12819 DEPLOY-OK
# harness + E2E kedua caller + verifikasi/cleanup fixture
docker exec deV2 php /tmp/harness-a72.php        # 30 PASS / 0 FAIL
bash /root/a72-work/e2e-a72.sh                   # 422x4, 500 atomik, 200 BANGKA
docker exec deV2 php /tmp/verify-e2e-a72.php     # 9 PASS / 0 FAIL
docker exec deV2 bash /tmp/index-e2e-a72.sh      # stub captcha/WA, 302 sukses
docker exec deV2 php /tmp/verify-index-a72.php   # 7 PASS / 0 FAIL
curl http://127.0.0.1:4600/regist/index.php      # render live 200, opsi BANGKA saja
node --check /tmp/a72-inline-0.js                # ok
```

## Matriks PASS / FAIL / NOT RUN

| Butir | Status | Bukti |
|---|---|---|
| Kebijakan publik terverifikasi dari kode/konfigurasi | **PASS** | publik dimaksudkan (captcha/syarat/dropdown), tanpa config scope sebelum Audit72 |
| Scope publik server-side, pilihan POST bukan otorisasi | **PASS** staging | allowlist `.env` BANGKA; allowlist=zdin/kosong menolak BANGKA; zdin 422 kedua caller |
| Scope super admin = daftar izin | **PASS** | super BANGKA-saja ditolak zdin scope; super All ditolak merchant |
| Operator terkunci sesi | **PASS** | harness, POST diabaikan |
| Unknown/ambigu/kosong/case-beda/`__default__` ditolak | **PASS** | harness 30/0 + E2E 422 |
| Tanpa default BANGKA diam-diam / backfill lama | **PASS** | allowlist eksplisit; proforma NULL tetap 332 |
| Jalur sukses index via captcha/WA stub, tanpa kirim live | **PASS** | 302, WA stub tepat 1×, diff salinan hanya 2 URL |
| Jalur sukses proses | **PASS** | 200, router+snapshot BANGKA, kode 151 mod 200 |
| Atomik pelanggan+invoice (+task index), gagal di tengah | **PASS** | REPORT_OFF harness + HTTP 500/Error kedua caller, nol sisa |
| UI dropdown scope | **PASS** render live + node --check; klik-through browser **NOT RUN** | markup tak diubah, opsi publik BANGKA saja |
| 918/919/920 + 42 alert historis lestari | **PASS** | digest identik awal–akhir |
| Containment ON / checkout OFF / min=1 | **PASS** tidak diubah | qris_match hash tetap, checkout env 0, fence min 1 |
| Regresi kanonis deV2 penuh | **NOT RUN** | harness terarah saja; `router_scope.php` berubah, suite penuh wajib sebelum port |
| Port produksi + set allowlist produksi | **BLOCKED** jendela/gerbang lain | bukan RELEASE APPROVED |

## Residual terbuka (tidak diklaim selesai)

- `proses_registrasi.php` publik tetap tanpa captcha (kini terbatas
  allowlist scope) dan `tagihan`/`layanan` POST tidak divalidasi
  server-side di kedua caller (UI index readonly, POST dipercaya).
  Keputusan owner diperlukan: captcha di proses, wajib sesi, atau
  validasi layanan/tagihan dari tabel `pppoe`. Di luar scope
  Audit72, tidak diubah diam-diam.
- Race `getNextIdPelanggan` (MAX+1) dan cek duplikat nomor HP di
  index belum atomik terhadap request bersamaan; insert-nya sendiri
  atomik dan kegagalan unik akan rollback utuh.
- `commit` mengembalikan false sesudah commit sebenarnya berhasil
  adalah ambigu bawaan mysqli; dilaporkan Error + rollback dicoba.
- `.env` staging mode 644 (pre-existing, berisi secret) tidak
  diubah di pekerjaan ini; backup Audit72 mode 600 di dir 700.

Status tetap **PARTIAL / RELEASE HOLD**. Butir registrasi review
Audit71 tertutup di staging deV2; tersisa regresi kanonis atas
freeze baru, keputusan residual proses/captcha, dan port dalam
jendela terotorisasi dengan allowlist produksi eksplisit.
