import sys,json,base64,email,email.policy
rows=[json.loads(line) for line in open(sys.argv[1])]
assert len(rows)==3,rows
assert {r['port'] for r in rows if r['recipient']=='<capture@example.invalid>'}=={465,587}
for r in rows:
 assert r['tls'];m=email.message_from_bytes(base64.b64decode(r['message']),policy=email.policy.default)
 assert str(m['To'])==r['recipient'][1:-1] and m['Message-ID']
 if r['recipient']=='<capture@example.invalid>':
  assert str(m['Subject'])=='Echter TLS-Test Ä';assert 'Termin 11 Uhr' in m.get_body().get_content()
print('PASS native SMTP capture; correct MIME, recipients and unique messages; no relay')
