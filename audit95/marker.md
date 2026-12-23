# Audit95-C — marker byte equality, staging iso 19 Des 2026

Status: **PASS terarah iso 62/0 (runner 5/0 + harness 57/0,
run4 final); keseluruhan Paylist tetap NO-GO/HOLD, RELEASE
HOLD/OFF.** Bukan GO/merge/deploy/jendela. Produksi tidak
disentuh, nol DDL produksi, nol dispatch, nol pembayaran
nyata. Menjawab addendum re-audit audit94 PR #8 7856416529
butir marker byte equality saja; komponen audit95 lain di
luar cakupan C. Baseline = trigger audit94 terpin
(`marker_guard_trigger-audit94.sql`, sha256 sama dengan
catatan audit94 `bc272617…f7b5`).

## Invarian + acceptance (ditulis sebelum edit)

| Invarian | Acceptance iso |
|---|---|
| Byte marker immutable non-writer | Mutasi case/accent/trailing-space atas kolom tekstual marker ditolak, HEX tersimpan utuh, kedua dialek |
| Byte identitas biasa immutable non-writer | Mutasi setara-collation kolom identitas baris biasa ditolak |
| No-op persis tetap lolos | UPDATE self seluruh kolom + duplikat ODKU `id=id` origin bermarker + ingress biasa satu baris |
| Transisi sah tetap jalan | Notify match/apply kandidat biasa; writer insert/closure marker; NULL tekstual no-op null-safe |
| Pengenalan marker tak melemah | Marker palsu notify ditolak termasuk varian case; mutasi kasar audit94 tetap ditolak |

## Collation: inspeksi

Skema tercatat audit68 (raw show-create, bukan verifikasi
live produksi): `paylist_log` (WG staging) dan
`qris_notif_log` (deV2 + produksi v2) sama-sama
`DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci`;
`payload_json` v2 eksplisit `utf8mb4_bin`, `payload_json`
wg mewarisi general_ci; kolom tekstual lain tanpa collate
eksplisit. DDL iso audit94 tidak memin collation (kebetulan
default server sama); iso audit95 **memin persis bentuk
tercatat itu** dan harness memverifikasi
`information_schema.COLUMNS`: 11/11 kolom tekstual per
dialek general_ci, kecuali payload_json v2 utf8mb4_bin.
Server iso: MariaDB 10.11.14, charset utf8mb4, collation
server utf8mb4_general_ci. Probe semantik: di general_ci
`'A95'='a95'`, `'a95'='a95 '` (PAD SPACE), `'café'='cafe'`
semua 1; `BINARY … <=> BINARY …` membedakan ketiganya (0),
`BINARY NULL <=> BINARY NULL`=1, byte sama=1;
`LENGTH(CAST(REPEAT('a',500) AS BINARY))`=500 dan
`LENGTH(BINARY REPEAT('a',500))`=500.

## Celah audit94 terbukti (repro, sebelum perbaikan)

Iso sama, trigger audit94: notify mengubah byte tersimpan
marker (HEX sebelum/sesudah diverifikasi per mutasi,
nilai awal dipulihkan writer tiap langkah) pada
case/accent/trailing-space device, source_pkg, raw_title,
raw_text, notif_time, dedupe_key (sufiks hash, prefiks
`AUDIT87-HANDOFF:`, spasi ekor), apply_note, payload_json
(wg saja), rematched_by, receipt_ref — **wg 21/22,
v2 19/22**; identitas baris biasa **wg 4/4, v2 3/4**.
Total **47/52 byte berubah**. Tiga yang tidak berubah
memang bukan celah: payload_json v2 sudah utf8mb4_bin
(2 mutasi ditolak trigger audit94), dan probe
`match_status='LOGGED'` rc=0 tetapi HEX tetap `logged`
kanonis (ENUM menyimpan label kanonis; byte tak bisa
berbeda lewat case). Uji negatif audit94 lama memakai
nilai beda kasar sehingga celah ini tak terlihat.

## Perbaikan (minimal, satu berkas SQL)

`marker_guard_trigger.sql` audit95 (`marker.patch` vs
audit94): perbandingan no-op kolom **tekstual** menjadi
`BINARY NEW.x <=> BINARY OLD.x` (null-safe, byte persis,
bebas collation) — 7 kolom identitas (device, source_pkg,
raw_title, raw_text, notif_time, dedupe_key, payload_json)
di semua baris + 11 kolom di baris marker (tujuh itu +
match_status, apply_note, rematched_by, receipt_ref).
Kolom numerik/waktu tetap `<=>` biasa. Operator `BINARY`
dipilih atas `CAST(x AS BINARY)` agar tak bergantung
semantik panjang CAST (probe di atas: keduanya 500).
Pengenalan marker (LIKE dedupe/note/payload) **tidak
diubah**: di collation ci ia lebih luas dari byte persis
(varian case marker palsu ikut ditolak — diuji), selaras
pengenalan hilir yang memakai collation kolom sama;
sesudah patch non-writer tak bisa lagi mengubah case
marker yang sudah ada. Sisa invarian audit94 utuh:
USER(), username writer unik semua host + host terbatas +
REQUIRE SSL, tanpa grant DELETE/REPLACE/DDL non-writer,
prasyarat kolom staging/deV2 lengkap + verifikasi
information_schema **termasuk collation kolom aktual**
sebelum pasang, selain itu BLOCK.

## Bukti iso run4 (laptopgrt2, MariaDB 10.11.14 TLS)

Satu container iso `a95m-db` 172.31.95.10 (172.30.95
tumpang tindih network komponen audit95 lain, dipindah),
dua skema dialek collation terpin, principal
notify/writer/web per dialek REQUIRE SSL host
`172.31.95.%`, secret acak per run dibuang cleanup (sisa
container/network/secret 0). Hasil **62/0**:

- Negatif byte marker notify: 21/22 ditolak per dialek,
  satu-satunya rc=0 probe enum dengan HEX sama; snapshot
  HEX seluruh kolom tekstual marker utuh. Web bergrant
  lebar 3/3 contoh byte ditolak; mutasi kasar 6/6 ditolak.
- Negatif byte identitas baris biasa 4/4 per dialek.
- Positif per dialek: no-op persis seluruh kolom marker,
  duplikat ODKU `id=id` origin bermarker (dedupe biasa +
  note origin-pending) satu baris, ingress biasa +
  duplikat persis satu baris, matcher matched+receipt,
  apply applied_at, writer insert marker + marker NULL
  tekstual + closure, no-op NULL notify lolos, isi
  receipt NULL marker ditolak, marker palsu 4/4 ditolak
  (dedupe, dedupe uppercase, note uppercase, biasa-jadi-
  marker uppercase), seed 918/919/920 utuh, trigger
  ins+upd terpasang.
- Observasi semantik lama (bukan regresi): duplikat ODKU
  atas dedupe marker itu sendiri ditolak trigger INSERT
  sebelum cek duplikat — sama seperti audit94; notify
  tidak pernah meng-ingress dedupe handoff, jalur origin
  nyata (dedupe biasa + note) lolos seperti di atas.
- Riwayat run jujur: percobaan subnet 172.30.95 gagal
  start (pool overlap, sebelum DB hidup); run1 gagal
  pasang trigger baseline (placeholder `<matched_id>`
  belum disubstitusi runner); run2 56/2 (harness memakai
  duplikat dedupe-marker sebagai kontrol positif, keliru
  bentuk — diperbaiki ke bentuk origin audit94 + cek
  semantik lama eksplisit); run3 62/0; run4 final 62/0
  sesudah koreksi komentar header soal CAST (semantik
  trigger tak berubah, hash final di bawah yang diuji
  run4).
- Scope apa adanya: uji SQL kecil trigger byte equality,
  bukan rerun suite gabungan PHP dan bukan eksekusi
  MariaDB/produksi aktual. Angka audit94 76/0 scope
  terpisah, tidak dijumlahkan.

## Hash berkas

- `marker_guard_trigger.sql` (audit95, diuji run4)
  `53033a6cf406736f8ed2c28afb00578fcded86ae163284415eb43bcbe959e0c5`
- `marker_guard_trigger-audit94.sql` (baseline repro)
  `bc2726174940ba8d498c63a2cc339786eaae8a553f9132d4c8ba28c91191f7b5`
- `marker.patch` (vs audit94)
  `5f485bb490a95ffbc072bfe45c2fb8413ad100d7f6c5a0707c050139457f255d`
- `marker-iso-run.sh`
  `a7000bf0bd72f1bead5358a7ea43eeddee009124e24c51063af89bee6ab78f20`
- `marker-iso-harness.py`
  `53c2e3fa150d402edaa498b3e4fbb1802394f2daba6c395ff054323789a3fdf8`
- `marker-iso-run4.log` (final)
  `f4d0c7d4a44a504c417828a2da8e549176b59a816ef55e2563963e5908ca1faa`
- `marker-iso-run2.log` 56/2, `marker-iso-run3.log` 62/0
  tersimpan apa adanya.

## Residual / NOT RUN (tetap gerbang, bukan klaim)

Collation kolom aktual host staging/produksi belum
diverifikasi live (acuan skema tercatat audit68);
preflight pasang wajib cek `information_schema` +
SHOW GRANTS + inventaris marker nyata + principal aktual,
butuh izin owner. Patch byte membuat guard bebas
collation, tetapi pengenalan marker LIKE tetap mengikuti
collation kolom: bila collation aktual ternyata binary/cs
(berbeda dari tercatat), varian case marker palsu tidak
dikenali trigger — dan juga tidak dikenali pengenalan
hilir berbasis collation sama; keselarasan itu harus
dikonfirmasi preflight, bukan diasumsikan. Root/admin
provisi di luar cakupan trigger. Rollback staging: pasang
ulang trigger audit94 hanya bila owner memerintahkan
(mengembalikan celah byte); produksi belum terpasang apa
pun, tak ada yang di-rollback. Release tetap OFF; GO
enable tetap keputusan owner sesudah seluruh gerbang
bounded reviewer tertutup.
