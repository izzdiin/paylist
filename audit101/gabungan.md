# Audit101-C — satu kandidat terpaku + regresi gabungan (iso staging)

Tanggal: 19 Des 2026, 13:33–13:48 WIB. Bahasa: Indonesia.
Status keseluruhan tetap **NO-GO / RELEASE HOLD, release OFF**.
Bukti staging/iso saja; bukan GO, bukan izin merge/deploy/
pilot/provisi/DDL produksi/capture/replay/charge/kirim live.
Produksi tidak dimutasi, tidak di-query. Tidak publish/posting PR.

Dasar: re-audit audit100 `review-7862364095.txt` (PR #8) butir
A101.3 — integrasikan patch ke **satu kandidat terpaku** dengan
A95 authority/trigger/principal/sink + migrasi WG saja (iso),
jalankan ulang regresi wajib, log PASS/FAIL/NOT RUN + hash;
audit95 `gabungan.md` (55/0), audit100 `topup.md` (23/1, R8).

## Kandidat terpaku (`gabungan/candidate/`, 19 berkas)

Komposisi A95 + patch string persis A100, dibangun reproduksibel
oleh `gabungan/build-candidate.py` (`c436e3e9…`) hanya dari
berkas bukti A95/A100; manifest `candidate/hashes-candidate.txt`
(`3d091eaf…`, 19 baris) diverifikasi runner (`sha256sum -c`)
sebelum tiap run. Overlay di atas tree audit89 final di host iso
(`/root/audit89-work/final/`, pola A95/A100):

- authority kedua tree identik `959f4705…a66e9` (A94
  `c88fd4d1…` + CAS BINARY matched A100, 1 titik);
- trigger marker `43565a1b…04d8` (A95-C `53033a6c…` + BINARY
  `matched_id_pelanggan` A100), diterapkan literal kedua DB;
- principal notify audit94 `d03def75…f977` literal kedua DB
  (tanpa ops/bindings — gap R8/matcher **belum** ditutup di
  kandidat C ini; delta principal bagian A/B terpisah, lihat
  residual 1);
- sink checkpoint audit94 `e27e9963…3f20a`, provisi
  bootstrap→established di iso (`prov-a101-gabungan-01`,
  genesis tercheckpoint `--checkpoint-recover` saat disabled
  pushed1, marker established `0600`);
- tree WG: apply `d0580544…`, match `783afebb…`, guard
  `813033a9…`, containment_b `0518d57b…`, notify `bf686ae9…`;
  bayarQR qris_apply `2ba49937…`; DDL topup WG iso saja
  `56eb32a6…` (varchar(20) persis), skema v2 tidak berubah.

Topologi persis A95/A100 di laptopgrt2, namespace khusus C agar
tidak bertabrakan kerja lain: network `a101c-net`
172.32.0.0/16, 2 DB MariaDB 10.11.14 TLS iso (WG .98
server_id 10101 skema `warganet_staging` schema-only + DDL
topup, v2 .99 server_id 10102 skema deV2 + DDL tuple),
executor .100 kedua tree + authority, non-executor .101
bayarQR tanpa provisi, web uid1002/gid1006 disjoint operator
1000/backup 1001/grup authority 1005, sink host iso
172.32.0.1:18995. Secret acak per run; cleanup
container/network/secret sisa 0 terverifikasi kedua run.
Runner di laptopgrt2: `/root/audit101c-gabungan-work/`
(`gabungan-run.sh` `7f6e4027…`, mode `gabungan|topup`).

Adaptasi harness murni mekanis (namespace/env/subnet/port web
18717/18718/`/srv/a101c`), logika cek tidak diubah:
`gabungan-harness.php` `49c099b8…` (dari A95 `7ea25af7…`),
`topup-harness.php` `4812ba6e…` (dari A100 `74603019…`),
`gabungan-gen-config.py` `9255e23c…`.

## Hasil — kandidat yang sama, dua run iso berurutan

Agregat **97 PASS / 1 FAIL** (runner 38/0 + harness 59/1);
satu-satunya FAIL = R8 yang sudah dikenal, bukan regresi baru.

### Run gabungan A95 (`gabungan-run2.log` `0a48d4df…`, 13:39:50–13:42:26 WIB)

**55 PASS / 0 FAIL, rc=0** (runner 19/0 + harness 36/0) —
angka persis sama audit95 run3, kini di kandidat ber-patch
A100 (authority/trigger/apply/match baru + DDL varchar WG):
ingress + duplicate sah bermarker E1 200 tepat 1 baris nol
kredit kedua; UNKNOWN sesudah commit W3–W7 tepat sekali
(ledger 1×Rp170.000, poin 7→17, masa 5→35); tepat-sekali dua
arah + closure A1–A8/B1–B7 (crash SIGKILL rc137, switch backup
wg→v2 1×Rp150.000 poin 7→12, v2→wg 1×Rp160.000 poin 7→17);
E2 no-op marker lolos + ubah nyata ditolak trigger
(`identitas log immutable non-writer (audit95)`) + konsumsi
release ditolak grant; scan C1/D2–D4 BLOCK legacy lalu bersih;
suffix recovery E3–E5 seq26→27 pushed1; **C2 invarian
918/919/920 lestari kedua DB, outbox attempts 0, nol dispatch**.

Run1 (`gabungan-run1.log` `db7190ed…`, harness 11/25) gagal
karena cacat adaptasi saya: harness A95 memakai port web
18617/18618 sedangkan runner 18717/18718 → semua ingress
http=0, cascade. Bukan cacat kandidat (invarian C2 tetap PASS,
nol kredit). Diperbaiki di `build-candidate.py`, run2 di atas
yang jadi bukti; run1 disimpan apa adanya.

### Run topup A100 (`topup-run1.log` `60db9db9…`, 13:42:40–13:47:51 WIB)

**42 PASS / 1 FAIL, rc=1** (runner 19/0 + harness 23/1) —
persis audit100 patched: S0 varchar persis; T1/T2 notify +
duplikat 200 ACK durabel route-hold nol kredit; D1 `08…` vs
`8…` distinct; D2 release tepat sekali (saldo 1000→61000,
ledger tepat 1); B1/B2 karantina terikat STRING persis
`089900000007` durable (matcher langsung admin iso, bukan
principal HTTP); R4 UNKNOWN tepat sekali, R5 tuple string
persis + proyeksi ops 0, R6/R7 nol efek kedua; U1 recipient
duplikat ditolak; M1 trigger byte-exact; J1 journal-reconcile
PASS; **J2 invarian 918/919/920 lestari, outbox attempts 0,
nol dispatch**.

**FAIL R8 (residual lama, blocker ACK duplikat):** duplikat
notify sesudah settlement operator → HTTP 500
`quarantine_failed_retry`, tepat 1 baris, nol kredit kedua.
Principal kandidat C masih audit94 tanpa akses ops/bindings;
penutupan R8 + bound-quarantine via principal HTTP adalah
bagian A/B audit101 (delta grant/view + patch match), **belum**
masuk kandidat C ini.

## Residual / NOT RUN / BLOCKED

1. **Kandidat final belum beku**: berkas bagian A/B di
   `audit101-work/` (`principal-candidate/`, `principal-delta.sql`,
   `grant.md`, match `86d1e472…` ≠ kandidat C `783afebb…`)
   masih bergerak saat run C; tidak ditimpa/diintegrasikan
   sepihak. Sesudah kandidat principal final beku, regresi
   gabungan + topup **wajib diulang** pada kandidat final itu
   (runner C tinggal mengganti overlay match + menerapkan
   delta principal; authority `959f4705…`, trigger
   `43565a1b…`, sink `e27e9963…` sudah sama dengan kandidat
   principal). Angka 97/1 di sini bukti kandidat pra-delta,
   bukan bukti kandidat final.
2. R8 FAIL + karantina terikat via notify HTTP principal
   NOT RUN di kandidat C (route-hold candidates=0); v2 normal
   customer jalur penuh MariaDB 10.5 NOT RUN di C (A100 hanya
   smoke CAS/trigger 10.5.28).
3. Komponen A95 lain tidak diulang di C: backup flock 20/0,
   ingress hold-only 60/60, marker byte-equality 62/0 —
   artefaknya tidak berubah di kandidat C; backup permission
   A100 42/0 bagian B terpisah, belum diterapkan standby.
4. Gerbang lain tidak berubah: custody g57, Midtrans, tunnel/
   NAT, provisi aktual principal/marker/sink, migrasi WG
   produksi (9 ikatan mismatch staging, tanpa backfill
   tebakan), backup standby/writer eksklusif, operator/SLA,
   GO owner. NO-GO / RELEASE HOLD tidak berubah.

## Berkas

Di `audit101-work/`: `gabungan.md` (ini); `gabungan/`
(`build-candidate.py`, `gabungan-run.sh`, `gabungan-harness.php`,
`topup-harness.php`, `gabungan-gen-config.py`,
`candidate/` 19 berkas + `hashes-candidate.txt`,
`gabungan-run1.log` gagal adaptasi port, `gabungan-run2.log`
55/0, `topup-run1.log` 42/1). Runner di laptopgrt2
`/root/audit101c-gabungan-work/`, cleanup sisa 0.
