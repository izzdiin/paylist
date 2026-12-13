#!/usr/bin/env python3
# Audit49 patch: identitas stub WA tetap + container immutable.
import pathlib, sys
W = pathlib.Path(__file__).parent

def sub(path, old, new, n=1):
    s = path.read_text()
    c = s.count(old)
    if c != n:
        sys.exit(f"GAGAL {path} count={c} harap={n} untuk: {old[:90]!r}")
    path.write_text(s.replace(old, new))
    print(f"OK {path.name}: {old[:60]!r}...")

# ---------- run-lib ----------
rl = W / "paylist-run-lib.a49.sh"
sub(rl, """# Audit47: env gateway WA staging HANYA diwarisi job dari definisi
# container target, dan HANYA bila menunjuk stub loopback terisolasi
# (http://127.0.0.1:<port>/send). Job berbagi network namespace
# container target, jadi loopback = stub di dalam container itu,
# bukan gateway nyata. Env ada tetapi bukan loopback stub =
# fail-closed SEBELUM fence (return 125 di pemanggil). Env absen =
# kosong (worker fail-closed seperti sebelumnya). Ini bukan
# PRL_TEST_ENV: guard stub-only audit44 tidak berubah, label nyata
# tetap tidak bisa menerima env uji dari pemanggil.
# Cetak URL valid, atau kosong bila absen; return 1 bila ada tetapi
# tidak valid / definisi container tidak terbaca.
prl_wa_stub_env() { # $1=CTR
  local envs line url
  envs=$(docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$1" 2>/dev/null) || return 1
  line=$(printf '%s\\n' "$envs" | grep '^PAYLIST_WA_GATEWAY_URL=' | tail -n 1)
  [ -z "$line" ] && return 0
  url="${line#PAYLIST_WA_GATEWAY_URL=}"
  if printf '%s' "$url" | grep -Eq '^http://127\\.0\\.0\\.1:[0-9]{2,5}/send$'; then
    printf '%s' "$url"
    return 0
  fi
  return 1
}""",
"""# Audit49 (menggantikan audit47): env gateway WA staging HANYA
# diwarisi job dari definisi container target, dan HANYA bila
# PERSIS URL stub tetap staging di bawah — loopback saja tidak
# cukup, port lain/path lain ditolak. Job berbagi network
# namespace container target, jadi loopback = stub di dalam
# container itu, bukan gateway nyata. Env ada tetapi bukan URL
# tetap persis = fail-closed SEBELUM fence (return 125 di
# pemanggil). Env absen = kosong (worker fail-closed seperti
# sebelumnya). Ini bukan PRL_TEST_ENV: guard stub-only audit44
# tidak berubah, label nyata tetap tidak bisa menerima env uji
# dari pemanggil.
# Identitas listener dibuktikan terpisah (prl_wa_stub_identity_ok):
# GET /identity di port tetap wajib menjawab penanda persis;
# listener lokal yang salah / stub hilang = env TIDAK diteruskan
# ke job, sehingga payload WA tidak pernah dikirim ke listener
# yang tidak terbukti stub (baris WA requeue fail-closed, efek
# lain tetap jalan). Worker mengulang cek identitas yang sama
# tepat sebelum POST (menutup celah tukar-listener sesudah probe).
PRL_WA_STUB_URL_TETAP='http://127.0.0.1:18099/send'
PRL_WA_STUB_IDENTITY_URL='http://127.0.0.1:18099/identity'
PRL_WA_STUB_IDENTITY_MARKER='PAYLIST-WA-STUB-IDENTITY-v1'
# Cetak URL tetap, atau kosong bila absen; return 1 bila ada tetapi
# tidak persis / definisi container tidak terbaca.
# $1 WAJIB ID container 64-hex immutable (bukan nama): inspect
# tidak boleh dialihkan penggantian nama container di tengah run.
prl_wa_stub_env() { # $1=CTR_ID
  case "$1" in *[!a-f0-9]*|"") return 1;; esac
  [ "${#1}" -eq 64 ] || return 1
  local envs line url
  envs=$(docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$1" 2>/dev/null) || return 1
  line=$(printf '%s\\n' "$envs" | grep '^PAYLIST_WA_GATEWAY_URL=' | tail -n 1)
  [ -z "$line" ] && return 0
  url="${line#PAYLIST_WA_GATEWAY_URL=}"
  if [ "$url" = "$PRL_WA_STUB_URL_TETAP" ]; then
    printf '%s' "$url"
    return 0
  fi
  return 1
}
# Bukti identitas listener stub di dalam network namespace
# container target (ID immutable). 0 = penanda persis; selain itu
# listener salah/hilang/timeout = bukan stub terbukti.
prl_wa_stub_identity_ok() { # $1=CTR_ID
  case "$1" in *[!a-f0-9]*|"") return 1;; esac
  [ "${#1}" -eq 64 ] || return 1
  local body
  body=$(docker exec "$1" php -r '
    $c = curl_init("http://127.0.0.1:18099/identity");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3]);
    $r = curl_exec($c);
    echo is_string($r) ? trim($r) : "";
  ' 2>/dev/null) || return 1
  [ "$body" = "$PRL_WA_STUB_IDENTITY_MARKER" ]
}""")

# prl_run_job: identitas immutable sejak awal
sub(rl, """  # Audit47: warisi env stub WA loopback dari definisi container
  # target saja; nilai bukan-loopback ditolak sebelum fence.
  local wa_stub_url
  wa_stub_url=$(prl_wa_stub_env "$ctr") || {
    echo "FENCING-GAGAL label=$label PAYLIST_WA_GATEWAY_URL di definisi container $ctr bukan stub loopback terisolasi / tidak terbaca — fail-closed sebelum fence" >&2
    return 125; }
  local fence_php="$dir/paylist_fence.php"
  local state; state=$(prl_host_fence_state)
  if [ "$state" != "absent" ]; then
    echo "FENCE-REFUSED label=$label fence host $state — clear-verify operator diperlukan" >&2
    return 126
  fi
  if ! docker exec "$ctr" php "$fence_php" status >/dev/null 2>&1; then
    echo "FENCE-REFUSED label=$label fence container aktif/rusak/tidak terbukti absen — clear-verify operator diperlukan" >&2
    return 126
  fi
  local ctr_id image
  ctr_id=$(prl_container_id "$ctr") || { prl_die125 "label=$label ID container $ctr tidak terbukti persis"; return 125; }
  image=$(docker inspect -f '{{.Image}}' "$ctr" 2>/dev/null) || { prl_die125 "label=$label image $ctr tidak terbaca"; return 125; }""",
"""  # Audit49: identitas container target immutable — nama hanya
  # di-resolve SEKALI ke ID 64-hex di sini; seluruh inspect/exec/
  # create sesudahnya memakai ID itu, jadi penggantian nama
  # container di tengah run tidak bisa mengalihkan env/fence/job
  # ke container lain. Nama di-cek ulang terhadap ID yang sama
  # tepat sebelum docker create dan sesudah run (ack).
  local ctr_id image
  ctr_id=$(prl_container_id "$ctr") || { prl_die125 "label=$label ID container $ctr tidak terbukti persis"; return 125; }
  image=$(docker inspect -f '{{.Image}}' "$ctr_id" 2>/dev/null) || { prl_die125 "label=$label image $ctr ($ctr_id) tidak terbaca"; return 125; }
  # Warisi env stub WA tetap dari definisi container target (ID
  # immutable) saja; nilai bukan URL tetap persis ditolak sebelum
  # fence. Listener stub wajib membuktikan identitasnya; bila
  # tidak, env tidak diteruskan (payload tidak ke listener salah).
  local wa_stub_url
  wa_stub_url=$(prl_wa_stub_env "$ctr_id") || {
    echo "FENCING-GAGAL label=$label PAYLIST_WA_GATEWAY_URL di definisi container $ctr bukan URL stub tetap $PRL_WA_STUB_URL_TETAP / tidak terbaca — fail-closed sebelum fence" >&2
    return 125; }
  if [ -n "$wa_stub_url" ] && ! prl_wa_stub_identity_ok "$ctr_id"; then
    echo "STUB-IDENTITAS-GAGAL label=$label listener $PRL_WA_STUB_IDENTITY_URL di container $ctr tidak membuktikan penanda stub (listener salah/hilang) — env WA tidak diteruskan ke job, WA fail-closed requeue, tanpa kirim ke listener tak terbukti" >&2
    wa_stub_url=""
  fi
  local fence_php="$dir/paylist_fence.php"
  local state; state=$(prl_host_fence_state)
  if [ "$state" != "absent" ]; then
    echo "FENCE-REFUSED label=$label fence host $state — clear-verify operator diperlukan" >&2
    return 126
  fi
  if ! docker exec "$ctr_id" php "$fence_php" status >/dev/null 2>&1; then
    echo "FENCE-REFUSED label=$label fence container aktif/rusak/tidak terbukti absen — clear-verify operator diperlukan" >&2
    return 126
  fi""")

sub(rl, '  if ! docker exec "$ctr" php "$fence_php" acquire',
        '  if ! docker exec "$ctr_id" php "$fence_php" acquire')
sub(rl, '    --network "container:$ctr"',
        '    --network "container:$ctr_id"')
sub(rl, '  if ! docker exec "$ctr" php "$fence_php" clear-host \\',
        '  if ! docker exec "$ctr_id" php "$fence_php" clear-host \\')

# cek ulang nama->ID tepat sebelum create
sub(rl, """  local job_id
  job_id=$(docker "${create_args[@]}" "$image" "$PRL_SUPERVISOR" "$@") || {""",
"""  local ctr_id_precreate
  ctr_id_precreate=$(prl_container_id "$ctr") || ctr_id_precreate=""
  if [ "$ctr_id_precreate" != "$ctr_id" ]; then
    echo "FENCING-GAGAL label=$label generation=$generation ID container $ctr berubah sebelum create job ($ctr_id -> ${ctr_id_precreate:-tidak terbaca}) — job tidak dibuat, fence ditinggalkan kotor" >&2
    return 125
  fi
  local job_id
  job_id=$(docker "${create_args[@]}" "$image" "$PRL_SUPERVISOR" "$@") || {""")

# ---------- wg effect_outbox: identitas sebelum POST ----------
wg = W / "wg/effect_outbox.a49.php"
sub(wg, """        if (!is_string($waUrl) || $waParts === false
            || !in_array(strtolower((string)($waParts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($waParts['host'])) {
            return [false, null, 'gateway WA tidak dikonfigurasi eksplisit (PAYLIST_WA_GATEWAY_URL hilang/invalid) — fail-closed stub terisolasi, tidak ada kirim live'];
        }""",
"""        if (!is_string($waUrl) || $waParts === false
            || !in_array(strtolower((string)($waParts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($waParts['host'])) {
            return [false, null, 'gateway WA tidak dikonfigurasi eksplisit (PAYLIST_WA_GATEWAY_URL hilang/invalid) — fail-closed stub terisolasi, tidak ada kirim live'];
        }
        // Audit49: loopback saja bukan identitas. URL loopback wajib
        // PERSIS stub tetap staging dan listener wajib membuktikan
        // penanda identitas lewat GET /identity tepat sebelum POST;
        // listener lokal yang salah / stub hilang = payload TIDAK
        // dikirim (hanya probe identitas tanpa data WA), baris
        // requeue fail-closed. URL non-loopback (gateway resmi
        // produksi nanti, dipasang eksplisit operator) tidak diubah
        // jalur ini; di staging run-lib hanya mewariskan URL tetap.
        if (strtolower((string)$waParts['host']) === '127.0.0.1') {
            if ($waUrl !== 'http://127.0.0.1:18099/send') {
                return [false, null, 'URL WA loopback bukan stub tetap staging http://127.0.0.1:18099/send — ditolak, tanpa kirim'];
            }
            $idc = curl_init('http://127.0.0.1:18099/identity');
            curl_setopt_array($idc, [CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3]);
            $idBody = curl_exec($idc);
            if (!is_string($idBody) || trim($idBody) !== 'PAYLIST-WA-STUB-IDENTITY-v1') {
                return [false, null, 'identitas stub WA tidak terbukti di 127.0.0.1:18099/identity (listener salah/hilang) — payload tidak dikirim, fail-closed'];
            }
        }""")

# ---------- deV2 kontak: URL tetap persis + helper identitas ----------
kt = W / "dev2/kontak.a49.php"
s = kt.read_text()
start = s.index("function kontak_wa_stub_endpoint")
print("kontak fn lama:\n", s[start:start+1800])
