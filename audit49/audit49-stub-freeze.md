# Audit49 — Identitas stub WA tetap + refresh freeze/regresi kanonis (staging saja)

**Tanggal:** 13 Des 2026, 18:49–19:14 WIB. **Referensi:** audit ChatGPT
PR #8 `7668597945` (Audit46/47, P1 Audit47: loopback bukan identitas
layanan; run-lib SHA berbeda; freeze kandidat harus di-refresh dan
regresi kanonis di-rerun pada konfigurasi final).
**Lingkup:** staging saja kedua billing — warganet staging
(laptopgrt2, container `warganet-staging` :3110) dan deV2 (stbjkt,
container `deV2` :4600). Tanpa produksi, merge, pilot, capture,
replay antrean lama, kirim WA/email/router live, dan tanpa posting
GitHub. Status keseluruhan tetap **PARTIAL / RELEASE HOLD**; berkas
ini bukan GO.

Bahan kerja + log mentah: `audit49-work/` (patch, skrip deploy/uji
negatif, `MANIFEST.tsv`, `logs/` termasuk semua log gagal).
Di host: `/root/a49-work/` dan `/root/a49-regresi/` kedua host.

## 1) Stub WA identitas tetap (port/identitas, bukan loopback saja)

Perubahan, semua staging:

1. **Run-lib kanonis kedua host disamakan persis** —
   `/usr/local/bin/paylist-run-lib.sh` SHA
   `4684eca420cb667cd175dadd28c9e9605712438e5da12b03947e52983ddaf885`
   di laptopgrt2 **dan** stbjkt (sebelumnya wg `02785f71…`,
   deV2 `83a5990a…`; mode 755 dipertahankan seperti audit47).
   - Env stub hanya diwariskan job bila **persis**
     `PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send`
     (port tetap 18099, path tetap). Port loopback lain, path lain,
     query, `localhost`, IP LAN, gateway nyata = fail-closed
     return 125 **sebelum fence**. Env absen = tidak diwariskan
     (keadaan deV2; worker fail-closed seperti sebelumnya).
   - **Identitas listener dibuktikan**: sebelum env diteruskan,
     run-lib memprobe `GET http://127.0.0.1:18099/identity` di dalam
     network namespace container target dan menuntut penanda persis
     `PAYLIST-WA-STUB-IDENTITY-v1`. Listener lokal yang salah /
     stub hilang / timeout = env **tidak diteruskan** ke job
     (log `STUB-IDENTITAS-GAGAL`), payload WA tidak pernah dikirim
     ke listener yang tidak terbukti stub; baris WA requeue
     fail-closed, efek lain tetap jalan. Tick cron alami sesudah
     deploy membuktikan jalur ini (log worker/watchdog wg:
     `STUB-IDENTITAS-GAGAL … env WA tidak diteruskan`, flush
     `sent=0 pending_total=0`, ack cocok, fence bersih).
   - **Identitas container target immutable lintas inspect/create**:
     nama hanya di-resolve sekali ke ID 64-hex di awal
     `prl_run_job`; inspect env/image, `docker exec` fence
     status/acquire/clear-host, probe identitas, dan
     `docker create --network container:<ID>` semuanya memakai ID
     itu, bukan nama. Nama di-cek ulang terhadap ID yang sama
     tepat sebelum `docker create` (berubah = 125, job tidak
     dibuat, fence kotor) dan sesudah run sebelum clear (sudah
     ada). Helper menolak argumen bukan ID 64-hex, termasuk nama
     container. Residual jujur: wrapper cron kedua host masih
     memakai nama untuk cek status fence baca-saja sebelum
     `prl_run_job`; cek otoritatif di dalam run-lib memakai ID.
2. **Worker mengulang cek identitas tepat sebelum POST** (menutup
   celah tukar-listener sesudah probe run-lib):
   - wg `paylist/effect_outbox.php`: URL loopback wajib persis stub
     tetap + penanda `/identity` persis, selain itu payload tidak
     dikirim. URL non-loopback tidak diubah jalur ini (gateway
     resmi produksi nanti dipasang eksplisit operator; di staging
     run-lib hanya mewariskan URL tetap).
   - deV2 `functions/kontak.php`: `kontak_wa_stub_endpoint` kini
     hanya menerima persis
     `http://127.0.0.1:18099/send/image|message` (sebelumnya
     loopback/RFC1918/sink mana pun); helper baru
     `kontak_wa_stub_identity_ok()`. `bayarQR/effect_outbox.php`
     dan jalur alert `bayarQR/qris_match.php` menuntut identitas
     itu tepat sebelum POST.
   - Stub harness a41 kedua billing kini menjawab `/identity`
     dengan penanda (tidak dihitung hits payload); assertion
     harness tidak diubah (jumlah `ck(` sama: wg 69, deV2 72).
3. Berkas PHP mode **644** owner dipertahankan, `php -l` bersih di
   container sebelum dan sesudah pasang, `bash -n` run-lib bersih,
   instalasi atomik di bawah flock singlewriter + intent, fence
   absen diverifikasi, SHA live pra-deploy diverifikasi persis
   (drift = berhenti).

### Backup `.bak` di luar webroot (mode 700)

- wg `/usr/local/app/app-warganet-staging/backup-audit49-20261213/`:
  `paylist-run-lib.sh.bak` `02785f71…`, `effect_outbox.php.bak`
  `4dbff76e…`.
- deV2 `/usr/local/app/deV2/backup-audit49-20261213/`:
  `paylist-run-lib.sh.bak` `83a5990a…`, `effect_outbox.php.bak`
  `2b0c6978…`, `kontak.php.bak` `eebf5c0b…`,
  `qris_match.php.bak` `1064c2b2…`.

Rollback: di bawah flock+intent dan fence absen, salin kembali
`.bak` ke lokasi asal (run-lib 755, PHP 644 owner asal), smoke root
302 / notify GET 405, state probe 918/919/920 `logged`. Rollback
mengembalikan perilaku audit47 (loopback port mana pun di wg,
run-lib SHA berbeda lagi).

### Kontrol negatif + alert terpisah — hasil persis

| Uji | Hasil |
|---|---|
| Unit helper lokal (fake docker) | **25 PASS, 0 FAIL** (URL tetap lolos; port lain/path lain/gateway nyata/IP LAN/query/localhost ditolak; nama bukan ID dan ID 63-hex ditolak; identitas penanda persis lolos, salah/hilang/exec-gagal ditolak; argumen exec = ID immutable) |
| Negatif live wg (`logs/neg-wg.log`) | **20 PASS, 0 FAIL** |
| Negatif live deV2 (`logs/neg-dev2.log`) | shell **12 PASS, 0 FAIL**; PHP per mode **10 PASS, 0 FAIL** ×3 mode (9 cek endpoint yang sama diulang tiap mode + 1 cek alert per mode — tidak dijumlah naif) |

Isi kontrol negatif kedua billing: dummy container env port
loopback lain (`18098`) dan gateway nyata tidak pernah start →
helper menolak dan job ditolak **125 sebelum fence** (wg);
`PRL_TEST_ENV` label `effect` ditolak 125 (guard audit44 utuh);
**stub hilang** → identitas gagal, executor/alert fail-closed
tanpa kirim; **listener lokal salah** di port tetap (menjawab
SUCCESS tanpa penanda) → identitas gagal, executor/alert
fail-closed, listener hanya menerima probe `GET /identity`
(**nol POST, nol payload** — hits terverifikasi); **stub benar**
→ identitas lolos, tepat 1 POST payload ke stub, message_id stub.

**Jalur alert diverifikasi terpisah:**
- wg alert tidak memakai env stub: `paylist_alert_send` hardcode
  `https://wa.netter.my.id/send/message`, grep
  `PAYLIST_WA_GATEWAY_URL` di `paylist_match.php`/`alert_worker.php`
  kosong, extra_hosts memetakan `wa.netter.my.id` +
  `wawarga.netter.my.id` → `127.0.0.1`, panggilan fixture
  `paylist_alert_send` gagal `curl: Failed to connect …
  port 443` (loopback ditolak) tanpa message_id — tanpa kirim
  live. Identitas listener alert wg ditegakkan TLS sertifikat
  host itu; tidak ada listener TLS loopback.
- deV2 alert memakai endpoint stub tetap yang sama dan kini
  menuntut penanda identitas sebelum POST (terbukti di kontrol
  negatif di atas: hilang/salah = payload alert tidak dikirim,
  benar = 1 POST `/send/message` ke stub). Env WA container deV2
  absen, jadi alert/effect deV2 fail-closed tanpa env harness;
  extra_hosts deV2 memetakan host gateway ke `staging-sink`
  172.20.0.250.

### Kegagalan uji negatif yang dipertahankan

`logs/neg-wg-run1.log` 17/2, `neg-wg-run2.log` 18/2,
`neg-wg-run3.log` 19/1 — semuanya assertion/metode uji, bukan
perilaku kode: (a) hits listener salah 2× `GET /identity` (probe
run-lib + executor) melawan assertion awal tepat-1; (b) fence
host tertahan kotor dua kali (generation 2869 dan 2870, label
watchdog) karena `docker exec` grep uji berjalan saat clear-host
tick cron — writer hidup, fence kotor by design. Keduanya
dibersihkan lewat clear-verify resmi mode ack-recovery
(`logs/clear-verify-wg-gen2869.log`, `…gen2870.log`; ack cocok
persis, job absen, tanpa rekonsiliasi efek karena exit 0
terverifikasi). Perbaikan metode: uji negatif memegang flock
singlewriter + intent selama run; rerun bersih 20/0.

## 2) Refresh freeze kandidat + regresi kanonis konfigurasi final

Manifest persis snapshot 13 Des 2026 19:13 WIB:
`audit49-work/MANIFEST.tsv` SHA256
`afbe7f9255efccbc4179ee5f1212378d6da2b4b5381f5ba16a4174f5579909e2`
(container ID/image/env/extra_hosts/restart + SHA256 semua berkas
Paylist kanonis + wrapper host kedua billing). Ringkas SHA kunci:

- Run-lib kedua host identik:
  `4684eca420cb667cd175dadd28c9e9605712438e5da12b03947e52983ddaf885`
- wg container `042a49af4abfe4de2b6a2f926d5b52f3ec745881ce1f8bd4c84e555f4198c050`,
  image `sha256:faae0a736491f9cb33547d9204632f9b67a903966ceaf3bf2743d7d6c4f3fb96`,
  env `PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send`,
  `effect_outbox.php`
  `28b3b36fc98e75dff252caf3ae4bccc7d1044b5cfb7187537cb8f71b643d17eb`
  (lihat catatan drift paralel di bawah).
- deV2 container `927b24aa931bae79b05d5d46b7274b73d940243f9052a2ab143708cb1eab41bc`,
  image `sha256:5670c236aa853639ff994fc3ba5a06149f435b2d99d4e8bda62df7a9eab28988`,
  env WA absen, `effect_outbox.php` `c20dcb01…`,
  `qris_match.php` `ceedfaf6…`, `functions/kontak.php` `74ac039f…`.

Regresi kanonis di-rerun pada konfigurasi final itu (drive audit46
yang sama, assertion finansial tidak dilemahkan; yang berubah
hanya stub harness menjawab `/identity` dan pin SHA drive
diperbarui ke SHA final). Hitungan `^PASS`/`^FAIL` per log suite,
log lengkap di `audit49-work/logs/regresi-wg-host/` dan
`regresi-dev2-host/`, termasuk log gagal:

### warganet staging (19:01–19:11 WIB)

| Suite | Hasil persis |
|---|---|
| wg-d20 | **179 PASS, 0 FAIL** (rerun; run1 abort pin SHA, di bawah) |
| wg-cross | **97 PASS, 0 FAIL** (rerun; run1 abort pin SHA) |
| wg-x4c | **132 PASS, 0 FAIL** (rerun; run1 abort pin SHA) |
| wg-mt | **82 PASS, 0 FAIL** |
| wg-manual-a41 | **62 PASS, 0 FAIL** |
| wg-manual-a42 | **43 PASS, 0 FAIL** |
| wg-containment | **44 PASS, 0 FAIL** |
| wg-ddl-migv3 | **NOT RUN** (di luar daftar kanonis tugas; DDL tidak berubah) |

Total final wg **639 PASS, 0 FAIL**.

### deV2 (19:01–19:14 WIB)

| Suite | Hasil persis |
|---|---|
| dev2-d20 | **170 PASS, 0 FAIL** (rerun; run1 abort pin SHA) |
| dev2-x4c (suite cross/x4c deV2) | **108 PASS, 0 FAIL** (rerun; run1 abort pin SHA) |
| dev2-mt (termasuk t11 manual) | **100 PASS, 0 FAIL** |
| dev2-manual-a41 | **70 PASS, 0 FAIL** |
| dev2-manual-a42 | **11 PASS, 0 FAIL** |
| dev2-containment | **44 PASS, 0 FAIL** (rerun; run1 43/1, di bawah) |

Total final deV2 **503 PASS, 0 FAIL**. Tidak ada suite cross
terpisah deV2 (drive cross lama nonaktif pra-fence, sama seperti
audit46; x4c adalah suite cross/x4c deV2).

### Kegagalan regresi yang dipertahankan

1. **Abort pin SHA run1** (wg-d20/cross/x4c, dev2-d20/x4c):
   `SHA-TIDAK-COCOK — BERHENTI` rc=4, 0 PASS/0 FAIL, karena pin
   drive masih SHA pra-audit49. Pin diperbarui ke SHA final
   persis, suite di-rerun bersih di atas. Log run1 dipertahankan
   (`*-run1*.log`).
2. **dev2-containment run1 43/1**: `FAIL fence tetap absen
   sesudah penolakan langsung` — fence tick cron hadir saat cek;
   rerun tersendiri 44/0, kedua log dipertahankan.
3. **Drift paralel wg**: `effect_outbox.php` wg yang saya deploy
   (`6d39ec83…`, 18:53:52) berubah 18:54:34 menjadi `28b3b36f…`
   oleh pekerjaan paralel lain — diff persis satu baris komentar
   (`cron/status-fonnte.php` dihapus dari komentar), patch
   identitas audit49 utuh di dalamnya. Freeze memaku SHA terkini
   `28b3b36f…` dan regresi final jalan di atasnya. Saat manifest
   diambil (19:13) deV2 juga sedang dipegang deploy paralel lain
   (fence label `deploy` generation 3684 + intent) — tidak
   disentuh; manifest adalah snapshot terpaku pada jam itu, dan
   perubahan paralel sesudahnya berada di luar freeze ini sampai
   manifest di-refresh lagi.

## Integritas state (awal = akhir)

- Log 918/919/920 tetap `logged` 3/3, `applied_at` NULL, hash
  `c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
  kedua billing, tanpa replay — awal dan akhir.
- Klaim nonfixture per-baris identik: wg `[61,"115932722886"]`,
  root `paylist_spent_claims` n=61 `f8729922…`, quarantine/
  ambiguity 0, PER-ROW-IDENTIK; deV2 spent 73, root
  `qris_spent_claims` n=73 `8bbd1571…`, quarantine 0,
  PER-ROW-IDENTIK.
- Effect outbox 0 dan prov 0 kedua billing di akhir; fixture
  bersih. Alert outbox wg berubah 34→36 selama jendela (baris
  alert staging dari kasus ambigu regresi/cron, bukan fixture
  yang dikirim live); deV2 tetap 42, pending 0. Tidak diklaim
  identik untuk alert outbox wg.
- Smoke akhir deploy: root 302, notify GET 405 kedua billing.

## NOT RUN / residual jujur

- DDL migv3, DDL live, D-state: **NOT RUN**.
- Render UI browser: **NOT RUN** (tidak ada perubahan UI).
- Produksi, merge, pilot, capture, replay antrean lama, kirim
  WA/email/router live, response-loss/D17: **NOT RUN**, tidak
  diotorisasi. D19 tetap owner-handled. B14/CAPTURE tetap HOLD.
- Egress/prearm, rollback journal, kredensial produksi dari
  audit `7668597945` adalah bagian tugas lain, **tidak dikerjakan
  di sini** dan tidak diklaim tertutup oleh berkas ini.
- Env stub permanen wg: tick worker yang menemukan baris WA saat
  stub tidak jalan kini tidak menerima env (probe identitas
  gagal) dan baris requeue fail-closed — setara keadaan
  env-hilang dari sisi egress, tanpa kirim live.
- Container lama `warganet-staging-pre-a47-20261213` masih ada
  berhenti sebagai rollback audit47; tidak disentuh.

Mohon **re-audit independen terarah** atas audit49 ini: identitas
stub tetap (port 18099 persis + penanda `/identity` di run-lib dan
worker, kontrol negatif listener salah/stub hilang nol payload,
alert terpisah kedua billing), identitas container immutable
lintas inspect/create, run-lib kedua host identik
`4684eca4…`, dan freeze/regresi final wg 639/0 + deV2 503/0 pada
manifest `afbe7f92…` (dengan abort pin SHA run1, containment
run1 43/1, dan drift paralel wg dinyatakan). Tanpa
GO/merge/produksi/pilot/capture sampai owner memutuskan sesudah
re-audit. Status **PARTIAL / RELEASE HOLD**.
