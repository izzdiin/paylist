#!/usr/bin/env python3
# Audit49 WG staging deploy: backup luar webroot, alihan pola Audit48,
# hapus endpoint terhapus produksi, patch Tripay/promo/komentar.
import hashlib, os, re, shutil, subprocess, sys

HTML = "/usr/local/app/app-warganet-staging/html"
BK = "/usr/local/app/app-warganet-staging/backup-audit49-20261213"
NEW = "/tmp/a49-wg-new"

# berkas bertoken literal: hash saja, tanpa backup utuh
HASH_ONLY = ["cust/save.php", "finance/bill_wa.php",
             "finance/bill_addproforma+wa.php", "member/login_otp.php",
             "member/index.php", "member/index_promonotif.php",
             "member/index_trafik.php", "hotspot-review.rsc"]
FULL_BAK = ["cron/status-fonnte.php", "cron/wa_isolir.php",
            "cron/wa-paid.php", "cron/wa-unpaid.php",
            "task/servicechange.php", "payment/Tripay.php",
            "paylist/effect_outbox.php"]
DELETE = ["cron/status-fonnte.php", "cron/wa_isolir.php",
          "cron/wa-paid.php", "cron/wa-unpaid.php", "cust/save.php",
          "finance/bill_wa.php", "finance/bill_addproforma+wa.php",
          "hotspot-review.rsc"]

os.makedirs(BK, exist_ok=True)
os.chmod(BK, 0o700)
manifest = []
for rel in HASH_ONLY + FULL_BAK:
    p = os.path.join(HTML, rel)
    if not os.path.exists(p):
        manifest.append(f"ABSENT {rel}")
        continue
    h = hashlib.sha256(open(p, "rb").read()).hexdigest()
    manifest.append(f"{h}  {rel}")
    if rel in FULL_BAK:
        dst = os.path.join(BK, rel.replace("/", "__") + ".bak")
        shutil.copyfile(p, dst)
        os.chmod(dst, 0o600)
open(os.path.join(BK, "MANIFEST-sha256.txt"), "w").write("\n".join(manifest) + "\n")
os.chmod(os.path.join(BK, "MANIFEST-sha256.txt"), 0o600)
print("backup:", BK)
for m in manifest:
    print(" ", m)

# 1) berkas baru servicechange + login_otp
for rel in ["task/servicechange.php", "member/login_otp.php"]:
    dst = os.path.join(HTML, rel)
    shutil.copyfile(os.path.join(NEW, rel), dst)
    os.chmod(dst, 0o644)
    print("installed", rel)

# 2) Tripay bedah
p = os.path.join(HTML, "payment/Tripay.php")
s = open(p).read()
orig = s
# signature timing-safe
s = s.replace("if ($callbackSignature != $signature) {",
              "if (!hash_equals($signature, (string)$callbackSignature)) {")
# non-PAID tidak boleh menurunkan status PAID (callback ganda/terlambat)
s = s.replace("SET \" . addslashes($this->field_status) . \" = 'UNPAID' WHERE \"",
              "SET \" . addslashes($this->field_status) . \" = 'UNPAID' WHERE \" . addslashes($this->field_status) . \" <> 'PAID' AND \"")
s = s.replace("SET \" . addslashes($this->field_status) . \" = 'EXPIRED' WHERE \"",
              "SET \" . addslashes($this->field_status) . \" = 'EXPIRED' WHERE \" . addslashes($this->field_status) . \" <> 'PAID' AND \"")
s = s.replace("SET \" . addslashes($this->field_status) . \" = 'FAILED' WHERE \"",
              "SET \" . addslashes($this->field_status) . \" = 'FAILED' WHERE \" . addslashes($this->field_status) . \" <> 'PAID' AND \"")
s = s.replace("SET \" . addslashes($this->field_status) . \" = 'REFUND' WHERE \"",
              "SET \" . addslashes($this->field_status) . \" = 'REFUND' WHERE \" . addslashes($this->field_status) . \" <> 'PAID' AND \"")
# idempotensi PAID: cek status payment + pemasukan sebelum apply ulang
anchor = """                } elseif ($data->status == 'PAID') {
                    $merchantRef = $this->dbH->escape_string(addslashes($data->merchant_ref));"""
guard = """                } elseif ($data->status == 'PAID') {
                    $merchantRef = $this->dbH->escape_string(addslashes($data->merchant_ref));
                    // Audit49: callback PAID ganda tidak meng-apply ulang
                    // (masa_aktif/poin/pemasukan/saldo tidak digandakan).
                    $cekSudah = $this->dbH->query("SELECT status FROM " . addslashes($this->tabel_trans) . " WHERE " . addslashes($this->field_kodetrans) . " = '" . $merchantRef . "' LIMIT 1");
                    $cekMasuk = $this->dbH->query("SELECT id FROM pemasukan WHERE idtrx = '" . $merchantRef . "' LIMIT 1");
                    if (($cekSudah && $cekSudah->num_rows > 0 && $cekSudah->fetch_assoc()['status'] === 'PAID')
                        || ($cekMasuk && $cekMasuk->num_rows > 0)) {
                        $result['success'] = true;
                        $result['duplicate'] = true;
                        return json_encode($result, JSON_PRETTY_PRINT);
                    }"""
assert anchor in s, "anchor PAID tidak ditemukan"
s = s.replace(anchor, guard, 1)
# buang query tokenwa + gerbang num_rows, host wawarga + stub loopback,
# timeout terbatas, guard isset code
s = re.sub(r"\$sqlToken\s*=.*?\$token\s*=\s*\$rowToken\[[^\]]+\];\s*",
           "// Audit49: query token lama dibuang (Audit48).\n                                    ", s, flags=re.S)
s = s.replace("CURLOPT_URL => 'https://wa.netter.my.id/send/message',",
              "CURLOPT_URL => (preg_match('#^http://127\\.0\\.0\\.1:\\d+/send/message$#', (string)getenv('A49_WA_GATEWAY_URL')) ? getenv('A49_WA_GATEWAY_URL') : 'https://wawarga.netter.my.id/send/message'),")
s = s.replace("CURLOPT_TIMEOUT => 0,", "CURLOPT_CONNECTTIMEOUT => 5,\n                                        CURLOPT_TIMEOUT => 10,")
s = s.replace("if ($res['code'] === 'SUCCESS') {",
              "if (is_array($res) && isset($res['code']) && $res['code'] === 'SUCCESS') {")
# tutup kurung gerbang tokenwa lama: blok WA diakhiri "}\n                            }\n" sebelum require router
s = s.replace("""                                    }
                                }
                            }
                                                       
                            require_once('../router/routeros_api.class.php');""",
              """                                    }
                            }
                            require_once('../router/routeros_api.class.php');""")
assert "tokenwa" not in s.lower(), "tokenwa masih ada di Tripay"
assert "wa.netter.my.id/send" not in s, "host WA lama masih ada"
assert "wawarga.netter.my.id" in s
open(p, "w").write(s)
os.chmod(p, 0o644)
print("patched payment/Tripay.php bytes", len(orig), "->", len(s))

# 3) promo tautan bertoken -> '#'
for rel in ["member/index.php", "member/index_promonotif.php", "member/index_trafik.php"]:
    p = os.path.join(HTML, rel)
    if not os.path.exists(p):
        print("absent", rel); continue
    s = open(p, errors="replace").read()
    s2 = re.sub(r"https?://api\.fonnte\.com[^\s\"'<>]*", "#", s)
    s2 = re.sub(r"(?i)fonnte", "gateway", s2)
    if s2 != s:
        open(p, "w").write(s2)
        os.chmod(p, 0o644)
    print("promo", rel, "changed" if s2 != s else "unchanged")

# 4) komentar effect_outbox menyebut berkas cron terhapus
p = os.path.join(HTML, "paylist/effect_outbox.php")
s = open(p).read()
s2 = s.replace("cron/status.php + cron/status-fonnte.php +", "cron/status.php +")
if s2 != s:
    open(p, "w").write(s2)
    os.chmod(p, 0o644)
print("effect_outbox comment", "changed" if s2 != s else "unchanged")

# 5) hapus endpoint yang dihapus di produksi Audit48
for rel in DELETE:
    p = os.path.join(HTML, rel)
    if os.path.exists(p):
        os.remove(p)
        print("deleted", rel)
    else:
        print("already absent", rel)

# verifikasi
for rel in ["task/servicechange.php", "member/login_otp.php",
            "payment/Tripay.php", "member/index.php",
            "member/index_promonotif.php", "member/index_trafik.php",
            "paylist/effect_outbox.php"]:
    r = subprocess.run(["docker", "exec", "warganet-staging", "php", "-l",
                        "/var/www/html/" + rel], capture_output=True, text=True)
    print(r.stdout.strip() or r.stderr.strip())
    if r.returncode != 0:
        sys.exit(1)
r = subprocess.run(["docker", "exec", "warganet-staging", "sh", "-c",
                    "grep -R -I -l -i -E 'fonnte|tokenwa' /var/www/html 2>/dev/null; echo total=$(grep -R -I -l -i -E 'fonnte|tokenwa' /var/www/html 2>/dev/null | wc -l)"],
                   capture_output=True, text=True)
print("grep fonnte|tokenwa staging:\n" + r.stdout)
print("DEPLOY-WG-SELESAI")
