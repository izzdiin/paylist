# Audit61 Worker D — B2 + B3 staging kedua billing

**Status: PASS staging untuk acceptance B2/B3 di bawah; proyek tetap
PARTIAL / RELEASE HOLD** (B1/B4/B5/B6 di luar cakupan worker ini).
Tanpa produksi, tanpa merge/pilot/capture/replay, tanpa kirim live,
tanpa checkout/token nyata. Mock Status API loopback mode uji
eksplisit + fixture sintetis saja. Log 918/919/920 lestari
(`logged`, `amount=NULL`, `applied_at=NULL`) awal dan akhir kedua
billing. Artefak: `audit61-d-work/` (patch, harness, deploy, log).

## B2 — timestamp lintas kanal + state otoritatif monoton

Perubahan minimum di `callback_alloc.php` + `status-handler.php`
kedua billing, berkas baru `cb_release.php` (CLI saja, web 403):

1. **Pengecualian `settlement_time` dihapus.** Tabrakan klaim spent
   lintas kanal mengkarantina berapa pun umur klaim dan berapa pun
   lambatnya `settlement_time` otoritatif. Satu-satunya jalan
   settle: **keduanya** terbukti — (a) linkage transaksi
   independen: `transaction_id` otoritatif hadir, terikat immutable
   ke binding checkout invoice ini (origin=checkout, target
   persis), dan belum terikat order lain; **dan** (b)
   `settlement_time` otoritatif sesudah klaim lama dibuat.
   Timestamp saja tidak pernah cukup; linkage saja juga tidak
   cukup bila waktu settlement mendahului klaim (dana bisa sama,
   callback tertunda). `transaction_id` hilang → karantina.
2. **`transaction_id` sama di dua order → karantina** berapa pun
   nominalnya: cek lintas order di `bind_txn` + indeks unik baru
   `uq_auth_txn (account, authoritative_txn_id)` sebagai penegak
   atomik lomba (migrasi staging idempoten, duplikat awal 0).
3. **State otoritatif monoton.** Handler/worker bercabang memakai
   status **efektif otoritatif**, bukan klaim callback basi:
   PAID otoritatif atas callback pending/expire/cancel/deny/
   capture basi → settle tepat sekali jalur biasa; expire/cancel/
   deny otoritatif atas pending basi → transisi non-lunas; status
   otoritatif belum semaju callback (pending vs klaim settlement/
   expire) → retry durable, bukan settle dan bukan karantina
   permanen; konflik terminal lain (expire otoritatif vs klaim
   settlement) → karantina manual terlihat. PAID tercatat tidak
   diturunkan expire basi (duplikat terminal = done). Validasi
   tetap ketat: order/gross desimal persis/merchant/currency/
   payment_type/transaction_id/signature respons; `status_code`
   otoritatif wajib cocok kelas status otoritatif, dan sama persis
   callback bila status sama. Fraud callback absen bukan klaim
   (fraud otoritatif diterima); klaim fraud callback yang hadir
   wajib sama persis.
4. **Dana EXPIRED sesudah deadline terlihat + pelepasan manual.**
   Settlement atas EXPIRED di luar retensi D36 masuk baris alokasi
   `quarantined` dengan alasan deadline terbaca operator, nol
   kredit, tidak ditolak diam-diam. Pelepasan hanya
   `cb_release.php <ref> <aktor> <bukti...>` CLI: alokasi wajib
   quarantined origin=checkout, bukti operator wajib, status
   otoritatif PAID diverifikasi ulang (fetch tanpa lock DB),
   binding immutable + nominal persis + klaim spent/linkage +
   tepat-sekali PAID/ledger tetap ditegakkan; hanya eligibilitas
   deadline yang dilewati. Pelepasan kedua ditolak, nol kredit
   kedua. Di warganet env pelepasan terikat ref persis dan hanya
   hidup di proses anak handler replay.

## B3 — retry worker terjadwal, lease atomik, env kanonis

1. **Terjadwal bounded via supervisor/fence existing.** Role baru
   `cb-retry` di wrapper host `paylist-dev2-cron.sh` /
   `paylist-wg-cron.sh` (lock tunggal, intent deploy, fence
   host+container, egress verify deV2, job container efemeral,
   ack), supervisor allowlist ditambah `cb_retry_worker.php`,
   `--limit=5`, deadline supervisor 50 dtk. Cron baru
   `/etc/cron.d/dev2-cb-retry-worker` dan
   `/etc/cron.d/wg-staging-cb-retry-worker` tiap menit `sleep 20`.
   Terbukti runtime: log cron kedua billing `RUN label=cb-retry …
   worker due=0 … ACK-OK … fence dibersihkan` berulang
   (deV2 gen 9097/9120, warganet gen 8082/8106).
2. **Env job diteruskan allowlist.** Job efemeral sebelumnya tidak
   mewarisi env container, sehingga worker terjadwal akan selalu
   unconfigured. `paylist-run-lib.sh` kini meneruskan hanya
   `PAYLIST_MIDTRANS_ENV/SERVER_KEY/STATUS_API_KEY/
   STATUS_API_BASE/TEST_MODE` + `PAYLIST_CB_RETRY_BACKOFF_BASE_SEC`
   dari definisi container target (ID immutable), nilai tidak
   dicetak. Nama lama ikut diteruskan agar ditolak eksplisit.
3. **Klaim/lease atomik.** Kolom baru `lease_owner`/`lease_until`
   (migrasi idempoten). Klaim satu UPDATE bersyarat
   (pending + jatuh tempo + lease kosong/kedaluwarsa, attempts+1,
   lease 180 dtk): dua worker konkuren baris sama tepat satu
   menang, yang lain skip terlihat. Worker mati di tengah lease →
   lease kedaluwarsa → baris diklaim ulang dan selesai tepat
   sekali. Finish ber-token tidak menimpa finalisasi
   handler/redelivery; enqueue backoff melepas lease sendiri
   sehingga `next_attempt_at` yang mengatur. Fetch otoritatif
   tetap tanpa lock DB (terbukti NOWAIT lolos saat fetch mock
   3 detik). Backoff eksponensial existing dipertahankan
   (basis env, maks 3600, maks 12 percobaan).
4. **Visibilitas terminal.** Worker mencetak ringkasan antrean
   tiap run (`pending/quarantined/done/leased/
   quarantined_oldest_age_sec`, tanpa data pelanggan) di log
   cron; `--probe` mencetak konfigurasi kanonis + ringkasan
   tanpa secret dan tanpa memproses baris. Sesudah maks percobaan
   baris `quarantined` terlihat di ringkasan.
5. **Satu nama env kanonis:** `PAYLIST_MIDTRANS_SERVER_KEY`
   (kosong = serverKey DB merchant yang sama). Nama lama
   `PAYLIST_MIDTRANS_STATUS_API_KEY` **ditolak eksplisit** di
   verifikasi otoritatif dan probe (`ERROR … gunakan
   PAYLIST_MIDTRANS_SERVER_KEY kanonis`, probe exit 2), bukan
   diam-diam diabaikan atau dipakai.

## Bukti harness (fixture sintetis, mock loopback)

- **Harness baru A61D: deV2 24 PASS / 0 FAIL, warganet
  24 PASS / 0 FAIL** (`audit61-d-work/logs/harness-*-fin.log`).
  Mencakup tiap klaim: probe nama env lama; dana sama
  settlement_time lambat + txn hilang karantina; linkage unik
  settle sekali; txn sama dua order karantina; pending/expire
  basi vs PAID settle sekali; PAID lalu expire basi tetap PAID;
  klaim settlement vs otoritatif pending retry lalu worker
  settle; redelivery tanpa kredit kedua; pending basi vs expire
  otoritatif transisi; EXPIRED sesudah deadline karantina
  terlihat + release manual sekali + release kedua ditolak; dua
  worker konkuren satu kredit; lease aktif menahan; lease
  kedaluwarsa pulih; maks percobaan terminal quarantined
  terlihat; backoff masa depan; fetch tanpa lock DB; 918 utuh.
  Run gagal awal dicatat jujur di log R1–R8 (fixture deadline
  D36, fraud absen, payload release warganet) dan diperbaiki di
  kode/fixture, bukan assertion dilonggarkan.
- **Regresi harness audit60: deV2 36/0, warganet 34/0**
  (`logs/regress-a60-*-fin.log`), termasuk H11/H12 dengan
  semantik B2 baru (linkage + waktu sesudah klaim).
- Deploy: assert hash asal, backup `.bak-audit61d-20261215` di
  luar webroot (`/usr/local/app/deV2/backup-audit61d-20261215/`,
  `/usr/local/app/app-warganet-staging/backup-audit61d-20261215/`,
  termasuk `.bak-audit61d2` perbaikan), `php -l` container
  sebelum/sesudah, mode 644 berkas web + cron.d (wrapper host
  755 mode existing), smoke root 302 + notify GET 405 + worker/
  release web 403 + callback kosong 400 kedua staging.
- Hash akhir: deV2 `callback_alloc.php` `d5cc9b64…`,
  `cb_retry_worker.php` `5552d8b1…`, `cb_release.php`
  `f5c6d4c2…`, `status-handler.php` `492b63d4…`,
  `run_bounded.php` `d2d49cbe…`; warganet `callback_alloc.php`
  `aaf98a90…`, `cb_retry_worker.php` `f11fbe02…`,
  `cb_release.php` `fe6cfe5d…`, `status-handler.php`
  `5d5927b5…`, `worker_supervisor.php` `4fba8b56…`.

## PASS / FAIL / NOT RUN jujur

| Klaim | Status |
|---|---|
| B2 timestamp bukan bukti beda; linkage+waktu; txn hilang/sama karantina | PASS harness kedua billing |
| B2 monoton PAID merekonsiliasi pending/expire basi; PAID tidak turun | PASS harness kedua billing |
| B2 EXPIRED sesudah deadline karantina terlihat + release manual sekali | PASS harness kedua billing |
| B3 worker terjadwal supervisor/fence bounded | PASS runtime cron ACK-OK kedua billing (due=0) |
| B3 lease atomik, pemulihan lease kedaluwarsa, backoff, terminal terlihat | PASS harness kedua billing |
| B3 tanpa network di bawah lock DB | PASS harness (NOWAIT saat fetch) |
| B3 satu nama env kanonis, nama lama ditolak eksplisit | PASS harness + probe |
| Regresi harness audit60 | PASS 36/0 + 34/0 |
| Worker terjadwal dengan env Midtrans nyata terkonfigurasi | NOT RUN — env staging masih UNSET (fail-closed); baris retry yang muncul sebelum konfigurasi owner akan retry backoff lalu quarantined terlihat sesudah 12 percobaan |
| E2E production terkendali, token Snap nyata, browser UI | NOT RUN — di luar cakupan, tanpa token/kirim live; tidak ada perubahan UI |
| Regresi kanonis 639/503 kandidat beku | NOT RUN — milik B4 sesudah B1–B5 |
| Produksi / merge / pilot | NOT RUN — tidak diotorisasi di sini |

Residu fixture append-only staging (alokasi/generasi/klaim/
merchant+config history fixture A61D) tertinggal seperti pola
audit sebelumnya; fixture non-append-only dibersihkan harness.
Antrean retry akhir kosong kedua billing, 918/919/920 utuh.
