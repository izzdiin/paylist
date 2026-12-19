# Audit60 Pekerja C — Network staging 172.30 + inventaris backup C1/C2/C3 + Android D34/provenance (staging/inventaris saja)

**Tanggal:** 15 Desember 2026, ±08:37–08:45 WIB. **Status: PARTIAL /
RELEASE HOLD.** Acuan: `a07-merge/review-7719329178.txt` (audit
independen audit59) dan `review-7719960275.txt` (keputusan owner
butir 8, 10, 11), bukti audit59 (`audit59.md`,
`audit59-docker-regresi.md`). Tanpa produksi diubah, tanpa
merge/pilot/capture/replay/kirim live, tanpa restart daemon,
tanpa lebarkan egress internet untuk Status API. Log
918/919/920 kedua billing lestari `logged`, `applied_at` NULL,
`amount` NULL, hash agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
terverifikasi SELECT saja di deV2 dan warganet-staging pada run
ini (antrean akhir deV2 effect 0/alert 42 pending 0, warganet
effect 0/alert 38, sama audit59). Alat + log:
`audit60-c-work/` (skrip berkas, SSH cloudflared kunci
`muse_bridge`, `UserKnownHostsFile` eksplisit, stdin `/dev/null`).

Ringkasan jujur: **migrasi network nyata DIHENTIKAN** (syarat
butir 8: hentikan bila berisiko ganggu produksi — blocker di
§1.3), yang jalan hanya rehearsal terisolasi dummy yang
membuktikan satu FAIL desain penting. **Pemindahan backup
tidak dieksekusi** (butir 10 hanya inventaris + rencana).
**Instal APK D34 BLOCKED** — ZTE uji tidak terhubung (§3.1),
tidak dipasang ke perangkat lain. Tidak ada temuan dinyatakan
CLOSED.

## 1) Butir 8 — Dedicated staging network 172.30.0.0/24 bersyarat

### 1.1 Preflight dependensi/overlap (read-only, 08:38 WIB stbjkt)

- Rute/VPN sama audit59: default via 192.168.11.1 eth0, LAN
  192.168.11.0/24, ZeroTier 10.241.0.0/16 + rute metric 5000,
  Docker 172.17/172.18/172.20/172.22.0.0/16, ingress
  10.0.0.0/24. `ip route get 172.30.0.1/.4/.5/.250` sebelum
  rehearsal semuanya via default eth0 — tidak ada rute
  penangkap 172.30. Overlap subnet desain: **0** terhadap
  inventaris terukur. IPv6 host hanya link-local fe80::/64 +
  ::1, tidak ada rute IPv6 global, `forwarding=0` IPv6,
  semua network Docker `enable_ipv6=false`.
- Endpoint `html_default` (172.20.0.0/16, bridge bersama
  produksi): rt12 .2, **deV2 .4**, db-iso .5, shnetNew .6,
  **v2New produksi .7, iqra .8**, sink .250. deV2 id
  `927b24aa931b` restart=no port 4600; db-iso port publish
  terikat `172.20.0.1:3307`; sink tanpa port publish.
- Dependensi terpin ke subnet lama (terukur grep berkas):
  `compose.egress.yml` deV2 `ipv4_address: 172.20.0.4`, DNS
  172.20.0.250, 13 `extra_hosts` (termasuk
  `api.midtrans.com`/`api.sandbox.midtrans.com`) menunjuk
  sink .250; skrip egress host
  `/usr/local/sbin/dev2-egress-firewall.sh` hardcode
  `SRC=172.20.0.4/32` dan tujuan .1:3307/.5:3306/.250
  (tcp 80/443/465/587/53 + udp 53), rantai FORWARD posisi 1
  di host bersama produksi.
- Prearm/check mode baca: `check` OK, `check-prearm` OK,
  `deny-present` rc=1 (deny-all independen tidak aktif saat
  normal, sesuai harapan), `verify` EGRESS-VERIFIED terikat
  container deV2 + network html_default. Eksekusi
  prearm/restart sungguhan **NOT RUN**.
- Sink live tetap tanpa endpoint HTTP identitas (struktur
  `sink.py` sama audit59: plain TCP/TLS SNI/DNS saja) —
  FAIL identitas HTTP sink live audit59 **belum tertutup**.

### 1.2 Rehearsal terisolasi dummy (bukan migrasi)

Network internal sementara `a60c-staging-net`
172.30.0.0/24 gateway .1 + sink dummy statis .250 + client
dummy statis .4 (image `python:3-alpine` lokal, tanpa pull,
tanpa publish port, tanpa mount, tanpa ubah iptables host,
deV2/db-iso/sink/produksi tidak disentuh). Hasil persis
(`logs/rehearsal-17230.log`):

- **Identitas HTTP positif PASS (dummy saja):** GET
  `/a60c-identity` → 200 JSON
  `identity=a60c-sink-dummy, nonce=a60c-nonce-60,
  client=172.30.0.4`; path salah 404; log sink mencatat
  sumber 172.30.0.4. Ini membuktikan desain endpoint, **bukan**
  sink live.
- **Egress negatif IPv4: 9/11 tertutup** (1.1.1.1:443,
  8.8.8.8:53, produksi .7:80, iqra .8:80, rt12 .2:80,
  192.168.11.1:80, ZeroTier 10.241.1.200:80,
  gateway .1:3307, .5:3306 — timeout/refused).
- **FAIL jujur 2/11 BOCOR:** client dummy bisa TCP-connect
  ke **host 192.168.11.5:22 OPEN** dan **gateway
  172.30.0.1:80 OPEN**. Network `--internal` Docker hanya
  memblokir NAT keluar; rute ke host/gateway tetap ada
  (default route client via 172.30.0.1). Artinya prearm deny
  INPUT/FORWARD untuk `SRC=172.30.0.4/32` (allow sempit
  sink/db → LOG → REJECT terakhir, termasuk tujuan host)
  adalah **syarat wajib sebelum migrasi**, bukan pelengkap.
  Hanya TCP connect yang diuji, tanpa percobaan login.
- **Egress negatif IPv6: 2/2 tertutup** ([2606:4700:4700::1111]:443,
  [2001:4860:4860::8888]:53, OSError; client tidak punya
  alamat IPv6). Ini bukti subnet tanpa IPv6, bukan bukti
  firewall IPv6 — `ip6tables` host policy ACCEPT semua rantai,
  jadi bila IPv6 network diaktifkan kelak wajib aturan
  ip6tables setara.
- **Rollback rehearsal PASS:** container + network dummy
  dihapus, `ip route get 172.30.0.4` kembali via default,
  endpoint html_default identik sebelum/sesudah, smoke
  v2New :4660 http=302 dan deV2 :4600 http=302
  sebelum/sesudah, egress `check` akhir OK. Tanpa tabrakan
  IP bersama karena endpoint produksi/staging tidak
  dipindah sama sekali.

### 1.3 Keputusan: migrasi nyata DIHENTIKAN (NOT RUN)

Migrasi deV2 (+db-iso+sink) ke 172.30 hari ini berisiko
ganggu produksi/staging bersama karena, terukur:

1. Seluruh pin egress/compose/extra_hosts/verify masih
   hardcode 172.20.0.4/.5/.250 dan db-iso publish terikat
   gateway lama 172.20.0.1:3307 — migrasi butuh tulis ulang
   skrip host FORWARD posisi 1 + compose + admisi, di host
   yang sama dengan v2New produksi .7 pada bridge yang sama.
2. Endpoint identitas HTTP sink live belum ada (FAIL
   audit59) — admisi identitas fail-closed belum bisa
   dibuktikan pada sink nyata.
3. Rehearsal membuktikan internal-network saja bocor ke
   host:22/gateway:80; aturan prearm deny subnet baru belum
   terpasang/teruji, dan memasangnya menyentuh iptables host
   produksi.
4. Rollback aman audit59 mensyaratkan pin statis
   .4/.5/.250 di network lama sebelum start mana pun;
   db-iso/sink belum terpin di compose (tanpa label compose)
   — rollback naif tetap 576/720 tabrakan menurut simulasi
   audit59.

Syarat lanjut (eksekusi terpisah, jendela disepakati owner):
(a) endpoint identitas sink live terpasang + teruji
200/nonce/MAC; (b) skrip egress parametrik subnet baru
dengan prearm deny INPUT/FORWARD + ip6tables, diuji pada
dummy seperti rehearsal ini sampai host:22/gateway tertutup;
(c) compose deV2/db-iso/sink subnet eksplisit 172.30.0.0/24
statis .4/.5/.250 + pin rollback network lama; (d) admisi
identitas + smoke produksi + egress negatif/positif
sesudah; (e) tanpa restart daemon, tanpa lebarkan egress
internet — Status API Midtrans tetap lewat sink/proxy
terauntentikasi terbatas terpisah, bukan egress umum.
Sampai itu: **migrasi NOT RUN, deV2 tetap 172.20.0.4 dengan
egress deny-default audit50 yang terverifikasi check OK.**

## 2) Butir 10 — Inventaris + rencana pemindahan backup C1/C2/C3

Eksekusi pemindahan **DILARANG run ini dan tidak dilakukan**.
Isi berkas tidak ditampilkan; hanya metadata + digest.
Permission sebelum = sesudah (nol perubahan), teredaksi di
bawah. D26/D27 dipertahankan: D26 tahap
pemeriksaan+rencana, D27 pengamanan kompatibel mount tanpa
gangguan produksi.

### 2.1 C1/C2 — stbjkt `/usr/local/app/v2New/backup-cutover-20261024/`

- Inventaris terukur ulang 08:41 WIB: **250 direktori,
  2.872 berkas, 0 symlink, total 157.616.213 byte**; C1 =
  pohon `v2-html/` + `v2New-html/`, C2 =
  `v2-dump-20261024.sql` 36.597.042 byte, plus
  `dump-error.log` 0 byte.
- Digest agregat manifes seluruh pohon
  `4f47cf690041c111405ee54c6edac13fd27774e6bb9aedfb118db59111da6afe`
  — **sama persis baseline audit51**, isi tidak berubah.
- Permission sebelum=sesudah: pohon 700 root:root, semua
  direktori 700 root:root (250/250), semua berkas 600
  root:root (2.872/2.872); `www-data` ls DITOLAK.
  Induk `/usr/local/app` dan `/usr/local/app/v2New` tetap
  **777 www-data:www-data tanpa sticky** — risiko rename
  entri puncak backup (D26) **masih terbuka**, ini alasan
  pemindahan direncanakan. Backup di luar webroot, tidak
  ter-mount container v2New/deV2 (mount hanya html + .env),
  tidak ada referensi cron/systemd/compose ke path backup
  pada grep nama berkas run ini.
- Ruang: filesystem root stbjkt 15G, bebas 3,2G (78%) —
  pindah dalam filesystem sama tidak butuh ruang ganda bila
  rename; salin-verifikasi-hapus butuh ±158MB sementara,
  tersedia.

Rencana pemindahan C1/C2 (eksekusi terpisah, persetujuan
owner per eksekusi): (1) catat digest agregat + permission
sebelum (sudah ada di atas); (2) buat induk root-only
mis. `/root/backup-cutover-20261024/` (`/root` terukur 700
root:root; kandidat ini di luar pohon aplikasi 777) —
nama persis disepakati owner; (3) rename pohon dalam
filesystem sama (atomik) pada jendela sepi, atau
rsync salin → verifikasi digest agregat sama persis →
baru hapus sumber dengan izin hapus eksplisit per item;
(4) permission sesudah tetap 700/600 root:root, uji
www-data/nobody ditolak, root bisa baca (metadata/digest
saja, tanpa restore); (5) perbarui catatan jalur pemulihan,
**tanpa symlink** dari lokasi lama (symlink menghidupkan
lagi risiko rename/web); (6) smoke v2New 302 sesudah;
rollback = rename kembali + verifikasi digest. Risiko
rename entri `v2New` sendiri oleh induk 777 tidak tertutup
rencana ini — pengerasan induk 755 root adalah keputusan
produksi terpisah (D26 opsi 2).

### 2.2 C3 — laptopgrt `/usr/local/app/app-warganet-backups/20261125-bak-webroot/`

- Inventaris terukur 08:39 WIB via SSH user `warganet`
  (bukan root): **11 direktori (termasuk puncak), 57 berkas
  `.bak*`, total 1.036.718 byte** — koreksi atas catatan
  lama "3 berkas" audit50; isi tidak dibaca/ditampilkan.
  Digest agregat manifes (baseline baru run ini):
  `cb661e0159be2a2d44da4853afd521828de8b1dfd3abd9b0d65b1c3c21584f20`.
- Permission sebelum=sesudah: rantai
  `/usr/local/app` 775 warganet:www-data,
  `app-warganet-backups` 775 warganet:warganet, puncak +
  subdirektori 775 warganet:warganet; berkas 644×21
  (1 root:root, 20 warganet:warganet), 664×3, 775×32,
  775×1 warganet:www-data. Artinya berkas backup lama
  terbaca semua user lokal — residual kerahasiaan C3 nyata.
- Dependensi produksi: direktori induk ter-mount
  **rw=true** ke container produksi `warganet` sebagai
  `/var/backups-warganet` (user container kosong = root
  container), bersama mount html produksi. Tidak ada
  referensi cron/systemd ke path ini pada grep run ini.
  Disk laptopgrt bebas 396G.

Rencana pemindahan/pengamanan C3 (eksekusi terpisah,
D27: berhenti bila dampak tak pasti): opsi A (tanpa sentuh
produksi): ketatkan di tempat ke 700 direktori / 600 berkas
owner warganet:warganet — container root tetap bisa akses
lewat mount, user lokal lain tertolak; verifikasi digest
agregat sama + smoke warganet sesudah. Opsi B (penutup
penuh): cabut mount `/var/backups-warganet` dari compose
produksi (restart container warganet = perubahan produksi,
jendela + persetujuan terpisah) lalu pindah pohon ke induk
root-only di luar pohon aplikasi, 700/600, verifikasi
digest, tanpa symlink. Rekomendasi: A dulu sebagai
pengamanan kompatibel D27, B dijadwalkan bersama perubahan
compose berikutnya. Rollback A = kembalikan mode tercatat
di atas; rollback B = mount kembali + rename kembali +
digest. Satu berkas owner root:root butuh sudo/root untuk
chown — SSH bukan root, catat sebagai prasyarat eksekusi.

## 3) Butir 11 — APK D34 di ZTE uji + provenance Android

### 3.1 Instal D34: BLOCKED, perangkat tidak terhubung

- APK D34 terverifikasi di laptopgrt2:
  `/home/warganet/paylist-a53-test/app/build/outputs/apk/debug/app-debug.apk`
  2.685.784 byte, SHA256
  `bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`
  sama audit53/58/59; source hash sama
  (`EvidenceHold.kt 8650c7a8…`, `HistoryActivity.kt
  d7e14651…`, `Sender.kt b70d61e2…`, `Store.kt 66e5c6e6…`).
  Unit D34 audit59 **tests=43 skipped=0 failures=0
  errors=0** atas hash yang sama.
- ZTE serial **320326522265 tidak ditemukan**: `adb devices`
  di laptopgrt2 hanya Sharp SH-C02 `VGOLHMA041407645`
  (perangkat lain, tidak disentuh), dan ADB TCP
  192.168.199.12:5555 `No route to host`. Karena itu instal,
  verifikasi timeout layar 15 detik/ghost touch, dan
  label/ekspor teredaksi di device/UI **NOT RUN/BLOCKED** —
  memasang ke Sharp dilarang (bukan perangkat uji yang
  disetujui, risiko capture/live). Antrean 918/919/920
  server lestari (hash di kepala laporan); antrean di
  device tidak bisa diverifikasi tanpa perangkat.
- Syarat lanjut: ZTE terhubung USB/TCP dengan serial persis
  320326522265, `screen_off_timeout=15000` +
  `stay_on_while_plugged_in=0` diverifikasi, instal
  `adb install -r` (preserve data/antrean, tanpa launch
  listener/capture), verifikasi label `EVIDENCE HOLD` +
  ekspor teredaksi via UI/clipboard teredaksi, tanpa
  replay/live send. **D17 response-loss tetap NOT RUN.**
  B14/CAPTURE HOLD tetap.

### 3.2 Provenance Android — keadaan terukur dari source

Inspeksi `PaylistListenerService.kt` (hash di atas) +
simulasi formula dedupe (`audit60-c-work/sim-provenance.py`,
bukan uji device):

- `notif_time` payload = `Instant.ofEpochMilli(sbn.postTime)`
  — **postTime OS saja**. Waktu transaksi provider **tidak**
  diekstrak terstruktur; teks notifikasi dikirim mentah
  (title/text maks 500 char) sesuai kontrak legacy. Jadi
  postTime OS vs waktu transaksi provider saat ini **tidak
  terbedakan** di payload — persis celah review audit59:
  timestamp perangkat parseable bukan bukti provenance,
  dan pengecualian `receipt_ref` teks sudah dimatikan
  audit59 (karantina bila tak terbukti).
- Identitas device/event **belum terautentikasi**:
  `device` = label editable operator (`Store.deviceLabel()`,
  default `g57`); autentikasi yang ada adalah secret rute
  header `X-QRIS-Secret` (sidik SHA-256 di snapshot
  antrean) — itu mengautentikasi rute, bukan device/event
  per notifikasi. Tidak ada kunci per-device, tanda tangan
  event, notification key/id, boot count, atau sequence.
- `dedupe_key = pkg|postTime|amount|hashCode32(combined.take(40))`.
  Simulasi: repost/rescan postTime sama → dedupe sama
  (aman, server menolak salinan); update notifikasi
  postTime +60 detik → dedupe **beda** (risiko event dobel
  untuk uang yang sama); teks beda sesudah 40 char pertama
  → dedupe sama (tabrakan prefix + hashCode 32-bit).
- Clock skew: postTime adalah jam dinding device; skew
  +2 jam → `notif_time` masa depan terhadap `received_at`
  server (audit59: tak tepercaya → karantina, fail-closed);
  skew −2 jam → event tampak 2 jam lebih tua dari transaksi
  provider, bisa salah cocok ke invoice lama — belum ada
  penolakan skew di client, dan `elapsedRealtime`/boot
  tidak dicatat per event. Rescan window 24 jam juga
  memakai jam dinding.
- Durable queue: antrean persisten + evidence hold
  immutable + race snapshot basi tertutup D34 (unit 43/0);
  enqueue durable sebelum catat payment; hold tidak
  di-replay. Ini fondasi yang dipertahankan.

Desain capture terstruktur yang diusulkan (belum dibangun,
butuh persetujuan + backend): payload event memuat
`os_post_time_millis`, `capture_wall_millis`,
`capture_elapsed_millis`, `boot_count`,
`provider_txn_time` (hasil parse terstruktur per paket
dengan format terdaftar, `null` bila tak terbukti — tidak
pernah ditebak dari teks bebas), `notification_key_hash`,
paket sumber, nominal, dan tanda tangan per-device
(keypair di Android Keystore, registrasi device ke server,
tanda tangan atas hash kanonis event + sequence monoton
anti-replay). Server: verifikasi tanda tangan + sequence,
tolak/karantina skew di luar jendela, bedakan tegas
postTime OS vs waktu provider, jangan auto-release hanya
dari timestamp device (sesuai review audit59). Uji yang
wajib sebelum aktivasi: clock skew ±, repost/update
notifikasi, reboot + rescan, queue durable sesudah kill
proses, ekspor teredaksi — semuanya di ZTE uji, tanpa
live/capture aktivasi sampai B14/CAPTURE dibuka owner.

## Residual / NOT RUN / keputusan owner

- **NOT RUN:** migrasi network 172.30 nyata + prearm deny
  subnet baru + endpoint identitas sink live; pemindahan
  backup C1/C2/C3 (inventaris+rencana saja); instal/UI D34
  di ZTE (BLOCKED perangkat absen); D17; capture
  terstruktur/provenance terautentikasi (desain saja);
  merge/pilot/capture/replay/live send/deploy produksi.
- **FAIL yang dipertahankan:** rehearsal internal-network
  bocor host:22 + gateway:80 (2/11); identitas HTTP sink
  live belum ada; induk C1/C2 777 risiko rename terbuka;
  C3 terbaca user lokal (644/664/775) + mount rw produksi;
  provenance Android postTime-saja tanpa identitas
  terautentikasi.
- Keputusan owner: jendela + syarat migrasi network §1.3;
  nama induk tujuan + eksekusi pindah C1/C2; opsi A/B C3 +
  akses root satu berkas; hadirkan ZTE serial
  320326522265 untuk D34 device/UI; persetujuan desain
  capture terstruktur + registrasi device; GO/NO-GO.
  Status tetap **PARTIAL / RELEASE HOLD**, B14/CAPTURE
  HOLD, D19 owner.
