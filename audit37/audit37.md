# Audit37 — Rekomendasi audit ChatGPT 7641861227 (staging saja)

**Tanggal:** 12 Des 2026. **Referensi:** audit ChatGPT PR #8 7641861227 (12 Des 08:59 WIB, head 72956397, PARTIAL/RELEASE HOLD). **Lingkup:** STAGING kedua billing saja — deV2 (stbjkt :4600) dan warganet staging (laptopgrt2 :3110). Tanpa produksi, merge, deploy produksi, pilot, capture, replay antrean lama. D17 NOT RUN, D19 owner-handled. Status keseluruhan tetap **PARTIAL / RELEASE HOLD**; re-audit independen diminta.

Bukti rinci: `audit37-dev2.md` (387 baris) dan `audit37-wg.md` (508 baris), harness + log mentah termasuk run gagal di `a37-dev2/` dan `a37-wg/`. Source teredaksi persis, skrip cron/deploy, harness, dan log diterbitkan di branch `fix/mvp-p1-legacy` direktori `audit37/` (bukan main); manifest SHA di `audit37/MANIFEST.tsv`.

## Hasil

| Drive | deV2 | warganet |
|---|---|---|
| P0 klaim spent durable | 80 PASS, 0 FAIL | (dalam 65) |
| P1 eksekusi terbatas + stub + backlog | 64 PASS, 0 FAIL | 34 + 20 PASS, 0 FAIL |
| P0 + manual HTTP + P2 | — | 65 PASS, 0 FAIL |
| Regresi D20 | 170/0 | 179/0 |
| Regresi Audit35-cross/x4c | 108/0 | 97/0 + 132/0 |
| Regresi Audit34-MT | 100/0 | 82/0 |
| Regresi D21 | (dalam P1) | R3 5 + probe, 0 FAIL |

## P0 D20 — klaim spent atomik independen dari log

Kedua billing kini menanam klaim spent durable di dalam transaksi apply, independen dari siklus hidup log: deV2 tabel `qris_spent_claims` PK `(account, claim_key)` tanpa FK ke log (backfill 70 log ter-apply → 54 klaim); warganet `paylist_spent_claims` unique account+amount+identity + `paylist_spent_amount_locks` + `paylist_manual_releases` (backfill 56 log → 42 klaim), indeks `idx_a37_amount_status_applied`.

Teruji nyata kedua billing: race barrier dua log berbeda/dedupe key berbeda/dua invoice tepat satu settlement; judul/teks berubah; referensi muncul/hilang/berbeda/sama; log pemenang dihapus/dibalik tetap tertahan klaim; namespace antar-akun; pembayaran asli identik di dalam dan di luar jendela 72 jam sama-sama terjaga buktinya dan dapat dipulihkan berbukti tanpa settlement ganda (karantina logged+suspected+catatan, tanpa silent drop); rollback melepas klaim (deV2). Pemulihan manual warganet lewat jalur HTTP terautentikasi sungguhan: login 302 → CSRF + tombol "Lepas manual" → applied, aktor/bukti tercatat, rematch kemudian tercegah, bukti pakai-ulang ditolak, tanpa sesi 401. Konsekuensi fail-closed disadari: pembayaran sah nominal sama berikutnya tertahan sampai operator melepas berbukti (kecuali referensi provider berbeda).

## P1 D21 — eksekusi terbatas terawasi di container

Supervisor baru di container kedua billing (deV2 `run_bounded.php`, warganet `worker_supervisor.php`): setsid process group sendiri, SIGTERM→grace→SIGKILL grup, verifikasi grup kosong sebelum flock host lepas, exit 124/125. Cron worker/watchdog/alert kedua billing satu lock singlewriter bersama (alert sebelumnya bypass dengan lock terpisah di kedua billing, kini termigrasi; antrean lama tidak disentuh), stagger :01/:31/:46 (deV2). Intent deploy menutup celah flock non-FIFO; tunggu deploy 120 detik teruji batasnya (LOCK-BUSY rc3 tanpa tulis di warganet).

Teruji: stub abaikan TERM, host timeout membunuh client (supervisor tetap menegakkan), supervisor SIGKILL (GNU timeout tetap membatasi, deV2), worker lama nyata dibunuh tanpa PHP/child/tulis router tersisa lalu reap watchdog + requeue + flush sukses, stub MT/WA/email SUKSES dan respons tak pasti (MT drop-after-set konvergen 1 set; WA dedupe 1 kiriman; email duplikat at-least-once tercatat residual), backlog gateway lambat >300 detik (deV2 cron nyata 330 detik 12 baris sent 0→6 tepat 1/tick watchdog tidak kelaparan tick terlewat teramati; warganet 379 detik progres 2/tick heartbeat segar). Inventaris writer/konsumen harness lama/alert worker lengkap di bukti rinci; lock file tidak dihapus; tanpa klaim deadlock-free global (lock DB tetap ada). 25 harness historis deV2 ber-lock lama adalah artefak workspace — rerun tanpa migrasi akan bypass.

## P2 — scan sidik + privasi/retensi

deV2: scan tumbuh sebanding baris senominal (idx_amount; sintetis 100k/500 senominal 10,013 ms/call, EXPLAIN ref rows=500), lookup klaim PK const 1 baris. Warganet: tanpa indeks 10k/100k/300k = 10,87/50,77/144,81 ms type=ALL; berindeks 300k = 1,058 ms range rows 1; klaim lookup PK ref. Klaim hanya menyimpan nominal + hash SHA-256 judul/teks + ID + ref, retensi permanen tanpa TTL selama pool aktif.

## SHA / backup / state akhir

deV2: qris_match 2edbf78f…→9bb82b38…, qris_apply 372969e0…→97c3a764…, effect_outbox a9ac3741…→3f79324d…, effect_worker 670190a1…→af62d95b…, alert_worker 5736bfb0…→6dbdc656…, run_bounded.php baru 21cdb12a…. Backup .bak luar webroot `/usr/local/app/deV2/backup-audit37-20261212/`.
Warganet: match 433fd38b…, apply 26a92826…, rematch 436b9bb3…, payment/index 0e75fe99…, effect_outbox 061ad979…, supervisor baru 4853542c…. Backup luar webroot `/usr/local/app/app-warganet-staging/backup-audit37-20261212/`.
php -l bersih semua. Fixture bersih, outbox/prov 0, log 918/919/920 tetap logged, smoke notify 401.

## NOT RUN / residual

Produksi/merge/pilot/capture NOT RUN; response-loss Android BLOCKED/NOT RUN; klik browser penuh warganet NOT RUN (HTTP render sesi + node --check 7 blok bersih); survivor D-state residual exit 125; settlement manual tanpa log tidak menanam klaim (deV2); email tak pasti bisa duplikat at-least-once; alert staging tetap enabled di bawah singlewriter. D17 NOT RUN, D19 owner-handled, legacy collision/cross-channel/evidence hold tetap terbuka.

Mohon re-audit independen atas P0/P1/P2 di atas. Tanpa GO/merge/produksi/pilot/capture sampai owner memutuskan.
