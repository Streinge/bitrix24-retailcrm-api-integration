<?php
/**
 * Приёмник исходящих вебхуков Битрикс24.
 * URL: https://winnerskc.ru/retailCRM_Birix_integration/public/index.php
 *
 * Задача: принять запрос, мгновенно ответить 200 и положить событие в очередь.
 * Разбором занимается воркер — здесь никаких обращений к API.
 *
 * Почему 200 сразу и до всякой работы:
 *   Битрикс24 отключает обработчик события, если URL перестал отвечать.
 *   Ответ отдаём через fastcgi_finish_request и дальше работаем в фоне.
 *
 * Обрабатываемые события: ONCRMDEALADD (менеджер создал сделку)
 *                          ONCRMDEALUPDATE (менеджер изменил сделку).
 * Вебхук присылает только ID сделки — данные дочитывает воркер по REST.
 */

// ---------- ОТВЕЧАЕМ 200 НЕМЕДЛЕННО ----------

http_response_code(200);
header('Content-Type: text/plain; charset=utf-8');
echo 'OK';

if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    if (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
}

ignore_user_abort(true);

// ---------- ДАЛЬШЕ ВРЕМЯ ВЫПОЛНЕНИЯ НА ОТВЕТ НЕ ВЛИЯЕТ ----------

require_once dirname(__DIR__) . '/src/Env.php';
require_once dirname(__DIR__) . '/src/Db.php';

Env::load();

$logDir = __DIR__ . '/logs';
$maxLogSize = 5 * 1024 * 1024;
$fileLogEnabled = Env::bool('WEBHOOK_FILE_LOG', true);

/** Пишет строку в текстовый лог. Работает даже когда БД недоступна. */
$writeLog = static function (string $line) use ($logDir, $maxLogSize): void {
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0750, true);
    }
    $htaccess = $logDir . '/.htaccess';
    if (is_dir($logDir) && !file_exists($htaccess)) {
        @file_put_contents($htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
    }

    $logFile = $logDir . '/webhook.log';
    if (file_exists($logFile) && filesize($logFile) > $maxLogSize) {
        @rename($logFile, $logDir . '/webhook-' . date('Ymd-His') . '.log');
    }
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
};

// ---------- РАЗБИРАЕМ ЗАПРОС ----------

$rawBody = file_get_contents('php://input');

// Битрикс24 присылает application/x-www-form-urlencoded, поэтому $_POST заполнен.
// На всякий случай пробуем и JSON.
$parsed = $_POST;
if (empty($parsed) && $rawBody !== '') {
    $json = json_decode((string)$rawBody, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
        $parsed = $json;
    }
}

$event     = strtoupper((string)($parsed['event'] ?? ''));
$entityId  = (string)($parsed['data']['FIELDS']['ID'] ?? '');
$ts        = (string)($parsed['ts'] ?? '');
$memberId  = (string)($parsed['auth']['member_id'] ?? '');
$domain    = (string)($parsed['auth']['domain'] ?? '');
$gotToken  = (string)($parsed['auth']['application_token'] ?? '');
$remoteIp  = (string)($_SERVER['REMOTE_ADDR'] ?? '-');

// ---------- ОПОЗНАЁМ КЛИЕНТА И ПРОВЕРЯЕМ ТОКЕН ----------
//
// application_token — это НЕ ключ доступа к API. Битрикс генерирует его для
// каждого исходящего вебхука и присылает в каждом запросе, чтобы получатель
// мог убедиться: запрос действительно от этого портала, а не от постороннего,
// узнавшего URL. Наш URL публичный, поэтому проверка обязательна.

$client = null;
$expectedToken = (string)Env::get('B24_APPLICATION_TOKEN', '');
$dbError = null;

try {
    $db = Db::instance();

    $client = $db->clientByMemberId($memberId);
    if ($client === null) {
        // Пока клиент один — работаем с ним, но помечаем это в логе.
        $active = $db->activeClients();
        if (count($active) === 1) {
            $client = $active[0];
        }
    }
    if ($client !== null && (string)$client['b24_app_token'] !== '') {
        $expectedToken = (string)$client['b24_app_token'];
    }
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

if ($expectedToken === '') {
    $tokenStatus = 'NOT_CONFIGURED';
    $tokenOk = false;
} elseif ($gotToken === '') {
    $tokenStatus = 'MISSING';
    $tokenOk = false;
} elseif (hash_equals($expectedToken, $gotToken)) {
    $tokenStatus = 'OK';
    $tokenOk = true;
} else {
    $tokenStatus = 'MISMATCH';
    $tokenOk = false;
}

// ---------- КЛАДЁМ СОБЫТИЕ В ОЧЕРЕДЬ ----------

$supported = ['ONCRMDEALADD', 'ONCRMDEALUPDATE'];
$queueResult = 'not_queued';

if ($tokenStatus === 'MISMATCH') {
    // Чужой запрос: 200 уже отдан, но в очередь не пишем.
    $queueResult = 'rejected_token';
} elseif ($event === '' || $entityId === '') {
    $queueResult = 'rejected_empty';
} elseif (!in_array($event, $supported, true)) {
    $queueResult = 'ignored_event';
} elseif ($dbError !== null) {
    $queueResult = 'db_unavailable';
} else {
    try {
        $now = Db::now();
        // Уникальный индекс (member_id, event, entity_id, ts) гасит повторные
        // доставки одного и того же события.
        $rowId = $db->insert('events_in', [
            'client_id'  => $client['id'] ?? null,
            'event'      => $event,
            'entity_id'  => $entityId,
            'ts'         => $ts,
            'member_id'  => $memberId,
            'domain'     => $domain,
            'token_ok'   => $tokenOk ? 1 : 0,
            'raw'        => json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'remote_ip'  => $remoteIp,
            'status'     => 'new',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $queueResult = 'queued';

        // Отдельная строка об успешной записи в БД. Транслитом: лог смотрят
        // из консоли сервера, а она в cp1251 — UTF-8 там читается абракадаброй.
        // Пишем всегда, даже при выключенном WEBHOOK_FILE_LOG: токена тут нет,
        // а без этой строки не отличить «событие принято» от «приёмник молчит».
        // Путь к БД в строке — чтобы сразу видеть, в какой файл легло событие
        // (воркер может смотреть в другой).
        $writeLog(sprintf(
            '[%s] DB OK: events_in id=%d | event: %s | deal: %s | token: %s | client: %s | token_ok: %d | db: %s%s',
            date('Y-m-d H:i:s'),
            $rowId,
            $event,
            $entityId,
            $tokenStatus,
            $client['code'] ?? '-',
            $tokenOk ? 1 : 0,
            $db->path(),
            PHP_EOL
        ));
    } catch (PDOException $e) {
        // 23000 = нарушение уникального индекса, то есть дубль доставки.
        $queueResult = ($e->getCode() === '23000' || strpos($e->getMessage(), 'UNIQUE') !== false)
            ? 'duplicate'
            : 'db_error';
        if ($queueResult === 'db_error') {
            $dbError = $e->getMessage();
        }
    } catch (Throwable $e) {
        $queueResult = 'db_error';
        $dbError = $e->getMessage();
    }
}

// ---------- ЛОГ ----------

$summary = sprintf(
    '[%s] %s от %s | событие: %s | ID: %s | токен: %s | клиент: %s | очередь: %s%s',
    date('Y-m-d H:i:s'),
    $_SERVER['REQUEST_METHOD'] ?? '-',
    $remoteIp,
    $event ?: '-',
    $entityId ?: '-',
    $tokenStatus,
    $client['code'] ?? '-',
    $queueResult,
    $dbError !== null ? ' | БД: ' . $dbError : ''
);

// Проблемы пишем в лог всегда, даже если файловый лог выключен:
// без shell это единственный способ увидеть, что приёмник сломался.
$isProblem = in_array($queueResult, ['db_error', 'db_unavailable', 'rejected_token'], true)
    || $tokenStatus !== 'OK';

if ($fileLogEnabled || $isProblem) {
    $entry = [
        'time'         => date('Y-m-d H:i:s'),
        'ip'           => $remoteIp,
        'method'       => $_SERVER['REQUEST_METHOD'] ?? '-',
        'token_status' => $tokenStatus,
        'queue'        => $queueResult,
        'client'       => $client['code'] ?? null,
        'event'        => $event,
        'entity_id'    => $entityId,
        'domain'       => $domain,
        'db_error'     => $dbError,
    ];
    // Тело запроса целиком пишем только при включённом полном логе:
    // в нём есть application_token.
    if ($fileLogEnabled) {
        $entry['parsed'] = $parsed;
    }

    $writeLog(
        str_repeat('=', 70) . PHP_EOL
        . $summary . PHP_EOL
        . json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL
    );
}
