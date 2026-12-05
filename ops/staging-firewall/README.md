# SEC-FW — firewall staging warganet (laptopgrt2)

Paket sumber firewall container `warganet-staging`, versi
**v6** (audit 7427573597 prioritas 2; menggantikan v5 di
commit 7c4d3d0).

Isi:
- `staging-firewall.sh` — installer/idempoten + `--check`.
  v6: swap_chain survivor-first + scratch `-TMP` (rantai
  aktif tidak pernah dihapus sebelum pengganti tervalidasi
  dirujuk); check_ok dengan jumlah lompatan eksak +
  presedensi efektif; ACCEPT DB dibatasi `-d 172.21.0.1/32`;
  nama bridge dicatat ke `/etc/staging-fw/bridge`.
- `staging-fw-guard.sh` — guard boot (Before=docker +
  ExecStartPre lewat drop-in). v6: FORWARD v6 DROP dua arah
  di bridge + DROP boot INPUT v4/v6 yang disupersede
  lompatan STAGING-IN/IN6.
- `docker-10-staging-guard.conf` — drop-in systemd docker
  (Requires + After + ExecStartPre; fail-closed terbukti:
  guard exit 1 → docker tidak menyala).
- `fw6-rehearsal.sh` — rehearsal rantai coretan: keadaan
  interupsi berulang yang dibangun tangan (9/9).

Bukti live v6 (5 Des 2026): rehearsal 9/9; probe presedensi
live (duplikat → gagal, racun ACCEPT → gagal, jinak → lulus);
manuver boot-state; fail-closed Docker; reboot literal
owner-run 08:31 — guard rc 0, check rc 0, probe negatif
dalam container (DNS mati, WA tak terhubung).
