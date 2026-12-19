# Audit34-MT — MikroTik asinkron via transactional outbox (staging saja)

Paket siap push (JANGAN push sendiri — menunggu keputusan owner).
Status: di-deploy + diuji di staging kedua billing 11 Des 2026; status
keseluruhan Paylist tetap PARTIAL / RELEASE HOLD (re-audit + GO/NO-GO
masih terbuka).

## Isi

- `work/` — berkas final yang SUDAH live di staging (SHA terverifikasi,
  lihat `audit34-mikrotik-async.md`):
  - deV2: `dev2-effect_outbox.php`, `dev2-effect_worker.php`,
    `dev2-qris_apply.php`, `dev2-finance-in.php`,
    `dev2-mikrotik_watchdog.php`, `dev2-mikrotik_requeue.php`
  - warganet: `wg-effect_outbox.php`, `wg-effect_worker.php`,
    `wg-paylist_apply.php`, `wg-mikrotik_watchdog.php`,
    `wg-mikrotik_requeue.php`
  - `dev2-qris_apply.fresh.php` — salinan live deV2 sesudah perubahan
    agen paralel (basis rebase); `*-final.php` / `*-patched.php` =
    salinan antara (bukan artefak deploy).
- `patch-dev2-effect_outbox.py`, `patch-wg-effect_outbox.py`,
  `patch-apply-worker.py`, `patch-dev2-finance-in.py` — pembangun patch
  dari salinan live (anchor harus cocok tepat 1x, kalau tidak gagal).
- `a34-migrate-dev2.php`, `a34-migrate-wg.php` — migrasi idempotent
  (2 tabel baru + kolom `source` deV2).
- `a34-harness-dev2.php`, `a34-harness-wg.php`, `a34-manual-dev2.php`
  — regression test (t1–t11 deV2, t1–t10 wg).
- `a34-fake-mt.php` — server RouterOS palsu (127.0.0.1:7128 di container).
- `drive-dev2.sh`, `drive-wg.sh` — pelari harness di host
  (`migrate` | `test` | `state`); menahan lock cron worker+watchdog.
- `a34-install-new.sh` — pemasang berkas baru di bawah host lock Audit33
  (deploy script Audit33 tidak bisa dipakai untuk berkas yang belum ada).
- `spec-dev2.txt`, `spec-wg.txt` — spec deploy Audit33 yang dipakai
  (rel|sha_live|sha_patch|jalur_patch_host|include_safe).

## Urutan deploy (staging saja)

1. Migrasi: `./drive-dev2.sh migrate` (stbjkt), `./drive-wg.sh migrate`
   (laptopgrt2) — di bawah host lock Audit33.
2. Deploy berkas lama via `audit33-singlewriter-deploy.sh` + spec di atas
   (backup `.bak` luar webroot, `php -l` www-data, smoke, auth probe 401).
3. Berkas baru (watchdog + requeue) via `a34-install-new.sh`.
4. Cron watchdog: `/etc/cron.d/dev2-a34-watchdog`,
   `/etc/cron.d/wg-staging-a34-watchdog` (tiap menit, flock sendiri).
5. Uji ulang: `./drive-dev2.sh test`, `./drive-wg.sh test`.

## Catatan penting

- `qris_apply.php` deV2 di-rebase di atas perubahan agen paralel
  audit34-klaim-resi (basis live `42ba5ce0…`, bukan `6ac28427…`).
  Bila live berubah lagi sebelum deploy ulang, ambil salinan live segar
  dan jalankan ulang `patch-apply-worker.py` — JANGAN timpa buta.
- Skema `pelanggan` wg TIDAK punya kolom `jatuhTempo` (beda dari deV2);
  harness wg sudah menyesuaikan.
- Executor wg lawas mengirim DUA kalimat `/ppp/secret/set` per penerapan
  (comment, lalu profile); deV2 satu kalimat. Harness menghitung hanya
  set yang membawa `=profile=`.
- `payment/status-handler.php` warganet MASIH MikroTik sinkron (residual,
  di luar butir ini — butuh keputusan owner terpisah).
- WA/email tetap at-least-once (residual yang sudah diputuskan owner).
- Tidak ada kiriman WA/email eksternal selama uji (kontak fixture palsu;
  gateway staging gagal; email wg fail-closed).
