# Audit88 — Drill restore terisolasi STAGING: PASS mekanik, backup terpreservasi utuh, restore backup produksi tetap NOT RUN

**Tanggal:** 18 Desember 2026, 09:06–09:12 WIB, host
`laptopgrt2`. **Status: PASS drill restore staging
terisolasi atas backup terpreservasi; bukan bukti restore
backup produksi (tetap NOT RUN), bukan GO/izin jendela/
merge/release/deploy/pilot.** Produksi tidak disentuh,
DB standby `warganet` tidak disentuh, tidak ada restore
ke produksi, backup tidak dihapus. Konteks audit87:
restore dump `warganet_staging` aktual ke iso PASS
(55 dtk, dump tidak dipreservasi), restore backup
produksi NOT RUN — bagian ini mengulang drill dengan
backup berkas terpreservasi + checksum terverifikasi
sebelum dan sesudah restore, tetap staging saja.

## Backup terpreservasi

- Berkas: `/root/audit88-drill/warganet_staging-audit88-20261218-090618.sql.gz`
  (direktori 700 `root:root` di luar webroot, berkas 600),
  **462.105 byte**, SHA256
  `d201315943f8b4e65a8df8603a2905ac9073a1c7d8d57c90a2e94ee2828a286e`,
  berkas checksum pendamping `.sql.gz.sha256` (600).
- Dibuat run1 09:06:18–09:06:38 WIB: `mariadb-dump
  --single-transaction --routines --triggers --events
  --no-tablespaces warganet_staging | gzip`, durasi dump
  **4 detik**, `pipefail` aktif, rc=0.
- Run2 (09:08:33) me-restore **berkas terpreservasi yang
  sama** (dump tidak diulang): `sha256sum -c` **OK**
  sebelum restore, `gzip -t` OK, dan `sha256sum -c` **OK**
  lagi sesudah cleanup (09:12:33 verifikasi akhir juga OK).
  Berkas backup tidak diubah selama restore; strip
  `DEFINER=` hanya pada stream impor (pola audit87) agar
  trigger iso berdefiner root iso.

## Instans terisolasi + restore

- Container `a88-db-iso`, image lokal `mariadb:10.11.14`
  (tidak pull), `--network none`, **0 port terbit**,
  `--memory=512m`, zona `+07:00`, DB tunggal
  `a88_restore_iso` (terverifikasi daftar DB non-sistem
  iso hanya itu), versi `10.11.14-MariaDB-ubu2204`.
  Kata sandi root iso acak per run, tidak dicatat di log.
- Restore run2: **112 detik** (09:09:48 siap →
  09:11:41 selesai), rc=0, tanpa error di log.
  Container siap dalam **65 detik**; verifikasi invarian
  **36 detik**; cleanup **1 detik**; total run2
  **225 detik**. Angka durasi terpengaruh beban paralel
  bagian audit88 lain di host yang sama (`a88-db-wg`/
  `a88-db-v2` hidup bersamaan, tidak disentuh) — bukan
  patokan durasi restore produksi.
- Cleanup: container iso dihapus, sisa **0**
  (terverifikasi 09:12:18 dan 09:12:33). Hanya container
  iso yang dibersihkan; backup + checksum + log +
  invarian tetap di `/root/audit88-drill/`.

## Invarian — iso persis sumber staging

Perbandingan penuh invarian + rowcount persis 96 tabel:
**diff sumber vs iso kosong**, dan **diff sumber sebelum
vs sesudah kosong** (sumber staging tidak berubah oleh
drill). Nilai identik di sumber dan iso:

| Invarian | Sumber = Iso |
|---|---|
| Tabel / trigger / routine / event | 96 / 74 / 0 / 0 |
| `paylist_log` / `payment` / `pemasukan` / `pelanggan` | 3110 / 1159 / 1273 / 73 |
| Antrean (applied NULL + ambiguous/logged/matched/spent) | 3051, id sha256 `ea9cac00c075723d6a63dbfae60234d8af93dca06697b688078421433b1ae183` (sama audit87) |
| Log 918/919/920 | ketiganya `logged`, `amount=NULL`, `applied_at=NULL` (count=3) |
| Kohort definisi owner di staging | **32** (32 NULL + 0 kosong), id sha256 `783e9f1b1d28cf8f182d89a5854ad08d6d5059cf65f23fcc09cb6da03c8991f2` |
| Dudin 89049 di staging | pelanggan ada: `UNPAID`, masa 4, poin 82; payment 1288 = 0 baris, pemasukan 1591 = 0, 1592 = 0, log 4115 = 0 |

**Kejujuran kohort49/Dudin:** kohort `__default__` 49
(35 NULL + 14 kosong) dan rekonsiliasi Dudin lengkap
(payment 1288 PAID, pemasukan qris 1592, log 4115) adalah
invarian **produksi** (audit81); snapshot
`warganet_staging` tidak memuatnya (kohort staging 32,
baris Dudin produksi absen, hanya pelanggan 89049 poin
82 yang sama). Drill staging ini membuktikan iso =
backup = sumber staging persis, termasuk 918/919/920;
ia **tidak** membuktikan kohort49/Dudin produksi dan
tidak menggantikan restore drill backup produksi.

## Run gagal dicatat apa adanya

Run1 (09:06:18) membuat backup terpreservasi di atas,
lalu **FAIL** sebelum restore: cek siap container
menjawab `SELECT 1` dari server sementara entrypoint
init, lalu server restart dan query berikutnya gagal
(`ERROR 2002 ... mysqld.sock`, rc=2); trap membersihkan
container (sisa 0), backup tetap utuh. Perbaikan run2:
siap hanya bila PID1 container sudah `mariadbd` utama +
query sukses. Run2 PASS atas backup yang sama — kegagalan
run1 adalah race kesiapan harness, bukan kegagalan
backup/restore, dan tidak disembunyikan.

## Artefak

- `drill-restore.sh` SHA256
  `a79dffbc3edfcc5a32e28a0438f62c1aacbcf8c0e70e16a925d2042055860bdb`
  (salinan sama di `/root/audit88-drill/drill-restore.sh`).
- `drill-restore.log` (run1+run2 gabungan) SHA256
  `61a9eefca6707945423d656b2ed4a1dd70b8766c9b149d46ff83f5af8f2a5bb3`;
  log mentah per run `drill-20261218-090618.log` /
  `drill-20261218-090833.log`, invarian
  `invariants-source-before/iso/source-after-20261218-090833.txt`,
  diff kosong `diff-source-iso-20261218-090833.txt` +
  `diff-source-before-after-20261218-090833.txt`.
- Backup terpreservasi tetap di laptopgrt2
  `/root/audit88-drill/` (tidak disalin ke workspace,
  tidak dihapus).

## Verdict

- Drill restore backup terpreservasi staging terisolasi:
  **PASS** (checksum OK sebelum/sesudah, restore rc=0
  112 dtk, invarian + 96 rowcount persis, 918/919/920
  lestari, cleanup iso 0, backup utuh).
- Restore drill backup **produksi**: **NOT RUN** —
  tetap gerbang Fase 1 sesudah GO owner; hasil staging
  ini tidak menaikkannya.
- Kohort49 + Dudin produksi: **tidak terverifikasi oleh
  drill ini** (snapshot staging berbeda, lihat di atas).
