# Audit90-C lanjutan — restore terisolasi backup v2New

Tanggal: 18 Des 2026, eksekusi 15:39–15:48 WIB.
Otorisasi: owner 18 Des 15:38 WIB, unduh
`crypt:2026-12-18/mariadb-all.sql.gz` (29.323.317 byte, dump
`--all-databases` stbjkt termasuk DB `v2`) untuk restore terisolasi saja.
Menutup butir "Restore terisolasi v2New NOT RUN/BLOCKED" di
`rute-backup.md` bagian C audit90.

Status bagian ini: **PASS restore terisolasi DB `v2` saja** (run3 final,
rc=0, container network-none, cleanup sisa 0). Keseluruhan tetap
NO-GO/HOLD, RELEASE HOLD — ini bukan GO, bukan izin
jendela/merge/release/deploy/pilot, dan tidak menutup gerbang lain
(ingress hold, g57 fisik, backup konsisten segar Warganet, provisi
produksi, GO owner). Produksi tidak dimutasi: di stbjkt hanya
`rclone lsjson` + `rclone cat` berkas yang diizinkan; tidak ada query
DB produksi, tidak ada dump baru, tidak ada restore ke produksi.

## Unduh + preservasi

- Crypt di laptopgrt2 tidak memuat berkas ini (`directory not found`
  15:39 — remote crypt stbjkt terpisah dari crypt laptopgrt2), jadi
  berkas di-streaming `rclone cat` dari stbjkt langsung ke laptopgrt2
  lewat SSH tunnel cloudflared kunci `muse_bridge`, tanpa disimpan di
  stbjkt maupun VM. Durasi unduh 48 detik.
- Hasil di laptopgrt2 (di luar webroot, bukan `/tmp`):
  `/root/audit90-v2new-restore/mariadb-all-20261218.sql.gz`,
  direktori mode 700, berkas mode 600, ukuran persis **29.323.317
  byte** (cocok listing rclone stbjkt, ModTime 2026-12-17T19:00:08Z =
  02:00:08 WIB), `gzip -t` OK, SHA256
  `dfde919393eca8bc06f92deae3e8959881787a8920327cdcb0069cf9dea4168f`.
- Header dump: MariaDB dump 10.19, server `10.5.28-MariaDB-0+deb11u1`,
  17 seksi database. Hanya seksi `v2` yang diekstrak
  (`extract-v2.py`, batas `-- Current Database:`; header SET asli
  dipertahankan termasuk `TIME_ZONE='+00:00'`; `DEFINER=` dinormalkan
  ke `CURRENT_USER` pada stream ekstrak). DB lain tidak di-restore,
  tidak dibaca isinya.
- Ekstrak terpreservasi:
  `/root/audit90-v2new-restore/v2-only-20261218.sql.gz` mode 600,
  16.069.982 byte, SHA256
  `066228b0d817da61d50027ee95538a016cf4d20a88a7412aba5a2fee78555e5a`,
  `gzip -t` OK. Seksi `v2` 1.327 baris / ±78,3 MB tak-terkompresi,
  41 `CREATE TABLE`, semuanya InnoDB.
- **Backup unduhan + ekstrak jangan dihapus tanpa izin owner**
  (preservasi, pola audit89 Warganet). Skrip + log run1–3 +
  `invariants.sql` (semua 700/600) di direktori yang sama. Kata sandi
  root iso acak, tidak dicatat. Tidak ada secret/teks
  notifikasi/data pelanggan yang dicetak atau disalin ke workspace;
  query invarian hanya agregat/status/count.

## Restore iso — run1 FAIL kesiapan, run2 deviasi TZ, run3 PASS final

Container `a90-v2-db-iso`, image lokal `mariadb:10.5.28` (versi sama
dengan sumber dump; tidak pull), `--network none` terverifikasi
`inspect_network=none inspect_ports={}`, 0 port terbit,
`--memory=640m`, zona sesi `+07:00`.

- Run1 15:41:52: FAIL cek kesiapan — skrip menunggu comm PID1
  `mariadbd`, padahal image 10.5 memakai `mysqld`; server sebenarnya
  siap ±30 detik, restore tidak sempat jalan. Container dibersihkan
  trap (sisa 0 terverifikasi sebelum run2). Log
  `restore-run1-fail.log` dipertahankan.
- Run2 15:44:31: restore rc=0 (59 detik), seluruh hitungan invarian
  sama dengan run3, tetapi header ekstrak saat itu memakai
  `TIME_ZONE='+07:00'` menyimpang dari header asli `+00:00`, sehingga
  tampilan kolom TIMESTAMP bergeser −7 jam. Ditemukan saat cek silang,
  ekstrak dibuat ulang setia header asli dan restore diulang. Log
  `restore-run2-tzheader.log` dipertahankan; angka waktu di bawah
  dari run3.
- Run3 final 15:46:48–15:48:22: siap 25 detik, **restore rc=0 dalam
  62 detik**, invarian rc=0, `CHECK TABLE` payment/proforma/
  pelanggan/pemasukan/qris_notif_log semua `status OK`, cleanup
  `iso_container_sisa=0`, hash backup + ekstrak sesudah restore sama
  persis dengan sebelum restore.

## Invarian snapshot iso (run3)

Skema di container hanya `information_schema,mysql,performance_schema,v2`
— membuktikan hanya DB `v2` yang di-restore.

| Invarian | Nilai iso |
|---|---|
| Tabel / view / trigger / routine / event `v2` | **41 / 0 / 0 / 0 / 0** |
| Engine | InnoDB 41/41 (non-InnoDB di `v2`: tidak ada) |
| FK constraint | 2 |
| payment / proforma / pelanggan / pemasukan | 371 / 274 / 26 / 309 |
| qris_notif_log / transaksi / audit_log | 6.509 / 269 / 34 |
| payment per status | UNPAID 371 (semua), metode NULL 371, max id 372, terakhir 22 Nov 2026 19:40:32 WIB |
| proforma per status | PAID 263, UNPAID 11 |
| proforma kode_unik | NULL 236, nol 0, min 1, maks 143, distinct non-NULL 15; UNPAID berkode-NULL 3 dari 11 |
| pelanggan per status_pembayaran | PAID 15, UNPAID 8, UNSUBSCRIBE 2, SUSPEND 1 |
| pemasukan | max id_pembayaran 573, tanggal terakhir 16 Des 2026 |
| qris_notif_log | total 6.509, max id 6.769, pertama 31 Okt 07:56:54, terakhir 18 Des 00:55:04 WIB |
| match_status | logged 6.488 (unapplied 6.488), matched 21 (unapplied 0) |
| ambiguous-unapplied / matched-unapplied | **0 / 0** |
| device log | `g57` 6.509 (satu-satunya label) |
| heartbeat rute `68fb176d-8953-4d55-90c5-478234eeabf3` | 4.245, terakhir 18 Des 00:55:04 WIB |
| heartbeat rute `cd9fbadf-e73d-4885-a3c9-ce7473c92f1f` | 1.587, terakhir 18 Des 00:55:04 WIB |
| Log 918/919/920 | ketiganya ada, `logged`, amount NULL, applied NULL, device `g57`, received 6 Nov 2026 02:06:02 WIB |
| matched terakhir | 16 Des 2026 05:10:10 WIB |
| non-heartbeat terakhir | 17 Des 2026 21:04:05 WIB (non-hb total 126) |
| paylist_config / catat_config | masing-masing 1 baris (hanya `secret_hash`, hash tidak dibaca/dicetak), updated 2 Nov 10:56:13 / 6 Nov 18:10:41 WIB |
| midtrans | 1 baris (kunci tidak dibaca/dicetak) |

Cek silang terhadap catatan audit89/90: matched terakhir 16 Des
05:10 dan non-heartbeat terakhir 17 Des 21:04 cocok persis peristiwa
tercatat (ShopeePay v2New / GoPay Merchant); 918/919/920 lestari
`logged` amount/applied NULL sama dengan produksi 11:34/14:02;
ambiguous/matched-unapplied 0/0 sama; dua route-id heartbeat sama
dengan rute produksi v2New. Total log snapshot 6.509/max 6.769 di
bawah angka produksi 14:02 (6.596/max 6.861), konsisten snapshot
pagi sebelum probe siang.

Catatan jujur:

- **Kohort49 tidak berlaku untuk `v2`**: definisi kohort49 adalah
  Warganet (`payment.nama_mitra` NULL/kosong); tabel `payment` v2
  tidak punya kolom `nama_mitra`/`processed`. Pengganti yang
  dilaporkan adalah hitungan payment/proforma per status + kode_unik
  di atas, bukan klaim kohort49 v2New.
- **Containment/checkout tidak terbaca dari dump**: tidak ada kolom
  `*contain*`/`*checkout*`/`*release_enabled*`/`*ingress*` di skema
  `v2` (`flag_columns=NONE`); `paylist_config`/`catat_config` hanya
  memuat `secret_hash`. Status containment B ON / checkout OFF pada
  register audit90 adalah keadaan berkas/env endpoint, **tidak
  dibuktikan maupun dibantah** oleh restore ini.
- Heartbeat terakhir di snapshot 00:55:04 WIB, sedangkan berkas dump
  dibuat 02:00:06–02:00:59 — jeda ±65 menit yang sebabnya (jeda
  heartbeat perangkat vs waktu snapshot per-DB mysqldump)
  **UNKNOWN** dari restore ini saja. Konsistensi lintas-skema
  `--all-databases` tetap tidak dibuktikan (hanya `v2` yang
  di-restore, sesuai izin); di dalam `v2` seluruh 41 tabel InnoDB
  dan restore + CHECK TABLE lulus.
- `TABLE_ROWS`/`DATA_LENGTH` information_schema hanya estimasi
  InnoDB (berbeda antar-run untuk `traffic_logs`), tidak dipakai
  sebagai invarian.

## Register

| Butir | Status |
|---|---|
| Unduh `crypt:2026-12-18/mariadb-all.sql.gz` ke laptopgrt2 | **PASS** — 29.323.317 B persis, gzip OK, SHA256 tercatat, 700/600, terpreservasi |
| Ekstrak hanya DB `v2` | **PASS** — 41 tabel InnoDB, DB lain tidak di-restore (skema iso hanya sistem + `v2`) |
| Restore terisolasi v2New network-none | **PASS** run3 rc=0 62 dtk (run1 FAIL kesiapan + run2 deviasi TZ dipertahankan apa adanya) |
| Invarian tabel/trigger, 918/919/920, antrean 0/0, heartbeat 2 rute | **PASS** sesuai tabel di atas + cek silang audit89/90 |
| Kohort49 v2New | N/A — definisi Warganet; hitungan payment/proforma/kode_unik dilaporkan sebagai pengganti |
| Containment/checkout dari dump | NOT RUN/tidak terbaca — tidak ada kolom flag di DB `v2` |
| Cleanup container iso | **PASS** sisa 0; backup + ekstrak terpreservasi, jangan dihapus tanpa izin |
| Konsistensi lintas-skema all-databases | UNKNOWN (di luar izin/scope; hanya `v2` diuji) |
| Jeda heartbeat snapshot 00:55 vs dump 02:00 | UNKNOWN sebabnya |

Artefak host laptopgrt2: `/root/audit90-v2new-restore/` (700) berisi
backup + ekstrak (600, terpreservasi), `inspect.py`, `extract-v2.py`,
`restore-iso.sh`, `invariants.sql`, `restore-run1-fail.log`,
`restore-run2-tzheader.log`, `restore-run.log` (run3 final).
