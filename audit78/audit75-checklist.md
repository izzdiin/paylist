# Audit75 — Checklist checkpoint fase per billing (revisi Audit74 `7762238010`)

**Addendum Audit78 — jadwal baru ditetapkan owner (17 Desember
2026):** jendela Warganet Kamis 17 Desember 2026
**02:00–03:00 WIB tidak dibuka** (Fase 0 NO-GO, Audit77) dan
digantikan jendela baru **Kamis 17 Desember 2026
22:30–23:30 WIB**, hard stop mutasi baru **23:25**. Akses root
laptopgrt via kunci terbukti; **DDL/port produksi dilarang
siang ini** — tidak ada mutasi produksi sebelum jendela.
Mulai persiapan **21:00**; Fase 0 read-only PASS **≤21:30**,
lewat 21:30 belum PASS = **jendela tidak dibuka dan cron tidak
dijeda**. Jeda sync `*/30` di laptopgrt2 **21:45–21:55**,
entri persis §1, dipulihkan persis walau NO-GO/abort pada semua
jalur keluar. Fase 1 (1A jeda + preflight + backup/restore
drill) PASS **≤22:25**; belum PASS = NO-GO, pulihkan cron,
tanpa mutasi. Fase 1B quiescence + dump final membuka jendela
22:30–22:45, lalu Fase 2–4 di dalam jendela (§3). v2New
tetap jadwal awal **Jumat 18 Desember 2026 02:00–03:30 WIB**
(hard stop **03:25**), preflight mulai **00:30**, hanya
sesudah Warganet 17 Desember 22:30–23:30 terverifikasi;
belum terverifikasi = jendela v2New tidak dibuka. Status tetap HOLD preflight, bukan
RELEASE APPROVED; addendum ini menggantikan semua jam
Warganet/v2New lama di bawah bila bertentangan.

**Status: HOLD preflight, bukan RELEASE APPROVED, bukan izin
merge/pilot/rilis umum/capture/replay antrean lama/kirim
live/charge nyata.** Dokumen ini merevisi checklist
`audit73-jadwal.md` yang mencampur gerbang pra-mutasi dan
pasca-DDL/port menjadi checkpoint fase terpisah per billing,
sesuai review independen Audit74. Jadwal operatif adalah
addendum Audit78 di atas: **Warganet Kamis 17 Desember 2026
22:30–23:30 WIB** (persiapan mulai 21:00); **v2New Jumat
18 Desember 2026 02:00–03:30 WIB** (preflight mulai 00:30),
hanya sesudah Warganet terverifikasi. Satu fase FAIL = berhenti di titik aman
fase itu, bukan lanjut ke fase berikutnya. Lestarikan di semua
fase: log **918/919/920**, containment B **ON**, checkout
Midtrans **OFF**, `min_writer_version=1`, B14/CAPTURE **false**,
Tripay **deferred**, D19 owner, D35 alert disabled.

**Addendum klarifikasi Audit75 final + ratifikasi owner
(16 Desember 2026, review `7768993410`, dicatat di
`audit76-ratifikasi.md`):** owner meratifikasi superset
EXPIRED pada exporter legacy sebagai kebijakan keamanan
sementara — boleh mengurangi ketersediaan alokasi, tidak
pernah melepas klaim yang belum pasti, dan **tanpa mutasi
EXPIRED**. Persetujuan exporter RO di stbjkt selama jendela
Warganet sudah tercatat; tidak diminta ulang. Klarifikasi
berikut mengikat dan menggantikan tafsir yang bertentangan
di checklist ini: hitungan 70 tabel hanya harapan, bukan
bukti paritas (§1, §6); DDL parsial bukan checkpoint
kompatibel otomatis (§5 Fase 2); ALTER tak terbatas tidak
dimulai dekat hard stop (§3); estimasi disk mencakup
indeks/temp/undo/binlog pada path filesystem aktual (§4);
grant akun baru diverifikasi di dalam jendela (§2, §5).
Jadwal dan hard stop operatif mengikuti addendum Audit78:
Warganet 17 Desember 2026 22:30–23:30 WIB, hard stop
**23:25**; v2New Jumat 18 Desember 2026 02:00–03:30 WIB,
hard stop **03:25**, preflight mulai 00:30, sesudah
Warganet terverifikasi.

Aturan fase yang mengikat kedua billing:

- **Tidak ada kunci/akun/config/DDL/port produksi sebelum
  jendela (22:30)**, dan DDL/port produksi dilarang siang
  17 Desember. Fase 0–1A hanya read-only + jeda cron
  terotorisasi + backup/restore drill ke klon terisolasi.
  Akses root laptopgrt via kunci yang terbukti hanya dipakai
  read-only pada Fase 0–1A.
- **Backup/restore drill dan quiescence terbukti sebelum mutasi
  apa pun** (Fase 1 sebelum Fase 2/3).
- **Waktu abort eksplisit per fase** (tabel §3). Lewat batas =
  abort fase berikutnya, bukan memperpanjang jendela diam-diam;
  perpanjangan hanya keputusan owner tercatat.
- **Cron yang dijeda dipulihkan walau NO-GO/abort**, pada semua
  jalur keluar. Run berikutnya diverifikasi; bila run berikutnya
  di luar jendela, dicatat sebagai **pending closure** (§6),
  bukan dianggap selesai.
- **Tanpa hapus backup/klon lama untuk memaksa ruang disk
  cukup.** Penghapusan hanya izin per item owner, di luar
  checklist ini.
- **Tanpa restore menimpa DB live.** Restore drill hanya ke
  klon/instance terisolasi bernama beda; arah sync diverifikasi
  sumber→tujuan sebelum jeda dan sebelum pemulihan (§2).

## 1) Bukti read-only 16 Desember 2026 ±14:08 WIB (worker A)

Cek SSH read-only (cloudflared, kunci `muse_bridge`,
`UserKnownHostsFile` eksplisit, stdin `/dev/null`), tanpa mutasi:

| Host | Peran | Disk `/` tersedia | Bukti lain |
|---|---|---|---|
| laptopgrt (`warganet-AOHAPPY`) | produksi Warganet (sumber sync) | **424.582.799.360 B** (396G, 9%) | `/etc/cron.d/` hanya anacron/e2scrub_all/php/zfsutils-linux — **entri sync tidak ada di host ini** |
| laptopgrt2 | standby/staging Warganet (tujuan sync) | **277.091.233.792 B** (259G, 7%); `/tmp` tmpfs 919M | `/etc/cron.d/laptopgrt2-sync` ada (225 B, root) |
| stbjkt (`warganet`) | produksi v2New + deV2 staging | **2.850.627.584 B** (2,7G, 82%); `/tmp` tmpfs tersedia 1.003.634.688 B | klon+dump audit68 masih ada: `/usr/local/app/v2New-backups/audit68-20261215` = **342.441.277 B** |

Entri cron persis yang dijeda (terverifikasi isi hari ini):

- **Warganet — di laptopgrt2 (tujuan), bukan laptopgrt:**
  `/etc/cron.d/laptopgrt2-sync` berisi
  `*/30 * * * * root /usr/local/bin/sync-from-laptopgrt.sh >> /var/log/laptopgrt-sync.log 2>&1`.
  Koreksi atas checklist lama yang tidak menyebut host jeda.
- **v2New — backup:** crontab root stbjkt
  `0 2 * * * /usr/local/bin/backup-to-drive.sh >> /var/log/backup-to-drive.log 2>&1`
  (run 16 Des SELESAI 02:02:48, durasi ±2 mnt 46 dtk).
- **v2New — cleanup:** `/etc/cron.d/wa-jfif-cleanup` berisi
  `30 3 * * * root /usr/local/bin/clean-wa-jfif.sh`.

Arah sync terverifikasi dari skrip + log: sumber = DB
`warganet` live di **laptopgrt** (`ssh laptopgrt
/home/warganet/bin/sync-dump.sh`), tujuan = DB `warganet`
standby di **laptopgrt2** (DROP/CREATE hanya di laptopgrt2;
guard menolak restore bila ada tulisan lokal ke DB tujuan sejak
sync terakhir). Log 16 Des 12:00–14:00: dump **2,9M, 39 tabel**,
restore OK, SELESAI tiap 30 menit, durasi ±27 dtk. Skrip
menerima ≥30 tabel dan memperingatkan bila tabel restore ≠ dump,
jadi sync pertama pasca-DDL Warganet **diharapkan
menunjukkan 70 tabel** (39 lama + 31 baru); 39 tabel =
sumber salah/DDL tidak ikut = FAIL penutupan. **70 adalah
hitungan harapan, bukan bukti paritas yang cukup:**
penutupan juga menuntut verifikasi definisi tabel/kolom/
indeks dan trigger aktual di standby terhadap sumber,
serta kompatibilitas restore standby (restore selesai
tanpa error dan skema hasil restore dapat dipakai).
Selama jeda dan sampai sync pertama pasca-jendela
terverifikasi dengan bukti itu, **laptopgrt2 tidak
ditetapkan sebagai failover** (standby basi sejak sync
terakhir 21:30).

Ukuran terukur untuk anggaran disk (Audit68): dump v2New gzip
**15.703.819 B** (26 dtk), restore klon **296 dtk**, direktori
dump+klon **342.441.277 B** (klon datadir ±327 MB). Angka
2,7 GB bebas stbjkt sendiri **bukan bukti cukup**; kecukupan
dinilai dari rumus §4, diukur ulang hari-H.

## 2) Fase 0 — Pra-jendela, tanpa mutasi produksi

Selesai sebelum jeda cron apa pun. Semua read-only di produksi;
bukti staging/klon boleh dipakai. **Abort Fase 0 = jendela tidak
dibuka dan cron tidak dijeda.**

- [ ] Mulai 21:00, PASS ≤21:30. Akses root laptopgrt via
  kunci diverifikasi read-only (host/user persis, tanpa
  mutasi); status persiapan migrator/direktori/cron
  Audit77 dibaca apa adanya. Akses root tidak terbukti atau
  Fase 0 belum PASS lewat 21:30 = jendela tidak dibuka.

- [ ] Hash persis artefak: DDL final WG `f3556454…` / v2New
  `142007f6…`, freeze integrasi WG `c2db7bad…` (25 berkas),
  freeze deV2 `57ee5f88…` (31 berkas), verify SQL 74 trigger.
  Berkas yang akan dilandingkan = berkas teruji, hash sama.
- [ ] Khusus v2New: diff final tersanitasi + manifest penuh
  diterbitkan dan diff tepat satu berkas
  (`functions/router_scope.php`) terverifikasi terhadap freeze
  Audit73. Regresi terarah 71/0 + 8/0 diterima bersyarat atas
  diff persis itu; regresi kanonis 503 atas freeze baru
  diutamakan bila harness yang disetujui tersedia, bukan
  penghambat Warganet. **Diff persis tidak bisa diverifikasi =
  gerbang kode v2New (Fase 3) HOLD**, checkpoint DB aditif
  kompatibel tidak ikut terblokir blanket.
- [ ] Grup total aktif ganda pre-existing (4 grup per staging
  Audit74) diklasifikasi read-only per billing di produksi:
  daftar grup, nominal, status kode; bukti staging/klon bahwa
  matching ambigu masuk karantina dengan **kredit nol**, tanpa
  pemenang arbitrer, tanpa cleanup/re-alokasi. Tidak terbukti =
  auto-settlement terdampak HOLD (Fase 3 tidak GO), bukan
  pemblokir blanket Fase 2.
- [ ] Kohort historis Warganet 49 ID (35 NULL + 14 kosong)
  diverifikasi ulang read-only, delta per ID direkonsiliasi;
  36 yatim + 2 nonpositif tidak pernah auto-allocate/settle;
  residual alokasi manual checkout yatim boleh ditunda hanya
  bila guard mencegah kredit dan tidak ada ambiguitas baru.
  Tanpa backfill massal, tanpa label kosong baru.
- [ ] Katalog/registrasi v2New read-only: Promo 50Mbps produksi
  **169000**, 8 paket jual, dua baris router legacy BANGKA
  ID 1 dan 2 tidak diubah; rencana pasang
  `REGISTRASI_PUBLIK_ROUTER=BANGKA` di Fase 3 (belum terpasang =
  fail-closed, bukan dipasang di Fase 0).
- [ ] Sumber deny Warganet dirancang/dibuktikan dari **exporter
  RO produksi v2New yang kompatibel skema legacy**, sebelum
  port v2New — bukan staging, bukan bergantung migrasi skema
  v2New. Superset EXPIRED exporter legacy diratifikasi owner
  16 Desember 2026 sebagai kebijakan keamanan sementara
  (`audit76-ratifikasi.md`): boleh mengurangi ketersediaan,
  tidak pernah melepas klaim belum pasti, **tanpa mutasi
  EXPIRED**. Persetujuan exporter RO di stbjkt selama jendela
  Warganet sudah tercatat, tidak diminta ulang. Yang
  diverifikasi: rumus legacy persis, rentang termasuk nol,
  identitas sumber, grant terbatas, dan HMAC per arah;
  transisi penuh sesudah DDL v2New diverifikasi ulang di
  jendela v2New. Bila v2New berhenti di checkpoint DB,
  exporter penuh yang kompatibel harus tersedia, atau
  alokasi Warganet tetap fail-closed dan operator
  diperingatkan. Tanpa kunci/cron lintas lingkungan.
- [ ] Disk diukur ulang (df byte persis) dan rumus §4 dihitung
  dengan angka hari-H, termasuk ukuran tabel terbesar billing
  (read-only) untuk temp ALTER, **indeks, temp, undo, dan
  binlog**, masing-masing pada **path filesystem aktualnya**
  (datadir, tmpdir, lokasi undo/binlog, direktori backup).
  Rumus tidak muat = NO-GO, tanpa menghapus backup/klon lama.
- [ ] Arah sync + entri cron persis diverifikasi ulang terhadap
  §1 (host, isi entri, hash skrip sync); beda dari §1 = STOP,
  checklist diperbarui dulu.
- [ ] Keadaan lestari read-only: 918/919/920, containment ON
  semua caller (web SAPI + CLI/cron), checkout OFF, min=1,
  alert disabled/D35, grant/definer least-privilege persis
  daftar Audit72 untuk akun yang sudah ada,
  `log_bin`/SQL_MODE sesuai rehearsal. **Grant akun baru
  diverifikasi di dalam jendela** saat akun dibuat dan
  sebelum dipakai (Fase 2/3) — bukan syarat pra-jendela
  yang mustahil karena akunnya belum boleh dibuat.
- [ ] Rollback pause/manual siap (pause + rilis manual tepat
  sekali terbukti di staging, SLA review ≤24 jam); operator,
  owner, dan jalur eskalasi auditor siaga pada jam jendela.
- [ ] Khusus v2New: Warganet Fase 4 dalam-jendela PASS tercatat;
  tick deny terjadwal pertama produksi Warganet (§6) sudah
  diverifikasi bila jam tick-nya jatuh sebelum Fase 0 v2New —
  tick gagal belum dinilai = NO-GO Fase 0 v2New.

## 3) Batas waktu dan abort per fase (WIB)

| Fase | Warganet 17 Des (jendela 22:30–23:30) | v2New 18 Des (jendela 02:00–03:30) | Abort |
|---|---|---|---|
| 0 Pra-jendela read-only | mulai **21:00**, PASS ≤ **21:30** | preflight mulai **00:30**, PASS ≤ **01:00**, sesudah Warganet terverifikasi | Lewat batas PASS belum PASS: jendela tidak dibuka, cron tidak dijeda |
| 1A Jeda cron + preflight + drill | jeda sync laptopgrt2 **21:45–21:55** (sebelum tembakan 22:00), Fase 1 PASS ≤ **22:25** | jeda **01:15–01:25** (backup dimajukan selesai <01:30 bila opsi itu dipilih), PASS ≤ **01:55** | Belum PASS di batas: NO-GO, pulihkan cron persis walau NO-GO, tanpa mutasi |
| 1B Quiescence + dump final | 22:30–**22:45** | 02:00–**02:20** | Belum PASS di batas: lepas quiescence, pulihkan cron, tanpa mutasi |
| 2 Checkpoint DB/DDL | mulai ≤22:45, verify PASS ≤ **23:00** | mulai ≤02:20, verify PASS ≤ **02:50** | Lewat batas: abort Fase 3, nilai state apa adanya — checkpoint kompatibel + kode lama + containment ON hanya sesudah verifikasi skema + smoke kode lama PASS; DDL parsial tanpa bukti itu = ingress ditahan, pause/manual, eskalasi |
| 3 Port kode | mulai ≤23:00, selesai ≤ **23:20** | mulai ≤02:50, selesai ≤ **03:15** | Smoke FAIL/lewat batas: rollback kode/config ke `.bak`, DB checkpoint tetap, containment ON |
| 4 Verifikasi pasca | dalam jendela ≤ **23:30** | dalam jendela ≤ **03:30** | FAIL: containment/pause tetap, checkout OFF, eskalasi owner; pending closure §6 tetap dicatat |

Hard stop mutasi baru: Warganet **23:25**, v2New **03:25** —
sesudah itu hanya verifikasi, pemulihan cron/ingress, dan
pencatatan. **ALTER yang durasinya tak terbatas/tidak
terukur tidak dimulai dekat hard stop:** sebelum ALTER
dimulai, anggaran durasi worst-case yang terukur (dari
rehearsal/ukuran tabel aktual) ditambah waktu recovery
yang disisihkan harus muat sebelum batas abort fase dan
hard stop; tidak muat atau worst-case tidak terukur =
ALTER tidak dimulai, berhenti di titik aman dan eskalasi
owner. Abort di tengah DDL: jangan retry buta, jangan
restore/drop; nilai state dengan verify SQL, kode lama +
containment ON, keputusan owner/auditor sebelum langkah
berikutnya (DDL idempoten ter-rehearsal bukan izin retry tanpa
state diketahui).

## 4) Anggaran disk eksplisit (dump + restore + temp)

Rumus GO Fase 1, dihitung dengan angka hari-H sebelum drill:

```
tersedia_awal ≥ dump_drill + klon_datadir + dump_final
              + temp_ALTER(tabel terbesar) + indeks_baru
              + temp + undo + binlog selama jendela
              + berkas kode/config
              + margin_bebas_akhir ≥ 1 GiB
```

Setiap komponen diukur pada **path filesystem aktual**
tempat ia akan ditulis (datadir, tmpdir ALTER, lokasi
undo, lokasi binlog, direktori backup/klon) dengan df
byte persis per filesystem — komponen di filesystem lain
tidak boleh menumpang angka bebas filesystem utama, dan
sebaliknya. **Tanpa menghapus backup**/klon lama untuk
memaksa rumus muat; penghapusan hanya izin per item owner
di luar checklist ini.

- **v2New/stbjkt:** basis terukur Audit68 dump gzip 15,7 MB,
  klon ±327 MB. Anggaran konservatif 2× basis: dump drill
  32 MB + klon 650 MB + dump final 32 MB + kode/config 50 MB
  = **764 MB**, + margin 1 GiB = **1,84 GB** sebelum temp
  ALTER. Angka 764 MB/1,84 GB itu **belum** memuat indeks
  baru, temp, undo, dan binlog pada path filesystem
  aktualnya (klarifikasi Audit75 final) — komponen itu
  diukur dan ditambahkan hari-H sebelum GO Fase 1, bukan
  dianggap nol. Tersedia aktual 16 Des **2,85 GB**, jadi
  sisa ruang untuk temp ALTER + indeks/temp/undo/binlog
  bersama-sama maksimum ±**1,0 GB** pada filesystem yang
  sama: GO bersyarat jumlah terukur komponen itu muat dan
  df hari-H tidak memburuk material. Dump di-pipe gzip langsung (tanpa salinan
  tak-terkompresi), klon tunggal (tanpa klon berulang
  ditinggalkan), **tanpa memakai `/tmp`** stbjkt (tmpfs RAM
  ±1 GB). Klon audit68 342 MB yang masih ada sudah termasuk
  dalam angka terpakai; tidak dihapus untuk memaksa muat.
- **Warganet/laptopgrt:** dump sync terukur 2,9M/39 tabel;
  anggaran sama dengan margin 1 GiB terhadap tersedia aktual
  **396G** = PASS longgar. laptopgrt2 tersedia 259G untuk
  stage sync; `/tmp` laptopgrt2 tmpfs 919M tidak dipakai untuk
  dump/klon.
- Selama Fase 1–3 df dipantau tiap checkpoint; **tersedia
  <1 GiB = abort mutasi baru**, nilai state, eskalasi owner.
  Sesudah dump drill, ukuran aktual dibandingkan anggaran:
  dump >2× basis terukur = STOP dan hitung ulang sebelum
  restore drill.

## 5) Fase 1–4 per billing

### Fase 1 — Preflight pra-mutasi

**1A (21:45–22:25, sebelum jendela; Fase 1 PASS ≤22:25):**

- [ ] Jeda cron entri persis §1, hanya entri itu:
  Warganet — jeda **21:45–21:55**: pindah
  `/etc/cron.d/laptopgrt2-sync` **di laptopgrt2** ke `.bak`
  di luar `cron.d` (backup dulu, catat jam, mode/owner/hash;
  entri persis `*/30 * * * * root
  /usr/local/bin/sync-from-laptopgrt.sh >>
  /var/log/laptopgrt-sync.log 2>&1`), sehingga tembakan
  22:00/22:30/23:00/23:30 tidak jalan; sync terakhir sah
  21:30. Entri dipulihkan persis walau NO-GO/abort (§6).
  v2New — jeda entri backup `0 2 * * *` di crontab root stbjkt
  (backup crontab ke berkas di luar webroot dulu, ubah tepat
  satu baris, verifikasi diff tepat satu baris; dilarang
  `crontab -r`) **atau** majukan backup: jalankan
  `backup-to-drive.sh` selesai + log SELESAI sebelum 01:30,
  lalu jeda entri 02:00 agar tidak dobel — pilihan dicatat
  sebelum 01:15. Jeda `/etc/cron.d/wa-jfif-cleanup` (03:30)
  dengan cara `.bak` di luar `cron.d` yang sama.
- [ ] Verifikasi tidak ada proses sync/backup/cleanup/dump/
  restore berjalan (`ps` per nama skrip persis). Proses masih
  jalan saat jeda: tunggu selesai dalam batas 1A, jangan kill
  backup/sync di tengah jalan tanpa keputusan owner; lewat
  batas Fase 1 (Warganet 22:25) = abort 1A.
- [ ] Preflight read-only ulang: hash artefak di host tujuan,
  kohort/katalog/grup ganda tidak berubah material dari
  Fase 0, keadaan lestari §2, disk rumus §4 dengan df segar.
- [ ] Backup drill di luar webroot (direktori 700, berkas 600,
  SHA256 + ukuran tercatat) dan **restore drill ke klon
  terisolasi** (instance/socket/datadir sendiri, nama DB beda,
  bind lokal): hitungan persis snapshot, 918/919/920 persis.
  Restore tidak pernah menimpa DB live dan tidak memakai
  skrip sync laptopgrt2 sebagai jalan pintas. Hostname +
  nama DB tujuan dibaca keras sebelum restore.

**1B (Warganet 22:30–22:45, awal jendela, masih pra-mutasi):**

- [ ] Quiescence: tidak ada writer/job in-flight, worker
  staging menit-an di host bersama dihitung/dijeda sesuai
  inventaris Audit74, ingress notify/callback/checkout/rematch
  ditahan durabel (tanpa 2xx yang menghilangkan pembayaran),
  single-writer terbukti.
- [ ] Dump final pasca-quiescence di luar webroot (700/600,
  SHA256 + ukuran, `gzip -t` PASS). Ukuran wajar terhadap
  dump drill; beda material = STOP. Restore drill ulang atas
  dump final hanya bila waktu + disk rumus §4 mengizinkan;
  bila tidak, bukti drill 1A + integritas dump final adalah
  gerbangnya, dicatat apa adanya.
- [ ] Keputusan GO/NO-GO Fase 2 dicatat dengan jam. NO-GO =
  lepas quiescence, pulihkan cron (§6), jendela ditutup tanpa
  mutasi.

### Fase 2 — Checkpoint DB/DDL

- [ ] DDL final persis hash Fase 0 dijalankan sekali oleh akun
  migrasi least-privilege; akun tidak memakai ulang akun
  overprivileged. **Grant setiap akun baru yang dibuat di
  dalam jendela diverifikasi di dalam jendela juga**
  (`SHOW GRANTS`, scope host persis, bukan `@%`) sebelum
  akun itu dipakai. Sebelum tiap ALTER: anggaran durasi
  worst-case terukur + waktu recovery yang disisihkan muat
  sebelum batas abort fase/hard stop (§3); ALTER tak
  terbatas tidak dimulai dekat hard stop. Kunci metadata:
  timeout terpasang, penahan transaksi terbuka = berhenti
  menilai, bukan paksa.
- [ ] Verify: paritas skema (tabel/kolom/indeks/**74 trigger**
  + hash badan), seed persis (fence min=1, alert enabled=0,
  retention `__default__`, deny meta generasi awal), verify
  SQL PASS.
- [ ] Smoke kode lama di atas skema baru (login/checkout/
  render/notify negatif), invarian finansial: tanpa kredit
  ganda/hilang/salah, karantina kredit nol, 918/919/920 utuh.
- [ ] Checkpoint dicatat: **GO Fase 3** atau **berhenti di
  checkpoint DB** (skema kompatibel + kode lama + containment
  ON; tanpa restore/drop buta). Berhenti di sini adalah hasil
  sah, bukan kegagalan yang harus dikejar dalam jendela sama.
- [ ] **DDL parsial bukan checkpoint kompatibel otomatis.**
  Bila DDL berhenti di tengah/sebagian, state itu hanya
  boleh disebut checkpoint kompatibel sesudah verifikasi
  skema aktual (definisi tabel/kolom/indeks/trigger terhadap
  harapan) **dan** smoke kode lama PASS; ingress hanya
  dibuka lagi sesudah kedua bukti itu. Selain itu ingress
  tetap ditahan, alokasi/rematch pause/manual, dan eskalasi
  owner/auditor sebelum langkah berikutnya — tanpa retry
  buta, tanpa restore/drop buta.

### Fase 3 — Port kode (hanya bila gerbang kode PASS)

- [ ] Port persis freeze terverifikasi; backup `.bak` berkas
  yang diganti di luar webroot sebelum menimpa, mode/owner
  diverifikasi sesudah (bukan hanya `php -l`).
- [ ] Config produksi di dalam jendela saja: v2New pasang
  `REGISTRASI_PUBLIK_ROUTER=BANGKA` eksplisit sebelum port
  aktif; render publik tepat BANGKA + 8 paket jual, Promo
  **169000** server-side, POST publik router lain/`__default__`
  ditolak — smoke non-mutasi/terisolasi, **tanpa membuat
  pelanggan nyata/WA/charge di produksi**.
- [ ] Deny produksi: parkir cron staging eksplisit (pindah
  `/etc/cron.d/paylist-deny-refresh` staging ke `.bak` di luar
  `cron.d`/webroot, cabut baris forced-command staging dari
  `authorized_keys` sesudah backup, verifikasi tidak ada
  label `*-staging`/`A72_ALLOW_STAGING_SOURCE` di jalur
  produksi), pasang produksi di direktori terpisah root 700
  (berkas 700/600). Kunci produksi segar dibuat **di dalam
  jendela saja**: HMAC baru, kunci pull baru per arah dengan
  fingerprint tercatat, akun RO baru scope host persis
  (`SHOW GRANTS`, bukan `@%`), known_hosts terpin, identitas
  sumber persis state live (`--expect-db/--expect-user/
  --expect-hostname/--expect-server-id`, label `*-prod`);
  kunci staging tidak dipakai produksi, satu beda = STOP.
  Sumber Warganet = exporter RO produksi v2New legacy (§2)
  dengan superset EXPIRED teratifikasi owner, tanpa mutasi
  EXPIRED; rumus persis, rentang termasuk nol, identitas
  sumber, grant terbatas akun baru, dan HMAC per arah
  diverifikasi di dalam jendela. Sesudah DDL/port v2New,
  transisi exporter penuh dan arah resiprokal diverifikasi
  ulang; bila v2New berhenti di checkpoint DB, exporter
  penuh yang kompatibel harus tersedia atau alokasi
  Warganet tetap fail-closed dan operator diperingatkan.
- [ ] **Dua generasi deny segar manual dalam jendela** diterima
  sebagai bukti jendela; tick terjadwal 6 jam tidak disyaratkan
  di dalam 60/90 menit. Bukti per generasi = meta DB
  sebelum/sesudah (generation naik tepat 1, epoch naik, count,
  digest, status FRESH), bukan grep teks generation saja.
  Exit ambigu = state tidak diketahui: baca meta/status dulu,
  jangan retry buta. Kegagalan sumber = fail-closed, alokasi
  tidak diaktifkan. Cron deny produksi hanya diaktifkan
  sesudah dua generasi + kegagalan sumber terbukti.
- [ ] Smoke SAPI nyata jalur klien sebenarnya: login/checkout/
  render, first-delivery tertunda terkarantina/terikat benar,
  duplikat idempoten, matching ambigu karantina kredit nol.
  Rilis manual tepat sekali hanya atas item karantina nyata
  dengan persetujuan owner; tanpa item nyata, bukti staging
  yang berlaku — tanpa kredit sintetis di produksi, tanpa
  replay antrean lama.
- [ ] Abort Fase 3: rollback kode/config ke `.bak`, checkpoint
  DB tetap, containment ON, cron deny produksi tidak aktif
  bila generasi belum terbukti (alokasi fail-closed).

### Fase 4 — Verifikasi pasca + tick terjadwal pertama

- [ ] Dalam jendela: invarian finansial, 918/919/920,
  containment ON, checkout OFF, min=1, alert disabled,
  deny FRESH, smoke ulang; keputusan GO/NO-GO per fase
  dilaporkan dengan jam dan bukti.
- [ ] Lepas quiescence/ingress bertahap sesudah verifikasi;
  pantau error/log pasca-lepas dalam sisa jendela.
- [ ] Pulihkan cron yang dijeda (§6) dan verifikasi run
  berikutnya atau catat pending closure.
- [ ] **Tick deny terjadwal pertama produksi** (6 jam, di luar
  jendela) = pending closure wajib: jam tick persis dari cron
  terpasang dicatat saat Fase 3, verifikasi generation naik
  tepat 1 + epoch + FRESH + rc=0 dari log dan meta, pemantauan
  kegagalan sampai tick itu terbukti. Tick gagal = insiden
  tercatat + eskalasi owner/auditor, alokasi fail-closed
  selama deny stale.

## 6) Pemulihan cron + pending closure (semua jalur keluar)

Pemulihan dilakukan walau NO-GO/abort di fase mana pun, dan
dicatat jam + hash isi sebelum/sesudah (harus sama persis
dengan entri §1, mode/owner pulih):

| Entri | Pulihkan | Run berikutnya diverifikasi |
|---|---|---|
| `laptopgrt2-sync` `*/30` (laptopgrt2) | sesudah verifikasi pasca-jendela / segera sesudah abort | Sync terjadwal pertama sesudah pemulihan (≤30 mnt): log SELESAI, dump+restore tabel sama — **39** bila abort pra-DDL, **70 diharapkan** bila pasca-DDL Warganet. Hitungan 70 saja bukan bukti paritas: definisi tabel/kolom/indeks/trigger standby dan kompatibilitas restore standby juga diverifikasi; laptopgrt2 tidak ditetapkan failover sebelum sync itu terverifikasi. Di luar 23:30 = pending closure malam itu juga |
| backup stbjkt `0 2 * * *` | sesudah jendela v2New / segera sesudah abort | Bila backup dimajukan dan SELESAI <01:30, bukti itu menutup malam jendela; run terjadwal berikutnya **19 Des 02:00** = pending closure (log SELESAI). Bila hanya dijeda tanpa dimajukan, tidak ada backup Drive malam jendela — residual dicatat, dump final Fase 1B lokal tetap disimpan, pending closure 19 Des 02:00 wajib |
| `wa-jfif-cleanup` `30 3 * * *` (stbjkt) | sesudah jendela v2New / segera sesudah abort | Run berikutnya **19 Des 03:30** = pending closure (proses/log, tanpa error) |
| tick deny produksi 6 jam | cron diaktifkan Fase 3 hanya sesudah gerbangnya | Tick pertama = pending closure Fase 4 di atas |

Register pending closure per item: entri, jam run berikutnya,
pemilik verifikasi, tenggat, bukti log yang dituntut. Jendela
tidak dinyatakan tertutup penuh selama pending closure belum
terbukti; lupa memulihkan cron = FAIL penutupan jendela.

## 7) GO/NO-GO per fase — keadaan 16 Desember 2026 ±14:08 WIB

| Fase | Warganet 17 Des 22:30–23:30 | v2New 18 Des 02:00–03:30 | Dasar |
|---|---|---|---|
| 0 | **GO persiapan, belum PASS** | **GO persiapan, belum PASS** | Klasifikasi grup ganda produksi, ukur tabel terbesar, dan (v2New) publikasi diff/manifest persis masih terbuka; disk WG longgar, v2New GO bersyarat rumus §4 |
| 1 | **HOLD** sampai jeda 21:45 hari-H, PASS ≤22:25 | **HOLD** sampai 01:15 hari-H + WG terverifikasi | Jeda cron/drill/quiescence belum waktunya; entri + arah sync + disk terverifikasi §1 |
| 2 | **HOLD** gerbang Fase 1 | **HOLD** gerbang Fase 1 | DDL tidak sebelum jendela + backup/quiescence |
| 3 | **HOLD** gerbang Fase 2 + bukti karantina ambigu | **HOLD** gerbang Fase 2 + diff persis + allowlist/169000 | Kunci/config hanya dalam jendela |
| 4 | **HOLD** | **HOLD** | Tick terjadwal pertama produksi = pending closure pasca-jendela |

Bukan RELEASE APPROVED. Tanpa merge/pilot/rilis umum/capture/
replay/kirim live/charge. First-delivery P0 produksi baru
tertutup sesudah port ter-scope terverifikasi per billing.
