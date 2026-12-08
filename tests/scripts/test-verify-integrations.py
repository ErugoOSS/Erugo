# Local fixture server tests the smoke-test client's behavior, not Erugo itself.
import importlib.util, http.server, threading, json, os, re, sys, contextlib, io
from email.parser import BytesParser
from email.policy import default
from pathlib import Path
sys.dont_write_bytecode=True
path=Path('scripts/verify-integrations.py')
spec=importlib.util.spec_from_file_location('verify',path)
mod=importlib.util.module_from_spec(spec); spec.loader.exec_module(mod)
TOKEN='mock-only-integration-token'
class Handler(http.server.BaseHTTPRequestHandler):
    shares={}
    native_allowed=False
    def log_message(self,*a): pass
    def send(self,status,data=b'',headers={}):
        if isinstance(data,dict): data=json.dumps(data).encode(); headers={'Content-Type':'application/json',**headers}
        self.send_response(status)
        self.send_header('Content-Length',str(len(data)))
        for k,v in headers.items(): self.send_header(k,v)
        self.end_headers()
        if self.command!='HEAD': self.wfile.write(data)
    def do_GET(self):
        if self.path in ['/api/health','/api/app/v1/config']: return self.send(200,{'status':'success','data':{'instance':{}}})
        if self.path=='/api/app/v1/users/me': return self.send(200 if self.native_allowed else 401,{})
        m=re.fullmatch(r'/api/(?:app/v1/)?shares/([^/]+)/download',self.path)
        if m and m[1] in self.shares:
            rate,data=self.shares[m[1]]; headers={}
            if rate: headers['X-Erugo-Bandwidth-Limit']=str(rate*125)
            if self.headers.get('Range'):
                start,end=map(int,self.headers['Range'].removeprefix('bytes=').split('-'))
                return self.send(206,data[start:end+1],{**headers,'Content-Range':f'bytes {start}-{end}/{len(data)}'})
            return self.send(200,data,headers)
        return self.send(404,{})
    do_HEAD=do_GET
    def do_POST(self):
        data=self.rfile.read(int(self.headers['Content-Length']))
        if self.path=='/api/v1/scan':
            msg=BytesParser(policy=default).parsebytes(b'Content-Type: '+self.headers['Content-Type'].encode()+b'\r\n\r\n'+data)
            assert any(p.get_param('name',header='content-disposition')=='FILES' and p.get_payload(decode=True)==b'Erugo clean scanner verification\n' for p in msg.iter_parts())
            return self.send(200,{'success':True,'data':{'result':[{'is_infected':False}]}})
        if self.headers.get('X-Erugo-Api-Token')!=TOKEN and self.headers.get('Authorization')!='Bearer '+TOKEN:
            return self.send(401,{'status':'error','message':'Unauthorized (invalid API token)'})
        if self.path=='/api/integrations/filebrowser/reverse-share':
            invite=json.loads(data); return self.send(200,{'status':'success','message':'Reverse share invitation created','data':{'invite':{'id':1,'recipient_email':invite['recipient_email'].lower(),'recipient_name':invite['recipient_name'],'upload_speed_limit_kbps':invite['upload_speed_limit_kbps'],'expires_at':'fixture'}}})
        if self.path=='/api/integrations/convertx/share':
            msg=BytesParser(policy=default).parsebytes(b'Content-Type: '+self.headers['Content-Type'].encode()+b'\r\n\r\n'+data)
            fields={p.get_param('name',header='content-disposition'):p.get_payload(decode=True) for p in msg.iter_parts()}
            n=len(self.shares)+1; long_id='fixture-'+str(n); rate=int(fields['download_speed_limit_kbps']); self.shares[long_id]=(rate,fields['file'])
            url=f'http://{self.headers["Host"]}/shares/{long_id}'
            return self.send(200,{'status':'success','message':'Share created','share_url':url,'email_sent':'recipient_email' in fields,'data':{'share':{'id':n,'long_id':long_id,'url':url,'download_speed_limit_kbps':rate}}})
        return self.send(404,{})
server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler)
thread=threading.Thread(target=server.serve_forever,daemon=True); thread.start()
base='http://127.0.0.1:'+str(server.server_port)
try:
    mod.verify(base,TOKEN,True,'test@example.invalid','recipient@example.invalid',base+'/api/v1/scan')
    assert len(Handler.shares)==2
    Handler.native_allowed=True
    with contextlib.redirect_stdout(io.StringIO()):
        try: mod.verify(base,TOKEN,True)
        except mod.VerificationError as e: assert 'Native JWT isolation' in str(e)
        else: raise AssertionError('Expected native authentication failure to be detected')
    print('PASS: verifier detects native authentication regression')
finally:
    server.shutdown(); server.server_close()
