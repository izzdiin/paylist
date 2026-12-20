#!/usr/bin/env python3
"""Audit109-A allowlist-output probe (kandidat, staging/iso).

Perbaikan dari audit108 (re-audit 7878617790): nilai TIDAK lagi lolos
karena cocok bentuk regex. Output hanya:
- literal persis yang ada di himpunan disetujui per kunci, ATAU
  "<redacted-unexpected>" untuk nilai lain apa pun — termasuk secret
  sintetis yang formatnya valid untuk field itu (mis. alfanumerik di
  DB_NAME/DB_USERNAME, lowercase di APP_ENV);
- boolean kecocokan target/fase dan boolean kehadiran password.
Format WAJIB eksplisit (--format env|define); tidak disimpulkan dari
teks yang mengandung define(). parse_ok_format hanya berarti berkas
terparse sebagai format yang dinyatakan, BUKAN bukti config efektif
yang dipakai aplikasi. Kunci di luar allowlist tidak keluar sama
sekali (bukan nama/nilai/panjang), hanya hitungan pada format env.

Pemakaian: allowlist_probe.py --format env|define <path>
"""
import argparse
import json
import os
import re
import stat
import sys

# Himpunan literal disetujui per kunci. Tambah literal = keputusan review.
APPROVED = {
    "DB_HOST": {"172.20.0.1:3307"},
    "INVOICE_DB_HOST": {"172.20.0.1:3307"},
    "DB_NAME": {"deV2"},
    "INVOICE_DB_NAME": {"deV2"},
    "DB_USERNAME": {"dev2_stg", "qris_notify_v2", "a106_worker_v2",
                    "a106_writer_v2", "a106_web_v2"},
    "DB_TLS_MODE": {"require-verify", "plaintext-staging-exception"},
    "DB_CONFIG_PHASE": {"phase1-containment", "phase2-final"},
    "DB_ROLE": {"legacy-web", "notify", "worker", "cli", "web"},
    "PAYLIST_MIDTRANS_ENV": {"production", "sandbox"},
    "PAYLIST_MIDTRANS_CHECKOUT_ENABLED": {"0", "1"},
    "APP_ENV": {"staging", "production", "development", "testing"},
}
ALLOWLIST = tuple(APPROVED.keys())

# Peta fase/peran -> user persis (sama dengan env_loader.php kandidat).
ROLE_USER = {
    ("phase1-containment", "legacy-web"): "dev2_stg",
    ("phase2-final", "notify"): "qris_notify_v2",
    ("phase2-final", "worker"): "a106_worker_v2",
    ("phase2-final", "cli"): "a106_writer_v2",
    ("phase2-final", "web"): "a106_web_v2",
}

_ENV_LINE = re.compile(r"^([A-Z][A-Z0-9_]*)=(.*)$")
REDACTED = "<redacted-unexpected>"


def _field_out(key, value):
    """Literal disetujui persis, atau redacted. Tidak ada regex bentuk."""
    if value in APPROVED[key]:
        return value
    return REDACTED


def _parse_env(text):
    cfg, malformed, duplicate = {}, False, False
    for line in text.split("\n"):
        if line.endswith("\r"):
            line = line[:-1]
        stripped = line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        m = _ENV_LINE.match(line)
        if not m:
            malformed = True
            continue
        key, value = m.group(1), m.group(2)
        if key in cfg:
            duplicate = True
            continue
        if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
            value = value[1:-1]
        cfg[key] = value
    return cfg, malformed, duplicate


def _parse_define(text):
    """Ekstrak HANYA kunci allowlist dari define('KEY','value').

    Regex dibangun per kunci allowlist; nilai kunci lain tidak pernah
    tertangkap. Duplikat define kunci allowlist = flag duplicate.
    """
    cfg, duplicate = {}, False
    for key in ALLOWLIST:
        hits = re.findall(
            r"define\(\s*'" + re.escape(key) + r"'\s*,\s*'([^']*)'\s*\)",
            text,
        )
        if len(hits) > 1:
            duplicate = True
        if hits:
            cfg[key] = hits[0]
    password_present = bool(
        re.search(r"define\(\s*'DB_PASSWORD'\s*,\s*'[^']+'\s*\)", text)
    )
    return cfg, duplicate, password_present


def probe(path, fmt):
    out = {
        "format_declared": fmt,
        "file_exists": False,
        "file_readable": False,
        "is_symlink": False,
        "mode_octal": None,
        # parse_ok_format != config efektif; lihat docstring.
        "parse_ok_format": False,
        "malformed_lines": False,
        "duplicate_keys": False,
        "unknown_key_count": None,
        "db_password_present": False,
        "fields": {},
        "field_present": {},
        "matches_approved_literal": {},
        "phase_role_user_match": False,
        "target_host_schema_match": False,
    }
    try:
        st = os.lstat(path)
    except OSError:
        return out
    out["file_exists"] = True
    out["is_symlink"] = stat.S_ISLNK(st.st_mode)
    out["mode_octal"] = oct(stat.S_IMODE(st.st_mode))
    out["file_readable"] = bool(st.st_mode & 0o444) and os.access(path, os.R_OK)
    if not stat.S_ISREG(st.st_mode) or not out["file_readable"]:
        return out
    try:
        with open(path, "rb") as fh:
            raw = fh.read(262144)
    except OSError:
        return out
    text = raw.decode("utf-8", errors="replace")

    if fmt == "define":
        cfg, duplicate, password_present = _parse_define(text)
        out["db_password_present"] = password_present
        out["duplicate_keys"] = duplicate
        out["unknown_key_count"] = None
        out["parse_ok_format"] = bool(cfg) and not duplicate
    else:
        cfg, malformed, duplicate = _parse_env(text)
        out["malformed_lines"] = malformed
        out["duplicate_keys"] = duplicate
        out["db_password_present"] = bool(cfg.get("DB_PASSWORD"))
        out["unknown_key_count"] = sum(
            1 for k in cfg if k not in APPROVED and k != "DB_PASSWORD")
        out["parse_ok_format"] = not malformed and not duplicate and bool(cfg)

    for key in ALLOWLIST:
        out["field_present"][key] = key in cfg
        out["matches_approved_literal"][key] = (
            key in cfg and cfg[key] in APPROVED[key])
        if key in cfg:
            out["fields"][key] = _field_out(key, cfg[key])
    expected_user = ROLE_USER.get(
        (cfg.get("DB_CONFIG_PHASE"), cfg.get("DB_ROLE")))
    out["phase_role_user_match"] = (
        expected_user is not None and cfg.get("DB_USERNAME") == expected_user)
    out["target_host_schema_match"] = (
        cfg.get("DB_HOST") == "172.20.0.1:3307"
        and cfg.get("INVOICE_DB_HOST") == "172.20.0.1:3307"
        and cfg.get("DB_NAME") == "deV2"
        and cfg.get("INVOICE_DB_NAME") == "deV2")
    return out


def main(argv):
    parser = argparse.ArgumentParser()
    parser.add_argument("--format", required=True, choices=("env", "define"))
    parser.add_argument("path")
    args = parser.parse_args(argv[1:])
    print(json.dumps(probe(args.path, args.format), indent=2, sort_keys=True))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
