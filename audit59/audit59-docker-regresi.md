# Audit59 Pekerja C — Docker staging network + regresi kanonis (staging/simulasi saja)

**Tanggal:** 15 Desember 2026, ±06:56–07:36 WIB. **Status: PARTIAL /
RELEASE HOLD.** Acuan: `a07-merge/review-7717923114.txt` (P1 Docker +
regresi) dan `review-7717963009.txt` (Tripay deferred, tidak disentuh).
Staging saja: deV2 stbjkt (`deV2` :4600), warganet laptopgrt2
(`warganet-staging` :3110), SSH cloudflared kunci `muse_bridge`,
`UserKnownHostsFile` eksplisit, stdin `/dev/null`, skrip berkas.
Tanpa restart daemon, tanpa mutasi network produksi/staging, tanpa
produksi/Tripay, tanpa replay/kirim live/publish. Log 918/919/920
kedua billing lestari `logged`, `applied_at` NULL, `amount` NULL,
hash agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
awal–akhir run final. Alat + log: `audit59-c-work/`.

## 1. Rute host/VPN overlap 172.30.0.0/24 — terukur read-only

Probe stbjkt 06:56 WIB (`logs/probe-stbjkt.log`): `ip route show
table all`, `ip rule` (hanya local/main/default), `ip -brief addr`,
semua network Docker + IPAM, proses/unit VPN.

- Rute IPv4: default via 192.168.11.1 eth0; LAN 192.168.11.0/24;
  ZeroTier `ztwfuokw3n` 10.241.0.0/16 + 10.0.1.0/24 +
  192.168.1/5/6/18.0/24 via 10.241.1.200 metric 5000; Docker
  172.17.0.0/16 (bridge), 172.18.0.0/16 (gwbridge), 172.20.0.0/16
  (html_default), 172.22.0.0/16 (wa-netter), ingress 10.0.0.0/24;
  loopback 127.0.0.0/8. OpenVPN unit ada tetapi `active exited`
  tanpa rute/iface; cloudflared + zerotier-one berjalan; tidak ada
  iface tailscale/wg/tun.
- laptopgrt2 (konteks): 172.17.0.0/16, staging-net 172.21.0.0/16,
  LAN 192.168.199.0/24 — juga nonoverlap.
- Simulasi overlap (`sim-docker-a59.py`, `logs/sim-docker-a59.log`):
  **0 dari 16** subnet non-default terukur overlap dengan
  172.30.0.0/24. Default route overlap secara definisi, tetapi rute
  connected /24 network baru lebih spesifik (longest-prefix) dan
  menang atas default maupun rute ZeroTier metric 5000.
  `ip route get 172.30.0.1/.4/.5/.250` saat ini (sebelum network
  dibuat) semuanya via default eth0 — membuktikan belum ada rute
  khusus/penangkap 172.30 yang sudah terpasang.
- Tidak ada `172.30.` di compose deV2/v2New/iqra maupun
  `/etc/docker`; `daemon.json` tanpa `live-restore` dan tanpa
  `default-address-pools` (pool bawaan Docker bisa memilih subnet
  lain saat network tanpa subnet eksplisit dibuat — desain wajib
  subnet eksplisit 172.30.0.0/24, bukan mengandalkan pool).
- Endpoint html_default kini: rt12 .2, deV2 .4, db-iso .5,
  shnetNew .6, v2New .7, iqra .8, sink .250 (172.20.0.0/16).
  Identitas: deV2 id `927b24aa931b` restart=no label
  `dev2-staging/deV2`; db-iso `0d16dfd89ef7` unless-stopped tanpa
  label compose; sink `8885337261e1` unless-stopped tanpa label.

Kesimpulan terbatas: subnet desain bebas terhadap inventaris rute/
VPN/Docker **yang terukur saat probe**. Ini bukan bukti runtime
isolasi: network belum dibuat, migrasi dan restart daemon **NOT
RUN**, butuh otorisasi owner terpisah.

## 2. Sink identitas, egress negatif/positif, prearm deny

Terukur dari deV2/host 06:57 WIB (`logs/docker-deep-stbjkt.log`):

- **Egress negatif 11/11 tertutup** (REJECT/refused): 1.1.1.1:443,
  8.8.8.8:53, produksi 172.20.0.7:80 (v2New), .8:80 (iqra),
  .2:80 (rt12), .6:80 (shnetNew), gateway 172.20.0.1:3400,
  192.168.11.1:80, 192.168.11.5:22, ZeroTier 10.241.1.200:80,
  dan 172.30.0.4:80 (subnet desain belum ada, tetap tertutup).
- **Positif 7/7 OPEN**: sink 172.20.0.250 tcp 80/443/465/587/53,
  db-iso .5:3306, gateway .1:3307.
- **Identitas sink via DNS terbukti sumber**: query dari deV2
  `api.fonnte.com` rcode=0 ancount=1, nama tak diizinkan rcode=3;
  log sink mencatat persis `dari=172.20.0.4` untuk TCP 80 + kedua
  DNS. Struktur `sink.py` terinspeksi read-only: plain TCP ditutup
  tanpa terus (587 banner SMTP palsu), TLS dicatat SNI-nya, DNS
  tertutup — **tidak ada endpoint HTTP identitas**.
- **FAIL jujur — identitas HTTP sink live tidak terbukti**: GET
  `http://172.20.0.250/a59c-identity` dari host membalas kosong
  `b''`, dari deV2 `http=000 bytes=0`. Sink live hanya membuktikan
  TCP OPEN + log sumber/DNS, bukan HTTP 200 terverifikasi.
- **Simulasi identitas terisolasi PASS 8/0**
  (`sink-identity-sim.py`, server 127.0.0.1 port ephemeral, token
  acak per run tidak dicatat): token benar → 200 JSON identitas +
  sumber + nonce ter-echo + MAC HMAC cocok; token salah 403,
  token absen 403, path salah 404. Ini membuktikan desain endpoint
  yang diusulkan audit58, **bukan** sink live. Pemasangan endpoint
  itu di sink staging menunggu otorisasi terpisah.
- **Prearm deny**: `dev2-egress-prearm.service` Before=docker,
  drop-in docker `ExecStartPre=...prearm` +
  `ExecStartPost=...post` (tanpa awalan pengabaian), admisi
  sesudah prearm+firewall, timer rekonsiliasi tiap menit aktif.
  Mode baca: `check-prearm` OK rc=0 (FORWARD+INPUT),
  `check` OK prefix kontigu, `verify` EGRESS-VERIFIED terikat
  container/network/rules_sha256, `deny-present` rc=1 (deny-all
  independen tidak aktif saat normal, sesuai harapan), 15 aturan
  bertanda. Fixture urutan aturan desain 172.30 (allow /32 sempit
  → LOG → REJECT terakhir tanpa RETURN) lolos 5/5 invarian di
  simulasi. **Eksekusi prearm/restart sungguhan NOT RUN** —
  hanya check read-only + urutan unit terukur.

## 3. Rollback tanpa tabrakan IP bersama (simulasi/fixture)

`sim-docker-a59.py` semua permutasi urutan start:

| Skenario | Total urutan | Produksi di IP egress .4 | db-iso bukan .5 / tabrakan |
|---|---|---|---|
| Rollback naif ke html_default dinamis (reservasi deV2 lepas, db-iso tak terpin) | 720 | **576 (80%)** | **576 (80%)** |
| Rollback aman tertulis: pin statis semua endpoint (.4/.5/.250) sebelum start + aturan egress lama belum dicabut + admisi identitas | 720 | 0 | **0 tabrakan** |
| Desain 172.30.0.0/24 statis (produksi pool lain) | 5040 | 0 | **0 tabrakan** |

Artinya rollback **tidak boleh** sekadar mengembalikan compose
lama dinamis: itu mengulang insiden 15 Des pada mayoritas urutan.
Rollback yang aman wajib (a) pin IPAM statis deV2/db-iso/sink
sebelum start mana pun, (b) aturan egress sumber lama dipertahankan
sampai verifikasi selesai, (c) admisi identitas fail-closed,
(d) smoke produksi + egress negatif/sink positif sesudahnya.
Eksekusi migrasi/rollback **NOT RUN**, menunggu otorisasi owner.

## 4. Regresi kanonis satu suite beku, isolasi fixture

Suite salinan audit58 teradaptasi (`regresi-a59/`, 63 berkas,
manifest `suite-manifest.sha256` sha256
`bdf02ddb5f8b6f0f383a14ee2e2fd9d203637484a3e76c17413fbd0fbefbb1d5`;
assertion tidak diubah, hanya label/path run dan pin SHA_MATCH
deV2 diperbarui ke kandidat final pekerja A/B `79fcfe65…`).
Kandidat terpin: warganet match `4ed0e18e…` apply `ecd31564…`;
deV2 match `79fcfe65…` apply `115790f9…`. Hash awal run final
sama pin, lock bebas, tidak ada job container, fence/intent
bersih sesudahnya, per-row nonfixture `PER-ROW-IDENTIK`,
antrean akhir warganet effect 0/alert 38, deV2 effect 0/alert 42
(pending 0), smoke root 302, notify GET 405, fence web 403,
flush langsung container utama `FENCE-REFUSED` kedua billing.

Run final satu suite penuh per billing, berurutan, tanpa rerun
sebagian:

| Billing | Waktu WIB | Rincian | Hasil persis |
|---|---|---|---|
| warganet | 07:15:12–07:21:07 | d20 179, cross 97, x4c 132, mt 82, manual-a41 62, manual-a42 43, containment 44 | **639 PASS / 0 FAIL** |
| deV2 | 07:27:27–07:34:21 | d20 170, x4c 108, mt 100, manual-a41 70, manual-a42 11, containment 44 | **503 PASS / 0 FAIL** |

Run antara diklasifikasi jujur (log dipertahankan):

- Warganet 06:59–07:06 (paralel pekerja A/B): 639/0 juga, tetapi
  kandidat berkas lain bergerak selama run; digantikan run final
  sesudah A/B selesai agar satu suite beku terhadap kandidat final.
- deV2 07:07: d20/x4c abort `SHA-TIDAK-COCOK` rc=4, 0 assertion
  (pin basi: `qris_match.php` berubah `3bd122b4…` → `79fcfe65…`
  oleh merge paralel A/B di tengah pekerjaan); suite lain
  225 PASS/0 FAIL. Bukan FAIL assertion, tetapi run itu **tidak**
  mencapai 503 dan tidak dihitung sebagai hasil final.
- deV2 07:21: d20 170/0, x4c 108/0, mt 100/0 (cleanup bersih,
  918 utuh), lalu run terputus sebelum manual-a41 karena layanan
  VM restart memutus pipe SSH. Digantikan run final detached
  (nohup di host) 07:27–07:34 di atas.

## 5. D34 / D35 / D17 / notify E2E

- **D34 unit PASS**: Android unit test laptopgrt2 user warganet,
  direktori terisolasi `paylist-a53-test`, hash source sama persis
  audit53/58 (`EvidenceHold.kt 8650c7a8…` dst.):
  **tests=43 skipped=0 failures=0 errors=0**, BUILD SUCCESSFUL
  2m51s. Perangkat terdeteksi adb read-only (1 device), tetapi
  **APK uji tidak dipasang tanpa izin; uji perangkat/UI NOT RUN**.
- **D35 negatif PASS kedua billing** (fungsi asli, antrean utuh
  persis hash awal=akhir): warganet `enabled=0`, enqueue
  `paylist_ambiguous_alert` fixture tidak mengubah antrean
  38 (failed 6, cancelled 32), flush `disabled=1 sent=0`,
  config+918 utuh — **3/3 PASS**. deV2 `enabled=1` pending 0,
  enqueue `qris_ambiguous_alert` NO-OP, flush langsung ditolak
  `FENCE-REFUSED`, antrean 42 (sent 6, cancelled 24, failed 12)
  utuh — **3/3 PASS**. Tidak ada cron alert_worker di cron.d wg.
- **D17 response-loss: NOT RUN / terbuka** (keputusan owner
  menunda; tidak ada fixture response-loss dijalankan).
- **Notify terautentikasi E2E: NOT RUN / terbuka.** Negatif
  terukur kedua billing: GET 405 `method_not_allowed`,
  POST `{}` tanpa secret 401 `unauthorized`, root 302. Jalur
  manual terautentikasi sesi PASS di dalam suite mt/manual di
  atas, tetapi login HTTP kredensial pengguna uji + notify
  ber-secret tidak dijalankan: tidak ada kredensial/secret uji
  tersedia untuk pekerja ini dan secret tidak boleh ditebak.

## 6. Residual / NOT RUN / keputusan owner

- Status **PARTIAL / RELEASE HOLD**; tidak ada temuan dinyatakan
  CLOSED. FAIL yang dipertahankan: identitas HTTP sink live
  (kosong), rollback naif 576/720, run antara pin-basi/terputus
  di atas.
- NOT RUN: migrasi network 172.30.0.0/24, restart daemon desain
  baru, eksekusi prearm, endpoint identitas sink live, D34
  perangkat/UI, D17, notify/login terautentikasi E2E,
  containment B produksi, merge/pilot/capture/deploy produksi.
- Keputusan owner: otorisasi migrasi network staging + admisi
  identitas + uji restart terpisah; pemasangan endpoint identitas
  sink; izin pasang APK uji untuk D34 device/UI; kredensial uji
  untuk notify E2E; GO/NO-GO.
