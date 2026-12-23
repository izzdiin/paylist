#!/usr/bin/env python3
"""Audit108-A harness disposable (staging/iso saja, nol koneksi produksi).

Tidak ada socket/koneksi DB di file ini: "koneksi" adalah stub penghitung.
Validator Python di bawah adalah MODEL REFERENSI yang mencerminkan aturan
kandidat PHP (env_loader_failclosed.php) baris demi aturan; cek statis
mengikat sumber PHP ke spesifikasi yang sama (pin, urutan, larangan).
Eksekusi runtime PHP = NOT RUN di VM ini (tidak ada php/docker) dan wajib
dijalankan di container iso disposable sebelum cutover apa pun.
"""
import json
import os
import re
import stat
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
CAND = os.path.join(HERE, "..", "candidate")
MARKER = "SYNTHETIC_SECRET_A108_DO_NOT_PRINT_0123456789abcdef"

PASS = 0
FAIL = 0
FAILURES = []


def check(name, cond, detail=""):
    global PASS, FAIL
    if cond:
        PASS += 1
        print(f"PASS {name}")
    else:
        FAIL += 1
        FAILURES.append(name)
        print(f"FAIL {name} {detail}")


# --- Model referensi: cermin a108_parse_env_file/a108_validate_target ---
TARGET = {
    "hostport": "172.20.0.1:3307", "host": "172.20.0.1", "port": 3307,
    "schema": "deV2", "user": "dev2_stg",
    "current_user": "dev2_stg@%", "version_prefix": "11.4.14-MariaDB",
    "server_port": 3306, "server_id": 1,
    "tls_ca": "/var/www/tls/deV2-db-ca.pem",
}
_ENV_LINE = re.compile(r"^([A-Z][A-Z0-9_]*)=(.*)$")


def parse_env(path):
    if os.path.islink(path):
        return False, "A108-CFG-SYMLINK", {}
    if not os.path.isfile(path):
        return False, "A108-CFG-MISSING", {}
    mode = stat.S_IMODE(os.stat(path).st_mode)
    if mode & 0o444 == 0 or not os.access(path, os.R_OK):
        return False, "A108-CFG-UNREADABLE", {}
    if mode & 0o022:
        return False, "A108-CFG-WRITABLE", {}
    size = os.path.getsize(path)
    if size == 0 or size > 65536:
        return False, "A108-CFG-SIZE", {}
    raw = open(path, "rb").read()
    if raw.startswith(b"\xef\xbb\xbf"):
        return False, "A108-CFG-MALFORMED", {}
    cfg = {}
    for line in raw.decode("utf-8", errors="replace").split("\n"):
        if line.endswith("\r"):
            line = line[:-1]
        stripped = line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        m = _ENV_LINE.match(line)
        if not m:
            return False, "A108-CFG-MALFORMED", {}
        key, value = m.group(1), m.group(2)
        if key in cfg:
            return False, "A108-CFG-DUPLICATE", {}
        if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
            value = value[1:-1]
        elif value[:1] in ("\"", "'"):
            return False, "A108-CFG-MALFORMED", {}
        if re.search(r"[\x00-\x1f\x7f]", value):
            return False, "A108-CFG-MALFORMED", {}
        cfg[key] = value
    return True, "OK", cfg


def validate(cfg):
    for key in ("DB_HOST", "DB_USERNAME", "DB_PASSWORD", "DB_NAME",
                "INVOICE_DB_HOST", "INVOICE_DB_NAME", "DB_TLS_MODE"):
        if not cfg.get(key):
            return False, "A108-CFG-REQUIRED"
    if cfg["DB_HOST"] != TARGET["hostport"] or \
            cfg["INVOICE_DB_HOST"] != TARGET["hostport"]:
        return False, "A108-CFG-TARGET-HOST"
    if cfg["DB_NAME"] != TARGET["schema"] or \
            cfg["INVOICE_DB_NAME"] != TARGET["schema"]:
        return False, "A108-CFG-TARGET-SCHEMA"
    if cfg["DB_USERNAME"] != TARGET["user"]:
        return False, "A108-CFG-TARGET-USER"
    if cfg["DB_TLS_MODE"] not in ("require-verify",
                                  "plaintext-staging-exception"):
        return False, "A108-CFG-TLS-MODE"
    if cfg["DB_TLS_MODE"] == "require-verify":
        if cfg.get("DB_TLS_CA") != TARGET["tls_ca"]:
            return False, "A108-CFG-TLS-CA"
    elif cfg.get("DB_TLS_CA"):
        return False, "A108-CFG-TLS-CA"
    return True, "OK"


def verify_identity(row, cipher, tls_mode):
    if not row or not all(k in row for k in
                          ("db", "current_user", "version", "port",
                           "server_id")):
        return False, "A108-ID-MISSING"
    if row["db"] != TARGET["schema"]:
        return False, "A108-ID-SCHEMA"
    if row["current_user"] != TARGET["current_user"]:
        return False, "A108-ID-USER"
    if not str(row["version"]).startswith(TARGET["version_prefix"]):
        return False, "A108-ID-VERSION"
    if int(row["port"]) != TARGET["server_port"] or \
            int(row["server_id"]) != TARGET["server_id"]:
        return False, "A108-ID-PORT"
    if tls_mode == "require-verify":
        if not cipher:
            return False, "A108-ID-TLS"
    elif tls_mode != "plaintext-staging-exception":
        return False, "A108-ID-TLS-MODE"
    return True, "OK"


class ConnStub:
    """Satu-satunya 'koneksi' harness: penghitung, tanpa socket."""

    def __init__(self):
        self.calls = []

    def connect(self, cfg):
        self.calls.append((cfg["DB_HOST"], cfg["DB_NAME"],
                           cfg["DB_USERNAME"]))


def attempt(path, stub):
    ok, code, cfg = parse_env(path)
    if not ok:
        return ok, code
    ok, code = validate(cfg)
    if not ok:
        return ok, code
    stub.connect(cfg)  # hanya tercapai bila validasi pre-connect lulus
    return True, "OK"


VALID = (
    "DB_HOST=172.20.0.1:3307\n"
    "DB_USERNAME=dev2_stg\n"
    f"DB_PASSWORD={MARKER}\n"
    "DB_NAME=deV2\n"
    "INVOICE_DB_HOST=172.20.0.1:3307\n"
    "INVOICE_DB_NAME=deV2\n"
    "DB_TLS_MODE=plaintext-staging-exception\n"
)


def write(tmp, name, content, mode=0o640):
    path = os.path.join(tmp, name)
    with open(path, "w") as fh:
        fh.write(content)
    os.chmod(path, mode)
    return path


def config_cases(tmp):
    stub = ConnStub()
    p = write(tmp, "valid.env", VALID)
    ok, _ = attempt(p, stub)
    check("cfg valid exact diterima", ok and len(stub.calls) == 1)
    check("cfg valid stub target persis staging",
          stub.calls == [("172.20.0.1:3307", "deV2", "dev2_stg")])

    reject = [
        ("missing", os.path.join(tmp, "tidak-ada.env")),
        ("directory-as-file", tmp),
        ("empty", write(tmp, "empty.env", "")),
        ("unreadable-000", write(tmp, "unread.env", VALID, 0o000)),
        ("writable-group", write(tmp, "writ.env", VALID, 0o664)),
        ("malformed-no-equals",
         write(tmp, "m1.env", VALID + "BARIS_RUSAK\n")),
        ("malformed-lowercase-key",
         write(tmp, "m2.env", VALID.replace("DB_NAME=", "db_name="))),
        ("malformed-leading-space",
         write(tmp, "m3.env", VALID.replace("DB_NAME=", " DB_NAME="))),
        ("malformed-unclosed-quote",
         write(tmp, "m4.env", VALID.replace("DB_NAME=deV2",
                                            "DB_NAME='deV2"))),
        ("duplicate-key", write(tmp, "m5.env", VALID + "DB_NAME=deV2\n")),
        ("bom", write(tmp, "m6.env", "\ufeff" + VALID)),
        ("required-missing-password",
         write(tmp, "r1.env", VALID.replace(f"DB_PASSWORD={MARKER}\n", ""))),
        ("required-empty-password",
         write(tmp, "r2.env", VALID.replace(f"DB_PASSWORD={MARKER}",
                                            "DB_PASSWORD="))),
        ("required-missing-tls-mode",
         write(tmp, "r3.env",
               VALID.replace("DB_TLS_MODE=plaintext-staging-exception\n",
                             ""))),
        # Wrong-target: nilai produksi audit107 hanya sebagai fixture
        # penolakan; stub membuktikan nol percobaan koneksi ke sana.
        ("wrong-prod-host",
         write(tmp, "w1.env", VALID.replace("172.20.0.1:3307",
                                            "192.168.11.5:3306"))),
        ("wrong-prod-schema",
         write(tmp, "w2.env", VALID.replace("DB_NAME=deV2", "DB_NAME=v2"))),
        ("wrong-prod-user",
         write(tmp, "w3.env",
               VALID.replace("DB_USERNAME=dev2_stg", "DB_USERNAME=admin"))),
        ("wrong-port-3306",
         write(tmp, "w4.env", VALID.replace("172.20.0.1:3307",
                                            "172.20.0.1:3306"))),
        ("wrong-no-port",
         write(tmp, "w5.env", VALID.replace("DB_HOST=172.20.0.1:3307",
                                            "DB_HOST=172.20.0.1"))),
        ("wrong-hostname",
         write(tmp, "w6.env", VALID.replace("DB_HOST=172.20.0.1:3307",
                                            "DB_HOST=localhost:3307"))),
        ("wrong-schema-case",
         write(tmp, "w7.env", VALID.replace("DB_NAME=deV2", "DB_NAME=DEV2"))),
        ("wrong-invoice-host",
         write(tmp, "w8.env",
               VALID.replace("INVOICE_DB_HOST=172.20.0.1:3307",
                             "INVOICE_DB_HOST=192.168.11.5:3306"))),
        ("wrong-invoice-schema",
         write(tmp, "w9.env",
               VALID.replace("INVOICE_DB_NAME=deV2", "INVOICE_DB_NAME=v2"))),
        ("wrong-tls-mode",
         write(tmp, "w10.env",
               VALID.replace("plaintext-staging-exception", "prefer"))),
        ("tls-require-without-ca",
         write(tmp, "w11.env",
               VALID.replace("plaintext-staging-exception",
                             "require-verify"))),
        ("tls-require-wrong-ca",
         write(tmp, "w12.env",
               VALID.replace("plaintext-staging-exception",
                             "require-verify")
               + "DB_TLS_CA=/tmp/ca.pem\n")),
        ("tls-plaintext-with-ca-ambigu",
         write(tmp, "w13.env", VALID + f"DB_TLS_CA={TARGET['tls_ca']}\n")),
        ("quoted-target-masih-persis-diterima-atau-tolak-aman",
         write(tmp, "w14.env", VALID.replace("DB_NAME=deV2",
                                             "DB_NAME='v2'"))),
    ]
    for name, path in reject:
        before = len(stub.calls)
        ok, code = attempt(path, stub)
        check(f"cfg reject {name}", not ok and len(stub.calls) == before,
              f"ok={ok} code={code}")

    # Symlink ke file valid tetap ditolak (anti redirect path wajib).
    link = os.path.join(tmp, "link.env")
    os.symlink(p, link)
    before = len(stub.calls)
    ok, _ = attempt(link, stub)
    check("cfg reject symlink", not ok and len(stub.calls) == before)

    # Alternatif docroot .env berisi target produksi tidak pernah dibaca:
    # path wajib hilang -> tolak, walau .env lain ada di sebelahnya.
    write(tmp, ".env", VALID.replace("172.20.0.1:3307", "192.168.11.5:3306"))
    before = len(stub.calls)
    ok, _ = attempt(os.path.join(tmp, "wajib-hilang.env"), stub)
    check("cfg no-alternate-docroot-env",
          not ok and len(stub.calls) == before)

    # Process-env tidak menjadi fallback maupun override.
    os.environ["DB_HOST"] = "192.168.11.5:3306"
    os.environ["DB_NAME"] = "v2"
    try:
        ok, _ = attempt(p, stub)
        check("cfg process-env-diabaikan-file-valid", ok)
        before = len(stub.calls)
        ok, _ = attempt(os.path.join(tmp, "wajib-hilang.env"), stub)
        check("cfg process-env-bukan-fallback",
              not ok and len(stub.calls) == before)
    finally:
        del os.environ["DB_HOST"], os.environ["DB_NAME"]

    # Mode require-verify dengan CA terpin lulus validasi pre-connect
    # (keberadaan file CA dicek wrapper PHP sebelum connect).
    p_tls = write(tmp, "tls.env",
                  VALID.replace("plaintext-staging-exception",
                                "require-verify")
                  + f"DB_TLS_CA={TARGET['tls_ca']}\n")
    ok, _ = attempt(p_tls, stub)
    check("cfg tls-require-verify-ca-terpin diterima", ok)


def identity_cases():
    row = {"db": "deV2", "current_user": "dev2_stg@%",
           "version": "11.4.14-MariaDB-ubu2404", "port": 3306,
           "server_id": 1}
    check("id exact plaintext-exception diterima",
          verify_identity(row, "", "plaintext-staging-exception")[0])
    check("id exact require-verify cipher terisi diterima",
          verify_identity(row, "TLS_AES_256_GCM_SHA384",
                          "require-verify")[0])
    bad = [
        ("db-produksi", {**row, "db": "v2"}, "", "plaintext-staging-exception"),
        ("user-lain", {**row, "current_user": "admin@%"}, "",
         "plaintext-staging-exception"),
        ("versi-produksi-10.5", {**row, "version": "10.5.28-MariaDB"}, "",
         "plaintext-staging-exception"),
        ("versi-drift-11.4.15", {**row, "version": "11.4.15-MariaDB"}, "",
         "plaintext-staging-exception"),
        ("port-lain", {**row, "port": 3307}, "",
         "plaintext-staging-exception"),
        ("cipher-kosong-require", row, "", "require-verify"),
        ("row-hilang", None, "", "plaintext-staging-exception"),
        ("mode-asing", row, "x", "prefer"),
    ]
    for name, r, cipher, mode in bad:
        check(f"id reject {name}", not verify_identity(r, cipher, mode)[0])


def static_cases():
    loader = open(os.path.join(CAND, "env_loader_failclosed.php")).read()
    dbcfg = open(os.path.join(CAND, "db_config_failclosed.php")).read()
    both = loader + dbcfg
    check("static tanpa literal host produksi", "192.168.11.5" not in both)
    check("static tanpa default user/skema produksi",
          "'admin'" not in both and "'v2'" not in both
          and '"v2"' not in both)
    check("static tanpa getenv/process-env fallback",
          "getenv" not in both and "$_ENV" not in both
          and "$_SERVER" not in both)
    check("static tanpa v2_env kunci DB",
          not re.search(r"v2_env\(\s*'(DB_|INVOICE_DB_)", both))
    check("static satu path env wajib terpin",
          both.count("/var/www/.env") >= 1
          and "__DIR__ . '/.env'" not in both
          and 'dirname(__DIR__)' not in both)
    check("static pin host/port/skema/user persis",
          all(s in loader for s in ("172.20.0.1:3307", "'deV2'",
                                    "'dev2_stg'", "11.4.14-MariaDB")))
    check("static tepat satu call site koneksi",
          dbcfg.count("mysqli_real_connect") == 1
          and "new mysqli" not in both)
    check("static validasi sebelum koneksi",
          dbcfg.index("a108_load_validated_target")
          < dbcfg.index("mysqli_real_connect"))
    check("static identitas sebelum charset",
          dbcfg.index("a108_verify_identity")
          < dbcfg.index("mysqli_set_charset"))
    check("static TLS verify flags ada, tanpa downgrade retry",
          "MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT" in dbcfg
          and "mysqli_ssl_set" in dbcfg)
    check("static error generik tanpa connect_error/nilai config",
          "connect_error" not in both and "mysqli_connect_error" not in both
          and "echo" not in both)
    check("static kurung seimbang kasar",
          both.count("{") == both.count("}")
          and both.count("(") == both.count(")"))


def run_probe(path):
    proc = subprocess.run(
        [sys.executable, os.path.join(CAND, "allowlist_probe.py"), path],
        capture_output=True, text=True, timeout=30)
    return proc


def probe_cases(tmp):
    p = write(tmp, "probe-valid.env",
              VALID + "RECAPTCHA_SECRET=" + MARKER + "\n"
              + "SMTP_PASS=" + MARKER + "\n"
              + "PAYLIST_MIDTRANS_ENV=production\n"
              + "PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0\n")
    proc = run_probe(p)
    out = json.loads(proc.stdout)
    check("probe valid field allowlist persis",
          out["fields"].get("DB_HOST") == "172.20.0.1:3307"
          and out["fields"].get("DB_NAME") == "deV2"
          and out["fields"].get("PAYLIST_MIDTRANS_CHECKOUT_ENABLED") == "0"
          and all(out["target_match"].values()))
    check("probe valid secret sintetis tidak keluar",
          MARKER not in proc.stdout and MARKER not in proc.stderr
          and "RECAPTCHA_SECRET" not in proc.stdout
          and "SMTP_PASS" not in proc.stdout)
    check("probe valid hanya boolean kehadiran password",
          out["db_password_present"] is True
          and "DB_PASSWORD" not in out["fields"])

    shapes = [
        ("env-secret-keys", VALID + f"TRIPAY_PRIVATE_KEY={MARKER}\n"
         + f"WA_BASIC_AUTH_PASS='{MARKER}'\n"),
        ("komentar-secret", VALID + f"# catatan {MARKER}\n"),
        ("json-line-secret", VALID + '{"k":"' + MARKER + '"}\n'),
        ("smuggle-db-host", VALID.replace("DB_HOST=172.20.0.1:3307",
                                          f"DB_HOST={MARKER}")),
        ("smuggle-db-name", VALID.replace("DB_NAME=deV2",
                                          f"DB_NAME={MARKER}")),
        ("smuggle-tls-mode",
         VALID.replace("plaintext-staging-exception", MARKER)),
        ("smuggle-checkout",
         VALID + f"PAYLIST_MIDTRANS_CHECKOUT_ENABLED={MARKER}\n"),
        ("define-php-wg-like",
         "<?php\ndefine('DB_HOST', '172.21.0.1');\n"
         "define('DB_USERNAME', 'warganet_stg');\n"
         f"define('DB_PASSWORD', '{MARKER}');\n"
         "define('DB_NAME', 'warganet_staging');\n"),
    ]
    for name, content in shapes:
        path = write(tmp, f"probe-{name}.txt", content)
        proc = run_probe(path)
        check(f"probe negative {name} marker tidak keluar",
              MARKER not in proc.stdout and MARKER not in proc.stderr
              and proc.returncode == 0)

    # define() tetap mengeluarkan field nonsecret-nya.
    proc = run_probe(os.path.join(tmp, "probe-define-php-wg-like.txt"))
    out = json.loads(proc.stdout)
    check("probe define field nonsecret keluar",
          out["fields"].get("DB_USERNAME") == "warganet_stg"
          and out["fields"].get("DB_NAME") == "warganet_staging"
          and out["db_password_present"] is True)

    proc = run_probe(os.path.join(tmp, "probe-hilang.env"))
    out = json.loads(proc.stdout)
    check("probe missing aman tanpa nilai",
          out["file_exists"] is False and out["fields"] == {}
          and MARKER not in proc.stdout)


def main():
    print("Audit108-A harness disposable — stub saja, nol koneksi/socket DB")
    with tempfile.TemporaryDirectory(prefix="a108-") as tmp:
        config_cases(tmp)
        identity_cases()
        static_cases()
        probe_cases(tmp)
    print(f"RESULT PASS={PASS} FAIL={FAIL}")
    if FAILURES:
        print("FAILURES " + ",".join(FAILURES))
    print("NOT RUN php-runtime-exec (tidak ada php/docker di VM; "
          "wajib di iso disposable sebelum cutover)")
    return 1 if FAIL else 0


if __name__ == "__main__":
    sys.exit(main())
