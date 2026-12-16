"""Public staging landingpage: reads saved per-type module configuration.
All test submissions remain local; no live email or Graph write."""
import datetime as dt, html, re, secrets, time
from zoneinfo import ZoneInfo
from pathlib import Path
try:TZ=ZoneInfo('Europe/Berlin')
except Exception:
    with (Path(__file__).resolve().parent/'Europe-Berlin.tzif').open('rb') as zonefile:TZ=ZoneInfo.from_file(zonefile,key='Europe/Berlin')
E=lambda x:html.escape(str(x or ''),quote=True)
MODULES=['hero','appointment','advisor','question','booking','reminder','footer']
def next_id(s,key):return max([x.get('id',0) for x in s[key]]+[0])+1
def mins(t):return int(t[:2])*60+int(t[3:5])
def user(s,i):return next((u for u in s['users'] if u['id']==i and u['role']!='Leser'),None)
def config(s,i):
    t=next((x for x in s['sessionTypes'] if x['id']==i and x['active']),None)
    c=s['landingpages'].get(str(i))
    if not t or not c or not c.get('enabled'):raise ValueError('Landingpage ist nicht veröffentlicht.')
    return t,c
def closed(s,d):return (s['calendarPolicy']['holiday'] and d in s['holidays']) or any(p['closed'] and p['start']<=d<=p['end'] for p in s['periods'])
def available(s,i,d,t,dur,skip_session=False):
    if not user(s,i) or closed(s,d) or any(a['advisor']==i and a['start']<=d<=a['end'] for a in s['absences']):return False
    day=(dt.date.fromisoformat(d).weekday()+1)%7
    profile=next((h for h in s['hours'] if h['advisor']==i),None)
    if not profile or profile.get('standard'):h=next((x for x in s['week'] if x['day']==day),None)
    elif profile.get('days') is not None:h=profile if day in profile['days'] else None
    else:h=next((x for x in profile.get('schedule',[]) if x['day']==day),None)
    if not h:return False
    a=mins(t);b=a+dur;start=mins(h['start']);end=mins(h['end'])
    if a<start or b>end:return False
    pause=h.get('pause',0)
    if pause:
        mid=(start+end-pause+1)//2
        if a<mid+pause and b>mid:return False
    if any(o['advisor']==i and o['date']==d and o['busy'] and a<mins(o['time'])+o['duration'] and b>mins(o['time']) for o in s['outlook']):return False
    if any(o['advisor']==i and o['date']==d and o['status']!='Storniert' and a<mins(o['time'])+o['duration'] and b>mins(o['time']) for o in s['bookings']):return False
    if not skip_session and any(o['date']==d and not o['cancelled'] and session_advisor(s,o)==i and a<mins(o['end']) and b>mins(o['start']) for o in s['sessions']):return False
    return True
def session_advisor(s,o):
    assigned=[]
    for x in sorted((a for a in s['sessions'] if a['date']==o['date']),key=lambda a:(a['start'],a['id'])):
        i=candidate(s,x)
        if i and any(i==who and x['start']<end and x['end']>start for who,start,end in assigned):i=None
        if x['id']==o['id']:return i
        if i:assigned.append((i,x['start'],x['end']))
    return None
def candidate(s,o):
    if not any(t['id']==o['typeId'] and t['active'] for t in s['sessionTypes']):return None
    if o['cancelled'] or closed(s,o['date']):return None
    absence=next((x for x in s['absences'] if x['advisor']==o['advisor'] and x['start']<=o['date']<=x['end']),None)
    i=absence['replacement'] if absence else o['advisor']
    return i if i and available(s,i,o['date'],o['start'],mins(o['end'])-mins(o['start']),True) else None
def upcoming(s,i):
    now=dt.datetime.now(TZ);d=now.date().isoformat();t=now.strftime('%H:%M')
    return next((o for o in sorted(s['sessions'],key=lambda x:(x['date'],x['start'])) if o['typeId']==i and (o['date']>d or o['date']==d and o['end']>t) and session_advisor(s,o)),None)
def public_profile(s,i):
    t,c=config(s,i);o=upcoming(s,i);u=user(s,session_advisor(s,o) if o else t['advisor']) or {};org=s['organization']
    return t,c,o,u,org
def render(s,i,message=''):
    t,c,o,u,org=public_profile(s,i);color=c.get('color','#0054a6');color=color if re.fullmatch(r'#[0-9a-f]{6}',color,re.I) else '#0054a6'
    company=u.get('company') or org['name'];phone=(u.get('phone') or org['phone']) if u.get('publicContact',True) else '';email=(u.get('publicEmail') or org['email']) if u.get('publicContact',True) else '';website=(u.get('website') or org['website']) if u.get('publicContact',True) else ''
    image=u.get('avatarImage') or '';image=image if re.fullmatch(r'data:image/(?:png|jpeg|webp);base64,[A-Za-z0-9+/=]+',image) else ''
    img='<img src="'+E(image)+'" alt="'+E(u.get('name'))+'">' if image else ''
    contact='<div class="fields"><label>Vorname<input name="first" required maxlength="100"></label><label>Nachname<input name="last" required maxlength="100"></label><label>Unternehmen<input name="company" maxlength="180"></label><label>E-Mail<input type="email" name="email" required maxlength="254"></label></div><label class="trap">Website<input name="trap" tabindex="-1" autocomplete="off"></label>'
    def form(kind,inner,caption):return f'<form method="post" action="/landing/{i}"><input type="hidden" name="kind" value="{kind}">{inner}{contact}<button>{caption}</button></form>'
    now=dt.datetime.now(TZ);join=bool(o and o['date']==now.date().isoformat() and o['start']<=now.strftime('%H:%M')<o['end'] and re.match(r'^https://(?:teams\.microsoft\.com|teams\.live\.com|teams\.cloud\.microsoft)/',o.get('link','')))
    display='<h3>'+dt.date.fromisoformat(o['date']).strftime('%d.%m.%Y')+' · '+E(o['start'])+' – '+E(o['end'])+' Uhr</h3>' if o else '<p>Der nächste Termin wird bekannt gegeben.</p>'
    display+=('<a class="btn" href="'+E(o['link'])+'" target="_blank" rel="noopener">Jetzt teilnehmen</a>' if join else '<button disabled>Teilnahme noch nicht geöffnet</button>')
    options=''.join('<option value="'+E(x['name'])+'">'+E(x['name'])+' · '+str(x['duration'])+' Min.</option>' for x in s['topics'] if x['id'] in c.get('topicIds',[x['id']]))
    logo=s['logos'].get('light','')
    if not re.fullmatch(r'data:image/(?:png|jpeg|webp);base64,[A-Za-z0-9+/=]+',logo):logo='/logo' if org['name']=='netstyle Informationstechnik GmbH' else ''
    brand='<img src="'+E(logo)+'" alt="'+E(org['name'])+'">' if logo else '<strong>'+E(org['name'])+'</strong>'
    def legal(k):
        value=org.get(k,'')
        if not re.fullmatch(r'https://[^\s/]+(?:/[^\s]*)?',value):raise ValueError('Rechtstexte bitte in den Stammdaten hinterlegen.')
        return E(value)
    blocks={
    'hero':f'<section class="hero"><div><h1>{E(c["title"])}</h1><h3>{E(c["lead"])}</h3><p>{E(c["intro"])}</p><strong>{E(c["claim"])}</strong></div><div class="portrait">{img if any(m["id"]=="advisor" and m["enabled"] for m in c["modules"]) else ""}</div></section>',
    'appointment':'<section class="block"><h2>Nächste Sprechstunde</h2>'+display+'</section>',
    'advisor':f'<section class="block advisor">{img}<div><h2>{E(u.get("name"))}</h2><p>{E(u.get("jobTitle") or "Berater")} · {E(company)}</p><p>{E(u.get("bio"))}</p><p>{E(" · ".join(x for x in (phone,email,website) if x))}</p></div></section>',
    'question':'<section class="block"><h2>Haben Sie bereits eine konkrete Frage?</h2>'+form('question','<label>Was möchten Sie wissen?<textarea name="question" required maxlength="4000" rows="4"></textarea></label>','Frage erfassen')+'</section>',
    'booking':'<section class="block"><h2>Persönlichen Beratungstermin vereinbaren</h2>'+form('booking','<label>Beratungsthema<select name="topic" required>'+options+'</select></label><div class="fields"><label>Datum<input type="date" name="date" min="'+now.date().isoformat()+'" required></label><label>Uhrzeit<input type="time" name="time" required></label></div>','Testbuchung erfassen')+'</section>',
    'reminder':'<section class="block"><h2>Erinnern Sie mich an den Termin</h2>'+form('reminder','<label><input type="checkbox" name="consent" required> Ich willige in Terminerinnerungen für diese Sprechstunde ein.</label>','Erinnerung vormerken')+'</section>',
    'footer':'<footer><span>'+E(org['name'])+'</span><a href="'+legal('imprint')+'" target="_blank" rel="noopener">Impressum</a><a href="'+legal('privacy')+'" target="_blank" rel="noopener">Datenschutz</a></footer>'}
    if not options:blocks['booking']='<section class="block">Aktuell sind keine Beratungsthemen buchbar.</section>'
    return f"""<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{E(c['title'])} | {E(org['name'])}</title><style>*{{box-sizing:border-box}}body{{margin:0;font:16px system-ui;color:#172c41;background:#f6f8fa}}header,footer{{display:flex;align-items:center;justify-content:space-between;gap:15px;flex-wrap:wrap;padding:18px 7%;background:#fff}}header img{{width:190px;height:auto}}.hero{{display:grid;grid-template-columns:1.55fr 1fr;gap:24px;padding:45px 7% 0;background:linear-gradient(125deg,#081b3e,{color});color:white;align-items:end}}.hero>div:first-child{{padding-bottom:45px}}h1{{font-size:clamp(38px,5vw,76px);line-height:1.05;margin:0 0 24px}}.hero p{{font-size:18px;line-height:1.55}}.portrait{{height:470px;display:flex;align-items:end;justify-content:center;overflow:hidden}}.portrait img{{height:100%;max-width:100%;object-fit:contain;object-position:bottom}}.block{{padding:30px 7%;border-bottom:1px solid #dce5ef;background:white}}h2{{margin:0 0 18px;font-size:26px}}.advisor{{display:flex;gap:20px;align-items:center}}.advisor img{{width:130px;height:150px;object-fit:contain;background:#edf2f7;border-radius:8px}}form{{max-width:850px;display:grid;gap:14px}}.fields{{display:grid;grid-template-columns:1fr 1fr;gap:12px}}label{{display:grid;gap:5px;font-weight:600}}input,textarea,select{{font:inherit;border:1px solid #b9c9d9;border-radius:7px;padding:10px;width:100%;min-width:0}}input[type=checkbox]{{width:auto}}button,.btn{{display:inline-block;width:fit-content;background:{color};border:0;border-radius:7px;padding:12px 20px;color:white;font:600 16px system-ui;text-decoration:none;cursor:pointer}}button:disabled{{opacity:.4;cursor:not-allowed}}.trap{{display:none}}.notice{{padding:12px 7%;background:#e8f0fa;color:#1a3761}}@media(max-width:700px){{.hero,.fields{{grid-template-columns:1fr}}.portrait{{height:260px}}}}body{{overflow-wrap:anywhere}}.hero>div,.fields>*,form>*{{min-width:0}}.hero:has(.portrait:empty){{grid-template-columns:1fr}}.portrait:empty{{display:none}}:focus-visible{{outline:3px solid #062f63;outline-offset:3px}}header img{{max-width:100%;max-height:88px;object-fit:contain}}@media(max-width:600px){{.advisor{{align-items:flex-start;flex-direction:column}}.hero h1{{font-size:clamp(29px,8vw,40px)}}button,.btn{{max-width:100%}}}}</style></head><body><header>{brand}<span>{E(phone)} {E(email)}</span></header><div class="notice">Lokale Staging-Landingpage · Testdaten, kein E-Mail-Versand.</div>{'<div class="notice">'+E(message)+'</div>' if message else ''}{''.join(blocks[m['id']] for m in c['modules'] if m.get('enabled') and m['id'] in blocks)}</body></html>"""
def submit(s,i,f):
    t,c,o,u,org=public_profile(s,i);kind=f.get('kind')
    if kind not in ('question','booking','reminder') or not any(m['id']==kind and m['enabled'] for m in c['modules']):raise ValueError('Formular nicht verfügbar.')
    if f.get('trap'):raise ValueError('Ungültige Anfrage.')
    if any(not f.get(k,'').strip() for k in ('first','last','email')) or not re.fullmatch(r'[^\s@]+@[^\s@]+\.[^\s@]+',f['email']) or any(len(f.get(k,''))>n for k,n in [('first',100),('last',100),('company',180),('email',254),('question',4000)]):raise ValueError('Bitte Angaben prüfen.')
    advisor=u.get('id') or t['advisor']
    if kind=='booking':
        topic=next((x for x in s['topics'] if x['name']==f.get('topic') and x['id'] in c.get('topicIds',[x['id']])),None)
        if not topic:raise ValueError('Beratungsthema fehlt.')
        advisor=topic['advisor'];d=f.get('date','');tm=f.get('time','')
        if not re.fullmatch(r'\d{4}-\d{2}-\d{2}',d) or not re.fullmatch(r'(?:[01]\d|2[0-3]):[0-5]\d',tm) or dt.datetime.fromisoformat(d+'T'+tm).replace(tzinfo=TZ)<=dt.datetime.now(TZ) or not available(s,advisor,d,tm,topic['duration']):raise ValueError('Dieses Zeitfenster ist nicht verfügbar.')
    if kind=='question' and not f.get('question','').strip():raise ValueError('Frage fehlt.')
    if kind=='reminder' and not f.get('consent'):raise ValueError('Einwilligung erforderlich.')
    con=next((x for x in s['contacts'] if x['email'].lower()==f['email'].lower()),None)
    if not con:
        con={'id':next_id(s,'contacts'),'first':f['first'],'last':f['last'],'company':f.get('company',''),'email':f['email'],'source':{'question':'Frage','booking':'Beratungstermin','reminder':'Erinnerung'}[kind],'owner':advisor,'notes':''};s['contacts'].append(con)
    if kind=='question':s['questions'].append({'id':next_id(s,'questions'),'typeId':i,'sessionId':o['id'] if o else 0,'contact':con['id'],'text':f['question'],'owner':advisor,'status':'Offen'})
    if kind=='booking':s['bookings'].append({'id':next_id(s,'bookings'),'date':d,'time':tm,'duration':topic['duration'],'topic':topic['name'],'advisor':advisor,'contact':con['id'],'status':'Bestätigt','reminder':s['bookingDefaults']['reminder'],'sync':'Vorgemerkt (Staging)','eventRef':''})
    if kind=='reminder':
        prior=next((x for x in s['reminders'] if x['typeId']==i and x['contact']==con['id']),None)
        if prior:prior['active']=True;prior['unsubscribed']=False;prior['consentAt']=dt.datetime.now(TZ).isoformat()
        else:s['reminders'].append({'id':next_id(s,'reminders'),'typeId':i,'contact':con['id'],'active':True,'consentAt':dt.datetime.now(TZ).isoformat()})
    s['history'].append({'id':next_id(s,'history'),'type':{'question':'questions','booking':'bookings','reminder':'reminders'}[kind],'ref':prior['id'] if kind=='reminder' and prior else s[{'question':'questions','booking':'bookings','reminder':'reminders'}[kind]][-1]['id'],'actor':'Landingpage (Staging)','at':dt.datetime.now(dt.timezone.utc).isoformat(),'action':'Erfasst','changes':[],'owners':[advisor]})
    return 'Ihre Angaben wurden lokal erfasst. Es erfolgt kein echter E-Mail-Versand.'
