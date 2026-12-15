# Audit71 item 1 — manifest SQL revisi immutable callback identity

Tanggal: 16 Desember 2026. Acuan: review independen `7752367061`
(butir P0 immutable callback) + keputusan owner `7752473437` butir 1.
Staging saja; produksi tidak dieksekusi. Berkas ini bukan izin
eksekusi: hash revisi wajib review independen + rehearsal sebelum
jendela per billing.

| Berkas | Byte | Baris | SHA256 |
|---|---:|---:|---|
| `audit71-ddl-warganet.sql` | 61.828 | 1.176 | `7b87781dd166bc431a4494e79869a4f33f3398435992063c101ab10ce43f8476` |
| `audit71-ddl-v2new.sql` | 65.710 | 1.091 | `b2eae0dfd3e1c73deb15a57bcc98a8628fd1a8310c84bd6af772217f4532cc88` |

Basis: Warganet `audit68-ddl-warganet.sql`
`dd3fa64d60f2fd170977be33ba4f438772a6b6e42795b668aea016312a99f8e0`;
v2New `audit70-ddl-v2new-seedgate.sql`
`21638ab3f156c10f00d6e690cdcb846c5bb257029c0f96685a1105cde3f50b09`
(seed-gate audit70 dipertahankan utuh).

Diff hanya pada tabel callback (`paylist_callback_allocations` /
`qris_callback_allocations`):

1. Kolom identity (`account`, `provider`, `provider_ref`,
   `provider_ref_hash`, `id_pelanggan`, `merchant_account`,
   `authoritative_txn_id`) eksplisit `utf8mb4_bin` kedua billing.
   Sebelumnya Warganet mengikuti tabel `utf8mb4_uca1400_ai_ci`
   (varian case/aksen/spasi akhir = kunci sama) dan v2New hanya
   `authoritative_txn_id` yang `utf8mb4_bin` (account
   `general_ci`). Kini semantik kunci unik
   `(account, authoritative_txn_id)` sama kedua billing dan
   selaras perbandingan persis aplikasi (`!==` sesudah `trim`):
   varian case adalah kunci beda, tanpa normalisasi case.
2. Badan `trg_a58_cb_upd` byte-aware (`BINARY ... <=>`): semua
   field immutable lama + `authoritative_txn_id`; nullable
   termasuk. Binding awal dari NULL boleh (`authoritative` juga
   dari `''` legacy = belum terikat, kontrak aplikasi;
   `target_id`/`id_pelanggan`/`amount_base`/`amount_expected`
   jalur COALESCE aplikasi); ubah/hapus sesudah terikat ditolak
   di state apa pun, termasuk ke NULL/`''`/spasi akhir/case beda.
   `merchant_account` tetap strict seperti sebelumnya (termasuk
   NULL tidak boleh diisi; tidak ada jalur aplikasi yang
   meng-update-nya). Invariant settled `state`/`amount_paid`
   dipertahankan, kini byte-aware untuk `state`.
3. Trigger baru `trg_a71_cb_identity_ins` (BEFORE INSERT):
   menolak whitespace di mana pun, non-ASCII, dan alfabet di luar
   kontrak provider sejak INSERT — account/merchant
   `^[A-Za-z0-9][A-Za-z0-9._:/@-]*$`, provider
   `^[A-Za-z][A-Za-z0-9_-]*$`, provider_ref/id_pelanggan/
   authoritative `^[A-Za-z0-9][A-Za-z0-9._:/-]*$`, hash
   `^[0-9a-f]{64}$`. `authoritative` NULL/`''` = belum terikat;
   `id_pelanggan` NULL/`''` diterima saat INSERT (legacy), isi
   dari NULL lewat UPDATE wajib valid. Karena varian spasi tidak
   dapat lahir, PAD SPACE `utf8mb4_bin` tidak lagi mengaburkan
   kunci unik: atas domain tervalidasi kunci unik byte-exact.
   Jumlah trigger 73 -> 74 kedua berkas.

Bukti: `../audit71-callback.md` (klon MariaDB 10.11.14 +
10.5.28 harness 82/0 tiap versi; staging warganet + deV2
85/0 tiap staging; regresi mt terdampak).

Catatan verifikasi: `audit70-verify-v2new.sql` menghitung 73
trigger dan badan lama `trg_a58_cb_upd`; sebelum jendela v2New
verifikasi wajib diperbarui ke 74 trigger + hash badan baru
(`trg_a58_cb_upd` `16e4f75a…`, `trg_a71_cb_identity_ins`
`7474770d…`, SHA256 `ACTION_STATEMENT` staging) — di luar item
ini. Komentar seksi lama di dalam berkas DDL yang menyebut
"73 trigger" adalah teks historis basis; kepala berkas audit71
yang berlaku.
