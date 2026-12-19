# Audit54 — Matcher PENDING deV2/v2New (staging saja)

**Tanggal:** 14 Desember 2026. **Status: PARTIAL / RELEASE HOLD.**
Perbaikan + uji hanya di staging deV2 (stbjkt, container deV2 :4600,
DB terisolasi). Produksi tidak disentuh: tanpa settle manual, replay,
atau perubahan data produksi. Tanpa kirim WA/email live (fixture tanpa
kontak, router `A54-NONE` tanpa baris router, harness tidak pernah
flush antrean; outbox+alert tetap 42 sebelum/sesudah harness).
918/919/920 dilestarikan `logged`, `applied_at` NULL. Tanpa secret di
bukti ini.

## Pola yang ditemukan di staging aktual

Pola matcher **sama** dengan insiden warganet: kandidat hanya
`status = 'UNPAID' AND kode_unik IS NOT NULL`
(`qris_find_candidates`, qris_match.php baris 113 sebelum patch), dan
gerbang yang sama di apply (cek awal, re-read di bawah kunci, klaim
`UPDATE ... status = 'UNPAID'`), force-match, resolve-spent, serta
himpunan terpakai alokator kode unik.

Namun di deV2 **tidak ada penulis status PENDING**: proforma hanya
UNPAID (56, 48 berkode) / PAID (312) dan `payment` hanya UNPAID (368)
saat diperiksa; tidak ada handler notifikasi Midtrans hidup (hanya
pembuatan Snap + `INSERT payment 'UNPAID'` di bayar.php/member), dan
callback Tripay (`payment/callback.php` → `Tripay::callBack`) legacy
mati (koneksi DB `bs`, tabel `trx`). Jadi di deV2 pola itu berisiko
laten: begitu kanal callback/operator menandai proforma PENDING,
notifikasi QRIS sah akan tercatat `logged` tanpa match, persis
insiden produksi warganet. Reproduksi fixture sebelum patch
membuktikan: proforma PENDING berkode + payment PENDING →
`kandidat=0 match=logged proforma_status=PENDING`. Sesudah patch:
`kandidat=1 match=matched`.

Catatan jujur kanal callback: karena handler callback hidup tidak ada
di deV2, skenario callback di harness adalah **simulasi klaim atomik
dengan predikat yang sama persis** dengan apply
(`UPDATE proforma SET status='PAID' WHERE id=? AND status IN
('UNPAID','PENDING')` + pemasukan idtrx sama + masa +30, satu
transaksi), bukan handler callback asli. Titik serialisasi lintas
kanal adalah klaim atomik proforma itu plus re-read binding/nominal
di bawah kunci di apply (sudah ada, dipertahankan) dan guard pemasukan
idtrx sama.

## Berkas diubah (staging deV2) + hash

| Berkas | SHA256 sebelum | SHA256 sesudah |
|---|---|---|
| `bayarQR/qris_match.php` | `ceedfaf6d8cb306163999a169e3dde3c447189395c63e9b907e350090447c56a` | `3f0eb6dc49a85eae0cee26d6f04aa3acb0c9cae6741b697a6a1d04f614d533a8` |
| `bayarQR/qris_apply.php` | `2786a2a9eb47130a74d5a717fd97e1171d653ad6df1507d89f0270a2fd7ec834` | `55a341ab9211d53714b58f717b8d3a15ee8d7036c3b2afd2a09d68b4f76646b0` |

Backup `.bak` di luar webroot:
`/usr/local/app/deV2/backup-audit54-20261214/bayarQR/qris_match.php.bak-audit54-20261214`
dan `qris_apply.php.bak-audit54-20261214` (hash = hash sebelum).
Mode akhir 644, owner www-data:www-data. `php -l` bersih kedua berkas
di container. Smoke staging: root 302, notify GET 405.

Isi perubahan:

- `qris_find_candidates`: kandidat
  `status IN ('UNPAID','PENDING') AND kode_unik IS NOT NULL`. Rumus
  nominal tidak berubah; nominal harapan dari baris proforma tersimpan.
- `qris_apply_payment`: cek awal, re-read proforma di bawah kunci
  (binding log + pelanggan + kode + nominal harapan dari baris segar),
  dan klaim atomik semuanya menerima UNPAID/PENDING; klaim
  `UPDATE ... status IN ('UNPAID','PENDING')` wajib `affected_rows=1`.
- `qris_force_match` dan `qris_resolve_spent`: tujuan UNPAID/PENDING
  berkode diterima (jalur operator untuk baris tertahan).
- Alokator kode unik: himpunan terpakai + cek duplikat legacy
  mencakup pemegang PENDING, agar kode/nominal pemegang PENDING tidak
  diterbitkan ulang ke proforma lain.

Tidak diubah: `notify.php`, `qris_rematch.php` (rematch memakai matcher
+ apply yang sama), `finance/in.php` manual (tetap klaim UNPAID saja —
fail-closed terhadap PENDING, tidak bisa kredit ganda, tetapi operator
manual juga tidak bisa melunasi proforma PENDING; di luar cakupan
keputusan ini), `bayar.php` (QR hanya tampil untuk UNPAID), tabel
`payment` (status attempt tidak diubah apply, sama seperti perilaku
lama terhadap UNPAID).

## Harness fixture sintetis (prefix A54, dibersihkan sesudahnya)

Harness: `audit54-files/dev2/a54-harness-dev2.php`
(SHA256 `e398e2d0315fe4785b22c8a55dd8d00b8774124f6bd0e025074d33ad20378adf`).
Main **39 PASS / 0 FAIL**, lomba S4 prep+check **8 PASS / 0 FAIL**
per putaran.

- **S1 reproduksi insiden:** PENDING berkode + payment PENDING →
  match, settle sekali, proforma PAID, pemasukan tepat 1 metode QRIS
  sebesar total tersimpan, masa +30 sekali, apply ulang skip tanpa
  kredit kedua, nol enqueue. PASS.
- **S2 callback menyusul sesudah QRIS:** QRIS settle PENDING dulu,
  klaim callback kemudian kalah, pemasukan tetap 1, masa tetap 30. PASS.
- **S3 QRIS menyusul sesudah callback:** klaim callback menang dulu,
  QRIS kemudian 0 kandidat, log tetap `logged` terlihat operator,
  apply skip, pemasukan callback tepat 1, masa 30. PASS.
- **S4 konkuren dua kanal** (dua proses, barrier sama): 3 putaran
  tanpa jeda callback menang + QRIS `logged`; 1 putaran jeda callback
  150 ms QRIS menang + callback kalah. Semua putaran: proforma PAID,
  tepat 1 pemasukan, masa tepat +30 sekali, log terlihat operator. PASS.
- **S5 ambigu:** UNPAID + PENDING nominal harapan sama → `ambiguous`
  2 kandidat, tanpa settlement/masa/pemasukan; force-match operator
  berbukti ke kandidat PENDING settle tepat sekali, kandidat UNPAID
  utuh. PASS (ambigu tetap karantina/operator, tidak auto-settle).
- **S6 UNPAID normal:** match + settle sekali. PASS.
- **S7 alokator:** pemegang PENDING mempertahankan kode tersimpan.
  PASS. Alokasi kode **baru NOT RUN**: snapshot deny-list staging basi
  (`synced_at` 2026-12-11, umur >24 jam) membuat alokator fail-closed
  sebelum memilih kandidat — keadaan lama di luar cakupan Audit54,
  tidak diubah. Himpunan terpakai IN terverifikasi dari diff.
- **S8 resolve-spent operator ke PENDING:** settle tepat sekali. PASS.
- Akhir harness: fixture bersih, outbox+alert tetap 42,
  918/919/920 utuh.

## Regresi terdampak

Regresi kanonis deV2 (salinan suite audit53, pin SHA match/apply
diperbarui ke hash Audit54, assertion tidak dilemahkan):
d20 **170/0**, x4c **108/0**, mt **100/0**, manual-a41 **70/0**,
manual-a42 **11/0**, containment **44/0** → **503 PASS / 0 FAIL**,
sama dengan audit53. Per-row nonfixture **PER-ROW-IDENTIK** awal-akhir,
spent total 73 root `8bbd1571…` sama, karantina 0, effect outbox 0,
alert 42 pending 0, 918/919/920 `logged` 3/3 hash agregat
`c4134a04…` sama, smoke root 302 / notify GET 405 / fence web 403,
flush langsung ditolak fence, tidak ada sisa job container.

## Berkas siap deploy produksi v2New + langkah deploy/smoke

Siap deploy (sesudah uji warganet + persetujuan deploy owner):
`audit54-files/dev2/bayarQR/qris_match.php` (`3f0eb6dc…`) dan
`audit54-files/dev2/bayarQR/qris_apply.php` (`55a341ab…`).
**Prasyarat verifikasi produksi sebelum deploy** (tidak dilakukan di
tugas ini, produksi tidak disentuh): hash berkas produksi saat ini
harus sama dengan hash sebelum di atas; bila berbeda, patch harus
di-port ke isi produksi aktual, bukan ditimpa buta. Periksa juga
handler callback produksi: ia harus mengklaim proforma secara atomik
(predikat status terbuka yang sama) atau setidaknya transisi ke PAID
yang membuat klaim QRIS kalah; bila callback produksi mengkredit
berdasar `payment.status` saja tanpa klaim proforma, perbaikan matcher
ini saja tidak cukup dan callback itu harus diperbaiki dulu.

Langkah deploy yang disarankan:

1. Backup kedua berkas produksi ke direktori backup di luar webroot
   (`.bak-audit54-<tanggal>`), catat SHA256 sebelum.
2. Salin dua berkas final ke `bayarQR/`, owner www-data, mode 644,
   verifikasi SHA256 sesudah = hash di atas, `php -l` bersih.
3. Reset OPcache web bila aktif (request web, bukan CLI).
4. Smoke: root, notify GET 405, halaman bayar proforma UNPAID tampil
   normal; pantau log error PHP dan `qris_notif_log` pada notifikasi
   berikutnya (matched/applied wajar, tidak ada `logged` baru untuk
   nominal berkode yang sah).
5. Rollback bila perlu: kembalikan dua berkas `.bak`, mode 644,
   reset OPcache, smoke ulang. Tidak ada migrasi DB.

## NOT RUN / residual

Deploy produksi, handler callback produksi, alokasi kode baru (deny
snapshot basi), kirim live, merge/pilot/capture/replay: **NOT RUN**.
Status MVP tetap **PARTIAL / RELEASE HOLD**; tidak ada temuan
dinyatakan CLOSED.
