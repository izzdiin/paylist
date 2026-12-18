# Audit87 terintegrasi — eksekutor tetap/journal/UNKNOWN + RO/TLS/closure, harness gabungan PASS 108/0, NO-GO/HOLD

**Tanggal:** 18 Desember 2026 WIB (harness final
07:09–07:12 WIB).
**Status: PASS staging terisolasi harness gabungan atas
tree audit87 terintegrasi; NO-GO/HOLD, RELEASE HOLD,
bukan izin membuka jendela, bukan izin
merge/release/deploy/pilot.** Menjawab re-audit
independen Audit86 PR #8 7824207395 / PR #7 7824205950
butir 1–4 dalam satu paket. Integrasi dua bagian
staging: `audit87-work/final` (eksekutor/origin/UNKNOWN,
harness bagian 58/0) dan `audit87-ro-work/final`
(RO/TLS/restore/register, harness bagian 46/0), keduanya
dari basis `audit86-work/final` dan keduanya mengubah
`paylist/release_authority.php`. Basis gabungan tree
eksekutor; kontrol RO digabungkan ke
`release_authority.php` + `route_inventory.php` tanpa
melonggarkan kontrol mana pun. Produksi tidak dipatch,
tidak ada DDL baru, tidak ada pembayaran nyata; fixture
sintetis + dump staging aktual yang hanya diimpor ke DB
iso lalu dihapus. Containment B tetap ON, checkout OFF,
B14/CAPTURE false, D35 OFF, `min_writer_version=1`,
Tripay deferred, registry lintas DB umum deferred,
918/919/920 lestari. Regresi besar audit85/86 tidak
diulang; harness gabungan terarah di bawah.

## Paket — tree terintegrasi (33 berkas)

8 berkas berubah vs Audit86, tanpa DDL/berkas baru:
`paylist/release_authority.php` (inti gabungan),
`paylist/containment_b.php`,
`paylist/containment_release.php`,
`paylist/cross_receipt_check.php`,
`paylist/first_delivery_guard.php`,
`paylist/paylist_apply.php`, `paylist/paylist_match.php`,
`paylist/route_inventory.php`.

- Manifest final `audit87-manifest-final.txt` 33 entri
  SHA256
  `b015b59a37bc9cf72501a6e7c6f173a7384cfb82c5fd00c5532c193bb2c469eb`
  (terverifikasi `sha256sum -c` 33/33 di container iso
  atas tree yang diuji, sebelum harness).
- Diff persis vs Audit86 `audit87-patch.diff` SHA256
  `a08d0a2c72144c3426d7937d4e2eca8eba364ab59e36dd3a4c9546a65b9b8c67`.
- `paylist/release_authority.php` SHA256
  `e56021b5b6b47aba3d463887ffc632f410fb2a8b3f83f1c75b605b578ddff4e4`;
  `paylist/route_inventory.php` SHA256
  `a21f7f6f723b7cafca4402b1ffd45e5d5e0bf5d9ff9eb46f086da0c29feb1e29`.
- Config v3 contoh + staging (placeholder/tanpa secret,
  `release_enabled=false`) disertakan; config asli tidak
  dibuat di produksi. Tanpa config terprovisi owner
  release QRIS manual disabled fail-closed.

## Integrasi — konflik dua bagian dan penyelesaiannya

1. **TLS/CA**: bagian eksekutor hanya mewajibkan
   `ssl_ca` di production host remote; bagian RO
   mewajibkan CA X509 + `ssl_verify_host` persis host
   untuk `require_tls=true` di environment apa pun.
   Gabungan memakai aturan RO untuk RO **dan writer**
   tujuan; `require_tls=false` (localhost saja) tidak
   boleh membawa ssl_ca/verify-host setengah. Koneksi
   `MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT`;
   cipher saja bukan autentikasi peer.
2. **UID disjoint vs berkas 0600**: bagian RO mewajibkan
   uid operator/backup disjoint, tetapi config/journal/
   lock 0600 satu owner membuat backup uid berbeda tidak
   bisa membaca config/menulis journal. Gabungan:
   `trusted_group_gid` wajib terpin; config 0640 grup
   terpin (group read saja), journal/lock 0660 grup
   terpin, tanpa bit other, owner euid/terpercaya,
   parent luar webroot aman + dapat dilintasi grup.
   Bit group tanpa gid persis pin = BLOCK. Takeover
   Ridwan dibuktikan sebagai uid CLI 1001 sungguhan
   (`setpriv`), bukan uid 0 yang sama.
3. **Grant RO scoped tujuan**: SELECT-only hanya skema
   tujuan yang dipin (user SELECT dua skema ditolak),
   fallback `tx_read_only` MariaDB lama dipertahankan.
4. **Account pin + closure tuple ekonomi penuh**:
   `account` per billing wajib; closure hold dari host
   eksekutor selalu memvalidasi settlement tujuan via RO
   berparameter account/skema tujuan — linkage handoff
   `audit87_handoff` (kompatibel 86/85), operasi settled
   + hash tuple, tuple ekonomi persis reservasi origin
   termasuk aktor asli, ikatan pelepasan/bukti
   terkonsumsi idtrx, log matched/applied + catatan
   tuple, payment PAID nominal harapan, pemasukan tepat
   satu (tagihan dasar/tipe qris/layanan; topup
   `pemasukan_hotspot`) — sebelum closure, outcome
   journal ada atau hilang. Mismatch = closure ditolak
   UNKNOWN `applied=null`, hold lestari.
5. **Label keputusan divergensi**: kegagalan koneksi/
   grant RO pada scan divergensi journal-DB kini
   `BLOCK_PIN_MISMATCH`, journal rusak `BLOCK_JOURNAL`,
   marker DB tanpa reservasi `BLOCK_JOURNAL_DIVERGED`
   (sebelumnya semua berlabel diverged).
6. **Inventaris rute** union: authority_id, tujuan
   enabled, environment, fault injection, active_role,
   ssl_ca RO+writer per billing, account pin hadir,
   uid disjoint, grup terpin, digest — tanpa secret;
   `actual_route_proven=false` jujur.

Kontrol bagian eksekutor utuh: eksekutor tetap
warganet memproses tujuan v2New lewat writer terpin di
bawah lock/journal yang sama (tanpa toggle), tujuan
disabled karantina durabel SLA ≤24 jam, non-eksekutor
CLI/web ditolak; journal genesis + rantai hash
seq/prev/record + identitas device/inode journal/lock
terpin (hilang/diganti/terpotong/rollback divergensi
marker DB = BLOCK, tidak dibuat ulang); origin-pending
ingress-visible anti-rebind duplikat selama pending dan
sesudah commit tujuan sebelum closure; UNKNOWN
tri-state `applied` true/false/null durabel +
rekonsiliasi koneksi segar; takeover backup teraudit
tanpa mengubah aktor tuple DB asli. Kontrol bagian RO
utuh: CA salah/hostname SAN salah/symlink/mode longgar/
bukan X509 BLOCK, fault injection hanya staging
eksplisit, restore dump staging aktual ke iso, ingress
hold/antrean, rollback audit80 persis berkas + absent
manifest.

## Hasil uji — harness gabungan HTTP terisolasi

Runner `audit87-run.sh` di laptopgrt2: container
MariaDB iso `a87-db-iso` 172.21.0.87 (CA fixture SAN IP
itu, MariaDB 10.11.14, zona +07:00) + container harness
berbagi netns yang sama (firewall staging tidak
diubah), DB iso `a87x_wg_iso`/`a87x_v2_iso` fase
eksekutor + `a87_wg_iso`/`a87_v2_iso`/`a87_restore_iso`
fase RO, RO SELECT-only per skema + writer DML scoped
per skema, HTTP SAPI asli `php -S` instance terpisah
per billing, CLI termasuk uid 1001. Lint PHP 8 berkas
berubah + 2 harness PASS; manifest 33/33 sebelum
harness. Log mentah lengkap
`audit87-harness-final.log` SHA256
`6a1bdb29457d00de31c5b04709a5b3c78a8fbee1c20fd267a9ef9ca1e2673318`:
**fase eksekutor PASS=61 FAIL=0, fase RO PASS=47
FAIL=0, gabungan 108/0**, rc=0, selesai
2026-12-18T07:12:56+07:00. Cleanup terverifikasi:
container iso sisa 0, salinan host
`/root/audit87-integrated-work` dihapus sisa 0,
918/919/920 lestari semua DB iso. Restore fase RO:
dump `warganet_staging` aktual 5.926.827 byte diimpor
55 dtk, tabel 96, paylist_log 3110, payment 1159,
pemasukan 1273, antrean 3051 id persis sha256
`ea9cac00c075723d6a63dbfae60234d8af93dca06697b688078421433b1ae183`,
trigger 74. Konkurensi eksekutor tujuan v2:
`lock_wait_ms` penunggu 1462 ms, tepat satu kredit,
non-eksekutor konkuren ditolak.

Run gagal integrasi dicatat apa adanya: run1 eksekutor
60/1 + RO 42/5 (zona waktu container iso UTC membuat
notif fixture tampak masa depan terhadap `received_at`
DB; label `BLOCK_JOURNAL_DIVERGED` untuk kegagalan RO —
keduanya diperbaiki, label di kode); run2 eksekutor
60/1 + RO 46/1 (zona DB belum +07:00; catatan grant
belum menyebut SELECT-only — diperbaiki); run final
108/0 di atas atas tree+manifest final. Harness bagian
sebelum integrasi 58/0 + 46/0 tidak dijumlahkan sebagai
bukti gabungan; bukti gabungan hanya 108/0 ini.

Hash mentah artefak: harness eksekutor
`88f8dc9efdc5b30f0192e39f0bd40a7e890a82587930ca4e182636e8179e8d7f`,
harness RO
`532056cc9e843931d9c86227300d21c82256f13cc130c4e8506ec735556211e0`,
runner
`3d23195c0253def64f2babf526959a4fb519707eaf2b6a3a56d79dd1299f99c9`,
config contoh
`6db714aab2735dad3204d32ddfb416d5d5a79ac90ba55f189955630f039a31e2`,
config staging
`55bed2d7d11b1a79f5ea805c052d1c49525f892c654e0de499f61e9f95129c88`.
Paket publish tersanitasi: password/secret fixture
harness/runner/log diganti REDACTED (hash tersanitasi
berbeda dari hash mentah); scan secret hanya placeholder
+ REDACTED, tidak ada secret asli.

## Register + residual

Register kumulatif `register-kumulatif.md`: PASS
staging gabungan; FAIL paritas bayarQR jalur release
(tree deV2 aktual tanpa berkas otoritas); BLOCKED
provisi config/RO/writer/CA/grup/UID antar-host,
verifikasi account pin tree aktual, rute/device aktual,
GO owner; NOT RUN restore backup produksi, jeda legacy
produksi, rollback audit80 produksi, merge/pilot/
capture. Keputusan owner operator Izzudin, backup
Ridwan, eksekutor warganet tercatat bukan GO/bukan
provisi. Shared lock/journal terbukti hanya satu
filesystem/container staging; antar-host production
belum terbukti — release production tetap disabled
sampai journal/lock bersama persis atau
executor-host-only diprovisikan terbukti. Journal append
memverifikasi seluruh rantai (volume operator).
