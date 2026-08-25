<?php
/**
 * Импорт товаров в Битрикс24: goods.legacy.json -> crm.product.add.
 *
 *   php tools/import_goods.php <URL вебхука>          — все 87
 *   php tools/import_goods.php <URL вебхука> 3        — первые 3
 *
 * URL вида https://b24-xxxx.bitrix24.by/rest/1/<код вебхука>/
 * Можно вписать его в $webhook ниже и запускать без аргументов.
 */

$webhook = '';                                  // <- сюда URL вебхука, если не передавать аргументом
$file    = dirname(__DIR__) . '/goods.legacy.json';

$webhook = rtrim($argv[1] ?? $webhook, '/');
$limit   = (int)($argv[2] ?? 0);

if ($webhook === '') {
    exit("Не задан URL вебхука: php tools/import_goods.php https://portal/rest/1/token/\n");
}

$items = json_decode(file_get_contents($file), true)['items'];
if ($limit > 0) {
    $items = array_slice($items, 0, $limit);
}

$url = $webhook . '/crm.product.add.json';
$ok = $fail = 0;
$n = 0;
$total = count($items);

foreach ($items as $item) {
    $n++;

    $price = $item['Цена продажи'];
    if (is_string($price) && strpos($price, '..') !== false) {
        $price = (float)explode('..', $price)[0];   // «131..220» -> 131
    }

    $fields = [
        'NAME'         => $item['Название'],
        'CATALOG_ID'   => 19,
        'SECTION_ID'   => 7,
        'ACTIVE'       => $item['Активность'] == 1 ? 'Y' : 'N',
        'XML_ID'       => (string)$item['Внешний ID'],
        'CURRENCY_ID'  => 'BYN',
        'PROPERTY_113' => ['value' => $item['Магазин']],
        'PROPERTY_115' => ['value' => $item['Группа']],
        'PROPERTY_117' => ['value' => (string)$item['Артикул']],
        'PRICE'        => $price,
    ];

    echo "\n[$n/$total] POST $url\n";
    echo json_encode(['fields' => $fields], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query(['fields' => $fields]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);

    $res = json_decode((string)$raw, true);

    if (isset($res['result'])) {
        $ok++;
        echo "OK: создан ID={$res['result']}  {$item['Название']}\n";
    } else {
        $fail++;
        echo 'ОШИБКА: ' . ($err !== '' ? $err : (string)$raw) . "\n";
    }

    usleep(500000);   // 2 запроса в секунду — лимит Битрикс24
}

echo "\nИТОГО: создано $ok, ошибок $fail из $total\n";
