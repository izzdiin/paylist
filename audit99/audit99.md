# Audit99 — Kompatibilitas topup FAIL, backup standby BLOCK, D2 read-only

Atas re-audit audit98 PR #8 7860974714 / PR #7 7860976820 dan
keputusan owner PR #8 7860995783 / PR #7 7860997428
(D-A98-1 s.d. D-A98-4). Head evidence audit98
`84f75c79962ac807dcd71a1dde04a0c04407a8ee` terverifikasi remote
sebelum paket ini; nol komentar audit99 di PR #8/#7 sebelum
posting ini. Status keseluruhan **NO-GO / RELEASE HOLD,
release OFF**. Produksi tidak dimutasi: uji iso staging
network-none + probe read-only saja. Tanpa merge/pilot/deploy/
provisi/DDL/capture/replay/charge/kirim live, tanpa filter/
disable topup produksi, dua kandidat topup outstanding tidak
disentuh.

## A — Kompatibilitas topup existing: FAIL 17/4 (detail `topup.md`)

Fixture sintetis iso MariaDB 10.11.14, fungsi kandidat asli
audit87-integrated, seed cermin agregat audit98 (12 topup PAID
berkode, 2 UNPAID berkode, tabrakan nominal topup/pelanggan).
Harness `audit99-harness.php`, runner `audit99-run.sh`, log
final `audit99-run7.log` **PASS=17 FAIL=4**; run1–6 kegagalan
setup harness dipertahankan, bukan bukti kandidat.

- PASS: eksklusi topup terbukti tidak ada di runtime kandidat
  (matcher buta layanan); tabrakan nominal = ambiguous
  candidates=2 durable; tepat nol kredit di semua jalur
  otomatis/duplikat/apply langsung/manual tanpa otoritas —
  saldo mitra tetap, efek ledger/outbox 0/0/0/0, tanpa kredit
  ganda/salah sasaran.
- FAIL B1/B2/B4/D3 satu akar: karantina terikat topup tidak
  pernah durable. `paylist_log.matched_id_pelanggan` bigint(20)
  memotong nol depan no_hp mitra (`089900000001` →
  `89900000001`), perbandingan persis first-delivery guard
  gagal → `durable=false` → notify 500 park/retry macet, dan
  apply atas ikatan ditolak pasangan tidak persis. Jalur kredit
  topup kandidat — termasuk pelepasan manual berbukti — tidak
  dapat mencapai cabang apply topup untuk no_hp format `08…`.
  Uang aman, settlement topup lewat kandidat mustahil.
- Kredit topup tepat sekali NOT RUN; eligibility
  merchant/account UNKNOWN; format no_hp mitra aktual dan tipe
  kolom produksi UNKNOWN (tidak dibaca).
- Usulan minimum (keputusan owner/auditor, belum dipatch):
  ubah `matched_id_pelanggan` menjadi varchar pada DDL
  bentuk-staging + migrasi nilai, atau normalisasi identitas
  target kanonis di kolom string — jangan melonggarkan
  perbandingan persis karantina/apply. Regression harness ini
  B1/B2/B4/D3 hijau + composed kredit topup tepat sekali.

## B — Backup standby terbatas: BLOCK prasyarat (detail `backup.md`)

Probe read-only laptopgrt2 19 Des 11:44 WIB, tidak berubah dari
audit98. Prasyarat D-A98-2 tidak terpenuhi: backend crypt
Drive tanpa immutability/object-lock terekspos dan eksklusivitas
penulis lintas host/akun tidak terbukti; dump aktual streaming
nama tetap tanpa flock/baseline/marker (gagal lagi 19 Des
04:30, parsial 10.346 byte lestari); permission dump/log 644
dan stage privat belum ada; validator/publisher/baseline
kandidat audit96 belum terpasang, retensi purge tanpa validasi
marker. **Nol mutasi standby**: publish teramati, validasi
remote kandidat baru, restore iso kandidat baru NOT RUN; arsip
07–19 Des lestari. Restore point terverifikasi terakhir tetap
backup lokal audit93 (±14 jam isi snapshot saat probe, satu
host); RPO off-host terverifikasi tidak ada.

## C — D2 read-only lanjutan (detail `d2.md`)

Inventaris 19 Des ±11:44 WIB: listen laptopgrt ditegaskan
segar, selebihnya bukti audit98 pagi berlabel waktu (cek segar
stbjkt/laptopgrt2 NOT RUN). Tidak ada pembatasan sumber
firewall host port billing/DB, tunnel mode token, grant prod
lebar `%` tanpa SSL/grant kolom/trigger, nol baris marker
existing, kolom log prod belum lengkap, checkout OFF hanya
staging dan legacy produksi hidup (D-A98-4 tidak dimatikan),
semantik trigger + sintaks grant lulus iso MariaDB 10.5.28
sempit. UNKNOWN/BLOCKED: ingress dashboard tunnel + NAT
router, custody g57 + pemetaan rute 4 vs 3 + retry/ACK,
custody dashboard Midtrans, drain/hold eksternal, provisi
principal/writer/sink/checkpoint, composed E2E 10.5 NOT RUN,
operator/SLA manual review, GO owner.

Catatan rekonsiliasi: `d2.md` §5 menulis fixture topup
"NOT RUN di jalur C" — itu keadaan jalur inventaris saat
ditulis; hasil fixture jalur A di `topup.md` di atas
menggantikannya: kompatibilitas topup **FAIL/BLOCKED** oleh
cacat identitas target bigint, bukan lagi UNKNOWN.

Status keseluruhan NO-GO / RELEASE HOLD, release OFF,
produksi tidak dimutasi. Minta re-audit.
