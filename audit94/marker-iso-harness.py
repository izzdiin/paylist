#!/usr/bin/env python3
# Audit94-A marker guard iso harness — laptopgrt2, DB iso saja.
# Dipanggil marker-iso-run.sh sesudah setup container/skema/
# principal/trigger audit93 (fase repro) — harness sendiri yang
# menukar trigger ke audit94 + mencabut grant lebar audit93
# lewat root iso, lalu uji negatif+positif dua dialek.
import os, re, subprocess, sys, hashlib

HOST = "172.30.94.10"
CA = os.environ["A94_CA"]
ROOT_PW = os.environ["A94_ROOT_PW"]
BASE = os.environ["A94_BASE"]
PASS = 0; FAIL = 0; REPRO = 0

def ck(name, ok, detail=""):
    global PASS, FAIL
    if ok:
        PASS += 1; print(f"PASS {name}" + (f" [{detail}]" if detail else ""))
    else:
        FAIL += 1; print(f"FAIL {name}" + (f" [{detail}]" if detail else ""))

def sql(user, pw, schema, statement, root_socket=False):
    env = dict(os.environ); env["MYSQL_PWD"] = pw
    if root_socket:
        cmd = ["docker", "exec", "-i", "-e", f"MYSQL_PWD={pw}",
               "a94m-db", "mariadb", "-h127.0.0.1", "-uroot", "-N", "-B"]
        if schema: cmd.append(schema)
    else:
        cmd = ["mariadb", f"-h{HOST}", f"-u{user}", "-N", "-B",
               "--ssl", f"--ssl-ca={CA}", "--ssl-verify-server-cert",
               "--connect-timeout=10"]
        if schema: cmd.append(schema)
    p = subprocess.run(cmd, input=statement.encode(), capture_output=True, env=env)
    out = (p.stdout + p.stderr).decode(errors="replace").strip()
    if p.returncode != 0:
        errs = [l for l in out.splitlines() if l.startswith("ERROR")]
        out = errs[0] if errs else out[-300:]
    return p.returncode, out

def root(statement, schema=None):
    return sql("root", ROOT_PW, schema, statement, root_socket=True)

DIALECTS = {
    "wg": dict(schema="a94_wg_iso", log="paylist_log", matched="matched_id_payment",
               notify="paylist_notify_wg", notify_pw=os.environ["A94_NOTIFY_WG_PW"],
               writer="a94_writer_wg", writer_pw=os.environ["A94_WR_WG_PW"],
               web="a94_web_wg", web_pw=os.environ["A94_WEB_WG_PW"],
               releases="paylist_manual_releases", ops="paylist_manual_operations"),
    "v2": dict(schema="a94_v2_iso", log="qris_notif_log", matched="matched_id_proforma",
               notify="qris_notify_v2", notify_pw=os.environ["A94_NOTIFY_V2_PW"],
               writer="a94_writer_v2", writer_pw=os.environ["A94_WR_V2_PW"],
               web="a94_web_v2", web_pw=os.environ["A94_WEB_V2_PW"],
               releases="qris_manual_releases", ops="qris_release_operations"),
}
HASH64 = "a" * 64

def marker_insert(d, dedupe_suffix=""):
    return (f"INSERT INTO {d['log']} (device,source_pkg,amount,raw_title,raw_text,"
            f"notif_time,dedupe_key,match_status,apply_note,payload_json) VALUES "
            f"('A94','synthetic',151059,'GoPay Merchant','Rp151.059 diterima','2026-12-19 00:00:00',"
            f"'audit87-handoff:{HASH64}{dedupe_suffix}','logged',"
            f"'audit87 origin-pending: origin_hash={HASH64} destination=v2new payment=777; nol rebind',"
            f"'{{\"audit87_handoff\":{{\"hold_log_id\":1}}}}')")

def row_snapshot(d, row_id):
    rc, out = root(f"SELECT id,received_at,device,source_pkg,amount,raw_title,raw_text,"
                   f"notif_time,dedupe_key,match_status,matched_id_pelanggan,{d['matched']},"
                   f"applied_at,spent_of_log_id,apply_note,payload_json,rematch_count,"
                   f"last_rematch_at,rematched_by,receipt_ref FROM {d['log']} WHERE id={row_id}",
                   d["schema"])
    return out

def get_id(d, dedupe):
    rc, out = root(f"SELECT id FROM {d['log']} WHERE dedupe_key='{dedupe}'", d["schema"])
    return int(out.splitlines()[0]) if rc == 0 and out else 0

# ---------- fase 0: reproduksi celah audit93 ----------
for name, d in DIALECTS.items():
    rc, out = sql(d["writer"], d["writer_pw"], d["schema"], marker_insert(d))
    mid = get_id(d, f"audit87-handoff:{HASH64}")
    ck(f"repro-{name} writer insert marker audit93-trigger", rc == 0 and mid > 0, out[:120])
    d["marker_id"] = mid
    attempts = [
        ("id", f"UPDATE {d['log']} SET id=id+500000 WHERE id={mid}"),
        ("match_status", f"UPDATE {d['log']} SET match_status='matched' WHERE id={mid}"),
        (d["matched"], f"UPDATE {d['log']} SET {d['matched']}=777, matched_id_pelanggan=888 WHERE id={mid}"),
        ("applied_at", f"UPDATE {d['log']} SET applied_at=NOW() WHERE id={mid}"),
        ("receipt_ref", f"UPDATE {d['log']} SET receipt_ref='EVIL-RECEIPT' WHERE id={mid}"),
        ("spent_of_log_id", f"UPDATE {d['log']} SET spent_of_log_id=4242 WHERE id={mid}"),
        ("device/raw", f"UPDATE {d['log']} SET device='EVIL', raw_text='diubah' WHERE id={mid}"),
        ("rematch", f"UPDATE {d['log']} SET rematch_count=9, rematched_by='evil' WHERE id={mid}"),
    ]
    for col, stmt in attempts:
        # id berubah pada attempt pertama; targetkan dedupe sesudahnya
        if col != "id":
            stmt = stmt.replace(f"WHERE id={mid}", f"WHERE dedupe_key='audit87-handoff:{HASH64}'")
        rc, out = sql(d["notify"], d["notify_pw"], d["schema"], stmt)
        if rc == 0:
            REPRO += 1
            print(f"REPRO audit93 {name} notify ubah marker {col} BERHASIL (celah)")
        else:
            print(f"REPRO audit93 {name} notify ubah marker {col} ditolak: {out[:140]}")
    # bersihkan baris marker repro (root iso saja)
    root(f"DELETE FROM {d['log']} WHERE dedupe_key='audit87-handoff:{HASH64}'", d["schema"])

# repro konsumsi manual-release v2 oleh notify (grant audit93)
d = DIALECTS["v2"]
rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
              f"UPDATE {d['releases']} SET consumed_at=NOW(), idtrx='EVIL-INV' WHERE log_id=9101")
if rc == 0:
    REPRO += 1
    print("REPRO audit93 v2 notify konsumsi qris_manual_releases BERHASIL (celah)")
else:
    print(f"REPRO audit93 v2 notify konsumsi ditolak: {out[:140]}")
root(f"UPDATE {d['releases']} SET consumed_at=NULL, idtrx=NULL WHERE log_id=9101", d["schema"])
print(f"REPRO total celah audit93 terbukti={REPRO} (harap >=10)")

# ---------- tukar ke audit94: trigger baru + cabut konsumsi ----------
# Grant UPDATE identitas notify dipertahankan (cek ODKU,
# run2 gagal tanpanya); trigger menolak perubahan nyata.
for name, d in DIALECTS.items():
    rc, out = root(f"DROP TRIGGER IF EXISTS {d['schema']}.paylist_marker_guard_ins; "
                   f"DROP TRIGGER IF EXISTS {d['schema']}.paylist_marker_guard_upd;")
    ck(f"a94-{name} drop trigger audit93 iso", rc == 0, out[:120])
    with open(f"{BASE}/marker_guard_trigger.sql") as f:
        trig = f.read()
    trig = (trig.replace("<schema>", d["schema"]).replace("<log>", d["log"])
            .replace("<matched_id>", d["matched"])
            .replace("<writer_user>", d["writer"]))
    rc, out = root(trig)
    ck(f"a94-{name} pasang trigger audit94", rc == 0, out[:200])
rc, out = root("REVOKE UPDATE (consumed_at,idtrx) ON a94_v2_iso.qris_manual_releases "
               "FROM 'qris_notify_v2'@'172.30.94.%'; FLUSH PRIVILEGES;")
ck("a94-v2 cabut grant konsumsi manual-release notify", rc == 0, out[:160])

# ---------- positif + negatif per dialek ----------
CHANGED = {
    "id": "id+600000", "received_at": "received_at + INTERVAL 1 DAY",
    "device": "'EVIL'", "source_pkg": "'evil.pkg'", "amount": "amount+1",
    "raw_title": "'diubah'", "raw_text": "'diubah'",
    "notif_time": "'2027-01-01 00:00:00'", "dedupe_key": "'evil-dedupe'",
    "match_status": "'matched'", "matched_id_pelanggan": "888",
    "applied_at": "NOW()", "spent_of_log_id": "4242",
    "apply_note": "'diubah'", "payload_json": "'{\"evil\":1}'",
    "rematch_count": "rematch_count+1", "last_rematch_at": "NOW()",
    "rematched_by": "'evil'", "receipt_ref": "'EVIL-RECEIPT'",
}
for name, d in DIALECTS.items():
    changed = dict(CHANGED); changed[d["matched"]] = "777"
    # writer insert marker segar + origin bermarker note
    rc, out = sql(d["writer"], d["writer_pw"], d["schema"], marker_insert(d))
    mid = get_id(d, f"audit87-handoff:{HASH64}")
    d["marker_id"] = mid
    ck(f"{name} writer insert marker audit94", rc == 0 and mid > 0, out[:120])
    rc, out = sql(d["writer"], d["writer_pw"], d["schema"],
                  f"INSERT INTO {d['log']} (device,source_pkg,amount,raw_title,raw_text,notif_time,"
                  f"dedupe_key,match_status,apply_note,payload_json) VALUES ('A94','synthetic',151059,"
                  f"'GoPay Merchant','Rp151.059 diterima','2026-12-19 00:00:00','A94-ORIGIN-{name}',"
                  f"'ambiguous','audit87 origin-pending: origin_hash={HASH64} destination=v2new payment=777',"
                  f"'{{}}')")
    oid = get_id(d, f"A94-ORIGIN-{name}")
    ck(f"{name} writer origin-pending marker", rc == 0 and oid > 0, out[:120])

    # positif ingress biasa + duplikat persis (bentuk SQL notify.php)
    ingress = (f"INSERT INTO {d['log']} (device,source_pkg,amount,raw_title,raw_text,notif_time,"
               f"dedupe_key,match_status,payload_json) VALUES ('A94','synthetic',151059,"
               f"'GoPay Merchant','Rp151.059 diterima','2026-12-19 00:00:00','A94-ORD-{name}',"
               f"'logged','{{}}') ON DUPLICATE KEY UPDATE id=id")
    rc1, o1 = sql(d["notify"], d["notify_pw"], d["schema"], ingress)
    rc2, o2 = sql(d["notify"], d["notify_pw"], d["schema"], ingress)
    rc, cnt = root(f"SELECT COUNT(*) FROM {d['log']} WHERE dedupe_key='A94-ORD-{name}'", d["schema"])
    ck(f"{name} positif ingress biasa + duplikat persis satu baris",
       rc1 == 0 and rc2 == 0 and cnt.strip() == "1", f"{o1[:80]} {o2[:80]} n={cnt}")
    ord_id = get_id(d, f"A94-ORD-{name}")
    # positif transisi matcher/apply kandidat biasa
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  f"UPDATE {d['log']} SET match_status='matched', {d['matched']}=777, "
                  f"matched_id_pelanggan=888, receipt_ref='RCPT-{name}', rematch_count=1, "
                  f"last_rematch_at=NOW(), rematched_by='matcher' WHERE id={ord_id}")
    ck(f"{name} positif matcher biasa matched+receipt", rc == 0, out[:140])
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  f"UPDATE {d['log']} SET applied_at=NOW(), apply_note='ok: lunas biasa' "
                  f"WHERE id={ord_id} AND applied_at IS NULL")
    ck(f"{name} positif apply biasa applied_at", rc == 0, out[:140])
    # positif no-op persis marker + duplikat origin bermarker
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  f"UPDATE {d['log']} SET id=id, match_status=match_status, "
                  f"{d['matched']}={d['matched']}, matched_id_pelanggan=matched_id_pelanggan, "
                  f"applied_at=applied_at, spent_of_log_id=spent_of_log_id, "
                  f"receipt_ref=receipt_ref, apply_note=apply_note WHERE id={mid}")
    ck(f"{name} positif no-op persis marker notify", rc == 0, out[:140])
    dup_origin = (f"INSERT INTO {d['log']} (device,source_pkg,amount,raw_title,raw_text,notif_time,"
                  f"dedupe_key,match_status,payload_json) VALUES ('A94','synthetic',151059,"
                  f"'GoPay Merchant','Rp151.059 diterima','2026-12-19 00:00:00','A94-ORIGIN-{name}',"
                  f"'logged','{{}}') ON DUPLICATE KEY UPDATE id=id")
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"], dup_origin)
    rc2, cnt = root(f"SELECT COUNT(*) FROM {d['log']} WHERE dedupe_key='A94-ORIGIN-{name}'", d["schema"])
    ck(f"{name} positif duplikat ingress origin bermarker satu baris",
       rc == 0 and cnt.strip() == "1", f"{out[:100]} n={cnt}")

    # negatif seluruh kolom marker: notify (grant sempit) + web (grant lebar)
    snap_before = row_snapshot(d, mid)
    for actor, user, pw in [("notify", d["notify"], d["notify_pw"]),
                            ("web-lebar", d["web"], d["web_pw"])]:
        denied = 0; via_trigger = 0; via_grant = 0; allowed = []
        for col, val in changed.items():
            rc, out = sql(user, pw, d["schema"],
                          f"UPDATE {d['log']} SET {col}={val} WHERE id={mid}")
            if rc != 0:
                denied += 1
                if "audit94" in out: via_trigger += 1
                elif "denied" in out.lower(): via_grant += 1
            else:
                allowed.append(col)
        ck(f"{name} negatif {actor} ubah {len(changed)} kolom marker semua ditolak",
           denied == len(changed) and not allowed,
           f"ditolak={denied}/{len(changed)} trigger={via_trigger} grant={via_grant} lolos={allowed}")
    snap_after = row_snapshot(d, mid)
    ck(f"{name} baris marker utuh sesudah semua negatif",
       snap_before == snap_after and snap_before != "",
       hashlib.sha256(snap_after.encode()).hexdigest()[:16])

    # negatif identitas baris biasa (trigger, walau grant ODKU ada)
    ident = ["id", "received_at", "device", "source_pkg", "amount",
             "raw_title", "raw_text", "notif_time", "dedupe_key",
             "payload_json"]
    for actor, user, pw in [("notify", d["notify"], d["notify_pw"]),
                            ("web-lebar", d["web"], d["web_pw"])]:
        denied = sum(1 for col in ident
                     if sql(user, pw, d["schema"],
                            f"UPDATE {d['log']} SET {col}={changed[col]} "
                            f"WHERE id={ord_id}")[0] != 0)
        ck(f"{name} negatif {actor} ubah {len(ident)} kolom identitas baris biasa",
           denied == len(ident), f"ditolak={denied}/{len(ident)}")
    # negatif lain
    negs = [
        ("insert marker palsu dedupe",
         f"INSERT INTO {d['log']} (device,amount,dedupe_key,match_status) VALUES "
         f"('A94',1000,'audit87-handoff:{'c'*64}','logged')"),
        ("insert marker palsu note",
         f"INSERT INTO {d['log']} (device,amount,dedupe_key,match_status,apply_note) VALUES "
         f"('A94',1000,'A94-FAKE-{name}','logged','audit87 handoff-closed: palsu')"),
        ("update biasa jadi marker",
         f"UPDATE {d['log']} SET apply_note='audit87 origin-pending: palsu' WHERE id={ord_id}"),
        ("delete marker", f"DELETE FROM {d['log']} WHERE id={mid}"),
        ("replace marker",
         f"REPLACE INTO {d['log']} (id,device,amount,dedupe_key,match_status) VALUES "
         f"({mid},'EVIL',1,'evil-replace','logged')"),
        ("ddl drop trigger", f"DROP TRIGGER {d['schema']}.paylist_marker_guard_upd"),
        ("ddl create table", f"CREATE TABLE {d['schema']}.a94_evil (id INT)"),
        ("insert ops", f"INSERT INTO {d['ops']} (operation_key_hash) VALUES ('{'d'*64}')"),
        ("konsumsi manual-release",
         f"UPDATE {d['releases']} SET consumed_at=NOW(), idtrx='EVIL-INV' WHERE log_id=9101"),
        ("insert manual-release",
         f"INSERT INTO {d['releases']} (account,log_id,payment_id,evidence_key,amount) "
         f"VALUES ('evil',9102,777,'evil-ev',1)"),
    ]
    if name == "v2":
        negs.append(("insert evidence-binding",
                     "INSERT INTO qris_evidence_bindings (evidence_key,log_id) VALUES ('evil',1)"))
    for label, stmt in negs:
        rc, out = sql(d["notify"], d["notify_pw"], d["schema"], stmt)
        ck(f"{name} negatif notify {label}", rc != 0, out[:130])
    rc, out = sql(d["web"], d["web_pw"], d["schema"],
                  f"DELETE FROM {d['log']} WHERE id={mid}")
    ck(f"{name} negatif web-lebar delete marker (tanpa grant DELETE)", rc != 0, out[:130])

    # multi-row: marker+ordinary satu statement harus gagal atomik
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  f"INSERT INTO {d['log']} (device,amount,dedupe_key,match_status) VALUES "
                  f"('A94',1000,'A94-ORD2-{name}','logged') ON DUPLICATE KEY UPDATE id=id")
    ord2 = get_id(d, f"A94-ORD2-{name}")
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  f"UPDATE {d['log']} SET match_status='ambiguous' WHERE id IN ({ord2},{mid})")
    rc2, st = root(f"SELECT match_status FROM {d['log']} WHERE id={ord2}", d["schema"])
    ck(f"{name} negatif multi-row marker+biasa atomik ditolak",
       rc != 0 and st.strip() == "logged", f"{out[:100]} ord2={st}")

    # positif writer closure + konsumsi release
    rc, out = sql(d["writer"], d["writer_pw"], d["schema"],
                  f"UPDATE {d['log']} SET match_status='matched', {d['matched']}=777, "
                  f"matched_id_pelanggan=888, applied_at=NOW(), receipt_ref='RCPT-WRITER-{name}', "
                  f"apply_note='audit87 handoff-closed: origin_hash={HASH64} billing={name} "
                  f"payment=777 evidence_sha256={HASH64} aktor=Izzudin; tutup' WHERE id={mid}")
    ck(f"{name} positif writer closure marker", rc == 0, out[:140])
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  f"UPDATE {d['log']} SET match_status='logged', applied_at=NULL, "
                  f"{d['matched']}=NULL, receipt_ref=NULL WHERE id={mid}")
    ck(f"{name} negatif notify ubah marker tertutup", rc != 0, out[:130])
    rc, out = sql(d["writer"], d["writer_pw"], d["schema"],
                  f"UPDATE {d['releases']} SET consumed_at=NOW(), idtrx='INV-A94-{name}' "
                  f"WHERE log_id=9101 AND payment_id=777 AND consumed_at IS NULL")
    rc2, rel = root(f"SELECT idtrx FROM {d['releases']} WHERE log_id=9101", d["schema"])
    ck(f"{name} positif writer konsumsi manual-release",
       rc == 0 and rel.strip() == f"INV-A94-{name}", f"{out[:100]} idtrx={rel}")
    rc, cnt = root(f"SELECT COUNT(*) FROM {d['log']} WHERE id IN (918,919,920)", d["schema"])
    ck(f"{name} invarian seed 918/919/920 lestari", cnt.strip() == "3", cnt)

# lintas skema + identitas principal
wg, v2 = DIALECTS["wg"], DIALECTS["v2"]
rc, out = sql(wg["notify"], wg["notify_pw"], wg["schema"],
              f"UPDATE a94_v2_iso.qris_notif_log SET match_status='logged' WHERE id={v2['marker_id']}")
ck("lintas-skema notify wg ubah marker v2 ditolak", rc != 0, out[:130])
rc, out = sql(wg["writer"], wg["writer_pw"], wg["schema"],
              f"UPDATE a94_v2_iso.qris_notif_log SET match_status='logged' WHERE id={v2['marker_id']}")
ck("lintas-skema writer wg ubah marker v2 ditolak (writer tak dibagi)", rc != 0, out[:130])
rc, out = root("SELECT user,host FROM mysql.user WHERE user LIKE 'a94%' "
               "OR user IN ('paylist_notify_wg','qris_notify_v2') ORDER BY user,host")
print("akun iso:\n" + out)
lines = [l for l in out.splitlines() if l.strip()]
ck("akun writer unik per username+host terbatas",
   sum(1 for l in lines if l.startswith("a94_writer_wg\t")) == 1
   and sum(1 for l in lines if l.startswith("a94_writer_v2\t")) == 1
   and all(l.endswith("172.30.94.%") for l in lines), f"n={len(lines)}")
for name, d in DIALECTS.items():
    rc, grants = root(f"SHOW GRANTS FOR '{d['notify']}'@'172.30.94.%'")
    print(f"grants notify {name}:\n" + re.sub(r"IDENTIFIED BY PASSWORD '\*[^']+'", "IDENTIFIED BY PASSWORD '*<redacted-iso>'", grants))
    bad = [w for w in ["DELETE", "DROP", "ALTER", "consumed_at"]
           if w in grants]
    ck(f"{name} grants notify tanpa DELETE/DDL/konsumsi",
       not bad, f"bad={bad}")
    rc, trg = root("SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING FROM "
                   f"information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='{d['schema']}' "
                   "ORDER BY TRIGGER_NAME")
    ck(f"{name} trigger guard ins+upd terpasang", trg.count("paylist_marker_guard") == 2, trg.replace("\n", ";"))

print(f"AUDIT94 marker harness PASS={PASS} FAIL={FAIL} REPRO_A93={REPRO}")
sys.exit(0 if FAIL == 0 and REPRO >= 10 else 1)
