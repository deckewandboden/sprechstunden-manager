import copy, json, tempfile, threading, urllib.request as ur, urllib.error as ue, urllib.parse as up, http.cookiejar, pathlib, unittest
import server as app
class Integration(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp=tempfile.TemporaryDirectory();app.DATA=pathlib.Path(cls.tmp.name)
        s=json.loads((app.ROOT/'seed.json').read_text());app.write('state.json',{'revision':0,'state':s})
        app.write('passwords.json',{str(u['id']):app.password_hash('Testing-Password-123!') for u in s['users']})
        cls.http=app.ThreadingHTTPServer(('127.0.0.1',0),app.Handler);cls.base='http://127.0.0.1:'+str(cls.http.server_port);threading.Thread(target=cls.http.serve_forever,daemon=True).start()
    @classmethod
    def tearDownClass(cls):cls.http.shutdown();cls.http.server_close();cls.tmp.cleanup()
    def client(self):return ur.build_opener(ur.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    def req(self,c,path,body=None,csrf=None,form=False):
        data=None if body is None else (up.urlencode(body).encode() if form else json.dumps(body).encode())
        head={'Content-Type':'application/x-www-form-urlencoded' if form else 'application/json'}
        if csrf:head['X-CSRF-Token']=csrf
        req=ur.Request(self.base+path,data=data,headers=head)
        try:
            with c.open(req,timeout=10) as res:return res.status,res.read()
        except ue.HTTPError as ex:return ex.code,ex.read()
    def login(self,email,pw='Testing-Password-123!'):
        c=self.client();status,_=self.req(c,'/login',{'email':email,'password':pw},form=True);self.assertEqual(status,200)
        return c,json.loads(self.req(c,'/api/session')[1])
    def test_01_unauthenticated(self):
        c=self.client();self.assertEqual(self.req(c,'/api/state')[0],401);self.assertIn(b'Passwort',self.req(c,'/')[1]);self.assertEqual(self.req(c,'/api/graph-calendar',{})[0],401)
    def test_02_login_and_admin(self):
        c,a=self.login('markus@example.invalid');self.assertEqual(a['role'],'Administrator')
        self.assertEqual(self.req(c,'/api/password',{'user':1,'password':'Invalid-Request-123!'},a['csrf'])[0],403)
        d=json.loads(self.req(c,'/api/state')[1]);other=next(o for o in d['state']['outlook'] if o['id']==202);self.assertEqual(other['title'],'Termin reserviert')
        self.assertEqual(next(o for o in d['state']['outlook'] if o['id']==201)['title'],'Projektbesprechung')
        self.assertEqual(self.req(c,'/api/state',{})[0],403)
        d['state']['users'][1]['company']='Partner Test GmbH';r=self.req(c,'/api/state',d,a['csrf']);self.assertEqual(r[0],200,r[1]);self.assertEqual(json.loads(self.req(c,'/api/state')[1])['state']['users'][1]['company'],'Partner Test GmbH')
        self.assertEqual(self.req(c,'/api/state',d,a['csrf'])[0],409)
    def test_03_consultant(self):
        c,a=self.login('alex@example.invalid');self.assertEqual(a['role'],'Berater')
        d=json.loads(self.req(c,'/api/state')[1]);self.assertTrue(all(o['advisor']==2 for o in d['state']['outlook']));self.assertNotIn('email',next(u for u in d['state']['users'] if u['id']==1))
        self.assertEqual(self.req(c,'/api/graph-calendar',{'advisor':1,'month':'2027-01'},a['csrf'])[0],403)
        self.assertEqual(self.req(c,'/api/graph-secret',{'connection':1,'secret':'forbidden'},a['csrf'])[0],403)
        forged=copy.deepcopy(d);forged['state']['users'][0]['role']='Leser';self.assertEqual(self.req(c,'/api/state',forged,a['csrf'])[0],403)
        own=next(u for u in d['state']['users'] if u['id']==2);own['phone']='030 123';r=self.req(c,'/api/state',d,a['csrf']);self.assertEqual(r[0],200,r[1])
        self.assertEqual(self.req(c,'/api/password',{'user':1,'password':'Unauthorized-123!'},a['csrf'])[0],403)
        self.assertEqual(self.req(c,'/api/password',{'user':2,'current':'wrong','password':'New-Password-123!'},a['csrf'])[0],403)
        self.assertEqual(self.req(c,'/api/password',{'user':2,'current':'Testing-Password-123!','password':'New-Password-123!'},a['csrf'])[0],200)
        self.req(c,'/api/logout',{},a['csrf']);self.assertEqual(self.req(c,'/api/state')[0],401)
        self.login('alex@example.invalid','New-Password-123!')
    def test_04_reader(self):
        c,a=self.login('sam@example.invalid');d=json.loads(self.req(c,'/api/state')[1]);d['state']['organization']['name']='Fake';self.assertEqual(self.req(c,'/api/state',d,a['csrf'])[0],403)
    def test_05_graph(self):
        c,a=self.login('markus@example.invalid');d=json.loads(self.req(c,'/api/state')[1]);s=d['state'];s['connections']=[{'id':1,'name':'Fixture','tenant':'00000000-0000-0000-0000-000000000001','client':'00000000-0000-0000-0000-000000000002'}];s['users'][1].update({'graphConnection':'1','mailbox':'alex@example.invalid'});r=self.req(c,'/api/state',d,a['csrf']);self.assertEqual(r[0],200,r[1])
        self.assertEqual(self.req(c,'/api/graph-secret',{'connection':1,'secret':'fixture-do-not-expose'},a['csrf'])[0],200)
        old=app.request_json;calls=[]
        def fixture(url,headers=None,data=None,method=None):
            calls.append(url)
            if 'login.microsoftonline.com' in url:return {'access_token':'fixture-token'}
            return {'value':[{'id':'private-1','subject':'Geheimes Arztgespräch','start':{'dateTime':'2027-01-18T12:00:00.0000000'},'end':{'dateTime':'2027-01-18T13:00:00.0000000'},'sensitivity':'private','showAs':'busy','isCancelled':False}]}
        app.request_json=fixture
        try:
            self.assertEqual(self.req(c,'/api/graph-test',{'connection':1},a['csrf'])[0],200)
            status,b=self.req(c,'/api/graph-calendar',{'advisor':0,'month':'2027-01'},a['csrf']);self.assertEqual(status,200,b);res=json.loads(b);self.assertTrue(any(x.get('title')=='Termin reserviert' for x in res['state']['outlook']));self.assertNotIn(b'Geheimes Arztgespr',b);self.assertNotIn(b'fixture-do-not-expose',b);self.assertTrue(any('calendarView?' in url for url in calls))
            advisor,aa=self.login('alex@example.invalid','New-Password-123!');p=json.loads(self.req(advisor,'/api/state')[1]);self.assertTrue(any(x.get('title')=='Geheimes Arztgespräch' for x in p['state']['outlook']))
            self.assertNotIn('fixture-do-not-expose',json.dumps(p))
        finally:app.request_json=old
    def test_06_public_landing(self):
        c,a=self.login('markus@example.invalid')
        d=json.loads(self.req(c,'/api/state')[1]);d['state']['landingpages']['1']={'title':'KI-Sprechstunde Test','intro':'Fragen willkommen','lead':'Willkommen','claim':'Kostenlos','color':'#0054a6','enabled':True,'modules':[{'id':'hero','enabled':True},{'id':'appointment','enabled':True},{'id':'advisor','enabled':True},{'id':'question','enabled':True},{'id':'booking','enabled':False},{'id':'reminder','enabled':True},{'id':'footer','enabled':True}]}
        r=self.req(c,'/api/state',d,a['csrf']);self.assertEqual(r[0],200,r[1])
        anon=self.client();status,b=self.req(anon,'/landing/1');self.assertEqual(status,200);self.assertIn(b'KI-Sprechstunde Test',b);self.assertNotIn(b'Testbuchung erfassen',b);self.assertIn(b'Datenschutz',b)
        self.assertEqual(self.req(anon,'/landing/2')[0],404)
        status,b=self.req(anon,'/landing/1',{'kind':'question','first':'Test','last':'Besucher','email':'visitor@example.invalid','company':'Demo','question':'Wie funktioniert das?'},form=True);self.assertEqual(status,200,b[:500])
        d=json.loads(self.req(c,'/api/state')[1]);self.assertTrue(any(x['text']=='Wie funktioniert das?' for x in d['state']['questions']))
        self.assertEqual(self.req(anon,'/api/state')[0],401)
if __name__=='__main__':unittest.main(verbosity=2)
