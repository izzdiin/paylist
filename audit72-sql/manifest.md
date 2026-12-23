# Audit72 worker A — manifest SQL trigger/DDL/definer

Tanggal: 16 Desember 2026. Acuan: review independen `7754730891`
(identity full-string, verify 74 trigger, definer, rehearsal DDL
grant final). Staging/klon saja; produksi tidak dieksekusi. Berkas
ini bukan izin eksekusi: hash wajib review independen + preflight
jendela per billing.

| Berkas | Byte | Baris | SHA256 |
|---|---:|---:|---|
| `audit72-ddl-warganet.sql` | 62.713 | 1.190 | `f35564549b3f99f9688baef6a1edcf9d4f641a7ef525b6fd8445c222d0767743` |
| `audit72-ddl-v2new.sql` | 66.589 | 1.105 | `142007f60dd5ab9380cef6e4c3a2a3f376586f9026b667a52f38945ab075dd0c` |
| `audit72-verify-warganet.sql` | 9.032 | 167 | `002ed6d0c96887c103c9c7474a5d94d0afc5a19706e4ec096cdf0c5a11712473` |
| `audit72-verify-v2new.sql` | 13.694 | 258 | `39a8f325c6a042ff5f44b299bfb0438c4bdf657593ac01d7463ea553d86823c4` |
| `audit72-grants-warganet.sql` | 5.395 | 72 | `55798a2df63cec25f105864d32fbf8d58317c6ffe67d4c3dbfcced8de7f29a8d` |
| `audit72-grants-v2new.sql` | 5.304 | 74 | `ae86032a537af3941a41ed688932a8c625f11271ee694fa67220acb4ccd2c4aa` |

Basis DDL: audit71 WG `7b87781dd166bc431a4494e79869a4f33f3398435992063c101ab10ce43f8476`,
v2New `b2eae0dfd3e1c73deb15a57bcc98a8628fd1a8310c84bd6af772217f4532cc88`.
Diff hanya kepala berkas + 9 pola REGEXP identity di
`trg_a71_cb_identity_ins`/`trg_a58_cb_upd`: anchor `^...$` diganti
`\\A...\\z` (full-string ketat; `$` PCRE lolos sebelum newline
akhir tunggal, terbukti klon 10.11.14 + 10.5.28) + komentar seksi
trigger WG 73→74. Alfabet identity, collation `utf8mb4_bin`,
binding awal NULL/`''` sah, jumlah 74 trigger tidak berubah.

Hash badan trigger versi target (SHA2 `ACTION_STATEMENT`, klon
MariaDB 10.11.14 + 10.5.28, identik kedua billing):
`trg_a58_cb_upd`
`8438b0733f026e7707e5bbf6414461e76e7de6124a527a3b1e4f1e00031352ee`,
`trg_a71_cb_identity_ins`
`35aee8b6588a5384f8f45efa89a2e9202e153db5317c404bc4a7c21586c1f236`.
Staging MariaDB 11.8.9/11.4.14 menormalisasi literal `\\A` menjadi
`\A` di `ACTION_STATEMENT`, hash staging beda
(`100a7aaf…`/`c7b76b00…`) walau semantik sama dan harness batas
staging PASS; verify SQL memakai hash versi target.

Verify: v2New pengganti `audit70-verify-v2new.sql` (74 trigger,
hash badan persis, 7 kolom identity `utf8mb4_bin`, definer, seed,
deny, BANGKA fase B, 918/919/920, `log_bin` terbaca, `wa_number`
tidak ditampilkan); WG verify baru cermin struktur (31 tabel,
ALTER, identity, 74 trigger, seed, 918/919/920). Keduanya
read-only dan PASS dijalankan di klon exact-version sesudah DDL.

Grants (template jendela, host/kata sandi diganti saat eksekusi):
fase DDL satu DB target `SELECT, INSERT, CREATE, ALTER, TRIGGER,
CREATE TEMPORARY TABLES` — tiap privilege terbukti perlu ablasi
klon, `INDEX` terbukti tidak perlu dan tidak diberikan, tanpa
`ALL`/`SUPER`/root/`GRANT OPTION`. Runtime definer sesudah revoke:
`SELECT (id, min_writer_version)` fence + `TRIGGER` pada 21 tabel
subject + `SELECT` hanya kolom OLD/NEW yang dirujuk badan trigger
per tabel. Fence-saja dan fence+TRIGGER terbukti tidak cukup
(1142/1143); ablasi runtime membuktikan ketiga kelas perlu.
Binlog ON + trust OFF menuntut `SUPER` untuk `CREATE TRIGGER`
(errno 1419 kedua versi) — produksi tercatat `log_bin=0`,
preflight berbeda = STOP keputusan owner, bukan tambah SUPER.

Bukti: `../audit72-trigger-ddl.md`.
