<?php
/**
 * Воркер узла 4: сделка колцентра (Битрикс24) -> заказ клиента (RetailCRM).
 *
 * Крон раз в минуту:  php /path/workerPushOrders.php
 *
 * Что делает за один запуск:
 *   1. берёт блокировку (второй запуск, пока жив первый, сразу выходит);
 *   2. достаёт из events_in пачку событий ONCRMDEALADD / ONCRMDEALUPDATE;
 *   3. по каждому: crm.deal.get + crm.deal.productrows.get + crm.contact.get;
 *   4. собирает заказ и шлёт в RetailCRM (create или edit по externalId);
 *   5. помечает событие done / error и пишет лог;
 *   6. по истечении MAX_SECONDS дорабатывает текущее событие и выходит —
 *      остаток заберёт следующий запуск через минуту.
 *
 * Статус заказа зафиксирован: ORDER_STATUS ниже. Коды статусов RetailCRM
 * от клиента ещё не получены, соответствие стадий подставим позже.
 *
 * Внешний ID заказа = B24-<id сделки>: повтор вебхука не создаст второй заказ.
 */

const MAX_SECONDS  = 50;      // крон раз в минуту — уходим раньше следующего запуска
const BATCH        = 10;      // событий за один проход
const MAX_ATTEMPTS = 5;       // после стольких неудач событие переводится в error
const LOCK_TTL     = 300;     // сек: через сколько зависшая processing-запись снова в работе
const THROTTLE_US  = 500000;  // 0.5 сек между вызовами Битрикс24 = 2 запроса/сек
const ORDER_STATUS = 'new';   // ФИКСИРОВАННЫЙ статус заказа в RetailCRM

$startedAt = microtime(true);
$logFile   = __DIR__ . '/public/logs/worker.log';

// ---------------------------------------------------------------- конфиг
// Настройки лежат в config.php: массив «ключ => значение». Это не .env:
// сервер на nginx, .htaccess не работает, и .env отдался бы браузеру текстом
// вместе с токенами. PHP-файл в тех же условиях выполняется и отдаёт пустоту.
// Ищем сначала НАД корнем проекта — там он вообще вне веб-каталога.
$configPath = '';
foreach ([dirname(__DIR__) . '/config.php', __DIR__ . '/config.php'] as $candidate) {
    if (is_readable($candidate)) {
        $configPath = $candidate;
        break;
    }
}
if ($configPath === '') {
    exit("Нет config.php — скопируйте config.example.php и заполните.\n");
}
$config = require $configPath;

function cfg(string $key, string $default = ''): string
{
    global $config;
    $value = $config[$key] ?? '';
    return trim((string)$value) !== '' ? (string)$value : $default;
}

$urlBitrixApi = rtrim(cfg('URL_INCOMING_BITRIX'), '/') . '/';
$urlRetailCrm = rtrim(cfg('URL_RETAILCRM'), '/');
$keyRetailCrm = cfg('API_KEY_RETAILCRM');
$siteRetail   = cfg('RETAILCRM_SITE');
$categoryId   = cfg('B24_DEAL_CATEGORY_ID');        // пусто = берём сделки любой воронки
$dbPath       = cfg('DB_PATH', 'var/integration.sqlite');
if ($dbPath[0] !== '/' && strpos($dbPath, ':') === false) {
    $dbPath = __DIR__ . '/' . $dbPath;
}

foreach (['URL_INCOMING_BITRIX', 'URL_RETAILCRM', 'API_KEY_RETAILCRM', 'RETAILCRM_SITE'] as $name) {
    if (cfg($name) === '') {
        exit("В config.php не задан $name\n");
    }
}

// ---------------------------------------------------------------- блокировка
$lockDir = __DIR__ . '/var/locks';
if (!is_dir($lockDir)) {
    mkdir($lockDir, 0750, true);
}
$lock = fopen($lockDir . '/worker_push_orders.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit("Предыдущий запуск ещё работает — выходим.\n");
}
ftruncate($lock, 0);
fwrite($lock, getmypid() . ' ' . date('Y-m-d H:i:s') . "\n");

// ---------------------------------------------------------------- база
$pdo = new PDO('sqlite:' . $dbPath, null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA busy_timeout = 10000');

$now = date('Y-m-d H:i:s');

// Забираем новые события и те, что зависли в processing дольше LOCK_TTL.
$stuck = date('Y-m-d H:i:s', time() - LOCK_TTL);
$events = $pdo->prepare(
    "SELECT * FROM events_in
      WHERE event IN ('ONCRMDEALADD', 'ONCRMDEALUPDATE')
        AND token_ok = 1
        AND attempts < :max
        AND (status = 'new' OR (status = 'processing' AND locked_at < :stuck))
      ORDER BY id
      LIMIT :n"
);
$events->bindValue(':max', MAX_ATTEMPTS, PDO::PARAM_INT);
$events->bindValue(':stuck', $stuck);
$events->bindValue(':n', BATCH, PDO::PARAM_INT);
$events->execute();
$rows = $events->fetchAll();

$runId = 0;
$pdo->prepare('INSERT INTO runs (worker, client_id, started_at) VALUES (?, NULL, ?)')
    ->execute(['worker_push_orders', $now]);
$runId = (int)$pdo->lastInsertId();

writeLog($logFile, 'RUN', 'старт: событий в пачке ' . count($rows));
echo 'Событий к обработке: ' . count($rows) . "\n";

$processed = $failed = $skipped = 0;

foreach ($rows as $row) {
    $spent = microtime(true) - $startedAt;
    if ($spent > MAX_SECONDS) {
        writeLog($logFile, 'RUN', sprintf('дедлайн %d сек исчерпан, остаток берёт следующий запуск', MAX_SECONDS));
        echo "Дедлайн, выходим.\n";
        break;
    }

    $eventId = (int)$row['id'];
    $dealId  = (string)$row['entity_id'];

    // Помечаем «в работе», чтобы параллельный запуск это событие не взял.
    $pdo->prepare("UPDATE events_in SET status='processing', locked_at=?, attempts=attempts+1, updated_at=? WHERE id=?")
        ->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $eventId]);

    echo "\n--- событие #$eventId, сделка $dealId ({$row['event']}) ---\n";

    try {
        // 1. Сделка
        $deal = b24($urlBitrixApi, 'crm.deal.get', ['id' => $dealId], $logFile);
        if (!$deal) {
            throw new RuntimeException('сделка не найдена в портале');
        }

        // Воронка колцентра: чужие сделки не наши.
        if ($categoryId !== '' && (string)$deal['CATEGORY_ID'] !== $categoryId) {
            markSkipped($pdo, $eventId, 'другая воронка: CATEGORY_ID=' . $deal['CATEGORY_ID']);
            echo "  пропуск: воронка {$deal['CATEGORY_ID']}, ждём {$categoryId}\n";
            $skipped++;
            continue;
        }

        // 2. Товарные строки
        $productRows = b24($urlBitrixApi, 'crm.deal.productrows.get', ['id' => $dealId], $logFile);
        $productRows = is_array($productRows) ? $productRows : [];

        // 3. Контакт
        $contact = [];
        if (!empty($deal['CONTACT_ID'])) {
            $contact = b24($urlBitrixApi, 'crm.contact.get', ['id' => $deal['CONTACT_ID']], $logFile);
            $contact = is_array($contact) ? $contact : [];
        }

        // ------------------------------------------------------ сборка заказа
        $items = [];
        foreach ($productRows as $product) {
            // offer не передаём: у товаров с вариантами внешний ID неоднозначен,
            // а productName + initialPrice дают верную сумму в любом случае.
            $items[] = [
                'productName'  => $product['PRODUCT_NAME'],
                'initialPrice' => (float)$product['PRICE'],
                'quantity'     => (float)$product['QUANTITY'],
            ];
        }

        $phone = '';
        if (!empty($contact['PHONE'][0]['VALUE'])) {
            $phone = $contact['PHONE'][0]['VALUE'];
        }

        $order = [
            'externalId'      => 'B24-' . $dealId,
            'createdAt'       => date('Y-m-d H:i:s'),
            'firstName'       => (string)($contact['NAME'] ?? ''),
            'lastName'        => (string)($contact['LAST_NAME'] ?? ''),
            'patronymic'      => (string)($contact['SECOND_NAME'] ?? ''),
            'phone'           => $phone,
            'email'           => (string)($contact['EMAIL'][0]['VALUE'] ?? ''),
            'customerComment' => (string)($deal['COMMENTS'] ?? ''),
            'managerComment'  => 'Создано колцентром, сделка Битрикс24 #' . $dealId,
            'items'           => $items,
        ];

        // Внутренний ID покупателя RetailCRM: на сделке — UF_CRM_1787644902140,
        // на контакте — UF_CRM_1787593119819. Без него RetailCRM заведёт нового.
        $customerId = $deal['UF_CRM_1787644902140'] ?? ($contact['UF_CRM_1787593119819'] ?? '');
        if ((string)$customerId !== '') {
            $order['customer'] = ['id' => (int)$customerId];
        }

        $address = [];
        if (!empty($contact['ADDRESS_POSTAL_CODE'])) {
            $address['index'] = $contact['ADDRESS_POSTAL_CODE'];
        }
        if (!empty($contact['ADDRESS_CITY'])) {
            $address['city'] = $contact['ADDRESS_CITY'];
        }
        if (!empty($contact['ADDRESS'])) {
            $address['text'] = $contact['ADDRESS'];
        }
        if ($address) {
            $order['delivery'] = ['address' => $address];
        }

        // ------------------------------------------------------ отправка
        // ONCRMDEALADD -> создаём со статусом; ONCRMDEALUPDATE -> правим, статус не трогаем.
        $isUpdate = ($row['event'] === 'ONCRMDEALUPDATE');

        if (!$isUpdate) {
            $order['status'] = ORDER_STATUS;
            $result = crmCreate($urlRetailCrm, $keyRetailCrm, $siteRetail, $order, $logFile);

            // Заказ с таким externalId уже есть (повтор вебхука) — значит правим.
            if (!$result['ok'] && stripos($result['body'], 'externalId') !== false) {
                echo "  заказ уже существует, переключаемся на edit\n";
                unset($order['status']);
                $result = crmEdit($urlRetailCrm, $keyRetailCrm, $siteRetail, $order, $logFile);
            }
        } else {
            $result = crmEdit($urlRetailCrm, $keyRetailCrm, $siteRetail, $order, $logFile);
        }

        if (!$result['ok']) {
            throw new RuntimeException('RetailCRM: ' . $result['error']);
        }

        $orderId = $result['data']['id'] ?? null;
        $pdo->prepare("UPDATE events_in SET status='done', last_error=NULL, updated_at=? WHERE id=?")
            ->execute([date('Y-m-d H:i:s'), $eventId]);

        $processed++;
        $note = 'сделка ' . $dealId . ' -> заказ RetailCRM ' . ($orderId ?: '?')
            . ' (externalId B24-' . $dealId . ', позиций ' . count($items) . ')';
        writeLog($logFile, 'OK', $note);
        echo '  OK: ' . $note . "\n";

    } catch (Throwable $e) {
        $failed++;
        $message = $e->getMessage();
        $attempts = (int)$row['attempts'] + 1;
        $status = $attempts >= MAX_ATTEMPTS ? 'error' : 'new';

        $pdo->prepare("UPDATE events_in SET status=?, last_error=?, updated_at=? WHERE id=?")
            ->execute([$status, $message, date('Y-m-d H:i:s'), $eventId]);

        writeLog($logFile, 'FAIL', "событие #$eventId, сделка $dealId: $message (попытка $attempts, статус $status)");
        echo "  ОШИБКА: $message (попытка $attempts из " . MAX_ATTEMPTS . ", статус $status)\n";
    }
}

$elapsed = round(microtime(true) - $startedAt, 1);
$note = "обработано $processed, ошибок $failed, пропущено $skipped, {$elapsed} сек";

$pdo->prepare('UPDATE runs SET finished_at=?, processed=?, failed=?, note=? WHERE id=?')
    ->execute([date('Y-m-d H:i:s'), $processed, $failed, $note, $runId]);

writeLog($logFile, 'RUN', 'конец: ' . $note);
echo "\nИТОГО: $note\n";

flock($lock, LOCK_UN);
fclose($lock);

// =========================================================================
//  Вызовы API
// =========================================================================

/** Вызов метода Битрикс24. Возвращает result или бросает исключение. */
function b24(string $base, string $method, array $params, string $logFile)
{
    $response = postJson($base . $method, $params, [], $logFile);
    usleep(THROTTLE_US);

    if ($response['error'] !== null) {
        throw new RuntimeException("$method: сеть — " . $response['error']);
    }
    $data = $response['data'];
    if (isset($data['error'])) {
        throw new RuntimeException("$method: {$data['error']} " . ($data['error_description'] ?? ''));
    }
    if (!is_array($data) || !array_key_exists('result', $data)) {
        throw new RuntimeException("$method: ответ без result — " . substr($response['body'], 0, 200));
    }
    return $data['result'];
}

/** POST /api/v5/orders/create */
function crmCreate(string $base, string $key, string $site, array $order, string $logFile): array
{
    return retailCrm($base . '/api/v5/orders/create', $key, [
        'site'  => $site,
        'order' => json_encode($order, JSON_UNESCAPED_UNICODE),
    ], $logFile);
}

/** POST /api/v5/orders/{externalId}/edit */
function crmEdit(string $base, string $key, string $site, array $order, string $logFile): array
{
    $url = $base . '/api/v5/orders/' . rawurlencode($order['externalId']) . '/edit';
    return retailCrm($url, $key, [
        'by'    => 'externalId',
        'site'  => $site,
        'order' => json_encode($order, JSON_UNESCAPED_UNICODE),
    ], $logFile);
}

/**
 * RetailCRM v5: тело form-urlencoded, ключ в заголовке X-API-KEY.
 * Успех: {"success": true, "id": 123}.
 */
function retailCrm(string $url, string $key, array $form, string $logFile): array
{
    $requestId = bin2hex(random_bytes(4));
    $started   = microtime(true);

    // В лог — все поля тела как есть (order остаётся читаемым JSON,
    // в отличие от urlencoded-строки, которая реально уходит на провод).
    $dump = '';
    foreach ($form as $field => $value) {
        $dump .= $field . '=' . $value . "\n";
    }
    writeLog($logFile, 'CRM REQUEST', "POST $url\n" . rtrim($dump), $requestId);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($form),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'X-API-KEY: ' . $key,
            'Content-Type: application/x-www-form-urlencoded',
        ],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $body  = (string)curl_exec($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errNo = curl_errno($ch);
    $error = $errNo ? curl_error($ch) : null;
    curl_close($ch);

    $ms = round((microtime(true) - $started) * 1000);

    if ($error !== null) {
        writeLog($logFile, 'CRM ERROR', "cURL #$errNo: $error ({$ms} ms)", $requestId);
        return ['ok' => false, 'code' => 0, 'body' => '', 'data' => null, 'error' => $error];
    }

    writeLog($logFile, 'CRM RESPONSE', "HTTP $code ({$ms} ms)\n$body", $requestId);

    $data = json_decode($body, true);
    $ok = is_array($data) && !empty($data['success']);

    $message = '';
    if (!$ok) {
        $message = is_array($data)
            ? trim(($data['errorMsg'] ?? '') . ' ' . json_encode($data['errors'] ?? [], JSON_UNESCAPED_UNICODE))
            : "HTTP $code: " . substr($body, 0, 200);
    }

    return [
        'ok'    => $ok,
        'code'  => $code,
        'body'  => $body,
        'data'  => is_array($data) ? $data : null,
        'error' => $message,
    ];
}

function markSkipped(PDO $pdo, int $eventId, string $reason): void
{
    $pdo->prepare("UPDATE events_in SET status='skipped', last_error=?, updated_at=? WHERE id=?")
        ->execute([$reason, date('Y-m-d H:i:s'), $eventId]);
}

// =========================================================================
//  Транспорт и лог (как в остальных скриптах проекта)
// =========================================================================

function postJson(
    string $url,
    array $payload,
    array $headers = [],
    string $logFile = __DIR__ . '/public/logs/worker.log'
): array {
    $requestId = bin2hex(random_bytes(4));
    $started   = microtime(true);

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    writeLog($logFile, 'REQUEST', "POST $url\n$json", $requestId);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $json,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => array_merge([
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
            'Content-Length: ' . strlen($json),
        ], $headers),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $body  = (string)curl_exec($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errNo = curl_errno($ch);
    $error = $errNo ? curl_error($ch) : null;
    curl_close($ch);

    $ms = round((microtime(true) - $started) * 1000);

    if ($error !== null) {
        writeLog($logFile, 'ERROR', "cURL #$errNo: $error ({$ms} ms)", $requestId);
        return ['ok' => false, 'code' => 0, 'body' => '', 'data' => null, 'error' => $error];
    }

    writeLog($logFile, 'RESPONSE', "HTTP $code ({$ms} ms)\n$body", $requestId);

    $data = json_decode($body, true);

    return [
        'ok'    => $code >= 200 && $code < 300,
        'code'  => $code,
        'body'  => $body,
        'data'  => is_array($data) ? $data : null,
        'error' => null,
    ];
}

function writeLog(string $file, string $type, string $message, string $id = '--------'): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $line = sprintf("[%s] [%s] %s: %s\n", date('Y-m-d H:i:s'), $id, $type, $message);
    file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}
