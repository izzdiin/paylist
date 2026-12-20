#!/usr/bin/env python3
"""Audit109-A harness lokal: probe allowlist + cek statis kandidat.

Runtime PHP/DB dijalankan terpisah (remote_iso.sh di laptopgrt2,
remote_exact.sh di stbjkt); harness ini tidak mengklaim runtime.
"""
import json
import os
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
CAND = os.path.join(HERE, "..", "candidate")
PROBE = os.path.join(CAND, "allowlist_probe.py")
PASS = FAIL = 0


def check(name, cond):
    global PASS, FAIL
    if cond:
        PASS += 1
        print("PASS", name)
    else:
        FAIL += 1
        print("FAIL", name)


def run_probe(path, fmt):
    r = subprocess.run([sys.executable, PROBE, "--format", fmt, path],
                       capture_output=True, text=True)
    return r, (json.loads(r.stdout) if r.stdout.strip() else {})


MARK = "SynthSecret9xQ7marker"
VALID_ENV = (
    "DB_HOST=172.20.0.1:3307\nDB_USERNAME=qris_notify_v2\n"
    f"DB_PASSWORD={MARK}\nDB_NAME=deV2\n"
    "INVOICE_DB_HOST=172.20.0.1:3307\nINVOICE_DB_NAME=deV2\n"
    "DB_TLS_MODE=require-verify\nDB_CONFIG_PHASE=phase2-final\n"
    "DB_ROLE=notify\nAPP_ENV=staging\n"
    "PAYLIST_MIDTRANS_ENV=production\n"
    "PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0\n"
)

with tempfile.TemporaryDirectory() as td:
    def fixture(name, text):
        p = os.path.join(td, name)
        with open(p, "w") as fh:
            fh.write(text)
        return p

    # Probe valid: literal disetujui keluar, secret tidak.
    r, out = run_probe(fixture("valid.env", VALID_ENV), "env")
    check("probe valid rc0+parse_ok_format", r.returncode == 0
          and out["parse_ok_format"] is True)
    check("probe valid literal disetujui keluar",
          out["fields"].get("DB_USERNAME") == "qris_notify_v2"
          and out["fields"].get("DB_CONFIG_PHASE") == "phase2-final")
    check("probe valid secret tidak keluar", MARK not in r.stdout + r.stderr)
    check("probe valid boolean target/fase",
          out["phase_role_user_match"] is True
          and out["target_host_schema_match"] is True
          and out["db_password_present"] is True)

    # Secret sintetis format-valid di field allowlist -> redacted.
    for key, val in [("DB_NAME", MARK), ("DB_USERNAME", MARK),
                     ("APP_ENV", "synthsecretlower"),
                     ("DB_HOST", "synthsecret:3307"),
                     ("DB_TLS_MODE", "synth-secret-mode"),
                     ("DB_ROLE", "synthrole"),
                     ("PAYLIST_MIDTRANS_CHECKOUT_ENABLED", "9")]:
        text = VALID_ENV
        lines = [ln for ln in text.splitlines()
                 if not ln.startswith(key + "=")]
        lines.append(f"{key}={val}")
        r, out = run_probe(fixture("smuggle.env", "\n".join(lines) + "\n"),
                           "env")
        check(f"probe redacted format-valid {key}",
              val not in r.stdout + r.stderr
              and out["fields"].get(key) == "<redacted-unexpected>"
              and out["matches_approved_literal"].get(key) is False)

    # Kunci secret lain / komentar / JSON: marker tidak keluar.
    for name, text in [
            ("secret-key", VALID_ENV + f"SMTP_PASS={MARK}\n"),
            ("comment", f"# {MARK}\n" + VALID_ENV),
            ("json-line", VALID_ENV + '{"k":"' + MARK + '"}\n')]:
        r, out = run_probe(fixture(name + ".env", text), "env")
        check(f"probe marker tidak keluar {name}",
              MARK not in r.stdout + r.stderr)

    # Format eksplisit: tanpa --format ditolak; define() di berkas env
    # tidak mengubah format; format salah tidak mengklaim parse efektif.
    r = subprocess.run([sys.executable, PROBE, fixture("v.env", VALID_ENV)],
                       capture_output=True, text=True)
    check("probe tanpa --format ditolak rc!=0", r.returncode != 0)
    php_like = ("<?php\ndefine('DB_HOST','172.20.0.1:3307');\n"
                f"define('DB_PASSWORD','{MARK}');\n"
                "define('DB_NAME','deV2');\n")
    r, out = run_probe(fixture("cfg.php", php_like), "define")
    check("probe define eksplisit field+secret aman",
          out["fields"].get("DB_HOST") == "172.20.0.1:3307"
          and MARK not in r.stdout + r.stderr
          and out["db_password_present"] is True)
    r, out = run_probe(fixture("cfg2.php", php_like), "env")
    check("probe define-text sbg env tidak infer",
          out["format_declared"] == "env" and MARK not in r.stdout + r.stderr)
    dup_define = php_like + "define('DB_NAME','deV2');\n"
    r, out = run_probe(fixture("dup.php", dup_define), "define")
    check("probe define duplikat flag", out["duplicate_keys"] is True
          and out["parse_ok_format"] is False)
    r, out = run_probe(os.path.join(td, "absent.env"), "env")
    check("probe missing aman", out["file_exists"] is False
          and out["fields"] == {})

    # Fase/peran mismatch boolean.
    bad = VALID_ENV.replace("DB_USERNAME=qris_notify_v2",
                            "DB_USERNAME=dev2_stg")
    r, out = run_probe(fixture("legacy-final.env", bad), "env")
    check("probe legacy di phase2 boolean false",
          out["phase_role_user_match"] is False)

# Cek statis kandidat PHP.
env_php = open(os.path.join(CAND, "env_loader.php")).read()
db_php = open(os.path.join(CAND, "db_config.php")).read()
probe_py = open(PROBE).read()
check("static db_config require env_loader.php persis",
      "require_once(__DIR__ . '/env_loader.php')" in db_php)
check("static tidak ada nama *_failclosed",
      "failclosed" not in env_php + db_php)
check("static tidak ada die(", "die(" not in env_php + db_php)
check("static CLI exit(1) di config_fail",
      "exit(1)" in env_php and "php_sapi_name" in env_php
      and "STDERR" in env_php)
check("static web 503 generik", "http_response_code(503)" in env_php)
check("static tepat satu mysqli_real_connect",
      db_php.count("mysqli_real_connect") == 1)
check("static connect/query ditekan warning + report off",
      "@mysqli_real_connect" in db_php
      and "MYSQLI_REPORT_OFF" in db_php
      and "connect_error" not in db_php)
check("static tanpa getenv/process-env",
      "getenv" not in env_php + db_php and "$_ENV" not in env_php + db_php)
check("static tanpa literal produksi lama",
      "192.168.11.5" not in env_php + db_php)
check("static dua fase + legacy hanya phase1",
      "'phase1-containment'" in env_php and "'phase2-final'" in env_php
      and env_php.count("'dev2_stg'") >= 1
      and "qris_notify_v2" in env_php and "a106_worker_v2" in env_php
      and "a106_writer_v2" in env_php)
check("static phase2 tls hanya require-verify (map)",
      env_php.count("'tls' => ['require-verify']") == 4)
check("static pin override ditolak",
      "A109-CFG-PIN-OVERRIDE" in env_php)
check("static probe tanpa regex bentuk _safe",
      "_FIELD_PATTERNS" not in probe_py and "_safe" not in probe_py
      and "redacted-unexpected" in probe_py)
check("static probe format eksplisit wajib",
      'required=True' in probe_py and "parse_ok_format" in probe_py)

print(f"RESULT PASS={PASS} FAIL={FAIL}")
sys.exit(1 if FAIL else 0)
