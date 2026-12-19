# Audit75 — Diff registrasi final tersanitasi (satu berkas) + manifest freeze deV2 `57ee5f88…`

**Tanggal:** 16 Desember 2026. Menindaklanjuti review independen
Audit74 `7762238010`: publish diff final tersanitasi + manifest
penuh freeze deV2 baru. Perubahan regex kanonis Audit74, klaim
tepat satu berkas: `functions/router_scope.php`
`4941e9aad8133a564e8c51993194f3e7e046b7de2f5b379d13f004db02336202`
→ `24e48d0e269ae3e328210da5d9c4af74966ed4ebb31be729bd3a8650753d5841`.
Caller `regist/index.php` (`98b97d50…`) dan
`regist/proses_registrasi.php` (`43fd9acc…`) tidak diubah.

Verifikasi Audit75 (lokal, dari artefak Audit74):

- Diff di bawah digenerate ulang dari berkas basis dan berkas
  final Audit74 dengan header tersanitasi
  (`a/functions/router_scope.php` → `b/functions/router_scope.php`,
  tanpa path lokal/host). Patch ter-apply bersih (`patch -p1`)
  ke basis dan menghasilkan hash final persis
  `24e48d0e269ae3e328210da5d9c4af74966ed4ebb31be729bd3a8650753d5841`.
- Manifest freeze sebelumnya Audit73
  `b25183bf1d03df111f854f65d24c732961675816c257080a83a018bb6d64cc65`
  (31 berkas) vs manifest freeze baru
  `57ee5f8898492b48aca3bda8f482e47d96968ca337a4d3369c8d1060bd8da35c`
  (31 berkas, berkas pendamping `audit75-manifest-deV2.txt`):
  diff manifest tepat **satu baris**, yaitu hash
  `functions/router_scope.php` di atas; 30 hash lain identik.
- `sha256sum -c` manifest atas webroot staging deV2 live
  16 Desember 2026: **31/31 OK**.
- Scan secret atas diff tersanitasi + manifest: **0 kemunculan**
  pola password/secret/token/api-key/private-key/bearer;
  0 path lokal/host. Tidak ada data pelanggan.

Isi perubahan: satu helper bersama
`rs_registrationCanonicalAmount()` dengan pola full-string
`/\A(0|[1-9][0-9]{0,7})\z/` menggantikan pola lama
`/^(0|[1-9][0-9]*)$/` di tiga titik (comment katalog,
POST tagihan/biaya, dropdown katalog): menolak newline/CRLF
akhir dan nominal >99.999.999 (maksimum 8 digit, selaras
`decimal(10,2)`) sebelum cast, di helper maupun dropdown.

```diff
--- a/functions/router_scope.php
+++ b/functions/router_scope.php
@@ -362,6 +362,17 @@
     return $insertId;
 }
 
+// Audit74: nominal kanonis full-string. Pola lama /^...$/ tanpa
+// modifier D menerima newline final ("159000\n") dan katalog
+// overflow (> batas decimal(10,2) proforma/payment 99.999.999,99,
+// termasuk cast (int) jenuh PHP_INT_MAX) ikut diterima/ditawarkan.
+// \A...\z menuntut seluruh string, dan maksimum 8 digit menolak
+// >99.999.999 sebelum cast, di helper maupun dropdown katalog.
+function rs_registrationCanonicalAmount($v): bool
+{
+    return is_string($v) && preg_match('/\A(0|[1-9][0-9]{0,7})\z/', $v) === 1;
+}
+
 // Audit73 (review Audit72 7756404799): integritas harga registrasi.
 // Sebelumnya kedua caller mempercaya POST layanan/tagihan/
 // biaya_instalasi: publik bisa mendaftar paket apa pun dengan
@@ -408,7 +419,7 @@
         return $reject('Layanan tidak dikenal. Silakan pilih layanan dari daftar.');
     }
     $comment = trim((string)($rows[0]['comment'] ?? ''));
-    if (preg_match('/^(0|[1-9][0-9]*)$/', $comment) !== 1) {
+    if (!rs_registrationCanonicalAmount($comment)) {
         // Harga katalog kosong/bukan angka/negatif: fail-closed,
         // jangan menebak harga dari POST.
         return $reject('Harga layanan tidak terdaftar. Hubungi super administrator.');
@@ -419,7 +430,7 @@
     }
     $biaya = ($layanan === 'Family 3Mbps') ? 350000 : 0;
     $kanonis = static function ($v): bool {
-        return is_string($v) && preg_match('/^(0|[1-9][0-9]*)$/', $v) === 1;
+        return rs_registrationCanonicalAmount($v);
     };
     if (!$kanonis($postTagihan) || (int)$postTagihan !== $harga) {
         return $reject('Tagihan tidak sesuai harga layanan. Muat ulang halaman lalu coba lagi.');
@@ -453,7 +464,7 @@
         $comment = trim((string)($r['comment'] ?? ''));
         if ($counts[$name] !== 1
             || in_array($name, ['default', 'default-encryption', 'ISOLIR'], true)
-            || preg_match('/^(0|[1-9][0-9]*)$/', $comment) !== 1
+            || !rs_registrationCanonicalAmount($comment)
             || ($publik && (int)$comment <= 0)) {
             continue;
         }
```

Manifest penuh (hash per berkas, 31 berkas) ada di berkas
pendamping `audit75-manifest-deV2.txt`, sha256 berkas manifest
itu sendiri
`57ee5f8898492b48aca3bda8f482e47d96968ca337a4d3369c8d1060bd8da35c`.
