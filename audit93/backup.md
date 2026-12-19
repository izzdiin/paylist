# Audit93 — backup konsisten segar Warganet + restore iso

Tanggal: 18 Des 2026, eksekusi 21:54–21:56 WIB.
Status bagian ini: **PASS backup segar konsisten satu-kali (turunan standby
laptopgrt2, snapshot sync 21:30) + PASS restore iso invarian
kohort49/Dudin/918-920 identik baseline; tabrakan cron harian 04:30 vs sync
*/30 TETAP BELUM DIPERBAIKI (BLOCKED izin ubah jadwal/skrip), salinan
off-host segar NOT RUN.** Keseluruhan tetap NO-GO/HOLD, RELEASE HOLD —
bagian ini bukan GO, bukan izin jendela/merge/release/deploy/pilot.
Produksi Warganet (laptopgrt) tidak disentuh sama sekali: tidak ada SSH,
query, dump, atau mutasi ke produksi; yang dibaca/ditulis hanya standby
laptopgrt2 (dump baru + container iso network-none, dibersihkan sisa 0).

## Backup existing yang dicari (sebelum membuat yang segar)

- Backup harian Drive `crypt:2026-12-18/mariadb-warganet.sql.gz` 271.547
  byte (audit89) tetap satu-satunya backup harian hari ini; log laptopgrt2
  18 Des: dump OK 04:30:10, backup SELESAI 04:30:59. Tabrakan jadwal masih
  terbukti dari cron aktual: backup `30 4 * * *`
  `/usr/local/bin/backup-to-drive.sh` vs sync `*/30 * * * *`
  `/usr/local/bin/sync-from-laptopgrt.sh`; skrip backup memakai
  `mysqldump --single-transaction -u root warganet` TANPA flock bersama,
  sedangkan sync memegang `flock` `/var/tmp/sync/sync.lock` lalu
  DROP+restore DB standby yang sama — dump 04:30 bisa membaca standby di
  tengah restore sync (torn dump), keatomikan tidak dibuktikan.
- Artefak restore audit89 (`/root/audit89c-restore/`, snapshot sync ~04:00)
  dan audit90 v2New (`/root/audit90-v2new-restore/`) masih terpreservasi,
  tidak dihapus/diubah.
- Karena backup existing hari ini tidak terbukti konsisten, dibuat backup
  segar satu-kali dari standby di luar jendela sync (di bawah), sesuai
  batas tugas "backup read-only bila perlu". Dump langsung dari host
  produksi TIDAK dibuat (tidak perlu, standby segar 25 menit).

## Backup segar 21:55 — cara konsistensi dibuktikan

Skrip `audit93-backup-restore.sh` (sha256
`42f712345c5ea6d5f18c811ce2d08ecf931aa44fefbd60c02527c6a3f03a1258`,
salinan workspace + `/root/audit93-backup/` laptopgrt2 mode 700):

- Guard waktu: abort bila menit dekat jendela sync (:00/:30 ±jendela
  aman) atau proses sync/backup berjalan. Eksekusi mulai 21:55:36, sync
  terakhir SELESAI 21:30:57, sync berikutnya 22:00 — dump selesai jauh
  sebelum itu.
- Dump dipegang `flock -n` pada berkas lock yang sama dengan sync
  (`/var/tmp/sync/sync.lock`) hanya selama dump: sync tidak bisa mulai di
  tengah dump, dan flock terpegang = bukti tidak ada sync berjalan.
  Flock dilepas 21:55:38 sebelum restore iso, jadi jadwal sync 22:00
  tidak diganggu.
- `mysqldump --single-transaction --quick --routines --triggers --events
  -u root warganet` (standby laptopgrt2): rc=0 dalam 2 detik
  (21:55:36–21:55:38), stderr kosong. Seluruh 39 tabel standby InnoDB
  (non-InnoDB 0, trigger/routine/event/view 0 — diperiksa read-only
  sebelum dump), jadi `--single-transaction` memberi snapshot konsisten
  satu transaksi untuk seluruh DB.
- Hasil terpreservasi laptopgrt2
  `/root/audit93-backup/mariadb-warganet-audit93-20261218.sql.gz`
  (direktori 700, berkas 600, luar webroot, bukan `/tmp`): **264.372
  byte**, `gzip -t` OK, SHA256
  `b246a952e83595e627467de493928b9f1f43d26bab15a4afd64c7ce43a6ff98a`,
  39 `CREATE TABLE`, penanda `Dump completed on 2026-12-18 21:55:38`
  ada. **Jangan dihapus tanpa izin owner** (pola preservasi audit89/90).
- Kesegaran jujur: isi snapshot = standby hasil sync 21:30 (dump produksi
  oleh sync 21:30:01–21:30:12, restore standby SELESAI 21:30:57), umur
  ±25 menit saat dump; log terakhir di snapshot 21:23:41. Ini turunan
  standby, bukan dump langsung host produksi.

## Restore iso — PASS, invarian identik baseline standby

Container `a93-db-iso`, image lokal `mariadb:10.11.14` (tidak pull),
`--network none` terverifikasi (`network=none ports={}`), `--memory=512m`,
zona +07:00, kata sandi root iso acak tidak dicatat. Siap 38 detik,
restore rc=0 dalam 25 detik (selesai 21:56:41), `CHECK TABLE`
paylist_log/payment/pemasukan/pelanggan semua `status OK`, cleanup
`iso_container_sisa=0`, hash backup sesudah restore = sebelum.
Baseline invarian standby diambil tepat sebelum dump (agregat saja, tanpa
teks notifikasi/data pelanggan); hasil iso **diff IDENTIK** dengan
baseline:

| Invarian | Nilai (baseline standby = iso) |
|---|---|
| Tabel / trigger | 39 / 0 |
| `paylist_log` total / max id / terakhir | 4.203 / 4307 / 18 Des 21:23:41 |
| Heartbeat rute WG `354c3ec1-d858-458b-9cac-117969935002` device `g57` | 4.125, terakhir 21:23:41 |
| Ambiguous/matched unapplied | 0 / 0 |
| Log 918/919/920 | ketiganya `logged`, amount NULL, applied NULL, device `g57` |
| Kohort49 | **49 = 35 NULL + 14 kosong** (UNPAID, nama_mitra NULL/kosong) |
| payment / pemasukan / pelanggan | 1.103 / 1.254 / 63 |
| Dudin payment 1288 | PAID, processed 0, metode qris |
| Dudin pemasukan 1591 / 1592 | absen / ada (tepat satu kredit) |
| Dudin pelanggan 89049 | PAID, masa 28, poin 82 |
| Dudin log 4115 | matched |

Cek silang audit89 (snapshot 04:00): kohort49 49 (35+14), Dudin
1288/1591-absen/1592-ada/89049 PAID masa 28 poin 82, 918/919/920 `logged`
NULL/NULL, ambiguous/matched-unapplied 0/0 — semua lestari; payment
1.101→1.103 dan pemasukan 1.252→1.254 naik sejak pagi (peristiwa siang
tidak ditelusuri di bagian ini, tidak diklaim sebabnya).

## Yang BELUM tertutup / BLOCKED izin persis

1. **Tabrakan cron harian 04:30 backup vs sync */30 — FAIL/terbuka.**
   Backup segar malam ini satu-kali manual di bawah flock; backup harian
   besok 19 Des 04:30 tetap bisa torn. Perbaikan butuh izin owner persis
   salah satu: (a) tambah `flock` lock sync yang sama di
   `backup-to-drive.sh` sebelum mysqldump (backup menunggu/gagal bila
   sync berjalan), atau (b) geser cron backup ke menit aman di antara
   sync (mis. 04:45). Tidak dikerjakan: mengubah skrip/cron laptopgrt2
   di luar izin tugas ini.
2. **Salinan off-host backup segar — NOT RUN.** Backup audit93 hanya di
   laptopgrt2; upload ke Drive crypt (rclone) adalah kirim keluar +
   mutasi remote, butuh izin owner persis. Backup Drive existing hari
   ini tetap yang 04:30 berisiko torn.
3. **Dump langsung host produksi — NOT RUN** (tidak perlu untuk bukti
   ini; standby 25 menit). Bila auditor mensyaratkan dump langsung
   produksi, itu butuh otorisasi owner persis tersendiri.

## Register bagian ini

| Butir | Status |
|---|---|
| Backup existing 18 Des dicari | DITEMUKAN Drive 04:30 271.547 B, tetapi konsistensi FAIL (tabrakan sync, tanpa flock bersama) |
| Backup segar konsisten Warganet | **PASS satu-kali** — standby sync 21:30, dump 21:55:36–38 di bawah flock sync + `--single-transaction` 39/39 InnoDB, 264.372 B, SHA256 tercatat, 700/600 terpreservasi |
| Restore iso network-none | **PASS** rc=0 25 dtk, CHECK TABLE OK, cleanup sisa 0, hash sesudah = sebelum |
| Invarian kohort49/Dudin/918-920 | **PASS** identik baseline standby (diff kosong), lestari vs audit89 |
| Produksi disentuh | TIDAK — nol SSH/query/dump/mutasi ke laptopgrt |
| Tabrakan cron 04:30 vs sync (berulang) | **FAIL/terbuka, BLOCKED izin** ubah skrip/cron (opsi flock bersama atau geser 04:45) |
| Off-host salinan segar | NOT RUN, BLOCKED izin upload Drive |
| Dump langsung produksi | NOT RUN (tidak perlu; izin tersendiri bila disyaratkan) |

Artefak: workspace `audit93-work/backup.md` (berkas ini),
`audit93-backup-restore.sh`, `backup-restore-run.log`; host laptopgrt2
`/root/audit93-backup/` (700) berisi backup + `.sha256` + skrip +
`invariants.sql` + `baseline-standby.txt` + `invariants-iso.txt`
(backup jangan dihapus tanpa izin owner).
