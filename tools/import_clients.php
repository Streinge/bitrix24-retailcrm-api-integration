<?php
/**
 * Импорт покупателей RetailCRM (clients.json) в контакты Битрикс24.
 *
 * По умолчанию — DRY-RUN: только план, ничего не пишет.
 *
 *   php tools/import_clients.php                — план
 *   php tools/import_clients.php --limit=5      — план по первым 5
 *   php tools/import_clients.php --apply        — создание контактов
 *   php tools/import_clients.php --apply --fill — ещё и дозаполнить найденные контакты
 *
 * ВАЖНО:
 *  - в выгрузке нет id покупателя RetailCRM, единственный ключ — телефон;
 *  - телефон нормализуется к +375XXXXXXXXX;
 *  - перед созданием контакт ищется среди существующих (и дополнительно
 *    через crm.duplicate.findbycomm), чтобы не плодить дубли;
 *  - заметки менеджера содержат сведения о здоровье — переносятся только
 *    при IMPORT_CLIENT_NOTES=1 в .env (по умолчанию выключено).
 */

require_once __DIR__ . '/_bootstrap.php';

Runner::boot('import_clients');

$apply        = Runner::isApply();
$fillExisting = Runner::flag('fill');
$limit        = (int)Runner::opt('limit', '0');
$matchMode    = (string)Env::get('B24_CONTACT_MATCH', 'scan');
$ufExternal   = (string)Env::get('B24_CONTACT_UF_EXTERNAL_ID', '');
$assignedBy   = Env::get('B24_ASSIGNED_BY_ID');
$sourceId     = Env::get('B24_CONTACT_SOURCE_ID');
$withNotes    = Env::bool('IMPORT_CLIENT_NOTES', false);
$withStats    = Env::bool('IMPORT_CLIENT_STATS', true);
$country      = (string)Env::get('DEFAULT_COUNTRY', 'Беларусь');
// Чья это база покупателей. Выгрузка сделана с фильтром «ООО Белый гриб» —
// в общей базе колцентра контакт обязан нести этот признак.
$clientName   = (string)Env::get('CLIENT_LEGAL_NAME', '');
$clientMode   = (string)Env::get('B24_CONTACT_CLIENT_FIELD', 'comment'); // uf | company | comment | none
$ufClient     = (string)Env::get('B24_CONTACT_UF_CLIENT', '');
$clientCompany = Env::get('B24_CLIENT_COMPANY_ID');

Runner::header('ИМПОРТ ПОКУПАТЕЛЕЙ RetailCRM -> Битрикс24' . ($apply ? '  [РЕЖИМ ЗАПИСИ]' : '  [DRY-RUN, ничего не пишем]'));
Runner::out('поиск существующих:       ' . $matchMode);
Runner::out('UF для внешнего id:       ' . ($ufExternal !== '' ? $ufExternal : 'не используется'));
Runner::out('ответственный:            ' . ($assignedBy ?: 'владелец вебхука'));
Runner::out('переносить заметки:       ' . ($withNotes ? 'ДА' : 'нет (данные о здоровье)'));
Runner::out('переносить статистику:    ' . ($withStats ? 'да' : 'нет'));
Runner::out('дозаполнять найденных:    ' . ($fillExisting ? 'да' : 'нет'));
Runner::out('клиент (владелец базы):   ' . ($clientName !== '' ? $clientName : 'не указан'));
Runner::out('признак клиента пишем в:  ' . $clientMode
    . ($clientMode === 'uf' ? ' (' . ($ufClient !== '' ? $ufClient : 'ПОЛЕ НЕ ЗАДАНО') . ')' : '')
    . ($clientMode === 'company' ? ' (COMPANY_ID=' . ($clientCompany ?: 'НЕ ЗАДАН') . ')' : ''));

if ($clientName !== '') {
    if ($clientMode === 'uf' && $ufClient === '') {
        Runner::out('  ! B24_CONTACT_CLIENT_FIELD=uf, но B24_CONTACT_UF_CLIENT пуст — признак клиента НЕ будет записан.');
    }
    if ($clientMode === 'company' && !$clientCompany) {
        Runner::out('  ! B24_CONTACT_CLIENT_FIELD=company, но B24_CLIENT_COMPANY_ID пуст — признак клиента НЕ будет записан.');
    }
}

$source = Runner::readJson('clients.json');
$customers = $source['customers'] ?? [];
Runner::out('покупателей в clients.json: ' . count($customers));
Runner::out('дата выгрузки:            ' . ($source['date'] ?? '-'));

if ($limit > 0) {
    $customers = array_slice($customers, 0, $limit);
    Runner::out('ограничение --limit:      ' . $limit);
}

$b24 = Runner::bitrix();

// --- Существующие контакты портала ----------------------------------------
$byPhone = [];
if ($matchMode === 'scan') {
    Runner::out('');
    Runner::out('Читаем существующие контакты Битрикс24...');
    try {
        $rows = $b24->listAll('crm.contact.list', [
            'order'  => ['ID' => 'ASC'],
            'select' => ['ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'PHONE'],
        ], 100000);

        foreach ($rows as $row) {
            foreach ((array)($row['PHONE'] ?? []) as $phoneRow) {
                $normalized = Normalize::phone($phoneRow['VALUE'] ?? '');
                if ($normalized !== null && !isset($byPhone[$normalized])) {
                    $byPhone[$normalized] = $row;
                }
            }
        }
        Runner::out('  контактов на портале: ' . count($rows) . ', телефонов в индексе: ' . count($byPhone));
    } catch (Throwable $e) {
        Runner::out('  ОШИБКА чтения контактов: ' . $e->getMessage());
        Runner::out('  Без списка существующих контактов импорт создаст дубли — останавливаемся.');
        Runner::saveReport();
        exit(1);
    }
}

// --- Разбор файла и построение плана --------------------------------------
$plan = ['create' => [], 'exists' => [], 'skip' => [], 'warn' => []];
$seenPhones = [];

foreach ($customers as $customer) {
    $rawPhone = (string)($customer['phone'] ?? '');
    $fioRaw   = (string)($customer['nick_name'] ?? '');
    $phone    = Normalize::phone($rawPhone);

    if ($phone === null) {
        $plan['skip'][] = ['reason' => 'не удалось разобрать телефон: ' . $rawPhone, 'name' => $fioRaw];
        continue;
    }
    if ($rawPhone !== $phone && preg_replace('/\D+/', '', $rawPhone) !== ltrim($phone, '+')) {
        $plan['warn'][] = sprintf('телефон приведён: «%s» -> %s (%s)', $rawPhone, $phone, $fioRaw);
    }
    if (isset($seenPhones[$phone])) {
        $plan['skip'][] = ['reason' => 'дубль телефона внутри файла', 'name' => $fioRaw, 'phone' => $phone];
        continue;
    }
    $seenPhones[$phone] = true;

    $fio = Normalize::fio($fioRaw);
    if ($fio['NAME'] === '' && $fio['LAST_NAME'] === '') {
        $plan['skip'][] = ['reason' => 'пустое ФИО', 'phone' => $phone];
        continue;
    }
    if ($fio['LAST_NAME'] === '') {
        $plan['warn'][] = sprintf('ФИО без фамилии: «%s» -> имя «%s» (%s)', $fioRaw, $fio['NAME'], $phone);
    }

    // Комментарий: краткая история покупок и, опционально, заметки менеджера.
    $comments = [];
    if ($clientName !== '' && $clientMode === 'comment') {
        $comments[] = 'Клиент: ' . $clientName;
    }
    if ($withStats) {
        $comments[] = 'Данные из RetailCRM (выгрузка ' . ($source['date'] ?? '-') . ')';
        $comments[] = 'Заказов: ' . ($customer['orders_count'] ?? '-')
            . ', на сумму: ' . ($customer['total_summ'] ?? '-')
            . ', средний чек: ' . ($customer['average_summ'] ?? '-');
        $comments[] = 'Первый заказ: ' . ($customer['first_order'] ?? '-')
            . ', последний: ' . ($customer['last_order'] ?? '-');
        if (!empty($customer['mg_channels'])) {
            $comments[] = 'Канал: ' . $customer['mg_channels'];
        }
    }
    if ($withNotes && !empty($customer['notes'])) {
        $comments[] = '';
        $comments[] = 'Заметки менеджера RetailCRM:';
        $comments[] = Normalize::notes((string)$customer['notes']);
    }

    $fields = [
        'NAME'        => $fio['NAME'],
        'LAST_NAME'   => $fio['LAST_NAME'],
        'SECOND_NAME' => $fio['SECOND_NAME'],
        'TYPE_ID'     => 'CLIENT',
        'OPENED'      => 'Y',
        'PHONE'       => [['VALUE' => $phone, 'VALUE_TYPE' => 'MOBILE']],
    ];

    if (!empty($customer['address'])) {
        $fields['ADDRESS'] = (string)$customer['address'];
        $fields['ADDRESS_COUNTRY'] = $country;
    }
    if (!empty($customer['city'])) {
        $fields['ADDRESS_CITY'] = (string)$customer['city'];
    }
    if (!empty($customer['index'])) {
        $fields['ADDRESS_POSTAL_CODE'] = (string)$customer['index'];
    }
    if ($comments) {
        $fields['COMMENTS'] = implode("\n", $comments);
    }
    if ($assignedBy) {
        $fields['ASSIGNED_BY_ID'] = (int)$assignedBy;
    }
    if ($sourceId) {
        $fields['SOURCE_ID'] = $sourceId;
    }
    // Внешний ключ RetailCRM. В выгрузке id покупателя нет — кладём телефон,
    // позже, когда клиент даст доступ к API покупателей, заменим на реальный id.
    if ($ufExternal !== '') {
        $fields[$ufExternal] = $phone;
    }
    // Признак «чей покупатель»: база выгружена по фильтру «ООО Белый гриб».
    if ($clientName !== '') {
        if ($clientMode === 'uf' && $ufClient !== '') {
            $fields[$ufClient] = $clientName;
        } elseif ($clientMode === 'company' && $clientCompany) {
            $fields['COMPANY_ID'] = (int)$clientCompany;
        }
    }

    $entry = [
        'phone'   => $phone,
        'fio'     => $fioRaw,
        'fields'  => $fields,
        'source'  => $customer,
    ];

    if (isset($byPhone[$phone])) {
        $entry['b24_id'] = (int)$byPhone[$phone]['ID'];
        $plan['exists'][] = $entry;
    } else {
        $plan['create'][] = $entry;
    }
}

// --- Дополнительная проверка дублей средствами Битрикс24 -------------------
// Индекс по списку контактов может не поймать номер, записанный в другом формате.
if ($plan['create']) {
    Runner::out('');
    Runner::out('Проверяем кандидатов на создание через crm.duplicate.findbycomm...');
    $stillNew = [];
    foreach ($plan['create'] as $entry) {
        try {
            $found = $b24->call('crm.duplicate.findbycomm', [
                'type'        => 'PHONE',
                'values'      => [$entry['phone']],
                'entity_type' => 'CONTACT',
            ]);
            $ids = (array)($found['CONTACT'] ?? []);
            if ($ids) {
                $entry['b24_id'] = (int)$ids[0];
                $entry['found_by'] = 'duplicate';
                $plan['exists'][] = $entry;
                Runner::out(sprintf('  дубль: %s (%s) -> контакт ID=%s', $entry['phone'], $entry['fio'], $ids[0]));
                continue;
            }
        } catch (Throwable $e) {
            $plan['warn'][] = 'проверка дублей не удалась для ' . $entry['phone'] . ': ' . $e->getMessage();
        }
        $stillNew[] = $entry;
    }
    $plan['create'] = $stillNew;
}

// --- Показываем план -------------------------------------------------------
Runner::out('');
Runner::out('--- ПЛАН ---');
Runner::out(sprintf('создать: %d | уже есть: %d | пропустить: %d | предупреждений: %d',
    count($plan['create']), count($plan['exists']), count($plan['skip']), count($plan['warn'])));

Runner::out('');
Runner::out('СОЗДАТЬ:');
foreach ($plan['create'] as $entry) {
    Runner::out(sprintf('  + %-14s %-32s %s',
        $entry['phone'],
        trim($entry['fields']['LAST_NAME'] . ' ' . $entry['fields']['NAME']),
        mb_substr((string)($entry['fields']['ADDRESS'] ?? ''), 0, 40)
    ));
}

if ($plan['exists']) {
    Runner::out('');
    Runner::out('УЖЕ ЕСТЬ В БИТРИКС24:');
    foreach ($plan['exists'] as $entry) {
        Runner::out(sprintf('  = ID=%-7s %-14s %s', $entry['b24_id'], $entry['phone'], $entry['fio']));
    }
}

if ($plan['skip']) {
    Runner::out('');
    Runner::out('ПРОПУЩЕНО:');
    foreach ($plan['skip'] as $row) {
        Runner::out(sprintf('  - %-32s %s', $row['name'] ?? ($row['phone'] ?? '?'), $row['reason']));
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
foreach ($plan['exists'] as $entry) {
    $map[$entry['phone']] = $entry['b24_id'];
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

foreach ($plan['create'] as $entry) {
    try {
        $id = $b24->call('crm.contact.add', [
            'fields' => $entry['fields'],
            'params' => ['REGISTER_SONET_EVENT' => 'N'],
        ]);
        $map[$entry['phone']] = (int)$id;
        $created++;
        Runner::out(sprintf('  создан ID=%-7s %-14s %s', $id, $entry['phone'], $entry['fio']));
    } catch (Throwable $e) {
        $failed++;
        Runner::out(sprintf('  ОШИБКА создания %s (%s): %s', $entry['phone'], $entry['fio'], $e->getMessage()));
    }
}

if ($fillExisting) {
    foreach ($plan['exists'] as $entry) {
        // Телефон не трогаем: он уже есть и мог быть исправлен менеджером вручную.
        $fields = $entry['fields'];
        unset($fields['PHONE'], $fields['ASSIGNED_BY_ID']);
        try {
            $b24->call('crm.contact.update', [
                'id'     => $entry['b24_id'],
                'fields' => $fields,
                'params' => ['REGISTER_SONET_EVENT' => 'N'],
            ]);
            $updated++;
            Runner::out(sprintf('  дозаполнен ID=%-7s %s', $entry['b24_id'], $entry['fio']));
        } catch (Throwable $e) {
            $failed++;
            Runner::out(sprintf('  ОШИБКА обновления ID=%s: %s', $entry['b24_id'], $e->getMessage()));
        }
    }
}

Runner::out('');
Runner::out(sprintf('ИТОГО: создано %d, дозаполнено %d, ошибок %d', $created, $updated, $failed));
Runner::out('Вызовов REST: ' . $b24->callCount);

$mapPath = dirname(__DIR__) . '/var/clients_map.json';
@file_put_contents($mapPath, json_encode($map, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
Runner::out('Карта контактов (телефон -> ID): ' . $mapPath);
Runner::out('Отчёт: ' . Runner::saveReport(['plan' => $plan, 'map' => $map]));
