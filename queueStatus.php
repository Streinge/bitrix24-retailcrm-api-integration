<?php
/**
 * Диагностика очереди events_in. ТОЛЬКО ЧТЕНИЕ: ни строчки не меняет,
 * к API не обращается. Запуск: php /path/queueStatus.php
 *
 * Отвечает на вопрос «в базе записи есть, а воркер берёт 0 — почему».
 * Воркер выбирает события по четырём условиям сразу:
 *     event IN ('ONCRMDEALADD','ONCRMDEALUPDATE')
 *     token_ok = 1
 *     attempts < 5
 *     status = 'new'  (или 'processing' старше LOCK_TTL)
 * Не выполнено любое — событие не берётся. Скрипт показывает, сколько
 * записей отсеивает каждое условие по отдельности.
 *
 * Вывод транслитом: консоль сервера в cp1251, UTF-8 в ней нечитаем.
 */

const MAX_ATTEMPTS = 5;    // как в workerPushOrders.php
const LOCK_TTL     = 300;

// ------------------------------------------------ какие config.php тут вообще есть
$candidates = [dirname(__DIR__) . '/config.php', __DIR__ . '/config.php'];

echo "=== config.php ===\n";
$configPath = '';
foreach ($candidates as $candidate) {
    $exists = is_readable($candidate);
    printf("  %s %s\n", $exists ? '[EST]' : '[NET]', $candidate);
    if ($exists && $configPath === '') {
        $configPath = $candidate;   // порядок поиска как в src/Env.php: сначала над корнем
    }
}
if ($configPath === '') {
    exit("Net config.php - nechego chitat.\n");
}
echo "  chitaem: $configPath\n";

$config = require $configPath;

/** Путь к БД так же, как его считает Db::resolvePath(). */
function dbPathFrom(array $config): string
{
    $value = trim((string)($config['DB_PATH'] ?? ''));
    if ($value === '') {
        $value = 'var/integration.sqlite';
    }
    if (preg_match('~^([A-Za-z]:[\\\\/]|/)~', $value)) {
        return $value;
    }
    return __DIR__ . '/' . ltrim($value, '/');
}

// Если config.php два, у них могут быть РАЗНЫЕ DB_PATH: приёмник пишет в один
// файл, воркер читает другой. Показываем все варианты.
echo "\n=== DB_PATH ===\n";
foreach ($candidates as $candidate) {
    if (!is_readable($candidate)) {
        continue;
    }
    $cfg  = require $candidate;
    $path = dbPathFrom(is_array($cfg) ? $cfg : []);
    printf(
        "  %s -> %s (%s)\n",
        $candidate,
        $path,
        is_file($path) ? number_format(filesize($path)) . ' bayt' : 'FAYLA NET'
    );
}

$dbPath = dbPathFrom(is_array($config) ? $config : []);
if (!is_file($dbPath)) {
    exit("\nBazy net: $dbPath\n");
}

$pdo = new PDO('sqlite:' . $dbPath, null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

/** @return array<int,array<string,mixed>> */
function rows(PDO $pdo, string $sql): array
{
    return $pdo->query($sql)->fetchAll();
}

$total = (int)$pdo->query('SELECT COUNT(*) FROM events_in')->fetchColumn();
echo "\n=== events_in: vsego $total ===\n";
if ($total === 0) {
    exit("Tablitsa pustaya: priyomnik ni odnogo sobytiya ne zapisal (ili eto drugaya baza).\n");
}

echo "\n-- po status --\n";
foreach (rows($pdo, 'SELECT status, COUNT(*) n FROM events_in GROUP BY status ORDER BY n DESC') as $r) {
    printf("  %-12s %s\n", $r['status'], $r['n']);
}

echo "\n-- po token_ok (0 = vorker takoe NE beret) --\n";
foreach (rows($pdo, 'SELECT token_ok, COUNT(*) n FROM events_in GROUP BY token_ok') as $r) {
    printf("  token_ok=%-3s %s\n", $r['token_ok'], $r['n']);
}

echo "\n-- po event --\n";
foreach (rows($pdo, 'SELECT event, COUNT(*) n FROM events_in GROUP BY event ORDER BY n DESC') as $r) {
    printf("  %-18s %s\n", $r['event'], $r['n']);
}

echo "\n-- po attempts --\n";
foreach (rows($pdo, 'SELECT attempts, COUNT(*) n FROM events_in GROUP BY attempts ORDER BY attempts') as $r) {
    printf("  attempts=%-3s %s\n", $r['attempts'], $r['n']);
}

// ------------------------------------------------ сколько отсеивает каждое условие
$stuck = date('Y-m-d H:i:s', time() - LOCK_TTL);

$checks = [
    'event IN (ADD, UPDATE)' => "SELECT COUNT(*) FROM events_in WHERE event IN ('ONCRMDEALADD','ONCRMDEALUPDATE')",
    'token_ok = 1'           => 'SELECT COUNT(*) FROM events_in WHERE token_ok = 1',
    'attempts < ' . MAX_ATTEMPTS => 'SELECT COUNT(*) FROM events_in WHERE attempts < ' . MAX_ATTEMPTS,
    "status = 'new'"         => "SELECT COUNT(*) FROM events_in WHERE status = 'new'",
];

echo "\n=== uslovia vyborki vorkera (kazhdoe otdelno) ===\n";
foreach ($checks as $label => $sql) {
    printf("  %-26s podhodit %s iz %s\n", $label, (int)$pdo->query($sql)->fetchColumn(), $total);
}

$readySql = "SELECT COUNT(*) FROM events_in
              WHERE event IN ('ONCRMDEALADD','ONCRMDEALUPDATE')
                AND token_ok = 1
                AND attempts < " . MAX_ATTEMPTS . "
                AND (status = 'new' OR (status = 'processing' AND locked_at < " . $pdo->quote($stuck) . '))';
printf("\n  VSE VMESTE (chto vozmet vorker): %d\n", (int)$pdo->query($readySql)->fetchColumn());

echo "\n=== posledniye 10 zapisey ===\n";
$last = rows($pdo, 'SELECT id, event, entity_id, token_ok, status, attempts, created_at, last_error
                      FROM events_in ORDER BY id DESC LIMIT 10');
foreach ($last as $r) {
    printf(
        "  id=%-5s %-16s deal=%-8s token_ok=%s %-11s att=%s %s%s\n",
        $r['id'],
        $r['event'],
        $r['entity_id'],
        $r['token_ok'],
        $r['status'],
        $r['attempts'],
        $r['created_at'],
        $r['last_error'] !== null && $r['last_error'] !== '' ? ' | ' . $r['last_error'] : ''
    );
}

// ------------------------------------------------ подсказка, что делать
// Разбираем именно случай «в базе есть, а воркер берёт 0»: называем условие,
// на котором отваливаются записи, и что чинить.
echo "\n=== chto delat ===\n";
$ready = (int)$pdo->query($readySql)->fetchColumn();

if ($ready > 0) {
    echo "  Ochered ne pustaya: $ready sobytiy gotovy k obrabotke.\n"
       . "  Esli vorker vsyo ravno beret 0 - on smotrit v DRUGOY fayl bazy,\n"
       . "  sverte DB_PATH vyshe s tem, chto pishet priyomnik (stroka DB OK v webhook.log).\n";
} else {
    $blockedByToken = (int)$pdo->query(
        "SELECT COUNT(*) FROM events_in
          WHERE status = 'new' AND token_ok = 0
            AND event IN ('ONCRMDEALADD','ONCRMDEALUPDATE')"
    )->fetchColumn();
    $doneAll = (int)$pdo->query(
        "SELECT COUNT(*) FROM events_in WHERE status IN ('done','skipped','error')"
    )->fetchColumn();

    if ($blockedByToken > 0) {
        echo "  PRICHINA: $blockedByToken sobytiy so status=new lezhat s token_ok=0.\n"
           . "  Vorker beret tolko token_ok=1. token_ok=0 stavit priyomnik, kogda\n"
           . "  application_token ne sovpal ili B24_APPLICATION_TOKEN ne zadan\n"
           . "  v tom config.php, kotoryy chitaet public/index.php.\n"
           . "  Nastoyashchiy token viden v public/logs/webhook.log: auth[application_token].\n"
           . "  Posle ispravleniya config.php starye zapisi ostanutsya s token_ok=0 -\n"
           . "  novye vebhuki lyagut uzhe pravilno.\n";
    }
    if ($doneAll === $total) {
        echo "  Vse $total zapisey uzhe obrabotany (done/skipped/error) - ochered pusta po delu.\n";
    }
    $stuckProcessing = (int)$pdo->query("SELECT COUNT(*) FROM events_in WHERE status = 'processing'")->fetchColumn();
    if ($stuckProcessing > 0) {
        echo "  $stuckProcessing zapisey visyat v status=processing: ih voz'met sleduyushchiy\n"
           . "  zapusk cherez " . LOCK_TTL . " sek posle locked_at.\n";
    }
    $tooManyAttempts = (int)$pdo->query('SELECT COUNT(*) FROM events_in WHERE attempts >= ' . MAX_ATTEMPTS)->fetchColumn();
    if ($tooManyAttempts > 0) {
        echo "  $tooManyAttempts zapisey ischerpali " . MAX_ATTEMPTS . " popytok - vorker ih bolshe ne beret,\n"
           . "  smotrite last_error vyshe.\n";
    }
}

// Пустая база со схемой весит около 100 КБ: размер файла ничего не говорит
// о количестве событий, поэтому считаем строки, а не байты.
printf(
    "\n  Razmer fayla bazy: %s bayt (pustaya baza so shemoy - okolo 100 000 bayt,\n"
    . "  tak chto razmer NE priznak togo, chto sobytiya est). Strok v events_in: %d.\n",
    number_format(filesize($dbPath)),
    $total
);
echo "  Otchet tolko chitaet bazu, nichego ne menyaet.\n";
