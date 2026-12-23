# Rencana apply staging tunggal — audit107-C (untuk GO eksplisit owner)

Tanggal: 20 Des 2026. Status **NO-GO / RELEASE HOLD, release OFF,
checkout OFF**. Rencana ini **belum diotorisasi** dan dokumen ini
**bukan GO**. Ia adalah satu-satunya rencana apply staging yang
akan diajukan; tidak ada varian diam-diam. Nol mutasi staging
sebelum seluruh prasyarat §1 terpenuhi dan owner memberi GO
eksplisit atas rencana ini persis (§5). Produksi, pilot, merge,
capture, replay, live charge, dan dispatch di luar rencana ini
dan tetap NO-GO/OFF sesudah rencana ini pun.

## 0. Bukti terpin yang menjadi basis (tidak dibuka ulang)

- Re-audit audit106 PR #8 `7877197216`: head
  `0fc0e06e1dc824fd5a332716dbbfa63828fd6928`, manifest paket
  `ec25a49a0b299ad708f759a737c5ad427cd84ae4363a34d78130c5bc9822b2f1`
  (24/24 SHA-256 cocok), hasil diterima scoped iso **109/0**
  (runner 39 + harness 70), run3 log sha256 `ada9b868…`.
- Kandidat A102 manifest `68f0ea0a…` (28 berkas); delta ter-render
  terpin WG `d99e7b08…`, v2 `eb4ba613…`; fingerprint fixture iso
  WG fresh `5f7b28b0…`/provisioned `dfb048ae…`, v2 fresh
  `95c5eadf…`/provisioned `5e02ad66…`. Pin iso ini **bukan** pin
  staging aktual dan tidak boleh dipakai sebagai pin staging.
- Scope diterima: #1–5 dan #6–9 scoped iso (termasuk B1–B3 WG,
  X10–X13, V4–V9 v2 ekonomi, S4/S5 WG receipt claim). Yang belum:
  v2 exact receipt claim NOT RUN, worker E2E no-send NOT RUN,
  merchant/rematch durabel-terlihat UNKNOWN, target aktual +
  cutover pending, custody/ingress/SLA fakta owner pending.
- Baseline preflight read-only 19 Des malam: WG staging
  laptopgrt2 MariaDB 11.8.9, skema `warganet_staging` 96 tabel,
  0 rutin, 0 view, **74 trigger existing**, `matched_id_pelanggan`
  bigint, nol principal kandidat, pool `warganet_stg`@`172.%`
  tanpa REQUIRE SSL, checkout OFF. deV2 stbjkt checkout OFF;
  identitas DB aktualnya belum terkonfirmasi (container
  `deV2-db-iso` mariadb:11.4 teramati, belum terbukti DB efektif
  deV2). Angka baseline ini wajib diverifikasi ulang read-only
  pada langkah 2; drift dari baseline = hard stop, bukan re-pin
  diam-diam.

## 1. Prasyarat sebelum GO boleh diminta

Semua harus terpenuhi dan tercatat; satu saja belum = GO tidak
diminta, nol mutasi:

1. **Identitas target aktual terkonfirmasi** (pekerjaan audit107
   terpisah): DB efektif deV2 dari presedensi config/env persis —
   skema, server, versi, TLS, trafik aktual — tanpa kredensial di
   output dan tanpa fallback ke produksi. Bila 11.4 terkonfirmasi
   sebagai staging aktual, smoke DDL/provisi/hold+release sempit
   pada disposable versi persis itu; tidak ada upgrade server.
   Pin **raw** skema aktual kedua billing termasuk 74 trigger
   existing WG dan interaksi relevannya dengan DDL (termasuk
   preservasi nilai existing pada bigint→varchar topup); trigger
   existing tidak dinonaktifkan dan tidak di-re-pin membabi buta.
2. **Entrypoint safety terbukti sempit** (pekerjaan audit107
   terpisah): kedua delta/DDL ter-render dihitung + diverifikasi
   pin **sebelum** mutasi pertama; akun kandidat baru tetap
   terkunci sampai kedua target lulus cek postcondition persis +
   bukti gate-held; aktivasi hanya pada cutover terencana;
   existing-exact mencakup grant efektif/lock/SSL tanpa reset tak
   terencana; emergency stop/lock independen terpin identitas per
   billing yang terjangkau + hold eksternal, tidak pernah unlock
   saat recovery gagal. Uji negatif sempit lulus: pin render
   mismatch = nol mutasi; target kedua tak tersedia/terinterupsi =
   target terjangkau tetap held. Bukan generic migrator.
3. **Fakta owner #10–12/16 terkumpul** (`owner-facts.md`), termasuk
   keputusan rute receipt Shopee enabled/dikecualikan dan
   konfirmasi hold worker/dispatch OFF (atau kewajiban worker,
   yang mengubah prasyarat sesuai `gate8-worker.md` §3).
4. **Cek merchant/rematch durabel-terlihat lulus** di iso, atau
   dijadwalkan eksplisit sebagai smoke fixture sintetis langkah 8
   dengan kegagalan = rollback-park (bukan lewat diam-diam).
   Bila receipt route v2 enabled: uji bersyarat
   `gate8-worker.md` §2.4 lulus di iso sebelum apply; bila
   dikecualikan: pengecualian tertulis owner + park terlihat
   terbukti.
5. **DDL + rollback ter-render, terpin, tertandatangani**
   (signed/pinned raw + rendered): DDL persis kedua billing,
   fingerprint before/after yang diharapkan, dan rollback DDL
   tertulis per langkah. Inventaris hanya dependensi pool/client
   Paylist aktual + pembatasan direct-origin; tidak ada refactor
   billing luas.
6. **Hold/drain eksternal terbukti bisa dipasang** (bukan
   assertion): route hold + drain callback Midtrans dan worker
   terverifikasi caranya, checkout OFF terkonfirmasi segar,
   `release_enabled=false`. Backup `.bak`/snapshot skema staging
   di luar webroot siap diambil dan terverifikasi terbaca sebelum
   DDL.

## 2. Urutan apply (satu jendela, satu operator)

Operator: owner (backup Ridwan siaga). Setiap langkah mencatat
hasil aktual; langkah berikutnya hanya bila langkah ini lulus
persis. Hard stop di langkah mana pun → §3, tanpa improvisasi
langkah pengganti.

1. **Freeze bukti.** Verifikasi head/manifest/delta terpin §0
   terhadap berkas yang akan dipakai; mismatch = hard stop nol
   mutasi.
2. **Re-pin read-only kedua target.** Fingerprint raw aktual WG +
   v2, identitas TLS, host allowlist klien aktual (menggantikan
   `172.%` iso), inventaris akun/pool legacy, checkout OFF,
   before-state tertandatangani. Drift dari pin prasyarat §1.1 =
   hard stop; tidak ada re-pin diam-diam di dalam jendela.
3. **Render + verifikasi sebelum mutasi.** Hitung kedua delta/DDL
   ter-render, cocokkan pin §1.5. Mismatch = hard stop dengan
   **nol mutasi** terbukti (hitung principal/skema sebelum-sesudah).
4. **Backup staging.** `.bak`/snapshot skema + konfigurasi terkait
   di luar webroot, verifikasi terbaca + hash tercatat. Gagal =
   hard stop sebelum DDL.
5. **Hold eksternal + drain.** Pasang hold route staging,
   drain in-flight notify/callback/worker, buktikan antrean
   berhenti bergerak dan sesi lama ter-drain; checkout tetap OFF,
   worker/dispatch OFF (attempts kandidat 0). Drain tak terbukti
   = hard stop, hold dipertahankan, tidak lanjut ke DDL.
6. **DDL terbatas kedua billing** sesuai render terpin: topup
   varchar WG (preservasi nilai existing + 74 trigger existing
   utuh terverifikasi), tuple qris v2, trigger marker kandidat.
   Fingerprint after cocok pin; tidak cocok = hard stop → §3.
7. **Provisi principal terkunci.** Buat principal kandidat dalam
   keadaan terkunci, terapkan grant terenumerasi, checker exact
   (grant efektif/lock/SSL kedua target) + bukti gate-held.
   Akun hanya diaktifkan pada cutover langkah 8 sesudah **kedua**
   target lulus postcondition; satu target gagal = keduanya tetap
   held/terkunci, outcome parsial dinyatakan eksplisit.
8. **Cutover terencana + smoke fixture sintetis.** Arahkan hanya
   dependensi pool/client Paylist terinventaris §1.5; smoke:
   notify hold + duplikat kedua billing, release operator WG+v2
   tepat sekali, INSERT fabrikasi ditolak, event merchant/rematch
   dikecualikan park durabel-terlihat operator, nol dispatch
   (attempts tetap 0), checkout OFF, invarian agregat utuh.
   Smoke gagal = hard stop → §3, hold eksternal tidak dilepas.
9. **Lepas hold staging bertahap + pantau.** Hanya sesudah smoke
   lulus: lepas hold route staging, pantau antrean
   `manual_review`, log, dan attempts worker selama jendela
   pantau yang disepakati owner; release tetap OFF, checkout
   tetap OFF, worker tetap OFF. Anomali material/P0 = pasang
   kembali hold + emergency stop per billing → §3.
10. **Catat hasil apa adanya.** PASS/FAIL per langkah, fingerprint
    before/after, hash backup, outcome parsial bila ada, residual
    yang tetap terbuka. Apply staging yang lulus **bukan** GO
    produksi/pilot/merge/capture/release.

## 3. Rollback-park dan hard stop

- **Park adalah containment, bukan auto-resume.** Setiap hard
  stop: hold eksternal dipertahankan, principal kandidat
  dikunci/di-park per billing yang terjangkau dengan emergency
  stop terpin identitas (independen dari verifikasi paket dan
  dari ketersediaan billing lain), penolakan efektif + sesi lama
  ter-drain diverifikasi, dan outcome parsial (target mana held,
  mana tidak terjangkau) dinyatakan eksplisit. Recovery yang
  gagal tidak pernah meng-unlock.
- **Rollback DDL** hanya mengikuti rollback tertulis terpin §1.5
  dan hanya bila aman terhadap data yang sudah tertulis sesudah
  DDL; bila tidak aman, keadaan park dipertahankan dan keputusan
  pemulihan adalah keputusan owner terpisah — bukan improvisasi
  di jendela. Restore dari backup langkah 4 adalah opsi terakhir
  berizin owner, bukan langkah otomatis.
- **Hard stop tanpa negosiasi di jendela:** pin/head/manifest
  mismatch; identitas target ambigu atau mengarah produksi;
  drift fingerprint; interaksi trigger existing tak diketahui;
  drain/hold tak terbukti; checkout ternyata ON; attempts
  dispatch >0; smoke kredit ganda/hilang; temuan P0 material
  pada jalur terdampak. Sesudah hard stop, jalur terdampak
  berhenti sampai owner memutuskan langkah berikutnya.

## 4. Di luar rencana ini

Produksi (termasuk DDL/port produksi), pilot, merge, capture/
replay listener, live charge, dispatch WA/email/MikroTik,
menyalakan worker, mengaktifkan checkout, dan perubahan
cron/backup publish. Masing-masing butuh gerbang + GO terpisah
(gate #15/#17, #14). Rencana ini juga tidak mengubah keputusan
mapan: executor-host CLI-only, operator owner backup Ridwan,
release OFF.

## 5. Permintaan GO (belum diminta sekarang)

GO hanya diminta sesudah §1.1–1.6 terpenuhi dan buktinya
diserahkan ke owner. Bentuk GO yang sah adalah persetujuan
eksplisit owner atas rencana ini persis, misalnya: "GO apply
staging sesuai staging-apply-plan audit107-C, jendela [waktu],
operator owner, hold worker OFF, checkout OFF, release OFF" —
dengan jendela yang owner tentukan (jendela malam tidak dikejar).
Persetujuan atas fakta `owner-facts.md`, persetujuan implementasi
audit107, atau diamnya owner **bukan** GO apply. Tanpa GO dalam
bentuk itu: nol mutasi staging, status tetap NO-GO / RELEASE HOLD.
