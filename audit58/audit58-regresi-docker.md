# Audit58 Pekerja C — Regresi MT + desain Docker + rekonsiliasi notify/egress (staging/simulasi saja)

**Tanggal:** 15 Desember 2026, ±05:40–06:32 WIB. **Status: PARTIAL /
RELEASE HOLD.** Acuan audit independen
`a07-merge/review-7716184073.txt`. Staging saja: deV2 stbjkt
(`deV2` :4600) dan warganet laptopgrt2 (`warganet-staging` :3110),
berurutan, SSH cloudflared kunci `muse_bridge`,
`UserKnownHostsFile` eksplisit, stdin `/dev/null`, skrip berkas.
Tanpa produksi, restart daemon, mutasi network, replay, kirim live,
atau secret. Containment B tertulis terpisah di
`audit58-containment-b.md`, menunggu otorisasi owner. Log
918/919/920 kedua billing lestari `logged`, `applied_at` NULL,
amount NULL, hash agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
di awal dan akhir setiap run penuh. Alat + log:
`audit58-c-work/` (skrip, `regresi-a58/` salinan suite, `logs/`).

## 1. MT deV2 95/5 audit57 — reproduksi persis + akar terbukti

**Akar: fake MikroTik idle-stop 60 detik.** `a34-fake-mt.php`
berhenti bila klien terakhir putus >60 dtk tanpa koneksi baru.
Fase t7 (watchdog) tidak menyentuh MikroTik sama sekali, jadi jeda
koneksi MT terakhir t6b ke flush t8 menentukan hidup/mati fake:

| Run | Flush MT terakhir sebelum t7 | Flush t8 | Jeda | Hasil t8 |
|---|---|---|---|---|
| audit57 run-1 | 15:02:42 UTC (t6b, sent=1) | 15:03:44 UTC | **62 dtk** | sent=0, requeued=5 |
| audit57 rerun | 15:11:37 UTC (t6b, sent=1) | 15:12:29 UTC | 52 dtk | sent=2 |
| audit58 reproduksi | 22:44:08 UTC (t6b, sent=1) | 22:46:03 UTC | jeda suntik 65 dtk sebelum t8 | sent=0, requeued=5 |

Reproduksi terkendali audit58 (salinan drive audit57 + `sleep 65`
sebelum t8-prep, assertion tidak diubah, intent cron ditahan
seperti run audit57): **95 PASS / 5 FAIL persis**, FAIL yang sama
persis (`cap router: putaran 2 baris kedua ikut terkirim`, `baris
B3 terkirim sesudah kunci lepas`, `outbox manual MT sent sesudah
flush`, `provisioning manual active`, `profil fake kembali
A34-Profile`), dan probe sesudah jeda mencetak `FAKE-DOWN`.
Sesudah fake mati, semua flush MT t8–t11 requeue/skip dengan
backoff, sehingga kelima assertion `sent/active` jatuh berurutan.
Ini cacat harness (umur fake), bukan kandidat: tidak ada FAIL
settlement/temporal, dan perilaku produk saat router tak terjangkau
adalah requeue fail-closed yang benar.

**Perbaikan harness di salinan suite audit58** (asli audit57 tidak
diubah): sebelum t8-prep, drive memeriksa fake dan menyalakannya
ulang bila idle-stop (state file persisten); assertion tidak
diubah. Usulan permanen untuk suite kanonis: naikkan idle-stop
fake ke ≥300 dtk atau keepalive berkala, plus cek `FAKE-UP`
sebelum setiap fase MT.

## 2. Full frozen run kandidat audit58

Kandidat staging berubah dari freeze audit57 oleh pekerja A/B
audit58 (temporal/callback + D36/fence). Pin SHA suite diperbarui
ke kandidat kini di salinan `regresi-a58/` (warganet match
`4ed0e18e…`, apply `ecd31564…`; deV2 match `3bd122b4…`, apply
`115790f9…` tetap), sama seperti audit57 memperbarui pin. Hash
awal = akhir run, lock bebas dan tidak ada job container sebelum
tiap run penuh; fence/intent bersih sesudahnya.

Klasifikasi run antara (dipertahankan apa adanya):

- Run wg pertama dengan suite audit57: d20/cross/x4c abort
  `SHA-TIDAK-COCOK` rc=4 (pin basi, 0 assertion), mt 82/0,
  manual 62/0 + 43/0, containment 44/0; klaim spent nonfixture
  bergerak 45→46 selama run oleh pekerjaan paralel.
- Run wg kandidat audit58 pertama: **427 PASS / 49 FAIL** —
  kaskade satu sebab: cleanup fixture menghapus
  `paylist_allocation_generations`, kini ledger append-only
  (fence pekerja B) melempar `mysqli_sql_exception` tak tertangkap
  di `delFixture`/`mkFixture`, sehingga fixture/klaim sisa
  mencemari suite berikutnya. Bukan cacat kandidat; perilaku
  append-only adalah yang disengaja.
- Adaptasi fixture salinan suite (assertion tidak diubah):
  (a) 35 DELETE generasi fixture dibungkus try/catch — baris
  append-only dibiarkan; (b) fixture conc-B: `notif_time` C23
  2026-12-11 09:00:01 → 2026-12-07 09:00:01 karena kini
  `notif_time` wajib ≤ `received_at` (fallback `received_at`
  dihapus pekerja A; fixture lama menaruh event 7 jam sesudah
  `received_at`); (c) update waktu kandidat audit56
  (`payment.waktu -101 jam` wg, `proforma.tanggal_terbit -5 hari`
  deV2) dihapus karena waktu fixture 2026-11-01 sudah sebelum
  event dan update itu kini membuat kandidat postdates-event.
- Run wg kedua: 623 PASS / 16 FAIL (sisa klaim fixture run
  pertama + conc-B); run ketiga: 638 PASS / 1 FAIL (conc-B saja),
  rerun d20 sesudah adaptasi (c): **179/0**.
- Run deV2 penuh: 502 PASS / 1 FAIL (conc-B saja), rerun d20
  sesudah adaptasi (c) deV2: **170/0**.

Hasil final (gabungan run penuh + rerun d20, dinyatakan terbuka,
bukan satu run tunggal):

| Billing | Suite | Hasil persis |
|---|---|---|
| warganet | d20 / cross / x4c / mt / manual-a41 / manual-a42 / containment | 179/0, 97/0, 132/0, 82/0, 62/0, 43/0, 44/0 → **639 PASS / 0 FAIL** (06:10–06:15 WIB + rerun d20) |
| deV2 | d20 / x4c / mt / manual-a41 / manual-a42 / containment | 170/0, 108/0, 100/0, 70/0, 11/0, 44/0 → **503 PASS / 0 FAIL** (06:22–06:28 WIB + rerun d20) |

Smoke kedua staging: root 302, notify GET 405, fence web 403,
flush langsung container utama ditolak `FENCE-REFUSED`; antrean
akhir warganet effect 0/alert 38, deV2 effect 0/alert 42;
per-row nonfixture identik awal–akhir run final kedua billing
(`PER-ROW-IDENTIK`); tidak ada sisa job container.

### D34 / D35 / D17 / E2E

- **D34 PASS**: unit test Android di laptopgrt2 sebagai user
  warganet, direktori terisolasi `paylist-a53-test`, hash source
  sama persis audit53 (`EvidenceHold.kt 8650c7a8…` dst.):
  **tests=43 skipped=0 failures=0 errors=0**, BUILD SUCCESSFUL.
  Uji perangkat/UI Android tetap NOT RUN (seperti audit53).
- **D35 PASS (read-only)**: `paylist_alert_config.enabled=0`,
  antrean alert warganet 38 utuh (failed 6, cancelled 32, pending
  0), guard `paylist_alert_flush` NO-OP `disabled=1` hadir di kode
  live. Enqueue fixture ulang tidak dijalankan (read-only cukup
  membuktikan keadaan; fixture audit53 sudah membuktikan jalur).
- **D17 response-loss: NOT RUN** (dinyatakan; keputusan owner
  menunda, fixture dipertahankan).
- **E2E terautentikasi**: jalur manual terautentikasi sesi
  (`finance/in.php` deV2, `finance/manual_in.php` warganet, sesi
  operator + CSRF fixture) PASS di dalam suite mt/manual kedua
  billing di atas; probe HTTP notify tanpa secret §4. E2E login
  HTTP dengan kredensial pengguna uji dan notify ber-secret:
  **NOT RUN** — tidak ada kredensial/secret uji yang tersedia
  untuk pekerja ini dan secret tidak boleh ditebak/dibypass.

## 3. Desain network staging + admisi identitas (simulasi, tanpa mutasi)

### Inventaris tabrakan terukur stbjkt (15 Des 06:30 WIB, read-only)

Network Docker: `bridge` 172.17.0.0/16, `docker_gwbridge`
172.18.0.0/16, `html_default` 172.20.0.0/16 (campuran produksi
v2New/iqra/rt12/shnetNew + staging deV2/db-iso/sink),
`wa-netter_default` 172.22.0.0/16, `ingress` 10.0.0.0/24.
Route host lain: LAN 192.168.11.0/24, ZeroTier 10.241.0.0/16 +
10.0.1.0/24 + 192.168.1/5/6/18.0/24 via ZeroTier. Endpoint
`html_default` kini: rt12 .2, deV2 .4 (pin compose), db-iso .5
(runtime, **tidak terpin IPAM**), shnetNew .6, v2New .7, iqra .8,
sink .250 (pin). Restart policy: produksi `always`, db-iso/sink
`unless-stopped`, deV2 `no` (admisi manual). `daemon.json` tanpa
`live-restore` dan tanpa `default-address-pools`.

### Simulasi urutan restart arbitrer (`sim-restart-order.py`)

Model alokasi dinamis IP bebas terendah, semua permutasi urutan
start container `html_default`:

| Desain | Urutan diuji | Produksi kena IP egress .4 | db-iso bukan .5 (admisi menolak) |
|---|---|---|---|
| Sekarang, pin deV2 ter-reservasi | 720 | 0 | **576 (80%)** |
| Sekarang, reservasi lepas saat daemon restart (deV2 `restart=no` belum start; insiden 15 Des) | 720 | **576 (80%)** | **576 (80%)** |
| Usulan: subnet khusus + IP statis semua endpoint staging | 5040 | **0** | **0** |

Artinya desain sekarang bukan sial sekali: mayoritas urutan
restart mengulang insiden 15 Des (produksi mengambil .4 dan kena
firewall egress staging, atau admisi menolak karena db-iso
bergeser). Pin sebagian tidak cukup karena reservasi endpoint
yang belum start lepas dan db-iso tidak terpin.

### Desain usulan (eksekusi menunggu otorisasi owner terpisah)

1. **Network staging khusus** `paylist-staging` subnet
   **172.30.0.0/24**, gateway 172.30.0.1 — terverifikasi simulasi
   nonoverlap terhadap seluruh inventaris di atas. Produksi tetap
   di `html_default`; tidak ada lagi pool IP bersama
   produksi/staging, jadi restart daemon tidak bisa memberi IP
   staging ke produksi atau sebaliknya.
2. **IPAM statis semua endpoint staging** di subnet baru, oktet
   terakhir dipertahankan agar aturan mudah diaudit: deV2
   172.30.0.4, deV2-db-iso 172.30.0.5, staging-sink 172.30.0.250.
   Reservasi statis hanya sesudah inventaris ini; tidak ada
   endpoint staging dinamis.
3. **Firewall egress** dipindah sumbernya ke 172.30.0.4/32 dengan
   isi rantai yang sama persis (allow DB .5:3306 + host
   172.30.0.1:3307, sink .250 tcp 80/443/465/587/53 + udp 53,
   balasan sport 80 terbatas, LOG+REJECT sisanya), prefix kontigu
   diverifikasi skrip check yang sama. Aturan lama 172.20.0.4
   dicabut hanya sesudah deV2 pindah dan terverifikasi, agar tidak
   ada jendela tanpa deny.
4. **Admisi identitas** sebelum start deV2 (fail-closed, pola
   audit50/51 dipertahankan dan diperluas): container ID terpin,
   network ID `paylist-staging` terpin, IP terkonfigurasi persis
   172.30.0.4, label compose project/service persis, db-iso ID +
   IP 172.30.0.5 persis, sink ID + IP .250 persis, aturan egress
   persis + marker segar terikat ID. Penyimpangan apa pun =
   deV2 tidak diterima/di-pause, produksi tidak disentuh.
   Pengganti container/network baru wajib pin ulang oleh operator
   bernama, bukan diterima otomatis.
5. **Urutan restart**: prearm deny sebelum dockerd (drop-in yang
   ada), produksi kembali sendiri di subnetnya, staging hanya
   lewat admisi sesudah egress terverifikasi. Simulasi di atas
   membuktikan urutan arbitrer aman pada desain ini; uji restart
   daemon sungguhan tetap **NOT RUN** dan butuh perintah owner
   eksplisit terpisah.
6. **Migrasi**: buat network + compose staging baru di jendela
   pemeliharaan, pindahkan db-iso/sink/deV2 berurutan dengan
   backup `.bak` compose di luar webroot, smoke produksi
   (v2New/iqra/rt12/wa-netter) sebelum dan sesudah, verifikasi
   egress negatif + sink positif §5, rollback = compose lama +
   aturan lama yang belum dicabut. Tidak ada langkah migrasi yang
   dijalankan pekerjaan ini.

Residual desain: subnet /24 membatasi 253 endpoint (cukup);
gateway host 172.30.0.1 menjadi jalur DB host yang sama seperti
sekarang; label/ID pin harus diperbarui saat recreate sah.

## 4. Rekonsiliasi notify 400 vs 401 — sebab terbukti

Urutan validasi `notify.php` kedua billing: method (405) → ukuran
body (400 `bad_body`) → **parse JSON (400 `bad_json`)** → secret
(401 `unauthorized`) → type (400 `bad_type`). Jadi bentuk request
menentukan kode, bukan keadaan server:

| Request (tanpa secret, terukur 15 Des 05:41 WIB) | deV2 :4600 | warganet :3110 |
|---|---|---|
| GET | 405 `method_not_allowed` | 405 |
| POST tanpa body / body kosong / bukan JSON | **400 `bad_json`** | **400 `bad_json`** |
| POST `{}` | **401 `unauthorized`** | **401 `unauthorized`** |
| POST `{}` secret salah | 401 | — |
| POST `[]` | 401 | — |

Smoke pasca-restart 15 Des yang mencatat 400 adalah POST tanpa
body JSON; smoke audit50–56 yang mencatat 401 adalah POST `{}`
tanpa secret. Keduanya benar untuk request-nya masing-masing;
tidak ada regresi autentikasi. Preseden tercatat audit31:
body bukan `{}` → 400 JSON tak valid. Rekomendasi: smoke baku
selalu `POST {}` dan catat body-nya, agar 401 membuktikan jalur
auth tercapai.

## 5. Rekonsiliasi aturan egress 15 vs 17 + bukti sink/negatif

Manifest skrip `dev2-egress-firewall.sh` (audit49, terpasang
`/usr/local/sbin/`, check resmi PASS 15 Des 06:30 WIB, marker
segar terikat container ID deV2 + network ID + `rules_sha256`):
rantai `DEV2-EGRESS-FWD` 8 aturan + `DEV2-EGRESS-IN` 4 aturan +
3 lompatan (FORWARD, DOCKER-USER, INPUT) = **15 aturan bertanda
`dev2-egress-a49`**. Angka **17** audit52 adalah hitungan
case-insensitive `grep -ci dev2-egress` atas `iptables -S`, yang
ikut menghitung 2 baris deklarasi rantai `-N DEV2-EGRESS-FWD/IN`.
Terukur live: bertanda persis 15, case-insensitive 17, baris
rantai FWD 9 (1 deklarasi + 8), IN 5 (1 + 4). Tidak ada aturan
hilang/bertambah; yang beda hanya cara menghitung. Angka baku
berikutnya: 15 aturan bertanda.

Bukti egress dari dalam deV2 (15 Des 06:31 WIB):

- **Negatif**: 1.1.1.1:443, 172.20.0.7:80 (v2New produksi),
  172.20.0.1:3400 (gateway WA), 192.168.11.1:80 semua tertutup
  (REJECT, connection refused seketika).
- **Positif sink**: TCP 172.20.0.250:80/443/465/587/53 OPEN dari
  host dan deV2; DNS ke sink dari deV2: `api.fonnte.com` rcode=0
  ancount=1 (nama ter-pin dijawab sink), nama tak diizinkan
  rcode=3; log sink mencatat sumber persis `dari=172.20.0.4`
  untuk kedua query — identitas sumber staging terbukti di sink,
  bukan hanya curl 000. HTTP ke sink membalas kosong (sink
  memang menutup + mencatat, bukan server HTTP); itu sebabnya
  curl sink 000 pada delta audit57 bukan bukti kegagalan egress.
- **Positif DB**: 172.20.0.5:3306 dan 172.20.0.1:3307 OPEN dari
  deV2; DNS pin ExtraHosts 15 nama ke 172.20.0.250 terverifikasi.

Usulan penguatan sink (desain, belum dieksekusi): endpoint
identitas terautentikasi di sink (token bersama staging-only,
respons JSON berisi nama sink + waktu + sumber) agar bukti
positif berikutnya adalah HTTP 200 terverifikasi, bukan hanya
TCP OPEN + log DNS. Token tidak dicatat di bukti.

## 6. Residual / NOT RUN / keputusan owner

- Status tetap **PARTIAL / RELEASE HOLD**; tidak ada temuan
  dinyatakan CLOSED oleh pekerja ini.
- NOT RUN: D17 response-loss, E2E login HTTP + notify ber-secret,
  uji restart daemon desain baru, migrasi network staging,
  containment B produksi, merge/pilot/capture/deploy produksi.
- Keputusan owner yang ditunggu: containment B per billing
  (`audit58-containment-b.md`), desain/migrasi network staging
  §3, beban operator karantina temporal (pekerja A), aktivasi
  fence min=2 (pekerja B), GO/NO-GO.
- Suite kanonis perlu adaptasi fixture audit58 di atas +
  perbaikan umur fake MT agar regresi berikutnya tidak mengulang
  kaskade cleanup; salinan teradaptasi ada di
  `audit58-c-work/regresi-a58/`, asli audit57 tidak diubah.
