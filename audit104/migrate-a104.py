#!/usr/bin/env python3
# Audit104-A: migrasi M1 audit103 + pin manifest/target.
# Basis migrate-a102.py audit103 89a52a29 (diff disimpan).
# Menggantikan jalur alternatif audit102.md langkah 2
# (principal-delta.sql ATAU validated-watch-contract.sql)
# yang cacat menurut re-audit A102-M1: berkas kedua hanya
# REVOKE+prosedur basi VARCHAR(32) non-BINARY dan tidak
# memasang R1/definer; delta segar tidak mencabut INSERT
# watch A101 yang sudah ada.
#
# Urutan tunggal untuk SEMUA keadaan awal (fresh A94,
# existing/partial A101, rerun, interrupted):
#   0. Verifikasi hash kandidat (drift = BLOCK, berhenti).
#   1. Gate/park: cabut SELECT view + EXECUTE prosedur
#      notify bila ada (traffic wajib ditahan operator di
#      luar skrip: release OFF/route hold; --gate-held).
#   2. Revoke kondisional HANYA bila sumber privilege ada:
#      INSERT watch notify + SELECT mentah (WG releases,
#      v2 bindings/releases) dari semua sumber: global,
#      database, tabel, kolom, role warisan (role bersama
#      = BLOCK, tidak dimutasi diam-diam). Sudah tercabut
#      = aman dilewati; error SQL lain = abort fail-closed.
#      validated-watch-contract.sql TIDAK dijalankan lagi
#      (revoke-only prerequisite kini fase 2 di sini);
#      revoke-rawkey-v2.sql juga terserap fase 2.
#   3. Provisi definer terpisah (REQUIRE SSL, host scoped,
#      bukan login aplikasi; dikunci sesudah install).
#   4. Install delta terintegrasi penuh audit102
#      (principal-delta.sql terverifikasi hash, R1+R2+
#      definer terpisah) dengan charset/collation/sql_mode
#      sesi terpaku. Satu-satunya transformasi: REVOKE
#      mentah WG di ekor delta dibuang karena sudah
#      ditangani kondisional fase 2 (assert tepat 1x).
#   5. Kunci akun definer + postcondition penuh. Gagal di
#      titik mana pun = exit != 0, gate tetap park, tidak
#      ada fallback A101/grant langsung yang dipulihkan.
# Rollback aman = --mode rollback-park (cabut SELECT view
# + EXECUTE prosedur; definisi baru + tanpa INSERT watch
# dipertahankan), BUKAN view lama/grant lama.
#
# Kredensial hanya via environment, tidak pernah dicetak:
#   A103_<WG|V2>_HOST/_PORT/_SCHEMA/_ADMIN_USER/_ADMIN_PW
#   A103_<WG|V2>_NOTIFY_USER/_WRITER_USER/_DEFINER_USER
#   A103_<WG|V2>_DEFINER_PW (dari secret store; wajib saat
#   definer belum ada), A103_SSL_CA (opsional, path CA),
#   A103_NOTIFY_HOST_PATTERN (default 172.%), 
#   A103_DEFINER_HOST_PATTERN (default 172.%).
# Kandidat: --candidate-dir berisi principal-delta.sql +
# hashes-final.txt (+ berkas lain terdaftar di manifest).
import argparse, hashlib, json, os, re, subprocess, sys


# --- Audit104-A pin kandidat + target (re-audit audit103 butir 1) ---
# Manifest kosong/berubah ditolak WALAU hash internal konsisten:
# digest manifest + himpunan path persis terpaku di kode ini.
PIN_MANIFEST_SHA256 = "68f0ea0abe634e469db35475e94d8ad4890c43aadaa5fda86a192d2ebca9df44"
PIN_PATHS = ['checkpoint_sink.py', 'final/bayarQR/containment_b.php', 'final/bayarQR/containment_release.php', 'final/bayarQR/first_delivery_guard.php', 'final/bayarQR/notify.php', 'final/bayarQR/qris_apply.php', 'final/bayarQR/qris_match.php', 'final/bayarQR/release_authority.php', 'final/paylist/c2_fence.php', 'final/paylist/containment_b.php', 'final/paylist/containment_release.php', 'final/paylist/disburse_guard.php', 'final/paylist/first_delivery_guard.php', 'final/paylist/notify.php', 'final/paylist/paylist_apply.php', 'final/paylist/paylist_match.php', 'final/paylist/release_authority.php', 'finaltree-kontak.php', 'finaltree-poin.php', 'grant-delta.sql', 'marker_guard_trigger.sql', 'notify_principal.sql', 'principal-delta.sql', 'qris-release-ddl.sql', 'revoke-rawkey-v2.sql', 'support/kode_unik_alloc.php', 'topup-ddl.sql', 'validated-watch-contract.sql']
# Target rehearsal disposable terpaku persis; staging apply wajib
# re-pin nilai staging di bawah GO owner, JANGAN pakai pin iso ini.
PIN_TARGET = {
    "wg": dict(version="11.8.9", server_id="10401",
               hostname="laptopgrt2", schema="a104_wg_iso",
               notify="paylist_notify_wg", writer="a104_writer_wg",
               definer="a104_definer_wg"),
    "v2": dict(version="10.5.28", server_id="10402",
               hostname="a104-db-v2", schema="a104_v2_iso",
               notify="qris_notify_v2", writer="a104_writer_v2",
               definer="a104_definer_v2"),
}

PIN_SQL_MODE = "STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION"
PIN_CHARSET = "utf8mb4"
PIN_COLLATION = "utf8mb4_general_ci"

BILLINGS = {
    "wg": dict(prefix="A103_WG", notify_default="paylist_notify_wg",
               watch="paylist_evidence_watch",
               raw=["paylist_manual_releases"],
               views=["paylist_notify_tuple_status",
                      "paylist_notify_binding_status",
                      "paylist_notify_release_status",
                      "paylist_notify_watch_status",
                      "paylist_notify_receipt_claim_status"],
               functions=["paylist_php_json_string",
                          "paylist_tuple_id_array_canonical",
                          "paylist_notify_tuple_recomputed_sha256"],
               procedure="paylist_notify_watch_anchor",
               section=("=== Warganet ===", "=== v2New ==="),
               placeholders=[("<schema_wg>", "schema"),
                             ("<host>", "notify_host"),
                             ("<definer_wg>", "definer"),
                             ("<definer_host>", "definer_host")]),
    "v2": dict(prefix="A103_V2", notify_default="qris_notify_v2",
               watch="qris_evidence_watch",
               raw=["qris_evidence_bindings", "qris_manual_releases"],
               views=["qris_notify_tuple_status",
                      "qris_notify_binding_status",
                      "qris_notify_release_status",
                      "qris_notify_watch_status",
                      "qris_notify_receipt_claim_status"],
               functions=["qris_php_json_string",
                          "qris_tuple_id_array_canonical",
                          "qris_notify_tuple_recomputed_sha256"],
               procedure="qris_notify_watch_anchor",
               section=("=== v2New ===", None),
               placeholders=[("<schema_v2>", "schema"),
                             ("<host>", "notify_host"),
                             ("<definer_v2>", "definer"),
                             ("<definer_host>", "definer_host")]),
}
WATCH_COLS = ["digits", "account", "provider", "log_id", "target_id"]
PRIV_COL = {"INSERT": "Insert_priv", "SELECT": "Select_priv",
            "EXECUTE": "Execute_priv"}


class Block(Exception):
    pass


def qident(s):
    return "`" + s.replace("`", "``") + "`"


def qlit(s):
    return "'" + s.replace("\\", "\\\\").replace("'", "\\'") + "'"


class DB:
    def __init__(self, cfg):
        self.c = cfg

    def run(self, sql, db=None, batch=True):
        env = dict(os.environ, MYSQL_PWD=self.c["admin_pw"])
        cmd = ["mariadb", "-h", self.c["host"], "-P", str(self.c["port"]),
               "-u", self.c["admin_user"], "--default-character-set=utf8mb4"]
        if os.environ.get("A103_SSL_CA"):
            cmd += ["--ssl-ca=" + os.environ["A103_SSL_CA"],
                    "--ssl-verify-server-cert"]
        if batch:
            cmd += ["-N", "-B"]
        if db:
            cmd.append(db)
        p = subprocess.run(cmd, input=sql, capture_output=True,
                           text=True, env=env)
        if p.returncode != 0:
            raise Block("SQL gagal rc=%d: %s | stmt: %s" % (
                p.returncode, p.stderr.strip()[:300],
                sql.strip().splitlines()[0][:160] if sql.strip() else ""))
        return p.stdout

    def rows(self, sql):
        out = self.run(sql)
        return [l.split("\t") for l in out.splitlines() if l != ""]

    def scalar(self, sql):
        r = self.rows(sql)
        return r[0][0] if r else None


def cfg_for(key):
    b = BILLINGS[key]
    p = b["prefix"]
    def env(name, default=None, required=False):
        v = os.environ.get(p + "_" + name, default)
        if required and not v:
            raise Block("env %s_%s wajib" % (p, name))
        return v
    return dict(
        key=key, host=env("HOST", required=True),
        port=int(env("PORT", "3306")), schema=env("SCHEMA", required=True),
        admin_user=env("ADMIN_USER", "root"),
        admin_pw=env("ADMIN_PW", required=True),
        notify=env("NOTIFY_USER", b["notify_default"]),
        writer=env("WRITER_USER", required=True),
        definer=env("DEFINER_USER", required=True),
        definer_pw=env("DEFINER_PW"),
        notify_host=os.environ.get("A103_NOTIFY_HOST_PATTERN", "172.%"),
        definer_host=os.environ.get("A103_DEFINER_HOST_PATTERN", "172.%"),
        **{k: b[k] for k in ("watch", "raw", "views", "functions",
                             "procedure", "section", "placeholders")})


def verify_candidate_hashes(cand):
    manifest = os.path.join(cand, "hashes-final.txt")
    if not os.path.isfile(manifest):
        raise Block("hashes-final.txt tidak ada di candidate-dir")
    raw = open(manifest, "rb").read()
    digest = hashlib.sha256(raw).hexdigest()
    if digest != PIN_MANIFEST_SHA256:
        raise Block("pin manifest digest beda %s != %s "
                    "(BLOCK sebelum mutasi, walau hash internal "
                    "konsisten)" % (digest, PIN_MANIFEST_SHA256))
    entries = []
    for line in raw.decode().splitlines():
        line = line.strip()
        if not line:
            continue
        want, rel = line.split(None, 1)
        rel = rel.lstrip("*").removeprefix("./")
        entries.append((want, rel))
    got_paths = sorted(rel for _, rel in entries)
    if got_paths != PIN_PATHS:
        raise Block("pin path set beda: kurang=%s lebih=%s "
                    "(BLOCK sebelum mutasi)"
                    % (sorted(set(PIN_PATHS) - set(got_paths)),
                       sorted(set(got_paths) - set(PIN_PATHS))))
    for want, rel in entries:
        path = os.path.join(cand, rel)
        if not os.path.isfile(path):
            raise Block("drift: berkas kandidat hilang %s" % rel)
        got = hashlib.sha256(open(path, "rb").read()).hexdigest()
        if got != want:
            raise Block("drift hash kandidat %s (BLOCK, tidak jalan)" % rel)
    print("pin manifest digest+path set %d berkas terverifikasi "
          "(tamper/kosong=stop)" % len(entries))
    return len(entries)
def user_host(db, user):
    """Host pola akun yang terdaftar untuk user (tepat satu)."""
    r = db.rows("SELECT Host FROM mysql.user WHERE User=%s "
                "AND is_role='N'" % qlit(user))
    if len(r) != 1:
        raise Block("akun %s: %d baris host (wajib tepat 1, "
                    "preflight operator)" % (user, len(r)))
    return r[0][0]


def role_members(db, role):
    # Admin_option='Y' = pemetaan admin pembuat role (mis. root),
    # bukan anggota efektif penerima privilege.
    return [r[0] + "@" + r[1] for r in db.rows(
        "SELECT User, Host FROM mysql.roles_mapping WHERE Role=%s "
        "AND Admin_option='N'" % qlit(role))]


def priv_sources(db, user, host, priv, schema, table):
    """Semua sumber privilege tabel/kolom untuk grantee."""
    col = PRIV_COL[priv]
    src = []
    if db.scalar("SELECT %s FROM mysql.user WHERE User=%s AND Host=%s"
                 % (col, qlit(user), qlit(host))) == "Y":
        src.append(("global", None))
    for dbpat, val in db.rows(
            "SELECT Db, %s FROM mysql.db WHERE User=%s AND Host=%s"
            % (col, qlit(user), qlit(host))):
        if val != "Y":
            continue
        # mysql.db menyimpan pola ter-escape (a103\_wg\_iso);
        # cocok persis sesudah unescape bukan wildcard.
        unesc = dbpat.replace("\\_", "_").replace("\\%", "%")
        if unesc == schema:
            src.append(("db", dbpat))
        elif re.fullmatch(dbpat.replace("%", ".*").replace("_", "."),
                          schema):
            raise Block("privilege %s via pola Db wildcard %r: "
                        "BLOCK, keputusan operator (tidak ditebak)"
                        % (priv, dbpat))
    tp = db.scalar(
        "SELECT Table_priv FROM mysql.tables_priv WHERE User=%s "
        "AND Host=%s AND Db=%s AND Table_name=%s"
        % (qlit(user), qlit(host), qlit(schema), qlit(table)))
    if tp and priv.title() in [x.strip() for x in tp.split(",")]:
        src.append(("table", None))
    cols = [r[0] for r in db.rows(
        "SELECT Column_name FROM mysql.columns_priv WHERE User=%s "
        "AND Host=%s AND Db=%s AND Table_name=%s "
        "AND FIND_IN_SET(%s, Column_priv)"
        % (qlit(user), qlit(host), qlit(schema), qlit(table),
           qlit(priv.title())))]
    if cols:
        src.append(("column", cols))
    return src


def grantee(user, host):
    return qident(user) if host == "" else "%s@%s" % (qlit(user),
                                                      qlit(host))


def revoke_at(db, user, host, priv, schema, table, src):
    kind, detail = src
    who = grantee(user, host)
    if kind == "global":
        sql = "REVOKE %s ON *.* FROM %s" % (priv, who)
    elif kind == "db":
        sql = "REVOKE %s ON %s.* FROM %s" % (priv, qident(detail), who)
    elif kind == "table":
        sql = "REVOKE %s ON %s.%s FROM %s" % (
            priv, qident(schema), qident(table), who)
    elif kind == "column":
        sql = "REVOKE %s (%s) ON %s.%s FROM %s" % (
            priv, ",".join(qident(c) for c in detail),
            qident(schema), qident(table), who)
    else:
        raise Block("sumber tak dikenal %r" % (src,))
    db.run(sql)
    return sql


def role_has_any_priv(db, role):
    for tbl in ("mysql.db", "mysql.tables_priv", "mysql.columns_priv",
                "mysql.procs_priv"):
        if int(db.scalar("SELECT COUNT(*) FROM %s WHERE User=%s "
                         "AND Host=''" % (tbl, qlit(role))) or 0):
            return True
    cols = ("Select_priv,Insert_priv,Update_priv,Delete_priv,"
            "Create_priv,Drop_priv,Reload_priv,Shutdown_priv,"
            "Process_priv,File_priv,Grant_priv,References_priv,"
            "Index_priv,Alter_priv,Show_db_priv,Super_priv,"
            "Create_tmp_table_priv,Lock_tables_priv,Execute_priv,"
            "Repl_slave_priv,Repl_client_priv,Create_view_priv,"
            "Show_view_priv,Create_routine_priv,Alter_routine_priv,"
            "Create_user_priv,Event_priv,Trigger_priv,"
            "Create_tablespace_priv")
    r = db.rows("SELECT %s FROM mysql.user WHERE User=%s AND Host=''"
                % (cols, qlit(role)))
    return bool(r and "Y" in r[0])


def clear_default_role(db, user, host, role):
    priv = db.scalar("SELECT Priv FROM mysql.global_priv WHERE "
                     "User=%s AND Host=%s" % (qlit(user), qlit(host)))
    try:
        default = json.loads(priv or "{}").get("default_role")
    except ValueError:
        default = None
    if default == role:
        db.run("SET DEFAULT ROLE NONE FOR %s@%s"
               % (qlit(user), qlit(host)))


def revoke_privilege(db, user, host, priv, schema, table, label):
    """Cabut priv dari semua sumber; hanya bila ada.
    Mengembalikan daftar tindakan (sanitized)."""
    actions = []
    # Urutan sempit->luas: REVOKE tabel/db/global ikut menghapus
    # grant kolom di bawahnya (1147 bila kolom dicabut sesudahnya,
    # terbukti iso run5).
    order = {"column": 0, "table": 1, "db": 2, "global": 3}
    for src in sorted(priv_sources(db, user, host, priv, schema,
                                   table), key=lambda x: order[x[0]]):
        actions.append(revoke_at(db, user, host, priv, schema, table, src))
    roles = [r[0] for r in db.rows(
        "SELECT Role FROM mysql.roles_mapping WHERE User=%s AND Host=%s"
        % (qlit(user), qlit(host)))]
    for role in roles:
        rsrc = priv_sources(db, role, "", priv, schema, table)
        if not rsrc:
            continue
        members = role_members(db, role)
        if members != ["%s@%s" % (user, host)]:
            raise Block("%s via role bersama %s (anggota %s): BLOCK, "
                        "role bersama tidak dimutasi diam-diam"
                        % (label, role, ",".join(members)))
        for src in sorted(rsrc, key=lambda x: order[x[0]]):
            actions.append(revoke_at(db, role, "", priv, schema,
                                     table, src) + " -- via role")
        if not role_has_any_priv(db, role):
            clear_default_role(db, user, host, role)
            db.run("REVOKE %s FROM %s@%s"
                   % (qident(role), qlit(user), qlit(host)))
            actions.append("REVOKE role %s (kosong sesudah revoke) "
                           "FROM %s" % (role, user))
    print("  revoke %s: %s" % (label, "; ".join(actions)
                               if actions else "sudah tercabut, dilewati"))
    return actions


def execute_sources(db, user, host, schema, routine):
    src = []
    if db.scalar("SELECT Execute_priv FROM mysql.user WHERE User=%s "
                 "AND Host=%s" % (qlit(user), qlit(host))) == "Y":
        src.append("global")
    if db.scalar("SELECT Execute_priv FROM mysql.db WHERE User=%s "
                 "AND Host=%s AND Db=%s"
                 % (qlit(user), qlit(host), qlit(schema))) == "Y":
        src.append("db")
    if db.rows("SELECT 1 FROM mysql.procs_priv WHERE User=%s AND "
               "Host=%s AND Db=%s AND Routine_name=%s "
               "AND FIND_IN_SET('Execute', Proc_priv)"
               % (qlit(user), qlit(host), qlit(schema), qlit(routine))):
        src.append("routine")
    return src


def revoke_execute(db, user, host, schema, routine, label):
    actions = []
    for kind in sorted(execute_sources(db, user, host, schema,
                                       routine),
                       key=lambda k: {"routine": 0, "db": 1,
                                      "global": 2}[k]):
        who = grantee(user, host)
        if kind == "global":
            sql = "REVOKE EXECUTE ON *.* FROM %s" % who
        elif kind == "db":
            sql = "REVOKE EXECUTE ON %s.* FROM %s" % (qident(schema), who)
        else:
            # FUNCTION/PROCEDURE dibedakan pemanggil via label;
            # coba keduanya terdeteksi dari procs_priv Routine_type.
            rtype = db.scalar(
                "SELECT Routine_type FROM mysql.procs_priv WHERE "
                "User=%s AND Host=%s AND Db=%s AND Routine_name=%s"
                % (qlit(user), qlit(host), qlit(schema), qlit(routine)))
            sql = "REVOKE EXECUTE ON %s %s.%s FROM %s" % (
                rtype, qident(schema), qident(routine), who)
        db.run(sql)
        actions.append(sql)
    roles = [r[0] for r in db.rows(
        "SELECT Role FROM mysql.roles_mapping WHERE User=%s AND Host=%s"
        % (qlit(user), qlit(host)))]
    for role in roles:
        if not execute_sources(db, role, "", schema, routine):
            continue
        members = role_members(db, role)
        if members != ["%s@%s" % (user, host)]:
            raise Block("%s via role bersama %s: BLOCK" % (label, role))
        actions += revoke_execute(db, role, "", schema, routine,
                                  label + " (role)")
        if not role_has_any_priv(db, role):
            clear_default_role(db, user, host, role)
            db.run("REVOKE %s FROM %s@%s"
                   % (qident(role), qlit(user), qlit(host)))
            actions.append("REVOKE role %s (kosong) FROM %s"
                           % (role, user))
    print("  revoke EXECUTE %s: %s" % (
        label, "; ".join(actions) if actions else "absen, dilewati"))
    return actions



def preflight_target(db, c):
    """Verifikasi target persis SEBELUM mutasi apa pun (kedua
    billing dipanggil dulu di main). Salah versi/skema/server/
    akun/TLS = BLOCK, nol mutasi."""
    pin = PIN_TARGET[c["key"]]
    if not os.environ.get("A103_SSL_CA"):
        raise Block("A103_SSL_CA wajib (TLS verify server cert)")
    for field in ("schema", "notify", "writer", "definer"):
        if c[field] != pin[field]:
            raise Block("target %s %s=%s != pin %s (wrong target, "
                        "BLOCK sebelum mutasi)"
                        % (c["key"], field, c[field], pin[field]))
    if c["notify_host"] != "172.%" or c["definer_host"] != "172.%":
        raise Block("target %s pola host notify/definer != 172.%% "
                    "(BLOCK)" % c["key"])
    ver = db.scalar("SELECT VERSION()") or ""
    sid = db.scalar("SELECT @@server_id") or ""
    host = db.scalar("SELECT @@hostname") or ""
    cipher = db.scalar(
        "SHOW SESSION STATUS LIKE 'Ssl_cipher'") or ""
    # scalar() ambil kolom pertama; ambil ulang nilai cipher:
    rows = db.rows("SHOW SESSION STATUS LIKE 'Ssl_cipher'")
    cipher = rows[0][1] if rows and len(rows[0]) > 1 else ""
    if not ver.startswith(pin["version"] + "-") and ver != pin["version"]:
        raise Block("target %s versi %s != pin %s (wrong target, "
                    "BLOCK sebelum mutasi)"
                    % (c["key"], ver, pin["version"]))
    if sid != pin["server_id"] or host != pin["hostname"]:
        raise Block("target %s server_id/hostname %s/%s != pin "
                    "%s/%s (wrong target, BLOCK sebelum mutasi)"
                    % (c["key"], sid, host, pin["server_id"],
                       pin["hostname"]))
    if not cipher:
        raise Block("target %s sesi admin tanpa TLS cipher (BLOCK)"
                    % c["key"])
    sch = db.rows(
        "SELECT DEFAULT_CHARACTER_SET_NAME, "
        "DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA "
        "WHERE SCHEMA_NAME=%s" % qlit(c["schema"]))
    if len(sch) != 1:
        raise Block("target %s skema %s tidak ada (wrong target)"
                    % (c["key"], c["schema"]))
    cols = db.rows(
        "SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,"
        "CHARACTER_SET_NAME,COLLATION_NAME FROM "
        "information_schema.COLUMNS WHERE TABLE_SCHEMA=%s "
        "ORDER BY 1,2" % qlit(c["schema"]))
    fp = hashlib.sha256(
        "\n".join("\t".join("" if x is None else x for x in r)
                  for r in cols).encode()).hexdigest()
    print(" preflight target %s OK versi=%s server_id=%s host=%s "
          "skema=%s charset/collation=%s/%s tls_cipher=%s "
          "fingerprint_skema=%s kolom=%d"
          % (c["key"], ver, sid, host, c["schema"], sch[0][0],
             sch[0][1], cipher, fp, len(cols)))
    return fp

def park(db, c, nhost):
    print(" gate/park %s: cabut SELECT view + EXECUTE prosedur notify"
          % c["key"])
    for v in c["views"]:
        revoke_privilege(db, c["notify"], nhost, "SELECT",
                         c["schema"], v, "SELECT view %s" % v)
    revoke_execute(db, c["notify"], nhost, c["schema"],
                   c["procedure"], "prosedur %s" % c["procedure"])


def provision_definer(db, c):
    exists = db.rows("SELECT Host FROM mysql.user WHERE User=%s "
                     "AND is_role='N'" % qlit(c["definer"]))
    if not exists:
        if not c["definer_pw"]:
            raise Block("definer %s belum ada dan env kata sandi "
                        "definer kosong (secret store)" % c["definer"])
        db.run("CREATE USER %s@%s IDENTIFIED BY %s REQUIRE SSL"
               % (qlit(c["definer"]), qlit(c["definer_host"]),
                  qlit(c["definer_pw"])))
        print("  definer %s@%s dibuat REQUIRE SSL"
              % (c["definer"], c["definer_host"]))
    else:
        if len(exists) != 1 or exists[0][0] != c["definer_host"]:
            raise Block("definer %s host terdaftar %s != scoped %s: "
                        "BLOCK preflight" % (c["definer"], exists,
                                             c["definer_host"]))
        print("  definer %s@%s sudah ada" % (c["definer"],
                                            c["definer_host"]))
    # Pastikan REQUIRE SSL; kata sandi hanya diset bila env ada
    # (rotasi = keputusan operator, bukan efek samping rerun).
    if c["definer_pw"]:
        db.run("ALTER USER %s@%s IDENTIFIED BY %s REQUIRE SSL"
               % (qlit(c["definer"]), qlit(c["definer_host"]),
                  qlit(c["definer_pw"])))
    else:
        db.run("ALTER USER %s@%s REQUIRE SSL"
               % (qlit(c["definer"]), qlit(c["definer_host"])))


def lock_definer(db, c):
    who = "%s@%s" % (qlit(c["definer"]), qlit(c["definer_host"]))
    try:
        db.run("ALTER USER %s ACCOUNT LOCK" % who)
        locked = account_locked(db, c)
        print("  definer ACCOUNT LOCK account_locked=%s" % locked)
        return locked
    except Block as e:
        print("  ACCOUNT LOCK tidak didukung server ini (%s); "
              "fallback non-login: kata sandi acak dibuang + "
              "REQUIRE SSL + host scoped" % str(e)[:120])
        import secrets
        db.run("ALTER USER %s IDENTIFIED BY %s REQUIRE SSL"
               % (who, qlit(secrets.token_hex(32))))
        return False


def account_locked(db, c):
    if db.rows("SELECT 1 FROM information_schema.COLUMNS WHERE "
               "TABLE_SCHEMA='mysql' AND TABLE_NAME='user' AND "
               "COLUMN_NAME='account_locked'"):
        return db.scalar(
            "SELECT account_locked FROM mysql.user WHERE User=%s "
            "AND Host=%s" % (qlit(c["definer"]),
                             qlit(c["definer_host"]))) == "Y"
    priv = db.scalar("SELECT Priv FROM mysql.global_priv WHERE "
                     "User=%s AND Host=%s"
                     % (qlit(c["definer"]), qlit(c["definer_host"])))
    try:
        return bool(json.loads(priv or "{}").get("account_locked"))
    except ValueError:
        return False


def delta_sql(cand, c):
    text = open(os.path.join(cand, "principal-delta.sql")).read()
    start, end = c["section"]
    i = text.rfind("\n", 0, text.index(start)) + 1
    j = text.rfind("\n", 0, text.index(end)) + 1 if end else len(text)
    body = text[i:j]
    # Buang REVOKE mentah WG ekor delta (fase 2 kondisional).
    pat = re.compile(r"REVOKE SELECT ON `<schema_wg>`\."
                     r"paylist_manual_releases\s+FROM "
                     r"'paylist_notify_wg'@'<host>';")
    body, n = pat.subn("-- (revoke mentah WG: fase kondisional M1)",
                       body)
    if c["key"] == "wg" and n != 1:
        raise Block("transformasi delta WG: REVOKE ekor ditemukan "
                    "%dx (wajib 1) = drift, BLOCK" % n)
    if c["key"] == "v2" and n != 0:
        raise Block("transformasi delta v2 tak terduga")
    vals = dict(schema=c["schema"], notify_host=c["notify_host"],
                definer=c["definer"], definer_host=c["definer_host"])
    for ph, name in c["placeholders"]:
        body = body.replace(ph, vals[name])
    if "<" in body and ">" in body:
        left = re.findall(r"<[a-z_]+>", body)
        if left:
            raise Block("placeholder delta tersisa %s" % left)
    pin = ("SET NAMES %s COLLATE %s;\n"
           "SET SESSION character_set_client=%s, "
           "character_set_connection=%s, collation_connection=%s, "
           "sql_mode=%s;\n" % (PIN_CHARSET, PIN_COLLATION, PIN_CHARSET,
                               PIN_CHARSET, PIN_COLLATION,
                               qlit(PIN_SQL_MODE)))
    return pin + body


def show_create(db, c, kind, name):
    out = db.run("SHOW CREATE %s %s.%s"
                 % (kind, qident(c["schema"]), qident(name)),
                 batch=False)
    lines = [l for l in out.splitlines() if l.strip()]
    # Baris header + satu baris data (tab-separated, definisi
    # bisa memuat newline literal dari server).
    data = "\n".join(lines[1:])
    parts = data.split("\t")
    definition = max(parts, key=len)
    norm = re.sub(r"\s+", " ", definition).strip()
    return norm, hashlib.sha256(norm.encode()).hexdigest()


def postconditions(db, c, nhost, whost, manifest):
    fails = []
    def ck(label, cond, detail=""):
        print("  %s post %s %s" % ("PASS" if cond else "FAIL",
                                   label, detail))
        if not cond:
            fails.append(label)
        return cond
    ver = db.scalar("SELECT VERSION()")
    print(" %s version=%s schema=%s" % (c["key"], ver, c["schema"]))
    manifest[c["key"]] = dict(version=ver, definitions={},
                              grants={})
    for kind, names in (("FUNCTION", c["functions"]),
                        ("PROCEDURE", [c["procedure"]]),
                        ("VIEW", c["views"])):
        for name in names:
            try:
                norm, h = show_create(db, c, kind, name)
            except Block as e:
                ck("SHOW CREATE %s %s" % (kind, name), False, str(e)[:120])
                continue
            manifest[c["key"]]["definitions"][name] = h
            ck("SHOW CREATE %s %s" % (kind, name), True, "sha256=" + h)
            ck("definer %s = %s@%s" % (name, c["definer"],
                                       c["definer_host"]),
               ("DEFINER=`%s`@`%s`" % (c["definer"], c["definer_host"]))
               in norm)
            if kind == "PROCEDURE":
                ck("prosedur param ascii + BINARY receipt (bukan "
                   "basi VARCHAR32 non-BINARY)",
                   "varchar(32) charset ascii" in norm.lower()
                   and ("binary `receipt_ref`" in norm.lower()
                        or "binary receipt_ref" in norm.lower()))
    # Charset/collation/sql_mode rutin terpaku.
    for name in c["functions"] + [c["procedure"]]:
        r = db.rows("SELECT CHARACTER_SET_CLIENT, "
                    "COLLATION_CONNECTION, SQL_MODE FROM "
                    "information_schema.ROUTINES WHERE "
                    "ROUTINE_SCHEMA=%s AND ROUTINE_NAME=%s"
                    % (qlit(c["schema"]), qlit(name)))
        ck("pin rutin %s" % name,
           bool(r) and r[0][0] == PIN_CHARSET
           and r[0][1] == PIN_COLLATION and r[0][2] == PIN_SQL_MODE,
           str(r))
    for name in c["views"]:
        r = db.rows("SELECT CHARACTER_SET_CLIENT, "
                    "COLLATION_CONNECTION FROM "
                    "information_schema.VIEWS WHERE TABLE_SCHEMA=%s "
                    "AND TABLE_NAME=%s" % (qlit(c["schema"]),
                                           qlit(name)))
        ck("pin view %s" % name,
           bool(r) and r[0][0] == PIN_CHARSET
           and r[0][1] == PIN_COLLATION, str(r))
        cols = [x[0] for x in db.rows(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS "
            "WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s"
            % (qlit(c["schema"]), qlit(name)))]
        raw = [x for x in cols if x in ("result_json", "evidence_key",
                                        "digits", "receipt_ref")]
        ck("view %s tanpa kolom mentah" % name, not raw, str(cols))
    tuple_cols = [x[0] for x in db.rows(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE "
        "TABLE_SCHEMA=%s AND TABLE_NAME=%s"
        % (qlit(c["schema"]), qlit(c["views"][0])))]
    ck("view tuple memuat tuple_recomputed_sha256 (R1)",
       "tuple_recomputed_sha256" in tuple_cols)
    # Privilege efektif (sumber): notify tanpa INSERT watch /
    # SELECT mentah; EXECUTE notify hanya prosedur; writer
    # tanpa EXECUTE apa pun pada rutin delta.
    ck("notify tanpa sumber INSERT watch",
       not priv_sources(db, c["notify"], nhost, "INSERT",
                        c["schema"], c["watch"])
       and not any(priv_sources(db, r[0], "", "INSERT", c["schema"],
                                c["watch"])
                   for r in db.rows(
                       "SELECT Role FROM mysql.roles_mapping WHERE "
                       "User=%s AND Host=%s" % (qlit(c["notify"]),
                                                qlit(nhost)))))
    for t in c["raw"]:
        ck("notify tanpa sumber SELECT mentah %s" % t,
           not priv_sources(db, c["notify"], nhost, "SELECT",
                            c["schema"], t))
    for f in c["functions"]:
        ck("notify tanpa EXECUTE fungsi %s" % f,
           not execute_sources(db, c["notify"], nhost, c["schema"], f))
    ck("notify EXECUTE prosedur ada",
       "routine" in execute_sources(db, c["notify"], nhost,
                                    c["schema"], c["procedure"]))
    for rname in c["functions"] + [c["procedure"]]:
        ck("writer tanpa EXECUTE %s" % rname,
           not execute_sources(db, c["writer"], whost, c["schema"],
                               rname))
    # Definer: bukan login aplikasi.
    d = db.rows("SELECT Host, ssl_type, Grant_priv, Insert_priv, "
                "Update_priv, Delete_priv, Create_priv, Drop_priv, "
                "Alter_priv FROM mysql.user WHERE "
                "User=%s AND is_role='N'" % qlit(c["definer"]))
    ck("definer tunggal host scoped + REQUIRE SSL + tanpa "
       "GRANT OPTION/DDL/UPDATE/DELETE",
       len(d) == 1 and d[0][0] == c["definer_host"]
       and d[0][0] != "%" and d[0][1] in ("ANY", "X509")
       and d[0][2] == "N" and d[0][4] == "N" and d[0][5] == "N"
       and d[0][6] == "N" and d[0][7] == "N" and d[0][8] == "N",
       str(d))
    manifest[c["key"]]["definer_account_locked"] = (
        account_locked(db, c) if d else None)
    ck("definer account_locked (non-login, DEFINER tetap jalan "
       "dibuktikan view/prosedur harness)",
       manifest[c["key"]]["definer_account_locked"] is True)
    for who, user, host in (("notify", c["notify"], nhost),
                            ("writer", c["writer"], whost),
                            ("definer", c["definer"],
                             c["definer_host"])):
        g = db.run("SHOW GRANTS FOR %s@%s" % (qlit(user), qlit(host)))
        lines = sorted(re.sub(r"IDENTIFIED BY PASSWORD '[^']*'",
                              "IDENTIFIED BY PASSWORD '<redacted>'",
                              l.strip())
                       for l in g.splitlines() if l.strip())
        manifest[c["key"]]["grants"][who] = lines
        print("  grants %s (%d baris):" % (who, len(lines)))
        for l in lines:
            print("    " + l)
    return fails


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--mode", choices=["migrate", "rollback-park",
                                       "verify"], default="migrate")
    ap.add_argument("--candidate-dir", required=True)
    ap.add_argument("--gate-held", action="store_true",
                    help="operator menyatakan traffic ditahan "
                         "(release OFF/route hold) selama migrasi")
    ap.add_argument("--stop-after", choices=["revoke", "delta-wg"],
                    help="berhenti terencana sesudah fase (uji "
                         "interrupted/partial; exit 3)")
    ap.add_argument("--manifest-out")
    args = ap.parse_args()
    if args.mode in ("migrate", "rollback-park") and not args.gate_held:
        print("BLOCK: --gate-held wajib (DDL autocommit; gate "
              "partial tidak boleh terekspos traffic)")
        return 2
    try:
        verify_candidate_hashes(args.candidate_dir)
        manifest = {}
        all_fails = []
        # Audit104-A: preflight target KEDUA billing sebelum
        # mutasi pertama (wrong target v2 tidak boleh memutasi WG).
        prepared = {}
        for key in ("wg", "v2"):
            c = cfg_for(key)
            db = DB(c)
            preflight_target(db, c)
            nhost = user_host(db, c["notify"])
            whost = user_host(db, c["writer"])
            if nhost != c["notify_host"]:
                raise Block("host notify terdaftar %s != pola %s: "
                            "BLOCK preflight" % (nhost,
                                                 c["notify_host"]))
            prepared[key] = (c, db, nhost, whost)
        for key in ("wg", "v2"):
            c, db, nhost, whost = prepared[key]
            print("== %s schema=%s notify=%s@%s writer=%s@%s "
                  "definer=%s@%s mode=%s =="
                  % (key, c["schema"], c["notify"], nhost,
                     c["writer"], whost, c["definer"],
                     c["definer_host"], args.mode))
            if args.mode == "verify":
                all_fails += postconditions(db, c, nhost, whost,
                                            manifest)
                continue
            park(db, c, nhost)
            if args.mode == "rollback-park":
                # Integritas baru dipertahankan: definisi tetap,
                # INSERT watch tetap absen (tidak dipulihkan).
                revoke_privilege(db, c["notify"], nhost, "INSERT",
                                 c["schema"], c["watch"],
                                 "INSERT watch (rollback-park)")
                print(" %s PARKED: SELECT view/EXECUTE prosedur "
                      "dicabut, definisi A102 + tanpa INSERT "
                      "watch dipertahankan" % key)
                continue
            print(" fase revoke kondisional %s" % key)
            revoke_privilege(db, c["notify"], nhost, "INSERT",
                             c["schema"], c["watch"], "INSERT watch")
            for t in c["raw"]:
                revoke_privilege(db, c["notify"], nhost, "SELECT",
                                 c["schema"], t,
                                 "SELECT mentah %s" % t)
            for f in c["functions"]:
                revoke_execute(db, c["notify"], nhost, c["schema"], f,
                               "fungsi %s (notify)" % f)
            for rname in c["functions"] + [c["procedure"]]:
                revoke_execute(db, c["writer"], whost, c["schema"],
                               rname, "%s (writer)" % rname)
            if args.stop_after == "revoke":
                print("STOP-AFTER revoke (%s): fase revoke "
                      "selesai, delta belum diinstall" % key)
                continue
            provision_definer(db, c)
            print(" install delta terintegrasi penuh %s "
                  "(pin %s/%s/sql_mode)" % (key, PIN_CHARSET,
                                            PIN_COLLATION))
            db.run(delta_sql(args.candidate_dir, c), batch=False)
            if args.stop_after == "delta-wg" and key == "wg":
                print("STOP-AFTER delta-wg: v2 belum disentuh, "
                      "gate tetap park (partial)")
                return 3
            lock_definer(db, c)
            all_fails += postconditions(db, c, nhost, whost, manifest)
        if args.manifest_out:
            with open(args.manifest_out, "w") as fh:
                json.dump(manifest, fh, indent=1, sort_keys=True)
            print("manifest runtime efektif ditulis %s"
                  % args.manifest_out)
        if args.stop_after == "revoke" and args.mode == "migrate":
            print("STOP-AFTER revoke kedua billing: state partial "
                  "terencana, gate tetap park")
            return 3
        if all_fails:
            print("HASIL FAIL postcondition: %s" % ", ".join(all_fails))
            return 1
        print("HASIL %s OK (gate tetap ditahan operator sampai "
              "smoke + keputusan owner; release OFF)" % args.mode)
        return 0
    except Block as e:
        print("BLOCK/FAIL-CLOSED: %s" % e)
        print("Gate tetap park; tidak ada fallback A101/grant "
              "langsung yang dipulihkan. Perbaiki penyebab, "
              "rerun skrip yang sama (idempoten state-aware).")
        return 1


if __name__ == "__main__":
    sys.exit(main())
