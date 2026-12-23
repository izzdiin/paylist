#!/usr/bin/env python3
"""Audit91 CLI: config otoritas v3 staging iso dari env.

Executor warganet, journal_anchor_provisioned argumen
(0 saat genesis init, 1 sesudah pin identitas), web_identity
uid1002/gid1006 disjoint operator Izzudin uid1000 / backup
Ridwan uid1001 / grup authority 1005, 2 host DB TLS
terpisah, RO/writer scoped REQUIRE SSL per skema, dialect
paylist/qris. Secret hanya environment, tidak dicetak.
Usage: audit91-cli-gen-config.py <out> <enabled 0|1>
       <dest_wg 0|1> <dest_v2 0|1> <fault 0|1>
       <jdev> <jino> <genesis> <ldev> <lino>
"""
import json
import os
import sys

out = sys.argv[1]
enabled = sys.argv[2] == "1"
dest_wg = sys.argv[3] == "1"
dest_v2 = sys.argv[4] == "1"
fault = sys.argv[5] == "1"
jdev, jino, genesis, ldev, lino = sys.argv[6:11]
provisioned = len(sys.argv) > 11 and sys.argv[11] == "1"


def billing(schema, server_id, hostname, other, account, dialect,
            host, ro_user, ro_pw, wr_user, wr_pw, ca):
    blk = lambda user, pw: {
        "host": host, "port": 3306, "user": user, "password": pw,
        "connect_timeout_seconds": 3, "require_tls": True,
        "ssl_ca": ca, "ssl_verify_host": host,
    }
    return {
        "schema": schema, "server_id": server_id, "hostname": hostname,
        "other": other, "account": account, "dialect": dialect,
        "ro": blk(ro_user, ro_pw), "writer": blk(wr_user, wr_pw),
    }


cfg = {
    "version": 3,
    "environment": "staging",
    "authority_id": "audit91-cli-staging-executor-host-only",
    "release_enabled": enabled,
    "journal_anchor_provisioned": provisioned,
    "shared_filesystem": True,
    "allow_fault_injection": fault,
    "trusted_owner_uid": 1000,
    "trusted_group_gid": 1005,
    "web_identity": {"uid": 1002, "gid": 1006},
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
            "a91_wg_iso", 9001, "a91-db-wg", "v2new",
            "warganet", "paylist", "172.26.0.98",
            "a91_ro_wg", os.environ["A91_RO_WG_PW"],
            "a91_writer_wg", os.environ["A91_WR_WG_PW"],
            "/srv/a91/authority/ca-wg.pem"),
        "v2new": billing(
            "a91_v2_iso", 9002, "a91-db-v2", "warganet",
            "netter-shopeepay", "qris", "172.26.0.99",
            "a91_ro_v2", os.environ["A91_RO_V2_PW"],
            "a91_writer_v2", os.environ["A91_WR_V2_PW"],
            "/srv/a91/authority/ca-v2.pem"),
    },
}
with open(out, "w") as f:
    json.dump(cfg, f, indent=2)
    f.write("\n")
os.chmod(out, 0o600)
print("config ditulis (secret tidak dicetak)")
