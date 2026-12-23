# Audit60 Pekerja D — Regresi kanonis beku + E2E terautentikasi + freeze final (staging saja)

**Tanggal:** 15 Desember 2026, 08:37–09:14 WIB. **Status: PARTIAL /
RELEASE HOLD.** Acuan: `a07-merge/review-7719329178.txt` (audit
independen audit59: verifikasi manifest/raw log regresi, residu
fixture append-only bertanda+terisolasi tanpa purge, D35 negatif,
D34/D17/notify NOT RUN tanpa bypass) dan
`a07-merge/review-7719960275.txt` (keputusan owner: prioritaskan
keamanan finansial, provenance Android, authenticated E2E, final
freeze/regresi; tanpa izin merge/produksi/pilot/capture/replay/
live; B14/CAPTURE/RELEASE HOLD). Staging saja: deV2 stbjkt
(container `deV2` :4600), warganet laptopgrt2 (container
`warganet-staging` :3110), SSH cloudflared kunci `muse_bridge`,
`UserKnownHostsFile` eksplisit, stdin `/dev/null`, skrip berkas.
Produksi tidak disentuh, tidak ada purge, tidak ada kirim live,
tidak ada secret di laporan ini. Log 918/919/920 kedua billing
lestari identik awal–akhir: `logged`, `amount=NULL`,
`applied_at=NULL`, hash agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`.
Alat + log: `audit60-d-work/`.

## 0. Menunggu worker lain (tidak tabrakan)

Probe awal 08:38 WIB: kandidat masih audit59 (warganet match
`4ed0e18e…`, deV2 match `79fcfe65…`), lock warganet bebas,
deV2 sibuk sesaat oleh cron watchdog, fence/intent tidak ada
yang menetap. Direktori `audit60-work`/`audit60-b-work`/
`audit60-c-work` baru dibuat 08:37–08:38 dan worker A/B/C
terlihat aktif patch/deploy/harness sampai laporan mereka
terbit (C `audit60-network-android.md` 08:42, B
`audit60-d36-fence.md` 08:46, A `audit60-p0.md` 08:51 WIB).
Regresi **tidak** dijalankan selama itu. Probe ulang 08:52 WIB:
hash kandidat cocok hash final pekerja A (warganet match
`cc9a85d3…`, callback `bf64ba97…`; deV2 match `3ae764de…`,
callback `79255f7d…`), fence/intent absen kedua host, lock
sibuk deV2 hanya pembuatan job cron watchdog sesaat. Suite
baru dijalankan sesudahnya, satu suite penuh per billing
berurutan, tanpa rerun sebagian.

## 1. Suite kanonis beku — manifest dan hasil persis

Suite salinan audit59 (`regresi-a60/`, **63 berkas**), assertion
tidak diubah. Perubahan dari audit59 hanya: label/path run
(`a59c`→`a60d`, audit59→audit60 di `run-*.sh`) dan pin
`SHA_MATCH` diperbarui ke kandidat final audit60 (warganet
`4ed0e18e…`→`cc9a85d3b0091fb72e82d52d0bd047e17f09da08f5d158e6c8180f6968584365`,
deV2 `79fcfe65…`→`3ae764deea9c45b46a4fa45c7fb153c9406fc9ca9a1bda2d4de1de092c8fbe0d`;
pin apply/effect_outbox/requeue/watchdog tidak berubah dan
cocok live). Manifest `suite-manifest.sha256` (63 baris)
sha256 `93067cf7c39927bae5766ec4c814638b13719371d6af0716601b28556bb5a2c5`;
arsip suite `regresi-a60.tgz` sha256
`7bafc173c741b42333372649ba41c7ad4c0ff80267f4ce95b7b885f1f4f05559`.
Hash kandidat awal run (`sha-awal-*.log` di raw log) sama
persis hash freeze akhir §4, jadi kandidat tidak bergerak
selama regresi. Intent deploy menahan cron staging selama
suite; fence/intent bersih sesudahnya, tidak ada sisa job
container, per-row nonfixture `PER-ROW-IDENTIK` kedua billing,
smoke root 302, notify GET 405, fence web 403, flush langsung
container utama `FENCE-REFUSED` kedua billing, tidak ada flush
inline di notify/rematch.

| Billing | Waktu WIB | Rincian | Hasil persis |
|---|---|---|---|
| warganet | 08:53:16–08:59:15 | d20 179, cross 97, x4c 132, mt 82, manual-a41 62, manual-a42 43, containment 44 | **639 PASS / 0 FAIL** |
| deV2 | 08:59:48–09:07:10 | d20 170, x4c 108, mt 100, manual-a41 70, manual-a42 11, containment 44 | **503 PASS / 0 FAIL** |

Raw log diambil kembali dari host (`logs-wg-a60.tgz`,
`logs-dev2-a60.tgz`, diekstrak `raw-wg/`/`raw-dev2/`) dan
dihitung ulang lokal per berkas: warganet 179+97+132+82+62+
43+44=639 PASS, 0 baris `^FAIL`; deV2 170+108+100+70+11+44=
503 PASS, 0 baris `^FAIL`. Log penuh: `logs/full-wg-a60.log`
(sha256 `8586e7d4…`), `logs/full-dev2-a60.log` (sha256
`08cd390c…`). **Tidak ada kegagalan pertama** — tidak ada FAIL
assertion, abort pin, atau run terputus pada audit60.
Antrean awal=akhir persis: warganet effect 0/alert 38
(alert_enabled 0, klaim nonfixture [45,"92420683496"]), deV2
effect 0/alert 42 pending 0 (alert_enabled 1, spent_total 60).

## 2. Residu fixture append-only bertanda, terisolasi, tanpa purge

Purge-orphan **tidak dijalankan** (log suite:
`purge-orphan TIDAK dijalankan audit60: provenance log+target-
hilang tidak cukup`). Fixture non-append-only bersih di dalam
suite (baris sisa fixture `payment=0 log=0 …` di raw log).
Residu append-only tercatat apa adanya, tidak dihapus:
`callback_allocations` tidak bertambah selama regresi
(warganet 59, deV2 79 — sama angka akhir harness pekerja A);
`allocation_generations` akhir freeze warganet 1025, deV2 717
(ledger generasi bertanda namespace fixture per-run di raw
log, mis. R732/R7D2/A36D20/X4C1N dengan pelanggan fixture
9999999xx dan amount khas fixture); `event_claims` warganet
55/deV2 73, `spent_amount_locks` warganet 304. Ini polusi
antrean staging terisolasi dari data nonfixture (per-row
nonfixture identik, 918/919/920 identik), bukan bukti
produksi; kebijakan retensi/pembersihan residu tetap
keputusan owner, bukan dilakukan pekerja ini.

## 3. D35 negatif, D34 unit, E2E notify, D17

- **D35 negatif 3/3 PASS kedua billing** (fungsi asli,
  antrean+config+918 utuh persis hash awal=akhir): warganet
  `enabled=0`, enqueue `paylist_ambiguous_alert` fixture
  999999060 tidak mengubah antrean 38 (failed 6, cancelled
  32, hash `a50e9f20…`), flush `disabled=1 sent=0`; deV2
  `enabled=1` pending 0, enqueue `qris_ambiguous_alert`
  NO-OP antrean 42 (sent 6, cancelled 24, failed 12, hash
  `29cb9a71…`), flush langsung ditolak `FENCE-REFUSED`.
  `alert_worker` tidak ada di cron.d kedua host (cron yang
  ada hanya watchdog + effect-worker). Tanpa kirim.
- **D34 unit PASS**: laptopgrt2 user warganet, direktori
  terisolasi `paylist-a53-test`, `EvidenceHold.kt` sha256
  `8650c7a80209e1caeb82a5c2693ba5068f4bc193fa12055c1f5143b1f2423b35`
  (sama audit53/58/59): **tests=43 skipped=0 failures=0
  errors=0**, BUILD SUCCESSFUL 3m44s. Uji perangkat/UI
  **NOT RUN di pekerja D** (cakupan tugas ini unit saja;
  instal APK ZTE ditangani pekerja C dan BLOCKED perangkat
  tidak terhubung menurut `audit60-network-android.md`).
- **E2E notify terautentikasi: NOT RUN / terbuka.** Negatif
  terukur kedua billing: GET 405 `method_not_allowed`,
  POST `{}` tanpa secret 401 `unauthorized`, root 302.
  Login HTTP kredensial uji + notify ber-secret tidak
  dijalankan: tidak ada kredensial/secret uji terisolasi
  yang tersedia untuk pekerja ini, dan secret tidak ditebak
  atau di-bypass. Jalur manual terautentikasi sesi di dalam
  suite mt/manual PASS, itu bukan bukti E2E notify HTTP.
- **D17 response-loss: NOT RUN / terbuka** (tanpa
  replay/live, sesuai keputusan owner).

## 4. Freeze kandidat final (09:09–09:10 WIB, read-only)

Probe freeze sesudah regresi+D35 (`logs/freeze-wg.log` sha256
`06446c40…`, `logs/freeze-dev2.log` sha256 `f8028e29…`,
`logs/freeze-extra-*.log`). Fence/intent absen, tidak ada job
container saat probe extra; lock deV2 sibuk sesaat oleh cron
pada probe pertama dan fence host sesaat ada 09:09 lalu absen
09:10 — pola cron staging normal, bukan run worker lain.

**Container/image/network**

| | warganet | deV2 |
|---|---|---|
| Container id | `042a49af4abfe4de2b6a2f926d5b52f3ec745881ce1f8bd4c84e555f4198c050` | `927b24aa931bae79b05d5d46b7274b73d940243f9052a2ab143708cb1eab41bc` |
| Image | `sha256:faae0a736491f9cb33547d9204632f9b67a903966ceaf3bf2743d7d6c4f3fb96` | `sha256:5670c236aa853639ff994fc3ba5a06149f435b2d99d4e8bda62df7a9eab28988` |
| Restart | unless-stopped | no |
| Network/IP | staging-net 172.21.0.2 | html_default 172.20.0.4; db-iso `0d16dfd89ef7…` image `sha256:8ed1c0b6…` 172.20.0.5 |

Network 172.30.0.0/24 **tidak** terpasang di freeze ini
(daftar network deV2: bridge, docker_gwbridge, host,
html_default, ingress, none, wa-netter_default; laptopgrt2:
bridge, host, none, staging-net) — migrasi network nyata
NOT RUN, sesuai laporan pekerja C.

**SHA berkas kandidat (sha256 penuh di log freeze)**

- warganet: match `cc9a85d3…`, apply `ecd31564…`, callback
  `bf64ba97…`, cb_retry_worker `f639c081…`, notify
  `5fa5302d…`, rematch `875d85fb…`, fence `c9c8487c…`,
  effect_outbox `28b3b36f…`, effect_worker `17619aea…`,
  alert_worker `08b8ffa9…`, watchdog `bdee908e…`, requeue
  `6f4b696c…`, worker_supervisor `a4c57efa…`,
  payment/kode_unik_alloc `de17092b…`, payment/status-handler
  `a13bb7cb…`, payment/checkout `9dc7d8ed…`,
  finance/manual_in `0a9990b7…`.
- deV2: match `3ae764de…`, apply `115790f9…`, callback
  `79255f7d…`, cb_retry_worker `745d5e43…`, notify
  `447d681a…`, rematch `140aca7c…`, fence `c9c8487c…`,
  effect_outbox `c20dcb01…`, effect_worker `82f8fee7…`,
  alert_worker `00131207…`, watchdog `91dd3cfc…`, requeue
  `7ac2d3b1…`, run_bounded `0f454c9a…`,
  payment/status-handler `4ab13984…`, bayar.php `fc19163f…`,
  member/payment.php `6575817d…`, finance/in.php `93e3966b…`.
  (`payment/kode_unik_alloc.php` tidak ada di deV2.)
- Host worker: `paylist-run-lib.sh` `4684eca4…` kedua host;
  `paylist-wg-cron.sh` `84a916fc…`, `paylist-dev2-cron.sh`
  `e648d92e…`, `paylist-staging-fence.sh` `65329185…` kedua
  host. Cron: watchdog + effect-worker; alert_worker tidak
  di cron.d.

**Skema/config/firewall**

- DB warganet `warganet_staging` MariaDB 11.8.9, 95 tabel /
  785 kolom, hash skema (tabel+kolom+tipe+key)
  `05598933ec865f74656eee0db0c9b3ab9c31034e3f9804e78b8a9e2177d9feca`;
  73 trigger hash `0e2bfefe…`. DB deV2 `deV2` MariaDB
  11.4.14, 93 tabel / 783 kolom, hash skema
  `b8ce80d29bd614d62be9f240e3de8f610b2c67560890c66068b15d6e710594e4`;
  73 trigger hash `56ea83e9…`. Tabel retry queue audit60 ada
  kedua billing, baris 0/0. Hitungan baris semua tabel
  paylist/qris di log freeze.
- Writer fence: min_writer_version **1** kedua billing
  (epoch warganet 3, deV2 2) — aktivasi min=2 NOT RUN.
  Alert config: warganet enabled 0, deV2 enabled 1 (pending
  0). Env `PAYLIST_MIDTRANS_STATUS_API_BASE` dan
  `PAYLIST_MIDTRANS_STATUS_API_KEY` **UNSET** kedua billing
  (probe boolean terpasang=0, nilai tidak dibaca) — sandbox
  nyata NOT RUN, fail-closed karantina+retry menurut
  pekerja A. Grep `B14|CAPTURE_TO_ROOM_READY` di direktori
  paylist/bayarQR tidak menemukan baris; B14/CAPTURE tetap
  false menurut status bundle, bukan diaktifkan di sini.
- Firewall: stbjkt iptables FORWARD 29 aturan, hash seluruh
  `iptables -S` `ff1d6686a45c007aabf835f56f6035366f22e979a03c89920ffff185b9283aeb`,
  `dev2-egress-prearm.service` active, timer
  `dev2-egress-reconcile` aktif (tiap menit). laptopgrt2
  FORWARD 12 aturan, hash
  `a29d0dfe5a60487e3cb2247b07bcbc466d6d28872e8d511c32dab4de9ffc0e43`.
- 918/919/920 freeze: identik, hash agregat `c4134a04…`
  kedua billing; hash semua kolom warganet `d06e75de…`,
  deV2 `2a87e48a…`. Smoke root 302, notify GET 405 kedua
  billing pada probe freeze.

## 5. NOT RUN / residual / keputusan owner

- **NOT RUN:** E2E notify/login terautentikasi (kredensial
  uji terisolasi tidak tersedia), D17, D34 perangkat/UI di
  pekerja D, sandbox Midtrans nyata (env UNSET), migrasi
  network 172.30 nyata, aktivasi fence min=2, containment B
  produksi, merge/pilot/capture/deploy produksi/replay/
  kirim live. D19 owner. B14/CAPTURE false.
- **FAIL:** tidak ada FAIL baru di pekerja D. FAIL lama yang
  dipertahankan pekerja lain (provenance 158 klaim,
  identitas HTTP sink live, rehearsal internal-network
  bocor 2/11, instal D34 BLOCKED) tidak ditutup laporan ini.
- Keputusan owner yang masih dibutuhkan untuk menutup
  butir D: kredensial/secret uji terisolasi untuk E2E
  notify, keputusan D17, kebijakan residu fixture
  append-only staging, GO/NO-GO. Status tetap **PARTIAL /
  RELEASE HOLD**; laporan ini bukan izin merge, pilot,
  capture, atau deploy produksi.
