<?php
/**
 * Сделка колцентра (Битрикс24) -> заказ клиента (RetailCRM).
 * Крон раз в минуту: php /path/workerPushOrders.php
 *
 * Берём из events_in всё подряд, по каждому событию:
 *   чужая воронка          -> удаляем событие;
 *   сделку ещё не отправляли -> создаём заказ, запоминаем в deal_orders;
 *   уже отправляли          -> правим заказ;
 *   ошибка                  -> оставляем событие до следующей попытки,
 *                              всего попыток MAX_ATTEMPTS, паузы RETRY_DELAYS.
 *
 * Соответствие «сделка -> заказ» лежит в таблице deal_orders: по ней и решаем,
 * создавать заказ или править. Внешний ID заказа — B24-<id сделки>.
 *
 * Колцентр — источник правды: в заказ уходит и состав товаров сделки целиком,
 * и статус, полученный из её стадии (таблица B24_STAGE_TO_CRM_STATUS в конфиге).
 */

const MAX_SECONDS  = 50;      // крон раз в минуту, уходим раньше следующего запуска
const BATCH        = 10;      // событий за проход
const MAX_ATTEMPTS = 5;       // после стольких неудач событие выбрасывается, причина в логе
const THROTTLE_US  = 500000;  // 0.5 сек между вызовами Битрикс24 = 2 запроса/сек
const ORDER_STATUS = 'new';   // статус заказа, если стадия сделки не в таблице соответствия

// Лог воркера: public/logs/worker4.log, worker5.log и так далее.
// Как только текущий файл дорос до LOG_MAX_BYTES, пишем в следующий по номеру.
// LOG_INDEX — нижняя граница нумерации: если в каталоге уже лежат файлы
// с бОльшим номером, воркер начинает с самого старшего из них. Руками
// LOG_INDEX трогать не нужно.
const LOG_INDEX     = 6;

// Лимит на файл. Размер спрашивается у файловой системы ПЕРЕД КАЖДОЙ записью:
// дорос до лимита — строка уходит уже в следующий по номеру файл.
const LOG_MAX_BYTES = 1024 * 1024;   // 1 МБ

// Пауза перед следующей попыткой: после 1-й неудачи 1 минута, после 2-й 10 минут,
// после 3-й час, после 4-й три часа. Если проблема на стороне RetailCRM,
// событие переживёт её, а не сгорит за пять минут подряд идущих попыток.
const RETRY_DELAYS = [60, 600, 3600, 10800];

$startedAt = microtime(true);
$config    = require __DIR__ . '/config.php';

define('LOG_DIR',    __DIR__ . '/public/logs');
define('B24_URL',    rtrim($config['URL_INCOMING_BITRIX'], '/') . '/');
define('CRM_URL',    rtrim($config['URL_RETAILCRM'], '/'));
define('CRM_KEY',    $config['API_KEY_RETAILCRM']);
define('CRM_SITE',   $config['RETAILCRM_SITE']);
define('OUR_FUNNEL', (string)$config['B24_DEAL_CATEGORY_ID']);

// «Стадия сделки Битрикс24 -> статус заказа RetailCRM» из конфига,
// строка вида «C17:NEW:new,C17:WON:client-confirmed».
$stageToStatus = [];

foreach (explode(',', (string)($config['B24_STAGE_TO_CRM_STATUS'] ?? '')) as $pair) {
    // Разделитель — последнее двоеточие: в самом STAGE_ID оно тоже есть.
    $pair   = trim($pair);
    $at     = strrpos($pair, ':');
    $status = $at === false ? '' : trim(substr($pair, $at + 1));

    // Значение уходит в заказ как есть. Пустое (у стадии нет соответствия) —
    // единственный случай, когда статус не шлём.
    if ($status !== '') {
        $stageToStatus[substr($pair, 0, $at)] = $status;
    }
}
define('STAGE_TO_STATUS', $stageToStatus);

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
        deal_id      TEXT PRIMARY KEY,
        external_id  TEXT NOT NULL,
        order_id     INTEGER,
        order_number TEXT,
        response     TEXT,
        created_at   TEXT NOT NULL,
        updated_at   TEXT NOT NULL
    )'
);

// Таблица могла остаться от прошлой версии скрипта — дополняем её колонками.
$existing = array_column($pdo->query('PRAGMA table_info(deal_orders)')->fetchAll(), 'name');
foreach (['order_number', 'response'] as $column) {
    if (!in_array($column, $existing, true)) {
        $pdo->exec('ALTER TABLE deal_orders ADD COLUMN ' . $column . ' TEXT');
    }
}

// Берём события, у которых пауза после прошлой неудачи уже вышла.
// updated_at пишет PHP в местном времени сервера, поэтому и «сейчас» берём оттуда же,
// а не sqlite-шный datetime('now') — он в UTC, и сравнение было бы кривым.
$delayCases = '';
foreach (RETRY_DELAYS as $i => $seconds) {
    $delayCases .= ' WHEN ' . ($i + 1) . ' THEN ' . $seconds;
}
$select = $pdo->prepare(
    "SELECT * FROM events_in
      WHERE attempts = 0
         OR datetime(updated_at, '+' || (CASE attempts$delayCases ELSE 0 END) || ' seconds') <= ?
      ORDER BY id LIMIT " . BATCH
);
$select->execute([date('Y-m-d H:i:s')]);
$events = $select->fetchAll();

// В лог пишем, только когда есть что обрабатывать: крон дёргает воркер раз
// в минуту, и строка о пустом запуске давала бы 1440 записей в сутки.
// В терминал печатаем всегда — при ручном запуске нужно видеть, что скрипт живой.
if ($events) {
    writeLog('RUN', 'start: sobytiy v pachke ' . count($events));
}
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
            //writeLog('SKIP', "sdelka $dealId: voronka $funnel, nasha " . OUR_FUNNEL . ' - sobytie udaleno');
            echo "  UDALENO: chuzhaya voronka $funnel\n";
            continue;
        }

        writeLog('OK', "sdelka $dealId nasha - obrabativaem");

        $products = getBitrixDealProducts($dealId);
        $contact  = empty($deal['CONTACT_ID']) ? [] : getBitrixContact((string)$deal['CONTACT_ID']);
        $comments = getBitrixDealComments($dealId);
        $order    = buildOrder($dealId, $deal, $products, $contact, $comments);

        // Отправляли эту сделку раньше — правим заказ, нет — создаём.
        $isCreate = findSentOrder($pdo, $dealId) === null;
        $result   = $isCreate ? createRetailOrder($order) : updateRetailOrder($order);

        // Заказ в RetailCRM есть, а у нас записи о нём нет (первый запуск после
        // потери базы, ручное создание). Правим вместо повторного создания —
        // иначе событие вечно висело бы с «Order already exists».
        if (!$result['ok'] && $isCreate && orderAlreadyExists($result)) {
            echo "  zakaz uzhe est v RetailCRM, pravim\n";
            $isCreate = false;
            $result   = updateRetailOrder($order);
        }

        if (!$result['ok']) {
            throw new RuntimeException('RetailCRM: ' . $result['error']);
        }

        $orderId = $result['data']['id'] ?? null;
        rememberSentOrder($pdo, $dealId, $order['externalId'], $result, $isCreate);
        deleteEvent($pdo, $eventId);

        $sent++;
        $what = $isCreate ? 'sozdan' : 'obnovlen';
        writeLog('OK', "sdelka $dealId: zakaz $what, RetailCRM id " . ($orderId ?: '?')
            . ", externalId {$order['externalId']}, pozitsiy " . count($order['items'] ?? []));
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

if ($sent !== 0) {
    $total   = "otpravleno $sent, oshibok $failed, udaleno chuzhih $dropped, {$elapsed} sek";
    //writeLog('RUN', 'konets: ' . $total);
    echo "\nITOGO: $total\n";
}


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

/**
 * Комментарии таймлайна сделки одной строкой: от самого раннего к самому
 * позднему, разделитель — «|». Метод отдаёт их в обратном порядке (CREATED DESC),
 * поэтому список переворачиваем. Пустые комментарии (запись только с файлом)
 * пропускаем, иначе в строке появлялись бы «||».
 */
function getBitrixDealComments(string $dealId): string
{
    $rows = callBitrix('crm.timeline.comment.list', [
        'filter' => [
            'ENTITY_ID'   => (int)$dealId,
            'ENTITY_TYPE' => 'deal',
        ],
        'select' => ['ID', 'CREATED', 'AUTHOR_ID', 'COMMENT', 'FILES'],
        'order'  => ['CREATED' => 'DESC'],
    ]);

    if (!is_array($rows)) {
        return '';
    }

    $comments = [];
    foreach (array_reverse($rows) as $row) {
        $text = trim((string)($row['COMMENT'] ?? ''));
        if ($text !== '') {
            $comments[] = $text;
        }
    }

    return implode('|', $comments);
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

/** Собирает тело заказа из сделки, её товаров, контакта и комментариев таймлайна. */
function buildOrder(string $dealId, array $deal, array $products, array $contact, string $comments): array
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
        'firstName'       => (string)($contact['NAME'] ?? ''),
        'lastName'        => (string)($contact['LAST_NAME'] ?? ''),
        'patronymic'      => (string)($contact['SECOND_NAME'] ?? ''),
        'phone'           => (string)($contact['PHONE'][0]['VALUE'] ?? ''),
        'email'           => (string)($contact['EMAIL'][0]['VALUE'] ?? ''),
        'customerComment' => $comments,
        'managerComment'  => $comments,
        // Состав заказа всегда берём из сделки целиком: колцентр — источник
        // правды. Убрали товар из сделки — он должен уйти и из заказа,
        // а RetailCRM удаляет всё, чего нет в items.
        'items'           => $items,
    ];

    // Статус заказа ведёт колцентр: стадия сделки -> статус RetailCRM (config.php).
    $stage = (string)($deal['STAGE_ID'] ?? '');

    // Если заказ подтвержден то по правилам перемещения надо товар передавать в статус в резерве.
    // Иначе возвращается ошибка про циклическую смену статусов.
    if (STAGE_TO_STATUS[$stage] === "podtverzhden") {
        foreach ($order['items'] as $item) {
            $item['status'] = "in-reserve";
        }
    }

    if (isset(STAGE_TO_STATUS[$stage])) {
        $order['status'] = STAGE_TO_STATUS[$stage];
        echo '  status zakaza: ' . STAGE_TO_STATUS[$stage] . " (stadiya $stage)\n";
    } else {
        //writeLog('WARN', "sdelka $dealId: stadiya '$stage' ne v B24_STAGE_TO_CRM_STATUS - status ne menyaem");
        echo "  VNIMANIE: stadiya '$stage' ne v tablitse sootvetstviya, status ne menyaem\n";
    }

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
    // Дату создания ставим один раз: при редактировании её не шлём, иначе
    // каждое изменение сделки сдвигало бы дату создания заказа.
    $order['createdAt'] = date('Y-m-d H:i:s');
    // Стадия не опозналась — новый заказ всё равно должен иметь статус.
    $order['status']    = $order['status'] ?? ORDER_STATUS;

    return callRetailCrm(CRM_URL . '/api/v5/orders/create', [
        'site'  => CRM_SITE,
        'order' => json_encode($order, JSON_UNESCAPED_UNICODE),
    ]);
}

/** POST /api/v5/orders/{externalId}/edit — состав и статус приезжают из сделки. */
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

/**
 * Запоминает соответствие «сделка -> заказ».
 *
 * Ответ RetailCRM кладём строкой в response, но ТОЛЬКО с создания заказа:
 * в нём id и номер заказа, карточка покупателя с адресом и сегментами,
 * менеджер, валюта — разбирать это будем на следующих этапах. Что возвращает
 * edit, мы ещё не смотрели, поэтому сохранённый ответ им не перезаписываем.
 *
 * COALESCE делает ровно это: NULL из редактирования не затирает то,
 * что уже лежит в строке.
 */
function rememberSentOrder(PDO $pdo, string $dealId, string $externalId, array $result, bool $isCreate): void
{
    $orderId  = $result['data']['id'] ?? null;
    $number   = $result['data']['order']['number'] ?? null;
    $response = $isCreate ? $result['body'] : null;
    $now      = date('Y-m-d H:i:s');

    $pdo->prepare(
        'INSERT INTO deal_orders (deal_id, external_id, order_id, order_number, response, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON CONFLICT(deal_id) DO UPDATE SET
             order_id     = COALESCE(excluded.order_id, deal_orders.order_id),
             order_number = COALESCE(excluded.order_number, deal_orders.order_number),
             response     = COALESCE(excluded.response, deal_orders.response),
             updated_at   = excluded.updated_at'
    )->execute([$dealId, $externalId, $orderId, $number, $response, $now, $now]);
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

/**
 * Есть ли такой файл. Спрашиваем список каталога, а не stat().
 *
 * file_exists() и filesize() — обе поверх stat(), и на файле, размер которого
 * не помещается в тип этой сборки PHP, обе врут: filesize() отдаёт false,
 * а file_exists() — false, будто файла нет вовсе. Второе опаснее первого:
 * «файла нет» для воркера значит «размер 0», и он спокойно дописывает
 * в переполненный лог, сколько бы там ни было гигабайт. Именно так лимит
 * и переставал работать. Чтение каталога stat не делает и такому не подвержено.
 */
function logFileExists(string $path): bool
{
    $names = @scandir(dirname($path));

    return is_array($names) && in_array(basename($path), $names, true);
}

/**
 * Размер файла лога в байтах.
 *
 * Всё, что не похоже на нормальное число, при существующем файле трактуем как
 * «файл заведомо больше лимита»: вернём LOG_MAX_BYTES, и вызывающий уйдёт
 * на следующий номер. Сравнение «false < LOG_MAX_BYTES» в PHP истинно —
 * поэтому сырой ответ filesize() наружу не отдаём.
 */
function logFileSize(string $path): int
{
    if (!logFileExists($path)) {
        return 0;
    }

    clearstatcache(true, $path);
    $bytes = @filesize($path);

    return (is_int($bytes) && $bytes >= 0) ? $bytes : LOG_MAX_BYTES;
}

/**
 * С какого номера начинать поиск файла для записи: с самого старшего
 * worker<N>.log, который уже лежит в каталоге, но не ниже LOG_INDEX.
 *
 * Зачем: во-первых, не стучимся stat-ом в десятки заполненных файлов на
 * каждом запуске крона; во-вторых, забытый в коде LOG_INDEX не отправит
 * воркер писать в старый файл, который уже давно переполнен.
 */
function logStartIndex(): int
{
    $index = LOG_INDEX;
    $names = @scandir(LOG_DIR);

    if (is_array($names)) {
        foreach ($names as $name) {
            if (preg_match('/^worker(\d+)\.log$/', $name, $m) && (int)$m[1] > $index) {
                $index = (int)$m[1];
            }
        }
    }

    return $index;
}

/**
 * Первая строка нового файла лога: кто его начал, какая у PHP разрядность
 * и что он думает о размере предыдущего файла. Если ротация снова сработает
 * не так, разбираться не придётся — ответ будет прямо в начале файла.
 * Пишется только в пустой файл, на объём лога не влияет.
 *
 * Возвращает, сколько байт записала.
 */
function logHeader(string $file, string $previous, int $size): int
{
    if ($size !== 0) {
        return 0;
    }

    $note = 'nachat ' . basename($file) . ', PHP_INT_SIZE ' . PHP_INT_SIZE
        . ', limit ' . LOG_MAX_BYTES . ' bayt';

    if ($previous !== '') {
        $note .= '; predydushchiy ' . basename($previous)
            . ', filesize() = ' . var_export(@filesize($previous), true)
            . ', file_exists() = ' . var_export(@file_exists($previous), true);
    }

    $line = sprintf("[%s] [--------] LOG: %s\n", date('Y-m-d H:i:s'), $note);
    file_put_contents($file, $line, FILE_APPEND | LOCK_EX);

    return strlen($line);
}

/**
 * В какой файл писать строку длиной $length байт: worker<N>.log, пока
 * он меньше LOG_MAX_BYTES, дальше следующий по номеру.
 *
 * Размер спрашивается у файловой системы перед КАЖДОЙ записью (в logFileSize()
 * стоит clearstatcache, иначе PHP отдавал бы размер, запомненный при первом
 * обращении). Счётчика в памяти нет намеренно: он врёт, если файл трогали
 * снаружи — например, почистили или подменили между запусками крона.
 *
 * В памяти держим только номер файла, и то как отправную точку поиска:
 * стучаться stat-ом в десяток заполненных файлов на каждой строке не нужно.
 */
function logFile(int $length): string
{
    static $index = 0;

    if ($index === 0) {
        if (!is_dir(LOG_DIR)) {
            mkdir(LOG_DIR, 0775, true);
        }
        $index = logStartIndex();
    }

    // Цикл, а не одна проверка: подряд может стоять сколько угодно
    // уже заполненных файлов.
    $previous = '';
    while (true) {
        $file  = LOG_DIR . '/worker' . $index . '.log';
        $size  = logFileSize($file);

        $empty = $size === 0;
        $size += logHeader($file, $previous, $size);

        // Условие «$empty»: строка длиннее лимита не влезет ни в какой файл,
        // и без этой оговорки воркер плодил бы пустые файлы до бесконечности.
        // Лучше одна строка сверх лимита, чем зависший цикл.
        if ($size + $length <= LOG_MAX_BYTES || $empty) {
            return $file;
        }

        $previous = $file;
        $index++;
    }
}

function writeLog(string $type, string $message, string $id = '--------'): void
{
    $line = sprintf("[%s] [%s] %s: %s\n", date('Y-m-d H:i:s'), $id, $type, $message);
    file_put_contents(logFile(strlen($line)), $line, FILE_APPEND | LOCK_EX);
}
