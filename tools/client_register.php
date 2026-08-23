<?php
/**
 * Регистрация клиента интеграции (магазина на RetailCRM) в таблице clients.
 *
 * Подключение нового клиента = запуск этого скрипта с его .env-параметрами.
 * Код интеграции при этом не меняется.
 *
 *   php tools/client_register.php                       — показать, что будет записано
 *   php tools/client_register.php --apply               — записать/обновить
 *   php tools/client_register.php --list                — показать всех клиентов
 *   php tools/client_register.php --apply --member-id=... --category-id=2
 *
 * member_id — идентификатор портала Битрикс24 из тела исходящего вебхука.
 * По нему приёмник понимает, какому клиенту принадлежит событие.
 */

require_once __DIR__ . '/_bootstrap.php';

Runner::boot('client_register');

$apply = Runner::isApply();
$db = Db::instance();

if (Runner::flag('list')) {
    Runner::header('КЛИЕНТЫ ИНТЕГРАЦИИ');
    foreach ($db->all('SELECT * FROM clients ORDER BY id') as $row) {
        $settings = json_decode((string)$row['settings'], true) ?: [];
        Runner::out(sprintf(
            "  #%d %-16s %-8s crm=%s site=%s b24=%s member_id=%s воронка=%s",
            $row['id'],
            $row['code'],
            $row['active'] ? 'активен' : 'выключен',
            $row['crm_url'],
            $row['crm_site'] ?: '-',
            parse_url((string)$row['b24_url'], PHP_URL_HOST) ?: '-',
            $settings['b24_member_id'] ?? '-',
            $row['b24_category_id'] ?? 'по умолчанию'
        ));
    }
    Runner::saveReport();
    exit(0);
}

$code = (string)Runner::opt('code', (string)Env::get('CLIENT_CODE', 'default'));
$title = (string)Runner::opt('title', $code);

$data = [
    'code'            => $code,
    'title'           => $title,
    'active'          => 1,
    'crm_url'         => (string)Env::get('URL_RETAILCRM', ''),
    'crm_api_key'     => (string)Env::get('API_KEY_RETAILCRM', ''),
    'crm_site'        => (string)Env::get('RETAILCRM_SITE', ''),
    'b24_url'         => (string)Env::get('URL_INCOMING_BITRIX', ''),
    'b24_token'       => (string)Env::get('TOKEN_BITRIX', ''),
    'b24_app_token'   => (string)Env::get('B24_APPLICATION_TOKEN', ''),
    'b24_category_id' => Runner::opt('category-id') !== null ? (int)Runner::opt('category-id') : null,
];

$settings = [
    // member_id портала Битрикс24 — по нему приёмник вебхука определяет клиента.
    'b24_member_id' => (string)Runner::opt('member-id', ''),
];

Runner::header('РЕГИСТРАЦИЯ КЛИЕНТА' . ($apply ? '  [ЗАПИСЬ]' : '  [DRY-RUN]'));
foreach ($data as $key => $value) {
    $shown = $value;
    // Ключи в отчёт целиком не пишем — отчёты лежат в var/ и попадают в переписку.
    if (in_array($key, ['crm_api_key', 'b24_token', 'b24_app_token'], true)) {
        $shown = $value === '' ? '(пусто)' : '(задан, ' . strlen((string)$value) . ' символов)';
    }
    Runner::out(sprintf('  %-16s %s', $key, $shown === null ? '(null)' : $shown));
}
Runner::out(sprintf('  %-16s %s', 'b24_member_id', $settings['b24_member_id'] ?: '(пусто)'));

$missing = [];
foreach (['crm_url', 'crm_api_key', 'b24_url'] as $required) {
    if ($data[$required] === '') {
        $missing[] = $required;
    }
}
if ($missing) {
    Runner::out('');
    Runner::out('НЕ ЗАПОЛНЕНО в .env: ' . implode(', ', $missing));
}
if ($settings['b24_member_id'] === '') {
    Runner::out('');
    Runner::out('ВНИМАНИЕ: не указан --member-id. Приёмник вебхука не сможет');
    Runner::out('сопоставить событие с клиентом, если клиентов будет больше одного.');
    Runner::out('member_id виден в логе вебхука: public/logs/webhook.log, поле auth[member_id].');
}

$existing = $db->clientByCode($code);
Runner::out('');
Runner::out($existing ? "Клиент «{$code}» уже есть (id={$existing['id']}) — будет обновлён." : "Клиент «{$code}» будет создан.");

if (!$apply) {
    Runner::out('');
    Runner::out('DRY-RUN: в БД ничего не записано. Запустить с --apply.');
    Runner::saveReport();
    exit(0);
}

if ($missing) {
    Runner::out('Запись отменена: сначала заполнить .env.');
    Runner::saveReport();
    exit(1);
}

$now = Db::now();
if ($existing) {
    // Сохраняем ранее записанные настройки, перетираем только известные ключи.
    $oldSettings = json_decode((string)$existing['settings'], true) ?: [];
    if ($settings['b24_member_id'] === '') {
        unset($settings['b24_member_id']);
    }
    $merged = array_merge($oldSettings, $settings);

    $params = $data;
    unset($params['code']);            // код клиента не меняем — он ключ
    $params['id'] = (int)$existing['id'];
    $params['settings'] = json_encode($merged, JSON_UNESCAPED_UNICODE);
    $params['updated_at'] = $now;

    $db->exec(
        'UPDATE clients SET title = :title, active = :active, crm_url = :crm_url, crm_api_key = :crm_api_key,
                crm_site = :crm_site, b24_url = :b24_url, b24_token = :b24_token, b24_app_token = :b24_app_token,
                b24_category_id = :b24_category_id, settings = :settings, updated_at = :updated_at
          WHERE id = :id',
        $params
    );
    Runner::out('Клиент обновлён, id=' . $existing['id']);
    $clientId = (int)$existing['id'];
} else {
    $clientId = $db->insert('clients', $data + [
        'settings'   => json_encode($settings, JSON_UNESCAPED_UNICODE),
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    Runner::out('Клиент создан, id=' . $clientId);
}

Runner::out('Отчёт: ' . Runner::saveReport(['client_id' => $clientId, 'code' => $code]));
