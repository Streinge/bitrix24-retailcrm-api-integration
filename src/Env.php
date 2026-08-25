<?php
/**
 * Загрузчик конфигурации без сторонних зависимостей (Composer на хостинге нет).
 *
 * Конфиг — PHP-массив «ключ => значение», а не .env. Сервер на nginx:
 * .htaccess не работает, и .env браузер отдал бы текстом вместе с токенами.
 * PHP-файл в тех же условиях выполняется и отдаёт пустое тело.
 *
 * Порядок поиска:
 *   1. <родительская папка проекта>/config.php  — предпочтительно: вне веб-корня;
 *   2. <корень проекта>/config.php              — если положить выше некуда;
 *   3. <корень проекта>/.env                    — старый формат, запасной.
 */

class Env
{
    /** @var array<string,string> */
    private static $vars = [];
    /** @var bool */
    private static $loaded = false;

    public static function load(?string $path = null): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;

        $root = dirname(__DIR__);

        // 1. config.php: сначала над корнем проекта (вне веб-каталога), потом в нём.
        $candidates = $path !== null
            ? [$path]
            : [dirname($root) . '/config.php', $root . '/config.php'];

        foreach ($candidates as $configPath) {
            if (substr($configPath, -4) !== '.php' || !is_readable($configPath)) {
                continue;
            }
            $config = require $configPath;
            if (is_array($config)) {
                foreach ($config as $key => $value) {
                    self::$vars[(string)$key] = is_scalar($value) ? (string)$value : '';
                }
            }
            self::$vars['CONFIG_FILE'] = $configPath;
            return;
        }

        // 2. .env — старый формат, оставлен как запасной.
        $path = $path ?: $root . '/.env';
        if (!is_readable($path)) {
            return;
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);

            // Снимаем кавычки, если значение обёрнуто.
            $len = strlen($value);
            if ($len >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[$len - 1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            self::$vars[$key] = $value;
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        self::load();
        $value = self::$vars[$key] ?? getenv($key);
        if ($value === false || $value === null || $value === '') {
            return $default;
        }
        return (string)$value;
    }

    public static function require(string $key): string
    {
        $value = self::get($key);
        if ($value === null) {
            throw new RuntimeException("В config.php не задан обязательный параметр {$key}");
        }
        return $value;
    }

    public static function int(string $key, int $default): int
    {
        $value = self::get($key);
        return $value === null ? $default : (int)$value;
    }

    public static function bool(string $key, bool $default): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        return in_array(strtolower($value), ['1', 'true', 'yes', 'y', 'on'], true);
    }
}
