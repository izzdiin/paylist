# Audit70 jalur 3 — Manifest SQL v2New seed-gate + verifikasi

Tanggal paket: 16 Desember 2026 WIB. Acuan: review independen
`7747962626` (Audit69 SQL: v2New enam `INSERT IGNORE` tanpa assert
in-file, `audit68-verify.sql` belum terpublish, semantik
`utf8mb4_bin` trailing-space, `authoritative_txn_id` WG ai_ci,
trigger callback belum membekukan `authoritative_txn_id`) dan
klarifikasi owner `7748104380` (dua baris router produksi id 1+2
nama BANGKA adalah duplikat data, satu merchant satu alias, tanpa
hapus/ubah baris legacy atau perilaku seleksi router).

Paket ini **bukan** izin eksekusi produksi, bukan bukti review
lulus, dan tidak mengubah status HOLD. Hash baru wajib direview
independen dan rehearsal bagian seed/assert diulang pada target
persis sebelum jendela. Checkout OFF, containment ON, min=1,
B14/CAPTURE false, Tripay deferred, D19/D35 tetap.

## 1) Berkas

| Berkas | Byte | Baris | SHA256 |
|---|---:|---:|---|
| `audit70-ddl-v2new-seedgate.sql` | 60.960 | 1.015 | `21638ab3f156c10f00d6e690cdcb846c5bb257029c0f96685a1105cde3f50b09` |
| `audit70-verify-v2new.sql` | 12.638 | 241 | `e0190a89a81e7026d38d04798e097d0e84945009cabafe4299f01037505f8857` |
| `manifest.md` | — | — | dihitung sesudah final, dilaporkan di luar berkas |

DDL sumber audit68: `1569ab4c85b7e2335e8b8f1b266f864d5fd0217b01f796628bb2d39e7eecfe17`
(53.063 byte, 878 baris). Scan secret atas kedua berkas audit70:
tanpa assignment password/secret/token, private key,
`IDENTIFIED BY`, `DEFINER=` eksplisit, email, nomor HP, URL, atau
baris data pelanggan; kata `token` hanya nama kolom `claim_token`,
satu-satunya hex panjang adalah digest sha256 string kosong pada
seed deny. SQL verifikasi murni `SELECT`/`SET NAMES`.

## 2) Diff DDL dari audit68 (minimum, terverifikasi byte)

1. Kepala berkas: status revisi, batas checkpoint, larangan
   `--force`, definer least-privilege.
2. Seed memakai satu tangkapan `@a70_seed_utc`/`@a70_seed_now`
   agar pasangan retention config/history dan deny meta/log
   bertimestamp persis sama. Nilai seed lain tidak berubah.
3. Blok `A70-SEED-GATE` (seksi 3b) sesudah seed, **sebelum**
   seksi 4 trigger: 9 assert fail-fast ke tabel temporer
   ber-`CHECK(ok=1)`, masing-masing didahului penanda `SELECT`
   agar log menunjukkan gerbang terakhir yang dicapai.
4. Seksi 1 CREATE 27 tabel, seksi 2 ALTER, seksi 4 trigger 73:
   **byte-identik** dengan berkas audit68 (dibuktikan generator
   `audit70-v2new-work/build-sql.py`).

Gerbang assert memeriksa persis: (1) fence 1 baris min=1 epoch=1;
(2) alert 1 baris mati nomor kosong; (3) retensi `__default__`
30 hari v1, `effective=updated`; (4) history 1 baris cocok config
nilai+timestamp; (5) deny meta seed kosong persis (version/
generation/source_epoch=1, count=0, digest `SHA2('',256)`,
source/note persis, umur −300..86.400 detik); (6) deny_total
kosong dan digest kanonik hitung ulang cocok meta; (7) deny sync
log 1 baris, generation maksimum = meta, seluruh field termasuk
`synced_at` persis sama meta; (8) merchant registry/alias/tenant
kosong; (9) callback/claims/evidence/generations kosong.
Perbandingan string memakai `BINARY` agar spasi akhir/case tidak
lolos lewat collation PAD SPACE/ci. Kegagalan = error klien
berhenti sebelum satu pun `DROP TRIGGER`.

Batas gerbang: ini gerbang checkpoint awal. Rerun utuh sesudah
deny tersinkron (generation>1), merchant terdaftar, atau fence
dinaikkan akan berhenti di gerbang — fail-closed disengaja.
Seed deny kosong bukan bukti sumber otoritatif kosong; aktivasi
alokator tetap menunggu sync deny tervalidasi dari sumber
otoritatif dan mapping merchant di jendela.

## 3) SQL verifikasi (read-only)

`audit70-verify-v2new.sql` tanpa `USE`, tanpa tulis. Fase A
sesudah DDL sebelum aktivasi: target, 27 tabel, collation tabel/
kunci, kolom+indeks aditif, 73 trigger + definer + hash badan,
seed persis, deny meta/count/digest hitung ulang/generation/log,
tabel kandidat kosong, router legacy BANGKA (id+nama+hex saja),
distribusi router pelanggan/proforma (agregat), log 918/919/920.
Fase B sesudah create merchant BANGKA di jendela: registry tepat
1, alias BANGKA terbuka tepat 1, satu merchant. Nilai harapan
ditulis di komentar tiap seksi.

## 4) Mapping BANGKA (rencana jendela, belum dieksekusi)

1. Produksi read-only 16 Des 03:08 WIB: router id 1 dan 2
   keduanya `BANGKA` hex `42414E474B41`; 26/26 pelanggan
   `router='BANGKA'`; proforma PAID BANGKA 3, UNPAID router NULL
   11; registry/alias/deny/fence belum ada; 41 tabel, 0 trigger;
   918/919/920 `logged` amount/applied_at NULL.
2. Di jendela sesudah DDL + fase A PASS: buat **satu** merchant
   lewat `qris_d36_create_merchant($db,'BANGKA',provenance)`
   (`merchant_id` dibangkitkan saat itu di produksi, bukan
   disalin dari staging), menghasilkan tepat satu alias terbuka
   `BANGKA` kind `created`. Verifikasi fase B.
3. Dua baris router legacy tidak dihapus/diubah; perilaku
   seleksi router tidak diubah; label pelanggan/proforma
   `BANGKA` memetakan ke merchant yang sama. Alias tambahan
   (termasuk varian case) tidak dibuat dalam mapping ini.
4. Jalur registrasi router NULL/`__default__` tidak diputuskan
   paket ini (klarifikasi owner tidak menginferensinya).

## 5) Semantik kunci (bukti staging, rincian laporan)

- Alias merchant: hash atas nama ter-trim, peka case. ` BANGKA `
  resolve merchant sama; `bangka`/`Bangka`/non-ASCII/fullwidth
  resolve `null` fail-closed, tanpa membuat merchant.
- `authoritative_txn_id` v2New DDL `utf8mb4_bin`: spasi akhir
  duplikat (PAD SPACE, bukan byte-exact), case/spasi awal/
  aksen/precomposed-vs-combining kunci beda, NULL ganda diizinkan
  indeks unik. `account` `utf8mb4_general_ci`: case+spasi akhir
  duplikat.
- WG/staging deV2 `authoritative_txn_id` ai_ci
  (`utf8mb4_uca1400_ai_ci`): case, spasi akhir, aksen, dan
  precomposed-vs-combining semuanya duplikat. Kontrak identitas
  antar-billing belum sama; keputusan kanonikalisasi/penolakan
  ID ambigu masih dibutuhkan sebelum klaim byte-exact.
- Trigger `trg_a58_cb_upd` tidak menyebut
  `authoritative_txn_id`: uji negatif staging membuktikan
  rebind settled/pending, ke NULL, spasi akhir, dan case lolos
  di level DB (dalam transaksi rollback). Lapisan aplikasi
  hanya mengikat NULL/kosong → txn dan menolak perubahan,
  tetapi klaim immutable linkage di level DB **belum** terbukti.
  Usulan klausa trigger terpisah ada di laporan audit70-v2new;
  tidak diterapkan diam-diam di paket ini karena mengubah
  seksi trigger kedua billing dan butuh review+rehearsal sendiri.

## 6) Bukti uji dan batas

Harness deV2 `audit70-v2new-work/harness-a70.php`: **64 PASS /
0 FAIL**, 7 temuan negatif trigger di atas. Seed+gate diuji di
tabel temporer bayangan deV2 (MariaDB 11.4.14): seed segar PASS
9/9, 13 varian menyimpang ditolak di gerbang yang benar
(errno 4025), seed pra-ada menyimpang tidak ditimpa dan ditolak.
SQL verifikasi dijalankan read-only di deV2: 30 result set,
errno 0 (nilai staging, bukan nilai harapan produksi).
Rehearsal DDL utuh revisi pada klon 10.5.28 **NOT RUN** dalam
pekerjaan ini; seksi CREATE/ALTER/trigger byte-identik audit68
yang rehearsalnya sudah PASS, tetapi hash baru tetap wajib
rehearsal seed/assert pada target persis sebelum eksekusi.
Produksi tidak dimutasi; 918/919/920 lestari awal-akhir.
