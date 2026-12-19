# Audit46 — Jawaban audit ChatGPT PR #8 7665744082 (staging saja)

**Tanggal:** 13 Des 2026. **Referensi:** re-audit ChatGPT PR #8
komentar `7665744082`, putusan **PARTIAL / RELEASE HOLD**.
**Lingkup:** staging kedua billing saja — deV2 (stbjkt, container
`deV2` :4600) dan warganet staging (laptopgrt2, container
`warganet-staging` :3110). Tanpa produksi, merge, pilot, capture,
replay antrean lama, atau kirim WA/email/router live. Status
keseluruhan tetap **PARTIAL / RELEASE HOLD**; bundle ini bukan GO.

Bukti empat jalur diterbitkan di direktori `audit46/` pada branch
`fix/mvp-p1-legacy`: `audit46-rollback.md`, `audit46-egress.md`,
`audit46-regresi.md`, `audit46-kredensial.md`, beserta
source/harness/log di `rollback/`, `egress/`, `regresi/`,
`kredensial/`, dan `MANIFEST.tsv` (SHA256 semua berkas terbit
selain manifest itu sendiri). Log gagal dipertahankan, tidak
dihapus.

## 1) Rollback alat deploy off-by-one — diperbaiki, drive 168/0 ×2

Akar: satu pernyataan `local i=… rel="${RELS[$i]}"` di
`rollback()` mengekspansi `$i` lama, sehingga jalur live bergeser
satu berkas terhadap `.bak`/basis; berkas pertama tidak pernah
dipulihkan dan verifikasi mencetak "ya" palsu. Kontrol negatif
alat lama persis SHA terpasang (`c41966a7…`) mereproduksi pola
insiden audit44: keenam berkas fixture tidak kembali basis.

Alat diperbaiki (`8960a6b9…`) terpasang di kedua host staging,
`.bak` alat lama di luar webroot. Perbaikan: `local` dipisah
berurutan; pendaftaran rollback sebelum rename; aset `.bak`
diverifikasi sha sebelum menimpa live (aset rusak →
`ROLLBACK-TIDAK-LENGKAP`, live tidak ditimpa, fence+aset
dipertahankan sampai pemulihan manual terverifikasi); verifikasi
hasil sha + mode/owner 644 www-data; validasi format
`--smoke-url`/`--auth-probe` dan `--inject-fail-at` sebelum
tulisan apa pun; nama `.bak` unik per indeks (same-basename);
temp dibersihkan untuk semua berkas spec.

Drive uji kegagalan tiap tahap (backup/stage/preflight/
prerename/postrename/smoke/rollback-asset, smoke malformed,
fence kotor, sintaks rusak, SHA mismatch, lock, already-patched
parsial, install-new): **warganet 168 PASS / 0 FAIL, deV2 168
PASS / 0 FAIL**. Hash berkas/config persis pra-deploy sesudah
tiap rollback, termasuk already-patched parsial. Run gagal
warganet run1 (57/96, interferensi lock pekerjaan paralel) dan
run2 (149/11, menemukan tabrakan nama `.bak` same-basename)
dipertahankan di `rollback/logs/`.

NOT RUN: kill paksa alat di tengah `rollback()` (SIGKILL)
belum disimulasikan.

## 2) Egress deV2 lifecycle — fail-closed, simulasi 12/0

Empat lapis terpasang di staging deV2: (1) rantai FORWARD
ditambah di samping DOCKER-USER+INPUT, set deny berkunci sumber
172.20.0.4/32 posisi 1 tiap rantai, rebuild fail-closed dengan
REJECT sementara; (2) unit firewall `PartOf=docker.service` +
drop-in docker `ExecStartPre` prearm (deny INPUT+FORWARD
sebelum dockerd/container jalan) dan `ExecStartPost`
rekonsiliasi; (3) timer rekonsiliasi tiap menit; (4) gerbang
worker: wrapper cron menolak tick (`EGRESS-NOT-VERIFIED
fail-closed`, generasi tidak naik, tidak ada job jalan) sampai
verifikasi egress penuh lolos saat itu juga.

Simulasi `sim-a46.sh` **12 PASS / 0 FAIL**: wipe DOCKER-USER
(meniru daemon recreate) dipulihkan rekonsiliasi; wipe 3 rantai
+ prearm saja tetap menolak semua probe; rekonsiliasi distub
gagal → worker ditolak; sesudah pulih ACK-OK. Timer alami
terpicu sendiri dan no-op terverifikasi. Dua cacat selama
instalasi ditemukan+diperbaiki jujur: tag REJECT sementara ikut
terhapus pencocokan substring, dan PATH cron tanpa `/usr/sbin`
membuat gerbang gagal palsu 11:20–11:25 WIB (fail-closed,
tanpa kiriman).

**NOT RUN: restart daemon Docker sungguhan.** Host yang sama
melayani produksi; butuh persetujuan owner terpisah. Yang
terbukti simulasi wipe rantai + prearm + rekonsiliasi + gerbang
worker; urutan persis terhadap start container `restart=always`
pada restart nyata belum terbukti. Selama jendela itu gerbang
worker menolak tick dan timer merekonsiliasi ≤±1 menit.
Jaringan staging terpisah tahap-2 tetap belum; sink titik
tunggal fail-closed.

## 3) Regresi konsolidasi kanonis — hijau kecuali 1 FAIL env

Harness dimigrasi ke wrapper host/job kanonis: mode ber-flush
dipecah prep/mid/check, flush hanya lewat job
`effect_worker` efemeral, assertion `ck()` persis sama, tidak
ada yang dilemahkan. Berkas aplikasi staging tidak diubah.

warganet staging: D20 **179/0**, cross **97/0**, x4c **132/0**,
MT **82/0**, manual a42 **43/0**, containment rerun **44/0**,
DDL migv3 **95/0**, dan manual a41 **61 PASS / 1 FAIL** — FAIL
tunggal tersisa: assertion membutuhkan env stub WA
(`PAYLIST_WA_GATEWAY_URL`) di dalam job worker, yang tidak bisa
diteruskan ke job nyata tanpa bypass maksud audit44. Ini
temuan konfigurasi env job, bukan regresi finansial.
Rekomendasi operator: pasang env stub WA di definisi
container/job staging, lalu rerun a41 warganet. Recreate
container untuk itu tidak dilakukan (di luar otorisasi).

deV2: D20 **170/0**, x4c **108/0**, MT rerun **100/0**, manual
a41 **70/0**, a42 **11/0**, containment rerun **44/0**.

Log gagal dipertahankan semua: wg-containment run1 40/4
(interferensi deploy paralel + restart container di tengah
drive; SHA live sesudahnya identik terpaku), dev2-mt run1 98/2
(anggaran t8 dikonsumsi baris lama jatuh tempo; diperbaiki
parkir fixture, assertion utuh), dev2-mt run2 95/5 (fake MT
mati transien), dev2-containment run1 37/7 (host-death timing,
job `Created` tak pernah jalan, fence dibersihkan clear-verify
resmi). DDL live NOT RUN (verify saja), D-state NOT RUN.

Integritas state: log 918/919/920 tetap `logged` 3/3,
`applied_at` NULL, hash
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
kedua billing tanpa replay; nonfixture per baris identik
(wg klaim `[61,"115932722886"]`, deV2 spent 73); effect outbox
0, prov 0, fixture bersih. Alert outbox wg berubah 32→34 oleh
cron staging selama jendela run, tidak diklaim identik.

## Freeze kandidat + provenance SHA

SHA live terpaku terverifikasi 13 Des 2026 ±11:18–11:22 WIB
sebelum regresi; drive abort bila SHA live tidak cocok. Daftar
penuh di `audit46-regresi.md`. Inti freeze:

- Kedua billing: `paylist_fence.php`
  `c9c8487c397c73a15fdbd584d558c589cf5b51c7f4d5d84e2f3eb9897f6f0339`;
  host `paylist-run-lib.sh`
  `83a5990ac80227517e46e5507b0eac66c0c7b81ebef546ca20fd6994dd4d92ab`.
- Warganet `paylist/`: `effect_outbox.php` `4dbff76e…`,
  `effect_worker.php` `17619aea…`, `paylist_match.php`
  `69c7a42e…`, `paylist_apply.php` `286b8d4a…`, `notify.php`
  `410a4e37…`, `paylist_rematch.php` `875d85fb…`,
  `worker_supervisor.php` `da9a808b…`, `alert_worker.php`
  `08b8ffa9…`, `finance/manual_in.php` `0a9990b7…`; container
  `694a33fd…`, image `sha256:faae0a73…`.
- deV2 `bayarQR/`: `effect_outbox.php` `2b0c6978…`,
  `effect_worker.php` `82f8fee7…`, `qris_match.php`
  `1064c2b2…`, `qris_apply.php` `2786a2a9…`, `notify.php`
  `6f6fc006…`, `qris_rematch.php` `140aca7c…`,
  `run_bounded.php` `a992300f…`, `alert_worker.php`
  `00131207…`, `finance/in.php` `93e3966b…`; container
  `927b24aa…`, image `sha256:5670c236…`.
- Alat deploy staging sesudah perbaikan: `8960a6b9…` kedua
  host (dari `c41966a7…`). Wrapper cron deV2 berubah
  `9bf36eab…` → `e648d92e…` oleh gerbang egress audit46;
  kode Paylist terpaku tidak berubah selama regresi.

## 4) Residual kredensial Fonnte — staging bersih, owner tersisa

Pindai staging deV2 (html, backup audit29–45, `.env`, logs,
quarantine, arsip, riwayat shell, log container, DB): bersih
dari token; satu-satunya sebutan fonnte adalah
`compose.egress.yml` (extra_hosts pertahanan ke sink, 0 pola
token). Tabel `tokenwa` 0 baris, kolom/tabel fonnte 0.

Workspace lokal: satu salinan token literal ditemukan di log
inventaris audit45 yang tidak terpublikasi
(`audit45-work/inventory1.log`, 2× `token=<literal>`) dan
**dihapus** pada run ini; pindai ulang 0. Nilai token tidak
pernah dicatat. Snapshot historis yang menyebut
`api.fonnte.com` tanpa token literal dipertahankan sebagai
bukti, menunggu keputusan owner.

Simulasi UI fungsi tersentuh+tetangga **24 PASS / 0 FAIL**
(promo href `#`, klik tidak keluar, 0 request eksternal, 0
pageerror); verifikasi live tanpa sesi PASS (guard 302, stub
regist 410 JSON, SHA 8 berkas persis manifest audit45).
**Render/transaksi terautentikasi NOT RUN** — login uji resmi
tidak tersedia, sesi tidak dipalsukan.

Rollback kode Fonnte tidak lagi mungkin dari salinan staging
(sembilan backup bertoken dihapus audit45 + satu log lokal
audit46); token lama wajib dianggap berpotensi terekspos.
**Pencabutan token di provider tetap owner, NOT RUN di sini.**
**Inventaris produksi BLOCKED / NOT RUN** (termasuk lima
direktori backup bernama pekerjaan produksi di bawah deV2 yang
sengaja tidak dipindai); jumlah temuan produksi tidak
diketahui, bukan nol.

## Residual / NOT RUN gabungan

- wg-manual-a41 61/1 menunggu env stub WA di definisi
  container/job staging oleh operator, lalu rerun.
- Restart daemon Docker nyata NOT RUN (persetujuan owner
  terpisah); kill paksa alat deploy di tengah rollback NOT RUN.
- Render/transaksi terautentikasi deV2 NOT RUN; pencabutan
  provider owner; inventaris/penghapusan produksi BLOCKED.
- D17/response-loss Android, DDL live, D-state: NOT RUN.
  D19 owner-handled.
- Produksi/merge/pilot/capture/replay/kirim live: NOT RUN,
  tidak diotorisasi.

Mohon **re-audit independen terarah** atas empat jalur audit46
ini: perbaikan rollback alat deploy + drive 168/0 ×2, lifecycle
egress fail-closed + simulasi 12/0 (dengan NOT RUN restart
daemon dinyatakan), regresi kanonis termasuk FAIL env a41 yang
tersisa, dan residual kredensial termasuk batas rollback
Fonnte. Tanpa GO/merge/produksi/pilot/capture sampai owner
memutuskan sesudah re-audit. Status **PARTIAL / RELEASE HOLD**.
