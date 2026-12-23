# Audit78 (butir 2) — Exporter deny legacy stbjkt siap pasang jendela Warganet malam ini: PASS persiapan, NONAKTIF siang ini, HOLD eksekusi sampai Fase 1

**Tanggal:** 17 Desember 2026 pagi WIB. **Jendela:** Warganet Kamis
17 Des 2026 **22:30–23:30 WIB** (jadwal tugas persiapan ini;
menggantikan jam 02:00–03:00 di audit75–77 untuk butir ini).
**Status: PASS persiapan exporter, bukan RELEASE APPROVED, bukan
izin DDL/port/cron siang ini.** DDL/port produksi tidak dijalankan,
cron produksi tidak diaktifkan, DB produksi tidak dimutasi, akun
RO/kunci HMAC/kunci pull produksi **belum dibuat** (dibuat segar di
dalam jendela sesuai audit75-deny §3 + audit76 ratifikasi).
Bundle siap pasang ter-stage **nonaktif** di stbjkt
`/opt/paylist-prod` dan teruji klon skema legacy 13/0 + harness
20/0. Sisa persis untuk Fase 1 malam ini di §6.

Sumber dibaca: `audit75.md`, `audit76.md`, `audit77.md`,
`audit75-deny.md`, `audit75-checklist.md` (bagian deny),
`audit75-deny/` (exporter `--legacy=1`). Superset EXPIRED legacy
sudah diratifikasi owner (audit76), tanpa mutasi EXPIRED.

## 1) Identitas sumber v2New produksi terpin (read-only 17 Des 06:53–06:58 WIB)

SSH `root@stbjkt.netter.my.id` via cloudflared, kunci
`muse_bridge`, `UserKnownHostsFile` eksplisit. Query produksi
hanya `SELECT` agregat/skema via socket root OS; isi berkas
secret/config tidak dibaca, secret tidak ditampilkan.

| Pin | Nilai live |
|---|---|
| Host | `warganet` (stbjkt, aarch64), disk `/` bebas 2,7G (82%) |
| PHP host | `/usr/bin/php` 7.4.33 + `mysqli`/`mysqlnd` |
| DB sumber | `v2`, `@@hostname=warganet`, `@@server_id=1`, MariaDB `10.5.28-MariaDB-0+deb11u1`, host `0.0.0.0:3306`, socket `/run/mysqld/mysqld.sock`, `skip_name_resolve=OFF` |
| Skema invoice | `proforma` 17 kolom legacy persis audit75 (`id,idtrx,tripayRef,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,biaya_instalasi,addon,diskon,total_tagihan,pajak,status,tanggal_bayar,kode_unik`); kolom baru (`expired_at,code_retired_at,merchant_id_snapshot,retention_deadline_utc`) = 0; tabel paylist/qris hanya `paylist_config,qris_notif_log,qris_statis` (tanpa `paylist_code_tombstone`) |
| Agregat berkode | UNPAID berkode = **7**, PENDING/EXPIRED berkode = **0**, kode 0 = 0 (isi set tidak diterbitkan; count snapshot produksi baru terbukti di jendela, kelas total mod 059–199) |
| Akun deny produksi | belum ada (`paylist_deny%` = 0) — dibuat di jendela |
| Staging berdampingan | `/opt/paylist` root 700 (exporter audit74: bootstrap `e82f72e1…`, cli `49ab76c6…`), cron staging `/etc/cron.d/paylist-deny-refresh` sha256 `da8eff60b02d7f9a…` (menit 37/47 profile v2new), `authorized_keys` 2 baris sha256_16 `8e296475848fd477` (muse-bridge + forced-command staging `paylist-deny-pull-warganet-audit73`). Semua tidak diubah |
| `/opt/paylist-prod` | belum ada sebelum staging bundle ini |

Keputusan jalur koneksi exporter: **php host + socket lokal**,
akun `paylist_deny_ro@localhost` — scope tersempit (tidak bisa
login TCP/jaringan, bukan `@%`/subnet), `GRANT SELECT ON v2.*`
saja. Bukan docker-exec container v2New (IP container tidak
terpin; DB produksi memang MariaDB host, container hanya aplikasi
di `172.20.0.7`).

## 2) Bundle siap pasang `audit78-exporter/` → ter-stage nonaktif `/opt/paylist-prod`

Sumber workspace: `~/workspace/pl28d-work/mvp-p1/audit78-exporter/`.
Ter-stage di stbjkt 17 Des 06:55–06:58 WIB, direktori baru root
700 di luar webroot, hash host = hash workspace persis:

| Berkas | SHA256 | Mode | Peran |
|---|---|---|---|
| `deny_bootstrap.php` | `fbe235bf…504d0bc` (persis audit75) | 700 | `a72_export_snapshot_legacy()` + penjaga skema baru |
| `deny_cli.php` | `4e0c7e5d…ad91b8` (persis audit75) | 700 | `export --legacy=1` tanpa `--alloc` |
| `deny-export-serve.sh` | `9d211d6b…dd6f5` (persis audit75) | 700 | forced-command sumber |
| `deny-export.env.disabled` | `f7da33ab…cab4` | 600 | config sumber pin persis, **nonaktif** |
| `ro-v2new.php.template` | `356d45e3…ca14b25` | 600 | koneksi RO socket, placeholder password |
| `grant-ro-v2new.sql.template` | `92e33d88…abf1` | 600 | `paylist_deny_ro@localhost` SELECT `v2.*` |
| `pasang-exporter-legacy-stbjkt.sh` | `cfbe7d49…dc499` | 700 | pemasang jendela saja (guard, §5) |
| `uji-klon-legacy-stbjkt.sh` | `9dbfd373…bdcf` | 700 | uji klon §4, bisa diulang |
| `deny-refresh-warganet.cron.disabled` | `3f882ad6…9e20ef` | 600 | rujukan cron tujuan menit 7/17, nonaktif |
| `README-audit78.md` | `a7cda9a9…a567` | 600 | pin arah + batas staging/produksi |

`EXPORT_CMD` persis di config nonaktif (label default
`v2new-prod`, tanpa `A72_ALLOW_STAGING_SOURCE`,
`RUN_DIR=/run/paylist-deny-prod` terpisah dari staging,
`JOB_TIMEOUT=120`):

```text
/usr/bin/php /opt/paylist-prod/deny_cli.php export --from=v2new --legacy=1 --ro-config=/opt/paylist-prod/ro-v2new.php --expect-db=v2 --expect-user=paylist_deny_ro@localhost --expect-hostname=warganet --expect-server-id=1 --out="$SNAPSHOT_OUT" --hmac-key-file=/opt/paylist-prod/deny-hmac-warganet.key
```

Bukti nonaktif di host: `deny-export.env`, `ro-v2new.php`, dan
`*.key` **absen**; `deny-export-serve.sh` dengan config produksi
gagal tertutup rc=2 stdout 0 byte ("config tidak ada");
`php -l` kedua berkas PHP host PASS, `bash -n` kedua skrip PASS;
guard pemasang tanpa `A78_JENDELA_WARGANET=1` menolak rc=2 di VM
dan di host. Tidak ada berkas server lama yang ditimpa saat
staging awal (direktori baru). Satu revisi skrip pemasang
(redaksi hash password pada cetakan `SHOW GRANTS`, temuan uji
klon) mengganti berkas ter-stage sesudah backup `.bak` di luar
webroot: `/opt/paylist-prod-backups/audit78-stage-20261217-065750/pasang-exporter-legacy-stbjkt.sh.bak-20261217-065750`
(hash lama `9cdd45a7…`). Cron staging, forced-command staging,
dan DB produksi lestari sesudah staging (verifikasi akhir
06:58 WIB: berkode UNPAID tetap 7, akun deny produksi tetap 0).

## 3) Harness orkestrasi 20/0 — PASS ulang

`bash audit75-deny/harness-a75-deny-refresh.sh audit75-deny`
di VM: **PASS=20 FAIL=0** (dua generasi segar, kegagalan sumber
tanpa impor/bump, snapshot sampah, overlap, `/run` dibuat ulang,
deploy-intent, config longgar/bukan-root ditolak, STALE menyebut
generation committed, redaksi secret, timeout job refresh/serve,
serve stdout murni JSON/gagal kosong/overlap, impor committed
rc2 + timeout sesudah commit = unknown terbukti meta, impor ulang
ditolak CAS).

## 4) Uji klon skema legacy 13/0 — PASS (staging terisolasi, php host persis produksi)

Klon di DB staging terisolasi `deV2-db-iso` stbjkt (MariaDB
11.4.14, hostname `0d16dfd89ef7`, server_id 1, hanya DB `deV2`;
bukan DB produksi `v2`), exporter dari `/opt/paylist-prod`,
php host 7.4.33. Fixture sintetis `a78_legacy_clone.proforma`
17 kolom legacy + 11 baris + RO `a78_deny_ro@172.20.0.1`
(scope host pengekspor persis jalur TCP klon; produksi memakai
socket `@localhost` yang lebih sempit). Skrip:
`audit78-exporter/uji-klon-legacy-stbjkt.sh` (jalankan sebagai
berkas, bukan stdin). Hasil 17 Des 06:57 WIB **PASS=13 FAIL=0**:

- Ekspor legacy: `count=6 digest12=5c15cb3472ae hmac=1`, totals
  persis `[100059,100089,100100,100101,100102,100103]` —
  UNPAID + PENDING + EXPIRED berkode (superset) + kode 0 +
  fallback `total_tagihan=0` + batas mod 59 masuk; PAID, kode
  NULL, mod 58, mod 200, mod 289 keluar. Rumus total matcher
  `ceil(base)+ceil(ceil(base)*0,007)+kode_unik`, kelas 059–199.
- HMAC sah, tamper total ditolak; `UPDATE` sebagai RO ditolak
  server; `SHOW GRANTS` RO persis 2 baris (USAGE + SELECT satu
  DB klon).
- Exporter penuh atas klon legacy **GAGAL rc=2** fungsi
  eligibilitas tidak termuat, tanpa snapshot (reproduksi FAIL
  pra-migrasi audit75).
- `deny-export-serve.sh` simulasi forced-command lokal: stdout
  murni JSON count=6 digest persis + HMAC, log ke stderr.
- Penjaga transisi: sesudah kolom `merchant_id_snapshot`
  ditambah ke klon, ekspor legacy **GAGAL rc=2** "skema baru
  terdeteksi", tanpa snapshot.
- Cleanup terverifikasi: DB/user/berkas fixture hilang
  (`fixture_a78_sisa=0`), produksi tetap nonaktif.

Batas uji klon jujur: server klon MariaDB 11.4 (produksi
10.5.28) dan jalur TCP scope IP (produksi socket `@localhost`);
logika exporter/identitas/grant/HMAC/serve terbukti, identitas +
grant + ekspor produksi asli baru terbukti di jendela oleh skrip
pemasang (uji ekspor lokal termasuk di dalamnya). Ekspor legacy
terhadap produksi asli, pembuatan akun/kunci produksi, dan impor
ke deny Warganet **NOT RUN** siang ini disengaja.

## 5) Skrip pemasang jendela — apa yang ia lakukan/tidak lakukan

`pasang-exporter-legacy-stbjkt.sh` menolak jalan tanpa
`A78_JENDELA_WARGANET=1` + argumen berkas kunci publik pull
tujuan (comment wajib `paylist-deny-pull-warganet-prod`,
ssh-ed25519, fingerprint dicetak). Di jendela ia fail-closed:
verifikasi hostname/hash audit75/php/identitas DB/skema legacy
persis pin §1 (satu beda = STOP) → kunci HMAC
`deny-hmac-warganet.key` dibuat acak di host bila belum ada
(600, hanya sha256_12 dicetak untuk dicocokkan sisi tujuan; bila
sudah ada dari tujuan, diverifikasi tidak diganti) → akun
`paylist_deny_ro@localhost` + grant SELECT `v2.*` + `SHOW GRANTS`
persis 2 baris teredaksi + `ro-v2new.php` 600 (password acak di
host, tidak dicetak; state tak konsisten = STOP) →
`deny-export.env` aktif 600 dari `.disabled` (backup `.bak` luar
webroot bila menimpa) → baris
`restrict,command="DENY_EXPORT_CONFIG=/opt/paylist-prod/deny-export.env /opt/paylist-prod/deny-export-serve.sh"`
ditambah ke `authorized_keys` sesudah backup `.bak` di
`/opt/paylist-prod-backups/audit78-<ts>/` (baris staging audit73
tidak diubah) → uji ekspor lokal segar (source `v2new-prod`,
count/digest12/epoch dicetak, snapshot uji dihapus). **Tanpa
cron sumber, tanpa DDL, tanpa menyentuh staging.** Rollback
tertulis di header skrip.

## 6) Sisa persis Fase 1 malam ini (22:30–23:30 WIB) — urutan + gerbang

Prasyarat urutan: exporter dipasang **sesudah** DDL Warganet +
bootstrap deny Warganet siap dan **sebelum** alokator Warganet
diaktifkan (audit75-deny §3). Bila gerbang DDL/bootstrap Warganet
abort, pemasangan exporter ini ikut ditahan dan alokator tetap
fail-closed. Satu FAIL di bawah = berhenti di titik aman, jangan
aktifkan cron tujuan/alokator, jangan retry buta.

1. **Tujuan laptopgrt — kunci pull arah-warganet segar:**
   buat pasangan kunci baru di `/opt/paylist-prod/deny-pull-warganet.key`
   (600, comment `paylist-deny-pull-warganet-prod`); privat tidak
   meninggalkan laptopgrt. Salin `.pub` ke stbjkt
   `/root/deny-pull-warganet.key.pub`, catat fingerprint kedua
   sisi harus sama.
2. **Sumber stbjkt — jalankan pemasang:**
   `A78_JENDELA_WARGANET=1 bash /opt/paylist-prod/pasang-exporter-legacy-stbjkt.sh /root/deny-pull-warganet.key.pub`
   Lulus hanya bila berakhir `SELESAI pemasangan exporter legacy
   stbjkt PASS` dengan grant persis 2 baris, HMAC sha256_12,
   fingerprint pull, dan snapshot uji `source=v2new-prod` +
   count/digest12/epoch tercatat. Beda identitas/skema/grant =
   STOP, eskalasi, jangan longgarkan pin.
3. **HMAC arah-warganet ke tujuan:** salin
   `/opt/paylist-prod/deny-hmac-warganet.key` stbjkt →
   laptopgrt path sama byte-identik lewat jalur SSH terverifikasi
   host-key (fingerprint ED25519 stbjkt tercatat
   `SHA256:OXY+HAqEtXZrDw0L52geTRH80yio+dvBYWpmsX8yJOI`, verifikasi
   live sebelum percaya), mode 600 kedua sisi, sha256_12 tujuan =
   sha256_12 langkah 2. Kunci staging/arah-v2new dilarang dipakai.
4. **Tujuan laptopgrt — config refresh produksi:** profile
   `warganet`, `SOURCE_SSH_USER=root`, kunci pull langkah 1,
   `known_hosts` terpin stbjkt (transport LAN/tunnel dipin dari
   state live malam ini — belum dipin butir ini), `IMPORT_CMD`
   refresh profile warganet dengan
   `--hmac-key-file=/opt/paylist-prod/deny-hmac-warganet.key`,
   tanpa label `*-staging`/`A72_ALLOW_STAGING_SOURCE`. Verifikasi
   tidak ada config/kunci staging di jalur produksi tujuan.
5. **Dua generasi segar manual dari meta DB:** baca
   `paylist_legacy_deny_meta` + status sebelum/sesudah tiap
   refresh manual; lulus hanya generation naik tepat 1 tiap run,
   `source_epoch` = epoch snapshot dan naik, count/digest meta =
   snapshot langkah 2/refresh, status FRESH. Exit ambigu =
   unknown: baca meta dulu, jangan impor ulang berkas sama.
6. **Kegagalan sumber fail-closed:** satu refresh manual dengan
   salinan config uji (kunci pull salah/host tak terjangkau)
   wajib exit nonzero `stage=transport`/impor gagal tanpa
   generation naik dan tanpa bump epoch; config produksi tidak
   diubah untuk uji ini.
7. **Cron tujuan saja:** sesudah 5+6 PASS, pasang blok menit
   7 `*/6` + menit 17 status dari
   `deny-refresh-warganet.cron.disabled` ke cron laptopgrt
   (backup `.bak` di luar webroot/cron.d sebelum mengubah berkas
   cron lama). Sumber stbjkt tetap tanpa cron. **Tick pertama
   00:07 WIB 18 Des** = pending closure: verifikasi meta
   generation +1, epoch naik, FRESH, rc=0; gagal = insiden
   freshness sebelum umur sumber 24 jam.
8. **Lestari + catat:** containment ON, checkout OFF, min=1,
   918/919/920, staging deV2 stbjkt tetap hidup berdampingan
   (jangan diparkir fase ini; parkir staging + ganti
   legacy→exporter penuh + resiprokal = jendela v2New, penjaga
   legacy membuat kelalaian gagal tertutup). Catat jam, count/
   digest/epoch dua generasi, fingerprint pull, sha256_12 HMAC,
   grant RO, backup `.bak`, jadwal tick pertama.

Residual: transport SSH tujuan→sumber (LAN vs tunnel +
known_hosts) belum dipin butir ini; skrip pemasang belum pernah
jalan terhadap produksi (by design, gerbang jendela); regresi
suite penuh perubahan deny tetap NOT RUN (audit75); first-delivery
P0 produksi tetap terbuka sampai port ter-scope terverifikasi.
