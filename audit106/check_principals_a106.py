#!/usr/bin/env python3
# Audit106-A checker principal composed restricted.
# Perbaikan atas checker audit104-B:
#  - allowlist akun/host PERSIS per role (bukan validasi host
#    generik): akun ekstra/host beda = REJECT.
#  - account_locked wajib state eksplisit terverifikasi:
#    definer True, lain False; missing/unparseable/unknown =
#    REJECT fail-closed (bukan bool(locked)).
#  - terikat identitas target: versi/server_id/hostname/
#    skema persis + sesi TLS.
#  - whitelist grant efektif persis skema nyata composed
#    (notify/writer/ro/worker/web/definer), bukan model
#    sintetis root-only.
# Kredensial admin iso hanya via env A106_CHECK_PW.
import argparse, json, os, subprocess, sys

PIN = {
    "wg": dict(version="11.8.9", server_id="10601",
               hostname="laptopgrt2", schema="a106_wg_iso"),
    "v2": dict(version="10.5.28", server_id="10602",
               hostname="a106-db-v2", schema="a106_v2_iso"),
}
HOST = "172.%"
ACCOUNTS = {
    "wg": dict(notify="paylist_notify_wg", writer="a106_writer_wg",
               ro="a106_ro_wg", worker="a106_worker_wg",
               web="a106_web_wg", definer="a106_definer_wg"),
    "v2": dict(notify="qris_notify_v2", writer="a106_writer_v2",
               ro="a106_ro_v2", worker="a106_worker_v2",
               web="a106_web_v2", definer="a106_definer_v2"),
}
LOG_UPD_WG = ("id,device,source_pkg,amount,raw_title,raw_text,"
              "notif_time,dedupe_key,payload_json,match_status,"
              "apply_note,matched_id_payment,matched_id_pelanggan,"
              "spent_of_log_id,receipt_ref,rematch_count,"
              "last_rematch_at,rematched_by").split(",")
LOG_UPD_V2 = ("id,device,source_pkg,amount,raw_title,raw_text,"
              "notif_time,dedupe_key,payload_json,match_status,"
              "apply_note,matched_id_proforma,matched_id_pelanggan,"
              "spent_of_log_id,receipt_ref,rematch_count,"
              "last_rematch_at,rematched_by").split(",")
EFF_UPD = ("status,attempts,next_attempt_at,last_error,"
           "claimed_at,claim_token,message_id,sent_at").split(",")
ALERT_UPD = ("status,attempts,last_error,claimed_at,"
             "claim_token,message_id,sent_at").split(",")
LOG_INS = ("device,source_pkg,amount,raw_title,raw_text,"
           "notif_time,dedupe_key,match_status,"
           "payload_json").split(",")
ALERT_INS = "log_id,wa_number,message".split(",")


def whitelist(b):
    W = {r: set() for r in ACCOUNTS[b]}
    def T(role, table, *privs):
        for p in privs:
            W[role].add(("table", table, "", p))
    def C(role, table, cols, priv):
        for c in cols:
            W[role].add(("col", table, c, priv))
    def P(role, routine):
        W[role].add(("proc", routine, "", "execute"))
    if b == "wg":
        log, settle = "paylist_log", "payment"
        ops, rel, bind = ("paylist_manual_operations",
                          "paylist_manual_releases",
                          "paylist_evidence_bindings")
        watch, claims = ("paylist_evidence_watch",
                         "paylist_receipt_claims")
        alert, alertcfg = ("paylist_alert_outbox",
                           "paylist_alert_config")
        effect = "paylist_effect_outbox"
        views = ["paylist_notify_tuple_status",
                 "paylist_notify_binding_status",
                 "paylist_notify_release_status",
                 "paylist_notify_watch_status",
                 "paylist_notify_receipt_claim_status"]
        proc = "paylist_notify_watch_anchor"
        funcs = ["paylist_php_json_string",
                 "paylist_tuple_id_array_canonical",
                 "paylist_notify_tuple_recomputed_sha256"]
        C("notify", "paylist_config", ["id", "secret_hash"],
          "select")
        T("notify", log, "select")
        C("notify", log, LOG_INS, "insert")
        C("notify", log, LOG_UPD_WG, "update")
        for t in ("payment", "pelanggan", "mitra", "poin_status",
                  "pppoe", "saldo_mitra", "pemasukan",
                  "pemasukan_hotspot", alertcfg):
            T("notify", t, "select")
        for t in ("paylist_event_claims", "paylist_spent_claims",
                  "paylist_spent_amount_locks"):
            T("notify", t, "select", "insert")
        T("notify", alert, "select")
        C("notify", alert, ALERT_INS, "insert")
        T("notify", "paylist_legacy_quarantine_claims",
          "insert", "update")
        C("notify", "paylist_legacy_tombstone_total", ["total"],
          "select")
        C("notify", "paylist_code_tombstone",
          ["expected_nominal", "invoice_id"], "select")
        C("notify", "paylist_allocation_generations",
          ["id", "payment_id", "kode_unik", "expected_nominal",
           "kind", "allocated_at"], "select")
        rw = [log, "payment", "pelanggan", "mitra", ops, rel,
              bind, watch, claims, "paylist_event_claims",
              "paylist_spent_claims",
              "paylist_spent_amount_locks",
              "paylist_legacy_quarantine_claims",
              "paylist_mikrotik_provisioning"]
        ins = ["pemasukan", "pemasukan_hotspot", "saldo_history",
               effect, alert, "report"]
        sel = ["poin_status", "pppoe", "saldo_mitra",
               "paylist_config", "users", alertcfg,
               "paylist_legacy_tombstone_total",
               "paylist_code_tombstone",
               "paylist_allocation_generations"]
        web_sel = ["payment", "pelanggan", "pemasukan"]
    else:
        log, settle = "qris_notif_log", "proforma"
        ops, rel, bind = ("qris_release_operations",
                          "qris_manual_releases",
                          "qris_evidence_bindings")
        watch, claims = ("qris_evidence_watch",
                         "qris_receipt_claims")
        alert, alertcfg = ("qris_alert_outbox",
                           "qris_alert_config")
        effect = "qris_effect_outbox"
        views = ["qris_notify_tuple_status",
                 "qris_notify_binding_status",
                 "qris_notify_release_status",
                 "qris_notify_watch_status",
                 "qris_notify_receipt_claim_status"]
        proc = "qris_notify_watch_anchor"
        funcs = ["qris_php_json_string",
                 "qris_tuple_id_array_canonical",
                 "qris_notify_tuple_recomputed_sha256"]
        C("notify", "paylist_config", ["id", "secret_hash"],
          "select")
        T("notify", log, "select")
        C("notify", log, LOG_INS, "insert")
        C("notify", log, LOG_UPD_V2, "update")
        for t in ("proforma", "payment", "pelanggan", "router",
                  "pemasukan", alertcfg):
            T("notify", t, "select")
        for t in ("qris_event_claims", "qris_spent_claims"):
            T("notify", t, "select", "insert")
        T("notify", alert, "select")
        C("notify", alert, ALERT_INS, "insert")
        T("notify", "qris_legacy_quarantine_claims",
          "insert", "update")
        C("notify", "paylist_legacy_tombstone_total", ["total"],
          "select")
        C("notify", "paylist_code_tombstone",
          ["expected_nominal", "invoice_id"], "select")
        C("notify", "qris_allocation_generations",
          ["id", "proforma_id", "kode_unik", "expected_nominal",
           "kind", "allocated_at"], "select")
        rw = [log, "proforma", "pelanggan", ops, rel, bind,
              watch, claims, "qris_event_claims",
              "qris_spent_claims",
              "qris_legacy_quarantine_claims",
              "qris_mikrotik_provisioning"]
        ins = ["pemasukan", effect, alert, "report"]
        sel = ["payment", "router", "paylist_config", "users",
               "poin_status",
               alertcfg, "paylist_legacy_tombstone_total",
               "paylist_code_tombstone",
               "qris_allocation_generations",
               "paylist_merchant_registry",
               "paylist_merchant_alias", "paylist_merchant_tenant",
               "paylist_retention_config",
               "paylist_retention_config_history"]
        web_sel = ["proforma", "pelanggan", "pemasukan"]
    for v in views:
        T("notify", v, "select")
    P("notify", proc)
    for t in rw:
        T("writer", t, "select", "insert", "update")
    for t in ins:
        T("writer", t, "select", "insert")
    for t in sel:
        T("writer", t, "select")
    for t in sorted(set(rw + ins + sel)):
        T("ro", t, "select")
    T("worker", effect, "select")
    C("worker", effect, EFF_UPD, "update")
    T("worker", alert, "select")
    C("worker", alert, ALERT_UPD, "update")
    T("worker", alertcfg, "select")
    for t in web_sel:
        T("web", t, "select")
    C("web", "pelanggan", ["nama_pelanggan"], "update")
    for t in (ops, bind, rel, watch, claims):
        T("definer", t, "select")
    C("definer", log, ["id", "receipt_ref", "applied_at"],
      "select")
    C("definer", watch,
      ["digits", "account", "provider", "log_id", "target_id"],
      "insert")
    P("definer", proc)
    for f in funcs:
        P("definer", f)
    return W


def q(host, port, ca, sql):
    env = dict(os.environ,
               MYSQL_PWD=os.environ["A106_CHECK_PW"])
    r = subprocess.run(
        ["mariadb", "-h", host, "-P", str(port), "-u", "root",
         "--ssl-ca=" + ca, "--ssl-verify-server-cert",
         "-N", "-B", "-e", sql],
        capture_output=True, text=True, env=env)
    if r.returncode != 0:
        print("CHECKER-ERROR", r.stderr.strip()[:300])
        sys.exit(2)
    return [l.split("\t") for l in r.stdout.splitlines()
            if l != ""]


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--host", required=True)
    ap.add_argument("--port", type=int, default=3306)
    ap.add_argument("--ca", required=True)
    ap.add_argument("--billing", choices=["wg", "v2"],
                    required=True)
    a = ap.parse_args()
    pin = PIN[a.billing]
    R = []
    ident = q(a.host, a.port, a.ca,
              "SELECT VERSION(),@@server_id,@@hostname")
    ver, sid, hname = ident[0]
    if not ver.startswith(pin["version"] + "-") \
            and ver != pin["version"]:
        R.append("versi %s != pin %s" % (ver, pin["version"]))
    if sid != pin["server_id"] or hname != pin["hostname"]:
        R.append("server_id/hostname %s/%s != pin %s/%s"
                 % (sid, hname, pin["server_id"],
                    pin["hostname"]))
    cipher = q(a.host, a.port, a.ca,
               "SHOW SESSION STATUS LIKE 'Ssl_cipher'")
    if not cipher or not cipher[0][1]:
        R.append("sesi checker tanpa TLS cipher")
    users = q(a.host, a.port, a.ca,
              "SELECT User,Host,ssl_type,is_role FROM mysql.user")
    cols = [r[0] for r in q(
        a.host, a.port, a.ca,
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS "
        "WHERE TABLE_SCHEMA='mysql' AND TABLE_NAME='user' "
        "AND COLUMN_NAME LIKE '%\\_priv'")]
    expr = ",".join("IF(`%s`='Y','%s','')" % (c, c)
                    for c in cols)
    glob = q(a.host, a.port, a.ca,
             "SELECT User,Host,CONCAT_WS(',',%s) FROM mysql.user"
             % expr)
    dbrows = q(a.host, a.port, a.ca,
               "SELECT User,Host,Db FROM mysql.db")
    tables = q(a.host, a.port, a.ca,
               "SELECT User,Host,Db,Table_name,Table_priv "
               "FROM mysql.tables_priv")
    colrows = q(a.host, a.port, a.ca,
                "SELECT User,Host,Db,Table_name,Column_name,"
                "Column_priv FROM mysql.columns_priv")
    procs = q(a.host, a.port, a.ca,
              "SELECT User,Host,Db,Routine_name,Proc_priv "
              "FROM mysql.procs_priv")
    roles = q(a.host, a.port, a.ca,
              "SELECT User,Host,Role,Admin_option "
              "FROM mysql.roles_mapping")
    gpriv = q(a.host, a.port, a.ca,
              "SELECT User,Host,Priv FROM mysql.global_priv")
    W = whitelist(a.billing)
    if len(set(ACCOUNTS[a.billing].values())) != 6:
        R.append("akun antar-role tidak dedicated")
    for role, user in ACCOUNTS[a.billing].items():
        accts = [(h, ssl) for (u, h, ssl, is_role) in users
                 if u == user and is_role == "N"]
        # Allowlist PERSIS: tepat satu akun, host persis.
        if accts != [(HOST, accts[0][1] if accts else None)] \
                or len(accts) != 1:
            R.append("%s/%s akun/host %s != allowlist persis "
                     "[(%r, REQUIRE SSL)]"
                     % (role, user, accts, HOST))
            continue
        if not accts[0][1]:
            R.append("%s/%s tanpa REQUIRE SSL" % (role, user))
        for u, h, g in glob:
            if u == user and g.strip(","):
                R.append("%s global grant %s" % (role, g))
        for u, h, db in dbrows:
            if u == user:
                R.append("%s db-wide grant Db=%r" % (role, db))
        eff = set()
        for u, h, db, t, priv in tables:
            if u != user:
                continue
            if h != HOST or db != pin["schema"] or "%" in t:
                R.append("%s table grant di luar allowlist "
                         "%s@%s %s.%s" % (role, u, h, db, t))
            if "Grant" in priv:
                R.append("%s GRANT OPTION tabel %s" % (role, t))
            for p in priv.split(","):
                if p:
                    eff.add(("table", t, "", p.lower()))
        for u, h, db, t, c, priv in colrows:
            if u != user:
                continue
            if h != HOST or db != pin["schema"] or "%" in t:
                R.append("%s column grant di luar allowlist "
                         "%s@%s %s.%s" % (role, u, h, db, t))
            if "Grant" in priv:
                R.append("%s GRANT OPTION kolom %s.%s"
                         % (role, t, c))
            for p in priv.split(","):
                if p:
                    eff.add(("col", t, c, p.lower()))
        for u, h, db, rn, priv in procs:
            if u != user:
                continue
            if h != HOST or db != pin["schema"]:
                R.append("%s proc grant di luar allowlist "
                         "%s@%s %s.%s" % (role, u, h, db, rn))
            if "Grant" in priv:
                R.append("%s GRANT OPTION rutin %s" % (role, rn))
            for p in priv.split(","):
                if p:
                    eff.add(("proc", rn, "", p.lower()))
        for u, h, role_name, adm in roles:
            if u == user:
                R.append("%s role grant %s" % (role, role_name))
        extra = eff - W[role]
        missing = W[role] - eff
        if extra:
            R.append("%s grant ekstra %s"
                     % (role, sorted(extra)))
        if missing:
            R.append("%s grant hilang %s"
                     % (role, sorted(missing)))
        # Locked state eksplisit, unknown = fail-closed.
        locked = "UNKNOWN"
        for u, h, priv in gpriv:
            if u == user and h == HOST:
                try:
                    val = json.loads(priv).get(
                        "account_locked", "UNKNOWN")
                except Exception:
                    val = "UNKNOWN"
                locked = val if isinstance(val, bool) \
                    else "UNKNOWN"
        want = True if role == "definer" else False
        if locked is not want:
            R.append("%s account_locked=%r mau %r eksplisit "
                     "(unknown=fail-closed)"
                     % (role, locked, want))
        print("role %-7s user %-20s host=%s grant=%d "
              "whitelist=%d locked=%r"
              % (role, user, HOST, len(eff), len(W[role]),
                 locked))
    if R:
        print("REJECT full %s:" % a.billing)
        for r in R:
            print(" -", r)
        return 1
    print("ACCEPT full %s target=%s/%s/%s skema=%s 6 principal "
          "exact allowlist, whitelist persis, locked eksplisit"
          % (a.billing, ver, sid, hname, pin["schema"]))
    return 0


if __name__ == "__main__":
    sys.exit(main())
