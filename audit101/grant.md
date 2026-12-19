# Audit101-B — Grant SELECT sempit principal notify (iso staging)

Tanggal: 19 Des 2026, 13:33–13:39 WIB. Bahasa: Indonesia.
Status keseluruhan tetap **NO-GO / RELEASE HOLD, release OFF**.
Bukti iso sintetik saja; bukan GO, bukan izin merge/deploy/
pilot/provisi/DDL produksi/capture/replay/charge/kirim live.
Produksi tidak dimutasi, tidak di-query; staging live tidak
disentuh. Tidak publish/posting PR.

Dasar: re-audit audit100 `review-7862364095.txt` butir A101.1
(grant SELECT sempit terverifikasi, tolak grant lebar, uji
privilege negatif iso, tanpa perubahan principal nyata di luar
iso), audit100 `topup.md` (R8 FAIL + gap matcher), principal
audit94 `notify_principal.sql` sha256 `d03def75…f977`, query
terjangkau notify pada `final-patched/` audit100 +
`support/kode_unik_alloc.php`.

## Pemetaan query persis (yang absen di principal audit94)

Warganet, terjangkau `notify.php → paylist_match_notification`:

| Query aktual | Grant usulan |
|---|---|
| `SELECT total FROM paylist_legacy_tombstone_total` (`warganet_tombstone_totals`, `paylist_find_candidates`) | `SELECT (total)` |
| `SELECT expected_nominal, invoice_id FROM paylist_code_tombstone` (`paylist_d36_tombstone_nominals`, matcher+apply) | `SELECT (expected_nominal, invoice_id)` |
| `SELECT id, payment_id, kode_unik, expected_nominal, kind, allocated_at FROM paylist_allocation_generations WHERE payment_id=? ORDER BY id DESC LIMIT 1` (`paylist_a57_generation_latest` via temporal classify) | `SELECT` 6 kolom itu persis |
| `paylist_release_tuple_validate` (duplikat sesudah settlement operator = R8): ops `account, operation_key_hash, actor, payment_id, id_pelanggan, state, result_code, result_json, idtrx, amount`; bindings `evidence_key, log_id, target_id, action, bound_by`; releases 11 kolom incl. `evidence_key` | **Bukan** SELECT tabel/kolom mentah — view proyeksi hash (di bawah) |
| `paylist_evidence_watch_find`: `digits, account, provider, log_id, target_id WHERE digits=? AND account=?` | View hash `digits_sha256, account, provider, log_id, target_id` |
| `paylist_claim_receipt_ref` baca-ulang: `SELECT log_id FROM paylist_receipt_claims WHERE receipt_ref=?` | View hash `receipt_sha256, log_id, account` |

Retention/merchant WG: **tidak digrant**. Tidak ada query
`paylist_retention_config{,_history}`/`paylist_merchant_*`
terjangkau notify pada tree final (grep kedua tree = 0);
eligibility EXPIRED memakai snapshot `merchant_id_snapshot` +
`retention_deadline_utc` di baris `payment` yang sudah
ter-grant audit94. Koreksi atas pengelompokan audit100:
penyebab candidates=0 adalah tombstone legacy + code
tombstone (exception → fail-closed 0 kandidat) dan generasi
(temporal uncertain), bukan retention. Least privilege =
tanpa grant "untuk jaga-jaga"; bila kode A menambah query
retention terjangkau, grant kolomnya
`(merchant_id, retention_days, config_version,
effective_from_utc)` dinilai ulang terpisah.

v2New: delta cermin — `SELECT (expected_nominal, invoice_id)`
`paylist_code_tombstone`, `SELECT` 6 kolom
`qris_allocation_generations`, view tuple/binding/release dari
`qris_release_operations`/`qris_evidence_bindings`/
`qris_manual_releases`. Bentuk tabel generasi/tombstone v2
aktual **UNKNOWN** dari tree audit100 (matcher v2 tidak ada di
`final-patched/bayarQR/`) — wajib diverifikasi terhadap skema
deV2 di composed bagian A sebelum provisi; iso di sini
sintetik cermin WG, bukan bukti skema live.

## Penolakan grant lebar + proyeksi terverifikasi

`grant-delta.sql` sha256 `885c2416…e265`: tepat **13 GRANT**,
semuanya `SELECT`; SELECT tabel utuh hanya 8 view status;
sisanya SELECT kolom terenumerasi. Tidak ada
INSERT/UPDATE/DELETE/DDL/GRANT OPTION/skema lain baru.

`result_json` memuat `tuple.evidence_key` mentah dan
`evidence_key`/`digits`/`receipt_ref` adalah bukti mentah —
memberi SELECT kolom itu ke principal web ditolak. Pengganti:
view `*_notify_tuple_status` (field ops + field tuple
non-bukti + `tuple_evidence_sha256` + `tuple_sha256` +
`settlement_idtrx`), `*_notify_binding_status`/
`*_notify_release_status` (`evidence_sha256` saja),
`paylist_notify_watch_status`,
`paylist_notify_receipt_claim_status`. View wajib
`SQL SECURITY DEFINER`, DEFINER = akun writer otoritas
(bukan notify/pool web/root produksi); notify hanya SELECT
view. Kode duplicate-decision bagian A membaca view dan
menyilangkan hash tuple/bukti dengan log (`apply_note` sudah
memuat `bukti_sha256`+`tuple_sha256` prefix), payment, dan
ledger — tanpa bukti mentah. Sampai kode A + composed iso
hijau: **jangan** cabut grant lama yang masih dipakai kode
lama, **jangan** beri SELECT `result_json`/`evidence_key`
sebagai jalan pintas; R8 tetap fail-closed 500 park, nol
kredit kedua.

Grant lebar pra-ada dicatat di delta sebagai REVOKE
owner-gated terkopel kode A: SELECT tabel utuh
`paylist_manual_releases` WG, `qris_evidence_bindings` +
`qris_manual_releases` v2 (mengekspos `evidence_key` mentah);
v2 SELECT,INSERT retention + SELECT,INSERT,UPDATE merchant +
SELECT,INSERT generasi (sempitkan hanya sesudah pemetaan
query v2 terjangkau terverifikasi — jangan tebak cabut); WG
`payment`/`pelanggan`/`mitra` SELECT,UPDATE tabel utuh audit94
(penyempitan kolom = pekerjaan terpisah, tidak disentuh agar
apply tidak patah).

## Harness iso: 87 PASS / 0 FAIL

`grant-iso.sh` sha256 `15fb9451…b1cf0c6b93b1`, log
`grant-iso.log`, jalan di laptopgrt2 `/root/audit101-grant-work/`
13:35:31 WIB, container sintetik `--network none` sekali
pakai, secret acak tidak dicetak, cleanup sisa 0 tiap versi.
Skema sintetik memuat kolom sensitif ekstra (`note`, `reason`,
`idtrx` tombstone) agar penolakan kolom terbukti, bukan
diasumsikan. Definer view di iso = root sintetik saja.

Per versi MariaDB **10.11.14** dan **10.5.28** (masing-masing
42 cek, identik): setup 1; baseline pra-delta B1/B2 ditolak
(reproduksi gap); delta terpasang 1; positif P1–P12 bentuk
query persis matcher/view kedua billing (tuple view
`state=settled` + `tuple_evidence_sha256` cocok SHA-256 bukti
sintetik, binding/watch/receipt dicari via hash); negatif
N1–N22 semua ditolak privilege (kolom sensitif, `result_json`,
`evidence_key` mentah, `digits`/`receipt_ref` mentah, INSERT
generasi/bindings, UPDATE ops/`consumed_at`, DELETE releases,
retention tanpa grant, skema lain, DDL, GRANT, lintas billing
WG↔v2); `SHOW GRANTS` non-USAGE persis **WG=8, v2=5**; bukti
mentah absen dari isi view; cleanup 0. Statik S1–S3 di atas.
Total **87 PASS / 0 FAIL**, RC=0.

## Residual / NOT RUN / BLOCKED

1. **Kode A belum ada di bagian ini**: duplicate-decision
   masih membaca ops/bindings mentah; R8 composed HTTP
   NOT RUN di sini. Grant ini baru terbukti di level
   privilege/query iso, bukan ACK duplikat end-to-end.
2. **Gap tulis di luar scope SELECT**: INSERT
   `paylist_evidence_watch` (jangkar serialisasi Shopee) dan
   INSERT `paylist_receipt_claims` (klaim apply) tidak ada di
   principal audit94 dan **tidak digrant di sini** — jalur
   receipt_ref di bawah principal notify akan exception
   fail-closed sampai keputusan grant tulis sempit/owner
   terpisah. Jangan diam-diam menambahkannya ke delta ini.
3. Bentuk skema v2 generasi/tombstone + pemetaan query matcher
   v2 terjangkau: UNKNOWN, verifikasi composed A.
4. Provisi nyata (host, REQUIRE SSL, definer writer, revoke
   lebar lama, CURRENT_USER pool endpoint) = gerbang
   owner/staging terpisah; tidak dijalankan.
5. Gerbang lain tidak berubah: custody g57, Midtrans,
   tunnel/NAT, provisi aktual principal/marker/sink, backup
   standby D1, operator/SLA, GO owner.

Kesimpulan: delta grant SELECT sempit **13 grant** terverifikasi
iso dua versi MariaDB **87/0**, grant lebar/sensitif ditolak
dengan bukti negatif; siap dikopel kode A + composed rerun.
NO-GO / RELEASE HOLD tidak berubah.

## Berkas

Di `audit101-work/`: `grant.md` (ini), `grant-delta.sql`,
`grant-iso.sh`, `grant-iso.log`. Salinan runner di laptopgrt2
`/root/audit101-grant-work/` (2 berkas, hash cocok lokal).
