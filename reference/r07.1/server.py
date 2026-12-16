"""netstyle digital.navigator R07 – loopback staging server, no external listener.
stdlib only. Real authenticated sessions, persistent state and read-only Graph.
Not production deployment; put public service behind separately reviewed HTTPS stack.
"""
import argparse, base64, copy, datetime as dt, getpass, hashlib, hmac, html, json, os, re, secrets, threading, time, urllib.parse as up, urllib.request as ur, urllib.error as ue
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from zoneinfo import ZoneInfo
from http.cookies import SimpleCookie
import public_page
ROOT=Path(__file__).resolve().parent
DATA=ROOT/'data'
try:TZ=ZoneInfo('Europe/Berlin')
except Exception:
    with (Path(__file__).resolve().parent/'Europe-Berlin.tzif').open('rb') as zonefile:TZ=ZoneInfo.from_file(zonefile,key='Europe/Berlin')
LOCK=threading.RLock()
SESSIONS={}
ATTEMPTS={}
PUBLIC_ATTEMPTS={}
GUID=re.compile(r'^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$',re.I)
MAX_BODY=32*1024*1024
def read(name,default=None):
    p=DATA/name
    return json.loads(p.read_text(encoding='utf-8')) if p.exists() else copy.deepcopy(default)
def write(name,value):
    DATA.mkdir(mode=0o700,parents=True,exist_ok=True)
    p=DATA/name; temp=DATA/(name+'.'+secrets.token_hex(5)+'.tmp')
    fd=os.open(temp,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
    with os.fdopen(fd,'w',encoding='utf-8') as f: json.dump(value,f,ensure_ascii=False,separators=(',',':'));f.flush();os.fsync(f.fileno())
    os.replace(temp,p)
    try: os.chmod(p,0o600)
    except OSError: pass
def password_hash(password):
    if not isinstance(password,str) or not 12<=len(password)<=256: raise ValueError('Passwort muss 12–256 Zeichen enthalten.')
    salt=secrets.token_hex(16); digest=hashlib.pbkdf2_hmac('sha256',password.encode(),bytes.fromhex(salt),600000).hex()
    return salt+'$'+digest
def password_ok(password,encoded):
    try:
        if not isinstance(password,str) or len(password)>256:return False
        salt,digest=encoded.split('$');return hmac.compare_digest(hashlib.pbkdf2_hmac('sha256',password.encode(),bytes.fromhex(salt),600000).hex(),digest)
    except (ValueError,TypeError,AttributeError):return False
def state():return read('state.json')
def find_user(s,i):return next((u for u in s['users'] if u['id']==i),None)
def admin(u):return u['role']=='Administrator'
def require_admin(u):
    if not admin(u):raise PermissionError('Nur Administratoren dürfen diese Konfiguration ändern.')
def can_calendar(u,i):return admin(u) or u['id']==i
def redact_event(o,u):
    q=copy.deepcopy(o)
    if q.get('private') and q['advisor']!=u['id']:q['title']='Termin reserviert'
    return q
def project(s,u):
    p=copy.deepcopy(s);uid=u['id']
    p['outlook']=[redact_event(o,u) for o in s['outlook'] if can_calendar(u,o['advisor'])]
    if admin(u):return p
    # Names and roles are needed for labels; no other users' email, mailbox, avatar or internal profile.
    p['users']=[x if x['id']==uid else {k:x[k] for k in ('id','name','role')} for x in p['users']]
    p['connections']=[]
    p['sessions']=[x for x in p['sessions'] if x['advisor']==uid]
    for k,key in [('bookings','advisor'),('contacts','owner'),('questions','owner'),('absences','advisor'),('hours','advisor'),('mailJobs','advisor')]:
        p[k]=[x for x in p[k] if x.get(key)==uid]
    contact_ids={x['id'] for x in p['contacts']}
    p['reminders']=[x for x in p['reminders'] if x['contact'] in contact_ids]
    p['history']=[x for x in p['history'] if uid in x.get('owners',[])]
    p['landingpages']={}
    return p
def valid_users(s):
    if not isinstance(s.get('users'),list) or not s['users']:raise ValueError('Benutzerliste fehlt.')
    ids=set();emails=set()
    for u in s['users']:
        if not isinstance(u.get('id'),int) or u['id']<=0 or u['id'] in ids:raise ValueError('Benutzer-ID ungültig.')
        ids.add(u['id']);email=str(u.get('email','')).strip().lower()
        if not re.fullmatch(r'[^\s@]+@[^\s@]+\.[^\s@]+',email) or email in emails:raise ValueError('Anmelde-E-Mail ungültig oder doppelt.')
        emails.add(email)
        if not str(u.get('name','')).strip() or u.get('role') not in ('Administrator','Berater','Leser'):raise ValueError('Name oder Rolle ungültig.')
        if u.get('graphConnection') and (not any(str(c['id'])==str(u['graphConnection']) for c in s.get('connections',[])) or not re.fullmatch(r'[^\s@]+@[^\s@]+\.[^\s@]+',str(u.get('mailbox','')))):raise ValueError('Kalenderzuordnung ungültig.')
        for key in ('photo','avatarImage'):
            img=u.get(key,'')
            if img and (len(img)>4200000 or not re.fullmatch(r'data:image/(?:png|jpeg|webp);base64,[A-Za-z0-9+/=]+',img)):raise ValueError('Bildformat ungültig.')
    if not any(x['role']=='Administrator' for x in s['users']):raise ValueError('Mindestens ein Administrator erforderlich.')
def merge_rows(old,visible,incoming,key,uid,pk='id'):
    existing={x[pk]:x for x in old};allowed={x[pk] for x in visible}
    seen=set()
    for x in incoming:
        i=x.get(pk)
        if not isinstance(i,int) or i<=0 or i in seen:raise ValueError('Datensatz-ID ungültig.')
        seen.add(i)
        if x.get(key)!=uid or i in existing and i not in allowed:raise PermissionError('Fremder Datensatz.')
    return [x for x in old if x[pk] not in allowed]+incoming
def merge_state(old,sent,u):
    if not isinstance(sent,dict) or set(sent)!=set(old):raise ValueError('Konfiguration unvollständig.')
    uid=u['id']
    if admin(u):
        # Server-owned calendar cache is never overwritten by the browser.
        sent['outlook']=old['outlook'];valid_users(sent)
        if not find_user(sent,uid) or find_user(sent,uid)['role']!='Administrator':raise PermissionError('Eigenes Administratorkonto muss erhalten bleiben.')
        for c in sent.get('connections',[]):
            if not isinstance(c.get('id'),int) or not GUID.fullmatch(str(c.get('tenant',''))) or not GUID.fullmatch(str(c.get('client',''))) or not str(c.get('name','')).strip():raise ValueError('Graph-Konfiguration ungültig.')
        return sent
    visible=project(old,u);merged=copy.deepcopy(old)
    # Reject any attempted change of roles, other profiles and administrative data.
    before={x['id']:x for x in visible['users']};after={x['id']:x for x in sent['users']}
    if set(before)!=set(after):raise PermissionError('Keine Benutzerverwaltung.')
    allowed_profile={'name','email','photo','theme','phone','publicEmail','website','jobTitle','bio','publicContact'}
    for i,x in after.items():
        prev=before[i]
        for k in set(x)|set(prev):
            if x.get(k)!=prev.get(k) and (i!=uid or k not in allowed_profile):raise PermissionError('Änderung von Rollen, fremden Benutzern oder Kalenderzuordnungen nicht erlaubt.')
    changed=next(x for x in merged['users'] if x['id']==uid)
    for k in allowed_profile:
        if k in after[uid]:changed[k]=after[uid][k]
    permitted={'users','history'}
    if u['role']=='Berater':
        for k,key in [('sessions','advisor'),('bookings','advisor'),('contacts','owner'),('questions','owner'),('absences','advisor'),('hours','advisor'),('mailJobs','advisor')]:
            merged[k]=merge_rows(old[k],visible[k],sent[k],key,uid,'advisor' if k=='hours' else 'id');permitted.add(k)
        mycontacts={x['id'] for x in merged['contacts'] if x['owner']==uid}
        old_visible={x['id'] for x in visible['reminders']};existing={x['id'] for x in old['reminders']}
        seen=set()
        for x in sent['reminders']:
            if x['contact'] not in mycontacts or x['id'] in seen or (x['id'] in existing and x['id'] not in old_visible):raise PermissionError('Fremde Erinnerung.')
            seen.add(x['id'])
        merged['reminders']=[x for x in old['reminders'] if x['id'] not in old_visible]+sent['reminders'];permitted.add('reminders')
    # History may append scoped notes, not replace existing entries.
    known={x['id'] for x in visible['history']}
    for x in sent['history']:
        if x['id'] not in known:
            y=copy.deepcopy(x);y['id']=max((a['id'] for a in merged['history']),default=0)+1;y['actor']=u['name'];y['owners']=[uid];y['at']=dt.datetime.now(dt.timezone.utc).isoformat();merged['history'].append(y)
    for k in set(sent)-permitted:
        if sent[k]!=visible[k]:raise PermissionError('Keine Berechtigung für '+k+'.')
    valid_users(merged);return merged
def request_json(url,headers=None,data=None,method=None):
    req=ur.Request(url,headers=headers or {},data=data,method=method)
    try:
        with ur.urlopen(req,timeout=20) as res:return json.loads(res.read(8*1024*1024))
    except ue.HTTPError as ex:raise RuntimeError('Microsoft Graph antwortet mit HTTP '+str(ex.code)+'. App-Berechtigung, Secret und Postfach prüfen.') from None
    except Exception:raise RuntimeError('Microsoft Graph nicht erreichbar oder Antwort ungültig.') from None
def token(c,secret):
    if not GUID.fullmatch(c['tenant']) or not GUID.fullmatch(c['client']):raise ValueError('Tenant/Client-ID ungültig.')
    payload=up.urlencode({'client_id':c['client'],'client_secret':secret,'scope':'https://graph.microsoft.com/.default','grant_type':'client_credentials'}).encode()
    return request_json('https://login.microsoftonline.com/'+c['tenant']+'/oauth2/v2.0/token',{'Content-Type':'application/x-www-form-urlencoded'},payload)['access_token']
def graph_fetch(c,secret,u,month):
    if not re.fullmatch(r'\d{4}-(0[1-9]|1[0-2])',month):raise ValueError('Ungültiger Kalendermonat.')
    access=token(c,secret);first=dt.datetime.fromisoformat(month+'-01').replace(tzinfo=TZ);end=(first.replace(day=28)+dt.timedelta(days=4)).replace(day=1)
    qs=up.urlencode({'startDateTime':first.isoformat(),'endDateTime':end.isoformat(),'$select':'id,subject,start,end,showAs,sensitivity,isCancelled,isAllDay','$top':'100'})
    url='https://graph.microsoft.com/v1.0/users/'+up.quote(u['mailbox'],safe='')+'/calendarView?'+qs
    events=[];pages=0
    while url:
        parsed=up.urlsplit(url)
        if parsed.scheme!='https' or parsed.netloc!='graph.microsoft.com' or not parsed.path.startswith('/v1.0/users/'):raise RuntimeError('Unerwartete Graph-Folgeseite.')
        pages+=1
        if pages>40:raise RuntimeError('Kalender zu groß; kein unvollständiger Import.')
        result=request_json(url,{'Authorization':'Bearer '+access,'Prefer':'outlook.timezone="UTC"'})
        for item in result.get('value',[]):
            if item.get('isCancelled'):continue
            def parse(x):
                # Prefer UTC; Graph dateTime may have seven fractional digits.
                v=dt.datetime.fromisoformat(x['dateTime'].replace('Z','+00:00'))
                return (v if v.tzinfo else v.replace(tzinfo=dt.timezone.utc)).astimezone(TZ)
            start,finish=parse(item['start']),parse(item['end']);start=max(start,first);finish=min(finish,end)
            busy=item.get('showAs','unknown')!='free';private=item.get('sensitivity','normal')!='normal'
            while start<finish:
                next_day=(start+dt.timedelta(days=1)).replace(hour=0,minute=0,second=0,microsecond=0)
                stop=min(finish,next_day);duration=max(1,int((stop-start).total_seconds()//60))
                eid='G-'+str(u['id'])+'-'+hashlib.sha256((str(item['id'])+start.isoformat()).encode()).hexdigest()[:20]
                events.append({'id':eid,'advisor':u['id'],'date':start.date().isoformat(),'time':start.strftime('%H:%M'),'duration':duration,'title':str(item.get('subject') or 'Outlook-Termin')[:250],'busy':busy,'private':private})
                start=stop
        url=result.get('@odata.nextLink')
    return events
def conn_for(s,u):
    c=next((x for x in s['connections'] if str(x['id'])==str(u.get('graphConnection',''))),None)
    if not c or not u.get('mailbox'):raise ValueError('Postfach und Graph-Verbindung zunächst zuordnen.')
    secret=read('secrets.json',{}).get(str(c['id']))
    if not secret:raise ValueError('Client-Secret fehlt. In der Verbindung hinterlegen.')
    return c,secret
def login_html(error=''):
    error_html='<div class="form-error" role="alert">'+html.escape(error)+'</div>' if error else ''
    return f"""<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Anmelden | netstyle digital.navigator</title><link rel="stylesheet" href="/login.css"><style>.login-logo img{{width:200px;max-width:100%;height:auto}}.login-card .form-field input{{width:100%;padding:12px;box-sizing:border-box}}.login-card small{{display:block;margin-top:16px;color:#617286}}</style></head><body class="login-body"><div class="login-shell"><section class="login-brand"><div class="login-logo"><img src="/logo-white" alt="netstyle"></div><div class="login-copy"><span class="eyebrow">DIGITAL.NAVIGATOR</span><h1>Wissen teilen.<br>Fragen beantworten.<br>Beratung koordinieren.</h1><p>Zentrale Arbeitsoberfläche für Sprechstunden, Beratung und Kontakte.</p></div></section><section class="login-panel"><div class="login-card"><div class="login-card-header"><span class="eyebrow">NETSTYLE</span><h2>Anmelden</h2><p>Mit dem persönlichen Benutzerkonto anmelden.</p></div>{error_html}<form method="post" action="/login"><div class="form-field"><label for="email">E-Mail-Adresse</label><input id="email" type="email" name="email" autocomplete="username" required></div><div class="form-field"><label for="password">Passwort</label><input id="password" type="password" name="password" autocomplete="current-password" required></div><button class="login-button" type="submit">Anmelden</button></form><small>Lokaler Staging-Server. Passwort vergessen? Administrator kontaktieren.</small></div></section></div></body></html>"""
class Handler(BaseHTTPRequestHandler):
    server_version='netstyle-Staging'
    def log_message(self,fmt,*args):pass
    def send(self,status,data,mime='application/json; charset=utf-8',cookie=None,location=None):
        self.send_response(status);self.send_header('Content-Type',mime);self.send_header('Cache-Control','no-store');self.send_header('X-Content-Type-Options','nosniff');self.send_header('X-Frame-Options','DENY');self.send_header('Referrer-Policy','no-referrer')
        if cookie:self.send_header('Set-Cookie',cookie)
        if location:self.send_header('Location',location)
        self.send_header('Content-Length',str(len(data)));self.end_headers();self.wfile.write(data)
    def js(self,status,d):self.send(status,json.dumps(d,ensure_ascii=False).encode())
    def html(self,status,text,**kw):self.send(status,text.encode(),'text/html; charset=utf-8',**kw)
    def cookie(self):
        c=SimpleCookie();c.load(self.headers.get('Cookie',''));return c.get('dn_sid').value if 'dn_sid' in c else ''
    def current(self):
        sid=self.cookie();a=SESSIONS.get(sid);data=state()
        if not a or time.time()-a['last']>3600:return None,None,data
        a['last']=time.time();return find_user(data['state'],a['user']),a,data
    def body(self):
        n=int(self.headers.get('Content-Length','0'))
        if n<0 or n>MAX_BODY:raise ValueError('Anfrage zu groß.')
        return self.rfile.read(n)
    def do_GET(self):
        path=up.urlsplit(self.path).path
        if path in ('/logo','/logo-white'):return self.send(200,(ROOT/('logo.webp' if path=='/logo' else 'logo-white.webp')).read_bytes(),'image/webp')
        if path=='/login.css':return self.send(200,(ROOT/'login.css').read_bytes(),'text/css; charset=utf-8')
        with LOCK:u,a,data=self.current()
        if re.fullmatch(r'/landing/\d+',path):
            try:return self.html(200,public_page.render(data['state'],int(path.rsplit('/',1)[1])))
            except ValueError as ex:return self.html(404,html.escape(str(ex)))
        if path=='/login':return self.html(200,login_html())
        if path=='/api/session':return self.js(200,{'authenticated':bool(u),'csrf':a['csrf'] if u else '',**({'user':u['id'],'role':u['role']} if u else {})})
        if not u:
            if path.startswith('/api/'):return self.js(401,{'error':'Anmeldung erforderlich.'})
            return self.html(303,'',location='/login')
        if path=='/':return self.send(200,(ROOT/'index.html').read_bytes(),'text/html; charset=utf-8')
        if path=='/api/state':return self.js(200,{'state':project(data['state'],u),'revision':data['revision']})
        return self.js(404,{'error':'Nicht gefunden.'})
    def do_POST(self):
        path=up.urlsplit(self.path).path
        try:
            if re.fullmatch(r'/landing/\d+',path):
                origin=self.headers.get('Origin')
                if origin and origin!='http://'+self.headers.get('Host',''):return self.html(403,'Ungültige Herkunft.')
                i=int(path.rsplit('/',1)[1]);
                if int(self.headers.get('Content-Length','0'))>16000:return self.html(413,'Anfrage zu groß.')
                f={k:v[0] for k,v in up.parse_qs(self.body().decode()).items()}
                with LOCK:
                    key=self.client_address[0];recent=[x for x in PUBLIC_ATTEMPTS.get(key,[]) if time.time()-x<60]
                    if len(recent)>=10:return self.html(429,'Zu viele Anfragen. Bitte später erneut versuchen.')
                    PUBLIC_ATTEMPTS[key]=recent+[time.time()]
                    data=state();s=data['state']
                    try:message=public_page.submit(s,i,f);write('state.json',{'revision':data['revision']+1,'state':s});return self.html(200,public_page.render(s,i,message))
                    except ValueError as ex:return self.html(400,public_page.render(s,i,str(ex)))
            if path=='/login':
                form=up.parse_qs(self.body().decode());email=form.get('email',[''])[0].lower();pw=form.get('password',[''])[0]
                origin=self.headers.get('Origin')
                if origin and origin!='http://'+self.headers.get('Host',''):return self.html(403,login_html('Ungültige Herkunft.'))
                with LOCK:
                    recent=[x for x in ATTEMPTS.get(self.client_address[0],[]) if time.time()-x<300]
                    if len(recent)>=8:return self.html(429,login_html('Zu viele Anmeldeversuche. Bitte später erneut versuchen.'))
                    data=state();u=next((x for x in data['state']['users'] if x['email'].lower()==email),None);hashes=read('passwords.json',{})
                    ok=password_ok(pw,hashes.get(str(u['id']) if u else '',DUMMY_HASH))
                    if not u or not ok or str(u['id']) not in hashes:
                        ATTEMPTS[self.client_address[0]]=recent+[time.time()];return self.html(401,login_html('E-Mail oder Passwort falsch.'))
                    ATTEMPTS.pop(self.client_address[0],None);SESSIONS.pop(self.cookie(),None);sid=secrets.token_urlsafe(32);SESSIONS[sid]={'user':u['id'],'csrf':secrets.token_urlsafe(32),'last':time.time()}
                return self.html(303,'',location='/',cookie='dn_sid='+sid+'; HttpOnly; SameSite=Strict; Path=/')
            with LOCK:
                u,a,data=self.current()
                if not u:return self.js(401,{'error':'Anmeldung erforderlich.'})
                if not hmac.compare_digest(self.headers.get('X-CSRF-Token',''),a['csrf']):return self.js(403,{'error':'Sicherheitsprüfung fehlgeschlagen.'})
                f=json.loads(self.body());s=data['state']
                if path=='/api/logout':
                    SESSIONS.pop(self.cookie(),None);return self.js(200,{'ok':True})
                if path=='/api/state':
                    if f['revision']!=data['revision']:return self.js(409,{'error':'Daten wurden zwischenzeitlich geändert.'})
                    merged=merge_state(s,f['state'],u)
                    for sid,login in list(SESSIONS.items()):
                        before=find_user(s,login['user']);after=find_user(merged,login['user'])
                        if not after or not before or before['role']!=after['role']:SESSIONS.pop(sid,None)
                    rev=data['revision']+1;write('state.json',{'revision':rev,'state':merged})
                    # Remove credentials of deleted users and orphaned connectors.
                    hashes=read('passwords.json',{});write('passwords.json',{k:v for k,v in hashes.items() if find_user(merged,int(k))})
                    secret_map=read('secrets.json',{});write('secrets.json',{k:v for k,v in secret_map.items() if any(str(c['id'])==k for c in merged['connections'])})
                    return self.js(200,{'revision':rev})
                if path=='/api/password':
                    target=int(f['user'])
                    if target!=u['id']:require_admin(u)
                    if not find_user(s,target):raise ValueError('Benutzer nicht vorhanden.')
                    hashes=read('passwords.json',{})
                    if target==u['id'] and not password_ok(f.get('current',''),hashes.get(str(target),'')):raise PermissionError('Aktuelles Passwort stimmt nicht.')
                    hashes[str(target)]=password_hash(f['password']);write('passwords.json',hashes)
                    for sid,x in list(SESSIONS.items()):
                        if x['user']==target and sid!=self.cookie():SESSIONS.pop(sid,None)
                    return self.js(200,{'ok':True})
                if path=='/api/graph-secret':
                    require_admin(u);i=str(f['connection'])
                    if not any(str(c['id'])==i for c in s['connections']):raise ValueError('Verbindung nicht vorhanden.')
                    secret=f.get('secret','')
                    if not isinstance(secret,str) or not 1<=len(secret)<=4096:raise ValueError('Client-Secret ungültig.')
                    m=read('secrets.json',{});m[i]=secret;write('secrets.json',m);return self.js(200,{'ok':True})
                if path=='/api/graph-test':
                    require_admin(u);i=str(f['connection']);allowed_users=[x for x in s['users'] if str(x.get('graphConnection',''))==i and x.get('mailbox')]
                    if not allowed_users:raise ValueError('Zunächst mindestens einen Berater und Postfach zuordnen.')
                    # Actual read-only query verifies both OAuth and mailbox authorization.
                    month=dt.datetime.now(TZ).strftime('%Y-%m');total=0
                    for target in allowed_users:
                        c,secret=conn_for(s,target);total+=len(graph_fetch(c,secret,target,month))
                    return self.js(200,{'message':'Verbindung erfolgreich: '+str(len(allowed_users))+' Postfächer – '+str(total)+' Kalendereinträge gelesen. Keine Änderung an Outlook.'})
                if path=='/api/graph-calendar':
                    i=int(f['advisor']);month=str(f['month'])
                    if not can_calendar(u,i):raise PermissionError('Fremder Kalender nicht erlaubt.')
                    targets=[x for x in s['users'] if x['role']!='Leser' and (i==0 or x['id']==i) and x.get('graphConnection') and x.get('mailbox')]
                    if not targets:raise ValueError('Keine zugeordneten Outlook-Postfächer.')
                    all_events=[];ids=[]
                    for target in targets:
                        c,secret=conn_for(s,target);all_events.extend(graph_fetch(c,secret,target,month));ids.append(target['id'])
                    s['outlook']=[o for o in s['outlook'] if not(o['advisor'] in ids and o['date'].startswith(month))]+all_events
                    rev=data['revision']+1;write('state.json',{'revision':rev,'state':s})
                    return self.js(200,{'revision':rev,'state':project(s,u),'advisors':ids,'message':'Outlook synchronisiert: '+str(len(ids))+' Postfächer, '+str(len(all_events))+' Kalendereinträge.'})
                return self.js(404,{'error':'Unbekannte Aktion.'})
        except PermissionError as ex:return self.js(403,{'error':str(ex)})
        except (ValueError,KeyError,TypeError) as ex:return self.js(400,{'error':str(ex)})
        except RuntimeError as ex:return self.js(502,{'error':str(ex)})
        except Exception:return self.js(500,{'error':'Serverfehler. Keine geheimen Daten ausgegeben.'})
DUMMY_HASH=password_hash(secrets.token_urlsafe(18))
def init():
    if not (DATA/'state.json').exists():
        s=json.loads((ROOT/'seed.json').read_text(encoding='utf-8'));write('state.json',{'revision':0,'state':s})
    if not read('passwords.json',{}):
        data=state();s=data['state'];print('Ersteinrichtung: Administrator-Anmelde-E-Mail und Passwort festlegen.')
        u=next(x for x in s['users'] if x['role']=='Administrator')
        email=input('E-Mail-Adresse ['+u['email']+']: ').strip() or u['email'];u['email']=email;valid_users(s)
        pw=getpass.getpass('Passwort (mind. 12 Zeichen): ');confirm=getpass.getpass('Wiederholen: ')
        if pw!=confirm:raise SystemExit('Passwörter stimmen nicht überein.')
        write('passwords.json',{str(u['id']):password_hash(pw)});write('state.json',data)
if __name__=='__main__':
    parser=argparse.ArgumentParser();parser.add_argument('--port',type=int,default=8765);args=parser.parse_args();init()
    server=ThreadingHTTPServer(('127.0.0.1',args.port),Handler);print('netstyle digital.navigator: http://127.0.0.1:'+str(args.port),flush=True);server.serve_forever()
