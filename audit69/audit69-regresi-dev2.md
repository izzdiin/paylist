# Audit69 Pekerja D — Regresi kanonis final: deV2 **503 PASS / 0 FAIL**, warganet **638 PASS / 1 FAIL** (deterministik, reproduksi 2×); fixture notify deV2 positif + duplikat + delayed first delivery **PASS** PAID tepat sekali; produksi tidak dimutasi

**Tanggal:** 16 Desember 2026, 02:27–02:38 WIB. **Status: PARTIAL —
regresi final kedua billing TIDAK hijau penuh.** Dasar: keputusan
owner `review-7747066385.txt` butir penutup (regresi kanonis final
atas artefak integrasi persis + fixture notify deV2 positif
terautentikasi; fixture negatif manual tidak setara) dan re-audit
`review-7747022662.txt` (P1 final release). Cakupan staging saja:
warganet laptopgrt2 `warganet-staging` :3110, deV2 stbjkt `deV2`
:4600, SSH cloudflared kunci `muse_bridge`,
`UserKnownHostsFile` eksplisit, skrip berkas di host. **Produksi
tidak disentuh**; containment B produksi audit62 tetap berlaku,
checkout Midtrans tetap **OFF** (`PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0`
kedua staging awal–akhir), B14/CAPTURE_TO_ROOM_READY tetap false,
Tripay DEFERRED, D19 owner. Tanpa merge/pilot/capture/replay
antrean lama/kirim live/charge. Log **918/919/920 lestari**
kedua billing awal–akhir (`logged`, `amount=NULL`,
`applied_at=NULL`, hash agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`).
Alat + raw log lokal: `audit69-d-work/` (tidak diterbitkan);
tidak ada secret diterbitkan.

## 1) Freeze artefak integrasi persis — terverifikasi awal dan akhir

Metode audit68 §5 (SHA256 atas daftar `sha256sum` terurut),
dibaca dari staging live sebelum regresi dan sesudah fixture:

| Billing | Manifest | Hash awal 02:27 WIB | Hash akhir 02:38 WIB |
|---|---|---|---|
| Warganet | 25 berkas | `8e9e0b7d28fb287466096ff59d6432a08958a5949d4b034695e36f4da281cba4` | sama persis |
| deV2 | 29 berkas | `991f732421cf9d22c5ec2e1edf2a7890db7549ef0e62f2e0895c9c9e47181268` | sama persis |

Matcher hardcode audit68 persis di dalam manifest: warganet
`paylist/paylist_match.php`
`f3fad6404ac39b41ce48fadae7b8096ea9f3f6c53effb7b19a3a18e2af604c38`,
deV2 `bayarQR/qris_match.php`
`60e246d23aebcfc02751addf5e4da74d08f400a348ebd6d3fed5d2142778e38e`.
Skrip host staging saat run (dependency manifest): kedua host
`paylist-run-lib.sh`
`0978dc2a0e7e3f07afbc7a64d20bec68171f11f74eaba94d7e93ed90e9a7cacd`,
`paylist-staging-fence.sh`
`6532918561f88e38105d6c284e91734afbfe4712513802d3d73841422c898bdc`;
cron wrapper warganet `ab175055…`, deV2 `406c2f4d…`. Smoke kedua
staging awal–akhir root **302**, notify GET **405**.

## 2) Regresi kanonis final — angka persis, FAIL jujur

Suite kanonis audit62/67 (`regresi-a67.tgz` sha256
`c5f1a07f…`), assertion **tidak diubah**. Satu-satunya penyesuaian
salinan audit69 (`regresi-a69.tgz` sha256
`9e296b664686eac56840166fe4a569c2d33ca8ad05ef9827eda79b96fd7681dc`):
pin hash matcher di 5 drive script diganti ke hash hardcode
freeze audit68 di atas (pola audit67 "hanya pin hash parser"),
path run `/root/a69-regresi`, label intent `audit69-regresi`.
Cron staging ditahan intent selama suite; fence/intent absen dan
tidak ada sisa job container di akhir kedua billing;
`PER-ROW-IDENTIK` nonfixture kedua billing; flush langsung
ditolak `FENCE-REFUSED` kedua billing; `wg-ddl-migv3` dan
purge-orphan NOT RUN (di luar daftar kanonis, sama seperti
audit62/67).

### Warganet 02:28:37–02:34:20 WIB — **638 PASS / 1 FAIL** (bukan 639/0)

| Suite | Hasil |
|---|---|
| d20 | **178/1** |
| cross | 97/0 |
| x4c | 132/0 |
| mt | 82/0 |
| manual-a41 | 62/0 |
| manual-a42 | 43/0 |
| containment (fence a44) | 44/0 |
| **Total** | **638 PASS / 1 FAIL** |

Satu-satunya FAIL: `d20-release baris tetap menunjukkan
identitas pemenang (bukan silent)`. **Deterministik, bukan
flake:** rerun terarah d20 warganet 02:34:40 WIB menghasilkan
angka dan FAIL yang sama persis (**178/1**). Mekanisme terbaca
di log: baris D20 awal ber-catatan benar ("diduga pembayaran
ganda (D20): sidik sama dengan pembayaran log #… yang sudah
diterapkan di luar jendela 72 jam…"), lalu rematch di bawah
containment hardcode ON audit68 mengarantina baris itu dan
**menimpa `apply_note`** menjadi "containment B: rematch
otomatis dikarantina (pemicu kode-birth) — pelepasan manual
berbukti independen saja", sehingga identitas log pemenang
hilang dari catatan baris. Seluruh assertion uang tetap PASS:
baris tetap `logged` belum diterapkan, force-match berbukti
ditolak, invoice baru tetap UNPAID sampai pelunasan manual
finance, pemasukan tepat 2 (pemenang + manual). Jadi ini
regresi **keterlihatan operator** akibat hardcode containment,
bukan kredit ganda/salah — tetapi tetap FAIL terhadap assertion
kanonis dan **tidak ditutup diam-diam**: klaim "regresi final
warganet 639/0" tidak boleh dibuat atas freeze ini. Perbaikan
(mis. containment mempertahankan/menambah catatan pemenang,
bukan menimpa) mengubah freeze dan butuh keputusan + harness
ulang; tidak dikerjakan sepihak di pekerjaan ini.

### deV2 02:28:34–02:35:59 WIB — **503 PASS / 0 FAIL**

| Suite | Hasil |
|---|---|
| d20 | 170/0 |
| x4c | 108/0 |
| mt | 100/0 |
| manual-a41 | 70/0 |
| manual-a42 | 11/0 |
| containment (fence a44) | 44/0 |
| **Total** | **503 PASS / 0 FAIL** |

FAIL fence `nested deadline rc124` audit67 hijau di run penuh
ini (containment 44/0), konsisten rerun terarah audit68.
Catatan state apa adanya: probe deV2 menunjukkan
`alert_enabled=1` awal dan akhir run (warganet `alert_enabled=0`);
tidak diubah pekerjaan ini, dicatat untuk dinilai terhadap D35
oleh pemilik keputusan — alert outbox deV2 tetap 42, effect
outbox 0, tidak ada kirim dari run ini.

## 3) Fixture notify deV2 positif terautentikasi terisolasi — PASS

Pola route-uji audit62/67, identitas baru A69, staging deV2 saja,
cron ditahan intent selama fixture agar tidak ada flush efek:
notify basis freeze `447d681a…` dibackup `.bak` 600 di luar
webroot (`/usr/local/app/deV2/backup-audit69-20261216/`, hash
backup = basis), notify route-uji `43478f8a…` (patch audit62
persis di atas basis freeze; scope device/dedupe
prefix/nominal/target/pelanggan, kedaluwarsa +2 jam) dipasang
atomik mode 644 sesudah `php -l`, lalu **dipulihkan persis ke
hash freeze** sesudah uji (freeze akhir §1 membuktikannya).
Secret acak 64 hex hanya hash SHA-256 di DB
`paylist_a62_test_route`, berkas secret 600 di host dihapus
terverifikasi, salinan container dihapus. Fixture: pelanggan
999969101/102 kontak kosong, router `A69-NONE`, proforma
8631/8632 UNPAID kemarin + payment + ledger generasi alokasi
kemarin, expected 89.045 / 87.927, cek tabrakan nominal dengan
kandidat UNPAID nonfixture **0/0** sebelum setup. Log total
1.781 → 1.783 selama fixture → 1.781 sesudah clean;
918/919/920 `log918ok=3` di semua probe; effect outbox tetap
**0** dan alert outbox tetap **42** awal–akhir (tidak ada efek
terantre/terkirim dari fixture; mode respons `observasi`).

| Kasus | Hasil HTTP | Bukti DB |
|---|---|---|
| Tanpa secret / secret salah | **401** / **401** | nol baris log fixture |
| Scope nominal/device/dedupe lain | **403** `test_route_scope` ×3 | nol baris log fixture |
| **Positif fixture1** (notif_time sekarang) | **200** `duplicate:false`, matched proforma 8631, `apply:"ok"` | log 6025 `matched`, applied terisi; proforma **PAID**, pemasukan **tepat 1** (Rp87.654), masa 30, poin 10 |
| **Duplikat fixture1 ×2** | **200** `duplicate:true` ×2 | log fixture tetap 1 baris, pemasukan tetap 1, tanpa kredit kedua |
| **Delayed first delivery fixture2** (event 6 jam lalu, `notif_time` 13:36:44Z, terkirim pertama 19:36:44Z) | **200** `duplicate:false`, matched proforma 8632, `apply:"ok"` | log 6028 `matched`, applied terisi; proforma **PAID**, pemasukan **tepat 1** (Rp86.543), masa 30, poin 10 |
| Duplikat delayed fixture2 | **200** `duplicate:true` | pemasukan tetap 1 |
| Sesudah revoke kredensial | **401** ×2 (payment + delayed) | route_active 0 |

Kredensial dicabut (`revoked_at` terisi, terbukti 401), lalu
hash diskrub + baris route dihapus (`route_device=0`), fixture
dibersihkan penuh: pemasukan/payment/proforma/log/pelanggan
A69 terhapus 2/2/2/2/2, klaim spent/event fixture terhapus
2/2, effect/alert fixture 0. Residu jujur: **2 baris
`qris_allocation_generations` append-only** fixture tidak dapat
dan tidak dihapus; direktori backup notify di luar webroot di
atas; berkas kerja host `/root/a69-regresi`, `/tmp/a69-*`.
Kejadian operasional jujur: probe fixture pertama fatal karena
kolom `jumlah` tidak ada di `pemasukan` (seharusnya `tagihan`)
sehingga clean pertama tidak jalan; state diverifikasi (notify
sudah pulih freeze, secret terhapus, route sudah revoked,
fixture PAID utuh terbaca), probe diperbaiki, clean dijalankan
terpisah dan terbukti bersih di atas. Angka positif/duplikat/
delayed tidak bergantung pada probe yang fatal itu (respons
HTTP + probe perbaikan sebelum clean membuktikannya).

Batas jujur fixture: ini bukti HTTP terautentikasi
notify→matcher→ledger deV2 pada artefak freeze (dengan notify
route-uji sementara yang dipulihkan persis), bukan rerun
emulator/APK dan bukan bukti jalur secret produksi; delayed
yang diuji 6 jam, bukan seluruh rentang keterlambatan.

## 4) Matriks PASS/FAIL/NOT RUN

| Butir | Status |
|---|---|
| Freeze 25/29 persis awal–akhir | **PASS** |
| Regresi kanonis deV2 503 | **PASS 503/0** |
| Regresi kanonis warganet 639 | **FAIL 638/1** — d20-release catatan pemenang tertimpa containment hardcode, reproduksi 2× |
| Fixture notify deV2 positif PAID tepat sekali | **PASS** |
| Duplikat tanpa kredit kedua | **PASS** |
| Delayed first delivery (6 jam) PAID tepat sekali | **PASS** |
| Auth negatif + scope + revoke 401 | **PASS** |
| 918/919/920 lestari, checkout OFF, tanpa kirim live/replay | **PASS** |
| Perbaikan FAIL d20-release / freeze baru | **NOT RUN** — butuh keputusan, mengubah freeze |
| Port/migrasi produksi, merge, pilot, capture | **NOT RUN** — di luar cakupan pekerjaan ini |

Kesimpulan pekerja D: gate regresi final **belum hijau penuh**
karena satu FAIL warganet yang deterministik di atas; deV2
503/0 dan fixture positif deV2 menutup butir fixture review
7747022662. Mohon re-audit independen menilai apakah FAIL
catatan-pemenang itu menahan port warganet sampai diperbaiki
(freeze baru + regresi ulang) atau diterima tertulis sebagai
residual keterlihatan operator — tanpa menandai assertion itu
PASS.
