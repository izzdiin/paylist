# Audit73 Worker A — Orkestrasi deny-refresh ujung ke ujung: PASS staging kedua billing (dua generasi segar berurutan + kegagalan sumber tanpa bump), cron terpasang menjaga staging segar; produksi tidak dieksekusi

**Tanggal:** 16 Desember 2026, ±09:00–09:20 WIB. **Status: PASS
mekanisme + instalasi staging; bukan RELEASE APPROVED, bukan izin
port.** Acuan review independen audit72 `7756404799`: cron terpublish
hanya mengimpor berkas snapshot tetap, tidak menjadwalkan ekspor
segar + transport terautentikasi, sehingga sesudah 24 jam kedua
alokator fail-closed walau cron impor sukses/noop. Pekerjaan ini
melengkapi rantai minimal ekspor segar terjadwal → HMAC → transport
ketat terautentikasi → impor atomik → status, non-overlap, kegagalan
exit/log, akun RO scope host terbatas bukan `@%`, direktori `/run`
dibuat ulang sesudah reboot, tanpa bump timestamp basi — dan
memasangnya di staging agar deny kedua staging tetap segar sampai
port. **Produksi tidak dieksekusi/dimutasi** (tanpa akun RO/HMAC/
cron produksi, tanpa merge/pilot/rilis/capture/replay/kirim live/
charge/WA activation, tanpa publish GitHub). Sumber staging
resiprokal: warganet staging (laptopgrt2) ← deV2 staging (stbjkt),
deV2 ← warganet staging; label `*-staging` +
`A72_ALLOW_STAGING_SOURCE=1` hanya staging. Catatan jujur: deV2
staging tinggal di host stbjkt yang juga menampung produksi v2New,
jadi pemasangan host-level staging di stbjkt (`/opt/paylist/`,
`/etc/cron.d/paylist-deny-refresh`, satu baris forced-command di
`authorized_keys` root) menyentuh host bersama itu, tetapi tidak
menyentuh container/DB/berkas produksi v2New; backup di luar webroot
tersedia (§3) dan baris kunci terikat forced-command ekspor saja.
Log **918/919/920 lestari** `logged`, `amount=NULL`,
`applied_at=NULL` kedua staging awal–akhir, **containment ON**
(hash matcher = freeze audit72, §4), checkout Midtrans **OFF**,
`min_writer_version=1` (min=1), alert `enabled=0` (D35 tetap mati),
trigger 74 kedua staging, B14/CAPTURE false dan Tripay deferred
tidak disentuh.

## 1) Rancangan (source final `audit73-work/deny/`, siap publish)

Satu cron di host **tujuan** menjalankan seluruh rantai (model pull),
sehingga tidak ada impor berkas tetap dan tidak ada dua cron yang
harus sinkron:

```text
cron 6 jam (flock non-overlap)
 -> SSH ketat: BatchMode + IdentitiesOnly + StrictHostKeyChecking=yes
    + known_hosts terpin + kunci pull khusus terikat
    restrict,command="/opt/paylist/deny-export-serve.sh" di sumber
 -> sumber: deny_cli.php export segar (akun RO SELECT satu DB,
    host scope persis, identitas DB/hostname/server_id terverifikasi)
    + tanda tangan HMAC-SHA256, stdout murni JSON
 -> tujuan: snapshot temp + rename atomik mode 600 di /run/paylist-deny
 -> deny_cli.php refresh: verifikasi HMAC + umur sumber <=24 jam +
    impor atomik CAS generation naik tepat 1, epoch wajib lebih baru
 -> deny_cli.php status FRESH/WARN/STALE dari umur sumber
```

Semantik kegagalan: tahap mana pun gagal = exit 2 + log
`stage=transport|import|status`, **tanpa impor dan tanpa bump
`synced_at`/`source_epoch`**; set lama menua fail-closed sesudah
24 jam. Overlap flock = exit 3 `SKIP overlap`. Staging bersama juga
menghormati deploy-intent worker lain (`INTENT_FILE`, exit 3 SKIP)
agar generation tidak berubah di tengah regresi/deploy; produksi
tidak menyetelnya. `/run/paylist-deny` dibuat ulang tiap run
(`mkdir -p` + `chmod 700`) dan oleh tmpfiles.d saat boot. Kunci pull
tidak bisa membuka shell/perintah lain di sumber (terbukti §4).
Akun RO template (`deny-ro-grant.sql.template`) mewajibkan host
scope persis pengekspor, melarang `@%` sebagai default, dan
melarang memakai ulang diam-diam akun lama bergrant lebih luas
(periksa `SHOW GRANTS` dulu, beda = STOP).

| Berkas | Byte | SHA256 |
|---|---:|---|
| `deny-refresh.sh` | 6.446 | `6116c1342b5487f82beb8c47031f9113972b0a6437733652818fbc1b48a78796` |
| `deny-export-serve.sh` | 2.582 | `dadc9f554138c6cdd1ea11a2c7468b984e56196d17dd5b46e4ab62c38002cdb2` |
| `deny-refresh.cron` | 2.522 | `ce0f0c088027a7b28278196a7326af5112a9f4867becdf072c54a61b0e2870d5` |
| `deny-refresh.env.example` | 2.912 | `d1524beb970cbab13ef961137c23986e62b37ad6f7674e39777b55a2bd1354ff` |
| `deny-export.env.example` | 2.314 | `4b96e2837aa6c09de6ce975d2b7c36c2c1de5e3bd6cda212721cb3e547dafed1` |
| `deny-ro-grant.sql.template` | 1.717 | `c30a29c6504322d030e16bbe2a9df465ee6bbe0389c532704cf60b44934a1b71` |
| `paylist-deny.tmpfiles.conf` | 422 | `d4c7df60139647b159966732194efee4ea11ae8e8b02c1a7332753a950f70018` |
| `README-deny-refresh.md` | 3.251 | `e62b77b3ed2e591315ca91f83746bb5cb930b57fa5a6182ba6f8ea877ce3aeeb` |
| `harness-a73-deny-refresh.sh` | 5.400 | `8b925569faeeac878f4cfb1f2352c5a6dc96350dc51677580bb6e724f39edfe3` |
| `deny_bootstrap.php` | 36.031 | `e82f72e1b033fb07ac08053574c1f31fc4369effdeff758980be306ecb304975` (byte-identik audit72) |
| `deny_cli.php` | 8.767 | `21dfecebb05b8e04880fa1b94fcb77ec0194556571572a38b3fad61fe359d3fd` (byte-identik audit72) |

`deny-refresh.cron` menggantikan template audit72
(`a394e9fe…`, impor berkas tetap) dengan cron orkestrasi 6 jam +
status jam-an per profile; urutan pemasangan jendela, penempatan
`/opt/paylist/` di luar webroot, dan exit code tercantum di berkas
itu. Config contoh memuat varian produksi (php di host, label
`*-prod`, tanpa override staging) dan varian staging docker.

## 2) Harness stub lokal — PASS 11/0

`bash audit73-work/deny/harness-a73-deny-refresh.sh` (stub ssh/impor
CAS, tanpa DB/jaringan; log `audit73-work/logs/harness-stub.log`):
generasi segar 1 gen1, generasi segar 2 berurutan gen2, kegagalan
sumber exit 2 `stage=transport rc=255` tanpa impor/bump, snapshot
sampah exit 2, overlap exit 3, direktori runtime dibuat ulang
mode 700 sesudah dihapus, deploy-intent exit 3, config mode 644
ditolak exit 2, serve stdout murni JSON, serve ekspor gagal exit 2
stdout kosong, serve overlap exit 3. **PASS=11 FAIL=0.** Run pertama
harness staging menemukan dua bug nyata yang diperbaiki sebelum uji
final: `SOURCE_PROXY_COMMAND` tak dikutip di config terpasang
(`access: command not found`, transport langsung tak terjangkau,
gagal exit 2 tanpa bump — semantik kegagalan terbukti sekalian) dan
`rc=$?` sesudah `if !` selalu 0 di log tahap; keduanya diperbaiki,
harness stub kini mengassert `rc=255`, instalasi diulang idempoten.

## 3) Instalasi staging (kedua host)

Per host: `/opt/paylist/` mode 700 berisi `deny-refresh.sh` +
`deny-export-serve.sh` + wrapper staging `deny-import.sh`/
`deny-status.sh`/`deny-export-run.sh` (700), `deny_bootstrap.php` +
`deny_cli.php` + config `deny-refresh-<profile>.env`/
`deny-export.env` + `ro-config.php` + `deny-hmac.key` + kunci pull
+ `known_hosts-sumber` terpin (600). Kunci HMAC staging yang sama
dari audit72 (`/root/a72i/hmac.key`, sha256 awalan `2a127d9b…` kedua
host) disalin, bukan dibuat baru. Host-key terpin diverifikasi
fingerprint-nya terhadap catatan operator sebelum pasang:
laptopgrt2 `SHA256:vBROt1n/BinkiREHUbWuSz0evXj+jSHjh9kpYc1qFs4`,
stbjkt `SHA256:OXY+HAqEtXZrDw0L52geTRH80yio+dvBYWpmsX8yJOI`.
Transport antar-host staging lewat Cloudflare Tunnel
(`cloudflared access ssh`), tanpa port publik baru.

- **Akun RO baru, scope persis:** `paylist_deny_ro@172.21.0.2`
  (IP container warganet-staging) `GRANT SELECT ON
  warganet_staging.*`; `paylist_deny_ro@172.20.0.4` (IP deV2
  ter-pin compose egress) `GRANT SELECT ON deV2.*`. Bukan `@%`,
  tanpa tulis/DDL/GRANT OPTION/hak DB lain. Kata sandi acak hanya
  di `ro-config.php` mode 600 + DB, tidak dicatat di laporan/log
  publish. Instalasi ulang memverifikasi grant akun yang sudah ada
  sebelum memakai ulang (`ro_user_reused_verified=1` kedua host).
- **Kunci pull + forced-command:** kunci ed25519 khusus per tujuan
  dibuat di host tujuan; baris
  `restrict,command="/opt/paylist/deny-export-serve.sh"` ditambah ke
  `authorized_keys` root host sumber (1 baris lama → 2 baris).
- **Cron terpasang** `/etc/cron.d/paylist-deny-refresh` (644, cron
  `active` kedua host): laptopgrt2 refresh warganet menit 7 tiap
  6 jam + status menit 17 jam-an; stbjkt refresh v2new menit 37
  tiap 6 jam + status menit 47 jam-an; log `/var/log/paylist-deny.log`
  mode 600. Refresh terjadwal berikutnya 12:07 WIB (warganet) dan
  12:37 WIB (v2new) 16 Des; tembakan terjadwal pertama belum terjadi
  saat laporan ini ditulis (uji memakai perintah cron persis manual).
- **tmpfiles** `/etc/tmpfiles.d/paylist-deny.conf` terpasang +
  `systemd-tmpfiles --create` exit 0, `/run/paylist-deny` 700.
- **Backup `.bak` di luar webroot** `/root/backup-audit73-20261216/`
  (700, berkas 600) kedua host sebelum mengubah berkas server:
  `authorized_keys.bak-audit73` adalah salinan asli sebelum
  penambahan forced-command. `/opt/paylist/`, cron, dan tmpfiles
  sebelumnya tidak ada; `.bak` lain di direktori itu adalah salinan
  versi pertama audit73 dari instalasi ulang perbaikan §2, bukan
  berkas pra-audit73. Direktori tahap `/root/a73-stage/` dihapus
  sesudah uji.

## 4) Uji staging asli — dua generasi segar + kegagalan, kedua tujuan

Perintah cron persis dijalankan manual per tujuan; meta dibaca
sebelum/sesudah tiap langkah (log `audit73-work/logs/test-*.log`).

### Warganet staging (laptopgrt2 ← deV2 staging) — PASS

Baseline gen26 count1 epoch1797366073 sumber `v2new-prod-audit70`
FRESH. Run1 exit 0 → **gen27** epoch1797387282 count5 digest
`8ae15f9f466a…` sumber `v2new-staging-audit73` umur sumber 2 dtk
FRESH. Run2 berurutan exit 0 → **gen28** epoch1797387293 FRESH.
Kegagalan sumber (known_hosts dikosongkan, strict checking menolak:
`Host key verification failed`) exit **2** `stage=transport rc=255`,
meta tetap gen28/epoch/synced_at persis — tanpa impor, tanpa bump.
Overlap flock exit **3** SKIP, meta tetap. `rm -rf /run/paylist-deny`
→ status-only exit 0 FRESH dan direktori lahir lagi 700;
tmpfiles exit 0. Forced-command negatif (minta `id; cat /etc/passwd`
dengan kunci pull) hanya mengembalikan JSON ekspor segar
`v2new-staging` count5 HMAC, tanpa `uid=`. Run final exit 0 →
**gen29** epoch1797387315 count5 FRESH, snapshot
`/run/paylist-deny/snap-warganet.json` mode 600.

### deV2 staging (stbjkt ← warganet staging) — PASS

Baseline gen38 count7 epoch1797382808 sumber
`warganet-staging-audit72` FRESH (uji pertama berhenti karena
deploy-intent worker lain `drive-a44` aktif; dilanjutkan sesudah
intent bersih, tanpa mengganggu run itu). Run1 exit 0 → **gen39**
epoch1797387520 count7 digest `75277ce5374f…` sumber
`warganet-staging-audit73` FRESH. Run2 berurutan exit 0 → **gen40**
epoch1797387536 FRESH. Kegagalan sumber (known_hosts kosong, strict
menolak) exit **2** `stage=transport rc=255`, meta tetap
gen40/epoch/synced_at persis. Overlap exit **3**, `/run` dihapus →
status FRESH + direktori 700 lagi, forced-command negatif hanya
JSON `warganet-staging` count7 tanpa shell. Run final exit 0 →
**gen41** epoch1797387558 count7 FRESH, snapshot mode 600.

### Negatif RO + invarian akhir — PASS

Ekspor berjalan lewat akun RO terverifikasi identitas
(`paylist_deny_ro@172.21.0.2`/`warganet_staging`/hostname
`laptopgrt2`/server_id 1; `paylist_deny_ro@172.20.0.4`/`deV2`/
hostname container DB/server_id 1). UPDATE sebagai RO ditolak
kedua DB (`UPDATE command denied to user 'paylist_deny_ro'@…`).
Akhir: warganet gen29 count5, deV2 gen41 count7, keduanya FRESH;
918/919/920 = 3 baris `logged`/NULL/NULL kedua staging;
`min_writer_version=1`; alert `enabled=0`; trigger 74; checkout
env `0`; alokator warganet `298a2a60…`, `paylist_match.php`
`fd15acc6…`, `qris_match.php` deV2 `decb05c4…` — persis freeze
audit72, containment ON lestari, tidak ada berkas aplikasi staging
yang diubah pekerjaan ini.

## 5) Matriks

| Butir review audit72 | Status |
|---|---|
| Ekspor segar terjadwal (bukan impor berkas tetap) | **PASS** staging kedua arah, cron 6 jam terpasang |
| HMAC transport | **PASS** snapshot bertanda tangan + diverifikasi impor; tamper HMAC audit73 **NOT RUN** (terbukti harness audit72) |
| Transport ketat terautentikasi | **PASS** host-key terpin strict + forced-command; known_hosts salah ditolak exit 2; kunci pull tanpa shell terbukti |
| Impor atomik + status | **PASS** CAS gen naik tepat 1 tiap run, status FRESH sesudahnya kedua billing |
| Non-overlap | **PASS** flock exit 3 kedua tujuan + stub serve; deploy-intent staging exit 3 stub |
| Kegagalan exit/log, tanpa bump basi | **PASS** kegagalan transport exit 2 log bertahap, meta persis tetap; kegagalan ekspor sisi sumber **PASS** stub, staging asli **NOT RUN** |
| Akun RO scope host terbatas bukan `@%` | **PASS** IP container persis, SELECT satu DB, UPDATE ditolak; template produksi anti pakai-ulang |
| `/run` dibuat ulang sesudah reboot | **PASS** simulasi hapus + tmpfiles + mkdir tiap run; reboot host asli **NOT RUN** |
| Dua generasi segar berurutan tanpa tunggu 24 jam | **PASS** warganet gen27→28, deV2 gen39→40, epoch naik tiap run |
| Staging segar sampai port | **PASS** terpasang; tembakan cron terjadwal pertama **NOT RUN** saat laporan (12:07/12:37 WIB) |
| Regresi kanonis 639/503 sesudah perubahan deny staging | **NOT RUN** worker ini (harness terarah + uji orkestrasi saja) |
| Orkestrasi/akun RO/HMAC/cron produksi | **BLOCKED** jendela — tidak dieksekusi |

## 6) Residual dan catatan untuk koordinator/port

1. **Sumber deny warganet staging berubah** dari snapshot otoritatif
   v2New produksi audit70 (count1) ke deV2 staging (count5) agar
   staging bisa segar resiprokal tanpa mutasi produksi. Isi set
   deny staging kini fixture staging, bukan cermin produksi; bila
   regresi/freeze berikutnya mensyaratkan set otoritatif, refresh
   manual read-only dari produksi harus dijadwalkan terpisah dan
   cron staging dijeda selama itu (deploy-intent). Deny deV2 tetap
   dari warganet staging count7 seperti audit72.
2. IP container sumber adalah scope RO: recreate container dengan
   IP lain membuat ekspor gagal tertutup (exit 2 + log) sampai grant
   + `--expect-user` diperbarui operator. Hostname DB deV2 adalah
   ID container `0d16dfd89ef7`; recreate DB container juga gagal
   tertutup sampai config diperbarui. Keduanya disengaja fail-closed,
   bukan fallback longgar.
3. Kunci HMAC staging dipakai ulang dari audit72 dan salinannya ada
   di backup `.bak` audit73 (700/600); kunci produksi wajib dibuat
   baru di jendela, tidak memakai kunci staging.
4. Baris forced-command + cron di stbjkt adalah perubahan host
   bersama produksi v2New (§kepala); di jendela port, ganti config
   staging menjadi profile produksi atau cabut baris/cron staging
   agar tidak ada dua orkestrasi berebut generation yang sama.
5. Log `/var/log/paylist-deny.log` belum masuk rotasi log host;
   tambahkan logrotate saat pemasangan produksi. Status jam-an
   mencatat penuaan, tanpa WA sesuai D35.
6. Produksi tetap menunggu jendela: DDL → akun RO scope persis +
   HMAC + kunci pull forced-command + known_hosts terpin → bootstrap
   → reader-gate → patch alokator → cron orkestrasi ini. Bukan
   RELEASE APPROVED.
