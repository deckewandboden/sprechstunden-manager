"""Loopback-only SMTP capture; never relays. Real TLS, controlled SMTP outcomes."""
import argparse, base64, json, socketserver, ssl, threading
from pathlib import Path
p=argparse.ArgumentParser();p.add_argument('cert');p.add_argument('key');p.add_argument('capture');a=p.parse_args()
ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);ctx.minimum_version=ssl.TLSVersion.TLSv1_2;ctx.load_cert_chain(a.cert,a.key)
lock=threading.Lock()
class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address=True;daemon_threads=True
class Handler(socketserver.BaseRequestHandler):
    def handle(self):
        c=self.request;c.settimeout(10);tls=self.server.server_address[1]==465
        try:
            if tls:c=ctx.wrap_socket(c,server_side=True)
            def send(s):c.sendall((s+'\r\n').encode())
            f=c.makefile('rb');send('220 isolated fixture');auth=False;sender=None;recipient=None
            while True:
                raw=f.readline(65536)
                if not raw:return
                line=raw.decode('ascii').rstrip('\r\n')
                if line.startswith('EHLO '):send('250-fixture\r\n250 AUTH PLAIN' if tls else '250-fixture\r\n250 STARTTLS')
                elif line=='STARTTLS' and not tls:
                    send('220 begin');f.close();c=ctx.wrap_socket(c,server_side=True);f=c.makefile('rb');tls=True
                elif line.startswith('AUTH PLAIN ') and tls:
                    auth=base64.b64decode(line.split()[2])==b'\0fixture\0fixture-secret';send('235 accepted' if auth else '535 invalid')
                elif line.startswith('MAIL FROM:') and auth:sender=line[10:];send('250 sender')
                elif line.startswith('RCPT TO:') and sender:
                    recipient=line[8:];send('250 recipient' if recipient in ('<capture@example.invalid>','<reject@example.invalid>','<unknown@example.invalid>') else '550 recipient denied')
                elif line=='DATA' and recipient:
                    send('354 message');buf=[]
                    while True:
                        part=f.readline(65536)
                        if not part:return
                        if part==b'.\r\n':break
                        buf.append(part[1:] if part.startswith(b'..') else part)
                        if sum(map(len,buf))>500000:return
                    if recipient=='<reject@example.invalid>':send('550 deliberately rejected');continue
                    with lock:
                        with open(a.capture,'a') as out:out.write(json.dumps({'port':self.server.server_address[1],'tls':tls,'recipient':recipient,'message':base64.b64encode(b''.join(buf)).decode()})+'\n')
                    if recipient=='<unknown@example.invalid>':return
                    send('250 queued')
                elif line=='QUIT':send('221 bye');return
                else:send('503 invalid state')
        except (OSError,ValueError,ssl.SSLError):pass
        finally:c.close()
servers=[Server(('127.0.0.1',port),Handler) for port in (465,587)]
for s in servers:threading.Thread(target=s.serve_forever,daemon=True).start()
print('READY',flush=True);threading.Event().wait()
