from ftplib import FTP_TLS, error_perm
from io import BytesIO
from urllib.request import Request, urlopen
import os
import secrets
import json
from pathlib import Path

probe = 'lead-check-' + secrets.token_hex(16) + '.php'
token = secrets.token_hex(24)
php = """<?php
if (!hash_equals('%s', $_SERVER['HTTP_X_CHECK_TOKEN'] ?? '')) { http_response_code(404); exit; }
$private = dirname(__DIR__, 2) . '/private';
$config = $private . '/lead-rate-limit-config.php';
$state = $private . '/lead-rate-limit';
$data = [
    'config_readable' => is_readable($config),
    'private_writable' => is_writable($private),
    'state_exists' => is_dir($state),
    'state_writable' => is_writable($state),
];
try {
    $settings = require $config;
    require __DIR__ . '/lead-rate-limit.php';
    $test = $state . '/diagnostic-%s';
    trackLeadRate($test, $settings, ['REMOTE_ADDR'=>'192.0.2.1'], 'diagnostic');
    $data['diagnostic_tracked'] = true;
    foreach (glob($test . '/*') as $file) { unlink($file); }
    rmdir($test);
} catch (Throwable $e) { $data['diagnostic_error'] = get_class($e) . ' ' . $e->getMessage(); }
echo json_encode($data);
""" % (token, secrets.token_hex(5))
with FTP_TLS(timeout=14) as ftp:
    ftp.connect(os.environ['FTP_HOST'], 21)
    ftp.login(os.environ['FTP_USER'], os.environ['FTP_PASSWORD'])
    ftp.prot_p()
    helper = '/public_html/api/lead-rate-limit.php'
    staged = helper + '.deploy-' + secrets.token_hex(8)
    ftp.storbinary('STOR ' + staged, BytesIO(Path('api/lead-rate-limit.php').read_bytes()))
    ftp.rename(staged, helper)
    path = '/public_html/api/' + probe
    ftp.storbinary('STOR ' + path, BytesIO(php.encode()))
    try:
        request = Request('https://sundem.ru/api/' + probe, headers={'X-Check-Token': token})
        with urlopen(request, timeout=15) as result:
            diagnostic = json.load(result)
            print(diagnostic)
            assert diagnostic.get('diagnostic_tracked') is True
        try:
            for name in ftp.nlst('/private/lead-rate-limit'):
                if 'events-' in name:
                    buf = BytesIO()
                    ftp.retrbinary('RETR /private/lead-rate-limit/' + name.rsplit('/',1)[-1], buf.write)
                    for row in buf.getvalue().splitlines()[-4:]:
                        event = json.loads(row)
                        print({k: event[k] for k in ('time_utc','form','mode','result')})
        except error_perm as error:
            print('Listing status:', str(error)[:3])
    finally:
        ftp.delete(path)
