# Audit96-B — Kontrak penyelesaian backup (staging iso saja)

Bagian B audit96: koreksi gap A re-audit audit95 (PR #8, komentar
7860310671). Hanya desain + iso lokal dengan mock rclone. Produksi dan
standby tidak disentuh; rclone nyata **NOT RUN**; penerapan ke skrip
standby tetap butuh izin owner terpisah. Status rilis tidak berubah oleh
pekerjaan ini: tetap NO-GO / RELEASE HOLD sampai re-audit dan keputusan
owner.

## Gap yang diperbaiki

Publisher audit95 me-link `.complete` lokal **sebelum** listing, upload,
dan verifikasi remote. Akibatnya keberadaan `.complete` bukan bukti
backup selesai, dan konsumen belum memvalidasi marker sama sekali.

### Reproduksi pada kode lama (sebelum koreksi)

Harness bagian R menjalankan publisher + mock audit95 apa adanya
(`../audit95-work`, read-only):

| FI | Hasil kode lama |
|---|---|
| `MOCK_FAIL_LSF=1` | rc=1, **1 `.complete` lokal**, 0 `.complete` remote, nol upload |
| `MOCK_CORRUPT_SUFFIX=.complete` | rc=1, **1 `.complete` lokal**, **1 `.complete` remote korup** |

Kedua gap terkonfirmasi persis seperti temuan re-audit.

## Koreksi

### `backup-publish.sh`

1. **Marker lokal non-complete selama proses.** Manifest ditulis sebagai
   `<arsip>.prepared`. `.complete` lokal hanya dibuat (`ln` dari
   `.prepared`) sesudah marker remote terupload **dan** readback-nya
   cocok byte-per-byte. Kegagalan sebelum titik itu menghasilkan nol
   `.complete` lokal; `.prepared` yang tertinggal bukan bukti sah.
2. **Publikasi marker ambigu/korup = fail closed.** Upload marker gagal
   atau readback gagal dilaporkan `MARKER-UNKNOWN`; isi readback beda
   dilaporkan `MARKER-CORRUPT`. Keduanya exit nonzero, menyebut nama
   remote orphan/unknown, **tanpa hapus otomatis dan tanpa retry
   otomatis** (harness membuktikan upload marker tepat 1 kali dan orphan
   tetap ada). Pembersihan orphan keputusan owner.
3. **Snapshot input immutable per-run.** Dump dan baseline disalin sekali
   ke direktori snapshot unik `.run-<128-bit acak>` di stage, dibuat
   read-only (400). Hash, upload, dan verifikasi memakai snapshot itu,
   bukan berkas `.part` bersama yang bisa berubah atau dipakai ulang
   sesudah lock dilepas. Snapshot dibuang hanya sesudah publish
   terkonfirmasi; pada kegagalan dipertahankan untuk forensik dan
   path-nya dilaporkan.
4. **Permission privat.** `umask 077`, stage 700, direktori snapshot 700,
   semua berkas lokal hasil publish 600, lock 600.
5. **Flock eksklusif dipertahankan** selama seluruh publish (snapshot →
   listing → upload → verifikasi → marker). rc setiap perintah remote
   dicek; listing gagal bukan folder kosong; collision nama remote
   membatalkan sebelum upload; urutan upload sidecar → arsip →
   verifikasi readback (sha256 + `gzip -t` arsip, `cmp` sidecar) →
   marker terakhir → readback marker. Arsip lama tidak pernah
   dihapus/ditimpa.
6. Nama unik acak 128-bit tetap dipakai sebagai penghindar tabrakan,
   **bukan** no-clobber atomik remote sejati. Immutability backend atau
   kontrak penulis eksklusif tetap harus diverifikasi sebelum run
   standby sungguhan.

### `backup-validate.sh` (validator konsumen terpisah)

`backup-validate.sh <direktori> <basename_arsip>` — read-only, fail
closed. Kandidat restore/retensi hanya diterima bila **semua** lulus:

- basename persis `mariadb-warganet-YYYYMMDD-HHMMSS-<32 hex>.sql.gz`,
  tanpa path;
- marker `.complete` ada (`.prepared` tidak diterima), berkas reguler
  bukan symlink, ter-parse ketat: tepat kunci `format=1`, `archive`,
  `sha256`, `baseline`, `baseline_sha256`, `published_ts`; tanpa kunci
  ganda/tak dikenal/baris rusak;
- `archive` di marker == basename persis; `baseline` == nama turunan
  basename persis; `published_ts` == timestamp pada basename;
- sha256 arsip == marker; sidecar `.sha256` persis
  `<sha256>  <basename>` satu baris dan cocok marker;
- sha256 baseline == `baseline_sha256` di marker;
- `gzip -t` arsip lulus.

Marker hilang/korup, basename mismatch, hash mismatch (arsip, baseline,
sidecar), gzip rusak, symlink: semua ditolak dengan alasan eksplisit.
Isi korup tidak dicetak mentah ke log (dikutip aman `%q`).

### `mock-rclone.py`

Mock lokal saja (remote = direktori), copyto sengaja tidak immutable dan
tidak ada perintah delete. Injeksi audit95 dipertahankan, ditambah
`MOCK_FAIL_READBACK_SUFFIX` (unduh-balik gagal, upload sukses) dan
`MOCK_CORRUPT_READBACK_SUFFIX` (salinan readback korup, remote utuh).

## Hasil harness

`bash backup-harness.sh` — **TOTAL PASS=25 FAIL=0**, rc=0
(`backup-harness.log` hasil aktual run terakhir):

- **R1–R2** reproduksi gap kode lama (tabel di atas): 2/2.
- **T1–T1b** kontrol positif publish + validate remote dan stage PASS,
  urutan sidecar → arsip → marker: 2/2.
- **T2** `lsf` gagal: rc=1, **nol `.complete` lokal dan remote**, nol
  upload, `.prepared` tertinggal, validator menolak: PASS.
- **T3** marker korup di remote: rc=1 `MARKER-CORRUPT`, nol `.complete`
  lokal, orphan remote utuh, upload marker tepat 1 kali (tanpa
  hapus/retry), validator menolak remote: PASS.
- **T4** readback marker gagal: rc=1 `MARKER-UNKNOWN`, nol `.complete`
  lokal, orphan dilaporkan: PASS.
- **T5** readback marker tidak cocok padahal remote utuh: publisher
  tetap fail closed rc=1, nol `.complete` lokal (validator atas remote
  lulus, tetapi tanpa konfirmasi publisher backup tidak dinyatakan
  selesai): PASS.
- **T6** upload marker gagal: rc=1 `MARKER-UNKNOWN`, nol `.complete`
  lokal dan remote: PASS.
- **T7** collision remote: abort sebelum upload, isi lama utuh, nol
  `.complete` lokal: PASS.
- **T8** checksum mismatch arsip remote: fail closed, nol `.complete`,
  validator menolak: PASS.
- **T9** sidecar gagal: arsip tidak terupload, nol `.complete`: PASS.
- **V1–V8** validator menolak marker hilang, marker korup, basename
  mismatch, hash arsip mismatch, hash baseline mismatch, sidecar
  mismatch, gzip rusak walau hash cocok, dan `.prepared` sebagai
  pengganti `.complete`: 8/8.
- **P1** permission stage=700, arsip/marker/baseline/sidecar/lock=600:
  PASS.
- **P2** snapshot immutable: `.part` bersama dimutasi di tengah publish
  (copyto lambat), arsip remote tetap isi snapshot awal: PASS.
- **P3** dua publisher paralel satu stage terserialisasi flock, nama
  unik, keduanya bermarker: PASS.
- **P4** restore iso sederhana dari arsip tervalidasi: validate +
  `gzip -t` + isi 39 tabel dan penanda selesai dump utuh, sama dengan
  sumber: PASS.
- **P5** arsip lama lestari sesudah semua uji: PASS.

Restore SQL sungguhan ke MariaDB **NOT RUN** di bagian ini (P4 hanya
gzip + isi); bukti restore iso MariaDB audit sebelumnya tidak diganti
oleh hasil ini.

## Hash kandidat

SHA256 berkas bagian B saat laporan ini ditulis:

```
4a457fd3cbcfd5ac42948e6dc6f61c790651e10da17d8aa2f6488a1fc6cd78df  backup-publish.sh
f911336259d31f75ad6e524fa04eb42e85717cee99af88271edae5027e4dcb7a  backup-validate.sh
c03edd612717d5264ad40b940e341feb7581b337a384e678f2b82c534c8742ff  mock-rclone.py
d2668284483d668785722bea36e03a36a69df0014df64e600376608bd53e38ad  backup-harness.sh
c94b94af3e7496b079429e76e71ffbac44e2ea744660427dcc052532cd442993  backup-harness.log
```

## Checklist penerimaan operasional (belum dijalankan, butuh izin owner)

1. Izin owner eksplisit untuk integrasi terbatas ke skrip standby saja
   (tanpa retensi/cron/sync/produksi).
2. Verifikasi immutability backend tujuan atau kontrak penulis eksklusif
   sebelum run standby; nama acak saja bukan no-clobber atomik.
3. Satu publish teramati ke tujuan terenkripsi yang sudah ada, lalu
   `backup-validate.sh` atas hasil unduhan dan restore iso sungguhan.
4. Prosedur orphan: `MARKER-UNKNOWN`/`MARKER-CORRUPT` ditangani manual
   owner (validasi dulu, jangan hapus/retry otomatis); `.prepared`
   tertinggal tidak pernah dianggap backup sah.
5. Konsumen restore/retensi wajib menjalankan validator; keberadaan
   `.complete` saja tidak cukup.

## Batasan

- Semua bukti di atas mock lokal; perilaku rclone nyata, backend, dan
  jaringan **NOT RUN**.
- Validator memeriksa direktori lokal; pengunduhan kandidat dari remote
  dan keutuhan transport-nya di luar cakupan skrip ini.
- Tidak ada arsitektur backup baru; arsip lama dan retensi tidak
  disentuh.
