<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$allowedOrigins = [
    'https://itmonstr.github.io',
    'http://sundem.ru',
    'https://sundem.ru',
    'http://www.sundem.ru',
    'https://www.sundem.ru',
];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    http_response_code(204);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(405, ['ok' => false, 'message' => 'Метод не поддерживается.']);
}

$configPath = dirname(__DIR__, 2) . '/private/lead-config.php';
if (!is_file($configPath)) {
    error_log('Lead config is missing');
    respond(503, ['ok' => false, 'message' => 'Отправка временно недоступна. Позвоните нам по телефону.']);
}
$config = require $configPath;

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($contentType, 'application/json') !== false) {
    $payload = json_decode((string) file_get_contents('php://input'), true);
    $payload = is_array($payload) ? $payload : [];
} else {
    $payload = $_POST;
}

if (trim((string) ($payload['website'] ?? '')) !== '') {
    respond(200, ['ok' => true]);
}

$name = clean((string) ($payload['name'] ?? ''), 100);
$phone = clean((string) ($payload['phone'] ?? ''), 40);
$email = clean((string) ($payload['email'] ?? ''), 160);
$context = clean((string) ($payload['context'] ?? 'Заявка с сайта'), 180);
$page = clean((string) ($payload['page'] ?? ''), 300);
$details = clean((string) ($payload['details'] ?? ''), 5000);
$delivery = clean((string) ($payload['delivery'] ?? 'all'), 20);
$source = clean((string) ($payload['source'] ?? 'lead_form'), 40);
$emailOnly = $delivery === 'email_only';
$isCalculatorResult = $emailOnly && $source === 'calculator';

if ($isCalculatorResult) {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(422, ['ok' => false, 'message' => 'Проверьте адрес электронной почты.']);
    }
    if ($name === '') {
        $name = 'Посетитель калькулятора';
    }
} elseif (mb_strlen($name) < 2 || strlen(preg_replace('/\D+/', '', $phone)) < 10) {
    respond(422, ['ok' => false, 'message' => 'Проверьте имя и номер телефона.']);
}

$privateDir = dirname($configPath);
$rateSettings = [];
try {
    $rateSettings = require $privateDir . '/lead-rate-limit-config.php';
    require_once __DIR__ . '/lead-rate-limit.php';
    $form = $isCalculatorResult ? 'calculator_email'
        : ($context === 'Заявка на расчёт стоимости' ? 'contact'
            : ($emailOnly ? 'calculator_order' : 'order_or_consultation'));
    $rate = trackLeadRate($privateDir . '/lead-rate-limit', $rateSettings, $_SERVER, $form);
    if ($rate['blocked']) {
        header('Retry-After: ' . $rate['retry_after']);
        respond(429, ['ok' => false, 'message' => 'С этого подключения отправлено слишком много заявок. Попробуйте позже или позвоните нам.']);
    }
} catch (Throwable $error) {
    error_log('Lead rate limit unavailable: ' . $error->getMessage());
    if (($rateSettings['mode'] ?? 'monitor') === 'enforce') {
        respond(503, ['ok' => false, 'message' => 'Отправка временно недоступна. Попробуйте позже или позвоните нам.']);
    }
}

$createdAt = date('d.m.Y H:i:s');
$lines = [
    'Новая заявка с сайта sundem.ru',
    '',
    'Имя: ' . $name,
    'Интерес: ' . $context,
    'Дата: ' . $createdAt,
];
if ($phone !== '') {
    array_splice($lines, 3, 0, ['Телефон: ' . $phone]);
}
if ($email !== '') {
    $lines[] = 'Email: ' . $email;
}
if ($details !== '') {
    $lines[] = '';
    $lines[] = 'Ответы калькулятора:';
    $lines[] = $details;
}
if ($page !== '') {
    $lines[] = 'Страница: ' . $page;
}
$message = implode("\n", $lines);

flushPending($config, $privateDir);
$emailSent = sendEmail($config, $message, $name, $phone);
$maxSent = true;
if (!$emailOnly) {
    $maxSent = sendMax($config, $message, $privateDir);
    $telegramQueued = queueTelegram($config, $privateDir, $message);
    if (!$telegramQueued) {
        error_log('Telegram delivery queue is unavailable');
    } elseif (!triggerTelegramRelay($config)) {
        error_log('Immediate Telegram relay trigger is unavailable; scheduled delivery will retry');
    }
}
if (!$emailSent || !$maxSent) {
    queuePending($privateDir, [
        'message' => $message,
        'name' => $name,
        'phone' => $phone,
        'need_email' => !$emailSent,
        'need_max' => !$maxSent,
    ]);
}

$successMessage = $isCalculatorResult
    ? 'Результаты калькулятора переданы на почту.'
    : 'Заявка отправлена. Инженер свяжется с вами.';
respond(200, ['ok' => true, 'message' => $successMessage]);

function sendEmail(array $config, string $message, string $name, string $phone): bool
{
    $to = (string) ($config['email_to'] ?? '');
    $from = (string) ($config['from_email'] ?? 'noreply@sundem.ru');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $subjectText = 'Новая заявка — ' . $name;
    if ($phone !== '') {
        $subjectText .= ' — ' . $phone;
    }
    $subject = '=?UTF-8?B?' . base64_encode($subjectText) . '?=';
    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
        'From: ДЭМ <' . $from . '>',
        'Reply-To: ' . $from,
    ];
    return @mail($to, $subject, $message, implode("\r\n", $headers));
}

function queuePending(string $privateDir, array $lead): void
{
    $queueFile = $privateDir . '/leads-pending.ndjson';
    $lead['queued_at'] = date(DATE_ATOM);
    $line = json_encode($lead, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line !== false) {
        @file_put_contents($queueFile, $line . "\n", FILE_APPEND | LOCK_EX);
    }
}

function queueTelegram(array $config, string $privateDir, string $message): bool
{
    $token = trim((string) ($config['telegram_token'] ?? ''));
    $chatId = trim((string) ($config['telegram_chat_id'] ?? ''));
    if ($token === '' || $chatId === '') {
        return false;
    }
    $entry = json_encode([
        'id' => bin2hex(random_bytes(12)),
        'message' => $message,
        'queued_at' => date(DATE_ATOM),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($entry === false) {
        return false;
    }
    return @file_put_contents(
        $privateDir . '/telegram-pending.ndjson',
        $entry . "\n",
        FILE_APPEND | LOCK_EX
    ) !== false;
}

function triggerTelegramRelay(array $config): bool
{
    $token = trim((string) ($config['github_actions_token'] ?? ''));
    if ($token === '' || !function_exists('curl_init')) {
        return false;
    }
    $url = 'https://api.github.com/repos/itmonstr/solar-crimea/actions/workflows/deliver-telegram.yml/dispatches';
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Accept: application/vnd.github+json',
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
            'User-Agent: sundem-lead-relay',
            'X-GitHub-Api-Version: 2022-11-28',
        ],
        CURLOPT_POSTFIELDS => '{"ref":"main"}',
    ]);
    curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($status !== 204) {
        error_log('GitHub relay trigger failed: HTTP ' . $status . ' ' . $error);
        return false;
    }
    return true;
}

function flushPending(array $config, string $privateDir): void
{
    $queueFile = $privateDir . '/leads-pending.ndjson';
    if (!is_file($queueFile)) {
        return;
    }
    $lines = @file($queueFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines) || $lines === []) {
        return;
    }
    $remaining = [];
    foreach (array_slice($lines, 0, 20) as $line) {
        $lead = json_decode($line, true);
        if (!is_array($lead)) {
            continue;
        }
        $needEmail = (bool) ($lead['need_email'] ?? false);
        $needMax = (bool) ($lead['need_max'] ?? false);
        if ($needEmail) {
            $needEmail = !sendEmail(
                $config,
                (string) ($lead['message'] ?? ''),
                (string) ($lead['name'] ?? 'Заявка'),
                (string) ($lead['phone'] ?? '')
            );
        }
        if ($needMax) {
            $needMax = !sendMax($config, (string) ($lead['message'] ?? ''), $privateDir);
        }
        if ($needEmail || $needMax) {
            $lead['need_email'] = $needEmail;
            $lead['need_max'] = $needMax;
            $remaining[] = json_encode($lead, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }
    foreach (array_slice($lines, 20) as $line) {
        $remaining[] = $line;
    }
    $content = $remaining === [] ? '' : implode("\n", array_filter($remaining)) . "\n";
    @file_put_contents($queueFile, $content, LOCK_EX);
}

function sendMax(array $config, string $message, string $privateDir): bool
{
    $token = trim((string) ($config['max_token'] ?? ''));
    if ($token === '' || !function_exists('curl_init')) {
        return false;
    }
    $chatIds = [];
    $configured = $config['max_chat_ids'] ?? $config['max_chat_id'] ?? '';
    if (is_array($configured)) {
        $chatIds = array_merge($chatIds, $configured);
    } else {
        $chatIds = array_merge($chatIds, preg_split('/[,;\s]+/', (string) $configured) ?: []);
    }
    foreach ([$privateDir . '/max-chat-id.txt', $privateDir . '/max-chat-ids.txt'] as $chatIdFile) {
        if (is_file($chatIdFile)) {
            $chatIds = array_merge(
                $chatIds,
                preg_split('/[,;\s]+/', (string) file_get_contents($chatIdFile)) ?: []
            );
        }
    }
    $chatIds = array_values(array_unique(array_filter(array_map('trim', $chatIds))));
    if ($chatIds === []) {
        $discoveredChatId = discoverMaxChatId($token);
        if ($discoveredChatId !== '') {
            $chatIds[] = $discoveredChatId;
            @file_put_contents($privateDir . '/max-chat-ids.txt', $discoveredChatId . "\n", LOCK_EX);
        }
    }
    if ($chatIds === []) {
        error_log('MAX chat_id is not available; start the bot first');
        return false;
    }

    $body = json_encode(['text' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $sent = true;
    foreach ($chatIds as $chatId) {
        $url = 'https://platform-api.max.ru/messages?chat_id=' . rawurlencode($chatId);
        $response = maxRequest($url, $token, 'POST', $body);
        if (!is_array($response) || isset($response['error'])) {
            $sent = false;
        }
    }
    return $sent;
}

function discoverMaxChatId(string $token): string
{
    $response = maxRequest('https://platform-api.max.ru/updates?limit=100&timeout=0', $token);
    $updates = is_array($response) && isset($response['updates']) && is_array($response['updates']) ? $response['updates'] : [];
    for ($i = count($updates) - 1; $i >= 0; $i--) {
        $update = $updates[$i];
        $chatId = $update['chat_id'] ?? $update['message']['recipient']['chat_id'] ?? null;
        if ($chatId !== null && $chatId !== '') {
            return (string) $chatId;
        }
    }
    return '';
}

function maxRequest(string $url, string $token, string $method = 'GET', ?string $body = null): ?array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'Content-Type: application/json'],
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($raw === false || $status < 200 || $status >= 300) {
        error_log('MAX API request failed: HTTP ' . $status . ' ' . $error);
        return null;
    }
    $decoded = json_decode((string) $raw, true);
    return is_array($decoded) ? $decoded : null;
}

function clean(string $value, int $maxLength): string
{
    $value = trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '');
    return mb_substr($value, 0, $maxLength);
}

function respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
