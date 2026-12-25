"""Isolated HTTP upgrade with existing credentials and explicit backup confirmation."""
import http.cookiejar, re, urllib.request, urllib.parse, urllib.error, sys
base="http://127.0.0.1:8766/"
def client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def call(opener,path="",data=None):
    try:
        with opener.open(base+path, urllib.parse.urlencode(data).encode() if data is not None else None, timeout=30) as r:
            return r.status,r.read().decode()
    except urllib.error.HTTPError as e:
        return e.code,e.read().decode()
def csrf(html):
    return re.search(r'name="csrf" value="([^"]+)"',html).group(1)
def check(test,label):
    if not test: raise RuntimeError("FAIL "+label)
    print("PASS "+label)
o=client()
status,html=call(o,"?public=1")
check(status==503,"public access blocked before migration")
status,html=call(o)
check(status==200 and "Anmelden" in html,"existing login available")
status,html=call(o,data={"csrf":csrf(html),"action":"login","email":"upgrade-admin@example.invalid","password":"CI-upgrade-admin-password-123!"})
check(status==200 and "Datenbankupdate R08.74" in html and "Migrationen: 14" in html,"admin sees migration gate after existing login")
token=csrf(html)
status,html=call(o,data={"csrf":token,"action":"update_database","backup":"0"})
check(status==403,"missing backup confirmation rejected")
v=client();_,html=call(v)
status,html=call(v,data={"csrf":csrf(html),"action":"login","email":"upgrade-viewer@example.invalid","password":"CI-upgrade-viewer-password-123!"})
check(status==403,"viewer cannot run update")
status,html=call(o,data={"csrf":token,"action":"update_database","backup":"1"})
check(status==200 and "Dashboard" in html and "Datenbankupdate R08.74 abgeschlossen" in html,"backup-confirmed update reaches dashboard")
check(call(o,"?page=landing")[0]==200,"existing landingpages available")
check(call(o,"?page=sessions")[0]==200,"existing recurring sessions available")
check(call(o,"?page=reports")[0]==200,"new attendance statistics available")
check(call(o,"?public=1")[0]==200,"existing public URL available")
