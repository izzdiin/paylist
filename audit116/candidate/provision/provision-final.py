#!/usr/bin/env python3
# Audit108 jalur C: koreksi sempit re-audit audit107
# 7878066769 butir 4 saja, basis provision-a107.py utuh
# selain: (a) activate_both mencatat attempted SEBELUM
# unlock, mewajibkan --external-hold-confirmed bersama
# --activate, dan pada failure/unknown/interruption
# menjalankan recover-park kedua target reachable
# (termasuk attempted + previously active-exact, bukan
# hanya yang sempat ter-unlock pada run ini) dengan
# laporan partial/unknown jujur; (b) recover_park/park
# tetap mencoba lock/park/drain sisanya bila satu
# langkah gagal, memverifikasi lock+sesi di akhir, dan
# tidak pernah unlock. Produksi tidak dimutasi oleh
# berkas ini sendiri; pin/env namespace A106 warisan
# a107 dipertahankan (re-pin staging di bawah GO owner).
# Audit107 entrypoint safety closure (staging-readiness, iso).
# Basis provision-a106.py (pin kandidat/fingerprint/rendered,
# grant restricted, definer terkunci). Menjawab re-audit
# audit106 7877197216 butir entrypoint safety:
#  1. Kedua delta ter-render dihitung + diverifikasi pin-nya
#     SEBELUM mutasi pertama (a106: render/check sesudah
#     CREATE/UNLOCK/GRANT target pertama).
#  2. Akun kandidat BARU dibuat ACCOUNT LOCK (semua role,
#     bukan hanya definer) dan tetap terkunci sampai KEDUA
#     target lolos postcondition exact + gate-held terbukti.
#  3. Aktivasi hanya cutover terencana: default provision
#     berakhir CONTROL_STATE=locked-held; unlock non-definer
#     hanya dengan --activate + --gate-held eksplisit.
#  4. Existing exact = grant efektif + lock eksplisit + SSL
#     + tanpa grant global/db/role, diverifikasi sebelum
#     mutasi; rerun exact = nol reset password/lock/grant.
#  5. recover-park independen per billing reachable:
#     identity-pinned, TANPA verifikasi berkas kandidat,
#     TANPA preflight target lain; emergency lock + park
#     notify + drain sesi lama + verifikasi denial efektif;
#     tidak pernah unlock; hasil parsial eksplisit (rc=3).
# Bukan generic migrator: state yang tidak dikenal/parsial
# di luar fresh|locked-exact|active-exact|parked-* = BLOCK
# sebelum mutasi (containment via recover-park).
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
# Kredensial hanya via environment, tidak pernah dicetak
# (namespace env/pin A106 dipertahankan dari basis; re-pin
# staging di bawah GO owner mengganti nilai pin, bukan env):
#   A106_<WG|V2>_HOST/_PORT/_SCHEMA/_ADMIN_USER/_ADMIN_PW
#   A106_<WG|V2>_<NOTIFY|WRITER|RO|WORKER|WEB|DEFINER>_PW
#     (hanya provision; park/recover-park tidak butuh PW
#     kandidat agar containment tidak terhalang custody)
#   A106_SSL_CA (wajib, bundle CA kedua billing iso)
import argparse, hashlib, json, os, re, subprocess, sys, time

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
            # Audit114-B/115-B recorder myBCA catat.php strict
            # INSERT: append-only, SELECT config kolom query
            # + INSERT 8 kolom. Tanpa SELECT/UPDATE/DELETE
            # catat_uang, tanpa tulis config, nol settlement.
            # Kopling kode dulu baru grant; rollback cabut
            # grant dulu (recorder-grant-rollback.sql).
            ("SELECT", "catat_config", "id,secret_hash"),
            ("INSERT", "catat_uang",
             "device,source_pkg,direction,amount,"
             "raw_title,raw_text,notif_time,dedupe_key"),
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
    for dbname, t in db.rows(
            "SELECT Db,Table_name FROM mysql.columns_priv WHERE "
            "User=%s AND (Host<>%s OR Db<>%s)"
            % (qlit(user), qlit(HOST_PATTERN), qlit(c["schema"]))):
        eff.add(("col", "%s.%s" % (dbname, t), "", "outside"))
    for dbname, rn in db.rows(
            "SELECT Db,Routine_name FROM mysql.procs_priv WHERE "
            "User=%s AND (Host<>%s OR Db<>%s)"
            % (qlit(user), qlit(HOST_PATTERN), qlit(c["schema"]))):
        eff.add(("proc", "%s.%s" % (dbname, rn), "", "outside"))
    return eff


# Kunci JSON mysql.global_priv yang sah untuk akun kandidat
# tanpa privilege global (bentuk terukur harness a107 run1
# MariaDB 11.8.9: access/plugin/authentication_string/
# ssl_*/x509_*/version_id/password_last_changed/
# account_locked). Privilege global dikodekan bitmask
# "access": wajib 0 persis. Kunci lain = ekstra,
# fail-closed. Nilai authentication_string tidak dibaca/
# dicetak selain keberadaannya sebagai kunci.
GLOBAL_PRIV_OK_KEYS = {"access", "version", "version_id",
                       "password_last_changed",
                       "account_locked", "plugin",
                       "authentication_string", "ssl_type",
                       "ssl_cipher", "x509_issuer",
                       "x509_subject"}


def extra_privileges(db, c, user):
    """Privilege di luar model restricted: grant level-db,
    mapping role, privilege global. Daftar string; kosong =
    bersih. Grant tabel/kolom/proc di luar skema sudah
    ditangkap effective_grants sebagai 'outside'."""
    extra = []
    for host, dbname in db.rows(
            "SELECT Host,Db FROM mysql.db WHERE User=%s"
            % qlit(user)):
        extra.append("db-grant %s@%s on %s" % (user, host,
                                               dbname))
    for role, admin in db.rows(
            "SELECT Role,Admin_option FROM "
            "mysql.roles_mapping WHERE User=%s AND Host=%s"
            % (qlit(user), qlit(HOST_PATTERN))):
        extra.append("role-mapping %s admin=%s" % (role, admin))
    priv = db.scalar(
        "SELECT Priv FROM mysql.global_priv WHERE User=%s "
        "AND Host=%s" % (qlit(user), qlit(HOST_PATTERN)))
    if priv is None:
        extra.append("global_priv absen (lock unknown)")
    else:
        try:
            obj = json.loads(priv)
        except ValueError:
            obj = {"<unparseable>": None}
        for k in sorted(set(obj.keys()) - GLOBAL_PRIV_OK_KEYS):
            extra.append("global_priv kunci tak dikenal %s" % k)
        if obj.get("access") != 0:
            extra.append("global_priv access=%r mau 0 "
                         "(privilege global)" % obj.get("access"))
        if "plugin" in obj and \
                obj.get("plugin") != "mysql_native_password":
            extra.append("global_priv plugin=%r mau "
                         "mysql_native_password"
                         % obj.get("plugin"))
        for k in ("ssl_cipher", "x509_issuer", "x509_subject"):
            if obj.get(k):
                extra.append("global_priv %s terisi tak "
                             "terencana" % k)
    return extra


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
               "--connect-timeout=10",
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


def cfg_for(key, need_pw=True):
    """need_pw=False (park/recover-park/print): containment
    tidak boleh terhalang custody PW kandidat."""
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
                pw={role: env(role.upper() + "_PW",
                              required=need_pw)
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


def identity_check(db, c):
    """Pin identitas target saja (versi/server_id/hostname/
    skema/TLS). Dipakai provision DAN containment: recover-
    park tetap identity-pinned walau tanpa kandidat/target
    lain. Salah identitas = jangan sentuh target itu."""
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
    print(" identity %s versi=%s server_id=%s host=%s skema=%s "
          "charset/collation=%s/%s tls=%s"
          % (c["key"], ver, sid, host, c["schema"], sch[0][0],
             sch[0][1], cipher))
    return dict(version=ver, server_id=sid, hostname=host,
                cipher=cipher)


def parked_expected(key):
    """Grant expected varian parked: notify tanpa SELECT view
    + EXECUTE prosedur (containment a106), role lain exact."""
    exp = expected_grants(key)
    exp["notify"] = set(exp["notify"]) - {
        ("table", v, "", "select") for v in VIEWS[key]}
    exp["notify"].discard(("proc", PROC[key], "", "execute"))
    return exp


def classify_target(db, c):
    """Klasifikasi state existing SEBELUM mutasi. State sah:
    fresh | locked-exact | locked-parked | active-exact |
    active-parked. Selain itu (drift fingerprint, parsial,
    grant ekstra/hilang, lock unknown/campuran, SSL bukan
    REQUIRE SSL persis, privilege global/db/role) = Block
    fail-closed, nol mutasi, tanpa reset apa pun.
    Exact tidak membuktikan custody password existing:
    password tidak pernah direset/dibaca di sini."""
    fp, counts = fingerprint(db, c["schema"])
    pins = PIN_FINGERPRINT[c["key"]]
    fp_state = [k for k, v in pins.items() if v == fp]
    print(" classify %s fingerprint=%s counts=%s"
          % (c["key"], fp, counts))
    if not fp_state:
        raise Block(
            "target %s fingerprint skema/constraint/trigger "
            "drift: %s != expected terpaku %s (BLOCK sebelum "
            "mutasi apa pun)" % (c["key"], fp, pins))
    fp_state = fp_state[0]
    present = {}
    for role, user in ACCOUNTS[c["key"]].items():
        hosts = [r[0] for r in db.rows(
            "SELECT Host FROM mysql.user WHERE User=%s "
            "AND is_role='N'" % qlit(user))]
        if hosts and hosts != [HOST_PATTERN]:
            raise Block("akun %s host terdaftar %s != allowlist "
                        "persis [%s] (BLOCK sebelum mutasi)"
                        % (user, hosts, HOST_PATTERN))
        present[role] = bool(hosts)
    if not any(present.values()):
        if fp_state != "fresh":
            raise Block("target %s nol akun kandidat tetapi "
                        "fingerprint=%s (state tak dikenal, "
                        "BLOCK)" % (c["key"], fp_state))
        print(" classify %s state=fresh" % c["key"])
        return dict(state="fresh", fingerprint=fp,
                    fp_state=fp_state)
    if not all(present.values()):
        raise Block("target %s state existing parsial %s "
                    "(BLOCK sebelum mutasi; containment via "
                    "--mode recover-park, bukan auto-resume)"
                    % (c["key"], present))
    if fp_state != "provisioned":
        raise Block("target %s akun kandidat ada tetapi "
                    "fingerprint=%s (state tak dikenal, BLOCK)"
                    % (c["key"], fp_state))
    exp = expected_grants(c["key"])
    parked = parked_expected(c["key"])
    problems = []
    variant = "exact"
    locks = {}
    for role, user in ACCOUNTS[c["key"]].items():
        eff = effective_grants(db, c, user)
        if role == "notify" and eff == parked[role]:
            variant = "parked"
        elif eff != exp[role]:
            problems.append(
                "%s grant tidak persis ekstra=%s hilang=%s"
                % (role, sorted(eff - exp[role]),
                   sorted(exp[role] - eff)))
        for x in extra_privileges(db, c, user):
            problems.append("%s %s" % (role, x))
        ssl = db.scalar(
            "SELECT ssl_type FROM mysql.user WHERE User=%s "
            "AND Host=%s" % (qlit(user), qlit(HOST_PATTERN)))
        if ssl != "ANY":
            problems.append("%s ssl_type=%r mau 'ANY' "
                            "(REQUIRE SSL persis)" % (role, ssl))
        locks[role] = locked_state(db, user, HOST_PATTERN)
        if not isinstance(locks[role], bool):
            problems.append("%s account_locked=%r unknown "
                            "(fail-closed)" % (role, locks[role]))
    if problems:
        raise Block("existing %s tidak exact: %s (BLOCK "
                    "sebelum unlock/mutasi, tanpa reset)"
                    % (c["key"], "; ".join(problems)))
    if all(locks.values()):
        lock_state = "locked"
    elif locks["definer"] is True and all(
            locks[r] is False for r in locks if r != "definer"):
        lock_state = "active"
    else:
        raise Block("existing %s pola lock campuran %s (BLOCK "
                    "sebelum mutasi; containment via "
                    "recover-park)" % (c["key"], locks))
    state = "%s-%s" % (lock_state, variant)
    print(" classify %s state=%s grant+lock+SSL exact "
          "6 principal, tanpa reset password"
          % (c["key"], state))
    return dict(state=state, fingerprint=fp, fp_state=fp_state,
                locks=locks)


def verify_exact(db, c, want_state):
    """Postcondition exact: klasifikasi ulang penuh dan
    wajib state persis yang diminta."""
    info = classify_target(db, c)
    if info["state"] != want_state:
        raise Block("postcondition %s state=%s mau %s "
                    "(fail-closed, tetap terkunci/held)"
                    % (c["key"], info["state"], want_state))
    print(" postcondition %s exact state=%s terverifikasi"
          % (c["key"], want_state))
    return info


def preflight(db, c):
    ident = identity_check(db, c)
    info = classify_target(db, c)
    info["identity"] = ident
    return info


def create_locked_principal(db, c, role):
    """Akun kandidat BARU (semua role) dibuat REQUIRE SSL
    ACCOUNT LOCK: tidak ada jendela login sebelum kedua
    target lolos postcondition + cutover terencana.
    Existing exact: tanpa reset password/lock/SSL."""
    user = ACCOUNTS[c["key"]][role]
    who = "%s@%s" % (qlit(user), qlit(HOST_PATTERN))
    exists = db.rows("SELECT Host FROM mysql.user WHERE User=%s "
                     "AND is_role='N'" % qlit(user))
    if not exists:
        db.run("CREATE USER %s IDENTIFIED BY %s REQUIRE SSL "
               "ACCOUNT LOCK" % (who, qlit(c["pw"][role])))
        print("  principal %s %s dibuat REQUIRE SSL ACCOUNT "
              "LOCK (sebelum grant apa pun)" % (role, who))
    else:
        print("  principal %s %s existing: tanpa reset "
              "password/lock" % (role, who))
    locked = locked_state(db, user, HOST_PATTERN)
    if locked is not True:
        raise Block("principal %s %s account_locked=%r bukan "
                    "True eksplisit (fail-closed, held)"
                    % (role, who, locked))
    ssl = db.scalar("SELECT ssl_type FROM mysql.user WHERE "
                    "User=%s AND Host=%s"
                    % (qlit(user), qlit(HOST_PATTERN)))
    if ssl != "ANY":
        raise Block("principal %s %s ssl_type=%r mau 'ANY' "
                    "(fail-closed)" % (role, who, ssl))
    print("  principal %s %s account_locked=True ssl=ANY "
          "terverifikasi" % (role, who))


def set_account_lock(db, c, role, locked):
    user = ACCOUNTS[c["key"]][role]
    who = "%s@%s" % (qlit(user), qlit(HOST_PATTERN))
    db.run("ALTER USER %s ACCOUNT %s"
           % (who, "LOCK" if locked else "UNLOCK"))
    got = locked_state(db, user, HOST_PATTERN)
    if got is not locked:
        raise Block("set lock %s %s account_locked=%r mau %r "
                    "(fail-closed)" % (c["key"], role, got,
                                       locked))
    print("  %s %s account_locked=%s terverifikasi"
          % (c["key"], role, locked))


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
    """Cabut SELECT view + EXECUTE prosedur notify saja,
    terverifikasi efektif. Tidak mengunci akun lain dan
    tidak membuka kunci apa pun. Notify absen = parked
    secara vakum, dilaporkan eksplisit. A108: satu REVOKE
    gagal tidak menghentikan REVOKE sisanya; semua error
    dikumpulkan dan dilaporkan partial/unknown."""
    user = ACCOUNTS[c["key"]]["notify"]
    who = "%s@%s" % (qlit(user), qlit(HOST_PATTERN))
    hosts = [r[0] for r in db.rows(
        "SELECT Host FROM mysql.user WHERE User=%s "
        "AND is_role='N'" % qlit(user))]
    if HOST_PATTERN not in hosts:
        print(" %s PARKED-ABSENT: notify %s tidak ada, nol "
              "grant view/proc untuk dicabut" % (c["key"], who))
        return "parked-absent"
    stmts = [("REVOKE SELECT ON %s.%s FROM %s"
              % (qident(c["schema"]), qident(v), who))
             for v in VIEWS[c["key"]]]
    stmts.append("REVOKE EXECUTE ON PROCEDURE %s.%s FROM %s"
                 % (qident(c["schema"]), qident(PROC[c["key"]]),
                    who))
    errors = []
    for sql in stmts:
        try:
            db.run(sql)
        except BaseException as e:
            msg = str(e)
            # Hanya "tidak ada grant untuk dicabut" yang boleh
            # ditoleransi; error lain dicatat, REVOKE sisanya
            # tetap dicoba (a108), hasil akhir partial/unknown.
            if isinstance(e, Block) and (
                    "1141" in msg or "1147" in msg or
                    "no such grant" in msg.lower() or
                    "nonexistent grant" in msg.lower()):
                print("  park %s: grant sudah absen (%s)"
                      % (c["key"], sql.split(" ON ")[1][:60]))
                continue
            errors.append("REVOKE gagal/unknown [%s]: %s: %s"
                          % (sql.split(" ON ")[1][:60]
                             if " ON " in sql else sql[:60],
                             type(e).__name__, e))
    try:
        eff = effective_grants(db, c, user)
        left = [g for g in eff
                if (g[0] == "table" and g[1] in VIEWS[c["key"]])
                or (g[0] == "proc" and g[1] == PROC[c["key"]])]
        if left:
            errors.append("sisa grant view/proc efektif %s"
                          % (left,))
    except BaseException as e:
        errors.append("verifikasi grant efektif unknown: "
                      "%s: %s" % (type(e).__name__, e))
    if errors:
        raise Block("park %s PARTIAL/UNKNOWN (REVOKE sisanya "
                    "sudah dicoba, tidak ada unlock): %s"
                    % (c["key"], "; ".join(errors)))
    print(" %s PARKED terverifikasi: SELECT view + EXECUTE "
          "prosedur notify absen efektif" % c["key"])
    return "parked"


def candidate_sessions(db, c):
    users = ",".join(qlit(u) for u in ACCOUNTS[c["key"]].values())
    return db.rows(
        "SELECT ID,USER,HOST,COMMAND FROM "
        "information_schema.PROCESSLIST WHERE USER IN (%s)"
        % users)


def recover_park(db, c):
    """Emergency stop per billing reachable, identity-pinned
    (pemanggil sudah identity_check/preflight). Tanpa
    verifikasi berkas kandidat, tanpa target lain, tanpa
    fingerprint: paket rusak / billing lain mati tidak
    boleh menghalangi containment target ini. Kunci SEMUA
    akun kandidat yang ada (semua host terdaftar untuk
    username persis itu), park notify, drain sesi lama
    kandidat, verifikasi denial efektif (locked eksplisit
    + nol sesi kandidat). TIDAK PERNAH unlock, termasuk
    saat verifikasi gagal.

    A108 (butir 4): kegagalan/unknown pada satu akun,
    park, atau sesi TIDAK menghentikan upaya aman
    sisanya. Enumerasi/lock semua principal lain, park,
    drain, dan verifikasi akhir lock+sesi tetap dicoba;
    semua error dikumpulkan. "contained" hanya bila
    setiap principal terdaftar terverifikasi terkunci,
    park terverifikasi, dan sesi kandidat terverifikasi
    nol; selain itu Block PARTIAL/UNKNOWN yang jujur
    (target tidak diklaim held)."""
    errors = []
    locked_accounts = []
    for role, user in ACCOUNTS[c["key"]].items():
        try:
            hosts = [r[0] for r in db.rows(
                "SELECT Host FROM mysql.user WHERE User=%s "
                "AND is_role='N'" % qlit(user))]
        except BaseException as e:
            errors.append("%s %s enumerasi host unknown: "
                          "%s: %s" % (role, user,
                                      type(e).__name__, e))
            continue
        for h in hosts:
            try:
                db.run("ALTER USER %s@%s ACCOUNT LOCK"
                       % (qlit(user), qlit(h)))
                if locked_state(db, user, h) is not True:
                    errors.append(
                        "%s %s@%s tidak terkunci "
                        "terverifikasi sesudah ACCOUNT LOCK"
                        % (role, user, h))
                    continue
                locked_accounts.append("%s@%s" % (user, h))
                print("  recover-park %s %s@%s ACCOUNT LOCK "
                      "terverifikasi" % (c["key"], user, h))
            except BaseException as e:
                errors.append("%s %s@%s lock/verifikasi "
                              "gagal-unknown: %s: %s"
                              % (role, user, h,
                                 type(e).__name__, e))
    # Park tetap dicoba walau lock sebagian gagal, dan
    # kegagalan park tidak lagi membatalkan drain (a107).
    try:
        park_result = park(db, c)
    except BaseException as e:
        park_result = "failed-unknown"
        errors.append("park notify gagal/unknown: %s: %s"
                      % (type(e).__name__, e))
    # Drain sesi lama tetap dicoba walau lock/park gagal:
    # ACCOUNT LOCK menolak login baru, sesi yang sudah
    # jalan harus dimatikan eksplisit. Satu KILL gagal
    # tidak menghentikan KILL sisanya.
    try:
        sessions = candidate_sessions(db, c)
    except BaseException as e:
        sessions = []
        errors.append("enumerasi sesi kandidat unknown: "
                      "%s: %s" % (type(e).__name__, e))
    for sess in sessions:
        try:
            sid, suser, shost = sess[0], sess[1], sess[2]
            db.run("KILL CONNECTION %s" % int(sid))
            print("  recover-park %s sesi kandidat lama "
                  "dimatikan id=%s user=%s host=%s"
                  % (c["key"], sid, suser, shost))
        except BaseException as e:
            errors.append("drain sesi %s gagal/unknown: "
                          "%s: %s" % (sess, type(e).__name__,
                                      e))
    sessions_left = None  # None = unknown, bukan nol
    for attempt in range(10):
        try:
            left = candidate_sessions(db, c)
        except BaseException as e:
            errors.append("verifikasi sesi kandidat unknown: "
                          "%s: %s" % (type(e).__name__, e))
            sessions_left = None
            break
        sessions_left = left
        if not left:
            break
        if attempt < 9:
            time.sleep(0.5)
    if sessions_left:
        errors.append("sesi kandidat belum terdrain %s"
                      % (sessions_left,))
    # Verifikasi denial efektif sesudah drain, semua
    # principal tetap dicek walau sebagian sudah error.
    for role, user in ACCOUNTS[c["key"]].items():
        try:
            hosts = [r[0] for r in db.rows(
                "SELECT Host FROM mysql.user WHERE User=%s "
                "AND is_role='N'" % qlit(user))]
        except BaseException as e:
            errors.append("%s %s verifikasi akhir enumerasi "
                          "host unknown: %s: %s"
                          % (role, user, type(e).__name__, e))
            continue
        for h in hosts:
            try:
                if locked_state(db, user, h) is not True:
                    errors.append(
                        "%s %s@%s denial tidak efektif "
                        "(account_locked bukan True eksplisit)"
                        % (role, user, h))
            except BaseException as e:
                errors.append("%s %s@%s verifikasi akhir lock "
                              "unknown: %s: %s"
                              % (role, user, h,
                                 type(e).__name__, e))
    if errors:
        raise Block(
            "recover-park %s PARTIAL/UNKNOWN: %s | "
            "terkunci terverifikasi=%s park=%s "
            "sesi_kandidat=%s; tidak ada unlock, target "
            "TIDAK diklaim held, external hold operator "
            "wajib tetap sampai recover-park terverifikasi"
            % (c["key"], "; ".join(errors),
               locked_accounts or "[]",
               park_result,
               "unknown" if sessions_left is None
               else len(sessions_left)))
    print(" %s RECOVER-PARKED terverifikasi: akun "
          "terkunci=%s park=%s sesi kandidat=0 denial "
          "efektif; external hold operator tetap wajib "
          "sampai GO terpisah"
          % (c["key"], locked_accounts or "[] (absen)",
             park_result))
    return "contained"

def render_and_verify_both(cand_dir, cfgs):
    """Hitung + verifikasi pin KEDUA delta ter-render
    sebelum koneksi/mutasi DB apa pun. Mismatch satu saja
    = Block dengan nol mutasi di kedua target."""
    rendered = {}
    for key in ("wg", "v2"):
        sql = delta_sql(cand_dir, cfgs[key])
        digest = hashlib.sha256(sql.encode()).hexdigest()
        if digest != PIN_RENDERED_DELTA[key]:
            raise Block(
                "delta ter-render %s %s != pin %s (BLOCK "
                "sebelum mutasi pertama, nol akun dibuat)"
                % (key, digest, PIN_RENDERED_DELTA[key]))
        rendered[key] = sql
        print(" rendered %s terpin %s terverifikasi sebelum "
              "mutasi" % (key, digest))
    return rendered


def provision_target_locked(db, c, rendered_sql, state):
    """Bawa satu target ke locked-exact. Fresh: buat semua
    akun terkunci, grant, delta pra-render. Locked-exact:
    nol mutasi (tanpa reset/re-grant). Parked (hanya jalur
    --activate): kunci dulu, delta ulang, verifikasi."""
    if state == "locked-exact":
        print("== %s locked-exact existing: nol mutasi, "
              "tanpa reset ==" % c["key"])
        verify_exact(db, c, "locked-exact")
        return
    print("== %s skema=%s state=%s -> locked-exact =="
          % (c["key"], c["schema"], state))
    if state in ("locked-parked", "active-parked"):
        for role in ACCOUNTS[c["key"]]:
            set_account_lock(db, c, role, True)
        db.run(rendered_sql, batch=False)
        verify_exact(db, c, "locked-exact")
        return
    # fresh
    create_locked_principal(db, c, "definer")
    for role in ("notify", "writer", "ro", "worker", "web"):
        create_locked_principal(db, c, role)
    apply_grants(db, c)
    db.run(rendered_sql, batch=False)
    print("  delta principal A102 terpasang %s (semua akun "
          "tetap terkunci)" % c["key"])
    verify_exact(db, c, "locked-exact")


def activate_both(prepared, external_hold_confirmed=False):
    """Cutover terencana: unlock non-definer kedua target
    hanya sesudah keduanya locked-exact/active-exact +
    gate-held + external hold operator terkonfirmasi.

    A108 (butir 4): attempted dicatat SEBELUM
    set_account_lock(...False), sehingga unlock yang
    terpasang tetapi verifikasi/baca sesudahnya gagal
    tidak hilang dari cakupan pemulihan. Pada failure,
    unknown (exception apa pun), atau interruption
    (KeyboardInterrupt dsb.): external hold wajib tetap
    (tidak dilift oleh jalur ini) dan recover-park
    independen dijalankan pada KEDUA target reachable,
    semua principal-nya, termasuk attempted dan target
    previously active-exact yang semula dilewati aktivasi
    (a107 hanya mengunci ulang yang sempat ter-unlock
    pada run itu lalu mengklaim kedua target held).
    recover_park memverifikasi lock+sesi; hasil hanya
    disebut terverifikasi bila kedua target contained,
    selain itu PARTIAL/UNKNOWN eksplisit dan tidak ada
    klaim kedua target held. Tidak pernah unlock pada
    jalur pemulihan."""
    if not external_hold_confirmed:
        raise Block("aktivasi ditolak sebelum unlock apa "
                    "pun: --external-hold-confirmed wajib "
                    "bersama --activate (external hold "
                    "operator harus sudah ditegakkan "
                    "sebelum risiko aktivasi)")
    attempted = []
    previously_active = [
        key for key in ("wg", "v2")
        if (prepared.get(key) or (None, None, {}))[2]
        .get("state") == "active-exact"]
    try:
        for key in ("wg", "v2"):
            c, db, _info = prepared[key]
            if _info["state"] == "active-exact":
                continue
            for role in ("notify", "writer", "ro", "worker",
                         "web"):
                # Catat SEBELUM unlock: bila ALTER terpasang
                # lalu verifikasi locked_state gagal/hilang,
                # role ini tetap masuk cakupan recover-park.
                attempted.append((key, role))
                set_account_lock(db, c, role, False)
        for key in ("wg", "v2"):
            c, db, _info = prepared[key]
            verify_exact(db, c, "active-exact")
    except BaseException as e:
        print("ACTIVATION-FAILED/UNKNOWN/INTERRUPTED: "
              "%s: %s; attempted=%s previously_active=%s; "
              "external hold WAJIB tetap ditegakkan "
              "operator (jalur ini tidak melift-nya); "
              "recover-park semua principal kedua target "
              "reachable, termasuk attempted/previously "
              "active"
              % (type(e).__name__, e, attempted,
                 previously_active))
        outcomes = {}
        for key in ("wg", "v2"):
            try:
                c, db, _info = prepared[key]
                outcomes[key] = recover_park(db, c)
            except BaseException as e2:
                outcomes[key] = ("FAILED-UNKNOWN: %s: %s"
                                 % (type(e2).__name__, e2))
                print(" recover-park %s %s (tidak ada "
                      "unlock; target lain tetap dicoba; "
                      "external hold tetap wajib)"
                      % (key, outcomes[key]))
        if all(outcomes.get(k) == "contained"
               for k in ("wg", "v2")):
            raise Block(
                "aktivasi gagal/unknown/interrupted, "
                "external hold wajib tetap, recover-park "
                "kedua target terverifikasi (semua "
                "principal reachable terkunci, notify "
                "parked, sesi kandidat=0); attempted=%s "
                "previously_active=%s; jangan lift "
                "external hold/release tanpa GO "
                "terpisah: %s: %s"
                % (attempted, previously_active,
                   type(e).__name__, e)) from e
        raise Block(
            "aktivasi gagal/unknown/interrupted DAN "
            "recover-park PARTIAL/UNKNOWN outcomes=%s; "
            "attempted=%s previously_active=%s; external "
            "hold WAJIB tetap/ditegakkan operator; TIDAK "
            "diklaim kedua target held, target "
            "gagal/unknown anggap mungkin aktif sampai "
            "recover-park independen per target "
            "reachable terverifikasi lock+sesi: %s: %s"
            % (outcomes, attempted, previously_active,
               type(e).__name__, e)) from e

def run_provision(args):
    if not args.candidate_dir:
        print("BLOCK: --candidate-dir wajib untuk provision")
        return 2
    if args.target != "both":
        print("BLOCK: provision wajib kedua target "
              "(--target hanya park/recover-park)")
        return 2
    if not args.gate_held:
        print("BLOCK: --gate-held wajib (traffic ditahan "
              "operator; release OFF/route hold)")
        return 2
    if args.activate and not args.external_hold_confirmed:
        # A108 butir 4: external hold ditegakkan SEBELUM
        # risiko aktivasi, bukan baru diminta sesudah
        # failure/unknown/interruption. Nol mutasi.
        print("BLOCK: --external-hold-confirmed wajib "
              "bersama --activate (external hold operator "
              "sebelum unlock apa pun; nol mutasi)")
        return 2
    print("CONTROL_STATE=%s gate_held=True "
          "external_hold_confirmed=%s"
          % ("activating" if args.activate else "locked-held",
             bool(args.external_hold_confirmed)))
    # 1. Pin kandidat + kedua rendered delta SEBELUM
    #    koneksi/mutasi DB apa pun.
    verify_candidate(args.candidate_dir)
    cfgs = {key: cfg_for(key) for key in ("wg", "v2")}
    rendered = render_and_verify_both(args.candidate_dir, cfgs)
    # 2. Identity + klasifikasi KEDUA target sebelum mutasi.
    prepared = {}
    for key in ("wg", "v2"):
        db = DB(cfgs[key])
        info = preflight(db, cfgs[key])
        prepared[key] = (cfgs[key], db, info)
    states = {k: prepared[k][2]["state"] for k in prepared}
    print(" states sebelum mutasi: %s activate=%s"
          % (states, args.activate))
    vals = set(states.values())
    if vals == {"active-exact"}:
        print("HASIL provision OK: kedua target active-exact "
              "existing, nol mutasi/reset "
              "CONTROL_STATE=active")
        return 0
    if vals <= {"fresh", "locked-exact"}:
        pass  # jalur normal ke locked-exact
    elif vals <= {"active-exact", "locked-exact"}:
        if not args.activate:
            raise Block("state aktivasi parsial %s tanpa "
                        "--activate (BLOCK nol mutasi; "
                        "cutover terencana --activate atau "
                        "containment recover-park)" % states)
    elif vals <= {"locked-parked", "active-parked",
                  "locked-exact", "active-exact"}:
        if not args.activate:
            raise Block("state parked %s tanpa --activate "
                        "(BLOCK nol mutasi, tetap held; "
                        "unpark hanya cutover terencana)"
                        % states)
    else:
        raise Block("kombinasi state tak sah %s (BLOCK nol "
                    "mutasi)" % states)
    # 3. Mutasi per target menuju locked-exact. Gagal di
    #    target kedua: target pertama TETAP terkunci/held.
    done = []
    try:
        for key in ("wg", "v2"):
            c, db, info = prepared[key]
            if info["state"] == "active-exact":
                verify_exact(db, c, "active-exact")
            else:
                provision_target_locked(db, c, rendered[key],
                                        info["state"])
                prepared[key] = (c, db,
                                 dict(info, state="locked-exact"))
            done.append(key)
    except Block as e:
        print("PROVISION-PARTIAL-HELD: selesai=%s gagal=%s; "
              "target selesai tetap terkunci, tidak ada "
              "unlock" % (done, e))
        for key in done:
            c, db, _info = prepared[key]
            try:
                now = classify_target(db, c)
                print(" held-check %s state=%s"
                      % (key, now["state"]))
            except Block as e2:
                print(" held-check %s tidak terklasifikasi: "
                      "%s (tetap jangan unlock)" % (key, e2))
        raise
    # 4. Kedua target exact + gate-held terbukti. Default
    #    berhenti terkunci; aktivasi hanya --activate.
    if not args.activate:
        print("HASIL provision OK CONTROL_STATE=locked-held "
              "(kedua target locked-exact, aktivasi hanya "
              "--activate cutover terencana; release OFF)")
        return 0
    activate_both(
        prepared,
        external_hold_confirmed=args.external_hold_confirmed)
    print("HASIL provision OK CONTROL_STATE=active "
          "(kedua target active-exact, definer tetap "
          "terkunci; release OFF sampai GO terpisah)")
    return 0


def run_containment(args):
    """park / recover-park independen per target terpilih.
    Tanpa verifikasi kandidat, tanpa preflight target lain,
    tanpa PW kandidat. Hasil per target eksplisit; rc=0
    semua terpilih beres, rc=3 parsial, rc=1 tidak ada
    yang beres."""
    if args.mode == "recover-park" \
            and not args.external_hold_confirmed:
        print("BLOCK: --external-hold-confirmed wajib "
              "(operator menegaskan external hold/route "
              "hold untuk tiap billing terpilih)")
        return 2
    if args.mode == "park" and not (
            args.external_hold_confirmed or args.gate_held):
        print("BLOCK: --external-hold-confirmed/--gate-held "
              "wajib untuk park")
        return 2
    keys = ("wg", "v2") if args.target == "both" \
        else (args.target,)
    outcomes = {}
    for key in keys:
        print("== containment %s target=%s external_hold="
              "operator-confirmed ==" % (args.mode, key))
        try:
            c = cfg_for(key, need_pw=False)
            db = DB(c)
            identity_check(db, c)
            if args.mode == "park":
                outcomes[key] = park(db, c)
            else:
                outcomes[key] = recover_park(db, c)
        except BaseException as e:
            # A108: gagal/unknown/interrupted per target
            # tidak menghentikan target lain dan tidak
            # diklaim held (a107: FAILED-HELD).
            outcomes[key] = ("FAILED-UNKNOWN: %s: %s"
                             % (type(e).__name__, e))
            print(" containment %s %s (tidak di-unlock; "
                  "external hold tetap wajib; target "
                  "lain tetap diproses)"
                  % (key, outcomes[key]))
    print("CONTAINMENT-OUTCOME %s" % outcomes)
    ok = [k for k, v in outcomes.items()
          if not v.startswith("FAILED")]
    if len(ok) == len(keys):
        print("HASIL %s OK semua target terpilih %s"
              % (args.mode, ok))
        return 0
    if ok:
        print("HASIL %s PARTIAL/UNKNOWN: beres=%s "
              "gagal-unknown=%s (yang beres terverifikasi "
              "held/terkunci; yang gagal TIDAK diklaim "
              "held, external hold tetap wajib)"
              % (args.mode, ok,
                 [k for k in keys if k not in ok]))
        return 3
    print("HASIL %s GAGAL/UNKNOWN: tidak ada target "
          "terpilih yang terverifikasi beres %s "
          "(external hold tetap wajib)"
          % (args.mode, outcomes))
    return 1


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--mode",
                    choices=["provision", "park", "recover-park",
                             "print-fingerprint",
                             "print-rendered-pin"],
                    default="provision")
    ap.add_argument("--candidate-dir", default=None,
                    help="berisi principal-delta.sql A102; "
                         "wajib provision/print-rendered-pin, "
                         "diabaikan park/recover-park")
    ap.add_argument("--gate-held", action="store_true",
                    help="operator menegaskan traffic/gate "
                         "ditahan (provision/aktivasi)")
    ap.add_argument("--activate", action="store_true",
                    help="cutover terencana: unlock non-definer "
                         "sesudah kedua target locked-exact; "
                         "wajib --gate-held + "
                         "--external-hold-confirmed; default "
                         "provision berakhir terkunci")
    ap.add_argument("--external-hold-confirmed",
                    action="store_true",
                    help="operator menegaskan external hold "
                         "per billing terpilih (wajib "
                         "recover-park dan --activate)")
    ap.add_argument("--target", choices=["both", "wg", "v2"],
                    default="both",
                    help="park/recover-park saja; provision "
                         "selalu kedua target")
    args = ap.parse_args()
    try:
        if args.mode == "provision":
            return run_provision(args)
        if args.mode in ("park", "recover-park"):
            return run_containment(args)
        if args.mode == "print-rendered-pin":
            if not args.candidate_dir:
                print("BLOCK: --candidate-dir wajib")
                return 2
            verify_candidate(args.candidate_dir)
            for key in ("wg", "v2"):
                c = cfg_for(key, need_pw=False)
                rendered = delta_sql(args.candidate_dir, c)
                digest = hashlib.sha256(
                    rendered.encode()).hexdigest()
                print("RENDERED %s %s pin_match=%s"
                      % (key, digest,
                         digest == PIN_RENDERED_DELTA[key]))
            return 0
        # print-fingerprint: identity + fingerprint saja,
        # tanpa klasifikasi/mutasi (alat ukur re-pin).
        for key in ("wg", "v2"):
            c = cfg_for(key, need_pw=False)
            db = DB(c)
            identity_check(db, c)
            fp, counts = fingerprint(db, c["schema"])
            print("FINGERPRINT %s %s counts=%s"
                  % (key, fp, counts))
        return 0
    except Block as e:
        print("BLOCK/FAIL-CLOSED: %s" % redact(e))
        return 1


if __name__ == "__main__":
    sys.exit(main())
