#!/usr/bin/env python3
"""Audit92 staging: read-only legacy marker 85/86 inventory classifier.

Input: rows exported by marker_inventory.sql (id, dedupe_key,
apply_note, payload_json) + journal origin_hash set. Output: counts
and ids only (no payload/PII). No DB writes anywhere in this tool.

Finding it encodes: audit91 divergence scan matches 85/86
handoff-closed notes and 85/86 payload keys but then requires the
audit87 note format, so any real 85/86 closed marker BLOCKs the
scan as legacy-unparseable; and dedupe 'audit85-handoff:' is not in
the scan WHERE at all, so such a row is invisible unless its note
or payload also matches. Inventory must enumerate both.
"""
import json, re, sys

NOTE_8586 = re.compile(r"^audit(85|86) handoff-closed:")
NOTE_87 = re.compile(r"^audit87 handoff-closed: origin_hash=([0-9a-f]{64})")
PENDING = re.compile(r"^audit87 origin-pending: origin_hash=([0-9a-f]{64})")
DEDUPE = re.compile(r"^audit(85|86|87)-handoff:([0-9a-f]{64})$")

def classify(rows, journal_hashes):
    out = {"legacy_closed_note_85_86": [], "payload_85_86": [],
           "dedupe_85_unscanned": [], "dedupe_86": [],
           "marker_without_journal_reservation": [],
           "unparseable_marker_row": [], "ok_87": 0}
    for row in rows:
        note = row.get("apply_note") or ""
        dedupe = row.get("dedupe_key") or ""
        payload = row.get("payload_json") or ""
        hashes = set()
        seen = False
        if NOTE_8586.match(note):
            out["legacy_closed_note_85_86"].append(row["id"]); seen = True
            m = re.search(r"origin_hash=([0-9a-f]{64})", note)
            if m: hashes.add(m.group(1))
        for m in (NOTE_87.match(note), PENDING.match(note)):
            if m: hashes.add(m.group(1)); seen = True
        dm = DEDUPE.match(dedupe)
        if dm:
            seen = True; hashes.add(dm.group(2))
            if dm.group(1) == "85":
                out["dedupe_85_unscanned"].append(row["id"])
            elif dm.group(1) == "86":
                out["dedupe_86"].append(row["id"])
        elif re.match(r"^audit(85|86|87)-handoff:", dedupe):
            out["unparseable_marker_row"].append(row["id"]); seen = True
        if "audit85_handoff" in payload or "audit86_handoff" in payload:
            out["payload_85_86"].append(row["id"]); seen = True
            try:
                doc = json.loads(payload)
                link = doc.get("audit85_handoff") or doc.get("audit86_handoff") or {}
                if re.fullmatch(r"[0-9a-f]{64}", str(link.get("origin_hash", ""))):
                    hashes.add(link["origin_hash"])
            except (ValueError, AttributeError):
                out["unparseable_marker_row"].append(row["id"])
        if not seen:
            out["unparseable_marker_row"].append(row["id"])
        elif hashes and not hashes.issubset(journal_hashes):
            out["marker_without_journal_reservation"].append(row["id"])
        elif seen and hashes and row["id"] not in out["unparseable_marker_row"] \
                and not (NOTE_8586.match(note) or dm and dm.group(1) in "85 86".split()
                           or "audit85_handoff" in payload
                           or "audit86_handoff" in payload):
            out["ok_87"] += 1
    out["blockers"] = sum(len(out[k]) for k in
        ("legacy_closed_note_85_86", "dedupe_85_unscanned",
         "marker_without_journal_reservation", "unparseable_marker_row"))
    return out

if __name__ == "__main__":
    rows = json.load(open(sys.argv[1]))
    journal = set(json.load(open(sys.argv[2])))
    print(json.dumps(classify(rows, journal), indent=1, sort_keys=True))
