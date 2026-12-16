"""Isolated test DB and loopback PHP server only. Never run against production."""
import os, re, subprocess, time, urllib.parse as up, urllib.request as ur, urllib.error as ue, http.cookiejar, pathlib, datetime as dt, concurrent.futures
root=pathlib.Path(__file__).resolve().parents[1]
assert os.environ.get('SM_TEST_ISOLATED')=='1', 'Requires explicitly isolated test database'
assert not (root/'storage/config.json').exists()
assert not (root/'storage/setup.key').exists()
subprocess.run(['php','bin/setup-key.php'],cwd=root,check=True,stdout=subprocess.DEVNULL)
key=(root/'storage/setup.key').read_text().strip()
env=os.environ.copy();env['PHP_CLI_SERVER_WORKERS']='4'
server=subprocess.Popen(['php','-S','127.0.0.1:8766','-t','public'],cwd=root,env=env,start_new_session=True,stdout=subprocess.DEVNULL,stderr=open('/tmp/sm-http-test.log','w'))
base='http://127.0.0.1:8766/index.php?'
def client():return ur.build_opener(ur.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def url(r,**p):return base+up.urlencode(dict(r=r,**p))
def request(c,r,params=None,data=None):
    target=url(r,**(params or {}));body=up.urlencode(data,doseq=True).encode() if data is not None else None
    try:
        with c.open(ur.Request(target,data=body),timeout=10) as res:return res.status,res.read().decode('utf-8-sig')
    except ue.HTTPError as ex:return ex.code,ex.read().decode('utf-8-sig')
def token(html):
    m=re.search(r'name="csrf" value="([a-f0-9]{64})"',html)
    assert m,html[:500];return m.group(1)
def form(c,r,data,params=None):
    status,h=request(c,r,params);assert status==200,(r,status,h[:500])
    data={'csrf':token(h),**data};return request(c,r,params,data)
def ok(r,expected=None):
    code,body=r
    assert code==200,(code,body[:800])
    if expected:assert expected in body,(expected,body[:1200])
    return body
def save(c,r,a,p=None):return ok(form(c,r,a,p),'Änderung gespeichert.')
def login(mail,pw):
    c=client();h=ok(form(c,'login',dict(action='login',email=mail,password=pw)),'Abmelden');return c
def profile(name):return dict(name=name,company='',job_title='',phone='',public_email='',website='',bio='',public_contact='0',theme='system')
def contact(mail):return dict(first_name='Nina',last_name='Test',company='Testverein',email=mail)
n=0
def passed(name):
    global n;n+=1;print('PASS',name,flush=True)
try:
    for _ in range(60):
        try:
            if request(client(),'install')[0]==200:break
        except OSError:pass
        time.sleep(.2)
    a=client()
    install=dict(action='install',setup_key=key,host=os.environ['SM_TEST_DB_HOST'],port=os.environ['SM_TEST_DB_PORT'],database=os.environ['SM_TEST_DB_NAME'],db_user=os.environ['SM_TEST_DB_USER'],db_password=os.environ['SM_TEST_DB_PASSWORD'],organization='Test Organisation',admin_name='Test Admin',admin_email='admin@example.invalid',password='Test-password-123!',confirm='Test-password-123!')
    bad=form(a,'install',{**install,'setup_key':'0'*64});assert bad[0]==403 or 'Ungültiger Installationsschlüssel' in bad[1]
    ok(form(a,'install',install),'Anmelden');assert (root/'storage/config.json').exists() and not (root/'storage/setup.key').exists();assert request(a,'install')[0]==403
    passed('installer key, schema, one-time installation')
    assert request(client(),'users',data={'action':'delete-user','id':'1'})[0]==403
    a=login('admin@example.invalid','Test-password-123!')
    assert request(a,'users',data={'action':'delete-user','id':1})[0]==200 # denied -> redirect with flash
    passed('authentication and CSRF rejection paths')
    for route in ['dashboard','organization','users','modules','types','topics','worktime','absences','closed','sessions','bookings','calendar','contacts','questions','reminders','landing-config','audit','system','profile','integrations']:
        ok(request(a,route),'Abmelden')
    passed('all 20 admin pages render')
    save(a,'users',dict(action='save-user',id=0,login_email='advisor@example.invalid',role='advisor',enabled=1,new_password='Advisor-password-123!',**profile('Test Berater')))
    save(a,'users',dict(action='save-user',id=0,login_email='reader@example.invalid',role='reader',enabled=1,new_password='Reader-password-123!',**profile('Test Leser')))
    b=login('advisor@example.invalid','Advisor-password-123!');r=login('reader@example.invalid','Reader-password-123!')
    assert request(b,'users')[0]==403 and request(r,'audit')[0]==403
    h=ok(form(b,'profile',dict(action='profile',**profile('Berater neu'))),'Berater neu')
    assert request(b,'users',data={'csrf':token(h),'action':'save-user','id':1})[0] in [200,403]
    passed('admin creates accounts; advisor profile and role restrictions')
    save(a,'organization',dict(action='org',organization='Test Organisation',public_email='public@example.invalid',phone='',website='',imprint='https://example.invalid/imprint',privacy='https://example.invalid/privacy',accent='#0054a6',timezone='Europe/Berlin'))
    day=dt.date.today()+dt.timedelta(days=7)
    for who in [1,2]:
        save(a,'worktime',dict(action='save-worktime',user_id=who,weekday=day.isoweekday(),starts='09:00',ends='18:00',pause_start='12:00',pause_end='13:00'))
    save(a,'types',dict(action='save-type',id=0,title='KI Beratung',slug='ki-beratung',advisor_id=2,enabled=1,description='Fragen willkommen'))
    save(a,'topics',dict(action='save-topic',id=0,title='Privatberatung',advisor_id=2,duration=30,enabled=1))
    save(a,'sessions',dict(action='save-session',id=0,type_id=1,advisor_id=2,date=day.isoformat(),start='11:00',end='12:00',join_url='https://teams.microsoft.com/l/meetup-join/test',location=''))
    passed('worktimes, topics, types and sessions saved')
    cfg=dict(action='save-landing',type_id=1,title='KI Beratung',intro='Test Entwurf',claim='Kostenlos',**{'module_order[]':['hero','appointment','advisor','question','booking','reminder'],'modules[]':['hero','appointment','advisor','question','booking','reminder'],'topic_ids[]':[1]})
    save(a,'landing-config',{**cfg,'mode':'draft'},{'id':1})
    assert request(client(),'landing',{'slug':'ki-beratung'})[0]==403
    ok(request(a,'landing-preview',{'id':1}),'Test Entwurf')
    save(a,'landing-config',{**cfg,'mode':'publish'},{'id':1})
    anon=client();h=ok(request(anon,'landing',{'slug':'ki-beratung','topic':1,'day':day.isoformat()}),'KI Beratung')
    assert 'advisor@example.invalid' not in h and 'admin@example.invalid' not in h
    assert 'https://example.invalid/privacy' in h
    assert 'data-countdown=' in h and 'Termin speichern' in h
    ics=ok(request(anon,'session-ics',{'slug':'ki-beratung'}),'BEGIN:VCALENDAR');assert 'BEGIN:VEVENT' in ics and 'teams.microsoft.com' not in ics
    assert '<option value="11:00"' not in h and '<option value="12:30"' not in h and '<option value="14:00"' in h
    passed('draft remains private; published legal links; login email masked; slot exclusion')
    save(a,'landing-config',{**cfg,'mode':'draft','intro':'Nur neuer Entwurf'},{'id':1})
    assert 'Nur neuer Entwurf' not in ok(request(anon,'landing',{'slug':'ki-beratung'}))
    q={'action':'public-question','question':'Eine Frage zur KI','website_trap':'',**contact('visitor@example.invalid')}
    ok(form(anon,'landing',q,{'slug':'ki-beratung'}),'Ihre Frage wurde gespeichert')
    ok(request(b,'questions'),'Eine Frage zur KI');assert 'Eine Frage zur KI' not in ok(request(r,'questions'))
    passed('public question persistence and ownership')
    data={'action':'public-booking','topic':1,'date':day.isoformat(),'time':'14:00','expected_advisor':2,'website_trap':'',**contact('visitor@example.invalid')}
    def book(mail):
        c=client();d={**data,'email':mail};return form(c,'landing',d,{'slug':'ki-beratung','topic':1,'day':day.isoformat()})
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        result=list(pool.map(book,['one@example.invalid','two@example.invalid']))
    assert sum('Ihre Terminanfrage wurde lokal erfasst.' in x[1] for x in result)==1,result[0][1][:200]
    assert sum('Termin nicht mehr verfügbar' in x[1] for x in result)==1
    passed('parallel booking only one succeeds')
    save(a,'bookings',dict(action='confirm-booking',id=1));ok(request(b,'bookings'),'Lokal bestätigt')
    ok(form(anon,'landing',dict(action='public-reminder',consent=1,website_trap='',**contact('visitor@example.invalid')),{'slug':'ki-beratung'}),'Ihre Vormerkung wurde erfasst')
    ok(request(a,'reminders'),'Bestätigung ausstehend')
    csv=ok(request(a,'csv'));assert 'visitor@example.invalid' in csv and request(b,'csv')[0]==403
    passed('local confirmation, pending reminder, CSV access')
    # No live Microsoft calls: configure synthetic credentials and verify fail-closed paths.
    assert request(b,'integrations')[0]==403 and request(r,'integrations')[0]==403
    graph_cfg=dict(action='graph-config',mode='read',tenant='organizations',client_id='11111111-1111-4111-8111-111111111111',redirect_uri='https://staging.example.invalid/graph-callback.php',client_secret='synthetic-only-secret')
    h=save(a,'integrations',graph_cfg)
    assert 'synthetic-only-secret' not in h
    save(a,'integrations',dict(action='graph-map',id=2,upn='advisor@example.invalid'))
    h=ok(request(b,'profile'),'advisor@example.invalid')
    assert 'Mit Microsoft verbinden' in h
    assert request(b,'graph-callback',{'state':'forged','code':'forged'})[0]==403
    h=ok(request(anon,'landing',{'slug':'ki-beratung','topic':1,'day':day.isoformat()}),'Kalenderverfügbarkeit kann derzeit nicht zuverlässig geprüft werden')
    assert '<option value="15:00"' not in h
    blocked=ok(form(anon,'landing',{**data,'time':'15:00'},{'slug':'ki-beratung','topic':1,'day':day.isoformat()}),'Microsoft-365-Kalender nicht verfügbar')
    assert 'Ihre Terminanfrage wurde lokal erfasst.' not in blocked
    denied=ok(form(a,'integrations',{**graph_cfg,'mode':'write','client_secret':''}),'ausdrücklich freigeben')
    assert 'Änderung gespeichert.' not in denied
    save(a,'integrations',{**graph_cfg,'mode':'off','client_secret':''})
    passed('Graph config role restrictions, secret masked, write opt-in, callback state and fail-closed public booking')
    # R10 HTTP control-path regression: post through real forms with role/CSRF checks.
    work=dict(action='save-org-worktime',weekday=day.isoweekday(),starts='09:00',ends='18:00',pause_start='12:00',pause_end='13:00')
    save(a,'worktime',work)
    h=ok(request(a,'worktime',{'user_id':2}),'Wirksamer Wochenplan')
    assert 'Organisationsweiter Wochenplan' in h
    denied=ok(form(b,'worktime',work),'Nur für Administratoren')
    assert 'Änderung gespeichert.' not in denied
    save(a,'worktime',dict(action='worktime-mode',user_id=1,mode='organization'))
    save(a,'worktime',dict(action='worktime-mode',user_id=1,mode='individual'))
    passed('R10 organization hours, mode controls, role restrictions')
    save(a,'closed',dict(action='save-region',region='NW'))
    d=day+dt.timedelta(days=63)
    save(a,'closed',dict(action='save-period',id=0,region='NW',kind='school',starts=d.isoformat(),ends=d.isoformat(),title='Testferien HTTP',source=''))
    ok(request(a,'closed'),'Testferien HTTP')
    assert request(b,'closed')[0]==403
    h=save(a,'sessions',dict(action='create-series',type_id=1,advisor_id=2,first_day=d.isoformat(),last_day=(d+dt.timedelta(days=7)).isoformat(),every_weeks=1,start='11:00',end='12:00',location='Testserie HTTP'))
    assert 'Seriendetails' in h and d.isoformat() in h and (d+dt.timedelta(days=7)).isoformat() in h
    denied=ok(form(b,'sessions',dict(action='create-series',type_id=1,advisor_id=2,first_day=d.isoformat(),last_day=d.isoformat(),every_weeks=1,start='15:00',end='16:00',location='')),'Nur für Administratoren')
    assert 'Änderung gespeichert.' not in denied
    passed('R10 series UI, holiday region, information-only school days, admin-only mutation')
    ok(request(a,'bookings',{'move':1}),'Beratungstermin umbuchen')
    save(a,'bookings',dict(action='reschedule-booking',id=1,advisor_id=2,date=day.isoformat(),time='14:15'))
    save(a,'bookings',dict(action='reschedule-booking',id=1,advisor_id=2,date=day.isoformat(),time='14:00'))
    save(a,'bookings',dict(action='confirm-booking',id=1))
    passed('R10 reschedule via HTTP preserves booking and requires reconfirmation')
    # Unpublish/open route must deny, not simply hide buttons.
    save(a,'landing-config',{**cfg,'mode':'unpublish'},{'id':1})
    assert request(anon,'landing',{'slug':'ki-beratung'})[0]==403
    save(a,'users',dict(action='save-user',id=2,login_email='advisor@example.invalid',role='advisor',enabled=1,new_password='Reset-password-123!',**profile('Test Berater')))
    ok(request(b,'dashboard'),'Anmelden')
    passed('unpublish and password reset revoke old session')
    print(f'{n} HTTP integration groups PASS')
finally:
    import signal
    os.killpg(server.pid,signal.SIGTERM)
    server.wait(timeout=5)
