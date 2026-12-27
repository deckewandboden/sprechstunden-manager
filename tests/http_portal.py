"""HTTP end-to-end against the isolated CI webspace DB. No real network or recipients."""
import datetime as dt
import base64
import hashlib
import json
from pathlib import Path
import hmac
import struct
import time
import http.cookiejar
import re
import urllib.error
import urllib.parse
import urllib.request
BASE = "http://127.0.0.1:8765/"
PASS = "CI-web-only-password-123!"
N = 0
def check(ok, label):
    global N
    if not ok: raise AssertionError(label)
    N += 1
    print(f"PASS {N:02} {label}", flush=True)
def browser(): return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def request(client, path="", data=None):
    body = urllib.parse.urlencode(data, doseq=True).encode() if data is not None else None
    try:
        with client.open(BASE+path, body, timeout=10) as r: return r.status, r.read().decode("utf-8-sig"), r.headers
    except urllib.error.HTTPError as e: return e.code, e.read().decode("utf-8-sig"), e.headers
def token(html): return re.search(r'name="csrf" value="([a-f0-9]{64})"', html).group(1)
def get(client, path=""): return request(client, path)
def post(client, html, action, expected=200, **fields):
    status, page, _ = request(client, "", {"csrf":token(html), "action":action, **fields})
    if status != expected: raise AssertionError(f"{action}: {status} expected {expected}; {page[-800:]}")
    return page
admin = browser()
status, setup, headers = get(admin)
check(status == 200 and "Installationsschlüssel" in setup, "Web installer visible with key")
check("no-store" in headers["Cache-Control"], "No caching")
check("frame-ancestors 'none'" in headers["Content-Security-Policy"], "Clickjacking protection")
data = dict(setup_key="wrong",db_host="127.0.0.1",db_port="3306",db_name="sm_web_test",db_user="sm_web_test",db_password="ci-web-db-only",organization="CI Webspace",admin_email="webadmin@example.invalid",admin_password=PASS,confirm_password=PASS)
post(admin, setup, "install", 422, **data)
check(get(admin)[0]==200, "Invalid setup key rejected, retry possible")
data["setup_key"] = "ci-setup-unique-key-0123456789-abcdef"
for fields,label in [({"organization":" "},"Organisation:"),({"admin_email":"invalid"},"Administrator-E-Mail:"),({"admin_password":"short","confirm_password":"short"},"Administrator-Passwort:")]:
    rejected=post(admin,get(admin)[1],"install",422,**{**data,**fields})
    check(label in rejected,"Field-specific install error: "+label)
    check(get(admin)[0]==200,"Installer remains retryable")
bad=post(admin,get(admin)[1],"install",422,**{**data,"db_password":"invalid-ci-probe-password"})
check("Installation fehlgeschlagen: Datenbankverbindung." in bad and "SQLSTATE" in bad,"Safe database diagnostic")
check("invalid-ci-probe-password" not in bad and "ci-setup-unique-key" not in bad,"Diagnostic does not expose secrets")
check(get(admin)[0]==200,"Database failure remains retryable")
login = post(admin, get(admin)[1], "install", **data)
check("Anmelden" in login and "Installationsschlüssel" not in login, "Install complete and locked")
check(get(admin, "?page=dashboard")[0]==401, "Anonymous dashboard denied")
check(request(admin,"",{"action":"login","email":"webadmin@example.invalid","password":PASS})[0]==403, "POST without CSRF rejected")
post(admin, login, "login", 401, email="webadmin@example.invalid", password="wrong")
dashboard=post(admin,get(admin)[1],"login",email="webadmin@example.invalid",password=PASS)
check("Dashboard" in dashboard and "CI Webspace" in dashboard, "Admin authenticated")
account=get(admin,"?page=account&section=profile")[1]
check('"internal_avatar"' in account and '"public_avatar"' in account and 'master-profile-grid' in account and 'Mein Profil' in account and 'Öffentliches Profil' in account,"Own images available with consultations disabled")
personal=dict(name="CI Internal Name",mode="dark",colors="contrast",density="compact",motion="1")
account=post(admin,get(admin,"?page=account")[1],"personal_preferences",**personal)
check('data-theme="dark"' in account and 'data-density="compact"' in account and 'data-reduced-motion="1"' in account,"Personal choices applied independently")
account=post(admin,account,"personal_preferences",name="",mode="organization",colors="organization",density="organization",motion="0")
check('data-reduced-motion="0"' in account,"Personal default restored")
status,frame,headers=get(admin,"?design_preview=0")
check(status==200 and "Nächster Termin" in frame and "landing-hero" in frame,"Original reference preview before any configuration")
check("frame-ancestors 'self'" in headers["Content-Security-Policy"] and "form-action 'none'" in headers["Content-Security-Policy"],"Only authenticated preview allows same-origin framing, no submit")
check(get(browser(),"?design_preview=0")[0]==403,"Anonymous theme frame denied")
page=get(admin,"?page=modules")[1]
post(admin,page,"modules",**{"modules[]":["consultations","appointments","contacts","questions","calendar","reminders","reports"]})
check(get(admin,"?page=integrations")[0]==200 and "deaktiviert" in get(admin,"?page=integrations")[1], "Inactive connector status accessible; operations remain guarded")
page=get(admin,"?page=users")[1]
post(admin,page,"user_create",email="webadvisor@example.invalid",password=PASS,role="advisor")
page=get(admin,"?page=users")[1]
post(admin,page,"user_create",email="webviewer@example.invalid",password=PASS,role="viewer")
check("webadvisor@example.invalid" in get(admin,"?page=users")[1], "Advisor created")
page=get(admin,"?page=organization")[1]
post(admin,page,"organization",name="CI Webspace",timezone="UTC")
page=get(admin,"?page=types")[1]
post(admin,page,"type_create",name="Web consultation",duration="30")
page=get(admin,"?page=landing")[1]
type_id=re.search(r'name="id" value="(\d+)"',page).group(1)
check(get(browser(),"?public="+type_id)[0]==403,"Unpublished landing denied")
policy_page=get(admin,"?page=types")[1]
check("Buchungsvorlauf" in policy_page,"Policy form rendered")
policy=dict(id=type_id,lead_hours="12",horizon_days="30",buffer_minutes="10",reminder_hours="12")
post(admin,policy_page,"type_policy",422,**{**policy,"horizon_days":"0"})
policy_page=post(admin,get(admin,"?page=types")[1],"type_policy",**policy)
check('name="buffer_minutes" type="number" value="10"' in policy_page,"Booking policy persisted")

fields=dict(id=type_id,title="Web public title",intro="CI introduction",lead="CI subtitle",claim="CI claim",privacy="https://example.invalid/privacy",imprint="https://example.invalid/imprint",publish="1")
post(admin,page,"landing_save",**fields)
guest=browser()
status,landing,_=get(guest,"?public="+type_id)
check(status==200 and "Web public title" in landing,"Public landing available")
check('class="landing-hero hero' in landing and "CI subtitle" in landing and "CI claim" in landing,"Original hero structure and editable text rendered")
check("webadvisor@example.invalid" not in landing and "webadmin@example.invalid" not in landing, "Login emails not exposed")
calendar=get(admin,"?page=calendar")[1]
advisor_id=re.search(r'<select name="advisor" required><option value="(\d+)"',calendar).group(1)
start=(dt.datetime.now(dt.timezone.utc)+dt.timedelta(days=7)).replace(hour=10,minute=0,second=0,microsecond=0)
post(admin,calendar,"hours_add",advisor=advisor_id,weekday=str(start.isoweekday()),start="09:00",end="17:00")
page=get(admin,"?page=bookings")[1]
post(admin,page,"slot_create",advisor=advisor_id,type=type_id,start=start.strftime("%Y-%m-%dT%H:%M"))
status,landing,_=get(guest,"?public="+type_id)
slot=re.search(r'<select name="slot" required><option value="(\d+)"',landing).group(1)
check("Verbindlich buchen" in landing,"New slot public")
check("12 Stunden Vorlauf" in landing,"Public configured lead displayed")
booking=dict(type=type_id,slot=slot,name="Web test contact",email="webcontact@example.invalid",privacy="1")
booked=post(guest,landing,"public_book",**booking)
check("Termin wurde gespeichert" in booked,"Anonymous booking and redirect")
check("Derzeit keine freien Termine" in booked,"Booked time hidden")
error_page=post(guest,booked,"public_book",422,**booking)
check("Termin nicht mehr verfügbar" in error_page,"Duplicate public booking rejected")
check('href="?public='+type_id+'"' in error_page and 'href="https://example.invalid/privacy"' in error_page and 'href="https://example.invalid/imprint"' in error_page,"Public validation error retains landing return link and legal links")
landing=get(guest,"?public="+type_id)[1]
question=post(guest,landing,"public_question",type=type_id,name="Web test contact",email="webcontact@example.invalid",privacy="1",subject="CI subject",body="<script>alert(1)</script>")
check("Ihre Frage wurde gespeichert" in question,"Public question stored")
qpage=get(admin,"?page=questions")[1]
check("&lt;script&gt;alert(1)&lt;/script&gt;" in qpage and "<script>alert(1)</script>" not in qpage,"HTML escaping")
qid=re.search(r'name="id" value="(\d+)"',qpage).group(1)
post(admin,qpage,"question",id=qid,status="in_progress",advisor=advisor_id)
advisor=browser()
post(advisor,get(advisor)[1],"login",email="webadvisor@example.invalid",password=PASS)
check(get(advisor,"?page=contacts")[0]==403,"Advisor denied contacts")
check("CI subject" in get(advisor,"?page=questions")[1],"Advisor assigned question visible")
viewer=browser()
post(viewer,get(viewer)[1],"login",email="webviewer@example.invalid",password=PASS)
check(get(viewer,"?page=reports")[0]==200,"Viewer report available")
check(get(viewer,"?export=contacts")[0]==403,"Viewer CSV forbidden")
post(viewer,get(viewer,"?page=reports")[1],"user_create",403,email="evil@example.invalid",password=PASS,role="administrator")
check(True,"Viewer forged POST denied")
# Graph setup HTTP routes: all fixtures use local configuration validation, not real Microsoft requests.
graph_cfg=Path(__file__).resolve().parents[1]/"private/config.json"
graph_original=graph_cfg.read_text()
if "dbname=sm_web_test" not in json.loads(graph_original)["database"]["dsn"]: raise RuntimeError("Not isolated")
graph_fields=dict(tenant_id="not-guid",client_id="00000000-0000-0000-0000-000000000002",client_secret="GRAPH-HTTP-SECRET-FIXTURE",confirm="1",revision="legacy",**{f"mailboxes[{advisor_id}]":"calendar@example.invalid",f"mailbox_users[{advisor_id}]":"login@example.invalid"})
post(admin,get(admin,"?page=dashboard")[1],"graph_save",403,**graph_fields)
check(True,"Disabled Graph module rejects forged POST")
post(admin,get(admin,"?page=modules")[1],"modules",**{"modules[]":["consultations","appointments","contacts","questions","calendar","reminders","integrations","reports"]})
graph_page=get(admin,"?page=integrations")[1]
check("Verbindung prüfen und aktivieren" in graph_page and f'name="mailboxes[{advisor_id}]"' in graph_page,"Graph setup includes advisor mailbox fields")
check('name="client_secret" type="password" value=""' in graph_page,"Secret input masked and blank")
check(get(viewer,"?page=integrations")[0]==403 and get(advisor,"?page=integrations")[0]==403,"Graph settings admin only")
post(viewer,get(viewer,"?page=reports")[1],"graph_save",403,**graph_fields)
check(True,"Non-admin Graph mutation denied")
post(guest,landing,"graph_save",401,**graph_fields)
check(True,"Anonymous Graph mutation denied")
check(request(admin,"",{"action":"graph_save",**graph_fields})[0]==403,"Graph CSRF enforced")
error_graph=post(admin,graph_page,"graph_save",422,**graph_fields)
check("gültige GUIDs" in error_graph and "GRAPH-HTTP-SECRET-FIXTURE" not in error_graph,"Safe Graph validation message")
check("calendar@example.invalid" in error_graph and "not-guid" in error_graph,"Non-secret draft preserved on error")
check(graph_cfg.read_text()==graph_original,"Failed setup does not overwrite private configuration")
try:
    corrupted=json.loads(graph_original)
    corrupted["graph"]={"readonly_enabled":True,"client_secret":"GRAPH-HTTP-SECRET-FIXTURE"}
    graph_cfg.write_text(json.dumps(corrupted))
    graph_page=get(admin,"?page=integrations")[1]
    check("Graph-Konfiguration ungültig" in graph_page and "GRAPH-HTTP-SECRET-FIXTURE" not in graph_page,"Invalid config diagnosable without secret")
    check(get(admin,"?page=dashboard")[0]==200,"Invalid Graph config does not block admin")
    post(admin,graph_page,"graph_disable",422,revision="legacy",confirm="0")
    disabled=post(admin,graph_page,"graph_disable",revision="legacy",confirm="1")
    check("Graph deaktiviert" in disabled and json.loads(graph_cfg.read_text())["graph"]["readonly_enabled"] is False,"Graph disable persisted via HTTP")
    revision=json.loads(graph_cfg.read_text())["graph"]["revision"]
    remove=post(admin,disabled,"graph_remove",revision=revision,confirm="1")
    check("Graph-Zugangsdaten entfernt" in remove and "client_secret" not in json.loads(graph_cfg.read_text())["graph"],"Graph removal persisted via HTTP")
finally:
    graph_cfg.write_text(graph_original)
# Restore prior fixture module selection; browser checks enable Graph separately.
post(admin,get(admin,"?page=modules")[1],"modules",**{"modules[]":["consultations","appointments","contacts","questions","calendar","reminders","reports"]})
detail_path="?question_detail="+qid
status,detail,_=get(admin,detail_path)
check(status==200 and "Interne Notizen" in detail,"Admin question detail")
check(get(advisor,detail_path)[0]==200,"Assigned advisor detail")
check(get(viewer,detail_path)[0]==403,"Viewer detail denied")
check(get(guest,detail_path)[0]==401,"Anonymous detail denied")
detail=post(advisor,get(advisor,detail_path)[1],"question_note",id=qid,note="Internal <CI> note")
check("Internal &lt;CI&gt; note" in detail,"Advisor note persisted and escaped")
detail=post(admin,get(admin,detail_path)[1],"question_answer",id=qid,answer="Internal answer draft",prepared="1")
check("Internal answer draft" in detail and "Entwurf erzeugt" in detail,"Answer prepared in detail")
check('name="prepared" value="1" checked' not in detail,"Editing a prepared answer requires a new explicit confirmation")
check("Internal answer draft" not in get(guest,"?public="+type_id)[1],"Prepared answer not public")

status,csv,headers=get(admin,"?export=contacts")
check(status==200 and "webcontact@example.invalid" in csv and "attachment" in headers["Content-Disposition"],"Admin CSV download")
status,ics,headers=get(admin,"?calendar_export="+slot)
check(status==200 and "BEGIN:VCALENDAR" in ics and "text/calendar" in headers["Content-Type"],"Authenticated calendar export")
check(get(viewer,"?calendar_export="+slot)[0]==403,"Viewer calendar export denied")
check(get(guest,"?calendar_export="+slot)[0]==401,"Anonymous calendar export denied")
page=get(admin,"?page=bookings")[1]
post(admin,page,"slot_reschedule",id=slot,start=(start+dt.timedelta(hours=1)).strftime("%Y-%m-%dT%H:%M"))
status,after,_=get(admin,"?calendar_export="+slot)
check(status==200 and "SEQUENCE:1" in after,"Calendar export revision after move")
check(re.search(r"UID:([^\r\n]+)",ics).group(1)==re.search(r"UID:([^\r\n]+)",after).group(1),"Stable calendar UID")
week=get(admin,"?page=calendar&week="+start.strftime("%Y-%m-%d")+"&advisor_filter="+advisor_id)[1]
check("Wochenkalender" in week and "Web consultation" in week,"Filtered weekly calendar")
check("webcontact@example.invalid" not in week,"Weekly calendar omits contact email")
check(get(advisor,"?page=calendar&advisor_filter=99999")[0]==403,"Advisor foreign calendar denied")
check(get(admin,"?page=calendar&week=2027-02-31")[0]==422,"Invalid date denied")
consent=get(guest,"?consent=confirm")[1]
check("Bitte bestätigen" in consent,"Consent GET requires explicit POST")
post(guest,consent,"consent_confirm",422,token="a"*64)
check(True,"Invalid confirmation token rejected")
page=get(admin,"?page=bookings")[1]
post(admin,page,"slot_cancel",id=slot,reason="CI cancelled")
status,canceled,_=get(admin,"?calendar_export="+slot)
check(status==200 and "STATUS:CANCELLED" in canceled,"Cancelled calendar export")
queue=get(admin,"?page=reminders")[1]
check(queue.index("Beratungstermine · Versandaufträge") < queue.index("Separate Terminankündigungs-Einwilligungen") < queue.index("Nachrichten &amp; Versandhistorie") < queue.index('id="reminder-monitor"'),"Reminder record tables in approved workflow order; diagnostics separate")
check("Empfänger (aktuell)" in queue and "Terminabsage" in queue and "webcontact@example.invalid" in queue,"Reminder delivery rows have action label and recipient")
job=re.search(r'href="\?mail_preview=(\d+)"',queue).group(1)
status,preview,_=get(admin,"?mail_preview="+job)
check(status==200 and "Nur Vorschau" in preview and "Terminabsage" in preview,"Mail preview generated")
check(get(advisor,"?mail_preview="+job)[0]==403,"Advisor global mail preview denied")
check(get(guest,"?mail_preview="+job)[0]==401,"Anonymous mail preview denied")
monitor_after=post(admin,queue,"jobs_test")
check('id="reminder-monitor" open' in monitor_after,"Test action returns to open operational monitor")
check("Entwurf erzeugt" in get(admin,"?page=reminders")[1],"Queue renders cancellation")
check("Storniert" in get(admin,"?page=bookings")[1],"Booking cancelled")
qpage=get(admin,"?page=questions")[1]
post(admin,qpage,"question",id=qid,status="closed",advisor=advisor_id)
contacts=get(admin,"?page=contacts")[1]
contact_id=re.search(r'name="action" value="contact_archive"><input type="hidden" name="id" value="(\d+)"',contacts).group(1)
contacts=post(admin,contacts,"contact_archive",id=contact_id)
check("Archivierte Kontakte" in contacts and 'value="contact_restore"' in contacts,"Contact archived in UI")
check("webcontact@example.invalid" not in get(admin,"?export=contacts")[1],"Archived contact excluded from export")
contacts=post(admin,contacts,"contact_restore",id=contact_id)
check("webcontact@example.invalid" in get(admin,"?export=contacts")[1],"Restored contact available in export")
check("Internal answer draft" in get(admin,detail_path)[1],"Question history retained")
sections={"section_0":"bookings","section_1":"topics","section_2":"none","section_3":"none","section_4":"none"}
page=get(admin,"?page=landing")[1]
post(admin,page,"landing_save",**{**fields,**sections,"title":"Hidden question page"})
hidden=get(guest,"?public="+type_id)[1]
check("Hidden question page" in hidden and "Frage übermitteln" not in hidden,"Published section hidden")
post(guest,question,"public_question",403,type=type_id,name="CI",email="webcontact@example.invalid",privacy="1",subject="Denied",body="Denied")
check(True,"Hidden question direct POST forbidden")
page=get(admin,"?page=landing")[1]
versions=re.findall(r'name="action" value="landing_restore"><input type="hidden" name="id" value="\d+"><input type="hidden" name="version" value="(\d+)"',page)
check(len(versions)>=2,"Landing versions shown")
post(admin,page,"landing_restore",id=type_id,version=versions[-1])
check("Hidden question page" in get(guest,"?public="+type_id)[1],"Restore not immediately public")
check("Web public title" in get(admin,"?preview="+type_id)[1],"Restored preview")
post(admin,get(admin,"?page=landing")[1],"landing_save",**fields)

page=get(admin,"?page=modules")[1]
post(admin,page,"modules",**{"modules[]":["consultations","contacts"]})
check(get(admin,"?page=questions")[0]==403,"Module disabled on direct route")
old_landing=landing
landing=get(guest,"?public="+type_id)[1]
check("Frage übermitteln" not in landing,"Disabled public form hidden")
post(guest,old_landing,"public_question",403,type=type_id,name="Web test",email="webcontact@example.invalid",privacy="1",subject="Denied",body="Denied")
check(True,"Disabled public form POST denied")
page=get(admin,"?page=modules")[1]
post(admin,page,"modules",**{"modules[]":["consultations","appointments","contacts","questions","calendar","reminders","reports"]})
# Account security tests use a dedicated synthetic viewer. Existing browser admin stays unchanged.
page=get(admin,"?page=users")[1]
post(admin,page,"user_create",email="websecure@example.invalid",password=PASS,role="viewer")
page=get(admin,"?page=users")[1]
secure_row=next(row for row in re.findall(r'<tr>.*?</tr>',page,re.S) if 'websecure@example.invalid' in row)
secure_id=re.search(r'href="\?reset_user=(\d+)"',secure_row).group(1)
secure=browser()
post(secure,get(secure)[1],"login",email="websecure@example.invalid",password=PASS)
account=get(secure,"?page=account&section=profile")[1]
check("Mehrfaktor-Anmeldung" in account,"MFA account control visible")
post(secure,account,"mfa_begin",422,password="wrong")
account=post(secure,get(secure,"?page=account&section=profile")[1],"mfa_begin",password=PASS)
secret=re.search(r'class="secret-value"><code>([A-Z2-7]{32})</code>',account).group(1)
check(len(secret)==32,"Enrollment manual authenticator key")
def authenticator(secret):
    digest=hmac.new(base64.b32decode(secret),struct.pack(">Q",int(time.time())//30),hashlib.sha1).digest()
    off=digest[-1]&15
    return str((struct.unpack(">I",digest[off:off+4])[0]&0x7fffffff)%1000000).zfill(6)
post(secure,account,"mfa_enable",422,password=PASS,second="invalid")
account=get(secure,"?page=account&section=profile")[1]
code_page=post(secure,account,"mfa_enable",password=PASS,second=authenticator(secret))
codes=re.findall(r'<li><code>([a-f0-9]{8}-[a-f0-9]{8})</code></li>',code_page)
check(len(codes)==10 and secret not in code_page,"Recovery codes one-time view")
check(get(secure,"?page=dashboard")[0]==401,"Enrollment invalidates session")
challenge=post(secure,get(secure)[1],"login",email="websecure@example.invalid",password=PASS)
check("Zweitfaktor bestätigen" in challenge,"Password stage requires MFA")
check(get(secure,"?page=dashboard")[0]==401,"Password-stage direct dashboard denied")
post(secure,get(secure,"?mfa=1")[1],"mfa_login",401,second="invalid")
dashboard=post(secure,get(secure,"?mfa=1")[1],"mfa_login",second=codes[0])
check("Dashboard" in dashboard,"Recovery code completes web login")
account=get(secure,"?page=account&section=profile")[1]
check("9 Wiederherstellungscodes verfügbar" in account and secret not in account,"Used recovery code removed; secret not shown")
check(get(secure,"?reset_user="+secure_id)[0]==403,"Viewer cannot issue reset")
check(get(browser(),"?reset_user="+secure_id)[0]==401,"Anonymous reset issuance denied")
issued_page=get(admin,"?reset_user="+secure_id)[1]
post(admin,issued_page,"user_reset_issue",422,id=secure_id,password="wrong")
issued=post(admin,get(admin,"?reset_user="+secure_id)[1],"user_reset_issue",id=secure_id,password=PASS)
reset_code=re.search(r'id="reset-code">([a-f0-9]{64})</code>',issued).group(1)
check(len(reset_code)==64,"Admin issues one-time reset")
check(reset_code not in get(admin,"?page=users")[1],"Reset secret not retained in UI")
recovery=browser()
recover_page=get(recovery,"?recover=1")[1]
replacement="CI-web-recovery-password-456!"
post(recovery,recover_page,"password_recover",422,reset_token=reset_code,new=replacement,confirm="different")
post(recovery,get(recovery,"?recover=1")[1],"password_recover",reset_token=reset_code,new=replacement,confirm=replacement)
check(get(secure,"?page=dashboard")[0]==401,"Reset invalidates existing secure session")
post(recovery,get(recovery,"?recover=1")[1],"password_recover",422,reset_token=reset_code,new=PASS,confirm=PASS)
check(True,"Reset token replay rejected")
post(secure,get(secure)[1],"login",401,email="websecure@example.invalid",password=PASS)
challenge=post(secure,get(secure)[1],"login",email="websecure@example.invalid",password=replacement)
check("Zweitfaktor bestätigen" in challenge,"Reset leaves MFA enabled")
post(secure,get(secure,"?mfa=1")[1],"mfa_login",401,second=codes[0])
post(secure,get(secure,"?mfa=1")[1],"mfa_login",second=codes[1])
check(get(secure,"?page=account&section=profile")[0]==200,"Unused code works after reset")
rotated=post(secure,get(secure,"?page=account&section=profile")[1],"mfa_regenerate",password=replacement,second=codes[2])
new_codes=re.findall(r'<li><code>([a-f0-9]{8}-[a-f0-9]{8})</code></li>',rotated)
check(len(new_codes)==10 and not set(codes).intersection(new_codes),"Codes rotated")
post(secure,get(secure)[1],"login",email="websecure@example.invalid",password=replacement)
post(secure,get(secure,"?mfa=1")[1],"mfa_login",401,second=codes[3])
post(secure,get(secure,"?mfa=1")[1],"mfa_login",second=new_codes[0])
post(secure,get(secure,"?page=account&section=profile")[1],"mfa_disable",password=replacement,second=new_codes[1])
check(get(secure,"?page=dashboard")[0]==401,"Disable invalidates session")
dashboard=post(secure,get(secure)[1],"login",email="websecure@example.invalid",password=replacement)
check("Dashboard" in dashboard and "Zweitfaktor bestätigen" not in dashboard,"Authorized disable returns to password login")
# Aggregate reports use the same validated filters in HTML and CSV.
report_args=urllib.parse.urlencode(dict(from_=dt.date.today().isoformat(),until=start.date().isoformat(),type_filter=type_id)).replace("from_=","from=")
status,report,_=get(viewer,"?page=reports&"+report_args)
check(status==200 and "Web consultation" in report and "Buchungsquote" in report,"Viewer aggregate report")
status,csv,headers=get(viewer,"?export=report_appointments&"+report_args)
check(status==200 and "Web consultation" in csv and "attachment" in headers["Content-Disposition"],"Viewer filtered appointment CSV")
check("webcontact@example.invalid" not in csv and "webadvisor@example.invalid" not in csv,"Aggregate CSV privacy")
check(get(advisor,"?export=report_appointments&"+report_args)[0]==403,"Advisor aggregate export denied")
check(get(guest,"?export=report_questions&"+report_args)[0]==401,"Anonymous aggregate export denied")
check(get(viewer,"?page=reports&from=2027-02-31")[0]==422,"Invalid report date rejected")
check("CI subject" not in get(viewer,"?export=report_questions&"+report_args)[1],"Question report excludes body and subject")
check("Betriebsmonitor (manuelle Testläufe: kein Versand)" in get(admin,"?page=reminders")[1],"Worker monitor visible")

# Test optional mandatory administrator MFA with the isolated webspace configuration only.
cfg_path=Path(__file__).resolve().parents[1]/"private/config.json"
original_cfg=cfg_path.read_text()
cfg=json.loads(original_cfg)
if "dbname=sm_web_test" not in cfg["database"]["dsn"]: raise RuntimeError("Not the isolated webspace database")
try:
    cfg["security"]={"require_admin_mfa":True}
    cfg_path.write_text(json.dumps(cfg))
    account=get(admin,"?page=dashboard")[1]
    check("Einrichtung verpflichtend" in account,"Mandatory admin MFA redirects to setup")
    check(get(admin,"?page=users")[0]==403,"Unenrolled mandatory admin denied users")
    check(get(admin,"?page=account&export=contacts")[0]==403,"Mixed route cannot bypass mandatory MFA")
    post(admin,get(admin,"?page=account&section=profile")[1],"user_create",403,email="blocked@example.invalid",password=PASS,role="viewer")
    check(True,"Unenrolled mandatory admin forged mutation denied")
finally:
    cfg_path.write_text(original_cfg)
check(get(admin,"?page=users")[0]==200,"Explicit staging policy restored")
# Keep the synthetic MFA account enrolled for the actual isolated backup/restore test.
account=post(secure,get(secure,"?page=account&section=profile")[1],"mfa_begin",password=replacement)
secret=re.search(r'class="secret-value"><code>([A-Z2-7]{32})</code>',account).group(1)
post(secure,account,"mfa_enable",password=replacement,second=authenticator(secret))
check(get(secure,"?page=dashboard")[0]==401,"MFA backup fixture enrolled")
# White-label designer: real routes, CSRF, per-landing publication, portable templates, CSP.
theme_status,theme_page,theme_headers=get(admin,"?page=theme")
check(theme_status==200 and 'id="theme-editor"' in theme_page and 'id="theme-preview"' in theme_page,"Theme designer rendered")
nonce=re.search(r'<style nonce="([^"]+)">',theme_page).group(1)
check(f"'nonce-{nonce}'" in theme_headers["Content-Security-Policy"],"Server-rendered theme CSS authorized by request nonce")
check(get(viewer,"?page=theme")[0]==403 and get(advisor,"?page=theme")[0]==403,"Designer denied to non-admin roles")
check(get(guest,"?page=theme")[0]==401,"Anonymous designer denied")
status,exported,headers=get(admin,"?export=theme")
base_design=json.loads(exported)
check(status==200 and base_design["format"]=="sprechstunden-manager/theme/v1" and "attachment" in headers["Content-Disposition"],"Named theme export")
check(get(viewer,"?export=theme")[0]==403 and get(guest,"?export=theme")[0]==401,"Theme export authorization")
custom={**base_design["design"],"header_text":"CI organization header","footer_text":"CI organization footer","header_layout":"center","footer_layout":"split","button_color":"#c0ffee","font_family":"humanist","font_size":"16","light_background":"#e7e7e7","light_panel":"#ffffff","public_width":"1024"}
post(viewer,get(viewer,"?page=reports")[1],"theme_save",403,theme_type="0",**custom)
check(True,"Forged viewer design mutation denied")
post(admin,theme_page,"theme_save",422,theme_type="0",**{**custom,"light_panel":"red;}</style>"})
check("CI organization header" not in get(guest,"?public="+type_id)[1],"Invalid design leaves publication unchanged")
theme_page=post(admin,get(admin,"?page=theme")[1],"theme_save",theme_type="0",**custom)
public_html=get(guest,"?public="+type_id)[1]
check("CI organization header" in public_html and "CI organization footer" in public_html,"Inherited public design applied")
check('data-header-layout="center"' in public_html and 'data-footer-layout="split"' in public_html and '--public-width:1024px' in public_html,"Header footer and width applied server-side")
check('href="https://example.invalid/privacy"' in public_html and 'href="https://example.invalid/imprint"' in public_html,"Mandatory legal links preserved")
individual={**custom,"header_text":"CI individual draft","footer_text":"CI individual footer","button_color":"#aabbcc","theme":"dark"}
post(admin,get(admin,"?page=theme&theme_type="+type_id)[1],"theme_save",theme_type=type_id,**individual)
check("CI individual draft" not in get(guest,"?public="+type_id)[1],"Theme draft not public")
check("CI individual draft" in get(admin,"?preview="+type_id)[1],"Saved design visible in real draft preview")
post(admin,get(admin,"?page=landing")[1],"landing_save",**fields)
check("CI individual draft" in get(guest,"?public="+type_id)[1],"Explicit publication applies landing design")
template_page=post(admin,get(admin,"?page=theme&theme_type="+type_id)[1],"theme_save",theme_type=type_id,theme_operation="template_new",template_name="CI Web Design",**individual)
template_id=re.search(r'href="[?]export=theme&amp;theme_template=([0-9]+)"',template_page).group(1)
status,template_json,_=get(admin,"?export=theme&theme_template="+template_id)
check(status==200 and json.loads(template_json)["design"]==individual,"Template exported with exact design")
loaded=get(admin,"?page=theme&theme_type=0&theme_template="+template_id)[1]
check("Erst Speichern übernimmt das Design" in loaded and json.loads(get(admin,"?export=theme")[1])["design"]==custom,"Template loading has no side effects")
doc=json.loads(template_json);doc["name"]="CI imported design"
boundary="CIThemeBoundary0123456789"
lines=[]
for key,value in {"csrf":token(loaded),"action":"theme_template_import","theme_type":"0"}.items():
    lines.extend(["--"+boundary,f'Content-Disposition: form-data; name="{key}"',"",value])
lines.extend(["--"+boundary,'Content-Disposition: form-data; name="theme_file"; filename="theme.json"','Content-Type: application/json',"",json.dumps(doc),"--"+boundary+"--",""])
payload="\r\n".join(lines).encode()
with admin.open(urllib.request.Request(BASE,data=payload,headers={"Content-Type":f"multipart/form-data; boundary={boundary}"}),timeout=10) as response:
    imported=response.read().decode()
check("CI imported design" in imported and "Designvorlage importiert" in imported,"Actual multipart named theme import")
check(json.loads(get(admin,"?export=theme")[1])["design"]==custom,"Import never applies active design")
post(admin,get(admin,"?page=theme&theme_type="+type_id)[1],"theme_inherit",theme_type=type_id)
check("CI individual draft" in get(guest,"?public="+type_id)[1] and "CI organization header" in get(admin,"?preview="+type_id)[1],"Inheritance changes only draft")
post(admin,get(admin,"?page=landing")[1],"landing_save",**fields)
check("CI organization header" in get(guest,"?public="+type_id)[1] and "CI individual draft" not in get(guest,"?public="+type_id)[1],"Inheritance published")
post(admin,get(admin,"?page=theme")[1],"theme_save",theme_type="0",**base_design["design"])
check(json.loads(get(admin,"?export=theme")[1])["design"]==base_design["design"],"Original fixture design restored")
# Corporate WOFF2 upload: original synthetic five-glyph fixture, no real brand assets.
font_fixture=base64.b64decode((Path(__file__).parent/"theme_font_fixture.b64").read_text())
def upload_font(client,page,weight,approved,contents):
    boundary="CIFontBoundary0123456789"
    lines=[]
    for key,value in {"csrf":token(page),"action":"theme_font_upload","theme_type":"0","font_weight":weight,"font_approved":approved}.items():
        lines.extend(["--"+boundary,f'Content-Disposition: form-data; name="{key}"',"",value])
    lines.extend(["--"+boundary,'Content-Disposition: form-data; name="font_file"; filename="synthetic.woff2"','Content-Type: font/woff2',"",""])
    payload="\r\n".join(lines).encode()+contents+("\r\n--"+boundary+"--\r\n").encode()
    try:
        with client.open(urllib.request.Request(BASE,data=payload,headers={"Content-Type":f"multipart/form-data; boundary={boundary}"}),timeout=10) as response:
            return response.status,response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code,error.read().decode()
check(get(guest,"?font=400")[0]==404,"Unconfigured font unavailable")
check(upload_font(viewer,get(viewer,"?page=reports")[1],"400","1",font_fixture)[0]==403,"Viewer WOFF2 upload denied")
check(upload_font(admin,get(admin,"?page=theme")[1],"400","0",font_fixture)[0]==422,"Explicit public font rights required")
check(upload_font(admin,get(admin,"?page=theme")[1],"400","1",b"not a font")[0]==422,"Invalid font rejected")
status,font_page=upload_font(admin,get(admin,"?page=theme")[1],"400","1",font_fixture)
check(status==200 and "Schriftdateien aktualisiert" in font_page,"Valid self-hosted WOFF2 uploaded")
with guest.open(BASE+"?font=400",timeout=10) as response:
    check(response.status==200 and response.headers["Content-Type"]=="font/woff2" and response.read()==font_fixture,"Public self-hosted font exact bytes and MIME")
check(get(guest,"?font=700")[0]==404,"Missing bold font unavailable")
check(get(guest,"?font=800")[0]==422,"Unsupported font weight denied")
status,font_page=upload_font(admin,get(admin,"?page=theme")[1],"700","1",font_fixture)
check(status==200 and "font-weight:700" in font_page,"Bold WOFF2 uploaded")
post(admin,font_page,"theme_font_remove",422,theme_type="0",font_weight="400")
post(admin,get(admin,"?page=theme")[1],"theme_font_remove",theme_type="0",font_weight="700")
check(get(guest,"?font=700")[0]==404,"Bold deletion reflected in public asset")
# Portable configuration: route, allowlist, preview upload and existing-instance protection.
status,portable,headers=get(admin,"?export=configuration")
transfer=json.loads(portable)
check(status==200 and transfer["format"]=="sprechstunden-manager/configuration/v2" and "attachment" in headers["Content-Disposition"],"Configuration export route")
check("webcontact@example.invalid" not in portable and "webadmin@example.invalid" not in portable and "password_hash" not in portable,"Portable configuration excludes private data")
check("integrations" not in transfer["modules"],"Configuration excludes integrations")
check(len(transfer["templates"])==2 and transfer["theme"]==base_design["design"],"Full configuration includes design library")
check(get(viewer,"?export=configuration")[0]==403,"Viewer configuration export denied")
check(get(guest,"?export=configuration")[0]==401,"Anonymous configuration export denied")
transfer_page=get(admin,"?page=configuration")[1]
check("Import gesperrt" in transfer_page,"Populated installation import protection")
boundary="CIFormBoundary0123456789"
payload=(f"--{boundary}\r\nContent-Disposition: form-data; name=\"csrf\"\r\n\r\n{token(transfer_page)}\r\n"
         f"--{boundary}\r\nContent-Disposition: form-data; name=\"action\"\r\n\r\nconfiguration_preview\r\n"
         f"--{boundary}\r\nContent-Disposition: form-data; name=\"configuration\"; filename=\"ci.json\"\r\nContent-Type: application/json\r\n\r\n{portable}\r\n"
         f"--{boundary}--\r\n").encode()
with admin.open(urllib.request.Request(BASE,data=payload,headers={"Content-Type":f"multipart/form-data; boundary={boundary}"}),timeout=10) as response:
    preview=response.read().decode()
check("Importvorschau" in preview and "Web consultation" in preview,"JSON file preview rendered")
check('value="configuration_import"' not in preview,"Busy instance has no confirmation action")
post(admin,preview,"configuration_import",422,transfer_token="a"*64,approved="1")
check(True,"Forged transfer confirmation denied")
post(admin,get(admin,"?page=configuration")[1],"configuration_cancel")
check("Importvorschau" not in get(admin,"?page=configuration")[1],"Preview discarded")
page=get(admin,"?page=dashboard")[1]
post(admin,page,"logout")
check(get(admin,"?page=dashboard")[0]==401,"Logout invalidates session")
print(f"HTTP integration {N} checks PASS")
