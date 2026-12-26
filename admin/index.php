<?php
declare(strict_types=1);
require dirname(__DIR__) . '/api/catalog-store.php';
require dirname(__DIR__) . '/api/lead-rate-limit.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; style-src \'self\'; img-src \'self\'; form-action \'self\'; frame-ancestors \'none\'; base-uri \'none\'');

$hash = @file_get_contents(catalogDirectory() . '/catalog-admin.hash');
if ($hash === false || trim($hash) === '') {
    http_response_code(503);
    exit('Панель временно недоступна.');
}
$hash = trim($hash);
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_samesite', 'Strict');
session_name('sundem_catalog');
session_set_cookie_params(0, '/admin/', '', true, true);
session_start();
$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(32));
$signedIn = ($_SESSION['expires'] ?? 0) > time();
$error = '';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function adminField(string $name, int $max, bool $required = true): string
{
    $value = $_POST[$name] ?? '';
    if (!is_string($value) || ($required && trim($value) === '') || !mb_check_encoding($value, 'UTF-8')
        || mb_strlen($value) > $max) {
        throw new RuntimeException('Проверьте, что обязательные поля заполнены и текст укладывается в лимиты.');
    }
    return trim($value);
}

function catalogPhoto(array $upload): array
{
    if ($upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException('Не удалось загрузить фото. Максимальный размер — 5 МБ.');
    }
    $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $info = @getimagesize($upload['tmp_name']);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
    if (!$info || ($info['mime'] ?? '') !== $mime || !isset($types[$mime])
        || max($info[0], $info[1]) > 5000) {
        throw new RuntimeException('Загрузите JPG, PNG или WebP размером до 5000 пикселей по каждой стороне.');
    }
    $directory = catalogDirectory() . '/catalog-images';
    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        throw new RuntimeException('Папка фотографий недоступна.');
    }
    $file = bin2hex(random_bytes(16)) . '.' . $types[$mime];
    $path = $directory . '/' . $file;
    if (!move_uploaded_file($upload['tmp_name'], $path)) {
        throw new RuntimeException('Не удалось сохранить фото.');
    }
    return ['api/catalog.php?image=' . $file, $path];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
            http_response_code(403);
            throw new RuntimeException('Обновите страницу и повторите действие.');
        }
        $action = $_POST['action'] ?? '';
        if ($action === 'login' && !$signedIn) {
            $rate = trackLeadRate(catalogDirectory() . '/catalog-login', [
                'mode' => 'enforce', 'secret' => $hash, 'windows' => [900 => 8], 'ban_seconds' => 900,
            ], $_SERVER, 'catalog_login');
            if ($rate['blocked']) {
                http_response_code(429);
                throw new RuntimeException('Слишком много попыток. Попробуйте позже.');
            }
            if (!password_verify(adminField('password', 72), $hash)) {
                throw new RuntimeException('Неверный пароль.');
            }
            session_regenerate_id(true);
            $_SESSION = ['expires' => time() + 8 * 3600, 'csrf' => bin2hex(random_bytes(32))];
            header('Location: /admin/', true, 303);
            exit;
        }
        if ($action === 'logout' && $signedIn) {
            $_SESSION = [];
            session_destroy();
            header('Location: /admin/', true, 303);
            exit;
        }
        if ($action === 'add_category' && $signedIn) {
            $name = preg_replace('/\s+/u', ' ', adminField('category_name', 45));
            catalogAddGroup($name);
            header('Location: /admin/?categories=1&saved=1', true, 303);
            exit;
        }
        if ($action === 'save' && $signedIn) {
            $id = adminField('id', 64, false);
            $item = [
                'id' => $id === '' ? bin2hex(random_bytes(16)) : $id,
                'name' => adminField('name', 120),
                'model' => adminField('model', 160, false),
                'price' => adminField('price', 50),
                'group' => adminField('group', 30),
                'description' => adminField('description', 2000, false),
                'visible' => isset($_POST['visible']),
                'image' => '',
            ];
            if (!isset(catalogGroups()[$item['group']])) {
                throw new RuntimeException('Выберите категорию.');
            }
            $existing = array_column(catalogRead(), null, 'id');
            if ($id !== '' && !isset($existing[$id])) {
                throw new RuntimeException('Товар не найден.');
            }
            $item['image'] = $existing[$id]['image'] ?? '';
            $upload = $_FILES['photo'] ?? ['error' => UPLOAD_ERR_NO_FILE];
            $photo = null;
            if ($upload['error'] !== UPLOAD_ERR_NO_FILE) {
                list($item['image'], $photo) = catalogPhoto($upload);
            }
            try {
                catalogSave($item, adminField('revision', 64));
            } catch (Throwable $failure) {
                if ($photo !== null) {
                    unlink($photo);
                }
                throw $failure;
            }
            header('Location: /admin/?edit=' . rawurlencode($item['id']) . '&saved=1', true, 303);
            exit;
        }
        http_response_code(403);
        throw new RuntimeException('Войдите в панель, чтобы продолжить.');
    } catch (RuntimeException $failure) {
        $error = $failure->getMessage();
    } catch (Throwable $failure) {
        error_log('Catalog admin request failed: ' . $failure->getMessage());
        $error = 'Не удалось выполнить действие. Попробуйте ещё раз.';
    }
}
$items = $signedIn ? catalogRead() : [];
$groups = $signedIn ? catalogGroups() : [];
$showCategories = isset($_GET['categories']);
$groupFilter = is_string($_GET['group'] ?? null) && isset($groups[$_GET['group']]) ? $_GET['group'] : '';
$filteredItems = array_filter($items, static function (array $item) use ($groupFilter): bool {
    return $groupFilter === '' || $item['group'] === $groupFilter;
});
$byId = array_column($items, null, 'id');
$editId = is_string($_GET['edit'] ?? null) ? $_GET['edit'] : null;
$edit = $editId === 'new' ? ['id'=>'','name'=>'','model'=>'','price'=>'','group'=>'panels','description'=>'','image'=>'','visible'=>true]
    : ($byId[$editId] ?? null);
if ($error !== '' && $edit !== null && ($_POST['action'] ?? '') === 'save') {
    foreach (['name','model','price','group','description'] as $field) {
        if (is_string($_POST[$field] ?? null)) {
            $edit[$field] = $_POST[$field];
        }
    }
    $edit['visible'] = isset($_POST['visible']);
}
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Каталог · ДЭМ</title>
  <link rel="stylesheet" href="/admin/admin.css?v=2">
</head>
<body>
<main class="<?= $signedIn ? '' : 'login' ?>">
  <header><div><span class="brand">ДЭМ</span><h1>Управление каталогом</h1></div>
  <?php if ($signedIn): ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
      <button class="secondary" name="action" value="logout">Выйти</button></form>
  <?php endif; ?></header>
  <?php if ($error !== ''): ?><p class="notice error" role="alert"><?= h($error) ?></p><?php endif; ?>
  <?php if (!$signedIn): ?>
    <form method="post" class="panel">
      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
      <label>Пароль<input name="password" type="password" autocomplete="current-password" maxlength="72" required></label>
      <button name="action" value="login">Войти</button>
    </form>
  <?php else: ?>
    <nav class="toolbar" aria-label="Каталог">
      <a href="/admin/">Все товары</a><a href="/admin/?categories=1">Категории</a>
      <a href="/#catalog">Открыть витрину</a><a class="button" href="/admin/?edit=new">+ Добавить товар</a>
    </nav>
    <?php if ($showCategories): ?>
      <form method="post" class="panel">
        <h2>Категории витрины</h2>
        <?php if (isset($_GET['saved']) && $error === ''): ?><p class="notice" role="status">Категория добавлена.</p><?php endif; ?>
        <div class="filters"><?php foreach ($groups as $key => $label): ?>
          <a href="/admin/?group=<?= h($key) ?>"><?= h($label) ?></a>
        <?php endforeach; ?></div>
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <label>Название новой категории<input name="category_name" maxlength="45" placeholder="Например, Зарядные устройства" required></label>
        <button name="action" value="add_category">Добавить категорию</button>
      </form>
    <?php elseif ($edit !== null): ?>
      <form method="post" enctype="multipart/form-data" class="panel">
        <?php if (isset($_GET['saved']) && $error === ''): ?><p class="notice" role="status">Изменения сохранены.</p><?php endif; ?>
        <h2><?= $edit['id'] === '' ? 'Новый товар' : 'Редактировать товар' ?></h2>
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="revision" value="<?= h($error !== '' && is_string($_POST['revision'] ?? null) ? $_POST['revision'] : catalogRevision($items)) ?>">
        <input type="hidden" name="id" value="<?= h($edit['id']) ?>">
        <label>Название<input name="name" maxlength="120" value="<?= h($edit['name']) ?>" required></label>
        <label>Модель или характеристики<input name="model" maxlength="160" value="<?= h($edit['model']) ?>"></label>
        <div class="grid">
          <label>Цена<input name="price" maxlength="50" value="<?= h($edit['price']) ?>" placeholder="16 380 ₽ или По запросу" required></label>
          <label>Категория<select name="group"><?php foreach ($groups as $key => $label): ?>
            <option value="<?= h($key) ?>" <?= $edit['group'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
          <?php endforeach; ?></select></label>
        </div>
        <label>Описание<textarea name="description" rows="5" maxlength="2000"><?= h($edit['description']) ?></textarea></label>
        <?php if ($edit['image'] !== ''): ?><img class="preview" src="/<?= h($edit['image']) ?>" alt="Фото товара"><?php endif; ?>
        <label>Новое фото <small>JPG, PNG или WebP, до 5 МБ</small><input type="file" name="photo" accept="image/jpeg,image/png,image/webp"></label>
        <label class="checkbox"><input type="checkbox" name="visible" <?= $edit['visible'] ? 'checked' : '' ?>> Показывать на сайте</label>
        <button name="action" value="save">Сохранить товар</button>
      </form>
    <?php else: ?>
      <nav class="filters" aria-label="Фильтр по категориям">
        <a href="/admin/" <?= $groupFilter === '' ? 'aria-current="page"' : '' ?>>Все</a>
        <?php foreach ($groups as $key => $label): ?>
          <a href="/admin/?group=<?= h($key) ?>" <?= $groupFilter === $key ? 'aria-current="page"' : '' ?>><?= h($label) ?></a>
        <?php endforeach; ?>
      </nav>
      <?php if ($filteredItems === []): ?><p>В этой категории пока нет товаров.</p><?php endif; ?>
      <ul class="items"><?php foreach ($filteredItems as $item): ?>
        <li class="catalog-card">
          <a class="card-photo" href="/admin/?edit=<?= h($item['id']) ?>" aria-label="<?= h('Изменить ' . $item['name']) ?>">
            <img src="/<?= h($item['image'] !== '' ? $item['image'] : 'assets/logo-mark.svg') ?>" alt="" loading="lazy">
          </a>
          <div class="card-content">
            <span class="card-category"><?= h($groups[$item['group']] ?? 'Оборудование') ?></span>
            <h2><?= h($item['name']) ?></h2>
            <?php if ($item['model'] !== ''): ?><p><?= h($item['model']) ?></p><?php endif; ?>
            <div class="card-meta"><strong><?= h($item['price']) ?></strong><span class="visibility <?= $item['visible'] ? '' : 'hidden-product' ?>"><?= $item['visible'] ? 'На сайте' : 'Скрыт' ?></span></div>
            <a class="button outline" href="/admin/?edit=<?= h($item['id']) ?>">Редактировать</a>
          </div>
        </li>
      <?php endforeach; ?></ul>
    <?php endif; ?>
  <?php endif; ?>
</main>
</body>
</html>
