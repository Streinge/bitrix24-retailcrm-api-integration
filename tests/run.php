<?php
/**
 * Тесты без сети и без БД. Проверяют чистые функции нормализации
 * и разбор выгрузок. Запуск:
 *
 *   php tests/run.php
 *   https://.../tests/run.php?secret=RUN_SECRET   (если нет shell)
 *
 * Сетевые вызовы здесь запрещены осознанно: тесты должны быть безопасны
 * для запуска в любой момент, в том числе до согласования с заказчиком.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Env.php';
require_once dirname(__DIR__) . '/src/Normalize.php';
require_once dirname(__DIR__) . '/src/Db.php';

if (PHP_SAPI !== 'cli') {
    Env::load();
    $expected = (string)Env::get('RUN_SECRET', '');
    if ($expected === '' || !hash_equals($expected, (string)($_GET['secret'] ?? ''))) {
        http_response_code(403);
        exit("403 Forbidden\n");
    }
    header('Content-Type: text/plain; charset=utf-8');
}

$passed = 0;
$failed = [];

function check(string $title, $actual, $expected): void
{
    global $passed, $failed;
    $ok = $actual === $expected;
    if ($ok) {
        $passed++;
        echo "  ok   {$title}\n";
    } else {
        $failed[] = $title;
        echo "  FAIL {$title}\n";
        echo '       ожидалось: ' . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n";
        echo '       получено:  ' . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

function section(string $title): void
{
    echo "\n== {$title} ==\n";
}

// ---------------------------------------------------------------- телефоны
section('Normalize::phone');
check('375 без плюса',            Normalize::phone('375296568968'), '+375296568968');
check('375 с плюсом',             Normalize::phone('+375336554926'), '+375336554926');
check('национальный 8 (033)',     Normalize::phone('8 (033) 333-33-03'), '+375333333303');
check('9 цифр без кода страны',   Normalize::phone('296568968'), '+375296568968');
check('пробелы и дефисы',         Normalize::phone(' 375 29 656-89-68 '), '+375296568968');
check('пусто',                    Normalize::phone(''), null);
check('мусор',                    Normalize::phone('нет телефона'), null);
check('слишком короткий',         Normalize::phone('12345'), null);
check('null',                     Normalize::phone(null), null);

// -------------------------------------------------------------------- ФИО
section('Normalize::fio');
check('фамилия и имя',    Normalize::fio('Данильчик Татьяна'),
    ['LAST_NAME' => 'Данильчик', 'NAME' => 'Татьяна', 'SECOND_NAME' => '']);
check('с отчеством',      Normalize::fio('Мелихов Владимир Анатольевич'),
    ['LAST_NAME' => 'Мелихов', 'NAME' => 'Владимир', 'SECOND_NAME' => 'Анатольевич']);
check('двойные пробелы',  Normalize::fio('Голубчиков  Егор   Вячеславович'),
    ['LAST_NAME' => 'Голубчиков', 'NAME' => 'Егор', 'SECOND_NAME' => 'Вячеславович']);
check('одно слово = имя', Normalize::fio('Владимир'),
    ['LAST_NAME' => '', 'NAME' => 'Владимир', 'SECOND_NAME' => '']);
check('ник латиницей',    Normalize::fio('tamants'),
    ['LAST_NAME' => '', 'NAME' => 'tamants', 'SECOND_NAME' => '']);
check('пусто',            Normalize::fio(''),
    ['LAST_NAME' => '', 'NAME' => '', 'SECOND_NAME' => '']);

// ------------------------------------------------------------------- цены
section('Normalize::price');
check('число',              Normalize::price(240), ['price' => 240.0, 'kind' => 'exact']);
check('строка с запятой',   Normalize::price('177,65'), ['price' => 177.65, 'kind' => 'exact']);
check('диапазон min',       Normalize::price('131..220', 'min'), ['price' => 131.0, 'kind' => 'range']);
check('диапазон max',       Normalize::price('131..220', 'max'), ['price' => 220.0, 'kind' => 'range']);
check('диапазон skip',      Normalize::price('131..220', 'skip'), ['price' => null, 'kind' => 'range']);
check('нет цены -> 0',      Normalize::price(null, 'min', 'zero'), ['price' => 0.0, 'kind' => 'empty']);
check('нет цены -> пропуск', Normalize::price(null, 'min', 'skip'), ['price' => null, 'kind' => 'empty']);

// ------------------------------------------------------------------ группы
section('Normalize::groups');
check('несколько групп', Normalize::groups('Anti-age, Все товары, Мозг и энергия'),
    ['Anti-age', 'Все товары', 'Мозг и энергия']);
check('одна группа',     Normalize::groups('Все товары'), ['Все товары']);
check('пусто',           Normalize::groups(''), []);

// ------------------------------------------------- проверки самих выгрузок
section('Целостность goods.json');
$goodsPath = dirname(__DIR__) . '/goods.json';
if (is_readable($goodsPath)) {
    $goods = json_decode((string)file_get_contents($goodsPath), true);
    $items = $goods['items'] ?? [];

    // goods.json — уровень торговых предложений (см. CLAUDE.md §5.1).
    check('уровень выгрузки — предложения', (string)($goods['level'] ?? ''), 'offer');

    $keys = array_map(static function ($i) { return (string)($i['Ключ'] ?? ''); }, $items);
    check('«Ключ» уникален',   count(array_unique($keys)), count($keys));
    check('«Ключ» везде есть', count(array_filter($keys, static function ($v) { return $v === ''; })), 0);

    $noName = array_filter($items, static function ($i) { return trim((string)($i['Название'] ?? '')) === ''; });
    check('«Название» везде есть', count($noName), 0);

    // Внешний ID товара RetailCRM — единственная ниточка к каталогу клиента.
    $noExt = array_filter($items, static function ($i) { return (string)($i['Внешний ID товара'] ?? '') === ''; });
    check('«Внешний ID товара» везде есть', count($noExt), 0);

    // Цену обязаны разобрать для каждой позиции — иначе импорт молча потеряет товар.
    $unparsed = 0;
    $ranges   = 0;
    foreach ($items as $i) {
        $p = Normalize::price($i['Цена продажи'] ?? null, 'min', 'zero');
        if ($p['price'] === null) {
            $unparsed++;
        }
        if ($p['kind'] === 'range') {
            $ranges++;
        }
    }
    check('цена разбирается у всех позиций (стратегия min/zero)', $unparsed, 0);
    // Выгрузка с предложениями обязана содержать конкретные цены, а не диапазоны.
    check('диапазонов цен не осталось', $ranges, 0);

    // Позиция уходит в заказ RetailCRM с offer[externalId] только если у товара
    // ровно одно предложение — иначе привязка неоднозначна (CLAUDE.md §6.2).
    $unique = array_filter($items, static function ($i) { return !empty($i['Однозначный externalId']); });
    check('позиций с однозначным externalId', count($unique) > 0, true);
} else {
    echo "  skip goods.json не найден\n";
}

section('Целостность clients.json');
$clientsPath = dirname(__DIR__) . '/clients.json';
if (is_readable($clientsPath)) {
    $clients = json_decode((string)file_get_contents($clientsPath), true);
    $customers = $clients['customers'] ?? [];

    $bad = [];
    $phones = [];
    foreach ($customers as $c) {
        $p = Normalize::phone((string)($c['phone'] ?? ''));
        if ($p === null) {
            $bad[] = $c['phone'] ?? '?';
        } else {
            $phones[] = $p;
        }
    }
    check('все телефоны нормализуются', $bad, []);
    check('после нормализации телефоны уникальны', count(array_unique($phones)), count($phones));

    $noName = 0;
    foreach ($customers as $c) {
        $fio = Normalize::fio((string)($c['nick_name'] ?? ''));
        if ($fio['NAME'] === '' && $fio['LAST_NAME'] === '') {
            $noName++;
        }
    }
    check('у всех есть имя или фамилия', $noName, 0);
} else {
    echo "  skip clients.json не найден\n";
}

// ------------------------------------------------------- очереди и БД (SQLite)
section('БД и очереди');
if (!extension_loaded('pdo_sqlite')) {
    echo "  skip pdo_sqlite не подключён в этой сборке PHP\n";
    echo "       (для проверки: php -d extension=php_pdo_sqlite.dll tests/run.php)\n";
} else {
    $dbFile = sys_get_temp_dir() . '/rcrm_b24_test_' . getmypid() . '.sqlite';
    @unlink($dbFile);

    $db = Db::instance($dbFile);
    $db->migrate();

    $tables = $db->tables();
    check('схема создаёт все таблицы',
        array_values(array_intersect($tables, ['clients', 'entity_map', 'orders_in', 'events_in', 'deals_out', 'orders_out', 'kv', 'runs'])),
        ['clients', 'deals_out', 'entity_map', 'events_in', 'kv', 'orders_in', 'orders_out', 'runs']);

    check('повторная миграция не ломает БД', (function () use ($db) {
        $db->migrate();
        return true;
    })(), true);

    // --- клиент
    $now = Db::now();
    $clientId = $db->insert('clients', [
        'code' => 'testshop', 'title' => 'Тест', 'active' => 1,
        'crm_url' => 'https://test.retailcrm.ru', 'crm_api_key' => 'key', 'crm_site' => 'testshop',
        'b24_url' => 'https://portal/rest/1/', 'b24_token' => 'tok', 'b24_app_token' => 'apptok',
        'b24_category_id' => null,
        'settings' => json_encode(['b24_member_id' => 'member123']),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    check('клиент ищется по коду', (int)($db->clientByCode('testshop')['id'] ?? 0), $clientId);
    check('клиент ищется по member_id портала', (int)($db->clientByMemberId('member123')['id'] ?? 0), $clientId);
    check('несуществующий клиент -> null', $db->clientByCode('нет-такого'), null);

    // --- дедупликация вебхуков
    $makeEvent = static function (string $ts) use ($db, $clientId, $now) {
        return $db->insert('events_in', [
            'client_id' => $clientId, 'event' => 'ONCRMDEALUPDATE', 'entity_id' => '1611',
            'ts' => $ts, 'member_id' => 'member123', 'domain' => 'portal', 'token_ok' => 1,
            'raw' => '{}', 'remote_ip' => '1.2.3.4', 'status' => 'new',
            'created_at' => $now, 'updated_at' => $now,
        ]);
    };
    $makeEvent('1787226848');
    $duplicateRejected = false;
    try {
        $makeEvent('1787226848');       // тот же портал, событие, сделка и ts
    } catch (PDOException $e) {
        $duplicateRejected = strpos($e->getMessage(), 'UNIQUE') !== false;
    }
    check('повторная доставка того же вебхука отбивается индексом', $duplicateRejected, true);

    $makeEvent('1787226999');           // то же событие, но другой ts — это новое изменение
    check('другое изменение той же сделки принимается',
        (int)$db->one('SELECT COUNT(*) c FROM events_in')['c'], 2);

    // --- очередь: захват пачки
    $claimed = $db->claim('events_in', $clientId, 10, 300, 5);
    check('claim забирает обе записи', count($claimed), 2);
    check('claim ставит статус processing',
        (int)$db->one("SELECT COUNT(*) c FROM events_in WHERE status = 'processing'")['c'], 2);
    check('claim инкрементит попытки',
        (int)$db->one('SELECT MIN(attempts) a FROM events_in')['a'], 1);
    check('повторный claim ничего не отдаёт (записи заблокированы)',
        count($db->claim('events_in', $clientId, 10, 300, 5)), 0);

    // --- завершение обработки
    $first = $claimed[0]['id'];
    $second = $claimed[1]['id'];
    $db->markDone('events_in', (int)$first);
    check('markDone переводит в done',
        $db->one('SELECT status FROM events_in WHERE id = ?', [$first])['status'], 'done');

    $db->markFailed('events_in', (int)$second, 'тестовая ошибка', 5);
    check('ошибка до лимита попыток возвращает в очередь',
        $db->one('SELECT status FROM events_in WHERE id = ?', [$second])['status'], 'new');

    $db->exec('UPDATE events_in SET attempts = 5 WHERE id = ?', [$second]);
    $db->markFailed('events_in', (int)$second, 'тестовая ошибка', 5);
    check('исчерпание попыток переводит в error',
        $db->one('SELECT status FROM events_in WHERE id = ?', [$second])['status'], 'error');
    check('запись в error больше не попадает в claim',
        count($db->claim('events_in', $clientId, 10, 300, 5)), 0);

    // --- зависшая запись возвращается в работу по TTL
    $db->exec("UPDATE events_in SET status = 'processing', attempts = 0, locked_at = ? WHERE id = ?",
        [date('Y-m-d H:i:s', time() - 3600), $first]);
    check('зависшая processing-запись подхватывается после TTL',
        count($db->claim('events_in', $clientId, 10, 300, 5)), 1);

    // --- соответствия сущностей
    $db->mapSave($clientId, 'customer', ['b24_id' => 501, 'match_key' => '+375296568968']);
    check('соответствие ищется по телефону',
        (int)$db->mapFind($clientId, 'customer', ['match_key' => '+375296568968'])['b24_id'], 501);

    $db->mapSave($clientId, 'customer', ['b24_id' => 501, 'crm_id' => 9001]);
    check('повторное сохранение обновляет, а не дублирует',
        (int)$db->one("SELECT COUNT(*) c FROM entity_map WHERE kind = 'customer'")['c'], 1);
    check('внутренний ID RetailCRM дописался',
        (int)$db->mapFind($clientId, 'customer', ['b24_id' => 501])['crm_id'], 9001);

    // --- kv
    $db->kvSet($clientId, 'orders_since_id', '12345');
    check('kv сохраняет значение', $db->kvGet($clientId, 'orders_since_id'), '12345');
    $db->kvSet($clientId, 'orders_since_id', '12400');
    check('kv перезаписывает значение', $db->kvGet($clientId, 'orders_since_id'), '12400');
    check('kv отдаёт значение по умолчанию', $db->kvGet($clientId, 'нет-ключа', 'default'), 'default');

    unset($db);
    @unlink($dbFile);
    @unlink($dbFile . '-wal');
    @unlink($dbFile . '-shm');
}

// ------------------------------------------------------------------- итог
echo "\n" . str_repeat('-', 60) . "\n";
if ($failed) {
    echo sprintf("ПРОВАЛЕНО %d из %d\n", count($failed), count($failed) + $passed);
    foreach ($failed as $t) {
        echo '  - ' . $t . "\n";
    }
    exit(1);
}
echo sprintf("ВСЕ ТЕСТЫ ПРОЙДЕНЫ: %d\n", $passed);
exit(0);
