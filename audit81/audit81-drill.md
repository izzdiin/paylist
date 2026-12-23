# Audit81 — Rencana drill restore Fase 1 Warganet: feasibilitas PASS, drill NOT RUN sampai Fase 1

**Tanggal:** 17 Desember 2026 ±19:46 WIB. **Status: HOLD preflight,
bukan RELEASE APPROVED.** Menjawab residual 1 re-audit independen
Audit76–80 (`review-7806247001.txt`): drill BLOCKED, restore PASS
aktual wajib Fase 1 ≤22:25, tidak digeser ke 21:30. Dokumen ini
menetapkan eksekutor, workflow, isolasi, disk, dan anggaran waktu
sebelum Fase 0 dinyatakan PASS. **Drill sendiri belum dijalankan
(NOT RUN)** — tidak diklaim PASS dari rencana ini. Tanpa mutasi
produksi dalam penyusunan rencana; uji feasibilitas di bawah
read-only saja.

## 1) Eksekutor berwenang malam ini

- **Eksekutor utama: Muse**, lewat jalur admin normal yang sudah
  diotorisasi owner 17 Des: SSH root laptopgrt via cloudflared
  tunnel + kunci `muse_bridge` (`UserKnownHostsFile` eksplisit),
  skrip drill ditulis sebagai berkas, di-scp, dijalankan sebagai
  berkas (bukan inline berkutip bersarang). Jalur ini terverifikasi
  hidup read-only 19:46 WIB malam ini (hostname `warganet-AOHAPPY`,
  rc=0).
- **Owner siaga** pada jam jendela sebagai pemberi keputusan
  GO/NO-GO dan eksekutor cadangan manual.
- **Tanpa bypass classifier:** bila classifier memblokir perintah
  drill, Muse berhenti pada langkah itu, melaporkan persis yang
  belum jalan, dan owner menjalankan skrip berkas yang sama secara
  manual di laptopgrt (satu perintah: `bash <skrip>`), lalu Muse
  membaca output/log-nya. Tidak ada pengkodean ulang, pemecahan
  perintah, atau jalur alternatif untuk menghindari classifier.
  Bila eksekutor manual juga tidak tersedia, Fase 0 = **NO-GO
  ≤21:30**, cron sync tidak dijeda.

## 2) Isolasi instans drill

- Host: laptopgrt (sumber produksi Warganet), direktori kerja
  subdirektori `audit-jendela` 700 `root:root` yang sudah ada
  (Audit78), di luar webroot; berkas dump 600.
- Instans MariaDB terpisah: `mariadb-install-db` ke datadir baru
  `…/audit-jendela/drill-datadir-a81`, socket sendiri
  `…/audit-jendela/drill-a81.sock`, **`--skip-networking`**
  (tanpa port TCP sama sekali — nol ingress live, tidak bisa
  disentuh aplikasi/callback/cron mana pun), user OS root,
  akun DB lokal instans drill saja.
- Nama DB tujuan restore: **`warganet_drill_a81`**, beda dari DB
  live `warganet` dan dari standby laptopgrt2. Hostname + nama DB
  tujuan dicetak dan dibaca keras sebelum restore; skrip menolak
  jalan bila nama tujuan = `warganet` atau socket = socket live
  `/run/mysqld/mysqld.sock`.
- **Larangan mutlak:** restore menimpa DB live; restore menimpa/
  memakai standby laptopgrt2 (bukan jalan pintas sync); menghapus
  backup/klon lama untuk memaksa ruang; memakai skrip sync
  laptopgrt2 sebagai pengganti drill. Instans drill dimatikan
  sesudah verifikasi; datadir drill dibiarkan tercatat sampai
  keputusan owner (tidak dihapus sepihak malam ini).

## 3) Jalur backup/akses dan disk (terukur malam ini, read-only)

- Biner tersedia di laptopgrt: `mariadb-dump`, `mariadb-install-db`,
  `mariadbd` 10.11.14 (sama dengan server live), `gzip`, `sha256sum`.
- Disk `/` laptopgrt 19:46 WIB: tersedia **424.560.459.776 B**
  (≈395 GiB, 9% terpakai); datadir live `warganet` hanya
  **22.883.069 B**. Dump sync terukur 16 Des: 2,9M, 39 tabel,
  dump+restore sync ±27 dtk.
- Rumus §4 checklist: dump drill (~3 MB) + klon datadir (~25 MB) +
  dump final (~3 MB) + margin ≥1 GiB ≪ 395 GiB tersedia = **PASS
  longgar**. `/tmp` tidak dipakai. df diulang segar di Fase 0/1;
  tersedia <1 GiB = abort (tidak realistis di host ini, tetap
  dicatat apa adanya).

## 4) Anggaran waktu Fase 1 (muat ≤22:25)

Jeda sync 21:45–21:55, drill mulai ≤21:55. Basis terukur: sync
dump+restore 27 dtk untuk DB yang sama; anggaran di bawah
konservatif >10× basis.

| Langkah | Anggaran | Kumulatif |
|---|---|---|
| Preflight ulang read-only + df + cek proses | 5 mnt | 22:00 |
| Dump konsisten + gzip + hash | 3 mnt | 22:03 |
| Install datadir + start instans terisolasi | 3 mnt | 22:06 |
| Restore ke `warganet_drill_a81` | 5 mnt | 22:11 |
| Verifikasi skema/rowcount/invarian | 5 mnt | 22:16 |
| Cadangan gangguan/retry terbukti-aman | 9 mnt | **22:25** |

Total terencana 21 mnt + cadangan 9 mnt = muat dalam 30 mnt
21:55–22:25. Langkah yang melewati anggarannya tanpa sebab
terbukti = STOP, nilai state, eskalasi owner; belum PASS 22:25 =
**NO-GO**, cron sync dipulihkan persis, tanpa DDL/port.

## 5) Kriteria PASS drill (semua wajib, bukti aktual)

1. Dump konsisten: `mariadb-dump --single-transaction --routines
   --triggers --events warganet` di-pipe `gzip`, `pipefail` aktif,
   rc dump dan rc gzip keduanya 0; berkas di luar webroot 600.
2. Integritas: `gzip -t` rc=0, SHA256 + ukuran byte tercatat;
   ukuran wajar terhadap basis 2,9M (beda >2× = STOP hitung ulang).
3. Restore rc=0 ke `warganet_drill_a81` di instans terisolasi §2,
   tanpa error di log restore.
4. Skema persis snapshot: 39 tabel, kolom/indeks sama, trigger 0
   (pra-DDL), tidak ada tabel kandidat Paylist.
5. Rowcount per tabel klon = hitungan snapshot pra-dump; selisih
   hanya diterima bila terbukti tulisan live sesudah dump dimulai
   (baris ber-timestamp sesudah jam mulai dump), selain itu FAIL.
6. Invarian finansial: log `qris_notif_log` 918/919/920 ketiganya
   `logged`, `amount=NULL`, `applied_at=NULL` persis; jumlah
   baris dan agregat nominal tabel pembayaran/pemasukan klon =
   snapshot (dengan aturan selisih butir 5); containment B ON dan
   checkout OFF tidak berubah di live sesudah drill.
7. Instans drill terbukti tanpa ingress: `--skip-networking`,
   tidak ada listener TCP baru (`ss` sebelum/sesudah), aplikasi
   live tidak pernah menunjuk socket/DB drill.

Satu butir FAIL/BLOCKED/NOT RUN pada 22:25 = NO-GO Fase 1.

## 6) Dump final terpisah (Fase 1B)

Dump final adalah berkas **terpisah** dari dump drill, diambil
22:30–22:45 sesudah quiescence durabel terbukti (ingress
notify/callback/checkout/rematch ditahan tanpa 2xx yang
menghilangkan pembayaran, tidak ada writer in-flight): nama,
SHA256, ukuran, dan `gzip -t` sendiri; ukuran wajar terhadap dump
drill (beda material = STOP). Restore ulang atas dump final hanya
bila waktu + disk mengizinkan; bila tidak, bukti drill 1A +
integritas dump final adalah gerbangnya, dicatat apa adanya.
Belum PASS 22:45 = lepas quiescence, pulihkan cron, tanpa mutasi.

## 7) Verdict

- **Feasibilitas drill: PASS** — eksekutor berwenang tersedia
  malam ini (Muse root-key + owner siaga cadangan manual),
  workflow admin normal tanpa bypass classifier, isolasi
  instans/socket/datadir/DB tanpa ingress dapat dibangun dari
  biner yang terbukti ada, disk longgar terukur, anggaran waktu
  terukur muat Fase 1 ≤22:25.
- **Drill aktual: NOT RUN** sampai Fase 1 malam ini; PASS hanya
  dari bukti §5. Backup laptopgrt2 04:31 bukan pengganti drill
  Warganet ini.
- Tanpa merge/pilot/rilis umum/capture/replay/kirim live/charge.
  **HOLD preflight, bukan RELEASE APPROVED.**
