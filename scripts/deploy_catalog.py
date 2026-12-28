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


def ensure_dir(path):
    try:
        ftp.mkd(path)
    except ftplib.error_perm as error:
        if not str(error).startswith('550'):
            raise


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
with ftplib.FTP_TLS(timeout=25) as ftp:
    ftp.connect(os.environ['FTP_HOST'], 21)
    ftp.login(os.environ['FTP_USER'], os.environ['FTP_PASSWORD'])
    ftp.prot_p()

    old_js = read(root + 'js/main.js')
    new_js = Path('js/main.js').read_bytes()

    rail_start = b'function initMobileKitRail() {'
    rail_end = b'function initDepthEffects() {'
    new_rail = new_js[new_js.index(rail_start):new_js.index(rail_end)]
    merged_js = old_js[:old_js.index(rail_start)] + new_rail + old_js[old_js.index(rail_end):]

    start = re.compile(rb'(?:async )?function initCatalog\(\) \{')
    end = b'/* ============================ 9. FAQ'
    catalog = new_js[start.search(new_js).start():new_js.index(end)]
    merged_js = merged_js[:start.search(merged_js).start()] + catalog + merged_js[merged_js.index(end):]

    js_pattern = re.compile(rb'js/main\.js(?:\?v=[^"\s]+)?')
    css_pattern = re.compile(rb'css/style\.css(?:\?v=[^"\s]+)?')
    pages = {}
    for path in ('index.html', 'test/index.html'):
        try:
            page = read(root + path)
        except ftplib.error_perm as error:
            if path != 'test/index.html' or not str(error).startswith('550'):
                raise
            continue
        page, js_count = js_pattern.subn(b'js/main.js?v=catalog-admin-7', page)
        assert js_count == 1
        page, css_count = css_pattern.subn(b'css/style.css?v=catalog-cards-7', page)
        assert css_count == 1
        pages[path] = page

    existing = {name.rsplit('/', 1)[-1] for name in ftp.nlst('/private')}
    if 'catalog-admin.hash' not in existing:
        hash_value = os.environ['CATALOG_ADMIN_HASH'].strip().encode()
        assert re.fullmatch(rb'\$2[aby]\$\d{2}\$[./A-Za-z0-9]{53}', hash_value)
        publish('/private/catalog-admin.hash', hash_value, private=True)

    ensure_dir(root + 'admindem')
    ensure_dir(root + 'assets/img/gallery')

    default_items = json.loads(Path('api/catalog-default.json').read_text(encoding='utf-8'))
    asset_paths = []
    for item in default_items:
        for rel in ([item.get('image', '')] + list(item.get('gallery', []))):
            if rel.startswith('assets/img/') and rel not in asset_paths and Path(rel).is_file():
                asset_paths.append(rel)

    existing_img = {name.rsplit('/', 1)[-1] for name in ftp.nlst(root + 'assets/img')}
    existing_gallery = {name.rsplit('/', 1)[-1] for name in ftp.nlst(root + 'assets/img/gallery')}
    for rel in asset_paths:
        filename = rel.rsplit('/', 1)[-1]
        if rel.startswith('assets/img/gallery/'):
            if filename not in existing_gallery:
                publish(root + rel, Path(rel).read_bytes())
        elif filename not in existing_img:
            publish(root + rel, Path(rel).read_bytes())

    for path in (
        'api/catalog-default.json',
        'api/catalog-store.php',
        'api/catalog.php',
        'admindem/admin.css',
        'admindem/admin.js',
        'admindem/index.php',
        'admindem/status.php',
    ):
        publish(root + path, Path(path).read_bytes())

    with urlopen('https://sundem.ru/api/catalog.php?view=storefront', timeout=16) as response:
        storefront = json.load(response)
        items = storefront['products']
        assert isinstance(items, list) and all('description' in item for item in items)
        assert isinstance(storefront.get('kits'), list) and len(storefront['kits']) >= 1
        assert isinstance(storefront.get('equipment'), list) and len(storefront['equipment']) >= 1
        print(
            'Live storefront:', len(items), 'products,',
            len(storefront['categories']), 'categories,',
            len(storefront['kits']), 'kits,',
            len(storefront['equipment']), 'equipment',
            flush=True,
        )
    with urlopen('https://sundem.ru/admindem/', timeout=16) as response:
        assert 'Управление каталогом' in response.read().decode()
        assert 'secure' in response.headers.get('Set-Cookie', '').lower()
        print('Live admindem login verified', flush=True)
    with urlopen('https://sundem.ru/admindem/status.php', timeout=16) as response:
        assert json.load(response) == {'admin': False}
        assert 'Set-Cookie' not in response.headers
        print('Live admindem status verified', flush=True)

    publish(root + 'css/style.css', Path('css/style.css').read_bytes())
    publish(root + 'js/main.js', merged_js)
    for path, page in pages.items():
        publish(root + path, page)
    print('Storefront and admindem published', flush=True)
