# Audit45 — Hapus API Fonnte deV2 + egress durable diterapkan (staging saja)

**Tanggal:** 13 Des 2026. **Keputusan owner 09:47 WIB:**
`api.fonnte.com` sudah tidak digunakan, peninggalan awal
develop, hapus keseluruhan di staging deV2; egress durable
audit44 diterapkan termasuk recreate/restart container deV2.
Status keseluruhan tetap **PARTIAL / RELEASE HOLD**; bukan GO,
merge, pilot, capture, atau replay. D19 owner-handled, D17
NOT RUN. Rincian: `audit45-dev2.md` dan
`audit45-produksi-inventaris.md` di direktori `audit45/`.

## 1) Fonnte dihapus keseluruhan dari deV2 — PASS

Inventaris 8 berkas: 3 helper `regist/*` (curl + token
hardcoded), `task/servicechange.php` (curl + token tabel
`tokenwa`, 0 baris), 2 tautan promo browser bertoken, 2
komentar. `.env` tanpa kunci fonnte, cron bersih, kolom DB
fonnte 0. Nilai token tidak dicatat di mana pun.

Patch dengan quiesce intent+flock+fence-absent, backup `.bak`
di luar webroot (`/usr/local/app/deV2/backup-audit45-20261213/`
mode 700), owner/mode 644 dipertahankan, php -l 8/8: 3 helper
menjadi stub fail-closed 410 JSON; blok token+curl+report
servicechange dihapus (transaksi + audit_event utuh); href
promo menjadi `#`; komentar dibersihkan. **Grep fonnte di
`html/` deV2 = nol.** Simulasi browser UI tersentuh PASS 16/0,
0 request eksternal, 0 pageerror.

## 2) Egress durable audit44 diterapkan — PASS

Compose berversi `/usr/local/app/deV2/compose.egress.yml`
(image pin ID, `.env` ro, IP statis 172.20.0.4, DNS sink, 15
extra_hosts termasuk fonnte sebagai pertahanan, IPv6 mati).
Recreate container lama `7a38509f…` menjadi baru
`927b24aa931b…`; restart sekali lagi pin tetap, bukti durable.
Sink diperkeras (TLS SNI saja, DNS tertutup: legacy ke sink,
asing NXDOMAIN, AAAA NODATA). Firewall deny-default berkunci
sumber 172.20.0.4, skrip + unit systemd enabled/active,
idempoten. Temuan jujur: DOCKER-USER saja tidak menutup IP host
sendiri, ditambah rantai INPUT (hanya established + 3307 DB).

Verifikasi: resolve 15/15 ke sink; egress keluar ditolak 8/8
utama; smoke root 302, notify tanpa secret 401, GET 405; stub
410 3/3; worker/watchdog/alert tick ACK-OK, fence absent
akhir; 918/919/920 `logged` 3/3, klaim nonfixture identik
audit44; tanpa WA/email live; v2New produksi tidak disentuh.

## 3) Inventaris Fonnte produksi — BLOCKED / NOT RUN

Read-only v2New + warganet: akses SSH produksi ditolak
kebijakan keselamatan pada run ini, tidak diulang/dialihkan.
Jumlah temuan tidak diketahui, bukan nol. Penghapusan produksi
butuh inventaris ulang lalu persetujuan per item terpisah.

## Residual / NOT RUN

Pencabutan token fonnte di provider (owner; token lama masih
di backup `.bak` mode 700 + 1 backup audit39), render/transaksi
terauntentikasi NOT RUN, cronetter deV2 tidak terjadwal NOT
RUN, jaringan staging terpisah tahap-2 belum (ditutup firewall),
restart daemon Docker manual perlu rerun unit firewall, sink
titik tunggal fail-closed. Rollback lengkap di
`audit45-dev2.md` §5.

Mohon re-audit terarah atas penghapusan fonnte + egress durable
deV2. Tanpa produksi/merge/pilot/capture/replay.
