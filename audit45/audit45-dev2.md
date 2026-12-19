# Audit45 — Hapus API Fonnte deV2 + egress durable audit44 diterapkan (staging saja)

**Tanggal:** 13 Des 2026 ±09:47–09:57 WIB. **Keputusan owner
09:47 WIB:** `api.fonnte.com` sudah tidak digunakan, peninggalan
awal develop, hapus keseluruhan di staging deV2; egress durable
audit44 diterapkan termasuk recreate/restart container deV2.
**Lingkup:** STAGING deV2 saja (stbjkt, container `deV2` :4600,
DB terisolasi `deV2-db-iso`). Tanpa produksi, merge, pilot,
capture, replay antrean lama, WA/email live. Status keseluruhan
tetap **PARTIAL / RELEASE HOLD**; berkas ini bukan GO.

Bukti/source untuk publish: `audit45-staging/` (19 berkas +
`MANIFEST.tsv` SHA `15f9b790…`): source terpatch, konfigurasi
host persis, log instalasi/verifikasi/UI/per-row. Nilai token
tidak dicatat di mana pun dalam bukti.

## Hasil ringkas

| Item | Hasil |
|---|---|
| Referensi fonnte di `html/` deV2 | **PASS nol** (grep -ri, sesudah patch) |
| Helper/panggilan fonnte | **PASS dihapus**; 3 URL lama = stub fail-closed 410 |
| Compose berversi + recreate deV2 | **PASS** container baru `927b24aa931b…` |
| ExtraHosts 15 destinasi legacy → sink | **PASS 15/15** resolve `172.20.0.250` |
| DNS sink tertutup + IPv6 mati | **PASS** (NXDOMAIN nama asing, AAAA kosong) |
| Deny-default DOCKER-USER + INPUT | **PASS** sesudah perbaikan INPUT (di bawah) |
| Smoke root/notify | **PASS** 302 / 401 tanpa secret, GET 405 |
| Worker/watchdog/alert staging | **PASS** tick ACK-OK ketiganya |
| 918/919/920 + klaim nonfixture | **PASS identik** audit44 |
| UI promo terpatch | **PASS 16/0** simulasi browser lokal |
| WA/email live, produksi | **NOT RUN** (tidak diotorisasi) |

## 1) Inventaris fonnte sebelum patch

Grep seluruh `html/` menemukan **8 berkas**:

| Berkas | Bentuk | Disposisi |
|---|---|---|
| `regist/send_grup.php` | curl POST `/send`, token hardcoded, target+pesan hardcoded | stub 410 |
| `regist/grup_list.php` | curl POST `/get-whatsapp-group`, token hardcoded | stub 410 |
| `regist/grup.php` | curl POST `/fetch-group`, token hardcoded | stub 410 |
| `task/servicechange.php` | curl POST `/send`, token dari tabel `tokenwa`, hasil ditulis ke `report` | blok dihapus |
| `member/index_promonotif.php` | tautan browser `/send?…token=…` di array promo JS | href → `#` |
| `member/index_trafik.php` | sama | href → `#` |
| `wa/import_session.php` | komentar saja | komentar dibersihkan |
| `member/login.php` | komentar "(GOWA, bukan Fonnte)" | komentar dibersihkan |

Tidak ditemukan pemanggil internal ketiga helper `regist/*`
(grep nama berkas di php/js/html). `cust/save.php` yang disebut
audit44 sudah tidak memuat fonnte saat inventaris ini.
`.env` deV2 tidak punya kunci fonnte (kunci yang ada:
DB/INVOICE_DB/RECAPTCHA/TRIPAY/SMTP/WA_BASIC_AUTH; nilai rahasia
tidak dibaca). Tabel `tokenwa` ada tetapi **0 baris**. Kolom/
tabel DB bernama fonnte: 0. Cron host/container tidak memuat
fonnte. Di luar `html/`: satu berkas backup lama
`backup-audit39-20261212/in.php.bak-…` masih menyebut fonnte
(di luar webroot, tidak terlayani; residual di bawah).

Token hardcoded memang ada di 3 helper + 2 tautan promo
(keberadaannya dicatat, nilainya tidak). Karena API dinyatakan
tidak digunakan lagi, token itu wajib dianggap bocor dari kode
staging dan dicabut di sisi provider oleh owner — pencabutan
itu **NOT RUN** di sini (di luar staging).

## 2) Patch yang diterapkan

Jendela quiesce: intent deploy + flock single-writer +
fence-absent terverifikasi sebelum tulisan apa pun. Backup
`.bak` di **luar webroot**:
`/usr/local/app/deV2/backup-audit45-20261213/` (mode 700,
termasuk inspect container lama, sink lama, iptables sebelum).
Owner/mode berkas dipertahankan (tulis in-place; semua 644,
www-data bisa baca). `php -l` bersih 8/8 berkas.

- `regist/send_grup.php`, `grup_list.php`, `grup.php` diganti
  stub fail-closed identik (SHA `c21a62b9…`): HTTP 410 JSON
  `{"status":false,"error":"layanan WA eksternal lama sudah
  dihapus di staging"}`, tanpa curl/token/pengiriman. Antarmuka
  URL lama dipertahankan agar pemanggil tak dikenal gagal
  terlihat, bukan 404 diam-diam.
- `task/servicechange.php` (SHA `aa37c2da…`, +4/−44 baris):
  blok pesan + query `tokenwa` + curl + insert `report`
  dihapus. Transaksi perubahan layanan, commit, `audit_event`,
  dan redirect sukses tetap. Cabang pelanggan-tidak-ditemukan
  tetap melempar exception (rollback).
- `member/index_promonotif.php` (`e23de592…`) dan
  `index_trafik.php` (`1f5bf204…`): masing-masing 1 baris,
  href promo eksternal+token → `#`, teks promo utuh.
- `member/login.php` (`9c56c079…`), `wa/import_session.php`
  (`f160e45e…`, CRLF asli dipertahankan): komentar saja.

SHA sebelum: send_grup `0ed8d194…`, grup_list `351a195b…`,
grup `185aa897…`, servicechange `ce0e50a4…`, promonotif
`2231f11c…`, trafik `9ab1a20b…`, login `8d46b7d1…`,
import_session `dceca22b…` (lengkap di log instalasi).

## 3) Egress durable yang diterapkan

### 3.1 Compose berversi + recreate

`/usr/local/app/deV2/compose.egress.yml` (di luar webroot,
640 root, SHA `ca705c3e…`, salinan persis di
`audit45-staging/host/`), project `dev2-staging`, service
`deV2`: image dipin ke ID lokal
`sha256:5670c236…` (tanpa RepoDigests), restart always,
`4600:80`, `.env` mount **ro**, `html` rw, jaringan eksternal
`html_default` IP statis `172.20.0.4`, `dns: [172.20.0.250]`,
15 extra_hosts ke sink (fonnte tetap di-sink sebagai
pertahanan walau kode sudah bersih, wa, wawarga, smtp.zoho,
tripay+assets, midtrans api/app+sandbox, www.google.com,
web.whatsapp.com, bill.netterhome.net, nominatim, osrm),
sysctl `net.ipv6.conf.all.disable_ipv6=1`.
`docker-compose config -q` OK sebelum container lama dibuang.

Container lama `7a38509fb053…` di-stop+rm, container baru
**`927b24aa931bae79b05d5d46b7274b73d940243f9052a2ab143708cb1eab41bc`**
label compose project `dev2-staging` menunjuk berkas di atas.
Restart sekali lagi sesudahnya: pin/resolusi/smoke tetap —
bukti durable yang hilang di audit44 kini ada.
Catatan: `resolv.conf` container tetap `127.0.0.11` (embedded
DNS Docker) dengan upstream `172.20.0.250` dari `dns:` compose;
`dns_get_record` membuktikan jawaban datang dari sink.

### 3.2 Sink diperkeras

`/root/staging-sink/sink.py` baru (640 root, SHA `7b69ddff…`,
backup lama di direktori backup audit45), container
`staging-sink` di-restart (id sama `8885337261e1…`, IP tetap
`172.20.0.250`). Listener: TLS 443+465 (catat SNI saja, payload
tidak dibaca — log `DATA` lama dihapus), TCP 80 catat+tutup,
TCP 587 banner SMTP palsu lalu tutup, DNS 53 UDP+TCP tertutup:
15 nama legacy → sink, nama internal (`deV2`, `deV2-db-iso`,
`staging-sink`, localhost) → IP masing-masing, AAAA → NODATA,
selain itu NXDOMAIN. Log hanya waktu/asal/port/SNI/nama DNS.

### 3.3 Deny-default firewall (DOCKER-USER + INPUT)

`/usr/local/sbin/dev2-egress-firewall.sh` (750 root, SHA
`a26453da…`) + unit systemd `dev2-egress-firewall.service`
(enabled+active, `After/Requires docker.service`, oneshot).
Aturan berkunci sumber `172.20.0.4/32`, berkomentar
`dev2-egress-a45`, idempoten (terbukti restart unit kedua:
7 aturan DOCKER-USER + 4 INPUT, tanpa duplikat). Job worker
Paylist memakai `--network container:deV2` sehingga ikut
tercakup sumber yang sama.

Izinkan hanya: established/related; DB iso gateway
`172.20.0.1:3307` (sesuai `DB_HOST`, docker-proxy) dan
langsung `172.20.0.5:3306`; sink `172.20.0.250` tcp
80/443/465/587/53 + udp 53. Sisanya LOG terbatas 5/menit +
REJECT icmp-port-unreachable.

**Temuan verifikasi pertama (jujur):** dengan DOCKER-USER saja,
`172.17.0.1:4660` dan `192.168.11.5:7557` masih **terhubung**
— keduanya IP host sendiri, trafiknya masuk rantai INPUT,
bukan FORWARD. Aturan INPUT berkunci sumber sama ditambah
(established + tcp/3307 saja, sisanya log+reject), sesudah itu
semua negatif ditolak. Skrip v1 juga sempat gagal saat
restart unit (penghapusan aturan LOG berkuotip `--log-prefix`
rapuh; allow-rule terhapus, LOG+REJECT tertinggal sehingga
egress tetap tertutup); diperbaiki hapus-per-nomor-urut +
prefix tanpa spasi, lalu idempoten.

## 4) Verifikasi sesudah recreate (hasil aktual)

| Cek | Hasil |
|---|---|
| Resolve 15 host legacy | **PASS 15/15** → `172.20.0.250` |
| `ahostsv6` fonnte/wa | **PASS** kosong; sysctl IPv6 = 1 |
| DNS sink: fonnte / example.com / deV2-db-iso | `172.20.0.250` / NXDOMAIN `[]` / `172.20.0.5` |
| Stub 3 URL regist lama | **PASS 3/3** HTTP 410 JSON fail-closed |
| Smoke root / login / member-login | 302 → login.php / 200 / 200 |
| notify POST tanpa secret / GET | **401** `unauthorized` / 405 |
| HTTPS fonnte/wa/tripay dari container | mendarat sink (SNI tercatat), curl exit 56, http 000 |
| SMTP 587 / 465 ke smtp.zoho.com | banner sink `220 staging-sink` / TCP sink, TLS ditutup |
| Egress ditolak | **PASS 8/8**: 172.17.0.1:4660, 192.168.11.5:7557, 172.20.0.1:4660/3400/22, 192.168.11.1:7128, 172.20.0.2:80 (v2New), 1.1.1.1:443; plus 172.20.0.6:80, 103.52.212.50:443, example.com:443 pada run pertama |
| Counter iptables | LOG+REJECT bertambah di kedua rantai; allow sink/DNS/3307 terpakai |
| Restart container sekali lagi | pin fonnte/wa/smtp/tripay tetap sink, root 302, notify 401, negatif tetap ditolak |
| Worker effect / watchdog / alert | ACK-OK gen 2402 / 2401→2403 / 2408, fence absent akhir; tick alert 09:50 terlewat karena intent deploy (by design), tick 09:55 jalan |
| UI promo (2 berkas) | **PASS 16/0**: node --check blok inline, render file:// Chromium, href `#`, klik tidak keluar, 0 request eksternal, 0 pageerror |
| Unauth promonotif/trafik/servicechange | 302 ke login (guard utuh) |
| Produksi tetangga | v2New/rt12/iqra/shnetNew Up 32 jam, tidak di-restart |

State DB tidak berubah: log 918/919/920 `logged` 3/3
`applied_at` NULL, agregat `c4134a04…` persis; spent claims
73 root per-baris `8bbd1571…` persis audit44, agregat
`6794358c…:73`; quarantine claims 0; effect outbox 0; alert
outbox 42 (pending 0); provisioning 0. Tanpa WA/email live:
satu-satunya koneksi keluar yang dicoba adalah probe sintetis
ke sink dan target negatif di atas, semuanya tertahan.

## 5) Rollback

1. Kode: salin kembali `.bak` dari
   `/usr/local/app/deV2/backup-audit45-20261213/html/…`
   (owner/mode 644 dipertahankan), `php -l` tiap berkas.
   Mengembalikan fonnte berarti mengembalikan token hardcoded —
   jangan dilakukan tanpa keputusan owner baru.
2. Container: `docker-compose -p dev2-staging -f
   /usr/local/app/deV2/compose.egress.yml down`, lalu definisi
   lama ada di `host/deV2-inspect-before.json` pada direktori
   backup (docker run 3 add-host wa/wawarga/smtp, `.env` rw).
3. Firewall: hapus aturan berkomentar `dev2-egress-a45` dari
   DOCKER-USER+INPUT, `systemctl disable --now
   dev2-egress-firewall.service`.
4. Sink: kembalikan `host/sink.py.bak` ke
   `/root/staging-sink/sink.py`, restart `staging-sink`.

## NOT RUN / residual jujur

- Pencabutan token fonnte di provider: **NOT RUN**, owner.
  Token lama masih ada di backup `.bak` audit45 (mode 700, luar
  webroot) dan satu backup audit39 lama — perlu untuk rollback,
  tetapi selama token belum dicabut, backup itu sensitif.
- Render terautentikasi member + transaksi servicechange
  terautentikasi: **NOT RUN** (simulasi UI harness + guard
  unauth + php -l saja; tidak memutasi data staging).
- `cronetter.php` deV2 tidak terjadwal di host (cron host hanya
  worker/watchdog/alert deV2 + cron v2New produksi): **NOT RUN**,
  tidak dijalankan manual karena DB staging bersama jalur
  notifikasi.
- Jaringan khusus staging terpisah dari `html_default`
  (tahap 2 audit44): belum; deV2 masih satu segmen dengan
  v2New, ditutup firewall berkunci sumber, bukan pemisahan
  segmen. Restart daemon Docker manual bisa membuat ulang
  DOCKER-USER — jalankan ulang `systemctl restart
  dev2-egress-firewall.service` sesudahnya (unit jalan saat
  boot). Sink adalah titik tunggal: sink mati = DNS/legacy
  fail-closed terlihat, bukan bocor.
- Produksi/merge/pilot/capture/replay, WA/email/router live,
  D17/response-loss: **NOT RUN**. D19 owner-handled.

Mohon re-audit independen atas penghapusan fonnte + egress
durable ini. Tanpa GO/merge/produksi/pilot/capture sampai
owner memutuskan. Status **PARTIAL / RELEASE HOLD**.
