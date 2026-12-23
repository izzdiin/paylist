# Audit42-B — jawaban audit ChatGPT PR #8 7652400232 bagian B (staging saja)

**Tanggal:** 12 Des 2026 malam WIB. **Referensi:** audit ChatGPT
PR #8 `7652400232` (Audit41, PARTIAL / RELEASE HOLD), bukti
sebelumnya `audit41.md`. **Lingkup bagian B:** migrasi outbox v2
quiescence, deny-list staging kedaluwarsa, browser warganet
staging, fallback WA legacy deV2, bukti stub D21 warganet,
controlled restart staging. Berkas `paylist_match.php` /
`manual_in.php` warganet **tidak disentuh** (jalur paralel lain).
Tanpa merge/pilot/capture/replay antrean lama, tanpa kirim
WA/email live (stub/sink sintetis saja), tanpa DDL produksi.
Log 918/919/920 tetap `logged` 3/3 di semua cek warganet.
Status keseluruhan tetap **PARTIAL / RELEASE HOLD**.

Bahan kerja: `audit42-b-work/` (skrip migrasi v3, harness, drive,
patch deV2, salinan live teredaksi). Run gagal dipertahankan di
bawah, tidak disembunyikan.

## Hasil ringkas

| Item | Hasil |
|---|---|
| Migrasi outbox v3 quiescence (tabel uji + verify live) | **17 PASS, 0 FAIL** drive; migrasi tabel uji 17/0, rerun 13/0, verify live 15/0 |
| Deny-list refresh + alokator nyata | **6 PASS, 0 FAIL** (generation 22→23, alokator skip mod 100→101) |
| Browser warganet staging | **NOT RUN** (tunnel laptopgrt2 down sejak ±21:19 WIB, retry s.d. 21:28 gagal) |
| Fallback WA legacy deV2 | **deploy 10 PASS, 0 FAIL; harness boundary 11 PASS, 0 FAIL** |
| Stub D21 warganet rerun | **49 PASS, 8 FAIL** run pertama format baru; rerun berikutnya terputus tunnel di seksi 10, FAIL seksi 3/4 berulang (temuan di bawah) |
| Controlled restart staging | **NOT RUN** (tunnel laptopgrt2 down) |

## 1) P1 migrasi outbox: flag env bukan quiescence

Skrip baru `migrate-outbox-source-v3.php` (SHA256
`e7a7eab9e6786a2fc77d6a98f2c031161785f50a3adc7924859847ad4bf68602`,
terpasang di luar webroot staging
`/usr/local/app/app-warganet-staging/migrations-a42b/`).
V3 **tidak membaca flag env quiescence**; quiescence ditegakkan
skrip sendiri, fail-closed:

1. `GET_LOCK('paylist_outbox_migration',0)` eksklusif — migrasi
   kedua ditolak rc4 (teruji negatif).
2. Fence maintenance `C2_FENCE` dibuat eksklusif (`fopen 'x'`)
   dengan token acak oleh skrip; fence milik pihak lain ditolak
   dan tidak ditimpa/dihapus (teruji negatif, isi utuh).
   Guard HTTP `notify.php` + `c2_fence_check_commit()` menolak
   writer HTTP baru.
3. Probe HTTP nyata ke endpoint notify wajib **503 C2_FENCE**
   sebelum DDL (tabel live); sesudah fence dicabut notify
   kembali 405 (teruji live).
4. Drain + eksklusi writer DB: memperoleh `LOCK TABLES
   <tabel> WRITE` dengan `lock_wait_timeout=drain-timeout`
   menunggu transaksi writer aktif selesai; timeout = abort
   sebelum DDL, fence dicabut (teruji: transaksi writer terbuka
   12 dtk, drain-timeout 3 dtk → abort errno 1205, skema utuh,
   rerun sesudah rollback konvergen). User DB staging tidak
   punya privilege PROCESS (INNODB_TRX/PROCESSLIST ditolak
   errno 1227/1142 pada run pertama — fail-closed, fence
   dicabut), jadi polling proses **tidak** dipakai sebagai
   bukti; lock itu sendiri penegaknya.
5. Writer konkuren saat lock dipegang: INSERT gagal
   lock-wait-timeout errno 1205 sesudah 2 dtk (teruji negatif).
   DDL langsung saat transaksi writer terbuka juga gagal
   errno 1205 (MDL eksklusif menunggu, tidak memaksa).
6. Antar langkah DDL lock dipegang ulang dan fingerprint
   antrean (n/sum_id/crc) dibandingkan; writer menyelinap di
   jendela unlock/DDL terdeteksi sebagai fingerprint berubah
   → abort sebelum langkah berikutnya. Urutan crash-safe v2
   dipertahankan: ADD unique baru + verifikasi
   information_schema **sebelum** DROP unique lama, tiap
   langkah idempotent.
7. Verifikasi skema: engine **InnoDB**, kolom `source`
   enum('qris','manual') NOT NULL default 'qris', unique
   `(source,log_id,kind)` NON_UNIQUE=0 urutan persis, unique
   lama absen, antrean terjaga persis.

Bukti: tabel uji terisolasi `a42b_outbox_mig_test` skema lama
antrean 3 baris → migrasi **17/0**, namespace manual log_id
sama hidup, duplikat namespace sama ditolak 1062, INSERT gaya
lama tanpa source jalan (default qris), rerun idempotent
**13/0**, tabel uji dibersihkan (DROP). Tabel live
`paylist_effect_outbox` sudah termigrasi audit40: mode verify
menjalankan fence+probe 503+drain/lock+verifikasi penuh tanpa
DDL **15/0**, antrean live 0 terjaga, C2_FENCE dicabut.
DDL hanya tabel uji/staging; **tanpa DDL produksi**.
Residual: root host/container yang menulis DB langsung di luar
entrypoint kanonis tetap bisa memaksa (di luar jangkauan fence);
jendela unlock saat DDL dilindungi MDL + deteksi fingerprint,
bukan eksklusi absolut.

## 2) P1 deny-list staging kedaluwarsa

Refresh di bawah isolasi terotorisasi: singlewriter flock +
intent (cron dilewati) + fence job/host absen terverifikasi
sebelum sync. Snapshot sumber dibaca **SELECT saja** dari
billing seberang (eligible UNPAID berkode 6, deny kelas
warganet mod 059–199 = 1 total mod 100; total eksak tidak
dicatat di berkas ini, berkas snapshot sementara dihapus dari
semua host sesudah sync). Sync lewat jalur sah
`warganet_legacy_deny_sync()` (GET_LOCK alokator + satu
transaksi deny+meta+log): generation **22→23**, version 23,
source `audit42b-prod-legacy-sync`, source_epoch snapshot
`1797084751` (epoch sumber berikutnya wajib ≥ nilai ini),
age sesudah sync 0–1 dtk. Sebelumnya meta age 109011 dtk
(>24 jam, alokator menolak fail-closed — itulah sebab jalur
alokator NOT RUN di audit41).

Alokator nyata **tanpa bypass fixture**: fixture payment
UNPAID kode-NULL direkayasa agar kandidat pertama alokator
tepat total deny-list (kode 1, mod 100); `warganet_alokasi_
kode_unik()` melewatinya dan memberi kode 2, total mod 101,
kelas 059–199, bukan total deny. Fixture dibersihkan (0),
lock bebas, log 918/919/920 `logged`. **6 PASS, 0 FAIL.**
Ini sinkronisasi manual satu kali; snapshot tetap kedaluwarsa
24 jam dan perubahan sumber di dalam TTL tetap residual
seperti audit31/33.

## 3) Browser warganet staging

**NOT RUN** jujur: tunnel SSH laptopgrt2 down sejak ±21:19 WIB
(cloudflared `websocket: bad handshake`, jalur jump Windows
juga gagal, retry berkala s.d. 21:28 WIB tetap gagal) sehingga
render fixture `history_proforma.php` tidak bisa diambil dari
staging. Harness siap jalan saat tunnel pulih:
`audit42-b-work/ui-sim-wg.php` (render fixture A42BUI +
assert form payment_id/operation_key/csrf, cleanup fixture)
dan `ui-sim-wg.mjs` (Playwright file:// Chromium lokal, klik
dropdown tetangga, pageerror, artefak CDN dicatat). Form
manual sendiri sudah terverifikasi endpoint+grep audit41;
klaim UI selesai tetap menunggu simulasi browser ini.

## 4) Fallback WA legacy deV2 di luar Paylist

Temuan awal: helper `kontak_wa_endpoint()` masih fallback ke
gateway live bila env hilang (pemanggil `cron/cronetter.php`,
`cust/notify_unsubscribe.php`), dan host `api.fonnte.com`
(5 berkas server legacy hardcode) **resolve publik** di
container deV2 — boundary egress belum staging-wide. Host
gateway WA/wawarga/smtp sudah ter-pin extra_hosts container
ke `staging-sink` 172.20.0.250.

Perbaikan staging deV2 (backup `.bak` di luar webroot
`/usr/local/app/deV2/backup-audit42b-20261212/`, deploy di
bawah singlewriter flock+intent+fence absen, `php -l` bersih
sebelum+sesudah, smoke `bayar.php` 200):

- `functions/kontak.php`: `kontak_wa_endpoint(): ?string`
  kini delegasi `kontak_wa_stub_endpoint('image')` —
  **tidak ada fallback live**; env hilang/invalid/host
  publik/gateway live = null. SHA live
  `eebf5c0b6d4cfb17b3e8999764b03fbeb90c570357fe5b9dc68e2b4620baa2b6`
  (basis `47c5104e…`).
- `cust/notify_unsubscribe.php`: endpoint null → catat report
  FAILED fail-closed per penerima, tanpa curl. SHA live
  `79c0078bfd510c4016b6bd666673dab35c3bf38701b068cfa0b93c8794a667a0`
  (basis `75a5e3a3…`).
- `cron/cronetter.php`: `initCurlImage()` null → notifikasi
  dilewati, flag penerima tidak ditandai (retry cron
  berikutnya). SHA live
  `4dd120d171c4ee6b135bd880ae05ddcd7122f3283d5a0d7a35ffbd764364786d`
  (basis `6aa32dc3…`).
- `api.fonnte.com` di-pin ke staging-sink di `/etc/hosts`
  container. **Tidak durable**: pin hilang saat container
  restart/recreate; durable butuh `extra_hosts` di definisi
  compose (keputusan owner, recreate tidak dilakukan tahap
  ini).

Verifikasi stub sintetis **11/0**: matriks env (hilang/live/
fonnte/invalid → null; stub loopback → endpoint), DNS
wa/wawarga/smtp/fonnte semua → 172.20.0.250, POST sintetis
nomor 620000000000 ke host gateway hardcode
`wa.netter.my.id` dan `api.fonnte.com` gagal di sink
(curl errno 60) dan log staging-sink mencatat
`TLS-GAGAL ... sni=wa.netter.my.id` + `sni=api.fonnte.com`
dari 172.20.0.4 — bukti mendarat sink, bukan live. Tanpa
kirim WA/email live. Residual: tautan promo fonnte di halaman
member (klik browser pengguna, bukan egress server) masih
menunjuk host publik; berkas legacy lain yang hardcode
gateway WA dilindungi pin DNS sink, bukan patch per berkas.

## 5) Bukti stub D21 warganet eksplisit

Rerun drive stub fence/supervisor warganet
(`drive-a38-wg.sh`, stub sintetis terisolasi, intent cron
dilewati). Run pertama format lama: **41 PASS, 16 FAIL** —
clear-verify lama tidak dikenal fence format a39, fence kotor
tertinggal dan dibersihkan manual dengan clear-verify
isolasi+rekonsiliasi terverifikasi (marker tidak tertulis,
tidak ada proses stub, log 918–920 logged). Drive diperbarui
ke clear-verify a39 (expect-container-id + rekonsiliasi;
jalur host-absent langsung ke container).

Rerun format baru: **49 PASS, 8 FAIL**. PASS mencakup gate
126 tanpa supervisor, stub normal, nested deadline 124,
proc hilang fail-closed 125 + writer/deploy/requeue berikutnya
ditolak, host-kill fence persisten + clear-verify, deploy
idempotent generation 710/711, backlog 8 + watchdog 4/4,
intent contention, watchdog nyata jalan lagi.
FAIL berulang di rerun berikutnya (terputus tunnel di seksi
10): seksi 3 leader-exit-child — supervisor rc0
`observed_pids=1`, child `sleep 30` tersisa (marker tidak
tertulis saat cek); seksi 4 survivor nested terdeteksi grep
`sleep 30`. Ini temuan nyata jalur stub tanpa boundary job
container: snapshot supervisor bisa melewatkan descendant
leader yang exit sangat cepat (run pertama seksi 3 PASS
observed 3, dua run berikut FAIL). Jalur cron nyata memakai
boundary job container + cgroup; bukti stub ini **tidak**
diklaim PASS penuh. Fence akhir run terputus belum
terverifikasi ulang karena tunnel down (lihat NOT RUN).

## 6) Controlled restart staging

**NOT RUN** jujur: controlled restart container
`warganet-staging` tidak dilakukan karena tunnel laptopgrt2
down (di atas) — restart tanpa bisa verifikasi fence/antrean/
smoke sesudahnya tidak aman. Restart deV2 juga tidak
dilakukan: pin fonnte `/etc/hosts` akan hilang dan fence/
cron deV2 sedang normal; durable pin butuh extra_hosts
compose + recreate terencana owner.

## NOT RUN / residual jujur

- Tunnel SSH laptopgrt2 (cloudflared) down sejak ±21:19 WIB
  (`websocket: bad handshake`), jalur jump Windows juga gagal;
  browser render warganet, controlled restart container
  warganet-staging, dan verifikasi keadaan akhir fence/D21
  **NOT RUN** sampai tunnel pulih. Harness browser sudah
  disiapkan (`audit42-b-work/ui-sim-wg.php` + `.mjs`).
- D21 stub: 8 FAIL di atas terbuka; supervisor snapshot race
  descendant leader-exit cepat belum diperbaiki tahap ini.
- Pin fonnte deV2 tidak durable lintas restart container.
- Produksi/merge/pilot/capture/replay antrean lama, D17
  Android, kirim WA/email live: **NOT RUN**, tidak
  diotorisasi. D19 owner-handled.
- Deny-list tetap snapshot manual TTL 24 jam.

Mohon re-audit independen atas bagian B ini. Tanpa
GO/merge/produksi/pilot/capture sampai owner memutuskan.
