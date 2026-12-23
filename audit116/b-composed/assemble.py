#!/usr/bin/env python3
"""Audit116: rakit SATU kandidat composed immutable dari basis diterima.

Urutan overlay (persis runner iso audit110/113/115):
  1. A89 final tree (paylist/ + bayarQR/, 47 berkas)
  2. kandidat audit106 final subset + support/finaltree
  3. audit115-A final 6 berkas provenance
  4. audit116 parser exact-package (paylist_match/qris_match)
  5. audit115-B recorder catat.php strict INSERT
Plus SQL kandidat, config sanitized, package mappings,
provision final (provision-a108 + grant recorder), rendered
role grants sanitized. Tanpa secret: password config =
placeholder <dari-secret-store>, identitas journal = nol
(diprovisi saat GO). Deterministik: urutan berkas terurut,
manifest SHA-256 per berkas.
"""
import hashlib, importlib.util, json, os, shutil, subprocess, sys
sys.dont_write_bytecode = True
from pathlib import Path

HERE = Path(__file__).resolve().parent
MVP = HERE.parent.parent
BASE = HERE / "base"
OUT = HERE / "candidate"
A115 = MVP / "audit115-work"
PARSER = MVP / "audit116-work" / "a-parser"

def cp(src, dst):
    dst.parent.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(src, dst)

def sha(p):
    return hashlib.sha256(Path(p).read_bytes()).hexdigest()

if OUT.exists():
    shutil.rmtree(OUT)
(OUT / "source").mkdir(parents=True)

# 1+2+3+4: source tree
for tree in ("paylist", "bayarQR"):
    for f in sorted((BASE / "final" / tree).glob("*.php")):
        cp(f, OUT / "source" / tree / f.name)
    for f in sorted((BASE / "candidate" / "final" / tree).glob("*.php")):
        cp(f, OUT / "source" / tree / f.name)
    for name in ("containment_b.php", "containment_release.php",
                 "release_authority.php"):
        cp(A115 / "a-provenance" / "patch" / "final" / tree / name,
           OUT / "source" / tree / name)
parser_src = {
    "paylist/paylist_match.php": PARSER / "final" / "paylist" / "paylist_match.php",
    "bayarQR/qris_match.php": PARSER / "final" / "bayarQR" / "qris_match.php",
}
parser_applied = all(p.exists() for p in parser_src.values())
if parser_applied:
    for rel, src in parser_src.items():
        cp(src, OUT / "source" / rel)
cp(BASE / "candidate" / "finaltree-poin.php", OUT / "source/functions/poin.php")
cp(BASE / "candidate" / "finaltree-kontak.php", OUT / "source/functions/kontak.php")
cp(BASE / "candidate" / "support/kode_unik_alloc.php",
   OUT / "source/payment/kode_unik_alloc.php")
cp(A115 / "b-recorder/catat-patched.php", OUT / "source/paylist/catat.php")
cp(A115 / "a-provenance/candidate/db_config.php", OUT / "source/db_config.php")
cp(A115 / "a-provenance/candidate/env_loader.php", OUT / "source/env_loader.php")
cp(BASE / "candidate/checkpoint_sink.py", OUT / "source/checkpoint_sink.py")

# SQL kandidat + recorder delta
for name in ("grant-delta.sql", "marker_guard_trigger.sql",
             "notify_principal.sql", "principal-delta.sql",
             "qris-release-ddl.sql", "revoke-rawkey-v2.sql",
             "topup-ddl.sql", "validated-watch-contract.sql"):
    cp(BASE / "candidate" / name, OUT / "sql" / name)
for name in ("recorder-grant-delta.sql", "recorder-grant-rollback.sql",
             "recorder-state-check.sql"):
    cp(A115 / "b-recorder" / name, OUT / "sql" / name)

# Provision final: provision-a108 + grant recorder (patch audit114-B,
# komentar diselaraskan strict INSERT audit115; grant identik)
prov = (A115 / "a-provenance/provision-a108.py").read_text()
anchor = '''            ("INSERT", "paylist_alert_outbox", ALERT_INS),
        ]
        writer_tables_rw = [
            "paylist_log", "payment", "pelanggan", "mitra",'''
addition = '''            ("INSERT", "paylist_alert_outbox", ALERT_INS),
            # Audit114-B/115-B recorder myBCA catat.php strict
            # INSERT: append-only, SELECT config kolom query
            # + INSERT 8 kolom. Tanpa SELECT/UPDATE/DELETE
            # catat_uang, tanpa tulis config, nol settlement.
            # Kopling kode dulu baru grant; rollback cabut
            # grant dulu (recorder-grant-rollback.sql).
            ("SELECT", "catat_config", "id,secret_hash"),
            ("INSERT", "catat_uang",
             "device,source_pkg,direction,amount,"
             "raw_title,raw_text,notif_time,dedupe_key"),
        ]
        writer_tables_rw = [
            "paylist_log", "payment", "pelanggan", "mitra",'''
assert prov.count(anchor) == 1, "anchor provision tidak unik"
prov = prov.replace(anchor, addition)
(OUT / "provision").mkdir(parents=True, exist_ok=True)
(OUT / "provision/provision-final.py").write_text(prov)
cp(A115 / "b-recorder/provision-a108-recorder.patch",
   OUT / "provision/provision-a108-recorder.patch")

# Rendered role grants sanitized dari provision final
spec = importlib.util.spec_from_file_location(
    "provfinal", OUT / "provision/provision-final.py")
mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mod)
lines = ["# Rendered role grants sanitized audit116 — dari grants_for()",
         "# provision-final.py persis. Schema/host/password diprovisi",
         "# saat GO dari secret store; REQUIRE SSL + ACCOUNT LOCK",
         "# awal oleh provision. Definer = akun minimal tersendiri",
         "# (grant definer di principal-delta.sql).", ""]
for key, schema in (("wg", "<schema_wg>"), ("v2", "<schema_v2>")):
    lines.append(f"## {key} schema={schema} host-pattern={mod.HOST_PATTERN}")
    for role, grants in mod.grants_for(key).items():
        user = mod.ACCOUNTS[key][role]
        for priv, table, cols in grants:
            col = f" ({cols})" if cols else ""
            lines.append(
                f"GRANT {priv}{col} ON `{schema}`.`{table}` "
                f"TO '{user}'@'{mod.HOST_PATTERN}';")
    lines.append("")
(OUT / "provision/rendered-role-grants.sql").parent.mkdir(
    parents=True, exist_ok=True)
(OUT / "provision/rendered-role-grants.sql").write_text("\n".join(lines))

# Config otoritas sanitized: generator audit115 persis, secret placeholder
cp(A115 / "a-provenance/gen-config-a115.py",
   OUT / "config/gen-config-a115.py")
env = dict(os.environ)
for k in ("A106_RO_WG_PW", "A106_WR_WG_PW", "A106_RO_V2_PW", "A106_WR_V2_PW"):
    env[k] = "<dari-secret-store>"
cfg_out = OUT / "config/authority-config.sanitized.json"
cfg_out.parent.mkdir(parents=True, exist_ok=True)
subprocess.run([sys.executable, str(OUT / "config/gen-config-a115.py"),
                str(cfg_out), "0", "0", "0", "0", "0", "1",
                "0" * 64, "0", "1"],
               env=env, check=True, capture_output=True)
cfg = json.loads(cfg_out.read_text())
cfg["_sanitized"] = ("password=<dari-secret-store>; journal/lock identity "
                     "nol = diprovisi genesis saat GO; release_enabled "
                     "false; host/schema/server_id iso audit115 wajib "
                     "re-pin target staging saat GO2")
cfg_out.write_text(json.dumps(cfg, indent=2) + "\n")

# Package mappings exact (custody owner 22 Des + provider_packages)
mappings = {
    "_note": ("Exact package saja, substring ditolak. Consumer "
              "com.shopeepay.id BUKAN merchant: receipt kanonis tidak "
              "lahir darinya (parser audit116 + provenance audit115)."),
    "provider_packages": {
        "warganet": {"gopay": ["com.gojek.gopaymerchant"], "lainnya": []},
        "v2new": {"shopeepay": ["com.shopeepay.merchant.id"],
                  "gopay": ["com.gojek.gopaymerchant"], "lainnya": []},
    },
    "routes_g57": [
        {"name": "Netter shopeepay",
         "packages": ["com.shopeepay.merchant.id", "com.shopeepay.id"],
         "target": "v2new", "endpoint": "bayarQR/notify.php",
         "receipt_enabled_mvp": True},
        {"name": "warganet", "packages": ["com.gojek.gopaymerchant"],
         "target": "warganet", "endpoint": "paylist/notify.php"},
        {"name": "v2New (Netter)", "packages": ["com.gojek.gopaymerchant"],
         "target": "v2new", "endpoint": "bayarQR/notify.php"},
        {"name": "mybca", "packages": ["com.bca.mybca.omni.android"],
         "target": "recorder-only", "endpoint": "paylist/catat.php"},
    ],
    "parser_receipt_ref_exact_package": "com.shopeepay.merchant.id",
}
(OUT / "config/package-mappings.json").write_text(
    json.dumps(mappings, indent=2) + "\n")

# Manifest composed immutable (semua berkas kandidat kecuali manifest)
files = sorted(p for p in OUT.rglob("*") if p.is_file()
               and "__pycache__" not in p.parts)
manifest = "".join(f"{sha(p)}  ./{p.relative_to(OUT)}\n" for p in files)
(HERE / "composed-manifest.txt").write_text(manifest)
print(f"parser_applied={parser_applied}")
print(f"candidate_files={len(files)}")
print(f"composed_manifest_sha256={hashlib.sha256(manifest.encode()).hexdigest()}")
for rel in ("source/paylist/paylist_match.php", "source/bayarQR/qris_match.php",
            "source/paylist/catat.php", "provision/provision-final.py",
            "provision/rendered-role-grants.sql",
            "config/authority-config.sanitized.json",
            "config/package-mappings.json"):
    print(f"{sha(OUT / rel)}  {rel}")
