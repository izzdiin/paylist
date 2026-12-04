# Firewall isolasi staging (SEC-FW)

Mekanisme firewall untuk container `warganet-staging` di laptopgrt2,
menjawab audit 7398540007:

- `staging-firewall.sh` — satu-satunya pemilik kebijakan. Membangun
  rantai khusus `STAGING-FW` (IPv4) dan `STAGING-FW6` (IPv6);
  `DOCKER-USER` hanya menerima satu aturan lompat ke `STAGING-FW`.
  Penggantian bersifat atomik: rantai baru dibangun lengkap, lompatan
  baru dipasang, lompatan lama dihapus, lalu rantai diganti nama —
  tidak ada jendela tanpa kebijakan, dan kegagalan di tengah
  meninggalkan rantai lama tetap berlaku.
  Mode `--check` memverifikasi lompatan + isi rantai dan memasang
  ulang hanya bila menyimpang. Sesudah pemasangan, entri conntrack
  jaringan staging (172.21.0.0/16) dibuang agar sesi egress lama
  tidak lestari lewat aturan ESTABLISHED.
  v3 (4 Des 2026): pemasangan boot dan `--check` diserialkan `flock` —
  v2 terbukti cacat saat reboot karena keduanya berjalan bersamaan
  tanpa kunci (lompatan ganda, `--check` tak konvergen). Lompatan
  dikelola deklaratif tepat-satu tanpa aritmetika posisi; verifikasi
  akhir berjalan di bawah kunci yang sama, menyimpang = gagal teriak
  (rc 2). Bukti reboot kedua (boot 13:06:01): `--check` rc 0 langsung,
  lompatan 1, rantai 10 aturan, container naik sendiri, HTTP 302.
  v4 (4 Des 2026, audit 7409631844): (1) jalur pemulihan crash
  memakai ADOPSI — uji injeksi atas v3 membuktikan perbaikan
  kematian-di-tengah-swap melewati keadaan 0 lompatan (cacat P3b);
  v4 tidak pernah menghapus lompatan yang sedang menegakkan
  kebijakan (rehearsal 5/5 + bukti rantai nyata, minimum lompatan
  terukur 1 selama perbaikan). (2) Guard boot: DROP FORWARD untuk
  subnet staging tepat sesudah lompatan DOCKER-USER, dipasang unit
  `staging-fw-guard.service` (Before=docker.service) — menutup
  jendela boot. (3) Rantai `STAGING-IN` di INPUT: koneksi baru dari
  subnet staging ke host hanya boleh tcp/3306. (4) Self-heal 15
  detik. Container juga direcreate dengan `--dns 172.21.0.1`
  (resolusi nama eksternal gagal tertutup; pin ExtraHosts tetap
  bekerja). Bukti reboot v4 (boot 19:46:04): guard terpasang
  19:46:23 sebelum Docker, `--check` rc 0 langsung, semua lompatan
  tepat satu, HTTP 302.
- `staging-egress.service` — memasang firewall saat boot.
- `staging-fw-guard.service` + `staging-fw-guard.sh` — guard boot
  (kehadiran DROP subnet sebelum Docker menyala).
- `staging-firewall-check.service` + `.timer` — self-heal tiap
  15 detik (menutup kemungkinan DOCKER-USER terbilas restart Docker).

Kebijakan: ingress TCP/80 ke container hanya dari sumber tepercaya
(localhost, jaringan staging, LAN rumah, LAN Garut, LAN warganet,
CGNAT Tailscale) yang di-RETURN ke rantai pemanggil; lalu lintas
balik ESTABLISHED diterima; seluruh egress lain dari jaringan
staging di-DROP; koneksi NEW lain ke container di-DROP. IPv6:
seluruh forwarding di bridge staging di-DROP (container tidak
memiliki alamat IPv6 global).

v5 (audit 7416938417): semua operasi bangun tercek + rantai divalidasi persis kanonis sebelum dirujuk lompatan; jalur pemulihan NEW basi membangun pengganti tervalidasi di nama OLD (tidak pernah menunjuk rantai kosong); check_ok memeriksa presedensi lompatan (pertama di DOCKER-USER/INPUT v4/INPUT v6, FW6 sebelum ACCEPT/RETURN, hanya lompatan DOCKER-USER sebelum guard); ensure_guard sisip-dulu-baru-buang; guard v5 tercek + verifikasi presedensi + exit nonzero; Docker menjadi fail-closed lewat drop-in `docker-10-staging-guard.conf` (Requires + ExecStartPre — terbukti: guard gagal => docker tidak start); rantai STAGING-IN6 menjatuhkan lalu lintas bridge->host v6. Rehearsal fungsi produksi + injeksi kegagalan: 14/14.
