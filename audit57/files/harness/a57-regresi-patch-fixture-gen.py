import pathlib, re
root=pathlib.Path('/home/hatch/workspace/pl28d-work/mvp-p1/audit57-regresi-work/regresi')
BIRTH="2026-11-01 00:00:00"
def gen_wg(idvar,kodevar,amtvar):
    return f"    $db->query(\"INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES (${idvar},${kodevar},${amtvar},'alloc','{BIRTH}')\"); // audit57: generasi fixture sah sebelum event\n"
def gen_d2(idvar,kodevar,amtvar):
    return f"    $db->query(\"INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES (${idvar},${kodevar},${amtvar},'alloc','{BIRTH}')\"); // audit57: generasi fixture sah sebelum event\n"
wg_files=['wg/a34-harness-wg.php','wg/a35x-harness-wg.php','wg/a36d20-harness-wg.php','wg/a36d20-regress-x4c-harness-wg.php','wg/a41/harness-wg.php','wg/a42/harness-wg.php']
d2_files=['dev2/regress-d20/a36d20-harness-dev2.php','dev2/regress-x4c/a35x4c-harness-dev2.php','dev2/regress-a34/a34-harness-dev2.php','dev2/a41/harness-dev2.php','dev2/a42/harness-dev2.php']
for rel in wg_files+d2_files:
    p=root/rel; s=p.read_text(); orig=s
    # cleanup generations before fixture payment/proforma delete
    def repl_del(m):
        indent,table,cond=m.group(1),m.group(2),m.group(3)
        gen='paylist_allocation_generations' if table=='payment' else 'qris_allocation_generations'
        col='payment_id' if table=='payment' else 'proforma_id'
        return (f'{indent}$db->query("DELETE FROM {gen} WHERE {col} IN (SELECT id FROM {table} WHERE {cond})"); // audit57 cleanup generasi fixture\n'
                f'{indent}$db->query("DELETE FROM {table} WHERE {cond}");')
    s=re.sub(r'^([ ]*)\$db->query\("DELETE FROM (payment|proforma) WHERE ([^"]+)"\);', repl_del, s, flags=re.M)
    if rel in wg_files:
        # birth old on payment inserts
        s=re.sub(r"(INSERT INTO payment [^\n]*),NOW\(\)\)", r"\1,'"+BIRTH+"')", s)
    else:
        # proforma terbit old (only proforma inserts with CURDATE())
        lines=[]
        for L in s.splitlines(True):
            if 'INSERT INTO proforma' in L:
                L=L.replace('CURDATE()',"'2026-11-01'")
            lines.append(L)
        s=''.join(lines)
    p.write_text(s); print(rel,'changed',s!=orig)
# specific generation inserts
def sub(rel,old,new,count=0):
    p=root/rel; s=p.read_text(); assert old in s, (rel,old[:80]); p.write_text(s.replace(old,new,count if count else -1)); print('sub',rel)
# wg mkFixture generic payId
for rel in ['wg/a35x-harness-wg.php','wg/a36d20-harness-wg.php','wg/a36d20-regress-x4c-harness-wg.php']:
    sub(rel,"    $payId = (int)$db->insert_id;\n","    $payId = (int)$db->insert_id;\n"+gen_wg('payId','kode','amount'),1)
# a34 wg kode 251 both sites
sub('wg/a34-harness-wg.php',"$kode = 251; $db->query(\"UPDATE payment SET kode_unik=$kode WHERE id=$payId\");",
    "$kode = 251; $db->query(\"UPDATE payment SET kode_unik=$kode WHERE id=$payId\");\n    $db->query(\"INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($payId,251,\" . expNom($base,251) . \",'alloc','"+BIRTH+"')\"); // audit57 generasi fixture")
# a41/a42 mkPay
for rel in ['wg/a41/harness-wg.php','wg/a42/harness-wg.php']:
    old="""    if ($db->error) echo "mkPay err {$db->error}\\n";
    return (int)$db->insert_id;"""
    new="""    if ($db->error) echo "mkPay err {$db->error}\\n";
    $pid57 = (int)$db->insert_id;
    if ($kode !== null) $db->query("INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid57," . (int)$kode . "," . expNom($base,$kode) . ",'alloc','"""+BIRTH+"""')"); // audit57 generasi fixture sah
    return $pid57;"""
    sub(rel,old,new,1)
# a41 topup
sub('wg/a41/harness-wg.php',"        $pid = (int)$db->insert_id;\n        $log = mkLog",
    "        $pid = (int)$db->insert_id;\n        $db->query(\"INSERT INTO paylist_allocation_generations (payment_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid,141,$amountLog,'alloc','"+BIRTH+"')\"); // audit57 generasi topup fixture\n        $log = mkLog",1)
# dev2 mkFixture profId
for rel in ['dev2/regress-d20/a36d20-harness-dev2.php','dev2/regress-x4c/a35x4c-harness-dev2.php','dev2/regress-a34/a34-harness-dev2.php']:
    sub(rel,"    $profId = (int)$db->insert_id;\n","    $profId = (int)$db->insert_id;\n"+gen_d2('profId','kode','amount'))
# dev2 a41 mkProf (terbit param may be explicit old/new? default CURDATE replaced? terbitSql default CURDATE string in code not insert line)
p=root/'dev2/a41/harness-dev2.php'; s=p.read_text()
s=s.replace("$terbitSql = $terbit === null ? 'CURDATE()'","$terbitSql = $terbit === null ? \"'2026-11-01'\"")
old="""    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A41D-$suf','$router',$pel,'A41D Test','A41D-Profile',$base,$terbitSql,$base,'$status',$kodeSql)");
    return (int)$db->insert_id;"""
new="""    $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A41D-$suf','$router',$pel,'A41D Test','A41D-Profile',$base,$terbitSql,$base,'$status',$kodeSql)");
    $pid57 = (int)$db->insert_id;
    if ($kode !== null) $db->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid57," . (int)$kode . "," . expNom($base,$kode) . ",'alloc','"""+BIRTH+"""')"); // audit57 generasi fixture sah
    return $pid57;"""
assert old in s; p.write_text(s.replace(old,new)); print('a41d ok')
# dev2 a42 mkProf
p=root/'dev2/a42/harness-dev2.php'; s=p.read_text()
old="""    if ($db->error) echo "mkProf err {$db->error}\\n";
    return (int)$db->insert_id;"""
new="""    if ($db->error) echo "mkProf err {$db->error}\\n";
    $pid57 = (int)$db->insert_id;
    $db->query("INSERT INTO qris_allocation_generations (proforma_id,kode_unik,expected_nominal,kind,allocated_at) VALUES ($pid57,$kode," . expNom($base,$kode) . ",'alloc','"""+BIRTH+"""')"); // audit57 generasi fixture sah
    return $pid57;"""
assert old in s; p.write_text(s.replace(old,new)); print('a42d ok')
