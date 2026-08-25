<?php
/**
 * Общая обвязка служебных скриптов из tools/.
 *
 * Скрипты должны запускаться и из CLI, и по HTTP: на хостинге нет доступа
 * к командной строке, крон дёргает URL из панели управления.
 *
 * HTTP-запуск разрешён только при совпадении ?secret= с RUN_SECRET из .env.
 * Пустой RUN_SECRET = HTTP-запуск запрещён.
 *
 * По умолчанию любой скрипт работает в режиме dry-run: ничего не пишет
 * в Битрикс24 и RetailCRM, только показывает план. Запись — только с --apply.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Env.php';
require_once dirname(__DIR__) . '/src/Normalize.php';
require_once dirname(__DIR__) . '/src/Bitrix24.php';
require_once dirname(__DIR__) . '/src/RetailCrm.php';
require_once dirname(__DIR__) . '/src/Db.php';

Env::load();

final class Runner
{
    /** @var bool */
    public static $isCli;
    /** @var array<string,string> */
    private static $options = [];
    /** @var string[] */
    private static $lines = [];
    /** @var string */
    private static $name = 'tool';

    public static function boot(string $name): void
    {
        self::$name = $name;
        self::$isCli = (PHP_SAPI === 'cli');

        if (self::$isCli) {
            self::parseCliOptions();
        } else {
            self::guardHttp();
            self::parseHttpOptions();
            header('Content-Type: text/plain; charset=utf-8');
        }

        set_time_limit(0);
        ignore_user_abort(true);
    }

    private static function guardHttp(): void
    {
        $expected = (string)Env::get('RUN_SECRET', '');
        $given = (string)($_GET['secret'] ?? '');

        if ($expected === '' || !hash_equals($expected, $given)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo "403 Forbidden\n";
            exit;
        }
    }

    private static function parseCliOptions(): void
    {
        global $argv;
        foreach (array_slice((array)$argv, 1) as $arg) {
            if (strpos($arg, '--') !== 0) {
                continue;
            }
            $arg = substr($arg, 2);
            if (strpos($arg, '=') !== false) {
                [$k, $v] = explode('=', $arg, 2);
                self::$options[$k] = $v;
            } else {
                self::$options[$arg] = '1';
            }
        }
    }

    private static function parseHttpOptions(): void
    {
        foreach ($_GET as $k => $v) {
            if ($k === 'secret') {
                continue;
            }
            self::$options[(string)$k] = is_scalar($v) ? (string)$v : '1';
        }
    }

    public static function opt(string $key, ?string $default = null): ?string
    {
        $value = self::$options[$key] ?? null;
        return ($value === null || $value === '') ? $default : $value;
    }

    public static function flag(string $key): bool
    {
        $value = self::$options[$key] ?? '0';
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    /** Режим записи. Без него — только план. */
    public static function isApply(): bool
    {
        return self::flag('apply');
    }

    public static function out(string $line = ''): void
    {
        self::$lines[] = $line;
        echo $line . "\n";
        if (!self::$isCli) {
            flush();
        }
    }

    public static function header(string $title): void
    {
        self::out(str_repeat('=', 72));
        self::out($title);
        self::out(str_repeat('=', 72));
    }

    /** Сохраняет текстовый отчёт и произвольные данные в var/. */
    public static function saveReport(?array $data = null): string
    {
        $dir = dirname(__DIR__) . '/var';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $htaccess = $dir . '/.htaccess';
        if (is_dir($dir) && !file_exists($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
        }

        $stamp = date('Ymd-His');
        $mode = self::isApply() ? 'apply' : 'dry';
        $txt = $dir . '/' . self::$name . '-' . $mode . '-' . $stamp . '.txt';
        @file_put_contents($txt, implode("\n", self::$lines) . "\n");

        if ($data !== null) {
            $json = $dir . '/' . self::$name . '-' . $mode . '-' . $stamp . '.json';
            @file_put_contents($json, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        }

        return $txt;
    }

    /**
     * Клиент Битрикс24 с логированием повторов в общий вывод.
     *
     * $throttleMs позволяет скрипту задать паузу между вызовами жёстче,
     * чем стоит в .env (импорт товаров держит 500 мс = 2 запроса/сек).
     */
    public static function bitrix(?int $throttleMs = null): Bitrix24
    {
        return new Bitrix24(
            (string)Env::require('URL_INCOMING_BITRIX'),
            $throttleMs ?? Env::int('B24_THROTTLE_MS', 500),
            Env::int('B24_TIMEOUT', 30),
            static function (string $line): void {
                Runner::out('  ! ' . $line);
            }
        );
    }

    /** Читает json-файл из корня проекта. */
    public static function readJson(string $relativePath): array
    {
        $path = dirname(__DIR__) . '/' . ltrim($relativePath, '/');
        if (!is_readable($path)) {
            throw new RuntimeException("Файл не найден или недоступен: {$path}");
        }
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data)) {
            throw new RuntimeException("Не удалось разобрать JSON: {$path}");
        }
        return $data;
    }
}
