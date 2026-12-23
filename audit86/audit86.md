# Audit86 — Origin identity stabil + eksekutor terpusat + unknown commit + audit/config durabel + RO SELECT-only TLS + drill restore/rollback hold segar, harness PASS 74/0, NO-GO/HOLD

**Tanggal:** 18 Desember 2026 WIB (harness final
05:22–05:24 WIB).
**Status: PASS staging terisolasi terarah atas tree
audit86; NO-GO/HOLD, RELEASE HOLD, bukan izin membuka
jendela, bukan izin merge/release/deploy/pilot.**
Menjawab re-audit independen Audit85
`review-7822722344.txt` butir 1–6. Basis salin
`audit85-work/final` ke `audit86-work/final` (33 berkas).
Produksi tidak dipatch, tidak ada DDL baru, tidak ada
pembayaran nyata; fixture sintetis saja di staging
terisolasi laptopgrt2. Tanpa merge/pilot/capture/replay/
kirim live/charge dari catatan ini. Containment B tetap
ON, checkout OFF, B14/CAPTURE false, D35 OFF,
`min_writer_version=1`, Tripay deferred, registry lintas
DB umum tetap deferred, baris 918/919/920 lestari.
Regresi besar audit85 (246) TIDAK diulang sesuai arahan
terarah; hanya harness audit86 di bawah.

## Paket — tree `audit86-work/final` (33 berkas)

8 berkas diubah, tanpa DDL baru, tanpa berkas baru:
`paylist/release_authority.php` (inti),
`paylist/containment_b.php`, `paylist/containment_release.php`,
`paylist/cross_receipt_check.php`,
`paylist/first_delivery_guard.php`, `paylist/paylist_apply.php`,
`paylist/paylist_match.php`, `paylist/route_inventory.php`.

- Manifest final `audit86-manifest-final.txt` 33 entri
  SHA256
  `6b11786af66cc226409fc44d33e37353cb044a790277d36ca2e502a6f1572b33`
  (terverifikasi `sha256sum -c` 33/33 di container staging
  atas tree yang diuji, sebelum harness).
- Diff persis vs Audit85 `audit86-patch.diff` (1963 baris,
  8 berkas) SHA256
  `655cfe809d1077cf9e58707380549b7a4b5d60cac9f97d488186c244057f272a`.
- `paylist/release_authority.php` SHA256
  `3955dfc6e0f60f809452f7f1f8dbf4519df9b6038ed33e990c9cecb53cb347bd`.
- Contoh config v2 (placeholder, bukan secret)
  `release-authority.config.example.json` SHA256
  `9d568e91cbf449241663b341780318603b5f3e54cce524dace4e24a2b3553e2e`.
  Config asli TIDAK disertakan paket dan TIDAK dibuat di
  produksi: tanpa config yang diprovisikan owner, release
  QRIS manual disabled fail-closed (cek 1a–1b).

## Perbaikan per butir re-audit

### 1. Origin identity stabil
- Reservasi durabel `origin_reservation` di audit JSONL
  bersama SEBELUM settlement, di bawah lock otoritas,
  berdasar origin billing/log/dedupe
  (`origin_hash=sha256(billing|log_id|dedupe)`), bukan
  hash bukti. Tuple immutable: evidence_sha256, provider,
  paid_at, amount, destination billing/payment/target
  (target diturunkan payment DB sendiri). Origin sama
  tuple berbeda = `BLOCK_ORIGIN_CONFLICT` nol kredit
  baru, termasuk release lokal atas origin yang sudah
  tereservasi handoff; tuple identik = idempoten.
- Dedupe lokal handoff `audit86-handoff:<origin_hash>`
  (stabil lintas bukti), payload `audit86_handoff`
  berlinkage origin persis.
- Closure crash-safe tepat satu efek: outcome audit
  hilang direkonsiliasi dari reservasi + ledger billing
  tujuan via RO; audit closure hilang sesudah CAS
  dilengkapi tepat satu catatan; closure ulang tuple
  sama idempoten; handoff ulang sesudah closure
  idempoten tepat sekali (cek 5a–5k).

### 2. Konkurensi + eksekutor terpusat
- Config v2 `executor_billing` wajib; jalur release
  (web+CLI+handoff) billing non-executor ditolak keras
  `BLOCK_NON_EXECUTOR` nol kredit (cek 2b/2b2). Closure
  hold asal (nol kredit) tetap di billing asal.
- Sesi/proses independen: dua proses CLI independen
  dengan row-lock DB deterministik membuktikan overlap
  lock otoritas (`lock_wait_ms` penunggu 1463 ms pada run
  final, tercatat di audit + hasil), tepat satu kredit;
  dua sesi web independen (ID + save_path terpisah)
  konkuren tepat satu kredit (cek 3a–3d).
- Reentransi hanya tuple identik persis; bersarang tuple
  berbeda `BLOCK_REENTRANCY` (cek 3e).
- Catatan jujur: harness mengganti `executor_billing`
  antar fase (wg lalu v2) hanya untuk menguji kedua
  arah di iso; produksi eksekutor tetap satu pilihan
  owner (BLOCKED di register). Lock flock tetap mensyaratkan
  filesystem bersama config `shared_filesystem=true`.

### 3. Unknown commit
- Helper `paylist_release_authority_commit()` dipakai
  commit reservasi (containment + resolve/forcematch/
  manual-release) dan commit apply saat otoritas aktif.
  Ack hilang = `UNKNOWN_COMMIT`, `applied=null`
  eksplisit di hasil dan outcome audit, tidak pernah
  klaim nol kredit dari exception; rekonsiliasi tuple
  persis di bawah lock yang sama; retry hanya tuple
  identik, tuple berbeda konflik origin.
- Injeksi ack hilang hanya CLI + config
  `allow_fault_injection=true` + env
  `PAYLIST_AUDIT86_INJECT_COMMIT_N` (default mati):
  commit reservasi hilang → UNKNOWN lalu retry identik
  tepat sekali; commit apply hilang → direkonsiliasi
  tepat sekali (cek 4a–4f).

### 4. Audit/config durabel
- fsync wajib: fungsi fsync tidak ada/gagal = BLOCK;
  `json_encode` dicek; fwrite penuh + fflush + fsync +
  readback persis + fsync direktori berkas baru; baris
  audit rusak = BLOCK fail-closed.
- Ownership/mode/symlink/parent config/lock/audit
  terverifikasi (reguler, bukan symlink, mode tanpa bit
  group/other, owner euid/`trusted_owner_uid`, parent
  luar webroot tidak group/world-writable); path
  config/lock/audit wajib berbeda (cek 2g–2k).
- Aktor CLI terikat allowlist uid per aktor
  (`cli_actor_uids` operator+backup wajib); operator +
  backup bernama berbeda wajib, placeholder ditolak
  (cek 2c–2f).
- Digest config di setiap catatan audit; config dibaca
  ulang di bawah lock, digest berubah =
  `BLOCK_CONFIG_CHANGED`. Unlock + tutup koneksi RO
  tepat sekali di `finally` semua jalur.

### 5. RO least-privilege
- Blok `ro` wajib tiap billing, tanpa fallback koneksi
  primer; pin hostname wajib; timeout koneksi/baca;
  verifikasi `CURRENT_USER`, sesi
  `transaction_read_only=1`, grant SELECT-only scoped
  skema pin (USAGE+SELECT saja, `*.*` SELECT ditolak,
  grant ALL ditolak cek 2o), pin schema/server_id/hostname.
- TLS: `require_tls` eksplisit wajib; host remote wajib
  true, false hanya localhost (cek 2m/2q). Iso memakai
  `require_tls=true` sungguhan ke MariaDB staging
  (`Ssl_cipher` terverifikasi kode) dengan user harness
  SELECT-only scoped `a86_ro` (cek 2r); password salah /
  RO hilang BLOCK fail-closed (cek 2l/2p). `ssl_ca`
  opsional untuk autentikasi server; tanpa CA transport
  terenkripsi tetapi identitas server hanya pin DB.

### 6. Drill restore/rollback/rute/antrean
- Restore sintetis terisolasi mekanisme aktual: dump
  skema+data wg iso → import DB `a86_restore_iso`
  terpisah; log 13/13, pemasukan 6/6, antrean 7 id sama,
  918/919/920 lestari (cek 6a–6b). Ini mekanisme iso,
  BUKAN restore drill produksi (register BLOCKED/NOT RUN).
- Inventaris rute read-only atas tree wg + restore:
  nol tulis terverifikasi hitungan, executor/digest
  config terbaca tanpa secret, `actual_route_proven=false`
  rute device aktual UNKNOWN jujur (cek 2a/6c).
- Rollback hold segar eligible (bukan fixture sudah
  lunas): ingress eksternal stub 503 → swap penuh tree
  audit85 + jeda → retry ditahan durabel nol kredit,
  release rollback disabled (config v2 tidak dikenal
  audit85), web 409 → pulihkan audit86, antrean id sama
  lestari, release tepat sekali (cek 7a–7j).

## Hasil uji persis — harness terarah atas tree final

Runner `audit86-run.sh` SHA256
`24927844a0a6cbaebcb050f80e7dcbeb78fe0d944eb41b4e91a6fe184954feaa`
di laptopgrt2, container `warganet-staging`, DB iso
sintetis `a86_wg_iso` + `a86_v2_iso` + `a86_restore_iso`
(skema klon staging tanpa data), user RO SELECT-only
scoped, HTTP SAPI asli `php -S` dua instance sesi
terpisah. Lint PHP 8 berkas berubah + harness PASS;
manifest 33/33 PASS sebelum harness. Log mentah lengkap
`audit86-harness-final.log` SHA256
`e0c2867b0b069b75f3725be3e4bac22bd77752e83c92d85334769bf94de92424`
(**74 PASS, 0 FAIL**, rc=0; harness
`audit86-harness.php` SHA256
`00dd49e239c7bda61ebf2d1109ebe55d3b5b2c3fb4ba8d93f12998fdfa941b16`).
Cleanup terverifikasi: DB iso sisa=0, user RO sisa=0,
berkas container sisa=0, salinan host `/root/audit86-work`
+ tarball dihapus sisa=0. Baris 918/919/920 lestari
kedua DB iso.

Run gagal sebelumnya dicatat apa adanya: run1 71 PASS /
3 FAIL (env injeksi ack hilang menempel ke `cd`, bukan
php — harness diperbaiki); run2 73 PASS / 1 FAIL
(outcome audit `applied=null` tertelan `?? false` —
kode diperbaiki, manifest diperbarui); run final di
atas 74/0 atas tree+manifest final.

## Register

Register PASS/FAIL/BLOCKED/NOT RUN ringkas di
`register-f0.md`: staging terarah PASS; operator/backup
bernama, pilihan eksekutor, provisi config/RO antar-host,
restore drill aktual produksi, rute/device aktual,
jeda legacy eksternal, rollback audit80 penuh, dan GO
owner tetap BLOCKED/NOT RUN keputusan owner. SLA
rekonsiliasi usulan ≤24 jam. Nama orang tidak dikarang.

## Batasan jujur

- PASS ini staging terisolasi satu host/filesystem
  bersama; bukan bukti produksi, bukan izin jendela.
- Eksekutor terpusat berarti release hanya di satu
  billing pilihan owner; billing lain ditolak keras
  sampai owner memutuskan eksekutor + provisi config.
- Reservasi origin di audit bersama adalah kontrol
  operator terpusat, bukan registry lintas DB umum
  (tetap deferred); audit bersama wajib filesystem
  bersama yang sama untuk kedua billing.
- TLS RO iso terenkripsi + pin identitas DB; autentikasi
  sertifikat server produksi wajib `ssl_ca` owner.

Paket publish `audit86-publish/audit86/` berisi audit86.md,
register-f0.md, manifest, patch diff, config contoh,
runner + harness + log final tersanitasi (password fixture
RO/notify diganti REDACTED; hash berkas tersanitasi beda
dari hash mentah di atas). Scan secret paket publish:
hanya placeholder owner + REDACTED fixture, tidak ada
secret asli. Belum dipublish/diposting.
