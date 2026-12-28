<?php
declare(strict_types=1);

function catalogDirectory(): string
{
    if (PHP_SAPI === 'cli-server') {
        $override = getenv('SUNDEM_PRIVATE_DIR');
        if (is_string($override) && $override !== '') {
            return rtrim($override, "/\\");
        }
    }
    return dirname(__DIR__, 2) . '/private';
}

function catalogDefaultGroups(): array
{
    return [
        'panels' => 'Солнечные панели',
        'pecron' => 'Зарядные станции',
        'inverters' => 'Инверторы',
        'batteries' => 'Аккумуляторы',
    ];
}

function catalogNormalizeGallery($rawGallery): array
{
    if (!is_array($rawGallery)) {
        return [];
    }
    $clean = [];
    foreach ($rawGallery as $path) {
        if (is_string($path) && trim($path) !== '' && !in_array($path, $clean, true)) {
            $clean[] = trim($path);
        }
    }
    return array_slice($clean, 0, 12);
}

function catalogNormalizeItem(array $item): array
{
    return [
        'id' => (string) ($item['id'] ?? ''),
        'name' => (string) ($item['name'] ?? ''),
        'model' => (string) ($item['model'] ?? ''),
        'price' => (string) ($item['price'] ?? ''),
        'group' => (string) ($item['group'] ?? ''),
        'image' => (string) ($item['image'] ?? ''),
        'gallery' => catalogNormalizeGallery($item['gallery'] ?? []),
        'description' => (string) ($item['description'] ?? ''),
        'purpose' => (string) ($item['purpose'] ?? ''),
        'specs' => (string) ($item['specs'] ?? ''),
        'visible' => !empty($item['visible']),
    ];
}

function catalogWithLock(callable $callback)
{
    $directory = catalogDirectory();
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Хранилище каталога недоступно.');
    }
    $lock = fopen($directory . '/catalog.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Не удалось открыть каталог для записи.');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Не удалось заблокировать каталог для записи.');
        }
        return $callback();
    } finally {
        fclose($lock);
    }
}

function catalogRead(): array
{
    $path = catalogDirectory() . '/catalog.json';
    $raw = file_get_contents(is_file($path) ? $path : __DIR__ . '/catalog-default.json');
    $items = $raw === false ? null : json_decode($raw, true);
    if (!is_array($items)) {
        throw new RuntimeException('Каталог недоступен.');
    }
    return array_values(array_map('catalogNormalizeItem', array_filter($items, 'is_array')));
}

function catalogRevision(array $items): string
{
    return hash('sha256', (string) json_encode($items));
}

function catalogGroups(): array
{
    $defaults = catalogDefaultGroups();
    $path = catalogDirectory() . '/catalog-groups.json';
    if (!is_file($path)) {
        return $defaults;
    }
    $raw = file_get_contents($path);
    $decoded = $raw === false ? null : json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Категории недоступны.');
    }
    if (isset($decoded['groups']) && is_array($decoded['groups'])) {
        $groups = [];
        foreach ($decoded['groups'] as $key => $label) {
            if (is_string($key) && $key !== '' && is_string($label) && trim($label) !== '') {
                $groups[$key] = trim($label);
            }
        }
        if ($groups !== []) {
            return $groups;
        }
        throw new RuntimeException('Категории недоступны.');
    }
    return $defaults + $decoded;
}

function catalogWrite(string $filename, array $data): void
{
    $directory = catalogDirectory();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    $temporary = $directory . '/catalog-' . bin2hex(random_bytes(12)) . '.tmp';
    try {
        if ($json === false || file_put_contents($temporary, $json) !== strlen($json)
            || !rename($temporary, $directory . '/' . $filename)) {
            throw new RuntimeException('Не удалось сохранить изменения.');
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}

function catalogWriteGroups(array $groups): void
{
    catalogWrite('catalog-groups.json', ['groups' => $groups]);
}

function catalogUploadedImageFile(string $image): ?string
{
    if (preg_match('/\Aapi\/catalog\.php\?image=([a-f0-9]{32}\.(?:jpg|png|webp))\z/', $image, $match)) {
        return $match[1];
    }
    return null;
}

function catalogCollectItemImages(array $item): array
{
    $images = [];
    if (is_string($item['image'] ?? null) && $item['image'] !== '') {
        $images[] = $item['image'];
    }
    foreach (catalogNormalizeGallery($item['gallery'] ?? []) as $galleryImage) {
        $images[] = $galleryImage;
    }
    return $images;
}

function catalogCleanupUnusedImages(array $candidates, ?array $catalogItems = null, ?array $kitItems = null, ?array $equipmentItems = null): void
{
    if ($candidates === []) {
        return;
    }
    $inUse = [];
    foreach ($catalogItems ?? catalogRead() as $item) {
        foreach (catalogCollectItemImages($item) as $usedImage) {
            $inUse[$usedImage] = true;
        }
    }
    foreach ($kitItems ?? kitRead() as $kit) {
        if (is_string($kit['image'] ?? null) && $kit['image'] !== '') {
            $inUse[$kit['image']] = true;
        }
    }
    foreach ($equipmentItems ?? equipmentRead() as $eq) {
        if (is_string($eq['image'] ?? null) && $eq['image'] !== '') {
            $inUse[$eq['image']] = true;
        }
    }
    foreach (array_unique($candidates) as $image) {
        if (!is_string($image) || $image === '' || isset($inUse[$image])) {
            continue;
        }
        $file = catalogUploadedImageFile($image);
        if ($file === null) {
            continue;
        }
        $path = catalogDirectory() . '/catalog-images/' . $file;
        if (is_file($path)) {
            @unlink($path);
        }
    }
}

function catalogItemMatchesFilter(array $item, string $groupFilter, string $statusFilter, string $searchQuery): bool
{
    if ($groupFilter !== '' && ($item['group'] ?? '') !== $groupFilter) {
        return false;
    }
    if ($statusFilter === 'visible' && empty($item['visible'])) {
        return false;
    }
    if ($statusFilter === 'hidden' && !empty($item['visible'])) {
        return false;
    }
    if ($searchQuery !== '') {
        $needle = mb_strtolower($searchQuery, 'UTF-8');
        $haystack = mb_strtolower(
            ($item['name'] ?? '') . ' ' . ($item['model'] ?? '') . ' ' . ($item['price'] ?? '') . ' '
            . ($item['description'] ?? '') . ' ' . ($item['purpose'] ?? '') . ' ' . ($item['specs'] ?? ''),
            'UTF-8'
        );
        if (mb_strpos($haystack, $needle, 0, 'UTF-8') === false) {
            return false;
        }
    }
    return true;
}

function catalogAddGroup(string $name): string
{
    return catalogWithLock(static function () use ($name): string {
        $groups = catalogGroups();
        foreach ($groups as $label) {
            if (mb_strtolower($label, 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                throw new RuntimeException('Категория с таким названием уже есть.');
            }
        }
        $key = 'category-' . bin2hex(random_bytes(8));
        $groups[$key] = $name;
        catalogWriteGroups($groups);
        return $key;
    });
}

function catalogRenameGroup(string $key, string $name): void
{
    catalogWithLock(static function () use ($key, $name): void {
        $groups = catalogGroups();
        if (!isset($groups[$key])) {
            throw new RuntimeException('Категория не найдена.');
        }
        foreach ($groups as $existingKey => $label) {
            if ($existingKey !== $key && mb_strtolower($label, 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                throw new RuntimeException('Категория с таким названием уже есть.');
            }
        }
        $groups[$key] = $name;
        catalogWriteGroups($groups);
    });
}

function catalogMoveGroup(string $key, string $direction): void
{
    catalogWithLock(static function () use ($key, $direction): void {
        $groups = catalogGroups();
        $keys = array_keys($groups);
        $index = array_search($key, $keys, true);
        if ($index === false) {
            throw new RuntimeException('Категория не найдена.');
        }
        $target = $direction === 'up' ? $index - 1 : $index + 1;
        if ($target < 0 || $target >= count($keys)) {
            return;
        }
        $tmp = $keys[$index];
        $keys[$index] = $keys[$target];
        $keys[$target] = $tmp;
        $reordered = [];
        foreach ($keys as $k) {
            $reordered[$k] = $groups[$k];
        }
        catalogWriteGroups($reordered);
    });
}

function catalogDeleteGroup(string $key, string $targetGroup = ''): int
{
    return catalogWithLock(static function () use ($key, $targetGroup): int {
        $groups = catalogGroups();
        if (!isset($groups[$key])) {
            throw new RuntimeException('Категория не найдена.');
        }
        if (count($groups) <= 1) {
            throw new RuntimeException('Нельзя удалить последнюю категорию.');
        }
        $items = catalogRead();
        $moved = 0;
        foreach ($items as $item) {
            if (($item['group'] ?? '') === $key) {
                $moved++;
            }
        }
        if ($moved > 0) {
            if ($targetGroup === '' || $targetGroup === $key || !isset($groups[$targetGroup])) {
                throw new RuntimeException('Выберите категорию для переноса товаров.');
            }
            foreach ($items as $index => $item) {
                if (($item['group'] ?? '') === $key) {
                    $items[$index]['group'] = $targetGroup;
                }
            }
            catalogWrite('catalog.json', $items);
        }
        unset($groups[$key]);
        catalogWriteGroups($groups);
        return $moved;
    });
}

function catalogSave(array $item, string $revision): void
{
    $normalized = catalogNormalizeItem($item);
    catalogWithLock(static function () use ($normalized, $revision): void {
        $items = catalogRead();
        if (!hash_equals(catalogRevision($items), $revision)) {
            throw new RuntimeException('Каталог уже обновили. Откройте карточку заново.');
        }
        $found = false;
        $oldImages = [];
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $normalized['id']) {
                $oldImages = catalogCollectItemImages($existing);
                $items[$index] = $normalized;
                $found = true;
                break;
            }
        }
        if (!$found) {
            $items[] = $normalized;
        }
        catalogWrite('catalog.json', $items);
        if ($oldImages !== []) {
            $removed = array_diff($oldImages, catalogCollectItemImages($normalized));
            if ($removed !== []) {
                catalogCleanupUnusedImages($removed, $items);
            }
        }
    });
}

function catalogDelete(string $id, string $revision): void
{
    catalogWithLock(static function () use ($id, $revision): void {
        $items = catalogRead();
        if ($revision !== '' && !hash_equals(catalogRevision($items), $revision)) {
            throw new RuntimeException('Каталог уже обновили. Обновите страницу и повторите удаление.');
        }
        $removedImages = [];
        $next = [];
        $found = false;
        foreach ($items as $existing) {
            if ($existing['id'] === $id) {
                $found = true;
                $removedImages = catalogCollectItemImages($existing);
                continue;
            }
            $next[] = $existing;
        }
        if (!$found) {
            throw new RuntimeException('Товар не найден.');
        }
        catalogWrite('catalog.json', $next);
        if ($removedImages !== []) {
            catalogCleanupUnusedImages($removedImages, $next);
        }
    });
}

function catalogDuplicate(string $id): string
{
    return catalogWithLock(static function () use ($id): string {
        $items = catalogRead();
        $sourceIndex = null;
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $id) {
                $sourceIndex = $index;
                break;
            }
        }
        if ($sourceIndex === null) {
            throw new RuntimeException('Товар не найден.');
        }
        $copy = $items[$sourceIndex];
        $newId = bin2hex(random_bytes(16));
        $suffix = ' (копия)';
        $baseName = trim((string) ($copy['name'] ?? 'Товар'));
        if (mb_strlen($baseName . $suffix, 'UTF-8') > 120) {
            $baseName = rtrim(mb_substr($baseName, 0, 120 - mb_strlen($suffix, 'UTF-8'), 'UTF-8'));
        }
        $copy['id'] = $newId;
        $copy['name'] = $baseName . $suffix;
        $copy['visible'] = false;
        array_splice($items, $sourceIndex + 1, 0, [$copy]);
        catalogWrite('catalog.json', $items);
        return $newId;
    });
}

function catalogToggleVisible(string $id): bool
{
    return catalogWithLock(static function () use ($id): bool {
        $items = catalogRead();
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $id) {
                $visible = empty($existing['visible']);
                $items[$index]['visible'] = $visible;
                catalogWrite('catalog.json', $items);
                return $visible;
            }
        }
        throw new RuntimeException('Товар не найден.');
    });
}

function catalogUpdatePrice(string $id, string $price): void
{
    catalogWithLock(static function () use ($id, $price): void {
        $items = catalogRead();
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $id) {
                $items[$index]['price'] = $price;
                catalogWrite('catalog.json', $items);
                return;
            }
        }
        throw new RuntimeException('Товар не найден.');
    });
}

function catalogBulkUpdatePrices(array $pricesById, string $revision): int
{
    return catalogWithLock(static function () use ($pricesById, $revision): int {
        $items = catalogRead();
        if (!hash_equals(catalogRevision($items), $revision)) {
            throw new RuntimeException('Каталог уже обновили. Обновите страницу перед сохранением цен.');
        }
        $changed = 0;
        foreach ($items as $index => $existing) {
            $id = (string) ($existing['id'] ?? '');
            if (!isset($pricesById[$id])) {
                continue;
            }
            $newPrice = $pricesById[$id];
            if ($newPrice !== ($existing['price'] ?? '')) {
                $items[$index]['price'] = $newPrice;
                $changed++;
            }
        }
        if ($changed > 0) {
            catalogWrite('catalog.json', $items);
        }
        return $changed;
    });
}

function catalogMoveItem(
    string $id,
    string $direction,
    string $groupFilter = '',
    string $statusFilter = '',
    string $searchQuery = ''
): void {
    catalogWithLock(static function () use ($id, $direction, $groupFilter, $statusFilter, $searchQuery): void {
        $items = catalogRead();
        $matchingIndices = [];
        foreach ($items as $index => $item) {
            if (catalogItemMatchesFilter($item, $groupFilter, $statusFilter, $searchQuery)) {
                $matchingIndices[] = $index;
            }
        }
        $pos = null;
        foreach ($matchingIndices as $matchPos => $masterIndex) {
            if (($items[$masterIndex]['id'] ?? '') === $id) {
                $pos = $matchPos;
                break;
            }
        }
        if ($pos === null) {
            throw new RuntimeException('Товар не найден.');
        }
        $targetPos = $direction === 'up' ? $pos - 1 : $pos + 1;
        if ($targetPos < 0 || $targetPos >= count($matchingIndices)) {
            return;
        }
        $fromIndex = $matchingIndices[$pos];
        $toIndex = $matchingIndices[$targetPos];
        $tmp = $items[$fromIndex];
        $items[$fromIndex] = $items[$toIndex];
        $items[$toIndex] = $tmp;
        catalogWrite('catalog.json', $items);
    });
}

function kitDefaultItems(): array
{
    return [
        [
            'id' => 'kit_1',
            'label' => 'Комплект / 01',
            'badge' => 'Под ключ',
            'highlight' => false,
            'power' => '6',
            'unit' => 'кВт',
            'name' => 'Автономный',
            'features' => 'Deye 6 кВт · 8 панелей Jinko 640W · АКБ Dyness 100 А·ч · защита и монтаж',
            'note' => '',
            'phase' => '1 фаза',
            'image' => 'assets/img/kit_1.png',
            'image_note' => 'Панели + инвертор + аккумулятор',
            'lead_title' => 'Заказ: Комплект №1 (6 кВт)',
            'visible' => true,
        ],
        [
            'id' => 'kit_2',
            'label' => 'Комплект / 02',
            'badge' => 'Хит продаж',
            'highlight' => true,
            'power' => '8',
            'unit' => 'кВт',
            'name' => 'Оптимальный',
            'features' => 'Deye 8 кВт · 16 панелей Jinko 640W · АКБ Dyness 314 А·ч · крепёж и Wi-Fi',
            'note' => 'Экономия до 180 000 ₽ / год',
            'phase' => '1 фаза',
            'image' => 'assets/img/kit_2.png',
            'image_note' => 'Панели + инвертор + аккумулятор',
            'lead_title' => 'Заказ: Комплект №2 (8 кВт)',
            'visible' => true,
        ],
        [
            'id' => 'kit_3',
            'label' => 'Комплект / 03',
            'badge' => 'Под ключ',
            'highlight' => false,
            'power' => '15',
            'unit' => 'кВт',
            'name' => 'Премиум 3 фазы',
            'features' => 'Deye 15 кВт · 24 панели Jinko 640W · блок Dyness 314 А·ч · трёхфазная защита',
            'note' => '',
            'phase' => '3 фазы',
            'image' => 'assets/img/kit_3.png',
            'image_note' => 'Панели + инвертор + аккумулятор',
            'lead_title' => 'Заказ: Комплект №3 (15 кВт)',
            'visible' => true,
        ],
    ];
}

function kitNormalizeItem(array $item): array
{
    return [
        'id' => (string) ($item['id'] ?? ''),
        'label' => (string) ($item['label'] ?? ''),
        'badge' => (string) ($item['badge'] ?? ''),
        'highlight' => !empty($item['highlight']),
        'power' => (string) ($item['power'] ?? ''),
        'unit' => (string) ($item['unit'] ?? 'кВт'),
        'name' => (string) ($item['name'] ?? ''),
        'features' => (string) ($item['features'] ?? ''),
        'note' => (string) ($item['note'] ?? ''),
        'phase' => (string) ($item['phase'] ?? ''),
        'image' => (string) ($item['image'] ?? ''),
        'image_note' => (string) ($item['image_note'] ?? ''),
        'lead_title' => (string) ($item['lead_title'] ?? ''),
        'visible' => !empty($item['visible']),
    ];
}

function kitRead(): array
{
    $path = catalogDirectory() . '/kits.json';
    if (!is_file($path)) {
        return array_values(array_map('kitNormalizeItem', kitDefaultItems()));
    }
    $raw = file_get_contents($path);
    $items = $raw === false ? null : json_decode($raw, true);
    if (!is_array($items)) {
        throw new RuntimeException('Комплекты недоступны.');
    }
    return array_values(array_map('kitNormalizeItem', array_filter($items, 'is_array')));
}

function kitRevision(array $items): string
{
    return hash('sha256', (string) json_encode($items));
}

function kitSave(array $item, string $revision): void
{
    $normalized = kitNormalizeItem($item);
    catalogWithLock(static function () use ($normalized, $revision): void {
        $items = kitRead();
        if (!hash_equals(kitRevision($items), $revision)) {
            throw new RuntimeException('Комплекты уже обновили. Откройте карточку заново.');
        }
        $found = false;
        $oldImage = '';
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $normalized['id']) {
                $oldImage = (string) ($existing['image'] ?? '');
                $items[$index] = $normalized;
                $found = true;
                break;
            }
        }
        if (!$found) {
            $items[] = $normalized;
        }
        catalogWrite('kits.json', $items);
        if ($oldImage !== '' && $oldImage !== $normalized['image']) {
            catalogCleanupUnusedImages([$oldImage], null, $items, null);
        }
    });
}

function kitDelete(string $id, string $revision): void
{
    catalogWithLock(static function () use ($id, $revision): void {
        $items = kitRead();
        if ($revision !== '' && !hash_equals(kitRevision($items), $revision)) {
            throw new RuntimeException('Комплекты уже обновили. Обновите страницу и повторите удаление.');
        }
        $removedImage = '';
        $next = [];
        $found = false;
        foreach ($items as $existing) {
            if ($existing['id'] === $id) {
                $found = true;
                $removedImage = (string) ($existing['image'] ?? '');
                continue;
            }
            $next[] = $existing;
        }
        if (!$found) {
            throw new RuntimeException('Комплект не найден.');
        }
        catalogWrite('kits.json', $next);
        if ($removedImage !== '') {
            catalogCleanupUnusedImages([$removedImage], null, $next, null);
        }
    });
}

function kitDuplicate(string $id): string
{
    return catalogWithLock(static function () use ($id): string {
        $items = kitRead();
        $sourceIndex = null;
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $id) {
                $sourceIndex = $index;
                break;
            }
        }
        if ($sourceIndex === null) {
            throw new RuntimeException('Комплект не найден.');
        }
        $copy = $items[$sourceIndex];
        $newId = 'kit_' . bin2hex(random_bytes(8));
        $suffix = ' (копия)';
        $baseName = trim((string) ($copy['name'] ?? 'Комплект'));
        if (mb_strlen($baseName . $suffix, 'UTF-8') > 80) {
            $baseName = rtrim(mb_substr($baseName, 0, 80 - mb_strlen($suffix, 'UTF-8'), 'UTF-8'));
        }
        $copy['id'] = $newId;
        $copy['name'] = $baseName . $suffix;
        $copy['highlight'] = false;
        $copy['visible'] = false;
        array_splice($items, $sourceIndex + 1, 0, [$copy]);
        catalogWrite('kits.json', $items);
        return $newId;
    });
}

function kitToggleVisible(string $id): bool
{
    return catalogWithLock(static function () use ($id): bool {
        $items = kitRead();
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $id) {
                $visible = empty($existing['visible']);
                $items[$index]['visible'] = $visible;
                catalogWrite('kits.json', $items);
                return $visible;
            }
        }
        throw new RuntimeException('Комплект не найден.');
    });
}

function kitMoveItem(string $id, string $direction): void
{
    catalogWithLock(static function () use ($id, $direction): void {
        $items = kitRead();
        $pos = null;
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $id) {
                $pos = $index;
                break;
            }
        }
        if ($pos === null) {
            throw new RuntimeException('Комплект не найден.');
        }
        $target = $direction === 'up' ? $pos - 1 : $pos + 1;
        if ($target < 0 || $target >= count($items)) {
            return;
        }
        $tmp = $items[$pos];
        $items[$pos] = $items[$target];
        $items[$target] = $tmp;
        catalogWrite('kits.json', $items);
    });
}

function equipmentDefaultItems(): array
{
    return [
        [
            'id' => 'equip_deye',
            'tag' => 'Инверторные системы · топ-1 в мире',
            'name' => 'Гибридные инверторы Deye',
            'description' => 'Мгновенное переключение 4 мс, сенсорный экран, поддержка генераторов, параллельное подключение до 16 устройств.',
            'chip' => '6 / 8 / 15 кВт · 1 и 3 фазы',
            'image' => 'assets/img/equip_inverter.png',
            'visible' => true,
        ],
        [
            'id' => 'equip_dyness',
            'tag' => 'Накопители энергии',
            'name' => 'Аккумуляторы Dyness',
            'description' => 'Надёжные LiFePO4 элементы с ресурсом свыше 6000 циклов. Высокая термическая безопасность и модульность.',
            'chip' => '100 А·ч / 314 А·ч',
            'image' => 'assets/img/equip_battery.png',
            'visible' => true,
        ],
        [
            'id' => 'equip_jinko',
            'tag' => 'Фотомодули TOPCon',
            'name' => 'Панели Jinko Tiger Neo',
            'description' => 'Монокристаллические N-Type модули с КПД 22,5%. Отличная выработка в жару и при рассеянном свете.',
            'chip' => '640 Вт (TOPCon)',
            'image' => 'assets/img/equip_panels.png',
            'visible' => true,
        ],
    ];
}

function equipmentNormalizeItem(array $item): array
{
    return [
        'id' => (string) ($item['id'] ?? ''),
        'tag' => (string) ($item['tag'] ?? ''),
        'name' => (string) ($item['name'] ?? ''),
        'description' => (string) ($item['description'] ?? ''),
        'chip' => (string) ($item['chip'] ?? ''),
        'image' => (string) ($item['image'] ?? ''),
        'visible' => !empty($item['visible']),
    ];
}

function equipmentRead(): array
{
    $path = catalogDirectory() . '/equipment.json';
    if (!is_file($path)) {
        return array_values(array_map('equipmentNormalizeItem', equipmentDefaultItems()));
    }
    $raw = file_get_contents($path);
    $items = $raw === false ? null : json_decode($raw, true);
    if (!is_array($items)) {
        throw new RuntimeException('Блоки оборудования недоступны.');
    }
    return array_values(array_map('equipmentNormalizeItem', array_filter($items, 'is_array')));
}

function equipmentRevision(array $items): string
{
    return hash('sha256', (string) json_encode($items));
}

function equipmentSave(array $item, string $revision): void
{
    $normalized = equipmentNormalizeItem($item);
    catalogWithLock(static function () use ($normalized, $revision): void {
        $items = equipmentRead();
        if (!hash_equals(equipmentRevision($items), $revision)) {
            throw new RuntimeException('Раздел оборудования уже обновили. Откройте карточку заново.');
        }
        $found = false;
        $oldImage = '';
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $normalized['id']) {
                $oldImage = (string) ($existing['image'] ?? '');
                $items[$index] = $normalized;
                $found = true;
                break;
            }
        }
        if (!$found) {
            $items[] = $normalized;
        }
        catalogWrite('equipment.json', $items);
        if ($oldImage !== '' && $oldImage !== $normalized['image']) {
            catalogCleanupUnusedImages([$oldImage], null, null, $items);
        }
    });
}

function equipmentDelete(string $id, string $revision): void
{
    catalogWithLock(static function () use ($id, $revision): void {
        $items = equipmentRead();
        if ($revision !== '' && !hash_equals(equipmentRevision($items), $revision)) {
            throw new RuntimeException('Раздел оборудования уже обновили. Обновите страницу и повторите удаление.');
        }
        $removedImage = '';
        $next = [];
        $found = false;
        foreach ($items as $existing) {
            if ($existing['id'] === $id) {
                $found = true;
                $removedImage = (string) ($existing['image'] ?? '');
                continue;
            }
            $next[] = $existing;
        }
        if (!$found) {
            throw new RuntimeException('Блок оборудования не найден.');
        }
        catalogWrite('equipment.json', $next);
        if ($removedImage !== '') {
            catalogCleanupUnusedImages([$removedImage], null, null, $next);
        }
    });
}

function equipmentDuplicate(string $id): string
{
    return catalogWithLock(static function () use ($id): string {
        $items = equipmentRead();
        $sourceIndex = null;
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $id) {
                $sourceIndex = $index;
                break;
            }
        }
        if ($sourceIndex === null) {
            throw new RuntimeException('Блок оборудования не найден.');
        }
        $copy = $items[$sourceIndex];
        $newId = 'equip_' . bin2hex(random_bytes(8));
        $suffix = ' (копия)';
        $baseName = trim((string) ($copy['name'] ?? 'Оборудование'));
        if (mb_strlen($baseName . $suffix, 'UTF-8') > 100) {
            $baseName = rtrim(mb_substr($baseName, 0, 100 - mb_strlen($suffix, 'UTF-8'), 'UTF-8'));
        }
        $copy['id'] = $newId;
        $copy['name'] = $baseName . $suffix;
        $copy['visible'] = false;
        array_splice($items, $sourceIndex + 1, 0, [$copy]);
        catalogWrite('equipment.json', $items);
        return $newId;
    });
}

function equipmentToggleVisible(string $id): bool
{
    return catalogWithLock(static function () use ($id): bool {
        $items = equipmentRead();
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $id) {
                $visible = empty($existing['visible']);
                $items[$index]['visible'] = $visible;
                catalogWrite('equipment.json', $items);
                return $visible;
            }
        }
        throw new RuntimeException('Блок оборудования не найден.');
    });
}

function equipmentMoveItem(string $id, string $direction): void
{
    catalogWithLock(static function () use ($id, $direction): void {
        $items = equipmentRead();
        $pos = null;
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $id) {
                $pos = $index;
                break;
            }
        }
        if ($pos === null) {
            throw new RuntimeException('Блок оборудования не найден.');
        }
        $target = $direction === 'up' ? $pos - 1 : $pos + 1;
        if ($target < 0 || $target >= count($items)) {
            return;
        }
        $tmp = $items[$pos];
        $items[$pos] = $items[$target];
        $items[$target] = $tmp;
        catalogWrite('equipment.json', $items);
    });
}
