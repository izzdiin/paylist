# Audit92 takeover — binding log_id deferred handoff (butir 1)

Status: **PASS staging terisolasi bagian takeover 33/0**
(runner 13/0 + harness 20/0, run2 18 Des 2026
20:13–20:17 WIB laptopgrt2); keseluruhan Paylist tetap
NO-GO/HOLD, RELEASE HOLD/OFF. Bukan izin merge/release/deploy/
pilot/membuka jendela, bukan GO. Produksi tidak disentuh,
tidak publish/post, nol pembayaran/dispatch live.

Menjawab re-audit audit91 `review-7841267958.txt` butir 1 (P0
takeover sesudah reservasi handoff tertunda). Kerja hanya di
`audit92-work/takeover/`; basis salinan `merged-final` audit91
(authority kedua tree `8b7626d3…edc9` sebelum perbaikan).

## Cacat

`release_authority.php`: handoff mulai `log_id=0`, pembuatan
log tujuan ditunda sesudah reservasi origin durabel. Global
`paylist_release_authority_takeover` diisi sebelum create
dengan `log_id=0`; sesudah create hanya ctx/tuple yang
diperbarui. Konsumen `qris_match`/`paylist_match`
`reserve_common` + validasi tuple mensyaratkan
`takeover.log_id === logId` aktual untuk mempertahankan
aktor asli. Backup yang melanjutkan handoff operator lain
sesudah reservasi/crash bisa mengikat tuple DB ke aktor
bertindak (bukan asli), gagal retry, atau scan divergensi
BLOCK sesudah efek finansial (tuple DB aktor ≠ aktor
reservasi journal).

## Perbaikan (kedua tree identik)

Di blok deferred-create, di bawah lock otoritas yang sama,
sebelum origin-pending/inner reserve/apply:

1. Baris tujuan terbuat/sudah ada dibaca ulang dan
   diverifikasi persis: `id` = ID hasil create,
   `dedupe_key = audit87-handoff:<origin_hash>`, nominal =
   tuple, `destination_payment_id/target/billing` tuple =
   payment/target/tujuan terverifikasi, dialek callback =
   dialek billing tujuan, payload handoff
   origin_hash/from_billing/hold_log_id/hold_dedupe_key =
   origin, `evidence_sha256` payload = tuple,
   `reconciled_by` payload = operator/backup terdaftar
   (retry arah sebaliknya sesudah takeover sah tetap lolos).
2. Linkage takeover global diverifikasi
   original/acting/origin_hash persis dan `log_id` awal
   hanya 0 (pra-create) atau ID tujuan itu sendiri; selain
   itu BLOCK_UNVERIFIABLE nol kredit, tanpa pelonggaran
   validasi tuple di matcher.
3. Baru kemudian
   `paylist_release_authority_takeover['log_id']` diikat ke
   ID tujuan terverifikasi; `meta['log_id']` journal
   decision/outcome ikut ID aktual. Tuple DB tetap aktor
   asli, acting backup tercatat journal takeover.

Hash authority sesudah perbaikan (kedua tree byte-identik):
`d0b10db7d63c3bc02d18d21c745d6bcc354a1d31dfb562bb63a94c414b9b4c2e`.

## Harness terarah

Basis composed harness audit91 (fixture/ingress/topologi iso
sama: 2 DB MariaDB TLS, executor kedua tree, non-executor,
uid operator 1000/backup 1001/web 1002), network/container
baru `a92t-net` 172.29.0.0/16 di laptopgrt2 (172.28 dipakai
harness audit92 lain yang sedang jalan; run1 gagal pool
overlap dipertahankan). Tree uji: audit89 final +
`merged-final` audit92 takeover. Secret acak per run,
cleanup container/network/secret diverifikasi runner.

Skenario (dua arah billing, dua arah aktor):

- A wg→v2 (bayarQR): origin route-hold, crash SIGKILL
  Izzudin `after_reservation_before_handoff` (reservasi 1,
  log tujuan 0, nol kredit), switch Ridwan backup retry
  tuple identik → applied tepat sekali, PAID, ledger
  1×Rp150.000, poin ISOLIR 7→12, masa 5→35, tuple DB
  aktor Izzudin settled, outbox 4 pending attempts 0;
  retry Ridwan (handoff sudah terbuat sesudah commit) dan
  retry Izzudin idempoten nol kredit kedua; evidence
  berbeda ditolak; closure origin oleh Ridwan + retry
  closure Izzudin idempoten.
- B v2→wg (paylist): sama, ledger 1×Rp160.000, poin
  7→17, masa 5→35, tuple DB aktor Izzudin settled.
- C journal-reconcile scan record asli PASS, invarian
  918/919/920 lestari, outbox attempts 0.

## Hasil

Run2 `takeover-run2.log`:
`AUDIT92 takeover PASS=33 FAIL=0 (runner=13/0 harness=20/0 rc=0)`,
cleanup container/network/secret iso sisa 0 terverifikasi.
Run1 gagal sebelum harness (pool 172.28 overlap harness
audit92 lain) dipertahankan apa adanya, bukan kegagalan kode.

Kedua arah: crash sesudah reservasi rc137 reservasi 1 log
tujuan 0 nol kredit; Ridwan retry applied tepat sekali
takeover original Izzudin acting Ridwan, tuple DB aktor
Izzudin settled, ledger/poin/masa tepat sekali sesuai
skenario di atas; retry Ridwan + Izzudin idempoten nol
kredit kedua; evidence berbeda ditolak; closure backup +
retry operator idempoten; journal-reconcile PASS;
918/919/920 lestari; outbox attempts 0.

Hash berkas kunci: authority kedua tree
`d0b10db7d63c3bc02d18d21c745d6bcc354a1d31dfb562bb63a94c414b9b4c2e`,
patch `0901cb817f0e887b502178443e4825d33b5832d8344bbc4c7581ae64ce4e5ecb`,
harness `a3f19eff1485a2387697d7ed2b7a552340054b09af211d5f30d9b0e6afe96d08`,
runner `026ed0bc86d63741c5ecaeb44c41c8a8494328c6f73597112c9d4a8492317143`,
gen-config `6fca9ac63ad33a8b60521aff3d61ddbfd42da64b36f1dddcdcd5dc7b213b8291`,
log run2 `70a99f796b30fe9e18ed60af09e7ebf48c9a4717cddcd2ebba954a876088dfaf`.

## Residual / batas jujur

- Crash = SIGKILL proses CLI di titik bernama staging,
  bukan mati host/disk. Fault injection hanya config
  staging iso.
- Butir 2 (UNKNOWN wg sesudah commit ekonomi) dan gerbang
  F0 lain di luar cakupan berkas ini; release tetap OFF
  sampai provisi/DDL/pin aktual + GO owner.
- Journal record takeover yang tertulis sebelum create
  tetap `log_id=0` (append-only, tidak ditulis ulang);
  linkage-nya origin_hash/tuple_sha256/from/to aktor, dan
  binding global + decision/outcome sesudah create memakai
  ID tujuan aktual.

## Berkas

Di `audit92-work/takeover/`: `merged-final/` (7 berkas,
authority kedua tree identik), `takeover-harness.php`,
`takeover-run.sh`, `takeover-gen-config.py`, log run,
laporan ini. Salinan basis composed audit91 dipertahankan
apa adanya (`composed-*`, `build-composed.py`). Runner di
laptopgrt2: `/root/audit92-takeover-work/`.
