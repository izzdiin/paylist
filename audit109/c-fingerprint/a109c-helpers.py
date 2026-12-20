#!/usr/bin/env python3
# Audit109-C helpers: raw summary compare (tanpa normalisasi apa pun),
# render clone trigger dari SHOW CREATE TRIGGER, behavioral synthetic.
import argparse, hashlib, os, subprocess, sys

FIELDS = ["name","event","timing","table","definer","sql_mode",
          "charset_client","collation_connection","db_collation",
          "body_sha256","body_len"]

def read_summary(path):
    rows = {}
    order = []
    for line in open(path, encoding="utf-8"):
        line = line.rstrip("\n")
        if not line:
            continue
        parts = line.split("\t")
        assert len(parts) == len(FIELDS), (path, len(parts), line[:120])
        rows[parts[0]] = parts
        order.append(parts[0])
    return rows, order

def cmd_compare(args):
    a, ao = read_summary(args.a)
    b, bo = read_summary(args.b)
    print(f"compare {args.label}: a_rows={len(ao)} b_rows={len(bo)}")
    diff = []
    for name in sorted(set(a) | set(b)):
        if name not in a or name not in b:
            diff.append(name)
            print(f"DIFF {name}: hanya di satu sisi")
            continue
        if a[name] != b[name]:
            diff.append(name)
            changed = [FIELDS[i] for i in range(len(FIELDS))
                       if a[name][i] != b[name][i]]
            print(f"DIFF {name}: field_beda={','.join(changed)} "
                  f"a_body_sha={a[name][9]} a_len={a[name][10]} "
                  f"b_body_sha={b[name][9]} b_len={b[name][10]}")
    same = len(set(a) & set(b)) - len([d for d in diff if d in a and d in b])
    print(f"compare {args.label}: identik_raw={same} beda_raw={len(diff)} "
          f"nama_beda={','.join(diff) if diff else '-'}")
    expect = [x for x in args.expect_diff.split(",") if x]
    ok = sorted(diff) == sorted(expect)
    if args.only_body_fields:
        for name in diff:
            if name in a and name in b:
                changed = [FIELDS[i] for i in range(len(FIELDS))
                           if a[name][i] != b[name][i]]
                if not set(changed) <= {"body_sha256", "body_len"}:
                    ok = False
                    print(f"FAIL {name}: field selain body ikut beda {changed}")
    print(f"compare {args.label}: expect_diff={','.join(expect) or '-'} "
          f"hasil={'OK' if ok else 'MISMATCH'}")
    return 0 if ok else 1

def cmd_compare_exact(args):
    a, ao = read_summary(args.a)
    b, bo = read_summary(args.b)
    if args.exclude_prefix:
        b = {k: v for k, v in b.items()
             if not k.startswith(args.exclude_prefix)}
        bo = [x for x in bo if not x.startswith(args.exclude_prefix)]
    print(f"compare-exact {args.label}: a_rows={len(ao)} b_rows={len(bo)}")
    diff = [n for n in sorted(set(a) | set(b)) if a.get(n) != b.get(n)]
    for n in diff:
        print(f"DIFF {n}: a={a.get(n)} b={b.get(n)}")
    print(f"compare-exact {args.label}: identik_raw={len(a)-len(diff)} "
          f"beda_raw={len(diff)}")
    return 0 if not diff and len(a) == len(b) else 1

def cmd_render_clone(args):
    data = open(args.showcreate, "rb").read().decode("utf-8")
    line = data.rstrip("\n")
    # fields: Trigger, sql_mode, statement, charset, collation, db_coll, created
    head = line.split("\t", 2)
    assert len(head) == 3, head
    name, sql_mode, rest = head
    tail = rest.rsplit("\t", 4)
    assert len(tail) == 5, len(tail)
    stmt, charset, collation, db_coll, _created = tail
    assert name == args.trigger, (name, args.trigger)
    assert sql_mode == args.sql_mode, (sql_mode, args.sql_mode)
    assert charset == args.charset, (charset, args.charset)
    assert collation == args.collation, (collation, args.collation)
    old_trg = f"TRIGGER `{args.trigger}`"
    new_trg = f"TRIGGER `{args.clone_schema}`.`{args.trigger}`"
    assert stmt.count(old_trg) == 1, stmt[:200]
    stmt = stmt.replace(old_trg, new_trg)
    old_on = f"ON `{args.table}`"
    new_on = f"ON `{args.clone_schema}`.`{args.table}`"
    assert stmt.count(old_on) == 1, stmt[:200]
    stmt = stmt.replace(old_on, new_on)
    out = (f"SET sql_mode='{args.sql_mode}';\n"
           f"SET character_set_client={args.charset};\n"
           f"SET collation_connection={args.collation};\n"
           f"DELIMITER //\n{stmt}//\nDELIMITER ;\n")
    open(args.out, "w", encoding="utf-8").write(out)
    print(f"render-clone {args.clone_schema}.{args.trigger} "
          f"sql_mode={sql_mode} charset={charset} collation={collation} "
          f"db_collation_show={db_coll} "
          f"sha256={hashlib.sha256(out.encode()).hexdigest()} "
          f"bytes={len(out.encode())}")
    return 0

def cmd_render_clone_hex(args):
    rows = {}
    for line in open(args.hexfile, encoding="utf-8"):
        parts = line.rstrip("\n").split("\t")
        assert len(parts) == 10, (len(parts), line[:120])
        rows[parts[0]] = parts
    assert args.trigger in rows, rows.keys()
    (name, event, timing, table, definer, sql_mode, charset,
     collation, db_coll, hexbody) = rows[args.trigger]
    assert table == args.table, (table, args.table)
    assert sql_mode == args.sql_mode, (sql_mode, args.sql_mode)
    assert charset == args.charset, (charset, args.charset)
    assert collation == args.collation, (collation, args.collation)
    user, host = definer.rsplit("@", 1)
    body = bytes.fromhex(hexbody).decode("utf-8")
    stmt = (f"CREATE DEFINER=`{user}`@`{host}` "
            f"TRIGGER `{args.clone_schema}`.`{name}` {timing} {event} "
            f"ON `{args.clone_schema}`.`{table}` FOR EACH ROW\n{body}")
    out = (f"SET sql_mode='{args.sql_mode}';\n"
           f"SET character_set_client={args.charset};\n"
           f"SET collation_connection={args.collation};\n"
           f"DELIMITER //\n{stmt}//\nDELIMITER ;\n")
    open(args.out, "w", encoding="utf-8").write(out)
    print(f"render-clone-hex {args.clone_schema}.{name} definer={definer} "
          f"sql_mode={sql_mode} charset={charset} collation={collation} "
          f"db_collation_src={db_coll} body_len={len(body.encode())} "
          f"body_sha256={hashlib.sha256(body.encode()).hexdigest()} "
          f"rendered_sha256={hashlib.sha256(out.encode()).hexdigest()} "
          f"bytes={len(out.encode())}")
    return 0

def cmd_dump_probe(args):
    import re
    data = open(args.file, "rb").read()
    print(f"dump-probe {args.label} bytes={len(data)} "
          f"audit71_comment_hits={data.count(b'Audit71')} "
          f"backslash_runs_before_A={sorted(set(len(m.group(1)) for m in re.finditer(rb'(\\+)A\[', data)))} "
          f"backslash_runs_before_z={sorted(set(len(m.group(1)) for m in re.finditer(rb'(\\+)z', data)))}")
    return 0

# ---------------- behavioral ----------------
class DB:
    def __init__(self, host, pw_env, sql_mode, charset, collation):
        self.host, self.pw = host, os.environ[pw_env]
        self.sql_mode, self.charset, self.collation = sql_mode, charset, collation
    def run(self, sql):
        full = (f"SET sql_mode='{self.sql_mode}';"
                f"SET character_set_client={self.charset};"
                f"SET collation_connection={self.collation};{sql}")
        env = dict(os.environ, MYSQL_PWD=self.pw)
        p = subprocess.run(
            ["mariadb", "--no-defaults", "--batch", "-h", self.host,
             "-uroot", "-N", "--raw", "-e", full],
            capture_output=True, text=True, env=env, timeout=60)
        if p.returncode == 0:
            return "OK"
        return "REJECT:" + parse_error(p.stderr or p.stdout, p.returncode)

def parse_error(text, rc):
    for line in (text or "").splitlines():
        line = line.strip()
        if line.startswith("ERROR "):
            # ERROR 1644 (45000) at line N: <message>
            return line.split(": ", 1)[1] if ": " in line else line
    lines = [x.strip() for x in (text or "").splitlines() if x.strip()]
    return lines[0] if lines else f"rc={rc}"

def q(v):
    if v is None:
        return "NULL"
    if isinstance(v, int):
        return str(v)
    return "'" + v.replace("\\", "\\\\").replace("'", "''") + "'"

COLS = ["account","provider","provider_ref","provider_ref_hash","target_id",
        "id_pelanggan","amount_base","amount_expected","amount_paid",
        "currency","state","reason","origin","merchant_account",
        "authoritative_txn_id"]

def insert_sql(schema, table, vals):
    cols = ",".join(COLS)
    vs = ",".join(q(vals.get(c)) for c in COLS)
    return f"INSERT INTO `{schema}`.`{table}` ({cols}) VALUES ({vs});"

def update_sql(schema, table, seed, sets):
    s = ",".join(f"`{k}`={q(v)}" for k, v in sets.items())
    return (f"UPDATE `{schema}`.`{table}` SET {s} WHERE "
            f"account={q(seed['account'])} AND provider={q(seed['provider'])} "
            f"AND provider_ref_hash={q(seed['provider_ref_hash'])};")

def base(n, **over):
    v = dict(account=f"a109c-acct-{n}", provider="midtrans",
             provider_ref=f"ref-{n}", provider_ref_hash=f"{n:064x}",
             target_id=None, id_pelanggan="0899000101",
             amount_base=100000, amount_expected=100101, amount_paid=None,
             currency="IDR", state="pending", reason=None,
             origin="callback", merchant_account="merch-1",
             authoritative_txn_id=f"txn-{n}")
    v.update(over)
    return v

IDENT = "identity binding callback tidak valid"
AUTH = "authoritative_txn_id tidak valid"
IDP = "id_pelanggan tidak valid"
IMM = "field immutable binding callback tidak dapat diubah"
SETTLED = "binding callback settled immutable"

# (id, kind, seed_or_insert_vals, update_sets_or_None, expected)
def cases():
    c = []
    c.append(("I1-valid-full", "ins", base(101), None, "OK"))
    c.append(("I2-valid-minimal-nulls", "ins",
              base(102, id_pelanggan=None, merchant_account=None,
                   authoritative_txn_id=None, target_id=None,
                   amount_base=None, amount_expected=None), None, "OK"))
    c.append(("I3-account-space", "ins", base(103, account="bad acct"),
              None, "REJECT:" + IDENT))
    c.append(("I4-account-A1z-bang", "ins", base(104, account="A1z!"),
              None, "REJECT:" + IDENT))
    c.append(("I5-account-leading-space", "ins", base(105, account=" A1z"),
              None, "REJECT:" + IDENT))
    c.append(("I6-provider-digit-start", "ins", base(106, provider="9pay"),
              None, "REJECT:" + IDENT))
    c.append(("I7-hash-uppercase", "ins",
              base(107, provider_ref_hash="A" * 64), None, "REJECT:" + IDENT))
    c.append(("I8-auth-space-bang", "ins",
              base(108, authoritative_txn_id="txn bad!"),
              None, "REJECT:" + IDENT))
    c.append(("I9-merchant-space-bang", "ins",
              base(109, merchant_account="merch bad!"),
              None, "REJECT:" + IDENT))
    def seed(n, **o):
        v = base(n, authoritative_txn_id=None, id_pelanggan=None)
        v.update(o)
        return v
    c.append(("U1-bind-auth+id-valid", "upd", seed(201),
              dict(authoritative_txn_id="txn-bind-201",
                   id_pelanggan="0899000201"), "OK"))
    c.append(("U2-bind-auth-space-bang", "upd", seed(202),
              dict(authoritative_txn_id="bad txn!"), "REJECT:" + AUTH))
    c.append(("U3-bind-auth-A1z-bang", "upd", seed(203),
              dict(authoritative_txn_id="A1z!"), "REJECT:" + AUTH))
    c.append(("U4-bind-id-space-bang", "upd", seed(204),
              dict(id_pelanggan="bad id!"), "REJECT:" + IDP))
    c.append(("U5-mutate-account", "upd", seed(205),
              dict(account="a109c-other-205"), "REJECT:" + IMM))
    c.append(("U6-state-pending-to-bound", "upd", seed(206),
              dict(state="bound"), "OK"))
    c.append(("U7-settled-amount_paid-change", "upd",
              seed(207, state="settled", amount_paid=1000,
                   authoritative_txn_id="txn-207"),
              dict(amount_paid=2000), "REJECT:" + SETTLED))
    c.append(("U8-bind-auth-from-empty", "upd",
              base(208, authoritative_txn_id="", id_pelanggan=None),
              dict(authoritative_txn_id="txn-bind-208"), "OK"))
    c.append(("U9-bind-auth-to-empty", "upd", seed(209),
              dict(authoritative_txn_id=""), "REJECT:" + AUTH))
    return c

def run_case(db, schema, table, case):
    cid, kind, vals, sets, _exp = case
    if kind == "ins":
        return db.run(insert_sql(schema, table, vals))
    seed_out = db.run(insert_sql(schema, table, vals))
    if seed_out != "OK":
        return "NOT_RUN_SEED:" + seed_out
    return db.run(update_sql(schema, table, vals, sets))

def outcome_ok(outcome, expected):
    if expected == "OK":
        return outcome == "OK"
    return outcome.startswith(expected)

def cmd_behavior(args):
    total_pass = total_fail = total_notrun = 0
    for billing, host, pw_env, orig, imp, iso, table in [
            ("wg", args.wg_host, "A109C_WG_PW", "a109c_wg_orig",
             "a109c_wg_imp", "a109c_wg_iso", "paylist_callback_allocations"),
            ("v2", args.v2_host, "A109C_V2_PW", "a109c_v2_orig",
             "a109c_v2_imp", "a109c_v2_iso", "qris_callback_allocations")]:
        db = DB(host, pw_env, args.sql_mode, args.charset, args.collation)
        for case in cases():
            cid, _k, _v, _s, exp = case
            o = run_case(db, orig, table, case)
            i = run_case(db, imp, table, case)
            if o.startswith("NOT_RUN") or i.startswith("NOT_RUN"):
                total_notrun += 1
                print(f"NOT_RUN {billing} {cid} orig={o} imp={i} expect={exp}")
            elif outcome_ok(o, exp) and outcome_ok(i, exp) and o == i:
                total_pass += 1
                print(f"PASS {billing} {cid} orig={o} imp={i}")
            else:
                total_fail += 1
                print(f"FAIL {billing} {cid} orig={o} imp={i} expect={exp}")
        # direct iso (full 74-trigger import) subset
        direct = [
            ("D1-iso-valid-insert", "ins", base(301), None, "OK"),
            ("D2-iso-account-A1z-bang", "ins", base(302, account="A1z!"),
             None, "REJECT:" + IDENT),
            ("D3-iso-bind-auth-valid", "upd",
             base(303, authoritative_txn_id=None, id_pelanggan=None),
             dict(authoritative_txn_id="txn-bind-303"), "OK"),
            ("D4-iso-mutate-provider", "upd",
             base(304, authoritative_txn_id=None, id_pelanggan=None),
             dict(provider="otherpay"), "REJECT:" + IMM),
        ]
        for case in direct:
            cid, _k, _v, _s, exp = case
            out = run_case(db, iso, table, case)
            if out.startswith("NOT_RUN"):
                total_notrun += 1
                print(f"NOT_RUN {billing} {cid} iso={out} expect={exp}")
            elif outcome_ok(out, exp):
                total_pass += 1
                print(f"PASS {billing} {cid} iso={out}")
            else:
                total_fail += 1
                print(f"FAIL {billing} {cid} iso={out} expect={exp}")
    print(f"BEHAVIOR PASS={total_pass} FAIL={total_fail} NOT_RUN={total_notrun}")
    return 0 if total_fail == 0 and total_notrun == 0 else 1

def cmd_behavior_post(args):
    total_pass = total_fail = total_notrun = 0
    for billing, host, pw_env, iso, table in [
            ("wg", args.wg_host, "A109C_WG_PW", "a109c_wg_iso",
             "paylist_callback_allocations"),
            ("v2", args.v2_host, "A109C_V2_PW", "a109c_v2_iso",
             "qris_callback_allocations")]:
        db = DB(host, pw_env, args.sql_mode, args.charset, args.collation)
        for case in [
                ("D5-postddl-iso-valid-insert", "ins", base(401), None, "OK"),
                ("D6-postddl-iso-account-A1z-bang", "ins",
                 base(402, account="A1z!"), None, "REJECT:" + IDENT)]:
            cid, _k, _v, _s, exp = case
            out = run_case(db, iso, table, case)
            if out.startswith("NOT_RUN"):
                total_notrun += 1
                print(f"NOT_RUN {billing} {cid} iso={out} expect={exp}")
            elif outcome_ok(out, exp):
                total_pass += 1
                print(f"PASS {billing} {cid} iso={out}")
            else:
                total_fail += 1
                print(f"FAIL {billing} {cid} iso={out} expect={exp}")
    print(f"BEHAVIOR_POST PASS={total_pass} FAIL={total_fail} "
          f"NOT_RUN={total_notrun}")
    return 0 if total_fail == 0 and total_notrun == 0 else 1

def main():
    ap = argparse.ArgumentParser()
    sub = ap.add_subparsers(dest="cmd", required=True)
    p = sub.add_parser("compare")
    p.add_argument("a"); p.add_argument("b")
    p.add_argument("--label", required=True)
    p.add_argument("--expect-diff", default="")
    p.add_argument("--only-body-fields", action="store_true")
    p.set_defaults(fn=cmd_compare)
    p = sub.add_parser("compare-exact")
    p.add_argument("a"); p.add_argument("b")
    p.add_argument("--label", required=True)
    p.add_argument("--exclude-prefix", default="")
    p.set_defaults(fn=cmd_compare_exact)
    p = sub.add_parser("render-clone")
    p.add_argument("showcreate"); p.add_argument("out")
    p.add_argument("--trigger", required=True)
    p.add_argument("--clone-schema", required=True)
    p.add_argument("--table", required=True)
    p.add_argument("--sql-mode", required=True)
    p.add_argument("--charset", required=True)
    p.add_argument("--collation", required=True)
    p.set_defaults(fn=cmd_render_clone)
    p = sub.add_parser("render-clone-hex")
    p.add_argument("hexfile"); p.add_argument("out")
    p.add_argument("--trigger", required=True)
    p.add_argument("--clone-schema", required=True)
    p.add_argument("--table", required=True)
    p.add_argument("--sql-mode", required=True)
    p.add_argument("--charset", required=True)
    p.add_argument("--collation", required=True)
    p.set_defaults(fn=cmd_render_clone_hex)
    p = sub.add_parser("dump-probe")
    p.add_argument("file"); p.add_argument("--label", required=True)
    p.set_defaults(fn=cmd_dump_probe)
    for name, fn in [("behavior", cmd_behavior),
                     ("behavior-post", cmd_behavior_post)]:
        p = sub.add_parser(name)
        p.add_argument("--wg-host", required=True)
        p.add_argument("--v2-host", required=True)
        p.add_argument("--sql-mode", required=True)
        p.add_argument("--charset", required=True)
        p.add_argument("--collation", required=True)
        p.set_defaults(fn=fn)
    args = ap.parse_args()
    return args.fn(args)

if __name__ == "__main__":
    sys.exit(main())
