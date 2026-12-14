# Audit54 — Matcher PENDING berkode unik: perbaikan staging + deploy insiden produksi kedua billing

**Tanggal:** 14 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Insiden: payment Sutarjo 1284 Rp151.059 (tagihan 150000 + fee 1.050 +
kode unik 9) berstatus PENDING sesudah callback Midtrans, sedangkan
matcher Paylist/QRIS hanya menerima kandidat `status='UNPAID'`, sehingga
notifikasi QRIS sah tidak match. Owner 14 Des 08:00 WIB menyetujui
perbaiki + uji staging + deploy produksi. Deploy insiden minimal
dilakukan ±08:23–08:25 WIB di kedua billing. Persetujuan deploy insiden
ini **bukan** izin merge, pilot, atau capture MVP; status MVP tetap
PARTIAL/RELEASE HOLD dan tidak ada temuan dinyatakan CLOSED. Tanpa
settle manual, tanpa replay/kirim notify oleh agen; payment Sutarjo
1284 tidak diubah dan tetap PENDING menunggu pindai ulang notifikasi
aktif HP g57 oleh owner. Log 918/919/920 dilestarikan `logged`,
`applied_at` NULL, tanpa hapus/rebind/replay. Tanpa secret di bundle
ini. Rincian: `audit54-warganet.md`, `audit54-dev2.md`,
`audit54-deploy.md`; berkas final di `files/` (warganet staging, dev2
staging, prod-warganet, prod-v2new).

## Pola temuan (kedua billing)

Kandidat matcher hanya `status='UNPAID' AND kode_unik IS NOT NULL`;
gerbang yang sama di apply (cek awal, re-read bawah kunci, klaim
`UPDATE ... status='UNPAID'`), force-match, resolve-spent, dan himpunan
terpakai alokator kode unik — kode baris PENDING bisa diterbitkan ulang
menjadi kandidat ambigu. Di warganet juga ditemukan: ikatan kredit
apply dari baca pra-transaksi (EXPIRED/CANCEL bisa lunas bila match
mendahului), klaim PAID Midtrans autocommit terpisah dari transaksi
kredit, dan callback Tripay cek-lalu-bertindak tanpa transaksi/kunci
serta tanpa validasi nominal. Di deV2 tidak ada penulis status PENDING
hidup (handler callback legacy mati), jadi pola itu berisiko laten;
reproduksi fixture sebelum patch: proforma PENDING berkode →
`kandidat=0 match=logged`, sesudah patch `kandidat=1 match=matched`.

## Perbaikan + uji staging

Kandidat dan semua gerbang menerima `status IN ('UNPAID','PENDING')`
berkode unik; status lain tetap bukan kandidat. Apply membaca ulang
ikatan penuh + nominal harapan dari baris tersimpan di bawah kunci,
klaim atomik `UPDATE ... status IN ('UNPAID','PENDING')` wajib
affected_rows=1, kredit memakai nilai terkunci. Callback
Midtrans/Tripay warganet menjadi satu transaksi klaim+kredit dengan
validasi nominal callback terhadap tagihan tersimpan, duplikat
idempoten, WA/MikroTik sesudah commit. Alokator/checkout menghitung
kode+nominal pemegang PENDING sebagai terpakai. Ambigu tetap karantina
operator (force-match berbukti), tidak auto-settle.

- Staging warganet (laptopgrt2 :3110): harness fixture sintetis
  **24 PASS / 0 FAIL** — insiden persis PENDING Rp151.059 lunas sekali
  (PAID, pemasukan 1, masa 30, poin 10, apply ulang noop), UNPAID
  normal, QRIS↔callback Midtrans/Tripay dua arah tepat satu kredit,
  konkuren QRIS vs Midtrans 5 putaran + vs Tripay 3 putaran tepat
  satu, ambigu PENDING+UNPAID tidak auto-settle lalu force-match ke
  PENDING tepat satu, nominal callback kurang ditolak, ikatan berubah
  / EXPIRED sesudah match ditolak, rematch log lama ke PENDING lunas.
  Midtrans diuji menjalankan `status-handler.php` asli dengan stub
  Notification (signature sha512 rumus Midtrans diverifikasi stub);
  Tripay HTTP asli ke `payment/callback.php` staging. Antrean lama
  tidak di-flush, fixture bersih 0 sisa, 918/919/920 utuh.
  Alokator end-to-end **BLOCKED**: deny-list snapshot staging basi
  (fail-closed pra-ada, bukan akibat patch) — kode baru NULL.
- Staging deV2 (stbjkt :4600): harness **39 PASS / 0 FAIL** + lomba
  dua kanal 8/0 per putaran (4 putaran, kedua kanal pernah menang,
  tepat 1 pemasukan, masa +30 sekali), ambigu, resolve-spent ke
  PENDING, alokator pemegang PENDING. Skenario callback deV2 adalah
  simulasi klaim atomik predikat sama persis, bukan handler asli
  (handler hidup tidak ada di deV2) — dinyatakan apa adanya.
  Alokasi kode baru **NOT RUN** (deny-list basi `synced_at`
  2026-12-11). Regresi kanonis deV2 **503 PASS / 0 FAIL**
  (170+108+100+70+11+44), per-row nonfixture identik awal-akhir,
  outbox+alert tetap 42, 918/919/920 utuh. Tanpa kirim WA/email live.

Hash staging sesudah (SHA-256; sebelum di berkas rincian):
warganet notify `d1cc12df…`, paylist_match `3a8733d4…`,
paylist_apply `d82fb7d6…`, status-handler `ddaa6917…`, Tripay
`2a91c0c6…`, kode_unik_alloc `109abac5…`, checkout `b02599f7…`;
deV2 qris_match `3f0eb6dc…`, qris_apply `55a341ab…`. `php -l` bersih,
mode 644, backup `.bak` di luar webroot kedua staging.

Catatan insiden harness: satu run awal staging warganet mencetak stack
trace yang memuat kunci Tripay staging ke output alat; nilai tidak
dicatat di bukti. Rotasi kunci Tripay staging menunggu keputusan
owner/koordinator, terutama bila sama dengan produksi.

## Deploy produksi ±08:23–08:25 WIB (port minimal, bukan salin staging)

Produksi kedua billing berbeda dari staging (warganet matcher inline
lama tanpa berkas MVP; hash v2New ≠ hash-sebelum deV2), jadi dilakukan
port minimal ke berkas produksi aktual. Backup di luar webroot +
`rollback.sh` siap jalan di kedua host; tanpa migrasi DB.

Warganet produksi (laptopgrt, container `warganet` :3100, PHP 7.4.33),
6 berkas mode 644 `warganet:warganet`, hash sesudah: notify
`e2e0f4ee…`, paylist_apply `045ede4a…`, status-handler `bce5d809…`,
Tripay `09898a55…`, checkout `b02599f7…` (identik final staging),
kode_unik_alloc `f3549712…`. Backup
`laptopgrt:/usr/local/app/app-warganet-backups/audit54-20261214/`.
Harness fixture berkas port apply di staging: **13 PASS / 0 FAIL**
(PENDING Rp151.059 lunas sekali, apply ulang noop, EXPIRED/nominal
salah/ikatan berubah ditolak, fixture bersih, 918/919/920 utuh).
Callback Midtrans/Tripay berkas port **tidak** diuji end-to-end live
(pola staging 24/0 + lint + diff review). Smoke 08:24 WIB sama dengan
baseline: root 302, login 200, member 302, notify GET 405, notify POST
tanpa secret 401, checkout cek_status fiktif 200, callback GET 200;
log container tanpa error/fatal/warning baru. Sutarjo read-only 08:25:
payment 1284 tetap **PENDING**, pemasukan idtrx-nya 0.

v2New produksi (stbjkt, container `v2New` :4660, PHP 8.4.27), 2 berkas
mode 644 `www-data:www-data`, hash sesudah: qris_match `fa6db979…`,
qris_apply `1398e54c…`. Backup
`stbjkt:/usr/local/app/v2New-backups/audit54-20261214/`. Handler
callback produksi diperiksa: tidak ada status-handler Midtrans;
Tripay legacy mati (DB `bs`, tabel `trx`, tanpa kredit proforma) dan
tidak diubah. Smoke sama dengan baseline: root 302, login 200, member
302, notify GET 405, notify POST tanpa secret 401, bayar.php 200;
hitungan read-only tidak berubah (proforma berkode PAID 29 / UNPAID 4,
tanpa PENDING berkode; qris_notif_log logged 5786 / matched 20); log
tanpa fatal/parse/warning baru.

## Residual / NOT RUN / BLOCKED

- Pindai ulang notifikasi Sutarjo oleh owner HP g57: **NOT RUN**
  (menunggu owner). Sesudahnya verifikasi payment 1284 PAID,
  pemasukan tepat 1, callback VA susulan tidak menambah
  pemasukan/masa/poin. Tanpa settle manual/replay oleh agen.
- Settlement callback Midtrans/Tripay produksi pertama sesudah deploy:
  **NOT RUN**, pantau log + tepat-satu kredit.
- Salinan garut app-warganet di stbjkt tidak disinkronkan (bukan host
  produksi; hash Tripay/checkout-nya berbeda dari laptopgrt) — perlu
  keputusan sinkronisasi terpisah bila salinan itu dipakai.
- Rotasi kunci Tripay staging (stack trace harness): keputusan owner.
- Deny-list staging basi kedua billing: alokasi kode baru staging
  BLOCKED/NOT RUN sampai sinkronisasi terpisah; produksi tidak
  terdampak temuan ini.
- Urutan kunci apply QRIS (pelanggan→payment) vs callback
  (payment→pelanggan) bisa deadlock pada lomba persis; yang kalah
  rollback, tepat satu kredit tetap terjaga — perbaikan lanjutan,
  bukan syarat kebenaran settlement.
- `finance/in.php` manual deV2 tetap klaim UNPAID saja (fail-closed
  terhadap PENDING, di luar cakupan keputusan ini).
- Merge/pilot/capture MVP: tidak diotorisasi, tidak dilakukan.

## Permintaan

Mohon re-audit independen terarah atas Audit54: pola PENDING berkode
unik kedua billing, tepat-satu kredit lintas kanal (QRIS vs callback
Midtrans/Tripay), port minimal produksi vs berkas staging, dan
residual di atas. Status tetap **PARTIAL / RELEASE HOLD** sampai
re-audit + keputusan GO/NO-GO owner.
