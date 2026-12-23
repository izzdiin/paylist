# Audit106 — staging-readiness terbatas (iso + preflight read-only)

Tanggal: 19 Des 2026. Bahasa: Indonesia.
Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Menjawab re-audit audit105 PR #8 `7870653984` / PR #7
`7870657193`: satu paket terbatas 5 item, bukan audit luas.
Kode aplikasi A102 + bukti #1–5 diterima tidak dibuka ulang;
hanya jalur terdampak yang dijalankan ulang.
Produksi tidak dimutasi, staging live tidak diubah (hanya
probe read-only + dump skema `--no-data` seperti audit105),
disposable iso laptopgrt2 saja. Tanpa merge/pilot/capture/
replay/charge/dispatch. Staging apply TIDAK dilakukan —
menunggu GO eksplisit owner atas rencana di
`staged-apply-plan.md`.

## Hasil persis

Run final `run3.log` sha256 `ada9b868…`:
**PASS=109 FAIL=0 (runner 39/0 + harness HTTP 70/0)**. Riwayat iterasi jujur ikut paket: run0 ukur
fingerprint, run1 100/9 (release v2 salah tree dialek +
pin provisioned belum terisi + hitung locked), run2 106/3
(writer v2 belum SELECT `poin_status` — temuan nyata jalur
v2, diperbaiki grant baca saja), run3 final.
Cleanup container/network/datadir/secret iso sisa 0
terverifikasi runner.

## Item 1 — writer v2 aktual

- V4: release CLI executor tree dialek v2
  (`bayarQR/containment_release.php`, operator uid1000,
  writer restricted `a106_writer_v2` REQUIRE SSL):
  proforma PAID, ledger `pemasukan` tepat 1, poin 7→17,
  masa 5→35, `applied_at` terisi. Temuan run2: writer v2
  kekurangan SELECT `poin_status` (poin gagal diam-diam
  sesudah settlement) — ditambah grant SELECT saja di
  provision+checker, terbukti hijau run3.
- V5 duplikat sesudah release ACK 200 matched nol kredit
  kedua; V6 retry tuple identik idempoten.
- V7–V9 UNKNOWN v2: `applied=null`, ekonomi tepat sekali,
  duplikat ACK matched, retry nol efek kedua.
- Cabang matcher terjangkau: B1 pencairan/disbursement
  tertahan bukan settlement; B2 spent nominal lunas dedupe
  baru hold nol kredit kedua; B3 legacy-pause hold
  ambiguous tak terikat. Spent/disbursement/legacy-pause
  + topup/pelanggan/Shopee/EXPIRED/tombstone/generasi
  audit105 tetap hijau.
- Merchant v2/rematch: tidak diaktifkan MVP (rematch =
  operator CLI di luar kandidat; registry merchant hanya
  SELECT writer) — event tak terikat park durabel +
  resolusi operator, bukan 500 diklaim lulus.
- Worker: claim/finalisasi SQL principal X6/X7 tetap;
  `effect_worker.php` aktual butuh fence supervisor +
  adapter kirim WA/email/MikroTik — E2E no-send belum
  dijalankan, residual jujur (dispatch tetap nol).
  Route/antrean lama lestari (tidak disentuh).

## Item 2 — pin kandidat di entrypoint mutasi

- `provision-a106.py` memverifikasi manifest kandidat
  SEBELUM koneksi/mutasi: digest berkas
  `hashes-final.txt` terpin `68f0ea0a…`, tepat 28 entri,
  setiap hash berkas cocok, path tidak keluar dir.
  Terbukti runner: delta tamper ditolak, manifest
  self-consistent pengganti ditolak digest pin, berkas
  hilang ditolak — direct invocation tanpa runner.
- Delta ter-render terpin per billing (WG `d99e7b08…`,
  v2 `eb4ba613…`) dicek sebelum delta dijalankan.
- Fingerprint diperluas literal: kolom + default +
  generated expression, CHECK clause, FK update/delete
  rule, trigger definer + body literal (tanpa normalisasi
  whitespace), rutin definer/security/body literal, view
  definer/security/definisi literal. Pin fresh WG
  `5f7b28b0…` / provisioned `dfb048ae…`; v2 fresh
  `95c5eadf…` / provisioned `5e02ad66…` (fixture iso:
  skema staging schema-only + DDL topup/qris + trigger
  marker). Baseline pra-DDL aktual staging: lihat
  `preflight-staging.md` (matched_id_pelanggan masih
  bigint, nol rutin/view kandidat) — re-pin staging
  persis wajib di bawah GO, tanpa re-pin diam-diam.
- Kedua billing + TLS identity + skema + grant akun
  kandidat dicek sebelum mutasi pertama (audit105 lestari).

## Item 3 — state existing/park/redaksi

- Existing: grant efektif + `account_locked` + REQUIRE
  SSL 6 principal diverifikasi persis SEBELUM re-enable;
  grant ekstra terbukti ditolak, pulih sesudah dicabut;
  state parsial/campuran BLOCK. Rerun exact tanpa reset
  password/unlock membabi buta (log runner).
- Park: error REVOKE tak terduga tidak ditelan (hanya
  1141/1147 grant-absen ditoleransi), state efektif
  kedua endpoint diverifikasi sesudah park; duplikat
  HTTP saat park bukan ACK palsu, rerun pulih ACK 200.
- Interupsi: principal hilang + drift fingerprint →
  provision BLOCK, `--mode recover-park` containment
  tetap jalan (kunci semua principal + park notify,
  terverifikasi 6/6 WG terkunci) — fingerprint parsial
  tidak menghalangi containment. Hold eksternal aktual
  tetap kewajiban operator (assertion gate-held bukan
  bukti drain — lihat preflight).
- Redaksi: `DB.run` meredaksi `IDENTIFIED BY '…'`,
  `password=…`, dan nilai env PW/SECRET/TOKEN sebelum
  log; uji sintetis runner hijau. Nol kredensial di repo.

## Item 4 — INSERT notify column-level

- INSERT log hanya kolom payload aktual notify.php:
  device, source_pkg, amount, raw_title, raw_text,
  notif_time, dedupe_key, match_status, payload_json
  (+ ODKU `id=id` via UPDATE id). Tanpa applied_at,
  matched_*, id, receipt_ref, spent/rematch.
- INSERT alert hanya log_id, wa_number, message; tanpa
  status/sent_at/claimed_at/claim_token.
- X10/X12 fabrikasi INSERT applied/ikatan/id/receipt/
  alert-sent ditolak privilege kedua billing; X11 payload
  sah + ODKU + alert lahir belum terkirim tetap jalan
  (hold durabel lestari); X13 match_status fabrikasi
  tanpa applied/ikatan bukan ACK matched terminal.
- Host `172.%`: di iso terikat network 172.39.0.0/16
  (klien iso saja). Allowlist host aktual staging =
  fakta owner/preflight (pool staging `172.%`/`172.17.0.%`
  tanpa SSL — lihat preflight), revoke legacy bersama
  tidak dilakukan. Checker scope principal dedicated;
  dependensi pool legacy + direct-origin = gerbang
  cutover, bukan refactor billing.

## Item 5 — matriks 17 gate + preflight

Lihat `gate-matrix.md` (diperbarui di tempat dari
audit104-C), `preflight-staging.md` (read-only segar
19 Des malam), `backup-stop.md` (klarifikasi STOP),
`staged-apply-plan.md` (satu rencana apply untuk GO
owner). Fakta owner #10–12/16 belum terkumpul — diminta
sekali di matriks, tanpa vote ulang.

## Residual / BLOCKED jujur

- Bukti iso + preflight read-only, BUKAN izin staging
  apply. Re-pin fingerprint/target staging persis +
  GO eksplisit owner wajib sebelum mutasi staging apa pun.
- Worker E2E aktual no-send NOT RUN; merchant/rematch
  park; pool legacy cutover + direct-origin isolation
  belum; collation v2 produksi UNKNOWN; ingress/NAT/
  drain aktual UNKNOWN (fakta owner).
- Backup publish STOP ternyata instruksi saja, belum
  ter-enforce eksternal — cron 04:30 masih bisa
  publish/purge (lihat backup-stop.md, keputusan owner
  terpisah sebelum run terjadwal berikutnya).
- Produksi/pilot/merge/capture/release tetap NO-GO/OFF.
