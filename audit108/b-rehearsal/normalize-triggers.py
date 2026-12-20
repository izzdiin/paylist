import hashlib, re, sys
def norm(b):
    s=b.decode('utf-8','replace')
    s=re.sub(r'--[^\n]*','',s)
    s=s.replace('\\\\','\\')
    s=re.sub(r'\s+',' ',s).strip()
    return s
rows=[]
for line in sys.stdin:
    parts=line.rstrip('\n').split('\t')
    if len(parts)!=6: continue
    name,ev,timing,table,definer,hexbody=parts
    body=bytes.fromhex(hexbody) if hexbody else b''
    rows.append('|'.join([name,ev,timing,table,definer,hashlib.sha256(norm(body).encode()).hexdigest()]))
rows.sort()
print('\n'.join(rows))
print('NORM_COUNT',len(rows),file=sys.stderr)
print('NORM_SHA256',hashlib.sha256(('\n'.join(rows)+'\n').encode()).hexdigest(),file=sys.stderr)
