# Firewall isolasi staging (SEC-FW)

Mekanisme firewall untuk container `warganet-staging` di laptopgrt2,
menjawab audit 7398540007:

- `staging-firewall.sh` — satu-satunya pemilik kebijakan. Membangun
  rantai khusus `STAGING-FW` (IPv4) dan `STAGING-FW6` (IPv6);
  `DOCKER-USER` hanya menerima satu aturan lompat ke `STAGING-FW`.
  Penggantian bersifat atomik: rantai baru dibangun lengkap, lalu
  lompatan dialihkan dengan satu penggantian aturan dan rantai lama
  diganti nama + dibuang — tidak ada jendela tanpa kebijakan, dan
  kegagalan di tengah meninggalkan rantai lama tetap berlaku.
  Mode `--check` memverifikasi lompatan + isi rantai dan memasang
  ulang hanya bila menyimpang. Sesudah pemasangan, entri conntrack
  jaringan staging (172.21.0.0/16) dibuang agar sesi egress lama
  tidak lestari lewat aturan ESTABLISHED.
- `staging-egress.service` — memasang firewall saat boot.
- `staging-firewall-check.service` + `.timer` — self-heal tiap
  menit (menutup kemungkinan DOCKER-USER terbilas restart Docker).

Kebijakan: ingress TCP/80 ke container hanya dari sumber tepercaya
(localhost, jaringan staging, LAN rumah, LAN Garut, LAN warganet,
CGNAT Tailscale) yang di-RETURN ke rantai pemanggil; lalu lintas
balik ESTABLISHED diterima; seluruh egress lain dari jaringan
staging di-DROP; koneksi NEW lain ke container di-DROP. IPv6:
seluruh forwarding di bridge staging di-DROP (container tidak
memiliki alamat IPv6 global).
