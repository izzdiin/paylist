# Audit53 — Freeze kandidat terpaku + regresi kanonis (staging saja)

**Tanggal:** 14 Des 2026 ±07:29–07:47 WIB. **Status: PARTIAL /
RELEASE HOLD.** Kandidat: warganet staging laptopgrt2 :3110 + deV2
stbjkt :4600 + source Android D34. Tanpa produksi, merge, pilot,
capture, replay, kirim live. 918/919/920 dilestarikan.

## Manifest sebelum/sesudah

`MANIFEST-freeze.tsv` SHA256
`a4df7f88723e64c63f15a0af5112bf38cecda9689623f9061f393ff004763629`
(686 baris): container/image/env/extra_hosts/restart, SHA256 berkas
kanonis + wrapper kedua billing, skema + indeks persis semua tabel
paylist/qris/OTP (warganet 25 tabel, deV2 20 tabel), hash source
Android D34, APK `bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`
(2.685.784 byte, tidak dipasang). Manifest akhir identik dengan awal
di kedua billing selain baris host/waktu (diff kosong, log
`manifest-diff-wg/dev2.log`).

Butir wajib D35 terpaku: `paylist_match.php`
`45ea6a2f289522518671903494a2ef7433846bb5d0701d70b549a59eaa1cbbc4`,
`paylist_alert_config enabled=0`, cron
`/etc/cron.d/wg-staging-alert-worker` absen (effect + watchdog tetap
ada). Pin SHA drive warganet diperbarui 69c7a42e… → 45ea6a2f… sesuai
hash live D35; assertion finansial tidak dilemahkan. Catatan jujur:
deV2 `qris_alert_config enabled=1` di DB, enqueue deV2 NO-OP di kode
(audit52-d33 §2, KEEP DISABLED), tidak disentuh audit53.

Mapping commit: basis bukti audit52 head
`f8773059a88d6241c6b8380a7bbd8aa39446b11c` di branch
`fix/mvp-p1-legacy`; commit bukti audit53 adalah head publish bundle
ini, dicatat di laporan/komentar sesudah publish (tidak bisa memuat
hash-nya sendiri). Source staging terpaku oleh hash berkas di
manifest, bukan oleh commit source terpisah.

## Regresi kanonis — hasil persis

Warganet: d20 179/0, cross 97/0, x4c 132/0, mt 82/0, manual-a41
62/0, manual-a42 43/0, containment 44/0 → **639 PASS / 0 FAIL**.
Kegagalan dipertahankan: containment run1 **42/2** karena stub
real-effect mengharapkan FENCE-REFUSED dari flush alert, sedangkan
guard D35 mengembalikan `disabled=1` tanpa mutasi sebelum fence.
Stub diperbarui menerima hanya hasil disabled persis itu (sent=0,
reaped=0) sebagai penolakan; rerun containment **44/0**. Log run1
`wg-containment-run1-alertdisabled.log` terbit apa adanya.

deV2: d20 170/0, x4c 108/0, mt 100/0, manual-a41 70/0, manual-a42
11/0, containment 44/0 → **503 PASS / 0 FAIL**, tanpa kegagalan.

Tes terarah audit53: D34 unit Android **43/0**, D35 fixture
enqueue/flush sintetis nol mutasi, fence injeksi sintetis **34/0**.

## Integritas state awal = akhir

- 918/919/920 `logged` 3/3, `applied_at` NULL, hash agregat
  `c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
  kedua billing; digest per baris di log per-row/state.
- Klaim nonfixture per-baris identik: warganet 61 baris root
  `f8729922…`, PER-ROW-IDENTIK; deV2 spent 73 root `8bbd1571…`,
  karantina 0, PER-ROW-IDENTIK.
- Alert outbox warganet tetap 38 (failed 6, cancelled 32) selama
  regresi — nol enqueue baru sesudah D35; deV2 alert 42 pending 0.
  Effect outbox + prov 0 kedua billing. Smoke root 302, notify GET
  405, fence web 403; fence/intent host absen akhir; tidak ada sisa
  job container.

## NOT RUN

DDL migv3/live, D17 response-loss (**BLOCKED/NOT RUN**, tetap gate),
uji perangkat ZTE/UI Android, race fence live, produksi, merge,
pilot, capture, replay, kirim live: **NOT RUN**. D19 owner-handled,
B14/CAPTURE HOLD.
