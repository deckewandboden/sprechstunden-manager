"""Fresh deployment over actual HTTPS, not PHP's development-server bypass."""
import http.cookiejar, re, secrets, ssl, subprocess, urllib.request, urllib.parse, urllib.error
base = "https://localhost:9443/"
ctx = ssl.create_default_context(cafile="/etc/ssl/certs/sm-test.crt")
o = urllib.request.build_opener(urllib.request.HTTPSHandler(context=ctx),
                               urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def call(path="", data=None):
    url=path if path.startswith("http:") else base+path
    try:
        with o.open(url, urllib.parse.urlencode(data).encode() if data is not None else None, timeout=30) as r:
            return r.status,r.read().decode(),r.headers
    except urllib.error.HTTPError as e:
        return e.code,e.read().decode(),e.headers
def ck(ok,label):
    if not ok: raise RuntimeError("FAIL "+label)
    print("PASS "+label)
def csrf(html):
    return re.search(r'name="csrf" value="([^"]+)"',html).group(1)
ck(call("http://127.0.0.1:9080/")[0]==403,"insecure HTTP rejected")
status, html, headers = call()
ck(status==503 and "Einrichtung ausstehend" in html,"install blocked without private setup key")
key=secrets.token_hex(32)
subprocess.run(["sudo","-u","www-data","sh","-c","umask 077; cat > /var/www/sm-isolated/private/setup.key"],input=key.encode(),check=True)
status,html,headers=call()
ck(status==200 and "Installationsschlüssel" in html,"installer available through HTTPS")
ck("max-age=" in headers.get("Strict-Transport-Security",""),"HSTS present")
password="CI-apache-admin-123!"
form={"csrf":csrf(html),"action":"install","setup_key":key,"db_host":"127.0.0.1","db_port":"3306","db_name":"sm_apache_test","db_user":"sm_apache_test","db_password":"ci-apache-only","organization":"Apache CI","admin_email":"apache-admin@example.invalid","admin_password":password,"confirm_password":password}
status,html,_=call(data=form|{"setup_key":"wrong"})
ck(status in (403,422) and "ungültig" in html.lower(),"wrong setup key rejected")
status,html,_=call()
form["csrf"]=csrf(html)
status,html,headers=call(data=form)
ck(status==200 and "Anmelden" in html,"fresh package installed successfully")
ck(subprocess.run(["sudo","test","-e","/var/www/sm-isolated/private/setup.key"]).returncode!=0,"setup key removed")
status,html,headers=call(data={"csrf":csrf(html),"action":"login","email":"apache-admin@example.invalid","password":password})
ck(status==200 and "Dashboard" in html,"admin logged in over real TLS")
status,html,_=call("?page=modules")
ck(status==200,"module management available")
status,html,_=call(data={"csrf":csrf(html),"action":"module_toggle","module":"consultations","enabled":"1"})
ck(status==200,"consultations enabled")
for path in ("?page=sessions","?page=types","?page=landing","?page=profiles","?page=portal_design","?page=account","?page=modules"):
    ck(call(path)[0]==200,path+" renders")
for path in ("private/config.json","private/mfa.key","app/PortalStore.php","database/migrations/027_group_registration.sql",".htaccess"):
    ck(call(path)[0] in (403,404),path+" unavailable")
