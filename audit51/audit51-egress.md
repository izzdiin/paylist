# Audit51 — Egress deV2: cek IP terkonfigurasi dan IPv6 teruji independen, endpoint tetap lebih dulu (staging saja)

**Tanggal:** 13 Des 2026 ±21:54–21:56 WIB. **Temuan:** P1 egress
re-audit ChatGPT PR #8 `7674414024` (Audit50, PARTIAL/RELEASE
HOLD): sim live audit50 59 PASS / 2 FAIL dipertahankan — pin-current
atas pengganti `created` berhenti lebih dulu di
`endpoint-network-id-menyimpang` (NetworkID endpoint kosong sebelum
container pernah start) sehingga alasan spesifik IP terkonfigurasi/
IPv6 hanya terbukti unit stub. Auditor meminta cek IP terkonfigurasi
dan IPv6 yang sebenarnya diuji independen **tanpa melemahkan
penolakan endpoint lebih awal**; pause gagal live dan restart
daemon tetap **NOT RUN**, tanpa restart host bersama.
**Lingkup:** STAGING saja — deV2 (stbjkt, :4600, 172.20.0.4).
Tanpa produksi baru, Tripay produksi, tokenwa, merge, pilot,
capture, replay, dan kirim WA/email/router live. **Daemon Docker
TIDAK di-restart.** Status keseluruhan tetap **PARTIAL / RELEASE
HOLD**; berkas ini bukan GO. Tanpa posting GitHub/publish
(koordinator).

Source/log mentah di `audit51-work/egress/` dan
`audit51-work/logs/`. Harness disalin ke
`/root/audit51-egress-incoming/` di stbjkt (mode 700, SHA sama
lokal–host); skrip egress terpasang **tidak diubah** (lihat §1).

## Ringkasan hasil

| Item | Hasil |
|---|---|
| Harness fixture inspect sintetis di host stbjkt melawan skrip **terpasang** `/usr/local/sbin/dev2-egress-common.sh` (`2c8e061c…`) + `dev2-staging-admission.sh` (`562e96d6…`), docker/firewall/verify stub, pin/marker/lock tmp | **37 PASS / 0 FAIL** run1 host (`harness-a51-host-run1.log`, 21:55 WIB) + 6 cek state nyata sebelum–sesudah PASS. Dry-run lokal atas salinan audit50 yang SHA-nya identik: 37/0 (`harness-a51-local-dryrun.log`) |
| Alasan spesifik IP terkonfigurasi tercatat | **PASS** — pin-current dan admisi: `ip-terkonfigurasi-menyimpang:172.20.0.9` di stderr; marker admisi `reason=identitas-ditolak:ip-terkonfigurasi-menyimpang:172.20.0.9` |
| Alasan spesifik IPv6 tercatat | **PASS** — terkonfigurasi `ipv6-terkonfigurasi-ditolak`, runtime `ipv6-runtime-ditolak`, di stderr + marker admisi; IPv4 dibuat benar supaya IPv6 satu-satunya penyimpangan |
| Penolakan endpoint lebih awal tidak dilemahkan | **PASS** — kontrol endpoint kosong (`created`-like) dan endpoint ID lain, keduanya + IP salah (+IPv6): tetap `endpoint-network-id-menyimpang` lebih dulu, alasan IP/IPv6 tidak mendahului, di pin-current maupun admisi |
| Fail-closed | **PASS** — semua kasus negatif exit nonzero, tanpa start/unpause/apply; pin tmp tidak berubah pada pin-current negatif; admisi negatif memasang deny independen terbukti `check-deny` (IP salah: .9+.4; IPv6: .4); IP salah/IPv6 runtime saat jalan: pause by ID + deny, tanpa unpause |
| Admisi normal live deV2 + smoke | **PASS 12/0** (`live-admission-a51-run1.log`, 21:56 WIB): ADMISSION-OK, marker verified terikat ID `927b24aa…`, firewall check persis, deny tidak aktif, smoke root **302**, notify tanpa secret **401**, deV2/v2New StartedAt tidak berubah, pin + generasi fence 3872 tidak berubah, intent bersih |
| Pause gagal live | **NOT RUN** — tidak bisa diinduksi aman di host bersama (sama audit50) |
| Restart daemon Docker nyata | **NOT RUN** — otorisasi owner terpisah, host bersama produksi |
| Perubahan skrip host egress | **Tidak ada** — tidak diperlukan; urutan validator tidak diubah (lihat §1) |

## 1) Rancangan: isolasi tanpa mengubah urutan validator

Validator `validate_container` di common audit50 mengecek, berurutan:
ID pin → nama/image → network mode → tepat satu network
`html_default` → **endpoint NetworkID** → IPv6 terkonfigurasi →
IP terkonfigurasi → … → IPv6 runtime → … Container `created` yang
belum pernah start punya NetworkID endpoint kosong, jadi selalu
berhenti di cek endpoint. Mengurut ulang cek IP/IPv6 ke depan
endpoint akan mengubah semantik penolakan lebih awal yang diminta
auditor untuk tidak dilemahkan, dan tidak perlu: cek IP/IPv6 sudah
ada dan benar sesudah endpoint.

Harness `harness-a51.py` (SHA256 `65851e50…`) mengisolasi jalur itu
dengan fixture inspect sintetis yang **endpoint NetworkID-nya
benar** (seperti container yang pernah start lalu berhenti),
konfigurasi lain persis (image, DNS, extra_hosts 15 sink, sysctl
`disable_ipv6=1`, restart, port, alias), lalu satu penyimpangan per
kasus. Harness dijalankan **di host stbjkt** melawan skrip admisi +
common yang terpasang (SHA dicetak harness dan cocok audit50:
common `2c8e061c…`, admission `562e96d6…`), dengan override uji
resmi audit50 (`DEV2_EGRESS_ALLOW_TEST_OVERRIDES=1`): docker,
firewall, dan verify stub; pin, marker, dan lifecycle lock di
direktori tmp per kasus. Container, firewall, pin, dan marker
nyata tidak disentuh harness — dibuktikan cek state sebelum–sesudah
di `run-host-a51.sh` (SHA `08984846…`): deV2 + v2New StartedAt,
pin nyata, generasi fence 3872 tidak berubah; firewall check nyata
OK; deny nyata tidak aktif; intent tidak ada sebelum harness.

Karena tidak ada perubahan skrip host, tidak ada backup `.bak`
baru yang diperlukan; rollback audit50 tetap berlaku apa adanya.

## 2) Bukti harness host (37 PASS / 0 FAIL)

Pin-current (tanpa pin lama, tidak men-start apa pun):

- **P1 IP salah** (.9, endpoint benar, tanpa IPv6): exit nonzero,
  `ip-terkonfigurasi-menyimpang:172.20.0.9` tercatat, bukan alasan
  endpoint, marker `pin-current-identitas-ditolak` terikat ID, pin
  tmp utuh, tanpa start/unpause/pause dan tanpa clear-deny/apply
  (gagal sebelum firewall disentuh).
- **P2 IPv6 terkonfigurasi** (`fd00::4`, IPv4 .4 benar): exit
  nonzero, `ipv6-terkonfigurasi-ditolak` tercatat, bukan alasan
  endpoint/IP, marker + pin + tanpa-start sama seperti P1.
- **P3 IPv6 runtime** (`GlobalIPv6Address fd00::4`, terkonfigurasi
  benar): `ipv6-runtime-ditolak`, pin utuh, tanpa start/unpause.
- **P4/P5 kontrol endpoint**: endpoint kosong dan endpoint ID lain
  (keduanya + IP salah; P4 juga + IPv6 terkonfigurasi) tetap
  ditolak `endpoint-network-id-menyimpang` lebih dulu; alasan
  IP/IPv6 tidak muncul mendahului. Penolakan awal utuh.
- **P6 valid** berhenti: pin-current exit 0, pin tmp tertulis,
  tetap tidak men-start apa pun.

Admisi normal (pin fixture cocok):

- **A1 IP salah** berhenti: marker
  `reason=identitas-ditolak:ip-terkonfigurasi-menyimpang:172.20.0.9`,
  deny independen .9+.4 terbukti `check-deny`, tanpa
  start/unpause/apply.
- **A2 IPv6 terkonfigurasi** berhenti: marker
  `reason=identitas-ditolak:ipv6-terkonfigurasi-ditolak`, deny .4
  terbukti `check-deny`, tanpa start/unpause/apply.
- **A3 kontrol endpoint kosong** + IP salah + IPv6: marker
  `identitas-ditolak:endpoint-network-id-menyimpang`, deny .9+.4,
  tanpa start/unpause/apply.
- **A4 IP salah saat jalan** (terkonfigurasi + runtime .9): pause
  by ID, marker spesifik IP, deny .9+.4, tanpa unpause/apply/start.
- **A5 IPv6 runtime saat jalan**: pause by ID, marker
  `ipv6-runtime-ditolak`, deny .4, tanpa unpause/apply/start.
- **A6 valid** berhenti: ADMISSION-OK, start by ID tepat sekali
  (stub). Admisi normal tidak rusak oleh harness/validator.

Kutipan alasan dari log host (stderr validator terpasang):

```text
EGRESS-IDENTITAS: deV2 ditolak sebelum admisi: ip-terkonfigurasi-menyimpang:172.20.0.9 (… status=exited)
EGRESS-IDENTITAS: deV2 ditolak sebelum admisi: ipv6-terkonfigurasi-ditolak (… status=exited)
EGRESS-IDENTITAS: deV2 ditolak sebelum admisi: ipv6-runtime-ditolak (… status=running)
reason=identitas-ditolak:ip-terkonfigurasi-menyimpang:172.20.0.9
reason=identitas-ditolak:ipv6-terkonfigurasi-ditolak
```

## 3) Admisi normal live + smoke (12 PASS / 0 FAIL)

`live-admission-a51.sh` (SHA `f2573d45…`) dengan intent +
singlewriter lock (berhenti bila intent segar <180 dtk; saat run
intent tidak ada), tanpa menghentikan timer rekonsiliasi:
admisi normal deV2 yang sedang jalan **ADMISSION-OK** 21:56:28 WIB
(identitas persis `ip_terkonfigurasi=172.20.0.4`, prearm/apply
"sudah persis", EGRESS-VERIFIED rules `3b6777a5…`), marker verified
terikat ID `927b24aa…`, firewall check persis, deny tidak aktif,
smoke root **302**, notify tanpa secret **401**, ID + StartedAt
deV2 (`2026-12-13T14:41:34Z`) tidak berubah, deV2 `running|false`,
produksi v2New StartedAt (`2026-12-11T18:57:20Z`) tidak berubah,
pin nyata tidak berubah, generasi fence 3872 tidak berubah, timer
rekonsiliasi + docker active, intent bersih sesudahnya. Produksi
hanya dibaca StartedAt-nya; tidak disentuh.

## NOT RUN / residual jujur

- **Alasan spesifik pada pengganti nyata `created`: tetap alasan
  endpoint.** Itu perilaku yang dipertahankan sengaja (fail-closed,
  lebih ketat): container nyata yang belum pernah start tidak akan
  pernah mencatat alasan IP/IPv6 spesifik karena endpoint kosong
  ditolak lebih dulu. Yang kini terbukti independen adalah cek
  IP/IPv6 itu sendiri pada validator terpasang, terisolasi lewat
  fixture ber-endpoint benar. Bukti ini fixture/stub di host, bukan
  container pengganti nyata yang di-start — men-start pengganti
  IP-salah/IPv6 nyata untuk memancing alasan spesifik justru akan
  memberi egress pada identitas menyimpang dan tidak dilakukan.
- **Pause gagal live: NOT RUN** (tidak bisa diinduksi aman di host
  bersama; unit stub audit50 + deny independen live audit50 tetap
  buktinya).
- **Restart daemon Docker nyata: NOT RUN.** Host bersama produksi,
  keputusan owner PENDING; sama seperti audit49/50.
- Residual audit50 lain tidak berubah: db-iso tanpa IP
  terkonfigurasi statis (digerbangi ID/image/network terpin +
  runtime .5 persis), jaringan staging terpisah dari
  `html_default` belum ada, root host di luar model ancaman, IPv6
  host tanpa ip6tables berkunci sumber.
- Produksi/merge/pilot/capture/replay/kirim live/D17: **NOT RUN**,
  tidak diotorisasi. D19 owner-handled, B14/CAPTURE HOLD.
- Berkas harness tertinggal di `/root/audit51-egress-incoming/`
  stbjkt (700, tiga berkas uji; bukan bagian runtime egress).
  Penghapusan menunggu izin owner bila diinginkan.

Mohon **re-audit independen terarah** atas bukti P1 egress ini:
cek IP terkonfigurasi dan IPv6 teruji independen pada validator
terpasang dengan alasan spesifik tercatat dan fail-closed, tanpa
melemahkan penolakan endpoint lebih awal, admisi normal live PASS.
Tanpa GO/merge/produksi/pilot/capture sampai owner memutuskan,
termasuk otorisasi terpisah restart daemon Docker nyata. Status
**PARTIAL / RELEASE HOLD**.
