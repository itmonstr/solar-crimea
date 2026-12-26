import ftplib
import io
import json
import os
from pathlib import Path
import re
import secrets
from urllib.request import urlopen


def read(path):
    buffer = io.BytesIO()
    ftp.retrbinary('RETR ' + path, buffer.write)
    return buffer.getvalue()


def publish(path, data, private=False):
    staging = path + '.pending-' + secrets.token_hex(8)
    ftp.storbinary('STOR ' + staging, io.BytesIO(data))
    try:
        if private:
            ftp.sendcmd('SITE CHMOD 600 ' + staging)
        ftp.rename(staging, path)
    finally:
        try:
            ftp.delete(staging)
        except ftplib.error_perm:
            pass
    assert read(path) == data


root = '/public_html/'
with ftplib.FTP_TLS(timeout=18) as ftp:
    ftp.connect(os.environ['FTP_HOST'], 21)
    ftp.login(os.environ['FTP_USER'], os.environ['FTP_PASSWORD'])
    ftp.prot_p()
    versions = {
        'index.html': re.compile(rb'js/main\.js\?v=[^"\s]+'),
        'test/index.html': re.compile(rb'js/main\.js\?v=[^"\s]+'),
    }
    old_js = read(root + 'js/main.js')
    start = re.compile(rb'(?:async )?function initCatalog\(\) \{')
    end = b'/* ============================ 9. FAQ'
    new_js = Path('js/main.js').read_bytes()
    catalog = new_js[start.search(new_js).start():new_js.index(end)]
    merged_js = old_js[:start.search(old_js).start()] + catalog + old_js[old_js.index(end):]
    pages = {}
    for path, pattern in versions.items():
        try:
            page = read(root + path)
        except ftplib.error_perm as error:
            if path != 'test/index.html' or not str(error).startswith('550'):
                raise
            continue
        pages[path], count = pattern.subn(b'js/main.js?v=catalog-admin-2', page)
        assert count == 1
    existing = {name.rsplit('/', 1)[-1] for name in ftp.nlst('/private')}
    if 'catalog-admin.hash' not in existing:
        hash_value = os.environ['CATALOG_ADMIN_HASH'].strip().encode()
        assert re.fullmatch(rb'\$2[aby]\$\d{2}\$[./A-Za-z0-9]{53}', hash_value)
        publish('/private/catalog-admin.hash', hash_value, private=True)
    try:
        ftp.mkd(root + 'admin')
    except ftplib.error_perm as error:
        if not str(error).startswith('550'):
            raise
    for path in ('api/catalog-default.json', 'api/catalog-store.php', 'api/catalog.php',
                 'admin/admin.css', 'admin/index.php'):
        publish(root + path, Path(path).read_bytes())
    with urlopen('https://sundem.ru/api/catalog.php', timeout=16) as response:
        items = json.load(response)
        assert isinstance(items, list) and all('description' in item for item in items)
        print('Live catalog items:', len(items), flush=True)
    with urlopen('https://sundem.ru/admin/', timeout=16) as response:
        assert 'Управление каталогом' in response.read().decode()
        assert 'secure' in response.headers.get('Set-Cookie', '').lower()
        print('Live admin login verified', flush=True)
    publish(root + 'js/main.js', merged_js)
    for path, page in pages.items():
        publish(root + path, page)
    print('Storefront published', flush=True)
