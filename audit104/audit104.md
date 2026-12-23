# Audit104 — target-version + least-privilege + checklist gerbang

Tanggal: 19 Des 2026. Bahasa: Indonesia.
Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi, staging live tidak diubah (bagian A
hanya dump skema `--no-data` warganet_staging, nol baris
pelanggan; bagian B/C nol query/mutasi staging/produksi).
Tanpa merge/deploy/pilot/capture/replay/charge/dispatch
outbox. Minta re-audit.

Menjawab re-audit audit103 PR #8 `7868596787` + keputusan
owner `7868621554` (PR #7 `7868598805`/`7868623014`):
pekerjaan bounded yang disetujui owner — rehearsal
disposable versi target, least-privilege finansial,
checklist terkonsolidasi + fakta owner sekali. Bukan fitur
baru, bukan izin staging apply.

## A — target-version (`target-version.md`): 80/0

Rehearsal disposable WG binary host staging persis
**11.8.9** + v2 docker **10.5.28**, skema WG dump skema
staging segar (collation campuran nyata), topup varchar,
keadaan existing/partial A101 → migrasi M1.
Run final `target-version-run6.log` sha256
`970220cc68ef696c33b1a4923c381dda0fd482cfad5f8dccfa59a8dcd068d09b`:
**PASS=80 FAIL=0** (runner 33/0 + harness HTTP 47/0;
postcondition M1 93/0 di dalam angka runner, jangan
dijumlahkan). Cleanup sisa 0.

- Pin digest manifest kandidat `68f0ea0a…` + himpunan path
  persis 28 berkas di `migrate-a104.py`: manifest
  diubah+konsisten internal, manifest kosong, path ekstra
  — semua ditolak sebelum mutasi, hash grants utuh.
- Preflight target dua billing sebelum mutasi pertama
  (versi/server_id/hostname/skema/principal/pola host/CA
  TLS/cipher/fingerprint): WG diarahkan ke server v2 dan
  skema v2 salah — ditolak grants utuh.
- HTTP targeted: R1 mutasi candidates/ledger utuh hash →
  500 park nol efek lalu pulih ACK 200; R2 anchor Shopee
  lewat prosedur, INSERT watch/receipt langsung notify
  ditolak; duplicate ACK idempoten termasuk 4 konkuren,
  tamper 500 bukan ACK palsu; writer receipt claim tepat
  1 baris; settlement tepat sekali + UNKNOWN pulih;
  topup karantina terikat string persis + release tepat
  sekali + tabrakan 08…/8… terpisah; v2 karantina +
  duplikat lestari; invarian 918/919/920 lestari, outbox
  attempts 0 nol dispatch; rollback-park 500 lalu rerun
  M1 pulih ACK 200 ledger tetap 1.
- Riwayat gagal run1–run5 (infra harness) dicatat jujur
  di `target-version.md`; lognya tertinggal di laptopgrt2
  `/root/audit104-work/`, tidak ikut paket ini.
- Residual: jalur fresh A94→A102 tidak diulang di 11.8.9
  (fresh terbukti audit103 10.11.14/10.5.28); login
  definer tidak diprobe terpisah run ini
  (`account_locked=True` + DEFINER jalan via HTTP);
  collation host v2 produksi UNKNOWN; pin target di
  skrip adalah pin iso — staging apply wajib re-pin
  nilai staging persis di bawah GO owner.

## B — least-privilege (`least-privilege.md`): 135/0

Iso Docker WG **11.8.9** + v2 **10.5.28**, skema sintetis
+ delta principal A102 apa adanya. Run final
`least-privilege/run5.log` sha256
`f9b32a1d889d5d39eb41ad6db51202fc9760769a53b389e981344745b980ccbe`:
**PASS=135 FAIL=0**, cleanup sisa 0/0/0. Log iterasi
gagal run1–run4 ikut paket, tidak disembunyikan.

- 5 principal dedicated per billing, host-scoped,
  REQUIRE SSL, tanpa role/global/db-wide/wildcard/GRANT
  OPTION; grant efektif = whitelist persis (notify 29,
  writer 25, worker 5, web 4, definer 17).
- notify hold/alert/read saja: nol tulis
  settlement/ledger/balance/effect/`pelanggan.masa`/
  receipt claim/watch langsung/release mentah (16
  penolakan negatif per billing). writer otoritas
  settlement+enqueue; worker claim saja; web umum baca +
  UPDATE `nama` saja (10 penolakan per billing);
  definer ACCOUNT LOCK, login ditolak, view/proc DEFINER
  tetap jalan. Hold + duplicate ACK lestari kedua
  billing; invarian akhir `1/1/1100/PAID/1`.
- Checker `check_principals.py` menolak 9/9 poison:
  host wildcard, global, db-wide, wildcard tabel
  warisan, shared dua host, nested role, shared role,
  GRANT OPTION, tanpa REQUIRE SSL; kontrol positif sah
  diterima.
- **Blocker jujur:** ini bukti model privilege
  disposable, bukan siap apply. Kode kandidat saat ini
  masih menjalankan matcher/apply di jalur notify;
  pemisahan jalur writer-job nyata + E2E HTTP-nya belum
  dibuktikan di bagian B. Skema sintetis minimal,
  pemetaan query nyata + dependensi pool legacy belum
  diinventaris, checker belum dijalankan read-only ke
  staging nyata, matcher-only columns v2 pada skema
  nyata belum terbukti.
- `schema-iso.sql` (`fc5ac956…`) dan
  `principal-delta.sql` (`b1ec4852…`) hanya ada di
  laptopgrt2 `/root/audit104b-work/` dan tidak ikut
  paket ini; hash-nya tercatat di log run5 dan
  `least-privilege.md`. Harness B tidak bisa dijalankan
  ulang hanya dari paket ini tanpa dua berkas itu.

## C — checklist (`checklist.md`)

Checklist gerbang terkonsolidasi 17 gerbang (nomor
mengikuti gate-matrix audit103) + fakta owner sekali
(g57, Midtrans callback tanpa keys, ingress/NAT tanpa
token, operator/Ridwan+SLA) + backup A100-B scope
terpisah publish STOP. Read-only, tidak menaikkan status
apa pun: gerbang BLOCKED/UNKNOWN tetap demikian sampai
bukti/fakta persisnya ada. Bagian A/B di atas adalah
bukti iso untuk gerbang #6/#7/#8/#9 pada scope
tertulisnya; checklist.md sendiri disusun sebelum hasil
A/B final, jadi status gerbang di dalamnya belum
diperbarui dengan angka 80/0 dan 135/0 — penilaian
perubahan status diserahkan ke re-audit.

## Residual / urutan keluar

Staging apply tetap kondisional: re-audit paket ini +
preflight read-only aktual staging (principal/grant/host/
TLS nyata, checker B di staging) + re-pin target staging
+ pemisahan jalur writer-job terbukti E2E + fakta owner
checklist §2 + GO apply staging eksplisit owner.
Produksi/pilot/merge/capture/release tetap NO-GO/OFF
sampai gerbang terbukti pada satu SHA yang sama + GO
terpisah. Backup A100-B berjalan scope terpisah, publish
STOP, tidak menggerbangi kandidat.
