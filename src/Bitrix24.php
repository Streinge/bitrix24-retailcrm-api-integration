<?php
/**
 * Клиент REST API Битрикс24 через входящий вебхук.
 * Без зависимостей: cURL + json.
 */

class Bitrix24Exception extends RuntimeException
{
    /** @var string */
    public $bitrixError = '';
    /** @var string */
    public $method = '';

    public function __construct(string $message, string $bitrixError = '', string $method = '')
    {
        parent::__construct($message);
        $this->bitrixError = $bitrixError;
        $this->method = $method;
    }
}

class Bitrix24
{
    /** @var string Полный префикс вида https://portal/rest/1/token/ */
    private $endpoint;
    /** @var int */
    private $throttleMs;
    /** @var int */
    private $timeout;
    /** @var float */
    private $lastCallAt = 0.0;
    /** @var int Счётчик вызовов — попадает в отчёт. */
    public $callCount = 0;
    /** @var callable|null Логгер: function(string $line): void */
    private $logger;

    /**
     * $baseUrl — ПОЛНЫЙ адрес вебхука: https://portal/rest/1/<код вебхука>/
     * Ничего к нему не приклеивается: раньше сюда домешивался TOKEN_BITRIX
     * и при уже полном URL получался несуществующий метод (ERROR_METHOD_NOT_FOUND).
     */
    public function __construct(string $baseUrl, int $throttleMs = 500, int $timeout = 30, ?callable $logger = null)
    {
        $baseUrl = trim($baseUrl);
        if ($baseUrl === '') {
            throw new RuntimeException('Не задан URL_INCOMING_BITRIX');
        }

        $this->endpoint = rtrim($baseUrl, '/') . '/';
        $this->throttleMs = $throttleMs;
        $this->timeout = $timeout;
        $this->logger = $logger;
    }

    /** Полный URL, на который уйдёт вызов метода — для отладочного вывода. */
    public function urlFor(string $method): string
    {
        return $this->endpoint . $method . '.json';
    }

    /**
     * Вызов метода REST. Возвращает содержимое поля result.
     *
     * @param  array $params
     * @return mixed
     */
    public function call(string $method, array $params = [])
    {
        $attempt = 0;
        $maxAttempts = 5;

        while (true) {
            $attempt++;
            $this->throttle();
            $response = $this->request($method, $params);
            $this->callCount++;

            if (isset($response['error'])) {
                $code = (string)$response['error'];
                $descr = (string)($response['error_description'] ?? '');

                // Лимит запросов и временные сбои — повторяем с нарастающей паузой.
                $retryable = in_array($code, ['QUERY_LIMIT_EXCEEDED', 'OPERATION_TIME_LIMIT', 'INTERNAL_SERVER_ERROR'], true);
                if ($retryable && $attempt < $maxAttempts) {
                    $this->log("retry {$method}: {$code} (попытка {$attempt})");
                    usleep((int)(500000 * pow(2, $attempt - 1)));
                    continue;
                }

                throw new Bitrix24Exception("Битрикс24 вернул ошибку по методу {$method}: {$code} {$descr}", $code, $method);
            }

            if (!array_key_exists('result', $response)) {
                throw new Bitrix24Exception("Битрикс24 вернул ответ без result по методу {$method}", '', $method);
            }

            return $response['result'];
        }
    }

    /**
     * Постраничная выборка списочного метода (crm.*.list).
     * Возвращает все элементы разом.
     */
    public function listAll(string $method, array $params = [], int $hardLimit = 10000): array
    {
        $items = [];
        $start = 0;

        do {
            $params['start'] = $start;
            $this->throttle();
            $response = $this->request($method, $params);
            $this->callCount++;

            if (isset($response['error'])) {
                throw new Bitrix24Exception(
                    "Битрикс24 вернул ошибку по методу {$method}: {$response['error']} " . ($response['error_description'] ?? ''),
                    (string)$response['error'],
                    $method
                );
            }

            $chunk = $response['result'] ?? [];
            // Некоторые методы (catalog.*) кладут список внутрь именованного ключа.
            if (is_array($chunk) && !isset($chunk[0]) && count($chunk) === 1) {
                $inner = reset($chunk);
                if (is_array($inner)) {
                    $chunk = $inner;
                }
            }
            if (!is_array($chunk)) {
                break;
            }

            foreach ($chunk as $row) {
                $items[] = $row;
            }

            $start = isset($response['next']) ? (int)$response['next'] : 0;
        } while ($start > 0 && count($items) < $hardLimit);

        return $items;
    }

    private function request(string $method, array $params): array
    {
        $url = $this->endpoint . $method . '.json';
        $body = http_build_query($params);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        ]);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            throw new Bitrix24Exception("Сетевая ошибка при вызове {$method}: [{$errno}] {$error}", '', $method);
        }

        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            $preview = mb_substr((string)$raw, 0, 300);
            throw new Bitrix24Exception("Битрикс24 вернул не JSON по методу {$method} (HTTP {$status}): {$preview}", '', $method);
        }

        return $decoded;
    }

    private function throttle(): void
    {
        if ($this->throttleMs <= 0) {
            return;
        }
        $elapsedMs = (microtime(true) - $this->lastCallAt) * 1000;
        if ($this->lastCallAt > 0 && $elapsedMs < $this->throttleMs) {
            usleep((int)(($this->throttleMs - $elapsedMs) * 1000));
        }
        $this->lastCallAt = microtime(true);
    }

    private function log(string $line): void
    {
        if ($this->logger !== null) {
            ($this->logger)($line);
        }
    }
}
