# Audit70 Jalur 4 — Alert deV2 `enabled=1`: fence dispatch efektif di staging, konfigurasi bertentangan D35

**Tanggal:** 16 Des 2026 ±03:05–03:08 WIB. **Lingkup:** deV2 staging
saja (stbjkt, container `deV2` :4600, DB `deV2`), read-only +
enqueue sintetis NO-OP. Tanpa toggle konfigurasi, tanpa kirim live,
tanpa mutasi produksi. Acuan: re-audit audit69
(`a07-merge/review-7747962626.txt`: "`deV2 alert_enabled=1`
conflicts with intended D35 disabled posture: verify actual
effective dispatch fence/no live send; do not toggle without
authorization; report and resolve before production worker
enablement"), keputusan owner audit34 butir 3 (alert deV2 KEEP
DISABLED: enqueue NO-OP, larangan pengiriman di worker, antrean
lama tanpa replay/hapus, aktivasi = keputusan owner terpisah) dan
D35 audit53 (warganet staging `enabled=0` + cron dicabut + guard
flush; deV2 tidak disentuh).

## Putusan ringkas

**Posture no-send D35 efektif di staging, tetapi ditopang lapisan
lain — bukan oleh flag `enabled`.** Konfigurasi efektif
`enabled=1` dan worker alert **tetap terjadwal dan berjalan tiap
5 menit**; yang mencegah dispatch keluar adalah gabungan:
(1) enqueue NO-OP sehingga tidak ada baris pending baru,
(2) antrean lama pending=0/sending=0, (3) flush langsung di luar
job container ditolak fence, dan (4) jalur kirim fail-closed
karena endpoint gateway WA di job container kosong (null) +
pin egress ke sink. Nol dispatch keluar terbukti. Ini **temuan
konfigurasi yang harus diselesaikan sebelum worker produksi
diaktifkan**, bukan insiden kirim: bila satu baris pending muncul
dan konfigurasi yang sama (`enabled=1` + cron alert + gateway
live) terport ke produksi, worker akan mencoba kirim dalam
≤5 menit tanpa keputusan aktivasi owner.

## Konfigurasi efektif (probe 03:05–03:06 WIB)

- `qris_alert_config`: 1 baris, id=1, **`enabled=1`**, nomor tujuan
  ada (panjang 13, sha256 `76b0002f…75483`, tidak dicetak) —
  sama seperti temuan audit69, tidak diubah pekerjaan ini.
- Hash berkas live cocok freeze audit69: `bayarQR/qris_match.php`
  `60e246d2…78e38e`, `bayarQR/alert_worker.php` `00131207…e7881`,
  `bayarQR/notify.php` `447d681a…a797a`, `functions/kontak.php`
  `0c40a4d2…dbc8`; wrapper host `paylist-dev2-cron.sh`
  `406c2f4d…fdf6c`, `paylist-run-lib.sh` `0978dc2a…cacd`.
- Env container: tidak ada `PAYLIST_WA_GATEWAY_URL`/
  `PAYLIST_WA_STUB_URL`/`NOTIF2_WA_URL` di definisi container
  `deV2`; `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0` tetap.
  Endpoint efektif di container: message=**null**, image=**null**,
  `kontak_wa_stub_identity_ok()`=**false**, listener stub
  `127.0.0.1:18099/identity` tidak ada (curl rc=7).
- Pin egress container (`extra_hosts`): `wa.netter.my.id`,
  `wawarga.netter.my.id`, `smtp.zoho.com`, `bill.netterhome.net`
  dll → `172.20.0.250` (sink staging).

## Jalur enqueue / flush / worker

- **Enqueue NO-OP terbukti runtime:** `qris_ambiguous_alert()`
  live adalah hook kosong ("channel alert = aplikasi Android;
  WA/email server DIPENDING"). Panggilan sintetis
  `qris_ambiguous_alert($db, 999999070, …)` tidak mengubah apa
  pun: config, antrean, dan log 918/919/920 identik
  sebelum–sesudah, baris sintetis 0.
- **Worker terjadwal AKTIF (koreksi catatan lama):** tidak ada
  entri alert di `/etc/cron.d`, tetapi **crontab root** memuat
  `*/5 * * * * sleep 45; /usr/local/bin/paylist-dev2-cron.sh
  alert`. Pernyataan audit60 "alert_worker tidak ada di cron.d
  kedua host" benar secara harfiah untuk cron.d, tetapi worker
  deV2 sesungguhnya berjalan tiap 5 menit. Tick terakhir
  teramati 03:05:56 WIB (generation 11944): `flush
  {"reaped":0,"sent":0,"failed":0,"requeued":0,"cancelled":0,
  "deadline_hit":0} failed_total=12`, ACK-OK, fence bersih.
- **Gate `enabled` hanya di worker, dan lolos:** `alert_worker.php`
  membaca `qris_alert_config.enabled`; karena `=1`, worker lanjut
  ke `qris_alert_flush($db, +40 dtk)`. Flush sendiri **tidak**
  memeriksa `enabled` (berbeda dari guard D35 warganet di
  `paylist_alert_flush()`); penjaga flush deV2 adalah
  `pf_effect_gate('qris_alert_flush')` — flush langsung dari
  container utama ditolak runtime: `FENCE-REFUSED … efek kedua
  ditolak di luar job container terkelola host`. Di dalam job
  container terkelola (jalur cron), flush berjalan normal.
- **Kirim fail-closed di staging:** `qris_alert_send()` wajib
  endpoint persis dari `kontak_wa_stub_endpoint('message')` +
  identitas stub terbukti, selain itu return error **tanpa curl**.
  Wrapper `paylist-run-lib.sh` hanya meneruskan
  `PAYLIST_WA_GATEWAY_URL` ke job bila definisi container memuat
  URL stub persis (`127.0.0.1:18099/send…`, dengan bukti identitas
  listener) atau gateway live persis (`https://wa.netter.my.id/
  send…`, audit68); definisi deV2 tidak memuat keduanya, jadi env
  tidak diteruskan dan endpoint di job = null. Sekalipun ada
  baris pending, percobaan kirim di staging berhenti sebelum
  curl dan baris tetap pending/failed terbatas — ditambah pin
  sink `172.20.0.250` sebagai lapis terakhir.

## Bukti tidak ada dispatch keluar + antrean utuh

- Antrean `qris_alert_outbox`: **42 baris** — sent 6, failed 12,
  cancelled 24, **pending 0, sending 0**; max id 115, jumlah
  attempts 98, `max(created_at)` 2026-12-09 06:20:37,
  `max(sent_at)` **2026-12-01 13:09:27** (jauh sebelum posture
  saat ini), `max(claimed_at)` NULL.
- Digest antrean utuh (sha256 atas digest per baris semua kolom,
  urut id): `0ffc7e7e0ef272753114dea6948fce8307e06a256c0c1f46f1a512494157ab74`
  — **identik** awal, sesudah enqueue sintetis, dan akhir probe
  (termasuk sesudah percobaan flush langsung yang ditolak fence).
- Log worker `/var/log/dev2-alert-worker.log` (sejak 1 Des 2026,
  3.851 baris flush): **nol** baris dengan `"sent":[1-9]`; semua
  tick `sent:0`. Tidak ada dispatch keluar dari worker terjadwal
  dalam seluruh riwayat log yang ada.
- Log 918/919/920 lestari: `logged`, `amount=NULL`,
  `applied_at=NULL` di semua snapshot. Smoke root 302, notify
  GET 405. Probe container dihapus; berkas probe host dibersihkan.
- Kejadian jujur: probe pertama fatal (kolom `updated_at` tidak
  ada di `qris_alert_outbox`) sebelum snapshot apa pun; probe
  diperbaiki dan diulang, hasil di atas dari run bersih.

## Penilaian terhadap D35

| Unsur posture | Keadaan efektif | Nilai |
|---|---|---|
| Enqueue NO-OP | Hook kosong, terbukti runtime | **PASS** |
| Antrean lama lestari, tanpa replay/hapus | 42 baris, digest utuh, pending 0 | **PASS** |
| Worker no-send | Worker berjalan tiap 5 menit dan flush; nol kirim karena pending 0 + endpoint null + pin sink | **PASS hasil, FAIL mekanisme** — no-send bukan karena worker dinonaktifkan |
| Konfigurasi disabled | `enabled=1`, cron alert aktif di crontab root | **FAIL / bertentangan** bunyi KEEP DISABLED |
| Fence dispatch berlapis | Fence job-container + endpoint fail-closed + identitas stub + pin sink | **PASS di staging** |

Jadi `enabled=1` bukan sekadar kosmetik: flag itu satu-satunya
gate config di jalur worker dan saat ini **membuka** gate.
Keselamatan staging bergantung pada enqueue yang tetap NO-OP dan
env gateway yang tetap kosong. Keduanya adalah keadaan, bukan
keputusan yang terkunci di konfigurasi alert itu sendiri.

## Rekomendasi sebelum worker produksi (butuh otorisasi owner)

1. **Selaraskan konfigurasi dengan keputusan, atas otorisasi
   owner** (tidak dilakukan di sini): set `qris_alert_config.
   enabled=0` di deV2 staging dan cabut/parkir entri alert di
   crontab root stbjkt — pola yang sama dengan D35 warganet
   (config 0 + cron dicabut + guard flush) — atau catat tertulis
   pengecualian bahwa `enabled=1` + cron aktif diterima selama
   enqueue NO-OP. Tanpa salah satu, posture D35 tidak dapat
   diklaim dari konfigurasi.
2. **Tambahkan guard `enabled` di awal `qris_alert_flush()`**
   (sebelum reaper/klaim, return `disabled:1` tanpa mutasi,
   persis guard D35 warganet) agar flush dari pemanggil mana pun
   menghormati flag, bukan hanya worker. Perubahan kode = freeze
   baru + harness negatif (enqueue/flush/worker) + regresi
   terarah sebelum dianggap selesai.
3. **Produksi: jangan pasang cron alert dan jangan seed
   `enabled=1`** sebelum keputusan aktivasi owner terpisah.
   Seed/config produksi wajib `enabled=0` sebagai default,
   diverifikasi di preflight port (probe config + daftar cron
   host tujuan, termasuk crontab root — bukan hanya cron.d).
4. **Verifikasi klasifikasi gateway di target produksi** sebelum
   worker apa pun diaktifkan: `PAYLIST_WA_GATEWAY_URL` live
   persis membuat `kontak_wa_stub_identity_ok()` langsung true
   tanpa probe stub, jadi kombinasi `enabled=1` + cron + env live
   = dispatch sungguhan. Aktivasi harus membuktikan urutan:
   keputusan owner → nomor tujuan terverifikasi → antrean lama
   diputuskan nasibnya (42 baris staging tidak ikut terport;
   baris pending produksi apa pun ditinjau manual) → baru
   `enabled=1` + cron.
5. Koreksi catatan: rujukan "alert_worker tidak ada di cron"
   berikutnya wajib memeriksa crontab root + cron.d + systemd
   timer sekaligus.

Status tetap **PARTIAL / RELEASE HOLD**; temuan ini menahan
aktivasi worker alert produksi sampai butir 1–4 diputuskan,
tetapi tidak menunjukkan kirim live yang sudah terjadi.
B14/CAPTURE false, checkout OFF, D19 owner, Tripay DEFERRED
tidak berubah. Raw log probe: `audit70-work/logs/`.
