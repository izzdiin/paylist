# Audit104-B — financial least-privilege disposable (staging/iso saja)

Tanggal: 19 Des 2026. Status **NO-GO / RELEASE HOLD, release
OFF, checkout OFF**. Menjawab re-audit audit103
(`review-7868596787.txt`, `review-7868621554.txt` butir 2+4).
Hanya iso Docker laptopgrt2; produksi/staging live tidak
dimutasi dan tidak di-query. Tanpa publish/post PR, tanpa
dispatch outbox, tanpa charge/capture/replay.

## Hasil persis

Run final `least-privilege/run5.log` sha256
`f9b32a1d889d5d39eb41ad6db51202fc9760769a53b389e981344745b980ccbe`:
**PASS=135 FAIL=0** (21:35:22–21:37:45 WIB). Rincian:
DB hidup 2; per billing 60 (setup 1, notify 25, web 12,
writer 10, worker 9, definer 1, invarian 1, checker full 1)
× 2 billing = 120; poison checker 9; kontrol positif 1;
cleanup 1. Cleanup container/network/tls/gen sisa **0/0/0**.

Lingkungan: WG MariaDB **11.8.9** (image
`sha256:10257c00055f…`, digest `e1d5495f…`, ditarik baru ke
laptopgrt2 untuk run ini) + v2 **10.5.28** (`3fbc716e…`,
digest `c8bb76c7…`), TLS per container, network iso
172.36.0.0/16, skema sintetis `schema-iso.sql`
`fc5ac956…` + tabel finansial sintetis, delta principal
A102 apa adanya `principal-delta.sql` `b1ec4852…`.
`harness.sh` `9a8fff3c…`, `check_principals.py` `41c7fa1c…`.
Secret acak per run, tidak dicetak/disimpan; sisa di
laptopgrt2 hanya `/root/audit104b-work/` (harness, checker,
delta, skema) + image 11.8.9.

Kegagalan iterasi dipertahankan, tidak disembunyikan:
run1 PASS=131 FAIL=4 (checker menolak underscore nama
skema sah + wildcard tabel), run2/run3 PASS=134 FAIL=1
(GRANT pola tabel `pay%`/`pay\%` ditolak server sendiri,
ERROR 1146 — pola tabel baru tidak bisa dibuat di
11.8.9), run4 PASS=112 FAIL=23 (DB WG tidak hidup dalam
120 dtk, deny terhitung semu; harness kini abort bila DB
tidak hidup dan menunggu 300 dtk).

## Model principal terbukti (per billing, 5 dedicated)

Host-scoped `172.36.%`, REQUIRE SSL, tanpa role/global/
db-wide/wildcard/GRANT OPTION; checker whitelist persis
grant efektif = whitelist: **notify 29, writer 25,
worker 5, web 4, definer 17** (kedua billing sama).

- **notify** (`paylist_notify_wg`/`qris_notify_v2`):
  hold/alert/read saja. INSERT log kolom terbatas (tanpa
  `applied_at`), UPDATE kolom `match_status,apply_note`,
  INSERT alert kolom `log_id,msg` (tanpa `status`), SELECT
  config kolom `id,secret_hash`, view duplicate-ACK +
  EXECUTE anchor proc dari delta A102. **Nol** tulis
  settlement (`payment`/`proforma`), ledger (`pemasukan`),
  balance (`mitra`/`saldo_history`), effect
  (`*_effect_outbox`), `pelanggan.masa`, receipt claims,
  watch langsung, releases mentah — 16 penolakan negatif
  per billing terbukti, termasuk kolom `amount`/
  `applied_at`/`status` alert dan DELETE log.
- **writer**: otoritas settlement+enqueue. UPDATE kolom
  `status` settlement (sah 1×, kedua no-op 0), ledger,
  balance+history, enqueue effect kolom `kind,payload`,
  tandai log applied. Ditolak: CALL anchor, claim effect,
  UPDATE `amount` settlement, INSERT alert.
- **worker**: claim saja. UPDATE kolom `status`
  effect+alert (masing-masing 1 baris). Ditolak:
  settlement, ledger, balance, enqueue effect, INSERT
  log, UPDATE `payload` effect, CALL anchor.
- **web umum**: SELECT settlement/pelanggan/ledger +
  UPDATE kolom `nama` saja. 10 penolakan negatif per
  billing (settlement/ledger/balance/effect/log/alert/
  masa/anchor/tuple view).
- **definer** (`a104_definer_*`): `ACCOUNT LOCK` sebelum
  uji, login aplikasi ditolak kedua billing, view/proc
  DEFINER tetap jalan via notify (duplicate ACK
  recomputed=stored =1). `account_locked` dibaca dari
  `mysql.global_priv` (kolom `mysql.user.account_locked`
  memang tidak ada; ketiadaannya bukan bukti tidak
  didukung — lock terbukti bekerja 11.8.9 + 10.5.28).
- **Hold + duplicate ACK lestari**: notify insert log
  hold + tandai note + insert alert + anchor sah; insert
  duplikat `dedupe_key` ditolak unik, ACK view tetap 1
  sebelum dan sesudah duplikat, kedua billing.
- Invarian akhir kedua billing persis
  `ledger/effect_sent/saldo/settle/alert = 1/1/1100/PAID/1`.

## Checker tolak (poison, 9/9 + kontrol positif)

`check_principals.py` membaca `mysql.user/db/tables_priv/
columns_priv/procs_priv/roles_mapping/global_priv` dan
menolak: host wildcard `%`, global grant `*.*`, db-wide
grant `schema.*`, wildcard tabel warisan di `tables_priv`
(baris `pay%` disisipkan root meniru grant warisan/impor,
karena GRANT pola baru ditolak server 1146), shared dua
host, nested role (role→role→user), shared role dua
anggota, GRANT OPTION, tanpa REQUIRE SSL. Kontrol
positif notify sah diterima. Mode full juga menolak
principal bersama antar-role dan grant ekstra/hilang dari
whitelist persis per role.

Catatan jujur checker: underscore nama skema tersimpan
apa adanya di `tables_priv.Db`; checker menerima hanya
string persis sama dengan skema target dan menolak `%`.
`roles_mapping` 11.8.9 mencantumkan `root` sebagai
anggota role buatan; checker menolak keanggotaan role
apa pun sehingga tetap fail-closed, tapi hitungan
"shared role" menyertakan root.

## Blocker / belum terbukti (jujur)

- **Ini bukti model privilege disposable, bukan siap
  apply.** Kode kandidat saat ini masih menjalankan
  matcher/apply di jalur notify (`notify_principal.sql`
  memberi notify UPDATE `payment`/`pelanggan`/`mitra`,
  INSERT ledger/effect). Model B menuntut pemisahan jalur
  nyata: notify hanya hold/alert/read, settlement oleh
  writer/job terpisah. Kode writer-job itu dan E2E HTTP
  R1/R2/duplicate-ACK/settlement-tepat-sekali **belum**
  dibuktikan di bagian B ini.
- Skema sintetis minimal: sebagian nama/kolom sintetik
  (`qris_config`, `mitra`/`saldo_history` v2, kolom
  effect/alert). Pemetaan query nyata terjangkau
  notify/matcher/apply dan dependensi pool legacy belum
  diinventaris; grant lebar pra-ada di staging nyata
  belum disentuh/dicabut di sini.
- Checker belum dijalankan read-only ke staging nyata:
  principal/role/grant eksisting, pola host nyata, dan
  identitas TLS staging adalah preflight terpisah +
  keputusan owner. Bila staging punya shared/wildcard/
  nested, checker akan BLOCK — itu memang desainnya,
  bukan izin revoke membabi buta.
- Matcher-only columns v2 (butir 4 re-audit) belum
  dibuktikan tidak bisa mengubah identitas/nominal/
  eligibilitas pada skema nyata; di iso ini notify tidak
  diberi kolom matcher apa pun selain note/status log.
- Staging apply tetap kondisional: bukti gabungan
  audit104 + preflight read-only aktual + persetujuan
  eksplisit owner. Produksi/pilot NO-GO.
