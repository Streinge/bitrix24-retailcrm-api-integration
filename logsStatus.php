<?php
/**
 * Что лежит в public/logs и что о нём думает PHP.
 *
 * На хостинге shell нет, поэтому диагностика — отдельный PHP-файл:
 * запускается кроном из панели (php /path/logsStatus.php) или по URL.
 * Читает только каталог логов, ничего не пишет и не удаляет; отчёт
 * дублируется в logs/logsStatus.txt — на случай, если вывод крона не видно.
 *
 * Секретом не закрыт намеренно: в отчёте только имена файлов, их размеры
 * и ответы функций PHP — ни токенов, ни персональных данных.
 *
 * Ради чего всё: file_exists() и filesize() работают поверх stat(), и на файле,
 * размер которого не помещается в тип этой сборки PHP, обе отвечают false.
 * Если у переполненного worker<N>.log в колонке file_exists стоит false —
 * это и есть причина, по которой воркер писал в него мимо лимита в 1 ГБ.
 */

const LOG_MAX_BYTES = 1024 * 1024 * 1024;   // тот же лимит, что у воркера

$logDir  = __DIR__ . '/public/logs';
$outFile = __DIR__ . '/logs/logsStatus.txt';

$out = [];
$out[] = 'LOGS STATUS ' . date('Y-m-d H:i:s');
$out[] = 'PHP ' . PHP_VERSION . ', PHP_INT_SIZE ' . PHP_INT_SIZE
    . ' (' . (PHP_INT_SIZE >= 8 ? '64 bit' : '32 bit - filesize() vryot na faylah > 2 GB') . ')';
$out[] = 'PHP_INT_MAX ' . PHP_INT_MAX . ', limit vorkera ' . LOG_MAX_BYTES . ' bayt';
$out[] = 'katalog ' . $logDir;

$free = @disk_free_space(__DIR__);
$out[] = 'svobodno na diske: ' . (is_float($free) || is_int($free) ? round($free / 1048576) . ' MB' : 'neizvestno');
$out[] = '';

// scandir не делает stat: он видит файл даже тогда, когда file_exists() врёт.
$names = @scandir($logDir);

if (!is_array($names)) {
    $out[] = 'OSHIBKA: katalog ne chitaetsya';
} else {
    $out[] = sprintf('%-22s %16s %12s %12s %10s %-19s', 'fayl', 'filesize()', 'file_exists', 'is_file', 'chital?', 'izmenyon');
    $out[] = str_repeat('-', 98);

    $total   = 0;
    $unknown = 0;

    foreach ($names as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }

        $path = $logDir . '/' . $name;
        clearstatcache(true, $path);

        $size   = @filesize($path);
        $exists = @file_exists($path);
        $isFile = @is_file($path);
        $mtime  = @filemtime($path);

        // Открывается ли файл вообще - отдельный вопрос: fopen() на 32-битной
        // сборке без поддержки больших файлов тоже падает.
        $handle = @fopen($path, 'rb');
        $opened = $handle !== false;
        if ($opened) {
            fclose($handle);
        }

        if (is_int($size) && $size >= 0) {
            $total += $size;
            $shown  = $size . ' (' . round($size / 1048576) . ' MB)';
            $flag   = $size > LOG_MAX_BYTES ? '  <== BOLSHE LIMITA' : '';
        } else {
            $unknown++;
            $shown = var_export($size, true);
            $flag  = '  <== RAZMER NE CHITAETSYA';
        }

        $out[] = sprintf(
            '%-22s %16s %12s %12s %10s %-19s%s',
            $name,
            $shown,
            var_export($exists, true),
            var_export($isFile, true),
            $opened ? 'da' : 'net',
            is_int($mtime) ? date('Y-m-d H:i:s', $mtime) : '?',
            $flag
        );
    }

    $out[] = str_repeat('-', 98);
    $out[] = 'itogo po chitaemym faylam: ' . $total . ' bayt (' . round($total / 1048576) . ' MB)';

    if ($unknown > 0) {
        $out[] = 'faylov s nechitaemym razmerom: ' . $unknown
            . ' - eto i est prichina, po kotoroy rotatsiya ne srabatyvala';
    }
}

$text = implode("\n", $out) . "\n";

if (!is_dir(dirname($outFile))) {
    @mkdir(dirname($outFile), 0775, true);
}
@file_put_contents($outFile, $text);

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
}

echo $text;
echo 'Otchyot takzhe zapisan v ' . $outFile . "\n";
