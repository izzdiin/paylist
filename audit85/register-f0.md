# Audit85 — Register Fase 0 kumulatif jendela Warganet 18 Des 2026

**Disusun:** 17 Desember 2026 ±23:47–23:52 WIB, read-only + dokumen
saja. **Tanpa mutasi produksi, tanpa jeda cron/rute, tanpa patch.**
**Jendela:** Warganet Jumat **18 Des 05:00–06:00 WIB**, Fase 0
**03:30–04:00**; v2New 19 Des 02:00–03:30 hanya sesudah Warganet
terverifikasi PASS + gerbangnya sendiri. Keputusan owner PR #8
`7811695293` / PR #7 `7811696486`; re-audit independen Audit84
PR #8 `7813286930` (identik PR #7 `7813288213`); Audit84 head
`479ba77029a435ce5a0c80e0da13e3f7e265ed20`. Checklist dasar
`audit75-checklist.md` + klarifikasi `audit76.md` — jam lama
(21:00/21:45/22:25/22:30, tick 00:07) **usang**, tidak dipakai
diam-diam (re-audit Audit83 `7809491760`/`7809489160`).

## Verdict Fase 0 (per penyusunan register ini)

**NO-GO / HOLD.** Satu FAIL/UNKNOWN gerbang wajib = jendela tidak
dibuka, cron/rute tidak dijeda, tanpa reschedule otomatis (owner
butir 5). Register ini bukan GO owner, bukan izin
merge/release/deploy/pilot/capture/replay/kirim live/charge.
Pemblokir utama saat ini: serialisasi pelepasan lintas DB +
bypass web belum tertutup (C4 kritis), rute/device aktual
UNKNOWN, jeda legacy eksternal belum terbukti (marker kandidat
ABSENT di produksi), restore drill aktual NOT RUN, operator
bernama belum ditetapkan, topup manual di luar tree belum
terlindungi/dinonaktifkan, kapasitas waktu F1 belum terbukti.

Status: **PASS** = bukti persis ada; **FAIL** = terbukti belum
memenuhi; **NOT RUN** = belum dijalankan; **UNKNOWN** = keadaan
aktual tidak diketahui. PASS staging tidak pernah ditulis PASS
produksi.

## A. Paket kandidat + re-audit

| # | Gerbang | Status | Bukti |
|---|---|---|---|
| A1 | Manifest final Audit84 32 berkas | PASS (staging) | `c13c340ade8b2b62022c3191dba4e327ab6749bad1c80e13205df6683ffce882`, `sha256sum -c` 32/32 sebelum harness |
| A2 | Diff vs Audit83 | PASS (staging) | `audit84-patch.diff` `de7f317240d059f01be07f5e913365142f68c50801b35b95973be955b9a8daf8` |
| A3 | Harness gabungan C1–C5 | PASS (staging) | 67+78+48+39=**232/0**, log `95ee9ca01a89cb25f5b000886a09dd751bfe015189d48d1229a50af86d8537c0`; re-audit menerima di level laporan, bukan eksekusi independen |
| A4 | C1 no-rebind / C2 ack duplikat persis / C3 tuple atomik | PASS provisional (staging) | Diterima sementara re-audit `7813286930`; tanpa regresi luas ulang selama tidak ada drift |
| A5 | Unknown DB commit-ack sesudah reservasi/settlement | **NOT RUN** | HTTP response-loss ≠ unknown-commit; pelepasan terdampak tetap nonaktif bila hasil tak bisa direkonsiliasi aman |
| A6 | C4 serialisasi cek→commit lintas DB | **FAIL** | `flock` hanya melindungi append JSONL; C45-3c–3e/4a–4b sekuensial, bukan pelepasan bersaing bersamaan kedua DB. Wajib: satu jalur pelepasan eksklusif terotorisasi membentang cek s.d. settlement/rekonsiliasi definitif + uji simultan receipt sama kedua DB, kredit kedua nol |
| A7 | Bypass pelepasan web own-billing | **FAIL** | Web tidak memeriksa DB lain di kode; wajib nonaktifkan untuk akun terekspos lintas billing (atau semua pelepasan manual QRIS) sampai aman; SOP saja belum terbukti bisa ditegakkan |
| A8 | Identitas DB checker + akses RO remote | **FAIL** | Checker menerima skema dari pemanggil, koneksi mysqli sama, iso satu server ≠ bukti produksi; wajib pin identitas DB otoritatif + RO remote read-only. Kredensial/transport lintas host belum diprovisikan |
| A9 | Audit JSONL durabel | **FAIL** | Path dari pemanggil; fopen/flock/fflush bukan bukti di luar webroot/fsync; wajib path tetap tepercaya terbatas + audit durabel terverifikasi sebelum kredit |
| A10 | Handoff event tertahan lintas billing | **FAIL** | C45-4a POST event sintetis terpisah ke v2, bukan handoff event tertahan aktual tanpa replay; wajib rekonsiliasi receipt di billing benar + tautan/penutupan durabel hold asal, tanpa replay live |
| A11 | Registry bersama lintas DB | DEFERRED (owner butir 3) | Bukan izin kredit ganda; wajib sebelum settlement lintas billing otomatis tanpa review operator. Jangan bangun sekarang |
| A12 | Provider = atestasi operator | Residual | Bukan autentikasi provider; bukti provider independen tetap wajib per pelepasan |

## B. Rute, device, jeda legacy (ingress)

| # | Gerbang | Status | Bukti |
|---|---|---|---|
| B1 | Rute pertama aktual + urutan fallback g57/ZTE/Aquos | **UNKNOWN** | Inventaris berkas server tidak membuktikan rute; `actual_route_proven` selalu false |
| B2 | APK terpasang + antrean pending tiap device | **NOT RUN / UNKNOWN** | Inventaris device aktual belum dijalankan |
| B3 | Tree/rute v2New aktual kandidat | **UNKNOWN / NOT RUN** | Produksi berbentuk `bayarQR/`, bukan tree kandidat `paylist/`; paritas kandidat v2New belum terbukti |
| B4 | `LEGACY_PAUSE` di produksi | **FAIL (absent)** | Verifikasi segar 23:47 WIB: marker `paylist/LEGACY_PAUSE`, `paylist/C2_FENCE`, `bayarQR/LEGACY_PAUSE`, `bayarQR/C2_FENCE` ABSENT kedua billing. Marker hanya ada di kandidat — tidak bisa diandalkan sebelum port / sesudah rollback |
| B5 | Jeda rute eksternal durabel semua jalur penerima | **NOT RUN** | Wajib terbukti sebelum mutasi: antrean lestari, legacy tidak apply, tanpa hapus rute/kehilangan antrean; pulihkan hanya endpoint aman. Urutan owner: jeda hanya sesudah endpoint penerima aman terverifikasi |
| B6 | Rollback dengan ingress tetap dijeda | **UNKNOWN** | Notify audit80 tanpa route-hold/jeda: ingress baru sesudah rollback tidak aman (first-delivery legacy); antrean tidak di-replay, jangan buka legacy rentan |

## C. Baseline produksi segar (read-only 17 Des 23:47 WIB)

SSH tunnel cloudflared, kunci `muse_bridge`,
`UserKnownHostsFile` eksplisit; laptopgrt root
(`warganet-AOHAPPY`), stbjkt root (`warganet`). Hanya
hash/df/env-flag/SELECT agregat; tanpa secret tercetak.

| # | Gerbang | Status | Bukti segar |
|---|---|---|---|
| C1 | Hash baseline audit80 Warganet | PASS | notify `6e4682a853098f232309e1759f2be409fbf2dd77e763d79bf9476fdfe2eacebf`, containment_b `b73d71ff2a91072a7fb3ab01de4a3a2d87675853d0200372f16c30eb0d714dc5`, containment_release `9ec43cdf707edff983cef3a7c1602ddb02af688b6450c9fb8062e2fa78237d9a`, paylist_apply `90a9f75d595a413466f195f2482e243e33828f862769ea0013e92d960b0a623f`, checkout `ed539964…`, payment/index `2ab145ad…`, status-handler `bce5d809…`, finance/in `10206f0c…`, cust/in `0378f382…`, bayar+midtrans `706c14f3…`, history_proforma `b8825208…`, kode_unik_alloc `a4a870bf…` = 12/12 manifest rollback WG `248a2922e74c2900c8218d568fa65348c412e07ef4aec9517f771e2c1920025d`; guard kandidat ABSENT |
| C2 | Hash baseline audit80 v2New | PASS | bayarQR/notify `7569ac53d0f440e20f6711cf1dd5a2a7c07ae3c556ddda762d5873ae23b0813f`, qris_match `e49690901a2c892e49d063fcc0ab35b7cc054624fe41013ad1d0e5f17a552a8e`, containment_b `c87912cbc2b246bf758ff6c2e24fb3a71a61edddf0dd4e83977942163869013e`, containment_release `df559a95…`, qris_apply `d3dd6098…`, payment/index `797000d3…`, finance/in `99e45145…`, cust/in `bf92674e…` = manifest rollback v2New `e110869b16da02b10c6f39b3e253138d7068a4e9cd93adff45d51018868063d3`; guard ABSENT |
| C3 | Containment B ON | PASS (hash) | Berkas containment kedua billing = baseline audit62/80 persis (hardcoded); caller web/CLI/cron tidak diuji runtime malam ini |
| C4 | Checkout Midtrans OFF | PASS (env) | Tidak ada env flag checkout/enabled di container `warganet` maupun `v2New` (UNSET = OFF, konsisten audit79) |
| C5 | `min_writer_version=1` | **UNKNOWN produksi** | Seed staging/fence pra-DDL; tabel fence belum ada produksi (tabel WG 39, trigger 0; v2 41, trigger 0). Verifikasi seed wajib Fase 2 sesudah DDL |
| C6 | B14/CAPTURE false, D35 OFF, Tripay deferred, D19 owner | PASS tercatat | Tidak diverifikasi runtime segar malam ini; lestari per Audit84/owner |
| C7 | Log 918/919/920 | PASS segar | Kedua billing: 3 baris, `logged`, amount NULL, applied_at NULL (WG `paylist_log`, v2 `qris_notif_log`) |
| C8 | Matched-unapplied / ambiguous | PASS segar | 0 / 0 kedua billing |
| C9 | Disk laptopgrt `/` | PASS | Tersedia **424.556.318.720 B** (9% terpakai) |
| C10 | Disk stbjkt `/` | PASS bersyarat | Tersedia **2.694.266.880 B** (83%); rumus §4 checklist (dump+klon+temp ALTER+indeks/temp/undo/binlog per filesystem + margin ≥1 GiB) wajib dihitung ulang hari-H v2New, tanpa hapus backup |
| C11 | DDL belum jalan | PASS segar | WG tabel 39 trigger 0; v2 tabel 41 trigger 0 |

## D. Kohort, allowlist, registrasi

| # | Gerbang | Status | Bukti |
|---|---|---|---|
| D1 | Kohort `__default__` 49 ID | PASS segar | 49 = 35 NULL + 14 kosong (definisi owner), sama audit73/81; delta per ID 0 per audit81, enumerasi ulang agregat malam ini cocok |
| D2 | 36 yatim + 2 nonpositif | PASS tercatat | Tidak pernah auto-allocate/settle; snapshot hanya enumerasi ID eksplisit di jendela, tanpa backfill label |
| D3 | Eligible berkode | PASS segar | WG 4 UNPAID berkode; v2New 7 berkode — sama audit81; manual-lunas-eligible 0 kedua scope (audit81) |
| D4 | Grup duplikat eligible / ambigu kredit nol | PASS tercatat | Grup eligible 0 (audit81); hitungan segar hari-H tetap wajib F0 |
| D5 | Allowlist BANGKA produksi | **NOT RUN** | `REGISTRASI_PUBLIK_ROUTER=BANGKA` belum terpasang (= fail-closed); pasang Fase 3 v2New, render tepat BANGKA + 8 paket, Promo 50Mbps 169000 server-side, POST router lain/`__default__` ditolak. Gerbang hari-H v2New, bukan WG |
| D6 | Browser registrasi / race registrasi-vs-add_cust | **NOT RUN** | Residual Audit84; wajib tertutup atau registrasi terdampak dinonaktifkan sebelum v2New |
| D7 | Provenans kohort | PASS tercatat | Audit81 delta 0; kolom snapshot merchant produksi masih 0 pra-DDL |

## E. Deny / exporter

| # | Gerbang | Status | Bukti |
|---|---|---|---|
| E1 | Exporter legacy RO ter-stage nonaktif | PASS tercatat | Audit78: 20/0, superset EXPIRED diratifikasi owner (`audit76-ratifikasi.md`), tanpa mutasi EXPIRED; akun RO/kunci produksi belum dibuat (benar: hanya di jendela) |
| E2 | Cron deny produksi | **NOT RUN (belum aktif)** | laptopgrt `/etc/cron.d/` tanpa entri deny (segar); stbjkt ada `paylist-deny-refresh` = staging deV2, wajib diparkir eksplisit Fase 3 + cabut forced-command staging |
| E3 | Dua generasi deny segar manual di jendela | **NOT RUN** | Bukti meta DB generation +1 tepat, epoch naik, count/digest/FRESH, HMAC per arah, identitas sumber persis, grant RO scope host persis; gagal sumber = fail-closed, tanpa retry buta |
| E4 | Tick deny terjadwal pertama pasca-WG | **UNKNOWN** | Tick 00:07 usang (jadwal bergeser 05:00); jam tick pertama yang sah sesudah instalasi WG belum ditetapkan — wajib ditetapkan + pending closure (rc=0, generation +1, epoch naik, FRESH) sebelum F0 v2New |
| E5 | Kunci/HMAC/akun RO produksi segar | **NOT RUN** | Hanya dibuat di jendela; kunci staging tidak dipakai produksi |

## F. Backup, restore drill, sync, rollback

| # | Gerbang | Status | Bukti |
|---|---|---|---|
| F1 | Restore drill terisolasi aktual | **NOT RUN** | Feasibilitas PASS audit81 (instans socket/datadir sendiri, skip-networking, DB drill beda, disk 424,5 GB); aktual wajib PASS Fase 1 sebelum mutasi. Backup harian ≠ bukti restore |
| F2 | Dump final pasca-quiescence | **NOT RUN** | Fase 1B di jendela: 700/600 luar webroot, SHA256+ukuran, `gzip -t` PASS |
| F3 | Jeda backup 04:30 | **NOT RUN (terjadwal)** | Owner konfirmasi jeda backup 04:30 hanya urutan aman, pulihkan sesudah jendela/pembatalan. Urutan wajib: F0 PASS dulu → jeda entri persis (backup berkas cron dulu, catat jam/mode/owner/hash) → verifikasi tidak ada proses backup/sync berjalan → drill/quiescence → pulihkan persis walau NO-GO/abort, verifikasi run berikutnya/pending closure. Entri persis host backup 04:30 belum diverifikasi ulang malam ini |
| F4 | Jeda sync `*/30` laptopgrt2 | **UNKNOWN malam ini** | Entri tercatat audit75: `/etc/cron.d/laptopgrt2-sync` di laptopgrt2 (tujuan standby), arah laptopgrt→laptopgrt2. Tidak diprobe malam ini (di luar cakupan SSH register); wajib verifikasi ulang isi/hash skrip/sync terakhir sah di F0. Jeda hanya sesudah F0 PASS; pulihkan walau NO-GO |
| F5 | Paritas standby | **NOT RUN** | Sync pertama pasca-DDL diharapkan 70 tabel (39+31) — hitungan saja bukan paritas; definisi tabel/kolom/indeks/trigger + kompatibilitas restore wajib; laptopgrt2 bukan failover sebelum terbukti |
| F6 | Manifest rollback audit80 | PASS (dokumen) | WG `248a2922…` (12 hash + 20 ABSENT), v2New `e110869b…`; hash segar C1/C2 cocok |
| F7 | Uji rollback rantai penuh | **NOT RUN** | Uji iso hanya swap notify+containment (2 berkas), bukan rantai rollback penuh; wajib verifikasi baseline pra-port aktual, semua jalur terdampak, ingress dijeda selama rollback, paritas standby |
| F8 | Backup `.bak` luar webroot sebelum timpa | **NOT RUN** | Fase 3; mode/owner diverifikasi sesudah, bukan hanya `php -l` |

## G. Operator, topup, migrator, kapasitas

| # | Gerbang | Status | Bukti |
|---|---|---|---|
| G1 | Operator bernama + cadangan bernama otoritas tunggal | **FAIL (pending owner)** | Belum ditetapkan; saling eksklusif, review ≤24 jam, backlog terlihat. Tanpa nama = pelepasan lintas billing nonaktif |
| G2 | Topup manual saldo di luar tree | **FAIL** | Snapshot already-paid berbasis `pemasukan`; penyesuaian saldo manual di luar tree tidak tercakup. Wajib perlindungan setara atau nonaktifkan pelepasan terdampak |
| G3 | Migrator WG | PASS tercatat | Audit78 rerun PASS, audit79 rotasi PASS 07:18 WIB (password lama ditolak), grant 2 baris sempit; salinan CNF tercabut terhapus terverifikasi 22:54 WIB (Audit84), CNF aktif 600. Kredensial dipakai jendela lalu dicabut; backup/recovery dipertahankan |
| G4 | Hash DDL final + verify SQL 74 trigger | **NOT RUN malam ini** | Checklist mencatat DDL WG `f3556454…`/v2New `142007f6…` (terpotong); hash penuh persis wajib diverifikasi F0, berkas dilandingkan = berkas teruji |
| G5 | Anggaran disk per filesystem + durasi fase | **NOT RUN** | Rumus checklist §4 + durasi DDL/port/rollback terukur + cadangan recovery wajib muat jendela 60 menit; ALTER tak terbatas tidak dekat hard stop |
| G6 | Kapasitas F1 04:00–05:00 | **UNKNOWN** | Sesudah F0 ≤04:00: jeda rute eksternal + jeda sync + jeda backup 04:30 + restore drill aktual + quiescence/dump final sebelum mutasi 05:00 — belum ada jadwal menit-per-menit terkonfirmasi owner/auditor; jangan pakai deadline lama 21:45/22:25 |
| G7 | GO owner jendela | **Belum ada** | Persetujuan owner `7811695293` bersyarat port final, bukan eksekusi sekarang; GO terpisah wajib sesudah semua gerbang PASS |
| G8 | Callback Midtrans uji | **NOT RUN** | Tidak diubah (hash manifest sama Audit83); checkout tetap OFF |

## Urutan F0/F1 yang mengikat (18 Des)

1. **03:30–04:00 Fase 0 read-only.** Semua butir A–G dinilai ulang
   segar. Satu FAIL/UNKNOWN wajib / lewat 04:00 belum PASS =
   **jendela tidak dibuka, cron/rute/backup tidak dijeda**, tanpa
   reschedule otomatis.
2. **Fase 1 hanya sesudah F0 PASS:** jeda rute eksternal durabel
   (B5) + jeda sync persis (F4) + **jeda backup 04:30** (F3)
   urutan aman, lalu restore drill aktual PASS (F1),
   quiescence + dump final (F2). Drill/gate FAIL = tanpa mutasi,
   pulihkan cron/backup/sync persis, antrean lestari.
3. **05:00–06:00 jendela** hanya bila F1 PASS + GO owner (G7):
   DDL checkpoint → verify 74 trigger/seed min=1 → smoke kode
   lama → port manifest persis → deny dua generasi → smoke SAPI
   nyata → verifikasi pasca. DDL parsial bukan checkpoint
   kompatibel otomatis. Hard stop mutasi baru wajib ditetapkan
   sebelum F0 (belum tercatat untuk jadwal baru — UNKNOWN).
4. **Penutupan:** pulihkan sync/backup/cron, verifikasi run
   berikutnya atau pending closure tercatat (sync paritas F5,
   tick deny E4, backup berikutnya); antrean tertahan
   diselesaikan operator ≤24 jam, tidak di-replay otomatis.
5. **v2New 19 Des** hanya sesudah WG terverifikasi PASS +
   paritas standby + closure tick deny + gerbang sendiri
   (allowlist BANGKA D5, browser/race D6, drill sendiri).

## Kesimpulan

**Fase 0 per register ini: NO-GO.** Baseline produksi bersih dan
cocok audit80, kohort 49 utuh, containment ON, checkout OFF,
918/919/920 lestari — tetapi gerbang kritis re-audit `7813286930`
(A6–A10, B1–B6, F1, G1–G2) belum tertutup. Prioritas auditor:
jeda rute eksternal terbukti, restore drill aktual, dan
penonaktifan/serialisasi pelepasan yang bisa ditegakkan.
Produksi tidak dimutasi dari register ini.
