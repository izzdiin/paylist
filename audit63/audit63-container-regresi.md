# Audit63 Pekerja 2 — Hapus container job exited + rerun terarah containment warganet

**Tanggal:** 15 Desember 2026, 15:58–16:02 WIB. Host `laptopgrt2`,
staging warganet saja (container utama `warganet-staging` :3110),
SSH cloudflared kunci `muse_bridge`, `UserKnownHostsFile`
eksplisit, stdin `/dev/null`, skrip berkas. Dasar: review
7728732773 butir 2 (owner menyetujui hapus hanya container exited
`paylist-job-8248-6950f7`, generation 8248, exit 255). Tanpa
mutasi produksi, tanpa force, tanpa hapus volume, tanpa prune,
tanpa menghapus apa pun selain container itu (artefak scratch
suite sendiri — marker/stub/intent — dibersihkan mekanisme suite
tak berubah). B14 dan CAPTURE_TO_ROOM_READY tetap false, Tripay
deferred, D19 owner, D35 tetap.

## 1) Verifikasi sebelum hapus (15:58–16:00 WIB)

- Target persis satu: `paylist-job-8248-6950f7`, ID immutable
  `e75a044fae7261f1f98b00ba4a816125cab7545a8f8aa50b00d68901bdf0c1f9`,
  `Exited (255)`, dibuat 13:00:32 WIB, mulai 13:00:34 WIB,
  selesai 13:00:39 WIB, `Pid=0`, `RestartCount=0`,
  restart-policy `no`, `AutoRemove=false`. Env non-rahasia cocok:
  `PAYLIST_RUN_GENERATION=8248`, `PAYLIST_RUN_LABEL=watchdog`,
  `PAYLIST_JOB_NAME=paylist-job-8248-6950f7`; cmd supervisor
  `--label=watchdog -- mikrotik_watchdog.php`.
- Tanpa writer/survivor: tidak ada job container hidup, lock
  singlewriter bebas, tidak ada proses host yang merujuk job itu,
  `docker top` menolak (container tidak berjalan), tidak ada
  container lain yang merujuk ID target di
  NetworkMode/VolumesFrom.
- Tanpa volume yang dibutuhkan: mount hanya dua bind —
  `/var/lock/paylist-job-acks/gen-8248` → `/run/paylist-job`
  (direktori ack sumber sudah tidak ada di host) dan html staging
  bersama `/usr/local/app/app-warganet-staging/html` →
  `/var/www/html`. Tidak ada named volume, `VolumesFrom=null`.
- Fence absen host+container sebelum hapus: berkas fence host
  tidak ada, `paylist_fence.php status` → `FENCE-ABSENT` rc 0,
  wrapper `paylist-staging-fence.sh status` → `FENCE-ABSENT
  host` + `FENCE-ABSENT` rc 0. Clear isolasi+rekonsiliasi yang
  membersihkan fence container sisa job ini sudah terbukti di
  audit62 (14:43:36 WIB, `FENCE-CLEARED mode=isolasi+rekonsiliasi
  scan lengkap, tidak ada writer/survivor`); hari ini tidak ada
  clear baru yang diperlukan dan tidak ada yang dijalankan.
- Bukti teredaksi dilestarikan sebelum hapus (di host `/root/`
  dan salinan lokal `audit63-work/`): inspect teredaksi
  `a63-target-inspect.redacted.json` sha256 `1bad104f…`
  (nilai env distrip, NetworkSettings dibuang), log teredaksi
  `a63-target.log.redacted` sha256 `1596ed5a…` (9 baris).
  Isi log: watchdog gagal koneksi DB (`Connection refused` di
  `db_config.php`, host/user/db diredaksi) → child exit 255,
  supervisor mencatat `verified_quiescence=1` dan
  `ACK label=watchdog generation=8248 exit=255
  verified_quiescence=1`. Jadi job itu terbukti quiescent dan
  ter-ack; yang tertinggal hanya container exited-nya dan
  (sampai clear audit62) fence container-nya.

## 2) Penghapusan (16:00:08 WIB)

Cron staging ditahan selama hapus+rerun dengan intent deploy
yang disegarkan berkala — mekanisme yang sama dengan `run-wg.sh`
audit62, agar job cron bersamaan tidak mengotori fence; intent
run lain tidak ada saat mulai. Verifikasi 14 cek target
(id/nama/exited/exit255/pid0/generation/nama-env/label/restart/
autoremove/mount-bind/tanpa-volume/volumesfrom/cmd) semua OK
tepat sebelum hapus, lalu:

`docker rm e75a044fae7261f1f98b00ba4a816125cab7545a8f8aa50b00d68901bdf0c1f9`
→ rc 0. Tanpa `-f`, tanpa `-v`, tanpa prune.

Sesudah hapus: `docker inspect` ID itu rc 1 (absen),
`docker ps -a --filter name=paylist-job-` kosong, fence host
absen, fence container `FENCE-ABSENT` rc 0, container utama
tetap `running` dengan ID yang sama
(`6321a27d…`, restart 0), smoke root 302, notify GET 405.

## 3) Rerun terarah containment — provenance eksplisit

**Yang dijalankan ulang hari ini hanya suite containment**
(`drive-a44.sh`, 16:00:10–16:01:43 WIB), tak berubah: diambil
dari arsip suite audit62 `regresi-a62.tgz` sha256 `9e02d4f8…`
(cocok manifest audit62), `drive-a44.sh` sha256 `038995f4…`
cocok manifest, stub dan env `A44_*` persis bagian containment
`run-wg.sh` audit62. Assertion tidak diubah.

**Hasil rerun terarah: 44 PASS / 0 FAIL**, rc 0, termasuk
assertion yang kemarin gagal — `tidak ada sisa job container`
kini PASS — dan `fence akhir absen` PASS. Log penuh
`audit63-work/a63-containment.log` sha256 `9f38d0bf…`
(dihitung ulang lokal: 44 baris `^PASS`, 0 `^FAIL`). Baris
`STUB-IDENTITAS-GAGAL` di log adalah perilaku stub-only yang
diharapkan: env WA tidak diteruskan ke job, WA fail-closed
requeue, tanpa kirim ke listener tak terbukti.

**Agregat 639/0 adalah gabungan provenance campuran, bukan
suite penuh segar hari ini:**

| Bagian | Hasil | Provenance |
|---|---|---|
| d20 | 179/0 | suite penuh audit62 run 2, tidak diulang hari ini |
| cross | 97/0 | idem |
| x4c | 132/0 | idem |
| mt | 82/0 | idem |
| manual-a41 | 62/0 | idem |
| manual-a42 | 43/0 | idem |
| containment | **44/0** | **rerun terarah audit63 hari ini** (audit62 run 2: 43/1) |
| **Total** | **639/0** | 595 (run 2) + 44 (rerun terarah) |

Kegagalan lama dilestarikan apa adanya dan tidak ditimpa angka
ini: run 1 audit62 FAIL lingkungan (fence container kotor sisa
job 8248, setiap flush `FENCE-REFUSED rc=126`; d20 179/0, cross
87/17, x4c 122/17, mt 44/61, manual-a41 61/1, manual-a42 43/0,
containment 13/31) dan run 2 audit62 **638/1** sesudah clear.
deV2 **503/0** audit62 tidak diulang dan tidak diklaim segar.

Agregat sah pada kandidat yang sama: hash kandidat warganet
awal dan akhir rerun identik satu sama lain dan sama dengan
freeze audit62 — match `cc9a85d3…`, apply `ecd31564…`, notify
`5fa5302d…`, rematch `875d85fb…`, effect_outbox `28b3b36f…`.
State awal=akhir rerun (probe sha256 `486f389d…` keduanya):
log 918/919/920 `logged`, `amount=NULL`, `applied_at=NULL`,
hash agregat `c4134a04…` sama dengan audit62; klaim nonfixture
[45, crc sama]; effect_outbox 0, alert_outbox 38, prov 0,
alert_enabled 0 (D35). Smoke akhir root 302, notify GET 405.
Verifikasi akhir 16:02:39 WIB: fence host+container absen
(wrapper status rc 0), `ps -a` job kosong, intent bersih,
container utama running ID sama.

## 4) Gap wrapper host-absent/container-active — pemulihan aman

Temuan operasional audit62 tetap berdiri dan **tidak** ditutup
diam-diam, fence tidak dinonaktifkan, dan tidak dilebarkan
menjadi refactor infrastruktur di pekerjaan ini. Mekanismenya
terbaca di wrapper host (`paylist-staging-fence.sh` sha256
`65329185…`): pada jalur fence host absen, wrapper hanya memanggil
clear-verify container dengan `--confirm-quiescent` tanpa
`--isolation-verified`/`--expect-generation`/
`--expect-container-id`/rekonsiliasi, sehingga fence container
yang masih aktif ditolak dan tidak ada jalur wrapper untuk
membersihkannya.

Pemulihan aman yang terbukti (audit62 14:43 WIB) dan menjadi
prosedur operator sampai wrapper diperbaiki atas keputusan
tersendiri:

1. Tahan writer baru (intent deploy / quiesce cron), buktikan
   tidak ada job container hidup dan lock singlewriter bebas.
2. Rekonsiliasi efek tak pasti: antrean effect/alert, log
   918/919/920, dan pastikan tidak ada efek uang/WA/email/router
   yang belum terekonsiliasi dari generation fence tersebut.
3. Clear langsung di container utama dengan identitas persis:
   `php paylist_fence.php clear-verify --confirm-quiescent
   --isolation-verified --expect-generation=<gen>
   --expect-container-id=<ID container utama persis>
   --reconcile-uncertain-effects="<catatan rekonsiliasi>"`.
4. Verifikasi `FENCE-ABSENT` host+container (status container
   dan wrapper) sebelum writer berikutnya diizinkan; container
   job exited yang tertinggal hanya dihapus atas izin per item
   sesudah bukti inspect/log/exit teredaksi dilestarikan —
   persis yang dilakukan pekerjaan ini.

**Kambuh di run final: tidak.** Rerun containment hari ini
bersih 44/0, semua job suite dibersihkan mekanismenya sendiri,
fence akhir absen, tidak ada sisa container. Dampak rilis bila
kambuh, dinilai langsung: fail-closed — writer/flush ditolak
126, tidak ada mutasi finansial liar, tetapi auto-settle/flush
tertahan sampai operator menjalankan pemulihan di atas, jadi
dampaknya ketersediaan dan beban operator (sejalan SLA
pelepasan manual containment B), bukan integritas uang. Itu
alasan gap ini layak diperbaiki di wrapper pada pekerjaan
tersendiri, bukan alasan menonaktifkan fence.

## NOT RUN / residual

Suite penuh warganet tidak diulang hari ini (provenance §3);
deV2 tidak diulang. Purge-orphan tidak dijalankan. D17 NOT RUN
dan kaki APK B4 di luar cakupan pekerja ini. Artefak lokal:
`audit63-work/` (skrip, output run sha256 `c091490c…`, log
containment, bukti target teredaksi, state awal/akhir) — lokal,
tidak diterbitkan.
