<?php

function loadEnv(string $path): array
{
    $vars = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim(trim($value), "\"'");

        $vars[$key] = $value;
        $_ENV[$key] = $value;
        putenv("$key=$value");
    }
    return $vars;
}

loadEnv(__DIR__ . '/.env');
$urlBitrixApi = getenv('URL_INCOMING_BITRIX');
// Список товаров берём из портала, а не из сохранённого ids.json: в том файле
// лежала только первая страница ответа (50 из 88, «next»: 50), поэтому в прошлый
// раз у 38 товаров валюта так и осталась старой. catalog.product.list отдаёт
// по 50 позиций за раз — идём страницами по полю next, пока они не кончатся.
$goods = [];
$start = 0;

while (true) {
    $page = postJson($urlBitrixApi . "catalog.product.list", [
        "select" => ["id", "iblockId", "name"],
        "filter" => ["iblockId" => 19],
        "order"  => ["id" => "ASC"],
        "start"  => $start,
    ])["data"] ?? [];

    $rows  = $page["result"]["products"] ?? [];
    $goods = array_merge($goods, $rows);

    echo "Stranitsa s $start: polucheno " . count($rows) . ", vsego v portale " . ($page["total"] ?? '?') . "\n";

    if (!isset($page["next"]) || $rows === []) {
        break;
    }
    $start = $page["next"];
    usleep(500 * 1000);
}

echo "Tovarov k obnovleniyu: " . count($goods) . "\n\n";

$updated = 0;
$noPrice = 0;
$failed  = 0;
$number  = 0;

foreach ($goods as $good) {
    $number++;
    $productId = $good["id"];

    $prices = postJson($urlBitrixApi . "catalog.price.list", [
        "select" => ["id", "productId", "price", "currency"],
        "filter" => [ "productId" => $productId ]
    ])["data"]["result"]["prices"] ?? [];
    usleep(500 * 1000);

    if (empty($prices)) {
        $noPrice++;
        printf("[%d/%d] BEZ TSENY  tovar %s (%s)\n", $number, count($goods), $productId, $good["name"]);
        continue;
    }

    // У товара может быть несколько типов цен — проходим все, чтобы валюта
    // не осталась старой ни у одной строки.
    foreach ($prices as $price) {
        $response = postJson($urlBitrixApi . "catalog.price.update", [
            "id"     => $price["id"],
            "fields" => [ "price" => $price["price"], "currency" => "BYN" ]
        ]);
        usleep(500 * 1000);

        if (isset($response["data"]["result"])) {
            $updated++;
            printf(
                "[%d/%d] OK         tovar %-4s tsena %s: %s %s -> BYN  (%s)\n",
                $number,
                count($goods),
                $productId,
                $price["id"],
                $price["price"],
                $price["currency"],
                $good["name"]
            );
        } else {
            $failed++;
            $error = $response["error"]
                ?? trim(($response["data"]["error"] ?? '') . ' ' . ($response["data"]["error_description"] ?? ''));
            if ($error === '') {
                $error = 'HTTP ' . $response["code"] . ': ' . substr($response["body"], 0, 300);
            }
            printf(
                "[%d/%d] OSHIBKA    tovar %s, tsena %s: %s\n",
                $number,
                count($goods),
                $productId,
                $price["id"],
                $error
            );
        }
    }
}

printf("\nObnovleno tsen: %d, tovarov bez tseny: %d, oshibok: %d\n", $updated, $noPrice, $failed);
echo "Конец скрипта";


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
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $body  = curl_exec($ch);
    $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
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

    $line = sprintf(
        "[%s] [%s] %s: %s\n",
        date('Y-m-d H:i:s'),
        $id,
        $type,
        $message
    );

    file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}