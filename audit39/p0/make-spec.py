import hashlib, pathlib
def sha(p): return hashlib.sha256(pathlib.Path(p).read_bytes()).hexdigest()
dev2=[
 ("finance/in.php","live-dev2/finance_in.php","patched-dev2/finance/in.php",0),
 ("cust/in.php","live-dev2/cust_in.php","patched-dev2/cust/in.php",0),
 ("finance/status.php","live-dev2/finance_status.php","patched-dev2/finance/status.php",0),
 ("index.php","live-dev2/ui/index.php","patched-dev2/index.php",0),
 ("ajax/index2.php","live-dev2/ui/ajax/index2.php","patched-dev2/ajax/index2.php",0),
 ("finance/history_proforma.php","live-dev2/ui/finance/history_proforma.php","patched-dev2/finance/history_proforma.php",0),
]
wg=[
 ("finance/in.php","live-wg/finance_in.php","patched-wg/finance/in.php",0),
 ("cust/in.php","live-wg/cust_in.php","patched-wg/cust/in.php",0),
 ("finance/history_proforma.php","live-wg/ui/finance/history_proforma.php","patched-wg/finance/history_proforma.php",0),
 ("paylist/paylist_match.php","live-wg/paylist_paylist_match.php","patched-wg/paylist/paylist_match.php",1),
 ("paylist/paylist_apply.php","live-wg/paylist_paylist_apply.php","patched-wg/paylist/paylist_apply.php",0),
 ("payment/index.php","live-wg/ui/payment/index.php","patched-wg/payment/index.php",0),
]
with open('spec-dev2.txt','w') as f:
 for rel,live,pat,safe in dev2: f.write(f"{rel}|{sha(live)}|{sha(pat)}|/tmp/a39-deploy/{pat}|{safe}\n")
with open('spec-wg.txt','w') as f:
 for rel,live,pat,safe in wg: f.write(f"{rel}|{sha(live)}|{sha(pat)}|/root/a39-deploy/{pat}|{safe}\n")
print(open('spec-dev2.txt').read());print(open('spec-wg.txt').read())
