<?php
/**
 * Импорт каталога RetailCRM (goods.json) в товары Битрикс24.
 *
 * По умолчанию — DRY-RUN: только показывает план, ничего не пишет.
 * Запись включается флагом --apply (CLI) или &apply=1 (HTTP).
 *
 *   php tools/import_goods.php                 — план
 *   php tools/import_goods.php --limit=5       — план по первым 5 позициям
 *   php tools/import_goods.php --apply         — запись в Битрикс24
 *   php tools/import_goods.php --apply --limit=3
 *
 * ВАЖНО: goods.json — уровень ТОРГОВЫХ ПРЕДЛОЖЕНИЙ (112 строк, 86 товаров).
 * В Битрикс24 вариантов товара нет, поэтому каждое предложение = отдельный товар.
 *
 * Идемпотентность: ключ — XML_ID = <префикс><Ключ>, где «Ключ» = SKU-<Артикул>
 * (артикулы уникальны), а для двух строк без артикула — EXT-<Внешний ID товара>.
 * Внешнего ID самих предложений выгрузка не содержит — см. CLAUDE.md §5.1.
 * Сопоставление по названию НЕ используется — в выгрузке есть товар-тёзка.
 */

require_once __DIR__ . '/_bootstrap.php';

Runner::boot('import_goods');

$apply       = Runner::isApply();
$limit       = (int)Runner::opt('limit', '0');
$catalogId   = Env::get('B24_CATALOG_ID');
$sectionId   = Env::get('B24_PRODUCT_SECTION_ID');
$currency    = (string)Env::get('B24_CURRENCY', 'BYN');
$xmlPrefix   = (string)Env::get('B24_PRODUCT_XMLID_PREFIX', 'RCRM-');
$rangeMode   = (string)Env::get('PRICE_RANGE_STRATEGY', 'min');
$emptyMode   = (string)Env::get('PRICE_EMPTY_STRATEGY', 'zero');

Runner::header('ИМПОРТ ТОВАРОВ RetailCRM -> Битрикс24' . ($apply ? '  [РЕЖИМ ЗАПИСИ]' : '  [DRY-RUN, ничего не пишем]'));
Runner::out('каталог (CATALOG_ID):     ' . ($catalogId ?: 'по умолчанию'));
Runner::out('раздел (SECTION_ID):      ' . ($sectionId ?: 'корневой'));
Runner::out('валюта:                   ' . $currency);
Runner::out('префикс XML_ID:           ' . $xmlPrefix);
Runner::out('цена-диапазон:            ' . $rangeMode);
Runner::out('цена отсутствует:         ' . $emptyMode);

$source = Runner::readJson('goods.json');
$items = $source['items'] ?? [];
Runner::out('уровень выгрузки:         ' . (string)($source['level'] ?? 'product'));
Runner::out('предложений в goods.json: ' . count($items));
Runner::out('товаров (карточек):       ' . (string)($source['products_total'] ?? '?'));

if ($limit > 0) {
    $items = array_slice($items, 0, $limit);
    Runner::out('ограничение --limit:      ' . $limit);
}

$b24 = Runner::bitrix();

// --- Забираем существующие товары одним проходом ---------------------------
Runner::out('');
Runner::out('Читаем существующие товары Битрикс24...');
$existing = [];
try {
    $rows = $b24->listAll('crm.product.list', [
        'order'  => ['ID' => 'ASC'],
        'select' => ['ID', 'NAME', 'XML_ID', 'PRICE', 'CURRENCY_ID', 'SECTION_ID', 'CATALOG_ID', 'ACTIVE'],
    ], 5000);
    foreach ($rows as $row) {
        $xml = (string)($row['XML_ID'] ?? '');
        if ($xml !== '') {
            $existing[$xml] = $row;
        }
    }
    Runner::out('  получено товаров: ' . count($rows) . ', из них с XML_ID: ' . count($existing));
} catch (Throwable $e) {
    Runner::out('  ОШИБКА чтения товаров: ' . $e->getMessage());
    Runner::out('  Дальше идти нельзя: без списка существующих товаров импорт создаст дубли.');
    Runner::saveReport();
    exit(1);
}

// --- Разбираем план --------------------------------------------------------
$plan = ['create' => [], 'update' => [], 'skip' => [], 'warn' => []];
$seenXml = [];

foreach ($items as $item) {
    $key        = trim((string)($item['Ключ'] ?? ''));
    $name       = trim((string)($item['Название'] ?? ''));
    $article    = $item['Артикул'] ?? null;
    $variant    = (string)($item['Вариант'] ?? '');
    $externalId = (string)($item['Внешний ID товара'] ?? '');
    $groups     = Normalize::groups($item['Группа'] ?? '');
    $active     = ((string)($item['Активность'] ?? '1')) === '1' ? 'Y' : 'N';

    if ($key === '' || $name === '') {
        $plan['skip'][] = ['reason' => 'нет «Ключ» или «Название»', 'item' => $item];
        continue;
    }

    $xmlId = $xmlPrefix . $key;
    if (isset($seenXml[$xmlId])) {
        $plan['skip'][] = ['reason' => 'дубль ключа внутри файла', 'xml_id' => $xmlId, 'name' => $name];
        continue;
    }
    $seenXml[$xmlId] = true;

    $priceInfo = Normalize::price($item['Цена продажи'] ?? null, $rangeMode, $emptyMode);

    if ($priceInfo['kind'] === 'range') {
        $plan['warn'][] = sprintf(
            'диапазон цен «%s» -> взяли %s (%s): %s [ext %s]',
            (string)$item['Цена продажи'],
            $priceInfo['price'] === null ? 'ПРОПУСК' : (string)$priceInfo['price'],
            $rangeMode,
            $name,
            $key
        );
    }
    if ($priceInfo['kind'] === 'empty') {
        $plan['warn'][] = sprintf(
            'нет цены -> %s: %s [ext %s]',
            $priceInfo['price'] === null ? 'ПРОПУСК' : '0',
            $name,
            $key
        );
    }

    if ($priceInfo['price'] === null) {
        $plan['skip'][] = ['reason' => 'цена не определена (' . $priceInfo['kind'] . ')', 'xml_id' => $xmlId, 'name' => $name];
        continue;
    }

    $description = 'Импортировано из RetailCRM' . "\n"
        . 'Ключ: ' . $key . "\n"
        . ($article !== null && $article !== '' ? 'Артикул: ' . $article . "\n" : '')
        . ($variant !== '' ? 'Вариант: ' . $variant . "\n" : '')
        . ($externalId !== '' ? 'Внешний ID товара RetailCRM: ' . $externalId . "\n" : '')
        . ($groups ? 'Группы: ' . implode(', ', $groups) . "\n" : '');

    $fields = [
        'NAME'             => $name,
        'XML_ID'           => $xmlId,
        'PRICE'            => $priceInfo['price'],
        'CURRENCY_ID'      => $currency,
        'ACTIVE'           => $active,
        'DESCRIPTION'      => trim($description),
        'DESCRIPTION_TYPE' => 'text',
    ];
    if ($catalogId !== null && $catalogId !== '') {
        $fields['CATALOG_ID'] = (int)$catalogId;
    }
    if ($sectionId !== null && $sectionId !== '') {
        $fields['SECTION_ID'] = (int)$sectionId;
    }

    if (isset($existing[$xmlId])) {
        $current = $existing[$xmlId];
        $diff = [];
        if (trim((string)$current['NAME']) !== $name) {
            $diff['NAME'] = [(string)$current['NAME'], $name];
        }
        if (abs((float)$current['PRICE'] - (float)$priceInfo['price']) > 0.001) {
            $diff['PRICE'] = [(string)$current['PRICE'], (string)$priceInfo['price']];
        }
        if ((string)$current['ACTIVE'] !== $active) {
            $diff['ACTIVE'] = [(string)$current['ACTIVE'], $active];
        }

        $plan['update'][] = [
            'id'     => (int)$current['ID'],
            'xml_id' => $xmlId,
            'name'   => $name,
            'fields' => $fields,
            'diff'   => $diff,
        ];
    } else {
        $plan['create'][] = [
            'xml_id' => $xmlId,
            'name'   => $name,
            'fields' => $fields,
        ];
    }
}

// --- Показываем план -------------------------------------------------------
Runner::out('');
Runner::out('--- ПЛАН ---');
Runner::out(sprintf('создать: %d | обновить: %d | пропустить: %d | предупреждений: %d',
    count($plan['create']), count($plan['update']), count($plan['skip']), count($plan['warn'])));

Runner::out('');
Runner::out('СОЗДАТЬ:');
foreach ($plan['create'] as $row) {
    Runner::out(sprintf('  + %-14s %-9s %s', $row['xml_id'], $row['fields']['PRICE'] . ' ' . $currency, $row['name']));
}

Runner::out('');
Runner::out('ОБНОВИТЬ:');
foreach ($plan['update'] as $row) {
    $changes = [];
    foreach ($row['diff'] as $field => $pair) {
        $changes[] = $field . ': ' . $pair[0] . ' -> ' . $pair[1];
    }
    Runner::out(sprintf('  ~ ID=%-6s %-14s %s%s',
        $row['id'], $row['xml_id'], $row['name'],
        $changes ? '  [' . implode('; ', $changes) . ']' : '  [без изменений]'));
}

if ($plan['skip']) {
    Runner::out('');
    Runner::out('ПРОПУЩЕНО:');
    foreach ($plan['skip'] as $row) {
        Runner::out(sprintf('  - %-40s %s', $row['name'] ?? '?', $row['reason']));
    }
}

if ($plan['warn']) {
    Runner::out('');
    Runner::out('ТРЕБУЕТ ВНИМАНИЯ:');
    foreach ($plan['warn'] as $line) {
        Runner::out('  ! ' . $line);
    }
}

// --- Запись ----------------------------------------------------------------
$map = [];
foreach ($plan['update'] as $row) {
    $map[$row['xml_id']] = $row['id'];
}

if (!$apply) {
    Runner::out('');
    Runner::out('DRY-RUN: в Битрикс24 ничего не записано.');
    Runner::out('Для записи запустить с --apply (CLI) или &apply=1 (HTTP).');
    Runner::out('Вызовов REST: ' . $b24->callCount);
    Runner::out('Отчёт: ' . Runner::saveReport(['plan' => $plan, 'map' => $map]));
    exit(0);
}

Runner::out('');
Runner::out('--- ЗАПИСЬ В БИТРИКС24 ---');
$created = $updated = $failed = 0;

foreach ($plan['create'] as $row) {
    try {
        $id = $b24->call('crm.product.add', ['fields' => $row['fields']]);
        $map[$row['xml_id']] = (int)$id;
        $created++;
        Runner::out(sprintf('  создан ID=%-6s %-14s %s', $id, $row['xml_id'], $row['name']));
    } catch (Throwable $e) {
        $failed++;
        Runner::out(sprintf('  ОШИБКА создания %s (%s): %s', $row['xml_id'], $row['name'], $e->getMessage()));
    }
}

foreach ($plan['update'] as $row) {
    if (!$row['diff']) {
        continue; // Нечего менять — не тратим лимит запросов.
    }
    try {
        $b24->call('crm.product.update', ['id' => $row['id'], 'fields' => $row['fields']]);
        $updated++;
        Runner::out(sprintf('  обновлён ID=%-6s %-14s %s', $row['id'], $row['xml_id'], $row['name']));
    } catch (Throwable $e) {
        $failed++;
        Runner::out(sprintf('  ОШИБКА обновления ID=%s (%s): %s', $row['id'], $row['name'], $e->getMessage()));
    }
}

Runner::out('');
Runner::out(sprintf('ИТОГО: создано %d, обновлено %d, ошибок %d', $created, $updated, $failed));
Runner::out('Вызовов REST: ' . $b24->callCount);

// Карта соответствия «Внешний ID RetailCRM -> ID товара Битрикс24»
// понадобится воркеру, который собирает товарные строки сделки.
$mapPath = dirname(__DIR__) . '/var/goods_map.json';
@file_put_contents($mapPath, json_encode($map, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
Runner::out('Карта товаров: ' . $mapPath);
Runner::out('Отчёт: ' . Runner::saveReport(['plan' => $plan, 'map' => $map]));
