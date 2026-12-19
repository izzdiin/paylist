#!/usr/bin/env python3
"""Audit90-B finaltree: generate config otoritas v3 staging iso dari env.

Bentuk persis validator paylist_release_authority_config() v3
(release_authority.php audit90): actors, cli_actor_uids disjoint,
journal_identity/lock_identity terpin, authority_id,
shared_filesystem, destination_release_enabled, nested ro/writer,
schema/server_id/hostname/account/dialect/other per billing,
ssl_ca/ssl_verify_host, trusted_owner_uid/trusted_group_gid.
Tidak ada kunci datar gaya contoh audit88 yang salah bentuk.

Semantik shared_filesystem=true dalam model executor-host-only:
semua proses di host eksekutor (operator/backup) berbagi filesystem
journal/lock yang sama DI HOST EKSEKUTOR. Bukan shared FS antar-host,
bukan lock terdistribusi; host non-eksekutor tanpa provisi fail-closed.

Dialect/account per billing: warganet=paylist/warganet,
v2new=qris/netter-shopeepay (qris_evidence_account()).
Secret hanya dari environment proses, tidak dicetak.
Usage: audit89-gen-config.py <out> <release_enabled 0|1>
       <dest_warganet 0|1> <dest_v2new 0|1> <allow_fault 0|1>
       <journal_dev> <journal_ino> <genesis_sha> <lock_dev> <lock_ino>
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


def billing(schema, server_id, hostname, other, account, dialect,
            host, ro_user, ro_pw, wr_user, wr_pw, ca):
    return {
        "schema": schema,
        "server_id": server_id,
        "hostname": hostname,
        "other": other,
        "account": account,
        "dialect": dialect,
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
    "authority_id": "audit90-finaltree-staging-executor-host-only",
    "release_enabled": enabled,
    "shared_filesystem": True,
    "allow_fault_injection": fault,
    "trusted_owner_uid": 1000,
    "trusted_group_gid": 1005,
    "executor_billing": "warganet",
    "destination_release_enabled": {"warganet": dest_wg, "v2new": dest_v2},
    "lock_path": "/srv/a90ft/authority/release.lock",
    "audit_log_path": "/srv/a90ft/authority/cross-audit.jsonl",
    "journal_identity": {"device": int(jdev), "inode": int(jino),
                         "genesis_sha256": genesis},
    "lock_identity": {"device": int(ldev), "inode": int(lino)},
    "lock_timeout_seconds": 5,
    "actors": {"operator": "Izzudin", "backup": "Ridwan"},
    "cli_actor_uids": {"Izzudin": [1000], "Ridwan": [1001]},
    "active_role": "operator",
    "billings": {
        "warganet": billing(
            "a90ft_wg_iso", 9001, "a90ft-db-wg", "v2new",
            "warganet", "paylist", "172.24.0.98",
            "a90ft_ro_wg", os.environ["A90FT_RO_WG_PW"],
            "a90ft_writer_wg", os.environ["A90FT_WR_WG_PW"],
            "/srv/a90ft/authority/ca-wg.pem"),
        "v2new": billing(
            "a90ft_v2_iso", 9002, "a90ft-db-v2", "warganet",
            "netter-shopeepay", "qris", "172.24.0.99",
            "a90ft_ro_v2", os.environ["A90FT_RO_V2_PW"],
            "a90ft_writer_v2", os.environ["A90FT_WR_V2_PW"],
            "/srv/a90ft/authority/ca-v2.pem"),
    },
}
with open(out, "w") as f:
    json.dump(cfg, f, indent=2)
    f.write("\n")
os.chmod(out, 0o600)
print("config ditulis (secret tidak dicetak)")
