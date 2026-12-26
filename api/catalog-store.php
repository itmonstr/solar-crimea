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
    return ['inverters' => 'Инверторы', 'panels' => 'Солнечные панели',
        'batteries' => 'Аккумуляторы', 'pecron' => 'Линейка PECRON'];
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
        $json = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $temporary = $directory . '/catalog-' . bin2hex(random_bytes(12)) . '.tmp';
        try {
            if ($json === false || file_put_contents($temporary, $json) !== strlen($json)
                || !rename($temporary, $directory . '/catalog.json')) {
                throw new RuntimeException('Не удалось сохранить каталог.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    } finally {
        fclose($lock);
    }
}
