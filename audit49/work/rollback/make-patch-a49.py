#!/usr/bin/env python3
# Patch audit49: journal durable + recovery + injeksi SIGKILL
# untuk paylist-staging-deploy.sh (basis audit46 8960a6b9...).
import pathlib, sys
p = pathlib.Path(__file__).with_name("paylist-staging-deploy.sh")
t = p.read_text()
def rep(old, new, n=1):
    global t
    c = t.count(old)
    assert c == n, f"anchor count {c} != {n}: {old[:120]!r}"
    t = t.replace(old, new)

rep("#!/bin/bash\n# Audit46 P1",
    "#!/bin/bash\n# Audit49 P1 — journal durable + pemulihan SIGKILL di tengah\n"
    "# deploy/rollback (lihat journal_append/--recover-rollback):\n"
    "# setiap tahap dicatat+fsync di luar webroot sebelum langkah\n"
    "# berikutnya; deploy berikutnya menolak journal non-terminal;\n"
    "# recovery memulihkan hash persis dari journal tanpa\n"
    "# membersihkan fence (clear-verify tetap terpisah).\n"
    "# Audit46 P1")
rep('INJECT_FAIL_AT=""\nINJECT_FAIL_INDEX=0',
    'INJECT_FAIL_AT=""\nINJECT_FAIL_INDEX=0\nINJECT_KILL_AT=""\nINJECT_KILL_INDEX=0\n'
    'RECOVER=0\nJOURNAL_DIR=""\nJOURNAL_FILE=""\nJOURNAL_ACTIVE=0')
rep('    --inject-fail-at) INJECT_FAIL_AT="$2"; shift 2;;',
    '    --inject-fail-at) INJECT_FAIL_AT="$2"; shift 2;;\n'
    '    --inject-kill-at) INJECT_KILL_AT="$2"; shift 2;;\n'
    '    --recover-rollback) RECOVER=1; shift;;\n'
    '    --journal-dir) JOURNAL_DIR="$2"; shift 2;;')
rep('[ -n "$BACKUP_DIR" ] || die "--backup-dir wajib diisi" 2\n'
    '[ -n "$SPEC" ] || die "--spec wajib diisi (deploy: rel|sha_live|sha_patch|jalur_patch|include_safe; install-new: rel||sha_patch|jalur_patch|include_safe)" 2\n'
    '[ -f "$SPEC" ] || die "spec tidak ditemukan: $SPEC" 2',
    'if [ "$RECOVER" -eq 0 ]; then\n'
    '[ -n "$BACKUP_DIR" ] || die "--backup-dir wajib diisi" 2\n'
    '[ -n "$SPEC" ] || die "--spec wajib diisi (deploy: rel|sha_live|sha_patch|jalur_patch|include_safe; install-new: rel||sha_patch|jalur_patch|include_safe)" 2\n'
    '[ -f "$SPEC" ] || die "spec tidak ditemukan: $SPEC" 2\n'
    'fi')
# validasi inject-kill sesudah validasi inject-fail/inject_hit
rep('inject_hit() {\n  [ "$INJECT_FAIL_AT" = "$1" ] || return 1\n'
    '  [ "$INJECT_FAIL_INDEX" -eq 0 ] && return 0\n'
    '  [ "$INJECT_FAIL_INDEX" -eq $(($2 + 1)) ]\n}\n',
    'inject_hit() {\n  [ "$INJECT_FAIL_AT" = "$1" ] || return 1\n'
    '  [ "$INJECT_FAIL_INDEX" -eq 0 ] && return 0\n'
    '  [ "$INJECT_FAIL_INDEX" -eq $(($2 + 1)) ]\n}\n'
    '# Audit49 injeksi SIGKILL uji saja: membunuh proses alat sendiri\n'
    '# (trap EXIT tidak jalan, fence+journal tertinggal persis crash\n'
    '# nyata). Tanpa flag tidak pernah jalan.\n'
    'if [ -n "$INJECT_KILL_AT" ]; then\n'
    '  case "$INJECT_KILL_AT" in\n'
    '    *:*) INJECT_KILL_INDEX="${INJECT_KILL_AT##*:}"; INJECT_KILL_AT="${INJECT_KILL_AT%:*}";\n'
    '      case "$INJECT_KILL_INDEX" in \'\'|*[!0-9]*) die "--inject-kill-at indeks harus angka 1-based" 2;; esac;;\n'
    '  esac\n'
    '  case "$INJECT_KILL_AT" in\n'
    '    phasea|begin|backup|stage|preflight|prerename|postrename|smoke|rollback-begin|rollback-file|deploy-ok) ;;\n'
    '    *) die "--inject-kill-at tidak dikenal: $INJECT_KILL_AT" 2;;\n'
    '  esac\n'
    'fi\n'
    'maybe_kill() { # $1=tahap $2=indeks spec 0-based (opsional)\n'
    '  [ "$INJECT_KILL_AT" = "$1" ] || return 0\n'
    '  if [ "$INJECT_KILL_INDEX" -ne 0 ] && [ "${2:-}" != "" ] && [ "$INJECT_KILL_INDEX" -ne $(($2 + 1)) ]; then return 0; fi\n'
    '  echo "INJEKSI-KILL: SIGKILL diri di tahap $1 indeks ${2:-} (uji crash audit49)"\n'
    '  kill -9 $$\n'
    '}\n'
    '# --- Journal durable audit49 -------------------------------------\n'
    '# Satu berkas JSONL per container/lokal di luar webroot. Setiap\n'
    '# baris di-append + fsync berkas + fsync direktori sebelum\n'
    '# langkah berikutnya, jadi SIGKILL/power-loss meninggalkan\n'
    '# tahap terakhir yang terbukti. Baris terakhir yang robek\n'
    '# (torn write) diabaikan pembaca; baris robek di tengah = korup.\n'
    'journal_path_init() {\n'
    '  local dir="$JOURNAL_DIR"\n'
    '  if [ -z "$dir" ]; then\n'
    '    if [ -n "$CONTAINER" ]; then dir="/var/lib/paylist-staging-deploy"; else dir="$BACKUP_DIR"; fi\n'
    '  fi\n'
    '  mkdir -p "$dir" || die "journal dir tidak bisa dibuat: $dir" 1\n'
    '  chmod 700 "$dir" 2>/dev/null || true\n'
    '  if [ -n "$CONTAINER" ]; then JOURNAL_FILE="$dir/journal-$CONTAINER.jsonl"; else JOURNAL_FILE="$dir/journal-local.jsonl"; fi\n'
    '}\n'
    'journal_append() { # $1=phase $2=idx $3=rel $4=bak $5=extra\n'
    '  [ "$JOURNAL_ACTIVE" -eq 1 ] || return 0\n'
    '  python3 - "$JOURNAL_FILE" "$1" "${2:-}" "${3:-}" "${4:-}" "${5:-}" <<\'PYEOF\'\n'
    'import json,os,sys,datetime\n'
    'path,phase,idx,rel,bak,extra=sys.argv[1:7]\n'
    'rec={"ts":datetime.datetime.now(datetime.timezone.utc).isoformat(),"phase":phase}\n'
    'if idx!="": rec["idx"]=int(idx)\n'
    'if rel: rec["rel"]=rel\n'
    'if bak: rec["bak"]=bak\n'
    'if extra: rec["extra"]=extra\n'
    'with open(path,"a") as fh:\n'
    '    fh.write(json.dumps(rec)+"\\n"); fh.flush(); os.fsync(fh.fileno())\n'
    'dfd=os.open(os.path.dirname(path) or ".",os.O_DIRECTORY)\n'
    'try: os.fsync(dfd)\n'
    'finally: os.close(dfd)\n'
    'PYEOF\n'
    '}\n'
    'journal_state() { # cetak ABSENT|TERMINAL:<phase>|NONTERMINAL:<phase>|CORRUPT\n'
    '  python3 - "$JOURNAL_FILE" <<\'PYEOF\'\n'
    'import json,os,sys\n'
    'path=sys.argv[1]\n'
    'if not os.path.exists(path) or os.path.getsize(path)==0:\n'
    '    print("ABSENT"); raise SystemExit\n'
    'lines=[l for l in open(path).read().splitlines() if l.strip()]\n'
    'phases=[]\n'
    'for i,l in enumerate(lines):\n'
    '    try: phases.append(json.loads(l)["phase"])\n'
    '    except Exception:\n'
    '        if i==len(lines)-1: break\n'
    '        print("CORRUPT"); raise SystemExit\n'
    'term={"DEPLOY_OK","ROLLBACK_OK","ABORT_NO_WRITE","RECOVERY_ROLLBACK_OK","RECOVERY_DEPLOY_VERIFIED","RECOVERY_ROLLBACK_VERIFIED"}\n'
    'last=phases[-1] if phases else "ABSENT"\n'
    'print(("TERMINAL:" if last in term else "NONTERMINAL:")+last)\n'
    'PYEOF\n'
    '}\n'
    'journal_begin() { # sesudah Fase A: entries+already+live persis\n'
    '  local entries="" i\n'
    '  for i in "${!RELS[@]}"; do\n'
    '    entries+="${i}|${RELS[$i]}|${EXPECTS[$i]}|${PATCHED[$i]}|${ALREADY[$i]}|${LIVE_SHAS[$i]}"$\'\\n\'\n'
    '  done\n'
    '  JOURNAL_ACTIVE=1\n'
    '  J_ENTRIES="$entries" J_MODE="$MODE" J_CONTAINER="$CONTAINER" J_GEN="${DEPLOY_GEN:-}" \\\n'
    '  J_CTRID="${DEPLOY_CTR_ID:-}" J_BACKUP="$BACKUP_DIR" python3 - "$JOURNAL_FILE" <<\'PYEOF\'\n'
    'import json,os,sys,datetime\n'
    'path=sys.argv[1]\n'
    'entries=[]\n'
    'for line in os.environ["J_ENTRIES"].splitlines():\n'
    '    if not line: continue\n'
    '    idx,rel,exp,pat,already,live=line.split("|")\n'
    '    entries.append({"idx":int(idx),"rel":rel,"expect":exp,"patch":pat,"already":int(already),"live_before":live})\n'
    'rec={"ts":datetime.datetime.now(datetime.timezone.utc).isoformat(),"phase":"BEGIN",\n'
    '     "mode":os.environ["J_MODE"],"container":os.environ["J_CONTAINER"],\n'
    '     "generation":os.environ["J_GEN"],"container_id":os.environ["J_CTRID"],\n'
    '     "backup_dir":os.environ["J_BACKUP"],"entries":entries}\n'
    'with open(path,"w") as fh:\n'
    '    fh.write(json.dumps(rec)+"\\n"); fh.flush(); os.fsync(fh.fileno())\n'
    'os.chmod(path,0o600)\n'
    'dfd=os.open(os.path.dirname(path) or ".",os.O_DIRECTORY)\n'
    'try: os.fsync(dfd)\n'
    'finally: os.close(dfd)\n'
    'PYEOF\n'
    '  echo "JOURNAL-OK: $JOURNAL_FILE BEGIN fsync (${#RELS[@]} berkas, mode $MODE)"\n'
    '}\n')
p.write_text(t)
print("patch bagian 1 ok")

# --- bagian 2: recovery + hook tahap ---
snippet = pathlib.Path(__file__).with_name("recovery-snippet.sh").read_text()
rep("# 0a. Tolak jalan di dalam container: lock harus di host.",
    snippet + "\n# 0a. Tolak jalan di dalam container: lock harus di host.")
rep('echo "LOCK-OK: $LOCK dipegang (pid $$, host $(hostname), mode $MODE)"\n',
    'echo "LOCK-OK: $LOCK dipegang (pid $$, host $(hostname), mode $MODE)"\n'
    '# Audit49: journal non-terminal = crash sebelumnya belum\n'
    '# dipulihkan; deploy baru DITOLAK sampai --recover-rollback.\n'
    'journal_path_init\n'
    'if [ "$RECOVER" -eq 1 ]; then\n'
    '  if [ -n "$CONTAINER" ]; then command -v prl_run_job >/dev/null 2>&1 || die "paylist-run-lib.sh tidak tersedia — recovery ditolak fail-closed" 6; fi\n'
    '  recover_from_journal\n'
    '  exit $?\n'
    'fi\n'
    'jstate=$(journal_state)\n'
    'case "$jstate" in\n'
    '  NONTERMINAL:*|CORRUPT)\n'
    '    echo "RECOVERY-REQUIRED: journal $JOURNAL_FILE state=$jstate — deploy ditolak, jalankan --recover-rollback dulu (fence/aset dipertahankan)"\n'
    '    exit 7;;\n'
    'esac\n')
rep("# --- Fase B: deploy per berkas ---------------------------------------------\n",
    "maybe_kill phasea\n"
    "# Arsipkan journal terminal sebelumnya, lalu BEGIN durable.\n"
    "if [ -s \"$JOURNAL_FILE\" ]; then mv \"$JOURNAL_FILE\" \"$JOURNAL_FILE.archive-$(date +%Y%m%d%H%M%S)-$$\"; fi\n"
    "journal_begin\n"
    "maybe_kill begin\n"
    "# --- Fase B: deploy per berkas ---------------------------------------------\n")
rep('    echo "  [B1] backup $bak sha cocok live"\n',
    '    echo "  [B1] backup $bak sha cocok live"\n'
    '    journal_append BACKUP_DONE "$i" "$rel" "$bak" ""\n'
    '    maybe_kill backup "$i"\n')
rep('    echo "  [B1] install-new: tanpa .bak (tidak ada live sebelumnya; rollback = hapus berkas)"\n',
    '    echo "  [B1] install-new: tanpa .bak (tidak ada live sebelumnya; rollback = hapus berkas)"\n'
    '    journal_append BACKUP_DONE "$i" "$rel" "" "install-new"\n'
    '    maybe_kill backup "$i"\n')
rep('  echo "  [B2] stage $tmp sha cocok patch ${ss:0:12}… 644 $OWNER"\n',
    '  echo "  [B2] stage $tmp sha cocok patch ${ss:0:12}… 644 $OWNER"\n'
    '  journal_append STAGED "$i" "$rel" "$bak" ""\n'
    '  maybe_kill stage "$i"\n')
rep("  # B4. Recheck tepat sebelum mv (anti-timpa walau lock dipegang).\n",
    '  journal_append PREFLIGHT_OK "$i" "$rel" "$bak" ""\n'
    '  maybe_kill preflight "$i"\n'
    "  # B4. Recheck tepat sebelum mv (anti-timpa walau lock dipegang).\n")
rep('  DEPLOYED_IDX+=("$i"); DEPLOYED_BAK+=("$bak")\n',
    '  DEPLOYED_IDX+=("$i"); DEPLOYED_BAK+=("$bak")\n'
    '  journal_append PRE_RENAME "$i" "$rel" "$bak" ""\n'
    '  maybe_kill prerename "$i"\n')
rep('  c_mv "$tmp" "$live" || fail "rename atomik gagal untuk $rel"\n',
    '  c_mv "$tmp" "$live" || fail "rename atomik gagal untuk $rel"\n'
    '  journal_append RENAMED "$i" "$rel" "$bak" ""\n'
    '  maybe_kill postrename "$i"\n')
rep('  echo "  [B5] rename atomik OK: live=${rs:0:12}… $st"\n',
    '  echo "  [B5] rename atomik OK: live=${rs:0:12}… $st"\n'
    '  journal_append VERIFIED_FILE "$i" "$rel" "$bak" ""\n')
rep("# --- Fase C: smoke -----------------------------------------------------------\n",
    "# --- Fase C: smoke -----------------------------------------------------------\n"
    "maybe_kill smoke\n")
rep('echo "DEPLOY-OK:',
    'journal_append SMOKE_OK "" "" "" ""\n'
    'journal_append DEPLOY_OK "" "" "" ""\n'
    'maybe_kill deploy-ok\n'
    'echo "DEPLOY-OK:')
# rollback(): journal begin/file/final + kill injection
rep('rollback() {\n  echo "== ROLLBACK (${#DEPLOYED_IDX[@]} berkas) =="\n',
    'rollback() {\n  echo "== ROLLBACK (${#DEPLOYED_IDX[@]} berkas) =="\n'
    '  journal_append ROLLBACK_BEGIN "" "" "" "files=${#DEPLOYED_IDX[@]}"\n'
    '  maybe_kill rollback-begin\n')
rep('      else echo "  rollback $rel: berkas baru dihapus (kembali belum ada)"; fi\n      continue\n',
    '      else echo "  rollback $rel: berkas baru dihapus (kembali belum ada)"; fi\n'
    '      journal_append ROLLBACK_FILE_DONE "$i" "$rel" "" "install-new"\n'
    '      maybe_kill rollback-file "$i"\n'
    '      continue\n')
rep('      echo "  rollback $rel: aset .bak sha != basis (${bs:-hilang}) — live TIDAK ditimpa, aset dipertahankan, PERLU PENANGANAN MANUAL"\n      ok=0\n      continue\n',
    '      echo "  rollback $rel: aset .bak sha != basis (${bs:-hilang}) — live TIDAK ditimpa, aset dipertahankan, PERLU PENANGANAN MANUAL"\n      ok=0\n'
    '      journal_append ROLLBACK_FILE_FAIL "$i" "$rel" "$bak" "bak-sha"\n'
    '      maybe_kill rollback-file "$i"\n'
    '      continue\n')
rep('  [ "$ok" -eq 1 ] && echo "ROLLBACK-OK" || echo "ROLLBACK-TIDAK-LENGKAP"\n',
    '  journal_append ROLLBACK_FILE_DONE "${DEPLOYED_IDX[0]:-}" "" "" "last"\n'
    '  if [ "$ok" -eq 1 ]; then journal_append ROLLBACK_OK "" "" "" ""; else journal_append ROLLBACK_INCOMPLETE "" "" "" ""; fi\n'
    '  [ "$ok" -eq 1 ] && echo "ROLLBACK-OK" || echo "ROLLBACK-TIDAK-LENGKAP"\n')
# kill rollback-file untuk jalur non-continue: sisipkan sebelum
# penutup loop rollback (fi terakhir sebelum journal final di atas
# tidak unik) -> pakai anchor baris mode/owner else-branch.
rep('      echo "  rollback $rel: sha kembali basis = ya mode/owner $st"\n    fi\n  done\n',
    '      echo "  rollback $rel: sha kembali basis = ya mode/owner $st"\n    fi\n'
    '    journal_append ROLLBACK_FILE_DONE "$i" "$rel" "$bak" ""\n'
    '    maybe_kill rollback-file "$i"\n'
    '  done\n')
p.write_text(t)
print("patch audit49 selesai, bytes", len(t))
