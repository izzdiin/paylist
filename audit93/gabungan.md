# Audit93 — uji gabungan final (staging iso)

Status: **PASS gabungan rerun run3 — MariaDB iso 47 PASS / 0 FAIL
(runner 16/0 + harness 31/0, rc=0, 18 Des 2026 22:42–22:45 WIB
laptopgrt2); keseluruhan Paylist tetap NO-GO/HOLD, RELEASE
HOLD/OFF.** Bukan izin merge/release/deploy/pilot/membuka
jendela, bukan GO. Produksi, deV2 live, device tidak disentuh;
tidak publish/post, nol pembayaran/dispatch live. Menjawab
re-audit audit92 `review-7842318680.txt` prioritas 2 (satu
artefak gabungan terpin, kasus kritis saja, tidak mengulang
suite historis) + residual rerun gabungan run1.

## Artefak gabungan terpin (`gabungan/`, build reproduksibel)

`build-gabungan.py` membangun overlay `final/` dari:

- checkpoint merged-final audit93 (checkpoint CAS setiap
  append termasuk `receipt_check`, scan snapshot RO, dedupe
  `audit85-handoff:` ikut scan — perbaikan D2) dengan
  **amendemen key** di bawah: authority kedua tree identik
  `b0db9ba29b06175c8cf7e8cc41fdb9984cf624f04f5c0f5993d317c149f7d9a6`;
- WG `paylist_apply.php` `23e5c561…076` (UNKNOWN tri-state);
- sink CAS `checkpoint_sink.py` `cd530dd7…27c4` (sama dengan
  checkpoint/);
- tree dasar audit89 final + helper poin/kontak terpin hash,
  sama seperti harness audit92/checkpoint.

Runner memprovisi sink CAS iso di host laptopgrt2
`172.30.0.1:18793` (gateway network iso `a93g-net`), key
per-run `0640` uid1000/gid1005 di executor, config checkpoint
`allow_http_staging` (http hanya iso staging; produksi wajib
https + ca_file terpin, belum terprovisi), genesis
tercheckpoint lewat `--checkpoint-recover` saat
`release_enabled=false` (`checkpoint_pushed:1`) sebelum enable
di dalam iso saja. Config genesis tetap `release_enabled=false`
di luar iso.

## Rerun run2: authority identik `1a97fd06…` FAIL takeover

Run2 (22:37–22:40 WIB, `gabungan-run2.log` sha256
`c9a2e53d…`, authority checkpoint identik
`1a97fd06a25fda39e1a2c3f4a2c86a7de5114a3f7a5c591dbfe6aa153ee6bc99`
+ sink CAS): **33 PASS / 14 FAIL**. D2 sudah PASS di run2
(dedupe `audit85-handoff:` terlihat scan, BLOCK
`BLOCK_JOURNAL_DIVERGED` marker legacy 85/86), genesis/sink/
writer-kedua-flock PASS, ingress/WG UNKNOWN/UNKNOWN-commit
PASS. FAIL baru yang tidak tertangkap iso checkpoint (harness
checkpoint tidak menguji takeover backup): semua append
takeover/closure oleh backup Ridwan uid1001 BLOCK
`BLOCK_AUDIT` "catatan takeover tidak tertulis durabel" (W6,
A2–A8, B2–B7 berantai) karena validasi config checkpoint hanya
menerima `key_file` mode `0600` milik operator uid1000 —
backup tidak bisa membaca kunci HMAC, append
`origin_takeover`/`handoff_hold_closed` gagal fail-closed nol
kredit. Nol kredit ganda; operator retry sesudahnya applied
tepat sekali.

**Amendemen minimal authority** (`b0db9ba2…`, kedua tree +
checkpoint/merged-final identik, sumber `build-audit93.py`
ikut diamendemen): validasi `key_file` menerima `0600`
pemilik tepercaya **atau** `0640` dengan gid = grup authority
terpin (`trusted_group_gid` 1005, disjoint grup web 1006);
bit grup tulis/eksekusi dan bit other selalu ditolak, uid
tetap trusted/euid. Ini menyelaraskan kunci dengan
journal/config yang memang grup authority. Konsekuensi:
hash authority checkpoint berubah dari `1a97fd06…`;
iso checkpoint rerun run10 di atas `b0db9ba2…` PASS 48/0 dan
pin `checkpoint.md` sudah diperbarui. Run1 lama (authority `8dc47efe…` tanpa
checkpoint, 43/1 D2 FAIL, `gabungan-run1.log`) superseded.

## Hasil MariaDB iso satu topologi run3 (`gabungan-run3.log`)

Topologi sama run1: network `a93g-net` 172.30.0.0/16
laptopgrt2, 2 DB MariaDB TLS iso (wg .98 server_id 9301 skema
staging schema-only, v2 .99 server_id 9302 skema deV2 + DDL
tuple), executor .100 kedua tree + authority gabungan,
non-executor .101 bayarQR tanpa provisi, web uid1002/gid1006
disjoint operator 1000/backup 1001, sink CAS host .1:18793.
Secret acak per run; cleanup container/network/secret sisa 0
terverifikasi runner. Runner di laptopgrt2:
`/root/audit93-gabungan-work/` (manifest terverifikasi
`sha256sum -c` di box sebelum run; backup artefak run1 di
`/root/audit93-gabungan-work.bak-run1-20261218`).

Runner 16/0: DB TLS dua, grant web least-privilege dua, setup
executor/non-executor, lint PHP, non-executor tanpa provisi,
web SAPI dua, genesis journal+anchor disabled, **sink CAS
hidup + writer kedua store sama BLOCK flock + genesis
tercheckpoint recovery disabled pushed1**, non-executor tetap
tanpa provisi, cleanup sisa 0.

Harness 31/0:

- **Ingress valid (W0–W2, A0, B0):** tanpa secret 401 nol
  baris; ingress WG valid 200 ambiguous durabel nol kredit,
  duplikat tepat 1 baris; origin route-hold dua arah durabel
  nol kredit.
- **WG UNKNOWN + backup (W3–W7):** ack hilang sesudah commit
  ekonomi + baca rekonsiliasi gagal → `applied=null`,
  `commit_status=UNKNOWN`, `UNKNOWN_COMMIT`; ekonomi commit
  tepat sekali (PAID, ledger 1×Rp170.000, poin 7→17,
  masa 5→35, outbox wa+mikrotik pending attempts 0);
  backup uid operator `BLOCK_ACTOR`; takeover backup Ridwan
  tuple identik aktor asli Izzudin nol kredit kedua (append
  takeover tercheckpoint dengan key 0640 grup authority);
  evidence berbeda ditolak.
- **Handoff dua arah takeover (A1–A8, B1–B7):** crash SIGKILL
  sesudah reservasi sebelum log tujuan (rc137, reservasi 1,
  log tujuan 0, nol kredit) dua arah; switch backup retry
  applied tepat sekali (wg→v2 ledger 1×Rp150.000 poin 7→12;
  v2→wg 1×Rp160.000 poin 7→17; masa 5→35), tuple DB aktor
  asli Izzudin settled, acting Ridwan, `handoff_local_log_id`
  = ID tujuan aktual; retry dua arah aktor idempoten; evidence
  berbeda ditolak; closure backup + retry operator idempoten
  tanpa replay.
- **Scan + checkpoint exact (C1, D2, D3, D4, C2):**
  journal-reconcile atas record asli kedua billing PASS
  dengan scan snapshot RO di MariaDB nyata iso (reservations
  3, scanned_log 4, scanned_ops 3) **dan checkpoint exact**
  (`checkpoint_configured:true`, `checkpoint_seq` = seq tail
  journal); **D2 dedupe `audit85-handoff:<hash>` tanpa
  reservasi journal kini terlihat scan → BLOCK
  `BLOCK_JOURNAL_DIVERGED` marker legacy 85/86** (run1:
  tak terlihat, reconcile ok); D3 legacy
  `audit85 handoff-closed` tak terparse → BLOCK sama; sesudah
  marker sintetis dibersihkan harness scan bersih PASS lagi
  checkpoint exact; invarian 918/919/920 lestari, outbox
  v2+wg attempts 0.

## Checkpoint failure/recovery (bukti pendamping)

Modul sink CAS yang sama terbukti di `checkpoint/` (lokal
41/0 + iso run10 48/0 di atas authority amendemen
`b0db9ba2…` + key 0640, 22:49 WIB `iso-run10.log`
sha256 `0c03e1a0…`; run9 48/0 di atas hash lama:
receipt_check→release, suffix recovery, sink mati pre-gate,
principal notify + trigger marker, legacy scan BLOCK) dan
harness kriteria `checkpoint-gabungan.py` terhadap modul CAS
12/1 (sisa K10 integrasi, kini tertutup run3). Pin
`checkpoint.md` sudah diperbarui ke `b0db9ba2…`/run10.
Principal notify/trigger tidak diulang di harness gabungan
(grant web run1 dipertahankan) — buktinya iso checkpoint.

## Residual / gerbang berikut

1. Re-audit atas artefak gabungan run3 + authority amendemen
   `b0db9ba2…` (termasuk penerimaan key `0640` grup authority
   sebagai provisi produksi) belum ada.
2. Topup UNKNOWN NOT RUN (di luar harness kritis ini; cabang
   topup terport audit92 + lint). Bila topup masuk MVP, uji
   sintetis kecil unknown+retry; selain itu rute tetap
   disabled/di luar MVP secara eksplisit.
3. Scan konkuren marker di luar lock, principal notify aktual,
   inventaris marker nyata, provisi sink off-host https +
   admin terpisah + append-only storage, F0 backup WG/ingress
   hold, DDL/pin produksi, GO owner: BLOCKED/NOT RUN, tidak
   diklaim di sini. Containment B ON, checkout OFF, D35 OFF,
   B14/CAPTURE false, Tripay + registry lintas DB umum
   deferred, antrean device tidak disentuh. Satu FAIL
   preflight = jendela tidak dibuka, tanpa reschedule otomatis.

## Berkas

Di `audit93-work/`: `gabungan.md` (ini), `gabungan/final/`
(overlay 8 berkas, authority identik `b0db9ba2…`),
`gabungan/build-gabungan.py`, `gabungan/gabungan-harness.php`
(`e85f7a88…`, tak berubah dari run1),
`gabungan/gabungan-run.sh`, `gabungan/gabungan-gen-config.py`,
`gabungan/checkpoint_sink.py` (`cd530dd7…`),
`gabungan/checkpoint-gabungan.py`,
`gabungan/gabungan-manifest.txt`,
`gabungan/gabungan-run3.log` (sha256 `83fce753…`, 47/0),
`gabungan/gabungan-run2.log` (`c9a2e53d…`, 33/14 authority
identik `1a97fd06…`), `gabungan/gabungan-run1.log`
(`6e3f43c5…`, 43/1 superseded),
`gabungan/checkpoint-run1.log` (`027781b8…`),
`gabungan/checkpoint-run-cas-saudara.log` (`4fab5552…`).
