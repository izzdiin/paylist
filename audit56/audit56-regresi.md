# Audit56 (Pekerja D) — Rekonsiliasi regresi kanonis sesudah kandidat P0+D36

**Tanggal:** 14 Desember 2026, ±17:55–19:25 WIB. **Status: PARTIAL /
RELEASE HOLD** (regresi kanonis hijau penuh; status rilis tidak berubah).
Staging saja: warganet laptopgrt2 (`warganet-staging` :3110) dan deV2
stbjkt (`deV2` :4600), dijalankan sendiri berurutan tanpa run bersamaan.
Tanpa produksi, merge, pilot, capture, replay, kirim live, atau secret
di bukti ini. Log 918/919/920 kedua billing dilestarikan `logged`,
`applied_at` NULL, amount NULL, hash agregat
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
awal–akhir; antrean lama tidak di-flush (warganet effect 0, alert 38;
deV2 effect 0, alert 42 pending 0); per-row nonfixture identik
awal–akhir kedua billing; fixture bersih 0 sisa. Acuan:
`audit56-p0.md`, `audit56-d36.md`, `audit56-p1.md` (pekerja C:
warganet 515/161, deV2 466/37).

## Hasil akhir (kandidat persis, run bersih)

Kandidat: warganet match `e024592a…`, apply `0952b67e…`, notify
`5fa5302d…`, kode_unik_alloc `bb1791ee…`, checkout `6634c83b…`,
status-handler `98a2ed67…`; deV2 match `e5594e98…`, notify
`447d681a…`, apply **`e5d49a39…`** (berubah oleh perbaikan (b) di
bawah dari `8c20e597…`).

| Billing | Suite | Hasil persis |
|---|---|---|
| warganet | d20 / cross / x4c / mt / manual-a41 / manual-a42 / containment | 179/0, 97/0, 132/0, 82/0, 62/0, 43/0, 44/0 → **639 PASS / 0 FAIL** (19:00–19:07 WIB) |
| deV2 | d20 / x4c / mt / manual-a41 / manual-a42 / containment | 170/0, 108/0, 100/0, 70/0, 11/0, 44/0 → **503 PASS / 0 FAIL** (19:14–19:21 WIB) |

Smoke kedua staging: root 302, notify GET 405, fence web 403, flush
langsung container utama ditolak `FENCE-REFUSED`, fence+intent akhir
absen, tidak ada sisa job container. Uji ulang harness terkait sesudah
perbaikan (b): **P0 deV2 27/0, P0 warganet 27/0, D36 main deV2 49/0,
D36 main warganet 49/0**. Log: `audit56-regresi-work/logs/`
(`regresi-wg-3.log`, `regresi-dev2-2.log`, `p0-*-rerun.log`,
`d36-*-rerun.log`); suite terpatch di `audit56-regresi-work/regresi/`
(salinan `audit56-work/regresi/`, aslinya tidak diubah), terpasang di
`/root/a56-regresi2` kedua host.

## Klasifikasi kegagalan pekerja C + tindakan

### (a) Assertion/fixture usang karena perilaku sengaja berubah

1. **Klaim per-event yatim fixture (penyebab terbesar).** Cleanup
   harness lama menghapus log/payment fixture tetapi tidak tabel baru
   P0 `paylist_event_claims`/`qris_event_claims`; identitas event
   fixture (nominal+teks+notif_time tetap) dipakai ulang tiap run,
   sehingga apply pemenang run berikutnya ditolak klaim per-event
   milik log fixture yang sudah dihapus (terbukti `via=event-claim
   suspected_of=<log lama>`). Yatim terukur: warganet 109, deV2 49
   (log DAN target sudah tidak ada). Tindakan: cleanup/setup tiap
   harness kini menghapus klaim per-event milik log fixture sebelum
   log dihapus (pola yang sama seperti klaim spent/resi yang sudah
   ada), plus purge satu kali klaim yatim log+target-hilang di awal
   run dengan hitungan tercatat (109/49; run berikut 0). Klaim dengan
   log/target masih ada tidak disentuh. Ini kebersihan fixture, bukan
   pelemahan assertion: assertion tepat-satu-kredit, karantina, dan
   idempotensi tidak berubah. Kelompok yang sembuh: wg cross x4a/x4b,
   wg x4c x1–x4, deV2 x4c C1/C4/C5/release/legit/shopee/nocand,
   deV2 d20-restart.
2. **d20-conc-B ambiguous (kedua billing).** Event diterima 100 jam
   lalu, kandidat fixture lahir sekarang → P0
   `candidate-postdates-event` mengarantina sebelum ambiguous.
   Maksud skenario adalah ambiguous 2 kandidat, jadi waktu lahir
   fixture dimundurkan (warganet `payment.waktu` −101 jam; deV2
   `proforma.tanggal_terbit` −5 hari), assertion ambiguous 2 kandidat
   tetap persis. Perilaku postdates sendiri teruji harness P0 S1.
3. **Topup manual-a41 warganet (3 FAIL).** Fixture lama
   `kode_unik=NULL, tagihan=nominal log`; validasi kode/dasar apply
   topup (audit54) menolaknya (`target basi — kode/dasar top-up`).
   Checkout QRIS nyata mengalokasi kode dan nominal =
   tagihan+fee 0,7%+kode, saldo dikredit tagihan. Fixture dibuat
   realistis (kode 141, nominal log = tagihan+fee+kode); assertion
   saldo/riwayat berantai tidak berubah.
4. Tidak ada fixture EXPIRED di suite kanonis, jadi retensi D36 tidak
   mengubah assertion suite ini (terverifikasi grep; D36 teruji
   harness-nya sendiri, diulang 49/0 di atas).

### (b) Cacat nyata kandidat — diperbaiki staging deV2

**Penolakan klaim per-event di apply deV2 mengesahkan klaim spent
yang baru ditanam.** Jalur karantina `!$evOk` (dan jalur fungsi
klaim hilang) melakukan `commit()` atas transaksi yang sudah menanam
klaim spent nominal + klaim resi untuk log yang ditolak, padahal
catatannya berbunyi "ditolak tanpa efek". Akibat terukur di regresi
pekerja C: repost berikutnya tertahan `via=spent-claim` milik log
yang gagal (bukan `notif-time` pemenang), dan nominal terblokir
untuk pembayaran sah berikutnya sampai operator melepas. Perbaikan:
`rollback()` dulu, lalu catatan karantina ditulis di transaksi baru
(klaim lama yang sudah commit tidak terpengaruh rollback; pola wg
sudah rollback lewat exception). Berkas
`bayarQR/qris_apply.php` deV2: `8c20e597…` → `e5d49a39…`, mode 644,
`php -l` bersih, smoke root 302 + notify GET 405, backup `.bak` di
luar webroot `stbjkt:/usr/local/app/deV2/backup-audit56-regresi-20261214/bayarQR/`,
pin SHA drive deV2 diperbarui. Uji ulang: regresi deV2 503/0 +
harness P0 27/0 + D36 49/0 di atas.

### (c) Gangguan fence/lingkungan — rerun bersih

1. **Fence kotor persisten + late-start.** Job container di
   laptopgrt2 terukur mulai 39 detik (jendela `start_by` default
   20 detik) saat box terbebani build webapp Hermes (node RSS
   ±1,1 GB dari RAM 1,8 GB, load 8,14) → `LATE-START-REFUSED`, fence
   ditinggal kotor, semua flush job berikutnya `FENCE-REFUSED`
   beruntun (kelompok x5 cross/x4c, mt 61 FAIL, worker-source a41,
   containment fence-awal). Cron worker/watchdog tiap menit ikut
   menabrak (watchdog gen5818 late-start, fence kotor sampai
   clear-verify operator). Tindakan rerun bersih, assertion tidak
   diubah: (i) intent deploy disegarkan tiap 45 detik selama regresi
   agar cron staging dilewati (bukan dimatikan); (ii) sebelum tiap
   suite, tunggu fence absen maks 90 detik, bila tetap kotor DAN
   tidak ada job container hidup → clear-verify operator tercatat di
   log; (iii) wrapper flush harness memakai override resmi run-lib
   `PRL_START_BY_OVERRIDE=now+120` + `PRL_HOST_TIMEOUT=180`;
   (iv) containment seksi 7 menunggu job `a44stub` terdaftar spesifik
   (sebelumnya membaca fence apa pun yang ada lebih dulu).
2. Run antara yang jujur dicatat: wg run-1 574 PASS/102 FAIL (semua
   sisa fence di atas; d20/cross-x4/x4c-x1–x4/a41-topup sudah
   sembuh), wg run-2 dihentikan di tengah x4c sesudah pola yang sama
   terkonfirmasi, dev2 run-1 terputus restart runtime sesudah mt
   100/0 lalu diulang penuh detached. Angka hijau di tabel adalah
   run penuh sesudahnya, bukan gabungan potongan.

## Residual / NOT RUN

- **Jendela `start_by` default 20 detik tidak cukup di laptopgrt2
  saat terbebani**: cron nyata (watchdog/effect) juga late-start dan
  meninggalkan fence kotor yang memblokir tick berikutnya sampai
  clear-verify operator (terbukti gen5818, gen5830/5831). Harness
  memakai override 120 detik; apakah default run-lib dinaikkan atau
  beban box dikurangi adalah keputusan owner/auditor — tidak diubah
  di pekerjaan ini, dan containment dengan jendela default di bawah
  beban penuh belum terbukti hijau.
- Purge klaim yatim hanya untuk log+target yang keduanya sudah
  hilang (fixture). Klaim per-event produksi/port tetap wilayah
  keputusan port P0; tidak ada klaim nonfixture yang dihapus
  (per-row identik, spent nonfixture warganet 46 / deV2 57 tetap).
- E2E terautentikasi HTTP notify, handler callback asli, alokasi
  kode end-to-end (deny-list basi), DDL migv3, D17 response-loss:
  **NOT RUN** (sama seperti audit56-p1). D19 owner. B14/CAPTURE
  tetap false.
- Merge/pilot/capture/deploy produksi/replay: tidak diotorisasi,
  tidak dilakukan. Status tetap **PARTIAL / RELEASE HOLD**; temuan
  P1 callback-EXPIRED dan kunci Tripay staging dari pekerja C tidak
  berubah oleh pekerjaan ini. Tidak ada publish/post GitHub.
