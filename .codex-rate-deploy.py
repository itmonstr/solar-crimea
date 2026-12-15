from ftplib import FTP_TLS, error_perm
from getpass import getpass
from io import BytesIO
from pathlib import Path
import secrets
import os
import urllib.request
import urllib.error


def read(ftp, path):
    buffer = BytesIO()
    ftp.retrbinary('RETR ' + path, buffer.write)
    return buffer.getvalue()


def put(ftp, path, value):
    staging = path + '.deploy-' + secrets.token_hex(6)
    ftp.storbinary('STOR ' + staging, BytesIO(value))
    ftp.rename(staging, path)
    assert read(ftp, path) == value


password = os.environ.get('FTP_PASSWORD') or getpass('FTPS password: ')
with FTP_TLS(timeout=15) as ftp:
    ftp.connect(os.environ.get('FTP_HOST', '77.222.40.35'), 21)
    ftp.login(os.environ.get('FTP_USER', 'md29yandex'), password)
    ftp.prot_p()
    endpoint = '/public_html/api/lead.php'
    original = read(ftp, endpoint)
    expected = Path('.codex-rate-baseline.php').read_bytes()
    if original.replace(b'\r\n', b'\n') != expected.replace(b'\r\n', b'\n'):
        raise SystemExit('Live handler differs from repository base. Nothing uploaded.')
    config = '/private/lead-rate-limit-config.php'
    if 'lead-rate-limit-config.php' in {x.rsplit('/',1)[-1] for x in ftp.nlst('/private')}:
        raise SystemExit('Rate limit configuration already exists. Nothing uploaded.')
    secret = secrets.token_hex(32)
    settings = f"""<?php
return [
    'mode' => 'monitor',
    'secret' => '{secret}',
    'windows' => [30 => 2, 86400 => 5],
    'ban_seconds' => 86400,
    'trusted_proxies' => [],
];
"""
    put(ftp, config, settings.encode())
    ftp.sendcmd('SITE CHMOD 600 ' + config)
    put(ftp, '/private/lead-before-rate-limit.php', original)
    ftp.sendcmd('SITE CHMOD 600 /private/lead-before-rate-limit.php')
    put(ftp, '/public_html/api/lead-rate-limit.php', Path('api/lead-rate-limit.php').read_bytes())
    put(ftp, endpoint, Path('api/lead.php').read_bytes())
    print('Monitor config and both PHP files verified over FTPS')
try:
    urllib.request.urlopen('https://sundem.ru/api/lead.php', timeout=12)
except urllib.error.HTTPError as error:
    assert error.code == 405, error.code
    print('Live handler responded 405 to GET as expected')
