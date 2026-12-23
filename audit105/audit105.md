# Audit105 — composed restricted roles 91/0 + backup permission/restore PASS

Tanggal: 19 Des 2026. Bahasa: Indonesia.
Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi, staging live tidak diubah (bagian A
hanya dump skema `--no-data`; bagian B koreksi permission
standby yang sudah disetujui owner + restore iso, publish
STOP). Tanpa merge/deploy/pilot/capture/replay/charge/
dispatch. Minta re-audit.

Menjawab re-audit audit104 PR #8 `7869307079` / PR #7
`7869308479`: satu kandidat composed (bukan model privilege
standalone), perbaikan preflight, dan backup A100-B paralel.

## A — composed (`composed.md`): 91/0

Run final `run3.log` sha256 `7714605e…`:
**PASS=91 FAIL=0** (runner 35/0 + harness HTTP 56/0),
iso disposable laptopgrt2, cleanup sisa 0. Log iterasi
run0–run2 ikut paket.

- WG MariaDB 11.8.9 + v2 10.5.28, skema nyata schema-only
  fixture, **fresh provisioning** (nol principal kandidat
  pra-ada), 6 principal dedicated/billing host persis
  `172.%` REQUIRE SSL, grant efektif = whitelist checker
  persis (WG notify 56/writer 63/ro 29/worker 18/web 4/
  definer 17; v2 51/57/29/18/4/17).
- Notify hold/alert/read, tanpa tulis ekonomi langsung,
  tanpa kredensial writer (config otoritas tak terbaca
  uid web); writer = otoritas CLI executor-host-only
  existing; durable hold/ACK + operator release existing;
  worker claim saja; web baca+`nama`.
- Terbukti: bound hold topup/pelanggan/v2, duplicate
  sebelum/sesudah release (4 konkuren, tamper 500), R1
  mutasi candidates/snapshot 500→pulih, R2 anchor prosedur
  + INSERT watch/receipt langsung ditolak, receipt claim
  writer tepat 1, topup tepat sekali, UNKNOWN tepat sekali
  + ACK pulih, rollback-park 500→rerun pulih, negatif
  finansial notify/web, worker claim, invarian 918/919/920,
  outbox attempts 0 nol dispatch.
- Preflight diperbaiki: fingerprint skema/constraint/
  index/trigger/view/rutin dipin dua state per billing dan
  dibandingkan sebelum mutasi — drift kolom/trigger/index +
  wrong-target BLOCK nol principal tercipta; definer
  ACCOUNT LOCK sebelum grant apa pun + login ditolak kedua
  billing; checker exact account/host allowlist + locked
  eksplisit fail-closed unknown, terikat identitas target.
- Artefak B audit104 yang hilang diterbitkan sanitized di
  `candidate-sql/` (`schema-iso.sql` `fc5ac956…`,
  `principal-delta.sql` `b1ec4852…`, delta lain + hashes).

Residual: bukti composed iso, bukan izin staging apply —
pin fingerprint/target fixture iso wajib re-pin staging +
preflight read-only aktual + GO owner eksplisit; cabang
matcher tak terlatih (spent/disbursement/legacy-pause/
merchant v2/rematch) park fail-closed, belum hijau; worker
claim SQL bukan E2E worker aktual; web grant bukan
inventaris pool legacy utuh; collation v2 produksi UNKNOWN.
Gerbang #6/#7/#8/#9 PASS-iso scope tertulis, aktual tetap
BLOCKED — penilaian ke re-audit.

## B — backup A100-B (`backup.md`): PASS aktual, publish STOP

- Koreksi permission standby diterapkan 22:07 WIB sesuai
  persetujuan owner `7868623014`: `.bak` kedua skrip di
  `/usr/local/bin` luar webroot, hash sesudah = pin patch
  (hanya umask/chmod), stage 700, artefak/log 600, uji
  negatif user `warganet` ditolak, run sync terjadwal
  22:30 SELESAI mode tetap 700/600. Residual: `chmod`
  internal skrip belum `|| fail` — diusulkan terpisah,
  tidak dikerjakan diam-diam. Observasi run backup
  20 Des 04:30 NOT RUN.
- Restore iso arsip existing `crypt:2026-12-18/
  mariadb-warganet.sql.gz` diambil read-only, remote
  identik sebelum/sesudah, container 11.8.9 network-none,
  run2 rc=0: 39 tabel, kohort UNPAID nama_mitra kosong 49,
  ambiguous/matched_unapplied 0, 918/919/920 logged
  unapplied. Titik pulih off-host snapshot 18 Des 04:30
  terverifikasi — bukan penerimaan backup baru.
- Tetap BLOCK: writer eksklusif/immutability,
  publisher/validator/baseline belum terpasang, publish
  STOP, nol upload/purge/cron/retention/provider.

## Residual / urutan keluar

Staging apply kondisional: re-audit paket ini + preflight
read-only aktual staging + re-pin target/fingerprint
staging + GO apply staging eksplisit owner. Produksi/
pilot/merge/capture/release NO-GO/OFF sampai gerbang
terbukti satu SHA + GO terpisah. Backup publish tetap STOP
sampai writer eksklusif/immutability terbukti.
