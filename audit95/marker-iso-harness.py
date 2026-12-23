#!/usr/bin/env python3
# Audit95-C marker byte equality iso harness — laptopgrt2, DB iso saja.
# Dipanggil marker-iso-run.sh sesudah setup container/skema/
# principal/trigger audit94 (fase repro) — harness menukar
# trigger ke audit95 lewat root iso, lalu uji negatif byte
# (case/accent/trailing-space) + kontrol positif dua dialek.
# Setiap mutasi diverifikasi HEX tersimpan sebelum/sesudah.
import os, subprocess, sys, hashlib

HOST = "172.31.95.10"
CA = os.environ["A95_CA"]
ROOT_PW = os.environ["A95_ROOT_PW"]
BASE = os.environ["A95_BASE"]
PASS = 0; FAIL = 0; REPRO = 0; REPRO_TOTAL = 0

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
               "a95m-db", "mariadb", "-h127.0.0.1", "-uroot", "-N", "-B",
               "--default-character-set=utf8mb4"]
        if schema: cmd.append(schema)
    else:
        cmd = ["mariadb", f"-h{HOST}", f"-u{user}", "-N", "-B",
               "--ssl", f"--ssl-ca={CA}", "--ssl-verify-server-cert",
               "--connect-timeout=10", "--default-character-set=utf8mb4"]
        if schema: cmd.append(schema)
    p = subprocess.run(cmd, input=statement.encode(), capture_output=True, env=env)
    out = (p.stdout + p.stderr).decode(errors="replace").strip()
    if p.returncode != 0:
        errs = [l for l in out.splitlines() if l.startswith("ERROR")]
        out = errs[0] if errs else out[-300:]
    return p.returncode, out

def root(statement, schema=None):
    return sql("root", ROOT_PW, schema, statement, root_socket=True)

def esc(s):
    return "'" + s.replace("\\", "\\\\").replace("'", "\\'") + "'"

DIALECTS = {
    "wg": dict(schema="a95_wg_iso", log="paylist_log", matched="matched_id_payment",
               notify="paylist_notify_wg", notify_pw=os.environ["A95_NOTIFY_WG_PW"],
               writer="a95_writer_wg", writer_pw=os.environ["A95_WR_WG_PW"],
               web="a95_web_wg", web_pw=os.environ["A95_WEB_WG_PW"]),
    "v2": dict(schema="a95_v2_iso", log="qris_notif_log", matched="matched_id_proforma",
               notify="qris_notify_v2", notify_pw=os.environ["A95_NOTIFY_V2_PW"],
               writer="a95_writer_v2", writer_pw=os.environ["A95_WR_V2_PW"],
               web="a95_web_v2", web_pw=os.environ["A95_WEB_V2_PW"]),
}
HASH64 = "aB" * 32
DEDUPE = f"audit87-handoff:{HASH64}"
NOTE = "audit87 origin-pending: Origin_Hash=AbC Destination=V2New Payment=777"
PAYLOAD = '{"audit87_handoff":{"Hold_Log_Id":1,"Note":"Café"}}'
INIT = {
    "device": "A95-Dév", "source_pkg": "Com.Example.Pay",
    "raw_title": "GoPay Café Merchant",
    "raw_text": "Rp151.059 Diterima Café",
    "notif_time": "19 Dec 2026 00:00", "dedupe_key": DEDUPE,
    "match_status": "logged", "apply_note": NOTE,
    "payload_json": PAYLOAD, "rematched_by": "Matcher-X",
    "receipt_ref": "RcPt-AbC",
}
# (label, kolom, nilai baru) — semua setara di utf8mb4_general_ci
# (case/accent/PAD SPACE) tetapi byte berbeda, kecuali probe enum.
MUTATIONS = [
    ("device-case", "device", "a95-dév"),
    ("device-accent", "device", "A95-Dev"),
    ("device-trailing", "device", "A95-Dév "),
    ("source_pkg-case", "source_pkg", "com.example.pay"),
    ("raw_title-case", "raw_title", "GOPAY CAFÉ MERCHANT"),
    ("raw_title-accent", "raw_title", "GoPay Cafe Merchant"),
    ("raw_text-case", "raw_text", "RP151.059 DITERIMA CAFÉ"),
    ("raw_text-accent", "raw_text", "Rp151.059 Diterima Cafe"),
    ("raw_text-trailing", "raw_text", "Rp151.059 Diterima Café  "),
    ("notif_time-case", "notif_time", "19 DEC 2026 00:00"),
    ("notif_time-trailing", "notif_time", "19 Dec 2026 00:00 "),
    ("dedupe-suffix-case", "dedupe_key", "audit87-handoff:" + "Ab" * 32),
    ("dedupe-prefix-case", "dedupe_key", "AUDIT87-HANDOFF:" + HASH64),
    ("dedupe-trailing", "dedupe_key", DEDUPE + " "),
    ("apply_note-case", "apply_note",
     "AUDIT87 ORIGIN-PENDING: ORIGIN_HASH=ABC DESTINATION=V2NEW PAYMENT=777"),
    ("apply_note-trailing", "apply_note", NOTE + " "),
    ("payload-case", "payload_json",
     '{"AUDIT87_HANDOFF":{"HOLD_LOG_ID":1,"NOTE":"CAFÉ"}}'),
    ("payload-accent", "payload_json",
     '{"audit87_handoff":{"Hold_Log_Id":1,"Note":"Cafe"}}'),
    ("rematched_by-case", "rematched_by", "MATCHER-x"),
    ("receipt_ref-case", "receipt_ref", "rCpT-aBc"),
    ("receipt_ref-trailing", "receipt_ref", "RcPt-AbC "),
    ("match_status-enum-case-probe", "match_status", "LOGGED"),
]
ORD_INIT = dict(INIT, dedupe_key="A95-Ord-AbC", apply_note=None,
                payload_json='{"Note":"Café"}', rematched_by=None,
                receipt_ref=None)
ORD_MUTATIONS = [
    ("ord-device-case", "device", "a95-dév"),
    ("ord-raw_text-trailing", "raw_text", "Rp151.059 Diterima Café "),
    ("ord-dedupe-case", "dedupe_key", "a95-ord-abc"),
    ("ord-payload-accent", "payload_json", '{"Note":"Cafe"}'),
]

def marker_insert(d, dedupe=DEDUPE, init=INIT):
    cols = ",".join(init.keys())
    vals = ",".join("NULL" if v is None else esc(v) for v in init.values())
    return (f"INSERT INTO {d['log']} ({cols},amount,rematch_count) "
            f"VALUES ({vals},151059,1)")

def get_id(d, dedupe):
    rc, out = root(f"SELECT id FROM {d['log']} WHERE dedupe_key={esc(dedupe)}",
                   d["schema"])
    return int(out.splitlines()[0]) if rc == 0 and out else 0

def hexof(d, row_id, col):
    rc, out = root(f"SELECT HEX({col}) FROM {d['log']} WHERE id={row_id}",
                   d["schema"])
    return out.strip() if rc == 0 else f"ERR:{out[:80]}"

def battery(d, row_id, mutations, init, phase):
    """Jalankan mutasi notify; pulihkan nilai awal via writer tiap
    langkah. Kembalikan (byte_berubah, ditolak, rincian)."""
    changed = denied = 0
    detail = []
    for label, col, val in mutations:
        before = hexof(d, row_id, col)
        rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                      f"UPDATE {d['log']} SET {col}={esc(val)} WHERE id={row_id}")
        after = hexof(d, row_id, col)
        if rc == 0 and after != before:
            changed += 1
            detail.append(f"{label}:BYTE-BERUBAH")
            print(f"{phase} {label} notify rc=0 HEX {before[:24]}..->{after[:24]}..")
        elif rc != 0:
            denied += 1
            detail.append(f"{label}:ditolak")
            print(f"{phase} {label} notify ditolak: {out[:110]}")
        else:
            detail.append(f"{label}:rc0-byte-sama")
            print(f"{phase} {label} notify rc=0 HEX sama {before[:24]}..")
        # pulihkan byte awal (writer berhak) agar mutasi berikut isolasi
        if init[col] is not None:
            sql(d["writer"], d["writer_pw"], d["schema"],
                f"UPDATE {d['log']} SET {col}={esc(init[col])} WHERE id={row_id}")
    return changed, denied, detail

# ---------- fase 0: inspeksi collation + semantik ----------
rc, out = root("SELECT VERSION(),@@character_set_server,@@collation_server")
print(f"server: {out}")
ck("server iso MariaDB + charset/collation tercatat", rc == 0 and "utf8mb4" in out, out)
for name, d in DIALECTS.items():
    rc, out = root(
        "SELECT COLUMN_NAME,DATA_TYPE,CHARACTER_SET_NAME,COLLATION_NAME "
        "FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='" + d["schema"] +
        "' AND TABLE_NAME='" + d["log"] + "' AND COLLATION_NAME IS NOT NULL "
        "ORDER BY ORDINAL_POSITION")
    print(f"collation kolom tekstual {name} {d['log']}:\n{out}")
    lines = [l.split("\t") for l in out.splitlines() if l.strip()]
    bad = [l for l in lines if l[3] != "utf8mb4_general_ci"
           and not (name == "v2" and l[0] == "payload_json"
                    and l[3] == "utf8mb4_bin")]
    ck(f"{name} collation tekstual general_ci"
       + (" kecuali payload_json utf8mb4_bin" if name == "v2" else ""),
       rc == 0 and len(lines) == 11 and not bad,
       f"n={len(lines)} bad={bad}")
rc, out = root(
    "SELECT 'A95'='a95' COLLATE utf8mb4_general_ci,"
    "'a95'='a95 ' COLLATE utf8mb4_general_ci,"
    "'café'='cafe' COLLATE utf8mb4_general_ci,"
    "BINARY 'A95' <=> BINARY 'a95',"
    "BINARY 'a95' <=> BINARY 'a95 ',"
    "BINARY 'café' <=> BINARY 'cafe',"
    "BINARY NULL <=> BINARY NULL,"
    "BINARY 'a95' <=> BINARY 'a95',"
    "LENGTH(CAST(REPEAT('a',500) AS BINARY)),"
    "LENGTH(BINARY REPEAT('a',500))")
print(f"probe semantik (ci-case,ci-pad,ci-accent,bin-case,bin-pad,"
      f"bin-accent,bin-null,bin-sama,len-cast-bin,len-binary-op): {out}")
ck("probe: ci menyamakan case/pad/accent, BINARY membedakan, null-safe",
   out.split("\t")[:8] == ["1", "1", "1", "0", "0", "0", "1", "1"], out)

# ---------- fase 1: reproduksi celah audit94 ----------
for name, d in DIALECTS.items():
    rc, out = sql(d["writer"], d["writer_pw"], d["schema"], marker_insert(d))
    mid = get_id(d, DEDUPE)
    ck(f"repro-{name} writer insert marker trigger-audit94",
       rc == 0 and mid > 0, out[:120])
    changed, denied, detail = battery(d, mid, MUTATIONS, INIT,
                                      f"REPRO-a94-{name}-marker")
    REPRO += changed; REPRO_TOTAL += len(MUTATIONS)
    print(f"REPRO audit94 {name} marker byte-berubah={changed}/"
          f"{len(MUTATIONS)} ditolak={denied} [{'; '.join(detail)}]")
    # baris biasa: identitas
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  marker_insert(d, init=ORD_INIT))
    oid = get_id(d, "A95-Ord-AbC")
    ck(f"repro-{name} notify insert baris biasa", rc == 0 and oid > 0, out[:120])
    changed2, denied2, detail2 = battery(d, oid, ORD_MUTATIONS, ORD_INIT,
                                         f"REPRO-a94-{name}-biasa")
    REPRO += changed2; REPRO_TOTAL += len(ORD_MUTATIONS)
    print(f"REPRO audit94 {name} identitas-biasa byte-berubah={changed2}/"
          f"{len(ORD_MUTATIONS)} ditolak={denied2} [{'; '.join(detail2)}]")
    d["repro_marker_changed"] = changed
    d["repro_ord_changed"] = changed2
    root(f"DELETE FROM {d['log']} WHERE id IN ({mid},{oid})", d["schema"])
print(f"REPRO total byte berubah audit94={REPRO}/{REPRO_TOTAL} "
      f"(enum probe + payload v2 bin memang tak berubah)")
ck("repro celah byte audit94 terbukti kedua dialek",
   all(d["repro_marker_changed"] >= 19 for d in DIALECTS.values())
   and all(d["repro_ord_changed"] >= 3 for d in DIALECTS.values()),
   f"wg-marker={DIALECTS['wg']['repro_marker_changed']} "
   f"v2-marker={DIALECTS['v2']['repro_marker_changed']} "
   f"wg-biasa={DIALECTS['wg']['repro_ord_changed']} "
   f"v2-biasa={DIALECTS['v2']['repro_ord_changed']}")

# ---------- tukar ke audit95 ----------
for name, d in DIALECTS.items():
    rc, out = root(f"DROP TRIGGER IF EXISTS {d['schema']}.paylist_marker_guard_ins; "
                   f"DROP TRIGGER IF EXISTS {d['schema']}.paylist_marker_guard_upd;")
    ck(f"a95-{name} drop trigger audit94 iso", rc == 0, out[:120])
    with open(f"{BASE}/marker_guard_trigger.sql") as f:
        trig = f.read()
    trig = (trig.replace("<schema>", d["schema"]).replace("<log>", d["log"])
            .replace("<matched_id>", d["matched"])
            .replace("<writer_user>", d["writer"]))
    rc, out = root(trig)
    ck(f"a95-{name} pasang trigger audit95", rc == 0, out[:200])

# ---------- fase 2: negatif byte + kontrol positif audit95 ----------
for name, d in DIALECTS.items():
    rc, out = sql(d["writer"], d["writer_pw"], d["schema"], marker_insert(d))
    mid = get_id(d, DEDUPE)
    ck(f"{name} writer insert marker audit95", rc == 0 and mid > 0, out[:120])
    snap = {c: hexof(d, mid, c) for c in INIT}
    changed, denied, detail = battery(d, mid, MUTATIONS, INIT,
                                      f"A95-{name}-marker")
    # hanya probe enum boleh rc=0, dan byte-nya wajib sama
    ck(f"{name} negatif byte marker notify semua ditolak "
       f"(kecuali probe enum byte-sama)",
       changed == 0 and denied == len(MUTATIONS) - 1,
       f"berubah={changed} ditolak={denied}/{len(MUTATIONS)}")
    snap2 = {c: hexof(d, mid, c) for c in INIT}
    ck(f"{name} byte marker utuh sesudah baterai negatif", snap == snap2,
       hashlib.sha256(str(sorted(snap2.items())).encode()).hexdigest()[:16])
    # web bergrant lebar: contoh case/trailing marker
    web_denied = 0
    for col, val in [("device", "a95-dév"), ("dedupe_key", DEDUPE + " "),
                     ("receipt_ref", "rCpT-aBc")]:
        rc, out = sql(d["web"], d["web_pw"], d["schema"],
                      f"UPDATE {d['log']} SET {col}={esc(val)} WHERE id={mid}")
        web_denied += (rc != 0)
    ck(f"{name} negatif byte marker web-lebar 3/3 ditolak", web_denied == 3,
       f"ditolak={web_denied}/3")
    # mutasi kasar tetap ditolak (patch tak melemahkan audit94)
    gross = [("amount", "amount+1"), ("match_status", "'matched'"),
             ("dedupe_key", "'evil-dedupe'"), ("applied_at", "NOW()"),
             ("receipt_ref", "'EVIL'"), (d["matched"], "777")]
    gdenied = sum(1 for col, val in gross
                  if sql(d["notify"], d["notify_pw"], d["schema"],
                         f"UPDATE {d['log']} SET {col}={val} WHERE id={mid}")[0] != 0)
    ck(f"{name} negatif kasar marker {len(gross)}/{len(gross)} ditolak",
       gdenied == len(gross), f"ditolak={gdenied}/{len(gross)}")

    # positif: no-op persis seluruh kolom marker (notify)
    noop = ",".join(f"{c}={c}" for c in list(INIT.keys()) +
                    ["id", "amount", d["matched"], "matched_id_pelanggan",
                     "applied_at", "spent_of_log_id", "rematch_count",
                     "last_rematch_at"])
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  f"UPDATE {d['log']} SET {noop} WHERE id={mid}")
    ck(f"{name} positif no-op persis marker notify", rc == 0, out[:140])
    # positif: duplikat ingress origin bermarker (dedupe biasa +
    # note origin-pending, bentuk nyata audit94) ODKU id=id.
    # Duplikat atas dedupe marker itu sendiri ditolak trigger
    # INSERT (perilaku audit94 sama, bukan regresi binary):
    # notify tidak pernah meng-ingress dedupe handoff.
    rc, out = sql(d["writer"], d["writer_pw"], d["schema"],
                  f"INSERT INTO {d['log']} (device,source_pkg,amount,raw_title,"
                  f"raw_text,notif_time,dedupe_key,match_status,apply_note,"
                  f"payload_json) VALUES ('A95','synthetic',151059,"
                  f"'GoPay Merchant','Rp151.059 diterima',"
                  f"'2026-12-19 00:00:00','A95-ORIGIN-{name}','ambiguous',"
                  f"{esc(NOTE)},'{{}}')")
    ck(f"{name} writer origin-pending marker", rc == 0, out[:120])
    dup = (f"INSERT INTO {d['log']} (device,source_pkg,amount,raw_title,"
           f"raw_text,notif_time,dedupe_key,match_status,payload_json) VALUES "
           f"('A95','synthetic',151059,'GoPay Merchant',"
           f"'Rp151.059 diterima','2026-12-19 00:00:00',"
           f"'A95-ORIGIN-{name}','logged','{{}}') "
           f"ON DUPLICATE KEY UPDATE id=id")
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"], dup)
    rc2, cnt = root(f"SELECT COUNT(*) FROM {d['log']} "
                    f"WHERE dedupe_key='A95-ORIGIN-{name}'", d["schema"])
    ck(f"{name} positif duplikat ODKU id=id origin bermarker satu baris",
       rc == 0 and cnt.strip() == "1", f"{out[:100]} n={cnt}")
    dup_marker = (f"INSERT INTO {d['log']} (device,amount,dedupe_key,"
                  f"match_status) VALUES ('A95',151059,{esc(DEDUPE)},"
                  f"'logged') ON DUPLICATE KEY UPDATE id=id")
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"], dup_marker)
    ck(f"{name} duplikat ODKU dedupe-marker ditolak trigger INSERT "
       f"(semantik audit94, bukan regresi)", rc != 0, out[:130])

    # baris biasa: negatif identitas byte + positif ingress/match/apply
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  marker_insert(d, init=ORD_INIT))
    oid = get_id(d, "A95-Ord-AbC")
    ck(f"{name} positif ingress biasa notify", rc == 0 and oid > 0, out[:120])
    changed, denied, detail = battery(d, oid, ORD_MUTATIONS, ORD_INIT,
                                      f"A95-{name}-biasa")
    ck(f"{name} negatif byte identitas biasa semua ditolak",
       changed == 0 and denied == len(ORD_MUTATIONS),
       f"berubah={changed} ditolak={denied}/{len(ORD_MUTATIONS)}")
    ingress = (f"INSERT INTO {d['log']} (device,source_pkg,amount,raw_title,"
               f"raw_text,notif_time,dedupe_key,match_status,payload_json) "
               f"VALUES ('A95','synthetic',151059,'GoPay Merchant',"
               f"'Rp151.059 diterima','2026-12-19 00:00:00','A95-ORD2-{name}',"
               f"'logged','{{}}') ON DUPLICATE KEY UPDATE id=id")
    rc1, o1 = sql(d["notify"], d["notify_pw"], d["schema"], ingress)
    rc2, o2 = sql(d["notify"], d["notify_pw"], d["schema"], ingress)
    rc, cnt = root(f"SELECT COUNT(*) FROM {d['log']} "
                   f"WHERE dedupe_key='A95-ORD2-{name}'", d["schema"])
    ck(f"{name} positif ingress + duplikat persis ODKU satu baris",
       rc1 == 0 and rc2 == 0 and cnt.strip() == "1", f"n={cnt}")
    ord2 = get_id(d, f"A95-ORD2-{name}")
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  f"UPDATE {d['log']} SET match_status='matched', "
                  f"{d['matched']}=777, matched_id_pelanggan=888, "
                  f"receipt_ref='RCPT-{name}', rematch_count=1, "
                  f"last_rematch_at=NOW(), rematched_by='matcher' WHERE id={ord2}")
    ck(f"{name} positif matcher biasa matched+receipt", rc == 0, out[:140])
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  f"UPDATE {d['log']} SET applied_at=NOW(), "
                  f"apply_note='ok: lunas biasa' WHERE id={ord2} "
                  f"AND applied_at IS NULL")
    ck(f"{name} positif apply biasa applied_at", rc == 0, out[:140])

    # NULL-safe: marker NULL receipt/rematched/payload
    null_init = dict(INIT, dedupe_key="audit86-handoff:" + "cD" * 32,
                     apply_note="audit86 handoff-closed: Tutup",
                     payload_json=None, rematched_by=None, receipt_ref=None)
    rc, out = sql(d["writer"], d["writer_pw"], d["schema"],
                  marker_insert(d, init=null_init))
    nid = get_id(d, null_init["dedupe_key"])
    ck(f"{name} writer insert marker NULL tekstual", rc == 0 and nid > 0, out[:120])
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  f"UPDATE {d['log']} SET receipt_ref=receipt_ref, "
                  f"rematched_by=rematched_by, payload_json=payload_json, "
                  f"device=device WHERE id={nid}")
    ck(f"{name} positif no-op NULL marker notify (binary null-safe)",
       rc == 0, out[:140])
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  f"UPDATE {d['log']} SET receipt_ref='EVIL' WHERE id={nid}")
    ck(f"{name} negatif notify isi receipt NULL marker", rc != 0, out[:130])

    # marker palsu: case persis + varian case (pengenalan ci dipertahankan)
    fakes = [
        ("dedupe", f"INSERT INTO {d['log']} (device,amount,dedupe_key,"
                   f"match_status) VALUES ('A95',1000,"
                   f"'audit87-handoff:{'e' * 64}','logged')"),
        ("dedupe-uppercase", f"INSERT INTO {d['log']} (device,amount,"
                             f"dedupe_key,match_status) VALUES ('A95',1000,"
                             f"'AUDIT87-HANDOFF:{'E' * 64}','logged')"),
        ("note-uppercase", f"INSERT INTO {d['log']} (device,amount,dedupe_key,"
                           f"match_status,apply_note) VALUES ('A95',1000,"
                           f"'A95-FAKE-{name}','logged',"
                           f"'AUDIT87 HANDOFF-CLOSED: palsu')"),
        ("biasa-jadi-marker-case",
         f"UPDATE {d['log']} SET apply_note='AUDIT87 ORIGIN-PENDING: palsu' "
         f"WHERE id={ord2}"),
    ]
    fdenied = sum(1 for _, stmt in fakes
                  if sql(d["notify"], d["notify_pw"], d["schema"], stmt)[0] != 0)
    ck(f"{name} negatif marker palsu notify {len(fakes)}/{len(fakes)} "
       f"(termasuk varian case)", fdenied == len(fakes),
       f"ditolak={fdenied}/{len(fakes)}")

    # positif writer closure marker + byte case dipertahankan
    rc, out = sql(d["writer"], d["writer_pw"], d["schema"],
                  f"UPDATE {d['log']} SET match_status='matched', "
                  f"{d['matched']}=777, matched_id_pelanggan=888, "
                  f"applied_at=NOW(), receipt_ref='RcPt-Writer-{name}', "
                  f"apply_note='audit87 handoff-closed: Origin_Hash=AbC "
                  f"Billing={name} Payment=777; Tutup' WHERE id={mid}")
    ck(f"{name} positif writer closure marker", rc == 0, out[:140])
    rc, out = sql(d["notify"], d["notify_pw"], d["schema"],
                  f"UPDATE {d['log']} SET receipt_ref='rcpt-writer-{name}' "
                  f"WHERE id={mid}")
    ck(f"{name} negatif byte receipt marker tertutup notify", rc != 0, out[:130])
    rc, cnt = root(f"SELECT COUNT(*) FROM {d['log']} WHERE id IN (918,919,920)",
                   d["schema"])
    ck(f"{name} invarian seed 918/919/920 lestari", cnt.strip() == "3", cnt)
    rc, trg = root("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS "
                   f"WHERE TRIGGER_SCHEMA='{d['schema']}' ORDER BY TRIGGER_NAME")
    ck(f"{name} trigger guard ins+upd terpasang",
       trg.count("paylist_marker_guard") == 2, trg.replace("\n", ";"))

print(f"AUDIT95 marker harness PASS={PASS} FAIL={FAIL} "
      f"REPRO_A94_BYTE={REPRO}/{REPRO_TOTAL}")
sys.exit(0 if FAIL == 0 else 1)
