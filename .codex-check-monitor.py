from datetime import datetime, timezone
from ftplib import FTP_TLS, error_perm
from getpass import getpass
from io import BytesIO
import json
import secrets
import os
import urllib.request

def snapshot(ftp):
    day = datetime.now(timezone.utc).strftime('%Y-%m-%d')
    buf = BytesIO()
    try:
        ftp.retrbinary('RETR /private/lead-rate-limit/events-' + day + '.ndjson', buf.write)
    except error_perm as error:
        if not str(error).startswith('550'):
            raise
    return buf.getvalue().splitlines()

password = os.environ.get('FTP_PASSWORD') or getpass('FTPS password: ')
with FTP_TLS(timeout=14) as ftp:
    ftp.connect(os.environ.get('FTP_HOST', '77.222.40.35'), 21)
    ftp.login(os.environ.get('FTP_USER', 'md29yandex'), password)
    ftp.prot_p()
    before = snapshot(ftp)
    tag = 'MONITOR-TEST-' + secrets.token_hex(4)
    print('Test ID:', tag, flush=True)
    start = datetime.now(timezone.utc).replace(microsecond=0)
    request = urllib.request.Request('https://sundem.ru/api/lead.php', data=json.dumps({
        'name': 'ТЕСТ — не звонить', 'phone': '+7 (999) 000-00-00',
        'context': 'Техническая проверка журнала ' + tag, 'page': 'https://sundem.ru/',
    }).encode(), headers={'Content-Type': 'application/json'}, method='POST')
    with urllib.request.urlopen(request, timeout=40) as response:
        result = json.load(response)
        print('Site HTTP:', response.status, 'accepted:', result.get('ok'), flush=True)
        assert result.get('ok') is True
    events = [json.loads(row) for row in snapshot(ftp)[len(before):]]
    matches = [e for e in events if e['mode'] == 'monitor' and e['form'] == 'order_or_consultation'
               and datetime.fromisoformat(e['time_utc']) >= start and e['blocked_until_utc'] is None]
    print('Matching new journal rows:', len(matches))
    for event in matches:
        assert len(event['ip_hmac']) == 64
        print({key: event[key] for key in ('time_utc','form','mode','result','thresholds','blocked_until_utc')})
    assert len(matches) == 1
