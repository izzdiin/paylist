#!/usr/bin/env python3
"""Audit90-A: generate config otoritas v3 staging iso dari env.

Bentuk validator release_authority.php audit90: web_identity
uid1002/gid1006 disjoint operator Izzudin uid1000 / backup
Ridwan uid1001 / trusted_owner 1000 / grup authority 1005.
Satu host DB iso TLS, dua skema (wg paylist + v2 qris),
RO/writer scoped REQUIRE SSL per skema. Secret hanya dari
environment, tidak dicetak.
Usage: audit90-gen-config.py <out> <release_enabled 0|1>
       <dest_warganet 0|1> <dest_v2new 0|1>
       <journal_dev> <journal_ino> <genesis_sha>
       <lock_dev> <lock_ino> [web_uid] [web_gid]
"""
import json
import os
import sys

out = sys.argv[1]
enabled = sys.argv[2] == "1"
dest_wg = sys.argv[3] == "1"
dest_v2 = sys.argv[4] == "1"
jdev, jino, genesis, ldev, lino = sys.argv[5:10]
web_uid = int(sys.argv[10]) if len(sys.argv) > 10 else 1002
web_gid = int(sys.argv[11]) if len(sys.argv) > 11 else 1006
HOST = "172.25.0.90"


def billing(schema, other, account, dialect, ro_user, ro_pw, wr_user, wr_pw):
    blk = lambda user, pw: {
        "host": HOST, "port": 3306, "user": user, "password": pw,
        "connect_timeout_seconds": 3, "require_tls": True,
        "ssl_ca": "/srv/a90/authority/ca.pem", "ssl_verify_host": HOST,
    }
    return {
        "schema": schema, "server_id": 9001, "hostname": "a90-db",
        "other": other, "account": account, "dialect": dialect,
        "ro": blk(ro_user, ro_pw), "writer": blk(wr_user, wr_pw),
    }


cfg = {
    "version": 3,
    "environment": "staging",
    "authority_id": "audit90-staging-executor-host-only",
    "release_enabled": enabled,
    "shared_filesystem": True,
    "allow_fault_injection": False,
    "trusted_owner_uid": 1000,
    "trusted_group_gid": 1005,
    "web_identity": {"uid": web_uid, "gid": web_gid},
    "executor_billing": "warganet",
    "destination_release_enabled": {"warganet": dest_wg, "v2new": dest_v2},
    "lock_path": "/srv/a90/authority/release.lock",
    "audit_log_path": "/srv/a90/authority/cross-audit.jsonl",
    "journal_identity": {"device": int(jdev), "inode": int(jino),
                         "genesis_sha256": genesis},
    "lock_identity": {"device": int(ldev), "inode": int(lino)},
    "lock_timeout_seconds": 5,
    "actors": {"operator": "Izzudin", "backup": "Ridwan"},
    "cli_actor_uids": {"Izzudin": [1000], "Ridwan": [1001]},
    "active_role": "operator",
    "billings": {
        "warganet": billing(
            "a90_wg_iso", "v2new", "warganet", "paylist",
            "a90_ro_wg", os.environ["A90_RO_WG_PW"],
            "a90_writer_wg", os.environ["A90_WR_WG_PW"]),
        "v2new": billing(
            "a90_v2_iso", "warganet", "netter-shopeepay", "qris",
            "a90_ro_v2", os.environ["A90_RO_V2_PW"],
            "a90_writer_v2", os.environ["A90_WR_V2_PW"]),
    },
}
with open(out, "w") as f:
    json.dump(cfg, f, indent=2)
    f.write("\n")
os.chmod(out, 0o600)
print("config ditulis (secret tidak dicetak)")
