# Audit76 — Ratifikasi superset EXPIRED owner, rotasi kredensial staging warganet PASS, klarifikasi checklist Audit75 final

Status **HOLD preflight, bukan RELEASE APPROVED**. GO persiapan, HOLD eksekusi sampai gerbang hari-H per billing. Tanpa merge/pilot/rilis umum/capture/replay antrean lama/kirim live/charge nyata. Produksi tidak dimutasi. Jendela tetap: **Warganet Kamis 17 Desember 2026 02:00–03:00 WIB** (hard stop mutasi baru 02:55) dan **v2New Jumat 18 Desember 2026 02:00–03:30 WIB** (hard stop 03:25), v2New hanya sesudah Warganet terverifikasi. Satu FAIL preflight hari-H = jendela tidak dibuka / eksekusi berhenti di titik aman. Lestari: log 918/919/920, containment B ON, checkout Midtrans OFF, `min_writer_version=1`, B14/CAPTURE false, Tripay deferred, D19 owner, D35 alert disabled. First-delivery P0 produksi tetap terbuka sampai port ter-scope terverifikasi per billing.

Sumber: review independen Audit75 final `7768993410` (conditional GO) dan keputusan owner 16 Desember 2026. Rincian: `audit76-ratifikasi.md`, `audit76-rotasi.md`, checklist operatif diperbarui `audit75-checklist.md`, jadwal diperbarui `audit73-jadwal.md`.

## 1. Ratifikasi owner superset EXPIRED exporter legacy (audit76-ratifikasi.md)

Owner meratifikasi **superset EXPIRED pada exporter legacy sebagai kebijakan keamanan sementara**: boleh mengurangi ketersediaan alokasi (klaim yang sebenarnya bebas bisa ikut tertahan deny), tetapi tidak pernah melepas klaim yang belum pasti. **Tanpa mutasi EXPIRED** — bukan izin mengubah status/baris EXPIRED, bukan backfill, bukan perubahan kebijakan EXPIRED produksi di luar exporter deny legacy ini. Persetujuan exporter RO di stbjkt selama jendela Warganet sudah tercatat sebelumnya dan tidak diminta ulang.

Kewajiban verifikasi yang menyertai, tetap pekerjaan hari-H di dalam jendela: rumus legacy persis termasuk rentang nilai termasuk nol; identitas sumber persis dari state live hari-H (bukan staging, tanpa kunci/cron lintas lingkungan); grant akun exporter/RO terbatas least-privilege scope host persis, grant akun baru diverifikasi di dalam jendela sebelum dipakai; HMAC per arah, kunci staging tidak dipakai produksi; dua generasi deny segar dalam jendela + tick terjadwal pertama pasca-jendela sebagai pending closure. Sesudah DDL v2New transisi exporter penuh diverifikasi ulang; bila v2New berhenti di checkpoint DB, exporter penuh yang kompatibel harus tersedia atau alokasi Warganet tetap fail-closed dan operator diperingatkan.

## 2. Klarifikasi Audit75 final masuk checklist + jadwal

Lima klarifikasi diterapkan ke `audit75-checklist.md` dan dicatat sebagai addendum di `audit73-jadwal.md`; bila tafsir lama bertentangan, klarifikasi ini yang berlaku:

1. **70 tabel = hitungan harapan, bukan bukti paritas.** Sync pertama pasca-DDL Warganet diharapkan 70 tabel (39 lama + 31 baru), tetapi penutupan juga menuntut verifikasi definisi tabel/kolom/indeks dan trigger aktual di standby terhadap sumber serta kompatibilitas restore standby. Standby laptopgrt2 tidak ditetapkan failover sebelum sync itu terverifikasi.
2. **DDL parsial bukan checkpoint kompatibel otomatis.** Hanya boleh disebut checkpoint kompatibel sesudah verifikasi skema aktual dan smoke kode lama PASS; ingress hanya dibuka lagi sesudah kedua bukti itu. Selain itu ingress tetap ditahan, pause/manual, eskalasi owner/auditor — tanpa retry buta, tanpa restore/drop buta.
3. **ALTER tak terbatas tidak dimulai dekat hard stop.** Anggaran durasi worst-case terukur + waktu recovery yang disisihkan harus muat sebelum batas abort fase dan hard stop; tidak muat atau worst-case tidak terukur = ALTER tidak dimulai.
4. **Estimasi disk lengkap per filesystem aktual.** Dump drill, klon, dump final, temp ALTER tabel terbesar, indeks baru, temp, undo, dan binlog selama jendela, berkas kode/config, margin bebas akhir ≥1 GiB — tiap komponen diukur pada path filesystem aktualnya (datadir, tmpdir, lokasi undo/binlog, direktori backup). Tanpa menghapus backup/klon lama untuk memaksa rumus muat.
5. **Grant akun baru diverifikasi di dalam jendela** (`SHOW GRANTS`, scope host persis, bukan `@%`) sebelum akun dipakai; bukan syarat pra-jendela.

## 3. Rotasi kredensial staging warganet PASS (audit76-rotasi.md)

16 Desember 2026 18:32–18:34 WIB di host `laptopgrt2`, atas persetujuan owner; kredensial staging yang sempat tampil di output internal diperlakukan terekspos. **Hasil PASS.** Nilai password lama dan baru tidak ditampilkan, tidak dicatat, dan tidak pernah keluar dari host; password baru dibuat acak di host dan dipasang lewat stdin ke MariaDB dan config.

- Backup config sebelum mutasi di luar webroot, mode 600, identik byte-per-byte. PASS.
- Password baru terbukti berbeda dari lama; `ALTER USER` akun staging dan pemasangan config atomik PASS, isi config selain nilai password identik, `php -l` bersih. Mode config diketatkan 775 → 640.
- Koneksi config baru sebagai www-data PASS; **password lama dicoba ulang dan ditolak** (`Access denied`) — nilai lama tercabut. PASS.
- Cek reuse read-only boolean di host: password lama staging **tidak sama** dengan password config standby/replika di host yang sama. PASS. Pengecekan langsung ke produksi `laptopgrt`: **NOT RUN**, produksi tidak disentuh sama sekali (D19 owner).
- Smoke HTTP transien ±17 detik (500 karena OPcache web SAPI masih memegang config lama), pulih sendiri tanpa intervensi ke baseline `/` 302, `/login.php` 200, stabil pada pengulangan. PASS terjelaskan.
- Lestari awal–akhir: log 918/919/920 `logged`/NULL/NULL, containment ON (hash matcher tidak berubah), checkout OFF, alert `enabled=0`, fence dan grant DB akun staging tidak berubah.
- Suite kanonis penuh (fixture mutasi) **NOT RUN** — di luar scope rotasi; harness yang dijalankan adalah koneksi config + query 918/919/920 read-only, awal dan akhir.

Residual: backup `.bak` mode 600 di luar webroot memuat config dengan password lama yang kini tercabut; tidak dihapus, retensi/penghapusan keputusan owner per item. Mode config 640 dicatat agar kegagalan baca harness non-root/warganet kelak mudah dilacak (tidak ditemukan pada preflight).

## Residual dan gerbang hari-H

Verifikasi runtime exporter legacy (rumus termasuk nol, identitas sumber, grant RO, HMAC per arah, dua generasi segar + tick pertama), ukur tabel terbesar dan rumus disk lengkap per filesystem aktual, hitungan duplikat produksi segar, allowlist BANGKA produksi, dan seluruh gerbang fase checklist tetap pekerjaan hari-H; belum ada yang diklaim PASS di sini. Rotasi tidak mengubah status HOLD/jendela; cek reuse produksi tetap NOT RUN (D19). Mohon re-audit independen atas bundle ini: konfirmasi ratifikasi + klarifikasi checklist cukup untuk GO persiapan, dan tidak ada gerbang yang terlewat sebelum jendela Warganet 17 Desember 2026 02:00–03:00 WIB.
