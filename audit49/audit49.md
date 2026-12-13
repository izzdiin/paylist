# Audit49 — Egress admisi fail-closed, rollback SIGKILL journal, identitas stub WA, sisa Audit48 (staging saja)

**Tanggal:** 13 Des 2026. **Referensi:** re-audit ChatGPT PR #8
`7668597945` atas audit46/47 + sisa Audit48.
**Status: PARTIAL / RELEASE HOLD** — bukan GO. Tanpa produksi baru,
merge, pilot, capture, replay, dan kirim WA/email/router live.
D19 tetap owner-handled, D17/response-loss **NOT RUN**,
B14/CAPTURE tetap HOLD. Log 918/919/920 tetap `logged` utuh
(`applied_at` NULL, 3/3) di kedua billing awal–akhir semua bagian.

Bukti terbit di direktori `audit49/` branch `fix/mvp-p1-legacy`:
tiga berkas bukti di bawah, dua manifest, source/log relevan
(`work/` = audit49-work, `a49/` = harness sisa Audit48).
Log run gagal dipertahankan, tidak dihapus dari hitungan.

## 1) Egress deV2 + rollback SIGKILL — `audit49-egress-rollback.md`

| Item | Hasil |
|---|---|
| Sim egress negatif (prefix kontigu `DEV2-EGRESS-*`, ACCEPT terselip ×4 ditolak, stray ditolak+pause, prearm saja, konkuren) | **44 PASS / 1 FAIL** — FAIL tick worker manual dilewati lock pekerjaan paralel; tick sama PASS run2 + cron alami jalan. Bukan kegagalan egress |
| Established per destinasi | **PASS** — koneksi existing tak terotorisasi: HELLO1 sampai, sesudah reconcile HELLO2 tidak sampai |
| Update atomik terserialisasi | **PASS** — `iptables-restore --noflush` satu transaksi di bawah flock + xtables lock; 4 reconcile + 3 apply/3 check konkuren exit 0; rekonsiliasi gagal = tetap paused |
| Admisi fail-closed | **PASS** — deV2 `restart=no` + unit prearm `Before=docker.service` + admission unit; prearm gagal = deV2 tetap `exited`, marker tercatat, tidak di-start |
| Restart daemon Docker nyata | **NOT RUN** — host bersama produksi, butuh otorisasi owner terpisah |
| Rollback journal durable JSONL fsync per tahap, SIGKILL tiap tahap | lokal **65/0**, warganet staging **193/0**, deV2 **191/0** rerun bersih (run1 177/16 state basi pekerjaan paralel, semua FAIL hanya `state identik`; log dipertahankan) |

## 2) Identitas stub WA + freeze/regresi — `audit49-stub-freeze.md`

- Run-lib kanonis kedua host identik SHA `4684eca4…`; env stub hanya
  persis `http://127.0.0.1:18099/send` + penanda identitas
  `PAYLIST-WA-STUB-IDENTITY-v1` di `/identity`, dicek run-lib sebelum
  env diteruskan dan diulang worker tepat sebelum POST. Port/path
  lain, `localhost`, IP LAN, gateway nyata = ditolak 125 sebelum fence.
- Identitas container target immutable: nama di-resolve sekali ke ID
  64-hex; inspect/exec/probe/`docker create --network container:<ID>`
  semua memakai ID itu, nama dicek ulang sebelum create.
- Kontrol negatif: unit helper **25/0**, live wg **20/0**, live deV2
  shell **12/0** + PHP **10/0 ×3 mode**. Stub hilang dan listener
  lokal salah = nol POST, nol payload (hanya probe `GET /identity`);
  stub benar = tepat 1 POST. Jalur alert diverifikasi terpisah kedua
  billing (wg alert hardcode gateway internal + extra_hosts loopback
  ditolak; deV2 alert menuntut penanda yang sama).
- Regresi kanonis konfigurasi final: wg **639 PASS / 0 FAIL**,
  deV2 **503 PASS / 0 FAIL**, manifest freeze `afbe7f92…`
  (`MANIFEST.tsv`, snapshot 13 Des 19:13 WIB). Abort pin SHA run1,
  dev2-containment run1 43/1, dan drift paralel satu baris komentar
  `effect_outbox.php` wg dinyatakan di berkas bukti; log gagal terbit.
- NOT RUN bagian ini: DDL migv3/live, render UI browser (tidak ada
  perubahan UI).

## 3) Sisa Audit48 — `audit49-audit48.md`

- WG staging diselaraskan: grep `fonnte|tokenwa` webroot **0 berkas**;
  harness WG **44 PASS / 0 FAIL** (servicechange, OTP, endpoint
  terhapus 404/401 fail-closed, Tripay callback bertanda tangan sah
  settle tepat 1x, ganda `duplicate`, EXPIRED sesudah PAID tidak
  menurunkan status). Run antara 22/20 → 25/19 → 38/6 dipertahankan.
- Perbaikan staging yang ditemukan harness: guard duplikat Tripay WG
  `SELECT id` → `SELECT id_pembayaran FROM pemasukan` (PK benar;
  query lama melempar exception PHP 8.4 sebelum settlement), dan
  `.htaccess` WG staging mode 600 → 644. Backup `.bak` di luar
  webroot mode 600/700.
- Fixture deV2 **19 PASS / 0 FAIL** (run antara 13/6 cacat harness
  `operation_key` terlalu pendek, diperbaiki lalu rerun; sempat
  BLOCKED pekerja paralel, dijalankan sesudah drive selesai).
- Simulasi browser UI WG staging **25 PASS / 0 FAIL**, pageerror nol.
- Eksposur dibatasi: 20 berkas backup WG staging cocok pola lama kini
  mode 600, 8 direktori induk 700; backup audit48 v2New 700/600;
  log tidak dipotong/dihapus. Pemanggil endpoint terhapus: 0 rujukan
  kode/cron/unit kedua host staging.
- Dependensi `tokenwa` v2New (read-only): skema produksi `v2` tidak
  punya tabel `tokenwa`, view/routine/trigger/event/FK 0, kode+cron
  0 rujukan — tidak ada yang perlu di-drop di v2New.
- Insiden proses dicatat tanpa nilai: nilai token lama sempat tampil
  di output tool internal pada pekerjaan sebelumnya; tidak dicatat
  dan tidak diulang di bukti mana pun. **Owner mengonfirmasi
  13 Des 2026 18:48 WIB token Fonnte provider sudah dihapus/dicabut
  di sisi provider** (konfirmasi teredaksi, tanpa nilai token).

## Residual / NOT RUN jujur

- **Restart daemon Docker nyata: NOT RUN.** Terbukti prearm/admisi/
  pause/rekonsiliasi + simulasi wipe DOCKER-USER + kegagalan prearm;
  urutan persis unit terhadap start dockerd dan perilaku dockerd atas
  rantai khusus saat recreate belum terbukti dari restart nyata.
  Butuh otorisasi owner terpisah.
- **Guard Tripay produksi: keputusan owner.** Perbaikan PK guard
  duplikat baru terpasang+terbukti di WG staging; apakah berkas
  produksi warganet/v2New membawa query yang sama dan perlu
  diperbaiki adalah keputusan owner terpisah — produksi tidak
  disentuh di sini.
- **Drop `tokenwa` WG: belum, keputusan owner.** Tabel masih ada di
  skema `warganet` (1 baris) dan skema staging lain (0 baris);
  rujukan kode/cron 0. Tidak di-drop pada pekerjaan ini; dump baris
  sebelum drop belum dibuat.
- **C1/C2 backup cutover lama tidak disentuh** (mode direktori 755
  tercatat apa adanya) — keputusan owner terpisah.
- Scheduler MikroTik live endpoint cron WG terhapus, kirim WA/OTP/
  pembayaran nyata, render terautentikasi promo member, SIGKILL
  host/power-loss nyata, jaringan staging terpisah dari
  `html_default`, IPv6 ip6tables berkunci sumber: **NOT RUN** /
  residual seperti dirinci berkas bukti.
- Produksi baru, merge, pilot, capture, replay, D17/response-loss:
  **NOT RUN**, tidak diotorisasi. D19 owner-handled, B14/CAPTURE HOLD.

Mohon **re-audit independen terarah** atas bundle audit49 ini:
egress admisi/prefix kontigu/atomik + rollback journal SIGKILL,
identitas stub tetap + container immutable + freeze/regresi final,
dan sisa Audit48 staging termasuk konfirmasi pencabutan token
provider teredaksi di atas. Tanpa GO/merge/produksi/pilot/capture
sampai owner memutuskan sesudah re-audit, termasuk otorisasi
terpisah untuk restart daemon Docker nyata, guard Tripay produksi,
drop `tokenwa` WG, dan C1/C2. Status **PARTIAL / RELEASE HOLD**.
