# Audit95-D — gabungan final MariaDB dua billing (staging iso)

Status: **PASS gabungan run3 (rerun trigger baru) — MariaDB
iso 55 PASS / 0 FAIL (runner 19/0 + harness 36/0, rc=0,
19 Des 2026 06:54–06:56 WIB laptopgrt2) dengan trigger
marker audit95-C `53033a6c…e0c5` (BINARY byte equality);
keseluruhan Paylist tetap NO-GO/HOLD, RELEASE HOLD/OFF.**
Bukan GO/merge/deploy/jendela/pilot. Produksi, deV2 live,
device tidak disentuh; nol pembayaran/dispatch nyata,
cron/rute/backup tidak dijeda. Menjawab re-audit audit94
PR #8 `7848469312` komponen D saja: satu uji gabungan
MariaDB dua billing terarah dengan trigger audit95-C +
principal audit94 + authority/sink baru. Run2 sebelumnya
PASS 55/0 yang sama memakai trigger audit94 `bc272617…`;
run3 menutup residual rerun sesudah komponen C mengubah
trigger. Backup dan ingress **tidak** dipaksa satu proses
di sini (komponen terpisah audit95); suite historis tak
terkait tidak diulang.

## Komposisi terpin (satu topologi, satu run)

Basis harness/topologi gabungan audit93 (47/0), dibangun
reproduksibel oleh `gabungan/build-gabungan95.py`, dengan
penggantian persis:

- authority kedua tree audit94 identik
  `c88fd4d13cc4…72148` (pin provisi bootstrap→established);
- sink audit94 `e27e9963…a3f20a` di host iso
  `172.30.0.1:18795`, config pin
  `provisioning{bootstrap_genesis, prov-a95-gabungan-01,
  authority+genesis persis}`; genesis tercheckpoint lewat
  `--checkpoint-recover` saat `release_enabled=false`
  (pushed1), marker established persisten `0600` terverifikasi
  runner, config authority lalu dibalik `established` sebelum
  enable di dalam iso saja;
- trigger marker audit95-C `53033a6c…e0c5` (run3; run2:
  audit94 `bc272617…f7b5`) + principal notify audit94
  `d03def75…f977` **diterapkan literal** di kedua DB
  (sed placeholder schema/host/password/writer/matched_id
  saja; hash diverifikasi runner sebelum run). Pool web umum
  tidak dibuat: `db_config` kedua container = principal
  notify per billing (TLS verify CA), writer unik per billing
  `a95g_writer_wg/v2` REQUIRE SSL;
- tree lain audit93 terpin: WG `paylist_apply.php`
  `23e5c561…076` (UNKNOWN tri-state), bayarQR `qris_apply.php`
  `2ba49937…5b8e7`, containment kedua tree, helper
  poin/kontak terpin hash (sama audit93).

Topologi: network `a95g-net` 172.30.0.0/16 laptopgrt2, 2 DB
MariaDB 10.11.14 TLS iso (wg .98 server_id 9501 skema staging
schema-only, v2 .99 server_id 9502 skema deV2 + DDL tuple;
data sintetis harness), executor .100 kedua tree + authority,
non-executor .101 bayarQR tanpa provisi, web uid1002/gid1006
disjoint operator 1000/backup 1001/grup authority 1005.
Secret acak per run; cleanup container/network/secret sisa 0
terverifikasi runner. Runner di laptopgrt2:
`/root/audit95-gabungan-work/`.

## Run1 FAIL harness (dicatat apa adanya)

Run1 (`gabungan-run1.log` `e008b5d6…`, runner 19/0, 46 baris
PASS sebelum fatal, rc=255): harness fatal di D2 saat
menyisipkan marker legacy sintetis lewat admin —
`mysqli_sql_exception: marker handoff hanya writer otoritas
(audit94)`. Itu trigger audit94 bekerja benar (admin bukan
writer); cacat harness, bukan artefak. Perbaikan minimal:
insert legacy D2/D3 lewat koneksi writer otoritas (pola iso
checkpoint audit93), hapus tetap admin harness. Tidak ada
perubahan authority/sink/trigger/principal antara run1–run2.

## Hasil run3 rerun trigger audit95-C (`gabungan-run3.log` `36d25a58…`, 55/0)

Harness persis sama (hash `7ea25af7…` tak berubah);
perubahan hanya trigger `53033a6c…` + gate hash/label
trigger di runner `81e648cd…` (build `a88b40e5…`
mereproduksi runner/harness/gen-config identik). Runner
19/0 termasuk `trigger marker audit95-C wg/v2 terpasang`;
harness 36/0 seluruh cek run2 di bawah lulus lagi,
termasuk E1 duplicate sah origin bermarker dan E2 no-op
persis lolos + ubah nyata ditolak — kini dengan teks
trigger baru `identitas log immutable non-writer
(audit95)` di log E2. Cleanup container/network/secret
sisa 0. Byte-equality itu sendiri dibuktikan komponen C
(62/0), bukan diulang di gabungan ini; run3 membuktikan
trigger final composed dalam topologi gabungan tanpa
regresi.

## Hasil run2 trigger audit94 (`gabungan-run2.log` `d013a341…`, 55/0)

Runner 19/0: DB TLS dua, principal notify audit94 literal
dua, trigger audit94 dua, setup executor/non-executor, lint
PHP, non-executor tanpa provisi, web SAPI dua, genesis
journal+anchor disabled, sink hidup + writer kedua BLOCK
flock + genesis tercheckpoint pushed1 + **marker established
0600**, non-executor tetap tanpa provisi, cleanup sisa 0.

Harness 36/0:

- **Ingress + duplicate sah (W0–W2, A0, B0, E1):** tanpa
  secret 401 nol baris; ingress WG valid 200 ambiguous
  durabel nol kredit, duplikat tepat 1 baris; origin
  route-hold dua arah durabel nol kredit; **E1 ingress ulang
  origin WG yang sudah bermarker handoff-closed lewat
  principal+trigger audit94: HTTP 200 duplicate, tepat 1
  baris, nol kredit kedua**.
- **UNKNOWN sesudah commit (W3–W7):** ack hilang sesudah
  commit ekonomi + baca rekonsiliasi gagal →
  `applied=null`, `UNKNOWN_COMMIT`; ekonomi tepat sekali
  (PAID, ledger 1×Rp170.000, poin 7→17, masa 5→35, outbox
  pending attempts 0); backup uid operator `BLOCK_ACTOR`;
  takeover backup Ridwan tuple identik aktor asli Izzudin
  nol kredit kedua; evidence berbeda ditolak.
- **Tepat-sekali dua arah + closure writer (A1–A8, B1–B7):**
  crash SIGKILL sesudah reservasi sebelum log tujuan dua
  arah (rc137, reservasi 1, log tujuan 0, nol kredit);
  switch backup retry applied tepat sekali (wg→v2 ledger
  1×Rp150.000 poin 7→12; v2→wg 1×Rp160.000 poin 7→17; masa
  5→35), tuple DB aktor asli Izzudin settled, acting Ridwan,
  `handoff_local_log_id` = ID tujuan aktual; retry dua arah
  aktor idempoten; evidence berbeda ditolak; closure origin
  oleh backup + retry operator idempoten tanpa replay,
  `applied_at` origin null.
- **Principal/trigger audit94 di topologi sama (E2):**
  no-op persis `id=id` atas baris bermarker oleh notify
  lolos; ubah nyata `amount+1` ditolak trigger
  (`identitas log immutable non-writer (audit94)`); UPDATE
  `qris_manual_releases.consumed_at` oleh notify v2 ditolak
  grant (pencabutan audit94); ekonomi tak berubah.
- **Scan + checkpoint exact (C1, D2–D4):** journal-reconcile
  scan snapshot RO MariaDB nyata PASS checkpoint exact
  seq26; dedupe `audit85-handoff:` tanpa reservasi → BLOCK
  marker legacy; legacy `audit85 handoff-closed` → BLOCK;
  sesudah marker sintetis dibersihkan scan bersih PASS lagi.
- **Suffix recovery (E3–E5):** record sah berantai
  `release_outcome` seq27 di journal+anchor, sink tertinggal
  seq26 (simulasi crash sebelum ack) → reconcile
  `BLOCK_CHECKPOINT`; `--checkpoint-recover` saat disabled
  mendorong suffix tepat `pushed1` nol kredit baru;
  reconcile exact `checkpoint_seq=27`.
- **Invarian (C2):** seed 918/919/920 lestari kedua DB,
  outbox v2+wg attempts 0, nol dispatch.

## Residual / NOT RUN (tetap gerbang, bukan klaim)

1. Backup flock atomik + ingress hold-only audit95 komponen
   terpisah; tidak dibuktikan satu proses di run ini.
2. Topup UNKNOWN NOT RUN. Provisi aktual host (principal/
   trigger/writer username unik + host/SSL persis, inventaris
   marker nyata), sink off-host https + admin terpisah +
   append-only + flip bootstrap→established aktual, DDL/pin
   produksi, GO owner: BLOCKED/NOT RUN. Containment B ON,
   checkout OFF, release OFF di luar iso.

## Berkas

Di `audit95-work/`: `gabungan.md` (ini),
`gabungan/build-gabungan95.py` (`a88b40e5…`),
`gabungan/gabungan-run.sh` (`81e648cd…`),
`gabungan/gabungan-harness.php` (`7ea25af7…`),
`gabungan/gabungan-gen-config.py` (`e0674c4d…`),
`gabungan/final/` (overlay 8 berkas, authority identik
`c88fd4d1…`), `gabungan/checkpoint_sink.py` (`e27e9963…`),
`gabungan/marker_guard_trigger.sql` (`53033a6c…`, salinan
persis `audit95-work/marker_guard_trigger.sql` komponen C),
`gabungan/notify_principal.sql` (`d03def75…`),
`gabungan/gabungan-manifest.txt`,
`gabungan/gabungan-run3.log` (`36d25a58…`, 55/0 trigger
audit95-C),
`gabungan/gabungan-run2.log` (`d013a341…`, 55/0 trigger
audit94),
`gabungan/gabungan-run1.log` (`e008b5d6…`, fatal harness D2
superseded).
