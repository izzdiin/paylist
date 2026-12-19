# Audit47 warganet — env stub WA di definisi container/job + rerun manual audit41

**Tanggal:** 13 Des 2026, 12:47–12:49 WIB. **Lingkup:** STAGING warganet
saja (laptopgrt2, container `warganet-staging` :3110). Menutup temuan
audit46-regresi: `wg-manual-a41` **61 PASS / 1 FAIL** karena assertion
WA stub membutuhkan `PAYLIST_WA_GATEWAY_URL` di dalam job worker,
sedangkan env itu tidak bisa diteruskan pemanggil ke job nyata
(`PRL_TEST_ENV` stub-only audit44). Status keseluruhan tetap
**PARTIAL / RELEASE HOLD**; berkas ini bukan GO. Tanpa produksi,
merge, pilot, capture, replay antrean lama, kirim WA/email/router
live, dan tanpa posting GitHub.

Bahan kerja + log mentah: `audit47-wg-work/` (skrip instalasi, uji
negatif, run-lib hasil patch, `logs/` termasuk log rerun penuh).
Di host: `/root/a47-work/`.

## Yang diubah (dua lapis, tanpa bypass containment)

Env container utama saja tidak cukup: job worker adalah container
efemeral baru dari image yang sama (`docker create --network
container:warganet-staging`), jadi env container utama tidak diwarisi
otomatis. Karena itu:

1. **Definisi container** `warganet-staging` di-recreate identik
   (image `sha256:faae0a736491f9cb33547d9204632f9b67a903966ceaf3bf2743d7d6c4f3fb96`,
   restart `unless-stopped`, network `staging-net` IP 172.21.0.2,
   DNS 172.21.0.1, port 3110:80, volume
   `/usr/local/app/app-warganet-staging/html:/var/www/html`,
   extra_hosts `wa.netter.my.id` + `wawarga.netter.my.id` →
   127.0.0.1) ditambah satu env:
   `PAYLIST_WA_GATEWAY_URL=http://127.0.0.1:18099/send`
   (stub WA terisolasi harness audit41 di loopback container; job
   berbagi network namespace container, jadi loopback job = stub
   itu, bukan gateway nyata). ID container berubah
   `694a33fd370d…` → `042a49af4abf…`; IP dipertahankan eksplisit
   172.21.0.2 (sebelumnya dinamis, kebetulan .2).
2. **Definisi job kanonis** `/usr/local/bin/paylist-run-lib.sh`
   (host laptopgrt2 saja): helper baru `prl_wa_stub_env` membaca
   `PAYLIST_WA_GATEWAY_URL` dari definisi container target dan
   mewariskannya ke job **hanya** bila persis pola stub loopback
   `http://127.0.0.1:<port>/send`. Nilai ada tetapi bukan loopback
   stub (gateway nyata, IP LAN, path lain, query/userinfo, nama
   `localhost`) atau definisi tidak terbaca = **fail-closed return
   125 sebelum fence diambil**. Env absen = tidak diwariskan
   (worker fail-closed seperti sebelumnya). Guard audit44 tidak
   berubah: `PRL_TEST_ENV` tetap ditolak untuk label nyata, label
   `effect` + supervisor allowlist + fence/ack kanonis tetap jalur
   satu-satunya. SHA run-lib `83a5990a…` → `02785f7156e0f64eb516aaa51ad95f39fe226e4f4b499fd3edc869c72cc05ac2`
   (mode 755 dipertahankan). Catatan: salinan run-lib deV2 di stbjkt
   tidak disentuh tugas ini, jadi SHA kedua host kini berbeda —
   penyamaan/re-audit adalah keputusan terpisah.

Berkas aplikasi staging tidak diubah. Harness/drive audit41 tidak
diubah (SHA host = workspace: drive `a80594da…`, harness
`f3205c03…`); assertion asal dipertahankan persis.

## Backup dan rollback

Backup `.bak` **di luar webroot** sebelum perubahan apa pun,
`/usr/local/app/app-warganet-staging/backup-audit47-20261213/`
(mode 700):

- `paylist-run-lib.sh.bak` SHA `83a5990a…` (asli pra-audit47)
- `paylist-wg-cron.sh.bak` SHA `84a916fc…` (tidak diubah, cadangan)
- `warganet-staging.inspect.json.bak` (mode 600) SHA `e3cee399…`

Container lama tidak dihapus: berhenti dengan nama
`warganet-staging-pre-a47-20261213` (ID `694a33fd370d…`, Exited 0)
sebagai rollback instan. Rollback env, di bawah singlewriter lock +
intent dan fence absen:

1. `docker rm -f warganet-staging`
2. `docker rename warganet-staging-pre-a47-20261213 warganet-staging`
   lalu `docker start warganet-staging`
3. `cp -a …/backup-audit47-20261213/paylist-run-lib.sh.bak /usr/local/bin/paylist-run-lib.sh`
4. Smoke `curl http://127.0.0.1:3110/` harap 302, fence absen,
   state probe 918/919/920 `logged`.

Sesudah rollback, `wg-manual-a41` kembali 61/1 (env stub absen di
job) — itu keadaan pra-audit47 yang diketahui. Container lama boleh
dihapus operator sesudah audit47 diterima; penghapusan tidak
dilakukan tugas ini.

## Langkah eksekusi

1. Preflight: fence host+container absen, intent absen, tidak ada
   sisa job container, ID/image container dan SHA run-lib persis
   audit46, state awal + per-row nonfixture dicatat.
2. Backup `.bak` di atas, lalu singlewriter flock + intent.
3. Pasang run-lib patched secara atomik (`bash -n` dulu), recreate
   container, smoke root **302**. Rollback otomatis di skrip bila
   `docker run`/smoke gagal (tidak terpicu).
4. Verifikasi definisi + egress loopback (di bawah), state sesudah
   recreate identik, lock dilepas.
5. Uji negatif containment, lalu rerun drive manual audit41 persis
   seperti audit46 (`wg/a41/drive-wg.sh test`, flush lewat job
   `effect` kanonis generation 2062, ack terverifikasi).

## Hasil persis

| Uji | Hasil |
|---|---|
| Helper `prl_wa_stub_env` unit lokal (fake docker) | **15 PASS, 0 FAIL** (loopback lolos; absen kosong; https gateway nyata, IP LAN, path lain, query, `localhost`, inspect gagal semua ditolak) |
| Uji negatif live host | **7 PASS, 0 FAIL** (`PRL_TEST_ENV` label `effect` → 125 sebelum fence; dummy container env `https://wawarga.netter.my.id/send` tidak pernah start → helper rc=1 dan job ditolak 125 sebelum fence; fence absen, tidak ada job container) |
| Rerun `wg-manual-a41` 12:48:33–12:48:54 WIB | rc=0 **62 PASS, 0 FAIL** (setup 2, legacy 14, manual 21, lockorder 3, topup 3, source 6, wa-prep 5, wa 1, cleanup 7) |
| Flush job kanonis di rerun | `sent=1, cancelled=1, requeued=0, by_kind.wa=1, pending_total=0`, hits stub **2**, assertion lama `worker source kanonis: mismatch cancelled, benar sent via stub` **PASS** |
| Smoke akhir | root 302, notify GET 405, fence host+container absen, intent absen, stub 18099 mati sesudah harness (port ditolak errno 111) |

Tick cron alami sesudah recreate juga terbukti jalan lewat jalur
kanonis: ack generation 2061 `watchdog` dan 2063 `effect` dengan
`container_id` baru `042a49af…`, `verified_quiescence=1`, fence
bersih. Effect outbox tetap 0, jadi tick itu tidak mengirim WA apa
pun.

## Egress: stub saja, tanpa WA live

- Env job hanya bisa loopback: pewarisan menolak nilai
  bukan-`127.0.0.1` sebelum fence (uji negatif di atas), dan kode
  worker tidak punya fallback URL gateway live (grep drive:
  `tidak ada URL gateway live fallback di kode`).
- Nama gateway nyata di container resolve ke loopback:
  `getent hosts wa.netter.my.id wawarga.netter.my.id` →
  `127.0.0.1` keduanya (extra_hosts dipertahankan di definisi baru).
- Probe TCP tanpa payload dari container: `wa.netter.my.id:443`,
  `wawarga.netter.my.id:443`, dan `127.0.0.1:18099` (stub mati)
  semua **ditolak errno 111**. Tidak ada koneksi ke gateway nyata
  dan tidak ada payload WA yang dikirim ke mana pun selain stub
  loopback harness (hits=2, nomor fixture).
- Konsekuensi env permanen: tick cron worker yang menemukan baris
  WA saat stub tidak jalan akan mencoba loopback 18099, ditolak,
  lalu requeue backoff — tetap tanpa kirim live, setara fail-closed
  env-hilang sebelumnya dari sisi egress. Jalur alert tidak memakai
  env ini dan tidak diubah (`alert_outbox=34`, `alert_enabled=1`
  sebelum dan sesudah).

## Integritas state (awal = akhir)

- Log 918/919/920 tetap `logged` 3/3, `applied_at` NULL, hash
  `c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`,
  tanpa replay — di state awal, sesudah recreate, dan akhir.
- Klaim nonfixture identik: `[61,"115932722886"]`, root
  `paylist_spent_claims` n=61
  `f8729922390c3a088d69e71c345466ac3057551a810773626f4fe4a9b3306057`,
  quarantine/ambiguity 0, **PER-ROW-IDENTIK** awal–akhir.
- Effect outbox 0, prov 0, fixture bersih (cleanup harness 7/0).

## NOT RUN / residual jujur

- Suite regresi lain audit46 (D20, cross, x4c, MT, manual a42,
  containment, DDL migv3) **NOT RUN** di tugas ini; yang di-rerun
  hanya manual audit41 sesuai tugas. Hasil audit46 suite lain tidak
  diklaim ulang sebagai bukti audit47.
- deV2 **NOT RUN / tidak disentuh**, termasuk penyamaan SHA
  run-lib `02785f71…` ke stbjkt.
- Render UI browser: **NOT RUN** (tidak ada perubahan UI; smoke
  HTTP saja).
- Produksi, merge, pilot, capture, replay antrean lama, kirim
  WA/email/router live, response-loss/D17, DDL live, D-state:
  **NOT RUN**, tidak diotorisasi. D19 tetap owner-handled.
- Container lama `warganet-staging-pre-a47-20261213` masih ada
  berhenti di host sebagai rollback; penghapusannya menunggu
  penerimaan operator.

Mohon re-audit terarah atas pewarisan env stub loopback ini.
Tanpa GO/merge/produksi/pilot/capture sampai owner memutuskan.
Status **PARTIAL / RELEASE HOLD**.
