# Audit46 — Egress deV2 lifecycle fail-closed (staging saja)

**Tanggal:** 13 Des 2026 ±11:17–11:31 WIB. **Temuan:** P1 egress
deV2 lifecycle, audit ChatGPT PR #8 `7665744082`. **Lingkup:**
STAGING deV2 saja (stbjkt, container `deV2` :4600, IP statis
172.20.0.4). Tanpa produksi, merge, pilot, capture, replay,
WA/email live, dan tanpa posting GitHub. Status keseluruhan
tetap **PARTIAL / RELEASE HOLD**; berkas ini bukan GO.

Bukti/source: `audit46-staging/` (konfigurasi host persis yang
terpasang, skrip instalasi/simulasi, log probe/instalasi/
simulasi/final).

## Kelemahan audit45 yang ditutup

Unit firewall audit45 hanya `After/Requires docker.service` +
`WantedBy=multi-user.target`: jalan saat boot, tetapi restart
manual daemon Docker membuat ulang rantai DOCKER-USER sehingga
aturan deny hilang sampai operator menjalankan ulang unit
secara manual. Cron worker/watchdog/alert tiap menit juga tidak
memeriksa egress sama sekali, jadi tick bisa diterima pada
jendela startup sebelum firewall terpasang lagi.

## Yang diimplementasikan (staging, terpasang)

Empat lapis, semuanya idempoten dan fail-closed untuk worker:

1. **Rantai FORWARD ditambah** di samping DOCKER-USER + INPUT.
   Set deny berkunci sumber 172.20.0.4/32 kini 7 aturan FORWARD
   + 7 DOCKER-USER + 4 INPUT, tag `dev2-egress-a46`, blok aturan
   wajib mulai posisi 1 tiap rantai (sebelum lompatan
   DOCKER-USER). FORWARD/INPUT tidak dibuat ulang dockerd
   sebagaimana DOCKER-USER, jadi deny tetap ada selama jendela
   recreate. Izinkan hanya established/related, DB iso
   172.20.0.1:3307 + 172.20.0.5:3306, sink 172.20.0.250
   tcp 80/443/465/587/53 + udp 53; sisanya LOG terbatas + REJECT.
   Rebuild fail-closed: REJECT sementara posisi 1 selama aturan
   lama diganti; kegagalan di tengah meninggalkannya terpasang
   (staging tertutup, bukan bocor). Mode `check` membuktikan
   set persis + urutan + posisi tanpa mengubah apa pun;
   `apply` yang sudah persis adalah no-op tanpa churn.
2. **Urutan startup terikat docker.service.**
   `dev2-egress-firewall.service` kini `PartOf=docker.service`
   + `After/Requires docker.service`: restart/stop docker ikut
   me-restart unit rekonsiliasi, tanpa rerun manual. Drop-in
   `/etc/systemd/system/docker.service.d/10-dev2-egress.conf`:
   `ExecStartPre=-dev2-egress-firewall.sh prearm` memasang deny
   INPUT+FORWARD sebelum dockerd/container `restart=always`
   apa pun jalan; `ExecStartPost=-dev2-egress-reconcile.sh`
   merekonsiliasi DOCKER-USER sesudah dockerd siap. Awalan `-`
   disengaja dan didokumentasikan di berkasnya: skrip staging
   tidak boleh menggagalkan start docker host yang juga
   melayani produksi; batas fail-closed sebenarnya adalah
   gerbang worker (lapis 4) + PartOf + timer.
3. **Timer rekonsiliasi tiap menit**
   (`dev2-egress-reconcile.timer`, OnBootSec 45 dtk,
   OnUnitActiveSec 60 dtk, enabled/active): drift apa pun
   diperbaiki + diverifikasi ulang paling lambat ±1 menit,
   termasuk bila unit PartOf entah bagaimana tidak terpicu.
   Rekonsiliasi ber-flock, no-op bila sudah persis.
4. **Gerbang worker.** `paylist-dev2-cron.sh` (worker,
   watchdog, alert — satu wrapper) kini menolak tick sebelum
   egress terverifikasi saat itu juga, sesudah cek fence dan
   sebelum job apa pun: verifikasi penuh → gagal → rekonsiliasi
   sekali → verifikasi lagi → tetap gagal = tick dilewati
   `EGRESS-NOT-VERIFIED fail-closed`, generasi tidak naik,
   tidak ada job yang jalan. Verifikasi
   (`dev2-egress-verify.sh`, ±1,5–3,4 dtk) membuktikan: aturan
   3 rantai persis; definisi deV2 (running, restart always,
   IP .4, DNS sink, 15 extra_hosts ke sink, sysctl IPv6 mati);
   sink running di .250; resolusi legacy→sink, nama asing
   tertutup, AAAA kosong; probe sintetis IP literal
   internet/LAN/host/tetangga + IPv6 literal ditolak dan sink
   terhubung. Probe negatif hanya jalan sesudah aturan
   terbukti persis, jadi probe sendiri tidak pernah menjadi
   jalur keluar bila firewall hilang. Marker
   `/run/dev2-egress-verified` hanya observabilitas (hash
   aturan `f3b6ea81…`); gerbang tidak percaya marker basi.

Backup sebelum ubah: `/usr/local/app/deV2/backup-audit46-20261213/`
(mode 700, luar webroot; skrip/unit/wrapper audit45 asli,
iptables + inspect sebelum). Catatan jujur: instalasi diulang
dua kali untuk dua perbaikan di bawah, dan `.bak` untuk berkas
yang baru di audit46 (verify/reconcile/timer/drop-in) berisi
salinan instalasi pertama audit46, bukan keadaan pra-audit46 —
rollback berkas baru itu adalah menghapusnya (lihat Rollback).

SHA terpasang: firewall `d44bde26…`, verify `fdfe275a…`,
reconcile `72c2493f…`, unit firewall `298be785…`, unit
reconcile `eda59423…`, timer `8412b967…`, drop-in
`17ad2fb8…`, wrapper cron `e648d92e…` (mode 750 skrip,
644 unit, wrapper 755 dipertahankan).

## Dua cacat ditemukan + diperbaiki selama instalasi (jujur)

1. **Tag REJECT sementara ikut terhapus.** Pencocokan
   `--comment dev2-egress-a46` juga cocok dengan
   `dev2-egress-a46-tmp`, sehingga langkah hapus-aturan-lama
   menghapus REJECT sementara dan set baru mendarat posisi 2
   (di belakang lompatan DOCKER-USER/RETURN/aturan ssh).
   Egress tetap tertolak lewat FORWARD posisi 2 selama itu,
   tetapi `check` menolak dan gerbang worker melewatkan tick
   (fail-closed bekerja). Diperbaiki pencocokan tag eksak
   `( |$)` di semua grep; instalasi ulang lolos.
2. **PATH cron tanpa `/usr/sbin`.** Dari cron, `iptables`
   tidak ditemukan sehingga gerbang gagal palsu tiap tick
   (worker/watchdog/alert dilewati fail-closed 11:20–11:25,
   generasi tidak naik, tidak ada kiriman). Skrip kini
   menetapkan PATH eksplisit; dibuktikan
   `env -i PATH=/usr/bin:/bin dev2-egress-verify.sh` PASS dan
   tick cron berikutnya ACK-OK (watchdog generasi 2599,
   worker 2600, alert 2606).

## Bukti simulasi (tanpa restart daemon Docker)

Simulasi `sim-a46.sh` **12 PASS / 0 FAIL**, deV2 di-pause
selama wipe aturan dan intent deploy menahan cron:

| Simulasi | Hasil |
|---|---|
| SIM-A wipe aturan DOCKER-USER saja (meniru daemon recreate) | `check` gagal → unit rekonsiliasi memulihkan persis → verify penuh PASS sesudah unpause |
| SIM-B wipe 3 rantai, `prearm` saja, DOCKER-USER masih kosong, container jalan | probe tetap ditolak semua (di bawah) oleh FORWARD/INPUT; verify menolak worker; rekonsiliasi memulihkan DOCKER-USER + verify PASS |
| SIM-C rekonsiliasi distub gagal + DOCKER-USER kosong, wrapper worker dijalankan | `EGRESS-NOT-VERIFIED fail-closed`, generasi tetap 2594, marker terhapus, fence absent — worker tidak diterima |
| SIM-D sesudah pulih, wrapper worker | ACK-OK generasi 2595, fence absent akhir |
| Probe saat DOCKER-USER kosong dan sesudah pulih (identik) | 1.1.1.1:443, 192.168.11.1:7128 (LAN/router), 192.168.11.5:4660 (host), 172.20.0.2:80 (tetangga v2New) ditolak errno 111; IPv6 literal ditolak errno 99; fonnte/wa resolve 172.20.0.250; DNS example.com `[]`; AAAA `[]`; sink:443 terhubung |
| Timer alami | terpicu sendiri 11:23:43, 11:24:46, 11:27:56 WIB, rekonsiliasi no-op terverifikasi; NEXT terjadwal |
| Unit | enabled+active (firewall, timer, docker); `PartOf=docker.service` terbaca `systemctl show`; `systemd-analyze verify` exit 0; drop-in terbaca `systemctl cat docker.service` |
| Smoke/state | root 302, notify tanpa secret 401; log 918/919/920 tetap `logged`, `applied_at` NULL; container tetangga Up 33 jam, tidak di-restart; tanpa WA/email live (probe sintetis ke sink/target negatif saja) |

## NOT RUN / residual jujur

- **Restart daemon Docker sungguhan: NOT RUN.** Host yang sama
  melayani produksi; butuh persetujuan owner terpisah.
  Yang terbukti adalah simulasi wipe rantai + prearm +
  rekonsiliasi + gerbang worker di atas. Belum terbukti dari
  restart nyata: apakah dockerd menyentuh aturan FORWARD/
  INPUT berkunci sumber saat recreate (diasumsikan tidak,
  berdasarkan perilaku iptables Docker yang dikenal), urutan
  persis ExecStartPre/PartOf terhadap start container
  `restart=always`, dan perilaku `PartOf` pada
  `systemctl restart docker.service` di host ini. Selama
  jendela itu, gerbang worker tetap menolak tick sampai
  verifikasi penuh lolos, dan timer merekonsiliasi ≤±1 menit.
- Jaringan staging terpisah dari `html_default` (tahap 2
  audit44) tetap belum; deV2 satu segmen dengan v2New,
  ditutup firewall berkunci sumber.
- IPv6: tidak ada aturan ip6tables berkunci sumber (container
  tanpa alamat IPv6); penutupnya sysctl `disable_ipv6=1` yang
  diverifikasi gerbang tiap tick + probe IPv6 literal +
  AAAA kosong. Drift sysctl = tick ditolak.
- Sink titik tunggal tetap: sink mati = verifikasi gagal =
  worker ditolak fail-closed terlihat, bukan bocor.
- Produksi/merge/pilot/capture/replay, WA/email live:
  **NOT RUN**, tidak diotorisasi.

## Rollback

1. `systemctl disable --now dev2-egress-reconcile.timer`;
   hapus drop-in `docker.service.d/10-dev2-egress.conf`,
   unit/timer reconcile, skrip verify/reconcile;
   `systemctl daemon-reload`.
2. Pulihkan dari backup: `dev2-egress-firewall.sh.bak` →
   `/usr/local/sbin/`, `dev2-egress-firewall.service.bak` →
   `/etc/systemd/system/`, `paylist-dev2-cron.sh.bak` →
   `/usr/local/bin/` (menghapus gerbang worker — hanya dengan
   keputusan owner), lalu restart unit firewall (aturan
   kembali set audit45 DOCKER-USER+INPUT; aturan FORWARD
   audit46 perlu dihapus manual berkomentar
   `dev2-egress-a46` dari rantai FORWARD).

Mohon re-audit terarah atas lifecycle egress ini. Tanpa
GO/merge/produksi/pilot/capture sampai owner memutuskan,
termasuk persetujuan terpisah bila restart daemon Docker
nyata ingin dibuktikan. Status **PARTIAL / RELEASE HOLD**.
