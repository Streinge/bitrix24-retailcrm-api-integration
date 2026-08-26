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

// crm.contact.list отдаёт по 50 записей за раз, поэтому идём страницами:
// в ответе есть next — с какого номера просить следующую порцию.
$contacts = [];
$start = 0;

while (true) {
    $page = postJson($urlBitrixApi . "crm.contact.list", [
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
        'start' => $start,
    ])["data"] ?? [];

    $rows = $page["result"] ?? [];
    $contacts = array_merge($contacts, $rows);

    echo "Stranitsa s $start: polucheno " . count($rows) . ", vsego v portale " . ($page["total"] ?? '?') . "\n";

    if (!isset($page["next"]) || $rows === []) {
        break;
    }
    $start = $page["next"];
    usleep(500 * 1000);
}

echo "Kontaktov k obrabotke: " . count($contacts) . "\n\n";

$created = 0;
$number  = 0;

foreach ($contacts as $contact) {
    $number++;

if (in_array((string)$contact['ID'], ["819", "821"])) {
    continue;
}

    // Повторяем, пока сделка не создастся: скрипт разовый и запускается руками,
    // терять контакт из-за секундной ошибки портала незачем.
    $attempt = 0;
    while (true) {
        $attempt++;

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

        $response = postJson($urlBitrixApi . "crm.deal.add", $fields);
        $dealId   = $response['data']['result'] ?? null;

        if ($dealId) {
            $created++;
            printf(
                "[%d/%d] OK   kontakt %s (%s) -> sdelka %s%s\n",
                $number,
                count($contacts),
                $contact['ID'],
                $contact['NAME'],
                $dealId,
                $attempt > 1 ? " (s popytki $attempt)" : ''
            );
            break;
        }

        // Ошибка: показываем текст целиком и пробуем ещё раз.
        $error = $response['error']
            ?? trim(($response['data']['error'] ?? '') . ' ' . ($response['data']['error_description'] ?? ''));
        if ($error === '') {
            $error = 'HTTP ' . $response['code'] . ': ' . substr($response['body'], 0, 300);
        }

        printf(
            "[%d/%d] OSHIBKA kontakt %s, popytka %d: %s\n         povtor cherez 5 sek, prervat - Ctrl+C\n",
            $number,
            count($contacts),
            $contact['ID'],
            $attempt,
            $error
        );
        sleep(5);
    }

    usleep(500 * 1000);

}

echo "\nSozdano sdelok: $created iz " . count($contacts) . "\n";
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