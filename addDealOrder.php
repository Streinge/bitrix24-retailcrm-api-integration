<?php
/**
 * Разовая правка: вписать в deal_orders уже созданный заказ.
 *
 * Зачем: сделка 1869 ушла в RetailCRM ещё до того, как появилась таблица
 * deal_orders, и воркер про этот заказ не знает. Первое же изменение сделки
 * он принял бы за новую и полез создавать заказ заново — получил бы
 * «already exists» и только потом свернул на редактирование. Строка ниже
 * убирает этот лишний круг.
 *
 * Запуск: php addDealOrder.php
 * Повторный запуск безопасен: строка не задваивается, а обновляется.
 */

$dealId      = '1869';
$externalId  = 'B24-1869';
$orderId     = 12171;
$orderNumber = '12171A';

$config = require __DIR__ . '/config.php';

$dbPath = $config['DB_PATH'] ?? 'var/integration.sqlite';
if ($dbPath[0] !== '/' && strpos($dbPath, ':') === false) {
    $dbPath = __DIR__ . '/' . $dbPath;
}
echo "Baza: $dbPath\n";

$pdo = new PDO('sqlite:' . $dbPath, null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// Таблицу создаёт воркер при первом запуске — здесь может ещё не быть.
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS deal_orders (
        deal_id      TEXT PRIMARY KEY,
        external_id  TEXT NOT NULL,
        order_id     INTEGER,
        order_number TEXT,
        response     TEXT,
        created_at   TEXT NOT NULL,
        updated_at   TEXT NOT NULL
    )'
);

$now = date('Y-m-d H:i:s');
$pdo->prepare(
    'INSERT INTO deal_orders (deal_id, external_id, order_id, order_number, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, ?)
     ON CONFLICT(deal_id) DO UPDATE SET
         external_id  = excluded.external_id,
         order_id     = excluded.order_id,
         order_number = excluded.order_number,
         updated_at   = excluded.updated_at'
)->execute([$dealId, $externalId, $orderId, $orderNumber, $now, $now]);

echo "\nStroki v deal_orders:\n";
foreach ($pdo->query('SELECT deal_id, external_id, order_id, order_number, updated_at FROM deal_orders ORDER BY deal_id') as $row) {
    printf(
        "  sdelka %-8s zakaz %-8s nomer %-10s %s\n",
        $row['deal_id'],
        $row['order_id'] ?: '-',
        $row['order_number'] ?: '-',
        $row['updated_at']
    );
}

echo "\nGotovo.\n";
