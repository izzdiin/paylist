# Audit73 — Jadwal jendela maintenance ditetapkan owner + checklist preflight hari-H

**Addendum Audit78 — jadwal baru ditetapkan owner (17 Desember
2026), menggantikan jadwal di bawah bila bertentangan:**
jendela Warganet 17 Desember 02:00–03:00 WIB tidak dibuka
(Fase 0 NO-GO, Audit77). Jendela baru Warganet **Kamis
17 Desember 2026 22:30–23:30 WIB**, hard stop mutasi baru
**23:25**; akses root laptopgrt via kunci terbukti;
**DDL/port produksi dilarang siang ini**. Persiapan mulai
**21:00**, Fase 0 read-only PASS **≤21:30** (lewat = jendela
tidak dibuka, cron tidak dijeda), jeda sync `*/30`
laptopgrt2 **21:45–21:55** entri persis
`/etc/cron.d/laptopgrt2-sync` dipulihkan persis walau
NO-GO/abort, Fase 1 PASS **≤22:25**. Checklist operatif
adalah `audit75-checklist.md` addendum Audit78 (§3 tabel
fase). v2New tetap jadwal awal **Jumat 18 Desember 2026
02:00–03:30 WIB** (hard stop 03:25), preflight mulai
**00:30**, sesudah Warganet 17 Desember 22:30–23:30
terverifikasi. Status tetap
HOLD preflight, bukan RELEASE APPROVED.

**Status: HOLD preflight, bukan RELEASE APPROVED.** Produksi tidak
dieksekusi sekarang. Eksekusi hanya di jendela masing-masing billing
sesudah preflight hari-H PASS. Usulan tanggal Audit73 (18/19 Des)
digantikan penetapan owner di bawah ini. Checklist ini diperbarui
Audit74 (16 Des 2026) dan diterbitkan terpin di `audit74/`:
freeze deV2 baru `57ee5f88…` menggantikan `b25183bf…`, gerbang
allowlist BANGKA produksi + smoke harga Promo 50Mbps 169000,
kunci produksi segar, dan parkir cron staging eksplisit di jendela.
Addendum tabrakan cron (keputusan owner opsi A, 16 Des 2026):
butir jeda cron eksplisit per jendela ditambahkan di bawah —
sync DB warganet `*/30`, backup stbjkt 02:00, cleanup .jfif
03:30 — menggantikan quiescence generik untuk tiga cron itu.

**Addendum Audit75 (16 Des 2026, review Audit74 `7762238010`):**
checklist operatif hari-H adalah `audit75-checklist.md` —
checkpoint fase terpisah per billing (Fase 0 pra-jendela tanpa
mutasi produksi, Fase 1 preflight pra-mutasi, Fase 2 checkpoint
DB/DDL, Fase 3 port kode, Fase 4 verifikasi pasca + tick deny
terjadwal pertama produksi sebagai pending closure), waktu
abort eksplisit per fase, dan rumus disk dump+restore+temp.
Checklist di bawah ini dipertahankan sebagai riwayat dan
rincian gerbang; bila bertentangan, Audit75 yang berlaku.
Koreksi terverifikasi read-only 16 Des ±14:08 WIB: entri sync
`*/30` berada di **laptopgrt2** (`/etc/cron.d/laptopgrt2-sync`,
tujuan standby), bukan laptopgrt (sumber live, tersedia
424.582.799.360 B); stbjkt tersedia 2.850.627.584 B dengan
klon+dump audit68 342.441.277 B masih ada — angka 2,7 GB bukan
bukti cukup tanpa rumus Audit75 §4. Cron yang dijeda dipulihkan
walau NO-GO/abort dan run berikutnya diverifikasi atau dicatat
pending closure (backup stbjkt + cleanup .jfif run berikutnya
19 Des, di luar jendela v2New).

**Addendum klarifikasi Audit75 final + ratifikasi owner
(16 Des 2026, review `7768993410`, bukti
`audit76-ratifikasi.md`):** owner meratifikasi superset
EXPIRED pada exporter legacy sebagai kebijakan keamanan
sementara — boleh mengurangi ketersediaan alokasi, tidak
pernah melepas klaim yang belum pasti, **tanpa mutasi
EXPIRED**; persetujuan exporter RO di stbjkt selama jendela
Warganet sudah tercatat dan tidak diminta ulang. Rumus
legacy persis, rentang termasuk nol, identitas sumber,
grant terbatas, dan HMAC per arah diverifikasi; transisi
penuh sesudah DDL v2New diverifikasi ulang, dan bila v2New
berhenti di checkpoint DB maka exporter penuh yang
kompatibel harus tersedia atau alokasi Warganet tetap
fail-closed dan operator diperingatkan. Klarifikasi yang
mengikat checklist operatif `audit75-checklist.md`:

- [ ] **70 tabel adalah hitungan harapan, bukan bukti
  paritas.** Verifikasi definisi tabel/kolom/indeks/trigger
  aktual + kompatibilitas restore standby; standby
  (laptopgrt2) tidak ditetapkan failover sebelum sync
  pertama pasca-jendela terverifikasi.
- [ ] **DDL parsial bukan checkpoint kompatibel otomatis.**
  Verifikasi skema aktual + smoke kode lama PASS sebelum
  ingress dibuka lagi; selain itu ingress tetap ditahan,
  pause/manual, eskalasi owner/auditor.
- [ ] **ALTER tak terbatas tidak dimulai dekat hard stop.**
  Anggaran durasi worst-case terukur + waktu recovery yang
  disisihkan harus muat sebelum batas abort fase/hard stop.
- [ ] **Estimasi disk** mencakup dump/klon + indeks, temp,
  undo, dan binlog, masing-masing pada path filesystem
  aktualnya; **tanpa menghapus backup** untuk memaksa muat.
- [ ] **Grant akun baru diverifikasi di dalam jendela**
  (`SHOW GRANTS`, scope host persis) sebelum akun dipakai,
  bukan syarat pra-jendela.

Jadwal operatif adalah addendum Audit78 di atas: Warganet
Kamis 17 Des 2026 22:30–23:30 WIB (hard stop **23:25**,
persiapan mulai 21:00), v2New Jumat 18 Des 2026
02:00–03:30 WIB (hard stop **03:25**, preflight mulai
00:30) sesudah Warganet terverifikasi. Status tetap HOLD preflight, bukan RELEASE
APPROVED.

## Jadwal (penetapan owner, revisi Audit78 17 Des 2026)

- **Warganet: Kamis 17 Desember 2026, 22:30–23:30 WIB**
  (60 menit), hard stop mutasi baru 23:25. Persiapan mulai
  21:00; Fase 0 read-only PASS ≤21:30 atau jendela tidak
  dibuka; jeda sync laptopgrt2 21:45–21:55; Fase 1 PASS
  ≤22:25.
- **v2New: Jumat 18 Desember 2026, 02:00–03:30 WIB**
  (90 menit), hard stop 03:25, preflight mulai 00:30, hanya
  sesudah Warganet 17 Desember 22:30–23:30 terverifikasi.
  Bila Warganet tidak terverifikasi, jendela v2New tidak
  dibuka dan dijadwal ulang atas konfirmasi owner.

Satu jendela per billing: checkpoint DB dulu, lalu port kode hanya
bila gerbang kode PASS di jendela yang sama. Bila checkpoint DB
sukses tetapi gerbang kode gagal, berhenti di skema kompatibel +
kode lama + containment ON; tanpa restore/drop buta.

## Checklist preflight hari-H — Warganet (17 Des, persiapan 21:00, jendela 22:30–23:30 WIB)

Sebelum membuka jendela, semua harus PASS; satu FAIL = jendela tidak
dibuka / eksekusi berhenti di titik aman:

- [ ] Hash persis: DDL final WG `f3556454…`, freeze integrasi WG
  `c2db7bad…` (25 berkas), verify SQL 74 trigger; berkas yang
  dilandingkan hash-nya sama persis dengan freeze teruji.
- [ ] Backup hari-H di luar webroot (dump konsisten + berkas yang
  diganti, mode 700/600, SHA256+ukuran tercatat) dan restore drill
  ke klon terisolasi terbukti sebelum mutasi.
- [ ] Quiescence: tidak ada writer/job in-flight, cron terkait
  dijeda, ingress notify/callback/checkout/rematch ditahan
  durabel (tanpa 2xx yang menghilangkan pembayaran), single-writer.
- [ ] Jeda cron eksplisit Warganet (Audit78): sync DB
  warganet laptopgrt→laptopgrt2 `*/30` menembak 22:00,
  22:30, 23:00, dan 23:30 — jeda **21:45–21:55** dengan
  memindahkan
  `/etc/cron.d/laptopgrt2-sync` **di laptopgrt2** (tujuan;
  terverifikasi Audit75 entri tidak ada di laptopgrt) ke backup
  `.bak` di luar
  `cron.d` (backup dulu, catat jam jeda, entri persis
  `*/30 * * * * root /usr/local/bin/sync-from-laptopgrt.sh
  >> /var/log/laptopgrt-sync.log 2>&1`), verifikasi tidak
  ada proses sync/dump/restore berjalan sebelum jendela
  dibuka. Entri dipulihkan persis walau NO-GO/abort.
  Dump bersamaan DDL adalah pola yang menggagalkan backup
  14–15 Des. Aktifkan lagi sesudah verifikasi pasca-jendela,
  verifikasi sync pertama sesudahnya SELESAI di log, catat jam
  aktif lagi di bukti jendela; lupa mengaktifkan lagi = FAIL
  penutupan jendela.
- [ ] Grant/definer least-privilege persis daftar Audit72; akun
  migrasi tidak memakai ulang akun overprivileged; `log_bin`/SQL_MODE
  sesuai rehearsal, beda = STOP.
- [ ] Kohort historis: 49 ID eksplisit Audit73 §3 diverifikasi ulang
  read-only (35 NULL + 14 kosong); delta per ID direkonsiliasi,
  tidak memaksa 49, tidak memasukkan label kosong baru.
- [ ] Deny segar: snapshot otoritatif produksi terimpor atomik,
  status FRESH, TTL dari umur sumber; stale/gagal = fail-closed,
  alokasi tidak diaktifkan. Kunci produksi segar dibuat **di dalam
  jendela saja** (HMAC baru, kunci pull baru per arah dengan
  fingerprint tercatat, akun RO baru scope host persis diverifikasi
  `SHOW GRANTS` bukan `@%`, known_hosts terpin) dan identitas
  sumber persis dari state live hari-H
  (`--expect-db/--expect-user/--expect-hostname/--expect-server-id`,
  label `*-prod`); kunci staging tidak dipakai produksi, satu beda
  = STOP. Parkir cron staging eksplisit sebelum cron produksi:
  pindah `/etc/cron.d/paylist-deny-refresh` staging ke backup
  `.bak` di luar `cron.d`/webroot, cabut baris forced-command
  staging dari `authorized_keys` (backup dulu), verifikasi tidak
  ada cron/proses/label `*-staging`/`A72_ALLOW_STAGING_SOURCE`
  tersisa di jalur produksi, pasang produksi di direktori terpisah
  root 700 (berkas 700/600 root), dua generasi segar + kegagalan
  sumber + status sebelum cron produksi diaktifkan.
- [ ] Containment B hardcode ON terverifikasi semua caller (web SAPI
  + CLI/cron), checkout Midtrans OFF, min_writer_version=1,
  918/919/920 utuh.
- [ ] Rollback pause/manual siap: pause + rilis manual terbukti
  tepat sekali, SLA review ≤24 jam; rollback tidak membuka rematch
  rentan, tidak restore/drop buta.
- [ ] Sesudah DDL: paritas skema (tabel/kolom/indeks/74 trigger +
  hash badan), smoke kode lama (login/checkout/render/notify
  negatif), invarian finansial (tanpa kredit ganda/hilang/salah,
  karantina nol kredit).
- [ ] Sesudah port (bila gerbang kode PASS): smoke SAPI nyata,
  first-delivery tertunda terkarantina/terikat benar, duplikat
  idempoten, rilis manual tepat sekali, deny-refresh generasi
  segar terjadwal berjalan.

## Checklist preflight hari-H — v2New (18 Des, preflight 00:30, jendela 02:00–03:30 WIB)

Syarat tambahan di atas checklist Warganet (disesuaikan billing):

- [ ] Warganet terverifikasi pasca-jendela 17 Des malam
  (22:30–23:30 WIB) (invarian
  finansial + smoke + deny segar); belum terverifikasi = jendela
  v2New tidak dibuka.
- [ ] Hash persis: DDL final v2New `142007f6…`, freeze deV2 baru
  Audit74 `57ee5f8898492b48aca3bda8f482e47d96968ca337a4d3369c8d1060bd8da35c`
  (31 berkas, menggantikan freeze Audit73 `b25183bf…`; satu berkas
  berubah `functions/router_scope.php` `24e48d0e…` perbaikan regex
  kanonis `\A…\z` + tolak overflow >99.999.999), verify SQL
  74 trigger. Gerbang allowlist: `REGISTRASI_PUBLIK_ROUTER=BANGKA`
  produksi terpasang eksplisit sebelum port (per Audit74 belum
  terpasang di produksi; tanpa itu registrasi publik fail-closed
  semua router), render publik tepat router BANGKA + 8 paket jual,
  POST publik router lain/`__default__` ditolak, dua baris router
  legacy BANGKA ID 1 dan 2 tidak diubah.
- [ ] Smoke harga katalog produksi: Promo 50Mbps = **169000**
  (harga produksi aktual Audit74, bukan 159000 fixture staging
  deV2); harga/biaya tertulis adalah nilai server-side, biaya
  instalasi paket jual aktual Rp0 (aturan Family 3Mbps 350000
  hanya bila paket itu ada di katalog). Regresi kanonis deV2 503
  atas freeze baru `57ee5f88…` **NOT RUN** per Audit74 — keputusan
  rerun lewat jalur yang disetujui dicatat sebelum port bila
  disyaratkan auditor/owner.
- [ ] Mapping BANGKA satu merchant/satu alias; dua baris router
  legacy ID 1 dan 2 tidak dihapus/diubah, perilaku seleksi router
  tidak berubah; registrasi menolak unknown/ambigu/`__default__`
  tanpa otorisasi eksplisit.
- [ ] Ruang disk stbjkt cukup untuk dump + klon restore drill;
  backup di luar webroot, restore terbukti sebelum mutasi.
- [ ] Jeda cron eksplisit v2New (addendum 16 Des): backup harian
  stbjkt ke Drive 02:00 (`backup-to-drive.sh`, mysqldump
  --all-databases) persis saat jendela dibuka — jeda khusus
  malam itu atau majukan ke sebelum preflight 01:30 supaya
  backup hari-H tetap ada; cleanup .jfif WA stbjkt 03:30 persis
  di ujung jendela — jeda malam itu. Backup dulu sebelum
  mengubah entri cron, catat jam jeda, verifikasi tidak ada
  proses backup/cleanup berjalan sebelum jendela dibuka.
  Aktifkan lagi sesudah jendela, verifikasi run berikutnya
  masing-masing, catat jam aktif lagi di bukti jendela; lupa
  mengaktifkan lagi = FAIL penutupan jendela.
- [ ] Deny segar + merchant registry terverifikasi; alert tetap
  disabled (seed enabled=0, tanpa cron alert produksi), D35 utuh.
  Kunci produksi segar + identitas sumber persis + parkir cron
  staging eksplisit sama seperti checklist Warganet di atas,
  termasuk di host bersama stbjkt (produksi di direktori terpisah,
  tidak menimpa staging diam-diam, tidak ada dua orkestrasi
  berebut generation).
- [ ] Checkout Midtrans OFF, kanal Midtrans v2New nonaktif di luar
  scope MVP, containment ON, min_writer_version=1, 918/919/920 utuh.
- [ ] Sesudah DDL/port: paritas skema, smoke kode lama dan
  registrasi (harga katalog server-side, captcha/sesi), invarian
  finansial, first-delivery/duplikat/rilis manual tepat sekali.

## Batas

Tanpa merge/pilot/rilis umum/capture/replay antrean lama/kirim
live/charge nyata. B14/CAPTURE false, Tripay deferred, D19 owner,
D35 tetap. Hard stop mutasi baru Warganet 23:25, v2New 03:25.
First-delivery P0 produksi baru tertutup sesudah port
ter-scope terverifikasi per billing.
