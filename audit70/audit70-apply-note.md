# Audit70 Jalur 1 — Guard `apply_note` warganet staging: bukti pemenang tidak lagi ditimpa containment, regresi kanonis warganet 639/0 atas freeze baru `40db6c8b…`

**Tanggal:** 16 Desember 2026, 03:04–03:18 WIB. **Lingkup:**
staging warganet saja (laptopgrt2, container `warganet-staging`),
menindaklanjuti review independen `review-7747962626.txt` butir
regresi Warganet 638/1: "fix minimal guard preserving
winner/settled apply_note and append containment reason only to
eligible unresolved event; assert no second credit, no overwrite
of winning evidence, refreeze and rerun affected + final canonical
WG". **Tanpa produksi, merge, pilot, capture, kirim live, atau
charge.** Log **918/919/920 lestari**, **containment hardcode ON**
tetap, checkout Midtrans tetap **OFF** (`checkout_env=0` awal dan
akhir), B14/CAPTURE tidak disentuh. Status keseluruhan tetap
**HOLD preflight** — perbaikan ini menutup FAIL 638/1, bukan izin
port/merge/deploy produksi.

## 1) Akar masalah

Di `paylist/paylist_match.php`, fungsi `paylist_rematch_log()`:
cabang containment B hardcode ON (audit68) menulis
`apply_note = 'containment B: rematch otomatis dikarantina …'`
tanpa syarat, menimpa catatan yang sudah ada. Pada skenario
`d20-release`, baris repost yang ditahan D20 ber-catatan "diduga
pembayaran ganda (D20): sidik sama dengan pembayaran log #… yang
sudah diterapkan …"; rematch operator lalu kode-birth di bawah
containment menimpa catatan itu, sehingga identitas log pemenang
hilang dari baris. Jalur uang tidak berubah (nol kredit, invoice
tetap UNPAID sampai pelunasan manual), tetapi jejak audit finansial
operator hilang — FAIL deterministik 638/1 audit69.

## 2) Perbaikan minimal (1 berkas, staging saja)

`paylist/paylist_match.php`:
`f3fad6404ac39b41ce48fadae7b8096ea9f3f6c53effb7b19a3a18e2af604c38`
→
`fd15acc6d86fd7a11d7e2f57458e8238cc1f4e14202c28bc1246b51bd152a057`.

- SELECT rematch kini ikut membaca `apply_note` (baris terkunci
  `FOR UPDATE` seperti sebelumnya).
- Cabang containment hanya tercapai event **belum selesai yang
  eligible**: `applied_at IS NULL`, bukan spent, status
  `logged`/`ambiguous`/`matched`. Baris settled (`applied_at`
  terisi), spent, dan status lain sudah `return` sebelum cabang
  ini **tanpa menyentuh catatan** — perilaku lama dipertahankan
  dan kini dibuktikan assert §3.
- Catatan lama non-kosong **tidak ditimpa**: alasan containment
  di-append sesudahnya
  (` | containment B: rematch dikarantina (pemicu …) — lepas
  manual berbukti saja`), **sekali saja** — rematch/kode-birth
  berikutnya menemukan penanda `containment B` dan membiarkan
  catatan sama persis (idempoten, tidak tumbuh).
- Batas kolom `varchar(255)` dihormati: awalan bukti pemenang
  dipertahankan, suffix containment utuh, total ≤255. Konsekuensi
  apa adanya: catatan D20 sepanjang ±226 karakter kehilangan ekor
  panduan ("; lunasi manual di finance …") saat suffix ditambah;
  identitas pemenang (`diduga pembayaran ganda (D20)` + `log #…`)
  dan alasan containment tetap terbaca penuh.
- Catatan kosong menerima teks containment utuh seperti sebelumnya
  (kompatibel operator).
- UPDATE diperketat sebagai pertahanan berlapis:
  `WHERE id = ? AND applied_at IS NULL AND spent_of_log_id IS NULL
  AND match_status IN ('logged','ambiguous','matched')`.
- Containment tetap hardcode ON; tidak ada perubahan gate, matcher,
  apply, notify, atau jalur uang.

Deploy staging 03:07 WIB: intent deploy dipegang selama pasang
(cron staging dilewati, bukan dimatikan); hash basis diverifikasi
persis sebelum ubah; backup `.bak` **di luar webroot**
`/usr/local/app/app-warganet-staging/backup-audit70-20261216/paylist_match.php.bak`
mode 600, SHA256 = basis `f3fad640…`; `php -l` bersih sebelum dan
sesudah; pasang atomik (tmp + `mv`) mode 644 root:root; hash host
= hash container = `fd15acc6…`; smoke root 302, notify GET 405;
918/919/920 `logged`/`applied_at` NULL sebelum dan sesudah.
Percobaan pertama berhenti sebelum mutasi karena fence job cron
sedang aktif; diulang sesudah fence lepas — tidak ada fence yang
dibersihkan paksa.

## 3) Assert terarah guard — 16 PASS / 0 FAIL

Fixture log saja prefix `A70` di staging (tanpa payment/pelanggan,
dibersihkan sesudahnya), 03:08 WIB:

- Baris tertahan ber-catatan D20: rematch → containment,
  `applied=false`; bukti pemenang utuh di awalan, alasan
  containment ter-append dengan pemicu, catatan ≤255, baris tetap
  `logged` belum diterapkan bukan spent.
- Rematch kedua (pemicu `kode-birth`): catatan **sama persis**,
  penanda containment hanya sekali.
- Baris settled: rematch ditolak, `apply_note` **utuh persis**.
- Baris spent: rematch ditolak, `apply_note` **utuh persis**.
- Baris catatan kosong: menerima teks containment utuh.
- **Tanpa kredit kedua:** jumlah `pemasukan` tidak berubah.
- 918/919/920 lestari; fixture A70 bersih.

## 4) Refreeze manifest + regresi

Freeze warganet 25 berkas (daftar sama dengan probe audit69):
`8e9e0b7d28fb287466096ff59d6432a08958a5949d4b034695e36f4da281cba4`
→
**`40db6c8b5c7cccaa10cb5111c71b2a16f9f1d0c9af7fb9d0ed3db47bcade0864`**,
hanya `paylist/paylist_match.php` yang berubah
(`f3fad640…` → `fd15acc6…`); 24 berkas lain identik dengan probe
audit69. Manifest awal dan akhir run identik persis. Pin
`SHA_MATCH` pada tiga drive wg (d20, cross, x4c) diperbarui ke
hash baru di salinan suite audit70; assertion harness tidak diubah.

Rerun terdampak d20: **179 PASS / 0 FAIL** (sebelumnya 178/1).
Catatan akhir `d20-release` kini:
"diduga pembayaran ganda (D20): sidik sama dengan pembayaran
log #9604 yang sudah diterapkan di luar jendela 72 jam
(notif_time berbeda) — ditahan untuk tinjauan operator |
containment B: rematch dikarantina (pemicu A36D20-uji) — lepas
manual berbukti saja" — assertion identitas pemenang PASS,
pemasukan tepat 2 (pemenang + manual finance), invoice baru tetap
UNPAID sampai pelunasan manual.

Regresi kanonis final warganet 03:11:30–03:17:02 WIB atas freeze
`40db6c8b…`:

| Suite | Hasil |
|---|---|
| d20 | 179/0 |
| cross | 97/0 |
| x4c | 132/0 |
| mt | 82/0 |
| manual-a41 | 62/0 |
| manual-a42 | 43/0 |
| containment (fence a44) | 44/0 |
| **Total** | **639 PASS / 0 FAIL** |

State awal–akhir identik: 918/919/920 `logged`/`applied_at` NULL
(hash agregat `c4134a04…` sama), klaim non-fixture [45,
92420683496], effect outbox 0, alert outbox 38, `alert_enabled=0`,
per-row non-fixture identik, fence akhir absen, tidak ada sisa job
container, flush langsung tetap `FENCE-REFUSED`, smoke root 302 /
notify GET 405 / fence web 403. Dicatat apa adanya: uptime
container `warganet-staging` teramati reset di tengah jendela run
(Up 35 menit pukul 03:10 → Up 6 menit pukul 03:18, bukan dari
pekerjaan ini); hash freeze awal–akhir tetap sama dan seluruh
suite lulus, checkout tetap OFF.

## 5) Kesimpulan

FAIL deterministik 638/1 audit69 **tertutup di staging**:
bukti pemenang/settled tidak lagi ditimpa containment, alasan
containment hanya ter-append pada event belum selesai yang
eligible, tanpa kredit kedua, dan regresi kanonis warganet
**639/0** atas freeze baru **`40db6c8b…`**
(`paylist_match.php` `fd15acc6…`). Freeze lama `8e9e0b7d…` tidak
lagi berlaku untuk warganet; setiap port/review berikutnya harus
mengacu hash baru ini. Produksi tidak dimutasi, 918/919/920
lestari, containment ON, checkout OFF. Gerbang lain audit69
(review SQL, deny/merchant bootstrap, jadwal jendela, BANGKA)
tidak berubah oleh pekerjaan ini — tetap **HOLD preflight, bukan
RELEASE APPROVED**.

Artefak lokal (tidak diterbitkan): `audit70-apply-work/`
(patch, diff, assert, suite salinan, log deploy/assert/rerun/
kanonis/probe, manifest freeze).
