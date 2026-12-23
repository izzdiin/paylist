# Audit101-A — Principal notify HTTP aktual, karantina terikat, R8

Tanggal: 19 Des 2026, 13:33–13:55 WIB. Bahasa: Indonesia.
Status keseluruhan tetap **NO-GO / RELEASE HOLD, release OFF**.
Bukti staging/iso saja di laptopgrt2; bukan GO, bukan izin
merge/deploy/pilot/provisi/DDL produksi/capture/replay/
charge/kirim live. Produksi tidak dimutasi, tidak di-query;
staging live tidak diubah (skema WG staging schema-only +
skema deV2 schema-only diimpor ke DB iso seperti audit100).
Tidak publish/posting PR.

Dasar: re-audit audit100 `review-7862364095.txt` butir A101-1/2,
bukti audit100 `topup.md` (patched 23/24, FAIL R8, gap grant
matcher), usulan view proyeksi hash audit101-B
`grant-delta.sql`/`grant.md`.

## Hasil persis

Run final `principal-run3.log` (`ee52c31e…`), rc=0:

- **Total PASS=63 FAIL=0** (runner 21/0, harness 42/0).
- Karantina terikat via notify HTTP principal asli:
  topup tunggal candidates=1 terikat
  `089900000101`/payment persis, pelanggan biasa terikat,
  `08…` vs `8…` terikat string masing-masing, Shopee
  ber-referensi terikat + watch anchor, EXPIRED dalam
  retensi terikat, v2 pelanggan tunggal terikat proforma.
  Semua nol auto-credit sebelum release.
- Release operator CLI authority tepat sekali untuk topup
  dan pelanggan biasa; retry tuple identik idempoten.
- **R8 diperbaiki di iso**: duplikat notify sesudah
  settlement topup **dan** pelanggan biasa = ACK 200
  `matched` durabel idempoten (termasuk duplikat kedua,
  4 duplikat konkuren, dan sesudah UNKNOWN commit
  ekonomi), tepat 1 baris log, nol kredit/ledger/poin/masa
  kedua, `id_pelanggan` topup string persis nol depan.
- Negatif fail-closed: payload tamper sebelum/sesudah
  settlement 500, tuple target ditamper 500 lalu pulih
  persis ACK 200 lagi, tabrakan nominal candidates=2 tak
  terikat, tombstone legacy/code route-hold candidates=0,
  kandidat tanpa generasi tahan temporal, EXPIRED lewat
  deadline route-hold, tanpa secret 401.
- Invarian 918/919/920 lestari kedua DB, outbox attempts
  0 nol dispatch, journal-reconcile PASS, cleanup
  container/network/secret iso sisa 0.

Riwayat run (dicatat, bukan disembunyikan): run1
PASS=51 FAIL=12 (runner 21/0, harness 30/12) — sesudah
REVOKE releases, `paylist_spent_claim_conflict` yang
SELECT langsung `paylist_manual_releases` selalu konflik
-1; diperbaiki memakai helper fallback view. Run2
PASS=62 FAIL=1 (harness 41/1) — fixture Shopee memakai
pkg `id.co.shopee.pay` yang tidak mengandung `shopeepay`
sehingga receipt_ref/watch tidak lahir; fixture diganti
pkg sintetis yang dikenali kode (lihat residual pkg
aktual). Run3 di atas adalah bukti final.

## Kandidat + topologi iso

Satu kandidat terpaku di `principal-candidate/`:
composed A95 (tree audit89 final di host iso + overlay
audit95/100: authority `959f4705…` kedua tree identik,
apply WG `d0580544…`, guard `813033a9…`, notify
`bf686ae9…`, trigger marker byte-exact `43565a1b…`,
principal audit94 `d03def75…`, sink `e27e9963…`, DDL
varchar topup WG iso saja `56eb32a6…`) **+ patch A101-A**
`paylist_match.php` `854e9937…` (`principal.patch`
`7fd39386…`) **+ delta grant/view** `principal-delta.sql`
`6322cb9c…`. Manifest `hashes-principal.txt` `88f0a116…`
(24 entri) diverifikasi runner tiap run; harness
`principal-harness.php` `f44b6110…`, runner
`principal-run.sh` `465ff608…`.

Topologi persis gabungan A95/audit100, namespace terpisah
dari bagian B/C: 2 DB MariaDB 10.11.14 TLS iso
(WG 172.33.0.98, v2 172.33.0.99), executor web uid1002
db_config principal notify WG saja, non-executor v2 saja
tanpa provisi, operator CLI uid1000, sink checkpoint CAS
172.33.0.1:18996, authority bootstrap→established di iso,
release_enabled hanya di dalam iso sesudah genesis
tercheckpoint (di luar iso OFF). Secret acak per run,
tidak dicetak, dibuang cleanup.

## Pemetaan query + delta grant (keputusan desain)

Gap audit100 ada dua: (1) matcher WG fail-closed
candidates=0 karena principal tanpa SELECT
`paylist_legacy_tombstone_total(total)`,
`paylist_code_tombstone(expected_nominal,invoice_id)`,
`paylist_allocation_generations(id,payment_id,kode_unik,
expected_nominal,kind,allocated_at)`; (2) R8 500 karena
validasi tuple duplikat membaca
`paylist_manual_operations` + `paylist_evidence_bindings`
yang sengaja tanpa akses principal.

Perbaikan yang diuji iso — **tanpa grant lebar, tanpa
SELECT mentah sensitif**:

1. Grant SELECT kolom persis tiga tabel matcher di atas.
   Tanpa grant `paylist_retention_config`/history/merchant:
   tidak ada query terjangkau notify yang membacanya;
   eligibility EXPIRED memakai snapshot
   `merchant_id_snapshot`+`retention_deadline_utc` di baris
   payment/proforma yang sudah ter-grant (terbukti E1/E2).
   DB error/tombstone tak terbaca tetap fail-closed
   candidates=0, bukan eligible.
2. View proyeksi hash SQL SECURITY DEFINER (definer =
   writer otoritas per billing, bukan notify/web/root):
   `paylist_notify_tuple_status` (field tuple non-bukti +
   `evidence_sha256` + `tuple_sha256` tersimpan +
   settlement idtrx, tanpa `result_json`/evidence_key
   mentah), `..._binding_status`, `..._release_status`,
   `..._watch_status`, `..._receipt_claim_status`
   (semua kunci bukti/digit/receipt hanya SHA-256).
   Principal hanya SELECT view.
3. Patch kode `paylist_notify_tuple_validate()`: bila
   koneksi dapat membaca ops (operator/writer), validasi
   otoritatif lama `paylist_release_tuple_validate`
   berlaku persis termasuk hash tuple penuh; bila tidak
   (principal notify), validasi proyeksi menyilangkan
   field tuple + hash bukti dengan catatan log persis
   (memuat bukti_sha256 penuh + tuple_sha256 32 hex),
   payment/target/nominal harapan, ledger tepat satu,
   ikatan bukti tepat satu via hash, pelepasan via hash,
   state/konsumsi/applied/status per fase
   reserved/applied. View absen/DB gagal/tamper =
   fail-closed 500 park, bukan ACK. Jalur reservasi/apply
   operator tidak memakai fungsi ini. Keterbatasan jujur:
   hash tuple tidak dapat dihitung ulang dari proyeksi
   (evidence_key/kandidat/snapshot tidak diekspos);
   integritas diikat silang-periksa catatan durabel di
   atas + uji tamper R8e.
4. `paylist_manual_release_row()` +
   `paylist_evidence_watch_find()` fallback view hash
   bila tabel mentah tak terbaca (pemanggil kunci/tulis
   tetap tabel mentah); `paylist_spent_claim_conflict()`
   memakai helper yang sama. Sesudah itu REVOKE SELECT
   `paylist_manual_releases` WG dijalankan di iso dan
   seluruh harness tetap hijau — jalur view terbukti,
   bukan grant lebar lama.
5. Gap tulis terpisah: `INSERT` kolom persis
   `paylist_evidence_watch(digits,account,provider,
   log_id,target_id)` untuk anchor auto struk Shopee
   (tanpa ini first-delivery ber-referensi fail-closed
   500). Ini satu-satunya kemampuan tulis baru; tanpa
   UPDATE/DELETE watch, tanpa tulis
   ops/bindings/releases/tombstone/generasi, tanpa
   kemampuan mengubah authority/journal/marker/payment/
   saldo di luar grant audit94 pra-ada. Negatif privilege
   P2 membuktikan penolakan mentah/tulis/DDL/retention.
6. v2 cermin: grant `paylist_legacy_tombstone_total
   (total)` (hilang di usulan B), kolom generasi v2 yang
   benar `qris_allocation_generations(id,proforma_id,… )`
   (usulan B menulis `payment_id` — salah terhadap
   `qris_match.php` aktual), view `qris_notify_*_status`
   + INSERT watch v2. REVOKE bindings/releases v2
   **ditahan**: kode qris_match/notify v2 belum membaca
   view (lihat residual paritas v2).

Delta + patch + view **belum diterapkan di luar iso**.
Provisi nyata (grant/view/definer/revoke) butuh keputusan
owner eksplisit + gerbang terpisah, terkopling deploy
kode view; sebelum itu R8 di lingkungan nyata tetap
fail-closed 500 park nol kredit kedua, dan karantina
terikat via notify nyata tetap route-hold candidates=0.
Jangan beri SELECT `result_json`/`evidence_key` sebagai
jalan pintas.

## Bukti harness terpilih (run3)

- P1/P2 privilege positif/negatif principal WG; V3 v2.
- T1/T2 karantina terikat topup + duplikat sebelum
  release; T3 tamper 500; T4 target tanpa nol depan
  ditolak; T5/T6 release tepat sekali + retry.
- R8/R8b/R8c/R8d/R8e/R8f ACK sesudah settlement,
  konkuren, tamper tuple, pulih persis.
- C1–C5 pelanggan biasa sama persis termasuk poin
  7→17, masa 5→35, ledger tepat 1.
- K1/K2 tabrakan candidates=2; D1/D2 08 vs 8;
  U1–U4 UNKNOWN; S1–S3 Shopee watch+release+ACK;
  E1/E2 EXPIRED; G1–G3 tombstone/generasi;
  V1/V2 v2 terikat; M1 marker; J1/J2 journal/invarian.

## Residual / NOT RUN / keputusan owner

1. **Integrasi gabungan belum**: kandidat bagian C
   (`gabungan/`, run2 55/0) belum memuat patch+delta
   A101-A. Rerun terintegrasi satu kandidat terpaku
   (A patch/delta + regresi gabungan/topup) masih wajib
   sebelum klaim composed final.
2. **Paritas v2 duplicate-ACK NOT RUN**: notify v2
   menjawab duplikat applied=matched hanya dari
   `applied_at` tanpa validasi tuple (lebih lemah dari
   WG); kode v2 belum membaca view, release v2 dan
   duplikat sesudah settlement v2 tidak diuji di bagian
   A. MariaDB 10.5.28 jalur penuh v2 juga NOT RUN di A
   (iso A = 10.11.14; bukti view sintetik 10.5 ada di
   bagian B, bukan bukti composed).
3. **Pkg Shopee aktual UNKNOWN**: receipt_ref hanya
   lahir bila pkg mengandung `shopeepay`; fixture A
   memakai pkg sintetis yang dikenali kode. Pkg perangkat
   g57 aktual wajib diverifikasi inventaris/custody —
   bila pkg aktual `id.co.shopee.pay`, perlindungan
   receipt/watch tidak pernah menyala di kedua tree.
4. Grant lebar pra-ada audit94 tetap residual: WG
   payment/pelanggan/mitra SELECT,UPDATE tabel utuh;
   v2 retention/merchant/generasi/code-tombstone tulis
   + bindings/releases SELECT tabel utuh. Penyempitan
   lanjutan pekerjaan terpisah, tidak disentuh delta ini.
5. Merchant/account/provider custody tetap UNKNOWN:
   matcher tanpa filter merchant/pkg, provider release
   adalah deklarasi operator berbukti; tidak dilonggarkan
   demi tes hijau. Gerbang lain tidak berubah: custody
   g57, Midtrans, tunnel/NAT, provisi aktual
   principal/marker/sink, backup standby, operator/SLA,
   GO owner.
6. DDL varchar + patch + delta hanya iso; migrasi
   produksi (termasuk 9 ikatan mismatch staging audit100)
   keputusan owner terpisah tanpa backfill tebakan.

Kesimpulan: **principal notify HTTP aktual PASS 63/0 di
iso** — karantina terikat, release tepat sekali, dan
duplikat sesudah settlement ACK 200 idempoten durabel
untuk topup + pelanggan biasa terbukti; R8 tertutup di
kandidat iso dengan grant sempit + view hash, tanpa
grant lebar/mentah. NO-GO / RELEASE HOLD tidak berubah;
menunggu rerun terintegrasi + keputusan owner provisi.

## Berkas

Di `audit101-work/`: `principal.md` (ini),
`principal.patch`, `principal-delta.sql`,
`principal-harness.php`, `principal-run.sh`,
`principal-gen-config.py`, `principal-build.py`,
`hashes-principal.txt`, `principal-candidate/`,
`principal-run1.log`, `principal-run2.log`,
`principal-run3.log`. Runner di laptopgrt2
`/root/audit101-principal-work/`.
