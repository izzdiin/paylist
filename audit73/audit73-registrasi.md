# Audit73 Worker B — Registrasi v2New/deV2: harga katalog server-side + captcha/sesi + race ID/telepon PASS staging; produksi tidak disentuh

**Tanggal:** 16 Desember 2026, ±09:00–09:19 WIB. **Worker B Audit73.**
Acuan: review independen Audit72 `7756404799` butir registrasi
v2New ("POST tagihan/layanan is direct financial integrity issue:
server-side lookup of authorized plan/price and reject
tampered/unknown/negative amounts both callers before INSERT;
public process endpoint without captcha: same existing captcha or
authenticated session, avoid breaking public signup, no new auth
architecture; MAX+1/phone race: accept residual only if unique
constraints/rollback proven and no duplicate account/financial
effects, otherwise targeted fix").
**Lingkup staging deV2 saja** (stbjkt, container `deV2` :4600, DB
`deV2`): tanpa kirim live (captcha/WA stub 127.0.0.1 di dalam
container), tanpa replay/charge/capture, checkout OFF
(`PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` terverifikasi awal–akhir),
containment ON tidak diubah (`bayarQR/qris_match.php` hash tetap
`decb05c4…`), `min_writer_version=1`, D35 utuh (alert
`enabled=0`, antrean historis 42 digest `0ffc7e7e…` identik
awal–akhir). Log **918/919/920 lestari** `logged`,
`amount=NULL`, `applied_at=NULL` awal–akhir. Produksi tidak
dieksekusi, tidak ada publish/posting GitHub, tidak ada
merge/pilot/rilis.

**Hasil persis: harness terarah 50 PASS / 0 FAIL; E2E HTTP stub
kedua caller + race paralel + sesi live terverifikasi DB 15 PASS /
0 FAIL; regresi kanonis deV2 atas freeze baru 503 PASS / 0 FAIL**
(d20 170, x4c 108, mt 100, manual-a41 70, manual-a42 11,
containment 44; 09:10:23–09:18:06 WIB, suite tgz audit72
`b472cd13…` assertion tidak diubah, hanya label run diganti
audit73). Deploy 3 berkas lewat wrapper resmi
`paylist-staging-deploy.sh` generation **13070**, DEPLOY-OK,
fence bersih, backup `.bak` di luar webroot
`/usr/local/app/deV2/backup-audit73-20261216/` (mode 700, `.bak`
600, hash backup = basis audit72 persis).

| Berkas | SHA256 sebelum → sesudah |
|---|---|
| `regist/index.php` | `40539baa0838f77e95f353ac003bee50fe01556af2ce8bb8e30101a912185c61` → `98b97d5050cb680864994d7220da16944b5abd14b87bac294177f13b660f4909` |
| `regist/proses_registrasi.php` | `31ee9fd7f83d9d7f27c5b9c4c673fb7123148e6c4810820e891d63dcc4126d19` → `43fd9acc4e114f9bbb1addebc8a58e18a1db8456541d189c7cb9d03739fed21f` |
| `functions/router_scope.php` | `b35889cb6446c9a9d34d08c4a04a2d912169201d907f52870fcc202f8131e8ba` → `4941e9aad8133a564e8c51993194f3e7e046b7de2f5b379d13f004db02336202` |

Mode/owner live ketiga berkas 644 www-data:www-data, `php -l`
bersih di container. **Freeze deV2 terdampak**: manifest 31
berkas audit72 (`40b12d41…`) dengan tepat 3 hash di atas diganti
→ freeze baru **`b25183bf1d03df111f854f65d24c732961675816c257080a83a018bb6d64cc65`**,
`sha256sum -c` live 31/31 OK sebelum dan sesudah regresi.
Source final + diff + alat uji di `audit73-work/registrasi/`
(`patch.diff` sha256 `b43df08c…`, `harness-a73.php`,
`e2e-a73.sh`, `stub-a73.php`, `verify-a73.php`, deploy/drive,
manifest freeze), log di `audit73-work/logs/`, tidak diterbitkan.

## 1. Paket/harga terotorisasi server-side, kedua caller

Bukti awal (probe read-only): katalog adalah tabel `pppoe`
(`name`, `comment` = harga; sumber yang sama dengan
`regist/get_tagihan.php` dan dropdown), berisi juga profil
sistem `default`/`default-encryption` (comment kosong), `ISOLIR`
(Rp0) dan `Free 50Mbps` (Rp0) yang sebelumnya ikut ditawarkan
dropdown publik dan diterima POST dengan tagihan berapa pun.
Definisi paket jual yang sudah ada di `member/layanan.php`:
comment numerik > 0 dan bukan profil sistem.

Perbaikan satu helper bersama kedua caller
(`rs_registrationPlanPrice()` di `functions/router_scope.php`,
dipanggil sesudah scope router Audit72, sebelum INSERT):

1. `layanan` wajib persis satu baris katalog (case-sensitive,
   tanpa spasi tepi); unknown/ambigu nama ganda/profil sistem
   ditolak. Harga katalog kosong/bukan angka/negatif =
   fail-closed, tidak menebak dari POST.
2. **Publik** hanya paket jual berharga > 0 (definisi
   `member/layanan.php`): `Free 50Mbps`/`ISOLIR` publik ditolak.
   **Sesi terautentikasi** (operator/super) tetap boleh paket
   katalog Rp0 yang sah (Free/Partner, fungsi internal utuh),
   tetap bukan profil sistem.
3. POST `tagihan` wajib sama persis harga katalog dalam format
   kanonis (`0` atau digit tanpa nol depan): tampered `1`, `0`
   untuk paket berbayar, negatif, `159000.00`, kosong/null semua
   ditolak sebelum INSERT. Nilai yang ditulis ke
   pelanggan/proforma/audit/redirect adalah nilai server, bukan
   POST.
4. `biaya_instalasi` ditegakkan server-side mengikuti aturan
   yang selama ini hanya ada di JS index (Family 3Mbps 350000,
   selain itu 0; paket itu tidak ada di katalog staging sehingga
   unknown tetap ditolak): biaya tamper/negatif/kosong ditolak
   kedua caller.
5. Dropdown layanan index kini hanya katalog yang sama dengan
   validasi POST (`rs_registrationCatalogOptions()`): render
   live publik tepat 8 paket jual (Promo 50Mbps, 25Mbps, 15Mbps,
   Promo 75Mbps, Promo 125Mbps, 50Mbps, 100Mbps, Family 250),
   tanpa Free/ISOLIR/default, router tetap tepat `BANGKA`;
   markup tidak diubah, 1 blok script inline lolos
   `node --check`.

Bukti: harness matriks harga 19 penolakan + 3 penerimaan
(publik/operator/super) PASS; E2E stub proses: tamper/negatif/
unknown/Free-publik/ISOLIR/biaya-tamper → **422** tanpa INSERT,
sukses Promo 50Mbps 159000/0 → 200; E2E stub index: tamper/
unknown/Free-publik → alert penolakan tanpa INSERT, sukses →
302. Semua fixture sukses tersimpan `layanan=Promo 50Mbps`,
`tagihan=159000`, `biaya_instalasi=0`, router BANGKA, snapshot
merchant BANGKA `mid_6d150e02…`.

## 2. Endpoint publik: captcha yang sama atau sesi terautentikasi

`regist/proses_registrasi.php` sebelumnya tanpa captcha dan tanpa
caller UI di webroot (terverifikasi grep). Kini kedua caller
memakai gerbang yang sama (`rs_registrationCaptchaOrSession()`):
**sesi terautentikasi** (username sesi benar-benar ada di tabel
`users`) **atau reCAPTCHA yang sama** (widget/secret
`RECAPTCHA_SECRET`/siteverify yang sama persis index sebelumnya,
timeout 10 dtk, secret kosong/jaringan gagal = fail-closed
publik). Username sesi palsu diperlakukan publik (wajib captcha
+ scope publik), bukan operator. Tanpa arsitektur auth baru;
signup publik lewat index tidak berubah.

Bukti: harness sesi fixture tanpa captcha ok, username palsu/
publik tanpa captcha ditolak sebelum jaringan; E2E stub proses
tanpa captcha dan captcha salah → 422, captcha stub benar →
lanjut; index captcha salah → alert; live staging proses tanpa
captcha → 422 dan index tanpa captcha → alert captcha, keduanya
tanpa INSERT; **sesi operator fixture live** POST proses tanpa
captcha: tamper harga tetap 422 harga (auth tidak melewati
validasi harga), sukses harga persis → 200 dengan router POST
`zdin` diabaikan terkunci sesi BANGKA. Stub siteverify kena
tepat 31×, WA stub tepat 1× (hanya index sukses). **Tanpa kirim
live** (diff salinan stub vs live hanya 2 URL: siteverify +
WA).

## 3. Race MAX+1/telepon: constraint terbukti tidak cukup, perbaikan terarah terpasang

Bukti constraint (probe skema): `pelanggan` InnoDB hanya PK
`id_pelanggan`, **tidak ada unique `no_hp`** dan data historis
punya 1 grup nomor ganda (25 baris), sehingga unique index tidak
bisa dipasang tanpa membersihkan data lama (tidak dilakukan).
Sebelumnya index menghitung MAX+1 dan mengecek HP di luar
transaksi, proses memakai ID acak + cek eksistensi di luar
transaksi dan tanpa cek HP sama sekali — residual tidak bisa
diterima apa adanya, jadi perbaikan terarah:

1. Satu `GET_LOCK('paylist_registrasi_pelanggan', 10)`
   menserialkan cek-telepon + alokasi ID + INSERT + commit
   **kedua caller**; dilepas sesudah commit/rollback (finally),
   otomatis lepas bila koneksi mati; gagal dapat lock = tolak
   tanpa INSERT.
2. Di dalam transaksi ID memakai pola produksi v2New yang sama
   dengan `cust/add_cust.php` Audit68 (`MAX(id_pelanggan)+1 …
   FOR UPDATE`; `rs_nextCustomerId` id_prefix tidak dipakai
   karena tabel router produksi tidak punya kolom itu). PK tetap
   penjamin akhir dan kegagalan unik me-rollback utuh
   (atomik Audit72 dipertahankan: pelanggan+proforma[+task]).
3. Cek duplikat HP kini kedua caller di dalam lock+transaksi,
   dengan normalisasi server-side sama JS index (`0…`→`62…`,
   ditambah `+62…`/pemisah) dan pencocokan varian lama
   (`62…`/`0…`/`+62…`), sehingga varian format tidak melewati
   cek. Nomor tidak valid ditolak sebelum INSERT.

Bukti race (server stub multi-worker `PHP_CLI_SERVER_WORKERS=8`,
8 POST paralel): **telepon sama tepat 1×200 + 7×422 duplikat,
tepat 1 akun**; **telepon beda 8×200, 8 ID unik** (fixture total
12 ID unik, 12 telepon unik ternormalisasi, tanpa duplikat
akun/efek finansial: 12 pelanggan + 12 proforma harga server,
penolakan 0 INSERT). Harness membuktikan koneksi kedua tidak
dapat lock saat dipegang dan dapat sesudah release, next-ID =
MAX+1 di dalam transaksi, duplikat varian terdeteksi, rollback
bersih. Fixture dibersihkan (pelanggan 80 / proforma 415 / task
23 / proforma router NULL 332 kembali persis awal; audit_log
fixture append-only 15 termasuk 3 dari run pertama yang
dihentikan karena bug `wait` harness — race-nya sendiri selesai
1×200+7×422 — hanya dihitung, generasi alokasi append-only
tetap).

## Perintah yang dijalankan (ringkas)

```bash
# probe read-only staging (skema pppoe/pelanggan/proforma, katalog,
# constraint, 918/919/920, alert, fence, checkout, hash basis)
bash /tmp/probe-a73.sh; bash /tmp/probe2-a73.sh
# patch dari basis audit72 + lint container + deploy wrapper resmi
python3 patch-a73.py
bash /root/a73-patched/deploy-a73.sh        # generation 13070 DEPLOY-OK
# harness + E2E stub kedua caller + race + sesi live + verify/cleanup
bash /root/a73-patched/drive-a73.sh         # harness 50/0, verify 15/0
node --check /tmp/a73-inline-0.js           # ok, render live publik
# freeze baru + regresi kanonis deV2 persis artefak
sha256sum -c freeze-dev2-a73-manifest.txt   # 31/31 OK, freeze b25183bf…
bash /tmp/run-regresi-a73.sh                # 503 PASS / 0 FAIL
```

## Matriks PASS / FAIL / NOT RUN

| Butir | Status | Bukti |
|---|---|---|
| Lookup paket/harga server-side kedua caller sebelum INSERT | **PASS** staging | helper bersama, harness 50/0, E2E 422 tamper kedua caller |
| Tolak tampered/unknown/negatif/kosong/format non-kanonis | **PASS** | 19 penolakan harness + E2E proses/index |
| Publik hanya paket jual >Rp0; operator Rp0 sah tetap jalan | **PASS** | Free publik ditolak, operator/super Free ok harness |
| Biaya instalasi server-side | **PASS** | biaya tamper/negatif/kosong ditolak |
| Captcha sama atau sesi terautentikasi endpoint publik | **PASS** | proses tanpa/salah captcha 422 stub+live; sesi live 200 tanpa captcha, tamper tetap 422 |
| Signup publik tidak rusak | **PASS** | index sukses 302 stub, WA stub 1×, render live 200 dropdown katalog+router BANGKA, node --check |
| Race MAX+1/telepon tanpa duplikat akun/efek finansial | **PASS** | GET_LOCK+FOR UPDATE+cek HP dalam transaksi; race sama 1/8, beda 8/8 ID unik |
| Constraint unik/rollback | **PASS** sebagian terbukti | PK ID unik + rollback atomik; unique HP **tidak ada** dan tidak dipasang (duplikat historis) — diganti serialisasi lock |
| 918/919/920 + 42 alert historis lestari | **PASS** | digest identik awal–akhir, sesudah regresi juga |
| Containment ON / checkout OFF / min=1 / D35 alert mati | **PASS** tidak diubah | qris_match `decb05c4…`, checkout 0, min 1, enabled 0 |
| Freeze terdampak + regresi kanonis deV2 | **PASS** run segar | freeze `b25183bf…` 31/31, regresi 503/0 |
| Klik-through browser | **NOT RUN** | markup tidak diubah; HTTP stub + render live + node --check (review: browser tidak wajib dengan bukti HTTP stub) |
| Port produksi | **BLOCKED** jendela/gerbang lain | bukan RELEASE APPROVED; `REGISTRASI_PUBLIK_ROUTER` produksi + merchant BANGKA tetap gerbang Audit71/72 |

## Residual terbuka (tidak diklaim selesai)

- Penulis di luar kedua caller registrasi (`cust/add_cust.php`)
  ter-serial ID lewat `MAX…FOR UPDATE` yang sama, tetapi cek
  teleponnya di luar GET_LOCK registrasi dan add_cust sendiri
  tidak mengecek duplikat HP — race telepon registrasi-vs-add_cust
  dan duplikat historis 25 baris tetap residual; unique index
  `no_hp` menunggu keputusan pembersihan data lama owner.
- `regist/get_tagihan.php` masih mengembalikan comment baris
  pertama untuk nama ganda (hanya disclosure harga, tanpa
  INSERT; validasi POST menolak nama ambigu) — di luar kedua
  caller tugas ini.
- Katalog `pppoe` tidak punya kolom scope router/publik: paket
  jual yang sama berlaku semua tenant terotorisasi scope
  Audit72. Paket Rp0 operator bergantung scope sesi; bila owner
  ingin katalog publik lebih sempit dari paket jual >Rp0, itu
  keputusan katalog terpisah.
- `.env` staging mode 644 pre-existing tidak diubah (residual
  Audit72); backup Audit73 mode 600 di dir 700.
- Kode unik fixture alokasi semua `87` untuk tagihan sama
  (status proforma registrasi NULL) — perilaku alokasi lama,
  tidak diubah dan tidak diklaim unik di pekerjaan ini.

Status tetap **PARTIAL / RELEASE HOLD**. Butir registrasi review
Audit72 tertutup di staging deV2 dengan freeze baru `b25183bf…`
dan regresi kanonis 503/0; tersisa port dalam jendela
terotorisasi beserta gerbangnya, bukan pekerjaan staging
tambahan untuk butir ini.
