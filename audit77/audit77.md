# Audit77 — Skrip persiapan migrator laptopgrt (opsi 1 owner) siap diperiksa/dijalankan owner; Fase 0 NO-GO 17 Des dicatat, produksi tidak dimutasi

**Tanggal:** 17 Desember 2026. **Status: HOLD preflight, bukan
RELEASE APPROVED.** Jendela Warganet 17 Des 2026 02:00–03:00 WIB
**tidak dibuka** (Fase 0 NO-GO): tidak ada jalur admin sah di
laptopgrt untuk membuat akun migrator least-privilege dan
direktori/cron root (sudo butuh password, root DB ditolak, user
aplikasi tidak punya CREATE USER/GRANT/SUPER), dan re-audit
independen Audit76 belum ada. Cron sync tidak dijeda, tidak ada
mutasi produksi, 918/919/920 lestari, containment ON, checkout
OFF, min=1, B14/CAPTURE false, Tripay deferred, D19/D35.
v2New tertahan sampai Warganet terverifikasi.

Owner memilih **opsi 1**: skrip persiapan dijalankan owner sendiri
sebagai root di laptopgrt, sesudah owner memeriksa isinya. Tanpa
password sudo lewat chat, tanpa user aplikasi overprivileged
sebagai definer, tanpa kunci SSH root baru.

## Skrip

`audit77-persiapan-migrator-laptopgrt.sh` (11.334 byte, SHA256
`2f95b021c34ff839790b5866578b4cfebd7895fd4af2908531f29fa02c38b37f`).
Idempoten, fail-closed, tanpa secret tercetak:

1. Verifikasi persis sebelum mutasi: hostname
   `warganet-AOHAPPY`, MariaDB 10.11.14, DB `warganet`,
   `log_bin=0` (binlog aktif = STOP, jangan tambah SUPER),
   `server_id=1`, trigger=0, tabel kandidat migrasi belum ada
   (sudah ada = STOP, state tak dikenal/parsial).
2. Koneksi admin DB: root via socket; bila gagal, kredensial
   admin diminta interaktif (password tidak ditampilkan, tidak
   disimpan; cnf sementara 600 dihapus sesudahnya).
3. Akun `paylist_migrator_wg`@`localhost` dibuat bila belum ada,
   password acak 32 byte hex dibuat di host, disimpan hanya di
   `/root/.paylist-migrator-wg.cnf` (600 root, tulis atomik).
   Akun sudah ada di host lain, atau ada tanpa berkas cnf, atau
   cnf ada tanpa akun = STOP. Rerun tidak mengganti password.
4. Grant fase DDL persis audit72, satu DB:
   `SELECT, INSERT, CREATE, ALTER, TRIGGER,
   CREATE TEMPORARY TABLES ON warganet.*` — tanpa ALL/SUPER/
   GRANT OPTION/DROP/UPDATE/DELETE/INDEX. Grant runtime definer
   sengaja **tidak** diberikan sekarang (tabel subject belum ada
   sebelum DDL); revoke + grant runtime di dalam jendela sesudah
   DDL+verify PASS sesuai `audit72-grants-warganet.sql`.
5. Direktori root-owned di luar webroot: `/opt/paylist-prod`
   700, `/usr/local/app/app-warganet-backups/audit-jendela` 700,
   `/var/log/paylist-deny.log` 600, tmpfiles `/run/paylist-deny`
   700, logrotate. Cron deny-refresh ditulis **nonaktif** di
   `/opt/paylist-prod/deny-refresh.cron.disabled` (600, menit
   warganet 7/17 ter-komentar), bukan di `/etc/cron.d`;
   pengaktifan hanya Fase 3 sesudah dua generasi deny segar +
   kegagalan sumber fail-closed terbukti. Entri cron deny yang
   sudah ada di laptopgrt hanya diperingatkan, tidak diubah.
6. Verifikasi akhir: `SHOW GRANTS` persis dua baris (USAGE +
   fase DDL; baris ekstra apa pun = STOP, tidak dicabut
   diam-diam), login migrator, smoke read-only (hitung tabel,
   log 918/919/920 `logged` applied_at NULL = 3), negatif DROP
   ditolak server, mode/owner berkas dicetak.
7. Rollback persiapan tertulis di header skrip (DROP USER +
   hapus cnf; direktori backup tidak dihapus tanpa izin per
   item owner). Skrip tidak menjalankan DDL migrasi, tidak
   mengubah berkas aplikasi, tidak mengaktifkan cron.

Catatan akses: berkas password 600 root berarti eksekutor jendela
berikutnya (Muse via SSH user `warganet`) **tidak** bisa membaca
kredensial migrator. Sebelum reschedule, owner perlu memutuskan
siapa menjalankan langkah DDL di jendela: owner sendiri memakai
cnf itu, atau akses berkas diberikan terbatas pada saat jendela.
Skrip ini tidak melonggarkan itu diam-diam.

## Uji

- `bash -n` PASS; `DRY_RUN=1` PASS (rencana tercetak, tanpa
  mutasi, tanpa root). Shellcheck tidak tersedia di VM: NOT RUN.
- Uji logika stub mysql/hostname/id (path dialihkan ke /tmp,
  tanpa DB asli): run pertama PASS (akun dibuat, grant persis,
  login, smoke, negatif DROP, mode 700/600), rerun idempoten
  PASS rc=0 password tidak diganti, grant ekstra SUPER
  terdeteksi STOP rc=1, tabel kandidat sudah ada STOP,
  tidak ada secret di log. Uji stub menemukan dan memperbaiki
  bug exit-code trap cleanup (PASS sempat rc=1).
- Uji terhadap MariaDB asli/klon: **NOT RUN** (tidak ada
  docker/MariaDB di VM Muse); rehearsal grant audit72 klon
  exact-version 105/0 tetap bukti grant-nya. Eksekusi pertama
  yang sesungguhnya adalah oleh owner di laptopgrt.

## Perintah owner di laptopgrt

Salin berkas skrip ke laptopgrt (mis. ke home), periksa isinya,
lalu:

```bash
sha256sum audit77-persiapan-migrator-laptopgrt.sh
# harus: 2f95b021c34ff839790b5866578b4cfebd7895fd4af2908531f29fa02c38b37f
less audit77-persiapan-migrator-laptopgrt.sh
sudo bash audit77-persiapan-migrator-laptopgrt.sh
```

Bila login root DB via socket gagal, skrip meminta user/password
admin DB secara interaktif di terminal itu juga. Output yang
diharapkan berakhir `SELESAI: persiapan migrator PASS. DDL
migrasi BELUM dijalankan.` — kirim output itu (tanpa secret;
skrip tidak mencetaknya) untuk verifikasi. Verifikasi sesudahnya
read-only dari Muse: akun+grant via probe, direktori/mode,
cron deny tetap nonaktif, 918/919/920, containment/checkout.

Sesudah persiapan PASS + re-audit Audit76 + keputusan eksekutor
DDL di atas: reschedule jendela Warganet, lalu v2New sesudah
Warganet terverifikasi. Tanpa merge/pilot/rilis umum/capture/
replay/kirim live/charge.
