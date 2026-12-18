# Audit89-B — journal backup/restore + web CLI-only, staging iso PASS 39/0

Tanggal: 18 Des 2026, harness final 11:32 WIB di laptopgrt2.
Status bagian ini: **PASS staging terisolasi; keseluruhan tetap
NO-GO/HOLD, RELEASE HOLD** (bukan izin merge/release/deploy/
pilot/membuka jendela). Produksi tidak disentuh/dipatch, deV2
live tidak disentuh. Basis: `final/` audit89 (tree audit88 +
bagian A mysqli-strict), bagian B diterapkan langsung ke
`final/` yang sama lewat `journal-web-build.py` (reproduksibel,
assert jumlah penggantian). Owner setuju executor-host-only +
CLI-only.

## Perubahan kode (6 berkas, `journal-web.patch`)

`final/bayarQR/release_authority.php` =
`final/paylist/release_authority.php` persis
(sha256 `2b76bac6…ff8e0`):

1. **CLI-only di otoritas**: `paylist_release_authority_actor_ok`
   menolak SAPI non-CLI dengan keputusan `BLOCK_CLI_ONLY`
   sebelum lock/journal/settlement, walau aktor bernama benar.
   Keputusan diteruskan `run`/`check_only`/`handoff_close`
   (handoff/destination-direct lewat `run`). Init journal juga
   CLI-only. Notify tidak lewat otoritas: karantina tetap jalan.
2. **Endpoint web diblok**: `qris_rematch.php` +
   `paylist_rematch.php` sesudah sesi+CSRF+role lulus menjawab
   403 `BLOCK_CLI_ONLY` untuk semua aksi (manual-release/
   forcematch/resolve/rematch — rematch polos tidak lewat
   otoritas, jadi endpoint wajib diblok, bukan hanya aktor).
3. **Journal backup CLI** (`containment_release.php
   --journal-backup=PATH --actor=...`, kedua tree): operator/
   backup terdaftar + uid allowlist disjoint, di bawah lock
   otoritas, salinan persis + manifest JSON (authority/genesis/
   seq/head/records/bytes/file_sha256/sumber inode/aktor),
   `xb` tidak menimpa, fsync berkas+direktori, 0660 grup
   authority, path absolut di luar webroot parent aman, bukan
   config/lock/audit path. Verifikasi ulang rantai salinan
   sebelum manifest; gagal = salinan dihapus.
4. **Journal restore CLI** (`--journal-restore=PATH`, operator
   saja): hanya `release_enabled=false`, di bawah lock yang
   sama. Kandidat diverifikasi **sebelum swap**: rantai
   seq/prev/hash + authority + genesis persis pin, manifest
   persis head/seq/hash, tidak stale terhadap journal aktif
   valid (head aktif wajib ada persis pada seq-nya di kandidat;
   prefix lebih pendek/cabang lain = `BLOCK_JOURNAL_STALE`),
   dan divergensi journal–DB kandidat (marker/ops origin_hash
   kedua billing wajib punya reservasi kandidat;
   `BLOCK_JOURNAL_DIVERGED`). Stale/divergen = ditolak, journal
   aktif tidak disentuh, tidak ada quarantine/temp. Swap
   temp→audit path, berkas lama dikarantina
   `cross-audit.jsonl.quarantine-<ts>-<pid>`; hanya satu berkas
   di audit path (tidak ada old/new bersamaan). Hasil restore
   mengembalikan `journal_identity` inode baru genesis sama;
   config pin lama membuat release tetap BLOCK sampai owner
   re-pin.
5. **Journal reconcile CLI** (`--journal-reconcile`): boleh
   `release_enabled=false`, di bawah lock: rantai + identitas
   terpin + divergensi DB. Lulus = syarat enable, bukan enable.
6. **No blank genesis**: init journal ditolak bila genesis
   authority sudah terpin established (bukan nol), walau berkas
   audit kosong/absen dan release disabled. Jalur pulih hanya
   restore backup terverifikasi + re-pin + reconcile.

Prosedur Fase 1 (operator host eksekutor): backup berkala CLI
ke direktori luar webroot grup authority (jadwal + salinan
off-host = provisi owner, belum ada); bencana journal:
`release_enabled=false` → `--journal-restore` → pin
`journal_identity` hasil restore ke config → `--journal-
reconcile` lulus → `release_enabled=true`. Restore tidak
pernah meng-enable sendiri.

## Bukti harness — PASS 39 FAIL 0

`journal-web-harness-final.log` sha256 `1f67534f…92e7`
(rc=0, cleanup container a89j sisa 0, lint_fail=0). Topologi
iso laptopgrt2: MariaDB iso 172.21.0.89 TLS CA fixture,
skema wg schema-only `warganet_staging` + skema v2 deV2 +
DDL tuple qris, tree wg audit87 dioverlay `final/paylist`,
tree v2/executor `final/bayarQR`, HTTP SAPI asli (php -S)
kedua billing + CLI. Fixture sintetis; 918/919/920 lestari
kedua DB. Run1 `journal-web-run1.log` PASS 31 FAIL 4
dipertahankan: warning `Undefined array key 2` (actor_ok
sukses tanpa elemen keputusan) merusak JSON CLI walau
settlement benar; diperbaiki return 3-elemen, run2 final
39/0 termasuk uji stale-divergensi tambahan.

Lulus antara lain: genesis CLI; notify karantina ambiguous
nol auto-apply; web manual-release/forcematch/rematch bayarQR
+ manual-release/rematch paylist semua 403 `BLOCK_CLI_ONLY`
nol kredit journal tidak bergerak; CLI release tujuan v2new
PAID tepat sekali ×4; backup manifest head persis 0660 +
timpa ditolak + reconcile lulus; restore saat enabled BLOCK;
**stale**: backup pra-release2 direstore sesudah release2
`BLOCK_JOURNAL_STALE` journal aktif utuh tanpa quarantine/
temp, dan journal aktif hilang + backup pra-release4
`BLOCK_JOURNAL_DIVERGED` (marker v2new origin_hash tanpa
reservasi kandidat) journal tetap absen; backup segar →
journal hilang → restore saat lock dipegang
`BLOCK_LOCK_BUSY` (tidak ada old/new bersamaan) → restore ok
inode baru genesis sama → sebelum re-pin release BLOCK pin
nol kredit → re-pin + reconcile (disabled) lulus → enable →
release PAID sekali; **blank genesis**: berkas kosong + init
ditolak tetap kosong → restore backup mengganti, lama
dikarantina, reconcile lulus; notify + web BLOCK akhir
lestari; identity rantai head akhir terverifikasi.

## Artefak

- `journal-web.patch` sha256 `e5cafe29…64b` (diff B murni:
  basis audit88+A untuk authority, audit88 bayarQR /
  audit87 paylist untuk containment/rematch).
- `journal-web-build.py` `1777f754…c3a`,
  `journal-web-harness.php` `cf7361f3…263`,
  `journal-web-run.sh` `e4bff523…8ad`.
- Berkas berubah: authority `2b76bac6…ff8e0` (×2 identik),
  `qris_rematch.php` `85766a75…4f4`,
  `paylist_rematch.php` `866d9098…e08d`,
  containment bayarQR `bc778506…47b`, paylist `1413ca4f…724`.

## Residual / NOT RUN

- Jadwal backup journal + salinan off-host + retensi di host
  eksekutor produksi: belum diprovisikan (Fase 1 sesudah GO).
- Restore mensyaratkan lockfile + config utuh terpin; lock
  hilang/rusak = BLOCK terpisah, prosedur re-provisi lock
  belum dibuktikan.
- Scan divergensi warisan audit87 `LIMIT 500` tanpa urutan:
  marker >500 bisa lolos scan; stale-vs-aktif menutup kasus
  journal aktif valid, kasus journal hilang + marker sangat
  banyak tetap residual.
- UI web operator akan menerima 403 CLI-only (disengaja
  keputusan owner); antrean karantina dibaca/dilepas CLI
  `containment_release.php --list`/release host eksekutor.
- Provisi produksi executor-host-only, rute/device aktual,
  restore backup produksi, GO owner: tetap BLOCKED/UNKNOWN
  seperti register audit88. Containment B ON, checkout OFF,
  B14/CAPTURE false, D35 OFF, Tripay deferred.
