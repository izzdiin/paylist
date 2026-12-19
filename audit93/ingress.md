# Audit93 — ingress hold: durable pause/rollback/resume, route custody, jeda legacy eksternal (staging iso)

Tanggal: 18 Des 2026, run3 22:03–22:06 WIB laptopgrt2.
Status bagian ini: **PASS staging iso 30/0 (runner 6/0 + harness 24/0)
untuk mekanisme kandidat; FAIL/ABSENT untuk jeda legacy eksternal
produksi aktual — marker saja terbukti TIDAK menahan notify legacy.**
Keseluruhan tetap NO-GO/HOLD, RELEASE HOLD/OFF. Bukan GO, bukan izin
merge/release/deploy/pilot/membuka jendela. Produksi dan device tidak
disentuh, antrean device nyata tidak di-replay/dibersihkan, nol
dispatch/pembayaran live.

## Basis + metode

Kandidat = tree audit89 final kedua billing di laptopgrt2
`/root/audit89-work/final/{paylist,bayarQR}` (ingress tidak diubah
audit90–92; overlay audit92 hanya containment/release/apply):

- WG `paylist/notify.php` sha256
  `bf686ae9f7e848c8960da95fa2bd7fe34d9791b237efc3f46fe5282af62504e1`,
  `first_delivery_guard.php`
  `0934521c554398acc58e61eca3404a0d0015aaea0a6a4dd952af3feb241fbcb0`.
- v2New `bayarQR/notify.php` sha256
  `f70e79778871c8f17f9b1c6dba84c96312cc69c82b7d29cd3323a47c965056cd`,
  `first_delivery_guard.php`
  `fe7c5fc2f1f9afa1f769c60a84bfda8262afe068713be1d89ae6b78d750d91f1`.
- Legacy audit80 persis produksi: WG notify
  `6e4682a853098f232309e1759f2be409fbf2dd77e763d79bf9476fdfe2eacebf`,
  v2New notify
  `7569ac53d0f440e20f6711cf1dd5a2a7c07ae3c556ddda762d5873ae23b0813f`.
- `payment/kode_unik_alloc.php` (dependensi `paylist_match.php`)
  `298a2a60011ee36586e998cc32af58d62d79180fc246086fea0c1e2b00d35f63`.

Iso (`ingress-run.sh` + `ingress-harness.php`, log `ingress-run3.log`):
network sendiri `a93-net` 172.29.0.0/16, MariaDB iso .98 (skema WG
schema-only `warganet_staging` tanpa data + skema deV2 berkas audit88
`6337f236…` + DDL tuple), container web .100 dua docroot terpisah
(WG `paylist/` :18601, v2New `bayarQR/` :18602, masing-masing
`db_config` user web skema sendiri SELECT/INSERT/UPDATE) + stub hold
eksternal 503 :18603. Secret acak per run, dibuang cleanup; container/
network/berkas secret sisa 0 terverifikasi. Fixture sintetis saja,
seed 918/919/920 kedua DB iso.

Semantik antrean klien diground dari `Sender.kt` (sha256
`784ddd5a820ee16eed91df8732d54991ecf5f12404dd12a30e9e1d463c990be7`):
chain `matched`/`ambiguous` = pemilik terminal rantai berhenti,
hanya `logged` eksplisit yang maju ke rute berikutnya, gagal
jaringan/5xx parkir di rute sama untuk retry, 4xx/respons tak dikenal
parkir tidak dibuang. Simulator harness meniru semantik itu dengan
berkas antrean fsync — **bukan** device/APK nyata.

Run gagal dipertahankan apa adanya: run1 25/5 (harness iso kurang
`payment/kode_unik_alloc.php` → warning + duplikat/resume WG gagal,
bukan cacat kandidat), run2 rc=2 (DB iso tidak hidup dalam 120 dtk
di bawah beban host; wait diperpanjang 300 dtk). Run3 PASS penuh.

## Hasil per butir

### 1. Durable pause kandidat — PASS iso kedua billing

- WG marker in-tree `paylist/LEGACY_PAUSE`: event pembayaran nominal
  persis satu kandidat (Rp132.848) → HTTP 200 `ambiguous`
  `legacy_pause=true`, baris `paylist_log` durabel `ambiguous`
  **tak terikat** (matched NULL, applied NULL, catatan jeda legacy),
  kandidat tidak di-bind, nol kredit (UNPAID, pemasukan 0, poin/masa
  utuh). Duplikat persis ack `ambiguous` tepat 1 baris; duplikat
  payload beda HTTP 500 park rute sama baris utuh; heartbeat tetap
  `logged`; pencairan dana ack `ambiguous`, baris `logged`
  non-pembayaran, nol kredit (1a–1e).
- v2New marker eksternal luar webroot `PAYLIST_INGRESS_HOLD`: hasil
  sama persis di `qris_notif_log` (Rp133.856, tak terikat, nol
  kredit), duplikat 1 baris, heartbeat `logged` (2a–2c).
- `route_inventory.php` CLI kedua tree membaca marker PRESENT yang
  benar dan tetap `actual_route_proven=false` (2d) — inventaris
  server tidak membuktikan rute device.

### 2. Route custody — PASS iso

- Event pause WG tidak ada di DB v2New dan sebaliknya: ack
  `ambiguous` menghentikan rantai, nol forward ke billing berikut
  (3a). 0 kandidat WG tanpa pause juga route-hold `ambiguous` tak
  terikat, v2New nol baris (4d) — `logged` polos pembayaran tidak
  pernah di-ack kandidat.
- Antrean klien simulasi + hold eksternal stub 503 dua kali
  (restart simulasi = baca ulang berkas antrean): item lestari di
  disk `attempts=2, next=0`, tidak maju ke rute v2New, nol baris
  kedua DB, nol kredit (5a). Resume rute yang sama ke endpoint
  kandidat berjeda: `ambiguous` terminal, catatan terminal durabel
  ditulis sebelum antrean terkuras, tepat 1 baris hold WG tak
  terikat, v2New nol baris, nol kredit (5b).

### 3. Resume — PASS iso, nol auto-apply

Marker dicabut kedua billing, lalu duplikat persis event pause:
WG dinilai ulang menjadi karantina first-delivery **terikat**
kandidat (candidates=1, payment tereservasi) tetap `ambiguous`
nol auto-apply 1 baris (4a); v2New tetap `ambiguous` tak terikat
nol auto-apply 1 baris (4b) — perbedaan perilaku duplikat WG vs
v2New dicatat apa adanya, keduanya fail-closed. Event baru sesudah
resume WG karantina terikat nol auto-apply (4c). Pencabutan marker
tidak melunasi/replay apa pun; penyelesaian tetap pelepasan operator
berbukti (di luar butir ini, terbukti audit85–92).

### 4. Rollback + jeda legacy eksternal — PASS iso stub, FAIL marker-saja, ABSENT produksi

- Statis: kedua notify legacy audit80 persis hash **tidak memuat**
  `LEGACY_PAUSE` maupun `PAYLIST_INGRESS_HOLD` (6a).
- Rollback notify WG ke legacy audit80 selagi hold eksternal stub
  503 aktif (marker juga terpasang): event ditolak 503, nol baris,
  nol kredit (6b) — hold eksternal bekerja karena event tidak
  pernah sampai endpoint legacy; antrean klien lestari per 5a.
- **FAIL terbukti marker-saja:** hold eksternal dicabut, marker
  `LEGACY_PAUSE` + `PAYLIST_INGRESS_HOLD` tetap terpasang, event
  yang sama ke notify legacy → HTTP 200 `matched` (bukan hold jeda
  tak terikat): binding kandidat terjadi selama "pause". Di iso ini
  kredit tetap nol hanya karena `paylist_apply.php` **kandidat**
  di tree campuran menolak direct-apply dan mengarantina terikat
  (`apply=skip`) — tree rollback produksi penuh memakai apply
  legacy yang melunasi first-delivery, jadi hasil iso ini adalah
  batas bawah risiko, bukan bukti aman. Device juga akan mencatat
  outcome terminal `matched`, bukan `ambiguous`, sehingga custody
  rekonsiliasi berubah. Kesimpulan mengikat: **sebelum port dan
  sesudah rollback, ingress wajib ditahan di lapisan eksternal
  (route/WAF/proxy/app-route hold 503) untuk setiap jalur penerima
  kedua billing dan release dinonaktifkan; marker kandidat tidak
  pernah jadi bukti jeda legacy.**
- Kandidat notify dipulihkan hash persis, marker dicabut, baris
  rollback lestari tidak dihapus/di-replay (6d). Invarian akhir:
  918/919/920 `logged` amount/applied NULL kedua DB, nol pemasukan
  fixture (7a–7b).

## Register butir ingress

| Butir | Status |
|---|---|
| Durable pause kandidat WG `LEGACY_PAUSE` + v2New `PAYLIST_INGRESS_HOLD` | **PASS iso** 30/0 run3 |
| Duplikat persis/beda, heartbeat, pencairan selama pause | **PASS iso** |
| Route custody (ambiguous berhenti, 0-kandidat route-hold, nol forward) | **PASS iso** |
| Antrean klien durabel selama hold eksternal 503 + resume terminal | **PASS iso simulasi** semantik Sender.kt; device nyata NOT RUN |
| Resume tanpa auto-apply/replay | **PASS iso** |
| Rollback dengan hold eksternal stub 503 | **PASS iso** |
| Marker saja menahan notify legacy audit80 | **FAIL terbukti** (6c matched, binding terjadi) |
| Jeda legacy eksternal produksi aktual (semua jalur penerima) | **FAIL/ABSENT** — belum terpasang (audit88–90: marker/config ABSENT kedua billing, 3 rute g57 heartbeat segar); tidak disentuh/dipasang pada butir ini |
| Rute/APK/antrean g57 fisik, Aquos/ZTE aktual | **UNKNOWN/NOT RUN** — device tidak disentuh, antrean tidak di-replay/dibersihkan |
| Rollback penuh isi baseline audit80 kedua billing + paritas standby | **NOT RUN** di butir ini (swap notify WG saja di tree campuran iso) |

Syarat sebelum mutasi apa pun tetap: operator+backup bernama,
hold eksternal per endpoint terbukti dari luar (request uji
ditolak/ditahan 503, bukan ack sukses) sebelum menyentuh berkas/DB,
antrean/rute device tidak dihapus, release dinonaktifkan selama
transisi, pulihkan ingress hanya ke endpoint kandidat fail-closed
terverifikasi hash+smoke, backlog hold diselesaikan operator ≤24 jam
tanpa replay ke legacy. Satu FAIL gerbang wajib = jendela tidak
dibuka, tanpa reschedule otomatis.

Berkas: `ingress-harness.php`, `ingress-run.sh`,
`ingress-run1.log` (25/5, kurang dependensi iso),
`ingress-run2.log` (rc=2, DB iso lambat), `ingress-run3.log`
(PASS 30/0), `legacy-wg-notify.php`, `legacy-v2-notify.php`,
`kode_unik_alloc.php`, `manifest-ingress.txt`. Salinan runner di
laptopgrt2 `/root/audit93-ingress-work/`.
