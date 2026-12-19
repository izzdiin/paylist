# Audit48 — Verifikasi + penghapusan Fonnte produksi (v2New + warganet)

**Tanggal:** 13 Des 2026. **Keputusan owner:** produksi sudah memakai wa.netter.my.id, Fonnte lama tidak digunakan, cek dengan bukti. **Status: PARTIAL / RELEASE HOLD**, D19 owner-handled, D17 NOT RUN. Pencabutan token di provider Fonnte tetap owner.

## v2New produksi — jalur mati terverifikasi, dibersihkan

Bukti: log akses 24 Okt–13 Des 110.379 baris, cust/in, servicechange, regist/grup*, import_session 0 hit; tabel `tokenwa` 0 baris; tidak ada cron Fonnte; OTP login + notif pembayaran aktif lewat wa.netter.my.id.
- V1 cust/in.php, V2 task/servicechange.php: dialihkan ke gateway internal pola finance/in.
- V3–V5 regist/grup*.php bertoken dihapus; V6/V7 promo member entri bertautan token dicabut; V8/V9 komentar dibersihkan.
- D1 tabel tokenwa di-drop sesudah rujukan nol + 0 baris.
- Grep fonnte|tokenwa html live nol; php -l bersih, mode 644; smoke 302/200/401; browser UI 13/0 pageerror nol. Backup non-token di luar webroot 700/600, berkas bertoken hash saja.
- Rincian: audit48-v2new.md. NOT RUN: render terautentikasi promo, kirim WA nyata jalur alihan/OTP. C1/C2 backup cutover luar webroot tidak disentuh.

## Warganet produksi — jalur kirim mati, satu jalur hidup dialihkan

Bukti: cron host hanya status.php 10:00 + proforma.php 10:05 (gateway internal wawarga); scheduler MikroTik ekspor .rsc semua disabled; log 25 Nov–13 Des 0 hit item Fonnte kecuali finance/in.php hidup (5 hit, terakhir 12 Des); report Des 20 kiriman semua gateway internal.
- Dihapus: W1–W4 cron fonnte, W6 cust/save.php, W8/W9 bill WA, W16 hotspot-review.rsc webroot.
- Dialihkan ke wawarga: W5 cust/in.php, W7 finance/in.php (hidup), W15 servicechange, W13 login_otp.php. W10–W12 promo tautan token dinetralkan. W14 Tripay query tokenwa dibuang, host disamakan wawarga.netter.my.id (keputusan tercatat untuk owner).
- Grep fonnte|tokenwa webroot 0 berkas; php -l bersih, mode 644; smoke 302/200/401; UI promo 21/0. Tabel tokenwa warganet (1 baris) ditinggalkan, rujukan kode 0, drop menunggu owner.
- Rincian: audit48-warganet.md. NOT RUN: kirim WA nyata jalur konversi, scheduler MikroTik live.

## Catatan jujur

Satu nilai token regist lama sempat tampil di keluaran tool internal saat probe pertama v2New; tidak diulang di bukti mana pun, berkas sudah dihapus. Token yang pernah terekspos (promo, regist, rsc) sebaiknya dicabut/rotasi owner di provider Fonnte; menghapus berkas bukan pencabutan.

Mohon re-audit independen terarah atas bundle ini. Tanpa merge/pilot/capture/replay; perubahan produksi hanya penghapusan/pengalihan Fonnte sesuai keputusan owner.
