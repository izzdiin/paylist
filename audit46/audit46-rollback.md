# Audit46 — Rollback alat deploy off-by-one diperbaiki + uji kegagalan tiap tahap (staging saja)

**Tanggal:** 13 Des 2026 11:17–12:04 WIB. **Referensi:** re-audit
ChatGPT PR #8 komentar 7665744082 (P1 rollback deploy off-by-one),
insiden audit44 (`audit44.md` §1, `audit44-d21.md` §2), branch review
`fix/mvp-p1-legacy` head `886d26a1`. **Lingkup:** STAGING kedua
billing saja: warganet staging (laptopgrt2, container
`warganet-staging` :3110) dan deV2 (stbjkt, container `deV2` :4600).
Tanpa produksi, merge, pilot, capture, replay antrean lama, kirim
WA/email/router live. Status keseluruhan tetap **PARTIAL / RELEASE
HOLD**; berkas ini bukan GO. Posting GitHub tugas koordinator,
tidak dilakukan di sini.

Source alat sebelum/sesudah, patch script, drive, probe, fixture,
log mentah (termasuk run gagal run1/run2 warganet), dan diff penuh
di `audit46-work/rollback/`; manifest SHA di
`audit46-work/rollback/MANIFEST.tsv`. Diff penuh juga dilampirkan
di akhir berkas ini.

## Hasil

| Item | Hasil |
|---|---|
| Akar off-by-one ditemukan + kontrol negatif reproduksi | **PASS** (simulasi lokal alat lama persis SHA terpasang) |
| Perbaikan terpasang kedua host staging | **PASS** alat `c41966a7…` → `8960a6b9…`, `.bak` lama di luar webroot |
| Drive uji kegagalan tiap tahap warganet staging | **PASS 168, FAIL 0** (run3; run1/run2 gagal dipertahankan, lihat §4) |
| Drive uji kegagalan tiap tahap deV2 | **PASS 168, FAIL 0** |
| Hash berkas/config persis pra-deploy sesudah tiap rollback | **PASS** kedua billing, termasuk already-patched parsial |
| Fence + aset rollback dipertahankan sampai terverifikasi | **PASS**, termasuk aset rusak → `ROLLBACK-TIDAK-LENGKAP` jujur |
| Data pembayaran/antrean + log 918/919/920 `logged` | **PASS** identik awal–akhir kedua billing |
| php -l www-data / bash -n | **PASS** bersih |

State awal dan akhir identik selama drive final masing-masing
billing: log 918/919/920 `logged` 3/3, `applied_at` NULL, hash
`c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`;
warganet klaim nonfixture `[61,"115932722886"]`, effect outbox 0,
alert outbox 34 (`pending=2,failed=6,cancelled=26`; naik dari 32
audit44 oleh pekerjaan staging lain sebelum drive ini, tidak
berubah selama drive), prov 0; deV2 spent 73, effect outbox 0,
alert outbox 42 (pending 0), prov 0. Fence/intent akhir absen,
fixture dibersihkan, tidak ada sisa job container, smoke root
`-L` 200, fence web 403 kedua billing.

## 1) Alat yang dimaksud dan akar masalah

Alat deploy staging adalah `/usr/local/bin/paylist-staging-deploy.sh`
di kedua host (singlewriter + fence + ack, basis audit35/38/39),
SHA awal identik `c41966a73cedcb10dd2ed895c8b9829a72118cc18b05d2a02b2d193b6c6bc578`,
sama dengan salinan terbit `audit44-work/host-wg/`.

Akar off-by-one di `rollback()` baris 339 versi lama:

```bash
local i="${DEPLOYED_IDX[$k]}" rel="${RELS[$i]}" name="${RELS[$i]##*/}"
```

Dalam satu pernyataan `local`, semua ekspansi memakai nilai lama:
`rel`/`name` diekspansi dari `$i` sisa iterasi sebelumnya, bukan
`i` yang baru di-assign. Akibatnya jalur live bergeser satu berkas
relatif terhadap `.bak` dan basis yang diverifikasi: berkas
terakhir dipulihkan dua kali, berkas pertama tidak pernah
dipulihkan (insiden audit44: `worker_supervisor.php` tertinggal
patch), dan verifikasi `sha == EXPECTS[$i]` membandingkan isi
berkas yang salah terhadap basis berkas lain sehingga mencetak
"sha kembali basis = ya" palsu dan `ROLLBACK-OK` bohong.

**Kontrol negatif** (`logs/local-negatif-lama.log`, simulasi lokal
`--local-root` dengan alat lama persis SHA terpasang, 6 berkas
fixture termasuk `config.php` + `sub/config.php` same-basename,
format `--smoke-url` salah persis insiden audit44): deploy rc1,
rollback mencetak berkas terakhir dua kali, `ROLLBACK-OK`, tetapi
hash pasca-rollback **keenam berkas tidak kembali basis**: f1
tertinggal v2, f2 berisi basis f1, f3 basis f2, dan seterusnya
bergeser satu. Reproduksi persis pola insiden.

## 2) Perbaikan (source/diff)

Alat diperbaiki SHA
`8960a6b9b47699d986b70ceca428aa66dee7d88ea58146e78f2f73abb6dec4aa`,
terpasang di kedua host di bawah intent+flock+fence-absen
terverifikasi, backup `.bak` alat lama di luar webroot
(`backup-audit46-rollback-20261213/` mode 700 di masing-masing
host, sha persis `c41966a7…`), `bash -n` bersih. Perubahan
(diff penuh di lampiran, dibuat `make-patch.py` berjangkar tunggal
dari salinan lama):

1. **Inti:** `local i=…`, `local rel=…`, `local name=…` dipisah
   pernyataan berurutan; `dir` diturunkan dari `rel`.
2. **Pendaftaran rollback sebelum rename:** berkas didaftarkan ke
   daftar rollback tepat sebelum rename atomik, sehingga kegagalan
   rename/verifikasi sesudah rename (sha/mode) ikut memulihkan
   berkas itu. Sebelumnya pendaftaran sesudah verifikasi membuat
   berkas gagal-verifikasi tertinggal live.
3. **Aset `.bak` diverifikasi sebelum menimpa live:** sha aset
   wajib sama basis; aset hilang/rusak → live tidak ditimpa,
   `ROLLBACK-TIDAK-LENGKAP`, fence+aset dipertahankan sampai
   pemulihan manual terverifikasi (exit abnormal tanpa ack).
4. **Verifikasi hasil rollback** sha **dan** mode/owner
   `644 www-data:www-data` (mode container).
5. **Validasi format `--smoke-url`/`--auth-probe`** (`url:code`,
   code 3 digit) dan `--inject-fail-at` sebelum intent/lock/
   fence/tulisan apa pun: format salah pemicu insiden kini
   ditolak rc2 tanpa menyentuh live/fence.
6. **Nama `.bak` unik per indeks spec:** fallback tabrakan memuat
   `-$$-<indeks>-<n>`. Dua berkas same-basename dalam satu run
   sebelumnya berbagi nama fallback `-$$` yang sama sehingga
   backup berkas kedua gagal sha (terbukti drive warganet run2,
   §4); kini unik.
7. Rollback membersihkan temp `/tmp/a35-*.new/.rb` container
   untuk semua berkas spec, bukan hanya yang ter-deploy.
8. Titik injeksi uji diperluas per tahap + indeks berkas spec
   1-based: `backup|stage|preflight|prerename|postrename|smoke|
   rollback-asset[:N]` (sebelumnya hanya `preflight|prerename`
   tanpa indeks; nilai tak dikenal sebelumnya diam-diam tidak
   pernah terpicu, kini ditolak rc2). Injeksi hanya menyebabkan
   kegagalan+rollback; tanpa flag tidak pernah jalan.
9. `die()` mencetak pesan saja (sebelumnya ikut mencetak kode
   keluar).

Tidak diubah: `paylist-run-lib.sh` (`83a5990a…`),
`paylist_fence.php` (`c9c8487c…` kedua billing), `db_config.php`
(hash tidak berubah selama drive; prefix warganet `41fa89720b7c`,
deV2 `18c862834a48`).

## 3) Uji kegagalan tiap tahap di staging (drive 168/0 ×2)

Drive `drive-a46-rollback.sh` yang sama di kedua host, fixture
sintetis 6 berkas `a46rb/` (f1–f4, `config.php` include-safe,
`sub/config.php` same-basename) di `paylist/` warganet dan
`bayarQR/` deV2, dibersihkan di akhir. Tiap kasus memeriksa:
rc alat, baris rollback unik sejumlah berkas ter-deploy, hash
keenam berkas persis pra-deploy, mode/owner 644 www-data, temp
stage/rollback absen, aset `.bak` basis dipertahankan di luar
webroot, fence kotor dipertahankan sesudah gagal lalu
clear-verify isolasi+rekonsiliasi, dan state
pembayaran/antrean/log918 identik.

| Tahap/kasus | Hasil kedua billing |
|---|---|
| install-new v1 + smoke fixture 200 | rc0, fence ack-dibersihkan |
| `--smoke-url` malformed (pemicu insiden) | rc2 sebelum tulisan/fence, hash utuh |
| Injeksi sesudah backup B1 berkas ke-3 | rc1, rollback 2 berkas, hash persis v1 |
| Injeksi sesudah stage B2 berkas ke-3 | rc1, rollback 2, temp bersih |
| Injeksi preflight B3 berkas ke-3 | rc1, rollback 2 |
| Injeksi prerename berkas ke-3 | rc1, rollback 2 |
| Injeksi postrename berkas ke-3 | rc1, rollback 3 (termasuk berkas gagal) |
| Injeksi smoke Fase C (6 berkas) | rc1, rollback 6 unik urutan terbalik persis, f1 terakhir |
| Deploy selagi fence kotor | rc6 `FENCE-REFUSED`, hash utuh |
| Smoke kode salah nyata (harap 201, dapat 200) | rc1, rollback 6 |
| Patch sintaks PHP rusak berkas ke-3 | rc1 gerbang `php -l` www-data, rollback 2 |
| SHA basis mismatch Fase A | rc4 tanpa tulisan, fence ack-dibersihkan |
| Lock dipegang penulis lain | rc3 `LOCK-BUSY`, hash utuh |
| Already-patched parsial (f1=v2, sisa v1) + injeksi smoke | rc1, rollback 5, hash persis pra-deploy (f1 tetap v2) |
| install-new smoke salah / postrename:2 | rc1, berkas baru dihapus kembali absen |
| Aset `.bak` dirusak tepat sebelum rollback | rc1 `ROLLBACK-TIDAK-LENGKAP`, live berkas itu tidak ditimpa aset rusak, berkas lain kembali v1, fence+aset rusak dipertahankan, pemulihan manual terverifikasi hash+mode di bawah intent+flock selagi fence masih kotor, baru clear-verify |
| Deploy sukses v2 → kembali v1 (same-basename) | rc0/rc0, aset `.bak` basis dipertahankan |
| php -l www-data fixture+fence, bash -n alat | bersih |

Fence hanya dibersihkan lewat ack terverifikasi (sukses/rc4
tanpa tulisan) atau clear-verify isolasi+rekonsiliasi sesudah
hash terverifikasi; tidak ada clear dari ketiadaan. Aset `.bak`
tidak pernah dihapus alat; daftar aset akhir tercatat di log
drive masing-masing host.

## 4) Run gagal yang dipertahankan (jujur)

- **Warganet run1** (`logs/drive-wg-run1.log`, 57 PASS/96 FAIL,
  dihentikan operator): pekerjaan staging lain berjalan bersamaan
  di laptopgrt2 memegang lock singlewriter dan mengubah
  klaim/antrean sesaat; alat menolak bersih `LOCK-BUSY` tanpa
  tulisan, fixture tidak terpasang. Drive dihentikan, fence
  generation 1867 di-clear-verify, fixture dibersihkan, state
  kembali klaim 61/effect 0/prov 0/log918 `logged`. Alat
  diperbaiki v1 (`03950b35…`) sudah terpasang pada run ini dengan
  `.bak` orig utuh.
- **Warganet run2** (`logs/drive-wg-run2.log`, 149 PASS/11 FAIL,
  dihentikan operator di cleanup): menemukan dua cacat nyata
  yang kemudian diperbaiki di §2 butir 6–7 (tabrakan nama `.bak`
  same-basename membuat deploy kembali v1 gagal rc1 dengan
  rollback 5 berkas benar; temp `/tmp` berkas gagal pre-rename
  tertinggal) plus assertion aset parsial drive yang salah.
  Fence generation 1896 di-clear-verify, fixture dibersihkan.
- Run final warganet run3 dan deV2 run1 di atas memakai alat
  `8960a6b9…` yang sama persis di kedua host.

## NOT RUN / residual jujur

- Produksi/merge/pilot/capture/replay antrean lama, kirim
  WA/email/router live, D17/response-loss Android, build APK:
  **NOT RUN**, tidak diotorisasi. D19 owner-handled.
- Kill paksa alat deploy di tengah rollback (SIGKILL host/container)
  **NOT RUN** tahap ini; jalur fence kotor tanpa ack untuk exit
  abnormal terbukti injeksi/aset rusak, dan clear hanya
  ack-recovery/clear-verify, tetapi interupsi di tengah
  `rollback()` sendiri belum disimulasikan.
- Regresi konsolidasi lama (D20/cross/x4c/MT/audit41–44)
  **NOT RUN** tahap ini; perubahan hanya alat deploy host, bukan
  source billing, tetapi harness lama yang mendeploy lewat alat
  ini berikutnya akan memakai versi diperbaiki.
- Root host yang menulis langsung di luar alat/fence tetap tidak
  bisa dicegah; aset `.bak` fixture audit46 menumpuk di direktori
  backup staging (dipertahankan sengaja sebagai aset rollback,
  pembersihan butuh izin owner per item).
- Alert outbox warganet 34 pending 2 adalah state sebelum drive
  (pekerjaan staging lain); tidak disentuh/dikirim di sini.

Mohon **re-audit independen terarah** atas perbaikan rollback
alat deploy ini (akar `local` satu pernyataan, pendaftaran
sebelum rename, verifikasi aset/mode, validasi smoke, nama `.bak`
unik) dan bukti drive 168/0 kedua billing. Tanpa
GO/merge/produksi/pilot/capture sampai owner memutuskan. Status
**PARTIAL / RELEASE HOLD**.

## Lampiran: diff penuh alat deploy (`c41966a7…` → `8960a6b9…`)

```diff
--- paylist-staging-deploy.sh.orig	2026-12-13 04:19:52.521745052 +0000
+++ paylist-staging-deploy.sh	2026-12-13 04:38:05.337242219 +0000
@@ -1,4 +1,5 @@
 #!/bin/bash
+# Audit46 P1 — rollback off-by-one diperbaiki (lihat rollback()):
 # Audit39-P1 D21 — deploy staging single-writer + FENCE + ACK
 # (basis Audit38-D21)
 # (deV2 + warganet staging). Basis audit35-singlewriter.sh.
@@ -79,6 +80,7 @@
 NO_SMOKE=0
 ALLOW_NO_PHP=0
 INJECT_FAIL_AT=""
+INJECT_FAIL_INDEX=0
 HOLD=0
 SMOKE_URLS=()
 AUTH_PROBE=""
@@ -98,7 +100,7 @@
   . /usr/local/bin/paylist-run-lib.sh
 fi
 
-die() { echo "GAGAL: $*" >&2; exit "${2:-1}"; }
+die() { echo "GAGAL: $1" >&2; exit "${2:-1}"; }
 
 while [ $# -gt 0 ]; do
   case "$1" in
@@ -131,6 +133,37 @@
 if [ -z "$CONTAINER" ] && [ -z "$LOCAL_ROOT" ]; then die "isi salah satu: --container NAMA atau --local-root DIR" 2; fi
 if [ -n "$CONTAINER" ] && [ -z "$FENCE_PHP" ]; then die "mode container wajib --fence-php PATH (fence persisten Audit38-D21)" 2; fi
 
+# 0a0. Validasi format smoke/auth-probe (url:code, code 3 digit) dan
+# --inject-fail-at SEBELUM intent/lock/fence/tulisan apa pun. Format
+# smoke salah adalah pemicu insiden rollback audit44; kini ditolak
+# exit 2 tanpa menyentuh live/fence.
+for u in "${SMOKE_URLS[@]}" ${AUTH_PROBE:+"$AUTH_PROBE"}; do
+  case "$u" in
+    http://*:[0-9][0-9][0-9]|https://*:[0-9][0-9][0-9]) ;;
+    *) die "format --smoke-url/--auth-probe harus url:code (code 3 digit), diberi: $u" 2;;
+  esac
+done
+if [ -n "$INJECT_FAIL_AT" ]; then
+  case "$INJECT_FAIL_AT" in
+    *:*)
+      INJECT_FAIL_INDEX="${INJECT_FAIL_AT##*:}"
+      INJECT_FAIL_AT="${INJECT_FAIL_AT%:*}"
+      case "$INJECT_FAIL_INDEX" in ''|*[!0-9]*) die "--inject-fail-at indeks harus angka 1-based: $INJECT_FAIL_AT:$INJECT_FAIL_INDEX" 2;; esac
+      [ "$INJECT_FAIL_INDEX" -ge 1 ] || die "--inject-fail-at indeks harus >= 1" 2
+      ;;
+  esac
+  case "$INJECT_FAIL_AT" in
+    backup|stage|preflight|prerename|postrename|smoke|rollback-asset) ;;
+    *) die "--inject-fail-at tidak dikenal: $INJECT_FAIL_AT (backup|stage|preflight|prerename|postrename|smoke|rollback-asset, opsional :indeks-1based)" 2;;
+  esac
+fi
+# inject_hit TAHAP INDEKS_SPEC_0BASED -> 0 bila injeksi berlaku di titik ini.
+inject_hit() {
+  [ "$INJECT_FAIL_AT" = "$1" ] || return 1
+  [ "$INJECT_FAIL_INDEX" -eq 0 ] && return 0
+  [ "$INJECT_FAIL_INDEX" -eq $(($2 + 1)) ]
+}
+
 # 0a. Tolak jalan di dalam container: lock harus di host.
 if [ -f /.dockerenv ]; then
   die "DITOLAK: skrip ini jalan di dalam container — lock harus dipegang di HOST (cron worker jalan di host)" 2
@@ -333,14 +366,30 @@
     local r="${RELS[$i]}" n="${RELS[$i]##*/}" d="${RELS[$i]%/*}"
     [ "$d" = "$r" ] && d=""
     c_rm_f "$(c_path "${d:+$d/}.${n}.a35tmp")"
+    if [ -n "$CONTAINER" ]; then
+      docker exec "$CONTAINER" rm -f "/tmp/a35-${n}.new" "/tmp/a35-${n}.rb" 2>/dev/null || true
+    fi
   done
   local ok=1
   for ((k=${#DEPLOYED_IDX[@]}-1; k>=0; k--)); do
-    local i="${DEPLOYED_IDX[$k]}" rel="${RELS[$i]}" name="${RELS[$i]##*/}"
-    local dir="${RELS[$i]%/*}"; [ "$dir" = "$rel" ] && dir=""
+    # Audit46 (akar off-by-one audit44): i WAJIB di-assign pada
+    # pernyataan local TERPISAH sebelum rel/name diekspansi. Dalam
+    # satu pernyataan `local i=... rel="${RELS[$i]}"`, ekspansi $i
+    # memakai nilai LAMA (sisa loop sebelumnya), sehingga rel/name
+    # bergeser satu berkas: berkas pertama tidak pernah dipulihkan
+    # dan verifikasi membandingkan sha terhadap basis berkas lain
+    # lalu mengklaim "ya" palsu (ROLLBACK-OK bohong).
+    local i="${DEPLOYED_IDX[$k]}"
+    local rel="${RELS[$i]}"
+    local name="${rel##*/}"
+    local dir="${rel%/*}"; [ "$dir" = "$rel" ] && dir=""
     local live="$(c_path "$rel")"
     local tmp="$(c_path "${dir:+$dir/}.${name}.a35tmp")"
     local bak="${DEPLOYED_BAK[$k]}"
+    # Bersihkan sisa temp patch/rollback di /tmp container.
+    if [ -n "$CONTAINER" ]; then
+      docker exec "$CONTAINER" rm -f "/tmp/a35-${name}.new" "/tmp/a35-${name}.rb" 2>/dev/null || true
+    fi
     if [ -z "$bak" ]; then
       # install-new: tidak ada live sebelumnya — hapus berkas baru.
       c_rm_f "$live"
@@ -348,6 +397,15 @@
       else echo "  rollback $rel: berkas baru dihapus (kembali belum ada)"; fi
       continue
     fi
+    # Aset rollback diverifikasi SEBELUM menimpa live: .bak hilang/
+    # rusak tidak boleh menimpa live; aset + fence dipertahankan
+    # (exit abnormal tanpa ack) sampai pemulihan manual terverifikasi.
+    local bs; bs="$(sha256sum "$bak" 2>/dev/null | cut -d' ' -f1)" || bs=""
+    if [ "$bs" != "${EXPECTS[$i]}" ]; then
+      echo "  rollback $rel: aset .bak sha != basis (${bs:-hilang}) — live TIDAK ditimpa, aset dipertahankan, PERLU PENANGANAN MANUAL"
+      ok=0
+      continue
+    fi
     if [ -n "$CONTAINER" ]; then
       docker cp "$bak" "$CONTAINER:/tmp/a35-${name}.rb" && \
       docker exec "$CONTAINER" sh -c "cp /tmp/a35-${name}.rb \"\$1\" && chown $OWNER \"\$1\" && chmod 644 \"\$1\" && mv \"\$1\" \"\$2\" && rm -f /tmp/a35-${name}.rb" _ "$tmp" "$live" || ok=0
@@ -355,11 +413,33 @@
       cp "$bak" "$tmp" && chown "$OWNER" "$tmp" && chmod 644 "$tmp" && mv "$tmp" "$live" || ok=0
     fi
     local rs; rs="$(c_sha "$live")" || rs="?"
-    if [ "$rs" = "${EXPECTS[$i]}" ]; then echo "  rollback $rel: sha kembali basis = ya"; else echo "  rollback $rel: sha kembali basis = TIDAK ($rs) — PERLU PENANGANAN MANUAL"; ok=0; fi
+    local st; st="$(c_stat "$live")" || st="?"
+    if [ "$rs" != "${EXPECTS[$i]}" ]; then
+      echo "  rollback $rel: sha kembali basis = TIDAK ($rs) — PERLU PENANGANAN MANUAL"; ok=0
+    elif [ -n "$CONTAINER" ] && [ "$st" != "644 www-data:www-data" ]; then
+      echo "  rollback $rel: sha kembali basis = ya TAPI mode/owner $st bukan 644 www-data:www-data — PERLU PENANGANAN MANUAL"; ok=0
+    else
+      echo "  rollback $rel: sha kembali basis = ya mode/owner $st"
+    fi
   done
   [ "$ok" -eq 1 ] && echo "ROLLBACK-OK" || echo "ROLLBACK-TIDAK-LENGKAP"
 }
-fail() { echo "GAGAL: $*"; rollback; exit 1; }
+fail() {
+  echo "GAGAL: $*"
+  # Injeksi uji saja: rusak aset .bak berkas spec ke-N tepat sebelum
+  # rollback, membuktikan rollback menolak aset tak terverifikasi dan
+  # fence/aset dipertahankan. Tanpa flag ini tidak pernah jalan.
+  if [ "$INJECT_FAIL_AT" = "rollback-asset" ] && [ "${#DEPLOYED_BAK[@]}" -gt 0 ]; then
+    local bi=0
+    [ "$INJECT_FAIL_INDEX" -ge 1 ] && bi=$((INJECT_FAIL_INDEX - 1))
+    if [ -n "${DEPLOYED_BAK[$bi]:-}" ]; then
+      echo "INJEKSI-UJI: merusak aset rollback ${DEPLOYED_BAK[$bi]}"
+      printf 'a46-injeksi-aset-rusak\n' > "${DEPLOYED_BAK[$bi]}"
+    fi
+  fi
+  rollback
+  exit 1
+}
 
 for i in "${!RELS[@]}"; do
   [ "${ALREADY[$i]}" -eq 1 ] && continue
@@ -372,10 +452,14 @@
   if [ "$MODE" = "deploy" ]; then
     # B1. Backup .bak di LUAR webroot; jangan timpa backup run lain yang sha-nya beda.
     bak="$BACKUP_DIR/${name}.bak-$(date +%Y%m%d)-$BAK_TAG"
-    if [ -f "$bak" ]; then
+    bak_n=0
+    while [ -f "$bak" ]; do
       bs="$(sha256sum "$bak" | cut -d' ' -f1)"
-      if [ "$bs" != "${LIVE_SHAS[$i]}" ]; then bak="$BACKUP_DIR/${name}.bak-$(date +%Y%m%d)-$BAK_TAG-$$"; echo "  [B1] nama .bak sudah ada milik lain — pakai $bak"; fi
-    fi
+      [ "$bs" = "${LIVE_SHAS[$i]}" ] && break
+      bak_n=$((bak_n + 1))
+      bak="$BACKUP_DIR/${name}.bak-$(date +%Y%m%d)-$BAK_TAG-$$-$i-$bak_n"
+      echo "  [B1] nama .bak sudah ada milik lain — pakai $bak"
+    done
     if [ ! -f "$bak" ]; then
       if [ -n "$CONTAINER" ]; then docker cp "$CONTAINER:$live" "$bak" || fail "docker cp backup gagal untuk $rel"; else cp "$live" "$bak" || fail "cp backup gagal untuk $rel"; fi
     fi
@@ -385,6 +469,7 @@
   else
     echo "  [B1] install-new: tanpa .bak (tidak ada live sebelumnya; rollback = hapus berkas)"
   fi
+  if inject_hit backup "$i"; then fail "injeksi-kegagalan sesudah backup B1 (uji rollback)"; fi
   # B2. Stage patch sebagai .a35tmp di direktori yang sama + izin benar SEBELUM rename.
   if [ -n "$CONTAINER" ]; then
     [ -f "${PATCHTMP[$i]}" ] || fail "patch host tidak ditemukan: ${PATCHTMP[$i]}"
@@ -396,8 +481,9 @@
   ss="$(c_sha "$tmp")"
   [ "$ss" = "${PATCHED[$i]}" ] || fail "sha stage $rel ($ss) != sha patch (${PATCHED[$i]})"
   echo "  [B2] stage $tmp sha cocok patch ${ss:0:12}… 644 $OWNER"
+  if inject_hit stage "$i"; then fail "injeksi-kegagalan sesudah stage B2 (uji rollback)"; fi
   # B3. Preflight sebagai www-data SEBELUM rename.
-  if [ "$INJECT_FAIL_AT" = "preflight" ]; then fail "injeksi-kegagalan di preflight (uji rollback)"; fi
+  if inject_hit preflight "$i"; then fail "injeksi-kegagalan di preflight (uji rollback)"; fi
   if command -v php >/dev/null 2>&1 || [ -n "$CONTAINER" ]; then
     out="$(c_phplint "$tmp" 2>&1)" || fail "php -l www-data GAGAL untuk $rel: $out"
     case "$out" in *"No syntax errors"*) ;; *) fail "php -l tanpa 'No syntax errors' untuk $rel: $out";; esac
@@ -419,21 +505,28 @@
     rs="$(c_sha "$live")"
     [ "$rs" = "${EXPECTS[$i]}" ] || fail "SHA live $rel berubah sebelum mv ($rs != ${EXPECTS[$i]}) — kemungkinan ada yang menulis di luar lock"
   fi
-  if [ "$INJECT_FAIL_AT" = "prerename" ]; then fail "injeksi-kegagalan sebelum rename (uji rollback)"; fi
+  if inject_hit prerename "$i"; then fail "injeksi-kegagalan sebelum rename (uji rollback)"; fi
+  # Audit46: daftarkan ke daftar rollback SEBELUM rename, supaya
+  # kegagalan rename/verifikasi sesudah rename (sha/mode) ikut
+  # memulihkan berkas ini. Sebelumnya pendaftaran sesudah verifikasi
+  # membuat berkas yang gagal verifikasi tertinggal live.
+  DEPLOYED_IDX+=("$i"); DEPLOYED_BAK+=("$bak")
   # B5. Rename atomik + verifikasi.
   c_mv "$tmp" "$live" || fail "rename atomik gagal untuk $rel"
+  if inject_hit postrename "$i"; then fail "injeksi-kegagalan sesudah rename sebelum verifikasi (uji rollback)"; fi
   rs="$(c_sha "$live")"; st="$(c_stat "$live")"
   if [ "$rs" != "${PATCHED[$i]}" ]; then
-    if [ "$MODE" = "install-new" ]; then c_rm_f "$live"; fail "sha live $rel sesudah rename != patch — berkas baru dihapus"; fi
     fail "sha live $rel sesudah rename != patch"
   fi
   if [ -n "$CONTAINER" ]; then [ "$st" = "644 www-data:www-data" ] || fail "owner/mode live $rel ($st) bukan 644 www-data:www-data"; fi
   c_rm_f "/tmp/a35-${name}.new"
-  DEPLOYED_IDX+=("$i"); DEPLOYED_BAK+=("$bak")
   echo "  [B5] rename atomik OK: live=${rs:0:12}… $st"
 done
 
 # --- Fase C: smoke -----------------------------------------------------------
+if [ "$INJECT_FAIL_AT" = "smoke" ] || [ "$INJECT_FAIL_AT" = "rollback-asset" ]; then
+  fail "injeksi-kegagalan di smoke Fase C (uji rollback)"
+fi
 if [ "$NO_SMOKE" -eq 0 ]; then
   for u in "${SMOKE_URLS[@]}"; do
     want="${u##*:}"; url="${u%:*}"
```
