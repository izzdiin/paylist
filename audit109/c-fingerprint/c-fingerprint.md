# Audit109-C — Fingerprint raw literal + behavioral 2 trigger callback

Tanggal: 20 Des 2026 09:02–09:41 WIB (run final `run5.log`).
Status tetap **NO-GO / RELEASE HOLD, release/checkout OFF**.
Menjawab re-audit audit108 `7878617790` butir fingerprint saja.
Produksi tidak disentuh. Staging live tidak dimutasi: hanya query
metadata `information_schema.TRIGGERS`, `SHOW CREATE TRIGGER`, dan
dump schema `--no-data --single-transaction` (read-only).
Klaim normalisasi lossy audit108 (`normalize-triggers.py`: strip
komentar, collapse whitespace, unescape backslash) **dibuang**
sebagai bukti semantik; tidak dipakai di leg ini.

Hasil final `run5.log` sha256
`2fb9b166417dec08778f05591663188e2cd5340eef31405c803015c2574965ed`:
**PASS=132 FAIL=0 NOT_RUN=0** (orchestrator 22/0 + remote
disposable 110/0; remote termasuk behavioral 44/0 + post-DDL 4/0).
Riwayat jujur di bawah; run1–run4 bukan bukti pass.

## Metode pin raw (tanpa normalisasi)

Query metadata yang sama persis di semua sisi (`raw-fp.sql`,
sha256 `62dbd184…`): per trigger `TRIGGER_NAME,
EVENT_MANIPULATION, ACTION_TIMING, EVENT_OBJECT_TABLE, DEFINER,
SQL_MODE, CHARACTER_SET_CLIENT, COLLATION_CONNECTION,
DATABASE_COLLATION, SHA2(ACTION_STATEMENT,256),
LENGTH(ACTION_STATEMENT)`, urut nama. Pasangannya
`raw-fp-full.sql` (`a9cfc863…`) mengganti hash/panjang dengan
`HEX(ACTION_STATEMENT)` literal penuh. Tidak ada strip komentar,
collapse whitespace, atau unescape di mana pun dalam perbandingan.

Pin staging sebelum dan sesudah seluruh leg, metode sama:

| Sisi | Summary (74 baris) | Full-HEX (74 baris) | Before vs after |
|---|---|---|---|
| WG `warganet_staging` 11.8.9-MariaDB-0+deb13u1, 96 tabel/74 trigger, definer `warganet_stg@172.%` ×74 | `4fe3f4d8f239602d6ca552e5aeb3b8892fa35ccd519d2c69020dde705945237b` | `eba935b05aba4e9273f3326a606c2318e5c9b7cdf63522beccbf06e4e4dbe9ff` | identik byte (`cmp` rc=0, meta juga identik) |
| deV2 `deV2` 11.4.14-MariaDB-ubu2404 (container `deV2-db-iso` stbjkt), 94 tabel/74 trigger, definer `dev2_stg@%` ×74 | `cf8f674a4a604f6cfffb82ebc3b309497a81831a0500b438ec2b67ff2b023b1f` | `ed41f1371e1c4e7653e6eb353a6a746b166660291efe884f61a81b365cb7c14c` | identik byte (`cmp` rc=0, meta juga identik) |

SQL_MODE kedua staging dan ke-74 trigger tiap billing:
`STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`;
charset client `utf8mb4`, collation connection
`utf8mb4_uca1400_ai_ci`; database collation WG
`utf8mb4_uca1400_ai_ci`, deV2 `utf8mb4_general_ci`.

## Disposable + DDL kandidat (pin rendered sebelum mutasi)

Host laptopgrt2, network `a109c-net` 172.44.0.0/16 (172.43
dipakai leg B, lihat run1). WG `mariadb:11.8.9` image
`sha256:10257c00055f…` digest `mariadb@sha256:e1d5495f4456…`,
versi efektif `11.8.9-MariaDB-ubu2404` (versi persis staging WG,
build beda `deb13u1`). deV2 `mariadb:11.4.14` image
`sha256:db5bdb1c703d…` digest `mariadb@sha256:a106fece95d9…`,
versi+build persis deV2 staging. Secret acak per run, tidak
dicetak. Definer placeholder nama/host literal staging
(`warganet_stg@172.%`, `dev2_stg@%`), ALL hanya skema
iso/clone/isoc, tanpa REQUIRE SSL di leg ini (bukan uji
principal/TLS).

Kandidat manifest `68f0ea0a…` cocok. Rendered DDL dipin
**sebelum mutasi disposable apa pun** dan diverifikasi ulang
sesaat sebelum apply:

| Berkas | Raw sha256 | Rendered iso sha256 |
|---|---|---|
| topup-ddl.sql | `56eb32a6a02d79d6e57c445cbf9f3fda7dc13a64c0ce2b65e33f540b1b7153d9` | sama (tanpa placeholder) |
| qris-release-ddl.sql | `e6d37f3f67e4bfdde5186ed06476e13ac19994703e6bbcba030c8a574077a487` | sama (tanpa placeholder) |
| marker_guard_trigger.sql | `43565a1b7d664bdb28697d60a86b09f838dcf6a988e948c672a44c1dc95f04d8` | WG `127fc887281de7d3daf7b843225a4dfdd05e1c074a21700d2cb17c2416ca0968`; deV2 `a8def64384c7ec5791cc5ab2af912a0f95b19e52d778f3ea27826bdd0ead2ecd` (skema iso a109c; staging apply wajib render+pin ulang nilai staging persis) |

Schema-only aktual: WG dump 173148 byte, INSERT 0, trigger 74;
deV2 dump 171779 byte, INSERT 0, trigger 74. Render import hanya
strip `AUTO_INCREMENT=` (WG 59 baris, deV2 56 baris; terbukti nol
baris TRIGGER berubah). Hash dump raw berubah tiap dump (header
tanggal); hash import rendered run5 WG `74be3413…`, deV2
`caefff57…`. Counts impor: WG 96 tabel/74 trigger/0 view/0
rutin; deV2 94/74/0/0.

## Hasil raw: beda persis 2 body, mekanismenya komentar klien

Import polos (metode audit108, klien mariadb default
`--skip-comments`):

- WG iso summary `326199971ea064b1e154dcfe1f0ab69ec1006eaf2b8ea69169c064d0a1819a32`,
  deV2 iso summary `9372e8ae8ec07b2c977c5a5bc8b2e42c110f4093b7812f5f07eb4400ef721ab8`.
- **72/74 trigger identik literal** tiap billing. Beda persis 2,
  field yang beda hanya `body_sha256,body_len`; nama/event/
  timing/tabel/definer/SQL_MODE/charset/collation sama:
  - `trg_a58_cb_upd` (UPDATE BEFORE, tabel callback):
    staging `100a7aaf8ba8e14908069d8e596817b828ae03712bf5124e0143a302378847e9`
    len 2673 → import
    `8438b0733f026e7707e5bbf6414461e76e7de6124a527a3b1e4f1e00031352ee`
    len 2290 (Δ383).
  - `trg_a71_cb_identity_ins` (INSERT BEFORE, tabel callback):
    staging `c7b76b003754547855cd2362989d97bd2ea8c0c28cd5e730fe6836f3d68aa20a`
    len 1517 → import
    `35aee8b6588a5384f8f45efa89a2e9202e153db5317c404bc4a7c21586c1f236`
    len 1024 (Δ493).
  Hash staging/import sama persis di kedua billing (body sama;
  tabel WG `paylist_callback_allocations`, deV2
  `qris_callback_allocations`).

Mekanisme terbukti, bukan ditebak:

- Berkas dump memuat komentar kedua trigger (`Audit71` hits=2
  tiap dump) dan backslash ganda sebelum `A[`/`z` (runs=[2]).
- Klien mariadb default `--skip-comments` membuang komentar
  body saat import via stdin. Import ulang berkas yang sama
  dengan `--comments` ke skema `a109c_*_isoc`: summary **identik
  byte dengan staging** (WG `4fe3f4d8…`, deV2 `cf8f674a…`,
  74/74 raw, nol beda) dan HEX 2 trigger callback identik
  literal dengan staging (`cmp` rc=0). Jadi metode pin raw yang
  benar untuk rekonstruksi skema: import `--comments`, atau
  terima persis 2 beda body ini bila import polos.
- Probe terpisah `probe-backslash.sh`/`probe.log`
  (`4c97e34c…`, MariaDB 11.8.9 disposable, trigger mini
  sekelas): body tersimpan staging = komentar utuh + backslash
  tunggal di `ACTION_STATEMENT` (diciptakan dari SQL berbackslash
  ganda + komentar terpreservasi). Dump merender komentar +
  backslash ganda. Import polos: komentar hilang, backslash
  tersimpan tetap tunggal, perilaku anchor sama. Import
  `--comments`: hash tersimpan identik original. Rekreasi dari
  `ACTION_STATEMENT` verbatim (backslash tunggal) **tidak**
  faithful: backslash terbuang saat simpan dan trigger menolak
  semua insert (run4). Rekreasi faithful = statement
  `SHOW CREATE TRIGGER` (backslash ganda) dieksekusi dengan
  `--comments`.

## Behavioral original vs import (2 trigger callback)

Clone per billing: tabel callback `LIKE` iso, hanya 2 trigger.
Original dari `SHOW CREATE TRIGGER` staging, import dari
`SHOW CREATE TRIGGER` iso polos; keduanya dirender dengan
kualifikasi skema clone saja (definer utuh), dipin sha256
sebelum eksekusi (8 berkas `PIN_RENDERED_CLONE` di run5.log),
dieksekusi `--comments` dengan sesi `sql_mode`/`character_set_client`/
`collation_connection` persis metadata trigger staging.
Verifikasi raw clone: orig == staging 2/2 persis, imp == iso
2/2 persis, orig-vs-imp beda persis 2 body (field lain sama) —
di kedua billing. Jadi yang dibandingkan benar-benar trigger
original melawan trigger hasil import, bukan dua salinan sama.

Matriks sintetis per billing, input identik orig vs imp,
outcome + pesan SIGNAL dibandingkan persis dan terhadap
ekspektasi: **18 kasus/billing = 36 perbandingan, semua sama**
(positif 5/billing, negatif 13/billing):

- INSERT `trg_a71_cb_identity_ins` (9): valid penuh OK; valid
  minimal NULL (merchant/id/auth NULL) OK; account spasi,
  `A1z!`, spasi depan ` A1z`, provider mulai digit, hash
  uppercase, authoritative spasi/`!`, merchant spasi/`!`
  semuanya REJECT `identity binding callback tidak valid…`.
  Kasus `A1z!`/spasi-depan adalah diskriminator anchor regex:
  lolos bila pola terbaca literal `A…z` tanpa anchor, ditolak
  di kedua sisi.
- UPDATE `trg_a58_cb_upd` (9, seed sintetis per kasus): bind
  authoritative+id_pelanggan valid dari NULL OK; bind
  authoritative `bad txn!`/`A1z!`/ke-`''` REJECT
  `authoritative_txn_id tidak valid…`; bind id_pelanggan
  `bad id!` REJECT `id_pelanggan tidak valid…`; mutasi account
  REJECT `field immutable binding callback…`; state
  pending→bound OK; settled ubah `amount_paid` REJECT
  `binding callback settled immutable`; bind authoritative dari
  `''` legacy ke valid OK.
- Direct iso skema penuh 74 trigger (4/billing): insert valid
  OK, insert `A1z!` REJECT, bind authoritative valid OK, mutasi
  provider REJECT immutable.
- Total behavioral pra-DDL **44/0 NOT_RUN 0**; spot pasca-DDL
  di iso penuh 2/billing (insert valid OK, `A1z!` REJECT)
  **4/0**.

Kesimpulan behavioral terbatas: pada 36 perbandingan targeted
ini, hilangnya komentar body saat import polos tidak mengubah
perilaku kedua trigger; anchor REGEXP `\A…\z` bekerja sama di
original dan import pada SQL_MODE staging.

## DDL kandidat melintasi 74 trigger asli

Apply di iso polos: topup WG, qris tuple deV2, marker guard
kedua billing. Counts sesudah: WG 96 tabel/76 trigger
(74+2 marker), deV2 96 tabel/76 trigger (94+2 tabel qris,
74+2 marker). Summary sesudah DDL WG
`7fd9345945f312b728a66c5c0d02a8991e98512090321affcf8f40600650649c`
(76 baris), deV2
`c44ef886f9d1b8dc9af87c00644ca39a08c89d3b0c77e15e7d3d04b787a1bcd1`
(76 baris). Ke-74 trigger asli (marker dikecualikan)
**identik raw sebelum vs sesudah DDL** tiap billing
(nama/event/timing/tabel/definer/body/SQL_MODE/charset/
collation), dan terhadap staging tetap 72 identik + persis
2 body callback yang sama. Marker terpasang definer
`root@172.%` di iso (staging apply: definer admin harus dipin
di plan).

Cleanup terverifikasi: container/network a109c sisa 0, berkas
schema/gen sisa 0, workdir laptopgrt2 dan temp stbjkt bersih,
staging WG/deV2 tetap Up dan pin raw before==after.

## Riwayat run jujur

- run1 (`1d031713…`) PASS=19 FAIL=3: subnet 172.43 tumpang
  tindih network leg B; cleanup remote ikut menghapus
  `wg-pin.sh` sehingga after-pin WG gagal di orchestrator
  (diverifikasi manual sesudahnya: staging identik, workdir
  bersih). Diperbaiki: subnet 172.44, cleanup mempertahankan
  script pin.
- run2 (`baacb3aa…`) PASS=72 FAIL=8: clone dari SHOW CREATE
  tanpa `--comments` menghasilkan salinan import (bukan
  original); behavioral crash bug seed U7; parse pesan SIGNAL
  salah. Akar masalah di harness, bukan kandidat.
- run3 (`cdf94d9b…`) INTERRUPTED: orchestrator SIGTERM
  (restart service VM) saat remote; output remote hilang,
  hasil remote NOT RUN/tidak diklaim. After-pin manual kedua
  staging identik, cleanup bersih.
- run4 (`374913ff…`) PASS=77 FAIL=29 NOT_RUN=18: clone
  original dari HEX `ACTION_STATEMENT` verbatim terbukti tidak
  faithful (backslash terbuang, tolak semua insert; lihat
  probe), clone import gagal render (pola grep rusak), probe
  dump regex rusak. Temuan mekanismenya dipakai run5.
- probe (`probe.log` `4c97e34c…`): varian backslash/komentar
  + dump/import mini, cleanup bersih.
- run5 (`2fb9b166…`) **PASS=132 FAIL=0 NOT_RUN=0** final.

## Residual / NOT RUN jujur

1. Bukan GO staging apply. Pin rendered/fingerprint di sini
   pin iso a109c (skema `a109c_*`, host `172.%`, server_id
   10901/10902, marker definer `root@172.%`). Staging apply
   wajib render+pin nilai staging persis, tentukan flag klien
   import (`--comments` bila pin raw dibandingkan), dan GO
   owner terpisah.
2. Staging apply aktual, produksi, pilot, capture/replay:
   **NOT RUN**, tidak disentuh.
3. Principal/TLS/provision/rotasi kredensial/wrapper:
   **NOT RUN** di leg ini (definer placeholder tanpa REQUIRE
   SSL, root disposable `172.%`).
4. Behavioral hanya 2 trigger callback, targeted 18
   kasus/billing + subset direct iso; 72 trigger lain tidak
   diuji behavioral di sini, alfabet REGEXP tidak exhaustif.
5. Pin raw cakupannya metadata trigger (field di atas) +
   counts tabel/view/rutin; fingerprint skema penuh
   (kolom/indeks/FK) tidak diulang di leg ini (bukti audit108
   non-trigger tetap scoped-nya sendiri).
6. WG build beda (`ubu2404` docker vs `deb13u1` host staging),
   versi persis 11.8.9. deV2 versi+build persis.
7. Clone behavioral hanya memuat 2 trigger di tabel `LIKE`;
   trigger fence/lainnya hanya tercakup subset direct iso
   (4+2 kasus/billing), bukan matriks penuh.

Artefak direktori ini: `c-fingerprint.md`, `run-a109c.sh`
(`ba1a0a1c…`), `run-a109c-remote.sh` (`7ba4f802…`),
`a109c-helpers.py` (`d53e53c3…`), `wg-pin.sh` (`75b77ec7…`),
`fetch-dev2.sh` (`0b31c249…`), `probe-backslash.sh`
(`51ef0966…`), `raw-fp.sql`, `raw-fp-full.sql`,
`run1.log`–`run5.log`, `probe.log`, `remote-output.log`
(salinan bagian remote run5, `c345fcc9…`).
