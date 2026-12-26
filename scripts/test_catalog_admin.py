import http.client
from base64 import b64decode
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
from urllib.parse import urlencode
import re

root = Path(__file__).resolve().parents[1]
php = os.environ.get('PHP_BIN', 'php')
options = []
if os.name == 'nt':
    options = ['-d', 'extension_dir=' + str(Path(php).parent / 'ext'),
               '-d', 'extension=mbstring', '-d', 'extension=fileinfo']

with tempfile.TemporaryDirectory() as temp:
    directory = Path(temp)
    public = directory / 'public_html'
    private = directory / 'private'
    private.mkdir()
    shutil.copytree(root / 'admin', public / 'admin')
    shutil.copytree(root / 'api', public / 'api')
    password = 'Temporary test password'
    digest = subprocess.check_output([php, '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', password])
    (private / 'catalog-admin.hash').write_bytes(digest)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    with tempfile.TemporaryFile() as logs:
        server = subprocess.Popen([php, *options, '-S', f'127.0.0.1:{port}', '-t', str(public)],
                                  stdout=logs, stderr=logs)
        try:
            for attempt in range(50):
                try:
                    with socket.create_connection(('127.0.0.1', port), timeout=.2):
                        break
                except OSError:
                    time.sleep(.1)

            def request(path, fields=None, cookie=None, photo=None):
                headers = {'Cookie': cookie} if cookie else {}
                body = None
                if fields is not None:
                    headers['Content-Type'] = 'application/x-www-form-urlencoded'
                    body = urlencode(fields)
                if photo is not None:
                    boundary = 'CatalogTestBoundary'
                    headers['Content-Type'] = 'multipart/form-data; boundary=' + boundary
                    parts = [
                        f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode()
                        for key, value in fields.items()
                    ]
                    parts.append(
                        f'--{boundary}\r\nContent-Disposition: form-data; name="photo"; filename="test.png"\r\n'
                        'Content-Type: image/png\r\n\r\n'.encode() + photo + f'\r\n--{boundary}--\r\n'.encode()
                    )
                    body = b''.join(parts)
                conn = http.client.HTTPConnection('127.0.0.1', port, timeout=5)
                try:
                    conn.request('POST' if fields is not None else 'GET', path, body, headers)
                    response = conn.getresponse()
                    data = response.read()
                    if not response.headers.get('Content-Type', '').startswith('image/'):
                        data = data.decode()
                    return response.status, response.headers, data
                finally:
                    conn.close()

            def token(page, field):
                return re.search(f'name="{field}" value="([^"]+)"', page).group(1)

            def catalogue():
                status, _, page = request('/api/catalog.php')
                assert status == 200
                return json.loads(page)

            assert len(catalogue()) == 11
            status, headers, page = request('/admin/')
            assert status == 200 and 'secure' in headers['Set-Cookie'].lower(), status
            cookie = headers['Set-Cookie'].split(';')[0]
            assert request('/admin/', {'action': 'save', 'csrf': token(page, 'csrf')}, cookie)[0] == 403
            status, headers, _ = request('/admin/', {
                'csrf': token(page, 'csrf'), 'action': 'login', 'password': password}, cookie)
            assert status == 303
            cookie = headers['Set-Cookie'].split(';')[0]
            _, _, panel = request('/admin/', cookie=cookie)
            assert panel.count('class="catalog-card"') == 11
            _, _, category_form = request('/admin/?categories=1', cookie=cookie)
            category_fields = {'action': 'add_category', 'csrf': token(category_form, 'csrf'),
                               'category_name': 'Зарядные устройства'}
            assert request('/admin/?categories=1', category_fields, cookie)[0] == 303
            assert request('/admin/?categories=1', category_fields, cookie)[0] != 303
            storefront = json.loads(request('/api/catalog.php?view=storefront')[2])
            category = next(key for key, name in storefront['categories'].items() if name == 'Зарядные устройства')
            assert len(storefront['products']) == 11
            first = catalogue()[0]
            target = '/admin/?edit=' + first['id']
            status, _, page = request(target, cookie=cookie)
            assert status == 200 and first['name'] in page
            fields = {k: first[k] for k in ('id', 'name', 'model', 'price', 'group', 'description')}
            fields.update(csrf=token(page, 'csrf'), revision=token(page, 'revision'),
                          action='save', price='99 001 ₽', visible='on')
            assert request(target, dict(fields, csrf='invalid'), cookie)[0] == 403
            assert request(target, fields, cookie)[0] == 303
            assert catalogue()[0]['price'] == '99 001 ₽'
            assert request(target, fields, cookie)[0] != 303
            _, _, page = request(target, cookie=cookie)
            fields['revision'] = token(page, 'revision')
            del fields['visible']
            assert request(target, fields, cookie)[0] == 303
            assert len(catalogue()) == 10
            _, _, page = request('/admin/?edit=new', cookie=cookie)
            assert f'value="{category}"' in page
            fields.update(id='', name='Test product', visible='on', group=category, revision=token(page, 'revision'))
            png = b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j0i8AAAAASUVORK5CYII=')
            assert request('/admin/?edit=new', fields, cookie, photo=png)[0] == 303
            added = catalogue()[-1]
            assert added['name'] == 'Test product' and added['group'] == category
            _, _, filtered = request('/admin/?group=' + category, cookie=cookie)
            assert filtered.count('class="catalog-card"') == 1 and added['name'] in filtered
            assert request('/' + added['image'])[2] == png
            assert request('/api/catalog.php?image=../catalog-admin.hash')[0] == 404
            print('PASS: login, CSRF, cards, categories, filtering, edit, publish, hide, add, photo, stale revision')
        finally:
            server.terminate()
            server.wait(timeout=5)
