<?php
/**
 * Создание/обновление схемы БД (SQLite).
 *
 *   php tools/db_init.php            — показать, что будет сделано
 *   php tools/db_init.php --apply    — применить db/schema.sql
 *
 * Схема пишется через CREATE TABLE IF NOT EXISTS, поэтому повторный
 * запуск безопасен и существующие данные не трогает.
 */

require_once __DIR__ . '/_bootstrap.php';

Runner::boot('db_init');

$apply = Runner::isApply();
$path = Db::resolvePath();

Runner::header('ИНИЦИАЛИЗАЦИЯ БД' . ($apply ? '  [ПРИМЕНЯЕМ]' : '  [DRY-RUN]'));
Runner::out('файл БД:      ' . $path);
Runner::out('существует:   ' . (file_exists($path) ? 'да, ' . filesize($path) . ' байт' : 'нет, будет создан'));
Runner::out('pdo_sqlite:   ' . (extension_loaded('pdo_sqlite') ? 'есть' : 'НЕТ — обратиться к хостеру'));
Runner::out('схема:        ' . dirname(__DIR__) . '/db/schema.sql');

if (!extension_loaded('pdo_sqlite')) {
    Runner::out('');
    Runner::out('Без расширения pdo_sqlite дальше идти нельзя.');
    Runner::saveReport();
    exit(1);
}

if (!$apply) {
    $existing = [];
    if (file_exists($path)) {
        try {
            $existing = Db::instance()->tables();
        } catch (Throwable $e) {
            Runner::out('не удалось прочитать текущую БД: ' . $e->getMessage());
        }
    }
    Runner::out('');
    Runner::out('сейчас в БД таблиц: ' . count($existing) . ($existing ? ' (' . implode(', ', $existing) . ')' : ''));
    Runner::out('');
    Runner::out('DRY-RUN: схема не применялась. Запустить с --apply.');
    Runner::saveReport();
    exit(0);
}

$db = Db::instance();
$db->migrate();

$tables = $db->tables();
Runner::out('');
Runner::out('Схема применена. Таблицы: ' . implode(', ', $tables));

// Файл БД не должен быть доступен из веба.
$dir = dirname($path);
$htaccess = $dir . '/.htaccess';
if (is_dir($dir) && !file_exists($htaccess)) {
    @file_put_contents($htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
    Runner::out('Создан ' . $htaccess . ' — каталог закрыт от веба.');
}
@chmod($path, 0640);

Runner::out('Отчёт: ' . Runner::saveReport(['path' => $path, 'tables' => $tables]));
