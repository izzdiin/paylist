# Audit50 — Egress deV2: identitas terpin sebelum admisi, lifecycle lock bersama, deny independen, marker terikat ID (staging saja)

**Tanggal:** 13 Des 2026 ±21:27–21:38 WIB; sim negatif live
21:39–21:41 WIB (59 PASS / 2 FAIL, lihat §4). **Temuan:** P1 egress
re-audit ChatGPT PR #8 `7673656985` (Audit49, PARTIAL/RELEASE
HOLD): admisi audit49 mengecek IP aktual hanya sesudah
start/unpause dengan sumber firewall tetap; pause gagal/lock
timeout rekonsiliasi tidak membuktikan containment; lock
admisi/rekonsiliasi terpisah; marker tidak terikat ID.
**Lingkup:** STAGING saja — deV2 (stbjkt, :4600, 172.20.0.4).
Tanpa produksi, Tripay produksi, tokenwa, merge, pilot,
capture, replay, dan kirim WA/email/router live. Sink sintetis
saja. **Daemon Docker TIDAK di-restart** (keputusan owner
PENDING, host bersama produksi) — restart nyata **NOT RUN**.
Status keseluruhan tetap **PARTIAL / RELEASE HOLD**; berkas
ini bukan GO. Tanpa posting GitHub/publish (koordinator).

Source/log mentah di `audit50-work/egress/` dan
`audit50-work/logs/` (log run gagal dipertahankan:
`unit-a50-run1.log`, `sim-a50-run1.log`).

## Ringkasan hasil

| Item | Hasil |
|---|---|
| Unit stub admisi/rekonsiliasi/verify/hook (kontrol negatif lengkap) | **41 PASS / 0 FAIL** run2 (run1 31/10: bug fixture db + sanitasi marker `k=v`, diperbaiki, log dipertahankan) |
| Install staging + pin identitas + verify/reconcile/admission + unit systemd | **PASS** (`egress-install-run1.log`), smoke root **302**, notify tanpa secret **401**, state identik awal–akhir |
| Sim negatif live di host (deny live, lock timeout live, admisi konkuren, pause manual live, marker asing, pin dirusak lalu dipulihkan, pengganti stopped IP salah/network tak dikenal/IPv6 tidak pernah di-start, admisi men-start asli lagi) | **59 PASS / 2 FAIL** run1 (`sim-a50-run1.log`, 21:39–21:41 WIB). Kedua FAIL hanya cek string alasan pin-current: pengganti `created` ditolak lebih dulu dengan alasan `endpoint-network-id-menyimpang` (NetworkID endpoint kosong sebelum start), bukan `ip-terkonfigurasi-menyimpang`/`ipv6…` yang diharapkan sim — penolakan pin-current + admisi dan tidak-pernah-di-start-nya sendiri PASS, alasan spesifik IP/IPv6 live **tidak terbukti** (unit stub membuktikannya). Smoke akhir root **302**, notify tanpa secret **401**, state identik, generasi fence 3872 tidak berubah |
| Pause gagal live | **NOT RUN** — tidak bisa diinduksi aman di host bersama; unit stub membuktikan pause gagal → deny independen tanpa apply/unpause |
| Restart daemon Docker nyata | **NOT RUN** — otorisasi owner terpisah, host bersama produksi |
| Log 918/919/920 `logged`, klaim/antrean utuh | **PASS** awal–akhir install: `logged` 3/3 `applied_at` NULL, hash `c4134a04…`, spent 73, effect 0, alert 42 pending 0, prov 0 |
| Fence paylist | Kotor pra-ada sejak 20:50 (alert generasi 3872, job exited) **tidak dibersihkan**; generasi tidak berubah selama install |

## 1) Yang diubah (terpasang di stbjkt)

Pustaka bersama baru `dev2-egress-common.sh` di-source admisi,
rekonsiliasi, verify, dan hook:

1. **Validasi identitas terkonfigurasi SEBELUM admisi.**
   Nama di-resolve sekali ke ID container immutable 64-hex yang
   wajib cocok pin persisten
   `/var/lib/dev2-egress/pinned-identity` (direktori 700,
   berkas 600; container + network + sink + db + image).
   Tepat satu network `html_default` ber-ID pin (bridge, scope
   local, IPv6 mati, subnet 172.20.0.0/16 gateway 172.20.0.1
   persis), IP terkonfigurasi `IPAMConfig` persis
   (deV2 172.20.0.4, sink 172.20.0.250; db-iso tanpa IPAM
   statis sehingga runtime 172.20.0.5 + ID terpin yang
   menggerbangi sebelum deV2 diterima), IPv6
   terkonfigurasi/runtime/network apa pun ditolak,
   DNS/extra_hosts 15 sink/sysctl `disable_ipv6=1`/restart
   policy/port/MAC/alias persis. Semua operasi
   start/unpause/pause/exec memakai ID itu; ID dicek ulang
   sebelum start/unpause dan sesudah verifikasi — penggantian
   container/network di tengah admisi ditolak. Penggantian sah
   hanya lewat `dev2-staging-admission.sh --pin-current`
   eksplisit operator saat deV2 berhenti/pause, sesudah
   validasi konfigurasi persis + aturan firewall persis;
   pin-current tidak men-start apa pun dan menolak saat deV2
   jalan tidak ter-pause.
2. **Lifecycle lock bersama** admisi+rekonsiliasi
   (`/var/lock/dev2-egress-lifecycle.lock`; admisi tunggu 90
   dtk, rekonsiliasi 45 dtk). Verify mengambil shared lock
   yang sama kecuali dipanggil pemegang lock. Admisi konkuren
   terserialisasi dan idempoten (start tepat sekali pada unit
   stub).
3. **Deny independen terbukti.** Mode baru firewall
   `deny|check-deny|clear-deny|deny-present`: rantai khusus
   `DEV2-EGRESS-DENY` (LOG+REJECT, transaksi atomik) dengan
   lompatan `-s <ip>/32` posisi 1 FORWARD/DOCKER-USER/INPUT.
   Pause gagal, lock timeout, dan identitas salah saat jalan
   memasang deny untuk IP aktual + 172.20.0.4 lalu
   membuktikannya dengan `check-deny` per IP; apply tidak
   dijalankan sesudah pause gagal (apply bisa menghapus deny)
   dan firewall apply/prearm sendiri menolak selama deny
   aktif — hanya clear-deny eksplisit admisi/rekonsiliasi saat
   container contained sesudah identitas terpin valid yang
   membukanya. IP deny dibatasi rentang docker privat;
   loopback/LAN host/publik ditolak supaya deny tidak bisa
   memutus host sendiri. Check normal gagal selama deny aktif
   (containment bukan keadaan terverifikasi).
4. **Pause manual/tak terkait tidak di-unpause.** Marker
   pause terikat `container_id`+`network_id`; marker ID lain
   tidak memberi hak unpause di admisi maupun rekonsiliasi.
   Pemulihan pause manual hanya unpause manual operator lalu
   admisi, atau `dev2-staging-admission.sh --resume-manual`
   eksplisit sesudah validasi penuh. Marker verified,
   admission-failed, reconcile-failed, prearm-failed, dan
   hook-failed juga terikat ID (unknown hanya bila dockerd
   belum bisa ditanya pada hook prearm, dicatat jujur; admisi
   tetap memvalidasi ID terpin sebelum start).
5. Dependensi sink/db: identitas terkonfigurasi terpin
   divalidasi sebelum start dependensi, runtime persis
   sebelum deV2 di-start/di-unpause; sink/db pause manual
   tidak di-unpause. Restart policy menyimpang ditolak,
   tidak lagi diperbaiki diam-diam saat jalan.
6. Tag aturan normal tetap `dev2-egress-a49` (tanpa churn
   aturan audit49; rules hash tetap `3b6777a5…`). Unit
   systemd: deskripsi Audit50, `TimeoutStartSec=120`
   rekonsiliasi. Override path/binary untuk uji stub hanya
   bila `DEV2_EGRESS_ALLOW_TEST_OVERRIDES=1` (unit/cron
   produksi tidak pernah menyetelnya) dan tercatat di stderr.

Backup sebelum ubah: `/usr/local/app/deV2/backup-audit50-20261213/`
(mode 700, luar webroot; skrip/unit/drop-in/compose audit49
sebagai `.bak`, iptables + inspect sebelum; common + pin baru
audit50 rollback-nya dihapus). Intent + singlewriter lock
menahan cron selama install; timer rekonsiliasi dihentikan
lalu dijalankan lagi.

SHA sebelum (audit49): firewall `dcb73137…`, verify
`f3cae0ae…`, reconcile `d954075e…`, hook `5c09cf9a…`,
admission `85b30700…`, unit firewall `e41f1a70…`, unit
reconcile `c4a31fb0…`, timer `45949c11…`, unit prearm
`efae0342…`, unit admission `88c0767c…`, drop-in
`54ccf849…`, compose `76dbba1e…` (tidak diubah).
SHA sesudah (audit50): common `2c8e061c…`, firewall
`49f7989f…`, verify `9e224d11…`, reconcile `98b1e790…`,
hook `36b0b934…`, admission `562e96d6…`, unit firewall
`8ee3947e…`, unit reconcile `32a71e40…`, timer `3eff4ded…`,
unit prearm `285ae422…`, unit admission `7bebfcf3…`,
drop-in `916a19a0…` (mode 750 skrip/common, 644
unit/drop-in, pin 600). Pin: container
`927b24aa…`, network `bc57e8bf…`, sink `88853372…`, db
`0d16dfd8…`.

## 2) Bukti unit stub (kontrol negatif)

`unit-a50.py` dengan docker/firewall stub, tanpa jaringan:
run2 **41 PASS / 0 FAIL** (run1 31 PASS / 10 FAIL dipertahankan;
semua FAIL run1 dari bug fixture db di harness + sanitasi
marker `k=v` di common, keduanya diperbaiki lalu rerun
bersih). Cakupan: IP terkonfigurasi salah, network tak dikenal,
IPv6 terkonfigurasi/runtime-sysctl/network, penggantian
container sebelum dan di tengah admisi, penggantian network,
restart=always, sink IP salah/pause manual, pause manual,
`--resume-manual`, marker ID cocok/asing, pause gagal admisi
dan rekonsiliasi (deny independen, tanpa apply/unpause),
verify gagal + pause gagal, admisi konkuren (start tepat
sekali), admisi+rekonsiliasi konkuren, lock timeout admisi dan
rekonsiliasi (deny + marker ID-bound, tanpa start), pin-current
sah saat berhenti dan ditolak saat jalan, verify nyata
(marker ID-bound, penggantian, deny aktif, shared lock sibuk),
hook prearm gagal (deny + marker) dan post gagal, serta
`valid_deny_ip` (docker privat OK; LAN host/loopback/publik
ditolak).

## 3) Install live staging

Install 21:37–21:38 WIB PASS: backup `.bak` luar webroot,
`bash -n` bersih, pin identitas aktual sesudah validasi
konfigurasi persis, firewall check prefix kontigu persis,
deny tidak aktif, verify/reconcile/admission OK dengan ID
terpin, unit prearm/firewall/admission/timer enabled+active,
`systemd-analyze verify` exit 0 (peringatan plymouth host
tidak terkait), marker verified terikat ID mode 600, smoke
root 302 + notify tanpa secret 401, state pembayaran/antrean/
log918 identik awal–akhir, generasi fence 3872 tidak berubah,
container produksi tidak di-restart. deV2 tetap jalan
`restart=no` sesudah install.

## 4) Sim negatif live staging (21:39–21:41 WIB, run1 59 PASS / 2 FAIL)

Dijalankan atas persetujuan eksplisit melanjutkan, staging
deV2 saja, tanpa restart daemon Docker, tanpa produksi/kirim
live, fence paylist kotor generasi 3872 tidak disentuh
(generasi tidak berubah awal–akhir). Skrip
`audit50-work/egress/sim-a50.sh` SHA256 `48b16535…` sama
lokal dan di host; log mentah `audit50-work/logs/sim-a50-run1.log`
dipertahankan apa adanya, termasuk 2 FAIL di bawah.
Intent + singlewriter lock menahan cron selama sim; timer
rekonsiliasi dihentikan lalu dijalankan lagi (akhir: active).

PASS terbukti live: verify/reconcile/admisi dasar identitas
terpin + marker verified terikat ID; probe negatif
(1.1.1.1:443, 192.168.11.1:7128, 192.168.11.5:4660,
172.20.0.2:80, 172.20.0.1:3400, IPv6 literal) semua ditolak
dan sink sintetis 172.20.0.250:443 terhubung, awal dan akhir;
deny independen live (pause manual → deny 172.20.0.4 terbukti
check-deny, check normal menolak selama deny, deny IP LAN
host 192.168.11.5 ditolak firewall, sink tertutup saat deV2
jalan ber-deny, reconcile pulih pause-ours→clear→apply→
unpause→verify, StartedAt tidak berubah); lock timeout live
(reconcile exit nonzero, containment check-deny terbukti,
marker `reason=lock-timeout` terikat ID, sink tertutup,
reconcile pulih sesudah lock lepas); 3 admisi konkuren
terserialisasi exit 0, StartedAt tidak berubah; pause manual
tidak di-unpause reconcile maupun admisi, pulih hanya
`--resume-manual` eksplisit; marker pause ID asing tidak
memberi hak unpause; pin dirusak (container_id diganti
9999…) → admisi menolak, deV2 ter-pause fail-closed, deny
independen aktif, marker admission-failed ID aktual, pin
dipulihkan persis SHA lalu reconcile pulih; stop/rename deV2
asli dan pengganti stopped IP salah .9 / network `bridge` /
IPv6 `fd00::4`: pin-current dan admisi menolak ketiganya,
pengganti tidak pernah di-start (status `created`), deny IP
aktual .9 terbukti pada kasus IP salah dan IPv6, reconcile
stopped asli pulih tiap kali, ID asli `927b24aa…` utuh, lalu
admisi men-start deV2 asli lagi (StartedAt baru
2026-12-13T14:41:34Z, restart=no).

**2 FAIL jujur (run1, tidak ditutupi rerun):** cek
`alasan IP terkonfigurasi tercatat` dan `alasan IPv6
tercatat`. Pin-current atas pengganti `created` berhenti di
cek `endpoint-network-id-menyimpang` di
`dev2-egress-common.sh` (NetworkID endpoint kosong pada
container yang belum pernah start) sebelum mencapai cek IP
terkonfigurasi/IPv6, sehingga alasan spesifiknya tidak
tercatat live. Ini fail-closed (lebih ketat, bukan lubang),
tetapi bukti live alasan IP/IPv6 spesifik **belum ada**;
unit stub membuktikan kedua penolakan spesifik itu.
Perbaikan urutan cek validator atau ekspektasi sim adalah
keputusan terpisah, belum dikerjakan di run ini.

Verifikasi akhir sim + cek independen sesudahnya (21:42 WIB):
smoke root **302**, notify tanpa secret **401**, log
918/919/920 `logged` 3/3 `applied_at` NULL, hash
`c4134a04…`, spent 73, effect 0, alert 42 pending 0, prov 0 —
state identik awal–akhir sim; container deV2 asli jalan
`running` tidak ter-pause dengan ID terpin `927b24aa…` cocok
pin; produksi v2New StartedAt tidak berubah; intent sim
bersih; timer rekonsiliasi + docker active.

## NOT RUN / residual jujur

- **Alasan spesifik IP terkonfigurasi/IPv6 pada pin-current
  live: TIDAK TERBUKTI** (2 FAIL §4, tertutup alasan endpoint
  lebih dulu pada container `created`). Penolakannya sendiri
  terbukti live; alasan spesifik terbukti di unit stub.
- **Restart daemon Docker nyata: NOT RUN.** Host bersama
  produksi, keputusan owner PENDING. Urutan unit terhadap
  start dockerd dan perilaku dockerd atas rantai khusus/deny
  saat recreate belum terbukti dari restart nyata; deV2
  `restart=no` + deny persisten prearm + validasi ID terpin
  sebelum admisi adalah penahannya.
- **Pause gagal live: NOT RUN** (tidak bisa diinduksi aman di
  host bersama; unit stub membuktikan pause gagal → deny
  independen tanpa apply/unpause, dan deny independennya
  sendiri terbukti live di sim §4).
- db-iso tidak punya IP terkonfigurasi statis (IPAMConfig
  kosong sejak sebelum audit50): digerbangi ID/image/network
  terpin + runtime 172.20.0.5 persis sebelum deV2 diterima,
  bukan IP terkonfigurasi. Membuatnya statis butuh recreate
  container DB staging, di luar lingkup ini.
- Jaringan staging terpisah dari `html_default` tetap belum;
  root host yang `docker start`/mengubah firewall/pin manual
  tetap di luar model ancaman. IPv6 host tanpa ip6tables
  berkunci sumber; penutupnya validasi IPv6
  terkonfigurasi/runtime/network ditolak + sysctl container +
  probe IPv6 literal (verify).
- Produksi/merge/pilot/capture/replay/kirim live/D17:
  **NOT RUN**, tidak diotorisasi. D19 owner-handled,
  B14/CAPTURE HOLD.

## Rollback perubahan audit50

Stop timer rekonsiliasi, pulihkan skrip/unit/drop-in dari
`backup-audit50-20261213/host/*.bak` ke lokasi asal (mode
750/644), hapus `dev2-egress-common.sh` dan
`/var/lib/dev2-egress/pinned-identity` (baru audit50),
daemon-reload, jalankan rekonsiliasi audit49 + verifikasi +
smoke 302/401, start timer. Rantai deny
`DEV2-EGRESS-DENY` + lompatannya dibersihkan mode
`clear-deny` audit50 sebelum rollback bila aktif. Rollback
mengembalikan kelemahan audit49 yang ditutup di sini; hanya
keputusan owner.

Mohon **re-audit independen terarah** atas perbaikan P1 egress
ini, termasuk hasil sim live 59 PASS / 2 FAIL di §4 (2 FAIL
alasan spesifik IP/IPv6 pin-current tertutup cek endpoint).
Tanpa
GO/merge/produksi/pilot/capture sampai owner memutuskan,
termasuk otorisasi terpisah restart daemon Docker nyata.
Status **PARTIAL / RELEASE HOLD**.
