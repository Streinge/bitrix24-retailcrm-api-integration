<?php
/**
 * Сделка колцентра (Битрикс24) -> заказ клиента (RetailCRM).
 * Крон раз в минуту: php /path/workerPushOrders.php
 *
 * Берём из events_in всё подряд, по каждому событию:
 *   чужая воронка          -> удаляем событие;
 *   сделку ещё не отправляли -> создаём заказ, запоминаем в deal_orders;
 *   уже отправляли          -> правим заказ;
 *   ошибка                  -> оставляем событие, но не дольше MAX_ATTEMPTS попыток.
 *
 * Соответствие «сделка -> заказ» лежит в таблице deal_orders: по ней и решаем,
 * создавать заказ или править. Внешний ID заказа — B24-<id сделки>.
 */

const MAX_SECONDS  = 50;      // крон раз в минуту, уходим раньше следующего запуска
const BATCH        = 10;      // событий за проход
const MAX_ATTEMPTS = 3;       // после стольких неудач событие выбрасывается, причина в логе
const THROTTLE_US  = 500000;  // 0.5 сек между вызовами Битрикс24 = 2 запроса/сек
const ORDER_STATUS = 'new';   // статус нового заказа в RetailCRM

$startedAt = microtime(true);
$config    = require __DIR__ . '/config.php';

define('LOG_FILE',   __DIR__ . '/public/logs/worker.log');
define('B24_URL',    rtrim($config['URL_INCOMING_BITRIX'], '/') . '/');
define('CRM_URL',    rtrim($config['URL_RETAILCRM'], '/'));
define('CRM_KEY',    $config['API_KEY_RETAILCRM']);
define('CRM_SITE',   $config['RETAILCRM_SITE']);
define('OUR_FUNNEL', (string)$config['B24_DEAL_CATEGORY_ID']);

$dbPath = $config['DB_PATH'] ?? 'var/integration.sqlite';
if ($dbPath[0] !== '/' && strpos($dbPath, ':') === false) {
    $dbPath = __DIR__ . '/' . $dbPath;
}

// Два крона одновременно не работают.
$lockDir = __DIR__ . '/var/locks';
if (!is_dir($lockDir)) {
    mkdir($lockDir, 0750, true);
}
$lock = fopen($lockDir . '/worker_push_orders.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit("Predydushchiy zapusk eshche rabotaet - vyhodim.\n");
}

$pdo = new PDO('sqlite:' . $dbPath, null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA busy_timeout = 10000');
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS deal_orders (
        deal_id     TEXT PRIMARY KEY,
        external_id TEXT NOT NULL,
        order_id    INTEGER,
        created_at  TEXT NOT NULL,
        updated_at  TEXT NOT NULL
    )'
);

$events = $pdo->query('SELECT * FROM events_in ORDER BY id LIMIT ' . BATCH)->fetchAll();

writeLog('RUN', 'start: sobytiy v pachke ' . count($events));
echo 'Sobytiy k obrabotke: ' . count($events) . "\n";

$sent = $failed = $dropped = 0;

foreach ($events as $event) {
    if (microtime(true) - $startedAt > MAX_SECONDS) {
        echo "Dedlayn, ostatok voz'met sleduyushchiy zapusk.\n";
        writeLog('RUN', 'dedlayn ' . MAX_SECONDS . ' sek, vyhodim');
        break;
    }

    $eventId  = (int)$event['id'];
    $dealId   = (string)$event['entity_id'];
    $attempts = (int)$event['attempts'] + 1;

    echo "\n--- sobytie #$eventId, sdelka $dealId ({$event['event']}) ---\n";
    $pdo->prepare('UPDATE events_in SET attempts = ?, updated_at = ? WHERE id = ?')
        ->execute([$attempts, date('Y-m-d H:i:s'), $eventId]);

    try {
        $deal = getBitrixDeal($dealId);

        // Чужая воронка — эта сделка не наша и не станет нашей.
        $funnel = (string)($deal['CATEGORY_ID'] ?? '');
        if ($funnel !== OUR_FUNNEL) {
            deleteEvent($pdo, $eventId);
            $dropped++;
            writeLog('SKIP', "sdelka $dealId: voronka $funnel, nasha " . OUR_FUNNEL . ' - sobytie udaleno');
            echo "  UDALENO: chuzhaya voronka $funnel\n";
            continue;
        }

        $products = getBitrixDealProducts($dealId);
        $contact  = empty($deal['CONTACT_ID']) ? [] : getBitrixContact((string)$deal['CONTACT_ID']);
        $order    = buildOrder($dealId, $deal, $products, $contact);

        // Отправляли эту сделку раньше — правим заказ, нет — создаём.
        $known  = findSentOrder($pdo, $dealId);
        $result = $known === null ? createRetailOrder($order) : updateRetailOrder($order);

        // Заказ в RetailCRM есть, а у нас записи о нём нет (первый запуск после
        // потери базы, ручное создание). Правим вместо повторного создания —
        // иначе событие вечно висело бы с «Order already exists».
        if (!$result['ok'] && $known === null && orderAlreadyExists($result)) {
            echo "  zakaz uzhe est v RetailCRM, pravim\n";
            $result = updateRetailOrder($order);
        }

        if (!$result['ok']) {
            throw new RuntimeException('RetailCRM: ' . $result['error']);
        }

        $orderId = $result['data']['id'] ?? null;
        rememberSentOrder($pdo, $dealId, $order['externalId'], $orderId);
        deleteEvent($pdo, $eventId);

        $sent++;
        $what = $known === null ? 'sozdan' : 'obnovlen';
        writeLog('OK', "sdelka $dealId: zakaz $what, RetailCRM id " . ($orderId ?: '?')
            . ", externalId {$order['externalId']}, pozitsiy " . count($order['items']));
        echo "  OK: zakaz $what, RetailCRM id " . ($orderId ?: '?') . "\n";

    } catch (Throwable $e) {
        $failed++;
        $error = $e->getMessage();

        // Событие ждёт следующего запуска, но не бесконечно: после MAX_ATTEMPTS
        // выбрасываем, чтобы очередь не забивалась намертво. Причина — в логе.
        if ($attempts >= MAX_ATTEMPTS) {
            deleteEvent($pdo, $eventId);
            writeLog('FAIL', "sdelka $dealId: $error (popytka $attempts - sobytie udaleno)");
            echo "  OSHIBKA: $error (popytka $attempts, sobytie udaleno)\n";
        } else {
            $pdo->prepare('UPDATE events_in SET last_error = ?, updated_at = ? WHERE id = ?')
                ->execute([$error, date('Y-m-d H:i:s'), $eventId]);
            writeLog('FAIL', "sdelka $dealId: $error (popytka $attempts iz " . MAX_ATTEMPTS . ')');
            echo "  OSHIBKA: $error (popytka $attempts iz " . MAX_ATTEMPTS . ")\n";
        }
    }
}

$elapsed = round(microtime(true) - $startedAt, 1);
$total   = "otpravleno $sent, oshibok $failed, udaleno chuzhih $dropped, {$elapsed} sek";
writeLog('RUN', 'konets: ' . $total);
echo "\nITOGO: $total\n";

flock($lock, LOCK_UN);
fclose($lock);


// =========================================================================
//  Битрикс24
// =========================================================================

function getBitrixDeal(string $dealId): array
{
    $deal = callBitrix('crm.deal.get', ['id' => $dealId]);
    if (!is_array($deal) || $deal === []) {
        throw new RuntimeException("sdelka $dealId ne naydena v portale");
    }
    return $deal;
}

function getBitrixDealProducts(string $dealId): array
{
    $rows = callBitrix('crm.deal.productrows.get', ['id' => $dealId]);
    return is_array($rows) ? $rows : [];
}

function getBitrixContact(string $contactId): array
{
    $contact = callBitrix('crm.contact.get', ['id' => $contactId]);
    return is_array($contact) ? $contact : [];
}

/** Вызов метода Битрикс24. Возвращает result, на ошибке бросает исключение. */
function callBitrix(string $method, array $params)
{
    $response = postJson(B24_URL . $method, $params);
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


// =========================================================================
//  Заказ RetailCRM
// =========================================================================

/** Собирает тело заказа из сделки, её товаров и контакта. */
function buildOrder(string $dealId, array $deal, array $products, array $contact): array
{
    $items = [];
    foreach ($products as $product) {
        // offer не передаём: у товаров с вариантами внешний ID неоднозначен,
        // а productName + initialPrice дают верную сумму в любом случае.
        $items[] = [
            'productName'  => $product['PRODUCT_NAME'],
            'initialPrice' => (float)$product['PRICE'],
            'quantity'     => (float)$product['QUANTITY'],
        ];
    }

    $order = [
        'externalId'      => 'B24-' . $dealId,
        'createdAt'       => date('Y-m-d H:i:s'),
        'firstName'       => (string)($contact['NAME'] ?? ''),
        'lastName'        => (string)($contact['LAST_NAME'] ?? ''),
        'patronymic'      => (string)($contact['SECOND_NAME'] ?? ''),
        'phone'           => (string)($contact['PHONE'][0]['VALUE'] ?? ''),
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

    $address = array_filter([
        'index' => $contact['ADDRESS_POSTAL_CODE'] ?? '',
        'city'  => $contact['ADDRESS_CITY'] ?? '',
        'text'  => $contact['ADDRESS'] ?? '',
    ]);
    if ($address) {
        $order['delivery'] = ['address' => $address];
    }

    return $order;
}

/** POST /api/v5/orders/create */
function createRetailOrder(array $order): array
{
    $order['status'] = ORDER_STATUS;

    return callRetailCrm(CRM_URL . '/api/v5/orders/create', [
        'site'  => CRM_SITE,
        'order' => json_encode($order, JSON_UNESCAPED_UNICODE),
    ]);
}

/** POST /api/v5/orders/{externalId}/edit — статус не трогаем, его ведёт клиент. */
function updateRetailOrder(array $order): array
{
    $url = CRM_URL . '/api/v5/orders/' . rawurlencode($order['externalId']) . '/edit';

    return callRetailCrm($url, [
        'by'    => 'externalId',
        'site'  => CRM_SITE,
        'order' => json_encode($order, JSON_UNESCAPED_UNICODE),
    ]);
}

/** «Заказ уже существует» — не ошибка отправки, а повод перейти на edit. */
function orderAlreadyExists(array $result): bool
{
    return stripos($result['body'], 'already exists') !== false;
}


// =========================================================================
//  Очередь и соответствие «сделка -> заказ»
// =========================================================================

/** Заказ по этой сделке уже создавали? Вернёт строку deal_orders или null. */
function findSentOrder(PDO $pdo, string $dealId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM deal_orders WHERE deal_id = ?');
    $stmt->execute([$dealId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function rememberSentOrder(PDO $pdo, string $dealId, string $externalId, ?int $orderId): void
{
    $now = date('Y-m-d H:i:s');
    $pdo->prepare(
        'INSERT INTO deal_orders (deal_id, external_id, order_id, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?)
         ON CONFLICT(deal_id) DO UPDATE SET order_id = excluded.order_id, updated_at = excluded.updated_at'
    )->execute([$dealId, $externalId, $orderId, $now, $now]);
}

function deleteEvent(PDO $pdo, int $eventId): void
{
    $pdo->prepare('DELETE FROM events_in WHERE id = ?')->execute([$eventId]);
}


// =========================================================================
//  Транспорт и лог
// =========================================================================

/** POST JSON — так разговариваем с Битрикс24. */
function postJson(string $url, array $payload): array
{
    $requestId = bin2hex(random_bytes(4));
    $started   = microtime(true);
    $json      = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    writeLog('REQUEST', "POST $url\n$json", $requestId);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $json,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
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
        writeLog('ERROR', "cURL #$errNo: $error ({$ms} ms)", $requestId);
        return ['ok' => false, 'code' => 0, 'body' => '', 'data' => null, 'error' => $error];
    }

    writeLog('RESPONSE', "HTTP $code ({$ms} ms)\n$body", $requestId);
    $data = json_decode($body, true);

    return [
        'ok'    => $code >= 200 && $code < 300,
        'code'  => $code,
        'body'  => $body,
        'data'  => is_array($data) ? $data : null,
        'error' => null,
    ];
}

/**
 * RetailCRM v5: тело form-urlencoded, ключ в заголовке X-API-KEY.
 * Успех: {"success": true, "id": 123}.
 */
function callRetailCrm(string $url, array $form): array
{
    $requestId = bin2hex(random_bytes(4));
    $started   = microtime(true);

    // В лог — поля тела как есть: order остаётся читаемым JSON, в отличие
    // от urlencoded-строки, которая реально уходит на провод.
    $dump = '';
    foreach ($form as $field => $value) {
        $dump .= $field . '=' . $value . "\n";
    }
    writeLog('CRM REQUEST', "POST $url\n" . rtrim($dump), $requestId);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($form),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'X-API-KEY: ' . CRM_KEY,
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
        writeLog('CRM ERROR', "cURL #$errNo: $error ({$ms} ms)", $requestId);
        return ['ok' => false, 'code' => 0, 'body' => '', 'data' => null, 'error' => $error];
    }

    writeLog('CRM RESPONSE', "HTTP $code ({$ms} ms)\n$body", $requestId);

    $data = json_decode($body, true);
    $ok   = is_array($data) && !empty($data['success']);

    $error = '';
    if (!$ok) {
        $error = is_array($data)
            ? trim(($data['errorMsg'] ?? '') . ' ' . json_encode($data['errors'] ?? [], JSON_UNESCAPED_UNICODE))
            : "HTTP $code: " . substr($body, 0, 200);
    }

    return [
        'ok'    => $ok,
        'code'  => $code,
        'body'  => $body,
        'data'  => is_array($data) ? $data : null,
        'error' => $error,
    ];
}

function writeLog(string $type, string $message, string $id = '--------'): void
{
    $dir = dirname(LOG_FILE);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $line = sprintf("[%s] [%s] %s: %s\n", date('Y-m-d H:i:s'), $id, $type, $message);
    file_put_contents(LOG_FILE, $line, FILE_APPEND | LOCK_EX);
}
