# Audit53 — D35: alert warganet staging nonaktif (enqueue + flush/worker)

**Tanggal:** 14 Des 2026 ±07:06–07:11 WIB. **Keputusan:** owner D35
APPROVED (`a07-merge/review-7683038963.txt`), menindaklanjuti temuan
audit independen #7683017079 (alert warganet `alert_enabled=1` +
enqueue aktif). **Lingkup:** warganet staging saja (laptopgrt2 :3110,
container `warganet-staging`, DB `warganet_staging`). Tanpa produksi,
merge, pilot, capture, replay, kirim live. Antrean lama dipertahankan
seluruhnya, tanpa hapus/replay. Log 918/919/920 dilestarikan. Status
tetap **PARTIAL / RELEASE HOLD**, B14/CAPTURE HOLD, D19 owner-handled.

## Pembedaan deV2 vs warganet

- **deV2: KEEP DISABLED, tidak disentuh pekerja ini.** Enqueue deV2
  NO-OP di kode live (`qris_ambiguous_alert` kosong) menurut
  audit52-d33 §2; tidak diaktifkan/diubah/diperiksa ulang dalam D35
  (recheck deV2 = **NOT RUN**, di luar lingkup tugas ini).
- **Warganet staging: kebijakan baru D35** — enqueue DAN pengiriman
  dinonaktifkan (di bawah). Ini bukan perubahan produksi warganet
  Garut; produksi tidak disentuh sama sekali.

## Keadaan sebelum (probe read-only 07:07:49 WIB)

- `paylist_alert_config`: 1 baris, id=1, `enabled=1` (nomor WA tidak
  dicetak; sha256 `76b0002f…75483`, panjang 13).
- `paylist_alert_outbox`: total **38** — failed 6, cancelled 32,
  pending 0, sending 0, sent 0; max id 63.
- Digest seluruh antrean (sha256 atas JSON kanonis semua kolom per
  baris, urut id): `eb966e505a506c54293989cd7f3831f4cac8f1db788a46d6f23e0b20ed863d86`.
  Digest per baris 38/38 terekam di `audit53-work/d35/before-raw.txt`.
- Jalur lama: enqueue `paylist_ambiguous_alert()` (matcher, transisi
  ambiguous) mengantre bila `enabled=1`; `alert_worker.php` memeriksa
  `enabled` lalu `paylist_alert_flush()`; cron host
  `/etc/cron.d/wg-staging-alert-worker` tiap 5 menit (sleep 45).
  Celah: `paylist_alert_flush()` sendiri **tidak** memeriksa
  `enabled` — pemanggil lain di luar worker bisa tetap flush/reaper.
  Pemanggil flush live hanya `alert_worker.php` (grep seluruh
  `html/**/*.php`); notify tidak flush (D16).

## Perubahan (3 lapis, staging saja)

1. **Config:** `paylist_alert_config.enabled` 1 → **0** (07:08:24 WIB,
   affected=1, 1 baris config, sha256 nomor WA tidak berubah).
   Enqueue matcher dan `alert_worker.php` sama-sama berhenti di
   pemeriksaan ini.
2. **Kode flush:** guard `enabled` di awal `paylist_alert_flush()`
   (`paylist/paylist_match.php`), **sebelum** reaper/klaim/kirim:
   nonaktif = return `{reaped:0,sent:0,failed:0,requeued:0,
   cancelled:0,disabled:1}` tanpa mutasi antrean. Deploy lewat
   wrapper resmi `paylist-staging-deploy.sh` (singlewriter lock +
   intent + fence host/container + backup di luar webroot + php -l
   www-data + smoke root 200 + notify POST `{}` 401), generation
   **4547**, DEPLOY-OK, fence/intent bersih sesudahnya.
   - Basis `69c7a42ec0af7b4bd1c973e2e7e28c0b39ed15c8bd24014d81ab4fba7818fb7a`
     → live `45ea6a2f289522518671903494a2ef7433846bb5d0701d70b549a59eaa1cbbc4`
     (644 www-data:www-data). Diff hanya 1 hunk guard di atas
     (`audit53-work/d35/patch.diff`).
   - Backup: `/usr/local/app/app-warganet-staging/backup-audit53-d35-20261214/paylist_match.php.bak-20261214-audit53d35`
     (di luar webroot).
   - `alert_worker.php` tidak diubah (sha256
     `08b8ffa93f80528013dc0b4553d82dda0f645501b62b35ea0f83fd4b14ee940e`).
3. **Worker terjadwal:** `/etc/cron.d/wg-staging-alert-worker`
   dicabut; salinan persis (sha256
   `403fec837be5f842ceefa1d80605f85355e25947954e2a8bd9431e1a148deb53`)
   di `backup-audit53-d35-20261214/wg-staging-alert-worker.cron.bak-20261214-audit53d35`.
   Cron effect (`wg-staging-effect-worker`) dan watchdog
   (`wg-staging-a34-watchdog`) **tidak** disentuh, tetap ada.

Urutan: snapshot sebelum → config 0 + cabut cron → deploy guard →
fixture → snapshot sesudah → tunggu melewati batas cron.

## Verifikasi — enqueue (terpisah dari flush)

Fixture sintetis 07:09:07 WIB (`audit53-work/d35/fixture.php/.log`):
`paylist_ambiguous_alert($db, 999999001, [['id'=>999999],['id'=>999998]])`
dipanggil 2x (log_id + kandidat fiktif).

- Sebelum fixture: enabled=0, total 38, failed 6/cancelled 32,
  digest `eb966e50…863d86`, baris sintetis 0.
- Sesudah enqueue sintetis 2x: **identik** — total 38, hitungan sama,
  digest sama, baris `log_id=999999001` tetap **0**. Nol enqueue baru.

## Verifikasi — flush/pengiriman (terpisah dari enqueue)

- Flush langsung `paylist_alert_flush($db)`:
  `{"reaped":0,"sent":0,"failed":0,"requeued":0,"cancelled":0,"disabled":1}`;
  sesudahnya total/hitungan/digest identik, baris sintetis 0.
  Nol reaper/klaim/kirim, nol mutasi antrean.
- Worker via wrapper resmi manual
  (`/usr/local/bin/paylist-wg-cron.sh alert`, generation **4549**):
  `alert nonaktif, lewati`, child_exit=0, ACK-OK, fence bersih.
  Worker tetap NO-OP sekalipun dipanggil.
- Batas cron: tick terjadwal terakhir di log 07:05:48–07:05:50 WIB
  (generation 4540, sebelum penonaktifan, flush sent 0). Sesudah
  pencabutan, melewati batas 07:10:45+45 dtk: pada 07:11:52 WIB log
  alert tidak bertambah, enabled=0, total 38, digest sama.
- Tidak ada kirim live dalam seluruh verifikasi; gateway WA tidak
  dihubungi oleh fixture/worker nonaktif.

## Integritas antrean sebelum/sesudah

Probe sesudah 07:09:22 WIB vs sebelum 07:07:49 WIB, dibandingkan
programatis (`before-raw.txt` vs `after-raw.txt`):

| Aspek | Sebelum | Sesudah | Hasil |
|---|---|---|---|
| config enabled | 1 | 0 | berubah (tujuan D35) |
| config wa sha256 | `76b0002f…75483` | sama | SAMA |
| outbox total / max id | 38 / 63 | 38 / 63 | SAMA |
| hitungan status | failed 6, cancelled 32 | sama | SAMA |
| digest seluruh antrean | `eb966e50…863d86` | sama | SAMA |
| digest per baris | 38 baris | 38 baris | SAMA 38/38 |
| log 918/919/920 | `logged`, applied_at NULL | sama, digest per baris sama | SAMA |
| baris alert untuk 918/919/920 | 0 | 0 | SAMA |

Digest baris 918/919/920 (tetap): `41885c69…c1667`,
`797a2422…99e52`, `fb1f1f54…cd73d4f4d`. Tanpa replay/hapus/rebind.

## NOT RUN / residual jujur

- **NOT RUN:** matcher end-to-end dengan kasus ambiguous sintetis
  nyata (akan membuat baris `paylist_log` fixture; enqueue diuji
  langsung pada fungsi yang dipanggil matcher, hook matcher
  terverifikasi dari kode live baris 924). Kirim live **tidak**
  diuji (dilarang). Recheck deV2 NOT RUN (KEEP DISABLED, di luar
  lingkup). Produksi tidak diperiksa/diubah. Regresi finansial
  konsolidasi + final freeze D33 bukan bagian D35 dan belum
  dijalankan ulang sesudah perubahan berkas ini — manifest freeze
  berikutnya wajib memuat hash `paylist_match.php` baru
  `45ea6a2f…bbc4` + config enabled=0 + cron alert absen.
- Jalur mengaktifkan kembali (tidak dijalankan): pulihkan cron dari
  backup + set `enabled=1`; guard flush mengikuti config, jadi
  tidak perlu revert kode. Keputusan mengaktifkan lagi = owner.
- Antrean lama (failed 6/cancelled 32) tetap tertahan apa adanya;
  nasibnya (rekonsiliasi manual) keputusan owner terpisah, bukan D35.

Status tetap **PARTIAL / RELEASE HOLD**. Tanpa produksi/merge/pilot/
capture/replay/kirim live. B14/CAPTURE HOLD, D19 owner-handled.
