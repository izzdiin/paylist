#!/usr/bin/env python3
"""Audit108-A allowlist-output probe (kandidat, staging/iso).

Menggantikan pola dump-config + regex-redaction yang menyebabkan insiden
audit107 butir 2. Probe ini TIDAK pernah mencetak isi file: ia memparse
config lalu hanya mengeluarkan field nonsecret yang ada di allowlist,
dengan nilai yang lolos charset ketat. Kunci lain (termasuk semua secret)
tidak dikeluarkan sama sekali — bukan nama, bukan nilai, bukan panjang.
Hanya hitungan kunci tak dikenal dan boolean kehadiran secret wajib.

Pemakaian: allowlist_probe.py <path-config>   (format .env atau define() PHP)
Output: satu objek JSON ke stdout. Exit 0 selalu bila path diberikan;
keadaan file dilaporkan di field, bukan lewat traceback berisi isi file.
"""
import json
import os
import re
import stat
import sys

# Satu-satunya field yang boleh keluar. Tambah field = keputusan review.
ALLOWLIST = (
    "DB_HOST",
    "DB_NAME",
    "DB_USERNAME",
    "INVOICE_DB_HOST",
    "INVOICE_DB_NAME",
    "DB_TLS_MODE",
    "PAYLIST_MIDTRANS_ENV",
    "PAYLIST_MIDTRANS_CHECKOUT_ENABLED",
    "APP_ENV",
)

# Target staging deV2 terpin (audit107) untuk boolean kecocokan saja.
EXPECTED = {
    "DB_HOST": "172.20.0.1:3307",
    "DB_NAME": "deV2",
    "DB_USERNAME": "dev2_stg",
    "INVOICE_DB_HOST": "172.20.0.1:3307",
    "INVOICE_DB_NAME": "deV2",
}

_ENV_LINE = re.compile(r"^([A-Z][A-Z0-9_]*)=(.*)$")

# Pola nilai per field. Nilai yang tidak cocok bentuk field-nya tidak
# dikeluarkan; ini menutup penyelundupan secret lewat field allowlist.
_FIELD_PATTERNS = {
    "DB_HOST": re.compile(r"^[a-z0-9.\-]{1,63}:\d{1,5}$"),
    "INVOICE_DB_HOST": re.compile(r"^[a-z0-9.\-]{1,63}:\d{1,5}$"),
    "DB_NAME": re.compile(r"^[A-Za-z0-9_]{1,32}$"),
    "INVOICE_DB_NAME": re.compile(r"^[A-Za-z0-9_]{1,32}$"),
    "DB_USERNAME": re.compile(r"^[A-Za-z0-9_]{1,32}$"),
    "DB_TLS_MODE": re.compile(r"^(require-verify|plaintext-staging-exception)$"),
    "PAYLIST_MIDTRANS_ENV": re.compile(r"^(production|sandbox)$"),
    "PAYLIST_MIDTRANS_CHECKOUT_ENABLED": re.compile(r"^[01]$"),
    "APP_ENV": re.compile(r"^[a-z]{1,16}$"),
}


def _safe(key, value):
    if value is None:
        return None
    if _FIELD_PATTERNS[key].match(value):
        return value
    return "<invalid-format>"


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
    """Ekstrak HANYA kunci allowlist dari define('KEY','value') PHP.

    Regex dibangun per kunci allowlist, jadi nilai kunci lain tidak pernah
    tertangkap variabel mana pun di proses ini.
    """
    cfg = {}
    for key in ALLOWLIST:
        m = re.search(
            r"define\(\s*'" + re.escape(key) + r"'\s*,\s*'([^']*)'\s*\)", text
        )
        if m:
            cfg[key] = m.group(1)
    # Kehadiran password dicek sebagai boolean tanpa menangkap nilainya.
    password_present = bool(
        re.search(r"define\(\s*'DB_PASSWORD'\s*,\s*'[^']+'\s*\)", text)
    )
    return cfg, password_present


def probe(path):
    out = {
        "file_exists": False,
        "file_readable": False,
        "is_symlink": False,
        "mode_octal": None,
        "parse_ok": False,
        "malformed_lines": False,
        "duplicate_keys": False,
        "unknown_key_count": None,
        "db_password_present": False,
        "fields": {},
        "target_match": {},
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

    if "define(" in text:
        cfg, password_present = _parse_define(text)
        out["db_password_present"] = password_present
        out["unknown_key_count"] = None  # tidak dihitung pada format define
        out["parse_ok"] = bool(cfg)
    else:
        cfg, malformed, duplicate = _parse_env(text)
        out["malformed_lines"] = malformed
        out["duplicate_keys"] = duplicate
        out["db_password_present"] = bool(cfg.get("DB_PASSWORD"))
        out["unknown_key_count"] = sum(1 for k in cfg if k not in ALLOWLIST
                                        and k != "DB_PASSWORD")
        out["parse_ok"] = not malformed and not duplicate and bool(cfg)

    for key in ALLOWLIST:
        if key in cfg:
            out["fields"][key] = _safe(key, cfg[key])
    for key, expected in EXPECTED.items():
        out["target_match"][key] = cfg.get(key) == expected
    return out


def main(argv):
    if len(argv) != 2:
        print(json.dumps({"error": "usage: allowlist_probe.py <path>"}))
        return 2
    print(json.dumps(probe(argv[1]), indent=2, sort_keys=True))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
