#!/usr/bin/env python3
# Audit106 composed restricted roles (staging-readiness, iso).
# Menjawab re-audit audit105 7870653984 item 2/3/4: pin manifest
# kandidat DI DALAM entrypoint mutasi, fingerprint literal
# (default/generated/CHECK/FK/definer/security), state existing
# exact sebelum unlock tanpa reset password, park terverifikasi
# + recover-park containment, redaksi kredensial, INSERT notify
# column-level log+alert.
# Satu kandidat: notify hold/alert/read (tanpa tulis ekonomi
# langsung, tanpa kredensial writer), writer = otoritas CLI
# executor-host-only (release existing), ro = baca otoritas,
# worker = claim effect/alert saja, web = baca + nama saja,
# definer = terkunci SEBELUM grant privileged apa pun.
# Preflight kedua billing SEBELUM mutasi pertama: pin target
# persis (versi/server_id/hostname/skema/akun/host pola/TLS)
# + fingerprint skema/constraint/trigger dibandingkan nilai
# expected terpaku di kode ini (drift = BLOCK, nol mutasi).
# Pin di bawah adalah pin fixture iso audit106; staging apply
# wajib re-pin nilai staging persis di bawah GO owner.
# Kredensial hanya via environment, tidak pernah dicetak:
#   A106_<WG|V2>_HOST/_PORT/_SCHEMA/_ADMIN_USER/_ADMIN_PW
#   A106_<WG|V2>_<NOTIFY|WRITER|RO|WORKER|WEB|DEFINER>_PW
#   A106_SSL_CA (wajib, bundle CA kedua billing iso)
import argparse, hashlib, json, os, re, subprocess, sys

PIN_TARGET = {
    "wg": dict(version="11.8.9", server_id="10601",
               hostname="laptopgrt2", schema="a106_wg_iso"),
    "v2": dict(version="10.5.28", server_id="10602",
               hostname="a106-db-v2", schema="a106_v2_iso"),
}
# Fingerprint expected fixture iso (diukur run eksplorasi
# audit106 dari dump skema staging --no-data + topup-ddl WG,
# dev2-schema + qris-release-ddl v2, + trigger marker;
# lihat composed.md). Drift apa pun = BLOCK sebelum mutasi.
PIN_FINGERPRINT = {
    # fresh: sebelum delta (nol view/rutin kandidat);
    # provisioned: sesudah delta A102 (5 view + 4 rutin).
    # Keduanya terpaku; drift di state mana pun = BLOCK.
    "wg": {"fresh": "5f7b28b0e2a9c3642fe1e7529045e36469c7742d509079cfa3899a69fed1997b", "provisioned": "dfb048aef8490b0f19963e514555b308edf3cfbb577cadd1025fee3d464cd252"},
    "v2": {"fresh": "95c5eadf8cdc1d9dc8b886b42344c1060a1ff29bed0d211c77e8112142f8420b", "provisioned": "5e02ad6611402edbc42b2d0fc709e7744a9e31c106a00b10edfc7ac6b0377833"},
}
HOST_PATTERN = "172.%"
# Pin kandidat audit102/a105 di dalam entrypoint (item 2):
# manifest hashes-final.txt 28 entri + digest berkasnya.
# Direct invocation provision-a106.py tanpa runner tetap
# menolak tamper/self-consistent/missing sebelum koneksi DB.
PIN_MANIFEST_FILE_SHA256 = (
    "68f0ea0abe634e469db35475e94d8ad4890c43aadaa5fda86a192d2ebca9df44")
PIN_MANIFEST_ENTRIES = 28
# Pin delta ter-render per billing (schema/host/definer iso
# persis); staging apply wajib re-pin di bawah GO owner.
PIN_RENDERED_DELTA = {"wg": "d99e7b0832378e59a8ecb8117c884afd2917618709d0047a8cd8f38b15b8a92f", "v2": "eb4ba613b7a668b9476841c962506dd380767161d0609c38a625dc27124638ac"}
LOG_INS = ("device,source_pkg,amount,raw_title,raw_text,"
           "notif_time,dedupe_key,match_status,payload_json")
ALERT_INS = "log_id,wa_number,message"
PIN_SQL_MODE = "STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION"

# Akun persis per billing (allowlist; checker memverifikasi
# himpunan yang sama secara independen).
ACCOUNTS = {
    "wg": dict(notify="paylist_notify_wg", writer="a106_writer_wg",
               ro="a106_ro_wg", worker="a106_worker_wg",
               web="a106_web_wg", definer="a106_definer_wg"),
    "v2": dict(notify="qris_notify_v2", writer="a106_writer_v2",
               ro="a106_ro_v2", worker="a106_worker_v2",
               web="a106_web_v2", definer="a106_definer_v2"),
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
            ("INSERT", "paylist_log", LOG_INS),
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
            ("INSERT", "paylist_alert_outbox", ALERT_INS),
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
            ("INSERT", "qris_notif_log", LOG_INS),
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
            ("INSERT", "qris_alert_outbox", ALERT_INS),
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
            "poin_status",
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

def redact(text):
    """Redaksi kredensial SEBELUM log (item 3)."""
    t = str(text)
    t = re.sub(r"(?i)(IDENTIFIED BY\s*)'[^']*'", r"\1'[REDACTED]'", t)
    t = re.sub(r"(?i)(password\s*[=:]\s*)\S+", r"\1[REDACTED]", t)
    for k, v in os.environ.items():
        if ("PW" in k or "SECRET" in k or "TOKEN" in k) and v \
                and len(v) >= 8:
            t = t.replace(v, "[REDACTED]")
    return t


def verify_candidate(cand_dir):
    """Pin manifest+file-set kandidat sebelum mutasi apa pun.
    Tolak: path hilang, entri berubah, manifest diganti
    self-consistent (digest berkas manifest tidak cocok)."""
    man = os.path.join(cand_dir, "hashes-final.txt")
    if not os.path.isfile(man):
        raise Block("kandidat: hashes-final.txt hilang di %s "
                    "(BLOCK sebelum mutasi)" % cand_dir)
    raw = open(man, "rb").read()
    digest = hashlib.sha256(raw).hexdigest()
    if digest != PIN_MANIFEST_FILE_SHA256:
        raise Block("kandidat: digest manifest %s != pin %s "
                    "(tamper/self-consistent ditolak, BLOCK "
                    "sebelum mutasi)" % (digest,
                                         PIN_MANIFEST_FILE_SHA256))
    entries = []
    for line in raw.decode().splitlines():
        if not line.strip():
            continue
        h, _, path = line.partition("  ")
        entries.append((h.strip(), path.strip()))
    if len(entries) != PIN_MANIFEST_ENTRIES:
        raise Block("kandidat: entri manifest %d != pin %d"
                    % (len(entries), PIN_MANIFEST_ENTRIES))
    for h, path in entries:
        fp = os.path.normpath(os.path.join(cand_dir, path))
        if not fp.startswith(os.path.normpath(cand_dir)):
            raise Block("kandidat: path manifest keluar dir %s"
                        % path)
        if not os.path.isfile(fp):
            raise Block("kandidat: berkas manifest hilang %s "
                        "(BLOCK sebelum mutasi)" % path)
        actual = hashlib.sha256(open(fp, "rb").read()).hexdigest()
        if actual != h:
            raise Block("kandidat: hash %s %s != manifest %s "
                        "(tamper ditolak sebelum mutasi)"
                        % (path, actual, h))
    print(" kandidat manifest terpin: %d entri digest=%s "
          "semua hash cocok" % (len(entries), digest))
    return digest


def expected_grants(key):
    """Himpunan grant efektif expected (tabel/kolom/proc)
    untuk verifikasi state existing sebelum unlock."""
    exp = {r: set() for r in ACCOUNTS[key]}
    for role, grants in grants_for(key).items():
        for priv, table, cols in grants:
            if cols:
                for c in cols.split(","):
                    exp[role].add(("col", table, c.strip(),
                                   priv.lower()))
            else:
                exp[role].add(("table", table, "", priv.lower()))
    # Delta A102: notify SELECT view + EXECUTE proc; definer
    # SELECT ops/bindings/releases/watch/claims + kolom log +
    # INSERT watch + EXECUTE proc/fungsi (checker whitelist).
    for v in VIEWS[key]:
        exp["notify"].add(("table", v, "", "select"))
    exp["notify"].add(("proc", PROC[key], "", "execute"))
    if key == "wg":
        ops = ["paylist_manual_operations",
               "paylist_evidence_bindings",
               "paylist_manual_releases",
               "paylist_evidence_watch",
               "paylist_receipt_claims"]
        log, watch = "paylist_log", "paylist_evidence_watch"
        funcs = ["paylist_php_json_string",
                 "paylist_tuple_id_array_canonical",
                 "paylist_notify_tuple_recomputed_sha256"]
        # notify kolom matcher sempit dari delta
        for t, cols in [("paylist_legacy_tombstone_total",
                         ["total"]),
                        ("paylist_code_tombstone",
                         ["expected_nominal", "invoice_id"]),
                        ("paylist_allocation_generations",
                         ["id", "payment_id", "kode_unik",
                          "expected_nominal", "kind",
                          "allocated_at"])]:
            for c in cols:
                exp["notify"].add(("col", t, c, "select"))
    else:
        ops = ["qris_release_operations",
               "qris_evidence_bindings",
               "qris_manual_releases",
               "qris_evidence_watch",
               "qris_receipt_claims"]
        log, watch = "qris_notif_log", "qris_evidence_watch"
        funcs = ["qris_php_json_string",
                 "qris_tuple_id_array_canonical",
                 "qris_notify_tuple_recomputed_sha256"]
        for t, cols in [("paylist_legacy_tombstone_total",
                         ["total"]),
                        ("paylist_code_tombstone",
                         ["expected_nominal", "invoice_id"]),
                        ("qris_allocation_generations",
                         ["id", "proforma_id", "kode_unik",
                          "expected_nominal", "kind",
                          "allocated_at"])]:
            for c in cols:
                exp["notify"].add(("col", t, c, "select"))
    for t in ops:
        exp["definer"].add(("table", t, "", "select"))
    for c in ["id", "receipt_ref", "applied_at"]:
        exp["definer"].add(("col", log, c, "select"))
    for c in ["digits", "account", "provider", "log_id",
              "target_id"]:
        exp["definer"].add(("col", watch, c, "insert"))
    exp["definer"].add(("proc", PROC[key], "", "execute"))
    for f in funcs:
        exp["definer"].add(("proc", f, "", "execute"))
    return exp


def effective_grants(db, c, user):
    eff = set()
    for t, priv in db.rows(
            "SELECT Table_name,Table_priv FROM mysql.tables_priv "
            "WHERE User=%s AND Host=%s AND Db=%s"
            % (qlit(user), qlit(HOST_PATTERN), qlit(c["schema"]))):
        for p in priv.split(","):
            if p:
                eff.add(("table", t, "", p.lower()))
    for t, col, priv in db.rows(
            "SELECT Table_name,Column_name,Column_priv FROM "
            "mysql.columns_priv WHERE User=%s AND Host=%s "
            "AND Db=%s" % (qlit(user), qlit(HOST_PATTERN),
                           qlit(c["schema"]))):
        for p in priv.split(","):
            if p:
                eff.add(("col", t, col, p.lower()))
    for rn, priv in db.rows(
            "SELECT Routine_name,Proc_priv FROM mysql.procs_priv "
            "WHERE User=%s AND Host=%s AND Db=%s"
            % (qlit(user), qlit(HOST_PATTERN), qlit(c["schema"]))):
        for p in priv.split(","):
            if p:
                eff.add(("proc", rn, "", p.lower()))
    # Grant di luar skema/host = ekstra berbahaya.
    for dbname, t in db.rows(
            "SELECT Db,Table_name FROM mysql.tables_priv WHERE "
            "User=%s AND (Host<>%s OR Db<>%s)"
            % (qlit(user), qlit(HOST_PATTERN), qlit(c["schema"]))):
        eff.add(("table", "%s.%s" % (dbname, t), "", "outside"))
    return eff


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
               "--ssl-ca=" + os.environ["A106_SSL_CA"],
               "--ssl-verify-server-cert"]
        if batch:
            cmd += ["-N", "-B"]
        p = subprocess.run(cmd, input=sql, capture_output=True,
                           text=True, env=env)
        if p.returncode != 0:
            raise Block("SQL gagal rc=%d: %s | stmt: %s" % (
                p.returncode, redact(p.stderr.strip())[:300],
                redact(sql.strip().splitlines()[0])[:160]
                if sql.strip() else ""))
        return p.stdout

    def rows(self, sql):
        out = self.run(sql)
        return [l.split("\t") for l in out.splitlines() if l != ""]

    def scalar(self, sql):
        r = self.rows(sql)
        return r[0][0] if r else None


def cfg_for(key):
    p = "A106_" + key.upper()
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
         "COLLATION_NAME,EXTRA,COLUMN_DEFAULT,"
         "GENERATION_EXPRESSION FROM information_schema.COLUMNS "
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
        ("checkconstraints",
         "SELECT CONSTRAINT_NAME,TABLE_NAME,CHECK_CLAUSE FROM "
         "information_schema.CHECK_CONSTRAINTS WHERE "
         "CONSTRAINT_SCHEMA=%s ORDER BY 1,2" % qlit(schema)),
        ("refconstraints",
         "SELECT CONSTRAINT_NAME,TABLE_NAME,REFERENCED_TABLE_NAME,"
         "UPDATE_RULE,DELETE_RULE FROM "
         "information_schema.REFERENTIAL_CONSTRAINTS WHERE "
         "CONSTRAINT_SCHEMA=%s ORDER BY 1,2" % qlit(schema)),
        ("triggers",
         "SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,"
         "EVENT_OBJECT_TABLE,DEFINER,ACTION_STATEMENT FROM "
         "information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=%s "
         "ORDER BY 1" % qlit(schema)),
        ("routines",
         "SELECT ROUTINE_NAME,ROUTINE_TYPE,DEFINER,SECURITY_TYPE,"
         "ROUTINE_DEFINITION FROM "
         "information_schema.ROUTINES WHERE ROUTINE_SCHEMA=%s "
         "ORDER BY 1" % qlit(schema)),
        ("views",
         "SELECT TABLE_NAME,DEFINER,SECURITY_TYPE,"
         "VIEW_DEFINITION FROM information_schema.VIEWS "
         "WHERE TABLE_SCHEMA=%s ORDER BY 1" % qlit(schema)),
    ]
    counts = {}
    for label, sql in queries:
        rows = db.rows(sql)
        counts[label] = len(rows)
        norm = []
        for r in rows:
            cells = ["" if x is None else x for x in r]
            # literal: definisi/body apa adanya, tanpa normalisasi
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
    if not os.environ.get("A106_SSL_CA"):
        raise Block("A106_SSL_CA wajib (TLS verify server cert)")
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
    if any(state.values()) and not all(state.values()) \
            and expect_fingerprint:
        raise Block("target %s state existing parsial/campuran %s "
                    "(BLOCK sebelum mutasi; gunakan "
                    "--mode recover-park untuk containment)"
                    % (c["key"], state))
    if all(state.values()) and expect_fingerprint:
        # Existing: grant+lock persis diverifikasi SEBELUM
        # re-enable apa pun; ekstra/hilang/unknown = BLOCK,
        # tanpa reset password (item 3).
        exp = expected_grants(c["key"])
        for role, user in ACCOUNTS[c["key"]].items():
            eff = effective_grants(db, c, user)
            parked = set(exp[role])
            if role == "notify":
                parked -= {("table", v, "", "select")
                           for v in VIEWS[c["key"]]}
                parked.discard(("proc", PROC[c["key"]], "",
                                "execute"))
            if eff != exp[role] and eff != parked:
                raise Block(
                    "existing %s/%s grant tidak persis "
                    "ekstra=%s hilang=%s (BLOCK sebelum "
                    "unlock/mutasi)" % (c["key"], role,
                                        sorted(eff - exp[role]),
                                        sorted(exp[role] - eff)))
            locked = locked_state(db, user, HOST_PATTERN)
            want = role == "definer"
            if locked is not want:
                raise Block(
                    "existing %s/%s account_locked=%r mau %r "
                    "eksplisit (BLOCK, tidak di-re-enable)"
                    % (c["key"], role, locked, want))
            ssl = db.scalar(
                "SELECT ssl_type FROM mysql.user WHERE User=%s "
                "AND Host=%s" % (qlit(user), qlit(HOST_PATTERN)))
            if not ssl:
                raise Block("existing %s/%s tanpa REQUIRE SSL "
                            "(BLOCK)" % (c["key"], role))
        print(" preflight %s existing-exact: grant+lock+SSL "
              "persis 6 principal, tanpa reset password"
              % c["key"])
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
        # Existing-exact sudah diverifikasi preflight: jangan
        # reset password / re-lock membabi buta.
        print("  definer %s existing-exact: tanpa reset "
              "password" % who)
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
        # State tidak-terkunci dibuat EKSPLISIT agar checker
        # bisa fail-closed pada unknown.
        db.run("ALTER USER %s ACCOUNT UNLOCK" % who)
    else:
        print("  principal %s existing-exact: tanpa reset "
              "password/unlock" % who)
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
    stmts = [("REVOKE SELECT ON %s.%s FROM %s"
              % (qident(c["schema"]), qident(v), who))
             for v in VIEWS[c["key"]]]
    stmts.append("REVOKE EXECUTE ON PROCEDURE %s.%s FROM %s"
                 % (qident(c["schema"]), qident(PROC[c["key"]]),
                    who))
    for sql in stmts:
        try:
            db.run(sql)
        except Block as e:
            msg = str(e)
            # Hanya "tidak ada grant untuk dicabut" yang boleh
            # ditoleransi; error lain = gagal park, jangan
            # cetak sukses (item 3).
            if "1141" in msg or "1147" in msg or \
                    "no such grant" in msg.lower() or \
                    "nonexistent grant" in msg.lower():
                print("  park %s: grant sudah absen (%s)"
                      % (c["key"], sql.split(" ON ")[1][:60]))
                continue
            raise
    # Verifikasi state efektif sesudah park.
    eff = effective_grants(db, c, user)
    left = [g for g in eff
            if (g[0] == "table" and g[1] in VIEWS[c["key"]])
            or (g[0] == "proc" and g[1] == PROC[c["key"]])]
    if left:
        raise Block("park %s gagal terverifikasi: sisa %s"
                    % (c["key"], left))
    print(" %s PARKED terverifikasi: SELECT view + EXECUTE "
          "prosedur notify absen efektif, definisi + grant "
          "restricted dipertahankan" % c["key"])


def recover_park(db, c):
    """Containment dari state parsial/interupsi: kunci semua
    principal kandidat yang ada + park notify, terverifikasi.
    Tidak butuh fingerprint cocok (partial fingerprint tidak
    boleh menghalangi containment)."""
    for role, user in ACCOUNTS[c["key"]].items():
        hosts = [r[0] for r in db.rows(
            "SELECT Host FROM mysql.user WHERE User=%s "
            "AND is_role='N'" % qlit(user))]
        for h in hosts:
            db.run("ALTER USER %s@%s ACCOUNT LOCK"
                   % (qlit(user), qlit(h)))
            if locked_state(db, user, h) is not True:
                raise Block("recover-park %s/%s@%s tidak "
                            "terkunci terverifikasi"
                            % (c["key"], user, h))
            print("  recover-park %s %s@%s ACCOUNT LOCK "
                  "terverifikasi" % (c["key"], user, h))
    hosts = [r[0] for r in db.rows(
        "SELECT Host FROM mysql.user WHERE User=%s AND is_role='N'"
        % qlit(ACCOUNTS[c["key"]]["notify"]))]
    if HOST_PATTERN in hosts:
        park(db, c)
    print(" %s RECOVER-PARKED terverifikasi (eksternal hold "
          "tetap wajib operator)" % c["key"])

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--mode",
                    choices=["provision", "park", "recover-park",
                             "print-fingerprint",
                             "print-rendered-pin"],
                    default="provision")
    ap.add_argument("--candidate-dir", required=True,
                    help="berisi principal-delta.sql A102")
    ap.add_argument("--gate-held", action="store_true")
    args = ap.parse_args()
    if args.mode in ("provision", "park",
                     "recover-park") and not args.gate_held:
        print("BLOCK: --gate-held wajib (traffic ditahan "
              "operator; release OFF/route hold)")
        return 2
    try:
        # Pin kandidat DI DALAM entrypoint sebelum koneksi/
        # mutasi apa pun (direct invocation tidak bisa bypass).
        verify_candidate(args.candidate_dir)
        if args.mode == "print-rendered-pin":
            for key in ("wg", "v2"):
                c = cfg_for(key)
                rendered = delta_sql(args.candidate_dir, c)
                print("RENDERED %s %s" % (key, hashlib.sha256(
                    rendered.encode()).hexdigest()))
            return 0
        # Preflight KEDUA billing sebelum mutasi pertama.
        prepared = {}
        for key in ("wg", "v2"):
            c = cfg_for(key)
            db = DB(c)
            if args.mode in ("recover-park", "park"):
                # Containment/park: identitas target tetap
                # dicek; fingerprint/state tidak menghalangi
                # (park mengubah grant notify by design).
                fp, state = preflight(
                    db, c, expect_fingerprint=False)
            else:
                fp, state = preflight(
                    db, c,
                    expect_fingerprint=args.mode
                    != "print-fingerprint")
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
            if args.mode == "recover-park":
                recover_park(db, c)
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
            rendered = delta_sql(args.candidate_dir, c)
            rdigest = hashlib.sha256(
                rendered.encode()).hexdigest()
            if rdigest != PIN_RENDERED_DELTA[key]:
                raise Block(
                    "delta ter-render %s %s != pin %s (BLOCK "
                    "sebelum delta; principal tetap terkunci/"
                    "gate-held)" % (key, rdigest,
                                    PIN_RENDERED_DELTA[key]))
            print("  delta ter-render %s terpin %s"
                  % (key, rdigest))
            db.run(rendered, batch=False)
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
