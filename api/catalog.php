<?php
declare(strict_types=1);
require __DIR__ . '/catalog-store.php';
header('X-Content-Type-Options: nosniff');
if (($_SERVER['HTTP_ORIGIN'] ?? '') === 'https://itmonstr.github.io') {
    header('Access-Control-Allow-Origin: https://itmonstr.github.io');
}
header('Vary: Origin');
if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
if (isset($_GET['image'])) {
    $image = $_GET['image'];
    $types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    if (!is_string($image) || !preg_match('/\A[a-f0-9]{32}\.(jpg|png|webp)\z/', $image, $match)
        || !is_file($path = catalogDirectory() . '/catalog-images/' . $image)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $types[$match[1]]);
    header('Cache-Control: public, max-age=31536000, immutable');
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        readfile($path);
    }
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $items = array_values(array_filter(catalogRead(), static function (array $item): bool {
        return $item['visible'];
    }));
    if (($_GET['view'] ?? '') === 'storefront') {
        $visibleKits = array_values(array_filter(kitRead(), static function (array $item): bool {
            return !empty($item['visible']);
        }));
        $visibleEquipment = array_values(array_filter(equipmentRead(), static function (array $item): bool {
            return !empty($item['visible']);
        }));
        $data = [
            'categories' => catalogGroups(),
            'products' => $items,
            'kits' => $visibleKits,
            'equipment' => $visibleEquipment,
        ];
    } else {
        $data = $items;
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (RuntimeException $error) {
    http_response_code(503);
    echo '{"error":"catalog unavailable"}';
}
