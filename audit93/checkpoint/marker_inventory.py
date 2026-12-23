#!/usr/bin/env python3
"""Audit93 staging: klasifikator inventaris marker legacy 85/86 RO.

Input: baris ekspor marker_inventory.sql (id, dedupe_key,
apply_note, payload_json) per billing + set origin_hash journal.
Output hitungan+id saja (tanpa payload/PII). Tanpa tulis DB.

Perbaikan re-audit audit92: blocker = id unik seluruh kategori
non-ok termasuk payload_85_86 dan dedupe_86-saja (sebelumnya
terlewat dari jumlah akhir); baris dengan >1 origin_hash berbeda
antar note/dedupe/payload = konflik, tidak pernah ok_87 walau
semua hash ada di journal; marker tanpa hash terparse =
unparseable. Setiap baris legacy/tak terparse/konflik/tanpa
reservasi journal = rekonsiliasi owner tertunda sebelum enable,
tidak pernah dihapus/di-replay/diberkati alat ini.
"""
import json, re, sys

NOTE_8586 = re.compile(r"^audit(85|86) handoff-closed:")
NOTE_87 = re.compile(r"^audit87 handoff-closed: origin_hash=([0-9a-f]{64})")
PENDING = re.compile(r"^audit87 origin-pending: origin_hash=([0-9a-f]{64})")
DEDUPE = re.compile(r"^audit(85|86|87)-handoff:([0-9a-f]{64})$")
HASH = re.compile(r"^[0-9a-f]{64}$")

def classify(rows, journal_hashes):
    out = {"legacy_closed_note_85_86": [], "payload_85_86": [],
           "dedupe_85_unscanned": [], "dedupe_86": [],
           "marker_without_journal_reservation": [],
           "conflicting_marker_row": [],
           "unparseable_marker_row": [], "ok_87": 0}
    blocker_ids = set()
    for row in rows:
        note = row.get("apply_note") or ""
        dedupe = row.get("dedupe_key") or ""
        payload = row.get("payload_json") or ""
        hashes = set()
        seen = False
        legacy = False
        bad = False
        if NOTE_8586.match(note):
            out["legacy_closed_note_85_86"].append(row["id"])
            seen = legacy = True
            m = re.search(r"origin_hash=([0-9a-f]{64})", note)
            if m:
                hashes.add(m.group(1))
        for m in (NOTE_87.match(note), PENDING.match(note)):
            if m:
                hashes.add(m.group(1)); seen = True
        dm = DEDUPE.match(dedupe)
        if dm:
            seen = True; hashes.add(dm.group(2))
            if dm.group(1) == "85":
                out["dedupe_85_unscanned"].append(row["id"])
                legacy = True
            elif dm.group(1) == "86":
                out["dedupe_86"].append(row["id"])
                legacy = True
        elif re.match(r"^audit(85|86|87)-handoff:", dedupe):
            bad = True; seen = True
        if "audit85_handoff" in payload or "audit86_handoff" in payload:
            out["payload_85_86"].append(row["id"])
            seen = legacy = True
        # Semua kunci handoff payload ikut dihitung hash-nya agar
        # konflik antar kunci/note/dedupe terdeteksi.
        if ("audit85_handoff" in payload or "audit86_handoff" in payload
                or "audit87_handoff" in payload):
            seen = True
            try:
                doc = json.loads(payload)
                if not isinstance(doc, dict):
                    raise ValueError
                for k in ("audit85_handoff", "audit86_handoff",
                          "audit87_handoff"):
                    if k in doc:
                        link = doc[k]
                        h = link.get("origin_hash") \
                            if isinstance(link, dict) else None
                        if isinstance(h, str) and HASH.match(h):
                            hashes.add(h)
                        else:
                            bad = True
            except (ValueError, AttributeError):
                bad = True
        if not seen or (seen and not hashes):
            bad = True
        if len(hashes) > 1:
            out["conflicting_marker_row"].append(row["id"])
            blocker_ids.add(row["id"])
            continue
        if bad:
            out["unparseable_marker_row"].append(row["id"])
            blocker_ids.add(row["id"])
            continue
        if hashes and not hashes.issubset(journal_hashes):
            out["marker_without_journal_reservation"].append(row["id"])
            blocker_ids.add(row["id"])
            continue
        if legacy:
            blocker_ids.add(row["id"])
            continue
        out["ok_87"] += 1
    out["blocker_ids"] = sorted(blocker_ids)
    out["blockers"] = len(blocker_ids)
    return out

if __name__ == "__main__":
    rows = json.load(open(sys.argv[1]))
    journal = set(json.load(open(sys.argv[2])))
    print(json.dumps(classify(rows, journal), indent=1, sort_keys=True))
