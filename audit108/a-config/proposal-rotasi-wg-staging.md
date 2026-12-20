# Proposal rotasi kredensial staging WG — GO terpisah, belum dieksekusi

Konteks: re-audit 7878066769 butir 2. Kredensial staging WG sempat tampil
di output internal agent pada probe audit107; scrub log lokal tidak
mencabut paparan. Perlakukan sebagai compromised. **Dokumen ini hanya
proposal: tidak ada rotasi aktual, tidak ada secret diambil/dicetak dalam
penyusunannya, tidak ada rotasi produksi oleh Muse.** Eksekusi butuh GO
owner eksplisit terpisah dan tidak perlu menunggu seluruh MVP.

## Scope persis

- Satu principal: `warganet_stg@172.%`, MariaDB 11.8.9 laptopgrt2,
  skema `warganet_staging` (74 trigger, definer `warganet_stg@172.%`).
- Konsumen yang diketahui: `db_config.php` hardcode container
  `warganet-staging` (file 640 www-data). Inventaris konsumen lain wajib
  dikonfirmasi sebelum GO (cron/worker container yang sama, skrip
  deny-refresh, harness staging) — hanya nama/path, tanpa nilai.
- Di luar scope: `c2_maint_wg`, `paylist_deny_ro`, principal paylist/
  shnet/iqra staging, semua kredensial produksi, kredensial deV2
  (tidak terpapar dalam insiden ini).

## Metode yang diusulkan: rotasi in-place, bukan principal baru

`ALTER USER` password pada principal yang sama, karena 74 trigger
ber-definer `warganet_stg@172.%`: membuat user baru lalu menghapus yang
lama akan memutus definer trigger. In-place menjaga definer, grant, dan
identitas `CURRENT_USER()` tetap sama; yang berubah hanya password.

Urutan eksekusi sesudah GO (di box, secret tidak transit chat/output):

1. Pra-cek nonsecret dengan `allowlist_probe.py` pada config WG:
   field target + `db_password_present` saja. Catat jumlah trigger +
   definer dan fingerprint skema dari audit107 (`6c274438…`) sebagai
   baseline; drift = berhenti.
2. `.bak` `db_config.php` di luar webroot; pastikan hold/fence worker WG
   dipahami (audit107: worker tertahan fence) agar rotasi tidak balapan
   cron tiap menit. Checkout tetap OFF.
3. Skrip di box (file, bukan inline; `set +x`, tanpa history) membuat
   password baru dari CSPRNG box, menyimpannya hanya di file 600 root
   sementara, menjalankan `ALTER USER ... IDENTIFIED BY ...` lewat
   koneksi admin lokal tanpa mencetak nilai ke stdout/log, lalu menulis
   `db_config.php` baru secara atomik (mode 640 www-data dipertahankan).
   Nilai lama hanya ditahan skrip yang sama di memori/file 600 sementara
   untuk uji penolakan langkah 5.
4. Reload/restart hanya container `warganet-staging` bila perlu agar
   config baru terbaca; container staging lain tidak disentuh.
5. Verifikasi, semua output nonsecret:
   - auth baru: `SELECT DATABASE(), CURRENT_USER(), VERSION()` =
     `warganet_staging` / `warganet_stg@172.%` / 11.8.9;
   - auth lama ditolak (uji oleh skrip di box, output hanya boolean
     `old_auth_denied=true`);
   - trigger tetap 74 dengan definer sama, fingerprint skema tidak
     berubah;
   - smoke aplikasi staging (halaman login render, checkout OFF tetap),
     worker/fence state tidak berubah dari sebelum rotasi;
   - log aplikasi/container tidak memuat secret (cek pola oleh skrip di
     box, output hanya hitungan kecocokan, bukan baris log).
6. Hapus file password sementara (shred) sesudah verifikasi; catat
   waktu, operator, dan hasil boolean di laporan. Rollback bila auth
   baru gagal sebelum `ALTER USER` berhasil: pulihkan `db_config.php`
   dari `.bak`. Bila `ALTER USER` sudah berhasil tetapi aplikasi gagal,
   rollback bukan mengembalikan password lama yang compromised —
   perbaiki config ke password baru di bawah hold, atau rotasi ulang.

## Cek reuse/custody (read-only, tanpa mengungkap secret)

- Skrip di box mencari nilai lama persis hanya di path config yang
  diinventaris, mengeluarkan path + hitungan saja (tanpa konteks baris),
  untuk memastikan tidak ada salinan lain yang tertinggal sesudah rotasi.
- Perbandingan lintas box (apakah nilai yang sama dipakai di tempat lain)
  tidak dilakukan dengan memindahkan secret/hash; owner menyatakan dari
  catatan custody-nya apakah kredensial ini pernah dipakai ulang. Bila
  ya, tiap pemakaian lain butuh rotasi scope-nya sendiri.
- Custody paparan: output internal agent audit107 + log lokal yang sudah
  di-scrub; retensi transkrip di luar kendali rotasi ini — alasan
  memperlakukannya compromised, bukan menunggu bukti penyalahgunaan.

## Pencegahan berulang

- Probe config berikutnya wajib allowlist-output
  (`candidate/allowlist_probe.py` + negative test sintetis di harness),
  bukan dump + regex-redaction. Dump config mentah dilarang.
- Kredensial hardcode di `db_config.php` WG adalah residual terpisah:
  memindahkannya ke `.env` wajib fail-closed seperti kandidat deV2
  adalah pekerjaan lanjutan ber-GO sendiri, bukan diselipkan ke rotasi.

## Yang diminta dari owner

Satu GO eksplisit untuk scope di atas (atau koreksi scope), termasuk
konfirmasi inventaris konsumen dan pernyataan reuse. Tanpa GO itu,
tidak ada yang dirotasi.
