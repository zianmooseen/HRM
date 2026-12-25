#!/usr/bin/env python3
"""Redact disposable credentials and auth headers in generated text/trace evidence."""
import base64,io,json,os,pathlib,re,zipfile
ROOT=pathlib.Path(__file__).resolve().parents[1]
folder=pathlib.Path(os.environ.get('QA_REPORT_DIR', ROOT/'reports/qa')); state=pathlib.Path(os.environ['QA_STATE'])
secrets=set()
for private in state.parent.glob('hrm-playwright-*/qa-fixture.json'):
 fixture=json.loads(private.read_text())
 secrets.update(a['password'] for group in ['accounts','companies','disabled_accounts'] for a in fixture.get(group,{}).values() if 'password' in a)
sensitive={'cookie','set-cookie','authorization','x-xsrf-token','x-csrf-token'}
header_line=re.compile(r'(?im)(^\s*(?:[-*]\s*)?(?:cookie|set-cookie|authorization|x-xsrf-token|x-csrf-token)\s*:[ \t]*)[^\r\n]+')

def redact_text(text):
 for secret in secrets:text=text.replace(secret,'[REDACTED]')
 return header_line.sub(r'\g<1>[REDACTED]',text)

def scrub(value):
 if isinstance(value,list):return [scrub(v) for v in value]
 if isinstance(value,dict):
  if str(value.get('name','')).lower() in sensitive and 'value' in value:return {**value,'value':'[REDACTED]'}
  return {k:('[REDACTED]' if k.lower() in {'password','access_token','refresh_token'} else [{**c,'value':'[REDACTED]'} for c in v] if k.lower()=='cookies' and isinstance(v,list) else scrub(v)) for k,v in value.items()}
 if isinstance(value,str):
  return redact_text(value)
 return value
def clean(data):
 try:text=data.decode('utf8')
 except UnicodeDecodeError:return data
 text=redact_text(text)
 try:return json.dumps(scrub(json.loads(text)),ensure_ascii=False).encode()
 except (ValueError,TypeError):pass
 lines=[]
 for line in text.splitlines():
  try:line=json.dumps(scrub(json.loads(line)),ensure_ascii=False)
  except (ValueError,TypeError):pass
  lines.append(line)
 return ('\n'.join(lines)).encode()
def clean_zip(data):
 with zipfile.ZipFile(io.BytesIO(data)) as z:entries=[(i,z.read(i.filename)) for i in z.infolist()]
 buffer=io.BytesIO()
 with zipfile.ZipFile(buffer,'w',zipfile.ZIP_DEFLATED) as z:
  for info,content in entries:z.writestr(info,clean(content))
 return buffer.getvalue()
count=0
for p in folder.rglob('*'):
 if not p.is_file():continue
 if p.suffix=='.zip':
  with zipfile.ZipFile(p) as z: entries=[(i,z.read(i.filename)) for i in z.infolist()]
  tmp=p.with_suffix('.redacted.zip')
  with zipfile.ZipFile(tmp,'w',zipfile.ZIP_DEFLATED) as z:
   for info,data in entries:z.writestr(info,clean(data))
  tmp.replace(p);count+=1
 elif p.suffix in ['.json','.jsonl','.xml','.log','.txt','.trace','.network','.md','.csv','.html']:
  content=p.read_bytes()
  if p.suffix=='.html':
   # Playwright HTML embeds its JSON report in a base64 ZIP. Redacting only
   # visible HTML or external trace archives would leave this payload intact.
   def embedded(match):
    return b'data:application/zip;base64,'+base64.b64encode(clean_zip(base64.b64decode(match.group(1))))
   content=re.sub(rb'data:application/zip;base64,([A-Za-z0-9+/=]+)',embedded,content)
  p.write_bytes(clean(content))
(folder/'sanitization.json').write_text(json.dumps({'trace_archives_redacted':count,'fixture_passwords_removed':True,'auth_headers_and_cookies_redacted':True,'raw_state_files':'remain private outside repository; never report or commit storageState'},indent=2))
print('Sanitized trace archives:',count)
