# Audit93 checkpoint integrasi P0 — staging iso 18 Des 2026

Status: **PASS terarah lokal 41/0 + iso laptopgrt2 48/0
(runner 17/0 + harness 31/0, run10 22:49 WIB di atas authority
amendemen key di bawah; run9 22:34 WIB di atas hash lama)**;
keseluruhan
Paylist tetap **NO-GO/HOLD, RELEASE HOLD/OFF**. Bukan
GO/merge/deploy/jendela. Produksi tidak disentuh, nol dispatch
live, nol pembayaran nyata. Menjawab re-audit audit92
`review-7842318680.txt` bagian checkpoint integrasi P0 saja.
Basis authority audit92 takeover `d0b10db7…4c2e`; authority
audit93 kedua tree byte-identik
`b0db9ba29b06175c8cf7e8cc41fdb9984cf624f04f5c0f5993d317c149f7d9a6`
(amendemen gabungan rerun run2/run3 dari `1a97fd06…`: validasi
`key_file` menerima `0640` grup authority terpin selain `0600`,
karena `0600` operator saja memblokir append takeover backup
uid berbeda — BLOCK_AUDIT, lihat `gabungan.md`; key iso kini
`0640` uid1000/gid1005 disjoint web).
Artefak di `checkpoint/` (sink/client/marker/principal/trigger/
merged-final/harness/runner/log/patch).

## 1. Sink CAS single-writer ancestry

`checkpoint_sink.py` v2: tiap append wajib CAS terautentikasi
HMAC atas `prev_seq + prev_head_sha256 +
prev_checkpoint_sha256` persis tail sink dan `seq = prev_seq+1`
berurutan ketat tanpa lompat. Cabang tak terkait seq lebih
tinggi, prev salah, dan penulis basi bersamaan ditolak 409;
hanya retry persis record yang sudah ada di rantai yang dedupe.
Flock eksklusif lockfile store dipegang seumur proses —
instans/proses kedua atas store sama BLOCK saat start (thread
lock tidak diklaim cukup). Gagal tulis/fsync/parsial: tidak
pernah ack, sink poisoned, append/latest berikutnya BLOCK
sampai restart + verifikasi rantai penuh; tidak append di atas
keadaan disk tak pasti. `GET /latest` terautentikasi HMAC dua
arah (header ts+auth, respons bertanda), ack bertanda HMAC;
bukan TLS-identity saja. Tanpa rute PUT/PATCH/DELETE.

## 2. receipt_check + checkpoint setiap append

Integrasi di choke-point `paylist_release_authority_audit_append`
kedua tree: checkpoint **setiap** append journal termasuk
`receipt_check` (kind = seluruh kind journal; asing ditolak).
Pre-gate latest sink persis tail (seq+head+kind) sebelum append
— BLOCK berarti nol append baru dan nol efek ekonomi sesudahnya
(reservasi/decision). Ack CAS record baru wajib sesudah
journal+anchor sebelum langkah berikut (apply untuk
reservasi/decision; release baru untuk outcome). Ack hilang
diulang identik maks 3x (dedupe sink); gagal persisten = record
durabel suffix tertunda, append berikutnya BLOCK pre-gate.
Outcome gagal checkpoint mempertahankan applied/UNKNOWN +
reconcile_required jalur lama, tidak pernah false/no-credit.
`release_enabled=true` tanpa config checkpoint valid = BLOCK;
config checkpoint ada-tetapi-invalid selalu BLOCK. Genesis
tercheckpoint lewat recovery disabled sesudah pin genesis.
Backup manifest hanya dari tail persis latest sink; reconcile
wajib checkpoint exact.

## 3. Recovery pending suffix

`--checkpoint-recover` (kedua tree containment_release): hanya
CLI operator, `release_enabled=false`, di bawah lock otoritas.
Verifikasi rantai journal penuh + divergensi DB, latest sink
wajib persis prefix journal (atau kosong untuk genesis), dorong
suffix berurutan CAS satu-satu dengan verifikasi latest tiap
ack, perbaiki anchor (termasuk karantina korup), verifikasi
anchor+latest exact tail. Fork/di depan/ancestry tak terbukti
= BLOCK artefak dipreservasi. Tidak enable, nol kredit baru.
Teruji iso: suffix outcome (journal+anchor, sink tertinggal)
pushed1 nol kredit baru; suffix receipt_check + anchor
tertinggal pushed1 + anchor exact; recovery saat enabled
ditolak; sink tak terjangkau BLOCK sebelum reservasi journal
diam nol kredit lalu release sama applied tepat sekali sesudah
sink pulih. Simulasi suffix = append journal sah berantai
langsung (crash sesudah journal sebelum ack sink), bukan
kill proses di tengah ack — dinyatakan apa adanya.

## 4. Scan / marker / principal runtime iso

- Scan divergensi: snapshot RO konsisten per DB (RR +
  `START TRANSACTION WITH CONSISTENT SNAPSHOT`, COMMIT eksplisit,
  rollback exception) di kedua billing iso; lintas DB tidak
  atomik dinyatakan, snapshot tidak diklaim memblokir mutasi
  tak sah konkuren. Dedupe `audit85-handoff:` kini ikut scan;
  marker legacy 85/86 (note/dedupe/payload) BLOCK divergensi
  rekonsiliasi owner, tidak dihapus/di-replay — teruji iso
  baris dedupe85 BLOCK lalu bersih PASS.
- Classifier marker: blocker = id unik seluruh kategori non-ok
  termasuk `payload_85_86` dan `dedupe_86` saja; >1 origin_hash
  berbeda antar note/dedupe/payload = konflik, tidak pernah
  ok_87. Inventaris nyata staging/produksi tetap NOT RUN
  (butuh principal RO + izin owner).
- Principal notify terenumerasi dari kode notify/matcher/apply
  aktual audit89 final (`notify_principal.sql`): per billing,
  REQUIRE SSL, tanpa DELETE/DDL/skema lain, tanpa tulis ops
  (matcher membaca `manual_releases` SELECT saja; v2 apply
  `evidence_bindings` SELECT + `manual_releases`
  UPDATE(consumed_at,idtrx) saja). Grant UPDATE kolom insert
  log hanya memenuhi cek ON DUPLICATE KEY UPDATE notify;
  trigger menegakkan amount/dedupe/payload immutable non-writer.
- Penulis marker eksklusif tingkat DB
  (`marker_guard_trigger.sql`): hanya `USER()` writer otoritas
  terpin per billing boleh INSERT marker handoff / ubah kolom
  terproteksi baris marker. Teruji iso: ingress notify sah
  durabel route-hold, duplikat satu baris, tanpa secret 401
  nol baris, CURRENT_USER pool = principal notify; negatif
  UPDATE amount/DELETE/INSERT ops/INSERT marker palsu/ubah
  apply_note marker/DDL/skema lain semua ditolak; closure
  writer marker sah lolos.

## Bukti uji kecil kritis

- Lokal `python3 test_checkpoint93.py` → **41/0 rc=0**:
  cabang/lompat/prev salah ditolak, dua penulis basi satu
  menang satu 409, receipt_check lalu decision lolos, retry
  dedupe, HMAC/latest auth, flock writer kedua, fsync gagal
  poison + restart dedupe, tamper BLOCK, classifier blocker
  lengkap + konflik, cek statis integrasi.
- Iso laptopgrt2 `iso-run10.log` → **48/0** (runner 17/0 +
  harness 31/0): 2 DB MariaDB TLS + executor/non-executor +
  sink host iso, principal notify + trigger kedua DB, genesis
  recovery, receipt_check→release handoff applied tepat sekali
  + closure, sink mati pre-gate, suffix recovery dua varian,
  legacy scan BLOCK, principal negatif, invarian 918/919/920,
  outbox attempts 0, cleanup container/network/secret sisa 0.
  Run gagal sebelumnya (overlay grep, grant id/ODKU, trigger
  CURRENT_USER definer, SELECT manual_releases, dialek closure)
  diperbaiki dan tidak diklaim; log run10 bukti final authority
  amendemen (run9 bukti hash lama `1a97fd06…`).

## Residual gerbang (tetap BLOCKED/NOT RUN)

Provisi sink off-host nyata + TLS + admin sink berbeda +
append-only storage (chattr/object-lock) + rotasi kunci;
provisi principal notify + trigger + pencabutan tulis pool web
atas ops/marker di host aktual; inventaris marker nyata kedua
billing; gabungan final takeover+WG+checkpoint rerun kritis SELESAI
run3 47/0 di atas authority amendemen ini (lihat
`gabungan.md`; run2 authority identik lama 33/14 takeover
backup BLOCK key 0600); backup
segar Warganet, ingress hold, provisi produksi, GO owner.
Satu FAIL preflight = jendela tidak dibuka, tanpa reschedule
otomatis. Release tetap OFF.

## Hash berkas kunci

- authority kedua tree `b0db9ba2…f7d9a6` (identik; amendemen key 0640 dari `1a97fd06…6bc99`)
- checkpoint_sink.py `cd530dd7…827c4`
- checkpoint_client.py `be79ae7f…7402e`
- marker_inventory.py `22cefcf7…ff048`
- notify_principal.sql `9693a8f8…20f61ab9`
- marker_guard_trigger.sql `b52f08d2…27f8ef`
- iso-run10.log `0c03e1a0…eb0d` (run9 `23f5dde6…31` hash lama)
- test-run.log `85c7a342…d81`
