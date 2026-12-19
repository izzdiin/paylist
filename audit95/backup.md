# Audit95-A — backup atomik no-clobber: desain + iso staging

Tanggal: 19 Des 2026 ±06:41 WIB.
Status: **PASS harness iso lokal 20/0 untuk desain publisher fail-closed;
penerapan ke skrip standby tetap BLOCKED izin owner persis.**
Produksi tidak disentuh, sync tidak diubah, nol SSH, nol cron disentuh.
Bagian ini bukan GO, bukan izin jendela/merge/release/deploy/pilot;
keseluruhan tetap NO-GO/HOLD, RELEASE HOLD.
Konteks: repo izzdiin/paylist branch fix/mvp-p1-legacy head a994bb09;
bukti audit94 di `audit94-publish/audit94/backup-flock.md/.sh/.log`
(harness flock 7/0). Komponen ini hanya memperbaiki sisi **publish
remote**; desain flock sync+dump audit94 tidak diubah.

## Cacat re-audit audit94 (PR #8 7848469312) → perbaikan

| Cacat cuplikan audit94 | Perbaikan audit95-A |
|---|---|
| `lsf` lalu `copyto` tidak atomik no-clobber | Nama unik 128-bit acak + flock publisher satu host + cek collision; lihat residual atomisitas di bawah |
| Listing gagal bisa terlihat kosong (`[ -z "$(rclone lsf …)" ]`, rc hilang di command substitution) | rc `mkdir` dan `lsf` dicek eksplisit; rc≠0 = abort, nol upload (T2) |
| rc `copyto` sidecar tidak dicek | rc tiap transfer dicek: baseline, sha256, arsip, marker, dan tiap unduh-balik verifikasi (T3/T6/T7) |
| Arsip terupload sebelum sidecar | Urutan dibalik: sidecar dulu, arsip, verifikasi, marker `.complete` terakhir (T1b) |
| Tanpa verifikasi integritas remote | Unduh balik arsip+sidecar+marker remote, sha256/`cmp`/`gzip -t` sebelum marker dinyatakan selesai (T5) |

## Desain publisher (`backup-publish.sh`)

Alur sesudah tahap audit94 (baseline+dump `.part` lokal di dalam
`sync.lock`, lalu lock dilepas):

1. **Serialisasi publisher.** `flock -w 900` pada `publish.lock`
   terpisah, dipegang selama seluruh publish (listing → upload →
   verifikasi → marker). Urutan ambil lock: `sync.lock` dilepas dulu,
   baru `publish.lock`; tidak pernah memegang keduanya, jadi tidak ada
   deadlock antar-lock, dan sync tidak terblokir selama upload.
   Berkas lock tidak pernah di-unlink.
2. **Nama unik tahan tabrakan.**
   `mariadb-warganet-YYYYMMDD-HHMMSS-<32 hex = 128-bit /dev/urandom>.sql.gz`
   (timestamp eksplisit `TZ=Asia/Jakarta`), tetap di folder remote
   per tanggal `crypt:YYYY-MM-DD/` agar retensi folder yang ada tidak
   berubah. Rerun dalam detik yang sama mendapat nama beda (T10);
   tabrakan acak 128-bit praktis mustahil. Lokal diterbitkan via `ln`
   (no-clobber atomik, gagal bila tujuan ada). Sidecar:
   `<stem>.baseline.txt`, `<nama>.sha256`; marker: `<nama>.complete`
   (isi nama, sha256 arsip, sha256 baseline, timestamp).
3. **Listing ber-rc.** `rclone mkdir <remote>` rc dicek, lalu
   `rclone lsf <remote>` rc dicek eksplisit. Listing gagal = abort
   sebelum upload apa pun, bukan dianggap folder kosong. Bila salah
   satu dari empat nama tujuan sudah ada di listing = collision,
   abort, nol upload, berkas yang ada tidak disentuh (T4).
4. **Upload sidecar dulu, rc tiap transfer.** Baseline, lalu sha256,
   lalu arsip. Satu saja rc≠0 = abort exit nonzero tanpa marker;
   kegagalan sidecar berarti arsip tidak pernah terupload (T3).
5. **Verifikasi remote sebelum marker.** Arsip remote diunduh balik
   ke berkas verify lokal: sha256 harus sama persis dengan lokal dan
   `gzip -t` lulus; sidecar remote diunduh balik dan `cmp`
   byte-per-byte dengan lokal. Mismatch = abort tanpa marker; arsip
   remote itu orphan tidak sah, tidak dihapus otomatis (T5).
   Biaya unduh balik = ukuran arsip (±264 KB/hari teramati audit94),
   dapat diabaikan.
6. **Marker terakhir.** `<nama>.complete` diupload sesudah verifikasi
   lulus, lalu diunduh balik dan dicocokkan. Hanya arsip ber-marker
   yang sah untuk restore dan perhitungan retensi. Marker gagal =
   backup tidak dinyatakan selesai (T7).
7. **Arsip lama lestari.** Publisher tidak pernah menghapus atau
   menimpa berkas remote mana pun. Orphan tanpa marker (sidecar saja,
   atau arsip gagal verifikasi) dibiarkan dan dilaporkan lewat exit
   nonzero + log; pembersihannya keputusan owner terpisah. Prune
   retensi tidak diubah desain ini dan wajib hanya menghitung arsip
   ber-marker bila kelak disesuaikan.

### Residual atomisitas (jujur)

`lsf` + `copyto` tetap bukan operasi atomik tunggal di sisi remote.
Desain ini meniadakan akibatnya untuk publisher sah: flock
menserialisasi publisher satu host, dan nama 128-bit membuat
publisher lain (host lain, rerun, cron ganda) praktis tidak pernah
memilih nama yang sama, jadi tidak ada yang ditimpa. Sisa celah
teoretis: penulis asing yang sengaja membuat berkas bernama persis
sama di antara `lsf` dan `copyto` bisa tertimpa `copyto` tanpa
`--immutable`. Dukungan `rclone --immutable` pada versi/backend
(`crypt:`) box **belum terverifikasi** — rclone bahkan tidak ada di
VM iso ini — jadi flag itu tidak diasumsikan; bila kelak terverifikasi
di box, tambahkan ke semua `copyto` upload sebagai lapis kedua.
Klaim "atomik" di sini = atomik dari sudut pandang pembaca (arsip
sah muncul utuh bersama marker, tidak pernah parsial/tertimpah),
bukan transaksi remote tunggal.

## Uji iso (lokal VM, mock rclone, remote direktori)

`backup-harness.sh` + `mock-rclone.py` (mkdir/lsf/copyto/cat;
`copyto` mock sengaja **menimpa** tujuan yang ada seperti rclone tanpa
`--immutable`, supaya no-clobber terbukti datang dari desain, bukan
dari mock) + `backup-harness.log`. Hasil **20 PASS / 0 FAIL**, exit 0.
Run pertama 19/1 (pola injeksi T6 ikut mengenai sidecar
`.sql.gz.sha256`); mock diperbaiki memakai match suffix persis, lalu
rerun penuh 20/0 — log yang disimpan adalah rerun itu.

| Uji | Hasil |
|---|---|
| T1 happy nama timestamp aktual WIB + 128-bit, arsip+sidecar+marker remote utuh; T1b urutan sidecar→arsip→marker; T1c arsip lama lestari | PASS |
| T2 listing gagal rc=3 → abort, nol `copyto`, arsip lama lestari | PASS |
| T3a/T3b sidecar baseline/sha256 gagal → arsip tidak terupload, tanpa marker, arsip lama lestari | PASS |
| T4 collision nama sama sudah ada → ditolak sebelum upload, hash berkas ada utuh walau mock bisa menimpa | PASS |
| T5 checksum mismatch (1 byte arsip remote dibalik sesudah upload) → verifikasi unduh-balik gagal, tanpa marker | PASS |
| T6 `copyto` arsip rc=4 dicek → tanpa marker | PASS |
| T7 `copyto` marker rc=4 → tidak dinyatakan selesai | PASS |
| T8 dua publisher paralel lock sama, copyto lambat → terserialisasi (lsf kedua sesudah marker pertama di log), nama unik, keduanya bermarker | PASS |
| T9 restore arsip timestamp aktual T1 (`mariadb-warganet-20261219-064143-0b6f…df6.sql.gz`): `sha256sum -c` sidecar cocok, `gzip -t`, 39 `CREATE TABLE`, `Dump completed`, isi sama persis dump sumber | PASS |
| T10 rerun beruntun → nama unik beda, nol clobber, arsip lama lestari sesudah semua uji | PASS |

Batas bukti jujur: harness membuktikan logika publisher (rc, urutan,
flock, collision, verifikasi, marker) terhadap mock. Ia **tidak**
membuktikan perilaku rclone nyata/backend `crypt:`, dukungan
`--immutable`, mysqldump/baseline SQL nyata, atau restore MariaDB
nyata dari arsip timestamp. Itu baru terbukti sesudah penerapan
berizin + satu run nyata teramati + restore iso dari arsip itu.

## Izin persis yang dibutuhkan (BLOCKED)

Penerapan butuh izin owner persis mengubah skrip standby
`/usr/local/bin/backup-to-drive.sh` di laptopgrt2 (dan salinan kanonis
workspace) menggabungkan desain audit94 (flock sync+dump) + audit95-A
(publisher ini), termasuk: direktori staging lokal + `publish.lock`,
format nama arsip timestamp+acak (retensi folder tanggal tetap),
marker `.complete` sebagai syarat sah, keputusan arsip lokal dan
orphan tanpa marker, serta verifikasi `--immutable` di box sebelum
dipakai. Sync tidak diubah. Urutan aman usulan: `.bak` skrip lama di
luar webroot → pasang → `bash -n` → satu run manual teramati di luar
jendela sync → verifikasi arsip+sidecar+marker di remote → restore
iso dari arsip timestamp itu → baru andalkan cron 04:30 berikutnya.

## Register bagian ini

| Butir | Status |
|---|---|
| Listing gagal fail-closed (rc dicek) | **PASS harness** T2 |
| Serialisasi publisher flock | **PASS harness** T8 |
| Nama unik tahan tabrakan / collision no-clobber | **PASS harness** T4/T10; `--immutable` nyata NOT RUN, belum terverifikasi |
| rc tiap transfer dicek (sidecar/arsip/marker) | **PASS harness** T3/T6/T7 |
| Verifikasi arsip+sidecar remote sebelum marker | **PASS harness** T1/T5 |
| Arsip lama lestari di semua cabang gagal | **PASS harness** T1c–T10b |
| Restore dari arsip timestamp aktual | **PASS harness** T9 (sintetis lokal); restore MariaDB nyata NOT RUN |
| Produksi/sync/cron disentuh | TIDAK — nol SSH, nol perubahan di luar folder bukti ini |
| Penerapan ke laptopgrt2 | **BLOCKED izin owner persis** (di atas) |

Artefak di `audit95-work/`: `backup.md` (berkas ini),
`backup-publish.sh` sha256
`ef2bdeb91e8dfc1a535f88e7c5f9c3819ef28b9724eb2cc31c9258b79035a18a`,
`mock-rclone.py` sha256
`2ac1c3fd968451ee6f20cc9e8e295f43a4646365d9c6792b86f6274654a8d105`,
`backup-harness.sh` sha256
`3fc5973eafb47f546cc89037265939b37e2cea147d93ac2ed6485a139f4c91a3`,
`backup-harness.log` sha256
`dd0579ab3b740897042e3e654b2ef8f0b5c24f74e24c99a6f78fe811d90f909d`.
