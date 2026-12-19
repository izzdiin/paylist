# Audit64 Pekerja B — Lifecycle Sender.kt: item single ditahan (held), heartbeat kedaluwarsa tercatat

**Tanggal:** 15 Desember 2026. **Dasar:** keputusan owner 15 Des 17:53 WIB,
opsi 2 audit63 (`audit63-zte.md` §4). **Status eksplisit: backlog
prioritas tinggi, BUKAN syarat rilis.** Pekerjaan ini tidak mengubah
status PARTIAL / RELEASE HOLD sempit kaki APK B4, tidak membuka port
kandidat, dan tidak mengganti APK kandidat ZTE (`bec746a5…` tetap apa
adanya; tidak ada APK dipasang/dikirim ke perangkat). Tanpa merge,
tanpa self-approve, tanpa push ke main (`e55efa6c` tidak disentuh),
B14 dan CAPTURE_TO_ROOM_READY tetap false (tidak disentuh; keduanya
tidak ada di sumber Android ini).

## 1) Masalah (audit63)

`Sender.kt:944-945` lama: item `single` yang rutenya hilang
(`routeById == null`), dinonaktifkan (`!route.enabled`), atau URL/secret
kosong dikembalikan `true` ("selesai") sehingga `flushSerial` menghapusnya
permanen. Heartbeat kedaluwarsa (bucket selisih ≥2 jendela 15 menit)
dibuang tanpa kirim dan tanpa catatan durable selain baris log. Flush
memproses seluruh antrean, jadi menonaktifkan route untuk isolasi uji
pasti menghapus heartbeat pending (alasan opsi A audit63 BLOCKED).

## 2) Perubahan

Sumber lokal kandidat `mvp-p1/app/` (backup sebelum edit di
`audit64-work/backup-before/`, hash sama dengan audit53). Tiga berkas:

- `app/src/main/java/com/netter/paylist/Sender.kt` (+127/−11 dari
  kandidat lokal): jalur single ditulis ulang.
  - Rute hilang/dinonaktifkan/belum lengkap → item **ditahan (held)**
    sebagai karantina transien (`quarantined` + `quarantine_transient`
    + `hold_reason`), ditulis durable tercek, dicatat sekali per alasan
    di log lokal. **Attempts/last_error/last_try tidak berubah** (bukan
    markFail), tidak ada POST, item tidak dihapus. Flush berulang
    dengan alasan sama tidak mengubah apa pun dan tidak membanjiri log.
    Item held tidak dihitung eligible retry (`eligibleQueueSize` sudah
    mengecualikan karantina) sehingga tidak reschedule tanpa akhir dan
    tidak memblokir item eligible lain.
  - Rute aktif+lengkap lagi dan item tidak kedaluwarsa → hold transien
    dicabut durable tercek **sebelum** POST (gagal tulis = tanda
    dikembalikan, tidak ada pengiriman pass itu), lalu POST seperti
    sebelumnya: sukses menghapus item tepat sekali, gagal jaringan/5xx
    antre lagi dengan dedupe_key yang sama.
  - Heartbeat kedaluwarsa: pemeriksaan sesudah cek rute, jadi selama
    rute nonaktif ia ikut ditahan utuh. Sesudah rute aktif, ia **tidak
    dikirim basi dan tidak dibuang diam-diam**: dilepas dari antrean
    hanya sesudah catatan durable tersimpan tercek; pencatatan gagal →
    tetap terkarantina dengan alasan terlihat + lastFailure.
  - Evidence hold immutable (audit29/D34) tetap diperiksa paling awal
    di `processItem` dan tidak disentuh jalur hold single; penjaga
    tulis antrean D34 di Store tidak diubah.
  - Kontrak terminal single lama tidak berubah: 2xx tanpa blok match
    dan 4xx tetap terminal terlihat (markFail + selesai), hanya
    5xx/jaringan yang retryable. Jalur chain tidak diubah (karantina
    transien chain tetap menaikkan attempts seperti sebelumnya).
- `app/src/main/java/com/netter/paylist/Store.kt` (+50/−0): catatan
  heartbeat kedaluwarsa durable kunci terpisah `expired_heartbeats`
  (bukan terminal_outcomes pembayaran, supaya tidak mengotori hitungan
  unresolved/riwayat dan tidak menekan enqueue rantai). Isi hanya
  dedupe_key, route_id, bucket, attempts, last_error, waktu — tanpa
  secret/URL/payload. Upsert idempotent per dedupe_key+route_id, cap
  100 entri terakhir, last-good snapshot seperti terminal (commit gagal
  tidak dipercaya durable).
- `app/src/test/java/com/netter/paylist/StoreSenderTest.kt` (+288/−0):
  7 tes regresi baru (di bawah).

Hash SHA-256 sesudah edit: Sender.kt
`784ddd5a820ee16eed91df8732d54991ecf5f12404dd12a30e9e1d463c990be7`,
Store.kt `381b0036febced8c12e6675a52446b5723535c231fb911ed3429c86a1ff9b06c`,
StoreSenderTest.kt
`471ad6e2446a3de91c7eb76bb0b28a446f26c6d280c263c6ab4818e5689a5068`.
Scan secret pada diff: bersih (hanya kata secret generik/test-secret
dummy lama; tidak ada kredensial nyata).

Catatan jujur soal diff terhadap repo: `app/` di branch
`fix/mvp-p1-legacy` tertinggal dari sumber kandidat lokal sebesar
perubahan D34 audit53 yang dulu hanya diterbitkan sebagai dokumen
(Sender remote 1080 baris vs kandidat 1127; Store 711 vs 761; tes 1053
vs 1226). Karena itu diff branch review terhadap base memuat sinkronisasi
D34 + audit64 sekaligus (Sender +179/−16, Store +101/−1, tes +461/−0).
Angka audit64 murni adalah +127/−11, +50/−0, +288/−0 di atas. Menerapkan
audit64 ke versi remote lama akan membuang evidence hold D34, jadi
tidak dilakukan.

## 3) Tes regresi baru (7)

1. `disabledRouteHoldsSingleUntilReenabledThenSendsExactlyOnce` — rute
   dinonaktifkan sementara: flush 2×, pending utuh, attempts=2/
   last_error/last_try persis, 0 POST, eligible 0; duplikat enqueue
   tetap 1 item; rute aktif lagi → terkirim tepat 1×, flush ulang 0.
2. `missingOrIncompleteRouteHoldsSingleWithoutDeleting` — rute dihapus
   lalu kembali tanpa secret: ditahan dua-duanya, attempts 0, 0 POST;
   lengkap lagi → terkirim 1×.
3. `expiredHeartbeatHeldWhileDisabledThenRecordedNotSent` — heartbeat
   kedaluwarsa + rute nonaktif: ditahan utuh attempts=2, belum ada
   catatan; rute aktif: tidak dikirim, antrean kosong, catatan durable
   1 entri; enqueue ulang yang sama tidak menggandakan catatan.
4. `expiredHeartbeatRecordFailureQuarantinesInsteadOfDeleting` —
   commit catatan dibuat gagal: item tetap terkarantina, catatan tidak
   dipercaya durable; storage pulih → tercatat 1, item dilepas.
5. `heldSingleDoesNotBlockLaterEligibleSingle` — item held di depan
   tidak memblokir single eligible rute lain.
6. `singleRetryAfterHoldKeepsSameDedupeAndDeliversOnce` — sesudah hold,
   POST pertama gagal jaringan (attempts 1), duplikat enqueue di antara
   retry tetap 1 item, retry sukses selesai, kedua percobaan membawa
   dedupe_key sama (idempoten di server), tidak ada kirim ketiga.
7. `evidenceHoldSingleNotTouchedByDisabledOrExpiredRoute` — evidence
   hold single kedaluwarsa + rute nonaktif/aktif: tidak dihapus, tidak
   di-POST, attempts 0, tidak dicatat sebagai kedaluwarsa.

## 4) Hasil build/tes (persis)

Host `laptopgrt2`, user `warganet`, direktori uji terisolasi baru
`/home/warganet/paylist-a64-test` (salinan skeleton `paylist-a53-test`
tanpa build dir, sumber `app/` dioverlay dari lokal, hash di box sama
persis dengan lokal sebelum build; direktori a53 tidak ditimpa, tidak
ada proses gradle lain saat mulai). Perintah:
`gradle cleanTestDebugUnitTest testDebugUnitTest --no-daemon`
(JDK17 + gradle 8.9 + Android SDK box, batas heap sama seperti audit53).

- compileDebugKotlin + compileDebugUnitTestKotlin: **PASS**
  (satu baris daemon Kotlin terminated pada startup attempt #1 di log,
  build tetap lanjut dan sukses — dicatat apa adanya).
- Unit test: **BUILD SUCCESSFUL in 6m 36s, GRADLE_RC=0,
  tests=50 skipped=0 failures=0 errors=0** (43 tes lama + 7 baru,
  ketujuh nama tes baru tercantum di XML hasil). **PASS.**
- `assembleDebug`: **NOT RUN** (sengaja: tidak membuat/mengganti APK
  kandidat; kompilasi debug sudah terbukti lewat unit test).
- Uji perangkat/ZTE, replay, kirim live: **NOT RUN** (di luar cakupan;
  kaki APK B4 tetap BLOCKED sampai keputusan owner berikutnya).

## 5) Publish branch review

Branch terpisah `fix/sender-lifecycle-audit64` dibuat dari
`fix/mvp-p1-legacy` head `757cd1082ea3a93ba0cac8997af49a56eed9cbdf`
(main `e55efa6c4440ab91253e35d31f48db1ad0d4febf` terverifikasi tidak
disentuh). Alasan branch terpisah: menghindari tabrakan head PR
#7/#8 yang sedang dipakai bundle audit lain, dan diff D34+audit64
terlihat utuh untuk review independen. Commit kode+tes:
`33a0dfe6bbc1fe91713df0e4cbddcfe9880e49e8`, terverifikasi blob remote
3/3 persis lokal (Sender `df6c7f0d…`, Store `2cf5576c…`, tes
`6553d8cc…`, SHA-256 cocok). Bukti ini diterbitkan menyusul di
`audit64/audit64-sender.md` pada branch yang sama; head akhir sesudah
bukti + nomor PR dicatat di laporan pekerja dan badan PR (bukti tidak
bisa memuat head commit-nya sendiri). PR draft ke `fix/mvp-p1-legacy`
tanpa merge/self-approve; review independen = approval owner +
auditor yang ditunjuk per PR (MES D3).

## 6) Residual / keputusan berikutnya

- Item single pada rute yang dihapus permanen kini tertahan
  terkarantina tanpa batas waktu (terlihat, attempts utuh) sampai rute
  dengan id sama dibuat lagi atau owner merekonsiliasi manual; tidak
  ada UI hapus karantina single di pekerjaan ini.
- Heartbeat yang sudah kedaluwarsa selama rute dinonaktifkan tidak
  akan dikirim sesudah rute aktif; ia dicatat durable lalu dilepas.
  Untuk mengulang opsi A audit63 di ZTE, heartbeat lama akan tetap
  utuh selama route nonaktif (syarat yang dulu gagal), dan sesudah
  route dipulihkan ia tercatat, bukan terhapus diam-diam.
- Re-enqueue heartbeat bucket yang sama sesudah terkirim membuat item
  baru (idempotensi lokal hanya selama pending; dedupe bucket di
  server adalah penjaga kirim ulang, sama seperti sebelumnya).
- Perubahan ini baru hidup bila APK baru dibangun/dipasang atas
  keputusan owner tersendiri; APK kandidat ZTE saat ini tidak berubah.

## 7) Head akhir (dicatat lokal sesudah publish)

Head akhir branch `fix/sender-lifecycle-audit64`:
`4c517563564547a621d0ea1f687611aac538ce37` (kode+tes
`33a0dfe6bbc1fe91713df0e4cbddcfe9880e49e8` di atas base
`757cd108…`). PR draft #9 ke `fix/mvp-p1-legacy`, state open/draft,
merged=false, mergeable_state clean, head PR terverifikasi sama.
Blob bukti remote `9307ffd2…` persis lokal sebelum bagian ini
ditambahkan; bagian ini hanya di salinan lokal supaya head akhir
tercatat tanpa commit tambahan.
