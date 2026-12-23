# Audit42 — Jawaban audit ChatGPT PR #8 7652400232 (staging saja)

**Tanggal:** 12 Des 2026 malam WIB. **Referensi:** audit ChatGPT
PR #8 `7652400232` (PARTIAL / RELEASE HOLD, head `0cbe5dc7`),
bukti sebelumnya `audit41.md`. **Lingkup:** STAGING kedua billing
saja — warganet laptopgrt2 container `warganet-staging` :3110,
deV2 stbjkt container `deV2` :4600. Tanpa produksi, merge, pilot,
capture, replay antrean lama, kirim WA/email live. Status tetap
**PARTIAL / RELEASE HOLD**; berkas ini bukan GO. D17/response-loss
Android NOT RUN, D19 owner-handled.

Bukti rinci: `audit42-a.md` (karantina per-event, operation key,
lock kode NULL) dan `audit42-b.md` (migrasi outbox v3, deny-list,
WA legacy deV2, stub D21). Source persis live teredaksi, harness,
migrasi, dan log diterbitkan di branch `fix/mvp-p1-legacy`
direktori `audit42/` (bukan main); manifest SHA di
`audit42/MANIFEST.tsv`.

## Hasil

| Drive | warganet | deV2 |
|---|---|---|
| Audit42-A terarah | **43 PASS, 0 FAIL** | **11 PASS, 0 FAIL** |
| Migrasi outbox v3 quiescence (tabel uji + verify live) | **17/0**, rerun 13/0, verify 15/0 | NOT APPLICABLE |
| Deny-list refresh + alokator nyata | **6 PASS, 0 FAIL** (generation 22→23, skip mod 100→101) | — |
| Fallback WA legacy | — | deploy **10/0**, harness boundary **11/0** |
| Stub D21 warganet rerun | **49 PASS, 8 FAIL** (temuan di bawah) | — |
| Browser warganet staging | **NOT RUN** (tunnel down) | — |
| Controlled restart warganet-staging | **NOT RUN** (tunnel down) | tidak dilakukan (pin fonnte) |

Regresi konsolidasi finisher 12 Des 21:29–21:34 WIB — **deV2
saja**, karena tunnel SSH laptopgrt2 down sejak ±21:19 WIB
(cloudflared `websocket: bad handshake`, retry berkala s.d.
21:34 WIB tetap gagal; jalur jump Windows juga gagal di bagian B):

| Regresi | deV2 | warganet |
|---|---|---|
| D20 | **170 PASS, 0 FAIL** | NOT RUN (tunnel) |
| Audit35-cross/x4c | **108 PASS, 0 FAIL** | NOT RUN (tunnel; x4c wg 132 NOT RUN) |
| Audit34-MT | **100 PASS, 0 FAIL** | NOT RUN (tunnel) |
| audit39-p0 | **51 PASS, 0 FAIL** | 16/0 di bagian A; rerun finisher NOT RUN |
| audit39-p1 stub D21 | **69 PASS, 0 FAIL** (generasi 751→762, fence akhir absen) | lihat stub D21 49/8 di atas |

State deV2 awal dan akhir regresi identik: klaim nonfixture
`6794358ca64ac3547fa0aeeb7228587080e55046c8c008f0bd171885e5701dee:73`,
log 918/919/920 hash
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`
(tetap `logged` 3/3), outbox/prov 0, fixture 0, fence/intent
absen. Warganet: 918/919/920 `logged` 3/3 dan klaim nonfixture
tak berubah pada cek terakhir bagian A/B sebelum tunnel down;
verifikasi ulang sesudahnya NOT RUN.

## Bagian A — karantina per-event, operation key, lock NULL

- **P0 karantina warganet per-event+ledger:** klaim durable baru
  `paylist_legacy_quarantine_claims` PK `(account, log_id,
  legacy_pemasukan_id)`; keputusan tahan selalu diturunkan segar
  dari ledger manual, tidak pernah dari status klaim released;
  pelepasan hanya di transaksi settlement, terikat `payment_id`
  + hash bukti persis. Scope konservatif eksplisit permanen:
  `nominal-manual-persis`, `nominal-harapan-payment-manual`,
  `pelanggan+dasar-kode-null`, `pelanggan+dasar-tanpa-join`;
  baris ter-join berkode berharapan berbeda tidak menahan
  (paparan historis staging 0 baris, dibuktikan fixture).
  Teruji 16/0 termasuk tiga event berurutan, bukti pakai ulang
  ditolak, ambigu dua kandidat, release konkuren vs match baru.
- **P1 operation key:** warganet kunci disimpan hash SHA-256 saja
  (migrasi backfill, cek duplikat 0, PK hash, DROP kolom mentah,
  rerun idempotent), binding immutable `(account, aktor,
  payment, id_pelanggan tersimpan)` di semua lookup/UPDATE;
  deV2 scope akun di semua titik termasuk penolakan. Teruji
  warganet 8/0, deV2 6/0 (reassignment, akun lain, invoice lain
  semua 409 tanpa membocorkan hasil lama).
- **P1 lock kode NULL lintas nominal:** kunci bersama pelanggan
  sesudah nominal, baca segar sesudah kunci pelanggan, transaksi
  READ COMMITTED ter-scope (run gagal errno 1020 REPEATABLE-READ
  dipertahankan sebagai bukti akar), manual NULL memindai klaim
  spent pelanggan+dasar <600 detik nominal berapa pun → 409
  durable. Teruji 8/0 termasuk konkuren dua arah dan holder
  commit selagi menunggu kunci.

SHA live bagian A: WG `paylist_match.php` `716ff717…`,
`paylist_apply.php` `286b8d4a…`, `finance/manual_in.php`
`0a9990b7…`; deV2 `finance/in.php` `93e3966b…` (penuh di
`audit42-a.md` + manifest).

## Bagian B — migrasi v3, deny-list, WA legacy, stub D21

- **Migrasi outbox v3:** flag env quiescence tidak dibaca;
  skrip menegakkan sendiri `GET_LOCK` eksklusif, fence `C2_FENCE`
  eksklusif bertoken, probe HTTP wajib 503 sebelum DDL, drain via
  `LOCK TABLES WRITE` + timeout abort sebelum DDL, writer
  konkuren gagal 1205, fingerprint antrean antar langkah,
  ADD unique baru terverifikasi sebelum DROP lama, verifikasi
  InnoDB/enum/unique persis. Tabel uji 17/0, rerun 13/0, verify
  live 15/0 tanpa DDL. Tanpa DDL produksi.
- **Deny-list:** refresh snapshot SELECT-saja di bawah isolasi,
  sync jalur sah generation 22→23, alokator nyata tanpa bypass
  melewati total deny mod 100 ke mod 101. 6/0. Snapshot manual
  TTL 24 jam tetap residual.
- **WA legacy deV2:** `kontak_wa_endpoint()` tanpa fallback live
  (env hilang/invalid/publik = null), pemanggil fail-closed,
  `api.fonnte.com` di-pin staging-sink di `/etc/hosts` container
  (**tidak durable** lintas restart; butuh `extra_hosts` compose,
  keputusan owner). Bukti sink 11/0, tanpa kirim live.
- **Stub D21 warganet 49 PASS, 8 FAIL — temuan nyata:** seksi 3
  leader-exit-child supervisor rc0 `observed_pids=1`, child
  `sleep 30` tersisa; seksi 4 survivor nested terdeteksi. Snapshot
  supervisor bisa melewatkan descendant leader yang exit sangat
  cepat pada jalur stub tanpa boundary job container. Jalur cron
  nyata memakai boundary job container + cgroup; bukti stub ini
  **tidak diklaim PASS penuh**, belum diperbaiki tahap ini.

## NOT RUN / residual jujur

- Tunnel SSH laptopgrt2 down sejak ±21:19 WIB s.d. retry terakhir
  21:34 WIB: browser render warganet (`history_proforma.php`,
  harness `audit42/wg/ui-sim-wg.php` + `.mjs` siap), controlled
  restart `warganet-staging`, regresi konsolidasi warganet
  (D20 179, cross 97, x4c 132, A34-MT 82), dan verifikasi keadaan
  akhir fence/D21 warganet **NOT RUN**. Restart tanpa bisa
  verifikasi fence/antrean/smoke sesudahnya tidak aman.
- Stub D21 warganet 8 FAIL di atas terbuka.
- Pin fonnte deV2 tidak durable; tautan promo fonnte halaman
  member (klik browser pengguna) masih menunjuk host publik.
- Recurring sah pelanggan+dasar sama sesudah riwayat manual
  kode-NULL/tanpa-join tetap butuh bukti independen baru per
  pembayaran — tuntutan audit, beban operator.
- ACL per-router warganet belum ada (finance installation-wide
  eksplisit). Deny-list snapshot manual TTL 24 jam.
- Paket produksi kelak wajib: migrasi karantina + transformasi
  operation hash + outbox v3 quiescence sebelum kode dalam
  quiesce yang sama; rollback sesudah DROP kolom mentah butuh
  restore DB/backup. Tabel lama `paylist_legacy_ambiguity`
  dipertahankan.
- Produksi/merge/pilot/capture/replay antrean lama, kirim
  WA/email live, D17/response-loss Android: **NOT RUN**, tidak
  diotorisasi. D19 owner-handled.

Mohon re-audit independen atas bundle ini. Tanpa GO/merge/
produksi/pilot/capture sampai owner memutuskan.
