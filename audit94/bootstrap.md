# Audit94-B bootstrap BLOCK — staging iso 19 Des 2026

Status: **PASS terarah lokal 35/0 + PHP asli iso laptopgrt2
11/0**; keseluruhan Paylist tetap **NO-GO/HOLD, RELEASE
HOLD/OFF**. Bukan GO/merge/deploy/jendela. Produksi tidak
disentuh, nol dispatch live, nol pembayaran nyata. Menjawab
re-audit audit93 `review-7847884031.txt` gate 2 saja
(checkpoint bootstrap vs established recovery). Basis audit93:
sink `cd530dd7…827c4`, authority kedua tree `b0db9ba2…f7d9a6`.
Artefak di `bootstrap/` (sink/client/authority kedua tree/
patch vs audit93/repro/harness/log).

## Invariant + acceptance (ditulis sebelum patch)

1. Store established hilang/kosong = BLOCK, tidak auto-create,
   tidak re-bootstrap; pulihkan riwayat tepercaya off-host.
2. Bootstrap hanya eksplisit satu kali terpin identitas
   provisi, genesis-only untuk store kosong.
3. Kandidat journal lama tail>0 ke sink kosong = BLOCK,
   nol kredit; prefix sah yang benar-benar ada tetap boleh
   suffix-recovery.
4. Config lama tanpa pin provisi = BLOCK, termasuk
   `release_enabled=true`; binary lama tidak boleh terdeploy
   (pin hash persis di bawah, release tetap OFF).
5. UNKNOWN/ambigu tidak berubah jadi kredit; CAS tetap
   mempercayai predecessor eksekutor terautentikasi HMAC —
   bukan verifikasi independen isi journal penuh terhadap
   pemegang kunci jahat (dinyatakan apa adanya).

Reproduksi baseline audit93 (`bootstrap/repro-audit93.log`):
store established seq1 dihapus → sink restart auto-create
kosong → kandidat lama genesis..outcome seq2 ter-push ter-ack,
kredit iso 1. **REPRODUCED** sebelum patch.

## Perubahan (satu akar masalah, diff minimal)

- `bootstrap/checkpoint_sink.py` `e27e9963…a3f20a`: config
  sink wajib `provisioning{mode: bootstrap_genesis|established,
  provision_id, authority_id, genesis_sha256}` persis —
  config lama tanpa pin BLOCK start. Direktori store wajib
  `0700` bukan symlink; store/lock/marker reguler bukan
  symlink tanpa bit grup/other. `bootstrap_genesis` belum
  established: store hilang dibuat kosong eksplisit, kosong
  pra-provisi diterima, append pertama hanya genesis seq0
  (CAS audit93), marker established persisten
  `<store>.established.json` 0600+fsync ditulis **sebelum**
  ack genesis (bootstrap terkonsumsi satu kali walau config
  belum dibalik; gagal marker = poisoned tanpa ack, restart
  verifikasi rantai + tulis marker, retry dedupe).
  Established (mode config **atau** marker ada): store
  hilang/kosong BLOCK start sebelum membuat berkas apa pun,
  store tidak dibuat ulang. Store non-empty terverifikasi +
  marker belum ada (genesis run sebelumnya terputus / admin
  membalik established sesudah restore riwayat tepercaya):
  marker dipin sebelum melayani. Latest/ack bertanda HMAC
  kini memuat `provision_mode/provision_id/established`.
- `bootstrap/merged-final/{paylist,bayarQR}/release_authority.php`
  `c88fd4d1…72148` identik kedua tree: config checkpoint
  wajib pin provisi yang sama persis authority+genesis —
  validate dipanggil selalu bila blok checkpoint ada, absen
  + release enabled sudah BLOCK audit93, jadi config lama
  BLOCK walau `release_enabled=true`. Latest: verifikasi
  pin dalam tanda HMAC; signed-empty hanya diterima
  `bootstrap_genesis` belum established di kedua sisi,
  selain itu `empty=false` BLOCK keras. Recovery:
  `paylist_checkpoint_empty_sink_gate()` — sink kosong hanya
  journal tail seq0 pada bootstrap eksplisit; kandidat lama
  tail>0 / established = `BLOCK_CHECKPOINT_BOOTSTRAP`
  sebelum push apa pun, `checkpoint_pushed=0`, nol kredit.
  Ack: verifikasi `provision_id`, `established` bool, ack
  genesis wajib `established=true`.
- `bootstrap/checkpoint_client.py` `8b874096…02261`: cermin
  protokol yang sama (pin wajib, signed-empty hanya
  bootstrap, gerbang murni `empty_sink_gate`).
- Migrasi journal existing **tidak** diimplementasikan
  sebagai jalur otomatis: satu-satunya jalur adalah restore
  riwayat store tepercaya off-host + mode established
  (marker dipin saat start), atau BLOCK. Tidak ada registry
  baru, tidak ada redesign checkpoint.

## Bukti uji

- Lokal iso `python3 bootstrap/test_bootstrap94.py` →
  **35/0 rc=0** (`bootstrap/test-run.log`): bootstrap segar
  genesis-only (seq1 langsung ditolak, kandidat lama tail2
  BLOCK nol kredit iso store tetap kosong), genesis ack
  established + marker 0600, receipt_check seq1, cabang basi
  409 + retry dedupe + flock writer kedua (regresi CAS
  audit93), restart established prefix sah + suffix seq2,
  **store established dihapus → BLOCK mode established dan
  walau config bootstrap, store tidak dibuat ulang, nol
  kredit iso**, store established dikosongkan → BLOCK kedua
  mode tetap kosong, config sink lama tanpa pin / pin
  authority/genesis/provision_id salah / direktori 0755 /
  store symlink / marker provisi lain semua BLOCK, client
  established menolak signed-empty, latest pin lain BLOCK,
  gerbang murni 3 varian, paritas statis PHP kedua tree.
  Kredit iso = penghitung harness (1 hanya bila outcome
  kandidat ter-ack penuh), bukan kredit DB nyata.
- PHP asli iso laptopgrt2 `bootstrap/php-gate-run.log` →
  **11/0**: `php -l` authority+harness bersih di container
  sekali pakai `html-v2-php8` (`--rm`, mount direktori iso
  unik saja, cleanup terverifikasi direktori hilang),
  `paylist_checkpoint_config_validate` pin bootstrap/
  established sah lolos, config lama tanpa pin + pin
  authority/genesis/mode salah BLOCK,
  `paylist_checkpoint_empty_sink_gate` bootstrap tail0
  lolos, bootstrap tail2 / established tail0 / established
  tail2 / tanpa pin BLOCK. Run gagal sebelumnya dinyatakan:
  host laptopgrt2 tanpa `php` (rc=2) dan layout iso pertama
  menaruh keydir di bawah webroot semu (9/2) — keduanya
  cacat harness, diperbaiki, tidak diklaim.
- Belum dijalankan di scope B: gabungan final composed
  (marker+bootstrap+backup+ingress satu run), iso MariaDB
  dua billing dengan authority baru, suffix-recovery PHP
  end-to-end di atas prefix sah (logika prefix tidak diubah,
  teruji sink/client lokal). Itu gerbang gabungan, bukan
  diklaim PASS di sini.

## Residual gerbang (tetap BLOCKED/NOT RUN)

Provisi sink off-host nyata: host/admin sink independen
owner-approved, TLS + CA terpin, append-only storage
(chattr/object-lock), rotasi kunci, direktori store 0700
milik admin sink di host aktual, flip config kedua sisi
bootstrap→established sesudah genesis (marker menutup
celah lupa flip untuk store hilang, bukan pengganti
prosedur), pin hash persis sink `e27e9963…` + authority
`c88fd4d1…` saat deploy staging dan larangan binary/config
lama dengan release enabled. Jendela bootstrap awal sebelum
ack genesis tetap mempercayai eksekutor pemegang kunci
(butir 5 di atas). Gate 1/3/4 audit93, backup segar,
ingress hold, provisi produksi, GO owner tetap terbuka.
Release tetap OFF, Containment B ON, checkout OFF.

## Hash berkas kunci

- checkpoint_sink.py `e27e9963b5636261e29b97527be394b7217f9e13ce937179521ad7b9a3a3f20a`
- checkpoint_client.py `8b8740961b8e1ab887e8d96088f968fcef015c875e8e95f8e0222614d7b5bd68`
- authority kedua tree `c88fd4d13cc4aafa2000c0bc223075ff3ba12d0624a35684c19b70af4df72148`
- test_bootstrap94.py `3c20350f…a97ac32`, test-run.log `1b81c977…557`
- php-gate94.php `fdabb8fc…112ec2`, php-gate-run.log `f3799950…f2f6`
- repro-audit93.log `eafb6b13…fa26c`
- patch: sink `0ed18ee2…f943f2f6`, client `a8a4d2b9…bcc74`,
  authority `59db9f30…565cb0`
