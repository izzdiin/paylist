# Audit44 — Containment job wajib, migrasi outbox v3 fail-closed, egress deV2 FAIL aktif (staging saja)

**Tanggal:** 13 Des 2026 08:49–09:23 WIB. **Referensi:** re-audit
ChatGPT Audit42/43 (PARTIAL / RELEASE HOLD, head
`6098a65fe6136a2074a92630d74366fdae7009c1`, branch
`fix/mvp-p1-legacy`, PR #8 draft / PR #7). **Lingkup:** STAGING
kedua billing saja: deV2 (stbjkt, container `deV2` :4600) dan
warganet staging (laptopgrt2, container `warganet-staging`
:3110). Tanpa produksi, merge, pilot, capture, replay antrean
lama, kirim WA/email/router live. Status tetap **PARTIAL /
RELEASE HOLD**; berkas ini bukan GO. D17/response-loss Android
NOT RUN, D19 owner-handled.

Source persis live teredaksi, harness, drive, stub, dan log
(termasuk run gagal; token fence fixture diredaksi) diterbitkan
di branch `fix/mvp-p1-legacy` direktori `audit44/` (bukan main);
manifest SHA di `audit44/MANIFEST.tsv`. Tiga bukti rinci ikut
terbit: `audit44-d21.md`, `audit44-migrasi.md`,
`audit44-egress-bukti.md`.

State awal dan akhir identik kedua billing: log 918/919/920
`logged` 3/3, `applied_at` NULL, hash
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`;
warganet klaim nonfixture `[61,"115932722886"]`, root per baris
`f8729922…`, effect outbox 0, alert outbox 32, prov 0; deV2
spent 73, root per baris `8bbd1571…`, effect outbox 0, alert
outbox 42 (pending 0), prov 0. Fence host+container absen,
intent absen, tidak ada sisa job container, fixture dibersihkan.

## Hasil

| Item | Hasil |
|---|---|
| D21 containment job efemeral wajib, stub-only tanpa efek | **PASS** drive stub **44/0 warganet + 44/0 deV2**, diulang regresi final 44/0 + 44/0 |
| Flush inline web dihapus (rematch wg; notify+rematch deV2) | **PASS** enqueue saja; alert dikirim `alert_worker` job `*/5` |
| Migrasi outbox v3 fail-closed | **PASS** drive **95/0**, diulang regresi final 95/0; DDL live NOT RUN (sudah S3, verify saja) |
| Egress deV2 | **FAIL aktif**: pin `api.fonnte.com` hilang, resolve publik `103.52.212.50`; desain durable selesai, penerapan **NOT RUN** butuh izin owner |
| Pemetaan assertion Audit41 lama→baru | **PASS** rekonsiliasi; run gagal asli dipertahankan |
| Provenance head `6098a65f` | **PASS** manifest audit43 persis; **drift** `cronetter.php` deV2 (audit-log + notif2) terdeteksi |
| Nonfixture per baris | **PASS** kedua billing, agregat lama tereproduksi persis |
| Smoke regresi final | root 302/302, notify GET **405/405**, fence web 403/403 |

## 1) D21 — containment wajib job/cgroup, stub-only tanpa efek nyata

Inventaris writer efek kedua (effect/alert worker, watchdog,
requeue, supervisor, stub, flush inline web) + disposition
penuh ada di `audit44-d21.md` §1. Perubahan terpasang kedua
billing (backup `.bak` di luar webroot sebelum ubah, deploy
singlewriter+fence+ack, `php -l` www-data bersih):

1. Pengecualian supervisor stub di container utama dihapus.
   Semua skrip, nyata maupun stub, wajib konteks run host
   lengkap + `PAYLIST_JOB_BOUNDARY=1`, kalau tidak 126 sebelum
   spawn. Descendant setsid + leader exit sangat cepat kini
   tetap anggota cgroup job; polling/snapshot bukan invarian.
2. Stub-only tidak bisa efek nyata: mode uji + worker nyata
   ditolak 126 di supervisor termasuk di dalam job; anak stub
   tanpa token/generasi fence, `PAYLIST_STUB_ONLY=1`, fence
   dicap `stub=1`; `paylist-run-lib.sh` menolak `PRL_TEST_ENV`
   untuk label non-stub sebelum fence diambil.
3. Gate `pf_effect_gate()` baru: flush efek/alert hanya bila
   boundary job + token/generasi fence cocok persis + bukan
   stub-only/mode uji; selain itu `FENCE-REFUSED` fail-closed.
   `pf_child_gate()` diperketat sama.
4. Flush inline web dihapus (warganet `paylist_rematch.php`;
   deV2 `notify.php` + `qris_rematch.php`): enqueue saja,
   latensi alert web naik sampai tick `alert_worker` berikutnya.
5. Perbaikan snapshot audit43 di-port ke `run_bounded.php`
   deV2. Akses HTTP langsung `paylist_fence.php` tetap 403.

Bukti stub sintetis 44/0 kedua billing (rincian §3 bukti D21):
supervisor/worker langsung 126; descendant detached sesi-sendiri
rc125 fence kotor persisten marker absen (warganet
`observed_pids=1`: tidak teramati snapshot, cgroup yang
menahan); leader exit cepat rc125; nested rc124
`observed_pgids=2 observed_sids=2`; stub mencoba spawn
`effect_worker.php` + flush efek + flush alert semuanya
ditolak (`REAL-EFFECT-DITOLAK-SEMUA`); supervisor job SIGKILL
rc137; host wrapper SIGKILL fence tetap kotor lalu
clear-verify ack-recovery; pemulihan watchdog/effect nyata
tick job ACK `verified_quiescence=1`. Setiap exit abnormal
meninggalkan fence kotor; clear hanya ack-recovery persis atau
isolasi+rekonsiliasi tertulis, tidak ada clear dari ketiadaan.
Run gagal sebelumnya dipertahankan (wg 41/3, deV2 43/1).

Pemetaan 8 FAIL Audit42 → PASS Audit43 ada di bukti D21 §4:
3 FAIL terkonfirmasi per-assertion, 5 cascade sekelas tidak
bisa diidentifikasi persis karena log mentah run 49/8 audit42
tidak terbit — tidak difabrikasi. Akar sama: snapshot mendahului
`setsid()` leader. Audit44 menghapus jalurnya, bukan hanya
memperkecil jendela.

Insiden deploy warganet run pertama: format `--smoke-url`
salah → rollback alat deploy ternyata **off-by-one** (berkas
bergeser satu, supervisor tertinggal patch). Terdeteksi dari
SHA live, kelima berkas dipulihkan persis dari `.bak` di bawah
intent+flock, deploy ulang bersih. Rollback alat deploy itu
sendiri belum diperbaiki (keputusan owner di bawah).

## 2) Migrasi outbox v3 fail-closed (warganet staging)

Skrip `migrate-outbox-source-v3.php` SHA `cb79ac6c…`, drive
akhir **95 PASS, 0 FAIL** (run gagal run1/run2, run3 91/4
dipertahankan). Tabel uji `a44_outbox_mig_test` untuk semua
DDL; tabel live `paylist_effect_outbox` hanya verify tanpa DDL
(sudah S3). Perbaikan per cacat auditor (rincian
`audit44-migrasi.md`): `must()` abort seketika vs `info()`
informasional; probe HTTP wajib 503 **dan** marker `C2_FENCE`
di tiap titik; definisi indeks persis divalidasi sebelum mutasi
dan tepat sebelum DROP (unique tak dikenal = abort, skema hanya
S0–S3); digest SHA-256 per baris semua kolom termasuk payload
mentah, `must()` sesudah tiap DDL; fence kotor persisten
sesudah DDL pertama dicoba, pemulihan hanya
`--mode=recover --fence-token=…` dengan digest baseline persis;
marker `MIGRATE-OUTBOX-V3-OK` hanya sesudah semua `must()`
lulus. Eksklusi writer: `LOCK TABLES WRITE` dipegang melintasi
ketiga ALTER, dibuktikan 9 percobaan writer konkuren ok=0,
drain timeout abort pra-mutasi, GET_LOCK kedua ditolak.
Negatif terbukti: 8 malformed abort rc1 pra-mutasi skema utuh,
probe body/kode salah abort, gagal sesudah tiap DDL rc3 fence
kotor + recover token benar konvergen, mutasi payload saja
ditolak digest, fence pihak lain tidak ditimpa.

## 3) Egress deV2 FAIL aktif + rekonsiliasi bukti

Pin `api.fonnte.com` audit42-b **sudah hilang** sesudah
container start 12 Des 21:29 WIB; resolusi 13 Des 08:50 WIB →
**103.52.212.50 (publik)**. ExtraHosts persisten hanya
`wa`/`wawarga`/`smtp.zoho.com` → sink 172.20.0.250. deV2 satu
jaringan `html_default` dengan v2New produksi, egress internet
terbuka, `DOCKER-USER` tanpa deny. Inventaris destinasi legacy
hardcoded (7 pemanggil fonnte server-side, gateway WA + IP
literal `172.17.0.1:4660`, ACS `192.168.11.5:7557`, tripay/
midtrans, reCAPTCHA, dll.) ada di `audit44-egress-bukti.md` §1.

Desain durable **selesai sebagai desain, penerapan NOT RUN**:
definisi compose berversi di luar webroot (usulan terbit di
`audit44/host/dev2-egress-usulan.compose.yml`, 15 extra_hosts,
pin image digest, `.env` ro, IP statis), extra_hosts lengkap ke
sink, deny-default `DOCKER-USER` persisten berkunci IP sumber
deV2 (termasuk IP literal + LAN produksi), DNS sink tertutup +
IPv6 mati, aplikasi fail-closed untuk 7 pemanggil fonnte
legacy, sink diperkeras (587/80/53, log SNI saja tanpa payload),
verifikasi stub sesudah recreate + restart sekali lagi sebagai
bukti durable. Sampai diterapkan, **egress fonnte deV2 terbuka
ke publik** bila pemanggil legacy terpicu — temuan FAIL aktif,
bukan sekadar non-durable.

Rekonsiliasi lain **PASS**: pemetaan 7 assertion Audit41 yang
diganti = persis 7 FAIL semantik-lama (60 label sama; satu
pelonggaran scope audit42 terdokumentasi, sisanya pengetatan/
perubahan model, tidak ada pelemahan diam-diam); manifest
audit43 di head `6098a65f` identik byte-per-byte, verifikasi
lokal audit43 72/72, audit42 40/40, audit41 66/66; drift live
`cron/cronetter.php` deV2 `d80d819d…` ≠ manifest audit42
`4dd120d1…` (audit-log fase 1 + notif2, memang ter-deploy
sesudah audit42; `qris_apply.php` notif2 juga wajib masuk diff
re-audit berikut); nonfixture per baris kedua billing PASS
(root di atas, agregat lama tereproduksi persis, 918/919/920
`logged` 3/3 `applied_at` NULL). Image staging tanpa
RepoDigests — provenance image hanya id lokal.

## 4) Regresi sintetis terdampak (final, 13 Des 09:16–09:23 WIB)

Hanya suite terdampak perubahan source audit44 yang diulang;
suite hijau tak terkait (D20/cross/x4c/MT/audit41/42 konsolidasi
audit43) tidak diulang tahap ini.

| Regresi | Hasil |
|---|---|
| Drive D21 stub job warganet (ulang) | **44 PASS, 0 FAIL** |
| Drive migrasi v3 warganet (ulang, termasuk verify live ddl=0) | **95 PASS, 0 FAIL** |
| Drive D21 stub job deV2 (ulang) | **44 PASS, 0 FAIL** |
| Smoke root / notify GET / fence web warganet | 302 / **405** / 403 |
| Smoke root / notify GET / fence web deV2 | 302 / **405** / 403 |
| 918/919/920 + klaim nonfixture per baris, awal vs akhir | **identik** kedua billing (hash/root di atas) |
| Fence/intent/sisa job akhir | absen / absen / tidak ada, kedua billing |

Harness lama yang memanggil flush/supervisor langsung di
container utama kini ditolak 126/`FENCE-REFUSED` **by design**;
regresi konsolidasi lama **NOT RUN** tahap ini dan berikutnya
wajib lewat wrapper host/job dengan assertion flush inline web
disesuaikan ke enqueue-saja — tidak dilemahkan di sini, dicatat
jujur sebagai NOT RUN.

## NOT RUN / residual jujur

- **Egress deV2 FAIL aktif** (bagian 3): penerapan desain
  durable termasuk recreate/restart deV2, firewall, DNS sink,
  patch fonnte legacy **NOT RUN**, butuh izin owner per item.
- **Rollback alat deploy off-by-one** belum diperbaiki; deploy
  berikutnya yang gagal smoke bisa menggeser berkas lagi.
- Produksi/merge/pilot/capture/replay antrean lama, kirim
  WA/email/router live, D17/response-loss Android, build APK
  dari head `6098a65f`: **NOT RUN**, tidak diotorisasi.
  D19 owner-handled.
- DDL migrasi pada tabel live staging NOT RUN (sudah S3);
  crash mesin di tengah satu ALTER MariaDB tidak disimulasikan,
  recover menolak di luar S0–S3 / digest ≠ baseline dan fence
  tetap kotor untuk operator.
- Legacy entrypoint di luar writer Paylist D21
  (`cronetter.php` deV2, `simulasi.php`, `bill_wa.php`,
  `cron/wa-*.php` warganet) belum ter-contain; root
  host/container di luar entrypoint kanonis tidak bisa dicegah
  fence; stub root di job bukan sandbox melawan root.
- Survivor D-state sungguhan NOT RUN; recurring sah butuh bukti
  independen per pembayaran, ACL per-router, deny-list TTL
  24 jam, drift cronetter/qris_apply masuk manifest berikut,
  dan residual audit42/43 lain tetap terbuka.

## Keputusan owner yang dibutuhkan

1. **Penerapan egress durable deV2**: setujui/tolak per item —
   definisi compose berversi + recreate terkendali satu kali
   (restart deV2) di jendela quiesce+fence+backup, extra_hosts
   lengkap, aturan deny-default `DOCKER-USER` persisten, DNS
   sink + IPv6 mati, patch fail-closed 7 pemanggil fonnte
   legacy, pengerasan sink, lalu verifikasi stub + restart
   ulang. Tanpa keputusan ini egress fonnte staging tetap
   terbuka ke publik.
2. **Perbaikan rollback alat deploy off-by-one** + uji rollback
   tersendiri sebelum deploy staging berikutnya yang mengandalkan
   rollback otomatis.
3. Beban operator recurring sah tetap karantina per-event
   sampai bukti independen per pembayaran (terbawa dari
   audit42/43), dan scope containment legacy entrypoint di luar
   writer Paylist bila diinginkan.

Mohon **re-audit independen terarah** atas: (a) containment
job/cgroup wajib + stub-only tanpa efek + flush inline web
dihapus, (b) migrasi outbox v3 fail-closed, (c) temuan egress
deV2 FAIL aktif dan kecukupan desain durable-nya, (d) regresi
final di atas. Tanpa GO/merge/produksi/pilot/capture sampai
owner memutuskan. Status **PARTIAL / RELEASE HOLD**.
