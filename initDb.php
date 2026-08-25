<?php
/**
 * Создание таблиц SQLite по db/schema.sql.
 *
 *   php initDb.php                 — создать/дополнить БД по пути из конфига
 *   php initDb.php var/test.sqlite — то же, но в указанный файл
 *
 * Запускать можно локально и залить готовый .sqlite на сервер: на хостинге
 * нет shell, а схема одинаковая. Повторный запуск безопасен — в схеме
 * везде IF NOT EXISTS, существующие данные не трогаются.
 */

$root = __DIR__;

// Конфиг: сначала над корнем проекта (вне веб-каталога), потом в нём, потом .env.
$dbPath = '';
foreach ([dirname($root) . '/config.php', $root . '/config.php'] as $candidate) {
    if (is_readable($candidate)) {
        $config = require $candidate;
        $dbPath = is_array($config) ? (string)($config['DB_PATH'] ?? '') : '';
        echo "Конфиг: $candidate\n";
        break;
    }
}
if ($dbPath === '' && is_readable($root . '/.env')) {
    foreach (file($root . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if (strpos($line, 'DB_PATH=') === 0) {
            $dbPath = trim(substr($line, 8), "\"'");
            echo "Конфиг: {$root}/.env\n";
        }
    }
}

// Аргумент командной строки перебивает конфиг.
if (!empty($argv[1])) {
    $dbPath = $argv[1];
}
if ($dbPath === '') {
    $dbPath = 'var/integration.sqlite';
}

// Относительный путь считаем от корня проекта.
if (!preg_match('~^([A-Za-z]:[\\\\/]|/)~', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, '/');
}

$schemaFile = $root . '/db/schema.sql';
if (!is_readable($schemaFile)) {
    exit("Нет файла схемы: $schemaFile\n");
}

$dir = dirname($dbPath);
if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
    exit("Не удалось создать каталог: $dir\n");
}

$existed = file_exists($dbPath);
echo 'Файл БД: ' . $dbPath . ($existed ? " (уже есть, дополняем)\n" : " (создаём)\n");

if (!extension_loaded('pdo_sqlite')) {
    exit("Расширение pdo_sqlite выключено — включить в php.ini.\n");
}

$pdo = new PDO('sqlite:' . $dbPath, null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec(file_get_contents($schemaFile));

echo "\nТаблицы:\n";
$sql = "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name";
foreach ($pdo->query($sql) as $row) {
    $count = (int)$pdo->query('SELECT COUNT(*) FROM "' . $row['name'] . '"')->fetchColumn();
    printf("  %-12s строк: %d\n", $row['name'], $count);
}

echo "\nГотово.\n";
