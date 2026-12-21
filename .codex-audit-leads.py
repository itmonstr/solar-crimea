import os, json, re
from ftplib import FTP_TLS, error_perm
from io import BytesIO
from getpass import getpass
from datetime import datetime, timezone, timedelta
from collections import Counter
from urllib.request import Request, urlopen

MSK = timezone(timedelta(hours=3))
if os.environ.get('AUDIT_MAX') == '1':
    token = getpass('MAX token: ')
    request = Request('https://platform-api.max.ru/messages?chat_id=201893874&count=100',
                      headers={'Authorization': token})
    with urlopen(request, timeout=14) as response:
        messages = json.load(response).get('messages', [])
    leads, phones = [], []
    for msg in messages:
        body = (msg.get('body') or {}).get('text') or ''
        if 'Новая заявка с сайта sundem.ru' not in body or re.search(r'MONITOR-TEST|SUND-TEST|Техническая проверка|ТЕСТ — не звонить',body,re.I):
            continue
        when = datetime.fromtimestamp(msg['timestamp']/1000, MSK)
        if when.date().isoformat() < '2026-12-15':
            continue
        leads.append(when.isoformat(timespec='seconds'))
        match = re.search(r'^Телефон:\s*([^\r\n]+)',body,re.M)
        if match:
            p = re.sub(r'\D','',match[1])
            phones.append('7'+p[-10:] if len(p)==10 or len(p)==11 and p[0] in '78' else p)
    print('MAX', {'times_msk':sorted(leads),'phones':len(phones),'repeats':len(phones)-len(set(phones)),
                  'nonstandard_or_trivial':sum(not re.fullmatch(r'7[3489]\d{9}',p) or len(set(p[-7:]))==1 for p in phones)})
else:
    directory='/private/lead-rate-limit'
    password = os.environ.get('FTP_PASSWORD') or getpass('FTPS password: ')
    with FTP_TLS(timeout=12) as ftp:
        ftp.connect(os.environ.get('FTP_HOST','77.222.40.35'),21)
        ftp.login(os.environ.get('FTP_USER','md29yandex'),password)
        ftp.prot_p()
        names=sorted({n.rsplit('/',1)[-1] for n in ftp.nlst(directory) if re.fullmatch(r'events-\d{4}-\d{2}-\d{2}\.ndjson',n.rsplit('/',1)[-1])})
        events=[]
        for name in names:
            buf=BytesIO()
            ftp.retrbinary('RETR '+directory+'/'+name,buf.write)
            events.extend(json.loads(row) for row in buf.getvalue().splitlines() if row.strip())
    alias={}
    print('Journal days:',names)
    for e in events:
        t=datetime.fromisoformat(e['time_utc'])
        if t.isoformat()[:19]=='2026-12-15T17:23:50':
            continue
        key=alias.setdefault(e['ip_hmac'],len(alias)+1)
        print(t.astimezone(MSK).isoformat(timespec='seconds'), 'IP#'+str(key), e['form'], e['mode'], e['result'], e['thresholds'])
