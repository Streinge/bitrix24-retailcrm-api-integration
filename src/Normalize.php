<?php
/**
 * Нормализация данных из выгрузок RetailCRM.
 * Чистые функции без побочных эффектов — покрыты тестами в tests/run.php.
 */

class Normalize
{
    /**
     * Телефон к формату +375XXXXXXXXX.
     * Возвращает null, если номер восстановить нельзя.
     *
     * Разбираемые случаи (из clients.json):
     *   375296568968      -> +375296568968
     *   +375336554926     -> +375336554926
     *   8 (033) 333-33-03 -> +375333333303   (8 + 0 + код + номер)
     *   296568968         -> +375296568968   (9 цифр без кода страны)
     */
    public static function phone(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string)$raw);
        if ($digits === '') {
            return null;
        }

        // Уже с кодом страны.
        if (strlen($digits) === 12 && strpos($digits, '375') === 0) {
            return '+' . $digits;
        }

        // Национальный формат 8 0XX XXXXXXX.
        if (strlen($digits) === 11 && $digits[0] === '8') {
            $rest = substr($digits, 1);          // 0XXXXXXXXX
            if ($rest[0] === '0') {
                $rest = substr($rest, 1);        // XXXXXXXXX
            }
            if (strlen($rest) === 9) {
                return '+375' . $rest;
            }
        }

        // Без кода страны: код оператора + номер.
        if (strlen($digits) === 9) {
            return '+375' . $digits;
        }

        // Прочие страны — оставляем как есть, если длина правдоподобна.
        if (strlen($digits) >= 10 && strlen($digits) <= 15) {
            return '+' . $digits;
        }

        return null;
    }

    /**
     * ФИО из RetailCRM («Фамилия Имя Отчество») в поля Битрикс24.
     *
     * @return array{LAST_NAME:string,NAME:string,SECOND_NAME:string}
     */
    public static function fio(?string $raw): array
    {
        $clean = trim(preg_replace('/\s+/u', ' ', (string)$raw));
        $empty = ['LAST_NAME' => '', 'NAME' => '', 'SECOND_NAME' => ''];
        if ($clean === '') {
            return $empty;
        }

        $parts = explode(' ', $clean);
        switch (count($parts)) {
            case 1:
                // Одно слово — это имя или ник, фамилию не выдумываем.
                return ['LAST_NAME' => '', 'NAME' => $parts[0], 'SECOND_NAME' => ''];
            case 2:
                return ['LAST_NAME' => $parts[0], 'NAME' => $parts[1], 'SECOND_NAME' => ''];
            default:
                return [
                    'LAST_NAME'   => $parts[0],
                    'NAME'        => $parts[1],
                    'SECOND_NAME' => implode(' ', array_slice($parts, 2)),
                ];
        }
    }

    /**
     * Цена из выгрузки товаров. Может быть числом, пустой или диапазоном «131..220»
     * (диапазон = у товара есть торговые предложения, их в выгрузке нет).
     *
     * @param mixed  $raw
     * @param string $rangeStrategy min|max|skip
     * @param string $emptyStrategy zero|skip
     * @return array{price: float|null, kind: string}  kind: exact|range|empty
     */
    public static function price($raw, string $rangeStrategy = 'min', string $emptyStrategy = 'zero'): array
    {
        if ($raw === null || $raw === '') {
            return ['price' => $emptyStrategy === 'skip' ? null : 0.0, 'kind' => 'empty'];
        }

        if (is_int($raw) || is_float($raw)) {
            return ['price' => (float)$raw, 'kind' => 'exact'];
        }

        $value = trim(str_replace(',', '.', (string)$raw));

        if (strpos($value, '..') !== false) {
            [$min, $max] = array_map('trim', explode('..', $value, 2));
            if ($rangeStrategy === 'skip') {
                return ['price' => null, 'kind' => 'range'];
            }
            $picked = $rangeStrategy === 'max' ? $max : $min;
            return ['price' => (float)$picked, 'kind' => 'range'];
        }

        if (is_numeric($value)) {
            return ['price' => (float)$value, 'kind' => 'exact'];
        }

        return ['price' => $emptyStrategy === 'skip' ? null : 0.0, 'kind' => 'empty'];
    }

    /**
     * «Все товары, Anti-age, Иммунитет» -> ['Все товары', 'Anti-age', 'Иммунитет']
     *
     * @return string[]
     */
    public static function groups(?string $raw): array
    {
        $parts = array_map('trim', explode(',', (string)$raw));
        return array_values(array_filter($parts, static function ($p) {
            return $p !== '';
        }));
    }

    /**
     * Заметки менеджера RetailCRM: убираем служебные отступы выгрузки,
     * схлопываем пустые строки.
     */
    public static function notes(?string $raw): string
    {
        $text = (string)$raw;
        $lines = preg_split('/\R/u', $text);
        $lines = array_map('trim', $lines);
        $text = implode("\n", $lines);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return trim($text);
    }
}
