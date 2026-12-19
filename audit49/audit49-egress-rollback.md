# Audit49 — Egress deV2 fail-closed + rollback SIGKILL journal (staging saja)

**Tanggal:** 13 Des 2026 ±18:49–19:35 WIB. **Temuan:** P1 egress
prearm + P1 rollback SIGKILL, re-audit ChatGPT PR #8
`7668597945` atas audit46 (`audit46-egress.md`,
`audit46-rollback.md`). **Lingkup:** STAGING saja — deV2
(stbjkt, :4600, 172.20.0.4) untuk egress; alat deploy staging
kedua billing (deV2 + warganet staging laptopgrt2 :3110) untuk
rollback. Tanpa produksi, merge, pilot, capture, replay,
WA/email/router live, dan tanpa posting GitHub (koordinator).
**Daemon Docker stbjkt TIDAK di-restart** (host bersama
produksi; butuh otorisasi owner terpisah). Status keseluruhan
tetap **PARTIAL / RELEASE HOLD**; berkas ini bukan GO.

Source/log mentah di `audit49-work/egress/`,
`audit49-work/rollback/`, `audit49-work/logs/` (log run gagal
dipertahankan: `egress-sim-run1/2/3*.log`,
`local-kill-run1/2*.log`,
`rollback-drive-dev2-run1-statebasi.log`).

## Ringkasan hasil

| Item | Hasil |
|---|---|
| Egress prefix kontigu persis + ACCEPT terselip ditolak | **PASS** sim 44 PASS / 1 FAIL* |
| Established per destinasi, koneksi existing tak terotorisasi | **PASS** (HELLO1 sampai, HELLO2 tidak) |
| Update atomik terserialisasi + rekonsiliasi konkuren | **PASS** 4 reconcile + 3 apply/3 check konkuren |
| Prearm gagal = admisi staging ditolak, bukan diabaikan | **PASS** deV2 tetap `exited`, marker tercatat |
| Restart daemon Docker nyata | **NOT RUN** (otorisasi terpisah) |
| Rollback SIGKILL tiap tahap deV2 | **PASS 191 / FAIL 0** rerun bersih (run1 177/16 state basi, §3) |
| Rollback SIGKILL tiap tahap warganet staging | **PASS 193 / FAIL 0** |
| SIGKILL lokal alat deploy (termasuk torn journal) | **PASS 65 / FAIL 0** |
| Log 918/919/920 `logged`, klaim nonfixture utuh | **PASS** kedua billing |
| php -l www-data / bash -n, mode 644 fixture | **PASS** |

\* Satu FAIL sim egress adalah tick worker manual yang
dilewati karena lock/intent pekerjaan staging paralel saat
itu; tick yang sama PASS di run2 sim (generasi 3637→3638,
ACK-OK) dan cron alami berjalan sesudahnya. Bukan kegagalan
egress; dicatat jujur, tidak dihapus dari hitungan.

## 1) Egress: yang diubah (terpasang di stbjkt)

Kelemahan audit46 yang ditutup: drop-in docker mengabaikan
kegagalan prearm/reconcile (`ExecStartPre=-...`), gerbang
cron bukan batas jaringan untuk HTTP/proses lain, `check`
hanya subsequence bertanda + aturan pertama, established
tanpa batas destinasi, dan penghapusan posisional tanpa
serialisasi terbukti.

1. **Rantai khusus + prefix kontigu persis.**
   `dev2-egress-firewall.sh` kini memasang rantai khusus
   `DEV2-EGRESS-FWD` (FORWARD+DOCKER-USER) dan
   `DEV2-EGRESS-IN` (INPUT). Aturan pertama tiap rantai induk
   wajib lompatan `-s 172.20.0.4/32 -j DEV2-EGRESS-*` persis;
   isi rantai khusus wajib persis seluruhnya berurutan;
   aturan `-s 172.20.0.4` lain di tabel filter mana pun
   (termasuk ACCEPT tak bertanda sebelum/sesudah lompatan,
   di dalam rantai khusus, atau di rantai lain) membuat
   `check` gagal. Rantai khusus berakhir LOG+REJECT tanpa
   RETURN, jadi aturan sesudah lompatan tidak terjangkau
   untuk sumber ini. Aturan lama a45/a46 terhapus saat
   migrasi (sisa 0).
2. **Established per destinasi.** Tidak ada lagi
   `RELATED,ESTABLISHED` tanpa destinasi. ACCEPT hanya:
   DB iso 172.20.0.1:3307, 172.20.0.5:3306, sink
   172.20.0.250 tcp 80/443/465/587/53 + udp 53
   (NEW,RELATED,ESTABLISHED per destinasi), balasan web
   sport 80 ESTABLISHED ke 172.20.0.0/24 + 192.168.11.0/24
   (FORWARD) dan ke host 172.20.0.1 (INPUT). Koneksi
   existing ke destinasi lain jatuh ke REJECT.
3. **Update atomik terserialisasi.** Isi rantai khusus
   diganti satu transaksi `iptables-restore --noflush`
   (flush+isi satu COMMIT, diuji `--test` dulu), di bawah
   flock eksklusif berkas firewall (check = shared) +
   xtables lock `iptables -w 10`. Lompatan/aturan lama
   dihapus per spesifikasi eksak, bukan nomor posisi.
   Rekonsiliasi mem-pause deV2 dulu bila aturan menyimpang,
   baru apply, lalu unpause hanya sesudah check persis +
   verifikasi penuh; gagal di mana pun = tetap paused,
   marker verified terhapus.
4. **Admisi staging fail-closed, bukan hanya gerbang cron.**
   deV2 `restart=no` (container + `compose.egress.yml`
   durable): dockerd tidak pernah menerima container
   staging sendiri saat boot/restart daemon. Satu-satunya
   jalur admisi `dev2-staging-admission.sh` (unit
   `dev2-staging-admission.service`, `PartOf=docker.service`,
   `Requires=docker.service dev2-egress-prearm.service`):
   prearm deny persisten FORWARD+INPUT → sink/db-iso jalan
   di IP persis → apply+check penuh → restart policy
   dipastikan `no` → start deV2 → verifikasi penuh;
   gagal = tidak di-start atau di-pause + marker
   `/run/dev2-egress-admission-failed` + exit 1.
   Unit `dev2-egress-prearm.service` (`Before=docker.service`)
   memasang deny persisten sebelum dockerd. Drop-in docker
   tanpa awalan `-`: hook prearm/post mencatat kegagalan di
   journal + marker, menghapus marker verified, dan
   menahan admisi/pause staging; hook exit 0 sesudah
   pencatatan+penahanan itu supaya kegagalan staging tidak
   menggagalkan docker host bersama produksi — batas
   fail-closed-nya admisi/pause staging, bukan
   ketersediaan produksi. Timer rekonsiliasi tiap menit
   dan gerbang worker cron audit46 tetap ada; verifikasi
   kini juga mewajibkan restart policy `no` (recreate
   `restart=always` = verifikasi gagal = pause).

Backup sebelum ubah: `/usr/local/app/deV2/backup-audit49-20261213/`
(mode 700, luar webroot; skrip/unit/drop-in/compose audit46,
iptables + inspect sebelum; berkas baru audit49 rollback-nya
dihapus). Perbaikan selama sim (status docker `paused`,
ekstraksi spec, IP saat stopped, `iptables -C` mencetak
aturan) masing-masing dibackup `.bak-a49fix1/2` di direktori
yang sama sebelum ditimpa.

SHA terpasang akhir: firewall `dcb73137…`, verify
`f3cae0ae…`, reconcile `d954075e…`, hook `5c09cf9a…`,
admission `85b30700…`, unit firewall `e41f1a70…`, unit
reconcile `c4a31fb0…`, timer `45949c11…`, unit prearm
`efae0342…`, unit admission `88c0767c…`, drop-in
`54ccf849…`, compose `76dbba1e…` (mode 750 skrip, 644
unit/drop-in). Rules hash terverifikasi `3b6777a5…`.

## 2) Bukti simulasi egress (tanpa restart daemon)

Sim `sim-a49.sh` run final **44 PASS / 1 FAIL** (tick lock
paralel, lihat catatan ringkasan; run1 36/9 dan run2 44/1
dipertahankan — run1 menemukan 3 bug di atas, run2 tick
PASS tetapi koneksi existing belum terbangun karena izin
sementara hanya di rantai FWD padahal paket ke host lewat
INPUT). deV2 di-pause selama aturan sengaja dirusak dan
intent menahan cron:

| Simulasi | Hasil |
|---|---|
| Dasar | check+verify PASS; established tanpa destinasi = 0; probe 1.1.1.1:443, LAN/router, host:4660, tetangga v2New, wa-gateway, listener uji, IPv6 literal semua ditolak; sink:443 terhubung |
| ACCEPT terselip ×4 (sebelum lompatan FORWARD, di dalam rantai khusus, sesudah lompatan DOCKER-USER, sebelum lompatan INPUT) | `check` menolak keempatnya; reconcile pause→apply atomik→unpause→verify memulihkan persis |
| Stray ACCEPT di rantai DOCKER | reconcile menolak, deV2 ter-pause fail-closed, marker terhapus; sesudah stray dicabut reconcile unpause+verify PASS |
| Prearm saja, DOCKER-USER kosong | check-prearm persis, check penuh menolak, probe tetap ditolak FORWARD/INPUT, reconcile memulihkan |
| Konkuren | 4 reconcile bersamaan semua exit 0 terserialisasi; 3 apply + 3 check bersamaan semua exit 0 |
| Koneksi existing tak terotorisasi | listener host 172.20.0.1:4499 + izin sementara: HELLO1 sampai; reconcile mencabut izin (rantai atomik, pause/unpause); HELLO2 TIDAK sampai (listener timeout, klien resp=false); koneksi baru ke destinasi sama ditolak |
| Kegagalan prearm (stub exit 1, deV2 stopped) | hook mencatat marker prearm-failed; admisi menolak, deV2 tetap `exited` (HTTP/worker tidak jalan), marker admission-failed; sesudah script pulih admisi start+verify PASS, restart=no |
| Smoke/state | root 302, notify tanpa secret 401; log 918/919/920 `logged` hash `c4134a04…`, spent 73, effect 0, alert 42 pending 0, prov 0 identik awal–akhir sim; container produksi Up 41 jam tidak di-restart |

## 3) Rollback: journal durable + SIGKILL tiap tahap

Alat `paylist-staging-deploy.sh` audit46 `8960a6b9…` →
audit49 `12d5ea95…`, terpasang kedua host staging, `.bak`
alat lama di luar webroot (deV2
`/usr/local/app/deV2/backup-audit49-rollback-20261213/`,
warganet `/root/backup-audit49-rollback-20261213/`, mode
700), mode alat 755, `bash -n` bersih. Diff penuh:
`audit49-work/rollback/deploy-tool-a49.diff`.

- **Journal durable** JSONL per container di
  `/var/lib/paylist-staging-deploy/journal-<container>.jsonl`
  (mode 600, luar webroot): `BEGIN` (entries, expect/patch,
  already, live_before, generasi fence, container ID)
  sesudah Fase A, lalu `BACKUP_DONE/STAGED/PREFLIGHT_OK/
  PRE_RENAME/RENAMED/VERIFIED_FILE/SMOKE_OK/DEPLOY_OK` dan
  `ROLLBACK_BEGIN/ROLLBACK_FILE_DONE|FAIL/ROLLBACK_OK|
  ROLLBACK_INCOMPLETE`. Setiap baris append + fsync berkas
  + fsync direktori sebelum langkah berikutnya. Journal
  terminal diarsipkan (`*.archive-<ts>-<pid>`) pada deploy
  berikutnya; journal non-terminal/korup membuat deploy
  baru ditolak exit 7 `RECOVERY-REQUIRED`.
- **Recovery** `--recover-rollback`: intent+singlewriter
  lock, identitas journal wajib cocok container + generasi
  fence + container ID, fence absen/berbeda ditolak.
  Baris terakhir robek (torn write) dipotong sebelum append
  (bug ditemukan uji lokal: append sesudah baris robek
  membuat korup di tengah — diperbaiki + regression lokal).
  Rollback urutan terbalik dari journal: already-patched
  dibiarkan persis, install-new dihapus hanya bila isi =
  patch, aset `.bak` diverifikasi sha sebelum menimpa,
  hash+mode/owner 644 www-data diverifikasi per berkas,
  temp dibersihkan. `DEPLOY_OK` terminal diverifikasi
  patch tanpa rollback. **Fence tidak pernah dibersihkan
  recovery** — dipertahankan sampai clear-verify terpisah.
- **Injeksi crash** `--inject-kill-at tahap[:indeks]`
  SIGKILL diri (trap tidak jalan, fence+journal tertinggal
  persis crash nyata): phasea, begin, backup, stage,
  preflight, prerename, postrename, smoke, rollback-begin,
  rollback-file, deploy-ok.

Hasil drive fixture sintetis 6 berkas `a49rb/`
(f1–f4, config + sub/config same-basename):

| Drive | Hasil |
|---|---|
| Lokal VM (termasuk torn journal, recovery ulang idempoten) | **65 PASS / 0 FAIL** |
| Warganet staging (laptopgrt2) | **193 PASS / 0 FAIL** |
| deV2 run1 | 177 PASS / 16 FAIL — semua FAIL hanya `state identik` karena state awal tertangkap di tengah fixture regresi agen paralel (spent 74/effect 3/prov 1 → bersih 73/0/0, log918 hash sama); semua cek hash/fence/recovery PASS |
| deV2 rerun bersih | **191 PASS / 0 FAIL** (2 cek pasang-alat dilewati karena alat sudah terpasang run1) |

Tiap tahap SIGKILL membuktikan: rc 137, fence kotor
dipertahankan, deploy baru ditolak rc7 (kecuali phasea:
journal belum ada, recovery ditolak jujur, hash utuh;
deploy-ok: journal terminal, recovery memverifikasi patch),
recovery rc0, fence tetap kotor sesudah recovery, hash
keenam berkas persis pra-deploy (parsial already-patched:
f1 tetap v2), mode/owner 644 www-data, temp absen,
clear-verify baru membersihkan fence. Install-new
postrename:2 kembali absen semua. php -l www-data bersih,
run-lib/fence-php/db_config tidak berubah selama drive.

State: log 918/919/920 `logged` 3/3 `applied_at` NULL hash
`c4134a04…` kedua billing awal–akhir; warganet klaim
nonfixture `[61,"115932722886"]` utuh, effect 0, alert 36
(naik dari 34 oleh pekerjaan staging lain sebelum drive),
prov 0; deV2 spent 73, effect 0, alert 42 pending 0,
prov 0 (rerun bersih). Fixture dibersihkan, fence absen
akhir, smoke root 302 kedua billing. Aset `.bak` + arsip
journal dipertahankan (pembersihan butuh izin owner).

## NOT RUN / residual jujur

- **Restart daemon Docker nyata: NOT RUN.** Host bersama
  produksi, butuh otorisasi owner terpisah. Terbukti:
  prearm/admisi/pause/rekonsiliasi + simulasi wipe
  DOCKER-USER + kegagalan prearm. Belum terbukti dari
  restart nyata: urutan persis unit prearm/admission/
  PartOf terhadap start dockerd dan container produksi,
  dan apakah dockerd menyentuh rantai khusus/jump
  FORWARD/INPUT saat recreate (diasumsikan tidak).
  Selama jendela itu deV2 restart=no tidak diterima
  sebelum admisi memverifikasi, dan deny FORWARD/INPUT
  persisten terpasang prearm.
- Jaringan staging terpisah dari `html_default` tetap
  belum; deV2 satu segmen dengan v2New, ditutup rantai
  khusus berkunci sumber + admisi. Root host yang
  `docker start` manual / mengubah firewall tetap di luar
  model ancaman.
- IPv6: tanpa ip6tables berkunci sumber; penutup sysctl
  disable_ipv6 terverifikasi + probe IPv6 + AAAA kosong
  (seperti audit46).
- SIGKILL host/container di tengah rename kernel dan
  power-loss nyata: NOT RUN; yang terbukti SIGKILL proses
  alat di tiap tahap + torn journal. Journal fsync per
  tahap, tetapi durabilitas storage host tidak diuji.
- Regresi konsolidasi lama, produksi/merge/pilot/capture/
  replay, WA/email/router live, D17/response-loss:
  **NOT RUN** di bagian ini, tidak diotorisasi. D19
  owner-handled, B14/CAPTURE HOLD.

## Rollback perubahan audit49

1. Egress: stop timer, disable unit prearm/admission,
   hapus drop-in + unit/skrip baru, pulihkan skrip/unit/
   compose dari `backup-audit49-20261213/host/*.bak`,
   `docker update --restart=always deV2` (hanya keputusan
   owner — mengembalikan risiko audit46), daemon-reload,
   restart unit firewall audit46, hapus rantai khusus
   DEV2-EGRESS-* + lompatannya manual.
2. Alat deploy: pulihkan `.bak-20261213-audit49-orig`
   (sha `8960a6b9…`) di kedua host di bawah
   intent+flock+fence-absen; journal di
   `/var/lib/paylist-staging-deploy/` dibiarkan sebagai
   bukti (alat lama mengabaikannya).

Mohon re-audit terarah egress admisi/prefix/atomik +
rollback journal SIGKILL ini. Tanpa GO/merge/produksi/
pilot/capture sampai owner memutuskan, termasuk otorisasi
terpisah bila restart daemon Docker nyata ingin dibuktikan.
Status **PARTIAL / RELEASE HOLD**.
