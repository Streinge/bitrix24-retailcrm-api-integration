<?php
/**
 * РАЗОВЫЙ скрипт: привести каталог Битрикс24 к выгрузке клиента.
 *
 * Запуск с локальной машины:
 *   php fixGoods.php                   - только показать план, ничего не менять
 *   php fixGoods.php --apply           - выполнить
 *   php fixGoods.php --apply --limit=1 - выполнить одно действие (обкатка)
 *
 * Что берём:
 *   goods_offers.json - выгрузка клиента, 112 торговых предложений
 *                       (собрана из raw_goods.xlsx: артикул, название, группа, цена)
 *   bitrixGoods.json  - как эти товары лежат в портале сейчас (87 карточек,
 *                       выгружено вручную через Postman)
 *
 * ВАЖНО: перед повторным запуском выгрузку портала надо обновить. Скрипт судит
 * о каталоге только по этому файлу, и карточку, созданную прошлым запуском,
 * в устаревшем снимке не увидит - создаст второй раз. Так и появился дубль
 * «Daily Men - 60 Капсул» (ID 179 и 181) после прогона --limit=1 и следом
 * полного прогона.
 *
 * Логика по каждому предложению, ключ сопоставления — артикул
 * (в портале это свойство PROPERTY_117):
 *   карточки нет                         -> crm.product.add    (таких 25)
 *   карточка есть, имя или цена не те    -> crm.product.update (таких 54)
 *   всё совпадает                        -> не трогаем, запроса к API нет (31)
 *   у строки нет артикула                -> пропускаем, разбираем руками (2)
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
// На сервере файла по этому пути нет — там curl.cainfo настроен, и строка
// просто не применится.
const CA_BUNDLE = 'C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt';

$config = require __DIR__ . '/config.php';
$api    = rtrim($config['URL_INCOMING_BITRIX'], '/') . '/';

$offers = json_decode(file_get_contents(__DIR__ . '/goods_offers.json'), true);
$portal = json_decode(file_get_contents(__DIR__ . '/bitrixGoods.json'), true)['result'];

// Карточки портала по артикулу.
$byArticle = [];
foreach ($portal as $card) {
    $article = (string)($card['PROPERTY_117']['value'] ?? '');
    if ($article !== '') {
        $byArticle[$article] = $card;
    }
}

echo $apply ? "REZHIM: zapis v portal\n" : "REZHIM: tolko plan, portal ne menyaem (dobavte --apply)\n";
echo 'Predlozheniy v vygruzke: ' . count($offers) . ', kartochek v portale: ' . count($portal) . "\n\n";

$total    = count($offers);
$toAdd    = 0;   // сколько карточек надо создать
$toUpdate = 0;   // сколько надо исправить
$added    = 0;   // сколько создали на самом деле
$updated  = 0;   // сколько исправили на самом деле
$same     = 0;
$manual   = 0;
$failed   = 0;
$actions  = 0;
$number   = 0;

foreach ($offers as $offer) {
    $number++;
    $article = $offer['artikul'];
    $name    = $offer['nazvanie'];
    $price   = $offer['tsena'];

    // Артикула нет — сопоставить не с чем, это два тёзки LION'S MANE.
    if ($article === '') {
        $manual++;
        printf("[%3d/%d] RUCHNAYA RAZBORKA  bez artikula: %s\n", $number, $total, $name);
        continue;
    }

    $card = $byArticle[$article] ?? null;

    // --- Карточки нет: создаём -------------------------------------------
    if ($card === null) {
        // Своего XML_ID у предложения в выгрузке нет, собираем из артикула:
        // он уникален во всей выгрузке.
        $fields = [
            'NAME'         => $name,
            'CATALOG_ID'   => 19,
            'SECTION_ID'   => 7,
            'ACTIVE'       => $offer['aktivnost'] ? 'Y' : 'N',
            'XML_ID'       => 'RCRM-SKU-' . $article,
            'CURRENCY_ID'  => 'BYN',
            'PROPERTY_113' => ['value' => 'Fungiline'],
            'PROPERTY_115' => ['value' => $offer['gruppa']],
            'PROPERTY_117' => ['value' => $article],
        ];
        if ($price !== null) {
            $fields['PRICE'] = $price;
        }

        $toAdd++;
        printf("[%3d/%d] SOZDAT    artikul %-6s %s, tsena %s\n", $number, $total, $article, $name, $price ?? 'net');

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

    // --- Карточка есть: смотрим, что в ней разошлось с выгрузкой ----------
    $wrong = [];
    if ($card['NAME'] !== $name) {
        $wrong[] = sprintf('imya "%s" -> "%s"', $card['NAME'], $name);
    }
    if ($price !== null && round((float)$card['PRICE'], 2) !== round((float)$price, 2)) {
        $wrong[] = sprintf('tsena %s -> %s', $card['PRICE'] === null ? 'net' : $card['PRICE'], $price);
    }
    if ($card['CURRENCY_ID'] !== null && $card['CURRENCY_ID'] !== 'BYN') {
        $wrong[] = sprintf('valyuta %s -> BYN', $card['CURRENCY_ID']);
    }

    if ($wrong === []) {
        $same++;
        printf("[%3d/%d] SOVPADAET artikul %-6s %s\n", $number, $total, $article, $name);
        continue;
    }

    $fields = ['NAME' => $name, 'CURRENCY_ID' => 'BYN'];
    if ($price !== null) {
        $fields['PRICE'] = $price;
    }

    $toUpdate++;
    printf("[%3d/%d] PRAVIT    artikul %-6s ID %-4s %s\n", $number, $total, $article, $card['ID'], implode('; ', $wrong));

    if ($limit > 0 && $actions >= $limit) {
        echo "         (limit $limit ischerpan, dalshe tolko plan)\n";
        continue;
    }

    if ($apply) {
        $actions++;
        $response = postJson($api . 'crm.product.update', ['id' => $card['ID'], 'fields' => $fields]);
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

echo "\nITOGO\n";
printf("  sozdat:          %-4d vypolneno: %d
", $toAdd, $added);
printf("  ispravit:        %-4d vypolneno: %d
", $toUpdate, $updated);
printf("  sovpadalo srazu: %d\n", $same);
printf("  bez artikula:    %d\n", $manual);
printf("  oshibok:         %d\n", $failed);

if (!$apply) {
    echo "\nEto byl tolko plan. Chtoby vypolnit: php fixGoods.php --apply\n";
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
