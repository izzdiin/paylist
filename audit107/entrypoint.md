# Audit107-B — Entrypoint safety closure (provision-a107.py)

Status: IMPLEMENTED + VERIFIED-iso (narrow). NO-GO/HOLD tetap;
produksi/staging live TIDAK dimutasi; tidak publish/post.
Menjawab re-audit audit106 `7877197216` butir entrypoint
safety. Basis: salinan `provision-a106.py` audit106
(sha256 `133d584d…`), pin kandidat/fingerprint/rendered,
grant restricted, dan namespace env `A106_*` dipertahankan.

Artefak:
- `provision-a107.py` sha256
  `0667b9e9e35bcfd944a41c8212e27aad36a81c97f57b02af96d753b0c6637a2d`
  (1280 baris)
- `run-a107.sh` sha256
  `28d809599101bde6de7c1dc36ed3c1b30380b154a36664caf690b7c2a5d925cb`
- `run3.log` sha256
  `3de9d2d572f3bbba3f25b34fdea921117e9955d94a3cfbb74d5788ae3cd9d41c`
  — **PASS=41 FAIL=0** (dieksekusi 2026-12-20 07:21–07:26 WIB,
  laptopgrt2). `run1.log` 23/16 dan `run2.log` 28/12 adalah
  run gagal yang akar masalahnya di bawah; bukan bukti pass.

## Perbaikan vs a106

1. **Render sebelum mutasi.** `run_provision`: verifikasi pin
   kandidat → `render_and_verify_both` menghitung + memverifikasi
   pin kedua delta ter-render → identity + klasifikasi kedua
   target → baru mutasi pertama. Di a106 render/check delta
   target pertama terjadi sesudah CREATE/UNLOCK/GRANT.
2. **Locked-until-both-pass.** Semua akun kandidat baru dibuat
   `REQUIRE SSL ACCOUNT LOCK` (a106: hanya definer; role lain
   dibuat lalu di-UNLOCK eksplisit sebelum postcondition).
   Grant + delta dipasang dalam keadaan terkunci; postcondition
   exact per target (`verify_exact`) wajib lolos kedua target
   + `--gate-held` sebelum aktivasi apa pun. Gagal di tengah =
   `PROVISION-PARTIAL-HELD`, target selesai tetap terkunci,
   held-check dilaporkan, tidak ada unlock.
3. **Control state eksplisit.** Default provision berakhir
   `CONTROL_STATE=locked-held`. Unlock non-definer hanya
   `--activate` + `--gate-held` (cutover terencana); definer
   tetap terkunci sesudah aktivasi. Aktivasi gagal di tengah:
   rollback lock yang sempat ter-unlock pada run itu +
   verifikasi; rollback gagal = `PARTIAL-ACTIVE` eksplisit +
   arahan recover-park. State aktivasi parsial / parked tanpa
   `--activate` = BLOCK nol mutasi.
4. **Existing exact tanpa reset.** Klasifikasi state sah:
   `fresh | locked-exact | locked-parked | active-exact |
   active-parked`. Exact = grant efektif tabel/kolom/proc
   persis whitelist (termasuk grant di luar skema/host),
   `account_locked` eksplisit pola sah, `ssl_type='ANY'`
   (REQUIRE SSL persis), tanpa grant level-db, tanpa mapping
   role, tanpa privilege global (`mysql.global_priv` JSON:
   `access=0` persis, plugin `mysql_native_password`, kunci
   tak dikenal = BLOCK). Rerun locked/active-exact = nol
   mutasi (password/lock/SSL/grant tidak direset/disentuh).
   Parsial/drift/poison = BLOCK sebelum mutasi; bukan generic
   migrator, tidak ada auto-resume dari state tak dikenal.
   Konvergensi sah hanya `fresh + locked-exact` (interupsi
   antar-target) dan penyelesaian aktivasi/parked hanya via
   `--activate`.
5. **recover-park independen.** `--mode recover-park
   --target wg|v2|both --external-hold-confirmed`:
   identity-pinned per target (versi/server_id/hostname/
   skema/TLS), TANPA verifikasi berkas kandidat (candidate-dir
   diabaikan, boleh rusak/hilang), TANPA preflight target lain,
   TANPA PW kandidat, TANPA fingerprint. Emergency lock semua
   akun kandidat yang ada (semua host terdaftar untuk username
   persis), park notify (cabut SELECT view + EXECUTE prosedur,
   terverifikasi), drain sesi kandidat lama (`KILL CONNECTION`
   + verifikasi processlist 0), verifikasi denial efektif
   (locked eksplisit semua + nol sesi). Tidak pernah unlock,
   termasuk saat gagal. Hasil per target eksplisit
   `CONTAINMENT-OUTCOME`; rc=0 semua beres, **rc=3 PARTIAL**,
   rc=1 tidak ada yang beres. `--mode park` juga independen
   per target dengan cara yang sama (hanya cabut view/proc
   notify, tidak mengunci/membuka akun lain).

CLI ringkas:
- Provision terkunci: `--candidate-dir <dir> --gate-held`
- Cutover: `--candidate-dir <dir> --gate-held --activate`
- Emergency: `--mode recover-park --target wg|v2|both
  --external-hold-confirmed`
- Park: `--mode park --target wg|v2|both
  --external-hold-confirmed`
- Ukur re-pin: `--mode print-fingerprint|print-rendered-pin`

## Harness iso (run3, 41/0)

Dua MariaDB docker disposable di laptopgrt2 (wg `11.8.9`,
v2 `10.5.28`, network `a107-net` 172.41.0.0/16, TLS verify,
akun `172.%`), skema sintetis minimal (`schema-iso.sql`
audit106 + stub tabel grant dari `grants_for`). Salinan
harness provision di-re-pin terukur (target/fingerprint
fresh+provisioned/rendered/manifest 1 entri fixture harness);
berkas kiriman pin-nya tidak diubah. Secret acak per run,
tidak dicetak. Cakupan narrow sesuai tugas, bukan rerun
composed audit106:

- Render pin mismatch target kedua → BLOCK, nol akun kedua
  target; kandidat tamper → BLOCK sebelum koneksi; tanpa
  `--gate-held` → BLOCK nol mutasi.
- Target kedua unavailable di preflight → wg nol mutasi;
  unavailable saat `--activate` → wg tidak ter-unlock.
- Postcondition gagal tahap wg → wg 6/6 terkunci, v2 nol
  akun; tahap v2 → 12/12 terkunci held. Login pw-benar
  ditolak sebelum aktivasi, diterima sesudah; definer tetap
  ditolak.
- Rerun locked-exact dan active-exact: snapshot
  auth/lock/SSL/grant identik (nol reset).
- Interupsi antar-target (v2 direset fresh manual): wg tetap
  held, konvergensi ke locked-exact kedua target.
- Poison grant ekstra / SSL hilang / privilege global
  (`access=1`) → BLOCK nol perubahan, tetap terkunci.
- Aktivasi parsial simulasi: default BLOCK nol mutasi,
  diselesaikan hanya `--activate`.
- Emergency: sesi writer lama hidup + v2 mati + kandidat
  rusak → wg contained (terkunci 6/6, parked, sesi terdrain
  0, denial efektif), hasil PARTIAL rc=3; v2 menyusul
  contained; tanpa external-hold BLOCK tanpa unlock.
- Parked default BLOCK; unpark hanya `--activate`; park wg
  independen saat v2 mati, grant view v2 utuh.

Run gagal sebelumnya (akar masalah, sudah diperbaiki):
run1 23/16 — allowlist kunci `global_priv` terlalu sempit
(bentuk nyata 11.8.9 memuat plugin/authentication_string/
ssl_*/x509_*/version_id; privilege global = bitmask
`access`). run2 28/12 — harness salah mengukur pin
provisioned v2 dari state fresh; diperbaiki pengukuran dua
tahap. Keduanya fail-closed (akun tetap terkunci), bukan
false-pass.

Cleanup terverifikasi sesudah run3: container a107 = 0,
network a107-net = 0, `/root/audit107-work` di laptopgrt2
dihapus (sisa 0); container staging yang sudah ada tidak
disentuh.

## Residual / batas bukti

- Pin di berkas kiriman masih pin fixture iso audit106;
  staging apply wajib re-pin target/fingerprint/rendered
  staging persis di bawah GO owner terpisah (butir target
  identity audit107 lain). Harness membuktikan logika
  entrypoint pada skema sintetis + pin harness, bukan
  fingerprint skema staging nyata.
- Exact existing tidak membuktikan custody password akun
  existing (password tidak dibaca/direset); aktivasi akun
  existing mengandalkan custody operator.
- `--gate-held` / `--external-hold-confirmed` adalah
  penegasan operator (control state eksplisit), bukan bukti
  teknis external hold/drain callback+worker; verifikasi
  hold eksternal aktual tetap butir terpisah.
- Interupsi di tengah delta satu target (fingerprint bukan
  fresh/provisioned) = BLOCK + recover-park containment,
  bukan auto-resume (sesuai auditor: BLOCK locked adalah
  containment yang dapat diterima).
- Aktivasi parsial yang rollback-nya juga gagal belum
  diinjeksi di harness (jalur kode ada + laporan eksplisit);
  containment-nya recover-park per target reachable yang
  teruji.
