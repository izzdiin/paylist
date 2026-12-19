#!/usr/bin/env python3
"""Audit91-anchor-A: generate config otoritas v3 staging iso dari env.

Bentuk validator release_authority.php audit91-anchor: web_identity
uid1002/gid1006 disjoint operator Izzudin uid1000 / backup
Ridwan uid1001 / trusted_owner 1000 / grup authority 1005.
Satu host DB iso TLS, dua skema (wg paylist + v2 qris),
RO/writer scoped REQUIRE SSL per skema. Secret hanya dari
environment, tidak dicetak.
Usage: audit91-anchor-gen-config.py <out> <release_enabled 0|1>
       <dest_warganet 0|1> <dest_v2new 0|1>
       <journal_dev> <journal_ino> <genesis_sha>
       <lock_dev> <lock_ino> <anchor_provisioned 0|1>
"""
import json
import os
import sys

out = sys.argv[1]
enabled = sys.argv[2] == "1"
dest_wg = sys.argv[3] == "1"
dest_v2 = sys.argv[4] == "1"
jdev, jino, genesis, ldev, lino = sys.argv[5:10]
provisioned = len(sys.argv) > 10 and sys.argv[10] == "1"
web_uid, web_gid = 1002, 1006
HOST = "172.28.0.90"


def billing(schema, other, account, dialect, ro_user, ro_pw, wr_user, wr_pw):
    blk = lambda user, pw: {
        "host": HOST, "port": 3306, "user": user, "password": pw,
        "connect_timeout_seconds": 3, "require_tls": True,
        "ssl_ca": "/srv/a91/authority/ca.pem", "ssl_verify_host": HOST,
    }
    return {
        "schema": schema, "server_id": 9101, "hostname": "a91-db",
        "other": other, "account": account, "dialect": dialect,
        "ro": blk(ro_user, ro_pw), "writer": blk(wr_user, wr_pw),
    }


cfg = {
    "version": 3,
    "environment": "staging",
    "authority_id": "audit91-anchor-staging",
    "release_enabled": enabled,
    "journal_anchor_provisioned": provisioned,
    "shared_filesystem": True,
    "allow_fault_injection": False,
    "trusted_owner_uid": 1000,
    "trusted_group_gid": 1005,
    "web_identity": {"uid": web_uid, "gid": web_gid},
    "executor_billing": "warganet",
    "destination_release_enabled": {"warganet": dest_wg, "v2new": dest_v2},
    "lock_path": "/srv/a91/authority/release.lock",
    "audit_log_path": "/srv/a91/authority/cross-audit.jsonl",
    "journal_identity": {"device": int(jdev), "inode": int(jino),
                         "genesis_sha256": genesis},
    "lock_identity": {"device": int(ldev), "inode": int(lino)},
    "lock_timeout_seconds": 5,
    "actors": {"operator": "Izzudin", "backup": "Ridwan"},
    "cli_actor_uids": {"Izzudin": [1000], "Ridwan": [1001]},
    "active_role": "operator",
    "billings": {
        "warganet": billing(
            "a91_wg_iso", "v2new", "warganet", "paylist",
            "a91_ro_wg", os.environ["A91_RO_WG_PW"],
            "a91_writer_wg", os.environ["A91_WR_WG_PW"]),
        "v2new": billing(
            "a91_v2_iso", "warganet", "netter-shopeepay", "qris",
            "a91_ro_v2", os.environ["A91_RO_V2_PW"],
            "a91_writer_v2", os.environ["A91_WR_V2_PW"]),
    },
}
with open(out, "w") as f:
    json.dump(cfg, f, indent=2)
    f.write("\n")
os.chmod(out, 0o600)
print("config ditulis (secret tidak dicetak)")
