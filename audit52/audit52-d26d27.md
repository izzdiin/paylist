# Audit52 — D26+D27: induk C1/C2 dan backup C3

**Tanggal:** 14 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Keputusan owner relay PR #8 7682265329. Tanpa perubahan permission/ownership,
tanpa pindah backup, tanpa hapus, tanpa gangguan produksi.

Catatan jujur: akses SSH live pekerja D26/D27 terblokir kebijakan pada run ini;
sesudah penolakan itu tidak di-reroute/di-rephrase. Fakta di bawah dari bukti
audit50/audit51, **belum terverifikasi ulang live 14 Des (BLOCKED)**.

## D26 — Induk C1/C2 (stbjkt): pemeriksaan + rencana

Fakta audit51: `/usr/local/app` dan `/usr/local/app/v2New` mode 777 tanpa
sticky, owner www-data; pohon `backup-cutover-20261024` 700/600 root, tanpa
ACL/immutable, digest baseline per berkas 23/23 + agregat `4f47cf69…`.
www-data dan nobody ditolak membaca isi, tetapi induk dapat ditulis/dilalui
sehingga rename entri puncak backup mungkin secara POSIX. Risiko =
ketersediaan/integritas jalur pemulihan, bukan kerahasiaan. Risiko sama untuk
entri `v2New` sendiri.

Belum terinventarisasi live (BLOCKED): penulis nyata ke induk, bind mount
container, proses www-data, cron/systemd pengacu path, vhost, tipe filesystem,
user login-capable. Wajib sebelum eksekusi apa pun.

Opsi pengamanan:
1. Pindah pohon backup ke induk root-only di luar pohon aplikasi — menutup
   risiko rename C1/C2 tanpa menyentuh aplikasi produksi; jalur pemulihan
   berubah, verifikasi digest sebelum/sesudah wajib; risiko rename `v2New`
   tidak tertutup.
2. Induk 755 root:root — menutup rename backup + aplikasi, risiko produksi
   tertinggi bila aplikasi/deploy/cron menulis entri level induk sebagai
   www-data; wajib inventarisasi + uji + rollback.
3. Sticky 1777 saja — menghalangi non-pemilik, tidak cukup: www-data pemilik
   induk tetap bisa rename. Bukan penutup temuan.
4. `chattr +i` direktori puncak — efektif tanpa ubah permission aplikasi;
   dukungan filesystem + prosedur lepas flag saat recovery wajib tertulis;
   backup berikutnya ke path sama bisa gagal.
5. Kombinasi bertahap — sticky mitigasi parsial + Opsi 1 penutup C1/C2 +
   Opsi 2 dievaluasi terpisah sebagai pengerasan produksi.

**Rekomendasi: Opsi 5, Opsi 1 sebagai penutup C1/C2.** Gerbang sebelum
eksekusi terpisah: verifikasi live mode/owner + digest cocok baseline,
inventarisasi dependensi read-only, catat permission sebelum + rollback,
persetujuan eksekusi terpisah owner, verifikasi digest sesudah + uji penolakan
rename entri uji + smoke produksi.

Diubah: tidak ada.

## D27 — Backup C3 (laptopgrt): berhenti, nol perubahan

Fakta audit50: 3 berkas `.bak` di
`/usr/local/app/app-warganet-backups/20261125-bak-webroot/`, ter-mount ke
container warganet sebagai `/var/backups-warganet`, SSH bukan root. Pengetatan
root-only berisiko memutus akses container.

Belum terverifikasi (BLOCKED): UID/GID berkas dan proses container, mode mount
ro/rw, kebutuhan tulis container, mode rantai induk saat ini, jalur recovery.

Keputusan: **berhenti, nol perubahan** — dampak tak dapat dipastikan, sesuai
aturan D27. Permission sebelum/sesudah tidak dicatat karena tidak ada perubahan
dan keadaan saat ini belum terukur live.

Rencana bersyarat sesi berikutnya: ukur stat + docker inspect mount (RW, user
container) + uji akses user SSH; tentukan kebutuhan minimum container;
kandidat 750/640 grup GID container atau 700/600 pemilik UID container hanya
bila terbukti kompatibel (uji entri uji + smoke); bila UID container root tanpa
remap, nyatakan residual terhadap proses container sendiri; catat permission
sebelum/sesudah teredaksi + rollback; recovery terbukti bisa membaca (metadata
saja, isi tidak ditampilkan).

## Residual

- D26: rencana selesai; inventarisasi + verifikasi live BLOCKED; risiko rename
  induk terbuka sampai verifikasi + persetujuan eksekusi terpisah.
- D27: belum terverifikasi, nol perubahan.
- PARTIAL / RELEASE HOLD, B14/CAPTURE HOLD. Tanpa merge/pilot/capture/replay/
  kirim live/deploy produksi.
