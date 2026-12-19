#!/usr/bin/env python3
# Audit105-A composed restricted roles: fresh provisioning path.
# Satu kandidat: notify hold/alert/read (tanpa tulis ekonomi
# langsung, tanpa kredensial writer), writer = otoritas CLI
# executor-host-only (release existing), ro = baca otoritas,
# worker = claim effect/alert saja, web = baca + nama saja,
# definer = terkunci SEBELUM grant privileged apa pun.
# Preflight kedua billing SEBELUM mutasi pertama: pin target
# persis (versi/server_id/hostname/skema/akun/host pola/TLS)
# + fingerprint skema/constraint/trigger dibandingkan nilai
# expected terpaku di kode ini (drift = BLOCK, nol mutasi).
# Pin di bawah adalah pin fixture iso audit105; staging apply
# wajib re-pin nilai staging persis di bawah GO owner.
# Kredensial hanya via environment, tidak pernah dicetak:
#   A105_<WG|V2>_HOST/_PORT/_SCHEMA/_ADMIN_USER/_ADMIN_PW
#   A105_<WG|V2>_<NOTIFY|WRITER|RO|WORKER|WEB|DEFINER>_PW
#   A105_SSL_CA (wajib, bundle CA kedua billing iso)
import argparse, hashlib, json, os, re, subprocess, sys

PIN_TARGET = {
    "wg": dict(version="11.8.9", server_id="10501",
               hostname="laptopgrt2", schema="a105_wg_iso"),
    "v2": dict(version="10.5.28", server_id="10502",
               hostname="a105-db-v2", schema="a105_v2_iso"),
}
# Fingerprint expected fixture iso (diukur run eksplorasi
# audit105 dari dump skema staging --no-data + topup-ddl WG,
# dev2-schema + qris-release-ddl v2, + trigger marker;
# lihat composed.md). Drift apa pun = BLOCK sebelum mutasi.
PIN_FINGERPRINT = {
    # fresh: sebelum delta (nol view/rutin kandidat);
    # provisioned: sesudah delta A102 (5 view + 4 rutin).
    # Keduanya terpaku; drift di state mana pun = BLOCK.
    "wg": {"fresh":
           "45f2ec4b2a0a3d2c7a608882b059d7db085bf6d0e31de5becad440a60f5e0cf1",
           "provisioned":
           "f1ffd32aba23efad59f26fc56fc0df01bca357444fb2540f4898f3aa63ae2204"},
    "v2": {"fresh":
           "7317aa0798788eb2922488426413e5e2ded199945d4d55b14d121ed31e0296f7",
           "provisioned": "12cd262b74f737a659389f0277a59159a0001a52f10fdb5a8d25b97a37071d4e"},
}
HOST_PATTERN = "172.%"
PIN_SQL_MODE = "STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION"

# Akun persis per billing (allowlist; checker memverifikasi
# himpunan yang sama secara independen).
ACCOUNTS = {
    "wg": dict(notify="paylist_notify_wg", writer="a105_writer_wg",
               ro="a105_ro_wg", worker="a105_worker_wg",
               web="a105_web_wg", definer="a105_definer_wg"),
    "v2": dict(notify="qris_notify_v2", writer="a105_writer_v2",
               ro="a105_ro_v2", worker="a105_worker_v2",
               web="a105_web_v2", definer="a105_definer_v2"),
}
VIEWS = {
    "wg": ["paylist_notify_tuple_status",
           "paylist_notify_binding_status",
           "paylist_notify_release_status",
           "paylist_notify_watch_status",
           "paylist_notify_receipt_claim_status"],
    "v2": ["qris_notify_tuple_status",
           "qris_notify_binding_status",
           "qris_notify_release_status",
           "qris_notify_watch_status",
           "qris_notify_receipt_claim_status"],
}
PROC = {"wg": "paylist_notify_watch_anchor",
        "v2": "qris_notify_watch_anchor"}
SECTION = {"wg": ("=== Warganet ===", "=== v2New ==="),
           "v2": ("=== v2New ===", None)}

# Grant restricted per role: (priv, tabel, kolom|None).
# Notify: matcher/hold/alert/read saja. TANPA UPDATE
# payment/proforma/pelanggan/mitra, TANPA INSERT ledger/
# saldo_history/effect, TANPA UPDATE applied_at log.
LOG_UPD_WG = ("id,device,source_pkg,amount,raw_title,raw_text,"
              "notif_time,dedupe_key,payload_json,match_status,"
              "apply_note,matched_id_payment,matched_id_pelanggan,"
              "spent_of_log_id,receipt_ref,rematch_count,"
              "last_rematch_at,rematched_by")
LOG_UPD_V2 = ("id,device,source_pkg,amount,raw_title,raw_text,"
              "notif_time,dedupe_key,payload_json,match_status,"
              "apply_note,matched_id_proforma,matched_id_pelanggan,"
              "spent_of_log_id,receipt_ref,rematch_count,"
              "last_rematch_at,rematched_by")
EFF_UPD = ("status,attempts,next_attempt_at,last_error,"
           "claimed_at,claim_token,message_id,sent_at")
ALERT_UPD = ("status,attempts,last_error,claimed_at,"
             "claim_token,message_id,sent_at")

def grants_for(key):
    if key == "wg":
        notify = [
            ("SELECT", "paylist_config", "id,secret_hash"),
            ("SELECT", "paylist_log", None),
            ("INSERT", "paylist_log", None),
            ("UPDATE", "paylist_log", LOG_UPD_WG),
            ("SELECT", "payment", None),
            ("SELECT", "pelanggan", None),
            ("SELECT", "mitra", None),
            ("SELECT", "poin_status", None),
            ("SELECT", "pppoe", None),
            ("SELECT", "saldo_mitra", None),
            ("SELECT", "pemasukan", None),
            ("SELECT", "pemasukan_hotspot", None),
            ("SELECT", "paylist_event_claims", None),
            ("INSERT", "paylist_event_claims", None),
            ("SELECT", "paylist_spent_claims", None),
            ("INSERT", "paylist_spent_claims", None),
            ("SELECT", "paylist_spent_amount_locks", None),
            ("INSERT", "paylist_spent_amount_locks", None),
            ("INSERT", "paylist_legacy_quarantine_claims", None),
            ("UPDATE", "paylist_legacy_quarantine_claims", None),
            ("SELECT", "paylist_alert_config", None),
            ("SELECT", "paylist_alert_outbox", None),
            ("INSERT", "paylist_alert_outbox", None),
        ]
        writer_tables_rw = [
            "paylist_log", "payment", "pelanggan", "mitra",
            "paylist_manual_operations", "paylist_manual_releases",
            "paylist_evidence_bindings", "paylist_evidence_watch",
            "paylist_receipt_claims", "paylist_event_claims",
            "paylist_spent_claims", "paylist_spent_amount_locks",
            "paylist_legacy_quarantine_claims",
            "paylist_mikrotik_provisioning"]
        writer_insert = [
            "pemasukan", "pemasukan_hotspot", "saldo_history",
            "paylist_effect_outbox", "paylist_alert_outbox",
            "report"]
        writer_select = [
            "poin_status", "pppoe", "saldo_mitra",
            "paylist_config", "users", "paylist_alert_config",
            "paylist_legacy_tombstone_total",
            "paylist_code_tombstone",
            "paylist_allocation_generations"]
        worker = [
            ("SELECT", "paylist_effect_outbox", None),
            ("UPDATE", "paylist_effect_outbox", EFF_UPD),
            ("SELECT", "paylist_alert_outbox", None),
            ("UPDATE", "paylist_alert_outbox", ALERT_UPD),
            ("SELECT", "paylist_alert_config", None)]
        web = [("SELECT", "payment", None),
               ("SELECT", "pelanggan", None),
               ("SELECT", "pemasukan", None),
               ("UPDATE", "pelanggan", "nama_pelanggan")]
    else:
        notify = [
            ("SELECT", "paylist_config", "id,secret_hash"),
            ("SELECT", "qris_notif_log", None),
            ("INSERT", "qris_notif_log", None),
            ("UPDATE", "qris_notif_log", LOG_UPD_V2),
            ("SELECT", "proforma", None),
            ("SELECT", "payment", None),
            ("SELECT", "pelanggan", None),
            ("SELECT", "router", None),
            ("SELECT", "pemasukan", None),
            ("SELECT", "qris_event_claims", None),
            ("INSERT", "qris_event_claims", None),
            ("SELECT", "qris_spent_claims", None),
            ("INSERT", "qris_spent_claims", None),
            ("INSERT", "qris_legacy_quarantine_claims", None),
            ("UPDATE", "qris_legacy_quarantine_claims", None),
            ("SELECT", "qris_alert_config", None),
            ("SELECT", "qris_alert_outbox", None),
            ("INSERT", "qris_alert_outbox", None),
        ]
        writer_tables_rw = [
            "qris_notif_log", "proforma", "pelanggan",
            "qris_release_operations", "qris_manual_releases",
            "qris_evidence_bindings", "qris_evidence_watch",
            "qris_receipt_claims", "qris_event_claims",
            "qris_spent_claims", "qris_legacy_quarantine_claims",
            "qris_mikrotik_provisioning"]
        writer_insert = [
            "pemasukan", "qris_effect_outbox",
            "qris_alert_outbox", "report"]
        writer_select = [
            "payment", "router", "paylist_config", "users",
            "qris_alert_config", "paylist_legacy_tombstone_total",
            "paylist_code_tombstone",
            "qris_allocation_generations",
            "paylist_merchant_registry", "paylist_merchant_alias",
            "paylist_merchant_tenant", "paylist_retention_config",
            "paylist_retention_config_history"]
        worker = [
            ("SELECT", "qris_effect_outbox", None),
            ("UPDATE", "qris_effect_outbox", EFF_UPD),
            ("SELECT", "qris_alert_outbox", None),
            ("UPDATE", "qris_alert_outbox", ALERT_UPD),
            ("SELECT", "qris_alert_config", None)]
        web = [("SELECT", "proforma", None),
               ("SELECT", "pelanggan", None),
               ("SELECT", "pemasukan", None),
               ("UPDATE", "pelanggan", "nama_pelanggan")]
    writer = []
    for t in writer_tables_rw:
        writer += [("SELECT", t, None), ("INSERT", t, None),
                   ("UPDATE", t, None)]
    for t in writer_insert:
        writer += [("SELECT", t, None), ("INSERT", t, None)]
    for t in writer_select:
        writer += [("SELECT", t, None)]
    ro_tables = sorted({t for _, t, _ in writer})
    ro = [("SELECT", t, None) for t in ro_tables]
    return dict(notify=notify, writer=writer, ro=ro,
                worker=worker, web=web)


class Block(Exception):
    pass


def qident(s):
    return "`" + s.replace("`", "``") + "`"


def qlit(s):
    return "'" + s.replace("\\", "\\\\").replace("'", "\\'") + "'"


class DB:
    def __init__(self, cfg):
        self.c = cfg

    def run(self, sql, batch=True):
        env = dict(os.environ, MYSQL_PWD=self.c["admin_pw"])
        cmd = ["mariadb", "-h", self.c["host"], "-P",
               str(self.c["port"]), "-u", self.c["admin_user"],
               "--default-character-set=utf8mb4",
               "--ssl-ca=" + os.environ["A105_SSL_CA"],
               "--ssl-verify-server-cert"]
        if batch:
            cmd += ["-N", "-B"]
        p = subprocess.run(cmd, input=sql, capture_output=True,
                           text=True, env=env)
        if p.returncode != 0:
            raise Block("SQL gagal rc=%d: %s | stmt: %s" % (
                p.returncode, p.stderr.strip()[:300],
                sql.strip().splitlines()[0][:160]
                if sql.strip() else ""))
        return p.stdout

    def rows(self, sql):
        out = self.run(sql)
        return [l.split("\t") for l in out.splitlines() if l != ""]

    def scalar(self, sql):
        r = self.rows(sql)
        return r[0][0] if r else None


def cfg_for(key):
    p = "A105_" + key.upper()
    def env(name, required=True):
        v = os.environ.get(p + "_" + name)
        if required and not v:
            raise Block("env %s_%s wajib" % (p, name))
        return v
    return dict(key=key, host=env("HOST"),
                port=int(env("PORT", required=False) or 3306),
                schema=env("SCHEMA"),
                admin_user=env("ADMIN_USER", required=False)
                or "root",
                admin_pw=env("ADMIN_PW"),
                pw={role: env(role.upper() + "_PW")
                    for role in ACCOUNTS[key]})


def fingerprint(db, schema):
    """Fingerprint skema+constraint+trigger+view/rutin yang ada.
    Deterministik, tanpa data baris."""
    parts = []
    queries = [
        ("tables",
         "SELECT TABLE_NAME,TABLE_TYPE,ENGINE,TABLE_COLLATION "
         "FROM information_schema.TABLES WHERE TABLE_SCHEMA=%s "
         "ORDER BY 1" % qlit(schema)),
        ("columns",
         "SELECT TABLE_NAME,COLUMN_NAME,ORDINAL_POSITION,"
         "COLUMN_TYPE,IS_NULLABLE,CHARACTER_SET_NAME,"
         "COLLATION_NAME,EXTRA FROM information_schema.COLUMNS "
         "WHERE TABLE_SCHEMA=%s ORDER BY 1,3" % qlit(schema)),
        ("indexes",
         "SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,"
         "COLUMN_NAME,COLLATION,SUB_PART,INDEX_TYPE FROM "
         "information_schema.STATISTICS WHERE TABLE_SCHEMA=%s "
         "ORDER BY 1,2,4" % qlit(schema)),
        ("constraints",
         "SELECT CONSTRAINT_NAME,TABLE_NAME,CONSTRAINT_TYPE FROM "
         "information_schema.TABLE_CONSTRAINTS WHERE "
         "CONSTRAINT_SCHEMA=%s ORDER BY 1,2" % qlit(schema)),
        ("keycolusage",
         "SELECT CONSTRAINT_NAME,TABLE_NAME,COLUMN_NAME,"
         "REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM "
         "information_schema.KEY_COLUMN_USAGE WHERE "
         "CONSTRAINT_SCHEMA=%s ORDER BY 1,2,3" % qlit(schema)),
        ("triggers",
         "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,"
         "EVENT_OBJECT_TABLE,ACTION_STATEMENT FROM "
         "information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=%s "
         "ORDER BY 1" % qlit(schema)),
        ("routines",
         "SELECT ROUTINE_NAME,ROUTINE_TYPE FROM "
         "information_schema.ROUTINES WHERE ROUTINE_SCHEMA=%s "
         "ORDER BY 1" % qlit(schema)),
        ("views",
         "SELECT TABLE_NAME FROM information_schema.VIEWS "
         "WHERE TABLE_SCHEMA=%s ORDER BY 1" % qlit(schema)),
    ]
    counts = {}
    for label, sql in queries:
        rows = db.rows(sql)
        counts[label] = len(rows)
        norm = []
        for r in rows:
            cells = ["" if x is None else x for x in r]
            if label == "triggers":
                cells[-1] = re.sub(r"\s+", " ", cells[-1]).strip()
            norm.append("\t".join(cells))
        parts.append(label + "\n" + "\n".join(norm))
    digest = hashlib.sha256("\n--\n".join(parts).encode()).hexdigest()
    return digest, counts


def locked_state(db, user, host):
    """True/False eksplisit, None = unknown (fail-closed)."""
    priv = db.scalar(
        "SELECT Priv FROM mysql.global_priv WHERE User=%s "
        "AND Host=%s" % (qlit(user), qlit(host)))
    if priv is None:
        return None
    try:
        val = json.loads(priv).get("account_locked", None)
    except ValueError:
        return None
    return val if isinstance(val, bool) else None


def preflight(db, c, expect_fingerprint=True):
    pin = PIN_TARGET[c["key"]]
    if not os.environ.get("A105_SSL_CA"):
        raise Block("A105_SSL_CA wajib (TLS verify server cert)")
    if c["schema"] != pin["schema"]:
        raise Block("target %s skema %s != pin %s (wrong target, "
                    "BLOCK sebelum mutasi)"
                    % (c["key"], c["schema"], pin["schema"]))
    ver = db.scalar("SELECT VERSION()") or ""
    sid = db.scalar("SELECT @@server_id") or ""
    host = db.scalar("SELECT @@hostname") or ""
    rows = db.rows("SHOW SESSION STATUS LIKE 'Ssl_cipher'")
    cipher = rows[0][1] if rows and len(rows[0]) > 1 else ""
    if not ver.startswith(pin["version"] + "-") \
            and ver != pin["version"]:
        raise Block("target %s versi %s != pin %s (BLOCK)"
                    % (c["key"], ver, pin["version"]))
    if sid != pin["server_id"] or host != pin["hostname"]:
        raise Block("target %s server_id/hostname %s/%s != pin "
                    "%s/%s (BLOCK sebelum mutasi)"
                    % (c["key"], sid, host, pin["server_id"],
                       pin["hostname"]))
    if not cipher:
        raise Block("target %s sesi admin tanpa TLS cipher (BLOCK)"
                    % c["key"])
    sch = db.rows(
        "SELECT DEFAULT_CHARACTER_SET_NAME,DEFAULT_COLLATION_NAME "
        "FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=%s"
        % qlit(c["schema"]))
    if len(sch) != 1:
        raise Block("target %s skema %s tidak ada (BLOCK)"
                    % (c["key"], c["schema"]))
    fp, counts = fingerprint(db, c["schema"])
    print(" preflight %s versi=%s server_id=%s host=%s skema=%s "
          "charset/collation=%s/%s tls=%s fingerprint=%s counts=%s"
          % (c["key"], ver, sid, host, c["schema"], sch[0][0],
             sch[0][1], cipher, fp, counts))
    if expect_fingerprint:
        pins = PIN_FINGERPRINT[c["key"]]
        state_fp = [k for k, v in pins.items() if v == fp]
        if not state_fp:
            raise Block(
                "target %s fingerprint skema/constraint/"
                "trigger drift: %s != expected terpaku %s "
                "(BLOCK sebelum mutasi apa pun)"
                % (c["key"], fp, pins))
        print(" preflight %s fingerprint cocok state=%s"
              % (c["key"], state_fp[0]))
    # Akun kandidat: absen (fresh) atau tepat satu host persis.
    state = {}
    for role, user in ACCOUNTS[c["key"]].items():
        hosts = [r[0] for r in db.rows(
            "SELECT Host FROM mysql.user WHERE User=%s "
            "AND is_role='N'" % qlit(user))]
        if hosts and hosts != [HOST_PATTERN]:
            raise Block("akun %s host terdaftar %s != allowlist "
                        "persis [%s] (BLOCK sebelum mutasi)"
                        % (user, hosts, HOST_PATTERN))
        state[role] = bool(hosts)
    print(" preflight %s akun kandidat ada=%s (fresh=%s)"
          % (c["key"], state, not any(state.values())))
    return fp, state


def create_locked_definer(db, c):
    """Definer dibuat + dikunci SEBELUM grant privileged apa pun,
    lalu state terkunci diverifikasi eksplisit."""
    user = ACCOUNTS[c["key"]]["definer"]
    who = "%s@%s" % (qlit(user), qlit(HOST_PATTERN))
    exists = db.rows("SELECT Host FROM mysql.user WHERE User=%s "
                     "AND is_role='N'" % qlit(user))
    if not exists:
        # ACCOUNT LOCK pada CREATE: tidak ada jendela login
        # sama sekali sebelum lock.
        db.run("CREATE USER %s IDENTIFIED BY %s REQUIRE SSL "
               "ACCOUNT LOCK" % (who, qlit(c["pw"]["definer"])))
        print("  definer %s dibuat REQUIRE SSL ACCOUNT LOCK "
              "(sebelum grant apa pun)" % who)
    else:
        db.run("ALTER USER %s IDENTIFIED BY %s REQUIRE SSL "
               "ACCOUNT LOCK" % (who, qlit(c["pw"]["definer"])))
        print("  definer %s sudah ada: re-lock sebelum grant"
              % who)
    locked = locked_state(db, user, HOST_PATTERN)
    if locked is not True:
        raise Block("definer %s account_locked=%r bukan True "
                    "eksplisit sesudah lock (fail-closed)"
                    % (who, locked))
    print("  definer %s account_locked=True terverifikasi "
          "sebelum grant privileged" % who)


def create_principal(db, c, role):
    user = ACCOUNTS[c["key"]][role]
    who = "%s@%s" % (qlit(user), qlit(HOST_PATTERN))
    exists = db.rows("SELECT Host FROM mysql.user WHERE User=%s "
                     "AND is_role='N'" % qlit(user))
    if not exists:
        db.run("CREATE USER %s IDENTIFIED BY %s REQUIRE SSL"
               % (who, qlit(c["pw"][role])))
    else:
        db.run("ALTER USER %s IDENTIFIED BY %s REQUIRE SSL"
               % (who, qlit(c["pw"][role])))
    # State tidak-terkunci dibuat EKSPLISIT agar checker bisa
    # fail-closed pada unknown (bukan bool(None)==False).
    db.run("ALTER USER %s ACCOUNT UNLOCK" % who)
    locked = locked_state(db, user, HOST_PATTERN)
    if locked is not False:
        raise Block("principal %s account_locked=%r bukan False "
                    "eksplisit (fail-closed)" % (who, locked))
    print("  principal %s REQUIRE SSL account_locked=False "
          "eksplisit" % who)


def apply_grants(db, c):
    schema = c["schema"]
    for role, grants in grants_for(c["key"]).items():
        user = ACCOUNTS[c["key"]][role]
        who = "%s@%s" % (qlit(user), qlit(HOST_PATTERN))
        for priv, table, cols in grants:
            col_sql = " (%s)" % cols if cols else ""
            db.run("GRANT %s%s ON %s.%s TO %s"
                   % (priv, col_sql, qident(schema),
                      qident(table), who))
        print("  grant %s %s: %d entri restricted"
              % (role, who, len(grants)))


def delta_sql(cand_dir, c):
    text = open(os.path.join(cand_dir,
                             "principal-delta.sql")).read()
    start, end = SECTION[c["key"]]
    i = text.rfind("\n", 0, text.index(start)) + 1
    j = (text.rfind("\n", 0, text.index(end)) + 1
         if end else len(text))
    body = text[i:j]
    # Fresh: notify tidak pernah diberi SELECT mentah releases,
    # jadi REVOKE ekor delta WG dibuang (assert tepat 1x,
    # sama transformasi M1 audit104).
    pat = re.compile(r"REVOKE SELECT ON `<schema_wg>`\."
                     r"paylist_manual_releases\s+FROM "
                     r"'paylist_notify_wg'@'<host>';")
    body, n = pat.subn(
        "-- (fresh: SELECT mentah releases tidak pernah digrant)",
        body)
    if c["key"] == "wg" and n != 1:
        raise Block("transformasi delta WG REVOKE ekor %dx "
                    "(wajib 1) = drift" % n)
    if c["key"] == "v2" and n != 0:
        raise Block("transformasi delta v2 tak terduga")
    acc = ACCOUNTS[c["key"]]
    vals = {"<schema_wg>": c["schema"], "<schema_v2>": c["schema"],
            "<host>": HOST_PATTERN,
            "<definer_wg>": acc["definer"],
            "<definer_v2>": acc["definer"],
            "<definer_host>": HOST_PATTERN}
    for ph, val in vals.items():
        body = body.replace(ph, val)
    left = re.findall(r"<[a-z_]+>", body)
    if left:
        raise Block("placeholder delta tersisa %s" % left)
    pin = ("SET NAMES utf8mb4 COLLATE utf8mb4_general_ci;\n"
           "SET SESSION character_set_client=utf8mb4, "
           "character_set_connection=utf8mb4, "
           "collation_connection=utf8mb4_general_ci, "
           "sql_mode=%s;\n" % qlit(PIN_SQL_MODE))
    return pin + body


def park(db, c):
    user = ACCOUNTS[c["key"]]["notify"]
    who = "%s@%s" % (qlit(user), qlit(HOST_PATTERN))
    for v in VIEWS[c["key"]]:
        try:
            db.run("REVOKE SELECT ON %s.%s FROM %s"
                   % (qident(c["schema"]), qident(v), who))
        except Block:
            pass
    try:
        db.run("REVOKE EXECUTE ON PROCEDURE %s.%s FROM %s"
               % (qident(c["schema"]), qident(PROC[c["key"]]),
                  who))
    except Block:
        pass
    print(" %s PARKED: SELECT view + EXECUTE prosedur notify "
          "dicabut, definisi + grant restricted dipertahankan"
          % c["key"])


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--mode",
                    choices=["provision", "park",
                             "print-fingerprint"],
                    default="provision")
    ap.add_argument("--candidate-dir", required=True,
                    help="berisi principal-delta.sql A102")
    ap.add_argument("--gate-held", action="store_true")
    args = ap.parse_args()
    if args.mode in ("provision", "park") and not args.gate_held:
        print("BLOCK: --gate-held wajib (traffic ditahan "
              "operator; release OFF/route hold)")
        return 2
    try:
        # Preflight KEDUA billing sebelum mutasi pertama.
        prepared = {}
        for key in ("wg", "v2"):
            c = cfg_for(key)
            db = DB(c)
            fp, state = preflight(
                db, c,
                expect_fingerprint=args.mode != "print-fingerprint")
            prepared[key] = (c, db, fp, state)
        if args.mode == "print-fingerprint":
            for key in ("wg", "v2"):
                print("FINGERPRINT %s %s"
                      % (key, prepared[key][2]))
            return 0
        for key in ("wg", "v2"):
            c, db, fp, state = prepared[key]
            print("== %s skema=%s mode=%s fresh=%s =="
                  % (key, c["schema"], args.mode,
                     not any(state.values())))
            if args.mode == "park":
                park(db, c)
                continue
            # 1. Definer lock SEBELUM grant privileged apa pun.
            create_locked_definer(db, c)
            # 2. Principal lain (unlocked eksplisit).
            for role in ("notify", "writer", "ro", "worker",
                         "web"):
                create_principal(db, c, role)
            # 3. Grant restricted notify/writer/ro/worker/web.
            apply_grants(db, c)
            # 4. Delta A102: grant definer + view/proc DEFINER
            #    + SELECT view/EXECUTE proc notify.
            db.run(delta_sql(args.candidate_dir, c), batch=False)
            print("  delta principal A102 terpasang %s "
                  "(view/proc DEFINER definer terkunci)" % key)
            # 5. Re-assert lock definer sesudah delta.
            user = ACCOUNTS[key]["definer"]
            if locked_state(db, user, HOST_PATTERN) is not True:
                raise Block("definer %s tidak terkunci eksplisit "
                            "sesudah delta (fail-closed)" % user)
            print("  definer account_locked=True lestari "
                  "sesudah delta")
        print("HASIL %s OK (gate tetap ditahan operator; "
              "release OFF)" % args.mode)
        return 0
    except Block as e:
        print("BLOCK/FAIL-CLOSED: %s" % e)
        return 1


if __name__ == "__main__":
    sys.exit(main())
