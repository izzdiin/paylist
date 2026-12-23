#!/usr/bin/env python3
"""Audit115-A: config otoritas final restricted iso dari env.
Adaptasi gen-config audit106 (fixture A106): executor WG,
operator Izzudin uid1000, backup Ridwan uid1001, web
uid1002/gid1006 disjoint, RO/writer restricted REQUIRE SSL
per billing (bukan principal legacy/stub), TLS verify host
172.20.0.11/.12, skema a115_wg_iso/deV2 server_id 11501/1.
Secret hanya environment, tidak dicetak.
Usage: gen-config-a115.py <out> <enabled> <dest_wg> <dest_v2>
       <fault> <jdev> <jino> <genesis> <ldev> <lino>
       [bootstrap_genesis|established]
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
prov_mode = sys.argv[11] if len(sys.argv) > 11 else "bootstrap_genesis"
AUTH = "audit115a-target-staging-executor-host-only"


def billing(schema, server_id, hostname, other, account, dialect,
            host, ro_user, ro_pw, wr_user, wr_pw, ca, providers,
            provider_packages):
    blk = lambda user, pw: {
        "host": host, "port": 3306, "user": user, "password": pw,
        "connect_timeout_seconds": 3, "require_tls": True,
        "ssl_ca": ca, "ssl_verify_host": host,
    }
    return {
        "schema": schema, "server_id": server_id, "hostname": hostname,
        "other": other, "account": account, "dialect": dialect,
        "providers": providers,
        "provider_packages": provider_packages,
        "ro": blk(ro_user, ro_pw), "writer": blk(wr_user, wr_pw),
    }


cfg = {
    "version": 3,
    "environment": "staging",
    "authority_id": AUTH,
    "release_enabled": enabled,
    "journal_anchor_provisioned": enabled,
    "shared_filesystem": True,
    "allow_fault_injection": fault,
    "trusted_owner_uid": 1000,
    "trusted_group_gid": 1005,
    "web_identity": {"uid": 1002, "gid": 1006},
    "executor_billing": "warganet",
    "destination_release_enabled": {"warganet": dest_wg, "v2new": dest_v2},
    "lock_path": "/srv/a115/authority/release.lock",
    "audit_log_path": "/srv/a115/authority/cross-audit.jsonl",
    "journal_identity": {"device": int(jdev), "inode": int(jino),
                         "genesis_sha256": genesis},
    "lock_identity": {"device": int(ldev), "inode": int(lino)},
    "lock_timeout_seconds": 5,
    "actors": {"operator": "Izzudin", "backup": "Ridwan"},
    "cli_actor_uids": {"Izzudin": [1000], "Ridwan": [1001]},
    "active_role": "operator",
    "billings": {
        "warganet": billing(
            "a115_wg_iso", 11501, "a115a-db-wg", "v2new",
            "warganet", "paylist", "172.20.0.11",
            "a106_ro_wg", os.environ["A106_RO_WG_PW"],
            "a106_writer_wg", os.environ["A106_WR_WG_PW"],
            "/srv/a115/authority/ca-wg.pem",
            ["gopay", "lainnya"],
            {"gopay": ["com.gojek.gopaymerchant"], "lainnya": []}),
        "v2new": billing(
            "deV2", 1, "a115a-db-v2", "warganet",
            "netter-shopeepay", "qris", "172.20.0.12",
            "a106_ro_v2", os.environ["A106_RO_V2_PW"],
            "a106_writer_v2", os.environ["A106_WR_V2_PW"],
            "/srv/a115/authority/ca-v2.pem",
            ["shopeepay", "gopay", "lainnya"],
            {"shopeepay": ["com.shopeepay.merchant.id"],
             "gopay": ["com.gojek.gopaymerchant"], "lainnya": []}),
    },
    "checkpoint": {
        "url": "http://172.20.0.1:18999",
        "allow_http_staging": True,
        "key_file": "/srv/a115/authority/checkpoint.key",
        "timeout_seconds": 3,
        "provisioning": {
            "mode": prov_mode,
            "provision_id": "prov-a115a-integrated-01",
            "authority_id": AUTH,
            "genesis_sha256": genesis,
        },
    },
}
with open(out, "w") as f:
    json.dump(cfg, f, indent=2)
    f.write("\n")
os.chmod(out, 0o600)
print("config final restricted ditulis (secret tidak dicetak)")
