<?php
/**
 * Обработчик исходящего вебхука Битрикс24.
 * URL: https://winnerskc.ru/retailCRM_Birix_integration/updateOrder.php
 *
 * Задача этой версии — принять запрос, мгновенно ответить 200
 * и записать всё содержимое в лог для разбора структуры данных.
 */

// ---------- НАСТРОЙКИ ----------

// Каталог для логов. Лучше вынести ВЫШЕ корня сайта, например:
// $logDir = dirname($_SERVER['DOCUMENT_ROOT']) . '/b24_logs';
$logDir = __DIR__ . '/logs';

// Код авторизации исходящего вебхука (application_token).
// Пока не получен от заказчика — оставить пустым: запросы будут
// логироваться, но помечаться как непроверенные.
$expectedToken = '';

// Максимальный размер лога до ротации, байт (5 МБ).
$maxLogSize = 5 * 1024 * 1024;

// ---------- ОТВЕЧАЕМ 200 НЕМЕДЛЕННО ----------

http_response_code(200);
header('Content-Type: text/plain; charset=utf-8');
echo 'OK';

// Отдаём ответ клиенту и продолжаем работу в фоне.
// Битрикс24 не ждёт окончания обработки — это защищает от повторных
// доставок и от отключения обработчика порталом.
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    if (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
}

// Дальше время выполнения на ответ уже не влияет.
ignore_user_abort(true);

// ---------- СОБИРАЕМ ДАННЫЕ ----------

$rawBody = file_get_contents('php://input');

$headers = [];
foreach ($_SERVER as $key => $value) {
    if (strpos($key, 'HTTP_') === 0) {
        $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
        $headers[$name] = $value;
    }
}
if (isset($_SERVER['CONTENT_TYPE'])) {
    $headers['Content-Type'] = $_SERVER['CONTENT_TYPE'];
}

// Битрикс24 присылает application/x-www-form-urlencoded, поэтому $_POST заполнен.
// На всякий случай пробуем и JSON — если вдруг формат окажется другим.
$parsed = $_POST;
if (empty($parsed) && $rawBody !== '') {
    $json = json_decode($rawBody, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        $parsed = $json;
    }
}

$receivedToken = $parsed['auth']['application_token'] ?? null;

if ($expectedToken === '') {
    $tokenStatus = 'NOT_CONFIGURED (проверка отключена)';
} elseif ($receivedToken === null) {
    $tokenStatus = 'MISSING (токена нет в запросе)';
} elseif (hash_equals($expectedToken, (string)$receivedToken)) {
    $tokenStatus = 'OK';
} else {
    $tokenStatus = 'MISMATCH (токен не совпал)';
}

// ---------- ФОРМИРУЕМ ЗАПИСЬ ----------

$entry = [
    'time'         => date('Y-m-d H:i:s'),
    'ip'           => $_SERVER['REMOTE_ADDR'] ?? '-',
    'method'       => $_SERVER['REQUEST_METHOD'] ?? '-',
    'token_status' => $tokenStatus,
    'event'        => $parsed['event'] ?? '-',
    'entity_id'    => $parsed['data']['FIELDS']['ID'] ?? '-',
    'domain'       => $parsed['auth']['domain'] ?? '-',
    'headers'      => $headers,
    'get'          => $_GET,
    'parsed'       => $parsed,
    'raw_body'     => $rawBody,
];

$line = str_repeat('=', 70) . PHP_EOL
      . '[' . $entry['time'] . '] ' . $entry['method']
      . ' от ' . $entry['ip']
      . ' | событие: ' . $entry['event']
      . ' | ID: ' . $entry['entity_id']
      . ' | токен: ' . $entry['token_status'] . PHP_EOL
      . json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;

// ---------- ПИШЕМ В ФАЙЛ ----------

if (!is_dir($logDir)) {
    @mkdir($logDir, 0750, true);
}

// Закрываем каталог логов от доступа через браузер (Apache).
$htaccess = $logDir . '/.htaccess';
if (is_dir($logDir) && !file_exists($htaccess)) {
    @file_put_contents($htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
}

$logFile = $logDir . '/webhook.log';

// Простейшая ротация по размеру.
if (file_exists($logFile) && filesize($logFile) > $maxLogSize) {
    @rename($logFile, $logDir . '/webhook-' . date('Ymd-His') . '.log');
}

// LOCK_EX защищает от смешивания записей при одновременных вызовах.
@file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
