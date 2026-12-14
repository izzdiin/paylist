# Audit57 — Rencana containment rematch otomatis produksi (MENUNGGU otorisasi owner)

**Tanggal:** 14 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Dokumen rencana saja. **Tidak ada akses/ubahan produksi** dalam
pekerjaan ini; tidak ada inspeksi produksi (D30 ditolak tetap
berlaku). Semua opsi di bawah memerlukan **otorisasi owner
eksplisit per opsi per billing** sebelum eksekusi apa pun.
Acuan: audit ChatGPT PR #8 `7699301415` (P0 rematch retargeting,
port produksi belum aman, containment mendesak disarankan) dan
bukti staging `audit56-p0.md` / `audit56.md` §1.

## Risiko yang di-contain

Di produksi (berdasarkan audit55/56, bukan inspeksi baru):
v2New memilih kandidat nominal unik saat ini sebelum cek pemenang
historis, tanpa klaim spent/per-event, skema log tanpa kolom
spent/rematch staging; warganet produksi matcher inline di
`notify.php` tanpa klaim spent/per-event. Bentuk retarget terbukti
di staging sebelum patch: **R1** event `logged` lama + tagihan baru
bernominal sama → rematch melunasi tagihan baru; **R2** pemenang
callback tanpa klaim spent + event QRIS `logged` + tagihan B baru
bernominal sama → rematch melunasi B (dua pemasukan atas satu uang
QRIS + satu callback). Selama rematch otomatis/duplikat-rematch
berjalan di produksi, satu event lama bisa melunasi tagihan yang
bukan tujuannya, dan kredit ganda tidak terdeteksi otomatis.

Prinsip containment: hentikan jalur otomatis yang bisa retarget
tanpa menghentikan penerimaan pembayaran sah jalur utama
(notify event baru yang cocok kandidat yang sudah ada sebelum
event, callback provider), dan tanpa menghapus bukti apa pun.
Tidak ada opsi yang menghapus log/klaim/tombstone; semua karantina
terlihat dan bisa dilepas operator berbukti.

## Opsi A — Matikan rematch otomatis untuk event logged/loser lama

**Isi:** jalur rematch otomatis (duplikat-notify yang memicu
rematch, cron/sweep rematch bila ada, rematch saat kode lahir)
hanya memproses event yang diterima dalam jendela segar yang
disetujui owner (usulan awal: ≤ 72 jam, selaras jendela sidik
fail-safe P1) DAN kandidatnya lahir sebelum event; event
`logged`/loser lebih tua dari jendela tidak di-rematch otomatis,
tetap `logged` terlihat di antrean Perlu Tindakan untuk keputusan
manual berbukti. Notify event baru dan callback tidak diubah.

**Dampak:** retarget R1/R2 dari event lama berhenti; pembayaran
sah yang tertunda > jendela butuh pelepasan manual (beban operator
naik sebanding jumlah event tua yang sah). Risiko residual:
retarget dalam jendela segar masih mungkin (kandidat lahir sesudah
event dalam jendela), dan duplikat event segar atas pemenang
callback tanpa klaim masih bisa retarget bila tagihan B lahir
dalam jendela.

**Langkah (per billing, sesudah otorisasi):** (1) backup `.bak`
berkas matcher/notify di luar webroot + catat hash; (2) patch
gerbang umur event + eligibilitas waktu-lahir kandidat di jalur
rematch otomatis saja, fail-closed bila `received_at` hilang;
(3) `php -l`, smoke root/notify/callback, uji fixture sintetis
event tua vs segar di staging lebih dulu dengan patch yang sama;
(4) deploy jam sepi, pantau antrean `logged` + alert 24 jam.

**Rollback:** kembalikan berkas `.bak` (hash diverifikasi); tidak
ada perubahan skema, jadi rollback berkas aman — tetapi rollback
menghidupkan lagi risiko retarget, jadi rollback hanya bila
containment terbukti memblokir pembayaran sah jalur utama.

**Verifikasi:** fixture event tua tidak melunasi tagihan baru;
event segar sah tetap settle tepat sekali; hitungan `logged`
sebelum/sesudah + daftar event tua yang tertahan; tidak ada
pemasukan ganda pada sampel rekonsiliasi harian pilot.

## Opsi B — Karantina semua rematch (otomatis dimatikan total)

**Isi:** semua rematch (duplikat, kode-lahir, sweep) tidak
melunasi otomatis; setiap hasil rematch yang akan settle
dikarantina `logged` + catatan sebab, pelepasan hanya manual
berbukti per event (bukti independen: referensi provider/struk +
nominal + waktu). Notify event pertama yang cocok langsung dan
callback tetap otomatis.

**Dampak:** retarget lewat rematch berhenti total, termasuk dalam
jendela segar. Beban operator tertinggi: setiap pembayaran yang
semula pulih lewat rematch (mis. tagihan dibuat sesudah uang
masuk, duplikat sesudah gangguan) menunggu pelepasan manual;
SLA pelunasan jalur itu turun sampai port P0 penuh ter-deploy.
Risiko residual: jalur notify pertama sendiri memilih kandidat
saat ini — event yang pertama kali tiba sesudah tagihan B lahir
(mis. pengiriman pertama tertunda) masih bisa cocok ke B; itu
wilayah P0 generasi alokasi, bukan rematch.

**Langkah:** sama seperti A, gerbangnya total pada semua pemanggil
rematch; sediakan daftar karantina + prosedur pelepasan berbukti
tertulis untuk operator sebelum deploy; komunikasikan ke mitra
bahwa pelunasan tertunda bisa butuh konfirmasi manual.

**Rollback:** sama seperti A (berkas `.bak`, tanpa skema).

**Verifikasi:** fixture rematch duplikat/loser/kode-lahir semua
karantina nol kredit; pelepasan manual berbukti tepat sekali;
notify pertama + callback fixture tetap settle; antrean karantina
terpantau, tidak ada yang hilang diam-diam.

## Opsi C — Port P0 penuh ke produksi (penyelesaian, bukan containment)

**Isi:** port perbaikan staging audit56 (klaim per-event durable +
backfill, binding immutable, eligibilitas waktu-lahir, pemenang
historis lintas kanal, klaim atomik apply, pelepasan berbukti)
ditambah temuan audit57 P0 yang masih terbuka (toleransi 60 detik
+ fallback tanggal deV2, generasi alokasi immutable, lomba
callback lintas invoice). Bukan salin berkas staging: skema log
produksi berbeda, migrasi + backfill sebelum kode, verifikasi
skema produksi read-only saat port dirancang (perlu otorisasi
tersendiri).

**Dampak:** satu-satunya opsi yang menutup retarget secara
struktural dan mengembalikan rematch otomatis yang aman. Biaya
dan risiko deploy terbesar; selama port belum ter-deploy risiko
R1/R2 berjalan, jadi C tidak menggantikan containment A/B
sementara kecuali owner menerima risiko jendela port.

**Langkah:** otorisasi port per billing → desain migrasi/backfill
+ fenced rollback (fence writer generasi audit57: naikkan fence
sebelum rollback apa pun, writer lama ditolak DB) → uji staging
paritas skema produksi → deploy bertahap migrasi dulu, kode
kemudian, rekonsiliasi harian selama pilot.

**Rollback:** fenced — kode lama boleh dipasang untuk diagnosis
tetapi writer-nya ditolak trigger fence; pemulihan tulisan hanya
lewat forward fix. Rollback DB (hapus klaim/tombstone) dilarang.

**Verifikasi:** harness P0 paritas + regresi kanonis + rekonsiliasi
pilot; re-audit independen sebelum GO.

## Rekomendasi urutan (keputusan tetap owner)

1. **Opsi B** bila beban operator sanggup dan owner memprioritaskan
   nol retarget rematch; **Opsi A** bila beban manual B tidak
   sanggup, dengan residual jendela segar dicatat sebagai risiko
   diterima tertulis.
2. **Opsi C** dijadwalkan sesudah containment, bukan penggantinya.
3. Sampai salah satu ter-deploy: mitigasi manual audit56 tetap —
   jangan rematch massal log lama; periksa manual event `logged`
   yang nominalnya cocok tagihan lebih baru sebelum rematch/force.

## Yang diminta dari owner

Pilih A atau B (per billing boleh beda), jendela segar untuk A,
dan otorisasi eksekusi per billing; atau nyatakan risiko diterima
tanpa containment. Tanpa keputusan itu, dokumen ini tidak
mengeksekusi apa pun dan status tetap **PARTIAL / RELEASE HOLD**.
Tidak ada publish/posting dari pekerjaan ini.
