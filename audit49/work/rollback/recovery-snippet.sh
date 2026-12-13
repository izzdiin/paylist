# Audit49 recovery: pulihkan dari journal durable sesudah crash.
# Dipanggil dengan intent+singlewriter lock terpegang. TIDAK
# mengambil fence baru dan TIDAK membersihkan fence lama:
# fence kotor dipertahankan sampai clear-verify terpisah
# membuktikan quiescence+rekonsiliasi. Exit 0 hanya bila hash
# akhir persis terbukti (rollback basis / deploy patch).
recover_from_journal() {
  journal_path_init
  local state; state=$(journal_state)
  echo "RECOVERY: journal=$JOURNAL_FILE state=$state"
  if [ "$state" = "ABSENT" ]; then
    echo "RECOVERY-GAGAL: journal absen/kosong — tidak ada yang dipulihkan, fence dipertahankan, periksa manual/clear-verify"
    return 1
  fi
  if [ "$state" = "CORRUPT" ]; then
    echo "RECOVERY-GAGAL: journal korup di tengah — fence+aset dipertahankan, periksa manual"
    return 1
  fi
  # Identitas journal wajib cocok container + generasi fence.
  local meta
  meta=$(python3 - "$JOURNAL_FILE" <<'PYEOF'
import json,sys
lines=[l for l in open(sys.argv[1]).read().splitlines() if l.strip()]
begin=None
for i,l in enumerate(lines):
    try: rec=json.loads(l)
    except Exception:
        if i==len(lines)-1: break
        raise
    if rec.get("phase")=="BEGIN": begin=rec
if begin is None: print("||"); raise SystemExit
print("%s|%s|%s" % (begin.get("container",""),begin.get("generation",""),begin.get("container_id","")))
PYEOF
) || { echo "RECOVERY-GAGAL: metadata journal tidak terbaca"; return 1; }
  local j_ctr="${meta%%|*}" rest="${meta#*|}"
  local j_gen="${rest%%|*}" j_ctrid="${rest#*|}"
  if [ -n "$CONTAINER" ]; then
    if [ "$j_ctr" != "$CONTAINER" ]; then
      echo "RECOVERY-GAGAL: journal container '$j_ctr' != '$CONTAINER' — ditolak"
      return 1
    fi
    local hf_state; hf_state=$(prl_host_fence_state)
    if [ "$hf_state" = "absent" ]; then
      echo "RECOVERY-GAGAL: fence host absen padahal journal $state — seseorang membersihkan fence di luar prosedur, ditolak fail-closed"
      return 1
    fi
    local hf_gen; hf_gen=$(prl_host_fence_get generation)
    if [ -n "$j_gen" ] && [ "$hf_gen" != "$j_gen" ]; then
      echo "RECOVERY-GAGAL: generasi fence $hf_gen != journal $j_gen — ditolak"
      return 1
    fi
    local cur_id; cur_id=$(prl_container_id "$CONTAINER") || cur_id=""
    if [ -n "$j_ctrid" ] && [ "$cur_id" != "$j_ctrid" ]; then
      echo "RECOVERY-GAGAL: container ID berubah sejak journal — ditolak, periksa manual"
      return 1
    fi
    echo "RECOVERY: identitas cocok container=$CONTAINER generation=$j_gen fence=$hf_state (fence DIPERTAHANKAN)"
  fi
  journal_repair_torn
  JOURNAL_ACTIVE=1
  journal_append RECOVERY_BEGIN "" "" "" "state=$state"
  # Entries tergabung: idx|rel|expect|patch|already|bak|mode
  local entries_tsv
  entries_tsv=$(python3 - "$JOURNAL_FILE" <<'PYEOF'
import json,sys
lines=[l for l in open(sys.argv[1]).read().splitlines() if l.strip()]
begin=None; baks={}
for i,l in enumerate(lines):
    try: rec=json.loads(l)
    except Exception:
        if i==len(lines)-1: break
        raise
    if rec.get("phase")=="BEGIN": begin=rec
    if rec.get("phase") in ("BACKUP_DONE","PRE_RENAME") and rec.get("bak"):
        baks[int(rec["idx"])]=rec["bak"]
for e in begin["entries"]:
    print("|".join([str(e["idx"]),e["rel"],e["expect"],e["patch"],str(e["already"]),
                    baks.get(int(e["idx"]),""),begin.get("mode","")]))
PYEOF
) || { echo "RECOVERY-GAGAL: entries journal tidak terbaca"; return 1; }
  local -a R_IDX=() R_REL=() R_EXP=() R_PAT=() R_ALR=() R_BAK=() R_MODE=()
  local idx rel exp pat alr bak md
  while IFS='|' read -r idx rel exp pat alr bak md; do
    [ -n "$idx" ] || continue
    R_IDX+=("$idx"); R_REL+=("$rel"); R_EXP+=("$exp"); R_PAT+=("$pat")
    R_ALR+=("$alr"); R_BAK+=("$bak"); R_MODE+=("$md")
  done <<EOF_TSV
$entries_tsv
EOF_TSV
  local n=${#R_IDX[@]} ok=1 k
  # Terminal DEPLOY_OK: verifikasi patch, jangan rollback.
  case "$state" in
    TERMINAL:DEPLOY_OK|TERMINAL:RECOVERY_DEPLOY_VERIFIED)
      for ((k=0;k<n;k++)); do
        local live; live="$(c_path "${R_REL[$k]}")"
        local rs; rs="$(c_sha "$live" 2>/dev/null)" || rs="?"
        local st; st="$(c_stat "$live" 2>/dev/null)" || st="?"
        if [ "$rs" != "${R_PAT[$k]}" ]; then
          echo "  recovery-verify ${R_REL[$k]}: sha $rs != patch — TIDAK LENGKAP"; ok=0
        elif [ -n "$CONTAINER" ] && [ "$st" != "644 www-data:www-data" ]; then
          echo "  recovery-verify ${R_REL[$k]}: mode/owner $st — TIDAK LENGKAP"; ok=0
        else
          echo "  recovery-verify ${R_REL[$k]}: sha patch persis mode/owner $st"
        fi
      done
      if [ "$ok" -eq 1 ]; then
        journal_append RECOVERY_DEPLOY_VERIFIED "" "" "" ""
        echo "RECOVERY-OK: deploy terbukti utuh dari journal; fence DIPERTAHANKAN sampai clear-verify"
        return 0
      fi
      journal_append RECOVERY_INCOMPLETE "" "" "" "deploy-verify"
      echo "RECOVERY-TIDAK-LENGKAP: fence+aset dipertahankan"
      return 1
      ;;
  esac
  # Selain itu: rollback ke basis persis pra-deploy, urutan terbalik.
  # Berlaku juga terminal ROLLBACK_OK (verifikasi ulang idempoten).
  for ((k=n-1;k>=0;k--)); do
    idx="${R_IDX[$k]}"; rel="${R_REL[$k]}"; exp="${R_EXP[$k]}"
    pat="${R_PAT[$k]}"; alr="${R_ALR[$k]}"; bak="${R_BAK[$k]}"; md="${R_MODE[$k]}"
    local name="${rel##*/}"
    local dir="${rel%/*}"; [ "$dir" = "$rel" ] && dir=""
    local live="$(c_path "$rel")"
    local tmp="$(c_path "${dir:+$dir/}.${name}.a35tmp")"
    c_rm_f "$tmp"
    if [ -n "$CONTAINER" ]; then
      docker exec "$CONTAINER" rm -f "/tmp/a35-${name}.new" "/tmp/a35-${name}.rb" 2>/dev/null || true
    fi
    if [ "$alr" = "1" ]; then
      local rs; rs="$(c_sha "$live" 2>/dev/null)" || rs="?"
      if [ "$rs" = "$pat" ]; then
        echo "  recovery $rel: already-patched pra-deploy, dibiarkan persis"
        journal_append ROLLBACK_FILE_OK "$idx" "$rel" "$bak" "already"
      else
        echo "  recovery $rel: already-patched berubah ($rs) — TIDAK ditimpa, manual"; ok=0
        journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "$bak" "already-changed"
      fi
      continue
    fi
    if [ "$md" = "install-new" ]; then
      if ! c_exists "$live"; then
        echo "  recovery $rel: berkas baru sudah absen"
        journal_append ROLLBACK_FILE_OK "$idx" "$rel" "" "absent"
      else
        local rs; rs="$(c_sha "$live" 2>/dev/null)" || rs="?"
        if [ "$rs" = "$pat" ]; then
          c_rm_f "$live"
          if c_exists "$live"; then
            echo "  recovery $rel: hapus berkas baru GAGAL"; ok=0
            journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "" "delete"
          else
            echo "  recovery $rel: berkas baru dihapus (kembali belum ada)"
            journal_append ROLLBACK_FILE_OK "$idx" "$rel" "" "deleted"
          fi
        else
          echo "  recovery $rel: isi bukan patch ($rs) — TIDAK dihapus, manual"; ok=0
          journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "" "unknown-content"
        fi
      fi
      continue
    fi
    # mode deploy
    local rs; rs="$(c_sha "$live" 2>/dev/null)" || rs="?"
    local st; st="$(c_stat "$live" 2>/dev/null)" || st="?"
    if [ "$rs" = "$exp" ] && { [ -z "$CONTAINER" ] || [ "$st" = "644 www-data:www-data" ]; }; then
      echo "  recovery $rel: sha sudah basis persis mode/owner $st"
      journal_append ROLLBACK_FILE_OK "$idx" "$rel" "$bak" "already-basis"
      continue
    fi
    if [ -z "$bak" ]; then
      echo "  recovery $rel: live bukan basis ($rs) dan journal tanpa aset .bak terverifikasi — TIDAK ditimpa, manual"; ok=0
      journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "" "no-bak"
      continue
    fi
    local bs; bs="$(sha256sum "$bak" 2>/dev/null | cut -d' ' -f1)" || bs=""
    if [ "$bs" != "$exp" ]; then
      echo "  recovery $rel: aset .bak sha != basis (${bs:-hilang}) — live TIDAK ditimpa, aset dipertahankan"; ok=0
      journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "$bak" "bak-sha"
      continue
    fi
    if [ -n "$CONTAINER" ]; then
      docker cp "$bak" "$CONTAINER:/tmp/a35-${name}.rb" && \
      docker exec "$CONTAINER" sh -c "cp /tmp/a35-${name}.rb \"\$1\" && chown $OWNER \"\$1\" && chmod 644 \"\$1\" && mv \"\$1\" \"\$2\" && rm -f /tmp/a35-${name}.rb" _ "$tmp" "$live" || ok=0
    else
      cp "$bak" "$tmp" && chown "$OWNER" "$tmp" && chmod 644 "$tmp" && mv "$tmp" "$live" || ok=0
    fi
    rs="$(c_sha "$live" 2>/dev/null)" || rs="?"
    st="$(c_stat "$live" 2>/dev/null)" || st="?"
    if [ "$rs" != "$exp" ]; then
      echo "  recovery $rel: sha kembali basis = TIDAK ($rs)"; ok=0
      journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "$bak" "sha"
    elif [ -n "$CONTAINER" ] && [ "$st" != "644 www-data:www-data" ]; then
      echo "  recovery $rel: sha basis tapi mode/owner $st"; ok=0
      journal_append ROLLBACK_FILE_FAIL "$idx" "$rel" "$bak" "mode"
    else
      echo "  recovery $rel: sha kembali basis = ya mode/owner $st"
      journal_append ROLLBACK_FILE_OK "$idx" "$rel" "$bak" "restored"
    fi
  done
  if [ "$ok" -eq 1 ]; then
    journal_append RECOVERY_ROLLBACK_OK "" "" "" ""
    echo "RECOVERY-OK: rollback dari journal persis basis; fence DIPERTAHANKAN sampai clear-verify"
    return 0
  fi
  journal_append ROLLBACK_INCOMPLETE "" "" "" "recovery"
  echo "RECOVERY-TIDAK-LENGKAP: fence+aset+journal dipertahankan, recovery boleh diulang sesudah perbaikan manual"
  return 1
}
