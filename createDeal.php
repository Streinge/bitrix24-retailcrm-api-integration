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

$contacts = postJson($urlBitrixApi . "crm.contact.list", [
    'filter' => ['UF_CRM_1787572401' => 45],
    'select' => [
        'ID',
        'NAME',
        'PHONE',
        'ADDRESS',
        'ADDRESS_CITY',
        'ADDRESS_POSTAL_CODE',
        'COMMENTS',
        'UF_CRM_1787592753117',
        'UF_CRM_1787592776882',
        'UF_CRM_1787592879963',
        'UF_CRM_1787592949305',
        'UF_CRM_1787592965531',
        'UF_CRM_1787592978713',
        'UF_CRM_1787593119819',
    ],
    'order' => ['ID' => 'ASC'],
    'start' => 0,
    ])["data"]["result"] ?? [];


foreach ($contacts as $contact) {

if (in_array((string)$contact['ID'], ["819"])) {
    continue;
}

var_dump($contact);


$fields = [
    'fields' => [
        'TITLE'                => $contact['NAME'],
        'CONTACT_ID'           => $contact['ID'],
        'CATEGORY_ID'          => 17,
        'STAGE_ID'             => 'C17:NEW',
        'UF_CRM_1787644841482' => $contact['UF_CRM_1787592753117'],
        'UF_CRM_1787644852236' => $contact['UF_CRM_1787592776882'],
        'UF_CRM_1787644862469' => $contact['UF_CRM_1787592879963'],
        'UF_CRM_1787644871222' => $contact['UF_CRM_1787592949305'],
        'UF_CRM_1787644885100' => $contact['UF_CRM_1787592965531'],
        'UF_CRM_1787644891681' => $contact['UF_CRM_1787592978713'],
        'UF_CRM_1787644902140' => $contact['UF_CRM_1787593119819'],
    ],
    'params' => ['REGISTER_SONET_EVENT' => 'N'],
];
    var_dump(postJson($urlBitrixApi . "crm.deal.add", $fields));
    usleep(500 * 1000);
    break;

}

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