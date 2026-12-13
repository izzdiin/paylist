#!/usr/bin/env python3
import os, re, shutil, subprocess, sys
HTML = "/usr/local/app/app-warganet-staging/html"
BK = "/usr/local/app/app-warganet-staging/backup-audit49-20261213"
src = os.path.join(BK, "payment__Tripay.php.bak")
s = open(src).read()
orig = s
s = s.replace("if ($callbackSignature != $signature) {",
              "if (!hash_equals($signature, (string)$callbackSignature)) {")
for st in ["UNPAID", "EXPIRED", "FAILED", "REFUND"]:
    s = s.replace("SET \" . addslashes($this->field_status) . \" = '%s' WHERE \"" % st,
                  "SET \" . addslashes($this->field_status) . \" = '%s' WHERE \" . addslashes($this->field_status) . \" <> 'PAID' AND \"" % st)
anchor = """                } elseif ($data->status == 'PAID') {
                    $merchantRef = $this->dbH->escape_string(addslashes($data->merchant_ref));"""
guard = anchor + """
                    // Audit49: callback PAID ganda tidak meng-apply ulang.
                    $cekSudah = $this->dbH->query("SELECT status FROM " . addslashes($this->tabel_trans) . " WHERE " . addslashes($this->field_kodetrans) . " = '" . $merchantRef . "' LIMIT 1");
                    $cekMasuk = $this->dbH->query("SELECT id FROM pemasukan WHERE idtrx = '" . $merchantRef . "' LIMIT 1");
                    if (($cekSudah && $cekSudah->num_rows > 0 && $cekSudah->fetch_assoc()['status'] === 'PAID')
                        || ($cekMasuk && $cekMasuk->num_rows > 0)) {
                        $result['success'] = true;
                        $result['duplicate'] = true;
                        return json_encode($result, JSON_PRETTY_PRINT);
                    }"""
assert anchor in s
s = s.replace(anchor, guard, 1)
# buang blok query tokenwa + gerbang if-nya (termasuk kurung buka)
pat = re.compile(r"[ \t]*\$sqlToken\s*=.*?\$token\s*=\s*\$rowToken\[[^\]]+\];\n", re.S)
s, n = pat.subn("                                    // Audit49: query token lama dibuang (Audit48).\n", s)
assert n == 1, n
s = s.replace("CURLOPT_URL => 'https://wa.netter.my.id/send/message',",
              "CURLOPT_URL => (preg_match('#^http://127\\.0\\.0\\.1:\\d+/send/message$#', (string)getenv('A49_WA_GATEWAY_URL')) ? getenv('A49_WA_GATEWAY_URL') : 'https://wawarga.netter.my.id/send/message'),")
s = s.replace("CURLOPT_TIMEOUT => 0,", "CURLOPT_CONNECTTIMEOUT => 5,\n                                        CURLOPT_TIMEOUT => 10,")
s = s.replace("if ($res['code'] === 'SUCCESS') {",
              "if (is_array($res) && isset($res['code']) && $res['code'] === 'SUCCESS') {")
# buang SATU kurung tutup gerbang tokenwa: pola sebelum require router
pat2 = re.compile(r"(\n[ \t]*\}\n)[ \t]*\}\n([ \t]*\}\n)([ \t]*\n[ \t]*require_once\('\.\./router/routeros_api\.class\.php'\);)")
s, n = pat2.subn(r"\1\2\3", s)
print("brace removal:", n)
assert "tokenwa" not in s.lower()
assert "wa.netter.my.id/send" not in s
tmp = "/tmp/a49-Tripay.php"
open(tmp, "w").write(s)
subprocess.run(["docker", "cp", tmp, "warganet-staging:/tmp/a49-Tripay.php"], check=True)
r = subprocess.run(["docker", "exec", "warganet-staging", "php", "-l", "/tmp/a49-Tripay.php"],
                   capture_output=True, text=True)
print(r.stdout, r.stderr)
if r.returncode != 0:
    # tampilkan konteks sekitar require router untuk diagnosis (tanpa rahasia)
    lines = s.splitlines()
    for i, l in enumerate(lines):
        if "routeros_api" in l:
            for j in range(max(0, i - 12), min(len(lines), i + 3)):
                print(j + 1, lines[j][:160])
    sys.exit(1)
dst = os.path.join(HTML, "payment/Tripay.php")
shutil.copyfile(tmp, dst)
os.chmod(dst, 0o644)
print("Tripay installed bytes", len(orig), "->", len(s))
for rel in ["task/servicechange.php", "member/login_otp.php", "payment/Tripay.php",
            "member/index.php", "member/index_promonotif.php",
            "member/index_trafik.php", "paylist/effect_outbox.php"]:
    r = subprocess.run(["docker", "exec", "warganet-staging", "php", "-l", "/var/www/html/" + rel],
                       capture_output=True, text=True)
    print((r.stdout or r.stderr).strip())
r = subprocess.run(["docker", "exec", "warganet-staging", "sh", "-c",
                    "grep -R -I -l -i -E 'fonnte|tokenwa' /var/www/html 2>/dev/null; echo total=$(grep -R -I -l -i -E 'fonnte|tokenwa' /var/www/html 2>/dev/null | wc -l); ls -l /var/www/html/task/servicechange.php /var/www/html/member/login_otp.php /var/www/html/payment/Tripay.php"],
                   capture_output=True, text=True)
print(r.stdout)
print("TRIPAY-FIX-SELESAI")
