<?php
/**
 * Воркер узла 4: сделка колцентра (Битрикс24) -> заказ клиента (RetailCRM).
 *
 * Крон раз в минуту:  php /path/workerPushOrders.php
 *
 * Что делает за один запуск:
 *   1. берёт блокировку (второй запуск, пока жив первый, сразу выходит);
 *   2. достаёт из events_in пачку событий — ВСЁ ПОДРЯД, без фильтров;
 *   3. по каждому: crm.deal.get + crm.deal.productrows.get + crm.contact.get;
 *   4. чужая воронка -> событие УДАЛЯЕТСЯ из очереди (причина в логе);
 *   5. наша воронка  -> собирает заказ, шлёт в RetailCRM (create или edit
 *      по externalId) и после успеха тоже УДАЛЯЕТ событие;
 *   6. не отправилось -> событие остаётся в таблице со status=error
 *      и last_error, следующий запуск попробует снова;
 *   7. по истечении MAX_SECONDS дорабатывает текущее событие и выходит —
 *      остаток заберёт следующий запуск через минуту.
 *
 * Очередь самоочищается: в events_in остаётся только то, что не удалось
 * отправить. Пусто = всё разобрано.
 *
 * Статус заказа зафиксирован: ORDER_STATUS ниже. Коды статусов RetailCRM
 * от клиента ещё не получены, соответствие стадий подставим позже.
 *
 * Внешний ID заказа = B24-<id сделки>: повтор вебхука не создаст второй заказ.
 */

const MAX_SECONDS  = 50;      // крон раз в минуту — уходим раньше следующего запуска
const BATCH        = 10;      // событий за один проход
const LOCK_TTL     = 300;     // сек: запас в locked_at, чтобы видеть время последней попытки
const THROTTLE_US  = 500000;  // 0.5 сек между вызовами Битрикс24 = 2 запроса/сек
const ORDER_STATUS = 'new';   // ФИКСИРОВАННЫЙ статус заказа в RetailCRM

$startedAt = microtime(true);
$logFile   = __DIR__ . '/public/logs/worker.log';

// ---------------------------------------------------------------- конфиг
// Настройки лежат в config.php: массив «ключ => значение». Это не .env:
// сервер на nginx, .htaccess не работает, и .env отдался бы браузеру текстом
// вместе с токенами. PHP-файл в тех же условиях выполняется и отдаёт пустоту.
// Ищем сначала НАД корнем проекта — там он вообще вне веб-каталога.

$configPath = __DIR__ . "/config.php";

writeLog($logFile, 'FATAL', '$configPath' . $configPath);
/*
foreach ([dirname(__DIR__) . '/config.php', __DIR__ . '/config.php'] as $candidate) {
    if (is_readable($candidate)) {
        $configPath = $candidate;
        break;
    }
}
*/

if ($configPath === '') {

    fail($logFile, "Net config.php - skopiruyte config.example.php i zapolnite.");
}
$config = require $configPath;

/**
 * Аварийный выход: пишем причину в лог воркера и в вывод крона, код возврата 1.
 * Крон без shell — лог единственное место, где видно, почему воркер молчит.
 */
function fail(string $logFile, string $message): void
{
    writeLog($logFile, 'FATAL', $message);
    echo $message . "\n";
    exit(1);
}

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
$categoryId   = cfg('B24_DEAL_CATEGORY_ID');        // обязателен: без него не отличить свою воронку от чужой
$dbPath       = cfg('DB_PATH', 'var/integration.sqlite');
if ($dbPath[0] !== '/' && strpos($dbPath, ':') === false) {
    $dbPath = __DIR__ . '/' . $dbPath;
}

// B24_DEAL_CATEGORY_ID обязателен наравне с доступами: без него воркер не сможет
// отличить сделку колцентра от чужой и погонит в RetailCRM заказы из всех воронок.
// Проверяем ВСЕ ключи разом и называем файл: иначе не видно, чего не хватает
// и какой из двух config.php вообще подхватился.
$missing = [];
foreach (['URL_INCOMING_BITRIX', 'URL_RETAILCRM', 'API_KEY_RETAILCRM', 'B24_DEAL_CATEGORY_ID'] as $name) {
    if (cfg($name) === '') {
        $missing[] = $name;
    }
}
if ($missing) {
    fail($logFile, 'V ' . $configPath . ' ne zadany: ' . implode(', ', $missing));
}

// ---------------------------------------------------------------- блокировка
$lockDir = __DIR__ . '/var/locks';
if (!is_dir($lockDir)) {
    mkdir($lockDir, 0750, true);
}
$lock = fopen($lockDir . '/worker_push_orders.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit("Predydushchiy zapusk eshche rabotaet - vyhodim.\n");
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

// Берём ВСЁ подряд, без фильтров: очередь разбирается до конца и сама себя
// вычищает. Обработанное событие удаляется, чужая воронка удаляется, остаётся
// в таблице только то, что не удалось отправить — оно повторится в следующий раз.
$events = $pdo->prepare('SELECT * FROM events_in ORDER BY id LIMIT :n');
$events->bindValue(':n', BATCH, PDO::PARAM_INT);
$events->execute();
$rows = $events->fetchAll();

$runId = 0;
$pdo->prepare('INSERT INTO runs (worker, client_id, started_at) VALUES (?, NULL, ?)')
    ->execute(['worker_push_orders', $now]);
$runId = (int)$pdo->lastInsertId();

writeLog($logFile, 'RUN', 'start: sobytiy v pachke ' . count($rows));
echo 'Sobytiy k obrabotke: ' . count($rows) . "\n";

$processed = $failed = $skipped = 0;

foreach ($rows as $row) {
    $spent = microtime(true) - $startedAt;
    if ($spent > MAX_SECONDS) {
        writeLog($logFile, 'RUN', sprintf('dedlayn %d sek ischerpan, ostatok beret sleduyushchiy zapusk', MAX_SECONDS));
        echo "Dedlayn, vyhodim.\n";
        break;
    }

    $eventId = (int)$row['id'];
    $dealId  = (string)$row['entity_id'];

    // Отметка «в работе» больше не нужна: параллельного запуска нет (flock),
    // а событие по итогу либо удаляется, либо остаётся с ошибкой.
    $pdo->prepare('UPDATE events_in SET attempts=attempts+1, locked_at=?, updated_at=? WHERE id=?')
        ->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $eventId]);

    echo "\n--- sobytie #$eventId, sdelka $dealId ({$row['event']}) ---\n";

    try {
        // 1. Сделка
        $deal = b24($urlBitrixApi, 'crm.deal.get', ['id' => $dealId], $logFile);
        if (!$deal) {
            throw new RuntimeException('sdelka ne naydena v portale');
        }

        // Воронка колцентра: чужая сделка нам не нужна никогда — удаляем событие,
        // чтобы оно не крутилось в очереди при каждом запуске.
        $dealCategory = isset($deal['CATEGORY_ID']) ? (string)$deal['CATEGORY_ID'] : '';
        if ($dealCategory !== $categoryId) {
            deleteEvent($pdo, $eventId);
            $skipped++;
            $note = "sobytie #$eventId udaleno: chuzhaya voronka CATEGORY_ID=$dealCategory (nasha $categoryId), sdelka $dealId";
            writeLog($logFile, 'SKIP', $note);
            echo "  UDALENO: chuzhaya voronka $dealCategory, nasha $categoryId\n";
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
                echo "  zakaz uzhe sushchestvuet, pereklyuchaemsya na edit\n";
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

        // Заказ ушёл — событие своё дело сделало, удаляем. Иначе следующий
        // запуск возьмёт его снова (фильтров по статусу больше нет).
        deleteEvent($pdo, $eventId);

        $processed++;
        $note = 'sdelka ' . $dealId . ' -> zakaz RetailCRM ' . ($orderId ?: '?')
            . ' (externalId B24-' . $dealId . ', pozitsiy ' . count($items) . ', sobytie #' . $eventId . ' udaleno)';
        writeLog($logFile, 'OK', $note);
        echo '  OK: ' . $note . "\n";

    } catch (Throwable $e) {
        // Не отправилось — событие остаётся в таблице и повторится в следующий
        // запуск. Удаляем только то, что успешно ушло или заведомо не наше.
        $failed++;
        $message = $e->getMessage();
        $attempts = (int)$row['attempts'] + 1;

        $pdo->prepare("UPDATE events_in SET status='error', last_error=?, updated_at=? WHERE id=?")
            ->execute([$message, date('Y-m-d H:i:s'), $eventId]);

        writeLog($logFile, 'FAIL', "sobytie #$eventId, sdelka $dealId: $message (popytka $attempts, ostayotsya v ocheredi)");
        echo "  OSHIBKA: $message (popytka $attempts, sobytie ostayotsya v ocheredi)\n";
    }
}

$elapsed = round(microtime(true) - $startedAt, 1);
$note = "otpravleno $processed, oshibok $failed, udaleno chuzhih $skipped, {$elapsed} sek";

$pdo->prepare('UPDATE runs SET finished_at=?, processed=?, failed=?, note=? WHERE id=?')
    ->execute([date('Y-m-d H:i:s'), $processed, $failed, $note, $runId]);

writeLog($logFile, 'RUN', 'konets: ' . $note);
echo "\nITOGO: $note\n";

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
        throw new RuntimeException("$method: set - " . $response['error']);
    }
    $data = $response['data'];
    if (isset($data['error'])) {
        throw new RuntimeException("$method: {$data['error']} " . ($data['error_description'] ?? ''));
    }
    if (!is_array($data) || !array_key_exists('result', $data)) {
        throw new RuntimeException("$method: otvet bez result - " . substr($response['body'], 0, 200));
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

/** Убирает событие из очереди насовсем. Причина остаётся в логе. */
function deleteEvent(PDO $pdo, int $eventId): void
{
    $pdo->prepare('DELETE FROM events_in WHERE id = ?')->execute([$eventId]);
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
