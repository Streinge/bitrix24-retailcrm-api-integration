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
$data = json_decode(file_get_contents(__DIR__ . '/clientsWithIdPretty.json'), true);

$contacts = $data["customers"];



foreach ($contacts as $contact) {

    $total_summ = $contact['total_summ'] ?? '';
    $average_summ = $contact['average_summ'] ?? '';

    $totalSumm = (!empty($total_summ)) ? $total_summ . '|BYN' : '';
    $averageSumm = (!empty($average_summ)) ? $average_summ . '|BYN' : '';

    $fields = [
        'fields' => [
            'NAME'                 => $contact['nick_name'] ?? '',
            'TYPE_ID'              => 'CLIENT',
            'SOURCE_ID'            => 'OTHER',
            'OPENED'               => 'Y',
            'ASSIGNED_BY_ID'       => 1,
            'ADDRESS'              => $contact['address'] ?? '',
            'ADDRESS_CITY'         => $contact['city'] ?? '',
            'ADDRESS_POSTAL_CODE'  => $contact['index'] ?? '',
            'COMMENTS'             => $contact['notes'] ?? '',
            'PHONE'                => [
                ['VALUE' => '+' . $contact['phone'] ?? '', 'VALUE_TYPE' => 'MOBILE', 'TYPE_ID' => 'PHONE'],
            ],
            'UF_CRM_1787572401'    => 45,
            'UF_CRM_1787592753117' => $totalSumm,
            'UF_CRM_1787592949305' => $averageSumm,
            'UF_CRM_1787592776882' => $contact['created_at'] ?? '',
            'UF_CRM_1787592879963' => $contact['first_order'] ?? '',
            'UF_CRM_1787592965531' => $contact['last_order'] ?? '',
            'UF_CRM_1787592978713' => $contact['orders_count'] ?? '',
            'UF_CRM_1787593119819' => $contact['id'] ?? '',
        ],
        'params' => ['REGISTER_SONET_EVENT' => 'N'],
    ];

    var_dump(postJson($urlBitrixApi . "crm.contact.add", $fields));
    usleep(500 * 1000);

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