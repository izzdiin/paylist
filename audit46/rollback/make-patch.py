#!/usr/bin/env python3
"""Audit46: patch paylist-staging-deploy.sh (rollback off-by-one P1).
Setiap jangkar wajib muncul tepat sekali; gagal keras bila tidak."""
import pathlib, sys
p = pathlib.Path(__file__).with_name("paylist-staging-deploy.sh")
s = p.read_text()

def rep(old, new):
    global s
    n = s.count(old)
    if n != 1:
        sys.exit(f"JANGKAR count={n} != 1: {old[:90]!r}")
    s = s.replace(old, new)

# 1) Kepala: catat audit46 + format inject baru.
rep("""# Audit39-P1 D21 — deploy staging single-writer + FENCE + ACK""",
    """# Audit46 P1 — rollback off-by-one diperbaiki (lihat rollback()):
# Audit39-P1 D21 — deploy staging single-writer + FENCE + ACK""")

# 1b) die(): pesan hanya $1 (sebelumnya $* ikut mencetak kode keluar).
rep("""die() { echo "GAGAL: $*" >&2; exit "${2:-1}"; }""",
    """die() { echo "GAGAL: $1" >&2; exit "${2:-1}"; }""")

# 2) Variabel inject: tahap + indeks berkas spec (1-based).
rep('INJECT_FAIL_AT=""',
    'INJECT_FAIL_AT=""\nINJECT_FAIL_INDEX=0')

# 3) Validasi format smoke/auth + inject SEBELUM intent/lock/fence/tulisan.
rep("""# 0a. Tolak jalan di dalam container: lock harus di host.""",
    """# 0a0. Validasi format smoke/auth-probe (url:code, code 3 digit) dan
# --inject-fail-at SEBELUM intent/lock/fence/tulisan apa pun. Format
# smoke salah adalah pemicu insiden rollback audit44; kini ditolak
# exit 2 tanpa menyentuh live/fence.
for u in "${SMOKE_URLS[@]}" ${AUTH_PROBE:+"$AUTH_PROBE"}; do
  case "$u" in
    http://*:[0-9][0-9][0-9]|https://*:[0-9][0-9][0-9]) ;;
    *) die "format --smoke-url/--auth-probe harus url:code (code 3 digit), diberi: $u" 2;;
  esac
done
if [ -n "$INJECT_FAIL_AT" ]; then
  case "$INJECT_FAIL_AT" in
    *:*)
      INJECT_FAIL_INDEX="${INJECT_FAIL_AT##*:}"
      INJECT_FAIL_AT="${INJECT_FAIL_AT%:*}"
      case "$INJECT_FAIL_INDEX" in ''|*[!0-9]*) die "--inject-fail-at indeks harus angka 1-based: $INJECT_FAIL_AT:$INJECT_FAIL_INDEX" 2;; esac
      [ "$INJECT_FAIL_INDEX" -ge 1 ] || die "--inject-fail-at indeks harus >= 1" 2
      ;;
  esac
  case "$INJECT_FAIL_AT" in
    backup|stage|preflight|prerename|postrename|smoke|rollback-asset) ;;
    *) die "--inject-fail-at tidak dikenal: $INJECT_FAIL_AT (backup|stage|preflight|prerename|postrename|smoke|rollback-asset, opsional :indeks-1based)" 2;;
  esac
fi
# inject_hit TAHAP INDEKS_SPEC_0BASED -> 0 bila injeksi berlaku di titik ini.
inject_hit() {
  [ "$INJECT_FAIL_AT" = "$1" ] || return 1
  [ "$INJECT_FAIL_INDEX" -eq 0 ] && return 0
  [ "$INJECT_FAIL_INDEX" -eq $(($2 + 1)) ]
}

# 0a. Tolak jalan di dalam container: lock harus di host.""")

# 4) rollback(): inti perbaikan off-by-one + verifikasi aset/mode/owner.
rep("""  local ok=1
  for ((k=${#DEPLOYED_IDX[@]}-1; k>=0; k--)); do
    local i="${DEPLOYED_IDX[$k]}" rel="${RELS[$i]}" name="${RELS[$i]##*/}"
    local dir="${RELS[$i]%/*}"; [ "$dir" = "$rel" ] && dir=""
    local live="$(c_path "$rel")"
    local tmp="$(c_path "${dir:+$dir/}.${name}.a35tmp")"
    local bak="${DEPLOYED_BAK[$k]}"
    if [ -z "$bak" ]; then
      # install-new: tidak ada live sebelumnya — hapus berkas baru.
      c_rm_f "$live"
      if c_exists "$live"; then echo "  rollback $rel: hapus berkas baru = TIDAK — PERLU PENANGANAN MANUAL"; ok=0;
      else echo "  rollback $rel: berkas baru dihapus (kembali belum ada)"; fi
      continue
    fi
    if [ -n "$CONTAINER" ]; then
      docker cp "$bak" "$CONTAINER:/tmp/a35-${name}.rb" && \\
      docker exec "$CONTAINER" sh -c "cp /tmp/a35-${name}.rb \\"\\$1\\" && chown $OWNER \\"\\$1\\" && chmod 644 \\"\\$1\\" && mv \\"\\$1\\" \\"\\$2\\" && rm -f /tmp/a35-${name}.rb" _ "$tmp" "$live" || ok=0
    else
      cp "$bak" "$tmp" && chown "$OWNER" "$tmp" && chmod 644 "$tmp" && mv "$tmp" "$live" || ok=0
    fi
    local rs; rs="$(c_sha "$live")" || rs="?"
    if [ "$rs" = "${EXPECTS[$i]}" ]; then echo "  rollback $rel: sha kembali basis = ya"; else echo "  rollback $rel: sha kembali basis = TIDAK ($rs) — PERLU PENANGANAN MANUAL"; ok=0; fi
  done
  [ "$ok" -eq 1 ] && echo "ROLLBACK-OK" || echo "ROLLBACK-TIDAK-LENGKAP"
}
fail() { echo "GAGAL: $*"; rollback; exit 1; }""",
    """  local ok=1
  for ((k=${#DEPLOYED_IDX[@]}-1; k>=0; k--)); do
    # Audit46 (akar off-by-one audit44): i WAJIB di-assign pada
    # pernyataan local TERPISAH sebelum rel/name diekspansi. Dalam
    # satu pernyataan `local i=... rel="${RELS[$i]}"`, ekspansi $i
    # memakai nilai LAMA (sisa loop sebelumnya), sehingga rel/name
    # bergeser satu berkas: berkas pertama tidak pernah dipulihkan
    # dan verifikasi membandingkan sha terhadap basis berkas lain
    # lalu mengklaim "ya" palsu (ROLLBACK-OK bohong).
    local i="${DEPLOYED_IDX[$k]}"
    local rel="${RELS[$i]}"
    local name="${rel##*/}"
    local dir="${rel%/*}"; [ "$dir" = "$rel" ] && dir=""
    local live="$(c_path "$rel")"
    local tmp="$(c_path "${dir:+$dir/}.${name}.a35tmp")"
    local bak="${DEPLOYED_BAK[$k]}"
    # Bersihkan sisa temp patch/rollback di /tmp container.
    if [ -n "$CONTAINER" ]; then
      docker exec "$CONTAINER" rm -f "/tmp/a35-${name}.new" "/tmp/a35-${name}.rb" 2>/dev/null || true
    fi
    if [ -z "$bak" ]; then
      # install-new: tidak ada live sebelumnya — hapus berkas baru.
      c_rm_f "$live"
      if c_exists "$live"; then echo "  rollback $rel: hapus berkas baru = TIDAK — PERLU PENANGANAN MANUAL"; ok=0;
      else echo "  rollback $rel: berkas baru dihapus (kembali belum ada)"; fi
      continue
    fi
    # Aset rollback diverifikasi SEBELUM menimpa live: .bak hilang/
    # rusak tidak boleh menimpa live; aset + fence dipertahankan
    # (exit abnormal tanpa ack) sampai pemulihan manual terverifikasi.
    local bs; bs="$(sha256sum "$bak" 2>/dev/null | cut -d' ' -f1)" || bs=""
    if [ "$bs" != "${EXPECTS[$i]}" ]; then
      echo "  rollback $rel: aset .bak sha != basis (${bs:-hilang}) — live TIDAK ditimpa, aset dipertahankan, PERLU PENANGANAN MANUAL"
      ok=0
      continue
    fi
    if [ -n "$CONTAINER" ]; then
      docker cp "$bak" "$CONTAINER:/tmp/a35-${name}.rb" && \\
      docker exec "$CONTAINER" sh -c "cp /tmp/a35-${name}.rb \\"\\$1\\" && chown $OWNER \\"\\$1\\" && chmod 644 \\"\\$1\\" && mv \\"\\$1\\" \\"\\$2\\" && rm -f /tmp/a35-${name}.rb" _ "$tmp" "$live" || ok=0
    else
      cp "$bak" "$tmp" && chown "$OWNER" "$tmp" && chmod 644 "$tmp" && mv "$tmp" "$live" || ok=0
    fi
    local rs; rs="$(c_sha "$live")" || rs="?"
    local st; st="$(c_stat "$live")" || st="?"
    if [ "$rs" != "${EXPECTS[$i]}" ]; then
      echo "  rollback $rel: sha kembali basis = TIDAK ($rs) — PERLU PENANGANAN MANUAL"; ok=0
    elif [ -n "$CONTAINER" ] && [ "$st" != "644 www-data:www-data" ]; then
      echo "  rollback $rel: sha kembali basis = ya TAPI mode/owner $st bukan 644 www-data:www-data — PERLU PENANGANAN MANUAL"; ok=0
    else
      echo "  rollback $rel: sha kembali basis = ya mode/owner $st"
    fi
  done
  [ "$ok" -eq 1 ] && echo "ROLLBACK-OK" || echo "ROLLBACK-TIDAK-LENGKAP"
}
fail() {
  echo "GAGAL: $*"
  # Injeksi uji saja: rusak aset .bak berkas spec ke-N tepat sebelum
  # rollback, membuktikan rollback menolak aset tak terverifikasi dan
  # fence/aset dipertahankan. Tanpa flag ini tidak pernah jalan.
  if [ "$INJECT_FAIL_AT" = "rollback-asset" ] && [ "${#DEPLOYED_BAK[@]}" -gt 0 ]; then
    local bi=0
    [ "$INJECT_FAIL_INDEX" -ge 1 ] && bi=$((INJECT_FAIL_INDEX - 1))
    if [ -n "${DEPLOYED_BAK[$bi]:-}" ]; then
      echo "INJEKSI-UJI: merusak aset rollback ${DEPLOYED_BAK[$bi]}"
      printf 'a46-injeksi-aset-rusak\\n' > "${DEPLOYED_BAK[$bi]}"
    fi
  fi
  rollback
  exit 1
}""")

# 5) Titik injeksi backup (sesudah B1 terverifikasi, sebelum stage).
rep("""  # B2. Stage patch sebagai .a35tmp di direktori yang sama + izin benar SEBELUM rename.""",
    """  if inject_hit backup "$i"; then fail "injeksi-kegagalan sesudah backup B1 (uji rollback)"; fi
  # B2. Stage patch sebagai .a35tmp di direktori yang sama + izin benar SEBELUM rename.""")

# 6) Titik injeksi stage (sesudah B2 terverifikasi, sebelum preflight).
rep("""  # B3. Preflight sebagai www-data SEBELUM rename.
  if [ "$INJECT_FAIL_AT" = "preflight" ]; then fail "injeksi-kegagalan di preflight (uji rollback)"; fi""",
    """  if inject_hit stage "$i"; then fail "injeksi-kegagalan sesudah stage B2 (uji rollback)"; fi
  # B3. Preflight sebagai www-data SEBELUM rename.
  if inject_hit preflight "$i"; then fail "injeksi-kegagalan di preflight (uji rollback)"; fi""")

# 7) Prerename memakai inject_hit; daftar rollback SEBELUM rename;
#    injeksi postrename; verifikasi sesudah rename ikut rollback.
rep("""  if [ "$INJECT_FAIL_AT" = "prerename" ]; then fail "injeksi-kegagalan sebelum rename (uji rollback)"; fi
  # B5. Rename atomik + verifikasi.
  c_mv "$tmp" "$live" || fail "rename atomik gagal untuk $rel"
  rs="$(c_sha "$live")"; st="$(c_stat "$live")"
  if [ "$rs" != "${PATCHED[$i]}" ]; then
    if [ "$MODE" = "install-new" ]; then c_rm_f "$live"; fail "sha live $rel sesudah rename != patch — berkas baru dihapus"; fi
    fail "sha live $rel sesudah rename != patch"
  fi
  if [ -n "$CONTAINER" ]; then [ "$st" = "644 www-data:www-data" ] || fail "owner/mode live $rel ($st) bukan 644 www-data:www-data"; fi
  c_rm_f "/tmp/a35-${name}.new"
  DEPLOYED_IDX+=("$i"); DEPLOYED_BAK+=("$bak")
  echo "  [B5] rename atomik OK: live=${rs:0:12}… $st\"""",
    """  if inject_hit prerename "$i"; then fail "injeksi-kegagalan sebelum rename (uji rollback)"; fi
  # Audit46: daftarkan ke daftar rollback SEBELUM rename, supaya
  # kegagalan rename/verifikasi sesudah rename (sha/mode) ikut
  # memulihkan berkas ini. Sebelumnya pendaftaran sesudah verifikasi
  # membuat berkas yang gagal verifikasi tertinggal live.
  DEPLOYED_IDX+=("$i"); DEPLOYED_BAK+=("$bak")
  # B5. Rename atomik + verifikasi.
  c_mv "$tmp" "$live" || fail "rename atomik gagal untuk $rel"
  if inject_hit postrename "$i"; then fail "injeksi-kegagalan sesudah rename sebelum verifikasi (uji rollback)"; fi
  rs="$(c_sha "$live")"; st="$(c_stat "$live")"
  if [ "$rs" != "${PATCHED[$i]}" ]; then
    fail "sha live $rel sesudah rename != patch"
  fi
  if [ -n "$CONTAINER" ]; then [ "$st" = "644 www-data:www-data" ] || fail "owner/mode live $rel ($st) bukan 644 www-data:www-data"; fi
  c_rm_f "/tmp/a35-${name}.new"
  echo "  [B5] rename atomik OK: live=${rs:0:12}… $st\"""")

# 8) Injeksi smoke di awal Fase C.
rep("""# --- Fase C: smoke -----------------------------------------------------------
if [ "$NO_SMOKE" -eq 0 ]; then""",
    """# --- Fase C: smoke -----------------------------------------------------------
if [ "$INJECT_FAIL_AT" = "smoke" ] || [ "$INJECT_FAIL_AT" = "rollback-asset" ]; then
  fail "injeksi-kegagalan di smoke Fase C (uji rollback)"
fi
if [ "$NO_SMOKE" -eq 0 ]; then""")


# 9) Nama .bak unik: fallback tabrakan wajib memuat indeks spec.
#    Dua berkas same-basename (config.php + sub/config.php) dalam
#    satu run sebelumnya berbagi nama fallback "-$$" yang sama,
#    sehingga backup berkas kedua gagal sha (terbukti drive wg run2).
rep("""    bak="$BACKUP_DIR/${name}.bak-$(date +%Y%m%d)-$BAK_TAG"
    if [ -f "$bak" ]; then
      bs="$(sha256sum "$bak" | cut -d' ' -f1)"
      if [ "$bs" != "${LIVE_SHAS[$i]}" ]; then bak="$BACKUP_DIR/${name}.bak-$(date +%Y%m%d)-$BAK_TAG-$$"; echo "  [B1] nama .bak sudah ada milik lain — pakai $bak"; fi
    fi""",
    """    bak="$BACKUP_DIR/${name}.bak-$(date +%Y%m%d)-$BAK_TAG"
    bak_n=0
    while [ -f "$bak" ]; do
      bs="$(sha256sum "$bak" | cut -d' ' -f1)"
      [ "$bs" = "${LIVE_SHAS[$i]}" ] && break
      bak_n=$((bak_n + 1))
      bak="$BACKUP_DIR/${name}.bak-$(date +%Y%m%d)-$BAK_TAG-$$-$i-$bak_n"
      echo "  [B1] nama .bak sudah ada milik lain — pakai $bak"
    done""")

# 10) Rollback bersihkan temp /tmp container SEMUA berkas spec,
#     bukan hanya yang sudah ter-deploy (berkas gagal pre-rename
#     meninggalkan /tmp/a35-<nama>.new).
rep("""    c_rm_f "$(c_path "${d:+$d/}.${n}.a35tmp")"
  done""",
    """    c_rm_f "$(c_path "${d:+$d/}.${n}.a35tmp")"
    if [ -n "$CONTAINER" ]; then
      docker exec "$CONTAINER" rm -f "/tmp/a35-${n}.new" "/tmp/a35-${n}.rb" 2>/dev/null || true
    fi
  done""")

p.write_text(s)
print("patch OK", len(s))
