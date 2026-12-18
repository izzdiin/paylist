# Audit94-C — backup flock staging (rekomendasi, belum diterapkan)

Tanggal: 19 Des 2026 00:24 WIB.
Status: **PASS harness iso lokal 7/0 untuk desain flock bersama;
rekomendasi siap, penerapan ke skrip standby BLOCKED izin owner persis.**
Tidak ada skrip standby/produksi yang diubah, tidak ada SSH ke
laptopgrt2/laptopgrt, tidak ada cron disentuh. Bagian ini bukan GO,
bukan izin jendela/merge/release/deploy/pilot; keseluruhan tetap
NO-GO/HOLD, RELEASE HOLD.

## Masalah (dari audit93, terverifikasi ulang dari salinan kanonis)

- Cron backup `30 4 * * *` `/usr/local/bin/backup-to-drive.sh` bertabrakan
  persis dengan sync `*/30 * * * *` `/usr/local/bin/sync-from-laptopgrt.sh`
  (berkas `cron-laptopgrt2-backup` / `cron-laptopgrt2-sync` di
  `~/workspace/laptopgrt2-backup/`).
- Sync memegang `flock -n` pada `/var/tmp/sync/sync.lock` (fd 9) selama
  seluruh run, termasuk `DROP DATABASE` + restore DB standby `warganet`.
- Backup menjalankan `mysqldump --single-transaction -u root warganet |
  gzip | rclone rcat crypt:$TODAY/mariadb-warganet.sql.gz` **tanpa flock**:
  dump 04:30 bisa membaca standby di tengah DROP/restore (torn dump);
  `--single-transaction` tidak melindungi dari DROP database.
- Nama arsip hanya per tanggal: rerun hari yang sama **menimpa** arsip
  sebelumnya di remote (clobber), tanpa timestamp, tanpa baseline/sha256
  pendamping.
- Hash salinan kanonis saat audit ini (tidak diubah):
  `backup-to-drive.sh` sha256
  `296cc94bb003067fd659d6da102dc67223c43e117575b5364794ab378dcdc26c`,
  `sync-from-laptopgrt.sh` sha256
  `c000b0a8450615daaf168d9a068578268735f009b39c371530df2524c607db2b`.

## Rekomendasi desain

1. **Flock yang sama, backup menunggu.** Backup membuka berkas lock yang
   persis sama (`/var/tmp/sync/sync.lock`, fd 9) dengan
   `flock -w 900` (menunggu maks 15 menit; sync teramati ±57 detik).
   Timeout = gagal keras + log, bukan dump torn, bukan skip diam-diam.
   Berkas lock tidak pernah di-unlink (menghindari race inode).
2. **Lock hanya selama baseline+dump lokal.** Di dalam lock: baseline
   agregat (tanpa teks pelanggan) sebelum dump, `mysqldump
   --single-transaction --quick --routines --triggers --events` ke
   berkas `.part` lokal (direktori 700 di luar webroot, bukan `/tmp`),
   verifikasi `PIPESTATUS`, `gzip -t`, penanda `Dump completed`,
   `CREATE TABLE` ≥30, baseline ulang sesudah dump dan bandingkan
   (beda = fail, `.part` dibersihkan, nol terbit), sha256. Upload
   rclone dan langkah backup lain di **luar** lock, jadi sync tidak
   terblokir selama upload. Dump lokal teramati ±2 detik (audit93),
   jadi jendela blokir sync sangat pendek.
3. **Arsip timestamp no-clobber.** Nama
   `mariadb-warganet-YYYYMMDD-HHMMSS.sql.gz` (WIB) tetap di folder
   `crypt:YYYY-MM-DD/` agar retensi 14 hari yang ada tidak berubah.
   Terbit lokal atomik via `ln .part arsip` (gagal bila tujuan sudah
   ada, tanpa race `mv -n`); sidecar `.baseline.txt` + `.sha256`
   diterbitkan sebelum arsip (arsip = penanda commit). Sebelum upload,
   cek keberadaan nama yang sama di remote (`rclone lsf`) — sudah ada =
   gagal, tidak menimpa; rerun sah mendapat timestamp baru. Dukungan
   flag `rclone --immutable` di versi box **belum diverifikasi**, jangan
   dijadikan satu-satunya penjaga.
4. **Sync tidak diubah.** Sync tetap `flock -n`: bila backup kebetulan
   menang balapan 04:30, sync melewati satu siklus (standby basi
   tambahan 30 menit, backup konsisten dari snapshot sync 04:00);
   bila sync menang, backup menunggu lalu men-dump snapshot segar
   04:30. Keduanya konsisten; tidak ada torn di cabang mana pun.
   Menggeser cron backup (mis. 04:40) boleh sebagai sabuk tambahan
   agar snapshot cenderung sesegar mungkin, tetapi **bukan pengganti**
   flock — sync yang molor tetap bisa bertabrakan.
5. **Fail-closed di semua cabang:** dump/gzip/verifikasi/baseline-beda/
   no-clobber/timeout → exit nonzero + log, nol arsip parsial terbit,
   arsip lama tidak disentuh. Arsip lokal sesudah upload terverifikasi:
   simpan atau prune lokal adalah keputusan owner terpisah (ukuran
   teramati ±264 KB/hari); rekomendasi ini tidak menghapus apa pun.

### Cuplikan usulan (staging, BELUM diterapkan ke standby)

```bash
# Pengganti langkah 1 backup-to-drive.sh — usulan audit94-C.
SYNC_LOCK=/var/tmp/sync/sync.lock
STAGE_DIR=/root/backup-staging            # 700, luar webroot, bukan /tmp
mkdir -p /var/tmp/sync "$STAGE_DIR"; chmod 700 "$STAGE_DIR"
TS=$(date +%Y%m%d-%H%M%S)
NAME="mariadb-warganet-$TS.sql.gz"
PART="$STAGE_DIR/.$NAME.part.$$"; ARC="$STAGE_DIR/$NAME"
BASE="$STAGE_DIR/mariadb-warganet-$TS.baseline.txt"

exec 9>"$SYNC_LOCK"
flock -w 900 9 || fail "flock sync timeout 900 dtk, backup dibatalkan"
# baseline agregat + dump + baseline ulang: SEMUA di dalam lock
mysql -u root -N warganet < baseline-agregat.sql > "$BASE.part" \
  || fail "baseline gagal"
mysqldump --single-transaction --quick --routines --triggers --events \
    -u root warganet 2>>"$LOG" | gzip > "$PART"
st=("${PIPESTATUS[@]}")
[ "${st[0]}" -eq 0 ] && [ "${st[1]}" -eq 0 ] \
  || { rm -f "$PART" "$BASE.part"; fail "mysqldump/gzip exit ${st[*]}"; }
gzip -t "$PART" && zgrep -q "Dump completed" "$PART" \
  && [ "$(zgrep -c '^CREATE TABLE' "$PART")" -ge 30 ] \
  || { rm -f "$PART" "$BASE.part"; fail "verifikasi dump gagal"; }
mysql -u root -N warganet < baseline-agregat.sql > "$BASE.after" \
  && cmp -s "$BASE.part" "$BASE.after" \
  || { rm -f "$PART" "$BASE.part" "$BASE.after"; fail "baseline berubah selama dump"; }
rm -f "$BASE.after"
sha256sum "$PART" | sed "s|$PART|$NAME|" > "$ARC.sha256.part"
ln "$BASE.part" "$BASE" && ln "$ARC.sha256.part" "$ARC.sha256" \
  && ln "$PART" "$ARC" \
  || fail "no-clobber: arsip $NAME sudah ada, tidak ditimpa"
rm -f "$PART" "$BASE.part" "$ARC.sha256.part"
flock -u 9; exec 9>&-
# upload DI LUAR lock, no-clobber remote
[ -z "$(rclone lsf "$REMOTE$TODAY/$NAME" 2>>"$LOG")" ] \
  || fail "remote $TODAY/$NAME sudah ada, tidak ditimpa"
rclone copyto "$ARC" "$REMOTE$TODAY/$NAME" 2>>"$LOG" \
  || fail "upload $NAME gagal (arsip lokal utuh di $ARC)"
rclone copyto "$BASE" "$REMOTE$TODAY/$(basename "$BASE")" 2>>"$LOG"
rclone copyto "$ARC.sha256" "$REMOTE$TODAY/$NAME.sha256" 2>>"$LOG"
log "$NAME OK (flock bersama, baseline+dump dalam lock)"
```

Catatan cuplikan: `baseline-agregat.sql` = query agregat saja (jumlah
tabel, total/max `paylist_log`, hitungan payment/pemasukan/pelanggan,
kohort49, status 918/919/920) tanpa teks notifikasi/data pelanggan —
isi persisnya mengikuti invarian audit93 dan perlu persetujuan owner
sebelum dipasang. Langkah backup lain (mongo/billing/hermes/dll.) dan
prune retensi tidak diubah desain ini; arsip non-MariaDB masih
clobber-per-tanggal, di luar cakupan butir ini.

## Uji iso (lokal VM, bukan standby)

Harness `backup-flock-harness.sh` (sha256
`b0f6d79022d67e7b12dfb5cd7936eca5f2b9ea34feabafcc83baedf5e446b48e`),
log `backup-flock-harness.log` (sha256
`423c898e7d7505caa335f0066fb0b3a93709125c2fc4963fff38d493e7fdd99d`).
Model: DB standby = berkas state di `mktemp`, sync menimpa bertahap
(tahap torn 2 detik), backup = pola usulan di atas. Hasil **7 PASS /
0 FAIL**, exit 0:

| Uji | Hasil |
|---|---|
| T1 sync berjalan → backup menunggu flock, baseline+dump membaca state akhir sync | PASS, nol jejak torn di arsip (T1b) |
| T2 backup pegang lock → sync `flock -n` skip, DB utuh | PASS |
| T3 arsip timestamp sama kedua → no-clobber ditolak, hash arsip pertama utuh | PASS |
| T4 dump gagal → fail-closed, nol arsip terbit, nol `.part` sisa | PASS |
| T5 lock lepas sebelum upload → sync jalan selama upload backup | PASS |
| T6 `flock -w` timeout → gagal keras, bukan dump torn | PASS |

Batas bukti jujur: harness membuktikan **urutan lock/no-clobber/
fail-closed** pada model berkas lokal; ia tidak membuktikan perilaku
mysqldump/rclone nyata, baseline SQL, atau dukungan `--immutable` di
box. Itu baru terbukti sesudah penerapan berizin + satu run backup
nyata teramati (log + arsip timestamp + restore iso dari arsip itu).

## Izin persis yang dibutuhkan (BLOCKED)

Penerapan butuh izin owner persis untuk mengubah skrip standby
`/usr/local/bin/backup-to-drive.sh` di laptopgrt2 (dan salinan kanonis
workspace) sesuai desain di atas, termasuk: direktori staging lokal
baru, berkas `baseline-agregat.sql`, nama arsip timestamp (format
remote berubah, retensi folder tanggal tetap), dan keputusan arsip
lokal sesudah upload. Urutan aman yang diusulkan: `.bak` skrip lama di
luar webroot → pasang → `bash -n` → satu run manual teramati di luar
jendela sync → verifikasi arsip+sidecar di remote → restore iso dari
arsip timestamp itu → baru andalkan cron 04:30 berikutnya. Menggeser
cron ke 04:40 opsional, izin terpisah, bukan pengganti flock.

## Register bagian ini

| Butir | Status |
|---|---|
| Tabrakan cron 04:30 vs sync */30 | Terkonfirmasi ulang dari salinan kanonis, belum diperbaiki |
| Desain flock sama sync+backup | **PASS harness iso 7/0** (T1–T6), rekomendasi tertulis |
| Arsip timestamp no-clobber | **PASS harness** T3 lokal; remote = cek `lsf` dalam usulan, NOT RUN nyata |
| Baseline+dump dalam lock | **PASS harness** T1/T5 urutan lock; baseline SQL nyata NOT RUN |
| Skrip standby/produksi diubah | TIDAK — hash kanonis tercatat, nol SSH, nol cron disentuh |
| Penerapan ke laptopgrt2 | **BLOCKED izin owner persis** (di atas) |
| Run backup nyata + restore iso dari arsip timestamp | NOT RUN, sesudah penerapan berizin |

Artefak: `audit94-work/backup-flock.md` (berkas ini),
`backup-flock-harness.sh`, `backup-flock-harness.log`.
