<?php
declare(strict_types=1);

function catalogDirectory(): string
{
    return dirname(__DIR__, 2) . '/private';
}

function catalogRead(): array
{
    $path = catalogDirectory() . '/catalog.json';
    $raw = file_get_contents(is_file($path) ? $path : __DIR__ . '/catalog-default.json');
    $items = $raw === false ? null : json_decode($raw, true);
    if (!is_array($items)) {
        throw new RuntimeException('Каталог недоступен.');
    }
    return $items;
}

function catalogRevision(array $items): string
{
    return hash('sha256', json_encode($items));
}

function catalogGroups(): array
{
    $defaults = ['inverters' => 'Инверторы Deye', 'panels' => 'Панели Jinko',
        'batteries' => 'Аккумуляторы Dyness', 'pecron' => 'Станции PECRON'];
    $path = catalogDirectory() . '/catalog-groups.json';
    if (!is_file($path)) {
        return $defaults;
    }
    $raw = file_get_contents($path);
    $custom = $raw === false ? null : json_decode($raw, true);
    if (!is_array($custom)) {
        throw new RuntimeException('Категории недоступны.');
    }
    return $defaults + $custom;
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
            unlink($temporary);
        }
    }
}

function catalogAddGroup(string $name): void
{
    $lock = fopen(catalogDirectory() . '/catalog-groups.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Не удалось открыть список категорий для записи.');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Не удалось заблокировать список категорий для записи.');
        }
        $groups = catalogGroups();
        foreach ($groups as $label) {
            if (mb_strtolower($label, 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                throw new RuntimeException('Категория с таким названием уже есть.');
            }
        }
        $groups['category-' . bin2hex(random_bytes(8))] = $name;
        catalogWrite('catalog-groups.json', array_diff_key($groups, array_flip(['inverters', 'panels', 'batteries', 'pecron'])));
    } finally {
        fclose($lock);
    }
}

function catalogSave(array $item, string $revision): void
{
    $directory = catalogDirectory();
    $lock = fopen($directory . '/catalog.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Не удалось открыть каталог для записи.');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Не удалось заблокировать каталог для записи.');
        }
        $items = catalogRead();
        if (!hash_equals(catalogRevision($items), $revision)) {
            throw new RuntimeException('Каталог уже обновили. Откройте карточку заново.');
        }
        $found = false;
        foreach ($items as $index => $existing) {
            if ($existing['id'] === $item['id']) {
                $items[$index] = $item;
                $found = true;
                break;
            }
        }
        if (!$found) {
            $items[] = $item;
        }
        catalogWrite('catalog.json', $items);
    } finally {
        fclose($lock);
    }
}
