<?php
declare(strict_types=1);
require dirname(__DIR__) . '/api/catalog-store.php';
require dirname(__DIR__) . '/api/lead-rate-limit.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; style-src \'self\'; script-src \'self\'; img-src \'self\' blob:; form-action \'self\'; frame-ancestors \'none\'; base-uri \'none\'');

$localNoAuth = PHP_SAPI === 'cli-server' && getenv('SUNDEM_LOCAL_NO_AUTH') === '1';
$hash = '';
if (!$localNoAuth) {
    $rawHash = @file_get_contents(catalogDirectory() . '/catalog-admin.hash');
    if ($rawHash === false || trim($rawHash) === '') {
        http_response_code(503);
        exit('Панель временно недоступна.');
    }
    $hash = trim($rawHash);
}
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_samesite', 'Strict');
session_name('sundem_catalog');
session_set_cookie_params(0, '/admindem/', '', !$localNoAuth, true);
session_start();
$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(32));
$signedIn = $localNoAuth || (($_SESSION['expires'] ?? 0) > time());
$error = '';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function adminField(string $name, int $max, bool $required = true): string
{
    $value = $_POST[$name] ?? '';
    if (!is_string($value) || ($required && trim($value) === '') || !mb_check_encoding($value, 'UTF-8')
        || mb_strlen($value, 'UTF-8') > $max) {
        throw new RuntimeException('Проверьте, что обязательные поля заполнены и текст укладывается в лимиты.');
    }
    return trim(str_replace("\r\n", "\n", $value));
}

function adminQueryString(array $params): string
{
    $filtered = [];
    foreach ($params as $key => $value) {
        if ($value !== '' && $value !== null) {
            $filtered[$key] = $value;
        }
    }
    $query = http_build_query($filtered);
    return $query === '' ? '/admindem/' : '/admindem/?' . $query;
}

function adminReturnState(array $source, array $groups): array
{
    $group = is_string($source['group'] ?? null) && isset($groups[$source['group']]) ? $source['group'] : '';
    $status = is_string($source['status'] ?? null) && in_array($source['status'], ['visible', 'hidden'], true)
        ? $source['status'] : '';
    $query = is_string($source['q'] ?? null) && mb_check_encoding($source['q'], 'UTF-8')
        ? trim(mb_substr($source['q'], 0, 80, 'UTF-8')) : '';
    return ['group' => $group, 'status' => $status, 'q' => $query];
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

function adminNormalizeFileList(?array $files): array
{
    if ($files === null || !isset($files['error'])) {
        return [];
    }
    if (!is_array($files['error'])) {
        return $files['error'] === UPLOAD_ERR_NO_FILE ? [] : [$files];
    }
    $result = [];
    $count = count($files['error']);
    for ($i = 0; $i < $count; $i++) {
        $errorCode = $files['error'][$i] ?? UPLOAD_ERR_NO_FILE;
        if ($errorCode === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $result[] = [
            'name' => $files['name'][$i] ?? '',
            'type' => $files['type'][$i] ?? '',
            'tmp_name' => $files['tmp_name'][$i] ?? '',
            'error' => $errorCode,
            'size' => $files['size'][$i] ?? 0,
        ];
    }
    return $result;
}

function adminProductCountLabel(int $count): string
{
    $mod100 = $count % 100;
    $mod10 = $count % 10;
    if ($mod100 >= 11 && $mod100 <= 14) {
        return $count . ' товаров';
    }
    if ($mod10 === 1) {
        return $count . ' товар';
    }
    if ($mod10 >= 2 && $mod10 <= 4) {
        return $count . ' товара';
    }
    return $count . ' товаров';
}

function adminTemplateBlocksCount(array $item): int
{
    $filled = 0;
    if (trim((string) ($item['description'] ?? '')) !== '') {
        $filled++;
    }
    if (trim((string) ($item['purpose'] ?? '')) !== '') {
        $filled++;
    }
    if (trim((string) ($item['specs'] ?? '')) !== '') {
        $filled++;
    }
    return $filled;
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
            header('Location: /admindem/', true, 303);
            exit;
        }
        if ($action === 'logout' && $signedIn) {
            $_SESSION = [];
            session_destroy();
            header('Location: /admindem/', true, 303);
            exit;
        }
        if ($signedIn) {
            $currentGroups = catalogGroups();
            $returnState = adminReturnState([
                'group' => $_POST['return_group'] ?? null,
                'status' => $_POST['return_status'] ?? null,
                'q' => $_POST['return_q'] ?? null,
            ], $currentGroups);

            if ($action === 'add_category') {
                $name = preg_replace('/\s+/u', ' ', adminField('category_name', 45));
                catalogAddGroup($name);
                header('Location: /admindem/?categories=1&saved=1&notice=cat_added', true, 303);
                exit;
            }
            if ($action === 'rename_category') {
                $key = adminField('category_key', 40);
                $name = preg_replace('/\s+/u', ' ', adminField('category_name', 45));
                catalogRenameGroup($key, $name);
                header('Location: /admindem/?categories=1&notice=cat_renamed', true, 303);
                exit;
            }
            if ($action === 'move_category') {
                $key = adminField('category_key', 40);
                $direction = adminField('direction', 10);
                if (!in_array($direction, ['up', 'down'], true)) {
                    throw new RuntimeException('Неверное направление перемещения.');
                }
                catalogMoveGroup($key, $direction);
                header('Location: /admindem/?categories=1&notice=cat_moved', true, 303);
                exit;
            }
            if ($action === 'delete_category') {
                $key = adminField('category_key', 40);
                $targetGroup = adminField('target_group', 40, false);
                catalogDeleteGroup($key, $targetGroup);
                header('Location: /admindem/?categories=1&notice=cat_deleted', true, 303);
                exit;
            }
            if ($action === 'toggle_visible') {
                $id = adminField('id', 64);
                $visible = catalogToggleVisible($id);
                $params = $returnState;
                $params['notice'] = $visible ? 'shown' : 'hidden';
                header('Location: ' . adminQueryString($params), true, 303);
                exit;
            }
            if ($action === 'quick_price') {
                $id = adminField('id', 64);
                $price = adminField('price', 50);
                catalogUpdatePrice($id, $price);
                $params = $returnState;
                $params['notice'] = 'price_saved';
                header('Location: ' . adminQueryString($params), true, 303);
                exit;
            }
            if ($action === 'bulk_prices') {
                $rawPrices = $_POST['prices'] ?? null;
                if (!is_array($rawPrices)) {
                    throw new RuntimeException('Не переданы цены для обновления.');
                }
                $pricesById = [];
                foreach ($rawPrices as $itemId => $rawPrice) {
                    if (!is_string($itemId) || $itemId === '' || !is_string($rawPrice)
                        || !mb_check_encoding($rawPrice, 'UTF-8')) {
                        throw new RuntimeException('Проверьте формат введённых цен.');
                    }
                    $cleanPrice = trim($rawPrice);
                    if ($cleanPrice === '' || mb_strlen($cleanPrice, 'UTF-8') > 50) {
                        throw new RuntimeException('Цена не может быть пустой или длиннее 50 символов.');
                    }
                    $pricesById[$itemId] = $cleanPrice;
                }
                $changed = catalogBulkUpdatePrices($pricesById, adminField('revision', 64));
                $params = ['prices' => '1', 'notice' => $changed > 0 ? 'prices_saved' : 'prices_unchanged'];
                if ($returnState['group'] !== '') {
                    $params['group'] = $returnState['group'];
                }
                header('Location: ' . adminQueryString($params), true, 303);
                exit;
            }
            if ($action === 'move_item') {
                $id = adminField('id', 64);
                $direction = adminField('direction', 10);
                if (!in_array($direction, ['up', 'down'], true)) {
                    throw new RuntimeException('Неверное направление перемещения.');
                }
                catalogMoveItem($id, $direction, $returnState['group'], $returnState['status'], $returnState['q']);
                $params = $returnState;
                $params['notice'] = 'moved';
                header('Location: ' . adminQueryString($params), true, 303);
                exit;
            }
            if ($action === 'duplicate') {
                $id = adminField('id', 64);
                $copyId = catalogDuplicate($id);
                header('Location: /admindem/?edit=' . rawurlencode($copyId) . '&notice=duplicated', true, 303);
                exit;
            }
            if ($action === 'delete') {
                $id = adminField('id', 64);
                $revision = adminField('revision', 64, false);
                catalogDelete($id, $revision);
                $params = $returnState;
                $params['notice'] = 'deleted';
                header('Location: ' . adminQueryString($params), true, 303);
                exit;
            }
            if ($action === 'save') {
                $id = adminField('id', 64, false);
                $item = [
                    'id' => $id === '' ? bin2hex(random_bytes(16)) : $id,
                    'name' => adminField('name', 120),
                    'model' => adminField('model', 160, false),
                    'price' => adminField('price', 50),
                    'group' => adminField('group', 40),
                    'description' => adminField('description', 800, false),
                    'purpose' => adminField('purpose', 1500, false),
                    'specs' => adminField('specs', 1500, false),
                    'visible' => isset($_POST['visible']),
                    'image' => '',
                    'gallery' => [],
                ];
                if (!isset($currentGroups[$item['group']])) {
                    throw new RuntimeException('Выберите категорию.');
                }
                $existing = array_column(catalogRead(), null, 'id');
                if ($id !== '' && !isset($existing[$id])) {
                    throw new RuntimeException('Товар не найден.');
                }
                $item['image'] = isset($_POST['remove_photo']) ? '' : ($existing[$id]['image'] ?? '');
                $existingGallery = catalogNormalizeGallery($existing[$id]['gallery'] ?? []);
                $removeGallery = is_array($_POST['remove_gallery'] ?? null) ? $_POST['remove_gallery'] : [];
                $keptGallery = [];
                foreach ($existingGallery as $galleryImage) {
                    if (!in_array($galleryImage, $removeGallery, true)) {
                        $keptGallery[] = $galleryImage;
                    }
                }
                $item['gallery'] = $keptGallery;

                $uploadedPaths = [];
                try {
                    $upload = $_FILES['photo'] ?? ['error' => UPLOAD_ERR_NO_FILE];
                    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                        list($item['image'], $photoPath) = catalogPhoto($upload);
                        $uploadedPaths[] = $photoPath;
                    }
                    $galleryUploads = adminNormalizeFileList($_FILES['gallery_photos'] ?? null);
                    if (count($item['gallery']) + count($galleryUploads) > 12) {
                        throw new RuntimeException('В галерее товара может быть не больше 12 дополнительных фото.');
                    }
                    foreach ($galleryUploads as $galleryUpload) {
                        list($galleryUrl, $galleryPath) = catalogPhoto($galleryUpload);
                        $item['gallery'][] = $galleryUrl;
                        $uploadedPaths[] = $galleryPath;
                    }
                    catalogSave($item, adminField('revision', 64));
                } catch (Throwable $failure) {
                    foreach ($uploadedPaths as $uploadedPath) {
                        if (is_file($uploadedPath)) {
                            @unlink($uploadedPath);
                        }
                    }
                    throw $failure;
                }
                header('Location: /admindem/?edit=' . rawurlencode($item['id']) . '&saved=1', true, 303);
                exit;
            }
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
$revision = $signedIn ? catalogRevision($items) : '';
$showCategories = isset($_GET['categories']);
$showPrices = isset($_GET['prices']);
$filters = $signedIn ? adminReturnState($_GET, $groups) : ['group' => '', 'status' => '', 'q' => ''];
$groupFilter = $filters['group'];
$statusFilter = $filters['status'];
$searchQuery = $filters['q'];

$groupCounts = [];
foreach ($groups as $key => $label) {
    $groupCounts[$key] = 0;
}
$visibleCount = 0;
$hiddenCount = 0;
foreach ($items as $item) {
    $g = (string) ($item['group'] ?? '');
    if (isset($groupCounts[$g])) {
        $groupCounts[$g]++;
    }
    if (!empty($item['visible'])) {
        $visibleCount++;
    } else {
        $hiddenCount++;
    }
}

$filteredItems = array_values(array_filter($items, static function (array $item) use ($groupFilter, $statusFilter, $searchQuery): bool {
    return catalogItemMatchesFilter($item, $groupFilter, $statusFilter, $searchQuery);
}));
$priceItems = array_values(array_filter($items, static function (array $item) use ($groupFilter): bool {
    return $groupFilter === '' || ($item['group'] ?? '') === $groupFilter;
}));

$byId = array_column($items, null, 'id');
$editId = is_string($_GET['edit'] ?? null) ? $_GET['edit'] : null;
$groupKeys = array_keys($groups);
$defaultGroup = $groupFilter !== '' ? $groupFilter : (isset($groups['panels']) ? 'panels' : ($groupKeys[0] ?? ''));
$edit = $editId === 'new'
    ? [
        'id' => '', 'name' => '', 'model' => '', 'price' => '', 'group' => $defaultGroup,
        'description' => '', 'purpose' => '', 'specs' => '', 'image' => '', 'gallery' => [], 'visible' => true,
    ]
    : ($editId !== null ? ($byId[$editId] ?? null) : null);

if ($error !== '' && $edit !== null && ($_POST['action'] ?? '') === 'save') {
    foreach (['name', 'model', 'price', 'group', 'description', 'purpose', 'specs'] as $field) {
        if (is_string($_POST[$field] ?? null)) {
            $edit[$field] = $_POST[$field];
        }
    }
    $edit['visible'] = isset($_POST['visible']);
}

$notices = [
    'cat_added' => 'Категория добавлена.',
    'cat_renamed' => 'Название категории обновлено.',
    'cat_moved' => 'Порядок категорий обновлён.',
    'cat_deleted' => 'Категория удалена.',
    'shown' => 'Товар опубликован на сайте.',
    'hidden' => 'Товар скрыт с сайта.',
    'price_saved' => 'Цена обновлена.',
    'prices_saved' => 'Цены сохранены.',
    'prices_unchanged' => 'Изменений в ценах не было.',
    'moved' => 'Порядок товаров обновлён.',
    'duplicated' => 'Создана копия товара (пока скрыта на сайте). Отредактируйте её и включите показ.',
    'deleted' => 'Товар удалён.',
];
$noticeKey = is_string($_GET['notice'] ?? null) ? $_GET['notice'] : '';
$noticeText = ($error === '' && isset($notices[$noticeKey])) ? $notices[$noticeKey] : '';
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Каталог · ДЭМ</title>
  <link rel="stylesheet" href="/admindem/admin.css?v=7">
  <script src="/admindem/admin.js?v=2" defer></script>
</head>
<body>
<main class="<?= $signedIn ? '' : 'login' ?>">
  <header>
    <div><span class="brand">ДЭМ</span><h1>Управление каталогом</h1></div>
    <?php if ($signedIn && !$localNoAuth): ?>
      <form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <button class="secondary" name="action" value="logout">Выйти</button></form>
    <?php elseif ($localNoAuth): ?>
      <span class="visibility">Локальный режим (без пароля)</span>
    <?php endif; ?>
  </header>

  <?php if ($error !== ''): ?><p class="notice error" role="alert"><?= h($error) ?></p><?php endif; ?>

  <?php if (!$signedIn): ?>
    <form method="post" class="panel">
      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
      <label>Пароль<input name="password" type="password" autocomplete="current-password" maxlength="72" required></label>
      <button name="action" value="login">Войти</button>
    </form>
  <?php else: ?>
    <nav class="toolbar" aria-label="Каталог">
      <a href="/admindem/" <?= !$showCategories && !$showPrices && $edit === null ? 'aria-current="page"' : '' ?>>Все товары (<?= count($items) ?>)</a>
      <a href="/admindem/?prices=1" <?= $showPrices ? 'aria-current="page"' : '' ?>>Массовые цены</a>
      <a href="/admindem/?categories=1" <?= $showCategories ? 'aria-current="page"' : '' ?>>Категории (<?= count($groups) ?>)</a>
      <a href="/#catalog">Открыть витрину</a>
      <a class="button" href="<?= h(adminQueryString(['edit' => 'new', 'group' => $groupFilter])) ?>">+ Добавить товар</a>
    </nav>

    <?php if ($showCategories): ?>
      <section class="panel">
        <h2>Категории витрины</h2>
        <?php if ($noticeText !== ''): ?><p class="notice" role="status"><?= h($noticeText) ?></p>
        <?php elseif (isset($_GET['saved']) && $error === ''): ?><p class="notice" role="status">Категория добавлена.</p><?php endif; ?>
        <p class="hint">Порядок и названия категорий сразу отражаются во вкладках каталога на сайте.</p>
        <ul class="category-list">
          <?php $groupPos = 0; $groupTotal = count($groups); foreach ($groups as $key => $label): ?>
            <?php $countInGroup = $groupCounts[$key] ?? 0; ?>
            <li class="category-row">
              <div class="order-controls">
                <form method="post">
                  <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                  <input type="hidden" name="category_key" value="<?= h($key) ?>">
                  <input type="hidden" name="direction" value="up">
                  <button class="icon-button secondary" name="action" value="move_category" aria-label="Поднять категорию <?= h($label) ?>" <?= $groupPos === 0 ? 'disabled' : '' ?>>↑</button>
                </form>
                <form method="post">
                  <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                  <input type="hidden" name="category_key" value="<?= h($key) ?>">
                  <input type="hidden" name="direction" value="down">
                  <button class="icon-button secondary" name="action" value="move_category" aria-label="Опустить категорию <?= h($label) ?>" <?= $groupPos === $groupTotal - 1 ? 'disabled' : '' ?>>↓</button>
                </form>
              </div>
              <form method="post" class="category-rename-form">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="category_key" value="<?= h($key) ?>">
                <input name="category_name" value="<?= h($label) ?>" maxlength="45" aria-label="Название категории" required>
                <button class="secondary" name="action" value="rename_category">Сохранить</button>
              </form>
              <a class="category-count" href="/admindem/?group=<?= h($key) ?>"><?= h(adminProductCountLabel($countInGroup)) ?></a>
              <a class="button outline compact-link" href="/admindem/?edit=new&amp;group=<?= h($key) ?>">+ Товар</a>
              <?php if ($groupTotal > 1): ?>
                <details class="confirm-box">
                  <summary class="danger-link">Удалить</summary>
                  <form method="post" class="confirm-panel">
                    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                    <input type="hidden" name="category_key" value="<?= h($key) ?>">
                    <?php if ($countInGroup > 0): ?>
                      <label>Перенести товары (<?= $countInGroup ?>) в:
                        <select name="target_group" required>
                          <?php foreach ($groups as $otherKey => $otherLabel): if ($otherKey === $key) continue; ?>
                            <option value="<?= h($otherKey) ?>"><?= h($otherLabel) ?></option>
                          <?php endforeach; ?>
                        </select>
                      </label>
                      <button class="danger" name="action" value="delete_category">Перенести и удалить</button>
                    <?php else: ?>
                      <p>Удалить пустую категорию «<?= h($label) ?>»?</p>
                      <button class="danger" name="action" value="delete_category">Да, удалить</button>
                    <?php endif; ?>
                  </form>
                </details>
              <?php endif; ?>
            </li>
          <?php $groupPos++; endforeach; ?>
        </ul>
      </section>

      <form method="post" class="panel panel-gap">
        <h2>Новая категория</h2>
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <label>Название новой категории<input name="category_name" maxlength="45" placeholder="Например, Зарядные станции" required></label>
        <button name="action" value="add_category">Добавить категорию</button>
      </form>

    <?php elseif ($showPrices): ?>
      <section class="panel">
        <div class="section-head">
          <h2>Массовое обновление цен</h2>
          <a href="/admindem/">← Назад к карточкам</a>
        </div>
        <?php if ($noticeText !== ''): ?><p class="notice" role="status"><?= h($noticeText) ?></p><?php endif; ?>
        <nav class="filters" aria-label="Фильтр категорий для цен">
          <a href="/admindem/?prices=1" <?= $groupFilter === '' ? 'aria-current="page"' : '' ?>>Все (<?= count($items) ?>)</a>
          <?php foreach ($groups as $key => $label): ?>
            <a href="/admindem/?prices=1&amp;group=<?= h($key) ?>" <?= $groupFilter === $key ? 'aria-current="page"' : '' ?>><?= h($label) ?> (<?= $groupCounts[$key] ?? 0 ?>)</a>
          <?php endforeach; ?>
        </nav>
        <?php if ($priceItems === []): ?>
          <p>В этой категории пока нет товаров.</p>
        <?php else: ?>
          <form method="post" class="bulk-prices-form">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="revision" value="<?= h($revision) ?>">
            <input type="hidden" name="return_group" value="<?= h($groupFilter) ?>">
            <ul class="bulk-price-list">
              <?php foreach ($priceItems as $item): ?>
                <li class="bulk-price-row">
                  <img class="bulk-thumb" src="/<?= h($item['image'] !== '' ? $item['image'] : 'assets/logo-mark.svg') ?>" alt="" loading="lazy">
                  <div class="bulk-info">
                    <strong><?= h($item['name']) ?></strong>
                    <small><?= h($groups[$item['group']] ?? 'Оборудование') ?><?= $item['model'] !== '' ? ' · ' . h($item['model']) : '' ?></small>
                  </div>
                  <span class="visibility <?= !empty($item['visible']) ? '' : 'hidden-product' ?>"><?= !empty($item['visible']) ? 'На сайте' : 'Скрыт' ?></span>
                  <input class="bulk-price-input" name="prices[<?= h($item['id']) ?>]" value="<?= h($item['price']) ?>" maxlength="50" aria-label="Цена для <?= h($item['name']) ?>" required>
                </li>
              <?php endforeach; ?>
            </ul>
            <div class="form-actions">
              <button name="action" value="bulk_prices">Сохранить все цены</button>
            </div>
          </form>
        <?php endif; ?>
      </section>

    <?php elseif ($edit !== null): ?>
      <form method="post" enctype="multipart/form-data" class="panel">
        <div class="section-head">
          <h2><?= $edit['id'] === '' ? 'Новый товар' : 'Редактировать товар' ?></h2>
          <a href="<?= h(adminQueryString(['group' => $edit['group']])) ?>">← К категории «<?= h($groups[$edit['group']] ?? 'Все товары') ?>»</a>
        </div>
        <?php if ($noticeText !== ''): ?><p class="notice" role="status"><?= h($noticeText) ?></p>
        <?php elseif (isset($_GET['saved']) && $error === ''): ?>
          <p class="notice <?= empty($edit['visible']) ? 'notice-warn' : '' ?>" role="status">
            <?= empty($edit['visible'])
              ? 'Изменения сохранены, но товар сейчас скрыт — отметьте «Показывать на сайте», чтобы он появился на витрине.'
              : 'Изменения сохранены и уже видны на витрине.' ?>
          </p>
        <?php endif; ?>
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="revision" value="<?= h($error !== '' && is_string($_POST['revision'] ?? null) ? $_POST['revision'] : $revision) ?>">
        <input type="hidden" name="id" value="<?= h($edit['id']) ?>">

        <fieldset class="form-group">
          <legend>Основное</legend>
          <label>Название<input name="name" maxlength="120" value="<?= h($edit['name']) ?>" required></label>
          <label>Модель или короткая подпись<input name="model" maxlength="160" value="<?= h($edit['model']) ?>" placeholder="Например: 3500 Вт / 5120 Вт·ч · LiFePO₄"></label>
          <div class="grid">
            <label>Цена<input name="price" maxlength="50" value="<?= h($edit['price']) ?>" placeholder="180 000 ₽ или По запросу" required></label>
            <label>Категория<select name="group"><?php foreach ($groups as $key => $label): ?>
              <option value="<?= h($key) ?>" <?= $edit['group'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?></select></label>
          </div>
          <label class="checkbox"><input type="checkbox" name="visible" <?= !empty($edit['visible']) ? 'checked' : '' ?>> Показывать на сайте</label>
        </fieldset>

        <fieldset class="form-group">
          <legend>Шаблон карточки (3 компактных блока)</legend>
          <label>1. Вступление
            <small>1–2 коротких предложения: что это за устройство и главная польза (до 800 символов).</small>
            <textarea name="description" rows="3" maxlength="800" placeholder="Мощная портативная станция LiFePO₄ для резервного питания дома или дачи без бензина и выхлопа."><?= h($edit['description']) ?></textarea>
          </label>
          <label>2. Для чего подходит
            <small>3–5 коротких пунктов — по одному пункту на строку (сценарии, время работы или выработка).</small>
            <textarea name="purpose" rows="5" maxlength="1500" placeholder="До 16 часов одновременно: холодильник + ТВ + свет + Wi-Fi&#10;Холодильник — до 43 ч, микроволновка — до 3,5 ч&#10;Зарядка от сети 220 В и от солнечных панелей"><?= h($edit['purpose']) ?></textarea>
          </label>
          <label>3. Технические детали
            <small>5–7 главных характеристик в формате «Параметр | Значение» (по одной на строку).</small>
            <textarea name="specs" rows="6" maxlength="1500" placeholder="Мощность | 3500 Вт&#10;Ёмкость | 5120 Вт·ч (LiFePO₄)&#10;Выходы | 4× 220 В, USB-C 65 Вт&#10;Вес | 45 кг"><?= h($edit['specs']) ?></textarea>
          </label>
        </fieldset>

        <fieldset class="form-group">
          <legend>Фото и галерея</legend>
          <?php if ($edit['image'] !== ''): ?>
            <div class="photo-current" id="currentMainPhotoBox">
              <img class="preview" src="/<?= h($edit['image']) ?>" alt="Главное фото товара">
              <div class="photo-current-meta">
                <strong>Текущее главное фото</strong>
                <label class="checkbox"><input type="checkbox" name="remove_photo" id="removeMainPhoto"> Удалить главное фото</label>
              </div>
            </div>
          <?php endif; ?>

          <div class="upload-section">
            <span class="upload-title">Главное фото <small>показывается в карточке каталога (встроенная обрезка 1:1)</small></span>
            <label class="dropzone" id="mainPhotoZone">
              <input class="dropzone-input" type="file" name="photo" id="mainPhotoInput" accept="image/jpeg,image/png,image/webp">
              <span class="dropzone-cta">Нажмите, чтобы выбрать фото, или перетащите файл сюда</span>
              <span class="dropzone-sub">JPG, PNG или WebP · до 5 МБ · неквадратные фото (16:9, 9:16) сразу откроются в рамке 1:1</span>
            </label>
            <p class="upload-error" id="mainPhotoError" role="alert" hidden></p>
            <div class="upload-preview-single" id="mainPhotoPreview" hidden></div>
          </div>

          <?php if (!empty($edit['gallery'])): ?>
            <div class="gallery-manager">
              <span class="gallery-label">Уже загруженные фото в галерее (отметьте лишние для удаления):</span>
              <div class="gallery-grid">
                <?php foreach ($edit['gallery'] as $galleryUrl): ?>
                  <label class="gallery-item">
                    <img src="/<?= h($galleryUrl) ?>" alt="Дополнительное фото" loading="lazy">
                    <span><input type="checkbox" name="remove_gallery[]" value="<?= h($galleryUrl) ?>"> Удалить</span>
                  </label>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>

          <div class="upload-section">
            <span class="upload-title">Дополнительные фото в галерею <small>листаются в окне «Подробнее»</small></span>
            <label class="dropzone" id="galleryDropZone" data-max="12">
              <input class="dropzone-input" type="file" name="gallery_photos[]" id="galleryPhotoInput" accept="image/jpeg,image/png,image/webp" multiple>
              <span class="dropzone-cta">+ Добавить фото (перетащите мышкой или выберите файлы)</span>
              <span class="dropzone-sub">Можно добавлять по одному из разных папок или пачкой — новые не стирают уже выбранные</span>
            </label>
            <p class="upload-status" id="galleryPendingStatus">Можно добавить до 12 фото (JPG, PNG или WebP, до 5 МБ каждое)</p>
            <p class="upload-error" id="galleryUploadError" role="alert" hidden></p>
            <div class="upload-grid" id="galleryPendingList" hidden></div>
          </div>
        </fieldset>

        <div class="form-actions">
          <button name="action" value="save">Сохранить товар</button>
          <a class="button outline" href="/admindem/">Отмена</a>
        </div>
      </form>

      <?php if ($edit['id'] !== ''): ?>
        <div class="panel panel-gap danger-zone">
          <form method="post">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="id" value="<?= h($edit['id']) ?>">
            <button class="secondary" name="action" value="duplicate">Создать копию товара</button>
          </form>
          <details class="confirm-box">
            <summary class="danger-link">Удалить товар</summary>
            <form method="post" class="confirm-panel">
              <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
              <input type="hidden" name="id" value="<?= h($edit['id']) ?>">
              <input type="hidden" name="revision" value="<?= h($revision) ?>">
              <p>Удалить «<?= h($edit['name']) ?>» без возможности восстановления?</p>
              <button class="danger" name="action" value="delete">Да, удалить навсегда</button>
            </form>
          </details>
        </div>
      <?php endif; ?>

    <?php else: ?>
      <?php if ($noticeText !== ''): ?><p class="notice" role="status"><?= h($noticeText) ?></p><?php endif; ?>

      <div class="controls-bar">
        <form method="get" action="/admindem/" class="search-form" role="search">
          <?php if ($groupFilter !== ''): ?><input type="hidden" name="group" value="<?= h($groupFilter) ?>"><?php endif; ?>
          <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= h($statusFilter) ?>"><?php endif; ?>
          <input type="search" name="q" value="<?= h($searchQuery) ?>" maxlength="80" placeholder="Поиск по названию, модели, цене…">
          <button type="submit" class="secondary">Найти</button>
          <?php if ($groupFilter !== '' || $statusFilter !== '' || $searchQuery !== ''): ?>
            <a class="reset-link" href="/admindem/">Сбросить</a>
          <?php endif; ?>
        </form>

        <nav class="filters status-filters" aria-label="Фильтр по видимости">
          <a href="<?= h(adminQueryString(['group' => $groupFilter, 'q' => $searchQuery])) ?>" <?= $statusFilter === '' ? 'aria-current="page"' : '' ?>>Все (<?= count($items) ?>)</a>
          <a href="<?= h(adminQueryString(['group' => $groupFilter, 'status' => 'visible', 'q' => $searchQuery])) ?>" <?= $statusFilter === 'visible' ? 'aria-current="page"' : '' ?>>На сайте (<?= $visibleCount ?>)</a>
          <a href="<?= h(adminQueryString(['group' => $groupFilter, 'status' => 'hidden', 'q' => $searchQuery])) ?>" <?= $statusFilter === 'hidden' ? 'aria-current="page"' : '' ?>>Скрытые (<?= $hiddenCount ?>)</a>
        </nav>
      </div>

      <nav class="filters" aria-label="Фильтр по категориям">
        <a href="<?= h(adminQueryString(['status' => $statusFilter, 'q' => $searchQuery])) ?>" <?= $groupFilter === '' ? 'aria-current="page"' : '' ?>>Все категории (<?= count($items) ?>)</a>
        <?php foreach ($groups as $key => $label): ?>
          <a href="<?= h(adminQueryString(['group' => $key, 'status' => $statusFilter, 'q' => $searchQuery])) ?>" <?= $groupFilter === $key ? 'aria-current="page"' : '' ?>><?= h($label) ?> (<?= $groupCounts[$key] ?? 0 ?>)</a>
        <?php endforeach; ?>
      </nav>

      <?php if ($filteredItems === []): ?>
        <div class="empty-state">
          <p>По выбранным условиям товаров не найдено.</p>
          <?php if ($groupFilter !== ''): ?>
            <a class="button" href="/admindem/?edit=new&amp;group=<?= h($groupFilter) ?>">+ Добавить товар в «<?= h($groups[$groupFilter]) ?>»</a>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <ul class="items">
          <?php $itemTotal = count($filteredItems); foreach ($filteredItems as $pos => $item): ?>
            <?php
              $blocksCount = adminTemplateBlocksCount($item);
              $photoTotal = ($item['image'] !== '' ? 1 : 0) + count($item['gallery']);
            ?>
            <li class="catalog-card <?= !empty($item['visible']) ? '' : 'catalog-card--hidden' ?>">
              <a class="card-photo" href="/admindem/?edit=<?= h($item['id']) ?>" aria-label="<?= h('Изменить ' . $item['name']) ?>">
                <img src="/<?= h($item['image'] !== '' ? $item['image'] : 'assets/logo-mark.svg') ?>" alt="" loading="lazy">
                <?php if ($photoTotal > 1): ?><span class="photo-badge"><?= $photoTotal ?> фото</span><?php endif; ?>
              </a>
              <div class="card-content">
                <div class="card-top-meta">
                  <span class="card-category"><?= h($groups[$item['group']] ?? 'Оборудование') ?></span>
                  <div class="card-badges">
                    <span class="tpl-badge <?= $blocksCount === 3 ? 'tpl-badge--full' : '' ?>"><?= $blocksCount ?>/3 блока</span>
                    <span class="visibility <?= !empty($item['visible']) ? '' : 'hidden-product' ?>"><?= !empty($item['visible']) ? 'На сайте' : 'Скрыт' ?></span>
                  </div>
                </div>
                <h2><?= h($item['name']) ?></h2>
                <?php if ($item['model'] !== ''): ?><p><?= h($item['model']) ?></p><?php endif; ?>

                <form method="post" class="quick-price-form">
                  <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                  <input type="hidden" name="id" value="<?= h($item['id']) ?>">
                  <input type="hidden" name="return_group" value="<?= h($groupFilter) ?>">
                  <input type="hidden" name="return_status" value="<?= h($statusFilter) ?>">
                  <input type="hidden" name="return_q" value="<?= h($searchQuery) ?>">
                  <input name="price" value="<?= h($item['price']) ?>" maxlength="50" aria-label="Цена <?= h($item['name']) ?>" required>
                  <button class="secondary compact-btn" name="action" value="quick_price" title="Сохранить цену">✓</button>
                </form>

                <div class="card-quick-row">
                  <div class="order-controls">
                    <form method="post">
                      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                      <input type="hidden" name="id" value="<?= h($item['id']) ?>">
                      <input type="hidden" name="direction" value="up">
                      <input type="hidden" name="return_group" value="<?= h($groupFilter) ?>">
                      <input type="hidden" name="return_status" value="<?= h($statusFilter) ?>">
                      <input type="hidden" name="return_q" value="<?= h($searchQuery) ?>">
                      <button class="icon-button secondary" name="action" value="move_item" aria-label="Переместить выше" <?= $pos === 0 ? 'disabled' : '' ?>>↑</button>
                    </form>
                    <form method="post">
                      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                      <input type="hidden" name="id" value="<?= h($item['id']) ?>">
                      <input type="hidden" name="direction" value="down">
                      <input type="hidden" name="return_group" value="<?= h($groupFilter) ?>">
                      <input type="hidden" name="return_status" value="<?= h($statusFilter) ?>">
                      <input type="hidden" name="return_q" value="<?= h($searchQuery) ?>">
                      <button class="icon-button secondary" name="action" value="move_item" aria-label="Переместить ниже" <?= $pos === $itemTotal - 1 ? 'disabled' : '' ?>>↓</button>
                    </form>
                  </div>
                  <form method="post">
                    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                    <input type="hidden" name="id" value="<?= h($item['id']) ?>">
                    <input type="hidden" name="return_group" value="<?= h($groupFilter) ?>">
                    <input type="hidden" name="return_status" value="<?= h($statusFilter) ?>">
                    <input type="hidden" name="return_q" value="<?= h($searchQuery) ?>">
                    <button class="secondary compact-btn" name="action" value="toggle_visible"><?= !empty($item['visible']) ? 'Скрыть' : 'Показать' ?></button>
                  </form>
                  <form method="post">
                    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                    <input type="hidden" name="id" value="<?= h($item['id']) ?>">
                    <button class="secondary compact-btn" name="action" value="duplicate">Копия</button>
                  </form>
                </div>

                <div class="card-footer-actions">
                  <a class="button outline" href="/admindem/?edit=<?= h($item['id']) ?>">Редактировать</a>
                  <details class="confirm-box">
                    <summary class="danger-link">Удалить</summary>
                    <form method="post" class="confirm-panel">
                      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                      <input type="hidden" name="id" value="<?= h($item['id']) ?>">
                      <input type="hidden" name="revision" value="<?= h($revision) ?>">
                      <input type="hidden" name="return_group" value="<?= h($groupFilter) ?>">
                      <input type="hidden" name="return_status" value="<?= h($statusFilter) ?>">
                      <input type="hidden" name="return_q" value="<?= h($searchQuery) ?>">
                      <p>Удалить «<?= h($item['name']) ?>»?</p>
                      <button class="danger" name="action" value="delete">Да, удалить</button>
                    </form>
                  </details>
                </div>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    <?php endif; ?>
  <?php endif; ?>
</main>
</body>
</html>
