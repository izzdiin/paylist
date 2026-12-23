# Audit107-A — Backup laptopgrt2 run 2026-12-20 04:30 WIB (read-only)

Probe 2026-12-20 07:11–07:14 WIB via SSH cloudflared.
Read-only: nol trigger/replay backup, nol upload/purge,
nol ubah cron/skrip. Keputusan owner 20 Des 07:06 WIB:
biarkan jalan, publish STOP hanya untuk agent — probe ini
mematuhinya.

## Verdict jujur

**Run terjadwal 04:30 WIB 20 Des 2026 TIDAK TERJADI —
bukan sukses, bukan gagal di tengah, dan bukan pelanggaran
STOP. Box mati pada jam itu. Tidak ada publish dan tidak
ada purge pada 20 Des.**

## Bukti

- Boot history: shutdown 2026-12-20 04:28 WIB, boot
  06:13:34 WIB (down 1 jam 44 menit). Boot sebelumnya
  15 Des 14:22 – 20 Des 04:29. Uptime saat probe 07:11 =
  57 menit. Jadi cron 04:30 jatuh di jendela mati; cron
  tidak mengejar run yang terlewat (tidak ada anacron untuk
  job ini).
- /var/log/backup-to-drive.log: 600 root:root, mtime
  2026-12-19 17:06:05 WIB, isi terakhir run manual
  19 Des 17:05 SELESAI. Tidak ada baris 20 Des.
- Journal 04:25–04:45 WIB: tidak ada entri
  backup-to-drive (box mati).
- Remote metadata read-only (`rclone lsf --dirs-only` +
  `rclone lsl`, base remote tidak dicatat): folder
  2026-12-07 s.d. 2026-12-19 (13 folder) utuh;
  **2026-12-20 tidak ada** ("directory not found").
  Folder 2026-12-19 berisi 7 artefak timestamp
  17:05:25–17:06:03 WIB (mariadb-warganet.sql.gz 274921,
  billing-code.tar.gz 45042797, hermes-state.tar.gz
  4302313, docker-inspect.json.gz, crontab-root.txt.gz,
  cron-d.tar.gz, services.txt.gz). Tidak ada folder yang
  ter-purge pada 20 Des; retensi (simpan 14 harian +
  tanggal 1 s.d. 92 hari, purge lebih tua) tidak berjalan
  karena run tidak terjadi.
- Proses backup/rclone/mysqldump saat probe: tidak ada.

## Konsekuensi & status terkait

- Retry mysqldump sekali (patch 19 Des, hash skrip backup
  82707f207767ccf78c4af7d08e2cc517f8b8f1c4c071c96a85f2d6e9
  480ea0dc = pin audit105/106) **belum terbukti di run
  terjadwal**, karena run pertama sesudah patch tidak
  terjadi. Run manual 19 Des 17:05 SELESAI adalah sebelum/
  tanpa bukti retry terpicu (dump langsung OK).
- Sync 30-menit (sync-from-laptopgrt.sh, hash
  d68a61d8fba07dc0be474cd3eca3afb16ff7260cd27f6d01a2a56de2
  c20afaff = pin): jalan 20 Des 00:00–04:00 SELESAI tiap
  30 menit, celah 04:30/05:00/05:30/06:00 (box mati),
  resume 06:30 dan 07:00 SELESAI (39 tabel). Permission
  lestari: /var/tmp/sync 700, warganet.sql 600, log sync
  600, log backup 600.
- Cron tetap aktif apa adanya: backup `30 4 * * *`
  /etc/cron.d/laptopgrt2-backup, sync `*/30`
  /etc/cron.d/laptopgrt2-sync. Publish STOP tetap hanya
  instruksi agent, bukan hold ter-enforce — sesuai
  keputusan owner 07:06 dibiarkan; run berikutnya
  21 Des 04:30 WIB akan publish+purge retensi bila box
  hidup, dan itu kini keputusan owner yang sadar, bukan
  kejutan.
- RPO: titik pulih remote terakhir 19 Des 17:05 WIB;
  celah backup harian 20 Des kosong. Sync lokal terakhir
  07:00 WIB menutup sebagian risiko DB warganet, bukan
  artefak Drive.
- Tidak ada tindakan koreksi yang diambil probe ini.
  Pilihan owner bila mau: biarkan (sesuai 07:06), atau
  perintahkan backup manual terpisah — bukan dilakukan
  sepihak.
