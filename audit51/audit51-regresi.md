# Audit51 — Regresi finansial kanonis manifest segar (kedua billing staging)

**Tanggal:** 13 Des 2026 ±22:06–22:23 WIB. **Referensi:** audit ChatGPT
PR #8 `7674414024` (Audit50, PARTIAL/RELEASE HOLD, head `59b9e91f`):
rerun regresi kanonis pada manifest segar karena skema OTP dan egress
host berubah, freeze lama basi. **Lingkup:** staging saja — warganet
(laptopgrt2, `warganet-staging` :3110) dan deV2 (stbjkt, `deV2` :4600).
Tanpa kirim live, tanpa replay, tanpa produksi, tanpa merge/pilot/
capture. Assertion finansial drive audit49 yang sama, tidak dilemahkan;
pin SHA drive cocok konfigurasi final tanpa abort. Log run gagal
dipertahankan apa adanya (lihat kegagalan deV2 run1 di bawah).

## Manifest freeze segar

`MANIFEST-freeze.tsv` SHA256
`6256166fc87aa525e97924f942cf6f7b9a97ff0f535544a927d2307e2d14cbd1`
(snapshot awal regresi 22:06 WIB: container ID/image/env/extra_hosts/
restart + SHA256 berkas Paylist kanonis + wrapper host kedua billing,
diperluas audit51). Manifest akhir sesudah regresi identik dengan awal
di kedua billing (deV2 selain baris fence/intent tick cron).

Perubahan terhadap freeze audit49 (`afbe7f92…`) yang kini terpaku:

- warganet `member/login_otp.php`
  `7fc551d206ed53c525ba349f29d1bd2d9a23e6a44dda8604ba908b6cbce19889`
  (audit51; 644 `warganet:www-data`), `.htaccess` 644 dengan 0 baris
  `A5x_`, skema `member_otp_challenge` InnoDB 13 kolom termasuk
  `generation bigint(20)`, `config_epoch char(64)`,
  `reserved_at int(11)`, `finalized_at int(11)`; baris challenge 0,
  tabel `otp` legacy 4 baris.
- deV2 skrip egress terpasang audit50: `dev2-egress-common.sh`
  `2c8e061c…`, `dev2-staging-admission.sh` `562e96d6…` (keduanya 750
  root), firewall/verify/reconcile/docker-hook, unit
  firewall/reconcile/timer/prearm/admission, drop-in docker, dan
  `compose.egress.yml` — SHA persis di manifest.
- `paylist-staging-deploy.sh` warganet kini
  `12d5ea956a484222981a5cd17e1f8d4337553d26eee9bc2115f1c754e8b0ee02`
  (sama dengan deV2; audit49 warganet `8960a6b9…`). Dicatat apa
  adanya; berkas finansial kanonis kedua billing tidak berubah dari
  freeze audit49 (run-lib kedua host tetap identik `4684eca4…`,
  container wg `042a49af…`, deV2 `927b24aa…`, restart deV2 `no`).

## Hasil regresi kanonis

Hitungan `^PASS`/`^FAIL` per log suite; log lengkap di
`work/logs/regresi-wg-host/` dan `work/logs/regresi-dev2-host/`,
termasuk log gagal run1.

### warganet staging (22:06–22:12 WIB)

| Suite | Hasil persis |
|---|---|
| wg-d20 | **179 PASS, 0 FAIL** |
| wg-cross | **97 PASS, 0 FAIL** |
| wg-x4c | **132 PASS, 0 FAIL** |
| wg-mt | **82 PASS, 0 FAIL** |
| wg-manual-a41 | **62 PASS, 0 FAIL** |
| wg-manual-a42 | **43 PASS, 0 FAIL** |
| wg-containment | **44 PASS, 0 FAIL** |
| wg-ddl-migv3 | **NOT RUN** (di luar daftar kanonis; DDL migv3 tidak berubah) |

Total final warganet **639 PASS, 0 FAIL**.

### deV2 (22:07–22:15 WIB, rerun 22:17–22:23 WIB)

| Suite | Hasil persis |
|---|---|
| dev2-d20 | **170 PASS, 0 FAIL** |
| dev2-x4c (suite cross/x4c deV2) | **108 PASS, 0 FAIL** |
| dev2-mt (termasuk t11 manual) | **100 PASS, 0 FAIL** (rerun; run1 58/66, di bawah) |
| dev2-manual-a41 | **70 PASS, 0 FAIL** |
| dev2-manual-a42 | **11 PASS, 0 FAIL** |
| dev2-containment | **44 PASS, 0 FAIL** (rerun; run1 39/5, di bawah) |

Total final deV2 **503 PASS, 0 FAIL**. Tidak ada suite cross terpisah
deV2 (sama seperti audit46/49; x4c adalah suite cross/x4c deV2).

### Kegagalan run1 deV2 yang dipertahankan (jujur)

Run1 dev2-mt **58 PASS / 66 FAIL** dan dev2-containment **39 PASS /
5 FAIL**, log `dev2-mt-run1-fencebasi.log` dan
`dev2-containment-run1-fencebasi.log` terbit apa adanya. Penyebabnya
satu: fence host basi generation 3872 label `alert` sejak 20:50:49 WIB
(sebelum audit51, tercatat juga di bukti egress sebagai generasi fence
3872 tidak berubah) — job container dan host pid-nya sudah tidak ada,
ack dir absen, tetapi berkas fence tertinggal, sehingga setiap flush
job ditolak `FENCE-REFUSED … clear-verify operator diperlukan`
(rc=126) dan assertion efek sesudahnya gagal. Bukan kegagalan
finansial: cleanup run1 tetap PASS, fixture bersih, 918/919/920 utuh.

Suite containment run1 sendiri membersihkan fence basi itu lewat
clear-verify resmi (`FENCE-CLEARED generation=3872 label=alert
isolasi/restart+rekonsiliasi terverifikasi`) di tengah suite-nya.
Sesudah itu dev2-mt dan dev2-containment di-rerun tersendiri
(22:17–22:23 WIB, `regresi-dev2-rerun.log`): **100/0** dan **44/0**.
Tick cron effect/alert/watchdog deV2 berjalan normal sesudahnya
(fence dibersihkan sesudah ack cocok, generation maju). Mengapa fence
gen3872 tertinggal pada 20:50 tidak diinvestigasi di run ini dan
dicatat sebagai residual observasi, bukan ditutupi.

## Integritas state (awal = akhir)

- Log 918/919/920 tetap `logged` 3/3, `applied_at` NULL, hash
  `c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
  kedua billing, tanpa replay — awal, akhir run1, dan akhir rerun.
- Klaim nonfixture per-baris identik: warganet `[61,"115932722886"]`,
  PER-ROW-IDENTIK; deV2 spent 73, root `qris_spent_claims` n=73
  `8bbd1571…`, quarantine 0, PER-ROW-IDENTIK.
- Effect outbox 0 dan prov 0 kedua billing di akhir; fixture bersih,
  tidak ada sisa job container. Alert outbox warganet berubah 36→38
  selama jendela (baris alert staging dari kasus ambigu regresi/cron,
  bukan fixture yang dikirim live); deV2 tetap 42, pending 0. Tidak
  diklaim identik untuk alert outbox warganet.
- Smoke kedua billing: root **302**, notify GET **405**, fence web
  **403**, flush langsung container utama ditolak `FENCE-REFUSED`,
  tidak ada flush inline di rematch/notify.

## NOT RUN / residual jujur

- DDL migv3, DDL live: **NOT RUN**.
- Produksi, merge, pilot, capture, replay antrean lama, kirim
  WA/email/router live, response-loss/D17: **NOT RUN**, tidak
  diotorisasi. D19 tetap owner-handled. B14/CAPTURE tetap HOLD.
- Akar tertinggalnya fence gen3872 pada 20:50 WIB belum diinvestigasi;
  yang terbukti adalah penolakan fail-closed-nya, pembersihan
  clear-verify resmi, dan rerun bersih sesudahnya.

Status tetap **PARTIAL / RELEASE HOLD**.
