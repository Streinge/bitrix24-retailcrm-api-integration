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

    $extIds = array_map(static function ($i) { return (string)($i['Внешний ID'] ?? ''); }, $items);
    check('«Внешний ID» уникален',   count(array_unique($extIds)), count($extIds));
    check('«Внешний ID» везде есть', count(array_filter($extIds, static function ($v) { return $v === ''; })), 0);

    $noName = array_filter($items, static function ($i) { return trim((string)($i['Название'] ?? '')) === ''; });
    check('«Название» везде есть', count($noName), 0);

    // Цену обязаны разобрать для каждой позиции — иначе импорт молча потеряет товар.
    $unparsed = 0;
    foreach ($items as $i) {
        $p = Normalize::price($i['Цена продажи'] ?? null, 'min', 'zero');
        if ($p['price'] === null) {
            $unparsed++;
        }
    }
    check('цена разбирается у всех позиций (стратегия min/zero)', $unparsed, 0);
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
