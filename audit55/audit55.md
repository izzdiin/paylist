# Audit55 — Kandidat EXPIRED berkode unik + rematch duplikat logged: perbaikan staging + deploy insiden produksi kedua billing

**Tanggal:** 14 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Insiden lanjutan Sutarjo: payment 1284 Rp151.059 (tagihan Rp150.000 +
kode unik 9) bergerak UNPAID→PENDING→EXPIRED, paylist_log 3866
tercatat `logged`, sedangkan matcher audit54 hanya menerima kandidat
UNPAID/PENDING berkode unik dan duplikat dedupe atas baris `logged`
ditelan tanpa rematch — pindai ulang notifikasi yang sama tidak akan
memulihkan pembayaran sah itu. Owner 14 Des 08:39 WIB menyetujui
deploy insiden; deploy produksi kedua billing dilakukan ±08:58–08:59
WIB. Persetujuan deploy insiden ini **bukan** izin merge, pilot, atau
capture MVP; status MVP tetap PARTIAL/RELEASE HOLD dan tidak ada
temuan dinyatakan CLOSED. Tanpa settle manual, tanpa replay/kirim
notify oleh agen; payment 1284 tidak diubah dan sesudah deploy tetap
**EXPIRED** dengan pemasukan **0**, menunggu pindai ulang notifikasi
oleh owner di HP g57. Log 918/919/920 dilestarikan `logged`,
`applied_at` NULL, amount NULL, tanpa hapus/rebind/replay. Tanpa
secret di bundle ini. Rincian: `audit55-warganet.md`,
`audit55-dev2.md`, `audit55-deploy.md`; berkas final di `files/`
(warganet staging, bayarQR deV2 staging, prod-warganet, prod-v2new,
harness kedua staging).

## Pola temuan (kedua billing)

Dua celah berpasangan. Pertama, kandidat matcher hanya
`status IN ('UNPAID','PENDING') AND kode_unik IS NOT NULL`; gerbang
yang sama di apply (cek awal, re-read bawah kunci, klaim atomik),
force-match, resolve-spent, dan himpunan terpakai + cek duplikat
alokator kode unik — baris EXPIRED berkode tersisih dan kodenya bisa
diterbitkan ulang menjadi kandidat ambigu. Kedua, duplikat dedupe
atas baris `logged` short-circuit: `notify.php` hanya menjalankan
matcher saat insert baru, duplikat hanya mengembalikan status
tersimpan, jadi notifikasi pertama yang tiba saat kandidat belum
eligible tertahan `logged` selamanya sampai operator rematch manual,
walau pengiriman ulang tiba sesudah kandidat eligible. Di deV2/v2New
pola itu laten (tidak ada penulis PENDING/EXPIRED hidup, handler
callback legacy mati); di warganet produksi pola itu insiden berjalan
(payment 1284). Reproduksi fixture staging sebelum patch membuktikan
kedua celah: kandidat EXPIRED berkode = 0, duplikat ditelan, payment
tetap EXPIRED, pemasukan 0.

Keputusan owner yang dijalankan: kandidat
UNPAID+PENDING+EXPIRED berkode unik; duplikat `dedupe_key` atas baris
`logged` menjalankan rematch; duplikat `matched` idempoten tanpa
kredit kedua; EXPIRED tanpa kode/ambigu tidak settle; klaim atomik
lintas kanal tetap.

## Perbaikan + uji staging

Kandidat dan semua gerbang menerima
`status IN ('UNPAID','PENDING','EXPIRED')` berkode unik; EXPIRED tanpa
kode dan status lain (PAID/CANCEL/DENY/FAILED/REFUND/Unknown) tetap
bukan kandidat. Apply memvalidasi ulang ikatan penuh + nominal
harapan dari baris terkunci, klaim atomik
`UPDATE ... status IN ('UNPAID','PENDING','EXPIRED')` wajib
affected_rows=1. Helper rematch duplikat baru di kedua staging:
duplikat dedupe atas baris `logged` belum diterapkan (bukan spent,
nominal kiriman sama persis, type payment) menjalankan rematch lewat
matcher bersama yang sama (kunci baris log FOR UPDATE, stempel audit,
apply klaim atomik); duplikat `matched` belum diterapkan dicoba lunas
sekali (kalah klaim = loser, tidak pernah kredit kedua); duplikat
`matched` sudah diterapkan idempoten murni; duplikat `ambiguous`/
spent tetap keputusan operator. Alokator/checkout menghitung
kode+nominal pemegang EXPIRED berkode sebagai terpakai. Ambigu tetap
karantina operator (force-match berbukti), tidak auto-settle. Tanpa
jalur uang baru: semua penjaga matcher (repost/spent/D20/A37/ledger
manual/ambigu) tetap berlaku.

- Staging warganet (laptopgrt2, container `warganet-staging` :3110):
  harness fixture sintetis **24 PASS / 0 FAIL** — insiden persis
  UNPAID→PENDING→log `logged`→EXPIRED lalu pindai ulang duplikat
  Rp151.059 lunas sekali (PAID, pemasukan 1, masa 30, poin 10,
  stempel `dedupe-duplicate`), duplikat berikutnya idempoten,
  EXPIRED berkode jalur insert baru, EXPIRED tanpa kode tidak settle,
  ambigu EXPIRED+UNPAID tidak auto-settle lalu force-match berbukti
  ke EXPIRED tepat satu, duplikat nominal beda tidak rematch,
  duplikat matched-belum-applied settle sekali, CANCEL bukan
  kandidat, regresi UNPAID/PENDING, konkuren duplikat x2 tepat satu
  kredit, konkuren duplikat-QRIS vs klaim callback 3 putaran +
  arah sebaliknya tepat satu tiap putaran, callback susulan sesudah
  QRIS settle idempoten, top-up EXPIRED berkode via duplikat settle
  sekali. Worker callback adalah simulasi predikat klaim
  status-handler audit54 persis, bukan handler Midtrans asli —
  dinyatakan apa adanya. Antrean lama tidak di-flush (effect 0→0,
  alert 38→38), fixture bersih 0 sisa, 918/919/920 utuh. Smoke HTTP:
  root 302, notify GET 405, notify POST tanpa secret 401.
- Staging deV2 (stbjkt, container deV2 :4600, DB terisolasi `deV2`):
  harness **43 PASS / 0 FAIL** + lomba klaim atomik 8/0 per putaran
  × 4 putaran (kedua kanal pernah menang, tepat 1 pemasukan, masa
  +30 sekali) — EXPIRED berkode settle sekali, EXPIRED tanpa kode
  ditolak termasuk binding manual, ambigu EXPIRED+UNPAID karantina
  lalu force-match ke EXPIRED tepat satu, duplikat logged→rematch
  matched+applied tepat satu lalu idempoten, duplikat logged tanpa
  kandidat tercatat rematch dan berhenti sesudah spent, regresi
  UNPAID/PENDING, pemegang EXPIRED mempertahankan kode, resolve-spent
  ke EXPIRED settle sekali. Skenario kanal lain adalah simulasi
  klaim atomik predikat sama persis, bukan handler callback asli
  (handler hidup tidak ada di deV2). Regresi kanonis deV2
  **503 PASS / 0 FAIL** (170+108+100+70+11+44), per-row nonfixture
  identik awal-akhir, spent total dan karantina tidak berubah,
  outbox+alert tetap 42, 918/919/920 utuh. Tanpa kirim WA/email live.

Catatan sanitasi publish: salinan terbit `files/bayarQR/notify.php`
(deV2) dan `files/prod-v2new/bayarQR/notify.php` mengganti nilai
konstanta hash secret fallback dengan placeholder nol (scan secret
bersih), jadi hash salinan terbit kedua berkas itu berbeda dari hash
berkas terdeploy di bawah; isi selain konstanta itu identik.

Hash staging sesudah (SHA-256; sebelum di berkas rincian): warganet
notify `5fa5302d…`, paylist_match `0aa4a385…`, paylist_apply
`018435a8…`, kode_unik_alloc `00e1c93c…`, checkout `34afc320…`;
deV2 notify `447d681a…`, qris_match `fac41eb3…`, qris_apply
`c3f50f44…`. `php -l` bersih, mode 644, backup `.bak` di luar webroot
kedua staging.

## Deploy produksi ±08:58–08:59 WIB (port minimal, bukan salin staging)

Atas persetujuan eksplisit owner 14 Des 08:39 WIB. Hash produksi
kedua billing diverifikasi cocok baseline final audit54 sebelum
pasang (abort bila beda), jadi port dibuat dari berkas produksi
aktual. Backup di luar webroot + `rollback.sh` siap jalan di kedua
host; tanpa migrasi DB.

Warganet produksi (laptopgrt, container `warganet` :3100, PHP
7.4.33), 4 berkas mode 644 `warganet:warganet`, hash sesudah: notify
`16ec6a71…`, paylist_apply `708fe38e…`, checkout `ed539964…`,
kode_unik_alloc `a4a870bf…`. Matcher inline lama: kandidat insert
baru dan rematch duplikat `logged`/`matched`-belum-applied menerima
EXPIRED berkode, ambigu tetap karantina, hanya type=payment dengan
nominal kiriman sama persis yang memicu rematch, status akhir (+
`rematch:true`) dikembalikan ke pemanggil berantai. Backup
`laptopgrt:/usr/local/app/app-warganet-backups/audit55-20261214/`.
Smoke sesudah deploy sama dengan baseline: root 302, login 200,
notify GET 405, notify POST tanpa secret 401; log container 5 menit
tanpa fatal/parse/warning baru. Sutarjo read-only sesudah deploy:
payment 1284 tetap **EXPIRED**, tagihan 150000, kode_unik 9,
pemasukan idtrx-nya **0**; paylist_log 3866 tetap `logged` Rp151.059
belum diterapkan; 918/919/920 tetap `logged`.

v2New produksi (stbjkt, container `v2New` :4660, PHP 8.4.27),
3 berkas mode 644 `www-data:www-data`, hash sesudah: notify
`7569ac53…`, qris_match `552db430…`, qris_apply `d3dd6098…`.
Verifikasi read-only dulu: pola duplikat short-circuit terkonfirmasi,
matcher inline lama hanya proforma UNPAID terbaru, dan skema produksi
`qris_notif_log` tidak punya kolom spent/rematch staging — port
menambah helper `qris_duplicate_rematch` adaptasi tanpa kolom spent
dengan stempel audit toleran skema, dan insert baru notify
didelegasikan ke matcher bersama `qris_match_notification` (semua
proforma UNPAID/PENDING/EXPIRED berkode) + penanda loser C3. Backup
`stbjkt:/usr/local/app/v2New-backups/audit55-20261214/`. Smoke sama
dengan baseline: root 302, login 200, notify GET 405, notify POST
tanpa secret 401, bayar.php 200; hitungan read-only tidak berubah
(proforma PAID 262 / UNPAID 7, tidak ada PENDING/EXPIRED;
qris_notif_log logged 5790 / matched 20; 918/919/920 tetap
`logged`); log tanpa fatal/parse/warning baru.

## Residual / NOT RUN / BLOCKED

- Pindai ulang notifikasi Sutarjo oleh owner HP g57: **NOT RUN**
  (menunggu owner). Sesudahnya verifikasi payment 1284 PAID,
  pemasukan tepat 1, masa/poin sekali, log 3866 matched+applied
  sekali, duplikat berikutnya idempoten. Tanpa settle manual/replay
  oleh agen.
- EXPIRED berkode **tanpa batas umur** (keputusan owner): baris
  EXPIRED lama tetap kandidat selamanya dan kode/nominalnya terpegang
  alokator; nominal sama dengan baris EXPIRED lama menjadi ambigu
  (tidak auto-settle, operator force-match) dan pool kode unik
  menyusut seiring EXPIRED berkode menumpuk. Retensi/pensiun kode
  EXPIRED lama (mis. tombstone sesudah umur tertentu) perlu keputusan
  owner terpisah sebelum pool terasa sempit. Saat deploy: warganet
  EXPIRED berkode 1 (payment 1284), v2New 0.
- Callback Midtrans/Tripay warganet produksi tetap hanya
  UNPAID/PENDING (tidak diubah di deploy ini): tidak ada kredit ganda
  melawan klaim QRIS EXPIRED, tetapi settlement callback atas baris
  EXPIRED tetap ditolak fail-closed seperti sebelum deploy —
  residual lama, perlu keputusan terpisah bila callback EXPIRED mau
  diterima. Salinan garut app-warganet di stbjkt tidak disinkronkan.
- HTTP notify terautentikasi end-to-end kedua billing + handler
  callback asli: **NOT RUN** (secret tidak dipakai/ditampilkan;
  fungsi duplikat teruji harness staging 24/0 + 43/0, wiring produksi
  terverifikasi diff + lint + smoke 405/401).
- Alokasi kode baru end-to-end staging: **NOT RUN/BLOCKED**
  deny-list snapshot staging basi (fail-closed pra-ada sejak
  audit54, bukan akibat patch ini); himpunan terpakai EXPIRED
  terverifikasi statis.
- Urutan kunci apply QRIS (pelanggan→payment) vs callback
  (payment→pelanggan) bisa deadlock pada lomba persis (residual
  audit54): yang kalah rollback, tepat satu kredit tetap terjaga.
- `finance/in.php` manual deV2 tetap klaim UNPAID saja (fail-closed
  terhadap PENDING/EXPIRED, di luar cakupan).
- Merge/pilot/capture MVP: tidak diotorisasi, tidak dilakukan.

## Permintaan

Mohon re-audit independen terarah atas Audit55: kandidat EXPIRED
berkode unik kedua billing, rematch duplikat `logged` (termasuk
idempotensi duplikat matched dan karantina ambigu/spent), tepat-satu
kredit lintas kanal, port minimal produksi vs berkas staging
(termasuk adaptasi skema v2New tanpa kolom spent/rematch dan delegasi
matcher bersama di notify produksi), dan residual di atas. Status
tetap **PARTIAL / RELEASE HOLD** sampai re-audit + keputusan
GO/NO-GO owner.
