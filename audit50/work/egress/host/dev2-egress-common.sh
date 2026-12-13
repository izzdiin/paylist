#!/bin/bash
# Audit50 — pustaka bersama egress deV2 staging (di-source, bukan
# dieksekusi langsung). Menjawab P1 egress re-audit ChatGPT PR #8
# 7673656985 (Audit49):
#  1) Identitas terkonfigurasi divalidasi SEBELUM admisi/start/
#     unpause: nama di-resolve sekali ke ID container immutable
#     64-hex yang wajib cocok pin persisten
#     /var/lib/dev2-egress/pinned-identity (container+network+
#     sink+db+image), tepat satu network html_default ber-ID pin
#     (bridge, IPv6 mati, subnet/gateway persis), IP terkonfigurasi
#     (IPAMConfig) persis, IPv6 terkonfigurasi/runtime apa pun
#     ditolak, DNS/extra_hosts/sysctl/restart/port persis.
#     Penggantian container/network (ID berubah) = ditolak sampai
#     operator menjalankan admisi --pin-current secara eksplisit
#     saat container berhenti/pause.
#  2) Lifecycle lock BERSAMA admisi+rekonsiliasi
#     (/var/lock/dev2-egress-lifecycle.lock). Verify mengambil
#     shared lock yang sama kecuali dipanggil pemegang lock.
#  3) Marker terikat ID container+network (verified, paused-by,
#     admission-failed, reconcile-failed): marker ID lain tidak
#     pernah memberi hak unpause.
#  4) Pause gagal / lock timeout / identitas salah saat jalan =
#     deny independen per IP aktual + 172.20.0.4 (mode deny
#     dev2-egress-firewall.sh) dibuktikan check-deny, bukan
#     sekadar exit 1. Pause manual/tak terkait tidak di-unpause.
# Root host yang mengubah docker/firewall/pin manual tetap di
# luar model ancaman (root bisa mengubah apa pun).
# Override path/binary hanya untuk uji stub dan hanya bila
# DEV2_EGRESS_ALLOW_TEST_OVERRIDES=1 (unit/cron produksi tidak
# pernah menyetelnya); override tercatat di stderr.

export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

EGRESS_NETWORK_NAME=html_default
EGRESS_SUBNET=172.20.0.0/16
EGRESS_GATEWAY=172.20.0.1
DEV2_IP=172.20.0.4
SINK_IP=172.20.0.250
DB_IP=172.20.0.5
# Image persis (sinkron dengan validator python di bawah +
# compose.egress.yml untuk deV2). Ganti image = ubah di sini +
# pin ulang eksplisit.
DEV2_IMAGE=sha256:5670c236aa853639ff994fc3ba5a06149f435b2d99d4e8bda62df7a9eab28988
SINK_IMAGE=sha256:95841b52afccd2e35c8dc984e4c6b2d5e6d2f95d8349bfdca504c92358f135d8
DB_IMAGE=sha256:8ed1c0b6a8dda02abf6f747ac8c7e6f90597c50e15a5ccd4686ab7797a1fa167

if [ "${DEV2_EGRESS_ALLOW_TEST_OVERRIDES:-}" = "1" ]; then
  echo "DEV2-EGRESS-TEST-OVERRIDE aktif (hanya uji stub)" >&2
  DOCKER_BIN="${DEV2_EGRESS_DOCKER_BIN:-docker}"
  FIREWALL_BIN="${DEV2_EGRESS_FIREWALL_BIN:-/usr/local/sbin/dev2-egress-firewall.sh}"
  VERIFY_BIN="${DEV2_EGRESS_VERIFY_BIN:-/usr/local/sbin/dev2-egress-verify.sh}"
  RECONCILE_BIN="${DEV2_EGRESS_RECONCILE_BIN:-/usr/local/sbin/dev2-egress-reconcile.sh}"
  LIFECYCLE_LOCK="${DEV2_EGRESS_LIFECYCLE_LOCK:-/var/lock/dev2-egress-lifecycle.lock}"
  PIN_FILE="${DEV2_EGRESS_PIN_FILE:-/var/lib/dev2-egress/pinned-identity}"
  MARKER_DIR="${DEV2_EGRESS_MARKER_DIR:-/run}"
  ADMISSION_LOCK_WAIT="${DEV2_EGRESS_ADMISSION_LOCK_WAIT:-90}"
  RECONCILE_LOCK_WAIT="${DEV2_EGRESS_RECONCILE_LOCK_WAIT:-45}"
  VERIFY_LOCK_WAIT="${DEV2_EGRESS_VERIFY_LOCK_WAIT:-20}"
else
  DOCKER_BIN=docker
  FIREWALL_BIN=/usr/local/sbin/dev2-egress-firewall.sh
  VERIFY_BIN=/usr/local/sbin/dev2-egress-verify.sh
  RECONCILE_BIN=/usr/local/sbin/dev2-egress-reconcile.sh
  LIFECYCLE_LOCK=/var/lock/dev2-egress-lifecycle.lock
  PIN_FILE=/var/lib/dev2-egress/pinned-identity
  MARKER_DIR=/run
  ADMISSION_LOCK_WAIT=90
  RECONCILE_LOCK_WAIT=45
  VERIFY_LOCK_WAIT=20
fi

PAUSED_MARKER="$MARKER_DIR/dev2-egress-paused-by-reconcile"
VERIFIED_MARKER="$MARKER_DIR/dev2-egress-verified"
ADMISSION_FAILED_MARKER="$MARKER_DIR/dev2-egress-admission-failed"
RECONCILE_FAILED_MARKER="$MARKER_DIR/dev2-egress-reconcile-failed"
PREARM_FAILED_MARKER="$MARKER_DIR/dev2-egress-prearm-failed"
HOOK_FAILED_MARKER="$MARKER_DIR/dev2-egress-hook-failed"

CTR_ID=unknown; CTR_STATUS=unknown; CTR_PAUSED=false
CTR_CONFIGURED_IP=""; CTR_RUNTIME_IP=""; CTR_ACTUAL_IPS=""
CTR_REASON=""; NET_ID=unknown
SINK_ID=unknown; SINK_STATUS=unknown; SINK_PAUSED=false
DB_ID=unknown; DB_STATUS=unknown; DB_PAUSED=false
PIN_CONTAINER_ID=""; PIN_NETWORK_ID=""; PIN_SINK_ID=""; PIN_DB_ID=""

sanitize_value() { printf '%s' "$1" | tr -c 'A-Za-z0-9._:/@+-' '_'; }

write_marker() { # $1=path $2=reason [k=v ...] — atomik, ID-bound
  local path="$1" reason="$2"; shift 2
  local tmp="$path.tmp.$$" kv
  {
    printf 'container_id=%s\n' "$(sanitize_value "${CTR_ID:-unknown}")"
    printf 'network_id=%s\n' "$(sanitize_value "${NET_ID:-unknown}")"
    printf 'reason=%s\n' "$(sanitize_value "$reason")"
    printf 'at=%s\n' "$(date -Is)"
    printf 'pid=%s\n' "$$"
    for kv in "$@"; do
      printf '%s=%s\n' "$(sanitize_value "${kv%%=*}")" "$(sanitize_value "${kv#*=}")"
    done
  } > "$tmp" 2>/dev/null || return 1
  chmod 600 "$tmp" 2>/dev/null || true
  mv -f "$tmp" "$path" 2>/dev/null || { rm -f "$tmp"; return 1; }
}

marker_field() { # $1=path $2=field -> nilai atau kosong
  [ -f "$1" ] || return 0
  sed -n "s/^$2=//p" "$1" 2>/dev/null | head -n 1
}

paused_marker_is_ours() {
  [ -f "$PAUSED_MARKER" ] || return 1
  [ "$(marker_field "$PAUSED_MARKER" container_id)" = "$CTR_ID" ] || return 1
  [ "$(marker_field "$PAUSED_MARKER" network_id)" = "$NET_ID" ] || return 1
  case "$CTR_ID" in *[!0-9a-f]*|"") return 1;; esac
  [ "${#CTR_ID}" -eq 64 ]
}

load_pin() {
  PIN_CONTAINER_ID=""; PIN_NETWORK_ID=""; PIN_SINK_ID=""; PIN_DB_ID=""
  local pin_image="" pin_sink_image="" pin_db_image="" k v
  [ -f "$PIN_FILE" ] || { echo "EGRESS-PIN: berkas pin tidak ada ($PIN_FILE), admisi ditolak fail-closed" >&2; return 1; }
  while IFS='=' read -r k v; do
    case "$k" in
      container_id) PIN_CONTAINER_ID="$v";;
      network_id) PIN_NETWORK_ID="$v";;
      sink_id) PIN_SINK_ID="$v";;
      db_id) PIN_DB_ID="$v";;
      container_image) pin_image="$v";;
      sink_image) pin_sink_image="$v";;
      db_image) pin_db_image="$v";;
    esac
  done < "$PIN_FILE"
  local id
  for id in "$PIN_CONTAINER_ID" "$PIN_NETWORK_ID" "$PIN_SINK_ID" "$PIN_DB_ID"; do
    case "$id" in *[!0-9a-f]*|"") echo "EGRESS-PIN: ID pin tidak valid 64-hex" >&2; return 1;; esac
    [ "${#id}" -eq 64 ] || { echo "EGRESS-PIN: ID pin tidak valid 64-hex" >&2; return 1; }
  done
  if [ "$pin_image" != "$DEV2_IMAGE" ] || [ "$pin_sink_image" != "$SINK_IMAGE" ] || [ "$pin_db_image" != "$DB_IMAGE" ]; then
    echo "EGRESS-PIN: image pin menyimpang dari image persis yang diharapkan" >&2; return 1
  fi
  return 0
}

write_pin() { # $1=ctr $2=net $3=sink $4=db
  local dir tmp
  dir=$(dirname "$PIN_FILE"); tmp="$PIN_FILE.tmp.$$"
  mkdir -p "$dir" || return 1
  chmod 700 "$dir" 2>/dev/null || true
  {
    printf 'container_id=%s\n' "$1"
    printf 'network_id=%s\n' "$2"
    printf 'sink_id=%s\n' "$3"
    printf 'db_id=%s\n' "$4"
    printf 'container_image=%s\n' "$DEV2_IMAGE"
    printf 'sink_image=%s\n' "$SINK_IMAGE"
    printf 'db_image=%s\n' "$DB_IMAGE"
    printf 'pinned_at=%s\n' "$(date -Is)"
    printf 'pinned_by=dev2-staging-admission --pin-current (operator eksplisit)\n'
  } > "$tmp" || return 1
  chmod 600 "$tmp" || return 1
  mv -f "$tmp" "$PIN_FILE"
}

# Validator python: JSON inspect lewat env, hasil key=value.
# Selalu mencetak field identitas aktual (untuk deny/pause)
# walau VALID=0, supaya penahanan memakai ID/IP aktual.
validate_network() { # $1=pin|nopin ; mengisi NET_ID
  local mode="${1:-pin}" json out
  json=$("$DOCKER_BIN" network inspect "$EGRESS_NETWORK_NAME" </dev/null 8>&- 2>/dev/null) || {
    NET_ID=unknown; echo "EGRESS-IDENTITAS: network $EGRESS_NETWORK_NAME tidak terbaca" >&2; return 1; }
  out=$(EGRESS_NETWORK_JSON="$json" python3 - "$mode" "${PIN_NETWORK_ID:-}" <<'PY'
import json,os,re,sys
mode,pin=sys.argv[1],sys.argv[2]
def emit(valid,reason,net_id="unknown"):
    print("VALID=%d"%valid); print("REASON=%s"%re.sub(r'[^A-Za-z0-9._:/@+-]','_',reason))
    print("NET_ID=%s"%net_id)
try:
    data=json.loads(os.environ["EGRESS_NETWORK_JSON"])
    assert isinstance(data,list) and len(data)==1
    n=data[0]
except Exception:
    emit(0,"network-json-tidak-valid"); sys.exit(0)
net_id=n.get("Id") or "unknown"
def bad(r): emit(0,r,net_id); sys.exit(0)
if not re.fullmatch(r'[0-9a-f]{64}',net_id): bad("network-id-tidak-valid")
if mode=="pin" and net_id!=pin: bad("network-id-berbeda-dari-pin-penggantian-network")
if n.get("Name")!="html_default": bad("network-nama-tak-dikenal:%s"%n.get("Name"))
if n.get("Driver")!="bridge": bad("network-driver-tak-dikenal:%s"%n.get("Driver"))
if n.get("Scope")!="local": bad("network-scope-tak-dikenal:%s"%n.get("Scope"))
if n.get("EnableIPv6") is not False: bad("network-ipv6-aktif")
ipam=n.get("IPAM") or {}
if ipam.get("Driver")!="default": bad("network-ipam-driver-tak-dikenal")
cfg=ipam.get("Config") or []
if len(cfg)!=1: bad("network-ipam-config-tidak-tunggal")
c=cfg[0] or {}
if ":" in str(c.get("Subnet","")) or ":" in str(c.get("Gateway","")): bad("network-ipv6-subnet")
if c.get("Subnet")!="172.20.0.0/16" or c.get("Gateway")!="172.20.0.1":
    bad("network-subnet-gateway-menyimpang:%s/%s"%(c.get("Subnet"),c.get("Gateway")))
opts=n.get("Options") or {}
for k,v in opts.items():
    if "ipv6" in str(k).lower() and str(v).lower() in ("true","1"): bad("network-ipv6-option-aktif")
emit(1,"ok",net_id)
PY
) || { NET_ID=unknown; echo "EGRESS-IDENTITAS: validator network gagal jalan" >&2; return 1; }
  local valid=0 reason="" k v
  while IFS='=' read -r k v; do
    case "$k" in VALID) valid="$v";; REASON) reason="$v";; NET_ID) NET_ID="$v";; esac
  done <<EOF
$out
EOF
  if [ "$valid" != "1" ]; then
    echo "EGRESS-IDENTITAS: network ditolak: $reason" >&2; return 1
  fi
  return 0
}

# validate_container role name mode pin|nopin
# mode configured: konfigurasi persis (runtime bila jalan juga
#   dicek); runtime: wajib running/paused + runtime persis.
# Mengisi globals per role; return 0 valid, 1 tidak valid.
validate_container() {
  local role="$1" name="$2" mode="$3" pinmode="$4"
  local expected_id=""
  case "$role" in
    dev2) expected_id="$PIN_CONTAINER_ID";;
    sink) expected_id="$PIN_SINK_ID";;
    db) expected_id="$PIN_DB_ID";;
  esac
  [ "$pinmode" = "pin" ] || expected_id=""
  local json out
  json=$("$DOCKER_BIN" inspect "$name" </dev/null 8>&- 2>/dev/null) || {
    case "$role" in
      dev2) CTR_ID=unknown; CTR_STATUS=tidak-ada; CTR_PAUSED=false; CTR_ACTUAL_IPS=""; CTR_REASON="container-tidak-ada";;
      sink) SINK_ID=unknown; SINK_STATUS=tidak-ada; SINK_PAUSED=false;;
      db) DB_ID=unknown; DB_STATUS=tidak-ada; DB_PAUSED=false;;
    esac
    echo "EGRESS-IDENTITAS: container $name tidak ada/tidak terbaca" >&2; return 1; }
  out=$(EGRESS_INSPECT_JSON="$json" python3 - "$role" "$mode" "$expected_id" "${NET_ID:-unknown}" <<'PY'
import json,os,re,sys
role,mode,expected_id,net_id=sys.argv[1],sys.argv[2],sys.argv[3],sys.argv[4]
ROLES={
 "dev2":{"name":"/deV2","ip":"172.20.0.4","mac":"02:42:ac:14:00:04",
   "image":"sha256:5670c236aa853639ff994fc3ba5a06149f435b2d99d4e8bda62df7a9eab28988",
   "restart":"no","configured_ip_required":True,
   "dns":["172.20.0.250"],
   "extra_hosts":sorted("%s:172.20.0.250"%h for h in [
     "api.fonnte.com","wa.netter.my.id","wawarga.netter.my.id","smtp.zoho.com",
     "tripay.co.id","assets.tripay.co.id","api.midtrans.com","app.midtrans.com",
     "api.sandbox.midtrans.com","app.sandbox.midtrans.com","www.google.com",
     "web.whatsapp.com","bill.netterhome.net","nominatim.openstreetmap.org",
     "router.project-osrm.org"]),
   "sysctls":{"net.ipv6.conf.all.disable_ipv6":"1"},
   "ports":{"80/tcp":[{"HostIp":"","HostPort":"4600"}]}},
 "sink":{"name":"/staging-sink","ip":"172.20.0.250","mac":"02:42:ac:14:00:fa",
   "image":"sha256:95841b52afccd2e35c8dc984e4c6b2d5e6d2f95d8349bfdca504c92358f135d8",
   "restart":"unless-stopped","configured_ip_required":True,
   "dns":[],"extra_hosts":[],"sysctls":{},"ports":{}},
 "db":{"name":"/deV2-db-iso","ip":"172.20.0.5","mac":"02:42:ac:14:00:05",
   "image":"sha256:8ed1c0b6a8dda02abf6f747ac8c7e6f90597c50e15a5ccd4686ab7797a1fa167",
   "restart":"unless-stopped","configured_ip_required":False,
   "dns":[],"extra_hosts":[],"sysctls":{},
   "ports":{"3306/tcp":[{"HostIp":"172.20.0.1","HostPort":"3307"}]}},
}
exp=ROLES[role]
fields={"VALID":0,"REASON":"belum-divalidasi","ID":"unknown","STATUS":"unknown",
        "PAUSED":"false","CONFIGURED_IP":"","RUNTIME_IP":"","ACTUAL_IPS":""}
def emit():
    for k in ("VALID","REASON","ID","STATUS","PAUSED","CONFIGURED_IP","RUNTIME_IP","ACTUAL_IPS"):
        print("%s=%s"%(k,re.sub(r'[^A-Za-z0-9._:/@+,-]','_',str(fields[k]))))
def bad(reason):
    fields["VALID"]=0; fields["REASON"]=reason; emit(); sys.exit(0)
try:
    data=json.loads(os.environ["EGRESS_INSPECT_JSON"])
    assert isinstance(data,list) and len(data)==1
    d=data[0]
except Exception:
    bad("inspect-json-tidak-valid")
state=d.get("State") or {}; hc=d.get("HostConfig") or {}
fields["ID"]=d.get("Id") or "unknown"
fields["STATUS"]=state.get("Status") or "unknown"
fields["PAUSED"]="true" if state.get("Paused") else "false"
nets=(d.get("NetworkSettings") or {}).get("Networks") or {}
# IP aktual untuk deny, apa pun hasil validasi.
ips=[]
for ep in nets.values():
    if isinstance(ep,dict):
        for cand in (ep.get("IPAddress"),(ep.get("IPAMConfig") or {}).get("IPv4Address")):
            if cand and re.fullmatch(r'\d+\.\d+\.\d+\.\d+',str(cand)) and cand not in ips:
                ips.append(str(cand))
fields["ACTUAL_IPS"]=",".join(ips)
ep=nets.get("html_default") or {}
if isinstance(ep,dict):
    fields["CONFIGURED_IP"]=(ep.get("IPAMConfig") or {}).get("IPv4Address") or ""
    fields["RUNTIME_IP"]=ep.get("IPAddress") or ""
if not re.fullmatch(r'[0-9a-f]{64}',str(fields["ID"])): bad("container-id-tidak-valid")
if expected_id and fields["ID"]!=expected_id:
    bad("container-id-berbeda-dari-pin-penggantian-container")
if d.get("Name")!=exp["name"]: bad("container-nama-menyimpang:%s"%d.get("Name"))
if d.get("Image")!=exp["image"]: bad("container-image-menyimpang")
if hc.get("NetworkMode") not in ("html_default",net_id):
    bad("network-mode-tak-dikenal:%s"%hc.get("NetworkMode"))
if sorted(nets.keys())!=["html_default"]:
    bad("network-tak-dikenal-atau-ganda:%s"%",".join(sorted(nets.keys())))
if not isinstance(ep,dict): bad("endpoint-network-tidak-valid")
if ep.get("NetworkID")!=net_id: bad("endpoint-network-id-menyimpang")
ipam=ep.get("IPAMConfig") or {}
if ipam.get("IPv6Address"): bad("ipv6-terkonfigurasi-ditolak")
if ipam.get("LinkLocalIPs"): bad("link-local-ip-terkonfigurasi-ditolak")
cfg_ip=ipam.get("IPv4Address") or ""
if exp["configured_ip_required"] and cfg_ip!=exp["ip"]:
    bad("ip-terkonfigurasi-menyimpang:%s"%cfg_ip)
if cfg_ip and cfg_ip!=exp["ip"]: bad("ip-terkonfigurasi-menyimpang:%s"%cfg_ip)
if ep.get("DriverOpts"): bad("driver-opts-tak-dikenal-ditolak")
if ep.get("Links"): bad("links-tak-dikenal-ditolak")
aliases=ep.get("Aliases") or []
allowed_alias={exp["name"].lstrip("/"),str(fields["ID"])[:12]}
if not set(aliases).issubset(allowed_alias):
    bad("alias-network-tak-dikenal:%s"%",".join(sorted(set(aliases)-allowed_alias)))
if ep.get("GlobalIPv6Address") or ep.get("IPv6Gateway") or ep.get("GlobalIPv6PrefixLen"):
    bad("ipv6-runtime-ditolak")
if hc.get("Privileged"): bad("container-privileged-ditolak")
if hc.get("CapAdd"): bad("cap-add-tak-dikenal-ditolak")
if (hc.get("RestartPolicy") or {}).get("Name")!=exp["restart"]:
    bad("restart-policy-menyimpang:%s"%(hc.get("RestartPolicy") or {}).get("Name"))
if sorted(hc.get("Dns") or [])!=sorted(exp["dns"]): bad("dns-menyimpang")
if sorted(hc.get("ExtraHosts") or [])!=exp["extra_hosts"]: bad("extra-hosts-menyimpang")
if (hc.get("Sysctls") or {})!=exp["sysctls"]: bad("sysctl-ipv6-menyimpang")
ports=hc.get("PortBindings") or {}
# HostIp kosong dan 0.0.0.0 setara untuk binding deV2.
norm={}
for k,v in ports.items():
    norm[k]=sorted((("" if (b.get("HostIp") in ("",None,"0.0.0.0")) else b.get("HostIp")),b.get("HostPort")) for b in (v or []))
expnorm={}
for k,v in exp["ports"].items():
    expnorm[k]=sorted((b.get("HostIp") or "",b.get("HostPort")) for b in v)
if norm!=expnorm: bad("port-bindings-menyimpang")
status=fields["STATUS"]; paused=fields["PAUSED"]=="true"
if mode=="runtime" and status not in ("running","paused"):
    bad("container-tidak-jalan:%s"%status)
if status in ("running","paused"):
    if ep.get("IPAddress")!=exp["ip"]:
        bad("ip-runtime-menyimpang:%s"%ep.get("IPAddress"))
    if ep.get("IPPrefixLen")!=16: bad("ip-prefix-runtime-menyimpang")
    if ep.get("Gateway")!="172.20.0.1": bad("gateway-runtime-menyimpang")
    if ep.get("MacAddress")!=exp["mac"]: bad("mac-runtime-menyimpang")
    if not re.fullmatch(r'[0-9a-f]{64}',str(ep.get("EndpointID") or "")):
        bad("endpoint-id-tidak-valid")
else:
    if ep.get("IPAddress") and ep.get("IPAddress")!=exp["ip"]:
        bad("ip-runtime-basi-menyimpang:%s"%ep.get("IPAddress"))
    if ep.get("MacAddress") and ep.get("MacAddress")!=exp["mac"]:
        bad("mac-basi-menyimpang")
fields["VALID"]=1; fields["REASON"]="ok"; emit()
PY
) || { echo "EGRESS-IDENTITAS: validator container $name gagal jalan" >&2; return 1; }
  local valid=0 k v id=unknown status=unknown paused=false cfg="" runtime="" actual="" reason=""
  while IFS='=' read -r k v; do
    case "$k" in
      VALID) valid="$v";; REASON) reason="$v";; ID) id="$v";;
      STATUS) status="$v";; PAUSED) paused="$v";;
      CONFIGURED_IP) cfg="$v";; RUNTIME_IP) runtime="$v";;
      ACTUAL_IPS) actual="$v";;
    esac
  done <<EOF
$out
EOF
  case "$role" in
    dev2) CTR_ID="$id"; CTR_STATUS="$status"; CTR_PAUSED="$paused"
          CTR_CONFIGURED_IP="$cfg"; CTR_RUNTIME_IP="$runtime"
          CTR_ACTUAL_IPS="$actual"; CTR_REASON="$reason";;
    sink) SINK_ID="$id"; SINK_STATUS="$status"; SINK_PAUSED="$paused";;
    db) DB_ID="$id"; DB_STATUS="$status"; DB_PAUSED="$paused";;
  esac
  if [ "$valid" != "1" ]; then
    echo "EGRESS-IDENTITAS: $name ditolak sebelum admisi: $reason (id=$id status=$status)" >&2
    return 1
  fi
  return 0
}

# Identitas deV2 lengkap: pin + network + container terkonfigurasi.
# Return 0 hanya bila semua persis; globals tetap terisi untuk
# penahanan bila gagal.
validate_dev2_identity() { # $1=pin|nopin $2=configured|runtime
  local pinmode="${1:-pin}" mode="${2:-configured}" rc=0
  if [ "$pinmode" = "pin" ]; then load_pin || rc=1; fi
  validate_network "$pinmode" || rc=1
  validate_container dev2 deV2 "$mode" "$pinmode" || rc=1
  return "$rc"
}

validate_deps_identity() { # $1=pin|nopin $2=configured|runtime
  local pinmode="${1:-pin}" mode="${2:-configured}" rc=0
  validate_container sink staging-sink "$mode" "$pinmode" || rc=1
  validate_container db deV2-db-iso "$mode" "$pinmode" || rc=1
  return "$rc"
}

# Deny independen: buktikan dengan check-deny per IP.
# IP di luar rentang docker privat / LAN host ditolak firewall.
containment_deny() { # $1=reason [ip ...]
  local reason="$1"; shift
  local ips="$DEV2_IP" ip
  for ip in "$@"; do
    [ -n "$ip" ] || continue
    case " $ips " in *" $ip "*) ;; *) ips="$ips $ip";; esac
  done
  # ACTUAL_IPS koma -> spasi
  local actual_spaced
  actual_spaced=$(printf '%s' "${CTR_ACTUAL_IPS:-}" | tr ',' ' ')
  for ip in $actual_spaced; do
    case " $ips " in *" $ip "*) ;; *) ips="$ips $ip";; esac
  done
  echo "EGRESS-DENY-INDEPENDEN: $reason ips=$ips" >&2
  # shellcheck disable=SC2086
  if ! "$FIREWALL_BIN" deny $ips 8>&-; then
    echo "EGRESS-DENY-INDEPENDEN-GAGAL: firewall deny gagal ($reason), containment TIDAK terbukti" >&2
    return 1
  fi
  for ip in $ips; do
    if ! "$FIREWALL_BIN" check-deny "$ip" 8>&- >/dev/null; then
      echo "EGRESS-DENY-INDEPENDEN-GAGAL: check-deny $ip gagal ($reason), containment TIDAK terbukti" >&2
      return 1
    fi
  done
  echo "EGRESS-DENY-INDEPENDEN-OK: terbukti check-deny ips=$ips ($reason)"
  return 0
}

# Pause deV2 aktual (by ID) bila jalan; marker hanya bila kita
# yang mentransisikan running->paused. Return:
#  0 contained (paused/stopped, termasuk pause kita berhasil)
#  1 pause gagal (deny independen sudah dicoba; lihat log)
ensure_contained() { # $1=reason
  local reason="$1"
  # Segarkan state tanpa menuntut identitas valid.
  validate_container dev2 deV2 configured pin >/dev/null 2>&1 || true
  case "$CTR_STATUS|$CTR_PAUSED" in
    "running|false")
      if "$DOCKER_BIN" pause "$CTR_ID" </dev/null 8>&- >/dev/null 2>&1; then
        validate_container dev2 deV2 configured pin >/dev/null 2>&1 || true
        if [ "$CTR_STATUS" = "paused" ] || { [ "$CTR_STATUS" = "running" ] && [ "$CTR_PAUSED" = "true" ]; }; then
          write_marker "$PAUSED_MARKER" "$reason" || true
          echo "EGRESS-FAIL-CLOSED: deV2 id=$CTR_ID di-pause ($reason)"
          return 0
        fi
        echo "EGRESS-FAIL-CLOSED-GAGAL: pause dilaporkan sukses tapi state $CTR_STATUS|$CTR_PAUSED" >&2
      else
        echo "EGRESS-FAIL-CLOSED-GAGAL: docker pause id=$CTR_ID gagal ($reason)" >&2
      fi
      containment_deny "pause-gagal:$reason"
      return 1
      ;;
    "paused|true"|"running|true")
      echo "EGRESS-FAIL-CLOSED: deV2 id=$CTR_ID sudah paused ($reason)"
      return 0
      ;;
    *)
      echo "EGRESS-FAIL-CLOSED: deV2 id=$CTR_ID tidak jalan ($CTR_STATUS, $reason), tidak diterima"
      return 0
      ;;
  esac
}

# Lifecycle lock bersama. Pada timeout: deny independen +
# marker gagal pemanggil + exit 1 (containment dibuktikan deny,
# bukan diasumsikan dari lock orang lain).
acquire_lifecycle_lock() { # $1=wait $2=caller admission|reconcile
  local wait_s="$1" caller="$2"
  exec 8>"$LIFECYCLE_LOCK" || { echo "EGRESS-LOCK-GAGAL: tidak bisa membuka $LIFECYCLE_LOCK" >&2; exit 1; }
  if flock -w "$wait_s" 8; then
    export DEV2_EGRESS_LIFECYCLE_HELD=1
    return 0
  fi
  echo "EGRESS-LOCK-TIMEOUT: lifecycle lock sibuk ${wait_s}dtk ($caller), containment dibuktikan deny independen" >&2
  # Identitas best-effort untuk marker/deny IP aktual.
  load_pin >/dev/null 2>&1 || true
  validate_network pin >/dev/null 2>&1 || true
  validate_container dev2 deV2 configured pin >/dev/null 2>&1 || true
  local deny_rc=0
  containment_deny "lock-timeout-$caller" || deny_rc=1
  rm -f "$VERIFIED_MARKER"
  if [ "$caller" = "admission" ]; then
    write_marker "$ADMISSION_FAILED_MARKER" "lock-timeout" "deny_rc=$deny_rc" || true
  else
    write_marker "$RECONCILE_FAILED_MARKER" "lock-timeout" "deny_rc=$deny_rc" || true
  fi
  exit 1
}

firewall_check_ok() { "$FIREWALL_BIN" check 8>&- >/dev/null 2>&1; }
deny_present() { "$FIREWALL_BIN" deny-present 8>&- >/dev/null 2>&1; }
