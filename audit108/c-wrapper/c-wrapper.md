# Audit108 jalur C — koreksi sempit wrapper (butir 4 re-audit 7878066769)

Staging/iso saja. Produksi tidak dimutasi, tidak ada publish/posting,
tidak ada koneksi DB/server pada pekerjaan ini.

## Basis dan cakupan diff

- Basis: `audit107-publish/audit107/provision-a107.py`
  sha256 `0667b9e9e35bcfd944a41c8212e27aad36a81c97f57b02af96d753b0c6637a2d`.
- Hasil: `provision-a108.py` (1488 baris)
  sha256 `399cb56c1002ce7b2642115fbbc20703e29b74a5e24bb52b7b34e9e056b66ca6`.
- Diff hanya pada: header, `park`, `recover_park`, `activate_both`,
  gerbang `--activate` + pemanggilnya di `run_provision`, label hasil
  `run_containment`, dan teks help. Pin target/fingerprint/rendered,
  grant, delta, klasifikasi, dan namespace env A106 warisan a107
  tidak diubah (re-pin staging tetap di bawah GO owner, jalur lain).

## Koreksi

1. **Attempted sebelum unlock.** `activate_both` mencatat
   `(key, role)` ke `attempted` SEBELUM
   `set_account_lock(..., False)`. Unlock yang terpasang tetapi
   verifikasi/baca `account_locked` sesudahnya gagal tidak lagi
   hilang dari cakupan pemulihan (cacat a107).
2. **External hold ditegakkan sebelum risiko.** `--activate` kini
   wajib `--gate-held` + `--external-hold-confirmed`;
   `run_provision` menolak rc=2 sebelum verifikasi kandidat/mutasi
   apa pun bila external hold belum terkonfirmasi, dan
   `activate_both(prepared, external_hold_confirmed=...)` menolak
   sebelum unlock apa pun bila dipanggil langsung tanpa flag itu.
   Ini perubahan antarmuka cutover dari a107
   (`--gate-held --activate` saja tidak lagi cukup); plan final
   wajib memakai kedua flag. Flag tetap penegasan operator, bukan
   bukti teknis external hold aktual.
3. **Failure/unknown/interruption -> recover-park semua reachable.**
   `activate_both` menangkap `BaseException` (termasuk
   `KeyboardInterrupt` dan exception tak dikenal), menyatakan
   external hold wajib tetap (jalur ini tidak melift-nya), lalu
   menjalankan `recover_park` pada kedua target, semua principal,
   termasuk `attempted` dan target `previously_active`
   (active-exact yang semula dilewati aktivasi). Kegagalan recovery
   satu target tidak menghentikan target lain.
4. **Partial/unknown jujur.** Klaim "recover-park kedua target
   terverifikasi (semua principal reachable terkunci, notify
   parked, sesi kandidat=0)" hanya bila kedua `recover_park`
   mengembalikan `contained`. Selain itu
   `PARTIAL/UNKNOWN ... TIDAK diklaim kedua target held`, target
   gagal/unknown dianggap mungkin aktif sampai recover-park
   independen terverifikasi lock+sesi. Label containment a107
   `FAILED-HELD` diganti `FAILED-UNKNOWN`.
5. **`recover_park` tidak berhenti di kegagalan pertama.**
   Enumerasi/lock principal lain, `park`, drain sesi, dan
   verifikasi akhir lock+sesi tetap dicoba walau satu langkah
   gagal/unknown (termasuk park gagal tidak lagi membatalkan
   drain, cacat a107). Semua error dikumpulkan; `contained`
   hanya bila semua principal terdaftar terverifikasi terkunci,
   park terverifikasi, dan sesi kandidat terverifikasi nol.
   `park` juga mencoba REVOKE sisanya bila satu REVOKE gagal.
   Jalur pemulihan tidak pernah unlock.

## Harness disposable

- `harness-a108.py` sha256
  `4ad3a8d45c7f3d89bdafbeacb1898202c44bbc0e27e4deabe1e2aae663cc6df3`,
  log `harness-a108.log` sha256
  `2f7d8a55ac791ca501b50d95584c17f387cd6ba493bcb544f95bd148655d6a9e`.
- Fixture in-memory murni (antarmuka `rows/run/scalar` sama dengan
  kelas `DB`; tanpa MariaDB/server/jaringan). `verify_exact`
  diganti pola lock active-exact saja karena fingerprint/grant
  exact di luar cakupan jalur C. Ini bukti logika cabang
  kegagalan, BUKAN bukti runtime MariaDB/staging.
- **Hasil: 36/36 PASS, 0 FAIL** (`python3 harness-a108.py`, rc=0):
  - S0 external-hold wajib (langsung + `run_provision` rc=2, nol unlock): 3
  - S1 aktivasi sukses regresi: 2
  - S2 unlock-then-verification-loss (wajib): 7
  - S3 pre-existing active-exact + second-target failure (wajib): 5
  - S4 interruption sesudah unlock: 2
  - S5 unknown + recovery satu target gagal = partial jujur: 4
  - S6 recover_park satu lock gagal, sisanya jalan: 3
  - S7 recover_park park gagal, drain tetap jalan: 3
  - S8 recover_park enumerasi principal unknown: 2
  - S9 recover_park satu KILL gagal, sisanya + verifikasi sesi: 2
  - S10 recover_park sukses regresi: 1
  - S11 statis (urutan attempted; tanpa UNLOCK di park/recover): 2

## Batasan / residual jalur ini

- Belum dijalankan pada MariaDB disposable/staging; integrasi
  wrapper final dengan DDL 11.4.14/11.8.9 + 74 trigger, snapshot
  rollback sesudah hold/drain, dan smoke operator adalah butir
  plan/jalur lain re-audit, bukan klaim berkas ini.
- Interupsi di luar aktivasi/containment (mis. tengah provision
  terkunci) tidak diubah perilakunya pada koreksi sempit ini;
  containment-nya tetap external hold + recover-park operator.
- `__pycache__/` di direktori ini artefak `py_compile`/import
  harness lokal, bukan bagian deliverable.
