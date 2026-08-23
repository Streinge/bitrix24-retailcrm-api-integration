<?php
/**
 * Разведка портала Битрикс24. ТОЛЬКО ЧТЕНИЕ — ничего не создаёт и не меняет.
 *
 * Отвечает на вопрос «id7 — это каталог или раздел?» и собирает всё,
 * что нужно для настройки импорта и последующей интеграции:
 *   - торговые каталоги (crm.catalog.list)
 *   - разделы каталогов (crm.productsection.list)
 *   - сколько уже есть товаров, примеры
 *   - поля товара / контакта / сделки
 *   - воронки и стадии сделок
 *   - валюты
 *   - пользовательские поля контакта (для внешнего id RetailCRM)
 *
 * Запуск (после согласования):
 *   CLI:  php tools/b24_discover.php
 *   HTTP: https://.../tools/b24_discover.php?secret=RUN_SECRET
 */

require_once __DIR__ . '/_bootstrap.php';

Runner::boot('b24_discover');
Runner::header('РАЗВЕДКА БИТРИКС24 (только чтение)');

$b24 = Runner::bitrix();
$report = [];

/** Безопасный вызов: недоступный метод не должен ронять всю разведку. */
$try = static function (string $title, callable $fn) use (&$report) {
    Runner::out('');
    Runner::out('--- ' . $title . ' ---');
    try {
        $result = $fn();
        $report[$title] = $result;
        return $result;
    } catch (Throwable $e) {
        Runner::out('  ОШИБКА: ' . $e->getMessage());
        $report[$title] = ['error' => $e->getMessage()];
        return null;
    }
};

// --- Кто мы и куда подключены ---------------------------------------------
$try('Профиль вебхука', static function () use ($b24) {
    $me = $b24->call('profile');
    Runner::out(sprintf(
        '  портал: %s | пользователь: %s %s (ID %s) | админ: %s',
        $me['NAME'] ?? '-',
        $me['NAME'] ?? '-',
        $me['LAST_NAME'] ?? '',
        $me['ID'] ?? '-',
        !empty($me['ADMIN']) ? 'да' : 'нет'
    ));
    return $me;
});

// --- Каталоги --------------------------------------------------------------
$catalogs = $try('Торговые каталоги (crm.catalog.list)', static function () use ($b24) {
    $rows = $b24->listAll('crm.catalog.list', ['order' => ['ID' => 'ASC']]);
    foreach ($rows as $row) {
        Runner::out(sprintf(
            '  CATALOG_ID=%-5s NAME=%-30s ORIGINATOR_ID=%s',
            $row['ID'] ?? '-',
            $row['NAME'] ?? '-',
            $row['ORIGINATOR_ID'] ?? ''
        ));
    }
    Runner::out('  всего каталогов: ' . count($rows));
    return $rows;
});

// --- Разделы каталогов: здесь и ищем «id7» ---------------------------------
$try('Разделы каталогов (crm.productsection.list)', static function () use ($b24) {
    $rows = $b24->listAll('crm.productsection.list', [
        'order'  => ['ID' => 'ASC'],
        'select' => ['ID', 'CATALOG_ID', 'SECTION_ID', 'NAME'],
    ]);
    foreach ($rows as $row) {
        $mark = ((string)($row['ID'] ?? '') === '7') ? '   <<< ЭТО id7' : '';
        Runner::out(sprintf(
            '  SECTION_ID=%-5s CATALOG_ID=%-5s PARENT=%-5s NAME=%s%s',
            $row['ID'] ?? '-',
            $row['CATALOG_ID'] ?? '-',
            $row['SECTION_ID'] ?? '',
            $row['NAME'] ?? '-',
            $mark
        ));
    }
    Runner::out('  всего разделов: ' . count($rows));
    return $rows;
});

// --- Товары: сколько уже есть и как заполнены ------------------------------
$try('Товары (crm.product.list, первые 20)', static function () use ($b24) {
    $rows = $b24->listAll('crm.product.list', [
        'order'  => ['ID' => 'ASC'],
        'select' => ['ID', 'NAME', 'CATALOG_ID', 'SECTION_ID', 'PRICE', 'CURRENCY_ID', 'XML_ID', 'ACTIVE'],
    ], 500);

    foreach (array_slice($rows, 0, 20) as $row) {
        Runner::out(sprintf(
            '  ID=%-6s CAT=%-4s SEC=%-4s %-8s %-4s XML_ID=%-14s %s',
            $row['ID'] ?? '-',
            $row['CATALOG_ID'] ?? '-',
            $row['SECTION_ID'] ?? '-',
            $row['PRICE'] ?? '-',
            $row['CURRENCY_ID'] ?? '-',
            $row['XML_ID'] ?? '',
            mb_substr((string)($row['NAME'] ?? ''), 0, 40)
        ));
    }
    Runner::out('  всего товаров получено: ' . count($rows));

    // Распределение по разделам — подскажет, куда заказчик складывает товары.
    $bySection = [];
    foreach ($rows as $row) {
        $key = ($row['CATALOG_ID'] ?? '-') . '/' . ($row['SECTION_ID'] ?? '-');
        $bySection[$key] = ($bySection[$key] ?? 0) + 1;
    }
    Runner::out('  распределение CATALOG_ID/SECTION_ID: ' . json_encode($bySection, JSON_UNESCAPED_UNICODE));
    return $rows;
});

// --- Поля товара -----------------------------------------------------------
$try('Поля товара (crm.product.fields)', static function () use ($b24) {
    $fields = $b24->call('crm.product.fields');
    Runner::out('  доступные поля: ' . implode(', ', array_keys((array)$fields)));
    return $fields;
});

// --- Новый каталог (если включён) -----------------------------------------
$try('Новый каталог (catalog.catalog.list)', static function () use ($b24) {
    $rows = $b24->listAll('catalog.catalog.list', ['select' => ['id', 'iblockId', 'name']]);
    foreach ($rows as $row) {
        Runner::out('  ' . json_encode($row, JSON_UNESCAPED_UNICODE));
    }
    return $rows;
});

// --- Контакты --------------------------------------------------------------
$try('Пользовательские поля контакта (crm.contact.userfield.list)', static function () use ($b24) {
    $rows = $b24->listAll('crm.contact.userfield.list', []);
    foreach ($rows as $row) {
        Runner::out(sprintf(
            '  %-28s тип=%-12s %s',
            $row['FIELD_NAME'] ?? '-',
            $row['USER_TYPE_ID'] ?? '-',
            is_array($row['EDIT_FORM_LABEL'] ?? null) ? implode('/', $row['EDIT_FORM_LABEL']) : ($row['EDIT_FORM_LABEL'] ?? '')
        ));
    }
    Runner::out('  всего UF-полей контакта: ' . count($rows));
    return $rows;
});

$try('Сколько контактов на портале (crm.contact.list, только счёт)', static function () use ($b24) {
    $rows = $b24->listAll('crm.contact.list', ['select' => ['ID'], 'order' => ['ID' => 'ASC']], 100000);
    Runner::out('  контактов: ' . count($rows));
    return ['count' => count($rows)];
});

// --- Сделки: воронки, стадии, поля ----------------------------------------
$try('Воронки сделок (crm.dealcategory.list)', static function () use ($b24) {
    $rows = $b24->listAll('crm.dealcategory.list', []);
    foreach ($rows as $row) {
        Runner::out(sprintf('  CATEGORY_ID=%-4s %s', $row['ID'] ?? '-', $row['NAME'] ?? '-'));
    }
    return $rows;
});

$try('Стадии сделок (crm.status.list, DEAL_STAGE*)', static function () use ($b24) {
    $rows = $b24->listAll('crm.status.list', ['order' => ['SORT' => 'ASC']]);
    $stages = [];
    foreach ($rows as $row) {
        $entity = (string)($row['ENTITY_ID'] ?? '');
        if (strpos($entity, 'DEAL_STAGE') !== 0 && $entity !== 'SOURCE') {
            continue;
        }
        $stages[] = $row;
        Runner::out(sprintf(
            '  %-20s STATUS_ID=%-28s %s',
            $entity,
            $row['STATUS_ID'] ?? '-',
            $row['NAME'] ?? '-'
        ));
    }
    return $stages;
});

$try('Пользовательские поля сделки (crm.deal.userfield.list)', static function () use ($b24) {
    $rows = $b24->listAll('crm.deal.userfield.list', []);
    foreach ($rows as $row) {
        Runner::out(sprintf('  %-28s тип=%s', $row['FIELD_NAME'] ?? '-', $row['USER_TYPE_ID'] ?? '-'));
    }
    return $rows;
});

// --- Валюты ----------------------------------------------------------------
$try('Валюты (crm.currency.list)', static function () use ($b24) {
    $rows = $b24->listAll('crm.currency.list', []);
    foreach ($rows as $row) {
        Runner::out(sprintf(
            '  %-5s базовая=%-2s %s',
            $row['CURRENCY'] ?? '-',
            !empty($row['BASE']) ? 'да' : 'нет',
            $row['FULL_NAME'] ?? ''
        ));
    }
    return $rows;
});

// --- Исходящие вебхуки (чтобы понять event_handler_id=7) -------------------
$try('Подписки на события (event.get)', static function () use ($b24) {
    $rows = $b24->listAll('event.get', []);
    foreach ($rows as $row) {
        Runner::out(sprintf(
            '  handler_id=%-4s event=%-22s -> %s',
            $row['event_handler_id'] ?? ($row['ID'] ?? '-'),
            $row['event'] ?? '-',
            $row['handler'] ?? '-'
        ));
    }
    return $rows;
});

Runner::out('');
Runner::out('Вызовов REST выполнено: ' . $b24->callCount);
$path = Runner::saveReport($report);
Runner::out('Отчёт сохранён: ' . $path);
