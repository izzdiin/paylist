# Audit46 P1 — regresi konsolidasi kanonis (wrapper host/job)

Tanggal: 13 Des 2026, 11:18–11:56 WIB. Referensi: audit ChatGPT PR #8
`7665744082` (P1 regresi konsolidasi kanonis). Lingkup staging saja kedua
billing: deV2 di stbjkt (container `deV2`:4600) dan warganet staging di
laptopgrt2 (container `warganet-staging`:3110). Status tetap
**PARTIAL / RELEASE HOLD**; berkas ini bukan GO.

Tanpa produksi, merge, pilot, capture, replay antrean lama, atau kirim
WA/email/router live. Tidak ada posting GitHub. Berkas aplikasi staging
tidak diubah sama sekali; yang ditulis hanya harness/drive di
`/root/a46-regresi` host staging dan `/tmp` container.

## Metode migrasi harness

Sesudah containment job audit44, harness lama yang memanggil flush efek
langsung di container utama ditolak `126`/`FENCE-REFUSED` by design.
Migrasi yang dipakai di sini:

1. Setiap mode harness yang mengandung flush dipecah menjadi fase
   `prep`/`mid`/`check`. Di antara fase, drive host menjalankan
   `effect_worker.php` lewat wrapper job kanonis (`paylist-run-lib.sh`
   → `prl_run_job`, supervisor di job container efemeral), menangkap
   stats JSON dari output worker, meng-encode base64, dan meneruskannya
   sebagai argumen ke fase `check`.
2. Assertion `ck()` dipertahankan persis sama (label dan kondisi tidak
   diubah); hanya titik flush berpindah ke job. Jumlah `ck(` harness
   hasil migrasi sama dengan asal (selisih grep hanya baris definisi
   helper). Tidak ada assertion yang dilemahkan untuk membuat hijau.
3. Alternatif menjalankan harness di dalam job ditolak: supervisor
   hanya allowlist worker nyata, dan jalur stub-only menolak worker
   nyata 126. Jalur kanonis satu-satunya adalah split prep/check +
   job `effect_worker`.
4. Penyesuaian timing harness (assertion sama):
   - Holder GET_LOCK t10 MT: sleep 25→60 detik untuk latensi job.
   - t8 MT: baris WA/email pending lama (fixture mode sebelumnya)
     diparkir `next_attempt_at` +1 hari di `t8-prep` agar anggaran
     hanya mengukur baris fixture B. Tanpa ini, backoff lama jatuh
     tempo selama latensi job dan mengonsumsi anggaran (terbukti
     run1 deV2 98/2, lihat bawah). Baris parkir adalah fixture
     A34MT dan dibersihkan cleanup.
   - Drive containment seksi host-death: menunggu job benar-benar
     running sebelum SIGKILL wrapper host (create job deV2 lambat;
     kill sebelum `docker start` membuat job `Created` tak pernah
     jalan, run1 deV2 37/7).
5. Pin SHA di drive diperbarui dari SHA pra-audit44 ke SHA live
   audit44/45; drive abort bila SHA live tidak cocok.

Suite per billing: warganet D20, cross (a35x), x4c, MT (a34), manual
a41+a42. deV2 D20, x4c (a35x4c, suite yang di audit41/42 dilabeli
"Audit35-cross/x4c" untuk deV2; drive cross deV2 lama sudah
dinonaktifkan pra-fence dan harness-nya basi, tidak dijalankan
terpisah), MT (a34 termasuk t11 manual `finance/in.php`), manual
a41+a42.

## Hasil persis per suite per billing

Hitungan `^PASS`/`^FAIL` per log suite; containment dan DDL memakai
baris `HASIL` drive. Log lengkap di
`audit46-regresi-work/logs-wg/` dan `audit46-regresi-work/logs-dev2/`,
termasuk semua log gagal.

### warganet staging (laptopgrt2, run 11:22:52–11:31:15 WIB)

| Suite | Hasil persis |
|---|---|
| wg-d20 | rc=0 **179 PASS, 0 FAIL** |
| wg-cross | rc=0 **97 PASS, 0 FAIL** |
| wg-x4c | rc=0 **132 PASS, 0 FAIL** |
| wg-mt | rc=0 **82 PASS, 0 FAIL** |
| wg-manual-a41 | rc=1 **61 PASS, 1 FAIL** (temuan env WA stub job, di bawah) |
| wg-manual-a42 | rc=0 **43 PASS, 0 FAIL** |
| wg-containment run1 | rc=1 **40 PASS, 4 FAIL** (interferensi deploy paralel, di bawah) |
| wg-containment run2 (rerun tersendiri) | **44 PASS, 0 FAIL** |
| wg-ddl-migv3 | **95 PASS, 0 FAIL** (`HASIL A44-MIGV3: PASS=95 FAIL=0`) |

### deV2 (stbjkt, run 11:34:52–11:41:19 WIB + rerun)

| Suite | Hasil persis |
|---|---|
| dev2-d20 | rc=0 **170 PASS, 0 FAIL** |
| dev2-x4c | rc=0 **108 PASS, 0 FAIL** |
| dev2-mt run1 | rc=1 **98 PASS, 2 FAIL** (anggaran t8, di bawah) |
| dev2-mt run2 | rc=1 **95 PASS, 5 FAIL** (fake MT mati di tengah suite, di bawah) |
| dev2-mt run3 | rc=0 **100 PASS, 0 FAIL** |
| dev2-manual-a41 | rc=0 **70 PASS, 0 FAIL** |
| dev2-manual-a42 | rc=0 **11 PASS, 0 FAIL** |
| dev2-containment run1 | rc=1 **37 PASS, 7 FAIL** (host-death timing, di bawah) |
| dev2-containment run2 (rerun tersendiri) | rc=0 **44 PASS, 0 FAIL** |

## Kegagalan yang dipertahankan (log gagal tidak dihapus)

1. **wg-manual-a41 61/1** — FAIL tunggal:
   `worker source kanonis: mismatch cancelled, benar sent via stub`.
   Assertion asal membutuhkan env
   `PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send` di dalam job
   worker. Env itu tidak bisa diteruskan ke job nyata: `PRL_TEST_ENV`
   hanya untuk label `*stub*` (run-lib menolak label nyata, return
   125 sebelum fence) dan jalur stub-only menolak worker nyata 126.
   Menamai label `*stub*` sambil menjalankan worker nyata dinilai
   bypass maksud audit44 dan tidak dilakukan. Env WA di container/job
   memang kosong (terverifikasi kedua billing). Ini temuan
   konfigurasi env job, bukan regresi finansial. Rekomendasi
   operator: pasang env stub WA di definisi container/job staging,
   lalu rerun a41 wg. Recreate container untuk memasang env tidak
   dilakukan (di luar otorisasi tugas ini).
2. **wg-containment run1 40/4** — interferensi pekerjaan paralel:
   fence diambil label=deploy generation=1856 dan container
   `warganet-staging` di-restart sekitar 11:26 WIB di tengah drive.
   Clear-verify seksi detached kemudian membersihkan fence deploy itu
   dengan rekonsiliasi tertulis (`/var/log/paylist-fence-clear.log`
   11:26:56 WIB, generation=1856). SHA live sesudah insiden identik
   dengan SHA terpaku awal. Rerun tersendiri 44/0; kedua log
   dipertahankan.
3. **dev2-mt run1 98/2** — `FAIL anggaran WA: tepat 2 dicoba, 1 utuh`
   dan `FAIL anggaran email: tepat 1 dicoba, 2 utuh`. `by_kind`
   flush benar (wa=2, email=1) tetapi baris WA/email lama yang
   backoff-nya jatuh tempo selama latensi job mengonsumsi anggaran
   sebelum baris fixture B. Diperbaiki dengan parkir t8 (metode
   butir 4), assertion tidak diubah.
4. **dev2-mt run2 95/5** — sesudah parkir t8, anggaran t8 lulus 4/4,
   tetapi fake MT berhenti merespons di tengah suite (t8 MT
   `sent=0`, t9 putaran 2, t10 B3, t11 manual MT/provisioning/profil
   gagal). Fake terverifikasi hidup lagi sesudahnya; run3 100/0.
   Dicatat sebagai kegagalan fixture transien, bukan disembunyikan.
5. **dev2-containment run1 37/7** — seksi host-death: wrapper host
   di-SIGKILL sebelum `docker start`, job gen2646 state `Created`
   tidak pernah jalan, marker stub absen, fence kotor tertinggal.
   Containment sebenarnya bertahan (tanpa efek). Fence dibersihkan
   lewat clear-verify resmi dengan `--kill-job-exact-id` persis +
   rekonsiliasi tertulis (job tidak pernah start, tanpa efek
   uang/WA/email/router, outbox 0); fence container kembali
   `FENCE-ABSENT`. Drive diperbaiki menunggu job running; rerun
   44/0.

## SHA terpaku (live, terverifikasi 13 Des 2026 ±11:18–11:22 WIB)

Warganet (`/var/www/html/paylist/` kecuali disebut lain):

- `paylist_fence.php` `c9c8487c397c73a15fdbd584d558c589cf5b51c7f4d5d84e2f3eb9897f6f0339`
- `worker_supervisor.php` `da9a808b313ec8c6db82f9a611a98f67d1842d7aff600e77642257b1004f1fcb`
- `effect_outbox.php` `4dbff76ef4592eabac113b645e52fe2715e79f6c69e7f69775451cafa90f53d5`
- `effect_worker.php` `17619aeaac7492950e31699acc80e53dce54e197c99dd3dd8199728f6ab2ecd3`
- `alert_worker.php` `08b8ffa93f80528013dc0b4553d82dda0f645501b62b35ea0f83fd4b14ee940e`
- `paylist_match.php` `69c7a42ec0af7b4bd1c973e2e7e28c0b39ed15c8bd24014d81ab4fba7818fb7a`
- `paylist_apply.php` `286b8d4a65b208850c54088d4e9924da86f2451527cbb8e7705b81d327ab5168`
- `notify.php` `410a4e37193417add95d3799da3c823714b86700a04db20406c500accaa0a6e5`
- `paylist_rematch.php` `875d85fb62d6dfd76ddd43a64e5909388ab838cbfe83f395608f033ba82a9a6a`
- `mikrotik_watchdog.php` `bdee908e8ee576f80aaad24573da09306fdafb991c931b1fc956c92999e5634b`
- `mikrotik_requeue.php` `6f4b696ca9e5c2191a5dac4cf456b2b22965d30bed4601b0a04c7f2097e36f49`
- `finance/manual_in.php` `0a9990b7fd945abde994c84fc37e3f55cfd4e25eec60e67de4a63c73cdac8b52`
- `finance/history_proforma.php` `c7881ba1da5cd9f811b7720b15dd4368f1e5c2ea4bd9f23902800eaf6545f2bc`
- host `/usr/local/bin/paylist-run-lib.sh` `83a5990ac80227517e46e5507b0eac66c0c7b81ebef546ca20fd6994dd4d92ab`
- host `/usr/local/bin/paylist-wg-cron.sh` `84a916fc5f22fa1bae1e44e118730aa55db0b26dfc3ad37e844106afb44354d5`
- container `warganet-staging` ID `694a33fd370d3d6d48816e2e8b20126bfa84afd6f1bb7ffe093c944d25af6caa`, image `sha256:faae0a736491f9cb33547d9204632f9b67a903966ceaf3bf2743d7d6c4f3fb96`

deV2 (`/var/www/html/bayarQR/` kecuali disebut lain):

- `paylist_fence.php` `c9c8487c397c73a15fdbd584d558c589cf5b51c7f4d5d84e2f3eb9897f6f0339`
- `run_bounded.php` `a992300f95aa8785af5de3dc865b63d774c7500d45feda23b9f084cc52f5b4a9`
- `effect_outbox.php` `2b0c69785b563c65847199520266ab99252c199dff891e2205aef1e13dd1b68c`
- `effect_worker.php` `82f8fee7c5ed373ee5af47b84b379c9688b814ac30b468b8575effca4e32e519`
- `alert_worker.php` `00131207d23997e9b7538f2bde5d8c621e217a5290de91499ed36bed9fbe7881`
- `qris_match.php` `1064c2b292bf89515c78d650810cbcdbc9d29fda02d3f9c043ffef3aa7b1281c`
- `qris_apply.php` `2786a2a9eb47130a74d5a717fd97e1171d653ad6df1507d89f0270a2fd7ec834`
- `notify.php` `6f6fc006320400956258cceb3ad4be3cdf1469dbc64cc62c6edaaa1335b744ce`
- `qris_rematch.php` `140aca7c279900479cf250b03836788433aac9eebd8a87992182f747748b20c3`
- `mikrotik_watchdog.php` `91dd3cfc8df1f72421efbb8bc6dab9c9853c20cc83e88d574edba35c0b4aee7a`
- `mikrotik_requeue.php` `7ac2d3b1270085e0216a99f23b18d2393dfa0f13fa677d2ec8ab944a47130e63`
- `finance/in.php` `93e3966b1de4a5df377ab1463c315f44046d8f59fe5aa248b67116f86af75f2a`
- host `/usr/local/bin/paylist-run-lib.sh` `83a5990ac80227517e46e5507b0eac66c0c7b81ebef546ca20fd6994dd4d92ab`
- host `paylist-staging-fence.sh` `6532918561f88e38105d6c284e91734afbfe4712513802d3d73841422c898bdc`, `paylist-staging-requeue.sh` `3edfa9b1f4224fe5c468f9c8efbd0bad65b2383b963f6ac90cfdf817899eae5c`
- container `deV2` ID `927b24aa931bae79b05d5d46b7274b73d940243f9052a2ab143708cb1eab41bc`, image `sha256:5670c236aa853639ff994fc3ba5a06149f435b2d99d4e8bda62df7a9eab28988`

Catatan drift di luar kode Paylist: `/usr/local/bin/paylist-dev2-cron.sh`
berubah dari `9bf36eab…` (probe awal) ke `e648d92e…` saat run dimulai,
karena pekerjaan paralel audit46 egress memasang gate cron. Kode
Paylist terpaku di atas tidak berubah selama run.

## Enqueue-only web, containment, DDL

- Enqueue-only: tidak ada flush inline di `paylist_rematch.php` /
  `notify.php` wg dan `notify.php` / `qris_rematch.php` deV2. Flush
  langsung di container utama ditolak kedua billing:
  `FENCE-REFUSED label=paylist_effect_flush` (wg) dan
  `FENCE-REFUSED label=qris_effect_flush` (deV2). Smoke root 302,
  notify GET 405, fence web 403, kedua billing.
- Containment job: rerun tersendiri 44/0 kedua billing (run1 gagal
  dipertahankan, lihat atas). Tidak ada sisa job container sesudah
  rerun; fence akhir absen pada rerun containment kedua billing.
- DDL fail-closed + pemulihan: drive migv3 warganet 95/0 (migrasi
  outbox v3 pada tabel uji + verify tabel live; baris `FAIL(must):`
  di log adalah negatif yang diharapkan, bukan `^FAIL`).
- **DDL live NOT RUN** (verify saja, skema sudah S3).
- **D-state NOT RUN**.

## Integritas state (awal = akhir)

- Log 918/919/920 tetap `logged` 3/3, `applied_at` NULL, hash
  `c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
  kedua billing, tanpa replay.
- Nonfixture per baris identik: wg klaim `[61,"115932722886"]`, root
  `paylist_spent_claims` n=61
  `f8729922390c3a088d69e71c345466ac3057551a810773626f4fe4a9b3306057`,
  quarantine 0, legacy ambiguity 0, PER-ROW-IDENTIK. deV2 spent 73,
  root `qris_spent_claims` n=73
  `8bbd15717aa54b5ad29541e6bf1b615392ce69e6ddf66f0bd7c96cf32f5b49b6`,
  quarantine 0, PER-ROW-IDENTIK.
- Effect outbox 0 dan prov 0 kedua billing di akhir; fixture bersih.
- Alert outbox wg berubah 32→34 selama jendela run (cron alert
  staging, bukan fixture); deV2 tetap 42, pending 0. Tidak diklaim
  identik untuk alert outbox wg.
- Pada cek terakhir ±11:55 WIB fence host deV2 sedang dipegang
  pekerjaan paralel lain (label=deploy generation=2713,
  intent `drive-a46-rollback`), bukan sisa regresi ini; fence wg
  absen. Tidak disentuh.

## NOT RUN (jujur)

Produksi, merge, pilot, capture, replay antrean lama, kirim live,
response-loss/D17, DDL live, dan D-state: **NOT RUN**. D19 tetap
owner-handled. Satu FAIL yang belum hijau: wg-manual-a41 61/1
menunggu env stub WA di definisi container/job staging oleh operator.
