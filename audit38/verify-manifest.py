import hashlib, os
BASE='/home/hatch/workspace/pl28d-work/mvp-p1'
def sha(p):
 h=hashlib.sha256()
 with open(p,'rb') as f:
  for c in iter(lambda:f.read(65536),b''): h.update(c)
 return h.hexdigest()
print("== audit37 manifest vs berkas lokal ==")
ok=bad=miss=0
for line in open(f'{BASE}/audit37-manifest.tsv'):
 p=line.rstrip('\n').split('\t')
 if len(p)<4 or p[0]=='repo_path': continue
 local=f'{BASE}/{p[1]}'
 if not os.path.exists(local): print('MISSING',p[1]); miss+=1; continue
 s=sha(local)
 if s==p[3]: ok+=1
 else: print('DRIFT-LOKAL',p[1],p[3],s); bad+=1
print(f"audit37 lokal cocok={ok} drift={bad} missing={miss}")
print("== a38-d21 MANIFEST vs berkas lokal ==")
ok=bad=miss=0
for line in open(f'{BASE}/a38-d21/MANIFEST.tsv'):
 parts=line.split()
 if len(parts)<2: continue
 local=f'{BASE}/a38-d21/{parts[1]}'
 if not os.path.exists(local): print('MISSING',parts[1]); miss+=1; continue
 s=sha(local)
 if s==parts[0]: ok+=1
 else: print('DRIFT-LOKAL',parts[1],parts[0],s); bad+=1
print(f"a38-d21 lokal cocok={ok} drift={bad} missing={miss}")
