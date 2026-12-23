# Audit56 (Pekerja C) — P1 callback deadlock/EXPIRED + freeze regresi + penilaian kunci Tripay staging

**Tanggal:** 14 Desember 2026, ±17:01–17:54 WIB. **Status: PARTIAL /
RELEASE HOLD.** Staging saja (warganet laptopgrt2 :3110, deV2 stbjkt
:4600). Tanpa produksi, merge, pilot, capture, replay, kirim live.
Log 918/919/920 dilestarikan `logged`, `applied_at` NULL, hash
agregat `c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
kedua billing awal dan akhir. Tanpa secret di bukti ini (nilai kunci
Tripay/Midtrans tidak dicetak/dicatat). Acuan: audit ChatGPT PR #8
`7691637714`.

**Catatan perubahan bersamaan (penting):** pekerja lain mengubah
staging selama jendela tugas ini. Hash awal 17:02 WIB = final
audit55 kedua billing. Sesudah itu: `payment/status-handler.php`
warganet berubah 17:04:50 (`ddaa6917…` → `98a2ed67…`),
`bayarQR/qris_match.php`+`qris_apply.php` deV2 berubah 17:12:45,
`paylist/paylist_match.php`+`paylist_apply.php` warganet berubah
17:13:18 (juga checkout/kode_unik_alloc/rematch). Berkas pekerja
lain tidak ditimpa. Harness utama dijalankan pada kandidat audit55
(17:10–17:13, nominal lomba terkoreksi) dan T1 diulang pada
kandidat terkini 17:18 (hasil sama, di bawah; sisa run itu
terputus broken-pipe SSH, fixture terverifikasi bersih 0 sisa,
effect 0, alert 38, 918/919/920 utuh). Regresi freeze dijalankan
pada kandidat persis sesudah perubahan 17:12–17:13; manifest berkas
identik awal–akhir regresi selain baris waktu (lock deploy-intent
warganet sempat muncul di tengah lalu hilang; sisa job container
`paylist-job-5813-7e88a8` milik run lain terlihat di akhir).

## 1) Callback handler nyata: urutan kunci, deadlock 1213, EXPIRED

Handler yang diuji adalah berkas staging asli, bukan predikat
simulasi: Midtrans `payment/status-handler.php` dijalankan utuh
(hanya kelas `Midtrans\Notification`/`Config` di-stub karena
Notification asli memanggil API Midtrans; stub memverifikasi
`signature_key` sha512 rumus Midtrans terhadap serverKey DB
staging), Tripay HTTP asli ke `payment/callback.php` lewat server
php lokal container dengan signature HMAC-SHA256 privateKey DB
staging. WA stub 127.0.0.1:9, router staging 127.0.0.1:9. Fixture
sintetis prefix A56 dibersihkan (0 sisa), antrean lama tidak
di-flush (effect 0→0, alert 38→38).

Urutan kunci terkonfirmasi dari kode + perilaku: apply QRIS
nominal→pelanggan→payment; callback Midtrans/Tripay
payment→pelanggan/mitra. Apply punya retry transaksi utuh maks 3
percobaan untuk 1213/1205/1020 lalu tahan durable
(`logged`+`apply_note` tertahan); callback tidak punya retry
internal (rollback + HTTP 500 / `success:false`), pemulihannya
retry provider.

Hasil harness utama (RUN A56171000855, 17:10–17:13 WIB):
**8 PASS / 2 FAIL**.

- **FAIL T1/T2 — callback EXPIRED TIDAK ditolak fail-closed.**
  Settlement Midtrans atas payment EXPIRED berkode: **PAID,
  pemasukan 1, masa 30, poin 10**. PAID Tripay atas EXPIRED:
  HTTP 200 `success:true`, **PAID, pemasukan 1, masa 30, poin
  10**. Penyebab: klaim callback kedua handler
  `UPDATE payment SET status='PAID' WHERE id=? AND status<>'PAID'`
  (status-handler.php:130, Tripay.php:170 pada kandidat audit54;
  perilaku sama terverifikasi ulang T1 pada status-handler
  terkini `98a2ed67…` 17:18 WIB). Jadi temuan P1 auditor
  terkonfirmasi di staging: tidak ada penolakan EXPIRED; yang ada
  tepat-satu kredit (ulangan callback T1b/T2b idempoten,
  pemasukan tetap 1). Apakah settlement callback atas EXPIRED
  dikehendaki (uang VA benar-benar masuk) atau harus ditolak
  adalah keputusan owner yang belum ada; audit55 mencatat
  produksi warganet hanya UNPAID/PENDING — produksi tidak
  diperiksa di tugas ini. Tidak ada patch dibuat di tugas ini.
- PASS T3/T3b: callback non-lunas terlambat tidak menurunkan
  status final (Midtrans `pending` atas EXPIRED tetap EXPIRED;
  Tripay `EXPIRED` atas PAID tetap PAID), pemasukan 0.
- PASS T4 lomba Midtrans settlement vs QRIS apply **20/20**
  putaran tepat satu kredit (PAID, pemasukan 1, masa 30, poin
  10); T5 Tripay PAID vs QRIS apply **6/6**; T6 Midtrans vs
  duplikat-rematch **10/10**. Deadlock teramati pada run ini: 0.
  (Run pertama dengan nominal lomba salah rumus fee dibuang dan
  diulang; angka di atas dari run nominal benar
  tagihan+ceil(0,7%·tagihan)+kode.)

Hasil sapuan + injeksi deadlock (RUN A56171329200 17:13 dan
A56171412880 17:14 WIB): **8 PASS / 0 FAIL** dan **12 PASS / 0
FAIL**.

- Sapuan jeda sistematis apply-vs-callback 36 putaran:
  **36/36 tepat satu kredit**, deadlock 1213 alami teramati pada
  **3 putaran** (jeda callback 4/6/20 ms), semuanya pulih
  sendiri tanpa intervensi manual (retry internal apply atau
  pihak lain menang), tidak ada putaran berakhir belum PAID.
  Sapuan ulang berikutnya 36/36 dengan deadlock 0 — deadlock
  bersifat probabilistik, bukan deterministik.
- Injeksi pesaing penahan kunci urutan berlawanan: 6/6
  deadlock 1213 nyata, pesaing jadi korban, sisi nyata
  (apply 3×, handler Midtrans 3×) settle tepat satu kredit;
  retry provider sesudahnya idempoten. Percobaan pesaing berat
  (40 kunci dummy) 4 putaran: deadlock 2×, tetap tepat satu.
- **NOT RUN / tidak teramati:** handler callback sebagai korban
  deadlock 1213 (InnoDB selalu memilih pesaing/pihak lain pada
  injeksi ini). Jalur kode korban callback = rollback penuh +
  500/`success:false`; pemulihan retry provider teruji
  idempoten (T1b/T2b), tetapi settlement sesudah callback
  benar-benar jadi korban belum terbukti runtime. Lock-wait
  1205 tidak teramati (0).

## 2) Freeze audit55: manifest + regresi kanonis kandidat persis

Manifest awal 17:16–17:17 WIB, akhir 17:51–17:53 WIB
(`audit56-work/logs/manifest-{awal,akhir}-{wg,dev2}.log`; wg 418
baris SHA256 `32cdc6b3…`→`b376aab5…`, deV2 339 baris
`7a3a9999…`→`4bc0df18…`; diff hanya baris host/waktu). Provenance
tersanitasi: hash kandidat awal tugas (17:02) cocok persis
salinan final workspace audit54/55; hash kandidat regresi
(sesudah perubahan pekerja lain) di bawah, sumbernya bukan
salinan workspace saya — provenance-nya milik pekerja lain dan
tidak saya klaim.

Hash kunci kandidat regresi (SHA-256): warganet notify
`5fa5302d685b61653308c65e8029afcd6d0423459e26e8d2be85e70e4c824dc7`,
paylist_match
`e024592acf1ecb415c6c140930eaad5887f19d5a257a79beebab121604bf7568`,
paylist_apply
`0952b67eaff1ff9bb2b2656a3d8636b15cca22d8302c86b5c7ec6522e322e272`,
status-handler
`98a2ed6796f896f210f766d5f97d1e9ba82ee4f890de0845ecc5f05ee1d4ead4`,
Tripay
`2a91c0c6632d33dcc6366739c88e31d1595967c4be9f19186510fc0440544bec`,
checkout
`6634c83bcaa2318c764176623cf15da31c654cc060ef063bcfb6e1ab6cfeae43`,
kode_unik_alloc
`bb1791ee13f80eb4548b5dc7cb2dc7c9ec952d0d1e47a418c64974257a03dd24`;
deV2 notify
`447d681a47804ce9aa8d4687c3d8bcf67c500d43d66b147d6c8ca74cab3a797a`,
qris_match
`e5594e98cd23e9992053e79558435f7198eefc1bd6b9f5b50c186207cccdde84`,
qris_apply
`8c20e597d9e8e03af0e11528fec3ad12ddbce93910f1757dc41ec0597233951a`.

Regresi kanonis (suite + assertion audit53 yang sama, pin SHA
drive diperbarui ke hash kandidat di atas, assertion tidak
dilemahkan) 17:35–17:53 WIB — **tidak mencapai 639/503**:

| Billing | Suite | Hasil persis |
|---|---|---|
| warganet | d20 / cross / x4c / mt / manual-a41 / manual-a42 / containment | 178/1, 78/26, 79/60, 44/61, 58/4, 43/0, 35/9 → **515 PASS / 161 FAIL** |
| deV2 | d20 / x4c / mt / manual-a41 / manual-a42 / containment | 163/7, 82/26, 100/0, 70/0, 11/0, 40/4 → **466 PASS / 37 FAIL** |

Pola kegagalan: assertion perilaku lama yang berubah pada
kandidat pekerja lain (mis. `d20-conc-B bayar-1 ambiguous 2
kandidat`, `x4a/x1a apply pemenang berhasil` gagal,
`matcher logged + suspected via notif-time`, topup manual-a41
warganet, stats worker mt warganet) dan containment fence
terganggu run bersamaan (`fence awal absen`, marker
supervisor-mati). State nonfixture juga sudah berubah sebelum
regresi (spent warganet 61→46 baris klaim nonfixture, deV2
73→57) — bukan akibat regresi ini: per-row nonfixture
**PER-ROW-IDENTIK** awal–akhir kedua billing, 918/919/920 utuh,
effect 0, alert warganet 38 / deV2 42 pending 0, smoke root 302 /
notify GET 405 / fence web 403, flush langsung ditolak fence.
Kesimpulan jujur: freeze 639/503 audit53/55 **tidak terverifikasi
ulang** pada kandidat persis saat ini; apakah kegagalan itu
perilaku baru yang disengaja (P0 karantina) atau regresi adalah
penilaian pekerja P0/auditor, bukan saya ubah assertion-nya.

- Alokator deny-list basi staging: **NOT RUN/BLOCKED** —
  `paylist_legacy_deny_meta` warganet synced_at
  `2026-12-12 21:13:19` (version 23), deV2 `2026-12-11 08:04:01`
  (version 31); alokasi kode baru end-to-end tidak dijalankan.
- E2E terautentikasi (HTTP notify ber-secret, login/UI):
  **NOT RUN**. DDL migv3: NOT RUN. D17 response-loss: NOT RUN.
  D19 owner. B14/CAPTURE HOLD.

## 3) Kunci Tripay staging terekspos (stack trace harness audit54)

Tidak dirotasi (belum ada otorisasi owner eksplisit), produksi
tidak diinspeksi (D30 ditolak), nilai kunci tidak dicetak/dicatat
di tugas ini.

Penilaian reuse teredaksi (staging saja, 17:06 WIB): kunci
dibaca dari tabel DB `tripay` staging (1 baris, `privateKey` dan
`apiKey` terisi), bukan hardcode. Berkas staging yang membaca
tabel/kunci itu: `payment/callback.php`, `payment/Tripay.php`,
`payment/index.php`, `payment/channel.php`, `payment/indo.php`,
`payment/qris.php`, `payment/alfa.php`, `payment/bca.php`,
`payment/bni.php`, `payment/bri.php`, `payment/dana.php`,
`payment/transaksi_dana.php`, `payment/update_tripay.php`, dan
`tripay/example/*` + `tripay/lib/Tripay.php`. Vektor bocor masih
ada: `payment/callback.php` meneruskan kedua kunci sebagai
argumen konstruktor `new Tripay($privatekey, $apikey)` (konstruktor
audit54 tidak lagi memakainya, tetapi argumen tetap muncul di
stack trace fatal), dan `display_errors=1`, `log_errors=0` di
container staging. Apakah kunci staging sama dengan produksi
**tidak dapat dinilai** tanpa membuka produksi — tidak dilakukan.
Rekomendasi menunggu owner: (1) otorisasi rotasi kunci Tripay
staging (dan produksi bila ternyata sama, dinilai owner dari
sisi provider), (2) hapus argumen kunci dari konstruktor di
callback.php, (3) `display_errors=0` di staging, (4) nilai
lama dianggap terekspos ke output alat audit54.

## Residual / permintaan

- Keputusan owner: callback settlement atas EXPIRED diterima
  (perilaku staging kini, tepat satu kredit) atau ditolak
  fail-closed (perlu patch + uji ulang kedua handler + port
  produksi terpisah). Sampai keputusan itu, P1 ini belum
  tertutup.
- Regresi kanonis perlu dijalankan ulang sesudah kandidat P0
  stabil dan assertion disesuaikan secara sadar oleh pemilik
  perubahan; angka audit56 di atas adalah keadaan apa adanya
  di tengah perubahan bersamaan.
- Rotasi kunci Tripay menunggu otorisasi owner.
- Status tetap **PARTIAL / RELEASE HOLD**; tidak ada temuan
  dinyatakan CLOSED, tidak ada publish/post GitHub oleh tugas
  ini. Log: `audit56-work/logs/` (harness2-wg, race-final-wg,
  race-heavy-wg, regresi-wg, regresi-dev2, manifest-*).
