# Audit52 — D29 runbook restart daemon Docker stbjkt (preflight read-only) + D32 kebijakan karantina recurring & KPI pilot

**Tanggal:** 14 Des 2026 ±06:09–06:13 WIB. **Referensi:** keputusan owner
D26–D33 (`a07-merge/review-7682265329.txt`, relay #7682265329) dan bukti
audit51 (`audit51.md`, `audit51-egress.md`).
**Status: PARTIAL / RELEASE HOLD** — bukan GO, bukan izin pilot, bukan
izin restart. D29 = runbook + preflight **read-only saja**; eksekusi
restart menunggu perintah owner terpisah. D32 = kebijakan + pengukuran;
**tidak ada pelepasan karantina global**, tidak ada data karantina yang
diubah. Tanpa merge, deployment produksi, capture, replay, kirim live.
D19 tetap owner-handled, alert nonaktif, B14/CAPTURE HOLD.

Semua pemeriksaan run ini read-only: `docker ps/inspect/info`,
`iptables -S`, `systemctl list-*`, `curl` smoke lokal, dan query
`SELECT`/`information_schema` di kedua staging. Skrip query sementara
di `/root/a52-q*.sh` kedua host sudah dihapus sesudah run.

---

## D29 — Runbook restart daemon Docker stbjkt

### 1) Preflight read-only (14 Des 2026 06:09 WIB, host `warganet`)

Daemon: Docker **20.10.5+dfsg1**, driver overlay2, **`live-restore=false`**
(tidak ada di `/etc/docker/daemon.json`; isi hanya `data-root` +
log-opts json-file 10m×3). Artinya restart daemon **menghentikan semua
container** selama daemon mati — ini downtime produksi nyata, bukan
restart tanpa putus. `docker.service` + `containerd` enabled+active.
Disk root 78%, sisa **3,3 GB** (SD 15 GB) — cukup untuk restart, tapi
jangan gabung restart dengan pull/build image. Host up 2 hari 4 jam,
load ±1,2–1,6.

| Container | Image | Restart policy | Port host | Catatan |
|---|---|---|---|---|
| **v2New** (produksi billing) | `html-iqra:latest` (`5670c236…`) | **always** | 4660 | bind `v2New/html` rw, `.env` ro; smoke lokal **302** |
| wa-netter (gateway WA) | `go-whatsapp-web-multidevice@sha256:6a213a34…` | **always** | 3400 | volume `wa-netter_whatsapp` |
| iqra | `html-iqra` (image sama `5670c236…`) | always | 4700 | bind `iqra/html`, `config.php` |
| rt12 | `html-iqra:latest` | always | 4900 | bind html + ktp-photos |
| shnetNew | `html-iqra:latest` | always | 4110 | staging DB produksi — ikut mati/nyala |
| deV2-db-iso | `mariadb:11.4` (`8ed1c0b6…`) | unless-stopped | 172.20.0.1:3307 | bind `deV2-db-iso/data` |
| staging-sink | `python:3-alpine` | unless-stopped | — | bind `/root/staging-sink` |
| ariang | `hurlenko/aria2-ariang:latest` | unless-stopped | 6880/6888 | bind `/opt/aria2/config`, `/mnt/usb/aria` |
| portainer (swarm service 1/1) | `portainer-ce:latest@sha256:224a378f…` | (swarm) | 9000 | volume `portainer_data`; task lama Exited(255) 2 hari lalu — **image `<none>` 262 MB adalah image Portainer live, jangan dihapus** |
| **deV2** (staging) | `sha256:5670c236…` (tanpa tag) | **no** | 4600 | **tidak** auto-start sesudah daemon restart — by design, wajib lewat admisi staging; smoke lokal **302** |

Volume bernama: `portainer_data`, `wa-netter_whatsapp` (keduanya local).
Network: `html_default` (bridge, ID `bc57e8bf…`), `wa-netter_default`,
`bridge`, `docker_gwbridge`, `ingress` (overlay swarm), `host`, `none`.

**Firewall egress deV2 (state saat preflight):** 17 aturan ber-komentar
`dev2-egress-a49` terpasang persis: jump INPUT/FORWARD/DOCKER-USER dari
`172.20.0.4/32` ke rantai `DEV2-EGRESS-IN`/`DEV2-EGRESS-FWD`; allow hanya
ke 172.20.0.1:3307 (host DB), 172.20.0.5:3306 (db-iso), sink
172.20.0.250 (80/443/465/587/53), balasan ESTABLISHED sport 80; sisanya
LOG (limit 5/menit) + REJECT icmp-port-unreachable. Deny independen
**tidak** aktif. Skrip terpasang tidak berubah dari audit51:
`dev2-egress-common.sh` `2c8e061c…`, `dev2-staging-admission.sh`
`562e96d6…` (+ firewall/verify/reconcile/docker-hook, semua
`root:root 750`). Marker `/run/dev2-egress-verified` segar (06:10 WIB,
direkonsiliasi timer `dev2-egress-reconcile.timer` tiap ±1 menit);
pin identitas di `/var/lib/dev2-egress/pinned-identity` (600).
Drop-in `/etc/systemd/system/docker.service.d/10-dev2-egress.conf`:
`ExecStartPre=…docker-hook.sh prearm` (deny persisten dipasang
**sebelum** dockerd jalan), `ExecStartPost=…docker-hook.sh post`
(rekonsiliasi DOCKER-USER sesudah dockerd siap); unit admisi
`dev2-staging-admission` PartOf docker.service. Konsekuensi untuk
runbook: urutan fail-closed ini **sudah** terpasang — restart daemon
tidak boleh melewati/mem-bypass drop-in tersebut.

Worker host: tidak ada proses worker/flush/alert PHP yang berjalan saat
preflight (hanya kthread kernel); lock file ada di `/run/lock/`
(`dev2-egress-lifecycle`, `dev2-staging-admission`,
`dev2-egress-firewall`, `dev2-egress-reconcile`, `dev2-alert-worker`).
Alert tetap nonaktif sesuai keputusan owner.

### 2) Runbook eksekusi (BELUM dijalankan — menunggu perintah owner)

**Jendela:** jam sepi yang disarankan **01:00–04:00 WIB**, di luar
cronetter 00:01 WIB dan di luar jam bayar pelanggan; hindari akhir
bulan/jatuh tempo massal. Estimasi putus layanan: seluruh container
(produksi v2New, gateway WA, iqra, rt12) mati sejak daemon berhenti
sampai container `always`/`unless-stopped` kembali — pada box ARM
2 GB ini hitungan menit, bukan detik; umumkan sebagai jendela
pemeliharaan, bukan "restart cepat".

Urutan langkah:

1. **Konfirmasi perintah owner eksplisit** (lihat §4) + catat jam mulai.
2. **Preflight ulang sesaat sebelum eksekusi** (state bisa berubah dari
   preflight 14 Des ini): `docker ps -a`, restart policy tiap container,
   smoke v2New 302, `iptables -S | grep -c dev2-egress`, marker verified
   segar, disk sisa > 2 GB, tidak ada harness/run lain yang sedang
   memakai deV2/host (aturan 7 Des: cek pekerjaan lain dulu).
3. **Bekukan aktivitas staging:** pastikan tidak ada harness, flush
   outbox, atau admisi deV2 yang berjalan; catat StartedAt semua
   container + generasi fence + hitungan 918/919/920 sebagai baseline.
4. **Snapshot state** untuk rollback/verifikasi: simpan keluaran
   `docker ps -a`, `docker inspect` ringkas, `iptables -S` ke berkas
   di luar webroot (mis. `/root/backup-docker-restart-<tanggal>/`).
5. **Eksekusi satu perintah:** `systemctl restart docker` di stbjkt.
   Jangan `docker kill`, jangan hapus container/volume/image, jangan
   ubah `daemon.json` dalam jendela yang sama. Drop-in egress berjalan
   otomatis (prearm sebelum dockerd, post sesudahnya).
6. **Tunggu daemon sehat:** `systemctl is-active docker` = active,
   `docker info` menjawab, journal tanpa error hook yang belum
   tertangani (`journalctl -u docker --since …`).
7. **Verifikasi container kembali** (lihat §3). Container
   `always`/`unless-stopped` harus kembali sendiri; **deV2 memang
   tidak kembali sendiri** — nyalakan hanya lewat admisi staging resmi
   (`dev2-staging-admission`), jangan `docker start deV2` manual.
8. **Verifikasi egress + smoke + worker** (§3), catat jam selesai dan
   durasi putus aktual, laporkan per item ke owner.

### 3) Verifikasi sesudah restart (semua wajib PASS sebelum dinyatakan selesai)

- [ ] `docker ps`: v2New, wa-netter, iqra, rt12, shnetNew,
      deV2-db-iso, staging-sink, ariang kembali `Up`; portainer swarm
      service kembali 1/1. StartedAt baru tercatat; ID container sama
      (tidak ada container terganti).
- [ ] **Produksi:** smoke lokal v2New `:4660` = **302**; halaman bayar/
      login produksi menjawab; gateway WA `:3400` menjawab.
- [ ] **Egress deV2:** aturan `dev2-egress-a49` terpasang persis
      (17 aturan, rantai IN/FWD utuh), deny independen tidak aktif
      sesudah admisi normal, marker `/run/dev2-egress-verified` segar
      dan terikat ID deV2, timer rekonsiliasi jalan lagi.
- [ ] **Sink/blocked:** dari deV2 (sesudah admisi) tujuan sink
      172.20.0.250 terjangkau sesuai allowlist dan tujuan di luar
      allowlist tertolak (REJECT + log `DEV2-EGRESS-DENY`) — uji
      negatif wajib, bukan hanya positif.
- [ ] **Worker:** tidak ada flush/alert yang terkirim ganda akibat
      restart; outbox/alert staging tidak melonjak tanpa sebab;
      918/919/920 tetap `logged`, `applied_at` NULL (3/3).
- [ ] Journal docker bersih dari error berulang; disk tidak melonjak;
      load kembali normal.

### 4) Kriteria abort / rollback

- **Abort sebelum eksekusi** bila: preflight ulang menyimpang dari
  baseline (container hilang, restart policy berubah, egress tidak
  persis, marker basi), ada run/harness lain aktif, disk sisa < 2 GB,
  atau owner belum memberi perintah eksplisit. Abort = tidak jadi
  restart, laporkan penyimpangannya.
- **Rollback sesudah eksekusi** pada dasarnya bukan "undo" — daemon
  yang sudah restart tidak bisa dikembalikan ke proses lama. Yang
  dilakukan bila verifikasi gagal: (a) container produksi tidak
  kembali → periksa journal + `docker start <nama>` per container
  produksi (bukan deV2) dan eskalasi ke owner; (b) egress tidak
  persis/deny aktif → **biarkan deV2 mati/ter-pause** (fail-closed),
  jangan longgarkan firewall demi menyalakan staging; produksi tetap
  prioritas; (c) daemon gagal start → periksa drop-in hook dan
  journal, jangan hapus drop-in tanpa keputusan owner; data
  container/volume tidak disentuh dalam skenario apa pun.
- Setiap kegagalan dicatat apa adanya (PASS/FAIL/NOT RUN per item),
  tanpa klaim selesai.

### 5) Perintah eksplisit owner yang dibutuhkan

Restart hanya jalan bila owner memberi perintah eksplisit yang
menyebut aksi + host + jendela, misalnya: *"Restart daemon Docker
stbjkt sekarang"* atau *"Restart daemon Docker stbjkt malam ini jam
02:00 WIB"*. Persetujuan D29 (runbook+preflight) **bukan** perintah
itu. Tanpa perintah tersebut: **NOT RUN**, dan tidak ada jadwal cron
yang dibuat untuk restart ini.

---

## D32 — Kebijakan karantina recurring berbukti per pembayaran + KPI pilot

### 1) Kebijakan (berlaku untuk pilot mendatang; bukan izin pilot)

Latar: pembayaran recurring sah (nominal sama, pelanggan sama, berulang
tiap periode) yang tidak bisa dibedakan dari pembayaran legacy ambigu
masuk karantina per-event (`qris_legacy_quarantine_claims` di deV2,
`paylist_legacy_quarantine_claims` di warganet staging; status enum
`quarantined|released`, kunci per `log_id` + `evidence_key_hash`).
Kebijakan D32:

1. **Pelepasan per pembayaran, berbukti.** Setiap klaim karantina
   dilepas satu per satu hanya dengan bukti yang mengikat pembayaran
   itu sendiri (referensi provider/struk/ledger yang cocok per
   `log_id` + `evidence_key_hash`), dicatat siapa melepas, kapan
   (`released_at`), dan atas bukti apa. **Tidak ada pelepasan global/
   massal** (mis. "lepas semua recurring") dalam keadaan apa pun.
2. **Recurring bukan bukti.** Kemiripan nominal/pelanggan/periodisitas
   saja tidak cukup untuk melepas; itu justru pola yang membuat
   karantina ada. Bukti harus membedakan pembayaran ini dari
   pembayaran legacy yang ambigu.
3. **Fail-closed selama belum berbukti.** Klaim yang belum dilepas
   tidak melunasi proforma, tidak mengubah saldo/poin/masa aktif;
   pelanggan tidak dirugikan diam-diam — kasusnya terlihat di
   rekonsiliasi harian (butir 4) untuk ditindaklanjuti operator.
4. **Rekonsiliasi harian selama pilot** (keputusan owner 2 Des: harian
   selama pilot C2, bulanan sesudahnya): cocokkan karantina aktif vs
   mutasi merchant vs ledger; setiap selisih jadi item bernama dengan
   pemilik tindak lanjut, bukan angka agregat. Hasil rekonsiliasi
   dicatat per hari (tanggal, jumlah aktif, dilepas berbukti, sisa,
   selisih tak terjelaskan = target nol).
5. **Beban operator diakui eksplisit.** Recurring sah akan terus masuk
   karantina sampai dilepas berbukti satu per satu; volume itu diukur
   lewat KPI rasio+usia (butir 2) sebelum pilot diperluas, bukan
   diasumsikan ringan.

### 2) KPI pilot (target usulan D32)

| KPI | Definisi | Target |
|---|---|---|
| Pembayaran hilang | Pembayaran sah terbukti diterima merchant tetapi tidak pernah terlunasi/tercatat sesudah rekonsiliasi | **0** |
| Pembayaran ganda | Satu pembayaran melunasi >1 proforma / tercatat >1 kali di ledger | **0** |
| Release tanpa bukti | Klaim karantina `released` tanpa bukti per pembayaran yang tercatat | **0** |
| Rasio karantina | Klaim karantina baru ÷ total notifikasi pembayaran masuk pada periode yang sama | diukur, dilaporkan per hari; ambang eskalasi ditetapkan owner sebelum pilot |
| Usia karantina | Umur klaim aktif (`now - created_at`): rata-rata, maks, dan jumlah > 24 jam / > 72 jam | diukur; klaim > 72 jam wajib bernama di rekonsiliasi |

KPI di atas adalah **pengukuran untuk pilot mendatang**, bukan izin
pilot dan bukan bukti pilot siap. Ambang rasio/usia yang memicu
penghentian pilot adalah keputusan owner terpisah.

### 3) Pengukuran staging aktual (read-only, 14 Des 2026 ±06:11–06:12 WIB)

Query yang dipakai (read-only, bisa diulang persis):

```sql
-- deV2 (container deV2-db-iso, DB deV2) / warganet staging (DB warganet_staging)
SELECT COUNT(*) FROM <tabel_karantina>;                       -- total klaim
SELECT COUNT(*), ROUND(AVG(TIMESTAMPDIFF(MINUTE,created_at,NOW()))/60,2),
       ROUND(MAX(TIMESTAMPDIFF(MINUTE,created_at,NOW()))/60,2)
  FROM <tabel_karantina> WHERE released_at IS NULL;           -- aktif + usia jam
SELECT match_status, COUNT(*) FROM <tabel_log> GROUP BY match_status;  -- denominator
```

| Staging | Tabel karantina | Klaim total / aktif | Usia aktif (rata²/maks) | Log notifikasi total | logged / matched / ambiguous | Receipt claims |
|---|---|---|---|---|---|---|
| deV2 (stbjkt, db-iso) | `qris_legacy_quarantine_claims` | **0 / 0** | 0 / 0 jam | `qris_notif_log` 1.765 | 1.684 / 77 / 4 | 4 |
| warganet staging (laptopgrt2 :3110) | `paylist_legacy_quarantine_claims` | **0 / 0** | 0 / 0 jam | `paylist_log` 3.088 | 3.029 / 56 / 3 | 0 |

Rasio karantina staging saat ini **0** di kedua staging — tetapi ini
angka staging tanpa lalu lintas recurring nyata, jadi **bukan** bukti
rasio pilot akan rendah. Yang terbukti dari pengukuran ini hanya:
tabel + kolom pengukuran (`created_at`, `released_at`, `status`,
`evidence_key_hash`) ada dan query rasio/usia jalan read-only di kedua
staging. Skema kedua tabel setara (warganet punya kolom tambahan
`payment_id`; `log_id` bigint vs int). Log 918/919/920 di deV2
terverifikasi tetap `logged`, `applied_at` NULL, tidak disentuh.
Tidak ada data karantina yang diubah; tidak ada release dilakukan.

### 4) NOT RUN / residual jujur

- Restart daemon Docker nyata: **NOT RUN** (menunggu perintah owner
  eksplisit per D29; preflight di atas adalah state 14 Des 06:09 WIB
  dan wajib diulang sesaat sebelum eksekusi).
- Rasio/usia karantina pada lalu lintas recurring nyata: **NOT RUN** —
  staging kosong (0 klaim), tidak ada fixture recurring yang
  dijalankan run ini; angka pilot hanya bisa diukur saat pilot
  diotorisasi terpisah.
- Ambang eskalasi rasio/usia + format laporan rekonsiliasi harian:
  menunggu keputusan owner.
- Merge, pilot, capture, replay, kirim live, D17/response-loss:
  **NOT RUN**, tidak diotorisasi. D19 owner-handled, alert nonaktif,
  deny-list produksi ditunda, B14/CAPTURE/RELEASE HOLD.

Status akhir: **PARTIAL / RELEASE HOLD**. D29 selesai sebagai runbook +
preflight read-only; D32 selesai sebagai kebijakan + KPI + pengukuran
staging read-only. Keduanya menunggu keputusan owner berikutnya
(perintah restart eksplisit; ambang KPI + otorisasi pilot terpisah).
