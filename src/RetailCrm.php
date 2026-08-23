<?php
/**
 * Клиент RetailCRM API v5.
 *
 * Проверено по актуальной спецификации (rest-api-docs.retailcrm.ru/v5):
 *   - авторизация: заголовок X-API-KEY;
 *   - тело запросов: application/x-www-form-urlencoded, объект заказа едет
 *     в поле order одной JSON-строкой, магазин — в поле site;
 *   - создание заказа: POST /api/v5/orders/create, разрешение order_write,
 *     ответ 201 {success, id, order};
 *   - редактирование:  POST /api/v5/orders/{externalId}/edit?by=externalId|id.
 */

class RetailCrmException extends RuntimeException
{
    /** @var array */
    public $errors = [];
    /** @var int */
    public $httpStatus = 0;

    public function __construct(string $message, array $errors = [], int $httpStatus = 0)
    {
        parent::__construct($message);
        $this->errors = $errors;
        $this->httpStatus = $httpStatus;
    }
}

class RetailCrm
{
    /** @var string */
    private $baseUrl;
    /** @var string */
    private $apiKey;
    /** @var string */
    private $site;
    /** @var int */
    private $timeout;
    /** @var int */
    private $throttleMs;
    /** @var float */
    private $lastCallAt = 0.0;
    /** @var int */
    public $callCount = 0;

    public function __construct(string $baseUrl, string $apiKey, string $site = '', int $timeout = 30, int $throttleMs = 150)
    {
        $baseUrl = trim($baseUrl);
        if ($baseUrl === '') {
            throw new RuntimeException('Не задан URL RetailCRM');
        }
        if (trim($apiKey) === '') {
            throw new RuntimeException('Не задан API-ключ RetailCRM');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey = trim($apiKey);
        $this->site = $site;
        $this->timeout = $timeout;
        $this->throttleMs = $throttleMs;
    }

    // ------------------------------------------------------------------ заказы

    /**
     * Создание заказа. Возвращает внутренний ID заказа RetailCRM.
     *
     * Внешний ID заказа задаём сами ($order['externalId'] = 'B24-<id сделки>') —
     * это даёт идемпотентность: повторная доставка вебхука приведёт к edit,
     * а не ко второму заказу.
     */
    public function orderCreate(array $order, ?string $site = null): array
    {
        $params = ['order' => $this->encode($order)];
        $site = $site ?? $this->site;
        if ($site !== '') {
            $params['site'] = $site;
        }

        return $this->post('/api/v5/orders/create', $params);
    }

    /**
     * Редактирование заказа.
     *
     * ВНИМАНИЕ: не переданные в items товары удаляются из заказа —
     * состав всегда отправляем целиком.
     */
    public function orderEdit(string $id, array $order, string $by = 'externalId', ?string $site = null): array
    {
        $params = ['order' => $this->encode($order), 'by' => $by];
        $site = $site ?? $this->site;
        if ($site !== '') {
            $params['site'] = $site;
        }

        return $this->post('/api/v5/orders/' . rawurlencode($id) . '/edit', $params);
    }

    /** Требует разрешения order_read (появится после пробного периода). */
    public function orderGet(string $id, string $by = 'externalId', ?string $site = null): array
    {
        $query = ['by' => $by];
        $site = $site ?? $this->site;
        if ($site !== '') {
            $query['site'] = $site;
        }
        return $this->get('/api/v5/orders/' . rawurlencode($id), $query);
    }

    /** Требует разрешения order_read. */
    public function ordersList(array $filter = [], int $page = 1, int $limit = 100): array
    {
        return $this->get('/api/v5/orders', [
            'filter' => $filter,
            'page'   => $page,
            'limit'  => $limit,
        ]);
    }

    /** История изменений заказов — основной способ узнать об обновлениях (order_read). */
    public function ordersHistory(array $filter = [], int $limit = 100): array
    {
        return $this->get('/api/v5/orders/history', [
            'filter' => $filter,
            'limit'  => $limit,
        ]);
    }

    // --------------------------------------------------------------- справочники

    /** Требует reference_read. Проверка кода магазина для order[site]. */
    public function sites(): array
    {
        return $this->get('/api/v5/reference/sites');
    }

    /** Требует reference_read. Нужен для сопоставления стадий сделок и статусов заказов. */
    public function statuses(): array
    {
        return $this->get('/api/v5/reference/statuses');
    }

    /** Простейшая проверка ключа и его прав. */
    public function credentials(): array
    {
        return $this->get('/api/v5/credentials');
    }

    // ------------------------------------------------------------------- транспорт

    private function encode(array $data): string
    {
        return (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function get(string $path, array $query = []): array
    {
        $url = $this->baseUrl . $path;
        if ($query) {
            $url .= '?' . http_build_query($query);
        }
        return $this->request('GET', $url, null);
    }

    private function post(string $path, array $params): array
    {
        return $this->request('POST', $this->baseUrl . $path, http_build_query($params));
    }

    private function request(string $method, string $url, ?string $body): array
    {
        $this->throttle();
        $this->callCount++;

        $ch = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => [
                'X-API-KEY: ' . $this->apiKey,
                'Content-Type: application/x-www-form-urlencoded',
            ],
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = (string)$body;
        }
        curl_setopt_array($ch, $options);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            throw new RetailCrmException("Сетевая ошибка RetailCRM ({$url}): [{$errno}] {$error}");
        }

        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            throw new RetailCrmException(
                'RetailCRM вернул не JSON (HTTP ' . $status . '): ' . mb_substr((string)$raw, 0, 300),
                [],
                $status
            );
        }

        if ($status >= 400 || empty($decoded['success'])) {
            $message = (string)($decoded['errorMsg'] ?? 'неизвестная ошибка');
            $errors = (array)($decoded['errors'] ?? []);
            $details = $errors ? ' | ' . json_encode($errors, JSON_UNESCAPED_UNICODE) : '';
            throw new RetailCrmException(
                "RetailCRM отклонил запрос (HTTP {$status}): {$message}{$details}",
                $errors,
                $status
            );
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
}
