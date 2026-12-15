"""Exercise the PHP handler in isolation. Set PHP_BIN to the PHP executable."""
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import shutil
import subprocess
from tempfile import TemporaryDirectory


ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('PHP_BIN', 'php')
PHP_OPTIONS = ['-d', 'extension_dir=' + str(Path(PHP).parent / 'ext'), '-d', 'extension=mbstring'] if os.name == 'nt' else []
START = 1_800_000_000
FIRST = '192.0.2.10'
SECOND = '192.0.2.11'


def scenario(root, name, mode):
    private = root / name / 'private'
    api = root / name / 'public_html' / 'api'
    private.mkdir(parents=True)
    api.mkdir(parents=True)
    (private / 'lead-config.php').write_text('<?php return [];')
    (private / 'lead-rate-limit-config.php').write_text(
        f"<?php return ['mode'=>'{mode}', 'secret'=>str_repeat('t', 32),"
        " 'windows'=>[30=>2,86400=>5], 'ban_seconds'=>86400,"
        " 'trusted_proxies'=>['192.0.2.100']];"
    )
    shutil.copyfile(ROOT / 'api/lead-rate-limit.php', api / 'lead-rate-limit.php')
    code = (ROOT / 'api/lead.php').read_text(encoding='utf-8')
    start = code.index('flushPending($config, $privateDir);')
    end = code.index('$successMessage =', start)
    code = code[:start] + (
        "file_put_contents($privateDir . '/deliveries.ndjson', "
        "json_encode(['crm'=>true,'conversion'=>true]) . PHP_EOL, FILE_APPEND | LOCK_EX);\n"
    ) + code[end:]
    code = code.replace('$_SERVER, $form);', '$_SERVER, $form, (float) getenv("LEAD_TEST_CLOCK"));')
    (api / 'lead.php').write_text(code, encoding='utf-8')

    def submit(offset, ip=FIRST, form='contact', phone='79991234567', forwarded=''):
        fields = {'name': 'Test', 'phone': phone, 'context': (
            'Заявка на расчёт стоимости' if form == 'contact' else 'Заказ'
        )}
        if form == 'calculator_email':
            fields = {'source': 'calculator', 'delivery': 'email_only', 'email': 'test@example.test'}
        env = dict(os.environ, LEAD_TEST_CLOCK=str(START + offset), LEAD_TEST_IP=ip,
                   LEAD_TEST_FORM=json.dumps(fields), LEAD_TEST_FORWARDED=forwarded)
        runner = """
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REMOTE_ADDR'] = getenv('LEAD_TEST_IP');
        $_SERVER['HTTP_X_FORWARDED_FOR'] = getenv('LEAD_TEST_FORWARDED');
        $_POST = json_decode(getenv('LEAD_TEST_FORM'), true);
        register_shutdown_function(static function () { fwrite(STDOUT, "\\n" . http_response_code()); });
        require 'lead.php';
        """
        run = subprocess.run([PHP, *PHP_OPTIONS, '-r', runner],
                             cwd=api, env=env, capture_output=True)
        if run.returncode:
            raise RuntimeError(run.stderr.decode(errors='replace'))
        body, status = run.stdout.splitlines()
        return int(status), json.loads(body)

    def events():
        return [json.loads(line) for path in sorted((private / 'lead-rate-limit').glob('events-*.ndjson'))
                for line in path.read_text().splitlines()]

    def deliveries():
        return len((private / 'deliveries.ndjson').read_text().splitlines())

    return submit, events, deliveries


with TemporaryDirectory(prefix='sundem-lead-test-') as temp:
    root = Path(temp)
    submit, events, deliveries = scenario(root, 'short', 'enforce')
    assert submit(0)[0] == 200
    assert submit(10, form='order', phone='79997654321')[0] == 200
    assert submit(20, form='calculator_email', forwarded=SECOND)[0] == 429
    assert submit(21, ip=SECOND)[0] == 200
    assert submit(86419)[0] == 429
    assert submit(86420)[0] == 200
    log = events()
    assert log[2]['thresholds'] == [{'window_seconds': 30, 'accepted_limit': 2}]
    assert log[4]['blocked_until_utc'] == log[2]['blocked_until_utc']
    assert deliveries() == 4

    submit, events, deliveries = scenario(root, 'daily', 'enforce')
    assert [submit(i * 35, form='order' if i % 2 else 'contact')[0] for i in range(6)] == [200]*5 + [429]
    assert events()[-1]['thresholds'] == [{'window_seconds': 86400, 'accepted_limit': 5}]
    assert deliveries() == 5

    submit, events, deliveries = scenario(root, 'parallel', 'enforce')
    with ThreadPoolExecutor(max_workers=8) as pool:
        statuses = list(pool.map(lambda i: submit(10, form='order' if i % 2 else 'contact')[0], range(8)))
    assert sorted(statuses) == [200]*2 + [429]*6
    assert sum(e['result'] == 'block_started' for e in events()) == 1
    assert deliveries() == 2

    submit, events, deliveries = scenario(root, 'monitor', 'monitor')
    assert submit(0, phone='1')[0] == 422
    assert [submit(i, ip='192.0.2.100', forwarded=f'{SECOND}, {FIRST}')[0] for i in range(7)] == [200]*7
    log = events()
    assert len(log) == 7 and len({e['ip_hmac'] for e in log}) == 1
    assert log[2]['result'] == 'would_block'
    assert len(log[5]['thresholds']) == 2
    assert all(e['blocked_until_utc'] is None for e in log)
    assert deliveries() == 7
    assert submit(40, ip='192.0.2.100', forwarded=SECOND)[0] == 200
    assert events()[-1]['ip_hmac'] != log[0]['ip_hmac']
    print('PASS: 30s and 24h limits, shared forms and phones, concurrent requests, independent IPs, '
          'forwarding trust, expiry, validation, monitoring journal and delivery/conversion stubs')
