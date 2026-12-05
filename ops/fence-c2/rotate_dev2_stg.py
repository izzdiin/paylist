import re, secrets, subprocess, sys

pw = secrets.token_hex(24)
subprocess.run(
    ["mysql", "-e", f"ALTER USER 'dev2_stg'@'%' IDENTIFIED BY '{pw}'; FLUSH PRIVILEGES;"],
    check=True,
)
p = "/usr/local/app/deV2/.env"
s = open(p).read()
s = re.sub(r"^DB_USERNAME=.*$", "DB_USERNAME=dev2_stg", s, flags=re.M)
s = re.sub(r"^DB_PASSWORD=.*$", "DB_PASSWORD=" + pw, s, flags=re.M)
open(p, "w").write(s)
print("env staging: DB_USERNAME/PASSWORD diganti ke dev2_stg (nilai tidak dicetak)")
