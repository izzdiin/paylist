# Audit94-A — marker guard semua kolom, staging iso 19 Des 2026

Status: **PASS terarah iso 76/0 (runner 5/0 + harness 71/0,
run3); keseluruhan Paylist tetap NO-GO/HOLD, RELEASE
HOLD/OFF.** Bukan GO/merge/deploy/jendela. Produksi tidak
disentuh, nol dispatch, nol pembayaran nyata. Menjawab
re-audit audit93 `review-7847884031.txt` butir 1 saja
(marker/principal); butir checkpoint-bootstrap, backup
recurring, dan ingress aktual di luar cakupan A.
Artefak PHP audit93 terpin tidak diubah (authority kedua
tree `b0db9ba2…f7d9a6`); yang berubah hanya SQL trigger +
principal di direktori ini (`marker.patch` vs audit93).

## Invarian + acceptance (ditulis sebelum edit)

| Invarian | Acceptance iso |
|---|---|
| Marker hanya ditulis writer otoritas | Non-writer (notify + pool web bergrant UPDATE lebar) ditolak mengubah nyata **20/20 kolom** marker kedua dialek; baris utuh |
| Identitas log immutable non-writer | 10/10 kolom identitas baris biasa ditolak kedua dialek |
| Kandidat biasa tetap jalan | Ingress biasa + duplikat persis satu baris, transisi matcher/apply biasa lolos kedua dialek |
| Duplikat tak gagal karena marker | No-op persis NULL-safe + duplikat ingress origin origin-pending lolos, satu baris |
| Bukti pelepasan manual tak dikonsumsi notify | UPDATE consumed_at/idtrx notify ditolak kedua dialek; writer konsumsi lolos |
| Tak ada jalur DELETE/REPLACE/DDL/ops/lintas-skema | Semua ditolak grant; writer satu billing tak bisa tulis billing lain |
| Rollback/queue/ledger lestari | Seed 918/919/920 utuh; multi-row marker+biasa gagal atomik |

## Celah audit93 terbukti ulang (repro, sebelum perbaikan)

Iso yang sama, trigger + grant audit93: principal notify
**berhasil** mengubah marker kedua dialek pada id,
match_status, matched_id_payment/proforma (+pelanggan),
applied_at, receipt_ref, spent_of_log_id, device/raw_text,
rematch_* (16 keberhasilan), dan notify v2 berhasil
mengonsumsi `qris_manual_releases` (consumed_at/idtrx).
Total REPRO=17 di log run3. Ini persis celah statis
reviewer: trigger lama hanya menjaga
apply_note/dedupe_key/payload_json/amount.

## Perbaikan (minimal, dua berkas SQL)

1. `marker_guard_trigger.sql` audit94: pada baris marker
   (OLD atau NEW pola handoff 85/86/87 dedupe/note/payload,
   definisi tak diubah), non-writer hanya boleh UPDATE
   no-op persis NULL-safe atas **seluruh 20 kolom**
   (id, received_at, device, source_pkg, amount, raw_title,
   raw_text, notif_time, dedupe_key, match_status,
   matched_id_pelanggan, matched_id_payment/proforma via
   placeholder `<matched_id>`, applied_at, spent_of_log_id,
   apply_note, payload_json, rematch_count, last_rematch_at,
   rematched_by, receipt_ref); perubahan nyata apa pun
   SIGNAL 45000. Di semua baris, 10 kolom identitas
   immutable non-writer. INSERT marker palsu tetap ditolak.
   `USER()` dipertahankan (CURRENT_USER() di trigger =
   definer); konsekuensi provisi: username writer unik di
   semua host, host grant terbatas + REQUIRE SSL, pool
   mana pun tak memakai username writer.
2. `notify_principal.sql` audit94: grant UPDATE
   (consumed_at,idtrx) `qris_manual_releases` **dicabut**
   (tinggal SELECT). Alasan kompatibilitas: jalur notify
   terjangkau memanggil `qris_apply_payment($db,$logId)`
   tanpa evidence key (audit89 final qris_match.php:2596,
   2641); konsumsi ikatan hanya di cabang evidence-key
   jalur operator/writer (qris_apply.php:540-545). WG
   memang sudah SELECT saja. Grant UPDATE kolom insert log
   **dipertahankan**: run2 membuktikan ingress
   `ON DUPLICATE KEY UPDATE id=id` gagal di MariaDB tanpa
   grant UPDATE kolom insert walau clause hanya id=id;
   trigger yang menolak perubahan nyatanya (run2 66/8
   dicatat, tidak diklaim; run1 gagal start container
   karena perm direktori TLS, diperbaiki).

Prasyarat pasang: kolom log bentuk staging/deV2 lengkap
(received_at/spent/rematch/receipt ada, sesudah DDL
migrasi) + verifikasi information_schema; selain itu
BLOCK. Trigger UPDATE tidak menghentikan DELETE —
ketiadaan grant DELETE/REPLACE/DDL non-writer adalah
gerbang provisi yang wajib diverifikasi SHOW GRANTS.

## Bukti iso run3 (laptopgrt2, MariaDB 10.11.14 TLS)

Satu container iso `a94m-db` 172.30.94.10, dua skema
dialek bentuk staging/deV2, principal notify/writer/web
per dialek REQUIRE SSL host `172.30.94.%`, secret acak
per run dibuang cleanup (sisa container/network/secret
0). Bentuk SQL positif = bentuk notify.php final
(ingress ODKU), transisi matcher/apply, closure writer,
konsumsi release bentuk qris_apply. Hasil **76/0**:

- Negatif marker: notify 20/20 ditolak per dialek
  (19 trigger + received_at grant), web bergrant lebar
  20/20 ditolak trigger; snapshot baris marker utuh.
- Negatif identitas baris biasa 10/10 per aktor per
  dialek; insert marker palsu (dedupe/note), update biasa
  jadi marker, DELETE, REPLACE, DROP TRIGGER, CREATE
  TABLE, insert ops, konsumsi/insert manual-release,
  insert evidence-binding (v2), multi-row atomik,
  lintas-skema notify + writer — semua ditolak.
- Positif per dialek: ingress biasa + duplikat persis
  satu baris, matcher matched+receipt+rematch, apply
  applied_at, no-op persis marker, duplikat origin
  bermarker satu baris, writer insert/closure marker,
  writer konsumsi manual-release, seed 918/919/920 utuh.
- Akun iso persis 6 (writer/notify/web × 2 dialek),
  username writer unik satu host terbatas per billing;
  SHOW GRANTS notify tanpa DELETE/DDL/consumed_at
  (hash kata sandi iso diredaksi di log).
- Scope dinyatakan apa adanya: ini uji SQL kecil
  trigger/principal sesuai arahan reviewer, bukan rerun
  suite gabungan PHP audit93 (48/0 iso + 47/0 gabungan
  tetap scope terpisah, tidak dijumlahkan) dan bukan
  eksekusi MariaDB/produksi aktual.

## Hash berkas

- `marker_guard_trigger.sql`
  `bc2726174940ba8d498c63a2cc339786eaae8a553f9132d4c8ba28c91191f7b5`
- `notify_principal.sql`
  `d03def7576ff73372174a14a4f3ffc6e9000f1d49ece5af996726d115e8af977`
- `marker.patch` (vs audit93)
  `67aa7fbd67aacf5a9153d750074be8332255862ef011a64ba1112dc93f67b2c9`
- `marker-iso-run.sh`
  `abf4f429afcf33b6847d39fe8db3ce4ba6e3b8714abb8b2ebb6d3271e5a05010`
- `marker-iso-harness.py`
  `b05a8be3725c802d57838246f084d57cace4273bf7cf4cd84d8fdd265fec4d95`
- `marker-iso-run3.log` (final)
  `b0be881cd51e725b792cd9097b35fb01d7a16bf5143c692f2e2672ed541e2f0d`
- baseline repro `marker_guard_trigger-audit93.sql`
  `b52f08d2…27f8ef` (= audit93 terpin)

## Residual / NOT RUN (tetap gerbang, bukan klaim)

Provisi aktual host: principal notify + trigger +
pencabutan tulis pool web atas ops/marker/DELETE/DDL,
username writer unik semua host + host/SSL persis,
inventaris marker nyata, CURRENT_USER pool endpoint
aktual — semua NOT RUN, butuh izin owner + preflight.
Baris origin route-hold sebelum reservasi origin-pending
belum bermarker (definisi marker tak diubah, scope
minimal reviewer); sesudah reservasi/closure terlindungi
penuh. Root/admin provisi di luar cakupan trigger.
Rollback staging: pasang ulang trigger audit93 +
kembalikan grant konsumsi hanya bila owner memerintahkan
(mengembalikan celah, jadi hanya untuk diagnosis);
produksi belum terpasang apa pun, tak ada yang di-rollback.
Release tetap OFF; GO enable tetap keputusan owner
sesudah seluruh gerbang bounded reviewer tertutup.
