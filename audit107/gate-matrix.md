# Matriks 17 gate — diperbarui audit107-C (dari audit106)

Tanggal: 20 Des 2026. Sumber: gate-matrix audit106 + re-audit
audit106 PR #8 `7877197216` (head
`0fc0e06e1dc824fd5a332716dbbfa63828fd6928`, manifest
`ec25a49a…`, 24/24 SHA cocok, 109/0 diterima scoped iso) +
koreksi audit107-C (`gate8-worker.md`). Status keseluruhan
**NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
PASS-iso = terbukti iso scope tertulis; bukan GO, bukan izin
staging apply, bukan bukti target aktual.

Perubahan dari audit106: #6–9 dinyatakan **diterima scoped**
sesuai re-audit (bukan dibuka ulang, bukan rerun omnibus);
#8 dipecah jujur (WG claim / v2 economic / v2 exact receipt
NOT RUN); #14 permission + restore arsip lama diterima sebagai
scope terpisah. Target aktual + cutover tetap pending di semua
gate yang menyentuh staging nyata.

| # | Gate | Status audit107 | Bukti / sisa |
|---|---|---|---|
| 1 | R1 hash tuple | PASS-iso (diterima) | Regresi terarah saja bila kode/role berubah |
| 2 | R2 poisoning watch | PASS-iso (diterima) | Custody principal = #10 |
| 3 | Paritas v2 duplicate-ACK + revoke raw-key | PASS-iso (diterima) | Ulang hanya di provisi aktual |
| 4 | Suite satu kandidat A102 | PASS-iso (diterima) | Jalur terdampak saja yang dijalankan ulang |
| 5 | M1 migrasi state-aware | PASS-iso diterima | Entrypoint mutasi audit107-B PASS-iso 41/0 (render/pin sebelum mutasi, locked-until-both-pass, emergency per billing; entrypoint.md) |
| 6 | Target-version + fresh provisioning | **Diterima scoped iso / target aktual pending** | WG 11.8.9 + v2 10.5.28 composed a105+a106 diterima; identitas aktual TERKONFIRMASI audit107-A: deV2=deV2-db-iso 11.4.14 fp 6dfbfbed…, WG 11.8.9 fp 6c274438…, 74 trigger kedua staging; blocker fallback default prod db_config deV2 bila .env hilang; smoke DDL versi persis 11.4.14 + GO owner wajib |
| 7 | Least-privilege composed | **Diterima scoped iso / cutover aktual pending** | Writer v2 aktual V4–V9, INSERT column-level X10–X13, B1–B3 WG teruji; pool legacy + direct-origin cutover belum, inventaris dependensi pool/client aktual pending |
| 8 | Receipt claims restricted | **WG claim PASS-iso + v2 economic PASS-iso diterima scoped / v2 exact receipt claim NOT RUN** | S4/S5 WG tepat 1 + direct denied; V4–V9 v2 ekonomi/ACK tepat sekali, `receipt_ref=null`; pkg Shopee custody UNKNOWN (fakta owner #10); uji v2 claim exact+direct denied hanya bila receipt route enabled (`gate8-worker.md` §2.4) |
| 9 | Topup WG | **Diterima scoped iso / DDL aktual pending** | Staging `matched_id_pelanggan` masih bigint (preflight 19 Des); DDL aktual wajib pin raw skema termasuk 74 trigger existing WG + preservasi nilai, bukan re-pin membabi buta |
| 10 | Custody g57 | UNKNOWN | Fakta owner sekali (`owner-facts.md` #10): pkg persis, peta rute→provider/account/target, rute receipt Shopee + enabled/dikecualikan, notif access + battery, antrean kini. Tanpa secret/payload |
| 11 | Midtrans callback + checkout OFF | UNKNOWN custody / checkout OFF terbukti segar | WG staging + deV2 checkout OFF 19 Des malam; URL callback + retry dashboard kedua merchant + pemegang custody keys diminta sekali, tanpa keys (#11) |
| 12 | Ingress/drain aktual | BLOCKED | Listen 0.0.0.0 staging, DB 3306 0.0.0.0 laptopgrt2; ingress tunnel/NAT/drain UNKNOWN — ekspor teredaksi + cara hold/drain callback+worker diminta sekali, tanpa token (#12) |
| 13 | Principal/marker/sink/checkpoint aktual | BLOCKED | Model PASS-iso; aktual nol principal kandidat staging |
| 14 | Backup standby | **Permission + restore arsip lama diterima scoped terpisah / publish STOP belum ter-enforce** | Permission aktual PASS + restore iso arsip 18 Des PASS (a105), diterima re-audit a106 sebagai scope terpisah — bukan penerimaan backup baru, bukan bukti writer eksklusif/immutability. STOP = instruksi saja, cron 04:30 publish/purge masih terjadwal; run 20 Des 04:30 TIDAK TERJADI (box mati 04:28–06:13, nol publish/purge, backup-check.md); owner 07:06 biarkan jalan, run 21 Des publish+purge bila box hidup = keputusan sadar owner |
| 15 | Migrasi produksi + DDL/port | BLOCKED | Sesudah staging terbukti + GO terpisah; jendela malam tidak dikejar |
| 16 | Operator/SLA manual_review | BLOCKED ratifikasi | Konfirmasi kesiapan owner+Ridwan SLA ≤24 jam + prosedur resume + konfirmasi hold worker/dispatch OFF, sekali (#16) |
| 17 | Merge/pilot/capture/release | BLOCKED | GO eksplisit sesudah #5–16 satu SHA |

Item lintas gate yang belum tertutup dan tidak boleh hilang:

- **Worker E2E no-send NOT RUN** (claim SQL X6/X7 saja).
  Rekomendasi audit107-C: hold worker/dispatch OFF + resolusi
  operator untuk MVP, menunggu konfirmasi owner #16.3. Bila
  notifikasi otomatis diwajibkan owner, cek claim/finalisasi
  no-send minimal menjadi prasyarat sebelum worker dinyalakan.
- **Merchant/rematch dikecualikan: durabel+terlihat UNKNOWN**
  (a102–a106 tidak membuktikannya; B1–B3 adalah jalur lain).
  Cek sempit wajib sebelum siap-apply (`gate8-worker.md` §4).
- **Entrypoint safety PASS-iso 41/0 + identitas target aktual
  terkonfirmasi** (audit107-A/B). Sisa: smoke DDL/provision/
  hold+release versi persis deV2 11.4.14 + salinan skema aktual
  74 trigger, pin fail-closed fallback prod deV2, hold/drain
  eksternal aktual.

Keluar staging (finite): fakta owner #10–12/16 terkumpul +
identitas target aktual terpin raw + entrypoint safety terbukti
sempit + cek merchant/rematch durabel-terlihat + satu rencana
apply (`staging-apply-plan.md`) → permintaan GO owner eksplisit
atas rencana itu. Tanpa itu nol mutasi staging. Produksi tetap
NO-GO; tidak ada pilot/merge/capture/replay/live charge/dispatch.
