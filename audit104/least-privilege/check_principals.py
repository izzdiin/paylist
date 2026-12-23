#!/usr/bin/env python3
# Audit104-B checker least-privilege (disposable iso saja).
# Mode full: whitelist persis per role + tolak shared/wildcard/
# global/db-wide/nested-role/grant-option.
# Mode single: aturan generik untuk satu akun (uji poison).
# Kredensial root iso hanya via env A104_ROOT_PW, tidak dicetak.
import argparse, json, os, subprocess, sys

def q(host, ca, sql):
    env = dict(os.environ, MYSQL_PWD=os.environ["A104_ROOT_PW"])
    r = subprocess.run(["mariadb", "-h", host, "-u", "root",
                        "--ssl-ca=" + ca, "--ssl-verify-server-cert",
                        "-N", "-B", "-e", sql],
                       capture_output=True, text=True, env=env)
    if r.returncode != 0:
        print("CHECKER-ERROR", r.stderr.strip()[:300]); sys.exit(2)
    return [l.split("\t") for l in r.stdout.splitlines() if l != ""]

NAMES = {
 "wg": dict(cfg="paylist_config", log="paylist_log",
   alert="paylist_alert_outbox", alertcfg="paylist_alert_config",
   effect="paylist_effect_outbox", settle="payment",
   ledger="pemasukan", bal="mitra", balhist="saldo_history",
   cust="pelanggan", claims="paylist_receipt_claims",
   releases="paylist_manual_releases",
   bindings="paylist_evidence_bindings",
   watch="paylist_evidence_watch", ops="paylist_manual_operations",
   gen="paylist_allocation_generations",
   views=["paylist_notify_tuple_status","paylist_notify_binding_status",
          "paylist_notify_release_status","paylist_notify_watch_status",
          "paylist_notify_receipt_claim_status"],
   proc="paylist_notify_watch_anchor",
   funcs=["paylist_php_json_string",
          "paylist_tuple_id_array_canonical",
          "paylist_notify_tuple_recomputed_sha256"]),
 "v2": dict(cfg="qris_config", log="qris_notif_log",
   alert="qris_alert_outbox", alertcfg="qris_alert_config",
   effect="qris_effect_outbox", settle="proforma",
   ledger="pemasukan", bal="mitra", balhist="saldo_history",
   cust="pelanggan", claims="qris_receipt_claims",
   releases="qris_manual_releases",
   bindings="qris_evidence_bindings",
   watch="qris_evidence_watch", ops="qris_release_operations",
   gen="qris_allocation_generations",
   views=["qris_notify_tuple_status","qris_notify_binding_status",
          "qris_notify_release_status","qris_notify_watch_status",
          "qris_notify_receipt_claim_status"],
   proc="qris_notify_watch_anchor",
   funcs=["qris_php_json_string",
          "qris_tuple_id_array_canonical",
          "qris_notify_tuple_recomputed_sha256"]),
}

def whitelist(b):
    n = NAMES[b]; W = {r: set() for r in
                       ("notify","writer","worker","web","definer")}
    def T(role, table, *privs):
        for p in privs: W[role].add(("table", table, "", p))
    def C(role, table, cols, priv):
        for c in cols: W[role].add(("col", table, c, priv))
    def P(role, routine):
        W[role].add(("proc", routine, "", "execute"))
    T("notify", n["log"], "select")
    C("notify", n["log"], ["id","receipt_ref","dedupe_key",
      "match_status","apply_note","amount"], "insert")
    T("notify", n["alertcfg"], "select")
    C("notify", n["alert"], ["log_id","msg"], "insert")
    for v in n["views"]: T("notify", v, "select")
    C("notify", n["cfg"], ["id","secret_hash"], "select")
    C("notify", n["log"], ["match_status","apply_note"], "update")
    C("notify", "paylist_legacy_tombstone_total", ["total"], "select")
    C("notify", "paylist_code_tombstone",
      ["expected_nominal","invoice_id"], "select")
    gencols = (["id","payment_id","kode_unik","expected_nominal",
                "kind","allocated_at"] if b == "wg" else
               ["id","proforma_id","kode_unik","expected_nominal",
                "kind","allocated_at"])
    C("notify", n["gen"], gencols, "select"); P("notify", n["proc"])
    T("writer", n["settle"], "select")
    C("writer", n["settle"], ["status"], "update")
    T("writer", n["cust"], "select")
    C("writer", n["cust"], ["status","masa"], "update")
    T("writer", n["ledger"], "select")
    C("writer", n["ledger"], ["amount","keterangan"], "insert")
    T("writer", n["bal"], "select")
    C("writer", n["bal"], ["saldo"], "update")
    C("writer", n["balhist"], ["mitra_id","amount"], "insert")
    T("writer", n["effect"], "select")
    C("writer", n["effect"], ["kind","payload"], "insert")
    T("writer", n["claims"], "select")
    C("writer", n["claims"], ["receipt_ref","log_id","account"], "insert")
    T("writer", n["releases"], "select"); T("writer", n["bindings"], "select")
    T("writer", n["log"], "select")
    C("writer", n["log"], ["applied_at","match_status","apply_note"], "update")
    T("worker", n["effect"], "select")
    C("worker", n["effect"], ["status"], "update")
    T("worker", n["alert"], "select")
    C("worker", n["alert"], ["status"], "update")
    T("worker", n["alertcfg"], "select")
    T("web", n["settle"], "select"); T("web", n["cust"], "select")
    T("web", n["ledger"], "select"); C("web", n["cust"], ["nama"], "update")
    for t in (n["ops"], n["bindings"], n["releases"], n["watch"], n["claims"]):
        T("definer", t, "select")
    C("definer", n["log"], ["id","receipt_ref","applied_at"], "select")
    C("definer", n["watch"],
      ["digits","account","provider","log_id","target_id"], "insert")
    P("definer", n["proc"])
    for f in n["funcs"]: P("definer", f)
    return W

def load(host, ca):
    d = {}
    d["users"] = q(host, ca, "SELECT User,Host,ssl_type FROM mysql.user")
    # global priv: semua kolom *_priv yang bernilai Y
    cols = [r[0] for r in q(host, ca,
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS "
        "WHERE TABLE_SCHEMA='mysql' AND TABLE_NAME='user' "
        "AND COLUMN_NAME LIKE '%\\_priv'")]
    expr = ",".join("IF(`%s`='Y','%s','')" % (c, c) for c in cols)
    d["global"] = q(host, ca,
        "SELECT User,Host,CONCAT_WS(',',%s) FROM mysql.user" % expr)
    d["db"] = q(host, ca, "SELECT User,Host,Db FROM mysql.db")
    d["tables"] = q(host, ca, "SELECT User,Host,Db,Table_name,"
                              "Table_priv FROM mysql.tables_priv")
    d["cols"] = q(host, ca, "SELECT User,Host,Db,Table_name,"
                            "Column_name,Column_priv "
                            "FROM mysql.columns_priv")
    d["procs"] = q(host, ca, "SELECT User,Host,Db,Routine_name,"
                             "Proc_priv FROM mysql.procs_priv")
    d["roles"] = q(host, ca, "SELECT User,Host,Role,Admin_option "
                             "FROM mysql.roles_mapping")
    d["gpriv"] = q(host, ca, "SELECT User,Host,Priv FROM mysql.global_priv")
    return d

def generic_reasons(d, user, schema):
    """Alasan tolak generik untuk satu username."""
    R = []
    accts = [(h, s) for (u, h, s) in d["users"] if u == user]
    if not accts: return ["akun tidak ada"]
    if len(accts) > 1:
        R.append("shared: %d akun host berbeda %s" %
                 (len(accts), [h for h, _ in accts]))
    for h, ssl in accts:
        if h == "%" or h == "" or "_" in h:
            R.append("wildcard host %r" % h)
        if not ssl: R.append("tanpa REQUIRE SSL host %r" % h)
    for u, h, g in d["global"]:
        if u == user and g.strip(","):
            R.append("global grant %s" % g)
    for u, h, db in d["db"]:
        if u == user:
            R.append("db-wide/wildcard grant Db=%r" % db)
    for u, h, db, t, priv in d["tables"]:
        if u == user:
            # Db harus persis skema target; % = pola wildcard.
            # Underscore pada nama skema sah tersimpan apa adanya
            # di tables_priv (run1 membuktikan), jadi bukan alasan
            # tolak selama string persis sama dengan skema.
            if db != schema or "%" in db:
                R.append("table grant Db pola %r" % db)
            if "%" in t: R.append("wildcard tabel %r" % t)
            if "Grant" in priv: R.append("GRANT OPTION tabel %s" % t)
    for u, h, db, t, c, priv in d["cols"]:
        if u == user and (db != schema or "%" in db or "%" in t):
            R.append("column grant pola Db=%r tabel=%r" % (db, t))
        if u == user and "Grant" in priv:
            R.append("GRANT OPTION kolom %s.%s" % (t, c))
    for u, h, db, rn, priv in d["procs"]:
        if u == user and (db != schema or "%" in db):
            R.append("proc grant Db pola %r" % db)
        if u == user and "Grant" in priv:
            R.append("GRANT OPTION rutin %s" % rn)
    # role: keanggotaan apa pun ditolak; nested & shared diperjelas
    members = {}
    for u, h, role, adm in d["roles"]:
        members.setdefault(role, []).append(u)
    for u, h, role, adm in d["roles"]:
        if u == user:
            R.append("role grant %s (anggota role: %s)" %
                     (role, members.get(role)))
            # nested: role itu sendiri anggota role lain
            for u2, h2, role2, adm2 in d["roles"]:
                if u2 == role:
                    R.append("nested role %s -> %s" % (role, role2))
            if len(members.get(role, [])) > 1:
                R.append("shared role %s dipakai %s" %
                         (role, members[role]))
    return R

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--host", required=True); ap.add_argument("--ca", required=True)
    ap.add_argument("--schema", required=True)
    ap.add_argument("--billing", choices=["wg", "v2"])
    ap.add_argument("--single-user")
    ap.add_argument("--notify"); ap.add_argument("--writer")
    ap.add_argument("--worker"); ap.add_argument("--web")
    ap.add_argument("--definer")
    a = ap.parse_args()
    d = load(a.host, a.ca)
    if a.single_user:
        R = generic_reasons(d, a.single_user, a.schema)
        if R:
            print("REJECT %s: %s" % (a.single_user, "; ".join(R)))
            return 1
        print("ACCEPT-GENERIC %s" % a.single_user); return 0
    roles = dict(notify=a.notify, writer=a.writer, worker=a.worker,
                 web=a.web, definer=a.definer)
    R = []
    if len(set(roles.values())) != 5:
        R.append("shared principal antar-role %s" % roles)
    W = whitelist(a.billing)
    for role, user in roles.items():
        R += ["%s/%s: %s" % (role, user, r)
              for r in generic_reasons(d, user, a.schema)]
        # efektif persis whitelist
        eff = set()
        for u, h, db, t, priv in d["tables"]:
            if u == user:
                for p in priv.split(","):
                    if p: eff.add(("table", t, "", p.lower()))
        for u, h, db, t, c, priv in d["cols"]:
            if u == user:
                for p in priv.split(","):
                    if p: eff.add(("col", t, c, p.lower()))
        for u, h, db, rn, priv in d["procs"]:
            if u == user:
                for p in priv.split(","):
                    if p: eff.add(("proc", rn, "", p.lower()))
        extra = eff - W[role]; missing = W[role] - eff
        if extra: R.append("%s grant ekstra %s" % (role, sorted(extra)))
        if missing: R.append("%s grant hilang %s" % (role, sorted(missing)))
        # account_locked: definer 1, lain 0
        locked = None
        for u, h, priv in d["gpriv"]:
            if u == user:
                try: locked = json.loads(priv).get("account_locked")
                except Exception: locked = None
        want = True if role == "definer" else False
        if bool(locked) != want:
            R.append("%s account_locked=%r mau %r" % (role, locked, want))
        print("role %-7s user %-22s grant efektif=%d whitelist=%d "
              "locked=%s" % (role, user, len(eff), len(W[role]), locked))
    if R:
        print("REJECT full:"); [print(" -", r) for r in R]; return 1
    print("ACCEPT full %s schema=%s 5 principal dedicated, "
          "whitelist persis" % (a.billing, a.schema))
    return 0

if __name__ == "__main__":
    sys.exit(main())
