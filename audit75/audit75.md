# Audit75 — Persiapan terakhir Audit74 7762238010: checklist fase, deny legacy, duplikat 4+4, diff registrasi

Status **HOLD preflight, bukan RELEASE APPROVED**. GO persiapan, HOLD eksekusi sampai gerbang hari-H per billing. Produksi tidak dimutasi sebelum jendela Warganet Kamis 17 Desember 2026 02:00-03:00 WIB dan v2New Jumat 18 Desember 2026 02:00-03:30 WIB hanya sesudah WG terverifikasi. 918/919/920 lestari, containment ON, checkout OFF, min=1, B14/CAPTURE false, Tripay deferred, D19 owner, D35 tetap. Tanpa merge/pilot/rilis umum/capture/replay live/kirim live/charge.

## GO/NO-GO per fase

- **Fase 0 pra-jendela: GO persiapan, belum PASS penuh.** Checklist fase terpisah selesai, diff/manifest registrasi persis terpublish, klasifikasi duplikat + karantina terbukti, jalur deny legacy dibangun+teruji staging. Terbuka: ukur tabel terbesar stbjkt, hitungan duplikat produksi segar hari-H, keputusan owner cakupan pemasangan exporter legacy RO di host v2New dalam jendela WG, penerimaan semantik superset EXPIRED legacy.
- **Fase 1 preflight pra-mutasi: HOLD** sampai hari-H (backup/restore drill, quiescence, jeda cron entri persis pulih walau NO-GO).
- **Fase 2 checkpoint DB/DDL: HOLD** sampai Fase 1 PASS; berhenti di skema kompatibel + kode lama + containment ON adalah hasil sah.
- **Fase 3 port kode: HOLD** sampai Fase 2 PASS; v2New juga menunggu WG terverifikasi + allowlist BANGKA produksi terpasang.
- **Fase 4 verifikasi pasca: HOLD**; tick deny terjadwal pertama produksi = pending closure terpantau.

## 1. Checklist checkpoint fase (audit75-checklist.md)

Fase 0 tanpa mutasi produksi → 1A jeda cron 01:15-01:25 + drill backup/restore klon PASS ≤01:55 → 1B quiescence + dump final → Fase 2 DDL → Fase 3 port (allowlist BANGKA, kunci segar hanya dalam jendela, parkir cron staging, dua generasi deny manual terbukti dari meta DB) → Fase 4 verifikasi + tick pertama pending closure. Abort eksplisit: Fase 0 PASS ≤01:00 (lewat 01:15 jendela tidak dibuka, cron tidak dijeda); WG 1B ≤02:15, Fase 2 ≤02:30, Fase 3 ≤02:50, Fase 4 ≤03:00, hard stop mutasi 02:55; v2New 1B ≤02:20, Fase 2 ≤02:50, Fase 3 ≤03:15, Fase 4 ≤03:30, hard stop 03:25.

Disk read-only 16 Des: laptopgrt 396G bebas, laptopgrt2 259G, stbjkt 2,7G (2.850.627.584 B, 82%). Rumus dump drill + klon + dump final + temp ALTER + margin bebas akhir ≥1 GiB, tanpa hapus backup, tanpa /tmp stbjkt. v2New anggaran 764 MB + 1 GiB menyisakan temp ALTER maks ±1,0 GB: **GO bersyarat** ukur tabel terbesar Fase 0 + df hari-H. WG PASS longgar.

Koreksi arah sync: entri `*/30` ada di laptopgrt2 (`/etc/cron.d/laptopgrt2-sync`, tujuan standby), dump DB warganet laptopgrt → DROP/CREATE hanya di laptopgrt2; jeda di laptopgrt2 sebelum 01:30, sync pertama pasca-DDL wajib 70 tabel, selama jeda laptopgrt2 bukan failover sah. Entri persis stbjkt terverifikasi: backup Drive `0 2 * * *`, cleanup jfif `30 3 * * *`. Jeda hanya entri persis, pulihkan walau NO-GO/abort, verifikasi run berikutnya, pending closure bila di luar jendela.

## 2. Deny Warganet dari exporter legacy produksi v2New (audit75-deny.md + audit75-deny/)

Temuan: exporter saat ini **FAIL pra-migrasi** — membaca kolom/tabel skema baru yang belum ada di produksi (v2New proforma 17 kolom legacy, warganet payment 12 kolom legacy, terbukti read-only). Perbaikan dibangun: `deny_cli.php export --legacy=1` mandiri hanya kolom legacy, superset fail-closed UNPAID/PENDING/EXPIRED berkode termasuk kode 0, penjaga menolak ekspor legacy begitu skema baru terdeteksi. Klon skema legacy + RO scope persis: dari v2New count5 digest `80ea0b9232cf`, dari warganet count2 `6878fef15587`, HMAC OK, tamper ditolak, UPDATE RO ditolak, exporter penuh atas klon GAGAL rc2 (reproduksi), penjaga skema baru GAGAL rc2. Agregat legacy produksi: v2New berkode aktif 7 (mod 059-199 = 1), warganet 5 (mod 200-999 = 4), PENDING/EXPIRED berkode 0.

Meta DB bukan grep: prosedur gen +1 tepat, epoch snapshot lebih baru, count/digest cocok, FRESH. Demonstrasi staging WG gen30→gen31 FRESH digest sama; harness 20/0 termasuk impor committed rc2 dan timeout sesudah commit = unknown terbukti dari meta, impor ulang ditolak CAS tanpa gen naik. Ambigu asli NOT RUN disengaja.

**Gerbang keputusan owner:** fase WG 17 Des memasang exporter legacy RO di host v2New (stbjkt `/opt/paylist-prod`, akun RO DB v2, HMAC/pull per arah, cron hanya host tujuan) — cakupan jendela WG harus menyebut pemasangan ini eksplisit, tanpa itu aktivasi alokator WG HOLD. Fase v2New 18 Des ganti legacy→penuh + dua generasi lagi, resiprokal dari warganet kunci per arah berbeda, parkir staging host bersama. Tick pertama pasca-jendela dilacak (WG 06:07, v2New 06:37). Residual: penerimaan semantik superset EXPIRED legacy, regresi suite penuh perubahan deny NOT RUN.

## 3. Grup duplikat aktif 4+4 (audit75-duplikat.md)

Definisi dari bukti Audit74: 4 grup warganet staging + 4 grup deV2 staging, total aktif berkode 36/64. Rumus matcher sebenarnya menemukan deV2 **5 grup** (satu tabrakan total murni kode-beda+base-beda sesudah fee 0,7%). Klasifikasi agregat: semua 2 baris UNPAID, yatim 0, nonpositif 0; WG 4 pasangan identik satu pelanggan; deV2 3 identik, 1 tabrakan fee, 1 kode+nominal sama beda pelanggan. Produksi duplikat dilaporkan 0 sebelumnya, hitungan segar = gerbang hari-H.

Karantina terbukti nol kredit: harness fixture transaksi+ROLLBACK WG **13/0**, deV2 **29/0** — ambigu candidates=2 matched NULL applied_at NULL tetap UNPAID pemasukan tidak bertambah; tabrakan fee masuk suspected spent-claim lebih awal (run pertama 27/2 dicatat jujur). Auto-settlement terdampak tidak HOLD atas dasar ini, bukan blokir blanket checkpoint DB. Cleanup/reallocation NOT RUN disengaja.

Catatan: satu kredensial DB staging warganet sempat tampil di output internal worker (nilai tidak dicatat, scan artefak bersih); rotasi keputusan owner/D19.

## 4. Diff registrasi final + manifest (audit75-registrasi.md, audit75-registrasi-diff.md, audit75-manifest-deV2.txt)

Diff persis satu berkas **PASS**: `functions/router_scope.php` 4941e9aa→24e48d0e, helper kanonis `/\A(0|[1-9][0-9]{0,7})\z/` 3 titik, patch -p1 menghasilkan hash final persis. Manifest freeze deV2 31 berkas `57ee5f88…`, diff manifest vs Audit73 tepat 1 baris, sha256sum live 31/31 OK, scan secret bersih. Regresi terarah segar harness **71/0**, snapshot identik, render regist 200 tepat BANGKA. Kanonis 503 freeze baru **NOT RUN** (restriksi eksekusi tidak dibypass, bukan blokir WG). Produksi read-only Promo 50Mbps tepat 169000, BANGKA id 1+2 utuh; allowlist `REGISTRASI_PUBLIK_ROUTER` absen produksi = fail-closed, gerbang hari-H pasang `=BANGKA` sebelum port. Gate kode v2New tidak HOLD atas alasan diff.

## Residual jujur

Keputusan owner pemasangan exporter legacy RO host v2New dalam jendela WG; penerimaan superset EXPIRED legacy; ukur tabel terbesar stbjkt; hitungan duplikat produksi hari-H; kanonis 503 freeze baru NOT RUN; regresi suite penuh deny NOT RUN; allowlist BANGKA produksi gerbang hari-H; rotasi kredensial staging tampil internal keputusan owner. Produksi tidak dimutasi, tanpa kunci/akun/config produksi dibuat.
