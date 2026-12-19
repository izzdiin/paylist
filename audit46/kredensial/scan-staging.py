import os,re,stat
EXCLUDE_DIRS={'backup-notif2-20261212','backup-auditlog-20261213','backup-auditlog-fase2-20261213','backup-guard3-20261213','backup-guard-update-20261213'}
def scan_file(p):
    try:
        if os.path.getsize(p)>20_000_000: return None
        data=open(p,'rb').read()
    except Exception as e:
        return ('ERR',str(e)[:60])
    low=data.lower(); c=low.count(b'fonnte')
    if not c: return None
    txt=data.decode('utf-8','ignore')
    tok=len([x for x in re.findall(r'token=([A-Za-z0-9_%+\-]{8,})',txt) if 'redact' not in x.lower()])
    auth=len(re.findall(r"Authorization['\"]?\s*[:=]?\s*['\"][A-Za-z0-9_\-]{8,}['\"]",txt))
    assign=len(re.findall(r"\$token\w*\s*=\s*['\"][A-Za-z0-9_\-]{8,}['\"]",txt))
    mode=oct(os.stat(p).st_mode & 0o777)
    return (c,low.count(b'api.fonnte.com'),tok,auth,assign,mode,os.path.getsize(p))
print("== deV2 top level ==")
base='/usr/local/app/deV2'
for n in sorted(os.listdir(base)):
    p=os.path.join(base,n)
    print(n,'dir' if os.path.isdir(p) else 'file',oct(os.stat(p).st_mode&0o777))
print("== scan deV2 (exclude prod-backup dirs) ==")
total=0
for dp,dn,fn in os.walk(base):
    dn[:]=[d for d in dn if d not in EXCLUDE_DIRS]
    for f in fn:
        p=os.path.join(dp,f); r=scan_file(p)
        if r: total+=1; print(p,r)
print("files_with_fonnte",total)
print("== archives under deV2 ==")
for dp,dn,fn in os.walk(base):
    dn[:]=[d for d in dn if d not in EXCLUDE_DIRS]
    for f in fn:
        if re.search(r'\.(tar|tgz|zip|gz|bz2|xz|7z|sql)$',f,re.I):
            p=os.path.join(dp,f); print(p,os.path.getsize(p))
print("== shell history counts only ==")
for p in ['/root/.bash_history','/root/.zsh_history','/root/.mysql_history']:
    if os.path.exists(p):
        data=open(p,'rb').read(); low=data.lower()
        txt=data.decode('utf-8','ignore')
        tok=len([x for x in re.findall(r'token=([A-Za-z0-9_%+\-]{8,})',txt) if 'redact' not in x.lower()])
        print(p,'size',len(data),'fonnte',low.count(b'fonnte'),'api',low.count(b'api.fonnte.com'),'token_eq_literal',tok)
    else: print(p,'absent')
for d in ['/home']:
    if os.path.isdir(d):
        for n in sorted(os.listdir(d)):
            for h in ['.bash_history','.zsh_history','.mysql_history']:
                p=os.path.join(d,n,h)
                if os.path.exists(p):
                    data=open(p,'rb').read(); print(p,'size',len(data),'fonnte',data.lower().count(b'fonnte'))
print("== scattered staging-named files ==")
for root in ['/root','/tmp','/usr/local/sbin','/etc/systemd/system','/etc/cron.d','/var/spool/cron/crontabs']:
    if not os.path.isdir(root): continue
    for n in sorted(os.listdir(root)):
        if re.search(r'dev2|staging|paylist|sink',n,re.I):
            p=os.path.join(root,n)
            if os.path.isfile(p):
                print(p,scan_file(p))
            elif os.path.isdir(p) and root in ('/root','/tmp'):
                cnt=0
                for dp,dn,fn in os.walk(p):
                    for f in fn:
                        r=scan_file(os.path.join(dp,f))
                        if r: cnt+=1; print(os.path.join(dp,f),r)
                print(p,'dir_files_with_fonnte',cnt)
