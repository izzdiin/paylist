#!/usr/bin/env python3
"""Audit88: generate config otoritas staging iso dari env.
Secret hanya dari environment proses, tidak dicetak.
Usage: audit88-gen-config.py <out> <release_enabled 0|1>
       <journal_dev> <journal_ino> <genesis_sha> <lock_dev> <lock_ino>
"""
import json
import os
import sys

out = sys.argv[1]
enabled = sys.argv[2] == "1"
jdev, jino, genesis, ldev, lino = sys.argv[3:8]


def billing(schema, server_id, hostname, other, host, ro_user, ro_pw,
            wr_user, wr_pw, ca):
    return {
        "schema": schema,
        "server_id": server_id,
        "hostname": hostname,
        "other": other,
        "account": "warganet",
        "ro": {"host": host, "port": 3306, "user": ro_user,
               "password": ro_pw, "connect_timeout_seconds": 3,
               "require_tls": True, "ssl_ca": ca,
               "ssl_verify_host": host},
        "writer": {"host": host, "port": 3306, "user": wr_user,
                   "password": wr_pw, "connect_timeout_seconds": 3,
                   "require_tls": True, "ssl_ca": ca,
                   "ssl_verify_host": host},
    }


cfg = {
    "version": 3,
    "environment": "staging",
    "authority_id": "audit88-staging-executor-host-only",
    "release_enabled": enabled,
    "shared_filesystem": enabled,
    "allow_fault_injection": False,
    "trusted_owner_uid": 1000,
    "trusted_group_gid": 1005,
    "executor_billing": "warganet",
    "destination_release_enabled": {"warganet": True, "v2new": True},
    "lock_path": "/srv/a88/authority/release.lock",
    "audit_log_path": "/srv/a88/authority/cross-audit.jsonl",
    "journal_identity": {"device": int(jdev), "inode": int(jino),
                         "genesis_sha256": genesis},
    "lock_identity": {"device": int(ldev), "inode": int(lino)},
    "lock_timeout_seconds": 2,
    "actors": {"operator": "Izzudin", "backup": "Ridwan"},
    "cli_actor_uids": {"Izzudin": [1000], "Ridwan": [1001]},
    "active_role": "operator",
    "billings": {
        "warganet": billing(
            "a88_wg_iso", 8801, "a88-db-wg", "v2new", "172.22.0.98",
            "a88_ro_wg", os.environ["A88_RO_WG_PW"],
            "a88_writer_wg", os.environ["A88_WR_WG_PW"],
            "/srv/a88/authority/ca-wg.pem"),
        "v2new": billing(
            "a88_v2_iso", 8802, "a88-db-v2", "warganet", "172.22.0.99",
            "a88_ro_v2", os.environ["A88_RO_V2_PW"],
            "a88_writer_v2", os.environ["A88_WR_V2_PW"],
            "/srv/a88/authority/ca-v2.pem"),
    },
}
with open(out, "w") as f:
    json.dump(cfg, f, indent=2)
os.chmod(out, 0o600)
print("config ditulis (secret tidak dicetak)")
