<?php
/**
 * РАЗОВЫЙ скрипт: привести каталог Битрикс24 к последней выгрузке клиента.
 *
 * Запуск с локальной машины:
 *   php syncGoods.php                   - только показать план, ничего не менять
 *   php syncGoods.php --apply           - выполнить
 *   php syncGoods.php --apply --limit=1 - выполнить одно действие (обкатка)
 *
 * Что берём:
 *   GoodsWithExternalId.xlsx - выгрузка клиента, 112 торговых предложений.
 *                              В отличие от прошлой, «Внешний ID» есть у всех.
 *   портал                   - читается на месте через crm.product.list
 *                              (каталог 19, раздел 7). Снимок-файл больше не нужен:
 *                              именно из-за устаревшего снимка fixGoods.php создал
 *                              дубль «Daily Men - 60 Капсул» (ID 179 и 181).
 *
 * Сопоставление карточки со строкой выгрузки: сначала по артикулу
 * (PROPERTY_117), потом по XML_ID. Второй проход нужен для двух тёзок
 * «Premium LION'S MANE + ALLICIN», у которых артикула нет ни в выгрузке,
 * ни в портале. Если на один артикул нашлось несколько карточек, рабочей
 * считается младшая по ID, остальные идут на удаление.
 *
 * Что делаем по каждой строке выгрузки:
 *   карточки нет                              -> crm.product.add
 *   имя, артикул, XML_ID или цена разошлись   -> crm.product.update
 *   всё совпадает                             -> не трогаем
 *
 * Карточки портала, которым не нашлось строки в выгрузке, удаляются
 * (crm.product.delete): внешний ID им взять неоткуда. Удаление необратимо,
 * поэтому список показывается поимённо и выполняется только с --apply.
 *
 * Поля, которых в новой выгрузке нет (ACTIVE, Магазин, Группа, валюта),
 * у существующих карточек не трогаем.
 */

$apply = in_array('--apply', $argv, true);
$limit = 0;
foreach ($argv as $arg) {
    if (strpos($arg, '--limit=') === 0) {
        $limit = (int)substr($arg, 8);
    }
}

// Набор корневых сертификатов. Локальному PHP он не задан (curl.cainfo в php.ini
// пуст), поэтому любой HTTPS-запрос падает с «self signed certificate in
// certificate chain». Берём готовый набор от Git for Windows. Проверку
// сертификата НЕ отключаем: в URL вебхука лежит ключ к порталу.
const CA_BUNDLE = 'C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt';

const SOURCE_FILE = 'GoodsWithExternalId.xlsx';
const CATALOG_ID  = 19;
const SECTION_ID  = 7;
const CURRENCY    = 'BYN';
const SHOP        = 'Fungiline';

$config = require __DIR__ . '/config.php';
$api    = rtrim($config['URL_INCOMING_BITRIX'], '/') . '/';

$offers = readOffers(__DIR__ . '/' . SOURCE_FILE);
$portal = readPortal($api);

echo $apply ? "REZHIM: zapis v portal\n" : "REZHIM: tolko plan, portal ne menyaem (dobavte --apply)\n";
echo 'Predlozheniy v vygruzke: ' . count($offers) . ', kartochek v portale: ' . count($portal) . "\n\n";

// Карточки портала по артикулу и по XML_ID. В обоих списках ID отсортированы,
// поэтому первым берётся самый младший.
$byArticle = [];
$byXml     = [];
foreach ($portal as $card) {
    $article = trim((string)($card['PROPERTY_117']['value'] ?? ''));
    if ($article !== '') {
        $byArticle[$article][] = $card['ID'];
    }
    $xmlId = trim((string)($card['XML_ID'] ?? ''));
    if ($xmlId !== '') {
        $byXml[$xmlId][] = $card['ID'];
    }
}
foreach ($byArticle as &$ids) {
    sort($ids, SORT_NUMERIC);
}
unset($ids);
foreach ($byXml as &$ids) {
    sort($ids, SORT_NUMERIC);
}
unset($ids);

$claimed  = [];
$toAdd    = 0;
$toUpdate = 0;
$added    = 0;
$updated  = 0;
$deleted  = 0;
$same     = 0;
$failed   = 0;
$actions  = 0;
$number   = 0;
$total    = count($offers);

foreach ($offers as $offer) {
    $number++;
    $article = $offer['article'];
    $name    = $offer['name'];
    $price   = $offer['price'];
    $xmlId   = $offer['ext'];

    $candidates = $article === '' ? [] : ($byArticle[$article] ?? []);
    if ($candidates === []) {
        $candidates = $byXml[$xmlId] ?? [];
    }

    $cardId = null;
    foreach ($candidates as $id) {
        if (!isset($claimed[$id])) {
            $cardId = $id;
            break;
        }
    }

    // --- Карточки нет: создаём -------------------------------------------
    if ($cardId === null) {
        $fields = [
            'NAME'         => $name,
            'CATALOG_ID'   => CATALOG_ID,
            'SECTION_ID'   => SECTION_ID,
            'ACTIVE'       => 'Y',
            'XML_ID'       => $xmlId,
            'CURRENCY_ID'  => CURRENCY,
            'PROPERTY_113' => ['value' => SHOP],
        ];
        if ($article !== '') {
            $fields['PROPERTY_117'] = ['value' => $article];
        }
        if ($price !== null) {
            $fields['PRICE'] = $price;
        }

        $toAdd++;
        printf("[%3d/%d] SOZDAT    XML_ID %-6s artikul %-11s %s, tsena %s\n",
            $number, $total, $xmlId, $article === '' ? '-' : $article, $name, $price ?? 'net');

        if ($limit > 0 && $actions >= $limit) {
            echo "         (limit $limit ischerpan, dalshe tolko plan)\n";
            continue;
        }

        if ($apply) {
            $actions++;
            $response = postJson($api . 'crm.product.add', ['fields' => $fields]);
            usleep(500 * 1000);

            if (isset($response['data']['result'])) {
                $added++;
                echo '         OK, novyy ID ' . $response['data']['result'] . "\n";
            } else {
                $failed++;
                echo '         OSHIBKA: ' . describeError($response) . "\n";
            }
        }
        continue;
    }

    $claimed[$cardId] = true;
    $card = $portal[$cardId];

    // --- Карточка есть: смотрим, что в ней разошлось с выгрузкой ----------
    $cardArticle = trim((string)($card['PROPERTY_117']['value'] ?? ''));
    $cardXmlId   = trim((string)($card['XML_ID'] ?? ''));

    $wrong  = [];
    $fields = [];

    if ((string)$card['NAME'] !== $name) {
        $wrong[]         = sprintf('imya "%s" -> "%s"', $card['NAME'], $name);
        $fields['NAME']  = $name;
    }
    if ($cardXmlId !== $xmlId) {
        $wrong[]          = sprintf('XML_ID "%s" -> "%s"', $cardXmlId, $xmlId);
        $fields['XML_ID'] = $xmlId;
    }
    if ($article !== '' && $cardArticle !== $article) {
        $wrong[]                = sprintf('artikul "%s" -> "%s"', $cardArticle, $article);
        $fields['PROPERTY_117'] = ['value' => $article];
    }
    if ($price !== null && round((float)$card['PRICE'], 2) !== round($price, 2)) {
        $wrong[]         = sprintf('tsena %s -> %s', $card['PRICE'] === null ? 'net' : $card['PRICE'], $price);
        $fields['PRICE'] = $price;
    }

    if ($wrong === []) {
        $same++;
        printf("[%3d/%d] SOVPADAET ID %-4s %s\n", $number, $total, $cardId, $name);
        continue;
    }

    $toUpdate++;
    printf("[%3d/%d] PRAVIT    ID %-4s %s\n", $number, $total, $cardId, implode('; ', $wrong));

    if ($limit > 0 && $actions >= $limit) {
        echo "         (limit $limit ischerpan, dalshe tolko plan)\n";
        continue;
    }

    if ($apply) {
        $actions++;
        $response = postJson($api . 'crm.product.update', ['id' => $cardId, 'fields' => $fields]);
        usleep(500 * 1000);

        if (isset($response['data']['result'])) {
            $updated++;
            echo "         OK\n";
        } else {
            $failed++;
            echo '         OSHIBKA: ' . describeError($response) . "\n";
        }
    }
}

// --- Лишние карточки: в выгрузке их нет, внешний ID взять неоткуда --------
$extra = [];
foreach ($portal as $id => $card) {
    if (!isset($claimed[$id])) {
        $extra[] = $card;
    }
}

if ($extra !== []) {
    echo "\nLISHNIE KARTOCHKI (net v vygruzke, udalyayutsya)\n";
}

$number = 0;
foreach ($extra as $card) {
    $number++;
    printf("[%3d/%d] UDALIT    ID %-4s XML_ID %-14s %s\n",
        $number, count($extra), $card['ID'],
        (string)$card['XML_ID'] === '' ? '-' : $card['XML_ID'], $card['NAME']);

    if ($limit > 0 && $actions >= $limit) {
        echo "         (limit $limit ischerpan, dalshe tolko plan)\n";
        continue;
    }

    if ($apply) {
        $actions++;
        $response = postJson($api . 'crm.product.delete', ['id' => $card['ID']]);
        usleep(500 * 1000);

        if (isset($response['data']['result'])) {
            $deleted++;
            echo "         OK\n";
        } else {
            $failed++;
            echo '         OSHIBKA: ' . describeError($response) . "\n";
        }
    }
}

echo "\nITOGO\n";
printf("  sozdat:          %-4d vypolneno: %d\n", $toAdd, $added);
printf("  ispravit:        %-4d vypolneno: %d\n", $toUpdate, $updated);
printf("  udalit:          %-4d vypolneno: %d\n", count($extra), $deleted);
printf("  sovpadalo srazu: %d\n", $same);
printf("  oshibok:         %d\n", $failed);

if (!$apply) {
    echo "\nEto byl tolko plan. Chtoby vypolnit: php syncGoods.php --apply\n";
}


/**
 * Выгрузка клиента: [['price' => float|null, 'ext' => string, 'article' => string, 'name' => string]].
 * xlsx - это zip с XML внутри, поэтому обходимся ZipArchive и SimpleXML,
 * без сторонних библиотек (Composer в проекте нет).
 */
function readOffers(string $path): array
{
    if (!class_exists('ZipArchive')) {
        exit("V PHP ne vklyucheno rasshirenie zip - xlsx prochitat nechem.\n");
    }
    if (!is_file($path)) {
        exit("Net fayla vygruzki: $path\n");
    }

    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        exit("Ne udalos otkryt xlsx: $path\n");
    }

    $shared    = [];
    $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($sharedXml !== false) {
        foreach (simplexml_load_string($sharedXml)->si as $node) {
            $shared[] = nodeText($node);
        }
    }

    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    if ($sheetXml === false) {
        exit("V xlsx net lista xl/worksheets/sheet1.xml\n");
    }

    // Пустая ячейка в файле просто отсутствует, поэтому собираем строку
    // как «буква колонки => значение», а не по порядку ячеек.
    $rows = [];
    foreach (simplexml_load_string($sheetXml)->sheetData->row as $row) {
        $cells = [];
        foreach ($row->c as $c) {
            $column = rtrim((string)$c['r'], '0123456789');
            $type   = (string)$c['t'];

            if ($type === 'inlineStr') {
                $cells[$column] = nodeText($c);
                continue;
            }

            $value = isset($c->v) ? (string)$c->v : '';
            if ($type === 's') {
                $value = $shared[(int)$value] ?? '';
            }
            $cells[$column] = $value;
        }
        $rows[] = $cells;
    }

    $header = array_shift($rows);
    if ($header === null) {
        exit("List vygruzki pust\n");
    }

    $columns = [];
    foreach ($header as $letter => $title) {
        $columns[trim($title)] = $letter;
    }
    foreach (['Цена продажи', 'Внешний ID', 'Артикул', 'Торговое предложение'] as $required) {
        if (!isset($columns[$required])) {
            exit("V vygruzke net kolonki: $required\n");
        }
    }

    $offers = [];
    foreach ($rows as $cells) {
        $ext  = trim((string)($cells[$columns['Внешний ID']] ?? ''));
        $name = trim((string)($cells[$columns['Торговое предложение']] ?? ''));
        if ($ext === '' && $name === '') {
            continue;
        }

        $price = trim((string)($cells[$columns['Цена продажи']] ?? ''));

        $offers[] = [
            'price'   => $price === '' ? null : (float)$price,
            'ext'     => $ext,
            'article' => trim((string)($cells[$columns['Артикул']] ?? '')),
            'name'    => $name,
        ];
    }

    return $offers;
}

function nodeText(SimpleXMLElement $node): string
{
    $text = '';
    foreach ($node->xpath('.//*[local-name()="t"]') as $t) {
        $text .= (string)$t;
    }

    return $text;
}

/** Каталог портала: [ID => карточка]. crm.product.list отдаёт по 50 за раз. */
function readPortal(string $api): array
{
    $cards = [];
    $start = 0;

    while (true) {
        $page = postJson($api . 'crm.product.list', [
            'filter' => ['CATALOG_ID' => CATALOG_ID, 'SECTION_ID' => SECTION_ID],
            'select' => [
                'ID', 'NAME', 'ACTIVE', 'XML_ID',
                'PRICE', 'CURRENCY_ID',
                'SECTION_ID', 'CATALOG_ID',
                'PROPERTY_113', 'PROPERTY_115', 'PROPERTY_117',
            ],
            'order' => ['ID' => 'ASC'],
            'start' => $start,
        ])['data'] ?? [];

        $rows = $page['result'] ?? [];
        foreach ($rows as $card) {
            $cards[(int)$card['ID']] = $card;
        }

        echo 'Stranitsa s ' . $start . ': polucheno ' . count($rows)
            . ', vsego v razdele ' . ($page['total'] ?? '?') . "\n";

        if (!isset($page['next']) || $rows === []) {
            break;
        }
        $start = $page['next'];
        usleep(500 * 1000);
    }

    if ($cards === []) {
        exit("Portal ne otdal ni odnoy kartochki - dalshe idti nelzya: skript reshil by, chto katalog pust, i udalyat nechego, a sozdat nado vsyo.\n");
    }

    return $cards;
}

function describeError(array $response): string
{
    $data = $response['data'] ?? null;
    if (is_array($data) && isset($data['error'])) {
        return $data['error'] . ' ' . ($data['error_description'] ?? '');
    }

    return $response['error'] ?? ('HTTP ' . $response['code'] . ': ' . substr($response['body'], 0, 200));
}

function postJson(
    string $url,
    array $payload,
    array $headers = [],
    string $logFile = __DIR__ . '/logs/curl.log'
): array {
    $requestId = bin2hex(random_bytes(4));
    $started   = microtime(true);

    $json = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    );

    writeLog($logFile, $requestId, 'REQUEST', "POST $url\n$json");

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
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    if (is_file(CA_BUNDLE)) {
        curl_setopt($ch, CURLOPT_CAINFO, CA_BUNDLE);
    }

    $body  = (string)curl_exec($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errNo = curl_errno($ch);
    $error = $errNo ? curl_error($ch) : null;
    curl_close($ch);

    $ms = round((microtime(true) - $started) * 1000);

    if ($error !== null) {
        writeLog($logFile, $requestId, 'ERROR', "cURL #$errNo: $error ({$ms} ms)");

        return ['ok' => false, 'code' => 0, 'body' => '', 'data' => null, 'error' => $error];
    }

    writeLog($logFile, $requestId, 'RESPONSE', "HTTP $code ({$ms} ms)\n$body");
    $data = json_decode($body, true);

    return [
        'ok'    => $code >= 200 && $code < 300,
        'code'  => $code,
        'body'  => $body,
        'data'  => is_array($data) ? $data : null,
        'error' => null,
    ];
}

function writeLog(string $file, string $id, string $type, string $message): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $line = sprintf("[%s] [%s] %s: %s\n", date('Y-m-d H:i:s'), $id, $type, $message);
    file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}
