import http.client
from base64 import b64decode
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tempfile
import time
from urllib.parse import urlencode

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
    shutil.copytree(root / 'admindem', public / 'admindem')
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

            def request(path, fields=None, cookie=None, photo=None, gallery_photos=None):
                headers = {'Cookie': cookie} if cookie else {}
                body = None
                if fields is not None:
                    headers['Content-Type'] = 'application/x-www-form-urlencoded'
                    body = urlencode(fields, doseq=True)
                if photo is not None or gallery_photos:
                    boundary = 'CatalogTestBoundary'
                    headers['Content-Type'] = 'multipart/form-data; boundary=' + boundary
                    parts = []
                    for key, value in fields.items():
                        values = value if isinstance(value, list) else [value]
                        for val in values:
                            parts.append(
                                f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{val}\r\n'.encode()
                            )
                    if photo is not None:
                        parts.append(
                            f'--{boundary}\r\nContent-Disposition: form-data; name="photo"; filename="test.png"\r\n'
                            'Content-Type: image/png\r\n\r\n'.encode() + photo + b'\r\n'
                        )
                    for idx, gphoto in enumerate(gallery_photos or []):
                        parts.append(
                            f'--{boundary}\r\nContent-Disposition: form-data; name="gallery_photos[]"; filename="g{idx}.png"\r\n'
                            'Content-Type: image/png\r\n\r\n'.encode() + gphoto + b'\r\n'
                        )
                    parts.append(f'--{boundary}--\r\n'.encode())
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

            def storefront():
                status, _, page = request('/api/catalog.php?view=storefront')
                assert status == 200
                return json.loads(page)

            # Verify legacy flat catalog-groups.json compatibility
            (private / 'catalog-groups.json').write_text(
                json.dumps({'legacy-cat': 'Старая категория'}, ensure_ascii=False), encoding='utf-8'
            )
            assert 'legacy-cat' in storefront()['categories']
            (private / 'catalog-groups.json').unlink()

            base_count = len(json.loads((root / 'api' / 'catalog-default.json').read_text(encoding='utf-8')))
            assert len(catalogue()) == base_count
            # Regular unauthenticated visitor must see admin=false and receive no Set-Cookie
            st, st_headers, st_body = request('/admindem/status.php')
            assert st == 200 and json.loads(st_body) == {'admin': False} and 'Set-Cookie' not in st_headers
            status, headers, page = request('/admindem/')
            assert status == 200 and 'secure' in headers['Set-Cookie'].lower(), status
            cookie = headers['Set-Cookie'].split(';')[0]
            assert request('/admindem/', {'action': 'save', 'csrf': token(page, 'csrf')}, cookie)[0] == 403
            status, headers, _ = request('/admindem/', {
                'csrf': token(page, 'csrf'), 'action': 'login', 'password': password}, cookie)
            assert status == 303
            cookie = headers['Set-Cookie'].split(';')[0]
            st, _, st_body = request('/admindem/status.php', cookie=cookie)
            assert st == 200 and json.loads(st_body) == {'admin': True}

            _, _, panel = request('/admindem/', cookie=cookie)
            assert panel.count('class="catalog-card') == base_count
            csrf = token(panel, 'csrf')

            # Category add + duplicate rejection
            _, _, category_form = request('/admindem/?categories=1', cookie=cookie)
            category_fields = {'action': 'add_category', 'csrf': csrf,
                               'category_name': 'Зарядные устройства'}
            assert request('/admindem/?categories=1', category_fields, cookie)[0] == 303
            assert request('/admindem/?categories=1', category_fields, cookie)[0] != 303
            sf = storefront()
            category = next(key for key, name in sf['categories'].items() if name == 'Зарядные устройства')
            assert len(sf['products']) == base_count

            # Category rename + reorder
            assert request('/admindem/?categories=1', {
                'action': 'rename_category', 'csrf': csrf,
                'category_key': category, 'category_name': 'Генераторы и АВР',
            }, cookie)[0] == 303
            assert storefront()['categories'][category] == 'Генераторы и АВР'

            keys_before = list(storefront()['categories'].keys())
            assert request('/admindem/?categories=1', {
                'action': 'move_category', 'csrf': csrf,
                'category_key': category, 'direction': 'up',
            }, cookie)[0] == 303
            keys_after = list(storefront()['categories'].keys())
            assert keys_after.index(category) == keys_before.index(category) - 1

            # Edit product + CSRF + stale revision + hide
            first = catalogue()[0]
            target = '/admindem/?edit=' + first['id']
            status, _, page = request(target, cookie=cookie)
            assert status == 200 and first['name'] in page
            fields = {k: first[k] for k in ('id', 'name', 'model', 'price', 'group', 'description')}
            fields.update(csrf=csrf, revision=token(page, 'revision'),
                          action='save', price='99 001 ₽', visible='on')
            assert request(target, dict(fields, csrf='invalid'), cookie)[0] == 403
            assert request(target, fields, cookie)[0] == 303
            assert catalogue()[0]['price'] == '99 001 ₽'
            assert request(target, fields, cookie)[0] != 303
            _, _, page = request(target, cookie=cookie)
            fields['revision'] = token(page, 'revision')
            del fields['visible']
            assert request(target, fields, cookie)[0] == 303
            assert len(catalogue()) == base_count - 1

            # Status filter + search
            _, _, hidden_page = request('/admindem/?status=hidden', cookie=cookie)
            assert hidden_page.count('class="catalog-card') == 1 and first['name'] in hidden_page
            _, _, search_page = request('/admindem/?' + urlencode({'q': 'Deye на 8'}), cookie=cookie)
            assert search_page.count('class="catalog-card') == 1 and 'Deye на 8' in search_page

            # Quick toggle visibility back on + quick price edit from card
            assert request('/admindem/', {
                'action': 'toggle_visible', 'csrf': csrf, 'id': first['id'],
            }, cookie)[0] == 303
            assert len(catalogue()) == base_count
            assert request('/admindem/', {
                'action': 'quick_price', 'csrf': csrf, 'id': first['id'], 'price': '17 500 ₽',
            }, cookie)[0] == 303
            assert catalogue()[0]['price'] == '17 500 ₽'

            # Bulk price update + stale revision rejection
            _, _, prices_page = request('/admindem/?prices=1', cookie=cookie)
            bulk_rev = token(prices_page, 'revision')
            second = catalogue()[1]
            bulk_payload = {
                'action': 'bulk_prices', 'csrf': csrf, 'revision': bulk_rev,
                f"prices[{first['id']}]": '18 000 ₽',
                f"prices[{second['id']}]": '55 000 ₽',
            }
            assert request('/admindem/?prices=1', bulk_payload, cookie)[0] == 303
            assert catalogue()[0]['price'] == '18 000 ₽'
            assert catalogue()[1]['price'] == '55 000 ₽'
            assert request('/admindem/?prices=1', bulk_payload, cookie)[0] != 303

            # Move item down (global) and up (within category filter)
            first_id, second_id = catalogue()[0]['id'], catalogue()[1]['id']
            assert request('/admindem/', {
                'action': 'move_item', 'csrf': csrf, 'id': first_id, 'direction': 'down',
            }, cookie)[0] == 303
            assert catalogue()[0]['id'] == second_id and catalogue()[1]['id'] == first_id

            inverters_before = [p['id'] for p in catalogue() if p['group'] == 'inverters']
            assert request('/admindem/', {
                'action': 'move_item', 'csrf': csrf, 'id': inverters_before[1],
                'direction': 'up', 'return_group': 'inverters',
            }, cookie)[0] == 303
            inverters_after = [p['id'] for p in catalogue() if p['group'] == 'inverters']
            assert inverters_after[0] == inverters_before[1] and inverters_after[1] == inverters_before[0]

            # Add product with 3-block template + main photo + gallery photo (and verify category preselection from URL)
            _, _, page = request('/admindem/?edit=new&group=' + category, cookie=cookie)
            assert f'value="{category}" selected' in page
            fields.update(
                id='', name='Test product', visible='on', group=category,
                description='Короткое вступление о товаре.',
                purpose='Пункт 1\nПункт 2',
                specs='Мощность | 3500 Вт\nВес | 45 кг',
                revision=token(page, 'revision'),
            )
            png = b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j0i8AAAAASUVORK5CYII=')
            assert request('/admindem/?edit=new', fields, cookie, photo=png, gallery_photos=[png])[0] == 303
            added = catalogue()[-1]
            assert added['name'] == 'Test product' and added['group'] == category
            assert added['purpose'] == 'Пункт 1\nПункт 2' and 'Мощность | 3500 Вт' in added['specs']
            assert len(added['gallery']) == 1
            assert request('/' + added['image'])[2] == png
            assert request('/' + added['gallery'][0])[2] == png
            assert request('/api/catalog.php?image=../catalog-admin.hash')[0] == 404
            uploaded_file = private / 'catalog-images' / added['image'].split('image=')[1]
            gallery_file = private / 'catalog-images' / added['gallery'][0].split('image=')[1]
            assert uploaded_file.is_file() and gallery_file.is_file()

            # Duplicate product (hidden copy sharing image + gallery safely)
            status, headers, _ = request('/admindem/', {
                'action': 'duplicate', 'csrf': csrf, 'id': added['id'],
            }, cookie)
            assert status == 303 and 'edit=' in headers['Location']
            copy_id = re.search(r'edit=([^&]+)', headers['Location']).group(1)
            assert len(catalogue()) == base_count + 1  # duplicate is hidden on storefront
            _, _, copy_page = request('/admindem/?edit=' + copy_id, cookie=cookie)
            assert 'Test product (копия)' in copy_page

            # Remove main photo + gallery photo on original: shared files must stay alive for copy!
            _, _, added_page = request('/admindem/?edit=' + added['id'], cookie=cookie)
            assert request('/admindem/?edit=' + added['id'], {
                'action': 'save', 'csrf': csrf, 'revision': token(added_page, 'revision'),
                'id': added['id'], 'name': added['name'], 'model': added['model'],
                'price': added['price'], 'group': added['group'], 'description': added['description'],
                'purpose': added['purpose'], 'specs': added['specs'],
                'visible': 'on', 'remove_photo': 'on', 'remove_gallery[]': [added['gallery'][0]],
            }, cookie)[0] == 303
            assert catalogue()[-1]['image'] == '' and catalogue()[-1]['gallery'] == []
            assert uploaded_file.is_file() and gallery_file.is_file()

            # Delete copy: now both uploaded images have no references and must be cleaned up!
            _, _, panel_now = request('/admindem/', cookie=cookie)
            assert request('/admindem/', {
                'action': 'delete', 'csrf': csrf, 'id': copy_id, 'revision': token(panel_now, 'revision'),
            }, cookie)[0] == 303
            assert not uploaded_file.exists() and not gallery_file.exists()

            # Category delete with product reassignment (cannot delete without target_group)
            assert request('/admindem/?categories=1', {
                'action': 'delete_category', 'csrf': csrf, 'category_key': category,
            }, cookie)[0] != 303
            assert request('/admindem/?categories=1', {
                'action': 'delete_category', 'csrf': csrf, 'category_key': category,
                'target_group': 'panels',
            }, cookie)[0] == 303
            sf_after = storefront()
            assert category not in sf_after['categories']
            moved_product = next(p for p in sf_after['products'] if p['id'] == added['id'])
            assert moved_product['group'] == 'panels'

            # Delete added product
            _, _, panel_now = request('/admindem/', cookie=cookie)
            assert request('/admindem/', {
                'action': 'delete', 'csrf': csrf, 'id': added['id'], 'revision': token(panel_now, 'revision'),
            }, cookie)[0] == 303
            assert len(catalogue()) == base_count

            # ---- Kits CRUD + ordering + photo upload + storefront sync ----
            sf0 = storefront()
            assert len(sf0['kits']) == 3 and sf0['kits'][0]['id'] == 'kit_1'
            _, _, kits_page = request('/admindem/?kits=1', cookie=cookie)
            assert 'Автономный' in kits_page and 'Оптимальный' in kits_page
            _, _, kit_new_page = request('/admindem/?edit_kit=new', cookie=cookie)
            status, headers, _ = request('/admindem/?edit_kit=new', {
                'action': 'save_kit', 'csrf': csrf, 'revision': token(kit_new_page, 'revision'),
                'id': '', 'label': 'Комплект / 04', 'badge': 'Новинка', 'highlight': 'on',
                'power': '10', 'unit': 'кВт', 'name': 'Комфорт 10',
                'features': 'Deye 10 кВт · 18 панелей NAMKOO 620 Вт · АКБ Dyness 10 кВт·ч',
                'note': 'От 690 000 ₽ под ключ', 'phase': '3 фазы',
                'image_note': 'Панели + инвертор + АКБ', 'lead_title': 'Заказ: Комфорт 10',
                'visible': 'on',
            }, cookie, photo=b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='))
            assert status == 303 and 'edit_kit=' in headers['Location']
            new_kit_id = re.search(r'edit_kit=([^&]+)', headers['Location']).group(1)
            sf_kits = storefront()['kits']
            assert len(sf_kits) == 4 and sf_kits[-1]['name'] == 'Комфорт 10' and sf_kits[-1]['highlight'] is True
            kit_img_file = private / 'catalog-images' / sf_kits[-1]['image'].split('image=')[1]
            assert kit_img_file.is_file()

            # Move kit up, hide, show, duplicate, delete + verify image cleanup
            assert request('/admindem/?kits=1', {'action': 'move_kit', 'csrf': csrf, 'id': new_kit_id, 'direction': 'up'}, cookie)[0] == 303
            assert storefront()['kits'][2]['id'] == new_kit_id
            assert request('/admindem/?kits=1', {'action': 'toggle_kit_visible', 'csrf': csrf, 'id': new_kit_id}, cookie)[0] == 303
            assert len(storefront()['kits']) == 3
            assert request('/admindem/?kits=1', {'action': 'toggle_kit_visible', 'csrf': csrf, 'id': new_kit_id}, cookie)[0] == 303
            assert len(storefront()['kits']) == 4
            status, headers, _ = request('/admindem/?kits=1', {'action': 'duplicate_kit', 'csrf': csrf, 'id': new_kit_id}, cookie)
            assert status == 303 and 'edit_kit=' in headers['Location']
            dup_kit_id = re.search(r'edit_kit=([^&]+)', headers['Location']).group(1)
            _, _, kits_page = request('/admindem/?kits=1', cookie=cookie)
            assert request('/admindem/?kits=1', {'action': 'delete_kit', 'csrf': csrf, 'id': new_kit_id, 'revision': token(kits_page, 'revision')}, cookie)[0] == 303
            assert kit_img_file.is_file()  # still referenced by duplicate
            _, _, kits_page = request('/admindem/?kits=1', cookie=cookie)
            assert request('/admindem/?kits=1', {'action': 'delete_kit', 'csrf': csrf, 'id': dup_kit_id, 'revision': token(kits_page, 'revision')}, cookie)[0] == 303
            assert not kit_img_file.exists() and len(storefront()['kits']) == 3

            # ---- Equipment CRUD + ordering + photo upload + storefront sync ----
            assert len(sf0['equipment']) == 3 and sf0['equipment'][0]['id'] == 'equip_deye'
            _, _, eq_page = request('/admindem/?equipment=1', cookie=cookie)
            assert 'Гибридные инверторы Deye' in eq_page and 'Аккумуляторы Dyness' in eq_page
            _, _, eq_edit = request('/admindem/?edit_equipment=equip_dyness', cookie=cookie)
            assert request('/admindem/?edit_equipment=equip_dyness', {
                'action': 'save_equipment', 'csrf': csrf, 'revision': token(eq_edit, 'revision'),
                'id': 'equip_dyness', 'tag': 'Накопители LiFePO4',
                'name': 'Аккумуляторы Dyness Pro',
                'description': 'Обновлённое описание накопителей энергии с ресурсом 6000+ циклов.',
                'chip': '5,12 / 16 кВт·ч', 'visible': 'on',
            }, cookie)[0] == 303
            sf_eq = storefront()['equipment']
            dyness = next(e for e in sf_eq if e['id'] == 'equip_dyness')
            assert dyness['name'] == 'Аккумуляторы Dyness Pro' and dyness['chip'] == '5,12 / 16 кВт·ч'
            assert request('/admindem/?equipment=1', {'action': 'move_equipment', 'csrf': csrf, 'id': 'equip_dyness', 'direction': 'up'}, cookie)[0] == 303
            assert storefront()['equipment'][0]['id'] == 'equip_dyness'
            assert request('/admindem/?equipment=1', {'action': 'toggle_equipment_visible', 'csrf': csrf, 'id': 'equip_dyness'}, cookie)[0] == 303
            assert len(storefront()['equipment']) == 2

            # Logout disables /admindem/status.php immediately
            assert request('/admindem/', {'action': 'logout', 'csrf': csrf}, cookie)[0] == 303
            st, _, st_body = request('/admindem/status.php', cookie=cookie)
            assert st == 200 and json.loads(st_body) == {'admin': False}

            print('PASS: all catalog, kits, and equipment admin features verified')
        finally:
            server.terminate()
            server.wait(timeout=5)
